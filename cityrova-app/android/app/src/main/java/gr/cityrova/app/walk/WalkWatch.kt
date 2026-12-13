package gr.cityrova.app.walk

/**
 * Keeps an eye on a walk while it records, on the phone only (nothing is sent anywhere):
 *  - standing still: no move of more than STILL_M for ASK_MS asks "Still walking?". Left unanswered, and still
 *    not moving at END_MS, the walk ends by itself at the moment the walker stopped. "Keep going" stops the
 *    questions until the walker moves again.
 *  - a vehicle: the GPS's own speed above DOPPLER_MPS for DOPPLER_MS (it is right within seconds, so a car is
 *    seen after half a minute), or, on a phone that gives no speed, faster than walking (VEHICLE_MPS) over
 *    VEHICLE_MS on two fixes in a row. It says once that this will not count, with the time the drive began,
 *    so the live distance drops what it counted since then (the server cuts drives out anyway). After RESET_MS
 *    at walking pace it says the walker is on foot again, from when the slow pace began.
 * The figures match the server's (WalkProcessor): STILL_M is its STILL_R_M, VEHICLE_* its vehicle check.
 * Main thread only.
 */
class WalkWatch(fast: Boolean = false) {

    sealed class Event {
        /** Still since [since] (ms): ask. */
        data class Ask(val since: Long) : Event()
        /** Still since [since] and no answer: end the walk at that time. */
        data class End(val since: Long) : Event()
        /** In a vehicle since [since] (ms): its metres do not count. */
        data class Vehicle(val since: Long) : Event()
        /** On foot again since [since] (ms), after a vehicle. */
        data class Walking(val since: Long) : Event()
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
    private var speedSince: Long? = null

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

    fun onFix(lat: Double, lng: Double, at: Long, accuracy: Float?, speed: Float? = null): Event? {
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
        // The GPS's own speed: a car shows within half a minute. A stop at the lights starts the count again.
        if (speed != null) {
            if (speed > DOPPLER_MPS) {
                val since = speedSince ?: at.also { speedSince = it }
                slowSince = null
                if (!vehicleTold && at - since >= DOPPLER_MS) {
                    vehicleTold = true
                    event = Event.Vehicle(since)
                }
            } else {
                speedSince = null
            }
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
                    event = Event.Vehicle(driveStart())
                }
            } else if (speedSince == null) {
                val since = slowSince ?: at.also { slowSince = it }
                if (vehicleTold && at - since >= RESET_MS) {
                    vehicleTold = false
                    event = Event.Walking(since)
                }
            }
            wasFast = fastNow
        }
        return event
    }

    /**
     * Where the drive in the window began: the first fix from which the next-but-one is already faster than
     * walking, as the server trims its own windows, so the walking before it still counts.
     */
    private fun driveStart(): Long {
        for (k in 0 until fixes.size - 2) {
            val a = fixes[k]
            val b = fixes[k + 2]
            val dt = (b.at - a.at) / 1000.0
            if (dt > 0 && Geo.distance(a.lat, a.lng, b.lat, b.lng) / dt > VEHICLE_MPS) return a.at
        }
        return fixes.first().at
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
        speedSince = null
    }

    companion object {
        const val ASK_MS = 15 * 60_000L
        const val END_MS = 60 * 60_000L
        const val STILL_M = 50.0
        const val VEHICLE_MPS = 3.0
        const val VEHICLE_MS = 120_000L
        const val RESET_MS = 5 * 60_000L
        /** 16 km/h: a brisk jog at most, never a walk. */
        const val DOPPLER_MPS = 4.5f
        const val DOPPLER_MS = 30_000L
        private const val MAX_ACCURACY_M = 50f
    }
}
