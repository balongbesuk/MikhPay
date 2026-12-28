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
2. Bot membalas daftar paket berbayar dari MikroTik beserta harga.
3. Pelanggan membalas nomor paket (atau nama paket). Bot membuat
   pesanan dan mengirim **gambar QRIS langsung di chat** dengan
   nominal persis (harga paket + kode unik 1–99, sama seperti portal
   web dan bot Telegram). Pesanan berlaku 15 menit.
4. Pelanggan membayar QRIS. Pembayaran terverifikasi oleh jalur yang
   sudah ada (aplikasi forwarder Android / sinkronisasi GoPay) —
   tidak ada jalur verifikasi baru. Pembayaran ambigu tetap ditahan
   di panel **Pembayaran Ambigu** untuk review admin.
5. Voucher dibuat di MikroTik dan kodenya dikirim otomatis ke chat
   WhatsApp pelanggan.

Perintah pelanggan: `menu` (daftar paket), nomor/nama paket (pesan),
`status` (cek pesanan / kirim ulang kode), `batal` (batalkan pesanan
pending). Satu pesanan pending per nomor; pesanan hanya dibuat untuk
nomor pengirim itu sendiri.

## Cara mengaktifkan

1. Siapkan **nomor WhatsApp khusus bot**. Isi profilnya lengkap
   (nama usaha, foto, keterangan) dan panaskan beberapa hari.
2. Di panel admin buka **Pembayaran > Aplikasi WhatsApp**, baca
   peringatan rawan banned, centang persetujuan, lalu tekan
   **Aktifkan**. Token jembatan tampil **sekali** — salin sekarang.
   Hanya hash token yang disimpan server.
3. Di server yang sama, jalankan program jembatan (butuh Node.js 18+):

   ```bash
   cd whatsapp-bridge
   npm install
   MIKHPAY_URL=https://domainanda.com \
   MIKHPAY_BRIDGE_TOKEN=<token dari langkah 2> \
   npm start
   ```

   Jalankan sebagai layanan tetap (mis. PM2/systemd) agar bot hidup
   terus. Sesi WhatsApp tersimpan di folder `whatsapp-bridge/auth-state/`
   — folder ini berisi kredensial sesi nomor bot: **jangan** di-commit,
   jangan dibagikan, dan pastikan tidak bisa diakses dari web.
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

- Bot **hanya membalas chat masuk**, tidak pernah broadcast/kirim
  massal. Pesan grup, status, dan pesan dari diri sendiri diabaikan.
- Jeda balasan acak 2–6 detik dan variasi kalimat pembuka.
- Batas laju 20 pesan per nomor per 10 menit (di jembatan dan server).
- HP nomor bot sebaiknya tetap online dan sesekali dibuka.

Itu mengurangi risiko, bukan menghilangkannya. Bila sesi keluar
(`loggedOut`, mis. nomor dibanned), jembatan otomatis membersihkan
folder `auth-state/` dan memulai sesi pairing baru — QR/kode pairing
tampil lagi di menu admin; pairing ulang dengan nomor khusus bot yang
lain bila nomor lama dibanned. Pertimbangkan jalur resmi WhatsApp
Business Platform dari Meta bila nomornya tidak boleh berisiko sama
sekali.
