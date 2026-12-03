<?php

/**
 * diag.php — Diagnosa sekali pakai untuk hosting tanpa console.
 *
 * File ini MENGHAPUS DIRINYA SENDIRI setiap kali diakses. Karena itu tidak
 * perlu dukungan menulis file secara permanen, dan tidak bisa dipakai ulang
 * oleh orang lain setelah Anda selesai.
 *
 * Pakai:
 *   1. Unggah file ini ke public/ (atau folder web yang dilayani).
 *   2. Tambahkan ?token=RAHASIA pada URL, dengan RAHASIA = isi env
 *      PHPPROXY_DIAG_TOKEN atau, bila tidak di-set, 16 karakter pertama
 *      dari sha256(nama file + waktu mtime file) — cetak nilainya sendiri
 *      dengan menjalankan file ini lewat CLI:
 *
 *         php public/diag.php --token
 *
 *   3. Buka https://domain/diag.php?token=...
 *   4. File terhapus otomatis; simpan hasilnya.
 */

declare(strict_types=1);

if (PHP_SAPI === 'cli' && in_array('--token', $argv ?? [], true)) {
    // Cetak token yang diharapkan (tanpa menghapus file).
    $self = __FILE__;
    $secret = getenv('PHPPROXY_DIAG_TOKEN');
    if (!is_string($secret) || $secret === '') {
        $secret = substr(hash('sha256', basename($self) . '|' . (string) @filemtime($self)), 0, 16);
    }
    fwrite(STDOUT, $secret . "\n");
    exit(0);
}

$self = __FILE__;
$expected = getenv('PHPPROXY_DIAG_TOKEN');
if (!is_string($expected) || $expected === '') {
    $expected = substr(hash('sha256', basename($self) . '|' . (string) @filemtime($self)), 0, 16);
}

$given = (string) ($_GET['token'] ?? '');
if ($given === '' || !hash_equals($expected, $given)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "403 — token tidak valid.\n";
    echo "Jalankan `php public/diag.php --token` untuk melihat tokennya.\n";
    exit;
}

$checks = [];
$add = static function (string $name, bool $ok, string $detail) use (&$checks): void {
    $checks[] = ['check' => $name, 'ok' => $ok, 'detail' => $detail];
};

$add('PHP >= 8.0', PHP_VERSION_ID >= 80000, PHP_VERSION . ' · ' . PHP_SAPI);
foreach (['stream_socket_server', 'stream_socket_client', 'stream_select'] as $fn) {
    $add($fn, function_exists($fn), function_exists($fn) ? 'tersedia' : 'TIDAK ADA');
}
$add('openssl', extension_loaded('openssl'), extension_loaded('openssl') ? 'tersedia' : 'tidak ada');
$add('pcntl', function_exists('pcntl_fork'), function_exists('pcntl_fork') ? 'tersedia' : 'tidak ada');
$add('posix', function_exists('posix_kill'), function_exists('posix_kill') ? 'tersedia' : 'tidak ada');

// Port yang disuntik hosting.
$injected = getenv('SERVER_PORT') ?: (getenv('PORT') ?: '');
$add('Port hosting (SERVER_PORT/PORT)', $injected !== '', $injected !== '' ? $injected : 'tidak ada');

// Apakah port itu benar-benar mendengarkan di dalam container?
foreach ([$injected !== '' ? (int) $injected : 0, 8080] as $port) {
    if ($port <= 0) {
        continue;
    }
    $errno = 0;
    $errstr = '';
    $conn = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1.0);
    $add('Port ' . $port . ' lokal', $conn !== false, $conn !== false ? 'TERBUKA' : 'TERTUTUP ' . $errstr);
    if ($conn !== false) {
        fclose($conn);
    }
}

$add('phpproxy.php ada', is_file(dirname(__DIR__) . '/phpproxy.php'), dirname(__DIR__) . '/phpproxy.php');

$deleted = @unlink($self);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo (string) json_encode([
    'php' => PHP_VERSION,
    'sapi' => PHP_SAPI,
    'cwd' => getcwd(),
    'deletedSelf' => $deleted,
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
