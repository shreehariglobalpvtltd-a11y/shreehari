<?php
/**
 * =====================================================================
 *  includes/servicemodules.php — service modules + orders (3 Dec 2026,
 *  mod1, Session A Part 5).
 *
 *  ServiceModules  the modules the office opens or closes (table
 *                  service_modules): bus (informational only - the bus
 *                  engine never reads this table), parcel, tour, truck.
 *                  Master switch modules_on (default OFF).
 *  ModuleOrders    one order of a module (table orders) + its tracking
 *                  trail (order_events). Pilot: parcel shop-to-Nepal.
 *
 *  Owner rules kept here, in one place:
 *   - the price is computed on the server from the parcel_rate_* settings;
 *     empty = PARCEL_RATES_MISSING, never a made-up rate;
 *   - customs / permit / prohibited-items text comes only from the owner
 *     (parcel_terms_ne / parcel_terms_en); empty = PARCEL_TERMS_MISSING and
 *     the order flow refuses ("coming soon"), never invented text;
 *   - payment = the SAME ways as a ticket: Nepal = the Nepal QR (PayQr, the
 *     Fonepay QR the ticket prints), India = UPI QR (upiLink) + UTR. The UTR is
 *     cleaned and checked by the ticket helpers (CodPayClaim::normaliseUtr,
 *     PaymentRisk::utrLooksWrong, AgentDeposits::utrUsedElsewhere) under the
 *     same per-UTR lock. A proof NEVER confirms anything: the office marks
 *     "paid" by hand. ICICI is never offered here;
 *   - refunds / cancellations are settled by hand by the owner: a customer
 *     can only REQUEST a cancel; "cancelled" is set by a super-admin or a
 *     manager and moves no money. Nothing here refunds;
 *   - every change lands in audit_logs (Logger::audit) and order_events.
 *
 *  Refusals throw ModuleError with a stable code that is also an
 *  ApiV2::ERRORS key; the API maps it to the envelope, the admin pages
 *  print its bilingual message.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

/** A refusal with a stable code (an ApiV2::ERRORS key) and optional field messages. */
final class ModuleError extends RuntimeException
{
    /** Every code this file throws (tests check each is in ApiV2::ERRORS). */
    public const CODES = ['MODULE_OFF', 'PARCEL_RATES_MISSING', 'PARCEL_TERMS_MISSING', 'TERMS_NOT_ACCEPTED',
        'ORDER_STATUS_INVALID', 'PAYMENT_REF_USED', 'PAYMENT_METHOD_UNAVAILABLE', 'VALIDATION', 'NOT_FOUND', 'FORBIDDEN', 'CONFLICT'];

    /** @param array<string, string> $fields */
    public function __construct(public readonly string $errCode, string $message = '', public readonly array $fields = [])
    {
        parent::__construct($message !== '' ? $message : $errCode);
    }
}

final class ServiceModules
{
    public const ENGINE_SWITCH = 'modules_on';

    /** Modules that take orders through ModuleOrders today (bus never does). */
    public const ORDER_MODULES = ['parcel'];

    private static ?bool $ready = null;

    private function __construct() {}

    /** Both tables exist (the migration ran). */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Database::fetch("SHOW TABLES LIKE 'service_modules'") !== null
                    && Database::fetch("SHOW TABLES LIKE 'order_events'") !== null;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function engineOn(): bool
    {
        return Settings::getBool(self::ENGINE_SWITCH, false);
    }

