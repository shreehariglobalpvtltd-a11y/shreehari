<?php
/**
 * admin/visiting-cards.php — 🪪 Visiting cards (vc1, 4 Dec 2026).
 *
 * Owner (romanised Nepali, with a screenshot of the website's four bus lines):
 * a premium visiting card for each person — photo, name, agent code, office,
 * website, S Hari logo; FRONT = the person + their WhatsApp QR, BACK = S Hari's
 * office numbers + the four buses' numbers. Ten professional templates to pick
 * from, edit in one place, download as PNG in one click. No ID card here.
 *
 *   (no params)      → the table: everyone, search, template, ✏ Edit / ⬇ PNG on each row
 *   ?qr=<text>       → JSON QR matrix (the canvas draws it; text ≤ 300 chars)
 *   POST action=save → JSON; saves one person's template + edited lines (table vc_cards)
 *   POST action=photo → JSON; a new face photo (AgentPro::setPhoto: square, 640 px, no EXIF) - office or self
 *   POST action=kyc   → JSON; ✅ KYC approve / undo (AgentWallet::kycVerify) - office with staff.manage only
 *
 * kyc1 (owner 4 Dec 2026): "KYC approved admin le gardina milos, ID card generate bhai halos, photo name
 * number matra" - the office approves KYC from this table in one tap and the card is ready at once:
 * template 'simple' = photo + name + number on the person's side, S Hari's offices + buses on the other.
 * A KYC-verified person with no saved design gets 'simple' by default.
 *
 * The office (staff.manage / commissions.view + AgentPro::officeAllowed) sees and edits
 * everyone; anybody else sees only their own card and may pick their template.
 * Drawing is in assets/vcard/vcard.js (canvas, 1050×600 = 3.5×2 in at 300 dpi).
 * Back-side numbers come from Settings (company_247_phone, office phone, WhatsApp,
 * nepal_phone) and CompanyRules::buses() — the same lines the website shows.
 *
 * tests/vc1-visiting-cards-test.php
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/agentwallet.php';
require_once INCLUDE_PATH . '/agentpro.php';
require_once INCLUDE_PATH . '/qr.php';
if (is_file(INCLUDE_PATH . '/companyrules.php')) {
    require_once INCLUDE_PATH . '/companyrules.php';
}
if (is_file(INCLUDE_PATH . '/teampurge.php')) {
    require_once INCLUDE_PATH . '/teampurge.php';
}
$admin = admin_boot();
$me    = (int) ($admin['id'] ?? 0);
$e     = static fn($v): string => Security::e((string) ($v ?? ''));

const VC_TEMPLATES = ['simple', 'royal', 'sunrise', 'minimal', 'gold', 'himalaya', 'corporate', 'emerald', 'nepal', 'ribbon', 'night'];
const VC_FIELDS    = ['name' => 80, 'designation' => 80, 'code' => 30, 'phone' => 30, 'wa' => 20, 'office' => 90, 'web' => 60, 'tagline' => 70];

$office = AgentPro::available() && AgentPro::officeAllowed($admin)
    && (Auth::can('staff.manage') || Auth::can('commissions.view'));
/* kyc1: approving KYC is the same right as on the agent's 360 page (admin/agent-360.php $canManage) */
$canKyc = $office && Auth::can('staff.manage') && (string) ($admin['role'] ?? '') !== 'viewer' && AgentWallet::kycAvailable();

/** The table, made on first use (also database/upgrade-2026-12-04-vc1-visiting-cards.sql). */
$vcReady = static function (): bool {
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        Database::query("CREATE TABLE IF NOT EXISTS vc_cards (
            admin_id   INT UNSIGNED NOT NULL PRIMARY KEY,
            tpl        VARCHAR(20)  NOT NULL DEFAULT 'royal',
            data       TEXT         NULL,
            updated_by INT UNSIGNED NULL,
            updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $ok = true;
    } catch (Throwable $ex) {
        try {
            Database::fetch('SELECT admin_id FROM vc_cards LIMIT 1');
            $ok = true;
        } catch (Throwable $ex2) {
            Logger::warning('vc_cards table missing: ' . $ex2->getMessage(), [], 'agent');
            $ok = false;
        }
    }
    return $ok;
};

