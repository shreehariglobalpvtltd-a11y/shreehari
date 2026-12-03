<?php
/**
 *  Part 5 handlers (3 Dec 2026, mod1): /modules, /parcel/quote, /orders,
 *  /me/orders, /orders/track, /staff/orders. Thin: every rule lives in
 *  includes/servicemodules.php (ServiceModules, ModuleOrders), shared with
 *  admin/modules.php and admin/orders.php.
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/servicemodules.php';

/** Run a service call; a ModuleError becomes the v2 failure envelope with the same code. */
function v2_p5_run(callable $fn): mixed
{
    if (!ServiceModules::ready()) {
        ApiV2::fail('UNAVAILABLE', [], 'Service modules are not installed yet.');
    }
    try {
        return $fn();
    } catch (ModuleError $e) {
        $code = isset(ApiV2::ERRORS[$e->errCode]) ? $e->errCode : 'BAD_REQUEST';
        [$ne, $en] = array_pad(explode(' · ', $e->getMessage(), 2), 2, '');
        ApiV2::fail($code, $e->fields, $en !== '' ? $en : '', $en !== '' ? $ne : '');
    }
}

/** ap26 (3 Dec 2026): orders belong to an account, so the session must have proved the number
 *  (bearer, or a cookie session that passed the WhatsApp code) - the sec1 F4/F5 rule. */
function v2_p5_proven(array $ctx): void
{
    require_once INCLUDE_PATH . '/customerprofile.php';
    if (ApiV2::$carrier !== 'bearer' && CustomerProfile::verifiedUserId() !== (int) $ctx['subject']['id']) {
        ApiV2::fail('FORBIDDEN', [], 'Sign in with the WhatsApp code first.', 'WhatsApp कोडले साइन इन गर्नुहोस्।');
    }
}

/** The caller's own order by its number, else 404 (another customer's order is "not found"). */
function v2_p5_own(array $ctx): array
{
    v2_p5_proven($ctx);
    $o = ModuleOrders::byNo((string) ($ctx['params']['order_no'] ?? ''));
    if ($o === null || (int) ($o['customer_user_id'] ?? 0) !== (int) $ctx['subject']['id']) {
        ApiV2::fail('NOT_FOUND');
    }
    ServiceModules::requireEnabled((string) $o['module_code']);
    return $o;
}

function v2_modulesList(array $ctx): array
{
    return v2_p5_run(static function (): array {
        $out = [];
        foreach (ServiceModules::all() as $m) {
            $code = (string) $m['code'];
            $row = ['code' => $code, 'name' => (string) $m['name'], 'name_ne' => (string) $m['name_ne'],
                'enabled' => (int) $m['enabled'] === 1];
            if ($code === 'bus') {
                $row['state'] = 'open';   // informational: bus booking never reads this table
            } elseif ($code === 'parcel') {
                $row['state'] = ServiceModules::parcelState();
                $terms = $row['state'] === 'open' ? ServiceModules::parcelTerms() : null;
                $row['terms_ne'] = $terms['ne'] ?? '';
                $row['terms_en'] = $terms['en'] ?? '';
            } else {
                $row['state'] = (int) $m['enabled'] === 1 ? 'coming_soon' : 'closed';
            }
            $out[] = $row;
        }
        return ['modules' => $out];
    });
}

function v2_parcelQuote(array $ctx): array
{
    $in = ApiV2::body();
    return v2_p5_run(static fn(): array => ServiceModules::parcelQuote($in));
}

function v2_orderCreate(array $ctx): array
{
    $s = $ctx['subject'];
    $in = ApiV2::body();
    $mod = strtolower(ApiV2::str($in, 'module', 20));
    if ($mod !== '' && $mod !== 'parcel') {
        ApiV2::fail('VALIDATION', ['module' => 'Only parcel takes orders today.']);
    }
    v2_p5_proven($ctx);
    $u = Database::fetch('SELECT phone, full_name FROM users WHERE id = :i', ['i' => (int) $s['id']]) ?? [];
    $o = v2_p5_run(static fn(): array => ModuleOrders::createParcel($in, [
        'id' => (int) $s['id'], 'phone' => (string) ($u['phone'] ?? ''), 'name' => (string) ($u['full_name'] ?? ''),
    ]));
    return ['order' => ModuleOrders::customerView($o, true, true)];
}

