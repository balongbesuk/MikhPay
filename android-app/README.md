<p align="center">
<img width="300" height="600" alt="image" src="https://github.com/user-attachments/assets/c231ce2d-e0c2-4197-a0d8-6a63db087fda" />
</p>

# MikhPay-Forwarder (Aplikasi Android)

Aplikasi Android native ringan yang dirancang untuk mendengarkan notifikasi pembayaran e-wallet/bank secara otomatis di HP server operator, lalu meneruskannya secara real-time via Webhook JSON ke sistem verifikasi MikhPay Anda (`qris_verify.php`).

Aplikasi ini menggantikan kebutuhan alat otomatisasi pihak ketiga seperti MacroDroid, memberikan setup yang jauh lebih sederhana, bebas crash latar belakang, dan konsumsi baterai yang sangat minim.

---

## Fitur Utama

- **1-Click Login GoBiz & Auto-Sync Token**: Terintegrasi langsung dengan portal web resmi GoBiz via WebView. Pengguna cukup login dengan akun GoBiz di aplikasi, dan aplikasi akan mendeteksi `access_token` beserta `refresh_token` secara otomatis serta mengunggahnya langsung ke server MikhPay tanpa perlu membuka DevTools/F12 manual di PC.
- **Silent Auto-Refresh Token GoBiz Proaktif**: Setelah Anda login 1 kali, aplikasi secara cerdas memeriksa dan memperbarui token GoBiz di latar belakang (*headless WebView*) setiap 45 menit sekali dan langsung mengunggah token baru ke server MikhPay. Anda **tidak perlu menginput OTP atau login ulang setiap hari**!
- **Filter Anti False-Positive (konservatif)**: Sebelum meneruskan, listener menolak notifikasi yang jelas-jelas BUKAN uang masuk — notifikasi yang masih berjalan (*ongoing*), ringkasan grup, dan teks yang mengandung frasa arah keluar (`transfer ke`, `kirim`, `penarikan`, `pencairan`, `refund`, `gagal`, `uang keluar`, `saldo berkurang`, `debit`, `ditarik`). Notifikasi yang meragukan TIDAK PERNAH diblokir: lebih baik diteruskan lalu server yang mencocokkan nominal dengan order pending, daripada pembayaran nyata hilang karena filter. Baris yang ditolak tercatat di log lokal sebagai `Ditolak` beserta kata kuncinya.
- **Antrean & Kirim Ulang Otomatis**: Bila webhook gagal (jaringan putus, server error 5xx), pembayaran masuk antrean persisten di HP dan dikirim ulang otomatis dengan backoff (30 dtk, 2 mnt, 10 mnt, 30 mnt, 1 jam, 3 jam, 6 jam; maks. 24 jam). `event_id` yang SAMA dipakai di tiap percobaan ulang, jadi server tidak membuat voucher ganda. Jumlah antrean tertunda tampil di layar utama; tiap baris log yang gagal punya tombol **Kirim Ulang**. Antrean dicoba lagi saat aplikasi dibuka atau notifikasi baru masuk. Server yang menolak (HTTP 4xx, mis. token salah) TIDAK dikirim ulang — perbaiki Token Webhook QRIS, lalu kirim ulang manual.
- **Penyadapan Notifikasi Latar Belakang**: Menggunakan layanan bawaan Android `NotificationListenerService` yang berjalan stabil 24/7 di background.
- **Setelah Restart HP, Buka Aplikasi Sekali**: `BootReceiver` sengaja TIDAK lagi meluncurkan aplikasi saat boot — sejak Android 10 peluncuran Activity dari background dibatasi sistem (sering gagal diam-diam) dan bila berhasil justru mengganggu. Yang menghidupkan listener adalah sistem lewat izin Notification Listener, bukan aplikasi. Setelah HP restart, buka aplikasi sekali dan pastikan status hijau serta "Terakhir aktif" di layar utama menunjukkan waktu terbaru.
- **Indikator "Terakhir Aktif"**: Layar utama menampilkan "Terakhir aktif: dd/MM HH:mm" (terakhir listener menerima/meneruskan notifikasi atau aplikasi dibuka), agar operator bisa memastikan aplikasi masih hidup setelah restart atau sepi order.
- **Pengabaian Optimasi Baterai**: Akses satu-klik langsung dari aplikasi untuk menonaktifkan pembatasan daya baterai sistem Android, menjaga agar sistem operasi HP tidak membunuh aplikasi di latar belakang.
- **Regex Parsing Dinamis**: Membaca teks nominal uang secara cerdas dari isi notifikasi (contoh: mengekstrak `10045` dari `Rp 10.045` atau `IDR 10,045`). Dilengkapi **Kustomisasi Regex** langsung pada form pengaturan aplikasi. Angka tanpa prefix `Rp`/`IDR` hanya dibaca bila teks mengandung konteks uang masuk (`masuk`, `terima`, `credit`, `received`) — nomor referensi, nomor HP, atau kode OTP tanpa konteks itu tidak dianggap nominal. Teks yang diproses dibatasi 500 karakter, parsing berjalan di thread background dengan timeout 2 detik, dan pola kustom diuji saat disimpan (tombol **Uji Pola** mencoba pola pada contoh teks).
- **API Key Tidak Lagi Lewat URL**: Sejak ronde ini, API Key hanya dikirim lewat header `X-API-Key` dan body — tidak lagi lewat query string URL (URL tercatat di access log server/proxy). Server tetap menerima kunci lewat header/body, dan tetap menerima `?token=`/`?api_key=` dari MacroDroid & aplikasi lama (cara lama itu *deprecated*). **Rotasi masih diperlukan**: kunci yang pernah terkirim lewat URL oleh aplikasi lama mungkin sudah tercatat di access log — putar (ganti) `MIKHMON_API_KEY`/`QRIS_SECRET_TOKEN` di server setelah semua HP diperbarui ke aplikasi baru, lalu isi token webhook dan API key admin yang baru pada kolom masing-masing di aplikasi.
- **Daftar Putih Aplikasi (Whitelist)**: Anda dapat menentukan aplikasi perbankan atau e-wallet mana saja yang ingin disadap notifikasinya (GoBiz, Dana, OVO, ShopeePartner, BCA Mobile, dll.).
- **Panel Log Riwayat Lokal**: Menampilkan daftar riwayat 20 pengiriman notifikasi terakhir secara visual di halaman utama lengkap dengan tanggal (`dd/MM HH:mm`, `Kemarin` untuk kemarin), nominal, dan status berbahasa Indonesia (`Terkirim` / `Gagal koneksi` / `Ditolak server` / `Ditolak` / `Simulasi`). Tiap baris punya tombol **Salin** dan — untuk baris gagal — **Kirim Ulang**; isi mentah respons server tersembunyi di balik **Lihat detail**. Tombol **Hapus Riwayat** kini terpisah dari tombol tes dan meminta konfirmasi sebelum menghapus. Log lokal tidak menyimpan judul/isi lengkap notifikasi (hanya pengirim, nominal, status, waktu).
- **Simulator Notifikasi Terintegrasi**: Tombol simulasi untuk mengirimkan notifikasi tiruan (GoPay Rp 25.045) ke HP Anda sendiri untuk menguji Regex, Listener, dan koneksi Webhook secara langsung tanpa uang sungguhan. Notifikasi simulasi selalu ditandai `[SIMULASI] Uang masuk Rp 25.045 — bukan pembayaran nyata` (judul + isi) dan TIDAK PERNAH diteruskan ke server — listener hanya mencatatnya di log lokal sebagai `SIMULASI`. Tombol "Test Webhook" mengirim payload dengan `"test": true` dan angka palsu Rp 12.345; server MikhPay mengenali nominal 12345 sebagai tes dan tidak membuat voucher.
- **Dukungan HTTP (Cleartext) Hanya untuk Server Lokal**: `https://` selalu diizinkan; `http://` HANYA diizinkan bila host adalah IP privat (RFC1918: `10.x`, `172.16.x–172.31.x`, `192.168.x`), `127.0.0.1`/`::1`, atau `localhost` — dan aplikasi menampilkan peringatan eksplisit bila Webhook URL memakai `http://`. `http://` ke host publik DITOLAK (webhook/token tidak dikirim, dicatat FAILED). Sengaja tidak memakai `networkSecurityConfig` yang melarang cleartext global: config OS tidak bisa menyatakan rentang RFC1918, jadi pelarangan global akan ikut mematikan server lokal `http://192.168.x.x` yang sah.
- **Kredensial Terenkripsi & Tanpa Backup**: Token webhook QRIS, API key admin, dan token akses GoBiz disimpan di `EncryptedSharedPreferences` (AndroidX Security, kunci di Android Keystore), bukan plaintext. Saat pertama jalan setelah update, kredensial lama dipindahkan otomatis dari plaintext lalu dihapus dari sana. `android:allowBackup="false"` — kredensial tidak ikut tercadangkan via `adb backup`/cloud. Bila pembuatan penyimpanan terenkripsi gagal di HP tertentu, kredensial lama dibiarkan di plaintext (aplikasi tetap jalan) dengan peringatan di layar utama, dan kredensial baru tidak disimpan sampai enkripsi tersedia.
- **Build Release Gagal Tanpa Keystore**: Build release TIDAK PERNAH fallback ke debug signing — bila keystore/password tidak tersedia, Gradle gagal dengan pesan jelas. Jangan distribusikan APK ter-sign debug.

