package gr.cityrova.app.walk

import android.Manifest
import com.getcapacitor.JSArray
import com.getcapacitor.JSObject
import com.getcapacitor.PermissionState
import com.getcapacitor.Plugin
import com.getcapacitor.PluginCall
import com.getcapacitor.PluginMethod
import com.getcapacitor.annotation.CapacitorPlugin
import com.getcapacitor.annotation.Permission
import java.util.concurrent.Executors

/**
 * JavaScript bridge to the native walk recorder.
 *   configure({ apiBase, token }) · setToken({ token }) · start({ liveCheers }) · pause() · resume()
 *   finish({ at? }) (at: when it ended, e.g. when the walker stopped) · keepWalking() · cancel() · status() · syncNow() · setLiveCheers({ enabled }) · checkPermissions() · requestPermissions()
 *   track({ after }) (the walk's own line for the map, read on the phone only)
 *   setCoach({ config }) (the voice coach's settings and phrases, as JSON) · coachSay({ text, lang }) (try the voice)
 * Events: "walkUpdate" (live state), "authRequired" (the access token expired: refresh it, then setToken).
 */
@CapacitorPlugin(
    name = "WalkRecorder",
    permissions = [
        Permission(alias = "location", strings = [Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION]),
        Permission(alias = "notifications", strings = [Manifest.permission.POST_NOTIFICATIONS]),
        // Steps for the anti-cheat check (Android 10+); the walk records without it.
        Permission(alias = "activity", strings = [Manifest.permission.ACTIVITY_RECOGNITION]),
    ],
)
class WalkRecorderPlugin : Plugin() {

    private lateinit var store: WalkStore
    private val io = Executors.newSingleThreadExecutor()

    override fun load() {
        store = WalkStore.get(context)
        WalkTrackingService.listener = { status -> notifyListeners("walkUpdate", toJs(status)) }
        WalkTrackingService.authListener = { notifyListeners("authRequired", JSObject()) }
        // A walk was being recorded when the app or phone went down: pick it up again.
        io.execute {
            if (store.active() != null) {
                activity?.runOnUiThread { WalkTrackingService.send(context, WalkTrackingService.ACTION_START) }
            }
        }
    }

    override fun handleOnDestroy() {
        WalkTrackingService.listener = null
        WalkTrackingService.authListener = null
        super.handleOnDestroy()
    }

    @PluginMethod
    fun configure(call: PluginCall) {
        val base = call.getString("apiBase")
        if (base.isNullOrBlank() || !(base.startsWith("https://") || base.startsWith("http://"))) {
            call.reject("apiBase must be an http(s) URL", "BAD_INPUT")
            return
        }
        io.execute {
            store.set(WalkSync.KEY_API_BASE, base.trimEnd('/'))
            call.getString("token")?.let { store.set(WalkSync.KEY_TOKEN, it) }
            call.resolve()
            backgroundSync()
        }
    }

    @PluginMethod
    fun setToken(call: PluginCall) {
        val token = call.getString("token")
        io.execute {
            store.set(WalkSync.KEY_TOKEN, token)
            call.resolve()
            if (token != null) backgroundSync()
        }
    }

    @PluginMethod
    fun start(call: PluginCall) {
        if (getPermissionState("location") != PermissionState.GRANTED) {
            call.reject("Location permission is required", "PERMISSION")
            return
        }
        val liveCheers = call.getBoolean("liveCheers", false) ?: false
        io.execute {
            if (store.active() != null) {
                call.reject("A walk is already being recorded", "ACTIVE")
                return@execute
            }
            val s = store.create(System.currentTimeMillis(), liveCheers)
            activity.runOnUiThread {
                WalkTrackingService.send(context, WalkTrackingService.ACTION_START)
                call.resolve(JSObject().put("clientSessionId", s.clientId))
            }
        }
    }

    @PluginMethod
    fun pause(call: PluginCall) = transition(call, WalkTrackingService.ACTION_PAUSE) { id, now -> store.pause(id, now) }

    @PluginMethod
    fun resume(call: PluginCall) = transition(call, WalkTrackingService.ACTION_RESUME) { id, now -> store.resume(id, now) }

    @PluginMethod
    fun finish(call: PluginCall) {
        val at = call.getDouble("at")?.toLong()
        transition(call, WalkTrackingService.ACTION_FINISH) { id, now ->
            val s = store.session(id)
            val floor = s?.segmentStartedAt ?: s?.startedAt ?: now
            store.finish(id, at?.coerceIn(minOf(floor, now), now) ?: now)
        }
    }

