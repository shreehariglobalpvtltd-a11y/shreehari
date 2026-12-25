<?php
/**
 * SaleOnce (release tkt, 22 Dec 2026): one tap = one ticket on the staff quick sale.
 *
 * The SmartBook card already had this (smartbook_requests.idem_key); the one-tap,
 * Sajilo and Quick Ticket desks did not: when the answer was lost on a weak network,
 * the second tap sold (and charged the agent for) a second ticket. The browser now
 * sends one key per sale; the same key gets the FIRST answer back.
 *
 * The same key with other details (seats, pickup, pay ...) is NOT answered with the first
 * ticket: the desk is told which ticket exists and decides. A cancelled first ticket never
 * comes back as a new sale.
 *
 * Same table as SmartBook, mode 'quick'. No key (an old open page) = exactly as before.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Direct access forbidden.'); }

/** The first tap already made a ticket, but this tap asks for something else. */
final class SaleAlreadyDone extends RuntimeException
{
    /** @var array<string, mixed> pnr, seats, pickup, total of the first ticket */
    public array $first = [];
}

/** The key belongs to another request: the page must make a new one. */
final class SaleKeyUsed extends RuntimeException
{
}

/** The first tap is still running, or it died half way: only a person who looked in Find ticket may sell again. */
final class SaleBusy extends RuntimeException
{
    /** seconds since that tap started on the server */
    public int $age = 0;
}

final class SaleOnce
{
    /**
     * @param array<string, mixed>             $what  what identifies the sale (name, phone, date ...)
     * @param callable(): array<string, mixed> $sell  the real sale; must return pnr + bookingId
     * @param array<string, mixed>             $details what the desk chose (seat count, pickup, pay ...)
     * @return array<string, mixed>
     */
    public static function run(string $key, int $sellerId, array $what, callable $sell, array $details = []): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $key) !== 1) {
            return $sell();
        }
        $fp = hash('sha256', $sellerId . '|' . json_encode($what, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $det = hash('sha256', (string) json_encode($details, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $claimed = Database::insertIgnore('smartbook_requests', [
            'idem_key' => $key, 'mode' => 'quick', 'fingerprint' => $fp, 'ip_address' => Security::clientIp(),
        ]);
        if (!$claimed) {
            $row = Database::fetch('SELECT state, response, fingerprint, booking_id FROM smartbook_requests WHERE idem_key = :k', ['k' => $key]);
            if ($row === null || !hash_equals((string) $row['fingerprint'], $fp)) {
                throw new SaleKeyUsed('Please tap again. / फेरि ट्याप गर्नुहोस्।');
            }
            $prev = $row['state'] === 'done' ? json_decode((string) $row['response'], true) : null;
            if (is_array($prev)) {
                $was = (string) ($prev['_details'] ?? $det);
                unset($prev['_details']);
                $bid = (int) $row['booking_id'];
                if (!self::dead($bid)) {
                    if (!hash_equals($was, $det)) {
                        $e = new SaleAlreadyDone('यो यात्रुको टिकट ' . (string) ($prev['pnr'] ?? '') . ' पहिल्यै बनिसक्यो। / This passenger already has ticket ' . (string) ($prev['pnr'] ?? '') . '.');
                        $e->first = array_intersect_key($prev, array_flip(['pnr', 'seats', 'seatLabels', 'boardingName', 'totalLabel', 'people']));
                        throw $e;
                    }
                    $prev['replayed'] = true;
                    return $prev;
                }
                /* the first ticket was cancelled since: this is a new sale (one tap only may take the key) */
                Database::run(
                    "UPDATE smartbook_requests SET state = 'failed', booking_id = NULL, pnr = NULL, response = NULL
                      WHERE idem_key = :k AND state = 'done' AND booking_id = :b",
                    ['k' => $key, 'b' => $bid]
                );
            }
            // A refused sale made nothing: exactly one retry may take the key over.
            $took = Database::run(
                "UPDATE smartbook_requests SET state = 'working', updated_at = NOW() WHERE idem_key = :k AND state = 'failed'",
                ['k' => $key]
            );
            if ($took < 1) {
                /* Still running, or it died half way. Never sell again on a guess. */
                $e = new SaleBusy('यो टिकट बन्दैछ वा बनिसक्यो — "टिकट खोज्नुहोस्" मा हेर्नुहोस्; नभए १ मिनेटपछि फेरि थिच्नुहोस्। / This ticket is being made or is already made — check Find ticket; if it is not there, tap again after a minute.');
                $e->age = (int) Database::scalar('SELECT TIMESTAMPDIFF(SECOND, COALESCE(updated_at, created_at), NOW()) FROM smartbook_requests WHERE idem_key = :k', ['k' => $key], 0);
                throw $e;
            }
        }
        try {
            $out = $sell();
        } catch (Throwable $e) {
            /* A rule refusal (seat gone, low balance) creates nothing. Any other error could
               have come after the booking was saved, so that key stays closed. */
            if ($e instanceof RuntimeException && !($e instanceof PDOException)) {
                Database::run("UPDATE smartbook_requests SET state = 'failed' WHERE idem_key = :k", ['k' => $key]);
            }
            throw $e;
        }
        try {
            $json = json_encode(['_details' => $det] + $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            Database::run(
                "UPDATE smartbook_requests SET state = 'done', booking_id = :b, pnr = :p, response = :r WHERE idem_key = :k",
                ['b' => ((int) ($out['bookingId'] ?? 0)) ?: null, 'p' => (string) ($out['pnr'] ?? ''), 'r' => $json === false ? null : $json, 'k' => $key]
            );
        } catch (Throwable $e) {
            Logger::warning('SaleOnce: the answer was not stored', ['pnr' => (string) ($out['pnr'] ?? ''), 'e' => $e->getMessage()]);
        }
        return $out;
    }

    /** Is the first ticket gone? Only a booking we can read as cancelled / rejected / expired counts. */
    private static function dead(int $bookingId): bool
    {
        return $bookingId > 0 && in_array(
            (string) Database::scalar('SELECT status FROM bookings WHERE id = :b', ['b' => $bookingId], ''),
            ['cancelled', 'rejected', 'expired'], true
        );
    }
}
