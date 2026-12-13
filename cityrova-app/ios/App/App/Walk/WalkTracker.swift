// NOT YET COMPILED: written on Windows without Xcode. Build and test on a Mac before release
// (docs/IOS_RELEASE.md). Counterpart of android/.../walk/WalkTrackingService.kt.

import CoreLocation
import UIKit
import UserNotifications

/**
 * Records GPS during a walk the user started (spec §4.7), also with the screen off: "When In Use"
 * permission plus the "location" background mode, with the blue status-bar indicator always shown
 * while recording (iOS's visible sign, as the notification is on Android). No "Always" permission is
 * asked for, and nothing runs between walks. Every fix goes to SQLite first; a timer uploads in the
 * background whenever there is a network and a token.
 *
 * Sampling adapts like on Android: a fix every 3 s while moving, every 10 s when the last fixes sit
 * within a few metres. Everything here runs on the main thread; the store and sync run on `io`.
 * WalkWatch (at the end of this file) asks "Still walking?" after 15 minutes without moving, ends a forgotten
 * walk after an hour, and says once when the walker seems to be in a vehicle; the app shows the buttons.
 */
final class WalkTracker: NSObject, CLLocationManagerDelegate {

    enum Action { case start, pause, resume, finish, cancel, sync, recover }

    static let shared = WalkTracker()

    /// Set by the Capacitor plugin while the app is alive. Called on the main thread.
    var listener: (([String: Any]) -> Void)?
    var authListener: (() -> Void)?

    let io = DispatchQueue(label: "gr.cityrova.walk.io")

    private static let movingInterval: TimeInterval = 3
    private static let stillInterval: TimeInterval = 10
    private static let stillWindow = 6
    private static let stillRadiusM = 8.0
    private static let tickSeconds: TimeInterval = 5
    private static let syncSeconds: TimeInterval = 20
    private static let alertId = "walk-watch"

    private let store = WalkStore.shared
    private let sync = WalkSync.shared
    private let manager = CLLocationManager()
    private var clientId: String?
    private var stationary = false
    private var updating = false
    private var recent: [CLLocation] = []
    private var lastKeptAt: Date?
    private var lastSync: WalkSync.Result = .ok
    private var stopWhenSent = false
    private var ticker: Timer?
    private var syncTimer: Timer?
    private var backgroundTask: UIBackgroundTaskIdentifier = .invalid
    private let watch = WalkWatch()

    private override init() {
        super.init()
        manager.delegate = self
        manager.activityType = .fitness
        manager.desiredAccuracy = kCLLocationAccuracyBest
        manager.distanceFilter = kCLDistanceFilterNone
        manager.pausesLocationUpdatesAutomatically = false
        manager.showsBackgroundLocationIndicator = true
    }

    /// Main thread only.
    func handle(_ action: Action) {
        io.async {
            let active = self.store.active()
            DispatchQueue.main.async { self.apply(action, active) }
        }
    }

    private func apply(_ action: Action, _ active: WalkStore.Session?) {
        switch action {
        case .start, .resume, .recover:
            guard let active else {
                // Nothing to record; still flush anything waiting.
                stopWhenSent = true
                beginBackgroundTask()
                syncNow()
                return
            }
            clientId = active.clientId
            if action != .recover { watch.reset(); cancelAlert() }
            if action == .resume { WalkCoach.shared.onResumed() }
            if active.state == "recording" { startUpdates() } else { stopUpdates() }
            startTimers()
        case .pause:
            watch.reset()
            cancelAlert()
            WalkCoach.shared.onPaused()
            stopUpdates()
            syncNow()
        case .finish, .cancel:
            watch.reset()
            cancelAlert()
            stopUpdates()
            if action == .finish, let id = clientId {
                io.async {
                    let s = self.store.session(id)
                    DispatchQueue.main.async { WalkCoach.shared.onFinished(s) }
                }
            } else {
                WalkCoach.shared.onFinished(nil)
            }
            clientId = nil
            ticker?.invalidate()
            ticker = nil
            stopWhenSent = true
            // Without location updates iOS suspends the app soon after it leaves the screen:
            // ask for the few extra seconds the upload needs.
            beginBackgroundTask()
            syncNow()
        case .sync:
            syncNow()
        }
    }

