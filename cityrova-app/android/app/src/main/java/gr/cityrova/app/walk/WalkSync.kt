package gr.cityrova.app.walk

import org.json.JSONArray
import org.json.JSONObject
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone

/**
 * Uploads what WalkStore holds, oldest walk first:
 *  1. creates the walk on the server (idempotent by client_session_id),
 *  2. uploads unsynced points in batches (idempotent by client_point_id),
 *  3. replays pause/resume/finish/cancel in order; finish goes only after every point is sent.
 * The token comes from the JavaScript side, which alone refreshes it (refresh tokens rotate, so
 * only one party may hold them). On 401 the loop stops and asks for a new token.
 */
class WalkSync(private val store: WalkStore) {

    enum class Result { OK, OFFLINE, AUTH_REQUIRED, NOT_CONFIGURED, ERROR }

    private class HttpResult(val status: Int, val json: JSONObject?)

    @Synchronized
    fun syncOnce(): Result {
        val base = store.get(KEY_API_BASE)?.trimEnd('/') ?: return Result.NOT_CONFIGURED
        val token = store.get(KEY_TOKEN) ?: return Result.AUTH_REQUIRED
        return try {
            var result = Result.OK
            for (session in store.unsent()) {
                val r = syncSession(base, token, session)
                if (r == Result.AUTH_REQUIRED) {
                    store.set(KEY_TOKEN, null)
                    return r
                }
                if (r != Result.OK) result = r
            }
            result
        } catch (e: IOException) {
            Result.OFFLINE
        }
    }

    private fun syncSession(base: String, token: String, start: WalkStore.Session): Result {
        var session = start
        if (session.state == "cancelling" && session.serverId == null) {
            store.done(session.clientId)
            return Result.OK
        }
        if (session.serverId == null) {
            val body = JSONObject()
                .put("client_session_id", session.clientId)
                .put("started_at", iso(session.startedAt))
                .put("live_cheers_enabled", session.liveCheers)
            val r = request("POST", "$base/walk-sessions", token, body)
            when (r.status) {
                200, 201 -> {
                    val id = r.json?.optJSONObject("data")?.optLong("id") ?: return Result.ERROR
                    store.setServerId(session.clientId, id)
                    session = store.session(session.clientId) ?: return Result.ERROR
                }
                401 -> return Result.AUTH_REQUIRED
                else -> return Result.ERROR // e.g. 409 SESSION_ACTIVE: another walk is still open on the server
            }
        }
        val serverId = session.serverId!!

        while (true) {
            val batch = store.unsyncedPoints(session.clientId, BATCH)
            if (batch.isEmpty()) break
            val points = JSONArray()
            batch.forEach { p ->
                points.put(
                    JSONObject()
                        .put("client_point_id", p.clientPointId)
                        .put("lat", p.lat)
                        .put("lng", p.lng)
                        .put("recorded_at", iso(p.recordedAt))
                        .put("sequence_number", p.seq)
                        .put("segment_number", p.segment)
                        .apply {
                            if (p.accuracy != null) put("accuracy", p.accuracy.toDouble())
                            if (p.speed != null) put("speed", p.speed.toDouble())
                        }
                )
            }
            // The phone's own running distance: buddies see it (rounded to 100 m) on the live-cheers banner.
            val liveDistance = store.session(session.clientId)?.distance ?: session.distance
            val r = request(
                "POST", "$base/walk-sessions/$serverId/points:batch", token,
                JSONObject().put("points", points).put("live_distance_meters", liveDistance.toLong()),
            )
            when {
                r.status == 200 -> store.markSynced(batch.map { it.id })
                r.status == 401 -> return Result.AUTH_REQUIRED
                r.status == 404 || errorCode(r) == "SESSION_CLOSED" -> {
                    // The server finished or removed this walk (e.g. interrupted after 24 h): nothing more to send.
                    store.done(session.clientId)
                    return Result.OK
                }
                else -> return Result.ERROR
            }
        }

        for (op in store.ops(session.clientId)) {
            val path = when (op.kind) {
                "pause", "resume", "finish", "cancel" -> "$base/walk-sessions/$serverId/${op.kind}"
                else -> { store.dropOp(op.id); continue }
            }
            val body = when (op.kind) {
                "finish" -> JSONObject().put("point_count", session.recorded).put("finished_at", iso(op.at)).apply {
                    store.get(WalkStore.stepsKey(session.clientId))?.toLongOrNull()?.let { put("step_count", it) }
                }
                "cancel" -> JSONObject()
                else -> JSONObject().put("at", iso(op.at))
            }
            val r = request("POST", path, token, body)
            if (r.status == 401) return Result.AUTH_REQUIRED
            when (op.kind) {
                "finish" -> when {
                    r.status == 200 || r.status == 202 -> {
                        store.set(KEY_LAST_FINISHED, serverId.toString())
                        store.done(session.clientId)
                        return Result.OK
                    }
                    errorCode(r) == "POINTS_MISSING" -> {
                        store.resendAll(session.clientId)
                        return Result.ERROR
                    }
                    r.status == 404 || r.status == 409 -> { store.done(session.clientId); return Result.OK }
                    else -> return Result.ERROR
                }
                "cancel" -> if (r.status in 200..299 || r.status == 404 || r.status == 409) {
                    store.done(session.clientId)
                    return Result.OK
                } else {
                    return Result.ERROR
                }
                else -> if (r.status in 200..299 || r.status == 409) store.dropOp(op.id) else return Result.ERROR
            }
        }
        return Result.OK
    }

    private fun errorCode(r: HttpResult): String? = r.json?.optJSONObject("error")?.optString("code")

    private fun request(method: String, url: String, token: String, body: JSONObject?): HttpResult {
        val conn = URL(url).openConnection() as HttpURLConnection
        try {
            conn.requestMethod = method
            conn.connectTimeout = 15_000
            conn.readTimeout = 30_000
            conn.setRequestProperty("Accept", "application/json")
            conn.setRequestProperty("Authorization", "Bearer $token")
            conn.setRequestProperty("Accept-Language", Locale.getDefault().language)
            if (body != null) {
                conn.doOutput = true
                conn.setRequestProperty("Content-Type", "application/json; charset=utf-8")
                conn.outputStream.use { it.write(body.toString().toByteArray(Charsets.UTF_8)) }
            }
            val status = conn.responseCode
            val stream = if (status >= 400) conn.errorStream else conn.inputStream
            val text = stream?.bufferedReader(Charsets.UTF_8)?.use { it.readText() }
            val json = try { if (text.isNullOrEmpty()) null else JSONObject(text) } catch (e: Exception) { null }
            return HttpResult(status, json)
        } finally {
            conn.disconnect()
        }
    }

    companion object {
        const val KEY_API_BASE = "api_base"
        const val KEY_TOKEN = "access_token"
        const val KEY_LAST_FINISHED = "last_finished_server_id"
        private const val BATCH = 200

        fun iso(ms: Long): String =
            SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss.SSS'Z'", Locale.US).apply { timeZone = TimeZone.getTimeZone("UTC") }.format(Date(ms))
    }
}
