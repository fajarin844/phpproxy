<?php

declare(strict_types=1);

/**
 * Penghitung statistik sederhana untuk dashboard /status.
 */
final class Metrics
{
    public int $startedAt;
    public int $connectionsTotal = 0;
    public int $connectionsActive = 0;
    public int $httpRequests = 0;
    public int $connectTunnels = 0;
    public int $mitmSessions = 0;
    public int $socksConnections = 0;
    public int $bytesFromClients = 0;
    public int $bytesToClients = 0;
    public int $errors = 0;
    public int $authFailures = 0;
    public int $denied = 0;

    /** @var array<string,int> */
    public array $hosts = [];

    /** @var array<string,int> */
    public array $methods = [];

    public function __construct()
    {
        $this->startedAt = time();
    }

    public function noteHost(string $host): void
    {
        $this->hosts[$host] = ($this->hosts[$host] ?? 0) + 1;
        if (count($this->hosts) > 200) {
            arsort($this->hosts);
            $this->hosts = array_slice($this->hosts, 0, 100, true);
        }
    }

    public function noteMethod(string $method): void
    {
        $this->methods[$method] = ($this->methods[$method] ?? 0) + 1;
    }

    /** @return array<string,mixed> */
    public function snapshot(): array
    {
        $uptime = max(1, time() - $this->startedAt);
        $hosts = $this->hosts;
        arsort($hosts);
        $methods = $this->methods;
        arsort($methods);

        return [
            'uptimeSeconds' => $uptime,
            'uptime' => self::humanDuration($uptime),
            'connections' => [
                'total' => $this->connectionsTotal,
                'active' => $this->connectionsActive,
            ],
            'httpRequests' => $this->httpRequests,
            'connectTunnels' => $this->connectTunnels,
            'mitmSessions' => $this->mitmSessions,
            'socksConnections' => $this->socksConnections,
            'bytesFromClients' => $this->bytesFromClients,
            'bytesToClients' => $this->bytesToClients,
            'errors' => $this->errors,
            'authFailures' => $this->authFailures,
            'denied' => $this->denied,
            'topHosts' => array_slice($hosts, 0, 20, true),
            'methods' => $methods,
            'memoryBytes' => memory_get_usage(true),
            'memoryPeakBytes' => memory_get_peak_usage(true),
            'requestsPerSecond' => round($this->httpRequests / $uptime, 2),
        ];
    }

    public static function humanBytes(int|float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index = 0;
        while ($bytes >= 1024 && $index < count($units) - 1) {
            $bytes /= 1024;
            $index++;
        }

        return round((float) $bytes, $index === 0 ? 0 : 1) . ' ' . $units[$index];
    }

    public static function humanDuration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        if ($days > 0) {
            return "{$days}h {$hours}j {$minutes}m";
        }
        if ($hours > 0) {
            return "{$hours}j {$minutes}m";
        }
        if ($minutes > 0) {
            return "{$minutes}m {$secs}s";
        }

        return "{$secs}s";
    }
}
