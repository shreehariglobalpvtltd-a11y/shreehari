<?php
/**
 * admin/counters.php — every ticket window, and what each one took.
 *
 * Owner ask (26 Sep 2026): "sabai ko lagi alag alag add garna milos jati
 * pani — sabko hisab kitab admin le herna milos … har ek thau ma change
 * huna paryo." So this page does two jobs on one screen:
 *
 *   1. THE DESKS. Add as many as you like, each with its town, its country,
 *      the money it collects and — for a Nepal desk — its own exchange rate
 *      when the border rate differs from the office peg. A desk is never
 *      deleted, only closed: tickets, shifts and last year's books all point
 *      at the code, and a deleted place would read as "nowhere".
 *
 *   2. THE BOOK, PER PLACE. For any date range: tickets, seats, the rupees
 *      the company accounts in, and — at a Nepal window — the NPR actually
 *      handed across the counter. The company total is the same total it
 *      always was; this only splits it by town.
 *
 * Sales made before database/upgrade-2026-10-04-counter-desks.sql are not
 * stamped, so they fall back to the SELLER'S CURRENT desk and are marked
 * "from profile". That fallback moves if the clerk moves — which is exactly
 * why new sales freeze the code on the booking row.
 *
 * Who may open it: the office (reports.view). A counter clerk must not see
 * another town's money, so this page is deliberately not on their menu.
 * Editing a desk is superadmin only.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('reports.view');   // money by desk = the Accounting audience (4 Oct 2026)

$base    = '';
$flash   = null;
$canEdit = Auth::isSuperadmin();
$ready   = CounterDesk::hasTable();
/* PHP ini size ("14M", "512K", "0" = no limit) in bytes; 0 = no limit / unreadable. */
$iniBytes = static function (string $k): int {
    $v = trim((string) ini_get($k));
    if ($v === '' || !preg_match('/^(\d+)\s*([kmg]?)/i', $v, $m)) {
        return 0;
    }
    return (int) $m[1] * ['' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower($m[2])];
};
$postMaxBytes = $iniBytes('post_max_size');
/* The real limit for ONE photo: the 8 MB re-encode cap or PHP's own upload / post limit, whichever is smaller. */
$photoLimitMb = (static function () use ($iniBytes, $postMaxBytes): int {
    $mb = 8;
    foreach ([$iniBytes('upload_max_filesize'), $postMaxBytes] as $bytes) {
        if ($bytes > 0) {
            $mb = min($mb, max(1, (int) floor($bytes / 1048576)));
        }
    }
    return $mb;
})();
/* review (wx5): post_max_size counts the WHOLE form, so the in-charge photo and the office
   photo together must stay under it - 0 = no whole-form limit known. */
$photoTotalMb = $postMaxBytes > 0 ? max(1, (int) floor($postMaxBytes / 1048576)) : 0;

/* Which halves of the migration are in place. The page must render, and be
   honest about what it cannot show, on a database where the SQL has not
   been applied yet. */
$hasStamp = false;
$hasFx    = false;
$hasLocal = false;
try {
    $hasStamp = Database::fetch("SHOW COLUMNS FROM bookings LIKE 'counter_code'") !== null;
    $hasFx    = Database::fetch("SHOW COLUMNS FROM bookings LIKE 'fx_total'") !== null;
    $hasLocal = Database::fetch("SHOW COLUMNS FROM payments LIKE 'local_amount'") !== null;
} catch (Throwable $e) {
    // leave them false — the report degrades to profile-only attribution
}

/* ============================================================
   POST — add / edit a desk, close or reopen one.
   ============================================================ */
