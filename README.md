<p align="center">
  <img src="img/favicon.svg" alt="MikhPay Logo" width="120" />
</p>

# MikhPay - Modernized with REST API & QRIS Mandiri

MikhPay (Mikrotik Hotspot Monitor & Transaction System) adalah aplikasi web berbasis PHP untuk mengelola dan memantau Hotspot MikroTik, khususnya untuk pembuatan voucher otomatis. Versi ini telah dimodernisasi dengan penambahan **REST API** untuk integrasi eksternal, **Portal Pembelian Voucher Mandiri** terintegrasi dengan **Sistem QRIS Dinamis Mandiri** (tanpa potongan payment gateway pihak ketiga), serta **Pengerasan Keamanan (Security Hardening)**.

Aplikasi ini dikembangkan dan dimodifikasi dari kode sumber asli [Mikhmon v3 oleh Laksamadi Guko](https://github.com/laksa19/mikhmonv3) dan mengikuti lisensi GPL-3.0 dari proyek aslinya.

**Versi saat ini: v3.2.142** — riwayat lengkap di [changelog.md](changelog.md).

---

## 🚀 Fitur Utama & Modifikasi Baru

1. **Portal Pembelian Mandiri (`frontpage.php`)**
   - **Tampilan Modern & Ramah Captive Portal**: Desain *mobile-first* dengan aset utama yang disajikan lokal dari server MikhPay, sehingga portal tetap dapat dibuka pelanggan sebelum login hotspot.
   - **Sistem QRIS Mandiri**: Membuat QR Code QRIS dinamis (berisi nominal unik tambahan) secara lokal langsung dari *string* QRIS Statis Anda tanpa pihak ketiga.
   - **Pembaruan Status Otomatis**: Status pembayaran terpantau via *polling* dan, bila dikonfigurasi, WebSocket (Pusher/Soketi).

2. **REST API Endpoint (`api.php`)**
   - **Keamanan**: Perbandingan kunci waktu-konstan (`hash_equals`). Otentikasi dipisah menurut endpoint: `qris_verify.php` hanya menerima token webhook, sedangkan semua aksi `api.php` (`generate`, `profiles`, `gopay_status`, `update_gopay_token`) hanya menerima API key admin lewat header/body POST — token QRIS/webhook dan kunci di URL ditolak (lihat bagian REST API).
   - **Informasi Paket & Generate Voucher**: Endpoint cepat untuk melihat profil hotspot dan membuat voucher secara programatis, serta sinkronisasi token GoPay Merchant.

3. **Verifikasi Pembayaran Otomatis Hybrid (`qris_verify.php` & `GoPayMerchantService.php`)**
   - **Dukungan GoPay Direct API & Android Forwarder / MacroDroid**: Mendukung pembacaan mutasi GoBiz langsung dari server maupun via webhook notifikasi HP, dilengkapi kunci transaksi global (`data/settlement.lock`) untuk mengurangi risiko voucher ganda.
   - **Auto-Cleanup & Retry**: Dilengkapi *cronjob* pembersih transaksi kedaluwarsa (`process/cron_qris.php`, transaksi pending yang melewati TTL pesanan 15 menit dibersihkan agar kode unik bisa dipakai lagi) dan *worker retry* otomatis (`process/cron_retry.php`) untuk transaksi yang sudah lunas saat router sempat offline, sekaligus pengirim pengingat voucher mau habis ke bot Telegram + bot WhatsApp (opt-in). Jadwal ketiganya dirangkum di bagian **Jadwal Cron** di bawah.

4. **Penguatan Keamanan Sistem (Security Hardening)**
   - **Brute-Force & CSRF Protection**: Membatasi kegagalan login maksimal **5 kali** (cooldown **10 menit**) serta wajib verifikasi token CSRF pada aksi sensitif admin.
   - **Penyimpanan Berpelindung PHP**: Database (`data/database.php`), berkas transaksi baru (`voucher/*.php`), dan log aplikasi (`logs/error.log.php`) memakai header pelindung PHP; database juga dikunci saat dibaca/ditulis dan diatur ke mode `0600` oleh aplikasi.
   - **Konfigurasi Aman `.env.php`**: Kunci API, token webhook, dan `ENCRYPTION_KEY` disimpan di berkas `.env.php` yang berhenti dieksekusi bila diakses langsung lewat web. Tetap batasi izin berkasnya di server (lihat panduan instalasi).

5. **Pembaruan Sistem 1-Klik via Aplikasi (In-App One-Click Updater)**
   - **Bebas Login SSH / Terminal VPS**: Admin dapat memeriksa versi baru dan memperbarui sistem langsung dari menu **Pengaturan > Tentang** di panel web admin cukup dengan satu klik tombol.
   - **Perlindungan Data**: Pada mode ZIP, updater melewati `.env.php`, `data/`, `voucher/`, `logs/`, dan `include/config.php`. Tetap buat cadangan sebelum memperbarui; tidak ada proses pembaruan yang boleh dianggap bebas risiko.

6. **Chatbot Beli Voucher di Web (`chat.php`)**
   - **Tanpa Login Akun**: Pengunjung captive portal menekan tombol **Chat Beli Voucher** di halaman login hotspot, memilih paket dari tombol chat, membayar QRIS (gambar digambar lokal di server, hitung mundur 15 menit), dan kode voucher muncul otomatis di chat yang sama lengkap tombol salin dan **Hubungkan sekarang**. Chat juga menjawab pertanyaan umum lewat tombol teks siap pakai **Harga paket**, **Cara login**, **Voucher hilang**, dan **Hubungi admin** (kata kunci ketikan sejenis juga dijawab).
   - **Sesi Terpisah per Pengunjung**: Pesanan terikat sesi browser pembeli; QRIS dan voucher hanya tampil di sesi yang membayar, satu pesanan pending per sesi, batas frekuensi dan batas global kode unik yang sama dengan portal/bot Telegram. Token klaim pemulihan (beberapa pesanan, 30 hari, dikirim lewat POST bukan URL) membuat voucher tetap bisa dibuka lagi walau cookie captive portal hilang; perintah *voucher saya*/*kirim ulang* menampilkan riwayatnya di chat dan voucher lunas ikut tercatat di riwayat lokal portal. Pembayaran ambigu yang ditahan admin ditampilkan sebagai "pembayaran sedang dicek admin" (bukan kedaluwarsa/buat pesanan baru), chat acak/*bantuan* dibalas daftar perintah bertombol Paket/Voucher Saya/Cek Status/Bantuan, dan pengingat voucher mau habis ditawarkan lewat bot WhatsApp/Telegram bila botnya aktif karena chat web tidak bisa mengirim notifikasi push.
   - **Tanpa Setup Tambahan**: Paket, harga, judul, warna, dan nomor WhatsApp support mengikuti pengaturan portal yang sudah ada. Di portal pelanggan chat tampil sebagai tombol melayang **Chat Beli** di pojok kanan bawah; diklik membuka panel chat di halaman yang sama (bukan tab baru) dengan tombol kecilkan/tutup, dan tombol Chat Beli di menu/hero membuka panel yang sama. Semua tombol beli voucher di portal (hero, per paket, footer, navigasi bawah) diarahkan ke chat ini sebagai satu pintu pemesanan; tombol per paket membuka chat dengan paket tersebut langsung diproses, sedangkan daftar paket tetap menjadi informasi harga. Di HP panel menjadi lembar bawah hampir penuh layar; untuk halaman login MikroTik lihat bagian **Integrasi Halaman Login MikroTik** di bawah.

7. **Bot Telegram Pemesanan Voucher (Opsional, Default Mati)**
   - **Pesan Voucher dari Chat**: Pelanggan memilih paket lewat tombol di bot Telegram milik Anda sendiri, membayar QRIS nominal unik, lalu kode voucher dikirim otomatis ke chat dan tersimpan di riwayatnya.
   - **QRIS sebagai Gambar di Chat**: Gambar QRIS digambar lokal di server Anda (string QRIS tidak dikirim ke layanan gambar pihak ketiga), lengkap caption nominal persis dan tombol cadangan ke halaman pembayaran portal.
   - **Setting dari Aplikasi**: Cukup tempel token bot dari @BotFather di menu **Pembayaran > Aplikasi Telegram** lalu tekan **Sambungkan** — server memvalidasi token, membuat webhook secret, dan memasang webhook sendiri tanpa edit berkas atau terminal.
   - **Pengalaman Pelanggan Lengkap**: Shortcut perintah + tombol menu bot dan keyboard persisten, notifikasi pesanan yang masih aktif bila menekan paket lain sebelum membayar, **Voucher Saya** (riwayat + status terhubung), **Beli Lagi** sekali tekan, **Putuskan Koneksi** untuk kasus MAC acak/ganti perangkat, pengingat voucher mau habis **opt-in** (tombol **Ingatkan Saya**/*YA* sesudah membeli, **STOP** untuk berhenti; voucher lama yang sudah terkirim sebelum opt-in tetap diingatkan sekali), chat acak dibalas daftar perintah bertombol cepat dan kata polos (*menu*, *status*, *batal*, *voucher saya*, *bantuan*, *hubungi admin*, *kirim ulang*, *YA*, *STOP*) dikenali, pesan QRIS bertombol **Cek Status**/**Batal** + jam batas bayar, pembayaran ambigu mengabari pelanggan Telegram yang jadi kandidat, tombol **Hubungi Admin**, dan kabar otomatis saat pembayaran QRIS aktif lagi untuk pelanggan yang sempat ditolak.
   - **Tautan di Website**: Begitu bot terhubung, portal pelanggan otomatis menampilkan menu **Pesan lewat Bot Telegram**; bila bot belum disambungkan atau diputuskan, tautan itu tidak tampil.
   - **Generik untuk Semua Instalasi**: Tidak ada domain, username bot, atau token yang tertanam di kode — setiap instalasi memakai bot dan servernya sendiri. Panduan lengkap: [docs/telegram-bot.md](docs/telegram-bot.md).
8. **Bot WhatsApp Pemesanan Voucher (Opsional, Default Mati — ⚠️ Rawan Banned)**
   - **Pesan Voucher dari Chat WhatsApp**: Pelanggan chat ke nomor bot, memilih paket, membayar QRIS nominal unik, lalu kode voucher dikirim otomatis ke chat — alur yang sama dengan bot Telegram, memakai jalur order/settlement yang sama.
   - **⚠️ Peringatan Rawan Banned**: Fitur ini memakai jalur **tidak resmi** (program jembatan Baileys yang meniru WhatsApp Web), bukan API resmi WhatsApp/Meta. Nomor yang dipakai **bisa dibanned permanen oleh WhatsApp**. Gunakan nomor khusus bot, bukan nomor utama/pribadi; risiko banned sepenuhnya ditanggung pengguna dan bukan tanggung jawab MikhPay. Admin wajib menyetujui peringatan ini di menu **Pembayaran > Aplikasi WhatsApp** sebelum fitur bisa diaktifkan.
   - **Anti-Banned Bawaan**: Bot hanya membalas chat masuk (tidak broadcast), jeda balasan acak, variasi kalimat di semua pesan bot (menu, pembayaran, voucher, status/batal/bantuan) yang tidak berulang berturut-turut ke nomor yang sama, dan batas laju per nomor.
   - **Menu Cepat & Pengingat Opt-In**: Pelanggan bisa ketik *voucher saya* (voucher nomor itu sendiri), *kirim ulang* (kirim ulang kode voucher lunas terakhir bila pesan voucher terganggu; tombol **Kirim Ulang** ada di balasan *status* lunas, jeda minimum 60 detik per nomor), *hubungi admin* (bertombol **Menu** + **Bantuan**), dan *bantuan* (bertombol **Menu**, **Voucher Saya**, **Cek Status**). Sesudah membeli, pesan voucher bertombol **Ingatkan Saya** + **Menu** untuk pengingat voucher mau habis — hanya yang mengetuknya (atau membalas *YA*) yang diingatkan (sekali per voucher; balasan pengingat aktif bertombol **STOP** + **Menu**, balasan *STOP* bertombol **Ingatkan Lagi** + **Menu**), lewat cron `process/cron_retry.php`.
   - **Notifikasi Admin**: Bila jembatan terputus/sesi keluar (mungkin dibanned), admin dikabari lewat notifikasi Telegram yang sudah ada (cooldown anti-spam).
   - **Tautan di Website**: Begitu bot aktif dan jembatan terhubung, portal pelanggan otomatis menampilkan tombol **Beli via WhatsApp** (menu atas, hero, navigasi bawah HP) yang membuka chat ke nomor bot dengan pesan awal "menu"; bila bot nonaktif/belum terhubung, tombol tidak tampil.
   - **Generik untuk Semua Instalasi**: Tidak ada domain, nomor, atau token yang tertanam di kode. Panduan lengkap: [docs/whatsapp-bot.md](docs/whatsapp-bot.md).

---

## 📦 Persyaratan Sistem (System Requirements)

- **PHP**: Versi **7.4 atau lebih baru** (teruji di PHP 8.4; ekstensi `curl`, `json`, `mbstring`, dan `openssl`; `zip` diperlukan untuk updater/backup ZIP — tanpa `zip` backup memakai format cadangan TAR).
- **Web Server**: Apache, Nginx (aaPanel / cPanel), LiteSpeed, atau **Mikhmon Server Windows** portable.
- **RouterOS MikroTik**: Versi **v6.x** atau **v7.x** dengan service **API** (`IP > Services > api`, port `8728`) aktif.

---

## 🛠️ Panduan Instalasi dari Awal (Step-by-Step)

### Opsi A: Instalasi di VPS / Hosting Linux (aaPanel, cPanel, Ubuntu/Debian)

1. **Clone atau Upload Kode Sumber ke Web Root**:
   Masuk ke terminal SSH menuju folder website Anda (misal `/www/wwwroot/domainanda.com` di aaPanel atau `public_html` di cPanel), lalu jalankan:
   ```bash
   git clone https://github.com/balongbesuk/mikhpay.git .
   ```
   *(Folder tujuan harus kosong untuk `git clone ... .`; atau unduh file `.zip` dari GitHub lalu ekstrak ke folder website Anda).*

2. **Atur Hak Akses (Permission) Folder Penyimpanan (Wajib di Linux/VPS)**:
   Agar aplikasi dapat menyimpan database sesi router, log, transaksi QRIS, dan logo, folder runtime harus bisa ditulis user PHP/web server (`www` di aaPanel atau `www-data` di Ubuntu/Debian). Berkas `include/lang.php` juga harus bisa ditulis user tersebut agar ganti bahasa tersimpan. Contoh untuk aaPanel:
   ```bash
   chown -R www:www data voucher logs img
   chown www:www include/lang.php
   chmod 755 data voucher logs img
   chmod 644 include/lang.php
   ```
   Sesuaikan `www` dengan user PHP di server Anda. Jangan memberi hak tulis ke seluruh folder kode hanya untuk mengatasi masalah izin.
   > [!IMPORTANT]
   > Jika folder runtime masih dimiliki `root` setelah `git clone`/`git pull`, aplikasi dapat gagal menyimpan router, password, bahasa, atau transaksi QRIS. Periksa lagi kepemilikannya setelah memperbarui kode sebagai root.

### Opsi B: Instalasi di Windows (Mikhmon Server Portable / XAMPP / Laragon)

1. **Menggunakan Mikhmon Server Windows**:
   - Ekstrak atau lakukan `git clone https://github.com/balongbesuk/mikhpay.git` ke dalam folder `Mikhmon Server/mikhmon/` (menggantikan isi folder `mikhmon` lama).
   - Jalankan `Mikhmon Server.exe` lalu klik tombol **Start** hingga indikator Apache & PHP berwarna hijau.
2. **Menggunakan XAMPP / Laragon**:
   - Salin folder proyek ke `C:\xampp\htdocs\mikhpay` atau `C:\laragon\www\mikhpay`, lalu nyalakan Apache.

---

### Langkah 3: Buat Berkas Lingkungan Terproteksi (`.env.php`)
Langkah 3 dan seterusnya berlaku untuk kedua opsi instalasi. Salin template yang tersedia (di Windows, salin berkasnya secara manual), lalu isi nilainya:
```bash
cp .env.php.example .env.php
```
Template sudah memuat semua kunci pada contoh di bawah ini, termasuk `QRIS_WEBHOOK_TOKEN`. Semua nilai pada contoh adalah **placeholder** — ganti dengan nilai acak milik Anda dan jangan pernah mengunggah `.env.php` asli ke Git.

```php
<?php header('HTTP/1.0 403 Forbidden'); exit; ?>
# ==============================================================================
# BERKAS KONFIGURASI LINGKUNGAN (.env.php)
# ==============================================================================

# API key ADMIN: REST API api.php, upload token GoPay, dan Web Cron.
# Ini BUKAN token webhook pembayaran.
MIKHMON_API_KEY="ganti_dengan_api_key_admin_acak_anda"

# Kredensial QRIS Mandiri (Ganti dengan string hasil scan QR statis Anda)
QRIS_MODE=true
QRIS_STATIC_STRING="00020101021126670016COM.GO-JEK.WWW0118...YOUR_QRIS_STRING..."
# Token lama masa transisi untuk qris_verify.php. Boleh dikosongkan bila
# semua pengirim sudah memakai QRIS_WEBHOOK_TOKEN di bawah.
QRIS_SECRET_TOKEN="ganti_dengan_token_lama_anda_atau_kosongkan"

# Token KHUSUS verifikasi pembayaran (qris_verify.php), terpisah dari
# MIKHMON_API_KEY. API key admin DITOLAK di qris_verify.php.
QRIS_WEBHOOK_TOKEN="isi_dengan_token_webhook_acak_anda"

# Kunci enkripsi password router di database lokal. Isi nilai acak yang kuat
# sebelum menyimpan router pertama; jangan menggantinya sembarangan sesudahnya.
ENCRYPTION_KEY="ganti_dengan_kunci_enkripsi_acak_anda"

# WebSocket (Pusher / Soketi) - Opsional
WS_APP_ID=""
WS_APP_KEY=""
WS_APP_SECRET=""
WS_CLUSTER="ap1"
# Host/port/skema Soketi self-hosted (opsional, kosongkan untuk Pusher cloud)
# WS_HOST=""
# WS_PORT=""
# WS_SCHEME=""

# Bot Telegram (opsional, default mati) — cara utama dari menu
# Pembayaran > Aplikasi Telegram; baris ini hanya fallback instalasi lama.
# TELEGRAM_BOT_TOKEN=""
# TELEGRAM_WEBHOOK_SECRET=""
# TELEGRAM_ROUTER_SESSION=""
# MIKHPAY_PUBLIC_URL="https://domainanda.com"
```
> [!IMPORTANT]
> Template `.env.php.example` memuat placeholder WebSocket (`YOUR_PUSHER_...`) dan `ENCRYPTION_KEY` contoh. Bila tidak memakai WebSocket, kosongkan `WS_APP_ID`/`WS_APP_KEY`/`WS_APP_SECRET`; `ENCRYPTION_KEY` wajib diganti nilai acak Anda sendiri sebelum menyimpan router pertama.

Di Linux, batasi `.env.php` agar hanya bisa dibaca user PHP, misalnya `chmod 600 .env.php` dengan owner user PHP. Setelah mengubah `.env.php`, restart PHP-FPM bila server memakai OPcache agar nilai baru terbaca.

### Langkah 4: Login Pertama & Ganti Password Admin
1. Buka **Web Admin Panel** di browser: `http://domainanda.com/admin.php` (atau `http://127.0.0.1:8080/admin.php` di Windows).
2. Masuk menggunakan akun bawaan pertama kali:
   - **Username**: `mikhmon`
   - **Password**: `1234`
3. **Wajib sebelum dipakai**: di menu **Pengaturan Admin**, ubah **Username** dan **Password Admin** bawaan menjadi kredensial kuat milik Anda lalu klik **Save** (password disimpan sebagai hash `bcrypt`). Jangan membiarkan akun bawaan aktif pada server yang dapat diakses orang lain.

### Langkah 5: Hubungkan Sesi Router MikroTik & Paket Voucher
1. Pastikan port API MikroTik aktif di Winbox (**IP > Services > api**, port `8728`).
2. Di menu **Pengaturan > Tambah Router** MikhPay:
   - Isi **Session Name** (tanpa spasi, contoh: `Hotspot`), **IP MikroTik**, **Username**, **Password**, **Hotspot Name**, dan **DNS Name** (contoh: `wifi.net`), lalu klik **Save** dan **Connect**. Sesi yang sudah ada dikelola di **Pengaturan > Pengaturan Sesi**.
3. Buat profil paket voucher di menu **Profil > Tambah Profil** (pastikan kolom **Price** dan **Selling Price** diisi agar paket tampil di halaman pembelian pelanggan `frontpage.php`).

> [!IMPORTANT]
> Berkas `include/config.php` bawaan repositori sudah dikonfigurasi secara dinamis untuk memuat sesi dari database (`data/database.php`). Anda **TIDAK PERLU** menyalin atau mengubah nama `config.php.example` menjadi `config.php`.

### Langkah 6: Siapkan Billing QRIS dan Verifikasi Pembayaran
1. Pastikan `QRIS_MODE=true` dan `QRIS_STATIC_STRING` pada `.env.php` berisi string QRIS statis merchant Anda.
2. Pilih jalur verifikasi pembayaran:
   - **MikhPay-Forwarder (Android)**: buka menu **Pembayaran > Aplikasi Android** di panel admin untuk menyalin **Alamat Server**, **Token Webhook QRIS**, dan **API Key Admin** ke dua kolom terpisah di aplikasi. Token webhook juga dapat dibuat langsung dari menu itu (tersimpan di pengaturan aplikasi/database dan langsung berlaku; token `.env.php` dan token lama tetap diterima selama masa transisi). Panduan lengkapnya ada di [android-app/README.md](android-app/README.md).
   - **GoPay Merchant Direct API**: hubungkan token GoBiz dari panel admin dan pasang cron `process/gopay_sync.php` seperti dijelaskan pada bagian GoPay di bawah.
   - **MacroDroid**: gunakan `QRIS_WEBHOOK_TOKEN`; pengiriman kunci lewat query string masih diterima untuk kompatibilitas, tetapi cara itu *deprecated* karena URL dapat tercatat di log.
3. Uji satu transaksi bernominal kecil dan pastikan voucher terbit sebelum membuka portal untuk pelanggan.

### Daftar URL Halaman Utama
*   **Web Admin Panel**: `http://domainanda.com/admin.php` (atau menu **Pengaturan > Lihat Portal Voucher** di sidebar Admin untuk pratinjau portal)
*   **Portal Mandiri Pelanggan**: `http://domainanda.com/` (Otomatis memuat `frontpage.php`)
*   **Chatbot Beli Voucher**: `http://domainanda.com/chat.php` (halaman chat penuh tanpa login; arahkan tombol di halaman login hotspot ke sini. Di portal pelanggan chat yang sama tampil sebagai tombol melayang **Chat Beli**)
*   **REST API**: `http://domainanda.com/api.php`
*   **Webhook Verifikasi QRIS**: `http://domainanda.com/qris_verify.php`
*   **Webhook Bot Telegram** (opsional): `https://domainanda.com/telegram_webhook.php`
*   **Endpoint Jembatan Bot WhatsApp** (opsional, ⚠️ rawan banned): `https://domainanda.com/whatsapp_webhook.php`

### Langkah 7 (Opsional): Bot Telegram Pemesanan Voucher
Pelanggan bisa pesan voucher lewat bot Telegram milik Anda sendiri —
tanpa aplikasi tambahan dan tanpa admin turun tangan:

1. **Buat bot** di [@BotFather](https://t.me/BotFather) (`/newbot`),
   simpan tokennya baik-baik dan jangan tempel token di chat/commit.
2. **Sambungkan dari aplikasi**: buka menu **Pembayaran > Aplikasi
   Telegram** di panel admin, tempel token, tekan **Sambungkan**.
   Server memvalidasi token, membuat webhook secret otomatis, dan
   memasang webhook ke instalasi Anda sendiri — tanpa edit `.env.php`
   atau menjalankan perintah terminal. Syaratnya server bisa diakses
   publik lewat HTTPS (webhook Telegram wajib HTTPS) dan verifikasi
   pembayaran QRIS sudah bekerja.
3. **Pelanggan membeli**: `/start` → pilih paket dari tombol → bot
   mengirim gambar QRIS langsung di chat dengan nominal persis →
   bayar → kode voucher dikirim otomatis ke chat pelanggan.

Fitur bot untuk pelanggan:

- **Shortcut chat**: perintah `/start`, `/paket`, `/status`,
  `/voucher`, `/batal`, `/admin`, `/bantuan` terpasang otomatis sebagai
  daftar perintah + tombol menu bot saat Sambungkan, ditambah keyboard
  shortcut persisten di bawah kolom ketik.
- **Notif pesanan aktif**: satu pesanan pending per pelanggan; menekan
  paket lain sebelum membayar memunculkan pengingat pesanan yang masih
  aktif lengkap tombol Bayar/Cek Status/Batalkan.
- **Voucher Saya** (`/voucher`): voucher lunas dan pesanan menunggu
  bayar yang masih aktif milik chat itu (paket, kode, tanggal, status
  terhubung; pesanan dibatalkan tidak ditampilkan), satu tombol
  **Beli Lagi** sekali tekan untuk paket voucher lunas terbaru
  (tanpa kode voucher, karena pesanan baru bukan perpanjangan), dan
  **Putuskan Koneksi** hanya untuk voucher yang sedang terhubung
  (label paket + kode; tidak ada yang terhubung = tombol tidak tampil) —
  membantu pelanggan yang gagal masuk karena MAC
  acak/ganti perangkat, hanya untuk voucher milik chat itu sendiri.
- **Pengingat mau habis**: pembeli dikabari sekali per voucher sebelum
  masa aktif habis (ambang mengikuti durasi paket), lengkap tombol
  Beli Lagi. Berjalan lewat cron `process/cron_retry.php` — jadwalkan
  tiap 5 menit agar tepat waktu (lihat bagian Jadwal Cron).
- **Hubungi Admin** (`/admin`): mengarah ke nomor WhatsApp Support
  yang sudah Anda atur untuk portal; bila belum diisi, tombolnya
  tidak tampil.
- **Kabar pembayaran aktif lagi**: bila verifikasi QRIS otomatis
  sedang tidak bisa (mis. token GoPay kedaluwarsa), bot menolak
  pesanan baru seperti portal web; pelanggan yang sempat ditolak
  dikabari otomatis begitu pembayaran aktif lagi.
- **Menu di website**: portal pelanggan otomatis menampilkan tautan
  **Pesan lewat Bot Telegram** begitu bot terhubung.

Default **mati** dan generik untuk semua instalasi: tidak ada domain,
username bot, atau token yang tertanam di kode. Panduan lengkap
(syarat, keamanan token, cara mematikan/mencabut, pemecahan masalah):
[docs/telegram-bot.md](docs/telegram-bot.md).

### Langkah 8 (Opsional): Bot WhatsApp Pemesanan Voucher — ⚠️ Rawan Banned

> **⚠️ PERINGATAN:** Bot WhatsApp memakai jalur **tidak resmi**
> (jembatan Baileys yang meniru WhatsApp Web), bukan API resmi
> WhatsApp/Meta. Nomor yang dipakai **bisa dibanned permanen oleh
> WhatsApp**. Gunakan **nomor khusus bot**, bukan nomor
> utama/pribadi. **Risiko banned sepenuhnya ditanggung pengguna;
> MikhPay tidak bertanggung jawab.** Fitur ini nonaktif secara
> bawaan dan hanya bisa diaktifkan sesudah admin menyetujui
> peringatan ini di menu **Pembayaran > Aplikasi WhatsApp**.

1. **Aktifkan dari aplikasi**: buka menu **Pembayaran > Aplikasi
   WhatsApp**, baca peringatan, centang persetujuan, tekan
   **Aktifkan**, lalu salin token jembatan yang hanya tampil sekali.
2. **Jalankan jembatan** di server yang sama (Node.js 20+,
   22.5+ dianjurkan agar sesi memakai SQLite):
   `cd whatsapp-bridge && npm install`, lalu jalankan dengan
   `MIKHPAY_URL` dan `MIKHPAY_BRIDGE_TOKEN` (lihat
   [docs/whatsapp-bot.md](docs/whatsapp-bot.md)). Sesi WhatsApp
   tersimpan di `whatsapp-bridge/auth-state/` (`auth.db` SQLite;
   sesi multi-file lama dimigrasi otomatis tanpa pairing ulang) —
   jangan di-commit atau dibagikan.
3. **Pairing**: scan QR yang muncul di menu Aplikasi WhatsApp dari
   HP nomor bot (Perangkat tertaut > Tautkan perangkat), **atau**
   pakai nomor HP: isi nomor khusus bot, tekan **Minta Kode**, lalu
   ketik kode 8 digit yang muncul di HP nomor bot (Perangkat
   tertaut > Tautkan dengan nomor telepon).
4. **Pelanggan membeli**: chat `menu` → ketuk tombol paket (atau
   balas nomor paket) → bot mengirim satu pesan berisi gambar QRIS
   dengan nominal persis, batas bayar tertulis, dan tombol
   Cek Status/Batal → bayar → kode
   voucher dikirim otomatis ke chat pelanggan sebagai teks biasa
   bertombol cepat **Menu**, dengan reaksi ✅ pada pesan
   pemesanan. Balasan yang
   mengarahkan ke daftar paket memuat tombol cepat **Menu**
   (mengetik `menu` tetap bisa).

Bot hanya membalas chat masuk (tidak broadcast), dengan jeda balasan
acak dan batas laju per nomor untuk mengurangi risiko banned —
bukan menghilangkannya. Panduan lengkap:
[docs/whatsapp-bot.md](docs/whatsapp-bot.md).

---

## ⏰ Jadwal Cron (Wajib Diperiksa Sesudah Instalasi)

Tiga worker latar belakang MikhPay berjalan lewat cron server. Tanpa jadwal ini, fitur terkait tidak berjalan sendiri:

| Berkas | Interval | Fungsi | Wajib bila |
| :--- | :--- | :--- | :--- |
| `process/gopay_sync.php` | **tiap 1 menit** (`* * * * *`) | Polling mutasi GoBiz, heartbeat + refresh token GoPay di server, mencocokkan pembayaran saat pembeli menutup browser | Memakai GoPay Merchant Direct API |
| `process/cron_retry.php` | **tiap 5 menit** (`*/5 * * * *`) | Retry penerbitan voucher yang sudah lunas saat router sempat offline + pengingat voucher mau habis ke bot Telegram + bot WhatsApp (opt-in) | Memakai QRIS (dianjurkan selalu) / bot Telegram/WhatsApp |
| `process/cron_qris.php` | tiap 5–15 menit | Membersihkan transaksi pending yang melewati TTL pesanan 15 menit agar kode unik bisa dipakai lagi | Memakai QRIS |

Contoh aaPanel (menu **Cron > Shell Script**, Execute user `www`): `php /www/wwwroot/domainanda.com/process/cron_retry.php` dengan siklus **N Minutes (5)**. Contoh `crontab -e` Linux:

```bash
* * * * * php /var/www/html/process/gopay_sync.php >/dev/null 2>&1
*/5 * * * * php /var/www/html/process/cron_retry.php >/dev/null 2>&1
*/10 * * * * php /var/www/html/process/cron_qris.php >/dev/null 2>&1
```

Web Cron lewat HTTP juga didukung untuk ketiganya; kirim API key admin lewat header `X-API-Key`, jangan lewat query string. Bebannya ringan: tiap jalan hanya memeriksa antrean/transaksi yang relevan lalu selesai.

---

## 💳 Sistem Verifikasi Pembayaran QRIS (2 Opsi Fleksibel & Hybrid)

MikhPay mendukung arsitektur verifikasi pembayaran ganda yang fleksibel. Anda bebas memilih metode verifikasi yang paling sesuai dengan kebutuhan infrastruktur hotspot Anda:

| Fitur / Perbandingan | Opsi 1: Notif Forwarder (Android) | Opsi 2: GoPay Merchant Direct API |
| :--- | :--- | :--- |
| **Kebutuhan Perangkat** | Membutuhkan HP Android menyala | **100% Tanpa HP** (Cukup Web Server) |
| **Kecepatan Respon** | Umumnya cepat, mengikuti notifikasi HP | Berkala mengikuti polling/cron server |
| **Ketergantungan Baterai** | Tergantung baterai & sinyal HP | Bebas dari masalah baterai HP tertidur |
| **Metode Kerja** | Event-driven webhook (`qris_verify.php`) | Polling mutasi jurnal GoBiz resmi |
| **Biaya Gateway** | Tanpa payment gateway pihak ketiga | Tanpa payment gateway pihak ketiga |

> [!TIP]
> **Mode Hybrid (Direkomendasikan)**: Anda dapat mengaktifkan **kedua opsi sekaligus**. Aplikasi HP Forwarder bertindak sebagai jalur notifikasi, sementara API GoPay bertindak sebagai *safety net* bila notifikasi di HP tertunda. Kunci transaksi dan penanda mutasi terproses mengurangi risiko voucher ganda.

---

### 🔑 Panduan Memasang Token GoPay Merchant (Opsi 2: Tanpa HP)

Untuk mengaktifkan pembacaan mutasi otomatis langsung dari server tanpa membutuhkan HP Android:

#### Langkah 1: Ambil Token Sesi dari Portal GoBiz Web
1. Buka peramban komputer (Google Chrome / Edge / Firefox) dan kunjungi portal resmi:  
   👉 **https://portal.gofoodmerchant.co.id/** atau **https://app.gobiz.co.id/**
2. Masuk (Login) menggunakan akun GoPay Merchant / GoBiz Anda.
3. Buka menu **Developer Tools**:
   - Tekan tombol **`F12`** di keyboard, atau klik kanan di mana saja lalu pilih **Inspect (Periksa)**.
4. Salin Token Sesi:
   - Masuk ke tab **Application** (pada Google Chrome) atau tab **Storage** (pada Firefox).
   - Di panel sebelah kiri, buka menu **Cookies** &gt; pilih `https://portal.gofoodmerchant.co.id`.
   - Cari baris cookie bernama **`access_token`**. Klik dua kali nilainya, lalu salin (**Copy**) teks token tersebut (diawali dengan `eyJhbGciOi...`).
   *(Alternatif: Anda juga bisa menyalin seluruh nilai header `Cookie` dari salah satu request di tab **Network**)*.

