#!/bin/sh
# =============================================================================
# PHPProxy — skrip uji cepat (Linux / macOS / Termux)
#
# Menjalankan proxy + server fixture, lalu menguji:
#   1. Proxy HTTP (GET, POST, keep-alive, chunked, file besar)
#   2. Tunnel CONNECT (HTTPS asli, tanpa MITM)
#   3. SOCKS5 (domain & IP)
#   4. Autentikasi (HTTP 407 & SOCKS5)
#   5. HTTPS interception / MITM memakai CA lokal
#   6. Dashboard status (HTML, JSON, health, metrics, ca.pem)
#
# Pemakaian: sh tests/run.sh
# =============================================================================
set -u

ROOT=$(cd "$(dirname "$0")/.." && pwd)
PHP_BIN=${PHP_BIN:-php}
HTTP_PORT=${HTTP_PORT:-18080}
SOCKS_PORT=${SOCKS_PORT:-11080}
STATUS_PORT=${STATUS_PORT:-18081}
FIXTURE_PORT=${FIXTURE_PORT:-18099}
DATA_DIR=${DATA_DIR:-$ROOT/.phpproxy-test}
# Suite berjalan di 127.0.0.1 tanpa kredensial: izinkan lewat penjaga open-proxy.
export PHPPROXY_TEST_MODE=1

PASS=0
FAIL=0
SKIP=0

say() { printf '%s\n' "$*"; }
ok()  { PASS=$((PASS + 1)); printf '  \033[32mOK\033[0m   %s\n' "$*"; }
bad() { FAIL=$((FAIL + 1)); printf '  \033[31mGAGAL\033[0m %s\n' "$*"; }
skip() { SKIP=$((SKIP + 1)); printf '  \033[33mLEWAT\033[0m %s\n' "$*"; }
section() { printf '\n\033[36m== %s ==\033[0m\n' "$*"; }

cleanup() {
    [ -n "${PROXY_PID:-}" ] && kill "$PROXY_PID" 2>/dev/null
    [ -n "${FIXTURE_PID:-}" ] && kill "$FIXTURE_PID" 2>/dev/null
    [ -n "${AUTH_PROXY_PID:-}" ] && kill "$AUTH_PROXY_PID" 2>/dev/null
    [ -n "${MITM_PROXY_PID:-}" ] && kill "$MITM_PROXY_PID" 2>/dev/null
    [ -n "${HTTPS_FIXTURE_PID:-}" ] && kill "$HTTPS_FIXTURE_PID" 2>/dev/null
    [ -n "${WEB_PID:-}" ] && kill "$WEB_PID" 2>/dev/null
    sleep 0.3
    rm -rf "$DATA_DIR"
}
trap cleanup EXIT INT TERM

wait_port() {
    host=$1
    port=$2
    tries=0
    while [ $tries -lt 60 ]; do
        if "$PHP_BIN" -r '$c=@fsockopen($argv[1],(int)$argv[2],$e,$s,0.2); if($c){fclose($c);exit(0);} exit(1);' "$host" "$port" 2>/dev/null; then
            return 0
        fi
        tries=$((tries + 1))
        sleep 0.1
    done
    return 1
}

command -v "$PHP_BIN" >/dev/null 2>&1 || { say "PHP tidak ditemukan ($PHP_BIN)."; exit 1; }

say "PHPProxy test suite"
say "PHP: $("$PHP_BIN" -r 'echo PHP_VERSION;')  ·  data: $DATA_DIR"

rm -rf "$DATA_DIR"

# ---------------------------------------------------------------------------
section "Persiapan: server fixture"
# ---------------------------------------------------------------------------
"$PHP_BIN" -S "127.0.0.1:$FIXTURE_PORT" "$ROOT/tests/fixtures/router.php" >/dev/null 2>&1 &
FIXTURE_PID=$!
wait_port 127.0.0.1 "$FIXTURE_PORT" || { say "Fixture gagal start"; exit 1; }

