<?php

declare(strict_types=1);

namespace Cityrova\Modules\Social;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\RateLimiter;
use Cityrova\Modules\Notification\NotificationService;

/**
 * Walking Buddy invite links (cityrova.gr/b/{code}). Each person has one; a friend who opens it and taps
 * "Become Walking Buddies" follows them and is followed back at once, both accepted. Sharing the link is the
 * inviter's consent and the tap is the friend's, so neither side waits for a request to be approved, even with
 * a private profile. A blocked pair, an inactive inviter or an unknown code all look like a link that does not
 * exist. A new link replaces the code, so a link that went further than meant stops working.
 */
final class BuddyInviteService
{
    public const CODE_PATTERN = '[a-z0-9]{10}';
    private const ALPHABET = 'abcdefghijkmnpqrstuvwxyz23456789'; // no l, o, 0, 1: easy to read out

    /** My link: {code, url}, made the first time it is asked for. */
    public static function mine(int $userId): array
    {
        $code = Database::fetchValue('SELECT code FROM buddy_invite_links WHERE user_id = :u', ['u' => $userId]);
        return self::toApi($code !== null ? (string) $code : self::store($userId, false));
    }

    /** A new code for my link; the old link stops working. */
    public static function reset(int $userId): array
    {
        RateLimiter::enforce('buddy-invite-reset:' . $userId, 10, 3600);
        return self::toApi(self::store($userId, true));
    }

    /**
     * What a link shows before the tap: who invites, and how the viewer already stands with them.
     * @return array{inviter:array, code:string, url:string, is_self:bool, is_buddy:bool, following:string, follows_you:bool}
     */
    public static function preview(int $viewerId, string $code): array
    {
        $inviterId = self::inviterOf($viewerId, $code);
        $card = UserCards::one($inviterId);
        if (!$card) {
            throw HttpException::notFound(__('buddy_invite.not_found'));
        }
        $rel = $viewerId && $viewerId !== $inviterId ? GraphService::relationship($viewerId, $inviterId) : null;
        return [
            'inviter' => $card,
            'code' => $code,
            'url' => self::url($code),
            'is_self' => $viewerId === $inviterId,
            'is_buddy' => (bool) ($rel['is_buddy'] ?? false),
            'following' => (string) ($rel['following'] ?? 'none'),
            'follows_you' => (bool) ($rel['follows_you'] ?? false),
        ];
    }

    /**
     * The tap: the viewer and the inviter follow each other, both accepted (a pending request either way is
     * accepted). The inviter is told. Returns the inviter's card.
     */
    public static function accept(int $viewerId, string $code): array
    {
        $inviterId = self::inviterOf($viewerId, $code);
        if ($inviterId === $viewerId) {
            throw new HttpException(422, 'OWN_INVITE', __('buddy_invite.own'));
        }
        if (GraphService::areBuddies($viewerId, $inviterId)) {
            return ['inviter' => UserCards::one($inviterId), 'already' => true];
        }
        RateLimiter::enforce('buddy-invite-accept:' . $viewerId, 30, 3600);
        Database::transaction(static function () use ($viewerId, $inviterId): void {
            foreach ([[$viewerId, $inviterId], [$inviterId, $viewerId]] as [$a, $b]) {
                Database::execute(
                    "INSERT INTO user_follows (follower_user_id, followed_user_id, status, created_at, accepted_at)
                     VALUES (:a, :b, 'accepted', UTC_TIMESTAMP(), UTC_TIMESTAMP())
                     ON DUPLICATE KEY UPDATE accepted_at = IF(status = 'accepted', accepted_at, UTC_TIMESTAMP()), status = 'accepted'",
                    ['a' => $a, 'b' => $b]
                );
            }
        });
        NotificationService::notify($inviterId, 'buddy_joined', $viewerId);
        return ['inviter' => UserCards::one($inviterId), 'already' => false];
    }

    /** The inviter's id for a code, or 404 (unknown code, inactive inviter, or blocked either way). */
    public static function inviterOf(int $viewerId, string $code): int
    {
        if (!preg_match('/^' . self::CODE_PATTERN . '$/', $code)) {
            throw HttpException::notFound(__('buddy_invite.not_found'));
        }
        $id = (int) Database::fetchValue(
            "SELECT l.user_id FROM buddy_invite_links l JOIN users u ON u.id = l.user_id AND u.status = 'active' WHERE l.code = :c",
            ['c' => $code]
        );
        if (!$id || ($viewerId && $viewerId !== $id && GraphService::blockedEither($viewerId, $id))) {
            throw HttpException::notFound(__('buddy_invite.not_found'));
        }
        return $id;
    }

    public static function url(string $code): string
    {
        return absolute_url('/b/' . $code);
    }

    private static function toApi(string $code): array
    {
        return ['code' => $code, 'url' => self::url($code)];
    }

    /** Saves a fresh code for the user (replacing theirs when $replace) and returns the code now stored. */
    private static function store(int $userId, bool $replace): string
    {
        for ($try = 0; $try < 5; $try++) {
            $code = self::randomCode();
            try {
                $has = Database::fetchValue('SELECT code FROM buddy_invite_links WHERE user_id = :u', ['u' => $userId]);
                if ($has !== null && !$replace) {
                    return (string) $has; // another request made it a moment earlier
                }
                if ($has !== null) {
                    Database::execute('UPDATE buddy_invite_links SET code = :c, created_at = UTC_TIMESTAMP() WHERE user_id = :u', ['u' => $userId, 'c' => $code]);
                } else {
                    Database::execute('INSERT INTO buddy_invite_links (user_id, code, created_at) VALUES (:u, :c, UTC_TIMESTAMP())', ['u' => $userId, 'c' => $code]);
                }
                return $code;
            } catch (\PDOException $e) {
                // The code was taken, or a parallel request inserted this user's row: look again.
                continue;
            }
        }
        throw new \RuntimeException('Could not make an invite code');
    }

    private static function randomCode(): string
    {
        $out = '';
        $n = strlen(self::ALPHABET);
        for ($i = 0; $i < 10; $i++) {
            $out .= self::ALPHABET[random_int(0, $n - 1)];
        }
        return $out;
    }
}
