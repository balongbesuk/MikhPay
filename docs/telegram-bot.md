# Bot Telegram Pemesanan Voucher (Opsional)

Pelanggan bisa membeli voucher hotspot langsung dari Telegram:

1. Pelanggan membuka bot Anda, menekan **Mulai** / mengetik `/start`.
2. Bot menampilkan daftar paket berbayar dari MikroTik sebagai tombol.
3. Pelanggan memilih paket, bot membuat pesanan dan mengirim **gambar
   QRIS langsung di chat** (digambar lokal di server Anda, string QRIS
   tidak dikirim ke layanan gambar pihak ketiga) dengan caption nominal
   persis (harga paket + kode unik, sama seperti portal web), jam batas
   bayar tertulis, plus tombol **Cek Status**, **Batal**, dan
   **Tampilkan QRIS** ke halaman pembayaran portal sebagai cadangan.
4. Pelanggan membayar QRIS. Pembayaran terverifikasi oleh jalur yang
   sudah ada (aplikasi forwarder Android / sinkronisasi GoPay) — tidak
   ada jalur verifikasi baru.
5. Voucher dibuat di MikroTik dan kodenya dikirim otomatis ke chat
   pelanggan, tersimpan di riwayat chat sehingga tidak hilang.

Perintah pelanggan: `/start` atau `/paket` (pilih paket), `/status`
(cek pesanan / kirim ulang kode), `/kirim_ulang` (kirim ulang kode
voucher lunas terakhir, jeda minimum 60 detik per chat), `/voucher`
(**Voucher Saya**: voucher
lunas dan pesanan menunggu bayar yang masih aktif milik chat itu —
paket, kode, tanggal, status terhubung; pesanan dibatalkan/kedaluwarsa
tidak ditampilkan —
plus satu tombol **Beli Lagi** untuk paket voucher lunas terbaru
(tanpa kode voucher, karena pesanan baru bukan perpanjangan) dan
**Putuskan Koneksi** hanya untuk voucher yang sedang terhubung,
berlabel paket + kode voucher; bila ada pesanan menunggu bayar tombolnya
**Cek Status**/**Batal**, bila voucher sedang dibuat **Cek Status**),
`/batal` (batalkan pesanan pending), `/admin` (**Hubungi Admin**),
`/bantuan` (daftar perintah bertombol **Paket**/**Voucher Saya**/
**Cek Status**), `/ya` dan `/stop` (pengingat, lihat di bawah).
Chat sembarang yang bukan perintah dibalas daftar perintah bertombol
cepat, dan kata polos *menu*, *status*, *batal*, *voucher saya*,
*bantuan*, *hubungi admin*, *kirim ulang*, *YA*, *STOP* dikenali sama
seperti perintah garis miring. Perintah ini terpasang otomatis sebagai shortcut chat
(daftar perintah + tombol menu bot) saat Anda menekan **Sambungkan**,
dan bot juga menampilkan keyboard shortcut persisten (Paket, Voucher Saya,
Status, Batal, Bantuan, dan Hubungi Admin bila kontak admin diatur) di bawah kolom ketik pelanggan. Bila pesanan
sebelumnya belum dibayar lalu pelanggan menekan paket lain, bot
mengingatkan pesanan yang masih aktif (paket, nominal, Order ID)
dengan tombol Bayar/Cek Status/Batalkan — pesanan baru tidak dibuat
sebelum pesanan aktif dibayar atau dibatalkan.

