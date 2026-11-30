<?php
/**
 * =====================================================================
 *  includes/upilinkcheck.php — the UPI link check (pg3-00, 30 Nov 2026).
 *
 *  Live data, 1 Oct - 30 Nov 2026: 13 online UPI attempts, 0 paid. The first
 *  suspect is the link itself: upiLink() sends pa, pn, am, cu, tn only, and it
 *  was never tried at a real fare (₹1,800 minimum, ₹3,400 average). The owner's
 *  step O0 settles it: pay ₹1,800 and ₹3,400 through today's link from GPay,
 *  PhonePe, Paytm and BHIM into the company's own eazypay account, and read the
 *  ICICI-issued eazypay QR with any QR reader.
 *
 *  This class is what admin/pay-linkcheck.php needs for that:
 *    · the parameter diff between today's link and the bank QR's text
 *      (pa, pn, am, cu, tn, mc, tr, mode, sign, then any other);
 *    · what the bank QR allows: a SIGNED QR (sign=...) cannot take an amount,
 *      so "switch to the bank fields" is impossible - keep today's link or wait
 *      for ICICI production (O2);
 *    · the O0 results grid (4 apps x ₹1,800 / ₹3,400: opened / warning / limit /
 *      refused, the payee name seen, the PNR in the alert mail) and the
 *      decision, kept in settings and audited;
 *    · the guarded switch upi_link_bankqr_on (default OFF).
 *
 *  Nothing here changes what a customer sees while the switch is off.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class UpiLinkCheck
{
    public const APPS = ['gpay' => 'Google Pay', 'phonepe' => 'PhonePe', 'paytm' => 'Paytm', 'bhim' => 'BHIM'];

    public const AMOUNTS = [1800, 3400];

    /** What the app did with the link. */
    public const OUTCOMES = [
        ''        => '—',
        'opened'  => 'खुल्यो, तिर्यो · opened, paid',
        'warning' => 'चेतावनी देखायो · warning shown',
        'limit'   => 'सीमा नाघ्यो · limit',
        'refused' => 'मानेन · refused',
    ];

    /** Did the eazypay alert mail show the PNR in the remarks? */
    public const MAIL = ['' => '—', 'yes' => 'छ · yes', 'no' => 'छैन · no'];

    public const DECISIONS = [
        'keep'   => 'आजकै लिंक राख्ने · keep today\'s link',
        'switch' => 'बैंकको फिल्डमा सार्ने · switch to the bank fields',
        'wait'   => 'ICICI production (O2) पर्खने · wait for ICICI production',
    ];

    /** The parameters every diff shows first, in this order. */
    public const PARAMS = ['pa', 'pn', 'am', 'cu', 'tn', 'mc', 'tr', 'mode', 'sign'];

    public const GRID_KEY     = 'pay3_linkcheck_o0';
    public const DECISION_KEY = 'pay3_linkcheck_decision';

    /** The company's UPI id and payee name, as every pay page reads them. */
    public static function payee(): array
    {
        return [
            'vpa'  => trim(Settings::getString('upi_id', '')),
            'name' => Settings::getString('upi_name', APP_NAME),
        ];
    }

    public static function template(): string
    {
        return trim(Settings::getString('upi_bankqr_template', ''));
    }

    public static function switchOn(): bool
    {
        return Settings::getBool('upi_link_bankqr_on', false);
    }

    /**
     * A pasted QR text, cleaned: one line, no surrounding space, at most 1000 characters.
     * '' = clear it. null = not a upi://pay link.
     */
    public static function cleanTemplate(string $in): ?string
    {
        $t = trim(str_replace(["\r", "\n", "\t"], '', $in));
        if ($t === '') {
            return '';
        }
        if (strlen($t) > 1000 || upiQueryParts($t) === null) {
            return null;
        }
        return $t;
    }

    /**
     * What the saved bank QR allows.
     *
     * @return array{present: bool, ok: bool, signed: bool, pa: string, paMatches: bool, problems: list<string>}
     */
    public static function templateInfo(?string $template = null, ?string $vpa = null): array
    {
        $template ??= self::template();
        $vpa      ??= self::payee()['vpa'];
        $out = ['present' => $template !== '', 'ok' => false, 'signed' => false, 'pa' => '', 'paMatches' => false, 'problems' => []];
        if ($template === '') {
            return $out;
        }
        $parts = upiQueryParts($template);
        if ($parts === null) {
            $out['problems'][] = 'upi://pay? बाट सुरु हुँदैन · not a upi://pay link';
            return $out;
        }
        foreach ($parts as $p) {
            if ($p['key'] === 'sign') {
                $out['signed'] = true;
            }
            if ($p['key'] === 'pa') {
                $out['pa'] = trim($p['value']);
            }
        }
        if ($out['pa'] === '') {
            $out['problems'][] = 'pa (UPI ID) छैन · no pa';
        } else {
            $out['paMatches'] = strcasecmp($out['pa'], $vpa) === 0;
            if (!$out['paMatches']) {
                $out['problems'][] = 'बैंक QR को pa (' . $out['pa'] . ') Settings को upi_id (' . $vpa . ') भन्दा फरक · the QR pays another UPI id';
            }
        }
        $out['ok'] = $out['pa'] !== '' && $out['paMatches'] && !$out['signed'];
        return $out;
    }

    /**
     * Side-by-side parameters of two upi://pay links: PARAMS first, then every other key
     * either one carries, in the order first seen.
     *
     * @return list<array{key: string, a: ?string, aRaw: ?string, b: ?string, bRaw: ?string, state: string}>
     *         state: same | encoding (the same value written differently: "S+Hari" / "S%20Hari", "%40" / "@")
     *                | differ | only_a | only_b | none
     */
    public static function diff(string $a, string $b): array
    {
        $pa = self::byKey(upiQueryParts($a) ?? []);
        $pb = self::byKey(upiQueryParts($b) ?? []);
        $keys = self::PARAMS;
        foreach (array_merge(array_keys($pa), array_keys($pb)) as $k) {
            if (!in_array($k, $keys, true)) {
                $keys[] = $k;
            }
        }
        $rows = [];
        foreach ($keys as $k) {
            $x = $pa[$k] ?? null;
            $y = $pb[$k] ?? null;
            if ($x === null && $y === null) {
                $state = 'none';
            } elseif ($x === null) {
                $state = 'only_b';
            } elseif ($y === null) {
                $state = 'only_a';
            } else {
                $state = $x['raw'] === $y['raw'] ? 'same' : ($x['value'] === $y['value'] ? 'encoding' : 'differ');
            }
            $rows[] = ['key' => $k, 'a' => $x['value'] ?? null, 'aRaw' => $x['raw'] ?? null,
                       'b' => $y['value'] ?? null, 'bRaw' => $y['raw'] ?? null, 'state' => $state];
        }
        return $rows;
    }

    /** @param list<array{key: string, rawKey: string, raw: string, value: string}> $parts */
    private static function byKey(array $parts): array
    {
        $out = [];
        foreach ($parts as $p) {
            if (!isset($out[$p['key']])) {
                $out[$p['key']] = $p;
            }
        }
        return $out;
    }

    /**
     * The O0 grid as saved, every cell filled in.
     *
     * @return array{cells: array<string, array<int, array{out: string, payee: string, mail: string}>>, by: int, at: string}
     */
    public static function grid(): array
    {
        $saved = Settings::getArray(self::GRID_KEY, []);
        $cells = [];
        foreach (self::APPS as $app => $label) {
            foreach (self::AMOUNTS as $amt) {
                $c = $saved['cells'][$app][(string) $amt] ?? $saved['cells'][$app][$amt] ?? [];
                $c = is_array($c) ? $c : [];
                $cells[$app][$amt] = [
                    'out'   => isset(self::OUTCOMES[(string) ($c['out'] ?? '')]) ? (string) ($c['out'] ?? '') : '',
                    'payee' => is_string($c['payee'] ?? null) ? $c['payee'] : '',
                    'mail'  => isset(self::MAIL[(string) ($c['mail'] ?? '')]) ? (string) ($c['mail'] ?? '') : '',
                ];
            }
        }
        return ['cells' => $cells, 'by' => (int) ($saved['by'] ?? 0), 'at' => (string) ($saved['at'] ?? '')];
    }

    /**
     * Save the grid from the form ($in[app][amount] = {out, payee, mail}). The payee name is kept
     * character for character (only trimmed and capped at 80) - "S+Hari+Global" vs "S Hari Global"
     * is exactly what O0 is looking for. Returns the number of cells that changed.
     */
    public static function saveGrid(array $in, int $adminId): int
    {
        $old  = self::grid();
        $new  = [];
        $diff = 0;
        foreach (self::APPS as $app => $label) {
            foreach (self::AMOUNTS as $amt) {
                $c   = is_array($in[$app][$amt] ?? null) ? $in[$app][$amt] : (is_array($in[$app][(string) $amt] ?? null) ? $in[$app][(string) $amt] : []);
                $out   = is_string($c['out'] ?? null) ? $c['out'] : '';
                $mail  = is_string($c['mail'] ?? null) ? $c['mail'] : '';
                $payee = trim(str_replace(["\r", "\n", "\t"], ' ', is_string($c['payee'] ?? null) ? $c['payee'] : ''));
                $cell = [
                    'out'   => isset(self::OUTCOMES[$out]) ? $out : '',
                    'payee' => mb_substr($payee, 0, 80),
                    'mail'  => isset(self::MAIL[$mail]) ? $mail : '',
                ];
                if ($cell !== $old['cells'][$app][$amt]) {
                    $diff++;
                }
                $new[$app][(string) $amt] = $cell;
            }
        }
        if ($diff > 0) {
            Settings::set(self::GRID_KEY, ['cells' => $new, 'by' => $adminId, 'at' => date('Y-m-d H:i:s')], 'json', 'payments');
            Settings::flush();
            Logger::audit('paylinkcheck.o0', 'settings', self::GRID_KEY, ['cells' => $old['cells']], ['cells' => $new], 'UPI link check: O0 results grid saved (' . $diff . ' cells changed)');
        }
        return $diff;
    }

    /** How many of the 8 cells are filled, and how many say "opened, paid". */
    public static function gridProgress(?array $grid = null): array
    {
        $grid ??= self::grid();
        $filled = 0;
        $paid   = 0;
        foreach ($grid['cells'] as $row) {
            foreach ($row as $c) {
                if ($c['out'] !== '') {
                    $filled++;
                }
                if ($c['out'] === 'opened') {
                    $paid++;
                }
            }
        }
        return ['filled' => $filled, 'paid' => $paid, 'of' => count(self::APPS) * count(self::AMOUNTS)];
    }

    /** @return array{choice: string, note: string, by: int, at: string} */
    public static function decision(): array
    {
        $d = Settings::getArray(self::DECISION_KEY, []);
        $c = (string) ($d['choice'] ?? '');
        return [
            'choice' => isset(self::DECISIONS[$c]) ? $c : '',
            'note'   => is_string($d['note'] ?? null) ? $d['note'] : '',
            'by'     => (int) ($d['by'] ?? 0),
            'at'     => (string) ($d['at'] ?? ''),
        ];
    }

    /**
     * Write the decision down. "switch" is refused while the bank QR cannot be used (missing,
     * signed, another UPI id). Returns '' or the reason it was refused.
     */
    public static function saveDecision(string $choice, string $note, int $adminId): string
    {
        if (!isset(self::DECISIONS[$choice])) {
            return 'Choose keep, switch or wait.';
        }
        if ($choice === 'switch') {
            $info = self::templateInfo();
            if (!$info['ok']) {
                return $info['signed']
                    ? 'बैंक QR मा sign छ — रकम थप्दा हस्ताक्षर बिग्रन्छ; switch हुँदैन · the bank QR is signed: switching is not possible'
                    : 'पहिले बैंक QR को text (unsigned, उही UPI id) टाँस्नुहोस् · paste the bank QR text (unsigned, same UPI id) first';
            }
        }
        $old  = self::decision();
        $note = mb_substr(trim(str_replace(["\r", "\n", "\t"], ' ', $note)), 0, 300);
        Settings::set(self::DECISION_KEY, ['choice' => $choice, 'note' => $note, 'by' => $adminId, 'at' => date('Y-m-d H:i:s')], 'json', 'payments');
        Settings::flush();
        Logger::audit('paylinkcheck.decision', 'settings', self::DECISION_KEY, ['choice' => $old['choice']], ['choice' => $choice, 'note' => $note], 'UPI link check decision: ' . $choice);
        return '';
    }

    /** Save (or clear) the bank QR text. Returns '' or why it was refused. */
    public static function saveTemplate(string $in): string
    {
        $t = self::cleanTemplate($in);
        if ($t === null) {
            return 'यो upi://pay? लिंक होइन (1000 अक्षरभित्र) · not a upi://pay link (max 1000 characters)';
        }
        $old = self::template();
        if ($t === $old) {
            return '';
        }
        Settings::set('upi_bankqr_template', $t, 'string', 'payments');
        Settings::flush();
        $info = self::templateInfo($t);
        Logger::audit('paylinkcheck.template', 'settings', 'upi_bankqr_template', ['set' => $old !== ''], ['set' => $t !== '', 'signed' => $info['signed'], 'pa_matches' => $info['paMatches']],
            $t === '' ? 'UPI link check: bank QR text cleared' : 'UPI link check: bank QR text saved');
        if ($t === '' && self::switchOn()) {
            self::setSwitch(false, false, 0);   // nothing to copy any more
        }
        return '';
    }

    /**
     * Turn the bank-field link on or off. ON needs: a usable bank QR (unsigned, same UPI id),
     * the decision "switch", and the tick "the bank-field link paid ₹1,800 and ₹3,400 in all
     * 4 apps". OFF always works. Returns '' or why it was refused.
     */
    public static function setSwitch(bool $on, bool $tested, int $adminId): string
    {
        if ($on) {
            if (!self::templateInfo()['ok']) {
                return 'बैंक QR प्रयोग गर्न मिल्दैन (छैन / sign छ / अर्को UPI id) · the bank QR cannot be used';
            }
            if (self::decision()['choice'] !== 'switch') {
                return 'पहिले निर्णय "switch" लेख्नुहोस् · write the decision "switch" first';
            }
            if (!$tested) {
                return '"₹1,800 र ₹3,400 चारै app मा तिर्यो" मा tick लगाउनुहोस् · tick the real-fare test';
            }
        }
        $was = self::switchOn();
        if ($was === $on) {
            return '';
        }
        Settings::set('upi_link_bankqr_on', $on, 'bool', 'payments');
        Settings::flush();
        Logger::audit('paylinkcheck.switch', 'settings', 'upi_link_bankqr_on', ['upi_link_bankqr_on' => $was], ['upi_link_bankqr_on' => $on],
            $on ? 'UPI link now copies the ICICI eazypay QR fields (real-fare test ticked)' : 'UPI link back to the ordinary link');
        return '';
    }
}
