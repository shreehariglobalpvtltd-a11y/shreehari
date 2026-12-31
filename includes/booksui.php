<?php
/** includes/booksui.php - bk1 (1 Jan 2027): the shared look and small parts of money-board / money-book / store / attendance. */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/moneybook.php';

final class BooksUi
{
    public static function e(mixed $v): string { return Security::e((string) $v); }

    /** Not migrated: a plain notice, never a 500. */
    public static function gate(string $title, string $active): void
    {
        if (MoneyBook::ready()) { return; }
        admin_header($title, $active);
        echo '<div class="panel" style="padding:18px">यो पेज अझै सेटअप भएको छैन · Not set up yet. Run <code>' . self::e(MoneyBook::MIGRATION) . '</code>.</div>';
        admin_footer();
        exit;
    }

    public static function css(): string
    {
        return '<style>
.bk{max-width:1180px;margin:0 auto;padding:0 0 60px;font-variant-numeric:tabular-nums;color:var(--ink,#16233b)}.bk *{box-sizing:border-box}.bk [hidden]{display:none!important}
.bk h2{font-size:18px;margin:26px 0 10px;border:0;background:none;padding:0}
.bk-tools{display:flex;flex-wrap:wrap;gap:8px;align-items:end;margin:0 0 16px}
.bk-tools a,.bk-tools button,.bk .b{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:0 15px;border-radius:10px;border:1px solid var(--line,#cfd9ea);background:var(--card,#fff);color:var(--ink,#16233b);font:600 14px/1.2 inherit;font-family:inherit;text-decoration:none;cursor:pointer}
.bk-tools a[aria-current]{background:#0A2A5E;border-color:#0A2A5E;color:#fff}
.bk .b.go{background:#0A2A5E;border-color:#0A2A5E;color:#fff;font-size:16px;min-height:48px;padding:0 22px}
.bk .b.s{min-height:44px;padding:0 11px;font-size:13px}
.bk label{display:grid;gap:4px;font-size:13px;font-weight:600;color:var(--ink,#16233b);min-width:0}
.bk input:not([type=checkbox]):not([type=radio]),.bk select{width:100%;min-height:46px;border:1px solid #8293ad;border-radius:10px;padding:0 11px;font:500 16px/1.3 inherit;font-family:inherit;background:var(--card,#fff);color:var(--ink,#16233b)}
.bk :focus-visible{outline:3px solid #6d9bff;outline-offset:1px}
.bk-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:12px;align-items:end;border:1px solid var(--line,#d5deec);border-radius:14px;background:var(--card,#fff);padding:16px;margin:0 0 14px}
.bk-form .w{grid-column:1/-1}.bk-form .ck{display:flex;gap:8px;align-items:center;min-height:44px}.bk-form .ck input{width:20px;height:20px}
.bk details>summary{cursor:pointer;min-height:48px;display:flex;align-items:center;gap:10px;font-weight:700;font-size:16px;list-style:none}.bk summary::-webkit-details-marker{display:none}.bk summary::before{content:"+";flex:none;width:26px;height:26px;border-radius:8px;display:grid;place-items:center;background:#0A2A5E;color:#fff;font-size:18px;line-height:1}.bk details[open]>summary::before{content:"−"}
.bk-msg{padding:12px 15px;border-radius:11px;margin:0 0 14px;font-weight:600}.bk-msg.ok{background:#e2f5e9;color:#0b5a30}.bk-msg.bad{background:#fde6e4;color:#8c1d18}
.bk-t{overflow-x:auto;border:1px solid var(--line,#d5deec);border-radius:14px;background:var(--card,#fff);margin:0 0 14px}
.bk-t table{width:100%;border-collapse:collapse;font-size:14.5px;margin:0}.bk-t th,.bk-t td{padding:11px 13px;text-align:left;border-bottom:1px solid var(--line,#e6ecf5);vertical-align:middle}
.bk-t thead th{font-size:12.5px;color:var(--mut,#52627c);font-weight:600;white-space:nowrap}.bk-t tr:last-child>*{border-bottom:0}.bk-t .n{text-align:right;white-space:nowrap}
.bk-t tfoot th,.bk-t tfoot td{font-weight:800;border-top:2px solid var(--line,#d5deec)}.bk-t td small{display:block;color:var(--mut,#52627c);font-size:12.5px}.bk-t td small.dn{color:#b3261e;font-weight:700}.bk-t td small.up{color:#0b6b38}
.bk .up{color:#0b6b38}.bk .dn{color:#b3261e}.bk .void{opacity:.62;text-decoration:line-through}.bk .mut{color:var(--mut,#52627c)}
.bk-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.bk-row form{margin:0}
@media(max-width:600px){.bk-form{grid-template-columns:1fr 1fr;padding:13px}.bk-form .f{grid-column:1/-1}.bk-t th,.bk-t td{padding:10px}}
@media print{@page{size:A4;margin:11mm}header.tb,nav.side,.hm-bar,.hm-tabs,.no-print,.bk-tools{display:none!important}main.wrap{margin:0!important;padding:0!important;max-width:none!important}.bk-t{border-color:#999;break-inside:avoid}.bk{color:#000}}
</style>';
    }

    /** @param array{0: string, 1: string}|null $f */
    public static function flash(?array $f): string
    {
        return $f === null ? '' : '<div class="bk-msg ' . ($f[0] === 'ok' ? 'ok' : 'bad') . '" role="' . ($f[0] === 'ok' ? 'status' : 'alert') . '">' . self::e($f[1]) . '</div>';
    }

    public static function takeFlash(string $k): ?array
    {
        $f = $_SESSION[$k] ?? null;
        unset($_SESSION[$k]);
        return is_array($f) ? $f : null;
    }

    /** [from, to] from the query: ?p=today|yesterday|week|month|last|year or ?from&to. @return array{0: string, 1: string, 2: string} */
    public static function period(string $default = 'today'): array
    {
        $t = todayISO();
        $p = (string) ($_GET['p'] ?? '');
        $f = (string) ($_GET['from'] ?? '');
        $to = (string) ($_GET['to'] ?? '');
        if ($p === '' && Security::isValidDate($f)) {
            $to = Security::isValidDate($to) ? $to : $f;
            if ($f > $to) { [$f, $to] = [$to, $f]; }
            $to = min($to, $t);
            $f  = min($f, $to);
            return [max($f, addDaysISO($to, -1095)), $to, ''];
        }
        $p = in_array($p, ['today', 'yesterday', 'week', 'month', 'last', 'year'], true) ? $p : $default;
        return match ($p) {
            'yesterday' => [addDaysISO($t, -1), addDaysISO($t, -1), $p],
            'week'  => [addDaysISO($t, 1 - (int) date('N', strtotime($t))), $t, $p],
            'month' => [substr($t, 0, 8) . '01', $t, $p],
            'last'  => [date('Y-m-01', strtotime(substr($t, 0, 8) . '01 -1 day')), addDaysISO(substr($t, 0, 8) . '01', -1), $p],
            'year'  => [substr($t, 0, 5) . '01-01', $t, $p],
            default => [$t, $t, 'today'],
        };
    }

    public static function periodBar(string $page, string $from, string $to, string $p, array $keep = []): string
    {
        $h = '<div class="bk-tools no-print">';
        foreach (['today' => 'आज', 'yesterday' => 'हिजो', 'week' => 'यो हप्ता', 'month' => 'यो महिना', 'last' => 'गएको महिना', 'year' => 'यो वर्ष'] as $k => $l) {
            $h .= '<a href="' . self::e($page . '?' . http_build_query(['p' => $k] + $keep)) . '"' . ($p === $k ? ' aria-current="page"' : '') . '>' . $l . '</a>';
        }
        $h .= '<form method="get" class="bk-row" action="' . self::e($page) . '">';
        foreach ($keep as $k => $v) { $h .= '<input type="hidden" name="' . self::e($k) . '" value="' . self::e($v) . '">'; }
        return $h . '<input type="date" name="from" value="' . self::e($from) . '" max="' . todayISO() . '" aria-label="देखि · From" style="width:160px"><input type="date" name="to" value="' . self::e($to) . '" max="' . todayISO() . '" aria-label="सम्म · To" style="width:160px"><button>हेर्ने</button></form></div>';
    }

    public static function label(string $from, string $to): string
    {
        return $from === $to ? formatDate($from, 'j M Y') : formatDate($from, 'j M Y') . ' – ' . formatDate($to, 'j M Y');
    }

    public static function newUuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** "counted" cell with its difference under it, for both account tables. */
    public static function countCell(array $a): string
    {
        if ($a['count'] === null) { return '<td class="n mut">गनेको छैन</td>'; }
        $c = (string) $a['currency'];
        $d = (float) $a['diff'];
        return '<td class="n">' . self::e(MoneyBook::fmt((float) $a['count']['counted'], $c)) . ' <span class="mut">(' . self::e(formatDate((string) $a['count']['on_date'], 'j M')) . ')</span><small class="' . ($d == 0.0 ? 'up' : 'dn') . '">'
            . ($d == 0.0 ? 'मिल्यो ✓' : 'फरक ' . self::e(MoneyBook::fmt(abs($d), $c)) . ($d < 0 ? ' घटी' : ' बढी')) . '</small></td>';
    }

    /** csrf + act + one id per printed form: the same form sent twice is saved once. */
    public static function head(string $act, bool $once = true): string
    {
        return Security::csrfField() . '<input type="hidden" name="act" value="' . self::e($act) . '">' . ($once ? '<input type="hidden" name="client_uuid" value="' . self::newUuid() . '">' : '');
    }

    /** A small "take back" form that asks why. */
    public static function backForm(string $act, int $id): string
    {
        return '<form method="post" class="no-print" onsubmit="var r=prompt(\'किन फिर्ता गर्ने? · Why take it back?\');if(!r)return false;this.reason.value=r">' . self::head($act, false)
            . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="reason" value=""><button class="b s">फिर्ता लिने</button></form>';
    }

    /** Run a POST action, keep the message, go back to a plain page. */
    public static function post(string $flashKey, string $back, callable $do): never
    {
        try {
            if (!Security::verifyCsrf()) { throw new RuntimeException('यो पेज धेरै बेर खुला थियो, फेरि प्रयास गर्नुहोस् · Open too long, try again.'); }
            if (!MoneyBook::mayWrite()) { throw new RuntimeException('लेख्ने अनुमति छैन · You may only read this page.'); }
            $_SESSION[$flashKey] = ['ok', (string) $do()];
        } catch (PDOException $e) {
            Logger::exception($e, 'books');
            $_SESSION[$flashKey] = ['bad', 'सेभ भएन, फेरि प्रयास गर्नुहोस् · Not saved, try again.'];
        } catch (RuntimeException $e) {
            $_SESSION[$flashKey] = ['bad', $e->getMessage()];
        }
        Response::redirect($back);
    }
}
