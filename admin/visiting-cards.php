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

const VC_TEMPLATES = ['simple', 'himalaya', 'sky', 'pearl', 'mint', 'peach', 'lavender', 'champagne', 'minimal', 'corporate', 'ribbon',
                      'royal', 'sunrise', 'gold', 'emerald', 'nepal', 'night'];   // vc2: 6 new LIGHT designs, light ones first
const VC_FIELDS    = ['name' => 80, 'designation' => 80, 'code' => 30, 'phone' => 30, 'wa' => 20, 'office' => 90, 'web' => 60, 'tagline' => 70];
const VC_HIDE      = ['office', 'code', 'desig'];   // vc5: the WhatsApp number + its QR are on every card - never hidden
const VC_OFFICES   = 6;   // vc5: six office lines on the back, the CEO's number one of them

$office = AgentPro::available() && AgentPro::officeAllowed($admin)
    && (Auth::can('staff.manage') || Auth::can('commissions.view'));
/* kyc1: approving KYC is the same right as on the agent's 360 page (admin/agent-360.php $canManage) */
$canKyc = $office && Auth::can('staff.manage') && (string) ($admin['role'] ?? '') !== 'viewer' && AgentWallet::kycAvailable();
/* vc2: changing the back side for EVERY card (Settings vc_back) = the same right */
$canCo  = $office && Auth::can('staff.manage') && (string) ($admin['role'] ?? '') !== 'viewer';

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

/**
 * vc2 (owner 4 Dec 2026: "ramro sita edit garna milos, color change, photo edit, sabai"):
 * the look of one card - two colours, photo position / rotate / light, name font + size, show/hide lines.
 * Only valid values survive; defaults are left out so the row stays small.
 */
