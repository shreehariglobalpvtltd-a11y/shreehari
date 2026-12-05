<?php
/**
 * =====================================================================
 *  includes/agentpro-card.php — the ID card and the visiting card.
 *
 *  ONE LAYOUT, TWO PAINTERS
 *  ------------------------
 *  Each card side is built once as an ApScene — a flat list of shapes
 *  (rectangles, curves, hairlines, text, the photo, a QR) in tenths of a
 *  millimetre — and then painted either as SVG (screen, print sheets: the
 *  browser shapes the text and it stays vector-sharp) or with GD as a PNG
 *  (download, WhatsApp). Text is measured with the same TTF files both
 *  painters use, so a long name shrinks to fit identically on both.
 *
 *  Design ("Guilloche Meridian", revised 30 Oct 2026): the real office
 *  logo (logo-mark-tm, with its ™) always sits on WHITE so its blues and
 *  orange stay true; the wordmark comes from company_legal; dark text on
 *  light ground or white text on the deep royal field — never mid-tones
 *  on mid-tones. Gold is only a filament, India + Nepal flags mark the
 *  route, and the one red seal appears only when the KYC is verified
 *  (else an amber "KYC PENDING"). Company facts (CIN, CEO & Director,
 *  24/7 line, offices, features, the WhatsApp bot) all come from
 *  Settings::company(), so the office edits them in one place.
 *
 *  ApCard::pdf() puts all four faces, true size with crop marks, on one
 *  A4 page (api/agentpro-card.php?m=<id>&pdf=1).
 *
 *  Sizes: ID card CR80 portrait 54 × 85.6 mm; visiting card 3.5 × 2 in
 *  (88.9 × 50.8 mm). PNG at 2 px per unit = 1080 × 1712 / 1778 × 1016,
 *  ~500 dpi, drawn at 2× and scaled down so every edge is smooth.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/agentpro.php';
require_once __DIR__ . '/qr.php';
require_once __DIR__ . '/agentpro-tpl.php';   // 1 Dec 2026 (aid1): the card studio's five template families

/** A card side as a list of shapes, in units of 0.1 mm. */
final class ApScene
{
    /** @var list<array<string, mixed>> */
    public array $ops = [];

    public function __construct(public readonly float $w, public readonly float $h, public readonly float $radius = 0)
    {
    }

    /** @param array<string, mixed> $o */
    public function rect(float $x, float $y, float $w, float $h, string $fill, float $r = 0, array $o = []): self
    {
        $this->ops[] = ['t' => 'rect', 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'fill' => $fill, 'r' => $r] + $o;
        return $this;
    }

    /** Vertical ('v') or horizontal ('h') gradient across a rounded rectangle. */
    public function grad(float $x, float $y, float $w, float $h, string $from, string $to, string $dir = 'v', float $r = 0): self
    {
        $this->ops[] = ['t' => 'grad', 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'from' => $from, 'to' => $to, 'dir' => $dir, 'r' => $r];
        return $this;
    }

    public function circle(float $cx, float $cy, float $r, string $fill, float $opacity = 1.0): self
    {
        $this->ops[] = ['t' => 'circle', 'cx' => $cx, 'cy' => $cy, 'r' => $r, 'fill' => $fill, 'op' => $opacity];
        return $this;
    }

    /** A circular stroke. $dash = [on, off] in units for a dotted ring. */
    public function ring(float $cx, float $cy, float $r, float $width, string $color, float $opacity = 1.0, array $dash = []): self
    {
        $this->ops[] = ['t' => 'ring', 'cx' => $cx, 'cy' => $cy, 'r' => $r, 'sw' => $width, 'color' => $color, 'op' => $opacity, 'dash' => $dash];
        return $this;
    }

    /**
     * A filled outline: segments ['M',x,y] ['L',x,y] ['C',x1,y1,x2,y2,x,y] ['Z'].
     *
     * @param list<array<int, mixed>> $segs
     */
    public function shape(array $segs, string $fill, float $opacity = 1.0): self
    {
        $this->ops[] = ['t' => 'shape', 'segs' => $segs, 'fill' => $fill, 'op' => $opacity];
        return $this;
    }

    /** @param list<array{0: float, 1: float}> $pts */
    public function line(array $pts, string $color, float $width = 1, float $opacity = 1.0): self
    {
        $this->ops[] = ['t' => 'line', 'pts' => $pts, 'color' => $color, 'sw' => $width, 'op' => $opacity];
        return $this;
    }

    /**
     * Text, measured now. $anchor: start | middle | end. When $maxWidth is
     * set, the size shrinks (down to 60 %) until it fits.
     */
    public function text(float $x, float $y, string $text, string $font, float $size, string $color,
                         string $anchor = 'start', float $tracking = 0, float $opacity = 1.0, float $maxWidth = 0): self
    {
        if ($text === '') {
            return $this;
        }
        if (preg_match('/\p{Devanagari}/u', $text) === 1 && !str_starts_with($font, 'deva')) {
            $font = in_array($font, ['sansB', 'monoB', 'popB', 'popS'], true) ? 'devaB' : 'deva';
        }
        $w = ApCard::measure($font, $size, $text, $tracking);
        if ($maxWidth > 0 && $w > $maxWidth) {
            $fit = max($size * 0.6, $size * $maxWidth / $w);
            $tracking *= $fit / $size;
            $min = $size * 0.6;
            $size = $fit;
            $w = ApCard::measure($font, $size, $text, $tracking);
            // Glyph widths are not perfectly linear in size: step down until it really fits.
            while ($w > $maxWidth && $size > $min) {
                $tracking *= 0.98;
                $size = max($min, $size * 0.98);
                $w = ApCard::measure($font, $size, $text, $tracking);
            }
            // 3 Dec 2026 (mc3): still too wide at the smallest size (a long designation) - end in "…", never off the card.
            if ($w > $maxWidth) {
                $text = self::ellipsis($text, $font, $size, $tracking, $maxWidth);
                $w = ApCard::measure($font, $size, $text, $tracking);
            }
        }
        $this->ops[] = ['t' => 'text', 'x' => $x, 'y' => $y, 'text' => $text, 'font' => $font, 'size' => $size,
                        'color' => $color, 'anchor' => $anchor, 'tr' => $tracking, 'op' => $opacity, 'w' => $w, 'max' => $maxWidth];
        return $this;
    }

    /**
     * 13 Nov 2026 (mg15): one Latin word turned a quarter left, reading from
     * the bottom of the card to the top, centred on ($x, $y) along its run.
     * $x is the baseline. Shrinks to fit $maxLen. No tracking, no fallback
     * glyphs — it is for a role word ("AGENT"), not for names.
     */
    public function vtext(float $x, float $y, string $text, string $font, float $size, string $color, float $opacity = 1.0, float $maxLen = 0): self
    {
        if ($text === '') {
            return $this;
        }
        $w = ApCard::measure($font, $size, $text, 0);
        if ($maxLen > 0 && $w > $maxLen) {
            $size *= $maxLen / $w;
            $w = ApCard::measure($font, $size, $text, 0);
        }
        $this->ops[] = ['t' => 'vtext', 'x' => $x, 'y' => $y, 'text' => $text, 'font' => $font, 'size' => $size, 'color' => $color, 'op' => $opacity, 'w' => $w];
        return $this;
    }

    /**
     * Text that must fit $maxWidth: one line shrunk a little, else two
     * balanced lines (broken between words), else the second line ends in
     * "…". Returns the baseline of the last line drawn, so what follows can
     * move down when a long agency name takes two lines.
     */
    public function textFit(float $x, float $y, string $text, string $font, float $size, string $color, string $anchor,
                            float $maxWidth, float $tracking = 0, int $maxLines = 2, float $minScale = 0.6): float
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '') {
            return $y;
        }
        $w = ApCard::measure($font, $size, $text, $tracking);
        if ($w <= $maxWidth || $maxLines < 2 || $size * $maxWidth / $w >= $size * 0.78) {
            $fitSize = $w <= $maxWidth ? $size : max($size * $minScale, $size * $maxWidth / $w);
            while ($fitSize > $size * $minScale && ApCard::measure($font, $fitSize, $text, $tracking * $fitSize / $size) > $maxWidth) {
                $fitSize = max($size * $minScale, $fitSize * 0.98);
            }
            $this->text($x, $y, self::ellipsis($text, $font, $fitSize, $tracking, $maxWidth), $font, $fitSize, $color, $anchor, $tracking * $fitSize / $size, 1.0, $maxWidth);
            return $y;
        }
        // Two lines, split where the longer line is shortest.
        $words = explode(' ', $text);
        $best = [$text, ''];
        $bestW = PHP_FLOAT_MAX;
        for ($i = 1; $i < count($words); $i++) {
            $a = implode(' ', array_slice($words, 0, $i));
            $b = implode(' ', array_slice($words, $i));
            $m = max(ApCard::measure($font, $size, $a, $tracking), ApCard::measure($font, $size, $b, $tracking));
            if ($m < $bestW) {
                $bestW = $m;
                $best = [$a, $b];
            }
        }
        $fitSize = max($size * $minScale, min($size * 0.9, $size * $maxWidth / max(1, $bestW)));
        // Glyph widths are not perfectly linear in size: step down until both lines really fit.
        while ($fitSize > $size * $minScale
            && max(ApCard::measure($font, $fitSize, $best[0], $tracking * $fitSize / $size),
                   ApCard::measure($font, $fitSize, $best[1], $tracking * $fitSize / $size)) > $maxWidth) {
            $fitSize = max($size * $minScale, $fitSize * 0.98);
        }
        $tr = $tracking * $fitSize / $size;
        $lh = $fitSize * 1.12;
        $y0 = $y - $lh * 0.42;
        $this->text($x, $y0, self::ellipsis($best[0], $font, $fitSize, $tr, $maxWidth), $font, $fitSize, $color, $anchor, $tr, 1.0, $maxWidth);
        $this->text($x, $y0 + $lh, self::ellipsis($best[1], $font, $fitSize, $tr, $maxWidth), $font, $fitSize, $color, $anchor, $tr, 1.0, $maxWidth);
        return $y0 + $lh;
    }

    /**
     * 19 Nov 2026 (u6): one line that mixes Nepali and English ("मोबाइल · MOBILE",
     * "नेपालगञ्ज/Rupaidiha → Surat"). Each script is set in its own face (Poppins
     * for Latin, Noto Sans Devanagari for Nepali) and "→" — which neither face
     * carries — is drawn as a small arrow. Shrinks as a whole (to 60 %) to fit
     * $maxWidth. Returns the width drawn.
     */
    public function mixed(float $x, float $y, string $text, string $font, float $size, string $color,
                          string $anchor = 'start', float $maxWidth = 0, float $tracking = 0, float $opacity = 1.0): float
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            return 0.0;
        }
        $bold  = in_array($font, ['sansB', 'monoB', 'popB', 'popS'], true);
        // 3 Dec 2026 (mc2): "⇄" (the role cards' route) is missing from both faces too — drawn as two arrows.
        $parts = preg_split('/(→|⇄)|(\p{Devanagari}(?:[\p{Devanagari}\p{Mn}\x{200C}\x{200D} ]*[\p{Devanagari}\p{Mn}])?)/u', $text, -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$text];
        // Spaces at a run's ends carry no ink, so a bounding box would lose them: they become gaps.
        $runs = [];
        foreach ($parts as $p) {
            if ($p === '→' || $p === '⇄') {
                $runs[] = ['arrow', $p];
                continue;
            }
            $lead = strlen($p) - strlen(ltrim($p, ' '));
            $core = trim($p, ' ');
            $tail = strlen(rtrim($p, ' ')) < strlen($p) && $core !== '' ? strlen($p) - strlen(rtrim($p, ' ')) : 0;
            if ($lead > 0) { $runs[] = ['gap', '']; }
            if ($core !== '') {
                $runs[] = [preg_match('/\p{Devanagari}/u', $core) === 1 ? ($bold ? 'devaB' : 'deva') : $font, $core];
            }
            if ($tail > 0) { $runs[] = ['gap', '']; }
        }
        $width = static function (float $sz, float $tr) use (&$runs): float {
            $w = 0.0;
            foreach ($runs as [$k, $t]) {
                $w += match ($k) {
                    'arrow' => $sz * 1.05,
                    'gap'   => $sz * 0.28 + $tr,
                    default => ApCard::measure($k, $sz, $t, str_starts_with($k, 'deva') ? 0 : $tr),
                };
            }
            return $w;
        };
        $w = $width($size, $tracking);
        if ($maxWidth > 0 && $w > $maxWidth) {
            $min = $size * 0.6;
            $k = max(0.6, $maxWidth / $w);
            $size *= $k;
            $tracking *= $k;
            $w = $width($size, $tracking);
            while ($w > $maxWidth && $size > $min) {
                $size = max($min, $size * 0.97);
                $tracking *= 0.97;
                $w = $width($size, $tracking);
            }
            // 3 Dec 2026 (mc3): still too wide at 60 % - cut the last words and end in "…", never off the card.
            $ell = false;   // the "…" is its own Latin run: the Nepali face may not carry it
            while ($w > $maxWidth) {
                if (!$ell) {
                    $ell = true;
                    $runs[] = [$font, '…'];
                } else {
                    $i = count($runs) - 2;   // the run just before the "…"
                    if ($i < 0) {
                        break;
                    }
                    [$k, $t] = $runs[$i];
                    $base = ($k === 'gap' || $k === 'arrow') ? '' : rtrim(mb_substr($t, 0, -1));
                    if ($base === '') {
                        array_splice($runs, $i, 1);
                    } else {
                        $runs[$i] = [$k, $base];
                    }
                }
                $w = $width($size, $tracking);
            }
        }
        $cx = match ($anchor) {
            'middle' => $x - $w / 2,
            'end'    => $x - $w,
            default  => $x,
        };
        foreach ($runs as [$k, $t]) {
            if ($k === 'gap') {
                $cx += $size * 0.28 + $tracking;
                continue;
            }
            if ($k === 'arrow') {
                $a  = $size * 1.05;
                $my = $y - $size * 0.32;
                if ($t === '⇄') {
                    // two half-height arrows in the same advance: the upper one points right, the lower one left
                    $th = max(1.2, $size * 0.07);
                    $hh = $size * 0.12;
                    $uy = $my - $hh;
                    $ly = $my + $hh;
                    $this->rect($cx + $a * 0.14, $uy - $th / 2, $a * 0.56, $th, $color, 0, ['op' => $opacity]);
                    $this->shape([['M', $cx + $a * 0.86, $uy], ['L', $cx + $a * 0.64, $uy - $hh], ['L', $cx + $a * 0.64, $uy + $hh], ['Z']], $color, $opacity);
                    $this->rect($cx + $a * 0.30, $ly - $th / 2, $a * 0.56, $th, $color, 0, ['op' => $opacity]);
                    $this->shape([['M', $cx + $a * 0.14, $ly], ['L', $cx + $a * 0.36, $ly - $hh], ['L', $cx + $a * 0.36, $ly + $hh], ['Z']], $color, $opacity);
                    $cx += $a;
                    continue;
                }
                $th = max(1.2, $size * 0.085);
                $this->rect($cx + $a * 0.14, $my - $th / 2, $a * 0.56, $th, $color, 0, ['op' => $opacity]);
                $this->shape([['M', $cx + $a * 0.86, $my], ['L', $cx + $a * 0.6, $my - $size * 0.2], ['L', $cx + $a * 0.6, $my + $size * 0.2], ['Z']], $color, $opacity);
                $cx += $a;
                continue;
            }
            $tr = str_starts_with($k, 'deva') ? 0 : $tracking;
            $this->text($cx, $y, $t, $k, $size, $color, 'start', $tr, $opacity);
            $cx += ApCard::measure($k, $size, $t, $tr);
        }
        return $w;
    }

    /** Shorten with "…" until it fits (only when even the smallest size is too wide). */
    private static function ellipsis(string $t, string $font, float $size, float $tr, float $max): string
    {
        if (ApCard::measure($font, $size, $t, $tr) <= $max) {
            return $t;
        }
        while (mb_strlen($t) > 1 && ApCard::measure($font, $size, $t . '…', $tr) > $max) {
            $t = mb_substr($t, 0, -1);
        }
        return rtrim($t) . '…';
    }

    /** A photo, cropped to cover the box. $shape: 'round' (radius $r) or 'circle'. */
    /**
     * 1 Dec 2026 (aid1): $crop = ['zoom' => 1..2.5, 'fx' => 0..1, 'fy' => 0..1] moves the
     * crop window (the card studio's "photo fit"). Left out, the picture is cut exactly
     * as before: centred across, 30 % from the top.
     *
     * @param array{zoom?: float, fx?: float, fy?: float} $crop
     */
    public function image(float $x, float $y, float $w, float $h, string $abs, float $r = 0, string $shape = 'round', array $crop = []): self
    {
        $op = ['t' => 'image', 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'abs' => $abs, 'r' => $r, 'shape' => $shape];
        $zoom = max(1.0, min(2.5, (float) ($crop['zoom'] ?? 1.0)));
        $fx   = max(0.0, min(1.0, (float) ($crop['fx'] ?? 0.5)));
        $fy   = max(0.0, min(1.0, (float) ($crop['fy'] ?? 0.3)));
        if ($zoom !== 1.0 || $fx !== 0.5 || $fy !== 0.3) {
            $op += ['zoom' => $zoom, 'fx' => $fx, 'fy' => $fy];
        }
        $this->ops[] = $op;
        return $this;
    }

    /**
     * A site picture (the office logo, a flag) fitted INSIDE the box, its
     * transparency kept. $rel is relative to the web root, e.g.
     * 'assets/img/logo-mark-tm.png'. $align: start | middle | end.
     * A missing file draws nothing.
     */
    public function art(float $x, float $y, float $w, float $h, string $rel, string $align = 'middle'): self
    {
        $abs = ApCard::assetFile($rel);
        $sz  = $abs !== '' ? @getimagesize($abs) : false;
        if ($sz === false || $sz[0] < 1 || $sz[1] < 1) {
            return $this;
        }
        $k  = min($w / $sz[0], $h / $sz[1]);
        $dw = $sz[0] * $k;
        $dh = $sz[1] * $k;
        $dx = match ($align) {
            'start' => $x,
            'end'   => $x + $w - $dw,
            default => $x + ($w - $dw) / 2,
        };
        $this->ops[] = ['t' => 'art', 'x' => $dx, 'y' => $y + ($h - $dh) / 2, 'w' => $dw, 'h' => $dh, 'rel' => $rel, 'abs' => $abs];
        return $this;
    }

    /** @param array<int, array<int, bool>> $matrix */
    public function qr(float $x, float $y, float $size, array $matrix, string $fg = '#0F1A36'): self
    {
        $this->ops[] = ['t' => 'qr', 'x' => $x, 'y' => $y, 'size' => $size, 'm' => $matrix, 'fg' => $fg];
        return $this;
    }

    /** Everything until unclip() is cut to this rectangle. */
    public function clip(float $x, float $y, float $w, float $h): self
    {
        $this->ops[] = ['t' => 'clip', 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h];
        return $this;
    }

    public function unclip(): self
    {
        $this->ops[] = ['t' => 'unclip'];
        return $this;
    }
}

final class ApCard
{
    public const SIDES = ['id-front', 'id-back', 'vc-front', 'vc-back'];

    /** key => [file, css family, weight, style] */
    private const FONTS = [
        'sans'    => ['agentpro/fonts/Outfit-Regular.ttf', 'APOutfit', 400, 'normal'],
        'sansB'   => ['agentpro/fonts/Outfit-Bold.ttf', 'APOutfit', 700, 'normal'],
        'mono'    => ['agentpro/fonts/GeistMono-Regular.ttf', 'APGeistMono', 400, 'normal'],
        'monoB'   => ['agentpro/fonts/GeistMono-Bold.ttf', 'APGeistMono', 700, 'normal'],
        'caps'    => ['agentpro/fonts/ArsenalSC-Regular.ttf', 'APArsenal', 400, 'normal'],
        'deva'    =>['fonts/NotoSansDevanagari.ttf', 'APDeva', 400, 'normal'],
        // 19 Nov 2026 (u6, CD-1): the three new card designs are set in Poppins (owner's
        // blueprint); Devanagari falls back to Noto Sans Devanagari, drawn a touch heavier for "bold".
        'devaB'   => ['fonts/NotoSansDevanagari.ttf', 'APDeva', 700, 'normal'],
        'pop'     => ['fonts/Poppins-Regular.ttf', 'APPoppins', 400, 'normal'],
        'popM'    => ['fonts/Poppins-Medium.ttf', 'APPoppins', 500, 'normal'],
        'popS'    => ['fonts/Poppins-SemiBold.ttf', 'APPoppins', 600, 'normal'],
        'popB'    => ['fonts/Poppins-Bold.ttf', 'APPoppins', 700, 'normal'],
    ];

    /* The palette of the philosophy: a deep royal field, ivory ground, gold filament, one red seal. */
    private const NAVY   = '#13224F';
    private const ROYAL  = '#1C2F6B';
    private const INK    = '#0F1A36';
    private const GOLD   = '#C9973A';
    private const GOLD_L = '#E9C77B';
    private const GOLD_D = '#946A1E';
    private const IVORY  = '#FBF9F3';
    private const MUTED  = '#5D6680';
    private const RED    = '#B3122D';
    private const WA     = '#169C4F';
    private const AMBER  = '#B45309';
    /* 6 Nov 2026: the logo's own blue + orange, for the WAVE and MINIMAL designs */
    private const B_NAVY     = '#12264E';
    private const B_BLUE     = '#1D4FA3';
    private const B_ORANGE   = '#F07C1F';
    private const B_ORANGE_L = '#FFB36B';
    private const B_ORANGE_D = '#C25A0B';
    /** The designs an office or a member may choose (vc_theme). wave / minimal change the fronts too. */
    public const THEMES = ['royal' => 'Royal (navy & gold)', 'gold' => 'Gold (ivory)', 'night' => 'Night (black & gold)',
                           'wave' => 'Wave (blue & orange, modern)', 'minimal' => 'Minimal (clean white)'];

    /** Units per millimetre (the scene is in tenths of a mm). */
    private const UNITS_PER_MM = 10;

    /* =================================================================
     *  Fonts and measuring
     * ================================================================= */

    public static function fontFile(string $key): string
    {
        $rel = self::FONTS[$key][0] ?? self::FONTS['sans'][0];
        $abs = ASSET_PATH . '/' . $rel;
        if (!is_file($abs)) {
            // Tests and odd installs: the add-on's own copy next to this file.
            $alt = dirname(__DIR__) . '/assets/' . $rel;
            $abs = is_file($alt) ? $alt : ASSET_PATH . '/' . self::FONTS['sans'][0];
        }
        return $abs;
    }

    /** @var array<string, float> */
    private static array $advCache = [];

    /** Width of $text at $px (font size in units), with $tracking added between letters. */
    public static function measure(string $font, float $px, string $text, float $tracking = 0): float
    {
        $file = self::fontFile($font);
        $pt   = $px * 0.75;                                   // GD sets type at 96 dpi
        if (str_starts_with($font, 'deva')) {
            // HarfBuzz (DevShape) when the server has it: the width of the SHAPED run.
            $hb = self::hbShape($text);
            if ($hb !== null) {
                $adv = 0;
                foreach ($hb['g'] as $g) {
                    $adv += $g[1];
                }
                return $adv * $pt * 96.0 / 72.0 / max(1, (int) $hb['upem']) + ($font === 'devaB' ? $px * 0.03 : 0.0);
            }
            $text = self::devShape($text);
        }
        if ($tracking == 0.0 && !self::needsFallback($font, $text)) {
            $b = imagettfbbox($pt, 0, $file, $text);
            return $b === false ? 0.0 : (float) ($b[2] - $b[0]);
        }
        $w = 0.0;
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($chars as $c) {
            $w += self::advance(self::glyphFile($font, $file, $c), $pt, $c);
        }
        return $w + $tracking * max(0, count($chars) - 1);
    }

    /** Only Geist Mono carries the rupee sign: GD has no font fallback, so ₹ is drawn from it. */
    private static function needsFallback(string $font, string $text): bool
    {
        return !str_starts_with($font, 'mono') && str_contains($text, '₹');
    }

    private static function glyphFile(string $font, string $file, string $c): string
    {
        if ($c !== '₹' || str_starts_with($font, 'mono')) {
            return $file;
        }
        return self::fontFile($font === 'sansB' ? 'monoB' : 'mono');
    }

    /** One character's advance, including a space (whose ink is empty). */
    private static function advance(string $file, float $pt, string $c): float
    {
        $k = $file . '|' . $pt . '|' . $c;
        if (!isset(self::$advCache[$k])) {
            $a = imagettfbbox($pt, 0, $file, 'H' . $c . 'H');
            $b = imagettfbbox($pt, 0, $file, 'HH');
            self::$advCache[$k] = ($a === false || $b === false) ? $pt : (float) (($a[2] - $a[0]) - ($b[2] - $b[0]));
        }
        return self::$advCache[$k];
    }

    /** GD draws Devanagari without shaping; the site's dev_shape() fixes the i-vowel. */
    private static function devShape(string $text): string
    {
        return function_exists('dev_shape') ? dev_shape($text) : $text;
    }

    /** null = not probed yet; false = this server cannot shape (no HarfBuzz) — never ask again. */
    private static ?bool $hbOk = null;

