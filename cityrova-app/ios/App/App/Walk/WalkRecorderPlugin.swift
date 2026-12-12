// NOT YET COMPILED: written on Windows without Xcode. Build and test on a Mac before release
// (docs/IOS_RELEASE.md). Port of android/.../walk/WalkRecorderPlugin.kt; keep the two in step.

import Capacitor
import CoreLocation
import CoreMotion
import Foundation

/// Anti-cheat: the walk's steps from the phone's motion data, read once when it finishes. Only the total
/// leaves the phone; the server compares it with the distance (a fast "walk" with almost no steps is a bike).
enum WalkSteps {
    private static let pedometer = CMPedometer()

    static var state: String {
        guard CMPedometer.isStepCountingAvailable() else { return "denied" }
        switch CMPedometer.authorizationStatus() {
        case .authorized: return "granted"
        case .notDetermined: return "prompt"
        default: return "denied"
        }
    }

    /// Shows the motion permission prompt (an empty query) when it was never asked.
    static func ask() {
        guard CMPedometer.isStepCountingAvailable(), CMPedometer.authorizationStatus() == .notDetermined else { return }
        let now = Date()
        pedometer.queryPedometerData(from: now, to: now) { _, _ in }
    }

    /// The steps since `startMs`, or nil without permission or a step counter.
    static func count(since startMs: Int64, _ done: @escaping (Int64?) -> Void) {
        guard CMPedometer.isStepCountingAvailable(), CMPedometer.authorizationStatus() == .authorized else { return done(nil) }
        let from = Date(timeIntervalSince1970: TimeInterval(startMs) / 1000)
        pedometer.queryPedometerData(from: from, to: Date()) { data, _ in
            done(data.map { $0.numberOfSteps.int64Value })
        }
    }
}

/**
 * JavaScript bridge to the native walk recorder, with the same methods and events as on Android:
 *   configure({ apiBase, token }) · setToken({ token }) · start({ liveCheers }) · pause() · resume()
 *   finish() · cancel() · status() · syncNow() · setLiveCheers({ enabled }) · checkPermissions() · requestPermissions()
 *   track({ after }) (the walk's own line for the map, read on the phone only)
 *   setCoach({ config }) (the voice coach's settings and phrases, as JSON) · coachSay({ text, lang }) (try the voice)
 * Events: "walkUpdate" (live state), "authRequired" (the access token expired: refresh it, then setToken).
 * iOS needs no notification permission for recording, so "notifications" always reads granted. "activity" (steps)
 * is asked for by the system when the first walk starts.
 */
@objc(WalkRecorderPlugin)
public class WalkRecorderPlugin: CAPPlugin, CAPBridgedPlugin, CLLocationManagerDelegate {
    public let identifier = "WalkRecorderPlugin"
    public let jsName = "WalkRecorder"
    public let pluginMethods: [CAPPluginMethod] = [
        CAPPluginMethod(name: "configure", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "setToken", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "start", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "pause", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "resume", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "finish", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "keepWalking", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "cancel", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "status", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "syncNow", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "setLiveCheers", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "track", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "setCoach", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "coachSay", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "checkPermissions", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "requestPermissions", returnType: CAPPluginReturnPromise),
    ]

    private let store = WalkStore.shared
    private let tracker = WalkTracker.shared
    private var io: DispatchQueue { tracker.io }
    private var permissionManager: CLLocationManager?
    private var permissionCalls: [CAPPluginCall] = []

    override public func load() {
        DispatchQueue.main.async {
            self.tracker.listener = { [weak self] status in self?.notifyListeners("walkUpdate", data: status) }
            self.tracker.authListener = { [weak self] in self?.notifyListeners("authRequired", data: [:]) }
            let pm = CLLocationManager()
            pm.delegate = self
            self.permissionManager = pm
        }
        // A walk was being recorded when the app was closed: pick it up again.
        io.async {
            if self.store.active() != nil {
                DispatchQueue.main.async { self.tracker.handle(.recover) }
            }
        }
    }

    @objc func track(_ call: CAPPluginCall) {
        let after = Int64(call.getInt("after") ?? 0)
        io.async {
            guard let s = self.store.active() else {
                call.resolve(["points": []])
                return
            }
            call.resolve(["clientSessionId": s.clientId, "points": self.store.track(s.clientId, after: after, limit: 3000)])
        }
    }

