// NOT YET COMPILED: written on Windows without Xcode. Build and test on a Mac before release
// (docs/IOS_RELEASE.md). Port of android/.../walk/WalkStore.kt; keep the two in step.

import Foundation
import SQLite3

/// Great-circle distance in metres; same formula and radius as the server's Geo::distance.
enum Geo {
    private static let earthRadiusM = 6371008.8

    static func distance(_ lat1: Double, _ lng1: Double, _ lat2: Double, _ lng2: Double) -> Double {
        let p1 = lat1 * .pi / 180
        let p2 = lat2 * .pi / 180
        let dp = p2 - p1
        let dl = (lng2 - lng1) * .pi / 180
        let a = sin(dp / 2) * sin(dp / 2) + cos(p1) * cos(p2) * sin(dl / 2) * sin(dl / 2)
        return 2 * earthRadiusM * asin(min(1.0, sqrt(a)))
    }
}

/// Milliseconds since 1970, as the Android side and the database use.
func nowMs() -> Int64 { Int64(Date().timeIntervalSince1970 * 1000) }

private let SQLITE_TRANSIENT = unsafeBitCast(-1, to: sqlite3_destructor_type.self)

/**
 * Offline-first buffer (spec §4.7). Every GPS fix is written here before anything else; the sync
 * loop uploads unsynced points in batches and replays pause/resume/finish/cancel to the server in
 * order. Recording never depends on the network or on a valid token.
 *
 * Session states on the phone: recording → paused → recording → finishing → done (or cancelling → done).
 * The file is kept out of iCloud/iTunes backups: raw GPS points never leave the phone except to our server.
 */
final class WalkStore {

    struct Session {
        let clientId: String
        let serverId: Int64?
        let state: String
        let startedAt: Int64
        let finishedAt: Int64?
        let segment: Int
        let nextSeq: Int64
        let recorded: Int64
        let distance: Double
        let activeMs: Int64
        let segmentStartedAt: Int64?
        let lastLat: Double?
        let lastLng: Double?
        let lastTs: Int64?
        let liveCheers: Bool

        /// Walking time so far: closed segments plus the open one.
        func elapsedMs(_ now: Int64) -> Int64 {
            guard state == "recording", let since = segmentStartedAt else { return activeMs }
            return activeMs + max(0, now - since)
        }
    }

    struct Point {
        let id: Int64
        let clientPointId: String
        let segment: Int
        let seq: Int64
        let lat: Double
        let lng: Double
        let recordedAt: Int64
        let accuracy: Double?
        let speed: Double?
    }

    struct Op {
        let id: Int64
        let kind: String
        let at: Int64
    }

    static let shared = WalkStore()

    private static let liveMaxAccuracyM = 30.0
    private static let liveMaxSpeedMps = 8.0
    private static let liveMinStepM = 3.0
    private static let liveReanchorAfter = 3

    private var db: OpaquePointer?
    private let lock = NSRecursiveLock()
    /// Consecutive too-fast fixes per walk, for the live estimate only.
    private var jumpRuns: [String: Int] = [:]
    /// The live estimate's recent moves per walk (time, metres), so a drive noticed late can be taken back out,
    /// and the walks a vehicle is holding the count for. In memory only: the server works out the real figures.
    private var moves: [String: [(at: Int64, m: Double)]] = [:]
    private var vehicleHeld: Set<String> = []
    private static let liveKeepMs: Int64 = 10 * 60_000

    private static let sessionColumns = "client_session_id, server_id, state, started_at, finished_at, segment, next_seq, recorded, distance, active_ms, segment_started_at, last_lat, last_lng, last_ts, live_cheers"

