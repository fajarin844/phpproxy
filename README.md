# PHPProxy

**Server proxy HTTP + SOCKS5 (dan HTTPS interception) yang ditulis 100% dengan PHP murni** — tanpa Composer, tanpa ekstensi wajib di luar PHP inti, tanpa file biner tambahan.

Cukup satu perintah dan satu binary PHP:

```bash
php bin/proxy.php up
```

Lalu arahkan aplikasi/browser ke proxy:

| Jenis | Alamat |
|---|---|
| Proxy HTTP | `127.0.0.1:8080` |
| SOCKS5 | `127.0.0.1:1080` |
| Dashboard | <http://127.0.0.1:8081> |

```bash
curl -x http://127.0.0.1:8080 https://example.com
curl -x socks5h://127.0.0.1:1080 https://example.com
```

---

## Fitur

- **Proxy HTTP penuh** — metode apa pun (GET, POST, PUT, DELETE, PATCH, HEAD, OPTIONS), `Content-Length` maupun `Transfer-Encoding: chunked`, body diteruskan streaming (bukan ditampung di memori), keep-alive + pipelining.
- **Tunnel `CONNECT`** — HTTPS/WebSocket/TLS apa pun lewat tunnel byte-per-byte.
- **SOCKS5 (RFC 1928)** — IPv4, IPv6, dan nama domain (`socks5h`), plus autentikasi username/password (RFC 1929). Tidak butuh ekstensi `sockets`.
- **HTTPS interception / MITM (opsional)** — sertifikat per-host dibuat on-the-fly dengan root CA lokal (RSA 2048 + SAN), sehingga isi HTTPS bisa dibaca/di-log/dimodifikasi. Tanpa `--mitm`, HTTPS tetap ujung-ke-ujung.
- **Autentikasi Basic** untuk proxy HTTP dan user/pass untuk SOCKS5, timing-safe (`hash_equals`).
- **Dashboard status** — HTML realtime, JSON, health check, metrik Prometheus, dan unduhan `ca.pem`.
- **Whitelist host & pemblokiran port** — mis. blokir SMTP keluar supaya proxy tidak disalahgunakan.
- **Rantai upstream proxy** — teruskan ke proxy lain (mis. Tor/VPN) via `--upstream`.
- **Daemon** (`start`/`stop`/`status`/`restart`), file PID, rotasi-safe log file.
- **Portabel** — Linux, macOS, Windows, Termux/Android. Tanpa `pcntl`/`posix` tetap jalan (mode foreground).
- **Satu proses, event loop `stream_select()`** — tidak perlu worker/fork.

---

## Persyaratan

- **PHP 8.0+** (disarankan 8.1+), dengan fungsi stream standar (`stream_socket_server`, `stream_socket_client`, `stream_select`) — tersedia di semua build PHP normal.
- Untuk **MITM**: ekstensi `openssl` (bawaan hampir semua distribusi).
- Untuk **daemon** (`start`): ekstensi `pcntl` + `posix` (Linux/macOS). Tanpa itu gunakan `up` di foreground.

Cek lingkungan dengan:

```bash
php bin/proxy.php test
```

Contoh keluaran:

```
Pemeriksaan lingkungan PHPProxy
------------------------------------------
PHP >= 8.0                   [ OK ]
stream_socket_server         [ OK ]
stream_socket_client         [ OK ]
stream_select                [ OK ]
openssl (MITM)               [ OK ]
pcntl (daemon/signal)        [ OK ]
posix (daemon)               [ OK ]
sockets (opsional)           [ OK ]
------------------------------------------
PHP 8.5.12 · Linux · cli
Data dir default: /home/user/.phpproxy
```

> Di PHP yang tidak punya OpenSSL, semua fitur tetap berjalan kecuali MITM.

---

## Instalasi

Tidak ada dependensi. Cukup salin folder ini:

```bash
git clone <repo> phpproxy
cd phpproxy
php bin/proxy.php up
```

Atau ambil hanya dua hal — folder `src/` dan `bin/proxy.php` — lalu jalankan.

### Menjalankan lebih permanen

**Linux (systemd)** — buat `/etc/systemd/system/phpproxy.service`:

