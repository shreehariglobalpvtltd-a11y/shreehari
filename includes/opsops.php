<?php
/**
 * =====================================================================
 *  Part 4 staff / admin operations (3 Dec 2026, op1, Session A Part 4).
 *
 *  Small classes behind /api/v2/ops/* and admin/maintenance.php. Each one
 *  WRAPS what already exists; none holds a money, seat or refund rule:
 *
 *    OpsPhoto        a bill / expense photo: ContentPages::saveUpload (GD
 *                    re-encode, max 1400 px, EXIF/GPS dropped) into
 *                    uploads/expenses/ under an unguessable name, and the
 *                    file streamed back behind the login (never a link).
 *    OpsRefunds      the owner's READ-ONLY list of what still needs settling
 *                    by hand: bookings with refund_status pending (or denied /
 *                    processed to look back) and the open cancel requests
 *                    (ticket_edit_audit cancel_request, outcome requested).
 *                    No write of any kind - the refund desk (admin/refunds.php)
 *                    and the owner settle.
 *    OpsExpense      the day's expenses: the counter / office day-account
 *                    lines (BranchCash) and the trip costs (trip_expenses,
 *                    crew ones too). A new expense with a photo goes through
 *                    BranchCash::addLine unchanged (its own audit row), then
 *                    the photo is linked in ops_expense_photos (audited).
 *    OpsCrew         who drives each departure + the crew roster; assign a
 *                    trip's driver exactly as admin/trips.php assign_driver
 *                    does (active driver, schedules.driver_id, audit
 *                    'trip.assign_driver'), and a crew member's bus exactly as
 *                    admin/drivers.php does (drivers.bus_id, audit
 *                    'driver.update').
 *    VehicleMaint    the maintenance log (vehicle_maintenance): add, list,
 *                    soft remove. Every write audited.
 *
 *  Switches: api_v2_ops_on, ops_maintenance_on, ops_expense_photo_on (all
 *  default OFF, database/upgrade-2026-12-03-op1-ops.sql).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

/** A refusal with an HTTP status and a field, shown as it is (Nepali · English). */
final class OpsError extends RuntimeException
{
    public function __construct(string $message, public readonly int $http = 422, public readonly string $field = '')
    {
        parent::__construct($message);
    }
}

final class OpsPhoto
{
    public const DIR = 'expenses';

    /**
     * Re-encode an uploaded image into uploads/expenses/ and return its path ('uploads/expenses/<file>').
     *
     * @param array<string,mixed> $file a $_FILES entry
     */
    public static function save(array $file, string $prefix): string
    {
        require_once INCLUDE_PATH . '/contentpages.php';
        $slug = preg_replace('/[^a-z]/', '', strtolower($prefix)) . '-' . bin2hex(random_bytes(12));
        try {
            return ContentPages::saveUpload($file, self::DIR, $slug);
        } catch (RuntimeException $e) {
            throw new OpsError('फोटो मिलेन (PNG, JPG वा WebP, ८ MB सम्म) · ' . $e->getMessage(), 422, 'photo');
        }
    }

    /** The absolute file of a stored photo path, or null when it is not one of ours. */
    public static function file(?string $rel): ?string
    {
        $rel = (string) $rel;
        if (preg_match('#^uploads/' . self::DIR . '/[a-z]{1,12}-[a-f0-9]{24}-[a-f0-9]{8}\.(webp|jpg)$#', $rel) !== 1) {
            return null;
        }
        $base = rtrim(defined('UPLOAD_PATH') ? UPLOAD_PATH : ROOT_PATH . '/uploads', '/\\');
        $f = $base . '/' . substr($rel, strlen('uploads/'));
        return is_file($f) ? $f : null;
    }

    /**
     * Stream a stored photo and stop (private cache, nosniff). A stored file that is not a
     * webp / jpeg picture throws OpsError 404 (nothing is sent): callers answer a plain 404.
     */
    public static function send(string $abs, string $name): never
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($abs) ?: 'application/octet-stream';
        if (!in_array($mime, ['image/webp', 'image/jpeg'], true)) {
            throw new OpsError('भेटिएन · Photo not found.', 404, 'photo');
        }
        if (!headers_sent()) {
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . (string) filesize($abs));
            header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '', $name) . '.' . pathinfo($abs, PATHINFO_EXTENSION) . '"');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, max-age=300');
        }
        readfile($abs);
        exit;
    }

    /** Remove a file this request just wrote (the DB write after it failed). */
    public static function discard(string $rel): void
    {
        $f = self::file($rel);
        if ($f !== null) {
            @unlink($f);
        }
    }
}

final class OpsRefunds
{
    public const STATUSES = ['pending', 'denied', 'processed'];

