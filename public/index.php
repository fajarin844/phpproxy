<?php

declare(strict_types=1);

/**
 * PHPProxy — halaman dashboard & API berbasis web (FPM/Apache/Nginx/
 * Pterodactyl "PHP website" egg).
 *
 * Endpoint:
 *   /            dashboard HTML
 *   /status      JSON status proses/statistik
 *   /health      {"ok":true}
 *   /metrics     metrik Prometheus
 *   /ca.pem      unduh sertifikat root CA (MITM)
 *   /run         PEMICU PROXY (mode panel / background) — hanya via POST
 *   /stop        hentikan proxy yang dijalankan lewat /run
 *
 * Keamanan: /run otomatis menolak bila ~PHPPROXY_PANEL_TOKEN~ diisi tapi
 * token tidak cocok (header X-Proxy-Token, ?token=, atau Basic admin:<token>).
 */

if (PHP_VERSION_ID < 80000) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "PHPProxy membutuhkan PHP 8.0+ (versi ini: " . PHP_VERSION . ").\n";
    exit;
}

$base = dirname(__DIR__);

require_once $base . '/src/ProtocolException.php';
require_once $base . '/src/Metrics.php';
require_once $base . '/src/Paths.php';
require_once $base . '/src/Logger.php';
require_once $base . '/src/Http.php';
require_once $base . '/src/BodyFramer.php';
require_once $base . '/src/HttpStreamParser.php';
require_once $base . '/src/Config.php';
require_once $base . '/src/CertificateAuthority.php';
require_once $base . '/src/Session.php';
require_once $base . '/src/HttpProxySession.php';
require_once $base . '/src/Socks5Session.php';
require_once $base . '/src/StatusSession.php';
require_once $base . '/src/ProxyServer.php';
require_once $base . '/src/Cli.php';

// Dijalankan sebagai CLI (mis. startup command egg "PHP website" memanggil
// `php public/index.php`)? Jangan dump HTML ke konsol panel — beri petunjuk.
if (PHP_SAPI === 'cli') {
    $port = getenv('SERVER_PORT') ?: (getenv('PHPPROXY_WEB_PORT') ?: '8081');
    fwrite(STDOUT, "PHPProxy " . Config::VERSION . " — entry point web, dijalankan lewat CLI.\n");
    fwrite(STDOUT, "Panel tidak akan menampilkan halaman apa pun dari cara ini.\n\n");
    fwrite(STDOUT, "Supaya benar, pakai salah satu:\n");
    fwrite(STDOUT, "  MODE=web   /bin/sh start.sh   # dashboard saja (port \$SERVER_PORT)\n");
    fwrite(STDOUT, "  MODE=proxy /bin/sh start.sh   # proxy HTTP + SOCKS5 (tanpa dashboard)\n");
    fwrite(STDOUT, "  MODE=panel /bin/sh start.sh   # proxy + dashboard (dashboard di \$PHPPROXY_WEB_PORT)\n\n");
    fwrite(STDOUT, "Atau langsung: php -S 0.0.0.0:" . $port . " -t public\n");
    exit(0);
}


/**
 * Kumpulkan status dari proses proxy yang sedang berjalan (state.json
 * ditulis PHPProxy saat start, bisa juga dari proses terpisah).
 *
 * @return array{running:bool,pid:int,state:array<string,mixed>,metrics:array<string,mixed>|null}
 */
function phpproxy_panel_status(Config $config): array
{
    $dataDir = rtrim($config->dataDir, '/');
    $stateFile = $dataDir . '/state.json';
    $pidFile = $dataDir . '/phpproxy.pid';

    $state = [];
    if (is_file($stateFile)) {
        $decoded = json_decode((string) @file_get_contents($stateFile), true);
        if (is_array($decoded)) {
            $state = $decoded;
        }
    }

    $pid = is_file($pidFile) ? (int) trim((string) @file_get_contents($pidFile)) : (int) ($state['pid'] ?? 0);
    $running = false;
    if ($pid > 0) {
        if (function_exists('posix_kill')) {
            $running = @posix_kill($pid, 0);
        } elseif (PHP_OS_FAMILY === 'Windows') {
            $out = @shell_exec('tasklist /FI "PID eq ' . $pid . '" 2>NUL');
            $running = is_string($out) && str_contains($out, (string) $pid);
        } else {
            $running = is_dir('/proc/' . $pid);
        }
    }

    return ['running' => $running, 'pid' => $pid, 'state' => $state, 'metrics' => null];
}

