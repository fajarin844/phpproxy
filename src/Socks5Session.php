<?php

declare(strict_types=1);

/**
 * Proxy SOCKS5 (RFC 1928) dengan autentikasi username/password (RFC 1929)
 * dan dukungan CONNECT untuk IPv4, domain, serta IPv6. UDP ASSOCIATE tidak
 * didukung (dijawab "command not supported").
 *
 * Cocok untuk aplikasi yang tidak berbicara HTTP (SSH, game, torrent, dsb.)
 * maupun browser yang dikonfigurasi memakai proxy SOCKS5.
 */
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
