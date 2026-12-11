<p align="center">
  <img src="img/logo.png" alt="MikhPay Logo" width="300" style="border-radius: 24px;" />
</p>

# MikhPay - Modernized with REST API & QRIS Mandiri

MikhPay (Mikrotik Hotspot Monitor & Transaction System) adalah aplikasi web berbasis PHP untuk mengelola dan memantau Hotspot MikroTik, khususnya untuk pembuatan voucher otomatis. Versi ini telah dimodernisasi dengan penambahan **REST API** untuk integrasi eksternal, **Portal Pembelian Voucher Mandiri** terintegrasi dengan **Sistem QRIS Dinamis Mandiri** (tanpa potongan payment gateway pihak ketiga), serta sistem **Pengerasan Keamanan (Security Hardening)** kelas enterprise.

Aplikasi ini dikembangkan dan dimodifikasi dari kode sumber asli [Mikhmon v3 oleh Laksamadi Guko](https://github.com/laksa19/mikhmonv3).

---

## 🚀 Fitur Utama & Modifikasi Baru

1. **Portal Pembelian Mandiri (`frontpage.php`)**
   - **Tampilan Modern & 100% Offline-Ready**: Desain premium berorientasi *mobile-first* yang menggunakan aset ikon dan font lokal sepenuhnya, sehingga tampil utuh di jaringan *Captive Portal* (pra-login hotspot tanpa internet).
   - **Sistem QRIS Mandiri**: Membuat QR Code QRIS dinamis (berisi nominal unik tambahan) secara lokal langsung dari *string* QRIS Statis Anda tanpa pihak ketiga.
   - **Real-time Updates**: Status pembayaran terpantau otomatis via *Smart On-Demand Polling* dan/atau WebSocket.

2. **REST API Endpoint (`api.php`)**
   - **Keamanan**: Otentikasi aman (`hash_equals`) menggunakan parameter `api_key` atau header `X-API-Key`.
   - **Informasi Paket & Generate Voucher**: Endpoint cepat untuk melihat profil hotspot dan membuat voucher secara programatis, serta sinkronisasi token GoPay Merchant.

3. **Verifikasi Pembayaran Otomatis Hybrid (`qris_verify.php` & `GoPayMerchantService.php`)**
   - **Dukungan GoPay Direct API & Android Forwarder / MacroDroid**: Mendukung pembacaan mutasi GoBiz langsung dari server maupun via webhook notifikasi HP, dilengkapi kunci transaksi global (`data/settlement.lock`) agar bebas duplikasi voucher.
   - **Auto-Cleanup & Retry**: Dilengkapi *cronjob* pembersih transaksi kedaluwarsa (`cron_qris.php`) dan *worker retry* otomatis (`cron_retry.php`) untuk transaksi yang sudah lunas saat router sempat offline.

4. **Penguatan Keamanan Sistem (Security Hardening - v3.2)**
   - **Brute-Force & CSRF Protection**: Membatasi kegagalan login maksimal **5 kali** (cooldown **10 menit**) serta wajib verifikasi token CSRF pada aksi sensitif admin.
   - **Penyimpanan Berpelindung PHP & Atomic Write**: Database (`data/database.php`), mutasi (`data/gopay_processed.php`), dan log (`voucher/activity_logs.php`) dilindungi header `<?php exit; ?>` dengan penulisan atomik.
   - **Konfigurasi Aman `.env.php`**: Mengisolasi semua kunci API dan `MIKHMON_CRYPTO_KEY` ke dalam berkas `.env.php` terproteksi eksekusi PHP.

5. **Pembaruan Sistem 1-Klik via Aplikasi (In-App One-Click Updater)**
   - **Bebas Login SSH / Terminal VPS**: Admin dapat memeriksa versi baru dan memperbarui sistem langsung dari menu **About / Tentang** di panel web admin cukup dengan satu klik tombol.
   - **Perlindungan Data**: Proses pembaruan otomatis mengecualikan berkas kredensial (`.env.php`), database sesi router (`data/`), dan riwayat transaksi (`voucher/`) sehingga data penting Anda dijamin aman 100%.

---

## 📦 Persyaratan Sistem (System Requirements)

- **PHP**: Versi **7.4** hingga **8.3** (Ekstensi wajib: `curl`, `json`, `mbstring`, `openssl`, `gd`).
- **Web Server**: Apache, Nginx (aaPanel / cPanel), LiteSpeed, atau **Mikhmon Server Windows** portable.
- **RouterOS MikroTik**: Versi **v6.x** atau **v7.x** dengan service **API** (`IP > Services > api`, port `8728`) aktif.

---

## 🛠️ Panduan Instalasi dari Awal (Step-by-Step)

### Opsi A: Instalasi di VPS / Hosting Linux (aaPanel, cPanel, Ubuntu/Debian)

1. **Clone atau Upload Kode Sumber ke Web Root**:
   Masuk ke terminal SSH menuju folder website Anda (misal `/www/wwwroot/domainanda.com` di aaPanel atau `public_html` di cPanel), lalu jalankan:
   ```bash
   git clone https://github.com/balongbesuk/MikhPay.git .
   ```
   *(Atau unduh file `.zip` dari GitHub lalu ekstrak ke dalam folder website Anda).*

2. **Atur Hak Akses (Permission) Folder Penyimpanan (Wajib di Linux/VPS)**:
   Agar aplikasi dapat menyimpan database sesi router, log, dan file transaksi QRIS, berikan hak milik (*owner*) ke user web server (`www` di aaPanel atau `www-data` di Ubuntu/Debian):
   ```bash
   chown -R www:www data voucher logs include img
   chmod -R 755 data voucher logs include img
   ```
   > [!IMPORTANT]
   > Jika folder `data/`, `voucher/`, dan `logs/` masih dimiliki oleh `root`, Anda akan mengalami kendala **gagal menyimpan router**, **gagal ganti password**, atau **error saat membuat QRIS**.

### Opsi B: Instalasi di Windows (Mikhmon Server Portable / XAMPP / Laragon)

1. **Menggunakan Mikhmon Server Windows**:
   - Ekstrak atau lakukan `git clone https://github.com/balongbesuk/MikhPay.git` ke dalam folder `Mikhmon Server/mikhmon/` (menggantikan isi folder `mikhmon` lama).
   - Jalankan `Mikhmon Server.exe` lalu klik tombol **Start** hingga indikator Apache & PHP berwarna hijau.
2. **Menggunakan XAMPP / Laragon**:
   - Salin folder proyek ke `C:\xampp\htdocs\mikhpay` atau `C:\laragon\www\mikhpay`, lalu nyalakan Apache.

---

### Langkah 3: Buat Berkas Lingkungan Terproteksi (`.env.php`)
Buat berkas baru bernama **`.env.php`** di root direktori MikhPay Anda (sejajar dengan `index.php` — bisa menyalin dari `.env.example`). Isi dan sesuaikan konfigurasi berikut:

```php
<?php header('HTTP/1.0 403 Forbidden'); exit; ?>
# ==============================================================================
# BERKAS KONFIGURASI LINGKUNGAN (.env.php)
# ==============================================================================

# API Key untuk mengamankan REST API (api.php / cron_retry.php / cron_qris.php)
MIKHMON_API_KEY="ganti_dengan_api_key_rahasia_anda"

# Kredensial QRIS Mandiri (Ganti dengan string hasil scan QR statis Anda)
QRIS_MODE=true
QRIS_STATIC_STRING="00020101021126670016COM.GO-JEK.WWW0118...YOUR_QRIS_STRING..."
QRIS_SECRET_TOKEN="ganti_dengan_token_webhook_rahasia_anda"

# Token KHUSUS verifikasi pembayaran (qris_verify.php), terpisah dari API key admin (v3.2.29).
# Isi dengan token acak baru di .env.php server; selama belum diisi, QRIS_SECRET_TOKEN masih diterima.
QRIS_WEBHOOK_TOKEN="isi_dengan_token_webhook_anda"

# Kunci enkripsi password router di database lokal
ENCRYPTION_KEY="ganti_dengan_kunci_enkripsi_unik_anda"

# WebSocket (Pusher / Soketi) - Opsional
WS_APP_ID=""
WS_APP_KEY=""
WS_APP_SECRET=""
WS_CLUSTER="ap1"
```

### Langkah 4: Login Pertama & Ganti Password Admin
1. Buka **Web Admin Panel** di browser: `http://domainanda.com/admin.php` (atau `http://127.0.0.1:8080/admin.php` di Windows).
2. Masuk menggunakan akun bawaan pertama kali:
   - **Username**: `mikhmon`
   - **Password**: `1234`
3. Di halaman **Admin Settings** (sebelah kanan), segera ubah **Username** dan **Password Admin** Anda lalu klik **Save** (password otomatis dienkripsi dengan `bcrypt`).

### Langkah 5: Hubungkan Sesi Router MikroTik & Paket Voucher
1. Pastikan port API MikroTik aktif di Winbox (**IP > Services > api**, port `8728`).
2. Di halaman **Session List** MikhPay, klik **Add Router**:
   - Isi **Session Name** (tanpa spasi, contoh: `Hotspot`), **IP MikroTik**, **Username**, **Password**, **Hotspot Name**, dan **DNS Name** (contoh: `wifi.net`), lalu klik **Save** dan **Connect**.
3. Buat profil paket voucher di menu **Hotspot > User Profiles > Add Profile** (pastikan kolom **Price** dan **Selling Price** diisi agar paket tampil di halaman pembelian pelanggan `frontpage.php`).

> [!IMPORTANT]
> Berkas `include/config.php` bawaan repositori sudah dikonfigurasi secara dinamis untuk memuat sesi dari database (`data/database.php`). Anda **TIDAK PERLU** menyalin atau mengubah nama `config.php.example` menjadi `config.php`.

### 6. Daftar URL Halaman Utama
*   **Web Admin Panel**: `http://domainanda.com/admin.php` (atau klik tombol **Lihat Portal Voucher** di sidebar Admin untuk pratinjau portal)
*   **Portal Mandiri Pelanggan**: `http://domainanda.com/` (Otomatis memuat `frontpage.php`)
*   **REST API**: `http://domainanda.com/api.php`
*   **Webhook Verifikasi QRIS**: `http://domainanda.com/qris_verify.php`

---

## 💳 Sistem Verifikasi Pembayaran QRIS (2 Opsi Fleksibel & Hybrid)

MikhPay v3.2 mendukung arsitektur verifikasi pembayaran ganda yang fleksibel. Anda bebas memilih metode verifikasi yang paling sesuai dengan kebutuhan infrastruktur hotspot Anda:

| Fitur / Perbandingan | Opsi 1: Notif Forwarder (Android) | Opsi 2: GoPay Merchant Direct API |
| :--- | :--- | :--- |
| **Kebutuhan Perangkat** | Membutuhkan HP Android menyala | **100% Tanpa HP** (Cukup Web Server) |
| **Kecepatan Respon** | Instan (< 2 detik via Push Notif) | 3 - 5 detik (On-demand polling) |
| **Ketergantungan Baterai** | Tergantung baterai & sinyal HP | Bebas dari masalah baterai HP tertidur |
| **Metode Kerja** | Event-driven webhook (`qris_verify.php`) | Polling mutasi jurnal GoBiz resmi |
| **Biaya Gateway** | **0% (Gratis)** | **0% (Gratis)** |

> [!TIP]
> **Mode Hybrid (Direkomendasikan)**: Anda dapat mengaktifkan **kedua opsi sekaligus**. Aplikasi HP Forwarder bertindak sebagai jalur kilat instan, sementara API GoPay bertindak sebagai *safety net* otomatis jika notifikasi di HP Anda tertunda. Proteksi kunci transaksi memastikan voucher tidak akan pernah terbit ganda.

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
2. Buka menu dropdown **MikhPay Billing** &gt; pilih **GoPay Merchant**.
3. Gulir ke bagian **Metode 2: Input Bearer Token Manual**.
4. Tempelkan (*paste*) token atau string cookie yang telah Anda salin tadi ke kolom **Bearer Token / Cookie Sesi**.
5. Klik tombol **Simpan & Uji Token**.

Sistem akan otomatis menghubungi server GoBiz, memvalidasi sesi, mendeteksi nama toko Anda (contoh: *Toko Anda - ID: G123456789*), dan mengaktifkan fitur auto-sync.

#### Langkah 3: Otomatisasi 24 Jam di Server (Background Cron / Task Scheduler - WAJIB)

> [!IMPORTANT]
> **WAJIB DIAKTIFKAN AGAR TOKEN TIDAK KEDALUWARSA**:
> Background Cron (Linux/Hosting) atau Windows Task Scheduler (PC Lokal) ini **wajib** dipasang dan berjalan 24 jam nonstop karena:
> 1. **Mencegah Token GoBiz Sering Kedaluwarsa**: Sistem menjalankan *Proactive Heartbeat* setiap 15 menit di background untuk memverifikasi keaktifan sesi dan me-refresh token secara mandiri. Tanpa cron ini, saat tidak ada transaksi sistem akan *idle* dan token GoBiz Anda akan mati diam-diam setelah 24 jam.
> 2. **Jaring Pengaman Transaksi**: Jika pembeli membayar lalu langsung menutup browser/HP-nya mati, background worker inilah yang otomatis mencocokkan mutasi uang masuk dan menerbitkan voucher di MikroTik.

**Cara Memasang di Hosting / VPS:**

1. **Di cPanel Hosting**:
   - Masuk ke cPanel &gt; cari menu **Cron Jobs**.
   - Pilih interval **Once Per Minute (`* * * * *`)**.
   - Pada kolom **Command**, masukkan:
     ```bash
     php -q /home/USER_CPANEL_ANDA/public_html/process/gopay_sync.php
     ```
   - Atau bisa menggunakan trigger URL (Web Cron):
     ```bash
     curl -s "https://domainanda.com/process/gopay_sync.php?api_key=API_KEY_ANDA" >/dev/null 2>&1
     ```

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
     - Output sukses saat tidak ada transaksi:
       `[GOPAY_SYNC] Antrean bersih. Tidak ada transaksi pending di MikhPay.`
   - **Metode 3: Pantau dari Web Admin MikhPay**:
     - Buka menu **MikhPay Billing > GoPay Merchant**.
     - Perhatikan baris **Terakhir Sinkronisasi (Last Sync)**: tanggal dan jam akan terus terbarui secara otomatis sesuai interval cron Anda.

> [!NOTE]
> **Privasi & Keamanan Git**: Token sesi, kredensial router, nomor HP, dan log mutasi GoPay Anda disimpan di dalam berkas lokal `data/database.php`, `data/gopay_processed.php`, dan `voucher/activity_logs.php` yang telah dimasukkan ke dalam `.gitignore`. Data sensitif Anda aman dan **TIDAK AKAN PERNAH** terunggah ke repositori Git publik.

---

## 📱 Aplikasi Android MikhPay-Forwarder (Alternatif Lebih Praktis)

Sebagai alternatif pengganti MacroDroid yang lebih mudah dikonfigurasi, andal, dan ramah baterai, Anda dapat menggunakan aplikasi Android bawaan **MikhPay-Forwarder** yang berada di dalam repositori ini pada folder [android-app/](android-app/).

### Fitur Aplikasi Android:
- **1-Click Login GoBiz & Auto-Sync Token**: Terintegrasi langsung dengan portal web resmi GoBiz via WebView di dalam aplikasi. Cukup login akun GoBiz di aplikasi, pasangan `access_token` dan `refresh_token` otomatis tertangkap dan langsung tersinkronkan ke server MikhPay Anda tanpa perlu DevTools/F12 di PC!
- **Silent Auto-Refresh Token GoBiz Proaktif**: Aplikasi secara cerdas memeriksa dan memperbarui token GoBiz di latar belakang (*headless WebView*) setiap 45 menit (serta auto-refresh mandiri di sisi server saat umur token $\ge 50$ menit) tanpa perlu menginput OTP atau login ulang setiap hari!
- **Konfigurasi Instan**: Hanya perlu mengisi URL Webhook (`https://yourdomain.com/qris_verify.php`) dan Token API Anda.
- **Sistem Latar Belakang Tangguh**: Menggunakan *NotificationListenerService* bawaan Android yang berjalan 24/7 di latar belakang dengan konsumsi daya sangat rendah.
- **Mulai Otomatis (Auto-Start on Boot)**: Otomatis aktif kembali di latar belakang saat HP dinyalakan ulang (restart) tanpa intervensi manual.
- **Abaikan Optimasi Baterai**: Satu ketukan tombol untuk menonaktifkan pembatasan daya baterai Android agar layanan tidak dibunuh oleh sistem HP secara sepihak.
- **Auto-Parsing & Regex Kustom**: Mengekstrak nominal transfer secara cerdas dari notifikasi (seperti GoPay Merchant, Dana, OVO, Shopee Partner, dll.). Dilengkapi kolom pengatur Regex kustom langsung di aplikasi untuk format teks khusus.
- **Panel Log Riwayat Lokal**: Menampilkan daftar 20 pengiriman notifikasi terakhir secara visual lengkap dengan status sukses/gagal dan respon server di halaman utama.
- **Simulator Notifikasi Terintegrasi**: Tombol uji simulasi terintegrasi untuk memicu notifikasi masuk tiruan langsung dari aplikasi guna memverifikasi parser Regex dan Webhook secara end-to-end tanpa uang sungguhan.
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
    *Token yang dipakai di URL di atas sebaiknya `QRIS_WEBHOOK_TOKEN` (token khusus verifikasi pembayaran, v3.2.29). `QRIS_SECRET_TOKEN` lama masih diterima selama masa transisi; pencabutan token lama adalah langkah terpisah.*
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
*Ganti `[ip-atau-domain-mikhpay]` pada baris pertama dengan IP/Domain publik atau lokal tempat Anda meng-host MikhPay. Mulai v3.2, seluruh font dan ikon portal disajikan secara lokal dari server MikhPay sehingga tidak lagi membutuhkan Walled Garden untuk CDN font/ikon eksternal.*

### 3. Login Otomatis (Auto-Login)
Setelah pembayaran lunas, portal MikhPay akan memunculkan tombol **"Hubungkan Sekarang"**. Tombol ini otomatis mengirimkan parameter login langsung ke MikroTik (`http://[dnsname]/login?username=[voucher]&password=[voucher]`) sehingga pengguna langsung terhubung ke internet tanpa perlu mengetik kode voucher secara manual.

---

## 💻 Panduan REST API (`api.php`)

Gunakan header `X-API-Key` atau parameter query `api_key` untuk otentikasi.

### A. Mendapatkan Daftar Paket/Profil
*   **Endpoint**: `GET /api.php`
*   **Parameter**:
    - `action=profiles`
    - `session=Hotspot` (Nama sesi router Anda)
*   **Contoh Request**:
    `GET http://localhost/api.php?action=profiles&session=Hotspot&api_key=mikhmon_api_key_12345`

### B. Membuat Voucher Baru
*   **Endpoint**: `POST /api.php`
*   **Parameter POST**:
    - `action=generate`
    - `session=Hotspot`
    - `profile=Profil_1Jam_2K` (Nama profil hotspot di MikroTik)
    - `qty=1`

---

## 🛠️ Pemecahan Masalah (Troubleshooting)

### 1. Error: `Call to undefined function putenv()`
*   **Penyebab**: VPS (seperti aaPanel) menonaktifkan fungsi `putenv()` demi alasan keamanan melalui direktif `disable_functions` di file `php.ini`.
*   **Solusi**: MikhPay v1.0+ sudah dilengkapi helper `mikhmonEnv()` yang aman dan kompatibel tanpa bergantung pada `putenv()`. Jika Anda masih menemui kendala ini, pastikan Anda menggunakan berkas `include/env_config.php` terbaru.

### 2. Kolom Input Kosong Kembali setelah Klik "Save" / Ping Host Kosong
*   **Penyebab**: Web server (user `www` atau `www-data`) tidak memiliki hak akses menulis (*write permission*) pada folder `/data`. Hal ini terjadi jika Anda melakukan clone/pull git menggunakan user `root`.
*   **Solusi**: Ubah kepemilikan owner folder `data/` menjadi `www` lewat File Manager aaPanel (klik kanan folder `data` -> **Permission** -> Ubah Owner ke **`www`** dengan permission **`755`** / **`775`** dan centang **Apply to subdir**).

### 3. Jangan Menimpa `config.php` dengan `config.php.example`
*   **Penyebab**: Pengguna lama Mikhmon terbiasa mengubah nama berkas `.example` ke `.php`. Pada MikhPay v1.0+, berkas `include/config.php` sudah disertakan langsung di repositori untuk menjembatani sesi router ke database.
*   **Solusi**: Biarkan `include/config.php` bawaan apa adanya. Anda hanya perlu menyalin `.env.example` ke `.env.php` di root folder dan menyesuaikan API Key Anda di sana.

### 4. Transaksi QRIS Berhasil Masuk Tapi Halaman Web Tetap Bengong (Status Pending)
*   **Penyebab 1 (Izin Folder):** Web server tidak memiliki hak akses menulis (*write permission*) pada folder `/voucher` di server aaPanel/Hosting Anda, sehingga berkas transaksi `.json` tidak bisa tersimpan.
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

## 📝 Changelog & Riwayat Perubahan

Riwayat pembaruan sistem dan log perbaikan versi lengkap dapat Anda akses secara detail di berkas [changelog.md](changelog.md).

