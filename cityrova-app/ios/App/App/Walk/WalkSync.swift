// NOT YET COMPILED: written on Windows without Xcode. Build and test on a Mac before release
// (docs/IOS_RELEASE.md). Port of android/.../walk/WalkSync.kt; keep the two in step.

import Foundation

/**
 * Uploads what WalkStore holds, oldest walk first:
 *  1. creates the walk on the server (idempotent by client_session_id),
 *  2. uploads unsynced points in batches (idempotent by client_point_id),
 *  3. replays pause/resume/finish/cancel in order; finish goes only after every point is sent.
 * The token comes from the JavaScript side, which alone refreshes it (refresh tokens rotate, so
 * only one party may hold them). On 401 the loop stops and asks for a new token.
 * Runs on a background queue: requests block until they answer.
 */
final class WalkSync {

    enum Result: String {
        case ok, offline, auth_required, not_configured, error
    }

    static let keyApiBase = "api_base"
    static let keyToken = "access_token"
    static let keyLastFinished = "last_finished_server_id"
    private static let batch = 200

    static let shared = WalkSync(store: .shared)

    private struct HttpResult {
        let status: Int
        let json: [String: Any]?
    }

    private struct Offline: Error {}

    private let store: WalkStore
    private let lock = NSLock()
    private let session: URLSession = {
        let c = URLSessionConfiguration.ephemeral // no cookies or cache: the token is the only credential
        c.timeoutIntervalForRequest = 30
        c.waitsForConnectivity = false
        return URLSession(configuration: c)
    }()

    private init(store: WalkStore) {
        self.store = store
    }

    func syncOnce() -> Result {
        lock.lock()
        defer { lock.unlock() }
        guard let rawBase = store.get(Self.keyApiBase) else { return .not_configured }
        let base = rawBase.hasSuffix("/") ? String(rawBase.dropLast()) : rawBase
        guard let token = store.get(Self.keyToken) else { return .auth_required }
        var result = Result.ok
        for s in store.unsent() {
            let r: Result
            do {
                r = try syncSession(base, token, s)
            } catch {
                return .offline
            }
            if r == .auth_required {
                store.set(Self.keyToken, nil)
                return r
            }
            if r != .ok { result = r }
        }
        return result
    }