```ini
[Unit]
Description=PHPProxy (HTTP + SOCKS5 proxy)
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=nobody
ExecStart=/usr/bin/php /opt/phpproxy/bin/proxy.php up --no-banner
Environment=PHPPROXY_DATA_DIR=/var/lib/phpproxy
Restart=on-failure
NoNewPrivileges=true
ProtectSystem=full
PrivateTmp=true

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now phpproxy
```

**Android/Termux**:

```bash
pkg install php
php bin/proxy.php up --listen 0.0.0.0
```

**Windows** (PowerShell):

```powershell
php .\bin\proxy.php up
```

---

## Perintah

```bash
php bin/proxy.php up [opsi]        # jalankan proxy (foreground)
php bin/proxy.php start [opsi]     # jalankan di latar belakang (daemon)
php bin/proxy.php stop             # hentikan proses
php bin/proxy.php restart [opsi]   # restart
php bin/proxy.php status           # proses + statistik ringkas
php bin/proxy.php ca init          # buat root CA (untuk --mitm)
php bin/proxy.php ca show          # info CA + cara instal
php bin/proxy.php ca export [file] # ekspor ca.pem
php bin/proxy.php test             # cek lingkungan PHP
php bin/proxy.php version
```

### Semua opsi

| Opsi | Default | Keterangan |
|---|---|---|
| `--port <n>` | `8080` | Port proxy HTTP (`CONNECT` + absolute-form) |
| `--socks-port <n>` | `1080` | Port SOCKS5 (`0` = nonaktif) |
| `--proxy-port <n>` | mati | Port proxy HTTP kedua (untuk VPN yang hanya membuka port 80) |
| `--status-port <n>` | `8081` | Port dashboard (`0` = nonaktif) |
| `--listen <ip>` | `0.0.0.0` | Alamat bind |
| `--username` / `--password` | kosong | Kredensial untuk HTTP Basic & SOCKS5 user/pass |
| `--require-auth` | mati | Tolak klien tanpa kredensial |
| `--mitm` | mati | Aktifkan HTTPS interception |
| `--mitm-ports <daftar>` | `443` | Port yang di-intercept, mis. `443,8443` atau `*` |
| `--allow <daftar>` | semua | Whitelist host, mis. `*.google.com,github.com` |
| `--deny-port <daftar>` | kosong | Port diblokir, mis. `25,465,587` |
| `--upstream <url>` | kosong | Rantai ke proxy lain: `http://user:pass@host:port` |
| `--data-dir <dir>` | `~/.phpproxy` | Direktori data (CA, cert, log, pid) |
| `--log-level <level>` | `info` | `debug`, `info`, `warn`, `error`, `off` |
| `--log-file <file>` | kosong | Tulis log ke file (append) |
| `--timeout <detik>` | `10` | Timeout koneksi upstream |
| `--idle-timeout <detik>` | `120` | Putus koneksi idle |
| `--max-conn <n>` | `512` | Batas koneksi simultan |
| `--verify-upstream` / `--no-verify` | verifikasi | Aktifkan/matikan verifikasi sertifikat server asli |
| `--ca-file <path>` | auto | CA bundle untuk verifikasi server asli |
| `--daemon` | mati | Setara `start` |
| `--no-banner` | — | Sembunyikan banner |

Variabel environment tambahan: `PHPPROXY_PANEL_TOKEN` (token untuk `/run` & `/stop`),
`PHPPROXY_ALLOW_REMOTE_RUN=1` (izinkan `/run` tanpa token — tidak disarankan),
`PHPPROXY_PHP_BINARY` (binary PHP yang dipakai `/run`), `MODE` & `SERVER_PORT`
(dipakai `start.sh`).

### Konfigurasi lewat environment

Semua opsi juga terbaca dari environment (opsi CLI menimpanya):

```bash
PHPPROXY_PORT=9090 PHPPROXY_SOCKS_PORT=1081 PHPPROXY_MITM=1 php bin/proxy.php up
```

`PHPPROXY_LISTEN`, `PHPPROXY_PORT`, `PHPPROXY_SOCKS_PORT`, `PHPPROXY_PROXY_PORT`,
`PHPPROXY_STATUS_PORT`, `PHPPROXY_MITM`, `PHPPROXY_MITM_PORTS`, `PHPPROXY_USER`,
`PHPPROXY_PASS`, `PHPPROXY_REQUIRE_AUTH`, `PHPPROXY_DATA_DIR`, `PHPPROXY_LOG_LEVEL`,
`PHPPROXY_LOG_FILE`, `PHPPROXY_UPSTREAM`, `PHPPROXY_TIMEOUT`, `PHPPROXY_IDLE_TIMEOUT`,
`PHPPROXY_MAX_CONN`, `PHPPROXY_ALLOW`, `PHPPROXY_DENY_PORT`, `PHPPROXY_STATUS_TOKEN`.

