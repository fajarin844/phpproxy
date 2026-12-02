<?php

declare(strict_types=1);

/**
 * Konfigurasi runtime PHPProxy.
 */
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

    /** Daftar port yang diblokir (dipisah koma). */
    public string $denyPort = '';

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

    /** Apakah auth diaktifkan (username terisi). */
    public function authEnabled(): bool
    {
        return $this->requireAuth || $this->username !== '';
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
