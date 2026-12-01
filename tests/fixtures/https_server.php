<?php
$dir = sys_get_temp_dir() . '/phpproxy-mitm-fixture';
@mkdir($dir, 0777, true);
$cert = $dir . '/cert.pem';
$key = $dir . '/key.pem';
if (!is_file($cert)) {
    $conf = ['config' => '/etc/ssl/openssl.cnf', 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $cnf = $dir . '/openssl.cnf';
    file_put_contents($cnf, "[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nCN=localhost\n[v3]\nsubjectAltName=DNS:localhost,IP:127.0.0.1\nbasicConstraints=CA:FALSE\n");
    $pk = openssl_pkey_new(['config' => $cnf, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = openssl_csr_new(['commonName' => 'localhost'], $pk, ['config' => $cnf, 'digest_alg' => 'sha256']);
    $crt = openssl_csr_sign($csr, null, $pk, 30, ['config' => $cnf, 'x509_extensions' => 'v3', 'digest_alg' => 'sha256'], 7);
    openssl_x509_export_to_file($crt, $cert);
    openssl_pkey_export($pk, $k, null, $conf);
    file_put_contents($key, $k);
}
$port = (int) ($argv[1] ?? 18443);
$ctx = stream_context_create(['ssl' => ['local_cert' => $cert, 'local_pk' => $key]]);
$srv = stream_socket_server("tcp://127.0.0.1:$port", $e, $s, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if (!$srv) { fwrite(STDERR, "fixture https gagal: $e $s\n"); exit(1); }
$end = time() + 90;
while (time() < $end) {
    $r = [$srv]; $w = null; $x = null;
    if (@stream_select($r, $w, $x, 1) < 1) continue;
    $c = @stream_socket_accept($srv, 0);
    if (!$c) continue;
    if (@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) { fclose($c); continue; }
    stream_set_timeout($c, 3);
    $req = '';
    while (!str_contains($req, "\r\n\r\n")) { $d = fread($c, 4096); if ($d === false || $d === '') break; $req .= $d; }
    $body = json_encode(['ok' => true, 'via' => 'https-fixture']);
    fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    fclose($c);
}