---

## Nama Paket Aplikasi (Package Name Whitelist Bawaan)

Berikut adalah nama paket aplikasi populer untuk mempermudah konfigurasi whitelist:
- **GoPay Merchant / GoBiz**: `com.gojek.gopaymerchant` atau `com.sg.gobiz`
- **Dana**: `id.dana`
- **OVO**: `ovo.id`
- **Shopee Partner**: `com.shopee.partner`
- **BCA Mobile**: `id.co.bca.mobile`
- **Winpay Merchant**: `mobi.winpay.merchant`
- **MikhPay Simulator**: `com.mikhpay.forwarder` *(Wajib dimasukkan ke whitelist jika ingin menguji tombol simulasi!)*

---

## Cara Konfigurasi & Pengujian

1. **Instal APK** pada HP Android yang digunakan untuk menerima SMS/notifikasi mutasi saldo masuk.
2. **Berikan Izin Akses**:
   - **Izin Notifikasi (Android 13+)**: Saat pertama dibuka, aplikasi menjelaskan dulu lewat dialog kenapa izin notifikasi dibutuhkan, baru meminta izin. Bila Anda menolak, kartu panduan menetap muncul di layar utama: buka **Pengaturan HP → Aplikasi → MikhPay Forwarder → Notifikasi**, lalu aktifkan — atau ketuk **"Minta Izin Lagi"**. Tanpa izin ini, tombol Simulasi tidak menampilkan apa pun (dan akan menunjukkan kartu panduan, bukan diam).
   - **Akses Penyadap Notifikasi**: Ketuk tombol **"Grant Access Permission"**. Temukan **MikhPay Forwarder** di daftar pengaturan sistem, lalu aktifkan tombol izinnya.
   - **Abaikan Optimasi Baterai**: Ketuk tombol merah **"Disable Battery Optimization"** dan pilih **Izinkan (Allow)** pada dialog sistem.
