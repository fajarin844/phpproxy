<?php

/**
 * PHPProxy — proxy HTTP + SOCKS5 dalam satu file PHP.
 *
 *   php proxy.php up          # jalankan di foreground
 *   php proxy.php status      # cek status
 *   php proxy.php stop        # hentikan
 *
 * File ini dibuat otomatis oleh tools/build-single.php dari folder src/.
 * Jangan diedit manual — ubah src/ lalu jalankan ulang build.
 */

declare(strict_types=1);

if (PHP_VERSION_ID < 80000) {
    fwrite(STDERR, "PHPProxy membutuhkan PHP 8.0+ (versi ini: " . PHP_VERSION . ").\n");
    exit(1);
}

if (!function_exists('stream_socket_server')) {
    fwrite(STDERR, "Ekstensi stream tidak tersedia pada PHP ini.\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// ProtocolException.php
// ---------------------------------------------------------------------------
final class ProtocolException extends RuntimeException
{
    public function __construct(string $message, private int $statusCode = 400)
    {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}

// ---------------------------------------------------------------------------
// Metrics.php
// ---------------------------------------------------------------------------
final class Metrics
{
    public int $startedAt;
    public int $connectionsTotal = 0;
    public int $connectionsActive = 0;
    public int $httpRequests = 0;
    public int $connectTunnels = 0;
    public int $mitmSessions = 0;
    public int $socksConnections = 0;
    public int $bytesFromClients = 0;
    public int $bytesToClients = 0;
    public int $errors = 0;
    public int $authFailures = 0;
    public int $denied = 0;

    /** @var array<string,int> */
    public array $hosts = [];

    /** @var array<string,int> */
    public array $methods = [];

    public function __construct()
    {
        $this->startedAt = time();
    }

    public function noteHost(string $host): void
    {
        $this->hosts[$host] = ($this->hosts[$host] ?? 0) + 1;
        if (count($this->hosts) > 200) {
            arsort($this->hosts);
            $this->hosts = array_slice($this->hosts, 0, 100, true);
        }
    }

    public function noteMethod(string $method): void
    {
        $this->methods[$method] = ($this->methods[$method] ?? 0) + 1;
    }

    /** @return array<string,mixed> */
    public function snapshot(): array
    {
        $uptime = max(1, time() - $this->startedAt);
        $hosts = $this->hosts;
        arsort($hosts);
        $methods = $this->methods;
        arsort($methods);

        return [
            'uptimeSeconds' => $uptime,
            'uptime' => self::humanDuration($uptime),
            'connections' => [
                'total' => $this->connectionsTotal,
                'active' => $this->connectionsActive,
            ],
            'httpRequests' => $this->httpRequests,
            'connectTunnels' => $this->connectTunnels,
            'mitmSessions' => $this->mitmSessions,
            'socksConnections' => $this->socksConnections,
            'bytesFromClients' => $this->bytesFromClients,
            'bytesToClients' => $this->bytesToClients,
            'errors' => $this->errors,
            'authFailures' => $this->authFailures,
            'denied' => $this->denied,
            'topHosts' => array_slice($hosts, 0, 20, true),
            'methods' => $methods,
            'memoryBytes' => memory_get_usage(true),
            'memoryPeakBytes' => memory_get_peak_usage(true),
            'requestsPerSecond' => round($this->httpRequests / $uptime, 2),
        ];
    }

    public static function humanBytes(int|float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index = 0;
        while ($bytes >= 1024 && $index < count($units) - 1) {
            $bytes /= 1024;
            $index++;
        }

        return round((float) $bytes, $index === 0 ? 0 : 1) . ' ' . $units[$index];
    }

    public static function humanDuration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        if ($days > 0) {
            return "{$days}h {$hours}j {$minutes}m";
        }
        if ($hours > 0) {
            return "{$hours}j {$minutes}m";
        }
        if ($minutes > 0) {
            return "{$minutes}m {$secs}s";
        }

        return "{$secs}s";
    }
}

// ---------------------------------------------------------------------------
// Paths.php
// ---------------------------------------------------------------------------
final class Paths
{
    /** @var array<string,string> */
    private array $dirs;

    private function __construct(array $dirs)
    {
        $this->dirs = $dirs;
    }

    public static function fromBase(string $base): self
    {
        $base = rtrim($base, DIRECTORY_SEPARATOR);
        if ($base === '') {
            $base = '.';
        }
        $dirs = [
            'base' => $base,
            'roots' => $base . '/roots',
            'conf' => $base . '/conf',
            'cache' => $base . '/cache',
            'logs' => $base . '/logs',
        ];
        $self = new self($dirs);
        $self->ensure();

        return $self;
    }

    /**
     * Lokasi default:
     *   1. $PHPPROXY_DATA_DIR
     *   2. $HOME/.phpproxy
     *   3. ./data  (dipakai di Pterodactyl/hosting, $HOME sering tidak ada)
     *   4. /tmp/phpproxy-<uid>
     */
    public static function default(): self
    {
        $env = getenv('PHPPROXY_DATA_DIR');
        if (is_string($env) && $env !== '') {
            return self::fromBase($env);
        }

        $home = getenv('HOME');
        if (is_string($home) && $home !== '' && is_dir($home) && is_writable($home)) {
            return self::fromBase($home . '/.phpproxy');
        }

        // Pterodactyl/docker: direktori kerja (/home/container) biasanya writable.
        $cwd = getcwd();
        if (is_string($cwd) && $cwd !== '' && is_writable($cwd)) {
            return self::fromBase($cwd . '/data');
        }

        $tmp = sys_get_temp_dir();
        if (is_string($tmp) && $tmp !== '' && is_writable($tmp)) {
            return self::fromBase($tmp . '/phpproxy-' . self::currentUser());
        }

        return self::fromBase('.phpproxy-data');
    }

    private static function currentUser(): string
    {
        if (function_exists('posix_geteuid')) {
            return (string) posix_geteuid();
        }

        return (string) getmyuid();
    }

    private function ensure(): void
    {
        foreach ($this->dirs as $name => $dir) {
            if ($name === 'base') {
                continue;
            }
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }
    }

    public function base(): string
    {
        return $this->dirs['base'];
    }

    public function roots(): string
    {
        return $this->dirs['roots'];
    }

    public function conf(): string
    {
        return $this->dirs['conf'];
    }

    public function cache(): string
    {
        return $this->dirs['cache'];
    }

    public function logs(): string
    {
        return $this->dirs['logs'];
    }

    public function caDir(): string
    {
        return $this->dirs['conf'] . '/ca';
    }

    public function caCert(): string
    {
        return $this->caDir() . '/ca.pem';
    }

    public function caKey(): string
    {
        return $this->caDir() . '/ca.key';
    }

    public function caMeta(): string
    {
        return $this->caDir() . '/meta.json';
    }

    /** Sertifikat leaf (per hostname) untuk MITM. */
    public function leafCert(string $host): string
    {
        return $this->dirs['conf'] . '/certs/' . $this->safeHost($host) . '.pem';
    }

    public function leafKey(string $host): string
    {
        return $this->dirs['conf'] . '/certs/' . $this->safeHost($host) . '.key';
    }

    private function safeHost(string $host): string
    {
        $host = strtolower($host);
        $host = preg_replace('/[^a-z0-9._-]/', '_', $host) ?? 'unknown';

        return $host === '' ? 'unknown' : $host;
    }
}

// ---------------------------------------------------------------------------
// Logger.php
// ---------------------------------------------------------------------------
final class Logger
{
    public const DEBUG = 10;
    public const INFO = 20;
    public const WARN = 30;
    public const ERROR = 40;
    public const OFF = 99;

    private const NAMES = [
        self::DEBUG => 'DEBUG',
        self::INFO => 'INFO',
        self::WARN => 'WARN',
        self::ERROR => 'ERROR',
        self::OFF => 'OFF',
    ];

    /** @var resource|null */
    private $handle = null;

    private int $level = self::INFO;

    private bool $console = true;

    public function __construct(int $level = self::INFO, bool $console = true, ?string $file = null)
    {
        $this->level = $level;
        $this->console = $console;

        if ($file !== null && $file !== '') {
            $dir = dirname($file);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $handle = @fopen($file, 'ab');
            if ($handle === false) {
                $this->console = true;
                $this->warn("Tidak bisa membuka file log: {$file}");
            } else {
                $this->handle = $handle;
            }
        }
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            @fclose($this->handle);
        }
    }

    /** Ubah level minimum yang ditulis. */
    public function setLevel(int $level): void
    {
        $this->level = $level;
    }

    public function level(): int
    {
        return $this->level;
    }

    public static function levelFromString(string $name): int
    {
        switch (strtolower(trim($name))) {
            case 'debug':
                return self::DEBUG;
            case 'info':
                return self::INFO;
            case 'warn':
            case 'warning':
                return self::WARN;
            case 'error':
                return self::ERROR;
            case 'off':
            case 'none':
            case 'silent':
                return self::OFF;
            default:
                return self::INFO;
        }
    }

    public static function levelName(int $level): string
    {
        return self::NAMES[$level] ?? 'INFO';
    }

    public function debug(string $message): void
    {
        $this->log(self::DEBUG, $message);
    }

    public function info(string $message): void
    {
        $this->log(self::INFO, $message);
    }

    public function warn(string $message): void
    {
        $this->log(self::WARN, $message);
    }

    public function error(string $message): void
    {
        $this->log(self::ERROR, $message);
    }

    public function log(int $level, string $message): void
    {
        if ($level < $this->level) {
            return;
        }

        $line = sprintf(
            "[%s] [%s] %s\n",
            date('Y-m-d H:i:s'),
            self::levelName($level),
            rtrim($message)
        );

        if ($this->console) {
            // stderr agar stdout tetap bersih (mis. untuk pipa/redirect).
            @fwrite(defined('STDERR') ? STDERR : fopen('php://stderr', 'wb'), $line);
        }

        if (is_resource($this->handle)) {
            @fwrite($this->handle, $line);
            @fflush($this->handle);
        }
    }
}

// ---------------------------------------------------------------------------
// Http.php
// ---------------------------------------------------------------------------
final class Http
{
    public const CRLF = "\r\n";

    /** @var array<int,string> */
    private const REASONS = [
        100 => 'Continue',
        101 => 'Switching Protocols',
        102 => 'Processing',
        103 => 'Early Hints',
        200 => 'OK',
        201 => 'Created',
        202 => 'Accepted',
        203 => 'Non-Authoritative Information',
        204 => 'No Content',
        205 => 'Reset Content',
        206 => 'Partial Content',
        207 => 'Multi-Status',
        208 => 'Already Reported',
        226 => 'IM Used',
        300 => 'Multiple Choices',
        301 => 'Moved Permanently',
        302 => 'Found',
        303 => 'See Other',
        304 => 'Not Modified',
        305 => 'Use Proxy',
        307 => 'Temporary Redirect',
        308 => 'Permanent Redirect',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        402 => 'Payment Required',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        406 => 'Not Acceptable',
        407 => 'Proxy Authentication Required',
        408 => 'Request Timeout',
        409 => 'Conflict',
        410 => 'Gone',
        411 => 'Length Required',
        412 => 'Precondition Failed',
        413 => 'Content Too Large',
        414 => 'URI Too Long',
        415 => 'Unsupported Media Type',
        416 => 'Range Not Satisfiable',
        417 => 'Expectation Failed',
        418 => "I'm a teapot",
        421 => 'Misdirected Request',
        422 => 'Unprocessable Content',
        423 => 'Locked',
        424 => 'Failed Dependency',
        425 => 'Too Early',
        426 => 'Upgrade Required',
        428 => 'Precondition Required',
        429 => 'Too Many Requests',
        431 => 'Request Header Fields Too Large',
        451 => 'Unavailable For Legal Reasons',
        500 => 'Internal Server Error',
        501 => 'Not Implemented',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
        504 => 'Gateway Timeout',
        505 => 'HTTP Version Not Supported',
        506 => 'Variant Also Negotiates',
        507 => 'Insufficient Storage',
        508 => 'Loop Detected',
        510 => 'Not Extended',
        511 => 'Network Authentication Required',
    ];

    /** Header hop-by-hop (RFC 7230 §6.1). */
    private const HOP_BY_HOP = [
        'connection',
        'keep-alive',
        'proxy-connection',
        'te',
        'trailer',
        'transfer-encoding',
        'upgrade',
    ];

    public const MAX_HEADER_BYTES = 65536;

    /**
     * @return array<int,array{0:string,1:string}>
     */
    public static function parseHeaders(array $lines): array
    {
        $headers = [];
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            if ($line[0] === ' ' || $line[0] === "\t") {
                if ($headers) {
                    $headers[count($headers) - 1][1] .= ' ' . trim($line);
                }
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $name = trim(substr($line, 0, $colon));
            $value = trim(substr($line, $colon + 1));
            if ($name !== '') {
                $headers[] = [$name, $value];
            }
        }

        return $headers;
    }

    /**
     * @param array<int,array{0:string,1:string}> $headers
     */
    public static function headerValue(array $headers, string $name): ?string
    {
        $name = strtolower($name);
        foreach ($headers as [$hName, $hValue]) {
            if (strtolower($hName) === $name) {
                return $hValue;
            }
        }

        return null;
    }

    /**
     * @param array<int,array{0:string,1:string}> $headers
     */
    public static function removeHeader(array &$headers, string $name): void
    {
        $name = strtolower($name);
        $headers = array_values(array_filter(
            $headers,
            static fn (array $h): bool => strtolower($h[0]) !== $name
        ));
    }

    /**
     * @param array<int,array{0:string,1:string}> $headers
     */
    public static function setHeader(array &$headers, string $name, string $value): void
    {
        self::removeHeader($headers, $name);
        $headers[] = [$name, $value];
    }

    /**
     * @param array<int,array{0:string,1:string}> $headers
     */
    public static function hasHeader(array $headers, string $name): bool
    {
        return self::headerValue($headers, $name) !== null;
    }

    /** Apakah ada header Transfer-Encoding: chunked? */
    public static function isChunked(array $headers): bool
    {
        $te = self::headerValue($headers, 'transfer-encoding');

        return $te !== null && stripos($te, 'chunked') !== false;
    }

    /**
     * Panjang body dari Content-Length; null bila tidak ada.
     *
     * @param array<int,array{0:string,1:string}> $headers
     */
    public static function contentLength(array $headers): ?int
    {
        $value = self::headerValue($headers, 'content-length');
        if ($value === null) {
            return null;
        }
        $first = trim(explode(',', $value)[0]);
        if ($first === '' || !preg_match('/^\d+$/', $first)) {
            return null;
        }

        return (int) $first;
    }

    /**
     * Apakah klien/upstream ingin koneksi hidup terus?
     *
     * @param array<int,array{0:string,1:string}> $headers
     */
    public static function wantsKeepAlive(array $headers, string $httpVersion): bool
    {
        $connection = strtolower(self::headerValue($headers, 'connection') ?? '');
        if (str_contains($connection, 'close')) {
            return false;
        }
        if (str_contains($connection, 'keep-alive')) {
            return true;
        }

        return $httpVersion === 'HTTP/1.1';
    }

    /** Apakah header bersifat hop-by-hop (bukan end-to-end)? */
    public static function isHopByHop(string $name): bool
    {
        return in_array(strtolower($name), self::HOP_BY_HOP, true);
    }

    /**
     * Buang header hop-by-hop + header yang disebut di Connection.
     *
     * @param array<int,array{0:string,1:string}> $headers
     * @return array<int,array{0:string,1:string}>
     */
    public static function stripHopByHop(array $headers): array
    {
        $drop = self::HOP_BY_HOP;
        foreach ($headers as [$name, $value]) {
            if (strtolower($name) === 'connection') {
                foreach (explode(',', $value) as $token) {
                    $token = strtolower(trim($token));
                    if ($token !== '') {
                        $drop[] = $token;
                    }
                }
            }
        }

        return array_values(array_filter(
            $headers,
            static fn (array $h): bool => !in_array(strtolower($h[0]), $drop, true)
        ));
    }

    /**
     * @return array<int,array{0:string,1:string}>
     */
    public static function filterHeaders(array $headers, callable $keep): array
    {
        return array_values(array_filter($headers, static fn (array $h): bool => (bool) $keep($h[0], $h[1])));
    }

    public static function reason(int $code): string
    {
        return self::REASONS[$code] ?? 'Unknown';
    }

    /**
     * Bangun pesan HTTP lengkap.
     *
     * @param array<int,array{0:string,1:string}> $headers
     */
    public static function build(string $startLine, array $headers, string $body = ''): string
    {
        $out = $startLine . self::CRLF;
        foreach ($headers as [$name, $value]) {
            if ($name === '') {
                continue;
            }
            $out .= $name . ': ' . $value . self::CRLF;
        }

        return $out . self::CRLF . $body;
    }

    /**
     * Pisahkan target request menjadi bagian yang siap dipakai koneksi hulu.
     *
     * @return array{scheme:string,host:string,port:int,path:string}|null
     */
    public static function parseTarget(string $target, string $hostHeader = '', string $defaultScheme = 'http'): ?array
    {
        $target = trim($target);
        if ($target === '') {
            return null;
        }

        if (preg_match('#^([a-z][a-z0-9+.-]*)://([^/?\#]*)(.*)$#i', $target, $m)) {
            $scheme = strtolower($m[1]);
            $authority = $m[2];
            $path = $m[3];
            if ($path === '') {
                $path = '/';
            } elseif ($path[0] !== '/') {
                $path = '/' . ltrim($path, '/');
            }
        } else {
            $scheme = strtolower($defaultScheme);
            $authority = $hostHeader;
            $path = $target[0] === '/' ? $target : '/' . $target;
        }

        $authority = preg_replace('/^.*@/', '', $authority) ?? $authority;
        if ($authority === '') {
            return null;
        }

        $host = $authority;
        $port = $scheme === 'https' ? 443 : 80;
        if ($authority[0] === '[') {
            $end = strpos($authority, ']');
            if ($end === false) {
                return null;
            }
            $host = substr($authority, 1, $end - 1);
            $after = substr($authority, $end + 1);
            if ($after !== '' && $after[0] === ':') {
                $port = (int) substr($after, 1);
            }
        } elseif (str_contains($authority, ':')) {
            [$host, $portRaw] = explode(':', $authority, 2);
            $port = (int) $portRaw;
        }

        $host = strtolower(trim($host));
        if ($host === '' || $port < 1 || $port > 65535) {
            return null;
        }

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'path' => $path];
    }

    /** Nilai Host untuk header request. */
    public static function hostHeaderValue(string $host, int $port, string $scheme): string
    {
        $display = str_contains($host, ':') && $host[0] !== '[' ? '[' . $host . ']' : $host;
        $default = $scheme === 'https' ? 443 : 80;

        return $port === $default ? $display : $display . ':' . $port;
    }

    /** Respons error HTML sederhana. */
    public static function errorResponse(int $code, string $message, array $extraHeaders = []): string
    {
        $body = '<!doctype html><html lang="id"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $code . ' ' . self::reason($code) . '</title>'
            . '<style>body{font-family:system-ui,-apple-system,sans-serif;margin:3rem auto;max-width:44rem;'
            . 'padding:0 1.5rem;color:#111}h1{font-size:2.4rem;margin:0 0 .5rem;color:#b91c1c}'
            . 'code{background:#f3f4f6;padding:.15rem .4rem;border-radius:.3rem}'
            . 'hr{border:none;border-top:1px solid #e5e7eb;margin:2rem 0}small{color:#6b7280}</style>'
            . '</head><body><h1>' . $code . ' ' . self::reason($code) . '</h1>'
            . '<p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
            . '<hr><small>PHPProxy &middot; ' . Config::VERSION . ' &middot; server proxy HTTP/SOCKS5 dalam satu file PHP</small>'
            . '</body></html>';

        $headers = [
            ['Content-Type', 'text/html; charset=utf-8'],
            ['Content-Length', (string) strlen($body)],
            ['Cache-Control', 'no-store'],
            ['Connection', 'close'],
            ...$extraHeaders,
        ];

        return self::build('HTTP/1.1 ' . $code . ' ' . self::reason($code), $headers, $body);
    }

    /** Sanitasi nilai header (buang CR/LF untuk cegah header injection). */
    public static function sanitizeHeaderValue(string $value): string
    {
        return trim((string) preg_replace('/[\r\n]+/', ' ', $value));
    }

    public static function isIpLiteral(string $host): bool
    {
        return (bool) filter_var($host, FILTER_VALIDATE_IP);
    }
}