---

## Konfigurasi klien

**curl**

```bash
curl -x http://127.0.0.1:8080 http://example.com
curl -x http://127.0.0.1:8080 https://example.com
curl -x socks5h://127.0.0.1:1080 https://example.com
```

**Firefox** — Settings → Network Settings → Manual proxy configuration:
HTTP Proxy `127.0.0.1:8080`, SOCKS Host `127.0.0.1:1080` (SOCKS v5),
centang *Proxy DNS when using SOCKS v5*.

**Chrome/Edge** — ikuti pengaturan sistem, atau jalankan:

```bash
google-chrome --proxy-server="http://127.0.0.1:8080"
google-chrome --proxy-server="socks5://127.0.0.1:1080"
```

**Windows (setelan sistem)**:

```powershell
netsh winhttp set proxy 127.0.0.1:8080
# hapus: netsh winhttp reset proxy
```

**Linux (GNOME)**:

```bash
gsettings set org.gnome.system.proxy mode 'manual'
gsettings set org.gnome.system.proxy.http host '127.0.0.1'
gsettings set org.gnome.system.proxy.http port 8080
gsettings set org.gnome.system.proxy.https host '127.0.0.1'
gsettings set org.gnome.system.proxy.https port 8080
gsettings set org.gnome.system.proxy ignore-hosts "['localhost', '127.0.0.0/8', '::1']"
```

**Git / npm / pip / Docker**:

```bash
git config --global http.proxy http://127.0.0.1:8080
npm config set proxy http://127.0.0.1:8080
pip install --proxy http://127.0.0.1:8080 requests
```

---

## Menjalankan di Pterodactyl / panel game hosting

Pterodactyl **bukan** tempat ideal untuk proxy: panel menjalankan *satu* proses
foreground dan menganggap proses berhenti = server crash. Tapi PHPProxy bisa
diadaptasi. Tiga hal yang perlu dipahami:

1. Pesan seperti `Botkeep PHP website startup error: /home/container/public does not exist`
   berasal dari **egg/startup command** yang dipakai, bukan dari PHPProxy.
   Egg "PHP website" membutuhkan folder `public/` — sekarang folder itu **ada**
   di repo ini, jadi error tersebut tidak muncul lagi.
2. Mode `start` (daemon) membutuhkan `pcntl`+`posix`. Di image PHP Pterodactyl
   biasanya tersedia; bila tidak, PHPProxy otomatis jalan di foreground.
3. Proxy hanya bisa diakses lewat **port yang diizinkan** (Allocation) di panel.

### Repo ini sekarang menyertakan

```
public/index.php   dashboard web + /status /health /metrics /diag /ca.pem
public/.htaccess   routing Apache
start.sh           startup script untuk Pterodactyl (3 mode)
```

### Cara 1 — Egg "PHP website" (paling mudah)

Startup command egg tersebut umumnya berbentuk:

```sh
if [ -f /home/container/public/index.php ]; then /usr/local/bin/php /home/container/public/index.php; else echo "..."; fi
```

Setelah menarik repo ini ke `/home/container`, file `public/index.php` sudah ada,
sehingga server tidak lagi crash dan panel menampilkan dashboard PHPProxy.

> Dashboard ini **tidak** menerima koneksi proxy (FPM/Apache bukan server socket).
> Untuk proxy sungguhan gunakan Cara 2.

### Cara 2 — Egg PHP/Python generik + `start.sh` (mode proxy)

Buat egg baru (atau ubah egg yang ada) dengan:

**Docker image:** `ghcr.io/pterodactyl/yolks:php_8.3` (atau image PHP lain yang ada).

**Startup command:**

```sh
if [ -f /home/container/start.sh ]; then /bin/sh /home/container/start.sh; else /usr/local/bin/php /home/container/bin/proxy.php up; fi
```

**Environment / variabel egg:**

