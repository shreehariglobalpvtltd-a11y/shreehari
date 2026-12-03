<?php
declare(strict_types=1);

/**
 * 1 Dec 2026 (aid1) — the CARD STUDIO templates.
 *
 * Owner (romanised Nepali, 1 Dec): five professional template families, made
 * automatically from a photo + a name on ONE page; ID card and visiting card
 * as a combo in the same family; colours and backgrounds to choose; small
 * edits (photo fit, role line, tag line) by hand, everything else placed by
 * the system. One side is the COMPANY (its numbers, its WhatsApp QR, the
 * website), the other the AGENT (photo, code, own WhatsApp QR).
 *
 * The designs are our own. They follow the same general idea every card tool
 * uses — a layered template, slots for photo and text, a palette swapped in —
 * and nothing is copied from another product's templates.
 *
 * Every face is an ApScene (0.1 mm units), so it prints through the same SVG /
 * PNG / PDF / A4-sheet / cache / signed-link plumbing as the older designs:
 *   /api/agentpro-card.php?member=12&kind=id&side=front&variant=spine
 * A member's saved design (table ap_card_design) is what '' (no variant) draws.
 * 3 Dec 2026 (mc1): the office picks from FIVE role designs (ROLE_DESIGNS); with
 * ap_card_role_auto ON a member with nothing saved draws their role design.
 *
 * NOTHING IS INVENTED on a card: numbers come from Settings (the Nepal office
 * line is Settings 'nepal_phone', never a number typed here), a missing value
 * is left out.
 */

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Direct access is not allowed.');
}

final class ApTpl
{
    /** key => [label, नेपाली, default palette, one line on what it looks like] */
    public const TEMPLATES = [
        'spine' => ['Vertical Name', 'ठाडो नाम', 'ocean', 'Big photo, the name running up a side spine'],
        'frame' => ['Collector Frame', 'फ्रेम कार्ड', 'earth', 'A framed photo window with a name plate'],
        'bold'  => ['Bold Portrait', 'बोल्ड पोर्ट्रेट', 'forest', 'Dark field, bright photo panel and foot'],
        'corp'  => ['Corporate Clean', 'कर्पोरेट', 'corporate', 'White, corner bars, neat detail rows'],
        'trust' => ['Travel Partner', 'ट्राभल पार्टनर', 'brand', 'The S Hari look: big wordmark, round photo, scan to chat'],
        // 1 Dec 2026 (owner: "ok thapdeu"): the engraved look of the Filigree Passage plate
        'filigree' => ['Filigree', 'मसिनो रेखा', 'ink', 'Fine engraved lines parting round the photo, one warm line'],
    ];

    /** key => label. Any palette works on any template. */
    public const PALETTES = [
        'brand'     => 'S Hari blue & orange',
        'ocean'     => 'Ocean teal',
        'forest'    => 'Forest & lime',
        'earth'     => 'Earth & gold',
        'corporate' => 'Corporate blue & red',
        'night'     => 'Night & gold',
        'nepal'     => 'Nepal crimson & blue',
        'ink'       => 'Ivory & ink',
    ];

    /** key => label: the faint pattern laid over the coloured field. */
    public const BACKGROUNDS = [
        'plain'   => 'Plain',
        'waves'   => 'Waves',
        'dots'    => 'Dots',
        'lines'   => 'Diagonal lines',
        'mandala' => 'Mandala',
    ];

    /**
     * 3 Dec 2026 (mc1, owner: too many card choices): FIVE designs, one per kind of
     * member, for the ID card and the visiting card alike. Each is one template
     * with its colours and a plain background; roleGroup() says which one a
     * member gets. A +977 member keeps Nepal's colours on any of them (auto()).
     *
     * key => [tpl, pal, bg, ne = Nepali name, en = English name]
     */
    public const ROLE_DESIGNS = [
        'lead'   => ['tpl' => 'filigree', 'pal' => 'ink',    'bg' => 'plain', 'ne' => 'निर्देशक / एडमिन',          'en' => 'Director / Admin'],
        'office' => ['tpl' => 'frame',    'pal' => 'brand',  'bg' => 'plain', 'ne' => 'अफिस र काउन्टर स्टाफ',      'en' => 'Office & counter staff'],
        'agent'  => ['tpl' => 'trust',    'pal' => 'brand',  'bg' => 'plain', 'ne' => 'एजेन्ट',                    'en' => 'Agent'],
        'crew'   => ['tpl' => 'bold',     'pal' => 'forest', 'bg' => 'plain', 'ne' => 'चालक र बस स्टाफ',           'en' => 'Driver & crew'],
        'nepal'  => ['tpl' => 'spine',    'pal' => 'nepal',  'bg' => 'plain', 'ne' => 'नेपाल डेस्क / ग्राहक सेवा', 'en' => 'Nepal desk / customer care'],
    ];

    private const WA_GREEN = '#169C4F';

    /** @var array<int, array<string, mixed>|null> saved designs read this request */
    private static array $saved = [];
    private static ?bool $tableOk = null;

    /* =================================================================
     *  A member's design: read, clean, save, choose
     * ================================================================= */

    /** @return array<string, string> */
    public static function pal(string $key): array
    {
        return match ($key) {
            'ocean' => ['dark' => '#0F6E7C', 'dark2' => '#0A4F5C', 'accent' => '#7FD6DC', 'accentL' => '#CFF1F3', 'accentD' => '#0A4F5C',
                        'ink' => '#0B3540', 'muted' => '#5B7880', 'soft' => '#E6F5F6', 'paper' => '#FFFFFF', 'line' => '#CFE5E8', 'on' => '#0B3540'],
            'forest' => ['dark' => '#0E3B2E', 'dark2' => '#082A20', 'accent' => '#C8F04A', 'accentL' => '#E6F9A8', 'accentD' => '#4F6C0C',
                         'ink' => '#0E3B2E', 'muted' => '#5C7268', 'soft' => '#EEF7E4', 'paper' => '#FFFFFF', 'line' => '#D5E6CC', 'on' => '#0E3B2E'],
            'earth' => ['dark' => '#6B4423', 'dark2' => '#4A2E15', 'accent' => '#F2C14E', 'accentL' => '#FBE7B0', 'accentD' => '#8A5F0C',
                        'ink' => '#3A2412', 'muted' => '#7D6650', 'soft' => '#FBF3E2', 'paper' => '#FFFBF2', 'line' => '#EAD9BC', 'on' => '#3A2412'],
            'corporate' => ['dark' => '#1F4E96', 'dark2' => '#163A72', 'accent' => '#E5484D', 'accentL' => '#FAD1D3', 'accentD' => '#B4262B',
                            'ink' => '#17305C', 'muted' => '#5D6680', 'soft' => '#EEF3FB', 'paper' => '#FFFFFF', 'line' => '#D9E2F1', 'on' => '#FFFFFF'],
            'night' => ['dark' => '#15171C', 'dark2' => '#2A2E38', 'accent' => '#D4A841', 'accentL' => '#F0D78C', 'accentD' => '#8A6A16',
                        'ink' => '#15171C', 'muted' => '#62666F', 'soft' => '#F1F1F3', 'paper' => '#FFFFFF', 'line' => '#DDDEE2', 'on' => '#15171C'],
            'ink' => ['dark' => '#16264C', 'dark2' => '#0F1B38', 'accent' => '#E46F1A', 'accentL' => '#F6C9A3', 'accentD' => '#B4520C',
                      'ink' => '#16264C', 'muted' => '#5E6A84', 'soft' => '#E7E1D2', 'paper' => '#F2EDE1', 'line' => '#D6CFBD', 'on' => '#FFFFFF'],
            'nepal' => ['dark' => '#B3122D', 'dark2' => '#7E0C1F', 'accent' => '#1D4FA3', 'accentL' => '#C9D8F2', 'accentD' => '#12264E',
                        'ink' => '#3B0A12', 'muted' => '#7A5A5E', 'soft' => '#FCECEE', 'paper' => '#FFFFFF', 'line' => '#F0D0D5', 'on' => '#FFFFFF'],
            default => ['dark' => '#1D4FA3', 'dark2' => '#12264E', 'accent' => '#F07C1F', 'accentL' => '#FFD2A8', 'accentD' => '#C25A0B',
                        'ink' => '#12264E', 'muted' => '#5D6680', 'soft' => '#EAF0FB', 'paper' => '#FFFFFF', 'line' => '#D7E0F2', 'on' => '#FFFFFF'],
        };
    }