    // ------------------------------------------------------------------ location

    private func startUpdates() {
        let status = manager.authorizationStatus
        guard status == .authorizedWhenInUse || status == .authorizedAlways else {
            listener?(statusOf(nil, problem: "permission"))
            return
        }
        manager.allowsBackgroundLocationUpdates = true
        if !updating {
            manager.startUpdatingLocation()
            updating = true
        }
    }

    private func stopUpdates() {
        if updating { manager.stopUpdatingLocation() }
        manager.allowsBackgroundLocationUpdates = false
        updating = false
        recent.removeAll()
        lastKeptAt = nil
    }

    func locationManager(_ manager: CLLocationManager, didUpdateLocations locations: [CLLocation]) {
        guard let id = clientId else { return }
        let interval = (stationary ? Self.stillInterval : Self.movingInterval) - 0.5
        var kept: [CLLocation] = []
        for loc in locations where loc.horizontalAccuracy >= 0 {
            if let last = lastKeptAt, loc.timestamp.timeIntervalSince(last) < interval { continue }
            lastKeptAt = loc.timestamp
            kept.append(loc)
        }
        guard !kept.isEmpty else { return }
        io.async {
            var session: WalkStore.Session?
            for loc in kept {
                session = self.store.addPoint(
                    id,
                    lat: loc.coordinate.latitude, lng: loc.coordinate.longitude,
                    at: Int64(loc.timestamp.timeIntervalSince1970 * 1000),
                    accuracy: loc.horizontalAccuracy,
                    speed: loc.speed >= 0 ? loc.speed : nil
                ) ?? session
            }
            DispatchQueue.main.async {
                kept.forEach { self.remember($0) }
                for loc in kept {
                    let at = Int64(loc.timestamp.timeIntervalSince1970 * 1000)
                    if let event = self.watch.onFix(lat: loc.coordinate.latitude, lng: loc.coordinate.longitude, at: at, accuracy: loc.horizontalAccuracy, speed: loc.speed >= 0 ? loc.speed : nil) {
                        self.onWatch(event)
                    }
                }
                if let session { self.publish(session, fix: kept.last) }
            }
        }
    }

    func locationManagerDidChangeAuthorization(_ manager: CLLocationManager) {
        let status = manager.authorizationStatus
        if updating && status != .authorizedWhenInUse && status != .authorizedAlways {
            stopUpdates()
            listener?(statusOf(nil, problem: "permission"))
        }
    }

    func locationManager(_ manager: CLLocationManager, didFailWithError error: Error) {
        // kCLErrorLocationUnknown is temporary: iOS keeps trying. A denial arrives as an authorization change.
    }

    /// Switches between moving and still sampling from the spread of the last fixes.
    private func remember(_ loc: CLLocation) {
        recent.append(loc)
        if recent.count > Self.stillWindow { recent.removeFirst(recent.count - Self.stillWindow) }
        guard recent.count == Self.stillWindow, let first = recent.first else { return }
        stationary = recent.allSatisfy { $0.distance(from: first) <= Self.stillRadiusM }
    }

    // ------------------------------------------------------------------ sync & status

    private func startTimers() {
        ticker?.invalidate()
        ticker = Timer.scheduledTimer(withTimeInterval: Self.tickSeconds, repeats: true) { [weak self] _ in
            guard let self, let id = self.clientId else { return }
            if self.updating, let event = self.watch.onTick(now: nowMs()) { self.onWatch(event) }
            self.io.async {
                if let s = self.store.session(id) { DispatchQueue.main.async { self.publish(s) } }
            }
        }
        if syncTimer == nil {
            syncTimer = Timer.scheduledTimer(withTimeInterval: Self.syncSeconds, repeats: true) { [weak self] _ in self?.syncNow() }
        }
    }

