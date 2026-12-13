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
use Cityrova\Modules\City\CityService;
use Cityrova\Modules\Points\AchievementService;
use Cityrova\Modules\Rewards\RewardService;

/**
 * /admin/merchants — partner shops: the website's interest forms (leads), making a shop a partner (a free
 * start of FREE_MONTHS from the day it is first made active, which the team may extend once by as much again,
 * or a paid period), emailing it the link to its own page, approving the offers it makes there, and the
 * team's own offers.
 */
final class MerchantAdminController
{
    public const FREE_MONTHS = 3;

    public function index(Request $request): Response
    {
        $rows = Database::fetchAll(
            "SELECT m.*, c.name AS city_name,
                    (SELECT COUNT(*) FROM merchant_offers o WHERE o.merchant_id = m.id AND o.status = 'pending') AS pending,
                    (SELECT COUNT(*) FROM merchant_offers o WHERE o.merchant_id = m.id AND o.status = 'active') AS active_offers,
                    (SELECT COUNT(*) FROM user_coupons u WHERE u.merchant_id = m.id) AS coupons,
                    (SELECT COUNT(*) FROM user_coupons u WHERE u.merchant_id = m.id AND u.redeemed_at IS NOT NULL) AS redeemed
             FROM merchants m LEFT JOIN cities c ON c.id = m.city_id
             ORDER BY FIELD(m.status, 'lead', 'active', 'paused', 'ended'), m.created_at DESC LIMIT 300"
        );
        return Response::html(View::render('admin/merchants', [
            'title' => __('admin.merchants'),
            'admin' => $request->attributes['admin'],
            'merchants' => $rows,
            'cities' => CityService::active(),
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'merchants',
        ], 'layouts/admin'));
    }

    public function store(Request $request): Response
    {
        $name = trim((string) $request->input('name', ''));
        if ($name === '') {
            Session::flash('admin_flash', 'Γράψε το όνομα του καταστήματος.');
            return Response::redirect(url('/admin/merchants'), 303);
        }
        $id = Database::insert(
            "INSERT INTO merchants (status, name, category, redeem_token, created_at, updated_at) VALUES ('lead', :n, 'other', :t, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            ['n' => mb_substr($name, 0, 120), 't' => RewardService::token()]
        );
        AuditLog::record($this->adminId($request), 'merchant.create', 'merchant', $id, ['name' => $name], $request->ip());
        return Response::redirect(url('/admin/merchants/' . $id), 303);
    }

    public function show(Request $request): Response
    {
        $m = $this->merchant($request);
        $achievements = [];
        foreach (array_keys(AchievementService::CATALOG) as $c) {
            $achievements[$c] = __('achievement.' . $c);
        }
        return Response::html(View::render('admin/merchant', [
            'title' => $m['name'],
            'admin' => $request->attributes['admin'],
            'm' => $m,
            'offers' => RewardService::merchantStats((int) $m['id']),
            'pending' => Database::fetchAll("SELECT * FROM merchant_offers WHERE merchant_id = :m AND status = 'pending' ORDER BY id", ['m' => (int) $m['id']]),
            'cities' => CityService::active(),
            'achievements' => $achievements,
            'link' => absolute_url('/m/' . $m['redeem_token']),
            'errors' => Session::pullFlash('offer_errors') ?? [],
            'old' => Session::pullFlash('offer_old') ?? [],
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'merchants',
        ], 'layouts/admin'));
    }

