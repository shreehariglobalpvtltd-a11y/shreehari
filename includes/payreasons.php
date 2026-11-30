<?php
/**
 * =====================================================================
 *  includes/payreasons.php — why a UPI payment failed, in six words
 *  (pg3 Wave 0, 30 Nov 2026; used by pg3-09 in Wave B - nothing reads it yet).
 *
 *  A failed payment must say WHY and offer ONE next step, never a red screen:
 *
 *    reason          primary action   what the customer did / saw
 *    bank_declined   another_app      the bank or the account said no
 *    wrong_pin       try_again        UPI PIN wrong / too many tries
 *    daily_limit     another_app      the app's / bank's limit for the day or the payment
 *    timed_out       try_again        nobody answered in time
 *    you_cancelled   try_again        the customer closed / declined it
 *    app_error       another_app      anything else, and every code we do not know
 *
 *  "Pay at the counter / at boarding" is offered by the page only where the
 *  booking allows it - never from here.
 *
 *  Codes. The ICICI kit (PG Interface Specification v0.5) documents the success
 *  codes (0, 00, 000, 0000, P1000), user cancel 020 ("Cancel By User") and the
 *  pending codes the pg1 code waits on (P0030, U1000, R1001); success and pending
 *  are NOT failures and get no reason (null). The failure codes pg1 treats as
 *  final (039, P0031, P9505, P0039, P1100) carry no meaning in the kit, so they
 *  stay app_error until ICICI production says otherwise. The UPI (NPCI) reason
 *  codes a bank passes through (txnResponseCode) are mapped by their published
 *  meaning. To confirm against ICICI's production code list before pg3-09 ships.
 *
 *  Copy is ne / hi / en (Gujarati later). No codes, no "error" words, no blame.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class PayReasons
{
    /** reason => primary action */
    public const REASONS = [
        'bank_declined' => 'another_app',
        'wrong_pin'     => 'try_again',
        'daily_limit'   => 'another_app',
        'timed_out'     => 'try_again',
        'you_cancelled' => 'try_again',
        'app_error'     => 'another_app',
    ];

    /** Codes that are not a failure at all: success and "still waiting". */
    public const NOT_FAILED = ['0', '00', '000', '0000', 'P1000', 'SUC', 'P0030', 'U1000', 'R1001', 'PEN', 'PND', 'INI', 'REQ'];

    /** code (upper case) => reason */
    public const CODES = [
        /* ICICI Orange PG */
        '020'   => 'you_cancelled',   // userCancel API: "Cancel By User"
        '039'   => 'app_error',       // final failure in pg1; meaning not in the kit
        'P0031' => 'app_error',
        'P0039' => 'app_error',
        'P1100' => 'app_error',
        'P9505' => 'app_error',
        'REJ'   => 'bank_declined',   // txnStatus: rejected
        'FAI'   => 'app_error',
        'FAIL'  => 'app_error',
        'ERR'   => 'app_error',
        'EXP'   => 'timed_out',       // txnStatus: expired
        /* UPI (NPCI) reason codes */
        'ZA'    => 'you_cancelled',   // declined by the customer
        'ZM'    => 'wrong_pin',       // invalid UPI PIN
        'Z6'    => 'wrong_pin',       // UPI PIN tries exceeded
        'Z9'    => 'bank_declined',   // not enough money in the account
        'Z8'    => 'daily_limit',     // per-payment limit set by the bank
        'Z7'    => 'daily_limit',     // too many payments (frequency limit)
        'U03'   => 'daily_limit',     // net debit cap exceeded
        'U16'   => 'daily_limit',     // risk threshold (e.g. a new UPI user's first-day cap)
        'U30'   => 'bank_declined',   // debit failed at the bank
        'YE'    => 'bank_declined',   // account blocked / frozen
        'XY'    => 'bank_declined',   // the bank's core system is offline
        'U69'   => 'timed_out',       // the request expired
        'BT'    => 'timed_out',       // the bank did not answer in time
        'U90'   => 'timed_out',       // remitter bank too slow
        'U91'   => 'timed_out',       // beneficiary bank too slow
        'U28'   => 'app_error',       // the payment app's server is not reachable
    ];

    /** The six reasons in the three live languages: [title, one line, button]. */
    public const COPY = [
        'bank_declined' => [
            'en' => ['Your bank said no', 'Your bank did not accept this payment. Try another UPI app or another account.', 'Another app'],
            'hi' => ['बैंक ने मना किया', 'आपके बैंक ने यह भुगतान स्वीकार नहीं किया। दूसरा UPI ऐप या दूसरा खाता आज़माएँ।', 'दूसरा ऐप'],
            'ne' => ['बैंकले स्वीकार गरेन', 'तपाईंको बैंकले यो भुक्तानी स्वीकार गरेन। अर्को UPI एप वा अर्को खाता प्रयोग गर्नुहोस्।', 'अर्को एप'],
        ],
        'wrong_pin' => [
            'en' => ['UPI PIN did not match', 'Nothing was paid. Check your UPI PIN and try again.', 'Try again'],
            'hi' => ['UPI PIN मेल नहीं खाया', 'कोई भुगतान नहीं हुआ। UPI PIN जाँचकर फिर कोशिश करें।', 'फिर कोशिश करें'],
            'ne' => ['UPI PIN मिलेन', 'कुनै भुक्तानी भएन। UPI PIN जाँचेर फेरि प्रयास गर्नुहोस्।', 'फेरि प्रयास'],
        ],
        'daily_limit' => [
            'en' => ['Limit reached', 'This app or bank has a limit for today. Pay with another app or account.', 'Another app'],
            'hi' => ['सीमा पूरी हो गई', 'इस ऐप या बैंक की आज की सीमा पूरी हो गई। दूसरे ऐप या खाते से भुगतान करें।', 'दूसरा ऐप'],
            'ne' => ['सीमा पुग्यो', 'यो एप वा बैंकको आजको सीमा पुग्यो। अर्को एप वा खाताबाट तिर्नुहोस्।', 'अर्को एप'],
        ],
        'timed_out' => [
            'en' => ['It took too long', 'The payment did not finish in time. Check your bank app before you pay again.', 'Try again'],
            'hi' => ['बहुत देर हो गई', 'भुगतान समय पर पूरा नहीं हुआ। दोबारा भुगतान से पहले अपना बैंक ऐप देखें।', 'फिर कोशिश करें'],
            'ne' => ['धेरै समय लाग्यो', 'भुक्तानी समयमै पूरा भएन। फेरि तिर्नुअघि आफ्नो बैंक एप हेर्नुहोस्।', 'फेरि प्रयास'],
        ],
        'you_cancelled' => [
            'en' => ['Payment not finished', 'The payment was closed before it finished. Try again.', 'Try again'],
            'hi' => ['भुगतान पूरा नहीं हुआ', 'भुगतान पूरा होने से पहले बंद हुआ। फिर कोशिश करें।', 'फिर कोशिश करें'],
            'ne' => ['भुक्तानी पूरा भएन', 'भुक्तानी पूरा हुनुअघि बन्द भयो। फेरि प्रयास गर्नुहोस्।', 'फेरि प्रयास'],
        ],
        'app_error' => [
            'en' => ['The app could not finish', 'Nothing was confirmed. Try another UPI app.', 'Another app'],
            'hi' => ['ऐप पूरा नहीं कर सका', 'कुछ पक्का नहीं हुआ। दूसरा UPI ऐप आज़माएँ।', 'दूसरा ऐप'],
            'ne' => ['एपले पूरा गर्न सकेन', 'केही पक्का भएन। अर्को UPI एप प्रयोग गर्नुहोस्।', 'अर्को एप'],
        ],
    ];

    /**
     * The reason for a code: null for success / pending (not a failure), app_error for any
     * failure code we do not know. Trims and upper-cases; '' is a failure with no code.
     */
    public static function forCode(string $code): ?string
    {
        $c = strtoupper(trim($code));
        if (in_array($c, self::NOT_FAILED, true)) {
            return null;
        }
        return self::CODES[$c] ?? 'app_error';
    }

    /** another_app | try_again */
    public static function action(string $reason): string
    {
        return self::REASONS[$reason] ?? 'another_app';
    }

    /** @return array{title: string, line: string, button: string, action: string} */
    public static function copy(string $reason, string $lang = 'en'): array
    {
        $reason = isset(self::COPY[$reason]) ? $reason : 'app_error';
        $lang   = isset(self::COPY[$reason][$lang]) ? $lang : 'en';
        [$title, $line, $button] = self::COPY[$reason][$lang];
        return ['title' => $title, 'line' => $line, 'button' => $button, 'action' => self::action($reason)];
    }
}
