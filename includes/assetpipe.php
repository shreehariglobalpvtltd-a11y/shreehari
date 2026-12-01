<?php
/**
 * includes/assetpipe.php - speed1 (owner 1 Dec 2026: "speed ni gardeu").
 *
 * The customer app loads ~50 scripts and stylesheets. Two things made it slow on a phone:
 *   1. every file carried the engineering notes and the indentation of its source
 *      (3.2 MB to read, 880 KB on the wire for the first open), and
 *   2. every deploy changed the ?v= stamp of ALL files, so a phone downloaded the whole
 *      bundle again although two or three files had changed.
 *
 * AssetPipe fixes both at SERVE time, so nobody has to run a build step and the sources
 * (and their ?v= stamps, sw.js PRECACHE, tests/asset-version-test.php) stay as they are:
 *
 *   /assets/js/05-router.js?v=20261202a
 *        -> /assets/m/3f9c2a71b0-05-router.js?v=3f9c2a71b0     (comment-free copy, named by content)
 *        -> /assets/js/05-router.js?v=3f9c2a71b0              (when a copy cannot be made)
 *
 * The copy is written once per content (lazily, under a lock, temp file + rename) into
 * assets/m/, which is NOT in git. A file that has not changed keeps its URL across
 * deploys, so the browser and the service worker keep their copy.
 *
 * The "minifier" is deliberately timid. JS: it removes whole comment lines, blank lines
 * and leading indentation - only where the scanner is at top-level code - and refuses
 * the file (the original is served) when it ends in an unexpected state. It never joins
 * two lines, so automatic semicolon insertion reads the same program. CSS: comments and
 * the whitespace around lines. tests/speed1-assetpipe-test.php checks every bundle file
 * (with node, when it is installed, the result is also parsed).
 *
 * Switches (settings): asset_pipe_on (0 = the page is sent exactly as before),
 * asset_min_on (0 = content-named URLs but no comment-free copies).
 */
declare(strict_types=1);

final class AssetPipe
{
    /** Part of every content name: bump when the copy rules below change. */
    public const PIPE_VER = 'p1';
    public const OUT_DIR  = 'assets/m';
    /**
     * Files that read their own <script src> to find a sibling: 14-counter.js -> agent-picker.js
     * (and its version badge), 18-journey.js -> css/journey.css with the same ?v= (so that
     * stylesheet is listed too: the worker must store the URL the page asks for). They keep
     * the stamped URL. A new script that does the same belongs here
     * (tests/speed1-assetpipe-test.php looks for document.currentScript / script[src*=).
     */
    public const LEAVE = ['/assets/js/14-counter.js', '/assets/js/agent-picker.js', '/assets/js/18-journey.js', '/assets/css/journey.css'];
    /** A single request spends at most this long making copies; the next request continues. */
    private const BUILD_BUDGET_S = 1.5;
    /** @var array<string,array{m:int,s:int,h:string,min:?string}>|null */
    private static ?array $state = null;
    private static bool $dirty = false;
    private static ?string $root = null;
    /** @var resource|false|null */
    private static $lock = null;
    private static float $t0 = 0.0;
    /** @var array<string,string> */
    private static array $memo = [];

    public static function root(): string
    {
        return self::$root ??= dirname(__DIR__);
    }

    /** Tests point the pipe at a scratch tree. */
    public static function useRoot(?string $root): void
    {
        self::$root  = $root;
        self::$state = null;
        self::$dirty = false;
        self::$memo  = [];
    }

    private static function flag(string $key): bool
    {
        try {
            return class_exists('Settings') ? Settings::getBool($key, true) : true;
        } catch (Throwable $e) {
            return true;
        }
    }

    public static function on(): bool
    {
        return self::flag('asset_pipe_on');
    }

    private static function statePath(): string
    {
        return rtrim(sys_get_temp_dir(), '/\\') . '/shg-assetpipe-' . self::PIPE_VER . '-' . md5(self::root()) . '.json';
    }

    private static function load(): void
    {
        if (self::$state !== null) {
            return;
        }
        $raw = @file_get_contents(self::statePath());
        $dec = is_string($raw) ? json_decode($raw, true) : null;
        self::$state = is_array($dec) ? $dec : [];
    }

