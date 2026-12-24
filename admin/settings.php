<?php
/**
 * admin/settings.php — edit the live configuration held in the settings
 * table. Only superadmin/manager reach this. Unknown keys are ignored by
 * Settings::setMany, so the form can never create stray rows.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('dashboard.view');

// Writing settings is a privileged action.
$canEdit = Auth::canManageSettings();
/* 25 Nov 2026 (mp1-lg review): the permission switches (a lock on the managers themselves,
   AiOps::SUPER_ONLY_SETTINGS - the one list) are a super-admin's: a settings manager's Save
   skips them (with a note) and their switch is shown read-only. */
require_once INCLUDE_PATH . '/aiops.php';
/* 25 Nov 2026 (mp1 review): ...and every row of the 'security' settings group (settings.sgroup:
   the role matrix role_permissions_override, admin_2fa_ids, PIN lock, device limits, remember-me,
   the login doors). A settings.manage manager could rewrite them with a plain Save - that also
   undid the credential lock. The rows are read once (skey => sgroup / stype / svalue). */
$suRows = null;
$suRow = static function (string $key) use (&$suRows): ?array {
    if ($suRows === null) {
        $suRows = [];
        try {
            foreach (Database::fetchAll('SELECT skey, sgroup, stype, svalue FROM settings') as $r) { $suRows[(string) $r['skey']] = $r; }
        } catch (Throwable $e) {
            $suRows = [];   // no settings table = nothing to save either
        }
    }
    return $suRows[$key] ?? null;
};
$superOnly = static function (string $key) use ($suRow): bool {
    if (Auth::isSuperadmin()) {
        return false;
    }
    return AiOps::superOnlySetting($key) || strtolower(trim((string) ($suRow($key)['sgroup'] ?? ''))) === 'security';
};

$flash = null;

/* ── CEO Photo upload (separate from the settings form) ── */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($canEdit) && isset($_FILES['ceo_photo'])) {
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again.'];
    } else {
        $f = $_FILES['ceo_photo'];
        $allowed = ['image/jpeg' => '.jpg', 'image/png' => '.png', 'image/webp' => '.webp'];
        $mime = mime_content_type($f['tmp_name'] ?? '') ?: '';
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $flash = ['bad', 'Upload failed (error ' . (int)$f['error'] . ').'];
        } elseif (!isset($allowed[$mime])) {
            $flash = ['bad', 'Only JPG, PNG, or WebP images are accepted.'];
        } elseif (($f['size'] ?? 0) > 5 * 1024 * 1024) {
            $flash = ['bad', 'Image too large — maximum 5 MB.'];
        } else {
            // Always save as ceo.jpg for simplicity (browsers cache by filename)
            $dest = dirname(__DIR__) . '/assets/img/ceo.jpg';
            if ($mime === 'image/png' || $mime === 'image/webp') {
                // Convert to JPEG if GD is available, else just copy
                if (function_exists('imagecreatefromstring')) {
                    $src = imagecreatefromstring(file_get_contents($f['tmp_name']));
                    if ($src !== false) {
                        imagejpeg($src, $dest, 92);
                        imagedestroy($src);
                    } else {
                        copy($f['tmp_name'], $dest);
                    }
                } else {
                    copy($f['tmp_name'], $dest);
                }
            } else {
                copy($f['tmp_name'], $dest);
            }
            Logger::audit('settings.ceo_photo', 'admin', (string)($admin['username'] ?? ''), null, null, 'CEO photo updated');
            $flash = ['ok', 'CEO photo updated! It will appear on the splash screen and agent login page. Hard-refresh to see it.'];
        }
    }
}

// 16 Nov 2026 (P4-6e): the JSON import posts import_act and is handled further down (after $catOf)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $canEdit && !isset($_FILES['ceo_photo']) && !isset($_POST['import_act'])) {
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again.'];
    } else {
        $pairs = [];
        foreach (($_POST['s'] ?? []) as $key => $val) {
            $val = is_string($val) ? $val : (string) $val;
            /* Secrets are write-only: the form never carries the stored
               value, so an empty field means "keep what is there" and the
               word CLEAR means "remove it". Anything else is a new secret. */
            // 5 Oct 2026: the same test the form uses to hide a secret (it also
            // covers *_private / private_key — push_vapid_private was posted
            // blank by the masked field and wiped on every Settings save).
            if (Settings::isSecretKey((string) $key)) {
                if (trim($val) === '') { continue; }
                if (trim($val) === 'CLEAR') { $val = ''; }
            }
            /* fp1 (1 Dec 2026, review): a LINK key (chalani_public_key, chalani_crew_key - whoever holds it opens
               the passenger list) is never written from this form: it changes only through Bus Control ->
               "New link", so a page left open cannot save a revoked key back, and nobody types a short one. */
            if (str_ends_with((string) $key, '_key') && !Settings::isSecretKey((string) $key)) { continue; }
            $pairs[(string) $key] = $val;
        }
        // Checkboxes are absent from POST when unticked, so set every known
        // bool key explicitly from whether its box came through.
        foreach (explode(',', (string) ($_POST['_boolkeys'] ?? '')) as $bk) {
            $bk = trim($bk);
            if ($bk !== '' && !(str_ends_with($bk, '_key') && !Settings::isSecretKey($bk))) { $pairs[$bk] = isset($_POST['s'][$bk]) ? '1' : '0'; }   // fp1: never a link key
        }
        /* pro1 (24 Dec 2026): the page posts every row it was opened with, so a Save from a page left open put yesterday's
           values back over newer ones. The page lists what was really changed (_changed); without it (no script) all rows
           are written, as before. */
        if (is_string($_POST['_changed'] ?? null) && $_POST['_changed'] !== '') {
            $chg   = array_flip(array_filter(array_map('trim', explode(',', (string) $_POST['_changed']))));
            $pairs = array_intersect_key($pairs, $chg);
        }
        $suSkipped = [];   // 25 Nov 2026 (mp1-lg review): a lock switch / security row posted by a non-super-admin
        $suJson = static fn(string $v) => trim($v) === '' ? null : (json_decode($v, true) ?? ['#raw' => trim($v)]);
        foreach (array_keys($pairs) as $sk) {
            $sk = (string) $sk;
            if (!$superOnly($sk)) {
                continue;
            }
            $suNew  = (string) $pairs[$sk];
            $suWas  = $suRow($sk);
            $suType = (string) ($suWas['stype'] ?? 'bool');
            $suOld  = (string) ($suWas['svalue'] ?? '');
            if ($suType === 'bool') {
                $suChg = in_array(strtolower(trim($suNew)), ['1', 'true', 'yes', 'on'], true) !== Settings::getBool($sk, true);
            } elseif ($suType === 'json') {
                $suChg = $suJson($suNew) != $suJson($suOld);
            } else {
                $suChg = trim($suNew) !== trim($suOld);
            }
            if ($suChg) {
                $suSkipped[] = $sk;   // said only when it would have changed something
            }
            unset($pairs[$sk]);
        }
        if ($suSkipped !== []) {
            Logger::audit('settings.super_only_denied', 'settings', mb_substr(implode(',', $suSkipped), 0, 100), null, ['keys' => $suSkipped],
                'Settings Save by admin #' . (int) ($admin['id'] ?? 0) . ': super-admin-only rows left as they were');
        }
        /* Fares panel (3 Sep 2026): the private-cabin prices live INSIDE the
           cabin_pricing JSON, so the two number fields are merged into it here
           rather than exposing the blob. Flat pricing: online == offline. */
        $fpSingle = isset($_POST['fp_private_single']) ? (float) $_POST['fp_private_single'] : 0.0;
        $fpDouble = isset($_POST['fp_private_double']) ? (float) $_POST['fp_private_double'] : 0.0;
        /* pro1 (24 Dec 2026): a cabin price is written only when its box was changed - an old page left open must not put an old price back */
        if (isset($_POST['fp_was']) && is_array($_POST['fp_was'])) {
            if ((float) ($_POST['fp_was']['single'] ?? -1) === $fpSingle) { $fpSingle = 0.0; }
            if ((float) ($_POST['fp_was']['double'] ?? -1) === $fpDouble) { $fpDouble = 0.0; }
        }
        // 16 Nov 2026 (BUG1): "2,200" / "₹2200" in a default-fare box is 2200, not refused or read as 2.
        foreach (['fare_to_nepal', 'fare_to_india'] as $fk) {
            if (isset($pairs[$fk])) {
                $fv = Boarding::parseRupees($pairs[$fk]);
                if (is_float($fv)) { $pairs[$fk] = (string) $fv; }
            }
        }
        $pfSaid = [];   // 16 Nov 2026 (BUG1): the flash names every seat-fare row that changed, old -> new
        try {
            /* 16 Nov 2026 (P4-4a2): the rows/cols rule is a raw JSON box. A valid
               JSON of the wrong shape made every seat read throw (booking stops),
               and a ratio change silently moved sold passengers off the berth on
               their ticket. Check the shape, then refuse a change that re-seats
               any live future booking - naming the PNRs. */
            /* 19 Nov 2026 (u3 / u4): the per-route closing clock is JSON - refuse a
               broken box instead of storing text every booking would then misread. */
            if (isset($pairs['sales_close_clock']) && trim((string) $pairs['sales_close_clock']) !== '') {
                if (!is_array(json_decode((string) $pairs['sales_close_clock'], true))) {
                    throw new InvalidArgumentException('sales_close_clock is not valid JSON (example: {"r7":{"all":"17:00","tz":"Asia/Kathmandu"}})');
                }
            }
            /* 19 Nov 2026 (TK-2): a map pin box takes a maps link or "lat,lng" - nothing else. */
            foreach (['nepal_office_map', 'india_hub_map'] as $mk) {
                if (isset($pairs[$mk]) && trim((string) $pairs[$mk]) !== ''
                    && preg_match('#^\s*(https?://\S+|-?\d{1,2}(\.\d+)?\s*[,; ]\s*-?\d{1,3}(\.\d+)?)\s*$#i', (string) $pairs[$mk]) !== 1) {
                    throw new InvalidArgumentException($mk . ': paste a Google Maps link or type "lat, lng" (example 28.0507, 81.6159)');
                }
                /* review 19 Nov: the value must give a printable QR - a long link is
                   shortened to its pin; a long link with no pin in it is refused. */
                if (isset($pairs[$mk]) && trim((string) $pairs[$mk]) !== '') {
                    if (!class_exists('Ticket')) {
                        require_once INCLUDE_PATH . '/ticket.php';
                    }
                    if (Ticket::mapLink(trim((string) $pairs[$mk])) === '') {
                        throw new InvalidArgumentException($mk . ': this link has no map pin in it and is too long for a QR. Open it in Google Maps, copy the long link from the address bar (it has @lat,lng in it), or type "lat, lng".');
                    }
                }
            }
            if (isset($pairs['seat_mode_map'])) {
                $smNew = json_decode(trim((string) $pairs['seat_mode_map']) === '' ? '{}' : (string) $pairs['seat_mode_map'], true);
                if (!is_array($smNew)) {
                    throw new InvalidArgumentException('seat_mode_map is not valid JSON');
                }
                $smOld = Settings::getArray('seat_mode_map', []);
                if ($smNew != $smOld) {
                    try {
                        Seats::assertValidModeMap($smNew);
                        $smMoved = Seats::mapChangeImpact($smNew);
                    } catch (RuntimeException $e) {
                        throw new InvalidArgumentException('seat layout rule: ' . rtrim($e->getMessage(), '.'));
                    }
                    if ($smMoved !== []) {
                        $pnrs = array_values(array_unique(array_map(static fn(array $m): string => (string) $m['pnr'], $smMoved)));
                        throw new InvalidArgumentException('the seat layout change would move ' . count($smMoved) . ' sold seat' . (count($smMoved) === 1 ? '' : 's')
                            . ' off the berth printed on the ticket (' . implode(', ', array_slice($pnrs, 0, 12)) . (count($pnrs) > 12 ? ' and ' . (count($pnrs) - 12) . ' more' : '')
                            . '). Change it only when no future booking uses the affected coach / mode');
                    }
                }
            }
            /* Sharing fare per pickup (8 Oct 2026, owner: "private / sharing anusar
               price badhauna ghataauna milos, setting bata"). Every pickup carries
               its own fare (Routes -> Pickup points) and that fare is what a
               sharing seat costs, so the default above alone changed nothing the
               customer saw. pf[<stop id>] = rupees, blank = the direction default.
               Same rule as routes.php save_stop_fares; one audit row.
               16 Nov 2026 (review): checked BEFORE Settings::setMany, written after
               it - a bad seat fare used to say "Not saved" while every other box
               of the same press had already been written. */
            $pfPlan = []; $pfBefore = []; $pfAfter = [];
            $pfPosted = is_array($_POST['pf'] ?? null) ? $_POST['pf'] : [];
            if ($pfPosted !== [] && Boarding::hasStopControls()) {
                $ids = array_values(array_filter(array_map('intval', array_keys($pfPosted))));
                $rowsPf = $ids === [] ? [] : Database::fetchAll(
                    'SELECT rs.id, rs.stop_name, rs.stop_type, rs.fare, r.route_code
                       FROM route_stops rs JOIN routes r ON r.id = rs.route_id
                      WHERE rs.id IN (' . implode(',', $ids) . ')');
                /* pf_was[<id>] = the value the page was drawn with: a box nobody
                   touched is skipped, so a fare changed meanwhile on Routes is
                   never put back by a Save here. */
                $pfWas = is_array($_POST['pf_was'] ?? null) ? $_POST['pf_was'] : null;
                foreach ($rowsPf as $row) {
                    $sid = (int) $row['id'];
                    $rawIn = trim((string) ($pfPosted[$sid] ?? ''));
                    if ($pfWas !== null && array_key_exists($sid, $pfWas) && $rawIn === trim((string) $pfWas[$sid])) { continue; }
                    $raw = Boarding::parseRupees($rawIn);   // "2,200" / "₹2200" = 2200
                    $dirLab = $row['stop_type'] === 'drop' ? 'ड्रप (फर्कने)' : 'पिकअप (जाने)';
                    if ($raw === false || ($raw !== null && ($raw < 1 || $raw > 100000))) {
                        throw new InvalidArgumentException('seat fare for ' . $row['stop_name'] . ' · ' . $dirLab . ' must be a rupee amount 1-100000, or blank for the default');
                    }
                    $new = $raw === null ? null : round($raw, 2);
                    $old = $row['fare'] !== null ? round((float) $row['fare'], 2) : null;
                    if ($new === $old) { continue; }
                    $pfPlan[$sid] = $new;
                    $pfBefore[(string) $row['stop_name'] . ' #' . $sid] = $old;
                    $pfAfter[(string) $row['stop_name'] . ' #' . $sid]  = $new;
                    $pfSaid[] = $row['stop_name'] . ' · ' . $dirLab . ' ' . $row['route_code'] . ': '
                        . ($old === null ? 'default' : inr($old)) . ' → ' . ($new === null ? 'default' : inr($new));
                }
            }
            /* 4 Sep 2026: the private-cabin prices are merged into cabin_pricing
               AFTER the generic rows are saved, so an edited cabin_pricing
               textarea and the two number fields cannot overwrite each other
               (the number fields win, as they are the curated place). */
            /* 25 Nov 2026 (mp1 tk review): a change to what the ticket prints - the ticket_*
               switches (clean layout, pay QR by country, no pay QR once paid), the map pins,
               the company / Nepal lines, the pay ids - redraws cached ticket pictures on their
               next open (as the JSON import below does), so turning a switch OFF is a rollback. */
            $tkBefore = [];
            foreach (array_keys($pairs) as $tk) {
                if (preg_match('/^(ticket_|company_|nepal_|upi_|esewa_)|^india_hub_map$/', (string) $tk) === 1) {
                    $tkBefore[(string) $tk] = json_encode(Settings::get((string) $tk));
                }
            }
            Settings::setMany($pairs);
            if ($fpSingle > 0 || $fpDouble > 0) {
                Settings::flush();
                $cp = Settings::getArray('cabin_pricing', []);
                /* 8 Oct 2026: a cabin_pricing row without a 'private' block used to
                   drop the two prices silently ("saved" but unchanged). Start from
                   the engine's own shape instead. */
                if (!isset($cp['private']) || !is_array($cp['private'])) {
                    $base = Fare::pricing();
                    $cp['private'] = is_array($base['private'] ?? null) ? $base['private'] : [];
                }
                if ($fpSingle > 0) { $cp['private']['single_1pax']['offline'] = $fpSingle; $cp['private']['single_1pax']['online'] = $fpSingle; }
                if ($fpDouble > 0) { $cp['private']['double_2pax']['offline'] = $fpDouble; $cp['private']['double_2pax']['online'] = $fpDouble; }
                Settings::set('cabin_pricing', $cp, 'json', 'pricing', true);
            }
            // The seat fares checked above (before setMany), written now.
            if ($pfPlan !== []) {
                Database::transaction(static function () use ($pfPlan): void {
                    foreach ($pfPlan as $sid => $fare) {
                        Database::update('route_stops', ['fare' => $fare], 'id = :id', ['id' => $sid]);
                    }
                });
                Boarding::flush();
                Logger::audit('route_stop.fares', 'settings', 'fares-panel', $pfBefore, $pfAfter,
                    'Pickup fares changed from Settings (' . count($pfPlan) . ' stop' . (count($pfPlan) === 1 ? '' : 's') . ')');
            }
            /* The legacy in-app "Main-point fares" override (main_fares) would win
               over fare_to_* inside Fare::dirFares(); keep it in step when it exists. */
            // pro1: only one of the two may have been changed - the other keeps its stored fare
            $fN = (float) ($pairs['fare_to_nepal'] ?? Settings::getFloat('fare_to_nepal', 0.0));
            $fI = (float) ($pairs['fare_to_india'] ?? Settings::getFloat('fare_to_india', 0.0));
            if ((isset($pairs['fare_to_nepal']) || isset($pairs['fare_to_india'])) && Settings::get('main_fares', null) !== null
                && $fN > 0 && $fI > 0) {
                Settings::set('main_fares', ['toNepal' => $fN, 'toIndia' => $fI], 'json', 'pricing', false);
            }
            Settings::flush();
            foreach ($tkBefore as $tk => $was) {
                if (json_encode(Settings::get($tk)) !== $was) {
                    Settings::touchTicketIdentity();
                    break;
                }
            }
            Seats::forgetModeMap();
            $flash = ['ok', 'Settings saved.' . ($pfSaid !== [] ? ' Seat fares changed: ' . implode('; ', $pfSaid) . '.' : '')
                . ($suSkipped !== [] ? ' 🔐 सुपर-एडमिन मात्र · Only a super-admin can change ' . implode(', ', $suSkipped) . ' — left as it was.' : '')];
        } catch (InvalidArgumentException $e) {
            // A JSON textarea with a typo: nothing was written (the bulk write
            // is one transaction), so say which key and keep the old values.
            Settings::flush();
            $flash = ['bad', 'Not saved — ' . $e->getMessage() . '. Nothing was changed; fix it and press Save again.'];
        } catch (Throwable $e) {
            /* 8 Oct 2026: a database refusal used to end in the bare 500 page, so
               the office only saw "it does not save". Say so, keep the log. */
            Settings::flush();
            Logger::error('Settings save failed: ' . $e->getMessage());
            $flash = ['bad', 'Not saved — the database refused one value (' . mb_substr($e->getMessage(), 0, 160) . '). Nothing was changed; please send this message to support.'];
        }
    }
}

