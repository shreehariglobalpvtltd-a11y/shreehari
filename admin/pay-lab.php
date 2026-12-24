<?php
/**
 * =====================================================================
 *  admin/pay-lab.php — ICICI Pay Lab (pg1, 30 Nov 2026). Super admin only.
 *
 *  Owner: "ICICI le API dina lagyo … sab kuch ready gardeu". One page to
 *  see, test and switch the ICICI Orange PG:
 *
 *   1. Status: UAT / production, MID / aggregator / app id (masked), the
 *      https return + webhook URLs to give the bank, the switches.
 *   2. 🔌 Connection test: Initiate Sale (₹1, a lab reference that belongs
 *      to no booking), the kit's Status Check and Generate QR - each with
 *      its answer and whether the bank's signature matched.
 *   3. ⚡ ₹1 UPI / 💳 ₹1 card - net banking (UAT: no real money; icl1,
 *      24 Dec 2026: in PRODUCTION too, a REAL ₹1, only after a yes): the
 *      same animated sheet the customer sees, asking the bank until it says
 *      SUC. Lab references (SHL…) never touch a booking or an office alert.
 *   4. Production keys (from ICICI's Merchant Dashboard → Key Management):
 *      MID, aggregator id, app id, secret key (sealed with SecretBox, never
 *      shown again) and the switch UAT ⇄ production; "show ICICI to
 *      customers" (payment_gateway) only once production is on.
 *   5. pg2: 📈 the Instant UPI funnel of the last 7 days (read-only): sheet
 *      opened → UPI app chosen (per app) → paid, and the median seconds from
 *      the attempt to the bank's "paid" (pay_intents).
 *
 *  Every change is audited. Nothing here confirms a booking.
 * =====================================================================
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot();
if (!Auth::isSuperadmin()) {
    http_response_code(403);
    exit('Super admin only');
}
require_once INCLUDE_PATH . '/payintents.php';
require_once INCLUDE_PATH . '/paysheet.php';
require_once INCLUDE_PATH . '/bankurls.php';
require_once INCLUDE_PATH . '/payadapter.php';
require_once INCLUDE_PATH . '/secretbox.php';

$cfgOk = is_file(ROOT_PATH . '/payment/icici_config.php') && is_file(ROOT_PATH . '/payment/icici_booking.php');
if ($cfgOk) {
    require_once ROOT_PATH . '/payment/icici_booking.php';
}
$e    = static fn($v): string => Security::e((string) $v);
$mask = static fn(string $s): string => $s === '' ? '—' : (strlen($s) > 8 ? substr($s, 0, 4) . '…' . substr($s, -4) : '••••');
$uat  = !$cfgOk || icici_is_uat();
$me   = (int) ($admin['id'] ?? 0);

/* ------------------------------ JSON actions ------------------------------ */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string) ($_POST['ajax'] ?? '') !== '') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $out = static function (array $a): never {
        echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    };
    $act = (string) $_POST['ajax'];
    if (!Security::verifyCsrf()) {
        $out(['ok' => false, 'error' => 'Session expired — page फेरि खोल्नुहोस्']);
    }
    if (!$cfgOk) {
        $out(['ok' => false, 'error' => 'यो server मा ICICI config छैन · no ICICI config here']);
    }
    if (!Security::rateLimit('paylab_' . $act, (string) $me, $act === 'status' ? 400 : 20, 600)) {
        $out(['ok' => false, 'error' => 'धेरै पटक भयो — केही मिनेट पर्खनुहोस् · too many tries']);
    }

    if ($act === 'conn') {
        $rows = [];
        $ref  = 'SHL' . icici_time_tag();
        $req  = ['aggregatorID' => ICICI_AGGREGATOR_ID, 'amount' => '1.00', 'currencyCode' => '356',
                 'customerEmailID' => 'lab@shreehariglobal.in', 'customerMobileNo' => '9999999999', 'customerName' => 'Pay Lab',
                 'merchantId' => ICICI_MERCHANT_ID, 'merchantTxnNo' => $ref, 'payType' => 0, 'returnURL' => PAYMENT_RETURN_URL,
                 'transactionType' => 'SALE', 'txnDate' => date('YmdHis')];
        $req['secureHash'] = icici_generate_secure_hash($req);
        $raw = icici_http_post(ICICI_URL_INITIATE_SALE, (string) json_encode($req, JSON_UNESCAPED_SLASHES), 'application/json');
        $d   = $raw !== null ? icici_decode_json($raw) : null;
        $ok  = is_array($d) && (string) ($d['responseCode'] ?? '') === 'R1000' && isset($d['tranCtx']);
        $rows[] = ['name' => 'Initiate Sale (₹1)', 'ok' => $ok, 'code' => is_array($d) ? (string) ($d['responseCode'] ?? '') : 'no answer',
                   'note' => $ok ? 'बैंकको pay पेज बन्यो · signature ' . (icici_verify_response_hash($d) ? 'OK' : 'not checked') : (string) ($d['respDescription'] ?? '')];
        if ($ok) {
            PayIntents::create(null, 'icici', 'lab_sale', $ref, 1.0, (string) ICICI_ENVIRONMENT, null, 900, $me);
        }
        $st = icici_status_check($ref);
        $rows[] = ['name' => 'Status Check (kit form)', 'ok' => $st['verified'] && $st['state'] !== 'unknown', 'code' => $st['code'] !== '' ? $st['code'] : 'no answer',
                   'note' => $st['desc'] . ($st['verified'] ? ' · signature OK' : ' · signature NOT ok')];
        $q = icici_generate_upi_qr('SHL' . icici_time_tag(), '1.00', 'lab@shreehariglobal.in');
        $rows[] = ['name' => 'Generate QR (UPI)', 'ok' => $q !== null, 'code' => $q !== null ? '200' : 'no QR', 'note' => $q !== null ? 'UPI string ' . strlen($q['upi']) . ' chars' : ''];
        Logger::audit('paylab.conn', 'icici', $ref, null, ['env' => ICICI_ENVIRONMENT, 'results' => array_map(static fn($r) => $r['name'] . ':' . ($r['ok'] ? 'ok' : 'no'), $rows)], 'ICICI Pay Lab connection test');
        $out(['ok' => true, 'rows' => $rows, 'env' => ICICI_ENVIRONMENT]);
    }

    if ($act === 'upi' || $act === 'sale') {
        /* icl1 (24 Dec 2026): the live keys are proved with a real ₹1 before any customer sees ICICI */
        if (!$uat && (string) ($_POST['real'] ?? '') !== '1') {
            $out(['ok' => false, 'error' => 'यो असली ₹1 हो — पहिले "हो" भन्नुहोस् · this is a real ₹1, confirm first']);
        }
        if (!PayIntents::ready()) {
            $out(['ok' => false, 'error' => 'Migration pg1-pay-intents बाँकी · run the migration first']);
        }
        $ref = 'SHL' . icici_time_tag();
        if ($act === 'upi') {
            $q = icici_generate_upi_qr($ref, '1.00', 'lab@shreehariglobal.in');
            if ($q === null) {
                $out(['ok' => false, 'error' => 'बैंकले QR दिएन · the bank gave no QR']);
            }
            if (!$uat) {
                Logger::audit('paylab.real_test', 'icici', $ref, null, ['kind' => 'upi', 'amount' => 1], 'Real ₹1 Pay Lab test started');
            }
            PayIntents::create(null, 'icici', 'lab_qr', $ref, 1.0, (string) ICICI_ENVIRONMENT, $q['upi'], max(120, $q['expiresAt'] - time()), $me);
            $tmp = tempnam(sys_get_temp_dir(), 'lab');
            QrCode::png($q['upi'], $tmp, 8, 2, QrCode::ECC_M);
            $png = (string) @file_get_contents($tmp);
            @unlink($tmp);
            $out(['ok' => true, 'ref' => $ref, 'upi' => $q['upi'], 'qr' => 'data:image/png;base64,' . base64_encode($png),
                  'amount' => 1.0, 'expiresIn' => max(0, $q['expiresAt'] - time())]);
        }
        $req = ['aggregatorID' => ICICI_AGGREGATOR_ID, 'amount' => '1.00', 'currencyCode' => '356',
                'customerEmailID' => 'lab@shreehariglobal.in', 'customerMobileNo' => '9999999999', 'customerName' => 'Pay Lab',
                'merchantId' => ICICI_MERCHANT_ID, 'merchantTxnNo' => $ref, 'payType' => 0, 'returnURL' => PAYMENT_RETURN_URL,
                'transactionType' => 'SALE', 'txnDate' => date('YmdHis')];
        $req['secureHash'] = icici_generate_secure_hash($req);
        $raw  = icici_http_post(ICICI_URL_INITIATE_SALE, (string) json_encode($req, JSON_UNESCAPED_SLASHES), 'application/json');
        $d    = $raw !== null ? icici_decode_json($raw) : null;
        $host = is_array($d) ? strtolower((string) parse_url((string) ($d['redirectURI'] ?? ''), PHP_URL_HOST)) : '';
        if (!is_array($d) || !isset($d['redirectURI'], $d['tranCtx']) || preg_match('/(^|\.)(icicibank\.com|icici\.bank\.in)$/', $host) !== 1) {
            $out(['ok' => false, 'error' => 'बैंकको pay पेज बनेन · ' . (is_array($d) ? (string) ($d['respDescription'] ?? $d['responseCode'] ?? '') : 'no answer')]);
        }
        if (!$uat) {
            Logger::audit('paylab.real_test', 'icici', $ref, null, ['kind' => 'sale', 'amount' => 1], 'Real ₹1 Pay Lab test started');
        }
        PayIntents::create(null, 'icici', 'lab_sale', $ref, 1.0, (string) ICICI_ENVIRONMENT, null, 1800, $me);
        $out(['ok' => true, 'ref' => $ref, 'url' => (string) $d['redirectURI'] . '?tranCtx=' . urlencode((string) $d['tranCtx'])]);
    }

    if ($act === 'status') {
        $ref = strtoupper(trim((string) ($_POST['ref'] ?? '')));
        if (!icici_is_lab_ref($ref)) {
            $out(['ok' => false, 'error' => 'not a lab reference']);
        }
        $it = PayIntents::byRef($ref);
        if ($it !== null && (string) $it['state'] !== 'open') {
            $out(['ok' => true, 'state' => (string) $it['state'] === 'paid' ? 'success' : (string) $it['state'], 'code' => (string) $it['last_code'], 'cached' => true]);
        }
        if ($it !== null && !PayIntents::claimCheck((int) $it['id'], 3)) {
            $out(['ok' => true, 'state' => 'pending', 'code' => (string) $it['last_code'], 'cached' => true]);
        }
        $st = icici_status_check($ref);
        if ($it !== null) {
            PayIntents::note((int) $it['id'], $st['code'] !== '' ? $st['code'] : $st['state']);
            if ($st['state'] === 'success') {
                PayIntents::finish((int) $it['id'], 'paid', $st['code']);
            } elseif ($st['state'] === 'failed') {
                PayIntents::finish((int) $it['id'], 'failed', $st['code']);
            }
        }
        $out(['ok' => true, 'state' => $st['state'], 'code' => $st['code'], 'desc' => $st['desc'], 'txnID' => $st['txnID'],
              'mode' => (string) ($st['data']['paymentMode'] ?? ''), 'signed' => $st['verified']]);
    }
    $out(['ok' => false, 'error' => 'unknown action']);
}

