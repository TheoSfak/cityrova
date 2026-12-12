// NOT YET COMPILED: written on Windows without Xcode. Build and test on a Mac before release
// (docs/IOS_RELEASE.md). Port of android/.../walk/WalkCoach.kt; keep the two in step.

import AVFoundation
import Foundation

/**
 * The voice coach: spoken updates during a walk, from the recorder, so it keeps talking with the screen
 * off (the "audio" background mode, next to "location"). The app sends the settings and every phrase
 * already translated (setCoach); this class only decides when to speak and fills in the numbers. It speaks
 * through the phone's own speech synthesis, ducking music while it talks, and sends nothing anywhere.
 *
 *  - every "km", "half" (500 m), "5min" or "10min": distance, time and average pace so far;
 *  - pause, resume and the end of the walk;
 *  - a locked place card within cardM of the walker, once per card per walk, at most every 2 minutes.
 *
 * Main thread only.
 */
final class WalkCoach: NSObject, AVSpeechSynthesizerDelegate {

    static let key = "coach"
    static let shared = WalkCoach()

    private struct Place { let lat: Double; let lng: Double; let kind: String; let rare: Bool }

    private static let cardM = 120.0
    /// At most one card announcement this often: an old town can have a sight every 30 metres.
    private static let cardGapMs: Int64 = 120_000

    private let synth = AVSpeechSynthesizer()
    private var config: [String: Any] = [:]
    private var places: [Place] = []
    private var language = "el"
    private var loaded = false

    // This walk's progress.
    private var walkId: String?
    private var lastStep: Int64?
    private var told = Set<Int>()
    private var lastCardAt: Int64 = 0
    private var ghostDone = false
    /// The race against your past self: an earlier walk's distance (m) and time (ms); it talks even with the coach off.
    private var ghostM: Double { ((config["ghost"] as? [String: Any])?["m"] as? NSNumber)?.doubleValue ?? 0 }
    private var ghostMs: Int64 { ((config["ghost"] as? [String: Any])?["ms"] as? NSNumber)?.int64Value ?? 0 }
    private var racing: Bool { ghostM > 0 && ghostMs > 0 }
    private var active: Bool { enabled || racing }

    private override init() {
        super.init()
        synth.delegate = self
    }

    /// Reads the saved settings the first time (a relaunched app still has them).
    func loadIfNeeded() {
        guard !loaded else { return }
        loaded = true
        configure(WalkStore.shared.get(Self.key))
    }

    /// New settings from the app (a JSON object), kept so a restarted app still has them.
    func configure(_ json: String?) {
        loaded = true
        config = json.flatMap { $0.data(using: .utf8) }.flatMap { try? JSONSerialization.jsonObject(with: $0) as? [String: Any] } ?? [:]
        places = (config["places"] as? [[Any]] ?? []).compactMap { p in
            guard p.count >= 4, let lat = p[0] as? Double, let lng = p[1] as? Double else { return nil }
            return Place(lat: lat, lng: lng, kind: p[2] as? String ?? "", rare: (p[3] as? Int ?? 0) == 1)
        }
        language = config["lang"] as? String ?? "el"
        lastStep = nil
        if !active { synth.stopSpeaking(at: .immediate) }
    }

    var enabled: Bool { config["enabled"] as? Bool ?? false }

    private func phrase(_ key: String) -> String { (config["phrases"] as? [String: String])?[key] ?? "" }

    /// Called with every status update while a walk runs.
    func onUpdate(_ s: WalkStore.Session, lat: Double?, lng: Double?) {
        loadIfNeeded()
        if walkId != s.clientId {
            walkId = s.clientId
            lastStep = nil
            told.removeAll()
            ghostDone = false
        }
        guard active, s.state == "recording" else { return }
        let elapsed = s.elapsedMs(nowMs())
        let step: Int64
        switch config["every"] as? String ?? "km" {
        case "half": step = Int64((s.distance / 500).rounded(.down))
        case "5min": step = elapsed / 300_000
        case "10min": step = elapsed / 600_000
        default: step = Int64((s.distance / 1000).rounded(.down))
        }
        let previous = lastStep
        lastStep = step
        // The first update of a walk (or after a relaunch) only notes where we are: nothing is repeated.
        if let previous, step > previous {
            let race = racing && !ghostDone && s.distance < ghostM ? ghost(s.distance, elapsed) : ""
            speak(((enabled ? split(s.distance, elapsed) : "") + " " + race).trimmingCharacters(in: .whitespaces))
        }
        // Past the earlier walk's distance: did we get here sooner?
        if racing && !ghostDone && s.distance >= ghostM {
            ghostDone = true
            speak(phrase(elapsed <= ghostMs ? "ghost_won" : "ghost_lost"))
        }
        if enabled, let lat, let lng, (config["cards"] as? Bool ?? true) {
            nearCard(lat, lng)
        }
    }