$rows = Database::fetchAll('SELECT skey, svalue, stype, sgroup, label, is_public FROM settings ORDER BY sgroup, skey');
$groups = [];
foreach ($rows as $r) {
    /* fp1 (review): link keys are not configuration - never drawn here (the export already leaves them out);
       Bus Control -> Share link shows and changes them, for the logins that may share the link */
    if (str_ends_with((string) $r['skey'], '_key') && !Settings::isSecretKey((string) $r['skey'])) { continue; }
    $groups[$r['sgroup'] ?: 'general'][] = $r;
}
ksort($groups);

$boolKeys = array_values(array_map(static fn($r) => $r['skey'],
    array_filter($rows, static fn($r) => $r['stype'] === 'bool' && !$superOnly((string) $r['skey']))));   // a read-only lock switch is not posted

$csrf = Security::e(Security::csrfToken());
$k    = CSRF_TOKEN_NAME;

/* Oct 2026 redesign: each stored group gets a plain title and one sentence on
   what it controls. Unknown groups fall back to their stored name. */
$groupInfo = [
    'booking'    => ['Booking rules', 'Seat holds, limits and the discount switches every sale uses.'],
    'seat_ai'    => ['🪑 Seat AI', 'Automatic seat recommendation: on/off, rear-to-front or front-first, which deck first, groups kept together. Women-only and cabin gender rules always apply on top and cannot be switched off here.'],
    'buttons'    => ['🔘 Website buttons', 'Switch each customer-site button or pop-up ON or OFF. OFF hides it for every visitor at the next page load; nothing else changes. The office panel is not affected.'],
    'tickets'    => ['🎫 What the ticket carries', 'The QR codes on the ticket PNG / PDF (ticket check, pickup map, pay with the exact amount), the map pins they open and NPR on a Nepal sale.'],
    'gps'        => ['📍 Near-me pickup & maps', '"Use my location" on the seat page suggests the nearest pickup that has coordinates (Routes → Pickup points). The position is used once in the browser and never stored. The ticket can carry a Google Maps QR of the pickup.'],
    'marketing'  => ['📣 Marketing campaigns', 'Campaign limits and consent. With "opted in only" ON, campaigns reach only numbers recorded as opted in.'],
    'payment'    => ['Payment', 'How customers pay: UPI, eSewa, payment links and pay at boarding.'],
    'pricing'    => ['Fares (advanced)', 'Cabin prices and fare tables. Everyday fares are in "Fares & booking rules" above.'],
    'whatsapp'   => ['WhatsApp messaging', 'How tickets and notices are sent on WhatsApp (Meta Cloud API / Twilio).'],
    'aisensy'    => ['WhatsApp via AiSensy', 'The AiSensy sender used alongside or instead of the main WhatsApp line.'],
    'notify'     => ['Notifications', 'Which messages go out (ticket, reminders, office reports) and to whom.'],
    'company'    => ['Company details', 'Legal name, address, phone numbers and documents printed on tickets and chalani.'],
    'site'       => ['Website', 'What the public website shows: notices, contact numbers, features.'],
    'app'        => ['App', 'Customer app behaviour and switches.'],
    'agent'      => ['Agents', 'Agent sign-up, commission defaults and settlement.'],
    'agents'     => ['Agents', 'Agent sign-up, commission defaults and settlement.'],
    'ai'         => ['AI assistant', 'The Sahayak assistant on the website and in the office.'],
    'security'   => ['Access & security', 'Sign-in protection and who may do what.'],
    'reports'    => ['Reports', 'Scheduled office reports and what they include.'],
    'referral'   => ['Referrals', 'Customer referral rewards.'],
    'loyalty'    => ['Loyalty', 'Customer loyalty tiers and rewards.'],
    'realtime'   => ['Live updates', 'How often screens refresh seat and booking changes.'],
    'automation' => ['Automation', 'Background jobs: reminders, expiries, retries.'],
    'general'    => ['General', 'Everything else.'],
];

/* 8 Oct 2026: settings with a fixed set of answers get a dropdown instead of
   a free text box (a typo there would silently fall back to the default). */
$choiceKeys = [
    'seat_ai_row_order'    => ['rear' => 'Rear first - fill from the back of the bus towards the front', 'front' => 'Front first - front rows before back rows'],
    'seat_ai_default_deck' => ['L' => 'Lower deck first', 'U' => 'Upper deck first'],
    /* 9 Oct 2026 (Pixel / Material You themes): the owner's defaults for a
       visitor who has not picked anything in the website's Appearance sheet.
       The ids must match assets/css/themes.css (tests/theme-palette-test.php).
       10 Oct 2026: three brand looks lead the list; professional is the default
       (database/upgrade-2026-10-10-themes.sql). */
    'app_theme_palette'    => ['professional' => 'Logo Blue & Orange - the logo\'s royal blue with its orange arrow (recommended default)',
                               'whiteblue' => 'White & Blue - crisp white with the logo\'s royal blue',
                               'goldenorange' => 'Golden & Orange - the logo\'s arrow orange and container gold',
                               '' => 'S Hari brand colours (navy, royal blue, red)', 'himalaya' => 'Himalaya Blue', 'laligurans' => 'Laligurans Red',
                               'saffron' => 'Saffron', 'tulsi' => 'Tulsi Green', 'phewa' => 'Phewa Teal', 'lotus' => 'Lotus Pink',
                               'lavender' => 'Lavender Dusk', 'marigold' => 'Marigold', 'monsoon' => 'Monsoon Slate', 'everest' => 'Everest Sky',
                               'terracotta' => 'Bhaktapur Brick', 'peacock' => 'Peacock'],
    'app_ui_style'         => ['pixel' => 'Pixel - rounded, soft, Android Pixel style', 'classic' => 'Classic 3D - raised buttons and cards'],
    'app_sound_pack'       => ['pixel' => 'Pixel - new soft chimes and clicks', 'classic' => 'Classic - the original tones'],
    // 9 Oct 2026: WhatsApp routing (includes/waroute.php) and the staff reply language (includes/walocal.php).
    'wa_policy'            => ['meta_first' => 'Meta first - free replies on the Meta number inside the 24 h window, AiSensy utility template only when needed',
                               'aisensy_only' => 'AiSensy only - everything on AiSensy (as before 9 Oct 2026)',
                               'meta_only' => 'Meta only - never AiSensy (when the Meta number can send templates)'],
    'wa_staff_lang'        => ['ne' => 'Nepali', 'hi' => 'Hindi', 'en' => 'English', 'auto' => 'Follow the message'],
    'aisensy_scope'        => ['ticket_only' => 'Ticket only - AiSensy pays for a customer\'s ticket to a cold number, nothing else (saves the wallet)',
                               'all' => 'Everything - OTP, bus updates, staff notes, compose and campaigns may use AiSensy too'],
];

/* ── Settings by CATEGORY (8 Oct 2026, owner: "sabai setting milayera, ticket
   ko ek thau, agent ko ek thau, API key chuttai, WhatsApp chuttai") ──
   456 rows had grown into 30 storage groups — API keys sat under AI, notify,
   marketing and AiSensy; WhatsApp under four groups. The page now files every
   row under one of these tabs by its meaning. Display only: the stored group
   (sgroup) and every key are untouched, so nothing in the code moves. */
$cats = [
    'company'  => ['🏢', 'Company & offices', 'Legal names, addresses, phone numbers, Nepal office, counters and social links printed on tickets and chalani.'],
    'booking'  => ['🪑', 'Booking & seats', 'How seats are held and sold: limits, women-only seats, Seat AI, refunds, Quick Ticket, booking window.'],
    'fares'    => ['💰', 'Fares & offers', 'Private and sharing prices, every pickup\'s fare, discounts, offers, loyalty and referral rewards.'],
    'tickets'  => ['🎫', 'Tickets', 'What the ticket carries and how it is delivered: PDF / PNG, maps QR, border card, travel checklist.'],
    'payments' => ['💳', 'Payments', 'UPI, eSewa, pay at counter, payment proof, payment webhook and the NPR rate.'],
    'agents'   => ['🤝', 'Agents & counter', 'Agent commission, cash limits, settlement, KYC, counter desks, shifts and counter discount / seat caps.'],
    'whatsapp' => ['📲', 'WhatsApp', 'WhatsApp sending (AiSensy / Meta / Twilio), templates, the WhatsApp bot, staff menu and seat-status messages.'],
    'notify'   => ['🔔', 'Notifications & reports', 'SMS, e-mail, push, reminders, ETA alerts, office reports and the help desk.'],
    'marketing'=> ['📣', 'Marketing', 'Campaign limits, consent, AI marketing autopilot, social posting.'],
    'ai'       => ['🤖', 'AI', 'The AI assistant, provider order and models, AI watch, Passive Brain predictions.'],
    'keys'     => ['🔑', 'API keys & connections', 'Every API key, token, password and account id in one place. Keys are write-only: the stored value is never shown.'],
    'website'  => ['🌐', 'Website & app', 'What the public site shows: buttons ON/OFF, near-me pickup, language, notices, maps, sign-in, sounds and motion.'],
    'security' => ['🔒', 'Security & backup', 'Admin sign-in protection, sessions, PIN lock, backups and data checks.'],
    'other'    => ['🧩', 'Other', 'Settings not filed anywhere else.'],
];
$catOf = static function (string $key, string $group): string {
    // non-secret ids / hosts that belong with the keys
    $conn = ['aisensy_project_id', 'whatsapp_phone_id', 'whatsapp_waba_id', 'meta_page_id', 'fb_page_id', 'ig_user_id', 'telegram_channel',
             'google_client_id', 'twilio_account_sid', 'smtp_host', 'smtp_port', 'smtp_user', 'smtp_secure', 'push_vapid_public',
             'push_vapid_subject', 'ai_local_url', 'ai_local_endpoint', 'nav_engine_url', 'whatsapp_api_version'];
    if (Settings::isSecretKey($key) || in_array($key, $conn, true)) { return 'keys'; }
    $exact = [
        'tickets'  => ['whatsapp_send_pdf', 'border_card_hours', 'travel_checklist', 'ticket_maps_qr', 'email_attach_pdf', 'email_attach_ics', 'wa_ticket_number', 'border_point_name',
                       // 19 Nov 2026 (TK-1 / TK-2 / TK-5 / TK-6)
                       'ticket_pay_qr_upi', 'ticket_verify_qr', 'ticket_npr_primary', 'india_hub_map', 'nepal_office_map'],
        'booking'  => ['sales_close_clock'],
        'fares'    => ['group_discount_on', 'group_discount_percent', 'group_discount_min_seats', 'online_discount_pct', 'tax_percent', 'booking_fee',
                       'sharing_short_run_on', 'loyalty_tier_discount_on', 'loyalty_trips'],
        'agents'   => ['counter_max_discount_pct', 'counter_max_seats_per_booking', 'agent_daily_summary_enabled', 'agent_notify_enabled', 'offline_queue_on',
                       'agent_commission_percent', 'agent_target_monthly', 'commission_agent_only'],
        'company'  => ['women_helpline', 'company_whatsapp'],
        'security' => ['session_timeout_min', 'automation_log_days', 'data_audit_days_back', 'data_audit_on', 'backup_offsite_email', 'backup_offsite_on'],
        'website'  => ['default_lang', 'maintenance_mode', 'notice_text', 'contact_dial_on', 'google_ads_conversion', 'google_ads_contact_conversion'],
        'whatsapp' => ['notify_rate_minutes', 'wam_on', 'twilio_whatsapp_from', 'twilio_status_callback_url', 'twilio_webhook_url', 'admin_whatsapp', 'whatsapp_notify_admin'],
        'notify'   => ['approval_reminder_minutes', 'low_seat_threshold', 'low_seat_alert_enabled', 'eta_alert_minutes', 'eta_alert_on', 'email_enabled'],
    ];
    foreach ($exact as $c => $list) { if (in_array($key, $list, true)) { return $c; } }
    $prefix = [
        'ai_bot_' => 'ai', 'brain_' => 'ai', 'mk_' => 'marketing', 'social_' => 'marketing', 'advance_offer_' => 'fares',
        'wa_' => 'whatsapp', 'whatsapp_' => 'whatsapp', 'twilio_content_sid' => 'whatsapp', 'seat_status_wa_' => 'whatsapp', 'aisensy_' => 'whatsapp',
        'fb_' => 'whatsapp', 'messenger_' => 'whatsapp',
        'quick_ticket_' => 'booking', 'counter_' => 'agents', 'agent_' => 'agents', 'nepal_' => 'company', 'company_' => 'company',
        'sms_' => 'notify', 'smtp_' => 'notify', 'push_' => 'notify', 'reminder_' => 'notify', 'trip_' => 'notify', 'notify_' => 'notify',
        'helpdesk_' => 'notify', 'office_report_' => 'notify', 'payment_' => 'payments',
        'risk_' => 'payments', 'fraud_' => 'payments', 'pay_two_step_on' => 'payments', 'ticket_live_code_on' => 'payments', 'staffmsg_' => 'agents', 'loyalty_' => 'fares', 'referral_' => 'fares',
        'btn_' => 'website', 'nearme_' => 'website', 'nav_' => 'website', 'app_' => 'website', 'seat_ai_' => 'booking', 'gdrive_' => 'security',
        'ai_' => 'ai', 'cerebras_' => 'ai', 'grok_' => 'ai', 'gemini_' => 'ai', 'openai_' => 'ai', 'openrouter_' => 'ai', 'telegram_' => 'marketing',
    ];
    foreach ($prefix as $px => $c) { if (str_starts_with($key, $px)) { return $c; } }
    $byGroup = [
        'company' => 'company', 'trust' => 'company', 'booking' => 'booking', 'general' => 'booking', 'seats' => 'booking', 'seat_ai' => 'booking',
        'realtime' => 'booking', 'pricing' => 'fares', 'referral' => 'fares', 'loyalty' => 'fares', 'payment' => 'payments',
        'agent' => 'agents', 'agents' => 'agents', 'whatsapp' => 'whatsapp', 'aisensy' => 'whatsapp', 'notify' => 'notify',
        'reports' => 'notify', 'automation' => 'notify', 'helpdesk' => 'notify', 'marketing' => 'marketing', 'ai' => 'ai',
        'site' => 'website', 'app' => 'website', 'buttons' => 'website', 'gps' => 'website', 'maps' => 'website', 'customers' => 'website',
        'performance' => 'website', 'integrations' => 'keys', 'security' => 'security', 'backup' => 'security',
    ];
    return $byGroup[$group] ?? 'other';
};

