package gr.cityrova.app.walk

import android.content.ContentValues
import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper
import java.util.UUID

/**
 * Offline-first buffer (spec §4.7). Every GPS fix is written here before anything else; the sync
 * loop uploads unsynced points in batches and replays pause/resume/finish/cancel to the server in
 * order. Recording never depends on the network or on a valid token.
 *
 * Session states on the phone: recording → paused → recording → finishing → done (or cancelling → done).
 * "finishing" covers the spec's FINISHING and SYNC_PENDING until the server answers 202.
 */
class WalkStore private constructor(context: Context) :
    SQLiteOpenHelper(context.applicationContext, "cityrova_walks.db", null, 1) {

    data class Session(
        val clientId: String,
        val serverId: Long?,
        val state: String,
        val startedAt: Long,
        val finishedAt: Long?,
        val segment: Int,
        val nextSeq: Long,
        val recorded: Long,
        val distance: Double,
        val activeMs: Long,
        val segmentStartedAt: Long?,
        val lastLat: Double?,
        val lastLng: Double?,
        val lastTs: Long?,
        val liveCheers: Boolean,
    ) {
        /** Walking time so far: closed segments plus the open one. */
        fun elapsedMs(now: Long): Long =
            activeMs + if (state == "recording" && segmentStartedAt != null) (now - segmentStartedAt).coerceAtLeast(0) else 0
    }

    data class Point(
        val id: Long,
        val clientPointId: String,
        val segment: Int,
        val seq: Long,
        val lat: Double,
        val lng: Double,
        val recordedAt: Long,
        val accuracy: Float?,
        val speed: Float?,
    )

    data class Op(val id: Long, val kind: String, val at: Long)

    /** Consecutive too-fast fixes per walk, for the live estimate only. */
    private val jumpRuns = HashMap<String, Int>()

    /**
     * The live estimate's recent moves per walk ([at] to metres), so a drive noticed late can be taken back out,
     * and whether a vehicle is holding the count. In memory only: the server works out the real figures.
     */
    private class Moves {
        val steps = ArrayDeque<Pair<Long, Double>>()
        var inVehicle = false
    }
    private val moves = HashMap<String, Moves>()

    override fun onCreate(db: SQLiteDatabase) {
        db.execSQL(
            """CREATE TABLE session (
                client_session_id TEXT PRIMARY KEY,
                server_id INTEGER,
                state TEXT NOT NULL,
                started_at INTEGER NOT NULL,
                finished_at INTEGER,
                segment INTEGER NOT NULL DEFAULT 1,
                next_seq INTEGER NOT NULL DEFAULT 0,
                recorded INTEGER NOT NULL DEFAULT 0,
                distance REAL NOT NULL DEFAULT 0,
                active_ms INTEGER NOT NULL DEFAULT 0,
                segment_started_at INTEGER,
                last_lat REAL, last_lng REAL, last_ts INTEGER,
                live_cheers INTEGER NOT NULL DEFAULT 0)"""
        )
        db.execSQL(
            """CREATE TABLE point (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                client_session_id TEXT NOT NULL,
                client_point_id TEXT NOT NULL UNIQUE,
                segment INTEGER NOT NULL,
                seq INTEGER NOT NULL,
                lat REAL NOT NULL, lng REAL NOT NULL,
                recorded_at INTEGER NOT NULL,
                accuracy REAL, speed REAL,
                synced INTEGER NOT NULL DEFAULT 0)"""
        )
        db.execSQL("CREATE INDEX idx_point_pending ON point (client_session_id, synced, id)")
        db.execSQL(
            """CREATE TABLE op (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                client_session_id TEXT NOT NULL,
                kind TEXT NOT NULL,
                at INTEGER NOT NULL)"""
        )
        db.execSQL("CREATE TABLE kv (k TEXT PRIMARY KEY, v TEXT)")
    }

    override fun onUpgrade(db: SQLiteDatabase, oldVersion: Int, newVersion: Int) = Unit

    // ------------------------------------------------------------------ sessions

    @Synchronized
    fun create(now: Long, liveCheers: Boolean): Session {
        val id = UUID.randomUUID().toString()
        writableDatabase.insertOrThrow("session", null, ContentValues().apply {
            put("client_session_id", id)
            put("state", "recording")
            put("started_at", now)
            put("segment_started_at", now)
            put("live_cheers", if (liveCheers) 1 else 0)
        })
        return session(id)!!
    }

    /** The walk being recorded or paused, if any (at most one). */
    @Synchronized
    fun active(): Session? = query("state IN ('recording','paused')", emptyArray(), "started_at DESC").firstOrNull()

    @Synchronized
    fun session(clientId: String): Session? = query("client_session_id = ?", arrayOf(clientId), null).firstOrNull()

    /** Sessions that still have something to send, oldest first. */
    @Synchronized
    fun unsent(): List<Session> = query("state <> 'done'", emptyArray(), "started_at")

    @Synchronized
    fun setServerId(clientId: String, serverId: Long) = update(clientId, ContentValues().apply { put("server_id", serverId) })

    /** Before the walk exists on the server, the create call carries this; afterwards JavaScript PATCHes it. */
    fun setLiveCheers(clientId: String, enabled: Boolean) = update(clientId, ContentValues().apply { put("live_cheers", if (enabled) 1 else 0) })

    @Synchronized
    fun pause(clientId: String, now: Long) {
        val s = session(clientId) ?: return
        if (s.state != "recording") return
        writableDatabase.transaction {
            update(clientId, ContentValues().apply {
                put("state", "paused")
                put("active_ms", s.elapsedMs(now))
                putNull("segment_started_at")
            })
            addOp(clientId, "pause", now)
        }
    }

    @Synchronized
    fun resume(clientId: String, now: Long) {
        val s = session(clientId) ?: return
        if (s.state != "paused") return
        writableDatabase.transaction {
            update(clientId, ContentValues().apply {
                put("state", "recording")
                put("segment", s.segment + 1)
                put("segment_started_at", now)
                putNull("last_lat"); putNull("last_lng"); putNull("last_ts") // no distance across the pause
            })
            addOp(clientId, "resume", now)
            moves.remove(clientId)
        }
    }

    @Synchronized
    fun finish(clientId: String, now: Long) {
        val s = session(clientId) ?: return
        if (s.state != "recording" && s.state != "paused") return
        writableDatabase.transaction {
            update(clientId, ContentValues().apply {
                put("state", "finishing")
                put("finished_at", now)
                put("active_ms", s.elapsedMs(now))
                putNull("segment_started_at")
            })
            addOp(clientId, "finish", now)
        }
    }

    /** Cancel discards the points at once; the server is told if it knows the walk. */
    @Synchronized
    fun cancel(clientId: String, now: Long) {
        val s = session(clientId) ?: return
        if (s.state != "recording" && s.state != "paused") return
        writableDatabase.transaction {
            delete("point", "client_session_id = ?", arrayOf(clientId))
            delete("op", "client_session_id = ?", arrayOf(clientId))
            if (s.serverId == null) {
                update(clientId, ContentValues().apply { put("state", "done") })
            } else {
                update(clientId, ContentValues().apply { put("state", "cancelling") })
                addOp(clientId, "cancel", now)
            }
        }
    }

    /** The server has the walk (or no longer wants it): drop everything kept for it. */
    @Synchronized
    fun done(clientId: String) {
        writableDatabase.transaction {
            delete("point", "client_session_id = ?", arrayOf(clientId))
            delete("op", "client_session_id = ?", arrayOf(clientId))
            update(clientId, ContentValues().apply { put("state", "done") })
            delete("kv", "k = ?", arrayOf(stepsKey(clientId)))
        }
        moves.remove(clientId)
        jumpRuns.remove(clientId)
    }

    // ------------------------------------------------------------------ points

    /** Stores one fix and updates the live estimate. Returns the updated session, or null when not recording. */
    @Synchronized
    fun addPoint(clientId: String, lat: Double, lng: Double, at: Long, accuracy: Float?, speed: Float?): Session? {
        val s = session(clientId) ?: return null
        if (s.state != "recording") return null
        var distance = s.distance
        var anchor = Triple(s.lastLat, s.lastLng, s.lastTs)
        // Live estimate only; the server's worker computes the real figures.
        if ((accuracy ?: 0f) <= LIVE_MAX_ACCURACY_M) {
            val (aLat, aLng, aTs) = anchor
            if (aLat == null || aLng == null || aTs == null) {
                anchor = Triple(lat, lng, at)
            } else {
                val d = Geo.distance(aLat, aLng, lat, lng)
                val dt = (at - aTs) / 1000.0
                if (dt > 0 && d / dt > LIVE_MAX_SPEED_MPS) {
                    // A jump. If it keeps happening, the anchor was the bad fix (e.g. a stale cached
                    // location at start): move the anchor without counting the gap, as the server does.
                    val run = (jumpRuns[clientId] ?: 0) + 1
                    jumpRuns[clientId] = if (run >= LIVE_REANCHOR_AFTER) 0 else run
                    if (run >= LIVE_REANCHOR_AFTER) anchor = Triple(lat, lng, at)
                } else if (dt > 0 && d >= LIVE_MIN_STEP_M) {
                    jumpRuns[clientId] = 0
                    val m = moves.getOrPut(clientId) { Moves() }
                    m.steps.addLast(at to d)
                    while (m.steps.first().first < at - LIVE_KEEP_MS) m.steps.removeFirst()
                    if (!m.inVehicle) distance += d
                    anchor = Triple(lat, lng, at)
                }
            }
        }
        val seq = s.nextSeq
        writableDatabase.transaction {
            insertOrThrow("point", null, ContentValues().apply {
                put("client_session_id", clientId)
                put("client_point_id", "$clientId-$seq")
                put("segment", s.segment)
                put("seq", seq)
                put("lat", lat)
                put("lng", lng)
                put("recorded_at", at)
                if (accuracy != null) put("accuracy", accuracy) else putNull("accuracy")
                if (speed != null) put("speed", speed) else putNull("speed")
            })
            update(clientId, ContentValues().apply {
                put("next_seq", seq + 1)
                put("recorded", s.recorded + 1)
                put("distance", distance)
                put("last_lat", anchor.first); put("last_lng", anchor.second); put("last_ts", anchor.third)
            })
        }
        return session(clientId)
    }

    /**
     * In a vehicle since [since]: the metres counted from then on come back out, and none count until [onFoot].
     * Returns the updated session, or null when not recording.
     */
    @Synchronized
    fun inVehicle(clientId: String, since: Long): Session? {
        val s = session(clientId) ?: return null
        if (s.state != "recording") return null
        val m = moves.getOrPut(clientId) { Moves() }
        if (m.inVehicle) return s
        m.inVehicle = true
        val driven = m.steps.filter { it.first > since }.sumOf { it.second }
        update(clientId, ContentValues().apply { put("distance", (s.distance - driven).coerceAtLeast(0.0)) })
        return session(clientId)
    }

    /** On foot again since [since], after [inVehicle]: the metres moved since then count. */
    @Synchronized
    fun onFoot(clientId: String, since: Long): Session? {
        val s = session(clientId) ?: return null
        if (s.state != "recording") return null
        val m = moves[clientId] ?: return s
        if (!m.inVehicle) return s
        m.inVehicle = false
        val walked = m.steps.filter { it.first > since }.sumOf { it.second }
        update(clientId, ContentValues().apply { put("distance", s.distance + walked) })
        return session(clientId)
    }

    /** The walk's own line for the map on the walk screen: [id, segment, lat, lng] after a point id, usable fixes only. */
    @Synchronized
    fun track(clientId: String, after: Long, limit: Int): List<DoubleArray> =
        readableDatabase.rawQuery(
            "SELECT id, segment, lat, lng FROM point WHERE client_session_id = ? AND id > ? AND (accuracy IS NULL OR accuracy <= 50) ORDER BY id LIMIT ?",
            arrayOf(clientId, after.toString(), limit.toString()),
        ).use { c ->
            buildList { while (c.moveToNext()) add(doubleArrayOf(c.getLong(0).toDouble(), c.getInt(1).toDouble(), c.getDouble(2), c.getDouble(3))) }
        }

    @Synchronized
    fun unsyncedPoints(clientId: String, limit: Int): List<Point> =
        readableDatabase.query(
            "point", null, "client_session_id = ? AND synced = 0", arrayOf(clientId), null, null, "id", limit.toString()
        ).use { c ->
            buildList {
                while (c.moveToNext()) {
                    add(
                        Point(
                            id = c.getLong(c.getColumnIndexOrThrow("id")),
                            clientPointId = c.getString(c.getColumnIndexOrThrow("client_point_id")),
                            segment = c.getInt(c.getColumnIndexOrThrow("segment")),
                            seq = c.getLong(c.getColumnIndexOrThrow("seq")),
                            lat = c.getDouble(c.getColumnIndexOrThrow("lat")),
                            lng = c.getDouble(c.getColumnIndexOrThrow("lng")),
                            recordedAt = c.getLong(c.getColumnIndexOrThrow("recorded_at")),
                            accuracy = c.getColumnIndexOrThrow("accuracy").let { if (c.isNull(it)) null else c.getFloat(it) },
                            speed = c.getColumnIndexOrThrow("speed").let { if (c.isNull(it)) null else c.getFloat(it) },
                        )
                    )
                }
            }
        }

    /** The server accounted for every point of the batch (stored, duplicate or rejected). */
    @Synchronized
    fun markSynced(ids: List<Long>) {
        if (ids.isEmpty()) return
        writableDatabase.transaction {
            ids.chunked(500).forEach { chunk ->
                execSQL("UPDATE point SET synced = 1 WHERE id IN (${chunk.joinToString(",") { "?" }})", chunk.toTypedArray())
            }
        }
    }

    /** Finish was answered with POINTS_MISSING: send everything again (the server ignores duplicates). */
    @Synchronized
    fun resendAll(clientId: String) {
        writableDatabase.execSQL("UPDATE point SET synced = 0 WHERE client_session_id = ?", arrayOf(clientId))
    }

    @Synchronized
    fun pendingCount(): Long =
        readableDatabase.rawQuery("SELECT COUNT(*) FROM point WHERE synced = 0", null).use { it.moveToFirst(); it.getLong(0) }

    // ------------------------------------------------------------------ ops & settings

    @Synchronized
    fun ops(clientId: String): List<Op> =
        readableDatabase.query("op", null, "client_session_id = ?", arrayOf(clientId), null, null, "id").use { c ->
            buildList {
                while (c.moveToNext()) {
                    add(Op(c.getLong(c.getColumnIndexOrThrow("id")), c.getString(c.getColumnIndexOrThrow("kind")), c.getLong(c.getColumnIndexOrThrow("at"))))
                }
            }
        }

    @Synchronized
    fun dropOp(id: Long) {
        writableDatabase.delete("op", "id = ?", arrayOf(id.toString()))
    }

    @Synchronized
    fun get(key: String): String? =
        readableDatabase.query("kv", arrayOf("v"), "k = ?", arrayOf(key), null, null, null).use { if (it.moveToFirst()) it.getString(0) else null }

    @Synchronized
    fun set(key: String, value: String?) {
        if (value == null) {
            writableDatabase.delete("kv", "k = ?", arrayOf(key))
        } else {
            writableDatabase.insertWithOnConflict("kv", null, ContentValues().apply { put("k", key); put("v", value) }, SQLiteDatabase.CONFLICT_REPLACE)
        }
    }

    // ------------------------------------------------------------------ internals

    private fun SQLiteDatabase.addOp(clientId: String, kind: String, at: Long) {
        insertOrThrow("op", null, ContentValues().apply {
            put("client_session_id", clientId)
            put("kind", kind)
            put("at", at)
        })
    }

    private fun update(clientId: String, values: ContentValues) {
        writableDatabase.update("session", values, "client_session_id = ?", arrayOf(clientId))
    }

    private fun query(where: String, args: Array<String>, order: String?): List<Session> =
        readableDatabase.query("session", null, where, args, null, null, order).use { c ->
            fun long(col: String): Long? = c.getColumnIndexOrThrow(col).let { if (c.isNull(it)) null else c.getLong(it) }
            fun double(col: String): Double? = c.getColumnIndexOrThrow(col).let { if (c.isNull(it)) null else c.getDouble(it) }
            buildList {
                while (c.moveToNext()) {
                    add(
                        Session(
                            clientId = c.getString(c.getColumnIndexOrThrow("client_session_id")),
                            serverId = long("server_id"),
                            state = c.getString(c.getColumnIndexOrThrow("state")),
                            startedAt = long("started_at")!!,
                            finishedAt = long("finished_at"),
                            segment = long("segment")!!.toInt(),
                            nextSeq = long("next_seq")!!,
                            recorded = long("recorded")!!,
                            distance = double("distance")!!,
                            activeMs = long("active_ms")!!,
                            segmentStartedAt = long("segment_started_at"),
                            lastLat = double("last_lat"),
                            lastLng = double("last_lng"),
                            lastTs = long("last_ts"),
                            liveCheers = long("live_cheers") == 1L,
                        )
                    )
                }
            }
        }

    private inline fun <T> SQLiteDatabase.transaction(block: SQLiteDatabase.() -> T): T {
        beginTransaction()
        try {
            val result = block()
            setTransactionSuccessful()
            return result
        } finally {
            endTransaction()
        }
    }

    companion object {
        private const val LIVE_MAX_ACCURACY_M = 30f
        private const val LIVE_MAX_SPEED_MPS = 8.0
        private const val LIVE_MIN_STEP_M = 3.0
        private const val LIVE_REANCHOR_AFTER = 3
        /** Longer than any look back: the vehicle check's window and its RESET_MS at walking pace. */
        private const val LIVE_KEEP_MS = 10 * 60_000L

        @Volatile private var instance: WalkStore? = null

        /** The steps counted during a walk, kept until its finish is sent. */
        fun stepsKey(clientId: String) = "steps:$clientId"

        fun get(context: Context): WalkStore =
            instance ?: synchronized(this) { instance ?: WalkStore(context).also { instance = it } }
    }
}
