<?php
/**
 * includes/posprinter.php — which printer profile a signed-in person uses
 * (pos1, 25 Dec 2026).
 *
 * Owner: "thermal printer ticket ko lagi setup garna milne, Nepal ra India ko
 * alag, login jastai portal anusar farak."
 *
 * The printer itself is saved on the device (assets/js/pos-printer.js,
 * localStorage) - this class only NAMES the profile: side (IN / NP, from the
 * person's own desk) and portal (agent / office, from the account). It reads
 * one profile row, writes nothing and touches no booking, fare or ticket.
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class PosPrinter
{
    public const PROFILES = [
        'IN:agent'  => '🇮🇳 भारत · India — Agent',
        'IN:office' => '🇮🇳 भारत · India — Office / Admin',
        'NP:agent'  => '🇳🇵 नेपाल · Nepal — Agent',
        'NP:office' => '🇳🇵 नेपाल · Nepal — Office / Admin',
    ];

    /** 'NP' for a Nepal-side desk, else 'IN'. Any doubt = IN (the older behaviour). */
    public static function sideFor(array $admin): string
    {
        try {
            require_once __DIR__ . '/counterdesk.php';
            $desk = CounterDesk::forAdmin((int) ($admin['id'] ?? 0));

            return Settings::isNepalDesk((string) ($desk['code'] ?? ''), (string) ($desk['name'] ?? '')) ? 'NP' : 'IN';
        } catch (Throwable $e) {
            return 'IN';
        }
    }

    public static function portalFor(): string
    {
        try {
            return Auth::isCounterAgent() ? 'agent' : 'office';
        } catch (Throwable $e) {
            return 'office';
        }
    }

    public static function profileFor(array $admin): string
    {
        return self::sideFor($admin) . ':' . self::portalFor();
    }
}