| Variabel | Default | Keterangan |
|---|---|---|
| `MODE` | `proxy` | `proxy` = HTTP+SOCKS5, `web` = dashboard saja, `panel` = keduanya |
| `PHPPROXY_SOCKS_PORT` | `1080` | Port SOCKS5 (harus ada di Allocation) |
| `PHPPROXY_LISTEN` | `0.0.0.0` | Alamat bind |
| `PHPPROXY_LOG_LEVEL` | `info` | Level log |
| `PHPPROXY_WEB_PORT` | `8081` | Port dashboard pada `MODE=panel` |
| `PHPPROXY_PANEL_TOKEN` | kosong | Token untuk `POST /run` & `/stop` |
| `PHPPROXY_USER` / `PHPPROXY_PASS` | kosong | Aktifkan autentikasi |

`SERVER_PORT` disuntik otomatis oleh Pterodactyl dan dipakai sebagai port proxy HTTP.

Lalu di tab **Network** tambahkan Allocation untuk port `8080` (HTTP proxy) dan
`1080` (SOCKS5). Alamat proxy menjadi `IP:PORT_ALLOCATION`.

> **Penting:** port proxy akan tampil sebagai port server di panel. Agar tidak
> dipakai orang lain, selalu set `PHPPROXY_USER` + `PHPPROXY_PASS` +
> `PHPPROXY_REQUIRE_AUTH=1`.

### Cara 3 — Dashboard web + proxy dari browser (`/run`)

Mode `panel` menjalankan proxy di latar belakang lalu menyajikan dashboard lewat
`php -S`:

```sh
MODE=panel /bin/sh start.sh
```

**Port dipisah** agar tidak bentrok (satu port hanya untuk satu listener):

| Layanan | Port |
|---|---|
| Proxy HTTP | `$SERVER_PORT` (alokasi utama, mis. 8080) |
| SOCKS5 | `$PHPPROXY_SOCKS_PORT` (default 1080) |
| Dashboard | `$PHPPROXY_WEB_PORT` (default 8081) |

Jadi di panel Anda perlu **tiga** allocation: 8080, 1080, dan 8081.
Dashboard selalu memakai `PHPPROXY_WEB_PORT`; bila angka itu sama dengan
`$SERVER_PORT`, `start.sh` otomatis memakai `port + 1`.

Dashboard menyediakan tombol endpoint `POST /run` untuk menyalakan proxy dari web,
serta **`GET /diag`** yang melaporkan otomatis kenapa proxy belum jalan:

```json
{
  "ok": true, "running": false, "php": "8.5.12", "sapi": "frankenphp",
  "checks": [
    {"check": "stream_socket_server", "ok": true,  "detail": "tersedia"},
    {"check": "pcntl (daemon)",       "ok": false, "detail": "tidak ada — mode start tidak bisa daemon"},
    {"check": "Binary PHP (/run)",    "ok": false, "detail": "/usr/local/bin/frankenphp ← bukan CLI php; set PHPPROXY_PHP_BINARY"},
    {"check": "Port HTTP 8080",       "ok": false, "detail": "TERTUTUP (Connection refused)"}
  ]
}
```
Aktifkan token agar aman:

```bash
PHPPROXY_PANEL_TOKEN=rahasia MODE=panel /bin/sh start.sh

curl -X POST -H "X-Proxy-Token: rahasia" http://IP:PORT/run    # nyalakan
curl -X POST -H "X-Proxy-Token: rahasia" http://IP:PORT/stop   # matikan
curl http://IP:PORT/status                                     # cek status
```

Tanpa `PHPPROXY_PANEL_TOKEN`, `/run` dan `/stop` **ditolak** (403) kecuali
`PHPPROXY_ALLOW_REMOTE_RUN=1` diset.

### Catatan penting di Pterodactyl

- Jangan pakai `MODE=web` lalu mengira itu proxy — halaman web tidak bisa meneruskan koneksi proxy.
- `start.sh` mencari `php` di `PATH`, lalu `/usr/local/bin/php`, lalu `/usr/bin/php`. Kalau tidak ada, berarti image bukan PHP.
- Panel akan menampilkan status **berjalan** selama proses foreground (`start.sh`) hidup.
- Tanpa ekstensi `pcntl`/`posix` (image minimal), `MODE=panel` tetap menyajikan dashboard;
  nyalakan proxy lewat tombol **Nyalakan proxy** (atau `POST /run`).
