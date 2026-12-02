<?php

declare(strict_types=1);

/**
 * Server utama PHPProxy.
 *
 * Satu proses, event loop berbasis stream_select() (portabel: Linux, macOS,
 * Windows, Termux/Android). Tiga listener opsional:
 *
 *   - httpPort   : proxy HTTP (CONNECT + absolute-form, opsional MITM)
 *   - socksPort  : proxy SOCKS5 (RFC 1928 + auth RFC 1929)
 *   - proxyPort  : proxy HTTP tambahan (mis. untuk VPN yang hanya membuka 80)
 *   - statusPort : dashboard status (HTML/JSON)
 */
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
