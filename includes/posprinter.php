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

    /**
     * bp1 (27 Dec 2026, owner: "print sano ra fikka"): the one look of every 72 mm slip - the ticket,
     * the test print and the POS bill. pos/pos.js carries the same lines for the time there is no
     * internet; tests/bp1-big-print-test.php keeps the two alike.
     */
    public const SLIP_CSS = <<<'CSS'
body{margin:0;width:72mm;font:600 16px/1.32 "Segoe UI","Nirmala UI","Noto Sans Devanagari",Arial,sans-serif;color:#000;background:#fff}
*{box-sizing:border-box}
h1{font-size:21px;line-height:1.15;margin:0;text-align:center;font-weight:900}
.logo{display:block;margin:0 auto 4px;height:17mm;max-width:60mm;image-rendering:auto}
.c{text-align:center}.sm{font-size:13.5px}.b{font-weight:800}
hr{border:0;border-top:2px dashed #000;margin:7px 0}
table{width:100%;border-collapse:collapse}td{padding:2px 0;vertical-align:top}td:last-child{text-align:right;font-weight:800;padding-left:8px;overflow-wrap:anywhere}.n{white-space:nowrap}
.no,.pnr{font-size:23px;font-weight:900;text-align:center;letter-spacing:.02em;margin:2px 0}
.inv{background:#000;color:#fff;text-align:center;font-size:18px;font-weight:900;padding:5px;margin:6px 0}
.nm{font-size:26px;font-weight:900;line-height:1.2;overflow-wrap:anywhere}
.hero{display:flex;flex-wrap:wrap;gap:4px 12px;justify-content:space-between;margin:5px 0}.hero div{flex:0 1 auto}.hero small{display:block;font-size:13px;font-weight:700}.hero b{display:block;font-size:25px;line-height:1.15;font-weight:900;overflow-wrap:anywhere}
.seat{border:3px solid #000;border-radius:6px;padding:3px 4px;margin:6px 0;text-align:center}.seat small{display:block;font-size:14px;font-weight:800}.seat b{display:block;font-size:44px;line-height:1.05;font-weight:900;overflow-wrap:anywhere}
.tot td,.big{font-size:24px;font-weight:900}
.box{border:2px solid #000;padding:5px;text-align:center;font-weight:900;font-size:17px;margin:6px 0}.box .sm{font-weight:700}
.qr{display:block;margin:6px auto;width:34mm;height:34mm;image-rendering:pixelated}
CSS;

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
            /* bp1: no upload of its own = the black-and-white emblem made for thermal paper (the colour one prints grey) */
            $bw = ROOT_PATH . '/pos/logo-bw.png';
            if ($own === '' && is_file($bw)) {
                $file = $bw;
            }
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
