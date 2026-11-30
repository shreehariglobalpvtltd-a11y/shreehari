<?php
/**
 * =====================================================================
 *  includes/companybank.php — CompanyBank: the company's own bank account
 *  for a plain bank transfer (NEFT / IMPS / RTGS in India, a bank / Connect
 *  IPS transfer in Nepal) - 30 Nov 2026, bank1.
 *
 *  The super-admin types the account on Payment Management (one card per
 *  country). Every page that offers "bank transfer" reads it from here:
 *  the agent's "🏦 कम्पनीलाई तिर्नुहोस् · Pay the company" card and the
 *  customer's My Tickets pay box. Nothing is shown while the account
 *  number (or the account name) is empty - never a half-typed account.
 *
 *  Nepal keeps the older free-text `nepal_bank` (Admin → Company details:
 *  "bank, branch, account name, number") as a fallback when the structured
 *  Nepal fields are empty, so an account the office already typed there
 *  keeps showing.
 *
 *  Display only: no money logic, no confirmation. A person still matches
 *  every transfer to a booking / agent deposit.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class CompanyBank
{
    /** country => setting key => [label, max length] (the order the page prints them in) */
    public const KEYS = [
        'IN' => [
            'bank_in_holder'  => ['खाताको नाम · Account name', 120],
            'bank_in_account' => ['खाता नम्बर · Account number', 34],
            'bank_in_ifsc'    => ['IFSC', 11],
            'bank_in_bank'    => ['बैंक र शाखा · Bank & branch', 120],
        ],
        'NP' => [
            'bank_np_holder'  => ['खाताको नाम · Account name', 120],
            'bank_np_account' => ['खाता नम्बर · Account number', 34],
            'bank_np_bank'    => ['बैंक · Bank', 120],
            'bank_np_branch'  => ['शाखा · Branch', 120],
        ],
    ];

    public static function country(string $country): string
    {
        return strtoupper(trim($country)) === 'NP' ? 'NP' : 'IN';
    }

    /**
     * Tidy one typed value; throws with a Nepali + English reason when it can
     * not be a real account / IFSC. '' clears the field.
     */
    public static function clean(string $key, string $value): string
    {
        $spec = null;
        foreach (self::KEYS as $keys) {
            if (isset($keys[$key])) {
                $spec = $keys[$key];
            }
        }
        if ($spec === null) {
            throw new InvalidArgumentException('Unknown bank field.');
        }
        $v = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if ($v === '') {
            return '';
        }
        if (str_ends_with($key, '_account')) {
            $v = strtoupper(str_replace([' ', '-'], '', $v));
            if (!preg_match('/^[A-Z0-9]{6,34}$/', $v)) {
                throw new RuntimeException('खाता नम्बर मिलेन (६-३४ अंक/अक्षर) · account number must be 6-34 letters or digits');
            }
            return $v;
        }
        if ($key === 'bank_in_ifsc') {
            $v = strtoupper(str_replace(' ', '', $v));
            if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $v)) {
                throw new RuntimeException('IFSC मिलेन (जस्तै ICIC0001234) · IFSC must look like ICIC0001234');
            }
            return $v;
        }
        return mb_substr(Security::clean($v, (int) $spec[1]), 0, (int) $spec[1]);
    }

    /**
     * What to print for a bank transfer into this country's company account:
     * a list of [label, value] rows, [] when nothing is set up.
     *
     * @return list<array{0:string,1:string}>
     */
    public static function rows(string $country): array
    {
        $country = self::country($country);
        $out = [];
        foreach (self::KEYS[$country] as $key => [$label]) {
            $v = trim(Settings::getString($key, ''));
            if ($v !== '') {
                $out[$key] = [$label, $v];
            }
        }
        $acct   = $country === 'NP' ? 'bank_np_account' : 'bank_in_account';
        $holder = $country === 'NP' ? 'bank_np_holder' : 'bank_in_holder';
        if (isset($out[$acct], $out[$holder])) {
            return array_values($out);
        }
        if ($country === 'NP') {
            $legacy = trim(Settings::getString('nepal_bank', ''));
            if ($legacy !== '') {
                return [['बैंक खाता · Bank account', $legacy]];
            }
        }
        return [];
    }

    /** Is a bank transfer account set up for this country? */
    public static function has(string $country): bool
    {
        return self::rows($country) !== [];
    }
}
