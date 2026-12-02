<?php
/**
 * api/counter-form.php — the owner's paper forms (cc1, owner 1 Dec 2026; includes/counterform.php).
 *
 *   GET  ?action=bs&date=YYYY-MM-DD                       {bs}  (anyone; the BS date for the form)
 *   GET  ?action=autofill&day&bus[&desk][&k]              {data, hints, schedule}
 *   GET  ?action=get&id[&k&edit]                          {form}
 *   POST {action:'save', data{...}, id?, version?, client_uuid?, desk?, source?, schedule_id?, k?, edit?}
 *                                                         -> {form, duplicate, edit}
 *   POST {action:'remove', id, k?, edit?}
 *   POST {action:'ho_save', day, bus, data{...}, version?}          head office (BranchCash::mayViewBoard)
 *   POST {action:'ho_check'|'ho_approve', day, bus, version?}       checkers (BranchCash::mayCheck), never the preparer
 *   POST {action:'link_reset', desk}                                checkers: the counter's old morning link stops
 *
 * Two kinds of caller:
 *   k=<morning link>   one counter, today / yesterday, no session used at all (so no CSRF: nothing rides on
 *                      a cookie). It cannot list saved forms; `get` needs the edit key its own save answered.
 *   a signed-in admin  the panel session + CSRF (X-CSRF-Token) on every POST.
 * Every call: a rate limit and a 64 KB body cap. Answers {ok, data} or {ok:false, error, code, why}.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    define('SHG_APP', true);
}
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/counterform.php';

/** @param array<string,mixed> $data */
function cfOut(array $data, int $code = 200): never
{
    Response::json(['ok' => true, 'data' => $data], $code);
}
function cfErr(string $error, int $code = 400, string $why = ''): never
{
    Response::json(['ok' => false, 'error' => $error, 'code' => $code] + ($why !== '' ? ['why' => $why] : []), $code);
}

header('Cache-Control: no-store');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$ip     = Security::clientIp();

$body = [];
if ($method === 'POST') {
    $raw = (string) file_get_contents('php://input', false, null, 0, 65537);
    if (strlen($raw) > 65536) {
        cfErr('धेरै ठूलो · Too large.', 413);
    }
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        cfErr('Bad request.', 400);
    }
} elseif ($method !== 'GET') {
    cfErr('GET or POST only.', 405);
}
$action = (string) ($method === 'POST' ? ($body['action'] ?? '') : ($_GET['action'] ?? ''));

/* the BS date: anyone, no money anywhere */
if ($action === 'bs') {
    if (!Security::rateLimit('cform_bs', 'ip:' . $ip, 120, 60)) {
        cfErr('एकछिन पर्खनुहोस् · Wait a moment.', 429);
    }
    $d = (string) ($_GET['date'] ?? '');
    cfOut(['date' => $d, 'bs' => Security::isValidDate($d) ? CounterForm::bs($d) : '']);
}

/* cc2 (owner 2 Dec 2026): the sheet as a downloadable A4 PDF. It draws only what it is sent (cleaned and
   totalled again by normalize / hoNormalize) or the blank / demo sheet - it reads no saved form, so it
   needs no login, like the blank print page.
     GET  ?action=pdf&form=counter|ho&demo=1 | &blank=1[&desk=AMD]
     POST {action:'pdf', form:'counter'|'ho', data{...}} */
if ($action === 'pdf') {
    if (!Security::rateLimit('cform_pdf', 'ip:' . $ip, 20, 60)) {
        cfErr('एकछिन पर्खनुहोस् · Wait a moment.', 429);
    }
    require_once INCLUDE_PATH . '/counterformpdf.php';
    $src  = $method === 'POST' ? $body : $_GET;
    $isHo = (string) ($src['form'] ?? '') === 'ho';
    $demo = $method === 'GET' && (string) ($_GET['demo'] ?? '') === '1';
    $blank = $method === 'GET' && !$demo;
    try {
        if ($isHo) {
            $d = $demo ? CounterForm::demoHo() : ($blank ? CounterForm::hoBlank() : CounterForm::hoNormalize(is_array($src['data'] ?? null) ? $src['data'] : []));
            $pdf = CounterFormPdf::ho($d, ['demo' => $demo, 'blank' => $blank]);
            $name = 'SHG-Daily-Collection-Report' . ($demo ? '-DEMO' : ($blank ? '-blank' : '-' . ($d['date'] !== '' ? $d['date'] : date('Y-m-d')))) . '.pdf';
        } else {
            if ($demo) {
                $d = CounterForm::demoCounter();
            } elseif ($blank) {
                $dk = CounterForm::cleanKey($_GET['desk'] ?? '');
                $dk = $dk !== '' && !str_starts_with($dk, 'AG:') && CounterDesk::get($dk) !== null ? $dk : '';
                $d = CounterForm::emptyData($dk);
            } else {
                $d = CounterForm::normalize(is_array($src['data'] ?? null) ? $src['data'] : []);
            }
            $pdf = CounterFormPdf::counter($d, ['demo' => $demo, 'blank' => $blank]);
            $tag = preg_replace('/[^A-Za-z0-9]+/', '-', (string) ($d['counter_no'] !== '' ? $d['counter_no'] : $d['counter_name']));
            $name = 'SHG-Counter-Account' . ($demo ? '-DEMO' : ($blank ? '-blank' : ($tag !== '' ? '-' . trim((string) $tag, '-') : '') . '-' . ($d['date'] !== '' ? $d['date'] : date('Y-m-d')))) . '.pdf';
        }
    } catch (Throwable $e) {
        error_log('[cc2 pdf] ' . $e->getMessage());
        cfErr('PDF बनेन · Could not make the PDF - use Print instead.', 500, 'pdf');
    }
    CounterFormPdf::send($pdf, $name);
}

