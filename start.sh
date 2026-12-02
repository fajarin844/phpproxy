#!/bin/sh
# =============================================================================
# PHPProxy — startup script OPSIONAL untuk Pterodactyl / Docker.
# Untuk pemakaian biasa Anda tidak butuh file ini: cukup `php phpproxy.php up`.
#
#   ./start.sh                 # mode proxy penuh (HTTP + SOCKS5)
#   MODE=web ./start.sh        # mode dashboard web (php -S di public/)
#   MODE=panel ./start.sh      # mode "website": jalan di background + php -S
#
# Port HTTP  : $SERVER_PORT (disuntik Pterodactyl) atau $PHPPROXY_PORT atau 8080
# Port SOCKS : $PHPPROXY_SOCKS_PORT atau 1080
# =============================================================================
set -u

DIR=$(cd "$(dirname "$0")" && pwd)
cd "$DIR" || exit 1

if command -v php >/dev/null 2>&1; then
    PHP=php
elif [ -x /usr/local/bin/php ]; then
    PHP=/usr/local/bin/php
elif [ -x /usr/bin/php ]; then
    PHP=/usr/bin/php
else
    echo "[PHPProxy] PHP tidak ditemukan di container ini."
    echo "[PHPProxy] Egg yang dipakai bukan egg PHP, atau image tidak memuat PHP."
    exit 1
fi

PORT=${SERVER_PORT:-${PHPPROXY_PORT:-8080}}
SOCKS_PORT=${PHPPROXY_SOCKS_PORT:-1080}
BIND=${PHPPROXY_LISTEN:-0.0.0.0}
MODE=${MODE:-proxy}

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
        echo "[PHPProxy] SOCKS5     : $BIND:$SOCKS_PORT"
        exec "$PHP" "$DIR/phpproxy.php" up --listen "$BIND" --port "$PORT" --socks-port "$SOCKS_PORT"
        ;;
esac