    /**
     * 19 Nov 2026 (u6): a Devanagari run shaped by HarfBuzz (includes/devshape.php,
     * the engine the tickets already use), or null when the server has no shaper —
     * then the old unshaped path draws it. Probed once per request.
     *
     * @return array{upem:int, g:list<array{0:int,1:int,2:int,3:int}>}|null
     */
    private static function hbShape(string $text): ?array
    {
        if ($text === '' || self::$hbOk === false || !class_exists('DevShape', false)
            || !is_file(DevShape::gidFontFile()) || !Settings::getBool('ap_card_harfbuzz', true)) {
            return null;
        }
        if (self::$hbOk === null) {
            self::$hbOk = DevShape::shape('क') !== null;
            if (!self::$hbOk) {
                return null;
            }
        }
        return DevShape::shape($text);
    }

    /** Shape every Devanagari string a card will print in ONE child process (web requests). */
    private static function hbPrime(array $texts): void
    {
        if (self::$hbOk === false || !class_exists('DevShape', false) || !Settings::getBool('ap_card_harfbuzz', true)) {
            return;
        }
        $list = [];
        foreach ($texts as $t) {
            foreach (preg_split('/(→|⇄)|(\p{Devanagari}(?:[\p{Devanagari}\p{Mn}\x{200C}\x{200D} ]*[\p{Devanagari}\p{Mn}])?)/u', (string) $t, -1,
                         PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $p) {
                if (preg_match('/\p{Devanagari}/u', $p) === 1) {
                    $list[] = trim($p);
                }
            }
        }
        if ($list !== [] && self::hbShape('क') !== null) {
            DevShape::prime(array_values(array_unique($list)));
        }
    }

    /* =================================================================
     *  Building the four sides
     * ================================================================= */

    /**
     * @param array<string, mixed> $m AgentPro::member()
     * @param string $variant '' = the office's default (ap_id_front_style / ap_vc_style);
     *                        royal | modern | heritage = one of the three designs (19 Nov 2026);
     *                        portrait = the mg15 ID card (and the member's own vc_theme)
     */
    public static function scene(array $m, string $side, string $variant = ''): ApScene
    {
        $m   = self::prepare($m);
        // 1 Dec 2026 (aid1): the five studio templates (ID + visiting card as one family).
        // An asked template key, or this member's own saved design when nothing is asked.
        $design = ApTpl::pick($m, $variant);
        if ($design !== null) {
            if (!in_array($side, self::SIDES, true)) {
                throw new RuntimeException('Unknown card side.');
            }
            self::hbPrime(self::devaStrings($m));
            return ApTpl::scene($m, $side, $design);
        }
        $tpl = (string) ($m['theme'] ?? '');
        $id  = self::idStyle($variant);
        $vc  = self::vcStyle($variant);
        if ($id !== 'portrait' || $vc !== 'theme') {
            self::hbPrime(self::devaStrings($m));
        }
        return match ($side) {
            // 13 Nov 2026 (mg15, owner: "sabai ko design yestai hos"): ONE ID front for every
            // member and every theme — the portrait card. The three older fronts stay below, unused.
            // 19 Nov 2026 (CD-1): three designs with a BIG photo on top; 'portrait' keeps the mg15 card.
            'id-front' => $id === 'portrait' ? self::idFrontPortrait($m) : self::idFrontPro($m, $id),
            'id-back'  => $id === 'portrait' ? self::idBack($m) : self::idBackPro($m, $id),
            'vc-front' => $vc !== 'theme' ? self::vcFrontPro($m, $vc)
                : ($tpl === 'wave' ? self::vcFrontWave($m) : ($tpl === 'minimal' ? self::vcFrontMinimal($m) : self::vcFront($m))),
            'vc-back'  => $vc !== 'theme' ? self::vcBackPro($m, $vc) : self::vcBack($m),
            default    => throw new RuntimeException('Unknown card side.'),
        };
    }

    /** The ID designs an office may pick (ap_id_front_style). */
    public const ID_STYLES = [
        'royal'    => 'Royal Gold (navy & gold)',
        'modern'   => 'Modern Blue (blue → purple)',
        'heritage' => 'Nepal-India Heritage (saffron & crimson)',
        'portrait' => 'Classic portrait (13 Nov design)',
        // 1 Dec 2026 (aid1): the card studio's five template families (ApTpl::TEMPLATES).
        'spine'    => 'Studio · Vertical Name',
        'frame'    => 'Studio · Collector Frame',
        'bold'     => 'Studio · Bold Portrait',
        'corp'     => 'Studio · Corporate Clean',
        'trust'    => 'Studio · Travel Partner',
        'filigree' => 'Studio · Filigree',
        // 3 Dec 2026 (mc2): the role card family (owner's canvas) — one key per role (ApTpl::ROLE_DESIGNS)
        'rolelead'   => 'Role · Director / Manager',
        'roleoffice' => 'Role · Office staff',
        'roleagent'  => 'Role · Agent',
        'rolecrew'   => 'Role · Driver & crew',
        'rolenepal'  => 'Role · Nepal desk',
    ];

    /** The three designs that come with every card (the API's ?variant=). */
    public const VARIANTS = ['royal', 'modern', 'heritage'];

    /** royal | modern | heritage | portrait — the asked one, else the office's default. */
    public static function idStyle(string $variant = ''): string
    {
        $v = strtolower(trim($variant));
        if (!isset(self::ID_STYLES[$v])) {
            $v = self::classic() ? 'portrait' : strtolower(trim(Settings::getString('ap_id_front_style', 'royal')));
        }
        return isset(self::ID_STYLES[$v]) ? $v : 'royal';
    }

    /**
     * ONE switch back to the 13 Nov cards (fix pass, 19 Nov): ap_card_classic=1 makes
     * the office default the old portrait ID + each member's own visiting-card theme +
     * the WhatsApp QR on its back, whatever the three separate settings say. An
     * explicitly asked design (?variant=royal) still draws.
     */
    public static function classic(): bool
    {
        return Settings::getBool('ap_card_classic', false);
    }

    /** royal | modern | heritage | theme (= each member's own vc_theme, the pre-19-Nov cards). */
    public static function vcStyle(string $variant = ''): string
    {
        $v = strtolower(trim($variant));
        if (in_array($v, self::VARIANTS, true)) {
            return $v;
        }
        if ($v === 'portrait' || self::classic()) {
            return 'theme';
        }
        $v = strtolower(trim(Settings::getString('ap_vc_style', 'royal')));
        return in_array($v, self::VARIANTS, true) || $v === 'theme' ? $v : 'royal';
    }

    /**
     * 19 Nov 2026 (NP-4): a Nepal member (+977) gets a Nepal-first card when
     * ap_card_nepal_first is on — the Nepal company (name, PAN, Nepalgunj office,
     * Nepal numbers) once the office has typed it in, the Nepal flag first, the
     * route as the member travels it. Nothing is invented: until nepal_company is
     * set, the India letterhead stays and only the flags and the route turn round.
     * Safe to call twice.
     *
     * @param array<string, mixed> $m
     * @return array<string, mixed>
     */
    public static function prepare(array $m): array
    {
        if (!empty($m['_apPrepared'])) {
            return $m;
        }
        $m['_apPrepared'] = true;
        $m['company'] = (array) ($m['company'] ?? Settings::company());
        $np = ($m['country'] ?? '') === 'NP' || (string) ($m['countryCode'] ?? '') === '977';
        // AgentPro::member() may already have chosen (flagFirst, company.entity); else decide here.
        $m['nepalFirst'] = isset($m['flagFirst']) ? $m['flagFirst'] === 'NP' : ($np && Settings::getBool('ap_card_nepal_first', true));
        if ($m['nepalFirst'] && ($m['company']['entity'] ?? '') !== 'NP') {
            $co = method_exists('Settings', 'companyForCountry')
                ? (array) call_user_func(['Settings', 'companyForCountry'], 'NP')
                : Settings::companyFor(null, 'NP');
            if (($co['entity'] ?? '') === 'NP') {
                $m['company'] = array_merge($m['company'], $co);
            }
        }
        $m['company'] += ['entity' => 'IN', 'regLabel' => trim((string) ($m['company']['cin'] ?? '')) !== '' ? 'CIN' : '',
                          'regNo' => (string) ($m['company']['cin'] ?? '')];
        return $m;
    }

    /** "CIN U52291…" / "PAN 612454076" — '' when the company has no number set (never a bare "CIN "). */
    public static function regLine(array $co): string
    {
        $line = trim((string) ($co['regLine'] ?? ''));
        if ($line !== '') {
            return $line;
        }
        $label = trim((string) ($co['regLabel'] ?? ''));
        $no    = trim((string) ($co['regNo'] ?? ''));
        if ($no === '' && ($co['entity'] ?? 'IN') !== 'NP') {
            [$label, $no] = ['CIN', trim((string) ($co['cin'] ?? ''))];
        }
        return $no === '' ? '' : trim(($label !== '' ? $label : 'Reg.') . ' ' . $no);
    }

    /** Every Devanagari string a card may print (shaped in one go on the live server). @return list<string> */
    private static function devaStrings(array $m): array
    {
        $co = (array) ($m['company'] ?? []);
        return array_merge(array_values(self::NE), [
            self::routeLine($m), self::roleWord($m), (string) ($co['legalNe'] ?? ''), (string) ($co['addressNe'] ?? ''),
            (string) ($co['mantra'] ?? ''),
            // the bilingual labels (u6 fix pass): phone rows, visiting-card rows, issue date
            'नेपाल कार्यालय', 'नेपाल २४', 'भारत कार्यालय', '२४', '७', 'सहायता', 'मुख्य कार्यालय', 'जारी मिति',
        ], ApTpl::roleStrings($m));                          // 3 Dec 2026 (mc2): the role cards' own Nepali
    }

    /**
     * A QR matrix that always fits the site's encoder (version ≤ 10): the
     * first text that fits at the preferred error correction, else at a
     * lower one. Returns [matrix, ecc] — the caller only overlays a logo
     * when it got ECC_H.
     *
     * $maxVersion caps the density of every text but the last: a code that
     * would come out bigger is skipped for the next, shorter text. On a
     * 27 mm visiting-card QR, version 7 still gives 0.6 mm modules, which a
     * phone reads at arm's length with a logo on top; version 10 does not.
     *
     * @param list<string> $texts most wanted first
     * @return array{0: array<int, array<int, bool>>, 1: int}
     */
    public static function safeQr(array $texts, int $ecc = QrCode::ECC_M, int $maxVersion = 40): array
    {
        $levels = array_values(array_unique([$ecc, QrCode::ECC_M, QrCode::ECC_L]));
        $last = count($texts) - 1;
        foreach (array_values($texts) as $i => $t) {
            foreach ($levels as $lvl) {
                try {
                    $mx = QrCode::matrix($t, $lvl);
                } catch (RuntimeException $e) {
                    continue;                               // too long at this level — try the next
                }
                if ($i < $last && count($mx) > 17 + 4 * $maxVersion) {
                    continue 2;                             // fits, but too dense — the next text
                }
                return [$mx, $lvl];
            }
        }
        return [QrCode::matrix(rtrim(APP_URL, '/'), QrCode::ECC_M), QrCode::ECC_M];
    }

    /** The public verify link printed in the ID card's QR. */
    public static function verifyUrl(array $m): string
    {
        return appUrl('id.php?c=' . rawurlencode((string) $m['cardToken']));
    }

    /* =================================================================
     *  Company identity, shared by every face
     * ================================================================= */

    public const LOGO       = 'assets/img/logo-mark-tm.png';
    public const FLAG_IN    = 'assets/img/flag-in.png';
    public const FLAG_NP    = 'assets/img/flag-np.png';

    /** An asset path under the web root ('' when the file is missing). */
    public static function assetFile(string $rel): string
    {
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        if ($rel === '' || str_contains($rel, '..')) {
            return '';
        }
        $abs = dirname(__DIR__) . '/' . $rel;
        return is_file($abs) ? $abs : '';
    }

    /**
     * The wordmark from company_legal: "S Hari Global Private Limited" →
     * ['S HARI GLOBAL', 'PRIVATE LIMITED']. A name without a company suffix
     * stays on one line.
     *
     * @return array{0: string, 1: string}
     */
    public static function wordmark(array $co): array
    {
        $legal = trim((string) preg_replace('/\s+/u', ' ', (string) ($co['legal'] ?? '')));
        if ($legal === '') {
            $legal = 'S Hari Global Private Limited';
        }
        if (preg_match('/^(.+?)[\s,]+(private\s+limited|pvt\.?\s*ltd\.?|limited|ltd\.?|llp)$/iu', $legal, $mm) === 1) {
            $tail = preg_match('/^p/iu', $mm[2]) === 1 ? 'PRIVATE  LIMITED' : mb_strtoupper(rtrim($mm[2], '.'));
            return [mb_strtoupper(trim($mm[1])), $tail];
        }
        return [mb_strtoupper($legal), ''];
    }

    /**
     * The office numbers from company_counters ("Mehsana +91 91048 01507 ·
     * Ahmedabad …") as [town, number] pairs. A number that is the 24/7 line
     * (already printed beside the CEO) or repeats is left out, so the
     * Mehsana / Ahmedabad / Surat offices come first.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function offices(array $co, int $max = 3): array
    {
        $digits = static fn(string $v): string => substr(preg_replace('/\D/', '', $v) ?? '', -10);
        $seen = [$digits((string) ($co['phone247'] ?? '')) => true];
        $parts = preg_split('/\s*(?:·|\||;|\n)\s*/u', (string) ($co['counters'] ?? '')) ?: [];
        $out = [];
        foreach ($parts as $c) {
            // Anything that is not a letter, digit or bracket is trimmed off the ends.
            $c = trim((string) preg_replace('/^[^\p{L}\p{N}+(]+|[^\p{L}\p{N})]+$/u', '', $c));
            if ($c === '' || preg_match('/^(.*?)\s*(\+?\d[\d\s-]{6,})$/u', $c, $mm) !== 1) {
                continue;
            }
            $key = $digits($mm[2]);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = [trim($mm[1]) !== '' ? trim($mm[1]) : 'Office', trim($mm[2])];
            if (count($out) >= $max) {
                break;
            }
        }
        return $out;
    }

    /** "AGENT CODE" / "STAFF NO." — the label of the number the card carries. */
    public static function codeLabel(array $m): string
    {
        return !empty($m['isAgent']) ? 'AGENT CODE' : 'STAFF NO.';
    }

    public static function kycVerified(array $m): bool
    {
        return (string) ($m['kycStatus'] ?? '') === 'verified';
    }

    /** The office looked at the ID and refused it (admin_profiles.kyc_status = 'rejected'). */
    public static function kycRejected(array $m): bool
    {
        return (string) ($m['kycStatus'] ?? '') === 'rejected';
    }

    /**
     * The line under the company name on the visiting card: the member's own
     * vc_tagline when they typed one, else the company's card line. AgentPro::member()
     * fills 'tagline' with ap_card_tagline when vc_tagline is empty - that is the
     * service line the card already prints top right, so it counts as "not set".
     */
    public static function vcTagline(array $m): string
    {
        $tag = trim((string) ($m['tagline'] ?? ''));
        if ($tag === '' || $tag === trim(Settings::getString('ap_card_tagline', 'India & Nepal Travel Service'))) {
            $co  = (array) ($m['company'] ?? []);
            $tag = trim((string) ($co['cardTagline'] ?? $co['tagline'] ?? ''));
        }
        return $tag;
    }

    /** The company's WhatsApp chat link (the bot on wa_order_number). */
    public static function chatUrl(array $m): string
    {
        $d = (string) ($m['company']['chat'] ?? '');
        if ($d === '') {
            $d = Settings::chatWhatsApp();
        }
        return 'https://wa.me/' . $d;
    }

    /** India and Nepal flags side by side, $h tall, starting at $x ('start') or ending there ('end'). */
    public static function flags(ApScene $s, float $x, float $y, float $h, string $align = 'start', bool $npFirst = false, bool $plate = false): void
    {
        $wIn = $h * 1.5;
        $wNp = $h * 0.82;
        $gap = $h * 0.28;
        $total = $wIn + $gap + $wNp;
        $x0 = match ($align) {
            'end'    => $x - $total,
            'middle' => $x - $total / 2,
            default  => $x,
        };
        if ($plate) {   // on a dark or crimson ground, Nepal's crimson needs a white plate to be seen
            $pad = $h * 0.22;
            $s->rect($x0 - $pad, $y - $pad, $total + 2 * $pad, $h + 2 * $pad, '#FFFFFF', $pad * 1.6);
        }
        // 19 Nov 2026 (NP-4): a Nepal-first card shows Nepal's flag first.
        $xIn = $npFirst ? $x0 + $wNp + $gap : $x0;
        $xNp = $npFirst ? $x0 : $x0 + $wIn + $gap;
        // A hairline frame keeps India's white band visible on a white ground.
        $s->rect($xIn - 1, $y - 1, $wIn + 2, $h + 2, '#C9CEDB', 1.5);
        $s->art($xIn, $y, $wIn, $h, self::FLAG_IN, 'start');
        $s->art($xNp, $y, $wNp, $h, self::FLAG_NP, 'start');
    }

    /** The KYC mark at the photo's lower right: the red seal when verified, else an amber pill. */
    public static function kycMark(ApScene $s, array $m, float $cx, float $cy, float $photoMidX, float $photoBottom): void
    {
        if (self::kycVerified($m)) {
            $s->circle($cx, $cy, 27, '#FFFFFF');
            $s->circle($cx, $cy, 23, self::RED);
            $s->ring($cx, $cy, 18.5, 1.2, '#FFFFFF', 0.8);
            $s->line([[$cx - 10, $cy + 0.5], [$cx - 2.5, $cy + 8], [$cx + 11, $cy - 8]], '#FFFFFF', 4.4);
            return;
        }
        // A refused ID is not "in progress": say so, in red.
        $rejected = self::kycRejected($m);
        $t = $rejected ? 'KYC  NOT  VERIFIED' : 'KYC  PENDING';
        $w = self::measure('caps', 14, $t, 1.4) + 30;
        $s->rect($photoMidX - $w / 2, $photoBottom - 17, $w, 32, '#FFFFFF', 16);
        $s->rect($photoMidX - $w / 2 + 2, $photoBottom - 15, $w - 4, 28, $rejected ? self::RED : self::AMBER, 14);
        $s->text($photoMidX, $photoBottom + 4.5, $t, 'caps', 14, '#FFFFFF', 'middle', 1.4);
    }

    /** A QR on a white plate; $badge puts the green WhatsApp disc in its heart (only at ECC H). */
    public static function qrPlate(ApScene $s, float $x, float $y, float $size, array $texts, string $rule, bool $badge = false, int $maxVersion = 40): void
    {
        $pad = $size * 0.075;
        $s->rect($x, $y, $size, $size, '#FFFFFF', $size * 0.08, ['stroke' => $rule, 'sw' => 2]);
        [$mx, $lvl] = self::safeQr($texts, $badge ? QrCode::ECC_H : QrCode::ECC_M, $maxVersion);
        $q = $size - 2 * $pad;
        $eye = match ($rule) {
            self::WA     => '#0E7A40',
            self::GOLD   => self::GOLD_D,
            self::GOLD_L => self::GOLD_D,
            default      => self::B_ORANGE_D,
        };
        self::qrArt($s, $x + $pad, $y + $pad, $q, $mx, self::B_NAVY, self::B_BLUE, $eye);
        if ($badge && $lvl === QrCode::ECC_H) {
            $c = $x + $size / 2;
            $b = $q * 0.2;
            $s->rect($c - $b / 2, $y + $size / 2 - $b / 2, $b, $b, '#FFFFFF', $b * 0.22);
            self::waGlyph($s, $c, $y + $size / 2, $b * 0.4);
        }
    }

    /**
     * 12 Nov 2026 (owner: "QR ajai advance, colourful, print garera use garna
     * milne"): the colour QR. Same matrix, so it scans exactly like the plain
     * one — the modules run navy to blue top to bottom, and the three finder
     * squares become rounded "eyes" with an accent heart. Every colour is
     * dark on white (print and phone safe); nothing covers a data module.
     *
     * @param array<int, array<int, bool>> $mx
     */
    public static function qrArt(ApScene $s, float $x, float $y, float $size, array $mx, string $c1, string $c2, string $eye): void
    {
        $n = count($mx);
        if ($n < 21) {
            $s->qr($x, $y, $size, $mx, $c1);
            return;
        }
        $cell = $size / $n;
        $eyes = [[0, 0], [$n - 7, 0], [0, $n - 7]];   // [col, row] of each finder
        foreach ($eyes as [$ex, $ey]) {
            for ($r = 0; $r < 7; $r++) {
                for ($c = 0; $c < 7; $c++) {
                    $mx[$ey + $r][$ex + $c] = false;
                }
            }
        }
        $a = self::rgb($c1);
        $z = self::rgb($c2);
        $bands = 6;
        $blank = array_fill(0, $n, false);
        for ($b = 0; $b < $bands; $b++) {
            $from = intdiv($n * $b, $bands);
            $to   = intdiv($n * ($b + 1), $bands);
            $part = [];
            for ($r = 0; $r < $n; $r++) {
                $part[$r] = ($r >= $from && $r < $to) ? $mx[$r] : $blank;
            }
            $t = $b / ($bands - 1);
            $col = sprintf('#%02X%02X%02X',
                (int) round($a[0] + ($z[0] - $a[0]) * $t), (int) round($a[1] + ($z[1] - $a[1]) * $t), (int) round($a[2] + ($z[2] - $a[2]) * $t));
            $s->qr($x, $y, $size, $part, $col);
        }
        foreach ($eyes as [$ex, $ey]) {
            $px = $x + $ex * $cell;
            $py = $y + $ey * $cell;
            $s->rect($px, $py, 7 * $cell, 7 * $cell, $c1, 0.7 * $cell);
            $s->rect($px + $cell, $py + $cell, 5 * $cell, 5 * $cell, '#FFFFFF', 0.4 * $cell);
            $s->rect($px + 2 * $cell, $py + 2 * $cell, 3 * $cell, 3 * $cell, $eye, 0.5 * $cell);
        }
    }

    /** The member's own photo file, or '' when there is none on disk. */
    public static function photoAbs(array $m): string
    {
        $abs = ((string) ($m['photo'] ?? '') !== '' && str_starts_with((string) $m['photo'], 'agents/')) ? UPLOAD_PATH . '/' . $m['photo'] : '';
        return ($abs !== '' && is_file($abs)) ? $abs : '';
    }

    /**
     * 13 Nov 2026 (mg15) — the portrait ID front, after the owner's Canva
     * reference ("front ma thulo photo; naam, code number, S Hari Global ko
     * logo ra head office sano ma, pachhi agent ko barema; ajhai minimal"):
     *   - a blue spine on the left: the logo, and the role word running up it;
     *   - on white: the NAME, the code number, the member's own WhatsApp,
     *     the head office in small print;
     *   - the photo, large, down to the foot of the card;
     *   - a navy foot cut on the slant: designation, validity, website.
     * No QR on this side — the card's one scanner is on the back.
     */
    private static function idFrontPortrait(array $m): ApScene
    {
        $co = $m['company'];
        $s  = new ApScene(540, 856, 32);
        $s->rect(0, 0, 540, 856, '#FFFFFF');

        // The photo first, so the spine and the foot lie over its edges.
        // 13 Nov 2026 (owner: "thulo white-background photo, front ko ~35% area"): the photo
        // box is 364 x 470 of 540 x 856 (37 %; about 35 % shows above the slanted foot),
        // on a white ground so a white-background portrait melts into the card.
        $s->rect(176, 262, 364, 594, '#FFFFFF');
        self::portrait($s, $m, 176, 262, 364, 470, 0);

        // The spine.
        $s->rect(0, 0, 176, 856, self::B_BLUE);
        $s->shape([['M', 0, 0], ['L', 176, 0], ['L', 176, 150], ['C', 120, 196, 56, 196, 0, 150], ['Z']], self::B_NAVY, 0.55);
        $s->rect(18, 20, 140, 88, '#FFFFFF', 18);
        $s->art(26, 27, 124, 74, self::LOGO, 'middle');
        $role = $m['isAgent'] ? ($m['isOrg'] ? 'AGENCY' : 'AGENT') : 'STAFF';
        $s->vtext(127, 440, $role, 'sansB', 112, '#FFFFFF', 1.0, 430);

        // Who: name, number, WhatsApp, head office.
        $x    = 198;
        $last = $s->textFit($x, 62, mb_strtoupper((string) $m['name']), 'sansB', 36, self::INK, 'start', 322);
        $y    = $last + 34;
        $idNo = $m['idNo'] !== '' ? (string) $m['idNo'] : 'PENDING';
        $s->text($x, $y, self::codeLabel($m), 'caps', 14, self::MUTED, 'start', 1.6);
        $s->text($x, $y + 28, $idNo, 'monoB', 25, self::B_BLUE, 'start', 1, 1.0, 322);
        $y += 62;
        $wa = (string) ($m['waDisplay'] ?: $m['callDisplay']);
        if ($wa !== '') {
            self::waGlyph($s, $x + 11, $y - 6, 11);
            $s->text($x + 30, $y, $wa, 'sansB', 19, self::INK, 'start', 0.2, 1.0, 292);
            $y += 28;
        }
        $place = trim((string) ($m['branch'] !== '' ? $m['branch'] : ''));
        $head  = trim((string) ($co['address'] ?? ''));
        if ($place !== '' && $y <= 212) {
            $s->text($x, $y, $place, 'sansB', 15, self::INK, 'start', 0, 1.0, 322);
            $y += 22;
        }
        if ($head !== '') {   // the head office, in small print (as many lines as still fit above the photo)
            foreach (self::wrap('Head Office: ' . $head, 'sans', 14, 322, max(1, min(2, (int) floor((258 - $y) / 18) + 1))) as $i => $ln) {
                $s->text($x, $y + $i * 18, $ln, 'sans', 14, self::MUTED);
            }
        }

        // The foot, on the slant: an orange filament over navy.
        $s->shape([['M', 0, 728], ['L', 540, 652], ['L', 540, 668], ['L', 0, 744], ['Z']], self::B_ORANGE);
        $s->shape([['M', 0, 744], ['L', 540, 668], ['L', 540, 856], ['L', 0, 856], ['Z']], self::B_NAVY);
        self::kycMark($s, $m, 494, 612, 358, 636);
        $s->textFit(28, 796, mb_strtoupper((string) ($m['designation'] !== '' ? $m['designation'] : self::idClass($m))), 'caps', 19, '#FFFFFF', 'start', 484, 3, 1);
        $valid = $m['validUntil'] !== '' ? 'VALID TILL ' . mb_strtoupper(date('M Y', (int) strtotime((string) $m['validUntil']))) : ($m['designation'] !== '' ? self::idClass($m) : '');
        $s->text(28, 828, $valid, 'caps', 14, self::B_ORANGE_L, 'start', 1.6, 1.0, 240);
        $s->text(512, 828, 'www.' . self::web($co), 'mono', 14, '#FFFFFF', 'end', 0.2, 0.9, 230);
        return $s;
    }

