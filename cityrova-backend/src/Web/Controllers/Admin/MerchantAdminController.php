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
 * /admin/merchants — partner shops: leads, active partners, offer approvals, and redemption tracking.
 */
final class MerchantAdminController
{
    public const FREE_MONTHS = 3;

    public function index(Request $request): Response
    {
        $f = $this->filter($request);
        $whereSql = $f['whereSql'];
        $params = $f['params'];

        $summary = Database::fetch(
            "SELECT
                SUM(status = 'lead') AS leads,
                SUM(status = 'active') AS active,
                (SELECT COUNT(*) FROM merchant_offers WHERE status = 'pending') AS pending_offers,
                (SELECT COUNT(*) FROM user_coupons) AS coupons,
                (SELECT COUNT(*) FROM user_coupons WHERE redeemed_at IS NOT NULL) AS redeemed
             FROM merchants"
        ) ?? [];

        $rows = Database::fetchAll(
            "SELECT m.*, c.name AS city_name,
                    (SELECT COUNT(*) FROM merchant_offers o WHERE o.merchant_id = m.id AND o.status = 'pending') AS pending,
                    (SELECT COUNT(*) FROM merchant_offers o WHERE o.merchant_id = m.id AND o.status = 'active') AS active_offers,
                    (SELECT COUNT(*) FROM user_coupons u WHERE u.merchant_id = m.id) AS coupons,
                    (SELECT COUNT(*) FROM user_coupons u WHERE u.merchant_id = m.id AND u.redeemed_at IS NOT NULL) AS redeemed
             FROM merchants m LEFT JOIN cities c ON c.id = m.city_id
             {$whereSql}
             ORDER BY FIELD(m.status, 'lead', 'active', 'paused', 'ended'), m.created_at DESC LIMIT 300",
            $params
        );
        return Response::html(View::render('admin/merchants', [
            'title' => __('admin.merchants'),
            'admin' => $request->attributes['admin'],
            'merchants' => $rows,
            'summary' => array_map('intval', $summary),
            'cities' => CityService::active(),
            'q' => $f['q'],
            'status' => $f['status'],
            'cityId' => $f['cityId'],
            'pendingOnly' => $f['pendingOnly'],
            'flash' => Session::pullFlash('admin_flash'),
            'nav' => 'merchants',
        ], 'layouts/admin'));
    }

    public function export(Request $request): Response
    {
        $f = $this->filter($request);
        $whereSql = $f['whereSql'];
        $params = $f['params'];
        $rows = Database::fetchAll(
            "SELECT m.id, m.name, m.status, m.category, m.contact_email, COALESCE(c.name, m.city_text) AS city,
                    m.free_until, m.paid_until,
                    (SELECT COUNT(*) FROM merchant_offers o WHERE o.merchant_id = m.id AND o.status = 'active') AS active_offers,
                    (SELECT COUNT(*) FROM user_coupons u WHERE u.merchant_id = m.id) AS coupons,
                    (SELECT COUNT(*) FROM user_coupons u WHERE u.merchant_id = m.id AND u.redeemed_at IS NOT NULL) AS redeemed,
                    m.created_at
             FROM merchants m LEFT JOIN cities c ON c.id = m.city_id
             {$whereSql}
             ORDER BY m.id DESC LIMIT 5000",
            $params
        );
        AuditLog::record($this->adminId($request), 'merchant.export', 'merchants', 0, ['count' => count($rows)], $request->ip());
        return Response::csv(
            'cityrova-merchants-' . gmdate('Ymd') . '.csv',
            ['ID', 'Name', 'Status', 'Category', 'Contact Email', 'City', 'Free Until', 'Paid Until', 'Active Offers', 'Coupons Issued', 'Coupons Redeemed', 'Created UTC'],
            array_map(static fn (array $m): array => [
                $m['id'],
                $m['name'],
                $m['status'],
                $m['category'],
                $m['contact_email'],
                $m['city'],
                $m['free_until'],
                $m['paid_until'],
                $m['active_offers'],
                $m['coupons'],
                $m['redeemed'],
                $m['created_at'],
            ], $rows)
        );
    }

    /** @return array{q:string, status:string, cityId:int, pendingOnly:bool, whereSql:string, params:array} */
    private function filter(Request $request): array
    {
        $q = trim((string) ($request->query['q'] ?? ''));
        $status = (string) ($request->query['status'] ?? '');
        $cityId = (int) ($request->query['city_id'] ?? 0);
        $pendingOnly = !empty($request->query['pending']);

        $clauses = [];
        $params = [];
        if ($q !== '') {
            $clauses[] = '(m.name LIKE :q1 OR m.contact_email LIKE :q2 OR m.city_text LIKE :q3)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params += ['q1' => $like, 'q2' => $like, 'q3' => $like];
        }
        if (in_array($status, ['lead', 'active', 'paused', 'ended'], true)) {
            $clauses[] = 'm.status = :st';
            $params['st'] = $status;
        }
        if ($cityId > 0) {
            $clauses[] = 'm.city_id = :city';
            $params['city'] = $cityId;
        }
        if ($pendingOnly) {
            $clauses[] = "EXISTS (SELECT 1 FROM merchant_offers o WHERE o.merchant_id = m.id AND o.status = 'pending')";
        }

        return [
            'q' => $q,
            'status' => $status,
            'cityId' => $cityId,
            'pendingOnly' => $pendingOnly,
            'whereSql' => $clauses ? 'WHERE ' . implode(' AND ', $clauses) : '',
            'params' => $params,
        ];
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
        $recentCoupons = Database::fetchAll(
            "SELECT uc.id, uc.code, uc.issued_at, uc.expires_at, uc.redeemed_at, o.title_el AS offer_title, p.username
             FROM user_coupons uc
             JOIN merchant_offers o ON o.id = uc.offer_id
             LEFT JOIN user_profiles p ON p.user_id = uc.user_id
             WHERE uc.merchant_id = :m
             ORDER BY COALESCE(uc.redeemed_at, uc.issued_at) DESC, uc.id DESC LIMIT 25",
            ['m' => (int) $m['id']]
        );
        return Response::html(View::render('admin/merchant', [
            'title' => $m['name'],
            'admin' => $request->attributes['admin'],
            'm' => $m,
            'offers' => RewardService::merchantStats((int) $m['id']),
            'pending' => Database::fetchAll("SELECT * FROM merchant_offers WHERE merchant_id = :m AND status = 'pending' ORDER BY id", ['m' => (int) $m['id']]),
            'recentCoupons' => $recentCoupons,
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

    public function approveAllOffers(Request $request): Response
    {
        $m = $this->merchant($request);
        $pending = Database::fetchAll("SELECT id FROM merchant_offers WHERE merchant_id = :m AND status = 'pending'", ['m' => (int) $m['id']]);
        $approved = 0;
        foreach ($pending as $row) {
            if (RewardService::setOfferStatus((int) $m['id'], (int) $row['id'], 'active', 'team')) {
                $approved++;
            }
        }
        if ($approved > 0) {
            AuditLog::record($this->adminId($request), 'merchant.approve_all_offers', 'merchant', (int) $m['id'], ['count' => $approved], $request->ip());
        }
        Session::flash('admin_flash', $approved > 0 ? "Εγκρίθηκαν {$approved} προσφορές." : 'Δεν υπάρχουν εκκρεμείς προσφορές.');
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
