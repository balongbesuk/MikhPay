

<p align="center">
<img width="300" height="600" alt="Mikhpay" src="https://github.com/user-attachments/assets/62476dd3-ece8-411f-9a02-01f63bf79807" />
</p>

# MikhPay-Forwarder (Aplikasi Android)

Aplikasi Android native ringan yang dirancang untuk mendengarkan notifikasi pembayaran e-wallet/bank secara otomatis di HP server operator, lalu meneruskannya via Webhook JSON ke sistem verifikasi MikhPay Anda (`qris_verify.php`).

Aplikasi ini menggantikan kebutuhan alat otomatisasi pihak ketiga seperti MacroDroid, dengan setup yang lebih sederhana daripada otomasi pihak ketiga.

---

## Fitur Utama

- **1-Click Login GoBiz & Auto-Sync Token**: Terintegrasi langsung dengan portal web resmi GoBiz via WebView. Pengguna cukup login dengan akun GoBiz di aplikasi, dan aplikasi akan mendeteksi `access_token` beserta `refresh_token` secara otomatis serta mengunggahnya langsung ke server MikhPay tanpa perlu membuka DevTools/F12 manual di PC.
- **Silent Auto-Refresh Token GoBiz**: Setelah login, aplikasi memeriksa kebutuhan refresh token di latar belakang (*headless WebView*) dengan interval **6 jam** dan mengunggah token baru ke server MikhPay selama sesi GoBiz masih berlaku. Bila sesi kedaluwarsa, login/OTP ulang tetap diperlukan.
- **Notifikasi Token Mati + Email Login Terisi Otomatis**: Bila silent refresh gagal karena sesi GoBiz kedaluwarsa, aplikasi memunculkan notifikasi **"Token GoPay mati"** (maksimal satu per 6 jam agar tidak spam; penanda direset sesudah refresh/login sukses berikutnya, dan notifikasi hilang sesudah login berhasil). Ketuk notifikasi untuk membuka halaman login GoBiz di aplikasi. Bila kolom opsional **Email GoBiz** di pengaturan diisi, kolom email pada form login terisi otomatis — hanya di host GoBiz resmi dan hanya bila kolomnya masih kosong. **Password TIDAK disimpan dan TIDAK diisi aplikasi, form TIDAK dikirim otomatis, dan OTP TIDAK dibaca dari notifikasi mana pun**: Anda memilih sendiri login pakai password atau OTP, lalu menekan Masuk sendiri. Sesudah login berhasil, token ter-upload otomatis seperti biasa. Email GoBiz disimpan di penyimpanan terenkripsi yang sama dengan kunci lain; kosongkan kolomnya bila tidak mau memakai pre-fill ini. Bila izin notifikasi ditolak, tidak ada notifikasi yang muncul — status token di layar utama tetap menjadi penanda.
- **Notifikasi Pengingat Refresh Token**: Bila token GoPay belum ter-refresh lebih dari **7 jam** (jadwal refresh 6 jam + tenggang 1 jam) — misalnya karena aplikasi dimatikan penghemat baterai sehingga refresh diam tidak berjalan — aplikasi memunculkan notifikasi **"Token GoPay perlu di-refresh"** (maksimal satu per 6 jam; hilang sendiri sesudah refresh sukses berikutnya). Ketuk notifikasi untuk membuka aplikasi; refresh berjalan otomatis **tanpa login** selama sesi GoBiz masih hidup. Pemeriksaannya memakai alarm tidak eksak per jam (tanpa izin alarm eksak, tanpa pustaka tambahan) yang dipasang saat aplikasi dibuka dan sesudah HP restart. Batasnya: aplikasi yang di-force-stop atau penghemat baterai yang sangat agresif tetap bisa menahan alarm ini, jadi pengecualian baterai untuk aplikasi tetap dianjurkan. Bila izin notifikasi ditolak, pengingat tidak muncul — status token di layar utama tetap menjadi penanda.
- **Filter Anti False-Positive (konservatif)**: Sebelum meneruskan, listener menolak notifikasi yang jelas-jelas BUKAN uang masuk — notifikasi yang masih berjalan (*ongoing*), ringkasan grup, dan teks yang mengandung frasa arah keluar (`transfer ke`, `kirim`, `penarikan`, `pencairan`, `refund`, `gagal`, `uang keluar`, `saldo berkurang`, `debit`, `ditarik`). Notifikasi yang meragukan TIDAK PERNAH diblokir: lebih baik diteruskan lalu server yang mencocokkan nominal dengan order pending, daripada pembayaran nyata hilang karena filter. Baris yang ditolak tercatat di log lokal sebagai `Ditolak` beserta kata kuncinya.
- **Antrean & Kirim Ulang Otomatis**: Bila webhook gagal (jaringan putus, server error 5xx), pembayaran masuk antrean persisten di HP dan dikirim ulang otomatis dengan backoff (30 dtk, 2 mnt, 10 mnt, 30 mnt, 1 jam, 3 jam, 6 jam; maks. 24 jam). `event_id` yang SAMA dipakai di tiap percobaan ulang, sehingga server dapat mengenali percobaan ulang yang sama dan mengurangi risiko voucher ganda. Jumlah antrean tertunda tampil di layar utama; tiap baris log yang gagal punya tombol **Kirim Ulang**. Antrean dicoba lagi saat aplikasi dibuka atau notifikasi baru masuk. Server yang menolak (HTTP 4xx, mis. token salah) TIDAK dikirim ulang — perbaiki Token Webhook QRIS, lalu kirim ulang manual.
- **Penyadapan Notifikasi Latar Belakang**: Menggunakan layanan bawaan Android `NotificationListenerService` yang berjalan di background selama izin akses notifikasi aktif dan tidak dihentikan penghemat baterai HP.
- **Setelah Restart HP, Buka Aplikasi Sekali**: `BootReceiver` sengaja TIDAK lagi meluncurkan aplikasi saat boot — sejak Android 10 peluncuran Activity dari background dibatasi sistem (sering gagal diam-diam) dan bila berhasil justru mengganggu. Yang menghidupkan listener adalah sistem lewat izin Notification Listener, bukan aplikasi. Setelah HP restart, buka aplikasi sekali dan pastikan status hijau serta "Terakhir aktif" di layar utama menunjukkan waktu terbaru.
- **Indikator "Terakhir Aktif"**: Layar utama menampilkan "Terakhir aktif: dd/MM HH:mm" (terakhir listener menerima/meneruskan notifikasi atau aplikasi dibuka), agar operator bisa memastikan aplikasi masih hidup setelah restart atau sepi order.
- **Pengabaian Optimasi Baterai**: Akses satu-klik langsung dari aplikasi untuk menonaktifkan pembatasan daya baterai sistem Android, menjaga agar sistem operasi HP tidak membunuh aplikasi di latar belakang.
- **Regex Parsing Dinamis**: Membaca teks nominal uang secara cerdas dari isi notifikasi (contoh: mengekstrak `10045` dari `Rp 10.045` atau `IDR 10,045`). Dilengkapi **Kustomisasi Regex** langsung pada form pengaturan aplikasi. Angka tanpa prefix `Rp`/`IDR` hanya dibaca bila teks mengandung konteks uang masuk (`masuk`, `terima`, `credit`, `received`) — nomor referensi, nomor HP, atau kode OTP tanpa konteks itu tidak dianggap nominal. Teks yang diproses dibatasi 500 karakter, parsing berjalan di thread background dengan timeout 2 detik, dan pola kustom diuji saat disimpan (tombol **Uji Pola** mencoba pola pada contoh teks).
- **Dua Kunci, Dua Kolom, Tidak Lewat URL**: **Token Webhook QRIS** hanya dikirim ke `qris_verify.php`, sedangkan **API Key Admin** hanya dikirim ke `api.php` untuk upload/cek status token GoPay. Keduanya dikirim lewat header `X-API-Key` dan body, tidak lewat query string URL (URL dapat tercatat di access log server/proxy). Server masih menerima `?token=`/`?api_key=` pada `qris_verify.php` untuk MacroDroid/aplikasi lama, tetapi cara itu *deprecated*. **Rotasi**: bila kunci pernah terkirim lewat URL, ganti `MIKHMON_API_KEY`, `QRIS_WEBHOOK_TOKEN`, dan/atau `QRIS_SECRET_TOKEN` yang terekspos di server, lalu isi nilai baru pada kolom masing-masing.
- **Daftar Putih Aplikasi (Whitelist)**: Anda dapat menentukan aplikasi perbankan atau e-wallet mana saja yang ingin disadap notifikasinya (GoBiz, Dana, OVO, ShopeePartner, BCA Mobile, dll.).
- **Panel Log Riwayat Lokal**: Menampilkan daftar riwayat 20 pengiriman notifikasi terakhir secara visual di halaman utama lengkap dengan tanggal (`dd/MM HH:mm`, `Kemarin` untuk kemarin), nominal, dan status berbahasa Indonesia (`Terkirim` / `Gagal koneksi` / `Ditolak server` / `Ditolak` / `Simulasi`). Tiap baris punya tombol **Salin** dan — untuk baris gagal — **Kirim Ulang**; isi mentah respons server tersembunyi di balik **Lihat detail**. Tombol **Hapus Riwayat** kini terpisah dari tombol tes dan meminta konfirmasi sebelum menghapus. Log lokal tidak menyimpan judul/isi lengkap notifikasi (hanya pengirim, nominal, status, waktu).
- **Simulator Notifikasi Terintegrasi**: Tombol simulasi untuk mengirimkan notifikasi tiruan (GoPay Rp 25.045) ke HP Anda sendiri untuk menguji Regex dan Listener tanpa uang sungguhan. Notifikasi simulasi selalu ditandai `[SIMULASI] Uang masuk Rp 25.045 — bukan pembayaran nyata` (judul + isi) dan TIDAK PERNAH diteruskan ke server — listener hanya mencatatnya di log lokal sebagai `SIMULASI`. Tombol "Tes Koneksi" mengirim payload dengan `"test": true` dan angka palsu Rp 12.345; server MikhPay mengenali penanda tes dan nominal 12345 itu sebagai tes, bukan pembayaran, dan tidak membuat voucher.
- **Dukungan HTTP (Cleartext) Hanya untuk Server Lokal**: `https://` selalu diizinkan; `http://` HANYA diizinkan bila host adalah IP privat (RFC1918: `10.x`, `172.16.x–172.31.x`, `192.168.x`), `127.0.0.1`/`::1`, atau `localhost` — dan aplikasi menampilkan peringatan eksplisit bila Webhook URL memakai `http://`. `http://` ke host publik DITOLAK (webhook/token tidak dikirim dan dicatat sebagai gagal). Sengaja tidak memakai `networkSecurityConfig` yang melarang cleartext global: config OS tidak bisa menyatakan rentang RFC1918, jadi pelarangan global akan ikut mematikan server lokal `http://192.168.x.x` yang sah.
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