function v2_myOrders(array $ctx): array
{
    v2_p5_proven($ctx);
    return v2_p5_run(static function () use ($ctx): array {
        ServiceModules::requireEnabled('parcel');
        $limit = ApiV2::limit(20);
        $rows = ModuleOrders::listFor(['customer_user_id' => (int) $ctx['subject']['id']], $limit, ApiV2::afterId());
        $rows = ApiV2::page($rows, $limit);
        return ['orders' => array_map(static fn(array $o): array => ModuleOrders::customerView($o), $rows)];
    });
}

function v2_myOrder(array $ctx): array
{
    return v2_p5_run(static function () use ($ctx): array {
        $o = v2_p5_own($ctx);
        return ['order' => ModuleOrders::customerView($o, true, true)];
    });
}

function v2_orderPayment(array $ctx): array
{
    $in = ApiV2::body();
    return v2_p5_run(static function () use ($ctx, $in): array {
        $o = v2_p5_own($ctx);
        $o = ModuleOrders::submitPayment($o, ApiV2::str($in, 'ref', 60), (int) $ctx['subject']['id']);
        return ['order' => ModuleOrders::customerView($o, true, false)];
    });
}

function v2_orderCancelRequest(array $ctx): array
{
    $in = ApiV2::body();
    return v2_p5_run(static function () use ($ctx, $in): array {
        $o = v2_p5_own($ctx);
        $o = ModuleOrders::requestCancel($o, (int) $ctx['subject']['id'], ApiV2::str($in, 'reason', 200));
        return ['order' => ModuleOrders::customerView($o, true, false)];
    });
}

function v2_orderTrack(array $ctx): array
{
    $in = ApiV2::body();
    return v2_p5_run(static function () use ($in): array {
        $o = ModuleOrders::track(ApiV2::str($in, 'order_no', 30), ApiV2::str($in, 'phone_last4', 8));
        if ($o === null) {
            ApiV2::fail('NOT_FOUND', [], 'No order with that number and mobile.', 'त्यो नम्बर र मोबाइलको अर्डर भेटिएन।');
        }
        ServiceModules::requireEnabled((string) $o['module_code']);
        return ['order' => ModuleOrders::trackView($o)];
    });
}

function v2_staffOrders(array $ctx): array
{
    return v2_p5_run(static function () use ($ctx): array {
        $q = $ctx['query'];
        $limit = ApiV2::limit(50);
        $filter = [
            'module' => Security::clean((string) ($q['module'] ?? ''), 20),
            'status' => Security::clean((string) ($q['status'] ?? ''), 20),
            'q'      => Security::clean((string) ($q['q'] ?? ''), 40),
        ];
        $rows = ApiV2::page(ModuleOrders::listFor($filter, $limit, ApiV2::afterId()), $limit);
        return ['orders' => array_map(static fn(array $o): array => ModuleOrders::staffView($o), $rows),
            'statuses' => array_keys(ModuleOrders::STATUSES)];
    });
}

function v2_staffOrderStatus(array $ctx): array
{
    $s = $ctx['subject'];
    $in = ApiV2::body();
    $id = (int) ($ctx['params']['id'] ?? 0);
    if ($id <= 0 || !ctype_digit((string) ($ctx['params']['id'] ?? ''))) {
        ApiV2::fail('NOT_FOUND');
    }
    return v2_p5_run(static function () use ($s, $in, $id): array {
        $o = ModuleOrders::setStatus($id, ApiV2::str($in, 'status', 20), [
            'id' => (int) $s['id'], 'role' => (string) $s['role'],
            'can_verify' => (string) $s['role'] === 'superadmin' || Auth::can('payments.verify'),
        ], [
            'note' => ApiV2::str($in, 'note', 200), 'place' => ApiV2::str($in, 'place', 120),
            'lat' => $in['lat'] ?? null, 'lng' => $in['lng'] ?? null, 'payment_ref' => ApiV2::str($in, 'payment_ref', 60),
        ]);
        return ['order' => ModuleOrders::staffView($o, true)];
    });
}