#### Langkah 2: Masukkan Token ke MikhPay
1. Buka Web Admin Panel MikhPay Anda di browser: `http://localhost/admin.php`.
2. Buka menu **Pembayaran** &gt; pilih **Token GoPay**.
3. Gulir ke bagian **Metode 2: Input Token Manual (Bypass Captcha)**.
4. Tempelkan (*paste*) token atau string cookie yang telah Anda salin tadi ke kolom **Bearer Token / Cookie Sesi**.
5. Klik tombol **Simpan & Uji Token**.

Sistem akan menghubungi server GoBiz untuk memvalidasi sesi dan mendeteksi nama toko Anda. Token tetap dapat kedaluwarsa; pantau statusnya di panel dan login ulang bila diminta.

#### Langkah 3: Otomatisasi 24 Jam di Server (Background Cron / Task Scheduler - WAJIB)

> [!IMPORTANT]
> **WAJIB DIAKTIFKAN BILA MEMAKAI GOPAY DIRECT API / AUTO-SYNC**:
> Pasang Background Cron (Linux/Hosting) atau Windows Task Scheduler (PC Lokal) setiap 1 menit agar:
> 1. **Token terpantau**: saat antrean kosong, server memeriksa sesi GoBiz (*heartbeat*) paling sering setiap 15 menit dan mencoba refresh bila refresh token tersedia. Ini mengurangi risiko kedaluwarsa, tetapi tidak menjamin token tidak akan pernah kedaluwarsa.
> 2. **Transaksi tetap tercocokkan**: jika pembeli membayar lalu menutup browser, worker ini mencocokkan mutasi uang masuk dengan order pending dan menerbitkan voucher di MikroTik.