    private static function idFront(array $m): ApScene
    {
        $co = $m['company'];
        [$w1, $w2] = self::wordmark($co);
        $s = new ApScene(540, 856, 32);
        $s->rect(0, 0, 540, 856, '#FFFFFF');
        self::rosette($s, 270, 560, 236, self::ROYAL, 0.05, 30, 7, 0.0);

        // Letterhead on white: the real logo (with its ™), the wordmark, the CIN.
        $s->art(18, 14, 156, 96, self::LOGO, 'start');
        $s->text(186, 54, $w1, 'sansB', 31, self::NAVY, 'start', 0.6, 1.0, 336);
        if ($w2 !== '') {
            $s->text(187, 80, $w2, 'caps', 15, self::GOLD_D, 'start', 3.6, 1.0, 336);
        }
        $s->text(187, 104, self::regLine($co), 'mono', 14, self::MUTED, 'start', 0, 1.0, 336);

        // The route band: India · service · Nepal.
        $s->rect(0, 122, 540, 50, self::NAVY);
        $s->rect(0, 172, 540, 3, self::GOLD);
        self::flags($s, 18, 133, 28, 'start', !empty($m['nepalFirst']));
        $s->text(304, 154, mb_strtoupper((string) ($co['service'] ?? 'India & Nepal Travel Service')), 'caps', 15, '#FFFFFF', 'middle', 2.2, 1.0, 380);

        // The portrait plate and the KYC mark.
        $s->rect(166, 194, 208, 250, '#FFFFFF', 22, ['stroke' => self::GOLD, 'sw' => 2.4]);
        self::portrait($s, $m, 176, 204, 188, 230, 16);
        self::kycMark($s, $m, 368, 426, 270, 444);

        // The name sits clear of the KYC mark; a two-line agency name grows downwards.
        $last = $s->textFit(270, 506, (string) $m['name'], 'sansB', 38, self::INK, 'middle', 484);
        $y = 536 + ($last - 506);
        if (!empty($m['contact'])) {
            $s->text(270, $y, (string) $m['contact'], 'sans', 17, self::MUTED, 'middle', 0, 1.0, 470);
            $y += 25;
        }
        $s->textFit(270, $y, mb_strtoupper((string) $m['designation']), 'caps', 16.5, self::GOLD_D, 'middle', 480, 3.6, 1);

        // The registry number: AGENT CODE SHG-0027 / STAFF NO. SHG-S-0005.
        $idNo  = $m['idNo'] !== '' ? (string) $m['idNo'] : 'PENDING';
        $label = self::codeLabel($m);
        $iw = self::measure('monoB', 24, $idNo, 1.2) + self::measure('caps', 14, $label, 1.6) + 60;
        $py = $y + 18;
        $s->rect(270 - $iw / 2, $py, $iw, 46, self::NAVY, 23);
        $s->text(270 - $iw / 2 + 22, $py + 29, $label, 'caps', 14, self::GOLD_L, 'start', 1.6);
        $s->text(270 + $iw / 2 - 22, $py + 32, $idNo, 'monoB', 24, '#FFFFFF', 'end', 1.2);

        // Four facts.
        $rows = [
            ['MOBILE', (string) ($m['callDisplay'] ?: $m['waDisplay'])],
            ['BRANCH', (string) ($m['branch'] !== '' ? $m['branch'] : 'Head Office')],
            ['VALID TILL', $m['validUntil'] !== '' ? date('M Y', (int) strtotime((string) $m['validUntil'])) : '—'],
            [$m['bloodGroup'] !== '' ? 'BLOOD GROUP' : 'MEMBER SINCE', $m['bloodGroup'] !== '' ? (string) $m['bloodGroup'] : ($m['joined'] !== '' ? date('M Y', (int) strtotime((string) $m['joined'])) : '—')],
        ];
        $gy = min(max($py + 82, 664), 712);
        foreach ($rows as $i => [$label, $value]) {
            $x = $i % 2 === 0 ? 46 : 300;
            $ry = $gy + intdiv($i, 2) * 50;
            $s->text($x, $ry, $label, 'caps', 14, self::MUTED, 'start', 1.8);
            $s->text($x, $ry + 23, $value, 'sans', 18.5, self::INK, 'start', 0, 1.0, $i % 2 === 0 ? 240 : 200);
        }

        // Classification band with security micro-text and the website.
        $s->rect(0, 790, 540, 66, self::NAVY);
        $s->rect(0, 790, 540, 2.4, self::GOLD);
        $s->clip(0, 793, 540, 9);
        $s->text(4, 800, str_repeat('SHREEHARIGLOBAL·', 12), 'mono', 5.6, '#FFFFFF', 'start', 0.4, 0.28);
        $s->unclip();
        $class = $m['isAgent'] ? ($m['isOrg'] ? 'AUTHORISED  AGENCY' : 'AUTHORISED  AGENT') : 'OFFICE  STAFF';
        $s->text(270, 826, $class, 'caps', 19, '#FFFFFF', 'middle', 6);
        $s->text(270, 847, 'www.' . self::web($co), 'mono', 14, self::GOLD_L, 'middle', 0.4);
        return $s;
    }

    /** "shreehariglobal.in" — the website without scheme or www. */
    public static function web(array $co): string
    {
        $w = (string) preg_replace('~^(https?://)?(www\.)?~i', '', trim((string) ($co['web'] ?? '')));
        return rtrim($w !== '' ? $w : 'shreehariglobal.in', '/');
    }

    private static function idBack(array $m): ApScene
    {
        $co = $m['company'];
        $s = new ApScene(540, 856, 32);
        $s->rect(0, 0, 540, 856, '#FFFFFF');
        self::rosette($s, 270, 300, 220, self::ROYAL, 0.045, 30, 9, 0.4);

        $s->rect(0, 0, 540, 62, self::NAVY);
        $s->clip(0, 0, 540, 62);
        self::waves($s, 0, 0, 540, 62, '#FFFFFF', 0.06, 6, 12);
        $s->unclip();
        $s->rect(0, 62, 540, 2.4, self::GOLD);
        $s->text(270, 41, (string) ($co['mantra'] ?? 'ॐ नमो नारायणाय'), 'deva', 20, self::GOLD_L, 'middle', 0, 1.0, 480);

        // 13 Nov 2026 (mg15, owner: "ID card ma euta matra scanner aos"): ONE code —
        // is this card real? The WhatsApp numbers are printed, not coded.
        self::qrPlate($s, 36, 84, 240, [self::verifyUrl($m)], self::GOLD);
        $s->text(300, 122, 'SCAN TO VERIFY', 'caps', 17, self::INK, 'start', 1.6, 1.0, 204);
        $s->text(300, 146, preg_replace('#^https?://(www\.)?#', '', appUrl('id.php')) ?? '', 'mono', 14, self::MUTED, 'start', 0, 1.0, 204);
        $own = (string) ($m['waDisplay'] ?: $m['callDisplay']);
        if ($own !== '') {
            self::waGlyph($s, 311, 196, 11);
            $s->text(330, 201, $m['isAgent'] ? 'AGENT WHATSAPP' : 'WHATSAPP', 'caps', 14, self::WA, 'start', 1.2, 1.0, 174);
            $s->text(300, 230, $own, 'sansB', 19, self::INK, 'start', 0.2, 1.0, 204);
        }
        $s->text(300, 278, 'BOOKING', 'caps', 14, self::MUTED, 'start', 1.2);
        $s->text(300, 304, AgentPro::displayPhone(substr(self::chatUrl($m), 14)), 'sansB', 17, self::INK, 'start', 0.2, 1.0, 204);

        $rows = [
            ['HOLDER', (string) $m['name']],
            [self::codeLabel($m), $m['idNo'] !== '' ? (string) $m['idNo'] : 'PENDING'],
            ['ISSUED', $m['cardIssued'] !== '' ? date('d M Y', (int) strtotime((string) $m['cardIssued'])) : '—'],
            ['VALID TILL', $m['validUntil'] !== '' ? date('d M Y', (int) strtotime((string) $m['validUntil'])) : '—'],
        ];
        if ($m['emergencyPhone'] !== '') {
            $rows[] = ['EMERGENCY', trim((string) $m['emergencyName'] . ' ' . AgentPro::displayPhone(AgentPro::intlDigits((string) $m['emergencyPhone'], (string) $m['countryCode'])))];
        }
        $y = 384;
        foreach ($rows as $i => [$label, $value]) {
            $code = $i === 1;
            $s->text(40, $y, $label, 'caps', 14, self::MUTED, 'start', 1.2);
            $s->textFit(184, $y, $value, $code ? 'monoB' : 'sans', $code ? 16 : 16.5, self::INK, 'start', 316, 0, 1);
            $y += 27;
        }

        // The company: CEO & Director, the 24/7 line, the offices.
        $y += 4;
        $s->rect(40, $y - 14, 460, 1.2, self::GOLD, 0, ['op' => 0.7]);
        $y += 10;
        $s->text(40, $y, 'CEO & DIRECTOR', 'caps', 14, self::MUTED, 'start', 1.2);
        $s->textFit(184, $y, (string) ($co['ceo'] ?? ''), 'sansB', 16.5, self::INK, 'start', 316, 0, 1);
        $y += 27;
        $s->text(40, $y, '24 × 7 HELP', 'caps', 14, self::MUTED, 'start', 1.2);
        $s->text(184, $y, (string) ($co['phone247'] ?? ''), 'monoB', 16, self::RED, 'start', 0.3);
        $y += 27;
        $offices = self::offices($co, 3);
        if ($offices !== []) {
            $s->text(40, $y, 'OFFICES', 'caps', 14, self::MUTED, 'start', 1.2);
            foreach ($offices as [$town, $num]) {
                $s->text(184, $y, $town, 'sans', 15.5, self::INK, 'start', 0, 1.0, 120);
                $s->text(500, $y, $num, 'mono', 15, self::INK, 'end', 0.2);
                $y += 23;
            }
        }

        // Return address + signatory.
        $y = max($y + 10, 704);
        $s->text(40, $y, 'If found, please return to', 'sans', 14, self::MUTED);
        // Print minimum is 14 units (~1.3 mm): the address column gives the
        // signatory block 182 units, enough for "AUTHORISED SIGNATORY" and the CEO's name at 14.
        $addr = self::wrap((string) ($co['address'] ?? ''), 'sans', 14, 270, 3);
        foreach ($addr as $i => $ln) {
            $s->text(40, $y + 20 + $i * 18, $ln, 'sans', 14, self::INK);
        }
        $sig = self::signatory($co);
        self::signArt($s, 318, $y - 36, 182, 50);
        $s->rect(318, $y + 16, 182, 1.4, self::INK, 0, ['op' => 0.7]);
        $s->text(409, $y + 34, 'AUTHORISED SIGNATORY', 'caps', 14, self::MUTED, 'middle', 0.3, 1.0, 182);
        $s->text(409, $y + 53, $sig, 'sans', 14, self::INK, 'middle', 0, 1.0, 182);

        $s->rect(0, 790, 540, 66, self::NAVY);
        $s->rect(0, 790, 540, 2.4, self::GOLD);
        $s->text(270, 820, 'WWW.' . mb_strtoupper(self::web($co)), 'caps', 16, '#FFFFFF', 'middle', 3.6);
        $s->text(270, 845, self::regLine($co), 'mono', 14, self::GOLD_L, 'middle', 0.4);
        return $s;
    }

    /** @return array<string, string> */
    /* =================================================================
     *  6 Nov 2026 — two more designs (owner: "2-3 ramro ramro ID card /
     *  visiting card design use gardeu"). Same facts, same QR rules, same
     *  painters; only the look changes. WAVE = the logo's blue + orange in
     *  a modern swoosh; MINIMAL = clean white with a navy spine.
     * ================================================================= */

    /** A round portrait (the photo, else initials on a soft disc). */
    private static function circlePhoto(ApScene $s, array $m, float $cx, float $cy, float $r): void
    {
        $abs = ($m['photo'] !== '' && str_starts_with((string) $m['photo'], 'agents/')) ? UPLOAD_PATH . '/' . $m['photo'] : '';
        if ($abs !== '' && is_file($abs)) {
            $s->image($cx - $r, $cy - $r, 2 * $r, 2 * $r, $abs, $r, 'circle');
            return;
        }
        $s->circle($cx, $cy, $r, '#DCE4F2');
        $ini = '';
        foreach (preg_split('/\s+/u', trim((string) $m['name'])) ?: [] as $part) {
            if ($part !== '' && mb_strlen($ini) < 2) {
                $ini .= mb_strtoupper(mb_substr($part, 0, 1));
            }
        }
        $s->text($cx, $cy + 20, $ini, 'sansB', 58, self::B_BLUE, 'middle', 1);
    }

    /** @return list<array{0:string,1:string}> the four facts every ID front prints */
    private static function idFacts(array $m): array
    {
        return [
            ['MOBILE', (string) ($m['callDisplay'] ?: $m['waDisplay'])],
            ['BRANCH', (string) ($m['branch'] !== '' ? $m['branch'] : 'Head Office')],
            ['VALID TILL', $m['validUntil'] !== '' ? date('M Y', (int) strtotime((string) $m['validUntil'])) : '—'],
            [$m['bloodGroup'] !== '' ? 'BLOOD GROUP' : 'MEMBER SINCE', $m['bloodGroup'] !== '' ? (string) $m['bloodGroup'] : ($m['joined'] !== '' ? date('M Y', (int) strtotime((string) $m['joined'])) : '—')],
        ];
    }

    private static function idClass(array $m): string
    {
        return $m['isAgent'] ? ($m['isOrg'] ? 'AUTHORISED  AGENCY' : 'AUTHORISED  AGENT') : 'OFFICE  STAFF';
    }

    private static function idFrontWave(array $m): ApScene
    {
        $co = $m['company'];
        [$w1, $w2] = self::wordmark($co);
        $s = new ApScene(540, 856, 32);
        $s->rect(0, 0, 540, 856, '#FFFFFF');

        // The header swoosh: navy field, a lighter blue sweep, one orange filament.
        $s->shape([['M', 0, 0], ['L', 540, 0], ['L', 540, 232], ['C', 400, 296, 170, 192, 0, 258], ['Z']], self::B_NAVY);
        $s->shape([['M', 290, 0], ['L', 540, 0], ['L', 540, 160], ['C', 470, 118, 372, 70, 290, 0], ['Z']], self::B_BLUE, 0.75);
        $s->shape([['M', 0, 258], ['C', 170, 192, 400, 296, 540, 232], ['L', 540, 248], ['C', 400, 314, 170, 210, 0, 276], ['Z']], self::B_ORANGE);

        // The logo on its own white pill (its colours stay true), the wordmark beside it.
        $s->rect(20, 20, 178, 86, '#FFFFFF', 16);
        $s->art(28, 26, 162, 74, self::LOGO, 'middle');
        $s->text(214, 52, $w1, 'sansB', 25, '#FFFFFF', 'start', 0.6, 1.0, 306);
        if ($w2 !== '') {
            $s->text(215, 76, $w2, 'caps', 12.5, self::B_ORANGE_L, 'start', 3, 1.0, 306);
        }
        self::flags($s, 215, 88, 18, 'start', !empty($m['nepalFirst']));

        // The portrait: a white ring inside an orange one.
        $cx = 270;
        $cy = 330;
        $R  = 126;   // 12 Nov 2026: bigger photo
        $s->circle($cx, $cy, $R + 15, self::B_ORANGE);
        $s->circle($cx, $cy, $R + 8, '#FFFFFF');
        self::circlePhoto($s, $m, $cx, $cy, $R);
        self::kycMark($s, $m, $cx + 96, $cy + 96, $cx, $cy + $R);

        $last = $s->textFit(270, 516, (string) $m['name'], 'sansB', 36, self::INK, 'middle', 480);
        $y = 544 + ($last - 516);
        $s->textFit(270, $y, mb_strtoupper((string) $m['designation']), 'caps', 15.5, self::B_ORANGE_D, 'middle', 470, 3.4, 1);

        $idNo  = $m['idNo'] !== '' ? (string) $m['idNo'] : 'PENDING';
        $label = self::codeLabel($m);
        $iw = self::measure('monoB', 23, $idNo, 1.2) + self::measure('caps', 13, $label, 1.6) + 56;
        $py = $y + 16;
        $s->rect(270 - $iw / 2, $py, $iw, 44, self::B_NAVY, 22);
        $s->text(270 - $iw / 2 + 20, $py + 28, $label, 'caps', 13, self::B_ORANGE_L, 'start', 1.6);
        $s->text(270 + $iw / 2 - 20, $py + 31, $idNo, 'monoB', 23, '#FFFFFF', 'end', 1.2);

        $gy = min(max($py + 80, 664), 700);
        foreach (self::idFacts($m) as $i => [$lab, $val]) {
            $x  = $i % 2 === 0 ? 50 : 300;
            $ry = $gy + intdiv($i, 2) * 50;
            $s->rect($x - 14, $ry - 13, 4.5, 40, self::B_ORANGE, 2);
            $s->text($x, $ry, $lab, 'caps', 13, self::MUTED, 'start', 1.6);
            $s->text($x, $ry + 22, $val, 'sansB', 17, self::INK, 'start', 0, 1.0, $i % 2 === 0 ? 232 : 206);
        }

        $s->shape([['M', 0, 796], ['C', 180, 774, 360, 808, 540, 782], ['L', 540, 856], ['L', 0, 856], ['Z']], self::B_NAVY);
        $s->shape([['M', 0, 790], ['C', 180, 768, 360, 802, 540, 776], ['L', 540, 782], ['C', 360, 808, 180, 774, 0, 796], ['Z']], self::B_ORANGE);
        $s->text(270, 826, self::idClass($m), 'caps', 17, '#FFFFFF', 'middle', 5);
        $s->text(270, 846, 'www.' . self::web($co), 'mono', 13, self::B_ORANGE_L, 'middle', 0.4);
        return $s;
    }

    private static function idFrontMinimal(array $m): ApScene
    {
        $co = $m['company'];
        [$w1, $w2] = self::wordmark($co);
        $s = new ApScene(540, 856, 32);
        $s->rect(0, 0, 540, 856, '#FFFFFF');
        $s->rect(0, 0, 22, 856, self::B_NAVY);
        $s->rect(22, 0, 5, 856, self::B_ORANGE);

        $s->art(160, 22, 246, 112, self::LOGO, 'middle');
        $s->text(283, 160, $w1, 'sansB', 25, self::B_NAVY, 'middle', 0.6, 1.0, 470);
        if ($w2 !== '') {
            $s->text(283, 182, $w2, 'caps', 12.5, self::B_ORANGE_D, 'middle', 3, 1.0, 470);
        }

        // 12 Nov 2026: bigger photo
        $s->rect(157, 198, 252, 292, '#FFFFFF', 28, ['stroke' => self::B_ORANGE, 'sw' => 3]);
        self::portrait($s, $m, 165, 206, 236, 276, 21);
        self::kycMark($s, $m, 400, 474, 283, 490);

        $last = $s->textFit(283, 546, (string) $m['name'], 'sansB', 36, self::INK, 'middle', 470);
        $y = 574 + ($last - 546);
        $s->textFit(283, $y, mb_strtoupper((string) $m['designation']), 'caps', 15.5, self::B_BLUE, 'middle', 460, 3.4, 1);

        $idNo  = $m['idNo'] !== '' ? (string) $m['idNo'] : 'PENDING';
        $label = self::codeLabel($m);
        $py = $y + 34;
        $s->text(283, $py, $label, 'caps', 12.5, self::MUTED, 'middle', 2);
        $s->text(283, $py + 30, $idNo, 'monoB', 26, self::B_NAVY, 'middle', 1.4);
        $s->rect(283 - 40, $py + 40, 80, 4, self::B_ORANGE, 2);

        $gy = min(max($py + 78, 700), 716);
        foreach (self::idFacts($m) as $i => [$lab, $val]) {
            $x  = $i % 2 === 0 ? 56 : 300;
            $ry = $gy + intdiv($i, 2) * 46;
            $s->text($x, $ry, $lab, 'caps', 12.5, self::MUTED, 'start', 1.6);
            $s->text($x, $ry + 21, $val, 'sansB', 16.5, self::INK, 'start', 0, 1.0, $i % 2 === 0 ? 228 : 210);
        }
        $s->rect(56, 806, 456, 1.6, '#D3DBEA');
        $s->text(56, 834, self::idClass($m), 'caps', 15, self::B_ORANGE_D, 'start', 3.4, 1.0, 280);
        $s->text(512, 834, 'www.' . self::web($co), 'mono', 12.5, self::B_NAVY, 'end', 0.3, 1.0, 200);
        return $s;
    }

    /* =================================================================
     *  19 Nov 2026 (CD-1, NP-4) — three designs, a BIG photo on top
     *
     *  Owner: "ID card ma thulo photo mathi; 3 ota design; visiting card ma
     *  pani photo; pachhadi QR website ko; Nepal ko agent lai Nepal pahila".
     *    royal    = Royal Gold — his own Canva agent card made premium: navy
     *               field with a gold guilloche, big round photo in a gold ring,
     *               flags, a 2 × 2 fact grid, navy foot with the website.
     *    modern   = Modern Blue — blue → purple wave head, the role word big,
     *               a large rounded-square photo in a white frame with a glow.
     *    heritage = Nepal-India Heritage — saffron + crimson, a faint mandala,
     *               Nepali + English labels.
     *  Every face prints only what is known: an empty field is left out, never
     *  filled with a placeholder. Set in Poppins; Nepali in Noto Sans Devanagari.
     * ================================================================= */

    /** The Nepali words the designs print beside their English (Nepali label · Roman value). */
    public const NE = [
        'mobile'    => 'मोबाइल',
        'branch'    => 'शाखा',
        'valid'     => 'मान्य मिति',
        'blood'     => 'रक्त समूह',
        'emergency' => 'आपतकालीन',
        'office'    => 'कार्यालय',
        'verify'    => 'स्क्यान गरेर कार्ड जाँच्नुहोस्',
        'terms'     => 'यो परिचयपत्र कम्पनीको हो, अरूलाई दिन मिल्दैन। भेटिएमा कार्यालयमा फोन गर्नुहोस्।',
        'sign'      => 'अधिकृत हस्ताक्षर',
        'agent'     => 'अधिकृत एजेन्ट',
        'agency'    => 'अधिकृत एजेन्सी',
        'staff'     => 'कर्मचारी',
        'npBranch'  => 'नेपाल शाखा',
    ];

    /** @return array<string, string> the colours of one design */
    private static function pal(string $v): array
    {
        return match ($v) {
            'modern' => ['dark' => '#0A63C9', 'dark2' => '#5B3FD6', 'accent' => '#5B3FD6', 'accentL' => '#D6CCFF', 'accentD' => '#3A2BA8',
                         'hot' => '#19A0E6', 'hotL' => '#BFE6FF', 'ink' => '#13205A', 'muted' => '#5D6680', 'soft' => '#ECEEFF',
                         'paper' => '#FFFFFF', 'line' => '#DDE2F5'],
            'heritage' => ['dark' => '#C0262D', 'dark2' => '#8E1520', 'accent' => '#F28C28', 'accentL' => '#FFD9A6', 'accentD' => '#B4560C',
                           'hot' => '#F28C28', 'hotL' => '#FFD9A6', 'ink' => '#3B1410', 'muted' => '#7A5A4E', 'soft' => '#FDEBD8',
                           'paper' => '#FFF9F1', 'line' => '#F1D9C2'],
            default => ['dark' => '#0B2457', 'dark2' => '#17377E', 'accent' => '#D4A841', 'accentL' => '#F0D78C', 'accentD' => '#9C7A22',
                        'hot' => '#F07A1E', 'hotL' => '#FFB36B', 'ink' => '#0B2457', 'muted' => '#5D6680', 'soft' => '#EEF1F8',
                        'paper' => '#FFFFFF', 'line' => '#DCE1EC'],
        };
    }

    /**
     * The wordmark for the new designs: "S Hari Global Private Limited" →
     * ['S HARI GLOBAL', 'PRIVATE LIMITED']; "Shree Hari Global Pvt Ltd Nepal" →
     * ['SHREE HARI GLOBAL', 'PVT LTD · NEPAL'].
     *
     * @return array{0: string, 1: string}
     */
    public static function proWordmark(array $co): array
    {
        $legal = trim((string) preg_replace('/\s+/u', ' ', (string) ($co['legal'] ?? '')));
        if (preg_match('/^(.+?)[\s,]+(private\s+limited|pvt\.?\s*ltd\.?)[\s,]+(nepal|india)$/iu', $legal, $mm) === 1) {
            $tail = preg_match('/^p(rivate)/iu', $mm[2]) === 1 ? 'PRIVATE LIMITED' : 'PVT LTD';
            return [mb_strtoupper(trim($mm[1])), $tail . ' · ' . mb_strtoupper($mm[3])];
        }
        [$a, $b] = self::wordmark($co);
        return [$a, trim((string) preg_replace('/\s{2,}/', ' ', $b))];
    }

