# Chat Beli Voucher di Web (`chat.php`)

Chat beli voucher tanpa login untuk pengunjung captive portal dan portal
pelanggan. Paket, harga, judul, warna, dan nomor WhatsApp support
mengikuti pengaturan portal; tidak ada setup tambahan.

## Alur pelanggan

1. Pilih paket dari tombol, ketik nomor pilihan (1, 2, …), nama paket
   persis, atau `beli <paket>`. Mengetik potongan nama paket meminta
   konfirmasi tombol dulu agar tidak salah pesan.
2. Bayar QRIS nominal unik sebelum hitung mundur 15 menit habis
   (masa aktif paket tampil di gelembung pesanan). Satu pesanan pending
   per pembeli: memilih paket lain saat pesanan lama aktif menampilkan
   peringatan pesanan sebelumnya bertombol **Cek Status**/**Batal**.
3. Kode voucher muncul otomatis di chat yang sama, lengkap tombol
   **Salin**, **Hubungkan sekarang** (bila domain login hotspot
   terdeteksi), **Beli lagi**, dan **Voucher Saya**.

## Perintah ketik

`paket`, `voucher saya`, `status`, `kirim ulang`, `batal`, `harga`,
`cara login`, `hubungi admin`, `bantuan`. Chat acak dibalas daftar
perintah bertombol **Paket**/**Voucher Saya**/**Cek Status**/**Bantuan**.

Chat web tidak bisa mengirim notifikasi push, jadi `YA`/`STOP`
pengingat tidak berlaku di sini; pesan voucher menawarkan pengingat
lewat bot WhatsApp/Telegram bila botnya aktif di instalasi ini.

## Pemulihan pesanan

Kepemilikan pesanan hanya sesi browser pembeli atau token klaim
128-bit (hanya hash-nya disimpan server). Browser menyimpan beberapa
klaim di `localStorage` (maksimal 10, pemulihan lunas 30 hari) dan
mengirim token lewat POST, tidak lewat URL. Membuka chat lagi —
termasuk dari tombol paket portal (`?paket=`) — menampilkan pemulihan
voucher/pesanan berjalan lebih dulu sebelum paket terpilih. Voucher
lunas dari chat juga tercatat di riwayat lokal portal
(**Voucher Terakhir Anda**).

Keadaan khusus yang ditampilkan apa adanya:

- **Pembayaran sedang dicek admin** — nominal cocok ke lebih dari satu
  pesanan dan ditahan untuk review admin di **Pembayaran > Pending
  Queue**. Pelanggan diminta tidak bayar lagi dan tidak membuat pesanan
  baru; pesanan kandidat tidak bisa dibatalkan dari chat.
- **Pembayaran diterima, voucher sedang dibuat** — bertombol
  **Cek lagi**/**Hubungi Admin**, dengan pesan eskalasi bila lewat
  3 menit.
- **Pembayaran QRIS pemeliharaan** — sesi yang ditolak dicatat dan
  dikabari "QRIS sudah bisa lagi" saat chat dibuka lagi sesudah aktif.

Polling status berhenti saat panel chat portal tertutup atau tab
tersembunyi, dan langsung mengecek lagi saat dibuka.

## Indikator mengetik

Saat bot menyiapkan balasan, tampil gelembung tiga titik beranimasi
seperti bot WhatsApp/Telegram. Balasan lokal (perintah ketik bebas,
chip FAQ, tombol Paket/Bantuan) tampil sesudah jeda singkat
±0,65–0,95 detik; pilih paket, cek status manual, batal, dan
Voucher Saya menampilkan indikator selama request berjalan, ditahan
minimal 0,6 detik bila respons terlalu cepat agar tidak berkedip.
Perintah ketik yang langsung memicu request tidak ditunda dobel, dan
polling pembayaran otomatis tidak memakai indikator agar QRIS dan
voucher lunas tidak tertahan. Indikatornya tunggal (tidak menumpuk),
hilang saat balasan tampil atau request error, diam dan lebih singkat
bila perangkat memakai `prefers-reduced-motion`, dan diumumkan sopan
ke pembaca layar.

## Scroll balasan dan chip FAQ

Sesudah balasan bot tampil, chat digeser ke **awal** balasan terbaru
(gelembung beserta tombol-tombolnya adalah satu balasan), bukan ke
akhir pesan, jadi balasan panjang terbaca dari awal dan tombol di
bawahnya tinggal scroll. Balasan pendek yang awalnya sudah terlihat
tidak menggeser layar; pesan pelanggan dan indikator mengetik tetap
scroll ke bawah seperti biasa.

Chip FAQ di atas kolom ketik (Harga paket, Cara login, Voucher
hilang, Hubungi admin) bisa digeser menyamping di semua perangkat:
swipe di HP, roda mouse atau seret dengan mouse/pena di PC — berguna
di panel melayang yang sempit, tempat chip terakhir terpotong.
Scrollbar tipis di bawah chip menandakan masih ada chip lain.