    public function update(Request $request): Response
    {
        $m = $this->merchant($request);
        $in = $request->body;
        $clip = static fn (string $k, int $n): ?string => ($s = trim((string) ($in[$k] ?? ''))) === '' ? null : mb_substr($s, 0, $n);
        $status = in_array($in['status'] ?? '', ['lead', 'active', 'paused', 'ended'], true) ? $in['status'] : $m['status'];
        [$lat, $lng] = [null, null];
        if (preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*[, ]\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', (string) ($in['coords'] ?? ''), $c)) {
            [$lat, $lng] = [(float) $c[1], (float) $c[2]];
        }
        $free = $m['free_until'];
        if ($status === 'active' && $m['status'] !== 'active' && $free === null && $m['paid_until'] === null) {
            // First made a partner: the free start begins today.
            $free = self::today()->modify('+' . self::FREE_MONTHS . ' months')->format('Y-m-d');
        } elseif (!empty($in['free_stop'])) {
            $free = null;
        }
        $paid = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($in['paid_until'] ?? ''));
        $city = (int) ($in['city_id'] ?? 0);
        Database::execute(
            'UPDATE merchants SET status = :st, name = :n, category = :cat, city_id = :city, address = :a, lat = :la, lng = :ln,
                contact_name = :cn, contact_email = :ce, contact_phone = :cp, notes = :no, free_until = :fu, paid_until = :pu, updated_at = UTC_TIMESTAMP()
             WHERE id = :id',
            [
                'st' => $status, 'n' => $clip('name', 120) ?? $m['name'],
                'cat' => in_array($in['category'] ?? '', RewardService::CATEGORIES, true) ? $in['category'] : 'other',
                'city' => $city > 0 && CityService::find($city) ? $city : null, 'a' => $clip('address', 200),
                'la' => $lat, 'ln' => $lng, 'cn' => $clip('contact_name', 120), 'ce' => $clip('contact_email', 190), 'cp' => $clip('contact_phone', 40),
                'no' => $clip('notes', 4000), 'fu' => $free, 'pu' => $paid ? $paid->format('Y-m-d') : null, 'id' => (int) $m['id'],
            ]
        );
        AuditLog::record($this->adminId($request), 'merchant.update', 'merchant', (int) $m['id'], ['status' => $status, 'free_until' => $free], $request->ip());
        $warn = $status === 'active' && $lat === null ? ' Χωρίς συντεταγμένες δεν εμφανίζεται σε σεντούκια (μόνο σε επιτεύγματα).' : '';
        Session::flash('admin_flash', 'Αποθηκεύτηκε.' . $warn);
        return Response::redirect(url('/admin/merchants/' . $m['id']), 303);
    }

    public function offer(Request $request): Response
    {
        $m = $this->merchant($request);
        try {
            $id = RewardService::createOffer((int) $m['id'], $request->body, 'team');
        } catch (ValidationException $e) {
            Session::flash('offer_errors', $e->fields);
            Session::flash('offer_old', $request->body);
            return Response::redirect(url('/admin/merchants/' . $m['id']) . '#new-offer', 303);
        }
        AuditLog::record($this->adminId($request), 'offer.create', 'merchant_offer', $id, ['merchant' => (int) $m['id']], $request->ip());
        Session::flash('admin_flash', 'Η προσφορά δημιουργήθηκε.');
        return Response::redirect(url('/admin/merchants/' . $m['id']), 303);
    }

    public function offerStatus(Request $request): Response
    {
        $m = $this->merchant($request);
        $to = (string) $request->input('status', '');
        $ok = RewardService::setOfferStatus((int) $m['id'], (int) $request->param('offerId'), $to, 'team');
        if ($ok) {
            AuditLog::record($this->adminId($request), 'offer.status', 'merchant_offer', (int) $request->param('offerId'), ['status' => $to], $request->ip());
        }
        Session::flash('admin_flash', $ok ? 'Η κατάσταση άλλαξε.' : 'Αυτή η αλλαγή δεν επιτρέπεται.');
        return Response::redirect(url('/admin/merchants/' . $m['id']), 303);
    }

    /** POST /admin/merchants/{id}/extend: once, FREE_MONTHS more of the free start, from its end (or today). */
    public function extend(Request $request): Response
    {
        $m = $this->merchant($request);
        $ok = false;
        if ((int) $m['free_extended'] === 0 && $m['free_until'] !== null) {
            $from = max((string) $m['free_until'], self::today()->format('Y-m-d'));
            $until = (new \DateTimeImmutable($from))->modify('+' . self::FREE_MONTHS . ' months')->format('Y-m-d');
            $ok = Database::execute(
                'UPDATE merchants SET free_until = :f, free_extended = 1, updated_at = UTC_TIMESTAMP() WHERE id = :id AND free_extended = 0',
                ['f' => $until, 'id' => (int) $m['id']]
            ) > 0;
            if ($ok) {
                AuditLog::record($this->adminId($request), 'merchant.extend', 'merchant', (int) $m['id'], ['free_until' => $until], $request->ip());
            }
        }
        Session::flash('admin_flash', $ok ? 'Η δωρεάν περίοδος παρατάθηκε κατά ' . self::FREE_MONTHS . ' μήνες.' : 'Η δωρεάν περίοδος παρατείνεται μία φορά, όσο υπάρχει.');
        return Response::redirect(url('/admin/merchants/' . $m['id']), 303);
    }

    private static function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today', new \DateTimeZone('Europe/Athens'));
    }

    public function sendLink(Request $request): Response
    {
        $m = $this->merchant($request);
        $ok = RewardService::sendLink((int) $m['id']);
        if ($ok) {
            AuditLog::record($this->adminId($request), 'merchant.link', 'merchant', (int) $m['id'], [], $request->ip());
        }
        Session::flash('admin_flash', $ok ? 'Το email με τον σύνδεσμο στάλθηκε στο ' . $m['contact_email'] . '.' : 'Χρειάζεται ενεργό ή σε παύση κατάστημα με σωστό email.');
        return Response::redirect(url('/admin/merchants/' . $m['id']), 303);
    }

    public function newToken(Request $request): Response
    {
        $m = $this->merchant($request);
        Database::execute('UPDATE merchants SET redeem_token = :t, link_sent_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id', ['t' => RewardService::token(), 'id' => (int) $m['id']]);
        AuditLog::record($this->adminId($request), 'merchant.token', 'merchant', (int) $m['id'], [], $request->ip());
        Session::flash('admin_flash', 'Νέος σύνδεσμος. Ο παλιός δεν δουλεύει πια: στείλε τον νέο στο κατάστημα.');
        return Response::redirect(url('/admin/merchants/' . $m['id']), 303);
    }

    private function merchant(Request $request): array
    {
        return Database::fetch('SELECT * FROM merchants WHERE id = :id', ['id' => (int) $request->param('id')]) ?? throw HttpException::notFound();
    }

    private function adminId(Request $request): int
    {
        return (int) $request->attributes['admin']['id'];
    }
}
