<?php

declare(strict_types=1);

/**
 * build-single.php — gabungkan seluruh src/ + bin/proxy.php menjadi SATU file
 * PHP mandiri: proxy.php (nama lama) / phpproxy.php (nama baru).
 *
 *   php tools/build-single.php            # hasil: phpproxy.php
 *   php tools/build-single.php proxy.php  # hasil: proxy.php
 *
 * Tanpa indikator, ganti nama draf/-dist/-single menjadi nama sederhana.
 */

$root = dirname(__DIR__);
$order = [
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
];

$out = [];
$out[] = '<?php';
$out[] = '';
$out[] = '/**';
$out[] = ' * PHPProxy — proxy HTTP + SOCKS5 dalam satu file PHP.';
$out[] = ' *';
$out[] = ' *   php proxy.php up          # jalankan di foreground';
$out[] = ' *   php proxy.php status      # cek status';
$out[] = ' *   php proxy.php stop        # hentikan';
$out[] = ' *';
$out[] = ' * File ini dibuat otomatis oleh tools/build-single.php dari folder src/.';
$out[] = ' * Jangan diedit manual — ubah src/ lalu jalankan ulang build.';
$out[] = ' */';
$out[] = '';
$out[] = 'declare(strict_types=1);';
$out[] = '';
$out[] = 'if (PHP_VERSION_ID < 80000) {';
$out[] = '    fwrite(STDERR, "PHPProxy membutuhkan PHP 8.0+ (versi ini: " . PHP_VERSION . ").\\n");';
$out[] = '    exit(1);';
$out[] = '}';
$out[] = '';
$out[] = 'if (!function_exists(\'stream_socket_server\')) {';
$out[] = '    fwrite(STDERR, "Ekstensi stream tidak tersedia pada PHP ini.\\n");';
$out[] = '    exit(1);';
$out[] = '}';
$out[] = '';

foreach ($order as $file) {
    $path = $root . '/src/' . $file;
    $code = (string) file_get_contents($path);

    // Buang tag pembuka, declare, dan docblock pembuka file.
    $code = preg_replace('/^<\?php\s*/', '', $code, 1) ?? $code;
    $code = preg_replace('/^\s*declare\(strict_types=1\);\s*/m', '', $code, 1) ?? $code;
    $code = preg_replace('/^\s*\/\*\*.*?\*\/\s*/s', '', $code, 1) ?? $code;

    $out[] = '// ---------------------------------------------------------------------------';
    $out[] = '// ' . $file;
    $out[] = '// ---------------------------------------------------------------------------';
    $out[] = trim($code);
    $out[] = '';
}

$out[] = '// ---------------------------------------------------------------------------';
$out[] = '// entry point';
$out[] = '// ---------------------------------------------------------------------------';
$out[] = '// Dijalankan lewat web server (Apache/FPM/frankenphp)? Proxy TIDAK bisa';
$out[] = '// jalan di sini — web server hanya memproses request lalu selesai.';
$out[] = '// Beri petunjuk jelas alih-alih fatal error.';
$out[] = 'if (PHP_SAPI !== \'cli\') {';
$out[] = '    http_response_code(200);';
$out[] = '    header(\'Content-Type: text/plain; charset=utf-8\');';
$out[] = '    echo "PHPProxy harus dijalankan lewat CLI, bukan lewat web server.\\n\\n";';
$out[] = '    echo "Di terminal/SSH:\n";';
$out[] = '    echo "  php phpproxy.php up\\n\\n";';
$out[] = '    echo "Proxy adalah server TCP yang harus hidup terus; " . PHP_SAPI . " hanya\\n";';
$out[] = '    echo "menjalankan satu request lalu berhenti.\\n";';
$out[] = '    exit(0);';
$out[] = '}';
$out[] = '';
$out[] = 'Paths::default();';
$out[] = '';
$out[] = 'exit((new Cli())->run($argv ?? []));';
$out[] = '';

$target = $argv[1] ?? 'phpproxy.php';
$result = implode("\n", $out);

if (file_put_contents($root . '/' . $target, $result) === false) {
    fwrite(STDERR, "Gagal menulis {$target}\n");
    exit(1);
}

fwrite(STDOUT, sprintf("%s dibuat (%d KB, %d baris)\n", $target, (int) round(strlen($result) / 1024), substr_count($result, "\n")));
