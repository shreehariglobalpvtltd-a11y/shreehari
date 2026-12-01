<?php
/**
 * =====================================================================
 *  /api/alert-push.php — "Ring on this phone" for staff (26 Nov 2026, fx1)
 *
 *  GET                                  -> { enabled, publicKey }
 *  POST { action:'subscribe', ask:1, subscription:{endpoint, keys:{p256dh, auth}} }
 *       the person TAPPED "Ring on this phone": binds this handset's push
 *       endpoint to the signed-in staff member (push_subscriptions.admin_id)
 *       and switches the ring on for it (alert_push_optin).
 *  POST { action:'subscribe', subscription } (no ask - the panel's quiet sync)
 *       only a handset that ALREADY rings is moved to whoever is signed in now
 *       (a shared counter phone). A handset that merely allowed notifications
 *       for Office chat is left exactly as it is -> { id: 0, ring: false }.
 *  POST { action:'unsubscribe', endpoint }
 *       "Stop ringing on this phone": only the ring is switched off; the
 *       subscription itself (Office chat push) is kept -> { stopped }.
 *  POST { action:'status', endpoint }   -> { ring } does this handset ring for me?
 *
 *  Until now the only way to subscribe a staff phone was a card inside Office
 *  chat, behind the chat's own switch. The ring has its own door, its own
 *  switch (alert_push_on) and its own opt-in, so turning chat push off does not
 *  silence the ring - and allowing chat push never starts the ring.
 *
 *  Signed-in staff who can see the panel's bookings or payments; a view-only
 *  account is refused. CSRF on every POST. The customer door (api/push.php)
 *  is separate and never sets admin_id.
 *
 *  fx5 (29 Nov): subscribe takes only a real browser push endpoint
 *  (AlertBus::pushEndpointOk - https, port 443, host fcm.googleapis.com /
 *  *.push.services.mozilla.com / *.push.apple.com / *.notify.windows.com);
 *  switch alert_push_host_check, default ON.
 *
 *  ops2 (owner 30 Nov): "फोन तयार गर्नुहोस् · Phone setup" (admin/phone-setup.php,
 *  class StaffPhoneSetup at its top; table staff_phone_ready):
 *  GET ?setup=1 [&alert=<test id>]      -> + setup: this person's readiness (phones that ring,
 *       the newest test ring and its Seen, ready yes / no, need = open the setup page by itself
 *       now - once per sign-in, switch phone_setup_on); alert = one of MY test rings: answered?
 *  GET ?setup=1&for=<id>[&alert=<id>]   -> the same for a colleague: the office only
 *       (Settings permission or staff.manage) - the readiness board on admin/alert-settings.php
 *  POST { action:'test' }               a TEST RING to this person only: AlertBus test path
 *       (src_key 'test:<id>:...' - nobody else sees or hears it, never the office WhatsApp),
 *       the in-page card + a push to this person's ringing phones now; "Seen" finishes it
 *  POST { action:'test', admin_id }     the office rings one colleague's phone the same way
 *       (office only; 3 per 10 min per colleague)
 *  POST { action:'setup_skip' }         "७ दिन नसोध्नुहोस् · Don't ask for 7 days"
 *  Push text carries no phone number (AlertBus::scrub on every title / body).
 * =====================================================================
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/webpush.php';
require_once INCLUDE_PATH . '/alertbus.php';
if (!defined('SHG_PHONE_SETUP_LIB')) {
    define('SHG_PHONE_SETUP_LIB', true);           // admin/phone-setup.php: the StaffPhoneSetup class only, not the page
}
require_once dirname(__DIR__) . '/admin/phone-setup.php';

try {
    $admin = Auth::admin();
    if ($admin === null) {
        Response::unauthorized();
    }
    if ((string) ($admin['role'] ?? '') === 'viewer' || (!Auth::can('bookings.view') && !Auth::can('payments.view'))) {
        Response::forbidden();
    }
    $me    = (int) ($admin['id'] ?? 0);
    $ready = AlertBus::on() && Settings::getBool('alert_push_on', true) && WebPush::enabled();

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET') {
        $out = ['enabled' => $ready, 'publicKey' => $ready ? WebPush::publicKey() : ''];
        if (!empty($_GET['setup'])) {
            /* ops2: the setup page's step-5 poll, admin-ring.js's once-per-tab check, the board's poll */
            if (!Security::rateLimit('alert_push_get', 'admin:' . $me, 120, 60)) {
                Response::error('धेरै पटक सोधियो, एकछिन पर्खनुहोस् · Too many requests.', 429);
            }
            $for   = (int) ($_GET['for'] ?? 0);
            $alert = (int) ($_GET['alert'] ?? 0);
            if ($for > 0 && $for !== $me) {
                if (!StaffPhoneSetup::mayManage()) {
                    Response::forbidden('अरूको फोन अफिसले मात्र हेर्छ · Only the office can see a colleague\'s phone.');
                }
                $row = StaffPhoneSetup::staffRow($for);
                if ($row === null || !StaffPhoneSetup::eligible($row)) {
                    Response::notFound('यो व्यक्ति भेटिएन · That person was not found.');
                }
                $setup = StaffPhoneSetup::status($for);
            } else {
                $for   = $me;
                $setup = StaffPhoneSetup::status($me);
                $setup += ['need' => StaffPhoneSetup::need($admin, null, $setup), 'on' => StaffPhoneSetup::autoOn(), 'say' => StaffPhoneSetup::NUDGE];
            }
            if ($alert > 0) {
                $setup['alert'] = StaffPhoneSetup::alertState($alert, $for);
            }
            $out['setup'] = $setup;
        }
        Response::success($out);
    }

    Security::requireCsrf();
    if (!Security::rateLimit('alert_push', 'admin:' . $me, 20, 60)) {
        Response::error('धेरै पटक थिचियो, एकछिन पर्खनुहोस् · Too many requests.', 429);
    }
    $action = Security::clean((string) Response::field('action', ''), 20);

    if ($action === 'test') {
        /* ops2: a test ring. To myself (phone setup step 5) or - the office only - to one colleague. */
        $for    = (int) Response::field('admin_id', 0);
        $target = $admin;
        if ($for > 0 && $for !== $me) {
            if (!StaffPhoneSetup::mayManage()) {
                Response::forbidden('अरूको फोनमा जाँच घण्टी अफिसले मात्र पठाउँछ · Only the office can ring a colleague\'s phone.');
            }
            $target = StaffPhoneSetup::staffRow($for);
            if ($target === null || !StaffPhoneSetup::eligible($target)) {
                Response::notFound('यो व्यक्ति भेटिएन वा उसलाई घण्टी जाँदैन · That person was not found or gets no rings.');
            }
            if (!Security::rateLimit('alert_push_test_office', 'admin:' . $me, 40, 600)
                || !Security::rateLimit('alert_push_test_to', 'admin:' . $for, 3, 600)) {
                Response::error('धेरै जाँच घण्टी भयो, १० मिनेटपछि फेरि · Too many test rings - try again in 10 minutes.', 429);
            }
        } elseif (!Security::rateLimit('alert_push_test', 'admin:' . $me, 6, 600)) {
            Response::error('धेरै जाँच घण्टी भयो, १० मिनेटपछि फेरि · Too many test rings - try again in 10 minutes.', 429);
        }
        $r = StaffPhoneSetup::sendTest($target, $admin);
        if (!$r['ok']) {
            Response::error($r['detail'], ($r['why'] ?? '') === 'who' ? 422 : 503);
        }
        unset($r['ok']);
        Response::success($r, $r['detail']);
    }

    if ($action === 'setup_skip') {
        $until = StaffPhoneSetup::skip($me);
        Response::success(['skipUntil' => $until], '७ दिनसम्म आफैँ खुल्दैन · It will not open by itself for 7 days.');
    }

    if ($action === 'unsubscribe') {
        $ep      = trim((string) Response::field('endpoint', ''));
        $stopped = $ep !== '' && AlertBus::pushOptOut($ep, $me);
        if ($stopped) {
            Logger::audit('alerts.push_off', 'admin', (string) $me);
        }
        Response::success(['stopped' => $stopped], 'यो फोनमा घण्टी बन्द भयो · This phone will not ring');
    }

    if ($action === 'status') {
        $ep = trim((string) Response::field('endpoint', ''));
        Response::success(['ring' => $ep !== '' && AlertBus::phoneRings($ep, $me)]);
    }

    if ($action === 'subscribe') {
        if (!$ready) {
            Response::error('यो सर्भरमा फोन घण्टी बन्द छ · Phone ring is switched off on this server.', 503);
        }
        $sub = WebPush::normaliseSubscription(Response::field('subscription'));
        if ($sub === null) {
            Response::invalid(['subscription' => 'ब्राउजरले मान्य push subscription पठाएन · The browser did not send a valid push subscription.']);
        }
        /* fx5 (alert_push_host_check, default ON): only a real browser push service (FCM, Mozilla,
           Apple, Windows) - otherwise every ring would make this server POST to a URL the caller chose. */
        if (AlertBus::pushHostCheckOn() && !AlertBus::pushEndpointOk($sub['endpoint'])) {
            Response::invalid(['subscription' => 'यो ब्राउजरको push सेवा चिनिएन · This is not a known browser push service.']);
        }
        /* Only a tap on "Ring on this phone" (ask) switches a handset on. The panel's quiet sync
           (no ask) moves a handset that already rings to whoever is signed in now, and leaves
           every other handset alone - allowing Office chat push never starts the ring. */
        $ask = !empty(Response::field('ask', 0));
        if (!$ask && !AlertBus::phoneRings($sub['endpoint'])) {
            Response::success(['id' => 0, 'ring' => false]);
        }
        $had = AlertBus::phoneRings($sub['endpoint'], $me);
        if (!AlertBus::pushOptIn($sub['endpoint'], $me, $ask)) {       // before the bind: nothing is changed when it cannot ring
            Response::error('फोन घण्टी खोल्न सकिएन · Phone ring could not be switched on (run database/upgrade-2026-11-26-fx1-alertbus.sql).', 503);
        }
        $id = WebPush::subscribe($sub, [
            'admin_id' => $me,
            'lang'     => 'ne',
            'ua'       => Security::userAgent(160),
        ]);
        if (!$had) {                              // only a NEW ringing phone is worth an audit line
            Logger::audit('alerts.push_on', 'admin', (string) $me, null, ['subscription' => $id, 'asked' => $ask]);
        }
        Response::success(['id' => $id, 'ring' => true], 'यो फोनमा घण्टी बज्छ · This phone will ring');
    }

    Response::invalid(['action' => 'थाहा नभएको काम · Unknown action.']);
} catch (Throwable $e) {
    Response::serverError($e);
}