$json = static function (array $out, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

/* ---------------- ?qr= : the QR matrix for the canvas ---------------- */
if (isset($_GET['qr'])) {
    $t = (string) $_GET['qr'];
    if ($t === '' || strlen($t) > 300) {
        $json(['ok' => false, 'error' => 'bad text'], 400);
    }
    try {
        $mx = QrCode::matrix($t);
    } catch (Throwable $ex) {
        $json(['ok' => false, 'error' => 'qr failed'], 500);
    }
    $rows = [];
    foreach ($mx as $r) {
        $line = '';
        foreach ($r as $v) {
            $line .= $v ? '1' : '0';
        }
        $rows[] = $line;
    }
    header('Cache-Control: private, max-age=86400');
    $json(['ok' => true, 'm' => $rows]);
}

/* ---------------- POST save ---------------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!Security::verifyCsrf()) {
        $json(['ok' => false, 'error' => 'पेज पुरानो भयो, रिफ्रेस गर्नुहोस् · Page expired, refresh'], 419);
    }
    if ((string) ($admin['role'] ?? '') === 'viewer') {
        $json(['ok' => false, 'error' => 'View-only account'], 403);
    }
    $id  = (int) ($_POST['id'] ?? 0);
    $act = (string) ($_POST['action'] ?? 'save');

    /* ---- kyc1: a face photo / the KYC verdict, one tap from the table ---- */
    if ($act === 'photo' || $act === 'kyc') {
        if ($id <= 0 || ($act === 'kyc' ? !$canKyc : (!$office && $id !== $me))) {
            $json(['ok' => false, 'error' => 'अनुमति छैन · Not allowed'], 403);
        }
        $target = Database::fetch('SELECT id, role FROM admins WHERE id = :id', ['id' => $id]);
        if ($target === null) {
            $json(['ok' => false, 'error' => 'No such person'], 404);
        }
        if ((string) $target['role'] === 'superadmin' && $id !== $me && !Auth::isSuperadmin()) {
            $json(['ok' => false, 'error' => 'Only a super-admin changes this person'], 403);
        }
        try {
            if ($act === 'photo') {
                if (!isset($_FILES['photo']) || (int) ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    $json(['ok' => false, 'error' => 'फोटो छान्नुहोस् · Choose a photo (JPG / PNG, max 10 MB)'], 400);
                }
                $path = AgentPro::setPhoto($id, $_FILES['photo'], $me);
                $json(['ok' => true, 'photo' => '/uploads/' . $path . '?v=' . time()]);
            }
            $verdict = (string) ($_POST['kyc'] ?? '');
            if (!in_array($verdict, ['verified', 'none'], true)) {
                $json(['ok' => false, 'error' => 'Unknown KYC choice'], 400);
            }
            if ($verdict === 'verified' && (string) (AgentWallet::profile($id)['photo_path'] ?? '') === '') {
                $json(['ok' => false, 'error' => 'पहिले फोटो राख्नुहोस् · Add the photo first'], 422);
            }
            AgentWallet::kycVerify($id, $verdict, $verdict === 'verified' ? 'Approved on the visiting-card page' : 'Approval undone on the visiting-card page', $me);
            $json(['ok' => true, 'kyc' => $verdict]);
        } catch (Throwable $ex) {
            $json(['ok' => false, 'error' => $ex->getMessage()], 422);
        }
    }

    $tpl = (string) ($_POST['tpl'] ?? '');
    if (!in_array($tpl, VC_TEMPLATES, true)) {
        $json(['ok' => false, 'error' => 'Unknown template'], 400);
    }
    if ($id <= 0 || (!$office && $id !== $me)) {
        $json(['ok' => false, 'error' => 'अनुमति छैन · Not allowed'], 403);
    }
    $target = Database::fetch('SELECT id, role FROM admins WHERE id = :id', ['id' => $id]);
    if ($target === null) {
        $json(['ok' => false, 'error' => 'No such person'], 404);
    }
    if ((string) $target['role'] === 'superadmin' && $id !== $me && !Auth::isSuperadmin()) {
        $json(['ok' => false, 'error' => 'Only a super-admin edits this card'], 403);
    }
    $data = [];
    $in   = json_decode((string) ($_POST['data'] ?? '{}'), true);
    if (is_array($in)) {
        foreach (VC_FIELDS as $k => $max) {
            if (!$office && in_array($k, ['name', 'code', 'designation'], true)) {
                continue;                                   // a member may not rename or re-code themselves
            }
            if (isset($in[$k]) && is_string($in[$k])) {
                $v = trim(Security::clean($in[$k], $max));
                if ($v !== '') {
                    $data[$k] = $v;
                }
            }
        }
        if (isset($data['wa'])) {
            $data['wa'] = preg_replace('/\D/', '', $data['wa']) ?? '';
            if (strlen($data['wa']) < 8) {
                unset($data['wa']);
            }
        }
        foreach (['zoom', 'buses'] as $k) {
            if (isset($in[$k]) && is_numeric($in[$k])) {
                $data[$k] = $k === 'zoom' ? max(1.0, min(2.5, (float) $in[$k])) : ((int) $in[$k] ? 1 : 0);
            }
        }
    }
    if (!$vcReady()) {
        $json(['ok' => false, 'error' => 'Table vc_cards missing — run the migration'], 500);
    }
    Database::query(
        'INSERT INTO vc_cards (admin_id, tpl, data, updated_by) VALUES (:a, :t, :d, :b)
         ON DUPLICATE KEY UPDATE tpl = VALUES(tpl), data = VALUES(data), updated_by = VALUES(updated_by)',
        ['a' => $id, 't' => $tpl, 'd' => json_encode($data, JSON_UNESCAPED_UNICODE), 'b' => $me]
    );
    Logger::info('visiting card saved', ['member' => $id, 'tpl' => $tpl, 'by' => $me], 'agent');
    $json(['ok' => true, 'tpl' => $tpl, 'data' => $data]);
}

