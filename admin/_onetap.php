<?php
/**
 * =====================================================================
 *  ot1 (owner 4 Dec 2026): "jata katai same - agent panel, admin panel ani
 *  customer app ma same one click ticket; nam number matra diye, aru
 *  automatic - male/female, seat no - S Hari AI bot le decide gardinu
 *  paryo; mobile desktop lagi simple design, ticket auda animation".
 *
 *  The ONE-TAP ticket card every selling desk opens on (admin, counter,
 *  agent - admin/smartbook.php includes this at the top):
 *    name + mobile  ->  api/quick-ticket.php `bot` (TicketBot::suggest:
 *    the passenger's own history, NameGuess for ♂/♀, the next catchable
 *    bus, pickup, the safest free seat and the fare)  ->  ONE button  ->
 *    `sell` (QuickTicket::sell -> BookingService::create, the same rules
 *    as every other sale)  ->  the ticket comes out with an animation.
 *  The full SmartBook form stays one tap away ("⚙️ पूरा फारम").
 *
 *  Switch: onetap_on (default ON). 0 = the page exactly as before.
 *  tk1 (5 Dec 2026): onetap_autodl_on (default ON) - the ticket PNG downloads by itself.
 *  nf1 (20 Dec 2026): $otHome = true (admin/home.php) - the same card on top of the staff Home: the
 *  rest of the page stays, and "⚙️ पूरा फारम" opens the ticket page with its full form open (#otfull).
 *  Expects from the including page (all optional): $ownAgent, $agents,
 *  $coCode, $discOn, $discAgent, $sbDesk, $admin.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

if (!class_exists('OneTapCard', false)) {
final class OneTapCard
{
    public static function on(): bool
    {
        if (($_GET['classic'] ?? '') === '1' || ($_GET['full'] ?? '') === '1') {
            return false;   // a link straight to the full form (e.g. ?cphone= prefill) keeps it
        }
        return Settings::getBool('onetap_on', true);
    }
}
}

if (OneTapCard::on()):
    $otAdmin  = isset($admin) && is_array($admin) ? $admin : (Auth::admin() ?? []);
    $otOwn    = isset($ownAgent) && is_string($ownAgent) ? $ownAgent : '';
    $otAgents = [];
    foreach ((isset($agents) && is_array($agents) ? $agents : []) as $ag) {
        if (is_array($ag) && ($ag['code'] ?? '') !== '') {
            $otAgents[] = ['code' => (string) $ag['code'], 'name' => (string) ($ag['name'] ?? ''), 'city' => (string) ($ag['city'] ?? '')];
        }
    }
    require_once INCLUDE_PATH . '/advancepay.php';
    $otDesk = isset($sbDesk) && is_string($sbDesk) ? $sbDesk : '';
    $otCc   = 'IN';
    $otDir  = '';
    $otCur  = 'INR';
    $otRate = 1.0;
    if ($otDesk !== '' && class_exists('CounterDesk')) {
        if (CounterDesk::dialCode($otDesk) === '977') {
            $otCc = 'NP';
        }
        /* a Nepal window (NPJ / NPJD) sells the return run and takes रू: the card opens on
           Rupaidiha -> Gujarat and shows रू first (the ticket freezes NPR server-side as before) */
        $otDir  = CounterDesk::direction($otDesk);
        $otCur  = CounterDesk::currency($otDesk);
        $otRate = CounterDesk::rate($otDesk);
    }
    $otCfg = [
        'csrf'     => Security::csrfToken(),
        'own'      => $otOwn,
        'max'      => BookingService::maxSeatsFor(true),   // tix1: the desk's own limit, not a fixed 6
        'ownName'  => (string) (($otAdmin['full_name'] ?? '') ?: ($otAdmin['username'] ?? '')),
        'agents'   => $otOwn !== '' ? [] : $otAgents,
        'company'  => isset($coCode) && is_string($coCode) ? $coCode : Settings::getString('company_agent_code', 'SHG-0001'),
        'counter'  => Auth::isCounterAgent(),
        'cc'       => $otCc,
        'disc'     => !empty($discOn) ? (float) max(0.0, Settings::getFloat('counter_max_discount_pct', 15.0)) : 0.0,
        'discAgent'=> !empty($discAgent),
        'pay'      => Settings::getString('quick_ticket_default_pay', 'cash'),
        'pays'     => $otDesk !== '' && class_exists('CounterDesk') ? CounterDesk::allowedMethods($otDesk) : null,   // app1226: only the money this desk may take
        'deskAdv'  => AdvancePay::deskOn() ? ['min' => AdvancePay::deskMin()] : null,   // app1226: take a part now, the rest at boarding
        'days'     => max(1, Settings::getInt('booking_horizon_days', 30)),   // pro1: how far the card's calendar goes
        'dir'      => $otDir,
        'cur'      => $otCur,
        'rate'     => $otRate,
        'autodl'   => Settings::getBool('onetap_autodl_on', true),   // tk1: the ticket picture saves itself after the sale
        'full'     => !empty($otHome) ? '/admin/smartbook.php#otfull' : '',   // nf1: on Home the full form is the ticket page, opened on it
    ];
    $otV = static function (string $rel): string {
        $f = dirname(__DIR__) . '/' . $rel;
        return '/' . $rel . '?v=' . (is_file($f) ? (string) filemtime($f) : '1');
    };
?>
<link rel="stylesheet" href="<?= Security::e($otV('assets/css/onetap.css')) ?>">
<script>document.documentElement.classList.add(<?= !empty($otHome) ? "'ot-home'" : "'ot-on'" ?>);</script>
<section class="ot" id="otCard" aria-label="एक क्लिक टिकट · One-tap ticket"></section>
<button type="button" class="ot-more" id="otMore" aria-expanded="false">⚙️ पूरा फारम · Full form <small>(सिट आफैँ छान्ने · ID · धेरै यात्री)</small></button>
<script>window.OT_CFG = <?= json_encode($otCfg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= Security::e($otV('assets/js/43-onetap.js')) ?>" defer></script>
<?php
endif;
