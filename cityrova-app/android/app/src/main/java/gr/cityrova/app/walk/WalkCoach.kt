package gr.cityrova.app.walk

import android.content.Context
import android.media.AudioAttributes
import android.media.AudioFocusRequest
import android.media.AudioManager
import android.os.Bundle
import android.speech.tts.TextToSpeech
import android.speech.tts.UtteranceProgressListener
import org.json.JSONObject
import java.util.Locale
import kotlin.math.floor
import kotlin.math.roundToInt

/**
 * The voice coach: spoken updates during a walk, from the recorder service, so it keeps talking with the
 * screen off. The app sends the settings and every phrase already translated (setCoach); this class only
 * decides when to speak and fills in the numbers. It speaks through the phone's own text-to-speech, ducking
 * music while it talks, and sends nothing anywhere.
 *
 *  - every "km", "half" (500 m), "5min" or "10min": distance, time and average pace so far;
 *  - pause, resume and the end of the walk;
 *  - a locked place card within CARD_M of the walker, once per card per walk, at most every 2 minutes;
 *  - the race against your past self: with config.ghost {m, ms} (an earlier walk's distance and time), each
 *    update also says how far ahead or behind that walk's average pace you are, and once you pass its
 *    distance, whether you beat it. The race talks even with the coach itself off.
 *
 * Main thread only.
 */
class WalkCoach private constructor(private val context: Context) {

    private class Place(val lat: Double, val lng: Double, val kind: String, val rare: Boolean)

    private var config: JSONObject? = null
    private var places: List<Place> = emptyList()
    private var tts: TextToSpeech? = null
    private var ready = false
    private var language: String? = null
    private val waiting = ArrayDeque<String>()
    private val audio = context.getSystemService(AudioManager::class.java)
    private val debuggable = (context.applicationInfo.flags and android.content.pm.ApplicationInfo.FLAG_DEBUGGABLE) != 0
    private var focus: AudioFocusRequest? = null
    /** Utterances queued and not yet done: music comes back up when this reaches 0. */
    private var speaking = 0
    private val main = android.os.Handler(android.os.Looper.getMainLooper())

    // This walk's progress.
    private var walkId: String? = null
    private var lastStep: Long? = null
    private val told = HashSet<Int>()
    private var lastCardAt = 0L
    private var ghostDone = false

    /** The earlier walk to race: its distance (m) and time (ms), or null. */
    private var ghostM = 0.0
    private var ghostMs = 0L
    private fun racing(): Boolean = ghostM > 0 && ghostMs > 0
    private fun active(): Boolean = enabled() || racing()

    /** New settings from the app (a JSON object), kept so a restarted service still has them. */
    fun configure(json: String?) {
        config = json?.let { runCatching { JSONObject(it) }.getOrNull() }
        places = config?.optJSONArray("places")?.let { arr ->
            (0 until arr.length()).mapNotNull { i ->
                val p = arr.optJSONArray(i) ?: return@mapNotNull null
                Place(p.optDouble(0), p.optDouble(1), p.optString(2), p.optInt(3) == 1)
            }
        } ?: emptyList()
        lastStep = null
        ghostM = config?.optJSONObject("ghost")?.optDouble("m", 0.0) ?: 0.0
        ghostMs = config?.optJSONObject("ghost")?.optLong("ms", 0L) ?: 0L
        language = config?.optString("lang", "el")
        if (active()) prepare() else stopSpeaking()
    }

    fun enabled(): Boolean = config?.optBoolean("enabled", false) == true

    private fun phrase(key: String): String = config?.optJSONObject("phrases")?.optString(key, "") ?: ""

