# Security Policy & Best Practices

Dokumen ini menjelaskan kebijakan keamanan dan fitur pengamanan pada **MikhPay v3.2.112**, serta rekomendasi konfigurasi untuk menjaga keamanan instalasi Anda. MikhPay adalah fork Mikhmon v3 (GPL-3.0) untuk RT/RW Net: portal penjualan voucher hotspot, verifikasi pembayaran QRIS, aplikasi Android forwarder, dan bot Telegram pemesanan voucher (opsional, default mati).

## Kebijakan Keamanan (Security Policy)

Jika Anda menemukan celah keamanan (vulnerability) pada aplikasi ini, mohon **jangan melaporkannya secara publik** melalui GitHub Issue. Hubungi pengelola repositori secara privat agar celah dapat diperbaiki sebelum dieksploitasi pihak lain. Jangan sertakan token, API key, password, atau data pelanggan asli dalam laporan — cukup langkah reproduksi dengan data contoh.

---

## Kredensial & Berkas Rahasia

- **`.env.php`**: kunci sensitif server disimpan di `.env.php` di root instalasi (salin dari `.env.php.example`), bukan `.env` polos. Berkas ini diawali baris pelindung PHP yang membalas **403 Forbidden** bila diakses lewat HTTP, dan tidak boleh ikut ter-commit ke Git — repo menyertakan `.gitignore` untuk `.env.php`, `data/*` (kecuali `.htaccess`), `logs/*` (kecuali `.htaccess`), dan `voucher/trans-*`; tetap periksa status Git instalasi Anda sebelum push, karena `.env.php` berisi `MIKHMON_API_KEY`, token QRIS, string QRIS statis, dan `ENCRYPTION_KEY`. (Fallback `.env` lama masih dibaca bila `.env.php` tidak ada; pindahkan ke `.env.php`.)
- **`ENCRYPTION_KEY` wajib diganti**: nilai placeholder di template diketahui publik. Atur string acak panjang (minimal 32 karakter) sebelum menyimpan password router; aplikasi menolak menyimpan password router baru selama kunci masih placeholder. Mengganti kunci sesudah password tersimpan membuat password lama tidak terbaca — ketik ulang password router di menu sesi sesudah mengganti kunci.
- **Token di database/pengaturan aplikasi**: beberapa token kini dikelola dari panel admin dan tersimpan di pengaturan aplikasi (`data/database.php`, juga berpelindung 403): token webhook QRIS hasil generate menu **Pembayaran > Aplikasi Android**, token + webhook secret bot Telegram dari menu **Pembayaran > Aplikasi Telegram**, serta token/refresh token GoPay. Nilai-nilai ini tidak dirender ke HTML awal — ditampilkan/disalin hanya sesudah admin login menekan Tampilkan/Salin lewat POST + CSRF, dan audit log tidak mencatat nilainya. Lindungi berkas data dan backup-nya seperti `.env.php` (izin berkas seketat mungkin, mis. `600`).
- **Password admin** disimpan sebagai hash **bcrypt**. Akun bawaan `mikhmon` / `1234` wajib diganti di menu **Pengaturan Admin** sebelum server dapat diakses orang lain.

## Pemisahan Kunci per Endpoint (H6)

Setiap endpoint hanya menerima kuncinya sendiri; kunci yang bocor dari satu jalur tidak bisa dipakai memutar jalur lain:

| Endpoint | Kunci yang diterima | Cara kirim |
|---|---|---|
| `qris_verify.php` (verifikasi pembayaran) | Token webhook dari menu Aplikasi Android (database), `QRIS_WEBHOOK_TOKEN`, atau `QRIS_SECRET_TOKEN` lama selama transisi. **API key admin ditolak.** | Header `X-API-Key` atau body form/JSON. Query `?token=` masih diterima untuk MacroDroid/aplikasi lama, tetapi *deprecated* karena URL tercatat di access log. |
| `api.php` semua aksi (`generate`, `profiles`, `gopay_status`, `update_gopay_token`) | Hanya `MIKHMON_API_KEY` (API key admin). Token QRIS lama (`QRIS_SECRET_TOKEN`) dan token webhook ditolak di endpoint ini — kunci yang disebar ke HP/MacroDroid tidak boleh bisa membuat voucher. | Header `X-API-Key` atau body POST/JSON. **Tidak pernah lewat GET/URL.** |
| `telegram_webhook.php` | Header `X-Telegram-Bot-Api-Secret-Token` harus cocok (`hash_equals`) dengan webhook secret yang dibuat server saat admin menekan **Sambungkan** di menu Aplikasi Telegram. | Diatur otomatis oleh server lewat `setWebhook`; default mati (503) sampai bot disambungkan. |
| Cron web (`process/cron_qris.php` dsb.) | `MIKHMON_API_KEY` | Header `X-API-Key` (query `?api_key=` lama masih diterima — utamakan header). Jalankan lewat CLI/cron server bila bisa. |

