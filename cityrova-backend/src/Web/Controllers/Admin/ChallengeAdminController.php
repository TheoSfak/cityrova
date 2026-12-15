<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Session;
use Cityrova\Core\Validator;
use Cityrova\Core\View;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\Challenge\ChallengeService;
use Cityrova\Modules\City\CityService;

/** /admin/challenges — official challenges (create, edit, cancel, remove, restore), leaderboard, and overview of all. */
final class ChallengeAdminController
{
    public function index(Request $request): Response
    {
        return $this->page($request, Session::pullFlash('challenge_errors') ?? [], Session::pullFlash('challenge_old') ?? []);
    }

    public function show(Request $request): Response
    {
        $id = (int) $request->param('id');
        $challenge = Database::fetch(
            'SELECT c.*, k.name AS club_name, ci.name AS city_name, p.username AS creator_username
             FROM challenges c
             LEFT JOIN walking_clubs k ON k.id = c.club_id
             LEFT JOIN cities ci ON ci.id = c.city_id
             LEFT JOIN user_profiles p ON p.user_id = c.creator_user_id
             WHERE c.id = :id',
            ['id' => $id]
        );
        if (!$challenge) {
            throw HttpException::notFound();
        }
        $participants = Database::fetchAll(
            "SELECT cp.*, p.username, p.display_name
             FROM challenge_participants cp
             LEFT JOIN user_profiles p ON p.user_id = cp.user_id
             WHERE cp.challenge_id = :c
             ORDER BY cp.status = 'joined' DESC, cp.progress_value DESC, cp.joined_at ASC
             LIMIT 100",
            ['c' => $id]
        );
        return Response::html(View::render('admin/challenge', [
            'title' => $challenge['title'] . ' | ' . __('admin.challenges'),
            'admin' => $request->attributes['admin'],
            'c' => $challenge,
            'participants' => $participants,
            'cities' => CityService::active(),
            'errors' => Session::pullFlash('challenge_edit_errors') ?? [],
            'old' => Session::pullFlash('challenge_edit_old') ?? [],
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'challenges',
        ], 'layouts/admin'));
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->param('id');
        $c = ChallengeService::find($id);
        if (!$c) {
            throw HttpException::notFound();
        }
        $input = $request->body;
        if ($c['metric'] === 'distance' && isset($input['goal_value']) && is_numeric($input['goal_value'])) {
            $input['goal_value'] = (int) round((float) $input['goal_value'] * 1000);
        }
        try {
            $data = Validator::validate($input, [
                'title' => 'required|string|min:3|max:120',
                'description' => 'nullable|string|max:1000',
                'goal_value' => 'required|int',
            ]);
            [$min, $max] = ChallengeService::GOALS[$c['metric']];
            if ($data['goal_value'] < $min || $data['goal_value'] > $max) {
                $div = $c['metric'] === 'distance' ? 1000 : 1;
                throw new ValidationException(['goal_value' => __('challenges.goal_range', ['min' => $min / $div, 'max' => $max / $div])]);
            }
            $endsAt = $c['ends_at'];
            if (!empty($input['ends_at'])) {
                $dt = new \DateTimeImmutable((string) $input['ends_at'], new \DateTimeZone('Europe/Athens'));
                $utc = $dt->setTimezone(new \DateTimeZone('UTC'));
                if ($utc->getTimestamp() <= strtotime($c['starts_at'] . ' UTC')) {
                    throw new ValidationException(['ends_at' => 'Η λήξη πρέπει να είναι μετά την έναρξη.']);
                }
                $endsAt = $utc->format('Y-m-d H:i:s');
            }
            $cityId = $c['kind'] === 'official' && isset($input['city_id']) && $input['city_id'] !== '' ? (int) $input['city_id'] : ($c['kind'] === 'official' ? null : $c['city_id']);
            if ($c['kind'] === 'official' && $cityId !== null && !CityService::find($cityId)) {
                throw new ValidationException(['city_id' => __('validation.city')]);
            }
        } catch (ValidationException $e) {
            Session::flash('challenge_edit_errors', $e->fields);
            Session::flash('challenge_edit_old', $request->body);
            return Response::redirect(url('/admin/challenges/' . $id), 303);
        }

        Database::execute(
            'UPDATE challenges SET title = :t, description = :d, goal_value = :g, ends_at = :e, city_id = :ci, updated_at = UTC_TIMESTAMP() WHERE id = :id',
            [
                't' => trim($data['title']),
                'd' => trim((string) ($data['description'] ?? '')) ?: null,
                'g' => $data['goal_value'],
                'e' => $endsAt,
                'ci' => $cityId,
                'id' => $id,
            ]
        );
        ChallengeService::recomputeChallenge($id);
        AuditLog::record((int) $request->attributes['admin']['id'], 'challenge.update', 'challenge', $id, ['title' => trim($data['title'])], $request->ip());
        Session::flash('admin_flash', __('admin.saved'));
        return Response::redirect(url('/admin/challenges/' . $id), 303);
    }

