<?php

declare(strict_types=1);

/* Shared helpers for tests that touch the development database. */

use Cityrova\Core\Database;
use Cityrova\Modules\Media\MediaService;
use Cityrova\Modules\User\UserService;

/** Creates a verified test user directly (no HTTP); emails end in @cityrova.test so cleanup finds them. */
function make_user(string $tag, string $visibility = 'public', ?string $password = null, bool $trusted = true): int
{
    $suffix = bin2hex(random_bytes(3));
    $id = UserService::create([
        'email' => "e2e-{$tag}-{$suffix}@cityrova.test",
        'password_hash' => $password !== null ? password_hash($password, PASSWORD_ARGON2ID) : null,
        'username' => substr("e2e_{$tag}_{$suffix}", 0, 30),
        'display_name' => 'E2E ' . ucfirst($tag),
        'date_of_birth' => '1991-03-14',
        'city_id' => 1,
        'email_verified' => true,
    ]);
    Database::execute(
        'UPDATE user_profiles SET profile_visibility = :v' . ($trusted ? ', creator_trusted_at = UTC_TIMESTAMP()' : '') . ' WHERE user_id = :u',
        ['v' => $visibility, 'u' => $id]
    );
    $GLOBALS['__test_user_ids'][] = $id;
    return $id;
}

function user_email(int $userId): string
{
    return (string) Database::fetchValue('SELECT email FROM users WHERE id = :id', ['id' => $userId]);
}

/** Removes every test user with their files, and clubs they created. */
function cleanup_test_users(): void
{
    $ids = array_map('intval', array_column(
        Database::fetchAll("SELECT id FROM users WHERE email LIKE 'e2e-%@cityrova.test'"),
        'id'
    ));
    // Accounts anonymised during a test no longer have an email; they were recorded at creation.
    $ids = array_values(array_unique(array_merge($ids, $GLOBALS['__test_user_ids'] ?? [])));
    if ($ids) {
        [$in, $params] = Database::in($ids, 'cu');
        MediaService::purge(array_map('intval', array_column(Database::fetchAll("SELECT id FROM media_files WHERE owner_user_id IN ({$in})", $params), 'id')));
        Database::execute("DELETE FROM walking_clubs WHERE creator_user_id IN ({$in})", $params);
        // Challenges keep their row when the creator goes (SET NULL); test ones go with the test users.
        Database::execute("DELETE FROM challenges WHERE creator_user_id IN ({$in})", $params);
        // Squads have no foreign key on their owner (ownership passes on); test ones go with the test users.
        Database::execute("DELETE FROM squads WHERE owner_user_id IN ({$in})", $params);
        [$in2, $params2] = Database::in($ids, 'cr');
        Database::execute("DELETE FROM user_reports WHERE reporter_user_id IN ({$in}) OR target_user_id IN ({$in2})", $params + $params2);
        Database::execute("DELETE FROM moderation_actions WHERE target_type = 'user' AND target_id IN ({$in})", $params);
        // GPS points live in a partitioned table without a foreign key, so they do not cascade.
        Database::execute("DELETE p FROM walking_points p JOIN walking_sessions s ON s.id = p.session_id WHERE s.user_id IN ({$in})", $params);
    }
    Database::execute("DELETE FROM walking_clubs WHERE slug LIKE 'e2e-%'");
    Database::execute("DELETE FROM users WHERE email LIKE 'e2e-%@cityrova.test'");
    if ($ids) {
        [$in, $params] = Database::in($ids, 'cd');
        Database::execute("DELETE FROM audit_logs WHERE target_type = 'user' AND target_id IN ({$in})", $params);
        Database::execute("DELETE FROM account_deletion_requests WHERE user_id IN ({$in})", $params);
        Database::execute("DELETE FROM users WHERE id IN ({$in})", $params);
    }
    $GLOBALS['__test_user_ids'] = [];
    drop_orphan_push_jobs();
    // GPS jobs for walks or users that are gone.
    Database::execute(
        "DELETE j FROM jobs j LEFT JOIN walking_sessions s ON s.id = JSON_VALUE(j.payload_json, '$.session_id')
         WHERE j.job = 'walk.process' AND j.reserved_at IS NULL AND s.id IS NULL"
    );
    Database::execute(
        "DELETE j FROM jobs j LEFT JOIN users u ON u.id = JSON_VALUE(j.payload_json, '$.user_id')
         WHERE j.job = 'walk.remask' AND j.reserved_at IS NULL AND u.id IS NULL"
    );
}