    private func nearCard(_ lat: Double, _ lng: Double) {
        let now = nowMs()
        guard now - lastCardAt >= Self.cardGapMs else { return }
        var best: Int?
        var bestM = Double.greatestFiniteMagnitude
        for (i, p) in places.enumerated() where !told.contains(i) {
            let m = Geo.distance(lat, lng, p.lat, p.lng)
            guard m <= Self.cardM else { continue }
            // A rare card wins over a closer common one.
            let current = best.map { places[$0] }
            if current == nil || (p.rare && !current!.rare) || (p.rare == current!.rare && m < bestM) {
                best = i
                bestM = m
            }
        }
        guard let i = best else { return }
        told.insert(i)
        lastCardAt = now
        let metres = max(10, Int((bestM / 10).rounded()) * 10)
        speak(phrase(places[i].rare ? "card_rare" : "card").replacingOccurrences(of: "{m}", with: String(metres)).replacingOccurrences(of: "{kind}", with: places[i].kind))
    }

    /// "40 seconds ahead of your past self": at this distance, the earlier walk's average pace would have taken this long.
    private func ghost(_ metres: Double, _ elapsedMs: Int64) -> String {
        guard metres >= 100 else { return "" }
        let expected = metres / ghostM * Double(ghostMs)
        let diffS = Int(((expected - Double(elapsedMs)) / 1000).rounded())
        if abs(diffS) < 5 { return phrase("ghost_even") }
        let a = abs(diffS)
        let amount = a < 60 ? phrase("sec_many").replacingOccurrences(of: "{n}", with: String(a))
            : minutes(Int64(a) * 1000) + (a % 60 >= 10 ? " " + phrase("sec_many").replacingOccurrences(of: "{n}", with: String(a % 60)) : "")
        return phrase(diffS > 0 ? "ghost_ahead" : "ghost_behind").replacingOccurrences(of: "{t}", with: amount)
    }

    func onPaused() { loadIfNeeded(); if enabled { speak(phrase("paused")) } }

    func onResumed() { loadIfNeeded(); if enabled { speak(phrase("resumed")) } }

    func onFinished(_ s: WalkStore.Session?) {
        loadIfNeeded()
        if enabled, let s {
            speak(phrase("finished").replacingOccurrences(of: "{dist}", with: distance(s.distance)).replacingOccurrences(of: "{time}", with: minutes(s.elapsedMs(nowMs()))))
        }
        walkId = nil
        lastStep = nil
        told.removeAll()
        ghostDone = false
    }

    private func split(_ metres: Double, _ elapsedMs: Int64) -> String {
        var text = phrase("split").replacingOccurrences(of: "{dist}", with: distance(metres)).replacingOccurrences(of: "{time}", with: minutes(elapsedMs))
        var paceText = ""
        if metres >= 200 {
            let total = Int(((Double(elapsedMs) / 1000) / (metres / 1000)).rounded())
            paceText = phrase("pace").replacingOccurrences(of: "{pm}", with: String(total / 60)).replacingOccurrences(of: "{ps}", with: String(total % 60))
        }
        text = text.replacingOccurrences(of: "{pace}", with: paceText)
        return text.trimmingCharacters(in: .whitespaces)
    }

    private func distance(_ metres: Double) -> String {
        let km = (metres / 100).rounded() / 10
        if km == 1 { return phrase("km_one") }
        let n = km.truncatingRemainder(dividingBy: 1) == 0
            ? String(Int(km))
            : String(format: "%.1f", locale: Locale(identifier: "en_US_POSIX"), km).replacingOccurrences(of: ".", with: config["decimal"] as? String ?? ".")
        return phrase("km_many").replacingOccurrences(of: "{n}", with: n)
    }

    private func minutes(_ ms: Int64) -> String {
        let m = max(0, ms / 60_000)
        return m == 1 ? phrase("min_one") : phrase("min_many").replacingOccurrences(of: "{n}", with: String(m))
    }

    // ------------------------------------------------------------------ speech

    /// Speaks a line now (the app's "Try it" button uses this too).
    func say(_ text: String, lang: String?) {
        if let lang { language = lang }
        speak(text)
    }

    private func speak(_ text: String) {
        guard !text.trimmingCharacters(in: .whitespaces).isEmpty else { return }
        let session = AVAudioSession.sharedInstance()
        try? session.setCategory(.playback, mode: .voicePrompt, options: [.duckOthers, .interruptSpokenAudioAndMixWithOthers])
        try? session.setActive(true)
        let u = AVSpeechUtterance(string: text)
        u.voice = AVSpeechSynthesisVoice(language: language == "en" ? "en-GB" : "el-GR")
        synth.speak(u)
    }

    func speechSynthesizer(_ synthesizer: AVSpeechSynthesizer, didFinish utterance: AVSpeechUtterance) {
        guard !synthesizer.isSpeaking else { return }
        // Music comes back to full volume.
        try? AVAudioSession.sharedInstance().setActive(false, options: .notifyOthersOnDeactivation)
    }
}
