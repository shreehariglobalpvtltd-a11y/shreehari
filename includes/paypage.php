<?php
/**
 * =====================================================================
 *  PayPage — the ONE payment page's display rules (pay1, 30 Nov 2026).
 *
 *  Owner: "sabai ticketing system .in ra .network eutai payment system
 *  page follow garos, main page jai bhaye ni, bank payment ma asar na
 *  paros" - every ticketing flow on .in and .network lands on one page
 *  (pay.php renders smartpay.php + PaySheet), and nothing about bank
 *  money changes.
 *
 *  Everything here is behind pay_one_page_on (default 0). With the switch
 *  off no caller reaches this file and pay.php / smartpay.php behave as
 *  before. This class DECIDES NOTHING ABOUT MONEY: it reads the booking,
 *  the bank adapters' own output (payadapter.php, untouched) and says what
 *  to show. Money still moves only through pay.php's two existing handlers
 *  (the pending proof -> BookingService::submitPaymentProof, the
 *  pay-at-boarding claim -> CodPayClaim::submit), PaySheet / paylive and
 *  the bank's own paths - none of which are edited.
 *
 *  Levels: OWNER = this browser's PNR, the verified signed-in owner
 *  (Auth::customerMayOpen), the ticket's own key k, or a bank return this
 *  browser started - exactly api/paylive.php's paylive_owns, so the page,
 *  the poll and Instant UPI never disagree. PUBLIC = anybody else (an
 *  unverified name + mobile session too): amount, PNR, the QR and the
 *  proof form with the booking mobile - no name, route, date, clock, poll,
 *  Instant UPI, card / bank page, bank rows or key. STAFF MODE = the
 *  .network door or a staff session: QR + share only (no prefetch, no
 *  Instant UPI, no gateway, no PayEvents), never a jump to another domain.
 * =====================================================================
 */

declare(strict_types=1);

final class PayPage
{
    /** pay.php -> renderer: the refused POST's message and HTTP code (sent = PRG landing). */
    public static array $flash = ['err' => '', 'code' => 0, 'sent' => false];

    private function __construct() {}

    /** The master switch (Easy Settings -> Payments). */
    public static function on(): bool
    {
        return Settings::getBool('pay_one_page_on', false);
    }

    /** E1-b: the app checkout books first, then opens this page - only under the master switch. */
    public static function bookFirst(): bool
    {
        return self::on() && Settings::getBool('pay_checkout_book_first_on', false);
    }

    /** = api/paylive.php paylive_owns (pg2), used as is. */
    public static function owner(array $b, string $k): bool
    {
        $pnr = strtoupper(trim((string) ($b['pnr'] ?? '')));
        if ($pnr === '') {
            return false;
        }
        if (in_array($pnr, Auth::ownPnrs(), true) || Auth::customerMayOpen($b)) {
            return true;
        }
        if ($k !== '') {
            if (!class_exists('Ticket')) {
                require_once __DIR__ . '/ticket.php';
            }
            if (Ticket::checkDownloadToken($pnr, $k)) {
                return true;
            }
        }
        if (!class_exists('PayIntents')) {
            require_once __DIR__ . '/payintents.php';
        }
        return PayIntents::returnOwns($pnr);
    }

    /** The .network door (S Hari Manage). */
    public static function onStaffHost(): bool
    {
        try {
            if (!class_exists('OpsHub')) {
                require_once __DIR__ . '/opshub.php';
            }
            return OpsHub::onStaffHost();
        } catch (Throwable $e) {
            return false;
        }
    }

    /** The staff host or a staff session: QR + share only. */
    public static function staffMode(): bool
    {
        return self::onStaffHost() || Auth::admin() !== null;
    }

