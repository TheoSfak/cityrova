// NOT YET COMPILED: written on Windows without Xcode. Build and test on a Mac before release
// (docs/IOS_RELEASE.md). Counterpart of android/.../walk/WalkTrackingService.kt.

import CoreLocation
import UIKit

/**
 * Records GPS during a walk the user started (spec §4.7), also with the screen off: "When In Use"
 * permission plus the "location" background mode, with the blue status-bar indicator always shown
 * while recording (iOS's visible sign, as the notification is on Android). No "Always" permission is
 * asked for, and nothing runs between walks. Every fix goes to SQLite first; a timer uploads in the
 * background whenever there is a network and a token.
 *
 * Sampling adapts like on Android: a fix every 3 s while moving, every 10 s when the last fixes sit
 * within a few metres. Everything here runs on the main thread; the store and sync run on `io`.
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
            if action == .resume { WalkCoach.shared.onResumed() }
            if active.state == "recording" { startUpdates() } else { stopUpdates() }
            startTimers()
        case .pause:
            WalkCoach.shared.onPaused()
            stopUpdates()
            syncNow()
        case .finish, .cancel:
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
        return out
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