/** Push jobs whose notifications or walk were deleted with the test users would only idle in the queue. */
function drop_orphan_push_jobs(): void
{
    foreach (Database::fetchAll("SELECT id, job, payload_json FROM jobs WHERE job IN ('push.notifications', 'event.chat_push', 'dm.push') AND reserved_at IS NULL") as $job) {
        $payload = json_decode((string) $job['payload_json'], true) ?: [];
        if ($job['job'] === 'push.notifications') {
            $ids = array_map('intval', (array) ($payload['ids'] ?? []));
            [$in, $params] = $ids ? Database::in($ids, 'pj') : ['0', []];
            $alive = (bool) Database::fetchValue("SELECT 1 FROM notifications WHERE id IN ({$in}) LIMIT 1", $params);
        } elseif ($job['job'] === 'dm.push') {
            $alive = (bool) Database::fetchValue('SELECT 1 FROM dm_messages WHERE id = :id', ['id' => (int) ($payload['message_id'] ?? 0)]);
        } else {
            $alive = (bool) Database::fetchValue('SELECT 1 FROM walk_events WHERE id = :id', ['id' => (int) ($payload['event_id'] ?? 0)]);
        }
        if (!$alive) {
            Database::execute('DELETE FROM jobs WHERE id = :id', ['id' => (int) $job['id']]);
        }
    }
}

/**
 * A JPEG with an APP1/Exif block holding Orientation = 6 (rotate 90° CW) and an ImageDescription
 * that contains a GPS-like marker. The processed output must contain neither.
 */
function jpeg_with_exif(int $width = 64, int $height = 32): string
{
    $img = imagecreatetruecolor($width, $height);
    imagefill($img, 0, 0, imagecolorallocate($img, 194, 48, 111));
    imagefilledrectangle($img, 0, 0, (int) ($width / 4), $height, imagecolorallocate($img, 242, 194, 48));
    ob_start();
    imagejpeg($img, null, 90);
    $jpeg = (string) ob_get_clean();
    imagedestroy($img);

    $text = "GPSLatitude-TEST 35.3387N 25.1442E\0";
    $ifdEntries = 2;
    $valueOffset = 8 + 2 + $ifdEntries * 12 + 4;
    $tiff = "MM\x00\x2A" . pack('N', 8)
        . pack('n', $ifdEntries)
        . pack('nnN', 0x010E, 2, strlen($text)) . pack('N', $valueOffset)   // ImageDescription
        . pack('nnN', 0x0112, 3, 1) . pack('n', 6) . "\x00\x00"           // Orientation = 6
        . pack('N', 0)
        . $text;
    $app1 = "Exif\x00\x00" . $tiff;
    $segment = "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1;
    return substr($jpeg, 0, 2) . $segment . substr($jpeg, 2);
}

/** Lists the marker bytes (FFxx) of a JPEG's header segments, up to the start of scan. */
function jpeg_markers(string $jpeg): array
{
    $markers = [];
    $pos = 2;
    while ($pos + 4 <= strlen($jpeg) && $jpeg[$pos] === "\xFF") {
        $marker = ord($jpeg[$pos + 1]);
        $markers[] = sprintf('FF%02X', $marker);
        if ($marker === 0xDA) {
            break;
        }
        $pos += 2 + unpack('n', substr($jpeg, $pos + 2, 2))[1];
    }
    return $markers;
}
