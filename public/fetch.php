<?php

declare(strict_types=1);

/**
 * fetch.php — RELAY HTTP per-request, BUKAN proxy.
 *
 * Gunanya: di runtime situs terkelola (mis. Botkeep `php-site`) proses web
 * memegang satu-satunya port, jadi `curl -x` / SOCKS5 mustahil. File ini
 * memberi jalan keluar lewat IP hosting untuk request HTTP(S) per URL.
 *
 * Batas yang disengaja (jangan dihapus):
 *   - TIDAK ada CONNECT  -> tidak bisa dipakai `curl -x`, hanya GET/POST/PUT/DELETE.
 *   - wajib token        -> tanpa RELAY_TOKEN di environment, file ini mati (503).
 *   - wajib allowlist    -> host di luar RELAY_ALLOW ditolak (403), bukan relay terbuka.
 *   - tanpa redirect     -> 3xx dikembalikan apa adanya, tidak diikuti.
 *   - batas ukuran+waktu -> RELAY_MAX_BYTES (default 8 MiB), RELAY_TIMEOUT (default 30 s).
 *
 * Konfigurasi (environment panel, JANGAN ditulis di repo):
 *
 *   RELAY_TOKEN   rahasia acak 32+ karakter. Wajib.
 *   RELAY_ALLOW   daftar host dipisah koma. Contoh:
 *                 api.supabase.co,*.supabase.co
 *                 `*.contoh.com` cocok untuk subdomain apa pun, TIDAK untuk
 *                 `contoh.com` itu sendiri — tulis keduanya bila perlu.
 *
 * Cara pakai:
 *
 *   curl -H "X-Relay-Token: $TOKEN" \
 *        "https://DOMAIN/fetch.php?url=https://api.github.com/rate_limit"
 *
 *   # POST dengan body:
 *   curl -X POST -H "X-Relay-Token: $TOKEN" --data-binary '{"a":1}' \
 *        "https://DOMAIN/fetch.php?url=https://api.contoh.com/v1/thing"
 *
 * Token juga diterima lewat `Authorization: Bearer <token>` supaya klien yang
 * sudah memakai bearer tidak perlu menambah header lain.
 */

// ---------------------------------------------------------------------------
// Konfigurasi
// ---------------------------------------------------------------------------

/** @return list<string> */
function relay_allowlist(): array
{
    $raw = (string) (getenv('RELAY_ALLOW') ?: '');
    $out = [];
    foreach (explode(',', $raw) as $item) {
        $item = strtolower(trim($item));
        if ($item !== '') {
            $out[] = $item;
        }
    }

    return $out;
}

function relay_env_int(string $name, int $default, int $min, int $max): int
{
    $raw = getenv($name);
    if (!is_string($raw) || !preg_match('/^\d+$/', $raw)) {
        return $default;
    }
    $value = (int) $raw;

    return $value >= $min && $value <= $max ? $value : $default;
}

/** @param list<string> $allow */
function relay_host_allowed(string $host, array $allow): bool
{
    $host = strtolower(trim($host));
    if ($host === '' || $allow === []) {
        return false;
    }
    foreach ($allow as $pattern) {
        if ($pattern === $host) {
            return true;
        }
        // `*.contoh.com` -> hanya subdomain, bukan apex.
        if (str_starts_with($pattern, '*.')) {
            $suffix = substr($pattern, 1); // ".contoh.com"
            if (str_ends_with($host, $suffix) && strlen($host) > strlen($suffix)) {
                return true;
            }
        }
    }

    return false;
}

function relay_respond(int $status, string $type, string $body, array $extra = []): never
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: ' . $type);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex');
        foreach ($extra as $header) {
            header($header);
        }
    }
    echo $body;
    exit;
}

function relay_json(int $status, array $payload): never
{
    relay_respond(
        $status,
        'application/json; charset=utf-8',
        (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
    );
}

/**
 * Cek origin permintaan. Mencegah halaman lain memakai token pengunjung
 * (CSRF lewat browser) dan mencegah token bocor ke situs asing.
 *
 * @return string|null Pesan penolakan, atau null bila boleh.
 */
function relay_origin_denied(): ?string
{
    $allowed = trim((string) (getenv('RELAY_ORIGIN') ?: ''));
    if ($allowed === '') {
        return null; // tidak dikonfigurasi = tidak membatasi (API dipakai server-ke-server)
    }

    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '') {
        foreach (array_map('trim', explode(',', $allowed)) as $ok) {
            if ($ok !== '' && strcasecmp($ok, $origin) === 0) {
                return null;
            }
        }

        return 'Origin tidak diizinkan (atur RELAY_ORIGIN).';
    }

    // Tanpa Origin tapi dengan Referer: periksa host referer.
    $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    if ($referer !== '') {
        $host = strtolower((string) parse_url($referer, PHP_URL_HOST));
        foreach (array_map('trim', explode(',', $allowed)) as $ok) {
            $okHost = strtolower((string) parse_url($ok, PHP_URL_HOST) ?: $ok);
            if ($okHost !== '' && $host === $okHost) {
                return null;
            }
        }

        return 'Referer tidak diizinkan (atur RELAY_ORIGIN).';
    }

    return null; // tanpa Origin/Referer = klien non-browser, izinkan (token tetap wajib)
}