    private func stopTimers() {
        ticker?.invalidate()
        ticker = nil
        syncTimer?.invalidate()
        syncTimer = nil
    }

    private func syncNow() {
        io.async {
            let r = self.sync.syncOnce()
            let pending = self.store.pendingCount()
            let unsent = !self.store.unsent().isEmpty
            DispatchQueue.main.async {
                self.lastSync = r
                if r == .auth_required { self.authListener?() }
                if let id = self.clientId {
                    self.io.async {
                        if let s = self.store.session(id) { DispatchQueue.main.async { self.publish(s) } }
                    }
                    return
                }
                self.listener?(self.statusOf(nil, problem: nil, pending: pending))
                guard self.stopWhenSent else { return }
                if !unsent || r != .ok {
                    // Everything is sent, or we are offline: the next app start (or walk) sends the rest.
                    self.stopWhenSent = false
                    self.stopTimers()
                    self.endBackgroundTask()
                } else {
                    self.syncNow()
                }
            }
        }
    }

    private func publish(_ s: WalkStore.Session, fix: CLLocation? = nil) {
        listener?(statusOf(s, problem: nil))
        WalkCoach.shared.onUpdate(s, lat: fix?.coordinate.latitude, lng: fix?.coordinate.longitude)
    }

    private func statusOf(_ s: WalkStore.Session?, problem: String?, pending: Int64? = nil) -> [String: Any] {
        var out: [String: Any] = [
            "state": s?.state ?? "idle",
            "elapsedMs": s?.elapsedMs(nowMs()) ?? 0,
            "distanceMeters": s?.distance ?? 0.0,
            "points": s?.recorded ?? 0,
            "segment": s?.segment ?? 0,
            "sync": lastSync.rawValue,
            "sampling": stationary ? "still" : "moving",
        ]
        if let s { out["clientSessionId"] = s.clientId }
        if let id = s?.serverId { out["serverId"] = id }
        if let pending { out["pending"] = pending }
        if let problem { out["problem"] = problem }
        if s?.state == "recording" {
            if let w = watch.state { out["watch"] = w }
            if let since = watch.stillSince { out["stillSince"] = since }
        }
        return out
    }

    // ------------------------------------------------------------------ watch

    /// "Keep going" from the app: no more questions until the walker moves on.
    func keepWalking() {
        watch.keep()
        cancelAlert()
        refresh()
    }

    private func onWatch(_ event: WalkWatch.Event) {
        switch event {
        case .ask(let since):
            let minutes = Int((nowMs() - since) / 60_000)
            alert(WalkWatch.text("still_title"), WalkWatch.text("still_text").replacingOccurrences(of: "{n}", with: String(minutes)))
        case .end(let since):
            endWalk(at: since)
        case .vehicle(let since):
            alert(WalkWatch.text("vehicle_title"), WalkWatch.text("vehicle_text"))
            recount { self.store.inVehicle($0, since: since) }
        case .walking(let since):
            cancelAlert()
            recount { self.store.onFoot($0, since: since) }
        case .moving:
            cancelAlert()
        }
        refresh()
    }

    /// Changes the live distance on the store's queue, then shows it.
    private func recount(_ change: @escaping (String) -> WalkStore.Session?) {
        guard let id = clientId else { return }
        io.async {
            guard let s = change(id) else { return }
            DispatchQueue.main.async { self.publish(s, fix: nil) }
        }
    }

