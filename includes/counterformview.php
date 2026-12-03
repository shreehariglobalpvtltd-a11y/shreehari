<?php
/**
 * includes/counterformview.php — the owner's two A4 paper forms as HTML (cc1, owner 1 Dec 2026).
 *
 * One renderer for every mode: the same sheet is the BLANK print (empty boxes, no money figure),
 * the FILL form on a phone / PC (inputs inside the printed boxes, totals live) and the AUTO-FILLED
 * form. Layout, sections, Nepali + English labels, colours and order follow
 * SHariGlobalDailyCounterAccountFormFinal.pdf and SHariGlobalDailyCollectionReport.pdf.
 *
 *   css()            the sheet: A4 print 1:1 (one page each), and a reflow for 360 px phones
 *   counterSheet()   DAILY COUNTER ACCOUNT / दैनिक काउन्टर हिसाब
 *   hoSheet()        HEAD OFFICE – DAILY COLLECTION REPORT / हेड अफिस – दैनिक संकलन विवरण
 *   js()             window.CF: the form model, live totals (the same arithmetic as CounterForm::normalize
 *                    / hoNormalize - the server computes again on save), date -> BS, local draft
 *
 * Inputs carry data-k="<path>" into the model; data-n = a number; data-auto = a figure the form fills
 * itself until the person types over it; data-out = always computed (read-only).
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/counterform.php';

final class CounterFormView
{
    private static function e(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** A number for an input value ('' for null), Indian grouping. */
    private static function n(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        $f = (float) $v;
        $neg = $f < 0;
        $f = abs($f);
        $int = (string) (int) floor($f);
        $dec = round($f - floor($f), 2);
        $last3 = substr($int, -3);
        $rest = substr($int, 0, -3);
        $g = $rest !== '' ? preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) . ',' . $last3 : $last3;
        $out = $g . ($dec > 0 ? ltrim(sprintf('%.2f', $dec), '0') : '');
        return ($neg ? '-' : '') . $out;
    }

    /** One input inside the printed box. */
    private static function in(string $k, mixed $v, string $cls = 'cf-box', array $o = []): string
    {
        $num  = (bool) ($o['n'] ?? false);
        $attr = ' data-k="' . self::e($k) . '"';
        $attr .= $num ? ' data-n="1" inputmode="decimal"' : '';
        $attr .= !empty($o['auto']) ? ' data-auto="1"' : '';
        $attr .= !empty($o['out']) ? ' data-out="1" readonly tabindex="-1"' : '';
        $attr .= isset($o['max']) ? ' maxlength="' . (int) $o['max'] . '"' : '';
        $attr .= isset($o['ph']) ? ' placeholder="' . self::e($o['ph']) . '"' : '';
        $attr .= isset($o['label']) ? ' aria-label="' . self::e($o['label']) . '"' : '';
        $type = (string) ($o['type'] ?? 'text');
        $val  = $num ? self::n($v) : (string) ($v ?? '');
        return '<input class="' . $cls . '" type="' . $type . '" autocomplete="off" value="' . self::e($val) . '"' . $attr . '>';
    }

    /** A QR code as crisp inline SVG. */
    public static function qrSvg(string $text, string $label): string
    {
        try {
            require_once INCLUDE_PATH . '/qr.php';
            $m = QrCode::matrix($text);
        } catch (Throwable $e) {
            return '';
        }
        $n = count($m);
        $q = 2;
        $p = '';
        foreach ($m as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $p .= 'M' . ($x + $q) . ' ' . ($y + $q) . 'h1v1h-1z';
                }
            }
        }
        $s = $n + 2 * $q;
        return '<svg class="cf-qr" viewBox="0 0 ' . $s . ' ' . $s . '" role="img" aria-label="' . self::e($label) . '" shape-rendering="crispEdges">'
             . '<rect width="' . $s . '" height="' . $s . '" fill="#fff"/><path d="' . $p . '" fill="#000"/></svg>';
    }

    private static function header(string $sub, bool $demo): string
    {
        return '<div class="cf-brand"><img class="cf-logo" src="/assets/img/logo-mark.png" alt="S Hari Global" width="110" height="57">'
             . '<div class="cf-brand-t"><div class="cf-om">॥ ॐ नमो भगवते वासुदेवाय नमः ॥</div>'
             . '<div class="cf-co">S HARI <span>GLOBAL</span> PVT LTD</div>'
             . '<div class="cf-sub">' . $sub . '</div></div>'
             . ($demo ? '<div class="cf-stamp"><b>DEMO / नमूना</b><small>यसरी भर्नुहोस्</small></div>' : '')
             . '</div>';
    }

    private static function title(string $en, string $ne): string
    {
        return '<div class="cf-title"><span>' . $en . '</span> <i>/</i> <em>' . $ne . '</em></div>';
    }

    private static function sec(string $en, string $ne, string $cls = ''): string
    {
        return '<div class="cf-sec' . ($cls !== '' ? ' ' . $cls : '') . '"><b>' . $en . '</b> <em>/ ' . $ne . '</em></div>';
    }

    /** A labelled box: label on top, the value under it. */
    private static function field(string $label, string $input, string $cls = ''): string
    {
        return '<label class="cf-fld' . ($cls !== '' ? ' ' . $cls : '') . '"><span>' . $label . '</span>' . $input . '</label>';
    }

    /** CASH GIVEN BY / CASH RECEIVED BY */
    private static function handover(array $d, bool $auto): string
    {
        $one = static function (string $k, string $en, string $ne, string $cls) use ($d, $auto): string {
            $x = is_array($d[$k] ?? null) ? $d[$k] : [];
            return '<div class="cf-person ' . $cls . '"><div class="cf-ph2">' . $en . ' / <em>' . $ne . '</em></div>'
                . '<label><span>Name / नाम:</span>' . self::in($k . '.name', $x['name'] ?? '', 'cf-line', ['max' => 80, 'label' => $en . ' name']) . '</label>'
                . '<label><span>Amount / रकम ₹:</span>' . self::in($k . '.amount', $x['amount'] ?? null, 'cf-line', ['n' => true, 'auto' => $auto, 'label' => $en . ' amount']) . '</label>'
                . '<label><span>Signature / सही:</span><span class="cf-sigline"></span></label></div>';
        };
        return '<div class="cf-two cf-two-p">' . $one('given', 'CASH GIVEN BY', 'पैसा दिने', 'blue') . $one('received', 'CASH RECEIVED BY', 'पैसा लिने', 'orange') . '</div>';
    }

    private static function watermark(bool $demo): string
    {
        return $demo ? '<div class="cf-wm" aria-hidden="true">नमूना</div>' : '';
    }

    /* =================================================================
     *  DAILY COUNTER ACCOUNT (cc2: SHariGlobal_Daily_Counter_Account_with_Demo.pdf)
     * ================================================================= */

    /**
     * @param array<string,mixed> $d   CounterForm::normalize() data
     * @param array<string,mixed> $opt blank(bool), demo(bool)
     */
    public static function counterSheet(array $d, array $opt = []): string
    {
        $blank = (bool) ($opt['blank'] ?? false);
        $demo  = (bool) ($opt['demo'] ?? false);
        $h = '<div class="cf-sheet cf-counter' . ($demo ? ' cf-demo' : '') . '" data-form="counter">' . self::watermark($demo);
        $h .= self::header('shreehariglobal.in <i>|</i> HO: ' . CounterForm::HO_PHONE . ' <i>|</i> WhatsApp: ' . CounterForm::WA_PHONE, $demo);
        $h .= self::title('DAILY COUNTER ACCOUNT', 'दैनिक काउन्टर हिसाब');

        $h .= '<div class="cf-buses">';
        foreach (CounterForm::buses() as $b) {
            $on = !$blank && ($d['bus'] ?? '') === $b['code'];
            $h .= '<label class="cf-bus"><input type="checkbox" data-k="bus" data-v="' . self::e($b['code']) . '"' . ($on ? ' checked' : '')
                . ' aria-label="' . self::e($b['name']) . '"><i></i><b>' . self::e($b['name']) . '</b></label>';
        }
        $h .= '</div>';

        $h .= '<div class="cf-grid3">'
            . self::field('Date / मिति', self::in('date', $d['date'] ?? '', 'cf-v', ['type' => $blank ? 'text' : 'date', 'label' => 'Date'])
                . '<em class="cf-bs" data-t="bs">' . self::e((string) ($d['bs'] ?? '')) . '</em>')
            . self::field('Counter Name / काउन्टर', self::in('counter_name', $d['counter_name'] ?? '', 'cf-v', ['max' => 60, 'label' => 'Counter name']))
            . self::field('Counter Mob. / फोन नं.', self::in('counter_mob', $d['counter_mob'] ?? '', 'cf-v', ['max' => 24, 'type' => 'tel', 'label' => 'Counter mobile']))
            . self::field('Bus No. / बस नं.', self::in('bus_no', $d['bus_no'] ?? '', 'cf-v', ['max' => 24, 'label' => 'Bus no.']))
            . self::field('Driver / चालक', self::in('driver', $d['driver'] ?? '', 'cf-v', ['max' => 60, 'label' => 'Driver']))
            . self::field('Ticket No. / टिकट नं.', self::in('chalani_no', $d['chalani_no'] ?? '', 'cf-v', ['max' => 40, 'label' => 'Ticket no.']))
            . '</div>';

        $h .= self::sec('PASSENGERS', 'यात्रु विवरण');
        $seats = [['reserved', 'Reserved', 'आरक्षित'], ['online', 'Online', 'अनलाइन'], ['offline', 'Offline', 'अफलाइन'],
            ['total', 'TOTAL PAX', 'कुल यात्रु']];
        $h .= '<div class="cf-seats">';
        foreach ($seats as [$k, $en, $ne]) {
            $h .= '<label class="cf-seat' . ($k === 'total' ? ' tot' : '') . '"><span>' . $en . '<small>' . $ne . '</small></span>'
                . self::in('seats.' . $k, $d['seats'][$k] ?? null, 'cf-big', ['n' => true, 'auto' => $k === 'total', 'label' => $en]) . '</label>';
        }
        $h .= '</div>';

        $f = $d['fare'] ?? [];
        $fb = static fn(string $k, string $en, string $ne, array $o = [], string $cls = ''): string
            => '<label class="cf-fb' . ($cls !== '' ? ' ' . $cls : '') . '"><span>' . $en . '<small>' . $ne . '</small></span>'
               . self::in('fare.' . $k, $f[$k] ?? null, 'cf-v', ['n' => true, 'label' => $en] + $o) . '</label>';
        $h .= self::sec('FARE', 'भाडा हिसाब');
        $h .= '<div class="cf-fare">'
            . $fb('pax', 'Passengers', 'यात्रु', ['auto' => true]) . '<i class="op">×</i>'
            . $fb('rate', 'Fare Rate ₹', 'भाडा दर') . '<i class="op">=</i>'
            . $fb('gross', 'Gross Fare ₹', 'जम्मा भाडा', ['auto' => true]) . '<i class="op">−</i>'
            . $fb('discount', 'Discount ₹', 'छुट') . '<i class="op">=</i>'
            . $fb('net', 'NET FARE ₹', 'खुद भाडा', ['out' => true], 'net')
            . '</div>';

        $h .= '<div class="cf-two cf-two-x"><div class="cf-col">' . self::sec('EXPENSES', 'खर्च')
            . '<table class="cf-exp"><thead><tr><th class="sn">#</th><th>Expense / खर्च</th><th class="amt">Amount ₹</th></tr></thead><tbody>';
        for ($i = 0; $i < CounterForm::EXP_ROWS; $i++) {
            $r = $d['exp'][$i] ?? [];
            $h .= '<tr><td class="sn">' . ($i + 1) . '</td><td>' . self::in('exp.' . $i . '.detail', $r['detail'] ?? '', 'cf-cell', ['max' => 120, 'label' => 'Expense ' . ($i + 1)])
                . '</td><td class="amt">' . self::in('exp.' . $i . '.amount', $r['amount'] ?? null, 'cf-cell', ['n' => true, 'label' => 'Expense ' . ($i + 1) . ' amount']) . '</td></tr>';
        }
        $h .= '</tbody><tfoot><tr><td colspan="2">TOTAL / कुल खर्च ₹</td><td class="amt">'
            . self::in('exp_total', $d['exp_total'] ?? null, 'cf-cell', ['n' => true, 'out' => true, 'label' => 'Total expenses']) . '</td></tr></tfoot></table></div>';

        $p = $d['pay'] ?? [];
        $pr = static fn(string $k, string $label, array $o = [], string $cls = ''): string
            => '<label class="cf-pr' . ($cls !== '' ? ' ' . $cls : '') . '"><span>' . $label . '</span>'
               . self::in('pay.' . $k, $p[$k] ?? null, 'cf-v', ['n' => true, 'label' => strip_tags($label)] + $o) . '</label>';
        $h .= '<div class="cf-col">' . self::sec('CASH ACCOUNT', 'नगद हिसाब') . '<div class="cf-pay">'
            . $pr('cash', 'Cash / नगद ₹')
            . $pr('online', 'Online / अनलाइन ₹')
            . $pr('total', 'TOTAL / कुल संकलन ₹', ['out' => true], 'hl')
            . $pr('discount', 'Discount / छुट ₹', ['auto' => true])
            . $pr('expenses', '(−) Expenses / खर्च ₹', ['auto' => true])
            . $pr('handover', '(−) Handover / हस्तान्तरण ₹')
            . $pr('left', 'CASH LEFT / बाँकी नगद ₹', ['out' => true], 'left')
            . '<div class="cf-hint no-print" data-hint="handover"></div>'
            . '</div></div></div>';

        $h .= self::sec('CASH HANDOVER', 'नगद हस्तान्तरण') . self::handover($d, true);

        if ($demo) {
            $h .= '<div class="cf-rules cf-howto"><p><b>भर्ने तरिका:</b> Online = UPI/बैंकमा आएको पैसा, Cash = हातमा आएको पैसा। Cash Left = Cash − खर्च − हस्तान्तरण।</p>'
                . '<p>Discount जानकारीका लागि मात्र हो (Net Fare मा पहिल्यै घटिसकेको)। Total = Net Fare सँग मिल्नुपर्छ।</p></div>';
        } else {
            $rules = [];
            try {
                require_once INCLUDE_PATH . '/companyrules.php';
                foreach (CompanyRules::raw('counter') as $rule) {
                    $rules[] = strtr($rule, ['{office}' => CounterForm::HO_PHONE, '{wa}' => CounterForm::WA_PHONE,
                        '{report}' => CompanyRules::digits((string) max(0, Settings::getInt('report_before_min', 60)))]);
                }
            } catch (Throwable $e) {
                $rules = [];
            }
            if ($rules === []) {
                $rules = ['हिसाब र रकम राम्ररी जाँचेर मात्र सही गर्नुहोस्।', 'केरमेट नगर्नुहोस्; सच्याए इन्चार्जको सही अनिवार्य।',
                    'हस्तान्तरण अघि अनलाइन रसिद र नगद मिलाउनुहोस्।', 'यो फारम हरेक दिन हेड अफिसमा बुझाउनुहोस्।'];
            }
            $li = '';
            foreach ($rules as $i => $rule) {
                $li .= '<li><b>' . strtr((string) ($i + 1), ['1' => '१', '2' => '२', '3' => '३', '4' => '४', '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९', '0' => '०']) . '.</b> ' . self::e($rule) . '</li>';
            }
            $h .= '<ol class="cf-rules">' . $li . '</ol>';
        }

        $h .= '<div class="cf-signs cf-signs2">'
            . '<div class="cf-sign">' . self::in('filled_by', $d['filled_by'] ?? '', 'cf-signin', ['max' => 80, 'label' => 'Counter incharge', 'ph' => $blank ? '' : 'नाम लेख्नुहोस् · your name'])
            . '<b>Counter Incharge / काउन्टर इन्चार्जको सही</b></div>'
            . '<div class="cf-sign">' . self::in('checked_by', $d['checked_by'] ?? '', 'cf-signin', ['max' => 60, 'label' => 'Checked by']) . '<b>Checked By (HO) / जाँच गर्ने</b></div>'
            . '</div>';
        $h .= '<div class="cf-foot">' . ($demo
            ? 'यो नमूना (Demo) हिसाब हो — सबै नाम र रकम उदाहरणका लागि मात्र।'
            : 'यो गोप्य आर्थिक प्रमाण हो — भेटिएमा S Hari Global Pvt. Ltd. (' . CounterForm::HO_PHONE . ' / ' . CounterForm::WA_PHONE . ') मा बुझाउनुहोला।') . '</div>';
        return $h . '</div>';
    }

    /* =================================================================
     *  DAILY COLLECTION REPORT (cc2: SHariGlobal_Daily_Collection_Report_with_Demo.pdf)
     * ================================================================= */

    /**
     * @param array<string,mixed> $d   CounterForm::hoNormalize() data
     * @param array<string,mixed> $opt blank(bool), demo(bool)
     */
    public static function hoSheet(array $d, array $opt = []): string
    {
        $blank = (bool) ($opt['blank'] ?? false);
        $demo  = (bool) ($opt['demo'] ?? false);
        $h = '<div class="cf-sheet cf-ho' . ($demo ? ' cf-demo' : '') . '" data-form="ho">' . self::watermark($demo);
        $h .= self::header('shreehariglobal.in <i>|</i> Head Office: Mehsana (' . CounterForm::HO_PHONE . ')', $demo);
        $h .= self::title('DAILY COLLECTION REPORT', 'दैनिक संकलन विवरण');
        $h .= '<div class="cf-grid3">'
            . self::field('Date / मिति', self::in('date', $d['date'] ?? '', 'cf-v', ['type' => $blank ? 'text' : 'date', 'label' => 'Date'])
                . '<em class="cf-bs" data-t="bs">' . self::e((string) ($d['bs'] ?? '')) . '</em>')
            . self::field('Bus No. / बस नं.', self::in('bus_no', $d['bus_no'] ?? '', 'cf-v', ['max' => 24, 'label' => 'Bus no.']))
            . self::field('Driver / चालक', self::in('driver', $d['driver'] ?? '', 'cf-v', ['max' => 60, 'label' => 'Driver']))
            . '</div>';

        $cols = [['pax', 'Pax', 'यात्रु'], ['cash', 'Cash', 'नगद ₹'], ['online', 'Online', 'अनलाइन ₹'],
            ['expenses', 'Expenses', 'खर्च ₹'], ['handover', 'Handover', 'हस्तान्तरण ₹'], ['total', 'Total', 'जम्मा ₹']];
        $h .= '<div class="cf-tablewrap"><table class="cf-hot"><thead><tr><th class="nm">Counter<small>काउन्टर</small></th>';
        foreach ($cols as [, $en, $ne]) {
            $h .= '<th>' . $en . '<small>' . $ne . '</small></th>';
        }
        $h .= '</tr></thead><tbody>';
        foreach (($d['rows'] ?? []) as $i => $r) {
            $h .= '<tr><td class="nm"><input type="hidden" data-k="rows.' . $i . '.desk" value="' . self::e($r['desk'] ?? '') . '">'
                . self::in('rows.' . $i . '.name', $r['name'] ?? '', 'cf-nm', ['max' => 40, 'label' => 'Counter ' . ($i + 1)])
                . (!$blank && !$demo && (int) ($r['forms'] ?? 0) === 0 && ($r['desk'] ?? '') !== '' ? '<span class="cf-nof no-print">फारम छैन</span>' : '')
                . '</td>';
            foreach ($cols as [$k, $en]) {
                $h .= '<td>' . self::in('rows.' . $i . '.' . $k, $blank ? null : ($r[$k] ?? null), 'cf-cell', ['n' => true, 'out' => $k === 'total', 'label' => $en . ' ' . ($i + 1)]) . '</td>';
            }
            $h .= '</tr>';
        }
        $h .= '</tbody><tfoot><tr><td class="tl">TOTAL / जम्मा</td>';
        foreach ($cols as [$k, $en]) {
            $h .= '<td>' . self::in('tot.' . $k, $blank ? null : ($d['tot'][$k] ?? null), 'cf-cell', ['n' => true, 'out' => true, 'label' => 'Total ' . $en]) . '</td>';
        }
        $h .= '</tr></tfoot></table></div>';

        $h .= self::sec('PASSENGERS BY LOCATION', 'स्थान अनुसार यात्रु') . '<div class="cf-locs">';
        foreach (($d['locs'] ?? []) as $i => $l) {
            $h .= '<div class="cf-loc"><b data-t="locs.' . $i . '.name">' . self::e($l['name'] ?? '') . '</b>'
                . self::in('locs.' . $i . '.pax', $blank ? null : ($l['pax'] ?? null), 'cf-big', ['n' => true, 'out' => true, 'label' => 'Location ' . ($i + 1) . ' pax']) . '</div>';
        }
        $h .= '<div class="cf-loc tot"><b>TOTAL PAX</b>' . self::in('loc_total', $blank ? null : ($d['loc_total'] ?? null), 'cf-big', ['n' => true, 'out' => true, 'label' => 'Total pax']) . '</div></div>';

        $h .= self::sec('EXTRA EXPENSES', 'अतिरिक्त खर्च')
            . '<table class="cf-xt"><thead><tr><th class="xt">Expense / खर्च</th><th>Paid By / खर्च गर्ने</th><th class="amt">Amount / रकम ₹</th></tr></thead><tbody>';
        $lastUsed = -1;
        foreach (($d['extra'] ?? []) as $i => $x) {
            if (($x['type'] ?? '') !== '' || ($x['by'] ?? '') !== '' || ($x['amount'] ?? null) !== null) {
                $lastUsed = $i;
            }
        }
        for ($i = 0; $i < CounterForm::HO_EXP_ROWS; $i++) {
            $x = $d['extra'][$i] ?? [];
            $more = $i >= CounterForm::HO_EXP_SHOW && $i > $lastUsed;
            $h .= '<tr' . ($more ? ' class="cf-more" hidden' : '') . '><td>' . self::in('extra.' . $i . '.type', $blank ? '' : ($x['type'] ?? ''), 'cf-cell', ['max' => 60, 'label' => 'Extra expense ' . ($i + 1)])
                . '</td><td>' . self::in('extra.' . $i . '.by', $blank ? '' : ($x['by'] ?? ''), 'cf-cell', ['max' => 40, 'label' => 'Paid by ' . ($i + 1)])
                . '</td><td class="amt">' . self::in('extra.' . $i . '.amount', $blank ? null : ($x['amount'] ?? null), 'cf-cell', ['n' => true, 'label' => 'Extra amount ' . ($i + 1)]) . '</td></tr>';
        }
        $h .= '</tbody><tfoot><tr><td colspan="2"><button type="button" class="cf-addrow no-print" data-addrow="1">＋ अर्को खर्च · Add line</button>TOTAL / जम्मा ₹</td><td class="amt">'
            . self::in('extra_total', $blank ? null : ($d['extra_total'] ?? null), 'cf-cell', ['n' => true, 'out' => true, 'label' => 'Total extra expenses']) . '</td></tr></tfoot></table>';

        $h .= self::sec('CASH HANDOVER', 'नगद हस्तान्तरण') . self::handover($blank ? [] : $d, false);

        $s = $blank ? [] : ($d['sum'] ?? []);
        $sb = static fn(string $k, string $label, string $cls = '', string $sub = ''): string
            => '<label class="cf-sb' . ($cls !== '' ? ' ' . $cls : '') . '"><span>' . $label . '</span>' . ($sub !== '' ? '<small>' . $sub . '</small>' : '')
               . self::in('sum.' . $k, $s[$k] ?? null, 'cf-v', ['n' => true, 'out' => true, 'label' => strip_tags($label)]) . '</label>';
        $h .= self::sec('SUMMARY', 'सारांश') . '<div class="cf-sum">'
            . $sb('cash', 'Total Cash / कुल नगद ₹') . $sb('online', 'Total Online / कुल अनलाइन ₹') . $sb('collection', 'TOTAL COLLECTION / कुल संकलन ₹', 'coll')
            . $sb('expenses', 'Total Expenses / कुल खर्च ₹', '', '') . $sb('handover', 'Total Handover / कुल हस्तान्तरण ₹')
            . $sb('remaining', 'BALANCE / बाँकी रकम ₹', 'bal', 'संकलन − खर्च − हस्तान्तरण')
            . '</div>';

        $sg = $blank ? [] : ($d['sign'] ?? []);
        $h .= '<div class="cf-signs">'
            . '<div class="cf-sign">' . self::in('sign.prepared', $sg['prepared'] ?? '', 'cf-signin', ['max' => 60, 'label' => 'Prepared by']) . '<b>Prepared By / तयार पार्ने</b></div>'
            . '<div class="cf-sign">' . self::in('sign.checked', $sg['checked'] ?? '', 'cf-signin', ['max' => 60, 'label' => 'Checked by']) . '<b>Checked By / जाँच गर्ने</b></div>'
            . '<div class="cf-sign">' . self::in('sign.approved', $sg['approved'] ?? '', 'cf-signin', ['max' => 60, 'label' => 'Approved by']) . '<b>Approved By / स्वीकृत गर्ने</b></div>'
            . '</div>';
        $h .= '<div class="cf-foot">' . ($demo
            ? 'नमूना: हरेक counter को फारमबाट row भर्नुहोस् • Total = Cash + Online • Balance = संकलन − खर्च − हस्तान्तरण'
            : 'यो आधिकारिक आर्थिक प्रमाण हो — हिसाब नजाँची सही नगर्नुहोस्। • S Hari Global Pvt. Ltd. (' . CounterForm::HO_PHONE . ')') . '</div>';
        return $h . '</div>';
    }

    /* =================================================================
     *  CSS
     * ================================================================= */

    public static function css(): string
    {
        return <<<'CSS'
.cf-wrap{--nv:#13284f;--or:#f37021;--bl:#2457b3;--soft:#edf2fa;--ln:#a9b8d0;--ink:#1b3f9e;font-family:"Poppins","Noto Sans Devanagari","Mukta",system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:var(--nv)}
.cf-wrap *{box-sizing:border-box}
.cf-sheet{position:relative;background:#fff;width:198mm;margin:0 auto 18px;padding:5mm 6mm 4mm;font-size:9pt;line-height:1.2;box-shadow:0 2px 14px rgba(16,40,90,.16);border-radius:2px;-webkit-print-color-adjust:exact;print-color-adjust:exact;overflow:hidden}
:where(.cf-sheet) input{font-family:inherit;font-size:inherit;font-weight:600;color:var(--ink);background:transparent;border:0;outline:0;margin:0;min-width:0;width:100%;position:relative;z-index:1}
.cf-sheet input:focus{background:#fff8e6;box-shadow:inset 0 0 0 2px #f3a25e}
.cf-sheet input[data-out]{font-weight:700}
.cf-sheet input[data-auto].man{color:#8a3d00}
.cf-sheet input[aria-invalid="true"]{background:#fde8e8}
.cf-sheet input::-webkit-calendar-picker-indicator{opacity:.6}
.cf-sheet input::placeholder{color:#a9b4c6;font-weight:400}
.cf-wm{position:absolute;left:50%;top:44%;transform:translate(-50%,-50%) rotate(-38deg);font-size:120pt;font-weight:900;color:rgba(232,60,60,.07);white-space:nowrap;pointer-events:none;z-index:0}
.cf-brand{position:relative;display:flex;justify-content:center;align-items:center;min-height:22mm;margin-bottom:2.5mm}
.cf-logo{position:absolute;left:0;top:50%;transform:translateY(-50%);width:33mm;height:auto}
.cf-brand-t{text-align:center}
.cf-om{color:var(--or);font-weight:700;font-size:7.6pt}
.cf-co{font-weight:800;font-size:22pt;color:var(--nv);line-height:1.12;letter-spacing:.2px}
.cf-co span{color:var(--or)}
.cf-sub{font-size:8.6pt;font-weight:700;color:var(--nv)}
.cf-sub i{font-style:normal;margin:0 1mm}
.cf-stamp{position:absolute;right:0;top:-1mm;transform:rotate(8deg);border:2.2px solid #d92b2b;color:#d92b2b;border-radius:2mm;padding:.8mm 2.6mm;text-align:center;line-height:1.05;background:#fff}
.cf-stamp b{display:block;font-size:12pt;font-weight:900}.cf-stamp small{font-size:8pt;font-weight:800}
.cf-title{position:relative;background:var(--nv);color:#fff;text-align:center;font-weight:800;font-size:11pt;padding:1.8mm 2mm;border-radius:1.6mm;margin:0 0 2.6mm;border-left:2.6mm solid var(--or)}
.cf-title i{font-style:normal;margin:0 1mm}.cf-title em{font-style:normal;color:#ff9a52}
.cf-buses{display:grid;grid-template-columns:repeat(4,1fr);gap:2.4mm;margin-bottom:2mm}
.cf-bus{display:flex;align-items:center;gap:2mm;border:1px solid var(--ln);border-radius:1.6mm;padding:1.2mm 2.4mm;cursor:pointer;position:relative}
.cf-bus input{position:absolute;opacity:0;width:1px;height:1px}
.cf-bus i{flex:0 0 4.2mm;height:4.2mm;border:1.3px solid var(--nv);border-radius:.8mm;position:relative;background:#fff}
.cf-bus input:checked+i:after{content:"✓";position:absolute;left:50%;top:50%;transform:translate(-50%,-55%);color:var(--ink);font-weight:900;font-size:11pt;line-height:1}
.cf-bus input:focus-visible+i{outline:2px solid #f3a25e}
.cf-bus b{font-size:9pt;font-weight:800}
.cf-grid3{display:grid;grid-template-columns:repeat(3,1fr);gap:2mm 2.4mm;margin-bottom:2mm}
.cf-fld{position:relative;display:flex;flex-direction:column;border:1px solid var(--ln);border-radius:1.6mm;padding:1.2mm 2.4mm .6mm;min-height:12.4mm}
.cf-fld>span{font-weight:800;font-size:8.4pt}
.cf-v{height:6.4mm;text-align:center;font-size:10.5pt}
.cf-bs{position:absolute;right:2mm;top:1.2mm;font-style:normal;font-size:7.2pt;color:var(--or);font-weight:700}
.cf-sec{display:flex;align-items:baseline;gap:1mm;border-left:1.6mm solid var(--or);border-bottom:1px solid var(--nv);padding:.4mm 0 .6mm 2mm;margin:2.2mm 0 1.8mm;font-size:9.4pt}
.cf-sec b{font-weight:800}.cf-sec em{font-style:normal;font-weight:800;color:var(--bl)}
.cf-seats{display:grid;grid-template-columns:repeat(4,1fr);gap:2.4mm}
.cf-seat{display:flex;flex-direction:column;border:1px solid var(--ln);border-radius:1.6mm;padding:1mm 1mm 0;min-height:17mm}
.cf-seat>span{text-align:center;font-weight:800;font-size:8.4pt;line-height:1.1}
.cf-seat small,.cf-fb small,.cf-hot th small{display:block;font-weight:500;color:#5a6780;font-size:7.4pt}
.cf-seat.tot{border-color:var(--or);background:#fff6ee}.cf-seat.tot>span{color:var(--or)}.cf-seat.tot small{color:var(--or)}
.cf-big{height:8mm;text-align:center;font-size:12.5pt}
.cf-fare{display:flex;align-items:stretch;gap:1.4mm}
.cf-fb{flex:1;display:flex;flex-direction:column;border:1px solid var(--ln);border-radius:1.6mm;padding:1.2mm 1mm .4mm;text-align:center;font-weight:800;font-size:8.6pt}
.cf-fb small{color:var(--nv);font-weight:700;font-size:8.2pt}
.cf-fb.net{background:var(--soft);border-color:#7d99c9}
.cf-fare .op{align-self:center;font-style:normal;color:var(--or);font-weight:900;font-size:13pt}
.cf-two{display:grid;grid-template-columns:1fr 1fr;gap:3mm}
.cf-two-x .cf-sec{margin-top:2mm}
.cf-exp,.cf-xt,.cf-hot{width:100%;border-collapse:collapse}
.cf-exp th{background:var(--nv);color:#fff;font-weight:800;font-size:8.6pt;padding:1.2mm;border:1px solid var(--nv)}
.cf-exp td{border:1px solid var(--ln);height:7.9mm;padding:0}
.cf-exp td.sn,.cf-exp th.sn{width:7mm;text-align:center;font-weight:800;background:var(--soft)}.cf-exp th.sn{background:var(--nv)}
.cf-exp td.amt,.cf-exp th.amt{width:23mm}
.cf-cell{height:7.6mm;padding:0 1.4mm!important}
.cf-cell[data-n]{text-align:center}
.cf-exp tfoot td{font-weight:800;text-align:right;padding:0 2mm;background:var(--soft);height:8mm}
.cf-exp tfoot td.amt{padding:0;background:#fff}
.cf-pay{display:flex;flex-direction:column;gap:1.2mm}
.cf-pr{display:grid;grid-template-columns:1fr 26mm;align-items:stretch;border:1px solid var(--ln);border-radius:1.6mm;min-height:7.9mm;font-weight:800;font-size:8.8pt;overflow:hidden}
.cf-pr>span{display:flex;align-items:center;padding:0 2mm}
.cf-pr input{border-left:1px solid var(--ln)!important;height:auto;font-size:10pt}
.cf-pr.hl{background:var(--soft);border-color:#7d99c9}
.cf-pr.left{border:1.6px solid var(--or);color:var(--or)}
.cf-hint{font-size:11px;color:#8a3d00}.cf-hint:empty{display:none}
.cf-person{border:1px solid var(--ln);border-radius:1.6mm;padding:0 2.4mm 1.6mm;overflow:hidden}
.cf-ph2{margin:0 -2.4mm 1mm;padding:1.2mm 2.4mm;font-weight:800;font-size:8.8pt}
.cf-person.blue .cf-ph2{background:var(--soft);border-left:1.2mm solid var(--bl)}.cf-person.blue .cf-ph2 em{color:var(--bl);font-style:normal}
.cf-person.orange .cf-ph2{background:#fff4ea;border-left:1.2mm solid var(--or)}.cf-person.orange .cf-ph2 em{color:var(--or);font-style:normal}
.cf-person label{display:flex;align-items:flex-end;gap:1.6mm;font-weight:800;font-size:8.6pt;margin-top:1.4mm;white-space:nowrap}
.cf-line{border-bottom:1px solid var(--nv)!important;height:5.8mm;padding:0 1mm!important;flex:1}
.cf-sigline{flex:1;border-bottom:1px solid var(--nv);height:5.8mm}
.cf-rules{list-style:none;display:grid;grid-template-columns:1fr 1fr;gap:.4mm 3mm;margin:2.4mm 0;padding:1.6mm 2.4mm;background:#fff6ee;border:1px solid #f6c9a6;border-left:1.2mm solid var(--or);border-radius:1.6mm;font-size:7.8pt;font-weight:700}
.cf-howto{display:block}.cf-howto p{margin:0}
.cf-signs{display:grid;grid-template-columns:repeat(3,1fr);gap:2.4mm;margin:2.4mm 0}
.cf-signs2{grid-template-columns:1fr 1fr}
.cf-sign{display:flex;flex-direction:column;justify-content:flex-end;border:1px solid var(--ln);border-radius:1.6mm;padding:1.2mm 2mm 1.4mm;min-height:14mm;text-align:center}
.cf-signin{height:7mm;text-align:center;font-size:12pt;font-style:italic}
.cf-sign b{font-size:8.6pt;font-weight:800}
.cf-foot{text-align:center;font-size:7.6pt;font-weight:700;color:#5a6780;margin-top:2.4mm}
/* HO report */
.cf-tablewrap{width:100%}
.cf-hot th{background:var(--nv);color:#fff;font-weight:800;font-size:9pt;padding:1.2mm .6mm;border:1px solid var(--nv);text-align:center;line-height:1.1}
.cf-hot th small{color:#d6def0}
.cf-hot td{border:1px solid var(--ln);height:8.6mm;padding:0}
.cf-hot td.nm,.cf-hot th.nm{width:38mm}
.cf-hot td.nm{background:var(--soft);position:relative}
.cf-nm{height:8.4mm;text-align:center;font-weight:800;color:var(--nv)!important;font-size:9.6pt}
.cf-nof{position:absolute;right:.6mm;top:.3mm;font-size:8px;color:#b42318;font-weight:800;z-index:2}
.cf-hot td .cf-cell{height:8.4mm;font-size:10pt}
.cf-hot tfoot td{height:9mm;font-weight:800}
.cf-hot tfoot td.tl{background:var(--nv);color:#fff;text-align:right;padding-right:2mm;font-size:9.4pt}
.cf-hot tfoot input{font-weight:800}
.cf-locs{display:grid;grid-template-columns:repeat(7,1fr);gap:1.8mm}
.cf-loc{display:flex;flex-direction:column;border:1px solid var(--ln);border-radius:1.6mm;padding:1mm .6mm 0;text-align:center;min-height:14mm}
.cf-loc b{font-size:8.4pt;font-weight:800;min-height:3.6mm}
.cf-loc.tot{border-color:var(--or);background:#fff6ee}.cf-loc.tot b{color:var(--or)}
.cf-xt th{text-align:left;font-weight:800;font-size:8.8pt;background:var(--soft);border:1px solid var(--ln);padding:1.4mm 2mm}
.cf-xt th.xt{width:46%}.cf-xt th.amt,.cf-xt td.amt{width:28%}
.cf-xt td{border:1px solid var(--ln);height:8mm;padding:0}
.cf-xt td .cf-cell{height:7.8mm;text-align:left}.cf-xt td.amt .cf-cell{text-align:center}
.cf-xt tfoot td{border:0;text-align:right;font-weight:800;padding:0 2mm;height:8.4mm}
.cf-xt tfoot td.amt{border:1.4px solid var(--nv);padding:0}
.cf-addrow{float:left;border:0;background:#eef3fb;color:var(--nv);font:inherit;font-weight:700;font-size:12px;border-radius:8px;padding:4px 10px;cursor:pointer}
.cf-sum{display:grid;grid-template-columns:repeat(3,1fr);gap:2mm 2.4mm}
.cf-sb{display:flex;flex-direction:column;border:1px solid var(--ln);border-radius:1.6mm;padding:1.2mm 2.4mm .4mm;min-height:12.4mm;font-weight:800;font-size:8.6pt}
.cf-sb small{font-weight:600;font-size:7.4pt;color:#5a6780}
.cf-sb.coll{background:var(--soft);border-color:#7d99c9}
.cf-sb.bal{border:1.6px solid var(--nv);background:#fff6ee}.cf-sb.bal>span{color:var(--or)}
/* page chrome (never printed) */
.cf-bar{max-width:198mm;margin:0 auto 12px;display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.cf-bar .cf-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:46px;padding:0 16px;border-radius:12px;border:0;font:inherit;font-weight:800;font-size:15px;cursor:pointer;text-decoration:none;background:#e8eef8;color:#10285a}
.cf-bar .cf-btn.pri{background:#10285a;color:#fff}.cf-bar .cf-btn.or{background:#f37021;color:#fff}.cf-bar .cf-btn.gr{background:#1d7f3a;color:#fff}.cf-bar .cf-btn.rd{background:#fde8e8;color:#9b1c1c}
.cf-bar .cf-btn[disabled]{opacity:.55;cursor:default}
.cf-bar select,.cf-bar input{min-height:46px;border-radius:12px;border:1px solid #c4d2e6;padding:0 10px;font:inherit;font-size:16px;background:#fff;color:#10285a}
.cf-msg{max-width:198mm;margin:0 auto 10px;padding:10px 14px;border-radius:12px;font-weight:700;font-size:15px}
.cf-msg:empty{display:none}
.cf-msg.ok{background:#e6f6ec;color:#14532d}.cf-msg.err{background:#fde8e8;color:#991b1b}.cf-msg.info{background:#eef3fb;color:#10285a}
.cf-chip{display:inline-block;padding:4px 10px;border-radius:999px;background:#eef3fb;color:#10285a;font-weight:800;font-size:13px}
.cf-chip.approved{background:#dcfce7;color:#14532d}.cf-chip.checked{background:#e0ecff;color:#163f8c}.cf-chip.saved,.cf-chip.prepared{background:#fff4e5;color:#8a3d00}
@media screen and (max-width:820px){
  .cf-sheet{width:auto;padding:12px 10px;font-size:13px;border-radius:12px;margin:0 0 14px}
  .cf-brand{flex-direction:column;gap:4px;min-height:0}.cf-logo{position:static;transform:none;width:84px}
  .cf-co{font-size:21px}.cf-sub{font-size:11px}.cf-om{font-size:11px}
  .cf-stamp{top:0;right:0}.cf-stamp b{font-size:13px}.cf-stamp small{font-size:10px}
  .cf-title{font-size:14px;padding:8px}
  .cf-buses{grid-template-columns:1fr 1fr;gap:8px}.cf-bus{padding:10px}.cf-bus i{flex-basis:22px;height:22px}.cf-bus b{font-size:13px}
  .cf-grid3{grid-template-columns:1fr 1fr;gap:8px}.cf-fld>span{font-size:12px}
  .cf-v,.cf-line,.cf-cell,.cf-signin,.cf-nm{height:42px;font-size:16px}
  .cf-big{height:44px;font-size:19px}
  .cf-seat small,.cf-fb small,.cf-hot th small,.cf-sb small{font-size:11px}
  .cf-seats{grid-template-columns:repeat(2,1fr);gap:8px}.cf-seat>span{font-size:12px}
  .cf-sec{font-size:14px}
  .cf-fare{flex-wrap:wrap;gap:8px}.cf-fb{flex:1 1 40%;font-size:12px}.cf-fare .op{display:none}.cf-fb.net{flex:1 1 100%}
  .cf-two,.cf-sum{grid-template-columns:1fr}.cf-signs{grid-template-columns:1fr}
  .cf-exp th{font-size:12px}.cf-exp td.amt,.cf-exp th.amt{width:110px}.cf-exp td.sn,.cf-exp th.sn{width:30px}
  .cf-pr{grid-template-columns:1fr 130px;font-size:13px;min-height:44px}
  .cf-person label{font-size:13px;flex-wrap:wrap;white-space:normal}.cf-person label>span:first-child{flex:0 0 100%}
  .cf-rules{grid-template-columns:1fr;font-size:12px}.cf-foot{font-size:11px}
  .cf-tablewrap{overflow-x:auto;-webkit-overflow-scrolling:touch}.cf-hot{min-width:720px}.cf-hot th{font-size:12px}
  .cf-locs{grid-template-columns:repeat(4,1fr);gap:8px}.cf-loc b{font-size:12px}
  .cf-xt th{font-size:12px}.cf-sb{font-size:12px}.cf-sign b{font-size:12px}
  .cf-wm{font-size:64px}
  .cf-bar .cf-btn{flex:1 1 calc(50% - 8px);padding:0 10px;font-size:14px}.cf-nav h1{font-size:16px}
}
@media print{
  @page{size:A4 portrait;margin:5mm}
  html,body{background:#fff!important;margin:0!important;padding:0!important}
  .no-print,.cf-bar,.cf-msg,.cf-hint,.cf-nof,.cf-list,.cf-addrow{display:none!important}
  .cf-wrap{padding:0!important}
  .cf-sheet{box-shadow:none;margin:0 auto;page-break-after:always;break-after:page;border-radius:0;padding:0;width:200mm}
  .cf-sheet:last-child{page-break-after:auto;break-after:auto}
  .cf-sheet input:focus{background:transparent;box-shadow:none}
  .cf-sheet input::placeholder{color:transparent}
  .cf-sheet input::-webkit-calendar-picker-indicator{display:none}
  .cf-sheet input[data-auto].man{color:inherit}
}
CSS;
    }

    /* =================================================================
     *  JS: window.CF
     * ================================================================= */

    public static function js(): string
    {
        return <<<'JS'
(function(){
  'use strict';
  var DEV='०१२३४५६७८९';
  function num(v){
    if(v===null||v===undefined) return null;
    if(typeof v==='number') return isFinite(v)?Math.round(v*100)/100:null;
    var s=String(v).replace(/[,\s₹]/g,'').replace(/रू|Rs/gi,'').replace(/[०-९]/g,function(d){return String(DEV.indexOf(d));});
    if(s==='') return null;
    if(!/^\d+(\.\d{0,2})?$/.test(s)) return NaN;
    return Math.round(parseFloat(s)*100)/100;
  }
  function z(v){return (v===null||v===undefined||isNaN(v))?0:v;}
  function r2(v){return Math.round(v*100)/100;}
  function get(o,p){var a=p.split('.');for(var i=0;i<a.length;i++){if(o==null)return undefined;o=o[a[i]];}return o;}
  function set(o,p,v){var a=p.split('.');for(var i=0;i<a.length-1;i++){var k=a[i];if(o[k]==null||typeof o[k]!=='object'){o[k]=/^\d+$/.test(a[i+1])?[]:{};}o=o[k];}o[a[a.length-1]]=v;}
  function fmt(v){
    if(v===null||v===undefined||v===''||isNaN(v)) return '';
    var neg=v<0;v=Math.abs(v);var i=Math.floor(v),d=r2(v-i);
    var s=String(i),l3=s.slice(-3),rest=s.slice(0,-3);
    var g=rest?rest.replace(/\B(?=(\d{2})+(?!\d))/g,',')+','+l3:l3;
    return (neg?'-':'')+g+(d>0?(d.toFixed(2).slice(1)):'');
  }
  function isMan(m,k){return (m.manual||[]).indexOf(k)>=0;}
  function anyOf(){for(var i=0;i<arguments.length;i++){if(arguments[i]!==null&&arguments[i]!==undefined&&!isNaN(arguments[i]))return true;}return false;}

  /* the same arithmetic as CounterForm::normalize() */
  function calcCounter(m){
    var s=m.seats=m.seats||{},f=m.fare=m.fare||{},p=m.pay=m.pay||{};
    m.given=m.given||{};m.received=m.received||{};
    var auto=anyOf(s.reserved,s.online,s.offline)?z(s.reserved)+z(s.online)+z(s.offline):null;s.sleeper=null;s.seater=null;
    if(!isMan(m,'seats.total')||s.total==null) s.total=auto;
    if(!isMan(m,'fare.pax')||f.pax==null) f.pax=s.total;
    if(!isMan(m,'fare.gross')||f.gross==null){ if(f.pax!=null&&f.rate!=null) f.gross=r2(f.pax*f.rate); }
    f.net=anyOf(f.gross,f.discount)?r2(z(f.gross)-z(f.discount)):null;
    var t=0,any=false;(m.exp||[]).forEach(function(r){if(r&&anyOf(r.amount)){t+=r.amount;any=true;}});
    m.exp_total=any?r2(t):null;
    if(!isMan(m,'pay.discount')||p.discount==null) p.discount=f.discount==null?null:f.discount;
    if(!isMan(m,'pay.expenses')||p.expenses==null){ if(any) p.expenses=m.exp_total; }
    p.total=anyOf(p.cash,p.online)?r2(z(p.cash)+z(p.online)):null;
    p.left=anyOf(p.cash,p.expenses,p.handover)?r2(z(p.cash)-z(p.expenses)-z(p.handover)):null;
    if(!isMan(m,'given.amount')||m.given.amount==null) m.given.amount=p.handover==null?null:p.handover;
    if(!isMan(m,'received.amount')||m.received.amount==null) m.received.amount=p.handover==null?null:p.handover;
  }
  /* the same arithmetic as CounterForm::hoNormalize() */
  function calcHo(m){
    var keys=['pax','cash','online','discount','expenses','handover','total'],tot={};
    keys.forEach(function(k){tot[k]=null;});
    (m.rows||[]).forEach(function(r){ if(!r) return;
      r.total=anyOf(r.cash,r.online)?r2(z(r.cash)+z(r.online)):null;
      keys.forEach(function(k){ if(anyOf(r[k])) tot[k]=r2(z(tot[k])+r[k]); });
    });
    m.tot=tot;
    /* cc2: the location boxes mirror the first six rows (CounterForm::hoNormalize) */
    m.locs=(m.rows||[]).slice(0,6).map(function(r){ return {name:String((r&&r.name)||'').replace(/\s*(Counter|HO)$/i,'').trim(),pax:r&&anyOf(r.pax)?r.pax:null}; });
    m.loc_total=tot.pax;
    var xt=null;(m.extra||[]).forEach(function(x){if(x&&anyOf(x.amount))xt=r2(z(xt)+x.amount);});m.extra_total=xt;
    var coll=anyOf(tot.cash,tot.online)?r2(z(tot.cash)+z(tot.online)):null;
    var exp=anyOf(tot.expenses,xt)?r2(z(tot.expenses)+z(xt)):null;
    m.sum={cash:tot.cash,online:tot.online,collection:coll,discount:tot.discount,expenses:exp,handover:tot.handover,
      remaining:anyOf(coll,exp,tot.handover)?r2(z(coll)-z(exp)-z(tot.handover)):null};
  }

  function Form(sheet,model,opt){
    this.el=sheet;this.m=model||{};this.kind=sheet.getAttribute('data-form');this.opt=opt||{};
    this.m.manual=this.m.manual||[];this.bad={};var self=this;
    sheet.addEventListener('input',function(ev){self.onInput(ev.target);});
    sheet.addEventListener('change',function(ev){ if(ev.target.type==='checkbox'||ev.target.type==='date') self.onInput(ev.target); });
    sheet.addEventListener('click',function(ev){ var b=ev.target.closest&&ev.target.closest('[data-addrow]'); if(!b) return;
      var tr=sheet.querySelector('tr.cf-more[hidden]'); if(tr){ tr.hidden=false; var i=tr.querySelector('input'); if(i) i.focus(); }
      if(!sheet.querySelector('tr.cf-more[hidden]')) b.hidden=true; });
    sheet.addEventListener('blur',function(ev){ if(ev.target.matches&&ev.target.matches('input[data-n]')) self.paint(); },true);
    this.recalc();this.paint();
  }
  Form.prototype.onInput=function(el){
    var k=el.getAttribute('data-k'); if(!k||el.hasAttribute('data-out')) return;
    if(el.type==='checkbox'&&k==='bus'){
      var v=el.getAttribute('data-v');
      this.el.querySelectorAll('input[data-k="bus"]').forEach(function(c){ if(c!==el) c.checked=false; });
      this.m.bus=el.checked?v:'';
    } else if(el.hasAttribute('data-n')){
      var n=num(el.value);
      if(n!==null&&isNaN(n)){ this.bad[k]=1; el.setAttribute('aria-invalid','true'); return; }
      delete this.bad[k]; el.removeAttribute('aria-invalid');
      set(this.m,k,n);
      if(el.hasAttribute('data-auto')){
        var i=this.m.manual.indexOf(k);
        if(n===null){ if(i>=0) this.m.manual.splice(i,1); } else if(i<0){ this.m.manual.push(k); }
      }
    } else {
      set(this.m,k,el.value);
      if(k==='date'&&this.opt.onDate) this.opt.onDate(el.value,this);
    }
    this.recalc();this.paint(el);
    if(this.opt.onChange) this.opt.onChange(this);
  };
  Form.prototype.recalc=function(){ if(this.kind==='ho') calcHo(this.m); else calcCounter(this.m); };
  Form.prototype.paint=function(skip){
    var m=this.m,act=document.activeElement;
    this.el.querySelectorAll('[data-k]').forEach(function(el){
      var k=el.getAttribute('data-k');
      if(el.type==='checkbox'){ el.checked=(m.bus||'')===el.getAttribute('data-v'); return; }
      if(el===skip||el===act) { if(el.hasAttribute('data-auto')) el.classList.toggle('man',isMan(m,k)); return; }
      var v=get(m,k);
      el.value=el.hasAttribute('data-n')?fmt(v):(v==null?'':String(v));
      if(el.hasAttribute('data-auto')) el.classList.toggle('man',isMan(m,k));
    });
    this.el.querySelectorAll('[data-t]').forEach(function(el){ var v=get(m,el.getAttribute('data-t')); el.textContent=v==null?'':String(v); });
  };
  Form.prototype.load=function(model){ this.m=model||{};this.m.manual=this.m.manual||[];this.bad={};this.recalc();this.paint(); };
  Form.prototype.data=function(){ return JSON.parse(JSON.stringify(this.m)); };
  Form.prototype.valid=function(){ return Object.keys(this.bad).length===0; };
  Form.prototype.clear=function(keep){
    var m={manual:[]};(keep||[]).forEach(function(k){ var v=get(this.m,k); if(v!==undefined) set(m,k,v); },this);
    this.load(m);
  };

  function uuid(){
    if(window.crypto&&crypto.randomUUID) return crypto.randomUUID();
    var b=new Uint8Array(16);(window.crypto||{getRandomValues:function(a){for(var i=0;i<a.length;i++)a[i]=Math.floor(Math.random()*256);return a;}}).getRandomValues(b);
    b[6]=(b[6]&15)|64;b[8]=(b[8]&63)|128;var h=[];for(var i=0;i<16;i++)h.push((b[i]+256).toString(16).slice(1));
    return h.slice(0,4).join('')+'-'+h.slice(4,6).join('')+'-'+h.slice(6,8).join('')+'-'+h.slice(8,10).join('')+'-'+h.slice(10).join('');
  }
  function store(k,v){ try{ if(v===undefined) return JSON.parse(localStorage.getItem(k)||'null'); if(v===null) localStorage.removeItem(k); else localStorage.setItem(k,JSON.stringify(v)); }catch(e){ return null; } }
  function msg(el,text,kind){ if(!el) return; el.className='cf-msg '+(kind||'info'); el.textContent=text||''; }
  function api(url,body,headers){
    var o={method:body?'POST':'GET',headers:{'Accept':'application/json'},credentials:'same-origin'};
    if(body){o.headers['Content-Type']='application/json';o.body=JSON.stringify(body);}
    for(var h in (headers||{})) o.headers[h]=headers[h];
    return fetch(url,o).then(function(r){return r.json().catch(function(){return {ok:false,error:'सर्भर जवाफ मिलेन · Bad server answer ('+r.status+')'};});});
  }
  /* cc2: the sheet as a real A4 PDF file (the server draws it from these figures, totals again) */
  function pdf(kind,data,btn,M){
    var old=btn?btn.innerHTML:'';if(btn){btn.disabled=true;btn.innerHTML='⏳ PDF…';}
    var done=function(){ if(btn){btn.disabled=false;btn.innerHTML=old;} };
    return fetch('/api/counter-form.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'pdf',form:kind,data:data})})
      .then(function(r){ var ct=r.headers.get('Content-Type')||'';
        if(!r.ok||ct.indexOf('pdf')<0) return r.json().catch(function(){return {};}).then(function(j){ throw new Error((j&&j.error)||('PDF '+r.status)); });
        var cd=r.headers.get('Content-Disposition')||'',m=/filename="([^"]+)"/.exec(cd);
        return r.blob().then(function(b){ var a=document.createElement('a');a.href=URL.createObjectURL(b);a.download=m?m[1]:'SHG-form.pdf';
          document.body.appendChild(a);a.click();setTimeout(function(){URL.revokeObjectURL(a.href);a.remove();},30000);
          done();if(M)msg(M,'✅ PDF डाउनलोड भयो · PDF downloaded ('+a.download+')','ok'); }); })
      .catch(function(e){ done();if(M)msg(M,'❌ '+(e&&e.message?e.message:'PDF बनेन')+' · 🖨️ प्रिन्ट थिचेर "Save as PDF" पनि गर्न सकिन्छ.','err'); });
  }
  window.CF={Form:Form,num:num,fmt:fmt,uuid:uuid,store:store,msg:msg,api:api,pdf:pdf,calcCounter:calcCounter,calcHo:calcHo};
})();
JS;
    }

    /** A standalone page (no panel chrome: prints as exactly the sheet). */
    public static function pageOpen(string $title, string $extraCss = ''): string
    {
        return '<!doctype html><html lang="ne"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
            . '<meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#10285a">'
            . '<title>' . self::e($title) . '</title><link rel="icon" href="/assets/img/favicon-32.png">'
            . '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
            . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Noto+Sans+Devanagari:wght@400;600;700;800;900&display=swap">'
            . '<style>html,body{margin:0;background:#dfe6f1}body{padding:12px 10px 40px}' . self::css() . $extraCss
            . '.cf-nav{max-width:198mm;margin:0 auto 10px;display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between}'
            . '.cf-nav a{color:#10285a;font-weight:800;text-decoration:none;font-size:15px}.cf-nav h1{margin:0;font-size:18px;color:#10285a}'
            . '.cf-list{max-width:198mm;margin:0 auto 14px;background:#fff;border-radius:14px;padding:12px 14px;box-shadow:0 2px 10px rgba(16,40,90,.1)}'
            . '.cf-list h2{margin:0 0 8px;font-size:16px;color:#10285a}.cf-list table{width:100%;border-collapse:collapse;font-size:14px}'
            . '.cf-list td,.cf-list th{padding:8px 6px;border-bottom:1px solid #e3e9f3;text-align:left;vertical-align:middle}.cf-list .r{text-align:right;font-variant-numeric:tabular-nums}'
            . '.cf-list a.cf-btn,.cf-list button.cf-btn{display:inline-flex;align-items:center;min-height:40px;padding:0 12px;border-radius:10px;background:#e8eef8;color:#10285a;font-weight:800;text-decoration:none;border:0;font:inherit;font-size:14px;cursor:pointer}'
            . '.cf-list .muted{color:#5a6780;font-size:13px}.cf-list .scroll{overflow-x:auto}'
            . '@media print{body{padding:0}.cf-nav{display:none}}</style></head><body><div class="cf-wrap">';
    }

    public static function pageClose(string $script = ''): string
    {
        return '</div><script>' . self::js() . '</script>' . ($script !== '' ? '<script>' . $script . '</script>' : '') . '</body></html>';
    }

    /**
     * The counter form page's script (fill / auto-fill / save / print / draft). Config C:
     * api, csrf?, k? (morning link), desk, office, linkMode, form{id,version,status,edit}|null, data, autofill(bool).
     */
    public static function counterPageJs(): string
    {
        return <<<'JS'
(function(){
  var C=window.CFC||{},sheet=document.querySelector('.cf-sheet[data-form="counter"]');if(!sheet)return;
  var M=document.getElementById('cf-msg'),cur=C.form||null,uuid=CF.uuid(),dkey='cf-draft-'+(C.desk||'x'),tm=null,source='manual';
  var form=new CF.Form(sheet,C.data||{},{onChange:function(){clearTimeout(tm);tm=setTimeout(saveDraft,600);},onDate:function(v,f){bs(v,f);}});
  function saveDraft(){ if(cur&&cur.status&&cur.status!=='saved')return; CF.store(dkey,{at:Date.now(),uuid:uuid,id:cur?cur.id:0,data:form.data()}); }
  function bs(v,f){ if(!v){f.m.bs='';f.paint();return;} CF.api(C.api+'?action=bs&date='+encodeURIComponent(v)).then(function(r){ if(r&&r.ok){f.m.bs=r.data.bs;f.paint();} }); }
  function q(extra){ var s='';if(C.k)s+='&k='+encodeURIComponent(C.k);if(C.desk&&!C.k)s+='&desk='+encodeURIComponent(C.desk);return s+(extra||''); }
  function hdr(){ return C.csrf?{'X-CSRF-Token':C.csrf}:{}; }
  function chip(){ var el=document.getElementById('cf-status');if(!el)return; if(!cur){el.textContent='नयाँ फारम · New form';el.className='cf-chip';return;}
    el.textContent=(cur.statusNe||cur.status)+' · '+(cur.statusEn||'')+' #'+cur.id;el.className='cf-chip '+cur.status;
    var ro=cur.status==='approved'||(cur.status==='checked'&&!C.office);
    var sv=document.getElementById('cf-save');if(sv)sv.disabled=ro; }
  /* a draft from this phone comes back (not over a saved form opened by id) */
  var d=CF.store(dkey);
  if(d&&d.data&&!cur&&Date.now()-d.at<36*3600e3){ form.load(d.data);uuid=d.uuid||uuid;CF.msg(M,'↩️ अघिको नसेभ गरेको फारम फर्कियो · Your unsaved draft is back.','info'); }
  if(!form.m.date){ form.m.date=C.day;form.paint();bs(C.day,form); }
  chip();
  var af=document.getElementById('cf-auto');
  if(af) af.addEventListener('click',function(){
    var day=form.m.date||C.day,bus=form.m.bus||'';
    af.disabled=true;CF.msg(M,'⏳ सिस्टमबाट ल्याउँदै · Bringing the system figures…','info');
    CF.api(C.api+'?action=autofill&day='+encodeURIComponent(day)+'&bus='+encodeURIComponent(bus)+q()).then(function(r){
      af.disabled=false;
      if(!r||!r.ok){CF.msg(M,'❌ '+((r&&r.error)||'मिलेन · Failed'),'err');return;}
      var keep={filled_by:form.m.filled_by,given:form.m.given,received:form.m.received,note:form.m.note};
      var nd=r.data.data;nd.filled_by=keep.filled_by||'';
      if(keep.given&&keep.given.name){nd.given=nd.given||{};nd.given.name=keep.given.name;}
      if(keep.received&&keep.received.name){nd.received=nd.received||{};nd.received.name=keep.received.name;}
      form.load(nd);source='auto';saveDraft();
      var h=document.querySelector('[data-hint="handover"]');if(h)h.textContent=(r.data.hints||[]).join(' · ');
      C.schedule=r.data.schedule||0;
      CF.msg(M,'✅ सिस्टमको हिसाब भरियो - जाँचेर मिलाउनुहोस्, अनि सेभ · System figures filled - check, correct, then Save.','ok');
    }).catch(function(){af.disabled=false;CF.msg(M,'📶 नेट छैन · No connection - type the figures, they stay on this phone.','err');});
  });
  var sv=document.getElementById('cf-save');
  if(sv) sv.addEventListener('click',function(){
    if(!form.valid()){CF.msg(M,'❌ रातो बक्सको अंक मिलेन · A number in a red box looks wrong.','err');return;}
    if(!(form.m.filled_by||'').trim()){CF.msg(M,'✍️ तल "Counter Incharge / काउन्टर इन्चार्ज" बक्समा आफ्नो नाम लेख्नुहोस् · Write your name in the "Counter Incharge" box.','err');var f=sheet.querySelector('[data-k="filled_by"]');if(f)f.focus();return;}
    sv.disabled=true;CF.msg(M,'⏳ सेभ हुँदै · Saving…','info');
    var body={action:'save',data:form.data(),source:source,client_uuid:uuid,schedule_id:C.schedule||0};
    if(cur){body.id=cur.id;body.version=cur.version;if(cur.edit)body.edit=cur.edit;}
    if(C.k)body.k=C.k; else if(C.desk)body.desk=C.desk;
    CF.api(C.api,body,hdr()).then(function(r){
      sv.disabled=false;
      if(!r||!r.ok){CF.msg(M,'❌ '+((r&&r.error)||'सेभ भएन · Not saved'),'err');return;}
      cur=r.data.form;cur.edit=r.data.edit;form.load(cur.data);CF.store(dkey,null);chip();
      if(C.k){ var mine=CF.store('cf-mine-'+C.desk)||[];mine=mine.filter(function(x){return x.id!==cur.id&&Date.now()-x.at<48*3600e3;});
        mine.unshift({id:cur.id,edit:cur.edit,at:Date.now(),label:(cur.day||'')+' '+(cur.bus||'')+' · '+(cur.filledBy||'')});CF.store('cf-mine-'+C.desk,mine.slice(0,12));mineList(); }
      else if(history.replaceState){ var u=new URL(location.href);u.searchParams.set('id',cur.id);history.replaceState(null,'',u.toString()); }
      CF.msg(M,'✅ सेभ भयो #'+cur.id+' - अब प्रिन्ट / PDF गर्न सकिन्छ · Saved. You can print / save as PDF now.','ok');
    }).catch(function(){sv.disabled=false;CF.msg(M,'📶 नेट छैन - फारम यही फोनमा छ, नेट आएपछि फेरि सेभ थिच्नुहोस् · No connection - the form stays on this phone; press Save again when online.','err');});
  });
  var pr=document.getElementById('cf-print');if(pr)pr.addEventListener('click',function(){window.print();});
  var pd=document.getElementById('cf-pdf');if(pd)pd.addEventListener('click',function(){ if(!form.valid()){CF.msg(M,'❌ रातो बक्सको अंक मिलेन · A number in a red box looks wrong.','err');return;} CF.pdf('counter',form.data(),pd,M); });
  var nw=document.getElementById('cf-new');
  if(nw) nw.addEventListener('click',function(){
    if(!confirm('नयाँ खाली फारम खोल्ने? · Start a new empty form?'))return;
    cur=null;uuid=CF.uuid();source='manual';CF.store(dkey,null);
    form.clear(['counter_no','counter_mob','counter_name','date','bs','filled_by']);chip();CF.msg(M,'','info');
    if(!C.k&&history.replaceState){var u=new URL(location.href);u.searchParams.delete('id');history.replaceState(null,'',u.toString());}
  });
  function mineList(){
    var box=document.getElementById('cf-mine');if(!box||!C.k)return;
    var mine=(CF.store('cf-mine-'+C.desk)||[]).filter(function(x){return Date.now()-x.at<48*3600e3;});
    box.innerHTML='';if(!mine.length){box.parentNode.style.display='none';return;}box.parentNode.style.display='';
    mine.forEach(function(x){var b=document.createElement('button');b.type='button';b.className='cf-btn';b.textContent='📄 #'+x.id+' '+x.label;
      b.addEventListener('click',function(){CF.api(C.api+'?action=get&id='+x.id+'&edit='+encodeURIComponent(x.edit)+q()).then(function(r){
        if(!r||!r.ok){CF.msg(M,'❌ '+((r&&r.error)||'खुलेन · Could not open'),'err');return;}
        cur=r.data.form;cur.edit=x.edit;form.load(cur.data);chip();CF.msg(M,'📄 #'+cur.id+' खुल्यो · opened','info');window.scrollTo(0,0);});});
      box.appendChild(b);box.appendChild(document.createTextNode(' '));});
  }
  mineList();
})();
JS;
    }

    /** JSON for a <script> block. */
    /* =================================================================
     *  cs1 (owner 3 Dec 2026): the SIMPLE form - "मान्छे र पैसा कति भयो"
     * ================================================================= */

    /**
     * One phone screen: people, cash, QR / online, expense, sent to the office, name. It saves the SAME
     * counter_forms row as the full sheet (kind = simple), so the day's main account picks it up at once.
     *
     * @param array{key:string,name:string,currency:string} $info CounterForm::desk()
     */
    public static function simpleSheet(array $info, string $day): string
    {
        $cur = strtoupper($info['currency']) === 'NPR' ? 'NPR' : 'INR';
        $sym = $cur === 'NPR' ? 'रू' : '₹';
        $acct = $cur === 'NPR' ? '🇳🇵 नेपाल हिसाब (रू)' : '🇮🇳 भारत हिसाब (₹)';
        $yday = addDaysISO($day, -1);
        $money = static function (string $id, string $label, string $hint = '') use ($sym): string {
            return '<label class="cs-row" for="' . $id . '"><span class="cs-l">' . $label . ($hint !== '' ? '<small>' . $hint . '</small>' : '') . '</span>'
                . '<span class="cs-in"><b>' . $sym . '</b><input id="' . $id . '" inputmode="decimal" autocomplete="off" placeholder="0"></span></label>';
        };
        return '<div class="cs-card" data-cur="' . self::e($cur) . '">'
            . '<div class="cs-head"><div class="cs-acct">' . self::e($acct) . '</div><div class="cs-desk">' . self::e($info['name'] !== '' ? $info['name'] : $info['key']) . '</div></div>'
            . '<div class="cs-day"><button type="button" class="cs-d on" data-day="' . self::e($day) . '">आज · Today<small>' . self::e(CounterForm::bs($day)) . '</small></button>'
            . '<button type="button" class="cs-d" data-day="' . self::e($yday) . '">हिजो · Yesterday<small>' . self::e(CounterForm::bs($yday)) . '</small></button></div>'
            . '<label class="cs-row big" for="cs-pax"><span class="cs-l">👥 कति जना यात्रु?<small>How many passengers</small></span>'
            . '<span class="cs-in"><b>👤</b><input id="cs-pax" inputmode="numeric" autocomplete="off" placeholder="0"></span></label>'
            . $money('cs-cash', '💵 नगद', 'Cash received')
            . $money('cs-online', '📲 QR / अनलाइन', 'QR / online received')
            . '<div class="cs-sum"><span>💰 जम्मा पैसा · Total</span><b id="cs-total">' . $sym . ' 0</b></div>'
            . $money('cs-exp', '🧾 खर्च', 'Expense (if any)')
            . '<label class="cs-row" for="cs-expd"><span class="cs-l">खर्च केमा?<small>What for (optional)</small></span>'
            . '<span class="cs-in"><input id="cs-expd" maxlength="100" autocomplete="off" placeholder="चिया, भाडा…"></span></label>'
            . $money('cs-hand', '🏦 अफिस / बैंकमा पठाएको', 'Sent to office / bank (if any)')
            . '<div class="cs-sum left"><span>🤲 हातमा बाँकी नगद · Cash in hand</span><b id="cs-left">' . $sym . ' 0</b></div>'
            . '<label class="cs-row" for="cs-name"><span class="cs-l">✍️ भर्नेको नाम<small>Your name</small></span>'
            . '<span class="cs-in"><input id="cs-name" maxlength="80" autocomplete="name" placeholder="नाम"></span></label>'
            . '<button type="button" class="cs-save" id="cs-save">💾 सेभ गर्ने · Save</button>'
            . '<div class="cf-msg" id="cf-msg"></div>'
            . '<p class="cs-foot">सेभ गरेपछि हेड अफिसको मुख्य हिसाबमा आफैं जोडिन्छ। फेरि सेभ गरे त्यही फारम सच्चिन्छ (नयाँ बन्दैन)।<br>'
            . 'Saving adds it to the head office\'s main account by itself. Saving again corrects the same form.</p>'
            . '</div>';
    }

    public static function simpleCss(): string
    {
        return '.cs-card{max-width:480px;margin:0 auto;background:#fff;border-radius:18px;padding:16px;box-shadow:0 4px 18px rgba(16,40,90,.12)}'
            . '.cs-head{display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:12px}'
            . '.cs-acct{font-weight:900;color:#10285a;font-size:17px}.cs-desk{font-weight:700;color:#5a6780;font-size:14px;text-align:right}'
            . '.cs-day{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:12px}'
            . '.cs-d{min-height:52px;border-radius:12px;border:2px solid #d5deec;background:#f5f8fd;color:#10285a;font:inherit;font-weight:800;font-size:16px;cursor:pointer}'
            . '.cs-d small{display:block;font-weight:600;font-size:12px;color:#5a6780}.cs-d.on{border-color:#10285a;background:#10285a;color:#fff}.cs-d.on small{color:#dfe6f1}'
            . '.cs-row{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 0;border-bottom:1px solid #eef2f8}'
            . '.cs-l{font-weight:800;color:#1b2740;font-size:17px}.cs-l small{display:block;font-weight:600;font-size:12px;color:#5a6780}'
            . '.cs-in{display:flex;align-items:center;gap:6px;flex:0 0 46%}.cs-in b{color:#10285a;font-size:18px}'
            . '.cs-in input{width:100%;min-height:52px;box-sizing:border-box;border:2px solid #cfd9ea;border-radius:12px;padding:0 12px;font:inherit;font-size:22px;font-weight:800;text-align:right;color:#10285a;background:#fbfcff}'
            . '#cs-expd,#cs-name{font-size:17px;text-align:left;font-weight:700}.cs-in input:focus{outline:none;border-color:#e8731a}.cs-in input.bad{border-color:#d33;background:#fff2f2}'
            . '.cs-row.big .cs-l{font-size:19px}.cs-sum{display:flex;justify-content:space-between;align-items:center;margin:10px 0;padding:12px 14px;border-radius:12px;background:#eaf6ee;font-weight:800;color:#145c32}'
            . '.cs-sum b{font-size:22px;white-space:nowrap}.cs-sum span{flex:1;padding-right:8px}.cs-sum.left{background:#fff4e8;color:#8a4a0c}'
            . '.cs-save{width:100%;min-height:58px;margin-top:14px;border:0;border-radius:14px;background:#e8731a;color:#fff;font:inherit;font-size:20px;font-weight:900;cursor:pointer}'
            . '.cs-save:disabled{opacity:.6}.cs-foot{color:#5a6780;font-size:13px;margin:12px 0 0;line-height:1.5}'
            . '.cs-top{max-width:480px;margin:0 auto 10px;display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}'
            . '.cs-top h1{margin:0;font-size:18px;color:#10285a}.cs-top a{color:#10285a;font-weight:800;font-size:14px}'
            . '.cs-card .cf-msg{margin:12px 0 0}';
    }

    /** Config window.CSC: api, k? (morning link) | csrf + desk (signed in), day, cur. */
    public static function simplePageJs(): string
    {
        return <<<'JS'
(function(){
  var C=window.CSC||{},M=document.getElementById('cf-msg'),$=function(id){return document.getElementById(id);};
  var sym=C.cur==='NPR'?'रू ':'₹ ',day=C.day,cur=null,uuid=CF.uuid();
  var ids=['cs-pax','cs-cash','cs-online','cs-exp','cs-hand'];
  function key(){return 'cs-'+(C.desk||'x')+'-'+day;}
  function v(id){var x=CF.num($(id).value);return x;}
  function money(n){return sym+(CF.fmt(Math.round(n||0))||'0');}
  function calc(){
    var ok=true;ids.forEach(function(id){var x=v(id),el=$(id);var bad=(x!==null&&isNaN(x))||(id==='cs-pax'&&x!==null&&!isNaN(x)&&x!==Math.floor(x));el.classList.toggle('bad',bad);if(bad)ok=false;});
    var z=function(id){var x=v(id);return x===null||isNaN(x)?0:x;};
    $('cs-total').textContent=money(z('cs-cash')+z('cs-online'));
    $('cs-left').textContent=money(z('cs-cash')-z('cs-exp')-z('cs-hand'));
    return ok;
  }
  function fill(f){
    var d=(f&&f.data)||{},p=d.pay||{},e=(d.exp||[])[0]||{};
    var put=function(id,x){$(id).value=(x===null||x===undefined||x===0&&id!=='cs-pax')?'':String(x);};
    put('cs-pax',d.seats?d.seats.total:null);put('cs-cash',p.cash);put('cs-online',p.online);put('cs-exp',p.expenses);put('cs-hand',p.handover);
    $('cs-expd').value=e.detail&&e.detail!=='खर्च'?e.detail:'';if(d.filled_by)$('cs-name').value=d.filled_by;calc();
  }
  function setDay(d){
    day=d;Array.prototype.forEach.call(document.querySelectorAll('.cs-d'),function(b){b.classList.toggle('on',b.getAttribute('data-day')===d);});
    var s=CF.store(key());cur=s&&s.id?s:null;uuid=(s&&s.uuid)||CF.uuid();
    if(cur){
      CF.api(C.api+'?action=get&id='+cur.id+(C.k?'&edit='+encodeURIComponent(cur.edit||'')+'&k='+encodeURIComponent(C.k):'')).then(function(r){
        if(r&&r.ok){cur.version=r.data.form.version;fill(r.data.form);CF.msg(M,'📄 यो दिनको फारम खुल्यो - सच्याएर फेरि सेभ गर्न सकिन्छ · This day\'s form is open - correct and save again.','info');}
        else{cur=null;CF.store(key(),null);ids.concat(['cs-expd']).forEach(function(id){$(id).value='';});calc();CF.msg(M,'','info');}
      }).catch(function(){});
    } else if(!cur){ ids.concat(['cs-expd']).forEach(function(id){$(id).value='';});calc();CF.msg(M,'','info'); }
  }
  Array.prototype.forEach.call(document.querySelectorAll('.cs-d'),function(b){b.addEventListener('click',function(){setDay(b.getAttribute('data-day'));});});
  ids.forEach(function(id){$(id).addEventListener('input',calc);});
  var nm=CF.store('cs-name-'+(C.desk||'x'));if(nm&&!$('cs-name').value)$('cs-name').value=nm;
  setDay(day);
  $('cs-save').addEventListener('click',function(){
    if(!calc()){CF.msg(M,'❌ रातो बक्सको अंक मिलेन (अंक मात्र लेख्नुहोस्) · A number in a red box looks wrong.','err');return;}
    var pax=v('cs-pax'),cash=v('cs-cash'),onl=v('cs-online'),exp=v('cs-exp'),hand=v('cs-hand'),name=($('cs-name').value||'').trim(),det=($('cs-expd').value||'').trim();
    if(pax===null&&cash===null&&onl===null){CF.msg(M,'👥 यात्रु वा 💵 पैसा लेख्नुहोस् · Write the passengers or the money.','err');$('cs-pax').focus();return;}
    if(!name){CF.msg(M,'✍️ आफ्नो नाम लेख्नुहोस् · Write your name.','err');$('cs-name').focus();return;}
    var data={kind:'simple',date:day,counter_no:C.desk||'',counter_name:C.deskName||'',counter_mob:C.deskMob||'',
      seats:{total:pax},manual:['seats.total'],pay:{cash:cash,online:onl,handover:hand},
      exp:(exp!==null||det)?[{detail:det||'खर्च',amount:exp}]:[],filled_by:name};
    var body={action:'save',data:data,source:'manual',client_uuid:uuid};
    if(cur&&cur.id){body.id=cur.id;if(cur.version)body.version=cur.version;if(cur.edit)body.edit=cur.edit;}
    if(C.k)body.k=C.k; else body.desk=C.desk;
    var b=$('cs-save');b.disabled=true;CF.msg(M,'⏳ सेभ हुँदै · Saving…','info');
    CF.api(C.api,body,C.csrf?{'X-CSRF-Token':C.csrf}:{}).then(function(r){
      b.disabled=false;
      if(!r||!r.ok){
        if(r&&r.why==='version'&&cur){cur=null;CF.store(key(),null);}
        CF.msg(M,'❌ '+((r&&r.error)||'सेभ भएन · Not saved'),'err');return;}
      var f=r.data.form;cur={id:f.id,version:f.version,edit:r.data.edit,uuid:uuid};CF.store(key(),cur);CF.store('cs-name-'+(C.desk||'x'),name);
      CF.msg(M,'✅ सेभ भयो #'+f.id+' - मुख्य हिसाबमा जोडियो · Saved and added to the main account.','ok');
    }).catch(function(){b.disabled=false;CF.msg(M,'📶 नेट छैन - नेट आएपछि फेरि सेभ थिच्नुहोस् · No connection - press Save again when online.','err');});
  });
  calc();
})();
JS;
    }

    public static function json(mixed $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
}
