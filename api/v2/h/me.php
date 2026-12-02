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
        $out['profile'] = [
            'phone' => (string) ($u['phone'] ?? ''), 'country_code' => (string) ($u['country_code'] ?? ''),
            'points' => (int) ($u['loyalty_points'] ?? 0), 'tier' => (string) ($u['loyalty_tier'] ?? ''),
            'ref_code' => (string) ($u['ref_code'] ?? ''), 'lang' => (string) ($u['preferred_lang'] ?? 'en'),
            'verified' => ApiV2::$carrier === 'bearer' || CustomerProfile::verifiedUserId() === (int) $s['id'],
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
    $filter = match ($tab) {
        'upcoming' => " AND b.status IN ('pending','confirmed') AND EXISTS (SELECT 1 FROM booking_legs bl WHERE bl.booking_id = b.id AND bl.leg_type = 'outbound' AND bl.travel_date >= CURDATE())",
        'completed' => " AND (b.status = 'completed' OR (b.status = 'confirmed' AND NOT EXISTS (SELECT 1 FROM booking_legs bl WHERE bl.booking_id = b.id AND bl.leg_type = 'outbound' AND bl.travel_date >= CURDATE())))",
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