// ---------------------------------------------------------------------------
// BodyFramer.php
// ---------------------------------------------------------------------------
final class BodyFramer
{
    public const NONE = 'none';
    public const LENGTH = 'length';
    public const CHUNKED = 'chunked';
    public const CLOSE = 'close';

    private string $mode = self::NONE;
    private int $remaining = 0;
    private bool $done = false;

    // Status untuk mode chunked (framing mentah diteruskan apa adanya).
    private string $chunkState = 'size';
    private int $chunkRemain = 0;
    private string $scratch = '';
    private string $crlfScratch = '';

    /**
     * @param array<int,array{0:string,1:string}> $headers
     */
    public static function forRequest(array $headers): self
    {
        $framer = new self();
        if (Http::isChunked($headers)) {
            $framer->mode = self::CHUNKED;

            return $framer;
        }
        $length = Http::contentLength($headers);
        if ($length === null || $length === 0) {
            $framer->done = true;

            return $framer;
        }
        $framer->mode = self::LENGTH;
        $framer->remaining = $length;

        return $framer;
    }

    /**
     * @param array<int,array{0:string,1:string}> $headers
     */
    public static function forResponse(array $headers, string $method, int $status): self
    {
        $framer = new self();

        // Tanpa body menurut spesifikasi HTTP.
        if ($method === 'HEAD' || $status === 204 || $status === 304 || ($status >= 100 && $status < 200)) {
            $framer->done = true;

            return $framer;
        }

        if (Http::isChunked($headers)) {
            $framer->mode = self::CHUNKED;

            return $framer;
        }

        $length = Http::contentLength($headers);
        if ($length !== null) {
            if ($length === 0) {
                $framer->done = true;
            } else {
                $framer->mode = self::LENGTH;
                $framer->remaining = $length;
            }

            return $framer;
        }

        $framer->mode = self::CLOSE;

        return $framer;
    }

    public static function empty(): self
    {
        $framer = new self();
        $framer->done = true;

        return $framer;
    }

    public function mode(): string
    {
        return $this->mode;
    }

    public function isDone(): bool
    {
        return $this->done;
    }

    public function remaining(): int
    {
        return $this->remaining;
    }

    /**
     * Beri data mentah; kembalikan [bytes diteruskan, sisa yang bukan body].
     *
     * @return array{0:string,1:string}
     */
    public function feed(string $data): array
    {
        if ($this->done || $data === '') {
            return ['', $data];
        }

        switch ($this->mode) {
            case self::LENGTH:
                if (strlen($data) < $this->remaining) {
                    $this->remaining -= strlen($data);

                    return [$data, ''];
                }
                $forward = substr($data, 0, $this->remaining);
                $leftover = substr($data, $this->remaining);
                $this->remaining = 0;
                $this->done = true;

                return [$forward, $leftover];

            case self::CHUNKED:
                $this->trackChunked($data);

                return [$data, ''];

            case self::CLOSE:
                return [$data, ''];

            default:
                return ['', $data];
        }
    }

    /** Tandai selesai (mis. EOF koneksi pada mode close). */
    public function finish(): void
    {
        $this->done = true;
        $this->remaining = 0;
    }

    private function trackChunked(string $data): void
    {
        $i = 0;
        $len = strlen($data);

        while ($i < $len && !$this->done) {
            switch ($this->chunkState) {
                case 'size':
                    $nl = strpos($data, "\r\n", $i);
                    if ($nl === false) {
                        $this->scratch .= substr($data, $i);
                        $i = $len;
                        break;
                    }
                    $this->scratch .= substr($data, $i, $nl - $i);
                    $i = $nl + 2;
                    $size = (int) hexdec(trim(explode(';', $this->scratch)[0]));
                    $this->scratch = '';
                    if ($size === 0) {
                        $this->chunkState = 'trailer';
                    } else {
                        $this->chunkRemain = $size;
                        $this->chunkState = 'data';
                    }
                    break;

                case 'data':
                    $take = min($this->chunkRemain, $len - $i);
                    $this->chunkRemain -= $take;
                    $i += $take;
                    if ($this->chunkRemain === 0) {
                        $this->chunkState = 'data_crlf';
                        $this->crlfScratch = '';
                    }
                    break;

                case 'data_crlf':
                    $need = 2 - strlen($this->crlfScratch);
                    $take = min($need, $len - $i);
                    $this->crlfScratch .= substr($data, $i, $take);
                    $i += $take;
                    if (strlen($this->crlfScratch) === 2) {
                        $this->crlfScratch = '';
                        $this->chunkState = 'size';
                    }
                    break;

                case 'trailer':
                    $nl = strpos($data, "\r\n", $i);
                    if ($nl === false) {
                        $this->scratch .= substr($data, $i);
                        $i = $len;
                        break;
                    }
                    $line = $this->scratch . substr($data, $i, $nl - $i);
                    $i = $nl + 2;
                    $this->scratch = '';
                    if ($line === '') {
                        $this->done = true;
                    }
                    break;

                default:
                    $i = $len;
            }
        }
    }
}

// ---------------------------------------------------------------------------
// HttpStreamParser.php
// ---------------------------------------------------------------------------
final class HttpStreamParser
{
    private string $buffer = '';
    private bool $eof = false;

    public function __construct(
        private $stream,
        private int $idleTimeout = 120,
        private int $maxHeaderBytes = Http::MAX_HEADER_BYTES
    ) {
        stream_set_blocking($this->stream, false);
    }

    public function stream()
    {
        return $this->stream;
    }

    public function buffered(): string
    {
        return $this->buffer;
    }

    public function prepend(string $data): void
    {
        if ($data !== '') {
            $this->buffer = $data . $this->buffer;
        }
    }

    public function hasBuffered(): bool
    {
        return $this->buffer !== '';
    }

    /**
     * Baca header HTTP. Null bila koneksi ditutup bersih sebelum ada data.
     *
     * @return array{start:string,headers:array<int,array{0:string,1:string}>}|null
     */
    public function readHead(): ?array
    {
        while (($pos = strpos($this->buffer, "\r\n\r\n")) === false) {
            if (strlen($this->buffer) > $this->maxHeaderBytes) {
                throw new ProtocolException('Header HTTP terlalu besar', 431);
            }
            $chunk = $this->fill();
            if ($chunk === null) {
                if (trim($this->buffer) === '') {
                    $this->buffer = '';

                    return null;
                }
                throw new ProtocolException('Koneksi ditutup sebelum header lengkap');
            }
            $this->buffer .= $chunk;
        }

        $head = substr($this->buffer, 0, $pos);
        $this->buffer = substr($this->buffer, $pos + 4);

        $lines = explode("\r\n", $head);
        $start = trim((string) array_shift($lines));
        if ($start === '' || str_contains($start, "\0")) {
            throw new ProtocolException('Start-line HTTP tidak valid');
        }

        return ['start' => $start, 'headers' => Http::parseHeaders($lines)];
    }

    /**
     * Baca potongan data mentah (dari buffer dulu, lalu socket).
     * Null bila EOF atau idle timeout.
     */
    public function readRaw(int $max = 65536, ?float $timeout = null): ?string
    {
        if ($this->buffer !== '') {
            $chunk = substr($this->buffer, 0, $max);
            $this->buffer = substr($this->buffer, $max);

            return $chunk;
        }

        return $this->fill($max, $timeout);
    }

    public function eof(): bool
    {
        return $this->eof;
    }

    /**
     * Isi buffer dari socket; null bila EOF/timeout.
     */
    private function fill(int $max = 65536, ?float $timeout = null): ?string
    {
        if ($this->eof) {
            return null;
        }

        $timeout = $timeout ?? (float) $this->idleTimeout;
        $deadline = microtime(true) + $timeout;

        while (true) {
            $data = @fread($this->stream, $max);
            if ($data === false) {
                $this->eof = true;

                return null;
            }

            if ($data !== '') {
                return $data;
            }

            $meta = stream_get_meta_data($this->stream);
            if (!empty($meta['eof'])) {
                $this->eof = true;

                return null;
            }

            if (microtime(true) >= $deadline) {
                return null;
            }

            usleep(2000);
        }
    }
}

// ---------------------------------------------------------------------------
// Config.php
// ---------------------------------------------------------------------------
final class Config
{
    public const VERSION = '1.0.0';

    /** Port HTTP default bila tidak ada --port / env. */
    public const DEFAULT_HTTP_PORT = 8080;

    /** Apakah port HTTP disebut eksplisit lewat CLI/env (bukan default). */
    private static bool $httpPortExplicit = false;

    /** Alamat bind (default semua antarmuka). */
    public string $listenHost = '0.0.0.0';

    /** Port HTTP proxy (CONNECT + absolute-form). */
    public int $httpPort = 8080;

    /** Port SOCKS5. */
    public int $socksPort = 1080;

    /** Port HTTP proxy tambahan untuk klien polos (mis. VPN yang butuh port 80). 0 = mati. */
    public int $proxyPort = 0;

    /** Port dashboard/status HTTP. 0 = mati. */
    public int $statusPort = 8081;

    /** Aktifkan HTTPS interception (MITM). Tanpa ini, CONNECT hanya di-tunnel buta. */
    public bool $mitm = false;

    /** Kredensial "user:pass" (dipakai SOCKS5 user/pass dan HTTP Proxy-Authorization). */
    public string $username = '';
    public string $password = '';
    public bool $requireAuth = false;

    /** Detik menunggu koneksi upstream. */
    public float $connectTimeout = 10.0;

    /** Detik idle sebelum koneksi diputus. */
    public int $idleTimeout = 120;

    /** Batas koneksi klien simultan. */
    public int $maxConnections = 512;

    /** Direktori data (sertifikat, log, pid). */
    public string $dataDir = '';

    /** Level log: debug|info|warn|error|off. */
    public string $logLevel = 'info';

    /** File log opsional (append). */
    public string $logFile = '';

    /** Tampilkan banner saat start. */
    public bool $banner = true;

    /** Rantai ke upstream proxy lain: http://user:pass@host:port */
    public string $upstream = '';

    /** Port yang di-intercept saat --mitm aktif ("443", "443,8443", "*" = semua). */
    public string $mitmPorts = '443';

    /** Verifikasi sertifikat server asli (aktif secara default). */
    public bool $verifyUpstream = true;

    /** Path CA bundle opsional untuk verifikasi server asli. */
    public string $caFile = '';

    /** Whitelist host (dipisah koma); kosong = semua diizinkan. */
    public string $allow = '';

    /**
     * Daftar port yang diblokir (dipisah koma). Default memblokir port
     * mail agar proxy tidak bisa dipakai mengirim spam (syarat ToS hosting).
     * Set --deny-port '' untuk mengosongkan bila memang perlu.
     */
    public string $denyPort = '25,465,587,23,445,139,135';

    /** Jalankan di background (daemon). */
    public bool $daemon = false;

    /** Batas memori buffer per arah (byte). */
    public int $bufferLimit = 2 * 1024 * 1024;

