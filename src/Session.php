<?php

declare(strict_types=1);

/**
 * Basis sesi koneksi klien (HTTP proxy & SOCKS5).
 */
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
