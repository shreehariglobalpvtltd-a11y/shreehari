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

    private static function header(bool $centered, string $sub): string
    {
        $logo = '<img class="cf-logo" src="/assets/img/logo-mark.png" alt="S Hari Global" width="110" height="57">';
        return '<div class="cf-brand' . ($centered ? ' cf-brand-c' : '') . '">' . $logo . '<div class="cf-brand-t">'
             . '<div class="cf-om">॥ ॐ नमो भगवते वासुदेवाय नमः ॥</div>'
             . '<div class="cf-co">S HARI <span>GLOBAL</span> PVT LTD</div>'
             . '<div class="cf-sub">' . $sub . '</div></div></div>';
    }

    private static function footer(): string
    {
        return '<div class="cf-foot">Thank You for Your Visit <i>•</i> S HARI GLOBAL PVT LTD <i>•</i> Safe Journey | Happy Travel | Visit Again</div>';
    }

    /* =================================================================
     *  DAILY COUNTER ACCOUNT
     * ================================================================= */

    /**
     * @param array<string,mixed> $d   CounterForm::normalize() data
     * @param array<string,mixed> $opt blank(bool)
     */
    public static function counterSheet(array $d, array $opt = []): string
    {
        $blank = (bool) ($opt['blank'] ?? false);
        $h = '<div class="cf-sheet cf-counter" data-form="counter">';
        $flags = '<b>IN</b> <img src="/assets/img/flag-in.svg" alt="" width="14" height="10"> ⇄ <img src="/assets/img/flag-np.svg" alt="" width="9" height="11"> <b>NP</b>';
        $h .= '<div class="cf-top">' . self::header(false,
                'shreehariglobal.in <span class="cf-sep">|</span> ' . $flags . '<br>HO: <b>' . CounterForm::HO_PHONE . '</b> <span class="cf-sep">|</span> WhatsApp: <b class="cf-green">' . CounterForm::WA_PHONE . '</b>')
            . '<div class="cf-cbox">'
            . '<label><span>COUNTER NO.<small>काउन्टर नं.:</small></span>' . self::in('counter_no', $d['counter_no'] ?? '', 'cf-box', ['max' => 20, 'label' => 'Counter no.']) . '</label>'
            . '<label><span>COUNTER MOB.<small>फोन नं.:</small></span>' . self::in('counter_mob', $d['counter_mob'] ?? '', 'cf-box', ['max' => 24, 'label' => 'Counter mobile', 'type' => 'tel']) . '</label>'
            . '</div></div>';

        $h .= '<div class="cf-title"><span>DAILY COUNTER ACCOUNT</span> <i>/</i> <span>दैनिक काउन्टर हिसाब</span></div>';

        $h .= '<div class="cf-buses">';
        foreach (CounterForm::buses() as $b) {
            $on = !$blank && ($d['bus'] ?? '') === $b['code'];
            $h .= '<label class="cf-bus"><span class="cf-bus-h"><input type="checkbox" data-k="bus" data-v="' . self::e($b['code']) . '"' . ($on ? ' checked' : '')
                . ' aria-label="' . self::e($b['name']) . '"><i>' . self::e($b['name']) . '</i></span><b>' . self::e($b['phone']) . '</b></label>';
        }
        $h .= '</div>';

        $bs = (string) ($d['bs'] ?? '');
        $h .= '<div class="cf-info">'
            . '<label class="w1"><span>Date / मिति:</span>' . self::in('date', $d['date'] ?? '', 'cf-line', ['type' => $blank ? 'text' : 'date', 'label' => 'Date'])
            . '<em class="cf-bs" data-t="bs">' . self::e($bs) . '</em></label>'
            . '<label class="w2"><span>Route / मार्ग:</span>' . self::in('route', $d['route'] ?? '', 'cf-line', ['max' => 60]) . '</label>'
            . '<label class="w1"><span>Counter Name / काउन्टर:</span>' . self::in('counter_name', $d['counter_name'] ?? '', 'cf-line', ['max' => 60]) . '</label>'
            . '<label class="w1"><span>Bus No. / बस नं.:</span>' . self::in('bus_no', $d['bus_no'] ?? '', 'cf-line', ['max' => 24]) . '</label>'
            . '<label class="w2"><span>Driver / चालक:</span>' . self::in('driver', $d['driver'] ?? '', 'cf-line', ['max' => 60]) . '</label>'
            . '<label class="w1"><span>Ticket / Chalani No. / टिकट नं.:</span>' . self::in('chalani_no', $d['chalani_no'] ?? '', 'cf-line', ['max' => 40]) . '</label>'
            . '<label class="w3"><span>Filled by / फारम भर्ने:</span>' . self::in('filled_by', $d['filled_by'] ?? '', 'cf-line', ['max' => 80, 'ph' => $blank ? '' : 'नाम लेख्नुहोस् · your name']) . '</label>'
            . '</div>';

        $seats = [
            ['reserved', 'RESERVED SEAT', 'आरक्षित सिट'], ['online', 'ONLINE BOOKED', 'अनलाइन बुकिङ'], ['offline', 'OFFLINE BOOKED', 'अफलाइन बुकिङ'],
            ['sleeper', 'SLEEPER', 'स्लीपर'], ['seater', 'SEATER', 'सिटर'], ['total', 'TOTAL PASSENGERS', 'कुल यात्रु'],
        ];
        $h .= '<div class="cf-seats">';
        foreach ($seats as [$k, $en, $ne]) {
            $h .= '<label class="cf-seat' . ($k === 'total' ? ' tot' : '') . '"><span>' . $en . '<small>' . $ne . '</small></span>'
                . self::in('seats.' . $k, $d['seats'][$k] ?? null, 'cf-big', ['n' => true, 'auto' => $k === 'total', 'label' => $en]) . '</label>';
        }
        $h .= '</div>';

        $f = $d['fare'] ?? [];
        $h .= '<div class="cf-fare">'
            . '<label><span>Total Passengers<small>कुल यात्रु</small></span>' . self::in('fare.pax', $f['pax'] ?? null, 'cf-box', ['n' => true, 'auto' => true, 'label' => 'Total passengers']) . '</label>'
            . '<i class="op">×</i>'
            . '<label><span>Fare Rate<small>भाडा दर (₹)</small></span>' . self::in('fare.rate', $f['rate'] ?? null, 'cf-box', ['n' => true, 'label' => 'Fare rate']) . '</label>'
            . '<i class="op">=</i>'
            . '<label><span>Gross Fare<small>जम्मा भाडा (₹)</small></span>' . self::in('fare.gross', $f['gross'] ?? null, 'cf-box', ['n' => true, 'auto' => true, 'label' => 'Gross fare']) . '</label>'
            . '<i class="op">−</i>'
            . '<label><span>Discount<small>छुट (₹)</small></span>' . self::in('fare.discount', $f['discount'] ?? null, 'cf-box', ['n' => true, 'label' => 'Discount']) . '</label>'
            . '<i class="op">=</i>'
            . '<label class="net"><span>NET TOTAL FARE<small>कुल खुद भाडा (₹)</small></span>' . self::in('fare.net', $f['net'] ?? null, 'cf-box', ['n' => true, 'out' => true, 'label' => 'Net total fare']) . '</label>'
            . '</div>';

        $h .= '<div class="cf-two">';
        $h .= '<div class="cf-card cf-exp"><div class="cf-ch">EXPENSES <i>/</i> <em>खर्च विवरण</em></div><table><thead><tr>'
            . '<th class="sn">S.N.</th><th>Type<small>प्रकार</small></th><th>Detail<small>विवरण</small></th><th class="amt">Amount<small>रकम (₹)</small></th></tr></thead><tbody>';
        for ($i = 0; $i < CounterForm::EXP_ROWS; $i++) {
            $r = $d['exp'][$i] ?? [];
            $h .= '<tr><td class="sn">' . ($i + 1) . '</td><td>' . self::in('exp.' . $i . '.type', $r['type'] ?? '', 'cf-cell', ['max' => 40, 'label' => 'Expense ' . ($i + 1) . ' type'])
                . '</td><td>' . self::in('exp.' . $i . '.detail', $r['detail'] ?? '', 'cf-cell', ['max' => 80, 'label' => 'Expense ' . ($i + 1) . ' detail'])
                . '</td><td class="amt">' . self::in('exp.' . $i . '.amount', $r['amount'] ?? null, 'cf-cell', ['n' => true, 'label' => 'Expense ' . ($i + 1) . ' amount']) . '</td></tr>';
        }
        $h .= '</tbody><tfoot><tr><td colspan="3">TOTAL EXPENSES / कुल खर्च (₹)</td><td class="amt">'
            . self::in('exp_total', $d['exp_total'] ?? null, 'cf-cell', ['n' => true, 'out' => true, 'label' => 'Total expenses']) . '</td></tr></tfoot></table></div>';

        $p = $d['pay'] ?? [];
        $pr = static fn(string $k, string $en, string $ne, array $o = [], string $cls = ''): string
            => '<label class="cf-pr' . ($cls !== '' ? ' ' . $cls : '') . '"><span>' . $en . '<small>' . $ne . '</small></span>'
               . self::in('pay.' . $k, $p[$k] ?? null, 'cf-box', ['n' => true, 'label' => $en] + $o) . '</label>';
        $h .= '<div class="cf-card cf-pay"><div class="cf-ch">PAYMENT &amp; CASH ACCOUNT <i>/</i> <em>भुक्तानी तथा नगद हिसाब</em></div>'
            . $pr('cash', '1. Cash Collection (₹):', 'नगद संकलन (₹)')
            . $pr('online', '2. Online Collection (₹):', 'अनलाइन संकलन (₹)')
            . $pr('total', 'TOTAL (Cash + Online) (₹):', 'कुल संकलन (नगद + अनलाइन) (₹)', ['out' => true], 'hl')
            . $pr('discount', '3. Total Discount (₹):', 'कुल छुट (₹)', ['auto' => true])
            . $pr('expenses', '4. Less: Expenses (₹):', 'घटाउने: कुल खर्च (₹)', ['auto' => true])
            . $pr('handover', '5. Less: Handover (₹):', 'घटाउने: हस्तान्तरण रकम (₹)')
            . $pr('left', 'CASH LEFT WITH ME (₹):', 'आफूसँग बाँकी नगद (₹)', ['out' => true], 'left')
            . '<div class="cf-formula">= नगद − खर्च − हस्तान्तरण · Cash − Expenses − Handover</div>'
            . '<div class="cf-hint no-print" data-hint="handover"></div>'
            . '</div>';
        $h .= '</div>';

        $person = static function (string $k, string $en, string $ne, string $cls) use ($d): string {
            $x = $d[$k] ?? [];
            return '<div class="cf-card cf-person ' . $cls . '"><div class="cf-ch2">' . $en . ' / <em>' . $ne . '</em></div>'
                . '<label><span>Name / नाम:</span>' . self::in($k . '.name', $x['name'] ?? '', 'cf-line', ['max' => 80]) . '</label>'
                . '<label><span>Amount / रकम (₹):</span>' . self::in($k . '.amount', $x['amount'] ?? null, 'cf-line', ['n' => true, 'auto' => true]) . '</label>'
                . '<label><span>Signature / सही:</span><span class="cf-sigline"></span></label></div>';
        };
        $h .= '<div class="cf-two cf-two-p">' . $person('given', 'CASH GIVEN BY', 'पैसा दिने व्यक्ति', 'blue') . $person('received', 'CASH RECEIVED BY', 'पैसा लिने व्यक्ति', 'orange') . '</div>';

        /* acct1 (owner 1 Dec 2026): the notice list is the office's own (admin/company-rules.php, CompanyRules 'counter'),
           the owner's five rules when untouched; {office} / {wa} = the numbers this form prints */
        $rulesLi = '';
        try {
            require_once INCLUDE_PATH . '/companyrules.php';
            foreach (CompanyRules::raw('counter') as $rule) {
                $rulesLi .= '<li>' . htmlspecialchars(strtr($rule, ['{office}' => CounterForm::HO_PHONE, '{wa}' => CounterForm::WA_PHONE,
                    '{report}' => CompanyRules::digits((string) max(0, Settings::getInt('report_before_min', 60)))]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</li>';
            }
        } catch (Throwable $e) {
            $rulesLi = '';
        }
        if ($rulesLi === '') {
            $rulesLi = '<li>यो आधिकारिक आर्थिक प्रमाण (Evidence) हो; सम्पूर्ण रकम र हिसाब राम्ररी नजाँची कृपया हस्ताक्षर (Signature) नगर्नुहोस्।</li>'
                . '<li>यो पैसा लेनदेनको गोप्य हिसाबकिताब हो। कतै फेला परेमा कृपया नजिकको S Hari Global Pvt. Ltd. काउन्टर वा ' . CounterForm::HO_PHONE . ' / ' . CounterForm::WA_PHONE . ' मा बुझाइदिनुहोला।</li>'
                . '<li>रकम वा यात्रु संख्यामा केरमेट (Overwriting) नगर्नुहोस्; त्रुटि भएमा सच्याएर काउन्टर इन्चार्जको सही अनिवार्य गर्नुहोस्।</li>'
                . '<li>नगद हस्तान्तरण गर्नुअघि अनलाइन भुक्तानी रसिद र नगद रकम दुवै मिलाएर मात्र बुझाउनुहोस्।</li>'
                . '<li>यो दैनिक हिसाब फारम प्रत्येक दिन समयमै हेड अफिसमा बुझाउनु अनिवार्य छ।</li>';
        }
        $h .= '<div class="cf-bottom"><div class="cf-card cf-rules"><div class="cf-ch2">IMPORTANT RULES &amp; NOTICE / <em>महत्त्वपूर्ण नियम तथा सूचना</em></div><ol>'
            . $rulesLi . '</ol></div>'
            . '<div class="cf-qrc wa"><div class="cf-qh">WHATSAPP</div>' . self::qrSvg('https://wa.me/' . preg_replace('/\D/', '', CounterForm::WA_PHONE), 'WhatsApp QR')
            . '<b>' . CounterForm::WA_PHONE . '</b><small>व्हाट्सएप नम्बर</small></div>'
            . '<div class="cf-qrc of"><div class="cf-qh">OFFICE / अफिस</div>' . self::qrSvg('tel:+' . preg_replace('/\D/', '', CounterForm::HO_PHONE), 'Office phone QR')
            . '<b>' . CounterForm::HO_PHONE . '</b><small>हेड अफिस नम्बर</small></div></div>';

        $h .= self::footer() . '</div>';
        return $h;
    }

    /* =================================================================
     *  HEAD OFFICE DAILY COLLECTION REPORT
     * ================================================================= */

    /**
     * @param array<string,mixed> $d   CounterForm::hoNormalize() data
     * @param array<string,mixed> $opt blank(bool)
     */
    public static function hoSheet(array $d, array $opt = []): string
    {
        $blank = (bool) ($opt['blank'] ?? false);
        $h = '<div class="cf-sheet cf-ho" data-form="ho">';
        $h .= '<div class="cf-top cf-top-c">' . self::header(true, 'shreehariglobal.in <span class="cf-sep">|</span> Head Office: Mehsana (<b>' . CounterForm::HO_PHONE . '</b>)') . '</div>';
        $h .= '<div class="cf-title"><span>HEAD OFFICE – DAILY COLLECTION REPORT</span> <i>/</i> <span>हेड अफिस – दैनिक संकलन विवरण</span></div>';
        $list = [];
        $order = CounterForm::hoDesks();
        usort($order, static fn(string $a, string $b): int => ($b === 'MSA') <=> ($a === 'MSA'));   // Mehsana HO first, as printed
        foreach (array_slice($order, 0, 5) as $k) {
            $ph = CounterForm::shortPhone(CounterForm::desk($k)['mobile']);
            if ($ph === '' && isset(CounterForm::DEFAULT_DESKS[$k])) {
                $ph = CounterForm::DEFAULT_DESKS[$k][1];
            }
            if ($ph !== '') {
                $list[] = '<b>' . self::e(preg_replace('/\s*Counter$/', '', CounterForm::hoName($k))) . ':</b> ' . self::e($ph);
            }
        }
        $h .= '<div class="cf-clist"><em>Counters:</em> ' . implode(' <i>|</i> ', $list) . '</div>';
        $h .= '<div class="cf-info cf-info-ho">'
            . '<label><span>Date / मिति:</span>' . self::in('date', $d['date'] ?? '', 'cf-line', ['type' => $blank ? 'text' : 'date', 'label' => 'Date']) . '<em class="cf-bs" data-t="bs">' . self::e((string) ($d['bs'] ?? '')) . '</em></label>'
            . '<label><span>Bus No. / बस नं.:</span>' . self::in('bus_no', $d['bus_no'] ?? '', 'cf-line', ['max' => 24]) . '</label>'
            . '<label><span>Route / मार्ग:</span>' . self::in('route', ($d['route'] ?? '') !== '' ? $d['route'] : 'Gujarat → Nepal', 'cf-line cf-route', ['max' => 60]) . '</label>'
            . '<label><span>Driver / चालक:</span>' . self::in('driver', $d['driver'] ?? '', 'cf-line', ['max' => 60]) . '</label>'
            . '</div>';

        $cols = [['pax', 'Pax', 'यात्रु'], ['cash', 'Cash', 'नगद (₹)'], ['online', 'Online', 'अनलाइन (₹)'], ['discount', 'Discount', 'छुट (₹)'],
            ['expenses', 'Expenses', 'खर्च (₹)'], ['handover', 'Handover', 'हस्तान्तरण (₹)'], ['total', 'Total', 'जम्मा (₹)']];
        $h .= '<div class="cf-tablewrap"><table class="cf-hot"><thead><tr><th class="sn">S.N.</th><th class="nm">Counter &amp; Contact<small>काउन्टर र नं.</small></th>';
        foreach ($cols as [, $en, $ne]) {
            $h .= '<th>' . $en . '<small>' . $ne . '</small></th>';
        }
        $h .= '</tr></thead><tbody>';
        $rows = $d['rows'] ?? [];
        foreach ($rows as $i => $r) {
            $h .= '<tr><td class="sn">' . ($i + 1) . '</td><td class="nm">'
                . '<input type="hidden" data-k="rows.' . $i . '.desk" value="' . self::e($r['desk'] ?? '') . '">'
                . self::in('rows.' . $i . '.name', $r['name'] ?? '', 'cf-nm', ['max' => 40, 'label' => 'Counter ' . ($i + 1)])
                . self::in('rows.' . $i . '.phone', $r['phone'] ?? '', 'cf-ph', ['max' => 22, 'label' => 'Counter ' . ($i + 1) . ' phone'])
                . (!$blank && (int) ($r['forms'] ?? 0) === 0 && ($r['desk'] ?? '') !== '' ? '<span class="cf-nof no-print">फारम छैन · no form</span>' : '')
                . '</td>';
            foreach ($cols as [$k, $en]) {
                $h .= '<td>' . self::in('rows.' . $i . '.' . $k, $blank ? null : ($r[$k] ?? null), 'cf-cell', ['n' => true, 'out' => $k === 'total', 'label' => $en . ' ' . ($i + 1)]) . '</td>';
            }
            $h .= '</tr>';
        }
        $h .= '</tbody><tfoot><tr><td colspan="2" class="tl">TOTAL / जम्मा</td>';
        foreach ($cols as [$k, $en]) {
            $h .= '<td>' . self::in('tot.' . $k, $blank ? null : ($d['tot'][$k] ?? null), 'cf-cell', ['n' => true, 'out' => true, 'label' => 'Total ' . $en]) . '</td>';
        }
        $h .= '</tr></tfoot></table></div>';

        $h .= '<div class="cf-sec">LOCATION-WISE PASSENGERS <em>/ स्थान अनुसार यात्रु संख्या</em></div><div class="cf-locs">';
        for ($i = 0; $i < CounterForm::LOC_BOXES; $i++) {
            $l = $d['locs'][$i] ?? [];
            $h .= '<label class="cf-loc"><span>Loc / स्थान:' . self::in('locs.' . $i . '.name', $blank ? '' : ($l['name'] ?? ''), 'cf-locn', ['max' => 30, 'label' => 'Location ' . ($i + 1)]) . '</span>'
                . self::in('locs.' . $i . '.pax', $blank ? null : ($l['pax'] ?? null), 'cf-big', ['n' => true, 'label' => 'Location ' . ($i + 1) . ' pax']) . '</label>';
        }
        $h .= '<label class="cf-loc tot"><span>TOTAL PAX<small>कुल यात्रु</small></span>' . self::in('loc_total', $blank ? null : ($d['loc_total'] ?? null), 'cf-big', ['n' => true, 'out' => true, 'label' => 'Total pax']) . '</label></div>';

        $h .= '<div class="cf-sec">HEAD OFFICE / EN-ROUTE EXTRA EXPENSES <em>/ हेड अफिस र बाटोको अतिरिक्त खर्च</em></div>'
            . '<table class="cf-xt"><thead><tr><th>Expense Type / खर्च प्रकार</th><th>Where / कहाँ</th><th>Paid By / खर्च गर्ने</th><th class="amt">Amount / रकम (₹)</th></tr></thead><tbody>';
        for ($i = 0; $i < CounterForm::HO_EXP_ROWS; $i++) {
            $x = $d['extra'][$i] ?? [];
            $h .= '<tr><td>' . self::in('extra.' . $i . '.type', $blank ? '' : ($x['type'] ?? ''), 'cf-cell', ['max' => 40, 'label' => 'Extra expense type'])
                . '</td><td>' . self::in('extra.' . $i . '.where', $blank ? '' : ($x['where'] ?? ''), 'cf-cell', ['max' => 40, 'label' => 'Where'])
                . '</td><td>' . self::in('extra.' . $i . '.by', $blank ? '' : ($x['by'] ?? ''), 'cf-cell', ['max' => 40, 'label' => 'Paid by'])
                . '</td><td class="amt">' . self::in('extra.' . $i . '.amount', $blank ? null : ($x['amount'] ?? null), 'cf-cell', ['n' => true, 'label' => 'Extra amount']) . '</td></tr>';
        }
        $h .= '</tbody><tfoot><tr><td colspan="3">TOTAL EXTRA EXPENSES / कुल अतिरिक्त खर्च (₹)</td><td class="amt">'
            . self::in('extra_total', $blank ? null : ($d['extra_total'] ?? null), 'cf-cell', ['n' => true, 'out' => true, 'label' => 'Total extra expenses']) . '</td></tr></tfoot></table>';

        $s = $blank ? [] : ($d['sum'] ?? []);
        $h .= '<div class="cf-sum"><div class="cf-sumh">FINANCIAL SUMMARY / <em>आर्थिक सारांश विवरण</em></div>'
            . '<div class="cf-sumrow"><label><span>Total Cash / कुल नगद (₹)</span>' . self::in('sum.cash', $s['cash'] ?? null, 'cf-box', ['n' => true, 'out' => true]) . '</label><i class="op">+</i>'
            . '<label><span>Total Online / कुल अनलाइन (₹)</span>' . self::in('sum.online', $s['online'] ?? null, 'cf-box', ['n' => true, 'out' => true]) . '</label><i class="op">=</i>'
            . '<label class="coll"><span>TOTAL COLLECTION / कुल संकलन (₹)</span>' . self::in('sum.collection', $s['collection'] ?? null, 'cf-box', ['n' => true, 'out' => true]) . '</label></div>'
            . '<label class="cf-dot"><span>Total Discount / कुल छुट <small>(Info)</small> (₹):</span><i></i>' . self::in('sum.discount', $s['discount'] ?? null, 'cf-box', ['n' => true, 'out' => true]) . '</label>'
            . '<label class="cf-dot"><span>Total Expenses / कुल खर्च (₹):</span><i></i>' . self::in('sum.expenses', $s['expenses'] ?? null, 'cf-box', ['n' => true, 'out' => true]) . '</label>'
            . '<label class="cf-dot"><span>Total Cash Handover / कुल हस्तान्तरण (₹):</span><i></i>' . self::in('sum.handover', $s['handover'] ?? null, 'cf-box', ['n' => true, 'out' => true]) . '</label>'
            . '<label class="cf-final"><span>FINAL REMAINING BALANCE / अन्तिम बाँकी रकम (₹):</span>' . self::in('sum.remaining', $s['remaining'] ?? null, 'cf-box', ['n' => true, 'out' => true]) . '</label>'
            . '<div class="cf-formula2">Formula: Remaining Balance (बाँकी रकम) = Total Collection (कुल संकलन) − Total Expenses (कुल खर्च) − Total Handover (हस्तान्तरण)</div></div>';

        $sg = $blank ? [] : ($d['sign'] ?? []);
        $h .= '<div class="cf-signs">'
            . '<div class="cf-sign">' . self::in('sign.prepared', $sg['prepared'] ?? '', 'cf-signin', ['max' => 60, 'label' => 'Prepared by']) . '<b>Prepared By / तयार पार्ने</b><small>Name, Amount &amp; Signature</small></div>'
            . '<div class="cf-sign">' . self::in('sign.checked', $sg['checked'] ?? '', 'cf-signin', ['max' => 60, 'label' => 'Checked by']) . '<b>Checked By / जाँच गर्ने</b><small>Accounts Signature</small></div>'
            . '<div class="cf-sign">' . self::in('sign.approved', $sg['approved'] ?? '', 'cf-signin', ['max' => 60, 'label' => 'Approved by']) . '<b>Approved By / स्वीकृत गर्ने</b><small>Head Office Signature</small></div>'
            . '</div>';
        $h .= '<div class="cf-notice">सूचना: यो आधिकारिक आर्थिक प्रमाण (Evidence) हो; हिसाब नजाँची सही नगर्नुहोस्। यो फारम कतै भेटिएमा कृपया S Hari Global Pvt. Ltd. (' . CounterForm::HO_PHONE . ') मा बुझाइदिनुहोला।</div>';
        $h .= self::footer() . '</div>';
        return $h;
    }

    /* =================================================================
     *  CSS
     * ================================================================= */

    public static function css(): string
    {
        return <<<'CSS'
.cf-wrap{--nv:#10285a;--nv2:#183a7a;--or:#f37021;--bl:#eaf1fb;--ln:#c4d2e6;--gr:#1d7f3a;--ink:#13213d;font-family:"Noto Sans Devanagari","Mukta","Noto Sans",system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:var(--ink)}
.cf-wrap *{box-sizing:border-box}
.cf-sheet{background:#fff;width:198mm;margin:0 auto 18px;padding:4mm 5mm 3mm;font-size:9pt;line-height:1.2;box-shadow:0 2px 14px rgba(16,40,90,.16);border-radius:2px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
:where(.cf-sheet) input{font-family:inherit;font-size:inherit;font-weight:600;color:var(--ink);background:transparent;border:0;outline:0;margin:0;min-width:0;width:100%}
.cf-sheet input:focus{background:#fff8e6;box-shadow:inset 0 0 0 2px #f3a25e}
.cf-sheet input[data-out]{font-weight:800}
.cf-sheet input[data-auto].man{color:#8a3d00}
.cf-sheet input::-webkit-calendar-picker-indicator{opacity:.6}
.cf-sheet input::placeholder{color:#a9b4c6;font-weight:400}
.cf-top{display:flex;align-items:center;justify-content:space-between;gap:4mm;margin-bottom:2.2mm}
.cf-top-c{justify-content:center}
.cf-brand{display:flex;align-items:center;gap:3mm}
.cf-brand-c{width:100%;justify-content:center;position:relative}
.cf-brand-c .cf-logo{position:absolute;left:0;top:50%;transform:translateY(-50%);width:20mm}
.cf-brand-c .cf-brand-t{text-align:center}
.cf-logo{width:29mm;height:auto}
.cf-om{color:var(--or);font-weight:700;font-size:8pt}
.cf-co{font-weight:900;font-size:17pt;color:var(--nv);letter-spacing:.2px;line-height:1.1}
.cf-co span{color:var(--or)}
.cf-sub{font-size:8.6pt;color:#344563;line-height:1.35}
.cf-sub b{color:var(--nv)}.cf-sub .cf-green{color:var(--gr)}
.cf-sub img{vertical-align:-1px}
.cf-sep{color:#9aa7bd;margin:0 1mm}
.cf-cbox{border:2px solid var(--or);border-radius:3mm;padding:2mm 2.5mm;display:grid;gap:1.6mm;min-width:62mm}
.cf-cbox label{display:grid;grid-template-columns:24mm 1fr;align-items:center;gap:2mm}
.cf-cbox span{font-weight:900;color:var(--nv);font-size:8.4pt;line-height:1.05}
.cf-cbox small,.cf-seat small,.cf-fare small,.cf-pr small,.cf-exp th small,.cf-hot th small,.cf-loc small{display:block;color:var(--or);font-weight:800;font-size:7.6pt}
.cf-box{border:1px solid #9fb2cf!important;border-radius:1.6mm;height:7mm;padding:0 1.6mm!important;text-align:right;font-weight:700}
.cf-cbox .cf-box{text-align:left}
.cf-title{background:var(--nv);color:#fff;text-align:center;font-weight:900;font-size:11.5pt;padding:1.6mm 2mm;border-radius:1.5mm;margin:0 0 2mm;border-left:3mm solid var(--or);border-right:3mm solid var(--or)}
.cf-title i{color:var(--or);font-style:normal;margin:0 1.5mm}
.cf-buses{display:grid;grid-template-columns:repeat(4,1fr);gap:2mm;margin-bottom:2mm}
.cf-bus{border:1.2px solid var(--nv);border-radius:1.6mm;overflow:hidden;display:block;text-align:center;cursor:pointer}
.cf-bus-h{display:flex;align-items:center;gap:1.6mm;background:var(--nv);color:#fff;padding:1.1mm 2mm;position:relative;font-weight:900;font-size:9pt}
.cf-bus-h:after{content:"";position:absolute;right:0;top:0;border-style:solid;border-width:0 5mm 5mm 0;border-color:transparent var(--or) transparent transparent}
.cf-bus-h i{font-style:italic}
.cf-bus-h input{width:3.6mm;height:3.6mm;accent-color:var(--or);flex:0 0 auto;margin:0;background:#fff}
.cf-bus b{display:block;padding:1mm 0;font-size:9.6pt;color:var(--nv)}
.cf-info{display:grid;grid-template-columns:1fr 1.05fr 1.3fr;gap:1.4mm 4mm;border:1px solid var(--ln);border-radius:2mm;padding:2mm 3mm;margin-bottom:2mm}
.cf-info label{display:flex;align-items:flex-end;gap:1.5mm;font-weight:800;color:var(--nv);font-size:8.8pt;white-space:nowrap;position:relative}
.cf-info label.w3{grid-column:1/-1}
.cf-line{border-bottom:1px solid #7d8ea9!important;height:5.6mm;padding:0 1mm!important;font-weight:700;flex:1}
.cf-bs{font-style:normal;font-size:7.6pt;color:var(--or);font-weight:800;position:absolute;right:0;bottom:5.8mm}
.cf-seats{display:grid;grid-template-columns:repeat(6,1fr);gap:2mm;margin-bottom:2mm}
.cf-seat{border:1px solid var(--ln);border-radius:1.8mm;overflow:hidden;display:flex;flex-direction:column}
.cf-seat>span{background:var(--nv);color:#fff;text-align:center;font-weight:900;font-size:8.2pt;padding:1.1mm .5mm;min-height:10mm;display:flex;flex-direction:column;justify-content:center;line-height:1.1}
.cf-seat>span small{color:#fff}
.cf-seat.tot{border:1.6px solid var(--or)}
.cf-seat.tot>span{background:var(--or)}
.cf-big{height:11mm;text-align:center;font-size:14pt;font-weight:900}
.cf-fare{display:flex;align-items:flex-end;gap:1.6mm;background:#f3f7fd;border:1px solid var(--ln);border-radius:2mm;padding:1.8mm 2.5mm;margin-bottom:2mm}
.cf-fare label{flex:1;text-align:center;font-weight:900;color:var(--nv);font-size:8.6pt}
.cf-fare label span{display:block;margin-bottom:.8mm}
.cf-fare .cf-box{height:8mm;text-align:center;font-size:10.5pt}
.cf-fare .op{font-style:normal;color:var(--or);font-weight:900;font-size:14pt;padding-bottom:1mm}
.cf-fare .net{flex:1.25;background:var(--nv);color:#fff;border-radius:1.6mm;padding:1.2mm}
.cf-fare .net small{color:#ffb27a}
.cf-fare .net .cf-box{background:#fff;border:1.6px solid var(--or)!important}
.cf-two{display:grid;grid-template-columns:1fr 1fr;gap:3mm;margin-bottom:2mm}
.cf-card{border:1px solid var(--ln);border-radius:2mm;overflow:hidden}
.cf-ch{background:var(--nv);color:#fff;font-weight:900;font-size:9.4pt;padding:1.3mm 2.5mm;border-bottom:2px solid var(--or)}
.cf-ch i{color:var(--or);font-style:normal}.cf-ch em{font-style:normal}
.cf-exp table,.cf-xt,.cf-hot{width:100%;border-collapse:collapse}
.cf-exp th{color:var(--nv);font-weight:900;font-size:8.6pt;border:1px solid var(--ln);padding:.9mm;background:#f3f7fd}
.cf-exp th small{color:#2563b8}
.cf-exp{display:flex;flex-direction:column}.cf-exp table{flex:1;height:100%}
.cf-exp td{border:1px solid var(--ln);height:6.7mm;padding:0}
.cf-exp td.sn,.cf-exp th.sn{width:9mm;text-align:center;font-weight:800}
.cf-exp td.amt,.cf-exp th.amt{width:24mm}
.cf-cell{height:6.5mm;padding:0 1.2mm!important;font-weight:600}
.cf-cell[data-n]{text-align:right}
.cf-exp tfoot td{font-weight:900;color:var(--nv);text-align:right;padding:0 2mm;background:#f3f7fd;height:7mm}
.cf-exp tfoot td.amt{padding:0}
.cf-pay{padding-bottom:1.4mm}
.cf-pr{display:grid;grid-template-columns:1fr 30mm;align-items:center;gap:2mm;margin:0 2.5mm;padding:1mm 0;border-bottom:1px dashed #d6dfec;font-weight:900;color:var(--nv);font-size:8.8pt}
.cf-pr small{color:#22324f!important;font-weight:800}
.cf-pr.hl{background:#e7efff;border:1px solid #6d93d8;border-radius:1.6mm;padding:1mm 1.6mm;margin:1mm 1.6mm;color:#163f8c}
.cf-pr.hl small{color:#1d4fae!important}
.cf-pr.left{background:#fff4ec;border:1.6px solid var(--or);border-radius:1.6mm;padding:1mm 1.6mm;margin:1mm 1.6mm 0}
.cf-pr.left small{color:var(--or)!important}
.cf-formula{font-size:7pt;color:#5a6780;text-align:right;margin:.6mm 2.5mm 0;font-style:italic}
.cf-hint{font-size:11px;color:#8a3d00;margin:1mm 2.5mm 0}
.cf-hint:empty{display:none}
.cf-person{padding:0 3mm 2mm}
.cf-person.blue{border-left:2.2mm solid #2563b8}.cf-person.orange{border-left:2.2mm solid var(--or)}
.cf-ch2{font-weight:900;color:var(--nv);font-size:9.2pt;padding:1.6mm 0 1mm;border-bottom:1px solid #e1e8f2;margin-bottom:1mm}
.cf-person.blue .cf-ch2 em{color:#2563b8;font-style:normal}.cf-person.orange .cf-ch2 em{color:var(--or);font-style:normal}
.cf-person label{display:flex;align-items:flex-end;gap:2mm;font-weight:800;color:var(--nv);font-size:8.6pt;margin-top:1.2mm;white-space:nowrap}
.cf-sigline{flex:1;border-bottom:1px solid #7d8ea9;height:5.6mm}
.cf-bottom{display:grid;grid-template-columns:1fr 31mm 31mm;gap:2.5mm;margin-bottom:2mm}
.cf-rules{padding:0 2.5mm 1.5mm;border-left:2.2mm solid var(--nv)}
.cf-rules .cf-ch2 em{color:var(--or);font-style:normal}
.cf-rules ol{margin:.5mm 0 0;padding-left:4.2mm;font-size:8.1pt;line-height:1.34}
.cf-qrc{border:1.4px solid var(--gr);border-radius:2mm;overflow:hidden;text-align:center;display:flex;flex-direction:column;align-items:center}
.cf-qrc.of{border-color:var(--nv)}
.cf-qh{width:100%;background:var(--gr);color:#fff;font-weight:900;font-size:8.6pt;padding:1.1mm 0}
.cf-qrc.of .cf-qh{background:var(--nv)}
.cf-qr{width:22mm;height:22mm;margin:1.6mm 0 .6mm}
.cf-qrc b{font-size:8.4pt;color:var(--nv)}.cf-qrc small{font-size:7.2pt;font-weight:700;color:#425170;margin-bottom:1mm}
.cf-foot{background:var(--nv);color:#fff;text-align:center;font-weight:800;font-size:8.6pt;padding:1.6mm;border-radius:1.5mm}
.cf-foot i{color:var(--or);font-style:normal;margin:0 1.6mm}
/* HO report */
.cf-clist{border:1px solid #f6b98e;background:#fff8f2;border-radius:1.6mm;padding:1mm 2mm;font-size:7.8pt;margin-bottom:1.6mm;text-align:center;white-space:nowrap;overflow:hidden}
.cf-clist em{color:var(--or);font-style:normal;font-weight:900}.cf-clist i{color:#c3cbd8;font-style:normal}
.cf-info-ho{grid-template-columns:1fr 1fr 1.2fr 1fr;border-color:#97a8c4}
.cf-info .cf-route{color:#1d4fae;font-weight:900}
.cf-tablewrap{width:100%}
.cf-hot th{background:var(--nv);color:#fff;font-weight:900;font-size:8.6pt;padding:1mm .6mm;border:1px solid #2a4680;text-align:center;line-height:1.1}
.cf-hot th small{color:#fff;font-weight:700}
.cf-hot td{border:1px solid var(--ln);height:7.5mm;padding:0}
.cf-hot td.sn,.cf-hot th.sn{width:9mm;text-align:center;font-weight:900;color:var(--nv)}.cf-hot th.sn{color:#fff}
.cf-hot th.nm,.cf-hot td.nm{width:43mm;text-align:left}
.cf-hot td.nm{padding:.4mm 1.2mm;position:relative}
.cf-nm{font-weight:900;color:var(--nv);font-size:8.6pt;height:3.9mm;line-height:1}
.cf-ph{font-weight:700;color:#4a5874;font-size:7.8pt;height:3.3mm;line-height:1}
.cf-nof{position:absolute;right:1mm;top:.6mm;font-size:9px;color:#b42318;font-weight:800}
.cf-hot td .cf-cell{height:7.3mm}
.cf-hot tfoot td{background:#e9effa;height:7.4mm}
.cf-hot tfoot td.tl{background:var(--nv);color:#fff;font-weight:900;text-align:right;padding-right:2mm}
.cf-sec{background:#eef3fb;border-left:2mm solid var(--or);color:var(--nv);font-weight:900;font-size:9.2pt;padding:1mm 2mm;margin:1.6mm 0 1.2mm;border-radius:0 1.6mm 1.6mm 0}
.cf-sec em{color:#1d4fae;font-style:normal}
.cf-locs{display:grid;grid-template-columns:repeat(7,1fr);gap:1.6mm}
.cf-loc{border:1px solid #97a8c4;border-radius:1.6mm;display:flex;flex-direction:column;overflow:hidden}
.cf-loc>span{font-weight:900;font-size:7.8pt;color:var(--nv);padding:.8mm 1mm 0}
.cf-locn{border-bottom:1px dotted #7d8ea9!important;height:4.6mm;font-size:8pt;font-weight:700}
.cf-loc .cf-big{height:7.6mm;font-size:12pt}
.cf-loc.tot{border:1.6px solid var(--or);background:#fff6ef}
.cf-loc.tot>span{color:var(--or);text-align:center;padding-top:1mm}
.cf-xt th{text-align:left;color:var(--nv);font-weight:900;font-size:8.6pt;background:#eef3fb;border:1px solid var(--ln);padding:1mm 1.5mm}
.cf-xt th.amt,.cf-xt td.amt{width:36mm;text-align:right}
.cf-xt td{border:1px solid var(--ln);height:5.4mm;padding:0}
.cf-xt td .cf-cell{height:5.2mm}
.cf-xt tfoot td{background:#e9effa;font-weight:900;color:var(--nv);text-align:right;padding:0 2mm;height:6.4mm;border:1.2px solid var(--nv)}
.cf-xt tfoot td.amt{padding:0;background:#fff}
.cf-sum{border:1.4px solid var(--nv);border-radius:2mm;padding:1.4mm 2.5mm 1.2mm;margin:1.6mm 0}
.cf-sumh{font-weight:900;color:var(--nv);font-size:9.4pt;margin-bottom:1.2mm}
.cf-sumh:before{content:"";display:inline-block;width:2.2mm;height:2.2mm;background:var(--or);border-radius:.5mm;margin-right:1.5mm}
.cf-sumh em{font-style:normal}
.cf-sumrow{display:flex;align-items:center;gap:2mm;margin-bottom:1.2mm}
.cf-sumrow label{flex:1;border:1px solid #97a8c4;border-radius:1.6mm;padding:1mm 1.6mm;font-weight:900;color:var(--nv);font-size:8.6pt}
.cf-sumrow label span{display:block;margin-bottom:.6mm}.cf-sumrow .cf-box{height:6.4mm}
.cf-sumrow .coll{flex:1.3;background:var(--nv2);color:#fff;border-color:var(--nv2)}
.cf-sumrow .coll .cf-box{background:#fff}
.cf-sumrow .op{font-style:normal;color:var(--or);font-weight:900;font-size:14pt}
.cf-dot{display:flex;align-items:center;gap:2mm;font-weight:900;color:var(--nv);font-size:8.8pt;margin:.7mm 0}
.cf-dot>span{white-space:nowrap}.cf-dot small{color:#5a6780}
.cf-dot>i{flex:1;border-bottom:1px dashed #7d8ea9;height:0;margin-top:2mm}
.cf-dot .cf-box{width:50mm;flex:0 0 50mm;height:5.4mm}
.cf-final{display:flex;align-items:center;justify-content:space-between;gap:2mm;background:var(--nv);color:#fff;border-left:2.2mm solid var(--or);border-radius:1.6mm;padding:1.4mm 2.5mm;font-weight:900;font-size:10pt;margin-top:1.2mm}
.cf-final .cf-box{width:56mm;flex:0 0 56mm;background:#fff;border:1.6px solid var(--or)!important;height:7mm}
.cf-formula2{font-size:7.6pt;font-style:italic;color:#425170;margin-top:1mm;text-align:center;font-weight:600}
.cf-signs{display:grid;grid-template-columns:repeat(3,1fr);gap:3mm;margin-bottom:1.8mm}
.cf-sign{border:1px solid var(--ln);border-radius:1.6mm;text-align:center;padding:1mm 2mm 1.2mm;display:flex;flex-direction:column}
.cf-signin{border-bottom:1px solid #7d8ea9!important;height:5.6mm;text-align:center;font-weight:700}
.cf-sign b{color:var(--nv);font-size:9pt;margin-top:.8mm}.cf-sign small{color:#5a6780;font-weight:700;font-size:8pt}
.cf-notice{background:#fff8f2;border-left:2mm solid var(--or);border-radius:0 1.6mm 1.6mm 0;padding:1.3mm 2.5mm;font-size:8.2pt;font-weight:800;color:var(--nv);text-align:center;margin-bottom:1.8mm}
/* page chrome (never printed) */
.cf-bar{max-width:198mm;margin:0 auto 12px;display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.cf-bar .cf-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:46px;padding:0 16px;border-radius:12px;border:0;font:inherit;font-weight:800;font-size:15px;cursor:pointer;text-decoration:none;background:#e8eef8;color:#10285a}
.cf-bar .cf-btn.pri{background:#10285a;color:#fff}.cf-bar .cf-btn.or{background:#f37021;color:#fff}.cf-bar .cf-btn.gr{background:#1d7f3a;color:#fff}
.cf-bar .cf-btn[disabled]{opacity:.55;cursor:default}
.cf-bar select,.cf-bar input{min-height:46px;border-radius:12px;border:1px solid #c4d2e6;padding:0 10px;font:inherit;font-size:16px;background:#fff;color:#10285a}
.cf-msg{max-width:198mm;margin:0 auto 10px;padding:10px 14px;border-radius:12px;font-weight:700;font-size:15px}
.cf-msg:empty{display:none}
.cf-msg.ok{background:#e6f6ec;color:#14532d}.cf-msg.err{background:#fde8e8;color:#991b1b}.cf-msg.info{background:#eef3fb;color:#10285a}
.cf-chip{display:inline-block;padding:4px 10px;border-radius:999px;background:#eef3fb;color:#10285a;font-weight:800;font-size:13px}
.cf-chip.approved{background:#dcfce7;color:#14532d}.cf-chip.checked{background:#e0ecff;color:#163f8c}.cf-chip.saved,.cf-chip.prepared{background:#fff4e5;color:#8a3d00}
@media screen and (max-width:820px){
  .cf-sheet{width:auto;padding:12px 10px;font-size:13px;border-radius:12px;margin:0 0 14px}
  .cf-top{flex-direction:column;align-items:stretch}
  .cf-brand{gap:10px}.cf-logo{width:84px}.cf-co{font-size:20px}.cf-sub{font-size:12px}.cf-om{font-size:11px}
  .cf-brand-c .cf-logo{position:static;transform:none;width:64px}.cf-brand-c{flex-direction:column;gap:4px}
  .cf-cbox{min-width:0}.cf-cbox label{grid-template-columns:96px 1fr}.cf-cbox span{font-size:12px}
  .cf-cbox small,.cf-seat small,.cf-fare small,.cf-pr small,.cf-exp th small,.cf-hot th small,.cf-loc small{font-size:11px}
  .cf-box,.cf-line,.cf-cell,.cf-locn,.cf-signin{height:42px;font-size:16px}
  .cf-big{height:48px;font-size:20px}
  .cf-title{font-size:15px;padding:8px}
  .cf-buses{grid-template-columns:1fr 1fr;gap:8px}.cf-bus-h{font-size:12px;padding:8px}.cf-bus-h input{width:20px;height:20px}.cf-bus b{font-size:13px;padding:6px 0}
  .cf-info,.cf-info-ho{grid-template-columns:1fr;gap:8px;padding:10px}.cf-info label{font-size:13px;flex-wrap:wrap;white-space:normal}
  .cf-info label>span{flex:0 0 100%}
  .cf-bs{position:static;font-size:12px}
  .cf-seats{grid-template-columns:repeat(3,1fr);gap:8px}.cf-seat>span{font-size:11px;min-height:44px}
  .cf-fare{flex-wrap:wrap;padding:10px}.cf-fare label{flex:1 1 40%;font-size:12px}.cf-fare .op{display:none}.cf-fare .net{flex:1 1 100%}
  .cf-fare .cf-box{height:44px;font-size:17px}
  .cf-two,.cf-bottom,.cf-signs{grid-template-columns:1fr}
  .cf-bottom .cf-qrc{display:none}
  .cf-ch{font-size:14px;padding:8px 10px}.cf-ch2{font-size:13px}
  .cf-exp td.amt,.cf-exp th.amt{width:96px}.cf-exp td.sn,.cf-exp th.sn{width:30px}.cf-exp th{font-size:12px}
  .cf-pr{grid-template-columns:1fr 128px;font-size:13px;margin:0 8px}.cf-pr.hl,.cf-pr.left{margin:6px}
  .cf-formula{font-size:11px}.cf-person label{font-size:13px;flex-wrap:wrap;white-space:normal}.cf-person label>span:first-child{flex:0 0 100%}
  .cf-rules ol{font-size:13px}.cf-foot{font-size:12px}
  .cf-tablewrap{overflow-x:auto;-webkit-overflow-scrolling:touch}.cf-hot{min-width:760px}.cf-hot th{font-size:12px}.cf-nm{font-size:13px;height:22px}.cf-ph{font-size:12px;height:20px}
  .cf-locs{grid-template-columns:repeat(2,1fr);gap:8px}.cf-loc>span{font-size:12px}
  .cf-xt th{font-size:11px}.cf-xt td .cf-cell{height:40px}
  .cf-sumrow{flex-wrap:wrap}.cf-sumrow label{flex:1 1 40%;font-size:12px}.cf-sumrow .coll{flex:1 1 100%}.cf-sumrow .op{display:none}
  .cf-dot{flex-wrap:wrap;font-size:13px}.cf-dot>i{display:none}.cf-dot .cf-box{flex:1 1 100%;width:auto}
  .cf-final{flex-wrap:wrap;font-size:14px}.cf-final .cf-box{flex:1 1 100%;width:auto}
  .cf-clist,.cf-notice,.cf-formula2{font-size:12px}
  .cf-bar .cf-btn{flex:1 1 calc(50% - 8px);padding:0 10px;font-size:14px}.cf-nav h1{font-size:16px}
}
@media print{
  @page{size:A4 portrait;margin:5mm}
  html,body{background:#fff!important;margin:0!important;padding:0!important}
  .no-print,.cf-bar,.cf-msg,.cf-hint,.cf-nof,.cf-list{display:none!important}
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
    var auto=anyOf(s.sleeper,s.seater)?z(s.sleeper)+z(s.seater):(anyOf(s.online,s.offline)?z(s.online)+z(s.offline):null);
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
    var lt=null;(m.locs||[]).forEach(function(l){if(l&&anyOf(l.pax))lt=r2(z(lt)+l.pax);});m.loc_total=lt;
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
  window.CF={Form:Form,num:num,fmt:fmt,uuid:uuid,store:store,msg:msg,api:api,calcCounter:calcCounter,calcHo:calcHo};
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
    if(!(form.m.filled_by||'').trim()){CF.msg(M,'✍️ "Filled by / फारम भर्ने" मा आफ्नो नाम लेख्नुहोस् · Write your name in "Filled by".','err');var f=sheet.querySelector('[data-k="filled_by"]');if(f)f.focus();return;}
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
    public static function json(mixed $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
}