**Putuskan Koneksi** hanya muncul untuk voucher yang sedang terhubung
(bot mengecek sesi aktif hotspot dulu; bila tidak ada yang terhubung,
tombolnya tidak ditampilkan). Fitur ini membantu pelanggan yang gagal
masuk karena MAC acak/ganti perangkat (sesi lama menahan batas
perangkat): bot meminta konfirmasi, lalu menghapus sesi aktif hotspot + cookie login voucher itu
di MikroTik (`/ip/hotspot/active/remove`, `/ip/hotspot/cookie/remove`)
agar bisa login lagi dengan kode yang sama. Hanya voucher yang dibeli
lewat bot oleh chat itu sendiri yang bisa diputuskan — tombol voucher
orang lain tidak bekerja di chat lain — dengan cooldown 5 menit per
voucher dan audit log tanpa kode voucher penuh. Voucher yang dibeli di
luar bot (portal/kasir) tidak muncul di Voucher Saya; pelanggan seperti
itu tetap hubungi admin. Bot yang sudah terhubung perlu menekan
**Sambungkan** sekali lagi di menu Aplikasi Telegram agar shortcut
`/voucher` terpasang.

**Hubungi Admin** memakai nomor **WhatsApp Support** yang sudah Anda
atur untuk portal pelanggan (pengaturan yang sama, tidak ada nomor yang
tertanam di kode): tombolnya tampil di keyboard shortcut, di `/bantuan`,
dan lewat perintah `/admin`, mengarah ke `https://wa.me/<nomor Anda>`.
Bila nomor itu belum diisi, tombolnya tidak tampil dan `/admin`
menjawab bahwa kontak admin belum diatur.

**Buat voucher tanpa bayar (khusus admin)**: isi **ID Admin Telegram**
di menu **Pembayaran > Aplikasi Telegram** (pisahkan koma bila lebih
dari satu; lihat ID Anda lewat @userinfobot). Chat ID notifikasi admin
otomatis ikut terdeteksi. Admin yang terdeteksi bisa ketik
`/buatvoucher` (atau `/admin`) di bot, pilih paket, konfirmasi, dan
voucher langsung dibuat di router tanpa bayar dan tanpa login web.
Non-admin ditolak, dan setiap pembuatan tercatat di log audit.

**Putuskan koneksi voucher siapa saja (khusus admin)**: admin yang
terdeteksi bisa ketik `/putuskan` di bot untuk melihat **daftar
voucher yang sedang online** (dari sesi aktif hotspot MikroTik,
dikelompokkan per voucher beserta jumlah sesi/uptime/alamatnya, maks
20 tombol) lalu menekan tombol voucher yang mau diputuskan; atau
ketik `/putuskan <kode voucher>` langsung (kode persis seperti
aslinya, termasuk huruf besar/kecilnya) — misalnya
pelanggan gagal masuk karena MAC acak/ganti perangkat, atau voucher
dipakai perangkat yang tidak semestinya. Bot menampilkan kode +
status terhubungnya (jumlah sesi aktif) lalu meminta konfirmasi;
sesudah **Ya, Putuskan**, sesi aktif hotspot + cookie login voucher
itu dihapus di MikroTik (sama seperti Putuskan Koneksi di Voucher
Saya, tapi untuk voucher siapa saja, termasuk yang dibeli di luar
bot). Voucher tidak dihapus/dinonaktifkan — pemiliknya bisa login
lagi dengan kode yang sama. Admin dicek ulang saat konfirmasi,
non-admin ditolak, ada cooldown 1 menit per voucher, dan hasilnya
tercatat di log audit dengan kode tersamar. Bot yang sudah terhubung
perlu menekan **Sambungkan** sekali lagi di menu Aplikasi Telegram
agar shortcut `/putuskan` terpasang (mengetik perintahnya langsung
tetap bekerja tanpa Sambungkan ulang).

**Pengingat voucher mau habis (opt-in)**: sesudah membeli, pesan voucher
bertombol **Ingatkan Saya** (balas *YA* juga bisa) di samping **Beli
Lagi** dan **Voucher Saya** — hanya yang mengaktifkannya yang
dikabari sekali per voucher sebelum masa aktifnya habis (paket jam-an
30 menit sebelumnya, paket 1–2 hari 3 jam, paket mingguan 1 hari,
paket bulanan 3 hari), lengkap tombol **Beli Lagi** untuk paket yang
sama dan **STOP** untuk berhenti (balas *STOP* juga bisa; balasan
*STOP* bertombol **Ingatkan Lagi**). Voucher yang sudah terkirim
sebelum pengingat opt-in ini ada tetap diingatkan sekali seperti
sebelumnya, kecuali pelanggannya sudah membalas *STOP*. Waktu habis dibaca dari
komentar user hotspot MikroTik (diisi saat login pertama), jadi voucher
yang belum pernah dipakai tidak diingatkan dan pengingatnya tidak
mendahului masa aktif sebenarnya. Pengingat berjalan lewat cron
`process/cron_retry.php` yang sudah ada; jadwalkan cron itu berkala
(mis. tiap 5–15 menit) agar pengingat tepat waktu.

