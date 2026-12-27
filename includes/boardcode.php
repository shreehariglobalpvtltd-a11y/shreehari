<?php
/**
 * includes/boardcode.php - the 4-digit boarding number (bc1, 27 Dec 2026, owner: "3-4 ota OTP jasto number, bus app ma entry
 * garaaun, bus chadhyo bhanna lai"). It is printed on the ticket; the passenger says it, the crew types it, the ticket boards.
 *
 *   - One number per ticket (all its seats), different from every other ticket of the same bus.
 *   - Kept on the ticket (tickets.board_code), so a second paper and the online page say the same number.
 *   - It opens nothing by itself: it is read only inside the departure the crew's own phone is running, and the gate's
 *     rules (ScanGate, CrewBoard) stay. Never a login, never a payment.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Direct access forbidden.'); }

final class BoardCode
{
    private static ?bool $col = null;

    /** The column is there (upgrade-2026-12-27-bc1) and the office has not switched it off. */
    public static function on(): bool
    {
        if (self::$col === null) {
            try {
                self::$col = Database::fetchAll("SHOW COLUMNS FROM tickets LIKE 'board_code'") !== [];
            } catch (Throwable $e) {
                self::$col = false;
            }
        }
        return self::$col && Settings::getBool('board_code_on', true);
    }

    /** What the crew typed is a boarding number, not a barcode. */
    public static function looksLike(string $raw): bool
    {
        return preg_match('/^\d{4}$/', $raw) === 1;
    }

    /** This ticket's number, made the first time it is asked for. '' = none (no ticket, switched off). Never throws. */
    public static function forBooking(int $bid): string
    {
        if ($bid < 1 || !self::on()) {
            return '';
        }
        try {
            for ($i = 0; $i < 6; $i++) {
                $row = Database::fetch('SELECT board_code FROM tickets WHERE booking_id = :b', ['b' => $bid]);
                if ($row === null || (string) ($row['board_code'] ?? '') !== '') {
                    return (string) ($row['board_code'] ?? '');
                }
                $used = array_flip(array_map('strval', array_column(Database::fetchAll(
                    'SELECT DISTINCT t.board_code AS c FROM booking_legs mine JOIN booking_legs l ON l.schedule_id = mine.schedule_id JOIN tickets t ON t.booking_id = l.booking_id
                      WHERE mine.booking_id = :b AND t.board_code IS NOT NULL', ['b' => $bid]), 'c')));
                do {
                    $c = (string) random_int(1000, 9999);
                } while (isset($used[$c]) || count(array_unique(str_split($c))) < 2);
                Database::run('UPDATE tickets SET board_code = :c WHERE booking_id = :b AND board_code IS NULL', ['c' => $c, 'b' => $bid]);
            }
        } catch (Throwable $e) {
            Logger::warning('boarding number failed', ['booking' => $bid, 'error' => $e->getMessage()]);
        }
        return '';
    }

    /**
     * The PNR(s) this number belongs to on this departure. Two only when a ticket was moved here from another bus with the
     * same number: then the crew picks the passenger from the list.
     * @return list<string>
     */
    public static function find(int $sid, string $code, int $bid = 0): array
    {
        if ($sid < 1 || !self::looksLike($code) || !self::on()) {
            return [];
        }
        return array_map('strval', array_column(Database::fetchAll(
            'SELECT DISTINCT b.pnr FROM tickets t JOIN bookings b ON b.id = t.booking_id JOIN booking_legs l ON l.booking_id = b.id
              WHERE l.schedule_id = :s AND t.board_code = :c' . ($bid > 0 ? ' AND b.id = ' . $bid : ''), ['s' => $sid, 'c' => $code]), 'pnr'));
    }
}
