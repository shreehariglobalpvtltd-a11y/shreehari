<?php
/**
 * admin/people.php — everyone who signs in, on one screen (29 Oct 2026,
 * management upgrade 4.1 "Unified People").
 *
 *   Agents    code, wallet (commission due · cash held), sales this month,
 *             KYC — the name opens Agent 360.
 *   Counters  desk / location, shift today, tickets and cash taken today.
 *   Staff     role, desk / branch, last sign-in.
 *   All       every account, with search and a role filter.
 *
 * Row actions — activate / disable, a new password, the desk (location /
 * branch) — are posted to admin/staff.php, the one place every account
 * change already goes through (same super-admin rule, same audit rows), and
 * come back here. Nothing on this page writes by itself.
 *
 * Branch: an account's desk (admin_profiles.counter_code / counter_name) is
 * its location; the same picker serves an office account as its branch.
 *
 * 4 Dec 2026 (acct2, owner: "agent management, password management smooth, sajilo, simple,
 * khulla"): the page opens with ONE big search box (name, code or mobile) and a big card per
 * person with three one-tap buttons - 🔑 password / PIN (admin/login-reset.php?id=, the
 * existing reset / open flow with every guard), ✏ details (team-member.php) and 🪪 card
 * (visiting-cards.php?id=). The full table (commission, wallet, desk, disable) is unchanged,
 * one tap away under "📋 पूरा तालिका · Full table". Nothing new writes on this page.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('staff.manage');
require_once INCLUDE_PATH . '/agenttargets.php';
require_once INCLUDE_PATH . '/commandcenter.php';
require_once INCLUDE_PATH . '/codelogin.php';   // 4 Dec 2026 (acct2): the code shown on each card
require_once INCLUDE_PATH . '/easylogin.php';   // 4 Dec 2026 (acct2): "1" / SHG-0001 / SHG-S-0003 finds the person

$e       = static fn($v): string => Security::e((string) $v);
$isSuper = Auth::isSuperadmin();
$tabs    = ['agents' => 'Agents · एजेन्ट', 'counters' => 'Counters · काउन्टर', 'staff' => 'Staff · स्टाफ', 'all' => 'All · सबै'];
$tab     = (string) ($_GET['tab'] ?? 'agents');
if (!isset($tabs[$tab])) { $tab = 'agents'; }
$q       = Security::clean((string) ($_GET['q'] ?? ''), 60);
$roleF   = Security::clean((string) ($_GET['role'] ?? ''), 20);
$showOff = (string) ($_GET['off'] ?? '') === '1';
$view    = (string) ($_GET['view'] ?? '') === 'table' ? 'table' : 'cards';   // 4 Dec 2026 (acct2)
$flash   = $_SESSION['shg_people_flash'] ?? null;
unset($_SESSION['shg_people_flash']);

/* ---- Everyone, once -------------------------------------------------- */
// Same rule as AgentReport::kycPending(): no KYC column = nobody is marked and nothing is re-sorted.
$ppKycOn = AgentWallet::kycAvailable();
$rows = Database::fetchAll(
    "SELECT a.id, a.username, a.full_name, a.phone, a.email, a.role, a.is_active, a.last_login_at, a.created_at,
            p.counter_code, p.counter_name, " . ($ppKycOn ? 'p.kyc_status' : 'NULL AS kyc_status') . "
       FROM admins a
       LEFT JOIN admin_profiles p ON p.admin_id = a.id
      ORDER BY a.is_active DESC, a.full_name, a.username"
);
/* 26 Nov 2026 (fx1): on the Agents tab the KYC-verified agents come first (inside active /
   disabled, then by name as before). Only kyc_status = 'verified' counts; no profile row,
   none, pending and rejected are "KYC बाँकी". Switch agent_list_verified_first_on (default 1). */
