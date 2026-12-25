<?php

declare(strict_types=1);

namespace Cityrova\Modules\Event;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Club\ClubService;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\Notification\NotificationService;
use Cityrova\Modules\Social\GraphService;
use Cityrova\Modules\Social\UserCards;
use Cityrova\Modules\User\UserService;
use Cityrova\Support\Cursor;

/**
 * Group walks. Flow: create (public meeting point) → join / join request & approval → reminder
 * (FCM, one hour before) → start → completion (worker) → after-party album & «Thank the Organizer».
 *
 * The organizer is a participant row too (role organizer, status going). Meeting coordinates are
 * given only to people who are going; everyone else sees the place name.
 */
final class EventService
{
    public const VISIBILITIES = ['public', 'buddies', 'private', 'club'];
    public const CHAT_GRACE_HOURS = 48;
    public const ALBUM_DAYS = 14;
    private const REMINDER_MINUTES = 60;
    private const MIN_LEAD_MINUTES = 15;
    private const MAX_AHEAD_DAYS = 90;
    private const INVITE_BATCH = 50;

    public static function find(int $eventId): ?array
    {
        return Database::fetch('SELECT * FROM walk_events WHERE id = :id', ['id' => $eventId]);
    }

    /** An event the viewer may see (EventVisibility), or 404. */
    public static function requireVisible(int $viewerId, int $eventId): array
    {
        [$vis, $params] = EventVisibility::where($viewerId);
        $event = Database::fetch("SELECT e.* FROM walk_events e WHERE e.id = :id AND {$vis}", ['id' => $eventId] + $params);
        return $event ?? throw HttpException::notFound(__('events.not_found'));
    }

    public static function findVisibleBySlug(int $viewerId, string $slug): ?array
    {
        [$vis, $params] = EventVisibility::where($viewerId);
        return Database::fetch("SELECT e.* FROM walk_events e WHERE e.slug = :s AND {$vis}", ['s' => $slug] + $params);
    }

    public static function participant(int $eventId, int $userId): ?array
    {
        if (!$userId) {
            return null;
        }
        return Database::fetch(
            'SELECT * FROM walk_event_participants WHERE event_id = :e AND user_id = :u',
            ['e' => $eventId, 'u' => $userId]
        );
    }

    public static function isGoing(int $eventId, int $userId): bool
    {
        $p = self::participant($eventId, $userId);
        return $p !== null && $p['status'] === 'going';
    }

    // ------------------------------------------------------------------ organizer

