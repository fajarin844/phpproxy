<?php

declare(strict_types=1);

/**
 * Dashboard status HTTP untuk PHPProxy.
 *
 *  - GET /            : halaman HTML (auto-refresh 5 detik)
 *  - GET /status      : JSON
 *  - GET /health      : {"ok":true}
 *  - GET /ca.pem      : unduh sertifikat root CA (untuk MITM)
 *  - GET /metrics     : format Prometheus
 *
 * Token opsional: bila ~status_token~ diisi (env PHPPROXY_STATUS_TOKEN
 * atau --status-token), permintaan wajib menyertakan
 * ?token=... atau header X-Proxy-Token.
 */
final class StatusSession extends Session
{
    public function handle(): void
    {
        try {
            $this->serve();
        } catch (Throwable $e) {
            $this->logDebug('Status: ' . $e->getMessage());
        } finally {
            $this->close();
        }
    }

    private function serve(): void
    {
        $request = $this->readRequest();
        if ($request === null) {
            return;
        }

        [$method, $path, $query, $headers] = $request;

        if ($method !== 'GET' && $method !== 'HEAD') {
            $this->respond(405, 'text/plain; charset=utf-8', 'Method Not Allowed', [
                ['Allow', 'GET, HEAD'],
            ], $method === 'HEAD');

            return;
        }

        $token = getenv('PHPPROXY_STATUS_TOKEN') ?: '';
        if ($token !== '' && !$this->isAuthorized($token, $query, $headers)) {
            $this->respond(401, 'text/plain; charset=utf-8', 'Unauthorized', [], $method === 'HEAD');

            return;
        }

        switch ($path) {
            case '/':
            case '/index.html':
                $this->respond(200, 'text/html; charset=utf-8', $this->html(), [], $method === 'HEAD');
                break;

            case '/status':
            case '/api/status':
                $this->respond(200, 'application/json', $this->json(), [], $method === 'HEAD');
                break;

            case '/health':
                $this->respond(200, 'application/json', '{"ok":true}', [], $method === 'HEAD');
                break;

            case '/metrics':
                $this->respond(200, 'text/plain; version=0.0.4', $this->prometheus(), [], $method === 'HEAD');
                break;

            case '/diag':
                $this->respond(200, 'application/json', $this->diag(), [], $method === 'HEAD');
                break;

            case '/ca.pem':
                $ca = $this->server->ca();
                if ($ca === null || !$ca->exists()) {
                    $this->respond(404, 'text/plain', 'CA belum dibuat (jalankan dengan --mitm)', [], $method === 'HEAD');
                    break;
                }
                $this->respond(
                    200,
                    'application/x-pem-file',
                    $ca->caPem(),
                    [['Content-Disposition', 'attachment; filename="phpproxy-ca.pem"']],
                    $method === 'HEAD'
                );
                break;

            case '/favicon.ico':
                $this->respond(204, 'image/x-icon', '', [], true);
                break;

            default:
                $this->respond(404, 'text/plain; charset=utf-8', 'Not Found', [], $method === 'HEAD');
        }
    }

    /**
     * @return array{0:string,1:string,2:array<string,string>,3:array<string,string>}|null
     */
    private function readRequest(): ?array
    {
        $buffer = '';
        $deadline = microtime(true) + 10;

        while (!str_contains($buffer, "\r\n\r\n")) {
            $chunk = @fread($this->client, 4096);
            if ($chunk === false) {
                return null;
            }
            if ($chunk === '') {
                $meta = stream_get_meta_data($this->client);
                if (!empty($meta['eof'])) {
                    return null;
                }
                if (microtime(true) > $deadline) {
                    return null;
                }
                usleep(2000);
                continue;
            }
            $buffer .= $chunk;
            if (strlen($buffer) > 32768) {
                return null;
            }
        }

        $lines = explode("\r\n", substr($buffer, 0, strpos($buffer, "\r\n\r\n")));
        $requestLine = trim((string) array_shift($lines));
        $parts = preg_split('/\s+/', $requestLine) ?: [];
        $method = strtoupper($parts[0] ?? 'GET');
        $target = $parts[1] ?? '/';

        $query = [];
        if (str_contains($target, '?')) {
            [$path, $queryString] = explode('?', $target, 2);
            parse_str($queryString, $query);
        } else {
            $path = $target;
        }

        $headers = [];
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
        }