    /**
     * Bookings with a refund on them, newest cancel first (keyset on id). Who paid, how and the
     * contact are read from the booking, its latest payment and the seller - never changed.
     *
     * @return list<array<string,mixed>>  limit + 1 rows (ApiV2::page cuts)
     */
    public static function bookings(string $status, ?int $afterId, int $limit, string $from = '', string $to = ''): array
    {
        $status = in_array($status, self::STATUSES, true) ? $status : 'pending';
        $where  = ['b.refund_status = :st'];
        $p      = ['st' => $status];
        if ($afterId !== null) {
            $where[] = 'b.id < :after';
            $p['after'] = $afterId;
        }
        if (Security::isValidDate($from)) {
            $where[] = 'b.cancelled_at >= :f';
            $p['f'] = $from . ' 00:00:00';
        }
        if (Security::isValidDate($to)) {
            $where[] = 'b.cancelled_at < :t';
            $p['t'] = addDaysISO($to, 1) . ' 00:00:00';
        }
        $rows = Database::fetchAll(
            "SELECT b.id, b.pnr, b.status, b.contact_phone, b.contact_email, b.total_amount, b.refund_amount, b.refund_status,
                    b.refund_ref, b.cancel_reason, b.cancelled_at, b.created_at, b.source, b.sold_by_admin_id,
                    (SELECT bp.full_name FROM booking_passengers bp WHERE bp.booking_id = b.id ORDER BY bp.id LIMIT 1) AS lead_name,
                    (SELECT COUNT(*) FROM booking_passengers bp2 WHERE bp2.booking_id = b.id) AS seat_count,
                    bl.travel_date, r.from_city, r.to_city,
                    p.method AS pay_method, p.status AS pay_status, p.amount AS pay_amount, p.utr_number AS pay_ref,
                    ad.full_name AS seller_name, ad.role AS seller_role
               FROM bookings b
               LEFT JOIN booking_legs bl ON bl.id = (SELECT bl2.id FROM booking_legs bl2 WHERE bl2.booking_id = b.id ORDER BY bl2.id LIMIT 1)
               LEFT JOIN schedules s ON s.id = bl.schedule_id
               LEFT JOIN routes r    ON r.id = s.route_id
               LEFT JOIN payments p  ON p.id = (SELECT p2.id FROM payments p2 WHERE p2.booking_id = b.id ORDER BY p2.id DESC LIMIT 1)
               LEFT JOIN admins ad   ON ad.id = b.sold_by_admin_id
              WHERE " . implode(' AND ', $where) . '
              ORDER BY b.id DESC
              LIMIT ' . ($limit + 1),
            $p
        );
        return array_map([self::class, 'bookingView'], $rows);
    }

    /** @param array<string,mixed> $r */
    public static function bookingView(array $r): array
    {
        $sellerId = (int) ($r['sold_by_admin_id'] ?? 0);
        return [
            'id' => (int) $r['id'], 'pnr' => (string) $r['pnr'], 'booking_status' => (string) $r['status'],
            'refund_status' => (string) $r['refund_status'],
            'amount' => ['paid' => round((float) $r['total_amount'], 2), 'refund' => round((float) $r['refund_amount'], 2), 'currency' => 'INR'],
            'paid_by' => [
                'name' => (string) ($r['lead_name'] ?? ''),
                'seller' => $sellerId > 0 ? trim((string) ($r['seller_name'] ?? '')) : '',
                'seller_role' => $sellerId > 0 ? (string) ($r['seller_role'] ?? '') : '',
                'channel' => (string) ($r['source'] ?? ''),
            ],
            'how' => ['method' => (string) ($r['pay_method'] ?? ''), 'payment_status' => (string) ($r['pay_status'] ?? ''),
                      'payment_amount' => $r['pay_amount'] !== null ? round((float) $r['pay_amount'], 2) : null, 'ref' => (string) ($r['pay_ref'] ?? '')],
            'contact' => ['phone' => (string) ($r['contact_phone'] ?? ''), 'email' => (string) ($r['contact_email'] ?? '')],
            'trip' => ['date' => (string) ($r['travel_date'] ?? ''), 'from' => (string) ($r['from_city'] ?? ''), 'to' => (string) ($r['to_city'] ?? ''),
                       'seats' => (int) ($r['seat_count'] ?? 0)],
            'reason' => (string) ($r['cancel_reason'] ?? ''), 'refund_ref' => (string) ($r['refund_ref'] ?? ''),
            'cancelled_at' => (string) ($r['cancelled_at'] ?? ''), 'booked_at' => (string) ($r['created_at'] ?? ''),
        ];
    }