/* ---------------- the company side (same for every card) ---------------- */
$co   = Settings::company();
$fmt  = static function (string $raw): string {
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    return class_exists('CompanyRules') ? CompanyRules::pretty($raw) : $raw;
};
$offices = [];
$seenNo  = [];
$addLine = static function (string $label, string $num) use (&$offices, &$seenNo, $fmt): void {
    foreach (preg_split('#\s*/\s*#', $num) ?: [] as $one) {
        $one = trim($one);
        $k   = substr(preg_replace('/\D/', '', $one) ?? '', -10);
        if (strlen($k) < 8 || isset($seenNo[$k])) {
            continue;
        }
        if (strlen(preg_replace('/\D/', '', $one) ?? '') === 10 && str_starts_with($k, '9') && str_contains($label, 'Nepal')) {
            $one = '+977 ' . $one;
        }
        $seenNo[$k] = true;
        $n = count(array_filter($offices, static fn($o) => str_starts_with($o['label'], $label)));
        $offices[]  = ['label' => $n > 0 ? $label . ' ' . ($n + 1) : $label, 'phone' => $fmt($one)];
    }
};
$addLine('India 24×7', (string) ($co['phone247'] ?? ''));
$addLine('Head office', (string) ($co['phone'] ?? ''));
$addLine('WhatsApp', (string) ($co['whatsapp'] ?? ''));
$addLine('Nepal office', Settings::getString('nepal_phone', ''));
$offices = array_slice($offices, 0, 4);

