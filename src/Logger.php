<?php

declare(strict_types=1);

/**
 * PHPProxy — logger sederhana yang menulis ke console dan/atau file.
 *
 * Level : debug < info < warn < error < off
 * Format: [YYYY-MM-DD HH:MM:SS] [LEVEL] pesan
 */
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