3. **Isi Konfigurasi Utama**:
   - **Alamat Server (Webhook URL)**: Masukkan endpoint verifikasi MikhPay Anda (contoh: `https://wifiku.id/qris_verify.php`).
   - **Token Webhook QRIS (Token Rahasia)**: Masukkan token webhook/secret MikhPay Anda — kolom ini hanya untuk verifikasi pembayaran QRIS (`qris_verify.php`).
   - **API Key Admin (Upload Token GoPay)**: Masukkan API key admin MikhPay (`MIKHMON_API_KEY`) — kolom terpisah ini hanya untuk upload token GoPay dan cek status GoPay (`api.php`). Sejak server v3.2.29 kedua endpoint menerima kunci yang berbeda, jadi kedua kolom wajib diisi dengan kunci masing-masing; nilai lama yang sudah tersimpan tetap berada di kolom pertama dan kolom kedua mulai kosong.
   - **Pola baca nominal (opsional)**: Isi jika ingin menggunakan pola pencarian angka nominal kustom. Kosongkan untuk menggunakan pola bawaan sistem. Ketuk **Uji Pola** untuk mencoba pola pada contoh teks.
   - **Daftar aplikasi yang dipantau**: Masukkan daftar nama paket aplikasi target yang dipisahkan dengan koma (contoh: `com.gojek.gopaymerchant, com.mikhpay.forwarder`).
