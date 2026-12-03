<?php

declare(strict_types=1);

/**
 * Sesi untuk satu koneksi klien ke port proxy HTTP.
 *
 * Mendukung:
 *  - Absolute-form:  GET http://example.com/ HTTP/1.1
 *  - CONNECT (tunnel HTTPS / WebSocket)
 *  - keep-alive + pipelining
 *  - Upgrade (WebSocket) setelah request HTTP biasa
 *  - HTTPS interception (MITM) bila --mitm aktif
 *  - Autentikasi Basic (Proxy-Authorization)
 */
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