/* ------------------------------ forms ------------------------------ */
$flash = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = (string) ($_POST['act'] ?? '');
    if (!Security::verifyCsrf()) {
        $flash[] = ['bad', 'Session expired — फेरि खोल्नुहोस्।'];
    } elseif ($act === 'prod_keys') {
        $mid   = preg_replace('/[^A-Za-z0-9]/', '', (string) ($_POST['icici_prod_mid'] ?? '')) ?? '';
        $agg   = preg_replace('/[^A-Za-z0-9]/', '', (string) ($_POST['icici_prod_agg'] ?? '')) ?? '';
        $appid = preg_replace('/[^A-Za-z0-9]/', '', (string) ($_POST['icici_prod_appid'] ?? '')) ?? '';
        $key   = trim((string) ($_POST['icici_prod_key'] ?? ''));
        $bad   = [];
        /* icl2 (24 Dec 2026): Chrome filled the owner's e-mail into Aggregator ID; only the bank's number form is taken */
        if ($mid !== '' && preg_match('/^\d{10,20}$/', trim((string) ($_POST['icici_prod_mid'] ?? ''))) !== 1) {
            $bad[] = 'MID';
        }
        if ($agg !== '' && preg_match('/^A?\d{10,20}$/', trim((string) ($_POST['icici_prod_agg'] ?? ''))) !== 1) {
            $bad[] = 'Aggregator ID';
        }
        if ($key !== '' && (strlen($key) < 16 || strlen($key) > 200 || preg_match('/\s/', $key) === 1)) {
            $bad[] = 'Secret key';
        }
        if ($bad !== []) {
            $flash[] = ['bad', 'मिलेन: ' . implode(', ', $bad) . ' — केही सेभ भएन · nothing saved'];
        } else {
            $changed = [];
            foreach (['icici_prod_mid' => $mid, 'icici_prod_agg' => $agg, 'icici_prod_appid' => $appid] as $k => $v) {
                if ($v !== '' && $v !== Settings::getString($k, '')) {
                    Settings::set($k, $v, 'string', 'payments');
                    $changed[] = $k;
                }
            }
            if ($key !== '') {
                if (!SecretBox::available()) {
                    $flash[] = ['bad', SecretBox::whyNot()];
                } else {
                    Settings::set('icici_prod_key_box', SecretBox::seal($key, 'icici'), 'string', 'payments');
                    $changed[] = 'icici_prod_key_box';
                }
            }
            Settings::flush();
            if ($changed !== []) {
                Logger::audit('paylab.prod_keys', 'settings', 'icici', null, ['changed' => $changed], 'ICICI production keys saved (values not logged)');
                $flash[] = ['ok', 'सेभ भयो · saved: ' . implode(', ', $changed)];
            } elseif ($flash === []) {
                $flash[] = ['ok', 'केही फेरिएन · nothing changed'];
            }
        }
    } elseif ($act === 'env') {
        $want = (string) ($_POST['icici_env'] ?? 'uat') === 'production' ? 'production' : 'uat';
        $have = Settings::getString('icici_prod_mid', '') !== '' && Settings::getString('icici_prod_agg', '') !== ''
            && Settings::getString('icici_prod_key_box', '') !== '';
        if ($want === 'production' && (!$have || empty($_POST['sure']))) {
            $flash[] = ['bad', $have ? '"म पक्का छु" मा tick लगाउनुहोस् · tick "I am sure"' : 'पहिले production MID, Aggregator ID र Secret key सेभ गर्नुहोस् · save the production keys first'];
        } else {
            $old = Settings::getString('icici_env', 'uat');
            Settings::set('icici_env', $want, 'string', 'payments');
            if ($want === 'uat' && in_array('icici', PaymentAdapters::enabledKeys(), true)) {
                /* never show customers a UAT (test) bank page */
                $keys = array_values(array_diff(PaymentAdapters::enabledKeys(), ['icici']));
                Settings::set('payment_gateway', implode(',', $keys), 'string', 'payments');
            }
            Settings::flush();
            Logger::audit('paylab.env', 'settings', 'icici_env', ['icici_env' => $old], ['icici_env' => $want], 'ICICI environment switched');
            $flash[] = ['ok', 'ICICI अब ' . ($want === 'production' ? 'PRODUCTION (असली पैसा)' : 'UAT (test)') . ' मा · now ' . $want];
        }
    } elseif ($act === 'customers') {
        $on   = !empty($_POST['show']);
        $keys = PaymentAdapters::enabledKeys();
        if ($on && $uat) {
            $flash[] = ['bad', 'UAT (test) बैंक पेज ग्राहकलाई देखाइँदैन — पहिले production मा लानुहोस् · switch to production first'];
        } else {
            $new = $on ? array_values(array_unique(array_merge($keys, ['icici']))) : array_values(array_diff($keys, ['icici']));
            Settings::set('payment_gateway', implode(',', $new), 'string', 'payments');
            if (isset($_POST['upi_qr'])) {
                Settings::set('icici_upi_qr_on', !empty($_POST['upi_qr']) ? '1' : '0', 'bool', 'payments');
            }
            Settings::flush();
            Logger::audit('paylab.customers', 'settings', 'payment_gateway', ['payment_gateway' => implode(',', $keys)], ['payment_gateway' => implode(',', $new)], 'ICICI shown to customers: ' . ($on ? 'yes' : 'no'));
            $flash[] = ['ok', $on ? 'ग्राहकले अब Instant UPI + Card / Net banking देख्छन् · customers now see ICICI' : 'ग्राहकलाई ICICI लुकाइयो · ICICI hidden from customers'];
        }
    }
}

