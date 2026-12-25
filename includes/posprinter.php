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

    /**
     * portal1 (25 Dec 2026): the Windows counter app - this person's own counter in a
     * window of its own, printing to the Windows default printer with no print window
     * (--kiosk-printing). Its own profile folder, because the switch is ignored while
     * the same profile is already open. Works with every printer Windows can print to.
     *
     * @return array{file: string, body: string}
     */
    public static function winApp(array $admin, string $browser): array
    {
        $browser = $browser === 'msedge' ? 'msedge' : 'chrome';
        $slug    = '';
        try {
            if (class_exists('CounterPortal') && CounterPortal::on()) {
                require_once __DIR__ . '/counterdesk.php';
                $slug = CounterPortal::slugFor((string) (CounterDesk::forAdmin((int) ($admin['id'] ?? 0))['code'] ?? ''));
            }
        } catch (Throwable $e) {
            $slug = '';
        }
        $slug = (string) preg_replace('/[^a-z0-9-]/', '', $slug);
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $base = preg_match('/^(www\.)?shreehariglobal\.(in|network)$/', $host) === 1 ? 'https://' . $host : rtrim(APP_URL, '/');
        $url  = $base . ($slug !== '' ? '/counter/' . $slug : '/admin/login.php?app=1');

        return [
            'file' => 'SHari-Counter' . ($slug !== '' ? '-' . $slug : '') . '.cmd',
            'body' => "@echo off\r\nrem S Hari Global - counter app, prints to the Windows default printer\r\n"
                . 'start "" ' . $browser . ' --kiosk-printing --no-first-run --user-data-dir="%LOCALAPPDATA%\\SHariCounter-' . $browser . '" --app="' . $url . "\"\r\n",
        ];
    }

    /**
     * The bill's logo as a data URI, '' when there is none: the Nepal company's own
     * upload (nepal_logo) on a Nepal sale, else the S Hari Global emblem.
     * Embedded, so the print never starts before the picture has arrived.
     *
     * @param array<string,mixed> $company Ticket::companyOf()
     */
    public static function logoUri(array $company): string
    {
        try {
            require_once __DIR__ . '/brand.php';
            $own  = ($company['entity'] ?? 'IN') === 'NP' ? trim(Settings::getString('nepal_logo', '')) : '';
            $file = Brand::markFile($own);
            $raw  = $file !== null ? file_get_contents($file) : false;
            if ($raw === false || $raw === '') {
                return '';
            }
            $mime = strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'png' ? 'image/png' : 'image/jpeg';

            return 'data:' . $mime . ';base64,' . base64_encode($raw);
        } catch (Throwable $e) {
            return '';
        }
    }
}