4. **Simpan Pengaturan**: Ketuk tombol **"Simpan Pengaturan"**.
5. **Uji Hubungan Server**: Ketuk **"Tes Koneksi"** untuk mengirimkan data pengujian.
6. **Sinkronisasi Token GoBiz Otomatis (1-Klik)**:
   - Ketuk tombol ungu **"🔑 Login GoBiz & Auto-Sync Token"**.
   - Masukkan nomor HP GoBiz & kode OTP Anda di dalam layar login resmi yang muncul.
   - Begitu login berhasil, aplikasi akan otomatis menangkap token sesi dan menyinkronkannya ke server MikhPay Anda seketika!
7. **Jalankan Simulasi**: Ketuk **"Simulasi Notifikasi"** di bagian bawah. Notifikasi tiruan GoPay akan muncul di layar atas Anda, disusul HP bergetar singkat, dan baris log sukses akan langsung terisi pada riwayat log di bawah.

---

## Cara Kompilasi (Build) dari Kode Sumber

Metode yang paling mudah, aman, dan direkomendasikan untuk meng-compile proyek ini adalah menggunakan **Android Studio**:

1. Buka aplikasi **Android Studio**.
2. Pilih menu **File > Open**, lalu pilih direktori folder `android-app/`.
3. Tunggu hingga proses sinkronisasi Gradle selesai secara otomatis (*Gradle Sync Finished*).
4. Buka menu atas: **Build > Build Bundle(s) / APK(s) > Build APK(s)**.
5. Setelah notifikasi build berhasil muncul di pojok kanan bawah, klik **locate** (atau buka folder `app/build/outputs/apk/release/` atau `app/build/outputs/apk/debug/`).
6. Berkas APK hasil kompilasi siap dipindahkan dan dipasang ke HP Android Anda.

---

## 📥 Panduan Instalasi APK di HP Android

Karena aplikasi ini dikompilasi secara mandiri (*self-signed*) dan di-host di luar Google Play Store, silakan ikuti panduan berikut agar proses instalasi berjalan lancar:

1. **Kirim Berkas APK ke HP**: Pindahkan berkas `app-release.apk` hasil kompilasi dari komputer ke HP Android Anda (bisa melalui kabel data USB, Google Drive, atau dikirim lewat WhatsApp).
2. **Izinkan Instalasi dari Sumber Tidak Dikenal**:
   * Buka berkas APK tersebut di HP. Jika muncul peringatan keamanan, klik **Settings / Pengaturan**.
   * Aktifkan opsi **"Allow from this source"** (Izinkan dari sumber ini) untuk aplikasi pengelola berkas (File Manager) atau WhatsApp yang Anda gunakan untuk membuka berkas.
3. **Peringatan Google Play Protect (Penting)**:
   * Google Play Protect akan memunculkan dialog peringatan karena aplikasi ini belum didaftarkan secara berbayar di Google Play Store (berwarna merah/kuning).
   * **PENTING**: Klik tulisan **"Install Anyway"** (Tetap Instal). Jangan mengklik tombol *OK* karena itu akan membatalkan proses instalasi aplikasi.
4. **Buka Aplikasi**: Lakukan izin Notifikasi dan Akses Penyadap Notifikasi sesuai langkah konfigurasi di atas.

---

## 🛠️ Masalah & Solusi (Troubleshooting / Q&A)