    /** "नेपालगञ्ज/Rupaidiha → Surat" for a Nepal member, "Surat → Rupaidiha / Nepalgunj" otherwise. */
    public static function routeLine(array $m): string
    {
        return !empty($m['nepalFirst'])
            ? trim(Settings::getString('ap_card_route_np', 'नेपालगञ्ज/Rupaidiha → Surat'))
            : trim(Settings::getString('ap_card_route_in', 'Surat → Rupaidiha / Nepalgunj'));
    }

    /** The big word on the Modern Blue head: AGENT / STAFF / DRIVER, or एजेन्ट on a Nepal-first card. */
    public static function roleWord(array $m): string
    {
        $np = !empty($m['nepalFirst']);
        if (!empty($m['isAgent'])) {
            return !empty($m['isOrg']) ? ($np ? 'एजेन्सी' : 'AGENCY') : ($np ? 'एजेन्ट' : 'AGENT');
        }
        return match ((string) ($m['crewRole'] ?? '')) {
            'driver'    => $np ? 'चालक' : 'DRIVER',
            'conductor' => $np ? 'सहचालक' : 'CREW',
            default     => $np ? 'कर्मचारी' : 'STAFF',
        };
    }

    /** The line under the name: AUTHORISED AGENT, or the staff member's designation. */
    public static function classLine(array $m): string
    {
        if (!empty($m['isAgent'])) {
            return !empty($m['isOrg']) ? 'AUTHORISED AGENCY' : 'AUTHORISED AGENT';
        }
        $d = trim((string) ($m['designation'] ?? ''));
        return mb_strtoupper($d !== '' ? $d : 'Office Staff');
    }

    public static function classLineNe(array $m): string
    {
        return !empty($m['isAgent']) ? (!empty($m['isOrg']) ? self::NE['agency'] : self::NE['agent']) : self::NE['staff'];
    }

    /**
     * The facts an ID front prints — only those that are known.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string}> [icon, LABEL, नेपाली, value]
     */
    public static function proFacts(array $m): array
    {
        $out   = [];
        $phone = (string) (($m['callDisplay'] ?? '') !== '' ? $m['callDisplay'] : ($m['waDisplay'] ?? ''));
        if ($phone !== '') {
            $out[] = ['phone', 'MOBILE', self::NE['mobile'], $phone];
        }
        $branch = trim((string) ($m['branch'] ?? ''));
        if ($branch !== '') {
            $out[] = ['pin', 'BRANCH', self::NE['branch'], $branch];
        }
        $valid = (string) ($m['validUntil'] ?? '');
        if ($valid !== '' && strtotime($valid) !== false) {
            $out[] = ['cal', 'VALID TILL', self::NE['valid'], date('d M Y', (int) strtotime($valid))];
        }
        $blood = trim((string) ($m['bloodGroup'] ?? ''));
        if ($blood !== '') {
            $out[] = ['drop', 'BLOOD GROUP', self::NE['blood'], $blood];
        }
        return $out;
    }

    /**
     * The office numbers a card prints: the company's own line(s), then the
     * other side's help line. Nepal-first: the Nepal numbers, then India.
     *
     * @return list<array{0: string, 1: string}> [LABEL, number]
     */
    public static function proPhones(array $m): array
    {
        $co   = (array) $m['company'];
        $out  = [];
        $seen = [];
        $add  = static function (string $label, string $phone) use (&$out, &$seen): void {
            $phone = trim($phone);
            $key   = substr(preg_replace('/\D/', '', $phone) ?? '', -10);
            if (strlen($key) < 8 || isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $out[] = [$label, $phone];
        };
        $bi = self::bilingual();
        $l  = static fn(string $ne, string $en): string => $bi ? $ne . ' · ' . $en : $en;
        if (($co['entity'] ?? 'IN') === 'NP') {
            $add($l('नेपाल कार्यालय', 'NEPAL OFFICE'), (string) ($co['phone'] ?? ''));
            $add($l('नेपाल २४×७', 'NEPAL 24×7'), (string) ($co['phone247'] ?? ''));
            $other = $co['otherHelp'] ?? null;
            $add($l('भारत कार्यालय', 'INDIA OFFICE'), is_array($other) ? (string) ($other['phone'] ?? '') : Settings::officePhone());
        } else {
            $add($l(self::NE['office'], 'OFFICE'), (string) ($co['phone'] ?? ''));
            $add($l('२४×७ सहायता', '24 × 7 HELP'), (string) ($co['phone247'] ?? ''));
        }
        return $out;
    }

    /**
     * The name under "Authorised signatory": ap_card_signature_np on a Nepal-company
     * card when the office has set it, else ap_card_signature, else the company's CEO
     * (a Nepal card inherits the India CEO until a Nepal signatory is typed in).
     */
    public static function signatory(array $co): string
    {
        if (($co['entity'] ?? 'IN') === 'NP') {
            $np = trim(Settings::getString('ap_card_signature_np', ''));
            if ($np !== '') {
                return $np;
            }
        }
        return trim(Settings::getString('ap_card_signature', '')) ?: (string) ($co['ceo'] ?? $co['operator'] ?? '');
    }

    /** 5 Dec 2026 (sig1): the director's signature file (CoSign), relative to the web root; '' = none. */
    public static function signRel(): string
    {
        require_once __DIR__ . '/cosign.php';
        return CoSign::rel();
    }

    /** Draws the signature inside the box (above a signature line); false when there is none. */
    public static function signArt(ApScene $s, float $x, float $y, float $w, float $h, string $align = 'middle'): bool
    {
        $rel = self::signRel();
        if ($rel === '') {
            return false;
        }
        $s->art($x, $y, $w, $h, $rel, $align);
        return true;
    }

    /** "Director" (Settings 'ap_card_signatory_title'), printed after the signatory's name. */
    public static function signTitle(): string
    {
        require_once __DIR__ . '/cosign.php';
        return CoSign::title();
    }

    /** Nepali + English labels on every new design (owner rule), unless ap_card_bilingual=0. */
    public static function bilingual(): bool
    {
        return Settings::getBool('ap_card_bilingual', true);
    }

    /** A small round icon: phone, pin, cal, drop, web, home. */
    public static function icon(ApScene $s, string $kind, float $cx, float $cy, float $r, string $bg, string $fg): void
    {
        $s->circle($cx, $cy, $r, $bg);
        switch ($kind) {
            case 'phone':                                   // a handset (mobile)
                $s->rect($cx - $r * 0.3, $cy - $r * 0.52, $r * 0.6, $r * 1.04, $fg, $r * 0.14);
                $s->rect($cx - $r * 0.2, $cy - $r * 0.38, $r * 0.4, $r * 0.62, $bg, $r * 0.04);
                $s->circle($cx, $cy + $r * 0.36, $r * 0.07, $bg);
                break;
            case 'pin':
                $s->shape([['M', $cx, $cy + $r * 0.6], ['C', $cx - $r * 0.18, $cy + $r * 0.3, $cx - $r * 0.44, $cy + $r * 0.06, $cx - $r * 0.44, $cy - $r * 0.16],
                           ['C', $cx - $r * 0.44, $cy - $r * 0.44, $cx - $r * 0.24, $cy - $r * 0.6, $cx, $cy - $r * 0.6],
                           ['C', $cx + $r * 0.24, $cy - $r * 0.6, $cx + $r * 0.44, $cy - $r * 0.44, $cx + $r * 0.44, $cy - $r * 0.16],
                           ['C', $cx + $r * 0.44, $cy + $r * 0.06, $cx + $r * 0.18, $cy + $r * 0.3, $cx, $cy + $r * 0.6], ['Z']], $fg);
                $s->circle($cx, $cy - $r * 0.17, $r * 0.16, $bg);
                break;
            case 'cal':
                $s->rect($cx - $r * 0.48, $cy - $r * 0.4, $r * 0.96, $r * 0.86, $fg, $r * 0.12);
                $s->rect($cx - $r * 0.36, $cy - $r * 0.1, $r * 0.72, $r * 0.44, $bg, $r * 0.04);
                $s->rect($cx - $r * 0.3, $cy - $r * 0.56, $r * 0.12, $r * 0.28, $fg, $r * 0.05);
                $s->rect($cx + $r * 0.18, $cy - $r * 0.56, $r * 0.12, $r * 0.28, $fg, $r * 0.05);
                break;
            case 'drop':
                $s->shape([['M', $cx, $cy - $r * 0.62], ['C', $cx + $r * 0.16, $cy - $r * 0.36, $cx + $r * 0.44, $cy - $r * 0.08, $cx + $r * 0.44, $cy + $r * 0.18],
                           ['C', $cx + $r * 0.44, $cy + $r * 0.44, $cx + $r * 0.24, $cy + $r * 0.6, $cx, $cy + $r * 0.6],
                           ['C', $cx - $r * 0.24, $cy + $r * 0.6, $cx - $r * 0.44, $cy + $r * 0.44, $cx - $r * 0.44, $cy + $r * 0.18],
                           ['C', $cx - $r * 0.44, $cy - $r * 0.08, $cx - $r * 0.16, $cy - $r * 0.36, $cx, $cy - $r * 0.62], ['Z']], $fg);
                break;
            case 'web':
                $s->ring($cx, $cy, $r * 0.48, $r * 0.1, $fg);
                $pts = [];
                for ($i = 0; $i <= 24; $i++) {
                    $t = $i / 24 * 2 * M_PI;
                    $pts[] = [$cx + $r * 0.2 * cos($t), $cy + $r * 0.48 * sin($t)];
                }
                $s->line($pts, $fg, $r * 0.09);
                $s->line([[$cx - $r * 0.48, $cy], [$cx + $r * 0.48, $cy]], $fg, $r * 0.09);
                break;
            case 'home':
                $s->shape([['M', $cx, $cy - $r * 0.55], ['L', $cx + $r * 0.55, $cy - $r * 0.05], ['L', $cx - $r * 0.55, $cy - $r * 0.05], ['Z']], $fg);
                $s->rect($cx - $r * 0.38, $cy - $r * 0.1, $r * 0.76, $r * 0.58, $fg, $r * 0.04);
                $s->rect($cx - $r * 0.1, $cy + $r * 0.12, $r * 0.2, $r * 0.36, $bg);
                break;
        }
    }

    /** The photo for the new designs, cut to the box; initials on a soft plate when there is none. */
    private static function proPhoto(ApScene $s, array $m, float $x, float $y, float $w, float $h, float $r, string $shape, array $p): void
    {
        $abs = self::photoAbs($m);
        if ($abs !== '') {
            $s->image($x, $y, $w, $h, $abs, $r, $shape);
            return;
        }
        // No photo yet: the member's initials (never a stock face).
        if ($shape === 'circle') {
            $s->circle($x + $w / 2, $y + $h / 2, $w / 2, $p['soft']);
        } else {
            $s->rect($x, $y, $w, $h, $p['soft'], $r);
        }
        $ini = '';
        foreach (preg_split('/\s+/u', trim((string) ($m['name'] ?? ''))) ?: [] as $part) {
            if ($part !== '' && mb_strlen($ini) < 2) {
                $ini .= mb_strtoupper(mb_substr($part, 0, 1));
            }
        }
        $sz = min($w, $h) * 0.36;
        $s->text($x + $w / 2, $y + $h / 2 + $sz * 0.36, $ini, 'popB', $sz, $p['dark'], 'middle', 1, 0.85);
    }

    /** The code pill: AGENT CODE  SHG-0027, centred on $cx. Returns its bottom. */
    private static function proCode(ApScene $s, array $m, float $cx, float $y, array $p, string $style): float
    {
        $idNo  = (string) (($m['idNo'] ?? '') !== '' ? $m['idNo'] : 'PENDING');
        $label = self::codeLabel($m);
        $lw = self::measure('popM', 12.5, $label, 1.6);
        $cw = self::measure('monoB', 22, $idNo, 1);
        $w  = min(480, $lw + $cw + 62);
        $x  = $cx - $w / 2;
        $h  = 46;
        if ($style === 'modern') {
            $s->grad($x, $y, $w, $h, $p['dark'], $p['dark2'], 'h', $h / 2);
            $lab = '#FFFFFF';
            $val = '#FFFFFF';
        } elseif ($style === 'heritage') {
            $s->rect($x, $y, $w, $h, '#FFFFFF', $h / 2, ['stroke' => $p['dark'], 'sw' => 2.4]);
            $lab = $p['dark'];
            $val = $p['ink'];
        } else {
            $s->rect($x, $y, $w, $h, $p['dark'], $h / 2);
            $s->rect($x + 3, $y + 3, $w - 6, $h - 6, $p['dark'], ($h - 6) / 2, ['stroke' => $p['accent'], 'sw' => 1.2]);
            $lab = $p['accentL'];
            $val = '#FFFFFF';
        }
        $s->text($x + 24, $y + 28, $label, 'popM', 12.5, $lab, 'start', 1.6, $style === 'modern' ? 0.85 : 1.0);
        $s->text($x + $w - 24, $y + 31, $idNo, 'monoB', 22, $val, 'end', 1, 1.0, $w - $lw - 60);
        return $y + $h;
    }

    /** The fact grid (2 columns; 1 when there is a single fact). Returns the bottom. */
    private static function proFactGrid(ApScene $s, array $m, float $y, float $yMax, array $p, string $style): float
    {
        $facts = self::proFacts($m);
        $n = count($facts);
        if ($n === 0) {
            return $y;
        }
        $rows = (int) ceil($n / 2);
        $rh   = min(60, max(52, ($yMax - $y) / $rows));
        // Owner rule: printed labels are "Nepali label · Roman value" — every design
        // (ap_card_bilingual=0 puts Royal / Modern back on English-only labels).
        $bi   = $style === 'heritage' || self::bilingual();
        foreach ($facts as $i => [$ic, $en, $ne, $val]) {
            $col = $n === 1 ? 0 : $i % 2;
            $x   = $n === 1 ? 150 : ($col === 0 ? 34 : 284);
            $cw  = $n === 1 ? 300 : 230;
            $ry  = $y + intdiv($i, 2) * $rh;
            $bg  = $style === 'modern' ? $p['soft'] : $p['dark'];
            $fg  = $style === 'modern' ? $p['dark2'] : '#FFFFFF';
            self::icon($s, $ic, $x + 19, $ry + 19, 19, $bg, $fg);
            if ($bi) {
                $s->mixed($x + 48, $ry + 12, $ne . ' · ' . $en, 'popM', 12, $p['muted'], 'start', $cw - 50, 0.8);
            } else {
                $s->text($x + 48, $ry + 12, $en, 'popM', 12, $p['muted'], 'start', 1.4, 1.0, $cw - 50);
            }
            if (self::measure('popS', 17, $val) * 0.85 > $cw - 50) {
                // A long branch name: two lines, not one tiny one.
                foreach (self::wrap($val, 'popS', 14, $cw - 50, 2) as $j => $ln) {
                    $s->text($x + 48, $ry + 31 + $j * 17, $ln, 'popS', 14, $p['ink'], 'start', 0, 1.0, $cw - 50);
                }
            } else {
                $s->text($x + 48, $ry + 35, $val, 'popS', 17, $p['ink'], 'start', 0, 1.0, $cw - 50);
            }
        }
        return $y + $rows * $rh;
    }

    /** Name, class line and code pill, centred. Returns the bottom of the pill. */
    private static function proWho(ApScene $s, array $m, float $y, array $p, string $style): float
    {
        $name = trim((string) ($m['name'] ?? ''));
        $last = $s->textFit(270, $y, $style === 'modern' ? mb_strtoupper($name) : $name, 'popB', $style === 'modern' ? 31 : 33, $p['ink'], 'middle', 476, $style === 'modern' ? 0.6 : 0);
        $y = $last + 30;
        if (!empty($m['contact'])) {
            $s->text(270, $y - 4, (string) $m['contact'], 'pop', 15, $p['muted'], 'middle', 0, 1.0, 460);
            $y += 22;
        }
        if ($style === 'heritage') {
            $s->mixed(270, $y, self::classLineNe($m) . ' · ' . self::classLine($m), 'popS', 15, $p['dark'], 'middle', 470, 1.6);
        } else {
            $s->text(270, $y, self::classLine($m), 'popS', 15, $style === 'modern' ? $p['muted'] : $p['hot'], 'middle', 3, 1.0, 470);
        }
        return self::proCode($s, $m, 270, $y + 16, $p, $style);
    }

    /**
     * Name, class line, code pill and facts, centred in the band [$top, $bottom]:
     * measured on a scratch scene first, so a card with fewer facts or a one-line
     * name does not leave a hole above the foot.
     */
    private static function proBody(ApScene $s, array $m, array $p, string $v, float $top, float $bottom): void
    {
        $gap = 30;
        $draw = static function (ApScene $t, float $y) use ($m, $p, $v, $gap, $bottom): float {
            $b = self::proWho($t, $m, $y, $p, $v);
            return self::proFactGrid($t, $m, $b + $gap, $bottom, $p, $v);
        };
        // Baseline of the name below the band's top; a two-line name starts higher, so it gets more room.
        $first = self::proNameTwoLines($m, $v) ? 54.0 : 40.0;
        $h = $draw(new ApScene(540, 856), $top + $first) - $top;
        $off = max(0.0, min(70.0, ($bottom - $top - $h) / 2));
        $draw($s, $top + $first + $off);
    }

    /** Will proWho() set the name on two lines? (textFit keeps one line down to 78 % of the size.) */
    private static function proNameTwoLines(array $m, string $v): bool
    {
        $name = trim((string) ($m['name'] ?? ''));
        return $v === 'modern'
            ? self::measure('popB', 31, mb_strtoupper($name), 0.6) > 476 / 0.78
            : self::measure('popB', 33, $name) > 476 / 0.78;
    }

    /** 0..3: how much more than one line of name the body must hold (the photo gives way a little). */
    private static function proCrowd(array $m, string $v): int
    {
        $n = self::proNameTwoLines($m, $v) ? 1 : 0;
        $n += !empty($m['contact']) ? 1 : 0;
        $n += count(self::proFacts($m)) > 2 && $n > 0 ? 1 : 0;
        return $n;
    }

    /** One of the three new ID fronts. */
    private static function idFrontPro(array $m, string $v): ApScene
    {
        $p  = self::pal($v);
        $co = (array) $m['company'];
        $nf = !empty($m['nepalFirst']);
        [$w1, $w2] = self::proWordmark($co);
        $s = new ApScene(540, 856, 32);
        $s->rect(0, 0, 540, 856, $p['paper']);

        if ($v === 'modern') {
            // Head: blue → purple, two soft discs, a white wave. The role word, big.
            $s->grad(0, 0, 540, 340, $p['dark'], $p['dark2'], 'h');
            $s->circle(476, 30, 124, '#FFFFFF', 0.07);
            $s->circle(40, 250, 90, '#FFFFFF', 0.05);
            $s->shape([['M', 0, 236], ['C', 150, 190, 330, 296, 540, 228], ['L', 540, 246], ['C', 330, 314, 150, 208, 0, 254], ['Z']], '#FFFFFF', 0.28);
            $s->shape([['M', 0, 254], ['C', 150, 208, 330, 314, 540, 246], ['L', 540, 344], ['L', 0, 344], ['Z']], $p['paper']);
            $s->rect(24, 24, 118, 64, '#FFFFFF', 14);
            $s->art(30, 28, 106, 56, self::LOGO);
            $s->text(156, 50, $w1, 'popB', 21, '#FFFFFF', 'start', 0.5, 1.0, 360);
            if ($w2 !== '') {
                $s->text(157, 69, $w2, 'popM', 10.5, '#FFFFFF', 'start', 2.4, 0.85, 360);
            }
            self::flags($s, 157, 77, 18, 'start', $nf, true);
            $s->text(270, 170, self::roleWord($m), 'popB', 64, '#FFFFFF', 'middle', 7, 1.0, 470);

            // The photo: a large rounded square, white frame, a soft glow.
            $cr = self::proCrowd($m, $v);
            [$px, $py, $pw, $ph] = [126 + 14 * $cr, 196, 288 - 28 * $cr, 288 - 28 * $cr];
            for ($i = 6; $i >= 1; $i--) {
                $s->rect($px - 10 - $i * 4, $py - 10 - $i * 4 + 6, $pw + 20 + $i * 8, $ph + 20 + $i * 8, $p['dark2'], 40 + $i * 4, ['op' => 0.035]);
            }
            $s->rect($px - 10, $py - 10, $pw + 20, $ph + 20, '#FFFFFF', 40);
            self::proPhoto($s, $m, $px, $py, $pw, $ph, 32, 'round', $p);
            self::kycMark($s, $m, $px + $pw - 6, $py + $ph - 6, 270, $py + $ph);

            // Foot: the same gradient under a white wave.
            $s->grad(0, 796, 540, 60, $p['dark'], $p['dark2'], 'h');
            $s->shape([['M', 0, 790], ['L', 540, 790], ['L', 540, 800], ['C', 380, 830, 170, 786, 0, 818], ['Z']], $p['paper']);
            self::proBody($s, $m, $p, $v, $py + $ph + 12, $nf ? 752 : 782);
            $s->text(270, 844, 'www.' . self::web($co), 'popM', 14.5, '#FFFFFF', 'middle', 1.2, 1.0, 480);
            if ($nf) {
                $s->mixed(270, 774, self::routeLine($m), 'popM', 13, $p['muted'], 'middle', 470);
            }
            return $s;
        }

        if ($v === 'heritage') {
            // A faint mandala behind the photo; crimson head, saffron filament.
            self::rosette($s, 270, 318, 238, $p['accent'], 0.13, 26, 8, 0.0);
            self::rosette($s, 270, 318, 162, $p['dark'], 0.07, 18, 6, 0.4);
            $s->grad(0, 0, 540, 176, $p['dark'], $p['dark2'], 'v');
            $s->shape([['M', 0, 132], ['C', 180, 172, 360, 172, 540, 132], ['L', 540, 140], ['C', 360, 180, 180, 180, 0, 140], ['Z']], $p['accent']);
            $s->shape([['M', 0, 140], ['C', 180, 180, 360, 180, 540, 140], ['L', 540, 182], ['L', 0, 182], ['Z']], $p['paper']);
            $s->rect(24, 20, 118, 64, '#FFFFFF', 14);
            $s->art(30, 24, 106, 56, self::LOGO);
            $ne = trim((string) ($co['legalNe'] ?? ''));
            $ty = 46;
            if ($ne !== '') {
                $s->text(156, $ty, $ne, 'deva', 16, $p['accentL'], 'start', 0, 1.0, 300);
                $ty += 26;
            }
            $s->text(156, $ty, $w1, 'popB', 21, '#FFFFFF', 'start', 0.5, 1.0, 360);
            if ($w2 !== '') {
                $s->text(157, $ty + 19, $w2, 'popM', 10.5, $p['accentL'], 'start', 2.4, 1.0, 360);
            }
            self::flags($s, 514, 24, 22, 'end', $nf, true);

            $cr = self::proCrowd($m, $v);
            [$px, $py, $pw, $ph] = [136 + 12 * $cr, 156, 268 - 24 * $cr, 306 - 28 * $cr];
            $s->rect($px - 11, $py - 11, $pw + 22, $ph + 22, $p['accent'], 44);
            $s->rect($px - 6, $py - 6, $pw + 12, $ph + 12, '#FFFFFF', 39);
            self::proPhoto($s, $m, $px, $py, $pw, $ph, 34, 'round', $p);
            self::kycMark($s, $m, $px + $pw - 4, $py + $ph - 4, 270, $py + $ph + 4);

            $s->grad(0, 800, 540, 56, $p['dark'], $p['dark2'], 'h');
            $s->rect(0, 800, 540, 3, $p['accent']);
            self::proBody($s, $m, $p, $v, $py + $ph + 14, 788);
            $s->text(270, 824, 'www.' . self::web($co), 'popM', 14, '#FFFFFF', 'middle', 1.2, 1.0, 480);
            $s->mixed(270, 846, self::routeLine($m), 'popM', 12.5, $p['accentL'], 'middle', 470);
            return $s;
        }

        // ---- royal ----
        $s->grad(0, 0, 540, 372, $p['dark'], $p['dark2'], 'v');
        self::rosette($s, 270, 286, 252, $p['accent'], 0.09, 26, 7, 0.2, [0, 0, 540, 372]);
        $s->shape([['M', 318, 0], ['L', 392, 0], ['L', 152, 372], ['L', 78, 372], ['Z']], '#FFFFFF', 0.035);
        $s->shape([['M', 0, 306], ['C', 150, 362, 390, 362, 540, 306], ['L', 540, 315], ['C', 390, 371, 150, 371, 0, 315], ['Z']], $p['accent']);
        $s->shape([['M', 0, 315], ['C', 150, 371, 390, 371, 540, 315], ['L', 540, 380], ['L', 0, 380], ['Z']], $p['paper']);
        $s->rect(26, 26, 124, 70, '#FFFFFF', 14);
        $s->art(32, 30, 112, 62, self::LOGO);
        $s->text(166, 56, $w1, 'popB', 26, '#FFFFFF', 'start', 0.6, 1.0, 348);
        if ($w2 !== '') {
            $s->text(167, 77, $w2, 'popM', 12, $p['accentL'], 'start', 2.6, 1.0, 348);
        }
        self::flags($s, 167, 88, 20, 'start', $nf, true);

        $cx = 270;
        $cy = 268;
        $R  = 136 - 6 * self::proCrowd($m, $v);
        $s->circle($cx, $cy + 5, $R + 22, '#000000', 0.10);
        $s->circle($cx, $cy, $R + 17, $p['accentD']);
        $s->circle($cx, $cy, $R + 14.5, $p['accent']);
        $s->circle($cx, $cy, $R + 8, $p['hot']);
        $s->circle($cx, $cy, $R + 4, '#FFFFFF');
        self::proPhoto($s, $m, $cx - $R, $cy - $R, 2 * $R, 2 * $R, $R, 'circle', $p);
        self::kycMark($s, $m, $cx + 100, $cy + 100, $cx, $cy + $R + 6);

        $s->rect(0, 802, 540, 54, $p['dark']);
        $s->rect(0, 802, 540, 3, $p['accent']);
        self::proBody($s, $m, $p, $v, $cy + $R + 18, 792);
        if ($nf) {
            $s->text(270, 825, 'www.' . self::web($co), 'popM', 14, '#FFFFFF', 'middle', 1.2, 1.0, 480);
            $s->mixed(270, 846, self::routeLine($m), 'popM', 12.5, $p['accentL'], 'middle', 470);
        } else {
            $s->text(270, 836, 'www.' . self::web($co), 'popM', 15, '#FFFFFF', 'middle', 1.4, 1.0, 480);
        }
        return $s;
    }

    /** The back of the three new ID cards: one verify QR, the facts, the office, terms, signature. */
    private static function idBackPro(array $m, string $v): ApScene
    {
        $p  = self::pal($v);
        $co = (array) $m['company'];
        [$w1, $w2] = self::proWordmark($co);
        $s = new ApScene(540, 856, 32);
        $s->rect(0, 0, 540, 856, $p['paper']);
        if ($v === 'heritage') {
            self::rosette($s, 270, 250, 200, $p['accent'], 0.08, 22, 8, 0.0);
        }

        // Head band: logo, company, its registration number.
        if ($v === 'royal') {
            $s->rect(0, 0, 540, 116, $p['dark']);
            $s->rect(0, 116, 540, 3, $p['accent']);
        } else {
            $s->grad(0, 0, 540, 116, $p['dark'], $p['dark2'], $v === 'modern' ? 'h' : 'v');
            $s->rect(0, 116, 540, 3, $v === 'heritage' ? $p['accent'] : $p['hot']);
        }
        $s->rect(24, 24, 116, 66, '#FFFFFF', 14);
        $s->art(30, 28, 104, 58, self::LOGO);
        $s->text(154, 50, $w1, 'popB', 21, '#FFFFFF', 'start', 0.5, 1.0, 362);
        if ($w2 !== '') {
            $s->text(155, 69, $w2, 'popM', 10.5, $v === 'modern' ? '#FFFFFF' : $p['accentL'], 'start', 2.4, 1.0, 362);
        }
        $reg = self::regLine($co);
        if ($reg !== '') {
            $s->text(155, 92, $reg, 'mono', 12.5, '#FFFFFF', 'start', 0.2, 0.85, 362);
        }

        // ONE code: is this card real? (the verify page, as on every card since mg15)
        $q = 226;
        self::qrPlate($s, 270 - $q / 2, 140, $q, [self::verifyUrl($m)], $v === 'royal' ? self::GOLD : ($v === 'heritage' ? self::GOLD_L : self::B_ORANGE));
        $s->text(270, 394, 'SCAN TO VERIFY', 'popS', 15, $p['ink'], 'middle', 2.4);
        $s->text(270, 417, self::NE['verify'], 'deva', 14, $p['muted'], 'middle', 0, 1.0, 470);
        $s->textFit(270, 454, (string) ($m['name'] ?? ''), 'popB', 21, $p['ink'], 'middle', 470, 0, 1);
        $s->text(270, 479, self::codeLabel($m) . '  ' . (($m['idNo'] ?? '') !== '' ? (string) $m['idNo'] : 'PENDING'), 'monoB', 15, $v === 'modern' ? $p['dark2'] : $p['accentD'], 'middle', 0.6, 1.0, 470);
        $s->rect(36, 496, 468, 1.4, $p['line']);

        // Facts that exist: validity, blood group, emergency contact, the office numbers.
        $rows = [];
        if (($m['validUntil'] ?? '') !== '' && strtotime((string) $m['validUntil']) !== false) {
            $rows[] = [self::NE['valid'] . ' · VALID TILL', date('d M Y', (int) strtotime((string) $m['validUntil'])), 'pop'];
        }
        if (trim((string) ($m['bloodGroup'] ?? '')) !== '') {
            $rows[] = [self::NE['blood'] . ' · BLOOD', trim((string) $m['bloodGroup']), 'popS'];
        }
        foreach (self::proPhones($m) as [$label, $num]) {
            $rows[] = [$label, $num, 'monoB'];
        }
        if (($m['emergencyPhone'] ?? '') !== '') {
            $rows[] = [self::NE['emergency'] . ' · SOS', trim((string) ($m['emergencyName'] ?? '') . ' ' . AgentPro::displayPhone(AgentPro::intlDigits((string) $m['emergencyPhone'], (string) ($m['countryCode'] ?? '')))), 'pop'];
        }
        $y = 526;
        foreach ($rows as [$label, $value, $font]) {
            if ($y > 640) {
                break;
            }
            $s->mixed(36, $y, $label, 'popM', 13, $p['muted'], 'start', 190, 0.6);
            $s->text(504, $y, $value, $font, $font === 'monoB' ? 16 : 16.5, $p['ink'], 'end', $font === 'monoB' ? 0.2 : 0, 1.0, 280);
            $y += 28;
        }

        // The office address and the short terms, Nepali first.
        // Budgeted: the terms always print (Nepali, then English); the address only when it fits.
        $floor = 748.0;
        $ne = self::wrap(self::NE['terms'], 'deva', 13, 468, 2);
        $en = self::wrap('This card is company property and not transferable. If found, please call the office.', 'pop', 12.5, 468, 2);
        $termsH = count($ne) * 19 + count($en) * 17 + 6;
        $addr = self::wrap(trim((string) ($co['address'] ?? '')), 'pop', 13.5, 468, 2);
        $addrH = $addr === [''] || $addr === [] ? 0 : count($addr) * 19 + 10;
        $y += 8;
        if ($addrH > 0 && $y + $addrH + $termsH <= $floor) {
            $y += max(0.0, ($floor - $y - $addrH - $termsH) / 3);
            foreach ($addr as $i => $ln) {
                $s->text(36, $y + $i * 19, $ln, 'pop', 13.5, $p['ink']);
            }
            $y += $addrH;
        } else {
            $y += max(0.0, ($floor - $y - $termsH) / 3);
        }
        foreach ($ne as $i => $ln) {
            $s->text(36, $y + $i * 19, $ln, 'deva', 13, $p['muted']);
        }
        $y += count($ne) * 19 + 4;
        foreach ($en as $i => $ln) {
            $s->text(36, $y + $i * 17, $ln, 'pop', 12.5, $p['muted']);
        }

        // Signature, above the foot.
        $sig = self::signatory($co);
        $issued = (string) ($m['cardIssued'] ?? '');
        if ($issued !== '' && strtotime($issued) !== false) {
            if (self::bilingual()) {
                $s->mixed(36, 772, 'जारी मिति · ISSUED', 'popM', 11.5, $p['muted'], 'start', 240, 0.8);
            } else {
                $s->text(36, 772, 'ISSUED', 'popM', 11.5, $p['muted'], 'start', 1.4);
            }
            $s->text(36, 792, date('d M Y', (int) strtotime($issued)), 'popS', 14, $p['ink']);
        }
        self::signArt($s, 300, 718, 204, 48);
        $s->rect(300, 768, 204, 1.4, $p['ink'], 0, ['op' => 0.6]);
        $s->mixed(402, 784, self::NE['sign'] . ' · AUTHORISED SIGNATORY', 'popM', 11, $p['muted'], 'middle', 204);
        if ($sig !== '') {
            $s->text(402, 800, $sig, 'pop', 12.5, $p['ink'], 'middle', 0, 1.0, 204);
        }

        if ($v === 'modern') {
            $s->grad(0, 812, 540, 44, $p['dark'], $p['dark2'], 'h');
        } else {
            $s->rect(0, 812, 540, 44, $p['dark']);
            $s->rect(0, 812, 540, 2.4, $p['accent']);
        }
        $s->text(270, 840, 'www.' . self::web($co), 'popM', 14, '#FFFFFF', 'middle', 1.4, 1.0, 480);
        return $s;
    }

    /**
     * ap_vc_back_qr: 'web' (default) = the website; 'webref' = the website with the
     * agent's code (?ref=), so a booking made from the card is credited; 'wa' = the
     * member's own WhatsApp (the pre-19-Nov card).
     */
    public static function vcBackQrMode(): string
    {
        if (self::classic()) {
            return 'wa';
        }
        $v = strtolower(trim(Settings::getString('ap_vc_back_qr', 'web')));
        return in_array($v, ['web', 'webref', 'wa'], true) ? $v : 'web';
    }

    /** What the visiting card's back QR holds, most wanted first. @return list<string> */
    public static function vcBackQrTexts(array $m): array
    {
        $co  = (array) ($m['company'] ?? Settings::company());
        $web = 'https://' . self::web($co);
        return match (self::vcBackQrMode()) {
            'wa'     => ($m['waLink'] ?? '') !== '' ? [(string) $m['waLink'], 'https://wa.me/' . $m['wa']] : [self::chatUrl($m)],
            'webref' => ($m['idNo'] ?? '') !== '' && !empty($m['isAgent'])
                ? [$web . '/?ref=' . rawurlencode((string) $m['idNo']), $web] : [$web],
            default  => [$web],
        };
    }

    /** The visiting card front: the owner's Dileep layout, plus the member's round photo. */
    private static function vcFrontPro(array $m, string $v): ApScene
    {
        $p  = self::pal($v);
        $co = (array) $m['company'];
        $nf = !empty($m['nepalFirst']);
        [$w1, $w2] = self::proWordmark($co);
        $s = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, '#FFFFFF');

        // Right: the panel with its curved edge and the accent filament.
        $s->grad(520, 0, 369, 508, $p['dark'], $p['dark2'], 'v');
        $s->shape([['M', 500, 0], ['L', 566, 0], ['C', 616, 150, 538, 360, 604, 508], ['L', 500, 508], ['Z']], '#FFFFFF');
        $s->shape([['M', 566, 0], ['C', 616, 150, 538, 360, 604, 508], ['L', 618, 508], ['C', 552, 360, 630, 150, 580, 0], ['Z']], $p['hot']);

        $cx = 742;
        $photo = self::photoAbs($m) !== '';
        $ly = 110;
        if ($photo) {
            $s->circle($cx, 116, 92, $p['hot']);
            $s->circle($cx, 116, 86, '#FFFFFF');
            $s->image($cx - 82, 116 - 82, 164, 164, self::photoAbs($m), 82, 'circle');
            $ly = 226;
        }
        $lw = $photo ? 156 : 190;
        $lh = $photo ? 84 : 104;
        $s->rect($cx - $lw / 2, $ly, $lw, $lh, '#FFFFFF', 14);
        $s->art($cx - $lw / 2 + 7, $ly + 5, $lw - 14, $lh - 10, self::LOGO);
        $ty = $ly + $lh + 38;
        $s->text($cx, $ty, $w1, 'popB', 20, '#FFFFFF', 'middle', 1.6, 1.0, 270);
        if ($w2 !== '') {
            $s->text($cx, $ty + 20, $w2, 'popM', 10.5, $p['hotL'], 'middle', 2.8, 1.0, 270);
        }
        $cy2 = $ty + ($photo ? 56 : 74);
        $s->text($cx, $cy2, self::codeLabel($m), 'popM', 11.5, $p['hotL'], 'middle', 3);
        $s->text($cx, $cy2 + 30, ($m['idNo'] ?? '') !== '' ? (string) $m['idNo'] : 'PENDING', 'monoB', 24, '#FFFFFF', 'middle', 1.2, 1.0, 270);
        self::flags($s, 868, 20, 22, 'end', $nf, true);

        // Left, on white: the person, then three rows with icons.
        $x  = 44;
        $tw = 470;
        $last = $s->textFit($x, 96, (string) ($m['name'] ?? ''), 'popB', 40, $p['ink'], 'start', $tw);
        $y = $last + 34;
        if (!empty($m['contact'])) {
            $s->text($x, $y - 6, (string) $m['contact'], 'pop', 16, $p['muted'], 'start', 0, 1.0, $tw);
            $y += 24;
        }
        $s->textFit($x, $y, self::classLine($m), 'popS', 16, $p['hot'] === '#F28C28' ? $p['dark'] : $p['hot'], 'start', $tw, 2.4, 1);
        $s->rect($x, $y + 18, 64, 5, $p['dark'], 2.5);
        $s->rect($x + 70, $y + 18, 16, 5, $p['hot'], 2.5);

        $rows = [];
        $bi  = self::bilingual();
        $num = (string) (($m['waDisplay'] ?? '') !== '' ? $m['waDisplay'] : ($m['callDisplay'] ?? ''));
        if ($num !== '') {
            $rows[] = ['phone', $bi ? self::NE['mobile'] . ' · Call / WhatsApp' : 'Call / WhatsApp', $num];
        }
        $rows[] = ['web', $nf ? 'Nepal - India Bus Service' : 'India - Nepal Bus Service', self::web($co)];
        $place = trim((string) ($m['branch'] ?? ''));
        $addr  = $place !== '' ? $place : trim((string) ($co['address'] ?? ''));
        if ($addr !== '') {
            // "Nepal Branch" only when the letterhead really is the Nepal company: a +977
            // member under the India letterhead (nepal_company blank) gets India's address.
            $npCo = ($co['entity'] ?? 'IN') === 'NP';
            $rows[] = ['home', match (true) {
                $place !== '' => $bi ? self::NE['branch'] . ' · Branch' : 'Branch',
                $npCo         => self::NE['npBranch'] . ' · Nepal Branch',
                default       => $bi ? 'मुख्य कार्यालय · Head Office' : 'Head Office',
            }, $addr];
        }
        $ry = $y + 84;
        $gap = count($rows) >= 3 ? 88 : 96;
        foreach ($rows as [$ic, $small, $big]) {
            if ($ry > 470) {
                break;
            }
            self::icon($s, $ic, $x + 25, $ry - 12, 25, $p['dark'], '#FFFFFF');
            $s->mixed($x + 66, $ry - 19, $small, 'popM', 14.5, $p['muted'], 'start', $tw - 70, 0.3);
            if ($ic === 'home' && self::measure('popS', 21, $big) > $tw - 76) {
                foreach (self::wrap($big, 'popS', 16, $tw - 76, 2) as $i => $ln) {
                    $s->text($x + 66, $ry + 5 + $i * 21, $ln, 'popS', 16, $p['ink']);
                }
            } else {
                $s->text($x + 66, $ry + 8, $big, 'popS', 21, $p['ink'], 'start', 0, 1.0, $tw - 76);
            }
            $ry += $gap;
        }
        if ($nf && $ry <= 486) {
            $s->mixed($x, 486, self::routeLine($m), 'popM', 14, $p['muted'], 'start', $tw);
        }
        return $s;
    }

