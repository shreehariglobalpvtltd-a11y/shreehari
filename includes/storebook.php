<?php
/**
 * includes/storebook.php - bk1 (1 Jan 2027): store stock, purchases, suppliers.
 *
 * What is left = the sum of the moves, never a typed number. A physical count writes the difference as its own move.
 * A bill puts goods in and makes a due; paying the supplier is a money-book entry (MoneyBook kind `supplier`), which is
 * the only place it counts as an expense. Wrong rows are taken back with a reason, never deleted.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/moneybook.php';

final class StoreBook
{
    public const UNITS = ['pcs' => 'थान · pcs', 'litre' => 'लिटर · litre', 'kg' => 'किलो · kg', 'box' => 'बाकस · box', 'packet' => 'प्याकेट · packet', 'set' => 'सेट · set', 'metre' => 'मिटर · metre'];

    /** @return array<int, array<string, mixed>> id => item with `left` and `low` */
    public static function items(bool $activeOnly = true): array
    {
        $out = [];
        foreach (Database::fetchAll('SELECT i.*, COALESCE((SELECT SUM(m.qty) FROM store_moves m WHERE m.item_id = i.id AND m.voided_at IS NULL), 0) AS left_qty,
                (SELECT m.rate_inr FROM store_moves m WHERE m.item_id = i.id AND m.voided_at IS NULL AND m.rate_inr IS NOT NULL ORDER BY m.move_date DESC, m.id DESC LIMIT 1) AS last_rate
              FROM store_items i' . ($activeOnly ? ' WHERE i.is_active = 1' : '') . ' ORDER BY i.name') as $r) {
            $r['left'] = round((float) $r['left_qty'], 3);
            $r['low']  = (float) $r['min_qty'] > 0 && $r['left'] <= (float) $r['min_qty'];
            $out[(int) $r['id']] = $r;
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    public static function low(): array
    {
        return MoneyBook::ready() ? array_values(array_filter(self::items(), static fn(array $i): bool => $i['low'])) : [];
    }

    public static function qtyText(float $q): string
    {
        return rtrim(rtrim(number_format($q, 3, '.', ''), '0'), '.');
    }

    private static function qty(mixed $v, bool $zero = false): float
    {
        $s = trim(is_scalar($v) ? (string) $v : '');
        if (preg_match('/^\d{1,8}(\.\d{1,3})?$/', $s) !== 1 || (!$zero && (float) $s <= 0)) { throw new RuntimeException('परिमाण मिलेन · Enter a correct quantity.'); }
        return round((float) $s, 3);
    }

    public static function saveItem(array $in, int $by, int $id = 0): int
    {
        $name = Security::clean((string) ($in['name'] ?? ''), 120);
        $unit = (string) ($in['unit'] ?? 'pcs');
        if (mb_strlen($name) < 2) { throw new RuntimeException('सामानको नाम लेख्नुहोस् · Name the item.'); }
        if (Database::exists('SELECT 1 FROM store_items WHERE name = :n AND id <> :i', ['n' => $name, 'i' => $id])) { throw new RuntimeException('यो सामान छ · That item is already there.'); }
        $row = ['name' => $name, 'unit' => isset(self::UNITS[$unit]) ? $unit : 'pcs', 'min_qty' => self::qty(($in['min_qty'] ?? '') === '' ? '0' : $in['min_qty'], true)];
        if ($id > 0) {
            $old = Database::fetch('SELECT * FROM store_items WHERE id = :i', ['i' => $id]) ?? throw new RuntimeException('सामान भेटिएन · Item not found.');
            if (trim((string) ($in['min_qty'] ?? '')) === '') { $row['min_qty'] = $old['min_qty']; }
            Database::update('store_items', $row, 'id = :i', ['i' => $id]);
            Logger::audit('store.item_edit', 'store_item', (string) $id, $old, $row, 'Store item changed');
            return $id;
        }
        $id = Database::insert('store_items', $row + ['created_by' => $by, 'created_at' => date('Y-m-d H:i:s')]);
        Logger::audit('store.item_add', 'store_item', (string) $id, null, $row, 'Store item added');
        return $id;
    }

    private static function lockItem(int $id): array
    {
        $i = Database::fetchForUpdate('SELECT * FROM store_items WHERE id = :i', ['i' => $id])[0] ?? throw new RuntimeException('सामान छान्नुहोस् · Choose the item.');
        // a locking read: what others saved while we waited for the item is in it
        $i['left'] = round((float) (Database::fetchForUpdate('SELECT COALESCE(SUM(qty), 0) AS q FROM store_moves WHERE item_id = :i AND voided_at IS NULL', ['i' => $id])[0]['q'] ?? 0), 3);
        return $i;
    }

    /** The day of the latest physical count, or ''. What was counted already holds everything before it. */
    private static function lastCount(int $item): string
    {
        return (string) Database::scalar("SELECT COALESCE(MAX(move_date), '') FROM store_moves WHERE item_id = :i AND kind = 'count' AND purchase_id IS NULL AND voided_at IS NULL", ['i' => $item], '');
    }

    /** Goods given out (to a bus / a person), or a physical count. @return float what is left */
    public static function move(array $in, int $by): float
    {
        $kind = ($in['kind'] ?? '') === 'count' ? 'count' : 'out';
        $day  = MoneyBook::date($in['move_date'] ?? '');
        $q    = self::qty($in['qty'] ?? '', $kind === 'count');
        $uuid = MoneyBook::uuid($in['client_uuid'] ?? null);
        $item = (int) ($in['item_id'] ?? 0);
        $bus  = (int) ($in['bus_id'] ?? 0);
        [$left, $i] = Database::transaction(static function () use ($in, $by, $kind, $day, $q, $uuid, $item, $bus): array {
            $i = self::lockItem($item);
            if ($uuid !== null && Database::exists('SELECT 1 FROM store_moves WHERE client_uuid = :u', ['u' => $uuid])) { return [$i['left'], $i]; }
            $last = self::lastCount($item);
            if ($last !== '' && $day < $last) { throw new RuntimeException(formatDate($last, 'j M Y') . ' मा गनेर मिलाइसकियो, त्यसअघिको मिति मिल्दैन · Stock was counted on that day; use that date or later.'); }
            $then = $kind === 'count' ? round((float) Database::scalar('SELECT COALESCE(SUM(qty), 0) FROM store_moves WHERE item_id = :i AND voided_at IS NULL AND move_date <= :d', ['i' => $item, 'd' => $day], 0), 3) : 0.0;
            $d = $kind === 'count' ? round($q - $then, 3) : -$q;   // a count is compared with the stock of ITS day
            if ($i['left'] + $d < -0.0005 && $kind === 'count') { throw new RuntimeException('त्यसपछि दिएको सामान मिल्दैन, आजको मिति राखेर गन्नुहोस् · More was given out after that day; count with today\'s date.'); }
            if ($kind === 'out' && $q > $i['left'] + 0.0005) { throw new RuntimeException('स्टोरमा ' . self::qtyText($i['left']) . ' ' . $i['unit'] . ' मात्र छ · Only that much is left.'); }
            $row = ['item_id' => $item, 'move_date' => $day, 'kind' => $kind, 'qty' => $d, 'bus_id' => $bus > 0 && Database::exists('SELECT 1 FROM buses WHERE id = :b', ['b' => $bus]) ? $bus : null,
                'given_to' => Security::clean((string) ($in['given_to'] ?? ''), 120) ?: null, 'note' => Security::clean((string) ($in['note'] ?? ''), 190) ?: null,
                'client_uuid' => $uuid, 'created_by' => $by, 'created_at' => date('Y-m-d H:i:s')];
            $id = Database::insert('store_moves', $row);
            Logger::audit('store.' . $kind, 'store_move', (string) $id, ['left' => $i['left']], $row + ['left' => round($i['left'] + $d, 3)], (string) $i['name']);
            return [round($i['left'] + $d, 3), $i];
        });
        if ((float) $i['min_qty'] > 0 && $left <= (float) $i['min_qty'] && $i['left'] > (float) $i['min_qty']) {
            try {
                require_once __DIR__ . '/adminalerts.php';
                AdminAlerts::push('store_low', '📦 सामान सकिन लाग्यो · Low stock', $i['name'] . ': ' . self::qtyText($left) . ' ' . $i['unit'], '/admin/store.php', '📦', 'store_low:' . $item . ':' . todayISO());
            } catch (Throwable $e) { Logger::warning('low stock alert: ' . $e->getMessage()); }
        }
        return $left;
    }

    /** One bill: goods in + a due to the supplier; optionally paid at once from an account. */
    public static function purchase(array $in, int $by): int
    {
        $uuid = MoneyBook::uuid($in['client_uuid'] ?? null) ?? throw new RuntimeException('पेज फेरि खोल्नुहोस् · Open the page again.');
        if (($old = (int) Database::scalar('SELECT id FROM store_purchases WHERE client_uuid = :u', ['u' => $uuid], 0)) > 0) { return $old; }
        $sup = (int) ($in['supplier_id'] ?? 0);
        if (!Database::exists('SELECT 1 FROM suppliers WHERE id = :i', ['i' => $sup])) { throw new RuntimeException('सप्लायर छान्नुहोस् · Choose the supplier.'); }
        $day   = MoneyBook::date($in['bill_date'] ?? '');
        $bill  = Security::clean((string) ($in['bill_no'] ?? ''), 60);
        $key   = $bill !== '' ? $sup . '|' . strtoupper((string) preg_replace('/\s+/', '', $bill)) : null;
        $lines = [];
        $total = 0.0;
        foreach ((array) ($in['item'] ?? []) as $n => $item) {
            if ((int) $item <= 0) { continue; }
            $q = self::qty($in['qty'][$n] ?? '');
            $r = MoneyBook::money($in['rate'][$n] ?? '', true);
            if ($r < 0) { throw new RuntimeException('दर मिलेन · Check the rate.'); }
            $lines[] = [(int) $item, $q, $r];
            $total  += $q * $r;
        }
        if ($lines === []) { throw new RuntimeException('कम्तीमा एउटा सामान लेख्नुहोस् · Add at least one item.'); }
        $total = round($total, 2);
        $pay   = (int) ($in['pay_account'] ?? 0);
        if ($key !== null && Database::exists('SELECT 1 FROM store_purchases WHERE dup_key = :k', ['k' => $key])) { throw new RuntimeException('यो सप्लायरको बिल ' . $bill . ' लेखिसकियो · That bill is already saved.'); }
        return Database::transaction(static function () use ($sup, $day, $bill, $key, $lines, $total, $pay, $uuid, $in, $by): int {
            $row = ['supplier_id' => $sup, 'bill_no' => $bill ?: null, 'dup_key' => $key, 'bill_date' => $day, 'total_inr' => $total, 'note' => Security::clean((string) ($in['note'] ?? ''), 190) ?: null,
                'client_uuid' => $uuid, 'created_by' => $by, 'created_at' => date('Y-m-d H:i:s')];
            $id = Database::insert('store_purchases', $row);
            foreach ($lines as [$item, $q, $r]) {
                self::lockItem($item);
                Database::insert('store_moves', ['item_id' => $item, 'move_date' => $day, 'kind' => 'in', 'qty' => $q, 'rate_inr' => $r, 'purchase_id' => $id, 'created_by' => $by, 'created_at' => date('Y-m-d H:i:s')]);
                if (($last = self::lastCount($item)) !== '' && $day < $last) {   // an older bill typed after a count: the count already saw these goods
                    Database::insert('store_moves', ['item_id' => $item, 'move_date' => $last, 'kind' => 'count', 'qty' => -$q, 'purchase_id' => $id, 'note' => 'पछि लेखेको पुरानो बिल', 'created_by' => $by, 'created_at' => date('Y-m-d H:i:s')]);
                }
            }
            if ($pay > 0 && $total > 0) {
                $a = MoneyBook::account($pay);
                MoneyBook::add(['account_id' => $pay, 'kind' => 'supplier', 'supplier_id' => $sup, 'entry_date' => $day, 'amount' => (string) ($a['currency'] === 'NPR' ? round($total * MoneyBook::peg(), 2) : $total),
                    'reference' => $in['reference'] ?? '', 'note' => 'बिल ' . ($bill !== '' ? $bill : '#' . $id), 'same_ok' => 1], $by, $id);
            }
            Logger::audit('store.purchase', 'store_purchase', (string) $id, null, $row + ['lines' => $lines, 'paid_from' => $pay ?: null], 'Purchase bill');
            return $id;
        });
    }

    public static function voidPurchase(int $id, string $reason, int $by): void
    {
        $why = MoneyBook::reason($reason);
        Database::transaction(static function () use ($id, $why, $by): void {
            $p = Database::fetchForUpdate('SELECT * FROM store_purchases WHERE id = :i', ['i' => $id])[0] ?? null;
            if ($p === null || $p['voided_at'] !== null) { return; }
            $set = ['voided_at' => date('Y-m-d H:i:s'), 'voided_by' => $by, 'void_reason' => $why];
            foreach (Database::fetchAll('SELECT item_id, SUM(qty) AS q FROM store_moves WHERE purchase_id = :p AND voided_at IS NULL GROUP BY item_id', ['p' => $id]) as $m) {
                $i = self::lockItem((int) $m['item_id']);
                if ($i['left'] - (float) $m['q'] < -0.0005) { throw new RuntimeException($i['name'] . ': यो बिलको सामान दिइसकिएको छ, फिर्ता मिल्दैन · Goods from this bill were already given out.'); }
            }
            foreach (Database::fetchAll('SELECT id FROM money_entries WHERE purchase_id = :p AND voided_at IS NULL', ['p' => $id]) as $m) {
                MoneyBook::void((int) $m['id'], 'बिल फिर्ता: ' . $why, $by);   // the money paid together with this bill
            }
            Database::update('store_moves', $set, 'purchase_id = :p AND voided_at IS NULL', ['p' => $id]);
            Database::update('store_purchases', $set + ['dup_key' => null], 'id = :i', ['i' => $id]);
            Logger::audit('store.purchase_void', 'store_purchase', (string) $id, $p, null, $why);
        });
    }

    public static function voidMove(int $id, string $reason, int $by): void
    {
        $why = MoneyBook::reason($reason);
        Database::transaction(static function () use ($id, $why, $by): void {
            $item = (int) Database::scalar('SELECT item_id FROM store_moves WHERE id = :i', ['i' => $id], 0);
            $i = self::lockItem($item);
            $m = Database::fetchForUpdate('SELECT * FROM store_moves WHERE id = :i', ['i' => $id])[0] ?? null;
            if ($m === null || $m['voided_at'] !== null) { return; }
            if ($m['purchase_id'] !== null) { throw new RuntimeException('यो बिलको सामान हो — बिल नै फिर्ता गर्नुहोस् · Take back the whole bill instead.'); }
            if ($i['left'] - (float) $m['qty'] < -0.0005) { throw new RuntimeException('त्यति सामान बाँकी छैन · That would leave less than nothing.'); }
            Database::update('store_moves', ['voided_at' => date('Y-m-d H:i:s'), 'voided_by' => $by, 'void_reason' => $why], 'id = :i', ['i' => $id]);
            Logger::audit('store.move_void', 'store_move', (string) $id, $m, null, $why);
        });
    }

    public static function addSupplier(array $in, int $by): int
    {
        $name = Security::clean((string) ($in['name'] ?? ''), 120);
        if (mb_strlen($name) < 2) { throw new RuntimeException('सप्लायरको नाम लेख्नुहोस् · Name the supplier.'); }
        if (Database::exists('SELECT 1 FROM suppliers WHERE name = :n', ['n' => $name])) { throw new RuntimeException('यो सप्लायर छ · That supplier is already there.'); }
        $row = ['name' => $name, 'phone' => Security::clean((string) ($in['phone'] ?? ''), 20) ?: null, 'created_by' => $by, 'created_at' => date('Y-m-d H:i:s')];
        $id  = Database::insert('suppliers', $row);
        Logger::audit('store.supplier_add', 'supplier', (string) $id, null, $row, 'Supplier added');
        return $id;
    }

    /** @return array<int, array<string, mixed>> with bought, paid, due (INR) */
    public static function suppliers(): array
    {
        $out = [];
        foreach (Database::fetchAll("SELECT s.*, COALESCE((SELECT SUM(p.total_inr) FROM store_purchases p WHERE p.supplier_id = s.id AND p.voided_at IS NULL), 0) AS bought,
                COALESCE((SELECT SUM(e.amount_inr) FROM money_entries e WHERE e.supplier_id = s.id AND e.kind = 'supplier' AND e.voided_at IS NULL), 0) AS paid
              FROM suppliers s ORDER BY s.name") as $r) {
            $r['due'] = round((float) $r['bought'] - (float) $r['paid'], 2);
            $out[(int) $r['id']] = $r;
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    public static function moves(string $from, string $to, int $item = 0, int $limit = 300): array
    {
        return Database::fetchAll('SELECT m.*, i.name, i.unit, COALESCE(NULLIF(b.bus_name, \'\'), b.bus_number) AS bus, p.bill_no, s.name AS supplier, COALESCE(NULLIF(u.full_name, \'\'), u.username, \'\') AS by_name
              FROM store_moves m JOIN store_items i ON i.id = m.item_id LEFT JOIN buses b ON b.id = m.bus_id LEFT JOIN store_purchases p ON p.id = m.purchase_id
              LEFT JOIN suppliers s ON s.id = p.supplier_id LEFT JOIN admins u ON u.id = m.created_by
             WHERE m.move_date BETWEEN :f AND :t' . ($item > 0 ? ' AND m.item_id = ' . $item : '') . ' ORDER BY m.move_date DESC, m.id DESC LIMIT ' . max(1, min(5000, $limit)), ['f' => $from, 't' => $to]);
    }

    /** @return list<array<string, mixed>> */
    public static function purchases(string $from, string $to): array
    {
        return Database::fetchAll('SELECT p.*, s.name AS supplier, COALESCE(NULLIF(u.full_name, \'\'), u.username, \'\') AS by_name FROM store_purchases p JOIN suppliers s ON s.id = p.supplier_id
              LEFT JOIN admins u ON u.id = p.created_by WHERE p.bill_date BETWEEN :f AND :t ORDER BY p.bill_date DESC, p.id DESC LIMIT 300', ['f' => $from, 't' => $to]);
    }
}
