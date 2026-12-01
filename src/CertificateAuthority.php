<?php

declare(strict_types=1);

/**
 * Otoritas Sertifikat (CA) untuk HTTPS interception (MITM).
 *
 * - Membuat root CA sekali (RSA 2048, SHA-256, 10 tahun).
 * - Membuat sertifikat leaf per hostname (dengan SAN) yang di-cache di disk.
 * - Menyediakan opsi SSL context siap pakai untuk stream_socket_server().
 *
 * CARA PAKAI
 * ----------
 * 1. Install conf/ca/ca.pem ke trust store perangkat/browser.
 * 2. Jalankan `php bin/proxy.php up --mitm`.
 * 3. Akses https://apa-saja lewat proxy; PHPProxy menandatangani sertifikat
 *    on-the-fly dengan CA di atas.
 *
 * Catatan: konfigurasi OpenSSL dibuat mandiri (tidak mengandalkan
 * /etc/ssl/openssl.cnf) supaya tetap jalan di build PHP statis/container
 * minimal yang tidak punya openssl.cnf.
 */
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