    /** @return list<array<string, mixed>> every module, in sort order */
    public static function all(): array
    {
        if (!self::ready()) {
            return [];
        }
        return Database::fetchAll('SELECT id, code, name, name_ne, enabled, sort_order, config, created_at, updated_at
                                     FROM service_modules ORDER BY sort_order, id');
    }

    /** @return array<string, mixed>|null */
    public static function get(string $code): ?array
    {
        if (!self::ready()) {
            return null;
        }
        return Database::fetch('SELECT id, code, name, name_ne, enabled, sort_order, config FROM service_modules WHERE code = :c',
            ['c' => $code]);
    }

    /** The engine is on AND this module's row is enabled. */
    public static function isEnabled(string $code): bool
    {
        if (!self::engineOn()) {
            return false;
        }
        $m = self::get($code);
        return $m !== null && (int) $m['enabled'] === 1;
    }

    /** Throws MODULE_OFF unless the engine and the module are on. */
    public static function requireEnabled(string $code): void
    {
        if (!self::isEnabled($code)) {
            throw new ModuleError('MODULE_OFF', 'यो सेवा अहिले बन्द छ · This service is not open yet.');
        }
    }

    /**
     * Open or close a module (admin/modules.php). Audited. Bus is informational:
     * its flag is stored but the bus engine never reads it.
     *
     * @return array{changed: bool, enabled: bool}
     */
    public static function setEnabled(string $code, bool $on): array
    {
        $m = self::get($code);
        if ($m === null) {
            throw new ModuleError('NOT_FOUND', 'मोड्युल भेटिएन · Module not found.');
        }
        $was = (int) $m['enabled'] === 1;
        if ($was === $on) {
            return ['changed' => false, 'enabled' => $on];
        }
        Database::update('service_modules', ['enabled' => $on ? 1 : 0], 'code = :c', ['c' => $code]);
        Logger::audit('module.toggle', 'service_module', $code, ['enabled' => $was], ['enabled' => $on],
            'Service module ' . $code . ' ' . ($on ? 'opened' : 'closed'));
        return ['changed' => true, 'enabled' => $on];
    }

    /* ================================================================
     *  Parcel pilot: rates + terms from settings (owner fills them)
     * ================================================================ */

    /**
     * The parcel rates, or null while the owner has not set them (base and
     * per-kg must both be numbers; per-kg above 0).
     *
     * @return array{base_inr: float, per_kg_inr: float, vol_divisor: float, max_kg: float, npr_per_inr: float}|null
     */
    public static function parcelRates(): ?array
    {
        $base  = trim(Settings::getString('parcel_rate_base_inr', ''));
        $perKg = trim(Settings::getString('parcel_rate_per_kg_inr', ''));
        if ($base === '' || $perKg === '' || !is_numeric($base) || !is_numeric($perKg) || (float) $base < 0 || (float) $perKg <= 0) {
            return null;
        }
        $div = trim(Settings::getString('parcel_rate_vol_divisor', ''));
        $max = trim(Settings::getString('parcel_rate_max_kg', ''));
        $fx  = Settings::getFloat('npr_per_inr', 1.6);
        return [
            'base_inr'    => (float) $base,
            'per_kg_inr'  => (float) $perKg,
            'vol_divisor' => is_numeric($div) && (float) $div > 0 ? (float) $div : 0.0,
            'max_kg'      => is_numeric($max) && (float) $max > 0 ? (float) $max : 0.0,
            'npr_per_inr' => $fx > 0 ? $fx : 1.6,
        ];
    }

    /** @return array{ne: string, en: string}|null both texts, or null while either is empty */
    public static function parcelTerms(): ?array
    {
        $ne = trim(Settings::getString('parcel_terms_ne', ''));
        $en = trim(Settings::getString('parcel_terms_en', ''));
        return $ne === '' || $en === '' ? null : ['ne' => $ne, 'en' => $en];
    }

    /** closed (engine or module off) | coming_soon (on, but rates or terms missing) | open */
    public static function parcelState(): string
    {
        if (!self::isEnabled('parcel')) {
            return 'closed';
        }
        return self::parcelRates() === null || self::parcelTerms() === null ? 'coming_soon' : 'open';
    }

    /**
     * The price of one parcel. Pure maths over the rates (no database), so it is
     * unit-tested on its own:
     *   volume kg     = L x W x H (cm) / vol_divisor   (only when all three sizes are given)
     *   chargeable kg = max(weight, volume kg), rounded UP to the next 0.5 kg
     *   INR           = round(base + per_kg x chargeable kg)
     *   NPR           = round(INR x npr_per_inr)        (the ticket's own conversion)
     *
     * @param array<string, mixed> $in weight_kg, length_cm?, width_cm?, height_cm?, currency? INR|NPR
     * @param array<string, float> $rates parcelRates()
     * @return array<string, mixed>
     */
    public static function quoteWith(array $in, array $rates): array
    {
        $fields = [];
        $w = $in['weight_kg'] ?? null;
        if (!is_numeric($w) || (float) $w <= 0 || (float) $w > 1000) {
            $fields['weight_kg'] = 'तौल kg मा लेख्नुहोस् (0 भन्दा बढी) · Weight in kg, above 0.';
        } elseif ($rates['max_kg'] > 0 && (float) $w > $rates['max_kg']) {
            $fields['weight_kg'] = 'धेरै गह्रौं, बढीमा ' . rtrim(rtrim(number_format($rates['max_kg'], 1, '.', ''), '0'), '.') . ' kg · Too heavy for one parcel.';
        }
        $dims = [];
        $given = 0;
        foreach (['length_cm', 'width_cm', 'height_cm'] as $k) {
            $v = $in[$k] ?? null;
            if ($v === null || $v === '') {
                continue;
            }
            $given++;
            if (!is_numeric($v) || (float) $v <= 0 || (float) $v > 300) {
                $fields[$k] = 'नाप cm मा (१-३००) · Size in cm (1-300).';
            } else {
                $dims[$k] = (float) $v;
            }
        }
        if ($given > 0 && $given < 3) {
            foreach (['length_cm', 'width_cm', 'height_cm'] as $k) {
                if (!isset($dims[$k]) && !isset($fields[$k])) {
                    $fields[$k] = 'लम्बाइ, चौडाइ, उचाइ तीनै लेख्नुहोस् · Give all three sizes or none.';
                }
            }
        }
        $cur = strtoupper((string) ($in['currency'] ?? 'INR'));
        if (!in_array($cur, ['INR', 'NPR'], true)) {
            $fields['currency'] = 'INR वा NPR · INR or NPR.';
        }
        if ($fields !== []) {
            throw new ModuleError('VALIDATION', 'रातो देखिएका ठाउँ जाँच्नुहोस् · Please check the highlighted fields.', $fields);
        }
        $weight = (float) $w;
        $volKg = 0.0;
        if (count($dims) === 3 && $rates['vol_divisor'] > 0) {
            $volKg = $dims['length_cm'] * $dims['width_cm'] * $dims['height_cm'] / $rates['vol_divisor'];
        }
        $chargeable = ceil(max($weight, $volKg) * 2 - 1e-9) / 2;
        $inr = round($rates['base_inr'] + $rates['per_kg_inr'] * $chargeable);
        $npr = round($inr * $rates['npr_per_inr']);
        return [
            'weight_kg'     => round($weight, 3),
            'volume_kg'     => round($volKg, 3),
            'chargeable_kg' => $chargeable,
            'amount_inr'    => $inr,
            'amount_npr'    => $npr,
            'currency'      => $cur,
            'amount'        => $cur === 'NPR' ? $npr : $inr,
            'rates'         => ['base_inr' => $rates['base_inr'], 'per_kg_inr' => $rates['per_kg_inr'],
                'vol_divisor' => $rates['vol_divisor'], 'npr_per_inr' => $rates['npr_per_inr']],
        ];
    }

    /**
     * Quote with the live settings (module on + rates set).
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public static function parcelQuote(array $in): array
    {
        self::requireEnabled('parcel');
        $rates = self::parcelRates();
        if ($rates === null) {
            throw new ModuleError('PARCEL_RATES_MISSING', 'पार्सलको दर अझै राखिएको छैन · Parcel rates are not set yet.');
        }
        return self::quoteWith($in, $rates);
    }
}

final class ModuleOrders
{
    /** status => [Nepali, English] */
    public const STATUSES = [
        'draft'            => ['मस्यौदा', 'Draft'],
        'quoted'           => ['मूल्य दिइयो', 'Quoted'],
        'awaiting_payment' => ['भुक्तानी पर्खँदै', 'Awaiting payment'],
        'paid'             => ['भुक्तानी भयो', 'Paid'],
        'in_transit'       => ['बाटोमा', 'In transit'],
        'delivered'        => ['बुझाइयो', 'Delivered'],
        'cancel_requested' => ['रद्द अनुरोध', 'Cancel requested'],
        'cancelled'        => ['रद्द', 'Cancelled'],
    ];

    /** What the office may move an order to from each status (in_transit -> in_transit = a place update). */
    public const TRANSITIONS = [
        'draft'            => ['quoted', 'awaiting_payment', 'cancelled'],
        'quoted'           => ['awaiting_payment', 'cancelled'],
        'awaiting_payment' => ['paid', 'cancel_requested', 'cancelled'],
        'paid'             => ['in_transit', 'cancel_requested'],
        'in_transit'       => ['in_transit', 'delivered'],
        /* back to where it came from (nextFor narrows this), or cancelled. Never straight to in_transit:
           a request on an unpaid order must not skip the paid gate (payments.verify + a transaction number). */
        'cancel_requested' => ['awaiting_payment', 'paid', 'cancelled'],
        'delivered'        => [],
        'cancelled'        => [],
    ];

    /** Roles that may set "cancelled" (the owner settles cancellations by hand). */
    public const CANCEL_ROLES = ['superadmin', 'manager'];

    public const PREFIX = ['parcel' => 'PC', 'tour' => 'TR', 'truck' => 'TK', 'bus' => 'BS'];

    private const NO_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private function __construct() {}

    public static function newOrderNo(string $module): string
    {
        $p = self::PREFIX[$module] ?? 'OR';
        $s = '';
        for ($i = 0; $i < 5; $i++) {
            $s .= self::NO_ALPHABET[random_int(0, strlen(self::NO_ALPHABET) - 1)];
        }
        return $p . '-' . date('ymd') . '-' . $s;
    }

    /**
     * The moves the office may make from this order's status now. TRANSITIONS, except
     * cancel_requested: an order that was paid may only go back to paid (or be cancelled) -
     * never to awaiting_payment, which would drop a payment the office already verified.
     * An unpaid one may go back to awaiting_payment, or to paid through the usual gate.
     *
     * @param array<string, mixed> $o the orders row
     * @return list<string>
     */
    public static function nextFor(array $o): array
    {
        $st = (string) ($o['status'] ?? '');
        $next = self::TRANSITIONS[$st] ?? [];
        if ($st === 'cancel_requested' && self::statusBeforeCancel((int) ($o['id'] ?? 0)) === 'paid') {
            $next = array_values(array_diff($next, ['awaiting_payment']));
        }
        return $next;
    }

    /**
     * The other way round (3 Dec 2026, review): the order number whose payment proof is this
     * UTR / transaction number - any spelling - or ''. The ticket / agent side calls it
     * (BookingService::submitPaymentProof, WaPayProof::utrUsedElsewhere, pay.php before the
     * pay-at-boarding CodPayClaim, the agent "I paid" request and the WhatsApp deposit report), so a number first used on an order is never
     * claimed again there. '' before the mod1 migration or when no order has it; never throws.
     */
    public static function refOnOrder(string $raw, int $exceptOrder = 0): string
    {
        $raw = strtr($raw, ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9']);
        $u = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $raw));
        if (strlen($u) < 6 || !ServiceModules::ready()) {
            return '';
        }
        try {
            return (string) Database::scalar("SELECT order_no FROM orders WHERE payment_ref IS NOT NULL AND id <> :i
                    AND (payment_ref = :u OR UPPER(REPLACE(REPLACE(REPLACE(TRIM(payment_ref), ' ', ''), '-', ''), '.', '')) = :u2) LIMIT 1",
                ['i' => $exceptOrder, 'u' => $u, 'u2' => $u], '');
        } catch (Throwable $e) {
            Logger::warning('ModuleOrders: order UTR check failed', ['err' => $e->getMessage()], 'payment');
            return '';
        }
    }