    /** The visiting card back: logo, company, the service, the office number, the website QR, waves. */
    private static function vcBackPro(array $m, string $v): ApScene
    {
        $p  = self::pal($v);
        $co = (array) $m['company'];
        $nf = !empty($m['nepalFirst']);
        [$w1, $w2] = self::proWordmark($co);
        $s = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, '#FFFFFF');

        // The waves along the foot.
        $s->shape([['M', 0, 404], ['C', 220, 352, 470, 452, 889, 372], ['L', 889, 386], ['C', 470, 466, 220, 366, 0, 418], ['Z']], $p['hot']);
        if ($v === 'modern') {
            $s->grad(0, 360, 889, 148, $p['dark'], $p['dark2'], 'h');
            $s->shape([['M', 0, 350], ['L', 889, 350], ['L', 889, 386], ['C', 470, 466, 220, 366, 0, 418], ['Z']], '#FFFFFF');
            $s->shape([['M', 0, 404], ['C', 220, 352, 470, 452, 889, 372], ['L', 889, 386], ['C', 470, 466, 220, 366, 0, 418], ['Z']], $p['hot']);
        } else {
            $s->shape([['M', 0, 418], ['C', 220, 366, 470, 466, 889, 386], ['L', 889, 508], ['L', 0, 508], ['Z']], $p['dark']);
        }
        $s->shape([['M', 0, 440], ['C', 260, 400, 520, 486, 889, 420], ['L', 889, 430], ['C', 520, 496, 260, 410, 0, 452], ['Z']], '#FFFFFF', 0.12);

        // Left: logo, company, the service line, the office number.
        $s->art(44, 34, 190, 100, self::LOGO, 'start');
        $s->text(46, 182, $w1, 'popB', 31, $p['ink'], 'start', 0.6, 1.0, 500);
        if ($w2 !== '') {
            $s->text(47, 208, $w2, 'popM', 13, $p['accentD'], 'start', 3.2, 1.0, 500);
        }
        $s->rect(46, 226, 64, 5, $p['dark'], 2.5);
        $s->rect(116, 226, 16, 5, $p['hot'], 2.5);
        $s->text(46, 268, $nf ? 'NEPAL - INDIA BUS SERVICE' : 'INDIA - NEPAL BUS SERVICE', 'popS', 16, $p['ink'], 'start', 2.2, 1.0, 500);
        $phone = trim((string) ($co['phone'] ?? ''));
        if ($phone !== '') {
            self::icon($s, 'phone', 66, 312, 20, $p['dark'], '#FFFFFF');
            $s->text(98, 320, $phone, 'popS', 20, $p['ink'], 'start', 0.2, 1.0, 440);
        }