    public static function load(array $options = []): self
    {
        $config = new self();
        self::$httpPortExplicit = false;
        $created = new \ReflectionClass(self::class);

        // Environment variable lebih dulu, lalu opsi CLI menimpanya.
        $envMap = [
            'PHPPROXY_LISTEN' => 'listen',
            'PHPPROXY_PORT' => 'port',
            'PHPPROXY_SOCKS_PORT' => 'socks-port',
            'PHPPROXY_PROXY_PORT' => 'proxy-port',
            'PHPPROXY_STATUS_PORT' => 'status-port',
            'PHPPROXY_MITM' => 'mitm',
            'PHPPROXY_USER' => 'username',
            'PHPPROXY_PASS' => 'password',
            'PHPPROXY_REQUIRE_AUTH' => 'require-auth',
            'PHPPROXY_DATA_DIR' => 'data-dir',
            'PHPPROXY_LOG_LEVEL' => 'log-level',
            'PHPPROXY_LOG_FILE' => 'log-file',
            'PHPPROXY_UPSTREAM' => 'upstream',
            'PHPPROXY_TIMEOUT' => 'timeout',
            'PHPPROXY_IDLE_TIMEOUT' => 'idle-timeout',
            'PHPPROXY_MAX_CONN' => 'max-conn',
            'PHPPROXY_ALLOW' => 'allow',
            'PHPPROXY_DENY_PORT' => 'deny-port',
        ];

        foreach ($envMap as $envName => $optionName) {
            $value = getenv($envName);
            if ($value !== false && $value !== '' && !isset($options[$optionName])) {
                $options[$optionName] = $value;
            }
        }

        // Alias ramah-panel: PHPPROXY_PASSWORD diterima sebagai sinonim
        // PHPPROXY_PASS (banyak orang menulisnya begitu di panel hosting).
        if (!isset($options['password'])) {
            $alias = getenv('PHPPROXY_PASSWORD');
            if (is_string($alias) && $alias !== '') {
                $options['password'] = $alias;
            }
        }

        // Bind ke semua antarmuka bila & dijalankan di hosting/container:
        // hosting menyuntik port tapi bukan alamat.
        if (!isset($options['listen']) && (getenv('SERVER_PORT') || getenv('PORT'))) {
            $options['listen'] = '0.0.0.0';
        }

        // Alias yang tidak memetakan langsung ke nama properti.
        if (array_key_exists('no-banner', $options)) {
            $options['banner'] = self::toBool($options['no-banner']) ? '0' : '1';
            unset($options['no-banner']);
        }
        if (array_key_exists('no-verify', $options) || array_key_exists('insecure', $options)) {
            $options['verify-upstream'] = self::toBool($options['no-verify'] ?? $options['insecure'] ?? '1')
                ? '0' : '1';
            unset($options['no-verify'], $options['insecure']);
        }
        if (array_key_exists('verify', $options)) {
            $options['verify-upstream'] = $options['verify'];
            unset($options['verify']);
        }

        // Alias nama opsi -> nama properti (setelah camelize).
        $aliases = [
            'port' => 'httpPort',
            'timeout' => 'connectTimeout',
            'maxConn' => 'maxConnections',
            'socks' => 'socksPort',
            'status' => 'statusPort',
            'listenHost' => 'listenHost',
            'data' => 'dataDir',
        ];

        // Hosting menyuntik port lewat $SERVER_PORT / $PORT. Dipakai sebagai
        // default port HTTP HANYA bila user tidak menyebut --port/PHPPROXY_PORT.
        $envPort = (int) (getenv('SERVER_PORT') ?: (getenv('PORT') ?: 0));
        if ($envPort >= 1 && $envPort <= 65535 && !isset($options['port'])) {
            $options['port'] = (string) $envPort;
        }

        foreach ($options as $key => $value) {
            $name = self::camelize($key);
            $name = $aliases[$name] ?? $name;
            if ($value === null || $value === '') {
                continue;
            }
            // Catatan: string "0" tetap diproses (mis. --socks-port 0).
            if (!$created->hasProperty($name)) {
                continue;
            }
            $prop = $created->getProperty($name);
            $type = $prop->getType();
            $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : 'string';

            // Port 0 berarti "nonaktifkan listener ini" — set langsung, jangan
            // sampai nilai kosong/"0" dianggap tidak diisi lalu jatuh ke default.
            if ($typeName === 'int' && $name !== 'connectTimeout' && (string) $value === '0') {
                $prop->setValue($config, 0);
                if ($name === 'httpPort') {
                    self::$httpPortExplicit = true;
                }
                continue;
            }

            switch ($typeName) {
                case 'int':
                    $prop->setValue($config, (int) $value);
                    if ($name === 'httpPort') {
                        self::$httpPortExplicit = true;
                    }
                    break;
                case 'float':
                    $prop->setValue($config, (float) $value);
                    break;
                case 'bool':
                    $prop->setValue($config, self::toBool($value));
                    break;
                default:
                    $prop->setValue($config, (string) $value);
            }
        }

        $config->validate();

        return $config;
    }