**Cara Memasang di Hosting / VPS:**

1. **Di cPanel Hosting**:
   - Masuk ke cPanel &gt; cari menu **Cron Jobs**.
   - Pilih interval **Once Per Minute (`* * * * *`)**.
   - Pada kolom **Command**, masukkan:
     ```bash
     php -q /home/USER_CPANEL_ANDA/public_html/process/gopay_sync.php
     ```
   - Web Cron juga didukung. Cara yang lebih aman adalah mengirim API key admin lewat header:
     ```bash
     curl -s -H "X-API-Key: API_KEY_ADMIN_ANDA" "https://domainanda.com/process/gopay_sync.php" >/dev/null 2>&1
     ```
     Bentuk lama `?api_key=...` masih diterima, tetapi kunci pada URL dapat tercatat di access log — gunakan HTTPS dan rotasikan kunci bila pernah terekspos.

2. **Di aaPanel / VPS Linux (Ubuntu / Debian)**:
   - Di aaPanel: Buka menu **Cron** &gt; Type of Task: **Shell Script** &gt; Execution cycle: **N Minutes (1 Minute)** &gt; Execute user: **`www`** &gt; Script Content:
     ```bash
     php /www/wwwroot/domainanda.com/process/gopay_sync.php
     ```
     *(Jangan tambahkan `>/dev/null 2>&1` di aaPanel agar hasil eksekusi tetap bisa dipantau lewat tombol **Log** aaPanel).*
   - Di Terminal SSH (`crontab -e`): Tambahkan baris berikut di paling bawah:
     ```bash
     * * * * * php /var/www/html/process/gopay_sync.php >/dev/null 2>&1
     ```

