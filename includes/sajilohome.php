<?php
/**
 * =====================================================================
 *  SajiloHome — the data a Sajilo staff screen prints inline as
 *  window.SJ_HOME (2 Dec 2026, av1 item k; Session B's contract
 *  docs/ui/SAJILO-CONTRACT.md). It is EXACTLY the /api/v2/home data for
 *  the signed-in session (HomeFeed::for), plus three page-only keys:
 *
 *    v        1 (contract version)
 *    sj_role  the screen: agent | quick | admin | driver
 *    csrf     this session's token for X-CSRF-Token on writes (page only,
 *             never in the API answer)
 *    more     every admin page this person may open, for the "थप" list
 *             (RoleMenu rows: group, label, href, icon)
 *
 *  Labels, tiles and money formatting are Session B's (42-sajilo-staff.js).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/homefeed.php';

final class SajiloHome
{
    public const ROLES = ['agent', 'quick', 'admin', 'driver'];

    /** Is the Sajilo screen on for this request? (?classic=1 = the old page)
     *  sj2 (3 Dec 2026, owner: "मेरो लागि मात्र"): sajilo_ui_users = a comma list of staff
     *  ids. Empty = everyone while the switch is ON; with ids, only those signed-in staff. */
    public static function on(): bool
    {
        if (!empty($_GET['classic']) || !Settings::getBool('sajilo_ui_on', false)) {
            return false;
        }
        $only = self::only();
        if ($only === []) {
            return true;
        }
        $admin = Auth::admin();
        return $admin !== null && in_array((int) ($admin['id'] ?? 0), $only, true);
    }

    /** sj2: the staff ids in sajilo_ui_users ([] = no list = everyone). */
    public static function only(): array
    {
        preg_match_all('/\d{1,9}/', Settings::getString('sajilo_ui_users', ''), $m);
        return array_values(array_unique(array_filter(array_map('intval', $m[0]))));
    }

    /** sj2: on for EVERYONE (customer site, drivers) - the switch with no staff list. */
    public static function forEveryone(): bool
    {
        return Settings::getBool('sajilo_ui_on', false) && self::only() === [];
    }

    /** @return array<string, mixed> */
    public static function build(string $sjRole): array
    {
        $sjRole = in_array($sjRole, self::ROLES, true) ? $sjRole : 'admin';
        $admin = Auth::admin();
        if ($admin === null) {
            return ['v' => 1, 'sj_role' => $sjRole, 'role' => 'guest'];
        }
        $role = (string) ($admin['role'] ?? '');
        $perms = $role === 'superadmin' ? [] : Auth::rolePermissions($role);
        $subject = ['kind' => 'staff', 'id' => (int) $admin['id'], 'role' => $role, 'perms' => $perms,
            'name' => (string) ($admin['full_name'] ?? '')];
        $data = HomeFeed::for($subject);
        return ['v' => 1, 'sj_role' => $sjRole] + $data + [
            'csrf' => Security::csrfToken(),
            'more' => self::more(),
        ];
    }

    /** @return list<array{group:string, label:string, href:string, icon:string}> */
    public static function more(): array
    {
        if (!function_exists('admin_hub_menu')) {
            return [];
        }
        try {
            $built = admin_hub_menu();
        } catch (Throwable $e) {
            return [];
        }
        $out = [];
        foreach ((array) ($built['pages'] ?? []) as $p) {
            $href = (string) ($p['href'] ?? '');
            if ($href === '') {
                continue;
            }
            $out[] = [
                'group' => (string) ($p['hub_label'] ?? ''),
                'label' => function_exists('admin_hub_label') ? admin_hub_label($p) : (string) ($p['label'] ?? $href),
                'href'  => str_starts_with($href, '/') ? $href : '/admin/' . $href,
                'icon'  => (string) ($p['icon'] ?? ''),
            ];
        }
        return $out;
    }
}