    public static function create(int $userId, array $input): array
    {
        $data = Validator::validate($input, [
            'title' => 'required|string|min:3|max:100',
            'description' => 'nullable|string|max:2000',
            'city_id' => 'required|int',
            'visibility' => 'required|in:' . implode(',', self::VISIBILITIES),
            'club_id' => 'nullable|int',
            'meeting_point_label' => 'required|string|min:3|max:120',
            'starts_at' => 'required|string',
            'expected_duration_minutes' => 'required|int',
            'expected_distance_meters' => 'nullable|int',
            'pace' => 'in:relaxed,moderate,brisk',
            'max_participants' => 'nullable|int',
            'requires_approval' => 'bool',
            'share_to_feed' => 'bool',
            'public_place_confirmed' => 'required|accepted',
        ]);
        [$lat, $lng] = self::coordinates($input, true);
        $errors = [];
        if (!CityService::isActive($data['city_id'])) {
            $errors['city_id'] = __('validation.city');
        }
        $startsAt = self::parseStart($data['starts_at'], $errors);
        self::checkNumbers($data, $errors);
        $clubId = $data['club_id'] ?? null;
        if ($data['visibility'] === 'club' && !$clubId) {
            $errors['club_id'] = __('validation.required');
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        if ($clubId) {
            self::requireClubMember($userId, $clubId);
        }
        \Cityrova\Modules\Account\EligibilityService::requireForEvent($userId, $data['visibility']);
        RateLimiter::enforce('event-create:' . $userId, 10, 86400);

        $duration = $data['expected_duration_minutes'];
        [$endsAt, $chatClosesAt] = self::window($startsAt, $duration);
        $share = $data['share_to_feed'] ?? ($data['visibility'] !== 'private');

        $eventId = Database::transaction(static function () use ($userId, $data, $lat, $lng, $startsAt, $endsAt, $chatClosesAt, $clubId, $share): int {
            $eventId = Database::insert(
                'INSERT INTO walk_events (slug, organizer_user_id, club_id, title, description, city_id, visibility, status,
                    meeting_point_label, meeting_lat, meeting_lng, starts_at, ends_at, expected_duration_minutes,
                    expected_distance_meters, pace, max_participants, requires_approval, participant_count, chat_closes_at, created_at, updated_at)
                 VALUES (:slug, :u, :club, :t, :d, :city, :v, \'scheduled\', :ml, :lat, :lng, :s, :e, :dur, :dist, :pace, :max, :ra, 1, :cc,
                    UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                [
                    'slug' => self::slug($data['title']),
                    'u' => $userId,
                    'club' => $clubId,
                    't' => trim($data['title']),
                    'd' => isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null,
                    'city' => $data['city_id'],
                    'v' => $data['visibility'],
                    'ml' => trim($data['meeting_point_label']),
                    'lat' => $lat,
                    'lng' => $lng,
                    's' => $startsAt,
                    'e' => $endsAt,
                    'dur' => $data['expected_duration_minutes'],
                    'dist' => $data['expected_distance_meters'] ?? null,
                    'pace' => $data['pace'] ?? 'moderate',
                    'max' => $data['max_participants'] ?? null,
                    'ra' => !empty($data['requires_approval']) ? 1 : 0,
                    'cc' => $chatClosesAt,
                ]
            );
            Database::insert(
                'INSERT INTO walk_event_participants (event_id, user_id, role, status, safety_ack_at, requested_at, decided_at)
                 VALUES (:e, :u, \'organizer\', \'going\', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                ['e' => $eventId, 'u' => $userId]
            );
            // Walk Invitation Post: the feed card that points to the walk (never for invite-only walks).
            if ($share && $data['visibility'] !== 'private') {
                Database::insert(
                    'INSERT INTO posts (user_id, club_id, post_type, walk_event_id, visibility, created_at, updated_at)
                     VALUES (:u, :c, \'walk_invitation\', :e, :v, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                    [
                        'u' => $userId,
                        'c' => $data['visibility'] === 'club' ? $clubId : null,
                        'e' => $eventId,
                        'v' => $data['visibility'],
                    ]
                );
            }
            return $eventId;
        });
        return self::show($userId, $eventId);
    }

    /** Only before the walk starts. Changing time or meeting point notifies everyone going. */
    public static function update(int $userId, int $eventId, array $input): array
    {
        $event = self::requireOrganizer($userId, $eventId);
        self::requireUpcoming($event);
        $data = Validator::validate($input, [
            'title' => 'string|min:3|max:100',
            'description' => 'nullable|string|max:2000',
            'meeting_point_label' => 'string|min:3|max:120',
            'starts_at' => 'string',
            'expected_duration_minutes' => 'int',
            'expected_distance_meters' => 'nullable|int',
            'pace' => 'in:relaxed,moderate,brisk',
            'max_participants' => 'nullable|int',
            'requires_approval' => 'bool',
        ]);
        $errors = [];
        $coords = array_key_exists('meeting_lat', $input) || array_key_exists('meeting_lng', $input)
            ? self::coordinates($input, true) : null;
        $startsAt = isset($data['starts_at']) ? self::parseStart($data['starts_at'], $errors) : $event['starts_at'];
        self::checkNumbers($data, $errors);
        if (array_key_exists('max_participants', $data) && $data['max_participants'] !== null
            && $data['max_participants'] < (int) $event['participant_count']) {
            $errors['max_participants'] = __('events.below_going', ['n' => (int) $event['participant_count']]);
        }
        if ($errors) {
            throw new ValidationException($errors);
        }

        $sets = [];
        $params = ['id' => $eventId];
        foreach (['title', 'meeting_point_label', 'pace', 'expected_distance_meters', 'max_participants'] as $column) {
            if (array_key_exists($column, $data)) {
                $sets[] = "{$column} = :{$column}";
                $params[$column] = is_string($data[$column]) ? trim($data[$column]) : $data[$column];
            }
        }
        if (array_key_exists('description', $data)) {
            $sets[] = 'description = :description';
            $params['description'] = $data['description'] !== null && trim($data['description']) !== '' ? trim($data['description']) : null;
        }
        if (array_key_exists('requires_approval', $data)) {
            $sets[] = 'requires_approval = :ra';
            $params['ra'] = $data['requires_approval'] ? 1 : 0;
        }
        if ($coords) {
            $sets[] = 'meeting_lat = :lat, meeting_lng = :lng';
            $params['lat'] = $coords[0];
            $params['lng'] = $coords[1];
        }
        $duration = $data['expected_duration_minutes'] ?? (int) $event['expected_duration_minutes'];
        if (isset($data['starts_at']) || isset($data['expected_duration_minutes'])) {
            [$endsAt, $chatClosesAt] = self::window($startsAt, $duration);
            $sets[] = 'starts_at = :s, ends_at = :e, chat_closes_at = :cc, expected_duration_minutes = :dur';
            $params += ['s' => $startsAt, 'e' => $endsAt, 'cc' => $chatClosesAt, 'dur' => $duration];
            if ($startsAt !== $event['starts_at']) {
                $sets[] = 'reminder_sent_at = NULL';
            }
        }
        if (!$sets) {
            return self::show($userId, $eventId);
        }
        Database::execute('UPDATE walk_events SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE id = :id', $params);

        if (array_key_exists('requires_approval', $data) && !$data['requires_approval'] && $event['requires_approval']) {
            self::admitPending($eventId, $userId);
        }
        $material = ($startsAt !== $event['starts_at'])
            || (isset($data['meeting_point_label']) && trim($data['meeting_point_label']) !== $event['meeting_point_label'])
            || ($coords && ((float) $coords[0] !== (float) $event['meeting_lat'] || (float) $coords[1] !== (float) $event['meeting_lng']));
        if ($material) {
            $fresh = self::find($eventId);
            foreach (self::memberIds($eventId, ['going'], $userId) as $memberId) {
                NotificationService::notify($memberId, 'event_updated', $userId, self::payload($fresh));
            }
        }
        return self::show($userId, $eventId);
    }

    /** Cancels an upcoming or ongoing walk; the chat becomes read-only at once. */
    public static function cancel(int $userId, int $eventId): void
    {
        $event = self::requireOrganizer($userId, $eventId);
        if ($event['status'] !== 'scheduled' || self::ts($event['ends_at']) <= time()) {
            throw new HttpException(409, 'EVENT_CLOSED', __('events.closed'));
        }
        Database::execute(
            'UPDATE walk_events SET status = \'cancelled\', cancelled_at = UTC_TIMESTAMP(), chat_closes_at = UTC_TIMESTAMP(),
                    updated_at = UTC_TIMESTAMP() WHERE id = :id',
            ['id' => $eventId]
        );
        foreach (self::memberIds($eventId, ['going', 'pending', 'invited', 'waitlist'], $userId) as $memberId) {
            NotificationService::notify($memberId, 'event_cancelled', $userId, self::payload($event));
        }
    }

    /** Creates the next occurrence of a walk (+7 days by default, or starts_at). */
    public static function repeat(int $organizerId, int $eventId, array $input = []): array
    {
        $src = self::requireOrganizer($organizerId, $eventId);
        if (!empty($input['starts_at']) && is_string($input['starts_at'])) {
            $startsAt = $input['starts_at'];
        } else {
            $ts = self::ts($src['starts_at']) + 7 * 86400;
            $minTs = time() + (self::MIN_LEAD_MINUTES + 1) * 60;
            while ($ts < $minTs) {
                $ts += 7 * 86400;
            }
            $startsAt = gmdate('Y-m-d\TH:i:s\Z', $ts);
        }
        $next = self::create($organizerId, [
            'title' => (string) $src['title'],
            'description' => $src['description'],
            'club_id' => $src['club_id'] !== null ? (int) $src['club_id'] : null,
            'city_id' => (int) $src['city_id'],
            'visibility' => (string) $src['visibility'],
            'meeting_point_label' => (string) $src['meeting_point_label'],
            'meeting_lat' => (float) $src['meeting_lat'],
            'meeting_lng' => (float) $src['meeting_lng'],
            'starts_at' => $startsAt,
            'expected_duration_minutes' => (int) $src['expected_duration_minutes'],
            'expected_distance_meters' => $src['expected_distance_meters'] !== null ? (int) $src['expected_distance_meters'] : null,
            'pace' => (string) $src['pace'],
            'max_participants' => $src['max_participants'] !== null ? (int) $src['max_participants'] : null,
            'requires_approval' => (bool) $src['requires_approval'],
            'share_to_feed' => !empty($input['share_to_feed']),
            'public_place_confirmed' => true,
        ]);
        // Whoever tapped "I'd come again" after the last one is invited to this one.
        return RecapService::inviteAgain($src, $next) > 0 ? self::show($organizerId, $next['id']) : $next;
    }

    /** Invites people the organizer is connected with (a follow either way). @return array{invited:int, skipped:list<int>} */
    public static function invite(int $organizerId, int $eventId, mixed $userIds): array
    {
        $event = self::requireOrganizer($organizerId, $eventId);
        self::requireUpcoming($event);
        if (!is_array($userIds) || !$userIds) {
            throw new ValidationException(['user_ids' => __('validation.required')]);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id) => $id > 0 && $id !== $organizerId)));
        if (count($ids) > self::INVITE_BATCH) {
            throw new ValidationException(['user_ids' => __('validation.max', ['max' => self::INVITE_BATCH])]);
        }
        RateLimiter::enforce('event-invite:' . $organizerId, 50, 86400);
        $invited = 0;
        $skipped = [];
        foreach ($ids as $id) {
            $connected = Database::fetchValue(
                "SELECT 1 FROM users u WHERE u.id = :id AND u.status = 'active' AND EXISTS (
                    SELECT 1 FROM user_follows f WHERE f.status = 'accepted'
                      AND ((f.follower_user_id = :o1 AND f.followed_user_id = :t1) OR (f.follower_user_id = :t2 AND f.followed_user_id = :o2)))",
                ['id' => $id, 'o1' => $organizerId, 't1' => $id, 't2' => $id, 'o2' => $organizerId]
            );
            $existing = self::participant($eventId, $id);
            if (!$connected || GraphService::blockedEither($organizerId, $id)
                || ($existing && in_array($existing['status'], ['going', 'pending', 'invited', 'removed'], true))) {
                $skipped[] = $id;
                continue;
            }
            Database::execute(
                'INSERT INTO walk_event_participants (event_id, user_id, role, status, requested_at)
                 VALUES (:e, :u, \'participant\', \'invited\', UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE status = \'invited\', requested_at = UTC_TIMESTAMP(), decided_at = NULL',
                ['e' => $eventId, 'u' => $id]
            );
            NotificationService::notify($id, 'event_invite', $organizerId, self::payload($event));
            $invited++;
        }
        return ['invited' => $invited, 'skipped' => $skipped];
    }

    /** Approves or declines a pending join request. */
    public static function decide(int $organizerId, int $eventId, int $userId, string $decision): void
    {
        $event = self::requireOrganizer($organizerId, $eventId);
        if (!in_array($decision, ['approve', 'decline'], true)) {
            throw new ValidationException(['decision' => __('validation.in')]);
        }
        $p = self::participant($eventId, $userId);
        if (!$p || $p['status'] !== 'pending') {
            throw HttpException::notFound(__('events.request_not_found'));
        }
        if ($decision === 'decline') {
            Database::execute(
                'UPDATE walk_event_participants SET status = \'declined\', decided_at = UTC_TIMESTAMP() WHERE id = :id',
                ['id' => (int) $p['id']]
            );
            return;
        }
        self::requireUpcoming($event);
        Database::transaction(static function () use ($eventId, $p): void {
            self::lockCapacity($eventId);
            Database::execute(
                'UPDATE walk_event_participants SET status = \'going\', decided_at = UTC_TIMESTAMP() WHERE id = :id',
                ['id' => (int) $p['id']]
            );
            self::recount($eventId);
        });
        NotificationService::notify($userId, 'event_approved', $organizerId, self::payload($event));
    }

    public static function removeParticipant(int $organizerId, int $eventId, int $userId): void
    {
        $event = self::requireOrganizer($organizerId, $eventId);
        $p = self::participant($eventId, $userId);
        if (!$p || $userId === $organizerId || !in_array($p['status'], ['going', 'pending', 'invited', 'waitlist'], true)) {
            throw HttpException::notFound(__('events.not_participant'));
        }
        $wasGoing = $p['status'] === 'going';
        Database::execute(
            'UPDATE walk_event_participants SET status = \'removed\', decided_at = UTC_TIMESTAMP() WHERE id = :id',
            ['id' => (int) $p['id']]
        );
        self::recount($eventId);
        if ($wasGoing && self::phase($event) === 'upcoming') {
            self::admitQueue($eventId, $organizerId, 'waitlist', 1);
        }
    }

    // ------------------------------------------------------------------ participants

    /**
     * Join (or request to join). People who are not Walking Buddies of the organizer must first
     * acknowledge the safety notice (safety_ack=true). An invitation counts as approval.
     */
    public static function join(int $userId, int $eventId, array $input = []): array
    {
        $event = self::requireVisible($userId, $eventId);
        if ((int) $event['organizer_user_id'] === $userId) {
            return self::show($userId, $eventId);
        }
        self::requireUpcoming($event);
        $existing = self::participant($eventId, $userId);
        if ($existing && in_array($existing['status'], ['going', 'pending', 'waitlist'], true)) {
            return self::show($userId, $eventId);
        }
        if ($existing && in_array($existing['status'], ['declined', 'removed'], true)) {
            throw HttpException::forbidden(__('events.not_allowed'));
        }
        $ack = in_array($input['safety_ack'] ?? null, [true, 1, '1', 'true', 'yes', 'on'], true);
        if (!$ack && !($existing['safety_ack_at'] ?? null) && !GraphService::areBuddies($userId, (int) $event['organizer_user_id'])) {
            throw new ValidationException(['safety_ack' => __('events.safety_ack_required')]);
        }
        RateLimiter::enforce('event-join:' . $userId, 30, 3600);
        $invited = $existing && $existing['status'] === 'invited';
        $wantWaitlist = in_array($input['waitlist'] ?? null, [true, 1, '1', 'true', 'yes', 'on'], true);
        $initialStatus = $event['requires_approval'] && !$invited ? 'pending' : 'going';

        $finalStatus = Database::transaction(static function () use ($eventId, $userId, $initialStatus, $ack, $wantWaitlist): string {
            $status = $initialStatus;
            if ($status === 'going') {
                try {
                    self::lockCapacity($eventId);
                } catch (HttpException $e) {
                    if ($wantWaitlist && $e->errorCode === 'EVENT_FULL') {
                        $status = 'waitlist';
                    } else {
                        throw $e;
                    }
                }
            }
            Database::execute(
                'INSERT INTO walk_event_participants (event_id, user_id, role, status, safety_ack_at, requested_at, decided_at)
                 VALUES (:e, :u, \'participant\', :s, IF(:ack = 1, UTC_TIMESTAMP(), NULL), UTC_TIMESTAMP(), IF(:s2 = \'going\', UTC_TIMESTAMP(), NULL))
                 ON DUPLICATE KEY UPDATE status = VALUES(status), decided_at = VALUES(decided_at),
                    safety_ack_at = COALESCE(safety_ack_at, VALUES(safety_ack_at)), requested_at = UTC_TIMESTAMP()',
                ['e' => $eventId, 'u' => $userId, 's' => $status, 's2' => $status, 'ack' => $ack ? 1 : 0]
            );
            self::recount($eventId);
            return $status;
        });
        if ($finalStatus !== 'waitlist') {
            NotificationService::notify(
                (int) $event['organizer_user_id'],
                $finalStatus === 'going' ? 'event_joined' : 'event_join_request',
                $userId,
                self::payload($event)
            );
        }
        return self::show($userId, $eventId);
    }

    /** Leave, withdraw a request, leave a waitlist or turn down an invitation. The organizer cancels instead. */
    public static function leave(int $userId, int $eventId): void
    {
        $event = self::find($eventId);
        $p = self::participant($eventId, $userId);
        if (!$event || !$p || !in_array($p['status'], ['going', 'pending', 'invited', 'waitlist'], true)) {
            throw HttpException::notFound(__('events.not_participant'));
        }
        if ($p['role'] === 'organizer') {
            throw new HttpException(409, 'ORGANIZER_CANNOT_LEAVE', __('events.organizer_cannot_leave'));
        }
        $wasGoing = $p['status'] === 'going';
        Database::execute(
            'UPDATE walk_event_participants SET status = \'left\', decided_at = UTC_TIMESTAMP() WHERE id = :id',
            ['id' => (int) $p['id']]
        );
        self::recount($eventId);
        if ($wasGoing && self::phase($event) === 'upcoming') {
            self::admitQueue($eventId, (int) $event['organizer_user_id'], 'waitlist', 1);
        }
    }

    /** «Thank the Organizer»: once per participant, after the walk. */
    public static function thank(int $userId, int $eventId): array
    {
        $event = self::requireVisible($userId, $eventId);
        $p = self::participant($eventId, $userId);
        if (!$p || $p['status'] !== 'going' || $p['role'] !== 'participant') {
            throw HttpException::forbidden(__('events.participants_only'));
        }
        if (self::phase($event) !== 'ended') {
            throw new HttpException(409, 'EVENT_NOT_ENDED', __('events.not_ended'));
        }
        $changed = Database::execute(
            'UPDATE walk_event_participants SET thanked_organizer = 1 WHERE id = :id AND thanked_organizer = 0',
            ['id' => (int) $p['id']]
        );
        if ($changed > 0) {
            NotificationService::notify((int) $event['organizer_user_id'], 'event_thanks', $userId, self::payload($event));
        }
        return self::show($userId, $eventId);
    }

    /** @return array{0:list<array>,1:?string} going: participants and organizer; pending/invited: organizer only */
    public static function participants(int $viewerId, int $eventId, string $status, mixed $cursor, mixed $limit): array
    {
        $event = self::requireVisible($viewerId, $eventId);
        $isOrganizer = (int) $event['organizer_user_id'] === $viewerId;
        $status = in_array($status, ['going', 'pending', 'invited', 'waitlist'], true) ? $status : 'going';
        if ($status !== 'going' && !$isOrganizer) {
            throw HttpException::forbidden(__('events.organizer_only'));
        }
        if (!$isOrganizer && !self::isGoing($eventId, $viewerId)) {
            throw HttpException::forbidden(__('events.participants_only'));
        }
        $limit = Cursor::limit($limit, 50, 100);
        $after = Cursor::decode($cursor);
        $after = $after === PHP_INT_MAX ? 0 : $after;
        $rows = Database::fetchAll(
            "SELECT p.id, p.user_id, p.role, p.status, p.requested_at, p.decided_at, p.thanked_organizer FROM walk_event_participants p
             JOIN users u ON u.id = p.user_id AND u.status = 'active'
             WHERE p.event_id = :e AND p.status = :s AND p.id > :after"
            . GraphService::notBlockedSql('p.user_id', $viewerId) .
            ' ORDER BY p.id ASC LIMIT ' . ($limit + 1),
            ['e' => $eventId, 's' => $status, 'after' => $after] + GraphService::notBlockedParams($viewerId)
        );
        [$rows, $next] = Cursor::page($rows, $limit);
        // With how the viewer stands with each, so the list can offer Follow after the walk.
        $cards = array_column(GraphService::withStanding($viewerId, array_map(static fn ($r) => (int) $r['user_id'], $rows)), null, 'id');
        $items = [];
        foreach ($rows as $r) {
            if (isset($cards[(int) $r['user_id']])) {
                $items[] = [
                    'user' => $cards[(int) $r['user_id']],
                    'role' => $r['role'],
                    'status' => $r['status'],
                    'since' => iso8601($r['decided_at'] ?? $r['requested_at']),
                ];
            }
        }
        return [$items, $next];
    }

    // ------------------------------------------------------------------ reading

    public static function show(int $viewerId, int $eventId): array
    {
        return self::hydrate([self::requireVisible($viewerId, $eventId)], $viewerId, true)[0];
    }

    /**
     * scope=upcoming (default): walks you can see that have not ended, soonest first; filters city_id, club_id.
     * scope=mine: walks you organize, joined, requested or were invited to, still upcoming or with an open chat.
     * scope=past: walks you went to that have ended or were cancelled, newest first.
     * @return array{0:list<array>,1:?string}
     */
    public static function list(int $viewerId, array $query): array
    {
        $scope = in_array($query['scope'] ?? 'upcoming', ['upcoming', 'mine', 'past'], true) ? ($query['scope'] ?? 'upcoming') : 'upcoming';
        $limit = Cursor::limit($query['limit'] ?? null, 20, 50);
        [$vis, $params] = EventVisibility::where($viewerId);
        $where = [$vis];
        $desc = $scope === 'past';

        if ($scope === 'upcoming') {
            $where[] = "e.status = 'scheduled' AND e.ends_at > UTC_TIMESTAMP()";
            if (!empty($query['city_id']) && ctype_digit((string) $query['city_id'])) {
                $where[] = 'e.city_id = :city';
                $params['city'] = (int) $query['city_id'];
            }
            if (!empty($query['club_id']) && ctype_digit((string) $query['club_id'])) {
                $where[] = 'e.club_id = :club';
                $params['club'] = (int) $query['club_id'];
            }
            self::listFilters($query, $where, $params);
        } else {
            if (!$viewerId) {
                return [[], null];
            }
            $where[] = 'EXISTS (SELECT 1 FROM walk_event_participants mp WHERE mp.event_id = e.id AND mp.user_id = :me AND mp.status IN ('
                . ($scope === 'mine' ? "'going','pending','invited','waitlist'" : "'going'") . '))';
            $params['me'] = $viewerId;
            $where[] = $scope === 'mine'
                ? "((e.status = 'scheduled' AND e.ends_at > UTC_TIMESTAMP()) OR (e.status <> 'removed' AND e.chat_closes_at > UTC_TIMESTAMP()))"
                : "(e.status = 'cancelled' OR e.ends_at <= UTC_TIMESTAMP())";
        }

        $c = self::decodeCursor($query['cursor'] ?? null);
        if ($c) {
            $where[] = $desc
                ? '(e.starts_at < :cs OR (e.starts_at = :cs2 AND e.id < :ci))'
                : '(e.starts_at > :cs OR (e.starts_at = :cs2 AND e.id > :ci))';
            $params += ['cs' => $c[0], 'cs2' => $c[0], 'ci' => $c[1]];
        }
        $order = $desc ? 'e.starts_at DESC, e.id DESC' : 'e.starts_at ASC, e.id ASC';
        $rows = Database::fetchAll(
            'SELECT e.* FROM walk_events e WHERE ' . implode(' AND ', $where) . " ORDER BY {$order} LIMIT " . ($limit + 1),
            $params
        );
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $next = $hasMore && $rows ? self::encodeCursor(end($rows)['starts_at'], (int) end($rows)['id']) : null;
        return [self::hydrate($rows, $viewerId, false), $next];
    }

    /** Radius of "near me", in km. */
    public const NEAR_KM = 5.0;

    /**
     * The upcoming list's filters: a start window (from/to, ISO 8601), pace, distance (short under 5 km,
     * medium 5 to 10, long over 10) and near (lat,lng). "Near" compares against the meeting point rounded to
     * about a kilometre, so moving the centre around cannot find the exact point, which only people going see.
     */
    public static function listFilters(array $query, array &$where, array &$params): void
    {
        foreach (['from' => '>=', 'to' => '<'] as $key => $op) {
            $t = is_string($query[$key] ?? null) ? strtotime($query[$key]) : false;
            if ($t !== false && $t > 0) {
                $where[] = "e.starts_at {$op} :{$key}";
                $params[$key] = gmdate('Y-m-d H:i:s', $t);
            }
        }
        if (in_array($query['pace'] ?? null, ['relaxed', 'moderate', 'brisk'], true)) {
            $where[] = 'e.pace = :pace';
            $params['pace'] = $query['pace'];
        }
        $range = ['short' => [0, 5000], 'medium' => [5000, 10001], 'long' => [10001, 1000000]][$query['distance'] ?? ''] ?? null;
        if ($range) {
            $where[] = 'e.expected_distance_meters >= :dmin AND e.expected_distance_meters < :dmax';
            $params += ['dmin' => $range[0], 'dmax' => $range[1]];
        }
        if (is_string($query['near'] ?? null) && preg_match('/^(-?\d{1,2}(?:\.\d+)?),(-?\d{1,3}(?:\.\d+)?)$/', $query['near'], $m)
            && abs((float) $m[1]) <= 90 && abs((float) $m[2]) <= 180) {
            $where[] = '(6371 * 2 * ASIN(SQRT(POW(SIN(RADIANS(ROUND(e.meeting_lat, 2) - :nlat) / 2), 2)
                + COS(RADIANS(:nlat2)) * COS(RADIANS(ROUND(e.meeting_lat, 2))) * POW(SIN(RADIANS(ROUND(e.meeting_lng, 2) - :nlng) / 2), 2)))) <= :nkm';
            $params += ['nlat' => (float) $m[1], 'nlat2' => (float) $m[1], 'nlng' => (float) $m[2], 'nkm' => self::NEAR_KM];
        }
    }

    /** Short card for feeds and posts (only for events the viewer can see). @return array<int, array> */
    public static function summaries(array $eventIds, int $viewerId): array
    {
        $eventIds = array_values(array_unique(array_filter(array_map('intval', $eventIds))));
        if (!$eventIds) {
            return [];
        }
        [$vis, $params] = EventVisibility::where($viewerId);
        [$in, $inParams] = Database::in($eventIds, 'es');
        $out = [];
        $rows = Database::fetchAll(
            "SELECT e.*, c.timezone AS city_timezone FROM walk_events e LEFT JOIN cities c ON c.id = e.city_id
             WHERE e.id IN ({$in}) AND {$vis}",
            $inParams + $params
        );
        foreach ($rows as $e) {
            $out[(int) $e['id']] = [
                'id' => (int) $e['id'],
                'slug' => $e['slug'],
                'title' => $e['title'],
                'starts_at' => iso8601($e['starts_at']),
                'meeting_point_label' => $e['meeting_point_label'],
                'timezone' => $e['city_timezone'], // the walk happens in its city's time
                'pace' => $e['pace'],
                'phase' => self::phase($e),
                'participant_count' => (int) $e['participant_count'],
                'max_participants' => $e['max_participants'] !== null ? (int) $e['max_participants'] : null,
                'web_url' => absolute_url('/walks/' . $e['slug']),
            ];
        }
        return $out;
    }

    /**
     * Batch API shape. $detail adds the organizer's "thanks received" trust signal.
     * @param list<array> $rows walk_events rows the viewer may see
     */
    public static function hydrate(array $rows, int $viewerId, bool $detail = false): array
    {
        if (!$rows) {
            return [];
        }
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        $organizerIds = array_values(array_unique(array_map(static fn ($r) => (int) $r['organizer_user_id'], $rows)));
        $cards = UserCards::load($organizerIds);

        $mine = [];
        $unread = [];
        $buddies = [];
        if ($viewerId) {
            [$in, $p] = Database::in($ids, 'hm');
            foreach (Database::fetchAll("SELECT * FROM walk_event_participants WHERE user_id = :v AND event_id IN ({$in})", $p + ['v' => $viewerId]) as $r) {
                $mine[(int) $r['event_id']] = $r;
            }
            $goingIds = array_keys(array_filter($mine, static fn ($r) => $r['status'] === 'going'));
            if ($goingIds) {
                [$gin, $gp] = Database::in($goingIds, 'hu');
                foreach (Database::fetchAll(
                    "SELECT m.event_id, COUNT(*) AS n FROM walk_event_messages m
                     JOIN walk_event_participants p ON p.event_id = m.event_id AND p.user_id = :v1
                     WHERE m.event_id IN ({$gin}) AND m.id > p.last_read_message_id AND m.sender_user_id <> :v2 AND m.deleted_at IS NULL
                     GROUP BY m.event_id",
                    $gp + ['v1' => $viewerId, 'v2' => $viewerId]
                ) as $r) {
                    $unread[(int) $r['event_id']] = (int) $r['n'];
                }
            }
            [$oin, $op] = Database::in($organizerIds, 'hb');
            foreach (Database::fetchAll(
                "SELECT a.followed_user_id FROM user_follows a
                 JOIN user_follows b ON b.follower_user_id = a.followed_user_id AND b.followed_user_id = a.follower_user_id AND b.status = 'accepted'
                 WHERE a.follower_user_id = :v AND a.status = 'accepted' AND a.followed_user_id IN ({$oin})",
                $op + ['v' => $viewerId]
            ) as $r) {
                $buddies[(int) $r['followed_user_id']] = true;
            }
        }

        $clubIds = array_values(array_unique(array_filter(array_map(static fn ($r) => (int) $r['club_id'], $rows))));
        $clubs = [];
        if ($clubIds) {
            [$cin, $cp] = Database::in($clubIds, 'hc');
            foreach (Database::fetchAll("SELECT id, slug, name FROM walking_clubs WHERE id IN ({$cin})", $cp) as $c) {
                $clubs[(int) $c['id']] = ['id' => (int) $c['id'], 'slug' => $c['slug'], 'name' => $c['name']];
            }
        }
        $thanks = [];
        if ($detail) {
            [$tin, $tp] = Database::in($organizerIds, 'ht');
            foreach (Database::fetchAll(
                "SELECT e.organizer_user_id, COUNT(*) AS n FROM walk_event_participants p JOIN walk_events e ON e.id = p.event_id
                 WHERE p.thanked_organizer = 1 AND e.organizer_user_id IN ({$tin}) GROUP BY e.organizer_user_id",
                $tp
            ) as $r) {
                $thanks[(int) $r['organizer_user_id']] = (int) $r['n'];
            }
        }
        $cities = [];

        return array_map(static function (array $e) use ($viewerId, $cards, $mine, $unread, $buddies, $clubs, $thanks, $detail, &$cities): array {
            $id = (int) $e['id'];
            $organizerId = (int) $e['organizer_user_id'];
            $me = $mine[$id] ?? null;
            $isOrganizer = $organizerId === $viewerId;
            $going = $me !== null && $me['status'] === 'going';
            $phase = self::phase($e);
            $max = $e['max_participants'] !== null ? (int) $e['max_participants'] : null;
            $count = (int) $e['participant_count'];
            $full = $max !== null && $count >= $max;
            $chatOpen = $going && self::chatOpen($e);
            $albumOpen = self::albumOpen($e, $going);
            $needsAck = $viewerId && !$isOrganizer && !$going && !isset($buddies[$organizerId]) && !($me['safety_ack_at'] ?? null);
            $myStatus = $me['status'] ?? null;
            $cityId = (int) $e['city_id'];
            if (!array_key_exists($cityId, $cities)) {
                $city = CityService::find($cityId);
                $cities[$cityId] = $city ? CityService::toApi($city) : null;
            }
            $organizer = $cards[$organizerId] ?? UserCards::unknown($organizerId);
            if ($detail) {
                $organizer['thanks_received'] = $thanks[$organizerId] ?? 0;
            }

            return [
                'id' => $id,
                'slug' => $e['slug'],
                'title' => $e['title'],
                'description' => $e['description'],
                'organizer' => $organizer,
                'club' => $e['club_id'] !== null ? ($clubs[(int) $e['club_id']] ?? null) : null,
                'city' => $cities[$cityId],
                'visibility' => $e['visibility'],
                'status' => $e['status'],
                'phase' => $phase,
                'meeting_point' => [
                    'label' => $e['meeting_point_label'],
                    // Coordinates only for people who are going (they are shown on the map to meet).
                    'lat' => $going ? (float) $e['meeting_lat'] : null,
                    'lng' => $going ? (float) $e['meeting_lng'] : null,
                ],
                'starts_at' => iso8601($e['starts_at']),
                'ends_at' => iso8601($e['ends_at']),
                'expected_duration_minutes' => (int) $e['expected_duration_minutes'],
                'expected_distance_meters' => $e['expected_distance_meters'] !== null ? (int) $e['expected_distance_meters'] : null,
                'pace' => $e['pace'],
                'max_participants' => $max,
                'participant_count' => $count,
                'spots_left' => $max !== null ? max(0, $max - $count) : null,
                'requires_approval' => (bool) $e['requires_approval'],
                'my_participation' => $me && !in_array($myStatus, ['left'], true)
                    ? ['status' => $myStatus, 'role' => $me['role'], 'thanked_organizer' => (bool) $me['thanked_organizer']]
                    : null,
                'chat' => $going ? [
                    'open' => $chatOpen,
                    'closes_at' => iso8601($e['chat_closes_at']),
                    'unread_count' => $unread[$id] ?? 0,
                ] : null,
                'safety_notice' => $needsAck ? __('events.safety_notice') : null,
                'can' => [
                    'join' => $viewerId > 0 && !$isOrganizer && $phase === 'upcoming'
                        && !in_array($myStatus, ['going', 'pending', 'waitlist', 'declined', 'removed'], true)
                        && (!$full || ($e['requires_approval'] && $myStatus !== 'invited')),
                    'waitlist' => $viewerId > 0 && !$isOrganizer && $phase === 'upcoming'
                        && $full && !$e['requires_approval']
                        && !in_array($myStatus, ['going', 'pending', 'waitlist', 'declined', 'removed'], true),
                    'leave' => !$isOrganizer && in_array($myStatus, ['going', 'pending', 'invited', 'waitlist'], true),
                    'repeat' => $isOrganizer && $e['status'] !== 'removed',
                    'edit' => $isOrganizer && $phase === 'upcoming',
                    'cancel' => $isOrganizer && in_array($phase, ['upcoming', 'live'], true),
                    'invite' => $isOrganizer && $phase === 'upcoming',
                    'chat' => $going && $e['status'] !== 'removed',
                    'chat_write' => $chatOpen,
                    'album' => $going && $e['status'] !== 'removed',
                    'album_upload' => $albumOpen,
                    'thank' => $going && !$isOrganizer && $phase === 'ended' && !($me['thanked_organizer'] ?? 0),
                ],
                'is_full' => $full,
                'recap' => $detail ? RecapService::state($e, $me, $viewerId) : null,
                'web_url' => absolute_url('/walks/' . $e['slug']),
                'created_at' => iso8601($e['created_at']),
            ];
        }, $rows);
    }

    /** upcoming | live | ended | cancelled | removed */
    public static function phase(array $event): string
    {
        if ($event['status'] === 'cancelled' || $event['status'] === 'removed') {
            return $event['status'];
        }
        $now = time();
        if ($event['status'] === 'scheduled' && self::ts($event['starts_at']) > $now) {
            return 'upcoming';
        }
        if ($event['status'] === 'scheduled' && self::ts($event['ends_at']) > $now) {
            return 'live';
        }
        return 'ended';
    }

    /** Photos go in from the start of the walk until ALBUM_DAYS after it ends (not for cancelled walks). */
    public static function albumOpen(array $event, bool $going): bool
    {
        return $going && in_array($event['status'], ['scheduled', 'completed'], true)
            && self::ts($event['starts_at']) <= time()
            && self::ts($event['ends_at']) + self::ALBUM_DAYS * 86400 > time();
    }

    public static function chatOpen(array $event): bool
    {
        return in_array($event['status'], ['scheduled', 'completed'], true) && self::ts($event['chat_closes_at']) > time();
    }

    // ------------------------------------------------------------------ worker

    /** Reminders one hour before, completion after the end. Each step claims its row first, so it runs once. */
    public static function housekeeping(): void
    {
        $due = Database::fetchAll(
            "SELECT * FROM walk_events WHERE status = 'scheduled' AND reminder_sent_at IS NULL
               AND starts_at > UTC_TIMESTAMP() AND starts_at <= UTC_TIMESTAMP() + INTERVAL :m MINUTE LIMIT 200",
            ['m' => self::REMINDER_MINUTES]
        );
        foreach ($due as $event) {
            if (Database::execute('UPDATE walk_events SET reminder_sent_at = UTC_TIMESTAMP() WHERE id = :id AND reminder_sent_at IS NULL', ['id' => (int) $event['id']]) === 0) {
                continue;
            }
            foreach (self::memberIds((int) $event['id'], ['going']) as $userId) {
                NotificationService::notify($userId, 'event_reminder', null, self::payload($event));
            }
        }

        $ended = Database::fetchAll("SELECT * FROM walk_events WHERE status = 'scheduled' AND ends_at <= UTC_TIMESTAMP() LIMIT 200");
        foreach ($ended as $event) {
            if (Database::execute("UPDATE walk_events SET status = 'completed', updated_at = UTC_TIMESTAMP() WHERE id = :id AND status = 'scheduled'", ['id' => (int) $event['id']]) === 0) {
                continue;
            }
            foreach (self::memberIds((int) $event['id'], ['going'], (int) $event['organizer_user_id']) as $userId) {
                NotificationService::notify($userId, 'event_completed', null, self::payload($event));
            }
            \Cityrova\Modules\Points\PointsService::groupWalkCompleted((int) $event['id']);
        }
    }

    /**
     * Account deletion. Walks the user organized are cancelled (participants are told) and then
     * deleted with their chat and album; the user's own messages, photos and participations go too.
     */
    public static function purgeUser(int $userId): void
    {
        $organized = Database::fetchAll('SELECT * FROM walk_events WHERE organizer_user_id = :u', ['u' => $userId]);
        foreach ($organized as $event) {
            $eventId = (int) $event['id'];
            if ($event['status'] === 'scheduled' && self::ts($event['ends_at']) > time()) {
                foreach (self::memberIds($eventId, ['going', 'pending', 'invited'], $userId) as $memberId) {
                    NotificationService::notify($memberId, 'event_cancelled', null, self::payload($event));
                }
            }
            MediaService::purge(array_map('intval', array_column(Database::fetchAll(
                'SELECT media_id FROM walk_event_album WHERE event_id = :e
                 UNION SELECT media_id FROM walk_event_messages WHERE event_id = :e2 AND media_id IS NOT NULL',
                ['e' => $eventId, 'e2' => $eventId]
            ), 'media_id')));
            // A recap without its walk would be an empty post.
            Database::execute("DELETE FROM posts WHERE walk_event_id = :e AND post_type = 'walk_recap'", ['e' => $eventId]);
            Database::execute('DELETE FROM walk_events WHERE id = :id', ['id' => $eventId]);
        }

        $joined = array_map('intval', array_column(Database::fetchAll(
            'SELECT event_id FROM walk_event_participants WHERE user_id = :u',
            ['u' => $userId]
        ), 'event_id'));
        Database::execute('DELETE FROM walk_event_participants WHERE user_id = :u', ['u' => $userId]);
        Database::execute('DELETE FROM walk_event_messages WHERE sender_user_id = :u', ['u' => $userId]);
        // Album rows go with the user's media (FK cascade) when AccountDeletionService purges it.
        foreach ($joined as $eventId) {
            self::recount($eventId);
        }
    }

    // ------------------------------------------------------------------ helpers

    public static function recount(int $eventId): void
    {
        Database::execute(
            'UPDATE walk_events SET participant_count = (SELECT COUNT(*) FROM walk_event_participants WHERE event_id = :e AND status = \'going\') WHERE id = :id',
            ['e' => $eventId, 'id' => $eventId]
        );
    }

    /** @return list<int> active users with one of the statuses, optionally without one user */
    public static function memberIds(int $eventId, array $statuses, int $except = 0): array
    {
        [$in, $params] = Database::in($statuses, 'ms');
        return array_map('intval', array_column(Database::fetchAll(
            "SELECT p.user_id FROM walk_event_participants p JOIN users u ON u.id = p.user_id AND u.status = 'active'
             WHERE p.event_id = :e AND p.status IN ({$in}) AND p.user_id <> :x",
            $params + ['e' => $eventId, 'x' => $except]
        ), 'user_id'));
    }

    public static function payload(array $event): array
    {
        return ['event_id' => (int) $event['id'], 'event_slug' => $event['slug'], 'title' => $event['title']];
    }

    public static function ts(?string $utc): int
    {
        return $utc ? (int) strtotime($utc . ' UTC') : 0;
    }

    private static function requireOrganizer(int $userId, int $eventId): array
    {
        $event = self::find($eventId);
        if (!$event || $event['status'] === 'removed') {
            throw HttpException::notFound(__('events.not_found'));
        }
        if ((int) $event['organizer_user_id'] !== $userId) {
            throw HttpException::forbidden(__('events.organizer_only'));
        }
        return $event;
    }

    private static function requireUpcoming(array $event): void
    {
        if (self::phase($event) !== 'upcoming') {
            throw new HttpException(409, 'EVENT_CLOSED', __('events.closed'));
        }
    }

    private static function requireClubMember(int $userId, int $clubId): void
    {
        $member = ClubService::membership($clubId, $userId);
        if (!$member || $member['status'] !== 'active' || !ClubService::isActive($clubId)) {
            throw HttpException::forbidden(__('clubs.members_only'));
        }
    }

    /** Locks the event row and fails with 409 when it is full. Call inside a transaction. */
    private static function lockCapacity(int $eventId): void
    {
        $row = Database::fetch('SELECT max_participants FROM walk_events WHERE id = :id FOR UPDATE', ['id' => $eventId]);
        if ($row && $row['max_participants'] !== null) {
            $going = (int) Database::fetchValue(
                'SELECT COUNT(*) FROM walk_event_participants WHERE event_id = :e AND status = \'going\'',
                ['e' => $eventId]
            );
            if ($going >= (int) $row['max_participants']) {
                throw new HttpException(409, 'EVENT_FULL', __('events.full'));
            }
        }
    }

    /** When approval is switched off, waiting requests are admitted in order while there is room. */
    private static function admitPending(int $eventId, int $organizerId): void
    {
        self::admitQueue($eventId, $organizerId, 'pending', PHP_INT_MAX);
    }

    /** Admits queued participants (`pending` or `waitlist`) in FIFO order up to capacity. */
    private static function admitQueue(int $eventId, int $organizerId, string $fromStatus, int $maxAdmit): void
    {
        $event = self::find($eventId);
        if (!$event) {
            return;
        }
        $queued = Database::fetchAll(
            'SELECT p.id, p.user_id FROM walk_event_participants p
             JOIN users u ON u.id = p.user_id AND u.status = \'active\'
             WHERE p.event_id = :e AND p.status = :s ORDER BY p.requested_at ASC, p.id ASC',
            ['e' => $eventId, 's' => $fromStatus]
        );
        $admitted = 0;
        foreach ($queued as $p) {
            if ($admitted >= $maxAdmit) {
                break;
            }
            try {
                Database::transaction(static function () use ($eventId, $p): void {
                    self::lockCapacity($eventId);
                    Database::execute(
                        'UPDATE walk_event_participants SET status = \'going\', decided_at = UTC_TIMESTAMP() WHERE id = :id',
                        ['id' => (int) $p['id']]
                    );
                    self::recount($eventId);
                });
            } catch (HttpException) {
                break; // full
            }
            $admitted++;
            NotificationService::notify((int) $p['user_id'], 'event_approved', $organizerId, self::payload($event));
        }
    }

    /** @return array{0:float,1:float} */
    private static function coordinates(array $input, bool $required): array
    {
        $errors = [];
        $out = [];
        foreach (['meeting_lat' => 90, 'meeting_lng' => 180] as $field => $bound) {
            $value = $input[$field] ?? null;
            if ($value === null || $value === '') {
                if ($required) {
                    $errors[$field] = __('validation.required');
                }
                continue;
            }
            if (!is_numeric($value) || abs((float) $value) > $bound) {
                $errors[$field] = __('validation.format');
                continue;
            }
            $out[] = round((float) $value, 6);
        }
        if (!$errors && count($out) === 2 && $out[0] === 0.0 && $out[1] === 0.0) {
            $errors['meeting_lat'] = __('validation.format');
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        return $out;
    }

    /** ISO 8601 with a time zone (Z or ±hh:mm), 15 minutes to 90 days ahead. Returns UTC "Y-m-d H:i:s". */
    private static function parseStart(string $value, array &$errors): string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/', $value)) {
            $errors['starts_at'] = __('events.bad_datetime');
            return '';
        }
        try {
            $at = (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            $errors['starts_at'] = __('events.bad_datetime');
            return '';
        }
        $ts = $at->getTimestamp();
        if ($ts < time() + self::MIN_LEAD_MINUTES * 60) {
            $errors['starts_at'] = __('events.too_soon', ['min' => self::MIN_LEAD_MINUTES]);
        } elseif ($ts > time() + self::MAX_AHEAD_DAYS * 86400) {
            $errors['starts_at'] = __('events.too_far', ['days' => self::MAX_AHEAD_DAYS]);
        }
        return $at->format('Y-m-d H:i:s');
    }

    private static function checkNumbers(array $data, array &$errors): void
    {
        $ranges = [
            'expected_duration_minutes' => [15, 600],
            'expected_distance_meters' => [100, 100000],
            'max_participants' => [2, 200],
        ];
        foreach ($ranges as $field => [$min, $max]) {
            if (isset($data[$field]) && ($data[$field] < $min || $data[$field] > $max)) {
                $errors[$field] = __('events.range', ['min' => $min, 'max' => $max]);
            }
        }
    }

    /** @return array{0:string,1:string} ends_at and chat_closes_at */
    private static function window(string $startsAt, int $minutes): array
    {
        $start = self::ts($startsAt);
        $end = $start + $minutes * 60;
        return [gmdate('Y-m-d H:i:s', $end), gmdate('Y-m-d H:i:s', $end + self::CHAT_GRACE_HOURS * 3600)];
    }

    /** Readable and unguessable: kyriakatiki-volta-sto-limani-3f9a1c */
    private static function slug(string $title): string
    {
        $base = strtolower(UserService::transliterate($title));
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', $base), '-');
        $base = substr($base !== '' ? $base : 'walk', 0, 80);
        do {
            $slug = rtrim($base, '-') . '-' . bin2hex(random_bytes(3));
        } while (Database::fetchValue('SELECT 1 FROM walk_events WHERE slug = :s', ['s' => $slug]));
        return $slug;
    }

    private static function encodeCursor(string $startsAt, int $id): string
    {
        return rtrim(strtr(base64_encode('e:' . self::ts($startsAt) . ':' . $id), '+/', '-_'), '=');
    }

    /** @return null|array{0:string,1:int} */
    private static function decodeCursor(mixed $cursor): ?array
    {
        if (!is_string($cursor) || $cursor === '' || strlen($cursor) > 60) {
            return null;
        }
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($raw === false || !preg_match('/^e:(\d{1,12}):(\d{1,19})$/', $raw, $m)) {
            return null;
        }
        return [gmdate('Y-m-d H:i:s', (int) $m[1]), (int) $m[2]];
    }
}
