<?php
/**
 * admin/_agent-pay.php — the "🏦 कम्पनीलाई तिर्नुहोस् · Pay the company" card (30 Nov 2026, bank1).
 *
 * Included by admin/agent-home.php (the agent's own home: pay ways + an "I paid" button) and
 * admin/agent-deposits.php (the agent's own deposit page: + the report form). Prints only; the
 * form posts to admin/agent-deposits.php
 * (act=report), which checks CSRF, the agent role and writes ONE pending agent_deposits row
 * (AgentDeposits::create). Nothing here touches the ledger - the office confirms.
 *
 * Shows: what the agent owes the office (cash held, overdue), the company's pay way for the
 * agent's desk country (India: UPI QR with the amount + note AGT<code>; Nepal: the desk's / NP
 * default QR, "Remarks मा AGT<code>", रू), the company bank account when one is set up, the
 * report form and the agent's own last deposits with their status.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(404);
    exit;
}

require_once INCLUDE_PATH . '/agentdeposits.php';

/**
 * @param int    $agentId the signed-in agent (never another id: the callers pass the session's own)
 * @param string $back    'home' (agent-home.php) | 'page' (agent-deposits.php)
 *
 * The report form (a POST) is drawn only on 'page': admin/agent-home.php stays a read-only page
 * (no POST form there) and carries a "📨 मैले तिरेँ · I paid" button to the form instead.
 */
