#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * PHPProxy — proxy HTTP + SOCKS5 dalam PHP murni.
 *
 * Entry point CLI. Lihat README untuk dokumentasi lengkap.
 *
 *   php bin/proxy.php up
 *   php bin/proxy.php up --mitm
 *   php bin/proxy.php help
 */

if (PHP_VERSION_ID < 80000) {
    fwrite(STDERR, "PHPProxy membutuhkan PHP 8.0 atau lebih baru (versi saat ini: " . PHP_VERSION . ").\n");
    exit(1);
}

if (!function_exists('stream_socket_server')) {
    fwrite(STDERR, "Ekstensi stream tidak tersedia pada PHP ini.\n");
    exit(1);
}

$base = dirname(__DIR__);

foreach ([
    'ProtocolException.php',
    'Metrics.php',
    'Paths.php',
    'Logger.php',
    'Http.php',
    'BodyFramer.php',
    'HttpStreamParser.php',
    'Config.php',
    'CertificateAuthority.php',
    'Session.php',
    'HttpProxySession.php',
    'Socks5Session.php',
    'StatusSession.php',
    'ProxyServer.php',
    'Cli.php',
] as $file) {
    require_once $base . '/src/' . $file;
}

// Pastikan direktori data ada (default ~/.phpproxy).
Paths::default();

exit((new Cli())->run($argv));
