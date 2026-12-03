<?php
/**
 * admin/agent-cards.php — 🎨 Card Studio: photo + name → ID card + visiting card.
 *
 * 1 Dec 2026 (aid1). Owner (romanised Nepali): inside agent management, ONE
 * page where the office uploads a photo and types a name, and the system makes
 * the cards by itself in five professional templates — ID card and visiting
 * card as one family; colours and backgrounds to choose; small edits by hand
 * (photo fit, role line, tag line), everything else placed automatically. One
 * side is the company (numbers, WhatsApp QR, website), the other the agent
 * (photo, code, own WhatsApp QR).
 *
 *   no ?id        → pick a member, or NAME + MOBILE + PHOTO → a new agent
 *                   (the same AgentPro quick-add chain as agent-quick.php),
 *                   the template chosen by the system (ApTpl::auto)
 *   ?id=<admin>   → the studio: template · colours · background · photo fit ·
 *                   two text lines, a live preview of all four faces, then
 *                   Save → PNG (300 dpi) / PDF / A4 print sheets / WhatsApp
 *   ?img=<side>   → the live preview picture (PNG, never cached, office only)
 *
 * The saved design (table ap_card_design, includes/agentpro-tpl.php) is what the
 * member's card draws everywhere afterwards (/me/, WhatsApp, print), until the
 * office presses "Office default".
 *
 * 3 Dec 2026 (mc1, owner: the choices were confusing): FIVE designs, one per
 * role (ApTpl::ROLE_DESIGNS) — Director / Admin, Office & counter staff, Agent,
 * Driver & crew, Nepal desk / customer care. The member's own role design is
 * ticked when nothing is saved; colours and background sit in one closed
 * "Change colours (optional)" box. An older saved template still draws (and
 * is said to be the old design, with no tile ticked).
 *
 * Needs: AgentPro::officeAllowed (superadmin, manager or staff.manage). A
 * super-admin's card only by a super-admin; nobody's own card except a super-admin's.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/agentwallet.php';
require_once INCLUDE_PATH . '/agentpro.php';
require_once INCLUDE_PATH . '/agentpro-card.php';
$admin   = admin_boot('customers.view');
$e       = static fn($v): string => Security::e((string) ($v ?? ''));
$me      = (int) ($admin['id'] ?? 0);
$allowed = AgentPro::available() && AgentPro::officeAllowed($admin);
$ready   = ApTpl::ready();
$id      = max(0, (int) ($_GET['id'] ?? 0));

$roles = [
    'agent'    => '🧑‍💼 एजेन्ट · Agent',
    'counter'  => '🏪 काउन्टर · Counter',
    'support'  => '📞 सपोर्ट · Support',
    'official' => '🗂 अफिस स्टाफ · Office staff',
];

/** A stand-in member for the "before anyone exists" preview: the typed name and number, nothing invented. */
$demo = static function (string $name, string $phone, string $cc): array {
    $name  = trim($name) !== '' ? trim($name) : 'Your Name';
    $code  = $cc === 'NP' ? '977' : '91';
    $wa    = '';
    $shown = '';
    if (strlen(preg_replace('/\D/', '', $phone) ?? '') >= 8) {
        try {
            $wa    = AgentPro::intlDigits($phone, $code);
            $shown = AgentPro::displayPhone($wa);
        } catch (Throwable $ex) {
            $wa = '';
        }
    }
    return ['id' => 0, 'name' => $name, 'contact' => '', 'isAgent' => true, 'isOrg' => false, 'idNo' => 'SHG-0000', 'photo' => '',
            'wa' => $wa, 'waDisplay' => $shown, 'callDisplay' => '', 'country' => $cc === 'NP' ? 'NP' : 'IN', 'countryCode' => $code,
            'cardToken' => '', 'cardIssued' => date('Y-m-d'), 'validUntil' => '', 'kycStatus' => 'none', 'branch' => '',
            'designation' => '', 'crewRole' => '', 'role' => 'agent', 'roleKey' => 'agent', 'theme' => 'royal',
            'company' => Settings::companyForCountry($cc === 'NP' ? 'NP' : 'IN')];
};

/* ---------------- the live preview picture ---------------- */
if (isset($_GET['img'])) {
    if (!$allowed) {
        http_response_code(403);
        exit('Not allowed.');
    }
    $side = in_array((string) $_GET['img'], ApCard::SIDES, true) ? (string) $_GET['img'] : 'id-front';
    $pm   = $id > 0 ? AgentPro::member($id) : null;
    if ($id > 0 && $pm === null) {
        http_response_code(404);
        exit('No such member.');
    }
    if ($pm === null) {
        $pm = $demo(Security::clean((string) ($_GET['name'] ?? ''), 120), Security::clean((string) ($_GET['phone'] ?? ''), 20),
            (string) ($_GET['pcc'] ?? '') === 'NP' ? 'NP' : 'IN');
    }
    $pm['_design'] = ApTpl::clean($_GET);
    session_write_close();                                  // four pictures load side by side
    try {
        $png = ApCard::png(ApCard::scene($pm, $side, ''), !empty($_GET['th']) ? 0.5 : 1.0);
    } catch (Throwable $ex) {
        Logger::warning('card studio preview failed: ' . $ex->getMessage(), ['member' => $id, 'side' => $side], 'agent');
        http_response_code(500);
        exit('Preview failed.');
    }
    header('Content-Type: image/png');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . strlen($png));
    echo $png;
    exit;
}

/* ---------------- who is on the table ---------------- */
$m = ($allowed && $id > 0) ? AgentPro::member($id) : null;
$mayEdit = false;
if ($m !== null) {
    $self        = $id === $me;
    $targetSuper = (string) ($m['role'] ?? '') === 'superadmin';
    $mayEdit     = Auth::isSuperadmin() || (!$self && !$targetSuper);
}
$flash = $_SESSION['shg_aid1_flash'] ?? null;
unset($_SESSION['shg_aid1_flash']);
$error = '';
$taken = null;
$in = [
    'name'  => Security::clean((string) ($_POST['name'] ?? ''), 120),
    'phone' => Security::clean((string) ($_POST['phone'] ?? ''), 20),
    'pcc'   => in_array((string) ($_POST['pcc'] ?? ''), ['IN', 'NP'], true) ? (string) $_POST['pcc'] : 'IN',
    'role'  => isset($roles[(string) ($_POST['role'] ?? '')]) ? (string) $_POST['role'] : 'agent',
    'tpl'   => isset(ApTpl::TEMPLATES[(string) ($_POST['tpl'] ?? '')]) ? (string) $_POST['tpl'] : '',
];

