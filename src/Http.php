<?php

declare(strict_types=1);

/**
 * Utilitas HTTP/1.x murni (tanpa ekstensi).
 *
 * Parser dibuat streaming: data yang sudah dibaca disimpan di properti
 * $buffer sehingga body bisa dibaca sedikit demi sedikit dan langsung
 * diteruskan (relay) tanpa menunggu seluruh pesan selesai.
 */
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
