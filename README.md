# PHPProxy

**Proxy HTTP + SOCKS5 dalam satu file PHP.** Tanpa Composer, tanpa instalasi, tanpa dependensi.

## ⚠️ Butuh CLI, bukan web server

PHPProxy **harus dijalankan dari terminal/SSH** (PHP CLI):

```bash
php phpproxy.php up      # benar
```

Kalau file ini dibuka lewat Apache/Nginx/FPM/frankenphp (`https://situs-anda/phpproxy.php`),
proxy **tidak akan jalan** — web server hanya memproses satu request lalu selesai,
sedangkan proxy harus menahan koneksi terus-menerus. Akses seperti itu akan
menampilkan pesan yang menjelaskan hal ini.

Butuh: **akses shell/SSH ke server** (atau VPS, atau komputer sendiri). Panel web
saja tidak cukup.

## Pakai (3 langkah)

1. Punya **PHP 8.0+** (`php -v`). Windows: unduh zip di <https://windows.php.net/download/>, ekstrak ke `C:\php`, tambahkan ke PATH.
2. Unduh **[`phpproxy.php`](phpproxy.php)** — satu file itu adalah seluruh program.
3. Jalankan:

```bash
php phpproxy.php up
```

Selesai. Proxy menyala di:

| Jenis | Alamat |
|---|---|
| HTTP proxy | `127.0.0.1:8080` |
| SOCKS5 | `127.0.0.1:1080` |
| Dashboard | <http://127.0.0.1:8081> |

Uji:

```bash
curl -x http://127.0.0.1:8080 https://api.github.com/
curl -x socks5h://127.0.0.1:1080 https://api.github.com/
```

> **Satu file, tanpa instalasi, tanpa config.** Semua opsi punya default yang langsung jalan.

## Perintah

```bash
php phpproxy.php up        # jalankan (foreground, Ctrl+C untuk berhenti)
php phpproxy.php start     # jalankan di latar belakang
php phpproxy.php status    # cek status + port aktif
php phpproxy.php stop      # hentikan
php phpproxy.php restart   # hentikan lalu jalankan lagi (latar belakang)
```

Butuh proxy dari perangkat lain (HP, TV, laptop lain)? Cukup satu tambahan:

```bash
php phpproxy.php up --listen 0.0.0.0 --username budi --password rahasia --require-auth
```

Lalu di perangkat itu isi proxy `IP_KOMPUTER:8080` dengan user/pass di atas. Jangan lupa buka port di firewall.

## Opsi yang sering dipakai

| Opsi | Default | Keterangan |
|---|---|---|
| `--port <n>` | `8080` | Port HTTP proxy |
| `--socks-port <n>` | `1080` | Port SOCKS5 (`0` = mati) |
| `--listen <ip>` | `0.0.0.0` | Alamat bind |
| `--username` / `--password` | kosong | Login proxy |
| `--require-auth` | mati | Tolak klien tanpa login |
| `--status-port <n>` | `8081` | Dashboard (`0` = mati) |
| `--mitm` | mati | Intersepsi HTTPS (butuh `openssl`) |
| `--allow` / `--deny-port` | semua | Batasi tujuan |

Semua opsi juga bisa lewat environment (`PHPPROXY_PORT`, `PHPPROXY_USER`, …) atau `php phpproxy.php help`.

## Kalau mau otomatis hidup

**Linux (systemd)** — `/etc/systemd/system/phpproxy.service`:

```ini
[Unit]
Description=PHPProxy
After=network-online.target

[Service]
ExecStart=/usr/bin/php /opt/phpproxy/phpproxy.php up --no-banner
Restart=always

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl enable --now phpproxy
```

**Windows** — buat `jalankan-proxy.bat` di folder yang sama:

```bat
@echo off
php phpproxy.php up
pause
```

Klik dua kali untuk menyalakan.

## Memasang di klien

| Klien | Setelan |
|---|---|
| Firefox | Settings → Network → Manual → HTTP Proxy `127.0.0.1:8080`, SOCKS v5 `127.0.0.1:1080` |
| Chrome | `chrome.exe --proxy-server="http://127.0.0.1:8080"` |
| Windows | `netsh winhttp set proxy 127.0.0.1:8080` |
| curl | `curl -x http://127.0.0.1:8080 URL` |
| git | `git config --global http.proxy http://127.0.0.1:8080` |
| npm | `npm config set proxy http://127.0.0.1:8080` |

## Struktur (kalau mau mengubah kode)

```
phpproxy.php        ← file tunggal siap pakai (hasil build, jangan diedit)
src/                ← sumber sebenarnya
bin/proxy.php       ← entry point versi modular
tools/build-single.php  ← gabungkan src/ → phpproxy.php
tests/run.sh        ← uji otomatis
public/, start.sh   ← opsional, khusus Pterodactyl (tidak perlu untuk pemakaian biasa)
```

Setelah mengubah `src/`, jalankan ulang `php tools/build-single.php`.

---

## Deploy di Botkeep (workload `php-site` / FrankenPHP)

Botkeep memberi **satu** port acak (mis. `61422`) dan runtime `php-site`
menjalankan FrankenPHP yang melayani `public/`. Untuk menjadikan **proxy**
yang memegang port itu, jangan pakai runtime `php-site` + Caddy — ganti
Start Command ke `start.sh`:

```
sh /home/container/start.sh
```