if ($allowed && Security::isPost()) {
    $act  = (string) ($_POST['action'] ?? '');
    $ajax = !empty($_POST['ajax']);
    $json = static function (bool $ok, string $msg) : never {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => $ok, 'msg' => $msg], JSON_UNESCAPED_UNICODE);
        exit;
    };
    try {
        if (!Security::verifyCsrf()) {
            throw new RuntimeException('यो पेज धेरै बेर खुला थियो — फेरि थिच्नुहोस् · Page was open too long, press again.');
        }
        if ($act === 'create') {
            if (mb_strlen(trim($in['name'])) < 2) {
                throw new RuntimeException('नाम लेख्नुहोस् · Type the name.');
            }
            if (strlen(preg_replace('/\D/', '', $in['phone']) ?? '') < 8) {
                throw new RuntimeException('मोबाइल नम्बर लेख्नुहोस् · Type the mobile number.');
            }
            $hasPhoto = isset($_FILES['photo']) && (int) ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            if ($hasPhoto) {
                // Look at the photo BEFORE the login exists: a bad file must not leave a half-made agent.
                $chk = Security::validateUpload($_FILES['photo']);
                if (!$chk['ok'] || !str_starts_with((string) ($chk['mime'] ?? ''), 'image/')) {
                    throw new RuntimeException('फोटो JPG / PNG / WEBP हुनुपर्छ · The photo must be a JPG, PNG or WEBP image'
                        . (!$chk['ok'] && !empty($chk['error']) ? ' (' . $chk['error'] . ')' : '') . '.');
                }
            }
            $country = resolvePhoneCountry('', $in['phone']) ?: $in['pcc'];   // a typed +91 / +977 wins over the chip
            $draft   = AgentPro::newDraft('', $me);
            $key     = (string) $draft['draft_key'];
            if ($in['role'] !== 'agent') {
                AgentPro::officeSetRole($key, $in['role']);
            }
            AgentPro::saveDraft($key, ['full_name' => $in['name'], 'country' => $country], true);
            AgentPro::officeVerify($key, $me, 'Card Studio quick add (name + number + photo) — details later', $in['phone'], $country, !empty($_POST['share']));
            $app = AgentPro::submit($key, true, $me, !empty($_POST['share']));
            $res = AgentPro::approve((int) $app['id'], $me, false);
            $aid = (int) $res['admin_id'];
            $note = '';
            if ($hasPhoto) {
                try {
                    AgentPro::setPhoto($aid, $_FILES['photo'], $me);
                } catch (Throwable $px) {
                    $note = ' ⚠️ फोटो बसेन, तल फेरि हाल्नुहोस् · the photo was not saved, add it again below (' . $px->getMessage() . ').';
                }
            }
            $nm = AgentPro::member($aid) ?? [];
            $design = ApTpl::auto($nm);
            if ($in['tpl'] !== '') {
                // a tapped role tile: that role design (Nepal's colours for a +977 member, as auto() does)
                $rk = ApTpl::roleKeyOf($in['tpl']);
                $design = $rk !== '' ? ApTpl::roleDesign($rk, $nm) : ApTpl::clean(['tpl' => $in['tpl']]);
            }
            if ($ready) {
                ApTpl::save($aid, $design, $me);
            }
            AgentPro::warmCards($aid);
            Logger::audit('agent.quick_add', 'admin', (string) $aid, null, ['name' => $in['name'], 'role' => $in['role'], 'via' => 'card-studio'], 'Card Studio quick add by admin #' . $me);
            $_SESSION['shg_aid1_flash'] = ['ok', '✅ कार्ड तयार · Cards ready — ' . ($nm['name'] ?? $in['name']) . ' · ' . (($nm['idNo'] ?? '') ?: 'code pending')
                . ' · ' . ApTpl::label($design['tpl']) . ($in['tpl'] === '' ? ' (auto)' : '') . '.' . $note];
            Response::redirect('/admin/agent-cards.php?id=' . $aid, 303);
        }

        if ($m === null) {
            throw new RuntimeException('No such member.');
        }
        if (!$mayEdit) {
            throw new RuntimeException('यो कार्ड सुपर एडमिनले मात्र बदल्न मिल्छ · Only a super-admin may change this card.');
        }
        switch ($act) {
            case 'save':
                $d = ApTpl::save($id, $_POST, $me);
                AgentPro::warmCards($id);
                // 3 Dec 2026 (mc2): a role card keeps its own colours, so no palette name for it
                $msg = '✓ बचत भयो · Saved — ' . ApTpl::label($d['tpl']) . (ApTpl::isRole($d['tpl']) ? '' : ' · ' . ApTpl::PALETTES[$d['pal']]) . '.';
                if ($ajax) {
                    $json(true, $msg);
                }
                $_SESSION['shg_aid1_flash'] = ['ok', $msg];
                break;
            case 'reset':
                ApTpl::clear($id, $me);
                AgentPro::warmCards($id);
                $_SESSION['shg_aid1_flash'] = ['ok', ApTpl::roleAuto()
                    ? 'भूमिकाको डिजाइन · Back to the role design (' . ApTpl::label(ApTpl::auto($m)['tpl']) . ').'
                    : 'अफिसको पुरानै डिजाइन · Back to the office default design.'];
                break;
            case 'photo':
                if (empty($_FILES['photo']) || (int) ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    throw new RuntimeException('फोटो छान्नुहोस् · Choose a photo.');
                }
                AgentPro::setPhoto($id, $_FILES['photo'], $me);
                AgentPro::warmCards($id);
                $_SESSION['shg_aid1_flash'] = ['ok', '📷 फोटो फेरियो · Photo changed — every card uses it now.'];
                break;
            case 'send':
                require_once INCLUDE_PATH . '/notify.php';
                if (trim((string) ($m['phone'] ?? '')) === '') {
                    throw new RuntimeException('यो सदस्यको मोबाइल नम्बर छैन · This member has no mobile number.');
                }
                $label = ['id-front' => 'ID card · front', 'id-back' => 'ID card · back', 'vc-front' => 'Visiting card · front', 'vc-back' => 'Visiting card · back'];
                $okN = 0;
                foreach (ApCard::SIDES as $i => $side) {
                    $text = $i === 0 ? '🪪 ' . $m['name'] . ' · ' . ($m['idNo'] ?: '') . "\n" . $label[$side] . "\n" . appUrl('me/') : $label[$side];
                    $ok = Notify::whatsapp((string) $m['phone'], $text, ApCard::signedUrl($id, $side, 86400 * 3), (string) ($m['countryCode'] ?? '') === '977' ? 'NP' : 'IN');
                    if ($ok !== false) {
                        $okN++;
                    }
                }
                Logger::audit('agentpro.cards_sent', 'admin', (string) $id, null, ['sides' => ApCard::SIDES, 'sent' => $okN, 'via' => 'card-studio'], 'Cards sent on WhatsApp by admin #' . $me);
                $_SESSION['shg_aid1_flash'] = $okN === count(ApCard::SIDES)
                    ? ['ok', 'WhatsApp मा पठाइयो · Sent on WhatsApp (' . $okN . ' pictures).']
                    : ['bad', 'WhatsApp ले ' . $okN . ' / ' . count(ApCard::SIDES) . ' मात्र पठायो · see Message Log.'];
                break;
            default:
                throw new RuntimeException('Unknown action.');
        }
        Response::redirect('/admin/agent-cards.php?id=' . $id, 303);
    } catch (ApPhoneTaken $ex) {
        $taken = $ex;
        $error = $ex->getMessage();
    } catch (Throwable $ex) {
        if ($ajax) {
            $json(false, $ex->getMessage());
        }
        $error = $ex->getMessage();
    }
}