"$PHP_BIN" "$ROOT/bin/proxy.php" up \
    --port "$HTTP_PORT" --socks-port "$SOCKS_PORT" --status-port "$STATUS_PORT" \
    --no-banner --log-level warn --data-dir "$DATA_DIR" >/dev/null 2>&1 &
PROXY_PID=$!
wait_port 127.0.0.1 "$HTTP_PORT" || { say "Proxy gagal start"; exit 1; }
ok "Proxy + fixture berjalan"

# ---------------------------------------------------------------------------
section "1. Proxy HTTP"
# ---------------------------------------------------------------------------
RESP=$(curl -s -m 10 -x "http://127.0.0.1:$HTTP_PORT" "http://127.0.0.1:$FIXTURE_PORT/json")
if printf '%s' "$RESP" | grep -q '"ok": true'; then ok "GET absolute-form"; else bad "GET absolute-form"; fi

RESP=$(curl -s -m 10 -x "http://127.0.0.1:$HTTP_PORT" -d 'nama=budi&kota=jakarta' "http://127.0.0.1:$FIXTURE_PORT/echo")
if printf '%s' "$RESP" | grep -q 'BODY=nama=budi&kota=jakarta'; then ok "POST body diteruskan utuh"; else bad "POST body"; fi

CODES=$(
    for path in /json /echo "/status?code=404"; do
        curl -s -m 10 -x "http://127.0.0.1:$HTTP_PORT" -o /dev/null             -w '%{http_code}\n' "http://127.0.0.1:$FIXTURE_PORT$path"
    done | tr '\n' ' '
)
if [ "$CODES" = "200 200 404 " ]; then ok "Keep-alive: 3 request ke host sama"; else bad "Keep-alive ($CODES)"; fi

RESP=$(curl -s -m 10 -x "http://127.0.0.1:$HTTP_PORT" "http://127.0.0.1:$FIXTURE_PORT/chunked")
COUNT=$(printf '%s' "$RESP" | grep -c 'potongan-')
if [ "$COUNT" = "5" ]; then ok "Transfer-Encoding: chunked"; else bad "chunked ($COUNT)"; fi

SIZE=$(curl -s -m 30 -x "http://127.0.0.1:$HTTP_PORT" "http://127.0.0.1:$FIXTURE_PORT/big?size=2097152" -o /dev/null -w '%{size_download}')
if [ "$SIZE" = "2097152" ]; then ok "Body 2 MB utuh"; else bad "Body besar ($SIZE)"; fi

RESP=$(curl -s -m 10 -x "http://127.0.0.1:$HTTP_PORT" -c /tmp/phpproxy-cookie.txt -b /tmp/phpproxy-cookie.txt "http://127.0.0.1:$FIXTURE_PORT/cookie")
if printf '%s' "$RESP" | grep -q '\"cookie\"'; then ok "Cookie end-to-end"; else bad "Cookie ($RESP)"; fi
rm -f /tmp/phpproxy-cookie.txt