    /**
     * A design with every key present and in range, whatever came in.
     *
     * @param array<string, mixed> $in
     * @return array{tpl: string, pal: string, bg: string, zoom: float, fx: float, fy: float, role: string, tag: string}
     */
    public static function clean(array $in): array
    {
        $tpl = strtolower(trim((string) ($in['tpl'] ?? '')));
        if (!isset(self::TEMPLATES[$tpl])) {
            $tpl = 'trust';
        }
        $pal = strtolower(trim((string) ($in['pal'] ?? '')));
        if (!isset(self::PALETTES[$pal])) {
            $pal = self::TEMPLATES[$tpl][2];
        }
        $bg = strtolower(trim((string) ($in['bg'] ?? '')));
        if (!isset(self::BACKGROUNDS[$bg])) {
            $bg = 'plain';
        }
        $num = static fn($v, float $lo, float $hi, float $def): float
            => is_numeric($v) ? max($lo, min($hi, round((float) $v, 2))) : $def;
        $line = static function ($v, int $max): string {
            $t = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $v)));
            return mb_substr($t, 0, $max);
        };
        return [
            'tpl'  => $tpl,
            'pal'  => $pal,
            'bg'   => $bg,
            'zoom' => $num($in['zoom'] ?? null, 1.0, 2.5, 1.0),
            'fx'   => $num($in['fx'] ?? null, 0.0, 1.0, 0.5),
            'fy'   => $num($in['fy'] ?? null, 0.0, 1.0, 0.3),
            'role' => $line($in['role'] ?? '', 40),
            'tag'  => $line($in['tag'] ?? '', 60),
        ];
    }

    /** Is the ap_card_design table there? (Before the migration every card simply keeps its old design.) */
    public static function ready(): bool
    {
        if (self::$tableOk === null) {
            try {
                Database::fetch('SELECT admin_id FROM ap_card_design LIMIT 1');
                self::$tableOk = true;
            } catch (Throwable $e) {
                self::$tableOk = false;
            }
        }
        return self::$tableOk;
    }

    /** The design the office saved for this member, or null. */
    public static function designFor(int $adminId): ?array
    {
        if ($adminId <= 0) {
            return null;
        }
        if (array_key_exists($adminId, self::$saved)) {
            return self::$saved[$adminId];
        }
        $d = null;
        if (self::ready()) {
            try {
                $row = Database::fetch('SELECT tpl, pal, bg, opts FROM ap_card_design WHERE admin_id = :a', ['a' => $adminId]);
                if ($row !== null) {
                    $opts = json_decode((string) ($row['opts'] ?? ''), true);
                    $d = self::clean((is_array($opts) ? $opts : []) + ['tpl' => $row['tpl'], 'pal' => $row['pal'], 'bg' => $row['bg']]);
                }
            } catch (Throwable $e) {
                $d = null;
            }
        }
        return self::$saved[$adminId] = $d;
    }

    /** @param array<string, mixed> $in */
    public static function save(int $adminId, array $in, int $by = 0): array
    {
        if ($adminId <= 0 || Database::fetch('SELECT id FROM admins WHERE id = :a', ['a' => $adminId]) === null) {
            throw new RuntimeException('No such member.');
        }
        if (!self::ready()) {
            throw new RuntimeException('Run database/upgrade-2026-12-01-aid1-card-design.sql first.');
        }
        $old = self::designFor($adminId);
        $d   = self::clean($in);
        $opts = json_encode(['zoom' => $d['zoom'], 'fx' => $d['fx'], 'fy' => $d['fy'], 'role' => $d['role'], 'tag' => $d['tag']],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        Database::pdo()->prepare(
            'INSERT INTO ap_card_design (admin_id, tpl, pal, bg, opts, updated_by, updated_at)
             VALUES (:a, :t, :p, :b, :o, :u, NOW())
             ON DUPLICATE KEY UPDATE tpl = VALUES(tpl), pal = VALUES(pal), bg = VALUES(bg), opts = VALUES(opts),
                                     updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)'
        )->execute(['a' => $adminId, 't' => $d['tpl'], 'p' => $d['pal'], 'b' => $d['bg'], 'o' => $opts, 'u' => $by > 0 ? $by : null]);
        self::$saved[$adminId] = $d;
        Logger::audit('agentpro.card_design', 'admin', (string) $adminId, $old, $d, 'Card design saved by admin #' . $by);
        return $d;
    }

    /** Back to the office's default design. */
    public static function clear(int $adminId, int $by = 0): void
    {
        if ($adminId <= 0 || !self::ready()) {
            return;
        }
        $old = self::designFor($adminId);
        Database::delete('ap_card_design', 'admin_id = :a', ['a' => $adminId]);
        self::$saved[$adminId] = null;
        if ($old !== null) {
            Logger::audit('agentpro.card_design', 'admin', (string) $adminId, $old, null, 'Card design removed by admin #' . $by);
        }
    }

    /**
     * Which of the five ROLE_DESIGNS a member gets (3 Dec 2026, mc1):
     * driver / conductor -> crew; any agent (person or agency) -> agent;
     * super-admin / manager -> lead; a +977 member or support -> nepal;
     * everyone else (counter, accountant, official, operations, scanner …) -> office.
     *
     * @param array<string, mixed> $m AgentPro::member() (or the same keys)
     */
    public static function roleGroup(array $m): string
    {
        $crew = strtolower((string) ($m['crewRole'] ?? ''));
        if (in_array($crew, ['driver', 'conductor'], true)) {
            return 'crew';
        }
        if (!empty($m['isAgent'])) {
            return 'agent';
        }
        $role = strtolower((string) ($m['role'] ?? ''));
        if (in_array($role, ['superadmin', 'manager'], true)) {
            return 'lead';
        }
        if (self::isNepal($m) || $role === 'support') {
            return 'nepal';
        }
        return 'office';
    }

    /** A +977 member (Nepal's colours on any design). */
    private static function isNepal(array $m): bool
    {
        return ($m['country'] ?? '') === 'NP' || (string) ($m['countryCode'] ?? '') === '977';
    }

    /**
     * One of the five role designs, cleaned; for a Nepal member ($m) in Nepal's colours.
     *
     * @param array<string, mixed> $m
     */
    public static function roleDesign(string $key, array $m = []): array
    {
        $r = self::ROLE_DESIGNS[$key] ?? self::ROLE_DESIGNS['office'];
        return self::clean(['tpl' => $r['tpl'], 'pal' => self::isNepal($m) ? 'nepal' : $r['pal'], 'bg' => $r['bg']]);
    }

    /** The role design drawn with this template ('' when the template is none of the five). */
    public static function roleKeyOf(string $tpl): string
    {
        foreach (self::ROLE_DESIGNS as $k => $r) {
            if ($r['tpl'] === $tpl) {
                return $k;
            }
        }
        return '';
    }

    /** "निर्देशक / एडमिन · Director / Admin" for a role design's template, else the template's own name. */
    public static function label(string $tpl): string
    {
        $k = self::roleKeyOf($tpl);
        if ($k !== '') {
            return self::ROLE_DESIGNS[$k]['ne'] . ' · ' . self::ROLE_DESIGNS[$k]['en'];
        }
        return isset(self::TEMPLATES[$tpl]) ? self::TEMPLATES[$tpl][0] : $tpl;
    }

    /**
     * Setting ap_card_role_auto (default OFF): a member with no saved Studio design
     * draws their role design wherever no design is asked (/me/, WhatsApp, print
     * sheets). The classic roll-back switch (ap_card_classic) still wins.
     */
    public static function roleAuto(): bool
    {
        return Settings::getBool('ap_card_role_auto', false) && !Settings::getBool('ap_card_classic', false);
    }

    /**
     * The design the system would choose for this person: their role design
     * (ROLE_DESIGNS via roleGroup), and a Nepal member gets Nepal's colours.
     */
    public static function auto(array $m): array
    {
        return self::roleDesign(self::roleGroup($m), $m);
    }

    /**
     * Which studio design draws this card, or null for the older designs.
     *   - $m['_design'] (the studio's live preview) wins;
     *   - an asked template key: that template, with the member's saved colours when
     *     the saved design is the same template, and the saved photo fit either way;
     *   - nothing asked: the member's saved design; with none saved and
     *     ap_card_role_auto ON, the member's role design (auto());
     *   - any other name (royal, modern, portrait …): null = the older designs.
     *
     * @param array<string, mixed> $m
     */
    public static function pick(array $m, string $variant = ''): ?array
    {
        if (isset($m['_design']) && is_array($m['_design'])) {
            return self::clean($m['_design']);
        }
        $v     = strtolower(trim($variant));
        $saved = self::designFor((int) ($m['id'] ?? 0));
        if (isset(self::TEMPLATES[$v])) {
            if ($saved !== null && $saved['tpl'] === $v) {
                return $saved;
            }
            $keep = $saved !== null ? ['zoom' => $saved['zoom'], 'fx' => $saved['fx'], 'fy' => $saved['fy'], 'role' => $saved['role'], 'tag' => $saved['tag']] : [];
            return self::clean(['tpl' => $v] + $keep);
        }
        if ($v !== '') {
            return null;
        }
        if ($saved !== null) {
            return $saved;
        }
        return self::roleAuto() ? self::auto($m) : null;
    }

    /* =================================================================
     *  The scene of one side
     * ================================================================= */

    /**
     * @param array<string, mixed> $m ApCard::prepare()d member
     * @param array<string, mixed> $design
     */
    public static function scene(array $m, string $side, array $design): ApScene
    {
        $m = ApCard::prepare($m);
        $d = self::clean($design);
        $p = self::pal($d['pal']);
        return match ($side) {
            'id-front' => match ($d['tpl']) {
                'spine' => self::idSpine($m, $d, $p),
                'frame' => self::idFrame($m, $d, $p),
                'bold'  => self::idBold($m, $d, $p),
                'corp'  => self::idCorp($m, $d, $p),
                'filigree' => self::idFiligree($m, $d, $p),
                default => self::idTrust($m, $d, $p),
            },
            'id-back'  => self::idBack($m, $d, $p),
            'vc-front' => self::vcFront($m, $d, $p),
            'vc-back'  => self::vcBack($m, $d, $p),
            default    => throw new RuntimeException('Unknown card side.'),
        };
    }

    /* ---------- small shared pieces ---------- */

    private static function code(array $m): string
    {
        return (string) (($m['idNo'] ?? '') !== '' ? $m['idNo'] : 'PENDING');
    }

    /** The line under the name: the office's own words when typed, else AUTHORISED AGENT / the designation. */
    private static function role(array $m, array $d): string
    {
        return $d['role'] !== '' ? mb_strtoupper($d['role']) : ApCard::classLine($m);
    }

    private static function phone(array $m): string
    {
        return (string) (($m['waDisplay'] ?? '') !== '' ? $m['waDisplay'] : ($m['callDisplay'] ?? ''));
    }

    private static function validTill(array $m): string
    {
        $v = (string) ($m['validUntil'] ?? '');
        return $v !== '' && strtotime($v) !== false ? date('d M Y', (int) strtotime($v)) : '';
    }

    private static function latin(string $t): bool
    {
        return preg_match('/^[\x20-\x7E]+$/', $t) === 1;
    }

    /** The member's own WhatsApp chat link ('' when no number is known). */
    public static function agentWaUrl(array $m): string
    {
        $wa = preg_replace('/\D/', '', (string) ($m['wa'] ?? '')) ?? '';
        return strlen($wa) >= 10 ? 'https://wa.me/' . $wa : '';
    }

    /**
     * The agent's QR on a white plate: their own WhatsApp ("scan to chat"); a
     * member without a number gets the card's verify page instead, so the
     * plate is never an empty box. Returns the caption to print under it.
     */
    private static function agentQr(ApScene $s, array $m, float $x, float $y, float $size, array $p): string
    {
        $wa = self::agentWaUrl($m);
        if ($wa !== '') {
            ApCard::qrPlate($s, $x, $y, $size, [$wa], self::WA_GREEN, $size >= 150, 4);
            return 'SCAN TO CHAT';
        }
        if ((string) ($m['cardToken'] ?? '') !== '') {
            ApCard::qrPlate($s, $x, $y, $size, [ApCard::verifyUrl($m)], $p['line']);
            return 'SCAN TO VERIFY';
        }
        ApCard::qrPlate($s, $x, $y, $size, [ApCard::chatUrl($m)], self::WA_GREEN, false, 4);
        return 'SCAN TO BOOK';
    }

    /** The photo in its slot (with the studio's fit), or the initials on a soft plate. */
    private static function photo(ApScene $s, array $m, array $d, float $x, float $y, float $w, float $h, float $r, string $shape, array $p): void
    {
        $abs = ApCard::photoAbs($m);
        if ($abs !== '') {
            $s->image($x, $y, $w, $h, $abs, $r, $shape, ['zoom' => $d['zoom'], 'fx' => $d['fx'], 'fy' => $d['fy']]);
            return;
        }
        if ($shape === 'circle') {
            $s->circle($x + $w / 2, $y + $h / 2, min($w, $h) / 2, $p['soft']);
        } else {
            $s->rect($x, $y, $w, $h, $p['soft'], $r);
        }
        $ini = '';
        foreach (preg_split('/\s+/u', trim((string) ($m['name'] ?? ''))) ?: [] as $part) {
            if ($part !== '' && mb_strlen($ini) < 2) {
                $ini .= mb_strtoupper(mb_substr($part, 0, 1));
            }
        }
        $sz = min($w, $h) * 0.34;
        $s->text($x + $w / 2, $y + $h / 2 + $sz * 0.36, $ini, 'popB', $sz, $p['dark'], 'middle', 1, 0.85);
    }

    /** The faint pattern over a field, cut to the field. */
    private static function pattern(ApScene $s, string $bg, float $x, float $y, float $w, float $h, string $color, float $op): void
    {
        if ($bg === 'plain' || $w <= 0 || $h <= 0) {
            return;
        }
        $s->clip($x, $y, $w, $h);
        switch ($bg) {
            case 'waves':
                ApCard::waves($s, $x, $y, $w, $h, $color, min(1.0, $op * 2.2), (int) ceil($h / 24) + 1, 24);
                break;
            case 'dots':
                $row = 0;
                for ($yy = $y + 14; $yy < $y + $h; $yy += 26, $row++) {
                    for ($xx = $x + 14 + ($row % 2) * 13; $xx < $x + $w; $xx += 26) {
                        $s->circle($xx, $yy, 2.4, $color, min(1.0, $op * 1.8));
                    }
                }
                break;
            case 'lines':
                for ($i = -$h; $i < $w; $i += 28) {
                    $s->line([[$x + $i, $y + $h], [$x + $i + $h, $y]], $color, 1.4, min(1.0, $op * 1.6));
                }
                break;
            case 'mandala':
                ApCard::rosette($s, $x + $w / 2, $y + $h * 0.42, max($w, $h) * 0.46, $color, min(1.0, $op * 1.5), 22, 8, 0.0);
                break;
        }
        $s->unclip();
    }

    /**
     * The office numbers a card prints, Nepal included: the company's own line(s)
     * (ApCard::proPhones), then — on an India letterhead — the Nepal office from
     * Settings 'nepal_phone' ("+977 … / …" = two numbers; the code on the first carries to a bare second).
     *
     * @return list<array{0: string, 1: string}> [LABEL, number]
     */
    public static function phones(array $m, int $max = 4): array
    {
        $rows = ApCard::proPhones($m);
        $co   = (array) ($m['company'] ?? []);
        if (($co['entity'] ?? 'IN') !== 'NP') {
            $seen = [];
            foreach ($rows as [, $num]) {
                $seen[substr(preg_replace('/\D/', '', $num) ?? '', -10)] = true;
            }
            $label = ApCard::bilingual() ? 'नेपाल कार्यालय · NEPAL OFFICE' : 'NEPAL OFFICE';
            $code  = '';
            foreach (preg_split('~\s*[/,;|]\s*~u', trim(Settings::getString('nepal_phone', ''))) ?: [] as $n) {
                $n = trim($n);
                $k = preg_replace('/\D/', '', $n) ?? '';
                if (strlen($k) < 8 || isset($seen[substr($k, -10)])) {
                    continue;
                }
                if (preg_match('/^\+\d{1,3}/', $n, $mm) === 1) {
                    $code = $mm[0];                        // "+977" on the first number carries to a bare second one
                } elseif ($code !== '' && strlen($k) <= 10) {
                    $n = $code . ' ' . $n;
                }
                $seen[substr($k, -10)] = true;
                $rows[] = [$label, $n];
            }
        }
        return array_slice($rows, 0, max(1, $max));
    }

    /** "shreehariglobal.in/id.php?c=…" — the verify link as print (no scheme). */
    private static function verifyText(array $m): string
    {
        if ((string) ($m['cardToken'] ?? '') === '') {
            return '';
        }
        return (string) preg_replace('~^https?://(www\.)?~i', '', ApCard::verifyUrl($m));
    }

    /* =================================================================
     *  ID fronts (540 x 856 = 54 x 85.6 mm)
     * ================================================================= */

    /** 1 · Vertical Name: a large photo, the name running up the left spine. */
    private static function idSpine(array $m, array $d, array $p): ApScene
    {
        $co = (array) $m['company'];
        $nf = !empty($m['nepalFirst']);
        [$w1, $w2] = ApCard::proWordmark($co);
        $name = trim((string) ($m['name'] ?? ''));
        $s = new ApScene(540, 856, 32);
        $s->grad(0, 0, 540, 856, $p['dark'], $p['dark2'], 'v');
        self::pattern($s, $d['bg'], 128, 0, 412, 856, '#FFFFFF', 0.06);
        $s->rect(0, 0, 128, 856, '#FFFFFF', 0, ['op' => 0.10]);

        $s->rect(382, 22, 134, 72, '#FFFFFF', 14);
        $s->art(389, 27, 120, 62, ApCard::LOGO);
        $s->text(146, 50, $w1, 'popB', 17, '#FFFFFF', 'start', 0.4, 1.0, 226);
        if ($w2 !== '') {
            $s->text(147, 68, $w2, 'popM', 9.5, $p['accentL'], 'start', 2, 1.0, 226);
        }
        ApCard::flags($s, 147, 78, 14, 'start', $nf, true);

        [$px, $py, $pw, $ph] = [146, 112, 370, 452];
        $s->rect($px - 5, $py - 5, $pw + 10, $ph + 10, '#FFFFFF', 30, ['op' => 0.92]);
        self::photo($s, $m, $d, $px, $py, $pw, $ph, 26, 'round', $p);
        ApCard::kycMark($s, $m, $px + $pw - 36, $py + 36, $px + $pw / 2, $py + 30);

        $role = self::role($m, $d);
        $rw = min($pw - 40, ApCard::measure('popS', 15, $role, 2) + 48);
        $s->rect($px + $pw / 2 - $rw / 2, $py + $ph - 24, $rw, 46, $p['paper'], 23);
        $s->text($px + $pw / 2, $py + $ph + 5, $role, 'popS', 15, $p['ink'], 'middle', 2, 1.0, $rw - 36);

        // The spine: the name (Latin) reading bottom to top; a Nepali name stays level below the photo.
        $y = 614.0;
        if (self::latin($name)) {
            $s->vtext(86, 428, mb_strtoupper($name), 'popB', 58, '#FFFFFF', 1.0, 760);
        } else {
            $s->vtext(84, 428, !empty($m['isAgent']) ? 'AGENT' : 'STAFF', 'popB', 54, '#FFFFFF', 0.9, 700);
            $s->text(146, $y + 6, $name, 'popB', 24, '#FFFFFF', 'start', 0, 1.0, 232);
            $y += 34;
        }
        $s->text(146, $y, ApCard::codeLabel($m), 'popM', 12, $p['accentL'], 'start', 1.6);
        $s->text(146, $y + 40, self::code($m), 'monoB', 34, '#FFFFFF', 'start', 0.6, 1.0, 232);
        $ph1 = self::phone($m);
        if ($ph1 !== '') {
            ApCard::waGlyph($s, 157, $y + 68, 11);
            $s->text(176, $y + 74, $ph1, 'popS', 15.5, '#FFFFFF', 'start', 0.2, 1.0, 200);
        }
        $vt = self::validTill($m);
        if ($vt !== '' && $y + 104 < 790) {
            $s->text(146, $y + 104, 'VALID TILL  ' . $vt, 'popM', 11.5, $p['accentL'], 'start', 1.2, 1.0, 232);
        }
        $cap = self::agentQr($s, $m, 392, 590, 124, $p);
        $s->text(454, 736, $cap, 'popS', 10.5, '#FFFFFF', 'middle', 1.4);

        $s->rect(0, 800, 540, 56, '#000000', 0, ['op' => 0.18]);
        $s->text(334, 834, 'www.' . ApCard::web($co), 'popM', 14.5, '#FFFFFF', 'middle', 1.2, 1.0, 380);
        return $s;
    }

    /** 2 · Collector Frame: a framed photo window, a name plate across its foot, an "about" box. */
    private static function idFrame(array $m, array $d, array $p): ApScene
    {
        $co = (array) $m['company'];
        $nf = !empty($m['nepalFirst']);
        [$w1, $w2] = ApCard::proWordmark($co);
        $s = new ApScene(540, 856, 32);
        $s->rect(0, 0, 540, 856, $p['dark']);
        $s->grad(16, 16, 508, 824, $p['paper'], $p['soft'], 'v', 20);
        self::pattern($s, $d['bg'], 16, 16, 508, 824, $p['dark'], 0.07);

        $s->rect(40, 34, 460, 58, '#FFFFFF', 12, ['stroke' => $p['dark'], 'sw' => 3]);
        $s->art(50, 39, 84, 48, ApCard::LOGO);
        $s->text(146, 60, $w1, 'popB', 17, $p['ink'], 'start', 0.4, 1.0, 262);
        if ($w2 !== '') {
            $s->text(147, 78, $w2, 'popM', 9, $p['muted'], 'start', 2, 1.0, 262);
        }
        ApCard::flags($s, 488, 52, 20, 'end', $nf, false);

        $s->rect(40, 104, 460, 410, $p['dark'], 18);
        $s->rect(44, 108, 452, 402, $p['accent'], 15);
        self::photo($s, $m, $d, 48, 112, 444, 394, 12, 'round', $p);
        ApCard::kycMark($s, $m, 456, 148, 270, 142);

        $s->rect(56, 480, 428, 68, '#FFFFFF', 14, ['stroke' => $p['dark'], 'sw' => 3.4]);
        foreach ([86, 454] as $cx) {
            $s->shape([['M', $cx, 502], ['L', $cx + 11, 514], ['L', $cx, 526], ['L', $cx - 11, 514], ['Z']], $p['accent']);
        }
        $s->textFit(270, 525, trim((string) ($m['name'] ?? '')), 'popB', 27, $p['ink'], 'middle', 320, 0, 1);

        $s->rect(40, 564, 460, 178, '#FFFFFF', 14, ['stroke' => $p['line'], 'sw' => 2]);
        $s->text(270, 596, self::role($m, $d), 'popS', 15, $p['accentD'], 'middle', 2.2, 1.0, 420);
        $s->rect(64, 608, 412, 1.4, $p['line']);
        $s->text(64, 634, ApCard::codeLabel($m), 'popM', 11, $p['muted'], 'start', 1.4);
        $s->text(64, 666, self::code($m), 'monoB', 27, $p['ink'], 'start', 0.6, 1.0, 270);
        $ph1 = self::phone($m);
        if ($ph1 !== '') {
            $s->text(64, 694, 'WHATSAPP', 'popM', 10.5, $p['muted'], 'start', 1.4);
            $s->text(64, 720, $ph1, 'popS', 16, $p['ink'], 'start', 0.2, 1.0, 270);
        }
        self::agentQr($s, $m, 364, 618, 112, $p);

        $tag = !empty($m['isAgent']) ? (!empty($m['isOrg']) ? 'AGENCY' : 'AGENT') : 'STAFF';
        $s->rect(320, 756, 180, 44, $p['dark'], 10);
        $s->text(410, 784, $tag, 'popS', 15, '#FFFFFF', 'middle', 3, 1.0, 160);
        $vt = self::validTill($m);
        if ($vt !== '') {
            $s->text(42, 772, 'VALID TILL', 'popM', 10, $p['muted'], 'start', 1.4);
            $s->text(42, 794, $vt, 'popS', 14, $p['ink']);
        }
        $s->text(270, 830, 'www.' . ApCard::web($co), 'popM', 12.5, $p['ink'], 'middle', 1.2, 0.85, 440);
        return $s;
    }

    /** 3 · Bold Portrait: a dark field, a bright panel behind the photo, a bright foot with the code. */
    private static function idBold(array $m, array $d, array $p): ApScene
    {
        $co = (array) $m['company'];
        $nf = !empty($m['nepalFirst']);
        [$w1, $w2] = ApCard::proWordmark($co);
        $s = new ApScene(540, 856, 32);
        $s->grad(0, 0, 540, 856, $p['dark'], $p['dark2'], 'v');
        self::pattern($s, $d['bg'], 0, 0, 540, 690, $p['accent'], 0.07);

        $s->rect(40, 26, 98, 58, '#FFFFFF', 12);
        $s->art(45, 30, 88, 50, ApCard::LOGO);
        $s->text(152, 52, $w1, 'popB', 19, '#FFFFFF', 'start', 0.5, 1.0, 270);
        if ($w2 !== '') {
            $s->text(153, 72, $w2, 'popM', 10, $p['accentL'], 'start', 2.2, 1.0, 270);
        }
        ApCard::flags($s, 500, 36, 20, 'end', $nf, true);

        $s->rect(70, 112, 400, 412, $p['accent'], 50);
        self::photo($s, $m, $d, 84, 126, 372, 384, 38, 'round', $p);
        ApCard::kycMark($s, $m, 432, 150, 270, 156);

        $last = $s->textFit(270, 582, trim((string) ($m['name'] ?? '')), 'popB', 34, '#FFFFFF', 'middle', 470);
        $s->rect(215, $last + 16, 110, 2.4, $p['accent']);
        $s->text(270, $last + 46, self::role($m, $d), 'popM', 15, $p['accentL'], 'middle', 3, 1.0, 460);

        $s->rect(40, 694, 460, 200, $p['accent'], 28);
        $s->text(66, 730, ApCard::codeLabel($m), 'popM', 11.5, $p['on'], 'start', 1.6, 0.8);
        $s->text(66, 768, self::code($m), 'monoB', 32, $p['on'], 'start', 0.6, 1.0, 270);
        $ph1 = self::phone($m);
        if ($ph1 !== '') {
            $s->text(66, 798, $ph1, 'popS', 15.5, $p['on'], 'start', 0.2, 1.0, 270);
        }
        $s->text(66, 828, 'www.' . ApCard::web($co), 'popM', 12, $p['on'], 'start', 0.8, 0.85, 270);
        $cap = self::agentQr($s, $m, 364, 708, 116, $p);
        $s->text(422, 842, $cap, 'popS', 9.5, $p['on'], 'middle', 1.2);
        return $s;
    }

    /** 4 · Corporate Clean: white, two corner bars, the logo on top, neat detail rows. */
    private static function idCorp(array $m, array $d, array $p): ApScene
    {
        $co = (array) $m['company'];
        $nf = !empty($m['nepalFirst']);
        [$w1, $w2] = ApCard::proWordmark($co);
        $s = new ApScene(540, 856, 32);
        $s->rect(0, 0, 540, 856, $p['paper']);
        self::pattern($s, $d['bg'], 0, 0, 540, 856, $p['dark'], 0.05);
        self::corners($s, 540, 856, $p);

        $s->art(170, 40, 200, 86, ApCard::LOGO);
        $s->text(270, 152, $w1, 'popB', 21, $p['dark'], 'middle', 0.6, 1.0, 430);
        if ($w2 !== '') {
            $s->text(270, 171, $w2, 'popM', 10.5, $p['muted'], 'middle', 2.4, 1.0, 430);
        }
        ApCard::flags($s, 270, 181, 15, 'middle', $nf, false);

        $s->rect(155, 212, 230, 282, $p['dark'], 12);
        self::photo($s, $m, $d, 161, 218, 218, 270, 8, 'round', $p);
        ApCard::kycMark($s, $m, 372, 476, 270, 492);

        $last = $s->textFit(270, 548, trim((string) ($m['name'] ?? '')), 'popB', 32, $p['dark'], 'middle', 460);
        $role = self::role($m, $d);
        $rw = min(440, ApCard::measure('popS', 14, $role, 1.6) + 44);
        $s->rect(270 - $rw / 2, $last + 14, $rw, 36, $p['accent'], 6);
        $s->text(270, $last + 38, $role, 'popS', 14, $p['on'], 'middle', 1.6, 1.0, $rw - 30);

        $rows = array_values(array_filter([
            ['ID No', self::code($m)],
            ['Mobile', self::phone($m)],
            ['Branch', trim((string) ($m['branch'] ?? ''))],
            ['Valid', self::validTill($m)],
        ], static fn(array $r): bool => $r[1] !== ''));
        $y = $last + 84;
        foreach ($rows as [$label, $value]) {
            if ($y > 734) {
                break;
            }
            $s->text(92, $y, $label, 'popS', 14, $p['dark']);
            $s->text(178, $y, ':', 'popS', 14, $p['dark']);
            $s->text(194, $y, $value, $label === 'ID No' ? 'monoB' : 'pop', 14.5, $p['ink'], 'start', 0, 1.0, 290);
            $y += 27;
        }
        $cap = self::agentQr($s, $m, 222, 742, 96, $p);
        $s->text(206, 796, 'www.' . ApCard::web($co), 'popM', 10.5, $p['muted'], 'end', 0.6, 1.0, 170);
        $s->text(334, 796, $cap, 'popS', 10.5, $p['dark'], 'start', 1.2, 1.0, 170);
        return $s;
    }

    /** The two corner bars of the corporate card (ID or visiting card). */
    private static function corners(ApScene $s, float $w, float $h, array $p, float $in = 26.0): void
    {
        $t = 18.0;
        $s->rect($w - 150, 0, 150, $t, $p['dark']);
        $s->rect($w - $t, 0, $t, min(220, $h * 0.42), $p['dark']);
        $s->rect(0, $h - $t, 150, $t, $p['accent']);
        $s->rect(0, $h - min(220, $h * 0.42), $t, min(220, $h * 0.42), $p['accent']);
        $s->line([[$in, min(190, $h * 0.36)], [$in, $in], [190, $in]], $p['accent'], 3);
        $s->line([[$w - $in, $h - min(190, $h * 0.36)], [$w - $in, $h - $in], [$w - 190, $h - $in]], $p['dark'], 3);
    }

    /** 5 · Travel Partner: the S Hari look — the big wordmark, a round photo, "WhatsApp available", scan to chat. */
    private static function idTrust(array $m, array $d, array $p): ApScene
    {
        $co = (array) $m['company'];
        $nf = !empty($m['nepalFirst']);
        [$w1, $w2] = ApCard::proWordmark($co);
        $s = new ApScene(540, 856, 32);
        $s->rect(0, 0, 540, 856, $p['paper']);
        self::pattern($s, $d['bg'], 0, 190, 540, 666, $p['dark'], 0.05);
        $s->shape([['M', 540, 792], ['C', 508, 826, 436, 846, 300, 856], ['L', 540, 856], ['Z']], $p['dark2'], 0.92);
        $s->shape([['M', 540, 776], ['C', 504, 814, 428, 838, 280, 856], ['L', 300, 856], ['C', 436, 846, 508, 826, 540, 792], ['Z']], $p['accent']);

        $tag = $d['tag'] !== '' ? $d['tag'] : (trim((string) ($co['cardTagline'] ?? '')) ?: 'Your Trusted Travel Partner');
        ApCard::flags($s, 270, 16, 15, 'middle', $nf, false);
        $s->text(270, 54, $tag, 'popS', 13, $p['dark'], 'middle', 0.6, 1.0, 480);
        $s->art(24, 66, 124, 88, ApCard::LOGO);
        $s->text(158, 110, $w1, 'popB', 37, $p['dark'], 'start', 0.2, 1.0, 362);
        if ($w2 !== '') {
            $s->text(160, 138, $w2, 'popB', 14, $p['dark'], 'start', 3.2, 1.0, 362);
        }
        $service = trim((string) ($co['service'] ?? '')) ?: 'India & Nepal Travel Service';
        $s->text(270, 178, $service, 'popS', 15.5, $p['ink'], 'middle', 0.4, 1.0, 490);

        $s->vtext(36, 440, ApCard::codeLabel($m) . ' : ' . self::code($m), 'popS', 14.5, $p['dark'], 1.0, 380);

        [$cx, $cy, $R] = [270, 326, 118];
        $s->circle($cx, $cy, $R + 11, $p['dark'], 0.22);
        $s->circle($cx, $cy, $R + 6, '#FFFFFF');
        self::photo($s, $m, $d, $cx - $R, $cy - $R, 2 * $R, 2 * $R, $R, 'circle', $p);
        ApCard::kycMark($s, $m, $cx + 86, $cy + 86, $cx, $cy + $R + 4);

        $role = $d['role'] !== '' ? $d['role'] : (!empty($m['isAgent']) ? (!empty($m['isOrg']) ? 'Authorised Agency' : 'Customer Service Agent')
            : (trim((string) ($m['designation'] ?? '')) ?: 'Office Staff'));
        $rw = min(470, ApCard::measure('popS', 17, $role, 0.2));
        $s->text(270, 494, $role, 'popS', 17, $p['dark'], 'middle', 0.2, 1.0, 470);
        $s->rect(270 - $rw / 2, 500, $rw, 1.8, $p['dark']);
        $last = $s->textFit(270, 546, trim((string) ($m['name'] ?? '')), 'popB', 36, $p['dark'], 'middle', 470);
        $ph1 = self::phone($m);
        if ($ph1 !== '') {
            $s->text(270, $last + 42, $ph1, 'popB', 26, $p['dark'], 'middle', 1.4, 1.0, 470);
        }

        $q  = 146.0;
        $qy = min(620.0, max(606.0, $last + 60));
        $cap = self::agentQr($s, $m, 326, $qy, $q, $p);
        $s->text(326 + $q / 2, $qy + $q + 19, $cap, 'popS', 12, $p['dark'], 'middle', 1.4);
        if (self::agentWaUrl($m) !== '') {
            ApCard::waGlyph($s, 150, $qy + 38, 30);
            $s->text(150, $qy + 96, 'WhatsApp', 'popB', 18, $p['dark'], 'middle');
            $s->text(150, $qy + 118, 'Available', 'popB', 18, $p['dark'], 'middle');
        }
        ApCard::icon($s, 'web', 44, 824, 13, $p['dark'], '#FFFFFF');
        $s->text(64, 830, ApCard::web($co), 'popB', 16, $p['dark'], 'start', 0, 1.0, 190);
        return $s;
    }

    /* =================================================================
     *  6 · Filigree — the engraved card (1 Dec 2026)
     * ================================================================= */

    /**
     * The engraved field: ideal flow parting round a circle (centre $cx,$cy, radius
     * $a), inclined 31.5 degrees, ruled at psi = k x $pitch and cut to the box. Every
     * fifth line is an index line; the middle one arrives at the circle square-on and
     * leaves on the far side. Line $warm is the one drawn in the accent colour: it
     * alone may run past the box, as far as $warmBox [x0, y0, x1, y1].
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $warmBox
     */
    private static function field(ApScene $s, float $bx, float $by, float $bw, float $bh, float $cx, float $cy, float $a,
                                  array $p, float $pitch, int $warm, array $warmBox): void
    {
        $th = deg2rad(31.5);
        $eu = [cos($th), -sin($th)];                          // along the flow, rising to the right
        $ev = [sin($th), cos($th)];                           // across it
        $at = static fn(float $u, float $v): array => [round($cx + $u * $eu[0] + $v * $ev[0], 2), round($cy + $u * $eu[1] + $v * $ev[1], 2)];
        // v(u) on the streamline psi: v (1 - a^2 / (u^2 + v^2)) = psi, outside the circle
        $vOn = static function (float $psi, float $u) use ($a): float {
            $q  = abs($psi);
            $lo = abs($u) < $a ? sqrt($a * $a - $u * $u) : 0.0;
            $hi = $q + $a + 1;
            for ($i = 0; $i < 34; $i++) {
                $mid = ($lo + $hi) / 2;
                if ($mid * (1 - $a * $a / ($u * $u + $mid * $mid)) - $q < 0) { $lo = $mid; } else { $hi = $mid; }
            }
            return ($psi < 0 ? -1 : 1) * ($lo + $hi) / 2;
        };
        $reach = hypot(max($cx - $bx, $bx + $bw - $cx), max($cy - $by, $by + $bh - $cy)) + 10;
        // the run of one streamline that crosses a box (a little either side, so the cut is clean)
        $run = static function (float $psi, array $box) use ($at, $vOn, $a, $reach): array {
            $all = [];
            for ($u = -$reach; $u <= $reach; $u += abs($u) < 2.4 * $a ? 2.4 : 6.5) {
                $all[] = $at($u, $vOn($psi, $u));
            }
            $in = static fn(array $q): bool => $q[0] >= $box[0] - 7 && $q[0] <= $box[2] + 7 && $q[1] >= $box[1] - 7 && $q[1] <= $box[3] + 7;
            $first = null;
            $last  = null;
            foreach ($all as $i => $q) {
                if ($in($q)) { $first ??= $i; $last = $i; }
            }
            return $first === null ? [] : array_slice($all, max(0, $first - 1), $last - $first + 3);
        };
        $box = [$bx, $by, $bx + $bw, $by + $bh];
        $s->clip($bx, $by, $bw, $bh);
        $K = (int) ceil($reach / $pitch);
        for ($k = -$K; $k <= $K; $k++) {
            if ($k === $warm) {
                continue;
            }
            if ($k === 0) {                                   // the dividing line: straight in, straight out
                $s->line([$at(-$reach, 0), $at(-$a, 0)], $p['dark'], 1.5);
                $s->line([$at($a, 0), $at($reach, 0)], $p['dark'], 1.5);
                continue;
            }
            $pts = $run($k * $pitch, $box);
            if (count($pts) > 1) {
                $s->line($pts, $p['dark'], $k % 5 === 0 ? 1.5 : 0.75);
            }
        }
        $s->unclip();
        $s->line([[$bx, $by], [$bx + $bw, $by], [$bx + $bw, $by + $bh], [$bx, $by + $bh], [$bx, $by]], $p['dark'], 1.6);
        $pts = $run($warm * $pitch, $warmBox);
        if (count($pts) > 1) {
            // cut exactly at its own limits (on a visiting card it may not run on into the words)
            $s->clip($warmBox[0], $warmBox[1], $warmBox[2] - $warmBox[0], $warmBox[3] - $warmBox[1]);
            $s->line($pts, $p['accent'], 2.6);
            $s->unclip();
        }
    }

    /** The aperture the field parts round, holding the photo: a ring, a hairline, the picture. */
    private static function aperture(ApScene $s, array $m, array $d, float $cx, float $cy, float $a, array $p): void
    {
        $s->circle($cx, $cy, $a, $p['paper']);
        $s->ring($cx, $cy, $a, 1.7, $p['dark']);
        $s->ring($cx, $cy, $a - 4.5, 0.7, $p['dark']);
        $R = $a - 9;
        self::photo($s, $m, $d, $cx - $R, $cy - $R, 2 * $R, 2 * $R, $R, 'circle', $p);
        ApCard::kycMark($s, $m, $cx + $R * 0.74, $cy + $R * 0.74, $cx, $cy + $R + 2);
    }

    /** One line of microprint (0.5 mm type) filling $w: the card's own code and the company, over and over. */
    private static function microprint(ApScene $s, float $x, float $y, float $w, string $unit, string $color): void
    {
        $size = 5.2;
        $uw = ApCard::measure('mono', $size, $unit, 0.5);
        if ($uw <= 0 || preg_match('/^[\x20-\x7E\x{00B7}]+$/u', $unit) !== 1) {
            return;
        }
        $text = rtrim(str_repeat($unit, max(1, (int) floor($w / $uw))), " \u{00B7}");
        $s->text($x, $y, $text, 'mono', $size, $color, 'start', 0.5, 0.82, $w);
    }

    /** 6 · Filigree: fine engraved lines parting round the photo; the one warm line leaves the frame. */
    private static function idFiligree(array $m, array $d, array $p): ApScene
    {
        $co = (array) $m['company'];
        $nf = !empty($m['nepalFirst']);
        [$w1, $w2] = ApCard::proWordmark($co);
        $s = new ApScene(540, 856, 32);
        $s->rect(0, 0, 540, 856, $p['paper']);

        $s->art(28, 22, 104, 64, ApCard::LOGO);
        $s->text(146, 50, $w1, 'popB', 21, $p['dark'], 'start', 0.5, 1.0, 290);
        if ($w2 !== '') {
            $s->text(147, 69, $w2, 'popM', 10, $p['muted'], 'start', 2.4, 1.0, 290);
        }
        ApCard::flags($s, 512, 32, 20, 'end', $nf, false);

        [$bx, $by, $bw, $bh] = [28.0, 104.0, 484.0, 420.0];
        [$cx, $cy, $a] = [270.0, 314.0, 128.0];
        self::field($s, $bx, $by, $bw, $bh, $cx, $cy, $a, $p, 7.2, -3, [0.0, 0.0, 540.0, 856.0]);
        self::aperture($s, $m, $d, $cx, $cy, $a, $p);
        self::microprint($s, $bx, $by + $bh + 12, $bw, self::code($m) . " \u{00B7} " . $w1 . " \u{00B7} ", $p['dark']);

        $last = $s->textFit(270, 586, trim((string) ($m['name'] ?? '')), 'popB', 33, $p['ink'], 'middle', 470);
        $s->text(270, $last + 29, self::role($m, $d), 'popM', 13.5, $p['muted'], 'middle', 3.2, 1.0, 460);
        $s->rect(40, $last + 46, 460, 1.2, $p['line']);

        $y = $last + 58;
        $s->text(40, $y + 16, ApCard::codeLabel($m), 'popM', 11, $p['muted'], 'start', 1.6);
        $s->text(40, $y + 52, self::code($m), 'monoB', 30, $p['dark'], 'start', 0.6, 1.0, 320);
        $ph1 = self::phone($m);
        if ($ph1 !== '') {
            ApCard::waGlyph($s, 51, $y + 78, 11);
            $s->text(70, $y + 84, $ph1, 'popS', 15.5, $p['ink'], 'start', 0.2, 1.0, 290);
        }
        $vt = self::validTill($m);
        if ($vt !== '') {
            $s->text(40, $y + 110, 'VALID TILL  ' . $vt, 'popM', 11, $p['muted'], 'start', 1.2, 1.0, 320);
        }
        $cap = self::agentQr($s, $m, 388, $y + 2, 112, $p);
        $s->text(444, $y + 130, $cap, 'popS', 9.5, $p['ink'], 'middle', 1.4);

        $s->rect(40, 812, 460, 1.2, $p['line']);
        $s->text(270, 838, 'www.' . ApCard::web($co), 'popM', 13, $p['dark'], 'middle', 1.6, 1.0, 440);
        return $s;
    }

    /* =================================================================
     *  ID back — one layout, dressed per template:
     *  the COMPANY half (WhatsApp QR, numbers, website) over the AGENT half
     *  (own WhatsApp QR, name, code).
     * ================================================================= */

    private static function idBack(array $m, array $d, array $p): ApScene
    {
        $co  = (array) $m['company'];
        $tpl = $d['tpl'];
        [$w1, $w2] = ApCard::proWordmark($co);
        $reg = ApCard::regLine($co);
        $bi  = ApCard::bilingual();
        $s = new ApScene(540, 856, 32);
        $s->rect(0, 0, 540, 856, $p['paper']);

        // ---- the head, per template ----
        $darkHead = in_array($tpl, ['spine', 'bold'], true);
        if ($tpl === 'spine') {
            $s->grad(0, 0, 540, 132, $p['dark'], $p['dark2'], 'h');
            $s->rect(0, 0, 128, 132, '#FFFFFF', 0, ['op' => 0.10]);
        } elseif ($tpl === 'bold') {
            $s->grad(0, 0, 540, 132, $p['dark'], $p['dark2'], 'v');
            $s->rect(0, 132, 540, 5, $p['accent']);
        } elseif ($tpl === 'frame') {
            $s->rect(0, 0, 540, 856, $p['dark']);
            $s->grad(16, 16, 508, 824, $p['paper'], $p['soft'], 'v', 20);
            $s->rect(32, 30, 476, 100, '#FFFFFF', 12, ['stroke' => $p['dark'], 'sw' => 3]);
        } elseif ($tpl === 'corp') {
            self::corners($s, 540, 856, $p);
        } elseif ($tpl === 'filigree') {
            $s->rect(36, 133, 468, 1.6, $p['dark']);
            $s->rect(36, 132.4, 72, 2.8, $p['accent']);
        } else {
            $s->shape([['M', 540, 808], ['C', 518, 834, 476, 850, 410, 856], ['L', 540, 856], ['Z']], $p['dark2'], 0.92);
            $s->rect(36, 134, 468, 2.4, $p['accent']);
        }
        self::pattern($s, $d['bg'], 20, 140, 500, 660, $p['dark'], 0.045);
        $hx = $tpl === 'frame' ? 46 : ($tpl === 'corp' ? 46 : 28);
        if ($darkHead) {
            $s->rect($hx - 4, 30, 112, 70, '#FFFFFF', 14);
        }
        $s->art($hx + 2, 34, 100, 62, ApCard::LOGO);
        $hc = $darkHead ? '#FFFFFF' : $p['dark'];
        $s->text($hx + 122, 60, $w1, 'popB', 21, $hc, 'start', 0.5, 1.0, 330);
        if ($w2 !== '') {
            $s->text($hx + 123, 79, $w2, 'popM', 10.5, $darkHead ? $p['accentL'] : $p['muted'], 'start', 2.4, 1.0, 330);
        }
        if ($reg !== '') {
            $s->text($hx + 123, 101, $reg, 'mono', 11.5, $hc, 'start', 0.2, 0.85, 330);
        }

        // ---- the company half ----
        $s->mixed(36, 174, $bi ? 'कम्पनी · COMPANY' : 'COMPANY', 'popS', 12.5, $p['dark'], 'start', 200, 1.6);
        $s->rect(206, 169, 298, 1.4, $p['line']);
        ApCard::qrPlate($s, 36, 190, 176, [ApCard::chatUrl($m)], self::WA_GREEN, true, 4);
        $s->text(124, 386, 'WhatsApp · Booking', 'popS', 11.5, $p['ink'], 'middle', 0.4, 1.0, 180);
        $y = 208.0;
        foreach (self::phones($m, 3) as [$label, $num]) {
            $s->mixed(234, $y, $label, 'popM', 10.5, $p['muted'], 'start', 270, 0.6);
            $s->text(234, $y + 22, $num, 'monoB', 16.5, $p['ink'], 'start', 0.1, 1.0, 270);
            $y += 50;
        }
        ApCard::icon($s, 'web', 246, 374, 12, $p['dark'], '#FFFFFF');
        $s->text(266, 380, 'www.' . ApCard::web($co), 'popS', 15.5, $p['dark'], 'start', 0.2, 1.0, 238);

        // ---- the agent half ----
        $s->rect(36, 410, 468, 1.4, $p['line']);
        $s->mixed(36, 440, $bi ? (ApCard::classLineNe($m) . ' · ' . (!empty($m['isAgent']) ? 'AGENT' : 'STAFF')) : (!empty($m['isAgent']) ? 'AGENT' : 'STAFF'),
            'popS', 12.5, $p['dark'], 'start', 260, 1.6);
        $cap = self::agentQr($s, $m, 328, 456, 176, $p);
        $s->text(416, 652, $cap, 'popS', 11.5, $p['ink'], 'middle', 1.2);
        $last = $s->textFit(36, 486, trim((string) ($m['name'] ?? '')), 'popB', 21, $p['ink'], 'start', 276, 0, 2);
        $s->text(36, $last + 22, self::role($m, $d), 'popM', 11.5, $p['muted'], 'start', 1.2, 1.0, 276);
        $s->text(36, $last + 52, ApCard::codeLabel($m), 'popM', 10.5, $p['muted'], 'start', 1.4);
        $s->text(36, $last + 82, self::code($m), 'monoB', 25, $p['dark'], 'start', 0.6, 1.0, 276);
        $ph1 = self::phone($m);
        if ($ph1 !== '') {
            ApCard::waGlyph($s, 47, $last + 108, 11);
            $s->text(66, $last + 114, $ph1, 'popS', 15, $p['ink'], 'start', 0.2, 1.0, 246);
        }
        $vt = self::validTill($m);
        if ($vt !== '' && $last + 142 < 660) {
            $s->text(36, $last + 142, 'VALID TILL  ' . $vt, 'popM', 11, $p['muted'], 'start', 1.2);
        }

        // ---- terms, the verify link, the signature ----
        $y = 688.0;
        foreach (ApCard::wrap(ApCard::NE['terms'], 'deva', 11.5, 468, 2) as $ln) {
            $s->text(36, $y, $ln, 'deva', 11.5, $p['muted']);
            $y += 16;
        }
        foreach (ApCard::wrap('This card is company property and not transferable. If found, please call the office.', 'pop', 10.5, 468, 2) as $ln) {
            $s->text(36, $y + 2, $ln, 'pop', 10.5, $p['muted']);
            $y += 15;
        }
        $vf = self::verifyText($m);
        if ($vf !== '') {
            $s->text(36, 770, 'Verify: ' . $vf, 'mono', 9.5, $p['ink'], 'start', 0, 0.85, 286);
        }
        $issued = (string) ($m['cardIssued'] ?? '');
        if ($issued !== '' && strtotime($issued) !== false) {
            $s->text(36, 790, 'ISSUED  ' . date('d M Y', (int) strtotime($issued)), 'popM', 10, $p['muted'], 'start', 1.2);
        }
        $sig = ApCard::signatory($co);
        $s->rect(340, 764, 164, 1.2, $p['ink'], 0, ['op' => 0.6]);
        $s->text(422, 778, 'AUTHORISED SIGNATORY', 'popM', 8.5, $p['muted'], 'middle', 1.2);
        if ($sig !== '') {
            $s->text(422, 792, $sig, 'pop', 10.5, $p['ink'], 'middle', 0, 1.0, 164);
        }

        // ---- the foot, per template ----
        $web = 'www.' . ApCard::web($co);
        if ($tpl === 'spine') {
            $s->grad(0, 808, 540, 48, $p['dark'], $p['dark2'], 'h');
            $s->text(270, 838, $web, 'popM', 14, '#FFFFFF', 'middle', 1.4, 1.0, 480);
        } elseif ($tpl === 'bold') {
            $s->rect(0, 808, 540, 48, $p['accent']);
            $s->text(270, 838, $web, 'popS', 14, $p['on'], 'middle', 1.4, 1.0, 480);
        } elseif ($tpl === 'frame') {
            $s->rect(170, 802, 200, 30, $p['dark'], 8);
            $s->text(270, 822, $web, 'popM', 11.5, '#FFFFFF', 'middle', 1, 1.0, 184);
        } elseif ($tpl === 'filigree') {
            $s->rect(36, 810, 468, 1.2, $p['line']);
            $s->text(270, 838, $web, 'popM', 13, $p['dark'], 'middle', 1.6, 1.0, 440);
        } elseif ($tpl === 'corp') {
            $s->text(36, 826, $web, 'popS', 12.5, $p['dark'], 'start', 1.2, 1.0, 290);
        } else {
            $s->text(36, 834, $web, 'popB', 14, $p['dark'], 'start', 0.4, 1.0, 280);
        }
        return $s;
    }

    /* =================================================================
     *  Visiting card (889 x 508 = 88.9 x 50.8 mm) — front = the agent,
     *  back = the company. One layout, dressed per template.
     * ================================================================= */

    /**
     * The ground of a visiting card. Returns the colours to write with:
     * [ink, sub, hi, headInk, headSub, darkField].
     *
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string, 5: bool}
     */
    private static function vcGround(ApScene $s, array $d, array $p): array
    {
        $W = 889.0;
        $H = 508.0;
        switch ($d['tpl']) {
            case 'spine':
                $s->rect(0, 0, $W, $H, $p['paper']);
                self::pattern($s, $d['bg'], 0, 104, $W, 404, $p['dark'], 0.05);
                $s->grad(0, 0, $W, 104, $p['dark'], $p['dark2'], 'h');
                $s->rect(0, 0, 30, $H, $p['dark2']);
                $s->rect(0, 104, $W, 4, $p['accent']);
                return [$p['ink'], $p['muted'], $p['accentD'], '#FFFFFF', $p['accentL'], false];
            case 'frame':
                $s->rect(0, 0, $W, $H, $p['dark']);
                $s->grad(12, 12, $W - 24, $H - 24, $p['paper'], $p['soft'], 'v', 12);
                self::pattern($s, $d['bg'], 12, 12, $W - 24, $H - 24, $p['dark'], 0.06);
                $s->rect(28, 26, $W - 56, 78, '#FFFFFF', 10, ['stroke' => $p['dark'], 'sw' => 2.6]);
                return [$p['ink'], $p['muted'], $p['accentD'], $p['ink'], $p['muted'], false];
            case 'bold':
                $s->grad(0, 0, $W, $H, $p['dark'], $p['dark2'], 'v');
                self::pattern($s, $d['bg'], 0, 0, $W, 420, $p['accent'], 0.07);
                $s->rect(0, 424, $W, 84, $p['accent']);
                return ['#FFFFFF', $p['accentL'], $p['accent'], '#FFFFFF', $p['accentL'], true];
            case 'filigree':
                $s->rect(0, 0, $W, $H, $p['paper']);
                self::pattern($s, $d['bg'], 340, 108, $W - 340, $H - 108, $p['dark'], 0.045);
                $s->rect(34, 103, $W - 68, 1.6, $p['dark']);
                $s->rect(34, 102.4, 72, 2.8, $p['accent']);
                return [$p['ink'], $p['muted'], $p['accentD'], $p['dark'], $p['muted'], false];
            case 'corp':
                $s->rect(0, 0, $W, $H, $p['paper']);
                self::pattern($s, $d['bg'], 0, 0, $W, $H, $p['dark'], 0.05);
                self::corners($s, $W, $H, $p, 11.0);
                return [$p['ink'], $p['muted'], $p['accentD'], $p['dark'], $p['muted'], false];
            default:
                $s->rect(0, 0, $W, $H, $p['paper']);
                self::pattern($s, $d['bg'], 0, 110, $W, 398, $p['dark'], 0.05);
                $s->shape([['M', $W, 396], ['C', 820, 456, 700, 492, 560, $H], ['L', $W, $H], ['Z']], $p['dark2'], 0.92);
                $s->shape([['M', $W, 378], ['C', 812, 444, 690, 484, 540, $H], ['L', 560, $H], ['C', 700, 492, 820, 456, $W, 396], ['Z']], $p['accent']);
                return [$p['dark'], $p['muted'], $p['accentD'], $p['dark'], $p['ink'], false];
        }
    }

    /** The company strip across the top of a visiting card. */
    private static function vcHead(ApScene $s, array $m, array $d, array $p, string $ink, string $sub, bool $big = false): void
    {
        $co = (array) $m['company'];
        [$w1, $w2] = ApCard::proWordmark($co);
        $x = in_array($d['tpl'], ['spine', 'frame', 'corp'], true) ? 46 : 34;
        $onDark = in_array($d['tpl'], ['spine', 'bold'], true);
        if ($onDark) {
            $s->rect($x - 4, 18, 112, 70, '#FFFFFF', 12);
        }
        $s->art($x, 22, 104, 62, ApCard::LOGO);
        $size = $big ? 38 : 31;
        $s->text($x + 124, 62, $w1, 'popB', $size, $ink, 'start', 0.4, 1.0, 470);
        $ww = min(470.0, ApCard::measure('popB', $size, $w1, 0.4));
        if ($w2 !== '') {
            $s->text($x + 126, 84, $w2, 'popS', 11.5, $sub, 'start', 3, 1.0, 470);
        }
        ApCard::flags($s, 852, 30, 22, 'end', !empty($m['nepalFirst']), $onDark);
        $tag = $d['tag'] !== '' ? $d['tag'] : (trim((string) ($co['cardTagline'] ?? '')) ?: 'Your Trusted Travel Partner');
        $s->text(852, 84, $tag, 'popM', 12, $sub, 'end', 0.4, 1.0, max(120.0, 852 - ($x + 124 + $ww) - 24));
    }

    /** Visiting card, front: the agent — photo, role, name, number, code, own WhatsApp QR. */
    private static function vcFront(array $m, array $d, array $p): ApScene
    {
        $co = (array) $m['company'];
        $s  = new ApScene(889, 508, 18);
        [$ink, $sub, $hi, $hInk, $hSub, $dark] = self::vcGround($s, $d, $p);
        self::vcHead($s, $m, $d, $p, $hInk, $hSub);
        $tpl = $d['tpl'];

        // The photo, in the template's own frame.
        [$px, $py, $pw, $ph] = [56, 132, 214, 262];
        if ($tpl === 'trust') {
            $R = 122;
            $s->circle($px + $R, $py + $R + 6, $R + 10, $p['dark'], 0.22);
            $s->circle($px + $R, $py + $R + 6, $R + 5, '#FFFFFF');
            self::photo($s, $m, $d, $px, $py + 6, 2 * $R, 2 * $R, $R, 'circle', $p);
            ApCard::kycMark($s, $m, $px + $R + 88, $py + $R + 94, $px + $R, $py + 2 * $R + 10);
            $pw = 2 * $R;
        } elseif ($tpl === 'filigree') {
            // the field in its own frame, parting round the photo; the warm line leaves by the left edge only
            [$px, $pw] = [34, 292];
            self::field($s, 34.0, 122.0, 292.0, 290.0, 180.0, 267.0, 112.0, $p, 7.2, -3, [0.0, 122.0, 326.0, 412.0]);
            self::aperture($s, $m, $d, 180.0, 267.0, 112.0, $p);
        } else {
            $frame = $tpl === 'bold' ? $p['accent'] : ($tpl === 'frame' ? $p['dark'] : ($tpl === 'corp' ? $p['dark'] : '#FFFFFF'));
            $r = $tpl === 'bold' ? 30 : ($tpl === 'corp' ? 8 : 18);
            if ($tpl === 'spine') {
                $s->rect($px - 9, $py - 9, $pw + 18, $ph + 18, $p['dark'], $r + 8, ['op' => 0.16]);
            }
            $s->rect($px - 6, $py - 6, $pw + 12, $ph + 12, $frame, $r + 5);
            self::photo($s, $m, $d, $px, $py, $pw, $ph, $r, 'round', $p);
            ApCard::kycMark($s, $m, $px + $pw - 22, $py + $ph - 22, $px + $pw / 2, $py + $ph);
        }

        // The words.
        $x  = $px + $pw + 34;
        $mw = 640 - $x;
        $role = $d['role'] !== '' ? $d['role'] : (!empty($m['isAgent']) ? (!empty($m['isOrg']) ? 'Authorised Agency' : 'Customer Service Agent')
            : (trim((string) ($m['designation'] ?? '')) ?: 'Office Staff'));
        $s->text($x, 164, $role, 'popS', 16, $dark ? $p['accentL'] : $hi, 'start', 0.6, 1.0, $mw);
        $last = $s->textFit($x, 212, trim((string) ($m['name'] ?? '')), 'popB', 38, $ink, 'start', $mw);
        $y = $last + 46;
        $ph1 = self::phone($m);
        if ($ph1 !== '') {
            ApCard::waGlyph($s, $x + 15, $y - 9, 15);
            $s->text($x + 40, $y, $ph1, 'popB', 25, $ink, 'start', 0.8, 1.0, $mw - 40);
            $y += 44;
        }
        $lw = ApCard::measure('popM', 12, ApCard::codeLabel($m), 1.6);
        $s->text($x, $y - 4, ApCard::codeLabel($m), 'popM', 12, $sub, 'start', 1.6);
        $s->text($x + $lw + 14, $y - 2, self::code($m), 'monoB', 21, $ink, 'start', 0.6, 1.0, $mw - $lw - 14);
        $y += 36;
        ApCard::icon($s, 'web', $x + 12, $y - 6, 12, $dark ? $p['accent'] : $p['dark'], $dark ? $p['on'] : '#FFFFFF');
        $s->text($x + 34, $y, ApCard::web($co), 'popS', 17, $ink, 'start', 0.2, 1.0, $mw - 34);

        // The agent's own QR.
        $cap = self::agentQr($s, $m, 664, 130, 186, $p);
        $s->text(757, 342, $cap, 'popS', 13.5, $ink, 'middle', 1.6);

        // The promise line.
        $who = !empty($m['isAgent']) ? 'TRUSTED AGENT' : 'COMPANY STAFF';
        $bullets = [[$who, 'Authorised by the company'], ['RELIABLE SERVICE', 'Bus ticket · enquiry · support'], ['YOUR TRUST', 'Our commitment']];
        if ($tpl === 'trust' || $tpl === 'corp' || $tpl === 'frame') {
            $bx = [56.0, 290.0, 524.0];
            foreach ($bullets as $i => [$t, $l]) {
                if ($tpl === 'trust' && $i === 2) {
                    break;                                   // the swoosh owns the right foot
                }
                $s->rect($bx[$i], 430, 16, 16, $p['accent'], 2);
                $s->text($bx[$i] + 26, 444, $t, 'popB', 12.5, $ink, 'start', 0.6);
                $s->text($bx[$i] + 26, 462, $l, 'pop', 11, $sub, 'start', 0, 1.0, 200);
            }
        } elseif ($tpl === 'bold') {
            $s->text(444, 474, $who . '   ·   RELIABLE SERVICE   ·   YOUR TRUST', 'popS', 14, $p['on'], 'middle', 1.6, 1.0, 800);
        } else {
            $s->rect(56, 430, 794, 1.4, $p['line']);
            $s->text(453, 464, $who . '   ·   RELIABLE SERVICE   ·   YOUR TRUST', 'popS', 13, $p['dark'], 'middle', 1.6, 1.0, 780);
        }
        return $s;
    }

    /** Visiting card, back: the company — numbers, offices, Nepal, website, its WhatsApp QR. */
    private static function vcBack(array $m, array $d, array $p): ApScene
    {
        $co = (array) $m['company'];
        $s  = new ApScene(889, 508, 18);
        [$ink, $sub, $hi, $hInk, $hSub, $dark] = self::vcGround($s, $d, $p);
        self::vcHead($s, $m, $d, $p, $hInk, $hSub, true);
        $x = 56.0;

        $service = trim((string) ($co['service'] ?? '')) ?: 'India & Nepal Travel Service';
        $sw = min(560.0, ApCard::measure('popS', 15, mb_strtoupper($service), 1.6) + 40);
        $s->rect($x, 126, $sw, 36, $dark ? $p['accent'] : $p['dark'], 6);
        $s->text($x + $sw / 2, 150, mb_strtoupper($service), 'popS', 15, $dark ? $p['on'] : '#FFFFFF', 'middle', 1.6, 1.0, $sw - 24);
        $feat = trim((string) preg_replace('/\s*\|\s*/u', '  ·  ', (string) ($co['features'] ?? '')));
        if ($feat !== '') {
            $s->text($x, 188, $feat, 'popM', 13, $dark ? $p['accentL'] : $hi, 'start', 0.3, 1.0, 580);
        }

        $y = 222.0;
        $ceo = trim((string) ($co['ceo'] ?? ''));
        if ($ceo !== '') {
            $s->text($x, $y, 'DIRECTOR', 'popM', 10.5, $sub, 'start', 1.6);
            $s->text($x, $y + 24, mb_strtoupper($ceo), 'popS', 16.5, $ink, 'start', 0.4, 1.0, 330);
            $h247 = trim((string) ($co['phone247'] ?? ''));
            if ($h247 !== '') {
                $s->text(410, $y, '24 × 7 HELP', 'popM', 10.5, $sub, 'start', 1.6);
                $s->text(410, $y + 24, $h247, 'monoB', 17, $ink, 'start', 0.1, 1.0, 220);
            }
            $y += 52;
        }
        $s->rect($x, $y - 8, 580, 1.4, $dark ? $p['accent'] : $p['line'], 0, ['op' => $dark ? 0.5 : 1.0]);

        // Offices in two columns, then the Nepal office line(s) from Settings.
        $rows = [];
        foreach (ApCard::offices($co, 4) as [$town, $num]) {
            $rows[] = [mb_strtoupper($town), $num];
        }
        if (($co['entity'] ?? 'IN') !== 'NP') {
            foreach (self::phones(['company' => ['entity' => 'IN', 'phone' => '', 'phone247' => '']] + $m, 4) as [$label, $num]) {
                if (str_contains($label, 'NEPAL')) {
                    $rows[] = ['NEPAL', $num];
                }
            }
        }
        $rows = array_slice($rows, 0, 6);
        $y += 18;
        foreach ($rows as $i => [$town, $num]) {
            $cx = $i % 2 === 0 ? $x : 350.0;
            $ry = $y + intdiv($i, 2) * 31;
            if ($ry > 420) {
                break;
            }
            $s->text($cx, $ry, $town, 'popS', 12.5, $town === 'NEPAL' ? ($dark ? $p['accent'] : $hi) : ($dark ? $p['accentL'] : $p['dark']), 'start', 0.8, 1.0, 108);
            $s->text($cx + 114, $ry, $num, 'monoB', 14.5, $ink, 'start', 0, 1.0, 170);
        }

        // The company's WhatsApp, and the website.
        ApCard::qrPlate($s, 668, 126, 176, [ApCard::chatUrl($m)], self::WA_GREEN, true, 4);
        $s->text(756, 324, 'WhatsApp · Booking', 'popS', 13, $ink, 'middle', 0.6, 1.0, 190);
        $webY = $d['tpl'] === 'trust' ? 360.0 : 372.0;
        ApCard::icon($s, 'web', 680, $webY - 6, 12, $dark ? $p['accent'] : $p['dark'], $dark ? $p['on'] : '#FFFFFF');
        $s->text(700, $webY, ApCard::web($co), 'popB', 16, $ink, 'start', 0, 1.0, 160);

        // The address, on the foot.
        $addr = trim((string) ($co['address'] ?? ''));
        $reg  = ApCard::regLine($co);
        if ($d['tpl'] === 'bold') {
            $s->text(444, 462, $addr, 'popM', 12.5, $p['on'], 'middle', 0.2, 1.0, 820);
            if ($reg !== '') {
                $s->text(444, 486, $reg, 'mono', 11, $p['on'], 'middle', 0.2, 0.85, 820);
            }
        } else {
            $max = $d['tpl'] === 'trust' ? 500.0 : 780.0;
            $s->text($x, 452, $addr, 'pop', 12, $sub, 'start', 0, 1.0, $max);
            if ($reg !== '') {
                $s->text($x, 474, $reg, 'mono', 10.5, $sub, 'start', 0.2, 1.0, $max);
            }
        }
        return $s;
    }
}
