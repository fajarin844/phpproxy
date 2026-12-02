<?php

/**
 * main.php — launcher PHPProxy untuk hosting yang start command-nya tetap
 * (mis. runtime `php` di panel yang menjalankan `php main.php`).
 *
 * Port diambil dari SERVER_PORT / PORT yang disuntik hosting, lalu proses
 * PHP digantikan oleh proxy (exec) agar PID 1 milik proxy dan sinyal
 * stop/restart bekerja benar.
 *
 *   php main.php                      # proxy di port hosting, SOCKS5 & dashboard mati
 *   PHPPROXY_STATUS_PORT=8081 php main.php   # dashboard lokal untuk diagnosa
 */

declare(strict_types=1);

$root = __DIR__;
$proxy = $root . '/phpproxy.php';

if (!is_file($proxy)) {
    fwrite(STDERR, "[main] phpproxy.php tidak ditemukan di {$root}\n");
    exit(1);
}

// Port: PHPPROXY_PORT > SERVER_PORT > PORT > 8080
$port = getenv('PHPPROXY_PORT');
if (!is_string($port) || $port === '') {
    $port = getenv('SERVER_PORT');
}
if (!is_string($port) || $port === '') {
    $port = getenv('PORT');
}
if (!is_string($port) || $port === '') {
    $port = '8080';
}

$args = [
    PHP_BINARY,
    $proxy,
    'up',
    '--no-banner',
    '--listen',
    getenv('PHPPROXY_LISTEN') ?: '0.0.0.0',
    '--port',
    $port,
    // Satu alokasi = satu port: SOCKS5 tidak mungkin diekspos.
    '--socks-port',
    getenv('PHPPROXY_SOCKS_PORT') ?: '0',
    // Dashboard tetap hidup secara LOKAL untuk diagnosa (tidak terekspos).
    '--status-port',
    getenv('PHPPROXY_STATUS_PORT') ?: '0',
];

$cmd = implode(' ', array_map('escapeshellarg', $args));
fwrite(STDERR, "[main] port={$port} exec: {$cmd}\n");

// exec: ganti proses agar PID 1 jadi proxy dan sinyal sampai dengan benar.
$ok = @pcntl_exec(PHP_BINARY, array_slice($args, 1));
if ($ok === false) {
    // Tanpa ekstensi pcntl: jalankan sebagai proses anak.
    fwrite(STDERR, "[main] pcntl_exec tidak tersedia, memakai passthru()\n");
    passthru('exec ' . $cmd, $code);
    exit(is_int($code) ? $code : 1);
}