// ---------------------------------------------------------------------------
// Penjaga
// ---------------------------------------------------------------------------

$token = (string) (getenv('RELAY_TOKEN') ?: '');
if ($token === '') {
    // Tanpa token relay ini akan jadi pintu terbuka. Matikan total.
    relay_json(503, [
        'ok' => false,
        'error' => 'Relay belum dikonfigurasi: set RELAY_TOKEN di environment panel.',
    ]);
}

$given = (string) ($_SERVER['HTTP_X_RELAY_TOKEN'] ?? '');
if ($given === '') {
    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if ($auth === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $auth = (string) $value;
                break;
            }
        }
    }
    if (preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) {
        $given = trim($m[1]);
    }
}

if (!hash_equals($token, $given)) {
    relay_json(403, ['ok' => false, 'error' => 'Token relay tidak valid.']);
}

$denied = relay_origin_denied();
if ($denied !== null) {
    relay_json(403, ['ok' => false, 'error' => $denied]);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    // Tidak ada CORS terbuka: relay ini untuk server, bukan halaman web bebas.
    relay_respond(204, 'text/plain; charset=utf-8', '');
}

$allowMethods = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'];
if (!in_array($method, $allowMethods, true)) {
    relay_json(405, ['ok' => false, 'error' => 'Method tidak didukung relay.']);
}

// ---------------------------------------------------------------------------
// Validasi tujuan
// ---------------------------------------------------------------------------

$target = trim((string) ($_GET['url'] ?? ''));
if ($target === '') {
    relay_json(400, [
        'ok' => false,
        'error' => 'Parameter url wajib. Contoh: ?url=https://api.github.com/rate_limit',
    ]);
}

$allow = relay_allowlist();
if ($allow === []) {
    relay_json(503, [
        'ok' => false,
        'error' => 'Relay belum dikonfigurasi: set RELAY_ALLOW (daftar host) di environment panel.',
    ]);
}

$parts = parse_url($target);
if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
    relay_json(400, ['ok' => false, 'error' => 'URL tidak sah.']);
}

$scheme = strtolower((string) $parts['scheme']);
if (!in_array($scheme, ['http', 'https'], true)) {
    relay_json(400, ['ok' => false, 'error' => 'Hanya http/https yang diizinkan.']);
}

$host = strtolower((string) $parts['host']);
if (!relay_host_allowed($host, $allow)) {
    relay_json(403, [
        'ok' => false,
        'error' => 'Host tidak ada di allowlist.',
        'host' => $host,
        'hint' => 'Tambahkan host ini ke RELAY_ALLOW bila memang disengaja.',
    ]);
}

if (isset($parts['user']) || isset($parts['pass'])) {
    relay_json(400, ['ok' => false, 'error' => 'Kredensial di URL tidak diizinkan.']);
}

$maxBytes = relay_env_int('RELAY_MAX_BYTES', 8 * 1024 * 1024, 1024, 64 * 1024 * 1024);
$timeout = relay_env_int('RELAY_TIMEOUT', 30, 1, 120);

// ---------------------------------------------------------------------------
// Teruskan
// ---------------------------------------------------------------------------

$body = (string) file_get_contents('php://input');
if (strlen($body) > $maxBytes) {
    relay_json(413, ['ok' => false, 'error' => 'Body permintaan terlalu besar.']);
}

// Banyak API menolak request tanpa User-Agent, jadi selalu kirim satu.
$carry = ['User-Agent: PHPProxy-relay/' . (defined('PHPPROXY_RELAY_VERSION') ? PHPPROXY_RELAY_VERSION : '1')];
$seen = ['user-agent' => true];
foreach (['Content-Type', 'Accept', 'If-None-Match', 'If-Modified-Since', 'User-Agent'] as $name) {
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
        if (isset($seen[strtolower($name)])) {
            // UA dari klien menggantikan default di atas.
            $carry = array_values(array_filter(
                $carry,
                static fn (string $h): bool => !str_starts_with(strtolower($h), 'user-agent:')
            ));
        }
        $carry[] = $name . ': ' . (string) $_SERVER[$key];
        $seen[strtolower($name)] = true;
    }
}