$kycOk = static fn(array $r): bool => strtolower(trim((string) ($r['kyc_status'] ?? ''))) === 'verified';
if ($ppKycOn && $tab === 'agents' && Settings::getBool('agent_list_verified_first_on', true)) {
    // One sort key per row - [disabled?, not-a-verified-agent?, SQL position] - so the order is total
    // (a pairwise "both agents?" rule is not, and usort then returns whatever it likes).
    $ppKey = [];
    foreach ($rows as $i => $r) {
        $ppKey[$i] = [(int) $r['is_active'] === 1 ? 0 : 1, ($r['role'] === 'agent' && $kycOk($r)) ? 0 : 1, $i];
    }
    $ppOrder = array_keys($rows);
    usort($ppOrder, static fn(int $x, int $y): int => $ppKey[$x] <=> $ppKey[$y]);
    $rows = array_map(static fn(int $i): array => $rows[$i], $ppOrder);
}
$byRole = ['agent' => 0, 'counter' => 0, 'staff' => 0];
foreach ($rows as $r) {
    if ((int) $r['is_active'] !== 1) { continue; }
    $byRole[in_array($r['role'], ['agent', 'counter'], true) ? $r['role'] : 'staff']++;
}

/* Money and today's desk figures — one grouped read each. */
$wallet = [];
try {
    foreach (Database::fetchAll(
        'SELECT agent_admin_id AS id, account, COALESCE(SUM(amount), 0) AS bal FROM agent_ledger GROUP BY agent_admin_id, account'
    ) as $w) {
        $wallet[(int) $w['id']][(string) $w['account']] = round((float) $w['bal'], 2);
    }
} catch (Throwable $ex) { $wallet = []; }
$mtd     = AgentTargets::salesBoard(date('Y-m'));
$deskNow = [];
foreach (CommandCenter::counterBoard(todayISO()) as $c) {
    $deskNow[(int) $c['id']] = $c;
}
$desks = CounterDesk::options(true);

/* ---- The tab's slice ------------------------------------------------- */
/* 4 Dec 2026 (acct2): a typed code ("1", "SHG-0001", "SHG-S-0003") finds its person too - the
   same reading the login door uses (EasyLogin::findAdmin), agent numbering and staff numbering. */
$codeHit = [];
if ($q !== '' && preg_match('/^(?:SHG[\s\-]*)?(S[\s\-]*)?0*(\d{1,6})$/i', $q) === 1) {
    foreach (['agent', 'staff'] as $ppMode) {
        try {
            $hit = EasyLogin::findAdmin($ppMode, $q);
            if ($hit !== null) { $codeHit[(int) $hit['id']] = true; }
        } catch (Throwable $ex) {
        }
    }
}
$list = array_values(array_filter($rows, static function (array $r) use ($tab, $q, $roleF, $showOff, $codeHit): bool {
    if (!$showOff && (int) $r['is_active'] !== 1 && $tab !== 'all') { return false; }
    $role = (string) $r['role'];
    if ($tab === 'agents' && $role !== 'agent') { return false; }
    if ($tab === 'counters' && $role !== 'counter') { return false; }
    if ($tab === 'staff' && in_array($role, ['agent', 'counter'], true)) { return false; }
    if ($tab === 'all' && $roleF !== '' && $role !== $roleF) { return false; }
    if ($q !== '' && !isset($codeHit[(int) $r['id']])) {
        $hay = mb_strtolower(implode(' ', [$r['full_name'], $r['username'], $r['phone'], $r['email'], $r['counter_code'], $r['counter_name']]));
        if (!str_contains($hay, mb_strtolower($q))) { return false; }
    }
    return true;
}));
$roles = array_values(array_unique(array_map(static fn(array $r): string => (string) $r['role'], $rows)));
sort($roles);

/* 6 Nov 2026 (owner: "agent system simplify — commission system: manchhe jati commission
   tetti, ticket katna sajilo"): each agent's ₹ per passenger, set in the list itself.
   Blank = the company rate. Same writer as Agent 360 (AgentWallet::setCommissionOverride). */