3. **Di Komputer Windows Lokal (Mikhmon Server / XAMPP / Laragon)**:

   **A. Cara Membuat Task di Windows Task Scheduler:**
   1. Tekan tombol `Windows + R`, ketik `taskschd.msc`, lalu tekan **Enter**.
   2. Di panel sebelah kanan, klik **Create Task** (disarankan memilih *Create Task*, bukan *Basic Task*, agar pengaturan perulangan menit muncul lengkap).
   3. **Tab General**:
      - Nama: `MikhPay GoPay Sync`
      - Centang: **Run with highest privileges**.
      - Centang: **Hidden** (agar jendela konsol CMD tidak berkedip di layar setiap menit).
   4. **Tab Triggers**:
      - Klik **New...** &gt; Pada bagian *Begin the task*, pilih **At log on** (atau *Daily*).
      - Di bagian *Advanced settings*, centang **Repeat task every**: pilih **1 minute** (atau **5 minutes**).
      - Pada opsi *for a duration of*, pilih **Indefinitely**.
      - Pastikan kotak **Enabled** tercentang, lalu klik **OK**.
   5. **Tab Actions**:
      - Klik **New...** &gt; Action: **Start a program**.
      - **Program/script**: Arahkan ke file binary PHP Anda, contoh pada Mikhmon Server bawaan:
        `"D:\mikhmonv3ws\Mikhmon Server\php\m-php.exe"`
        *(Jika memakai XAMPP gunakan `"C:\xampp\php\php.exe"`)*.
      - **Add arguments**: `process\gopay_sync.php`
      - **Start in (Wajib Diisi)**: Masukkan folder kerja `mikhmon` Anda:
        `D:\mikhmonv3ws\Mikhmon Server\mikhmon`
      - Klik **OK**.
   6. **Tab Conditions**:
      - Hilangkan centang pada *Start the task only if the computer is on AC power* (terutama jika menggunakan laptop server agar task tetap hidup saat daya baterai).
   7. Klik **OK** untuk menyimpan task.

   **B. Cara Memastikan & Menguji Bahwa Cron Benar-Benar Berjalan:**
   - **Metode 1: Uji Manual dari Task Scheduler**:
     - Klik kanan nama task `MikhPay GoPay Sync` di daftar task, lalu klik **Run**.
     - Periksa kolom **Last Run Result**: jika menampilkan **`The operation completed successfully. (0x0)`**, artinya script berhasil dieksekusi tanpa error.
   - **Metode 2: Uji Langsung via Terminal / Command Prompt**:
     - Buka Terminal / CMD di dalam folder `mikhmon`, lalu jalankan:
       ```cmd
       ..\php\m-php.exe process\gopay_sync.php
       ```
     - Output saat tidak ada transaksi akan diawali `[GOPAY_SYNC]` dan menyatakan antrean bersih/tidak ada transaksi pending (redaksi persisnya dapat berbeda menurut status token).
   - **Metode 3: Pantau dari Web Admin MikhPay**:
     - Buka menu **Pembayaran > Token GoPay**.
     - Perhatikan baris **Terakhir Sinkronisasi (Last Sync)**: tanggal dan jam akan terus terbarui secara otomatis sesuai interval cron Anda.