## Cara Pasang & Konfigurasi

1. **Pasang aplikasi** pada HP Android yang menerima notifikasi mutasi saldo masuk. Gunakan berkas aplikasi dari sumber yang Anda percaya (lihat catatan pemasangan di luar Play Store di bawah).
2. **Berikan Izin Akses**:
   - **Izin Notifikasi (Android 13+)**: Saat pertama dibuka, aplikasi menjelaskan dulu lewat dialog kenapa izin notifikasi dibutuhkan, baru meminta izin. Bila Anda menolak, kartu panduan menetap muncul di layar utama: buka **Pengaturan HP → Aplikasi → MikhPay Forwarder → Notifikasi**, lalu aktifkan — atau ketuk **"Minta Izin Lagi"**. Tanpa izin ini, tombol Simulasi tidak menampilkan apa pun (dan akan menunjukkan kartu panduan, bukan diam).
   - **Akses Penyadap Notifikasi**: Ketuk tombol **"Izinkan Akses Notifikasi"**. Temukan **MikhPay Forwarder** di daftar pengaturan sistem, lalu aktifkan izinnya.
   - **Abaikan Optimasi Baterai**: Ketuk tombol **"Matikan Penghemat Baterai"** dan pilih **Izinkan (Allow)** pada dialog sistem.
