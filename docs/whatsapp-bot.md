# Bot WhatsApp Pemesanan Voucher (Opsional, Default Mati)

> ## ⚠️ PERINGATAN RAWAN BANNED — BACA DULU
>
> Fitur ini memakai **jalur tidak resmi**: program jembatan
> (`whatsapp-bridge/`, library [Baileys](https://github.com/WhiskeySockets/Baileys))
> yang meniru WhatsApp Web, **bukan** API resmi WhatsApp/Meta.
>
> - Nomor WhatsApp yang dipakai **bisa dibanned permanen oleh
>   WhatsApp** kapan saja, tanpa pemberitahuan, dan biasanya tidak
>   bisa dipulihkan.
> - Gunakan **nomor khusus bot**, jangan nomor utama/pribadi/usaha
>   yang penting. Nomor baru yang langsung aktif juga lebih rawan;
>   panaskan dulu beberapa hari dengan pemakaian normal.
> - **Risiko banned sepenuhnya ditanggung pengguna.** MikhPay dan
>   pembuatnya tidak bertanggung jawab atas nomor yang dibanned,
>   kehilangan chat, atau kerugian lain akibat fitur ini.
> - Fitur ini **nonaktif secara bawaan** dan hanya bisa diaktifkan
>   sesudah admin mencentang persetujuan peringatan ini di menu
>   **Pembayaran > Aplikasi WhatsApp**.

Pelanggan bisa membeli voucher hotspot langsung dari WhatsApp:

1. Pelanggan chat ke nomor bot, misalnya ketik `menu`.
2. Bot membalas daftar paket berbayar dari MikroTik beserta harga,
   lengkap dengan **tombol pilihan per paket** (list pilihan bila
   paket lebih dari 10). Daftar teks bernomor tetap ada.
3. Pelanggan mengetuk tombol paket (atau membalas nomor/nama paket).
   Bot membuat pesanan dan mengirim **satu pesan berisi gambar QRIS**
   (sebagai header pesan) dengan nominal persis (harga paket + kode
   unik 1–99, sama seperti portal web dan bot Telegram; nominal
   terisi otomatis saat dipindai), teks pesanan lengkap, **batas
   bayar tertulis** (jam batasnya), dan tombol **Cek Status** dan
   **Batal** di bawahnya. Pesanan berlaku 15 menit. Bila pesan
   ber-header gambar ditolak WhatsApp, bot otomatis mengirim gambar
   QRIS dan tombolnya sebagai dua pesan terpisah.
4. Pelanggan membayar QRIS. Pembayaran terverifikasi oleh jalur yang
   sudah ada (aplikasi forwarder Android / sinkronisasi GoPay) —
   tidak ada jalur verifikasi baru. Pembayaran ambigu tetap ditahan
   di panel **Pembayaran Ambigu** untuk review admin; pelanggan
   WhatsApp yang pesanannya menjadi kandidat dikabari sekali bahwa
   pembayarannya sedang dicek admin (tombol **Hubungi Admin**),
   kandidat kanal lain tidak dikabari lewat WhatsApp.
5. Voucher dibuat di MikroTik dan kodenya dikirim otomatis ke chat
   WhatsApp pelanggan sebagai teks biasa bertombol kontekstual
   **Ingatkan Saya** dan **Menu** (mengaktifkan pengingat voucher
   mau habis tanpa mengetik; balas `YA`/`STOP` tetap bisa; bila
   pengingat sudah aktif tombolnya **STOP** + **Menu**, dan bila
   pelanggan sudah opt-out (`STOP`) cukup **Menu**),
   dan pesan pemesanan pelanggan diberi **reaksi ✅**. Selama bot
   menyiapkan balasan, pelanggan melihat indikator "sedang
   mengetik" dan pesannya ditandai terbaca.

Semua tampilan kaya (tombol, list) degradasi anggun ke
teks biasa bila ditolak WhatsApp — isi pentingnya selalu sama.
Tombol cepat selalu mengikuti isi pesannya: pesanan QRIS dan
peringatan pesanan lama masih aktif bertombol **Cek Status** +
**Batal**; status/notifikasi "pembayaran diterima, voucher sedang
dibuat" bertombol **Cek Status** + **Hubungi Admin**; pengingat
voucher mau habis bertombol **Menu** + **STOP**; `voucher saya`
mengikuti isinya (pending: **Cek Status**/**Batal**; dibayar-dibuat:
**Cek Status**/**Menu**; hanya lunas: **Kirim Ulang**/**Menu**;
kosong: **Menu**); menu paket kosong/router offline bertombol
**Hubungi Admin** + **Bantuan**; pembuatan pesanan gagal bertombol
**Menu** + **Hubungi Admin**; slot tombol kosong pada menu di bawah
10 paket diisi **Voucher Saya**/**Bantuan**. Balasan yang
mengarahkan ke daftar paket memuat tombol cepat **Menu**; mengetik
perintahnya tetap bisa sebagai fallback. Balasan `bantuan`
bertombol **Menu**, **Voucher Saya**, **Cek Status** (tanpa tombol
Bantuan karena sedang di bantuan). Balasan `hubungi admin`
bertombol URL **Chat Admin** satu ketuk bila nomor admin berbeda
dari nomor bot (tautan wa.me tetap di teks), selain itu **Menu** +
**Bantuan**. Pesan batas laju tidak bertombol, dan gangguan tak
terduga dibalas pesan generik bertombol **Hubungi Admin** + **Menu**.

Chat sembarang yang bukan perintah dikenal dibalas daftar perintah
bot dengan tombol cepat **Menu**, **Voucher Saya**, **Cek Status**,
dan **Bantuan** — bukan langsung daftar paket; daftar paket tampil
lewat perintah `menu`/tombol Menu.

Perintah pelanggan: `menu` (daftar paket), nomor/nama paket (pesan),
`voucher saya` (voucher/pesanan yang dibeli nomor itu sendiri),
`status` (cek pesanan / kirim ulang kode), `kirim ulang` (kirim
ulang kode voucher lunas terakhir; balasan `status` lunas juga
bertombol **Kirim Ulang** + **Menu**), `batal` (batalkan pesanan
pending), `hubungi admin` (nomor WhatsApp Support dari pengaturan
portal), `bantuan` (semua perintah). Satu pesanan pending per nomor;
pesanan hanya dibuat untuk nomor pengirim itu sendiri.

## Pengingat voucher mau habis (opt-in)

Sesudah voucher terkirim, bot menawarkan pengingat masa habis
lewat tombol **Ingatkan Saya** di bawah pesan voucher (atau balas
`YA`). Balasan pengingat aktif bertombol **STOP** + **Menu**, dan
balasan `STOP` bertombol **Ingatkan Lagi** + **Menu** bila
pengingat bisa diaktifkan lagi. Hanya pelanggan yang mengaktifkan
yang diingatkan — sekali per
voucher, menjelang habis (waktu habis pasti dibaca dari MikroTik
seperti pengingat bot Telegram; voucher yang belum pernah login
tidak diingatkan). Cron `process/cron_retry.php` (jadwalkan tiap
5 menit, sama dengan pengingat Telegram) tetap penentu waktunya;
pengirimannya dijadwalkan sebagai **pesan terjadwal WhatsApp**
menjelang habis, sehingga tetap terkirim tepat waktu walau server/
jembatan mati saat itu. Bila penjadwalan ditolak WhatsApp, pengingat
dikirim langsung sebagai fallback. Balas `STOP` untuk berhenti —
pengingat yang sudah terjadwal ikut dibatalkan. Tidak ada broadcast
ke nomor yang tidak menyetujui.

## Notifikasi admin bila jembatan terputus

Pada transisi terhubung → terputus (termasuk sesi `loggedOut`,
mungkin dibanned), admin dikabari lewat notifikasi Telegram yang
sudah ada (token + Chat ID notifikasi admin) bahwa pelanggan
sementara tidak bisa pesan via WhatsApp. Cooldown 30 menit agar
koneksi putus-nyambung tidak men-spam admin. Putus biasa ditahan
30 detik dulu: bila pulih sendiri sebelum itu, admin tidak dikabari
sama sekali; kabar putus hanya dikirim bila lewat 30 detik masih
terputus (sesi `loggedOut` dikabari seketika). Begitu jembatan
terkoneksi lagi sesudah putus yang dinotifikasikan itu, admin
dikabari lagi bahwa bot sudah pulih dan tidak perlu pairing ulang.
Pesan pelanggan yang tertunda saat putus tetap dibalas bila umurnya
di bawah 5 menit.
Bila proses jembatan
mati total tanpa sempat melapor, notifikasi tidak terkirim — cek
status di menu **Pembayaran > Aplikasi WhatsApp**.

## Cara mengaktifkan

1. Siapkan **nomor WhatsApp khusus bot**. Isi profilnya lengkap
   (nama usaha, foto, keterangan) dan panaskan beberapa hari.
2. Di panel admin buka **Pembayaran > Aplikasi WhatsApp**, baca
   peringatan rawan banned, centang persetujuan, lalu tekan
   **Aktifkan**. Token jembatan tampil **sekali** — salin sekarang.
   Hanya hash token yang disimpan server.
3. Di server yang sama, jalankan program jembatan (butuh Node.js 20+;
   22.5+ dianjurkan agar sesi memakai SQLite bawaan Node):

   ```bash
   cd whatsapp-bridge
   npm install
   MIKHPAY_URL=https://domainanda.com \
   MIKHPAY_BRIDGE_TOKEN=<token dari langkah 2> \
   npm start
   ```

   Jalankan sebagai layanan tetap (mis. PM2/systemd) agar bot hidup
   terus. Sesi WhatsApp tersimpan sebagai SQLite di
   `whatsapp-bridge/auth-state/auth.db` — folder ini berisi
   kredensial sesi nomor bot: **jangan** di-commit, jangan
   dibagikan, dan pastikan tidak bisa diakses dari web. Instalasi
   lama dengan sesi multi-file (`creds.json` dll.) dimigrasi
   otomatis ke SQLite saat jembatan pertama jalan, tanpa pairing
   ulang; berkas lama dipertahankan sebagai cadangan. Pada Node
   lebih lama dari 22.5 (tanpa `node:sqlite`) jembatan otomatis
   tetap memakai sesi multi-file seperti sebelumnya.
4. Pairing dari HP nomor bot, pilih salah satu:
   - **Scan QR**: QR pairing muncul di menu **Aplikasi WhatsApp**.
     Scan dari HP nomor bot: WhatsApp > Perangkat tertaut >
     Tautkan perangkat.
   - **Kode nomor HP**: isi nomor khusus bot di menu yang sama
     (08xx boleh, dinormalisasi ke 62xx), tekan **Minta Kode**,
     lalu ketik kode 8 digit yang muncul di HP nomor bot:
     WhatsApp > Perangkat tertaut > Tautkan dengan nomor telepon.
     Kode cepat kedaluwarsa; minta ulang bila gagal. Kode hanya
     tampil di halaman admin dan tidak dicatat ke log.
5. Uji dari nomor lain: chat `menu`, beli paket termurah sampai kode
   voucher masuk chat.

Menonaktifkan: tekan **Nonaktifkan** di menu yang sama — endpoint
jembatan langsung menolak semua pesan. Membuat token baru membatalkan
token lama; perbarui konfigurasi jembatan sesudahnya.

## Perilaku anti-banned bawaan

- Bot **hanya membalas chat masuk** dan mengirim pengingat masa
  habis ke pelanggan yang opt-in; tidak pernah broadcast/kirim
  massal. Pesan grup, status, dan pesan dari diri sendiri diabaikan.
- Jeda balasan acak 2–6 detik dan variasi kalimat di semua pesan
  bot (sapaan, menu, caption pembayaran, voucher terkirim,
  status/batal/bantuan, pengingat): varian yang sama tidak dikirim
  berturut-turut ke nomor yang sama, jadi dua menu berurutan tidak
  identik persis. Isi penting (paket, harga, nominal persis, kode,
  Order ID, batas 15 menit) tetap sama jelasnya.
- Batas laju 20 pesan per nomor per 10 menit (di jembatan dan server).
- HP nomor bot sebaiknya tetap online dan sesekali dibuka.

Itu mengurangi risiko, bukan menghilangkannya. Bila sesi keluar
(`loggedOut`, mis. nomor dibanned), jembatan otomatis membersihkan
folder `auth-state/` dan memulai sesi pairing baru — QR/kode pairing
tampil lagi di menu admin; pairing ulang dengan nomor khusus bot yang
lain bila nomor lama dibanned. Pertimbangkan jalur resmi WhatsApp
Business Platform dari Meta bila nomornya tidak boleh berisiko sama
sekali.
