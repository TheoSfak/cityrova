package gr.cityrova.app.walk

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class WalkWatchTest {

    private val metrePerLat = 1.0 / 111_195.0

    /** Feeds fixes every 3 s heading north at [mps], from [lat], [at]; returns the first vehicle-ish event. */
    private fun run(w: WalkWatch, lat: Double, at: Long, seconds: Int, mps: Double, withSpeed: Boolean): Triple<Double, Long, WalkWatch.Event?> {
        var la = lat
        var t = at
        var first: WalkWatch.Event? = null
        repeat(seconds / 3) {
            la += mps * 3 * metrePerLat
            t += 3_000
            val e = w.onFix(la, 25.13, t, 8f, if (withSpeed) mps.toFloat() else null)
            if (first == null && (e is WalkWatch.Event.Vehicle || e is WalkWatch.Event.Walking)) first = e
        }
        return Triple(la, t, first)
    }

    @Test
    fun carIsSeenWithinHalfAMinuteFromTheGpsSpeed() {
        val w = WalkWatch()
        // ~50 m on foot, then a car at 30 km/h.
        val (lat, walkEnd, none) = run(w, 35.33, 0L, 39, 1.3, true)
        assertNull(none)
        val (_, _, e) = run(w, lat, walkEnd, 60, 8.3, true)
        assertNotNull(e)
        e as WalkWatch.Event.Vehicle
        assertEquals(walkEnd + 3_000, e.since) // the first fast fix, not before
    }

    @Test
    fun withoutGpsSpeedTheDriveStillStartsWhereItBegan() {
        val w = WalkWatch()
        val (lat, walkEnd, _) = run(w, 35.33, 0L, 60, 1.3, false)
        val (_, _, e) = run(w, lat, walkEnd, 300, 8.3, false)
        e as WalkWatch.Event.Vehicle
        assertTrue("since ${e.since} vs walk end $walkEnd", e.since >= walkEnd - 6_000 && e.since <= walkEnd + 3_000)
    }

    @Test
    fun aBriskWalkOrAShortJogIsNotACar() {
        val w = WalkWatch()
        val (lat, t, a) = run(w, 35.33, 0L, 600, 1.8, true)
        assertNull(a)
        val (_, _, b) = run(w, lat, t, 21, 5.0, true) // a 20-second dash
        assertNull(b)
    }

    @Test
    fun onFootAgainAfterTheCar() {
        val w = WalkWatch()
        val (lat, t, _) = run(w, 35.33, 0L, 120, 8.3, true)
        assertEquals("vehicle", w.state)
        val (_, _, e) = run(w, lat, t, 600, 1.3, true)
        assertTrue(e is WalkWatch.Event.Walking)
        assertNull(w.state)
    }
}
