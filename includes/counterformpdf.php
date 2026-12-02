<?php
/**
 * includes/counterformpdf.php — the owner's two A4 forms as a real, downloadable PDF (cc2, owner 2 Dec 2026:
 * "form pani download garda milos").
 *
 *   CounterFormPdf::counter($data, $opt)   DAILY COUNTER ACCOUNT / दैनिक काउन्टर हिसाब
 *   CounterFormPdf::ho($data, $opt)        DAILY COLLECTION REPORT / दैनिक संकलन विवरण
 *
 * $data is ALWAYS CounterForm::normalize() / hoNormalize() output, so every total on the PDF is the
 * server's arithmetic, never a figure the phone sent. $opt: demo(bool) = the "DEMO / नमूना" stamp and
 * watermark, blank(bool) = no figure at all. Same layout as SHariGlobal_Daily_*_with_Demo.pdf and the
 * HTML sheet (includes/counterformview.php).
 *
 * Text: Latin in Poppins (embedded), Devanagari in Noto Sans Devanagari shaped by HarfBuzz (DevShape),
 * the same engine the ticket and chalani PDFs use. A string mixing both is drawn run by run.
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/counterform.php';
if (is_file(INCLUDE_PATH . '/devshape.php')) {
    require_once INCLUDE_PATH . '/devshape.php';
}

final class CounterFormPdf
{
    private const NV   = [19, 40, 79];
    private const OR   = [243, 112, 33];
    private const BL   = [36, 87, 179];
    private const INK  = [27, 63, 158];
    private const LN   = [169, 184, 208];
    private const SOFT = [237, 242, 250];
    private const PEACH = [255, 246, 238];
    private const MUTE = [90, 103, 128];
    private const WHITE = [255, 255, 255];
    private const RED  = [217, 43, 43];

    private const M = 22.0;      // page margin (pt)
    private const W = 551.28;    // 595.28 - 2M

    private Pdf $pdf;
    private string $dev = '';     // Devanagari CID key ('' = none)
    private string $latB = 'F2';  // bold Latin
    private string $latR = 'F1';  // regular Latin
    private bool $latCid = false;

    private function __construct()
    {
        $this->pdf = new Pdf();
        $dir = dirname(__DIR__) . '/assets/fonts/';
        if (is_file($dir . 'NotoSansDevanagari.ttf')) {
            $this->pdf->registerTTF($dir . 'NotoSansDevanagari.ttf', 'F7');
            $this->dev = 'F7';
        }
        if (is_file($dir . 'Poppins-Bold.ttf') && is_file($dir . 'Poppins-Medium.ttf')) {
            $this->pdf->registerTTF($dir . 'Poppins-Bold.ttf', 'F9');
            $this->pdf->registerTTF($dir . 'Poppins-Medium.ttf', 'F10');
            $this->latB = 'F9';
            $this->latR = 'F10';
            $this->latCid = true;
        }
    }

    /* ------------------------------------------------------------------ text */

    private static function isDev(int $cp): bool
    {
        return ($cp >= 0x0900 && $cp <= 0x097F) || ($cp >= 0xA8E0 && $cp <= 0xA8FF) || ($cp >= 0x1CD0 && $cp <= 0x1CFF)
            || $cp === 0x200C || $cp === 0x200D;
    }

    /** The text cut into [font, string, fakeBold] runs. @return list<array{0:string,1:string,2:bool}> */
    private function runs(string $s, bool $bold): array
    {
        $out = [];
        $cur = null;
        $buf = '';
        $latin = $bold ? $this->latB : $this->latR;
        foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            $cp = mb_ord($ch, 'UTF-8');
            if ($cp === 0x20 && $cur !== null) {          // a space stays with the run it is in
                $buf .= $ch;
                continue;
            }
            if (self::isDev($cp) && $this->dev !== '') {
                $f = $this->dev;
            } elseif ($this->latCid ? $this->pdf->hasGlyph($latin, $cp) : $cp < 0x80) {
                $f = $latin;
            } elseif ($this->dev !== '' && $this->pdf->hasGlyph($this->dev, $cp)) {
                $f = $this->dev;
            } elseif ($cp < 0x80) {
                $f = $bold ? 'F2' : 'F1';
            } else {
                $ch = match ($cp) { 0x2212, 0x2013, 0x2014 => '-', 0x00D7 => 'x', 0x20B9 => 'Rs', default => '?' };
                $f = $this->latCid ? $latin : ($bold ? 'F2' : 'F1');
            }
            if ($f !== $cur && $cur !== null) {
                $out[] = [$cur, $buf, $bold && $cur === $this->dev];
                $buf = '';
            }
            $cur = $f;
            $buf .= $ch;
        }
        if ($cur !== null && $buf !== '') {
            $out[] = [$cur, $buf, $bold && $cur === $this->dev];
        }
        return $out;
    }

    private function cid(string $font): bool
    {
        return $font === $this->dev || ($this->latCid && ($font === $this->latB || $font === $this->latR));
    }

    private function width(string $s, float $size, bool $bold = false): float
    {
        $w = 0.0;
        foreach ($this->runs($s, $bold) as [$f, $t]) {
            $w += $this->cid($f) ? $this->pdf->textWidthCID($t, $size, $f) : $this->pdf->textWidth($t, $size, $f);
        }
        return $w;
    }

    /** Draw text; $align l / c / r inside [$x, $x2]. */
    private function t(float $x, float $y, string $s, float $size, bool $bold = false, array $rgb = self::NV, string $align = 'l', float $x2 = 0.0): void
    {
        if (trim($s) === '') {
            return;
        }
        $w = $this->width($s, $size, $bold);
        if ($align === 'c') {
            $x = $x + (($x2 - $x) - $w) / 2;
        } elseif ($align === 'r') {
            $x = $x2 - $w;
        }
        foreach ($this->runs($s, $bold) as [$f, $t, $fake]) {
            if ($this->cid($f)) {
                $this->pdf->textCID($x, $y, $t, $size, $f, $rgb);
                if ($fake) {
                    $this->pdf->textCID($x + 0.28, $y, $t, $size, $f, $rgb);   // no Bold Devanagari face: a second pass
                }
                $x += $this->pdf->textWidthCID($t, $size, $f);
            } else {
                $this->pdf->text($x, $y, $t, $size, $f, $rgb);
                $x += $this->pdf->textWidth($t, $size, $f);
            }
        }
    }

    /** Shrink a value until it fits the box. */
    private function fit(string $s, float $size, float $maxW, bool $bold = false): float
    {
        while ($size > 6 && $this->width($s, $size, $bold) > $maxW) {
            $size -= 0.5;
        }
        return $size;
    }

    /** A filled-in value (the "ink"), centred in [$x, $x2]. */
    private function v(float $x, float $x2, float $y, string $s, float $size = 11.0, string $align = 'c', array $rgb = self::INK): void
    {
        if (trim($s) === '') {
            return;
        }
        $size = $this->fit($s, $size, ($x2 - $x) - 4);
        $this->t($align === 'l' ? $x + 4 : $x, $y, $s, $size, false, $rgb, $align, $align === 'r' ? $x2 - 4 : $x2);
    }

    /* ------------------------------------------------------------------ shapes */

    private function box(float $x, float $y, float $w, float $h, array $stroke = self::LN, ?array $fill = null, float $lw = 0.8, float $r = 4.0): void
    {
        if ($fill !== null) {
            $this->pdf->roundedRect($x, $y, $w, $h, $r, $fill, true);
        }
        $this->pdf->setLineWidth($lw);
        $this->pdf->roundedRect($x, $y, $w, $h, $r, $stroke, false);
    }

    private function cell(float $x, float $y, float $w, float $h, ?array $fill = null): void
    {
        if ($fill !== null) {
            $this->pdf->rect($x, $y, $w, $h, $fill, true);
        }
        $this->pdf->setLineWidth(0.7);
        $this->pdf->rect($x, $y, $w, $h, self::LN, false);
    }

    private static function money(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        $f = (float) $v;
        $neg = $f < 0;
        $f = abs($f);
        $int = (string) (int) floor($f + 0.0000001);
        $dec = round($f - floor($f), 2);
        $last3 = substr($int, -3);
        $rest = substr($int, 0, -3);
        $g = $rest !== '' ? preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) . ',' . $last3 : $last3;
        return ($neg ? '-' : '') . $g . ($dec > 0 ? substr(number_format($dec, 2), 1) : '');
    }

    private static function date(string $iso): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m) === 1 ? $m[3] . ' / ' . $m[2] . ' / ' . $m[1] : '';
    }

    private function header(string $sub, bool $demo): float
    {
        $p = $this->pdf;
        $M = self::M;
        if ($demo) {
            $this->t($M, 330, 'नमूना', 150, false, [253, 233, 233], 'c', $M + self::W);
        }
        $logo = dirname(__DIR__) . '/assets/img/logo-mark.png';
        if (is_file($logo)) {
            $p->image($logo, $M, 20, 92, 48);
        }
        $x2 = $M + self::W;
        $this->t($M, 20, '॥ ॐ नमो भगवते वासुदेवाय नमः ॥', 8, false, self::OR, 'c', $x2);
        $a = 'S HARI ';
        $b = 'GLOBAL';
        $c = ' PVT LTD';
        $wa = $this->width($a, 22, true);
        $wb = $this->width($b, 22, true);
        $wc = $this->width($c, 22, true);
        $x = $M + (self::W - $wa - $wb - $wc) / 2;
        $this->t($x, 31, $a, 22, true, self::NV);
        $this->t($x + $wa, 31, $b, 22, true, self::OR);
        $this->t($x + $wa + $wb, 31, $c, 22, true, self::NV);
        $this->t($M, 60, $sub, 8.6, true, self::NV, 'c', $x2);
        if ($demo) {
            $this->box($x2 - 92, 18, 92, 34, self::RED, self::WHITE, 1.8, 5);
            $this->t($x2 - 92, 22, 'DEMO / नमूना', 12, true, self::RED, 'c', $x2);
            $this->t($x2 - 92, 38, 'यसरी भर्नुहोस्', 8.5, true, self::RED, 'c', $x2);
        }
        return 78.0;
    }

    private function title(float $y, string $en, string $ne): float
    {
        $M = self::M;
        $this->pdf->roundedRect($M, $y, self::W, 24, 4, self::OR, true);
        $this->pdf->roundedRect($M + 6, $y, self::W - 6, 24, 4, self::NV, true);
        $this->pdf->rect($M + 6, $y, 6, 24, self::NV, true);
        $s1 = $en . ' / ';
        $w1 = $this->width($s1, 11.5, true);
        $w2 = $this->width($ne, 11.5, true);
        $x = $M + (self::W - $w1 - $w2) / 2;
        $this->t($x, $y + 6, $s1, 11.5, true, self::WHITE);
        $this->t($x + $w1, $y + 6, $ne, 11.5, true, [255, 154, 82]);
        return $y + 32;
    }

    private function sec(float $x, float $y, float $w, string $en, string $ne): float
    {
        $this->pdf->rect($x, $y, 3.5, 14, self::OR, true);
        $this->t($x + 9, $y + 1.5, $en . ' ', 9.5, true, self::NV);
        $this->t($x + 9 + $this->width($en . ' ', 9.5, true), $y + 1.5, '/ ' . $ne, 9.5, true, self::BL);
        $this->pdf->line($x, $y + 16.5, $x + $w, $y + 16.5, self::NV, 0.7);
        return $y + 22;
    }

    /** Label box with the value under the label. */
    private function field(float $x, float $y, float $w, float $h, string $label, string $value, ?string $small = null): void
    {
        $this->box($x, $y, $w, $h);
        $this->t($x + 7, $y + 5, $label, 8.5, true);
        if ($small !== null && $small !== '') {
            $this->t($x, $y + 5, $small, 7, false, self::OR, 'r', $x + $w - 6);
        }
        $this->v($x, $x + $w, $y + 19, $value, 11.5);
    }

    private function handover(float $y, array $d, bool $blank): float
    {
        $M = self::M;
        $w = (self::W - 12) / 2;
        foreach ([['given', 'CASH GIVEN BY', 'पैसा दिने', self::BL, self::SOFT], ['received', 'CASH RECEIVED BY', 'पैसा लिने', self::OR, [255, 244, 234]]] as $i => [$k, $en, $ne, $acc, $bg]) {
            $x = $M + $i * ($w + 12);
            $h = 86;
            $this->box($x, $y, $w, $h);
            $this->pdf->rect($x + 0.8, $y + 0.8, $w - 1.6, 18, $bg, true);
            $this->pdf->rect($x + 0.8, $y + 0.8, 3.5, 18, $acc, true);
            $this->t($x + 9, $y + 4.5, $en . ' / ', 9, true, self::NV);
            $this->t($x + 9 + $this->width($en . ' / ', 9, true), $y + 4.5, $ne, 9, true, $acc);
            $p = is_array($d[$k] ?? null) ? $d[$k] : [];
            $rows = [['Name / नाम:', (string) ($p['name'] ?? '')], ['Amount / रकम ₹:', $blank ? '' : (($p['amount'] ?? null) !== null ? self::money($p['amount']) . '/-' : '')], ['Signature / सही:', '']];
            foreach ($rows as $j => [$label, $val]) {
                $ly = $y + 27 + $j * 19;
                $lw = $this->width($label, 8.6, true);
                $this->t($x + 8, $ly, $label, 8.6, true);
                $this->pdf->line($x + 12 + $lw, $ly + 12, $x + $w - 8, $ly + 12, self::NV, 0.7);
                $this->v($x + 12 + $lw, $x + $w - 8, $ly - 1, $val, 10.5, 'l');
            }
        }
        return $y + 94;
    }

    private function footer(float $y, string $s): void
    {
        $this->t(self::M, max(812.0, $y + 8), $s, 7.6, true, self::MUTE, 'c', self::M + self::W);
    }

    /* ================================================================== the counter account */

    /** @param array<string,mixed> $d CounterForm::normalize() data */
    public static function counter(array $d, array $opt = []): string
    {
        $me = new self();
        $me->drawCounter($d, (bool) ($opt['demo'] ?? false), (bool) ($opt['blank'] ?? false));
        return $me->pdf->output();
    }

    private function drawCounter(array $d, bool $demo, bool $blank): void
    {
        $M = self::M;
        $W = self::W;
        $n = static fn(mixed $v): string => $blank ? '' : self::money($v);
        $y = $this->header('shreehariglobal.in  |  HO: ' . CounterForm::HO_PHONE . '  |  WhatsApp: ' . CounterForm::WA_PHONE, $demo);
        $y = $this->title($y, 'DAILY COUNTER ACCOUNT', 'दैनिक काउन्टर हिसाब');

        $buses = array_slice(CounterForm::buses(), 0, 6);
        $nb = max(1, count($buses));
        $bw = ($W - ($nb - 1) * 8) / $nb;
        foreach ($buses as $i => $b) {
            $x = $M + $i * ($bw + 8);
            $this->box($x, $y, $bw, 22);
            $this->pdf->setLineWidth(1);
            $this->pdf->rect($x + 8, $y + 5.5, 11, 11, self::NV, false);
            if (!$blank && ($d['bus'] ?? '') === $b['code']) {
                $this->pdf->line($x + 10, $y + 11, $x + 13, $y + 14.5, self::INK, 1.8);
                $this->pdf->line($x + 13, $y + 14.5, $x + 19.5, $y + 6, self::INK, 1.8);
            }
            $this->t($x + 26, $y + 6, $b['name'], $this->fit($b['name'], 9.5, $bw - 32, true), true);
        }
        $y += 30;

        $cw = ($W - 16) / 3;
        $fields = [
            ['Date / मिति', $blank ? '' : self::date((string) ($d['date'] ?? '')), $blank ? '' : (string) ($d['bs'] ?? '')],
            ['Counter Name / काउन्टर', (string) ($d['counter_name'] ?? ''), null],
            ['Counter Mob. / फोन नं.', (string) ($d['counter_mob'] ?? ''), null],
            ['Bus No. / बस नं.', $blank ? '' : (string) ($d['bus_no'] ?? ''), null],
            ['Driver / चालक', $blank ? '' : (string) ($d['driver'] ?? ''), null],
            ['Ticket No. / टिकट नं.', $blank ? '' : (string) ($d['chalani_no'] ?? ''), null],
        ];
        foreach ($fields as $i => [$l, $v, $s]) {
            $this->field($M + ($i % 3) * ($cw + 8), $y + intdiv($i, 3) * 44, $cw, 38, $l, $v, $s);
        }
        $y += 88;

        $y = $this->sec($M, $y, $W, 'PASSENGERS', 'यात्रु विवरण');
        $sw = ($W - 5 * 6) / 6;
        $seats = [['reserved', 'Reserved', 'आरक्षित'], ['online', 'Online', 'अनलाइन'], ['offline', 'Offline', 'अफलाइन'],
            ['sleeper', 'Sleeper', 'स्लीपर'], ['seater', 'Seater', 'सिटर'], ['total', 'TOTAL PAX', 'कुल यात्रु']];
        foreach ($seats as $i => [$k, $en, $ne]) {
            $x = $M + $i * ($sw + 6);
            $tot = $k === 'total';
            $this->box($x, $y, $sw, 50, $tot ? self::OR : self::LN, $tot ? self::PEACH : null);
            $this->t($x, $y + 4, $en, 8.6, true, $tot ? self::OR : self::NV, 'c', $x + $sw);
            $this->t($x, $y + 15, $ne, 7.6, false, $tot ? self::OR : self::MUTE, 'c', $x + $sw);
            $this->v($x, $x + $sw, $y + 29, $n($d['seats'][$k] ?? null), 13);
        }
        $y += 58;

        $y = $this->sec($M, $y, $W, 'FARE', 'भाडा हिसाब');
        $ow = 16;
        $fw = ($W - 4 * $ow) / 5;
        $f = $d['fare'] ?? [];
        $fare = [['pax', 'Passengers', 'यात्रु'], ['rate', 'Fare Rate ₹', 'भाडा दर'], ['gross', 'Gross Fare ₹', 'जम्मा भाडा'],
            ['discount', 'Discount ₹', 'छुट'], ['net', 'NET FARE ₹', 'खुद भाडा']];
        $ops = ['×', '=', '−', '='];
        foreach ($fare as $i => [$k, $en, $ne]) {
            $x = $M + $i * ($fw + $ow);
            $net = $k === 'net';
            $this->box($x, $y, $fw, 46, $net ? [125, 153, 201] : self::LN, $net ? self::SOFT : null);
            $this->t($x, $y + 4, $en, 8.6, true, self::NV, 'c', $x + $fw);
            $this->t($x, $y + 15, $ne, 8.2, true, self::NV, 'c', $x + $fw);
            $this->v($x, $x + $fw, $y + 28, $n($f[$k] ?? null), 12);
            if ($i < 4) {
                $this->t($x + $fw, $y + 15, $ops[$i], 14, true, self::OR, 'c', $x + $fw + $ow);
            }
        }
        $y += 54;

        /* EXPENSES | CASH ACCOUNT */
        $lw = 268.0;
        $rx = $M + $lw + 12;
        $rw = $W - $lw - 12;
        $this->sec($M, $y, $lw, 'EXPENSES', 'खर्च');
        $this->sec($rx, $y, $rw, 'CASH ACCOUNT', 'नगद हिसाब');
        $y += 22;
        $snW = 22.0;
        $amW = 72.0;
        $rh = 23.5;
        $this->pdf->rect($M, $y, $lw, 18, self::NV, true);
        $this->t($M, $y + 4.5, '#', 9, true, self::WHITE, 'c', $M + $snW);
        $this->t($M + $snW, $y + 4.5, 'Expense / खर्च', 9, true, self::WHITE, 'c', $M + $lw - $amW);
        $this->t($M + $lw - $amW, $y + 4.5, 'Amount ₹', 9, true, self::WHITE, 'c', $M + $lw);
        $ty = $y + 18;
        for ($i = 0; $i < CounterForm::EXP_ROWS; $i++) {
            $r = $d['exp'][$i] ?? [];
            $this->cell($M, $ty, $snW, $rh, self::SOFT);
            $this->cell($M + $snW, $ty, $lw - $snW - $amW, $rh);
            $this->cell($M + $lw - $amW, $ty, $amW, $rh);
            $this->t($M, $ty + 7, (string) ($i + 1), 9, true, self::NV, 'c', $M + $snW);
            if (!$blank) {
                $this->v($M + $snW, $M + $lw - $amW, $ty + 5.5, (string) ($r['detail'] ?? ''), 10.5, 'l');
                $this->v($M + $lw - $amW, $M + $lw, $ty + 5.5, self::money($r['amount'] ?? null), 11);
            }
            $ty += $rh;
        }
        $this->cell($M, $ty, $lw - $amW, $rh, self::SOFT);
        $this->cell($M + $lw - $amW, $ty, $amW, $rh);
        $this->t($M, $ty + 7, 'TOTAL / कुल खर्च ₹', 9, true, self::NV, 'r', $M + $lw - $amW - 6);
        $this->v($M + $lw - $amW, $M + $lw, $ty + 5.5, $n($d['exp_total'] ?? null), 11);

        $p = $d['pay'] ?? [];
        $pay = [['cash', 'Cash / नगद ₹', 0], ['online', 'Online / अनलाइन ₹', 0], ['total', 'TOTAL / कुल संकलन ₹', 1], ['discount', 'Discount / छुट ₹', 0],
            ['expenses', '(−) Expenses / खर्च ₹', 0], ['handover', '(−) Handover / हस्तान्तरण ₹', 0], ['left', 'CASH LEFT / बाँकी नगद ₹', 2]];
        $gap = ((18 + 7 * $rh) - 7 * 22) / 6;
        $py = $y;
        $vw = 80.0;
        foreach ($pay as [$k, $label, $kind]) {
            $stroke = $kind === 2 ? self::OR : ($kind === 1 ? [125, 153, 201] : self::LN);
            $this->box($rx, $py, $rw, 22, $stroke, $kind === 1 ? self::SOFT : null, $kind === 2 ? 1.5 : 0.8);
            $this->pdf->line($rx + $rw - $vw, $py + 1, $rx + $rw - $vw, $py + 21, $stroke, 0.7);
            $this->t($rx + 7, $py + 6, $label, 9, true, $kind === 2 ? self::OR : self::NV);
            $this->v($rx + $rw - $vw, $rx + $rw, $py + 5, $n($p[$k] ?? null), 11);
            $py += 22 + $gap;
        }
        $y = $ty + $rh + 8;

        $y = $this->sec($M, $y, $W, 'CASH HANDOVER', 'नगद हस्तान्तरण');
        $y = $this->handover($y, $d, $blank);

        if ($demo) {
            $lines = ['भर्ने तरिका: Online = UPI/बैंकमा आएको पैसा, Cash = हातमा आएको पैसा। Cash Left = Cash − खर्च − हस्तान्तरण।',
                'Discount जानकारीका लागि मात्र हो (Net Fare मा पहिल्यै घटिसकेको)। Total = Net Fare सँग मिल्नुपर्छ।'];
        } else {
            $rules = [];
            try {
                require_once INCLUDE_PATH . '/companyrules.php';
                foreach (CompanyRules::raw('counter') as $rule) {
                    $rules[] = strtr($rule, ['{office}' => CounterForm::HO_PHONE, '{wa}' => CounterForm::WA_PHONE, '{report}' => '']);
                }
            } catch (Throwable $e) {
                $rules = [];
            }
            $dg = ['1' => '१', '2' => '२', '3' => '३', '4' => '४', '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९'];
            $lines = [];
            foreach (array_slice($rules, 0, 6) as $i => $r) {
                $lines[] = strtr((string) ($i + 1), $dg) . '. ' . $r;
            }
        }
        $two = count($lines) > 2 && !$demo;
        $nl = $two ? (int) ceil(count($lines) / 2) : count($lines);
        $bh = 8 + $nl * 11.5;
        $this->box($M, $y, $W, $bh, [246, 201, 166], self::PEACH);
        $this->pdf->rect($M, $y + 1, 3.5, $bh - 2, self::OR, true);
        foreach ($lines as $i => $ln) {
            $col = $two ? $i % 2 : 0;
            $row = $two ? intdiv($i, 2) : $i;
            $cx = $M + 9 + $col * ($W / 2);
            $maxW = ($two ? $W / 2 : $W) - 14;
            $this->t($cx, $y + 5 + $row * 11.5, $ln, $this->fit($ln, 7.8, $maxW, true), true, self::NV);
        }
        $y += $bh + 8;

        $sw2 = ($W - 12) / 2;
        foreach ([['filled_by', 'Counter Incharge / काउन्टर इन्चार्जको सही'], ['checked_by', 'Checked By (HO) / जाँच गर्ने']] as $i => [$k, $label]) {
            $x = $M + $i * ($sw2 + 12);
            $this->box($x, $y, $sw2, 40);
            $this->v($x, $x + $sw2, $y + 6, $blank ? '' : (string) ($d[$k] ?? ''), 12.5);
            $this->t($x, $y + 25, $label, 9, true, self::NV, 'c', $x + $sw2);
        }
        $this->footer($y + 40, $demo ? 'यो नमूना (Demo) हिसाब हो — सबै नाम र रकम उदाहरणका लागि मात्र।'
            : 'यो गोप्य आर्थिक प्रमाण हो — भेटिएमा S Hari Global Pvt. Ltd. (' . CounterForm::HO_PHONE . ' / ' . CounterForm::WA_PHONE . ') मा बुझाउनुहोला।');
    }

    /* ================================================================== the HO collection report */

    /** @param array<string,mixed> $d CounterForm::hoNormalize() data */
    public static function ho(array $d, array $opt = []): string
    {
        $me = new self();
        $me->drawHo($d, (bool) ($opt['demo'] ?? false), (bool) ($opt['blank'] ?? false));
        return $me->pdf->output();
    }

    private function drawHo(array $d, bool $demo, bool $blank): void
    {
        $M = self::M;
        $W = self::W;
        $n = static fn(mixed $v): string => $blank ? '' : self::money($v);
        $y = $this->header('shreehariglobal.in  |  Head Office: Mehsana (' . CounterForm::HO_PHONE . ')', $demo);
        $y = $this->title($y, 'DAILY COLLECTION REPORT', 'दैनिक संकलन विवरण');
        $cw = ($W - 16) / 3;
        $this->field($M, $y, $cw, 38, 'Date / मिति', $blank ? '' : self::date((string) ($d['date'] ?? '')), $blank ? '' : (string) ($d['bs'] ?? ''));
        $this->field($M + $cw + 8, $y, $cw, 38, 'Bus No. / बस नं.', $blank ? '' : (string) ($d['bus_no'] ?? ''));
        $this->field($M + 2 * ($cw + 8), $y, $cw, 38, 'Driver / चालक', $blank ? '' : (string) ($d['driver'] ?? ''));
        $y += 46;

        /* the counter table: the printed rows + any other row that carries a figure */
        $rows = [];
        foreach (($d['rows'] ?? []) as $i => $r) {
            $any = false;
            foreach (['pax', 'cash', 'online', 'expenses', 'handover'] as $k) {
                $any = $any || ($r[$k] ?? null) !== null;
            }
            if ($i < CounterForm::HO_MIN_ROWS || $any || ($r['name'] ?? '') !== '') {
                $rows[] = $r + ['_any' => $any];
            }
        }
        $cols = [['pax', 'Pax', 'यात्रु', 36.0], ['cash', 'Cash', 'नगद ₹', 0.0], ['online', 'Online', 'अनलाइन ₹', 0.0],
            ['expenses', 'Expenses', 'खर्च ₹', 0.0], ['handover', 'Handover', 'हस्तान्तरण ₹', 0.0], ['total', 'Total', 'जम्मा ₹', 0.0]];
        $nmW = 104.0;
        $rest = ($W - $nmW - 36) / 5;
        $rh = min(24.0, 150.0 / max(1, count($rows)));
        $this->pdf->rect($M, $y, $W, 26, self::NV, true);
        $this->t($M, $y + 4, 'Counter', 9.4, true, self::WHITE, 'c', $M + $nmW);
        $this->t($M, $y + 15, 'काउन्टर', 7.4, false, [214, 222, 240], 'c', $M + $nmW);
        $x = $M + $nmW;
        $xs = [];
        foreach ($cols as [$k, $en, $ne, $w]) {
            $w = $w > 0 ? $w : $rest;
            $xs[$k] = [$x, $x + $w];
            $this->t($x, $y + 4, $en, 9.4, true, self::WHITE, 'c', $x + $w);
            $this->t($x, $y + 15, $ne, 7.4, false, [214, 222, 240], 'c', $x + $w);
            $x += $w;
        }
        $y += 26;
        foreach ($rows as $r) {
            $this->cell($M, $y, $nmW, $rh, self::SOFT);
            $this->t($M, $y + ($rh - 10) / 2, (string) ($r['name'] ?? ''), $this->fit((string) ($r['name'] ?? ''), 10, $nmW - 8, true), true, self::NV, 'c', $M + $nmW);
            foreach ($cols as [$k]) {
                [$a, $b] = $xs[$k];
                $this->cell($a, $y, $b - $a, $rh);
                $val = $r[$k] ?? null;
                $s = $blank ? '' : ($val === null ? ($r['_any'] && $k !== 'total' ? '—' : '') : self::money($val));
                $this->v($a, $b, $y + ($rh - 11) / 2, $s, 11);
            }
            $y += $rh;
        }
        $this->pdf->rect($M, $y, $nmW, 26, self::NV, true);
        $this->t($M, $y + 8, 'TOTAL / जम्मा', 9.6, true, self::WHITE, 'r', $M + $nmW - 8);
        foreach ($cols as [$k]) {
            [$a, $b] = $xs[$k];
            $this->cell($a, $y, $b - $a, 26);
            $this->v($a, $b, $y + 7, $n($d['tot'][$k] ?? null), 11.5);
        }
        $y += 34;

        $y = $this->sec($M, $y, $W, 'PASSENGERS BY LOCATION', 'स्थान अनुसार यात्रु');
        $lw = ($W - 6 * 6) / 7;
        $locs = array_slice($d['locs'] ?? [], 0, 6);
        $locs[] = ['name' => 'TOTAL PAX', 'pax' => $d['loc_total'] ?? null, '_tot' => true];
        foreach ($locs as $i => $l) {
            $x = $M + $i * ($lw + 6);
            $tot = !empty($l['_tot']);
            $this->box($x, $y, $lw, 38, $tot ? self::OR : self::LN, $tot ? self::PEACH : null);
            $this->t($x, $y + 4, (string) ($l['name'] ?? ''), $this->fit((string) ($l['name'] ?? ''), 8.6, $lw - 6, true), true, $tot ? self::OR : self::NV, 'c', $x + $lw);
            $this->v($x, $x + $lw, $y + 18, $n($l['pax'] ?? null), 13);
        }
        $y += 46;

        $y = $this->sec($M, $y, $W, 'EXTRA EXPENSES', 'अतिरिक्त खर्च');
        $c1 = $W * 0.46;
        $c3 = $W * 0.28;
        $c2 = $W - $c1 - $c3;
        $this->cell($M, $y, $c1, 18, self::SOFT);
        $this->cell($M + $c1, $y, $c2, 18, self::SOFT);
        $this->cell($M + $c1 + $c2, $y, $c3, 18, self::SOFT);
        $this->t($M + 6, $y + 4.5, 'Expense / खर्च', 9, true);
        $this->t($M + $c1 + 6, $y + 4.5, 'Paid By / खर्च गर्ने', 9, true);
        $this->t($M + $c1 + $c2 + 6, $y + 4.5, 'Amount / रकम ₹', 9, true);
        $y += 18;
        $last = CounterForm::HO_EXP_SHOW - 1;
        foreach (($d['extra'] ?? []) as $i => $x) {
            if (($x['type'] ?? '') !== '' || ($x['by'] ?? '') !== '' || ($x['amount'] ?? null) !== null) {
                $last = max($last, $i);
            }
        }
        $xh = $last >= 2 ? 15.0 : 21.0;          // 3-4 lines: shorter rows, still one page
        for ($i = 0; $i <= $last; $i++) {
            $x = $blank ? [] : ($d['extra'][$i] ?? []);
            $this->cell($M, $y, $c1, $xh);
            $this->cell($M + $c1, $y, $c2, $xh);
            $this->cell($M + $c1 + $c2, $y, $c3, $xh);
            $vs = $xh < 20 ? 9.5 : 10.5;
            $this->v($M, $M + $c1, $y + ($xh - $vs) / 2, (string) ($x['type'] ?? ''), $vs, 'l');
            $this->v($M + $c1, $M + $c1 + $c2, $y + ($xh - $vs) / 2, (string) ($x['by'] ?? ''), $vs, 'l');
            $this->v($M + $c1 + $c2, $M + $W, $y + ($xh - $vs) / 2, self::money($x['amount'] ?? null), $vs);
            $y += $xh;
        }
        $this->t($M, $y + 6, 'TOTAL / जम्मा ₹', 9.4, true, self::NV, 'r', $M + $c1 + $c2 - 8);
        $this->pdf->setLineWidth(1.3);
        $this->pdf->rect($M + $c1 + $c2, $y, $c3, 22, self::NV, false);
        $this->v($M + $c1 + $c2, $M + $W, $y + 5, $n($d['extra_total'] ?? null), 11.5);
        $y += 28;

        $y = $this->sec($M, $y, $W, 'CASH HANDOVER', 'नगद हस्तान्तरण');
        $y = $this->handover($y, $blank ? [] : $d, $blank);

        $y = $this->sec($M, $y, $W, 'SUMMARY', 'सारांश');
        $s = $d['sum'] ?? [];
        $sw = ($W - 16) / 3;
        $sum = [['cash', 'Total Cash / कुल नगद ₹', 0, ''], ['online', 'Total Online / कुल अनलाइन ₹', 0, ''], ['collection', 'TOTAL COLLECTION / कुल संकलन ₹', 1, ''],
            ['expenses', 'Total Expenses / कुल खर्च ₹', 0, ''], ['handover', 'Total Handover / कुल हस्तान्तरण ₹', 0, ''], ['remaining', 'BALANCE / बाँकी रकम ₹', 2, 'संकलन − खर्च − हस्तान्तरण']];
        foreach ($sum as $i => [$k, $label, $kind, $sub]) {
            $x = $M + ($i % 3) * ($sw + 8);
            $by = $y + intdiv($i, 3) * 42;
            $stroke = $kind === 2 ? self::NV : ($kind === 1 ? [125, 153, 201] : self::LN);
            $this->box($x, $by, $sw, 36, $stroke, $kind === 1 ? self::SOFT : ($kind === 2 ? self::PEACH : null), $kind === 2 ? 1.5 : 0.8);
            $this->t($x + 7, $by + 4, $label, $this->fit($label, 8.6, $sw - 12, true), true, $kind === 2 ? self::OR : self::NV);
            if ($sub !== '') {
                $this->t($x + 7, $by + 14, $sub, 7, false, self::MUTE);
            }
            $val = $n($s[$k] ?? null);
            if ($k === 'expenses' && !$blank && ($d['extra_total'] ?? null) !== null && ($d['tot']['expenses'] ?? null) !== null) {
                $val .= '  (' . self::money($d['tot']['expenses']) . ' + ' . self::money($d['extra_total']) . ')';
            }
            $this->v($x, $x + $sw, $by + ($sub !== '' ? 22 : 19), $val, $sub !== '' ? 11.5 : 12);
        }
        $y += 84;

        $sg = $blank ? [] : ($d['sign'] ?? []);
        $w3 = ($W - 16) / 3;
        foreach ([['prepared', 'Prepared By / तयार पार्ने'], ['checked', 'Checked By / जाँच गर्ने'], ['approved', 'Approved By / स्वीकृत गर्ने']] as $i => [$k, $label]) {
            $x = $M + $i * ($w3 + 8);
            $this->box($x, $y, $w3, 40);
            $this->v($x, $x + $w3, $y + 6, (string) ($sg[$k] ?? ''), 12.5);
            $this->t($x, $y + 25, $label, 9, true, self::NV, 'c', $x + $w3);
        }
        $this->footer($y + 40, $demo ? 'नमूना: हरेक counter को फारमबाट row भर्नुहोस् • Total = Cash + Online • Balance = संकलन − खर्च − हस्तान्तरण'
            : 'यो आधिकारिक आर्थिक प्रमाण हो — हिसाब नजाँची सही नगर्नुहोस्। • S Hari Global Pvt. Ltd. (' . CounterForm::HO_PHONE . ')');
    }

    /** Send a PDF as a download. */
    public static function send(string $bytes, string $name): never
    {
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '-', $name) . '"');
        header('Content-Length: ' . strlen($bytes));
        header('Cache-Control: no-store');
        echo $bytes;
        exit;
    }
}