        // Right: the code — the website (or the agent's WhatsApp when the office chose that).
        $mode = self::vcBackQrMode();
        $q = 222;
        self::qrPlate($s, 620, 40, $q, self::vcBackQrTexts($m), $v === 'royal' ? self::B_ORANGE : ($v === 'heritage' ? self::GOLD_L : self::B_BLUE),
            $mode === 'wa', 7);
        $s->text(731, 292, $mode === 'wa' ? 'SCAN TO CHAT' : 'SCAN TO BOOK', 'popS', 13, $p['ink'], 'middle', 2.4);
        $s->text(731, 316, $mode === 'wa' ? 'on WhatsApp' : self::web($co), 'popM', 14, $p['muted'], 'middle', 0.3, 1.0, 250);
        $feat = self::features($co);
        if ($feat !== []) {
            $s->text(444, 484, mb_strtoupper(implode('  ·  ', array_slice($feat, 0, 3))), 'popM', 12.5, '#FFFFFF', 'middle', 1.6, 0.95, 800);
        }
        return $s;
    }

    /** Contact rows for a visiting-card front: WhatsApp first and strongest. */
    private static function vcRows(array $m): array
    {
        $rows = [];
        if ($m['wa'] !== '') {
            $rows[] = ['WA', (string) $m['waDisplay'], 'wa'];
        }
        if ($m['call'] !== '' && $m['call'] !== $m['wa']) {
            $rows[] = ['TEL', (string) $m['callDisplay'], 'n'];
        }
        if ($m['email'] !== '') {
            $rows[] = ['MAIL', (string) $m['email'], 'n'];
        }
        $place = trim((string) $m['branch'] . ($m['address'] !== '' && $m['branch'] === '' ? ' ' . $m['address'] : ''));
        if ($place !== '') {
            $rows[] = ['AT', $place, 'n'];
        }
        return $rows;
    }

    private static function vcFrontWave(array $m): ApScene
    {
        $co = $m['company'];
        [$w1, $w2] = self::wordmark($co);
        $s = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, '#FFFFFF');

        // The right-hand swoosh panel.
        $s->shape([['M', 604, 0], ['L', 889, 0], ['L', 889, 508], ['L', 566, 508], ['C', 646, 382, 526, 160, 604, 0], ['Z']], self::B_NAVY);
        $s->shape([['M', 566, 508], ['C', 646, 382, 526, 160, 604, 0], ['L', 622, 0], ['C', 544, 160, 664, 382, 584, 508], ['Z']], self::B_ORANGE);
        $s->shape([['M', 760, 0], ['L', 889, 0], ['L', 889, 130], ['C', 840, 96, 790, 50, 760, 0], ['Z']], self::B_BLUE, 0.8);

        $s->art(30, 20, 150, 86, self::LOGO, 'start');
        $s->text(192, 60, $w1, 'sansB', 29, self::B_NAVY, 'start', 0.6, 1.0, 372);
        if ($w2 !== '') {
            $s->text(193, 84, $w2, 'caps', 12.5, self::B_ORANGE_D, 'start', 3.2, 1.0, 360);
        }
        $s->text(193, 106, self::vcTagline($m), 'sans', 14, self::MUTED, 'start', 0.2, 1.0, 360);

        $x = 36;
        $tw = 500;
        if (self::photoAbs($m) !== '') {   // 12 Nov 2026: the member's photo on the visiting card
            $s->circle(118, 266, 88, self::B_ORANGE);
            $s->circle(118, 266, 82, '#FFFFFF');
            self::circlePhoto($s, $m, 118, 266, 77);
            $x = 226;
            $tw = 330;
        }
        $last = $s->textFit($x, 182, (string) $m['name'], 'sansB', $tw < 500 ? 33 : 38, self::INK, 'start', $tw);
        $y = 210 + ($last - 182);
        $s->textFit($x, $y, mb_strtoupper((string) $m['designation']), 'caps', 15, self::B_ORANGE_D, 'start', $tw, 3.2, 1);
        $y += 28;
        $label = self::codeLabel($m);
        $s->text($x, $y, $label, 'caps', 13, self::MUTED, 'start', 1.4);
        $s->text($x + self::measure('caps', 13, $label, 1.4) + 10, $y + 1, $m['idNo'] !== '' ? (string) $m['idNo'] : 'PENDING', 'monoB', 18, self::B_NAVY, 'start', 0.8);

        $ry = $y + 44;
        foreach (self::vcRows($m) as [$lab, $value, $kind]) {
            if ($ry > 478) {
                break;
            }
            if ($kind === 'wa') {
                self::waGlyph($s, $x + 11, $ry - 8, 12);
                $s->text($x + 32, $ry, $value, 'sansB', 21, self::INK, 'start', 0.2, 1.0, $tw - 30);
            } else {
                $s->text($x, $ry, $lab, 'caps', 13, self::B_ORANGE_D, 'start', 1.4);
                $s->text($x + 62, $ry, $value, 'sans', 17, self::INK, 'start', 0, 1.0, $tw - 62);
            }
            $ry += 33;
        }

        self::flags($s, 862, 26, 24, 'end', !empty($m['nepalFirst']));
        // 13 Nov 2026 (mg15): no code on the front — the card's one scanner is on the back.
        $s->rect(690, 150, 158, 108, '#FFFFFF', 18);
        $s->art(700, 158, 138, 92, self::LOGO, 'middle');
        $s->text(769, 470, 'www.' . self::web($co), 'sansB', 15, self::B_ORANGE_L, 'middle', 0.4, 1.0, 250);
        return $s;
    }

    private static function vcFrontMinimal(array $m): ApScene
    {
        $co = $m['company'];
        [$w1, $w2] = self::wordmark($co);
        $s = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, '#FFFFFF');
        $s->rect(0, 0, 889, 10, self::B_NAVY);
        $s->rect(0, 10, 889, 4, self::B_ORANGE);

        $s->art(30, 30, 140, 80, self::LOGO, 'start');
        $s->text(182, 66, $w1, 'sansB', 27, self::B_NAVY, 'start', 0.6, 1.0, 420);
        if ($w2 !== '') {
            $s->text(183, 88, $w2, 'caps', 12.5, self::B_ORANGE_D, 'start', 3, 1.0, 400);
        }
        self::flags($s, 858, 34, 24, 'end', !empty($m['nepalFirst']));
        $s->text(858, 96, self::regLine($co), 'mono', 12.5, self::MUTED, 'end', 0, 1.0, 240);
        $s->rect(30, 128, 829, 1.6, '#E1E7F0');

        $x = 36;
        $tw = 600;
        if (self::photoAbs($m) !== '') {   // 12 Nov 2026: the member's photo on the visiting card
            $s->rect(34, 150, 168, 204, '#FFFFFF', 22, ['stroke' => self::B_ORANGE, 'sw' => 3]);
            self::portrait($s, $m, 41, 157, 154, 190, 16);
            $x = 226;
            $tw = 456;
        }
        $last = $s->textFit($x, 192, (string) $m['name'], 'sansB', $tw < 600 ? 34 : 38, self::B_NAVY, 'start', $tw);
        $y = 220 + ($last - 192);
        $s->textFit($x, $y, mb_strtoupper((string) $m['designation']), 'caps', 15, self::B_BLUE, 'start', $tw, 3.2, 1);
        $y += 28;
        $label = self::codeLabel($m);
        $s->text($x, $y, $label, 'caps', 13, self::MUTED, 'start', 1.4);
        $s->text($x + self::measure('caps', 13, $label, 1.4) + 10, $y + 1, $m['idNo'] !== '' ? (string) $m['idNo'] : 'PENDING', 'monoB', 18, self::B_ORANGE_D, 'start', 0.8);

        $ry = $y + 42;
        foreach (self::vcRows($m) as [$lab, $value, $kind]) {
            if ($ry > 444) {
                break;
            }
            if ($kind === 'wa') {
                self::waGlyph($s, $x + 11, $ry - 8, 12);
                $s->text($x + 32, $ry, $value, 'sansB', 21, self::INK, 'start', 0.2, 1.0, $tw - 40);
            } else {
                $s->text($x, $ry, $lab, 'caps', 13, self::B_BLUE, 'start', 1.4);
                $s->text($x + 62, $ry, $value, 'sans', 17, self::INK, 'start', 0, 1.0, $tw - 70);
            }
            $ry += 33;
        }
        // 13 Nov 2026 (mg15): no code on the front — the card's one scanner is on the back.
        $s->rect(0, 466, 889, 42, self::B_NAVY);
        $s->text(36, 493, mb_strtoupper(self::featureLine($co)), 'caps', 13, '#FFFFFF', 'start', 1, 0.92, 580);
        $s->text(858, 493, 'www.' . self::web($co), 'sansB', 15, self::B_ORANGE_L, 'end', 0.4, 1.0, 240);
        return $s;
    }

    private static function vcPalette(string $theme): array
    {
        return match ($theme) {
            'gold'  => ['panel' => '#F3EBD8', 'panelInk' => self::ROYAL, 'panelSub' => self::GOLD_D, 'panelLine' => self::ROYAL,
                        'ground' => '#FFFFFF', 'ink' => self::INK, 'muted' => self::MUTED, 'accent' => self::GOLD_D, 'rule' => self::GOLD,
                        'back' => '#F3EBD8', 'backInk' => self::ROYAL, 'backSub' => self::GOLD_D, 'pattern' => self::ROYAL],
            'night' => ['panel' => '#0C0D12', 'panelInk' => '#FFFFFF', 'panelSub' => self::GOLD_L, 'panelLine' => '#FFFFFF',
                        'ground' => '#15171F', 'ink' => '#F4F1E8', 'muted' => '#A6A9B6', 'accent' => self::GOLD_L, 'rule' => self::GOLD,
                        'back' => '#0C0D12', 'backInk' => '#FFFFFF', 'backSub' => self::GOLD_L, 'pattern' => '#FFFFFF'],
            'wave'  => ['panel' => self::B_NAVY, 'panelInk' => '#FFFFFF', 'panelSub' => self::B_ORANGE_L, 'panelLine' => '#FFFFFF',
                        'ground' => '#FFFFFF', 'ink' => self::INK, 'muted' => self::MUTED, 'accent' => self::B_ORANGE_D, 'rule' => self::B_ORANGE,
                        'back' => self::B_NAVY, 'backInk' => '#FFFFFF', 'backSub' => self::B_ORANGE_L, 'pattern' => '#FFFFFF'],
            'minimal' => ['panel' => self::B_NAVY, 'panelInk' => '#FFFFFF', 'panelSub' => self::B_ORANGE_L, 'panelLine' => '#FFFFFF',
                        'ground' => '#FFFFFF', 'ink' => self::INK, 'muted' => self::MUTED, 'accent' => self::B_BLUE, 'rule' => self::B_ORANGE,
                        'back' => '#F5F7FB', 'backInk' => self::B_NAVY, 'backSub' => self::B_ORANGE_D, 'pattern' => self::B_NAVY],
            default => ['panel' => self::NAVY, 'panelInk' => '#FFFFFF', 'panelSub' => self::GOLD_L, 'panelLine' => '#FFFFFF',
                        'ground' => self::IVORY, 'ink' => self::INK, 'muted' => self::MUTED, 'accent' => self::GOLD_D, 'rule' => self::GOLD,
                        'back' => self::NAVY, 'backInk' => '#FFFFFF', 'backSub' => self::GOLD_L, 'pattern' => '#FFFFFF'],
        };
    }

    private static function vcFront(array $m): ApScene
    {
        $p  = self::vcPalette((string) $m['theme']);
        $co = $m['company'];
        [$w1, $w2] = self::wordmark($co);
        $s = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, '#FFFFFF');

        // Letterhead on white, whatever the theme: the logo's colours stay true.
        $s->art(26, 16, 176, 112, self::LOGO, 'start');
        $s->text(214, 62, $w1, 'sansB', 38, self::NAVY, 'start', 0.8, 1.0, 470);
        if ($w2 !== '') {
            $s->text(216, 90, $w2, 'caps', 15.5, self::GOLD_D, 'start', 4.2, 1.0, 400);
        }
        $s->text(215, 118, self::vcTagline($m), 'sans', 16, self::MUTED, 'start', 0.2, 1.0, 420);
        self::flags($s, 863, 26, 30, 'end', !empty($m['nepalFirst']));
        $s->text(863, 90, (string) ($co['service'] ?? ''), 'caps', 14, self::NAVY, 'end', 0.6, 1.0, 230);
        $s->text(863, 118, self::regLine($co), 'mono', 14, self::MUTED, 'end', 0, 1.0, 230);

        // The theme's field, entered by the meridian: a gold ribbon over a gentle curve.
        $s->shape([['M', 0, 158], ['C', 260, 134, 560, 170, 889, 142], ['L', 889, 508], ['L', 0, 508], ['Z']], $p['panel']);
        $s->clip(0, 136, 889, 372);
        self::waves($s, 0, 136, 889, 372, $p['panelLine'], 0.05, 26, 15);
        $s->unclip();
        $s->shape([['M', 0, 152], ['C', 260, 128, 560, 164, 889, 136], ['L', 889, 142], ['C', 560, 170, 260, 134, 0, 158], ['Z']], $p['rule']);

        // The person — white on the royal field.
        $x = 36;
        $last = $s->textFit($x, 214, (string) $m['name'], 'sansB', 40, $p['panelInk'], 'start', 600);
        $y = 246 + ($last - 214);
        if (!empty($m['contact'])) {
            $s->text($x, $y, (string) $m['contact'], 'sans', 17, $p['panelInk'], 'start', 0, 0.85, 600);
            $y += 25;
        }
        $s->textFit($x, $y, mb_strtoupper((string) $m['designation']), 'caps', 16, $p['panelSub'], 'start', 600, 3.6, 1);
        $y += 32;
        $label = self::codeLabel($m);
        $s->text($x, $y, $label, 'caps', 14, $p['panelSub'], 'start', 1.4);
        $s->text($x + self::measure('caps', 14, $label, 1.4) + 12, $y + 1, $m['idNo'] !== '' ? (string) $m['idNo'] : 'PENDING',
            'monoB', 19, $p['panelInk'], 'start', 0.8);

        // Contact rows: WA first and strongest.
        $rows = [];
        if ($m['wa'] !== '') {
            $rows[] = ['WA', (string) $m['waDisplay'], 'wa'];
        }
        if ($m['call'] !== '' && $m['call'] !== $m['wa']) {
            $rows[] = ['TEL', (string) $m['callDisplay'], 'n'];
        }
        if ($m['email'] !== '') {
            $rows[] = ['MAIL', (string) $m['email'], 'n'];
        }
        $place = trim((string) $m['branch'] . ($m['address'] !== '' && $m['branch'] === '' ? ' ' . $m['address'] : ''));
        if ($place !== '') {
            $rows[] = ['AT', $place, 'n'];
        }
        $ry = $y + 42;
        foreach ($rows as [$label, $value, $kind]) {
            if ($ry > 448) {
                break;                                   // the strip below is the floor
            }
            if ($kind === 'wa') {
                self::waGlyph($s, $x + 11, $ry - 8, 12);
                $s->text($x + 32, $ry, 'WA:', 'sansB', 22, $p['panelSub']);
                $lw = self::measure('sansB', 22, 'WA:');
                $s->text($x + 32 + $lw + 8, $ry, $value, 'sansB', 22, $p['panelInk'], 'start', 0.2, 1.0, 560);
            } else {
                $s->text($x, $ry, $label, 'caps', 14, $p['panelSub'], 'start', 1.4);
                $s->text($x + 64, $ry, $value, 'sans', 18, $p['panelInk'], 'start', 0, 1.0, 568);
            }
            $ry += 34;
        }

        // 13 Nov 2026 (mg15): no code on the front — the card's one scanner is on the back.

        // The strip: what the coaches offer, and the website.
        $s->rect(0, 462, 889, 1.4, $p['rule'], 0, ['op' => 0.8]);
        $s->text($x, 492, mb_strtoupper(self::featureLine($co)), 'caps', 14.5, $p['panelInk'], 'start', 1, 0.92, 596);
        $s->text(858, 492, 'www.' . self::web($co), 'sansB', 16, $p['panelSub'], 'end', 0.4, 1.0, 240);
        return $s;
    }

    /** "AC Sleeper | Live GPS Tracking | USB / Type-C Charging" → "AC Sleeper · Live GPS Tracking · …". */
    public static function featureLine(array $co): string
    {
        return implode('  ·  ', self::features($co));
    }

    /** @return list<string> */
    public static function features(array $co): array
    {
        $parts = preg_split('/\s*(?:\||·|;|\n)\s*/u', (string) ($co['features'] ?? '')) ?: [];
        return array_values(array_filter(array_map('trim', $parts), static fn(string $v): bool => $v !== ''));
    }

    private static function vcBack(array $m): ApScene
    {
        $p  = self::vcPalette((string) $m['theme']);
        $co = $m['company'];
        [$w1, $w2] = self::wordmark($co);
        $s = new ApScene(889, 508, 18);
        $s->rect(0, 0, 889, 508, $p['back']);
        self::waves($s, 0, 0, 889, 508, $p['pattern'], 0.04, 34, 15);
        self::rosette($s, 700, 254, 230, $p['pattern'], 0.05, 32, 8, 0.6);

        // Left: the person's own WhatsApp QR (with the greeting when the code stays small),
        // then WHO this card belongs to — a back printed alone is never anonymous.
        // 19 Nov 2026 (CD-1): ap_vc_back_qr = web (default) puts the website in this code instead.
        $webQr = self::vcBackQrMode() !== 'wa';
        $chat = self::vcBackQrTexts($m);
        self::qrPlate($s, 50, 34, 268, $chat, $p['rule'], !$webQr, 7);
        $y = $s->textFit(184, 340, (string) $m['name'], 'sansB', 24, $p['backInk'], 'middle', 300) + 30;
        $s->text(184, $y, self::codeLabel($m) . '  ' . ($m['idNo'] !== '' ? (string) $m['idNo'] : 'PENDING'), 'monoB', 15.5, $p['backSub'], 'middle', 0.4, 1.0, 300);
        $s->text(184, $y + 28, $webQr ? 'Scan to visit our website' : ($m['waLink'] !== '' ? 'Scan to chat on WhatsApp' : 'Scan to chat with our office'), 'sans', 15, $p['backInk'], 'middle', 0, 0.9, 300);
        if ($m['wa'] !== '') {
            $s->text(184, $y + 54, 'WA ' . (string) $m['waDisplay'], 'mono', 15, $p['backInk'], 'middle', 0.3, 1.0, 300);
        }

        // Right: the company — logo on a white plate, wordmark, features, offices, the CEO.
        $x = 372;
        $s->rect($x, 34, 136, 84, '#FFFFFF', 12);
        $s->art($x + 8, 40, 120, 72, self::LOGO);
        $s->text($x + 152, 70, $w1, 'sansB', 27, $p['backInk'], 'start', 0.6, 1.0, 330);
        if ($w2 !== '') {
            $s->text($x + 153, 95, $w2, 'caps', 14, $p['backSub'], 'start', 3, 1.0, 330);
        }
        $s->text($x + 153, 118, (string) ($co['service'] ?? ''), 'sans', 15, $p['backInk'], 'start', 0.2, 0.9, 330);
        $s->rect($x, 136, 486, 1.4, $p['rule'], 0, ['op' => 0.8]);

        $y = 164;
        foreach (array_slice(self::features($co), 0, 3) as $f) {
            $s->shape([['M', $x + 4, $y - 11], ['L', $x + 9, $y - 6], ['L', $x + 4, $y - 1], ['L', $x - 1, $y - 6], ['Z']], $p['rule']);
            $s->text($x + 18, $y, mb_strtoupper($f), 'caps', 15, $p['backInk'], 'start', 1.4, 1.0, 470);
            $y += 25;
        }
        $y += 8;
        foreach (self::offices($co, 3) as [$town, $num]) {
            $s->text($x, $y, $town, 'sans', 15, $p['backInk'], 'start', 0, 0.9, 130);
            $s->text($x + 140, $y, $num, 'mono', 15, $p['backInk'], 'start', 0.2);
            $y += 24;
        }
        $y += 8;
        $s->text($x, $y, 'CEO & Director: ' . (string) ($co['ceo'] ?? ''), 'sans', 14.5, $p['backInk'], 'start', 0, 0.95, 486);
        $y += 25;
        $s->text($x, $y, '24 × 7', 'caps', 15, $p['backSub'], 'start', 1);
        $s->text($x + 70, $y, (string) ($co['phone247'] ?? ''), 'monoB', 16.5, $p['backInk'], 'start', 0.2);

        // Bottom right: book on the company's WhatsApp.
        // 13 Nov 2026 (mg15): the second, small code is gone — one scanner per card (the big one, left).
        $chatUrl = self::chatUrl($m);
        $s->text(858, 424, 'BOOK ON WHATSAPP', 'caps', 14, $p['backSub'], 'end', 1);
        $s->text(858, 450, AgentPro::displayPhone(substr($chatUrl, 14)), 'monoB', 17, $p['backInk'], 'end', 0.3);
        $s->text(858, 480, 'www.' . self::web($co), 'sansB', 16, $p['backSub'], 'end', 0.4);
        return $s;
    }

    /* =================================================================
     *  Ornaments
     * ================================================================= */

    /**
     * Machine-turned rosette: $n closed curves r(θ) = R + A·sin(kθ + phase),
     * each a little rotated — the interlace of a banknote.
     *
     * @param array{0: float, 1: float, 2: float, 3: float}|array{} $clip
     */
    public static function rosette(ApScene $s, float $cx, float $cy, float $R, string $color, float $op,
                                    int $n = 32, int $k = 7, float $phase = 0.0, array $clip = []): void
    {
        if ($clip !== []) {
            $s->clip($clip[0], $clip[1], $clip[2], $clip[3]);
        }
        $amp = $R * 0.16;
        for ($i = 0; $i < $n; $i++) {
            $rot = $phase + $i * (2 * M_PI / $n / $k);
            $pts = [];
            for ($j = 0; $j <= 220; $j++) {
                $t = $j / 220 * 2 * M_PI;
                $r = $R - $amp + $amp * sin($k * $t + $i * 0.35) * cos($t * 2 + $i * 0.1) * 0.9;
                $pts[] = [$cx + $r * cos($t + $rot), $cy + $r * sin($t + $rot)];
            }
            $s->line($pts, $color, 0.9, $op);
        }
        if ($clip !== []) {
            $s->unclip();
        }
    }

    /** Interlaced sine waves filling a band — two families in opposite phase. */
    public static function waves(ApScene $s, float $x, float $y, float $w, float $h, string $color, float $op, int $lines, float $gap): void
    {
        $steps = (int) max(40, $w / 6);
        for ($fam = 0; $fam < 2; $fam++) {
            for ($i = 0; $i < $lines; $i++) {
                $y0 = $y + 6 + $i * $gap;
                if ($y0 > $y + $h + 10) {
                    break;
                }
                $pts = [];
                for ($j = 0; $j <= $steps; $j++) {
                    $px = $x + $w * $j / $steps;
                    $pts[] = [$px, $y0 + 7 * sin($px / 34 + $i * 0.55 + $fam * M_PI) + 3 * sin($px / 11 + $fam)];
                }
                $s->line($pts, $color, 0.8, $op);
            }
        }
    }

    /** WhatsApp, drawn: a green disc with the white speech-bubble ring and its tail. */
    public static function waGlyph(ApScene $s, float $cx, float $cy, float $r): void
    {
        $s->circle($cx, $cy, $r, self::WA);
        $s->shape([['M', $cx - $r * 0.52, $cy + $r * 0.34], ['L', $cx - $r * 0.66, $cy + $r * 0.70],
                   ['L', $cx - $r * 0.24, $cy + $r * 0.56], ['Z']], '#FFFFFF');
        $s->ring($cx, $cy - $r * 0.02, $r * 0.56, $r * 0.16, '#FFFFFF');
        $s->circle($cx, $cy - $r * 0.02, $r * 0.18, '#FFFFFF');
    }

    /** The photo, or initials on a soft plate when there is none yet. */
    private static function portrait(ApScene $s, array $m, float $x, float $y, float $w, float $h, float $r): void
    {
        $abs = ($m['photo'] !== '' && str_starts_with((string) $m['photo'], 'agents/')) ? UPLOAD_PATH . '/' . $m['photo'] : '';
        if ($abs !== '' && is_file($abs)) {
            $s->image($x, $y, $w, $h, $abs, $r);
            return;
        }
        $s->grad($x, $y, $w, $h, '#E8ECF5', '#CBD3E6', 'v', $r);
        $s->circle($x + $w / 2, $y + $h * 0.40, $w * 0.21, '#AEB8D2');
        $s->shape([['M', $x + $w * 0.16, $y + $h], ['C', $x + $w * 0.18, $y + $h * 0.66, $x + $w * 0.82, $y + $h * 0.66, $x + $w * 0.84, $y + $h], ['Z']], '#AEB8D2');
        $ini = '';
        foreach (preg_split('/\s+/u', trim((string) $m['name'])) ?: [] as $part) {
            if ($part !== '' && mb_strlen($ini) < 2) {
                $ini .= mb_strtoupper(mb_substr($part, 0, 1));
            }
        }
        $s->text($x + $w / 2, $y + $h * 0.46, $ini, 'sansB', 44, '#FFFFFF', 'middle', 1, 0.95);
    }

    /** @return list<string> lines no wider than $max, at most $limit (the last one shortened). */
    public static function wrap(string $text, string $font, float $size, float $max, int $limit): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $lines = [];
        $cur = '';
        foreach ($words as $w) {
            $try = $cur === '' ? $w : $cur . ' ' . $w;
            if (self::measure($font, $size, $try) <= $max || $cur === '') {
                $cur = $try;
            } else {
                $lines[] = $cur;
                $cur = $w;
            }
        }
        if ($cur !== '') {
            $lines[] = $cur;
        }
        if (count($lines) > $limit) {
            $lines = array_slice($lines, 0, $limit);
            $lines[$limit - 1] = rtrim($lines[$limit - 1], ',') . '…';
        }
        return $lines;
    }

    /* =================================================================
     *  Painter 1 — SVG
     * ================================================================= */

    /**
     * @param string $fontBase where the browser finds the TTFs ('' = same site, root-relative)
     * @param bool   $embedArt  logo + flags as data URIs (a standalone file); false links them
     *                          from $fontBase (a print sheet with many cards on one page)
     */
    public static function svg(ApScene $s, bool $embedPhoto = true, string $fontBase = '', bool $withSize = true, bool $embedArt = true): string
    {
        $uid = 'ap' . substr(bin2hex(random_bytes(4)), 0, 7);
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $n = static fn(float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        $defs = [];
        $body = [];
        $font = '';
        foreach (self::FONTS as $key => [$file, $fam, $wt, $st]) {
            if ($key === 'devaB') {
                continue;                                   // no Bold file: the browser emboldens the 400 face
            }
            $font .='@font-face{font-family:' . $fam . ';src:url(' . $e(rtrim($fontBase, '/') . '/assets/' . $file) . ');font-weight:' . $wt . ';font-style:' . $st . '}';
        }
        $defs[] = '<style>' . $font . '</style>';
        $defs[] = '<clipPath id="' . $uid . 'c"><rect width="' . $n($s->w) . '" height="' . $n($s->h) . '" rx="' . $n($s->radius) . '"/></clipPath>';
        $clipN = 0;
        $open = false;
        $gi = 0;
        foreach ($s->ops as $op) {
            switch ($op['t']) {
                case 'rect':
                    $attr = 'x="' . $n($op['x']) . '" y="' . $n($op['y']) . '" width="' . $n($op['w']) . '" height="' . $n($op['h']) . '"'
                        . ($op['r'] > 0 ? ' rx="' . $n($op['r']) . '"' : '') . ' fill="' . $op['fill'] . '"'
                        . (isset($op['op']) && $op['op'] < 1 ? ' fill-opacity="' . $n((float) $op['op']) . '"' : '');
                    if (!empty($op['stroke'])) {
                        $h = (float) $op['sw'] / 2;
                        $body[] = '<rect ' . $attr . '/>';
                        $body[] = '<rect x="' . $n($op['x'] + $h) . '" y="' . $n($op['y'] + $h) . '" width="' . $n($op['w'] - 2 * $h) . '" height="' . $n($op['h'] - 2 * $h) . '"'
                            . ($op['r'] > 0 ? ' rx="' . $n(max(0, $op['r'] - $h)) . '"' : '') . ' fill="none" stroke="' . $op['stroke'] . '" stroke-width="' . $n((float) $op['sw']) . '"/>';
                    } else {
                        $body[] = '<rect ' . $attr . '/>';
                    }
                    break;
                case 'grad':
                    $id = $uid . 'g' . ($gi++);
                    $defs[] = '<linearGradient id="' . $id . '" x1="0" y1="0" x2="' . ($op['dir'] === 'h' ? '1' : '0') . '" y2="' . ($op['dir'] === 'h' ? '0' : '1') . '">'
                        . '<stop offset="0" stop-color="' . $op['from'] . '"/><stop offset="1" stop-color="' . $op['to'] . '"/></linearGradient>';
                    $body[] = '<rect x="' . $n($op['x']) . '" y="' . $n($op['y']) . '" width="' . $n($op['w']) . '" height="' . $n($op['h']) . '"'
                        . ($op['r'] > 0 ? ' rx="' . $n($op['r']) . '"' : '') . ' fill="url(#' . $id . ')"/>';
                    break;
                case 'circle':
                    $body[] = '<circle cx="' . $n($op['cx']) . '" cy="' . $n($op['cy']) . '" r="' . $n($op['r']) . '" fill="' . $op['fill'] . '"'
                        . ($op['op'] < 1 ? ' fill-opacity="' . $n($op['op']) . '"' : '') . '/>';
                    break;
                case 'ring':
                    $body[] = '<circle cx="' . $n($op['cx']) . '" cy="' . $n($op['cy']) . '" r="' . $n($op['r']) . '" fill="none" stroke="' . $op['color'] . '" stroke-width="' . $n($op['sw']) . '"'
                        . ($op['op'] < 1 ? ' stroke-opacity="' . $n($op['op']) . '"' : '')
                        . ($op['dash'] !== [] ? ' stroke-dasharray="' . $n((float) $op['dash'][0]) . ' ' . $n((float) $op['dash'][1]) . '"' : '') . '/>';
                    break;
                case 'shape':
                    $d = '';
                    foreach ($op['segs'] as $sg) {
                        $d .= $sg[0] === 'Z' ? 'Z' : $sg[0] . implode(' ', array_map($n, array_map('floatval', array_slice($sg, 1)))) . ' ';
                    }
                    $body[] = '<path d="' . trim($d) . '" fill="' . $op['fill'] . '"' . ($op['op'] < 1 ? ' fill-opacity="' . $n($op['op']) . '"' : '') . '/>';
                    break;
                case 'line':
                    $pts = [];
                    foreach ($op['pts'] as [$px, $py]) {
                        $pts[] = $n($px) . ',' . $n($py);
                    }
                    $body[] = '<polyline points="' . implode(' ', $pts) . '" fill="none" stroke="' . $op['color'] . '" stroke-width="' . $n($op['sw']) . '"'
                        . ' stroke-linecap="round" stroke-linejoin="round"' . ($op['op'] < 1 ? ' stroke-opacity="' . $n($op['op']) . '"' : '') . '/>';
                    break;
                case 'text':
                    [, $fam, $wt, $st] = self::FONTS[$op['font']];
                    $anchor = $op['anchor'];
                    $x = (float) $op['x'];
                    // letter-spacing trails the last glyph in browsers; pull it back so both painters agree.
                    if ($op['tr'] != 0 && $anchor === 'middle') { $x += $op['tr'] / 2; }
                    if ($op['tr'] != 0 && $anchor === 'end')    { $x += $op['tr']; }
                    $body[] = '<text x="' . $n($x) . '" y="' . $n($op['y']) . '" font-family="' . $fam . ',sans-serif" font-size="' . $n($op['size']) . '"'
                        . ' font-weight="' . $wt . '"' . ($st !== 'normal' ? ' font-style="' . $st . '"' : '') . ' fill="' . $op['color'] . '"'
                        . ($anchor !== 'start' ? ' text-anchor="' . $anchor . '"' : '')
                        . ($op['tr'] != 0 ? ' letter-spacing="' . $n($op['tr']) . '"' : '')
                        . ($op['op'] < 1 ? ' fill-opacity="' . $n($op['op']) . '"' : '') . ' xml:space="preserve">' . $e($op['text']) . '</text>';
                    break;
                case 'vtext':
                    [, $fam, $wt] = self::FONTS[$op['font']];
                    $body[] = '<text x="' . $n($op['x']) . '" y="' . $n($op['y']) . '" transform="rotate(-90 ' . $n($op['x']) . ' ' . $n($op['y']) . ')"'
                        . ' font-family="' . $fam . ',sans-serif" font-size="' . $n($op['size']) . '" font-weight="' . $wt . '" fill="' . $op['color'] . '" text-anchor="middle"'
                        . ($op['op'] < 1 ? ' fill-opacity="' . $n($op['op']) . '"' : '') . '>' . $e($op['text']) . '</text>';
                    break;
                case 'image':
                    $id = $uid . 'i' . ($gi++);
                    $defs[] = $op['shape'] === 'circle'
                        ? '<clipPath id="' . $id . '"><circle cx="' . $n($op['x'] + $op['w'] / 2) . '" cy="' . $n($op['y'] + $op['h'] / 2) . '" r="' . $n(min($op['w'], $op['h']) / 2) . '"/></clipPath>'
                        : '<clipPath id="' . $id . '"><rect x="' . $n($op['x']) . '" y="' . $n($op['y']) . '" width="' . $n($op['w']) . '" height="' . $n($op['h']) . '" rx="' . $n($op['r']) . '"/></clipPath>';
                    $href = $embedPhoto ? self::photoDataUri((string) $op['abs'], (int) round($op['w'] * 2), (int) round($op['h'] * 2))
                                        : self::photoPublicUrl((string) $op['abs']);
                    // Same crop as the PNG (gdImage): cover the box, centred across, 30 % from
                    // the top down (faces sit high in a portrait photo), not dead centre.
                    $dim = self::photoDims((string) $op['abs']);
                    if ($dim !== null) {
                        $sc = max($op['w'] / $dim[0], $op['h'] / $dim[1]) * (float) ($op['zoom'] ?? 1.0);
                        $dw = $dim[0] * $sc;
                        $dh = $dim[1] * $sc;
                        $body[] = '<image x="' . $n($op['x'] - ($dw - $op['w']) * (float) ($op['fx'] ?? 0.5)) . '" y="' . $n($op['y'] - ($dh - $op['h']) * (float) ($op['fy'] ?? 0.3)) . '" width="' . $n($dw) . '" height="' . $n($dh) . '"'
                            . ' preserveAspectRatio="none" clip-path="url(#' . $id . ')" href="' . $e($href) . '"/>';
                    } else {
                        $body[] = '<image x="' . $n($op['x']) . '" y="' . $n($op['y']) . '" width="' . $n($op['w']) . '" height="' . $n($op['h']) . '"'
                            . ' preserveAspectRatio="xMidYMid slice" clip-path="url(#' . $id . ')" href="' . $e($href) . '"/>';
                    }
                    break;
                case 'art':
                    $href = $embedArt ? self::artDataUri((string) $op['rel']) : rtrim($fontBase, '/') . '/' . self::artWebRel((string) $op['rel']);
                    if ($href !== '' && $href !== '/') {
                        $body[] = '<image x="' . $n($op['x']) . '" y="' . $n($op['y']) . '" width="' . $n($op['w']) . '" height="' . $n($op['h']) . '"'
                            . ' preserveAspectRatio="xMidYMid meet" href="' . $e($href) . '"/>';
                    }
                    break;
                case 'qr':
                    $mx = $op['m'];
                    $cnt = count($mx);
                    $cell = $op['size'] / max(1, $cnt);
                    $d = '';
                    foreach ($mx as $ry => $row) {
                        foreach ($row as $rx => $on) {
                            if ($on) {
                                $d .= 'M' . $n($op['x'] + $rx * $cell) . ' ' . $n($op['y'] + $ry * $cell) . 'h' . $n($cell + 0.06) . 'v' . $n($cell + 0.06) . 'h-' . $n($cell + 0.06) . 'z';
                            }
                        }
                    }
                    $body[] = '<path d="' . $d . '" fill="' . $op['fg'] . '" shape-rendering="crispEdges"/>';
                    break;
                case 'clip':
                    if ($open) { $body[] = '</g>'; }
                    $id = $uid . 'k' . ($clipN++);
                    $defs[] = '<clipPath id="' . $id . '"><rect x="' . $n($op['x']) . '" y="' . $n($op['y']) . '" width="' . $n($op['w']) . '" height="' . $n($op['h']) . '"/></clipPath>';
                    $body[] = '<g clip-path="url(#' . $id . ')">';
                    $open = true;
                    break;
                case 'unclip':
                    if ($open) { $body[] = '</g>'; $open = false; }
                    break;
            }
        }
        if ($open) {
            $body[] = '</g>';
        }
        $mm = static fn(float $u): string => rtrim(rtrim(number_format($u / self::UNITS_PER_MM, 2, '.', ''), '0'), '.') . 'mm';
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $n($s->w) . ' ' . $n($s->h) . '"'
            . ($withSize ? ' width="' . $mm($s->w) . '" height="' . $mm($s->h) . '"' : '') . ' role="img">'
            . '<defs>' . implode('', $defs) . '</defs><g clip-path="url(#' . $uid . 'c)">' . implode('', $body) . '</g></svg>';
    }

    /**
     * [width, height] of a photo as it is SHOWN (a JPEG's EXIF turn of 90° swaps
     * them, as AgentPro::loadImage() and browsers do), or null when unreadable.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function photoDims(string $abs): ?array
    {
        if ($abs === '' || !is_file($abs)) {
            return null;
        }
        $info = @getimagesize($abs);
        if ($info === false || (int) $info[0] <= 0 || (int) $info[1] <= 0) {
            return null;
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if (($info[2] ?? 0) === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $ex = @exif_read_data($abs);
            $o = is_array($ex) ? (int) ($ex['Orientation'] ?? 1) : 1;
            if ($o === 5 || $o === 7) {
                return null;            // a mirrored turn: loadImage() and browsers disagree — let slice centre it
            }
            if ($o === 6 || $o === 8) {
                [$w, $h] = [$h, $w];
            }
        }
        return [$w, $h];
    }

    private static function photoDataUri(string $abs, int $w, int $h): string
    {
        $img = AgentPro::loadImage($abs);
        if ($img === null) {
            return '';
        }
        $scale = min(1.0, max($w / imagesx($img), $h / imagesy($img)));
        $out = imagescale($img, max(1, (int) round(imagesx($img) * $scale)), -1, IMG_BICUBIC);
        ob_start();
        imagejpeg($out ?: $img, null, 86);
        $bin = (string) ob_get_clean();
        imagedestroy($img);
        if ($out) {
            imagedestroy($out);
        }
        return 'data:image/jpeg;base64,' . base64_encode($bin);
    }

    /** The lighter .webp twin of a site picture when there is one (browsers only; GD keeps the PNG). */
    private static function artWebRel(string $rel): string
    {
        $webp = (string) preg_replace('/\.png$/i', '.webp', $rel);
        return $webp !== $rel && self::assetFile($webp) !== '' ? $webp : $rel;
    }

    /** @var array<string, string> */
    private static array $artUri = [];

    private static function artDataUri(string $rel): string
    {
        $rel = self::artWebRel($rel);
        if (!isset(self::$artUri[$rel])) {
            $abs = self::assetFile($rel);
            $bin = $abs !== '' ? (string) @file_get_contents($abs) : '';
            $mime = str_ends_with(strtolower($rel), '.webp') ? 'image/webp' : (str_ends_with(strtolower($rel), '.jpg') ? 'image/jpeg' : 'image/png');
            self::$artUri[$rel] = $bin !== '' ? 'data:' . $mime . ';base64,' . base64_encode($bin) : '';
        }
        return self::$artUri[$rel];
    }

    /** @var array<string, GdImage|null> decoded site pictures, kept for the request */
    private static array $artGd = [];

    private static function artImage(string $abs): ?GdImage
    {
        if (!array_key_exists($abs, self::$artGd)) {
            $g = null;
            $bin = is_file($abs) ? @file_get_contents($abs) : false;
            if ($bin !== false && $bin !== '') {
                $im = @imagecreatefromstring($bin);
                if ($im instanceof GdImage) {
                    if (!imageistruecolor($im)) {
                        imagepalettetotruecolor($im);
                    }
                    imagealphablending($im, true);
                    imagesavealpha($im, true);
                    $g = $im;
                }
            }
            self::$artGd[$abs] = $g;
        }
        return self::$artGd[$abs];
    }

    private static function photoPublicUrl(string $abs): string
    {
        $base = realpath(UPLOAD_PATH);
        $real = realpath($abs);
        return ($base !== false && $real !== false && str_starts_with($real, $base . '/agents/'))
            ? '/uploads/' . substr($real, strlen($base) + 1) : '';
    }

    /* =================================================================
     *  Painter 2 — GD (PNG for download and WhatsApp)
     * ================================================================= */

    /** @param float $pxPerUnit 2 = phone / WhatsApp quality; 1.1811 = exactly 300 dpi */
    public static function png(ApScene $s, float $pxPerUnit = 2.0): string
    {
        $ss = 2.0;                                           // draw twice as large, then scale down: smooth edges
        $k  = $pxPerUnit * $ss;
        $W  = (int) round($s->w * $k);
        $H  = (int) round($s->h * $k);
        $im = imagecreatetruecolor($W, $H);
        imagealphablending($im, false);
        imagefilledrectangle($im, 0, 0, $W, $H, imagecolorallocatealpha($im, 255, 255, 255, 127));
        imagealphablending($im, true);
        imageantialias($im, false);

        foreach ($s->ops as $op) {
            switch ($op['t']) {
                case 'rect':
                    $c = self::col($im, $op['fill'], (float) ($op['op'] ?? 1));
                    self::gdRoundRect($im, $op['x'] * $k, $op['y'] * $k, $op['w'] * $k, $op['h'] * $k, $op['r'] * $k, $c);
                    if (!empty($op['stroke'])) {
                        self::gdRoundRectStroke($im, $op['x'] * $k, $op['y'] * $k, $op['w'] * $k, $op['h'] * $k, $op['r'] * $k,
                            (float) $op['sw'] * $k, self::col($im, (string) $op['stroke']));
                    }
                    break;
                case 'grad':
                    self::gdGrad($im, $op, $k);
                    break;
                case 'circle':
                    $d = (int) round($op['r'] * 2 * $k);
                    imagefilledellipse($im, (int) round($op['cx'] * $k), (int) round($op['cy'] * $k), $d, $d, self::col($im, $op['fill'], $op['op']));
                    break;
                case 'ring':
                    $c = self::col($im, $op['color'], $op['op']);
                    imagesetthickness($im, max(1, (int) round($op['sw'] * $k)));
                    $circ = 2 * M_PI * $op['r'];
                    $segs = 180;
                    $on = $op['dash'][0] ?? 0;
                    $per = $on > 0 ? $on + $op['dash'][1] : 0;
                    for ($i = 0; $i < $segs; $i++) {
                        $a0 = $i / $segs * 2 * M_PI;
                        $a1 = ($i + 1) / $segs * 2 * M_PI;
                        if ($per > 0 && fmod($a0 / (2 * M_PI) * $circ, $per) > $on) {
                            continue;
                        }
                        imageline($im, (int) round(($op['cx'] + $op['r'] * cos($a0)) * $k), (int) round(($op['cy'] + $op['r'] * sin($a0)) * $k),
                            (int) round(($op['cx'] + $op['r'] * cos($a1)) * $k), (int) round(($op['cy'] + $op['r'] * sin($a1)) * $k), $c);
                    }
                    imagesetthickness($im, 1);
                    break;
                case 'shape':
                    $pts = self::flatten($op['segs'], $k);
                    if (count($pts) >= 6) {
                        imagefilledpolygon($im, $pts, self::col($im, $op['fill'], $op['op']));
                    }
                    break;
                case 'line':
                    $c = self::col($im, $op['color'], $op['op']);
                    $t = max(1, (int) round($op['sw'] * $k));
                    imagesetthickness($im, $t);
                    $prev = null;
                    foreach ($op['pts'] as [$px, $py]) {
                        $cur = [(int) round($px * $k), (int) round($py * $k)];
                        if ($prev !== null && ($prev[0] !== $cur[0] || $prev[1] !== $cur[1])) {
                            imageline($im, $prev[0], $prev[1], $cur[0], $cur[1], $c);
                        }
                        $prev = $cur;
                    }
                    imagesetthickness($im, 1);
                    break;
                case 'text':
                    self::gdText($im, $op, $k);
                    break;
                case 'vtext':
                    // angle 90 = a quarter left: the run starts at the bottom (y + w/2) and climbs
                    imagettftext($im, $op['size'] * 0.75 * $k, 90, (int) round($op['x'] * $k), (int) round(($op['y'] + $op['w'] / 2) * $k),
                        self::col($im, $op['color'], $op['op']), self::fontFile((string) $op['font']), (string) $op['text']);
                    break;
                case 'image':
                    self::gdImage($im, $op, $k);
                    break;
                case 'art':
                    $src = self::artImage((string) $op['abs']);
                    if ($src !== null) {
                        // Alpha blending is on: the logo's transparent edges melt into the card.
                        imagecopyresampled($im, $src, (int) round($op['x'] * $k), (int) round($op['y'] * $k), 0, 0,
                            max(1, (int) round($op['w'] * $k)), max(1, (int) round($op['h'] * $k)), imagesx($src), imagesy($src));
                    }
                    break;
                case 'qr':
                    $c = self::col($im, $op['fg']);
                    $cnt = count($op['m']);
                    $cell = $op['size'] * $k / max(1, $cnt);
                    foreach ($op['m'] as $ry => $row) {
                        foreach ($row as $rx => $on) {
                            if ($on) {
                                imagefilledrectangle($im, (int) floor($op['x'] * $k + $rx * $cell), (int) floor($op['y'] * $k + $ry * $cell),
                                    (int) ceil($op['x'] * $k + ($rx + 1) * $cell) - 1, (int) ceil($op['y'] * $k + ($ry + 1) * $cell) - 1, $c);
                            }
                        }
                    }
                    break;
                case 'clip':
                    imagesetclip($im, (int) floor($op['x'] * $k), (int) floor($op['y'] * $k),
                        (int) ceil(($op['x'] + $op['w']) * $k), (int) ceil(($op['y'] + $op['h']) * $k));
                    break;
                case 'unclip':
                    imagesetclip($im, 0, 0, $W - 1, $H - 1);
                    break;
            }
        }

        // Scale down to the target size (this is the anti-aliasing), then round the corners.
        $w = (int) round($s->w * $pxPerUnit);
        $h = (int) round($s->h * $pxPerUnit);
        $out = imagecreatetruecolor($w, $h);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagecopyresampled($out, $im, 0, 0, 0, 0, $w, $h, $W, $H);
        imagedestroy($im);
        self::gdCorners($out, $s->radius * $pxPerUnit);

        ob_start();
        imagepng($out, null, 6);
        imagedestroy($out);
        return (string) ob_get_clean();
    }

    private static function col(GdImage $im, string $hex, float $op = 1.0): int
    {
        $hex = ltrim($hex, '#');
        $a = (int) round(127 * (1 - max(0.0, min(1.0, $op))));
        return imagecolorallocatealpha($im, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)), $a);
    }

    /** Rounded rectangle as one polygon, so a translucent fill never doubles at the joins. */
    private static function gdRoundRect(GdImage $im, float $x, float $y, float $w, float $h, float $r, int $c): void
    {
        if ($r <= 0.5) {
            imagefilledrectangle($im, (int) round($x), (int) round($y), (int) round($x + $w) - 1, (int) round($y + $h) - 1, $c);
            return;
        }
        $pts = self::roundRectPoints($x, $y, $w, $h, min($r, $w / 2, $h / 2));
        imagefilledpolygon($im, $pts, $c);
    }

    /** @return list<int> */
    private static function roundRectPoints(float $x, float $y, float $w, float $h, float $r): array
    {
        $pts = [];
        $corners = [[$x + $w - $r, $y + $r, -90], [$x + $w - $r, $y + $h - $r, 0], [$x + $r, $y + $h - $r, 90], [$x + $r, $y + $r, 180]];
        foreach ($corners as [$cx, $cy, $start]) {
            for ($i = 0; $i <= 10; $i++) {
                $a = deg2rad($start + 9 * $i);
                $pts[] = (int) round($cx + $r * cos($a));
                $pts[] = (int) round($cy + $r * sin($a));
            }
        }
        return $pts;
    }

    private static function gdRoundRectStroke(GdImage $im, float $x, float $y, float $w, float $h, float $r, float $sw, int $c): void
    {
        $pts = self::roundRectPoints($x + $sw / 2, $y + $sw / 2, $w - $sw, $h - $sw, max(0.0, min($r - $sw / 2, ($w - $sw) / 2, ($h - $sw) / 2)));
        imagesetthickness($im, max(1, (int) round($sw)));
        $n = count($pts);
        for ($i = 0; $i < $n; $i += 2) {
            imageline($im, $pts[$i], $pts[$i + 1], $pts[($i + 2) % $n], $pts[($i + 3) % $n], $c);
        }
        imagesetthickness($im, 1);
    }

    /** Gradient, line by line, trimmed at rounded corners. */
    private static function gdGrad(GdImage $im, array $op, float $k): void
    {
        $x = $op['x'] * $k; $y = $op['y'] * $k; $w = $op['w'] * $k; $h = $op['h'] * $k; $r = min($op['r'] * $k, $w / 2, $h / 2);
        $a = self::rgb($op['from']);
        $b = self::rgb($op['to']);
        $vert = $op['dir'] !== 'h';
        $len = (int) ceil($vert ? $h : $w);
        for ($i = 0; $i < $len; $i++) {
            $t = $len > 1 ? $i / ($len - 1) : 0;
            $c = imagecolorallocate($im, (int) ($a[0] + ($b[0] - $a[0]) * $t), (int) ($a[1] + ($b[1] - $a[1]) * $t), (int) ($a[2] + ($b[2] - $a[2]) * $t));
            $along = $i + 0.5;
            $span = $vert ? $h : $w;
            $inset = 0.0;
            if ($r > 0) {
                $d = min($along, $span - $along);
                if ($d < $r) {
                    $inset = $r - sqrt(max(0, $r * $r - ($r - $d) ** 2));
                }
            }
            if ($vert) {
                imageline($im, (int) round($x + $inset), (int) round($y + $i), (int) round($x + $w - $inset) - 1, (int) round($y + $i), $c);
            } else {
                imageline($im, (int) round($x + $i), (int) round($y + $inset), (int) round($x + $i), (int) round($y + $h - $inset) - 1, $c);
            }
        }
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    private static function gdText(GdImage $im, array $op, float $k): void
    {
        $file = self::fontFile((string) $op['font']);
        $isDeva = str_starts_with((string) $op['font'], 'deva');
        $pt   = $op['size'] * 0.75 * $k;
        $c    = self::col($im, $op['color'], $op['op']);
        $w    = (float) $op['w'] * $k;
        $x    = $op['x'] * $k;
        if ($op['anchor'] === 'middle') { $x -= $w / 2; }
        if ($op['anchor'] === 'end')    { $x -= $w; }
        $y = (int) round($op['y'] * $k);
        // Bold Devanagari: the face has no Bold, so it is struck twice, a hair apart.
        $strikes = $op['font'] === 'devaB' ? [[0, 0], [max(1, (int) round($op['size'] * 0.03 * $k)), 0]] : [[0, 0]];
        if ($isDeva && self::hbShape((string) $op['text']) !== null
            && DevShape::gdText($im, $pt, (int) round($x), $y, $c, (string) $op['text'], $strikes)) {
            return;
        }
        $text = $isDeva ? self::devShape((string) $op['text']) : (string) $op['text'];
        if ($op['font'] === 'devaB') {
            foreach ($strikes as [$ox]) {
                $b = imagettfbbox($pt, 0, $file, $text);
                imagettftext($im, $pt, 0, (int) round($x - ($b === false ? 0 : $b[0])) + $ox, $y, $c, $file, $text);
            }
            return;
        }
        if ($op['tr'] == 0 && !self::needsFallback((string) $op['font'], $text)) {
            $b = imagettfbbox($pt, 0, $file, $text);
            // bbox[0] is the left bearing: place the ink where measure() said it would be.
            imagettftext($im, $pt, 0, (int) round($x - ($b === false ? 0 : $b[0])), $y, $c, $file, $text);
            return;
        }
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            $f = self::glyphFile((string) $op['font'], $file, $ch);
            if ($ch !== ' ') {
                imagettftext($im, $pt, 0, (int) round($x), $y, $c, $f, $ch);
            }
            $x += self::advance($f, $pt, $ch) + $op['tr'] * $k;
        }
    }

    private static function gdImage(GdImage $im, array $op, float $k): void
    {
        $src = AgentPro::loadImage((string) $op['abs']);
        if ($src === null) {
            return;
        }
        $bw = (int) round($op['w'] * $k);
        $bh = (int) round($op['h'] * $k);
        $sw = imagesx($src);
        $sh = imagesy($src);
        $scale = max($bw / $sw, $bh / $sh) * (float) ($op['zoom'] ?? 1.0);
        $cw = max(1, (int) round($bw / $scale));
        $ch = max(1, (int) round($bh / $scale));
        $tile = imagecreatetruecolor($bw, $bh);
        imagealphablending($tile, false);
        imagesavealpha($tile, true);
        imagecopyresampled($tile, $src, 0, 0, (int) max(0, ($sw - $cw) * (float) ($op['fx'] ?? 0.5)), (int) max(0, ($sh - $ch) * (float) ($op['fy'] ?? 0.3)), $bw, $bh, $cw, $ch);
        imagedestroy($src);
        // Cut the corners away (transparent), then lay the tile on the card.
        $clear = imagecolorallocatealpha($tile, 0, 0, 0, 127);
        $r = $op['shape'] === 'circle' ? min($bw, $bh) / 2 : min($op['r'] * $k, $bw / 2, $bh / 2);
        if ($r > 0) {
            foreach ([[0, 0, $r, $r, 180], [$bw, 0, $bw - $r, $r, 270], [$bw, $bh, $bw - $r, $bh - $r, 0], [0, $bh, $r, $bh - $r, 90]] as [$px, $py, $cx, $cy, $start]) {
                $pts = [(int) $px, (int) $py];
                for ($i = 0; $i <= 12; $i++) {
                    $a = deg2rad($start + 7.5 * $i);
                    $pts[] = (int) round($cx + $r * cos($a));
                    $pts[] = (int) round($cy + $r * sin($a));
                }
                imagefilledpolygon($tile, $pts, $clear);
            }
        }
        imagecopy($im, $tile, (int) round($op['x'] * $k), (int) round($op['y'] * $k), 0, 0, $bw, $bh);
        imagedestroy($tile);
    }

    /** Transparent, anti-aliased card corners. */
    private static function gdCorners(GdImage $im, float $r): void
    {
        if ($r < 1) {
            return;
        }
        $w = imagesx($im);
        $h = imagesy($im);
        $ri = (int) ceil($r);
        for ($y = 0; $y < $ri; $y++) {
            for ($x = 0; $x < $ri; $x++) {
                $dx = $r - ($x + 0.5);
                $dy = $r - ($y + 0.5);
                $dist = sqrt($dx * $dx + $dy * $dy);
                $cover = max(0.0, min(1.0, $r - $dist + 0.5));
                if ($cover >= 1.0) {
                    continue;
                }
                foreach ([[$x, $y], [$w - 1 - $x, $y], [$x, $h - 1 - $y], [$w - 1 - $x, $h - 1 - $y]] as [$px, $py]) {
                    $rgba = imagecolorat($im, $px, $py);
                    $a = ($rgba >> 24) & 0x7F;
                    $na = (int) round(127 - (127 - $a) * $cover);
                    imagesetpixel($im, $px, $py, imagecolorallocatealpha($im, ($rgba >> 16) & 0xFF, ($rgba >> 8) & 0xFF, $rgba & 0xFF, $na));
                }
            }
        }
    }

    /** Bezier outlines → polygon points. @return list<int> */
    private static function flatten(array $segs, float $k): array
    {
        $out = [];
        $cx = 0.0;
        $cy = 0.0;
        foreach ($segs as $sg) {
            switch ($sg[0]) {
                case 'M':
                case 'L':
                    $cx = (float) $sg[1];
                    $cy = (float) $sg[2];
                    $out[] = (int) round($cx * $k);
                    $out[] = (int) round($cy * $k);
                    break;
                case 'C':
                    [$x1, $y1, $x2, $y2, $x3, $y3] = array_map('floatval', array_slice($sg, 1, 6));
                    for ($i = 1; $i <= 32; $i++) {
                        $t = $i / 32;
                        $u = 1 - $t;
                        $px = $u ** 3 * $cx + 3 * $u * $u * $t * $x1 + 3 * $u * $t * $t * $x2 + $t ** 3 * $x3;
                        $py = $u ** 3 * $cy + 3 * $u * $u * $t * $y1 + 3 * $u * $t * $t * $y2 + $t ** 3 * $y3;
                        $out[] = (int) round($px * $k);
                        $out[] = (int) round($py * $k);
                    }
                    $cx = $x3;
                    $cy = $y3;
                    break;
            }
        }
        return $out;
    }

    /* =================================================================
     *  A4 print sheets — true size, cut guides, backs mirrored for duplex
     * ================================================================= */

    /**
     * A whole printable HTML page: ID cards 3 × 3 per A4 (front page, then the
     * back page with columns mirrored so a long-edge duplex print lines up),
     * visiting cards 2 × 5 per A4 the same way.
     *
     * @param list<array<string, mixed>> $members AgentPro::member() rows
     * @param string $what 'all' | 'id' | 'vc'
     */
    public static function printHtml(array $members, string $what = 'all', string $title = 'Cards', string $tpl = ''): string
    {
        /* 6 Nov 2026 (owner: "katne thau ni fix line gardeu, A4 size ma ready — kahabata katne"):
           every card at true size, crop marks just OUTSIDE each corner (the old dashed outline sat
           1.2 mm outside the edge, so a card cut on it came out 2.4 mm too big), and one design for
           the whole sheet when the office picks one (?tpl=). */
        // 19 Nov 2026: royal / modern / heritage = the new designs; gold / night / wave / minimal = the old themes.
        //   ''        = the office default (ap_id_front_style / ap_vc_style);
        //   'own'     = the pre-19-Nov cards, each member in his own theme;
        //   'royal-old' = the old Royal theme (its key 'royal' now names Royal Gold).
        $theme   = $tpl === 'royal-old' ? 'royal' : $tpl;
        // 3 Dec 2026 (mc2): a studio / role design key (?tpl=roleagent) draws that one look on every card of the sheet
        $variant = in_array($tpl, self::VARIANTS, true) || isset(ApTpl::TEMPLATES[$tpl]) ? $tpl
            : ($tpl === 'own' || ($theme !== '' && isset(self::THEMES[$theme])) ? 'portrait' : '');
        if ($variant === 'portrait' && $tpl !== 'own') {
            foreach ($members as &$mm0) {
                $mm0['theme'] = $theme;
            }
            unset($mm0);
        }
        $defName = ['royal' => 'Royal Gold', 'modern' => 'Modern Blue', 'heritage' => 'Nepal-India Heritage', 'portrait' => 'old cards', 'theme' => 'old cards'];
        $designs = ['royal' => 'Royal Gold', 'modern' => 'Modern Blue', 'heritage' => 'Nepal-India Heritage', 'own' => 'Each own design (old)']
            + array_map(static fn(string $l): string => $l . ' (old)', array_diff_key(self::THEMES, ['royal' => 1]))
            + (isset(self::THEMES['royal']) ? ['royal-old' => self::THEMES['royal'] . ' (old)'] : []);
        $dflt = $what === 'vc' ? self::vcStyle('') : self::idStyle('');
        $mark = '<i class="cm tl-h"></i><i class="cm tl-v"></i><i class="cm tr-h"></i><i class="cm tr-v"></i>'
              . '<i class="cm bl-h"></i><i class="cm bl-v"></i><i class="cm br-h"></i><i class="cm br-v"></i>';
        $pages = [];
        $kinds = $what === 'id' ? ['id'] : ($what === 'vc' ? ['vc'] : ['id', 'vc']);
        foreach ($kinds as $kind) {
            [$cols, $rows, $w, $h, $gap] = $kind === 'id' ? [3, 3, 54.0, 85.6, 6.0] : [2, 5, 88.9, 50.8, 5.0];
            foreach (array_chunk($members, $cols * $rows) as $chunk) {
                foreach (['front', 'back'] as $face) {
                    $cells = array_fill(0, $cols * $rows, '');
                    foreach ($chunk as $i => $m) {
                        $r = intdiv($i, $cols);
                        $c = $i % $cols;
                        if ($face === 'back') {
                            $c = $cols - 1 - $c;             // mirrored: the back lands behind its front
                        }
                        $cells[$r * $cols + $c] = self::svg(self::scene($m, $kind . '-' . $face, $variant), true, '', false, false);
                    }
                    $grid = '';
                    foreach ($cells as $cell) {
                        $grid .= '<div class="cut" style="width:' . $w . 'mm;height:' . $h . 'mm">' . $cell . ($cell !== '' ? $mark : '') . '</div>';
                    }
                    $pages[] = '<section class="sheet"><div class="grid" style="grid-template-columns:repeat(' . $cols . ',' . $w . 'mm);gap:' . $gap . 'mm">'
                        . $grid . '</div><p class="foot">' . htmlspecialchars($title, ENT_QUOTES) . ' · ' . ($kind === 'id' ? 'ID cards' : 'Visiting cards') . ' · '
                        . $face . ' · ' . ($kind === 'id' ? '54 × 85.6 mm' : '88.9 × 50.8 mm') . ' · ✂ cut on the corner marks · print at 100% (no "fit to page"), A4' . '</p></section>';
                }
            }
        }
        $fonts = '';
        foreach (self::FONTS as $fkey => [$file, $fam, $wt, $st]) {
            if ($fkey === 'devaB') {
                continue;
            }
            $fonts .='@font-face{font-family:' . $fam . ';src:url(/assets/' . $file . ');font-weight:' . $wt . ';font-style:' . $st . '}';
        }
        return '<!doctype html><html><head><meta charset="utf-8"><title>' . htmlspecialchars($title, ENT_QUOTES) . '</title><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<style>' . $fonts . '@page{size:A4;margin:0}*{box-sizing:border-box}body{margin:0;background:#E9E6DD;font-family:system-ui,sans-serif}'
            . '.bar{position:sticky;top:0;display:flex;gap:10px;align-items:center;justify-content:center;padding:10px;background:#13224F;color:#fff;font-size:14px;z-index:2}'
            . '.bar button{font:inherit;font-weight:700;padding:10px 18px;border-radius:10px;border:0;background:#C9973A;color:#1A1406;cursor:pointer}'
            . '.sheet{width:210mm;height:297mm;margin:10px auto;background:#fff;display:flex;flex-direction:column;align-items:center;justify-content:center;page-break-after:always;box-shadow:0 2px 12px rgba(0,0,0,.15);position:relative}'
            . '.grid{display:grid}.cut{position:relative}.cut svg{display:block;width:100%;height:100%}'
            . '.cm{position:absolute;display:block;background:#111;pointer-events:none}'
            . '.tl-h,.tr-h,.bl-h,.br-h{height:0.18mm;width:2.6mm}.tl-v,.tr-v,.bl-v,.br-v{width:0.18mm;height:2.6mm}'
            . '.tl-h{top:-0.09mm;left:-3.4mm}.tl-v{left:-0.09mm;top:-3.4mm}.tr-h{top:-0.09mm;right:-3.4mm}.tr-v{right:-0.09mm;top:-3.4mm}'
            . '.bl-h{bottom:-0.09mm;left:-3.4mm}.bl-v{left:-0.09mm;bottom:-3.4mm}.br-h{bottom:-0.09mm;right:-3.4mm}.br-v{right:-0.09mm;bottom:-3.4mm}'
            . '.bar select{font:inherit;padding:8px 10px;border-radius:10px;border:0}'
            . '.foot{position:absolute;bottom:5mm;margin:0;font-size:8pt;color:#8A8577}'
            . '@media print{body{background:#fff}.bar{display:none}.sheet{margin:0;box-shadow:none}}</style></head><body>'
            . '<div class="bar">' . count($members) . ' × ' . htmlspecialchars($title, ENT_QUOTES)
            . ' <select aria-label="Design" onchange="var u=new URL(location.href);u.searchParams.set(\'tpl\',this.value);location.href=u.toString()">'
            // 3 Dec 2026 (mc1): with ap_card_role_auto ON, '' draws each member's role design (ApTpl::ROLE_DESIGNS)
            . '<option value="">' . (ApTpl::roleAuto() ? 'भूमिकाअनुसार ५ डिजाइन · By role (5 designs)'
                : 'Office default design (' . htmlspecialchars($defName[$dflt] ?? $dflt, ENT_QUOTES) . ')') . '</option>'
            . implode('', array_map(static fn(string $k, string $l): string => '<option value="' . $k . '"' . ($k === $tpl ? ' selected' : '') . '>' . htmlspecialchars($l, ENT_QUOTES) . '</option>', array_keys($designs), $designs))
            . '</select> <button onclick="window.print()">🖨 Print</button></div>'
            . implode('', $pages) . '</body></html>';
    }

    /* =================================================================
     *  One A4 PDF: ID card front + back, visiting card front + back
     * ================================================================= */

    /**
     * A print-ready A4 page (PDF bytes): all four faces at true size (CR80
     * 54 × 85.6 mm, visiting card 88.9 × 50.8 mm), each a 300 dpi picture
     * from the same scene as the PNG, with crop marks. Print at 100 %.
     *
     * @param array<string, mixed> $m AgentPro::member()
     */
    public static function pdf(array $m, string $variant = ''): string
    {
        require_once __DIR__ . '/pdf.php';
        $m   = self::prepare($m);
        $pdf = new Pdf();                                    // A4 portrait, points, top-left origin
        $pt  = 72 / 25.4;
        $W   = $pdf->width();
        $H   = $pdf->height();
        $co  = $m['company'];
        $dpi = 300 / 25.4 / self::UNITS_PER_MM;              // px per scene unit at 300 dpi
        // The PDF's standard fonts are Latin-1 only: common punctuation is spelled out, the rest dropped.
        $latin = static fn(string $v): string => trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\x20-\x7E]+/', ' ',
            strtr($v, ['–' => '-', '—' => '-', '·' => '-', '×' => 'x', '’' => "'", '‘' => "'", '“' => '"', '”' => '"', '₹' => 'Rs ']))));
        $navy = [19, 34, 79];
        $gold = [201, 151, 58];
        $mute = [93, 102, 128];

        // Letterhead: the logo on white, the legal name, CIN, who these cards are for.
        $pdf->rect(0, 0, $W, 74, [255, 255, 255], true);
        $logo = self::assetFile(self::LOGO);
        if ($logo !== '') {
            $pdf->image($logo, 30, 12, 96, 96 * 228 / 439);
        }
        [$w1, $w2] = self::wordmark($co);
        $pdf->text(138, 32, $latin(trim($w1 . ' ' . str_replace('  ', ' ', $w2))), 15, 'F2', $navy);
        $pdf->text(138, 48, $latin(trim(self::regLine($co) . '   ·   ' . ($co['address'] ?? ''), ' ·')), 7.5, 'F1', $mute);
        $who = $latin((string) $m['name']);
        $pdf->text(138, 63, 'ID card + visiting card' . ($who !== '' ? '  -  ' . $who : '') . '  -  '
            . self::codeLabel($m) . ' ' . ($m['idNo'] !== '' ? $m['idNo'] : 'PENDING'), 9, 'F2', $gold);
        $pdf->rect(0, 74, $W, 3, $navy, true);

        $marks = static function (float $x, float $y, float $w, float $h) use ($pdf): void {
            foreach ([[$x, $y], [$x + $w, $y], [$x, $y + $h], [$x + $w, $y + $h]] as [$mx, $my]) {
                $pdf->line($mx - 14, $my, $mx - 4, $my, [120, 120, 120], 0.4);
                $pdf->line($mx + 4, $my, $mx + 14, $my, [120, 120, 120], 0.4);
                $pdf->line($mx, $my - 14, $mx, $my - 4, [120, 120, 120], 0.4);
                $pdf->line($mx, $my + 4, $mx, $my + 14, [120, 120, 120], 0.4);
            }
        };
        $pair = function (string $kind, float $y, float $wmm, float $hmm, float $gapPt) use ($pdf, $pt, $W, $m, $dpi, $marks, $mute, $variant): float {
            $w = $wmm * $pt;
            $h = $hmm * $pt;
            $x = ($W - (2 * $w + $gapPt)) / 2;
            foreach (['front', 'back'] as $i => $face) {
                $cx = $x + $i * ($w + $gapPt);
                $marks($cx, $y, $w, $h);
                $pdf->imageFromString(self::cachedPng($m, $kind . '-' . $face, $variant, $dpi), $cx, $y, $w, $h);
                $pdf->textCenter($cx, $cx + $w, $y + $h + 18, ($kind === 'id' ? 'ID card' : 'Visiting card') . ' - ' . $face
                    . '  (' . rtrim(rtrim(number_format($wmm, 1), '0'), '.') . ' x ' . rtrim(rtrim(number_format($hmm, 1), '0'), '.') . ' mm)', 8, 'F1', $mute);
            }
            return $y + $h + 18;
        };

        $y = $pair('id', 104, 54.0, 85.6, 56);
        $y = $pair('vc', $y + 36, 88.9, 50.8, 30);

        // How to print, and where the QR leads.
        $y += 30;
        $pdf->roundedRect(36, $y, $W - 72, 92, 8, [246, 244, 238], true);
        $lines = [
            'Print this page at 100% / "Actual size" on A4 (never "Fit to page"), then cut on the crop marks.',
            'Paste each front to its back (or print on card stock and laminate). Fronts and backs are in the same order.',
            'The left QR on the ID card back opens ' . $latin(preg_replace('#^https?://(www\.)?#', '', appUrl('id.php')) ?? '') . ' - it shows whether this card is valid today.',
            'KYC: ' . (self::kycVerified($m) ? 'verified (red seal printed).'
                : (self::kycRejected($m) ? 'NOT verified - the office refused the ID; the card says "KYC NOT VERIFIED".'
                : 'pending - the card says "KYC PENDING" until the office verifies the ID.'))
                . '   Valid till: ' . ($m['validUntil'] !== '' ? date('d M Y', (int) strtotime((string) $m['validUntil'])) : '-') . '.',
        ];
        foreach ($lines as $i => $ln) {
            $pdf->text(50, $y + 22 + $i * 18, $ln, 8.5, 'F1', [40, 46, 66]);
        }
        $pdf->rect(0, $H - 34, $W, 34, $navy, true);
        $pdf->textCenter(0, $W, $H - 14, $latin(($co['legal'] ?? '') . '  -  CEO & Director: ' . ($co['ceo'] ?? '') . '  -  24x7 ' . ($co['phone247'] ?? '')
            . '  -  www.' . self::web($co)), 8.5, 'F1', [255, 255, 255]);
        return $pdf->output();
    }

    /* =================================================================
     *  19 Nov 2026 (CD-1) — A4 print sheets and the render cache
     * ================================================================= */

    /**
     * An A4 print sheet (PDF bytes) for ONE member at true size with crop marks:
     *   'id' — 4 ID cards (2 × 2), page 1 fronts, page 2 backs with the columns
     *          mirrored so a long-edge duplex print lands each back behind its front;
     *   'vc' — 10 visiting cards (2 × 5), fronts then backs the same way.
     * Each card is the 300 dpi picture of the same scene as the PNG.
     */
    public static function sheetPdf(array $m, string $kind = 'id', string $variant = ''): string
    {
        require_once __DIR__ . '/pdf.php';
        $m   = self::prepare($m);
        $kind = $kind === 'vc' ? 'vc' : 'id';
        $pdf = new Pdf();
        $pt  = 72 / 25.4;
        $W   = $pdf->width();
        $H   = $pdf->height();
        $dpi = 300 / 25.4 / self::UNITS_PER_MM;
        [$cols, $rows, $wmm, $hmm, $gapMm] = $kind === 'id' ? [2, 2, 54.0, 85.6, 12.0] : [2, 5, 88.9, 50.8, 5.0];
        $w = $wmm * $pt;
        $h = $hmm * $pt;
        $g = $gapMm * $pt;
        $x0 = ($W - ($cols * $w + ($cols - 1) * $g)) / 2;
        $y0 = ($H - ($rows * $h + ($rows - 1) * $g)) / 2 + ($kind === 'id' ? 8 : 4);
        $mk = min(10.0, $g / 2 - 2);                         // crop-mark length: never into the next card
        $grey = [120, 120, 120];
        $latin = static fn(string $v): string => trim((string) preg_replace('/[^\x20-\x7E]+/', ' ', strtr($v, ['·' => '-', '×' => 'x', '—' => '-'])));
        $style = $kind === 'id' ? self::idStyle($variant) : self::vcStyle($variant);
        // Each face is embedded ONCE and placed 4 / 10 times (Pdf::image() reuses the
        // XObject of a file path it has seen): the visiting-card sheet was ~1.6 MB with
        // the picture repeated. Both temp files live until the PDF is written, so a
        // recycled temp name can never alias the other face.
        $tmpFiles = [];
        foreach (['front', 'back'] as $pi => $face) {
            if ($pi > 0) {
                $pdf->newPage();
            }
            $img = self::cachedPng($m, $kind . '-' . $face, $variant, $dpi);
            $tmp = tempnam(sys_get_temp_dir(), 'shgcard');
            $imgFile = ($tmp !== false && @file_put_contents($tmp, $img) === strlen($img)) ? $tmp : '';
            if ($tmp !== false) {
                $tmpFiles[] = $tmp;
            }
            for ($r = 0; $r < $rows; $r++) {
                for ($c = 0; $c < $cols; $c++) {
                    $cc = $face === 'back' ? $cols - 1 - $c : $c;   // mirrored for duplex
                    $x = $x0 + $cc * ($w + $g);
                    $y = $y0 + $r * ($h + $g);
                    foreach ([[$x, $y], [$x + $w, $y], [$x, $y + $h], [$x + $w, $y + $h]] as [$mx, $my]) {
                        $pdf->line($mx - 2 - $mk, $my, $mx - 2, $my, $grey, 0.35);
                        $pdf->line($mx + 2, $my, $mx + 2 + $mk, $my, $grey, 0.35);
                        $pdf->line($mx, $my - 2 - $mk, $mx, $my - 2, $grey, 0.35);
                        $pdf->line($mx, $my + 2, $mx, $my + 2 + $mk, $grey, 0.35);
                    }
                    if ($imgFile !== '') {
                        $pdf->image($imgFile, $x, $y, $w, $h, true);
                    } else {
                        $pdf->imageFromString($img, $x, $y, $w, $h);
                    }
                }
            }
            $who = $latin((string) ($m['name'] ?? '')) . (($m['idNo'] ?? '') !== '' ? '  -  ' . $m['idNo'] : '');
            $pdf->textCenter(0, $W, 22, ($kind === 'id' ? 'ID cards' : 'Visiting cards') . '  -  ' . $face . '  -  ' . $who . '  -  design: ' . $style, 8.5, 'F2', [19, 34, 79]);
            $pdf->textCenter(0, $W, $H - 12, 'Print at 100% / Actual size on A4 (never Fit to page). ' . ($kind === 'id' ? '54 x 85.6 mm' : '88.9 x 50.8 mm')
                . '. Page 2 is the back: print double-sided, flip on the long edge, cut on the marks.', 7.5, 'F1', [93, 102, 128]);
        }
        try {
            return $pdf->output();
        } finally {
            foreach ($tmpFiles as $t) {
                @unlink($t);
            }
        }
    }

    /** Bump when a design changes, so every cached picture is drawn again. */
    private const RENDER_VER = 'mc3-20261203';            // 3 Dec 2026 (mc3): long titles end in "…" (was mc2: the role card family)

    /** Where rendered card pictures are kept (under tickets/, which nginx never serves). */
    private static function cacheDir(): string
    {
        $dir = (defined('TICKET_PATH') ? TICKET_PATH : sys_get_temp_dir()) . '/apcard';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        return $dir;
    }

    /** A fingerprint of everything a scene draws (text, colours, the photo file as it is now). */
    public static function sceneHash(ApScene $s, float $pxPerUnit): string
    {
        $files = [];
        foreach ($s->ops as $op) {
            if (($op['t'] === 'image' || $op['t'] === 'art') && is_string($op['abs'] ?? null) && is_file($op['abs'])) {
                $files[] = $op['abs'] . ':' . (int) @filemtime($op['abs']) . ':' . (int) @filesize($op['abs']);
            }
        }
        return hash('sha256', self::RENDER_VER . '|' . $pxPerUnit . '|' . $s->w . 'x' . $s->h . '|' . serialize($s->ops) . '|' . implode(',', $files));
    }

    /**
     * The PNG of one side, from the cache when nothing on it has changed (member +
     * side + design + a hash of the drawn data), else drawn now and kept. Older
     * pictures of the same member / side / design / size are removed. With
     * ap_card_cache off it simply draws.
     */
    public static function cachedPng(array $m, string $side, string $variant = '', float $pxPerUnit = 2.0): string
    {
        $scene = self::scene($m, $side, $variant);
        $id = (int) ($m['id'] ?? 0);
        if ($id <= 0 || !Settings::getBool('ap_card_cache', true)) {
            return self::png($scene, $pxPerUnit);
        }
        $design = ApTpl::pick(self::prepare($m), $variant);
        $style = $design !== null ? 'tpl' . $design['tpl']
            : (str_starts_with($side, 'id-') ? self::idStyle($variant) : self::vcStyle($variant));
        $dir   = self::cacheDir();
        $stem  = 'm' . $id . '-' . $side . '-' . $style . '-s' . (int) round($pxPerUnit * 1000) . '-';
        $file  = $dir . '/' . $stem . substr(self::sceneHash($scene, $pxPerUnit), 0, 32) . '.png';
        if (is_file($file)) {
            $bin = (string) @file_get_contents($file);
            if (str_starts_with($bin, "\x89PNG")) {
                return $bin;
            }
        }
        $bin = self::png($scene, $pxPerUnit);
        if (is_dir($dir) && is_writable($dir)) {
            foreach (glob($dir . '/' . $stem . '*.png') ?: [] as $old) {
                @unlink($old);
            }
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $bin) === strlen($bin)) {
                @rename($tmp, $file);
            } else {
                @unlink($tmp);
            }
        }
        return $bin;
    }

    /**
     * Draw (into the cache) every face of every design for one member, so the
     * office's print / download is instant. Called after a card is first shown
     * (the response is already sent) and wherever a member gets an ID.
     *
     * @return int faces drawn or found fresh
     */
    public static function prerender(array $m, float $pxPerUnit = 2.0, bool $force = false): int
    {
        $id = (int) ($m['id'] ?? 0);
        if (!Settings::getBool('ap_card_prerender', true) || $id <= 0) {
            return 0;
        }
        $m = self::prepare($m);
        // Fix pass (19 Nov): one warm-up per member and data version, never a burst of
        // them. The six card images of one page each end in a warm-up call: the first
        // takes the lock, the rest return at once; once done, a marker keyed on the
        // member's data + the office's design settings makes every later call free.
        $key = '';
        $dir = Settings::getBool('ap_card_cache', true) ? self::cacheDir() : '';
        if (!$force && $dir !== '') {
            try {
                // id-front carries the photo file's time + size, vc-back the QR setting.
                $key = substr(hash('sha256', self::RENDER_VER . '|' . $pxPerUnit . '|' . serialize($m) . '|'
                    . self::sceneHash(self::scene($m, 'id-front', 'royal'), $pxPerUnit) . '|'
                    . self::sceneHash(self::scene($m, 'vc-back', 'royal'), $pxPerUnit) . '|'
                    . self::idStyle('') . '|' . self::vcStyle('') . '|' . (Settings::getBool('ap_card_prerender_print', true) ? 'p' : '')
                    . '|' . serialize(ApTpl::designFor($id)) . '|' . (ApTpl::roleAuto() ? 'r' : '')), 0, 24);
            } catch (Throwable $e) {
                $key = '';
            }
            if ($key !== '' && is_file($dir . '/m' . $id . '-warm-' . $key . '.ok')) {
                return 0;
            }
        }
        $lock = $dir !== '' ? @fopen($dir . '/m' . $id . '-warm.lock', 'c') : false;
        if ($lock !== false && !flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return 0;                                       // another request is warming this member now
        }
        $n = 0;
        try {
            $jobs = [];
            foreach (self::VARIANTS as $v) {
                foreach (self::SIDES as $side) {
                    $jobs[] = [$side, $v, $pxPerUnit];
                }
            }
            // The A4 sheets and the 4-face PDF use 300 dpi pictures: warm the office's
            // default design at that size too (4 more faces), so the first print is quick.
            if (Settings::getBool('ap_card_prerender_print', true)) {
                $print = 300 / 25.4 / self::UNITS_PER_MM;
                foreach (self::SIDES as $side) {
                    $jobs[] = [$side, '', $print];
                }
            }
            foreach ($jobs as [$side, $v, $scale]) {
                try {
                    self::cachedPng($m, $side, $v, $scale);
                    $n++;
                } catch (Throwable $e) {
                    Logger::warning('apcard prerender failed: ' . $e->getMessage(), ['member' => $id, 'side' => $side, 'v' => $v], 'agent');
                }
            }
            if ($key !== '' && $n === count($jobs)) {
                foreach (glob($dir . '/m' . $id . '-warm-*.ok') ?: [] as $old) {
                    @unlink($old);
                }
                @file_put_contents($dir . '/m' . $id . '-warm-' . $key . '.ok', (string) time());
            }
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
        return $n;
    }

    /* =================================================================
     *  Links that work outside a signed-in browser (WhatsApp fetches them)
     * ================================================================= */

    public static function sig(int $adminId, string $side, int $exp): string
    {
        return substr(hash_hmac('sha256', 'apcard|' . $adminId . '|' . $side . '|' . $exp, APP_KEY), 0, 32);
    }

    /**
     * $side: one of SIDES (a PNG), 'pdf' (the A4 page with all four faces), or
     * 'sheet-id' / 'sheet-vc' (19 Nov 2026: the A4 print sheet, 4 ID / 10 visiting
     * cards). $variant (royal | modern | heritage | portrait) picks a design; '' =
     * the office's default. The design is not part of the signature: the same
     * person's card in another colour is no secret.
     */
    public static function signedUrl(int $adminId, string $side, int $ttl = 86400, string $variant = ''): string
    {
        if (!in_array($side, self::SIDES, true) && !in_array($side, ['pdf', 'sheet-id', 'sheet-vc'], true)) {
            throw new RuntimeException('Unknown card side.');
        }
        $exp = time() + max(60, $ttl);
        // A new photo / code must reach WhatsApp's cache too: the version is part of the link.
        $ver = (int) Database::scalar('SELECT photo_ver FROM ap_members WHERE admin_id = :a', ['a' => $adminId], 1);
        $what = match (true) {
            $side === 'pdf'             => '&pdf=1',
            str_starts_with($side, 'sheet-') => '&sheet=a4&kind=' . substr($side, 6) . '&format=pdf',
            default                     => '&s=' . $side,
        };
        $v = strtolower(trim($variant));
        return appUrl('api/agentpro-card.php?m=' . $adminId . $what . '&e=' . $exp . '&v=' . $ver
            . '&k=' . self::sig($adminId, $side, $exp)
            . (in_array($side, self::SIDES, true) ? '&f=png' : '')
            . (isset(self::ID_STYLES[$v]) ? '&variant=' . $v : ''));
    }

    public static function checkSig(int $adminId, string $side, int $exp, string $key): bool
    {
        return $exp >= time() && $key !== '' && hash_equals(self::sig($adminId, $side, $exp), $key);
    }
}