    private init() {
        let fm = FileManager.default
        var dir = fm.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0].appendingPathComponent("walks", isDirectory: true)
        // Written while the phone is locked during a walk, so not "complete" protection.
        try? fm.createDirectory(at: dir, withIntermediateDirectories: true, attributes: [.protectionKey: FileProtectionType.completeUntilFirstUserAuthentication])
        var values = URLResourceValues()
        values.isExcludedFromBackup = true
        try? dir.setResourceValues(values)
        let path = dir.appendingPathComponent("cityrova_walks.sqlite").path
        guard sqlite3_open_v2(path, &db, SQLITE_OPEN_READWRITE | SQLITE_OPEN_CREATE | SQLITE_OPEN_FULLMUTEX, nil) == SQLITE_OK else {
            fatalError("WalkStore: cannot open \(path)")
        }
        migrate()
    }

    private func migrate() {
        var version: Int32 = 0
        if let st = prepare("PRAGMA user_version", []) {
            if sqlite3_step(st) == SQLITE_ROW { version = sqlite3_column_int(st, 0) }
            sqlite3_finalize(st)
        }
        guard version < 1 else { return }
        transaction {
            exec("""
                CREATE TABLE IF NOT EXISTS session (
                    client_session_id TEXT PRIMARY KEY,
                    server_id INTEGER,
                    state TEXT NOT NULL,
                    started_at INTEGER NOT NULL,
                    finished_at INTEGER,
                    segment INTEGER NOT NULL DEFAULT 1,
                    next_seq INTEGER NOT NULL DEFAULT 0,
                    recorded INTEGER NOT NULL DEFAULT 0,
                    distance REAL NOT NULL DEFAULT 0,
                    active_ms INTEGER NOT NULL DEFAULT 0,
                    segment_started_at INTEGER,
                    last_lat REAL, last_lng REAL, last_ts INTEGER,
                    live_cheers INTEGER NOT NULL DEFAULT 0)
                """)
            exec("""
                CREATE TABLE IF NOT EXISTS point (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    client_session_id TEXT NOT NULL,
                    client_point_id TEXT NOT NULL UNIQUE,
                    segment INTEGER NOT NULL,
                    seq INTEGER NOT NULL,
                    lat REAL NOT NULL, lng REAL NOT NULL,
                    recorded_at INTEGER NOT NULL,
                    accuracy REAL, speed REAL,
                    synced INTEGER NOT NULL DEFAULT 0)
                """)
            exec("CREATE INDEX IF NOT EXISTS idx_point_pending ON point (client_session_id, synced, id)")
            exec("CREATE TABLE IF NOT EXISTS op (id INTEGER PRIMARY KEY AUTOINCREMENT, client_session_id TEXT NOT NULL, kind TEXT NOT NULL, at INTEGER NOT NULL)")
            exec("CREATE TABLE IF NOT EXISTS kv (k TEXT PRIMARY KEY, v TEXT)")
            exec("PRAGMA user_version = 1")
        }
    }

    // ------------------------------------------------------------------ sessions

    func create(now: Int64, liveCheers: Bool) -> Session? {
        locked {
            let id = UUID().uuidString.lowercased()
            exec("INSERT INTO session (client_session_id, state, started_at, segment_started_at, live_cheers) VALUES (?, 'recording', ?, ?, ?)",
                 [id, now, now, liveCheers ? 1 : 0])
            return session(id)
        }
    }

    /// The walk being recorded or paused, if any (at most one).
    func active() -> Session? {
        locked { sessions("state IN ('recording','paused')", [], order: "started_at DESC").first }
    }

    func session(_ clientId: String) -> Session? {
        locked { sessions("client_session_id = ?", [clientId], order: nil).first }
    }

    /// Sessions that still have something to send, oldest first.
    func unsent() -> [Session] {
        locked { sessions("state <> 'done'", [], order: "started_at") }
    }

    func setServerId(_ clientId: String, _ serverId: Int64) {
        locked { exec("UPDATE session SET server_id = ? WHERE client_session_id = ?", [serverId, clientId]) }
    }

    /// Before the walk exists on the server, the create call carries this; afterwards JavaScript PATCHes it.
    func setLiveCheers(_ clientId: String, _ enabled: Bool) {
        locked { exec("UPDATE session SET live_cheers = ? WHERE client_session_id = ?", [enabled ? 1 : 0, clientId]) }
    }

    func pause(_ clientId: String, now: Int64) {
        locked {
            guard let s = session(clientId), s.state == "recording" else { return }
            transaction {
                exec("UPDATE session SET state = 'paused', active_ms = ?, segment_started_at = NULL WHERE client_session_id = ?", [s.elapsedMs(now), clientId])
                addOp(clientId, "pause", now)
            }
        }
    }

    func resume(_ clientId: String, now: Int64) {
        locked {
            guard let s = session(clientId), s.state == "paused" else { return }
            transaction {
                // No distance across the pause: the anchor is dropped.
                exec("UPDATE session SET state = 'recording', segment = ?, segment_started_at = ?, last_lat = NULL, last_lng = NULL, last_ts = NULL WHERE client_session_id = ?",
                     [s.segment + 1, now, clientId])
                addOp(clientId, "resume", now)
            }
            moves[clientId] = nil
            vehicleHeld.remove(clientId)
        }
    }

    func finish(_ clientId: String, now: Int64) {
        locked {
            guard let s = session(clientId), s.state == "recording" || s.state == "paused" else { return }
            transaction {
                exec("UPDATE session SET state = 'finishing', finished_at = ?, active_ms = ?, segment_started_at = NULL WHERE client_session_id = ?",
                     [now, s.elapsedMs(now), clientId])
                addOp(clientId, "finish", now)
            }
        }
    }

    /// Cancel discards the points at once; the server is told if it knows the walk.
    func cancel(_ clientId: String, now: Int64) {
        locked {
            guard let s = session(clientId), s.state == "recording" || s.state == "paused" else { return }
            transaction {
                exec("DELETE FROM point WHERE client_session_id = ?", [clientId])
                exec("DELETE FROM op WHERE client_session_id = ?", [clientId])
                if s.serverId == nil {
                    exec("UPDATE session SET state = 'done' WHERE client_session_id = ?", [clientId])
                } else {
                    exec("UPDATE session SET state = 'cancelling' WHERE client_session_id = ?", [clientId])
                    addOp(clientId, "cancel", now)
                }
            }
        }
    }

    /// The server has the walk (or no longer wants it): drop everything kept for it.
    func done(_ clientId: String) {
        locked {
            transaction {
                exec("DELETE FROM point WHERE client_session_id = ?", [clientId])
                exec("DELETE FROM op WHERE client_session_id = ?", [clientId])
                exec("UPDATE session SET state = 'done' WHERE client_session_id = ?", [clientId])
                exec("DELETE FROM kv WHERE k = ?", [Self.stepsKey(clientId)])
            }
            moves[clientId] = nil
            vehicleHeld.remove(clientId)
            jumpRuns[clientId] = nil
        }
    }

    /// The steps counted during a walk, kept until its finish is sent.
    static func stepsKey(_ clientId: String) -> String { "steps:\(clientId)" }

    // ------------------------------------------------------------------ points

    /// Stores one fix and updates the live estimate. Returns the updated session, or nil when not recording.
    func addPoint(_ clientId: String, lat: Double, lng: Double, at: Int64, accuracy: Double?, speed: Double?) -> Session? {
        locked {
            guard let s = session(clientId), s.state == "recording" else { return nil }
            var distance = s.distance
            var anchor: (Double?, Double?, Int64?) = (s.lastLat, s.lastLng, s.lastTs)
            // Live estimate only; the server's worker computes the real figures.
            if (accuracy ?? 0) <= Self.liveMaxAccuracyM {
                if let aLat = anchor.0, let aLng = anchor.1, let aTs = anchor.2 {
                    let d = Geo.distance(aLat, aLng, lat, lng)
                    let dt = Double(at - aTs) / 1000.0
                    if dt > 0 && d / dt > Self.liveMaxSpeedMps {
                        // A jump. If it keeps happening, the anchor was the bad fix (e.g. a stale cached
                        // location at start): move the anchor without counting the gap, as the server does.
                        let run = (jumpRuns[clientId] ?? 0) + 1
                        jumpRuns[clientId] = run >= Self.liveReanchorAfter ? 0 : run
                        if run >= Self.liveReanchorAfter { anchor = (lat, lng, at) }
                    } else if dt > 0 && d >= Self.liveMinStepM {
                        jumpRuns[clientId] = 0
                        var recent = (moves[clientId] ?? []).filter { $0.at >= at - Self.liveKeepMs }
                        recent.append((at, d))
                        moves[clientId] = recent
                        if !vehicleHeld.contains(clientId) { distance += d }
                        anchor = (lat, lng, at)
                    }
                } else {
                    anchor = (lat, lng, at)
                }
            }
            let seq = s.nextSeq
            transaction {
                exec("INSERT INTO point (client_session_id, client_point_id, segment, seq, lat, lng, recorded_at, accuracy, speed) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                     [clientId, "\(clientId)-\(seq)", s.segment, seq, lat, lng, at, accuracy, speed])
                exec("UPDATE session SET next_seq = ?, recorded = ?, distance = ?, last_lat = ?, last_lng = ?, last_ts = ? WHERE client_session_id = ?",
                     [seq + 1, s.recorded + 1, distance, anchor.0, anchor.1, anchor.2, clientId])
            }
            return session(clientId)
        }
    }

    /// In a vehicle since `since`: the metres counted from then on come back out, and none count until onFoot.
    func inVehicle(_ clientId: String, since: Int64) -> Session? {
        locked {
            guard let s = session(clientId), s.state == "recording" else { return nil }
            if vehicleHeld.contains(clientId) { return s }
            vehicleHeld.insert(clientId)
            let driven = (moves[clientId] ?? []).filter { $0.at > since }.reduce(0.0) { $0 + $1.m }
            exec("UPDATE session SET distance = ? WHERE client_session_id = ?", [max(0.0, s.distance - driven), clientId])
            return session(clientId)
        }
    }

    /// On foot again since `since`, after inVehicle: the metres moved since then count.
    func onFoot(_ clientId: String, since: Int64) -> Session? {
        locked {
            guard let s = session(clientId), s.state == "recording" else { return nil }
            guard vehicleHeld.remove(clientId) != nil else { return s }
            let walked = (moves[clientId] ?? []).filter { $0.at > since }.reduce(0.0) { $0 + $1.m }
            exec("UPDATE session SET distance = ? WHERE client_session_id = ?", [s.distance + walked, clientId])
            return session(clientId)
        }
    }

    /// The walk's own line for the map on the walk screen: [id, segment, lat, lng] after a point id, usable fixes only.
    func track(_ clientId: String, after: Int64, limit: Int) -> [[Any]] {
        locked {
            var out: [[Any]] = []
            guard let st = prepare("SELECT id, segment, lat, lng FROM point WHERE client_session_id = ? AND id > ? AND (accuracy IS NULL OR accuracy <= 50) ORDER BY id LIMIT ?", [clientId, after, limit]) else { return out }
            defer { sqlite3_finalize(st) }
            while sqlite3_step(st) == SQLITE_ROW {
                out.append([int(st, 0) ?? 0, Int(int(st, 1) ?? 1), double(st, 2) ?? 0, double(st, 3) ?? 0])
            }
            return out
        }
    }

    func unsyncedPoints(_ clientId: String, limit: Int) -> [Point] {
        locked {
            var out: [Point] = []
            guard let st = prepare("SELECT id, client_point_id, segment, seq, lat, lng, recorded_at, accuracy, speed FROM point WHERE client_session_id = ? AND synced = 0 ORDER BY id LIMIT ?", [clientId, limit]) else { return out }
            defer { sqlite3_finalize(st) }
            while sqlite3_step(st) == SQLITE_ROW {
                out.append(Point(
                    id: int(st, 0) ?? 0, clientPointId: text(st, 1) ?? "", segment: Int(int(st, 2) ?? 1), seq: int(st, 3) ?? 0,
                    lat: double(st, 4) ?? 0, lng: double(st, 5) ?? 0, recordedAt: int(st, 6) ?? 0, accuracy: double(st, 7), speed: double(st, 8)
                ))
            }
            return out
        }
    }

    /// The server accounted for every point of the batch (stored, duplicate or rejected).
    func markSynced(_ ids: [Int64]) {
        guard !ids.isEmpty else { return }
        locked {
            transaction {
                for start in stride(from: 0, to: ids.count, by: 500) {
                    let chunk = Array(ids[start..<min(start + 500, ids.count)])
                    exec("UPDATE point SET synced = 1 WHERE id IN (" + chunk.map { _ in "?" }.joined(separator: ",") + ")", chunk.map { $0 as Any? })
                }
            }
        }
    }

    /// Finish was answered with POINTS_MISSING: send everything again (the server ignores duplicates).
    func resendAll(_ clientId: String) {
        locked { exec("UPDATE point SET synced = 0 WHERE client_session_id = ?", [clientId]) }
    }

    func pendingCount() -> Int64 {
        locked {
            guard let st = prepare("SELECT COUNT(*) FROM point WHERE synced = 0", []) else { return 0 }
            defer { sqlite3_finalize(st) }
            return sqlite3_step(st) == SQLITE_ROW ? sqlite3_column_int64(st, 0) : 0
        }
    }

    // ------------------------------------------------------------------ ops & settings

    func ops(_ clientId: String) -> [Op] {
        locked {
            var out: [Op] = []
            guard let st = prepare("SELECT id, kind, at FROM op WHERE client_session_id = ? ORDER BY id", [clientId]) else { return out }
            defer { sqlite3_finalize(st) }
            while sqlite3_step(st) == SQLITE_ROW {
                out.append(Op(id: int(st, 0) ?? 0, kind: text(st, 1) ?? "", at: int(st, 2) ?? 0))
            }
            return out
        }
    }

    func dropOp(_ id: Int64) {
        locked { exec("DELETE FROM op WHERE id = ?", [id]) }
    }

    func get(_ key: String) -> String? {
        locked {
            guard let st = prepare("SELECT v FROM kv WHERE k = ?", [key]) else { return nil }
            defer { sqlite3_finalize(st) }
            return sqlite3_step(st) == SQLITE_ROW ? text(st, 0) : nil
        }
    }

    func set(_ key: String, _ value: String?) {
        locked {
            if let value {
                exec("INSERT OR REPLACE INTO kv (k, v) VALUES (?, ?)", [key, value])
            } else {
                exec("DELETE FROM kv WHERE k = ?", [key])
            }
        }
    }

    // ------------------------------------------------------------------ internals

    private func addOp(_ clientId: String, _ kind: String, _ at: Int64) {
        exec("INSERT INTO op (client_session_id, kind, at) VALUES (?, ?, ?)", [clientId, kind, at])
    }

    private func sessions(_ whereSql: String, _ args: [Any?], order: String?) -> [Session] {
        var sql = "SELECT \(Self.sessionColumns) FROM session WHERE \(whereSql)"
        if let order { sql += " ORDER BY \(order)" }
        var out: [Session] = []
        guard let st = prepare(sql, args) else { return out }
        defer { sqlite3_finalize(st) }
        while sqlite3_step(st) == SQLITE_ROW {
            out.append(Session(
                clientId: text(st, 0) ?? "", serverId: int(st, 1), state: text(st, 2) ?? "done", startedAt: int(st, 3) ?? 0,
                finishedAt: int(st, 4), segment: Int(int(st, 5) ?? 1), nextSeq: int(st, 6) ?? 0, recorded: int(st, 7) ?? 0,
                distance: double(st, 8) ?? 0, activeMs: int(st, 9) ?? 0, segmentStartedAt: int(st, 10),
                lastLat: double(st, 11), lastLng: double(st, 12), lastTs: int(st, 13), liveCheers: (int(st, 14) ?? 0) == 1
            ))
        }
        return out
    }

    @discardableResult
    private func locked<T>(_ body: () -> T) -> T {
        lock.lock()
        defer { lock.unlock() }
        return body()
    }

    private func transaction(_ body: () -> Void) {
        exec("BEGIN IMMEDIATE")
        body()
        exec("COMMIT")
    }

    /// Values are always bound, never spliced into the SQL text.
    private func prepare(_ sql: String, _ args: [Any?]) -> OpaquePointer? {
        var st: OpaquePointer?
        guard sqlite3_prepare_v2(db, sql, -1, &st, nil) == SQLITE_OK else {
            NSLog("WalkStore: %@", String(cString: sqlite3_errmsg(db)))
            return nil
        }
        for (i, arg) in args.enumerated() {
            let idx = Int32(i + 1)
            guard let arg else {
                sqlite3_bind_null(st, idx)
                continue
            }
            switch arg {
            case let v as Bool: sqlite3_bind_int64(st, idx, v ? 1 : 0)
            case let v as Int64: sqlite3_bind_int64(st, idx, v)
            case let v as Int: sqlite3_bind_int64(st, idx, Int64(v))
            case let v as Double: sqlite3_bind_double(st, idx, v)
            case let v as String: sqlite3_bind_text(st, idx, v, -1, SQLITE_TRANSIENT)
            default: sqlite3_bind_null(st, idx)
            }
        }
        return st
    }

    @discardableResult
    private func exec(_ sql: String, _ args: [Any?] = []) -> Bool {
        guard let st = prepare(sql, args) else { return false }
        defer { sqlite3_finalize(st) }
        let rc = sqlite3_step(st)
        if rc != SQLITE_DONE && rc != SQLITE_ROW {
            NSLog("WalkStore: %@", String(cString: sqlite3_errmsg(db)))
            return false
        }
        return true
    }

    private func text(_ st: OpaquePointer, _ i: Int32) -> String? {
        guard sqlite3_column_type(st, i) != SQLITE_NULL, let c = sqlite3_column_text(st, i) else { return nil }
        return String(cString: c)
    }

    private func int(_ st: OpaquePointer, _ i: Int32) -> Int64? {
        sqlite3_column_type(st, i) == SQLITE_NULL ? nil : sqlite3_column_int64(st, i)
    }

    private func double(_ st: OpaquePointer, _ i: Int32) -> Double? {
        sqlite3_column_type(st, i) == SQLITE_NULL ? nil : sqlite3_column_double(st, i)
    }
}
