package gr.cityrova.app.walk

import android.Manifest
import android.annotation.SuppressLint
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.content.pm.ServiceInfo
import android.hardware.Sensor
import android.hardware.SensorEvent
import android.hardware.SensorEventListener
import android.hardware.SensorManager
import android.location.Location
import android.os.Build
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import androidx.core.app.NotificationCompat
import androidx.core.app.ServiceCompat
import androidx.core.content.ContextCompat
import com.google.android.gms.location.FusedLocationProviderClient
import com.google.android.gms.location.LocationCallback
import com.google.android.gms.location.LocationRequest
import com.google.android.gms.location.LocationResult
import com.google.android.gms.location.LocationServices
import com.google.android.gms.location.Priority
import gr.cityrova.app.MainActivity
import gr.cityrova.app.R
import java.util.Locale
import java.util.concurrent.Executors

/**
 * Native foreground service (spec §4.7): records GPS with the screen off, behind a visible
 * notification, only during a walk the user started. Every fix goes to SQLite first; a sync loop
 * uploads in the background whenever there is a network and a token.
 *
 * Sampling adapts: every 3 s while moving, every 10 s when the last fixes sit within a few metres.
 * WalkWatch asks "Still walking?" after 15 minutes without moving (and ends a forgotten walk after an hour),
 * and says once when the walker seems to be in a vehicle, with buttons on its own notification.
 */
class WalkTrackingService : Service() {

    private lateinit var store: WalkStore
    private lateinit var sync: WalkSync
    private lateinit var fused: FusedLocationProviderClient
    private lateinit var coach: WalkCoach
    private val main = Handler(Looper.getMainLooper())
    private val io = Executors.newSingleThreadExecutor()
    private var clientId: String? = null
    private var stationary = false
    private var requesting = false
    private val recent = ArrayDeque<Location>()
    private var lastSync: WalkSync.Result = WalkSync.Result.OK
    private var stopWhenSent = false
    private var sensors: SensorManager? = null
    private var stepReading: Long? = null
    private lateinit var watch: WalkWatch

    /**
     * Anti-cheat: the phone's own step counter, read only while recording. The server compares the steps
     * with the distance (a fast "walk" with almost no steps is a bike). Only the total leaves the phone.
     */
    private val stepListener = object : SensorEventListener {
        override fun onSensorChanged(event: SensorEvent) {
            val id = clientId ?: return
            val total = event.values.firstOrNull()?.toLong() ?: return
            val previous = stepReading
            stepReading = total
            if (previous == null || total < previous) return // first reading of this stretch, or the phone rebooted
            val delta = total - previous
            if (delta == 0L) return
            io.execute {
                val key = WalkStore.stepsKey(id)
                store.set(key, ((store.get(key)?.toLongOrNull() ?: 0L) + delta).toString())
            }
        }

        override fun onAccuracyChanged(sensor: Sensor?, accuracy: Int) {}
    }

    private val callback = object : LocationCallback() {
        override fun onLocationResult(result: LocationResult) {
            val id = clientId ?: return
            val fixes = result.locations
            io.execute {
                var session: WalkStore.Session? = null
                for (loc in fixes) {
                    session = store.addPoint(
                        id, loc.latitude, loc.longitude, loc.time,
                        if (loc.hasAccuracy()) loc.accuracy else null,
                        if (loc.hasSpeed()) loc.speed else null,
                    ) ?: session
                }
                main.post {
                    fixes.forEach { remember(it) }
                    fixes.forEach { loc ->
                        watch.onFix(
                            loc.latitude, loc.longitude, loc.time,
                            if (loc.hasAccuracy()) loc.accuracy else null,
                            if (loc.hasSpeed()) loc.speed else null,
                        )?.let { onWatch(it) }
                    }
                    session?.let { publish(it, fixes.lastOrNull()) }
                }
            }
        }
    }

    private val ticker = object : Runnable {
        override fun run() {
            if (requesting) watch.onTick(System.currentTimeMillis())?.let { onWatch(it) }
            clientId?.let { id -> io.execute { store.session(id)?.let { s -> main.post { publish(s) } } } }
            main.postDelayed(this, TICK_MS)
        }
    }

    private val syncLoop = object : Runnable {
        override fun run() {
            syncNow()
            main.postDelayed(this, SYNC_MS)
        }
    }