if (!CounterForm::ready()) {
    cfErr('Not set up on this server yet (database/upgrade-2026-12-01-cc1-counter-forms.sql).', 503, 'not_ready');
}

/* who: the morning link, else a signed-in admin */
$k = (string) ($method === 'POST' ? ($body['k'] ?? '') : ($_GET['k'] ?? ''));
$admin = null;
if ($k !== '') {
    if (!Security::rateLimit('cform_link', 'ip:' . $ip, 60, 60)) {
        cfErr('एकछिन पर्खनुहोस् · Too many in a minute, wait a moment.', 429);
    }
    $desk = CounterForm::parseLink($k);
    if ($desk === null) {
        cfErr('यो लिंक चल्दैन (पुरानो वा बन्द) - अफिसबाट नयाँ लिंक माग्नुहोस् · This link no longer works - ask the office for the new one.', 403, 'link');
    }
    $actor = CounterForm::actorLink($desk);
} else {
    $admin = Auth::requireAdmin();
    $actor = CounterForm::actorAdmin($admin);
    if (!$actor['office'] && !Auth::can('bookings.view') && !BranchCash::mayCheck($admin)) {
        cfErr('तपाईंको भूमिकाले मिल्दैन · Not for your role.', 403, 'role');
    }
    if ($method === 'POST' && !Security::verifyCsrf()) {
        cfErr('पेज पुरानो भयो - रिफ्रेस गर्नुहोस् · The page is old - refresh it.', 419, 'csrf');
    }
    if (!Security::rateLimit('cform_admin', 'admin:' . $actor['id'], 120, 60)) {
        cfErr('एकछिन पर्खनुहोस् · Too many in a minute, wait a moment.', 429);
    }
}

try {
    if ($method === 'GET') {
        if ($action === 'autofill') {
            $desk = isset($_GET['desk']) ? (string) $_GET['desk'] : null;
            cfOut(CounterForm::autofill($actor, (string) ($_GET['day'] ?? ''), $desk, (string) ($_GET['bus'] ?? '')));
        }
        if ($action === 'get') {
            $row = CounterForm::get((int) ($_GET['id'] ?? 0));
            if ($row === null || !CounterForm::mayOpen($actor, $row, (string) ($_GET['edit'] ?? ''))) {
                cfErr('यो फारम खोल्न मिलेन · This form cannot be opened from here.', 404, 'form');
            }
            cfOut(['form' => CounterForm::view($row)]);
        }
        if ($action === 'ho' && $admin !== null && BranchCash::mayViewBoard($admin)) {
            $day = Security::isValidDate((string) ($_GET['day'] ?? '')) ? (string) $_GET['day'] : todayISO();
            cfOut(CounterForm::hoState($day, strtoupper((string) ($_GET['bus'] ?? ''))));
        }
        cfErr('Unknown action.', 400);
    }

    if ($action === 'save') {
        if ($actor['kind'] === 'link' && !Security::rateLimit('cform_link_save', 'ip:' . $ip, 20, 60)) {
            cfErr('एकछिन पर्खनुहोस् · Too many saves in a minute.', 429);
        }
        cfOut(CounterForm::save($actor, $body));
    }
    if ($action === 'remove') {
        CounterForm::remove($actor, (int) ($body['id'] ?? 0), (string) ($body['edit'] ?? ''));
        cfOut(['removed' => (int) ($body['id'] ?? 0)]);
    }
    if ($admin === null) {
        cfErr('अफिसले मात्र · Head office only.', 403, 'role');
    }
    $day = (string) ($body['day'] ?? '');
    $bus = strtoupper(trim((string) ($body['bus'] ?? '')));
    $ver = isset($body['version']) ? (int) $body['version'] : null;
    if ($action === 'ho_save') {
        cfOut(CounterForm::hoSave($admin, $day, $bus, is_array($body['data'] ?? null) ? $body['data'] : [], $ver));
    }
    if ($action === 'ho_check' || $action === 'ho_approve') {
        cfOut(CounterForm::hoMark($admin, $day, $bus, $action === 'ho_check' ? 'check' : 'approve', $ver));
    }
    if ($action === 'link_reset') {
        cfOut(['url' => CounterForm::resetLink($admin, (string) ($body['desk'] ?? ''))]);
    }
    cfErr('Unknown action.', 400);
} catch (CounterFormError $e) {
    cfErr($e->getMessage(), $e->http, $e->why);
} catch (BranchCashError $e) {
    cfErr($e->getMessage(), $e->http, $e->why);
} catch (Throwable $e) {
    Logger::error('counter-form api: ' . $e->getMessage(), ['file' => $e->getFile(), 'line' => $e->getLine()]);
    cfErr('केही मिलेन - फेरि प्रयास गर्नुहोस् · Something went wrong, try again.', 500);
}
