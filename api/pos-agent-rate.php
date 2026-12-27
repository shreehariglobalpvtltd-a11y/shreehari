<?php
/**
 * /api/pos-agent-rate.php - each agent's ₹ per passenger, set from the ticket POS or a phone (ar1, 28 Dec 2026, owner: "agent ko dar
 * 200-400 jati pani huna sakchha, tyo rakhna milne"). The same right and the same writer as admin/people.php.
 *   GET                 { agents: [{id, code, name, rate, own}], company }    own = a rate of their own, not the company's
 *   POST {id, rate}     rate '' = back to the company's rate. New tickets only; what is in the wallet never changes.
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/agentwallet.php';
require_once INCLUDE_PATH . '/fare.php';
try {
    header('Cache-Control: no-store');
    $staff = Auth::staffActive();
    if ($staff === null || !AgentWallet::maySetRate()) {
        Response::error('दर एडमिनले मात्र राख्न सक्छ · Only the admin sets rates', 403);
    }
    Security::requireRateLimit('pos_agent_rate', 'admin:' . (int) $staff['id'], 120, 300);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        Security::requireCsrf();
        $in = Response::input();
        $id = (int) (is_scalar($in['id'] ?? null) ? $in['id'] : 0);
        if (!Database::exists("SELECT 1 FROM admins WHERE id = :i AND role = 'agent' AND is_active = 1", ['i' => $id])) {
            Response::error('एजेन्ट भेटिएन · Agent not found', 404);
        }
        $raw = trim(is_scalar($in['rate'] ?? null) ? (string) $in['rate'] : '');
        if ($raw === '') {
            AgentWallet::setCommissionOverride($id, null, null, (int) $staff['id']);
        } else {
            if (preg_match('/^\d{1,4}$/', $raw) !== 1 || (int) $raw > AgentWallet::RATE_MAX) {
                Response::error('दर ₹0 देखि ₹' . AgentWallet::RATE_MAX . ' सम्म राख्नुहोस् · Check the rate', 422);
            }
            AgentWallet::setCommissionOverride($id, 'flat', (float) $raw, (int) $staff['id']);
        }
        Settings::flush();
    }
    $fare = (float) (Fare::dirFares()['toNepal'] ?? 0);
    $own  = (int) AgentWallet::resolveAgentCodeFromString(Settings::getString('company_agent_code', 'SHG-0001'));      // the company's own number is not an agent
    $out  = [];
    foreach (AgentWallet::sellableAgents() as $a) {
        $id = AgentWallet::isStaffCode((string) $a['code']) ? 0 : (int) AgentWallet::resolveDeskCode((string) $a['code']);
        if ($id > 0 && $id !== $own) {
            $out[] = ['id' => $id, 'code' => (string) $a['code'], 'name' => (string) $a['name'], 'rate' => AgentWallet::commissionForBooking($fare, $id, 1), 'own' => AgentWallet::commissionOverrideFor($id)['mode'] !== null];
        }
    }
    Response::success(['agents' => $out, 'company' => Settings::getFloat('agent_flat_direct', 200.0)]);
} catch (PDOException $e) {
    Response::serverError($e);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    Response::serverError($e);
}