    private static function camelize(string $key): string
    {
        $key = preg_replace_callback(
            '/-([a-z])/',
            static fn (array $m): string => strtoupper($m[1]),
            strtolower($key)
        );

        return (string) $key;
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }

        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on', 'y'], true);
    }

    public function validate(): void
    {
        // Bila kredensial diisi dan listener terbuka ke jaringan, wajibkan auth.
        // Tanpa ini proxy publik tetap menerima klien anonim.
        if ($this->hasCredentials() && $this->listenIsPublic()
            && getenv('PHPPROXY_ALLOW_NO_AUTH') !== '1'
        ) {
            $this->requireAuth = true;
        }

        // Hosting (Pterodactyl/Botkeep/dll) menyuntik port lewat $SERVER_PORT
        // atau $PORT. Nilai ini dipakai bila port HTTP tidak sah, DAN menjadi
        // default port proxy saat user tidak menyebut --port sama sekali.
        $envPort = (int) (getenv('SERVER_PORT') ?: (getenv('PORT') ?: 0));
        if ($envPort >= 1 && $envPort <= 65535
            && ($this->httpPort < 1 || $this->httpPort > 65535)
        ) {
            $this->httpPort = $envPort;
        }

        foreach ([
            'httpPort' => $this->httpPort,
            'socksPort' => $this->socksPort,
            'proxyPort' => $this->proxyPort,
            'statusPort' => $this->statusPort,
        ] as $name => $port) {
            if ($port !== 0 && ($port < 1 || $port > 65535)) {
                throw new InvalidArgumentException("{$name} tidak valid: {$port}");
            }
        }

        if ($this->httpPort === 0 && $this->socksPort === 0 && $this->proxyPort === 0) {
            throw new InvalidArgumentException('Minimal satu port (http/socks/proxy) harus aktif.');
        }

        $ports = array_filter([$this->httpPort, $this->socksPort, $this->proxyPort, $this->statusPort]);
        if (count($ports) !== count(array_unique($ports))) {
            throw new InvalidArgumentException('Port tidak boleh sama satu dengan lainnya.');
        }

        if ($this->connectTimeout <= 0) {
            $this->connectTimeout = 10.0;
        }
        if ($this->idleTimeout <= 0) {
            $this->idleTimeout = 120;
        }
        if ($this->maxConnections < 8) {
            $this->maxConnections = 8;
        }
        if ($this->maxConnections > 1000) {
            // stream_select() dibatasi ~1024 fd di banyak platform.
            $this->maxConnections = 1000;
        }
        if ($this->dataDir === '') {
            $this->dataDir = Paths::default()->base();
        }

        if ($this->requireAuth && ($this->username === '' || $this->password === '')) {
            throw new InvalidArgumentException('Auth wajib aktif tetapi username/password kosong.');
        }
    }

    public function authHeaderValue(): string
    {
        return $this->username . ':' . $this->password;
    }

    /**
     * Apakah auth diaktifkan (username terisi).
     *
     * Keamanan: bila listen bukan loopback dan tidak ada kredensial sama
     * sekali, proxy akan jadi open proxy. Dalam kasus itu auth dianggap
     * aktif dan koneksi ditolak sampai kredensial diisi.
     */
    public function authEnabled(): bool
    {
        return $this->requireAuth || $this->username !== '' || $this->listenIsPublic();
    }

    /** Apakah listener terbuka ke jaringan (bukan hanya 127.0.0.1/::1). */
    public function listenIsPublic(): bool
    {
        $host = strtolower(trim($this->listenHost));

        return !in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true);
    }

    /** Kredensial ada? */
    public function hasCredentials(): bool
    {
        return $this->username !== '' && $this->password !== '';
    }

    public function allowNoAuth(): bool
    {
        return !$this->requireAuth;
    }

    /**
     * Lokasi state runtime (port + PID) dipakai lintas perintah.
     *
     * Bila pemanggil tidak menyebut --data-dir dan $PHPPROXY_DATA_DIR kosong,
     * pakai direktori kerja (./data) alih-alih ~/.phpproxy. Alasannya: HOME
     * bisa berbeda antara proses `start` dan shell tempat `status`/`stop`
     * dijalankan (mis. Windows/PowerShell, container, sudo) sehingga PID tidak
     * ketemu walau proxy jelas hidup.
     */
    public static function stateFile(): string
    {
        $dataDir = getenv('PHPPROXY_DATA_DIR');
        if (!is_string($dataDir) || $dataDir === '') {
            $cwd = getcwd();
            $dataDir = is_string($cwd) && $cwd !== '' && is_writable($cwd)
                ? $cwd . '/data'
                : Paths::default()->base();
        }

        return rtrim($dataDir, '/') . '/state.json';
    }

    /** @return array<string,mixed> */
    public static function loadStateFile(): array
    {
        return self::loadStateFileFor(dirname(self::stateFile()));
    }

    /** @return array<string,mixed> */
    public static function loadStateFileFor(string $dataDir): array
    {
        $file = rtrim($dataDir, '/') . '/state.json';
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    /** PID yang tercatat di state.json pada data dir tertentu, atau 0. */
    public static function statePidFor(string $dataDir): int
    {
        $pid = (int) (self::loadStateFileFor($dataDir)['pid'] ?? 0);

        return $pid > 0 ? $pid : 0;
    }

    public function pidFile(): string
    {
        return self::pidFileFor($this->dataDir);
    }

    public static function pidFileFor(string $dataDir): string
    {
        return rtrim($dataDir, '/') . '/phpproxy.pid';
    }

    /** PID proses yang menulis state terakhir, atau 0. */
    public static function statePid(): int
    {
        $state = self::loadStateFile();
        $pid = (int) ($state['pid'] ?? 0);

        return $pid > 0 ? $pid : 0;
    }

    /**
     * Simpan daftar port aktif agar perintah `status`/`stop` bisa
     * menemukan dashboard & PID tanpa argumen tambahan.
     */
    public function saveRuntimeState(): void
    {
        $file = rtrim($this->dataDir, '/') . '/state.json';
        @file_put_contents($file, (string) json_encode([
            'pid' => getmypid(),
            'httpPort' => $this->httpPort,
            'socksPort' => $this->socksPort,
            'proxyPort' => $this->proxyPort,
            'statusPort' => $this->statusPort,
            'listenHost' => $this->listenHost,
            'startedAt' => date(DATE_ATOM),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /** @return array<string,mixed> */
    public static function loadRuntimeState(): array
    {
        $config = self::load();
        $file = rtrim($config->dataDir, '/') . '/state.json';
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }
}

// ---------------------------------------------------------------------------
// CertificateAuthority.php
// ---------------------------------------------------------------------------
final class CertificateAuthority
{
    private string $caCertPath;
    private string $caKeyPath;
    private string $metaPath;
    private string $workDir;
    private Logger $logger;

    public function __construct(string $caDir, string $leafDir, Logger $logger)
    {
        $caDir = rtrim($caDir, '/');
        $this->workDir = rtrim($leafDir, '/');
        $this->caCertPath = $caDir . '/ca.pem';
        $this->caKeyPath = $caDir . '/ca.key';
        $this->metaPath = $caDir . '/meta.json';
        $this->logger = $logger;

        foreach ([$caDir, $this->workDir] as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }
    }

    public function caCertPath(): string
    {
        return $this->caCertPath;
    }

    public function caKeyPath(): string
    {
        return $this->caKeyPath;
    }

    public function leafCertPath(string $host): string
    {
        return $this->workDir . '/' . $this->safeName($host) . '.pem';
    }

    public function leafKeyPath(string $host): string
    {
        return $this->workDir . '/' . $this->safeName($host) . '.key';
    }

    public function exists(): bool
    {
        return is_file($this->caCertPath) && is_file($this->caKeyPath);
    }

    /**
     * Buat root CA baru. Semua sertifikat leaf lama dihapus karena tidak
     * lagi cocok dengan CA baru.
     */
    public function generate(string $commonName = 'PHPProxy Root CA', int $days = 3650): void
    {
        $this->requireOpenssl();

        $config = $this->writeTempConfig($this->caConfig($commonName), 'ca');
        $options = $this->keyOptions($config);

        try {
            $key = openssl_pkey_new($options);
            if ($key === false) {
                throw new RuntimeException('Gagal membuat private key CA: ' . $this->opensslErrors());
            }

            $csr = openssl_csr_new(['commonName' => $commonName], $key, $options);
            if ($csr === false) {
                throw new RuntimeException('Gagal membuat CSR CA: ' . $this->opensslErrors());
            }

            $cert = openssl_csr_sign($csr, null, $key, $days, $options + ['x509_extensions' => 'v3_ca'], $this->serial());
            if ($cert === false) {
                throw new RuntimeException('Gagal menandatangani CA: ' . $this->opensslErrors());
            }

            $certPem = '';
            if (!openssl_x509_export($cert, $certPem)) {
                throw new RuntimeException('Gagal mengekspor sertifikat CA: ' . $this->opensslErrors());
            }

            $keyPem = '';
            if (!openssl_pkey_export($key, $keyPem, null, $options)) {
                throw new RuntimeException('Gagal mengekspor private key CA: ' . $this->opensslErrors());
            }
        } finally {
            @unlink($config);
        }

        $this->writeFile($this->caCertPath, $certPem, 0644);
        $this->writeFile($this->caKeyPath, $keyPem, 0600);

        foreach (glob($this->workDir . '/*.{pem,key}', GLOB_BRACE) ?: [] as $file) {
            @unlink($file);
        }

        $parsed = openssl_x509_parse($certPem);
        $this->writeFile($this->metaPath, json_encode([
            'commonName' => $commonName,
            'days' => $days,
            'createdAt' => date(DATE_ATOM),
            'validTo' => isset($parsed['validTo_time_t']) ? date(DATE_ATOM, (int) $parsed['validTo_time_t']) : null,
            'fingerprintSha1' => openssl_x509_fingerprint($certPem, 'sha1'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", 0644);

        $this->logger->info('Root CA dibuat: ' . $this->caCertPath);
    }

    /** Pastikan CA ada; buat otomatis bila belum ada. */
    public function ensure(): void
    {
        if (!$this->exists()) {
            $this->generate();
        }
    }

    /**
     * Terbitkan (atau pakai ulang) sertifikat leaf untuk host.
     *
     * @return array{cert:string,key:string,created:bool}
     */
    public function leafFor(string $host): array
    {
        $host = strtolower(rtrim($host, '.'));
        $certPath = $this->leafCertPath($host);
        $keyPath = $this->leafKeyPath($host);

        if (is_file($certPath) && is_file($keyPath)) {
            $certPem = (string) @file_get_contents($certPath);
            $parsed = @openssl_x509_parse($certPem);
            if (is_array($parsed)) {
                $validTo = (int) ($parsed['validTo_time_t'] ?? 0);
                if ($validTo > time() + 3 * 86400) {
                    return ['cert' => $certPath, 'key' => $keyPath, 'created' => false];
                }
            }
        }

        $this->issueLeaf($host);

        return ['cert' => $certPath, 'key' => $keyPath, 'created' => true];
    }

    /**
     * Opsi SSL context untuk stream_socket_server() (sisi klien proxy).
     *
     * @return array<string,mixed>
     */
    public function serverContextOptions(string $host): array
    {
        $leaf = $this->leafFor($host);

        return [
            'ssl' => [
                'local_cert' => $leaf['cert'],
                'local_pk' => $leaf['key'],
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
                'disable_compression' => true,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLS_SERVER,
            ],
        ];
    }

    public function caPem(): string
    {
        return (string) @file_get_contents($this->caCertPath);
    }

    /** @return array<string,mixed>|null */
    public function meta(): ?array
    {
        if (!is_file($this->metaPath)) {
            return null;
        }
        $raw = @file_get_contents($this->metaPath);
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    private function issueLeaf(string $host): void
    {
        $this->requireOpenssl();
        $this->ensure();

        $config = $this->writeTempConfig($this->leafConfig($host), 'leaf');
        $options = $this->keyOptions($config);

        try {
            $caCert = openssl_x509_read($this->caPem());
            $caKey = openssl_pkey_get_private((string) file_get_contents($this->caKeyPath));
            if ($caCert === false || $caKey === false) {
                throw new RuntimeException('CA tidak bisa dibaca: ' . $this->opensslErrors());
            }

            $key = openssl_pkey_new($options);
            if ($key === false) {
                throw new RuntimeException('Gagal membuat private key leaf: ' . $this->opensslErrors());
            }

            $csr = openssl_csr_new(['commonName' => $host], $key, $options);
            if ($csr === false) {
                throw new RuntimeException("Gagal membuat CSR untuk {$host}: " . $this->opensslErrors());
            }

            $cert = openssl_csr_sign(
                $csr,
                $caCert,
                $caKey,
                365,
                $options + ['x509_extensions' => 'v3_leaf'],
                $this->serial()
            );
            if ($cert === false) {
                throw new RuntimeException("Gagal menandatangani leaf {$host}: " . $this->opensslErrors());
            }

            $certPem = '';
            openssl_x509_export($cert, $certPem);
            $keyPem = '';
            openssl_pkey_export($key, $keyPem, null, $options);
        } finally {
            @unlink($config);
        }

        $this->writeFile($this->leafCertPath($host), $certPem, 0644);
        $this->writeFile($this->leafKeyPath($host), $keyPem, 0600);

        $this->logger->debug("Sertifikat MITM diterbitkan untuk {$host}");
    }

    /** @return array<string,mixed> */
    private function keyOptions(string $config): array
    {
        return [
            'config' => $config,
            'digest_alg' => 'sha256',
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
    }

    private function caConfig(string $commonName): string
    {
        $cn = $this->iniEscape($commonName);

        return implode("\n", [
            '[ req ]',
            'distinguished_name = req_dn',
            'prompt = no',
            'default_bits = 2048',
            'default_md = sha256',
            'string_mask = utf8only',
            '',
            '[ req_dn ]',
            'CN = ' . $cn,
            'O = PHPProxy',
            'OU = Local Development',
            'C = ID',
            '',
            '[ v3_ca ]',
            'basicConstraints = critical, CA:TRUE',
            'keyUsage = critical, keyCertSign, cRLSign, digitalSignature',
            'subjectKeyIdentifier = hash',
            '',
        ]) . "\n";
    }

    private function leafConfig(string $host): string
    {
        $host = $this->iniEscape($host);
        $san = filter_var($host, FILTER_VALIDATE_IP) ? 'IP' : 'DNS';

        return implode("\n", [
            '[ req ]',
            'distinguished_name = req_dn',
            'prompt = no',
            'default_bits = 2048',
            'default_md = sha256',
            '',
            '[ req_dn ]',
            'CN = ' . $host,
            'O = PHPProxy MITM',
            '',
            '[ v3_leaf ]',
            'basicConstraints = critical, CA:FALSE',
            'keyUsage = critical, digitalSignature, keyEncipherment',
            'extendedKeyUsage = serverAuth',
            'subjectKeyIdentifier = hash',
            'authorityKeyIdentifier = keyid, issuer',
            'subjectAltName = ' . $san . ':' . $host,
            '',
        ]) . "\n";
    }

    private function writeTempConfig(string $content, string $prefix): string
    {
        $path = sprintf('%s/%s-%s.cnf', $this->workDir, $prefix, bin2hex(random_bytes(5)));
        $this->writeFile($path, $content, 0600);

        return $path;
    }

    private function iniEscape(string $value): string
    {
        return str_replace(['\\', "\n", "\r"], ['\\\\', '', ''], $value);
    }

    private function serial(): int
    {
        return random_int(1, 0x7FFFFFFF);
    }

    private function requireOpenssl(): void
    {
        if (!extension_loaded('openssl')) {
            throw new RuntimeException('Ekstensi openssl tidak tersedia; fitur MITM tidak bisa dipakai.');
        }
    }

    private function writeFile(string $path, string $content, int $mode): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (@file_put_contents($path, $content) === false) {
            throw new RuntimeException("Tidak bisa menulis file: {$path}");
        }
        @chmod($path, $mode);
    }

    private function opensslErrors(): string
    {
        $errors = [];
        while (($error = openssl_error_string()) !== false) {
            $errors[] = $error;
        }

        return $errors ? implode('; ', $errors) : 'tidak ada detail';
    }

    private function safeName(string $host): string
    {
        $host = strtolower(rtrim($host, '.'));
        $host = preg_replace('/[^a-z0-9._-]/', '_', $host) ?? 'unknown';

        return $host === '' ? 'unknown' : $host;
    }
}

// ---------------------------------------------------------------------------
// Session.php
// ---------------------------------------------------------------------------
abstract class Session
{
    /** @var resource|null */
    protected $client;

    protected ProxyServer $server;
    protected string $peer;
    protected ?string $authenticatedUser = null;
    protected float $createdAt;
    protected bool $closed = false;

    public function __construct($client, string $peer, ProxyServer $server)
    {
        $this->client = $client;
        $this->peer = $peer;
        $this->server = $server;
        $this->createdAt = microtime(true);

        stream_set_blocking($client, false);
    }

    abstract public function handle(): void;

    /**
     * Tulis seluruh data ke stream (menangani short-write & timeout).
     *
     * @param resource $stream
     */
    protected function writeAll($stream, string $data, float $timeout = 60.0): bool
    {
        $length = strlen($data);
        $written = 0;
        $deadline = microtime(true) + $timeout;

        while ($written < $length) {
            $n = @fwrite($stream, substr($data, $written, 65536));
            if ($n === false) {
                return false;
            }
            if ($n === 0) {
                $meta = stream_get_meta_data($stream);
                if (!empty($meta['eof'])) {
                    return false;
                }
                if (microtime(true) > $deadline) {
                    return false;
                }
                usleep(2000);
                continue;
            }
            $written += $n;
        }

        return true;
    }

    /**
     * Buka koneksi TCP ke target (atau lewat upstream proxy bila diset).
     *
     * @return array{0:resource|null,1:string} [stream, pesan error]
     */
    protected function openSocket(string $host, int $port, ?float $timeout = null): array
    {
        $timeout = $timeout ?? $this->server->config->connectTimeout;

        if ($this->server->config->upstream !== '') {
            return $this->openViaUpstream($host, $port, $timeout);
        }

        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            sprintf('tcp://%s:%d', $host, $port),
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT
        );

        if ($stream === false) {
            $reason = $errstr !== '' ? $errstr : 'koneksi ditolak';
            if ($errno !== 0) {
                $reason .= " (errno {$errno})";
            }

            return [null, $reason];
        }

        stream_set_blocking($stream, true);
        stream_set_timeout($stream, (int) max(1, $timeout));

        return [$stream, ''];
    }

    /**
     * Buka TLS ke host asli (sisi proxy -> server).
     *
     * Verifikasi sertifikat server aktif secara default. Bila PHP tidak punya
     * CA bundle (umum pada binary statis/minimal), verifikasi dilewati agar
     * proxy tetap berfungsi — bisa dipaksa lewat ~verifyUpstream~.
     *
     * @param resource $stream
     */
    protected function enableClientTls($stream, string $host): bool
    {
        stream_set_blocking($stream, true);

        $context = stream_context_get_options($stream)['ssl'] ?? [];
        $cafile = $context['cafile'] ?? $this->server->upstreamCaFile();

        $options = [
            'peer_name' => $host,
            'SNI_enabled' => true,
            'verify_peer' => $this->server->config->verifyUpstream,
            'verify_peer_name' => $this->server->config->verifyUpstream,
            'allow_self_signed' => !$this->server->config->verifyUpstream,
            'capture_peer_cert' => true,
        ];
        if ($cafile !== null && $cafile !== '' && is_file($cafile)) {
            $options['cafile'] = $cafile;
        }

        foreach ($options as $key => $value) {
            @stream_context_set_option($stream, 'ssl', $key, $value);
        }

        $ok = @stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if ($ok !== true) {
            // Coba sekali lagi tanpa verifikasi (mis. server self-signed lokal).
            if ($this->server->config->verifyUpstream) {
                return false;
            }
            @stream_context_set_option($stream, 'ssl', 'verify_peer', false);
            @stream_context_set_option($stream, 'ssl', 'verify_peer_name', false);
            $ok = @stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        }

        return $ok === true;
    }

    /** @return array{0:resource|null,1:string} */
    private function openViaUpstream(string $host, int $port, float $timeout): array
    {
        $upstream = Http::parseTarget($this->server->config->upstream, '', 'http');
        if ($upstream === null) {
            return [null, 'URL upstream proxy tidak valid'];
        }

        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client(
            sprintf('tcp://%s:%d', $upstream['host'], $upstream['port']),
            $errno,
            $errstr,
            $timeout
        );
        if ($sock === false) {
            return [null, "upstream {$upstream['host']}:{$upstream['port']} -> {$errstr}"];
        }

        stream_set_blocking($sock, true);
        stream_set_timeout($sock, (int) max(1, $timeout));

        if ($upstream['scheme'] === 'https') {
            if (!$this->enableClientTls($sock, $upstream['host'])) {
                @fclose($sock);

                return [null, 'TLS ke upstream proxy gagal'];
            }
        }

        $authority = $this->authority($host, $port);
        $request = "CONNECT {$authority} HTTP/1.1\r\nHost: {$authority}\r\n";
        if (isset($upstream['user'])) {
            $request .= 'Proxy-Authorization: Basic ' . base64_encode($upstream['user']) . "\r\n";
        }
        $request .= "\r\n";

        if (!$this->writeAll($sock, $request, $timeout)) {
            @fclose($sock);

            return [null, 'gagal menulis CONNECT ke upstream'];
        }

        $response = '';
        while (($pos = strpos($response, "\r\n\r\n")) === false) {
            $chunk = @fread($sock, 4096);
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($sock);
                if (!empty($meta['eof']) || !empty($meta['timed_out'])) {
                    @fclose($sock);

                    return [null, 'upstream tidak merespons CONNECT'];
                }
                usleep(1000);
                continue;
            }
            $response .= $chunk;
            if (strlen($response) > 32768) {
                @fclose($sock);

                return [null, 'respons CONNECT upstream terlalu besar'];
            }
        }

        if (!preg_match('#^HTTP/1\.\d\s+2\d\d#', $response)) {
            $line = strtok($response, "\r\n") ?: 'respons tidak dikenal';
            @fclose($sock);

            return [null, 'upstream menolak CONNECT: ' . $line];
        }

        return [$sock, ''];
    }

    protected function authority(string $host, int $port): string
    {
        $display = str_contains($host, ':') && $host[0] !== '[' ? '[' . $host . ']' : $host;

        return $port === 80 || $port === 443 ? $display : $display . ':' . $port;
    }

    protected function logDebug(string $message): void
    {
        $this->server->logger->debug("[{$this->peer}] {$message}");
    }

    protected function logInfo(string $message): void
    {
        $this->server->logger->info("[{$this->peer}] {$message}");
    }

    protected function logError(string $message): void
    {
        $this->server->logger->error("[{$this->peer}] {$message}");
    }

    protected function denyHttp(int $code, string $message): void
    {
        if (is_resource($this->client)) {
            $this->writeAll($this->client, Http::errorResponse($code, $message));
        }
        $this->server->metrics->errors++;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if (is_resource($this->client)) {
            @fclose($this->client);
        }
        $this->client = null;
    }

    public function peer(): string
    {
        return $this->peer;
    }
}

// ---------------------------------------------------------------------------
// HttpProxySession.php
// ---------------------------------------------------------------------------
final class HttpProxySession extends Session
{
    private HttpStreamParser $parser;
    private bool $closeAfter = false;

    /** Mode terminasi TLS (hasil CONNECT + MITM) untuk koneksi ini. */
    private bool $terminated = false;
    private string $terminatedHost = '';
    private int $terminatedPort = 0;

    public function __construct($client, string $peer, ProxyServer $server)
    {
        parent::__construct($client, $peer, $server);
        $this->parser = new HttpStreamParser($client, $server->config->idleTimeout);
    }

    public function handle(): void
    {
        $server = $this->server;

        try {
            while (!$this->closed && !$this->closeAfter) {
                $head = $this->parser->readHead();
                if ($head === null) {
                    return;
                }

                $parts = explode(' ', $head['start'], 3);
                if (count($parts) < 2) {
                    $this->denyHttp(400, 'Request line tidak valid: ' . $head['start']);

                    return;
                }

                $method = strtoupper($parts[0]);
                $target = $parts[1];
                $version = strtoupper($parts[2] ?? 'HTTP/1.1');
                if ($version !== 'HTTP/1.0' && $version !== 'HTTP/1.1') {
                    $version = 'HTTP/1.1';
                }
                $headers = $head['headers'];

                $server->metrics->httpRequests++;
                $server->metrics->noteMethod($method);

                // Health check hosting sering memanggil GET / atau /healthz
                // tanpa absolute-form & tanpa Host. Balas 200 supaya workload
                // tidak ditandai mati (httpReady: false).
                if ($method !== 'CONNECT' && $this->isLocalHealthRequest($method, $target, $headers)) {
                    $this->respondHealth($version);

                    return;
                }

                if (!$this->checkProxyAuth($headers)) {
                    $server->metrics->authFailures++;
                    $this->denyHttp(407, 'Autentikasi proxy diperlukan.', [
                        ['Proxy-Authenticate', 'Basic realm="PHPProxy", charset="UTF-8"'],
                    ]);

                    return;
                }

                if ($method === 'CONNECT') {
                    // Bila MITM aktif, koneksi tetap hidup dan loop lanjut
                    // memproses request HTTP di dalam tunnel TLS.
                    if (!$this->handleConnect($target)) {
                        return;
                    }
                    continue;
                }

                $dest = $this->resolveDestination($target, $headers);
                if ($dest === null) {
                    $this->denyHttp(400, 'Target request tidak valid: ' . $target);

                    return;
                }

                // Cegah proxy memanggil dirinya sendiri (loop): health check
                // hosting sering memakai GET / dengan Host = alamat kita.
                if ($this->isSelfDestination($dest)) {
                    $this->respondHealth($version);

                    return;
                }

                $this->exchange($dest, $method, $version, $headers);
            }
        } catch (ProtocolException $e) {
            $this->logDebug('Protokol: ' . $e->getMessage());
            $this->denyHttp($e->statusCode(), $e->getMessage());
        } catch (Throwable $e) {
            $this->logError('Sesi error: ' . $e->getMessage());
            $server->metrics->errors++;
        } finally {
            $this->close();
        }
    }

    /**
     * @param array<int,array{0:string,1:string}> $headers
     * @return array{scheme:string,host:string,port:int,path:string}|null
     */
    /**
     * Apakah ini permintaan health check lokal (bukan permintaan proxy)?
     * Hanya untuk path kesehatan yang jelas, agar tetap bisa memproksikan
     * path biasa bila klien memakai origin-form + Host.
     *
     * @param array<int,array{0:string,1:string}> $headers
     */
    private function isLocalHealthRequest(string $method, string $target, array $headers): bool
    {
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }
        // Request proxy sebenarnya memakai absolute-form.
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $target)) {
            return false;
        }
        $path = strtok($target, '?') ?: '/';

        return in_array($path, ['/healthz', '/health', '/ping', '/livez', '/readyz'], true);
    }

    /**
     * Apakah tujuan request ini adalah listener kita sendiri?
     * Mencegah rekursi tak terbatas pada GET / dengan Host = alamat proxy.
     *
     * @param array{scheme?:string,host?:string,port?:int,path?:string} $dest
     */
    private function isSelfDestination(array $dest): bool
    {
        $host = strtolower((string) ($dest['host'] ?? ''));
        $port = (int) ($dest['port'] ?? 0);
        if ($port <= 0) {
            return false;
        }

        $config = $this->server->config;
        $myPorts = array_values(array_filter([
            $config->httpPort,
            $config->socksPort,
            $config->proxyPort,
            $config->statusPort,
        ]));
        if (!in_array($port, $myPorts, true)) {
            return false;
        }

        if ($host === 'localhost' || $host === '::1' || $host === '[::1]'
            || $host === $config->listenHost || $host === '0.0.0.0'
        ) {
            return true;
        }

        // Alamat loopback (127.0.0.0/8).
        return str_starts_with($host, '127.');
    }

    private function respondHealth(string $version): void
    {
        if (!is_resource($this->client)) {
            return;
        }
        $body = '{"ok":true,"service":"phpproxy"}';
        $this->writeAll($this->client, "HTTP/1.1 200 OK\r\n"
            . "Content-Type: application/json\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n"
            . "Connection: close\r\n"
            . "Cache-Control: no-store\r\n"
            . "Server: PHPProxy\r\n\r\n"
            . $body);
        $this->closeAfter = true;
    }

    private function resolveDestination(string $target, array $headers): ?array
    {
        $hostHeader = Http::headerValue($headers, 'host') ?? '';

        if ($this->terminated) {
            // Di dalam tunnel MITM: target relatif, host/port tetap.
            $path = $target;
            if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $target)) {
                $parsed = Http::parseTarget($target);
                $path = $parsed['path'] ?? '/';
            }
            if ($path === '' || $path[0] !== '/') {
                $path = '/' . $path;
            }

            return [
                'scheme' => 'https',
                'host' => $this->terminatedHost,
                'port' => $this->terminatedPort,
                'path' => $path,
            ];
        }

        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $target)) {
            if ($hostHeader === '') {
                return null;
            }
            $target = 'http://' . $hostHeader . ($target === '' ? '/' : $target);
        }

        return Http::parseTarget($target, $hostHeader);
    }

    /**
     * @param array<int,array{0:string,1:string}> $headers
     */
    private function checkProxyAuth(array $headers): bool
    {
        $config = $this->server->config;
        if (!$config->authEnabled()) {
            return true;
        }

        // Di dalam tunnel MITM, autentikasi sudah dilakukan saat CONNECT.
        if ($this->terminated) {
            return true;
        }

        $value = Http::headerValue($headers, 'proxy-authorization');
        if ($value === null) {
            return $config->allowNoAuth();
        }

        if (preg_match('/^Basic\s+(\S+)$/i', $value, $m)) {
            $decoded = base64_decode($m[1], true);
            if ($decoded !== false && hash_equals($config->authHeaderValue(), $decoded)) {
                $this->authenticatedUser = $config->username;

                return true;
            }
        }

        return false;
    }

    /**
     * @return bool true bila koneksi masih dipakai (mode MITM), false bila selesai.
     */
    private function handleConnect(string $authority): bool
    {
        $server = $this->server;
        $dest = Http::parseTarget('https://' . $authority);
        if ($dest === null) {
            $this->denyHttp(400, 'Authority CONNECT tidak valid: ' . $authority);

            return false;
        }

        $host = $dest['host'];
        $port = $dest['port'];

        $server->metrics->connectTunnels++;
        $server->metrics->noteHost($host);

        if (!$server->isAllowed($host) || !$server->isAllowedPort($port)) {
            $server->metrics->denied++;
            $this->denyHttp(403, "Tujuan diblokir: {$host}:{$port}");

            return false;
        }

        if (!$this->writeAll($this->client, "HTTP/1.1 200 Connection Established\r\n"
            . 'Proxy-Agent: PHPProxy/' . Config::VERSION . "\r\n\r\n")) {
            return false;
        }

        if ($server->config->mitm && $server->mitmPortAllowed($port)) {
            // Intip byte pertama tanpa mengonsumsinya:
            // 0x16 = TLS handshake -> intercept; selain itu = tunnel biasa.
            $first = $this->peekFirstByte();
            if ($first === "\x16") {
                return $this->startMitm($host, $port);
            }
        }

        $this->tunnel($host, $port);

        return false;
    }

    /**
     * Intip byte pertama dari klien tanpa menghapusnya dari buffer socket.
     * Null bila tidak ada data dalam ~3 detik.
     */
    private function peekFirstByte(): ?string
    {
        $read = [$this->client];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, 3, 0);
        if (!$ready) {
            return null;
        }

        $peek = @stream_socket_recvfrom($this->client, 1, STREAM_PEEK);

        return ($peek === false || $peek === '') ? null : $peek;
    }

    /**
     * Tunnel buta byte-per-byte (TLS asli tetap ujung ke ujung).
     */
    private function tunnel(string $host, int $port): void
    {
        [$upstream, $error] = $this->openSocket($host, $port);
        if ($upstream === null) {
            // Status 200 sudah terlanjur dikirim; tutup koneksi saja.
            $this->logError("CONNECT {$host}:{$port} gagal: {$error}");

            return;
        }

        $this->server->noteUpstreamOpen();
        $this->logInfo("CONNECT {$host}:{$port} (tunnel)");

        $stats = $this->relay($this->parser, $upstream);
        @fclose($upstream);
        $this->server->noteUpstreamClose();

        $this->logInfo(sprintf(
            'CONNECT %s:%d ditutup (%s keluar, %s masuk)',
            $host,
            $port,
            Metrics::humanBytes($stats['c2s']),
            Metrics::humanBytes($stats['s2c'])
        ));

        $this->closeAfter = true;
    }

    /**
     * HTTPS interception: TLS handshake ke klien memakai sertifikat CA lokal.
     */
    private function startMitm(string $host, int $port): bool
    {
        $server = $this->server;
        $ca = $server->ca();
        if ($ca === null) {
            $this->logError('MITM tidak bisa aktif: CA tidak tersedia');

            return false;
        }

        try {
            $options = $ca->serverContextOptions($host);
        } catch (Throwable $e) {
            $this->logError('MITM sertifikat gagal: ' . $e->getMessage());

            return false;
        }

        foreach ($options['ssl'] as $key => $value) {
            @stream_context_set_option($this->client, 'ssl', $key, $value);
        }

        stream_set_timeout($this->client, (int) max(5, $server->config->connectTimeout));

        // Handshake bisa butuh beberapa putaran pada stream non-blocking.
        // Hanya aktifkan blocking sesaat, lalu kembalikan ke non-blocking.
        stream_set_blocking($this->client, true);
        $ok = @stream_socket_enable_crypto($this->client, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
        stream_set_blocking($this->client, false);

        if ($ok !== true) {
            $errors = [];
            while (($e = openssl_error_string()) !== false) {
                $errors[] = $e;
            }
            $this->logDebug("MITM {$host}: handshake TLS klien gagal" . ($errors ? ' (' . implode('; ', $errors) . ')' : ''));

            return false;
        }

        $server->metrics->mitmSessions++;
        $this->terminated = true;
        $this->terminatedHost = $host;
        $this->terminatedPort = $port;
        $this->parser = new HttpStreamParser($this->client, $server->config->idleTimeout);

        $this->logInfo("MITM {$host}: TLS siap, meneruskan HTTP");

        return true;
    }

    /**
     * Teruskan satu request HTTP ke target lalu salin respons kembali.
     *
     * @param array{scheme:string,host:string,port:int,path:string} $dest
     * @param array<int,array{0:string,1:string}> $headers
     */
    private function exchange(array $dest, string $method, string $version, array $headers): void
    {
        $server = $this->server;

        if (!$server->isAllowed($dest['host']) || !$server->isAllowedPort($dest['port'])) {
            $server->metrics->denied++;
            $this->denyHttp(403, "Tujuan diblokir: {$dest['host']}:{$dest['port']}");

            return;
        }

        $server->metrics->noteHost($dest['host']);

        $upgradeHeader = strtolower(Http::headerValue($headers, 'upgrade') ?? '');
        $connectionHeader = strtolower(Http::headerValue($headers, 'connection') ?? '');
        $isUpgrade = $upgradeHeader !== '' && str_contains($connectionHeader, 'upgrade');

        [$upstream, $error] = $this->openSocket($dest['host'], $dest['port']);
        if ($upstream === null) {
            $this->denyHttp(502, "Tidak bisa terhubung ke {$dest['host']}:{$dest['port']} — {$error}");

            return;
        }
        $server->noteUpstreamOpen();

        if ($dest['scheme'] === 'https' && !$this->enableClientTls($upstream, $dest['host'])) {
            @fclose($upstream);
            $server->noteUpstreamClose();
            $this->denyHttp(502, "TLS ke {$dest['host']} gagal");

            return;
        }

        $upstreamParser = new HttpStreamParser($upstream, 60);
        $expectContinue = str_contains(strtolower(Http::headerValue($headers, 'expect') ?? ''), '100-continue');

        if (!$this->writeRequestHead($upstream, $dest, $method, $headers)) {
            @fclose($upstream);
            $server->noteUpstreamClose();

            return;
        }

        $requestFramer = BodyFramer::forRequest($headers);
        $clientKeepAlive = $this->terminated ? true : Http::wantsKeepAlive($headers, $version);

        if ($expectContinue && !$requestFramer->isDone()) {
            $early = $this->waitForContinue($upstreamParser);
            if ($early !== null) {
                $this->writeAll($this->client, $early);
                @fclose($upstream);
                $server->noteUpstreamClose();
                $this->closeAfter = !$clientKeepAlive;

                return;
            }
            $this->writeAll($this->client, "HTTP/1.1 100 Continue\r\n\r\n");
        }

        if (!$this->pumpRequestBody($upstream, $requestFramer)) {
            @fclose($upstream);
            $server->noteUpstreamClose();

            return;
        }

        // ---- Respons ----
        [$startLine, $responseHeaders] = $this->readResponseHead($upstreamParser)
            ?? [null, null];
        if ($startLine === null || $responseHeaders === null) {
            @fclose($upstream);
            $server->noteUpstreamClose();
            $this->denyHttp(502, "Server {$dest['host']} tidak mengirim respons");

            return;
        }

        $status = (int) (explode(' ', $startLine, 3)[1] ?? 0);

        if ($isUpgrade && $status === 101) {
            // Ubah koneksi menjadi tunnel dua arah (WebSocket dll).
            $early = $upstreamParser->buffered();
            $this->writeAll($this->client, Http::build($startLine, $responseHeaders, $early));
            $this->logInfo("Upgrade {$dest['host']}{$dest['path']} -> 101");

            $stats = $this->relay($this->parser, $upstream, $early);
            @fclose($upstream);
            $server->noteUpstreamClose();
            $this->closeAfter = true;

            return;
        }

        // Header respons: buang hop-by-hop, pertahankan framing body
        // (Content-Length / Transfer-Encoding: chunked) apa adanya.
        $outHeaders = Http::filterHeaders(
            $responseHeaders,
            static function (string $name, string $value): bool {
                $lower = strtolower($name);
                if ($lower === 'transfer-encoding') {
                    return true;
                }

                return !Http::isHopByHop($name);
            }
        );
        Http::setHeader($outHeaders, 'Connection', $clientKeepAlive ? 'keep-alive' : 'close');

        $responseFramer = BodyFramer::forResponse($responseHeaders, $method, $status);
        if (!$this->writeAll($this->client, Http::build($startLine, $outHeaders))) {
            @fclose($upstream);
            $server->noteUpstreamClose();

            return;
        }

        $ok = $this->pumpResponseBody($upstreamParser, $responseFramer);

        @fclose($upstream);
        $server->noteUpstreamClose();

        $this->logInfo(sprintf('%s %s%s -> %d', $method, $dest['host'], $dest['path'], $status));

        if (!$clientKeepAlive || !$ok || $responseFramer->mode() === BodyFramer::CLOSE) {
            $this->closeAfter = true;
        }
    }

    /**
     * Tulis request-line + header ke server tujuan.
     *
     * @param array{scheme:string,host:string,port:int,path:string} $dest
     * @param array<int,array{0:string,1:string}> $headers
     */
    private function writeRequestHead($upstream, array $dest, string $method, array $headers): bool
    {
        $out = [];
        foreach ($headers as [$name, $value]) {
            $lower = strtolower($name);
            if (in_array($lower, ['proxy-authorization', 'proxy-connection', 'connection', 'keep-alive'], true)) {
                continue;
            }
            $out[] = [$name, Http::sanitizeHeaderValue($value)];
        }

        Http::setHeader($out, 'Host', Http::hostHeaderValue($dest['host'], $dest['port'], $dest['scheme']));
        $out[] = ['Connection', 'keep-alive'];

        $authority = Http::hostHeaderValue($dest['host'], $dest['port'], $dest['scheme']);
        $path = $dest['path'];
        $target = $path;

        if ($this->server->config->upstream !== '' && !$this->terminated) {
            $target = $dest['scheme'] . '://' . $authority . $path;
        }

        return $this->writeAll($upstream, Http::build($method . ' ' . $target . ' HTTP/1.1', $out));
    }

    /**
     * Salin body request dari klien ke upstream sesuai framing.
     */
    private function pumpRequestBody($upstream, BodyFramer $framer): bool
    {
        if ($framer->isDone()) {
            return true;
        }

        if ($framer->mode() === BodyFramer::CLOSE) {
            while (($chunk = $this->parser->readRaw(65536)) !== null) {
                if (!$this->writeAll($upstream, $chunk)) {
                    return false;
                }
            }

            return true;
        }

        while (!$framer->isDone()) {
            $chunk = $this->parser->readRaw(65536);
            if ($chunk === null) {
                return false;
            }

            [$forward, $leftover] = $framer->feed($chunk);
            if ($forward !== '' && !$this->writeAll($upstream, $forward)) {
                return false;
            }
            if ($leftover !== '') {
                $this->parser->prepend($leftover);
            }
        }

        return true;
    }

    /**
     * Salin body respons dari upstream ke klien sesuai framing.
     */
    private function pumpResponseBody(HttpStreamParser $upstreamParser, BodyFramer $framer): bool
    {
        if ($framer->isDone()) {
            // Body kosong, tapi sisa buffer bisa berisi pesan berikutnya? Simpan.
            return true;
        }

        if ($framer->mode() === BodyFramer::CLOSE) {
            while (($chunk = $upstreamParser->readRaw(65536)) !== null) {
                if (!$this->writeAll($this->client, $chunk)) {
                    return false;
                }
                $this->server->metrics->bytesToClients += strlen($chunk);
            }

            return true;
        }

        while (!$framer->isDone()) {
            $chunk = $upstreamParser->readRaw(65536);
            if ($chunk === null) {
                return false;
            }

            [$forward] = $framer->feed($chunk);
            if ($forward !== '' && !$this->writeAll($this->client, $forward)) {
                return false;
            }
            $this->server->metrics->bytesToClients += strlen($forward);
        }

        return true;
    }

    /**
     * Baca header respons akhir (melewati 1xx selain 101).
     *
     * @return array{0:string,1:array<int,array{0:string,1:string}>}|null
     */
    private function readResponseHead(HttpStreamParser $parser): ?array
    {
        stream_set_timeout($parser->stream(), 30);

        while (true) {
            $head = $parser->readHead();
            if ($head === null) {
                return null;
            }

            $startLine = $head['start'];
            $status = (int) (explode(' ', $startLine, 3)[1] ?? 0);
            if ($status >= 100 && $status < 200 && $status !== 101) {
                continue;
            }

            return [$startLine, $head['headers']];
        }
    }

    /**
     * Tunggu 100-continue; null berarti lanjut kirim body.
     */
    private function waitForContinue(HttpStreamParser $parser): ?string
    {
        $deadline = microtime(true) + 2.0;

        while (microtime(true) < $deadline) {
            if (str_contains($parser->buffered(), "\r\n\r\n")) {
                break;
            }
            $chunk = $parser->readRaw(4096, 0.5);
            if ($chunk === null) {
                if ($parser->buffered() === '') {
                    return null;
                }
                break;
            }
        }

        $head = $parser->readHead();
        if ($head === null) {
            return null;
        }

        $status = (int) (explode(' ', $head['start'], 3)[1] ?? 0);
        if ($status === 100) {
            return null;
        }

        return Http::build($head['start'], $head['headers'], $parser->buffered());
    }

    /**
     * Relay dua arah antara parser klien dan stream upstream (tunnel).
     *
     * @return array{c2s:int,s2c:int}
     */
    private function relay(HttpStreamParser $clientParser, $upstream, string $initialToClient = ''): array
    {
        $stats = ['c2s' => 0, 's2c' => 0];
        $idle = (float) $this->server->config->idleTimeout;
        $lastActivity = microtime(true);
        $client = $this->client;

        // Byte yang sudah terbaca dari klien tapi belum diteruskan.
        while ($clientParser->hasBuffered()) {
            $pending = $clientParser->readRaw(65536);
            if ($pending === null || $pending === '') {
                break;
            }
            if (!$this->writeAll($upstream, $pending)) {
                return $stats;
            }
            $stats['c2s'] += strlen($pending);
            $this->server->metrics->bytesFromClients += strlen($pending);
        }

        if ($initialToClient !== '') {
            if (!$this->writeAll($client, $initialToClient)) {
                return $stats;
            }
            $stats['s2c'] += strlen($initialToClient);
            $this->server->metrics->bytesToClients += strlen($initialToClient);
        }

        while (true) {
            $read = [$client, $upstream];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 1, 0);
            if ($ready === false) {
                break;
            }
            if ($ready === 0) {
                if (microtime(true) - $lastActivity > $idle) {
                    $this->logDebug('Tunnel idle timeout');

                    break;
                }
                continue;
            }

            foreach ($read as $stream) {
                $chunk = @fread($stream, 65536);
                if ($chunk === false) {
                    return $stats;
                }
                if ($chunk === '') {
                    $meta = stream_get_meta_data($stream);
                    if (!empty($meta['eof'])) {
                        $other = $stream === $client ? $upstream : $client;
                        @stream_socket_shutdown($other, STREAM_SHUT_WR);

                        return $stats;
                    }
                    continue;
                }

                $target = $stream === $client ? $upstream : $client;
                if (!$this->writeAll($target, $chunk)) {
                    return $stats;
                }

                if ($stream === $client) {
                    $stats['c2s'] += strlen($chunk);
                    $this->server->metrics->bytesFromClients += strlen($chunk);
                } else {
                    $stats['s2c'] += strlen($chunk);
                    $this->server->metrics->bytesToClients += strlen($chunk);
                }
                $lastActivity = microtime(true);
            }
        }

        return $stats;
    }
}