$vcLook = static function (array $in): array {
    $o = [];
    foreach (['c1', 'c2'] as $k) {
        if (isset($in[$k]) && is_string($in[$k]) && preg_match('/^#[0-9a-fA-F]{6}$/', $in[$k])) {
            $o[$k] = strtolower($in[$k]);
        }
    }
    $num = static function (string $k, float $lo, float $hi, float $def) use ($in, &$o): void {
        if (isset($in[$k]) && is_numeric($in[$k])) {
            $v = round(max($lo, min($hi, (float) $in[$k])), 2);
            if (abs($v - $def) > 0.001) {
                $o[$k] = $v;
            }
        }
    };
    $num('px', -1.0, 1.0, 0.0);
    $num('py', -1.0, 1.0, 0.0);
    $num('br', 0.5, 1.6, 1.0);
    $num('ct', 0.5, 1.6, 1.0);
    $num('sat', 0.0, 1.6, 1.0);
    $num('ns', 0.75, 1.3, 1.0);
    if (isset($in['rot']) && in_array((int) $in['rot'], [90, 180, 270], true)) {
        $o['rot'] = (int) $in['rot'];
    }
    if (isset($in['nf']) && in_array($in['nf'], ['sans', 'serif'], true)) {
        $o['nf'] = $in['nf'];
    }
    if (isset($in['pt']) && in_array($in['pt'], ['dhaka', 'dots', 'lines', 'waves', 'hills'], true)) {   // vc4 patterns
        $o['pt'] = $in['pt'];
    }
    if (isset($in['hide']) && is_array($in['hide'])) {
        $h = array_values(array_intersect(VC_HIDE, array_map('strval', $in['hide'])));
        if ($h !== []) {
            $o['hide'] = $h;
        }
    }
    return $o;
};
/** vc2/vc5: the back side lines - up to 6 offices (CEO included), 4 buses, the legal line, address, e-mail. */
$vcBack = static function (array $in): array {
    $o = [];
    $cut = static fn($v, int $max): string => is_string($v) || is_numeric($v) ? trim(Security::clean((string) $v, $max)) : '';
    if (isset($in['offs']) && is_array($in['offs'])) {
        $o['offs'] = [];
        foreach (array_slice($in['offs'], 0, VC_OFFICES) as $r) {
            $l = $cut($r['label'] ?? '', 40);
            $p = $cut($r['phone'] ?? '', 30);
            if ($l !== '' || $p !== '') {
                $o['offs'][] = ['label' => $l, 'phone' => $p];
            }
        }
    }
    if (isset($in['bus']) && is_array($in['bus'])) {
        $o['bus'] = [];
        foreach (array_slice($in['bus'], 0, 4) as $r) {
            $c = $cut($r['code'] ?? '', 12);
            $n = $cut($r['name'] ?? '', 40);
            $p = $cut($r['phone'] ?? '', 30);
            if ($c !== '' || $n !== '' || $p !== '') {
                $o['bus'][] = ['code' => $c, 'name' => $n, 'phone' => $p];
            }
        }
    }
    foreach (['legal' => 120, 'addr' => 160, 'email' => 80] as $k => $max) {
        if (isset($in[$k])) {
            $v = $cut($in[$k], $max);
            if ($v !== '') {
                $o[$k] = $v;
            }
        }
    }
    return $o;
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

    /* ---- vc2: one back side for every card (Settings vc_back) ---- */
    if ($act === 'company') {
        if (!$canCo) {
            $json(['ok' => false, 'error' => 'अनुमति छैन · Not allowed'], 403);
        }
        $in = json_decode((string) ($_POST['data'] ?? '{}'), true);
        $bk = $vcBack(is_array($in) ? $in : []);
        try {
            Settings::set('vc_back', $bk, 'json', 'company');
        } catch (Throwable $ex) {
            $json(['ok' => false, 'error' => $ex->getMessage()], 500);
        }
        Logger::info('visiting card back side saved for everyone', ['by' => $me, 'keys' => array_keys($bk)], 'agent');
        $json(['ok' => true, 'back' => (object) $bk]);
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
        /* vc2: colours, photo edit, name style, show/hide - anyone who may save this card */
        $data += $vcLook($in);
        /* vc2: the back side (offices, buses, address) - office only; the back carries S Hari's own numbers */
        if ($office) {
            $data += $vcBack($in);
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
/* vc2 (owner 4 Dec 2026): "Mehsana, Ahmedabad, Surat, Baroda, Rajkot ani CEO ko number + NPJ ko 844 wala euta"
   - the city counters come from Settings company_counters ("Mehsana +91 … · Ahmedabad +91 …"), then the CEO
   (ceo_whatsapp). vc5: the Nepalgunj line was dropped - six lines, see below. */
foreach (preg_split('/\s*[·|\n]\s*/u', Settings::getString('company_counters', '')) ?: [] as $part) {
    if (preg_match('/^(.*?)\s*(\+?\d[\d\s\-]{7,}\d)$/u', trim($part), $mm)) {
        $city = trim($mm[1]);
        $addLine(strcasecmp($city, 'Mehsana') === 0 ? 'Mehsana (Head office)' : $city, $mm[2]);
    }
}
if ($offices === []) {
    $addLine('Head office', (string) ($co['phone'] ?? ''));
    $addLine('India 24×7', (string) ($co['phone247'] ?? ''));
}
/* vc5 (owner 4 Dec 2026, late): every card's back = EXACTLY the five city offices (Mehsana head office,
   Ahmedabad, Surat, Baroda, Rajkot - Settings company_counters, the same line the website shows) + the CEO.
   Six lines; the CEO is always one of them. The Nepalgunj line is no longer on the card. */
$offices = array_slice($offices, 0, VC_OFFICES - 1);
$ceoNo = preg_replace('/\D/', '', Settings::getString('ceo_whatsapp', '')) ?? '';
if (strlen($ceoNo) >= 10) {
    $ceoName = implode(' ', array_slice(preg_split('/\s+/', trim(Settings::getString('company_ceo', ''))) ?: [], 0, 2));
    $addLine(trim('CEO · ' . $ceoName, ' ·'), '+' . (strlen($ceoNo) === 10 ? '91' . $ceoNo : $ceoNo));
}
$offices = array_slice($offices, 0, VC_OFFICES);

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
// 5 Dec 2026 (sig1): the director's signature on every card back (data: URI, staff page only)
require_once dirname(__DIR__) . '/includes/cosign.php';
$company['sign']     = CoSign::dataUri();
$company['signName'] = CoSign::name() !== '' ? CoSign::name() . ' · ' . CoSign::title() : '';
/* vc2: the office's own back side (saved with "सबैको कार्डमा") wins over the numbers worked out above */
$company['auto'] = ['offices' => $offices, 'buses' => $buses, 'legal' => $company['legal'], 'address' => $company['address'], 'email' => $company['email']];
$vb = Settings::getArray('vc_back', []);
if (isset($vb['offs']) && is_array($vb['offs'])) {
    $company['offices'] = array_values($vb['offs']);
}
if (isset($vb['bus']) && is_array($vb['bus'])) {
    $company['buses'] = array_values($vb['bus']);
}
foreach (['legal' => 'legal', 'addr' => 'address', 'email' => 'email'] as $k => $ck) {
    if (isset($vb[$k]) && is_string($vb[$k]) && $vb[$k] !== '') {
        $company[$ck] = $vb[$k];
    }
}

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
    'canCo'   => $canCo,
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
.vc-faces{perspective:1100px}
.vc-faces canvas{width:100%;height:auto;border-radius:12px;box-shadow:0 6px 22px rgba(15,23,42,.2),0 1px 3px rgba(15,23,42,.12);display:block;margin:0 0 16px;background:#fff;transition:transform .4s cubic-bezier(.2,.7,.2,1),box-shadow .4s}
.vc-faces canvas:hover{transform:rotateX(4deg) rotateY(-5deg) translateY(-4px);box-shadow:0 22px 44px rgba(15,23,42,.3),0 2px 6px rgba(15,23,42,.15)}
@media (prefers-reduced-motion:reduce){.vc-faces canvas,.vc-faces canvas:hover{transition:none;transform:none}}
.vc-pats{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:6px}
.vc-pat{border:2px solid #e2e8f0;border-radius:10px;background:#fff;padding:3px 2px 4px;cursor:pointer;font-size:12px;font-weight:700;color:#0f172a;display:flex;flex-direction:column;align-items:center;line-height:1.15}
.vc-pat small{font-weight:500;font-size:10px;color:#64748b}.vc-pat canvas{width:100%;height:auto;border-radius:6px;margin-bottom:3px;box-shadow:0 0 0 1px #e2e8f0}
.vc-pat.on{border-color:#ea580c;background:#fff7ed}
@media (max-width:600px){.vc-pats{grid-template-columns:repeat(3,minmax(0,1fr))}}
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
/* vc2: tabs, colour swatches, photo sliders, back-side rows */
.vc-tabs{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px;margin:0 0 6px}
.vc-tab{min-height:52px;border:2px solid #e2e8f0;border-radius:12px;background:#f8fafc;color:#0f172a;font-weight:700;font-size:14px;cursor:pointer;display:flex;flex-direction:column;align-items:center;justify-content:center;line-height:1.2}
.vc-tab small{font-weight:500;font-size:11px;color:#64748b}
.vc-tab.on{border-color:#ea580c;background:#fff7ed;color:#9a3412}
.vc-pane{display:none}.vc-pane.on{display:block}
.vc-f select{width:100%;min-height:44px;padding:0 10px;border:1px solid #cbd5e1;border-radius:10px;font-size:15px;background:#fff}
.vc-f input[type=range]{width:100%;min-height:32px;accent-color:#ea580c}
.vc-two{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.vc-shows{display:grid;grid-template-columns:1fr 1fr;gap:0 10px}.vc-shows .vc-chk{margin-top:6px}
.vc-hint{font-size:13px;color:#475569;margin:8px 0 4px}
.vc-sw{display:flex;flex-wrap:wrap;gap:8px}
.vc-dot{width:40px;height:40px;border-radius:50%;border:3px solid #fff;box-shadow:0 0 0 1px #cbd5e1;cursor:pointer;padding:0}
.vc-dot.on{box-shadow:0 0 0 3px #0f172a}
.vc-dot-org{background:conic-gradient(#0f2557 0 50%,#ea580c 0);font-size:0}
.vc-pick{position:relative;width:40px;height:40px;border-radius:50%;overflow:hidden;box-shadow:0 0 0 1px #cbd5e1;background:conic-gradient(red,yellow,lime,cyan,blue,magenta,red)}
.vc-pick input{position:absolute;inset:-8px;width:56px;height:56px;opacity:0;cursor:pointer}
.vc-pairs{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
.vc-pair{min-height:54px;border-radius:12px;border:2px solid #e2e8f0;background:#fff;cursor:pointer;display:flex;align-items:center;gap:10px;font-size:13px;font-weight:700;color:#0f172a;padding:6px 10px;text-align:left}
.vc-pc{display:inline-flex;flex:none;width:44px;height:30px;border-radius:8px;overflow:hidden;box-shadow:0 0 0 1px #cbd5e1}
.vc-pc i{flex:1;display:block}.vc-pc i.vc-dot-org{background:conic-gradient(#0f2557 0 50%,#ea580c 0)}
.vc-pn{display:flex;flex-direction:column;line-height:1.2}.vc-pn small{font-weight:500;font-size:11px;color:#64748b}
.vc-pair.on{border-color:#ea580c;background:#fff7ed}
.vc-bkrow{display:grid;grid-template-columns:1fr 1fr;gap:6px;margin:0 0 6px}
.vc-bkrow.b3{grid-template-columns:70px 1fr 1fr}
.vc-bkrow input{min-height:40px!important;font-size:14px!important}
.vc-faces canvas#vcFront.vc-drag{cursor:grab}
.vc-actions{position:sticky;bottom:0;background:#fff;padding:8px 0;border-top:1px solid #eef2f7}
@media (max-width:600px){.vc-pairs{grid-template-columns:1fr}.vc-shows{grid-template-columns:1fr}}
</style>
<div class="vc-wrap">
  <div class="vc-head">
    <div>
      <h1>🪪 भिजिटिङ कार्ड · Visiting cards</h1>
      <p class="vc-sub">✅ KYC Approve थिच्नासाथ कार्ड तयार · १७ डिजाइन (८ उज्यालो) · 🎨 जुनसुकै रङ · 📷 फोटो सार्ने / घुमाउने / उज्यालो · अगाडि: एउटै नम्बर (WhatsApp) + ठूलो WhatsApp QR · पछाडि: वेबसाइट QR, ५ अफिस + CEO, ४ बस · HD PNG / JPG / छाप्न PDF</p>
    </div>
    <?php if ($office): ?><div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;flex:1;justify-content:flex-end">
      <input type="search" class="vc-search" id="vcQ" placeholder="नाम / कोड / फोन खोज्नुहोस् · Search" autocomplete="off">
      <button type="button" class="vc-btn vc-b2" id="vcAll" style="min-height:46px" title="देखिएका सबैको कार्ड एउटै ZIP मा · Every card on screen in one ZIP">⬇ सबैको कार्ड (ZIP) · All cards</button>
    </div><?php endif; ?>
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
      <div class="vc-f" id="vcForm">
        <div class="vc-tabs" role="tablist">
          <button type="button" class="vc-tab on" data-tab="info" role="tab" aria-selected="true">📝 विवरण<small>Details</small></button>
          <button type="button" class="vc-tab" data-tab="col" role="tab" aria-selected="false">🎨 रङ<small>Colours</small></button>
          <button type="button" class="vc-tab" data-tab="pho" role="tab" aria-selected="false">📷 फोटो<small>Photo</small></button>
          <button type="button" class="vc-tab" data-tab="bk" role="tab" aria-selected="false">🔙 पछाडि<small>Back side</small></button>
        </div>

        <div class="vc-pane on" data-pane="info">
          <label for="vf_name">नाम · Name</label><input type="text" id="vf_name" maxlength="80">
          <label for="vf_designation">पद · Designation</label><input type="text" id="vf_designation" maxlength="80">
          <label for="vf_code">कोड · Agent / staff code</label><input type="text" id="vf_code" maxlength="30">
          <label for="vf_phone">मोबाइल · Mobile (card)</label><input type="tel" id="vf_phone" maxlength="30">
          <label for="vf_wa">WhatsApp QR नम्बर (देश कोड सहित) · WhatsApp with country code</label><input type="tel" id="vf_wa" maxlength="20" placeholder="919712901507">
          <label for="vf_office">अफिस / काउन्टर · Office / counter</label><input type="text" id="vf_office" maxlength="90">
          <label for="vf_web">वेबसाइट · Website</label><input type="text" id="vf_web" maxlength="60">
          <label for="vf_tagline">ट्याग लाइन · Tag line</label><input type="text" id="vf_tagline" maxlength="70">
          <div class="vc-two">
            <div><label for="vf_nf">नामको अक्षर · Name font</label>
              <select id="vf_nf"><option value="">डिजाइन अनुसार · Design</option><option value="sans">सादा · Modern</option><option value="serif">राजसी · Classic</option></select></div>
            <div><label for="vf_ns">नाम साइज · Name size</label><input type="range" id="vf_ns" min="0.75" max="1.3" step="0.05" value="1"></div>
          </div>
          <label>अगाडि के देखाउने · Show on the front</label>
          <div class="vc-shows">
            <label class="vc-chk"><input type="checkbox" data-show="desig" checked> पद · Designation</label>
            <label class="vc-chk"><input type="checkbox" data-show="code" checked> कोड · Code</label>
            <label class="vc-chk"><input type="checkbox" data-show="office" checked> अफिस · Office</label>
          </div>
        </div>

        <div class="vc-pane" data-pane="col">
          <p class="vc-hint"><b>⭐ टप १० भिजिटिङ कार्ड रङ</b> — एक थिचाइमा · The 10 colour pairs the best cards use, one tap</p>
          <div class="vc-pairs" id="vcPairs"></div>
          <label>मुख्य रङ · Main colour</label>
          <div class="vc-sw" id="vcSw1" data-k="c1"></div>
          <label>दोस्रो रङ · Second colour (बटन, धर्का · buttons, lines)</label>
          <div class="vc-sw" id="vcSw2" data-k="c2"></div>
          <label>🧵 बुट्टा · Pattern</label>
          <div class="vc-pats" id="vcPats"></div>
          <p class="vc-hint" id="vcColNote">रङ सबै ११ डिजाइनमा माथि देखिन्छ — मन परेको छानेर सेभ गर्नुहोस् · The colours show on all designs above.</p>
        </div>

        <div class="vc-pane" data-pane="pho">
          <div class="vc-row" style="margin-top:6px">
            <button type="button" class="vc-btn vc-b6" id="vcPhotoBtn">📷 फोटो राख्ने / बदल्ने · Photo</button>
            <button type="button" class="vc-btn vc-b3" id="vcRot">⟳ घुमाउने · Rotate</button>
          </div>
          <p class="vc-hint">💻 कम्प्युटरमा: अगाडिको कार्डमा फोटो समातेर तान्नुहोस् · Drag the photo on the front card to move it.</p>
          <label for="vf_zoom">🔍 ठूलो / सानो · Zoom</label><input type="range" id="vf_zoom" min="1" max="2.5" step="0.05" value="1">
          <label for="vf_px">↔ दायाँ / बायाँ · Left / right</label><input type="range" id="vf_px" min="-1" max="1" step="0.02" value="0">
          <label for="vf_py">↕ माथि / तल · Up / down</label><input type="range" id="vf_py" min="-1" max="1" step="0.02" value="0">
          <label for="vf_br">☀ उज्यालो · Brightness</label><input type="range" id="vf_br" min="0.5" max="1.6" step="0.02" value="1">
          <label for="vf_ct">◐ कन्ट्रास्ट · Contrast</label><input type="range" id="vf_ct" min="0.5" max="1.6" step="0.02" value="1">
          <label for="vf_sat">🌈 रङ (बायाँ = कालो-सेतो) · Colour (left = black &amp; white)</label><input type="range" id="vf_sat" min="0" max="1.6" step="0.02" value="1">
          <div class="vc-row"><button type="button" class="vc-btn vc-b3" id="vcPhReset">↺ फोटो सुरुकै · Photo as it was</button></div>
        </div>

        <div class="vc-pane" data-pane="bk">
          <p class="vc-hint" id="vcBkLock" hidden>पछाडि S Hari को अफिस नम्बर हुन्छ — अफिसले मात्र बदल्छ · Only the office changes the back side.</p>
          <div id="vcBkBox">
            <label>कार्यालय नम्बर · Office numbers</label>
            <div id="vcOffs"></div>
            <label>बसहरू · Buses</label>
            <div id="vcBus"></div>
            <label for="vf_legal">कम्पनी लाइन · Company line</label><input type="text" id="vf_legal" maxlength="120">
            <label for="vf_addr">ठेगाना · Address</label><input type="text" id="vf_addr" maxlength="160">
            <label for="vf_email">इमेल · E-mail</label><input type="text" id="vf_email" maxlength="80">
            <div class="vc-row">
              <button type="button" class="vc-btn vc-b1" id="vcCoSave" hidden>🏢 यो पछाडि सबैको कार्डमा · Use for everyone</button>
              <button type="button" class="vc-btn vc-b3" id="vcBkReset">↺ पछाडि सुरुकै · Back as it was</button>
            </div>
            <p class="vc-hint">💾 सेभ = यो कार्डमा मात्र · Save = this card only. 🏢 = सबै कार्डको पछाडि · every card's back.</p>
          </div>
        </div>

        <div class="vc-row vc-actions">
          <button type="button" class="vc-btn vc-b4" id="vcSave">💾 सेभ · Save</button>
          <button type="button" class="vc-btn vc-b2" id="vcDlBoth">⬇ PNG (दुवै तर्फ · both)</button>
          <button type="button" class="vc-btn vc-b1" id="vcDlFront">⬇ अगाडि · Front</button>
          <button type="button" class="vc-btn vc-b1" id="vcDlBack">⬇ पछाडि · Back</button>
          <button type="button" class="vc-btn vc-b2" id="vcDlJpg">⬇ JPG (दुवै तर्फ · both)</button>
          <button type="button" class="vc-btn vc-b4" id="vcDlPdf">🖨 PDF (छाप्न तयार · print)</button>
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
  <p class="vc-sub" style="margin-top:10px">PNG / JPG = 2100×1200 (Full HD भन्दा ठूलो · 600 dpi) · PDF = 3.5×2 inch, पाना १ अगाडि, पाना २ पछाडि — प्रेसमा सिधै छाप्न मिल्छ · ready for the printing press. धेरै जनाको A4 पाना: <a href="/admin/card-print.php">कार्ड प्रिन्ट · Card print</a></p>
</div>
<script>window.SHG_VC = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="/assets/vcard/vcard.js?v=<?= (int) $ver ?>" defer></script>
<?php
admin_footer();