Perbandingan rahasia memakai perbandingan waktu-konstan (`hash_equals` lewat helper `verifySecret()`).

**Rotasi token webhook**: buat token baru dari menu **Pembayaran > Aplikasi Android** — token hasil generate sebelumnya langsung berhenti berlaku. Token dari `.env.php` dan token lama tetap diterima selama masa transisi agar MacroDroid/aplikasi lama tidak putus; untuk benar-benar memutus token lama, kosongkan/hapus `QRIS_SECRET_TOKEN` (dan `QRIS_WEBHOOK_TOKEN` bila sudah pindah ke token database) di `.env.php`, lalu perbarui semua pengirim. Bila `MIKHMON_API_KEY` pernah terkirim lewat URL, ganti nilainya di `.env.php` dan perbarui kolom API Key Admin di aplikasi Android.

## Pencocokan Nominal Unik & Pembayaran Ambigu

QRIS statis dicocokkan hanya dari nominal unik, tanpa ikatan ke pembeli — batas bawaan cara ini. Pesanan berlaku 15 menit (`MIKHPAY_ORDER_TTL`) di semua jalur. Bila satu nominal cocok ke lebih dari satu pesanan pending, settlement **menahan** pembayaran itu (`data/held_settlements.json`, notifikasi Telegram admin) dan tidak menerbitkan voucher ke tebakan mana pun; admin memilih pesanan yang benar di Pending Queue sesudah memastikan pemilik pembayaran. `event_id` wajib untuk forwarder baru agar kiriman ulang terdedup; pengirim lama tanpa `event_id` tetap diterima agar tidak putus, dengan dedup terbatas nominal+timestamp dan peringatan `QRIS_NO_EVENT_ID` di log.

## Klaim Voucher Berbasis Sesi (H7)

Kepemilikan pesanan portal dibuktikan oleh **sesi browser** pembeli (atau sesi admin), bukan parameter URL. Parameter `?mac=` lama sudah dihapus seluruhnya: MAC dari redirect hotspot dapat dipalsukan lewat URL, dan server di belakang NAT/tunnel tidak melihat IP LAN klien secara andal sehingga lookup IP→MAC tidak dipakai. Konsekuensinya, pembeli yang kehilangan sesi browsernya (ganti browser/HP, cookie terhapus) harus menghubungi admin untuk mengambil vouchernya — atau membeli lewat bot Telegram, yang kodenya tersimpan di riwayat chat. Tautan pembayaran dari bot memakai token klaim sekali pakai (hash-nya disimpan di transaksi, dibandingkan dengan `hash_equals`, lalu dimatikan sesudah dipakai).

## Bot Telegram

- Default mati; aktif hanya sesudah admin menyambungkan bot dari menu **Pembayaran > Aplikasi Telegram** (tempel token @BotFather → Sambungkan). Server memvalidasi token (`getMe`), membuat webhook secret acak (`random_bytes(32)`), dan memasang webhook sendiri — token tidak pernah ditulis ke `.env.php` dari web, tidak ada di HTML/URL/log.
- Webhook menolak update tanpa secret header yang cocok, mendeduplikasi `update_id`, membatasi 20 update/chat/10 menit, hanya melayani chat pribadi, dan satu pesanan pending per pembeli. Harga selalu dibaca ulang dari router; gerbang token GoPay kedaluwarsa menolak pesanan baru sama seperti portal.
- Fitur per-pelanggan (Voucher Saya, Beli Lagi, Putuskan Koneksi) hanya bekerja untuk pesanan milik chat + user Telegram peminta; tombol yang diteruskan ke chat lain ditolak. Putuskan Koneksi memakai konfirmasi + cooldown 5 menit dan audit log tanpa kode voucher penuh.
- Gambar QRIS digambar lokal di server; string QRIS tidak dikirim ke API QR pihak ketiga.
- Token bot yang pernah ditempel di chat/forum harus dianggap bocor: rotasi lewat @BotFather (`/revoke`), lalu Sambungkan ulang dengan token baru.

## Aplikasi Android Forwarder