    /** Write the state back (temp file + rename). Called once at the end of a rewrite. */
    public static function flush(): void
    {
        if (self::$dirty && self::$state !== null) {
            $p = self::statePath();
            $tmp = $p . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, json_encode(self::$state, JSON_UNESCAPED_SLASHES)) !== false) {
                @rename($tmp, $p);
            }
            self::$dirty = false;
        }
        if (is_resource(self::$lock)) {
            @flock(self::$lock, LOCK_UN);
            @fclose(self::$lock);
        }
        self::$lock = null;
    }

    /** Only one request at a time makes copies; the others send the page without waiting. */
    private static function mayBuild(): bool
    {
        if (self::$lock === false) {
            return false;
        }
        if (self::$lock === null) {
            self::$t0 = microtime(true);
            $dir = self::root() . '/' . self::OUT_DIR;
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            if (!is_dir($dir) || !is_writable($dir)) {
                self::$lock = false;
                return false;
            }
            $fh = @fopen($dir . '/.lock', 'c');
            if ($fh === false || !@flock($fh, LOCK_EX | LOCK_NB)) {
                if (is_resource($fh)) {
                    @fclose($fh);
                }
                self::$lock = false;
                return false;
            }
            self::$lock = $fh;
            /* another request may have finished copies since this one read the state */
            self::$state = null;
            self::load();
        }
        return (microtime(true) - self::$t0) < self::BUILD_BUDGET_S;
    }

    private static function validPath(string $path): bool
    {
        return preg_match('~^/assets/[A-Za-z0-9_\-./]+\.[A-Za-z0-9]{2,5}$~', $path) === 1 && !str_contains($path, '..');
    }

    /**
     * The URL to send for one asset path ('/assets/js/x.js'). '' = the file is not there
     * (the caller keeps what it had).
     */
    public static function url(string $path): string
    {
        if (isset(self::$memo[$path])) {
            return self::$memo[$path];
        }
        if (!self::validPath($path) || in_array($path, self::LEAVE, true)) {
            return '';                             // LEAVE: the stamped URL stays (the file reads its own ?v=)
        }
        $abs = self::root() . $path;
        $st  = @stat($abs);
        if ($st === false || !is_file($abs)) {
            return '';
        }
        self::load();
        $e = self::$state[$path] ?? null;
        if (!is_array($e) || (int) ($e['m'] ?? 0) !== (int) $st['mtime'] || (int) ($e['s'] ?? -1) !== (int) $st['size'] || !is_string($e['h'] ?? null)) {
            $md5 = @md5_file($abs);
            if (!is_string($md5)) {
                return '';
            }
            $e = ['m' => (int) $st['mtime'], 's' => (int) $st['size'], 'h' => substr(md5(self::PIPE_VER . $md5), 0, 10), 'min' => null];
            self::$state[$path] = $e;
            self::$dirty = true;
        }
        $h   = (string) $e['h'];
        $ext = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        $plain = $path . '?v=' . $h;
        if (($ext !== 'js' && $ext !== 'css') || !self::flag('asset_min_on')) {
            return self::$memo[$path] = $plain;
        }
        $rel = self::OUT_DIR . '/' . $h . '-' . basename($path);
        if (($e['min'] ?? null) === $rel && is_file(self::root() . '/' . $rel)) {
            return self::$memo[$path] = '/' . $rel . '?v=' . $h;
        }
        if (($e['min'] ?? null) === '') {
            return self::$memo[$path] = $plain;   // tried: no copy for this content
        }
        if (is_file(self::root() . '/' . $rel)) {  // made earlier (the state file was lost)
            self::$state[$path]['min'] = $rel;
            self::$dirty = true;
            return self::$memo[$path] = '/' . $rel . '?v=' . $h;
        }
        if (!self::mayBuild()) {
            return $plain;                         // not memoised: a later call in this request may build it
        }
        $src = @file_get_contents($abs);
        $min = is_string($src) ? ($ext === 'js' ? self::minifyJs($src) : self::minifyCss($src)) : null;
        $ok  = is_string($min) && $min !== '' && strlen($min) < strlen((string) $src) && self::put($rel, $min);
        self::$state[$path]['min'] = $ok ? $rel : '';
        self::$dirty = true;
        if ($ok) {
            self::prune();
        }
        return self::$memo[$path] = $ok ? '/' . $rel . '?v=' . $h : $plain;
    }

    private static function put(string $rel, string $data): bool
    {
        $abs = self::root() . '/' . $rel;
        $tmp = $abs . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $data) === false) {
            return false;
        }
        @chmod($tmp, 0644);
        if (!@rename($tmp, $abs)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /** Old copies (not the current content of any file, older than 14 days) are removed - at most once per request that built something. */
    private static function prune(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        $dir = self::root() . '/' . self::OUT_DIR;
        $keep = [];
        foreach ((array) self::$state as $e) {
            if (is_array($e) && is_string($e['min'] ?? null) && $e['min'] !== '') {
                $keep[basename($e['min'])] = true;
            }
        }
        $old = time() - 14 * 86400;
        foreach ((array) @scandir($dir) as $f) {
            if (!is_string($f) || $f === '' || $f[0] === '.' || isset($keep[$f])) {
                continue;
            }
            $p = $dir . '/' . $f;
            if (is_file($p) && (int) @filemtime($p) < $old) {
                @unlink($p);
            }
        }
    }

    /**
     * Paths -> URLs for the service worker's precache list and the lazy loaders.
     *
     * @param list<string> $paths
     * @return array<string,string>
     */
    public static function map(array $paths): array
    {
        $out = [];
        foreach ($paths as $p) {
            if (!is_string($p)) {
                continue;
            }
            $u = self::url($p);
            if ($u !== '') {
                $out[$p] = $u;
            }
        }
        return $out;
    }

    /** Scripts the app loads by itself, later (13-admin-routes.js shgLazyLoad, 16-lazy.js own-style). */
    public const LAZY = ['/assets/js/16-lazy.js', '/assets/nav/own-style.js'];

    /**
     * The scripts and stylesheets sw.js precaches (read from its PRECACHE list), as
     * path -> URL. The worker asks for this at install (api/asset-map.php) so it stores
     * the same files the page loads, not a second copy under the build stamp.
     *
     * @return array<string,string>
     */
    public static function precacheMap(): array
    {
        if (!self::on()) {
            return [];
        }
        $sw = @file_get_contents(self::root() . '/sw.js');
        if (!is_string($sw) || preg_match_all("~'(/assets/(?:js|css)/[A-Za-z0-9_\-.]+\.(?:js|css))\?v=' \+ ASSET_VER~", $sw, $m) < 1) {
            return [];
        }
        $map = self::map(array_values(array_unique($m[1])));
        self::flush();
        return $map;
    }

    /**
     * The page, with every stamped script / stylesheet URL replaced by its content-named
     * one and the lazy loaders' map added. Any failure returns the page untouched.
     */
    public static function rewriteHtml(string $html): string
    {
        if ($html === '' || !self::on()) {
            return $html;
        }
        try {
            $out = preg_replace_callback(
                '~(/assets/(?:js|css)/[A-Za-z0-9_\-.]+\.(?:js|css))\?v=\d{8}[a-z]{1,2}(?![A-Za-z0-9])~',
                static function (array $m): string {
                    $u = self::url($m[1]);
                    return $u !== '' ? $u : $m[0];
                },
                $html
            );
            if (!is_string($out) || $out === '') {
                return $html;
            }
            $lazy = self::map(self::LAZY);
            $pos  = stripos($out, '</head>');
            if ($lazy !== [] && $pos !== false) {
                $tag = '<script>window.SHG_ASSET_URLS=' . json_encode($lazy, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>' . "\n";
                $out = substr($out, 0, $pos) . $tag . substr($out, $pos);
            }
            self::flush();
            return $out;
        } catch (Throwable $e) {
            try {
                self::flush();
            } catch (Throwable $e2) {
            }
            if (class_exists('Logger')) {
                try {
                    Logger::error('AssetPipe: ' . $e->getMessage());
                } catch (Throwable $e3) {
                }
            }
            return $html;
        }
    }

    /* ------------------------------------------------------------------ JS */

    private const RE_KEYWORDS = ['return', 'typeof', 'instanceof', 'in', 'of', 'new', 'delete', 'void', 'throw', 'case', 'do', 'else', 'yield', 'await'];

    /**
     * Whole comment lines, blank lines and leading indentation are dropped where the
     * scanner stands at top-level code. Everything else is copied byte for byte. null =
     * the scanner lost its place (unterminated comment / template): serve the original.
     */
    public static function minifyJs(string $src): ?string
    {
        if (str_starts_with($src, "\xEF\xBB\xBF")) {
            $src = substr($src, 3);
        }
        $src = str_replace(["\r\n", "\r"], "\n", $src);
        $n   = strlen($src);
        $out = '';
        $i   = 0;
        /* template stack: -1 = inside template text, >= 0 = inside a ${ } expression at that brace depth */
        $tpl = [];
        $top = 0;
        $lineStart = true;      // at the first position of a line, in top-level code
        while ($i < $n) {
            $top = count($tpl);
            if ($top > 0 && $tpl[$top - 1] === -1) {
                /* template text: verbatim up to ` or ${ */
                $j = $i + strcspn($src, '`\\$', $i);
                if ($j >= $n) {
                    return null;
                }
                $c = $src[$j];
                if ($c === '\\') {
                    $j = min($n, $j + 2);
                } elseif ($c === '`') {
                    array_pop($tpl);
                    $j++;
                } elseif ($j + 1 < $n && $src[$j + 1] === '{') {
                    $tpl[] = 0;
                    $j += 2;
                } else {
                    $j++;
                }
                $out .= substr($src, $i, $j - $i);
                $i = $j;
                continue;
            }
            if ($lineStart && $top === 0) {
                /* first non-blank of the line */
                $j = $i + strspn($src, " \t", $i);
                if ($j >= $n) {
                    break;
                }
                $c = $src[$j];
                if ($c === "\n") {            // blank line
                    $i = $j + 1;
                    continue;
                }
                if ($c === '/' && $j + 1 < $n && $src[$j + 1] === '/') {   // a comment line
                    $e = strpos($src, "\n", $j);
                    $i = $e === false ? $n : $e + 1;
                    continue;
                }
                if ($c === '/' && $j + 1 < $n && $src[$j + 1] === '*') {   // a block comment that opens the line
                    $e = strpos($src, '*/', $j + 2);
                    if ($e === false) {
                        return null;
                    }
                    $k = $e + 2;
                    $k += strspn($src, " \t", $k);
                    if ($k >= $n) {
                        $i = $n;
                        break;
                    }
                    $i = $src[$k] === "\n" ? $k + 1 : $k;   // code after the comment: carry on, still a line start
                    continue;
                }
                $i = $j;                      // the indentation is dropped
                $lineStart = false;
            }
            /* code (top level or a ${ } expression): copy up to the next character that changes state */
            $j = $i + strcspn($src, "'\"`/\n{}", $i);
            if ($j > $i) {
                $out .= substr($src, $i, $j - $i);
                $i = $j;
            }
            if ($i >= $n) {
                break;
            }
            $c = $src[$i];
            if ($c === "\n") {
                $out .= "\n";
                $i++;
                $lineStart = $top === 0;      // inside a ${ } expression the next line is copied as it is
                continue;
            }
            if ($c === '{' || $c === '}') {
                if ($top > 0) {
                    if ($c === '{') {
                        $tpl[$top - 1]++;
                    } elseif ($tpl[$top - 1] === 0) {
                        array_pop($tpl);      // the } that closes ${ … } - back to template text
                    } else {
                        $tpl[$top - 1]--;
                    }
                }
                $out .= $c;
                $i++;
                continue;
            }
            if ($c === '`') {
                $tpl[] = -1;
                $out .= $c;
                $i++;
                continue;
            }
            if ($c === "'" || $c === '"') {
                $k = $i + 1;
                while ($k < $n) {
                    $k += strcspn($src, $c . "\\\n", $k);
                    if ($k >= $n) {
                        break;
                    }
                    if ($src[$k] === '\\') {
                        $k += 2;              // an escaped character (also a line continuation)
                        continue;
                    }
                    if ($src[$k] === $c) {
                        $k++;
                    }
                    break;                    // closing quote, or an unterminated string ends at the line end
                }
                $k = min($k, $n);
                $out .= substr($src, $i, $k - $i);
                $i = $k;
                continue;
            }
            /* $c === '/' */
            $d = $i + 1 < $n ? $src[$i + 1] : '';
            if ($d === '/') {                 // a comment after code: copied as it is
                $e = strpos($src, "\n", $i);
                $e = $e === false ? $n : $e;
                $out .= substr($src, $i, $e - $i);
                $i = $e;
                continue;
            }
            if ($d === '*') {                 // a comment after code (may span lines): copied as it is
                $e = strpos($src, '*/', $i + 2);
                if ($e === false) {
                    return null;
                }
                $out .= substr($src, $i, $e + 2 - $i);
                $i = $e + 2;
                continue;
            }
            if (self::regexAllowed($src, $i)) {
                $k = $i + 1;
                $cls = false;
                $end = -1;
                while ($k < $n) {
                    $ch = $src[$k];
                    if ($ch === "\n") {
                        break;
                    }
                    if ($ch === '\\') {
                        $k += 2;
                        continue;
                    }
                    if ($ch === '[') {
                        $cls = true;
                    } elseif ($ch === ']') {
                        $cls = false;
                    } elseif ($ch === '/' && !$cls) {
                        $end = $k;
                        break;
                    }
                    $k++;
                }
                if ($end > 0) {
                    $k = $end + 1;
                    $k += strspn($src, 'abcdefghijklmnopqrstuvwxyz', $k);
                    $out .= substr($src, $i, $k - $i);
                    $i = $k;
                    continue;
                }
            }
            $out .= '/';                      // a division
            $i++;
        }
        if ($tpl !== []) {
            return null;                      // ended inside a template: the scanner lost its place
        }
        return rtrim($out, "\n") . "\n";
    }

    /** May a "/" at $i start a regular expression? Decided by what stands before it. */
    private static function regexAllowed(string $src, int $i): bool
    {
        $k = $i - 1;
        while ($k >= 0 && ($src[$k] === ' ' || $src[$k] === "\t" || $src[$k] === "\n")) {
            $k--;
        }
        if ($k < 0) {
            return true;
        }
        $p = $src[$k];
        if (strpos('(,=:[!&|?{};+-*%<>~^', $p) !== false) {
            return true;
        }
        if (ctype_alnum($p) || $p === '_' || $p === '$') {
            $e = $k;
            while ($k >= 0 && (ctype_alnum($src[$k]) || $src[$k] === '_' || $src[$k] === '$')) {
                $k--;
            }
            return in_array(substr($src, $k + 1, $e - $k), self::RE_KEYWORDS, true);
        }
        return false;                         // ) ] } " ' ` and anything else: a division
    }

    /* ----------------------------------------------------------------- CSS */

    /**
     * Comments go, every line loses the whitespace around it, blank lines go. Strings and
     * url(...) are copied byte for byte. null = an unterminated comment or string.
     */
    public static function minifyCss(string $src): ?string
    {
        if (str_starts_with($src, "\xEF\xBB\xBF")) {
            $src = substr($src, 3);
        }
        $src = str_replace(["\r\n", "\r"], "\n", $src);
        $n   = strlen($src);
        $buf = '';
        $i   = 0;
        while ($i < $n) {
            $j = $i + strcspn($src, "/'\"uU", $i);
            if ($j > $i) {
                $buf .= substr($src, $i, $j - $i);
                $i = $j;
            }
            if ($i >= $n) {
                break;
            }
            $c = $src[$i];
            if ($c === '/') {
                if ($i + 1 < $n && $src[$i + 1] === '*') {
                    $e = strpos($src, '*/', $i + 2);
                    if ($e === false) {
                        return null;
                    }
                    /* a comment between two tokens stays a separator */
                    $prev = $buf === '' ? "\n" : $buf[strlen($buf) - 1];
                    $next = $e + 2 < $n ? $src[$e + 2] : "\n";
                    if (!ctype_space($prev) && !ctype_space($next)) {
                        $buf .= ' ';
                    }
                    $i = $e + 2;
                    continue;
                }
                $buf .= '/';
                $i++;
                continue;
            }
            if ($c === "'" || $c === '"') {
                $k = $i + 1;
                while ($k < $n) {
                    $k += strcspn($src, $c . "\\\n", $k);
                    if ($k >= $n || $src[$k] === "\n") {
                        return null;          // a string that does not close on its line
                    }
                    if ($src[$k] === '\\') {
                        if ($k + 1 < $n && $src[$k + 1] === "\n") {
                            return null;      // a continued string: leave the file alone
                        }
                        $k += 2;
                        continue;
                    }
                    $k++;
                    break;
                }
                $buf .= substr($src, $i, $k - $i);
                $i = $k;
                continue;
            }
            /* u / U: url( … ) without quotes is copied whole (a data: URI may hold quotes and //) */
            if (strncasecmp(substr($src, $i, 4), 'url(', 4) === 0) {
                $k = $i + 4;
                $k += strspn($src, " \t", $k);
                if ($k < $n && $src[$k] !== '"' && $src[$k] !== "'") {
                    $e = strpos($src, ')', $k);
                    if ($e === false) {
                        return null;
                    }
                    $buf .= substr($src, $i, $e + 1 - $i);
                    $i = $e + 1;
                    continue;
                }
                $buf .= substr($src, $i, $k - $i);   // url( then a quoted string: the string branch takes it
                $i = $k;
                continue;
            }
            $buf .= $c;
            $i++;
        }
        $lines = [];
        foreach (explode("\n", $buf) as $ln) {
            $ln = trim($ln, " \t");
            if ($ln !== '') {
                $lines[] = $ln;
            }
        }
        return implode("\n", $lines) . "\n";
    }
}
