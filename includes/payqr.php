<?php
/**
 * =====================================================================
 *  includes/payqr.php — the payment QR library (25 Nov 2026, mp4).
 *
 *  Owner: "qr code haru sab upload garne system bandinus, admin panel
 *  baata update garn milos". Until now there was ONE Nepal QR picture
 *  (settings nepal_esewa_qr). Now any number of QR pictures live in
 *  pay_qr_codes (database/upgrade-2026-11-25-mp4-qr-library.sql), each with:
 *
 *    country    NP | IN
 *    kind       esewa | fonepay | khalti | gibl (Global IME bank) | bank | upi
 *    label      the office's own name for it ("NPJ counter eSewa")
 *    payee      the id / number / VPA printed under it
 *    desk_code  the counter (counter_locations.code) it belongs to, or NULL
 *    is_default the QR a ticket of that country prints when its desk has none
 *    is_active  off = never printed, kept in the list
 *
 *  Files: uploads/payqr/qr-<random>.png, re-encoded to PNG (never stored as
 *  sent), at most 900 px on the long side - the same handler as the old
 *  eSewa QR on admin/owner-setup.php.
 *
 *  Which QR a ticket prints - ONE resolver, PayQr::resolve($booking), read by
 *  the ticket, pay.php and ManualQrAdapter alike (picture + payee + wallet
 *  word always from the same row):
 *    1. an active QR of the ticket's issuing desk (deskOf: bookings.counter_code,
 *       the desk frozen on the sale, else the seller's profile desk) for that
 *       country, with its picture on disk;
 *    2. else the country's active default (never a desk's own QR);
 *    3. else the old single setting (nepal_esewa_qr) and the fixed
 *       esewa-qr files - exactly as before this library.
 *  India keeps the dynamic UPI QR (amount + PNR, from upi_id) first; the IN
 *  default picture is used only where a static UPI picture is needed (the
 *  pay page when the dynamic QR cannot be drawn).
 *
 *  Old readers keep working: the NP default's file is written back into
 *  nepal_esewa_qr (syncLegacy) after every change, and the old single QR is
 *  brought into the library once as the NP default (importLegacy).
 *
 *  Safe before the migration: ready() is false and every reader falls back
 *  to the old setting. Never throws to a reader.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class PayQr
{
    public const TABLE = 'pay_qr_codes';

    /** kind => what the office calls it */
    public const KINDS = [
        'esewa'   => 'eSewa',
        'fonepay' => 'Fonepay',
        'khalti'  => 'Khalti',
        'gibl'    => 'Global IME Bank',
        'bank'    => 'अरू बैंक · Other bank',
        'upi'     => 'UPI',
    ];

    public const COUNTRIES = ['NP' => '🇳🇵 नेपाल · Nepal', 'IN' => '🇮🇳 भारत · India'];

    /** A stored QR file (both the new qr-… names and the old esewa-npj-… one). */
    public const FILE_RX = '#^uploads/payqr/[a-z0-9-]+\.png$#';

    public const MAX_BYTES = 3 * 1024 * 1024;

    /** The old single Nepal QR (and its id / name) was copied in once. */
    public const LEGACY_FLAG = 'pay_qr_legacy_imported';

    private static ?bool $ready = null;

    /** @var list<array<string,mixed>>|null every row, memoised for one request */
    private static ?array $rows = null;

    private function __construct() {}

    /* =================================================================
     *  Reading
     * ================================================================= */

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Database::fetch("SHOW TABLES LIKE 'pay_qr_codes'") !== null;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** Forget the memo (after the migration ran, or after a write). */
    public static function reset(): void
    {
        self::$ready = null;
        self::$rows = null;
        self::$sellerDesk = [];
    }

    /** @return list<array<string,mixed>> */
    private static function rows(): array
    {
        if (self::$rows === null) {
            self::$rows = [];
            if (self::ready()) {
                try {
                    self::$rows = Database::fetchAll('SELECT * FROM pay_qr_codes ORDER BY country DESC, is_default DESC, sort, id');
                } catch (Throwable $e) {
                    self::$rows = [];
                }
            }
        }
        return self::$rows;
    }

    /** @return list<array<string,mixed>> */
    public static function all(?string $country = null, bool $activeOnly = false): array
    {
        $out = [];
        foreach (self::rows() as $r) {
            if ($country !== null && (string) $r['country'] !== $country) {
                continue;
            }
            if ($activeOnly && (int) $r['is_active'] !== 1) {
                continue;
            }
            $out[] = $r;
        }
        return $out;
    }

    public static function get(int $id): ?array
    {
        foreach (self::rows() as $r) {
            if ((int) $r['id'] === $id) {
                return $r;
            }
        }
        return null;
    }

    /** The absolute path of a row's picture when it is a valid file on disk, else ''. */
    public static function absPath(?array $row): string
    {
        if ($row === null) {
            return '';
        }
        $rel = ltrim(str_replace('\\', '/', (string) ($row['file'] ?? '')), '/');
        if ($rel === '' || preg_match(self::FILE_RX, $rel) !== 1) {
            return '';
        }
        $p = rtrim(str_replace('\\', '/', ROOT_PATH), '/') . '/' . $rel;
        $sz = is_file($p) ? (int) @filesize($p) : 0;
        return $sz > 0 && $sz < self::MAX_BYTES ? $p : '';
    }

    /** The picture inline (data: URI), so it shows even where /uploads/ is closed to the web. */
    public static function dataUri(?array $row): string
    {
        $p = self::absPath($row);
        if ($p === '') {
            return '';
        }
        $raw = (string) @file_get_contents($p);
        return $raw === '' ? '' : 'data:image/png;base64,' . base64_encode($raw);
    }

    /** The country's active default (or null). */
    public static function defaultFor(string $country): ?array
    {
        foreach (self::all($country, true) as $r) {
            if ((int) $r['is_default'] === 1) {
                return $r;
            }
        }
        return null;
    }

    /** An active QR of this desk for this country (its default first), or null. */
    public static function forDesk(string $desk, string $country): ?array
    {
        $desk = self::cleanDesk($desk);
        if ($desk === '') {
            return null;
        }
        foreach (self::all($country, true) as $r) {
            if (strtoupper((string) ($r['desk_code'] ?? '')) === $desk && self::absPath($r) !== '') {
                return $r;
            }
        }
        return null;
    }

    /** @var array<int,string> sold_by_admin_id => that seller's profile desk, for one request */
    private static array $sellerDesk = [];

    /**
     * The desk that issued the ticket - the SAME rule for the ticket, pay.php, ManualQrAdapter
     * and smartpay (review fix: they used to disagree): the code frozen on the sale
     * (bookings.counter_code) first; an older sale without that stamp uses the seller's profile
     * desk (admin_profiles.counter_code, the agent_counter_code Ticket::loadBooking joins) - the
     * rule Ticket::issuedBy already prints. A caller whose row lacks agent_counter_code (pay.php
     * reads SELECT * FROM bookings) gets it looked up here from sold_by_admin_id, so every page
     * lands on the same desk. No desk = the country default.
     */
    public static function deskOf(array $booking): string
    {
        $stamp = self::cleanDesk((string) ($booking['counter_code'] ?? ''));
        if ($stamp !== '') {
            return $stamp;
        }
        if (array_key_exists('agent_counter_code', $booking)) {
            return self::cleanDesk((string) ($booking['agent_counter_code'] ?? ''));
        }
        $seller = (int) ($booking['sold_by_admin_id'] ?? 0);
        if ($seller <= 0) {
            return '';
        }
        if (!array_key_exists($seller, self::$sellerDesk)) {
            try {
                self::$sellerDesk[$seller] = self::cleanDesk((string) Database::scalar(
                    'SELECT counter_code FROM admin_profiles WHERE admin_id = :a LIMIT 1', ['a' => $seller], ''));
            } catch (Throwable $e) {
                self::$sellerDesk[$seller] = '';
            }
        }
        return self::$sellerDesk[$seller];
    }

    /**
     * The QR this ticket / page shows for $country: the issuing desk's own,
     * else the country default - only rows whose picture is on disk. null =
     * the library has nothing usable (the caller keeps its old path).
     */
    public static function pick(?array $booking, string $country = 'NP'): ?array
    {
        try {
            if (!self::ready()) {
                return null;
            }
            if ($booking !== null) {
                $d = self::forDesk(self::deskOf($booking), $country);
                if ($d !== null) {
                    return $d;
                }
            }
            $def = self::defaultFor($country);
            return $def !== null && self::absPath($def) !== '' ? $def : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * THE one answer for "which payment QR, which id beside it, which wallet word" - the ticket
     * (Ticket::paymentQr / esewaQrFile), pay.php and ManualQrAdapter (smartpay) all read this,
     * so the picture, the payee and its kind always come from the SAME source for the SAME desk:
     *
     *   a library row (the issuing desk's QR, else the country default):
     *       file = its picture, payee = ITS payee only (never another wallet's id: a row without
     *       a payee prints the QR with no id), kind = its own wallet word ("Khalti", "Global IME")
     *   no usable row (NP): the old single set-up - the nepal_esewa_qr picture / the fixed
     *       esewa-qr files with the caller's own id ($fallbackId, else nepal_esewa_id), "eSewa" -
     *       exactly as before the library. A picture that belongs to a library row which is
     *       switched off / not the default is never printed this way.
     *   IN without a row: nothing (the dynamic UPI QR is the caller's own first choice).
     *
     * @return array{file: string, payee: string, name: string, kind: string, row: ?array, source: string}
     *         source: 'desk' | 'default' (library) | 'legacy' | '' (nothing at all)
     */
    public static function resolve(?array $booking, string $country = 'NP', string $fallbackId = '', string $fallbackName = ''): array
    {
        $row = self::pick($booking, $country);
        if ($row !== null) {
            $isDesk = trim((string) ($row['desk_code'] ?? '')) !== '';
            $payee  = trim((string) ($row['payee'] ?? ''));
            $name   = '';
            /* review fix: the NP default eSewa row with no id of its own keeps printing the old
               eSewa id (nepal_esewa_id), as the ticket did before the library - only for an
               eSewa row (an eSewa id under a Khalti / bank QR would send money to the wrong wallet). */
            if ($payee === '' && !$isDesk && $country === 'NP' && (string) ($row['kind'] ?? '') === 'esewa') {
                $payee = trim($fallbackId);
                $name  = $payee !== '' ? trim($fallbackName) : '';
                if ($payee === '') {
                    $payee = trim(Settings::getString('nepal_esewa_id', ''));
                    $name  = $payee !== '' ? trim(Settings::getString('nepal_esewa_name', '')) : '';
                }
            }
            return [
                'file'   => self::absPath($row),
                'payee'  => $payee,
                'name'   => $name,
                'kind'   => self::printLabel((string) ($row['kind'] ?? '')),
                'row'    => $row,
                'source' => $isDesk ? 'desk' : 'default',
            ];
        }
        if ($country !== 'NP') {
            return ['file' => '', 'payee' => '', 'name' => '', 'kind' => 'UPI', 'row' => null, 'source' => ''];
        }
        $file = self::legacyFile();
        $id   = trim($fallbackId);
        $name = trim($fallbackName);
        if ($id === '') {
            $id   = trim(Settings::getString('nepal_esewa_id', ''));
            $name = $id !== '' ? trim(Settings::getString('nepal_esewa_name', '')) : '';
        }
        return ['file' => $file, 'payee' => $id, 'name' => $name, 'kind' => 'eSewa', 'row' => null,
                'source' => $file !== '' || $id !== '' ? 'legacy' : ''];
    }

    /**
     * qa1 (30 Nov 2026): is this booking a NEPAL sale - NPR frozen on the sale, or a Nepal desk /
     * Nepal company entity? The same test as pay.php ($npSaleish), ManualQrAdapter and
     * AiTools::nepalPay. Only such a sale is offered the Nepal company's QR (an India-company
     * ticket never pays into the Nepal account), and only such a sale skips the India UPI QR.
     * A phone number alone (+977) does not make a sale Nepal: the ticket goes by the sale.
     */
    public static function isNepalSale(array $booking): bool
    {
        try {
            if (strtoupper((string) ($booking['fx_currency'] ?? '')) === 'NPR' && (float) ($booking['fx_total'] ?? 0) > 0) {
                return true;
            }
            if (!class_exists('CounterDesk', false) && is_file(__DIR__ . '/counterdesk.php')) {
                require_once __DIR__ . '/counterdesk.php';   // companyFor reads the desk's own entity
            }
            $co = Settings::companyFor((string) ($booking['counter_code'] ?? ''), (string) ($booking['entity'] ?? ''));
            return ($co['saleEntity'] ?? 'IN') === 'NP' || ($co['entity'] ?? 'IN') === 'NP';
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * qa1: the रू a Nepal sale still owes for $dueInr - the NPR frozen on the sale (scaled to what
     * is still due), else the INR due x npr_per_inr. The same sum pay.php / ManualQrAdapter show.
     */
    public static function nprDue(array $booking, float $dueInr): float
    {
        $total = (float) ($booking['total_amount'] ?? 0);
        if (strtoupper((string) ($booking['fx_currency'] ?? '')) === 'NPR' && (float) ($booking['fx_total'] ?? 0) > 0 && $total > 0) {
            return round((float) $booking['fx_total'] * $dueInr / $total);
        }
        return round($dueInr * Settings::getFloat('npr_per_inr', 1.6));
    }

    /**
     * qa1: a merchant QR (Fonepay terminal, eSewa / Khalti merchant) is STATIC - no amount and no
     * reference inside it. Without the PNR in the remarks the office cannot match the money to the
     * booking (every r7 fare is the same रू 3,520; PayCredits auto-matches only by the PNR).
     */
    public static function remarksNote(string $pnr): string
    {
        $pnr = trim($pnr);
        return $pnr === ''
            ? 'Remarks मा PNR लेख्नुहोस् · Write the PNR in remarks'
            : 'Remarks मा ' . $pnr . ' लेख्नुहोस् · Write ' . $pnr . ' in remarks';
    }

    /**
     * qa1: the Nepal pay answer for a WhatsApp message / picture, or null when this is not a Nepal
     * sale (switch wa_nepal_no_upi_qr_on, default 1, the fx4 bot switch) or the Nepal side has
     * nothing to pay into (no QR picture and no id) - the caller then keeps its old (UPI) path.
     * @return array{kind: string, payee: string, name: string, file: string, npr: float}|null
     */
    public static function nepalPayFor(array $booking, float $dueInr): ?array
    {
        try {
            if ($dueInr <= 0 || !Settings::getBool('wa_nepal_no_upi_qr_on', true) || !self::isNepalSale($booking)) {
                return null;
            }
            $co = Settings::companyFor((string) ($booking['counter_code'] ?? ''), (string) ($booking['entity'] ?? ''));
            $r  = self::resolve($booking, 'NP', trim((string) ($co['payEsewa'] ?? '')));
            $payee = trim((string) $r['payee']);
            $file  = (string) $r['file'];
            if ($payee === '' && $file === '') {
                return null;
            }
            $kind = trim((string) $r['kind']) !== '' ? trim((string) $r['kind']) : 'eSewa';
            return ['kind' => $kind, 'payee' => $payee, 'name' => (string) $r['name'], 'file' => $file,
                    'npr' => self::nprDue($booking, $dueInr)];
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * qa1: the payee is worth printing in a chat message only when a person can type it into a
     * wallet (an eSewa / Khalti id, a bank account). A Fonepay merchant "Terminal 22…" is scan-only.
     */
    public static function payeeTypeable(string $kind, string $payee): bool
    {
        return trim($payee) !== '' && strcasecmp(trim($kind), 'Fonepay') !== 0 && stripos($payee, 'terminal') === false;
    }

    /**
     * review fix: resolve() for the app (index.php boot, api/track.php) - the picture as a
     * site URL, with ITS payee and wallet word, so the in-app ticket never pairs one source's
     * picture with another's id. url '' = nothing under the web root to show.
     * @return array{url: string, payee: string, kind: string, source: string}
     */
    public static function publicInfo(?array $booking, string $fallbackId = ''): array
    {
        try {
            $r = self::resolve($booking, 'NP', $fallbackId);
        } catch (Throwable $e) {
            return ['url' => '', 'payee' => '', 'kind' => 'eSewa', 'source' => ''];
        }
        $root = rtrim(str_replace('\\', '/', ROOT_PATH), '/') . '/';
        $file = str_replace('\\', '/', (string) $r['file']);
        $url  = $file !== '' && str_starts_with($file, $root) ? '/' . ltrim(substr($file, strlen($root)), '/') : '';
        return ['url' => $url, 'payee' => (string) $r['payee'], 'kind' => (string) $r['kind'], 'source' => (string) $r['source']];
    }

    /**
     * The old single Nepal QR picture (before / beside the library): nepal_esewa_qr, then the
     * fixed esewa-qr files. A file that belongs to a library row is skipped - that row was not
     * picked, so it is switched off, lost its default or moved to India (review fix: such a QR
     * must never keep printing through the old setting).
     */
    public static function legacyFile(): string
    {
        $root  = rtrim(str_replace('\\', '/', ROOT_PATH), '/');
        $files = ['esewa-qr.jpg', 'esewa-qr.png', 'assets/img/esewa-qr.jpg', 'assets/img/esewa-qr.png'];
        try {
            $up = ltrim(str_replace('\\', '/', Settings::getString('nepal_esewa_qr', '')), '/');
        } catch (Throwable $e) {
            $up = '';
        }
        if ($up !== '' && preg_match(self::FILE_RX, $up) === 1) {
            $inLib = false;
            foreach (self::rows() as $r) {
                if ((string) $r['file'] === $up) {
                    $inLib = true;
                    break;
                }
            }
            if (!$inLib) {
                array_unshift($files, $up);
            }
        }
        foreach ($files as $f) {
            $p = $root . '/' . $f;
            if (is_file($p) && filesize($p) > 0 && filesize($p) < self::MAX_BYTES) {
                return $p;
            }
        }
        return '';
    }

    public static function kindLabel(string $kind): string
    {
        return self::KINDS[$kind] ?? $kind;
    }

    /** kind => the short Latin word printed before the payee on tickets / pay pages */
    public const PRINT_KINDS = [
        'esewa' => 'eSewa', 'fonepay' => 'Fonepay', 'khalti' => 'Khalti',
        'gibl'  => 'Global IME', 'bank' => 'Bank', 'upi' => 'UPI',
    ];

    /** The word printed before a row's payee ("Khalti: 98…") - never "eSewa" for another wallet. */
    public static function printLabel(string $kind): string
    {
        return self::PRINT_KINDS[$kind] ?? 'QR';
    }

    /* =================================================================
     *  Writing (the admin page: super-admin, CSRF, audited there)
     * ================================================================= */

    private static function cleanDesk(string $code): string
    {
        $c = strtoupper(trim($code));
        $c = preg_replace('/[^A-Z0-9_-]/', '', $c) ?? '';
        return substr($c, 0, 16);
    }

    /**
     * Validate the form fields. @return array{0: array<string,mixed>, 1: list<string>} [fields, errors]
     */
    public static function clean(array $in): array
    {
        $bad = [];
        $country = strtoupper(trim((string) ($in['country'] ?? 'NP')));
        if (!isset(self::COUNTRIES[$country])) {
            $bad[] = 'देश NP वा IN मात्र · country NP or IN';
            $country = 'NP';
        }
        $kind = strtolower(trim((string) ($in['kind'] ?? '')));
        if (!isset(self::KINDS[$kind])) {
            $bad[] = 'QR को किसिम छान्नुहोस् · choose the kind (eSewa, Fonepay, Khalti, bank, UPI)';
            $kind = $country === 'IN' ? 'upi' : 'esewa';
        }
        $label = mb_substr(Security::clean((string) ($in['label'] ?? ''), 80), 0, 80);
        if ($label === '') {
            $label = self::kindLabel($kind);
        }
        $payee = mb_substr(Security::clean((string) ($in['payee'] ?? ''), 160), 0, 160);
        if ($payee !== '' && preg_match('/[<>]/', $payee) === 1) {
            $bad[] = 'ID / नम्बरमा < > राख्न मिल्दैन · no < > in the id';
        }
        $desk = self::cleanDesk((string) ($in['desk_code'] ?? ''));
        if ($desk !== '') {
            try {
                if (!class_exists('CounterDesk')) {
                    require_once __DIR__ . '/counterdesk.php';
                }
                if (CounterDesk::get($desk) === null) {
                    $bad[] = 'काउन्टर ' . $desk . ' भेटिएन · unknown counter';
                }
            } catch (Throwable $e) {
                // no desk list on this server: keep the code as typed
            }
        }
        $sort = max(0, min(999, (int) ($in['sort'] ?? 0)));
        return [[
            'country'   => $country,
            'kind'      => $kind,
            'label'     => $label,
            'payee'     => $payee,
            'desk_code' => $desk !== '' ? $desk : null,
            'is_active' => !empty($in['is_active']) ? 1 : 0,
            'sort'      => $sort,
        ], $bad];
    }

    /** The directory the pictures live in (created when missing). */
    public static function dir(): string
    {
        $dir = rtrim(defined('UPLOAD_PATH') ? UPLOAD_PATH : ROOT_PATH . '/uploads', '/\\') . '/payqr';
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create uploads/payqr');
        }
        return $dir;
    }

    /** A browser upload ($_FILES row) -> the stored relative path. Throws with a Nepali reason. */
    public static function storeUpload(array $f): string
    {
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($f['tmp_name'] ?? ''))) {
            throw new RuntimeException('QR को फोटो छान्नुहोस् · choose the QR image');
        }
        return self::storeImageFile((string) $f['tmp_name'], (int) ($f['size'] ?? 0));
    }

    /**
     * Re-encode one picture (PNG / JPG / WebP, 3 MB) to a PNG under uploads/payqr
     * with a random name; returns 'uploads/payqr/qr-….png'. Never keeps the file as sent.
     */
    public static function storeImageFile(string $path, int $size = -1): string
    {
        if (!is_file($path)) {
            throw new RuntimeException('QR को फोटो छान्नुहोस् · choose the QR image');
        }
        $size = $size >= 0 ? $size : (int) filesize($path);
        $mime = (function_exists('mime_content_type') ? (string) @mime_content_type($path) : '') ?: '';
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true) || $size <= 0 || $size > self::MAX_BYTES) {
            throw new RuntimeException('PNG / JPG / WebP, 3 MB सम्म');
        }
        $src = @imagecreatefromstring((string) file_get_contents($path));
        if ($src === false) {
            throw new RuntimeException('फोटो खुलेन · image could not be read');
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $sc = min(1.0, 900 / max(1, $w, $h));
        $dst = imagecreatetruecolor(max(1, (int) round($w * $sc)), max(1, (int) round($h * $sc)));
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
        $dir = self::dir();
        $name = 'qr-' . bin2hex(random_bytes(8)) . '.png';
        $ok = imagepng($dst, $dir . '/' . $name . '.tmp', 6) && rename($dir . '/' . $name . '.tmp', $dir . '/' . $name);
        imagedestroy($src);
        imagedestroy($dst);
        if (!$ok) {
            @unlink($dir . '/' . $name . '.tmp');
            throw new RuntimeException('Could not save the QR');
        }
        return 'uploads/payqr/' . $name;
    }

    /** Add a QR (fields from clean(), $file from storeImageFile). @return int the new id */
    public static function create(array $fields, string $file, int $by, bool $makeDefault = false): int
    {
        if (!self::ready()) {
            throw new RuntimeException('Migration database/upgrade-2026-11-25-mp4-qr-library.sql बाँकी · run the migration first');
        }
        if (preg_match(self::FILE_RX, $file) !== 1) {
            throw new RuntimeException('QR file not valid');
        }
        $now = date('Y-m-d H:i:s');
        $id = Database::insert(self::TABLE, [
            'country' => $fields['country'], 'kind' => $fields['kind'], 'label' => $fields['label'], 'payee' => $fields['payee'],
            'file' => $file, 'desk_code' => $fields['desk_code'], 'is_default' => 0, 'is_active' => (int) $fields['is_active'],
            'sort' => (int) $fields['sort'], 'created_by' => $by > 0 ? $by : null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        self::$rows = null;
        /* the first QR of a country becomes its default by itself - never a desk's own QR
           (review fix: a desk QR is printed on that desk's tickets only, it must not silently
           become every other desk's and the pay page's QR) */
        $deskRow = trim((string) ($fields['desk_code'] ?? '')) !== '';
        if (!$deskRow && ($makeDefault || (self::defaultFor((string) $fields['country']) === null && (int) $fields['is_active'] === 1))) {
            self::setDefault($id);
        }
        self::afterChange();
        return $id;
    }

    /** Change the fields of one QR. @return list<string> the changed field names */
    public static function update(int $id, array $fields): array
    {
        $row = self::get($id);
        if ($row === null) {
            throw new RuntimeException('QR भेटिएन · not found');
        }
        $changed = [];
        foreach (['country', 'kind', 'label', 'payee', 'desk_code', 'is_active', 'sort'] as $k) {
            if ((string) ($row[$k] ?? '') !== (string) ($fields[$k] ?? '')) {
                $changed[] = $k;
            }
        }
        if ($changed === []) {
            return [];
        }
        $upd = array_intersect_key($fields, array_flip($changed)) + ['updated_at' => date('Y-m-d H:i:s')];
        if (in_array('country', $changed, true)) {
            $upd['is_default'] = 0;   // a default belongs to its country
        }
        if ((int) ($fields['is_active'] ?? 0) !== 1) {
            $upd['is_default'] = 0;   // review fix: a QR switched off is never the ticket default
        }
        if (trim((string) ($fields['desk_code'] ?? '')) !== '') {
            $upd['is_default'] = 0;   // review fix: a QR given to one desk is that desk's only, never the country default
        }
        Database::update(self::TABLE, $upd, 'id = :i', ['i' => $id]);
        self::$rows = null;
        self::afterChange();
        return $changed;
    }

    /** Make this QR its country's ticket default (the others of that country lose it). */
    public static function setDefault(int $id): void
    {
        $row = self::get($id);
        if ($row === null) {
            throw new RuntimeException('QR भेटिएन · not found');
        }
        if (trim((string) ($row['desk_code'] ?? '')) !== '') {
            throw new RuntimeException('काउन्टरको आफ्नै QR मुख्य (default) बन्न सक्दैन — पहिले काउन्टर "कुनै पनि" मा बदल्नुहोस् · a desk QR cannot be the country default; set its desk to "any desk" first');
        }
        Database::run('UPDATE pay_qr_codes SET is_default = 0 WHERE country = :c AND id <> :i', ['c' => (string) $row['country'], 'i' => $id]);
        Database::run('UPDATE pay_qr_codes SET is_default = 1, is_active = 1, updated_at = :u WHERE id = :i', ['u' => date('Y-m-d H:i:s'), 'i' => $id]);
        self::$rows = null;
        self::afterChange();
    }

    /** A new picture for one QR; the old file is removed. @return string the old relative path */
    public static function replaceFile(int $id, string $file): string
    {
        $row = self::get($id);
        if ($row === null) {
            throw new RuntimeException('QR भेटिएन · not found');
        }
        if (preg_match(self::FILE_RX, $file) !== 1) {
            throw new RuntimeException('QR file not valid');
        }
        Database::update(self::TABLE, ['file' => $file, 'updated_at' => date('Y-m-d H:i:s')], 'id = :i', ['i' => $id]);
        self::$rows = null;
        self::afterChange();
        self::unlinkIfUnused((string) $row['file']);
        return (string) $row['file'];
    }

    /** Remove one QR and its picture. @return array<string,mixed>|null the removed row */
    public static function delete(int $id): ?array
    {
        $row = self::get($id);
        if ($row === null) {
            return null;
        }
        Database::delete(self::TABLE, 'id = :i', ['i' => $id]);
        self::$rows = null;
        self::afterChange();
        /* the old setting still points at the deleted picture (it was the NP default): it goes too */
        if (ltrim(str_replace('\\', '/', Settings::getString('nepal_esewa_qr', '')), '/') === (string) $row['file']) {
            Settings::set('nepal_esewa_qr', '', 'string', 'company');
            Settings::flush();
        }
        self::unlinkIfUnused((string) $row['file']);
        return $row;
    }

    /** Delete a picture no row (and not the old setting) points at any more. */
    private static function unlinkIfUnused(string $rel): void
    {
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        if (preg_match(self::FILE_RX, $rel) !== 1) {
            return;
        }
        foreach (self::rows() as $r) {
            if ((string) $r['file'] === $rel) {
                return;
            }
        }
        if (ltrim(str_replace('\\', '/', Settings::getString('nepal_esewa_qr', '')), '/') === $rel) {
            return;
        }
        $p = rtrim(str_replace('\\', '/', ROOT_PATH), '/') . '/' . $rel;
        if (is_file($p)) {
            @unlink($p);
        }
    }

    /** After every write: the old setting follows the NP default, cached tickets redraw. */
    private static function afterChange(): void
    {
        self::syncLegacy();
        try {
            Settings::touchTicketIdentity();
            Settings::flush();
        } catch (Throwable $e) {
            // a ticket redraws on its own next change
        }
    }

    /**
     * Keep nepal_esewa_qr = the NP default's picture, so every older reader
     * (index.php boot, owner-setup, pay pages) shows the same QR as the ticket.
     * No NP default: a setting that still points at a library picture (one that
     * was switched off, lost its default or moved to India) is cleared, so the
     * old fallback never prints a QR the office just turned off. A setting that
     * points at a file outside the library (not imported yet) is left alone.
     */
    public static function syncLegacy(): void
    {
        try {
            $def = self::defaultFor('NP');
            if ($def === null) {
                $cur = ltrim(str_replace('\\', '/', Settings::getString('nepal_esewa_qr', '')), '/');
                if ($cur !== '') {
                    foreach (self::rows() as $r) {
                        if ((string) $r['file'] === $cur) {
                            Settings::set('nepal_esewa_qr', '', 'string', 'company');
                            Settings::flush();
                            break;
                        }
                    }
                }
                return;
            }
            $file = (string) $def['file'];
            if ($file !== Settings::getString('nepal_esewa_qr', '') && preg_match(self::FILE_RX, $file) === 1) {
                Settings::set('nepal_esewa_qr', $file, 'string', 'company');
                Settings::flush();
            }
        } catch (Throwable $e) {
            Logger::warning('pay QR legacy sync failed: ' . $e->getMessage(), [], 'payments');
        }
    }

    /**
     * The old single Nepal QR (nepal_esewa_qr + nepal_esewa_id / nepal_esewa_name)
     * as the NP default. Once ($force: again for a NEW old-style upload on
     * owner-setup.php). Idempotent: a file already in the library is never
     * added twice. @return int|null the new row id, or null when nothing was added
     */
    public static function importLegacy(int $by = 0, bool $force = false): ?int
    {
        try {
            if (!self::ready() || (!$force && Settings::getBool(self::LEGACY_FLAG, false))) {
                return null;
            }
            $file = ltrim(str_replace('\\', '/', Settings::getString('nepal_esewa_qr', '')), '/');
            $id = null;
            if ($file !== '' && preg_match(self::FILE_RX, $file) === 1 && self::absPath(['file' => $file]) !== '') {
                $have = (int) Database::scalar('SELECT COUNT(*) FROM pay_qr_codes WHERE file = :f', ['f' => $file], 0);
                if ($have === 0) {
                    $payee = trim(Settings::getString('nepal_esewa_id', ''));
                    $name = trim(Settings::getString('nepal_esewa_name', ''));
                    $now = date('Y-m-d H:i:s');
                    $id = Database::insert(self::TABLE, [
                        'country' => 'NP', 'kind' => 'esewa', 'label' => 'eSewa' . ($name !== '' ? ' · ' . mb_substr($name, 0, 60) : ' (NPJ)'),
                        'payee' => mb_substr($payee, 0, 160),   // review fix: the id only - it is the line printed under the QR (the name stays in the label)
                        'file' => $file, 'desk_code' => null, 'is_default' => 0, 'is_active' => 1, 'sort' => 0,
                        'created_by' => $by > 0 ? $by : null, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    self::$rows = null;
                    self::setDefault($id);
                }
            }
            if (!$force) {
                Settings::set(self::LEGACY_FLAG, '1', 'bool', 'payments');
                Settings::flush();
            }
            return $id;
        } catch (Throwable $e) {
            Logger::warning('pay QR legacy import failed: ' . $e->getMessage(), [], 'payments');
            return null;
        }
    }

    /**
     * review fix: the office changed the old eSewa id (Payment Management Nepal tab / Owner
     * Setup). The NP default eSewa row that carried the OLD id (or none) follows it, so the
     * saved id is the one tickets and the pay page print - not a silent no-op. A row with a
     * different payee of its own (another wallet / account) is left alone.
     * @return bool true when a library row changed
     */
    public static function followLegacyId(string $oldId, string $newId): bool
    {
        try {
            if (!self::ready() || trim($oldId) === trim($newId)) {
                return false;
            }
            $def = self::defaultFor('NP');
            if ($def === null || (string) ($def['kind'] ?? '') !== 'esewa' || trim((string) ($def['desk_code'] ?? '')) !== '') {
                return false;
            }
            $cur = trim((string) ($def['payee'] ?? ''));
            if ($cur !== '' && $cur !== trim($oldId)) {
                return false;
            }
            Database::update(self::TABLE, ['payee' => mb_substr(trim($newId), 0, 160), 'updated_at' => date('Y-m-d H:i:s')],
                'id = :i', ['i' => (int) $def['id']]);
            self::$rows = null;
            self::afterChange();
            return true;
        } catch (Throwable $e) {
            Logger::warning('pay QR id follow failed: ' . $e->getMessage(), [], 'payments');
            return false;
        }
    }

    /** The old single setting was cleared on owner-setup: its library row stops being the default. */
    public static function legacyRemoved(string $oldFile): void
    {
        try {
            if (!self::ready() || $oldFile === '') {
                return;
            }
            Database::run("UPDATE pay_qr_codes SET is_default = 0 WHERE country = 'NP' AND file = :f", ['f' => ltrim($oldFile, '/')]);
            self::$rows = null;
        } catch (Throwable $e) {
            // the library keeps it; the office removes it there
        }
    }
}