    private func syncSession(_ base: String, _ token: String, _ start: WalkStore.Session) throws -> Result {
        var session = start
        if session.state == "cancelling" && session.serverId == nil {
            store.done(session.clientId)
            return .ok
        }
        if session.serverId == nil {
            let r = try request("POST", "\(base)/walk-sessions", token, [
                "client_session_id": session.clientId,
                "started_at": Self.iso(session.startedAt),
                "live_cheers_enabled": session.liveCheers,
            ])
            switch r.status {
            case 200, 201:
                guard let id = ((r.json?["data"] as? [String: Any])?["id"] as? NSNumber)?.int64Value else { return .error }
                store.setServerId(session.clientId, id)
                guard let fresh = store.session(session.clientId) else { return .error }
                session = fresh
            case 401:
                return .auth_required
            default:
                return .error // e.g. 409 SESSION_ACTIVE: another walk is still open on the server
            }
        }
        guard let serverId = session.serverId else { return .error }

        while true {
            let batch = store.unsyncedPoints(session.clientId, limit: Self.batch)
            if batch.isEmpty { break }
            let points: [[String: Any]] = batch.map { p in
                var o: [String: Any] = [
                    "client_point_id": p.clientPointId,
                    "lat": p.lat,
                    "lng": p.lng,
                    "recorded_at": Self.iso(p.recordedAt),
                    "sequence_number": p.seq,
                    "segment_number": p.segment,
                ]
                if let a = p.accuracy { o["accuracy"] = a }
                if let s = p.speed { o["speed"] = s }
                return o
            }
            // The phone's own running distance: buddies see it (rounded to 100 m) on the live-cheers banner.
            let liveDistance = store.session(session.clientId)?.distance ?? session.distance
            let r = try request("POST", "\(base)/walk-sessions/\(serverId)/points:batch", token, [
                "points": points,
                "live_distance_meters": Int64(liveDistance),
            ])
            if r.status == 200 {
                store.markSynced(batch.map { $0.id })
            } else if r.status == 401 {
                return .auth_required
            } else if r.status == 404 || errorCode(r) == "SESSION_CLOSED" {
                // The server finished or removed this walk (e.g. interrupted after 24 h): nothing more to send.
                store.done(session.clientId)
                return .ok
            } else {
                return .error
            }
        }

        for op in store.ops(session.clientId) {
            guard ["pause", "resume", "finish", "cancel"].contains(op.kind) else {
                store.dropOp(op.id)
                continue
            }
            let body: [String: Any]
            switch op.kind {
            case "finish":
                var b: [String: Any] = ["point_count": session.recorded, "finished_at": Self.iso(op.at)]
                if let steps = store.get(WalkStore.stepsKey(session.clientId)).flatMap({ Int64($0) }) { b["step_count"] = steps }
                body = b
            case "cancel": body = [:]
            default: body = ["at": Self.iso(op.at)]
            }
            let r = try request("POST", "\(base)/walk-sessions/\(serverId)/\(op.kind)", token, body)
            if r.status == 401 { return .auth_required }
            switch op.kind {
            case "finish":
                if r.status == 200 || r.status == 202 {
                    store.set(Self.keyLastFinished, String(serverId))
                    store.done(session.clientId)
                    return .ok
                }
                if errorCode(r) == "POINTS_MISSING" {
                    store.resendAll(session.clientId)
                    return .error
                }
                if r.status == 404 || r.status == 409 {
                    store.done(session.clientId)
                    return .ok
                }
                return .error
            case "cancel":
                if (200...299).contains(r.status) || r.status == 404 || r.status == 409 {
                    store.done(session.clientId)
                    return .ok
                }
                return .error
            default:
                if (200...299).contains(r.status) || r.status == 409 {
                    store.dropOp(op.id)
                } else {
                    return .error
                }
            }
        }
        return .ok
    }

    private func errorCode(_ r: HttpResult) -> String? {
        (r.json?["error"] as? [String: Any])?["code"] as? String
    }

    /// Blocks the calling (background) queue until the server answers; throws when there is no network.
    private func request(_ method: String, _ url: String, _ token: String, _ body: [String: Any]?) throws -> HttpResult {
        guard let u = URL(string: url) else { throw Offline() }
        var req = URLRequest(url: u)
        req.httpMethod = method
        req.setValue("application/json", forHTTPHeaderField: "Accept")
        req.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")
        req.setValue(Self.language, forHTTPHeaderField: "Accept-Language")
        if let body {
            req.httpBody = try JSONSerialization.data(withJSONObject: body)
            req.setValue("application/json; charset=utf-8", forHTTPHeaderField: "Content-Type")
        }
        let done = DispatchSemaphore(value: 0)
        var data: Data?
        var response: URLResponse?
        var failure: Error?
        session.dataTask(with: req) { d, r, e in
            data = d
            response = r
            failure = e
            done.signal()
        }.resume()
        done.wait()
        if failure != nil { throw Offline() }
        guard let http = response as? HTTPURLResponse else { throw Offline() }
        let json = data.flatMap { (try? JSONSerialization.jsonObject(with: $0)) as? [String: Any] }
        return HttpResult(status: http.statusCode, json: json)
    }

    private static var language: String {
        let first = Locale.preferredLanguages.first ?? "el"
        return String(first.prefix(2))
    }

    private static let isoFormatter: ISO8601DateFormatter = {
        let f = ISO8601DateFormatter()
        f.formatOptions = [.withInternetDateTime, .withFractionalSeconds]
        f.timeZone = TimeZone(identifier: "UTC")
        return f
    }()

    static func iso(_ ms: Int64) -> String {
        isoFormatter.string(from: Date(timeIntervalSince1970: TimeInterval(ms) / 1000))
    }
}
