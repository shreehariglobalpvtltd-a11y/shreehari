<?php
/**
 * =====================================================================
 *  includes/payimagenp.php — the NEPAL pay picture (qa1, 30 Nov 2026).
 *
 *  pay-image.php drew only the India UPI QR (₹, upi://pay). A Nepal sale
 *  (NPR frozen / Nepal desk / Nepal company) got that picture in WhatsApp
 *  with "UPI: … Or scan the QR above" - a QR a passenger in Nepal cannot
 *  pay. For such a sale pay-image.php now draws THIS picture instead:
 *
 *    the company + PNR + route / date,
 *    the रू still due (frozen NPR, else INR due x npr_per_inr),
 *    the Nepal QR the ticket prints (PayQr::resolve: the issuing desk's
 *    own, else the NP default - drawn as uploaded, never re-encoded into
 *    another payload), its wallet word ("Fonepay"),
 *    and "Remarks मा <PNR> लेख्नुहोस्" - a merchant QR is static (no amount,
 *    no reference), the PNR in the remarks is how the office (and
 *    PayCredits) matches the money to the booking.
 *
 *  Nothing here confirms money: the office still verifies every payment.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class PayImageNp
{
    private function __construct() {}

    /**
     * @param array<string,mixed> $booking the bookings row
     * @param array{kind: string, payee: string, name: string, file: string, npr: float} $np PayQr::nepalPayFor()
     * @return string PNG bytes
     */
    public static function render(array $booking, array $np, float $dueInr, string $company): string
    {
        $pnr = (string) ($booking['pnr'] ?? '');
        $W = 900;
        $H = 1400;
        $im = imagecreatetruecolor($W, $H);
        $white = imagecolorallocate($im, 255, 255, 255);
        $bg    = imagecolorallocate($im, 245, 247, 251);
        $navy  = imagecolorallocate($im, 16, 32, 74);
        $ink   = imagecolorallocate($im, 30, 34, 46);
        $mut   = imagecolorallocate($im, 110, 120, 140);
        $line  = imagecolorallocate($im, 210, 218, 232);
        $green = imagecolorallocate($im, 10, 124, 47);
        $red   = imagecolorallocate($im, 200, 55, 55);
        $gold  = imagecolorallocate($im, 236, 186, 90);
        $tile  = imagecolorallocate($im, 250, 251, 253);
        $orgD  = imagecolorallocate($im, 176, 72, 10);
        $remBg = imagecolorallocate($im, 255, 241, 228);

        imagefilledrectangle($im, 0, 0, $W, $H, $bg);
        $x1 = 40; $y1 = 40; $x2 = $W - 40; $y2 = $H - 40;
        imagefilledrectangle($im, $x1, $y1, $x2, $y2, $white);
        imagerectangle($im, $x1, $y1, $x2, $y2, $line);

        $font = ROOT_PATH . '/assets/fonts/NotoSansDevanagari.ttf';
        $draw = static function (float $size, int $x, int $y, int $col, string $text, bool $bold = false) use ($im, $font): void {
            if (class_exists('DevShape') && DevShape::needs($text)
                && DevShape::gdText($im, $size, $x, $y, $col, $text, $bold ? [[0, 0], [1, 0], [0, 1]] : [[0, 0]])) {
                return;
            }
            if (!is_file($font)) {
                imagestring($im, 5, $x, $y - 14, $text, $col);
                return;
            }
            $t = function_exists('dev_shape') ? dev_shape($text) : $text;
            imagettftext($im, $size, 0, $x, $y, $col, $font, $t);
            if ($bold) {
                imagettftext($im, $size, 0, $x + 1, $y, $col, $font, $t);
            }
        };
        $width = static function (float $size, string $text) use ($font): int {
            if (class_exists('DevShape') && DevShape::needs($text) && ($sw = DevShape::gdWidth($size, $text)) !== null) {
                return (int) $sw;
            }
            if (!is_file($font)) {
                return strlen($text) * 9;
            }
            $t = function_exists('dev_shape') ? dev_shape($text) : $text;
            $b = imagettfbbox($size, 0, $font, $t);
            return (int) abs($b[2] - $b[0]);
        };
        $centre = static function (float $size, int $y, int $col, string $text, bool $bold = false, int $room = 780) use ($draw, $width, $W): void {
            while ($size > 11 && $width($size, $text) > $room) {
                $size -= 1;
            }
            $draw($size, (int) (($W - $width($size, $text)) / 2), $y, $col, $text, $bold);
        };

        // header band
        imagefilledrectangle($im, $x1, $y1, $x2, $y1 + 140, $navy);
        $draw(26, $x1 + 40, $y1 + 60, $white, $company, true);
        $draw(17, $x1 + 40, $y1 + 100, $gold, 'भुक्तानी टिकट · Payment Ticket');
        $pill = 'PAYMENT PENDING';
        $pw = $width(17, $pill) + 40;
        imagefilledrectangle($im, $x2 - 30 - $pw, $y1 + 40, $x2 - 30, $y1 + 92, $red);
        $draw(17, $x2 - 30 - $pw + 20, $y1 + 73, $white, $pill, true);

        // PNR + route / date
        $y = $y1 + 180;
        $draw(15, $x1 + 40, $y, $mut, 'बुकिङ नं. · PNR');
        $draw(24, $x1 + 40, $y + 34, $ink, $pnr, true);
        [$route, $date] = self::leg((int) ($booking['id'] ?? 0));
        if ($route !== '') {
            $draw(15, $x1 + 40, $y + 78, $mut, 'यात्रा · Route');
            $draw(20, $x1 + 40, $y + 108, $ink, $route);
        }
        if ($date !== '') {
            $draw(15, $x1 + 460, $y + 78, $mut, 'मिति · Date');
            $draw(20, $x1 + 460, $y + 108, $ink, $date);
        }

        // the रू due, big
        $amtY = $y1 + 330;
        imagefilledrectangle($im, $x1 + 40, $amtY, $x2 - 40, $amtY + 100, $tile);
        imagerectangle($im, $x1 + 40, $amtY, $x2 - 40, $amtY + 100, $line);
        $draw(15, $x1 + 60, $amtY + 32, $mut, 'तिर्नुपर्ने रकम · Pay this amount');
        $draw(38, $x1 + 60, $amtY + 80, $green, 'रू ' . indianNumber((float) $np['npr']), true);
        $inr = '(₹' . indianNumber($dueInr) . ')';
        $draw(17, $x2 - 60 - $width(17, $inr), $amtY + 78, $mut, $inr);

        // the Nepal QR picture, as uploaded
        $kind = (string) $np['kind'];
        $qrTop = $amtY + 140;
        $room  = 560;
        $drawn = 0;
        $src = $np['file'] !== '' ? @imagecreatefromstring((string) @file_get_contents((string) $np['file'])) : false;
        if ($src !== false) {
            $sw = imagesx($src);
            $sh = imagesy($src);
            $sc = min($room / max(1, $sw), $room / max(1, $sh));
            if ($sc >= 1.0) {
                $sc = max(1.0, floor($sc));   // whole-pixel growth keeps the modules hard-edged
            }
            $dw = (int) round($sw * $sc);
            $dh = (int) round($sh * $sc);
            $qx = (int) (($W - $dw) / 2);
            imagefilledrectangle($im, $qx - 18, $qrTop - 18, $qx + $dw + 18, $qrTop + $dh + 18, $white);
            imagerectangle($im, $qx - 18, $qrTop - 18, $qx + $dw + 18, $qrTop + $dh + 18, $line);
            if ($sc >= 1.0) {
                imagecopyresized($im, $src, $qx, $qrTop, 0, 0, $dw, $dh, $sw, $sh);
            } else {
                imagecopyresampled($im, $src, $qx, $qrTop, 0, 0, $dw, $dh, $sw, $sh);
            }
            imagedestroy($src);
            $drawn = $dh;
        }
        $capY = $qrTop + ($drawn > 0 ? $drawn + 60 : 40);
        if ($drawn > 0) {
            $centre(21, $capY, $navy, $kind . ' QR स्क्यान गरेर रू ' . indianNumber((float) $np['npr']) . ' तिर्नुहोस्', true);
            $centre(15, $capY + 30, $mut, 'Scan with ' . $kind . ' / any Nepal wallet - type रू ' . indianNumber((float) $np['npr']));
        } else {
            $centre(21, $capY, $navy, $kind . ' मा रू ' . indianNumber((float) $np['npr']) . ' तिर्नुहोस्', true);
        }
        // the PNR for the remarks - on its own band so it cannot be missed
        $ry = $capY + 54;
        imagefilledrectangle($im, $x1 + 40, $ry, $x2 - 40, $ry + 76, $remBg);
        $centre(19, $ry + 32, $orgD, 'Remarks मा ' . $pnr . ' लेख्नुहोस्', true);
        $centre(15, $ry + 60, $orgD, 'Write ' . $pnr . ' in the payment remarks');
        if (trim((string) $np['payee']) !== '') {
            $centre(14, $ry + 106, $ink, $kind . ': ' . (string) $np['payee'] . ((string) $np['name'] !== '' ? ' · ' . (string) $np['name'] : ''));
        }

        ob_start();
        imagepng($im, null, 6);
        imagedestroy($im);
        return (string) ob_get_clean();
    }

    /** @return array{0: string, 1: string} route "From – To" and date "d M Y" (best-effort) */
    private static function leg(int $bookingId): array
    {
        if ($bookingId <= 0) {
            return ['', ''];
        }
        try {
            $leg = Database::fetch(
                "SELECT bl.travel_date, r.from_city, r.to_city
                   FROM booking_legs bl
                   LEFT JOIN schedules s ON s.id = bl.schedule_id
                   LEFT JOIN routes r ON r.id = s.route_id
                  WHERE bl.booking_id = :b
                  ORDER BY (bl.leg_type = 'outbound') DESC, bl.id ASC LIMIT 1",
                ['b' => $bookingId]
            );
        } catch (Throwable $e) {
            return ['', ''];
        }
        if ($leg === null) {
            return ['', ''];
        }
        $from = trim((string) ($leg['from_city'] ?? ''));
        $to   = trim((string) ($leg['to_city'] ?? ''));
        $ts   = !empty($leg['travel_date']) ? strtotime((string) $leg['travel_date']) : false;
        return [$from !== '' && $to !== '' ? $from . ' – ' . $to : '', $ts !== false ? date('d M Y', $ts) : ''];
    }
}