- Dua kolom kunci terpisah (Token Webhook QRIS vs API Key Admin), dikirim lewat header/body, tidak lewat URL. Kredensial disimpan di `EncryptedSharedPreferences` (kunci di Android Keystore) dengan `allowBackup="false"`.
- `http://` hanya diizinkan ke IP privat/localhost; ke host publik ditolak agar token tidak terkirim tanpa enkripsi. Login GoBiz hanya membuka host GoBiz resmi (allowlist), email prefill opsional, password tidak disimpan, OTP tidak dibaca.
- Payload tes/simulasi ditolak server berdasarkan penanda (`test: true`/pengirim simulator), bukan nominal — kecuali nominal tes koneksi 12345 yang memang jalur uji. Notifikasi simulasi di HP tidak pernah diteruskan ke server.
- Refresh token GoPay diurus server (heartbeat + refresh aktif); aplikasi tidak lagi menjalankan refresh pasif/alarm di HP. Login GoBiz di aplikasi hanya untuk menghubungkan pertama kali atau darurat.

## Perlindungan Berkas & Data

- Folder `data/` dan `logs/` dilindungi `.htaccess` (`Deny from all`) untuk Apache; berkas data/log/transaksi sendiri berekstensi `.php` dengan baris pelindung 403 di awal, sehingga tetap tertutup di server yang mengabaikan `.htaccess` (mis. nginx) selama PHP dieksekusi. **Tetap verifikasi di instalasi Anda**: buka `data/database.php`, `data/rate_limit.json`, dan `.env.php` lewat browser — semuanya harus 403/tidak terbaca. Di nginx tambahkan aturan deny untuk folder `data/`, `logs/`, dan berkas `.env.php` bila perlu.
- Folder `voucher/` menyimpan berkas transaksi; pembersih berkala menghapus transaksi pending yang melewati TTL pesanan 15 menit (`MIKHPAY_ORDER_TTL`, satu aturan untuk alokasi kode unik, settlement, tampilan/chat, countdown, dan cron; lewat `process/cron_qris.php`). Pesanan kandidat pembayaran ambigu yang ditahan untuk review admin tidak ikut terhapus sampai admin menyelesaikannya dan berkas transaksi usang mengikuti retensi log yang diatur admin (probabilistik saat portal dimuat). Transaksi yang sudah lunas tetapi vouchernya belum terbuat tidak ikut terhapus.
- Template voucher dirender mesin allowlist placeholder (`include/voucher_template.php`) — tidak ada `eval()`/kode PHP dari template lagi.

## Mitigasi Serangan

- **CSRF**: aksi POST admin/portal (termasuk tampil/salin/generate token dan sambung/putuskan bot) wajib token CSRF sesi.
- **Rate limiting**: checkout portal dibatasi cooldown per sesi + batas global pesanan per harga; form kontak, API, dan webhook Telegram juga dibatasi frekuensinya.
- **Validasi sesi router**: parameter `?session=` hanya diproses bila nama sesi terdaftar di konfigurasi, untuk mencegah LFI/manipulasi parameter. Nilai `?session=` mentah tidak dipantulkan ke halaman (anti-XSS).
- **Header keamanan** pada portal: `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `X-XSS-Protection: 1; mode=block`.
- **Order ID tidak mudah ditebak**: memakai suffix acak `random_bytes`, dan nominal unik dialokasikan di bawah kunci settlement agar tidak dobel.

---

## Rekomendasi Produksi

1. **HTTPS wajib** untuk portal, admin, webhook QRIS, dan webhook Telegram (Telegram memang hanya mengirim webhook ke HTTPS bersertifikat valid). Di belakang tunnel/reverse proxy, pastikan alamat publik HTTPS yang benar yang terdaftar sebagai webhook.
2. **Batasi API MikroTik**: jangan buka port API (`8728`/`8729`) ke seluruh internet; batasi **Available From** hanya untuk IP server MikhPay, dan pakai user API khusus dengan izin seminimal mungkin.
3. **Ganti semua bawaan**: password admin, `MIKHMON_API_KEY`, token QRIS, dan `ENCRYPTION_KEY` — jangan memakai nilai contoh dari template/repo.
4. **Jadwalkan cron** sesuai README (`gopay_sync.php` tiap 1 menit, `cron_retry.php` tiap 5 menit, `cron_qris.php` berkala) lewat cron server/CLI; bila memakai Web Cron, kirim API key lewat header, bukan URL.
5. **Backup** `.env.php` dan folder `data/` secara aman (terenkripsi, akses terbatas) — keduanya berisi kredensial yang setara kunci server.
6. **Perbarui berkala** (`git pull`) dan baca changelog; sesudah update, verifikasi ulang 403 berkas rahasia dan status token di menu Aplikasi Android/Telegram.