3. **Isi Konfigurasi Utama**:
   - **Alamat Server (Webhook URL)**: Masukkan endpoint verifikasi MikhPay Anda (contoh: `https://wifiku.id/qris_verify.php`).
   - **Token Webhook QRIS (Token Rahasia)**: Masukkan token webhook/secret MikhPay Anda — kolom ini hanya untuk verifikasi pembayaran QRIS (`qris_verify.php`).
   - **API Key Admin (Upload Token GoPay)**: Masukkan API key admin MikhPay (`MIKHMON_API_KEY`) — kolom terpisah ini hanya untuk upload token GoPay dan cek status GoPay (`api.php`). Sejak server v3.2.29 kedua endpoint menerima kunci yang berbeda, jadi kedua kolom wajib diisi dengan kunci masing-masing; nilai lama yang sudah tersimpan tetap berada di kolom pertama dan kolom kedua mulai kosong.
   - **Email GoBiz (opsional)**: Isi email akun GoBiz Anda bila ingin kolom email di halaman login GoBiz terisi otomatis (termasuk saat membuka login dari notifikasi "Token GoPay mati"). Password tidak pernah disimpan aplikasi — Anda memilih sendiri login pakai password atau OTP. Kosongkan bila tidak mau.
   - **Pola baca nominal (opsional)**: Isi jika ingin menggunakan pola pencarian angka nominal kustom. Kosongkan untuk menggunakan pola bawaan sistem. Ketuk **Uji Pola** untuk mencoba pola pada contoh teks.
   - **Daftar aplikasi yang dipantau**: Masukkan daftar nama paket aplikasi target yang dipisahkan dengan koma (contoh: `com.gojek.gopaymerchant, com.mikhpay.forwarder`).