- `MODE=web` memakai `$SERVER_PORT` untuk dashboard karena tidak menjalankan proxy.
- Batas RAM panel: proxy mentransfer data streaming, tapi mitm/multi-koneksi bisa memakan memori; mulai dari 512 MB.
- Jangan mengaktifkan `--mitm` di server publik.

## HTTPS interception (MITM)

Secara default, permintaan `https://` diteruskan sebagai tunnel TLS buta — proxy tidak bisa melihat isinya (sama seperti proxy pada umumnya). Dengan `--mitm`, PHPProxy melakukan terminasi TLS:

```
klien ──TLS(sertifikat dari CA lokal)──► PHPProxy ──TLS(sertifikat asli)──► server
```

### Langkah

1. Jalankan dengan MITM:

   ```bash
   php bin/proxy.php up --mitm
   ```

   Root CA otomatis dibuat di `~/.phpproxy/conf/ca/ca.pem`.

2. Pasang CA tersebut di perangkat klien:

   | Sistem | Perintah |
   |---|---|
   | Debian/Ubuntu | `sudo cp ca.pem /usr/local/share/ca-certificates/phpproxy.crt && sudo update-ca-certificates` |
   | Fedora/RHEL | `sudo cp ca.pem /etc/pki/ca-trust/source/anchors/phpproxy.pem && sudo update-ca-trust` |
   | macOS | `sudo security add-trusted-cert -d -r trustRoot -k /Library/Keychains/System.keychain ca.pem` |
   | Windows | `certutil -addstore -f "ROOT" ca.pem` |
   | Android | Setelan → Keamanan → Instal sertifikat → Sertifikat CA |
   | Firefox | Settings → Privacy → Certificates → View Certificates → Authorities → Import |

   `ca.pem` juga bisa diunduh dari dashboard: <http://127.0.0.1:8081/ca.pem>

3. Uji:

   ```bash
   curl -x http://127.0.0.1:8080 --cacert ~/.phpproxy/conf/ca/ca.pem https://api.github.com/
   ```

> **Catatan:** hanya lakukan MITM pada perangkat/jaringan milik Anda sendiri. Aplikasi dengan *certificate pinning* akan menolak sertifikat hasil intercept — itu memang disengaja.

Port yang di-intercept dapat diatur: `--mitm-ports 443` (default), `--mitm-ports 443,8443`, atau `--mitm-ports *`.

---

## SOCKS5

Mendukung `CONNECT` untuk IPv4/IPv6/domain. UDP ASSOCIATE dan BIND tidak didukung (dijawab `command not supported`).

```bash
curl -x socks5h://127.0.0.1:1080 https://example.com   # DNS di-resolve proxy
curl -x socks5://127.0.0.1:1080  https://example.com   # DNS di-resolve klien
```

Dengan autentikasi:

```bash
php bin/proxy.php up --username budi --password rahasia --require-auth
curl -x socks5h://budi:rahasia@127.0.0.1:1080 https://example.com
```

---

## Dashboard & API status

<http://127.0.0.1:8081>

| Endpoint | Isi |
|---|---|
| `/` | Dashboard HTML (auto-refresh 5 detik) |
| `/status` | Statistik JSON (uptime, request, byte, host teratas, memori) |
| `/health` | `{"ok":true}` untuk health check |
| `/metrics` | Metrik format Prometheus |
| `/ca.pem` | Unduh sertifikat root CA |

Lindungi dashboard dengan token:

```bash
PHPPROXY_STATUS_TOKEN=rahasia php bin/proxy.php up
curl -H "X-Proxy-Token: rahasia" http://127.0.0.1:8081/status
```

---

## Struktur proyek

```
phpproxy/
├── bin/proxy.php            # entry point CLI
├── public/index.php         # dashboard web + /status, /run, /stop (Pterodactyl/hosting)
├── src/
│   ├── Cli.php              # perintah & parsing opsi
│   ├── Config.php           # konfigurasi (CLI + env)
│   ├── ProxyServer.php      # listener, event loop, filter host/port
│   ├── HttpProxySession.php # sesi proxy HTTP (CONNECT, MITM, upgrade)
│   ├── Socks5Session.php    # sesi SOCKS5 (RFC 1928/1929)
│   ├── StatusSession.php    # dashboard & API status
│   ├── Session.php          # basis sesi + koneksi upstream/TLS
│   ├── Http.php             # utilitas HTTP/1.x
│   ├── HttpStreamParser.php # pembaca HTTP streaming
│   ├── BodyFramer.php       # pelacak framing body
│   ├── CertificateAuthority.php # root CA & sertifikat per-host
│   ├── Metrics.php          # penghitung statistik
│   ├── Logger.php           # log ke console/file
│   ├── Paths.php            # tata letak direktori data
│   └── ProtocolException.php
└── tests/
    ├── run.sh               # uji end-to-end
    └── fixtures/router.php  # server uji (php -S)
```