    /** Called with every status update while a walk runs. */
    fun onUpdate(s: WalkStore.Session, lat: Double?, lng: Double?) {
        if (walkId != s.clientId) {
            walkId = s.clientId
            lastStep = null
            told.clear()
            ghostDone = false
        }
        if (!active() || s.state != "recording") return
        val elapsed = s.elapsedMs(System.currentTimeMillis())
        val every = config?.optString("every", "km") ?: "km"
        val step = when (every) {
            "half" -> floor(s.distance / 500.0).toLong()
            "5min" -> elapsed / 300_000L
            "10min" -> elapsed / 600_000L
            else -> floor(s.distance / 1000.0).toLong()
        }
        val previous = lastStep
        lastStep = step
        // The first update of a walk (or after a restart) only notes where we are: nothing is repeated.
        if (previous != null && step > previous) {
            val race = if (racing() && !ghostDone && s.distance < ghostM) ghost(s.distance, elapsed) else ""
            speak(((if (enabled()) split(s.distance, elapsed) else "") + " " + race).trim())
        }
        // Past the earlier walk's distance: did we get here sooner?
        if (racing() && !ghostDone && s.distance >= ghostM) {
            ghostDone = true
            speak(phrase(if (elapsed <= ghostMs) "ghost_won" else "ghost_lost"))
        }
        if (enabled() && lat != null && lng != null && config?.optBoolean("cards", true) != false) {
            nearCard(lat, lng)
        }
    }

    private fun nearCard(lat: Double, lng: Double) {
        val now = System.currentTimeMillis()
        if (now - lastCardAt < CARD_GAP_MS) return
        var best: Int? = null
        var bestM = Double.MAX_VALUE
        places.forEachIndexed { i, p ->
            if (i in told) return@forEachIndexed
            val m = Geo.distance(lat, lng, p.lat, p.lng)
            if (m > CARD_M) return@forEachIndexed
            // A rare card wins over a closer common one.
            val current = best?.let { places[it] }
            if (current == null || (p.rare && !current.rare) || (p.rare == current.rare && m < bestM)) {
                best = i
                bestM = m
            }
        }
        val i = best ?: return
        told.add(i)
        lastCardAt = now
        val p = places[i]
        val metres = ((bestM / 10.0).roundToInt() * 10).coerceAtLeast(10)
        speak(phrase(if (p.rare) "card_rare" else "card").replace("{m}", metres.toString()).replace("{kind}", p.kind))
    }

    /** "40 seconds ahead of your past self." At the same distance, the earlier walk's average pace would have taken this long. */
    private fun ghost(metres: Double, elapsedMs: Long): String {
        if (metres < 100) return ""
        val expected = metres / ghostM * ghostMs
        val diffS = ((expected - elapsedMs) / 1000.0).roundToInt()
        if (kotlin.math.abs(diffS) < 5) return phrase("ghost_even")
        val a = kotlin.math.abs(diffS)
        val amount = if (a < 60) phrase("sec_many").replace("{n}", a.toString())
            else minutes(a * 1000L) + (if (a % 60 >= 10) " " + phrase("sec_many").replace("{n}", (a % 60).toString()) else "")
        return phrase(if (diffS > 0) "ghost_ahead" else "ghost_behind").replace("{t}", amount)
    }

    fun onPaused() { if (enabled()) speak(phrase("paused")) }

    fun onResumed() { if (enabled()) speak(phrase("resumed")) }

    fun onFinished(s: WalkStore.Session?) {
        if (enabled() && s != null) {
            speak(phrase("finished").replace("{dist}", distance(s.distance)).replace("{time}", minutes(s.elapsedMs(System.currentTimeMillis()))))
        }
        walkId = null
        lastStep = null
        told.clear()
        ghostDone = false
    }

    /** "2 kilometres, 23 minutes. Pace 11 and 30 per kilometre." from the app's phrases. */
    private fun split(metres: Double, elapsedMs: Long): String {
        var text = phrase("split").replace("{dist}", distance(metres)).replace("{time}", minutes(elapsedMs))
        val pace = if (metres >= 200) (elapsedMs / 1000.0) / (metres / 1000.0) else null
        text = text.replace("{pace}", pace?.let {
            val total = it.roundToInt()
            phrase("pace").replace("{pm}", (total / 60).toString()).replace("{ps}", (total % 60).toString())
        } ?: "")
        return text.trim()
    }

