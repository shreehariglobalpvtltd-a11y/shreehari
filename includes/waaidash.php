<?php
/**
 * =====================================================================
 *  includes/waaidash.php — WaAiDash: the owner's one picture of the
 *  WhatsApp AI agent (waai1, 1 Dec 2026). Read by admin/wa-ai-agent.php.
 *
 *  Read-only numbers (chats, WhatsApp bookings, AI cost, marketing, help,
 *  cancel requests, what the AI learned, reviews) + the list of the
 *  switches the page may flip. Every number is a COUNT or a SUM — never a
 *  customer's words or number. A missing table shows null ("—").
 *
 *  Two rules are shown, never switchable here (owner, 3 Oct 2026): every
 *  cancel and refund is settled by a person (ai_cancel_request_all_on), and
 *  nothing from chat ever marks a booking paid.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class WaAiDash
{
    /**
     * key => [label, help, type(bool|int|text), default, min, max]
     * Only these may be changed from the dashboard (superadmin).
     */
    public const SWITCHES = [
        'wa_memory_on'          => ['🧠 ग्राहकको नोट सम्झने · Customer memory', '"yaad rakha: …" saves a note; the AI sees the customer\'s own trips and notes. "notes mitau" deletes.', 'bool', false],
        'wa_review_on'          => ['⭐ यात्रापछि रिभ्यु · Trip review', 'A few hours after the bus arrives: "how was your trip?" with 3 buttons. Bad = HelpDesk ticket.', 'bool', false],
        'wa_review_delay_h'     => ['⭐ रिभ्यु कति घण्टापछि · Review after (hours)', '1–24', 'int', 3, 1, 24],
        'google_review_url'     => ['🔗 Google review link', 'Shown to happy customers (4–5 ⭐). Empty = no link.', 'text', ''],
        'aisensy_tpl_review'    => ['📄 Review template (AiSensy)', 'Approved UTILITY template name for a closed window. Empty = free only.', 'text', ''],
        'wa_np_saver_on'        => ['🇳🇵 नेपाल नम्बरमा सस्तो · Nepal saver', 'A Nepal customer gets a PAID message only for the ticket, cancel / refund and a login code. Reminders, trip updates, review and offers go only free (24 h window). Staff and agents are never held back.', 'bool', true],
        'wa_saver_all_on'       => ['🎫 सबै ग्राहकलाई टिकट मात्र पैसा · Ticket-only paid (all customers)', 'Same rule for EVERY customer (India too): paid message only for the ticket, cancel / refund / payment and a login code. Reminders, trip updates, review and offers go only free (24 h window). Staff and agents are never held back.', 'bool', false],
        'wa_pay_nudge_on'       => ['⏳ भुक्तानी सम्झाउने · Payment due reminder', 'Half way through an unpaid hold: seat held till HH:MM + pay link. Free window only.', 'bool', false],
        'wa_pay_nudge_after_min'=> ['⏳ कति मिनेटपछि · Remind after (min)', '2–20', 'int', 6, 2, 20],
        'reminder_24h_enabled'  => ['📅 अघिल्लो दिन · Day-before reminder', 'The 24 h reminder (the 12 h and 2 h reminders already run).', 'bool', false],
        'trip_reminders_enabled'=> ['⏰ 12 h + 2 h reminders (pickup + map)', 'Master switch of the departure reminders.', 'bool', true],
        'trip_status_notify'    => ['🚌 Departed / border / arrived messages', 'Sent when the bus starts, reaches the border, arrives.', 'bool', true],
        'hold_expiry_notice_on' => ['⌛ Hold expired notice', '"Your hold expired" - free window only.', 'bool', false],
        'wa_ticket_buttons_on'  => ['✏️ Change buttons after a ticket', 'Name / Date / More (agent, cancel request) - behind a 6-digit code.', 'bool', true],
        'ai_learn_on'           => ['📚 AI रातभरि सिक्ने · Nightly learning', 'Drafts knowledge articles for questions it could not answer; you approve them.', 'bool', true],
        'ai_learn_autopublish'  => ['📚 Auto-publish learned answers', 'Off = every learned answer waits for your ✅.', 'bool', false],
    ];

    /** @return array<string,mixed> */
    public static function summary(): array
    {
        $s = [];
        $s['chats24']   = self::n("SELECT COUNT(*) FROM wa_inbound WHERE created_at >= NOW() - INTERVAL 1 DAY");
        $s['people24']  = self::n("SELECT COUNT(DISTINCT from_digits) FROM wa_inbound WHERE created_at >= NOW() - INTERVAL 1 DAY");
        $s['chats7']    = self::n("SELECT COUNT(*) FROM wa_inbound WHERE created_at >= NOW() - INTERVAL 7 DAY");
        $s['waBook7']   = self::n("SELECT COUNT(*) FROM bookings WHERE channel_tag = 'WHATSAPP' AND created_at >= NOW() - INTERVAL 7 DAY");
        $s['waConf7']   = self::n("SELECT COUNT(*) FROM bookings WHERE channel_tag = 'WHATSAPP' AND status = 'confirmed' AND created_at >= NOW() - INTERVAL 7 DAY");
        $s['waToday']   = self::n("SELECT COUNT(*) FROM bookings WHERE channel_tag = 'WHATSAPP' AND created_at >= CURDATE()");
        $s['aiCalls24'] = self::n("SELECT COUNT(*) FROM ai_usage WHERE created_at >= NOW() - INTERVAL 1 DAY");
        $s['aiUsdToday'] = self::f("SELECT COALESCE(SUM(cost_usd),0) FROM ai_usage WHERE created_at >= CURDATE()");
        $s['aiUsd30']   = self::f("SELECT COALESCE(SUM(cost_usd),0) FROM ai_usage WHERE created_at >= NOW() - INTERVAL 30 DAY");
        $s['aiBudget']  = Settings::getFloat('ai_daily_budget_usd', 0.0);
        $s['mkSent7']   = self::n("SELECT COALESCE(SUM(sent),0) FROM mk_campaigns WHERE created_at >= NOW() - INTERVAL 7 DAY");
        $s['mkMode']    = Settings::getString('mk_auto_mode', 'off');
        $s['optouts']   = self::n("SELECT COUNT(*) FROM mk_optout");
        $s['helpOpen']  = self::n("SELECT COUNT(*) FROM support_tickets WHERE status IN ('open','in_progress')");
        $s['cancelReq'] = self::n("SELECT COUNT(*) FROM support_tickets WHERE category = 'refund' AND status IN ('open','in_progress')");
        try {
            require_once INCLUDE_PATH . '/aiwatch.php';
            $c = AiWatch::cancelRequestCounts();
            $s['cancelReq'] = (int) ($c['wa'] ?? 0) + (int) ($c['desk'] ?? 0);
        } catch (Throwable $e) {
            // the Help Desk count above stays
        }
        $s['kbDrafts']  = self::n("SELECT COUNT(*) FROM ai_kb_articles WHERE source_type = 'ai_learned' AND publication_status = 'draft'");
        $s['kbLearned'] = self::n("SELECT COUNT(*) FROM ai_kb_articles WHERE source_type = 'ai_learned' AND publication_status = 'published'");
        $s['unanswered'] = self::n("SELECT COUNT(*) FROM ai_unanswered_questions WHERE status IN ('new','needs_owner')");
        $s['notesPeople'] = self::n("SELECT COUNT(DISTINCT phone) FROM wa_customer_notes");
        try {
            require_once INCLUDE_PATH . '/wareview.php';
            $s['review'] = WaReview::stats(30);
        } catch (Throwable $e) {
            $s['review'] = null;
        }
        // 1 Dec 2026 (Nepal saver): how much of the last 30 days went free, and what Nepal paid for (paid = delivered/read only: Meta bills on delivery)
        $s['free30']   = self::n("SELECT COUNT(*) FROM msg_ledger WHERE channel = 'whatsapp' AND category = 'service' AND status IN ('sent','delivered','read') AND created_at >= NOW() - INTERVAL 30 DAY");
        $s['paid30']   = self::n("SELECT COUNT(*) FROM msg_ledger WHERE channel = 'whatsapp' AND category IN ('utility','marketing','authentication') AND status IN ('delivered','read') AND created_at >= NOW() - INTERVAL 30 DAY");
        $s['npPaid30'] = self::n("SELECT COUNT(*) FROM msg_ledger WHERE channel = 'whatsapp' AND country = 'NP' AND category IN ('utility','marketing','authentication') AND status IN ('delivered','read') AND created_at >= NOW() - INTERVAL 30 DAY");
        $s['nudges7'] = self::n("SELECT COUNT(*) FROM kv_store WHERE kscope = 'wa_pay_nudge' AND created_at >= NOW() - INTERVAL 7 DAY");
        return $s;
    }

    /**
     * Where the AiSensy key comes from - never the key itself.
     *
     * @return array{source:string,project:string,set:bool,envFileWins:bool}
     */
    public static function aisensyKey(): array
    {
        $out = ['source' => 'none', 'project' => '', 'set' => false, 'envFileWins' => false];
        try {
            require_once ROOT_PATH . '/whatsapp/aisensy.php';
            $out['project'] = AiSensyAPI::projectId();
            $out['set'] = AiSensyAPI::apiKey() !== '';
        } catch (Throwable $e) {
            return $out;
        }
        if ((string) getenv('AISENSY_API_KEY') !== '') {
            $out['source'] = 'server environment';
        } elseif (self::envFileHas('AISENSY_API_KEY')) {
            $out['source'] = '.env file';
            $out['envFileWins'] = true;
        } elseif (trim(Settings::getString('aisensy_api_key', '')) !== '') {
            $out['source'] = 'admin settings';
        }
        return $out;
    }

    /** @return array<string,string> template setting => name ('' = not set) */
    public static function templates(): array
    {
        $out = [];
        foreach (['aisensy_tpl_ticket', 'aisensy_tpl_ticket_image', 'aisensy_tpl_reminder', 'aisensy_tpl_trip', 'aisensy_tpl_cancel',
                  'aisensy_tpl_review', 'aisensy_tpl_login_otp', 'aisensy_tpl_message', 'aisensy_tpl_office', 'aisensy_tpl_agent'] as $k) {
            $out[$k] = trim(Settings::getString($k, ''));
        }
        return $out;
    }

    /**
     * Save one switch from the page. Returns the stored value as text, or null when the key/value is not allowed.
     */
    public static function save(string $key, string $raw): ?string
    {
        if (!isset(self::SWITCHES[$key])) {
            return null;
        }
        $def = self::SWITCHES[$key];
        $grp = str_starts_with($key, 'ai_') ? 'ai' : 'whatsapp';
        switch ($def[2]) {
            case 'bool':
                $v = in_array(strtolower(trim($raw)), ['1', 'on', 'true', 'yes'], true);
                Settings::set($key, $v, 'bool', $grp);
                return $v ? '1' : '0';
            case 'int':
                $v = max((int) $def[4], min((int) $def[5], (int) $raw));
                Settings::set($key, $v, 'int', $grp);
                return (string) $v;
            default:
                $v = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
                if ($key === 'google_review_url' && $v !== '' && preg_match('#^https://\S{6,300}$#i', $v) !== 1) {
                    return null;
                }
                if ($key !== 'google_review_url') {
                    $v = strtolower($v);     // AiSensy template names are lower-case; sendMessage refuses anything else
                    if ($v !== '' && preg_match('/^[a-z0-9_]{2,80}$/', $v) !== 1) {
                        return null;
                    }
                }
                Settings::set($key, $v, 'string', $grp);
                return $v;
        }
    }

    /** @return mixed the current value of a switch, with its default */
    public static function value(string $key): mixed
    {
        $def = self::SWITCHES[$key] ?? null;
        if ($def === null) {
            return null;
        }
        return match ($def[2]) {
            'bool'  => Settings::getBool($key, (bool) $def[3]),
            'int'   => Settings::getInt($key, (int) $def[3]),
            default => Settings::getString($key, (string) $def[3]),
        };
    }

    private static function envFileHas(string $k): bool
    {
        $path = ROOT_PATH . '/.env';
        if (!is_file($path) || !is_readable($path)) {
            return false;
        }
        foreach ((array) @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim((string) $line);
            if ($line !== '' && $line[0] !== '#' && str_starts_with($line, $k . '=')) {
                return trim(trim(substr($line, strlen($k) + 1)), "\"'") !== '';
            }
        }
        return false;
    }

    private static function n(string $sql): ?int
    {
        try {
            return (int) Database::scalar($sql, [], 0);
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function f(string $sql): ?float
    {
        try {
            return (float) Database::scalar($sql, [], 0);
        } catch (Throwable $e) {
            return null;
        }
    }
}