$config = Config::load();
$paths = Paths::fromBase($config->dataDir);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = '/' . trim($path, '/');

$token = getenv('PHPPROXY_PANEL_TOKEN') ?: '';

$send = static function (int $status, string $type, string $body, array $extra = []): void {
    http_response_code($status);
    header('Content-Type: ' . $type);
    header('Cache-Control: no-store');
    header('X-Powered-By: PHPProxy/' . Config::VERSION);
    foreach ($extra as $header) {
        header($header);
    }
    echo $body;
};

if ($path === '/favicon.ico') {
    http_response_code(204);
    exit;
}

$status = phpproxy_panel_status($config);

switch ($path) {
    case '/health':
        $send(200, 'application/json', json_encode([
            'ok' => true,
            'proxyRunning' => $status['running'],
            'pid' => $status['pid'],
        ]) ?: '{"ok":true}');
        break;

    case '/ca.pem':
        $ca = new CertificateAuthority($paths->caDir(), $paths->cache() . '/certs', new Logger(Logger::OFF, false));
        if (!$ca->exists()) {
            $send(404, 'text/plain; charset=utf-8', 'CA belum dibuat. Jalankan proxy dengan --mitm.');
            break;
        }
        $send(200, 'application/x-pem-file', $ca->caPem(), ['Content-Disposition: attachment; filename="phpproxy-ca.pem"']);
        break;

    case '/run':
        // Pemicu proxy di mode panel (FPM/Apache tidak punya terminal).
        // Wajib POST + token agar tidak bisa dipicu dari browser orang lain.
        if (($token === '' && (getenv('PHPPROXY_ALLOW_REMOTE_RUN') ?: '') !== '1')
            || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST'
        ) {
            $send(403, 'application/json', json_encode([
                'ok' => false,
                'error' => 'Aktifkan PHPPROXY_PANEL_TOKEN, lalu kirim header X-Proxy-Token via POST.',
            ], JSON_PRETTY_PRINT) ?: '{}');
            break;
        }
        if ($token !== '' && !hash_equals($token, (string) ($_SERVER['HTTP_X_PROXY_TOKEN'] ?? ''))) {
            $send(403, 'application/json', '{"ok":false,"error":"Token panel tidak valid."}');
            break;
        }

        $cli = $base . '/bin/proxy.php';
        $logFile = $paths->logs() . '/phpproxy.log';
        $args = ['--no-banner', '--log-file', $logFile, '--data-dir', $config->dataDir];
        foreach ([
            'port' => 'PHPPROXY_PORT',
            'socks-port' => 'PHPPROXY_SOCKS_PORT',
            'status-port' => 'PHPPROXY_STATUS_PORT',
        ] as $flag => $envName) {
            $value = getenv($envName);
            if (is_string($value) && $value !== '') {
                $args[] = '--' . $flag;
                $args[] = $value;
            }
        }

        $binary = (string) (getenv('PHPPROXY_PHP_BINARY') ?: '');
        if ($binary === '') {
            // Di FPM, PHP_BINARY menunjuk ke php-fpm; utamakan php CLI di PHP_BINDIR.
            $cliCandidate = PHP_BINDIR . '/php';
            $binary = is_file($cliCandidate) && is_executable($cliCandidate) ? $cliCandidate : PHP_BINARY;
            if (PHP_SAPI === 'fpm-fcgi' && !preg_match('/(^|\/)php$/', $binary)) {
                $binary = 'php';
            }
        }
        $command = escapeshellarg($binary) . ' ' . escapeshellarg($cli) . ' start '
            . implode(' ', array_map('escapeshellarg', $args))
            . ' </dev/null >' . escapeshellarg($logFile) . ' 2>&1 &';

        @exec($command, $output, $code);
        usleep(600000);

        $after = phpproxy_panel_status($config);
        $send($after['running'] ? 200 : 500, 'application/json', json_encode([
            'started' => $after['running'],
            'pid' => $after['pid'],
            'exitCode' => $code,
            'logFile' => $logFile,
            'output' => array_slice($output, -5),
            'logTail' => is_file($logFile) ? array_slice(file($logFile) ?: [], -8) : [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        break;

    case '/stop':
        if (($token === '' && (getenv('PHPPROXY_ALLOW_REMOTE_RUN') ?: '') !== '1')
            || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST'
        ) {
            $send(403, 'application/json', '{"ok":false,"error":"Butuh POST + X-Proxy-Token"}');
            break;
        }
        if ($token !== '' && !hash_equals($token, (string) ($_SERVER['HTTP_X_PROXY_TOKEN'] ?? ''))) {
            $send(403, 'application/json', '{"ok":false,"error":"Token panel tidak valid."}');
            break;
        }

        $pid = $status['pid'];
        $stopped = false;
        if ($pid > 0) {
            if (function_exists('posix_kill')) {
                $stopped = @posix_kill($pid, 15);
                // Tunggu sampai benar-benar mati (maks 2 dtk) agar state.json akurat.
                $deadline = microtime(true) + 2.0;
                while (microtime(true) < $deadline && @posix_kill($pid, 0)) {
                    usleep(100000);
                }
            } else {
                $ignore = [];
                $killCode = 1;
                @exec('kill ' . (int) $pid . ' 2>/dev/null', $ignore, $killCode);
                $stopped = $killCode === 0;
            }
        }
        @unlink($paths->base() . '/phpproxy.pid');
        @unlink($paths->base() . '/state.json');
        $send(200, 'application/json', json_encode(['stopped' => $stopped, 'pid' => $pid]) ?: '{}');
        break;

    case '/diag':
        // Diagnostik: kenapa proxy tidak mau jalan di container ini?
        $checks = [];
        $add = static function (string $name, bool $ok, string $detail) use (&$checks): void {
            $checks[] = ['check' => $name, 'ok' => $ok, 'detail' => $detail];
        };

        $add('PHP >= 8.0', PHP_VERSION_ID >= 80000, PHP_VERSION . ' · ' . PHP_SAPI);
        foreach (['stream_socket_server', 'stream_socket_client', 'stream_select'] as $fn) {
            $add($fn, function_exists($fn), function_exists($fn) ? 'tersedia' : 'TIDAK ADA — proxy tidak bisa jalan');
        }
        $add('openssl (MITM)', extension_loaded('openssl'), extension_loaded('openssl') ? 'tersedia' : 'tidak ada (MITM nonaktif)');
        $add('pcntl (daemon)', function_exists('pcntl_fork'), function_exists('pcntl_fork') ? 'tersedia' : 'tidak ada — mode start tidak bisa daemon');
        $add('posix (sinyal)', function_exists('posix_kill'), function_exists('posix_kill') ? 'tersedia' : 'tidak ada — stop lewat PID terbatas');

        // Binary PHP untuk menjalankan proxy dari /run.
        $binary = (string) (getenv('PHPPROXY_PHP_BINARY') ?: '');
        if ($binary === '') {
            $candidate = PHP_BINDIR . '/php';
            $binary = is_file($candidate) && is_executable($candidate) ? $candidate : PHP_BINARY;
        }
        $isRealPhp = preg_match('/(^|\/)php[0-9.]*$/', basename($binary)) === 1;
        $add('Binary PHP (/run)', $isRealPhp,
            $binary . ($isRealPhp ? '' : ' ← bukan CLI php; set PHPPROXY_PHP_BINARY'));

        $dataDir = rtrim($config->dataDir, '/');
        $add('Data dir writable', is_dir($dataDir) ? is_writable($dataDir) : is_writable(dirname($dataDir) ?: '/'),
            $dataDir);

        // Apakah port proxy benar-benar mendengarkan (dari dalam container)?
        $probe = static function (int $port): string {
            if ($port <= 0) {
                return 'nonaktif';
            }
            $errno = 0;
            $errstr = '';
            $conn = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1.0);
            if ($conn === false) {
                return 'TERTUTUP (' . ($errstr !== '' ? $errstr : 'connection refused') . ')';
            }
            fclose($conn);
            return 'TERBUKA';
        };
        // Port efektif: state.json (proses berjalan) lebih akurat daripada env dashboard.
        $state = $status['state'] ?? [];
        $httpPort = (int) ($state['httpPort'] ?? $config->httpPort);
        $socksPort = (int) ($state['socksPort'] ?? $config->socksPort);
        $add('Port HTTP ' . $httpPort, $httpPort > 0 && $probe($httpPort) === 'TERBUKA', $probe($httpPort));
        $add('Port SOCKS5 ' . $socksPort, $socksPort > 0 && $probe($socksPort) === 'TERBUKA', $probe($socksPort));

        // Port hanya relevan bila proxy sedang berjalan.
        $ok = !in_array(false, array_column(array_filter($checks, static fn (array $c): bool =>
            !str_starts_with($c['check'], 'Port ')), 'ok'), true)
            && (!$status['running'] || !in_array(false, array_column(array_filter($checks, static fn (array $c): bool =>
                str_starts_with($c['check'], 'Port ')), 'ok'), true));

        $send(200, 'application/json', json_encode([
            'ok' => $ok,
            'running' => $status['running'],
            'pid' => $status['pid'],
            'php' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'dataDir' => $config->dataDir,
            'checks' => $checks,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        break;

    case '/metrics':
        $prefix = 'phpproxy_';
        $lines = [
            '# HELP phpproxy_up Apakah proses proxy berjalan.',
            '# TYPE phpproxy_up gauge',
            'phpproxy_up ' . ($status['running'] ? '1' : '0'),
        ];
        $state = $status['state'] ?? [];
        $send(200, 'text/plain; version=0.0.4', implode("\n", $lines) . "\n");
        break;

    case '/status':
        $state = $status['state'];
        $send(200, 'application/json', json_encode([
            'name' => 'PHPProxy',
            'version' => Config::VERSION,
            'php' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'running' => $status['running'],
            'pid' => $status['pid'],
            'dataDir' => $config->dataDir,
            'listeners' => [
                'http' => (int) ($state['httpPort'] ?? $config->httpPort),
                'socks5' => (int) ($state['socksPort'] ?? $config->socksPort),
                'proxy' => (int) ($state['proxyPort'] ?? $config->proxyPort),
                'status' => (int) ($state['statusPort'] ?? $config->statusPort),
            ],
            'startedAt' => $state['startedAt'] ?? null,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        break;

    case '/':
    default:
        $e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $running = $status['running'];
        $badge = $running
            ? '<span class="badge on">PROXY BERJALAN</span>'
            : '<span class="badge off">PROXY BELUM JALAN</span>';
        $state = $status['state'];
        $ports = [
            'Proxy HTTP' => (int) ($state['httpPort'] ?? $config->httpPort),
            'SOCKS5' => (int) ($state['socksPort'] ?? $config->socksPort),
            'Dashboard' => (int) ($state['statusPort'] ?? $config->statusPort),
        ];
        $portRows = '';
        foreach ($ports as $label => $port) {
            $portRows .= '<div class="kv"><span>' . $e($label) . '</span><code>'
                . $e($config->listenHost) . ':' . $e($port) . '</code></div>';
        }

        $body = '<!doctype html><html lang="id"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta http-equiv="refresh" content="10">'
            . '<title>PHPProxy ' . Config::VERSION . '</title><style>'
            . ':root{--bg:#0b1020;--card:#141b31;--line:#26304d;--text:#e6e9f2;--muted:#93a0bf;--accent:#22d3ee;--green:#34d399;--red:#f87171}'
            . '*{box-sizing:border-box}body{margin:0;background:radial-gradient(1200px 600px at 20% -10%,#1b2a5e 0%,var(--bg) 55%);color:var(--text);font:15px/1.6 system-ui,-apple-system,sans-serif;min-height:100vh}'
            . 'header{display:flex;align-items:center;gap:1rem;padding:1.6rem 2rem;flex-wrap:wrap}'
            . '.logo{width:40px;height:40px;border-radius:11px;background:linear-gradient(135deg,var(--accent),#6366f1);display:grid;place-items:center;font-weight:800;color:#04121a}'
            . 'h1{font-size:1.3rem;margin:0}h1 span{color:var(--accent)}'
            . 'main{padding:0 2rem 3rem;max-width:980px;margin:0 auto;display:grid;gap:1rem}'
            . '.card{background:linear-gradient(180deg,rgba(255,255,255,.04),rgba(255,255,255,.01));border:1px solid var(--line);border-radius:14px;padding:1.1rem 1.3rem}'
            . '.card h3{margin:0 0 .6rem;font-size:.78rem;letter-spacing:.08em;text-transform:uppercase;color:var(--muted)}'
            . '.kv{display:flex;justify-content:space-between;gap:1rem;padding:.35rem 0;border-bottom:1px dashed var(--line)}.kv:last-child{border-bottom:0}'
            . 'code{background:#0a0f1f;border:1px solid var(--line);border-radius:6px;padding:.12rem .4rem;font-size:.86em}'
            . '.badge{display:inline-block;border-radius:999px;padding:.2rem .65rem;font-size:.72rem;font-weight:700;letter-spacing:.06em}'
            . '.badge.on{background:rgba(52,211,153,.15);color:var(--green);border:1px solid rgba(52,211,153,.4)}'
            . '.badge.off{background:rgba(248,113,113,.12);color:var(--red);border:1px solid rgba(248,113,113,.35)}'
            . 'a{color:var(--accent);text-decoration:none}.muted{color:var(--muted)}footer{text-align:center;color:var(--muted);font-size:.82rem;padding:1rem}'
            . 'ol{padding-left:1.2rem}li{margin:.45rem 0}'
            . '</style></head><body>'
            . '<header><div class="logo">P</div><h1>PHP<span>Proxy</span> <small class="muted">v' . Config::VERSION . '</small></h1>'
            . '<div>' . $badge . '</div></header><main>'
            . '<section class="card"><h3>Status</h3>'
            . '<div class="kv"><span>Proses</span><span>' . ($running ? 'berjalan (PID ' . $e($status['pid']) . ')' : 'belum berjalan') . '</span></div>'
            . '<div class="kv"><span>Direktori data</span><code>' . $e($config->dataDir) . '</code></div>'
            . '<div class="kv"><span>PHP</span><span>' . $e(PHP_VERSION) . ' · ' . $e(PHP_SAPI) . '</span></div>'
            . $portRows
            . '</section>'
            . '<section class="card"><h3>Kontrol cepat</h3>'
            . '<p class="muted">Tombol ini memanggil <code>POST /run</code> dan <code>POST /stop</code>. '
            . ($token !== '' ? 'Token panel terdeteksi di server.' : 'Set <code>PHPPROXY_PANEL_TOKEN</code> agar tombol aktif.') . '</p>'
            . '<p><input id="tok" type="password" placeholder="X-Proxy-Token" style="background:#0a0f1f;color:var(--text);border:1px solid var(--line);border-radius:8px;padding:.45rem .6rem"> '
            . '<button onclick="pp(\'run\')" style="background:var(--green);color:#04121a;border:0;border-radius:8px;padding:.5rem .9rem;font-weight:700;cursor:pointer">Nyalakan proxy</button> '
            . '<button onclick="pp(\'stop\')" style="background:var(--red);color:#2b0a0a;border:0;border-radius:8px;padding:.5rem .9rem;font-weight:700;cursor:pointer">Matikan</button></p>'
            . '<pre id="out" class="muted" style="white-space:pre-wrap;word-break:break-word;margin:0"></pre>'
            . '<script>async function pp(a){const t=document.getElementById(\'tok\').value.trim();'
            . 'const r=await fetch(a,{method:\'POST\',headers:{\'X-Proxy-Token\':t}});'
            . 'const j=await r.json().catch(()=>({status:r.status}));'
            . 'document.getElementById(\'out\').textContent=JSON.stringify(j,null,2);'
            . 'setTimeout(()=>location.reload(),1500);}</script></section>'
            . '<section class="card"><h3>Cara menjalankan proxy di Pterodactyl</h3><ol>'
            . '<li>Buat egg yang mengeksekusi <code>start.sh</code> (sudah disertakan), lalu isi <b>Startup Command</b>:<br><code>if [ -f /home/container/start.sh ]; then /bin/sh /home/container/start.sh; else /usr/local/bin/php /home/container/public/index.php; fi</code></li>'
            . '<li><b>Mode proxy</b> (HTTP + SOCKS5) memakai port yang diizinkan panel. Tambahkan port <code>8080</code> dan <code>1080</code> di Allocation, lalu set <code>MODE=proxy</code> (default).</li>'
            . '<li><b>Mode dashboard</b> (PHP website): set <code>MODE=web</code> — proxy tidak berjalan otomatis.</li>'
            . '<li><b>Mode keduanya</b>: <code>MODE=panel</code> — proxy di latar belakang + dashboard <code>php -S</code>.</li>'
            . '</ol><p class="muted">Halaman ini tidak bisa menerima koneksi proxy dari browser; jalankan lewat <code>start.sh</code>.</p></section>'
            . '<section class="card"><h3>Endpoint</h3>'
            . '<div class="kv"><span>JSON status</span><a href="status">/status</a></div>'
            . '<div class="kv"><span>Health</span><a href="health">/health</a></div>'
            . '<div class="kv"><span>Metrik</span><a href="metrics">/metrics</a></div>'
            . '<div class="kv"><span>Diagnostik</span><a href="diag">/diag</a></div>'
            . '<div class="kv"><span>Relay HTTP</span><code>/fetch.php?url=…</code> <span class="muted">(butuh RELAY_TOKEN)</span></div>'
            . '<div class="kv"><span>Sertifikat CA</span><a href="ca.pem">/ca.pem</a></div>'
            . '</section></main><footer>PHPProxy · proxy HTTP + SOCKS5 dalam PHP murni</footer>'
            . '</body></html>';

        $send(200, 'text/html; charset=utf-8', $body);
}