`start.sh` akan:

1. mencari PHP **CLI** (bukan `frankenphp`; kalau tidak ada, set `PHPPROXY_PHP_BINARY=/path/ke/php`);
2. memakai `$PORT` / `$SERVER_PORT` yang disuntik Botkeep sebagai port proxy HTTP;
3. **mematikan SOCKS5** otomatis karena hanya satu port yang terekspos;
4. tetap menyalakan dashboard di `8081` **lokal** (tidak terekspos, untuk diagnosa via console).

Environment yang perlu diisi di panel:

| Variable | Nilai |
|---|---|
| `PHPPROXY_USER` | nama user (mis. `as`) |
| `PHPPROXY_PASS` **atau** `PHPPROXY_PASSWORD` | acak 32+ karakter |
| `PHPPROXY_REQUIRE_AUTH` | `1` |
| `PHPPROXY_ALLOW` | opsional, mis. `*.github.com,api.telegram.org` |
| `PHPPROXY_DENY_PORT` | `25,465,587` (cegah spam) |

Setelah restart, cek dari dalam console:

```bash
php phpproxy.php status
curl -x http://127.0.0.1:$PORT -o /dev/null -w '%{http_code}\n' https://api.github.com/
```

> **Batas jujur:** proxy HTTP butuh koneksi TCP **polos**. Bila port Botkeep
> hanya meneruskan HTTP/TLS lewat edge mereka, klien `curl -x` biasa mungkin
> tetap gagal. Uji dengan `curl -x http://nodeXX.botkeep.cloud:PORT ...` dulu
> sebelum menganggapnya jalan.

## Hosting yang memberi port acak (Botkeep, Railway, dsb.)

Bila server menyuntik port lewat environment (`PORT` atau `SERVER_PORT`),
PHPProxy otomatis memakainya sebagai port proxy HTTP — tidak perlu diatur:

```bash
php phpproxy.php up --socks-port 0 --status-port 0
# dengan PORT=32728 -> proxy menempel di 0.0.0.0:32728
```

Aturan: `--port` > `PHPPROXY_PORT` > `$SERVER_PORT` > `$PORT` > `8080`.

Di Botkeep, port acak itu juga harus dipakai untuk semua layanan lain — jadi
matikan SOCKS5/dashboard (`--socks-port 0 --status-port 0`) agar tidak bentrok,
atau set `PHPPROXY_SOCKS_PORT` ke port lain bila ada.

Contoh environment di panel Botkeep:

| Variable | Nilai |
|---|---|
| `PHPPROXY_USER` | `budi` |
| `PHPPROXY_PASS` | password kuat |
| `PHPPROXY_REQUIRE_AUTH` | `1` |

Start command: `php phpproxy.php up --listen 0.0.0.0 --socks-port 0 --status-port 0`

> HTTP proxy di atas HTTPS publik Botkeep hanya berguna bila klien Anda bisa
> mengirim request proxy dalam bentuk absolute-form lewat domain itu. Untuk
> sebagian besar klien (browser, curl `-x https://...`), ini **tidak** berfungsi —
> proxy HTTP diharapkan berupa koneksi TCP polos. Jadi mode ini cocok untuk
> pemakaian internal/klien khusus, bukan pengganti proxy biasa.

---

## Detail teknis

- Proxy HTTP penuh: metode apa pun, `Content-Length` maupun `Transfer-Encoding: chunked`, body streaming, keep-alive + pipelining.
- `CONNECT` untuk HTTPS/WebSocket/TLS apa pun (tunnel byte-per-byte).
- SOCKS5 RFC 1928/1929: IPv4, IPv6, domain (`socks5h`), user/pass. Tidak butuh ekstensi `sockets`.
- MITM opsional (RSA 2048 + SAN, root CA lokal) untuk membaca isi HTTPS; tanpa `--mitm` HTTPS tetap ujung-ke-ujung.
- Auth timing-safe (`hash_equals`), whitelist host, blokir port keluar, rantai `--upstream`.
- Satu proses, event loop `stream_select()`; tanpa `pcntl`/`posix` tetap jalan di foreground.
- Portabel: Linux, macOS, Windows, Termux.

Ketersediaan: cek dengan `php phpproxy.php test`.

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

## HTTPS interception (MITM)

Secara default, permintaan `https://` diteruskan sebagai tunnel TLS buta — proxy tidak bisa melihat isinya (sama seperti proxy pada umumnya). Dengan `--mitm`, PHPProxy melakukan terminasi TLS:

```
klien ──TLS(sertifikat dari CA lokal)──► PHPProxy ──TLS(sertifikat asli)──► server
```

### Langkah

1. Jalankan dengan MITM:

   ```bash
   php phpproxy.php up --mitm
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
php phpproxy.php up --username budi --password rahasia --require-auth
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
| `/diag` | Diagnostik: ekstensi PHP, binary, dan port yang benar-benar terbuka |
| `/ca.pem` | Unduh sertifikat root CA |

Lindungi dashboard dengan token:

```bash
PHPPROXY_STATUS_TOKEN=rahasia php phpproxy.php up
curl -H "X-Proxy-Token: rahasia" http://127.0.0.1:8081/status
```

---

## Struktur proyek

```
phpproxy/
├── bin/proxy.php            # entry point CLI
├── phpproxy.php             # ★ file tunggal siap pakai (hasil build)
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
