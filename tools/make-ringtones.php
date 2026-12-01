<?php
/**
 * =====================================================================
 *  tools/make-ringtones.php — the staff panel's three ring tones
 *  (1 Dec 2026, app1 W3; owner: "Seen nathichesamma bajirahos").
 *
 *  Writes, from plain maths (no sample of any phone or app ringtone):
 *    assets/sounds/shg-alarm.wav    urgent: four short alternating beeps, 1.6 s
 *    assets/sounds/shg-sos.wav      siren: one rising + falling sweep, 1.8 s
 *    assets/sounds/shg-booking.wav  pleasant: a two-note bell chime, 1.4 s
 *  16-bit mono PCM at 16 kHz, each under 60 KB, each loops cleanly (silent
 *  or faded at both ends). No OGG encoder on this machine, so the panel
 *  uses the .wav files (assets/js/admin-ring.js, alert_ring_tone_files_on).
 *
 *      php tools/make-ringtones.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

const RATE = 16000;

/** @param list<float> $s samples -1..1 */
function wav(string $path, array $s): int
{
    $pcm = '';
    foreach ($s as $v) {
        $pcm .= pack('v', (int) round(max(-1.0, min(1.0, $v)) * 32767) & 0xFFFF);
    }
    $hdr = 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVE'
         . 'fmt ' . pack('VvvVVvv', 16, 1, 1, RATE, RATE * 2, 2, 16)
         . 'data' . pack('V', strlen($pcm));
    $tmp = $path . '.tmp';
    file_put_contents($tmp, $hdr . $pcm);
    rename($tmp, $path);
    return strlen($hdr . $pcm);
}

/** a short linear fade so a loop never clicks */
function edges(array $s, float $sec = 0.01): array
{
    $n = (int) (RATE * $sec);
    $c = count($s);
    for ($i = 0; $i < $n && $i < $c; $i++) {
        $g = $i / $n;
        $s[$i] *= $g;
        $s[$c - 1 - $i] *= $g;
    }
    return $s;
}

/* urgent alarm: beeps at 0, .24, .48, .72 s (0.16 s each), alternating 988 / 1319 Hz, then a rest */
function alarm(): array
{
    $len = 1.6;
    $out = array_fill(0, (int) (RATE * $len), 0.0);
    foreach ([0.0, 0.24, 0.48, 0.72] as $i => $at) {
        $f  = $i % 2 === 0 ? 988.0 : 1319.0;
        $n  = (int) (RATE * 0.16);
        $o  = (int) (RATE * $at);
        $at2 = (int) (RATE * 0.006);
        for ($k = 0; $k < $n; $k++) {
            $t   = $k / RATE;
            $env = min(1.0, $k / $at2, ($n - $k) / $at2);     // 6 ms attack / release
            $v   = sin(2 * M_PI * $f * $t) + 0.30 * sin(2 * M_PI * 3 * $f * $t) + 0.12 * sin(2 * M_PI * 5 * $f * $t);
            $out[$o + $k] += 0.62 * $env * $v;
        }
    }
    return $out;
}

/* siren: 650 Hz up to 1250 Hz and back down (raised-cosine glide), a little 2nd / 3rd harmonic */
function sos(): array
{
    $len = 1.8;
    $n   = (int) (RATE * $len);
    $out = [];
    $ph  = 0.0;
    for ($k = 0; $k < $n; $k++) {
        $x    = $k / $n;                                      // 0..1 over the bar
        $f    = 650.0 + 600.0 * (0.5 - 0.5 * cos(2 * M_PI * $x));
        $ph  += 2 * M_PI * $f / RATE;
        $out[] = 0.58 * (sin($ph) + 0.25 * sin(2 * $ph) + 0.12 * sin(3 * $ph));
    }
    return edges($out, 0.012);
}

/* booking chime: G5 then C6, struck-bell partials with an exponential decay */
function booking(): array
{
    $len = 1.4;
    $out = array_fill(0, (int) (RATE * $len), 0.0);
    foreach ([[0.0, 784.0], [0.30, 1046.5]] as [$at, $f]) {
        $o = (int) (RATE * $at);
        $n = count($out) - $o;
        for ($k = 0; $k < $n; $k++) {
            $t   = $k / RATE;
            $env = min(1.0, $k / (RATE * 0.004)) * exp(-$t / 0.32);
            $v   = sin(2 * M_PI * $f * $t) + 0.32 * sin(2 * M_PI * 2.0 * $f * $t) * exp(-$t / 0.12)
                 + 0.14 * sin(2 * M_PI * 3.01 * $f * $t) * exp(-$t / 0.08);
            $out[$o + $k] += 0.5 * $env * $v;
        }
    }
    return edges($out, 0.02);
}

$dir = dirname(__DIR__) . '/assets/sounds';
if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
    fwrite(STDERR, "cannot create $dir\n");
    exit(1);
}
foreach (['shg-alarm' => alarm(), 'shg-sos' => sos(), 'shg-booking' => booking()] as $name => $s) {
    $bytes = wav($dir . '/' . $name . '.wav', $s);
    printf("%-12s %5.2f s  %6d bytes\n", $name, count($s) / RATE, $bytes);
}