    /// A forgotten walk ends by itself, at the moment the walker stopped, as the app's own finish does.
    private func endWalk(at: Int64) {
        guard let id = clientId else { return }
        watch.reset()
        io.async {
            if let s = self.store.session(id), s.state == "recording" || s.state == "paused" {
                let now = nowMs()
                self.store.finish(id, now: min(now, max(s.segmentStartedAt ?? s.startedAt, at)))
            }
            DispatchQueue.main.async {
                self.apply(.finish, nil)
                self.alert(WalkWatch.text("ended_title"), WalkWatch.text("ended_text"))
            }
        }
    }

    private func refresh() {
        guard let id = clientId else { return }
        io.async {
            if let s = self.store.session(id) { DispatchQueue.main.async { self.publish(s) } }
        }
    }

    private func alert(_ title: String, _ body: String) {
        let content = UNMutableNotificationContent()
        content.title = title
        content.body = body
        content.sound = .default
        UNUserNotificationCenter.current().add(UNNotificationRequest(identifier: Self.alertId, content: content, trigger: nil))
    }

    private func cancelAlert() {
        let center = UNUserNotificationCenter.current()
        center.removePendingNotificationRequests(withIdentifiers: [Self.alertId])
        center.removeDeliveredNotifications(withIdentifiers: [Self.alertId])
    }

    private func beginBackgroundTask() {
        guard backgroundTask == .invalid else { return }
        backgroundTask = UIApplication.shared.beginBackgroundTask(withName: "walk-sync") { [weak self] in
            self?.endBackgroundTask()
        }
    }

    private func endBackgroundTask() {
        guard backgroundTask != .invalid else { return }
        UIApplication.shared.endBackgroundTask(backgroundTask)
        backgroundTask = .invalid
    }
}

/**
 * Counterpart of android/.../walk/WalkWatch.kt, kept in this file so the Xcode project needs no new entry.
 * Standing still: no move of more than stillM for askMs asks "Still walking?"; unanswered and still not moving
 * at endMs, the walk ends by itself at the moment the walker stopped. A vehicle: the GPS's own speed above
 * dopplerMps for dopplerMs, or faster than walking (vehicleMps) over vehicleMs on two fixes in a row, says so
 * once with the time the drive began, so the live distance drops it; resetMs at walking pace says the walker is
 * on foot again. Nothing is sent anywhere. Main thread only.
 */
final class WalkWatch {

    enum Event {
        case ask(since: Int64)
        case end(since: Int64)
        case vehicle(since: Int64)
        case walking(since: Int64)
        case moving
    }

    static let askMs: Int64 = 15 * 60_000
    static let endMs: Int64 = 60 * 60_000
    static let stillM = 50.0
    static let vehicleMps = 3.0
    static let vehicleMs: Int64 = 120_000
    static let resetMs: Int64 = 5 * 60_000
    /// 16 km/h: a brisk jog at most, never a walk.
    static let dopplerMps = 4.5
    static let dopplerMs: Int64 = 30_000
    private static let maxAccuracyM = 50.0

    private struct Fix {
        let lat: Double
        let lng: Double
        let at: Int64
    }

    private var anchor: Fix?
    private var asked = false
    private var kept = false
    private var fixes: [Fix] = []
    private var wasFast = false
    private var vehicleTold = false
    private var slowSince: Int64?
    private var speedSince: Int64?

    /// "still" while a question is open, "vehicle" after a drive was noticed, otherwise nil.
    var state: String? {
        if asked && !kept { return "still" }
        return vehicleTold ? "vehicle" : nil
    }

    /// When the walker stopped, while a question is open.
    var stillSince: Int64? { asked && !kept ? anchor?.at : nil }