    override fun onCreate() {
        super.onCreate()
        store = WalkStore.get(this)
        sync = WalkSync(store)
        fused = LocationServices.getFusedLocationProviderClient(this)
        coach = WalkCoach.get(this, store)
        // Debug builds only: `adb shell run-as gr.cityrova.app touch files/watch-fast` asks after 1 minute, ends after 3.
        val debuggable = (applicationInfo.flags and android.content.pm.ApplicationInfo.FLAG_DEBUGGABLE) != 0
        watch = WalkWatch(debuggable && java.io.File(filesDir, "watch-fast").exists())
        createChannel()
    }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        val action = intent?.action ?: ACTION_RECOVER // null intent: the system restarted us mid-walk
        val active = store.active()
        when (action) {
            ACTION_START, ACTION_RESUME, ACTION_RECOVER -> {
                if (active == null) {
                    // Nothing to record; still flush anything waiting, then stop.
                    goForeground(null)
                    stopWhenSent = true
                    syncNow()
                    return START_NOT_STICKY
                }
                clientId = active.clientId
                goForeground(active)
                if (action != ACTION_RECOVER) { watch.reset(); cancelAlert() }
                if (action == ACTION_RESUME) coach.onResumed()
                if (active.state == "recording") startUpdates() else stopUpdates()
                main.removeCallbacks(ticker); main.post(ticker)
                main.removeCallbacks(syncLoop); main.postDelayed(syncLoop, 5_000)
            }
            ACTION_PAUSE -> paused(active)
            ACTION_FINISH, ACTION_CANCEL -> {
                watch.reset()
                cancelAlert()
                closeWalk(if (action == ACTION_FINISH) active ?: clientId?.let { store.session(it) } else null)
            }
            ACTION_WATCH_FINISH -> endWalk(watch.stillSince, auto = false)
            ACTION_WATCH_KEEP -> {
                watch.keep()
                cancelAlert()
                refresh()
            }
            ACTION_WATCH_PAUSE -> {
                cancelAlert()
                val id = clientId
                io.execute {
                    id?.let { store.pause(it, System.currentTimeMillis()) }
                    val s = id?.let { store.session(it) }
                    main.post { paused(s) }
                }
            }
            ACTION_SYNC -> syncNow()
        }
        return START_STICKY
    }

    private fun paused(s: WalkStore.Session?) {
        watch.reset()
        cancelAlert()
        coach.onPaused()
        stopUpdates()
        s?.let { goForeground(it) }
        syncNow()
    }

    private fun closeWalk(finished: WalkStore.Session?) {
        stopUpdates()
        coach.onFinished(finished)
        clientId = null
        main.removeCallbacks(ticker)
        stopWhenSent = true
        syncNow()
    }

    // ------------------------------------------------------------------ watch

    private fun onWatch(event: WalkWatch.Event) {
        when (event) {
            is WalkWatch.Event.Ask -> alert(
                getString(R.string.watch_still_title),
                getString(R.string.watch_still_text, ((System.currentTimeMillis() - event.since) / 60_000L).toInt()),
                listOf(R.string.watch_finish to ACTION_WATCH_FINISH, R.string.watch_keep to ACTION_WATCH_KEEP),
            )
            is WalkWatch.Event.End -> endWalk(event.since, auto = true)
            is WalkWatch.Event.Vehicle -> {
                alert(
                    getString(R.string.watch_vehicle_title),
                    getString(R.string.watch_vehicle_text),
                    listOf(R.string.watch_pause to ACTION_WATCH_PAUSE, R.string.watch_finish to ACTION_WATCH_FINISH),
                )
                recount { store.inVehicle(it, event.since) }
            }
            is WalkWatch.Event.Walking -> {
                cancelAlert()
                recount { store.onFoot(it, event.since) }
            }
            WalkWatch.Event.Moving -> cancelAlert()
        }
        refresh()
    }

    /** Changes the live distance on the store's thread, then shows it. */
    private fun recount(change: (String) -> WalkStore.Session?) {
        val id = clientId ?: return
        io.execute { change(id)?.let { s -> main.post { publish(s) } } }
    }

    /** Ends the walk from the phone itself: at the moment the walker stopped (or now), as the app's own finish does. */
    private fun endWalk(at: Long?, auto: Boolean) {
        val id = clientId ?: return
        watch.reset()
        io.execute {
            store.session(id)?.let { s ->
                if (s.state == "recording" || s.state == "paused") {
                    val now = System.currentTimeMillis()
                    store.finish(id, (at ?: now).coerceIn(s.segmentStartedAt ?: s.startedAt, now))
                }
            }
            val finished = store.session(id)
            main.post {
                cancelAlert()
                if (auto) alert(getString(R.string.watch_ended_title), getString(R.string.watch_ended_text), emptyList())
                closeWalk(finished)
            }
        }
    }

    private fun refresh() {
        clientId?.let { id -> io.execute { store.session(id)?.let { s -> main.post { publish(s) } } } }
    }

    private fun alert(title: String, text: String, actions: List<Pair<Int, String>>) {
        val open = PendingIntent.getActivity(
            this, 1, Intent(this, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
        )
        val builder = NotificationCompat.Builder(this, ALERT_CHANNEL_ID)
            .setSmallIcon(R.drawable.ic_walk)
            .setContentTitle(title)
            .setContentText(text)
            .setStyle(NotificationCompat.BigTextStyle().bigText(text))
            .setContentIntent(open)
            .setAutoCancel(true)
            .setCategory(NotificationCompat.CATEGORY_REMINDER)
        actions.forEachIndexed { i, (label, action) ->
            val pending = PendingIntent.getService(
                this, 10 + i, Intent(this, WalkTrackingService::class.java).setAction(action),
                PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
            )
            builder.addAction(0, getString(label), pending)
        }
        runCatching { getSystemService(NotificationManager::class.java).notify(ALERT_ID, builder.build()) }
    }

    private fun cancelAlert() {
        getSystemService(NotificationManager::class.java).cancel(ALERT_ID)
    }

    override fun onDestroy() {
        stopUpdates()
        main.removeCallbacksAndMessages(null)
        io.shutdown()
        super.onDestroy()
    }

    // ------------------------------------------------------------------ location

    @SuppressLint("MissingPermission")
    private fun startUpdates() {
        if (ContextCompat.checkSelfPermission(this, Manifest.permission.ACCESS_FINE_LOCATION) != PackageManager.PERMISSION_GRANTED) {
            listener?.invoke(statusOf(null, "permission"))
            return
        }
        if (requesting) fused.removeLocationUpdates(callback)
        val interval = if (stationary) STILL_INTERVAL_MS else MOVING_INTERVAL_MS
        val request = LocationRequest.Builder(Priority.PRIORITY_HIGH_ACCURACY, interval)
            .setMinUpdateIntervalMillis(interval / 2)
            .setWaitForAccurateLocation(false)
            .build()
        fused.requestLocationUpdates(request, callback, Looper.getMainLooper())
        requesting = true
        startSteps()
    }

    private fun startSteps() {
        if (stepReading != null || sensors != null) return
        val allowed = Build.VERSION.SDK_INT < Build.VERSION_CODES.Q ||
            ContextCompat.checkSelfPermission(this, Manifest.permission.ACTIVITY_RECOGNITION) == PackageManager.PERMISSION_GRANTED
        if (!allowed) return
        val sm = getSystemService(SensorManager::class.java) ?: return
        val counter = sm.getDefaultSensor(Sensor.TYPE_STEP_COUNTER) ?: return
        if (sm.registerListener(stepListener, counter, SensorManager.SENSOR_DELAY_NORMAL)) sensors = sm
    }

    private fun stopSteps() {
        sensors?.unregisterListener(stepListener)
        sensors = null
        stepReading = null
    }

    private fun stopUpdates() {
        if (requesting) fused.removeLocationUpdates(callback)
        requesting = false
        stopSteps()
        recent.clear()
    }

    /** Switches between moving and still sampling from the spread of the last fixes. */
    private fun remember(loc: Location) {
        recent.addLast(loc)
        while (recent.size > STILL_WINDOW) recent.removeFirst()
        if (recent.size < STILL_WINDOW) return
        val first = recent.first()
        val still = recent.all { it.distanceTo(first) <= STILL_RADIUS_M }
        if (still != stationary) {
            stationary = still
            if (requesting) startUpdates()
        }
    }

    // ------------------------------------------------------------------ sync & status

    private fun syncNow() {
        io.execute {
            val r = sync.syncOnce()
            val pending = store.pendingCount()
            val unsent = store.unsent().isNotEmpty()
            main.post {
                lastSync = r
                if (r == WalkSync.Result.AUTH_REQUIRED) authListener?.invoke()
                val id = clientId
                if (id == null) {
                    listener?.invoke(statusOf(null, null, pending))
                    // Finished or cancelled: stay until everything is sent, or give up quietly when offline;
                    // the next app start (or walk) sends the rest.
                    if (stopWhenSent && (!unsent || r != WalkSync.Result.OK)) {
                        ServiceCompat.stopForeground(this, ServiceCompat.STOP_FOREGROUND_REMOVE)
                        stopSelf()
                    } else if (stopWhenSent) {
                        syncNow()
                    }
                } else {
                    io.execute { store.session(id)?.let { s -> main.post { publish(s) } } }
                }
            }
        }
    }

    private fun publish(s: WalkStore.Session, fix: Location? = null) {
        listener?.invoke(statusOf(s, null))
        coach.onUpdate(s, fix?.latitude, fix?.longitude)
        val nm = getSystemService(NotificationManager::class.java)
        nm.notify(NOTIFICATION_ID, notification(s))
    }

    private fun statusOf(s: WalkStore.Session?, problem: String?, pending: Long? = null): Map<String, Any?> = mapOf(
        "state" to (s?.state ?: "idle"),
        "clientSessionId" to s?.clientId,
        "serverId" to s?.serverId,
        "elapsedMs" to (s?.elapsedMs(System.currentTimeMillis()) ?: 0L),
        "distanceMeters" to (s?.distance ?: 0.0),
        "points" to (s?.recorded ?: 0L),
        "segment" to (s?.segment ?: 0),
        "pending" to pending,
        "sync" to lastSync.name.lowercase(Locale.ROOT),
        "sampling" to if (stationary) "still" else "moving",
        "problem" to problem,
        "watch" to if (s?.state == "recording") watch.state else null,
        "stillSince" to if (s?.state == "recording") watch.stillSince else null,
    )

    // ------------------------------------------------------------------ notification

    private fun goForeground(s: WalkStore.Session?) {
        val type = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION else 0
        ServiceCompat.startForeground(this, NOTIFICATION_ID, notification(s), type)
    }

    private fun notification(s: WalkStore.Session?): Notification {
        val open = PendingIntent.getActivity(
            this, 0, Intent(this, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
        )
        val title = when (s?.state) {
            "recording" -> getString(R.string.walk_notification_recording)
            "paused" -> getString(R.string.walk_notification_paused)
            else -> getString(R.string.walk_notification_syncing)
        }
        val text = s?.let {
            val minutes = it.elapsedMs(System.currentTimeMillis()) / 60_000
            String.format(Locale.getDefault(), "%.2f km · %d′", it.distance / 1000.0, minutes)
        } ?: ""
        return NotificationCompat.Builder(this, CHANNEL_ID)
            .setSmallIcon(R.drawable.ic_walk)
            .setContentTitle(title)
            .setContentText(text)
            .setContentIntent(open)
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .setSilent(true)
            .setCategory(NotificationCompat.CATEGORY_WORKOUT)
            .setForegroundServiceBehavior(NotificationCompat.FOREGROUND_SERVICE_IMMEDIATE)
            .build()
    }

    private fun createChannel() {
        val channel = NotificationChannel(CHANNEL_ID, getString(R.string.walk_channel_name), NotificationManager.IMPORTANCE_LOW).apply {
            description = getString(R.string.walk_channel_description)
            setShowBadge(false)
        }
        val alerts = NotificationChannel(ALERT_CHANNEL_ID, getString(R.string.watch_channel_name), NotificationManager.IMPORTANCE_DEFAULT).apply {
            description = getString(R.string.watch_channel_description)
        }
        getSystemService(NotificationManager::class.java).createNotificationChannels(listOf(channel, alerts))
    }

    companion object {
        const val ACTION_START = "gr.cityrova.walk.START"
        const val ACTION_PAUSE = "gr.cityrova.walk.PAUSE"
        const val ACTION_RESUME = "gr.cityrova.walk.RESUME"
        const val ACTION_FINISH = "gr.cityrova.walk.FINISH"
        const val ACTION_CANCEL = "gr.cityrova.walk.CANCEL"
        const val ACTION_SYNC = "gr.cityrova.walk.SYNC"
        const val ACTION_WATCH_KEEP = "gr.cityrova.walk.WATCH_KEEP"
        private const val ACTION_WATCH_FINISH = "gr.cityrova.walk.WATCH_FINISH"
        private const val ACTION_WATCH_PAUSE = "gr.cityrova.walk.WATCH_PAUSE"
        private const val ACTION_RECOVER = "gr.cityrova.walk.RECOVER"

        private const val CHANNEL_ID = "walk"
        private const val ALERT_CHANNEL_ID = "walk_alerts"
        private const val NOTIFICATION_ID = 4711
        private const val ALERT_ID = 4712
        private const val MOVING_INTERVAL_MS = 3_000L
        private const val STILL_INTERVAL_MS = 10_000L
        private const val STILL_WINDOW = 6
        private const val STILL_RADIUS_M = 8f
        private const val TICK_MS = 5_000L
        private const val SYNC_MS = 20_000L

        /** Set by the Capacitor plugin while the app is alive. Called on the main thread. */
        @Volatile var listener: ((Map<String, Any?>) -> Unit)? = null
        @Volatile var authListener: (() -> Unit)? = null

        fun send(context: Context, action: String) {
            val intent = Intent(context, WalkTrackingService::class.java).setAction(action)
            if (action == ACTION_START || action == ACTION_RESUME) {
                ContextCompat.startForegroundService(context, intent)
            } else {
                context.startService(intent)
            }
        }
    }
}