$canComm = $isSuper || (Auth::can('staff.manage') && Auth::canManageSettings());
if (Security::isPost() && (string) ($_POST['pp_action'] ?? '') === 'commission') {
    if (!Security::verifyCsrf()) {
        $_SESSION['shg_people_flash'] = ['bad', 'Page was open too long — try again.'];
    } elseif (!$canComm) {
        $_SESSION['shg_people_flash'] = ['bad', 'Only the super-admin / a settings manager sets commission.'];
    } else {
        try {
            $aid = (int) ($_POST['id'] ?? 0);
            if (!Database::exists("SELECT 1 FROM admins WHERE id = :i AND role = 'agent'", ['i' => $aid])) {
                throw new RuntimeException('Not an agent.');
            }
            $raw = trim((string) ($_POST['rate'] ?? ''));
            if ($raw === '') {
                AgentWallet::setCommissionOverride($aid, null, null, (int) $admin['id']);
                $_SESSION['shg_people_flash'] = ['ok', '🧑‍💼 ' . AgentWallet::agentCodeLabel($aid) . ': company rate ' . inr(AgentWallet::flatRateFor($aid)) . ' / passenger'];
            } else {
                $rate = (float) preg_replace('/[^0-9.]/', '', $raw);
                AgentWallet::setCommissionOverride($aid, 'flat', $rate, (int) $admin['id']);
                $_SESSION['shg_people_flash'] = ['ok', '🧑‍💼 ' . AgentWallet::agentCodeLabel($aid) . ': ' . inr($rate) . ' / passenger (new tickets)'];
            }
        } catch (Throwable $ex) {
            $_SESSION['shg_people_flash'] = ['bad', $ex->getMessage()];
        }
    }
    Response::redirect('admin/people.php?tab=agents');
}

$csrf = Security::csrfField();
/** The three row actions, posted to staff.php and brought back here. */
$actions = static function (array $r) use ($e, $csrf, $isSuper, $desks, $tab, $admin): string {
    if (!$isSuper) {
        return '<span class="muted" style="font-size:12px">super-admin only</span>';
    }
    $id   = (int) $r['id'];
    $ret  = '<input type="hidden" name="return" value="people"><input type="hidden" name="return_tab" value="' . $e($tab) . '"><input type="hidden" name="id" value="' . $id . '">';
    $self = $id === (int) $admin['id'];
    // 31 Oct 2026 (owner: "user ID, password matra edit huncha — purai details admin le change garna milos"):
    // name, number, code, photo, documents, form, cards, delete — all on the member page.
    $h    = '<div class="pp-acts"><a class="btn soft" href="/admin/team-member.php?id=' . $id . '">Edit</a>';
    // 12 Nov 2026 (owner: "ID card, visiting card 2-2 type, WhatsApp sita merge"): print either design, or chat, from the row.
    if (in_array((string) $r['role'], ['agent', 'counter'], true) || (string) $r['role'] !== 'superadmin') {
        // 3 Dec 2026 (mc1, owner: too many card choices): ONE button, no design picked here, so the
        // member's own design is used (their role design when ap_card_role_auto is ON).
        $h .= '<a class="btn ghost" target="_blank" rel="noopener" href="/admin/team-print.php?ids%5B%5D=' . $id . '" title="ID + visiting card, print ready" style="min-height:44px;display:inline-flex;align-items:center;gap:4px">'
            . '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="11" r="2"/><path d="M6 16c.6-1.4 1.7-2 3-2s2.4.6 3 2M15 10h3M15 14h3"/></svg>'
            . 'कार्ड · Cards</a>';
    }
    $waNo = preg_replace('/\D+/', '', (string) ($r['phone'] ?? '')) ?? '';
    if (strlen($waNo) === 10) {
        // an Indian mobile can start with 97 / 98 too — take the country from the member's own record
        try {
            require_once INCLUDE_PATH . '/teamportal.php';
            $waNo = TeamPortal::intlFor($waNo, ['id' => $id, 'phone' => (string) ($r['phone'] ?? '')]);
        } catch (Throwable $ex) {
            $waNo = '91' . $waNo;
        }
    }
    if (strlen($waNo) >= 11) {
        $h .= '<a class="btn ghost" style="color:#128C4A;border-color:#128C4A" target="_blank" rel="noopener" href="https://wa.me/' . $e($waNo) . '">WhatsApp</a>';
    }
    if (!$self) {
        $h .= '<form method="post" action="/admin/staff.php" onsubmit="return confirm(\'' . ((int) $r['is_active'] === 1 ? 'Disable' : 'Activate') . ' ' . $e(addslashes((string) ($r['full_name'] ?: $r['username']))) . '?\')">'
            . $csrf . $ret . '<input type="hidden" name="action" value="toggle"><button class="btn ' . ((int) $r['is_active'] === 1 ? 'ghost' : 'ok') . '" type="submit">' . ((int) $r['is_active'] === 1 ? 'Disable' : 'Activate') . '</button></form>';
    }
    if ($r['role'] !== 'superadmin' || $self) {
        $h .= '<form method="post" action="/admin/staff.php" onsubmit="var p=prompt(\'New password for ' . $e(addslashes((string) $r['username'])) . ' (8+ characters):\',\'\');if(!p||p.length<8){if(p!==null)alert(\'At least 8 characters.\');return false;}this.password.value=p;return true;">'
            . $csrf . $ret . '<input type="hidden" name="action" value="resetpw"><input type="hidden" name="password" value=""><button class="btn ghost" type="submit">Password</button></form>';
    }
    $cur = (string) ($r['counter_code'] ?? '');
    $h  .= '<form method="post" action="/admin/staff.php" class="pp-desk">' . $csrf . $ret . '<input type="hidden" name="action" value="setcounter">'
         . '<select name="counter" onchange="this.form.submit()" aria-label="Desk / branch"><option value="">— desk / branch —</option>';
    foreach ($desks as $code => $name) {
        $h .= '<option value="' . $e($code . '|' . $name) . '"' . ($cur === (string) $code ? ' selected' : '') . '>' . $e($name . ' (' . $code . ')') . '</option>';
    }
    if ($cur !== '' && !isset($desks[$cur])) {
        $h .= '<option value="' . $e($cur . '|' . ($r['counter_name'] ?? '')) . '" selected>' . $e(($r['counter_name'] ?: $cur) . ' (' . $cur . ')') . '</option>';
    }
    return $h . '</select></form></div>';
};