#### Q: Notifikasi tiruan dari tombol "Simulasi Notifikasi" tidak muncul di layar atas HP saya.
* **Solusi 1 (Izin Notifikasi Diblokir)**: Masuk ke **Pengaturan HP > Aplikasi > Kelola Aplikasi > MikhPay Forwarder**. Ketuk menu **Notifications** (Notifikasi), lalu pastikan statusnya aktif (**Allowed/Izinkan**). Pada Android 13+, Anda wajib mengklik "Allow" pada popup izin saat aplikasi pertama kali dijalankan.
* **Solusi 2 (Sistem Operasi HP Menahan)**: Di beberapa perangkat dengan antarmuka kustom (seperti MIUI/HyperOS Xiaomi, Oppo, Vivo), pastikan Anda memberikan izin akses layar kunci dan notifikasi mengambang (*floating notifications*) untuk aplikasi MikhPay di menu perizinan aplikasi.

#### Q: Notifikasi simulasi muncul, tapi log di bawah tetap kosong ("Belum ada riwayat").
* **Solusi 1 (Belum Klik Save)**: Pastikan Anda sudah mengklik tombol hijau **Save Settings** terlebih dahulu sebelum menekan tombol simulasi.
* **Solusi 2 (Whitelist Tidak Sesuai)**: Pastikan nama paket **`com.mikhpay.forwarder`** sudah terdaftar pada kolom *Target Apps Whitelist*. Jika tidak terdaftar, layanan listener akan mengabaikan notifikasi simulasi tersebut karena dianggap bukan berasal dari aplikasi yang disetujui.
* **Catatan**: Simulasi yang berhasil TIDAK tampil sebagai `SUCCESS` — ia tercatat sebagai baris `SIMULASI` (biru) di log, dan tidak pernah diteruskan ke server. Bila log menampilkan `SIMULASI`, berarti simulasi bekerja dengan benar.

#### Q: Setelah HP restart, apakah aplikasi langsung aktif sendiri?
* **Jawaban**: Tidak otomatis membuka layar — sejak Android 10, aplikasi tidak boleh meluncurkan tampilan sendiri saat boot. Yang menghidupkan penyadap notifikasi adalah sistem Android lewat izin Notification Listener yang sudah Anda berikan. Setelah HP restart, **buka aplikasi sekali** dan periksa: status akses notifikasi hijau dan **"Terakhir aktif"** menunjukkan waktu terbaru. Bila "Terakhir aktif" sudah lama, periksa izin akses notifikasi dan optimasi baterai.

#### Q: Webhook URL saya `http://...` tapi webhook selalu FAILED / ditolak.
* **Solusi**: Aplikasi hanya mengizinkan `http://` untuk server lokal — IP privat (`10.x`, `172.16.x–172.31.x`, `192.168.x`), `127.0.0.1`, atau `localhost`. `http://` ke domain/IP publik ditolak demi keamanan (API key dan token GoBiz tidak boleh terkirim tanpa enkripsi). Pakai `https://` untuk server publik, atau pastikan HP dan server berada di jaringan lokal yang sama bila memakai IP privat.

#### Q: Mengapa setelah HP didiamkan beberapa jam, aplikasi berhenti meneruskan notifikasi otomatis?
* **Solusi**: Sistem Android memiliki fitur manajemen daya baterai yang agresif. Anda harus menonaktifkan optimasi baterai untuk aplikasi MikhPay:
  1. Ketuk tombol merah **"Disable Battery Optimization"** di aplikasi MikhPay dan pilih **Allow**.
  2. Buka **App Info MikhPay > Penghemat Baterai (Battery Saver)**, ganti setelannya dari *Pintar/Smart* menjadi **"Tidak Dibatasi" (No Restrictions / Unrestricted)**.

#### Q: Log Riwayat menunjukkan status "FAILED: Gagal koneksi ke server".
* **Solusi 1 (Jaringan Berbeda)**: Jika Webhook URL Anda menggunakan IP lokal (misalnya `http://192.168.1.100/qris_verify.php`), pastikan HP Android Anda terhubung ke jaringan Wi-Fi yang sama dengan komputer/server tempat database MikhPay berada. HP tidak akan bisa mengakses server lokal jika menggunakan kuota data seluler.
* **Solusi 2 (Salah Ketik URL)**: Periksa kembali penulisan URL Webhook. Pastikan tidak ada spasi di ujung teks, dan gunakan awalan protokol yang benar (`http://` atau `https://`).