    func onFix(lat: Double, lng: Double, at: Int64, accuracy: Double, speed: Double? = nil) -> Event? {
        if accuracy < 0 || accuracy > Self.maxAccuracyM { return nil }
        let fix = Fix(lat: lat, lng: lng, at: at)
        var event: Event?
        if let a = anchor, Geo.distance(a.lat, a.lng, lat, lng) <= Self.stillM {
            // Still near where the walker stopped.
        } else {
            if asked && !kept { event = .moving }
            anchor = fix
            asked = false
            kept = false
        }
        // The GPS's own speed: a car shows within half a minute. A stop at the lights starts the count again.
        if let speed {
            if speed > Self.dopplerMps {
                let since = speedSince ?? at
                speedSince = since
                slowSince = nil
                if !vehicleTold && at - since >= Self.dopplerMs {
                    vehicleTold = true
                    event = .vehicle(since: since)
                }
            } else {
                speedSince = nil
            }
        }
        fixes.append(fix)
        while fixes.count > 2 && at - fixes[1].at >= Self.vehicleMs { fixes.removeFirst() }
        if let start = fixes.first, at - start.at >= Self.vehicleMs {
            let seconds = Double(at - start.at) / 1000
            let fastNow = Geo.distance(start.lat, start.lng, lat, lng) / seconds > Self.vehicleMps
            if fastNow {
                slowSince = nil
                if wasFast && !vehicleTold {
                    vehicleTold = true
                    event = .vehicle(since: driveStart())
                }
            } else if speedSince == nil {
                let since = slowSince ?? at
                slowSince = since
                if vehicleTold && at - since >= Self.resetMs {
                    vehicleTold = false
                    event = .walking(since: since)
                }
            }
            wasFast = fastNow
        }
        return event
    }

    /// Where the drive in the window began: the first fix from which the next-but-one is already faster than
    /// walking, as the server trims its own windows, so the walking before it still counts.
    private func driveStart() -> Int64 {
        if fixes.count > 2 {
            for k in 0..<(fixes.count - 2) {
                let a = fixes[k], b = fixes[k + 2]
                let dt = Double(b.at - a.at) / 1000
                if dt > 0 && Geo.distance(a.lat, a.lng, b.lat, b.lng) / dt > Self.vehicleMps { return a.at }
            }
        }
        return fixes.first?.at ?? 0
    }

    /// Called every few seconds while recording, also when no fix arrives.
    func onTick(now: Int64) -> Event? {
        guard let a = anchor, !kept else { return nil }
        let idle = now - a.at
        if !asked && idle >= Self.askMs {
            asked = true
            return .ask(since: a.at)
        }
        if asked && idle >= Self.endMs { return .end(since: a.at) }
        return nil
    }

    func keep() { kept = true }

    func reset() {
        anchor = nil
        asked = false
        kept = false
        fixes.removeAll()
        wasFast = false
        vehicleTold = false
        slowSince = nil
        speedSince = nil
    }

    /// The notification texts, in the phone's language (Greek or English), as on Android.
    static func text(_ key: String) -> String {
        let greek = Locale.preferredLanguages.first?.hasPrefix("el") ?? false
        let texts: [String: (String, String)] = [
            "still_title": ("Περπατάς ακόμα;", "Still walking?"),
            "still_text": ("Δεν έχεις κουνηθεί εδώ και {n} λεπτά. Αν η βόλτα τελείωσε, άνοιξε το CITYROVA για να την κλείσεις.",
                           "You have not moved for {n} minutes. If your walk is over, open CITYROVA to end it."),
            "vehicle_title": ("Κινείσαι με όχημα;", "Riding something?"),
            "vehicle_text": ("Ό,τι διανύεις πιο γρήγορα από περπάτημα δεν μετράει στη βόλτα. Αν μπήκες σε αμάξι ή λεωφορείο, βάλ’ την σε παύση.",
                             "Anything faster than walking does not count towards your walk. If you got into a car or a bus, pause it."),
            "ended_title": ("Η βόλτα σου έκλεισε", "Your walk has ended"),
            "ended_text": ("Δεν κουνήθηκες για μία ώρα, οπότε την κλείσαμε εκεί που σταμάτησες.",
                           "You had not moved for an hour, so we ended it where you stopped."),
        ]
        guard let pair = texts[key] else { return "" }
        return greek ? pair.0 : pair.1
    }
}
