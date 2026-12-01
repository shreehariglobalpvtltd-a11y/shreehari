<?php
/**
 * =====================================================================
 *  includes/companyrules.php — the company's RULES in one place (acct1, owner 1 Dec 2026).
 *
 *  Owner (1 Dec 2026, with the poster "बस कर्मचारीका मुख्य नियम तथा जिम्मेवारी" and the two
 *  paper forms "Daily Counter Account" / "Head Office Daily Collection Report"):
 *  "yo niyam haru ni rakhdinus chahine chahine thau ma, passenger lai ticket ma niyam lekhdinus".
 *
 *  Three lists, each a Settings text the office may rewrite (one rule per line, admin/company-rules.php);
 *  an empty / missing setting gives the built-in list below, word for word from the owner's papers:
 *
 *    crew       rules_crew        the bus staff (driver app, chalani, Bus Control, printable poster)
 *    passenger  rules_passenger   the passenger (ticket picture, ticket page)
 *    counter    rules_counter     the counter day account (counter form, HO report)
 *
 *  + the company services line and the four bus phones (buses.public_code / public_phone, the
 *  crew1 data; the poster's numbers when the table has none).
 *
 *  Read-only, never throws to a caller: a database problem gives the built-in text.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class CompanyRules
{
    public const TITLE = [
        'crew'      => ['बस कर्मचारीका मुख्य नियम तथा जिम्मेवारी', 'Bus crew rules & duties'],
        'passenger' => ['यात्रुका लागि नियम', 'Rules for passengers'],
        'counter'   => ['महत्त्वपूर्ण नियम तथा सूचना', 'Important rules & notice'],
    ];

    /** The owner's poster, 1 Dec 2026 - heading: text. */
    public const CREW = [
        'यात्रा अघिको जाँच: सरसफाइ, सिट, चार्जिङ पोइन्ट, कागजात र लाइसेन्स चेक गर्ने।',
        'ग्रुप अपडेट: बस नम्बर र भिडियो बनाएर कम्पनीको ग्रुपमा पठाउने।',
        'सिट व्यवस्थापन: सिटअनुसार यात्रु बसाल्ने (एकल महिला र वृद्धवृद्धालाई प्राथमिकता दिने)।',
        'टिकट चेक, चलानी र मान्छे गन्ने: सबै यात्रुको टिकट चेक गर्ने, मान्छे गनेर कति यात्रु छन्/छैनन् यकिन विवरण निकाल्ने।',
        'भिजिटिङ कार्ड र ब्यानर बाँड्ने: सबै यात्रुलाई कम्पनीको भिजिटिङ कार्ड र ब्यानर बाँड्ने।',
        'अनाउन्स र समयपालन: पिकअप र खाना/खाजा रोक्नु ५ मिनेट अघि अनाउन्स गरी मान्छे गनेर ग्रुपमा अपडेट गर्ने।',
        'तत्काल समाधान: यात्रामा कुनै समस्या आए तुरुन्त ग्रुपमा जानकारी गराई समाधान गर्ने।',
        'सुरक्षित बिदाइ: गन्तव्यमा सबै यात्रु र सामान सुरक्षित बुझाउने।',
    ];

    /** For the ticket: the same promises seen from the seat (short - one line each on the picture). */
    public const PASSENGER = [
        'बस छुट्नु {report} मिनेट अगाडि चढ्ने ठाउँमा आइपुग्नुहोस्।',
        'सरकारी परिचयपत्र (ID) र यो टिकट यात्राभर साथमा राख्नुहोस्।',
        'टिकटको सिटमै बस्नुहोस् - एकल महिला र वृद्धवृद्धालाई प्राथमिकता।',
        'खाना/खाजा रोकाइमा अनाउन्स सुनेर समयमै बसमा फर्कनुहोस्।',
        'आफ्नो सामान आफैं सुरक्षित राख्नुहोस्; झर्दा सामान जाँच्नुहोस्।',
        'धुम्रपान, मदिरा र अवैध सामान बसमा पूर्ण निषेध छ।',
        'समस्या भए बस स्टाफ, बसको फोन वा अफिसमा तुरुन्त भन्नुहोस्।',
        'टिकट रद्द / मिति परिवर्तन अफिसबाट मात्र - कम्पनीको नियम लागू हुन्छ।',
    ];

    /** The owner's Daily Counter Account form, 1 Dec 2026 (the phones come from the settings). */
    public const COUNTER = [
        'यो आधिकारिक आर्थिक प्रमाण (Evidence) हो; सम्पूर्ण रकम र हिसाब राम्ररी नजाँची कृपया हस्ताक्षर (Signature) नगर्नुहोस्।',
        'यो पैसा लेनदेनको गोप्य हिसाबकिताब हो। कतै फेला परेमा कृपया नजिकको S Hari Global Pvt. Ltd. काउन्टर वा {office} / {wa} मा बुझाइदिनुहोला।',
        'रकम वा यात्रु संख्यामा केरमेट (Overwriting) नगर्नुहोस्; त्रुटि भएमा सच्याएर काउन्टर इन्चार्जको सही अनिवार्य गर्नुहोस्।',
        'नगद हस्तान्तरण गर्नुअघि अनलाइन भुक्तानी रसिद र नगद रकम दुवै मिलाएर मात्र बुझाउनुहोस्।',
        'यो दैनिक हिसाब फारम प्रत्येक दिन समयमै हेड अफिसमा बुझाउनु अनिवार्य छ।',
    ];

    public const SERVICES = 'कम्पनीका सेवाहरू: चार्जिङ पोइन्ट • CCTV • GPS • पिउने पानी • आकस्मिक औषधि • नम्र व्यवहार';

    /** The poster's four buses - used only when the buses table has no public line. */
    public const BUSES_DEFAULT = [
        ['code' => 'JAE-01', 'name' => 'JA Express',       'phone' => '+91 97129 01507'],
        ['code' => 'GLB-02', 'name' => 'Global Express',   'phone' => '+91 90817 01507'],
        ['code' => 'KRN-03', 'name' => 'Karnali Express',  'phone' => '+91 97252 01507'],
        ['code' => 'GUJ-04', 'name' => 'Gujarat Express',  'phone' => '+91 87340 01507'],
    ];

    public const KINDS = ['crew', 'passenger', 'counter'];

    /** @var array<string,list<string>> */
    private static array $cache = [];
    /** @var list<array{id:int,code:string,name:string,phone:string}>|null */
    private static ?array $buses = null;

    public static function flush(): void
    {
        self::$cache = [];
        self::$buses = null;
    }

    /** The setting that holds a list. */
    public static function key(string $kind): string
    {
        return 'rules_' . (in_array($kind, self::KINDS, true) ? $kind : 'crew');
    }

    /** The built-in list of a kind. @return list<string> */
    public static function builtIn(string $kind): array
    {
        return match ($kind) {
            'passenger' => self::PASSENGER,
            'counter'   => self::COUNTER,
            default     => self::CREW,
        };
    }

    /**
     * The list in force, placeholders kept ({office} {wa} {report}): the office's text (one per line, a
     * leading "1." / "-" / "•" dropped), else the built-in one. The editor shows this, so a save keeps them.
     *
     * @return list<string>
     */
    public static function raw(string $kind): array
    {
        $kind = in_array($kind, self::KINDS, true) ? $kind : 'crew';
        $list = [];
        try {
            $raw = class_exists('Settings') ? Settings::getString(self::key($kind), '') : '';
        } catch (Throwable $e) {
            $raw = '';
        }
        foreach (preg_split('/\R/u', $raw) ?: [] as $ln) {
            $ln = trim((string) preg_replace('/^\s*(?:[0-9०-९]+[.)।]|[-•*])\s*/u', '', (string) $ln));
            if ($ln !== '') {
                $list[] = mb_substr($ln, 0, 300);
            }
        }
        return $list === [] ? self::builtIn($kind) : array_slice($list, 0, 15);
    }

    /**
     * The list as people read it: raw() with {office} / {wa} = the head-office and WhatsApp numbers and
     * {report} = the ticket's report-before minutes (report_before_min), in Nepali digits.
     *
     * @return list<string>
     */
    public static function get(string $kind): array
    {
        $kind = in_array($kind, self::KINDS, true) ? $kind : 'crew';
        if (isset(self::$cache[$kind])) {
            return self::$cache[$kind];
        }
        $list = self::raw($kind);
        [$office, $wa] = self::phones();
        try {
            $rep = class_exists('Settings') ? max(0, Settings::getInt('report_before_min', 60)) : 60;   // the ticket's own "report by" minutes
        } catch (Throwable $e) {
            $rep = 60;
        }
        $map  = ['{office}' => $office, '{wa}' => $wa, '{report}' => self::digits((string) $rep)];
        $list = array_values(array_map(static fn(string $s): string => strtr($s, $map), array_slice($list, 0, 15)));
        return self::$cache[$kind] = $list;
    }

    /** Save the office's text ('' = back to the built-in list). Returns the list now in force. @return list<string> */
    public static function save(string $kind, string $text): array
    {
        $kind = in_array($kind, self::KINDS, true) ? $kind : 'crew';
        $text = trim(str_replace("\r", '', $text));
        /* a text pasted from what people read (numbers already filled in) gets its placeholders back,
           so the minutes / phones keep following the settings */
        [$office, $wa] = self::phones();
        try {
            $rep = class_exists('Settings') ? max(0, Settings::getInt('report_before_min', 60)) : 60;
        } catch (Throwable $e) {
            $rep = 60;
        }
        $text = strtr($text, [$office => '{office}', $wa => '{wa}', self::digits((string) $rep) . ' मिनेट' => '{report} मिनेट']);
        $same = implode("\n", self::builtIn($kind));
        Settings::set(self::key($kind), $text === $same ? '' : mb_substr($text, 0, 4000), 'string', 'rules');
        unset(self::$cache[$kind]);
        return self::get($kind);
    }

    /** [head office, WhatsApp], printable ("+91 91048 01507"). @return array{0:string,1:string} */
    public static function phones(): array
    {
        $office = '+91 91048 01507';
        $wa     = '+91 97264 01507';
        try {
            if (class_exists('Settings')) {
                $o = self::pretty(Settings::officePhone());
                $w = self::pretty(Settings::getString('ceo_whatsapp', Settings::getString('company_whatsapp', '')));
                $office = $o !== '' ? $o : $office;
                $wa     = $w !== '' ? $w : $wa;
            }
        } catch (Throwable $e) {
            // the poster's numbers
        }
        return [$office, $wa];
    }

    /** "+91 97129 01507" from any typing of an Indian / Nepali mobile; '' when it is not one. */
    public static function pretty(string $raw): string
    {
        $d = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($d) === 10 && preg_match('/^[6-9]/', $d)) {
            $d = '91' . $d;
        }
        if (preg_match('/^91(\d{5})(\d{5})$/', $d, $m)) {
            return '+91 ' . $m[1] . ' ' . $m[2];
        }
        if (preg_match('/^977(\d{5})(\d{5})$/', $d, $m)) {
            return '+977 ' . $m[1] . ' ' . $m[2];
        }
        return trim($raw);
    }

    /**
     * The buses with a public line (crew1: JAE-01 ... GUJ-04), in the website's order; the poster's
     * four when the table has none.
     *
     * @return list<array{id:int,code:string,name:string,phone:string}>
     */
    public static function buses(): array
    {
        if (self::$buses !== null) {
            return self::$buses;
        }
        $out = [];
        try {
            foreach (Database::fetchAll(
                "SELECT id, COALESCE(public_code, '') AS code, bus_name, COALESCE(public_phone, '') AS phone
                   FROM buses WHERE is_active = 1 AND COALESCE(public_code, '') <> '' AND COALESCE(show_public, 1) = 1
                  ORDER BY COALESCE(public_sort, 999), id") as $b) {
                $out[] = ['id' => (int) $b['id'], 'code' => (string) $b['code'], 'name' => trim((string) $b['bus_name']),
                          'phone' => self::pretty((string) $b['phone'])];
            }
        } catch (Throwable $e) {
            $out = [];
        }
        if ($out === []) {
            foreach (self::BUSES_DEFAULT as $b) {
                $out[] = ['id' => 0] + $b;
            }
        }
        return self::$buses = $out;
    }

    /** The public line of one bus (by id), or null. @return array{id:int,code:string,name:string,phone:string}|null */
    public static function bus(int $busId): ?array
    {
        foreach (self::buses() as $b) {
            if ($b['id'] === $busId && $busId > 0) {
                return $b;
            }
        }
        return null;
    }

    /** WhatsApp / plain text: the heading, the numbered list, (crew) services + bus phones. */
    public static function text(string $kind): string
    {
        $kind  = in_array($kind, self::KINDS, true) ? $kind : 'crew';
        $lines = ['📋 *' . self::TITLE[$kind][0] . '* · ' . self::TITLE[$kind][1]];
        foreach (self::get($kind) as $i => $r) {
            $lines[] = self::digits((string) ($i + 1)) . '. ' . $r;
        }
        if ($kind === 'crew') {
            $lines[] = '';
            $lines[] = '✅ ' . self::SERVICES;
            $lines[] = '📞 हाम्रा बसहरूको सम्पर्क नम्बर:';
            foreach (self::buses() as $b) {
                $lines[] = $b['code'] . ' · ' . $b['name'] . ': ' . $b['phone'];
            }
        }
        return implode("\n", $lines);
    }

    /** Nepali digits for the numbering. */
    public static function digits(string $s): string
    {
        return strtr($s, ['0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४', '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९']);
    }

    /**
     * A self-contained card (inline styles only, so it fits any page: the dark driver app, the
     * light admin pages, the chalani). $open = shown open; $theme 'dark' | 'light'.
     */
    public static function card(string $kind, bool $open = false, string $theme = 'light'): string
    {
        $kind = in_array($kind, self::KINDS, true) ? $kind : 'crew';
        $dark = $theme === 'dark';
        $bg   = $dark ? '#0F1C38' : '#FFFFFF';
        $ink  = $dark ? '#EAF0FF' : '#0B1F4A';
        $mut  = $dark ? '#A9B6D3' : '#4A5878';
        $line = $dark ? '#24365F' : '#E3E9F5';
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $o  = '<details class="shg-rules" style="background:' . $bg . ';color:' . $ink . ';border:1px solid ' . $line . ';border-left:5px solid #E8701A;border-radius:14px;padding:12px 14px;margin:12px 0"' . ($open ? ' open' : '') . '>';
        $o .= '<summary style="cursor:pointer;font-weight:800;font-size:16px;min-height:40px;display:flex;align-items:center;gap:8px">📋 '
            . $h(self::TITLE[$kind][0]) . ' <small style="font-weight:600;color:' . $mut . '">· ' . $h(self::TITLE[$kind][1]) . '</small></summary>';
        $o .= '<ol style="margin:8px 0 0;padding-left:22px;line-height:1.55;font-size:15px">';
        foreach (self::get($kind) as $r) {
            $parts = explode(':', $r, 2);
            $o .= '<li style="margin:4px 0">' . (count($parts) === 2 && mb_strlen($parts[0]) < 48
                ? '<b>' . $h($parts[0]) . ':</b>' . $h($parts[1]) : $h($r)) . '</li>';
        }
        $o .= '</ol>';
        if ($kind === 'crew') {
            $o .= '<div style="margin-top:10px;padding:8px 10px;border-radius:10px;background:' . ($dark ? '#2A2410' : '#FFF4E5') . ';font-weight:700;font-size:13.5px">' . $h(self::SERVICES) . '</div>';
            $o .= '<div style="margin-top:8px;display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:6px;font-size:14px">';
            foreach (self::buses() as $b) {
                $tel = preg_replace('/[^\d+]/', '', $b['phone']) ?? '';
                $o .= '<a href="tel:' . $h($tel) . '" style="display:block;padding:8px 10px;border:1px solid ' . $line . ';border-radius:10px;color:' . $ink . ';text-decoration:none">'
                    . '<b>' . $h($b['code']) . '</b> · ' . $h($b['name']) . '<br><span style="color:' . $mut . '">📞 ' . $h($b['phone']) . '</span></a>';
            }
            $o .= '</div>';
        }
        return $o . '</details>';
    }
}