#### Q: Angka nominal transaksi tidak terbaca dari notifikasi pembayaran e-wallet.
* **Solusi**: Struktur pesan notifikasi aplikasi e-wallet mungkin telah diperbarui. Silakan gunakan kolom **Custom Parsing Regex (Opsional)** untuk menulis pola pencari nominal Anda sendiri. Sistem akan mencari kecocokan grup tangkapan pertama `(...)` dalam pola Regex Anda sebagai nominal bersih yang dikirim ke server.

##### 💡 Contoh Pola Custom Regex & Hasil Ekstraksinya:

1. **Pola Standar (Rp / IDR Bawaan)**:
   * **Pola Regex**: `(?:Rp\.?|IDR)\s*([0-9]{1,3}(?:\.[0-9]{3})+|[0-9]{1,3}(?:,[0-9]{3})+|[0-9]+)`
   * **Contoh Teks**: *"Uang masuk Rp 10.043 sukses"* atau *"Credit IDR 10,000"*
   * **Hasil Ekstraksi**: `10043` atau `10000` *(Pembersih tanda pemisah titik/koma bekerja secara otomatis)*.

2. **Mencari Nominal Setelah Kata Spesifik (Contoh: "sebesar [Nominal]")**:
   * **Pola Regex**: `sebesar\s+([0-9.,]+)`
   * **Contoh Teks**: *"Anda menerima transfer sebesar 25.050 dari Pelanggan"*
   * **Hasil Ekstraksi**: `25050`.

3. **Mencari Nominal Setelah Simbol/Kata Tertentu (Contoh: "Credit: [Nominal]")**:
   * **Pola Regex**: `Credit:\s*([0-9.,]+)`
   * **Contoh Teks**: *"Mutasi saldo masuk - Credit: 15,000"*
   * **Hasil Ekstraksi**: `15000`.

4. **Regex Sederhana Mengambil Angka Pemisah Ribuan (4-8 Digit)**:
   * **Pola Regex**: `\b([0-9]{1,3}(?:\.[0-9]{3})+|[0-9]{1,3}(?:,[0-9]{3})+)\b`
   * **Contoh Teks**: *"Terima transfer 5.025 dari GoPay"*
   * **Hasil Ekstraksi**: `5025`.

---

#### Q: Saat Login GoBiz & Auto-Sync Token berhasil login tapi muncul status "Unauthorized. Invalid or missing API Key" (HTTP 401).
* **Solusi 1 (Server VPS/Hosting Belum di-Update)**: Jika Anda baru saja memperbarui aplikasi Android ke v3.2, pastikan server MikhPay (VPS Linux / aaPanel / cPanel) Anda juga sudah diperbarui dengan menjalankan `git pull origin main`. Versi backend `api.php` terbaru diperlukan agar server mengenali endpoint `action=update_gopay_token` (sejak v3.2.29 endpoint ini hanya menerima API key admin — lihat Solusi 2).
* **Solusi 2 (Validasi API Key)**: Sejak server v3.2.29, `update_gopay_token` HANYA menerima `MIKHMON_API_KEY` (API key admin) lewat header `X-API-Key` / form-data POST — `QRIS_SECRET_TOKEN` / token webhook DITOLAK (401). Aplikasi kini punya dua kolom terpisah: **Token Webhook QRIS** untuk `qris_verify.php` dan **API Key Admin (Upload Token GoPay)** untuk `update_gopay_token`/`gopay_status`. Pastikan keduanya tidak tertukar dan kolom API Key Admin tidak kosong; aplikasi sengaja tidak memakai token webhook sebagai pengganti API key admin.
* **Solusi 3 (Periksa Webhook URL)**: Pastikan kolom **Webhook URL** di aplikasi Android mengarah ke alamat domain/IP server MikhPay yang benar (contoh: `https://domainanda.com/qris_verify.php`). Aplikasi Android akan otomatis menyesuaikan rute pengiriman token ke `api.php?action=update_gopay_token`.



