#!/bin/sh
# =============================================================================
# PHPProxy — startup script OPSIONAL untuk Pterodactyl / Docker.
# Untuk pemakaian biasa Anda tidak butuh file ini: cukup `php phpproxy.php up`.
#
#   ./start.sh                 # mode proxy penuh (HTTP + SOCKS5)
#   MODE=web ./start.sh        # mode dashboard web (php -S di public/)
#   MODE=panel ./start.sh      # mode "website": jalan di background + php -S
#
# Port HTTP  : $SERVER_PORT / $PORT (disuntik hosting) atau $PHPPROXY_PORT atau 8080
# Port SOCKS : $PHPPROXY_SOCKS_PORT atau 1080
#
# Botkeep / hosting dengan port acak: proxy memakai port yang disuntik, dan
# SOCKS5 + dashboard dimatikan otomatis karena satu alokasi hanya punya satu
# port. Dashboard tetap bisa dipakai di port lain secara lokal.
# =============================================================================
set -u

DIR=$(cd "$(dirname "$0")" && pwd)
cd "$DIR" || exit 1

# Cari PHP CLI. Di image FrankenPHP, `php`/`frankenphp` bisa ada tanpa CLI —
# PHPPROXY_PHP_BINARY dipakai untuk menunjuk binary yang benar.
PHP=""
for candidate in "${PHPPROXY_PHP_BINARY:-}" "$(command -v php 2>/dev/null)" \
    /usr/local/bin/php /usr/bin/php /usr/local/php/bin/php; do
    [ -n "$candidate" ] || continue
    if [ -x "$candidate" ]; then :; else continue; fi
    case "$candidate" in
        *frankenphp*) continue ;;
    esac
    # Pastikan ini PHP yang bisa menjalankan skrip CLI.
    if "$candidate" -r 'exit(PHP_SAPI === "cli" ? 0 : 1);' >/dev/null 2>&1; then
        PHP="$candidate"
        break
    fi
done

if [ -z "$PHP" ]; then
    echo "[PHPProxy] PHP CLI tidak ditemukan di container ini."
    echo "[PHPProxy] Image mungkin hanya berisi FrankenPHP/web server, tanpa CLI."
    echo "[PHPProxy] Set PHPPROXY_PHP_BINARY=/path/ke/php, atau pakai image PHP biasa."
    exit 1
fi

MODE=${MODE:-proxy}

# Port HTTP: --port > PHPPROXY_PORT > SERVER_PORT > PORT > 8080
if [ -n "${PHPPROXY_PORT:-}" ]; then
    PORT=$PHPPROXY_PORT
elif [ -n "${SERVER_PORT:-}" ]; then
    PORT=$SERVER_PORT
elif [ -n "${PORT:-}" ]; then
    PORT=$PORT
else
    PORT=8080
fi

# Hosting yang menyuntik port (Botkeep/Railway/Fly/Pterodactyl) hanya memberi
# SATU port yang bisa diakses dari luar. Bila SOCKS5 ikut menyala di port lain,
# port itu tidak akan terjangkau — jadi matikan kecuali diminta eksplisit.
PORT_INJECTED=0
if [ -z "${PHPPROXY_PORT:-}" ] && { [ -n "${SERVER_PORT:-}" ] || [ -n "${PORT:-}" ]; }; then
    PORT_INJECTED=1
fi

if [ "${PHPPROXY_SINGLE_PORT:-}" = "1" ] || { [ "$PORT_INJECTED" = "1" ] && [ "${MODE:-proxy}" = "proxy" ]; }; then
    SOCKS_PORT=${PHPPROXY_SOCKS_PORT:-0}
else
    SOCKS_PORT=${PHPPROXY_SOCKS_PORT:-1080}
fi
BIND=${PHPPROXY_LISTEN:-0.0.0.0}

PHP_VERSION_STR=$($PHP -r 'echo PHP_VERSION;' 2>/dev/null | grep -oE '^[0-9]+\.[0-9]+\.[0-9]+[^ ]*' | head -1)
[ -z "$PHP_VERSION_STR" ] && PHP_VERSION_STR=$($PHP -v 2>/dev/null | grep -oE '^PHP [0-9]+\.[0-9]+\.[0-9]+[^ ]*' | head -1)
[ -z "$PHP_VERSION_STR" ] && PHP_VERSION_STR="(tidak terdeteksi)"
echo "[PHPProxy] PHP      : $PHP_VERSION_STR"
echo "[PHPProxy] Mode     : $MODE"
echo "[PHPProxy] Direktori: $DIR"

case "$MODE" in
    web)
        echo "[PHPProxy] Dashboard web di http://$BIND:$PORT/"
        exec "$PHP" -S "$BIND:$PORT" -t "$DIR/public"
        ;;
    panel)
        # Proxy HTTP (SERVER_PORT) dan dashboard TIDAK boleh berbagi port:
        # satu port hanya bisa dipakai satu listener. Dashboard pindah ke
        # PHPPROXY_WEB_PORT (default 8081, alokasi kedua di panel).
        WEB_PORT=${PHPPROXY_WEB_PORT:-8081}
        if [ "$WEB_PORT" = "$PORT" ]; then
            WEB_PORT=$((PORT + 1))
        fi

        echo "[PHPProxy] Menjalankan proxy di latar belakang (HTTP $PORT)..."
        # FALLBACK=0: kalau pcntl/posix tidak ada, jangan blokir foreground —
        # dashboard tetap tampil dan proxy bisa dinyalakan lewat POST /run.
        if ! PHPPROXY_FOREGROUND_FALLBACK=0 "$PHP" "$DIR/phpproxy.php" start --no-banner \
            --listen "$BIND" --port "$PORT" --socks-port "$SOCKS_PORT" --status-port 0; then
            echo "[PHPProxy] Proxy belum jalan otomatis (tanpa pcntl). Nyalakan lewat POST /run."
        fi

        # /run membaca env ini, jadi teruskan agar dashboard memakai port yang sama.
        PHPPROXY_PORT="$PORT"
        PHPPROXY_SOCKS_PORT="$SOCKS_PORT"
        PHPPROXY_LISTEN="$BIND"
        PHPPROXY_STATUS_PORT=0
        export PHPPROXY_PORT PHPPROXY_SOCKS_PORT PHPPROXY_LISTEN PHPPROXY_STATUS_PORT
        echo "[PHPProxy] Dashboard web di http://$BIND:$WEB_PORT/"
        exec "$PHP" -S "$BIND:$WEB_PORT" -t "$DIR/public"
        ;;
    *)
        echo "[PHPProxy] Proxy HTTP : $BIND:$PORT"
        if [ "$SOCKS_PORT" = "0" ]; then
            echo "[PHPProxy] SOCKS5     : nonaktif (satu port alokasi)"
        else
            echo "[PHPProxy] SOCKS5     : $BIND:$SOCKS_PORT"
        fi
        if [ "$SOCKS_PORT" = "0" ]; then
            exec "$PHP" "$DIR/phpproxy.php" up --listen "$BIND" --port "$PORT" \
                --socks-port 0 --status-port "${PHPPROXY_STATUS_PORT:-8081}"
        fi
        exec "$PHP" "$DIR/phpproxy.php" up --listen "$BIND" --port "$PORT" \
            --socks-port "$SOCKS_PORT" --status-port "${PHPPROXY_STATUS_PORT:-8081}"
        ;;
esac
