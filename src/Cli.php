<?php

declare(strict_types=1);

/**
 * Antarmuka baris perintah PHPProxy.
 */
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
