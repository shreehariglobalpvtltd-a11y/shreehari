<?php
/**
 * SaleOnce (release tkt, 22 Dec 2026): one tap = one ticket on the staff quick sale.
 *
 * The SmartBook card already had this (smartbook_requests.idem_key); the one-tap,
 * Sajilo and Quick Ticket desks did not: when the answer was lost on a weak network,
 * the second tap sold (and charged the agent for) a second ticket. The browser now
 * sends one key per sale; the same key gets the FIRST answer back.
 *
 * Same table as SmartBook, mode 'quick'. No key (an old open page) = exactly as before.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Direct access forbidden.'); }

final class SaleOnce
{
    /**
     * @param array<string, mixed>             $what  what identifies the sale (name, phone, date ...)
     * @param callable(): array<string, mixed> $sell  the real sale; must return pnr + bookingId
     * @return array<string, mixed>
     */
    public static function run(string $key, int $sellerId, array $what, callable $sell): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $key) !== 1) {
            return $sell();
        }
        $fp = hash('sha256', $sellerId . '|' . json_encode($what, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $claimed = Database::insertIgnore('smartbook_requests', [
            'idem_key' => $key, 'mode' => 'quick', 'fingerprint' => $fp, 'ip_address' => Security::clientIp(),
        ]);
        if (!$claimed) {
            $row = Database::fetch('SELECT state, response, fingerprint FROM smartbook_requests WHERE idem_key = :k', ['k' => $key]);
            if ($row === null || !hash_equals((string) $row['fingerprint'], $fp)) {
                throw new RuntimeException('Please tap again. / फेरि ट्याप गर्नुहोस्।');
            }
            $prev = $row['state'] === 'done' ? json_decode((string) $row['response'], true) : null;
            if (is_array($prev)) {
                $prev['replayed'] = true;
                return $prev;
            }
            // A refused sale made nothing: exactly one retry may take the key over.
            $took = Database::run(
                "UPDATE smartbook_requests SET state = 'working', updated_at = NOW() WHERE idem_key = :k AND state = 'failed'",
                ['k' => $key]
            );
            if ($took < 1) {
                /* Still running, or it died half way. Never sell again on a guess. */
                throw new RuntimeException('यो टिकट बन्दैछ वा बनिसक्यो — "टिकट खोज्नुहोस्" मा हेर्नुहोस्; नभए पेज फेरि खोल्नुहोस्। / This ticket is being made or is already made — check Find ticket; if it is not there, reload this page.');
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
            $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            Database::run(
                "UPDATE smartbook_requests SET state = 'done', booking_id = :b, pnr = :p, response = :r WHERE idem_key = :k",
                ['b' => ((int) ($out['bookingId'] ?? 0)) ?: null, 'p' => (string) ($out['pnr'] ?? ''), 'r' => $json === false ? null : $json, 'k' => $key]
            );
        } catch (Throwable $e) {
            Logger::warning('SaleOnce: the answer was not stored', ['pnr' => (string) ($out['pnr'] ?? ''), 'e' => $e->getMessage()]);
        }
        return $out;
    }
}