Begitu bot terhubung, halaman website/portal pelanggan otomatis
menampilkan tautan **Pesan lewat Bot Telegram** (menu navigasi, tombol
di bagian atas halaman, dan navigasi bawah di HP) yang mengarah ke
bot Anda — pelanggan tidak perlu tahu username-nya. Bila bot belum
disambungkan atau diputuskan, tautan itu tidak tampil.

Bila pembayaran QRIS otomatis sedang tidak bisa diverifikasi (mis.
token GoPay kedaluwarsa), bot menolak pesanan baru — sama seperti
portal web — supaya pelanggan tidak membayar pesanan yang tidak akan
terdeteksi. Pelanggan yang sempat ditolak itu dicatat dan, begitu
pembayaran aktif lagi, dikabari otomatis di chat yang sama lengkap
tombol paket (sekali saja, hanya yang sempat ditolak dalam 24 jam
terakhir — bukan siaran ke semua pengguna bot).

Fitur ini **default mati**. Tidak ada domain, username bot, atau token
yang tertanam di kode — setiap instalasi memakai bot dan servernya
sendiri. Bot hanya melayani chat pribadi (bukan grup), satu pesanan
pending per pelanggan, dan berbagi batas pesanan + alokasi kode unik
yang sama dengan portal web.

## Syarat

- MikhPay sudah berjalan dengan QRIS Mandiri aktif dan verifikasi
  pembayaran bekerja (forwarder Android dan/atau sinkronisasi GoPay).
  Bot hanya membuat pesanan; tanpa verifikasi pembayaran yang bekerja,
  voucher tidak akan terbit otomatis.
- Server bisa diakses publik lewat HTTPS (webhook Telegram wajib HTTPS).

## Langkah 1 — Buat bot di BotFather