/* ── Settings JSON import / restore (16 Nov 2026, P4-6e) — the pair of ?export=json ──
   SUPER-ADMIN only. Upload the exported file (max 2 MB) → a preview of every settings
   key whose value would change (old → new); nothing is written yet. Never imported:
   secrets (Settings::isSecretKey), the "API keys & connections" rows and *_key link
   keys (the export leaves them out too), the seat layout rule (its own sold-seat check
   lives in the Save path above), the app's own state rows, a key this app does not
   have, and everything in the file that is not a settings row (routes, stops, coupons
   are listed as "not imported"). "Apply" takes a one-shot token: the plan leaves the
   session BEFORE anything is written, so a reload cannot apply it twice. Each ticked
   row goes through Settings::set and is audited settings.import with its old value,
   plus one settings.import_summary row holding every old value - undo by hand. */
$impView = null;   // the preview drawn above the categories
$impSkip = static function (string $key, ?array $row) use ($catOf): string {
    if ($row === null) {
        return 'यो app मा छैन · not a setting of this app';
    }
    if (Settings::isSecretKey($key)) {
        return 'गोप्य · secret — never imported';
    }
    if (str_ends_with($key, '_key') || $catOf($key, (string) ($row['sgroup'] ?: 'general')) === 'keys') {
        return 'API key / connection — set by hand';
    }
    if ($key === 'seat_mode_map') {
        return 'सिट लेआउट नियम · seat layout rule — change it in Booking & seats (it checks sold seats)';
    }
    if (in_array($key, ['ticket_identity_changed_at', 'office_report_last', 'daily_schedule_last_run', 'ap_worker_seen'], true)
        || preg_match('/(_last_run|_last|_seen|_state|_changed_at|_cursor)$/', $key) === 1) {
        return 'app को आफ्नै अवस्था · written by the app itself';
    }
    return '';
};
/* The value as the settings row stores it (null = not a valid value of that type), so
   "15" and "15.0", or two spellings of the same JSON, are not shown as a change. */
$impNorm = static function (string $type, mixed $v): ?string {
    if ($v === null) {
        return null;
    }
    switch (Settings::safeType($type)) {
        case 'bool':
            if (is_bool($v)) { return $v ? '1' : '0'; }
            if (!is_scalar($v)) { return null; }
            $s = strtolower(trim((string) $v));
            return in_array($s, ['1', 'true', 'yes', 'on'], true) ? '1' : (in_array($s, ['0', 'false', 'no', 'off', ''], true) ? '0' : null);
        case 'int':
            if (is_int($v)) { return (string) $v; }
            if (is_float($v)) { return is_finite($v) && floor($v) === $v && abs($v) < 1e15 ? (string) (int) $v : null; }
            return is_string($v) && preg_match('/^\s*-?\d{1,15}\s*$/', $v) === 1 ? (string) (int) trim($v) : null;
        case 'float':
            if (is_int($v) || is_float($v) || (is_string($v) && is_numeric(trim($v)))) {
                $f = (float) (is_string($v) ? trim($v) : $v);
                return is_finite($f) ? (string) $f : null;
            }
            return null;
        case 'json':
            try {
                $d = is_string($v) ? Settings::decodeJsonLayers($v) : $v;
            } catch (InvalidArgumentException $e) {
                return null;
            }
            $j = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return $j === false ? null : $j;
        default:
            return is_scalar($v) ? (is_bool($v) ? ($v ? '1' : '0') : (string) $v) : null;
    }
};
$impShow = static function (?string $v, string $type): string {
    if ($v === null) {
        return '— (खाली · empty)';
    }
    if ($type === 'bool') {
        return $v === '1' ? 'ON' : 'OFF';
    }
    if ($v === '') {
        return '"" (खाली · blank)';
    }
    return mb_strlen($v) > 140 ? mb_substr($v, 0, 140) . '…' : $v;
};
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['import_act'])) {
    $impAct = is_string($_POST['import_act']) ? $_POST['import_act'] : '';   // review: an array here was a 500 (warnings throw)
    $curRows = [];
    foreach ($rows as $r) { $curRows[(string) $r['skey']] = $r; }
    if (!Auth::isSuperadmin()) {
        $flash = ['bad', 'सेटिङ आयात सुपर-एडमिनले मात्र गर्न मिल्छ · Only the super-admin can import settings. Nothing was changed.'];
    } elseif (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again. Nothing was changed.'];
    } elseif ($impAct === 'cancel') {
        unset($_SESSION['settings_import']);
        $flash = ['ok', '✖ आयात रद्द · Import cancelled — nothing was changed.'];
    } elseif ($impAct === 'preview') {
        unset($_SESSION['settings_import']);
        $f   = is_array($_FILES['import_json'] ?? null) ? $_FILES['import_json'] : null;
        $err = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
        $raw = null;
        if ($f === null || $err === UPLOAD_ERR_NO_FILE) {
            $flash = ['bad', 'Choose the exported .json file first (⬇ Export settings).'];
        } elseif (in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int) ($f['size'] ?? 0) > 2 * 1024 * 1024) {
            $flash = ['bad', 'File too large — the settings file may be at most 2 MB. Nothing was changed.'];
        } elseif ($err !== UPLOAD_ERR_OK) {
            $flash = ['bad', 'Upload failed (error ' . $err . '). Nothing was changed.'];
        } else {
            $raw = @file_get_contents((string) $f['tmp_name'], false, null, 0, 2 * 1024 * 1024 + 1);
            if (!is_string($raw) || strlen($raw) > 2 * 1024 * 1024) {
                $raw = null;
                $flash = ['bad', 'The file could not be read, or it is over 2 MB. Nothing was changed.'];
            }
        }
        $doc = null;
        if ($raw !== null) {
            $doc = json_decode(str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw, true, 64);
            if (!is_array($doc) || !is_array($doc['settings'] ?? null) || array_is_list($doc)) {
                $doc = null;
                $flash = ['bad', 'This is not a settings file from “⬇ Export settings (JSON)” — no "settings" list in it. Nothing was changed.'];
            } elseif (count($doc['settings']) > 5000) {
                $doc = null;
                $flash = ['bad', 'The file lists over 5,000 settings — not an export of this app. Nothing was changed.'];
            }
        }
        if ($doc !== null) {
            // the export's list of rows, or a plain {"key": value} map
            $pairs = [];
            if (array_is_list($doc['settings'])) {
                foreach ($doc['settings'] as $it) {
                    if (is_array($it) && is_string($it['skey'] ?? null)) {
                        $pairs[] = [$it['skey'], array_key_exists('svalue', $it) ? $it['svalue'] : null, array_key_exists('svalue', $it)];
                    }
                }
            } else {
                foreach ($doc['settings'] as $sk => $sv) { $pairs[] = [(string) $sk, $sv, true]; }
            }
            $plan = []; $change = []; $refused = []; $same = 0; $seen = [];
            foreach ($pairs as [$key, $val, $has]) {
                $key = mb_substr(trim($key), 0, 100);
                if ($key === '') { continue; }
                if (isset($seen[$key])) { $refused[] = [$key, 'file मा दुई पटक · listed twice in the file']; continue; }
                $seen[$key] = true;
                $row = $curRows[$key] ?? null;
                $why = $impSkip($key, $row);
                if ($why === '' && (!$has || $val === null)) {
                    $why = 'file मा मान छैन · no value in the file';
                }
                $type = $row !== null ? Settings::safeType((string) $row['stype']) : 'string';
                $new  = $why === '' ? $impNorm($type, $val) : null;
                if ($why === '' && $new === null) {
                    $why = 'मान मिलेन · not a valid ' . $type . ' value';
                }
                if ($why !== '') {
                    $refused[] = [$key, $why];
                    continue;
                }
                $oldRaw = $row['svalue'] !== null ? (string) $row['svalue'] : null;
                $oldN   = $oldRaw === null ? null : ($impNorm($type, $oldRaw) ?? $oldRaw);
                if ($oldN === $new) {
                    $same++;
                    continue;
                }
                $plan[$key]   = ['type' => $type, 'old' => $oldRaw, 'new' => $new];
                $change[$key] = ['label' => mb_substr((string) ($row['label'] ?: ucwords(str_replace('_', ' ', $key))), 0, 90), 'type' => $type,
                                 'old' => $impShow($oldN, $type), 'new' => $impShow($new, $type)];
            }
            $other = [];
            foreach ($doc as $top => $part) {
                if (!in_array((string) $top, ['settings', 'exported_at', 'app', 'by', 'note'], true)) {
                    $other[] = [(string) $top, is_array($part) ? count($part) : 1];
                }
            }
            $fileName = mb_substr((string) preg_replace('/[^\w.\- ]+/u', '', basename((string) ($f['name'] ?? 'settings.json'))), 0, 80);
            $token    = bin2hex(random_bytes(16));
            if ($plan !== []) {
                $_SESSION['settings_import'] = ['token' => $token, 'at' => time(), 'file' => $fileName, 'sha' => substr(hash('sha256', (string) $raw), 0, 16), 'rows' => $plan];
            }
            $impView = ['file' => $fileName, 'token' => $token, 'change' => $change, 'same' => $same, 'refused' => $refused, 'other' => $other,
                        'exported_at' => is_scalar($doc['exported_at'] ?? null) ? (string) $doc['exported_at'] : '',
                        'by' => is_scalar($doc['by'] ?? null) ? (string) $doc['by'] : ''];
            Logger::audit('settings.import_preview', 'settings', 'json', null,
                ['file' => $fileName, 'would_change' => array_keys($plan), 'same' => $same, 'refused' => count($refused), 'not_settings' => $other],
                'Settings JSON import previewed (nothing written)');
        }
    } elseif ($impAct === 'apply') {
        $p = $_SESSION['settings_import'] ?? null;
        unset($_SESSION['settings_import']);   // one shot: a reload or a second press finds nothing to apply
        if (!is_array($p) || !is_string($p['token'] ?? null) || !is_string($_POST['import_token'] ?? null) || !hash_equals($p['token'], $_POST['import_token'])) {
            $flash = ['bad', 'This import was already applied, cancelled or replaced by a newer preview — upload the file again to see what would change. Nothing was changed now.'];
        } elseif ((int) ($p['at'] ?? 0) < time() - 900) {
            $flash = ['bad', 'The preview is older than 15 minutes — upload the file again. Nothing was changed.'];
        } else {
            $ticked = array_values(array_unique(array_map('strval', array_filter((array) ($_POST['imp'] ?? []), 'is_string'))));
            Settings::flush();
            $fresh = [];
            foreach (Database::fetchAll('SELECT skey, svalue, stype, sgroup FROM settings') as $r) { $fresh[(string) $r['skey']] = $r; }
            $todo = []; $skipped = [];
            foreach ((array) ($p['rows'] ?? []) as $key => $pl) {
                $key = (string) $key;
                if (!in_array($key, $ticked, true)) { continue; }
                $row = $fresh[$key] ?? null;
                if ($impSkip($key, $row) !== '') { $skipped[$key] = 'not importable'; continue; }
                $cur = $row['svalue'] !== null ? (string) $row['svalue'] : null;
                if ($cur !== ($pl['old'] ?? null)) { $skipped[$key] = 'changed since the preview'; continue; }
                $type = Settings::safeType((string) $row['stype']);
                $new  = $impNorm($type, $pl['new'] ?? null);
                if ($new === null) { $skipped[$key] = 'not a valid ' . $type . ' value'; continue; }
                $todo[$key] = ['type' => $type, 'group' => (string) ($row['sgroup'] ?: 'general'), 'old' => $cur, 'new' => $new];
            }
            if ($todo === []) {
                $flash = ['bad', 'Nothing was imported — ' . ($ticked === [] ? 'no row was ticked.' : 'every ticked row changed since the preview or cannot be imported (' . implode(', ', array_keys($skipped)) . ').')];
            } else {
                try {
                    Database::transaction(static function () use ($todo): void {
                        foreach ($todo as $key => $t) {
                            Settings::set($key, $t['type'] === 'bool' ? $t['new'] === '1' : $t['new'], $t['type'], $t['group']);
                        }
                    });
                    $src = 'Settings JSON import from ' . (string) ($p['file'] ?? '') . ' (sha256 ' . (string) ($p['sha'] ?? '') . ')';
                    foreach ($todo as $key => $t) {
                        Logger::audit('settings.import', 'settings', $key, ['value' => $t['old']], ['value' => $t['new']], $src);
                    }
                    $sumOld = array_map(static fn(array $t): ?string => $t['old'], $todo);
                    $sumNew = array_map(static fn(array $t): string => $t['new'], $todo);
                    /* the legacy "main-point fares" override wins over fare_to_* (Fare::dirFares) - kept in
                       step as the Save path does, unless the file carried main_fares itself */
                    $impFares = array_intersect(['fare_to_nepal', 'fare_to_india'], array_keys($todo));
                    if ($impFares !== [] && !isset($todo['main_fares']) && Settings::get('main_fares', null) !== null) {
                        Settings::flush();
                        $fN = Settings::getFloat('fare_to_nepal', 0.0);
                        $fI = Settings::getFloat('fare_to_india', 0.0);
                        if ($fN > 0 && $fI > 0) {
                            $sumOld['main_fares'] = (string) ($fresh['main_fares']['svalue'] ?? '');
                            Settings::set('main_fares', ['toNepal' => $fN, 'toIndia' => $fI], 'json', 'pricing', false);
                            $sumNew['main_fares'] = (string) json_encode(['toNepal' => $fN, 'toIndia' => $fI]);
                        }
                    }
                    // company / ticket wording changed: cached ticket pictures redraw on their next open
                    foreach (array_keys($todo) as $key) {
                        if (in_array($catOf($key, $todo[$key]['group']), ['company', 'tickets'], true)) {
                            Settings::touchTicketIdentity();
                            break;
                        }
                    }
                    Logger::audit('settings.import_summary', 'settings', 'json', ['values' => $sumOld],
                        ['values' => $sumNew, 'file' => (string) ($p['file'] ?? ''), 'sha' => (string) ($p['sha'] ?? ''), 'skipped' => $skipped],
                        'Settings JSON import: ' . count($todo) . ' applied, ' . count($skipped) . ' skipped (old values kept here)');
                    Settings::flush();
                    Seats::forgetModeMap();
                    $names = array_keys($todo);
                    $flash = ['ok', '✅ ' . count($todo) . ' setting' . (count($todo) === 1 ? '' : 's') . ' imported from ' . (string) ($p['file'] ?? 'the file') . ': '
                        . implode(', ', array_slice($names, 0, 30)) . (count($names) > 30 ? ' and ' . (count($names) - 30) . ' more' : '') . '.'
                        . ($skipped !== [] ? ' Skipped: ' . implode('; ', array_map(static fn(string $k, string $w): string => $k . ' (' . $w . ')', array_keys($skipped), $skipped)) . '.' : '')
                        . ' Every old value is in the Activity log (settings.import).'];
                    // the page below shows the new values
                    $rows = Database::fetchAll('SELECT skey, svalue, stype, sgroup, label, is_public FROM settings ORDER BY sgroup, skey');
                    $groups = [];
                    foreach ($rows as $r) {
                        if (str_ends_with((string) $r['skey'], '_key') && !Settings::isSecretKey((string) $r['skey'])) { continue; }   // fp1: link keys are never drawn
                        $groups[$r['sgroup'] ?: 'general'][] = $r;
                    }
                    ksort($groups);
                    $boolKeys = array_values(array_map(static fn($r) => $r['skey'], array_filter($rows, static fn($r) => $r['stype'] === 'bool' && !$superOnly((string) $r['skey']))));
                } catch (Throwable $e) {
                    Settings::flush();
                    Logger::error('Settings import failed: ' . $e->getMessage());
                    $flash = ['bad', 'Not imported — the database refused one value (' . mb_substr($e->getMessage(), 0, 160) . '). Nothing was changed.'];
                }
            }
        }
    }
}