    @objc func setCoach(_ call: CAPPluginCall) {
        let config = call.getString("config")
        io.async {
            self.store.set(WalkCoach.key, config)
            DispatchQueue.main.async {
                WalkCoach.shared.configure(config)
                call.resolve()
            }
        }
    }

    @objc func coachSay(_ call: CAPPluginCall) {
        let text = String((call.getString("text") ?? "").prefix(300))
        let lang = call.getString("lang")
        DispatchQueue.main.async {
            WalkCoach.shared.say(text, lang: lang)
            call.resolve()
        }
    }

    @objc func configure(_ call: CAPPluginCall) {
        guard let base = call.getString("apiBase"), base.hasPrefix("https://") || base.hasPrefix("http://") else {
            call.reject("apiBase must be an http(s) URL", "BAD_INPUT")
            return
        }
        let token = call.getString("token")
        io.async {
            self.store.set(WalkSync.keyApiBase, base.hasSuffix("/") ? String(base.dropLast()) : base)
            if let token { self.store.set(WalkSync.keyToken, token) }
            call.resolve()
            self.backgroundSync()
        }
    }

    @objc func setToken(_ call: CAPPluginCall) {
        let token = call.getString("token")
        io.async {
            self.store.set(WalkSync.keyToken, token)
            call.resolve()
            if token != nil { self.backgroundSync() }
        }
    }

    @objc func start(_ call: CAPPluginCall) {
        let liveCheers = call.getBool("liveCheers") ?? false
        // CLLocationManager is read on the main thread only.
        DispatchQueue.main.async {
            guard Self.locationState(self.permissionManager?.authorizationStatus ?? .notDetermined) == "granted" else {
                call.reject("Location permission is required", "PERMISSION")
                return
            }
            self.io.async {
                if self.store.active() != nil {
                    call.reject("A walk is already being recorded", "ACTIVE")
                    return
                }
                guard let s = self.store.create(now: nowMs(), liveCheers: liveCheers) else {
                    call.reject("Could not start the walk", "STORE")
                    return
                }
                DispatchQueue.main.async {
                    self.tracker.handle(.start)
                    WalkSteps.ask()
                    call.resolve(["clientSessionId": s.clientId])
                }
            }
        }
    }

    @objc func pause(_ call: CAPPluginCall) { transition(call, .pause) { id, now in self.store.pause(id, now: now) } }
    @objc func resume(_ call: CAPPluginCall) { transition(call, .resume) { id, now in self.store.resume(id, now: now) } }
    @objc func finish(_ call: CAPPluginCall) {
        // When it ended, e.g. where the walker stopped ("Still walking?"); otherwise now.
        let at = call.getDouble("at").map { Int64($0) }
        // The steps go into the store before the finish is queued, so the upload always carries them.
        io.async {
            guard let s = self.store.active() else {
                call.reject("No walk is being recorded", "NO_WALK")
                return
            }
            WalkSteps.count(since: s.startedAt) { steps in
                if let steps { self.store.set(WalkStore.stepsKey(s.clientId), String(steps)) }
                self.transition(call, .finish) { id, now in
                    let floor = min(now, s.segmentStartedAt ?? s.startedAt)
                    self.store.finish(id, now: at.map { min(now, max(floor, $0)) } ?? now)
                }
            }
        }
    }

    /// "Keep going" after "Still walking?": no more questions until the walker moves on.
    @objc func keepWalking(_ call: CAPPluginCall) {
        DispatchQueue.main.async {
            self.tracker.keepWalking()
            call.resolve()
        }
    }
    @objc func cancel(_ call: CAPPluginCall) { transition(call, .cancel) { id, now in self.store.cancel(id, now: now) } }