1. Di Telegram, buka [@BotFather](https://t.me/BotFather), kirim
   `/newbot`, ikuti petunjuknya (nama tampilan + username bot Anda).
2. BotFather memberi **token bot**. Simpan baik-baik: siapa pun yang
   memegang token bisa mengendalikan bot. Jangan tempel token di chat,
   issue, atau commit. Bila terlanjur tersebar, kirim `/revoke` ke
   BotFather untuk menggantinya.
3. Opsional: atur deskripsi/foto profil bot lewat `/setdescription`
   dan `/setuserpic`. Daftar perintah shortcut tidak perlu diatur
   manual — terpasang otomatis saat Sambungkan (langkah 2).

## Langkah 2 — Sambungkan dari aplikasi (cara utama)

1. Login panel admin, buka menu **Pembayaran > Aplikasi Telegram**.
2. Tempel token bot dari BotFather ke kolom **Token Bot**.
3. Tekan **Sambungkan**. Server memvalidasi token ke Telegram, membuat
   webhook secret acak, menyimpan token+secret di pengaturan aplikasi,
   dan memasang webhook sendiri — Anda tidak perlu mengedit berkas
   atau menjalankan perintah apa pun.
4. Status berubah menjadi **Terhubung — @usernamebot**. Tombol
   **Tes Koneksi** memeriksa token + webhook kapan pun; **Putuskan**
   mematikan pemesanan via bot (token tetap tersimpan untuk notifikasi
   admin, dan Sambungkan mengaktifkan lagi tanpa tempel ulang).

Token yang sama juga dipakai notifikasi Telegram admin — isi Chat ID
di **Pengaturan > Telegram & Retensi** bila ingin notifikasi penjualan.
Token tidak pernah ditampilkan kembali di halaman admin.

Kolom **Alamat Webhook** terisi otomatis dari alamat panel, termasuk
bila instalasi berada di belakang tunnel/reverse proxy HTTPS (mis.
Cloudflare Tunnel) yang membuat server lokal hanya melihat HTTP.
Webhook Telegram wajib HTTPS; bila alamat otomatisnya belum benar —
misalnya panel dibuka lewat alamat IP lokal — ganti kolom itu dengan
alamat HTTPS publik instalasi Anda (mis.
`https://domain-anda.com/telegram_webhook.php`) sebelum menekan
Sambungkan. Alamatnya tersimpan di pengaturan aplikasi, jadi tidak
perlu mengedit berkas. `MIKHPAY_PUBLIC_URL` di `.env.php` tetap
dihormati bila sudah diisi.

### Alternatif lama: konfigurasi .env.php manual

Instalasi yang sudah terlanjur memakai cara manual tetap bekerja:
isi `TELEGRAM_BOT_TOKEN` + `TELEGRAM_WEBHOOK_SECRET` di `.env.php`
lalu pasang webhook sekali dengan curl `setWebhook` (lihat
`.env.php.example`). Pengaturan dari menu aplikasi lebih diutamakan
bila keduanya ada, dan tombol **Putuskan** di menu mematikan bot
walau `.env.php` masih terisi.

## Langkah 3 — Uji

1. Buka bot Anda di Telegram, ketik `/start` — daftar paket harus muncul.
2. Pilih paket termurah, pastikan gambar QRIS tampil di chat, nominal
   caption = harga + kode unik 1–99, dan tombol **Tampilkan QRIS**
   membuka halaman pembayaran portal.
3. Bayar nominal persisnya; setelah notifikasi pembayaran terverifikasi,
   kode voucher harus tiba di chat.
4. Ketik `/status` — kode yang sama dikirim ulang (kirim ulang
   berikutnya menunggu jeda 60 detik). Tekan **Ingatkan Saya** pada
   pesan voucher untuk mengaktifkan pengingat, lalu **STOP** untuk
   mematikannya. Buat pesanan baru lalu `/batal` untuk memastikan
   pembatalan bekerja.

## Mematikan / mencabut

- Tekan **Putuskan** di menu **Aplikasi Telegram** — webhook dihapus
  dan endpoint langsung menjawab 503 (pesanan pending yang sudah ada
  tetap bisa lunas lewat jalur biasa, tapi kode tidak dikirim ke chat).
- Token bocor: `/revoke` di BotFather, lalu tempel token baru di menu
  **Aplikasi Telegram** dan tekan **Sambungkan**.

## Keamanan ringkas

- Webhook terkunci secret (perbandingan waktu-konstan); update ganda
  dari retry Telegram tidak diproses dua kali; batas 20 pesan per chat
  per 10 menit.
- Harga selalu dibaca ulang dari router saat pesanan dibuat; tombol
  paket lama tidak bisa mengubah harga.
- Tautan pembayaran berisi token klaim sekali pakai: setelah dibuka,
  pesanan terikat ke browser pembuka dan tautan mati.
- Kode voucher hanya dikirim ke chat pribadi pembeli yang membuat
  pesanan, dan hanya sekali (kirim ulang hanya lewat `/status` atau
  *kirim ulang* dari chat yang sama, jeda minimum 60 detik).
- Pembayaran yang nominalnya cocok ke lebih dari satu pesanan ditahan
  untuk review admin; pelanggan Telegram yang pesanannya menjadi
  kandidat dikabari sekali ("pembayaran sedang dicek admin", tombol
  **Hubungi Admin**) agar tidak mengira pembayarannya hilang.
- Fitur admin (`/buatvoucher`, `/putuskan`) hanya untuk ID
  Telegram yang terdaftar sebagai admin, dicek ulang saat konfirmasi;
  percobaan non-admin ditolak dan tercatat di log audit.