// ---------------------------------------------------------------------------
// Socks5Session.php
// ---------------------------------------------------------------------------
final class Socks5Session extends Session
{
    private const VERSION = 0x05;

    private const METHOD_NO_AUTH = 0x00;
    private const METHOD_USERPASS = 0x02;
    private const METHOD_NONE = 0xFF;

    private const CMD_CONNECT = 0x01;
    private const CMD_BIND = 0x02;
    private const CMD_UDP = 0x03;

    private const ATYP_IPV4 = 0x01;
    private const ATYP_DOMAIN = 0x03;
    private const ATYP_IPV6 = 0x04;

    private const REP_SUCCESS = 0x00;
    private const REP_GENERAL_FAILURE = 0x01;
    private const REP_NOT_ALLOWED = 0x02;
    private const REP_NETWORK_UNREACHABLE = 0x03;
    private const REP_HOST_UNREACHABLE = 0x04;
    private const REP_CONNECTION_REFUSED = 0x05;
    private const REP_TTL_EXPIRED = 0x06;
    private const REP_COMMAND_UNSUPPORTED = 0x07;
    private const REP_ADDRESS_UNSUPPORTED = 0x08;

    private string $buffer = '';

    public function handle(): void
    {
        try {
            $this->negotiate();
        } catch (ProtocolException $e) {
            $this->logDebug('SOCKS: ' . $e->getMessage());
            $this->close();
        } catch (Throwable $e) {
            $this->logError('SOCKS error: ' . $e->getMessage());
            $this->server->metrics->errors++;
            $this->close();
        }
    }

