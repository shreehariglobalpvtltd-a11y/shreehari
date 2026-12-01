<?php
/**
 * =====================================================================
 *  /api/friend-ref.php — refer-a-friend (wc1 MK3, 2 Dec 2026)
 *
 *  GET  ?action=mine&lang=ne → { code, link, shareText, rewardText, counts{pending,due,paid} }
 *  POST action=claim {code}  → { ok, why, msg }
 *
 *  Both need a customer session that passed the WhatsApp code
 *  (CustomerProfile::verifiedUserId - Auth is only READ here). No money
 *  fields: the reward is the owner's own sentence and is given by hand
 *  (admin/friend-refs.php). Not ?ref= - that stays the agent's code.
 *  friend_ref_on = 0 → 404-style "off" answer, nothing written.
 * =====================================================================
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/friendref.php';
require_once INCLUDE_PATH . '/customerprofile.php';

try {
    if (!FriendRef::on()) {
        Response::success(['on' => false]);
    }
    $action = Security::clean((string) Response::field('action', 'mine'), 10);

    /* The verified phone, or 401: a name + mobile session is never proof. */
    $verifiedPhone = static function (): string {
        $u = Auth::user();
        $id = $u !== null ? (int) ($u['id'] ?? 0) : 0;
        if ($id <= 0 || CustomerProfile::verifiedUserId() !== $id) {
            Response::error('WhatsApp कोडले साइन इन गर्नुहोस् · Sign in with the WhatsApp code first', 401);
        }
        $p = FriendRef::phone10((string) ($u['phone'] ?? ''));
        if ($p === '') {
            Response::error('WhatsApp कोडले साइन इन गर्नुहोस् · Sign in with the WhatsApp code first', 401);
        }
        return $p;
    };

    if ($action === 'mine') {
        Security::requireRateLimit('friend_ref_get', Security::clientIp(), 30, 300);
        $phone = $verifiedPhone();
        $lang  = Security::clean((string) Response::field('lang', 'ne'), 2);
        $lang  = in_array($lang, ['ne', 'hi', 'en'], true) ? $lang : 'ne';
        $code  = FriendRef::codeFor($phone);
        $counts = FriendRef::counts($code);
        Response::success([
            'on'         => true,
            'code'       => $code,
            'link'       => FriendRef::link($code),
            'shareText'  => FriendRef::shareText($code, $lang),
            'ui'         => FriendRef::ui($lang),
            'rewardText' => mb_substr(trim(Settings::getString('friend_ref_reward_text', '')), 0, 200),
            'counts'     => $counts,
            'invited'    => array_sum($counts),
        ]);
    }

    if ($action === 'claim') {
        Security::requirePost();
        Security::requireRateLimit('friend_ref_claim', Security::clientIp(), 10, 600);
        Security::requireCsrf();
        $phone = $verifiedPhone();
        $r = FriendRef::claim((string) Response::field('code', ''), $phone);
        Response::success($r);
    }

    Response::invalid(['action' => 'Unknown action.']);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 400);
} catch (Throwable $e) {
    Response::serverError($e);
}