if command -v curl >/dev/null 2>&1; then
    CODE=$(curl -s -m 20 -x "http://127.0.0.1:$HTTP_PORT" -o /dev/null -w '%{http_code}' https://api.github.com/ 2>/dev/null || echo 000)
    if [ "$CODE" = "200" ]; then ok "CONNECT tunnel ke api.github.com:443"; else skip "CONNECT tunnel ($CODE, mungkin tanpa akses internet)"; fi
else
    skip "curl tidak tersedia"
fi

# ---------------------------------------------------------------------------
section "2. SOCKS5"
# ---------------------------------------------------------------------------
if command -v curl >/dev/null 2>&1; then
    CODE=$(curl -s -m 15 -x "socks5h://127.0.0.1:$SOCKS_PORT" -o /dev/null -w '%{http_code}' "http://127.0.0.1:$FIXTURE_PORT/json")
    if [ "$CODE" = "200" ]; then ok "SOCKS5 domain + HTTP"; else bad "SOCKS5 ($CODE)"; fi

    CODE=$(curl -s -m 20 -x "socks5h://127.0.0.1:$SOCKS_PORT" -o /dev/null -w '%{http_code}' https://api.github.com/ 2>/dev/null || echo 000)
    if [ "$CODE" = "200" ]; then ok "SOCKS5 ke HTTPS"; else skip "SOCKS5 ke HTTPS ($CODE)"; fi
else
    skip "curl tidak tersedia"
fi

# ---------------------------------------------------------------------------
section "3. Autentikasi"
# ---------------------------------------------------------------------------
"$PHP_BIN" "$ROOT/bin/proxy.php" up --port $((HTTP_PORT + 2)) --socks-port $((SOCKS_PORT + 2)) \
    --status-port 0 --username budi --password rahasia --require-auth \
    --no-banner --log-level warn --data-dir "$DATA_DIR" >/dev/null 2>&1 &
AUTH_PROXY_PID=$!
wait_port 127.0.0.1 $((HTTP_PORT + 2))

CODE=$(curl -s -m 10 -x "http://127.0.0.1:$((HTTP_PORT + 2))" -o /dev/null -w '%{http_code}' "http://127.0.0.1:$FIXTURE_PORT/json")
if [ "$CODE" = "407" ]; then ok "Tanpa kredensial -> 407"; else bad "407 ($CODE)"; fi

CODE=$(curl -s -m 10 -x "http://budi:rahasia@127.0.0.1:$((HTTP_PORT + 2))" -o /dev/null -w '%{http_code}' "http://127.0.0.1:$FIXTURE_PORT/json")
if [ "$CODE" = "200" ]; then ok "Dengan kredensial -> 200"; else bad "Auth benar ($CODE)"; fi

CODE=$(curl -s -m 10 -x "http://budi:salah@127.0.0.1:$((HTTP_PORT + 2))" -o /dev/null -w '%{http_code}' "http://127.0.0.1:$FIXTURE_PORT/json")
if [ "$CODE" = "407" ]; then ok "Password salah -> 407"; else bad "Auth salah ($CODE)"; fi

CODE=$(curl -s -m 10 -x "socks5h://budi:rahasia@127.0.0.1:$((SOCKS_PORT + 2))" -o /dev/null -w '%{http_code}' "http://127.0.0.1:$FIXTURE_PORT/json")
if [ "$CODE" = "200" ]; then ok "SOCKS5 user/pass benar -> 200"; else bad "SOCKS5 auth ($CODE)"; fi

kill "$AUTH_PROXY_PID" 2>/dev/null; AUTH_PROXY_PID=""

# ---------------------------------------------------------------------------
section "4. HTTPS interception (MITM)"
# ---------------------------------------------------------------------------
if "$PHP_BIN" -r 'exit(extension_loaded("openssl") ? 0 : 1);'; then
    # Server HTTPS self-signed sederhana sebagai target.
    FIXTURE_HTTPS="$ROOT/tests/fixtures/https_server.php"
    cat > "$FIXTURE_HTTPS" <<'PHP_FIXTURE'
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
PHP_FIXTURE
    HTTPS_PORT=$((HTTP_PORT + 3))
    "$PHP_BIN" "$FIXTURE_HTTPS" "$HTTPS_PORT" >/dev/null 2>&1 &
    HTTPS_FIXTURE_PID=$!
    wait_port 127.0.0.1 "$HTTPS_PORT"

    MITM_PORT=$((HTTP_PORT + 4))
    "$PHP_BIN" "$ROOT/bin/proxy.php" up --port "$MITM_PORT" --socks-port 0 --status-port 0 \
        --mitm --mitm-ports "$HTTPS_PORT" --no-verify \
        --no-banner --log-level warn --data-dir "$DATA_DIR" >/dev/null 2>&1 &
    MITM_PROXY_PID=$!
    wait_port 127.0.0.1 "$MITM_PORT"

    CA="$DATA_DIR/conf/ca/ca.pem"
    if [ -f "$CA" ]; then ok "Root CA dibuat otomatis"; else bad "Root CA tidak ada"; fi

    RESP=$(curl -s -m 20 -x "http://127.0.0.1:$MITM_PORT" --cacert "$CA" "https://127.0.0.1:$HTTPS_PORT/x")
    if printf '%s' "$RESP" | grep -q 'https-fixture'; then
        ok "MITM: TLS di-intercept & diteruskan (klien percaya CA)"
    else
        bad "MITM gagal ($(printf '%s' "$RESP" | head -c 80))" 
    fi

    CODE=$(curl -s -m 20 -x "http://127.0.0.1:$MITM_PORT" --cacert "$CA" -o /dev/null -w '%{http_code}' https://api.github.com/ 2>/dev/null | tr -dc '0-9')
    if [ "$CODE" = "200" ]; then ok "MITM ke internet (api.github.com) -> 200"; else skip "MITM internet ($CODE)"; fi

    kill "$MITM_PROXY_PID" 2>/dev/null; MITM_PROXY_PID=""
    kill "$HTTPS_FIXTURE_PID" 2>/dev/null; HTTPS_FIXTURE_PID=""
else
    skip "openssl tidak tersedia"
fi

# ---------------------------------------------------------------------------
section "5. Dashboard status"
# ---------------------------------------------------------------------------
if [ "$STATUS_PORT" -gt 0 ]; then
    if curl -s -m 5 "http://127.0.0.1:$STATUS_PORT/health" | grep -q '"ok":true'; then ok "/health"; else bad "/health"; fi
    if curl -s -m 5 "http://127.0.0.1:$STATUS_PORT/status" | grep -q 'PHPProxy'; then ok "/status (JSON)"; else bad "/status"; fi
    if curl -s -m 5 "http://127.0.0.1:$STATUS_PORT/" | grep -q 'PHPProxy'; then ok "/ (HTML dashboard)"; else bad "/ dashboard"; fi
    if curl -s -m 5 "http://127.0.0.1:$STATUS_PORT/metrics" | grep -q 'phpproxy_up 1'; then ok "/metrics (Prometheus)"; else bad "/metrics"; fi
    if curl -s -m 8 "http://127.0.0.1:$STATUS_PORT/diag" | grep -q '"checks"'; then ok "/diag (diagnostik proxy)"; else bad "/diag"; fi
fi

# ---------------------------------------------------------------------------
section "5b. Health check & keamanan (perilaku hosting)"
# ---------------------------------------------------------------------------
# Health check tanpa absolute-form (seperti probe hosting) harus 200, bukan 400.
if curl -s -m 8 "http://127.0.0.1:$HTTP_PORT/healthz" | grep -q '"ok":true'; then
    ok "GET /healthz -> 200 (health probe hosting)"
else
    bad "GET /healthz"
fi

# GET / dengan Host = alamat proxy sendiri tidak boleh membuat loop.
SELF_CODE=$(curl -s -m 8 -o /dev/null -w '%{http_code}' -H "Host: 127.0.0.1:$HTTP_PORT" "http://127.0.0.1:$HTTP_PORT/")
if [ "$SELF_CODE" = "200" ]; then ok "GET / dengan Host sendiri -> 200 (tanpa loop)"; else bad "self-host $SELF_CODE"; fi

# Port berisiko harus diblokir secara default (brief §12).
for BAD_PORT in 25 445 139; do
    BAD_CODE=$(curl -s -m 8 -o /dev/null -w '%{http_code}' -x "http://127.0.0.1:$HTTP_PORT" "http://127.0.0.1:$BAD_PORT/")
    if [ "$BAD_CODE" = "403" ]; then ok "deny-port default: port $BAD_PORT -> 403"; else bad "deny-port $BAD_PORT ($BAD_CODE)"; fi
done

# Open proxy harus ditolak sebelum listen (diuji TANPA PHPPROXY_TEST_MODE).
OPEN_OUT=$(env -u PHPPROXY_TEST_MODE "$PHP_BIN" "$ROOT/bin/proxy.php" up --no-banner \
    --listen 0.0.0.0 --port $((HTTP_PORT + 7)) --socks-port 0 --status-port 0 \
    --data-dir "$DATA_DIR-open" 2>&1 || true)
rm -rf "$DATA_DIR-open"
if printf '%s' "$OPEN_OUT" | grep -q 'OPEN PROXY'; then ok "open proxy ditolak tanpa kredensial"; else bad "open proxy guard"; fi

# Port dari SERVER_PORT dipakai bila --port tidak disebut.
SRV_PORT=$((HTTP_PORT + 8))
SRV_DATA=$DATA_DIR-envport
SERVER_PORT=$SRV_PORT PHPPROXY_DATA_DIR="$SRV_DATA" \
    "$PHP_BIN" "$ROOT/bin/proxy.php" up --no-banner --socks-port 0 --status-port 0 >/dev/null 2>&1 &
ENVPORT_PID=$!
wait_port 127.0.0.1 "$SRV_PORT"
if curl -s -m 6 "http://127.0.0.1:$SRV_PORT/healthz" | grep -q '"ok":true'; then
    ok "SERVER_PORT dipakai sebagai port proxy"
else
    bad "SERVER_PORT"
fi
kill "$ENVPORT_PID" 2>/dev/null
rm -rf "$SRV_DATA"

# ---------------------------------------------------------------------------
section "6. Mode web (public/index.php — Pterodactyl / PHP website)"
# ---------------------------------------------------------------------------
WEB_PORT=$((HTTP_PORT + 5))
"$PHP_BIN" -S "127.0.0.1:$WEB_PORT" -t "$ROOT/public" >/dev/null 2>&1 &
WEB_PID=$!
wait_port 127.0.0.1 "$WEB_PORT"

if curl -s -m 5 "http://127.0.0.1:$WEB_PORT/" | grep -q 'PHPProxy'; then ok "public/index.php terbuka (folder public/ ada)"; else bad "dashboard web"; fi
if curl -s -m 5 "http://127.0.0.1:$WEB_PORT/health" | grep -q '"ok"'; then ok "web /health"; else bad "web /health"; fi
if curl -s -m 5 "http://127.0.0.1:$WEB_PORT/status" | grep -q 'PHPProxy'; then ok "web /status"; else bad "web /status"; fi
CODE=$(curl -s -m 5 -o /dev/null -w '%{http_code}' "http://127.0.0.1:$WEB_PORT/run")
if [ "$CODE" = "403" ]; then ok "web /run menolak GET tanpa token (403)"; else bad "web /run guard ($CODE)"; fi
if curl -s -m 8 "http://127.0.0.1:$WEB_PORT/diag" | grep -q '"checks"'; then ok "web /diag (diagnostik)"; else bad "web /diag"; fi

kill "$WEB_PID" 2>/dev/null; WEB_PID=""

# ---------------------------------------------------------------------------
section "6b. Relay HTTP (public/fetch.php — jalur php-site)"
# ---------------------------------------------------------------------------
# Upstream lokal: membuktikan relay meneruskan, tanpa bergantung internet.
RELAY_UP_PORT=$((HTTP_PORT + 9))
RELAY_UP_FILE="$DATA_DIR-relay-up.php"
cat > "$RELAY_UP_FILE" <<'PHPEOF'
<?php
$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($p === '/json') {
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'method' => $_SERVER['REQUEST_METHOD']]);
    exit;
}
if ($p === '/big') { header('Content-Type: text/plain'); echo str_repeat('x', 200000); exit; }
if ($p === '/redir') { header('Location: /json', true, 302); exit; }
http_response_code(404); echo 'nope';
PHPEOF
"$PHP_BIN" -S "127.0.0.1:$RELAY_UP_PORT" "$RELAY_UP_FILE" >/dev/null 2>&1 &
RELAY_UP_PID=$!
wait_port 127.0.0.1 "$RELAY_UP_PORT"

RELAY_PORT=$((HTTP_PORT + 10))
RELAY_TOKEN_VAL="uji$(date +%s)rahasia"
RELAY_UP="http://127.0.0.1:$RELAY_UP_PORT/json"

RELAY_TOKEN="$RELAY_TOKEN_VAL" RELAY_ALLOW=127.0.0.1 RELAY_MAX_BYTES=100000 \
    "$PHP_BIN" -S "127.0.0.1:$RELAY_PORT" -t "$ROOT/public" >/dev/null 2>&1 &
RELAY_PID=$!
wait_port 127.0.0.1 "$RELAY_PORT"

CODE=$(curl -s -m 8 -o /dev/null -w '%{http_code}' "http://127.0.0.1:$RELAY_PORT/fetch.php?url=$RELAY_UP")
if [ "$CODE" = "403" ]; then ok "relay: tanpa token -> 403"; else bad "relay tanpa token ($CODE)"; fi

CODE=$(curl -s -m 10 -o /dev/null -w '%{http_code}' -H "X-Relay-Token: $RELAY_TOKEN_VAL" "http://127.0.0.1:$RELAY_PORT/fetch.php?url=$RELAY_UP")
if [ "$CODE" = "200" ]; then ok "relay: token benar -> 200"; else bad "relay token benar ($CODE)"; fi

BODY=$(curl -s -m 10 -X POST -H "X-Relay-Token: $RELAY_TOKEN_VAL" --data-binary '{"a":1}' "http://127.0.0.1:$RELAY_PORT/fetch.php?url=$RELAY_UP")
if printf '%s' "$BODY" | grep -q '"method":"POST"'; then ok "relay: method & body diteruskan"; else bad "relay POST"; fi

CODE=$(curl -s -m 8 -o /dev/null -w '%{http_code}' -H "X-Relay-Token: $RELAY_TOKEN_VAL" "http://127.0.0.1:$RELAY_PORT/fetch.php?url=https://api.github.com/")
if [ "$CODE" = "403" ]; then ok "relay: host di luar allowlist -> 403"; else bad "relay allowlist ($CODE)"; fi

CODE=$(curl -s -m 10 -o /dev/null -w '%{http_code}' -H "X-Relay-Token: $RELAY_TOKEN_VAL" "http://127.0.0.1:$RELAY_PORT/fetch.php?url=http://127.0.0.1:$RELAY_UP_PORT/redir")
if [ "$CODE" = "302" ]; then ok "relay: redirect tidak diikuti (302)"; else bad "relay redirect ($CODE)"; fi

CODE=$(curl -s -m 10 -o /dev/null -w '%{http_code}' -H "X-Relay-Token: $RELAY_TOKEN_VAL" "http://127.0.0.1:$RELAY_PORT/fetch.php?url=http://127.0.0.1:$RELAY_UP_PORT/big")
if [ "$CODE" = "413" ]; then ok "relay: respons kebesaran -> 413"; else bad "relay max bytes ($CODE)"; fi

# Tanpa RELAY_TOKEN relay harus mati total (503), bukan jadi pintu terbuka.
RELAY_OFF_PORT=$((HTTP_PORT + 11))
"$PHP_BIN" -S "127.0.0.1:$RELAY_OFF_PORT" -t "$ROOT/public" >/dev/null 2>&1 &
RELAY_OFF_PID=$!
wait_port 127.0.0.1 "$RELAY_OFF_PORT"
CODE=$(curl -s -m 8 -o /dev/null -w '%{http_code}' "http://127.0.0.1:$RELAY_OFF_PORT/fetch.php?url=$RELAY_UP")
if [ "$CODE" = "503" ]; then ok "relay: tanpa RELAY_TOKEN -> 503 (mati)"; else bad "relay tanpa token env ($CODE)"; fi
kill "$RELAY_OFF_PID" 2>/dev/null

kill "$RELAY_PID" 2>/dev/null
kill "$RELAY_UP_PID" 2>/dev/null
rm -f "$RELAY_UP_FILE"
kill "$PROXY_PID" 2>/dev/null; PROXY_PID=""
kill "$FIXTURE_PID" 2>/dev/null; FIXTURE_PID=""
sleep 0.4

say ""
say "-------------------------------------------"
printf 'Lulus: %s  Gagal: %s  Dilewati: %s\n' "$PASS" "$FAIL" "$SKIP"
[ "$FAIL" -eq 0 ] && say "Semua uji penting lulus." || say "Ada uji yang gagal."
[ "$FAIL" -eq 0 ]