> [!NOTE]
> **Privasi & Keamanan Git**: Token sesi dan kredensial router disimpan lokal, antara lain di `data/database.php`; ID mutasi yang sudah diproses ada di `data/gopay_processed.json`, transaksi di `voucher/`, dan log di `logs/`. Selalu periksa `git status` sebelum commit/push agar berkas runtime sensitif tidak ikut terunggah dan simpan berkas cadangan (yang dapat berisi `.env.php`) di tempat aman.

---

## 📱 Aplikasi Android MikhPay-Forwarder (Alternatif Lebih Praktis)

Sebagai alternatif pengganti MacroDroid, Anda dapat menggunakan aplikasi Android bawaan **MikhPay-Forwarder** yang berada di dalam repositori ini pada folder [android-app/](android-app/).

### Fitur Aplikasi Android:
- **1-Click Login GoBiz & Auto-Sync Token**: Terintegrasi langsung dengan portal web resmi GoBiz via WebView di dalam aplikasi. Cukup login akun GoBiz di aplikasi, pasangan `access_token` dan `refresh_token` otomatis tertangkap dan langsung tersinkronkan ke server MikhPay Anda tanpa perlu DevTools/F12 di PC!
- **Refresh Token Diurus Server**: Refresh token GoPay dilakukan server MikhPay sendiri lewat cron `gopay_sync.php` (heartbeat + refresh aktif), jadi aplikasi tidak lagi menjalankan refresh pasif di latar belakang. Kartu status token di aplikasi mengikuti status server. Login ulang di aplikasi hanya diperlukan bila refresh token benar-benar kedaluwarsa/dicabut; kolom opsional **Email GoBiz** membuat email terisi otomatis di form login (password/OTP tetap Anda isi dan tekan Masuk sendiri).
- **Konfigurasi Dua Kolom Kunci**: Isi URL Webhook (`https://domainanda.com/qris_verify.php`), **Token Webhook QRIS** untuk `qris_verify.php`, dan **API Key Admin** untuk upload/cek status token GoPay. Kedua kunci itu berbeda dan tidak boleh tertukar. Ketiganya dapat disalin dari menu **Pembayaran > Aplikasi Android** di panel admin; nilai kunci tertutup secara bawaan dan hanya ditampilkan sesudah admin login menekan **Tampilkan**/**Salin**. Dari menu yang sama admin dapat membuat token webhook baru — token hasil generate sebelumnya berhenti berlaku, sedangkan token `.env.php` dan token lama tetap diterima selama masa transisi.
- **Sistem Latar Belakang**: Menggunakan *NotificationListenerService* bawaan Android; pengecualian optimasi baterai tetap disarankan agar layanan tidak dihentikan sistem HP.
- **Setelah Restart HP**: Android menghidupkan kembali listener lewat izin Notification Listener, tetapi buka aplikasi sekali sesudah restart untuk memastikan status hijau dan waktu “Terakhir aktif” terbaru.
- **Abaikan Optimasi Baterai**: Satu ketukan tombol untuk menonaktifkan pembatasan daya baterai Android agar layanan tidak dibunuh oleh sistem HP secara sepihak.
- **Auto-Parsing & Regex Kustom**: Mengekstrak nominal transfer secara cerdas dari notifikasi (seperti GoPay Merchant, Dana, OVO, Shopee Partner, dll.). Dilengkapi kolom pengatur Regex kustom langsung di aplikasi untuk format teks khusus.
- **Panel Log Riwayat Lokal**: Menampilkan riwayat pengiriman terakhir lengkap dengan status berbahasa Indonesia; baris gagal dapat dikirim ulang.
- **Simulator Notifikasi Terintegrasi**: Tombol simulasi memicu notifikasi tiruan bertanda `[SIMULASI]` untuk menguji parser dan listener tanpa uang sungguhan; notifikasi simulasi tidak diteruskan ke server.
- **Respon Getar Sukses (Haptic Feedback)**: HP bergetar singkat setiap kali notifikasi pembayaran masuk berhasil terverifikasi dan diteruskan ke server MikhPay.

*Panduan detail kompilasi dan cara penggunaan dapat Anda lihat di [README.md Aplikasi Android](android-app/README.md).*

---

## 📡 Integrasi MacroDroid (Otomatisasi Verifikasi)

Agar kode voucher terbuat secara otomatis di MikroTik setelah pelanggan mentransfer saldo ke GoPay/OVO/Dana Anda:

### 1. Persiapan HP Android
- Gunakan HP Android yang login ke akun e-wallet/bank penerima dana QRIS Anda (yang akan memunculkan notifikasi mutasi saldo masuk).
- Unduh dan pasang aplikasi **MacroDroid - Device Automation** dari Google Play Store.
- Buka MacroDroid, berikan semua izin akses yang diminta, terutama **Akses Notifikasi** (*Notification Access*) di Pengaturan Sistem Android Anda.

### 2. Konfigurasi Penghemat Baterai & Latar Belakang (Wajib!)
Agar notifikasi dan MacroDroid tidak dimatikan oleh sistem Android saat HP dalam kondisi terkunci:
1. Masuk ke **Pengaturan HP > Aplikasi > GoPay Merchant / MacroDroid**.
2. Di bagian **Baterai/Battery**, setel ke **Tidak Dibatasi / Unrestricted**.
3. Di bagian Recent Apps HP Anda, kunci (*Lock*) aplikasi GoPay Merchant dan MacroDroid agar tidak terhapus saat membersihkan RAM.

### 3. Buat Makro Baru di MacroDroid
- Klik **Tambah Makro** (*Add Macro*).
- **Pemicu (Triggers - Merah):**
  - Klik **+** > pilih **Event Perangkat > Notifikasi > Notifikasi Diterima**.
  - Pilih **Pilih Aplikasi** > centang **GoPay Merchant** (atau aplikasi e-wallet Anda lainnya).
  - Di kolom **Teks Berisi**, pilih **Sembarang** (*Any*).
- **Tindakan (Actions - Biru):**
  - Klik **+** > pilih **Aplikasi > HTTP Request**.
  - Pilih metode **GET**.
  - Masukkan URL Webhook Anda. Ganti `domain-anda.com` dengan alamat web MikhPay Anda, gunakan token rahasia dari `.env.php`, dan gunakan variabel `{notification}` di ujungnya (klik tombol titik tiga `[...]` -> Notification -> Notification Text untuk memasukkannya secara otomatis):
    ```text
    https://[domain-anda.com]/qris_verify.php?token=[token_rahasia_anda]&nominal={notification}
    ```
    *Gunakan `QRIS_WEBHOOK_TOKEN` (token khusus verifikasi pembayaran), bukan API key admin. `QRIS_SECRET_TOKEN` lama masih diterima selama masa transisi. Kunci pada query string dapat tercatat di access log, jadi cara ini *deprecated*; aplikasi MikhPay-Forwarder mengirim token lewat header/body.*
    *(Gunakan `https://` jika web server Anda memaksa sambungan SSL agar request tidak diblokir/dialihkan).*
  - Klik **Simpan** (ikon disket di pojok kanan bawah).

Selesai! Server MikhPay Anda secara otomatis akan membaca kalimat notifikasi tersebut, menyaring angkanya, dan langsung memproses pelunasan voucher dalam hitungan detik.

---

## 🔌 Integrasi Halaman Login MikroTik (`login.html`)

Agar pelanggan dapat membeli voucher secara langsung saat terhubung ke Hotspot, Anda perlu menghubungkan halaman login bawaan MikroTik (`login.html`) dengan portal MikhPay.

### 1. Tambahkan Tombol Beli Voucher di `login.html`
Edit berkas `login.html` di dalam folder `hotspot` MikroTik Anda (dapat diunduh via FTP atau menu Files di Winbox). Tambahkan kode tombol berikut:
```html
<a href="http://[ip-atau-domain-mikhpay]/" style="display:block; background:#4f46e5; color:white; padding:12px; text-align:center; border-radius:8px; text-decoration:none; font-weight:bold; margin-top:10px;">
    Beli Voucher Otomatis (QRIS / E-Wallet)
</a>
```
*Ganti `[ip-atau-domain-mikhpay]` dengan alamat IP atau Domain tempat Anda meng-host MikhPay.*

Untuk pembelian lewat chat tanpa login akun, tambahkan juga tombol chatbot (domain yang sama, jadi walled garden di bawah tidak perlu aturan tambahan):
```html
<a href="https://[domain-mikhpay]/chat.php" style="display:block; background:#17966D; color:white; padding:12px; text-align:center; border-radius:8px; text-decoration:none; font-weight:bold; margin-top:10px;">
    Chat Beli Voucher
</a>
```
Pengunjung memilih paket di chat, membayar QRIS dengan data seluler/HP lain, lalu kode voucher muncul di chat yang sama untuk dimasukkan di halaman login ini.

### 2. Konfigurasi Walled Garden MikroTik
Karena pelanggan yang belum login diblokir akses internetnya oleh MikroTik, Anda wajib mendaftarkan alamat IP server MikhPay ke **Walled Garden** agar dapat diakses secara gratis sebelum login.

Jalankan perintah berikut di **New Terminal** Winbox MikroTik Anda:
```routeros
# Izinkan akses ke Web Server MikhPay
/ip hotspot walled-garden ip add dst-host=[ip-atau-domain-mikhpay] action=allow

# Izinkan sistem pembayaran e-wallet agar pelanggan bisa scan QR dari HP-nya
/ip hotspot walled-garden add dst-host=*.gopay.co.id action=allow
/ip hotspot walled-garden add dst-host=*.go-pay.co.id action=allow
/ip hotspot walled-garden add dst-host=*.gopayapi.com action=allow
/ip hotspot walled-garden add dst-host=*.shopeepay.co.id action=allow

# Izinkan WebSocket Pusher untuk deteksi real-time (Opsional jika memakai Pusher)
/ip hotspot walled-garden add dst-host=*.pusher.com action=allow
/ip hotspot walled-garden add dst-host=*.pusherapp.com action=allow
```
*Ganti `[ip-atau-domain-mikhpay]` pada baris pertama dengan IP/Domain publik atau lokal tempat Anda meng-host MikhPay. Saat ini font dan ikon portal utama disajikan secara lokal dari server MikhPay sehingga tidak lagi membutuhkan Walled Garden untuk CDN font/ikon eksternal.*

### 3. Login Otomatis (Auto-Login)
Setelah pembayaran lunas, portal MikhPay akan memunculkan tombol **"Hubungkan Sekarang"**. Tombol ini otomatis mengirimkan parameter login langsung ke MikroTik (`http://[dnsname]/login?username=[voucher]&password=[voucher]`) sehingga pengguna langsung terhubung ke internet tanpa perlu mengetik kode voucher secara manual.

---

## 💻 Panduan REST API (`api.php`) dan Webhook QRIS

Otentikasi dipisah menurut endpoint sejak v3.2.29:

| Endpoint | Kunci yang diterima | Cara kirim yang dianjurkan |
| :--- | :--- | :--- |
| `qris_verify.php` | Token webhook dari menu **Pembayaran > Aplikasi Android** (tersimpan di database), `QRIS_WEBHOOK_TOKEN`, atau `QRIS_SECRET_TOKEN` lama selama transisi. API key admin **ditolak**. | Header `X-API-Key` atau body form/JSON. Query `?token=`/`?api_key=` masih diterima untuk MacroDroid/aplikasi lama, tetapi *deprecated*. |
| `api.php?action=update_gopay_token` | Hanya `MIKHMON_API_KEY` (API key admin). Token webhook/secret **ditolak**. | Header `X-API-Key` atau body POST/JSON. **Tidak pernah** lewat query string/GET. |
| `api.php` semua aksi (`profiles`, `generate`, `gopay_status`, `update_gopay_token`) | Hanya `MIKHMON_API_KEY` (API key admin). Token QRIS lama (`QRIS_SECRET_TOKEN`) dan token webhook **ditolak** di endpoint ini. | Header `X-API-Key` atau body POST/JSON. **Tidak pernah** lewat query string/GET. Jangan menyebar kunci admin ke perangkat yang hanya perlu webhook. |

**Batas pencocokan nominal unik (QRIS statis):** pembayaran dicocokkan hanya dari nominal unik, tanpa ikatan ke pembeli. Pesanan berlaku **15 menit** (`MIKHPAY_ORDER_TTL`, satu aturan untuk alokasi kode unik, settlement, tampilan/chat, countdown, dan cron); pembayaran yang baru terverifikasi sesudah itu tidak melunasi pesanan. Bila nominal yang sama cocok ke **lebih dari satu** pesanan pending, pembayaran **ditahan untuk review admin** (menu Pembayaran > Pending Queue, panel Pembayaran Ambigu) dan voucher belum diterbitkan — admin memilih pesanan pemilik pembayaran yang benar sesudah memastikan ke pembeli. Forwarder wajib mengirim `event_id` unik per pembayaran (aplikasi Android sudah melakukannya) agar kiriman ulang tidak dobel; pengirim lama tanpa `event_id` (mis. MacroDroid) tetap diterima, tapi dedup-nya hanya dari nominal+timestamp bila timestamp dikirim.

Contoh berikut memakai placeholder — ganti dengan kunci Anda dan gunakan HTTPS untuk server publik.

### A. Mendapatkan Daftar Paket/Profil
```bash
curl -H "X-API-Key: API_KEY_ADMIN_ANDA" \
  "https://domainanda.com/api.php?action=profiles&session=Hotspot"
```

### B. Membuat Voucher Baru
```bash
curl -X POST -H "X-API-Key: API_KEY_ADMIN_ANDA" \
  -d "action=generate" \
  -d "session=Hotspot" \
  -d "profile=Profil_1Jam_2K" \
  -d "qty=1" \
  "https://domainanda.com/api.php"
```

### C. Cek Status GoPay
```bash
curl -H "X-API-Key: API_KEY_ADMIN_ANDA" \
  "https://domainanda.com/api.php?action=gopay_status"
```

---

## 🛠️ Pemecahan Masalah (Troubleshooting)

### 1. Error: `Call to undefined function putenv()`
*   **Penyebab**: VPS (seperti aaPanel) menonaktifkan fungsi `putenv()` demi alasan keamanan melalui direktif `disable_functions` di file `php.ini`.
*   **Solusi**: MikhPay sudah dilengkapi helper `mikhmonEnv()` yang aman dan kompatibel tanpa bergantung pada `putenv()`. Jika Anda masih menemui kendala ini, pastikan Anda menggunakan berkas `include/env_config.php` terbaru.

### 2. Kolom Input Kosong Kembali setelah Klik "Save" / Ping Host Kosong
*   **Penyebab**: Web server (user `www` atau `www-data`) tidak memiliki hak akses menulis (*write permission*) pada folder `/data`. Hal ini terjadi jika Anda melakukan clone/pull git menggunakan user `root`.
*   **Solusi**: Ubah kepemilikan folder runtime (`data/`, `voucher/`, `logs/`, `img/`) menjadi user PHP (`www`/`www-data`) dan pastikan `include/lang.php` juga bisa ditulis user tersebut agar ganti bahasa tersimpan.

### 3. Jangan Menimpa `config.php` dengan `config.php.example`
*   **Penyebab**: Pengguna versi lama terbiasa mengubah nama berkas `.example` ke `.php`. Pada MikhPay, berkas `include/config.php` sudah disertakan langsung di repositori untuk menjembatani sesi router ke database.
*   **Solusi**: Biarkan `include/config.php` bawaan apa adanya. Anda hanya perlu menyalin `.env.php.example` ke `.env.php` di root folder dan mengisi semua placeholder dengan nilai milik Anda.

### 4. Transaksi QRIS Berhasil Masuk Tapi Halaman Web Tetap Bengong (Status Pending)
*   **Penyebab 1 (Izin Folder):** Web server tidak memiliki hak akses menulis (*write permission*) pada folder `/voucher` di server aaPanel/Hosting Anda, sehingga berkas transaksi tidak bisa tersimpan.
*   **Solusi 1:** Masuk ke File Manager hosting Anda, cari folder `voucher/` (buat jika belum ada), klik kanan -> **Permission** -> Ubah Owner ke **`www`** (atau `www-data`) dengan permission **`755`** atau **`775`** (centang *Apply to subdir*). Lakukan hal yang sama untuk folder `data/` dan `logs/`.
*   **Penyebab 2 (Variabel MacroDroid Salah):** Pada aksi HTTP Request di MacroDroid, Anda memasukkan variabel `{not_title}` (Judul Notifikasi). Ini salah karena judul notifikasi adalah "GoPay Merchant", bukan teks isi pesan yang mengandung nominal transfer.
*   **Solusi 2:** Ubah parameter `&nominal={not_title}` pada URL MacroDroid menjadi **`&nominal={notification}`** (atau `[notification]`) agar yang dikirimkan adalah isi teks notifikasi lengkap.
*   **Penyebab 3 (OPcache Caching):** Pada aaPanel, konfigurasi `.env.php` yang baru saja diperbarui tidak langsung dibaca oleh web server karena tersimpan di memori *OPcache PHP-FPM*.
*   **Solusi 3:** Lakukan *restart* layanan PHP (PHP-FPM) atau Nginx di aaPanel Anda untuk membersihkan *cache* memori.

### 5. Gagal Membuat Voucher Saat Verifikasi QRIS ("paid_pending_generate" / Router Offline)
*   **Penyebab 1 (Kunci Enkripsi Mismatch):** Anda baru saja mengubah atau menambahkan `ENCRYPTION_KEY` pada file `.env.php`. Karena kunci berubah, password MikroTik Anda yang tersimpan di database (dienkripsi dengan kunci lama) tidak dapat didekripsi dengan benar (menjadi karakter acak/sampah) sehingga koneksi ditolak.
*   **Solusi 1:** Masuk ke Admin Panel MikhPay Anda -> **Session Settings** -> klik **Edit** pada router Anda -> Ketik ulang password asli MikroTik Anda (misal `password_mikrotik_anda`) -> Klik **Save**. Ini akan mengenkripsi ulang password menggunakan kunci baru Anda di `.env.php`.
*   **Penyebab 2 (API Port MikroTik Mati):** Fitur API pada MikroTik belum diaktifkan.
*   **Solusi 2:** Buka Winbox -> masuk ke **IP > Services** -> pastikan status **`api`** (port `8728`) dalam keadaan aktif (Enabled).

---

### 6. Bot Telegram Tidak Merespons / Menu Bot di Website Tidak Tampil
*   **Penyebab**: Bot belum disambungkan, webhook belum terpasang, atau server tidak bisa diakses publik lewat HTTPS (webhook Telegram wajib HTTPS). Menu **Pesan lewat Bot Telegram** di portal memang hanya tampil bila bot terhubung.
*   **Solusi**: Buka **Pembayaran > Aplikasi Telegram**, tempel token dari @BotFather, tekan **Sambungkan**, lalu **Tes Koneksi**. Panduan lengkap: [docs/telegram-bot.md](docs/telegram-bot.md).

### 7. Pengingat Voucher Mau Habis Tidak Terkirim
*   **Penyebab**: Cron `process/cron_retry.php` belum terjadwal, atau voucher belum pernah login (waktu habis dibaca dari login pertama di MikroTik).
*   **Solusi**: Jadwalkan `cron_retry.php` tiap 5 menit seperti bagian **Jadwal Cron** di atas.

---

## 📝 Changelog & Riwayat Perubahan

Riwayat pembaruan sistem dan log perbaikan versi lengkap dapat Anda akses secara detail di berkas [changelog.md](changelog.md).

