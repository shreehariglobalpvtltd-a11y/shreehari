<?php
/**
 *  /api/v2/me, /api/v2/me/bookings (av1).
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

function v2_me(array $ctx): array
{
    $s = $ctx['subject'];
    require_once INCLUDE_PATH . '/opshub.php';
    $out = ['kind' => $s['kind'], 'id' => (int) $s['id'], 'role' => (string) $s['role'], 'name' => (string) $s['name'],
        'perms' => $s['perms'], 'carrier' => ApiV2::$carrier, 'door' => OpsHub::onStaffHost() ? 'staff' : 'customer'];
    if ($s['kind'] === 'customer') {
        require_once INCLUDE_PATH . '/customerprofile.php';
        $u = Database::fetch('SELECT phone, country_code, loyalty_points, loyalty_tier, ref_code, preferred_lang FROM users WHERE id = :id',
            ['id' => (int) $s['id']]) ?? [];
        $verified = ApiV2::$carrier === 'bearer' || CustomerProfile::verifiedUserId() === (int) $s['id'];
        /* sec1 (3 Dec 2026): a session that never proved the number (api/otp.php "quick" = name +
           any mobile, no code) gets nothing the account holds - the same rule as the v1 quick answer
           (no points / tier / language / referral code on file). */
        $out['profile'] = [
            'phone' => (string) ($u['phone'] ?? ''), 'country_code' => (string) ($u['country_code'] ?? ''),
            'points' => $verified ? (int) ($u['loyalty_points'] ?? 0) : 0, 'tier' => $verified ? (string) ($u['loyalty_tier'] ?? '') : '',
            'ref_code' => $verified ? (string) ($u['ref_code'] ?? '') : '', 'lang' => $verified ? (string) ($u['preferred_lang'] ?? 'en') : '',
            'verified' => $verified,
        ];
    } elseif ($s['kind'] === 'staff') {
        $out['must_change_pw'] = !empty($s['must_change_pw']);
    }
    return $out;
}

/**
 * The caller's tickets, newest first, keyset paging (?limit, ?cursor), ?tab=all|upcoming|completed|cancelled.
 * A bearer customer proved the number with a code, so every booking on the number is theirs (same rule
 * as api/my-bookings.php "verified"); an unproven cookie session sees only its own PNRs.
 */
function v2_myBookings(array $ctx): array
{
    require_once INCLUDE_PATH . '/customerprofile.php';
    $s = $ctx['subject'];
    $u = Database::fetch('SELECT phone FROM users WHERE id = :id', ['id' => (int) $s['id']]);
    $phone = normalisePhone((string) ($u['phone'] ?? ''));
    $verified = ApiV2::$carrier === 'bearer' || CustomerProfile::verifiedUserId() === (int) $s['id'];
    $tab = strtolower(Security::clean((string) ($ctx['query']['tab'] ?? 'all'), 20));
    $tab = in_array($tab, ['all', 'upcoming', 'completed', 'cancelled'], true) ? $tab : 'all';
    $limit = ApiV2::limit(20);
    $after = ApiV2::afterId();

    $params = ['u' => (int) $s['id'], 'p' => $phone];
    $owner = '(b.user_id = :u OR b.contact_phone = :p)';
    if (!$verified) {
        $own = Auth::ownPnrs();
        if ($own === []) {
            ApiV2::$meta['next_cursor'] = null;
            return ['verified' => false, 'needs_otp' => true, 'tab' => $tab, 'bookings' => []];
        }
        $params = [];
        $marks = [];
        foreach (array_values($own) as $i => $p) {
            $marks[] = ':own' . $i;
            $params['own' . $i] = $p;
        }
        $owner = 'b.pnr IN (' . implode(', ', $marks) . ')';
    }
    // pro1: day 2 of the journey is still "upcoming" (api/my-bookings.php has the same rule)
    $open = "(bl.travel_date >= CURDATE() OR (bl.travel_date = CURDATE() - INTERVAL 1 DAY AND NOT EXISTS (SELECT 1 FROM schedules sx WHERE sx.id = bl.schedule_id AND sx.status = 'arrived')))";
    $filter = match ($tab) {
        'upcoming' => " AND b.status IN ('pending','confirmed') AND EXISTS (SELECT 1 FROM booking_legs bl WHERE bl.booking_id = b.id AND bl.leg_type = 'outbound' AND $open)",
        'completed' => " AND (b.status = 'completed' OR (b.status = 'confirmed' AND NOT EXISTS (SELECT 1 FROM booking_legs bl WHERE bl.booking_id = b.id AND bl.leg_type = 'outbound' AND $open)))",
        'cancelled' => " AND b.status IN ('cancelled','rejected','expired')",
        default => '',
    };
    if ($after !== null) {
        $filter .= ' AND b.id < :after';
        $params['after'] = $after;
    }
    $n = $limit + 1;   // an int from ApiV2::limit(), never raw input
    $rows = Database::fetchAll("SELECT b.id, b.pnr FROM bookings b WHERE {$owner}{$filter} ORDER BY b.id DESC LIMIT {$n}", $params);
    $list = [];
    foreach (ApiV2::page($rows, $limit) as $row) {
        $detail = BookingService::detail((string) $row['pnr']);
        if ($detail !== null && !isPlaceholderPhone((string) ($detail['contact_phone'] ?? ''))) {
            $list[] = shg_customer_payload($detail);
        }
    }
    return ['verified' => $verified, 'needs_otp' => !$verified, 'tab' => $tab, 'bookings' => $list];
}