/**
 * Kirim request lewat stream PHP (tanpa ekstensi curl).
 *
 * @return array{status:int,headers:array<string,string>,body:string,error:string}
 */
function relay_via_stream(
    string $method,
    string $url,
    string $body,
    array $headers,
    int $timeout,
    int $maxBytes
): array {
    $options = [
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'timeout' => (float) $timeout,
            'follow_location' => 0,
            'max_redirects' => 0,
            'ignore_errors' => true,
            'protocol_version' => 1.1,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI_enabled' => true,
        ],
    ];
    if ($body !== '') {
        $options['http']['content'] = $body;
    }

    $context = stream_context_create($options);
    $handle = @fopen($url, 'rb', false, $context);
    if ($handle === false) {
        $last = error_get_last();

        return [
            'status' => 0,
            'headers' => [],
            'body' => '',
            'error' => is_array($last) ? (string) $last['message'] : 'fopen gagal',
        ];
    }

    $meta = stream_get_meta_data($handle);
    $raw = is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [];

    $status = 0;
    $headersOut = [];
    foreach ($raw as $line) {
        $line = trim((string) $line);
        if ($line === '') {
            continue;
        }
        if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $m)) {
            $status = (int) $m[1];
            $headersOut = [];
            continue;
        }
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $headersOut[strtolower(trim($name))] = trim($value);
        }
    }

    $out = '';
    while (!feof($handle)) {
        $chunk = fread($handle, 8192);
        if ($chunk === false) {
            break;
        }
        if (strlen($out) + strlen($chunk) > $maxBytes) {
            fclose($handle);

            return [
                'status' => $status,
                'headers' => $headersOut,
                'body' => $out,
                'error' => 'too_large',
            ];
        }
        $out .= $chunk;
    }
    fclose($handle);

    return ['status' => $status, 'headers' => $headersOut, 'body' => $out, 'error' => ''];
}

$sink = '';
$responseHeaders = [];
$method = $method === 'HEAD' ? 'GET' : $method; // HEAD: ambil header saja, body dibuang

if (function_exists('curl_init')) {
    $ch = curl_init($target);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min($timeout, 10),
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => $carry,
        // Batas ukuran: curl berhenti sendiri saat melewati MAXFILESIZE.
        CURLOPT_MAXFILESIZE => $maxBytes,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$sink, $maxBytes): int {
            if (strlen($sink) + strlen($chunk) > $maxBytes) {
                return 0; // memicu CURLE_WRITE_ERROR
            }
            $sink .= $chunk;

            return strlen($chunk);
        },
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
            if (preg_match('#^HTTP/#i', $line)) {
                $responseHeaders = []; // reset bila ada 1xx/proxy CONNECT
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }

            return strlen($line);
        },
    ]);

    if ($body !== '' && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }

    $ok = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($ok === false && $status === 0) {
        relay_json(502, [
            'ok' => false,
            'error' => 'Gagal menghubungi tujuan.',
            'detail' => $error,
            'errno' => $errno,
            'transport' => 'curl',
        ]);
    }
} else {
    // Hosting kadang tidak memasang ekstensi curl. Relay tetap harus jalan.
    $result = relay_via_stream($method, $target, $body, $carry, $timeout, $maxBytes);
    if ($result['error'] === 'too_large') {
        relay_json(413, [
            'ok' => false,
            'error' => 'Respons melewati batas RELAY_MAX_BYTES.',
            'maxBytes' => $maxBytes,
        ]);
    }
    if ($result['status'] === 0) {
        relay_json(502, [
            'ok' => false,
            'error' => 'Gagal menghubungi tujuan.',
            'detail' => $result['error'],
            'transport' => 'stream',
        ]);
    }
    $status = $result['status'];
    $sink = $result['body'];
    $responseHeaders = $result['headers'];
}

if (strlen($sink) > $maxBytes) {
    relay_json(413, [
        'ok' => false,
        'error' => 'Respons melewati batas RELAY_MAX_BYTES.',
        'maxBytes' => $maxBytes,
    ]);
}

if ($method === 'HEAD') {
    $sink = '';
}

$type = $responseHeaders['content-type'] ?? 'application/octet-stream';
relay_respond($status > 0 ? $status : 502, $type, $sink, [
    'X-Relay-Url: ' . $target,
    'X-Relay-Bytes: ' . strlen($sink),
]);
