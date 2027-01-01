<?php
/**
 * includes/soldvia.php - whose ticket is it: an agent's, the company's own, or a passenger who booked it themself
 * (lp1, 1 Jan 2027, owner: "har ek ticket ma agent ho ki company ho ki individual chhuttaunu paryo").
 *
 *   agent       the ticket carries an agent's name (sold_by_admin_id, or a sub-agent's) - never the company's own code
 *   company     an office or counter sale: staff, the desk, the office WhatsApp, or the company's code SHG-0001
 *   individual  booked on the website / app / link by the passenger, with no agent's code
 *
 * One rule for the ticket, the lists and the reports. kind() reads a row, sql() is the same rule for a query.
 * Display only: commission, cash and permissions never read this.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/agentwallet.php';

final class SoldVia
{
    public const LABELS = [
        'agent'      => ['एजेन्ट', 'Agent'],
        'company'    => ['कम्पनी', 'Company'],
        'individual' => ['यात्रु आफैँ', 'Individual'],
    ];

    private static ?int $company = null;

    /** The company's own selling account (setting company_agent_code), 0 when there is none. */
    public static function companyId(): int
    {
        if (self::$company === null) {
            try {
                self::$company = (int) AgentWallet::resolveAgentCodeFromString(Settings::getString('company_agent_code', 'SHG-0001'));
            } catch (Throwable) {
                self::$company = 0;
            }
        }
        return self::$company;
    }

    /** @param array<string, mixed> $b a bookings row; agent_role / seller_role when the query already joined it */
    public static function kind(array $b): string
    {
        $sold = (int) ($b['sold_by_admin_id'] ?? 0);
        if ((int) ($b['sub_agent_admin_id'] ?? 0) > 0) {
            return 'agent';
        }
        if ($sold > 0 && $sold !== self::companyId()) {
            $role = (string) ($b['agent_role'] ?? ($b['seller_role'] ?? ''));
            if ($role === '') {
                $role = (string) Database::scalar('SELECT role FROM admins WHERE id = :i', ['i' => $sold], '');
            }
            return strtolower($role) === 'agent' ? 'agent' : 'company';
        }
        return (int) ($b['booked_by_admin_id'] ?? 0) === 0 && in_array(strtolower((string) ($b['source'] ?? 'web')), ['web', 'app'], true)
            ? 'individual' : 'company';
    }

    /** The same rule in SQL; $role = an expression for the seller's role. */
    public static function sql(string $b = 'b', string $role = 'a.role'): string
    {
        $c = self::companyId();
        $by = CounterDesk::hasColumn('bookings', 'booked_by_admin_id') ? "COALESCE($b.booked_by_admin_id, 0) = 0 AND " : '';
        return "CASE WHEN COALESCE($b.sub_agent_admin_id, 0) > 0 OR (COALESCE($b.sold_by_admin_id, 0) NOT IN (0, $c) AND $role = 'agent') THEN 'agent'"
            . " WHEN COALESCE($b.sold_by_admin_id, 0) IN (0, $c) AND $by$b.source IN ('web', 'app') THEN 'individual' ELSE 'company' END";
    }

    /** "एजेन्ट · Agent" */
    public static function label(string $kind): string
    {
        return implode(' · ', self::LABELS[$kind] ?? self::LABELS['company']);
    }

    /** The coloured word for the lists of the panel. */
    public static function badge(string $kind): string
    {
        [$fg, $bg] = ['agent' => ['#1c3b72', '#e2ecfb'], 'individual' => ['#0a6b3b', '#d7f4e3']][$kind] ?? ['#7a4a00', '#ffe6c7'];
        return '<span class="pill" style="color:' . $fg . ';background:' . $bg . '">' . Security::e(self::label($kind)) . '</span>';
    }
}
