<?php

declare(strict_types=1);

/**
 * Tata letak direktori data PHPProxy.
 */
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
