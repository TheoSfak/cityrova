<?php

declare(strict_types=1);

namespace Cityrova\Web\Controllers\Admin;

use Cityrova\Core\Database;
use Cityrova\Core\Http\HttpException;
use Cityrova\Core\Http\Request;
use Cityrova\Core\Http\Response;
use Cityrova\Core\Http\ValidationException;
use Cityrova\Core\Session;
use Cityrova\Core\View;
use Cityrova\Modules\Admin\AuditLog;
use Cityrova\Modules\Challenge\ChallengeService;
use Cityrova\Modules\City\CityService;

/** /admin/challenges — official challenges (create, cancel, remove, restore) and an overview of all. */
final class ChallengeAdminController
{
    public function index(Request $request): Response
    {
        return $this->page($request, Session::pullFlash('challenge_errors') ?? [], Session::pullFlash('challenge_old') ?? []);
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
        return Response::redirect(url('/admin/challenges'), 303);
    }

    private function page(Request $request, array $errors, array $old): Response
    {
        $challenges = Database::fetchAll(
            'SELECT c.*, k.name AS club_name, ci.name AS city_name FROM challenges c
             LEFT JOIN walking_clubs k ON k.id = c.club_id LEFT JOIN cities ci ON ci.id = c.city_id
             ORDER BY c.kind = \'official\' DESC, c.ends_at DESC LIMIT 200'
        );
        return Response::html(View::render('admin/challenges', [
            'title' => __('admin.challenges'),
            'admin' => $request->attributes['admin'],
            'challenges' => $challenges,
            'cities' => CityService::active(),
            'errors' => $errors,
            'old' => $old,
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'challenges',
        ], 'layouts/admin'));
    }
}