/* ---------------- the page ---------------- */
$saved  = $m !== null ? ApTpl::designFor($id) : null;
$auto   = $m !== null ? ApTpl::auto($m) : ApTpl::clean([]);
$design = $saved ?? $auto;
$jsFlags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$swatch = static fn(string $k): string => 'linear-gradient(135deg,' . ApTpl::pal($k)['dark'] . ' 0 55%,' . ApTpl::pal($k)['accent'] . ' 55% 100%)';
/* 3 Dec 2026 (mc1): the five role tiles — each role design as this member would get it (Nepal's colours for +977) */
$roleTiles = [];
foreach (ApTpl::ROLE_DESIGNS as $rk => $rd) {
    $roleTiles[$rk] = ApTpl::roleDesign($rk, $m ?? []);
}
$myRole    = $m !== null ? ApTpl::roleGroup($m) : '';
$oldDesign = ApTpl::roleKeyOf($design['tpl']) === '';          // a saved template that is none of the five
$tileNames = [];
foreach (ApTpl::ROLE_DESIGNS as $rd) {
    $tileNames[$rd['tpl']] = $rd['ne'] . ' · ' . $rd['en'];
}

admin_header('Card Studio', 'agent-cards');
?>
<style>
.cs-wrap{max-width:1180px}
.cs-lead{color:var(--mut);margin:-4px 0 16px;font-size:14px;line-height:1.5}
.cs-grid{display:grid;grid-template-columns:minmax(300px,380px) 1fr;gap:20px;align-items:start}
.cs-box{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:16px 18px;margin-bottom:16px}
.cs-box h2{margin:0 0 12px;font-size:15px;display:flex;gap:8px;align-items:center}
.cs-step{display:inline-grid;place-items:center;width:26px;height:26px;border-radius:50%;background:var(--navy);color:#fff;font-size:14px;font-weight:800;flex:none}
.cs-f{display:block;margin:0 0 12px}
.cs-f>span{display:block;font-size:14px;font-weight:700;color:var(--mut);margin-bottom:5px}
.cs-f input[type=text],.cs-f input[type=tel],.cs-f input[type=search],.cs-f select{width:100%;min-height:44px;padding:9px 12px;border:1px solid var(--line);border-radius:10px;font:inherit;background:var(--card);color:var(--ink)}
.cs-f input[type=file]{width:100%;font:inherit;padding:10px;border:1px dashed #b9c3d6;border-radius:10px;background:var(--head)}
.cs-row{display:flex;gap:8px;flex-wrap:wrap}
.cs-chip{position:relative;display:inline-flex}
.cs-chip input{position:absolute;opacity:0;inset:0;margin:0;cursor:pointer}
.cs-chip span{display:inline-flex;align-items:center;gap:7px;min-height:40px;padding:7px 12px;border:1.5px solid var(--line);border-radius:10px;font-size:14px;font-weight:700;background:var(--card);color:var(--ink)}
.cs-chip input:checked+span{border-color:var(--blue);box-shadow:0 0 0 3px rgba(46,95,168,.16)}
.cs-chip input:focus-visible+span{outline:2px solid var(--orange);outline-offset:2px}
.cs-sw{width:22px;height:22px;border-radius:6px;border:1px solid rgba(0,0,0,.14);flex:none}
.cs-tpls{display:grid;grid-template-columns:repeat(5,1fr);gap:10px}
.cs-tpl i{display:block;font-style:normal;font-size:14px;font-weight:700;color:var(--blue)}
.cs-more{margin-top:14px;border-top:1px solid var(--line)}
.cs-more>summary{cursor:pointer;font-size:14px;font-weight:700;padding:12px 4px;min-height:44px;box-sizing:border-box}
.cs-more>summary:focus-visible{outline:2px solid var(--orange);outline-offset:2px}
.cs-more h3{margin:8px 0;font-size:14px;color:var(--mut)}
.cs-old{font-size:14px;font-weight:700;color:#b45309;background:#fff7ed;border:1px solid #fed7aa;border-radius:10px;padding:8px 10px;margin:0 0 10px}
.cs-tpl{position:relative;display:block;text-align:center}
.cs-tpl input{position:absolute;opacity:0;inset:0;margin:0;cursor:pointer;z-index:1}
.cs-tpl img{display:block;width:100%;aspect-ratio:540/856;border-radius:9px;border:2px solid var(--line);background:#e9edf5}
.cs-tpl input:checked~img{border-color:var(--orange);box-shadow:0 0 0 3px rgba(240,124,31,.25)}
.cs-tpl input:focus-visible~img{outline:2px solid var(--blue);outline-offset:2px}
.cs-tpl b{display:block;font-size:14px;margin-top:5px;line-height:1.25}
.cs-tpl small{display:block;font-size:14px;color:var(--mut)}
.cs-range{display:grid;grid-template-columns:96px 1fr;gap:10px;align-items:center;margin-bottom:8px;font-size:14px;font-weight:700;color:var(--mut)}
.cs-range input{width:100%;min-height:32px}
.cs-prev{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;align-items:start}
.cs-prev>.cs-face{max-width:300px;width:100%;justify-self:center}
.cs-face{margin:0}
.cs-face img{display:block;width:100%;border-radius:12px;box-shadow:0 6px 22px rgba(18,38,78,.16);background:#e9edf5;transition:opacity .15s}
.cs-face img.busy{opacity:.45}
.cs-face figcaption{font-size:14px;font-weight:700;color:var(--mut);margin:7px 2px 0;display:flex;justify-content:space-between;gap:8px;align-items:center}
.cs-vc{grid-column:1/-1;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}
.cs-acts{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.cs-acts .btn{min-height:42px;display:inline-flex;align-items:center}
.cs-state{font-size:14px;font-weight:700;color:var(--mut)}
.cs-state.dirty{color:#b45309}
.cs-who{display:flex;gap:12px;align-items:center}
.cs-who img,.cs-who .cs-ini{width:56px;height:56px;border-radius:50%;object-fit:cover;background:var(--hover);display:grid;place-items:center;font-weight:800;color:var(--navy);flex:none}
.cs-who b{display:block;font-size:16px}
.cs-who small{color:var(--mut)}
.cs-list{list-style:none;margin:8px 0 0;padding:0;max-height:320px;overflow:auto}
.cs-list a{display:flex;gap:10px;align-items:center;padding:9px 10px;border-radius:10px;text-decoration:none;color:var(--ink);min-height:44px}
.cs-list a:hover,.cs-list a:focus-visible{background:var(--hover)}
.cs-list small{color:var(--mut);margin-left:auto;white-space:nowrap}
.cs-hint{font-size:14px;color:var(--mut);margin:6px 0 0;line-height:1.45}
/* 3 Dec 2026 (mc2): no staff text under 14px (owner rule); hidden really hides a block label */
.cs-wrap small{font-size:14px}
.cs-f[hidden],#csColours[hidden],#csFixed[hidden]{display:none}
@media (max-width:900px){.cs-grid{grid-template-columns:1fr}.cs-tpls{grid-template-columns:repeat(3,1fr)}}
@media (max-width:560px){.cs-vc{grid-template-columns:1fr}}
@media (prefers-reduced-motion:reduce){.cs-face img{transition:none}}
</style>
<div class="cs-wrap">
<p class="cs-lead">फोटो र नाम हाल्नुहोस् — ID कार्ड र भिजिटिङ कार्ड भूमिका अनुसार ५ डिजाइनमा आफैं बन्छ। · Add a photo and a name: the ID card and the visiting card are made for you, in five designs, one per role.</p>

<?php if ($flash !== null): ?><div class="flash <?= $e($flash[0]) ?>"><?= $e($flash[1]) ?></div><?php endif; ?>
<?php if ($error !== ''): ?>
  <div class="flash bad"><?= $e($error) ?>
    <?php if ($taken !== null): foreach ($taken->owners as $o): ?>
      <a class="btn sm ghost" href="/admin/agent-cards.php?id=<?= (int) ($o['id'] ?? 0) ?>">🎨 <?= $e($o['full_name'] ?? ('#' . (int) ($o['id'] ?? 0))) ?> को कार्ड खोल्नुहोस् · open this card</a>
    <?php endforeach; endif; ?>
  </div>
<?php endif; ?>

<?php if (!$allowed): ?>
  <div class="flash bad">यो अफिसको पेज हो · This is an office page (super-admin, manager or staff manager).</div>
<?php elseif (!$ready): ?>
  <div class="flash bad">Run <code>database/upgrade-2026-12-01-aid1-card-design.sql</code> first — the studio keeps each member's design in that table.</div>
<?php elseif ($m === null): ?>
  <?php
    if ($id > 0) { echo '<div class="flash bad">यो सदस्य भेटिएन · No such member.</div>'; }
    $roster = [];
    try {
        foreach (AgentPro::roster() as $r) {
            if (empty($r['active'])) { continue; }
            $roster[] = ['id' => (int) $r['id'], 'n' => (string) $r['name'], 'c' => (string) ($r['idNo'] ?? ''), 'r' => (string) ($r['roleLabel'] ?? ''),
                         'p' => (string) ($r['phone'] ?? ''), 'ph' => !empty($r['photoUrl'])];
        }
    } catch (Throwable $rx) {
        $roster = [];
    }
  ?>
  <div class="cs-grid">
    <div>
      <form class="cs-box" method="post" enctype="multipart/form-data" id="csNew" autocomplete="off">
        <h2><span class="cs-step">1</span> नयाँ एजेन्ट · New agent</h2>
        <?= Security::csrfField() ?>
        <input type="hidden" name="action" value="create">
        <label class="cs-f"><span>पूरा नाम · Full name</span>
          <input type="text" name="name" value="<?= $e($in['name']) ?>" maxlength="120" required autocapitalize="words"></label>
        <label class="cs-f"><span>मोबाइल (WhatsApp) · Mobile</span>
          <input type="tel" name="phone" value="<?= $e($in['phone']) ?>" maxlength="20" required inputmode="tel"></label>
        <div class="cs-f"><span>देश · Country of the number</span>
          <div class="cs-row">
            <label class="cs-chip"><input type="radio" name="pcc" value="IN" <?= $in['pcc'] !== 'NP' ? 'checked' : '' ?>><span>🇮🇳 +91</span></label>
            <label class="cs-chip"><input type="radio" name="pcc" value="NP" <?= $in['pcc'] === 'NP' ? 'checked' : '' ?>><span>🇳🇵 +977</span></label>
          </div></div>
        <label class="cs-f"><span>काम · Role</span>
          <select name="role"><?php foreach ($roles as $rk => $rl): ?><option value="<?= $e($rk) ?>" <?= $in['role'] === $rk ? 'selected' : '' ?>><?= $e($rl) ?></option><?php endforeach; ?></select></label>
        <label class="cs-f"><span>फोटो · Photo (JPG / PNG / WEBP)</span>
          <input type="file" name="photo" accept="image/jpeg,image/png,image/webp"></label>
        <?php if ($taken !== null && $taken->canShare): ?>
          <label class="cs-chip" style="margin-bottom:12px"><input type="checkbox" name="share" value="1"><span>यही नम्बरमा अर्को ID थप्ने · Add another ID on this number</span></label>
        <?php endif; ?>
        <input type="hidden" name="tpl" value="<?= $e($in['tpl']) ?>">
        <div class="cs-acts"><button class="btn ok" type="submit">🎨 कार्ड बनाउनुहोस् · Make the cards</button></div>
        <p class="cs-hint">लगइन र एजेन्ट कोड तुरुन्तै बन्छ; बाँकी विवरण पछि थप्न मिल्छ। · The login and the agent code are issued at once; other details can be added later. Design: <b id="csPickName">auto</b>.</p>
      </form>

      <div class="cs-box">
        <h2><span class="cs-step">2</span> वा पुरानो सदस्य · Or an existing member</h2>
        <label class="cs-f"><span>नाम, कोड वा नम्बर · Name, code or number</span>
          <input type="search" id="csFind" placeholder="SHG-0027 …" autocomplete="off"></label>
        <ul class="cs-list" id="csList" aria-live="polite"></ul>
      </div>
    </div>

    <div class="cs-box">
      <h2>५ डिजाइन · Five designs <small style="font-weight:600;color:var(--mut)">— एउटा भूमिका, एउटा डिजाइन; नाम लेख्दै जाँदा यहाँ देखिन्छ · one per role, your name shows here as you type</small></h2>
      <div class="cs-tpls" id="csDemo">
        <?php foreach (ApTpl::ROLE_DESIGNS as $rk => $rd): $td = $roleTiles[$rk]; ?>
          <label class="cs-tpl"><input type="radio" name="demoTpl" value="<?= $e($td['tpl']) ?>" form="csNone">
            <img data-tpl="<?= $e($td['tpl']) ?>" data-pal="<?= $e($td['pal']) ?>" data-bg="<?= $e($td['bg']) ?>" alt="<?= $e($rd['ne'] . ' · ' . $rd['en']) ?>" width="270" height="428" loading="lazy"
                 src="/admin/agent-cards.php?<?= $e(http_build_query(['img' => 'id-front', 'th' => 1, 'tpl' => $td['tpl'], 'pal' => $in['pcc'] === 'NP' ? 'nepal' : $td['pal'], 'bg' => $td['bg'], 'name' => $in['name']])) ?>">
            <b><?= $e($rd['ne']) ?></b><small><?= $e($rd['en']) ?></small></label>
        <?php endforeach; ?>
      </div>
      <p class="cs-hint">एउटा छान्नुभयो भने त्यही बन्छ; नछाने सिस्टमले भूमिका हेरेर आफैं छान्छ। · Tap one to use it; leave them and the system picks the design of the member's role. Photo fit (and colours, if you want) come on the next screen.</p>
    </div>
  </div>
  <script>
  (function () {
    var all = <?= json_encode($roster, $jsFlags) ?>;
    var names = <?= json_encode($tileNames, $jsFlags) ?>;
    var find = document.getElementById('csFind'), list = document.getElementById('csList');
    function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
    function show() {
      var q = find.value.trim().toLowerCase(), qd = q.replace(/\D/g, ''), out = [];
      for (var i = 0; i < all.length && out.length < 12; i++) {
        var r = all[i];
        if (q === '' || r.n.toLowerCase().indexOf(q) >= 0 || r.c.toLowerCase().indexOf(q) >= 0 || (qd.length >= 3 && r.p.replace(/\D/g, '').indexOf(qd) >= 0)) { out.push(r); }
      }
      list.innerHTML = out.length ? out.map(function (r) {
        return '<li><a href="/admin/agent-cards.php?id=' + r.id + '">' + (r.ph ? '📷' : '👤') + ' <b>' + esc(r.n) + '</b> <span>' + esc(r.c) + '</span><small>' + esc(r.r) + '</small></a></li>';
      }).join('') : '<li class="cs-hint">भेटिएन · Nobody found.</li>';
    }
    find.addEventListener('input', show); show();

    var form = document.getElementById('csNew'), timer = null;
    function demo() {
      var p = new URLSearchParams({ img: 'id-front', th: '1', name: form.elements.name.value, phone: form.elements.phone.value, pcc: form.elements.pcc.value });
      document.querySelectorAll('#csDemo img').forEach(function (im) {
        // a +977 member gets Nepal's colours on any of the five (as the saved card will)
        p.set('tpl', im.dataset.tpl); p.set('pal', form.elements.pcc.value === 'NP' ? 'nepal' : im.dataset.pal); p.set('bg', im.dataset.bg);
        im.src = '/admin/agent-cards.php?' + p.toString();
      });
    }
    ['name', 'phone'].forEach(function (k) { form.elements[k].addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(demo, 500); }); });
    form.querySelectorAll('input[name=pcc]').forEach(function (r) { r.addEventListener('change', demo); });
    document.querySelectorAll('#csDemo input').forEach(function (r) {
      r.addEventListener('change', function () { form.elements.tpl.value = r.value; document.getElementById('csPickName').textContent = names[r.value] || 'auto'; });
    });
  })();
  </script>
<?php else: ?>
  <?php
    $q = static fn(array $x): string => $e(http_build_query($x));
    $apiBase = '/api/agentpro-card.php?member=' . $id;
    $t = time();
    $ini = '';
    foreach (preg_split('/\s+/u', trim((string) $m['name'])) ?: [] as $part) { if ($part !== '' && mb_strlen($ini) < 2) { $ini .= mb_strtoupper(mb_substr($part, 0, 1)); } }
  ?>
  <div class="cs-grid">
    <div>
      <div class="cs-box">
        <div class="cs-who">
          <?php if ((string) ($m['photoUrl'] ?? '') !== ''): ?><img src="<?= $e($m['photoUrl']) ?>" alt="" width="56" height="56"><?php else: ?><span class="cs-ini"><?= $e($ini) ?></span><?php endif; ?>
          <div><b><?= $e($m['name']) ?></b><small><?= $e(($m['idNo'] ?? '') ?: 'code pending') ?> · <?= $e($m['roleLabel'] ?? '') ?><?= ($m['waDisplay'] ?? '') !== '' ? ' · ' . $e($m['waDisplay']) : '' ?></small></div>
        </div>
        <div class="cs-acts" style="margin-top:12px">
          <a class="btn ghost sm" href="/admin/agent-cards.php">← अर्को · Another</a>
          <a class="btn ghost sm" href="/admin/team-member.php?id=<?= $id ?>">✏️ सबै विवरण · All details</a>
        </div>
        <?php if ($mayEdit): ?>
        <form method="post" enctype="multipart/form-data" style="margin-top:12px" id="csPhoto">
          <?= Security::csrfField() ?><input type="hidden" name="action" value="photo">
          <label class="cs-f" style="margin:0"><span>📷 फोटो फेर्ने · Change the photo</span>
            <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" onchange="if(this.files.length){this.form.submit()}"></label>
        </form>
        <?php endif; ?>
      </div>

      <form class="cs-box" method="post" id="csForm">
        <?= Security::csrfField() ?><input type="hidden" name="action" value="save">
        <h2><span class="cs-step">1</span> डिजाइन · Design <small style="font-weight:600;color:var(--mut)">— भूमिका अनुसार ५ · five, one per role</small></h2>
        <?php if ($oldDesign): ?>
        <p class="cs-old" id="csOld">पुरानो डिजाइन · Old design (<?= $e(ApTpl::label($design['tpl'])) ?>) — बदल्न तलबाट एउटा छान्नुहोस् · tap one below to change it.</p>
        <?php endif; ?>
        <div class="cs-tpls" style="grid-template-columns:repeat(3,1fr)">
          <?php foreach (ApTpl::ROLE_DESIGNS as $rk => $rd): $td = $roleTiles[$rk]; ?>
            <label class="cs-tpl"><input type="radio" name="tpl" value="<?= $e($td['tpl']) ?>" data-pal="<?= $e($td['pal']) ?>" data-bg="<?= $e($td['bg']) ?>" <?= !$oldDesign && $design['tpl'] === $td['tpl'] ? 'checked' : '' ?>>
              <img alt="<?= $e($rd['ne'] . ' · ' . $rd['en']) ?>" width="270" height="428" loading="lazy"
                   src="/admin/agent-cards.php?<?= $q(['img' => 'id-front', 'th' => 1, 'id' => $id, 'tpl' => $td['tpl'], 'pal' => $td['pal'], 'bg' => $td['bg'], 'zoom' => $design['zoom'], 'fx' => $design['fx'], 'fy' => $design['fy'], 't' => $t]) ?>">
              <b><?= $e($rd['ne']) ?></b><small><?= $e($rd['en']) ?></small><?php if ($rk === $myRole): ?><i>आफ्नो भूमिका · Own role</i><?php endif; ?></label>
          <?php endforeach; ?>
        </div>
        <?php /* 3 Dec 2026 (mc2 review): the older designs stay one tap away — each with its own colours, background and tag line */ ?>
        <details class="cs-more" id="csOlder"<?= $oldDesign ? ' open' : '' ?>>
          <summary>पुराना डिजाइन (रङ छान्न मिल्ने) · Older designs (colours to choose)</summary>
          <div class="cs-tpls" style="grid-template-columns:repeat(3,1fr)">
            <?php foreach (ApTpl::TEMPLATES as $tk => $tv): if (ApTpl::isRole($tk)) { continue; } ?>
              <label class="cs-tpl"><input type="radio" name="tpl" value="<?= $e($tk) ?>" data-defpal="<?= $e($tv[2]) ?>" <?= $design['tpl'] === $tk ? 'checked' : '' ?>>
                <img alt="<?= $e($tv[1] . ' · ' . $tv[0]) ?>" width="270" height="428" loading="lazy"
                     src="/admin/agent-cards.php?<?= $q(['img' => 'id-front', 'th' => 1, 'id' => $id, 'tpl' => $tk, 'pal' => $design['tpl'] === $tk ? $design['pal'] : $tv[2], 'bg' => $design['tpl'] === $tk ? $design['bg'] : 'plain', 'zoom' => $design['zoom'], 'fx' => $design['fx'], 'fy' => $design['fy'], 't' => $t]) ?>">
                <b><?= $e($tv[1]) ?></b><small><?= $e($tv[0]) ?></small></label>
            <?php endforeach; ?>
          </div>
        </details>
        <div class="cs-acts" style="margin:12px 0 4px"><button class="btn ghost sm" type="button" id="csAuto">🪄 आफैं छान · Pick for me</button></div>

        <?php $isRoleTpl = ApTpl::isRole($design['tpl']); /* 3 Dec 2026 (mc2): the role cards keep their own colours */ ?>
        <p class="cs-hint" id="csFixed"<?= $isRoleTpl ? '' : ' hidden' ?>>भूमिका कार्डको रङ आफ्नै हुन्छ (भूमिकाको पट्टी) · Role cards keep their own colours (the role ribbon). रङ छान्न माथि «पुराना डिजाइन» खोल्नुहोस् · To choose colours, open «Older designs» above.</p>
        <div id="csColours"<?= $isRoleTpl ? ' hidden' : '' ?>>
        <details class="cs-more">
          <summary>रङ बदल्ने (ऐच्छिक) · Change colours (optional)</summary>
          <h3>रङ · Colours</h3>
          <div class="cs-row">
            <?php foreach (ApTpl::PALETTES as $k => $pl): ?>
              <label class="cs-chip"><input type="radio" name="pal" value="<?= $e($k) ?>" <?= $design['pal'] === $k ? 'checked' : '' ?>>
                <span><i class="cs-sw" style="background:<?= $e($swatch($k)) ?>"></i><?= $e($pl) ?></span></label>
            <?php endforeach; ?>
          </div>
          <h3>पृष्ठभूमि · Background</h3>
          <div class="cs-row">
            <?php foreach (ApTpl::BACKGROUNDS as $k => $bl): ?>
              <label class="cs-chip"><input type="radio" name="bg" value="<?= $e($k) ?>" <?= $design['bg'] === $k ? 'checked' : '' ?>><span><?= $e($bl) ?></span></label>
            <?php endforeach; ?>
          </div>
        </details>
        </div>

        <h2 style="margin-top:16px"><span class="cs-step">2</span> फोटो मिलाउने · Photo fit</h2>
        <label class="cs-range">ठूलो · Zoom <input type="range" name="zoom" min="1" max="2.5" step="0.05" value="<?= $e($design['zoom']) ?>"></label>
        <label class="cs-range">दायाँ-बायाँ · Left–right <input type="range" name="fx" min="0" max="1" step="0.02" value="<?= $e($design['fx']) ?>"></label>
        <label class="cs-range">माथि-तल · Up–down <input type="range" name="fy" min="0" max="1" step="0.02" value="<?= $e($design['fy']) ?>"></label>
        <div class="cs-acts"><button class="btn ghost sm" type="button" id="csFit">↺ फोटो पहिलेजस्तै · Reset photo fit</button></div>

        <h2 style="margin-top:16px"><span class="cs-step">3</span> अक्षर · Text</h2>
        <label class="cs-f"><span>नाम मुनिको लाइन · Line under the name (खाली = आफैं · empty = automatic)</span>
          <input type="text" name="role" maxlength="40" value="<?= $e($design['role']) ?>" placeholder="<?= $e(ApCard::classLine($m)) ?>"></label>
        <label class="cs-f" id="csTag"<?= $isRoleTpl ? ' hidden' : '' ?>><span>ट्याग लाइन · Tag line (भिजिटिङ कार्ड · visiting card)</span>
          <input type="text" name="tag" maxlength="60" value="<?= $e($design['tag']) ?>" placeholder="<?= $e((string) (($m['company']['cardTagline'] ?? '') ?: 'Your Trusted Travel Partner')) ?>"></label>

        <?php if ($mayEdit): ?>
        <div class="cs-acts">
          <button class="btn ok" type="submit" id="csSave">💾 बचत · Save this design</button>
          <span class="cs-state" id="csState" role="status"><?= $saved !== null ? '✓ बचत भएको · Saved' : '● बचत भएको छैन · Not saved yet' ?></span>
        </div>
        <?php else: ?>
        <p class="cs-hint">यो कार्ड सुपर एडमिनले मात्र बदल्न मिल्छ · Only a super-admin may change this card. You can still look at the designs.</p>
        <?php endif; ?>
      </form>
      <?php if ($mayEdit && $saved !== null): ?>
      <?php $toRole = ApTpl::roleAuto(); ?>
      <form method="post" class="cs-acts" onsubmit="return confirm('<?= $toRole ? 'भूमिकाको डिजाइनमा फर्काउने? · Go back to the role design?' : 'अफिसको पुरानै डिजाइनमा फर्काउने? · Go back to the office default design?' ?>')">
        <?= Security::csrfField() ?><input type="hidden" name="action" value="reset">
        <button class="btn ghost sm danger" type="submit"><?= $toRole ? '↩ भूमिकाको डिजाइन · Role design' : '↩ अफिसको डिजाइन · Office default' ?></button>
      </form>
      <?php endif; ?>
    </div>

    <div>
      <div class="cs-box">
        <h2>हेर्नुहोस् · Preview <small style="font-weight:600;color:var(--mut)">— ID कार्ड + भिजिटिङ कार्ड · ID card + visiting card</small></h2>
        <div class="cs-prev">
          <?php foreach (['id-front' => 'ID · अगाडि · front', 'id-back' => 'ID · पछाडि · back'] as $side => $lb): ?>
            <figure class="cs-face"><img data-side="<?= $e($side) ?>" alt="<?= $e($lb) ?>" width="540" height="856"
              src="/admin/agent-cards.php?<?= $q(['img' => $side, 'id' => $id, 't' => $t] + $design) ?>">
              <figcaption><?= $e($lb) ?> <a class="btn ghost sm cs-dl" data-kind="id" data-side="<?= $e(substr($side, 3)) ?>" href="<?= $e($apiBase . '&kind=id&side=' . substr($side, 3) . '&variant=' . $design['tpl'] . '&dpi=300&dl=1') ?>">⬇ PNG</a></figcaption></figure>
          <?php endforeach; ?>
          <div class="cs-vc">
            <?php foreach (['vc-front' => 'Visiting · अगाडि · front (एजेन्ट · agent)', 'vc-back' => 'Visiting · पछाडि · back (कम्पनी · company)'] as $side => $lb): ?>
              <figure class="cs-face"><img data-side="<?= $e($side) ?>" alt="<?= $e($lb) ?>" width="889" height="508"
                src="/admin/agent-cards.php?<?= $q(['img' => $side, 'id' => $id, 't' => $t] + $design) ?>">
                <figcaption><?= $e($lb) ?> <a class="btn ghost sm cs-dl" data-kind="vc" data-side="<?= $e(substr($side, 3)) ?>" href="<?= $e($apiBase . '&kind=vc&side=' . substr($side, 3) . '&variant=' . $design['tpl'] . '&dpi=300&dl=1') ?>">⬇ PNG</a></figcaption></figure>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div class="cs-box">
        <h2>निकाल्ने · Download, print, send</h2>
        <div class="cs-acts">
          <a class="btn cs-dl" data-kind="pdf" href="<?= $e($apiBase . '&pdf=1&dl=1&variant=' . $design['tpl']) ?>">⬇ चारै पाटा PDF · All four sides (PDF)</a>
          <a class="btn ghost cs-dl" data-kind="sheet-id" href="<?= $e($apiBase . '&kind=id&sheet=a4&format=pdf&variant=' . $design['tpl']) ?>">🖨 A4 · ID ×4</a>
          <a class="btn ghost cs-dl" data-kind="sheet-vc" href="<?= $e($apiBase . '&kind=vc&sheet=a4&format=pdf&variant=' . $design['tpl']) ?>">🖨 A4 · Visiting ×10</a>
        </div>
        <?php if ($mayEdit && trim((string) ($m['phone'] ?? '')) !== ''): ?>
        <form method="post" class="cs-acts" style="margin-top:10px" id="csSend">
          <?= Security::csrfField() ?><input type="hidden" name="action" value="send">
          <button class="btn ghost" type="submit">🟢 WhatsApp मा पठाउने · Send to <?= $e(($m['waDisplay'] ?? '') ?: 'the member') ?></button>
        </form>
        <?php endif; ?>
        <p class="cs-hint">Download र WhatsApp ले <b>बचत भएको</b> डिजाइन लिन्छ — थिच्दा पहिले आफैं बचत हुन्छ। · Downloads and WhatsApp use the <b>saved</b> design; pressing one saves first. छाप्ने साइज · Print size: ID 54 × 85.6 mm, visiting 88.9 × 50.8 mm, 300 dpi.</p>
      </div>
    </div>
  </div>
  <script>
  (function () {
    var f = document.getElementById('csForm'), id = <?= $id ?>, mayEdit = <?= $mayEdit ? 'true' : 'false' ?>;
    var auto = <?= json_encode($auto, $jsFlags) ?>, old = document.getElementById('csOld');
    var state = document.getElementById('csState'), dirty = <?= $saved === null ? 'true' : 'false' ?>, timer = null;
    var keys = ['tpl', 'pal', 'bg', 'zoom', 'fx', 'fy', 'role', 'tag'];
    function params(extra) {
      var p = new URLSearchParams();
      keys.forEach(function (k) { p.set(k, f.elements[k].value); });
      p.set('id', id); p.set('_', Date.now());
      Object.keys(extra || {}).forEach(function (k) { p.set(k, extra[k]); });
      return p.toString();
    }
    function refresh() {
      document.querySelectorAll('img[data-side]').forEach(function (im) {
        im.classList.add('busy');
        im.onload = im.onerror = function () { im.classList.remove('busy'); };
        im.src = '/admin/agent-cards.php?' + params({ img: im.dataset.side });
      });
    }
    function links() {
      var tpl = f.elements.tpl.value, base = '/api/agentpro-card.php?member=' + id + '&variant=' + encodeURIComponent(tpl) + '&t=' + Date.now();
      document.querySelectorAll('.cs-dl').forEach(function (a) {
        var k = a.dataset.kind;
        a.href = k === 'pdf' ? base + '&pdf=1&dl=1'
          : k === 'sheet-id' ? base + '&kind=id&sheet=a4&format=pdf'
          : k === 'sheet-vc' ? base + '&kind=vc&sheet=a4&format=pdf'
          : base + '&kind=' + k + '&side=' + a.dataset.side + '&dpi=300&dl=1';
      });
    }
    function mark() {
      dirty = true;
      if (state) { state.textContent = '● बचत भएको छैन · Not saved yet'; state.classList.add('dirty'); }
    }
    function changed(now) { mark(); clearTimeout(timer); timer = setTimeout(refresh, now ? 0 : 350); }
    function save() {
      if (!mayEdit) { return Promise.reject(new Error('Only a super-admin may change this card.')); }
      var fd = new FormData(f); fd.set('ajax', '1');
      return fetch('/admin/agent-cards.php?id=' + id, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j.ok) { throw new Error(j.msg || 'Save failed'); }
          dirty = false; links();
          if (state) { state.textContent = j.msg; state.classList.remove('dirty'); }
        });
    }
    // 3 Dec 2026 (mc2): a role card (rolelead … rolenepal) keeps its own colours and has no tag line
    function roleBits() {
      var role = /^role/.test(f.elements.tpl.value);
      ['csColours', 'csTag'].forEach(function (k) { var el = document.getElementById(k); if (el) { el.hidden = role; } });
      var fx = document.getElementById('csFixed'); if (fx) { fx.hidden = !role; }
    }
    f.querySelectorAll('input[type=radio]').forEach(function (r) {
      r.addEventListener('change', function () {
        if (r.name === 'tpl' && r.dataset.pal) {           // a role design brings its own colours and background
          f.elements.pal.value = r.dataset.pal; f.elements.bg.value = r.dataset.bg || 'plain';
          if (old) { old.hidden = true; }
        } else if (r.name === 'tpl' && r.dataset.defpal) {  // an older design starts from its own colours (as its picture shows)
          f.elements.pal.value = r.dataset.defpal; f.elements.bg.value = 'plain';
        }
        roleBits();
        changed(true);
      });
    });
    f.querySelectorAll('input[type=range],input[type=text]').forEach(function (i) { i.addEventListener('input', function () { changed(false); }); });
    document.getElementById('csAuto').addEventListener('click', function () {
      ['tpl', 'pal', 'bg'].forEach(function (k) { f.elements[k].value = auto[k]; });
      if (old) { old.hidden = true; }
      roleBits();
      changed(true);
    });
    document.getElementById('csFit').addEventListener('click', function () {
      f.elements.zoom.value = 1; f.elements.fx.value = 0.5; f.elements.fy.value = 0.3; changed(true);
    });
    f.addEventListener('submit', function (ev) {
      if (!window.fetch || !window.FormData) { return; }
      ev.preventDefault();
      save().catch(function (x) { alert(x.message); });
    });
    document.querySelectorAll('.cs-dl').forEach(function (a) {
      a.addEventListener('click', function (ev) {
        if (!dirty || !mayEdit) { return; }
        ev.preventDefault();
        save().then(function () { window.location.href = a.href; }).catch(function (x) { alert(x.message); });
      });
    });
    var send = document.getElementById('csSend');
    if (send) {
      send.addEventListener('submit', function (ev) {
        if (send.dataset.go === '1') { return; }
        ev.preventDefault();
        if (!confirm('ID कार्ड र भिजिटिङ कार्ड (४ वटा तस्बिर) WhatsApp मा पठाउने? · Send the four card pictures on WhatsApp?')) { return; }
        (dirty ? save() : Promise.resolve()).then(function () { send.dataset.go = '1'; send.submit(); }).catch(function (x) { alert(x.message); });
      });
    }
  })();
  </script>
<?php endif; ?>
</div>
<?php
admin_footer();
