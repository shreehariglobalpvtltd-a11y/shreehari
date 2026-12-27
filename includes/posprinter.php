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
body{margin:0;width:72mm;font:600 14.5px/1.22 "Segoe UI","Nirmala UI","Noto Sans Devanagari",Arial,sans-serif;color:#000;background:#fff}
*{box-sizing:border-box}
.hd{display:flex;align-items:center;justify-content:center;gap:7px;margin:0 0 4px}.hd .logo{margin:0}.hd h1{text-align:left}
h1{font-size:16px;line-height:1.1;margin:0;text-align:center;font-weight:900}
.logo{display:block;margin:0 auto 3px;height:9mm;max-width:24mm;image-rendering:auto}
.c{text-align:center}.sm{font-size:12px;line-height:1.15}.b{font-weight:800}
hr{border:0;border-top:2px dashed #000;margin:4px 0}
table{width:100%;border-collapse:collapse}td{padding:1px 0;vertical-align:baseline}td:last-child{text-align:right;font-weight:800;padding-left:6px;overflow-wrap:break-word}.n{white-space:nowrap}.two td{white-space:nowrap}
.no,.pnr{font-size:20px;line-height:1.15;font-weight:900;text-align:center;letter-spacing:.02em;margin:1px 0}
.inv{background:#000;color:#fff;text-align:center;font-size:17px;line-height:1.2;font-weight:900;padding:3px;margin:3px 0}
.nm{font-size:25px;font-weight:900;line-height:1.12;margin:2px 0;overflow-wrap:anywhere}
.top{display:flex;gap:7px;align-items:stretch;margin:3px 0}.top small{display:block;font-size:12px;line-height:1.1;font-weight:700}.when{flex:1 1 0;min-width:0}.when b{display:block;font-size:24px;line-height:1.08;font-weight:900}
.seat{border:3px solid #000;border-radius:6px;padding:2px 6px;text-align:center;flex:0 1 auto;min-width:27mm;max-width:40mm}.seat b{display:block;font-size:38px;line-height:1.02;font-weight:900;overflow-wrap:anywhere}.seat.many b{font-size:25px}
.bus{font-size:23px;line-height:1.12;font-weight:900}.rt{font-size:18px;line-height:1.2;font-weight:900}
.qrs{display:flex;justify-content:space-around;align-items:flex-start;gap:6px;margin:2px 0 0}.qrs div{text-align:center;font-size:12px;line-height:1.15;font-weight:800;max-width:35mm}
.qr{display:block;margin:0 auto 1px;width:23mm;height:23mm;max-width:100%;image-rendering:pixelated}
.tot td,.big{font-size:22px;line-height:1.15;font-weight:900}
.seal{display:flex;align-items:center;justify-content:center;gap:8px;border:2px solid #000;border-radius:8px;padding:2px 6px;margin:3px 0;font-size:12px;line-height:1.2;font-weight:700}.seal img{height:11mm;max-width:22mm;filter:grayscale(1) contrast(3)}.seal b{font-size:17px;white-space:nowrap}
.box{border:2px solid #000;padding:2px 4px;text-align:center;font-weight:900;font-size:14.5px;line-height:1.2;margin:2px 0}.box .sm{font-weight:700}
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