    private fun distance(metres: Double): String {
        val km = (metres / 100.0).roundToInt() / 10.0
        if (km == 1.0) return phrase("km_one")
        val n = if (km % 1.0 == 0.0) km.toInt().toString() else String.format(Locale.ROOT, "%.1f", km).replace(".", config?.optString("decimal", ".") ?: ".")
        return phrase("km_many").replace("{n}", n)
    }

    private fun minutes(ms: Long): String {
        val m = (ms / 60_000L).coerceAtLeast(0)
        return if (m == 1L) phrase("min_one") else phrase("min_many").replace("{n}", m.toString())
    }

    // ------------------------------------------------------------------ speech

    /** Speaks a line now (the app's "Try it" button uses this too). */
    fun say(text: String, lang: String?) {
        lang?.let { language = it; if (ready) setLanguage(it) }
        speak(text)
    }

    private fun prepare() {
        if (tts == null) {
            tts = TextToSpeech(context.applicationContext) { status ->
                ready = status == TextToSpeech.SUCCESS
                if (ready) {
                    tts?.setAudioAttributes(ATTRIBUTES)
                    tts?.setOnUtteranceProgressListener(object : UtteranceProgressListener() {
                        override fun onStart(utteranceId: String?) {}
                        override fun onDone(utteranceId: String?) { main.post { utteranceEnded() } }
                        @Deprecated("Deprecated in Java")
                        override fun onError(utteranceId: String?) { main.post { utteranceEnded() } }
                    })
                    setLanguage(language ?: "el")
                    while (waiting.isNotEmpty()) speak(waiting.removeFirst())
                } else {
                    waiting.clear()
                }
            }
        } else if (ready) {
            setLanguage(language ?: "el")
        }
    }

    private fun setLanguage(lang: String) {
        language = lang
        tts?.language = if (lang == "en") Locale.UK else Locale("el", "GR")
    }

    private fun speak(text: String) {
        if (text.isBlank()) return
        if (debuggable) android.util.Log.d("WalkCoach", text)
        if (tts == null) prepare()
        if (!ready) {
            if (waiting.size < 3) waiting.addLast(text)
            return
        }
        if (focus == null) {
            val request = AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN_TRANSIENT_MAY_DUCK)
                .setAudioAttributes(ATTRIBUTES)
                .build()
            focus = request
            audio?.requestAudioFocus(request)
        }
        val result = tts?.speak(text, TextToSpeech.QUEUE_ADD, Bundle(), "coach-" + System.nanoTime())
        if (result == TextToSpeech.SUCCESS) speaking++ else if (speaking == 0) releaseFocus()
    }

    private fun utteranceEnded() {
        speaking = (speaking - 1).coerceAtLeast(0)
        if (speaking == 0) releaseFocus()
    }

    private fun releaseFocus() {
        focus?.let { audio?.abandonAudioFocusRequest(it) }
        focus = null
    }

    private fun stopSpeaking() {
        tts?.stop()
        speaking = 0
        releaseFocus()
    }

    /** Frees the speech engine when the recorder service goes away. */
    fun shutdown() {
        tts?.shutdown()
        tts = null
        ready = false
        focus?.let { audio?.abandonAudioFocusRequest(it) }
        focus = null
    }

    companion object {
        const val KEY = "coach"
        /** A locked card this close is announced. */
        private const val CARD_M = 120.0
        /** At most one card announcement this often: an old town can have a sight every 30 metres. */
        private const val CARD_GAP_MS = 120_000L
        private val ATTRIBUTES: AudioAttributes = AudioAttributes.Builder()
            .setUsage(AudioAttributes.USAGE_ASSISTANCE_NAVIGATION_GUIDANCE)
            .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH)
            .build()

        @Volatile private var instance: WalkCoach? = null

        /** The one coach, with its settings read from the store the first time. */
        fun get(context: Context, store: WalkStore): WalkCoach =
            instance ?: synchronized(this) {
                instance ?: WalkCoach(context.applicationContext).also {
                    it.configure(store.get(KEY))
                    instance = it
                }
            }
    }
}
