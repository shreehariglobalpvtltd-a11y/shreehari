<?php
/**
 * =====================================================================
 *  /api/v2 Part 2 (cb1, 3 Dec 2026): my points + my friend code.
 *  Switch api_v2_loyalty_on. Read-only wrappers, no new money rule:
 *    points   users.loyalty_points / lifetime_points, Fare::tierForPoints,
 *             loyalty_transactions (written only by BookingService), the
 *             redeem block from settings (Fare::pointsRedemption's own)
 *    friend   FriendRef (wc1 MK3): code, link, share text, counts - the reward
 *             is given by hand by the owner (admin/friend-refs.php)
 *  Points are SPENT only inside POST /bookings ('points'), by the engine.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

/** GET /me/loyalty?limit&cursor - balance, tier, history (newest first, keyset paging). */
function v2_loyalty(array $ctx): array
{
    $uid = (int) $ctx['subject']['id'];
    $u = Database::fetch('SELECT loyalty_points, lifetime_points, loyalty_tier FROM users WHERE id = :id', ['id' => $uid]);
    if ($u === null) {
        ApiV2::fail('NOT_FOUND');
    }
    /* ap26 (3 Dec 2026): the sec1 F4 rule - a cookie session that never proved the number
       (api/otp.php "quick" = any mobile, no code) sees nothing the account holds */
    require_once INCLUDE_PATH . '/customerprofile.php';
    $verified = ApiV2::$carrier === 'bearer' || CustomerProfile::verifiedUserId() === $uid;
    if (!$verified) {
        $t0 = Fare::tierForPoints(0);
        return [
            'points' => 0, 'lifetime_points' => 0,
            'tier' => ['name' => $t0['name'], 'icon' => $t0['icon'], 'discount_pct' => $t0['discountPct']],
            'redeem' => ['block_points' => max(1, Settings::getInt('loyalty_redeem_points', 100)), 'block_value_inr' => Settings::getFloat('loyalty_redeem_rupees', 10.0)],
            'earn_per_100_inr' => Settings::getInt('loyalty_points_per_100', 1),
            'history' => [], 'verified' => false,
        ];
    }
    $tier = Fare::tierForPoints((int) $u['lifetime_points']);
    $limit = ApiV2::limit(20);
    $after = ApiV2::afterId();
    $params = ['u' => $uid];
    $where = 'lt.user_id = :u';
    if ($after !== null) {
        $where .= ' AND lt.id < :after';
        $params['after'] = $after;
    }
    $n = $limit + 1;   // an int from ApiV2::limit(), never raw input
    $rows = Database::fetchAll(
        "SELECT lt.id, lt.points, lt.balance_after, lt.reason, lt.created_at, b.pnr
           FROM loyalty_transactions lt LEFT JOIN bookings b ON b.id = lt.booking_id
          WHERE {$where} ORDER BY lt.id DESC LIMIT {$n}",
        $params
    );
    $history = array_map(static fn(array $r): array => [
        'id' => (int) $r['id'], 'points' => (int) $r['points'], 'balance_after' => (int) $r['balance_after'],
        'reason' => (string) $r['reason'], 'pnr' => $r['pnr'] !== null ? (string) $r['pnr'] : null, 'at' => (string) $r['created_at'],
    ], ApiV2::page($rows, $limit));
    return [
        'points' => (int) $u['loyalty_points'],
        'lifetime_points' => (int) $u['lifetime_points'],
        'tier' => ['name' => $tier['name'], 'icon' => $tier['icon'], 'discount_pct' => $tier['discountPct']],
        'redeem' => ['block_points' => max(1, Settings::getInt('loyalty_redeem_points', 100)), 'block_value_inr' => Settings::getFloat('loyalty_redeem_rupees', 10.0)],
        'earn_per_100_inr' => Settings::getInt('loyalty_points_per_100', 1),
        'history' => $history,
        'verified' => true,
    ];
}

/** GET /me/referral?lang=ne|hi|en - my friend code (FriendRef), off = {on:false}. */
function v2_referral(array $ctx): array
{
    require_once INCLUDE_PATH . '/friendref.php';
    $uid = (int) $ctx['subject']['id'];
    $u = Database::fetch('SELECT phone, ref_code FROM users WHERE id = :id', ['id' => $uid]) ?? [];
    require_once INCLUDE_PATH . '/customerprofile.php';
    $proven = ApiV2::$carrier === 'bearer' || CustomerProfile::verifiedUserId() === $uid;
    /* ap26: the account's ref code only for a proven session (sec1 F4, same as GET /me) */
    $out = ['on' => FriendRef::on(), 'account_ref_code' => $proven ? (string) ($u['ref_code'] ?? '') : ''];
    if (!FriendRef::on()) {
        return $out;
    }
    /* a cookie session must have passed the WhatsApp code (api/friend-ref.php); a bearer did at sign-in */
    if (ApiV2::$carrier !== 'bearer') {
        require_once INCLUDE_PATH . '/customerprofile.php';
        if (CustomerProfile::verifiedUserId() !== $uid) {
            ApiV2::fail('FORBIDDEN', [], 'Sign in with the WhatsApp code first.', 'WhatsApp कोडले साइन इन गर्नुहोस्।');
        }
    }
    $phone = FriendRef::phone10((string) ($u['phone'] ?? ''));
    if ($phone === '') {
        ApiV2::fail('FORBIDDEN');
    }
    $lang = Security::clean((string) ($ctx['query']['lang'] ?? 'ne'), 2);
    $lang = in_array($lang, ['ne', 'hi', 'en'], true) ? $lang : 'ne';
    $code = FriendRef::codeFor($phone);
    $counts = FriendRef::counts($code);
    return $out + [
        'code' => $code, 'link' => FriendRef::link($code), 'share_text' => FriendRef::shareText($code, $lang),
        'reward_text' => mb_substr(trim(Settings::getString('friend_ref_reward_text', '')), 0, 200),
        'counts' => $counts, 'invited' => array_sum($counts),
    ];
}