    private function negotiate(): void
    {
        // --- Sapaan klien: VER, NMETHODS, METHODS[] ---
        $header = $this->readBytes(2);
        $version = ord($header[0]);
        $methodCount = ord($header[1]);

        if ($version !== self::VERSION || $methodCount === 0) {
            // Bukan SOCKS5 (atau klien nakal): tolak dengan 0xFF.
            $this->write(chr(self::VERSION) . chr(self::METHOD_NONE));

            return;
        }

        $methods = $this->readBytes($methodCount);

        $config = $this->server->config;
        $offeredNoAuth = str_contains($methods, chr(self::METHOD_NO_AUTH));
        $offeredUserPass = str_contains($methods, chr(self::METHOD_USERPASS));

        if ($config->requireAuth) {
            $chosen = self::METHOD_USERPASS;
            if (!$offeredUserPass) {
                $this->write(chr(self::VERSION) . chr(self::METHOD_NONE));
                $this->logDebug('SOCKS: klien tidak mendukung user/pass');

                return;
            }
        } elseif ($config->authEnabled() && $offeredUserPass) {
            // Kredensial tersedia & klien mendukung -> minta autentikasi.
            $chosen = self::METHOD_USERPASS;
        } elseif ($offeredNoAuth) {
            $chosen = self::METHOD_NO_AUTH;
        } else {
            $this->write(chr(self::VERSION) . chr(self::METHOD_NONE));

            return;
        }

        $this->write(chr(self::VERSION) . chr($chosen));

        if ($chosen === self::METHOD_USERPASS && !$this->authenticate()) {
            $this->server->metrics->authFailures++;
            $this->logDebug('SOCKS: autentikasi gagal');

            return;
        }

        // --- Permintaan ---
        $request = $this->readBytes(4);
        if ($request[0] !== chr(self::VERSION)) {
            return;
        }

        $command = ord($request[1]);
        $addressType = ord($request[3]);

        $host = '';
        $port = 0;

        switch ($addressType) {
            case self::ATYP_IPV4:
                $raw = $this->readBytes(4);
                $host = inet_ntop($raw) ?: '';
                break;
            case self::ATYP_IPV6:
                $raw = $this->readBytes(16);
                $host = inet_ntop($raw) ?: '';
                break;
            case self::ATYP_DOMAIN:
                $length = ord($this->readBytes(1));
                $host = rtrim($this->readBytes($length), '.');
                break;
            default:
                $this->reply(self::REP_ADDRESS_UNSUPPORTED);

                return;
        }

        $portBytes = $this->readBytes(2);
        $port = (ord($portBytes[0]) << 8) | ord($portBytes[1]);

        if ($host === '' || $port < 1) {
            $this->reply(self::REP_GENERAL_FAILURE);

            return;
        }

        $this->server->metrics->noteHost($host);

        if ($command !== self::CMD_CONNECT) {
            $this->reply(self::REP_COMMAND_UNSUPPORTED);
            $this->logDebug("SOCKS: perintah {$command} tidak didukung");

            return;
        }

        if (!$this->server->isAllowed($host) || !$this->server->isAllowedPort($port)) {
            $this->server->metrics->denied++;
            $this->reply(self::REP_NOT_ALLOWED);
            $this->logInfo("SOCKS: blokir {$host}:{$port}");

            return;
        }

        [$upstream, $error] = $this->openSocket($host, $port);
        if ($upstream === null) {
            $this->reply(self::REP_HOST_UNREACHABLE);
            $this->logInfo("SOCKS: gagal ke {$host}:{$port} — {$error}");

            return;
        }

        $this->server->noteUpstreamOpen();
        $this->reply(self::REP_SUCCESS);
        $this->logInfo("SOCKS CONNECT {$host}:{$port}");

        $stats = $this->relay($upstream);
        @fclose($upstream);
        $this->server->noteUpstreamClose();

        $this->logInfo(sprintf(
            'SOCKS %s:%d ditutup (%s keluar, %s masuk)',
            $host,
            $port,
            Metrics::humanBytes($stats['upstream']),
            Metrics::humanBytes($stats['downstream'])
        ));

        $this->close();
    }

    private function authenticate(): bool
    {
        $version = $this->readBytes(1);
        if ($version !== "\x01") {
            return false;
        }

        $userLength = ord($this->readBytes(1));
        $username = $this->readBytes($userLength);
        $passLength = ord($this->readBytes(1));
        $password = $this->readBytes($passLength);

        $ok = hash_equals($this->server->config->username, $username)
            && hash_equals($this->server->config->password, $password);

        $this->write("\x01" . ($ok ? "\x00" : "\x01"));
        if ($ok) {
            $this->authenticatedUser = $username;
        }

        return $ok;
    }

    /**
     * Kirim balasan SOCKS5 (BND.ADDR 0.0.0.0:0 cukup untuk klien).
     */
    private function reply(int $code): void
    {
        $this->write(chr(self::VERSION) . chr($code) . chr(0x00) . chr(self::ATYP_IPV4) . "\x00\x00\x00\x00\x00\x00");
    }

    /**
     * @return array{upstream:int,downstream:int}
     */
    private function relay($upstream): array
    {
        $stats = ['upstream' => 0, 'downstream' => 0];
        $idle = (float) $this->server->config->idleTimeout;
        $lastActivity = microtime(true);

        // Kirim sisa data yang sudah terbaca bersama paket request.
        if ($this->buffer !== '') {
            $pending = $this->buffer;
            $this->buffer = '';
            if (!$this->writeAll($upstream, $pending)) {
                return $stats;
            }
            $stats['upstream'] += strlen($pending);
        }

        while (true) {
            $read = [$this->client, $upstream];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 1, 0);
            if ($ready === false) {
                break;
            }
            if ($ready === 0) {
                if (microtime(true) - $lastActivity > $idle) {
                    break;
                }
                continue;
            }

            foreach ($read as $stream) {
                $chunk = @fread($stream, 65536);
                if ($chunk === false) {
                    return $stats;
                }
                if ($chunk === '') {
                    $meta = stream_get_meta_data($stream);
                    if (!empty($meta['eof'])) {
                        $other = $stream === $this->client ? $upstream : $this->client;
                        @stream_socket_shutdown($other, STREAM_SHUT_WR);

                        return $stats;
                    }
                    continue;
                }

                if ($stream === $this->client) {
                    if (!$this->writeAll($upstream, $chunk)) {
                        return $stats;
                    }
                    $stats['upstream'] += strlen($chunk);
                    $this->server->metrics->bytesFromClients += strlen($chunk);
                } else {
                    if (!$this->writeAll($this->client, $chunk)) {
                        return $stats;
                    }
                    $stats['downstream'] += strlen($chunk);
                    $this->server->metrics->bytesToClients += strlen($chunk);
                }
                $lastActivity = microtime(true);
            }
        }

        return $stats;
    }

    private function readBytes(int $count): string
    {
        $deadline = microtime(true) + $this->server->config->idleTimeout;

        while (strlen($this->buffer) < $count) {
            $chunk = @fread($this->client, 8192);
            if ($chunk === false) {
                throw new ProtocolException('Koneksi SOCKS terputus');
            }
            if ($chunk !== '') {
                $this->buffer .= $chunk;
                if (strlen($this->buffer) > 65536) {
                    throw new ProtocolException('Data SOCKS terlalu besar sebelum handshake');
                }
                continue;
            }

            $meta = stream_get_meta_data($this->client);
            if (!empty($meta['eof'])) {
                throw new ProtocolException('Klien SOCKS menutup koneksi');
            }
            if (microtime(true) > $deadline) {
                throw new ProtocolException('Timeout handshake SOCKS');
            }
            usleep(2000);
        }

        $out = substr($this->buffer, 0, $count);
        $this->buffer = substr($this->buffer, $count);

        return $out;
    }

    private function write(string $data): void
    {
        $this->writeAll($this->client, $data);
    }
}

// ---------------------------------------------------------------------------
// StatusSession.php
// ---------------------------------------------------------------------------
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

// ---------------------------------------------------------------------------
// ProxyServer.php
// ---------------------------------------------------------------------------
final class ProxyServer
{
    public Config $config;
    public Logger $logger;
    public Metrics $metrics;

    /** @var array<int,array<string,mixed>> */
    private array $listeners = [];

    /** @var array<int,Session> */
    private array $sessions = [];

    /** @var array<int,string>|null */
    private ?array $allowedHosts = null;

    /** @var array<int,int>|null */
    private ?array $deniedPorts = null;

    private ?CertificateAuthority $ca = null;

    private bool $running = false;
    private int $sessionSeq = 0;

    /** Jumlah koneksi upstream TCP yang sedang terbuka. */
    private int $upstreamOpen = 0;

