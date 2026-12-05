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
        // 3 Dec 2026 (mc2): the role card family from the owner's approved canvas — one ID card look with a
        // role colour ribbon, five different visiting cards. Fixed role colours (palette / background unused).
        'rolelead'   => ['Role · Director / Manager', 'भूमिका · निर्देशक / प्रबन्धक', 'brand', 'Navy head, navy role ribbon, classic white visiting card'],
        'roleoffice' => ['Role · Office', 'भूमिका · कार्यालय', 'brand', 'Navy head, blue role ribbon, office name on the visiting card'],
        'roleagent'  => ['Role · Agent', 'भूमिका · एजेन्ट', 'brand', 'Navy head, orange role ribbon, big agent code + own booking QR'],
        'rolecrew'   => ['Role · Crew', 'भूमिका · चालक', 'brand', 'Navy head, slate role ribbon, bus number + route'],
        'rolenepal'  => ['Role · Nepal desk', 'भूमिका · नेपाल डेस्क', 'nepal', 'Navy head, crimson role ribbon, big Nepal WhatsApp number'],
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
     * 3 Dec 2026 (mc2, owner's approved canvas): the five point at the ROLE card
     * family ('role' + the role key, section 7 below) instead of the older Studio
     * templates; the role family keeps fixed role colours, whatever pal says.
     *
     * key => [tpl, pal, bg, ne = Nepali name, en = English name]
     */
    public const ROLE_DESIGNS = [
        'lead'   => ['tpl' => 'rolelead',   'pal' => 'brand', 'bg' => 'plain', 'ne' => 'निर्देशक / प्रबन्धक',        'en' => 'Director / Manager'],
        'office' => ['tpl' => 'roleoffice', 'pal' => 'brand', 'bg' => 'plain', 'ne' => 'अफिस र काउन्टर स्टाफ',      'en' => 'Office & counter staff'],
        'agent'  => ['tpl' => 'roleagent',  'pal' => 'brand', 'bg' => 'plain', 'ne' => 'एजेन्ट',                    'en' => 'Agent'],
        'crew'   => ['tpl' => 'rolecrew',   'pal' => 'brand', 'bg' => 'plain', 'ne' => 'चालक र बस स्टाफ',           'en' => 'Driver & crew'],
        'nepal'  => ['tpl' => 'rolenepal',  'pal' => 'nepal', 'bg' => 'plain', 'ne' => 'नेपाल डेस्क / ग्राहक सेवा', 'en' => 'Nepal desk / customer care'],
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
        if (self::isRole($d['tpl'])) {                      // 3 Dec 2026 (mc2): the role card family (section 7)
            return self::roleScene($m, $side, substr($d['tpl'], 4), $d);
        }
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
        ApCard::signArt($s, 340, 720, 164, 42);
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

    /* =================================================================
     *  7 · Role cards (3 Dec 2026, mc2) — the owner's approved canvas
     *  (IdCards.dc.html + VisitingCards.dc.html). ONE ID front for all five
     *  roles (navy head, red stripe, photo in a role-colour frame, the role
     *  ribbon, a fact grid and the verify QR), ONE ID back (whose card it is,
     *  the role's duty, return-to, signature, the route foot) and five
     *  DIFFERENT visiting cards. The role colours are fixed: the Studio's
     *  palette and background do not apply; the photo fit and the typed role
     *  line do. Every number comes from Settings or the member — a value that
     *  is not known is left out, never printed as a placeholder.
     * ================================================================= */

    /** The family's ink (the canvas's tokens). */
    private const RC = [
        'navy'  => '#0C306C', 'red'   => '#DC143C', 'text'  => '#16233C', 'body'   => '#2B3A55', 'label' => '#5C6B85',
        'grey'  => '#7D8AA0', 'pale'  => '#B9C9E6', 'rule'  => '#E4E9F1', 'track'  => '#D5DCE8', 'soft'  => '#F8FAFD',
        'sky'   => '#EEF4FC', 'blue'  => '#0054A8', 'orange' => '#F07800',
    ];

    /** role key => the ribbon (colour, ink, English, Nepali) and the extra fact row (English, Nepali) */
    public const ROLE_LOOK = [
        'lead'   => ['ribbon' => '#0C306C', 'ink' => '#FFFFFF', 'en' => 'DIRECTOR', 'ne' => 'निर्देशक', 'xEn' => 'DEPT',   'xNe' => 'विभाग'],
        'office' => ['ribbon' => '#0054A8', 'ink' => '#FFFFFF', 'en' => 'OFFICE STAFF',     'ne' => 'कार्यालय स्टाफ',   'xEn' => 'OFFICE', 'xNe' => 'कार्यालय'],
        'agent'  => ['ribbon' => '#F07800', 'ink' => '#16233C', 'en' => 'AGENT',            'ne' => 'एजेन्ट',           'xEn' => 'AREA',   'xNe' => 'क्षेत्र'],
        'crew'   => ['ribbon' => '#2B3A55', 'ink' => '#FFFFFF', 'en' => 'DRIVER · CREW',    'ne' => 'चालक / सहचालक',   'xEn' => 'BLOOD',  'xNe' => 'रक्त समूह'],
        'nepal'  => ['ribbon' => '#DC143C', 'ink' => '#FFFFFF', 'en' => 'NEPAL DESK',       'ne' => 'नेपाल डेस्क',      'xEn' => 'DESK',   'xNe' => 'डेस्क'],
    ];

    /**
     * 5 Dec 2026 (idf1): the lead ribbon names the person's OWN post. It used to
     * print "DIRECTOR · ADMIN" for every super-admin AND manager, so a manager
     * (Amit) got a Director card. English designation (lower case) => Nepali.
     */
    public const LEAD_POST_NE = [
        'director' => 'निर्देशक', 'managing director' => 'प्रबन्ध निर्देशक', 'executive director' => 'कार्यकारी निर्देशक',
        'manager' => 'प्रबन्धक', 'general manager' => 'महाप्रबन्धक', 'branch manager' => 'शाखा प्रबन्धक',
        'operations manager' => 'सञ्चालन प्रबन्धक', 'office manager' => 'कार्यालय प्रबन्धक', 'assistant manager' => 'सहायक प्रबन्धक',
        'ceo' => 'प्रमुख कार्यकारी अधिकृत', 'chairman' => 'अध्यक्ष', 'administrator' => 'प्रशासक', 'admin' => 'एडमिन',
    ];

    /** The card's kind under the ribbon: [Nepali, English]. */
    private const CARD_KIND = [
        'staff' => ['कर्मचारी परिचय पत्र', 'EMPLOYEE ID CARD'],
        'agent' => ['एजेन्ट परिचय पत्र', 'AGENT ID CARD'],
        'crew'  => ['बस स्टाफ परिचय पत्र', 'CREW ID CARD'],
    ];

    /** The duty line on the ID back: [नेपाली (the canvas's words), English]. No number is typed here. */
    public const ROLE_DUTY = [
        'lead'   => ['सबै कार्यालय, बस र प्रणालीमा पहुँच। कार्ड देखाएपछि स्टाफले सहयोग गर्नेछन्।',
                     'Access to every office, bus and system; staff will assist on sight of this card.'],
        'office' => ['काउन्टरमा टिकट, भुक्तानी र चलानीको काम। ड्युटीमा कार्ड देखिने गरी लगाउनुहोस्।',
                     'Tickets, payments and challan at the counter; wear this card visibly on duty.'],
        'agent'  => ['अधिकृत बुकिङ एजेन्ट। टिकट र रसिद प्रणालीबाट मात्र — QR स्क्यान गरेर एजेन्ट प्रमाणित गर्नुहोस्।',
                     'Authorised booking agent; tickets and receipts only from the system; scan the QR to verify the agent.'],
        'crew'   => ['बस सञ्चालन र यात्रु सुरक्षा। आपतकालमा कार्यालयलाई तुरुन्त फोन गर्नुहोस्।',
                     'Bus operation and passenger safety; in an emergency call the office at once.'],
        'nepal'  => ['नेपालतर्फ ग्राहक सेवा, बोर्डिङ र भुक्तानी जाँच।', 'Customer service, boarding and payment checks for Nepal.'],
        'care'   => ['ग्राहक सेवा, बोर्डिङ र भुक्तानी जाँच।', 'Customer service, boarding and payment checks.'],
    ];

    /** The other Nepali words of the family (one place, so the shaper can warm them in one go). */
    private const ROLE_NE = [
        'owns' => 'यो कार्ड', 'ownsEnd' => 'को हो', 'found' => 'भेटिएमा कृपया फिर्ता गर्नुहोस्:',
        'code' => 'कोड', 'mobile' => 'मोबाइल', 'valid' => 'मान्य मिति', 'agentCode' => 'एजेन्ट कोड',
        'authAgent' => 'अधिकृत एजेन्ट', 'authAgency' => 'अधिकृत एजेन्सी', 'bookOffice' => 'बुकिङ कार्यालय',
        'help' => 'सहायता', 'book' => 'टिकट बुक गर्नुहोस्',
        'scan' => 'QR स्क्यान गर्नुहोस् — सिट छान्नुहोस्, अनलाइन तिर्नुहोस्।',
        'myCode' => 'मेरो कोडबाट टिकट लिनुहोस्', 'open' => '१ · खोल्नुहोस्', 'enter' => '२ · कोड हाल्नुहोस्',
        'driver' => 'चालक', 'conductor' => 'सहचालक', 'route' => 'रुट', 'sos' => 'आपतकालमा', 'office' => 'कार्यालय',
        'app' => 'SOS एपबाट', 'care' => 'ग्राहक सेवा', 'npDesk' => 'नेपाल डेस्क', 'wa' => 'व्हाट्सएप',
        'how' => 'हामी के मद्दत गर्छौं', 'i1' => 'टिकट बुकिङ', 'i2' => 'सिट परिवर्तन', 'i3' => 'बस कहाँ छ?',
        'i4' => 'भुक्तानी जाँच', 'india' => 'भारत', 'npWa' => 'नेपाल व्हाट्सएप',
        'openOnly' => 'वेबसाइट खोल्नुहोस्',
        'foundCall' => 'भेटिएमा माथिको सहायता नम्बरमा फोन गर्नुहोस्।',
    ];

    /**
     * 3 Dec 2026 (mc2 review): the English of the family's sentences, printed ALONE when
     * ap_card_bilingual is OFF (as lab() does for the labels), never a Nepali-only line.
     */
    private const ROLE_EN = [
        'owns' => 'This card belongs to', 'found' => 'If found, please return to:',
        'scan' => 'Scan the QR: choose a seat, pay online.', 'book' => 'Book a ticket',
        'myCode' => 'Book with my code', 'open' => '1 · Open', 'enter' => '2 · Enter code', 'openOnly' => 'Open the website',
        'sos' => 'Emergency', 'office' => 'Office', 'app' => 'SOS app', 'care' => 'Customer care',
        'foundCall' => 'If found, please call the help number above.',
        'how' => 'How we help', 'i1' => 'Booking', 'i2' => 'Seat change', 'i3' => 'Where is my bus', 'i4' => 'Payment check',
    ];

    /** The route the role cards print until the office sets ap_card_route_role. */
    public const ROUTE_ROLE = 'Gujarat ⇄ Rupaidiha / Nepalgunj';

    /** @var array<int, array{code: string, name: string, address: string, hours: string}> */
    private static array $deskCache = [];
    /** @var array<int, array{no: string, from: string, to: string}> */
    private static array $busCache = [];

    /** 'rolelead' … 'rolenepal' = the role card family. */
    public static function isRole(string $tpl): bool
    {
        return str_starts_with($tpl, 'role') && isset(self::ROLE_LOOK[substr($tpl, 4)]);
    }

    private static function roleScene(array $m, string $side, string $rk, array $d): ApScene
    {
        if (!isset(self::ROLE_LOOK[$rk])) {
            $rk = 'office';
        }
        return match ($side) {
            'id-front' => self::roleIdFront($m, $d, $rk),
            'id-back'  => self::roleIdBack($m, $rk),
            'vc-front' => match ($rk) {
                'lead'  => self::vcLeadFront($m, $d),
                'agent' => self::vcAgentFront($m),
                'crew'  => self::vcCrewFront($m, $d),
                'nepal' => self::vcNepalFront($m),
                default => self::vcOfficeFront($m, $d),
            },
            'vc-back'  => match ($rk) {
                'lead'  => self::vcLeadBack($m),
                'agent' => self::vcAgentBack($m),
                'crew'  => self::vcCrewBack($m),
                'nepal' => self::vcNepalBack($m),
                default => self::vcOfficeBack($m),
            },
            default    => throw new RuntimeException('Unknown card side.'),
        };
    }

    /* ---------- the family's data ---------- */

    /** "नेपाली · English" with bilingual labels ON (owner rule, ap_card_bilingual), else the English alone. */
    private static function lab(string $ne, string $en): string
    {
        return ApCard::bilingual() ? $ne . ' · ' . $en : $en;
    }

    /** lab() for one of the family's own words: ROLE_NE[$k] · ROLE_EN[$k] (English alone when bilingual is OFF). */
    private static function word(string $k): string
    {
        return self::lab(self::ROLE_NE[$k], self::ROLE_EN[$k]);
    }

    /** The member's code for a CUSTOMER-facing card: '' when none is given yet (never "PENDING" to type in). */
    private static function realCode(array $m): string
    {
        return trim((string) ($m['idNo'] ?? ''));
    }

    /**
     * One line of the family's copy. Nepali followed straight by "," or ":" is set as
     * ONE run in Noto Sans Devanagari (it carries that punctuation and Latin too), so
     * no gap opens before the comma; any other line goes through mixed() (Latin in
     * Poppins, the route arrows drawn).
     */
    private static function say(ApScene $s, float $x, float $y, string $t, string $font, float $size, string $color,
                                string $anchor = 'start', float $max = 0, float $tr = 0): void
    {
        if (preg_match('/\p{Devanagari}[,:]/u', $t) === 1 && preg_match('/[→⇄]/u', $t) !== 1) {
            $s->text($x, $y, $t, $font, $size, $color, $anchor, 0, 1.0, $max);
            return;
        }
        $s->mixed($x, $y, $t, $font, $size, $color, $anchor, $max, $tr);
    }

    /** A support member outside Nepal: the Nepal card reads "Customer care". */
    private static function isCare(array $m): bool
    {
        return strtolower((string) ($m['role'] ?? '')) === 'support' && !self::isNepal($m);
    }

    /** ROLE_LOOK for this member (an agency, a customer-care member), plus the duty key. @return array<string, string> */
    private static function roleLook(array $m, string $rk): array
    {
        $L = (self::ROLE_LOOK[$rk] ?? self::ROLE_LOOK['office']) + ['duty' => $rk];
        if ($rk === 'lead') {
            [$L['ne'], $L['en']] = self::leadPost($m);
        } elseif ($rk === 'agent' && !empty($m['isOrg'])) {
            $L['en'] = 'AGENCY';
            $L['ne'] = 'एजेन्सी';
        } elseif ($rk === 'nepal' && self::isCare($m)) {
            $L = ['en' => 'CUSTOMER CARE', 'ne' => self::ROLE_NE['care'], 'xEn' => 'OFFICE', 'xNe' => self::ROLE_NE['office'], 'duty' => 'care'] + $L;
        }
        return $L;
    }

    /**
     * A lead member's post for the ribbon: [Nepali ('' = not known, English alone), ENGLISH].
     * The Studio's typed role, else the designation (AgentPro gives Manager / Director
     * by role when the office typed none), else by role: manager = प्रबन्धक · MANAGER,
     * super-admin = निर्देशक · DIRECTOR.
     *
     * @return array{0: string, 1: string}
     */
    public static function leadPost(array $m, array $d = []): array
    {
        $role = strtolower((string) ($m['role'] ?? ''));
        $post = trim((string) preg_replace('/\s+/u', ' ', (string) (($d['role'] ?? '') !== '' ? $d['role'] : ($m['designation'] ?? ''))));
        if ($post === '') {
            $post = $role === 'superadmin' ? 'Director' : 'Manager';
        }
        $key = strtolower($post);
        $ne  = self::LEAD_POST_NE[$key] ?? '';
        if ($ne === '' && preg_match('/\p{Devanagari}/u', $post) === 1) {
            return [$post, ''];
        }
        return [$ne, mb_strtoupper($post)];
    }

    /** "S Hari Global Private Limited" -> "S Hari Global Pvt Ltd" (the company on this letterhead). */
    public static function coShort(array $co): string
    {
        $l = trim((string) preg_replace('/\s+/u', ' ', (string) ($co['legal'] ?? '')));
        if ($l === '') {
            $l = trim((string) ($co['name'] ?? ''));
        }
        return trim((string) preg_replace('/\bPrivate\s+Limited\b/iu', 'Pvt Ltd', $l));
    }

    /**
     * The Nepal desk's WhatsApp from Settings 'nepal_whatsapp' (00 dropped, a bare
     * 10-digit number gets 977), else the first number of 'nepal_phone':
     * [digits, '+977 9XX XXX XXXX'], or ['', ''] when neither is set.
     *
     * @return array{0: string, 1: string}
     */
    public static function npWa(): array
    {
        $norm = static function (string $raw): string {
            $d = preg_replace('/\D/', '', $raw) ?? '';
            if (str_starts_with($d, '00')) {
                $d = substr($d, 2);
            }
            if (strlen($d) === 10) {
                $d = '977' . $d;
            }
            return preg_match('/^[1-9]\d{9,14}$/', $d) === 1 ? $d : '';
        };
        $d = $norm(Settings::getString('nepal_whatsapp', ''));
        if ($d === '' && class_exists('CounterDesk')) {
            $d = $norm(CounterDesk::firstDial(Settings::getString('nepal_phone', ''), 'NP'));
        }
        if ($d === '') {
            return ['', ''];
        }
        $show = strlen($d) === 13 && str_starts_with($d, '977')
            ? '+977 ' . substr($d, 3, 3) . ' ' . substr($d, 6, 3) . ' ' . substr($d, 9)
            : '+' . $d;
        return [$d, $show];
    }

    /**
     * The route the role cards print: Settings 'ap_card_route_role' (default
     * ROUTE_ROLE), its two sides turned round for a Nepal-first member.
     * full = "A ⇄ B", dash = "A — B", toLast = the last town of B.
     *
     * @return array{full: string, from: string, to: string, toLast: string, dash: string}
     */
    public static function roleRoute(array $m): array
    {
        $raw = trim((string) preg_replace('/\s+/u', ' ', Settings::getString('ap_card_route_role', '')));
        if ($raw === '') {
            $raw = self::ROUTE_ROLE;
        }
        $parts = preg_split('/\s*(?:⇄|↔|→|<->|->)\s*/u', $raw, 2) ?: [$raw];
        $from  = trim((string) ($parts[0] ?? ''));
        $to    = trim((string) ($parts[1] ?? ''));
        if ($from === '' || $to === '') {
            $one = $from !== '' ? $from : $to;
            return ['full' => $one, 'from' => $one, 'to' => '', 'toLast' => '', 'dash' => $one];
        }
        if (!empty($m['nepalFirst'])) {
            [$from, $to] = [$to, $from];
        }
        $cut = strrpos($to, '/');
        return [
            'full'   => $from . ' ⇄ ' . $to,
            'from'   => $from,
            'to'     => $to,
            'toLast' => trim($cut === false ? $to : substr($to, $cut + 1)),
            'dash'   => $from . ' — ' . $to,
        ];
    }

    /**
     * The member's counter: code, name, address, opening hours ('' each when not
     * known). $m['_desk'] (a preview or a test) wins over the database.
     *
     * @return array{code: string, name: string, address: string, hours: string}
     */
    private static function roleDesk(array $m): array
    {
        $out = ['code' => '', 'name' => '', 'address' => '', 'hours' => ''];
        if (isset($m['_desk']) && is_array($m['_desk'])) {
            foreach ($out as $k => $v) {
                $out[$k] = trim((string) ($m['_desk'][$k] ?? ''));
            }
            return $out;
        }
        $id = (int) ($m['id'] ?? 0);
        if ($id <= 0 || !class_exists('CounterDesk')) {
            return $out;
        }
        if (isset(self::$deskCache[$id])) {
            return self::$deskCache[$id];
        }
        try {
            $f = CounterDesk::forAdmin($id);
            $out['code'] = trim((string) ($f['code'] ?? ''));
            $out['name'] = trim((string) ($f['name'] ?? ''));
            $row = $out['code'] !== '' ? CounterDesk::get($out['code']) : null;
            if (is_array($row)) {
                $out['address'] = trim((string) ($row['address'] ?? ''));
                $out['hours']   = trim((string) ($row['hours'] ?? ''));
                if ($out['name'] === '') {
                    $out['name'] = trim((string) ($row['name'] ?? ''));
                }
            }
        } catch (Throwable $e) {
            // no desk tables here: the card leaves the desk out
        }
        return self::$deskCache[$id] = $out;
    }

    /**
     * A crew member's bus number and its route (buses / routes), via the
     * driver-app account. $m['busNo'] (+ busFrom / busTo) wins — a preview or a test.
     *
     * @return array{no: string, from: string, to: string}
     */
    public static function crewBus(array $m): array
    {
        if (array_key_exists('busNo', $m)) {
            return ['no' => trim((string) $m['busNo']), 'from' => trim((string) ($m['busFrom'] ?? '')), 'to' => trim((string) ($m['busTo'] ?? ''))];
        }
        $out = ['no' => '', 'from' => '', 'to' => ''];
        $id  = (int) ($m['id'] ?? 0);
        if ($id <= 0 || !class_exists('AgentPro')) {
            return $out;
        }
        if (isset(self::$busCache[$id])) {
            return self::$busCache[$id];
        }
        try {
            $drv = AgentPro::driverRow($id);
            if ($drv !== null) {
                require_once INCLUDE_PATH . '/livetrips.php';
                $bus  = LiveTrips::crewBus((int) $drv['id']);
                $info = $bus !== null ? LiveTrips::busInfo($bus) : null;
                if ($info !== null) {
                    $out['no'] = trim((string) $info['number']);
                    $r = Database::fetch('SELECT from_city, to_city FROM routes WHERE bus_id = :b AND is_active = 1 ORDER BY sort_order, id LIMIT 1', ['b' => $bus]);
                    if ($r !== null) {
                        $out['from'] = trim((string) $r['from_city']);
                        $out['to']   = trim((string) $r['to_city']);
                    }
                }
            }
        } catch (Throwable $e) {
            // no drivers / buses / routes here: no bus chip, the route from Settings
        }
        return self::$busCache[$id] = $out;
    }

    /** The extra fact of each role: DEPT / OFFICE / AREA / BLOOD / DESK ('' = the row is left out). */
    public static function roleExtra(array $m, string $rk): string
    {
        $first = static function (string $t): string {
            $l = preg_split('/\R/u', trim($t)) ?: [''];
            return trim((string) ($l[0] ?? ''));
        };
        $v = match ($rk) {
            'lead'   => trim((string) ($m['department'] ?? '')),
            'office' => trim((string) ($m['branch'] ?? '')) ?: self::roleDesk($m)['name'],
            'agent'  => trim((string) ($m['branch'] ?? '')) ?: $first((string) ($m['address'] ?? '')),
            'crew'   => trim((string) ($m['bloodGroup'] ?? '')),
            'nepal'  => self::roleDesk($m)['name'] ?: trim((string) ($m['branch'] ?? '')),
            default  => '',
        };
        return trim((string) preg_replace('/\s+/u', ' ', $v));
    }

    /** The agent's own booking link (?ref=SHG0041 — the hyphen dropped, as the site reads it); '' for a non-agent. */
    public static function agentLink(array $m): string
    {
        $code = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) ($m['idNo'] ?? ''))) ?? '';
        if ($code === '' || empty($m['isAgent'])) {
            return '';
        }
        return 'https://' . ApCard::web((array) ($m['company'] ?? Settings::company())) . '/#/?ref=' . $code;
    }

    /** The office card's booking link, counted per desk (?src=card-<desk>). */
    public static function officeLink(array $m): string
    {
        $code = preg_replace('/[^a-z0-9_.-]/', '', strtolower(self::roleDesk($m)['code'])) ?? '';
        return 'https://' . ApCard::web((array) ($m['company'] ?? Settings::company())) . '/?src=card-' . ($code !== '' ? $code : 'office');
    }

    private static function mobile(array $m): string
    {
        return trim((string) (($m['callDisplay'] ?? '') !== '' ? $m['callDisplay'] : ($m['waDisplay'] ?? '')));
    }

    /** The line under the name: the Studio's typed role, else the designation. */
    private static function title(array $m, array $d): string
    {
        return $d['role'] !== '' ? $d['role'] : trim((string) ($m['designation'] ?? ''));
    }

    /** Every Nepali string the role cards print (ApCard shapes them in one go). @return list<string> */
    public static function roleStrings(array $m): array
    {
        $out = [];
        foreach (self::ROLE_LOOK as $L) {
            $out[] = $L['ne'];
            $out[] = $L['xNe'];
        }
        foreach (self::ROLE_DUTY as $duty) {
            $out[] = $duty[0];
        }
        foreach (self::CARD_KIND as $k) {
            $out[] = $k[0];
        }
        $out[] = self::leadPost($m)[0];
        $out[] = 'मुख्य कार्यालय';
        $out[] = 'कम्पनी विवरण';
        $out[] = 'भेटिएमा / सहायता';
        return array_values(array_filter(array_merge($out, array_values(self::LEAD_POST_NE), array_values(self::ROLE_NE), ['एजेन्सी']),
            static fn(string $v): bool => $v !== ''));
    }

    /* ---------- the ID card: one front, one back ---------- */

    /** The navy head: logo tile + wordmark, "PRIVATE LIMITED" under it, the red stripe. */
    private static function roleHead(ApScene $s, array $co): void
    {
        [$w1, $w2] = ApCard::proWordmark($co);
        $s->grad(0, 0, 540, 169, '#17489A', self::RC['navy'], 'v');
        $ww = min(350.0, ApCard::measure('popB', 34, $w1));
        $x0 = 270 - (98 + $ww) / 2;
        $dy = $w2 === '' ? 17.6 : 0.0;
        $s->rect($x0, 26 + $dy, 82, 82, '#FFFFFF', 16);
        $s->art($x0 + 6, 41 + $dy, 70, 52, ApCard::LOGO);
        $s->text($x0 + 98, 80 + $dy, $w1, 'popB', 34, '#FFFFFF', 'start', 0, 1.0, 350);
        if ($w2 !== '') {
            $s->text(270, 140, $w2, 'popB', 19.5, self::RC['pale'], 'middle', 1.9, 1.0, 480);
        }
        $s->rect(0, 169, 540, 5.3, self::RC['red']);
    }

    /** 5 Dec 2026 (idf1b, owner: attractive border lining): a double frame in the role's colour (gold inside on a lead card). */
    private static function roleFrame(ApScene $s, string $rk, string $color): void
    {
        $s->rect(7, 7, 526, 842, '#FFFFFF', 27, ['op' => 0.0, 'stroke' => $color, 'sw' => 3.2]);
        $s->rect(13.5, 13.5, 513, 829, '#FFFFFF', 22, ['op' => 0.0, 'stroke' => $rk === 'lead' ? '#D4A841' : '#B9C9E6', 'sw' => 1.3]);
    }

    private static function roleIdFront(array $m, array $d, string $rk): ApScene
    {
        $c  = self::RC;
        $L  = self::roleLook($m, $rk);
        if ($rk === 'lead') {
            [$L['ne'], $L['en']] = self::leadPost($m, $d);   // the Studio's typed post wins on the ribbon too
        }
        $co = (array) $m['company'];
        $bi = ApCard::bilingual();
        $gold = '#D4A841';
        $s  = new ApScene(540, 856, 32);
        $s->rect(0, 0, 540, 856, '#FFFFFF');
        self::roleHead($s, $co);
        $s->grad(0, 174.3, 540, 120, '#EEF4FC', '#FFFFFF', 'v');   // a soft sky wash behind the photo

        // 5 Dec 2026 (idf1b, owner: bigger photo, bigger letters): the photo 232 x 270 in the role's
        // colour frame, a soft shadow under it (initials on a soft plate when there is none)
        $px = 154.0; $py = 190.0; $pw = 232.0; $ph = 270.0;
        $s->rect($px + 5, $py + 9, $pw, $ph, '#0C306C', 22, ['op' => 0.12]);
        $s->rect($px, $py, $pw, $ph, $L['ribbon'], 20);
        if ($rk === 'lead') {
            $s->rect($px, $py, $pw, $ph, $L['ribbon'], 20, ['stroke' => $gold, 'sw' => 3]);
        }
        self::photo($s, $m, $d, $px + 6, $py + 6, $pw - 12, $ph - 12, 15, 'round', ['soft' => $c['soft'], 'dark' => $c['grey']]);
        if (!empty($m['isAgent'])) {
            ApCard::kycMark($s, $m, $px + $pw - 14, $py + $ph - 14, 270, 470);
        }
        $s->textFit(270, 507, trim((string) ($m['name'] ?? '')), 'popB', 38, $c['text'], 'middle', 496, 0, 1);

        // the role ribbon, edge to edge (a lead card: thin gold rules above and below)
        $s->rect(0, 524, 540, 60, $L['ribbon']);
        if ($rk === 'lead') {
            $s->rect(0, 524, 540, 2.8, $gold);
            $s->rect(0, 581.2, 540, 2.8, $gold);
        }
        if ($bi && $L['ne'] !== '' && $L['en'] !== '') {
            $s->mixed(270, 565, $L['ne'] . ' · ' . $L['en'], 'popB', 28, $L['ink'], 'middle', 510, 2.2);
        } elseif ($L['en'] !== '' && ($L['ne'] === '' || !$bi)) {
            $s->textFit(270, 565, $L['en'], 'popB', 28, $L['ink'], 'middle', 510, 2.4, 1);
        } else {
            $s->mixed(270, 565, $L['ne'], 'popB', 28, $L['ink'], 'middle', 510);
        }

        // what card this is, centred under the ribbon, a short red bar under it
        $kind = self::CARD_KIND[!empty($m['isAgent']) ? 'agent' : ($rk === 'crew' ? 'crew' : 'staff')];
        $s->mixed(270, 616, self::lab($kind[0], $kind[1]), 'popB', 18.5, $c['label'], 'middle', 500, 2);
        $s->rect(244, 628, 52, 4, $c['red'], 2);

        // the facts on a soft panel with the verify QR: CODE / extra / MOBILE / VALID (known ones only)
        $rows = [[self::ROLE_NE['code'], 'CODE', self::code($m), 'monoB']];
        $extra = self::roleExtra($m, $rk);
        if ($extra !== '') {
            $rows[] = [$L['xNe'], $L['xEn'], $extra, 'popS'];
        }
        $mob = self::mobile($m);
        if ($mob !== '') {
            $rows[] = [self::ROLE_NE['mobile'], 'MOBILE', $mob, 'popS'];
        }
        $valid = self::validTill($m);
        if ($valid !== '') {
            $rows[] = [self::ROLE_NE['valid'], 'VALID', $valid, 'popS'];
        }
        $pTop = 644.0;
        $pH   = 186.0;
        $s->rect(14, $pTop, 512, $pH, $c['soft'], 18, ['stroke' => $c['rule'], 'sw' => 1.6]);
        $s->rect(14, $pTop + 22, 5.5, $pH - 44, $L['ribbon'], 2.7);
        $n    = count($rows);
        $step = 41.0;
        $y0   = $pTop + $pH / 2 - ($n - 1) * $step / 2 + 7.5;
        foreach ($rows as $i => [$ne, $en, $v, $font]) {
            $y = $y0 + $i * $step;
            if ($bi) {
                $s->mixed(34, $y, $ne . ' · ' . $en, 'popB', 19, $c['label'], 'start', 152);
                $s->textFit(192, $y, $v, $font, 22.5, $c['text'], 'start', 188, 0, 1);
            } else {
                $s->text(34, $y, $en, 'popB', 20, $c['label'], 'start', 0, 1.0, 104);
                $s->textFit(140, $y, $v, $font, 22.5, $c['text'], 'start', 240, 0, 1);
            }
        }
        $token = (string) ($m['cardToken'] ?? '');
        $q = 124.0;
        ApCard::qrPlate($s, 526 - 14 - $q, $pTop + ($pH - $q) / 2, $q, [$token !== '' ? ApCard::verifyUrl($m) : 'https://' . ApCard::web($co)], $c['track'], false, 4);

        // the foot: a thin navy band
        $s->rect(0, 840, 540, 16, $c['navy']);
        self::roleFrame($s, $rk, $L['ribbon']);
        return $s;
    }

    private static function roleIdBack(array $m, string $rk): ApScene
    {
        $c  = self::RC;
        $L  = self::roleLook($m, $rk);
        $co = (array) $m['company'];
        $bi = ApCard::bilingual();
        $s  = new ApScene(540, 856, 32);
        $s->rect(0, 0, 540, 856, '#FFFFFF');
        $s->rect(0, 0, 540, 17.6, $L['ribbon']);
        $X = 34.0; $W = 472.0;
        $owns = $bi ? self::ROLE_NE['owns'] . ' ' . self::coShort($co) . ' ' . self::ROLE_NE['ownsEnd']
                    : self::ROLE_EN['owns'] . ' ' . self::coShort($co);
        $s->mixed($X, 70, $owns, 'popB', 27, $c['text'], 'start', $W);

        // the role's duty: Nepali, the Nepal desk's WhatsApp on its own line, then the English
        [$ne, $en] = self::ROLE_DUTY[$L['duty']] ?? self::ROLE_DUTY['office'];
        $lines = $bi ? ApCard::wrap($ne, 'deva', 22, $W, 3) : ApCard::wrap($en, 'pop', 22, $W, 3);
        if ($L['duty'] === 'nepal' && self::npWa()[1] !== '') {
            $lines[] = 'WhatsApp: ' . self::npWa()[1];
        }
        $y = 116.0;
        foreach ($lines as $i => $ln) {
            $y = 116.0 + $i * 34.0;
            self::say($s, $X, $y, $ln, 'pop', 22, $c['body'], 'start', $W);
        }
        if ($bi) {
            foreach (ApCard::wrap($en, 'pop', 18.5, $W, 2) as $i => $ln) {
                $y += $i === 0 ? 30.0 : 27.0;
                $s->text($X, $y, $ln, 'pop', 18.5, $c['label'], 'start', 0, 1.0, $W);
            }
        }

        // 5 Dec 2026 (idf1b, owner: company details on the card): a navy-edged company block
        $top = $y + 24;
        $rowsC = [];
        $rowsC[] = [trim((string) ($co['legal'] ?? '')) ?: self::coShort($co), 'popB', 22, $c['text']];
        $reg = ApCard::regLine($co);
        if ($reg !== '') {
            $rowsC[] = [$reg, 'mono', 17.5, $c['label']];
        }
        $addr = trim((string) preg_replace('/\s+/u', ' ', (string) ($co['address'] ?? '')));
        foreach ($addr !== '' ? ApCard::wrap($addr, 'pop', 18.5, $W - 30, 2) : [] as $ln) {
            $rowsC[] = [$ln, 'pop', 18.5, $c['body']];
        }
        $p247 = trim((string) ($co['phone247'] ?? ''));
        $phone = trim((string) ($co['phone'] ?? ''));
        if ($phone !== '') {
            // sig1b: the lost-card line lives here now, so the signature gets the whole space below
            $rowsC[] = [self::lab('भेटिएमा / सहायता', 'If found / Help') . ': ' . $phone, 'popB', 20, $c['text']];
        }
        if ($p247 !== '' && $p247 !== $phone) {
            $rowsC[] = ['24×7: ' . $p247, 'popB', 20, $c['text']];
        }
        $mail = trim((string) ($co['email'] ?? ''));
        if ($mail !== '') {
            $rowsC[] = [$mail, 'pop', 18.5, $c['body']];
        }
        $rowsC[] = [ApCard::web($co), 'popB', 20, $c['blue']];
        $hC = 22.0 + 30.0 + count($rowsC) * 29.0 + 10;
        $maxBottom = 606.0;
        while ($top + $hC > $maxBottom && count($rowsC) > 3) {   // never into the QR: drop the e-mail, then the second address line
            $drop = $mail !== '' ? array_search($mail, array_column($rowsC, 0), true) : false;
            if ($drop === false) {
                $drop = count($rowsC) - 2;
            }
            array_splice($rowsC, (int) $drop, 1);
            $mail = '';
            $hC = 22.0 + 30.0 + count($rowsC) * 29.0 + 10;
        }
        $s->rect($X - 12, $top, $W + 24, $hC, $c['soft'], 16, ['stroke' => $c['rule'], 'sw' => 1.6]);
        $s->rect($X - 12, $top + 16, 5.5, $hC - 32, $c['navy'], 2.7);
        $yy = $top + 34;
        $s->mixed($X + 4, $yy, self::lab('कम्पनी विवरण', 'COMPANY DETAILS'), 'popB', 16.5, $c['label'], 'start', $W - 8, 1.4);
        foreach ($rowsC as [$t, $f, $sz, $col]) {
            $yy += 29.0;
            if (preg_match('/\p{Devanagari}/u', $t) === 1) {
                $s->mixed($X + 4, $yy, $t, $f, $sz, $col, 'start', $W - 8);
            } else {
                $s->textFit($X + 4, $yy, $t, $f, $sz, $col, 'start', $W - 8, 0, 1);
            }
        }

        // if found (the help number is in the block above), the signatory's signature over the line, the verify QR
        // 5 Dec 2026 (sig1b, owner: bigger, bolder, more space): the signature fills the space left of the QR
        $sy = max(540.0, $top + $hC + 14);
        ApCard::signArt($s, $X, $sy, 300, 740 - $sy, 'middle');   // 5 Dec 2026 (sig1): the director's signature
        $s->rect($X, 744, 290, 1.8, $c['grey']);
        $s->mixed($X, 764, self::lab(ApCard::NE['sign'], 'AUTHORISED SIGNATURE'), 'popB', 14.5, $c['label'], 'start', 300, 1.0);
        $sigName = ApCard::signatory($co);
        if ($sigName !== '') {
            $s->textFit($X, 787, $sigName . ' · ' . ApCard::signTitle(), 'popS', 15.5, $c['text'], 'start', 300, 0, 1);
        }
        $token = (string) ($m['cardToken'] ?? '');
        ApCard::qrPlate($s, 353, 623.5, 148, [$token !== '' ? ApCard::verifyUrl($m) : 'https://' . ApCard::web($co)], $c['track']);

        // the route foot
        $s->rect(0, 803.2, 540, 52.8, $c['navy']);
        $s->mixed(270, 836.5, mb_strtoupper(self::roleRoute($m)['full']), 'popB', 19, '#FFFFFF', 'middle', 504, 1.3);
        self::roleFrame($s, $rk, $L['ribbon']);
        return $s;
    }

    /* ---------- visiting cards: five looks ---------- */

    /** Director / Admin front: classic white, the logo, name, title, red bar, number, website, navy foot. */
    private static function vcLeadFront(array $m, array $d): ApScene
    {
        $c  = self::RC;
        $co = (array) $m['company'];
        $r  = self::roleRoute($m);
        $s  = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, '#FFFFFF');
        $s->art(56.4, 121.7, 264.6, 194, ApCard::LOGO);
        $s->textFit(370.4, 149, trim((string) ($m['name'] ?? '')), 'popB', 38.8, $c['text'], 'start', 462, 0, 1);
        $s->text(370.4, 193, self::title($m, $d), 'popS', 24.7, $c['label'], 'start', 0, 1.0, 462);
        $s->rect(370.4, 222.8, 84.7, 5.3, $c['red'], 2.6);
        $phone = self::mobile($m) ?: trim((string) ($co['phone'] ?? ''));
        $s->text(370.4, 275, $phone, 'pop', 22.9, $c['text'], 'start', 0, 1.0, 462);
        $s->text(370.4, 317, ApCard::web($co), 'pop', 22.9, $c['text'], 'start', 0, 1.0, 462);
        $s->rect(0, 437.4, 889, 70.6, $c['navy']);
        $foot = self::coShort($co);
        $way  = $r['to'] !== '' ? $r['from'] . ' ⇄ ' . $r['toLast'] : $r['from'];
        $foot = implode(' · ', array_filter([$foot, $way], static fn(string $v): bool => $v !== ''));
        $s->mixed(444.5, 480, mb_strtoupper($foot), 'popB', 21.2, '#FFFFFF', 'middle', 840, 1.27);
        return $s;
    }

    /** Director / Admin back: navy, the logo on a white tile, the wordmark, red bar, service · route. */
    private static function vcLeadBack(array $m): ApScene
    {
        $c  = self::RC;
        $co = (array) $m['company'];
        [$w1] = ApCard::proWordmark($co);
        $s  = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, $c['navy']);
        $s->rect(338.7, 91, 211.7, 155.2, '#FFFFFF', 24.7);
        $s->art(352.8, 101.6, 183.4, 134, ApCard::LOGO);
        $s->text(444.5, 315, $w1, 'popB', 42.3, '#FFFFFF', 'middle', 0, 1.0, 800);
        $s->rect(388, 354.9, 112.9, 5.3, $c['red'], 2.6);
        $line = implode(' · ', array_filter([ApCard::features($co)[0] ?? '', self::roleRoute($m)['dash']], static fn(string $v): bool => $v !== ''));
        $s->mixed(444.5, 409, $line, 'pop', 22.9, $c['pale'], 'middle', 800);
        return $s;
    }

    /** Office / counter front: navy panel with the logo and the OFFICE NAME, the person on the right. */
    private static function vcOfficeFront(array $m, array $d): ApScene
    {
        $c  = self::RC;
        $co = (array) $m['company'];
        $s  = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, '#FFFFFF');
        $s->rect(0, 0, 310.4, 508, $c['navy']);
        // the office name: one line when it fits, else two (never cut short with "…")
        $office = mb_strtoupper(self::roleExtra($m, 'office'));
        $rows   = $office === '' ? [] : (ApCard::measure('popB', 21.2, $office, 1.7) <= 268 ? [$office] : ApCard::wrap($office, 'popB', 21.2, 250, 2));
        $top    = $rows === [] ? 164.9 : 139.3 - (count($rows) - 1) * 13.0;
        $s->rect(67, $top, 176.4, 130.5, '#FFFFFF', 21.2);
        $s->art(77.6, $top + 8.8, 155.2, 112.9, ApCard::LOGO);
        if ($rows !== []) {
            $y = $top + 173.8;
            foreach ($rows as $i => $ln) {
                $s->text(155.2, $y + $i * 26.0, $ln, 'popB', 21.2, '#FFFFFF', 'middle', 1.7, 1.0, 268);
            }
            $by = $y + (count($rows) - 1) * 26.0 + 49.0;
        } else {
            $by = $top + 171.8;
        }
        $s->mixed(155.2, $by, self::lab(self::ROLE_NE['bookOffice'], 'Booking office'), 'pop', 19.4, $c['pale'], 'middle', 268);

        $dy = self::realCode($m) === '' ? 21.5 : 0.0;   // no code yet: the code line is left out, name + title move down
        $s->textFit(352.8, 130.6 + $dy, trim((string) ($m['name'] ?? '')), 'popB', 37, $c['text'], 'start', 494, 0, 1);
        $s->text(352.8, 173.6 + $dy, self::title($m, $d), 'popS', 24.7, $c['blue'], 'start', 0, 1.0, 494);
        $s->text(352.8, 216.7, self::realCode($m), 'mono', 22.9, $c['label'], 'start', 0, 1.0, 494);
        $s->rect(352.8, 252.8, 494, 1.8, $c['rule']);
        $lines = [];
        $mob = self::mobile($m);
        if ($mob !== '') {
            $lines[] = self::lab(self::ROLE_NE['mobile'], 'Mobile') . ': ' . $mob;
        }
        $help = trim((string) ($co['phone'] ?? ''));
        if ($help !== '') {
            $lines[] = self::lab(self::ROLE_NE['help'], 'Help') . ': ' . $help;
        }
        $lines[] = ApCard::web($co);
        foreach ($lines as $i => $ln) {
            $s->mixed(352.8, 310.2 + $i * 45.85, $ln, 'pop', 22.9, $c['text'], 'start', 494);
        }
        return $s;
    }

    /** Office / counter back: "Book a ticket", the desk's address and hours, the desk's booking QR. */
    private static function vcOfficeBack(array $m): ApScene
    {
        $c  = self::RC;
        $co = (array) $m['company'];
        $bi = ApCard::bilingual();
        $s  = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, '#FFFFFF');
        ApCard::qrPlate($s, 599.7, 137.6, 232.8, [self::officeLink($m)], $c['track']);

        $desk  = self::roleDesk($m);
        $addr  = $desk['address'] !== '' ? $desk['address'] : trim((string) ($co['address'] ?? ''));
        $place = $addr !== '' ? ApCard::wrap($addr, 'pop', 22.9, 494, 2) : [];
        if ($desk['hours'] !== '') {
            $place[] = $desk['hours'];
        }
        $scan = $bi ? ApCard::wrap(self::ROLE_NE['scan'], 'deva', 22.9, 494, 2) : ApCard::wrap(self::ROLE_EN['scan'], 'pop', 22.9, 494, 2);
        if ($bi) {
            $scan[] = self::ROLE_EN['scan'];
        }
        $h   = 42.3 + ($place !== [] ? 17.6 + count($place) * 35.3 : 0) + 17.6 + count($scan) * 35.3;
        $top = max(24.0, (508 - $h) / 2);
        $s->mixed(56.4, $top + 31.65, self::word('book'), 'popB', 30, $c['text'], 'start', 494);
        $y = $top + 42.3;
        foreach ([$place, $scan] as $block) {
            if ($block === []) {
                continue;
            }
            $y += 17.6;
            foreach ($block as $i => $ln) {
                self::say($s, 56.4, $y + $i * 35.3 + 25.7, $ln, 'pop', 22.9, $c['body'], 'start', 494);
            }
            $y += count($block) * 35.3;
        }
        return $s;
    }

    /** Agent front: navy band + AUTHORISED AGENT pill, the agent code biggest, the agent's own booking QR. */
    private static function vcAgentFront(array $m): ApScene
    {
        $c  = self::RC;
        $co = (array) $m['company'];
        $bi = ApCard::bilingual();
        [$w1] = ApCard::proWordmark($co);
        $s  = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, '#FFFFFF');
        $s->rect(0, 0, 889, 98.8, $c['navy']);
        $s->rect(0, 98.8, 889, 5.3, $c['red']);
        $s->rect(35.3, 14.1, 70.6, 70.6, '#FFFFFF', 14.1);
        $s->art(40.6, 27.3, 60, 44, ApCard::LOGO);
        $org = !empty($m['isOrg']);
        $ne  = self::ROLE_NE[$org ? 'authAgency' : 'authAgent'];
        $en  = $org ? 'AUTHORISED AGENCY' : 'AUTHORISED AGENT';
        $pw  = min(420.0, ($bi ? ApCard::measure('devaB', 19.4, $ne) + ApCard::measure('popB', 19.4, ' · ' . $en) : ApCard::measure('popB', 19.4, $en)) + 38);
        $s->rect(853.7 - $pw, 30.5, $pw, 37.7, $c['orange'], 18.85);
        $s->mixed(853.7 - $pw / 2, 56, self::lab($ne, $en), 'popB', 19.4, $c['text'], 'middle', $pw - 22);
        $s->text(123.5, 59.3, $w1, 'popB', 28.2, '#FFFFFF', 'start', 0, 1.0, max(120.0, 853.7 - $pw - 123.5 - 24));

        $sub  = implode(' · ', array_filter([self::roleExtra($m, 'agent'), self::mobile($m)], static fn(string $v): bool => $v !== ''));
        $code = self::realCode($m);
        if ($code !== '') {
            $s->mixed(42.3, 223.4, self::lab(self::ROLE_NE['agentCode'], 'AGENT CODE'), 'popB', 19.4, $c['label'], 'start', 571, 1.55);
            $s->text(42.3, 293.5, $code, 'monoB', 60, $c['navy'], 'start', 0, 1.0, 571);
            $s->textFit(42.3, 358.8, trim((string) ($m['name'] ?? '')), 'popB', 31.7, $c['text'], 'start', 571, 0, 1);
            $s->textFit(42.3, 401, $sub, 'pop', 22.9, $c['body'], 'start', 571, 0, 1);
        } else {
            // 3 Dec 2026 (mc2 review): no agent code yet — a customer must never be told to type "PENDING".
            // The name takes the code's place, centred on the QR beside it.
            $ny = $sub !== '' ? 292.0 : 318.0;
            $s->textFit(42.3, $ny, trim((string) ($m['name'] ?? '')), 'popB', 40, $c['text'], 'start', 571, 0, 2);
            $s->textFit(42.3, $ny + 50, $sub, 'pop', 24.7, $c['body'], 'start', 571, 0, 1);
        }
        $qr = array_values(array_filter([self::agentLink($m), self::agentWaUrl($m), ApCard::chatUrl($m)], static fn(string $v): bool => $v !== ''));
        ApCard::qrPlate($s, 649.1, 207.3, 197.6, $qr, $c['track']);
        return $s;
    }

    /** Agent back: navy, "Book with my code" — 1 open the website, 2 enter my code — and the service line. */
    private static function vcAgentBack(array $m): ApScene
    {
        $c  = self::RC;
        $co = (array) $m['company'];
        $bi = ApCard::bilingual();
        $s  = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, $c['navy']);
        $code = self::realCode($m);
        if ($code !== '') {
            $s->mixed(63.5, 171.3, self::word('myCode'), 'popB', 35.3, '#FFFFFF', 'start', 762);
            $s->rect(63.5, 208.3, 370.4, 111.1, '#FFFFFF', 21.2, ['op' => 0.08]);
            $s->rect(455.1, 208.3, 370.4, 111.1, '#FFFFFF', 21.2, ['op' => 0.08]);
            $s->mixed(84.7, 249.9, $bi ? self::ROLE_NE['open'] . ' · Open' : self::ROLE_EN['open'], 'popB', 19.4, $c['pale'], 'start', 328);
            $s->text(84.7, 289.6, ApCard::web($co), 'popB', 24.7, '#FFFFFF', 'start', 0, 1.0, 328);
            $s->mixed(476.3, 249.9, $bi ? self::ROLE_NE['enter'] . ' · Enter code' : self::ROLE_EN['enter'], 'popB', 19.4, $c['pale'], 'start', 328);
            $s->text(476.3, 289.6, $code, 'monoB', 24.7, '#FFFFFF', 'start', 0, 1.0, 328);
        } else {
            // 3 Dec 2026 (mc2 review): no agent code yet — "Book a ticket", one full-width "Open the website" box
            $s->mixed(63.5, 171.3, self::word('book'), 'popB', 35.3, '#FFFFFF', 'start', 762);
            $s->rect(63.5, 208.3, 762, 111.1, '#FFFFFF', 21.2, ['op' => 0.08]);
            $s->mixed(84.7, 249.9, self::word('openOnly'), 'popB', 19.4, $c['pale'], 'start', 720);
            $s->text(84.7, 289.6, ApCard::web($co), 'popB', 24.7, '#FFFFFF', 'start', 0, 1.0, 720);
        }
        $help = trim((string) ($co['phone'] ?? ''));
        $foot = implode(' · ', array_filter([
            ApCard::features($co)[0] ?? '',
            self::roleRoute($m)['dash'],
            $help !== '' ? self::lab(self::ROLE_NE['help'], 'Help') . ' ' . $help : '',
        ], static fn(string $v): bool => $v !== ''));
        $s->mixed(63.5, 366.4, $foot, 'pop', 21.2, $c['pale'], 'start', 762);
        return $s;
    }

    /** Driver / crew front: navy, the name big, the role line, BUS and code chips. */
    private static function vcCrewFront(array $m, array $d): ApScene
    {
        $c  = self::RC;
        $co = (array) $m['company'];
        [$w1] = ApCard::proWordmark($co);
        $s  = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, $c['navy']);
        $s->rect(49.4, 42.3, 77.6, 77.6, '#FFFFFF', 17.6);
        $s->art(54.7, 56.4, 67, 49.4, ApCard::LOGO);
        $s->text(144.6, 91, $w1, 'popB', 28.2, '#FFFFFF', 'start', 0, 1.0, 640);
        $s->textFit(49.4, 321.7, trim((string) ($m['name'] ?? '')), 'popB', 42.3, '#FFFFFF', 'start', 790, 0, 1);
        $des  = trim((string) ($m['designation'] ?? ''));
        $line = $d['role'] !== '' ? $d['role'] : match (strtolower((string) ($m['crewRole'] ?? ''))) {
            'driver'    => self::lab(self::ROLE_NE['driver'], $des !== '' ? $des : 'Driver'),
            'conductor' => self::lab(self::ROLE_NE['conductor'], $des !== '' ? $des : 'Conductor'),
            default     => $des,
        };
        $s->mixed(49.4, 373.1, $line, 'popS', 24.7, $c['pale'], 'start', 790);

        $x   = 49.4;
        $bus = self::crewBus($m)['no'];
        if ($bus !== '') {
            $t  = 'BUS ' . $bus;
            $tw = min(460.0, ApCard::measure('monoB', 24.7, $t));
            $s->rect($x, 409.9, $tw + 42.3, 55.7, '#FFFFFF', 14.1);
            $s->text($x + 21.2, 446.4, $t, 'monoB', 24.7, $c['navy'], 'start', 0, 1.0, 460);
            $x += $tw + 42.3 + 17.6;
        }
        $code = self::realCode($m);   // no code yet: no chip (a visiting card never prints "PENDING")
        if ($code !== '') {
            $cw = min(820.0 - $x - 42.3, ApCard::measure('monoB', 24.7, $code));
            $s->rect($x, 409.9, $cw + 42.3, 55.7, $c['navy'], 14.1, ['stroke' => $c['pale'], 'sw' => 1.8]);
            $s->text($x + 21.2, 446.4, $code, 'monoB', 24.7, '#FFFFFF', 'start', 0, 1.0, $cw);
        }
        return $s;
    }

    /** Driver / crew back: the route (the bus's own when known), the stops, the emergency line. */
    private static function vcCrewBack(array $m): ApScene
    {
        $c  = self::RC;
        $co = (array) $m['company'];
        $bi = ApCard::bilingual();
        $s  = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, '#FFFFFF');
        $s->mixed(56.4, 147.3, self::lab(self::ROLE_NE['route'], 'ROUTE'), 'popB', 28.2, $c['text'], 'start', 400);
        $bus   = self::crewBus($m);
        $r     = self::roleRoute($m);
        $own   = $bus['from'] !== '' && $bus['to'] !== '';
        $from  = $own ? $bus['from'] : $r['from'];
        $to    = $own ? $bus['to'] : $r['to'];
        $stops = trim(Settings::getString('ap_card_route_stops', ''));
        if ($stops !== '') {
            $s->rect(81.1, 198.65, 351, 5.3, $c['track']);
            $s->rect(456.9, 198.65, 351, 5.3, $c['track']);
            $s->circle(444.5, 201.3, 12.35, '#FFFFFF');
            $s->ring(444.5, 201.3, 10.6, 3.5, $c['navy']);
        } else {
            $s->rect(81.1, 198.65, 726.8, 5.3, $c['track']);
        }
        $s->circle(68.75, 201.3, 12.35, $c['navy']);
        $s->circle(820.25, 201.3, 12.35, $c['red']);
        // 3 Dec 2026 (mc2 review): each name keeps to its own box — the stops in the middle (up to 236 wide),
        // from / to beside them — shrinking, then two lines, then "…": long names never run into each other
        $gap  = 18.0;
        $mid  = $stops !== '' ? min(236.0, ApCard::measure('popS', 22.9, $stops)) : 0.0;
        $side = $stops !== '' ? 444.5 - $mid / 2 - $gap - 56.4 : 380.0;
        $s->textFit(56.4, 269.4, $from, 'popB', 22.9, $c['text'], 'start', $side, 0, 2, 0.55);
        if ($stops !== '') {
            $s->textFit(444.5, 269.4, $stops, 'popS', 22.9, $c['label'], 'middle', $mid, 0, 2, 0.55);
        }
        $s->textFit(832.6, 269.4, $to, 'popB', 22.9, $c['text'], 'end', $side, 0, 2, 0.55);

        $s->rect(56.4, 309.2, 776.2, 81.1, $c['soft'], 21.2, ['stroke' => $c['rule'], 'sw' => 1.8]);
        $phone = trim((string) ($co['phone'] ?? ''));
        $sos   = $bi
            ? self::ROLE_NE['sos'] . ' · ' . self::ROLE_EN['sos'] . ':'
              . ($phone !== '' ? ' ' . self::ROLE_NE['office'] . ' ' . $phone . ' ·' : '') . ' ' . self::ROLE_NE['app']
            : self::ROLE_EN['sos'] . ':' . ($phone !== '' ? ' ' . self::ROLE_EN['office'] . ' ' . $phone . ' ·' : '') . ' ' . self::ROLE_EN['app'];
        self::say($s, 81.1, 357.8, $sos, 'pop', 22.9, $c['text'], 'start', 727);
        return $s;
    }

    /** Nepal desk / customer care front: white, "Customer care", the Nepal WhatsApp number big. */
    private static function vcNepalFront(array $m): ApScene
    {
        $c  = self::RC;
        $co = (array) $m['company'];
        $s  = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, '#FFFFFF');
        $s->rect(0, 0, 889, 14.1, $c['navy']);
        $s->rect(0, 14.1, 889, 5.3, $c['red']);
        $s->art(56.4, 108.1, 134, 98.8, ApCard::LOGO);
        $s->mixed(211.7, 153.8, self::word('care'), 'popB', 35.3, $c['text'], 'start', 620);
        $care = self::isCare($m);
        $sub  = implode(' · ', array_filter([
            $care ? trim((string) ($m['designation'] ?? '')) : self::lab(self::ROLE_NE['npDesk'], 'Nepal desk'),
            self::roleExtra($m, 'nepal'),
        ], static fn(string $v): bool => $v !== ''));
        $s->mixed(211.7, 190.2, $sub, 'popS', 22.9, $c['label'], 'start', 620);
        $s->rect(56.4, 238.7, 776.2, 1.8, $c['rule']);

        $name = trim((string) ($m['name'] ?? ''));
        $mob  = self::mobile($m);
        [, $np] = self::npWa();
        $help = trim((string) ($co['phone'] ?? '')) ?: Settings::officePhone();
        if ($care) {
            // 3 Dec 2026 (mc2 review): an India customer-care member's headline is their own number (else the
            // company help line), never the Nepal desk's +977 — that one goes small on the line below
            $npLine = $np !== '' ? self::lab(self::ROLE_NE['npWa'], 'Nepal WhatsApp') . ' ' . $np : '';
            if ($mob !== '') {
                [$label, $big, $foot] = [self::lab(self::ROLE_NE['mobile'], 'MOBILE'), $mob, [$name, $npLine]];
            } else {
                [$label, $big, $foot] = [self::lab(self::ROLE_NE['help'], 'HELP'), $help, [$name, $npLine]];
            }
        } elseif ($np !== '') {
            [$label, $big, $foot] = [self::lab(self::ROLE_NE['wa'], 'WHATSAPP'), $np, [$name, $mob]];
        } elseif ($mob !== '') {
            [$label, $big, $foot] = [self::lab(self::ROLE_NE['mobile'], 'MOBILE'), $mob, [$name]];
        } else {
            [$label, $big, $foot] = [self::lab(self::ROLE_NE['help'], 'HELP'), $help, [$name]];
        }
        if ($big !== '') {
            $s->mixed(56.4, 294.4, $label, 'popB', 21.2, $c['label'], 'start', 400, 1.27);
            $s->text(56.4, 360.5, $big, 'popB', 45.9, $c['navy'], 'start', 0, 1.0, 776);
        }
        $s->mixed(56.4, 411.3, implode(' · ', array_filter($foot, static fn(string $v): bool => $v !== '')), 'pop', 22.9, $c['body'], 'start', 776);
        return $s;
    }

    /** Nepal desk / customer care back: pale sky, "How we help" — four things — and the India line. */
    private static function vcNepalBack(array $m): ApScene
    {
        $c  = self::RC;
        $co = (array) $m['company'];
        $s  = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, $c['sky']);
        $s->mixed(56.4, 175, self::word('how'), 'popB', 31.7, $c['text'], 'start', 776);
        foreach ([[56.4, 238.8, 'i1'], [458.6, 238.8, 'i2'], [56.4, 298.8, 'i3'], [458.6, 298.8, 'i4']] as [$x, $y, $k]) {
            $s->circle($x + 5.3, $y - 8.8, 4.4, $c['navy']);
            $s->mixed($x + 21.2, $y, self::word($k), 'popS', 24.7, $c['text'], 'start', 360);
        }
        $india = Settings::officePhone();
        $line  = implode(' · ', array_filter([
            $india !== '' ? self::lab(self::ROLE_NE['india'], 'India') . ': ' . $india : '',
            ApCard::web($co),
        ], static fn(string $v): bool => $v !== ''));
        $s->mixed(56.4, 358.3, $line, 'pop', 22.9, $c['body'], 'start', 776);
        return $s;
    }
}
