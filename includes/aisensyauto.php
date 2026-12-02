<?php
/**
 * =====================================================================
 *  AiSensyAuto — AiSensy switches itself on and off (29 Nov 2026).
 *
 *  Owner: "ma kinchhu, setup ta gardeu ... sab automatic". The owner buys
 *  the AiSensy plan; nobody has to open a page afterwards.
 *
 *  Every run of cron/whatsapp-retry.php (15 min) calls tick(). At most
 *  every aisensy_auto_minutes (default 30) it asks AiSensy for the project
 *  (a GET, free). Today AiSensy answers 400 "No active plan on the
 *  assistant!"; once the plan is bought it answers 200.
 *
 *    plan becomes ACTIVE  and the switches are still where 18 Nov parked
 *                         them (wa_policy meta_only + aisensy_mode off):
 *                         -> wa_policy meta_first, aisensy_mode fallback,
 *                            wa_auto_cheapest_on 1 (WaRoute::cheaper picks
 *                            per ticket), audited, one office bell.
 *    plan STOPS again     and it was this class that switched it on:
 *                         -> the old values back, audited, one bell.
 *    the office chose something by hand -> never touched.
 *
 *  Switch: aisensy_auto_on (default 1). State: setting aisensy_auto_state
 *  (JSON). Never throws, never sends a message, never prints the key.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class AiSensyAuto
{
    public const STATE_KEY = 'aisensy_auto_state';

    /** Tests replace the probe: fn(): array{http:int, response:mixed} */
    public static $probeHook = null;

    /** @return array{active: bool, by_auto: bool, prev_policy: string, prev_mode: string, at: int, probe_at: int, why: string, tpl: list<string>} */
    public static function state(): array
    {
        $d = json_decode(Settings::getString(self::STATE_KEY, ''), true);
        $d = is_array($d) ? $d : [];
        return [
            'active'      => !empty($d['active']),
            'by_auto'     => !empty($d['by_auto']),
            'prev_policy' => (string) ($d['prev_policy'] ?? 'meta_only'),
            'prev_mode'   => (string) ($d['prev_mode'] ?? 'off'),
            'at'          => (int) ($d['at'] ?? 0),
            'probe_at'    => (int) ($d['probe_at'] ?? 0),
            'why'         => (string) ($d['why'] ?? ''),
            'tpl'         => array_values(array_map('strval', (array) ($d['tpl'] ?? []))),
        ];
    }

    private static function save(array $s): void
    {
        Settings::set(self::STATE_KEY, (string) json_encode($s, JSON_UNESCAPED_UNICODE), 'string', 'whatsapp');
    }

    /** Is the AiSensy plan active right now? @return array{active: bool, why: string} */
    public static function probe(): array
    {
        try {
            if (self::$probeHook !== null) {
                $p = (self::$probeHook)();
            } else {
                if (!class_exists('AiSensyAPI')) {
                    require_once ROOT_PATH . '/whatsapp/aisensy.php';
                }
                if (!AiSensyAPI::enabled()) {
                    return ['active' => false, 'why' => 'no AiSensy key'];
                }
                $p = AiSensyAPI::projectInfo();
            }
            $http = (int) ($p['http'] ?? 0);
            $r    = $p['response'] ?? null;
            $msg  = is_array($r) ? (string) ($r['message'] ?? ($r['name'] ?? '')) : mb_substr((string) $r, 0, 120);
            if ($http === 200 && !(is_array($r) && str_starts_with((string) ($r['name'] ?? ''), 'ERR'))) {
                return ['active' => true, 'why' => 'AiSensy project answered 200'];
            }
            return ['active' => false, 'why' => 'AiSensy ' . $http . ($msg !== '' ? ': ' . mb_substr($msg, 0, 100) : '')];
        } catch (Throwable $e) {
            return ['active' => false, 'why' => 'probe failed: ' . $e->getMessage()];
        }
    }

    /**
     * One check (cron). @return array{changed: string, active: bool, why: string}
     *   changed: '' | 'on' | 'off' | 'manual' (active, but the office set things by hand)
     */
    public static function tick(bool $force = false): array
    {
        $out = ['changed' => '', 'active' => false, 'why' => ''];
        try {
            if (!Settings::getBool('aisensy_auto_on', true)) {
                $out['why'] = 'aisensy_auto_on is off';
                return $out;
            }
            $s = self::state();
            $every = max(5, Settings::getInt('aisensy_auto_minutes', 30)) * 60;
            if (!$force && $s['probe_at'] > time() - $every) {
                $out['active'] = $s['active'];
                $out['why'] = 'checked recently';
                return $out;
            }
            $p = self::probe();
            $out['active'] = $p['active'];
            $out['why']    = $p['why'];
            $s['probe_at'] = time();
            $s['why']      = $p['why'];
            require_once __DIR__ . '/waroute.php';
            $policy = WaRoute::policy();
            if (!class_exists('AiSensyAPI')) {
                require_once ROOT_PATH . '/whatsapp/aisensy.php';
            }
            $mode = AiSensyAPI::mode();

            if ($p['active'] && !$s['active']) {
                $s['active'] = true;
                $s['at'] = time();
                if ($policy === WaRoute::META_ONLY && $mode === 'off') {
                    $s['by_auto'] = true;
                    $s['prev_policy'] = $policy;
                    $s['prev_mode'] = $mode;
                    Settings::set('wa_policy', WaRoute::META_FIRST, 'string', 'whatsapp');
                    Settings::set('aisensy_mode', 'fallback', 'string', 'whatsapp');
                    Settings::set('wa_auto_cheapest_on', '1', 'bool', 'whatsapp');
                    self::audit('aisensy.auto_on', ['wa_policy' => $policy, 'aisensy_mode' => $mode],
                        ['wa_policy' => WaRoute::META_FIRST, 'aisensy_mode' => 'fallback', 'wa_auto_cheapest_on' => 1], $p['why']);
                    $tpl = self::ticketTemplates();
                    $s['tpl'] = $tpl;
                    /* qa1 (30 Nov 2026): tickets parked while only Meta was on (131070 / 131042 / 132001)
                       get ONE more try - the next retry run sends each upcoming one through AiSensy. */
                    $released = false;
                    try {
                        require_once __DIR__ . '/wahealth.php';
                        WaHealth::markReleased();
                        $released = true;
                    } catch (Throwable $e) {
                        Logger::warning('AiSensyAuto: parked tickets not released: ' . $e->getMessage(), [], 'whatsapp');
                    }
                    self::bell('✅ AiSensy सक्रिय भयो — दुवै बाटो खुले',
                        'AiSensy plan active: WhatsApp now uses Meta first and AiSensy as the backup; each paid ticket goes on the cheaper working one. '
                        . ($released ? 'रोकिएका (parked) टिकट अर्को retry (१५ मिनेट) मा AiSensy बाट एकपटक फेरि जान्छन्। ' : '')
                        . ($tpl !== []
                            ? 'AiSensy टिकट template तयार: ' . implode(', ', $tpl) . '।'
                            : '⚠️ AiSensy मा टिकट template (shg_ticket_image / shg_ticket_confirmed) APPROVED देखिएन — AiSensy dashboard → Templates मा sync / approve गर्नुहोस्।'),
                        null);
                    $out['changed'] = 'on';
                } else {
                    $s['by_auto'] = false;
                    $out['changed'] = 'manual';
                }
            } elseif (!$p['active'] && $s['active']) {
                $s['active'] = false;
                $s['at'] = time();
                /* Only while the switches are still what this class set - a later hand change wins. */
                if ($s['by_auto'] && $policy === WaRoute::META_FIRST && $mode === 'fallback') {
                    Settings::set('wa_policy', $s['prev_policy'] !== '' ? $s['prev_policy'] : WaRoute::META_ONLY, 'string', 'whatsapp');
                    Settings::set('aisensy_mode', $s['prev_mode'] !== '' ? $s['prev_mode'] : 'off', 'string', 'whatsapp');
                    self::audit('aisensy.auto_off', ['wa_policy' => $policy, 'aisensy_mode' => $mode],
                        ['wa_policy' => $s['prev_policy'], 'aisensy_mode' => $s['prev_mode']], $p['why']);
                    self::bell('⚠️ AiSensy बन्द भयो — Meta मात्र',
                        'AiSensy stopped (' . $p['why'] . '). WhatsApp went back to the Meta number only. Renew the AiSensy plan and it switches on again by itself.',
                        null);
                    $s['by_auto'] = false;
                    $out['changed'] = 'off';
                }
            }
            self::save($s);
            Settings::flush();
            /* 1 Dec 2026 (otp3): with the plan active, the login-code template looks after itself
               (an APPROVED authentication template is picked up; none -> asked for once a day). */
            if ($p['active']) {
                try {
                    require_once __DIR__ . '/otpservice.php';
                    OtpService::autoTemplate();
                } catch (Throwable $e) {
                }
            }
        } catch (Throwable $e) {
            $out['why'] = 'tick failed: ' . $e->getMessage();
            try { Logger::warning('AiSensyAuto tick failed: ' . $e->getMessage(), [], 'whatsapp'); } catch (Throwable $ignored) {}
        }
        return $out;
    }

    /** Tests replace the template list: fn(): list<array{name: string, status: string}> */
    public static $templatesHook = null;

    /**
     * The AiSensy ticket templates that are APPROVED right now (the same WABA as
     * the Meta number, so Meta's approved shg_ticket_image shows up here too).
     * @return list<string>
     */
    public static function ticketTemplates(): array
    {
        try {
            if (self::$templatesHook !== null) {
                $list = (self::$templatesHook)();
            } else {
                if (!class_exists('AiSensyAPI')) {
                    require_once ROOT_PATH . '/whatsapp/aisensy.php';
                }
                $list = AiSensyAPI::templates();
                if (AiSensyAPI::campaignKey()) {
                    // aiscamp1: a campaign key cannot list templates; a template with an API campaign is sendable
                    foreach (['shg_ticket_image', 'shg_ticket_confirmed'] as $n) {
                        if (AiSensyAPI::campaignFor($n) !== '') {
                            $list[] = ['name' => $n, 'status' => 'APPROVED'];
                        }
                    }
                }
            }
            $want = array_unique([
                Settings::getString('aisensy_tpl_ticket_image', '') ?: 'shg_ticket_image',
                Settings::getString('aisensy_tpl_ticket', '') ?: 'shg_ticket_confirmed',
            ]);
            $ok = [];
            foreach ((array) $list as $t) {
                if (in_array((string) ($t['name'] ?? ''), $want, true) && strtoupper((string) ($t['status'] ?? '')) === 'APPROVED') {
                    $ok[] = (string) $t['name'];
                }
            }
            return array_values(array_unique($ok));
        } catch (Throwable $e) {
            return [];
        }
    }

    private static function audit(string $action, array $before, array $after, string $why): void
    {
        try {
            Logger::audit($action, 'settings', 'whatsapp', $before, $after, 'AiSensyAuto: ' . $why);
        } catch (Throwable $ignored) {
        }
    }

    private static function bell(string $title, string $body, ?string $key): void
    {
        try {
            require_once __DIR__ . '/adminalerts.php';
            AdminAlerts::push('whatsapp', $title, $body, '/admin/wa-manager.php', '💬', $key);
        } catch (Throwable $ignored) {
        }
    }
}
