package gr.cityrova.app.walk

/**
 * Keeps an eye on a walk while it records, on the phone only (nothing is sent anywhere):
 *  - standing still: no move of more than STILL_M for ASK_MS asks "Still walking?". Left unanswered, and still
 *    not moving at END_MS, the walk ends by itself at the moment the walker stopped. "Keep going" stops the
 *    questions until the walker moves again.
 *  - a vehicle: faster than walking (VEHICLE_MPS) over VEHICLE_MS, on two fixes in a row, says once that this
 *    will not count (the server cuts drives out anyway). It may say so again after RESET_MS at walking pace.
 * The figures match the server's (WalkProcessor): STILL_M is its STILL_R_M, VEHICLE_* its vehicle check.
 * Main thread only.
 */
class WalkWatch(fast: Boolean = false) {

    sealed class Event {
        /** Still since [since] (ms): ask. */
        data class Ask(val since: Long) : Event()
        /** Still since [since] and no answer: end the walk at that time. */
        data class End(val since: Long) : Event()
        object Vehicle : Event()
        /** Moving again after a question: take it back. */
        object Moving : Event()
    }

    private class Fix(val lat: Double, val lng: Double, val at: Long)

    private val askMs = if (fast) 60_000L else ASK_MS
    private val endMs = if (fast) 180_000L else END_MS

    private var anchor: Fix? = null
    private var asked = false
    private var kept = false
    private val fixes = ArrayDeque<Fix>()
    private var wasFast = false
    private var vehicleTold = false
    private var slowSince: Long? = null

    /** "still" while a question is open, "vehicle" after a drive was noticed, otherwise null. */
    val state: String?
        get() = when {
            asked && !kept -> "still"
            vehicleTold -> "vehicle"
            else -> null
        }

    /** When the walker stopped, while a question is open. */
    val stillSince: Long?
        get() = if (asked && !kept) anchor?.at else null

    fun onFix(lat: Double, lng: Double, at: Long, accuracy: Float?): Event? {
        if (accuracy != null && accuracy > MAX_ACCURACY_M) return null
        val fix = Fix(lat, lng, at)
        var event: Event? = null
        val a = anchor
        if (a == null || Geo.distance(a.lat, a.lng, lat, lng) > STILL_M) {
            if (asked && !kept) event = Event.Moving
            anchor = fix
            asked = false
            kept = false
        }
        // Faster than walking over the last two minutes?
        fixes.addLast(fix)
        while (fixes.size > 2 && at - fixes[1].at >= VEHICLE_MS) fixes.removeFirst()
        val start = fixes.first()
        val dt = (at - start.at) / 1000.0
        if (dt * 1000 >= VEHICLE_MS) {
            val fastNow = Geo.distance(start.lat, start.lng, lat, lng) / dt > VEHICLE_MPS
            if (fastNow) {
                slowSince = null
                if (wasFast && !vehicleTold) {
                    vehicleTold = true
                    event = Event.Vehicle
                }
            } else {
                val since = slowSince ?: at.also { slowSince = it }
                if (vehicleTold && at - since >= RESET_MS) vehicleTold = false
            }
            wasFast = fastNow
        }
        return event
    }

    /** Called every few seconds while recording, also when no fix arrives. */
    fun onTick(now: Long): Event? {
        val a = anchor ?: return null
        if (kept) return null
        val idle = now - a.at
        if (!asked && idle >= askMs) {
            asked = true
            return Event.Ask(a.at)
        }
        if (asked && idle >= endMs) return Event.End(a.at)
        return null
    }

    /** "Keep going": no more questions until the walker moves on. */
    fun keep() {
        kept = true
    }

    /** A new walk, a pause, a resume or the end. */
    fun reset() {
        anchor = null
        asked = false
        kept = false
        fixes.clear()
        wasFast = false
        vehicleTold = false
        slowSince = null
    }

    companion object {
        const val ASK_MS = 15 * 60_000L
        const val END_MS = 60 * 60_000L
        const val STILL_M = 50.0
        const val VEHICLE_MPS = 3.0
        const val VEHICLE_MS = 120_000L
        const val RESET_MS = 5 * 60_000L
        private const val MAX_ACCURACY_M = 50f
    }
}