if ($canEdit && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    /* review (wx5): a form bigger than post_max_size reaches PHP with $_POST and $_FILES both
       empty - say so plainly instead of the misleading "session expired" from the CSRF check. */
    if ($_POST === [] && $_FILES === [] && $postMaxBytes > 0
        && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $postMaxBytes) {
        $flash = ['bad', 'फोटो मिलेर धेरै ठूलो भयो (दुवै मिलेर ' . $photoTotalMb . ' MB सम्म) — केही पनि सेभ भएन, एक पटकमा एउटा फोटो राख्नुहोस्। · '
            . 'The photos together are over ' . $photoTotalMb . ' MB — nothing was saved. Upload one photo at a time.'];
    } elseif (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again. / फेरि प्रयास गर्नुहोस्।'];
    } elseif (!$ready) {
        $flash = ['bad', 'Run database/upgrade-2026-10-04-counter-desks.sql first — the desk table is not there yet.'];
    } else {
        try {
            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'save') {
                $before = CounterDesk::get((string) ($_POST['code'] ?? ''));
                /* 9 Oct 2026 (site facts): the website-only office facts, sent only
                   when the form carried its "On the website" block - none of them
                   prints on a ticket, so they never re-render issued tickets. */
                $site = isset($_POST['site_block']) ? [
                    'show_public'    => isset($_POST['show_public']) ? 1 : 0,
                    'office_kind'    => $_POST['office_kind'] ?? '',
                    'public_status'  => $_POST['public_status'] ?? 'open',
                    'name_ne'        => $_POST['name_ne'] ?? '',
                    'name_hi'        => $_POST['name_hi'] ?? '',
                    'address_ne'     => $_POST['address_ne'] ?? '',
                    'lat'            => $_POST['lat'] ?? '',
                    'lng'            => $_POST['lng'] ?? '',
                    'whatsapp'       => $_POST['whatsapp'] ?? '',
                    'contact_person' => $_POST['contact_person'] ?? '',
                ] : [];
                /* 25 Nov 2026 (wx1-c1): the office in-charge's phone + photo. The photo key is
                   sent only when it changes (a new upload, or "remove" ticked), so a plain save
                   keeps the photo. Re-encoded by the same pipeline as Admin -> Locations. */
                if ($site !== [] && CounterDesk::hasColumn('counter_locations', 'incharge_phone')) {
                    $site['incharge_phone'] = $_POST['incharge_phone'] ?? '';
                }
                /* review: a bad photo never drops the rest of the desk save - the photo is
                   skipped and the flash says why; a new file is removed if the save fails. */
                $photoWarn = '';
                $newPhoto  = '';
                if ($site !== [] && CounterDesk::hasColumn('counter_locations', 'incharge_photo')) {
                    $upPhoto = $_FILES['incharge_photo'] ?? null;
                    $upErr   = is_array($upPhoto) ? (int) ($upPhoto['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
                    if ($upErr === UPLOAD_ERR_INI_SIZE || $upErr === UPLOAD_ERR_FORM_SIZE) {
                        $photoWarn = 'फोटो धेरै ठूलो भयो (server limit ' . $photoLimitMb . ' MB) · Photo too big (server limit ' . $photoLimitMb . ' MB) — the photo was not changed.';
                    } elseif ($upErr !== UPLOAD_ERR_NO_FILE) {
                        try {
                            require_once INCLUDE_PATH . '/contentpages.php';
                            $newPhoto = ContentPages::saveUpload($upPhoto, 'locations', 'incharge-' . strtolower((string) ($_POST['code'] ?? '')));
                            $site['incharge_photo'] = $newPhoto;
                        } catch (Throwable $photoErr) {
                            $photoWarn = 'फोटो राख्न सकिएन · Photo not saved: ' . $photoErr->getMessage();
                        }
                    } elseif (!empty($_POST['incharge_photo_remove'])) {
                        $site['incharge_photo'] = '';
                    }
                }
                /* 25 Nov 2026 (wx5, owner: a photo for each office): the OFFICE photo (building /
                   signboard) - the same rules as the in-charge photo above, its own file prefix. */
                $newOffPhoto = '';
                if ($site !== [] && CounterDesk::hasColumn('counter_locations', 'office_photo')) {
                    /* crew1 (30 Nov 2026): the phone camera box (office_photo_cam) wins when it carries a file */
                    $camUp  = $_FILES['office_photo_cam'] ?? null;
                    $useCam = is_array($camUp) && (int) ($camUp['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
                    $upOff  = $useCam ? $camUp : ($_FILES['office_photo'] ?? null);
                    $offErr = is_array($upOff) ? (int) ($upOff['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
                    if ($offErr === UPLOAD_ERR_INI_SIZE || $offErr === UPLOAD_ERR_FORM_SIZE) {
                        $photoWarn .= ($photoWarn !== '' ? ' ' : '') . 'कार्यालयको फोटो धेरै ठूलो भयो (server limit ' . $photoLimitMb . ' MB) · Office photo too big (server limit ' . $photoLimitMb . ' MB) — the office photo was not changed.';
                    } elseif ($offErr !== UPLOAD_ERR_NO_FILE) {
                        try {
                            require_once INCLUDE_PATH . '/contentpages.php';
                            $newOffPhoto = ContentPages::saveUpload($upOff, 'locations', 'office-' . strtolower((string) ($_POST['code'] ?? '')));
                            $site['office_photo'] = $newOffPhoto;
                        } catch (Throwable $photoErr) {
                            $photoWarn .= ($photoWarn !== '' ? ' ' : '') . 'कार्यालयको फोटो राख्न सकिएन · Office photo not saved: ' . $photoErr->getMessage();
                        }
                    } elseif (!empty($_POST['office_photo_remove'])) {
                        $site['office_photo'] = '';
                    }
                }
                $code = CounterDesk::save($site + [
                    'entity'     => $_POST['entity'] ?? '',
                    'lang'       => $_POST['lang'] ?? '',
                    'map_url'    => $_POST['map_url'] ?? '',
                    'hours'      => $_POST['hours'] ?? '',
                    'code'       => $_POST['code'] ?? '',
                    'name'       => $_POST['name'] ?? '',
                    'country'    => $_POST['country'] ?? 'IN',
                    'currency'   => $_POST['currency'] ?? '',
                    'fx_rate'    => $_POST['fx_rate'] ?? '',
                    'allowed_methods' => $_POST['methods'] ?? null,
                    'default_direction' => $_POST['default_direction'] ?? '',
                    'default_from'      => $_POST['default_from'] ?? '',
                    'phone'      => $_POST['phone'] ?? '',
                    'address'    => $_POST['address'] ?? '',
                    'note'       => $_POST['note'] ?? '',
                    'sort_order' => $_POST['sort_order'] ?? 0,
                    'is_active'  => isset($_POST['is_active']) ? 1 : 0,
                ]);
                // old -> new: a desk's rate and company decide money on every later sale
                Logger::audit('counter.save', 'counter_location', $code, $before, CounterDesk::get($code),
                    'desk saved by admin #' . (int) $admin['id']);
                if ($newOffPhoto !== '' && is_array($before)) {
                    // crew1 (30 Nov 2026): the office photo it replaced is not needed any more
                    CounterDesk::dropOldOfficePhoto((string) ($before['office_photo'] ?? ''), $newOffPhoto);
                }
                $flash = $photoWarn !== ''
                    ? ['bad', 'Desk ' . $code . ' saved. ' . $photoWarn]
                    : ['ok', 'Desk ' . $code . ' saved.'];
            } elseif ($action === 'close') {
                $code = mb_strtoupper(Security::clean((string) ($_POST['code'] ?? ''), 16));
                CounterDesk::deactivate($code);
                Logger::audit('counter.close', 'counter_location', $code, null, [], 'desk closed by admin #' . (int) $admin['id']);
                $flash = ['ok', 'Desk ' . $code . ' closed. Its old tickets keep their place.'];
            } elseif ($action === 'isolation') {
                $on = !empty($_POST['on']);
                Settings::set('counter_desk_isolation', $on ? '1' : '0', 'bool', 'agent');
                Logger::audit('counter.isolation', 'setting', 'counter_desk_isolation', null, ['on' => $on],
                    'desk isolation ' . ($on ? 'ON' : 'OFF') . ' by admin #' . (int) $admin['id']);
                $flash = ['ok', $on
                    ? 'Desk isolation is ON — a counter login now sees only its own desk\'s register, payments and passengers.'
                    : 'Desk isolation is OFF — every counter login sees the whole company register again.'];
            } elseif ($action === 'reopen') {
                $code = mb_strtoupper(Security::clean((string) ($_POST['code'] ?? ''), 16));
                $row  = CounterDesk::get($code);
                if ($row !== null) {
                    CounterDesk::save(array_merge($row, ['is_active' => 1]));
                    Logger::audit('counter.reopen', 'counter_location', $code, null, [], 'desk reopened by admin #' . (int) $admin['id']);
                    $flash = ['ok', 'Desk ' . $code . ' is open again.'];
                }
            }
        } catch (Throwable $e) {
            foreach ([$newPhoto ?? '', $newOffPhoto ?? ''] as $orphan) {   // wx5: the office photo too
                if ($orphan !== '' && str_starts_with($orphan, 'uploads/locations/')) {
                    @unlink(rtrim(defined('UPLOAD_PATH') ? UPLOAD_PATH : ROOT_PATH . '/uploads', '/\\') . '/locations/' . basename($orphan));
                }
            }
            $flash = ['bad', $e->getMessage()];
        }
    }
}

/* ============================================================
   The window for the book. Default: today.
   ============================================================ */
$from = Security::clean($_GET['from'] ?? '', 10);
$to   = Security::clean($_GET['to']   ?? '', 10);
if (!Security::isValidDate($from)) { $from = todayISO(); }
if (!Security::isValidDate($to))   { $to   = todayISO(); }
if ($from > $to) { [$from, $to] = [$to, $from]; }
$t1 = addDaysISO($to, 1);

/* 19 Nov 2026 (u10 request): the book is CounterBook::range() now - the one rule the
   office WhatsApp report and the day close read (includes/counterbook.php):
   - a SALE belongs to the code frozen on it, else the seller's desk today (marked
     "from profile"); a sale with no desk but a seller is that SELLER's own line
     ('AG:<admin id>' - an agent or a clerk with no desk is not "online"); '' = online.
   - a COLLECTION belongs to the drawer it went into: the desk of the person who
     verified it, else the selling desk (a ticket sold at Nepalgunj and paid on
     boarding at Surat is Surat's cash).
   - commission = agent_ledger commission (+ voids) in the window; net = cash +
     online - commission - refunds. Read-only, like the page always was. */
require_once INCLUDE_PATH . '/counterbook.php';

$sold    = [];   // key => ['tickets','seats','inr','npr','stamped']
$taken   = [];   // key => ['cash'=>inr, 'online'=>inr] verified money
$takenNp = [];   // key => NPR physically taken
$refund  = [];   // key => rupees refunded
$pending = [];   // key => COD still to collect
$commis  = [];   // key => commission credited (agent_ledger)
$netOf   = [];   // key => cash + online - commission - refunds
$lineOf  = [];   // key => the CounterBook line (label, kind, ...)
$bookTot = ['commission' => 0.0, 'net' => 0.0];

try {
    $book = CounterBook::range($from, $to);
    foreach ($book['rows'] as $k => $r) {
        $k = (string) $k;
        $lineOf[$k] = $r;
        if ((int) $r['tickets'] > 0) {
            $sold[$k] = ['tickets' => (int) $r['tickets'], 'seats' => (int) $r['seats'], 'inr' => (float) $r['inr'],
                         'npr' => (float) $r['npr'], 'stamped' => (int) $r['stamped']];
        }
        if ((float) $r['cash'] != 0.0 || (float) $r['online'] != 0.0) {
            $taken[$k] = ['cash' => (float) $r['cash'], 'online' => (float) $r['online']];
        }
        if ((float) $r['takenNpr'] > 0) { $takenNp[$k] = (float) $r['takenNpr']; }
        if ((float) $r['refund'] != 0.0) { $refund[$k] = (float) $r['refund']; }
        if ((float) $r['pending'] > 0) { $pending[$k] = (float) $r['pending']; }
        if ((float) $r['commission'] != 0.0) { $commis[$k] = (float) $r['commission']; }
        $netOf[$k] = (float) $r['net'];
    }
    $bookTot['commission'] = (float) $book['totals']['commission'];
    $bookTot['net']        = (float) $book['totals']['net'];
} catch (Throwable $e) {
    $flash = $flash ?? ['bad', 'The book could not be read: ' . $e->getMessage()];
}

/* The same window, split by the COMPANY that issued the ticket (4 Oct 2026):
   the entity frozen on the sale; an unstamped row is the India company, as
   every sale was before the stamp. Collections follow the payment's entity. */
$byEntity = ['IN' => ['tickets' => 0, 'inr' => 0.0, 'taken' => 0.0, 'npr' => 0.0],
             'NP' => ['tickets' => 0, 'inr' => 0.0, 'taken' => 0.0, 'npr' => 0.0]];
$hasEntity = false;
try {
    $hasEntity = Database::fetch("SHOW COLUMNS FROM bookings LIKE 'entity'") !== null
              && Database::fetch("SHOW COLUMNS FROM payments LIKE 'entity'") !== null;
    if ($hasEntity) {
        foreach (Database::fetchAll(
            "SELECT COALESCE(NULLIF(b.entity,''),'IN') AS e, COUNT(*) AS tickets, COALESCE(SUM(b.total_amount),0) AS inr
               FROM bookings b
              WHERE b.status IN ('confirmed','completed') AND b.confirmed_at >= :f AND b.confirmed_at < :t1
              GROUP BY e", ['f' => $from, 't1' => $t1]) as $r) {
            $k = (string) $r['e'] === 'NP' ? 'NP' : 'IN';
            $byEntity[$k]['tickets'] += (int) $r['tickets'];
            $byEntity[$k]['inr']     += (float) $r['inr'];
        }
        foreach (Database::fetchAll(
            "SELECT COALESCE(NULLIF(p.entity,''),'IN') AS e, COALESCE(SUM(p.amount),0) AS inr,
                    COALESCE(SUM(CASE WHEN p.local_currency = 'NPR' THEN p.local_amount ELSE 0 END),0) AS npr
               FROM payments p
              WHERE p.status = 'verified' AND p.verified_at >= :f AND p.verified_at < :t1
              GROUP BY e", ['f' => $from, 't1' => $t1]) as $r) {
            $k = (string) $r['e'] === 'NP' ? 'NP' : 'IN';
            $byEntity[$k]['taken'] += (float) $r['inr'];
            $byEntity[$k]['npr']   += (float) $r['npr'];
        }
    }
} catch (Throwable $e) {
    $hasEntity = false;
}

/* Staff sitting at each desk today. */
$staffAt = [];
try {
    foreach (Database::fetchAll(
        "SELECT COALESCE(ap.counter_code,'') code, COUNT(*) n
           FROM admin_profiles ap JOIN admins a ON a.id = ap.admin_id
          WHERE COALESCE(ap.counter_code,'') <> '' AND a.is_active = 1
          GROUP BY code") as $r) {
        $staffAt[(string) $r['code']] = (int) $r['n'];
    }
} catch (Throwable $e) { /* not fatal */ }

$desks   = CounterDesk::all();
$editing = null;
$editId  = mb_strtoupper(Security::clean($_GET['edit'] ?? '', 16));
if ($editId !== '') { $editing = CounterDesk::get($editId); }

/* Every code that appears anywhere in the window, desks first. */
$allCodes = array_keys($desks);
foreach ([$sold, $taken, $refund, $pending, $commis] as $set) {
    foreach (array_keys($set) as $c) {
        if (!in_array((string) $c, $allCodes, true)) { $allCodes[] = (string) $c; }
    }
}

$totTickets = 0; $totSeats = 0; $totInr = 0.0; $totTaken = 0.0; $totRefund = 0.0; $totPending = 0.0;
foreach ($allCodes as $c) {
    $totTickets += $sold[$c]['tickets'] ?? 0;
    $totSeats   += $sold[$c]['seats'] ?? 0;
    $totInr     += $sold[$c]['inr'] ?? 0.0;
    $totTaken   += array_sum($taken[$c] ?? []);
    $totRefund  += $refund[$c] ?? 0.0;
    $totPending += $pending[$c] ?? 0.0;
}

admin_header('Counters & collection', 'counters');
$e = static fn($v): string => Security::e((string) $v);
?>
<style>
.ctr-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:18px}
.ctr-form{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:16px 20px;margin-bottom:20px}
.ctr-form h3{margin:0 0 12px;font-size:15px}
.ctr-form .row{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:10px}
.ctr-form label{display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:700;color:var(--mut);text-transform:uppercase;letter-spacing:.3px}
.ctr-form input,.ctr-form select,.ctr-form textarea{padding:8px 11px;border:1px solid var(--line);border-radius:8px;font-size:14px;font-weight:400;background:var(--card);color:var(--ink);text-transform:none;letter-spacing:0}
.ctr-form .chk{flex-direction:row;align-items:center;gap:8px;text-transform:none}
.flagpill{display:inline-flex;align-items:center;gap:6px;font-weight:800}
.cur-npr{background:#fee2e2;color:#991b1b;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:800}
.cur-inr{background:#dbeafe;color:#1e40af;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:800}
:root[data-theme="dark"] .cur-npr{background:#4c1d1d;color:#fca5a5}
:root[data-theme="dark"] .cur-inr{background:#0d2948;color:#93c5fd}
.npr-line{font-size:11.5px;color:#b45309;font-weight:800}
:root[data-theme="dark"] .npr-line{color:#fcd34d}
.ctr-note{font-size:11.5px;color:var(--mut)}
.tot-row td{font-weight:800;border-top:2px solid var(--line)}
</style>

<?php if ($flash !== null): ?>
  <div class="flash <?= $e($flash[0]) ?>"><?= $e($flash[1]) ?></div>
<?php endif; ?>

<?php if (!$ready): ?>
  <div class="flash bad">
    The desk table is not on this database yet. Run
    <code>php tests/apply-sql.php database/upgrade-2026-10-04-counter-desks.sql</code>
    — until then the list below is read from the old Settings box and nothing can be edited here.
  </div>
<?php elseif (!$hasStamp): ?>
  <div class="flash warn">
    Sales are not yet stamped with their desk, so the book below attributes every ticket to the
    seller's <em>current</em> desk. Apply the migration to freeze the place on each new sale.
  </div>
<?php endif; ?>

<div class="ctr-cards">
  <div class="card"><div class="k">Desks open</div><div class="v"><?= count(CounterDesk::all(true)) ?></div></div>
  <div class="card"><div class="k">Nepal desks</div><div class="v"><?= count(array_filter($desks, static fn($d) => $d['country'] === 'NP')) ?></div></div>
  <div class="card"><div class="k">Tickets in window</div><div class="v"><?= (int) $totTickets ?></div></div>
  <div class="card"><div class="k">Collected</div><div class="v"><?= $e(inr($totTaken)) ?></div></div>
  <div class="card"><div class="k">Still to collect</div><div class="v"><?= $e(inr($totPending)) ?></div></div>
</div>

<?php if ($canEdit && $ready): ?>
<div class="ctr-form">
  <h3><?= $editing ? '✏️ Edit desk ' . $e($editing['code']) : '➕ Add a counter' ?></h3>
  <form method="post" enctype="multipart/form-data">
    <?= Security::csrfField() ?>
    <input type="hidden" name="action" value="save">
    <div class="row">
      <label>Code
        <input type="text" name="code" maxlength="16" required placeholder="NPJ"
               value="<?= $e($editing['code'] ?? '') ?>" <?= $editing ? 'readonly' : '' ?>>
      </label>
      <label>कार्यालयको नाम · Office name (place / town)
        <input type="text" name="name" maxlength="120" required placeholder="Nepalgunj — Bus Park"
               value="<?= $e($editing['name'] ?? '') ?>">
      </label>
      <label>Country
        <select name="country">
          <option value="IN" <?= ($editing['country'] ?? 'IN') === 'IN' ? 'selected' : '' ?>>🇮🇳 India</option>
          <option value="NP" <?= ($editing['country'] ?? '') === 'NP' ? 'selected' : '' ?>>🇳🇵 Nepal</option>
        </select>
      </label>
      <label>Money it collects
        <select name="currency">
          <option value="INR" <?= ($editing['currency'] ?? 'INR') === 'INR' ? 'selected' : '' ?>>₹ INR</option>
          <option value="NPR" <?= ($editing['currency'] ?? '') === 'NPR' ? 'selected' : '' ?>>रू NPR</option>
        </select>
      </label>
      <label>Its own rate (NPR per ₹1)
        <input type="number" step="0.0001" min="0" name="fx_rate" placeholder="blank = company rate <?= $e(Settings::getFloat('npr_per_inr', 1.6)) ?>"
               value="<?= $e($editing['fx_rate'] ?? '') ?>">
      </label>
    </div>
    <div class="row">
      <label style="grid-column:span 2">Money it may take
        <?php $mAllowed = $editing !== null ? (CounterDesk::allowedMethods((string) $editing['code']) ?? CounterDesk::METHODS) : CounterDesk::METHODS; ?>
        <span style="display:flex;gap:12px;flex-wrap:wrap;padding-top:6px;text-transform:none;font-weight:600">
          <?php foreach (CounterDesk::METHODS as $mth): ?>
            <label class="chk" style="gap:5px"><input type="checkbox" name="methods[]" value="<?= $e($mth) ?>" <?= in_array($mth, $mAllowed, true) ? 'checked' : '' ?>> <?= $e(strtoupper($mth)) ?></label>
          <?php endforeach; ?>
        </span>
      </label>
      <label>The run it sells
        <select name="default_direction">
          <option value="" <?= ($editing['default_direction'] ?? '') === '' ? 'selected' : '' ?>>Both — screen stays on Auto</option>
          <option value="toNepal" <?= ($editing['default_direction'] ?? '') === 'toNepal' ? 'selected' : '' ?>>🇮🇳→🇳🇵 Going (Gujarat → Rupaidiha)</option>
          <option value="toIndia" <?= ($editing['default_direction'] ?? '') === 'toIndia' ? 'selected' : '' ?>>🇳🇵→🇮🇳 Return (Rupaidiha → Gujarat)</option>
        </select>
      </label>
      <label>Passengers board at
        <input type="text" name="default_from" maxlength="80" placeholder="Rupaidiha" value="<?= $e($editing['default_from'] ?? '') ?>">
      </label>
      <label>Company that issues its tickets
        <select name="entity">
          <option value="" <?= $editing === null ? 'selected' : '' ?>>Same as country</option>
          <option value="IN" <?= ($editing['entity'] ?? '') === 'IN' ? 'selected' : '' ?>>India company</option>
          <option value="NP" <?= ($editing['entity'] ?? '') === 'NP' ? 'selected' : '' ?>>Nepal company</option>
        </select>
      </label>
      <label>Screen language
        <select name="lang">
          <?php foreach (['' => 'Site default', 'ne' => 'नेपाली', 'hi' => 'हिन्दी', 'en' => 'English', 'gu' => 'ગુજરાતી'] as $lv => $ll): ?>
            <option value="<?= $e($lv) ?>" <?= ($editing['lang'] ?? '') === $lv ? 'selected' : '' ?>><?= $e($ll) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>कार्यालयको फोन · Office phone <input type="text" name="phone" maxlength="40" value="<?= $e($editing['phone'] ?? '') ?>"></label>
      <label>Opening hours <input type="text" name="hours" maxlength="120" placeholder="local time, as you would write it" value="<?= $e($editing['hours'] ?? '') ?>"></label>
      <label>नक्सा लिंक · Map link <input type="url" name="map_url" maxlength="255" placeholder="https://maps…" value="<?= $e($editing['map_url'] ?? '') ?>"></label>
      <label>ठेगाना · Address <input type="text" name="address" maxlength="190" value="<?= $e($editing['address'] ?? '') ?>"></label>
      <label>Order <input type="number" name="sort_order" value="<?= (int) ($editing['sort_order'] ?? 0) ?>"></label>
      <label class="chk"><input type="checkbox" name="is_active" value="1" <?= ($editing === null || (int) $editing['is_active'] === 1) ? 'checked' : '' ?>> Open for new sales</label>
    </div>
    <div class="row">
      <label>Note <input type="text" name="note" maxlength="255" value="<?= $e($editing['note'] ?? '') ?>"></label>
    </div>
    <?php if (CounterDesk::hasColumn('counter_locations', 'show_public')): ?>
    <!-- 9 Oct 2026 (site facts): the public office list on the website -->
    <input type="hidden" name="site_block" value="1">
    <h3 style="margin:16px 0 8px">🌐 On the website — office list · वेबसाइटको कार्यालय सूची</h3>
    <div class="row">
      <label class="chk"><input type="checkbox" name="show_public" value="1" <?= (int) ($editing['show_public'] ?? 0) === 1 ? 'checked' : '' ?>> वेबसाइटमा देखाउने · Show this office on the website</label>
      <label>Kind
        <select name="office_kind">
          <?php foreach (['' => 'Auto (India branch / Nepal partner)', 'head' => '🏛️ Head office', 'branch' => 'Branch office', 'partner' => 'Partner office (Nepal)', 'border' => 'Border point'] as $kv => $kl): ?>
            <option value="<?= $e($kv) ?>" <?= ($editing['office_kind'] ?? '') === $kv ? 'selected' : '' ?>><?= $e($kl) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Status
        <select name="public_status">
          <option value="open" <?= ($editing['public_status'] ?? 'open') !== 'coming_soon' ? 'selected' : '' ?>>Open</option>
          <option value="coming_soon" <?= ($editing['public_status'] ?? '') === 'coming_soon' ? 'selected' : '' ?>>Coming soon (no phone shown)</option>
        </select>
      </label>
      <label>Town in Nepali <input type="text" name="name_ne" maxlength="120" placeholder="नेपालगञ्ज" value="<?= $e($editing['name_ne'] ?? '') ?>"></label>
      <label>Town in Hindi <input type="text" name="name_hi" maxlength="120" placeholder="नेपालगंज" value="<?= $e($editing['name_hi'] ?? '') ?>"></label>
    </div>
    <div class="row">
      <label>Address in Nepali <input type="text" name="address_ne" maxlength="255" value="<?= $e($editing['address_ne'] ?? '') ?>"></label>
      <label>कार्यालयको WhatsApp · WhatsApp (if the office has one) <input type="text" name="whatsapp" maxlength="40" inputmode="tel" value="<?= $e($editing['whatsapp'] ?? '') ?>"></label>
      <label>कार्यालय प्रमुखको नाम · In-charge name <input type="text" name="contact_person" maxlength="80" value="<?= $e($editing['contact_person'] ?? '') ?>"></label>
      <?php if (CounterDesk::hasColumn('counter_locations', 'incharge_phone')): ?>
      <label>प्रमुखको फोन · In-charge phone <input type="text" name="incharge_phone" maxlength="40" inputmode="tel" value="<?= $e($editing['incharge_phone'] ?? '') ?>"></label>
      <?php endif; ?>
      <label>Map pin — latitude <input type="text" name="lat" maxlength="20" inputmode="decimal" placeholder="23.6008959" value="<?= $e($editing['lat'] ?? '') ?>"></label>
      <label>Map pin — longitude <input type="text" name="lng" maxlength="20" inputmode="decimal" placeholder="72.3807235" value="<?= $e($editing['lng'] ?? '') ?>"></label>
    </div>
    <?php if (CounterDesk::hasColumn('counter_locations', 'incharge_photo')): ?>
    <?php $inPhoto = CounterDesk::cleanPhotoPath((string) ($editing['incharge_photo'] ?? '')); ?>
    <div class="row">
      <label>प्रमुखको फोटो · In-charge photo (PNG / JPG / WebP, <?= (int) $photoLimitMb ?> MB)
        <input type="file" name="incharge_photo" accept="image/png,image/jpeg,image/webp">
      </label>
      <?php if ($inPhoto !== ''): ?>
      <span style="display:flex;align-items:center;gap:10px">
        <img src="/<?= $e($inPhoto) ?>" alt="" width="56" height="56" style="width:56px;height:56px;border-radius:50%;object-fit:cover;border:1px solid #d6dbe6">
        <label class="chk"><input type="checkbox" name="incharge_photo_remove" value="1"> फोटो हटाउने · Remove photo</label>
      </span>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if (CounterDesk::hasColumn('counter_locations', 'office_photo')): ?>
    <?php $offPhoto = CounterDesk::cleanPhotoPath((string) ($editing['office_photo'] ?? '')); ?>
    <!-- 25 Nov 2026 (wx5): the office's own photo (building / signboard), shown on top of the office card -->
    <div class="row">
      <label>कार्यालयको फोटो · Office photo — building / signboard (PNG / JPG / WebP, <?= (int) $photoLimitMb ?> MB)
        <?php if ($photoTotalMb > 0 && $photoTotalMb < 2 * $photoLimitMb && CounterDesk::hasColumn('counter_locations', 'incharge_photo')): ?>
        <small style="display:block;font-weight:400">दुवै फोटो मिलेर <?= (int) $photoTotalMb ?> MB सम्म · Both photos together up to <?= (int) $photoTotalMb ?> MB — bigger? upload one at a time.</small>
        <?php endif; ?>
        <input type="file" name="office_photo" accept="image/png,image/jpeg,image/webp">
      </label>
      <!-- crew1 (30 Nov 2026): on a phone, straight from the camera (this box wins when both are filled) -->
      <label>📷 फोटो खिच्नुहोस् · Take photo (phone camera)
        <input type="file" name="office_photo_cam" accept="image/jpeg,image/png,image/webp" capture="environment">
      </label>
      <?php if ($offPhoto !== ''): ?>
      <span style="display:flex;align-items:center;gap:10px">
        <img src="/<?= $e($offPhoto) ?>" alt="" width="96" height="54" style="width:96px;height:54px;border-radius:8px;object-fit:cover;border:1px solid #d6dbe6">
        <label class="chk"><input type="checkbox" name="office_photo_remove" value="1"> हटाउनुहोस् · Remove</label>
      </span>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <p class="ctr-note" style="margin:0 0 10px">
      The home page, the search-engine card and the offices page list every desk ticked here, head office first.
      Its <b>phone</b> is the Phone box above; left blank, the town's number from Company details
      (company counters line) is used, so the website and the printed ticket always agree. These website boxes
      never change an issued ticket. WhatsApp left blank = the office phone gets the WhatsApp button;
      the in-charge name, phone and photo show on the office card (switch <code>home_office_incharge_on</code>).
      The <b>office photo</b> (building / signboard) shows on top of the card (switch <code>home_office_photo_on</code>).
      <br>कार्यालयको नाम, ठेगाना, नक्सा लिंक र फोन माथिका बाकसमा · Office name, address, map link and office phone are the boxes at the top of this form.
    </p>
    <?php endif; ?>
    <div style="display:flex;gap:8px;justify-content:flex-end">
      <?php if ($editing): ?><a class="btn ghost" href="<?= $base ?>/admin/counters.php">Cancel</a><?php endif; ?>
      <button class="btn ok" type="submit"><?= $editing ? '💾 Save desk' : '➕ Add desk' ?></button>
    </div>
    <p class="ctr-note" style="margin:10px 0 0">
      A Nepal desk quotes and collects NPR; the company's books stay in rupees and both numbers are
      kept on every ticket. <b>The run it sells</b> is what the sale screen opens on — a Nepalgunj
      window serves passengers standing in Nepal, so it opens on the RETURN run and on Rupaidiha,
      the town they actually board at. Nepalgunj is a selling window, never a bus stop. The clerk
      can still change it: a customer buying a relative's outbound leg is a real sale. A desk refuses,
      at the register itself, any money it has not been ticked for. <b>Phone, address, hours and
      map</b> print on tickets and desk cards only when filled in — a blank is never printed.
      A new desk needs no deploy: add it here, then put staff on it in
      <a href="<?= $base ?>/admin/staff.php">Staff &amp; Approvals</a>.
    </p>
  </form>
</div>
<?php endif; ?>

<?php if ($canEdit): $iso = Settings::getBool('counter_desk_isolation', false); ?>
<div class="ctr-form" style="display:flex;align-items:center;gap:14px;flex-wrap:wrap">
  <div style="flex:1;min-width:240px">
    <b><?= $iso ? '🔒' : '🔓' ?> Desk isolation — <?= $iso ? 'ON' : 'OFF' ?></b>
    <div class="ctr-note">
      खुला: हरेक काउन्टरले आफ्नो बिक्री, पैसा, यात्रु र चलानी मात्र देख्छ। अरूको सिट "बिक्यो" मात्र देखिन्छ, नाम र फोन देखिँदैन।
      ढोकामा कुनै पनि यात्रुको टिकट जाँच्न र चढाउन मिल्छ। कार्यालयले सबै देख्छ।<br>
      ON: a counter login sees only its own desk's tickets, money, passengers and chalani; other berths read "taken".
      Any ticket shown at the door can still be checked. A clerk not put at a counter sees only what they sold. Tickets with no
      desk stamp follow their seller's desk. The office sees everything.
    </div>
  </div>
  <form method="post" style="margin:0">
    <?= Security::csrfField() ?>
    <input type="hidden" name="action" value="isolation">
    <input type="hidden" name="on" value="<?= $iso ? '' : '1' ?>">
    <button class="btn <?= $iso ? 'ghost' : 'ok' ?>" type="submit"><?= $iso ? 'Switch off' : 'Switch on' ?></button>
  </form>
</div>
<?php endif; ?>

<form method="get" class="toolbar">
  <label style="font-size:12px;font-weight:700">From <input type="date" name="from" value="<?= $e($from) ?>"></label>
  <label style="font-size:12px;font-weight:700">To <input type="date" name="to" value="<?= $e($to) ?>"></label>
  <button class="btn ghost" type="submit">Show</button>
  <a class="btn ghost" href="<?= $base ?>/admin/counters.php">Today</a>
</form>

<div class="panel">
  <h2>Counter-wise book · <?= $e(formatDate($from)) ?><?= $from === $to ? '' : ' → ' . $e(formatDate($to)) ?></h2>
  <table>
    <thead><tr>
      <th>Counter</th><th>Money</th><th>Tickets</th><th>Seats</th>
      <th>Sold (₹)</th><th>Cash in</th><th>Online / UPI</th><th>To collect</th><th>Refunded</th>
      <th title="agent_ledger commission (+ voids) in the window">कमिशन · Commission</th><th title="cash + online − commission − refunds">खुद · Net</th>
      <th>Staff</th><th></th>
    </tr></thead>
    <tbody>
    <?php foreach ($allCodes as $code):
        $code   = (string) $code;
        $d      = $desks[$code] ?? null;
        $isAg   = str_starts_with($code, 'AG:');   // a seller with no desk: their own line (CounterBook)
        $s      = $sold[$code]  ?? ['tickets' => 0, 'seats' => 0, 'inr' => 0.0, 'npr' => 0.0, 'stamped' => 0];
        $t      = $taken[$code] ?? [];
        $cash   = ($t['cash'] ?? 0.0);
        $online = array_sum($t) - $cash;
        $isNp   = $d !== null && $d['currency'] === 'NPR';
        if ($s['tickets'] === 0 && $t === [] && ($refund[$code] ?? 0) == 0 && ($commis[$code] ?? 0) == 0 && $d === null) { continue; }
    ?>
      <tr<?= $d !== null && (int) $d['is_active'] === 0 ? ' style="opacity:.6"' : '' ?>>
        <td>
          <span class="flagpill"><?= $code === '' ? '🌐' : ($isAg ? '👤' : Brand::flagFor($code, 15, true)) ?>
            <?= $e($code === '' ? 'Online / no desk' : ($isAg ? (string) ($lineOf[$code]['label'] ?? $code) : ($d['name'] ?? $code))) ?></span>
          <?php if ($isAg): ?><div class="ctr-note">डेस्क छैन · no desk<?= ($lineOf[$code]['role'] ?? '') !== '' ? ' · ' . $e($lineOf[$code]['role']) : '' ?></div>
          <?php elseif ($code !== ''): ?><div class="ctr-note"><?= $e($code) ?><?php
            if ($d !== null && (int) $d['is_active'] === 0) { echo ' · closed'; }
            if ($d !== null && (int) ($d['show_public'] ?? 0) === 1) { echo ' · 🌐 on the website' . (($d['office_kind'] ?? '') === 'head' ? ' (head office)' : ''); }
            if ($d !== null && (int) $d['is_active'] === 1 && ($sf = CounterDesk::slipFacts($code)) !== null) {   // cs1: what its printed ticket still lacks
                $lack = array_filter([$sf['address'] === '' ? 'ठेगाना · address' : '', $sf['map'] === '' ? 'नक्सा QR · map link' : '', $sf['phone'] === '' ? 'फोन · phone' : ''], 'strlen');
                echo $lack === [] ? ' · 🖨️ ✅' : ' · 🖨️ <b>टिकटमा छैन: ' . $e(implode(', ', $lack)) . '</b>';
            }
            if ($s['tickets'] > 0 && $s['stamped'] < $s['tickets']) {
                echo ' · ' . (int) ($s['tickets'] - $s['stamped']) . ' from profile';
            }
          ?></div><?php endif; ?>
        </td>
        <td><?php if ($code === '' || $isAg): ?><span class="cur-inr">₹ INR</span>
            <?php else: ?><span class="<?= $isNp ? 'cur-npr' : 'cur-inr' ?>"><?= $isNp ? 'रू NPR' : '₹ INR' ?></span>
              <?php if ($isNp): ?><div class="ctr-note">1 ₹ = <?= $e(CounterDesk::rate($code)) ?></div><?php endif; ?>
              <?php if ($d !== null): ?><div class="ctr-note"><?= $d['entity'] === 'NP' ? 'Nepal company' : 'India company' ?></div><?php endif; ?>
              <?php $onlyM = CounterDesk::allowedMethods($code);
                    if ($onlyM !== null): ?><div class="ctr-note">💵 <?= $e(implode(' / ', $onlyM)) ?> only</div><?php endif; ?>
              <?php $dirC = CounterDesk::direction($code);
                    if ($dirC !== ''): ?><div class="ctr-note"><?= $dirC === 'toIndia' ? Brand::flagUse('NP', 14, 'en', true) . '→' . Brand::flagUse('IN', 11, 'en', true) . ' return run' : Brand::flagUse('IN', 11, 'en', true) . '→' . Brand::flagUse('NP', 14, 'en', true) . ' going run' ?><?php
                      $fromC = CounterDesk::defaultFrom($code);
                      if ($fromC !== '') { echo ' · boards ' . $e($fromC); }
                    ?></div><?php endif; ?>
            <?php endif; ?></td>
        <td><?= (int) $s['tickets'] ?></td>
        <td><?= (int) $s['seats'] ?></td>
        <td><?= $e(inr($s['inr'])) ?>
          <?php if ($isNp && $s['npr'] > 0): ?><div class="npr-line">= <?= $e(CounterDesk::format($s['npr'], 'NPR')) ?> quoted</div><?php endif; ?></td>
        <td><?= $e(inr($cash)) ?>
          <?php if ($isNp && ($takenNp[$code] ?? 0) > 0): ?><div class="npr-line"><?= $e(CounterDesk::format((float) $takenNp[$code], 'NPR')) ?> in the drawer</div><?php endif; ?></td>
        <td><?= $e(inr($online)) ?></td>
        <td><?= ($pending[$code] ?? 0) > 0 ? '<strong>' . $e(inr((float) $pending[$code])) . '</strong>' : '<span class="muted">—</span>' ?></td>
        <td><?= ($refund[$code] ?? 0) > 0 ? $e(inr((float) $refund[$code])) : '<span class="muted">—</span>' ?></td>
        <td><?= ($commis[$code] ?? 0) != 0 ? $e(inr((float) $commis[$code])) : '<span class="muted">—</span>' ?></td>
        <td><?= $e(inr((float) ($netOf[$code] ?? ($cash + $online - (float) ($commis[$code] ?? 0) - (float) ($refund[$code] ?? 0))))) ?></td>
        <td><?= ($staffAt[$code] ?? 0) > 0 ? (int) $staffAt[$code] : '<span class="muted">—</span>' ?></td>
        <td style="white-space:nowrap">
          <?php if ($isAg): ?>
            <?php /* the register filters on the seller only, so it also lists their desk-stamped
                     sales, which this book counts under the desk line - say so on the link */ ?>
            <a class="btn ghost sm" href="<?= $base ?>/admin/bookings.php?agent=<?= (int) substr($code, 3) ?>&from=<?= $e($from) ?>&to=<?= $e($to) ?>" title="यो विक्रेताका सबै बिक्री, काउन्टरमा छापिएका समेत · every sale by this seller, desk-stamped ones too (those count on the desk line)">सबै बिक्री · All sales by seller</a>
          <?php elseif ($code !== ''): ?>
            <a class="btn ghost sm" href="<?= $base ?>/admin/bookings.php?counter=<?= urlencode($code) ?>&from=<?= $e($from) ?>&to=<?= $e($to) ?>">Tickets</a>
            <?php if ($canEdit && $d !== null): ?>
              <a class="btn ghost sm" href="<?= $base ?>/admin/counters.php?edit=<?= urlencode($code) ?>">Edit</a>
              <form method="post" style="display:inline" onsubmit="return confirm('<?= (int) $d['is_active'] === 1 ? 'Close' : 'Reopen' ?> this counter?')">
                <?= Security::csrfField() ?>
                <input type="hidden" name="action" value="<?= (int) $d['is_active'] === 1 ? 'close' : 'reopen' ?>">
                <input type="hidden" name="code" value="<?= $e($code) ?>">
                <button class="btn ghost sm" type="submit"><?= (int) $d['is_active'] === 1 ? 'Close' : 'Reopen' ?></button>
              </form>
            <?php endif; ?>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
      <tr class="tot-row">
        <td>Company total</td><td></td>
        <td><?= (int) $totTickets ?></td><td><?= (int) $totSeats ?></td>
        <td><?= $e(inr($totInr)) ?></td>
        <td colspan="2"><?= $e(inr($totTaken)) ?> collected</td>
        <td><?= $e(inr($totPending)) ?></td>
        <td><?= $e(inr($totRefund)) ?></td>
        <td><?= $e(inr($bookTot['commission'])) ?></td>
        <td><?= $e(inr($bookTot['net'])) ?></td>
        <td colspan="2"></td>
      </tr>
    </tbody>
  </table>
  <p class="ctr-note" style="margin:12px 0 0">
    Every figure is the rupee the company accounts in. A Nepal desk's line also shows the NPR it
    quoted and the NPR actually in its drawer, at the rate frozen on each ticket — so the two books
    agree without anyone converting anything by hand.
    <br><b>Sold</b> is the desk that cut the ticket; <b>cash in</b> is the desk whose drawer the money
    went into. They differ on purpose: a ticket sold here and paid on boarding, or settled at another
    window, is that window's cash.
    <br>👤 A seller with no desk (an agent, or a clerk not yet given one) has a line of their own,
    as in the office WhatsApp report — not "Online". <b>Net</b> = cash + online − commission − refunds.
  </p>
</div>
<?php if ($hasEntity): ?>
<div class="panel">
  <h2>By company · <?= $e(formatDate($from)) ?><?= $from === $to ? '' : ' → ' . $e(formatDate($to)) ?></h2>
  <table>
    <thead><tr><th>Company</th><th>Tickets</th><th>Sold (₹)</th><th>Collected (₹)</th><th>NPR in drawers</th></tr></thead>
    <tbody>
    <?php foreach (['IN' => 'India company', 'NP' => 'Nepal company'] as $ek => $el):
        $idn = Settings::companyFor(null, $ek); ?>
      <tr>
        <td><span class="flagpill"><?= Brand::flagFor($ek, 15, true) ?> <?= $e($el) ?></span>
          <div class="ctr-note"><?= $idn['entity'] === $ek ? $e($idn['name']) : 'name not set yet — Settings → company → Nepal entity name' ?></div></td>
        <td><?= (int) $byEntity[$ek]['tickets'] ?></td>
        <td><?= $e(inr($byEntity[$ek]['inr'])) ?></td>
        <td><?= $e(inr($byEntity[$ek]['taken'])) ?></td>
        <td><?= $byEntity[$ek]['npr'] > 0 ? $e(CounterDesk::format($byEntity[$ek]['npr'], 'NPR')) : '<span class="muted">—</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="ctr-note" style="margin:12px 0 0">
    A sale belongs to the company of the desk that cut it, frozen on the ticket at that moment; an online
    sale and every ticket from before 4 Oct 2026 is the India company. Money one company collects for the
    other is settled between them by hand — this table only shows who issued and who collected.
  </p>
</div>
<?php endif; ?>
<?php admin_footer();
