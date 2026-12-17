# Bot Telegram Pemesanan Voucher (Opsional)

Pelanggan bisa membeli voucher hotspot langsung dari Telegram:

1. Pelanggan membuka bot Anda, menekan **Mulai** / mengetik `/start`.
2. Bot menampilkan daftar paket berbayar dari MikroTik sebagai tombol.
3. Pelanggan memilih paket, bot membuat pesanan dan mengirim nominal
   persis (harga paket + kode unik, sama seperti portal web) plus tombol
   **Tampilkan QRIS** yang membuka halaman pembayaran portal.
4. Pelanggan membayar QRIS. Pembayaran terverifikasi oleh jalur yang
   sudah ada (aplikasi forwarder Android / sinkronisasi GoPay) — tidak
   ada jalur verifikasi baru.
5. Voucher dibuat di MikroTik dan kodenya dikirim otomatis ke chat
   pelanggan, tersimpan di riwayat chat sehingga tidak hilang.

Perintah pelanggan: `/start` (pilih paket), `/status` (cek pesanan /
kirim ulang kode), `/batal` (batalkan pesanan pending), `/bantuan`.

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
   dan `/setuserpic`, dan daftar perintah lewat `/setcommands`:

   ```
   start - Pilih paket voucher
   status - Cek pesanan / kirim ulang kode
   batal - Batalkan pesanan pending
   bantuan - Cara membeli
   ```

## Langkah 2 — Isi konfigurasi server

Di berkas `.env.php` instalasi Anda, tambahkan (lihat juga
`.env.php.example`):

```ini
TELEGRAM_BOT_TOKEN="TOKEN_DARI_BOTFATHER"
TELEGRAM_WEBHOOK_SECRET="STRING_ACAK_PANJANG_BUATAN_ANDA"
# Opsional:
# TELEGRAM_ROUTER_SESSION=""        # kosong = sesi router pertama
# MIKHPAY_PUBLIC_URL="https://contoh.com"  # kosong = host webhook
```

`TELEGRAM_WEBHOOK_SECRET` adalah string acak panjang yang Anda buat
sendiri (mis. hasil `openssl rand -hex 32`). Telegram mengirimkannya
kembali di setiap webhook; server menolak request yang secret-nya
tidak cocok, jadi hanya Telegram yang bisa memicu bot.

Catatan: token bot pemesanan dibaca dari `.env.php` (bukan panel
admin) supaya webhook dan pengiriman voucher selalu memakai bot yang
sama. Bila Anda juga memakai notifikasi Telegram admin, pakai token
bot yang sama di kedua tempat agar tidak bingung.

## Langkah 3 — Pasang webhook

Jalankan sekali dari komputer/server Anda (ganti domain, token, dan
secret dengan milik Anda — jangan bagikan perintah berisi token ini):

```bash
curl "https://api.telegram.org/bot<TOKEN>/setWebhook" \
  -d "url=https://contoh.com/telegram_webhook.php" \
  -d "secret_token=<TELEGRAM_WEBHOOK_SECRET>" \
  -d "allowed_updates=[\"message\",\"callback_query\"]"
```

Jawaban sukses: `{"ok":true,...}`. Cek statusnya kapan pun dengan
`getWebhookInfo` pada pola URL yang sama.

## Langkah 4 — Uji

1. Buka bot Anda di Telegram, ketik `/start` — daftar paket harus muncul.
2. Pilih paket termurah, pastikan nominal = harga + kode unik 1–99 dan
   tombol **Tampilkan QRIS** membuka halaman pembayaran portal.
3. Bayar nominal persisnya; setelah notifikasi pembayaran terverifikasi,
   kode voucher harus tiba di chat.
4. Ketik `/status` — kode yang sama dikirim ulang. Buat pesanan baru
   lalu `/batal` untuk memastikan pembatalan bekerja.

## Mematikan / mencabut

- Kosongkan `TELEGRAM_BOT_TOKEN` atau `TELEGRAM_WEBHOOK_SECRET` di
  `.env.php` — endpoint langsung menjawab 503 dan bot berhenti
  memproses pesanan (pesanan pending yang sudah ada tetap bisa lunas
  lewat jalur biasa, tapi kode tidak dikirim ke chat).
- Hapus webhook: panggil `deleteWebhook` pada pola URL di atas.
- Token bocor: `/revoke` di BotFather, lalu ulangi Langkah 2–3 dengan
  token baru.

## Keamanan ringkas

- Webhook terkunci secret (perbandingan waktu-konstan); update ganda
  dari retry Telegram tidak diproses dua kali; batas 20 pesan per chat
  per 10 menit.
- Harga selalu dibaca ulang dari router saat pesanan dibuat; tombol
  paket lama tidak bisa mengubah harga.
- Tautan pembayaran berisi token klaim sekali pakai: setelah dibuka,
  pesanan terikat ke browser pembuka dan tautan mati.
- Kode voucher hanya dikirim ke chat pribadi pembeli yang membuat
  pesanan, dan hanya sekali (kirim ulang hanya lewat `/status` dari
  chat yang sama).