    /** A Nepal sale (PayQr::isNepalSale) - the first tab at BOTH levels. */
    public static function nepal(array $b): bool
    {
        try {
            if (!class_exists('PayQr')) {
                require_once __DIR__ . '/payqr.php';
            }
            return PayQr::isNepalSale($b);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * The non-owner landing back from the bank page (pg2's return carries no k): a card that says
     * "do not pay again" when an online attempt of the last hour exists, or the booking is confirmed.
     * Otherwise ?pg is ignored and the public page shows.
     */
    public static function attemptCard(array $b, string $pgRaw, bool $own): bool
    {
        if ($pgRaw === '' || $own) {
            return false;
        }
        if ((string) ($b['status'] ?? '') === 'confirmed') {
            return true;
        }
        try {
            if (!class_exists('PayIntents')) {
                require_once __DIR__ . '/payintents.php';
            }
            return PayIntents::ready() && Database::exists(
                'SELECT 1 FROM pay_intents WHERE booking_id = :b AND created_at > NOW() - INTERVAL 60 MINUTE LIMIT 1',
                ['b' => (int) ($b['id'] ?? 0)]
            );
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * The one state machine (plan section 3), in its order: attempt -> paid -> over ->
     * board_sent -> board -> due_after -> rejected -> verifying -> pay. pg2's own ?pg
     * reconciliation for the owner runs in smartpay.php on top of this, unchanged.
     *
     * @param array|null $claim CodPayClaim::current() of a pay-at-boarding ticket
     */
    public static function state(array $b, float $due, bool $own, string $pgRaw, bool $proof, ?array $claim): string
    {
        $st = (string) ($b['status'] ?? '');
        if (self::attemptCard($b, $pgRaw, $own)) {
            return 'attempt';
        }
        $done = in_array($st, ['confirmed', 'completed'], true);
        if ($done && $due <= 0.009 && $claim === null) {
            return 'paid';
        }
        if (!in_array($st, ['pending', 'rejected', 'confirmed', 'completed'], true)) {
            return 'over';                                     // cancelled / expired (and anything unknown)
        }
        if ($done) {
            if ($claim !== null) {
                return 'board_sent';
            }
            if ((int) ($b['is_cod'] ?? 0) === 1 && $st === 'confirmed' && CodPayClaim::eligible($b)) {
                return 'board';
            }
            return 'due_after';                                // part-paid / settled before the fare went up
        }
        if ($st === 'rejected') {
            return 'rejected';
        }
        return $proof ? 'verifying' : 'pay';
    }

    /**
     * The ways to pay for this page: the adapters' own start() output (payadapter.php is not
     * edited). The card / bank page only for the owner, outside staff mode, an India sale, not
     * pay-at-boarding, nothing part-paid, still pending - and the public level never even builds
     * it (its URL carries the key). If the QR cannot be drawn, the uploaded India QR stands in
     * (as pay.php:456-469).
     *
     * @return list<array{key:string, label:array, data:array}>
     */
    public static function methods(array $b, float $due, bool $own, bool $staff): array
    {
        require_once __DIR__ . '/advancepay.php';
        $gwOk = $own && !$staff && !self::nepal($b) && (int) ($b['is_cod'] ?? 0) === 0 && $due > 0
            && abs($due - AdvancePay::askNow($b)) < 0.01 && (string) ($b['status'] ?? '') === 'pending';
        try {
            $all = PaymentAdapters::all();
        } catch (Throwable $e) {
            $all = [];
        }
        $out = [];
        foreach ($all as $a) {
            $key = $a->key();
            if ($key !== 'manual_qr' && !$gwOk) {
                continue;
            }
            try {
                $data = $a->start($b, $due);
            } catch (Throwable $e) {
                if ($key !== 'manual_qr') {
                    continue;
                }
                Logger::warning('pay page QR fell back: ' . $e->getMessage(), ['pnr' => (string) ($b['pnr'] ?? '')]);
                $data = self::qrFallback($b, $due);
                if ($data === null) {
                    continue;
                }
            }
            $out[] = ['key' => $key, 'label' => $a->label(), 'data' => $data];
        }
        return $out;
    }

    /** The QR adapter's shape without QrCode (the uploaded India QR picture, the Nepal QR of the sale). */
    private static function qrFallback(array $b, float $due): ?array
    {
        try {
            $pnr     = (string) ($b['pnr'] ?? '');
            $upiId   = trim(Settings::getString('upi_id', ''));
            $upiName = trim(Settings::getString('upi_name', ''));
            if (is_file(__DIR__ . '/bankapi.php')) {
                require_once __DIR__ . '/bankapi.php';
            }
            $link = $upiId === '' ? '' : (class_exists('BankApi') && BankApi::upiOn()
                ? BankApi::upiUri($upiId, $upiName, $due, $pnr) : upiLink($upiId, $upiName, $due, $pnr));
            require_once __DIR__ . '/payqr.php';
            $pic = '';
            $own = '';
            try {
                $inQ = PayQr::resolve($b, 'IN');
                $pic = PayQr::dataUri($inQ['row']);
                $own = $pic !== '' ? ((string) $inQ['payee'] !== '' ? (string) $inQ['payee'] : '-') : '';
            } catch (Throwable $e) {
                $pic = '';
            }
            $esewa = null;
            if (PayQr::isNepalSale($b)) {
                $n = ManualQrAdapter::nepalQr($b, trim(Settings::getString('nepal_esewa_id', '')), trim(Settings::getString('nepal_esewa_name', '')));
                if ($n['payee'] !== '' || $n['file'] !== '') {
                    $esewa = ['id' => $n['payee'], 'name' => $n['name'], 'kind' => $n['kind'], 'npr' => PayQr::nprDue($b, $due), 'qr' => ManualQrAdapter::qrSrc($n['file'])];
                }
            }
            return [
                'kind'  => 'qr',
                'upi'   => $upiId === '' ? null : ['id' => $upiId, 'name' => $upiName, 'link' => $link, 'qr' => $pic, 'static' => $own],
                'esewa' => $esewa,
            ];
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * app1226: will this unpaid sale's pay page show Instant UPI (ICICI makes the QR, the bank confirms, the ticket
     * opens by itself)? The same conditions as smartpay.php's $instant, for a page that wants to send the passenger there.
     */
    public static function instantReady(array $b): bool
    {
        try {
            if ((string) ($b['status'] ?? '') !== 'pending' || (int) ($b['is_cod'] ?? 0) === 1
                || !Settings::getBool('pay_one_page_on', false) || !Settings::getBool('icici_upi_qr_on', true)
                || !is_file(dirname(__DIR__) . '/payment/icici_config.php') || self::nepal($b)) {
                return false;
            }
            require_once __DIR__ . '/payadapter.php';
            require_once __DIR__ . '/payintents.php';
            return in_array('icici', PaymentAdapters::enabledKeys(), true) && PayIntents::ready();
        } catch (Throwable $e) {
            return false;
        }
    }

    /** The company bank account of the sale's country (helpers.php shg_customer_pay_state's call). Owner level only. */
    public static function bankRows(array $b): array
    {
        try {
            if (!class_exists('CompanyBank')) {
                if (!is_file(__DIR__ . '/companybank.php')) {
                    return [];
                }
                require_once __DIR__ . '/companybank.php';
            }
            return CompanyBank::rows(self::nepal($b) ? 'NP' : 'IN');
        } catch (Throwable $e) {
            return [];
        }
    }

    /** My Bookings / Home / Back to desk - never "/#/" on the .network door. */
    public static function homeLinks(): array
    {
        if (self::onStaffHost()) {
            return ['my' => appUrl('#/my'), 'home' => appUrl('#/'), 'desk' => '/admin/'];
        }
        return ['my' => '/#/my', 'home' => '/#/', 'desk' => ''];
    }

    /** Where a paid owner goes: '' in staff mode (the "Paid. Back to desk" card), else the ticket. */
    public static function ticketDest(string $pnr): string
    {
        if (self::staffMode()) {
            return '';
        }
        if (in_array(strtoupper($pnr), Auth::ownPnrs(), true)) {
            return '/#/?ticket=' . rawurlencode($pnr);
        }
        if (!class_exists('Ticket')) {
            require_once __DIR__ . '/ticket.php';
        }
        return Ticket::imageUrl($pnr) . '&view=1';
    }

    /** The office WhatsApp with the text typed (pay.php:713-722), '' when no number is set. */
    public static function officeWa(string $text): string
    {
        $n = Settings::officeWhatsApp();
        return $n === '' ? '' : whatsappLink($n, $text);
    }

    /** An expired hold of the last 24 h: "I paid - here is the UTR" on WhatsApp. */
    public static function expiredRecently(array $b): bool
    {
        if ((string) ($b['status'] ?? '') !== 'expired') {
            return false;
        }
        $at = strtotime((string) (($b['expires_at'] ?? '') ?: ($b['updated_at'] ?? '')));
        return $at !== false && time() - $at < 86400;
    }

    /** The split-pay entry (SHGSplit on the ticket screen): 2+ seats, not COD, nothing part-paid, switch on. */
    public static function splitOk(array $b, float $due): bool
    {
        if (!Settings::getBool('split_pay_enabled', true) || (int) ($b['is_cod'] ?? 0) === 1
            || (string) ($b['status'] ?? '') !== 'pending' || abs($due - (float) ($b['total_amount'] ?? 0)) >= 0.01) {
            return false;
        }
        try {
            return (int) Database::scalar('SELECT COUNT(*) FROM booking_seats WHERE booking_id = :b', ['b' => (int) ($b['id'] ?? 0)], 0) > 1;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Icons + the weekly accent + amoled (pay.php:107-146); the pay button stays green. */
    public static function brandHead(): string
    {
        $out = '';
        try {
            require_once __DIR__ . '/brand.php';
            $out .= Brand::iconLinks();
        } catch (Throwable $e) {
            $out .= '<link rel="icon" type="image/png" sizes="32x32" href="/assets/img/favicon-32.png">';
        }
        try {
            require_once __DIR__ . '/themetokens.php';
            $out .= ThemeTokens::accentHead();
        } catch (Throwable $e) {
            // the page keeps its own colours
        }
        return $out . "\n<script>try{if(localStorage.getItem('shg:theme')==='amoled')document.documentElement.setAttribute('data-display','amoled');}catch(e){}</script>\n"
            . '<style>:root[data-theme="dark"][data-display="amoled"]{--bg:#000;--panel:#0b0f16}'
            . '.pb-mark{height:30px;width:auto;max-width:64px;object-fit:contain;flex:none;filter:drop-shadow(0 0 8px rgba(120,170,255,.25))}'
            . '.top .pb-l{display:flex;align-items:center;gap:10px;min-width:0}.top .flg-pair{flex:none}'
            . '.top .pb-n{min-width:0}.top .pb-n b{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.top .pb-n small{white-space:nowrap}'
            . '.top .pb-n small{overflow:hidden;text-overflow:ellipsis}'
            . '@media(max-width:420px){.top .pb-sfx,.top .pb-l .flg-pair{display:none}.top .pb-mark{height:24px;max-width:46px}.top .pb-l{gap:7px}.top .pb-n b{font-size:14px;letter-spacing:0}.top .lang button{min-width:36px}.top .pb-n small{font-size:9.5px;letter-spacing:.04em}}</style>';
    }

    /** The emblem, the company name and the India / Nepal flags for the top bar. */
    public static function brandBar(string $name): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        try {
            require_once __DIR__ . '/brand.php';
            return '<div class="pb-l"><img class="pb-mark" src="' . $e(Brand::markUrl(30)) . '" alt="" width="58" height="30">'
                . '<div class="pb-n">' . self::brandName($name) . '<small>INDIA ⇄ NEPAL · PAY</small></div>' . Brand::flagPair(12) . '</div>';
        } catch (Throwable $e2) {
            return '<div class="pb-n">' . self::brandName($name) . '<small>INDIA ⇄ NEPAL · PAY</small></div>';
        }
    }

    /** Mobile: "S HARI GLOBAL" on one line; the "PVT LTD" part hides on narrow phones (owner 30 Nov: mobile first). */
    private static function brandName(string $name): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $up = strtoupper(trim($name));
        if (preg_match('/^(.*?)(\s+(?:PVT\.?\s*LTD\.?|PRIVATE\s+LIMITED))$/u', $up, $m) === 1 && $m[1] !== '') {
            return '<b>' . $e($m[1]) . '<span class="pb-sfx">' . $e($m[2]) . '</span></b>';
        }
        return '<b>' . $e($up) . '</b>';
    }

    /** The one page's own pieces (360 px first, dark + amoled), on top of smartpay.php's styles. */
    public static function css(): string
    {
        return <<<'CSS'
<style id="pp1-css">
.pp1-apps{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px;margin:10px 0 4px}
.pp1-apps a{display:flex;flex-direction:column;align-items:center;gap:4px;min-height:58px;padding:6px 2px;border:1px solid var(--line);border-radius:12px;text-decoration:none;color:var(--text);font-size:12px;font-weight:700;background:var(--panel)}
.pp1-apps a span{display:flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:8px;color:#fff;font-size:12px;font-weight:800}
.pp1-chip{display:inline-block;background:#fff4d6;color:#7a4a00;border:1px solid #f0c674;border-radius:999px;padding:4px 12px;font-weight:700;font-size:13px;margin:0 0 8px}
.pp1-warn{text-align:center;border-color:#f3c6c6;background:#fdecec;color:#6b1d1d}.pp1-warn .big{font-size:40px}
.pp1-sent{color:var(--ok);font-weight:800;text-align:center}
.pp1-chk{background:#fff8e1;border-color:#f0c674;color:#5c4100;line-height:1.5}.pp1-chk b{display:block;font-size:16px;margin-bottom:4px}.pp1-chk p{margin:6px 0 0}
.pp1-lead{margin:2px 4px 10px;line-height:1.5}
.pp1-more>summary{cursor:pointer;font-weight:800;color:var(--primary);min-height:44px;display:flex;align-items:center;list-style:none}
.pp1-more>summary::-webkit-details-marker{display:none}.pp1-more>summary::before{content:'▸';margin-right:8px}.pp1-more[open]>summary::before{content:'▾'}
.pp1-more .card{box-shadow:none;border-style:dashed;margin:8px 0 0}
.pp1-bank{display:grid;grid-template-columns:auto 1fr;gap:4px 10px;margin:4px 0 8px;font-size:14px}.pp1-bank dt{color:var(--muted)}.pp1-bank dd{margin:0;overflow-wrap:anywhere;font-family:ui-monospace,Menlo,Consolas,monospace}
.pp1-form .err{min-height:0}
.pp1-form [hidden]{display:none!important}
.seg{display:flex;gap:8px}.seg label{flex:1;display:flex;align-items:center;justify-content:center;gap:6px;min-height:44px;border:1px solid var(--line);border-radius:10px;margin:0;text-transform:none;color:var(--text);font-size:14px;cursor:pointer}.seg input{margin:0}
.btn.wa{background:#128C7E}
.pp1-flash{border-color:#f3c6c6}
.pp1-mupi{background:#fff4e5;color:#7a4b00;border-radius:10px;padding:8px 10px;text-align:center}
:root[data-theme="dark"] .pp1-chip{background:#3a2c0b;color:#ffd98a;border-color:#6b5217}
:root[data-theme="dark"] .pp1-warn{background:#3a1717;border-color:#6b2a2a;color:#ffd6d6}
:root[data-theme="dark"] .pp1-chk{background:#33270a;border-color:#6b5217;color:#ffe2a3}
:root[data-theme="dark"] .pp1-mupi{background:#33240d;color:#ffd79a}
@media (max-width:380px){main{padding:12px 12px 32px}.card{padding:14px}.amt b{font-size:26px}.pp1-apps a{font-size:11px}}
</style>
CSS;
    }

    /** Nepali / Hindi words for the one page's own parts (English is the markup itself). */
    public static function i18nJs(): string
    {
        return <<<'JS'
  (function (X) { for (var l in X) { if (W[l]) { for (var k in X[l]) { W[l][k] = X[l][k]; } } } })({
    ne: { bankT: 'बैंक ट्रान्सफर', bankW: 'बैंक', mupiNote: 'त्यो एप खुलेन — QR स्क्यान गर्नुहोस् वा UPI ID कपी गर्नुहोस्।', bankNote: 'ट्रान्सफरपछि तल बैंकको रसिद (फोटो) राख्नुहोस्।',
      hint422: 'नम्बर खाली छोडेर screenshot राख्नुहोस्।', bankShot: 'बैंक ट्रान्सफरको रसिद (फोटो) राख्नुहोस् — नम्बर चाहिँदैन।', phone: 'बुकिङको मोबाइल नम्बर',
      officeOnly: 'अफिसले बैंक जाँचेपछि मात्र भुक्तानी पक्का हुन्छ।', askT: 'अरूलाई तिर्न भन्नुहोस्', split: '🤝 साथीहरूसँग भाडा बाँड्नुहोस्', board: '🚌 बसमा तिर्ने टिकट',
      stillDue: 'तिर्न बाँकी', rejT: 'तपाईंको पछिल्लो भुक्तानी प्रमाण पुष्टि भएन।', rejS: 'तल स्पष्ट UTR वा screenshot फेरि पठाउनुहोस् — तिर्नुभएको छैन भने अहिले तिर्नुहोस्।',
      notPaid: 'अहिलेसम्म तिरेको छैन — तिर्ने तरिका देखाउनुहोस्', sent: '✅ पठाइयो — अफिसले जाँच्दैछ', verPubT: 'तपाईंको भुक्तानी जाँचमा छ — फेरि नतिर्नुहोस्।',
      fixUtr: 'सच्याएको UTR पठाउनुहोस्', boardNote: 'बसमा चढ्दा नगद दिन सक्नुहुन्छ, वा अहिले नै अनलाइन तिर्नुहोस् — UPI / नेपाल QR, कुनै शुल्क लाग्दैन।',
      claimT: 'तिर्नुभयो? UTR पठाउनुहोस्', paidBy: 'कसरी तिर्नुभयो', shot2: 'भुक्तानीको screenshot (ऐच्छिक)', boardSentT: '⏳ तपाईंको भुक्तानी जाँचमा छ',
      boardSentS: 'अफिसले बैंकमा मिलाएपछि टिकटमा "भुक्तानी भयो" देखिन्छ — त्यतिन्जेल फेरि नतिर्नुहोस्। भेटिएन भने बसमा नगद तिर्नुहोस्।',
      dueNote: 'बाँकी रकम QR बाट तिर्नुहोस्, अनि UTR अफिसलाई WhatsApp मा पठाउनुहोस्।', waSendUtr: 'WhatsApp मा UTR पठाउनुहोस्', waOffice: 'WhatsApp मा अफिससँग कुरा गर्नुहोस्',
      waUtr: 'तिरिसक्नुभयो? WhatsApp मा UTR पठाउनुहोस्', attT: 'भर्खरै बैंक पेजमा तिर्नुभयो भने फेरि नतिर्नुहोस् — जाँच हुँदैछ।', attS: 'बैंकले पक्का गरेपछि टिकट WhatsApp र My Bookings मा आउँछ।',
      attNo: 'अहिलेसम्म तिरेको छैन? तिर्ने तरिका हेर्नुहोस्', paidDesk: 'भुक्तानी भयो। डेस्कमा फर्कनुहोस्', deskBtn: 'डेस्कमा फर्कनुहोस्',
      paidPub: 'भुक्तानी स्वीकृत भइसकेको छ — यो टिकटको पैसा पूरा भयो। फेरि नतिर्नुहोस्।', cancelled: 'यो बुकिङ रद्द भएको छ।' },
    hi: { bankT: 'बैंक ट्रांसफ़र', bankW: 'बैंक', mupiNote: 'वह ऐप नहीं खुला — QR स्कैन करें या UPI ID कॉपी करें।', bankNote: 'ट्रांसफ़र के बाद नीचे बैंक की रसीद (फ़ोटो) लगाएँ।',
      hint422: 'नंबर खाली छोड़कर स्क्रीनशॉट लगाएँ।', bankShot: 'बैंक ट्रांसफ़र की रसीद (फ़ोटो) लगाएँ — नंबर की ज़रूरत नहीं।', phone: 'बुकिंग का मोबाइल नंबर',
      officeOnly: 'ऑफिस बैंक जाँचने के बाद ही भुगतान पक्का करता है।', askT: 'किसी और से भुगतान करवाएँ', split: '🤝 दोस्तों के साथ किराया बाँटें', board: '🚌 बस में भुगतान वाला टिकट',
      stillDue: 'बाकी राशि', rejT: 'आपका पिछला भुगतान प्रमाण सत्यापित नहीं हुआ।', rejS: 'नीचे साफ़ UTR या स्क्रीनशॉट फिर भेजें — भुगतान नहीं किया हो तो अभी करें।',
      notPaid: 'अभी भुगतान नहीं किया — भुगतान के तरीके दिखाएँ', sent: '✅ भेज दिया — ऑफिस जाँच रहा है', verPubT: 'आपके भुगतान की जाँच हो रही है — दोबारा भुगतान न करें।',
      fixUtr: 'सही UTR भेजें', boardNote: 'बस में चढ़ते समय नकद दें, या अभी ऑनलाइन भुगतान करें — UPI / नेपाल QR, कोई शुल्क नहीं।',
      claimT: 'भुगतान किया? UTR भेजें', paidBy: 'कैसे भुगतान किया', shot2: 'भुगतान का स्क्रीनशॉट (वैकल्पिक)', boardSentT: '⏳ आपके भुगतान की जाँच हो रही है',
      boardSentS: 'ऑफिस बैंक से मिलान के बाद टिकट पर "भुगतान हुआ" दिखेगा — तब तक दोबारा भुगतान न करें। न मिले तो बस में नकद दें।',
      dueNote: 'बाकी राशि QR से भुगतान करें, फिर UTR ऑफिस को WhatsApp पर भेजें।', waSendUtr: 'WhatsApp पर UTR भेजें', waOffice: 'WhatsApp पर ऑफिस से बात करें',
      waUtr: 'भुगतान कर दिया? WhatsApp पर UTR भेजें', attT: 'अभी बैंक पेज पर भुगतान किया है तो दोबारा न करें — जाँच हो रही है।', attS: 'बैंक की पुष्टि के बाद टिकट WhatsApp और My Bookings में आएगा।',
      attNo: 'अभी भुगतान नहीं किया? भुगतान के तरीके देखें', paidDesk: 'भुगतान हो गया। डेस्क पर लौटें', deskBtn: 'डेस्क पर लौटें',
      paidPub: 'भुगतान स्वीकृत हो चुका है — इस टिकट का पूरा भुगतान हो गया। दोबारा भुगतान न करें।', cancelled: 'यह बुकिंग रद्द हो चुकी है।' }
  });
JS;
    }

    /** The one page's own behaviour, inside smartpay.php's script (PNR / KEY / CSRF / tr / copyText are in scope). */
    public static function js(): string
    {
        return <<<'JS'
  /* pay1: manual UPI app buttons (their way back is ?mupi=, never Instant UPI), the hold kept while the
     owner pays, "ask someone to pay", the bank tab (a receipt picture, no number), the proof forms. */
  (function () {
    var Q = null; try { Q = new URLSearchParams(location.search); } catch (e) {}
    var MBACK = Q ? Q.get('mupi') : null;
    if (Q && Q.has('mupi')) { Q.delete('mupi'); try { history.replaceState(null, '', location.pathname + (Q.toString() ? '?' + Q : '')); } catch (e) {} }
    var apps = document.getElementById('pp1Apps');
    if (apps && window.PaySheet) {
      var link = apps.getAttribute('data-link') || '';
      apps.querySelectorAll('a[data-app]').forEach(function (a) { a.href = PaySheet.appLink(link, a.getAttribute('data-app'), 'mupi'); a.setAttribute('data-keep', '1'); });
    }
    /* a bank transfer: a receipt picture, no number (the UTR row and its "or" hide) */
    var bankMode = function (root, on) {
      root.querySelectorAll('.pp1-utr, .pp1-shotl').forEach(function (r) { r.hidden = on; });
      root.querySelectorAll('.pp1-bankhint').forEach(function (r) { r.hidden = !on; });
    };
    var tabsBtn = document.querySelectorAll('.tabs button');
    tabsBtn.forEach(function (b) {
      b.addEventListener('click', function () {
        var p = b.getAttribute('data-pane'), bank = p === 'bank', v = p === 'esewa' ? 'esewa' : (bank ? 'bank' : 'upi');
        bankMode(document, bank);
        /* the proof form's method follows the tab (after smartpay's own esewa / upi rule: bank too) */
        var mh = document.getElementById('method'); if (mh && mh.type === 'hidden') mh.value = v;
        document.querySelectorAll('form.pp1-form input[type=radio][name=method][value="' + v + '"]').forEach(function (rd) { rd.checked = true; });
      });
    });
    var mh0 = document.getElementById('method'); if (mh0 && mh0.type === 'hidden' && mh0.value === 'bank' && mh0.form) bankMode(mh0.form, true);
    document.querySelectorAll('form.pp1-form input[type=radio][name=method]').forEach(function (rd) {
      if (rd.checked && rd.value === 'bank') bankMode(rd.form, true);
      rd.addEventListener('change', function () { if (rd.checked) bankMode(rd.form, rd.value === 'bank'); });
    });
    if (MBACK !== null) {
      var ub = document.querySelector('.tabs button[data-pane="upi"]'); if (ub) ub.click();
      var mn = document.getElementById('pp1Mupi'); if (mn) mn.hidden = false;
    }
    /* data-keepon (not data-keep): a tap on the amount card itself is not a way to pay */
    var head = document.getElementById('pp1Head'), KEEP = !!head && head.getAttribute('data-keepon') === '1', CN = head ? head.getAttribute('data-csrfn') : '';
    var keep = function () {
      if (!KEEP || !CN) return;
      try {
        var body = new URLSearchParams(); body.set('action', 'keep'); body.set(CN, CSRF);
        fetch('/pay.php?pnr=' + encodeURIComponent(PNR) + (KEY ? '&k=' + encodeURIComponent(KEY) : ''), { method: 'POST', credentials: 'same-origin', keepalive: true, body: body }).then(null, function () {});
      } catch (e) {}
    };
    if (KEEP) {
      document.addEventListener('click', function (ev) { var t = ev.target && ev.target.closest ? ev.target.closest('[data-keep], #pp1Ways img.qr') : null; if (t) keep(); }, true);
      var beats = 0;   /* while the page is on screen: at most 6 beats (30 min); keepForGateway caps it from the booking's creation */
      setInterval(function () { if (document.visibilityState === 'visible' && beats < 6) { beats++; keep(); } }, 300000);
    }
    var ask = document.getElementById('pp1Ask');
    if (ask && navigator.share) ask.addEventListener('click', function (ev) {
      ev.preventDefault();
      navigator.share({ title: PNR, text: ask.getAttribute('data-text') || '', url: ask.getAttribute('data-url') || '' })
        .then(null, function (e) { if (!e || e.name !== 'AbortError') { try { window.open(ask.href, '_blank', 'noopener'); } catch (x) {} } });
    });
    document.querySelectorAll('form.pp1-form').forEach(function (f) {
      f.addEventListener('submit', function (ev) {
        var u = f.querySelector('input[name=utr]'), s = f.querySelector('input[type=file]');
        if (f.id !== 'pp1Claim' && u && !u.value.trim() && !(s && s.files && s.files.length)) {
          ev.preventDefault();
          var er = f.querySelector('.err'); if (!er) { er = document.createElement('p'); er.className = 'err'; er.setAttribute('role', 'alert'); f.insertBefore(er, f.querySelector('button[type=submit]')); }
          er.textContent = tr('need') !== 'need' ? tr('need') : 'Type the UTR or attach the screenshot';
          return;
        }
        var b = f.querySelector('button[type=submit]'); if (b) setTimeout(function () { b.disabled = true; }, 0);
      });
    });
  })();
JS;
    }

    /** pay.php -> the renderer (GET, or a refused POST with self::$flash set). */
    public static function render(): never
    {
        if (!defined('SHG_PAY_DOOR')) {
            define('SHG_PAY_DOOR', true);
        }
        (static function (): void {
            require ROOT_PATH . '/smartpay.php';
        })();
        exit;
    }

    /** A rate limit trip: a small card, never raw text. */
    public static function tooMany(): never
    {
        http_response_code(429);
        header('Retry-After: 300');
        header('Cache-Control: no-store');
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="ne"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>Pay</title>'
            . '<style>body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans Devanagari",sans-serif;background:#f7f8fb;color:#111;margin:0;padding:24px 16px}'
            . '.card{max-width:420px;margin:32px auto;background:#fff;border-radius:16px;padding:24px;box-shadow:0 4px 24px rgba(0,0,0,.06);box-sizing:border-box;line-height:1.5}'
            . '@media (prefers-color-scheme:dark){body{background:#0B1220;color:#e8eef8}.card{background:#131d30}}</style></head><body><div class="card" data-state="busy">'
            . '<h1 style="font-size:20px;margin:0 0 8px">⏳ धेरै पटक खोलियो · Too many opens</h1>'
            . '<p>केही मिनेटपछि फेरि खोल्नुहोस् · कुछ मिनट बाद फिर खोलें · Please wait a few minutes and open the link again.</p></div></body></html>';
        exit;
    }

    /**
     * POST action=keep: the owner tapped a way to pay (or the page is on screen) - keep the hold a
     * little longer through HoldRelease::keepForGateway (its own cap from the booking's creation;
     * pending, not COD, still on a clock). 204, else 403 / 409 / 429 with an empty body.
     */
    public static function keep(array $b, string $k): never
    {
        header('Cache-Control: no-store');
        $code = 204;
        if (!Security::verifyCsrf()) {
            $code = 403;
        } elseif (!self::owner($b, $k) || self::staffMode()) {
            $code = 403;
        } elseif ((string) ($b['status'] ?? '') !== 'pending' || (int) ($b['is_cod'] ?? 0) === 1) {
            $code = 409;
        } elseif (!Security::rateLimit('pay_keep', Security::clientIp() . '|' . strtoupper((string) $b['pnr']), 20, 600)) {
            $code = 429;
        } else {
            require_once __DIR__ . '/holdrelease.php';
            HoldRelease::keepForGateway((int) $b['id']);
        }
        http_response_code($code);
        exit;
    }
}