$buses = [];
if (class_exists('CompanyRules')) {
    try {
        foreach (array_slice(CompanyRules::buses(), 0, 4) as $b) {
            $buses[] = ['code' => (string) $b['code'], 'name' => (string) $b['name'], 'phone' => (string) $b['phone']];
        }
    } catch (Throwable $ex) {
        $buses = [];
    }
}
$web = trim((string) ($co['web'] ?? 'shreehariglobal.in'));
$company = [
    'name'     => 'S HARI GLOBAL',
    'legal'    => (string) ($co['legal'] ?? 'S Hari Global Private Limited'),
    'tagline'  => (string) ($co['cardTagline'] ?? 'Your Trusted Travel Partner'),
    'service'  => (string) ($co['service'] ?? 'India & Nepal Travel Service'),
    'address'  => (string) ($co['address'] ?? ''),
    'web'      => $web,
    'webUrl'   => 'https://' . preg_replace('#^https?://#', '', $web),
    'email'    => (string) ($co['email'] ?? ''),
    'offices'  => $offices,
    'buses'    => $buses,
];

/* ---------------- the people ---------------- */
$saved = [];
if ($vcReady()) {
    try {
        foreach (Database::fetchAll('SELECT admin_id, tpl, data FROM vc_cards') as $r) {
            $d = json_decode((string) ($r['data'] ?? ''), true);
            $saved[(int) $r['admin_id']] = ['tpl' => (string) $r['tpl'], 'data' => is_array($d) ? $d : []];
        }
    } catch (Throwable $ex) {
        $saved = [];
    }
}
$archived = [];
if (class_exists('TeamPurge')) {
    try {
        $archived = TeamPurge::archivedIds();
    } catch (Throwable $ex) {
        $archived = [];
    }
}
$ids = [];
if ($office) {
    try {
        foreach (AgentPro::roster() as $r) {
            $rid = (int) $r['id'];
            if (!empty($r['active']) && empty($r['suspended']) && !isset($archived[$rid])) {
                $ids[] = $rid;
            }
        }
    } catch (Throwable $ex) {
        $ids = [];
    }
}
if (!$office || !in_array($me, $ids, true)) {
    if (!$office) {
        $ids = [$me];
    }
}
/* kyc1: each person's KYC state, one query */
$kycOf = [];
if (AgentWallet::kycAvailable() && $ids !== []) {
    try {
        foreach (Database::fetchAll('SELECT admin_id, kyc_status FROM admin_profiles WHERE admin_id IN (' . implode(',', array_map('intval', $ids)) . ')') as $r) {
            $kycOf[(int) $r['admin_id']] = (string) $r['kyc_status'];
        }
    } catch (Throwable $ex) {
        $kycOf = [];
    }
}
$people = [];
foreach ($ids as $pid) {
    try {
        $m = AgentPro::available() ? AgentPro::member($pid, false) : null;
    } catch (Throwable $ex) {
        $m = null;
    }
    if ($m === null) {
        $a = Database::fetch('SELECT id, full_name, phone, role FROM admins WHERE id = :id', ['id' => $pid]);
        if ($a === null) {
            continue;
        }
        $digits = preg_replace('/\D/', '', (string) $a['phone']) ?? '';
        $m = ['id' => $pid, 'name' => (string) $a['full_name'], 'designation' => ucfirst((string) $a['role']), 'idNo' => '',
              'roleLabel' => ucfirst((string) $a['role']), 'callDisplay' => $fmt((string) $a['phone']), 'wa' => strlen($digits) === 10 ? '91' . $digits : $digits,
              'photoUrl' => '', 'branch' => '', 'role' => (string) $a['role'], 'isAgent' => false, 'country' => 'IN'];
    }
    $people[] = [
        'id'          => (int) $m['id'],
        'name'        => (string) $m['name'],
        'designation' => (string) ($m['designation'] ?? ''),
        'code'        => (string) ($m['idNo'] ?? ''),
        'role'        => (string) ($m['roleLabel'] ?? ''),
        'agent'       => !empty($m['isAgent']),
        'phone'       => (string) (($m['callDisplay'] ?? '') !== '' ? $m['callDisplay'] : ($m['waDisplay'] ?? '')),
        'wa'          => (string) ($m['wa'] ?? ''),
        'photo'       => (string) ($m['photoUrl'] ?? ''),
        'office'      => (string) ($m['branch'] ?? ''),
        'np'          => (string) ($m['country'] ?? 'IN') === 'NP',
        'kyc'         => $kycOf[(int) $m['id']] ?? 'none',
        'tpl'         => $saved[(int) $m['id']]['tpl'] ?? '',
        'edit'        => $saved[(int) $m['id']]['data'] ?? (object) [],
    ];
}
usort($people, static fn($x, $y) => strcasecmp($x['name'], $y['name']));

