<?php
/**
 * =====================================================================
 *  /api/promo-prefs.php — offer-message choices, separate from trip
 *  alerts (wc1 MK4, 2 Dec 2026).
 *
 *  POST action=status {endpoint?}                       → { push, wa, voice, signedIn }
 *  POST action=set {endpoint?, push?, wa?, voice?, lang?} → the same, after saving
 *
 *    push  yes/no to OFFER pushes for this browser's push endpoint. The
 *          endpoint must already be in push_subscriptions (the trip-alert
 *          store); the choice lives in promo_push_optin, so a trip-alert
 *          subscription is never used for offers without this yes.
 *    wa    'on' | 'off' | 'stop' | 'signin'. Needs the WhatsApp-code session.
 *          yes → CustomerDirectory::optIn(phone, 'app'); no → Campaigns::optOut
 *          with reason 'app-prefs'. A WhatsApp STOP always wins: the app
 *          only ever lifts its OWN 'app-prefs' opt-out, and never writes
 *          over another reason ('stop' tells the person to write START OFFERS).
 *    voice recorded only (voice_ok); nothing reads it for marketing today.
 *
 *  Endpoints travel in the POST body, never in a URL. CSRF + rate limit.
 *  promo_prefs_on = 0 → { on:false }, nothing written.
 * =====================================================================
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/customerprofile.php';
require_once INCLUDE_PATH . '/campaigns.php';

const PP_APP_REASON = 'app-prefs';

try {
    if (!Settings::getBool('promo_prefs_on', false)) {
        Response::success(['on' => false]);
    }
    Security::requirePost();
    Security::requireRateLimit('promo_prefs', Security::clientIp(), 30, 300);
    Security::requireCsrf();
    $action = Security::clean((string) Response::field('action', 'status'), 10);

    /* The WhatsApp-code phone, or '' (a name + mobile session is not proof). */
    $u = Auth::user();
    $uid = $u !== null ? (int) ($u['id'] ?? 0) : 0;
    $phone = '';
    if ($uid > 0 && CustomerProfile::verifiedUserId() === $uid) {
        $d = substr(preg_replace('/\D/', '', (string) ($u['phone'] ?? '')) ?? '', -10);
        $phone = strlen($d) === 10 ? $d : '';
    }
    $endpoint = trim((string) Response::field('endpoint', ''));
    $hash = $endpoint !== '' && strlen($endpoint) <= 2048 ? sha1($endpoint) : '';
    $subOk = $hash !== '' && Database::exists(
        'SELECT 1 FROM push_subscriptions WHERE endpoint_hash = :h AND is_active = 1', ['h' => $hash]);
    $lang = Security::clean((string) Response::field('lang', 'ne'), 2);
    $lang = in_array($lang, ['ne', 'hi', 'en'], true) ? $lang : 'ne';

    $upsert = static function (string $h, string $ph, string $lg, string $col, int|string $val): void {
        Database::run(
            'INSERT INTO promo_push_optin (endpoint_hash, phone10, lang, ' . ($col === 'state' ? 'state' : 'voice_ok') . ', source)
                  VALUES (:h, :p, :l, :v, \'app\')
             ON DUPLICATE KEY UPDATE ' . ($col === 'state' ? 'state' : 'voice_ok') . ' = VALUES(' . ($col === 'state' ? 'state' : 'voice_ok') . '),
                  lang = VALUES(lang), phone10 = COALESCE(VALUES(phone10), phone10)',
            ['h' => $h, 'p' => $ph !== '' ? $ph : null, 'l' => $lg, 'v' => $val]
        );
    };

    /* WhatsApp book state for this phone: on | off | stop (said STOP on WhatsApp / office block). */
    $waState = static function (string $ph): string {
        if ($ph === '') {
            return 'signin';
        }
        $out = Database::fetch('SELECT reason FROM mk_optout WHERE phone = :p', ['p' => $ph]);
        $waOut = false;
        $waIn = false;
        try {
            $waOut = Database::exists("SELECT 1 FROM wa_marketing_consents WHERE state = 'opted_out' AND RIGHT(phone, 10) = :p", ['p' => $ph]);
            $waIn  = Database::exists("SELECT 1 FROM wa_marketing_consents WHERE state = 'opted_in' AND RIGHT(phone, 10) = :p", ['p' => $ph]);
        } catch (Throwable $ignored) {
        }
        if ($waOut || ($out !== null && (string) $out['reason'] !== PP_APP_REASON)) {
            return 'stop';
        }
        if ($out !== null) {
            return 'off';
        }
        return ($waIn || Database::exists('SELECT 1 FROM mk_optin WHERE phone = :p', ['p' => $ph])) ? 'on' : 'off';
    };

    /* The card's words in one language: the phone carries no tables. */
    $ui = match ($lang) {
        'hi' => ['🔔 सूचना विकल्प', 'यात्रा सूचना (बस देर, चढ़ने का समय) अलग है — टिकट पेज से चालू होती है। नीचे की ऑफ़र सूचना आपके चुनने तक बंद।', 'ऑफ़र सूचना (push)', 'ऑफ़र WhatsApp पर', 'ऑफ़र बोलकर सुनाएँ', 'इस फ़ोन पर नहीं चलता', 'WhatsApp कोड से साइन इन करें', 'WhatsApp पर START OFFERS लिखें'],
        'en' => ['🔔 Message choices', 'Trip alerts (delay, boarding time) are separate — turned on from the ticket. Offer messages below stay off until you choose.', 'Offer notifications (push)', 'Offers on WhatsApp', 'Read offers aloud', 'Not available on this phone', 'Sign in with the WhatsApp code', 'Write START OFFERS on WhatsApp'],
        default => ['🔔 सूचना छनोट', 'यात्रा सूचना (बस ढिलो, चढ्ने समय) अलग हो — टिकट पेजबाट अन हुन्छ। तलका अफर सूचना तपाईंले नछानेसम्म बन्द।', 'अफर सूचना (push)', 'अफर WhatsApp मा', 'अफर बोलेर सुनाउने', 'यो फोनमा मिल्दैन', 'WhatsApp कोडले साइन इन गर्नुहोस्', 'WhatsApp मा START OFFERS लेख्नुहोस्'],
    };

    $status = static function () use ($hash, $subOk, $phone, $waState, $ui): array {
        $pushRow = $hash !== '' ? Database::fetch('SELECT state, voice_ok FROM promo_push_optin WHERE endpoint_hash = :h', ['h' => $hash]) : null;
        $phRow = $phone !== '' ? Database::fetch('SELECT voice_ok FROM promo_push_optin WHERE endpoint_hash = :h', ['h' => sha1('voice:' . $phone)]) : null;
        return [
            'on'       => true,
            'push'     => $subOk && $pushRow !== null && $pushRow['state'] === 'opted_in',
            'pushSub'  => $subOk,
            'wa'       => $waState($phone),
            'voice'    => ($pushRow !== null && (int) $pushRow['voice_ok'] === 1) || ($phRow !== null && (int) $phRow['voice_ok'] === 1),
            'signedIn' => $phone !== '',
            'ui'       => $ui,
        ];
    };

    if ($action === 'status') {
        Response::success($status());
    }

    if ($action === 'set') {
        $in = Response::input();
        if (array_key_exists('push', $in)) {
            if ($hash === '') {
                Response::invalid(['endpoint' => 'पहिले यो फोनमा सूचना अन गर्नुहोस् · turn on notifications on this phone first']);
            }
            $yes = !empty($in['push']);
            if ($yes && !$subOk) {
                Response::invalid(['endpoint' => 'पहिले यो फोनमा सूचना अन गर्नुहोस् · turn on notifications on this phone first']);
            }
            $upsert($hash, $phone, $lang, 'state', $yes ? 'opted_in' : 'opted_out');
        }
        if (array_key_exists('wa', $in)) {
            if ($phone === '') {
                Response::error('WhatsApp कोडले साइन इन गर्नुहोस् · Sign in with the WhatsApp code first', 401);
            }
            $now = $waState($phone);
            if (!empty($in['wa'])) {
                if ($now !== 'stop') {
                    // Lift only the app's own "no"; a WhatsApp STOP / office block stays.
                    Database::run('DELETE FROM mk_optout WHERE phone = :p AND reason = :r', ['p' => $phone, 'r' => PP_APP_REASON]);
                    CustomerDirectory::optIn($phone, 'app', 0);
                }
            } elseif ($now !== 'stop' && !Database::exists('SELECT 1 FROM mk_optout WHERE phone = :p', ['p' => $phone])) {
                Campaigns::optOut($phone, PP_APP_REASON, 0);
            }
        }
        if (array_key_exists('voice', $in)) {
            $v = !empty($in['voice']) ? 1 : 0;
            if ($subOk) {
                $upsert($hash, $phone, $lang, 'voice', $v);
            } elseif ($phone !== '') {
                $upsert(sha1('voice:' . $phone), $phone, $lang, 'voice', $v);
            } else {
                Response::error('WhatsApp कोडले साइन इन गर्नुहोस् · Sign in with the WhatsApp code first', 401);
            }
        }
        Response::success($status());
    }

    Response::invalid(['action' => 'Unknown action.']);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 400);
} catch (Throwable $e) {
    Response::serverError($e);
}