4. **Simpan Pengaturan**: Ketuk tombol **"Simpan Pengaturan"**.
5. **Tes Koneksi**: Ketuk **"Tes Koneksi"**. Tes ini memakai **Token Webhook QRIS** (kolom pertama) dan mengirim nominal tes Rp 12.345; server MikhPay mengenalinya sebagai tes dan tidak membuat voucher.
6. **Login GoBiz & Sinkronisasi Token**:
   - Ketuk tombol **"Login GoBiz & Sinkronisasi Token"**. Aplikasi akan menolak membuka login bila **API Key Admin** (kolom kedua) masih kosong.
   - Masukkan nomor HP GoBiz & kode OTP Anda di layar login resmi yang muncul — atau login pakai email: bila kolom **Email GoBiz** di pengaturan diisi, emailnya sudah terisi otomatis dan Anda tinggal memilih login pakai password atau OTP, lalu menekan Masuk sendiri.
   - Begitu login berhasil, aplikasi menangkap token sesi dan mengunggahnya ke server MikhPay memakai API Key Admin.
7. **Jalankan Simulasi**: Ketuk **"Simulasi Notifikasi"**. Notifikasi tiruan bertanda `[SIMULASI]` akan muncul dan tercatat sebagai `Simulasi` di log lokal; notifikasi ini tidak diteruskan ke server.
8. **Setelah Restart HP**: Buka aplikasi sekali dan pastikan status akses notifikasi hijau serta “Terakhir aktif” menunjukkan waktu terbaru.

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

## 📥 Catatan Pemasangan di Luar Google Play Store