        return [$method, $path, $query, $headers];
    }

    /**
     * @param array<string,string> $query
     * @param array<string,string> $headers
     */
    private function isAuthorized(string $token, array $query, array $headers): bool
    {
        $given = $headers['x-proxy-token'] ?? ($query['token'] ?? '');
        if (is_string($given) && $given !== '' && hash_equals($token, $given)) {
            return true;
        }

        // Dukung juga Basic auth dengan username "admin".
        $auth = $headers['authorization'] ?? '';
        if (preg_match('/^Basic\s+(\S+)$/i', $auth, $m)) {
            $decoded = base64_decode($m[1], true);
            if ($decoded !== false && hash_equals('admin:' . $token, $decoded)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int,array{0:string,1:string}> $extra
     */
    private function respond(int $status, string $type, string $body, array $extra = [], bool $headOnly = false): void
    {
        $headers = [
            ['Content-Type', $type],
            ['Content-Length', (string) strlen($body)],
            ['Cache-Control', 'no-store'],
            ['Connection', 'close'],
            ['X-Powered-By', 'PHPProxy/' . Config::VERSION],
            ...$extra,
        ];

        $response = Http::build('HTTP/1.1 ' . $status . ' ' . Http::reason($status), $headers);
        if (!$headOnly) {
            $response .= $body;
        }

        $this->writeAll($this->client, $response);
    }

    public function json(): string
    {
        $config = $this->server->config;
        $metrics = $this->server->metrics->snapshot();

        $data = [
            'name' => 'PHPProxy',
            'version' => Config::VERSION,
            'php' => PHP_VERSION,
            'pid' => getmypid(),
            'startedAt' => date(DATE_ATOM, time() - $metrics['uptimeSeconds']),
            'listeners' => [
                'http' => $config->httpPort,
                'socks5' => $config->socksPort,
                'proxy' => $config->proxyPort,
                'status' => $config->statusPort,
            ],
            'auth' => $config->requireAuth ? 'required' : ($config->authEnabled() ? 'optional' : 'off'),
            'mitm' => $config->mitm,
            'metrics' => $metrics,
        ];

        return (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Diagnostik: apakah semua yang dibutuhkan proxy benar-benar siap?
     * Berguna saat "dashboard hidup tapi proxy tidak bisa diakses".
     */
    public function diag(): string
    {
        $config = $this->server->config();
        $checks = [];
        $add = static function (string $name, bool $ok, string $detail) use (&$checks): void {
            $checks[] = ['check' => $name, 'ok' => $ok, 'detail' => $detail];
        };

        $add('PHP >= 8.0', PHP_VERSION_ID >= 80000, PHP_VERSION . ' · ' . PHP_SAPI);
        foreach (['stream_socket_server', 'stream_socket_client', 'stream_select'] as $fn) {
            $add($fn, function_exists($fn), function_exists($fn) ? 'tersedia' : 'TIDAK ADA');
        }
        $add('openssl (MITM)', extension_loaded('openssl'), extension_loaded('openssl') ? 'tersedia' : 'tidak ada');
        $add('pcntl (daemon)', function_exists('pcntl_fork'), function_exists('pcntl_fork') ? 'tersedia' : 'tidak ada — pakai "up" foreground');
        $add('Data dir writable', is_dir($config->dataDir) && is_writable($config->dataDir), $config->dataDir);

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
        $add('Port HTTP ' . $config->httpPort, $config->httpPort > 0 && $probe($config->httpPort) === 'TERBUKA', $probe($config->httpPort));
        $add('Port SOCKS5 ' . $config->socksPort, $config->socksPort > 0 && $probe($config->socksPort) === 'TERBUKA', $probe($config->socksPort));

        $ok = !in_array(false, array_column($checks, 'ok'), true);

        return (string) json_encode([
            'ok' => $ok,
            'php' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'dataDir' => $config->dataDir,
            'listen' => $config->listenHost,
            'checks' => $checks,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    public function prometheus(): string
    {
        $m = $this->server->metrics->snapshot();
        $lines = [
            '# HELP phpproxy_up Apakah PHPProxy berjalan.',
            '# TYPE phpproxy_up gauge',
            'phpproxy_up 1',
            '# HELP phpproxy_uptime_seconds Uptime proses.',
            '# TYPE phpproxy_uptime_seconds counter',
            'phpproxy_uptime_seconds ' . $m['uptimeSeconds'],
            '# HELP phpproxy_http_requests_total Total request HTTP yang diproses.',
            '# TYPE phpproxy_http_requests_total counter',
            'phpproxy_http_requests_total ' . $m['httpRequests'],
            '# HELP phpproxy_connect_tunnels_total Total tunnel CONNECT.',
            '# TYPE phpproxy_connect_tunnels_total counter',
            'phpproxy_connect_tunnels_total ' . $m['connectTunnels'],
            '# HELP phpproxy_socks_total Total koneksi SOCKS5.',
            '# TYPE phpproxy_socks_total counter',
            'phpproxy_socks_total ' . $m['socksConnections'],
            '# HELP phpproxy_bytes_from_clients_total Byte dari klien.',
            '# TYPE phpproxy_bytes_from_clients_total counter',
            'phpproxy_bytes_from_clients_total ' . $m['bytesFromClients'],
            '# HELP phpproxy_bytes_to_clients_total Byte ke klien.',
            '# TYPE phpproxy_bytes_to_clients_total counter',
            'phpproxy_bytes_to_clients_total ' . $m['bytesToClients'],
            '# HELP phpproxy_errors_total Total error.',
            '# TYPE phpproxy_errors_total counter',
            'phpproxy_errors_total ' . $m['errors'],
            '# HELP phpproxy_active_connections Koneksi aktif.',
            '# TYPE phpproxy_active_connections gauge',
            'phpproxy_active_connections ' . $m['connections']['active'],
            '# HELP phpproxy_memory_bytes Memori yang dipakai.',
            '# TYPE phpproxy_memory_bytes gauge',
            'phpproxy_memory_bytes ' . $m['memoryBytes'],
        ];

        foreach ($m['methods'] as $method => $count) {
            $lines[] = sprintf('phpproxy_requests_by_method{method="%s"} %d', $method, $count);
        }

        return implode("\n", $lines) . "\n";
    }

    public function html(): string
    {
        return $this->htmlBody();
    }

    private function htmlBody(): string
    {
        $config = $this->server->config;
        $m = $this->server->metrics->snapshot();
        $e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        $hostRows = '';
        if ($m['topHosts']) {
            foreach ($m['topHosts'] as $host => $count) {
                $hostRows .= '<tr><td><code>' . $e($host) . '</code></td><td>' . $e($count) . '</td></tr>';
            }
        } else {
            $hostRows = '<tr><td colspan="2" class="muted">Belum ada trafik.</td></tr>';
        }

        $methodRows = '';
        foreach ($m['methods'] as $method => $count) {
            $methodRows .= '<span class="chip">' . $e($method) . ' <b>' . $e($count) . '</b></span>';
        }
        if ($methodRows === '') {
            $methodRows = '<span class="muted">Belum ada request.</span>';
        }

        $mitmBadge = $config->mitm
            ? '<span class="badge on">AKTIF</span>'
            : '<span class="badge off">NONAKTIF</span>';
        $authBadge = $config->authEnabled()
            ? '<span class="badge on">' . ($config->requireAuth ? 'WAJIB' : 'OPSIONAL') . '</span>'
            : '<span class="badge off">TERBUKA</span>';

        return '<!doctype html><html lang="id"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta http-equiv="refresh" content="5">'
            . '<title>PHPProxy ' . Config::VERSION . '</title>'
            . '<style>
:root{--bg:#0b1020;--card:#141b31;--line:#26304d;--text:#e6e9f2;--muted:#93a0bf;--accent:#22d3ee;--green:#34d399;--red:#f87171}
*{box-sizing:border-box}
body{margin:0;background:radial-gradient(1200px 600px at 20% -10%,#1b2a5e 0%,var(--bg) 55%);color:var(--text);font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;min-height:100vh}
header{display:flex;align-items:center;gap:1rem;padding:1.5rem 2rem;flex-wrap:wrap}
h1{font-size:1.4rem;margin:0;letter-spacing:-.01em}
h1 span{color:var(--accent)}
.logo{width:38px;height:38px;border-radius:10px;background:linear-gradient(135deg,var(--accent),#6366f1);display:grid;place-items:center;font-weight:800;color:#04121a}
main{padding:0 2rem 3rem;display:grid;gap:1.2rem;max-width:1200px;margin:0 auto}
.grid{display:grid;gap:1rem;grid-template-columns:repeat(auto-fit,minmax(210px,1fr))}
.card{background:linear-gradient(180deg,rgba(255,255,255,.04),rgba(255,255,255,.01));border:1px solid var(--line);border-radius:14px;padding:1rem 1.2rem}
.card h3{margin:0 0 .4rem;font-size:.78rem;letter-spacing:.08em;text-transform:uppercase;color:var(--muted);font-weight:600}
.card .big{font-size:1.7rem;font-weight:700;letter-spacing:-.02em}
.card .sub{color:var(--muted);font-size:.85rem;margin-top:.2rem}
table{width:100%;border-collapse:collapse}
td,th{padding:.45rem .2rem;border-bottom:1px solid var(--line);text-align:left;font-size:.92rem}
th{color:var(--muted);font-weight:600;font-size:.78rem;letter-spacing:.06em;text-transform:uppercase}
code{background:#0a0f1f;border:1px solid var(--line);border-radius:6px;padding:.1rem .35rem;font-size:.85em}
.chip{display:inline-block;background:#0a0f1f;border:1px solid var(--line);border-radius:999px;padding:.25rem .7rem;margin:.2rem .3rem .2rem 0;font-size:.85rem}
.chip b{color:var(--accent)}
.badge{display:inline-block;border-radius:999px;padding:.18rem .6rem;font-size:.72rem;font-weight:700;letter-spacing:.06em}
.badge.on{background:rgba(52,211,153,.15);color:var(--green);border:1px solid rgba(52,211,153,.4)}
.badge.off{background:rgba(248,113,113,.12);color:var(--red);border:1px solid rgba(248,113,113,.35)}
.muted{color:var(--muted)}
footer{color:var(--muted);text-align:center;padding:1rem;font-size:.82rem}
a{color:var(--accent);text-decoration:none}
.row{display:flex;gap:1rem;flex-wrap:wrap;align-items:baseline}
.kv{display:flex;justify-content:space-between;gap:1rem;padding:.35rem 0;border-bottom:1px dashed var(--line)}
.kv:last-child{border-bottom:0}
</style></head><body>'
            . '<header><div class="logo">P</div><h1>PHP<span>Proxy</span> <small class="muted">v' . Config::VERSION . '</small></h1>'
            . '<div class="row"><span class="badge on">ONLINE</span> MITM ' . $mitmBadge . ' Auth ' . $authBadge . '</div></header>'
            . '<main>'
            . '<section class="grid">'
            . self::statCard('Uptime', $e($m['uptime']), 'PID ' . $e(getmypid()) . ' · PHP ' . $e(PHP_VERSION))
            . self::statCard('Request HTTP', number_format((float) $m['httpRequests']), number_format((float) $m['requestsPerSecond'], 2) . ' req/detik')
            . self::statCard('CONNECT', number_format((float) $m['connectTunnels']), 'Tunnel HTTPS/WebSocket')
            . self::statCard('SOCKS5', number_format((float) $m['socksConnections']), 'Koneksi SOCKS5')
            . self::statCard('Transfer', Metrics::humanBytes($m['bytesFromClients']) . ' naik', Metrics::humanBytes($m['bytesToClients']) . ' turun ke klien')
            . self::statCard('Memori', Metrics::humanBytes($m['memoryBytes']), 'puncak ' . Metrics::humanBytes($m['memoryPeakBytes']))
            . '</section>'
            . '<section class="grid" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr))">'
            . '<div class="card"><h3>Listener</h3>'
            . '<div class="kv"><span>Proxy HTTP</span><code>' . $e($config->listenHost) . ':' . $e($config->httpPort) . '</code></div>'
            . '<div class="kv"><span>SOCKS5</span><code>' . ($config->socksPort > 0 ? $e($config->listenHost) . ':' . $e($config->socksPort) : 'nonaktif') . '</code></div>'
            . '<div class="kv"><span>Proxy HTTP kedua</span><code>' . ($config->proxyPort > 0 ? $e($config->listenHost) . ':' . $e($config->proxyPort) : 'nonaktif') . '</code></div>'
            . '<div class="kv"><span>Dashboard</span><code>' . $e($config->listenHost) . ':' . $e($config->statusPort) . '</code></div>'
            . '<div class="kv"><span>Autentikasi</span><span>' . $e($config->authEnabled() ? ($config->username . ':••••') : 'tanpa auth') . '</span></div>'
            . '<div class="kv"><span>Upstream</span><span>' . $e($config->upstream !== '' ? $config->upstream : 'langsung') . '</span></div>'
            . '</div>'
            . '<div class="card"><h3>Host teratas</h3><table><thead><tr><th>Host</th><th>Hit</th></tr></thead><tbody>'
            . $hostRows . '</tbody></table></div>'
            . '</section>'
            . '<section class="card"><h3>Metode</h3>' . $methodRows . '</section>'
            . '<section class="card"><h3>Endpoint</h3>'
            . '<div class="kv"><span>JSON status</span><a href="/status">/status</a></div>'
            . '<div class="kv"><span>Health check</span><a href="/health">/health</a></div>'
            . '<div class="kv"><span>Metrik Prometheus</span><a href="/metrics">/metrics</a></div>'
            . '<div class="kv"><span>Diagnostik</span><a href="/diag">/diag</a></div>'
            . '<div class="kv"><span>Sertifikat CA (MITM)</span><a href="/ca.pem">/ca.pem</a></div>'
            . '</section>'
            . '</main><footer>PHPProxy · proxy HTTP + SOCKS5 dalam PHP murni · halaman diperbarui otomatis tiap 5 detik</footer>'
            . '</body></html>';
    }

    private static function statCard(string $label, string $value, string $sub): string
    {
        return '<div class="card"><h3>' . $label . '</h3><div class="big">' . $value . '</div>'
            . '<div class="sub">' . $sub . '</div></div>';
    }
}