Data runtime (default `~/.phpproxy`):

```
~/.phpproxy/
├── conf/ca/ca.pem, ca.key, meta.json   # root CA MITM
├── cache/certs/<host>.pem, .key        # sertifikat per-host (cache)
├── logs/                               # log bila --log-file dipakai
├── roots/                              # ruang kerja
├── phpproxy.pid                        # PID proses
└── state.json                          # port aktif (untuk status/stop)
```

---

## Cara kerja singkat

- **Event loop** — satu proses; `stream_select()` menunggu koneksi masuk pada semua listener. Begitu ada klien, sesi ditangani sampai selesai. Sederhana dan dapat diandalkan di semua platform PHP.
- **Proxy HTTP** — request `GET http://host/path` di-parse, header hop-by-hop dibersihkan, lalu diteruskan dengan `Host` yang dinormalisasi. Body mengalir per potongan sesuai framing (`Content-Length`/`chunked`) tanpa ditampung utuh.
- **`CONNECT`** — dibalas `200 Connection Established`, lalu data dialirkan dua arah. Bila `--mitm` aktif dan byte pertama adalah TLS handshake (`0x16`), proxy melakukan terminasi TLS dengan sertifikat buatan CA lokal, lalu memproses HTTP di dalamnya.
- **MITM** — root CA disimpan di disk; sertifikat leaf per host dibuat saat pertama diminta (dengan SAN, SHA-256, masa berlaku 365 hari) dan di-cache. Koneksi ke server asli dilakukan dengan TLS terpisah.
- **SOCKS5** — handshake versi/metode, opsional autentikasi, lalu `CONNECT` ke target; sisa byte dari handshake langsung dialirkan.

---

## Pengujian

```bash
sh tests/run.sh
```

Skrip akan menyalakan fixture `php -S`, menjalankan proxy, lalu menguji HTTP (GET/POST/keep-alive/chunked/2 MB), `CONNECT`, SOCKS5, autentikasi, MITM dengan CA lokal, dan dashboard. Contoh keluaran:

```
== 1. Proxy HTTP ==
  OK   GET absolute-form
  OK   POST body diteruskan utuh
  OK   Keep-alive: 3 request ke host sama
  OK   Transfer-Encoding: chunked
  OK   Body 2 MB utuh
  OK   CONNECT tunnel ke api.github.com:443
== 4. HTTPS interception (MITM) ==
  OK   Root CA dibuat otomatis
  OK   MITM: TLS di-intercept & diteruskan (klien percaya CA)

Lulus: 20  Gagal: 0  Dilewati: 1
```

---

## Keamanan & batasan

- Proxy terbuka di `0.0.0.0` secara default. **Gunakan `--username`/`--password --require-auth`, firewall, atau `--listen 127.0.0.1` bila tidak ingin diakses dari jaringan.**
- Blokir port berisiko agar tidak dipakai menyalahgunakan jaringan Anda: `--deny-port 25,465,587,23`.
- Batasi tujuan dengan `--allow` bila proxy diekspos ke publik.
- Daemon memerlukan `pcntl`+`posix`; tanpa itu jalankan `up` di bawah `systemd`/`supervisor`/`tmux`.
- `stream_select()` praktis dibatasi ~1024 file descriptor; batas koneksi default 512.
- HTTP/2 tidak didukung (diteruskan sebagai HTTP/1.1); `UDP ASSOCIATE` SOCKS5 tidak didukung.
- Upgrade `101 Switching Protocols` didukung (WebSocket), termasuk di dalam MITM.
- Tidak ada pencatatan isi trafik (body) ke disk — hanya statistik dan log akses ringkas.

---

## Lisensi

MIT — lihat [LICENSE](LICENSE).