Bila Anda memasang berkas aplikasi dari luar Google Play Store, Android dapat menampilkan peringatan sumber tidak dikenal dan/atau Google Play Protect. Peringatan itu berarti aplikasi tidak terdistribusi/terverifikasi lewat Play Store — perlakukan sebagai sinyal risiko, bukan formalitas.

1. **Pastikan asal berkasnya**: hanya pasang berkas yang Anda buat sendiri atau terima dari sumber yang benar-benar Anda percaya. Bila ragu, jangan lanjutkan.
2. **Izinkan hanya seperlunya**: bila Android meminta izin “instal dari sumber ini”, berikan hanya untuk aplikasi yang Anda pakai membuka berkas tersebut, lalu matikan lagi izin itu sesudah pemasangan selesai.
3. **Jangan menonaktifkan Play Protect sebagai langkah rutin**. Bila Play Protect memperingatkan, baca pesannya. Pilihan seperti **“Install anyway”** hanya masuk akal bila Anda yakin berkas itu memang aplikasi yang dimaksud dan berasal dari sumber tepercaya; risiko aplikasi di luar Play Store tetap menjadi tanggung jawab Anda.
4. **Buka aplikasi** dan selesaikan izin notifikasi, akses penyadap notifikasi, serta pengecualian baterai seperti pada bagian Cara Pasang & Konfigurasi.

---

## 🛠️ Masalah & Solusi (Troubleshooting / Q&A)

#### Q: Notifikasi tiruan dari tombol "Simulasi Notifikasi" tidak muncul di layar atas HP saya.
* **Solusi 1 (Izin Notifikasi Diblokir)**: Masuk ke **Pengaturan HP > Aplikasi > Kelola Aplikasi > MikhPay Forwarder**. Ketuk menu **Notifications** (Notifikasi), lalu pastikan statusnya aktif (**Allowed/Izinkan**). Pada Android 13+, Anda wajib mengklik "Allow" pada popup izin saat aplikasi pertama kali dijalankan.
* **Solusi 2 (Sistem Operasi HP Menahan)**: Di beberapa perangkat dengan antarmuka kustom (seperti MIUI/HyperOS Xiaomi, Oppo, Vivo), pastikan Anda memberikan izin akses layar kunci dan notifikasi mengambang (*floating notifications*) untuk aplikasi MikhPay di menu perizinan aplikasi.

#### Q: Notifikasi simulasi muncul, tapi log di bawah tetap kosong ("Belum ada riwayat").
* **Solusi 1 (Belum Klik Save)**: Pastikan Anda sudah mengklik tombol **Simpan Pengaturan** terlebih dahulu sebelum menekan tombol simulasi.
* **Solusi 2 (Whitelist Tidak Sesuai)**: Pastikan nama paket **`com.mikhpay.forwarder`** sudah terdaftar pada kolom **Daftar aplikasi yang dipantau**. Jika tidak terdaftar, layanan listener akan mengabaikan notifikasi simulasi tersebut karena dianggap bukan berasal dari aplikasi yang disetujui.
* **Catatan**: Simulasi yang berhasil tidak tampil sebagai `Terkirim` — ia tercatat sebagai baris `SIMULASI` (biru) di log, dan tidak pernah diteruskan ke server. Bila log menampilkan `SIMULASI`, berarti simulasi bekerja dengan benar.

#### Q: Setelah HP restart, apakah aplikasi langsung aktif sendiri?
* **Jawaban**: Tidak otomatis membuka layar — sejak Android 10, aplikasi tidak boleh meluncurkan tampilan sendiri saat boot. Yang menghidupkan penyadap notifikasi adalah sistem Android lewat izin Notification Listener yang sudah Anda berikan. Setelah HP restart, **buka aplikasi sekali** dan periksa: status akses notifikasi hijau dan **"Terakhir aktif"** menunjukkan waktu terbaru. Bila "Terakhir aktif" sudah lama, periksa izin akses notifikasi dan optimasi baterai.