    /** "Keep going" after "Still walking?": no more questions until the walker moves on. */
    @PluginMethod
    fun keepWalking(call: PluginCall) {
        WalkTrackingService.send(context, WalkTrackingService.ACTION_WATCH_KEEP)
        call.resolve()
    }

    @PluginMethod
    fun cancel(call: PluginCall) = transition(call, WalkTrackingService.ACTION_CANCEL) { id, now -> store.cancel(id, now) }

    @PluginMethod
    fun status(call: PluginCall) {
        io.execute {
            val s = store.active()
            call.resolve(JSObject().apply {
                put("state", s?.state ?: "idle")
                put("clientSessionId", s?.clientId)
                put("serverId", s?.serverId)
                put("elapsedMs", s?.elapsedMs(System.currentTimeMillis()) ?: 0L)
                put("distanceMeters", s?.distance ?: 0.0)
                put("points", s?.recorded ?: 0L)
                put("segment", s?.segment ?: 0)
                put("pending", store.pendingCount())
                put("unsentWalks", store.unsent().size)
                put("lastFinishedServerId", store.get(WalkSync.KEY_LAST_FINISHED)?.toLongOrNull())
                put("liveCheers", s?.liveCheers ?: false)
                // The last fix stays on the phone except for a Walk Moment the user adds (the server rounds it).
                if (s?.lastLat != null && s.lastLng != null) {
                    put("lastFix", JSObject().put("lat", s.lastLat).put("lng", s.lastLng).put("at", s.lastTs))
                }
                put("configured", store.get(WalkSync.KEY_API_BASE) != null)
                put("hasToken", store.get(WalkSync.KEY_TOKEN) != null)
            })
        }
    }

    @PluginMethod
    fun syncNow(call: PluginCall) {
        io.execute {
            val r = WalkSync(store).syncOnce()
            if (r == WalkSync.Result.AUTH_REQUIRED) notifyListeners("authRequired", JSObject())
            call.resolve(JSObject().put("result", r.name.lowercase()).put("pending", store.pendingCount()).put("unsentWalks", store.unsent().size)
                .put("lastFinishedServerId", store.get(WalkSync.KEY_LAST_FINISHED)?.toLongOrNull()))
        }
    }

    @PluginMethod
    fun setLiveCheers(call: PluginCall) {
        val enabled = call.getBoolean("enabled", false) ?: false
        io.execute {
            val s = store.active()
            if (s == null) {
                call.reject("No walk is being recorded", "NO_WALK")
                return@execute
            }
            store.setLiveCheers(s.clientId, enabled)
            call.resolve(JSObject().put("liveCheers", enabled).put("serverId", s.serverId))
        }
    }

    @PluginMethod
    fun track(call: PluginCall) {
        val after = call.getDouble("after")?.toLong() ?: 0L
        io.execute {
            val s = store.active()
            val points = JSArray()
            s?.let { store.track(it.clientId, after, 3000).forEach { p -> points.put(JSArray().put(p[0].toLong()).put(p[1].toInt()).put(p[2]).put(p[3])) } }
            call.resolve(JSObject().put("clientSessionId", s?.clientId).put("points", points))
        }
    }

    @PluginMethod
    fun setCoach(call: PluginCall) {
        val config = call.getString("config")
        io.execute {
            store.set(WalkCoach.KEY, config)
            activity.runOnUiThread {
                WalkCoach.get(context, store).configure(config)
                call.resolve()
            }
        }
    }

    @PluginMethod
    fun coachSay(call: PluginCall) {
        val text = call.getString("text") ?: ""
        val lang = call.getString("lang")
        io.execute {
            val coach = WalkCoach.get(context, store)
            activity.runOnUiThread {
                coach.say(text.take(300), lang)
                call.resolve()
            }
        }
    }

    private fun transition(call: PluginCall, action: String, change: (String, Long) -> Unit) {
        io.execute {
            val s = store.active()
            if (s == null) {
                call.reject("No walk is being recorded", "NO_WALK")
                return@execute
            }
            change(s.clientId, System.currentTimeMillis())
            activity.runOnUiThread {
                WalkTrackingService.send(context, action)
                call.resolve(JSObject().put("state", store.session(s.clientId)?.state))
            }
        }
    }

    /** Sends leftovers of earlier walks while no walk is running (the service handles the rest). */
    private fun backgroundSync() {
        if (store.active() != null) return
        val r = WalkSync(store).syncOnce()
        if (r == WalkSync.Result.AUTH_REQUIRED) notifyListeners("authRequired", JSObject())
    }

    private fun toJs(map: Map<String, Any?>): JSObject = JSObject().apply {
        map.forEach { (k, v) -> if (v != null) put(k, v) }
    }
}