admin_header('Agents & Staff', 'people');
?>
<div class="pc" style="max-width:none">
<?= pc_head('Agents & Staff · एजेन्ट र स्टाफ', 'Every login in one place — codes, commission, wallet, desks and access',
    '<a class="pc-btn pri" href="/admin/agent-quick.php">' . pc_icon('plus') . 'Quick agent</a>'
  . '<a class="pc-btn" href="/admin/team.php">' . pc_icon('id') . 'ID &amp; visiting cards</a>'
  . '<a class="pc-btn" href="/admin/settlements.php">' . pc_icon('wallet') . 'Wallet &amp; settle</a>'
  . '<a class="pc-btn" href="/admin/staff.php">' . pc_icon('users') . 'New login</a>') ?>
</div>
<style>
  .pp-comm { display:flex; gap:4px; align-items:center; margin:0; }
  .pp-comm input { width:78px; min-height:38px; border-radius:8px; border:1px solid var(--line); padding:0 8px; background:var(--bg); color:var(--ink); }
  .pp-comm .btn { min-height:38px; padding:0 10px; }
.pp-tabs{display:flex;gap:2px;flex-wrap:wrap;margin:12px 0 14px;border-bottom:1px solid var(--line)}
.pp-tabs a{display:inline-flex;align-items:center;gap:8px;padding:10px 14px;font-size:13.5px;font-weight:600;color:var(--mut);border-bottom:2px solid transparent;margin-bottom:-1px;text-decoration:none}
.pp-tabs a:hover{color:var(--ink)}
.pp-tabs a.on{color:var(--navy);border-bottom-color:var(--navy)}
:root[data-theme="dark"] .pp-tabs a.on{color:#9cc0ff;border-bottom-color:#9cc0ff}
.pp-tabs .n{font-size:11px;font-weight:700;background:var(--hover);color:var(--ink);border-radius:99px;padding:1px 7px}
.pp-st{border-radius:6px!important;font-weight:650!important}
.pp-find{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 12px}
.pp-find input,.pp-find select{min-height:44px;padding:8px 11px;border:1px solid var(--line);border-radius:10px;background:var(--card);color:var(--ink);font-size:14px}
.pp-acts{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
.pp-acts form{margin:0}
.pp-acts{flex-wrap:nowrap}
.pp-acts .btn{min-height:32px;padding:0 10px;font-size:12px;font-weight:600;border-radius:7px;background:var(--card)!important;color:var(--ink)!important;border:1px solid var(--line)!important}
.pp-acts .btn.soft{color:var(--navy)!important;border-color:#B9CDF2!important}
.pp-desk select{min-height:32px!important}
.pp-desk select{min-height:38px;max-width:190px;padding:4px 8px;border:1px solid var(--line);border-radius:9px;background:var(--card);color:var(--ink);font-size:12px}
.pp-off td{opacity:.55}
.pp-st{display:inline-block;padding:2px 9px;border-radius:99px;font-size:11px;font-weight:800}
.pp-st.open{background:#d7f4e3;color:#0a6b3b}.pp-st.closed{background:#e1ecfb;color:#1f4f96}.pp-st.closed_diff{background:#fde2e1;color:#a12a22}.pp-st.none{background:var(--head);color:var(--mut)}
/* 14 Nov 2026 (staff 360px audit): in the phone card the one-line action row
   was 428px wide and set the width of every card; it wraps now, and its
   buttons / desk select are finger-sized. Desktop keeps the compact 32px row. */
:root[data-theme="dark"] .pp-acts .btn.soft{color:#9cc0ff!important;border-color:#3b5b99!important}   /* navy text on the dark card: "Edit" could not be read */
@media(max-width:820px){.pp-acts{flex-wrap:wrap;justify-content:flex-end}.pp-acts .btn,.pp-comm input,.pp-comm .btn{min-height:40px}.pp-desk select{min-height:40px!important}}
/* 4 Dec 2026 (acct2): big search, big cards, big buttons - text >= 14px, input 56px, buttons >= 48px, fits 360px. */
.pp-big{display:grid;grid-template-columns:1fr auto auto;gap:10px;align-items:center;margin:4px 0 12px}
.pp-q{display:block;min-width:0}
.pp-big input[type=search]{width:100%;box-sizing:border-box;min-height:56px;font-size:18px;padding:0 16px;border:2px solid var(--line);border-radius:14px;background:var(--card);color:var(--ink)}
.pp-big input[type=search]:focus{outline:3px solid #9cc0ff;border-color:var(--navy)}
.pp-go,.pp-new{display:inline-flex;align-items:center;justify-content:center;min-height:56px;padding:0 18px;border-radius:14px;font-size:16px;font-weight:800;text-decoration:none;white-space:nowrap;cursor:pointer;box-sizing:border-box}
.pp-go{background:var(--navy,#0b2a6b);color:#fff;border:0}
.pp-new{background:#0a7a3e;color:#fff!important;border:0}
.pp-opts{grid-column:1/-1;display:flex;gap:12px;flex-wrap:wrap;align-items:center}
.pp-opts select{min-height:48px;font-size:15px;padding:0 10px;border:1px solid var(--line);border-radius:10px;background:var(--card);color:var(--ink)}
.pp-chk{font-size:15px;display:inline-flex;gap:8px;align-items:center;min-height:48px;cursor:pointer}
.pp-chk input{width:22px;height:22px}
.pp-clear{display:inline-flex;align-items:center;min-height:48px;font-size:15px;font-weight:700}
.pp-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.pp-tabs a{font-size:15px;min-height:48px}
.pp-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,320px),1fr));gap:12px;margin:0 0 16px}
.pp-card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:14px;display:flex;flex-direction:column;gap:12px;min-width:0;box-sizing:border-box}
.pp-card.off{opacity:.65}
.pp-who{display:flex;gap:12px;align-items:center;min-width:0}
.pp-av{width:56px!important;height:56px!important;font-size:21px}
.pp-id{min-width:0}
.pp-nm{font-size:18px;font-weight:800;line-height:1.25;overflow-wrap:anywhere}
.pp-meta{font-size:15px;color:var(--mut);line-height:1.4;overflow-wrap:anywhere}
.pp-meta b{color:var(--ink)}
.pp-offtag{color:#a12a22;font-weight:700}
.pp-btns{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.pp-b{display:flex;align-items:center;justify-content:center;text-align:center;min-height:52px;padding:6px 10px;border-radius:12px;font-size:15px;font-weight:700;text-decoration:none;border:1.5px solid var(--line);background:var(--bg,#f6f8fc);color:var(--ink)!important;box-sizing:border-box}
.pp-b.key{grid-column:1/-1;background:#fff4e0;border-color:#e7b65c;color:#6b3f00!important;font-size:16px}
:root[data-theme="dark"] .pp-b.key{background:#3a2a0c;color:#ffd99a!important;border-color:#8a6420}
.pp-none{grid-column:1/-1;font-size:16px;padding:14px;margin:0;color:var(--mut)}
.pp-more{margin:0 0 12px}
.pp-more>summary{cursor:pointer;font-size:16px;font-weight:800;min-height:48px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:4px 0}
.pp-more>summary .muted{font-size:14px;font-weight:500}
@media(max-width:640px){.pp-big{grid-template-columns:1fr 1fr}.pp-q{grid-column:1/-1}.pp-go,.pp-new{padding:0 10px;font-size:15px;white-space:normal;text-align:center}}
</style>

<?php if ($flash !== null): ?><div class="flash <?= $e($flash[0]) ?>"><?= $e($flash[1]) ?></div><?php endif; ?>

<?php /* 4 Dec 2026 (acct2): one big search box - name, code or mobile - and the big "new agent" door. */ ?>
<form method="get" class="pp-find pp-big" role="search">
  <input type="hidden" name="tab" value="<?= $e($tab) ?>">
  <?php if ($view === 'table'): ?><input type="hidden" name="view" value="table"><?php endif; ?>
  <label class="pp-q"><span class="pp-sr">खोज्नुहोस् · Search</span>
    <input type="search" name="q" value="<?= $e($q) ?>" placeholder="नाम, कोड वा मोबाइल · Name, code or mobile" autocomplete="off" enterkeyhint="search" aria-label="नाम, कोड वा मोबाइल · Name, code or mobile"></label>
  <button class="pp-go" type="submit">🔍 खोज्नुहोस् · Search</button>
  <a class="pp-new" href="/admin/agent-quick.php">+ नयाँ एजेन्ट · New agent</a>
  <div class="pp-opts">
  <?php if ($tab === 'all'): ?>
    <select name="role" aria-label="भूमिका · Role" onchange="this.form.submit()"><option value="">सबै भूमिका · Every role</option><?php foreach ($roles as $ro): ?><option value="<?= $e($ro) ?>" <?= $ro === $roleF ? 'selected' : '' ?>><?= $e(ucfirst($ro)) ?></option><?php endforeach; ?></select>
  <?php else: ?>
    <label class="pp-chk"><input type="checkbox" name="off" value="1" <?= $showOff ? 'checked' : '' ?> onchange="this.form.submit()"> बन्द खाता पनि · Show disabled</label>
  <?php endif; ?>
  <?php if ($q !== ''): ?><a class="pp-clear" href="?<?= $e(http_build_query(['tab' => $tab] + ($view === 'table' ? ['view' => 'table'] : []))) ?>">✕ खोज हटाउने · Clear</a><?php endif; ?>
  </div>
</form>

<nav class="pp-tabs" aria-label="People">
  <?php foreach ($tabs as $key => $label):
    $n = $key === 'agents' ? $byRole['agent'] : ($key === 'counters' ? $byRole['counter'] : ($key === 'staff' ? $byRole['staff'] : array_sum($byRole))); ?>
    <a href="?<?= $e(http_build_query(['tab' => $key] + ($q !== '' ? ['q' => $q] : []))) /* 4 Dec 2026 (acct2): the search follows the tab */ ?>" class="<?= $key === $tab ? 'on' : '' ?>"><?= $e($label) ?> <span class="n"><?= (int) $n ?></span></a>
  <?php endforeach; ?>
</nav>

<?php
/* 4 Dec 2026 (acct2): the big cards - photo / initials, name, code, role, mobile and three
   one-tap buttons. The password button opens the existing reset / open page for THIS person
   (admin/login-reset.php?id=), where every old guard still decides; your own account goes to
   change-password.php (nobody resets their own through the office tool). */
$ppRoleNe = ['agent' => 'एजेन्ट · Agent', 'counter' => 'काउन्टर · Counter', 'superadmin' => 'मालिक · Owner', 'manager' => 'म्यानेजर · Manager',
             'accountant' => 'लेखा · Accountant', 'operations' => 'सञ्चालन · Operations', 'scanner' => 'स्क्यानर · Scanner', 'staff' => 'स्टाफ · Staff'];
$ppMax   = 60;
$ppCards = array_slice($list, 0, $ppMax);
?>
<section class="pp-cards" aria-label="मान्छेहरू · People">
  <?php if ($list === []): ?>
    <p class="pp-none">कोही भेटिएन<?= $q !== '' ? ' — “' . $e($q) . '”' : '' ?> · Nobody found. <a href="/admin/agent-quick.php">+ नयाँ एजेन्ट · New agent</a></p>
  <?php endif; ?>
  <?php foreach ($ppCards as $r):
    $id     = (int) $r['id'];
    $name   = (string) ($r['full_name'] ?: $r['username']);
    $ppCode = '';
    try { $ppCode = CodeLogin::codeFor($id); } catch (Throwable $ex) { $ppCode = (string) $r['username']; }
    $ppSelf = $id === (int) $admin['id']; ?>
    <article class="pp-card<?= (int) $r['is_active'] === 1 ? '' : ' off' ?>">
      <div class="pp-who">
        <?= StaffAvatar::html($r, 56, 'sa-av pp-av') ?>
        <div class="pp-id">
          <div class="pp-nm"><?= $e($name) ?></div>
          <div class="pp-meta"><b class="mono"><?= $e($ppCode) ?></b> · <?= $e($ppRoleNe[(string) $r['role']] ?? ucfirst((string) $r['role'])) ?><?= (int) $r['is_active'] === 1 ? '' : ' · <span class="pp-offtag">बन्द · Disabled</span>' ?></div>
          <?php if ((string) ($r['phone'] ?? '') !== ''): ?><div class="pp-meta">📱 <?= $e($r['phone']) ?></div><?php endif; ?>
        </div>
      </div>
      <div class="pp-btns">
        <?php if ($ppSelf): ?>
          <a class="pp-b key" href="/admin/change-password.php">🔑 मेरो पासवर्ड · My password</a>
        <?php else: ?>
          <a class="pp-b key" href="/admin/login-reset.php?id=<?= $id ?>">🔑 पासवर्ड / PIN · Password</a>
        <?php endif; ?>
        <a class="pp-b" href="/admin/team-member.php?id=<?= $id ?>">✏ विवरण · Details</a>
        <a class="pp-b" href="/admin/visiting-cards.php?id=<?= $id ?>">🪪 कार्ड · Card</a>
      </div>
    </article>
  <?php endforeach; ?>
  <?php if (count($list) > $ppMax): ?>
    <p class="pp-none">पहिलो <?= $ppMax ?> जना मात्र देखाइयो (जम्मा <?= count($list) ?>) — नाम, कोड वा मोबाइल खोज्नुहोस् · First <?= $ppMax ?> of <?= count($list) ?> shown — search to find the others.</p>
  <?php endif; ?>
</section>

<details class="pp-more"<?= $view === 'table' ? ' open' : '' ?>>
<summary>📋 पूरा तालिका · Full table <span class="muted">(कमिसन, वालेट, डेस्क, बन्द/खोल्ने · commission, wallet, desk, disable)</span></summary>
<div class="panel">
  <div class="dt-wrap"><table class="dt card-table">
    <thead><tr>
      <th>Name</th>
      <?php if ($tab === 'agents'): ?><th>Code</th><th>₹ / passenger</th><th class="num">Commission due</th><th class="num">Cash held</th><th class="num">Sales this month</th><th>KYC</th>
      <?php elseif ($tab === 'counters'): ?><th>Desk / location</th><th>Shift today</th><th class="num">Tickets</th><th class="num">Cash</th><th class="num">UPI / bank</th>
      <?php else: ?><th>Role</th><th>Desk / branch</th><th>Last sign-in</th><th>Status</th><?php endif; ?>
      <th>Actions</th>
    </tr></thead>
    <tbody>
    <?php if ($list === []): ?>
      <tr><td colspan="7" class="muted" style="padding:20px;text-align:center">Nobody here<?= $q !== '' ? ' for “' . $e($q) . '”' : '' ?>.</td></tr>
    <?php endif; ?>
    <?php foreach ($list as $r):
      $id   = (int) $r['id'];
      $name = (string) ($r['full_name'] ?: $r['username']);
      $desk = (string) ($r['counter_code'] ?? '') !== '' ? CounterDesk::label((string) $r['counter_code'], (string) ($r['counter_name'] ?? '')) : ''; ?>
      <tr class="<?= (int) $r['is_active'] === 1 ? '' : 'pp-off' ?>">
        <td data-label="Name">
          <?php if ($r['role'] === 'agent'): ?><a href="/admin/agent-360.php?agent=<?= $id ?>"><b><?= $e($name) ?></b></a><?php else: ?><b><?= $e($name) ?></b><?php endif; ?>
          <div class="muted mono" style="font-size:11.5px">@<?= $e($r['username']) ?><?= (string) ($r['phone'] ?? '') !== '' ? ' · ' . $e($r['phone']) : '' ?></div>
        </td>
        <?php if ($tab === 'agents'):
          $comm = $wallet[$id]['commission'] ?? 0.0; $cash = $wallet[$id]['cash'] ?? 0.0; ?>
          <td data-label="Code" class="mono"><?= $e(AgentWallet::agentCodeLabel($id) ?: '—') ?></td>
          <?php $ov = AgentWallet::commissionOverrideFor($id); $tier = AgentWallet::flatRateFor($id); ?>
          <td data-label="₹ / passenger"><?php if ($canComm): ?>
            <form method="post" class="pp-comm"><?= $csrf ?><input type="hidden" name="pp_action" value="commission"><input type="hidden" name="id" value="<?= $id ?>">
              <input name="rate" inputmode="numeric" value="<?= $ov['flat'] !== null ? (int) $ov['flat'] : '' ?>" placeholder="<?= (int) $tier ?>" aria-label="Commission per passenger" title="खाली = company rate <?= (int) $tier ?>">
              <button class="btn ghost" type="submit">Save</button></form>
          <?php else: ?><?= $e(inr($ov['flat'] ?? $tier)) ?><?php endif; ?></td>
          <td data-label="Commission due" class="num"><?= $e(inr($comm)) ?></td>
          <td data-label="Cash held" class="num" style="color:<?= $cash > 0.009 ? '#b02a2a' : 'inherit' ?>"><?= $e(inr(max(0.0, $cash))) ?></td>
          <td data-label="Sales this month" class="num"><?= $e(inr((float) ($mtd[$id] ?? 0))) ?></td>
          <td data-label="KYC"><?php $ppKyc = strtolower(trim((string) ($r['kyc_status'] ?? ''))); ?>
            <?php if (!$ppKycOn): ?><span class="muted">—</span>
            <?php elseif ($ppKyc === 'verified'): ?><span class="pp-st open">✓ Verified</span>
            <?php elseif ($ppKyc === 'rejected'): ?><span class="pp-st closed_diff" data-kyc-pill>KYC ✗ मिलेन</span>
            <?php elseif ($ppKyc === 'submitted'): ?><span class="pp-st" data-kyc-pill style="background:#fef3c7;color:#92400e">KYC बाँकी · जाँच गर्नुपर्ने</span>
            <?php else: ?><span class="pp-st" data-kyc-pill style="background:#fef3c7;color:#92400e">KYC बाँकी</span><?php endif; ?></td>
        <?php elseif ($tab === 'counters'):
          $dn = $deskNow[$id] ?? null; ?>
          <td data-label="Desk"><?= $desk !== '' ? $e($desk) : '<span class="muted">not assigned</span>' ?></td>
          <td data-label="Shift today"><?php if ($dn !== null): ?><span class="pp-st <?= $e($dn['state']) ?>"><?= $e(['open' => 'Open', 'closed' => 'Closed ✓', 'closed_diff' => 'Closed ≠', 'none' => 'No shift'][$dn['state']] ?? $dn['state']) ?></span> <span class="muted" style="font-size:11.5px"><?= $e($dn['since']) ?></span><?php else: ?><span class="pp-st none">—</span><?php endif; ?></td>
          <td data-label="Tickets" class="num"><?= (int) ($dn['tickets'] ?? 0) ?></td>
          <td data-label="Cash" class="num"><?= $e(inr((float) ($dn['cash'] ?? 0))) ?></td>
          <td data-label="UPI / bank" class="num"><?= $e(inr((float) ($dn['upi'] ?? 0))) ?></td>
        <?php else: ?>
          <td data-label="Role"><?= $e(ucfirst((string) $r['role'])) ?></td>
          <td data-label="Desk / branch"><?= $desk !== '' ? $e($desk) : '<span class="muted">—</span>' ?></td>
          <td data-label="Last sign-in"><?= $r['last_login_at'] ? $e(timeAgo((string) $r['last_login_at'])) : '<span class="muted">never</span>' ?></td>
          <td data-label="Status"><?= (int) $r['is_active'] === 1 ? '<span class="pp-st open">Active</span>' : '<span class="pp-st none">Disabled</span>' ?></td>
        <?php endif; ?>
        <td data-label="Actions"><?= $actions($r) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
</details>
<p class="muted" style="font-size:14px">Every change here goes through <a href="/admin/staff.php">Staff Logins &amp; Passwords</a> — the same super-admin rule and the same activity log. The desk is printed on every ticket the person issues and is their location / branch in reports.</p>
<?php admin_footer();