function agent_pay_card(int $agentId, string $back = 'home'): string
{
    $e    = static fn($v): string => Security::e((string) $v);
    $c    = AgentDeposits::countryFor($agentId);
    $cur  = $c['currency'];
    $owe  = AgentDeposits::owed($agentId);
    $sym  = $cur === 'NPR' ? 'रू' : '₹';
    $oweLocal = $cur === 'NPR' ? round($owe['cash'] * $c['rate']) : $owe['cash'];
    $want = isset($_GET['pay']) ? round(max(0.0, min(AgentDeposits::MAX_AMOUNT[$cur], (float) $_GET['pay'])), 2) : $oweLocal;
    $ways = AgentDeposits::payWays($agentId, $want);
    $ref  = $ways['ref'];
    $self = $back === 'page' ? '/admin/agent-deposits.php' : '/admin/agent-home.php';
    $list = AgentDeposits::listFor($agentId, 8);

    $h  = '<div class="ap-card" id="ahPay">';
    $h .= '<h2 class="ap-h">🏦 कम्पनीलाई तिर्नुहोस् · Pay the company</h2>';
    $h .= '<div class="ap-owe"><span>अफिसलाई तिर्न बाँकी नगद · Cash due to office</span><b data-ap="owe">' . $e(inr($owe['cash'])) . '</b>'
        . ($cur === 'NPR' && $owe['cash'] > 0.5 ? '<small>≈ ' . $e(AgentDeposits::money('NPR', $oweLocal)) . '</small>' : '')
        . ($owe['overdue'] > 0 ? '<small class="ap-late">⏰ ' . (int) $owe['overdue'] . ' दिन ढिलो · day(s) late</small>' : '')
        . '</div>';

    /* amount for the QR (GET: a phone reloads the QR with the new amount) */
    $h .= '<form method="get" action="' . $e($self) . '#ahPay" class="ap-amt">'
        . '<label for="apAmt">रकम · Amount (' . $sym . ')</label>'
        . '<input id="apAmt" name="pay" type="number" inputmode="decimal" min="1" step="0.01" value="' . $e($want > 0 ? (string) $want : '') . '">'
        . '<button class="btn" type="submit">QR बनाउनुहोस् · Make QR</button></form>';

    $h .= '<div class="ap-ref">तपाईंको Reference · Your reference: <code>' . $e($ref) . '</code>'
        . '<small>Remarks / Note / Narration मा यही लेख्नुहोस् · always write this in the remarks</small></div>';

    if ($ways['upi'] !== null) {
        $u = $ways['upi'];
        $h .= '<div class="ap-way"><b>🇮🇳 UPI</b>'
            . ($u['qr'] !== '' ? '<img class="ap-qr" src="' . $e($u['qr']) . '" alt="UPI QR ' . $e($ref) . '" width="220" height="220">' : '')
            . '<div>UPI ID: <code>' . $e($u['id']) . '</code> · ' . $e($u['name']) . '</div>'
            . ($want > 0 ? '<div>रकम · Amount: <b>' . $e(inr($want)) . '</b> · Note: <code>' . $e($ref) . '</code></div>' : '')
            . '<a class="btn btn-orange ap-open" href="' . $e($u['uri']) . '">📱 UPI app मा खोल्नुहोस् · Open UPI app</a></div>';
    } elseif ($ways['np'] !== null) {
        $n = $ways['np'];
        $h .= '<div class="ap-way"><b>🇳🇵 ' . $e($n['kind']) . ' QR</b>'
            . ($n['qr'] !== '' ? '<img class="ap-qr" src="' . $e($n['qr']) . '" alt="' . $e($n['kind']) . ' QR" width="220" height="220">' : '')
            . ($n['payee'] !== '' ? '<div>ID: <code>' . $e($n['payee']) . '</code></div>' : '')
            . ($want > 0 ? '<div>रकम · Amount: <b>' . $e(AgentDeposits::money('NPR', $want)) . '</b></div>' : '')
            . '<div class="ap-note">⚠️ ' . $e($n['note']) . '</div></div>';
    } else {
        $h .= '<p class="ap-mut">' . ($c['country'] === 'NP'
            ? 'नेपालको QR अझै राखिएको छैन — अफिसलाई सोध्नुहोस् · the Nepal QR is not set up yet, ask the office.'
            : 'कम्पनीको UPI ID अझै राखिएको छैन — अफिसलाई सोध्नुहोस् · the company UPI id is not set up yet, ask the office.') . '</p>';
    }
    if ($ways['bank'] !== []) {
        $h .= '<div class="ap-way"><b>🏛️ बैंक ट्रान्सफर · Bank transfer</b><dl class="ap-bank">';
        foreach ($ways['bank'] as [$k, $v]) {
            $h .= '<dt>' . $e($k) . '</dt><dd><code>' . $e($v) . '</code></dd>';
        }
        $h .= '</dl><div class="ap-note">Remarks / Narration: <code>' . $e($ref) . '</code></div></div>';
    }

    /* the report form - on admin/agent-deposits.php; the home links to it */
    if ($back !== 'page' && AgentDeposits::ready()) {
        $h .= '<a class="btn btn-orange ap-open" id="apIPaid" href="/admin/agent-deposits.php' . ($want > 0 ? '?pay=' . rawurlencode((string) $want) : '') . '#apForm">📨 मैले तिरेँ — UTR पठाउनुहोस् · I paid, send the UTR</a>'
            . '<p class="ap-mut">अफिसले बैंकमा हेरेर Confirm गरेपछि मात्र तपाईंको बाँकीबाट घट्छ · your due goes down only after the office checks the bank and confirms.</p>';
    } elseif (!AgentDeposits::ready()) {
        $h .= '<p class="ap-mut">⚙️ "मैले तिरेँ" फारम छिट्टै · the report form opens after the office update (migration).</p>';
    } else {
        $h .= '<form method="post" action="/admin/agent-deposits.php" enctype="multipart/form-data" class="ap-form" id="apForm" autocomplete="off">'
            . Security::csrfField()
            . '<input type="hidden" name="act" value="report"><input type="hidden" name="back" value="' . $e($back === 'page' ? 'page' : 'home') . '">'
            . '<h3>📨 तिरेपछि यहाँ लेख्नुहोस् · After paying, tell the office</h3>'
            . '<label>तिरेको रकम · Amount paid (' . $sym . ')<input name="amount" type="number" inputmode="decimal" min="1" step="0.01" required value="' . $e($want > 0 ? (string) $want : '') . '"></label>'
            . '<label>UTR / Transaction ID<input name="utr" required minlength="6" maxlength="60" pattern="[A-Za-z0-9 \-/]{6,60}" placeholder="' . ($c['country'] === 'NP' ? 'जस्तै 0A1B2C3D' : 'e.g. 433512345678') . '"></label>'
            . '<label>तिरेको मिति · Date paid<input name="paid_on" type="date" required value="' . $e(todayISO()) . '" max="' . $e(todayISO()) . '" min="' . $e(addDaysISO(todayISO(), -AgentDeposits::BACK_DAYS)) . '"></label>'
            . '<label>Screenshot (optional · JPG / PNG)<input name="proof" type="file" accept="image/jpeg,image/png,image/webp"></label>'
            . '<label class="ap-wide">नोट · Note (optional)<input name="note" maxlength="200"></label>'
            . '<button class="btn btn-orange ap-wide" type="submit">📨 अफिसलाई पठाउनुहोस् · Send to the office</button>'
            . '<p class="ap-mut ap-wide">अफिसले बैंकमा हेरेर Confirm गरेपछि मात्र तपाईंको बाँकीबाट घट्छ · your due goes down only after the office checks the bank and confirms.</p>'
            . '</form>';
    }

    if ($list !== []) {
        $h .= '<h3 class="ap-h3">मेरा जम्मा · My deposits</h3><div class="ap-list">';
        foreach ($list as $d) {
            $st = (string) $d['status'];
            $cr = AgentDeposits::creditedOf($d);
            $h .= '<div class="ap-row ' . $e($st) . '" data-deposit="' . (int) $d['id'] . '">'
                . '<div><b>' . $e(AgentDeposits::money((string) $d['currency'], (float) $d['amount'])) . '</b> · UTR <code>' . $e(AgentDeposits::displayUtr((string) $d['utr'])) . '</code></div>'
                . '<div class="ap-mut">' . $e((string) ($d['paid_on'] ?? '')) . ' · <span class="ap-st">' . $e(AgentDeposits::statusLabel($st)) . '</span>'
                . ($st === 'confirmed' ? ' · ' . $e(inr($cr['credited'])) : '') . '</div>'
                . ($st === 'confirmed' && $cr['short'] > 0.009 ? '<div class="ap-note">⚠️ ' . $e(inr($cr['short'])) . ' खातामा लेखिएन — अफिससँग मिलाउनुहोस् · not credited, settle it with the office</div>' : '')
                . (($st === 'rejected' || ($st === 'confirmed' && $cr['short'] > 0.009)) && (string) ($d['decided_note'] ?? '') !== '' ? '<div class="ap-note">' . $e($d['decided_note']) . '</div>' : '')
                . '</div>';
        }
        $h .= '</div>';
    }
    $h .= '</div>';
    return $h;
}