#### Q: Webhook URL saya `http://...` tapi webhook selalu gagal/ditolak.
* **Solusi**: Aplikasi hanya mengizinkan `http://` untuk server lokal — IP privat (`10.x`, `172.16.x–172.31.x`, `192.168.x`), `127.0.0.1`, atau `localhost`. `http://` ke domain/IP publik ditolak demi keamanan (API key dan token GoBiz tidak boleh terkirim tanpa enkripsi). Pakai `https://` untuk server publik, atau pastikan HP dan server berada di jaringan lokal yang sama bila memakai IP privat.

#### Q: Mengapa setelah HP didiamkan beberapa jam, aplikasi berhenti meneruskan notifikasi otomatis?
* **Solusi**: Sistem Android memiliki fitur manajemen daya baterai yang agresif. Anda harus menonaktifkan optimasi baterai untuk aplikasi MikhPay:
  1. Ketuk tombol **"Matikan Penghemat Baterai"** di aplikasi MikhPay dan pilih **Izinkan (Allow)**.
  2. Buka **App Info MikhPay > Penghemat Baterai (Battery Saver)**, ganti setelannya dari *Pintar/Smart* menjadi **"Tidak Dibatasi" (No Restrictions / Unrestricted)**.

#### Q: Log Riwayat menunjukkan status "Gagal koneksi".
* **Solusi 1 (Jaringan Berbeda)**: Jika Webhook URL Anda menggunakan IP lokal (misalnya `http://192.168.1.100/qris_verify.php`), pastikan HP Android Anda terhubung ke jaringan Wi-Fi yang sama dengan komputer/server tempat database MikhPay berada. HP tidak akan bisa mengakses server lokal jika menggunakan kuota data seluler.
* **Solusi 2 (Salah Ketik URL)**: Periksa kembali penulisan URL Webhook. Pastikan tidak ada spasi di ujung teks, dan gunakan awalan protokol yang benar (`http://` atau `https://`).

#### Q: Angka nominal transaksi tidak terbaca dari notifikasi pembayaran e-wallet.
* **Solusi**: Struktur pesan notifikasi aplikasi e-wallet mungkin telah diperbarui. Silakan gunakan kolom **Pola baca nominal (opsional)** untuk menulis pola pencari nominal Anda sendiri. Sistem akan mencari kecocokan grup tangkapan pertama `(...)` dalam pola Regex Anda sebagai nominal bersih yang dikirim ke server.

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

#### Q: Saat Login GoBiz & Sinkronisasi Token berhasil login tapi muncul status "Unauthorized. Invalid or missing API Key" (HTTP 401).
* **Solusi 1 (Server VPS/Hosting Belum di-Update)**: Pastikan server MikhPay (VPS Linux / aaPanel / cPanel) Anda juga sudah diperbarui dengan menjalankan `git pull origin main`. Versi backend `api.php` terbaru diperlukan agar server mengenali endpoint `action=update_gopay_token` (sejak v3.2.29 endpoint ini hanya menerima API key admin — lihat Solusi 2).
* **Solusi 2 (Validasi API Key)**: Sejak server v3.2.29, `update_gopay_token` HANYA menerima `MIKHMON_API_KEY` (API key admin) lewat header `X-API-Key` / form-data POST — `QRIS_SECRET_TOKEN` / token webhook DITOLAK (401). Aplikasi kini punya dua kolom terpisah: **Token Webhook QRIS** untuk `qris_verify.php` dan **API Key Admin (Upload Token GoPay)** untuk `update_gopay_token`/`gopay_status`. Pastikan keduanya tidak tertukar dan kolom API Key Admin tidak kosong; aplikasi sengaja tidak memakai token webhook sebagai pengganti API key admin.
* **Solusi 3 (Periksa Webhook URL)**: Pastikan kolom **Webhook URL** di aplikasi Android mengarah ke alamat domain/IP server MikhPay yang benar (contoh: `https://domainanda.com/qris_verify.php`). Aplikasi Android akan otomatis menyesuaikan rute pengiriman token ke `api.php?action=update_gopay_token`.