    @objc func status(_ call: CAPPluginCall) {
        io.async {
            let s = self.store.active()
            var out: [String: Any] = [
                "state": s?.state ?? "idle",
                "elapsedMs": s?.elapsedMs(nowMs()) ?? 0,
                "distanceMeters": s?.distance ?? 0.0,
                "points": s?.recorded ?? 0,
                "segment": s?.segment ?? 0,
                "pending": self.store.pendingCount(),
                "unsentWalks": self.store.unsent().count,
                "liveCheers": s?.liveCheers ?? false,
                "configured": self.store.get(WalkSync.keyApiBase) != nil,
                "hasToken": self.store.get(WalkSync.keyToken) != nil,
            ]
            if let s { out["clientSessionId"] = s.clientId }
            if let id = s?.serverId { out["serverId"] = id }
            if let last = self.store.get(WalkSync.keyLastFinished).flatMap({ Int64($0) }) { out["lastFinishedServerId"] = last }
            // The last fix stays on the phone except for a Walk Moment the user adds (the server rounds it).
            if let s, let lat = s.lastLat, let lng = s.lastLng {
                var fix: [String: Any] = ["lat": lat, "lng": lng]
                if let at = s.lastTs { fix["at"] = at }
                out["lastFix"] = fix
            }
            call.resolve(out)
        }
    }

    @objc func syncNow(_ call: CAPPluginCall) {
        io.async {
            let r = WalkSync.shared.syncOnce()
            if r == .auth_required { self.notifyListeners("authRequired", data: [:]) }
            var out: [String: Any] = ["result": r.rawValue, "pending": self.store.pendingCount(), "unsentWalks": self.store.unsent().count]
            if let last = self.store.get(WalkSync.keyLastFinished).flatMap({ Int64($0) }) { out["lastFinishedServerId"] = last }
            call.resolve(out)
        }
    }

    @objc func setLiveCheers(_ call: CAPPluginCall) {
        let enabled = call.getBool("enabled") ?? false
        io.async {
            guard let s = self.store.active() else {
                call.reject("No walk is being recorded", "NO_WALK")
                return
            }
            self.store.setLiveCheers(s.clientId, enabled)
            var out: [String: Any] = ["liveCheers": enabled]
            if let id = s.serverId { out["serverId"] = id }
            call.resolve(out)
        }
    }

    // ------------------------------------------------------------------ permissions

    @objc override public func checkPermissions(_ call: CAPPluginCall) {
        DispatchQueue.main.async {
            call.resolve(self.permissionResult())
        }
    }

    /// Asks for "When In Use" only; recording with the screen off works with it (background mode "location").
    @objc override public func requestPermissions(_ call: CAPPluginCall) {
        DispatchQueue.main.async {
            guard let pm = self.permissionManager, pm.authorizationStatus == .notDetermined else {
                call.resolve(self.permissionResult())
                return
            }
            self.permissionCalls.append(call)
            pm.requestWhenInUseAuthorization()
        }
    }

    public func locationManagerDidChangeAuthorization(_ manager: CLLocationManager) {
        guard manager.authorizationStatus != .notDetermined, !permissionCalls.isEmpty else { return }
        let result = permissionResult()
        permissionCalls.forEach { $0.resolve(result) }
        permissionCalls.removeAll()
    }

    private func permissionResult() -> [String: Any] {
        let status = permissionManager?.authorizationStatus ?? .notDetermined
        return ["location": Self.locationState(status), "notifications": "granted", "activity": WalkSteps.state]
    }

    private static func locationState(_ status: CLAuthorizationStatus) -> String {
        switch status {
        case .authorizedWhenInUse, .authorizedAlways: return "granted"
        case .notDetermined: return "prompt"
        default: return "denied"
        }
    }

    // ------------------------------------------------------------------ internals

    private func transition(_ call: CAPPluginCall, _ action: WalkTracker.Action, _ change: @escaping (String, Int64) -> Void) {
        io.async {
            guard let s = self.store.active() else {
                call.reject("No walk is being recorded", "NO_WALK")
                return
            }
            change(s.clientId, nowMs())
            let state = self.store.session(s.clientId)?.state
            DispatchQueue.main.async {
                self.tracker.handle(action)
                call.resolve(["state": state ?? "idle"])
            }
        }
    }

    /// Sends leftovers of earlier walks while no walk is running (the tracker handles the rest).
    private func backgroundSync() {
        guard store.active() == nil else { return }
        if WalkSync.shared.syncOnce() == .auth_required {
            notifyListeners("authRequired", data: [:])
        }
    }
}
