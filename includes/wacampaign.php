<?php
/**
 * =====================================================================
 *  WaCampaign — WhatsApp campaign engine on the WaSend outbox
 *  (sec1, 3 Dec 2026; switch wa_campaign_on, default OFF).
 *
 *  Paid WhatsApp is blocked today (Meta 131042 billing, AiSensy paused), and
 *  the owner's rule is "paid only for the ticket" (wa_saver_all_on). So this
 *  engine only ever uses the FREE path:
 *
 *    1. draft     name + text ({name} {first} {link} {phone}) + an audience =
 *                 the All Customers filter (CustomerDirectory, the same list
 *                 admin/campaigns.php builds; opted-out, staff, placeholder and
 *                 not-opted-in numbers are already removed there)
 *    2. preview   dry run: how many people, how many said STOP, how many have
 *                 the bot's free 24 h window open RIGHT NOW (only those can get
 *                 it free), how many the saver / daily ceiling would hold - and a
 *                 sample. Nothing is written but the counts on the draft.
 *    3. queue     ONLY while wa_campaign_on is on: one wa_outbox row (purpose
 *                 'campaign', source 'campaign') per person whose free window is
 *                 open now and who is not opted out (mk_optout / STOP) - checked
 *                 again at that moment. The existing WaSend worker sends it at its
 *                 own pace (wa_cloud_gap_sec, wa_cloud_daily_cap); a window that
 *                 closed in between makes WaSend hold it ('waiting', never a paid
 *                 template: 'campaign' is not an office-alert purpose).
 *                 One row per person per campaign (dedupe key), so a second press
 *                 adds nobody twice.
 *
 *  Never sends by itself, never calls AiSensy / Meta, never a paid template.
 *  Switch OFF = queue() refuses; drafts and previews still work.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/customerdirectory.php';

final class WaCampaign
{
    public const PURPOSE = 'campaign';
    public const SOURCE  = 'campaign';

    public static function on(): bool
    {
        return Settings::getBool('wa_campaign_on', false);
    }

    public static function ready(): bool
    {
        try {
            return Database::exists("SHOW TABLES LIKE 'wa_campaigns'");
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function get(int $id): ?array
    {
        return Database::fetch('SELECT * FROM wa_campaigns WHERE id = :id', ['id' => $id]);
    }

    /** @return list<array<string, mixed>> newest first */
    public static function recent(int $limit = 30): array
    {
        return Database::fetchAll('SELECT * FROM wa_campaigns ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)));
    }

    /** Save a draft (a queued / cancelled one is never changed). Returns the id. */
    public static function save(array $in, int $by, int $id = 0): int
    {
        $body = trim(str_replace("\r\n", "\n", (string) ($in['body'] ?? '')));
        if ($body === '' || mb_strlen($body) > 1000) {
            throw new InvalidArgumentException('Write the message (1 to 1000 characters).');
        }
        $link = trim((string) ($in['link_url'] ?? ''));
        $row = [
            'name'       => mb_substr(trim(Security::clean((string) ($in['name'] ?? ''), 120)) ?: 'WhatsApp ' . date('d M'), 0, 120),
            'body'       => $body,
            'link_url'   => preg_match('#^https?://\S+$#i', $link) === 1 ? mb_substr($link, 0, 500) : null,
            'audience'   => mb_substr(self::audienceQs((string) ($in['audience'] ?? '')), 0, 1000),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($id > 0) {
            Database::update('wa_campaigns', $row, "id = :id AND status = 'draft'", ['id' => $id]);
            return $id;
        }
        return (int) Database::insert('wa_campaigns', $row + ['status' => 'draft', 'created_by' => $by ?: null, 'created_at' => date('Y-m-d H:i:s')]);
    }

    /** The audience filter, normalised through CustomerDirectory::filters (unknown keys dropped). */
    public static function audienceQs(string $qs): string
    {
        parse_str(ltrim(trim($qs), '?'), $q);
        return CustomerDirectory::qs(CustomerDirectory::filters(is_array($q) ? $q : []));
    }

    /** @return list<array{ph:string, intl:string, name:string, trips:int}> the marketing list of a filter */
    public static function audience(string $qs): array
    {
        parse_str((string) $qs, $q);
        return CustomerDirectory::phones(CustomerDirectory::filters(is_array($q) ? $q : []), true, max(1, Settings::getInt('mk_max_recipients', 5000)));
    }

    /** How many people of the filter the marketing list left out because they said STOP (for the dry run). */
    public static function stopCount(string $qs): int
    {
        parse_str((string) $qs, $q);
        $raw = CustomerDirectory::phones(CustomerDirectory::filters(is_array($q) ? $q : []), false, max(1, Settings::getInt('mk_max_recipients', 5000)));
        $opt = CustomerDirectory::optedOut();
        $n = 0;
        foreach ($raw as $p) {
            if (isset($opt[substr((string) $p['ph'], -10)])) {
                $n++;
            }
        }
        return $n;
    }

    /** The text one person gets: {name} {first} {link} {phone} + the STOP line. */
    public static function textFor(array $c, array $p): string
    {
        $name  = trim((string) ($p['name'] ?? ''));
        $first = $name !== '' ? explode(' ', $name)[0] : '';
        $link  = (string) ($c['link_url'] ?? '');
        if ($link === '') {
            $link = appUrl('/');
        }
        if (preg_match('~^https://(?:wa\.me|api\.whatsapp\.com)/~i', $link) !== 1) {
            $link .= (str_contains($link, '?') ? '&' : '?') . 'src=wacmp' . (int) ($c['id'] ?? 0);
        }
        $t = strtr((string) $c['body'], [
            '{name}'  => $name !== '' ? $name : 'ग्राहक',
            '{first}' => $first !== '' ? $first : 'ग्राहक',
            '{link}'  => $link,
            '{phone}' => Settings::officePhone(),
        ]);
        return $t . "\n\n" . Settings::getString('mk_optout_line', 'यस्ता सन्देश नचाहिए STOP लेख्नुहोस्।');
    }

    /**
     * Sort a list into who may get it free now. Pure counting: nothing written.
     *
     * @param list<array{ph:string, intl:string, name:string}> $list
     * @return array{total:int, optout:int, window_open:int, held_saver:int, no_window:int, ceiling:string, queue:list<array>}
     */
    public static function classify(array $list): array
    {
        require_once __DIR__ . '/wasend.php';
        require_once __DIR__ . '/waroute.php';
        $opt = CustomerDirectory::optedOut();
        $out = ['total' => count($list), 'optout' => 0, 'window_open' => 0, 'held_saver' => 0, 'no_window' => 0, 'ceiling' => '', 'queue' => []];
        foreach ($list as $p) {
            $ph = substr((string) $p['ph'], -10);
            if (isset($opt[$ph])) {
                $out['optout']++;
                continue;
            }
            $intl = (string) $p['intl'];
            if (WaSend::windowOpen($intl)) {
                $out['window_open']++;
                $out['queue'][] = $p;
                continue;
            }
            // outside the free window: a paid template would be needed - this engine never sends one
            if (WaRoute::nepalRefusal($intl, '', self::PURPOSE) !== '') {
                $out['held_saver']++;
            } else {
                $out['no_window']++;
            }
        }
        $out['ceiling'] = WaRoute::capRefusal(self::PURPOSE);
        return $out;
    }

    /**
     * Dry run: counts + a sample of what would be queued. Stores the counts on the draft.
     *
     * @return array<string, mixed>
     */
    public static function preview(int $id, int $sample = 5): array
    {
        $c = self::get($id);
        if ($c === null) {
            throw new InvalidArgumentException('Campaign not found.');
        }
        $k = self::classify(self::audience((string) $c['audience']));
        $out = [
            'total' => $k['total'], 'optout' => $k['optout'] + self::stopCount((string) $c['audience']), 'would_queue' => $k['ceiling'] === '' ? $k['window_open'] : 0,
            'window_open' => $k['window_open'], 'held_saver' => $k['held_saver'], 'no_window' => $k['no_window'],
            'ceiling' => $k['ceiling'], 'switch_on' => self::on(), 'at' => date('Y-m-d H:i:s'),
            'sample' => array_map(static fn(array $p): array => ['to' => maskPhone((string) $p['intl']), 'text' => self::textFor($c, $p)],
                array_slice($k['queue'], 0, max(0, $sample))),
        ];
        $store = $out;
        unset($store['sample']);
        Database::update('wa_campaigns', ['preview_json' => json_encode($store, JSON_UNESCAPED_UNICODE), 'updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $id]);
        return $out;
    }

    /**
     * Put the campaign into the WaSend outbox: free-window people only, opt-outs and the
     * ceiling checked again now. Refused (RuntimeException) while wa_campaign_on is off.
     *
     * @return array{queued:int, dupes:int, skipped:int, failed:int}
     */
    public static function queue(int $id, int $by): array
    {
        if (!self::on()) {
            throw new RuntimeException('WhatsApp campaigns are switched off (wa_campaign_on). Nothing was queued.');
        }
        $c = self::get($id);
        if ($c === null) {
            throw new RuntimeException('Campaign not found.');
        }
        if ((string) $c['status'] !== 'draft') {
            throw new RuntimeException('This campaign is already ' . $c['status'] . '.');
        }
        require_once __DIR__ . '/wasend.php';
        $k = self::classify(self::audience((string) $c['audience']));
        if ($k['ceiling'] !== '') {
            throw new RuntimeException('Not queued: ' . $k['ceiling']);
        }
        $out = ['queued' => 0, 'dupes' => 0, 'skipped' => $k['total'] - $k['window_open'], 'failed' => 0];
        foreach ($k['queue'] as $p) {
            $r = WaSend::queue([
                'to' => (string) $p['intl'], 'name' => (string) $p['name'], 'body' => self::textFor($c, $p),
                'purpose' => self::PURPOSE, 'source' => self::SOURCE, 'label' => 'wacmp#' . $id, 'admin_id' => $by,
                'dedupe' => 'wacmp:' . $id . ':' . $p['intl'],
            ]);
            if ($r['id'] <= 0) {
                $out['failed']++;
            } elseif ($r['dupe']) {
                $out['dupes']++;
            } else {
                $out['queued']++;
            }
        }
        Database::update('wa_campaigns', [
            'status' => 'queued', 'queued_n' => $out['queued'] + $out['dupes'], 'queued_by' => $by ?: null,
            'queued_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ], "id = :id AND status = 'draft'", ['id' => $id]);
        Logger::audit('marketing.wa_campaign_queue', 'wa_campaign', (string) $id, null, $out + ['total' => $k['total']], 'by admin #' . $by);
        return $out;
    }

    /** Cancel a draft, or take a queued campaign's not-yet-sent rows back out of the outbox. */
    public static function cancel(int $id, int $by): int
    {
        $c = self::get($id);
        if ($c === null || (string) $c['status'] === 'cancelled') {
            return 0;
        }
        $n = 0;
        if ((string) $c['status'] === 'queued') {
            $n = Database::run("UPDATE wa_outbox SET state = 'cancelled', updated_at = :u
                                 WHERE source = :s AND label = :l AND state IN ('queued','waiting')",
                ['u' => date('Y-m-d H:i:s'), 's' => self::SOURCE, 'l' => 'wacmp#' . $id]);
        }
        Database::update('wa_campaigns', ['status' => 'cancelled', 'updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $id]);
        Logger::audit('marketing.wa_campaign_cancel', 'wa_campaign', (string) $id, null, ['unsent_cancelled' => $n], 'by admin #' . $by);
        return $n;
    }
}