$title = 'भिजिटिङ कार्ड · Visiting cards';
admin_header($title, 'visiting-cards.php');
$boot = [
    'office'  => $office,
    'canKyc'  => $canKyc,
    'me'      => $me,
    'csrf'    => Security::csrfToken(),
    'company' => $company,
    'people'  => $people,
    'tpls'    => VC_TEMPLATES,
];
$ver = @filemtime(dirname(__DIR__) . '/assets/vcard/vcard.js') ?: 1;
?>
<style>
@font-face{font-family:"VC Cinzel";font-weight:400 900;font-display:swap;src:url(/assets/fonts/cinzel-latin.woff2) format("woff2")}
.vc-wrap{max-width:1180px;margin:0 auto}
.vc-head{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin:0 0 12px}
.vc-head h1{margin:0;font-size:1.35rem}
.vc-sub{color:#475569;font-size:14px;margin:4px 0 0}
.vc-search{min-height:46px;padding:0 14px;border:1px solid #cbd5e1;border-radius:12px;font-size:16px;min-width:240px;flex:1;max-width:360px}
.vc-table{width:100%;border-collapse:separate;border-spacing:0;background:#fff;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden}
.vc-table th{background:#0f2557;color:#fff;text-align:left;font-size:13px;padding:10px 12px;font-weight:600}
.vc-table td{padding:8px 12px;border-top:1px solid #eef2f7;font-size:14px;vertical-align:middle}
.vc-table tr:hover td{background:#f8fafc}
.vc-ph{width:44px;height:44px;border-radius:50%;object-fit:cover;background:#e2e8f0;display:inline-flex;align-items:center;justify-content:center;font-weight:700;color:#0f2557}
.vc-nm{font-weight:600;color:#0f172a}.vc-rl{font-size:12px;color:#64748b}
.vc-code{white-space:nowrap;font-family:ui-monospace,Consolas,monospace;font-size:13px;background:#fff4e6;color:#9a3412;border-radius:6px;padding:2px 6px}
.vc-btn{display:inline-flex;align-items:center;gap:6px;min-height:40px;padding:0 14px;border-radius:10px;border:0;cursor:pointer;font-weight:600;font-size:14px;text-decoration:none}
.vc-b1{background:#0f2557;color:#fff}.vc-b2{background:#ea580c;color:#fff}.vc-b3{background:#eef2f7;color:#0f172a}.vc-b4{background:#15803d;color:#fff}
.vc-btn:disabled{opacity:.55;cursor:wait}
.vc-b5{background:#16a34a;color:#fff;min-height:48px;font-size:15px;padding:0 16px}.vc-b6{background:#fff;color:#0f2557;border:2px solid #0f2557}
.vc-kyc{display:inline-flex;align-items:center;gap:4px;white-space:nowrap;border-radius:99px;padding:4px 10px;font-size:13px;font-weight:700}
.vc-k-ok{background:#dcfce7;color:#166534}.vc-k-wait{background:#fef3c7;color:#92400e}.vc-k-no{background:#fee2e2;color:#991b1b}.vc-k-none{background:#f1f5f9;color:#475569}
.vc-filt{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}
.vc-fb{min-height:44px;padding:0 14px;border-radius:99px;border:2px solid #cbd5e1;background:#fff;color:#0f172a;font-size:14px;font-weight:600;cursor:pointer}
.vc-fb.on{border-color:#ea580c;background:#fff7ed;color:#9a3412}.vc-fb b{margin-left:4px}
.vc-ready{display:none;margin:0 0 12px;padding:12px 14px;border-radius:12px;background:#dcfce7;color:#14532d;font-size:16px;font-weight:700}
.vc-ready.on{display:block}
@keyframes vcPulse{0%{box-shadow:0 0 0 0 rgba(234,88,12,.6)}100%{box-shadow:0 0 0 14px rgba(234,88,12,0)}}
.vc-pulse{animation:vcPulse 1.2s ease-out 4}
.vc-thumb{width:120px;height:auto;border-radius:6px;box-shadow:0 1px 4px rgba(15,23,42,.18);display:block;cursor:pointer}
.vc-ed{display:none;background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:16px;margin:0 0 16px;box-shadow:0 6px 24px rgba(15,23,42,.08)}
.vc-ed.on{display:block}
.vc-ed-top{display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between;margin-bottom:10px}
.vc-ed-top h2{margin:0;font-size:1.15rem}
.vc-grid{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);gap:16px}
@media (max-width:900px){.vc-grid{grid-template-columns:1fr}}
.vc-faces canvas{width:100%;height:auto;border-radius:10px;box-shadow:0 4px 18px rgba(15,23,42,.18);display:block;margin:0 0 12px;background:#fff}
.vc-tpls{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:8px;margin:0 0 12px}
@media (max-width:600px){.vc-tpls{grid-template-columns:repeat(2,minmax(0,1fr))}}
.vc-tpl{border:2px solid transparent;border-radius:10px;padding:3px;background:#f1f5f9;cursor:pointer;text-align:center;font-size:12px;color:#334155}
.vc-tpl canvas{width:100%;height:auto;border-radius:6px;display:block}
.vc-tpl.on{border-color:#ea580c;background:#fff7ed;font-weight:700}
.vc-f label{display:block;font-size:13px;color:#334155;margin:8px 0 3px;font-weight:600}
.vc-f input[type=text],.vc-f input[type=tel]{width:100%;min-height:44px;padding:0 12px;border:1px solid #cbd5e1;border-radius:10px;font-size:15px;box-sizing:border-box}
.vc-f input:disabled{background:#f1f5f9;color:#64748b}
.vc-row{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}
.vc-msg{font-size:14px;margin-top:8px;min-height:20px}
.vc-chk{display:flex;align-items:center;gap:8px;margin-top:10px;font-size:14px}
.vc-chk input{width:20px;height:20px}
@media (max-width:700px){.vc-hide-sm{display:none}.vc-table td,.vc-table th{padding:8px}}
</style>
<div class="vc-wrap">
  <div class="vc-head">
    <div>
      <h1>🪪 भिजिटिङ कार्ड · Visiting cards</h1>
      <p class="vc-sub">✅ KYC Approve थिच्नासाथ कार्ड तयार (फोटो + नाम + नम्बर) · ११ डिजाइन · अगाडि: फोटो, नाम, कोड, WhatsApp QR · पछाडि: S Hari अफिस नम्बर + ४ बसका नम्बर · एक क्लिकमा PNG</p>
    </div>
    <?php if ($office): ?><input type="search" class="vc-search" id="vcQ" placeholder="नाम / कोड / फोन खोज्नुहोस् · Search" autocomplete="off"><?php endif; ?>
  </div>
  <?php if ($office): ?>
  <div class="vc-filt" id="vcFilt" role="group" aria-label="Filter">
    <button type="button" class="vc-fb on" data-f="">सबै · All <b id="vcN0"></b></button>
    <button type="button" class="vc-fb" data-f="kyc">⏳ KYC बाँकी · Pending <b id="vcN1"></b></button>
    <button type="button" class="vc-fb" data-f="nophoto">📷 फोटो छैन · No photo <b id="vcN2"></b></button>
    <button type="button" class="vc-fb" data-f="ok">✅ KYC भएको · Verified <b id="vcN3"></b></button>
  </div>
  <?php endif; ?>
  <input type="file" id="vcPhotoIn" accept="image/jpeg,image/png,image/webp" capture="user" hidden>

  <section class="vc-ed" id="vcEd" aria-live="polite">
    <div class="vc-ed-top">
      <h2 id="vcEdName">—</h2>
      <button type="button" class="vc-btn vc-b3" id="vcClose">✕ बन्द · Close</button>
    </div>
    <div class="vc-ready" id="vcReady" role="status">✅ KYC Approve भयो — कार्ड तयार छ! तल ⬇ PNG थिच्नुहोस् · KYC approved — the card is ready, press ⬇ PNG.</div>
    <div class="vc-grid">
      <div>
        <div class="vc-tpls" id="vcTpls"></div>
        <div class="vc-faces">
          <canvas id="vcFront" width="1050" height="600" aria-label="Front side"></canvas>
          <canvas id="vcBack" width="1050" height="600" aria-label="Back side"></canvas>
        </div>
      </div>
      <div class="vc-f">
        <label for="vf_name">नाम · Name</label><input type="text" id="vf_name" maxlength="80">
        <label for="vf_designation">पद · Designation</label><input type="text" id="vf_designation" maxlength="80">
        <label for="vf_code">कोड · Agent / staff code</label><input type="text" id="vf_code" maxlength="30">
        <label for="vf_phone">मोबाइल · Mobile (card)</label><input type="tel" id="vf_phone" maxlength="30">
        <label for="vf_wa">WhatsApp QR नम्बर (देश कोड सहित) · WhatsApp with country code</label><input type="tel" id="vf_wa" maxlength="20" placeholder="919712901507">
        <label for="vf_office">अफिस / काउन्टर · Office / counter</label><input type="text" id="vf_office" maxlength="90">
        <label for="vf_web">वेबसाइट · Website</label><input type="text" id="vf_web" maxlength="60">
        <label for="vf_tagline">ट्याग लाइन · Tag line</label><input type="text" id="vf_tagline" maxlength="70">
        <label for="vf_zoom">फोटो ठूलो/सानो · Photo zoom</label><input type="range" id="vf_zoom" min="1" max="2.5" step="0.05" value="1" style="width:100%">
        <label class="vc-chk"><input type="checkbox" id="vf_buses" checked> पछाडि ४ बसका नम्बर देखाउनुहोस् · Show the 4 bus numbers on the back</label>
        <div class="vc-row">
          <button type="button" class="vc-btn vc-b4" id="vcSave">💾 सेभ · Save</button>
          <button type="button" class="vc-btn vc-b2" id="vcDlBoth">⬇ PNG (दुवै तर्फ · both)</button>
          <button type="button" class="vc-btn vc-b1" id="vcDlFront">⬇ अगाडि · Front</button>
          <button type="button" class="vc-btn vc-b1" id="vcDlBack">⬇ पछाडि · Back</button>
          <button type="button" class="vc-btn vc-b3" id="vcReset">↺ सुरुकै · Reset</button>
        </div>
        <div class="vc-msg" id="vcMsg" role="status"></div>
      </div>
    </div>
  </section>

  <table class="vc-table" id="vcTable">
    <thead><tr>
      <th>व्यक्ति · Person</th><th class="vc-hide-sm">कोड · Code</th><th class="vc-hide-sm">मोबाइल · Mobile</th>
      <th>KYC</th><th>कार्ड · Card</th><th>काम · Action</th>
    </tr></thead>
    <tbody id="vcBody"></tbody>
  </table>
  <p class="vc-sub" style="margin-top:10px">PNG = 1050×600 (3.5×2 inch, 300 dpi) — प्रेसमा सिधै छाप्न मिल्छ · ready for the printing press. धेरै जनाको A4 पाना: <a href="/admin/card-print.php">कार्ड प्रिन्ट · Card print</a></p>
</div>
<script>window.SHG_VC = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="/assets/vcard/vcard.js?v=<?= (int) $ver ?>" defer></script>
<?php
admin_footer();
