<?php

declare(strict_types=1);

namespace Cityrova\Modules\Walk;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\RateLimiter;
use Cityrova\Core\Validator;
use Cityrova\Modules\Account\EligibilityService;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Notification\NotificationService;

/** Verified Guide self-application submission & team review. */
final class GuideApplicationService
{
    public static function apply(int $userId, array $input): array
    {
        EligibilityService::requireForGuide($userId);
        $pending = Database::fetch(
            "SELECT id FROM guide_applications WHERE user_id = :u AND status = 'pending' LIMIT 1",
            ['u' => $userId]
        );
        if ($pending) {
            throw new HttpException(409, 'APPLICATION_PENDING', __('eligibility.guide_pending'));
        }
        RateLimiter::enforce('guide-apply:' . $userId, 5, 86400);

        $data = Validator::validate($input, [
            'pitch' => 'required|string|min:20|max:2000',
            'sample_topics' => 'nullable|string|max:300',
            'city_id' => 'nullable|int',
        ]);
        $cityId = $data['city_id'] ?? Database::fetchValue('SELECT city_id FROM user_profiles WHERE user_id = :u', ['u' => $userId]);
        $cityId = $cityId !== null ? (int) $cityId : null;
        if ($cityId !== null && !CityService::isActive($cityId)) {
            throw new ValidationException(['city_id' => __('validation.city')]);
        }

        $id = Database::insert(
            "INSERT INTO guide_applications (user_id, status, city_id, pitch, sample_topics, created_at, updated_at)
             VALUES (:u, 'pending', :c, :p, :s, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            [
                'u' => $userId,
                'c' => $cityId,
                'p' => trim($data['pitch']),
                's' => isset($data['sample_topics']) && trim($data['sample_topics']) !== '' ? trim($data['sample_topics']) : null,
            ]
        );

        $row = Database::fetch('SELECT * FROM guide_applications WHERE id = :id', ['id' => $id]);
        return [
            'id' => (int) $row['id'],
            'status' => $row['status'],
            'city_id' => $row['city_id'] !== null ? (int) $row['city_id'] : null,
            'pitch' => $row['pitch'],
            'sample_topics' => $row['sample_topics'],
            'created_at' => iso8601($row['created_at']),
        ];
    }

    public static function review(int $adminId, int $appId, string $decision, ?string $note = null, string $ip = ''): array
    {
        if (!in_array($decision, ['approve', 'decline'], true)) {
            throw new HttpException(400, 'BAD_DECISION', __('errors.validation'));
        }
        $row = Database::fetch('SELECT * FROM guide_applications WHERE id = :id', ['id' => $appId]);
        if (!$row) {
            throw HttpException::notFound();
        }
        $targetUserId = (int) $row['user_id'];
        $cleanNote = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null;
        $status = $decision === 'approve' ? 'approved' : 'declined';

        Database::execute(
            'UPDATE guide_applications
             SET status = :st, reviewed_by_user_id = :a, review_note = :n, reviewed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
             WHERE id = :id',
            ['st' => $status, 'a' => $adminId, 'n' => $cleanNote, 'id' => $appId]
        );
        if ($decision === 'approve') {
            TourService::setGuide($targetUserId, true);
        }
        AuditLog::record($adminId, 'guide_application.' . $decision, 'user', $targetUserId, ['application_id' => $appId], $ip);
        NotificationService::notify($targetUserId, $decision === 'approve' ? 'guide_approved' : 'guide_declined');

        return Database::fetch('SELECT * FROM guide_applications WHERE id = :id', ['id' => $appId]) ?: $row;
    }

    /** Account deletion: the application is in the person's own words, so it goes with them. */
    public static function purgeUser(int $userId): void
    {
        Database::execute('DELETE FROM guide_applications WHERE user_id = :u', ['u' => $userId]);
    }
}