$csrf    = Security::csrfToken();
$urls    = BankUrls::all();
$custOn  = in_array('icici', PaymentAdapters::enabledKeys(), true);
$qrOn    = Settings::getBool('icici_upi_qr_on', true);
$prodSet = ['mid' => Settings::getString('icici_prod_mid', ''), 'agg' => Settings::getString('icici_prod_agg', ''),
            'appid' => Settings::getString('icici_prod_appid', ''), 'key' => Settings::getString('icici_prod_key_box', '') !== ''];
$envSet  = Settings::getString('icici_env', 'uat');
/* icl1: the last real payment the bank confirmed with these keys (lab ₹1 or a ticket) */
$realOk  = PayIntents::ready() ? (string) Database::scalar(
    "SELECT MAX(updated_at) FROM pay_intents WHERE provider = 'icici' AND env = 'production' AND state = 'paid'", [], '') : '';
$recent  = PayIntents::ready() ? Database::fetchAll(
    'SELECT i.*, b.pnr FROM pay_intents i LEFT JOIN bookings b ON b.id = i.booking_id ORDER BY i.id DESC LIMIT 15'
) : [];
/* pg2: the Instant UPI funnel, last 7 days (read-only; payment_events + pay_intents) */
$funnel = ['open' => 0, 'paid' => 0, 'held' => 0, 'qr' => 0, 'apps' => [], 'att' => 0, 'attPaid' => 0, 'median' => null, 'sale' => 0];
try {
    foreach (Database::fetchAll(
        "SELECT kind, COUNT(*) AS n FROM payment_events
          WHERE created_at > NOW() - INTERVAL 7 DAY AND (kind LIKE 'pl\_%' OR kind = 'icici_qr')
          GROUP BY kind"
    ) as $r) {
        $k = (string) $r['kind'];
        if (str_starts_with($k, 'pl_app_')) {
            $funnel['apps'][substr($k, 7)] = (int) $r['n'];
        } elseif (in_array($k, ['pl_open', 'pl_paid', 'pl_held'], true)) {
            $funnel[substr($k, 3)] = (int) $r['n'];
        } elseif ($k === 'icici_qr') {
            $funnel['qr'] = (int) $r['n'];
        } elseif ($k === 'pl_sale_paid') {
            $funnel['sale'] = (int) $r['n'];        // pg2 review: the bank's card / net-banking page - not Instant UPI
        }
    }
    arsort($funnel['apps']);
    if (PayIntents::ready()) {
        $funnel['att'] = (int) Database::scalar(
            "SELECT COUNT(*) FROM pay_intents WHERE booking_id IS NOT NULL AND kind IN ('sale', 'upi_qr') AND created_at > NOW() - INTERVAL 7 DAY", [], 0);
        $secs = array_map('intval', array_column(Database::fetchAll(
            "SELECT TIMESTAMPDIFF(SECOND, created_at, COALESCE(updated_at, created_at)) AS s FROM pay_intents
              WHERE booking_id IS NOT NULL AND kind IN ('sale', 'upi_qr') AND state = 'paid' AND COALESCE(last_code, '') <> 'HELD'
                AND created_at > NOW() - INTERVAL 7 DAY ORDER BY s LIMIT 2000"
        ), 's'));
        $funnel['attPaid'] = count($secs);
        if ($secs !== []) {
            sort($secs);
            $mid = intdiv(count($secs), 2);
            $funnel['median'] = count($secs) % 2 === 1 ? $secs[$mid] : intdiv($secs[$mid - 1] + $secs[$mid], 2);
        }
    }
} catch (Throwable $e) {
}
$pct = static fn(int $a, int $b): string => $b > 0 ? (string) round(100 * $a / $b) . '%' : '—';

