<?php
/**
 * =====================================================================
 *  includes/dayaccount.php — the day's money on WHATSAPP, by itself (acct1, owner 1 Dec 2026).
 *
 *  Owner (1 Dec 2026, with his two paper forms): "harek counter ko lagi ... form - digital ni, auto
 *  WhatsApp send ni, AiSensy lai bharpur use garnu, admin / agent / app bich relation connection msg
 *  haru ... daily cash collection ko kura haru lai ekdam milayera".
 *
 *  The forms themselves are cc1 (includes/counterform.php: counter form + HO collection report) and the
 *  day account is ops2 (includes/branchcash.php). This file adds ONLY the messages between the counter,
 *  the agent and the head office, and the cross-check of every typed figure against the system:
 *
 *    onFormSaved()   cc1 counter form saved (new, or its money changed)   -> office numbers: the form's
 *                    figures + "🔎 सिस्टमसँग मिलान" (typed cash / online against the system, like with like -
 *                    systemMatch) + links; the person / counter that filled it: a receipt. A second money
 *                    edit inside 10 minutes is held and its latest figures go from the cron (flushHeld)
 *    onHoMarked()    HO report checked / approved                          -> the preparer; on approve
 *                    every counter of that day (its registered phone) and the office numbers
 *    onSubmitted()   ops2 day account submitted                            -> office + the filer's receipt
 *    onChecked()     ops2 verify / approve / return (with the reason)      -> the filer
 *    cron()          day_acct_remind_time (21:00): a desk / seller that sold today and filed neither a
 *                    form nor a day account -> its staff (with the counter's morning link, no login);
 *                    day_acct_report_time (22:30): the HO collection summary -> the office numbers
 *
 *  Delivery: Notify::whatsapp() - the sender chain in force (AiSensy when the office turns it on, else
 *  the Meta Cloud API; outside a number's 24 h window the approved office template carries GENERIC_OK
 *  purposes: counter_day / staff_note / office_report). Money figures and counts only, never a
 *  passenger's name or number. Receipts go only to REGISTERED phones (the staff profile, the counter's
 *  own row in Locations) - never to a number typed into a form.
 *
 *  Never writes money, a form or a day account. Every hook is called after the write's transaction
 *  and never throws. Switches: day_acct_on (1), day_acct_wa_on (1), day_acct_receipt_on (1),
 *  day_acct_remind_on (1), day_acct_remind_time (21:00), day_acct_report_on (1),
 *  day_acct_report_time (22:30), day_acct_match_tolerance (1 = ₹1).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/branchcash.php';

final class DayAccount
{
    /** Tests replace the sender: fn(string $to, string $text, string $purpose): bool. */
    public static $transport = null;

    /** @var list<array{to:string,purpose:string,ok:bool}> what this request sent (last 4 digits only) */
    public static array $sent = [];

    /** @var list<array{0:string,1:string,2:string}> messages held until the page has answered (PHP-FPM) */
    private static array $queue = [];

    public static function on(): bool
    {
        return Settings::getBool('day_acct_on', true) && Settings::getBool('day_acct_wa_on', true);
    }

    /* =================================================================
     *  Who hears it
     * ================================================================= */

    /**
     * A whole number to send to: 91 / 977 + 10 digits as stored, or a bare 10-digit mobile with its country
     * in front ($cc = 91 / 977). With no country known, a bare number is NEVER guessed when it could be
     * Nepali (96x / 97x / 98x exist in India and Nepal alike - the outbox would put +91 in front and a
     * stranger would get a counter's figures); any other Indian mobile prefix gets 91. '' = not usable.
     */
    public static function intl(string $raw, string $cc = ''): string
    {
        $d = preg_replace('/\D+/', '', $raw) ?? '';
        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        }
        if (strlen($d) === 11 && str_starts_with($d, '0')) {
            $d = substr($d, 1);
        }
        if (strlen($d) === 10) {
            if (preg_match('/^[6-9]\d{9}$/', $d) !== 1 || $d === '0000000000') {
                return '';
            }
            $cc = preg_replace('/\D+/', '', $cc) ?? '';
            if (in_array($cc, ['91', '977'], true)) {
                return $cc . $d;
            }
            return preg_match('/^9[678]/', $d) === 1 ? '' : '91' . $d;
        }
        return preg_match('/^(91[6-9]\d{9}|977[9]\d{9})$/', $d) === 1 ? $d : '';
    }

    /** The registered WhatsApp of a staff member (profile whatsapp, else admins.phone). @return list<string> */
    public static function staffPhones(int $adminId): array
    {
        if ($adminId <= 0) {
            return [];
        }
        try {
            $r = Database::fetch('SELECT a.id, a.phone, ap.whatsapp, ap.country_code, ap.counter_code, ap.id_type FROM admins a
                                    LEFT JOIN admin_profiles ap ON ap.admin_id = a.id
                                   WHERE a.id = :a AND a.is_active = 1', ['a' => $adminId]);
        } catch (Throwable $e) {
            return [];
        }
        if ($r === null) {
            return [];
        }
        /* the country, never guessed: the profile's code, else the account's own whole number (the OTP rule,
           Auth::staffIntl), else the country of the person's desk, else a Nepali citizenship ID */
        $cc = preg_replace('/\D+/', '', (string) ($r['country_code'] ?? '')) ?? '';
        if (!in_array($cc, ['91', '977'], true)) {
            $cc = '';
            try {
                $whole = class_exists('Auth') ? Auth::staffIntl(['id' => (int) $r['id'], 'phone' => (string) ($r['phone'] ?? '')]) : '';
                if ($whole !== '') {
                    $cc = str_starts_with($whole, '977') ? '977' : (str_starts_with($whole, '91') ? '91' : '');
                }
            } catch (Throwable $e) {
                $cc = '';
            }
        }
        if ($cc === '' && trim((string) ($r['counter_code'] ?? '')) !== '') {
            $d = CounterDesk::get((string) $r['counter_code']);
            if ($d !== null) {
                $cc = strtoupper((string) ($d['country'] ?? 'IN')) === 'NP' ? '977' : '91';
            }
        }
        if ($cc === '' && stripos((string) ($r['id_type'] ?? ''), 'citizen') !== false) {
            $cc = '977';
        }
        foreach ([(string) ($r['whatsapp'] ?? ''), (string) ($r['phone'] ?? '')] as $p) {
            $n = self::intl($p, $cc);
            if ($n !== '') {
                return [$n];
            }
        }
        return [];
    }

    /** The counter's own registered number (Locations: whatsapp, else phone). @return list<string> */
    public static function deskPhones(string $deskKey): array
    {
        if ($deskKey === '' || str_starts_with($deskKey, 'AG:')) {
            return str_starts_with($deskKey, 'AG:') ? self::staffPhones((int) substr($deskKey, 3)) : [];
        }
        $d = CounterDesk::get($deskKey);
        if ($d === null) {
            return [];
        }
        $cc = strtoupper((string) ($d['country'] ?? 'IN')) === 'NP' ? '977' : '91';
        foreach ([(string) ($d['whatsapp'] ?? ''), (string) ($d['phone'] ?? '')] as $p) {
            $n = self::intl($p, $cc);
            if ($n !== '') {
                return [$n];
            }
        }
        return [];
    }

    /** Active staff whose profile carries this desk (counter / agent / office people at that window). @return list<int> */
    public static function deskStaff(string $deskKey): array
    {
        if (str_starts_with($deskKey, 'AG:')) {
            return [(int) substr($deskKey, 3)];
        }
        try {
            return array_map('intval', array_column(Database::fetchAll(
                "SELECT a.id FROM admins a JOIN admin_profiles ap ON ap.admin_id = a.id
                  WHERE a.is_active = 1 AND UPPER(COALESCE(ap.counter_code, '')) = :c
                    AND a.role IN ('counter','agent','manager','operations','support','accountant')
                  ORDER BY a.id LIMIT 6", ['c' => strtoupper($deskKey)]), 'id'));
        } catch (Throwable $e) {
            return [];
        }
    }

    /** The office numbers of the counter report (admin, CEO, office_report_numbers, counter_day_report_numbers). @return list<string> */
    public static function officeNumbers(): array
    {
        require_once INCLUDE_PATH . '/officereport.php';
        $out = [];
        foreach (OfficeReport::counterDayNumbers() as $n) {
            $i = self::intl((string) $n);
            if ($i !== '') {
                $out[] = $i;
            }
        }
        return self::minus($out, []);
    }

    /** $a without the people already in $b, one entry per person however the number was written. @return list<string> */
    private static function minus(array $a, array $b): array
    {
        $skip = [];
        foreach ($b as $n) {
            $skip[normalisePhone((string) $n)] = true;
        }
        $out = [];
        foreach ($a as $n) {
            $k = normalisePhone((string) $n);
            if ($k !== '' && !isset($skip[$k])) {
                $skip[$k] = true;
                $out[] = (string) $n;
            }
        }
        return $out;
    }

    /**
     * One message; never throws. On the web (PHP-FPM) it is held until the page has answered the phone -
     * a counter tapping Save never waits on WhatsApp - and sent right after (fastcgi_finish_request);
     * the answer is then true = "on its way". From cron / CLI it goes at once: true only when the sender
     * says it went (a waiting / click-to-chat one is false).
     */
    public static function send(string $to, string $text, string $purpose): bool
    {
        if (self::$transport === null && PHP_SAPI === 'fpm-fcgi' && function_exists('fastcgi_finish_request')) {
            if (self::$queue === []) {
                register_shutdown_function([self::class, 'flush']);
            }
            self::$queue[] = [$to, $text, $purpose];
            self::$sent[] = ['to' => substr($to, -4), 'purpose' => $purpose, 'ok' => true];
            return true;
        }
        return self::deliver($to, $text, $purpose);
    }

    /** The held messages, after the answer has gone (register_shutdown_function). */
    public static function flush(): void
    {
        $q = self::$queue;
        self::$queue = [];
        if ($q === []) {
            return;
        }
        try {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();          // never hold this browser's session lock while sending
            }
            ignore_user_abort(true);
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            @set_time_limit(120);
        } catch (Throwable $e) {
            // send anyway
        }
        foreach ($q as [$to, $text, $purpose]) {
            self::deliver($to, $text, $purpose);
        }
    }

    /**
     * The real send. On the Meta Cloud API (live: whatsapp_driver = cloud_api) a message goes through the
     * OUTBOX, WaSend::fallback(): free with the whole text inside the person's 24 h window, outside it on
     * the approved office template (wa_cloud_tpl_message, "{{1}}: {{2}}" - GENERIC_OK purposes), paced,
     * deduped, and re-sent on the template when a free text later fails with 131047. Notify::whatsapp()
     * would send free text into a closed window, which Meta accepts and then drops - lost without a trace.
     * With AiSensy turned on (whatsapp_driver = aisensy) Notify's AiSensy chain runs (it falls back to the
     * same outbox); with no Cloud API the old Notify route. True = sent or on its way (queued).
     */
    private static function deliver(string $to, string $text, string $purpose): bool
    {
        $state = 'failed';
        try {
            if (self::$transport !== null) {
                $state = (self::$transport)($to, $text, $purpose) === true ? 'sent' : 'failed';
            } else {
                $text = trim((string) preg_replace(['/\t+/u', '/ {4,}/u'], [' ', '   '], $text));   // Meta refuses a tab / 4+ spaces in a template variable
                $viaNotify = Settings::getString('whatsapp_driver', 'click_to_chat') === 'aisensy';
                if (!$viaNotify) {
                    require_once INCLUDE_PATH . '/wasend.php';
                    $r = WaSend::fallback($to, $text, null, $purpose, ['label' => self::label($purpose), 'source' => 'day_account']);
                    $state = (string) ($r['state'] ?? 'failed');
                    $viaNotify = $state === 'skipped';   // outbox off / no Cloud API on this server
                }
                if ($viaNotify) {
                    require_once INCLUDE_PATH . '/notify.php';
                    $state = Notify::whatsapp($to, $text, null, null, [], null, ['purpose' => $purpose]) === true ? 'sent' : 'failed';
                }
            }
        } catch (Throwable $e) {
            Logger::warning('day account WhatsApp not sent: ' . $e->getMessage(), [], 'whatsapp');
            $state = 'failed';
        }
        $ok = in_array($state, ['sent', 'queued'], true);
        self::$sent[] = ['to' => substr($to, -4), 'purpose' => $purpose, 'ok' => $ok, 'state' => $state];
        return $ok;
    }

    /** {{1}} of the office template (60 chars at most). */
    private static function label(string $purpose): string
    {
        return match ($purpose) {
            'counter_day'   => 'काउन्टर हिसाब · Counter account',
            'office_report' => 'HO दैनिक संकलन · HO collection',
            default         => 'S Hari Global',
        };
    }

    /** Send one text to many numbers. @param list<string> $nums @return int how many went */
    private static function sendAll(array $nums, string $text, string $purpose): int
    {
        $n = 0;
        foreach (self::minus($nums, []) as $to) {
            if (self::send($to, $text, $purpose)) {
                $n++;
            }
        }
        return $n;
    }

    /* =================================================================
     *  Words
     * ================================================================= */

    private static function m(float $v, string $cur = 'INR'): string
    {
        return BranchCash::fmt($v, $cur);
    }

    private static function dayLabel(string $day): string
    {
        $bs = BranchCash::bsLabel($day);
        return date('j M Y', (int) strtotime($day)) . ($bs !== '' ? ' (' . $bs . ')' : '');
    }

    /** The verdict words of a variance (ops2 rule). */
    public static function verdictText(?float $v, string $cur): string
    {
        if ($v === null) {
            return '';
        }
        $ver = CounterShift::verdict($v);
        return $ver === 'ok' ? '✅ मिल्यो · matches' : ($ver === 'short' ? '🔴 कम · SHORT ' : '🟠 बढी · MORE ') . ($ver === 'ok' ? '' : self::m(abs($v), $cur));
    }

    /**
     * "Ekdam milayera": what a counter TYPED against what the system knows, like with like. A whole-day
     * sheet (no bus) - with every other whole-day sheet of that desk-day - against the day book
     * (CounterBook: money verified that day); a bus sheet against that run's own sales (CounterForm::
     * busMoney, the auto-fill's source - an advance sale counts on the run, not the day it was paid).
     * A bus sheet is never added to a whole-day one.
     *
     * @return array{text:string, ok:bool, typedCash:float, typedOnline:float, sysCash:float, sysOnline:float}
     */
    public static function systemMatch(string $deskKey, string $day, array $form = []): array
    {
        $none = ['text' => '', 'ok' => true, 'typedCash' => 0.0, 'typedOnline' => 0.0, 'sysCash' => 0.0, 'sysOnline' => 0.0];
        if ($deskKey === '') {
            return $none;
        }
        try {
            require_once INCLUDE_PATH . '/counterbook.php';
            $tol = max(0.0, Settings::getFloat('day_acct_match_tolerance', 1.0));
            require_once __DIR__ . '/counterform.php';
            $inr = CounterForm::currencyOf($deskKey) === 'NPR' ? static fn($v): string => CounterForm::money((float) $v, 'NPR') : 'inr';   // cs1: a Nepal counter in रू
            $bus = trim((string) ($form['bus'] ?? ''));
            if ($bus !== '') {
                /* one bus's sheet: its own cash / online against the same run's sales the auto-fill reads
                   (CounterForm::busMoney - every verified payment on that run's tickets of this desk) */
                $sid = (int) Database::scalar('SELECT COALESCE(schedule_id, 0) FROM counter_forms WHERE id = :i', ['i' => (int) ($form['id'] ?? 0)], 0);
                if ($sid <= 0 || !method_exists('CounterForm', 'busMoney')) {
                    return $none;
                }
                $sys = CounterForm::busMoney($sid, $deskKey);
                $tc  = round((float) ($form['cash'] ?? 0), 2);
                $to  = round((float) ($form['online'] ?? 0), 2);
                $label = '🚌 ' . $bus;
            } else {
                /* the whole-day sheet(s): against the day book (money taken that day) - bus sheets never mixed in */
                $tc = 0.0; $to = 0.0; $n = 0;
                foreach (Database::fetchAll("SELECT cash, online FROM counter_forms WHERE form_date = :d AND desk_key = :k AND bus_code = '' AND deleted_at IS NULL",
                    ['d' => $day, 'k' => $deskKey]) as $f) {
                    $tc += (float) $f['cash'];
                    $to += (float) $f['online'];
                    $n++;
                }
                if ($n === 0) {
                    return $none;
                }
                $L   = CounterBook::line($day, $deskKey);
                $sys = ['cash' => round((float) ($L['cash'] ?? 0), 2), 'online' => round((float) ($L['online'] ?? 0), 2)];
                $label = 'दिनभर · whole day' . ($n > 1 ? ', ' . $n . ' फारम' : '');
            }
            $sc = round((float) $sys['cash'], 2);
            $so = round((float) $sys['online'], 2);
            $dc = round($tc - $sc, 2);
            $do = round($to - $so, 2);
            $ok = abs($dc) <= $tol && abs($do) <= $tol;
            $w  = static fn(float $d): string => abs($d) <= $tol ? '✅' : ($d < 0 ? '🔴 कम ' . $inr(abs($d)) : '🟠 बढी ' . $inr(abs($d)));
            $text = '🔎 सिस्टमसँग मिलान · System check (' . $label . '): नगद फारम ' . $inr($tc) . ' / सिस्टम ' . $inr($sc) . ' ' . $w($dc)
                  . ' · अनलाइन फारम ' . $inr($to) . ' / सिस्टम ' . $inr($so) . ' ' . $w($do);
            return ['text' => $text, 'ok' => $ok, 'typedCash' => round($tc, 2), 'typedOnline' => round($to, 2), 'sysCash' => $sc, 'sysOnline' => $so];
        } catch (Throwable $e) {
            return $none;
        }
    }

    /* =================================================================
     *  cc1 - the counter form and the HO collection report
     * ================================================================= */

    /** The WhatsApp text of one saved counter form. $kind: office | receipt; $update: an edit of a saved form. */
    public static function formText(array $f, string $kind, bool $update = false): string
    {
        $d   = is_array($f['data'] ?? null) ? $f['data'] : [];
        $pay = is_array($d['pay'] ?? null) ? $d['pay'] : [];
        $z   = static fn($v): float => $v === null || $v === '' ? 0.0 : (float) $v;
        $desk = (string) ($f['desk'] ?? '');
        require_once __DIR__ . '/counterform.php';
        $inr  = CounterForm::currencyOf($desk) === 'NPR' ? static fn($v): string => CounterForm::money((float) $v, 'NPR') : 'inr';   // cs1: a Nepal counter in रू
        $l = [];
        $l[] = $kind === 'office'
            ? ($update ? '✏️ *काउन्टर फारम सच्याइयो* · Counter form updated' : '🧾 *दैनिक काउन्टर हिसाब आयो* · Daily counter account received')
            : '✅ *तपाईंको फारम हेड अफिसमा पुग्यो* · Your counter form reached the head office';
        $l[] = '📍 ' . BranchCash::label($desk) . ' · ' . self::dayLabel((string) $f['day']);
        $l[] = '💵 नगद ' . $inr($z($f['cash'] ?? 0)) . ' · 📲 अनलाइन ' . $inr($z($f['online'] ?? 0)) . ' · जम्मा ' . $inr($z($f['cash'] ?? 0) + $z($f['online'] ?? 0));
        $l[] = '💰 आफूसँग बाँकी · Cash left: *' . $inr($z($f['left'] ?? 0)) . '*';
        if ($kind === 'office') {
            $l[] = '📄 ' . appUrl('admin/counter-form.php?id=' . (int) $f['id'] . '&day=' . rawurlencode((string) $f['day']));
            $m = self::systemMatch($desk, (string) $f['day'], $f);
            if ($m['text'] !== '') {
                $l[] = $m['text'];
            }
        }
        $bus = trim((string) ($f['bus'] ?? '') . ' ' . (string) ($d['bus_no'] ?? ''));
        if ($bus !== '') {
            $l[] = '🚌 ' . $bus . (trim((string) ($d['driver'] ?? '')) !== '' ? ' · चालक ' . trim((string) $d['driver']) : '');
        }
        $l[] = '👥 यात्रु ' . (int) ($f['pax'] ?? 0) . ' · खुद भाडा ' . $inr($z($f['net'] ?? 0));
        $l[] = '🏷️ छुट ' . $inr($z($pay['discount'] ?? 0)) . ' · 🧾 खर्च ' . $inr($z($f['expenses'] ?? 0)) . ' · 🏦 हस्तान्तरण ' . $inr($z($f['handover'] ?? 0))
             . (trim((string) ($d['received']['name'] ?? '')) !== '' ? ' (' . trim((string) $d['received']['name']) . ')' : '');
        $l[] = '✍️ ' . trim((string) ($f['filledBy'] ?? '')) . ((string) ($f['via'] ?? '') === 'link' ? ' (बिहानको लिंक · morning link)' : '');
        if ($kind === 'office') {
            $l[] = '🏢 HO: ' . appUrl('admin/counter-ho-report.php?day=' . rawurlencode((string) $f['day']));
        } else {
            $l[] = 'हेड अफिसले जाँचेपछि यहीँ खबर आउँछ। · You will hear here once the office checks it.';
        }
        return implode("\n", array_values(array_filter($l, static fn(string $s): bool => trim($s) !== '')));
    }

    /**
     * CounterForm::save() calls this after a write (never for a resend of the same client_uuid). A new form
     * always goes; an edit goes only when its money changed, at most once in 10 minutes per form.
     *
     * @param array<string,mixed> $form  CounterForm::view() of the saved row
     * @param array<string,mixed> $actor CounterForm actor (admin | link)
     * @param array<string,mixed>|null $before the row before an edit (null = a new form)
     * @return array{office:int, receipt:int, skipped:string}
     */
    public static function onFormSaved(array $form, array $actor, ?array $before = null): array
    {
        $res = ['office' => 0, 'receipt' => 0, 'skipped' => ''];
        if ($form === [] || !self::on() || !Settings::getBool('day_acct_form_wa_on', true)) {
            $res['skipped'] = 'off';
            return $res;
        }
        try {
            $update = $before !== null;
            if ($update) {
                $moved = false;
                foreach (['cash' => 'cash', 'online' => 'online', 'expenses' => 'expenses', 'handover' => 'handover', 'left' => 'cash_left'] as $v => $c) {
                    if (abs((float) ($form[$v] ?? 0) - (float) ($before[$c] ?? 0)) >= 0.01) {
                        $moved = true;
                    }
                }
                if (!$moved) {
                    $res['skipped'] = 'no_money_change';
                    return $res;
                }
                if (!Security::rateLimit('day_acct_form_wa', 'form:' . (int) $form['id'], 1, 600)) {
                    self::holdForm((int) $form['id']);   // the latest figures go from the cron once the form is quiet 10 min
                    $res['skipped'] = 'held';
                    return $res;
                }
            }
            self::releaseForm((int) $form['id']);
            $desk = (string) ($form['desk'] ?? '');
            $mine = ($actor['kind'] ?? '') === 'admin' ? self::staffPhones((int) ($actor['id'] ?? 0)) : self::deskPhones($desk);
            $res['office'] = self::sendAll(self::minus(self::officeNumbers(), $mine), self::formText($form, 'office', $update), 'counter_day');
            if (!$update && Settings::getBool('day_acct_receipt_on', true)) {
                $res['receipt'] = self::sendAll($mine, self::formText($form, 'receipt'), 'staff_note');
            }
        } catch (Throwable $e) {
            Logger::warning('day account form message failed: ' . $e->getMessage(), [], 'whatsapp');
        }
        return $res;
    }

    /** A money edit that came within 10 minutes of the last message: remembered (kv_store), sent by flushHeld(). */
    private static function holdForm(int $id): void
    {
        try {
            Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('day_acct_wa', :k, :v, 'dayaccount')
                           ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue)", ['k' => 'form:' . $id, 'v' => (string) microtime(true)]);
        } catch (Throwable $e) {
            Logger::warning('day account: a held form edit was not remembered: ' . $e->getMessage());
        }
    }

    private static function releaseForm(int $id): void
    {
        try {
            Database::run("DELETE FROM kv_store WHERE kscope = 'day_acct_wa' AND kkey = :k", ['k' => 'form:' . $id]);
        } catch (Throwable $e) {
            // nothing held
        }
    }

    /**
     * Every held form edit that has been quiet for 10 minutes: the office gets the form's CURRENT figures
     * once (cron, every 15 min). A form deleted meanwhile is dropped. @return int forms sent
     */
    public static function flushHeld(): int
    {
        $n = 0;
        try {
            require_once INCLUDE_PATH . '/counterform.php';
            $rows = Database::fetchAll("SELECT kkey FROM kv_store WHERE kscope = 'day_acct_wa' AND kkey LIKE 'form:%'
                                         AND updated_at <= (NOW() - INTERVAL 10 MINUTE) ORDER BY id LIMIT 30");
            foreach ($rows as $r) {
                $id = (int) substr((string) $r['kkey'], 5);
                self::releaseForm($id);
                $row = $id > 0 ? CounterForm::get($id) : null;
                if ($row === null) {
                    continue;
                }
                $view = CounterForm::view($row);
                if (self::sendAll(self::officeNumbers(), self::formText($view, 'office', true), 'counter_day') > 0) {
                    $n++;
                }
            }
        } catch (Throwable $e) {
            Logger::warning('day account: held form edits not sent: ' . $e->getMessage());
        }
        return $n;
    }

    /** The WhatsApp summary of an HO report state (CounterForm::hoState). */
    public static function hoText(array $st, string $head = ''): string
    {
        $data = is_array($st['data'] ?? null) ? $st['data'] : [];
        $sum  = is_array($data['sum'] ?? null) ? $data['sum'] : [];
        $z    = static fn($v): float => $v === null || $v === '' ? 0.0 : (float) $v;
        $day  = (string) ($st['day'] ?? ($data['date'] ?? todayISO()));
        $l = [$head !== '' ? $head : '🏢 *हेड अफिस - दैनिक संकलन विवरण* · HO daily collection'];
        $l[] = '📅 ' . self::dayLabel($day) . ((string) ($st['bus'] ?? '') !== '' ? ' · 🚌 ' . $st['bus'] : '') . ' · ' . (string) ($st['statusNe'] ?? '');
        $l[] = '💵 कुल नगद ' . inr($z($sum['cash'] ?? 0)) . ' + 📲 अनलाइन ' . inr($z($sum['online'] ?? 0)) . ' = *' . inr($z($sum['collection'] ?? 0)) . '*';
        $l[] = '🧾 कुल खर्च ' . inr($z($sum['expenses'] ?? 0)) . ($z($data['extra_total'] ?? 0) > 0 ? ' (बाटो ' . inr($z($data['extra_total'])) . ')' : '')
             . ' · 🏦 हस्तान्तरण ' . inr($z($sum['handover'] ?? 0));
        $l[] = '💰 *अन्तिम बाँकी · Final balance: ' . inr($z($sum['remaining'] ?? 0)) . '*';
        $l[] = '📄 ' . appUrl('admin/counter-ho-report.php?day=' . rawurlencode($day) . ((string) ($st['bus'] ?? '') !== '' ? '&bus=' . rawurlencode((string) $st['bus']) : ''));
        foreach ((array) ($data['rows'] ?? []) as $r) {
            if (!is_array($r) || (string) ($r['desk'] ?? '') === '' && (string) ($r['name'] ?? '') === '') {
                continue;
            }
            if (($r['cash'] ?? null) === null && ($r['online'] ?? null) === null && ($r['pax'] ?? null) === null) {
                $l[] = ' • ⏳ ' . (string) $r['name'] . ': फारम छैन';
                continue;
            }
            $l[] = ' • ' . (string) $r['name'] . ': यात्रु ' . (int) $z($r['pax'] ?? 0) . ' · नगद ' . inr($z($r['cash'] ?? 0)) . ' · अनलाइन ' . inr($z($r['online'] ?? 0))
                 . ($z($r['expenses'] ?? 0) > 0 ? ' · खर्च ' . inr($z($r['expenses'])) : '') . ($z($r['handover'] ?? 0) > 0 ? ' · हस्तान्तरण ' . inr($z($r['handover'])) : '');
        }
        /* cs1 (owner 3 Dec 2026): two accounts - the Nepal counters in रू, kept apart from the ₹ sheet above */
        require_once __DIR__ . '/counterform.php';
        $np = CounterForm::mainHisab($day)['NP'];
        if ($np['rows'] !== []) {
            $t = $np['tot'];
            $nl = ['🇳🇵 *नेपाल हिसाब (रू)* · यात्रु ' . (int) $t['pax'] . ' · नगद ' . CounterForm::money((float) $t['cash'], 'NPR') . ' + QR ' . CounterForm::money((float) $t['online'], 'NPR')
                . ' = *' . CounterForm::money((float) $t['total'], 'NPR') . '* · खर्च ' . CounterForm::money((float) $t['expenses'], 'NPR') . ' · बाँकी ' . CounterForm::money((float) $t['left'], 'NPR')];
            foreach ($np['rows'] as $r) {
                $nl[] = ' • ' . $r['name'] . ': यात्रु ' . (int) $r['pax'] . ' · ' . CounterForm::money((float) $r['total'], 'NPR');
            }
            array_splice($l, 6, 0, $nl);   // after the ₹ totals + link, before the ₹ counter rows (those are cut first)
        }
        $text = implode("\n", $l);
        while (mb_strlen($text) > 3900 && count($l) > 7) {
            array_pop($l);   // the counter rows go first, from the end; the totals, balance and link stay
            $text = implode("\n", $l);
        }
        return $text;
    }

    /**
     * CounterForm::hoMark() calls this after check / approve. Check: the preparer. Approve: the preparer,
     * every counter that filed that day (its registered number) and the office numbers (the final sheet).
     *
     * @return array{preparer:int, counters:int, office:int}
     */
    public static function onHoMarked(array $st, string $action, array $admin, string $prevStatus = 'prepared'): array
    {
        $res = ['preparer' => 0, 'counters' => 0, 'office' => 0];
        if ($st === [] || !self::on() || !Settings::getBool('day_acct_form_wa_on', true)) {
            return $res;
        }
        if ($action === 'check' && $prevStatus !== 'prepared') {
            return $res;   // a second "check" of the same report (the API allows it) is not news
        }
        try {
            $me   = self::staffPhones((int) ($admin['id'] ?? 0));
            $prep = self::minus(self::staffPhones((int) ($st['preparedBy'] ?? 0)), $me);
            $who  = trim((string) ($admin['full_name'] ?? $admin['username'] ?? ''));
            $head = $action === 'approve'
                ? '🔒 *HO रिपोर्ट स्वीकृत भयो* · HO report approved' . ($who !== '' ? ' (' . $who . ')' : '')
                : '🔍 *HO रिपोर्ट जाँचियो* · HO report checked' . ($who !== '' ? ' (' . $who . ')' : '');
            $text = self::hoText($st, $head);
            $res['preparer'] = self::sendAll($prep, $text, 'staff_note');
            if ($action !== 'approve') {
                return $res;
            }
            $res['office'] = self::sendAll(self::minus(self::officeNumbers(), array_merge($me, $prep)), $text, 'office_report');
            $day = (string) ($st['day'] ?? '');
            $desks = [];
            foreach (Database::fetchAll('SELECT DISTINCT desk_key FROM counter_forms WHERE form_date = :d AND deleted_at IS NULL'
                . ((string) ($st['bus'] ?? '') !== '' ? ' AND bus_code = :b' : ''), ['d' => $day] + ((string) ($st['bus'] ?? '') !== '' ? ['b' => (string) $st['bus']] : [])) as $r) {
                $desks[] = (string) $r['desk_key'];
            }
            $sentTo = array_merge($me, $prep, self::officeNumbers());
            foreach ($desks as $k) {
                $line = null;
                foreach ((array) ($st['data']['rows'] ?? []) as $r) {
                    if (is_array($r) && (string) ($r['desk'] ?? '') === $k) {
                        $line = $r;
                    }
                }
                $busC = (string) ($st['bus'] ?? '');
                $t = ($busC !== ''
                        ? '🔒 *तपाईंको ' . $busC . ' बसको हिसाब हेड अफिसबाट स्वीकृत भयो* · Your ' . $busC . ' bus sheet is approved'
                        : '🔒 *तपाईंको हिसाब हेड अफिसबाट स्वीकृत भयो* · Your day account is approved') . "\n"
                   . '📍 ' . BranchCash::label($k) . ' · ' . self::dayLabel($day) . ($busC !== '' ? ' · 🚌 ' . $busC : '')
                   . ($line !== null ? "\n" . '💵 नगद ' . inr((float) ($line['cash'] ?? 0)) . ' · 📲 अनलाइन ' . inr((float) ($line['online'] ?? 0))
                       . ' · 🏦 हस्तान्तरण ' . inr((float) ($line['handover'] ?? 0)) : '')
                   . "\n" . 'धन्यवाद 🙏 S Hari Global';
                $nums = self::minus(self::deskPhones($k), $sentTo);
                $res['counters'] += self::sendAll($nums, $t, 'staff_note');
                $sentTo = array_merge($sentTo, $nums);
            }
        } catch (Throwable $e) {
            Logger::warning('day account HO message failed: ' . $e->getMessage(), [], 'whatsapp');
        }
        return $res;
    }

    /* =================================================================
     *  ops2 - the day account (admin/day-close.php -> admin/branch-cash.php)
     * ================================================================= */

    /** The WhatsApp text of a filed day account (from the saved counter_day_close row). */
    public static function submittedText(array $row, bool $forOffice): string
    {
        $key  = (string) $row['desk_key'];
        $cur  = (string) ($row['currency'] ?? 'INR');
        $day  = (string) $row['business_date'];
        $cash = (float) ($row['cash_inr'] ?? 0);
        $onl  = (float) ($row['online_inr'] ?? 0);
        $left = $row['left_in_drawer'] !== null ? (float) $row['left_in_drawer'] : 0.0;
        $l = [];
        $l[] = $forOffice ? '🧾 *आजको हिसाब बुझायो* · Day account submitted' : '✅ *तपाईंको आजको हिसाब हेड अफिसमा पुग्यो* · Your day account reached the head office';
        $l[] = '📍 ' . BranchCash::label($key) . ' · ' . self::dayLabel($day);
        $l[] = '💵 नगद ' . inr($cash) . ' · 📲 अनलाइन ' . inr($onl) . ' · जम्मा ' . inr($cash + $onl);
        $l[] = '👥 टिकट ' . (int) ($row['tickets'] ?? 0) . ' · यात्रु ' . (int) ($row['pax'] ?? 0);
        $l[] = '🏷️ छुट ' . inr((float) ($row['discount_inr'] ?? 0)) . ' · 🧾 खर्च ' . self::m((float) ($row['expenses'] ?? 0), $cur)
             . ' · 🏦 बुझाएको ' . self::m((float) ($row['handed_over'] ?? 0), $cur);
        $l[] = '💰 आफूसँग बाँकी हुनुपर्ने ' . self::m($left, $cur) . ' · गनेको ' . self::m((float) ($row['counted_cash'] ?? 0), $cur);
        $l[] = self::verdictText((float) ($row['variance'] ?? 0), $cur);
        if (trim((string) ($row['signed_name'] ?? '')) !== '') {
            $l[] = '✍️ ' . trim((string) $row['signed_name']);
        }
        $l[] = $forOffice ? '✔️ जाँच्ने · Verify: ' . appUrl('admin/branch-cash.php?day=' . $day) : 'हेड अफिसले जाँचेपछि यहीँ खबर आउँछ। · You will hear here once the office checks it.';
        return implode("\n", array_values(array_filter($l, static fn(string $s): bool => $s !== '')));
    }

    /** BranchCash::submit() calls this after a NEW submit (never for a resend). Never throws. */
    public static function onSubmitted(array $row, int $by): array
    {
        $res = ['office' => 0, 'receipt' => 0];
        if ($row === [] || !self::on()) {
            return $res;
        }
        try {
            $mine = self::staffPhones($by);
            $res['office'] = self::sendAll(self::minus(self::officeNumbers(), $mine), self::submittedText($row, true), 'counter_day');
            if (Settings::getBool('day_acct_receipt_on', true)) {
                $res['receipt'] = self::sendAll($mine, self::submittedText($row, false), 'staff_note');
            }
        } catch (Throwable $e) {
            Logger::warning('day account submit message failed: ' . $e->getMessage(), [], 'whatsapp');
        }
        return $res;
    }

    /** BranchCash::check() calls this after verify / approve / return - to the person who filed the day. Never throws. */
    public static function onChecked(array $row, string $action, int $by): int
    {
        if ($row === [] || !self::on()) {
            return 0;
        }
        try {
            $key = (string) $row['desk_key'];
            $day = (string) $row['business_date'];
            $who = '';
            try {
                $who = trim((string) Database::scalar('SELECT full_name FROM admins WHERE id = :a', ['a' => $by], ''));
            } catch (Throwable $e) {
                $who = '';
            }
            $l = [match ($action) {
                'verify'  => '🔍 *तपाईंको हिसाब जाँचियो* · Your day account was verified',
                'approve' => '🔒 *तपाईंको हिसाब स्वीकृत भयो* · Your day account is approved',
                default   => '↩️ *तपाईंको हिसाब फर्काइयो - सच्याएर फेरि बुझाउनुहोस्* · Returned - correct it and submit again',
            }, '📍 ' . BranchCash::label($key) . ' · ' . self::dayLabel($day)];
            if ($action === 'return' && trim((string) ($row['return_reason'] ?? '')) !== '') {
                $l[] = '📝 कारण · Reason: ' . trim((string) $row['return_reason']);
            }
            $cur = (string) ($row['currency'] ?? 'INR');
            $l[] = '💰 गनेको ' . self::m((float) ($row['counted_cash'] ?? 0), $cur) . ' · ' . self::verdictText((float) ($row['variance'] ?? 0), $cur);
            if ($who !== '') {
                $l[] = '👤 ' . $who . ' (हेड अफिस)';
            }
            if ($action === 'return') {
                $l[] = '✍️ सच्याउने · Fix: ' . appUrl('admin/day-close.php?day=' . $day);
            }
            return self::sendAll(self::minus(self::staffPhones((int) ($row['closed_by'] ?? 0)), self::staffPhones($by)), implode("\n", $l), 'staff_note');
        } catch (Throwable $e) {
            Logger::warning('day account check message failed: ' . $e->getMessage(), [], 'whatsapp');
            return 0;
        }
    }

    /* =================================================================
     *  Evening: reminder + HO summary
     * ================================================================= */

    /** Desks / sellers that sold or took money today and filed neither a counter form nor a day account. @return list<array<string,mixed>> */
    public static function missing(string $day): array
    {
        require_once INCLUDE_PATH . '/counterbook.php';
        $book  = CounterBook::day($day);
        $forms = [];
        try {
            foreach (Database::fetchAll('SELECT DISTINCT desk_key FROM counter_forms WHERE form_date = :d AND deleted_at IS NULL', ['d' => $day]) as $r) {
                $forms[(string) $r['desk_key']] = true;
            }
        } catch (Throwable $e) {
            $forms = [];
        }
        $closed = [];
        try {
            foreach (Database::fetchAll("SELECT desk_key, status, return_reason FROM counter_day_close WHERE business_date = :d", ['d' => $day]) as $r) {
                $closed[(string) $r['desk_key']] = $r;
            }
        } catch (Throwable $e) {
            $closed = [];
        }
        $out = [];
        foreach ($book['rows'] as $key => $r) {
            $key = (string) $key;
            if ($key === '' || ((int) ($r['tickets'] ?? 0) <= 0 && (float) ($r['cash'] ?? 0) <= 0)) {
                continue;   // online, or nothing sold / taken
            }
            $c = $closed[$key] ?? null;
            $returned = $c !== null && (string) $c['status'] === 'returned';
            if (isset($forms[$key]) || ($c !== null && !$returned)) {
                continue;
            }
            $out[] = ['key' => $key, 'label' => BranchCash::label($key), 'tickets' => (int) ($r['tickets'] ?? 0), 'pax' => (int) ($r['pax'] ?? 0),
                      'cash' => (float) ($r['cash'] ?? 0), 'online' => (float) ($r['online'] ?? 0),
                      'returned' => $returned ? (string) ($c['return_reason'] ?? '') : null];
        }
        return $out;
    }

    /** Remind every desk / seller in missing(). @return array{desks:int, sent:int} */
    public static function remindMissing(string $day): array
    {
        $out = ['desks' => 0, 'sent' => 0];
        $office = self::officeNumbers();
        if (is_file(INCLUDE_PATH . '/counterform.php')) {
            require_once INCLUDE_PATH . '/counterform.php';   // the "हिसाब" word hint (CounterForm::botLink, cc1b)
        }
        foreach (self::missing($day) as $r) {
            $out['desks']++;
            $key  = $r['key'];
            /* the signed-in page, never the counter's no-login morning link: a message body is kept in
               message_logs / wa_outbox, and the link is a bearer secret (the office shares it by hand) */
            $link = appUrl('admin/counter-form.php?day=' . $day);
            $text = '⏳ *आजको हिसाब बुझाउन बाँकी* · Today\'s account not filed yet' . "\n"
                  . '📍 ' . $r['label'] . ' · ' . self::dayLabel($day) . "\n"
                  . '👥 टिकट ' . $r['tickets'] . ' · यात्रु ' . $r['pax'] . "\n"
                  . '💵 सिस्टमको नगद ' . inr($r['cash']) . ' · 📲 अनलाइन ' . inr($r['online']) . "\n"
                  . ($r['returned'] !== null ? '↩️ हेड अफिसले फर्काएको: ' . $r['returned'] . "\n" : '')
                  . '👉 फारम भर्नुहोस् · Fill the form: ' . $link
                  . (method_exists('CounterForm', 'botLink') && !str_starts_with($key, 'AG:') && Settings::getBool('counter_form_bot_on', true)
                      ? "
" . '💬 लगइन बिना: यही नम्बरमा "हिसाब" लेखेर पठाउनुहोस् · Without login: send "hisab" here' : '');
            $nums = [];
            foreach (self::deskStaff($key) as $aid) {
                $nums = array_merge($nums, self::staffPhones($aid));
            }
            if ($nums === []) {
                $nums = self::deskPhones($key);
            }
            $out['sent'] += self::sendAll(self::minus($nums, $office), $text, 'staff_note');
        }
        return $out;
    }

    /** The evening HO summary to the office numbers (the saved HO report of the day, else the one the forms make). @return array{sent:int, numbers:int} */
    public static function sendHoReport(string $day): array
    {
        require_once INCLUDE_PATH . '/counterform.php';
        if (!CounterForm::ready()) {
            return ['sent' => 0, 'numbers' => 0];
        }
        $st = CounterForm::hoState($day, '');
        $text = self::hoText($st);
        $miss = self::missing($day);
        if ($miss !== []) {
            $text .= "\n" . '⏳ हिसाब नआएका · Not filed: ' . implode(', ', array_slice(array_column($miss, 'label'), 0, 10));
        }
        $nums = self::officeNumbers();
        return ['sent' => self::sendAll($nums, $text, 'office_report'), 'numbers' => count($nums)];
    }

    /**
     * From cron/office-report.php (every 15 min): the reminder and the HO summary, each once a day at its
     * time (OfficeReport::dueSlot, with its grace; the slot is remembered BEFORE sending).
     *
     * @return array<string,mixed>
     */
    public static function cron(string $now): array
    {
        if (!self::on()) {
            return ['skipped' => 'off'];
        }
        require_once INCLUDE_PATH . '/officereport.php';
        $out = [];
        $day = substr($now, 0, 10);
        $held = self::flushHeld();
        if ($held > 0) {
            $out['held'] = $held;
        }
        if (Settings::getBool('day_acct_remind_on', true)) {
            $slot = OfficeReport::dueSlot(Settings::getString('day_acct_remind_time', '21:00'), $now, Settings::getString('day_acct_remind_last', ''));
            if ($slot !== null) {
                Settings::set('day_acct_remind_last', $slot, 'string', 'reports');
                $out['remind'] = self::remindMissing($day);
            }
        }
        if (Settings::getBool('day_acct_report_on', true)) {
            $slot = OfficeReport::dueSlot(Settings::getString('day_acct_report_time', '22:30'), $now, Settings::getString('day_acct_report_last', ''));
            if ($slot !== null) {
                Settings::set('day_acct_report_last', $slot, 'string', 'reports');
                $out['report'] = self::sendHoReport($day);
            }
        }
        return $out;
    }
}