/** The card's CSS (theme tokens only: light + dark). */
function agent_pay_css(): string
{
    return '<style>
.ap-card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px;margin:0 0 12px;color:var(--ink);min-width:0}
.ap-h{margin:0 0 10px;font-size:17px;font-weight:800}.ap-h3{margin:14px 0 6px;font-size:14px;font-weight:800}
.ap-owe{display:flex;flex-wrap:wrap;align-items:baseline;gap:4px 10px;margin:0 0 10px}
.ap-owe span{font-size:12.5px;font-weight:700;color:var(--mut);flex:1 1 100%}.ap-owe b{font-size:26px;font-variant-numeric:tabular-nums}
.ap-owe small{font-size:12.5px;color:var(--mut)}.ap-late{color:#c0392b!important;font-weight:700}
.ap-amt{display:flex;flex-wrap:wrap;gap:6px 8px;align-items:center;margin:0 0 10px}
.ap-amt label{font-size:12.5px;font-weight:700;color:var(--mut);flex:1 1 100%}
.ap-amt input,.ap-form input{min-height:44px;font-size:16px;padding:8px 10px;border:1px solid var(--line);border-radius:10px;background:var(--card);color:var(--ink);min-width:0;max-width:100%;box-sizing:border-box}
.ap-amt input{flex:1 1 140px}.ap-amt .btn{min-height:44px}
.ap-ref{background:var(--head,transparent);border:1px dashed var(--line);border-radius:12px;padding:10px 12px;margin:0 0 10px;font-size:14px;overflow-wrap:anywhere}
.ap-ref code{font-size:17px;font-weight:800}.ap-ref small{display:block;color:var(--mut);font-size:12px;margin-top:2px}
.ap-way{border:1px solid var(--line);border-radius:12px;padding:10px 12px;margin:0 0 10px;display:grid;gap:6px;font-size:13.5px;overflow-wrap:anywhere;min-width:0}
.ap-qr{display:block;width:220px;max-width:100%;height:auto;background:#fff;border:1px solid var(--line);border-radius:10px;padding:6px;box-sizing:border-box}
.ap-open{min-height:44px;display:flex;align-items:center;justify-content:center;text-align:center}
.ap-bank{display:grid;grid-template-columns:auto 1fr;gap:4px 10px;margin:0}.ap-bank dt{color:var(--mut);font-size:12.5px}.ap-bank dd{margin:0;min-width:0;overflow-wrap:anywhere}
.ap-note{font-size:12.5px;font-weight:700;color:var(--ink)}.ap-mut{font-size:12.5px;color:var(--mut);margin:4px 0}
.ap-form{display:grid;grid-template-columns:1fr 1fr;gap:8px 10px;border-top:1px solid var(--line);padding-top:12px;margin-top:4px}
.ap-form h3{grid-column:1/-1;margin:0;font-size:14px;font-weight:800}
.ap-form label{display:grid;gap:4px;font-size:12.5px;font-weight:700;color:var(--mut);min-width:0}
.ap-form .ap-wide{grid-column:1/-1}.ap-form .btn{min-height:48px;font-size:15px}
.ap-list{display:grid;gap:6px}.ap-row{border:1px solid var(--line);border-radius:12px;padding:8px 10px;font-size:13.5px;overflow-wrap:anywhere}
.ap-row.confirmed .ap-st{color:#0a8b4b;font-weight:700}.ap-row.rejected .ap-st{color:#c0392b;font-weight:700}.ap-row.pending .ap-st{font-weight:700}
@media(max-width:420px){.ap-form{grid-template-columns:1fr}}
</style>';
}