$retRef  = strtoupper(trim((string) ($_GET['ref'] ?? '')));
$retRef  = $cfgOk && icici_is_lab_ref($retRef) ? $retRef : '';

admin_header('ICICI Pay Lab', 'payment-center');
echo PaySheet::css();
?>
<style>
.pl{max-width:900px}
.pl-card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:14px;margin:0 0 12px}
.pl-card h2{font-size:16px;margin:0 0 8px}
.pl-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:8px}
.pl-kv{border:1px solid var(--line);border-radius:12px;padding:8px 10px;min-width:0}
.pl-kv small{display:block;color:var(--mut);font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
.pl-kv b{display:block;word-break:break-all;font-size:14px}
.pl-env{display:inline-block;padding:3px 12px;border-radius:99px;font-weight:900;font-size:12px}
.pl-env.uat{background:#fff4e5;color:#7a4b00;border:1px solid #f0c27a}.pl-env.prod{background:#e7f8f0;color:#0a7c4a;border:1px solid #7fd3ab}
.pl-btns{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:8px;margin-top:8px}
.pl-btns button{min-height:50px;border-radius:14px;border:1px solid var(--line);background:var(--card);color:var(--ink);font:inherit;font-weight:800;cursor:pointer}
.pl-btns .pri{background:linear-gradient(120deg,#216af8,#0d47c6);color:#fff;border:0}
.pl-res{list-style:none;margin:10px 0 0;padding:0;display:grid;gap:6px}
.pl-res li{display:flex;gap:10px;align-items:flex-start;border:1px solid var(--line);border-radius:12px;padding:8px 10px;animation:ps-pop .3s ease-out both}
.pl-res li b{min-width:0}.pl-res .ic{flex:0 0 26px;height:26px;border-radius:50%;display:grid;place-items:center;font-weight:900;color:#fff}
.pl-res .ok .ic{background:#0b9e71}.pl-res .no .ic{background:#cd4154}
.pl-res small{display:block;color:var(--mut);word-break:break-word}
.pl-url{display:flex;gap:6px;align-items:center;border:1px solid var(--line);border-radius:10px;padding:6px 8px;margin:6px 0}
.pl-url code{flex:1;min-width:0;word-break:break-all;font-size:12.5px}
.pl-url button{min-height:36px;border-radius:8px;border:1px solid var(--line);background:var(--card);color:var(--ink);font-weight:700;cursor:pointer}
.pl-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:8px}
.pl-form label{display:grid;gap:4px;font-size:12.5px;font-weight:700;color:var(--mut)}
.pl-form input[type=text],.pl-form input[type=password]{min-height:44px;font-size:16px;padding:8px 10px;border:1px solid var(--line);border-radius:10px;background:var(--card);color:var(--ink);min-width:0;box-sizing:border-box;max-width:100%}
.pl-chk{display:flex;gap:8px;align-items:center;font-weight:700;margin:8px 0}
.pl-chk input{width:22px;height:22px}
.pl-flash{border-radius:12px;padding:10px 12px;margin:0 0 10px;font-weight:700}
.pl-flash.ok{background:#e7f8f0;color:#0a5c37}.pl-flash.bad{background:#fdecee;color:#8a1c2b}
.pl-t{width:100%;border-collapse:collapse;font-size:13px}.pl-t th,.pl-t td{border-bottom:1px solid var(--line);padding:6px 4px;text-align:left}
.pl-steps{margin:6px 0 0 18px;padding:0;font-size:13.5px}.pl-steps li{margin:4px 0}
</style>
<div class="pl">
  <?php foreach ($flash as [$t, $m]): ?><div class="pl-flash <?= $e($t) ?>" role="status"><?= $e($m) ?></div><?php endforeach; ?>
  <?php if (!$cfgOk): ?>
    <div class="pl-card">⚙️ यो server मा <code>payment/icici_config.php</code> छैन — ICICI यहाँ चल्दैन (live server मा मात्र) · no ICICI config on this server.</div>
  <?php else: ?>
  <div class="pl-card">
    <h2>🏦 ICICI Orange PG — स्थिति · Status <span class="pl-env <?= $uat ? 'uat' : 'prod' ?>"><?= $uat ? 'UAT · TEST' : 'PRODUCTION · LIVE' ?></span></h2>
    <div class="pl-grid">
      <div class="pl-kv"><small>Merchant ID</small><b><?= $e($mask((string) ICICI_MERCHANT_ID)) ?></b></div>
      <div class="pl-kv"><small>Aggregator ID</small><b><?= $e($mask((string) ICICI_AGGREGATOR_ID)) ?></b></div>
      <div class="pl-kv"><small>App ID</small><b><?= $e($mask((string) (defined('ICICI_APP_ID') ? ICICI_APP_ID : ''))) ?></b></div>
      <div class="pl-kv"><small>Secret key</small><b><?= defined('ICICI_SECRET_KEY') && (string) ICICI_SECRET_KEY !== '' ? '✓ set (' . strlen((string) ICICI_SECRET_KEY) . ')' : '✗ missing' ?></b></div>
      <div class="pl-kv"><small>Bank host</small><b><?= $e((string) parse_url((string) ICICI_URL_INITIATE_SALE, PHP_URL_HOST)) ?></b></div>
      <div class="pl-kv"><small>ग्राहकलाई देखिन्छ? · Customers</small><b><?= $custOn ? '✅ ' . ($qrOn ? 'Instant UPI + Card' : 'Card / Net banking') : '— लुकेको · hidden' ?></b></div>
    </div>
    <?php foreach ($urls as $u): if (!str_starts_with((string) ($u['key'] ?? ''), 'icici')) { continue; } ?>
      <div class="pl-url"><small style="min-width:120px"><?= $e((string) $u['label']) ?></small><code><?= $e((string) $u['url']) ?></code><button type="button" data-copy="<?= $e((string) $u['url']) ?>">Copy</button></div>
    <?php endforeach; ?>
  </div>

  <div class="pl-card">
    <h2>🔌 बैंकसँग जडान जाँच · Connection test</h2>
    <p style="font-size:13px;color:var(--mut);margin:0">Initiate Sale (₹1, कुनै बुकिङ होइन), kit अनुसारको Status Check र Generate QR — बैंकको हस्ताक्षर (hash) मिल्यो कि मिलेन।</p>
    <div class="pl-btns"><button type="button" class="pri" id="plConn">🔌 जाँच चलाउनुहोस् · Run test</button></div>
    <ul class="pl-res" id="plRes"></ul>
  </div>

  <div class="pl-card">
    <h2>⚡ ग्राहकले देख्ने जस्तै ₹1 test · Try it like a customer <?= $uat ? '<span class="pl-env uat">UAT — असली पैसा होइन</span>' : '<span class="pl-env prod">असली ₹1 · REAL MONEY</span>' ?></h2>
    <?php if ($uat): ?>
      <p style="font-size:13px;color:var(--mut);margin:0">UAT test: UPI मा <b>test@ybl</b> · Net banking मा <b>CC Avenue Test Bank</b> (OTP 123456) · card — ICICI kit (SaleApiIntegration.zip) को test card। कुनै बुकिङ / office alert हुँदैन।</p>
    <?php else: ?>
      <p style="font-size:13px;color:var(--mut);margin:0">तपाईंकै खाताबाट <b>असली ₹1</b> काटिन्छ र कम्पनीको ICICI खातामा जान्छ। कुनै बुकिङ बन्दैन। ग्राहकलाई देखाउनु अघि एक पटक UPI र एक पटक card गर्नुहोस् · a real ₹1 from your own account; no booking.</p>
      <p style="font-size:13px;font-weight:700;margin:6px 0 0"><?= $realOk !== '' ? '✅ पछिल्लो सफल असली भुक्तानी · last real payment confirmed: ' . $e($realOk) : '⏳ असली भुक्तानी अझै जाँचिएको छैन · no real payment confirmed yet' ?></p>
    <?php endif; ?>
      <div class="pl-btns">
        <button type="button" class="pri" id="plUpi">⚡ ₹1 UPI (QR) test</button>
        <button type="button" id="plSale">💳 ₹1 Card / Net banking test</button>
      </div>
      <p id="plErr" style="color:#cd4154;font-weight:700;min-height:18px;margin:8px 0 0"></p>
  </div>
  <?php endif; ?>

  <div class="pl-card">
    <h2>🔐 Production key · ICICI Merchant Dashboard → Key Management</h2>
    <form method="post" class="pl-form" autocomplete="off">
      <input type="hidden" name="<?= $e(CSRF_TOKEN_NAME) ?>" value="<?= $e($csrf) ?>"><input type="hidden" name="act" value="prod_keys">
      <label>Production MID<input type="text" name="icici_prod_mid" inputmode="numeric" placeholder="<?= $e($prodSet['mid'] !== '' ? $mask($prodSet['mid']) . ' (saved)' : '1000…') ?>"></label>
      <label>Aggregator ID<input type="text" name="icici_prod_agg" inputmode="numeric" autocomplete="off" placeholder="<?= $e($prodSet['agg'] !== '' ? $mask($prodSet['agg']) . ' (saved)' : '1000…') ?>"></label>
      <label>App ID<input type="text" name="icici_prod_appid" autocomplete="off" placeholder="<?= $e($prodSet['appid'] !== '' ? $mask($prodSet['appid']) . ' (saved)' : '') ?>"></label>
      <label>Secret key<input type="password" name="icici_prod_key" autocomplete="new-password" placeholder="<?= $prodSet['key'] ? '•••••• (saved — blank keeps it)' : '' ?>"></label>
      <div><button type="submit" class="btn">💾 सेभ · Save</button></div>
    </form>
    <p style="font-size:12.5px;color:var(--mut)">Key बन्द बाकसमा (SecretBox) राखिन्छ, फेरि कहिल्यै देखाइँदैन। खाली छोडे पुरानै रहन्छ।</p>
    <form method="post" style="margin-top:8px">
      <input type="hidden" name="<?= $e(CSRF_TOKEN_NAME) ?>" value="<?= $e($csrf) ?>"><input type="hidden" name="act" value="env">
      <label class="pl-chk"><input type="radio" name="icici_env" value="uat" <?= $envSet !== 'production' ? 'checked' : '' ?>> UAT (test)</label>
      <label class="pl-chk"><input type="radio" name="icici_env" value="production" <?= $envSet === 'production' ? 'checked' : '' ?>> PRODUCTION (असली पैसा)</label>
      <label class="pl-chk"><input type="checkbox" name="sure" value="1"> म पक्का छु · I am sure</label>
      <button type="submit" class="btn">🔁 बदल्नुहोस् · Switch</button>
      <small style="display:block;color:var(--mut);margin-top:4px">PRODUCTION तब मात्र चल्छ जब MID, Aggregator ID र Secret key तीनै सेभ छन् (अहिले चलिरहेको: <b><?= $e($uat ? 'UAT' : 'PRODUCTION') ?></b>)। ग्राहकले UAT पेज कहिल्यै देख्दैनन्। · Production runs only with all three saved.</small>
    </form>
    <form method="post" style="margin-top:10px">
      <input type="hidden" name="<?= $e(CSRF_TOKEN_NAME) ?>" value="<?= $e($csrf) ?>"><input type="hidden" name="act" value="customers">
      <label class="pl-chk"><input type="checkbox" name="show" value="1" <?= $custOn ? 'checked' : '' ?> <?= $uat ? 'disabled' : '' ?>> ग्राहकलाई ICICI देखाउने (Instant UPI + Card / Net banking)</label>
      <input type="hidden" name="upi_qr" value="0"><label class="pl-chk"><input type="checkbox" name="upi_qr" value="1" <?= $qrOn ? 'checked' : '' ?>> Instant UPI (QR / UPI एप सिधै)</label>
      <button type="submit" class="btn" <?= $uat ? 'disabled' : '' ?>>✅ सेभ · Save</button>
      <?php if ($uat): ?><small style="display:block;color:var(--mut);margin-top:4px">UAT मा ग्राहकलाई देखाइँदैन — production key आएपछि मात्र।</small><?php endif; ?>
    </form>
  </div>

  <div class="pl-card">
    <h2>📋 ICICI सँग माग्नुपर्ने · Ask ICICI for production</h2>
    <ol class="pl-steps">
      <li>Production MID, Aggregator ID, App ID र Secret key (Merchant Dashboard → Key Management) — माथिको फारममा राख्नुहोस्।</li>
      <li>Return URL र Webhook (Payment Advice) URL माथि Copy गरेर ICICI लाई दिनुहोस् — <b>https://www</b> भएकै ठेगाना।</li>
      <li>Server IP <b>93.127.167.249</b> whitelist गर्न भन्नुहोस् (UAT मा पहिल्यै भयो)।</li>
      <li>Webhook JSON वा form — दुवै चल्छ। Settlement Advice पनि पठाउन भन्न सक्नुहुन्छ।</li>
      <li>त्यसपछि PRODUCTION मा switch → 🔌 जडान जाँच → ⚡ असली ₹1 test → अनि "ग्राहकलाई देखाउने" tick।</li>
    </ol>
  </div>

  <div class="pl-card">
    <h2>📈 Instant UPI funnel · पछिल्ला ७ दिन · last 7 days</h2>
    <div class="pl-grid">
      <div class="pl-kv"><small>Sheet खोलियो · opened</small><b><?= (int) $funnel['open'] ?></b></div>
      <div class="pl-kv"><small>एप छानियो · app chosen</small><b><?= (int) array_sum($funnel['apps']) ?></b></div>
      <div class="pl-kv"><small>बैंकले पैसा पायो · paid</small><b><?= (int) $funnel['paid'] ?> <span style="color:var(--mut);font-size:12px">(<?= $e($pct((int) $funnel['paid'], (int) $funnel['open'])) ?>)</span></b></div>
      <div class="pl-kv"><small>Held (office ले मिलाउने)</small><b><?= (int) $funnel['held'] ?></b></div>
      <div class="pl-kv"><small>Attempts → paid</small><b><?= (int) $funnel['attPaid'] ?> / <?= (int) $funnel['att'] ?></b></div>
      <div class="pl-kv"><small>Median: attempt → paid</small><b><?= $funnel['median'] === null ? '—' : (int) $funnel['median'] . ' s' ?></b></div>
    </div>
    <?php if ($funnel['apps'] !== []): ?>
    <table class="pl-t" style="margin-top:8px"><tr><th>UPI app</th><th>Taps</th></tr>
      <?php foreach ($funnel['apps'] as $app => $n): ?><tr><td><?= $e((string) $app) ?></td><td><?= (int) $n ?></td></tr><?php endforeach; ?>
    </table>
    <?php endif; ?>
    <p style="font-size:12px;color:var(--mut);margin:6px 0 0">Bank QR बनेको (prefetch सहित): <?= (int) $funnel['qr'] ?> · Card / Net banking पेजबाट तिरिएको: <?= (int) $funnel['sale'] ?> · पढ्ने मात्र — कुनै बुकिङ / पैसा फेरिँदैन।</p>
  </div>

  <?php if ($recent !== []): ?>
  <div class="pl-card">
    <h2>🧾 पछिल्ला प्रयास · Recent attempts</h2>
    <div style="overflow-x:auto"><table class="pl-t">
      <tr><th>When</th><th>Booking</th><th>Kind</th><th>₹</th><th>State</th><th>Checks</th><th>Code</th><th>Env</th></tr>
      <?php foreach ($recent as $r): ?>
      <tr><td><?= $e(substr((string) $r['created_at'], 5, 11)) ?></td><td><?= $e((string) ($r['pnr'] ?? 'lab')) ?></td><td><?= $e((string) $r['kind']) ?></td>
        <td><?= $e(number_format((float) $r['amount'], 2)) ?></td><td><?= $e((string) $r['state']) ?></td><td><?= (int) $r['checks'] ?></td><td><?= $e((string) ($r['last_code'] ?? '')) ?></td><td><?= $e((string) $r['env']) ?></td></tr>
      <?php endforeach; ?>
    </table></div>
  </div>
  <?php endif; ?>
</div>
<?= PaySheet::markup() ?>
<?= PaySheet::js() ?>
<script>
(function () {
  var CSRF = <?= json_encode($csrf) ?>, RET = <?= json_encode($retRef) ?>;
  var UAT = <?= $uat ? 'true' : 'false' ?>;
  /* icl1: production = a real ₹1; nothing starts without a yes */
  function real(data) {
    if (UAT) return data;
    if (!window.confirm('असली ₹1 काटिन्छ। गर्ने हो?\nThis charges a REAL ₹1. Continue?')) return null;
    data.real = '1'; return data;
  }
  function post(data) {
    var fd = new FormData(); fd.append('<?= $e(CSRF_TOKEN_NAME) ?>', CSRF);
    Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
    return fetch(location.pathname, { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) { return r.json(); });
  }
  document.querySelectorAll('[data-copy]').forEach(function (b) { b.addEventListener('click', function () { try { navigator.clipboard.writeText(b.getAttribute('data-copy')).then(function () { b.textContent = 'Copied ✓'; }); } catch (e) {} }); });
  var conn = document.getElementById('plConn');
  if (conn) conn.addEventListener('click', function () {
    var ul = document.getElementById('plRes'); ul.innerHTML = '<li>⏳ बैंकसँग कुरा हुँदैछ…</li>'; conn.disabled = true;
    post({ ajax: 'conn' }).then(function (j) {
      conn.disabled = false; ul.innerHTML = '';
      if (!j.ok) { ul.innerHTML = '<li class="no"><span class="ic">!</span><b>' + (j.error || 'Error') + '</b></li>'; return; }
      j.rows.forEach(function (r, i) {
        var li = document.createElement('li'); li.className = r.ok ? 'ok' : 'no'; li.style.animationDelay = (i * 120) + 'ms';
        li.innerHTML = '<span class="ic">' + (r.ok ? '✓' : '✗') + '</span><b></b>';
        li.querySelector('b').textContent = r.name + ' — ' + r.code;
        var s = document.createElement('small'); s.textContent = r.note || ''; li.querySelector('b').appendChild(s);
        ul.appendChild(li);
      });
    }).catch(function () { conn.disabled = false; ul.innerHTML = '<li class="no"><span class="ic">!</span><b>Network error</b></li>'; });
  });

  var watching = null, goNow = null;
  document.addEventListener('visibilitychange', function () { if (!document.hidden && goNow) { clearTimeout(watching); goNow(); } });
  function watch(ref) {
    clearTimeout(watching);
    var t0 = Date.now();
    var go = goNow = function () {
      post({ ajax: 'status', ref: ref }).then(function (j) {
        if (j.ok && j.state === 'success') { goNow = null; PaySheet.success({ amount: 1, uat: UAT, stay: true, sub: 'Bank txn ' + (j.txnID || '') + (j.mode ? ' · ' + j.mode : '') }); return; }
        if (j.ok && j.state === 'failed') { goNow = null; PaySheet.fail({ uat: UAT, sub: (j.desc || '') + ' (' + (j.code || '') + ')' }); return; }
        if (Date.now() - t0 < 15 * 60 * 1000) watching = setTimeout(go, 3000);
      }).catch(function () { watching = setTimeout(go, 6000); });
    };
    watching = setTimeout(go, 1500);
  }
  var err = document.getElementById('plErr');
  var upiB = document.getElementById('plUpi');
  if (upiB) upiB.addEventListener('click', function () {
    var d = real({ ajax: 'upi' }); if (!d) return;
    err.textContent = ''; upiB.disabled = true;
    post(d).then(function (j) {
      upiB.disabled = false;
      if (!j.ok) { err.textContent = j.error || 'Error'; return; }
      PaySheet.open('wait', { amount: 1, seconds: j.expiresIn, uat: UAT, qr: j.qr, showQr: true,
        again: PaySheet.touch ? function () { location.href = j.upi; } : null, onClose: function () { clearTimeout(watching); goNow = null; } });
      watch(j.ref);
    }).catch(function () { upiB.disabled = false; err.textContent = 'Network error'; });
  });
  var saleB = document.getElementById('plSale');
  if (saleB) saleB.addEventListener('click', function () {
    var d = real({ ajax: 'sale' }); if (!d) return;
    err.textContent = ''; saleB.disabled = true;
    post(d).then(function (j) {
      if (!j.ok) { saleB.disabled = false; err.textContent = j.error || 'Error'; return; }
      location.href = j.url;
    }).catch(function () { saleB.disabled = false; err.textContent = 'Network error'; });
  });
  if (RET) { PaySheet.open('wait', { amount: 1, uat: UAT, sub: 'बैंकबाट फर्कनुभयो — नतिजा सोध्दैछौं · asking the bank' }); watch(RET); }
})();
</script>
<?php admin_footer();
