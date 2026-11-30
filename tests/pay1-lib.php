<?php
/**
 * =====================================================================
 *  pay1-lib.php — helpers for the pay1 suites (not a suite itself).
 *
 *  Pay1Srv: a real `php -S` server rooted at a tree (this checkout, or
 *  another one for the switch-off comparison), its own session folder
 *  (the suites write the session a browser would carry: own PNRs, a
 *  signed-in customer, a staff session, the CSRF token) and curl
 *  requests with any Host (www.shreehariglobal.in / shreehariglobal.network)
 *  and any client IP (X-Pay1-IP, read by the router only). Real HTTP is
 *  needed here: Location headers, 303 / 429 / 204 codes and multipart
 *  uploads (is_uploaded_file) do not exist in a CLI child.
 * =====================================================================
 */
declare(strict_types=1);

final class Pay1Srv
{
    public string $root;
    public int $port = 0;
    public string $sessDir;
    private string $tmp;
    /** @var resource|null */
    private $proc = null;
    private int $ipN = 0;

    private function __construct(string $root)
    {
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
        $this->tmp  = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/pay1srv-' . bin2hex(random_bytes(5));
        $this->sessDir = $this->tmp . '/sess';
    }

    public static function start(string $root): ?self
    {
        $s = new self($root);
        if (!@mkdir($s->sessDir, 0777, true) && !is_dir($s->sessDir)) {
            return null;
        }
        $router = $s->tmp . '/router.php';
        file_put_contents($router, "<?php\n/* pay1 test router: the client IP from X-Pay1-IP, then the script itself */\n"
            . '$root = ' . var_export($s->root, true) . ";\n"
            . '$ip = (string) ($_SERVER[\'HTTP_X_PAY1_IP\'] ?? \'\');' . "\n"
            . 'if ($ip !== \'\' && filter_var($ip, FILTER_VALIDATE_IP) !== false) { $_SERVER[\'REMOTE_ADDR\'] = $ip; }' . "\n"
            . '$path = (string) parse_url((string) $_SERVER[\'REQUEST_URI\'], PHP_URL_PATH);' . "\n"
            . 'if ($path === \'/\' || $path === \'\') { $path = \'/index.php\'; }' . "\n"
            . '$file = realpath($root . $path);' . "\n"
            . 'if ($file !== false && is_file($file) && str_ends_with($file, \'.php\')) {' . "\n"
            . '    $_SERVER[\'SCRIPT_NAME\'] = $path; $_SERVER[\'PHP_SELF\'] = $path; $_SERVER[\'SCRIPT_FILENAME\'] = $file;' . "\n"
            . '    chdir(dirname($file));' . "\n"
            . '    require $file;' . "\n"
            . '    return true;' . "\n"
            . "}\n"
            . "return false;\n");
        $ini  = $s->root . '/.claude/php-dev.ini';
        $args = [PHP_BINARY];
        if (is_file($ini)) {
            array_push($args, '-c', $ini);
        } elseif (($li = php_ini_loaded_file()) !== false) {
            array_push($args, '-c', $li);
        }
        if (extension_loaded('sodium')) {
            array_push($args, '-d', 'extension=sodium');
        }
        array_push($args, '-d', 'session.save_path=' . $s->sessDir, '-d', 'max_execution_time=60');
        for ($try = 0; $try < 8; $try++) {
            $port = random_int(21000, 29999);
            $probe = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
            if ($probe !== false) {
                fclose($probe);
                continue;
            }
            $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $proc = proc_open(array_merge($args, ['-S', '127.0.0.1:' . $port, '-t', $s->root, $router]),
                [0 => ['pipe', 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, $s->root);
            if (!is_resource($proc)) {
                continue;
            }
            for ($w = 0; $w < 100; $w++) {
                $c = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
                if ($c !== false) {
                    fclose($c);
                    $s->port = $port;
                    $s->proc = $proc;
                    return $s;
                }
                usleep(100000);
            }
            proc_terminate($proc);
        }
        return null;
    }

    public function stop(): void
    {
        if (is_resource($this->proc)) {
            proc_terminate($this->proc);
            @proc_close($this->proc);
        }
        $this->proc = null;
        foreach (glob($this->sessDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->sessDir);
        @unlink($this->tmp . '/router.php');
        @rmdir($this->tmp);
    }

    /** Write a session the browser carries (PHP's own "key|serialized" format); returns its id. */
    public function session(array $vars): string
    {
        $id  = bin2hex(random_bytes(16));
        $out = '';
        foreach (['_created' => time(), 'lock_token' => bin2hex(random_bytes(12))] + $vars as $k => $v) {
            $out .= $k . '|' . serialize($v);
        }
        file_put_contents($this->sessDir . '/sess_' . $id, $out);
        return $id;
    }

    /** The next unused client IP (every request its own, so no rate limit is shared by accident). */
    public function freshIp(): string
    {
        $this->ipN++;
        return '198.18.' . intdiv($this->ipN, 250) % 250 . '.' . (($this->ipN % 250) + 1);
    }

    /**
     * One HTTP request. $o: host, sid, ip, post (array -> multipart / string), headers.
     * @return array{code:int, loc:string, body:string, headers:string}
     */
    public function req(string $method, string $path, array $o = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . $this->port . $path);
        $h  = ['Host: ' . (string) ($o['host'] ?? 'www.shreehariglobal.in'), 'X-Pay1-IP: ' . (string) ($o['ip'] ?? $this->freshIp()),
            'User-Agent: Mozilla/5.0 (Linux; Android 14) pay1-test'];
        if (!empty($o['sid'])) {
            $h[] = 'Cookie: ' . SESSION_NAME . '=' . $o['sid'];
        }
        foreach ((array) ($o['headers'] ?? []) as $x) {
            $h[] = $x;
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $h, CURLOPT_CUSTOMREQUEST => $method]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $o['post'] ?? '');
        }
        $raw  = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hs   = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $head = substr($raw, 0, $hs);
        $loc  = preg_match('/^Location:\s*(.+?)\r?$/mi', $head, $m) === 1 ? trim($m[1]) : '';
        return ['code' => $code, 'loc' => $loc, 'body' => (string) substr($raw, $hs), 'headers' => $head];
    }
}