    public function __construct(Config $config, ?Logger $logger = null)
    {
        $this->config = $config;
        $this->logger = $logger ?? new Logger(
            Logger::levelFromString($config->logLevel),
            true,
            $config->logFile !== '' ? $config->logFile : null
        );
        $this->metrics = new Metrics();

        if ($config->mitm) {
            $paths = Paths::fromBase($config->dataDir);
            $this->ca = new CertificateAuthority($paths->caDir(), $paths->cache() . '/certs', $this->logger);
        }
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function ca(): ?CertificateAuthority
    {
        return $this->ca;
    }

    public function enableMitm(bool $enabled): void
    {
        $this->config->mitm = $enabled;
        if ($enabled && $this->ca === null) {
            $paths = Paths::fromBase($this->config->dataDir);
            $this->ca = new CertificateAuthority($paths->caDir(), $paths->cache() . '/certs', $this->logger);
        }
    }

    /**
     * @param array<int,string> $hosts
     * @param array<int,int> $deniedPorts
     */
    public function setFilters(array $hosts, array $deniedPorts): void
    {
        $this->allowedHosts = $hosts ? array_values($hosts) : null;
        $this->deniedPorts = $deniedPorts ? array_values($deniedPorts) : null;
    }

    public function isAllowed(string $host): bool
    {
        if ($this->allowedHosts === null) {
            return true;
        }

        $host = strtolower($host);
        foreach ($this->allowedHosts as $pattern) {
            $pattern = strtolower(trim($pattern));
            if ($pattern === '') {
                continue;
            }
            if ($pattern === '*' || $host === $pattern) {
                return true;
            }
            if (str_starts_with($pattern, '*.')) {
                $suffix = substr($pattern, 1); // ".example.com"
                if (str_ends_with($host, $suffix) || $host === substr($suffix, 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Cari CA bundle untuk verifikasi TLS ke server asli.
     */
    public function upstreamCaFile(): ?string
    {
        if ($this->config->caFile !== '' && is_file($this->config->caFile)) {
            return $this->config->caFile;
        }

        $env = getenv('SSL_CERT_FILE');
        if (is_string($env) && $env !== '' && is_file($env)) {
            return $env;
        }

        foreach ([
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/cert.pem',
            '/usr/local/etc/openssl/cert.pem',
            '/system/etc/security/cacerts',
        ] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** Apakah port ini boleh di-intercept (MITM)? */
    public function mitmPortAllowed(int $port): bool
    {
        $spec = trim($this->config->mitmPorts);
        if ($spec === '' || $spec === '*') {
            return true;
        }

        foreach (explode(',', $spec) as $item) {
            if ((int) trim($item) === $port) {
                return true;
            }
        }

        return false;
    }

    public function isAllowedPort(int $port): bool
    {
        if ($this->deniedPorts === null) {
            return true;
        }

        return !in_array($port, $this->deniedPorts, true);
    }

    /**
     * Buka semua listener.
     */
    public function start(): void
    {
        $config = $this->config;
        $this->running = true;

        if ($config->allow !== '' || $config->denyPort !== '') {
            $this->logger->info(sprintf(
                'Filter aktif — allow: %s · deny-port: %s',
                $config->allow !== '' ? $config->allow : '(semua)',
                $config->denyPort !== '' ? $config->denyPort : '(tidak ada)'
            ));
        }
        $this->metrics->connectionsActive = 0;

        $this->openListener('http', $config->httpPort, 'http');
        if ($config->socksPort > 0) {
            $this->openListener('socks', $config->socksPort, 'socks');
        }
        if ($config->proxyPort > 0) {
            $this->openListener('proxy', $config->proxyPort, 'http');
        }
        if ($config->statusPort > 0) {
            $this->openListener('status', $config->statusPort, 'status');
        }

        if (!$this->listeners) {
            throw new RuntimeException('Tidak ada listener yang aktif.');
        }

        $this->writePidFile();
        $this->installSignals();

        $this->logger->info(sprintf(
            'PHPProxy %s siap — %d listener aktif',
            Config::VERSION,
            count($this->listeners)
        ));

        foreach ($this->listeners as $key => $listener) {
            $this->logger->info(sprintf(
                '  %-6s %s:%d',
                strtoupper($listener['kind']),
                $listener['bindHost'],
                $listener['port']
            ));
        }

        if ($config->mitm && $this->ca !== null) {
            $this->ca->ensure();
            $this->logger->info('MITM aktif — sertifikat CA: ' . $this->ca->caCertPath());
        }
    }

    /**
     * Buka semua listener lalu jalankan loop sampai stop() dipanggil.
     */
    public function run(): void
    {
        $this->start();

        while ($this->running) {
            $this->tick();
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
        }

        $this->shutdown();
    }

    private function openListener(string $key, int $port, string $kind): void
    {
        $address = sprintf('tcp://%s:%d', $this->config->listenHost, $port);
        $errno = 0;
        $errstr = '';
        $context = stream_context_create(['socket' => ['so_reuseaddr' => true, 'backlog' => 128]]);
        $server = @stream_socket_server(
            $address,
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $context
        );

        if ($server === false) {
            $this->logger->error("Gagal listen di {$address}: {$errstr} (errno {$errno})");
            if ($key === 'http') {
                throw new RuntimeException("Port HTTP {$port} tidak bisa dipakai: {$errstr}");
            }

            return;
        }

        stream_set_blocking($server, false);
        $this->listeners[$key] = [
            'stream' => $server,
            'kind' => $kind,
            'port' => $port,
            'bindHost' => $this->config->listenHost,
        ];
    }

    /**
     * Jalankan event loop. Setiap koneksi ditangani sampai selesai sebelum
     * listener diperiksa lagi (model sederhana & portabel ala PHP CLI).
     */
    private function tick(): void
    {
        $read = [];
        foreach ($this->listeners as $key => $listener) {
            $read[$key] = $listener['stream'];
        }

        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, 1, 0);
        if ($ready === false) {
            usleep(10000);

            return;
        }
        if ($ready === 0) {
            return;
        }

        foreach ($read as $key => $stream) {
            if (isset($this->listeners[$key])) {
                $this->acceptConnection($key, $stream);
            }
        }
    }

    private function acceptConnection(string $key, $server): void
    {
        $peer = '';
        $client = @stream_socket_accept($server, 0, $peer);
        if ($client === false) {
            return;
        }

        $this->metrics->connectionsTotal++;
        $this->metrics->connectionsActive++;

        if (count($this->sessions) >= $this->config->maxConnections) {
            @fwrite($client, "HTTP/1.1 503 Service Unavailable\r\nRetry-After: 1\r\n"
                . "Content-Length: 0\r\nConnection: close\r\n\r\n");
            @fclose($client);
            $this->metrics->connectionsActive--;
            $this->metrics->errors++;
            $this->logger->warn("Batas koneksi ({$this->config->maxConnections}) tercapai, menolak {$peer}");

            return;
        }

        stream_set_blocking($client, true);
        stream_set_timeout($client, (int) $this->config->connectTimeout);
        @stream_set_read_buffer($client, 0);
        @stream_set_write_buffer($client, 0);

        $kind = $this->listeners[$key]['kind'] ?? 'http';
        $id = ++$this->sessionSeq;

        try {
            switch ($kind) {
                case 'socks':
                    $session = new Socks5Session($client, $peer, $this);
                    $this->metrics->socksConnections++;
                    break;
                case 'status':
                    $session = new StatusSession($client, $peer, $this);
                    break;
                default:
                    $session = new HttpProxySession($client, $peer, $this);
                    break;
            }

            $this->sessions[$id] = $session;
            $session->handle();
        } catch (Throwable $e) {
            $this->logger->error('Koneksi error: ' . $e->getMessage());
            @fclose($client);
            $this->metrics->errors++;
        } finally {
            unset($this->sessions[$id]);
            $this->metrics->connectionsActive = max(0, $this->metrics->connectionsActive - 1);
        }
    }

    /** Catat koneksi upstream baru (indikator beban). */
    public function noteUpstreamOpen(): void
    {
        $this->upstreamOpen++;
    }

    public function noteUpstreamClose(): void
    {
        $this->upstreamOpen = max(0, $this->upstreamOpen - 1);
    }

    public function openUpstreams(): int
    {
        return $this->upstreamOpen;
    }

    public function running(): bool
    {
        return $this->running;
    }

    public function stop(): void
    {
        $this->running = false;
    }

    private function installSignals(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }

        $handler = function (int $signal): void {
            $this->logger->info('Menerima signal ' . $signal . ', berhenti...');
            $this->stop();
        };

        pcntl_signal(SIGINT, $handler);
        pcntl_signal(SIGTERM, $handler);
        if (defined('SIGQUIT')) {
            pcntl_signal(SIGQUIT, $handler);
        }
    }

    private function shutdown(): void
    {
        $this->logger->info('Menutup semua koneksi...');
        foreach ($this->sessions as $session) {
            $session->close();
        }
        $this->sessions = [];

        foreach ($this->listeners as $listener) {
            if (is_resource($listener['stream'])) {
                @fclose($listener['stream']);
            }
        }
        $this->listeners = [];

        $this->removePidFile();
        $this->logger->info('PHPProxy berhenti.');
    }

    private function writePidFile(): void
    {
        // Simpan PID di direktori data konfigurasi DAN di lokasi state
        // (umumnya ./data) supaya `status`/`stop` menemukannya dari direktori
        // kerja mana pun.
        $targets = array_unique([
            $this->config->pidFile(),
            Config::pidFileFor(dirname(Config::stateFile())),
        ]);

        foreach ($targets as $file) {
            $dir = dirname($file);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents($file, (string) getmypid());
        }
        $this->config->saveRuntimeState();

        // state.json cadangan di lokasi state, bila berbeda.
        $stateFile = Config::stateFile();
        $primary = rtrim($this->config->dataDir, '/') . '/state.json';
        if ($stateFile !== $primary) {
            $dir = dirname($stateFile);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @copy($primary, $stateFile);
        }
    }

    private function removePidFile(): void
    {
        foreach ([$this->config->pidFile(), Config::pidFileFor(dirname(Config::stateFile()))] as $file) {
            if (is_file($file) && (int) @file_get_contents($file) === getmypid()) {
                @unlink($file);
            }
        }

        foreach ([rtrim($this->config->dataDir, '/') . '/state.json', Config::stateFile()] as $stateFile) {
            if (!is_file($stateFile)) {
                continue;
            }
            $data = json_decode((string) @file_get_contents($stateFile), true);
            if (is_array($data) && (int) ($data['pid'] ?? 0) === getmypid()) {
                @unlink($stateFile);
            }
        }
    }
}

// ---------------------------------------------------------------------------
// Cli.php
// ---------------------------------------------------------------------------
final class Cli
{
    private const BANNER = "    ____  __  __ ____            _\n"
        . "   |  _ \\|  \\/  |  _ \\ _ __ ___ | |__  _   _\n"
        . "   | |_) | |\\/| | |_) | '__/ _ \\| '_ \\| | | |\n"
        . "   |  __/| |  | |  __/| | | (_) | |_) | |_| |\n"
        . "   |_|   |_|  |_|_|   |_|  \\___/|_.__/ \\__, |\n"
        . "   ------------------------------------|___/\n"
        . "   Proxy HTTP + SOCKS5 dalam PHP murni (tanpa dependensi)";

    /** @var resource */
    private $stdout;

    /** @var resource */
    private $stderr;

    public function __construct()
    {
        $this->stdout = defined('STDOUT') ? STDOUT : fopen('php://stdout', 'wb');
        $this->stderr = defined('STDERR') ? STDERR : fopen('php://stderr', 'wb');
    }

    /**
     * @param array<int,string> $argv
     */
    public function run(array $argv): int
    {
        $args = array_slice($argv, 1);
        if ($args === []) {
            $this->printHelp();
            $this->printStatus();

            return 0;
        }

        $command = strtolower($args[0]);
        $rest = array_slice($args, 1);

        switch ($command) {
            case 'up':
            case 'start':
            case 'serve':
            case 'run':
                return $this->commandUp($rest, $command);

            case 'stop':
                return $this->commandStop();

            case 'restart':
                $command = $this->commandStop(true);
                // commandStop bisa menemukan PID yang PID-nya sudah mati; jangan
                // menggantung menunggu. Tetap lanjut menyalakan ulang.
                unset($command);

                return $this->commandUp($rest, 'start');

            case 'status':
                return $this->commandStatus();

            case 'ca':
            case 'cert':
                return $this->commandCa($rest);

            case 'test':
                return $this->commandTest();

            case 'help':
            case '--help':
            case '-h':
                $this->printHelp();

                return 0;

            case 'version':
            case '--version':
            case '-v':
                $this->out('PHPProxy ' . Config::VERSION . ' (PHP ' . PHP_VERSION . ')');

                return 0;
        }

        // Opsi tanpa subcommand: "php proxy.php --port 9090" dianggap "up".
        if (str_starts_with($command, '-')) {
            return $this->commandUp($args, 'up');
        }

        $this->err("Perintah tidak dikenal: {$command}");
        $this->out('Jalankan "php bin/proxy.php help" untuk daftar perintah.');

        return 2;
    }

    /**
     * @param array<int,string> $args
     */
    private function commandUp(array $args, string $command): int
    {
        $options = $this->parseOptions($args);

        if (isset($options['help'])) {
            $this->printHelp();

            return 0;
        }

        $needsDaemon = isset($options['daemon']) || $command === 'start';

        try {
            $config = Config::load($options);
        } catch (Throwable $e) {
            $this->err('Konfigurasi tidak valid: ' . $e->getMessage());

            return 2;
        }

        // Hanya tolak bila PID yang tercatat memang masih hidup. Bila data dir
        // eksplisit dipakai bersama beberapa instance (mis. tes), instance baru
        // boleh jalan selama port-nya berbeda — konflik port akan dilaporkan
        // oleh listener.
        $existing = $this->readPid();
        if ($existing !== null) {
            $state = $this->explicitDataDir() !== null
                ? Config::loadStateFileFor((string) $this->explicitDataDir())
                : Config::loadStateFile();
            $samePorts = (int) ($state['httpPort'] ?? 0) === $config->httpPort
                && (int) ($state['socksPort'] ?? 0) === $config->socksPort
                && (int) ($state['statusPort'] ?? 0) === $config->statusPort;

            if ($this->explicitDataDir() === null || $samePorts) {
                $this->err("PHPProxy sepertinya sudah berjalan (PID {$existing}). Gunakan \"stop\" atau \"restart\".");

                return 1;
            }
        }

        if ($needsDaemon && !$this->canDaemonize()) {
            // Umum di container/Pterodactyl: pcntl/posix tidak tersedia.
            if (getenv('PHPPROXY_FOREGROUND_FALLBACK') === '0') {
                $this->err('Mode daemon membutuhkan ekstensi pcntl+posix. Jalankan "up" di foreground.');

                return 1;
            }
            $this->out('[info] pcntl+posix tidak tersedia — berjalan di foreground (bukan daemon).');
            $needsDaemon = false;
        }

        if ($needsDaemon) {
            return $this->daemonize($config);
        }

        // Tolak jalan sebagai open proxy: listen publik tanpa kredensial.
        // Lingkungan uji (biasanya 127.0.0.1) dikecualikan agar suite bisa
        // menjalankan proxy tanpa kredensial; begitu --listen publik dipakai,
        // penjaga tetap berlaku.
        $bindIsPublic = $config->listenIsPublic()
            && !in_array($config->listenHost, ['127.0.0.1', 'localhost', '::1'], true);
        if ($bindIsPublic && !$config->hasCredentials()
            && getenv('PHPPROXY_ALLOW_OPEN_PROXY') !== '1'
            && getenv('PHPPROXY_TEST_MODE') !== '1'
        ) {
            $this->err('Menolak jalan sebagai OPEN PROXY: --listen ' . $config->listenHost
                . ' tanpa --username/--password.');
            $this->err('Set PHPPROXY_USER + PHPPROXY_PASS (disarankan) atau --listen 127.0.0.1.');
            $this->err('Bila benar-benar ingin terbuka: set PHPPROXY_ALLOW_OPEN_PROXY=1.');

            return 2;
        }

        if ($config->banner) {
            $this->out(self::BANNER);
            $this->out('');
        }

        $this->printConfig($config);

        $logger = new Logger(
            Logger::levelFromString($config->logLevel),
            true,
            $config->logFile !== '' ? $config->logFile : null
        );

        try {
            $server = new ProxyServer($config, $logger);
            $server->setFilters($this->parseList($config->allow), $this->parsePorts($config->denyPort));
            $server->run();
        } catch (Throwable $e) {
            $this->err('Server berhenti: ' . $e->getMessage());

            return 1;
        }

        return 0;
    }

    private function canDaemonize(): bool
    {
        return PHP_OS_FAMILY !== 'Windows'
            && function_exists('pcntl_fork')
            && function_exists('posix_setsid');
    }

    private function daemonize(Config $config): int
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->err('Gagal fork proses.');

            return 1;
        }

        if ($pid > 0) {
            // Tunggu anak menulis state.json, lalu laporkan PID sebenarnya
            // (fork kedua membuat PID akhir berbeda dari PID pertama).
            $realPid = 0;
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                usleep(100000);
                $candidate = Config::statePid();
                if ($candidate > 0 && $candidate !== $pid) {
                    $realPid = $candidate;
                    break;
                }
            }

            $this->out('PHPProxy dijalankan di latar belakang (PID ' . ($realPid > 0 ? $realPid : $pid) . ')');
            $this->out($this->hintText($config));

            return 0;
        }

        // Anak: lepas dari terminal & tutup semua fd warisan agar
        // shell pemanggil tidak menunggu (mis. `php proxy.php start`).
        if (function_exists('posix_setsid')) {
            posix_setsid();
        }

        @fclose($this->stdout);
        @fclose($this->stderr);
        if (defined('STDIN')) {
            @fclose(STDIN);
        }

        $devNull = @fopen('/dev/null', 'r+');
        if ($devNull !== false) {
            // Arahkan fd 0/1/2 ke /dev/null.
            @fclose($devNull);
        }

        $childPid = pcntl_fork();
        if ($childPid === -1) {
            exit(1);
        }
        if ($childPid > 0) {
            exit(0);
        }

        $config->banner = false;
        if ($config->logFile === '') {
            $config->logFile = rtrim($config->dataDir, '/') . '/logs/phpproxy.log';
        }

        $logger = new Logger(Logger::levelFromString($config->logLevel), false, $config->logFile);

        try {
            $server = new ProxyServer($config, $logger);
            $server->run();
        } catch (Throwable $e) {
            $logger->error('Server berhenti: ' . $e->getMessage());
            exit(1);
        }

        exit(0);
    }

    private function commandStop(bool $quiet = false): int
    {
        $pid = $this->readPid();
        if ($pid === null) {
            if (!$quiet) {
                $this->err('PHPProxy tidak sedang berjalan (tidak ada file PID).');
            }

            return 1;
        }

        if (!$this->pidAlive($pid)) {
            $this->removePidFile();
            if (!$quiet) {
                $this->err("Proses PID {$pid} sudah tidak ada; file PID dibersihkan.");
            }

            return 1;
        }

        if (function_exists('posix_kill')) {
            posix_kill($pid, 15); // SIGTERM
        } else {
            $this->err('Ekstensi posix tidak tersedia; hentikan manual: kill ' . $pid);

            return 1;
        }

        // Tunggu maksimal 5 detik.
        for ($i = 0; $i < 50; $i++) {
            usleep(100000);
            if (!$this->pidAlive($pid)) {
                $this->removePidFile();
                if (!$quiet) {
                    $this->out("PHPProxy (PID {$pid}) berhenti.");
                }

                return 0;
            }
        }

        if (function_exists('posix_kill')) {
            posix_kill($pid, 9);
        }
        $this->removePidFile();
        if (!$quiet) {
            $this->out("PHPProxy (PID {$pid}) dipaksa berhenti.");
        }

        return 0;
    }

    private function commandStatus(): int
    {
        $config = Config::load();
        $pid = $this->readPid();

        if ($pid === null || !$this->pidAlive($pid)) {
            $this->out('Status : TIDAK BERJALAN');

            return 1;
        }

        $state = Config::loadStateFile();
        $httpPort = (int) ($state['httpPort'] ?? $config->httpPort);
        $socksPort = (int) ($state['socksPort'] ?? $config->socksPort);
        $this->out("Status : BERJALAN (PID {$pid})");
        $this->out(sprintf(
            'Listen : HTTP %s | SOCKS5 %s',
            $httpPort > 0 ? '0.0.0.0:' . $httpPort : 'nonaktif',
            $socksPort > 0 ? '0.0.0.0:' . $socksPort : 'nonaktif'
        ));

        $statusPort = (int) ($state['statusPort'] ?? $config->statusPort);
        if ($statusPort <= 0) {
            $this->out('Dashboard : nonaktif (--status-port 0)');

            return 0;
        }

        $url = 'http://127.0.0.1:' . $statusPort . '/status';
        $json = $this->httpGet($url);
        if ($json !== null) {
            $data = json_decode($json, true);
            if (is_array($data)) {
                $metrics = $data['metrics'] ?? [];
                $this->out(sprintf(
                    'Uptime : %s | HTTP %s | CONNECT %s | SOCKS %s | Aktif %s',
                    (string) ($metrics['uptime'] ?? '?'),
                    (string) ($metrics['httpRequests'] ?? '?'),
                    (string) ($metrics['connectTunnels'] ?? '?'),
                    (string) ($metrics['socksConnections'] ?? '?'),
                    (string) ($metrics['connections']['active'] ?? '?')
                ));
                $this->out(sprintf(
                    'Traffic: %s ↑ / %s ↓ | Memori %s',
                    Metrics::humanBytes((float) ($metrics['bytesFromClients'] ?? 0)),
                    Metrics::humanBytes((float) ($metrics['bytesToClients'] ?? 0)),
                    Metrics::humanBytes((float) ($metrics['memoryBytes'] ?? 0))
                ));
            }
        }

        $this->out('Dashboard: http://127.0.0.1:' . $statusPort . '/');

        return 0;
    }

    /**
     * @param array<int,string> $args
     */
    private function commandCa(array $args): int
    {
        $sub = strtolower($args[0] ?? 'show');
        $config = Config::load();
        $paths = Paths::fromBase($config->dataDir);
        $logger = new Logger(Logger::INFO, false);
        $ca = new CertificateAuthority($paths->caDir(), $paths->cache() . '/certs', $logger);

        switch ($sub) {
            case 'init':
            case 'generate':
            case 'new':
                $ca->generate();
                $this->out('CA dibuat: ' . $ca->caCertPath());
                $this->printCaInstructions($ca);

                return 0;

            case 'show':
            case 'info':
                if (!$ca->exists()) {
                    $this->err('CA belum dibuat. Jalankan: php bin/proxy.php ca init');

                    return 1;
                }
                $this->out('Sertifikat : ' . $ca->caCertPath());
                $this->out('Private key: ' . $ca->caKeyPath());
                $meta = $ca->meta();
                if ($meta !== null) {
                    $this->out('Nama       : ' . ($meta['commonName'] ?? '-'));
                    $this->out('Dibuat     : ' . ($meta['createdAt'] ?? '-'));
                    $this->out('Berlaku s/d: ' . ($meta['validTo'] ?? '-'));
                }
                $this->printCaInstructions($ca);

                return 0;

            case 'path':
                $this->out($ca->caCertPath());

                return 0;

            case 'export':
                $dest = $args[1] ?? (getcwd() . '/phpproxy-ca.pem');
                if (!$ca->exists()) {
                    $this->err('CA belum dibuat.');

                    return 1;
                }
                if (@file_put_contents($dest, $ca->caPem()) === false) {
                    $this->err('Tidak bisa menulis ' . $dest);

                    return 1;
                }
                $this->out('CA diekspor ke ' . $dest);

                return 0;
        }

        $this->err('Subperintah ca tidak dikenal: ' . $sub . ' (init|show|path|export)');

        return 2;
    }

    private function printCaInstructions(CertificateAuthority $ca): void
    {
        $path = $ca->caCertPath();
        $this->out('');
        $this->out('Cara memasang CA agar HTTPS tidak warning (MITM):');
        $this->out('  Debian/Ubuntu : sudo cp ' . $path . ' /usr/local/share/ca-certificates/phpproxy.crt && sudo update-ca-certificates');
        $this->out('  Fedora/RHEL   : sudo cp ' . $path . ' /etc/pki/ca-trust/source/anchors/phpproxy.pem && sudo update-ca-trust');
        $this->out('  macOS         : sudo security add-trusted-cert -d -r trustRoot -k /Library/Keychains/System.keychain ' . $path);
        $this->out('  Windows       : certutil -addstore -f "ROOT" ' . $path);
        $this->out('  Android       : Settings > Security > Install certificate > CA certificate');
        $this->out('  Firefox/Chrome: Impor lewat pengaturan sertifikat, atau pakai /ca.pem dari dashboard.');
    }

    /** Uji lingkungan: ekstensi dan fitur yang wajib/opsional. */
    private function commandTest(): int
    {
        $checks = [
            'PHP >= 8.0' => version_compare(PHP_VERSION, '8.0.0', '>='),
            'stream_socket_server' => function_exists('stream_socket_server'),
            'stream_socket_client' => function_exists('stream_socket_client'),
            'stream_select' => function_exists('stream_select'),
            'openssl (MITM)' => extension_loaded('openssl'),
            'pcntl (daemon/signal)' => function_exists('pcntl_fork'),
            'posix (daemon)' => function_exists('posix_getpid'),
            'sockets (opsional)' => extension_loaded('sockets'),
        ];

        $this->out('Pemeriksaan lingkungan PHPProxy');
        $this->out(str_repeat('-', 42));
        foreach ($checks as $name => $ok) {
            $this->out(sprintf('%-28s %s', $name, $ok ? '[ OK ]' : '[ -- ]'));
        }
        $this->out(str_repeat('-', 42));
        $this->out('PHP ' . PHP_VERSION . ' · ' . PHP_OS_FAMILY . ' · ' . PHP_SAPI);
        $this->out('Data dir default: ' . Paths::default()->base());

        $critical = $checks['stream_socket_server'] && $checks['stream_socket_client'] && $checks['stream_select'];
        if (!$critical) {
            $this->err('PHP ini tidak punya fungsi stream yang dibutuhkan.');

            return 1;
        }

        return 0;
    }

    private function printConfig(Config $config): void
    {
        $rows = [
            'Proxy HTTP' => $config->listenHost . ':' . $config->httpPort,
            'SOCKS5' => $config->socksPort > 0 ? $config->listenHost . ':' . $config->socksPort : 'nonaktif',
            'Proxy HTTP #2' => $config->proxyPort > 0 ? $config->listenHost . ':' . $config->proxyPort : 'nonaktif',
            'Dashboard' => $config->statusPort > 0 ? $config->listenHost . ':' . $config->statusPort : 'nonaktif',
            'MITM' => $config->mitm ? 'aktif' : 'nonaktif',
            'Auth' => $config->authEnabled() ? ($config->username . ':••••' . ($config->requireAuth ? ' (wajib)' : ' (opsional)')) : 'tanpa auth',
            'Upstream' => $config->upstream !== '' ? $config->upstream : 'langsung',
            'Data' => $config->dataDir,
        ];

        foreach ($rows as $label => $value) {
            $this->out(sprintf('  %-14s %s', $label, $value));
        }
        $this->out('');

        if ($config->mitm) {
            $paths = Paths::fromBase($config->dataDir);
            $this->out('  Instal CA di perangkat/browser agar HTTPS tidak warning:');
            $this->out('    ' . $paths->caCert() . '   (atau ' . 'http://127.0.0.1:' . $config->statusPort . '/ca.pem)');
            $this->out('');
        }
    }

    private function hintText(Config $config): string
    {
        $lines = [];
        $lines[] = '  Proxy HTTP : ' . $config->listenHost . ':' . $config->httpPort . '  (mis. curl -x http://127.0.0.1:' . $config->httpPort . ' http://example.com)';
        if ($config->socksPort > 0) {
            $lines[] = '  SOCKS5     : ' . $config->listenHost . ':' . $config->socksPort . '  (mis. curl -x socks5h://127.0.0.1:' . $config->socksPort . ' https://example.com)';
        }
        if ($config->statusPort > 0) {
            $lines[] = '  Dashboard  : http://127.0.0.1:' . $config->statusPort . '/';
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<int,string> $args
     * @return array<string,string>
     */
    private function parseOptions(array $args): array
    {
        $flagOptions = ['mitm', 'daemon', 'no-banner', 'require-auth', 'help'];
        $options = [];
        $count = count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if (!str_starts_with($arg, '-')) {
                continue;
            }

            $arg = ltrim($arg, '-');
            $name = $arg;
            $value = '1';

            if (str_contains($arg, '=')) {
                [$name, $value] = explode('=', $arg, 2);
            } elseif (!in_array($name, $flagOptions, true) && isset($args[$i + 1]) && !str_starts_with($args[$i + 1], '-')) {
                $value = $args[++$i];
            }

            $options[$name] = $value;
        }

        return $options;
    }

    /** @return array<int,string> */
    private function parseList(string $value): array
    {
        if (trim($value) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }

    /** @return array<int,int> */
    private function parsePorts(string $value): array
    {
        return array_map('intval', $this->parseList($value));
    }

    /**
     * Cari PID proses yang sedang berjalan.
     *
     * Urutan: state.json (ditulis proses yang benar-benar hidup) → file PID
     * di beberapa kandidat direktori data. Ini penting karena HOME/cwd bisa
     * berbeda antara `start` dan `status`/`stop`.
     */
    private function readPid(): ?int
    {
        // Data dir eksplisit (--data-dir / PHPPROXY_DATA_DIR) hanya boleh
        // memeriksa state di dir itu sendiri, supaya beberapa instance dengan
        // port berbeda tidak saling mengunci.
        $explicit = $this->explicitDataDir();
        $statePid = $explicit !== null
            ? Config::statePidFor($explicit)
            : Config::statePid();
        if ($statePid > 0 && $this->pidAlive($statePid)) {
            return $statePid;
        }

        foreach ($this->pidCandidates() as $file) {
            if (!is_file($file)) {
                continue;
            }
            $raw = trim((string) @file_get_contents($file));
            if (preg_match('/^\d+$/', $raw) && $this->pidAlive((int) $raw)) {
                return (int) $raw;
            }
        }

        return null;
    }

    /** @return list<string> */
    /** Data dir yang disebut eksplisit lewat CLI atau env (null bila default). */
    private function explicitDataDir(): ?string
    {
        $env = getenv('PHPPROXY_DATA_DIR');
        if (is_string($env) && $env !== '') {
            return $env;
        }
        $options = $this->parseOptions(array_slice($_SERVER['argv'] ?? [], 2));
        $dir = $options['data-dir'] ?? null;

        return is_string($dir) && $dir !== '' ? $dir : null;
    }

    /** @return list<string> */
    private function pidCandidates(): array
    {
        $explicit = $this->explicitDataDir();
        if ($explicit !== null) {
            return [Config::pidFileFor($explicit), dirname($explicit) . '/phpproxy.pid'];
        }

        $dirs = [];
        $env = getenv('PHPPROXY_DATA_DIR');
        if (is_string($env) && $env !== '') {
            $dirs[] = $env;
        }
        $cwd = getcwd();
        if (is_string($cwd) && $cwd !== '') {
            $dirs[] = $cwd . '/data';
        }
        $home = getenv('HOME');
        if (is_string($home) && $home !== '') {
            $dirs[] = $home . '/.phpproxy';
        }
        $files = [];
        foreach (array_unique(array_filter($dirs)) as $dir) {
            $files[] = Config::pidFileFor($dir);
        }

        return array_values(array_unique($files));
    }

    private function removePidFile(): void
    {
        foreach ($this->pidCandidates() as $file) {
            @unlink($file);
        }
        $state = Config::stateFile();
        @unlink($state);
    }

    private function pidAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }

        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }

        // Fallback lintas platform.
        if (PHP_OS_FAMILY === 'Windows') {
            $out = @shell_exec('tasklist /FI "PID eq ' . $pid . '" 2>NUL');

            return is_string($out) && str_contains($out, (string) $pid);
        }

        return is_dir('/proc/' . $pid);
    }

    private function httpGet(string $url): ?string
    {
        $ctx = stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true]]);
        $result = @file_get_contents($url, false, $ctx);