    /**
     * Open cancel requests (staff Quick Edit + WhatsApp), oldest waiting first is not needed:
     * newest first, keyset on the request id.
     *
     * @return list<array<string,mixed>> limit + 1 rows
     */
    public static function requests(?int $afterId, int $limit): array
    {
        try {
            Database::query('SELECT id FROM ticket_edit_audit LIMIT 0');
        } catch (Throwable $e) {
            return [];
        }
        $where = ["t.field_changed = 'cancel_request'", "t.outcome = 'requested'"];
        $p = [];
        if ($afterId !== null) {
            $where[] = 't.id < :after';
            $p['after'] = $afterId;
        }
        $rows = Database::fetchAll(
            "SELECT t.id, t.booking_id, t.pnr, t.new_value, t.changed_by, t.detail, t.changed_at AS created_at,
                    b.status, b.contact_phone, b.total_amount, b.refund_amount, b.refund_status, b.source, b.sold_by_admin_id,
                    (SELECT bp.full_name FROM booking_passengers bp WHERE bp.booking_id = b.id ORDER BY bp.id LIMIT 1) AS lead_name,
                    p.method AS pay_method, p.status AS pay_status, p.utr_number AS pay_ref,
                    ad.full_name AS seller_name
               FROM ticket_edit_audit t
               JOIN bookings b      ON b.id = t.booking_id
               LEFT JOIN payments p ON p.id = (SELECT p2.id FROM payments p2 WHERE p2.booking_id = b.id ORDER BY p2.id DESC LIMIT 1)
               LEFT JOIN admins ad  ON ad.id = b.sold_by_admin_id
              WHERE " . implode(' AND ', $where) . '
              ORDER BY t.id DESC
              LIMIT ' . ($limit + 1),
            $p
        );
        $out = [];
        foreach ($rows as $r) {
            $by = (string) $r['changed_by'];
            $out[] = [
                'id' => (int) $r['id'], 'booking_id' => (int) $r['booking_id'], 'pnr' => (string) $r['pnr'],
                'asks' => (string) $r['new_value'], 'from' => str_starts_with($by, 'whatsapp:') ? 'whatsapp' : 'staff',
                'detail' => (string) ($r['detail'] ?? ''), 'requested_at' => (string) ($r['created_at'] ?? ''),
                'booking_status' => (string) $r['status'], 'refund_status' => (string) $r['refund_status'],
                'amount' => ['paid' => round((float) $r['total_amount'], 2), 'refund' => round((float) $r['refund_amount'], 2), 'currency' => 'INR'],
                'paid_by' => ['name' => (string) ($r['lead_name'] ?? ''), 'seller' => (int) ($r['sold_by_admin_id'] ?? 0) > 0 ? (string) ($r['seller_name'] ?? '') : '',
                              'channel' => (string) ($r['source'] ?? '')],
                'how' => ['method' => (string) ($r['pay_method'] ?? ''), 'payment_status' => (string) ($r['pay_status'] ?? ''), 'ref' => (string) ($r['pay_ref'] ?? '')],
                'contact' => ['phone' => (string) ($r['contact_phone'] ?? '')],
            ];
        }
        return $out;
    }

    /** Count + value still waiting (pending refunds, open cancel requests). @return array<string,int|float> */
    public static function summary(): array
    {
        $n = 0; $v = 0.0; $req = 0;
        try {
            $row = Database::fetch("SELECT COUNT(*) AS n, COALESCE(SUM(refund_amount), 0) AS v FROM bookings WHERE refund_status = 'pending'");
            $n = (int) ($row['n'] ?? 0);
            $v = round((float) ($row['v'] ?? 0), 2);
            $req = (int) Database::scalar("SELECT COUNT(*) FROM ticket_edit_audit WHERE field_changed = 'cancel_request' AND outcome = 'requested'", [], 0);
        } catch (Throwable $e) {
            // a table not there yet: zeros
        }
        return ['pending' => $n, 'pending_value' => $v, 'open_requests' => $req];
    }
}

final class OpsExpense
{
    public static function photoOn(): bool
    {
        return Settings::getBool('ops_expense_photo_on', false);
    }