    /** The status the order had before its cancel request: the last tracking event that is not a cancel request. */
    public static function statusBeforeCancel(int $orderId): string
    {
        return $orderId > 0 ? (string) Database::scalar("SELECT status FROM order_events WHERE order_id = :o AND status <> 'cancel_requested' ORDER BY id DESC LIMIT 1",
            ['o' => $orderId], '') : '';
    }

    /** @return array<string, mixed>|null */
    public static function byNo(string $orderNo): ?array
    {
        $no = strtoupper(trim($orderNo));
        if (preg_match('/^[A-Z0-9-]{6,24}$/', $no) !== 1) {
            return null;
        }
        return Database::fetch('SELECT * FROM orders WHERE order_no = :n', ['n' => $no]);
    }

    /** @return array<string, mixed>|null */
    public static function byId(int $id): ?array
    {
        return $id > 0 ? Database::fetch('SELECT * FROM orders WHERE id = :i', ['i' => $id]) : null;
    }

    /** @return list<array<string, mixed>> oldest first */
    public static function events(int $orderId): array
    {
        return Database::fetchAll('SELECT id, status, note, place, lat, lng, created_by, created_at FROM order_events WHERE order_id = :o ORDER BY id',
            ['o' => $orderId]);
    }

    private static function addEvent(int $orderId, string $status, string $note, string $by, string $place = '', ?float $lat = null, ?float $lng = null): void
    {
        Database::insert('order_events', [
            'order_id' => $orderId, 'status' => $status, 'note' => $note !== '' ? mb_substr($note, 0, 255) : null,
            'place' => $place !== '' ? mb_substr($place, 0, 120) : null, 'lat' => $lat, 'lng' => $lng,
            'created_by' => mb_substr($by, 0, 40), 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * A customer's parcel order (shop-to-Nepal). Module on, terms + rates set, terms
     * accepted; the price is the server's quote, never the client's number. Starts
     * 'awaiting_payment' with the payment way for its currency.
     *
     * @param array<string, mixed> $in body
     * @param array{id: int, phone: string, name: string} $customer
     * @return array<string, mixed> the orders row
     */
    public static function createParcel(array $in, array $customer): array
    {
        ServiceModules::requireEnabled('parcel');
        $terms = ServiceModules::parcelTerms();
        if ($terms === null) {
            throw new ModuleError('PARCEL_TERMS_MISSING', 'पार्सलका नियम अझै राखिएका छैनन्, छिट्टै आउँदैछ · Parcel terms are not published yet. Coming soon.');
        }
        $rates = ServiceModules::parcelRates();
        if ($rates === null) {
            throw new ModuleError('PARCEL_RATES_MISSING', 'पार्सलको दर अझै राखिएको छैन · Parcel rates are not set yet.');
        }
        $accepted = $in['accept_terms'] ?? false;
        if ($accepted !== true && $accepted !== 1 && $accepted !== '1' && $accepted !== 'true') {
            throw new ModuleError('TERMS_NOT_ACCEPTED', 'नियम पढेर स्वीकार गर्नुहोस् · Please read and accept the terms.', ['accept_terms' => 'required']);
        }

        $cl = static fn(string $k, int $max): string => Security::clean((string) (is_scalar($in[$k] ?? null) ? $in[$k] : ''), $max);
        $f = [];
        $from = $cl('from_place', 120);
        $to = $cl('to_place', 120);
        $senderName = $cl('sender_name', 120);
        if ($senderName === '') {
            $senderName = Security::clean($customer['name'], 120);
        }
        $senderPhone = normalisePhone($cl('sender_phone', 20));
        if ($senderPhone === '') {
            $senderPhone = normalisePhone($customer['phone']);
        }
        $rName = $cl('receiver_name', 120);
        $rPhone = normalisePhone($cl('receiver_phone', 20));
        $rAddr = $cl('receiver_address', 255);
        $contents = $cl('contents', 255);
        $pieces = is_numeric($in['pieces'] ?? null) ? (int) $in['pieces'] : 1;
        foreach (['from_place' => $from, 'to_place' => $to, 'sender_name' => $senderName, 'receiver_name' => $rName,
                  'contents' => $contents] as $k => $v) {
            if ($v === '') {
                $f[$k] = 'चाहिन्छ · Required.';
            }
        }
        if (preg_match('/^\d{10}$/', $senderPhone) !== 1) {
            $f['sender_phone'] = '१० अङ्कको मोबाइल · A 10-digit mobile number.';
        }
        if (preg_match('/^\d{10}$/', $rPhone) !== 1) {
            $f['receiver_phone'] = '१० अङ्कको मोबाइल · A 10-digit mobile number.';
        }
        if ($pieces < 1 || $pieces > 50) {
            $f['pieces'] = '१ देखि ५० · 1 to 50.';
        }
        $country = strtoupper($cl('pay_country', 2));
        if (!in_array($country, ['IN', 'NP'], true)) {
            $f['pay_country'] = 'IN (UPI) वा NP (Fonepay QR) · IN or NP.';
        }
        try {
            $q = ServiceModules::quoteWith(['currency' => $country === 'NP' ? 'NPR' : 'INR'] + $in, $rates);
        } catch (ModuleError $e) {
            $f += $e->fields;
            $q = null;
        }
        if ($f !== [] || $q === null) {
            throw new ModuleError('VALIDATION', 'रातो देखिएका ठाउँ जाँच्नुहोस् · Please check the highlighted fields.', $f);
        }
        $method = $country === 'NP' ? 'fonepay_qr' : 'upi_qr';
        if (!self::methodAvailable($method)) {
            throw new ModuleError('PAYMENT_METHOD_UNAVAILABLE', 'यो भुक्तानी तरिका अहिले खुला छैन · This payment method is not set up yet.');
        }

        $details = [
            'weight_kg' => $q['weight_kg'], 'length_cm' => $in['length_cm'] ?? null, 'width_cm' => $in['width_cm'] ?? null,
            'height_cm' => $in['height_cm'] ?? null, 'volume_kg' => $q['volume_kg'], 'chargeable_kg' => $q['chargeable_kg'],
            'pieces' => $pieces, 'contents' => $contents,
            'receiver' => ['name' => $rName, 'phone' => $rPhone, 'address' => $rAddr],
            'pay_country' => $country, 'quote' => $q['rates'] + ['amount_inr' => $q['amount_inr'], 'amount_npr' => $q['amount_npr']],
            'terms_sha' => substr(hash('sha256', $terms['ne'] . "\n" . $terms['en']), 0, 16),
            'terms_accepted_at' => date('c'),
        ];
        foreach (['length_cm', 'width_cm', 'height_cm'] as $k) {
            $details[$k] = is_numeric($details[$k]) ? (float) $details[$k] : null;
        }

        $order = null;
        for ($try = 0; $try < 5 && $order === null; $try++) {
            $no = self::newOrderNo('parcel');
            try {
                $order = Database::transaction(static function () use ($no, $customer, $senderName, $senderPhone, $from, $to, $details, $q, $method): array {
                    $id = Database::insert('orders', [
                        'module_code' => 'parcel', 'order_no' => $no, 'customer_user_id' => $customer['id'] > 0 ? $customer['id'] : null,
                        'customer_name' => $senderName, 'customer_phone' => $senderPhone, 'from_place' => $from, 'to_place' => $to,
                        'details' => json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'amount' => $q['amount'], 'currency' => $q['currency'], 'status' => 'awaiting_payment',
                        'payment_method' => $method, 'payment_ref' => null, 'created_at' => date('Y-m-d H:i:s'),
                    ]);
                    self::addEvent($id, 'awaiting_payment', 'Order placed', 'user:' . $customer['id']);
                    return Database::fetch('SELECT * FROM orders WHERE id = :i', ['i' => $id]) ?? [];
                });
            } catch (PDOException $e) {
                if (!str_contains($e->getMessage(), 'uq_orders_no') && (string) $e->getCode() !== '23000') {
                    throw $e;
                }
                $order = null;   // the random number was taken: draw again
            }
        }
        if ($order === null || $order === []) {
            throw new ModuleError('CONFLICT', 'फेरि प्रयास गर्नुहोस् · Please try again.');
        }
        Logger::audit('order.create', 'order', (string) $order['order_no'], null,
            ['module' => 'parcel', 'amount' => (float) $order['amount'], 'currency' => (string) $order['currency'], 'status' => 'awaiting_payment'],
            'Parcel order placed by customer ' . $customer['id']);
        return $order;
    }

    /* ================================================================
     *  Payment: the ticket's ways (Nepal QR / UPI QR), proof only
     * ================================================================ */

    public static function methodAvailable(string $method): bool
    {
        if ($method === 'upi_qr') {
            return trim(Settings::getString('upi_id', '')) !== '';
        }
        if ($method === 'fonepay_qr') {
            $q = self::nepalQr();
            return $q['file'] !== '' && is_file($q['file']);
        }
        return false;
    }

    /** @return array{file: string, payee: string, name: string, kind: string} */
    private static function nepalQr(): array
    {
        require_once __DIR__ . '/payadapter.php';
        $r = ManualQrAdapter::nepalQr(null);
        return ['file' => (string) ($r['file'] ?? ''), 'payee' => (string) ($r['payee'] ?? ''),
            'name' => (string) ($r['name'] ?? ''), 'kind' => (string) ($r['kind'] ?? '')];
    }

    /**
     * How to pay this order (only while it waits for money): the UPI link + its QR
     * (INR), or the Nepal QR picture + payee (NPR) - the same sources a ticket uses.
     *
     * @param array<string, mixed> $o orders row
     * @return array<string, mixed>|null
     */
    public static function paymentInfo(array $o): ?array
    {
        if ((string) $o['status'] !== 'awaiting_payment') {
            return null;
        }
        $amount = (float) $o['amount'];
        $base = ['method' => (string) $o['payment_method'], 'currency' => (string) $o['currency'], 'amount' => $amount,
            'reference' => (string) $o['order_no'], 'proof_sent' => (string) ($o['payment_ref'] ?? '') !== '',
            'note_ne' => 'तिरेपछि कारोबार नम्बर (UTR / Txn ID) पठाउनुहोस्। कार्यालयले जाँचेपछि मात्र "भुक्तानी भयो" हुन्छ।',
            'note_en' => 'After paying, send the transaction number (UTR / Txn ID). It shows "Paid" only after the office checks it.'];
        if ((string) $o['payment_method'] === 'upi_qr') {
            $vpa = trim(Settings::getString('upi_id', ''));
            if ($vpa === '') {
                return $base + ['available' => false];
            }
            $uri = upiLink($vpa, trim(Settings::getString('upi_name', '')), $amount, (string) $o['order_no']);
            require_once __DIR__ . '/qr.php';
            return $base + ['available' => true, 'upi_id' => $vpa, 'upi_uri' => $uri, 'qr_image' => QrCode::dataUri($uri, 6)];
        }
        $q = self::nepalQr();
        if ($q['file'] === '' || !is_file($q['file'])) {
            return $base + ['available' => false];
        }
        require_once __DIR__ . '/payadapter.php';
        return $base + ['available' => true, 'wallet' => $q['kind'], 'payee' => $q['payee'], 'payee_name' => $q['name'],
            'qr_image' => ManualQrAdapter::qrSrc($q['file'])];
    }

    /**
     * The customer's "I paid" proof: the UTR / Fonepay transaction code, checked by the
     * ticket helpers, unique everywhere money is recorded. The order STAYS
     * awaiting_payment: only the office marks it paid.
     *
     * @return array<string, mixed> the orders row
     */
    public static function submitPayment(array $o, string $refRaw, int $userId): array
    {
        if ((int) ($o['customer_user_id'] ?? 0) !== $userId || $userId <= 0) {
            throw new ModuleError('NOT_FOUND', 'भेटिएन · Not found.');
        }
        if ((string) $o['status'] !== 'awaiting_payment') {
            throw new ModuleError('ORDER_STATUS_INVALID', 'यो अवस्थामा भुक्तानी पठाउन मिल्दैन · Payment cannot be sent in this state.');
        }
        $ref = self::cleanRef($refRaw, (string) $o['payment_method']);
        $id = (int) $o['id'];
        $old = (string) ($o['payment_ref'] ?? '');
        if ($old === $ref) {
            return $o;   // the same proof again: nothing to do
        }
        $lock = 'shg_payclaim_' . substr(hash('sha256', $ref), 0, 40);   // the ticket claim's own per-UTR lock
        if ((int) Database::scalar('SELECT GET_LOCK(:k, 5)', ['k' => $lock], 0) !== 1) {
            throw new ModuleError('CONFLICT', 'अहिले व्यस्त छ, एकछिनमा फेरि पठाउनुहोस् · Busy right now - send it again in a moment.');
        }
        try {
            self::assertRefFree($ref, $id);
            try {
                Database::transaction(static function () use ($id, $ref, $old, $userId): void {
                    Database::update('orders', ['payment_ref' => $ref], 'id = :i', ['i' => $id]);
                    self::addEvent($id, 'awaiting_payment', 'Payment proof sent: ' . $ref . ($old !== '' ? ' (was ' . $old . ')' : ''), 'user:' . $userId);
                });
            } catch (PDOException $e) {
                if (str_contains($e->getMessage(), 'uq_orders_payref') || (string) $e->getCode() === '23000') {
                    throw new ModuleError('PAYMENT_REF_USED', 'यो कारोबार नम्बर पहिले नै प्रयोग भइसकेको छ · This transaction number was already used.', ['ref' => 'used']);
                }
                throw $e;
            }
        } finally {
            Database::scalar('SELECT RELEASE_LOCK(:k)', ['k' => $lock]);
        }
        Logger::audit('order.payment_proof', 'order', (string) $o['order_no'], ['payment_ref' => $old !== '' ? $old : null],
            ['payment_ref' => $ref, 'status' => 'awaiting_payment'], 'Customer sent a payment proof (not confirmed)');
        return self::byId($id) ?? $o;
    }

    /** Clean + check a UTR / Fonepay code with the ticket helpers; throws VALIDATION. */
    public static function cleanRef(string $raw, string $method): string
    {
        require_once __DIR__ . '/payadapter.php';
        require_once __DIR__ . '/paymentrisk.php';
        $ref = CodPayClaim::normaliseUtr($raw);
        if ($ref === '') {
            throw new ModuleError('VALIDATION', 'UTR / कारोबार नम्बर लेख्नुहोस् · Type the UTR / transaction number.', ['ref' => 'required']);
        }
        $bad = PaymentRisk::utrLooksWrong($ref, $method === 'upi_qr' ? 'upi' : 'esewa');
        if ($bad !== null) {
            throw new ModuleError('VALIDATION', ($method === 'upi_qr' ? 'UPI को UTR १२ अङ्कको हुन्छ · ' : 'कारोबार कोड ६-२० अक्षर/अङ्कको हुन्छ · ') . $bad . '.',
                ['ref' => $bad]);
        }
        return $ref;
    }

    /** One transaction number, one use: not on another order, not on any ticket / deposit / ledger row. */
    private static function assertRefFree(string $ref, int $orderId): void
    {
        if (Database::exists('SELECT 1 FROM orders WHERE payment_ref = :r AND id <> :i', ['r' => $ref, 'i' => $orderId])) {
            throw new ModuleError('PAYMENT_REF_USED', 'यो कारोबार नम्बर पहिले नै प्रयोग भइसकेको छ · This transaction number was already used.', ['ref' => 'used']);
        }
        require_once __DIR__ . '/agentdeposits.php';
        $why = AgentDeposits::utrUsedElsewhere($ref);
        if ($why !== '') {
            throw new ModuleError('PAYMENT_REF_USED', $why, ['ref' => 'used']);
        }
    }

    /**
     * The customer asks for a cancel. Records the request only: no money moves and
     * nothing is cancelled - the owner settles it by hand.
     *
     * @return array<string, mixed>
     */
    public static function requestCancel(array $o, int $userId, string $reason): array
    {
        if ((int) ($o['customer_user_id'] ?? 0) !== $userId || $userId <= 0) {
            throw new ModuleError('NOT_FOUND', 'भेटिएन · Not found.');
        }
        $from = (string) $o['status'];
        if (!in_array($from, ['awaiting_payment', 'paid'], true)) {
            throw new ModuleError('ORDER_STATUS_INVALID', 'यो अवस्थामा रद्द अनुरोध मिल्दैन · A cancel cannot be requested in this state.');
        }
        $reason = Security::clean($reason, 200);
        $id = (int) $o['id'];
        $n = Database::transaction(static function () use ($id, $from, $reason, $userId): int {
            $n = Database::run("UPDATE orders SET status = 'cancel_requested' WHERE id = :i AND status = :s", ['i' => $id, 's' => $from]);
            if ($n === 1) {
                self::addEvent($id, 'cancel_requested', 'Customer asked to cancel (from ' . $from . ')' . ($reason !== '' ? ': ' . $reason : ''), 'user:' . $userId);
            }
            return $n;
        });
        if ($n !== 1) {
            throw new ModuleError('CONFLICT', 'अवस्था बदलियो, फेरि हेर्नुहोस् · The order changed - look again.');
        }
        Logger::audit('order.cancel_request', 'order', (string) $o['order_no'], ['status' => $from], ['status' => 'cancel_requested'],
            'Customer asked to cancel - settled by hand', $reason);
        return self::byId($id) ?? $o;
    }

    /**
     * The office moves an order (admin/orders.php and POST /staff/orders/{id}/status).
     * Allowed moves = TRANSITIONS; "paid" needs payments.verify and a transaction number
     * (the customer's proof, or one the office types); "cancelled" only a super-admin or
     * a manager and moves no money. Audited + one tracking event.
     *
     * @param array{id: int, role: string, can_verify: bool} $actor
     * @param array<string, mixed> $opt note, place, lat, lng, payment_ref
     * @return array<string, mixed> the orders row
     */
    public static function setStatus(int $orderId, string $to, array $actor, array $opt = []): array
    {
        $o = self::byId($orderId);
        if ($o === null) {
            throw new ModuleError('NOT_FOUND', 'अर्डर भेटिएन · Order not found.');
        }
        $from = (string) $o['status'];
        if (!isset(self::STATUSES[$to]) || !in_array($to, self::nextFor($o), true)) {
            throw new ModuleError('ORDER_STATUS_INVALID', 'यो अवस्थाबाट त्यो अवस्थामा लैजान मिल्दैन · That status change is not allowed (' . $from . ' -> ' . $to . ').',
                ['status' => $from . ' -> ' . $to]);
        }
        if ($to === 'cancelled' && !in_array($actor['role'], self::CANCEL_ROLES, true)) {
            throw new ModuleError('FORBIDDEN', 'रद्द गर्ने काम सुपर-एडमिन / म्यानेजरको मात्र हो · Only a super-admin or a manager can cancel.');
        }
        $note = Security::clean((string) ($opt['note'] ?? ''), 200);
        $place = Security::clean((string) ($opt['place'] ?? ''), 120);
        $lat = is_numeric($opt['lat'] ?? null) ? (float) $opt['lat'] : null;
        $lng = is_numeric($opt['lng'] ?? null) ? (float) $opt['lng'] : null;
        if (($lat === null) !== ($lng === null) || ($lat !== null && (abs($lat) > 90 || abs($lng) > 180))) {
            throw new ModuleError('VALIDATION', 'lat / lng मिलेन · lat and lng must be given together and be valid.', ['lat' => 'invalid']);
        }
        if ($to === 'in_transit' && $from === 'in_transit' && $place === '' && $note === '') {
            throw new ModuleError('VALIDATION', 'ठाउँ वा नोट लेख्नुहोस् · Give a place or a note.', ['place' => 'required']);
        }
        if (in_array($to, ['cancelled', 'cancel_requested'], true) && $note === '') {
            throw new ModuleError('VALIDATION', 'कारण लेख्नुहोस् · Give the reason.', ['note' => 'required']);
        }
        $set = ['status' => $to];
        $newRef = '';
        if ($to === 'paid') {
            if (!$actor['can_verify']) {
                throw new ModuleError('FORBIDDEN', 'भुक्तानी जाँच्ने अनुमति छैन · You may not verify payments.');
            }
            $typed = trim((string) ($opt['payment_ref'] ?? ''));
            if ($typed !== '') {
                $newRef = self::cleanRef($typed, (string) $o['payment_method']);
                if ($newRef !== (string) ($o['payment_ref'] ?? '')) {
                    self::assertRefFree($newRef, $orderId);
                    $set['payment_ref'] = $newRef;
                }
            } elseif ((string) ($o['payment_ref'] ?? '') === '') {
                throw new ModuleError('VALIDATION', 'कारोबार नम्बर (UTR / Txn ID) लेख्नुहोस् · Type the transaction number first.', ['payment_ref' => 'required']);
            }
        }
        $by = 'admin:' . (int) $actor['id'];
        try {
            $n = Database::transaction(static function () use ($orderId, $from, $to, $set, $note, $place, $lat, $lng, $by): int {
                /* row lock: a second tab / double click finds the status already moved and writes nothing */
                if ((string) Database::scalar('SELECT status FROM orders WHERE id = :i FOR UPDATE', ['i' => $orderId], '') !== $from) {
                    return 0;
                }
                if ($from === 'cancel_requested' && !in_array($to, self::nextFor(['id' => $orderId, 'status' => $from]), true)) {
                    return 0;   // the order went round and came back with another 'before' status: look again
                }
                Database::update('orders', $set, 'id = :i', ['i' => $orderId]);
                self::addEvent($orderId, $to, $note, $by, $place, $lat, $lng);
                return 1;
            });
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'uq_orders_payref') || (string) $e->getCode() === '23000') {
                throw new ModuleError('PAYMENT_REF_USED', 'यो कारोबार नम्बर पहिले नै प्रयोग भइसकेको छ · This transaction number was already used.', ['payment_ref' => 'used']);
            }
            throw $e;
        }
        if ($n !== 1) {
            throw new ModuleError('CONFLICT', 'अवस्था बदलियो, फेरि हेर्नुहोस् · The order changed - look again.');
        }
        Logger::audit('order.status', 'order', (string) $o['order_no'], ['status' => $from, 'payment_ref' => $o['payment_ref'] ?? null],
            ['status' => $to] + (isset($set['payment_ref']) ? ['payment_ref' => $set['payment_ref']] : []) + ($place !== '' ? ['place' => $place] : []),
            'Order ' . $from . ' -> ' . $to . ($to === 'cancelled' ? ' (no money moved, settled by hand)' : ''), $note);
        return self::byId($orderId) ?? $o;
    }

    /**
     * Public tracking: the order number + the last 4 digits of the sender's mobile.
     * A wrong number and a wrong order give the same null (no way to probe which).
     *
     * @return array<string, mixed>|null
     */
    public static function track(string $orderNo, string $last4): ?array
    {
        $d = preg_replace('/\D/', '', $last4) ?? '';
        if (strlen($d) !== 4) {
            return null;
        }
        $o = self::byNo($orderNo);
        $phone = $o !== null ? (string) $o['customer_phone'] : '0000000000';
        $ok = hash_equals(substr(str_pad($phone, 4, '#', STR_PAD_LEFT), -4), $d);
        return $o !== null && $ok ? $o : null;
    }

    /* ================================================================
     *  Lists + views
     * ================================================================ */

    /**
     * Newest first, keyset (id < $after). Filters: module, status, q (order no / phone / name).
     *
     * @return list<array<string, mixed>> up to $limit + 1 rows
     */
    public static function listFor(array $filter, int $limit, ?int $after = null): array
    {
        $w = ['1 = 1'];
        $p = [];
        if (!empty($filter['customer_user_id'])) {
            $w[] = 'customer_user_id = :u';
            $p['u'] = (int) $filter['customer_user_id'];
        }
        $mod = (string) ($filter['module'] ?? '');
        if ($mod !== '') {
            $w[] = 'module_code = :m';
            $p['m'] = $mod;
        }
        $st = (string) ($filter['status'] ?? '');
        if ($st !== '' && isset(self::STATUSES[$st])) {
            $w[] = 'status = :s';
            $p['s'] = $st;
        }
        $q = trim((string) ($filter['q'] ?? ''));
        if ($q !== '') {
            $w[] = '(order_no = :qn OR customer_phone LIKE :qp OR customer_name LIKE :ql)';
            $p['qn'] = strtoupper($q);
            $p['qp'] = '%' . (preg_replace('/\D/', '', $q) ?: '#') . '%';
            $p['ql'] = '%' . addcslashes($q, '%_\\') . '%';
        }
        if ($after !== null) {
            $w[] = 'id < :after';
            $p['after'] = $after;
        }
        $n = max(1, min(201, $limit + 1));
        return Database::fetchAll('SELECT * FROM orders WHERE ' . implode(' AND ', $w) . " ORDER BY id DESC LIMIT {$n}", $p);
    }

    /** @return array<string, mixed> */
    private static function details(array $o): array
    {
        $d = json_decode((string) ($o['details'] ?? ''), true);
        return is_array($d) ? $d : [];
    }

    /** What the customer sees of their own order. @return array<string, mixed> */
    public static function customerView(array $o, bool $withEvents = false, bool $withPay = false): array
    {
        $d = self::details($o);
        $st = (string) $o['status'];
        $out = [
            'order_no' => (string) $o['order_no'], 'module' => (string) $o['module_code'],
            'status' => $st, 'status_ne' => self::STATUSES[$st][0] ?? $st, 'status_en' => self::STATUSES[$st][1] ?? $st,
            'from_place' => (string) $o['from_place'], 'to_place' => (string) $o['to_place'],
            'amount' => (float) $o['amount'], 'currency' => (string) $o['currency'],
            'payment_method' => (string) ($o['payment_method'] ?? ''), 'payment_ref' => (string) ($o['payment_ref'] ?? ''),
            'sender' => ['name' => (string) $o['customer_name'], 'phone' => (string) $o['customer_phone']],
            'parcel' => ['weight_kg' => $d['weight_kg'] ?? null, 'chargeable_kg' => $d['chargeable_kg'] ?? null,
                'pieces' => $d['pieces'] ?? null, 'contents' => $d['contents'] ?? '', 'receiver' => $d['receiver'] ?? null],
            'created_at' => (string) $o['created_at'],
        ];
        if ($withEvents) {
            $out['events'] = self::eventView(self::events((int) $o['id']), false);
        }
        if ($withPay) {
            $out['payment'] = self::paymentInfo($o);
        }
        return $out;
    }

    /** Public tracking answer: no names, no phones, no payment reference, no free-text notes. @return array<string, mixed> */
    public static function trackView(array $o): array
    {
        $st = (string) $o['status'];
        return [
            'order_no' => (string) $o['order_no'], 'module' => (string) $o['module_code'],
            'status' => $st, 'status_ne' => self::STATUSES[$st][0] ?? $st, 'status_en' => self::STATUSES[$st][1] ?? $st,
            'from_place' => (string) $o['from_place'], 'to_place' => (string) $o['to_place'],
            'created_at' => (string) $o['created_at'], 'events' => self::eventView(self::events((int) $o['id']), true),
        ];
    }

    /** The office view. @return array<string, mixed> */
    public static function staffView(array $o, bool $withEvents = false): array
    {
        $out = self::customerView($o, false, false) + [
            'id' => (int) $o['id'], 'customer_user_id' => $o['customer_user_id'] !== null ? (int) $o['customer_user_id'] : null,
            'details' => self::details($o), 'updated_at' => (string) ($o['updated_at'] ?? ''),
            'next' => self::nextFor($o),
        ];
        if ($withEvents) {
            $out['events'] = self::eventView(self::events((int) $o['id']), false);
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $ev
     * @return list<array<string, mixed>>
     */
    private static function eventView(array $ev, bool $public): array
    {
        $out = [];
        foreach ($ev as $e) {
            $st = (string) $e['status'];
            $row = ['status' => $st, 'status_ne' => self::STATUSES[$st][0] ?? $st, 'status_en' => self::STATUSES[$st][1] ?? $st,
                'place' => (string) ($e['place'] ?? ''), 'at' => (string) $e['created_at'],
                'lat' => $e['lat'] !== null ? (float) $e['lat'] : null, 'lng' => $e['lng'] !== null ? (float) $e['lng'] : null];
            $note = (string) ($e['note'] ?? '');
            if ($public) {
                /* only fixed words are public: the transaction number, the customer's cancel reason and
                   anything the office typed (names, phone numbers) stay out of the tracking answer */
                $note = str_starts_with($note, 'Payment proof sent') ? 'Payment proof sent' : ($note === 'Order placed' ? $note : '');
            }
            $row['note'] = $note;
            if (!$public) {
                $row['by'] = (string) ($e['created_by'] ?? '');
            }
            $out[] = $row;
        }
        return $out;
    }
}