/* ── Settings JSON export (16 Nov 2026, P4-6d) ──
   A portable copy of the configuration: settings rows WITHOUT any secret
   (Settings::isSecretKey) and without the "API keys & connections" rows
   (ids, hosts, endpoints), plus routes, route_stops and coupons. Read-only,
   for the people who may change settings, and audited. */
if (($_GET['export'] ?? '') === 'json') {
    if (!$canEdit) {
        http_response_code(403);
        exit('Your role cannot export settings. / तपाईंको भूमिकाले सेटिङ निर्यात गर्न मिल्दैन।');
    }
    $exp = ['exported_at' => date('c'), 'app' => APP_NAME, 'by' => (string) ($admin['username'] ?? ''),
            'note' => 'Secrets and API keys / connection ids are left out on purpose.',
            'settings' => [], 'routes' => [], 'route_stops' => [], 'coupons' => []];
    $expSkipped = 0;
    foreach ($rows as $r) {
        $key = (string) $r['skey'];
        // *_key rows are link keys (chalani_public_key opens the public passenger chalani) - not configuration
        if (Settings::isSecretKey($key) || str_ends_with($key, '_key')
            || $catOf($key, (string) ($r['sgroup'] ?: 'general')) === 'keys') { $expSkipped++; continue; }
        $exp['settings'][] = ['skey' => $key, 'svalue' => $r['svalue'], 'stype' => $r['stype'], 'sgroup' => $r['sgroup'],
                              'label' => $r['label'], 'is_public' => (int) $r['is_public']];
    }
    // crew_phone is a person's number, not configuration
    $exp['routes'] = Database::fetchAll(
        'SELECT id, route_code, from_city, to_city, bus_id, coach_type, path_id, dep_time, arr_time, day_offset, duration_text,
                distance_km, base_fare, amenities, is_active, sort_order FROM routes ORDER BY id');
    $exp['route_stops'] = Database::fetchAll('SELECT * FROM route_stops ORDER BY route_id, stop_type, sort_order, id');
    try {
        $exp['coupons'] = Database::fetchAll('SELECT * FROM coupons ORDER BY id');
    } catch (Throwable $e) {
        $exp['coupons'] = [];
    }
    Logger::audit('settings.export', 'settings', 'json', null,
        ['settings' => count($exp['settings']), 'left_out_secret_or_key' => $expSkipped, 'routes' => count($exp['routes']),
         'route_stops' => count($exp['route_stops']), 'coupons' => count($exp['coupons'])],
        'Settings JSON exported');
    $json = json_encode($exp, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="shg-settings-' . date('Ymd-His') . '.json"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $json === false ? '{}' : $json;
    exit;
}
/* Sub-heading inside a category: what that slice means THERE (a WhatsApp
   key stored under "ai" is a WhatsApp-bot setting, not an AI-assistant one). */
$subTitle = [
    'keys'     => ['ai' => 'AI provider keys & models', 'aisensy' => 'AiSensy (WhatsApp) keys', 'whatsapp' => 'Meta WhatsApp Cloud API', 'notify' => 'SMS · e-mail · push · Twilio',
                   'marketing' => 'Facebook · Instagram · Telegram', 'automation' => 'Off-site backup', 'maps' => 'Maps / navigation server', 'integrations' => 'Google sign-in', 'payment' => 'Payment webhook'],
    'whatsapp' => ['ai' => 'WhatsApp bot & AI on WhatsApp', 'notify' => 'WhatsApp ticket delivery', 'aisensy' => 'AiSensy sender', 'whatsapp' => 'WhatsApp messaging & staff menu', 'reports' => 'Office WhatsApp alerts'],
    'fares'    => ['booking' => 'Discounts, tax & booking fee', 'pricing' => 'Offers & fare tables'],
    'ai'       => ['booking' => 'Bot answers & Passive Brain'],
    'agents'   => ['booking' => 'Counter caps', 'automation' => 'Agent messages', 'pricing' => 'Commission & targets', 'agent' => 'Agent & counter rules'],
    'tickets'  => ['tickets' => 'QR codes, map pins & NPR on the ticket', 'notify' => 'Ticket delivery', 'automation' => 'Ticket e-mail', 'whatsapp' => 'Ticket on WhatsApp', 'site' => 'Travel checklist', 'booking' => 'Border card', 'gps' => 'Pickup map on the ticket'],
    'notify'   => ['automation' => 'Automation & alerts', 'reports' => 'Office reports', 'helpdesk' => 'Help desk'],
    'company'  => ['site' => 'Company WhatsApp', 'trust' => 'Women helpline'],
    'security' => ['automation' => 'Data checks & off-site backup', 'booking' => 'Sessions'],
];
$byCat = [];
foreach ($groups as $g => $items) {
    foreach ($items as $r) {
        $c = $catOf((string) $r['skey'], (string) $g);
        $byCat[$c][$g][] = $r;
    }
}
/* The keys the two curated panels (Fares, Agent rules) show instead of the
   generic table — the same lists as $fpKeys / $arKeys further down. */
$curatedKeys = ['fare_to_nepal', 'fare_to_india', 'max_seats_per_booking', 'counter_max_seats_per_booking', 'counter_max_discount_pct',
                'agent_commission_mode', 'agent_flat_direct', 'agent_flat_joint', 'agent_commission_percent',
                'agent_advance_max', 'agent_advance_recover_pct', 'agent_payout_min', 'agent_settlement_due_days', 'agent_settle_reminder_days',
                'agent_cash_limit_enforce', 'agent_kyc_required', 'agent_notify_settlement', 'agent_cash_limit_default', 'agent_daily_booking_limit',
                'agent_credit_block_on', 'agent_credit_limit_default', 'agent_credit_warn_pct'];
$catCount = [];
foreach ($cats as $c => $_) {
    $n = 0;
    foreach ($byCat[$c] ?? [] as $its) {
        foreach ($its as $r) { if (!in_array((string) $r['skey'], $curatedKeys, true)) { $n++; } }
    }
    $catCount[$c] = $n;
}
// the curated panels: Fares (its fpKeys + the two private-cabin prices) and Agent rules (the rest of fpKeys)
$fareFp = array_intersect($curatedKeys, ['fare_to_nepal', 'fare_to_india', 'max_seats_per_booking', 'counter_max_seats_per_booking', 'counter_max_discount_pct']);
$catCount['fares']  += count($fareFp) + 2;
$catCount['agents'] += count($curatedKeys) - count($fareFp);
$catCount = array_filter($catCount, static fn(int $n, string $c): bool => $n > 0 || in_array($c, ['fares', 'agents'], true), ARRAY_FILTER_USE_BOTH);

/* 12 Nov 2026 (mg12, owner: "setting ma dherai option chhariyeko chha — eutai
   ma merge; WhatsApp, Messenger, AI message ra WhatsApp API eutai thau ma"):
   the 14 categories fold into FIVE. Display only — no key moves. Every API
   key goes with the thing it belongs to (a WhatsApp / AI / SMS key sits in
   Messages & AI beside its switches, not on a separate "keys" tab). */
$bigs = [
    'messages' => ['💬', 'Messages & AI · म्यासेज र AI', 'WhatsApp, WhatsApp API, Messenger, AI answers, SMS / e-mail, alerts and marketing — with their API keys.'],
    'tickets'  => ['🎫', 'Tickets & fares · टिकट र भाडा', 'Booking rules, seats, fares, offers, what the ticket carries, payments.'],
    'agents'   => ['🤝', 'Agents & counter · एजेन्ट', 'Commission, cash limits, settlement, KYC, counter desks.'],
    'company'  => ['🏢', 'Company & website · कम्पनी', 'Names, addresses, phones, what the public site and app show.'],
    'security' => ['🔒', 'Security & backup · सुरक्षा', 'Sign-in protection, sessions, lock, backups, data checks.'],
];
$bigOf = ['company' => 'company', 'website' => 'company', 'booking' => 'tickets', 'fares' => 'tickets', 'tickets' => 'tickets', 'payments' => 'tickets',
          'agents' => 'agents', 'whatsapp' => 'messages', 'notify' => 'messages', 'marketing' => 'messages', 'ai' => 'messages', 'keys' => 'messages',
          'security' => 'security', 'other' => 'security'];
$bigFor = static function (string $cat, string $group) use ($bigOf): string {
    if ($cat === 'keys') {
        return match (true) {
            in_array($group, ['payment', 'payments'], true) => 'tickets',
            in_array($group, ['maps', 'integrations', 'site', 'app', 'gps'], true) => 'company',
            in_array($group, ['automation', 'security', 'backup'], true) => 'security',
            default => 'messages',
        };
    }
    return $bigOf[$cat] ?? 'security';
};
$bigCount = array_fill_keys(array_keys($bigs), 0);
foreach ($byCat as $c => $gs) {
    foreach ($gs as $g => $its) {
        foreach ($its as $r) {
            if (!in_array((string) $r['skey'], $curatedKeys, true)) { $bigCount[$bigFor((string) $c, (string) $g)]++; }
        }
    }
}
$bigCount['tickets'] += count($fareFp) + 2;
$bigCount['agents']  += count($curatedKeys) - count($fareFp);
/* the pages that go with Messages & AI — shown on that tab, only the ones this login's menu has */
$setNav = [];
foreach (admin_nav() as $nv) { $setNav[(string) ($nv['href'] ?? '')] = true; }
$msgApps = array_filter([
    'wa-manager.php' => '📲 WhatsApp Manager', 'wa-inbox.php' => '💬 Inbox', 'wa-templates.php' => '🧩 Templates', 'wa-outbox.php' => '📤 Outbox',
    'facebook.php' => '📘 Messenger AI', 'ai-brain.php' => '🤖 One AI', 'ai-activity.php' => '🧠 AI activity', 'messages-log.php' => '🗒️ Logs',
], static fn(string $k): bool => isset($setNav[$k]), ARRAY_FILTER_USE_KEY);

admin_header('Settings', 'settings');

if ($flash !== null) { echo '<div class="flash ' . $flash[0] . '">' . Security::e($flash[1]) . '</div>'; }
if (!$canEdit) { echo '<div class="flash bad">Your role can view settings but not change them.</div>'; }

$ceoPhoto = dirname(__DIR__) . '/assets/img/ceo.jpg';
?>
<?php if ($impView !== null): /* 16 Nov 2026 (P4-6e): the import preview - outside the category tabs, always shown */ ?>
<div class="panel imp-panel" id="importPreview">
  <h2>⬆ आयात पूर्वावलोकन · Import preview <small class="muted"><?= Security::e($impView['file']) ?></small></h2>
  <p class="muted imp-lede">
    <?php if ($impView['exported_at'] !== '' || $impView['by'] !== ''): ?>Exported <?= Security::e($impView['exported_at']) ?><?= $impView['by'] !== '' ? ' by ' . Security::e($impView['by']) : '' ?>. <?php endif; ?>
    <b>Nothing has changed yet.</b> <?= count($impView['change']) ?> setting<?= count($impView['change']) === 1 ? '' : 's' ?> would change · <?= (int) $impView['same'] ?> already the same · <?= count($impView['refused']) ?> not imported.
    Each applied row is written to the Activity log (settings.import) with its old value, so it can be put back by hand.
  </p>
  <?php if ($impView['change'] !== []): ?>
  <form method="post" id="impApply">
    <input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>">
    <input type="hidden" name="import_act" value="apply">
    <input type="hidden" name="import_token" value="<?= Security::e($impView['token']) ?>">
    <label class="imp-all"><input type="checkbox" id="impAll" checked> सबै छान्नुहोस् · Tick all (<?= count($impView['change']) ?>)</label>
    <ul class="imp-list">
      <?php foreach ($impView['change'] as $ik => $ic): ?>
      <li><label>
        <input type="checkbox" name="imp[]" value="<?= Security::e((string) $ik) ?>" checked>
        <span class="imp-k"><b><?= Security::e($ic['label']) ?></b> <code><?= Security::e((string) $ik) ?></code></span>
        <span class="imp-v"><s><?= Security::e($ic['old']) ?></s> → <b><?= Security::e($ic['new']) ?></b></span>
      </label></li>
      <?php endforeach; ?>
    </ul>
    <div class="imp-btns">
      <button class="btn" type="submit">✅ टिक गरेका लागू गर्नुहोस् · Apply ticked</button>
    </div>
  </form>
  <form method="post" class="imp-btns">
    <input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>">
    <input type="hidden" name="import_act" value="cancel">
    <button class="btn ghost" type="submit">✖ रद्द · Cancel</button>
  </form>
  <?php else: ?>
  <p><b>केही बदल्नु पर्दैन · Nothing to change</b> — every setting this file may import already has the same value.</p>
  <?php endif; ?>
  <?php if ($impView['refused'] !== [] || $impView['other'] !== []): ?>
  <details class="imp-not">
    <summary>आयात नहुने · Not imported (<?= count($impView['refused']) + count($impView['other']) ?>)</summary>
    <ul>
      <?php foreach ($impView['other'] as [$on, $oc]): ?>
      <li><code><?= Security::e($on) ?></code> — <?= (int) $oc ?> row<?= $oc === 1 ? '' : 's' ?> · settings मात्र आयात हुन्छ · not imported (only settings rows are)</li>
      <?php endforeach; ?>
      <?php foreach ($impView['refused'] as [$rk, $rw]): ?>
      <li><code><?= Security::e($rk) ?></code> — <?= Security::e($rw) ?></li>
      <?php endforeach; ?>
    </ul>
  </details>
  <?php endif; ?>
</div>
<script>
(function () {
  var all = document.getElementById('impAll'), f = document.getElementById('impApply');
  if (!all || !f) return;
  var boxes = function () { return Array.prototype.slice.call(f.querySelectorAll('input[name="imp[]"]')); };
  all.addEventListener('change', function () { boxes().forEach(function (b) { b.checked = all.checked; }); });
  f.addEventListener('submit', function (e) {
    var n = boxes().filter(function (b) { return b.checked; }).length;
    if (!n) { e.preventDefault(); alert('कम्तीमा एउटा टिक गर्नुहोस् · Tick at least one setting.'); return; }
    if (!confirm(n + ' setting(s) will be overwritten now. Continue?')) { e.preventDefault(); return; }
    var btn = f.querySelector('button[type=submit]'); if (btn) btn.disabled = true;
  });
})();
</script>
<?php endif; ?>
<style>
.imp-up { margin-top: 2px; }
.imp-up > summary { cursor: pointer; font-weight: 700; font-size: 13.5px; color: var(--royal); min-height: 32px; display: flex; align-items: center; }
.imp-up form { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 6px 0; }
.imp-up input[type=file] { max-width: 100%; font-size: 14px; }
.imp-up small { display: block; font-size: 12px; line-height: 1.45; }
.imp-panel { border-left: 4px solid var(--warning, #b7791f); }
.imp-lede { font-size: 13px; line-height: 1.5; margin: -4px 0 10px; }
.imp-all { display: inline-flex; gap: 8px; align-items: center; font-weight: 700; font-size: 13.5px; min-height: 40px; }
.imp-list { list-style: none; margin: 6px 0 10px; padding: 0; display: grid; gap: 6px; }
.imp-list label { display: grid; grid-template-columns: 24px minmax(0, 1fr); gap: 2px 8px; align-items: start; padding: 8px 10px; border: 1px solid var(--line); border-radius: 10px; cursor: pointer; }
.imp-list input[type=checkbox] { width: 20px; height: 20px; margin: 2px 0 0; grid-row: 1 / span 2; }
.imp-k { font-size: 13.5px; overflow-wrap: anywhere; }
.imp-k code { font-size: 11.5px; color: var(--muted); }
.imp-v { font-size: 13px; overflow-wrap: anywhere; font-family: ui-monospace, monospace; }
.imp-v s { color: var(--muted); }
.imp-btns { display: flex; gap: 8px; flex-wrap: wrap; margin: 0 0 8px; }
.imp-btns .btn { min-height: 44px; }
.imp-not summary { cursor: pointer; font-weight: 700; font-size: 13px; min-height: 36px; display: flex; align-items: center; }
.imp-not ul { margin: 6px 0 0; padding-left: 18px; font-size: 12.5px; line-height: 1.5; overflow-wrap: anywhere; }
</style>
<nav class="sg set-jump" aria-label="Settings categories">
  <p class="set-lede"><b><?= count($rows) ?> settings</b> in <?= count($bigs) ?> groups. Pick a category, or search. Changes apply after <b>Save all settings</b> (one button, saves every category); the page then confirms with “Settings saved.”</p>
  <input type="search" id="setSearch" class="set-search" placeholder="🔍 Search a setting — e.g. fare, upi, whatsapp, key, women, ticket…" autocomplete="off" aria-label="Search settings">
  <div class="set-cats" role="tablist">
    <?php foreach ($bigs as $c => $bi): ?>
      <button type="button" class="set-cat-btn" role="tab" data-cat="<?= Security::e($c) ?>">
        <span class="sc-ic" aria-hidden="true"><?= $bi[0] ?></span>
        <span class="sc-t"><?= Security::e($bi[1]) ?> <em><?= (int) $bigCount[$c] ?></em></span>
        <small><?= Security::e($bi[2]) ?></small>
      </button>
    <?php endforeach; ?>
  </div>
  <?php if ($canEdit): ?>
  <p class="set-lede" style="margin-top:-2px"><a href="settings.php?export=json" download>⬇ सेटिङ निर्यात · Export settings (JSON)</a> <span class="muted">— settings, routes, stops and coupons; secrets and API keys are left out.</span></p>
  <?php endif; ?>
  <?php if ($canEdit && Auth::isSuperadmin()): /* 16 Nov 2026 (P4-6e): the pair of the export, super-admin only */ ?>
  <details class="imp-up">
    <summary>⬆ सेटिङ आयात · Import settings (JSON)</summary>
    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>">
      <input type="hidden" name="import_act" value="preview">
      <input type="file" name="import_json" accept="application/json,.json" required aria-label="Exported settings file (.json)">
      <button type="submit" class="btn btn-sm">पूर्वावलोकन · Preview</button>
    </form>
    <small class="muted">A file from “Export settings” (max 2 MB). You first see every setting that would change, old → new; nothing is written until you press Apply. Never imported: secrets, API keys / connections, the seat layout rule, the app’s own state, routes, stops and coupons.</small>
  </details>
  <?php endif; ?>
  <?php if ($msgApps !== []): ?>
  <div class="set-apps set-in" data-cat="messages" data-big="messages">
    <?php foreach ($msgApps as $href => $lab): ?><a href="/admin/<?= Security::e($href) ?>"><?= Security::e($lab) ?></a><?php endforeach; ?>
  </div>
  <?php endif; ?>
</nav>

<!-- ── CEO / Brand Photo Upload ── -->
<?php if ($canEdit): ?>
<div class="panel set-in" data-cat="company" style="border-left:4px solid #F07C1F">
  <h2>📸 CEO / Brand Photo</h2>
  <p class="muted" style="font-size:13px;margin-bottom:14px">
    This photo appears on the app splash screen and the agent/admin login page.
    Upload a clear portrait photo (JPG/PNG/WebP, max 5 MB). It is saved as
    <code>assets/img/ceo.jpg</code> — a hard refresh clears the browser cache.
  </p>
  <div style="display:flex;align-items:center;gap:20px;flex-wrap:wrap">
    <?php if (file_exists($ceoPhoto)): ?>
      <img src="/assets/img/ceo.jpg?t=<?= filemtime($ceoPhoto) ?>" alt="CEO"
           style="width:80px;height:80px;border-radius:50%;object-fit:cover;object-position:center top;
                  border:3px solid #F07C1F;box-shadow:0 4px 14px rgba(0,0,0,.2)">
    <?php else: ?>
      <div style="width:80px;height:80px;border-radius:50%;background:#F0F4FF;border:2px dashed #ccc;
                  display:flex;align-items:center;justify-content:center;font-size:28px">👤</div>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>">
      <input type="file" name="ceo_photo" accept="image/jpeg,image/png,image/webp" required
             style="font-size:14px">
      <button type="submit" class="btn btn-ok btn-sm">Upload Photo</button>
    </form>
  </div>
</div>
<?php endif; ?>

<form method="post">
  <input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>">
  <input type="hidden" name="_boolkeys" value="<?= Security::e(implode(',', $boolKeys)) ?>">
  <input type="hidden" name="_changed" id="setChanged" value="">

  <?php
  /* -- Fares & booking rules (3 Sep 2026) ------------------------------
     One curated place for the numbers the office actually changes. The
     fare_to_* / max-seats / discount-cap fields post as normal s[key] rows
     (seeded by database/upgrade-2026-09-fares.php); the private-cabin prices
     are merged into the cabin_pricing JSON by the POST handler above. The
     generic key/value loop below skips these keys so nothing is shown twice. */
  $fpKeys   = ['fare_to_nepal', 'fare_to_india', 'max_seats_per_booking', 'counter_max_seats_per_booking', 'counter_max_discount_pct'];
  $fpHave   = static fn(string $key): bool => Settings::get($key, null) !== null;
  $dirFares = Fare::dirFares();
  $cpNow    = Settings::getArray('cabin_pricing', Fare::pricing());
  $fpSingle = (float) ($cpNow['private']['single_1pax']['offline'] ?? 3800);
  $fpDouble = (float) ($cpNow['private']['double_2pax']['offline'] ?? 7600);
  $fpRo     = $canEdit ? '' : 'readonly';
  /* Sharing fare per pickup, grouped by route (8 Oct 2026). Going = the
     boarding stops of a Gujarat -> Nepal route, return = the drops of a
     Nepal -> Gujarat route. */
  $pfGroups = [];
  if (Boarding::hasStopControls()) {
      try {
          foreach (Database::fetchAll('SELECT id, route_code, from_city, to_city FROM routes WHERE is_active = 1 ORDER BY sort_order, id') as $rt) {
              $dirR = Boarding::routeDirection($rt);
              $type = $dirR === 'toNepal' ? 'boarding' : 'drop';
              $stopsR = Database::fetchAll(
                  'SELECT id, stop_name, fare, is_active FROM route_stops WHERE route_id = :r AND stop_type = :t ORDER BY sort_order, id',
                  ['r' => (int) $rt['id'], 't' => $type]
              );
              if ($stopsR !== []) {
                  $pfGroups[] = ['title' => ($dirR === 'toNepal' ? 'Going · जाने' : 'Return · फर्कने') . ' — ' . $rt['from_city'] . ' → ' . $rt['to_city'] . ($rt['route_code'] ? ' (' . $rt['route_code'] . ')' : ''),
                                 'def' => $dirR === 'toNepal' ? $dirFares['toNepal'] : $dirFares['toIndia'], 'stops' => $stopsR, 'type' => $type,
                                 'code' => (string) $rt['route_code']];
              }
          }
      } catch (Throwable $e) {
          $pfGroups = [];
      }
  }
  $fpMissing = 'disabled title="Run database/upgrade-2026-09-fares.php once to enable this field"';
  ?>
  <div class="panel set-in" data-cat="fares" id="faresPanel">
    <h2>💰 Fares &amp; booking rules <span class="muted" style="font-weight:400">· भाडा · the numbers that change, in one place</span></h2>
    <div class="fp-grid">
      <label>Default fare Gujarat → Rupaidiha (₹ / person)
        <input type="number" name="s[fare_to_nepal]" min="1" max="100000" step="1" value="<?= (int) round($dirFares['toNepal']) ?>" <?= $fpRo ?> <?= $fpHave('fare_to_nepal') ? '' : $fpMissing ?>>
        <small>toNepal · “jane” · for a pickup with no fare of its own</small></label>
      <label>Default fare Rupaidiha → Gujarat (₹ / person)
        <input type="number" name="s[fare_to_india]" min="1" max="100000" step="1" value="<?= (int) round($dirFares['toIndia']) ?>" <?= $fpRo ?> <?= $fpHave('fare_to_india') ? '' : $fpMissing ?>>
        <small>toIndia · “aune” · for a drop with no fare of its own</small></label>
      <label>Private Single cabin (₹)
        <input type="hidden" name="fp_was[single]" value="<?= (int) round($fpSingle) ?>"><input type="number" name="fp_private_single" min="1" max="100000" step="1" value="<?= (int) round($fpSingle) ?>" <?= $fpRo ?>>
        <small>1 passenger · online = offline</small></label>
      <label>Private Double cabin (₹)
        <input type="hidden" name="fp_was[double]" value="<?= (int) round($fpDouble) ?>"><input type="number" name="fp_private_double" min="1" max="100000" step="1" value="<?= (int) round($fpDouble) ?>" <?= $fpRo ?>>
        <small>2 passengers · online = offline</small></label>
      <label>Max seats per booking (customers)
        <input type="number" name="s[max_seats_per_booking]" min="1" max="20" step="1" value="<?= Settings::getInt('max_seats_per_booking', 6) ?>" <?= $fpRo ?> <?= $fpHave('max_seats_per_booking') ? '' : $fpMissing ?>>
        <small>online self-service cap</small></label>
      <label>Max seats per booking (counter / staff)
        <input type="number" name="s[counter_max_seats_per_booking]" min="1" max="40" step="1" value="<?= Settings::getInt('counter_max_seats_per_booking', 20) ?>" <?= $fpRo ?> <?= $fpHave('counter_max_seats_per_booking') ? '' : str_replace('2026-09-fares.php', '2026-09-counter-bulk.sql', $fpMissing) ?>>
        <small>bulk booking — one party under one name at the desk</small></label>
      <label>Counter discount cap (%)
        <input type="number" name="s[counter_max_discount_pct]" min="0" max="100" step="0.5" value="<?= Security::e(rtrim(rtrim(number_format(Settings::getFloat('counter_max_discount_pct', 15.0), 2, '.', ''), '0'), '.')) ?>" <?= $fpRo ?> <?= $fpHave('counter_max_discount_pct') ? '' : $fpMissing ?>>
        <small>agents / admin may discount up to this</small></label>
    </div>
    <?php if ($pfGroups !== []): ?>
    <div class="pf-wrap">
      <b>🪑 Sharing seat fare per pickup (₹ / person)</b>
      <small class="muted">This is the price a sharing seat is sold at from each pickup. Blank = the default fare above. Each box says which trip it prices: <b>पिकअप (जाने)</b> = where the passenger boards going to Nepal, <b>ड्रप (फर्कने)</b> = where they get off coming back. Use the buttons to raise or lower a whole list, then press <b>Save all settings</b> — the message after saving names every fare that changed. Existing bookings keep the price they paid.</small>
      <?php foreach ($pfGroups as $gi => $grp): ?>
        <div class="pf-group" data-pf-group="<?= (int) $gi ?>">
          <div class="pf-head"><span><?= Security::e($grp['title']) ?></span>
            <?php if ($canEdit): ?><span class="pf-bump">
              <?php foreach ([-100, -50, 50, 100] as $dlt): ?><button type="button" class="btn ghost" data-pf-bump="<?= $dlt ?>"><?= $dlt > 0 ? '+' : '−' ?>₹<?= abs($dlt) ?> all</button><?php endforeach; ?>
            </span><?php endif; ?>
          </div>
          <div class="pf-grid">
            <?php foreach ($grp['stops'] as $st):
              /* 16 Nov 2026 (BUG1, Mehsana): two boxes both read "Mehsana" - the going
                 pickup (r2) and the return drop (r7) - with a grey "2000 (default)"
                 placeholder that looked like a saved price. Each box now says which
                 trip it prices, and an unset one says so in words. */
              $pfVal = $st['fare'] !== null ? (string) (int) round((float) $st['fare']) : '';
              $pfDir = $grp['type'] === 'drop' ? 'ड्रप (फर्कने) · drop, return' : 'पिकअप (जाने) · pickup, going'; ?>
              <label class="<?= (int) $st['is_active'] ? '' : 'pf-off' ?>">
                <span class="pf-name"><?= Security::e((string) $st['stop_name']) ?><?= (int) $st['is_active'] ? '' : ' <em>(OFF)</em>' ?></span>
                <span class="pf-dir"><?= Security::e($pfDir . ($grp['code'] !== '' ? ' · ' . $grp['code'] : '')) ?></span>
                <input type="text" inputmode="numeric" maxlength="12" name="pf[<?= (int) $st['id'] ?>]" value="<?= $pfVal ?>" placeholder="₹ not set" data-def="<?= (int) round((float) $grp['def']) ?>"
                       aria-label="<?= Security::e((string) $st['stop_name'] . ' · ' . $pfDir . ' seat fare') ?>" <?= $fpRo ?>>
                <input type="hidden" name="pf_was[<?= (int) $st['id'] ?>]" value="<?= $pfVal ?>">
                <small class="pf-state<?= $pfVal === '' ? ' is-def' : '' ?>"><?= $pfVal === '' ? 'not set — default ' . Security::e(inr((float) $grp['def'])) . ' applies' : 'saved ' . Security::e(inr((float) $pfVal)) ?></small>
              </label>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <script>
    document.querySelectorAll('[data-pf-bump]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var d = parseInt(btn.getAttribute('data-pf-bump'), 10) || 0;
        btn.closest('.pf-group').querySelectorAll('input[name^="pf["]').forEach(function (inp) {
          var typed = inp.value.replace(/[^0-9.]/g, '');   // "2,200" / "₹2200" -> 2200
          var v = typed === '' ? parseInt(inp.getAttribute('data-def'), 10) : parseInt(typed, 10);
          if (!isNaN(v)) { inp.value = Math.max(1, v + d); inp.dispatchEvent(new Event('input', { bubbles: true })); }
        });
      });
    });
    </script>
    <?php endif; ?>
    <div style="padding:0 18px 14px"><small class="muted">Changes apply to the next search and the next counter sale. Agent commission (₹200 direct / ₹400 team) is set on the Agent Panel. Save with the button at the bottom.</small></div>
    <?php
    /* Pickup points & fares (owner ask, 1 Oct 2026): each pickup carries its
       own fare + ON/OFF in Admin -> Routes; the two numbers above are only the
       default for a pickup left blank. A link, not a form — this panel sits
       inside the settings form. */
    /* 16 Nov 2026 (BUG1): read AFTER a save (Boarding::flush ran), and both
       directions - the going pickups AND the return drops - each labelled, so
       a saved return-drop fare is not mistaken for the going pickup. */
    $pkSets = [];
    foreach ($pfGroups as $grp) {   // the stop rows themselves (route_stops.fare), per active route
        $pkList = [];
        foreach ($grp['stops'] as $st) {
            if ((int) $st['is_active'] === 1) {
                $pkList[] = ['name' => (string) $st['stop_name'], 'fare' => $st['fare'] !== null && (float) $st['fare'] > 0 ? (float) $st['fare'] : null];
            }
        }
        $pkSets[] = [($grp['type'] === 'drop' ? 'ड्रप (फर्कने) · return drops' : 'पिकअप (जाने) · going pickups') . ($grp['code'] !== '' ? ' · ' . $grp['code'] : ''), $pkList, (float) $grp['def']];
    }
    if ($pkSets === []) {
        Boarding::flush();
        $pkLoc  = Boarding::bootLocations();
        $pkSets = [['पिकअप (जाने) · going pickups', (array) ($pkLoc['go'] ?? []), (float) $dirFares['toNepal']]];
    }
    ?>
    <div class="pk-card">
      <div>
        <b>📍 Pickup points &amp; fares</b>
        <small class="muted">Every pickup's own fare, ON/OFF, order and edit — Rajkot included. Customers, agents, the counter and the AI see only the pickups switched ON, at the fare set there.</small>
        <?php foreach ($pkSets as [$pkTitle, $pkList, $pkDef]): if ($pkList === []) { continue; } ?>
        <div class="pk-chips" aria-label="<?= Security::e($pkTitle) ?>">
          <span class="pk-chip-h"><?= Security::e($pkTitle) ?></span>
          <?php foreach ($pkList as $pk): ?>
            <span><?= Security::e((string) $pk['name']) ?> · <?php if (($pk['fare'] ?? null) === null): ?><em class="muted">not set (default <?= Security::e(inr($pkDef)) ?>)</em><?php else: ?><b><?= Security::e(inr((float) $pk['fare'])) ?></b><?php endif; ?></span>
          <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php if (Auth::can('routes.view')): ?>
      <a class="btn" href="routes.php#pickups">Manage pickup points →</a>
      <?php endif; ?>
    </div>
  </div>
  <style>.fp-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px;padding:16px 18px}.fp-grid label{display:flex;flex-direction:column;gap:5px;font-size:12px;font-weight:700;color:var(--mut);text-transform:uppercase;letter-spacing:.3px}.fp-grid input{padding:10px 12px;border:1px solid var(--line);border-radius:9px;font-size:16px;font-weight:700;background:var(--card);color:var(--ink);min-width:0}.fp-grid input:disabled{opacity:.5}.fp-grid small{font-weight:500;text-transform:none;letter-spacing:0}.pk-card{display:flex;gap:14px;align-items:center;justify-content:space-between;flex-wrap:wrap;margin:0 18px 16px;padding:12px 14px;border:1px dashed var(--line);border-radius:10px;background:var(--hover)}.pk-card small{display:block;margin-top:2px}.pk-chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px}.pk-chips span{font-size:12px;padding:3px 8px;border-radius:999px;background:var(--card);border:1px solid var(--line)}.pf-wrap{margin:0 18px 16px;padding:12px 14px;border:1px solid var(--line);border-radius:10px}.pf-wrap>small{display:block;margin:3px 0 8px}.pf-group{margin-top:10px}.pf-head{display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between;font-weight:700;font-size:13.5px}.pf-bump{display:flex;flex-wrap:wrap;gap:6px}.pf-bump .btn{min-height:36px;padding:4px 10px;font-size:13px}.pf-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:10px;margin-top:8px}.pf-grid label{display:flex;flex-direction:column;gap:4px;font-size:12.5px;font-weight:600;color:var(--ink)}.pf-grid input{padding:9px 10px;border:1px solid var(--line);border-radius:9px;font-size:16px;font-weight:700;background:var(--card);color:var(--ink);min-width:0}.pf-grid input::placeholder{font-weight:400;font-style:italic;color:var(--mut)}.pf-off{opacity:.6}.pf-off em{font-style:normal;color:var(--mut)}.pf-name{font-weight:700}.pf-dir{font-size:11.5px;font-weight:600;color:var(--mut)}.pf-state{font-size:11.5px;font-weight:600;color:var(--success,#0a6b3b)}.pf-state.is-def{color:var(--warning,#8a5a00)}.pk-chip-h{font-weight:800;background:none !important;border:0 !important;padding-left:0 !important}</style>


  <?php
  /* -- Agent rules (17 Sep 2026) ------------------------------------------
     The money rules the office asked to own, in one curated place. Every row
     is seeded by database/upgrade-2026-09-agent-rules.sql with TODAY'S
     behaviour as its default, so this panel changes nothing until the office
     edits a value. Bool rows post through the same _boolkeys mechanism as the
     generic loop (unticked = 0); the generic loop skips these keys. */
  $arKeys = ['agent_commission_mode', 'agent_flat_direct', 'agent_flat_joint', 'agent_commission_percent',
             'agent_advance_max', 'agent_advance_recover_pct', 'agent_payout_min', 'agent_settlement_due_days', 'agent_settle_reminder_days',
             'agent_cash_limit_enforce', 'agent_kyc_required', 'agent_notify_settlement',
             'agent_cash_limit_default', 'agent_daily_booking_limit',
             'agent_credit_block_on', 'agent_credit_limit_default', 'agent_credit_warn_pct'];   // 25 Nov 2026 (op5-credit)
  $fpKeys  = array_merge($fpKeys, $arKeys);
  $arMissing = 'disabled title="Run database/upgrade-2026-09-agent-rules.sql once to enable this field"';
  $arNum = static function (string $key, string $label, string $help, float $def, string $min, string $max, string $step, string $unit = '') use ($fpHave, $fpRo, $arMissing): string {
      $val = Settings::get($key, null);
      $val = $val === null ? $def : (float) $val;
      $shown = rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.');
      return '<label>' . Security::e($label) . ($unit !== '' ? ' <span class="muted">(' . Security::e($unit) . ')</span>' : '')
           . '<input type="number" name="s[' . Security::e($key) . ']" min="' . $min . '" max="' . $max . '" step="' . $step . '" value="' . Security::e($shown) . '" ' . $fpRo . ' ' . ($fpHave($key) ? '' : $arMissing) . '>'
           . '<small>' . Security::e($help) . '</small></label>';
  };
  $arBool = static function (string $key, string $label, string $help) use ($fpHave, $canEdit, $arMissing): string {
      $on = Settings::getBool($key, false);
      return '<label class="ar-bool"><span>' . Security::e($label) . '</span>'
           . '<span class="row"><label class="switch"><input type="checkbox" name="s[' . Security::e($key) . ']" value="1" ' . ($on ? 'checked' : '') . ' ' . ($canEdit ? '' : 'disabled') . ' ' . ($fpHave($key) ? '' : $arMissing) . '><i></i></label>'
           . '<small>' . Security::e($help) . '</small></span></label>';
  };
  $arMode = (string) Settings::getString('agent_commission_mode', 'flat_per_seat');
  ?>
  <div class="panel set-in" data-cat="agents" id="agentRulesPanel">
    <h2><svg class="a-ic"><use href="#a-handshake"/></svg> Agent rules <span class="muted" style="font-weight:400">· commission, advances, settlement, KYC — the office decides here</span></h2>
    <div class="fp-grid">
      <label>Commission scheme
        <select name="s[agent_commission_mode]" <?= $canEdit ? '' : 'disabled' ?> <?= $fpHave('agent_commission_mode') ? '' : $arMissing ?>>
          <option value="flat_per_seat" <?= $arMode === 'flat_per_seat' ? 'selected' : '' ?>>Flat ₹ per passenger (direct / team tiers)</option>
          <option value="percent" <?= $arMode === 'percent' ? 'selected' : '' ?>>Percent of ticket value</option>
        </select>
        <small>Switching to “percent” re-rates EVERY agent’s next sale at the company % (or their own override).</small></label>
      <?= $arNum('agent_flat_direct', 'Flat commission — direct agent', 'per passenger, flat scheme', 200, '0', '10000', '1', '₹') ?>
      <?= $arNum('agent_flat_joint', 'Flat commission — team / organisation', 'per passenger, flat scheme', 400, '0', '10000', '1', '₹') ?>
      <?= $arNum('agent_commission_percent', 'Company commission %', 'percent scheme default; a per-agent override on the Agent Panel wins', 5, '0', '100', '0.5', '%') ?>
      <?= $arNum('agent_advance_max', 'Advance / loan cap per agent', '0 = no cap. Refuses an advance that would take the agent above this', 0, '0', '10000000', '1', '₹') ?>
      <?= $arNum('agent_advance_recover_pct', 'Recovery share of each payout', 'Recorded as the agreed plan. The ledger always nets an advance from commission in full', 100, '0', '100', '1', '%') ?>
      <?= $arNum('agent_payout_min', 'Minimum payout', '0 = any amount. Paying the whole balance is always allowed', 0, '0', '10000000', '1', '₹') ?>
      <?= $arNum('agent_settlement_due_days', 'Settlement due in', '0 = never flag. Cash held longer shows “settlement overdue”', 0, '0', '365', '1', 'days') ?>
      <?= $arNum('agent_settle_reminder_days', 'WhatsApp reminder after', '0 = off. Once cash is overdue this many days, the daily cron (cron/wa-reminders.php) sends the agent one payment reminder a day', 0, '0', '365', '1', 'days') ?>
      <?= $arNum('agent_cash_limit_default', 'Default cash-in-hand limit', 'per-agent limit on the Agent Panel overrides this; 0 = no limit', 0, '0', '10000000', '1', '₹') ?>
      <?= $arNum('agent_daily_booking_limit', 'Default daily booking limit', 'bookings per agent per day; 0 = no limit', 0, '0', '1000', '1', '') ?>
      <?= $arNum('agent_credit_limit_default', 'Default credit limit · बाँकी सीमा', 'what an agent may owe before new sales stop; a per-agent limit on Agent 360 wins; 0 = no limit', 0, '0', '100000000', '1', '₹') ?>
      <?= $arNum('agent_credit_warn_pct', 'Warn the agent at', 'banner on the agent desk from this share of their credit limit', 80, '1', '100', '1', '%') ?>
    </div>
    <div class="fp-grid" style="padding-top:0">
      <?= $arBool('agent_cash_limit_enforce', 'Block selling above the cash limit', 'off = the limit only warns (today)') ?>
      <?= $arBool('agent_credit_block_on', 'Stop sales at the credit limit · सीमा पुगे बिक्री रोक्ने', 'also obeys Agent 360 “Stop selling”; nothing changes until a limit or a hold is set') ?>
      <?= $arBool('agent_kyc_required', 'KYC must be verified before selling', 'off = KYC is informational; verify every agent first') ?>
      <?= $arBool('agent_notify_settlement', 'WhatsApp the agent on payout / cash handover', 'settlement receipt goes to the agent\'s number') ?>
    </div>
    <div style="padding:0 18px 14px"><small class="muted">Per-agent rates, overrides, salary, deposit and route permissions stay on the Agent Panel. Nothing here touches past ledger rows — rules apply from the next sale, payout or advance.</small></div>
  </div>
  <style>.ar-bool{display:flex;flex-direction:column;gap:6px}.ar-bool>span:first-child{font-weight:700;font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:var(--mut)}.ar-bool .row{gap:12px;align-items:center}.ar-bool small{font-weight:400;text-transform:none;letter-spacing:0;color:var(--mut)}</style>

  <?php
  /* 17 Sep 2026 — one-click WhatsApp (admin/api/wa-send.php): what the office
     must know under the keys that decide whether a message actually goes out.
     Help text only — the keys come from database/upgrade-2026-09-wa-templates.sql. */
  $waTplHelp = 'A business-initiated message (the office writes first) only reaches WhatsApp through an approved Twilio Content template — one per purpose, its HX… SID pasted here. Blank = free text, which WhatsApp delivers only inside the 24-hour window after this number last wrote to us; outside it the button hands the message to the staff phone (wa.me) instead of burning a send that would fail.';
  $waHelp = [
      // 19 Nov 2026 (TK-1 / TK-2 / TK-5 / TK-6, u3)
      'ticket_pay_qr_upi'  => 'On: a CONFIRMED ticket that still owes money (not pay-at-boarding, no UTR or screenshot already waiting) gets a pay QR that is a UPI code with the EXACT amount and the PNR as the note - any UPI app’s own scanner pays it. It stays payable on a forwarded or printed copy, so check the Payments page before approving (a second payment is a manual refund). Pay-at-boarding and pending online bookings always keep the live pay link (it takes the UTR, so the crew does not collect twice). Off: every pay QR is the live pay link that closes after approval. A paid ticket has no pay QR; a Nepal (NPR) sale never gets a UPI amount.',
      'ticket_verify_qr'   => 'The ticket’s own QR (opens verify-ticket.php for this PNR) beside the PNR on the PNG and in the PDF footer. The barcode on the stub stays for USB scanners. Off = barcode only (the 6 Nov rule).',
      'ticket_maps_qr'     => 'A Google Maps QR of the passenger’s boarding point (the pin in Routes -> stops), and for a Nepal-issued ticket or a Nepal -> India passenger also the Nepal office (Pushpalal Chowk, Nepalgunj). A stop without a pin gets no map QR.',
      'nepal_office_map'   => 'Where the Nepal office QR points: paste a Google Maps link or type "lat, lng". Blank = a Google Maps search for Hotel Darbar, Pushpalal Chowk, Nepalgunj (the office is about 10 m before Hotel Darbar).',
      'india_hub_map'      => 'Where the S Hari Parking (Nana Chiloda, Ahmedabad) pickup QR points: a Google Maps link or "lat, lng". Blank = the pin of that stop in Routes -> stops.',
      'ticket_npr_primary' => 'A sale the Nepal window took in NPR prints NPR as the big amount (at the rate frozen on the sale) with the INR small beside it. The books stay INR.',
      'sales_close_clock'  => 'Sales closing clock for TODAY’s bus, per route code, JSON. Example: {"r7":{"all":"17:00","tz":"Asia/Kathmandu"},"r2":{"online":"19:00","tz":"Asia/Kolkata"}} - keys all / online / agent / counter / staff / whatsapp / ai; superadmin + manager are never blocked. {} = off. A broken JSON is refused on Save.',
      'wa_admin_tools_enabled'              => 'Shows the "Send on WhatsApp" buttons on the agent, booking, manifest and dashboard pages. Every press previews first, then sends through the WhatsApp API (Twilio / Cloud API) or opens wa.me on the staff phone; each attempt is logged under Messages with its purpose.',
      'twilio_content_sid_agent_statement'  => $waTplHelp . ' Used for agent statements, booking history, commission, advance / loan balance and the daily / monthly summaries.',
      'twilio_content_sid_payment_reminder' => $waTplHelp . ' Used for agent and customer payment reminders and the outstanding-balance message.',
      'twilio_content_sid_settlement'       => $waTplHelp . ' Used for settlement receipts and cash-settlement details.',
      'twilio_content_sid_booking_detail'   => $waTplHelp . ' Used for booking status, passenger / seat details and the bus chalan picture.',
      'wa_statement_link_days'              => 'Statement PDFs and chalan pictures go out as signed download links, not attachments. A link stops opening after this many days — the message tells the recipient so.',
      // 5 Oct 2026: Google Ads conversion tracking (index.php boot + ShgAds in 05-router.js).
      'google_ads_conversion'               => 'Google Ads → Goals → Conversions → New → Website → "Purchase" → "Use Google tag" → copy the send_to value, e.g. AW-123456789/AbCdEfGhIjk. When set, every online booking is reported to Google Ads (value in ₹), so the campaign learns which clicks buy tickets. Blank = Google\'s tag is not loaded at all.',
      'google_ads_contact_conversion'       => 'Optional second conversion (category "Contact") for a tap on a phone number or WhatsApp button, same AW-…/label format. Leave blank if you only want bookings counted.',
      // 9 Oct 2026: Pixel / Material You themes (assets/css/themes.css, the "🎨 रूप · Appearance" sheet).
      'app_theme_palette'                   => 'The colour theme a visitor sees until they choose their own (phone menu → 🎨 रूप · Appearance). Professional (navy, mist blue, ivory) is the recommended default (the 10 Oct 2026 upgrade sets it where this was still blank); White & Blue and Golden & Orange are the other two brand looks, the rest are Material You colours. Every theme works in light, dark and AMOLED, and never changes what a seat, fare or status colour means. A visitor\'s own choice always wins.',
      'app_ui_style'                        => 'Pixel = rounded cards, pill buttons, soft shadows and spring motion (Android Pixel / Material You). Classic 3D = the raised, deep buttons and cards. Visitors can switch in the Appearance sheet.',
      'app_sound_pack'                      => 'The sound style for taps, seats, switches and the ticket chime. All sounds are generated in the phone (no download) and follow the phone\'s silent mode. Visitors can turn sound off or switch the style.',
      'app_motion_on'                       => 'On = smooth, springy movement. Off = a calm screen for every visitor who has not chosen otherwise (phones set to "reduce motion" are always calm).',
      // 2 Dec 2026 (wc1 S Hari Motion: assets/css/motion.css + assets/js/37-motion.js). Each part rolls back with its own switch.
      'motion_v2_on'                        => 'थिच्दा सानो खुम्चिने, सिट छान्दा हल्का उफ्रने, टिकट पक्का हुँदा ✓ वरिपरि थोप्ला, बसका कार्ड क्रमैसँग आउने। Press shrink, seat pop, success burst, list stagger. Phones set to "reduce motion" stay still.',
      'motion_vt_on'                        => 'पेज बदल्दा अगाडि/पछाडि चिप्लिने (करिब 0.2 सेकेन्ड)। Forward/back glide between views; needs Motion v2. Old phones without the browser feature open pages as before.',
      'motion_lite_on'                      => 'कमजोर (2 GB) वा Save-Data फोनमा सजावटी एनिमेसन रोक्छ: ripple, थोप्ला, चम्किने घेरा, बस लूप। Visual only - the booking works the same. Recommended ON after a test on a cheap phone.',
      'motion_ticket_one_on'                => 'टिकट बन्दा एउटै ठूलो एनिमेसन मात्र (३ वटा एकैचोटि होइन), एउटै कम्पन। One ticket reveal and one buzz instead of three stacked.',
      'motion_haptic_one_on'                => 'एक थिचाइमा एक पटक मात्र कम्पन। One tap = one buzz (vibrations within 80 ms merge). The passenger\'s own Vibration switch still decides.',
      'motion_countup_on'                   => 'एजेन्टको कमिसन/कमाइ रकम ० बाट गनिँदै देखिन्छ, अन्त्यमा सर्भरकै अंक। Earnings count up once; the final figure is always the server\'s own text.',
      /* 10 Oct 2026 (trust): the company's channels and its domain mailbox (includes/sitefacts.php brand.social / brand.email2).
         Shown on the home page footer, the content pages and in the search-engine card only once a valid value is typed. */
      'company_email_alt'                   => 'The official mailbox on your own domain, e.g. info@shreehariglobal.in. Once filled it replaces the Gmail in the top bar, is shown beside the Gmail in the footer and the contact section, and goes first in the search-engine card. Blank = the Gmail only.',
      'company_youtube'                     => 'Paste the channel URL from the browser (https:// is added if you leave it out; a bare @handle is not enough). Empty = the YouTube icon is not shown anywhere.',
      'company_facebook'                    => 'Paste the full page URL (https://www.facebook.com/…). Empty = the Facebook icon is not shown anywhere.',
      'company_instagram'                   => 'Paste the full profile URL (https://www.instagram.com/…). Empty = not shown.',
      'company_tiktok'                      => 'Paste the full profile URL (https://www.tiktok.com/@…). Empty = not shown.',
      'ceo_facebook'                        => 'The Director\'s own Facebook profile URL - the home-page footer links it beside the company channels. Empty = not shown.',
      // 16 Nov 2026 (P4-5h): a dead knob - kept (not deleted) so nothing that might read it later breaks.
      'online_discount_pct'                 => 'NOT USED · प्रयोगमा छैन. There is no online discount: fares are flat online and at the counter since 26 Aug 2026, and nothing reads this number. Changing it changes no price.',
      // 16 Nov 2026 (P5-6): the website banner reads this row's text and its save time.
      'notice_text'                         => 'The banner across the top of the website. It shows for 24 h after you save it, then hides by itself; saving new text shows it again for 24 h. Blank = no banner. A visitor who closes it does not see the same text again.',
  ];
  /* 14 Oct 2026 (review): the same checks the website applies (SiteFacts), so a
     value it would silently drop gets a warning under its box. */
  require_once INCLUDE_PATH . '/sitefacts.php';
  $trustUrl = static fn(string $v): string => SiteFacts::httpsUrlOrEmpty($v);
  $trustCheck = ['company_email_alt' => static fn(string $v): string => SiteFacts::emailOrEmpty($v)]
      + array_fill_keys(['company_youtube', 'company_facebook', 'company_instagram', 'company_tiktok', 'ceo_facebook'], $trustUrl);
  ?>
  <?php foreach ($cats as $cat => $catInfo): foreach ($byCat[$cat] ?? [] as $group => $items):
      $visible = array_values(array_filter($items, static fn($r) => !in_array((string) $r['skey'], $fpKeys, true)));
      if ($visible === []) { continue; } ?>
    <div class="panel set-group set-in" data-cat="<?= Security::e($cat) ?>" data-big="<?= Security::e($bigFor((string) $cat, (string) $group)) ?>" id="grp-<?= Security::e($cat . '-' . (string) $group) ?>">
      <?php $subT = $subTitle[$cat][$group] ?? null; ?>
      <h2><?= $catInfo[0] ?> <?= Security::e($subT ?? ($groupInfo[$group][0] ?? ucfirst(str_replace(['-', '_'], ' ', (string) $group)))) ?> <small class="muted set-cnt"><?= count($visible) ?></small></h2>
      <?php if ($subT === null): ?><p class="muted set-why"><?= Security::e($groupInfo[$group][1] ?? 'Settings stored under "' . $group . '".') ?></p><?php endif; ?>
      <table class="set-table no-card">
        <?php foreach ($items as $r):
          $key = (string) $r['skey'];
          if (in_array($key, $fpKeys, true)) { continue; }   // shown in the Fares panel above
          $label = $r['label'] ?: ucwords(str_replace('_', ' ', $key));
          if ($key === 'online_discount_pct') { $label .= ' — not used · प्रयोगमा छैन'; }   // P4-5h: flat fare since 26 Aug 2026
          $val = (string) ($r['svalue'] ?? '');
          $isJson = $r['stype'] === 'json';
          $isSecret = Settings::isSecretKey($key);   // one rule, shared with the audit mask
        ?>
        <tr class="set-row" data-q="<?= Security::e(mb_strtolower($key . ' ' . $label)) ?>">
          <th style="width:34%"><?= Security::e($label) ?>
            <div class="muted mono" style="font-weight:400;font-size:11px"><?= Security::e($key) ?></div>
          </th>
          <td>
            <?php if ($r['stype'] === 'bool'): ?>
              <label class="set-switch">
                <input type="checkbox" role="switch" name="s[<?= Security::e($key) ?>]" value="1" <?= $val === '1' ? 'checked' : '' ?> <?= $canEdit && !$superOnly($key) ? '' : 'disabled' ?> data-saved="<?= $val === '1' ? '1' : '0' ?>">
                <span class="set-knob" aria-hidden="true"></span>
                <span class="set-state"><?= $val === '1' ? 'On' : 'Off' ?></span>
              </label>
              <?php if ($canEdit && $superOnly($key)): ?><small class="muted" data-su-only>🔐 सुपर-एडमिन मात्र · Only a super-admin can change this switch.</small><?php endif; ?>
            <?php elseif (isset($choiceKeys[$key])): ?>
              <select name="s[<?= Security::e($key) ?>]" style="padding:9px 11px;border:1px solid var(--line);border-radius:8px;min-height:44px" <?= $canEdit && !$superOnly($key) ? '' : 'disabled' ?>>
                <?php foreach ($choiceKeys[$key] as $cv => $cl): ?><option value="<?= Security::e((string) $cv) ?>" <?= $val === (string) $cv ? 'selected' : '' ?>><?= Security::e($cl) ?></option><?php endforeach; ?>
              </select>
            <?php elseif ($isJson): ?>
              <textarea name="s[<?= Security::e($key) ?>]" rows="2" style="width:100%;font-family:ui-monospace,monospace;font-size:12px;padding:8px;border:1px solid var(--line);border-radius:8px" <?= !$canEdit ? 'readonly' : ($superOnly($key) ? 'disabled' : '') ?>><?= Security::e($val) ?></textarea>
            <?php elseif ($isSecret): ?>
              <?php /* Write-only: the stored value is never sent to the browser.
                       It used to be printed into value="…" for every dashboard.view
                       role — API keys and the WhatsApp token, readable in the page
                       source by support staff. */ ?>
              <input type="password" autocomplete="new-password" name="s[<?= Security::e($key) ?>]" value="" placeholder="<?= $val !== '' ? '•••••••• set — leave blank to keep' : 'not set' ?>" style="width:100%;max-width:420px;padding:9px 11px;border:1px solid var(--line);border-radius:8px" <?= !$canEdit ? 'readonly' : ($superOnly($key) ? 'disabled' : '') ?>>
              <small class="muted" style="display:block;margin-top:4px;font-size:11.5px"><?= $val !== '' ? 'Set. Type a new value to replace it, or CLEAR to remove it.' : 'Not set.' ?></small>
            <?php else: ?>
              <input type="text" name="s[<?= Security::e($key) ?>]" value="<?= Security::e($val) ?>" style="width:100%;max-width:420px;padding:9px 11px;border:1px solid var(--line);border-radius:8px" <?= !$canEdit ? 'readonly' : ($superOnly($key) ? 'disabled' : '') ?>>
            <?php endif; ?>
            <?php if ($canEdit && $r['stype'] !== 'bool' && $superOnly($key)): /* 25 Nov 2026 (mp1 review): a security row - shown, not posted */ ?><small class="muted" data-su-only style="display:block;margin-top:4px">🔐 सुपर-एडमिन मात्र · Only a super-admin can change this setting.</small><?php endif; ?>
            <?php if (isset($waHelp[$key])): ?><small class="muted" style="display:block;margin-top:6px;max-width:560px;line-height:1.45"><?= Security::e($waHelp[$key]) ?></small><?php endif; ?>
            <?php /* 14 Oct 2026 (review): a saved channel link or mailbox the site cannot use is
                     said out loud here - the website, footers and search card leave it out. */
              if (isset($trustCheck[$key]) && trim($val) !== '' && ($trustCheck[$key])($val) === ''): ?><small role="alert" style="display:block;margin-top:4px;max-width:560px;line-height:1.45;font-weight:700;color:var(--danger)">⚠ This value is not a usable <?= $key === 'company_email_alt' ? 'email address' : 'web link' ?>, so the website does not show it. Fix it and save again.</small><?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </table>
    </div>
  <?php endforeach; endforeach; ?>

  <?php if ($canEdit): ?>
    <div class="toolbar save-sticky"><span class="set-dirty" id="setDirty" hidden>You have unsaved changes</span><button class="btn" type="submit">Save all settings</button></div>
  <?php endif; ?>
</form>
<script>
/* pro1 (24 Dec 2026): remember every row as the server drew it, and on Save name only the rows that differ. */
(function () {
  var box = document.getElementById('setChanged'), f = box && box.form, was = {};
  if (!f) return;
  function now() {
    var o = {};
    Array.prototype.forEach.call(f.elements, function (e) {
      var m = /^s\[([^\]]+)\]/.exec(e.name || '');
      if (!m) return;
      var v = e.type === 'checkbox' || e.type === 'radio' ? (e.checked ? '1:' + e.value : '0') : String(e.value);
      o[m[1]] = (o[m[1]] === undefined ? '' : o[m[1]] + '|') + v;
    });
    return o;
  }
  was = now();
  f.addEventListener('submit', function () {
    var n = now(), c = Object.keys(n).filter(function (k) { return n[k] !== was[k]; });
    box.value = c.length ? c.join(',') : '-';
  });
}());
</script>
<style>
.set-search { width: 100%; min-height: 46px; padding: 10px 14px; border: 1.5px solid var(--line-control); border-radius: 12px; background: var(--surface); color: var(--ink); font-size: 16px; }
.set-cats { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 10px; }
.set-cat-btn { display: grid; grid-template-columns: 34px 1fr; gap: 2px 10px; align-items: center; text-align: left; padding: 12px; min-height: 64px; border-radius: 14px; border: 1.5px solid var(--line); background: var(--surface); color: var(--ink); cursor: pointer; }
.set-cat-btn .sc-ic { grid-row: 1 / span 2; font-size: 24px; line-height: 1; text-align: center; }
.set-cat-btn .sc-t { font-weight: 800; font-size: 14.5px; }
.set-cat-btn .sc-t em { font-style: normal; font-size: 12px; font-weight: 700; padding: 1px 8px; margin-left: 4px; border-radius: 999px; background: var(--surface-sunken); color: var(--muted); }
.set-cat-btn small { font-size: 12px; line-height: 1.35; color: var(--muted); display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.set-cat-btn.on { border-color: var(--royal); box-shadow: 0 0 0 2px var(--royal) inset; }
.set-cat-btn.on .sc-t em { background: var(--royal); color: var(--on-royal); }
.set-cnt { font-size: 12px; font-weight: 700; }
.set-hide { display: none !important; }
.set-apps { display: flex; gap: 8px; flex-wrap: wrap; margin: 12px 0 0; }
.set-apps a { display: inline-flex; align-items: center; min-height: 40px; padding: 0 14px; border-radius: 999px; border: 1px solid var(--line); color: inherit; text-decoration: none; font-weight: 700; font-size: 13px; }
.set-group.set-fold > h2 { cursor: pointer; margin-bottom: 0; display: flex; align-items: center; gap: 8px; }
.set-group.set-fold > h2::after { content: '▸'; margin-left: auto; color: var(--muted); }
.set-group.set-fold.open > h2 { margin-bottom: 10px; }
.set-group.set-fold.open > h2::after { content: '▾'; }
.set-group.set-fold:not(.open) > :not(h2) { display: none; }
@media (max-width: 640px) {
  .set-cats { grid-template-columns: 1fr 1fr; gap: 8px; }
  .set-cat-btn { grid-template-columns: 26px 1fr; padding: 9px 10px; min-height: 52px; }
  .set-cat-btn .sc-ic { font-size: 20px; }
  .set-cat-btn .sc-t { font-size: 13px; }
  .set-cat-btn small { display: none; }
}
.set-jump { margin: -6px 0 14px; display: grid; gap: 8px; }
.set-lede { margin: 0; color: var(--muted); font-size: 13.5px; }
.set-jump .sg-chip { text-decoration: none; }
.set-why { margin: -4px 0 10px; font-size: 13px; }
.set-switch { display: inline-flex; align-items: center; gap: 10px; min-height: 44px; cursor: pointer; position: relative; }
.set-switch input { position: absolute; opacity: 0; width: 52px; height: 32px; margin: 0; cursor: pointer; }
.set-knob { width: 52px; height: 32px; border-radius: 16px; background: var(--surface-sunken); border: 1.5px solid var(--line-control); position: relative; flex: none; transition: background-color .15s; }
.set-knob::after { content: ""; position: absolute; top: 3px; left: 3px; width: 23px; height: 23px; border-radius: 50%; background: var(--line-control); transition: transform .15s; }
.set-switch input:checked + .set-knob { background: var(--royal); border-color: var(--royal); }
.set-switch input:checked + .set-knob::after { transform: translateX(20px); background: var(--on-royal); }
.set-switch input:focus-visible + .set-knob { outline: 3px solid var(--focus); outline-offset: 2px; }
.set-state { font-weight: 700; font-size: 13.5px; }
.set-state.is-unsaved { color: var(--warning); }
.set-dirty { margin-right: auto; color: var(--warning); font-weight: 700; font-size: 13.5px; }
@media (max-width: 820px) {
  .set-table, .set-table tbody, .set-table tr, .set-table th, .set-table td { display: block; width: 100% !important; }
  .set-table tr { padding: 10px 0; border-bottom: 1px solid var(--line); }
  .set-table th { border: 0 !important; padding: 0 0 6px !important; background: none !important; text-align: left; }
  /* 8 Oct 2026 (D9-03): the panel-wide th rule (nowrap, 11.5px capitals) cut
     14 of 40 Company labels off at 390px - on a phone a label wraps and reads
     as a sentence, with its setting key under it */
  .set-table th { white-space: normal !important; text-transform: none; letter-spacing: 0; font-size: 13.5px; line-height: 1.35; color: var(--ink); overflow-wrap: anywhere; }
  .set-table th .mono { overflow-wrap: anywhere; color: var(--muted); }
  .set-table td { border: 0 !important; padding: 0 !important; }
  .set-table input[type=text], .set-table input[type=password], .set-table textarea { max-width: 100% !important; }
  .save-sticky { display: flex; gap: 10px; align-items: center; justify-content: flex-end; }
}
</style>
<script>
(function () {
  var dirty = document.getElementById('setDirty'), n = 0;
  document.querySelectorAll('.set-switch input').forEach(function (cb) {
    cb.addEventListener('change', function () {
      var st = cb.parentNode.querySelector('.set-state'), changed = (cb.checked ? '1' : '0') !== cb.getAttribute('data-saved');
      st.textContent = (cb.checked ? 'On' : 'Off') + (changed ? ' · not saved yet' : '');
      st.classList.toggle('is-unsaved', changed);
      mark();
    });
  });
  var form = dirty && dirty.closest('form');
  if (form) form.addEventListener('input', function (e) { if (e.target && e.target.id !== 'setSearch') mark(); });
  function mark() { if (dirty) dirty.hidden = false; }

  /* Categories (8 Oct 2026): one category at a time; the choice is kept in the
     address (#cat=…) so Save returns to the same tab. Hidden panels still post,
     so Save all settings saves every category. Search looks across all. */
  var btns = Array.prototype.slice.call(document.querySelectorAll('.set-cat-btn'));
  // queried each time: the test panels come AFTER this script in the page
  var allPanels = function () { return Array.prototype.slice.call(document.querySelectorAll('.set-in')); };
  var search = document.getElementById('setSearch');
  /* 12 Nov 2026 (mg12): five big groups. BIG maps an old category name (an
     old #cat=whatsapp bookmark, a panel that only knows its old data-cat) to
     its group; a panel with data-big says so itself. Inside a group each
     slice is folded to its heading — tap to open — so a tab is a short list. */
  var BIG = <?= json_encode($bigOf) ?>;
  var bigOfPanel = function (p) { return p.getAttribute('data-big') || BIG[p.getAttribute('data-cat')] || p.getAttribute('data-cat'); };
  document.querySelectorAll('.set-group').forEach(function (g) {
    var h = g.querySelector('h2'); if (!h) return;
    g.classList.add('set-fold'); h.setAttribute('tabindex', '0'); h.setAttribute('role', 'button');
    var tog = function () { g.classList.toggle('open'); };
    h.addEventListener('click', tog);
    h.addEventListener('keydown', function (ev) { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); tog(); } });
  });
  function show(cat) {
    cat = BIG[cat] || cat;
    btns.forEach(function (b) { var on = b.getAttribute('data-cat') === cat; b.classList.toggle('on', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
    var shown = [];
    allPanels().forEach(function (p) { var off = bigOfPanel(p) !== cat; p.classList.toggle('set-hide', off); if (!off && p.classList.contains('set-fold')) shown.push(p); });
    shown.forEach(function (p) { p.classList.toggle('open', shown.length <= 2); });
    document.querySelectorAll('.set-row').forEach(function (r) { r.classList.remove('set-hide'); });
    try { history.replaceState(null, '', '#cat=' + cat); } catch (e) {}
  }
  function find(q) {
    q = q.trim().toLowerCase();
    if (!q) { var c = (location.hash.match(/cat=([a-z]+)/) || [])[1] || (btns[0] && btns[0].getAttribute('data-cat')); show(c); return; }
    btns.forEach(function (b) { b.classList.remove('on'); });
    allPanels().forEach(function (p) {
      var rows = p.querySelectorAll('.set-row'), any = false;
      if (rows.length) {
        rows.forEach(function (r) { var hit = r.getAttribute('data-q').indexOf(q) >= 0; r.classList.toggle('set-hide', !hit); if (hit) any = true; });
        if (any) p.classList.add('open');
      } else {
        any = p.textContent.toLowerCase().indexOf(q) >= 0;
      }
      p.classList.toggle('set-hide', !any);
    });
  }
  btns.forEach(function (b) { b.addEventListener('click', function () {
    if (search) search.value = '';
    show(b.getAttribute('data-cat'));
    // on a phone the cards fill the screen: jump to the first settings panel of the tab
    if (window.innerWidth <= 820) {
      var firstP = allPanels().filter(function (p) { return !p.classList.contains('set-hide'); })[0];
      if (firstP) firstP.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }); });
  if (search) search.addEventListener('input', function () { find(search.value); });
  var start = (location.hash.match(/cat=([a-z]+)/) || [])[1];
  var legacy = { faresPanel: 'fares', agentRulesPanel: 'agents', waTestPanel: 'whatsapp', 'grp-site': 'website' }[location.hash.replace('#', '')];
  if (form) form.addEventListener('submit', function () { form.action = location.pathname + location.hash; });   // come back to the same tab after Save
  var first = function () { show(start || legacy || (btns[0] && btns[0].getAttribute('data-cat'))); };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', first); else first();
})();
</script>

<?php if ($canEdit):
  $testPhone = Settings::officePhone();
?>
<div class="panel set-in" data-cat="whatsapp" id="waTestPanel">
  <h2>📲 Test WhatsApp ticket delivery</h2>
  <?php
    // Notify is not bootstrap-loaded (events.php pulls it lazily), so this
    // page asks for it before reading the sender-breaker state.
    require_once INCLUDE_PATH . '/notify.php';
    // Only the Twilio driver can be paused by the breaker — a leftover row must
    // not accuse a Cloud API / click-to-chat setup of refusing anything.
    $waPause = Settings::getString('whatsapp_driver', 'click_to_chat') === 'twilio' ? Notify::twilioPause() : null;
  if ($waPause !== null): ?>
  <p style="margin:-4px 0 14px;padding:11px 13px;border-radius:9px;background:#FFF4E5;color:#8a4b00;border:1px solid #ffcc80;font-size:13.5px;line-height:1.55">
    ⏸️ <b>Automatic WhatsApp is paused.</b> Twilio refused the account
    <?= $waPause['message'] !== '' ? '(' . Security::e($waPause['message']) . ')' : '(code ' . (int) $waPause['code'] . ')' ?>,
    so tickets are going out as one-tap click-to-chat links instead of costing every sale a failed API call.
    It retries by itself after <b><?= Security::e(date('H:i', $waPause['until'])) ?></b> — or send a test below:
    a successful test resumes automatic delivery immediately.
  </p>
  <?php endif; ?>
  <p class="muted" style="margin:-4px 0 14px;max-width:640px">
    Sends a real WhatsApp to the number below through your current settings, so you can confirm
    tickets will reach customers. Set <span class="mono">whatsapp_driver</span> = <b>twilio</b> and fill
    the Twilio SID / Auth Token / sender above (then <b>Save</b>) before testing.
    On the Twilio <b>sandbox</b>, the test phone must first send the join code to your sandbox number once.
  </p>
  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <input type="tel" id="waTestPhone" placeholder="+9198XXXXXXXX or +97798XXXXXXXX"
           value="<?= Security::e($testPhone) ?>"
           style="flex:1;min-width:210px;padding:9px 11px;border:1px solid var(--line);border-radius:8px">
    <select id="waTestCountry" style="padding:9px;border:1px solid var(--line);border-radius:8px">
      <option value="">Country: Auto</option>
      <option value="in">🇮🇳 India (+91)</option>
      <option value="np">🇳🇵 Nepal (+977)</option>
    </select>
    <button class="btn" type="button" id="waTestBtn">Send test</button>
  </div>
  <div id="waTestResult" style="margin-top:12px;display:none;padding:11px 13px;border-radius:9px;font-size:13.5px;line-height:1.5"></div>
</div>
<script>
(function(){
  var btn=document.getElementById('waTestBtn'), out=document.getElementById('waTestResult');
  if(!btn) return;
  function show(kind,msg){
    out.style.display='block';
    out.style.background = kind==='ok' ? 'var(--success-soft)' : 'var(--warning-soft)';
    out.style.color      = 'var(--ink)';
    out.style.border     = '1px solid ' + (kind==='ok' ? 'var(--success)' : 'var(--warning)');
    out.textContent      = (kind==='ok' ? '✅ ' : '⚠️ ') + msg;
  }
  btn.onclick=function(){
    var phone=(document.getElementById('waTestPhone').value||'').trim();
    if(!phone){ show('bad','Enter a phone number first.'); return; }
    btn.disabled=true; var old=btn.textContent; btn.textContent='Sending…';
    var fd=new FormData();
    fd.append('phone', phone);
    fd.append('country', document.getElementById('waTestCountry').value);
    fd.append('<?= $k ?>', '<?= $csrf ?>');
    fetch('notify-test.php', { method:'POST', body:fd, credentials:'same-origin' })
      .then(function(r){ return r.json(); })
      .then(function(j){ show(j && j.ok ? 'ok' : 'bad', (j && j.detail) || (j && j.ok ? 'Sent.' : 'Send failed.')); })
      .catch(function(){ show('bad','Could not reach the server — check your connection and try again.'); })
      .finally(function(){ btn.disabled=false; btn.textContent=old; });
  };
})();
</script>

<div class="panel set-in" data-cat="notify" id="smsTestPanel">
  <h2>📩 Test SMS ticket delivery</h2>
  <p class="muted" style="margin:-4px 0 14px;max-width:640px">
    Sends a real SMS through Twilio. Tick <span class="mono">sms_enabled</span>, fill the
    Twilio <b>SID / Auth Token</b> (same as WhatsApp) and <span class="mono">twilio_sms_from</span>
    (an <b>SMS-capable</b> Twilio number — not the WhatsApp sender) above, then <b>Save</b> before testing.
    Every send — success or failure — is recorded in the message log.
  </p>
  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <input type="tel" id="smsTestPhone" placeholder="+9198XXXXXXXX or +97798XXXXXXXX"
           value="<?= Security::e($testPhone) ?>"
           style="flex:1;min-width:210px;padding:9px 11px;border:1px solid var(--line);border-radius:8px">
    <select id="smsTestCountry" style="padding:9px;border:1px solid var(--line);border-radius:8px">
      <option value="">Country: Auto</option>
      <option value="in">🇮🇳 India (+91)</option>
      <option value="np">🇳🇵 Nepal (+977)</option>
    </select>
    <button class="btn" type="button" id="smsTestBtn">Send test SMS</button>
  </div>
  <div id="smsTestResult" style="margin-top:12px;display:none;padding:11px 13px;border-radius:9px;font-size:13.5px;line-height:1.5"></div>
</div>
<script>
(function(){
  var btn=document.getElementById('smsTestBtn'), out=document.getElementById('smsTestResult');
  if(!btn) return;
  function show(kind,msg){
    out.style.display='block';
    out.style.background = kind==='ok' ? 'var(--success-soft)' : 'var(--warning-soft)';
    out.style.color      = 'var(--ink)';
    out.style.border     = '1px solid ' + (kind==='ok' ? 'var(--success)' : 'var(--warning)');
    out.textContent      = (kind==='ok' ? '✅ ' : '⚠️ ') + msg;
  }
  btn.onclick=function(){
    var phone=(document.getElementById('smsTestPhone').value||'').trim();
    if(!phone){ show('bad','Enter a phone number first.'); return; }
    btn.disabled=true; var old=btn.textContent; btn.textContent='Sending…';
    var fd=new FormData();
    fd.append('phone', phone);
    fd.append('country', document.getElementById('smsTestCountry').value);
    fd.append('channel', 'sms');
    fd.append('<?= $k ?>', '<?= $csrf ?>');
    fetch('notify-test.php', { method:'POST', body:fd, credentials:'same-origin' })
      .then(function(r){ return r.json(); })
      .then(function(j){ show(j && j.ok ? 'ok' : 'bad', (j && j.detail) || (j && j.ok ? 'Sent.' : 'Send failed.')); })
      .catch(function(){ show('bad','Could not reach the server — check your connection and try again.'); })
      .finally(function(){ btn.disabled=false; btn.textContent=old; });
  };
})();
</script>

<div class="panel set-in" data-cat="notify" id="emailTestPanel">
  <h2>📧 Test email (Gmail SMTP)</h2>
  <p class="muted" style="margin:-4px 0 14px;max-width:640px">
    Sends a real email through your SMTP settings above. For Gmail set
    <span class="mono">smtp_host</span> = smtp.gmail.com, <span class="mono">smtp_port</span> = 587,
    <span class="mono">smtp_secure</span> = tls, <span class="mono">smtp_user</span> = your Gmail address and
    <span class="mono">smtp_pass</span> = a 16-character <b>App Password</b>
    (Google Account → Security → 2-Step Verification → App Passwords — <b>not</b> the normal password),
    then <b>Save</b> before testing.
  </p>
  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <input type="email" id="emailTestTo" placeholder="you@example.com"
           style="flex:1;min-width:210px;padding:9px 11px;border:1px solid var(--line);border-radius:8px">
    <button class="btn" type="button" id="emailTestBtn">Send test email</button>
  </div>
  <div id="emailTestResult" style="margin-top:12px;display:none;padding:11px 13px;border-radius:9px;font-size:13.5px;line-height:1.5"></div>
</div>
<script>
(function(){
  var btn=document.getElementById('emailTestBtn'), out=document.getElementById('emailTestResult');
  if(!btn) return;
  function show(kind,msg){
    out.style.display='block';
    out.style.background = kind==='ok' ? 'var(--success-soft)' : 'var(--warning-soft)';
    out.style.color      = 'var(--ink)';
    out.style.border     = '1px solid ' + (kind==='ok' ? 'var(--success)' : 'var(--warning)');
    out.textContent      = (kind==='ok' ? '✅ ' : '⚠️ ') + msg;
  }
  btn.onclick=function(){
    var to=(document.getElementById('emailTestTo').value||'').trim();
    if(!to){ show('bad','Enter an email address first.'); return; }
    btn.disabled=true; var old=btn.textContent; btn.textContent='Sending…';
    var fd=new FormData();
    fd.append('email', to);
    fd.append('channel', 'email');
    fd.append('<?= $k ?>', '<?= $csrf ?>');
    fetch('notify-test.php', { method:'POST', body:fd, credentials:'same-origin' })
      .then(function(r){ return r.json(); })
      .then(function(j){ show(j && j.ok ? 'ok' : 'bad', (j && j.detail) || (j && j.ok ? 'Sent.' : 'Send failed.')); })
      .catch(function(){ show('bad','Could not reach the server — check your connection and try again.'); })
      .finally(function(){ btn.disabled=false; btn.textContent=old; });
  };
})();
</script>
<?php endif; ?>
<?php
admin_footer();
