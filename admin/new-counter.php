<?php
/**
 * admin/new-counter.php - एउटै पानाबाट नयाँ काउन्टर · a new counter from one page (nc1, 30 Dec 2026).
 * Name, address, phone, map and PIN in, a ready counter and its paper guide out. No rule of its own: CounterDesk::save() makes the
 * counter, DeskPin::set() its login and PIN. ?sheet=CODE is the one-page Nepali guide to print. Superadmin only. The PIN is never shown.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/deskpin.php';
require_once INCLUDE_PATH . '/qr.php';
$admin = admin_boot('bookings.view');
if (!Auth::isSuperadmin()) { http_response_code(403); exit('यो पाना सुपर एडमिनको हो · Superadmin only.'); }
$e    = static fn($v): string => Security::e((string) $v);
$base = rtrim((string) APP_URL, '/');
$exe  = 'downloads/S-Hari-POS-Setup.exe';
$apk  = 'downloads/S-Hari-POS.apk';
$err  = '';
$in   = ['code' => '', 'name' => '', 'country' => 'IN', 'address' => '', 'phone' => '', 'map_url' => ''];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    Security::requireCsrf();
    foreach ($in as $k => $_) { $in[$k] = trim(is_string($_POST[$k] ?? null) ? $_POST[$k] : ''); }
    $in['code']    = strtoupper($in['code']);
    $in['country'] = $in['country'] === 'NP' ? 'NP' : 'IN';
    try {
        $pin = is_string($_POST['pin'] ?? null) ? $_POST['pin'] : '';
        if (preg_match('/^[A-Z]{3,5}$/', $in['code']) !== 1) { throw new RuntimeException('छोटो नाम अंग्रेजीका ३ देखि ५ अक्षर राख्नुहोस्, जस्तै SMT · The short code is 3 to 5 English letters.'); }
        if (CounterDesk::get($in['code']) !== null) { throw new RuntimeException('यो छोटो नाम अर्को काउन्टरको छ, अर्को राख्नुहोस् · This code is taken.'); }
        if (mb_strlen($in['name']) < 3) { throw new RuntimeException('काउन्टरको नाम लेख्नुहोस् · Write the name.'); }
        if (mb_strlen($in['address']) < 5) { throw new RuntimeException('ठेगाना लेख्नुहोस्, टिकटमा छापिन्छ · Write the address, it is printed on the ticket.'); }
        if (strlen((string) preg_replace('/\D/', '', $in['phone'])) < 10) { throw new RuntimeException('फोन नम्बर १० अंकको लेख्नुहोस् · A 10-digit phone.'); }
        if ($in['map_url'] !== '' && preg_match('#^https://#i', $in['map_url']) !== 1) { throw new RuntimeException('नक्साको link https:// बाट सुरु हुनुपर्छ · The map link starts with https://'); }
        if ($pin !== (string) ($_POST['pin2'] ?? '')) { throw new RuntimeException('दुई पटकको PIN मिलेन · The two PINs are not the same.'); }
        if (($why = CodeLogin::newProblem('pin', $pin)) !== null) { throw new RuntimeException($why); }
        Database::transaction(static function () use ($in, $pin, $admin): void {      // both or neither: no counter without its login
            $code = CounterDesk::save($in + ['is_active' => 1, 'sort_order' => 90, 'default_direction' => $in['country'] === 'NP' ? 'toIndia' : 'toNepal']);
            Logger::audit('counter.save', 'counter_location', $code, null, CounterDesk::get($code), 'new counter by admin #' . (int) $admin['id']);
            DeskPin::set($code, $pin, (int) $admin['id']);
        });
        CounterDesk::flush();
        header('Location: /admin/new-counter.php?made=' . rawurlencode($in['code']));
        exit;
    } catch (Throwable $x) {
        CounterDesk::flush();
        $plain = ($x instanceof RuntimeException && !($x instanceof PDOException)) || $x instanceof InvalidArgumentException;
        if (!$plain) { Logger::error('new counter failed', ['e' => $x->getMessage()]); }
        $err = $plain ? $x->getMessage() : 'सेभ भएन, फेरि थिच्नुहोस् · Not saved, try again.';
    }
}

/* ---- the paper guide ---- */
$sheet = CounterDesk::get(is_string($_GET['sheet'] ?? null) ? $_GET['sheet'] : '');
if ($sheet !== null) {
    $site = $base . '/pos/';
    ?><!doctype html><html lang="ne"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= $e($sheet['name']) ?></title><style>
@page{size:A4;margin:13mm}body{font:15.5px/1.5 "Noto Sans Devanagari","Nirmala UI",Mangal,system-ui,sans-serif;color:#111;max-width:184mm;margin:0 auto;padding:12px}h1{font-size:25px;margin:0;color:#0A2A5E}h2{font-size:17.5px;margin:13px 0 3px;color:#0A2A5E;border-bottom:2px solid #C24A00}ol,ul{margin:4px 0;padding-left:24px}li{margin:2px 0}.t{display:flex;justify-content:space-between;gap:14px;align-items:flex-start}.t img{width:31mm;image-rendering:pixelated}.t small{display:block;text-align:center}.g{display:grid;grid-template-columns:1fr 1fr;gap:0 22px}.w{border:2px solid #9E1C14;border-radius:10px;padding:7px 12px;margin-top:11px}button{font:inherit;font-weight:700;padding:10px 18px;min-height:46px}@media print{.np{display:none}}@media(max-width:620px){.g{grid-template-columns:1fr}}
</style></head><body><p class="np"><button onclick="print()">🖨️ छाप्ने</button></p>
<div class="t"><div><h1><?= $e($sheet['name']) ?></h1><div>काउन्टरको छोटो नाम: <b><?= $e($sheet['code']) ?></b><br><?= $e($sheet['address'] ?? '') ?><br>फोन: <?= $e($sheet['phone'] ?? '') ?></div></div><div><img src="<?= $e(QrCode::dataUri($site, 5, 2)) ?>" alt=""><small>फोनमा खोल्ने</small></div></div>
<h2>के के चाहिन्छ</h2><ul><li>Windows 10 वा 11 (64-bit) भएको कम्प्युटर, 4 GB RAM, 1 GB खाली ठाउँ। वा Android फोन।</li><li>Thermal प्रिन्टर, 80 mm (58 mm पनि चल्छ), USB वा WiFi / LAN वा Bluetooth।</li><li>इन्टरनेट वा फोनको hotspot। नेट काटिए पनि काम रोकिँदैन।</li><li>बत्ती जाँदा काम रोकिन नदिन सानो UPS राख्नु राम्रो।</li></ul>
<div class="g"><div><h2>पहिलो दिन</h2><ol><li>Browser मा <b><?= $e(preg_replace('#^https?://#', '', $base)) ?>/<?= $e($exe) ?></b> लेखेर app ल्याउनुहोस् र install गर्नुहोस्।</li><li>App खोलेर <b><?= $e($sheet['name']) ?></b> छान्नुहोस्।</li><li>PIN हाल्नुहोस्। PIN कागजमा नलेख्नुहोस्।</li><li>"सेटिङ" मा प्रिन्टर छानेर <b>TEST</b> छाप्नुहोस्।</li></ol></div>
<div><h2>टिकट काट्ने</h2><ol><li>मिति र जाने दिशा छान्नुहोस्।</li><li>खाली सिट थिच्नुहोस्।</li><li>नाम, मोबाइल र चढ्ने ठाउँ हाल्नुहोस्।</li><li>लिएको पैसा लेख्नुहोस्। थोरै लिए बाँकी टिकटमा छापिन्छ।</li><li>"टिकट काट्ने" थिचेर कागज दिनुहोस्।</li></ol></div>
<div><h2>नेट नहुँदा</h2><ul><li>टिकट काट्न मिल्छ, कागज छापिन्छ।</li><li>कागजमा सिट नम्बर छैन भने यात्रुलाई "सिट पछि आउँछ" भन्नुहोस्।</li><li>नेट आएपछि आफैँ जान्छ। App बन्द नगर्नुहोस्।</li></ul></div>
<div><h2>साँझको हिसाब</h2><ol><li>"आजको हिसाब" खोल्नुहोस्।</li><li>खर्च र मालिकलाई दिएको पैसा लेख्नुहोस्।</li><li>दराजको नगद गनेर लेख्नुहोस्।</li><li>फरक शून्य भए बुझाउनुहोस्। फरक भए कारण लेख्नुहोस्।</li></ol></div></div>
<h2>कागज निस्किएन भने</h2><p>फेरि टिकट नकाट्नुहोस्। प्रिन्टरको बत्ती र कागज हेर्नुहोस्, अनि <b>"काटेका"</b> मा गएर त्यही टिकट फेरि छाप्नुहोस्।</p>
<div class="w"><b>⚠️ PIN, OTP वा password कसैलाई नदिनुहोस्।</b> कार्यालयले फोनमा कहिल्यै माग्दैन।</div></body></html><?php
    exit;
}

$made = CounterDesk::get(is_string($_GET['made'] ?? null) ? $_GET['made'] : '');
$iso  = Settings::getBool('counter_desk_isolation', false);
admin_header('नयाँ काउन्टर · New counter', 'new-counter');
?>
<style>.nc{max-width:760px;margin:0 auto}.nc .c{background:var(--card,#fff);border:1px solid var(--line,#dfe5ef);border-radius:16px;padding:16px;margin:0 0 14px}.nc h3{margin:0 0 8px;font-size:17px}.nc label{display:grid;gap:4px;font-weight:700;margin:0 0 12px}.nc label small{font-weight:500;color:var(--mut,#56657c)}.nc input,.nc select{font:inherit;font-size:16px;min-height:48px;border-radius:11px;border:1.5px solid var(--line,#ccd5e3);background:var(--card,#fff);color:inherit;padding:0 12px;width:100%;box-sizing:border-box}.nc .two{display:grid;grid-template-columns:1fr 1fr;gap:0 12px}.nc .b{display:flex;align-items:center;justify-content:center;font:inherit;font-weight:800;min-height:52px;width:100%;border:0;border-radius:12px;background:#C24A00;color:#fff;cursor:pointer;text-decoration:none;box-sizing:border-box}.nc .b.w{background:transparent;color:inherit;border:1.5px solid var(--line,#ccd5e3)}.nc .ok{background:#DDF3E4;color:#0B6B34}.nc .bad{background:#FBE3E1;color:#9E1C14}.nc .r{display:flex;gap:10px;justify-content:space-between;align-items:center;padding:8px 0;border-bottom:1px solid var(--line,#e6ebf3);flex-wrap:wrap}.nc .r a{min-height:44px;display:inline-flex;align-items:center;font-weight:700}@media(max-width:520px){.nc .two{grid-template-columns:1fr}}</style>
<div class="nc">
<?php if ($err !== ''): ?><div class="c bad" role="alert"><b><?= $e($err) ?></b></div><?php endif; ?>
<?php if ($made !== null): ?><div class="c ok" role="status"><h3>✅ <?= $e($made['name']) ?> तयार भयो</h3><p>अब guide छापेर काउन्टरमा दिनुहोस्। PIN मुखले मात्र भन्नुहोस्।</p></div><div class="c two"><a class="b" target="_blank" href="?sheet=<?= $e($made['code']) ?>">🖨️ Guide छाप्ने</a><a class="b w" href="/<?= $e($exe) ?>">⬇️ Windows app</a></div><?php endif; ?>
<form method="post" class="c" autocomplete="off"><?= Security::csrfField() ?><h3>🏪 नयाँ काउन्टर</h3>
<label>नाम<small>जस्तै: Surat Bus Samiti</small><input name="name" maxlength="100" required value="<?= $e($in['name']) ?>"></label>
<div class="two"><label>छोटो नाम<small>अंग्रेजीका ३ देखि ५ अक्षर, जस्तै SMT</small><input name="code" maxlength="5" pattern="[A-Za-z]{3,5}" required style="text-transform:uppercase" value="<?= $e($in['code']) ?>"></label>
<label>देश<small>पैसा र टिकटको कम्पनी यसैले छान्छ</small><select name="country"><option value="IN">🇮🇳 भारत · ₹</option><option value="NP"<?= $in['country'] === 'NP' ? ' selected' : '' ?>>🇳🇵 नेपाल · रू</option></select></label></div>
<label>ठेगाना<small>टिकटमा छापिन्छ</small><input name="address" maxlength="190" required value="<?= $e($in['address']) ?>"></label>
<div class="two"><label>फोन<input name="phone" inputmode="tel" maxlength="20" required value="<?= $e($in['phone']) ?>"></label><label>Google नक्साको link<small>नभए खाली छोड्नुहोस्</small><input name="map_url" inputmode="url" maxlength="250" value="<?= $e($in['map_url']) ?>"></label></div>
<div class="two"><label>PIN<small>४ वा ६ अंक, 1234 जस्तो होइन</small><input name="pin" type="password" inputmode="numeric" pattern="\d{4}|\d{6}" maxlength="6" required autocomplete="new-password"></label><label>PIN फेरि<input name="pin2" type="password" inputmode="numeric" pattern="\d{4}|\d{6}" maxlength="6" required autocomplete="new-password"></label></div>
<button class="b">काउन्टर बनाउने</button></form>
<div class="c <?= $iso ? '' : 'bad' ?>"><b><?= $iso ? '🔒 हरेक काउन्टरले आफ्नो बिक्री मात्र देख्छ।' : '⚠️ अहिले हरेक काउन्टरले सबै काउन्टरको बिक्री देख्छ।' ?></b><?php if (!$iso): ?><br>बाहिरको (बस समितिको) काउन्टर खोल्नुअघि <a href="/admin/counters.php" style="color:inherit"><b>काउन्टरको पाना</b></a> बाट "Desk isolation" खोल्नुहोस्।<?php endif; ?></div>
<div class="c"><h3>काउन्टरहरू</h3><?php foreach (CounterDesk::all(true) as $d): $k = DeskPin::clerk((string) $d['code']); $has = $k !== null && (string) ($k['pin_hash'] ?? '') !== ''; $lack = array_filter([$has ? '' : 'PIN', trim((string) ($d['address'] ?? '')) === '' ? 'ठेगाना' : '', trim((string) ($d['phone'] ?? '')) === '' ? 'फोन' : '', ($sl = CounterDesk::slipFacts((string) $d['code']))['map'] === '' ? 'नक्सा' : '']); $cp = Settings::companyFor(null, CounterDesk::entity((string) $d['code'])); ?>
<div class="r"><span><b><?= $e($d['name']) ?></b> · <?= $e($d['code']) ?><br><small><?= $lack === [] ? '✅ तयार' : '⏳ बाँकी: ' . $e(implode(', ', $lack)) ?></small></span><span><a target="_blank" href="?sheet=<?= $e($d['code']) ?>">🖨️ Guide</a> &nbsp; <a href="/admin/counters.php?edit=<?= $e($d['code']) ?>">मिलाउने</a><?php if (!$has): ?> &nbsp; <a href="/admin/counter-pins.php">PIN</a><?php endif; ?></span>
<details style="flex-basis:100%"><summary style="min-height:44px;display:flex;align-items:center;cursor:pointer;font-weight:700">🎫 टिकटमा यस्तो आउँछ</summary><div style="background:#fff;color:#000;border:1px dashed #555;max-width:290px;margin:0 auto;padding:10px;text-align:center;line-height:1.3"><img src="/pos/logo-bw.png" alt="" style="height:58px;max-width:100%"><br><b><?= $e(implode(' · ', array_filter([$sl['town'], $sl['phone']]))) ?></b><br><?= $e($sl['address'] !== '' ? $sl['address'] : '(ठेगाना छैन)') ?><br><img src="<?= $e(QrCode::dataUri($sl['map'] ?: $sl['book'], 4, 2)) ?>" alt="" style="width:104px;image-rendering:pixelated"><br><small><?= $sl['map'] !== '' ? 'काउन्टरको नक्सा' : 'यो काउन्टरबाट फेरि टिकट काट्ने link' ?><br><b><?= $e(mb_strtoupper((string) $cp['name'])) ?></b></small></div></details></div><?php endforeach; ?></div></div>
<?php admin_footer();
