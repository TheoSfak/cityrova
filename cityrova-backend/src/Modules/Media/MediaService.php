<?php

declare(strict_types=1);

namespace Cityrova\Modules\Media;

use Cityrova\Core\Database;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Logger;
use Cityrova\Core\Queue;
use Cityrova\Core\RateLimiter;
use RuntimeException;

/**
 * Photo uploads. The HTTP request only checks the real MIME type (finfo), size and dimensions,
 * stores the original outside public/ and queues "media.process". The worker re-encodes the image
 * with GD, which drops every EXIF/GPS/XMP block, applies the EXIF orientation first, resizes,
 * and writes a full and a thumbnail JPEG. Only "ready" media are ever served.
 */
final class MediaService
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    private const MAX_PIXELS = 40_000_000;
    private const FULL_EDGE = 2048;
    private const THUMB_EDGE = 480;
    private const ALLOWED = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    public const PURPOSES = ['post', 'avatar', 'cover', 'club', 'moment', 'event', 'chat', 'curated', 'dm', 'tour'];

    public static function upload(int $userId, ?array $file, string $purpose): array
    {
        RateLimiter::enforce('media-upload:' . $userId, 60, 3600);
        // 'curated' photos are public and only uploaded by admins (CuratedRouteService::addPhotos).
        if (!in_array($purpose, self::PURPOSES, true) || $purpose === 'curated') {
            throw new ValidationException(['purpose' => __('validation.in')]);
        }
        if (!$file || !isset($file['error']) || is_array($file['error'])) {
            throw new ValidationException(['file' => __('validation.required')]);
        }
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || ($file['size'] ?? 0) > self::MAX_BYTES) {
            throw new ValidationException(['file' => __('media.too_large', ['mb' => self::MAX_BYTES / 1048576])]);
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new ValidationException(['file' => __('media.upload_failed')]);
        }
        return self::store($userId, (string) $file['tmp_name'], $purpose, true);
    }

    /** Validates and stores a file path. $isUpload=false is used by tests and internal imports. */
    public static function store(int $userId, string $path, string $purpose, bool $isUpload = false): array
    {
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!isset(self::ALLOWED[$mime])) {
            throw new ValidationException(['file' => __('media.bad_type')]);
        }
        $info = @getimagesize($path);
        if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw new ValidationException(['file' => __('media.bad_image')]);
        }
        $size = (int) filesize($path);
        if ($size > self::MAX_BYTES) {
            throw new ValidationException(['file' => __('media.too_large', ['mb' => self::MAX_BYTES / 1048576])]);
        }

        $key = bin2hex(random_bytes(16));
        $incoming = self::dir('incoming') . '/' . $key;
        $moved = $isUpload ? move_uploaded_file($path, $incoming) : copy($path, $incoming);
        if (!$moved) {
            throw new RuntimeException('Could not store upload');
        }
        $visibility = in_array($purpose, ['avatar', 'cover', 'club', 'curated'], true) ? 'public' : 'restricted';
        $id = Database::insert(
            'INSERT INTO media_files (owner_user_id, storage_key, purpose, status, mime_type, original_mime, file_size_bytes, visibility, created_at)
             VALUES (:u, :k, :p, \'processing\', :m, :m2, :s, :v, UTC_TIMESTAMP())',
            ['u' => $userId, 'k' => $key, 'p' => $purpose, 'm' => $mime, 'm2' => $mime, 's' => $size, 'v' => $visibility]
        );
        Queue::push('media.process', ['media_id' => $id], 'media');
        return self::toApi(self::find($id));
    }

    public static function find(int $id): ?array
    {
        return Database::fetch('SELECT * FROM media_files WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
    }

    /** Owner's own media for attaching to posts/profiles. Throws a field error if not usable. */
    public static function requireOwned(int $userId, int $mediaId, string $field = 'media_ids', bool $mustBeReady = false): array
    {
        $media = self::find($mediaId);
        if (!$media || (int) $media['owner_user_id'] !== $userId || $media['status'] === 'failed') {
            throw new ValidationException([$field => __('media.not_found')]);
        }
        if ($mustBeReady && $media['status'] !== 'ready') {
            throw new ValidationException([$field => __('media.not_ready')]);
        }
        return $media;
    }

    public static function toApi(?array $media, int $ttl = 21600): ?array
    {
        if ($media === null) {
            return null;
        }
        $ready = $media['status'] === 'ready';
        return [
            'id' => (int) $media['id'],
            'status' => $media['status'],
            'width' => $media['width'] !== null ? (int) $media['width'] : null,
            'height' => $media['height'] !== null ? (int) $media['height'] : null,
            'url' => $ready ? MediaUrl::sign((int) $media['id'], 'full', $ttl) : null,
            'thumb_url' => $ready ? MediaUrl::sign((int) $media['id'], 'thumb', $ttl) : null,
        ];
    }

    /** Worker: strip metadata by full re-encode, fix orientation, resize, write variants. */
    public static function process(int $mediaId): void
    {
        $media = Database::fetch('SELECT * FROM media_files WHERE id = :id', ['id' => $mediaId]);
        if (!$media || $media['status'] !== 'processing') {
            return;
        }
        $incoming = self::dir('incoming') . '/' . $media['storage_key'];
        try {
            if (!is_file($incoming)) {
                throw new RuntimeException('Original missing');
            }
            $image = match ($media['original_mime']) {
                'image/jpeg' => @imagecreatefromjpeg($incoming),
                'image/png' => @imagecreatefrompng($incoming),
                'image/webp' => @imagecreatefromwebp($incoming),
                default => false,
            };
            if ($image === false) {
                throw new RuntimeException('Undecodable image');
            }
            if ($media['original_mime'] === 'image/jpeg' && function_exists('exif_read_data')) {
                $exif = @exif_read_data($incoming);
                $image = self::orient($image, (int) ($exif['Orientation'] ?? 1));
            }
            $full = self::resize($image, self::FULL_EDGE);
            $thumb = self::resize($image, self::THUMB_EDGE);
            [$fullPath, $thumbPath] = self::paths($media['storage_key']);
            if (!imagejpeg($full, $fullPath, 85) || !imagejpeg($thumb, $thumbPath, 80)) {
                throw new RuntimeException('Could not write variants');
            }
            Database::execute(
                'UPDATE media_files SET status = \'ready\', mime_type = \'image/jpeg\', width = :w, height = :h,
                    file_size_bytes = :s, exif_stripped = 1 WHERE id = :id',
                ['w' => imagesx($full), 'h' => imagesy($full), 's' => (int) filesize($fullPath), 'id' => $mediaId]
            );
            imagedestroy($image);
            imagedestroy($full);
            imagedestroy($thumb);
            @unlink($incoming);
        } catch (\Throwable $e) {
            Database::execute('UPDATE media_files SET status = \'failed\' WHERE id = :id', ['id' => $mediaId]);
            @unlink($incoming);
            Logger::warning('Media processing failed', ['media_id' => $mediaId, 'error' => $e->getMessage()]);
        }
    }

    /** @return array{0:string,1:string} absolute paths of the full and thumb variants */
    public static function paths(string $storageKey): array
    {
        $dir = self::dir(substr($storageKey, 0, 2));
        return [$dir . '/' . $storageKey . '.jpg', $dir . '/' . $storageKey . '_t.jpg'];
    }

    /** True if any of the media is already attached to a post, an event album, an event chat message or a walk moment. */
    public static function attached(array $mediaIds): bool
    {
        if (!$mediaIds) {
            return false;
        }
        $checks = ['post_media' => 'a1', 'walk_event_album' => 'a2', 'walk_event_messages' => 'a3', 'walk_moments' => 'a4', 'dm_messages' => 'a5'];
        foreach ($checks as $table => $prefix) {
            [$in, $params] = Database::in(array_values($mediaIds), $prefix);
            if (Database::fetchValue("SELECT 1 FROM {$table} WHERE media_id IN ({$in}) LIMIT 1", $params)) {
                return true;
            }
        }
        return false;
    }

    /** Hard-deletes media rows and files (account deletion, post removal by owner). */
    public static function purge(array $mediaIds): void
    {
        if (!$mediaIds) {
            return;
        }
        [$in, $params] = Database::in($mediaIds, 'm');
        foreach (Database::fetchAll("SELECT storage_key FROM media_files WHERE id IN ({$in})", $params) as $row) {
            foreach (self::paths($row['storage_key']) as $path) {
                @unlink($path);
            }
            @unlink(self::dir('incoming') . '/' . $row['storage_key']);
        }
        Database::execute("DELETE FROM media_files WHERE id IN ({$in})", $params);
    }

    private static function dir(string $sub): string
    {
        $dir = CITYROVA_ROOT . '/storage/uploads/' . $sub;
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create upload directory');
        }
        return $dir;
    }

    private static function orient(\GdImage $image, int $orientation): \GdImage
    {
        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => null,
        };
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
            $rotated = match ($orientation) {
                5 => imagerotate($image, 90, 0),
                7 => imagerotate($image, -90, 0),
                default => null,
            };
        }
        return $rotated ?: $image;
    }

    /** Scales down to the longest edge and flattens transparency onto white (JPEG output). */
    private static function resize(\GdImage $src, int $edge): \GdImage
    {
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, $edge / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        return $dst;
    }
}
