<?php
/**
 * includes/slipdesign.php - how the 80 mm ticket looks, chosen by the office (pe1, 28 Dec 2026, owner: "ticket ko design aafai
 * pherna milos"). Setting slip_design (JSON). Only sizes and extra lines: number, name, seat, date, pickup, boarding number,
 * money and PAID always print, so no choice can make a ticket the gate cannot read.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }

final class SlipDesign
{
    public const KEY   = 'slip_design';
    public const SHOW  = ['bus' => 'गाडी नम्बर', 'drop' => 'ओर्लने ठाउँ', 'report' => 'आइपुग्ने समय', 'addr' => 'यात्रुको ठेगाना', 'agent' => 'काट्ने / एजेन्ट', 'seal' => 'Digitally verified कोड', 'refund' => 'फिर्ताको नियम', 'office' => 'काउन्टरको ठेगाना'];
    public const DEF   = ['logo' => 'm', 'name' => 'm', 'code' => 'm', 'each' => true, 'show' => ['bus' => true, 'drop' => true, 'report' => true, 'addr' => true, 'agent' => true, 'seal' => true, 'refund' => true, 'office' => true], 'foot' => ''];
    /** The preview of an unsaved choice (api/pos-design.php), this request only. @var array<string,mixed>|null */
    public static ?array $try = null;

    /** @return array{logo:string,name:string,code:string,each:bool,show:array<string,bool>,foot:string} */
    public static function get(): array
    {
        return self::clean(self::$try ?? Settings::getArray(self::KEY, []));
    }

    /** @param array<string,mixed> $in @return array{logo:string,name:string,code:string,each:bool,show:array<string,bool>,foot:string} */
    public static function clean(array $in): array
    {
        $o = self::DEF;
        foreach (['logo', 'name', 'code'] as $k) {
            if (in_array($in[$k] ?? null, ['s', 'm', 'l'], true)) { $o[$k] = $in[$k]; }
        }
        if (isset($in['each'])) { $o['each'] = (bool) $in['each']; }
        foreach ($o['show'] as $k => $v) {
            if (is_array($in['show'] ?? null) && isset($in['show'][$k])) { $o['show'][$k] = (bool) $in['show'][$k]; }
        }
        $o['foot'] = trim((string) preg_replace('/\s+/u', ' ', Security::clean(is_scalar($in['foot'] ?? null) ? (string) $in['foot'] : '', 120)));
        return $o;
    }

    /** @param array<string,mixed> $in */
    public static function save(array $in, int $by): array
    {
        $old = Settings::getArray(self::KEY, []);
        $new = self::clean($in);
        Settings::set(self::KEY, $new, 'json', 'booking', false);
        Logger::audit('ticket.slip_design', 'settings', self::KEY, $old, $new, 'paper ticket design changed by admin #' . $by);
        return $new;
    }
}