        return $result === false ? null : $result;
    }

    private function printHelp(): void
    {
        $this->out(self::BANNER);
        $this->out('');
        $this->out('Pemakaian: php bin/proxy.php <perintah> [opsi]');
        $this->out('');
        $this->out('Perintah:');
        $this->out('  up          Jalankan proxy (default: HTTP :8080, SOCKS5 :1080, dashboard :8081)');
        $this->out('  start       Sama seperti up, tetapi di latar belakang (daemon)');
        $this->out('  stop        Hentikan proses yang berjalan');
        $this->out('  restart     Hentikan lalu jalankan lagi');
        $this->out('  status      Tampilkan status proses + statistik');
        $this->out('  ca init     Buat root CA untuk HTTPS interception');
        $this->out('  ca show     Tampilkan info CA + cara instal di sistem');
        $this->out('  ca export   Ekspor ca.pem ke direktori kerja');
        $this->out('  test        Cek lingkungan PHP (ekstensi & fitur)');
        $this->out('  help        Bantuan ini · version: tampilkan versi');
        $this->out('');
        $this->out('Opsi umum:');
        $this->out('  --port <n>            Port proxy HTTP        (default 8080)');
        $this->out('  --socks-port <n>      Port SOCKS5            (default 1080, 0 = mati)');
        $this->out('  --proxy-port <n>      Port proxy HTTP kedua (default mati)');
        $this->out('  --status-port <n>     Port dashboard         (default 8081, 0 = mati)');
        $this->out('  --listen <ip>         Alamat bind            (default 0.0.0.0)');
        $this->out('  --username <user>     Username auth (HTTP Basic & SOCKS5)');
        $this->out('  --password <pass>     Password auth');
        $this->out('  --require-auth        Tolak klien tanpa kredensial');
        $this->out('  --mitm                Aktifkan HTTPS interception (butuh CA)');
        $this->out('  --allow <daftar>      Whitelist host, mis. "*.google.com,github.com"');
        $this->out('  --deny-port <daftar>  Port diblokir (default: 25,465,587,23,445,139,135)');
        $this->out('  --upstream <url>      Rantai ke proxy lain: http://user:pass@host:port');
        $this->out('  --data-dir <dir>      Direktori data (default ~/.phpproxy)');
        $this->out('  --log-level <level>   debug|info|warn|error|off (default info)');
        $this->out('  --log-file <file>     Tulis log ke file (append)');
        $this->out('  --timeout <detik>     Timeout koneksi upstream (default 10)');
        $this->out('  --idle-timeout <s>    Putus koneksi idle (default 120)');
        $this->out('  --max-conn <n>        Batas koneksi simultan (default 512)');
        $this->out('  --daemon              Jalankan di latar belakang');
        $this->out('  --no-banner           Sembunyikan banner');
        $this->out('');
        $this->out('Contoh:');
        $this->out('  php bin/proxy.php up');
        $this->out('  php bin/proxy.php up --port 9090 --socks-port 1081 --status-port 9091');
        $this->out('  php bin/proxy.php up --mitm --username budi --password rahasia --require-auth');
        $this->out('  php bin/proxy.php start --daemon --log-file /var/log/phpproxy.log');
        $this->out('');
        $this->out('Konfigurasi alternatif lewat environment variable:');
        $this->out('  PHPPROXY_PORT, PHPPROXY_SOCKS_PORT, PHPPROXY_STATUS_PORT, PHPPROXY_MITM,');
        $this->out('  PHPPROXY_USER, PHPPROXY_PASS, PHPPROXY_DATA_DIR, PHPPROXY_LOG_LEVEL, ...');
    }

    private function printStatus(): void
    {
        $pid = $this->readPid();
        $this->out('');
        $this->out('Status: ' . ($pid !== null ? "berjalan (PID {$pid})" : 'tidak berjalan'));
    }

    private function out(string $line): void
    {
        @fwrite($this->stdout, $line . "\n");
    }

    private function err(string $line): void
    {
        @fwrite($this->stderr, $line . "\n");
    }
}

// ---------------------------------------------------------------------------
// entry point
// ---------------------------------------------------------------------------
// Dijalankan lewat web server (Apache/FPM/frankenphp)? Proxy TIDAK bisa
// jalan di sini — web server hanya memproses request lalu selesai.
// Beri petunjuk jelas alih-alih fatal error.
if (PHP_SAPI !== 'cli') {
    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    echo "PHPProxy harus dijalankan lewat CLI, bukan lewat web server.\n\n";
    echo "Di terminal/SSH:\n";
    echo "  php phpproxy.php up\n\n";
    echo "Proxy adalah server TCP yang harus hidup terus; " . PHP_SAPI . " hanya\n";
    echo "menjalankan satu request lalu berhenti.\n";
    exit(0);
}

Paths::default();

exit((new Cli())->run($argv ?? []));
