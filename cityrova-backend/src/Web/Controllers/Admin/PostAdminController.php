<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Session;
use Cityrova\Core\View;
use Cityrova\Modules\Admin\AuditLog;

/** /admin/posts — browse, search, and moderate posts directly. */
final class PostAdminController
{
    private const PER_PAGE = 40;

    public function index(Request $request): Response
    {
        $q = trim((string) ($request->query['q'] ?? ''));
        $modStatus = (string) ($request->query['moderation'] ?? '');
        $type = (string) ($request->query['type'] ?? '');
        $visibility = (string) ($request->query['visibility'] ?? '');
        $page = max(1, (int) ($request->query['page'] ?? 1));

        $where = ['po.deleted_at IS NULL'];
        $params = [];
        if ($q !== '') {
            $cleanId = ltrim($q, '#');
            if (ctype_digit($cleanId)) {
                $where[] = '(po.id = :pid OR po.text_content LIKE :q1 OR p.username LIKE :q2)';
                $params['pid'] = (int) $cleanId;
            } else {
                $where[] = '(po.text_content LIKE :q1 OR p.username LIKE :q2)';
            }
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params += ['q1' => $like, 'q2' => $like];
        }
        if (in_array($modStatus, ['visible', 'flagged', 'removed'], true)) {
            $where[] = 'po.moderation_status = :ms';
            $params['ms'] = $modStatus;
        }
        if (in_array($type, ['photo', 'text', 'route', 'co_walk', 'walk_invitation', 'club_announcement', 'achievement', 'walk_recap'], true)) {
            $where[] = 'po.post_type = :pt';
            $params['pt'] = $type;
        }
        if (in_array($visibility, ['public', 'city', 'followers', 'buddies', 'private', 'club'], true)) {
            $where[] = 'po.visibility = :vis';
            $params['vis'] = $visibility;
        }
        $whereSql = implode(' AND ', $where);
        $total = (int) Database::fetchValue(
            "SELECT COUNT(*) FROM posts po LEFT JOIN user_profiles p ON p.user_id = po.user_id WHERE {$whereSql}",
            $params
        );
        $posts = Database::fetchAll(
            "SELECT po.*, p.username, p.display_name, k.name AS club_name
             FROM posts po
             LEFT JOIN user_profiles p ON p.user_id = po.user_id
             LEFT JOIN walking_clubs k ON k.id = po.club_id
             WHERE {$whereSql}
             ORDER BY po.moderation_status = 'flagged' DESC, po.id DESC
             LIMIT :lim OFFSET :off",
            $params + ['lim' => self::PER_PAGE, 'off' => ($page - 1) * self::PER_PAGE]
        );
        $counts = Database::fetch(
            "SELECT SUM(moderation_status = 'visible') AS visible,
                    SUM(moderation_status = 'flagged') AS flagged,
                    SUM(moderation_status = 'removed') AS removed
             FROM posts WHERE deleted_at IS NULL"
        ) ?? [];

        return Response::html(View::render('admin/posts', [
            'title' => __('admin.posts'),
            'admin' => $request->attributes['admin'],
            'posts' => $posts,
            'counts' => array_map('intval', $counts),
            'q' => $q,
            'modStatus' => $modStatus,
            'type' => $type,
            'visibility' => $visibility,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
            'total' => $total,
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'posts',
        ], 'layouts/admin'));
    }

    public function moderate(Request $request): Response
    {
        $id = (int) $request->param('id');
        $post = Database::fetch('SELECT id, moderation_status FROM posts WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
        if (!$post) {
            throw HttpException::notFound();
        }
        $action = (string) ($request->body['action'] ?? '');
        if (!in_array($action, ['remove', 'restore', 'flag'], true)) {
            throw new HttpException(400, 'BAD_ACTION', __('errors.validation'));
        }
        $targetState = match ($action) {
            'remove' => 'removed',
            'flag' => 'flagged',
            'restore' => 'visible',
        };
        $adminId = (int) $request->attributes['admin']['id'];
        Database::transaction(static function () use ($id, $targetState, $action, $adminId): void {
            Database::execute('UPDATE posts SET moderation_status = :s, updated_at = UTC_TIMESTAMP() WHERE id = :id', ['s' => $targetState, 'id' => $id]);
            if (in_array($action, ['remove', 'restore'], true)) {
                Database::insert(
                    'INSERT INTO moderation_actions (report_id, moderator_user_id, action, target_type, target_id, note, created_at)
                     VALUES (NULL, :m, :a, \'post\', :t, \'admin.posts\', UTC_TIMESTAMP())',
                    ['m' => $adminId, 'a' => $action === 'remove' ? 'remove_content' : 'restore_content', 't' => $id]
                );
            }
        });
        AuditLog::record($adminId, 'post.' . $action, 'post', $id, ['moderation_status' => $targetState], $request->ip());
        Session::flash('admin_flash', __('admin.saved'));
        return Response::redirect(url('/admin/posts'), 303);
    }
}