    public function store(Request $request): Response
    {
        $input = $request->body;
        // The form gives Athens local times; the service stores UTC.
        foreach (['starts_at', 'ends_at'] as $field) {
            if (!empty($input[$field])) {
                try {
                    $input[$field] = (new \DateTimeImmutable((string) $input[$field], new \DateTimeZone('Europe/Athens')))->format(DATE_ATOM);
                } catch (\Exception) {
                    // left as typed: the service rejects it with a field error
                }
            }
        }
        if (($input['metric'] ?? '') === 'distance' && isset($input['goal_value']) && is_numeric($input['goal_value'])) {
            $input['goal_value'] = (int) round((float) $input['goal_value'] * 1000); // typed in km
        }
        try {
            $id = ChallengeService::createOfficial((int) $request->attributes['admin']['id'], $input);
        } catch (ValidationException $e) {
            Session::flash('challenge_errors', $e->fields);
            Session::flash('challenge_old', $request->body);
            return Response::redirect(url('/admin/challenges'), 303);
        }
        AuditLog::record((int) $request->attributes['admin']['id'], 'challenge.create', 'challenge', $id, ['title' => (string) ($input['title'] ?? '')], $request->ip());
        Session::flash('admin_flash', 'Η πρόκληση δημιουργήθηκε.');
        return Response::redirect(url('/admin/challenges'), 303);
    }

    public function status(Request $request): Response
    {
        $id = (int) $request->param('id');
        $status = (string) $request->input('status', '');
        if (!ChallengeService::find($id)) {
            throw HttpException::notFound();
        }
        ChallengeService::setStatus($id, $status);
        AuditLog::record((int) $request->attributes['admin']['id'], 'challenge.status', 'challenge', $id, ['status' => $status], $request->ip());
        Session::flash('admin_flash', 'Η κατάσταση άλλαξε.');
        $back = !empty($request->body['back']) && $request->body['back'] === 'detail' ? '/admin/challenges/' . $id : '/admin/challenges';
        return Response::redirect(url($back), 303);
    }

    private function page(Request $request, array $errors, array $old): Response
    {
        $kind = (string) ($request->query['kind'] ?? '');
        $status = (string) ($request->query['status'] ?? '');
        $q = trim((string) ($request->query['q'] ?? ''));

        $clauses = [];
        $params = [];
        if (in_array($kind, ['official', 'club', 'buddies'], true)) {
            $clauses[] = 'c.kind = :kind';
            $params['kind'] = $kind;
        }
        if (in_array($status, ['active', 'cancelled', 'removed'], true)) {
            $clauses[] = 'c.status = :st';
            $params['st'] = $status;
        }
        if ($q !== '') {
            $clauses[] = 'c.title LIKE :q';
            $params['q'] = '%' . addcslashes($q, '%_\\') . '%';
        }
        $whereSql = $clauses ? 'WHERE ' . implode(' AND ', $clauses) : '';

        $challenges = Database::fetchAll(
            "SELECT c.*, k.name AS club_name, ci.name AS city_name FROM challenges c
             LEFT JOIN walking_clubs k ON k.id = c.club_id LEFT JOIN cities ci ON ci.id = c.city_id
             {$whereSql}
             ORDER BY c.kind = 'official' DESC, c.ends_at DESC LIMIT 200",
            $params
        );
        return Response::html(View::render('admin/challenges', [
            'title' => __('admin.challenges'),
            'admin' => $request->attributes['admin'],
            'challenges' => $challenges,
            'cities' => CityService::active(),
            'kind' => $kind,
            'status' => $status,
            'q' => $q,
            'errors' => $errors,
            'old' => $old,
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'challenges',
        ], 'layouts/admin'));
    }
}