    public static function ready(): bool
    {
        try {
            Database::query('SELECT id, line_id, path FROM ops_expense_photos LIMIT 0');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * The day's expenses: desk lines (one desk, or every desk) and the trip costs of that date.
     *
     * @return array{date:string,desk:string,lines:list<array<string,mixed>>,trips:list<array<string,mixed>>,totals:array<string,float|int>}
     */
    public static function day(string $day, ?string $desk): array
    {
        require_once INCLUDE_PATH . '/branchcash.php';
        $lines = [];
        $photos = self::ready();
        if (BranchCash::ready()) {
            $sql = "SELECT l.*, a.full_name AS by_name" . ($photos ? ', ph.id AS photo_id' : ', NULL AS photo_id') . "
                      FROM counter_day_lines l
                      LEFT JOIN admins a ON a.id = l.created_by"
                 . ($photos ? ' LEFT JOIN ops_expense_photos ph ON ph.line_id = l.id' : '') . "
                     WHERE l.business_date = :d AND l.kind = 'expense' AND l.deleted_at IS NULL";
            $p = ['d' => $day];
            if ($desk !== null) {
                $sql .= ' AND l.desk_key = :k';
                $p['k'] = $desk;
            }
            foreach (Database::fetchAll($sql . ' ORDER BY l.desk_key, l.id', $p) as $l) {
                $cat = BranchCash::CATEGORIES[(string) $l['category']] ?? BranchCash::CATEGORIES['other'];
                $lines[] = [
                    'id' => (int) $l['id'], 'desk' => (string) $l['desk_key'], 'desk_name' => BranchCash::label((string) $l['desk_key']),
                    'category' => (string) $l['category'], 'category_ne' => $cat[1], 'category_en' => $cat[2],
                    'amount' => round((float) $l['amount'], 2), 'currency' => (string) $l['currency'], 'amount_inr' => round((float) $l['amount_inr'], 2),
                    'schedule_id' => $l['schedule_id'] !== null ? (int) $l['schedule_id'] : null, 'trip_expense_id' => $l['trip_expense_id'] !== null ? (int) $l['trip_expense_id'] : null,
                    'note' => (string) ($l['note'] ?? ''), 'by' => (string) ($l['by_name'] ?? ''), 'at' => (string) $l['created_at'],
                    'has_photo' => $l['photo_id'] !== null,
                ];
            }
        }
        $trips = [];
        require_once INCLUDE_PATH . '/tripexpense.php';
        if ($desk === null && TripExpense::hasSchema()) {
            $drv = TripExpense::hasCol('driver_id');
            foreach (Database::fetchAll(
                'SELECT te.id, te.schedule_id, te.bus_id, te.category, te.amount, te.currency, te.total, te.note, te.receipt_path,
                        te.created_at, a.full_name AS by_name, bu.bus_number' . ($drv ? ', te.driver_id, d.full_name AS driver_name' : ', NULL AS driver_id, NULL AS driver_name') . '
                   FROM trip_expenses te
                   LEFT JOIN admins a ON a.id = te.created_by
                   LEFT JOIN buses bu ON bu.id = te.bus_id' . ($drv ? ' LEFT JOIN drivers d ON d.id = te.driver_id' : '') . '
                  WHERE te.expense_date = :d
                  ORDER BY te.id', ['d' => $day]) as $t) {
                $trips[] = [
                    'id' => (int) $t['id'], 'schedule_id' => $t['schedule_id'] !== null ? (int) $t['schedule_id'] : null,
                    'bus' => (string) ($t['bus_number'] ?? ''), 'category' => (string) ($t['category'] ?? ''),
                    'amount' => $t['amount'] !== null ? round((float) $t['amount'], 2) : round((float) $t['total'], 2),
                    'currency' => (string) ($t['currency'] ?? 'INR'), 'amount_inr' => round((float) $t['total'], 2),
                    'note' => (string) ($t['note'] ?? ''), 'by' => (string) (($t['by_name'] ?? '') ?: ($t['driver_name'] ?? '')),
                    'from_crew' => (int) ($t['driver_id'] ?? 0) > 0, 'has_receipt' => (string) ($t['receipt_path'] ?? '') !== '',
                    'at' => (string) $t['created_at'],
                ];
            }
        }
        $deskInr = round(array_sum(array_map(static fn(array $l): float => $l['amount_inr'], $lines)), 2);
        /* a bus cost filed from a desk line is the SAME rupee as the line: count it once */
        $linked = array_flip(array_filter(array_map(static fn(array $l): int => (int) ($l['trip_expense_id'] ?? 0), $lines)));
        $tripInr = round(array_sum(array_map(static fn(array $t): float => isset($linked[$t['id']]) ? 0.0 : $t['amount_inr'], $trips)), 2);
        return ['date' => $day, 'desk' => (string) $desk, 'lines' => $lines, 'trips' => $trips,
                'totals' => ['lines' => count($lines), 'desk_inr' => $deskInr, 'trips' => count($trips), 'trip_inr' => $tripInr,
                             'all_inr' => round($deskInr + $tripInr, 2)]];
    }

    /**
     * A day-account expense line with its photo. BranchCash::addLine decides everything about the
     * line (own desk for a counter, today / yesterday, amount caps, currency, the bus cost); the
     * photo is saved only after the line exists and is linked in one audited row.
     *
     * @param array<string,mixed>      $admin Auth::admin()
     * @param array<string,mixed>      $in    category, amount, note, desk, day, schedule_id, client_uuid
     * @param array<string,mixed>|null $file  $_FILES['photo']
     * @return array<string,mixed> the BranchCash line view + photo flag
     */
    public static function addWithPhoto(array $admin, array $in, ?array $file): array
    {
        require_once INCLUDE_PATH . '/branchcash.php';
        if (!self::ready()) {
            throw new OpsError('Not set up yet (database/upgrade-2026-12-03-op1-ops.sql).', 503);
        }
        if (BranchCash::uuid($in['client_uuid'] ?? '') === null) {
            throw new OpsError('client_uuid (UUID) चाहिन्छ · client_uuid is required: a resend with the same one is the same line.', 422, 'client_uuid');
        }
        $hasFile = is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if (!$hasFile) {
            throw new OpsError('बिल / रसिदको फोटो चाहिन्छ · Attach the bill photo.', 422, 'photo');
        }
        /* the photo first: a picture that cannot be read refuses the whole entry, so no line is
           left behind without its bill; a line refusal removes the picture again */
        $rel = OpsPhoto::save($file, 'exp');
        try {
            $line = BranchCash::addLine($admin, (string) ($in['day'] ?? todayISO()), isset($in['desk']) && $in['desk'] !== '' ? (string) $in['desk'] : null, [
                'kind' => 'expense', 'category' => (string) ($in['category'] ?? ''), 'amount' => $in['amount'] ?? null,
                'currency' => (string) ($in['currency'] ?? ''), 'note' => (string) ($in['note'] ?? ''),
                'schedule_id' => (int) ($in['schedule_id'] ?? 0), 'client_uuid' => (string) $in['client_uuid'],
            ]);
        } catch (Throwable $e) {
            OpsPhoto::discard($rel);
            throw $e;
        }
        $lineId = (int) ($line['id'] ?? 0);
        $have = $lineId > 0 ? Database::fetch('SELECT id, path FROM ops_expense_photos WHERE line_id = :l', ['l' => $lineId]) : null;
        if ($have !== null) {
            OpsPhoto::discard($rel);
            return $line + ['has_photo' => true, 'photo_id' => (int) $have['id']];   // a resend: the first photo stays
        }
        try {
            $pid = Database::insert('ops_expense_photos', [
                'line_id' => $lineId, 'path' => $rel, 'created_by' => (int) ($admin['id'] ?? 0) ?: null, 'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            OpsPhoto::discard($rel);
            $again = Database::fetch('SELECT id FROM ops_expense_photos WHERE line_id = :l', ['l' => $lineId]);
            if ($again === null) {
                throw $e;
            }
            return $line + ['has_photo' => true, 'photo_id' => (int) $again['id']];
        }
        Logger::audit('dayclose.line_photo', 'counter_day_lines', (string) $lineId, null, ['photo' => $rel],
            'Expense photo added by admin #' . (int) ($admin['id'] ?? 0));
        return $line + ['has_photo' => true, 'photo_id' => $pid];
    }

    /**
     * The photo of a line, if this person may see that line (the office any, a counter its own desk).
     *
     * @param array<string,mixed> $admin
     */
    public static function photoFile(array $admin, int $lineId): ?string
    {
        require_once INCLUDE_PATH . '/branchcash.php';
        if ($lineId <= 0 || !self::ready()) {
            return null;
        }
        $r = Database::fetch('SELECT ph.path, l.desk_key FROM ops_expense_photos ph JOIN counter_day_lines l ON l.id = ph.line_id WHERE ph.line_id = :l', ['l' => $lineId]);
        if ($r === null) {
            return null;
        }
        if (!BranchCash::mayViewBoard($admin) && (string) $r['desk_key'] !== CounterShift::dayKeyFor((int) ($admin['id'] ?? 0))) {
            return null;   // never "exists but not yours"
        }
        return OpsPhoto::file((string) $r['path']);
    }
}

final class OpsCrew
{
    public const ROLES = ['driver', 'co-driver', 'conductor', 'host'];

    private static function hasBusCol(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = Database::fetch("SHOW COLUMNS FROM `drivers` LIKE 'bus_id'") !== null;
            } catch (Throwable $e) {
                $has = false;
            }
        }
        return $has;
    }

    /**
     * The departures of a day with who drives each (DriverList::crewFor, the same answer the
     * WhatsApp driver list uses), and the active crew roster with each one's bus.
     *
     * @return array{date:string,departures:list<array<string,mixed>>,crew:list<array<string,mixed>>}
     */
    public static function day(string $day): array
    {
        require_once INCLUDE_PATH . '/driverlist.php';
        $deps = [];
        foreach (Database::fetchAll(
            "SELECT s.id, s.travel_date, s.status, s.slot, s.driver_id, r.route_code, r.from_city, r.to_city,
                    COALESCE(s.dep_time_override, r.dep_time) AS dep_time, COALESCE(s.bus_id, r.bus_id) AS bus_id,
                    bu.bus_number, bu.bus_name
               FROM schedules s JOIN routes r ON r.id = s.route_id
               LEFT JOIN buses bu ON bu.id = COALESCE(s.bus_id, r.bus_id)
              WHERE s.travel_date = :d AND r.is_active = 1
              ORDER BY dep_time, s.route_id, s.slot", ['d' => $day]) as $s) {
            $crew = DriverList::crewFor((int) $s['id']);
            $deps[] = [
                'schedule_id' => (int) $s['id'], 'date' => (string) $s['travel_date'], 'status' => (string) $s['status'],
                'route' => (string) $s['route_code'], 'from' => (string) $s['from_city'], 'to' => (string) $s['to_city'],
                'dep_time' => substr((string) $s['dep_time'], 0, 5), 'bus_id' => $s['bus_id'] !== null ? (int) $s['bus_id'] : null,
                'bus' => trim((string) ($s['bus_name'] ?? '') . ' · ' . (string) ($s['bus_number'] ?? ''), ' ·'),
                'trip_driver_id' => $s['driver_id'] !== null ? (int) $s['driver_id'] : null,
                'driver' => ['id' => (int) $crew['driver_id'], 'name' => (string) $crew['name'], 'phone' => (string) $crew['phone'], 'source' => (string) $crew['source']],
            ];
        }
        $bus = self::hasBusCol();
        $crew = [];
        foreach (Database::fetchAll('SELECT d.id, d.full_name, d.phone, d.role' . ($bus ? ', d.bus_id, bu.bus_number' : ', NULL AS bus_id, NULL AS bus_number') . '
                                       FROM drivers d' . ($bus ? ' LEFT JOIN buses bu ON bu.id = d.bus_id' : '') . '
                                      WHERE d.is_active = 1 ORDER BY d.full_name') as $d) {
            $crew[] = ['id' => (int) $d['id'], 'name' => (string) $d['full_name'], 'phone' => (string) ($d['phone'] ?? ''), 'role' => (string) ($d['role'] ?? ''),
                       'bus_id' => $d['bus_id'] !== null ? (int) $d['bus_id'] : null, 'bus' => (string) ($d['bus_number'] ?? '')];
        }
        return ['date' => $day, 'departures' => $deps, 'crew' => $crew];
    }

    /**
     * admin/trips.php assign_driver, as it is: an active driver (0 = unassign) on schedules.driver_id,
     * audited 'trip.assign_driver' with the before / after.
     *
     * @param array<string,mixed> $admin
     * @return array{schedule_id:int,driver_id:int|null,changed:bool}
     */
    public static function assignTrip(array $admin, int $sid, int $driverId): array
    {
        if ($sid <= 0 || !Database::exists('SELECT 1 FROM schedules WHERE id = :id', ['id' => $sid])) {
            throw new OpsError('यो यात्रा भेटिएन · Departure not found.', 404, 'schedule_id');
        }
        if ($driverId > 0 && !Database::exists('SELECT 1 FROM drivers WHERE id = :id AND is_active = 1', ['id' => $driverId])) {
            throw new OpsError('यो चालक सक्रिय छैन · That driver is inactive or gone.', 422, 'driver_id');
        }
        require_once __DIR__ . '/tripcrew.php';
        try {
            TripCrew::refuseDriver($sid, $driverId);   // tc1
        } catch (RuntimeException $e) {
            throw new OpsError($e->getMessage(), 422, 'driver_id');
        }
        $before = Database::fetch('SELECT driver_id FROM schedules WHERE id = :id', ['id' => $sid]);
        $new = $driverId > 0 ? $driverId : null;
        if ((int) ($before['driver_id'] ?? 0) === (int) $new) {
            return ['schedule_id' => $sid, 'driver_id' => $new, 'changed' => false];
        }
        Database::update('schedules', ['driver_id' => $new], 'id = :id', ['id' => $sid]);
        Logger::audit('trip.assign_driver', 'schedule', (string) $sid, $before, ['driver_id' => $new], 'by admin #' . (int) ($admin['id'] ?? 0) . ' (api v2)');
        return ['schedule_id' => $sid, 'driver_id' => $new, 'changed' => true];
    }

    /**
     * admin/drivers.php "कुन बस · Which bus": an active bus (or the one already on the row), 0 = none;
     * audited 'driver.update'.
     *
     * @param array<string,mixed> $admin
     * @return array{driver_id:int,bus_id:int|null,changed:bool}
     */
    public static function setBus(array $admin, int $driverId, int $busId): array
    {
        if (!self::hasBusCol()) {
            throw new OpsError('Not set up yet (database/upgrade-2026-11-30-crew1-crew-tracking.sql).', 503);
        }
        $before = $driverId > 0 ? Database::fetch('SELECT id, bus_id FROM drivers WHERE id = :id', ['id' => $driverId]) : null;
        if ($before === null) {
            throw new OpsError('यो स्टाफ भेटिएन · Crew member not found.', 404, 'driver_id');
        }
        $keep = (int) ($before['bus_id'] ?? 0);
        if ($busId > 0 && $busId !== $keep && !Database::exists('SELECT 1 FROM buses WHERE id = :b AND is_active = 1', ['b' => $busId])) {
            throw new OpsError('यो बस सक्रिय छैन · That bus is not active.', 422, 'bus_id');
        }
        $new = $busId > 0 ? $busId : null;
        if ($keep === (int) $new) {
            return ['driver_id' => $driverId, 'bus_id' => $new, 'changed' => false];
        }
        Database::update('drivers', ['bus_id' => $new], 'id = :id', ['id' => $driverId]);
        Logger::audit('driver.update', 'driver', (string) $driverId, ['bus_id' => $before['bus_id']], ['bus_id' => $new], 'edited by admin #' . (int) ($admin['id'] ?? 0) . ' (api v2)');
        return ['driver_id' => $driverId, 'bus_id' => $new, 'changed' => true];
    }
}

final class VehicleMaint
{
    /** kind => [Nepali, English] */
    public const TYPES = [
        'service'    => ['सर्भिसिङ', 'Service'],
        'oil'        => ['मोबिल / तेल', 'Oil change'],
        'tyre'       => ['टायर', 'Tyre'],
        'brake'      => ['ब्रेक', 'Brake'],
        'battery'    => ['ब्याट्री', 'Battery'],
        'ac'         => ['एसी', 'AC'],
        'electrical' => ['बिजुली', 'Electrical'],
        'body'       => ['बडी / रङ', 'Body / paint'],
        'repair'     => ['मर्मत', 'Repair'],
        'other'      => ['अन्य', 'Other'],
    ];
    public const MAX_COST = 2000000.0;

    public static function on(): bool
    {
        return Settings::getBool('ops_maintenance_on', false);
    }

    public static function ready(): bool
    {
        try {
            Database::query('SELECT id, bus_id, service_date, km, type, cost, photo, client_uuid, deleted_at FROM vehicle_maintenance LIMIT 0');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** @return array<int,string> id => label, active buses */
    public static function buses(): array
    {
        $out = [];
        foreach (Database::fetchAll('SELECT id, bus_number, bus_name FROM buses WHERE is_active = 1 ORDER BY id') as $b) {
            $out[(int) $b['id']] = trim((string) $b['bus_name'] . ' · ' . (string) $b['bus_number'], ' ·');
        }
        return $out;
    }

    /**
     * Newest first (keyset on id).
     *
     * @return list<array<string,mixed>> limit + 1 rows
     */
    public static function list(?int $busId, string $from, string $to, ?int $afterId, int $limit): array
    {
        $w = ['m.deleted_at IS NULL'];
        $p = [];
        if ($busId !== null && $busId > 0) { $w[] = 'm.bus_id = :b'; $p['b'] = $busId; }
        if (Security::isValidDate($from)) { $w[] = 'm.service_date >= :f'; $p['f'] = $from; }
        if (Security::isValidDate($to)) { $w[] = 'm.service_date <= :t'; $p['t'] = $to; }
        if ($afterId !== null) { $w[] = 'm.id < :after'; $p['after'] = $afterId; }
        $rows = Database::fetchAll(
            'SELECT m.*, bu.bus_number, bu.bus_name, a.full_name AS by_name
               FROM vehicle_maintenance m
               LEFT JOIN buses bu ON bu.id = m.bus_id
               LEFT JOIN admins a ON a.id = m.created_by
              WHERE ' . implode(' AND ', $w) . '
              ORDER BY m.id DESC LIMIT ' . ($limit + 1), $p);
        return array_map([self::class, 'view'], $rows);
    }

    /** @param array<string,mixed> $r */
    public static function view(array $r): array
    {
        $t = self::TYPES[(string) $r['type']] ?? self::TYPES['other'];
        return [
            'id' => (int) $r['id'], 'bus_id' => (int) $r['bus_id'],
            'bus' => trim((string) ($r['bus_name'] ?? '') . ' · ' . (string) ($r['bus_number'] ?? ''), ' ·'),
            'date' => (string) $r['service_date'], 'km' => $r['km'] !== null ? (int) $r['km'] : null,
            'type' => (string) $r['type'], 'type_ne' => $t[0], 'type_en' => $t[1],
            'cost' => round((float) $r['cost'], 2), 'currency' => (string) $r['currency'], 'note' => (string) ($r['note'] ?? ''),
            'has_photo' => (string) ($r['photo'] ?? '') !== '', 'by' => (string) ($r['by_name'] ?? ''), 'at' => (string) $r['created_at'],
        ];
    }

    /** Totals of a list (cost per currency). @param list<array<string,mixed>> $rows */
    public static function totals(array $rows): array
    {
        $t = [];
        foreach ($rows as $r) {
            $t[$r['currency']] = round(($t[$r['currency']] ?? 0.0) + (float) $r['cost'], 2);
        }
        return ['entries' => count($rows), 'cost' => $t];
    }

    /**
     * A new entry. A resend with the same client_uuid answers the first entry.
     *
     * @param array<string,mixed>      $admin
     * @param array<string,mixed>      $in   bus_id, date, km, type, cost, currency, note, client_uuid
     * @param array<string,mixed>|null $file $_FILES['photo'] (optional)
     * @return array<string,mixed> view + duplicate flag
     */
    public static function add(array $admin, array $in, ?array $file): array
    {
        if (!self::ready()) {
            throw new OpsError('Not set up yet (database/upgrade-2026-12-03-op1-ops.sql).', 503);
        }
        $uuid = null;
        $rawU = strtolower(trim((string) ($in['client_uuid'] ?? '')));
        if ($rawU !== '') {
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $rawU) !== 1) {
                throw new OpsError('client_uuid UUID हुनुपर्छ · client_uuid must be a UUID.', 422, 'client_uuid');
            }
            $uuid = $rawU;
            $have = Database::fetch('SELECT m.*, bu.bus_number, bu.bus_name, a.full_name AS by_name FROM vehicle_maintenance m
                                       LEFT JOIN buses bu ON bu.id = m.bus_id LEFT JOIN admins a ON a.id = m.created_by WHERE m.client_uuid = :u', ['u' => $uuid]);
            if ($have !== null) {
                return self::view($have) + ['duplicate' => true];
            }
        }
        $bus = (int) ($in['bus_id'] ?? 0);
        if ($bus <= 0 || !Database::exists('SELECT 1 FROM buses WHERE id = :b', ['b' => $bus])) {
            throw new OpsError('बस छान्नुहोस् · Pick the bus.', 422, 'bus_id');
        }
        $date = (string) ($in['date'] ?? '');
        if (!Security::isValidDate($date)) {
            $date = todayISO();
        }
        if ($date > todayISO()) {
            throw new OpsError('आज वा अघिको मिति · A date up to today.', 422, 'date');
        }
        $type = strtolower(trim((string) ($in['type'] ?? 'other')));
        if (!isset(self::TYPES[$type])) {
            throw new OpsError('कामको किसिम छान्नुहोस् · Pick the kind of work.', 422, 'type');
        }
        $costRaw = $in['cost'] ?? null;
        $cost = is_numeric($costRaw) ? round((float) $costRaw, 2) : -1.0;
        if ($cost < 0 || $cost > self::MAX_COST) {
            throw new OpsError('खर्च ० वा बढी लेख्नुहोस् (शून्य जाँच्नुहोस्) · Enter the cost (0 or more, check the zeros).', 422, 'cost');
        }
        $kmRaw = $in['km'] ?? '';
        $km = null;
        if ($kmRaw !== '' && $kmRaw !== null) {
            if (!is_numeric($kmRaw) || (int) $kmRaw < 0 || (int) $kmRaw > 9999999) {
                throw new OpsError('किलोमिटर मिलेन · Odometer km is not right.', 422, 'km');
            }
            $km = (int) $kmRaw;
        }
        $cur = strtoupper(trim((string) ($in['currency'] ?? 'INR')));
        $cur = in_array($cur, ['INR', 'NPR'], true) ? $cur : 'INR';
        $note = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($in['note'] ?? '')))), 0, 255);
        $hasFile = is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        $photo = $hasFile ? OpsPhoto::save($file, 'mnt') : null;
        $row = [
            'bus_id' => $bus, 'service_date' => $date, 'km' => $km, 'type' => $type, 'cost' => $cost, 'currency' => $cur,
            'note' => $note !== '' ? $note : null, 'photo' => $photo, 'client_uuid' => $uuid,
            'created_by' => (int) ($admin['id'] ?? 0) ?: null, 'created_at' => date('Y-m-d H:i:s'),
        ];
        try {
            $id = Database::insert('vehicle_maintenance', $row);
        } catch (PDOException $e) {
            if ($photo !== null) { OpsPhoto::discard($photo); }
            $have = $uuid !== null && (string) $e->getCode() === '23000'
                ? Database::fetch('SELECT m.*, bu.bus_number, bu.bus_name, NULL AS by_name FROM vehicle_maintenance m LEFT JOIN buses bu ON bu.id = m.bus_id WHERE m.client_uuid = :u', ['u' => $uuid]) : null;
            if ($have === null) {
                throw $e;
            }
            return self::view($have) + ['duplicate' => true];
        }
        Logger::audit('maintenance.add', 'vehicle_maintenance', (string) $id, null, $row, 'Maintenance entry by admin #' . (int) ($admin['id'] ?? 0));
        $saved = Database::fetch('SELECT m.*, bu.bus_number, bu.bus_name, a.full_name AS by_name FROM vehicle_maintenance m
                                    LEFT JOIN buses bu ON bu.id = m.bus_id LEFT JOIN admins a ON a.id = m.created_by WHERE m.id = :i', ['i' => $id]);
        return self::view($saved ?? ($row + ['id' => $id])) + ['duplicate' => false];
    }

    /**
     * Soft remove (deleted_at). Removing a removed entry is a no-op.
     *
     * @param array<string,mixed> $admin
     */
    public static function remove(array $admin, int $id): bool
    {
        $r = $id > 0 ? Database::fetch('SELECT * FROM vehicle_maintenance WHERE id = :i', ['i' => $id]) : null;
        if ($r === null) {
            throw new OpsError('भेटिएन · Entry not found.', 404, 'id');
        }
        if ($r['deleted_at'] !== null) {
            return false;
        }
        $by = (int) ($admin['id'] ?? 0);
        Database::update('vehicle_maintenance', ['deleted_at' => date('Y-m-d H:i:s'), 'deleted_by' => $by > 0 ? $by : null], 'id = :i AND deleted_at IS NULL', ['i' => $id]);
        Logger::audit('maintenance.remove', 'vehicle_maintenance', (string) $id, $r, null, 'Maintenance entry removed by admin #' . $by);
        return true;
    }

    /** The photo file of an entry (not removed), or null. */
    public static function photoFile(int $id): ?string
    {
        $p = $id > 0 ? Database::scalar('SELECT photo FROM vehicle_maintenance WHERE id = :i AND deleted_at IS NULL', ['i' => $id]) : null;
        return OpsPhoto::file(is_string($p) ? $p : null);
    }
}
