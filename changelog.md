# Changelog

Semua pembaruan penting pada modifikasi MikhPay ini akan dicatat di dokumen ini.

### [MikhPay v3.2.15] - 2026-12-10

### Diubah (Fase 2g — Migrasi Dashboard ke shell baru)
- **Migrasi Dashboard (`dashboard/home.php`, 1.171 baris)**: seluruh blok `<style>` inline (baris 106–662, ~550 baris: `.dash-welcome`, `#r_1`, `.card-hotspot-panel`, `.log-status`, `#trafficMonitor`, `.card-table-modern`, animasi `fadeInUp`, media query 750px/576px) dipindah ke `css/modern-override.css` dengan nama kelas dan nilai yang sama persis; tidak ada lagi blok `<style>` di file ini. Kartu Hotspot Overview, Traffic Monitor, Monthly Sales Performance, dan Hotspot Log memakai `.mp-card`/`.mp-card-header`/`.mp-card-body`. Panggilan API RouterOS (baris 26–90: jam sistem, resource, routerboard, hitung pengguna/aktif) tidak disentuh; grafik Highcharts (traffic + income), jam live banner, dan pemuatan AJAX `#reloadLreport` tidak diubah.
- **Kartu INCOME memakai `.mp-card`**: kotak `#r_4` di `home.php` dan kotak yang sama di `report/livereport.php` (dimuat AJAX ke dalam `#r_4` oleh `index.php`, menggantikan isi `#r_4`) kini memakai `.mp-card` dengan kelas `.box box-bordered` dipertahankan; aturan `#r_4 .box.box-bordered` (radius 20px, padding 28px, shadow, hover) tetap yang mengatur tampilannya. Aturan penetral `#r_4 .box.mp-card` (margin 5px seperti `.box` hulu, bukan 20px bawah `.mp-card`; overflow visible) menjaga tampilan tetap identik. Memindah aturan INCOME ke CSS global justru membantu `livereport.php` — sebelumnya gayanya bergantung pada `<style>` inline `home.php` (alasan gelombang 2e menundanya).
- **Penyesuaian pelingkupan (agar tidak bocor ke halaman lain)**: 8 aturan `#r_3 .card-table-modern` tidak dipindah lagi (sudah ada di CSS dengan nilai identik); aturan generik `.card`/`.card-header`/`.card-body` tidak dipindah global (nilainya berbeda dari `.card` global — margin-bawah 24px, padding header 18px 24px, h3 15px, body 20px 24px) dan selisihnya dipertahankan lewat aturan berlingkup `#reloadHome .mp-card*`; `.row > .col-4/.col-3` dilingkupi `#reloadHome`; `.highcharts-*` dilingkupi `#reloadHome` (tanpa lingkup akan mengubah grafik Traffic Monitor gelombang 2f). Atribut `style="display: contents;"` pada `#r_1` dihapus (sudah terwakili aturan `#r_1` yang dipindah).
- **Dilewati dengan alasan**: tabel log (`.card-table-modern`) tidak diubah ke `.mp-table`/`.mp-table-wrap` — tabel kustom baris-flex dengan thead tersembunyi (pola 2c: tabel kustom dipertahankan); `.mp-table` akan memaksanya `display: block` + `white-space: nowrap` di HP dan mengubah tampilannya. Inline `style="…"` lain tetap (lebar baris metric dari PHP, tinggi dinamis `$logh` pada pembungkus log, `height: 100%` kotak INCOME, tata letak flex baris Today/Bulan Ini, loader grafik income, dan `style="…"` di dalam string JS formatter tooltip Highcharts). Atribut `style` ganda pada pembungkus log (yang kedua `border:none; box-shadow:none` — diabaikan parser HTML karena duplikat) tidak disentuh. Perbedaan kecil yang sudah ada sebelumnya antara baris Today/Bulan Ini di `home.php` (gap 8px, padding 6px, font 14px) dan di `livereport.php` (gap 6px, padding 4px, font 12px) tidak diseragamkan — di luar cakupan migrasi.
- **Belum teruji live**: dasbor harus tampil identik dengan sebelum migrasi (1280px + 390px); angka RouterOS tidak berubah (CPU/pengguna aktif/uptime/pendapatan); kartu INCOME (awal + sesudah muat AJAX `livereport.php`); grafik trafik + grafik income; log hotspot; tidak ada `console error` baru; halaman Billing tidak berubah (banner `.dash-welcome`/`.welcome-badge` di sana punya `<style>` sendiri dan tidak tersentuh migrasi ini).

### [MikhPay v3.2.14] - 2026-12-10

### Diubah (Fase 2f — Migrasi Traffic Monitor ke shell baru)
- **Migrasi Traffic Monitor (`traffic/trafficmonitor.php`)**: kartu memakai `.mp-card` (header `.mp-card-header`, body `.mp-card-body`); satu-satunya `style="…"` halaman — teks petunjuk di bawah pemilih interface — dipindah ke CSS sebagai aturan berlingkup `.mp-traffic .traffic-hint` dengan nilai disalin persis (`font-size: 12px; color: var(--text-muted); margin-top: 6px`). Halaman ini tidak punya blok `<style>` inline dan tidak punya tabel, jadi tidak ada wrapper/tabel yang diganti. Grafik Highcharts (area Tx/Rx, polling 3 detik ke `traffic/traffic.php`, jeda saat tab tidak aktif) dan logika pemilih interface (auto-pilih interface pertama dari `f08deb8a`, pilihan tersimpan di `sessionStorage`, ganti interface memuat ulang halaman) tidak diubah; `traffic/traffic.php` (endpoint data) tidak disentuh.
- **Perbaikan v3.2.13 tidak mengenai halaman ini**: tidak ada tabel ber-id `#dataTable`/`#tFilter` di sini, jadi aturan `min-width` kolom terakhir ≤750px tidak berpengaruh — dan tidak diubah.
- **Dilewati dengan alasan**: warna seri grafik Tx (`#4f46e5`) dan Rx (`#10b981`) serta markup tooltip Highcharts (dibangun di JS dengan `style="…"` dinamis per seri) tetap — itu logika grafik, bukan gaya halaman; `alert("Please use Google Chrome")` saat `Storage` tidak tersedia tetap (diganti `notify()` di Fase 3 bersama `alert()` lain); kelas `dropd pd-5` pada select interface tetap (didefinisikan di luar file ini).
- **Belum teruji live**: grafik Highcharts tampil dan memuat data; pemilih interface auto-pilih interface pertama saat halaman dibuka; ganti interface memuat ulang grafik; tampilan identik 1280px + 390px; tidak ada `console error` baru.

### [MikhPay v3.2.13] - 2026-12-10

### Diperbaiki (Kolom terakhir tabel tidak lagi menumpuk vertikal di HP)
- **Cacat (laporan pemilik 2026-12-10 15:01–15:02 WIB, 3 screenshot HP ~390px)**: kolom TERAKHIR tabel gelombang 2e terjepit sekitar 1 karakter lebar sehingga teks menumpuk vertikal satu huruf per baris — Hotspot Log kolom MESSAGES (header "MESSAGES" dan isi pesan), User Log kolom VALIDITY (header + nilai "1d"/"4h"), Report kolom PRICE (header + nilai "5000"/"2000") dan header TOTAL ("RP 14.000"). Tabelnya bisa digulir horizontal, tapi kolom terakhir tetap tidak terbaca.
- **Akar penyebab**: aturan wrap kolom terakhir dari `f08deb8a` yang dipindah gelombang 2b ke CSS (`#dataTable td:last-child, #dataTable th:last-child, #tFilter … { white-space: normal; word-break: break-word; }`) membuat kolom terakhir satu-satunya kolom yang boleh membungkus, sementara semua kolom lain nowrap (`.mp-table { white-space: nowrap }`) dan tabel `width: 100%` di dalam wrapper sempit — layout otomatis memberi kolom terakhir sisa lebar yang hampir nol, dan `word-break: break-word` memecah kata di mana saja (satu huruf per baris). Semua tabel hasil migrasi memakai `id="dataTable"` (Hotspot Active memakai `#tFilter`), jadi aturan ini mengenai semua halaman 2a–2e, bukan hanya 2e — hanya saja di halaman lain kolom terakhirnya pendek sehingga tidak separah ini.
- **Perbaikan (`css/modern-override.css` + `hotspot/log.php`)**: `min-width: 120px` pada sel kolom terakhir (`#dataTable`/`#tFilter` + `td.wrap-cell`) di dalam `@media (max-width: 750px)` — breakpoint yang sama dengan aturan tabel scroll — sehingga tabel melebar dan `.mp-table-wrap` menggulir horizontal; tampilan desktop TIDAK berubah karena aturan hanya berlaku ≤750px. Kolom MESSAGES (Hotspot Log) diberi `min-width: 220px` lewat pelingkup baru `.mp-log` di `hotspot/log.php` (pola pelingkup per-halaman yang sama seperti `.mp-users`/`.mp-userlog`/`.mp-selling`) karena isinya teks panjang. Tidak ada perubahan logika, query, filter, sorting, pagination, atau URL aksi.
- **Belum teruji live**: ketiga halaman 2e di HP 390px — kolom terakhir terbaca utuh (MESSAGES / VALIDITY / PRICE + TOTAL), tabel tetap bisa digulir horizontal; desktop tidak berubah; halaman gelombang sebelumnya yang berbagi aturan (Users, Hotspot Active, Scheduler, DHCP Leases, Cookies, Hosts, IP Bindings) dicek juga kolom terakhirnya.

### [MikhPay v3.2.12] - 2026-12-10

### Diubah (Fase 2e — Migrasi Log/User Log/Report/Live Report ke shell baru)
- **Migrasi tiga halaman (`hotspot/log.php`, `report/userlog.php`, `report/selling.php`)**: kartu memakai `.mp-card`, wrapper tabel memakai `.mp-table-wrap`, tabel memakai `.mp-table`. Header memakai `.mp-card-header` dan body memakai `.mp-card-body` (padding inline 24px dipertahankan di User Log dan Report — berbeda dari default komponen 20px — supaya tampilan identik, pola yang sama seperti gelombang 2c/2d). Filter tanggal (Day/Month/Year) + tombol CSV + ekspor tetap bekerja; query RouterOS, nama field form, URL aksi, dan `onclick` destruktif tidak diubah.
- **Gaya baris filter + tanggal dipindah ke CSS (`css/modern-override.css`)**: seluruh blok `<style>` User Log dan Report dipindah dengan nama kelas dan nilai yang sama persis, dilingkupi pelingkup per-halaman (`.mp-userlog` / `.mp-selling` — pola `.mp-users` dari 2d) karena nilainya berbeda dari Users (`.filter-control-modern` di sini padding 0 12px tanpa `flex: 1`; di Users padding 8px 12px + `flex: 1`) dan kedua file ini pun berbeda satu sama lain (`.filter-inputs-group` di Report punya `flex-wrap: wrap`, di User Log tidak; Report menambah varian tombol `.btn-danger`) — tanpa pelingkupan, aturan ini akan bocor ke halaman lain. Tinggi area tabel Report dipertahankan 70vh lewat `.mp-selling .mp-table-wrap` (bukan 75vh default komponen).
- **Pemisah tombol destruktif di Report dipertahankan**: pembatas vertikal sebelum tombol "Delete data" (perbaikan `f08deb8a`) tetap apa adanya; tombol "Delete data" + modal konfirmasi `#remdata` (POST) dan tombol hapus pilihan `#remSelected` tidak diubah.
- **Dilewati dengan alasan**: `report/livereport.php` tidak diubah — kotak INCOME-nya digayakan oleh `<style>` inline `dashboard/home.php` yang menarget `#r_4 .box.box-bordered`; mengganti kelas kotaknya sekarang akan membuat gaya dasbornya lepas, jadi migrasi kotak itu menjadi bagian gelombang 2g (Dashboard). Inline `style="…"` lain yang bukan nilai token tetap (lebar kotak Search di Log, `padding: 5px` pada pembungkus tabel Log, `text-align` per sel tabel, `display: none` pada `#loader`/`#remSelected`, lebar select tanggal). Tidak ada teks "Zona berbahaya" harfiah di `selling.php` — pemisah `f08deb8a` di sana adalah pembatas vertikal sebelum tombol Delete (dipertahankan, lihat di atas). Klaim rencana bahwa judul "Transaction History" diperbaiki di `livereport.php` tidak terbukti di isi file saat ini (tidak ada teks itu di sana) — perbaikan itu ada di file lain dan tidak disentuh.
- **Belum teruji live**: keempat halaman harus tampil identik dengan sebelum migrasi (1280px + 390px); filter tanggal + pencarian di tiap halaman; Report: pembatas sebelum tombol "Delete data" terlihat + aksi "Delete data" diuji sampai dialog konfirmasi saja (tekan Batal — tanpa mengeksekusi hapus); sorting klik-header; header tabel menempel saat digulir.

### [MikhPay v3.2.11] - 2026-12-10

### Diubah (Fase 2d — Migrasi Users ke shell baru)
- **Migrasi Users (`hotspot/users.php`, tabel terbesar panel admin)**: kartu memakai `.mp-card`, wrapper tabel memakai `.mp-table-wrap` (tanpa `style="max-height: 75vh"` inline lagi), tabel memakai `.mp-table`. Header memakai `.mp-card-header` dan body memakai `.mp-card-body` dengan padding inline dipertahankan (16px 24px / 24px — berbeda dari default komponen 16px 20px / 20px — supaya tampilan identik, pola yang sama seperti gelombang 2c). Pagination 50/halaman dari `62c3f7b3` ("Menampilkan X–Y dari Z user") dan aturan wrap kolom dari `f08deb8a` tetap utuh; query RouterOS, nama field form, URL aksi, dan `onclick` destruktif (`postpage()` + `confirm()`) tidak diubah.
- **Gaya baris filter + header dipindah ke CSS (`css/modern-override.css`)**: seluruh blok `<style>` dipindah dengan nama kelas dan nilai yang sama persis, dilingkupi `.mp-users` (kelas penanda di pembungkus luar halaman) karena `report/userlog.php` dan `report/selling.php` mendefinisikan versi sendiri dari kelas-kelas itu dengan nilai yang berbeda (`.filter-control-modern` di sana padding 0 12px tanpa `flex: 1`; di Users padding 8px 12px + `flex: 1`) — tanpa pelingkupan, aturan ini akan bocor ke halaman-halaman itu (dan gelombang 2e yang akan memindahkannya). Aturan wrap kolom (`#dataTable td:last-child`) tidak dipindah lagi — sudah ada di CSS global dari gelombang 2b (selektor + nilai sama persis). Pelengkapan `.mp-users` juga menjaga hasil cascade tetap sama persis seperti saat aturan masih inline di `<body>` (spesifisitas lebih tinggi dari aturan responsif ≤600px di akhir file).
- **Dilewati dengan alasan**: `confirm()` hapus/nonaktifkan user dan `alert()` di `printV()` tetap (diganti `mpConfirm()`/`notify()` di Fase 3); inline `style="…"` lain yang bukan nilai token (tata letak flex di `.gen-actions-wrapper` dan `.users-pagination`, `text-align`/`min-width` per sel tabel, `margin: 0` pada `<h3>`, `display: none` pada `#loader`) tetap; pagination dan filter client-side tidak diubah perilakunya (catatan `62c3f7b3`: filter hanya mencari di halaman yang tampil — dipertahankan, bukan "diperbaiki").
- **Belum teruji live**: tabel terbesar harus tampil identik dengan sebelum migrasi (1280px + 390px); pagination halaman 2 tetap bekerja + filter tetap hanya mencari di halaman tampil; sorting klik-header; header tabel menempel saat digulir; aksi hapus/nonaktifkan diuji sampai dialog konfirmasi saja (tekan Batal — tanpa mengeksekusi hapus).

### [MikhPay v3.2.10] - 2026-12-10

### Diubah (Fase 2c — Migrasi User Profile/Vouchers/Quick Print ke shell baru)
- **Komponen empty state baru (`.mp-empty`, `css/modern-override.css`)**: pola dari "Belum ada template Cetak Cepat" (`f08deb8a`) — ikon + judul + satu kalimat, nilai disalin persis (ikon 48px/judul 15px; varian `.mp-empty-sm` ikon 36px/judul 14px untuk baris kosong di dalam tabel List Quick Print).
- **Gaya kartu profil/voucher dipindah ke CSS (`hotspot/userbyprofile.php`)**: seluruh blok `<style>` (grid kartu `.voucher-grid-container`, `.voucher-card-premium`, avatar, judul, jumlah, tombol aksi) dipindah ke `css/modern-override.css` dengan nama kelas dan nilai yang sama persis — kelas-kelas ini hanya dipakai file itu, jadi dipindah tanpa penyesuaian. Kartu luar memakai `.mp-card`; header/body memakai `.mp-card-header`/`.mp-card-body` dengan padding inline dipertahankan (14px/24px — berbeda dari default komponen 16px/20px — supaya tampilan identik). File yang sama melayani dua rute (profil pengguna dan voucher); keduanya tetap bekerja karena logika dan URL tidak diubah.
- **Migrasi Quick Print (`hotspot/quickprint.php`)**: kartu memakai `.mp-card`/`.mp-card-header`/`.mp-card-body`; empty state memakai `.mp-empty` (teks "Belum ada template Cetak Cepat" tetap sama). Pembungkus `overflow` + `max-height: 80vh` dipertahankan apa adanya (bukan tabel — bukan `.mp-table-wrap`, yang tingginya 75vh).
- **Migrasi List Quick Print (`hotspot/listquickprint.php`)**: seluruh blok `<style>` dipindah ke `css/modern-override.css`; kelas bersama (`.form-field-group`, `.modern-input-group`, `.btn-modern-action` + varian) dilingkupi `.qp-layout-row` karena halaman lain (Tambah/Generate Pengguna, Pengaturan, Sesi) mendefinisikan versi sendiri dari kelas-kelas itu dengan nilai yang berbeda — tanpa pelingkupan, halaman-halaman itu ikut berubah. Tabel kustom `.table-modern-qp` + `.table-responsive-modern` dipertahankan apa adanya (bukan tabel standar — mengubahnya ke `.mp-table` akan merusak gaya th/td kustomnya). Empty state baris kosong memakai `.mp-empty.mp-empty-sm`. Query RouterOS, nama field form, URL aksi, dan `onclick` destruktif (`confirm()` hapus template) tidak diubah.
- **Dilewati dengan alasan**: `confirm()` hapus template Quick Print tetap (diganti `mpConfirm()` di Fase 3); inline `style="…"` lain yang bukan nilai token (tata letak flex, `display: none`, lebar kolom aksi, warna harga) tetap; tabel kustom List Quick Print tidak diubah ke `.mp-table` (lihat di atas).
- **Belum teruji live**: kartu profil + daftar voucher di kedua rute `userbyprofile` harus tampil identik (1280px + 390px); Quick Print empty state + daftar template; form tambah/edit template + tabel daftar di List Quick Print; filter/sorting/aksi tetap bekerja; aksi hapus template diuji sampai dialog konfirmasi saja (tekan Batal — tanpa mengeksekusi hapus).

### [MikhPay v3.2.9] - 2026-12-10

### Diubah (Fase 2b — Migrasi Hotspot Active/Scheduler/DHCP Leases ke shell baru)
- **Migrasi tiga halaman (`hotspot/hotspotactive.php`, `system/scheduler.php`, `dhcp/dhcpleases.php`)**: kartu memakai `.mp-card`, wrapper tabel memakai `.mp-table-wrap` (tanpa `style="max-height: 75vh"` inline lagi), tabel memakai `.mp-table`. Ketiga tabel ini yang tadinya memotong kolom kanan (temuan review) — migrasi ini bukti tabel standar bekerja. Query RouterOS, nama field form, URL aksi, dan `onclick` destruktif (`postpage()` + `confirm()` di Scheduler) tidak diubah.
- **Gaya wrap kolom dipindah ke CSS (`css/modern-override.css`)**: aturan `<style>` inline ketiga halaman (kolom terakhir boleh membungkus — perbaikan `f08deb8a`) dipindah ke bagian komponen standar dengan selektor ID yang sama persis (`#tFilter` / `#dataTable` + `td.wrap-cell` di DHCP — aturan Scheduler dan DHCP digabung karena keduanya memakai `#dataTable`), nilai disalin tanpa diubah; tidak ada lagi blok `<style>` di ketiga file. Hotspot Active yang sebelumnya memakai `<div class="card-body overflow">` kini memakai `.mp-card-body` + `.mp-table-wrap` di dalamnya (pola yang sama seperti gelombang 2a).
- **Dilewati dengan alasan**: `confirm()` di Scheduler tetap (diganti `mpConfirm()` di Fase 3); tag penutup nyasar yang sudah ada (`</th>` di dalam `<h3>`, `</td>`/`</a>` yang tidak berpasangan di baris tabel) tidak disentuh karena di luar cakupan migrasi.
- **Belum teruji live**: ketiga halaman harus tampil identik dengan sebelum migrasi (1280px + 390px) dan kolom kanan tabel tidak lagi terpotong — ini bukti tabel standar bekerja; filter "Search.." dan sorting klik-header tetap bekerja; aksi hapus/nonaktifkan diuji sampai dialog konfirmasi saja (tekan Batal — tanpa mengeksekusi hapus); header tabel harus menempel saat tabel digulir ke bawah.

### [MikhPay v3.2.8] - 2026-12-10

### Diubah (Fase 2a — Migrasi Cookies/Hosts/IP Bindings ke shell baru)
- **Kelas komponen standar baru (`css/modern-override.css`)**: `.mp-card`, `.mp-card-header`, `.mp-card-body`, `.mp-table-wrap` (`.overflow` + `max-height: 75vh` + header menempel `thead th` sticky), dan `.mp-table` — nilai disalin persis dari aturan `.card`/`.table` lama agar tampilan identik. Aturan `.table`/`.card` yang dipakai ketiga halaman diperluas selektornya (`.mp-table th/td`, ikon aksi `.fa-*`, hover, `.mp-card-header h3 a`, margin mobile `.mp-card`) — hanya penambahan selektor, tidak ada nilai yang diubah, jadi halaman lain tidak berubah.
- **Migrasi tiga halaman (`hotspot/cookies.php`, `hotspot/hosts.php`, `hotspot/ipbinding.php`)**: kartu memakai `.mp-card`, wrapper tabel memakai `.mp-table-wrap` (tanpa `style="max-height: 75vh"` inline lagi), tabel memakai `.mp-table`. Tidak ada blok `<style>` inline di ketiga file (memang sudah tidak ada sebelumnya); query RouterOS, nama field form, URL aksi, dan `onclick` destruktif (`postpage()` + `confirm()` di IP Bindings) tidak diubah.
- **Dilewati dengan alasan**: `confirm()` di IP Bindings tetap (diganti `mpConfirm()` di Fase 3); inline `style='color:#0091EA;'` pada penanda "P" di IP Bindings dan `style="font-weight:bold;"` pada tombol tutup modal Help tetap (bukan nilai token — mengubahnya akan mengubah tampilan); tag penutup nyasar yang sudah ada (`</th>` di dalam `<h3>` Cookies, `</tr>` di akhir Hosts) tidak disentuh karena di luar cakupan migrasi.
- **Belum teruji live**: ketiga halaman harus tampil identik dengan sebelum migrasi (1280px + 390px); filter "Search.." dan sorting klik-header tetap bekerja; aksi hapus/nonaktifkan diuji sampai dialog konfirmasi saja (tekan Batal — tanpa mengeksekusi hapus); header tabel harus menempel saat tabel digulir ke bawah.

### [MikhPay v3.2.7] - 2026-12-10

### Diubah (Fase 1 — Layout bersama + sidebar stabil)
- **Satu sidebar untuk semua halaman (`include/menu.php`)**: dua cabang navbar+sidebar (admin vs router) dilebur menjadi satu. Sidebar kini selalu menampilkan semua grup — Dasbor, Hotspot (Pengguna, Profil, Aktif, Hosts, Ikatan IP, Kuki), Cetak Cepat, Voucher, Log, Sistem, DHCP, Lalu Lintas, Laporan, MikhPay Billing (keenam tab), Pengaturan, Tambah Router, Portal, Tentang — di semua konteks; yang berubah hanya item aktifnya. Ini perbaikan struktural untuk laporan pemilik 2026-12-10 10:51 WIB: dari halaman Billing/Admin Settings, menu-menu router tidak tampil karena sidebar masih berganti menurut konteks.
- **Menu berbasis data (`$MP_MENU`) + penentu aktif tunggal (`mp_menu_active()`)**: rantai `elseif` ~50 cabang diganti satu fungsi yang mengembalikan kunci item aktif; 34 kondisi disalin persis dengan urutan yang sama (pertama cocok menang), termasuk halaman edit/detail (mis. `?hotspot-user=…`, `?userbyname=…`, `?remove…`) yang tetap menyalakan menu induknya. Judul halaman di navbar (`#cpage`) memakai pemetaan kunci→judul yang sama seperti sebelumnya, termasuk halaman PPP yang tidak punya item menu.
- **Navbar disatukan**: pemilih sesi router (dropdown, dari cabang router), pemilih bahasa (dari cabang admin), toggle tema, idle timer, dan tombol logout kini ada di semua halaman. URL logout mengikuti konteks (`./admin.php?id=logout` di halaman admin, `./?hotspot=logout&session=…` di halaman router). Header sidebar menampilkan identitas router bila ada, bila tidak nama sesi; tidak tampil bila keduanya kosong (mis. daftar sesi) — seperti cabang admin lama.
- **Perilaku yang dipertahankan**: semua URL disalin persis dari menu lama (tidak ada URL baru, tidak ada rute yang dihapus); kelas CSS/JS (`dropdown-btn`, `dropdown-container`, `menu-open`, `active`, `connect`, `slang`, `theme-toggle-btn`, `#timer`) tidak berubah; `js/mikhmon.js` tidak disentuh; tombol Connect di Pengaturan Sesi/daftar sesi tetap bekerja (selector pengikat dipersempit menjadi `a.connect, span.connect` untuk klik dan `select.connect` untuk ganti sesi, supaya pemilih sesi tidak ikut memicu `connect('')` saat diklik); `mikhpay_post_login_url()` dan landing login tidak diubah; anomali `info.php` tetap menunggu keputusan pemilik (kedua include dipertahankan).
- **Pengecualian yang disengaja (tercatat di komentar kode)**: tautan Dasbor kini tautan biasa `./?session=…` (bukan tautan `.connect` cabang admin lama — pendaratan login sudah langsung ke sana dan `index.php` menyambung ke router di tiap muat halaman); tautan Tentang memakai `./admin.php?id=about` agar tetap bisa dibuka dari konteks admin tanpa sesi router; Unggah Logo/Ubah Templat memakai rute `index.php` (`?hotspot=uplogo`/`?hotspot=template-editor`) seperti cabang router lama — rute `admin.php` (`id=uplogo`/`id=editor`) tetap hidup dan memetakan ke item yang sama; pemisah `<div class="menu spa">` cabang admin lama dihapus (pemisah blok kondisional yang sudah tidak ada); bila belum ada sesi router aktif, pemilih sesi menampilkan "Pilih Router".
- **Belum teruji live**: verifikasi 10 URL uji (Dasbor `?session=`, `?hotspot=users`, `?hotspot=user-profiles`, `?report=selling`, `?system=scheduler`, `?interface=traffic-monitor`, `admin.php?id=sessions`, `id=settings`, `id=pending-transactions&tab=tab-gopay`, `id=editor`) masih harus dilakukan setelah deploy — semua grup harus terlihat dan item aktif harus tepat di tiap URL.

### [MikhPay v3.2.6] - 2026-12-10

### Ditambahkan (Fase 0 — Fondasi Token Admin)
- **Satu sumber aksen (`css/modern-override.css`, `include/headhtml.php`)**: token aksen kini mengikuti `portal_accent_color` dengan default hijau MikhPay `#17966D` (sebelumnya default indigo `#3c50e0` di dua tempat yang saling menimpa). Nilai indigo hardcode di `modern-override.css` (20 baris di `:root`, `body.theme-dark`, blok tema terang, dan blok `theme-light/blue`) diganti hijau turunannya (`#17966D`, `#117052`, `rgba(23, 150, 109, …)`); blok `theme-green` (`#10b981`) dan `theme-pink` (`#ec4899`) dipertahankan sebagai identitas temanya masing-masing. Tidak ada perubahan perilaku: `headhtml.php` sudah menyuntik `portal_accent_color` dengan `!important`, jadi halaman yang tersimpan aksennya sendiri tidak berubah.
- **Token fondasi baru (`css/modern-override.css`, `:root`)**: `--touch-target: 44px`, `--sidebar-width: 240px`, `--topbar-height: 56px`, `--font-admin` (system sans, sesuai keputusan default Q8) — disiapkan untuk dipakai Fase 1 dan seterusnya.
- **Inventarisasi gaya inline (backlog Fase 2, tidak dipindah di fase ini)**: `dashboard/home.php` 1 blok `<style>` baris 106–662; `hotspot/users.php` 1 blok baris 83–177; `settings/pending_transactions.php` 4 blok baris 374–696, 1009–1057, 1088–1135, 1406–1608.
- **Anomali `info.php` (terverifikasi, tidak dibuat ulang)**: file `info.php` / `include/info.php` memang tidak ada di repo, padahal di-include `include/menu.php` dan `admin.php` (gagal diam-diam karena `error_reporting(0)`). File tidak dibuat dan include-nya tidak dihapus di fase ini — keputusan ditunggu dari pemilik (buat ulang minimal atau hapus include-nya).

### [MikhPay v3.2.5] - 2026-12-10

### Diperbaiki (Hotfix Regresi GoPay)
- **Menu MikhPay Billing di sidebar router (`include/menu.php`)**: grup "MikhPay Billing" (keenam tab: Antrean Tertunda, Analitik Penjualan, Riwayat Transaksi, Log Aktivitas, GoPay Merchant, Pengaturan & Backup) kini juga tampil di sidebar dasbor router, memakai pola dropdown yang sama seperti di sidebar admin. Sebelumnya, setelah login dengan 1 sesi router, pengguna diarahkan ke dasbor router yang sidebar-nya tidak punya menu Billing sehingga GoPay Merchant tidak bisa dijangkau (regresi dari landing baru `mikhpay_post_login_url()` di v3.2.4). Perilaku landing login tidak diubah.

### [MikhPay v3.2.4] - 2026-12-10

### Diperbaiki (UI/UX Panel Admin)
- **Kontras hero/tab MikhPay Billing (`settings/pending_transactions.php`)**: lapisan gelap ditambahkan di atas gradien hero agar teks putih tetap terbaca apapun warna aksen portal (mis. hijau muda); tab kini membungkus ke baris berikut (tidak lagi terpotong "Settings & B…"), label tab terakhir disingkat "Pengaturan"/"Settings", dan warna tab non-aktif digelapkan agar tidak pucat.
- **Tabel admin muat lebar layar (`hotspot/users.php`, `hotspot/hotspotactive.php`, `system/scheduler.php`, `dhcp/dhcpleases.php`)**: kolom terakhir (Comment/Status) dan nama host di DHCP kini boleh membungkus sehingga tidak terpotong di kanan; sebelumnya `text-nowrap` memaksa scroll horizontal.
- **Aksi hapus/nonaktifkan berlabel (`hotspot/users.php`, `hotspot/hotspotactive.php`, `system/scheduler.php`)**: ikon hapus (minus merah) dan gembok kini ber-`aria-label` ("Hapus user …", "Aktifkan/Nonaktifkan …") selain tooltip yang sudah ada; perilaku aksi tidak berubah.
- **Quick Print tidak lagi kosong tanpa pesan (`hotspot/quickprint.php`, `hotspot/listquickprint.php`)**: bila belum ada template, tampil empty state yang jelas beserta petunjuk menambahkannya (lewat halaman List / formulir di halaman ini).
- **Tombol destruktif dipisah dari tombol aman (`settings/pending_transactions.php`, `report/selling.php`)**: "Putuskan" GoPay kini berada di blok terpisah bergaris batas dengan keterangan, jauh dari "Cek & Sinkronkan Sekarang"; tombol "Delete data" di Report dipisah garis vertikal dari CSV/Print. Perilaku tombol tidak berubah (konfirmasi tetap ada).
- **Format uang INCOME (`dashboard/home.php`, `report/livereport.php`)**: jumlah voucher kini tertulis "4 voucher" (bukan "4 vcr") dengan jarak lebih jelas dari angka, sehingga tidak lagi terbaca "14.0004 vcr"; diperbaiki di kedua template (awal + hasil polling AJAX) agar tidak tertimpa saat polling.
- **Judul Riwayat Transaksi (`settings/pending_transactions.php`)**: "Riwayat Transaksi Sukses" menjadi "Riwayat Transaksi" karena tabel juga berisi transaksi Pending.
- **Perintah cron GoPay (`settings/pending_transactions.php`)**: contoh perintah kini path Linux (`*/1 * * * * php "/.../process/gopay_sync.php"`) dengan label "Cron (Linux)"; sebelumnya path Windows (backslash).
- **Traffic Monitor (`traffic/trafficmonitor.php`)**: bila belum ada antarmuka tersimpan, antarmuka pertama dipilih otomatis agar grafik langsung tampil; ditambah petunjuk di bawah dropdown, dan dropdown kini menampilkan pilihan tersimpan setelah muat ulang.
- **Dropdown Tahun di Report (`report/selling.php`)**: opsi tahun berjalan tidak lagi duplikat (sebelumnya "2026" muncul dua kali saat melihat laporan 2026).
- **Bentuk jamak "Item/Items" (`hotspot/userbyprofile.php`, `hotspot/hotspotactive.php`, `system/scheduler.php`, `dhcp/dhcpleases.php`)**: 0 kini "0 Items" (sebelumnya "0 Item"); 1 tetap "1 Item".
- **Landing setelah login (`admin.php`)**: bila hanya ada 1 sesi router, login langsung membuka dashboard sesi tersebut; bila 0 atau lebih dari 1 sesi, tetap ke daftar sesi.

### [MikhPay v3.2.3] - 2026-12-10

### Diperbaiki (UI/UX)
- **Modal QRIS tidak lagi jalan buntu (`frontpage.php`, `js/frontpage.js`)**: tombol baru "Saya Sudah Bayar — Cek Status" memanggil endpoint `check_order` yang sama seperti polling (tanpa endpoint baru); tombol tutup (X) menutup modal TANPA membatalkan pesanan sehingga pembeli bisa klaim via Order ID; bila polling gagal 3x berturut-turut, pesan "Koneksi terputus, memeriksa ulang…" tampil di dalam modal. Logika pembayaran, pembatalan, dan webhook tidak diubah.
- **Pesan kedaluwarsa kini sempat dibaca (`frontpage.php`)**: redirect setelah timer habis ditunda 5 detik (toast tampil 4 detik), dan polling dihentikan saat kedaluwarsa.
- **Kartu paket dibedakan (`frontpage.php`)**: ikon dan deskripsi kini berbeda per paket, memakai data fallback yang sudah ada (berdasarkan urutan harga termurah); sebelumnya semua kartu memakai ikon `fa-wifi` dan deskripsi yang sama.
- **Harga contoh diberi label + hero dinamis (`frontpage.php`)**: kartu fallback saat router offline kini berlabel "Harga (contoh)"; klaim hero "Mulai dari Rp ..." kini dihitung dari harga profil termurah (router online) atau harga contoh termurah (offline), bukan lagi hardcode Rp 2.000.
- **Pagination daftar user hotspot (`hotspot/users.php`)**: 50 baris per halaman dengan info "Menampilkan X–Y dari Z user" dan tombol Sebelumnya/Berikutnya; filter client-side tetap bekerja pada halaman yang tampil.
- **Rapi-rapi kecil (`frontpage.php`, `css/frontpage.css`, `include/login.php`)**: label tab "Kebijakan Pengembalian Dana" disingkat "Pengembalian Dana" agar muat di 390px; penamaan disamakan ("Cara Beli", "Syarat & Ketentuan"); ikon perisai header diberi `aria-label="Portal Admin"`; "bebas kuota FUP" ditulis ulang "tanpa batas kuota"; toggle "Grid View"/"Carousel View" menjadi "Daftar"/"Geser" dengan tinggi sentuh 44px plus petunjuk "Geser untuk melihat paket lainnya" saat mode carousel; form login admin kini ber-`<label>` dan mengizinkan autocomplete (`username`/`current-password`) sehingga password manager berfungsi; padding hero desktop dipangkas (180px/100px → 120px/60px) untuk mengurangi ruang kosong.

### [MikhPay v3.2.2] - 2026-12-10

### Diperbaiki (Keamanan)
- **Updater 1-Klik (`process/admin_system_update.php`)**: nyalakan verifikasi SSL (`CURLOPT_SSL_VERIFYPEER => true`, `CURLOPT_SSL_VERIFYHOST => 2`) saat mengunduh dari GitHub, dan tolak entri ZIP berisi `..` atau path absolut sebelum ekstraksi (cegah Zip Slip / RCE via MITM).
- **Kunci Enkripsi Default (`include/env_config.php`, `settings/settings.php`)**: `ENCRYPTION_KEY` yang masih `"128"` atau placeholder kini ditandai tidak aman — penyimpanan password router baru DITOLAK sampai kunci acak diatur di `.env.php`, disertai peringatan keras di panel admin dan log audit.
- **Aksi Destruktif Admin Jadi POST + CSRF (`index.php`, `admin.php`, `js/mikhmon.js`, `include/headhtml.php`)**: semua aksi hapus/aktifkan/nonaktifkan/reset kini wajib POST dengan token CSRF (helper baru `postpage()`); request GET ke aksi tersebut ditolak 403. Nilai `profile`/`comment` yang di-echo ke redirect JavaScript kini di-`urlencode()` (cegah XSS).
- **Order ID (`frontpage.php`)**: entropi suffix naik dari `random_bytes(3)` (24 bit) menjadi `random_bytes(8)` (64 bit), dan `claim_order` kini memeriksa kepemilikan seperti `check_order` (session_id / MAC / admin) — voucher lunas tidak bisa lagi diklaim hanya dengan menebak Order ID.
- **Perbandingan Token Waktu-Konstan (`include/env_config.php`, `api.php`, `qris_verify.php`, `process/cron_qris.php`, `process/gopay_sync.php`)**: helper baru `verifySecret()` berbasis `hash_equals()` menggantikan perbandingan `===` untuk API key dan token QRIS.
- **Kode Voucher (`lib/routeros_api.class.php`)**: ketujuh generator kode voucher (`randN`, `randUC`, `randLC`, `randULC`, `randNLC`, `randNUC`, `randNULC`) kini memakai `random_int()` (CSPRNG) menggantikan `rand()`.
- **Izin File Database (`src/Database.php`)**: `data/database.php` kini dibuat dengan `chmod 0600` (sebelumnya `0666` world-writable yang ditulis ulang aplikasi di setiap request).

### [MikhPay v3.2.1] - 2026-11-29

### Ditambahkan & Ditingkatkan
- **Pembaruan Header API GoBiz (`src/Services/GoPayMerchantService.php`)**: Memperbarui `X-AppVersion` portal GoBiz ke `platform-v3.131.0-93e290ae` agar proses validasi dan auto-refresh token berjalan lancar.
- **Fitur Update In-App 1-Klik (`include/about.php`, `process/admin_system_update.php`)**: Memungkinkan pembaruan sistem langsung dari panel Admin web tanpa perlu login SSH atau terminal VPS. Sistem membandingkan versi rilis resmi di GitHub, menampilkan pratinjau catatan rilis, dan menerapkan pembaruan via Git Pull (atau ekstraksi berkas ZIP) secara aman tanpa menimpa konfigurasi `.env.php` maupun database lokal.
- **Gatekeeper Proteksi Transaksi QRIS (`frontpage.php`)**: Sistem memvalidasi status token gateway GoPay sebelum membuat QRIS. Jika sesi token terdeteksi `expired`, pembuatan QRIS otomatis dibatalkan, pembeli ditampilkan pesan pemeliharaan yang ramah, dan insiden dicatat di log audit (`QRIS_BLOCKED`). Mencegah uang pembeli masuk saat sistem tidak siap menerbitkan voucer.
- **Proactive Heartbeat Pemeriksaan Token GoBiz (`src/Services/GoPayMerchantService.php`)**: Menambahkan fungsi `checkTokenHealth()` yang berjalan otomatis setiap 15 menit saat antrean transaksi kosong. Sistem secara proaktif memverifikasi keaktifan sesi ke GoBiz di latar belakang, memicu auto-refresh token, dan langsung mengirimkan peringatan Telegram ke Admin jika token mati sebelum ada transaksi dari pelanggan.

### [MikhPay v3.2.0] - 2026-11-07

### Ditambahkan
- **Deteksi Versi Aplikasi Otomatis (`include/version.php` & Android `BuildConfig`)**: Versi aplikasi web MikhPay (Halaman Login, Dashboard Admin, Pengaturan Sesi, MikhPay Billing, dan halaman About) kini terdeteksi secara otomatis langsung dari rilis terbaru di `changelog.md` tanpa perlu mengubah banyak file secara manual, serta tersinkron dengan `BuildConfig.VERSION_NAME` pada aplikasi Android.
- **Captive Portal / Walled Garden 100% Offline-Ready (`frontpage.php`, `css/frontpage.css`)**: Mengganti seluruh ketergantungan CDN eksternal (Google Fonts & Cloudflare FontAwesome 6) di halaman portal pelanggan dengan aset lokal (`css/font-awesome/css/font-awesome.min.css` + pemetaan ikon FA6 ke FA4) dan system font stack, sehingga portal voucher tampil instan dan utuh meskipun pengguna belum memiliki akses internet (pra-login hotspot).
- **Navigasi Pintas "Lihat Portal Voucher" untuk Admin (`include/menu.php`, `index.php`, `frontpage.php`)**: Menambahkan tombol pintas di sidebar Admin dan mendukung parameter `?portal=1` di seluruh tautan portal agar admin yang sedang login dapat mengetes halaman pembelian voucher secara langsung tanpa ter-redirect kembali ke dashboard.
- **Ekstraksi & Auto-Refresh `refresh_token` GoBiz Lebih Proaktif**:
  - Aplikasi Android (`GobizTokenManager.kt`, `GobizLoginActivity.kt`) kini mengekstrak `refresh_token` bersamaan dengan `access_token` dari penyimpanan WebView/XHR GoBiz dan mempercepat interval pengecekan background dari 6 jam menjadi 45 menit.
  - Server (`src/Services/GoPayMerchantService.php`) kini mendukung input JSON/pasangan token manual, otomatis me-refresh token sebelum kedaluwarsa (saat umur token $\ge 50$ menit), dan otomatis mengulang request mutasi ketika menerima respon HTTP 401/403.
- **Penyimpanan Data Berpelindung PHP (`<?php exit; ?>`) & Atomic Write**: Memigrasikan penyimpanan database (`data/database.php`), log aktivitas (`voucher/activity_logs.php`), dan cache mutasi GoPay (`data/gopay_processed.php`) ke format berpelindung header PHP dengan penulisan atomik (`.tmp` + `rename()`) dan `flock()` eksklusif.
- **Kustomisasi & Persistensi UI Admin (`settings/pending_transactions.php`, `css/modern-override.css`)**: Menambahkan live preview kode warna aksen portal, penyimpanan sub-tab pengaturan terakhir di `localStorage`, indikator salin kode (`Disalin!`), dan perataan tombol aksi yang seragam.

### Diperbaiki & Ditingkatkan (Keamanan & Stabilitas)
- **Pengamanan Kunci Rahasia & Kriptografi (`include/env_config.php`, `lib/mikhmon_crypto.php`)**: Menghapus fallback secret bawaan yang berisiko, menambahkan `MIKHMON_CRYPTO_KEY` terpisah berbasis `hash_hmac()`, dan menerapkan perbandingan konstan `hash_equals()` melalui `verifyQrisToken()` & `verifyApiKey()`.
- **Pencegahan Race Condition & False-Positive Settlement QRIS (`include/qris_core.php`, `src/Services/GoPayMerchantService.php`)**:
  - Menambahkan global lock (`data/settlement.lock`) di `processQrisSettlement()` agar webhook Android, poller GoPay, dan cron tidak pernah menerbitkan voucher ganda.
  - Memperketat validasi mutasi GoPay (`isValidGoPayTransactionItem()`) dan filter notifikasi Android (`MikhPayListenerService.kt`) agar mengabaikan notifikasi ongoing/ringkasan, mutasi keluar/penarikan/refund, serta transaksi lama sebelum waktu order dibuat.
  - Menolak nominal tes `12345` agar tidak pernah melunasi transaksi pelanggan asli di `qris_verify.php`.
- **Perlindungan Endpoint Cron, Webhook & Admin (`process/cron_qris.php`, `process/cron_retry.php`, `voucher/print.php`, `settings/*`)**: Menambahkan wajib autentikasi/CSRF, mencegah penghapusan transaksi berstatus `paid_pending_generate` saat router sedang offline, menutup celah XSS dan path traversal pada manajemen logo/bahasa/tema/template voucher, serta mengamankan kredensial signing Gradle Android via variabel environment.
- **Perbaikan Tampilan & Ikon Admin (`settings/sessions.php`, `settings/settings.php`, `include/login.php`)**: Memperbaiki tombol mata *show/hide password* yang tidak berfungsi, merapikan struktur kartu form Admin & Router Settings, memperbaiki ikon status FontAwesome 4 yang sempat tidak muncul, dan menghapus `@import` font eksternal yang memperlambat pemuatan halaman saat offline.

### [MikhPay v3.1.0] - 2026-09-19

### Ditambahkan
- **Silent Auto-Refresh Token GoBiz di Aplikasi Android (Headless WebView)**: Menambahkan modul `GobizTokenManager` pada aplikasi Android MikhPay Forwarder untuk memperbarui token sesi GoBiz secara tersembunyi di background setiap 6 jam sekali. Menggunakan sesi cookie resmi yang tersimpan di Android `CookieManager`, aplikasi secara otomatis menangkap `access_token` baru dan langsung mengunggahnya ke server Mikhmon tanpa meminta login atau OTP ulang kepada pengguna.
- **Penjadwalan 24/7 Otomatis di Background Service**: `MikhPayListenerService` kini secara berkala memantau umur token dan memicu auto-refresh otomatis di latar belakang saat token berumur ≥ 6 jam, mencegah token kedaluwarsa setelah batas 24 jam.
- **Indikator & Timestamp Auto-Refresh di UI Android**: Menampilkan riwayat waktu terakhir token berhasil di-refresh otomatis pada kartu status GoPay di `MainActivity` (contoh: `GoPay: Toko Anda (Auto: 19/09 08:00)`).
- **Auto-Recovery Status Expired di Android**: Saat aplikasi mendeteksi status token kedaluwarsa dari server, aplikasi secara proaktif menjalankan *silent auto-recovery* seketika untuk memulihkan koneksi GoPay.
- **Penyelarasan Versi 3.1 Web & Android**: Memperbarui nomor versi aplikasi Android (`versionCode 2`, `versionName 3.1`) serta antarmuka web Mikhmon Server (Dashboard, Halaman Login, dan About) ke versi 3.1.

### [MikhPay v3.0.0] - 2026-09-13

### Ditambahkan
- **Integrasi Penuh GoPay Merchant Mandiri (GoBiz Engine)**: Modul internal untuk menghubungkan akun GoPay Merchant langsung ke server Mikhmon melalui GoBiz Journals API tanpa mewajibkan aplikasi Notif Forwarder di HP Android.
- **Dua Opsi Verifikasi Fleksibel (Hybrid Architecture)**:
  - **Opsi 1: Android MikhPay Forwarder**: Berfungsi via event notifikasi HP resmi untuk respon instan (< 2 detik).
  - **Opsi 2: GoPay Merchant Direct API Poller**: Berfungsi 100% mandiri di server Mikhmon dengan membaca mutasi jurnal GoBiz secara berkala tanpa membutuhkan HP standby.
  - **Mode Hybrid**: Kedua metode dapat aktif berdampingan dengan proteksi kunci transaksi (*idempotent file lock*) sehingga voucher dijamin tidak pernah terbit ganda.
- **Smart On-Demand Verification di Halaman Pembeli (`frontpage.php`)**: Sinkronisasi mutasi real-time otomatis saat pembeli berada di halaman QRIS (cooldown 5 detik), membuat voucher otomatis terbit dan langsung muncul di layar pembeli dalam hitungan detik setelah membayar tanpa wajib menunggu background cron.
- **Deteksi Otomatis Merchant ID & Nama Toko**: Sistem secara otomatis mengenali nama merchant resmi (contoh: *Toko Anda*) dan ID merchant GoBiz langsung dari token sesi.
- **Background Worker Cron (`process/gopay_sync.php`)**: Worker mandiri untuk otomatisasi pengecekan 24 jam nonstop via Windows Task Scheduler atau Linux Cron.
- **Core Engine QRIS Modular (`include/qris_core.php`)**: Logika pemrosesan verifikasi settlement, pembuatan akun hotspot MikroTik, notifikasi Telegram, dan Pusher disatukan ke dalam fungsi modular terpusat `processQrisSettlement()`.
- **1-Click Login GoBiz & Auto-Detect Token di Aplikasi Android**: Fitur baru pada aplikasi Android MikhPay-Forwarder dengan WebView portal GoBiz terintegrasi. Pengguna cukup login di aplikasi, token sesi `access_token` otomatis tertangkap dan langsung tersinkronkan ke server MikhPay tanpa perlu DevTools/F12 manual di PC.
- **Silent Auto-Refresh Token di Background**: Sistem backend secara otomatis mendeteksi status `HTTP 401` saat token kedaluwarsa dan mencoba me-refresh token secara mandiri menggunakan `refresh_token` ke endpoint otentikasi Gojek tanpa perlu campur tangan manual.
- **Kartu Indikator Status Token GoPay di Aplikasi Android**: Menambahkan baris status live GoPay Token (🟢 Aktif / 🔴 Kedaluwarsa) pada halaman utama aplikasi Android lengkap dengan tombol *1-Click Quick Sync* jika sesi membutuhkan perpanjangan.
- **Dukungan Dual-Key & Anti-Filter Header pada REST API (`api.php`)**: Endpoint penerima token GoPay menerima otentikasi baik menggunakan `MIKHMON_API_KEY` maupun `QRIS_SECRET_TOKEN` (melalui HTTP Header, POST Body, atau Query URL) sehingga kebal terhadap pemotongan custom header oleh reverse proxy Nginx/aaPanel.
- **Peringatan Otomatis Telegram Saat Token Kedaluwarsa**: Sistem mendeteksi respon HTTP 401 saat token sesi GoPay expired dan otomatis mengirimkan pesan peringatan HTML ke Bot Telegram Admin (lengkap dengan cooldown anti-spam 6 jam).
- **Dashboard Manajemen GoPay Merchant**: Tab antarmuka baru di menu MikhPay Billing lengkap dengan status koneksi, indikator nama toko, kontrol auto-sync, tabel 10 mutasi transaksi live dari server GoPay, dan panduan Task Scheduler.

### Diperbaiki
- **Stabilitas Keyboard Android Saat Input Data**: Memperbaiki masalah *soft keyboard* yang muncul sebentar lalu tertutup otomatis (*keyboard flickering loop*) pada form pengaturan dan WebView GoBiz dengan konfigurasi `adjustPan` serta penguncian fokus sentuh.
- **Pengenalan Status SETTLEMENT**: Menambahkan dukungan pemrosesan status `SETTLEMENT` dan `CAPTURE` dari GoBiz Journals API sehingga pencocokan nominal transaksi pending berjalan akurat 100%.
- **Kestabilan Koneksi cURL VPS (Force IPv4)**: Menetapkan `CURLOPT_IPRESOLVE` ke `CURL_IPRESOLVE_V4` pada service GoPay untuk mencegah masalah timeout resolusi IPv6 yang kerap terjadi pada VPS Linux/aaPanel/cPanel.
- **Opsi Manual Merchant ID**: Menambahkan input override Merchant ID manual pada form pengaturan untuk mengantisipasi jika endpoint auto-lookup toko terhalang oleh restriksi jaringan hosting.
- **Proteksi Layar Putih (PRG Error Handling)**: Memperbaiki urutan pemuatan dependensi sistem pada penanganan aksi POST GoPay di `admin.php` dan menyematkan blok proteksi `try-catch (\Throwable $e)` guna mencegah terjadinya blank page.


### [MikhPay v2.0.3] - 2026-07-21

### Ditambahkan
- **History Voucher Berbasis MAC Address (Secure Hybrid)**: Mengimplementasikan sistem pelacakan riwayat pembelian voucher sukses di server side berdasarkan hardware MAC Address perangkat. Riwayat tetap persisten dan aman meskipun browser asisten captive portal ditutup/reconnect, dan dilindungi oleh PHP Session sehingga terisolasi penuh dari pengguna lain di jaringan WiFi lokal yang sama.
- **Log Request Webhook QRIS**: Menambahkan log audit (`QRIS_VERIFY_REQUEST`) saat notifikasi webhook pertama kali diterima oleh `qris_verify.php` guna mempermudah pelacakan jika terjadi mismatch notifikasi bank.

### Diperbaiki
- **Masa Aktif QRIS Pending**: Menambah masa kedaluwarsa pengecekan transaksi QRIS pending dari 5 menit menjadi **10 menit** baik di frontend (`frontpage.php`) maupun backend cleaner (`cron_qris.php`) agar pengguna memiliki waktu luang yang cukup untuk memproses pembayaran m-banking.

### [MikhPay v2.0.2] - 2026-07-20

### Ditambahkan
- **Notifikasi Telegram Otomatis via QRIS**: Menambahkan pengiriman notifikasi detail transaksi sukses secara real-time ke Telegram bot admin langsung saat transaksi terverifikasi via QRIS (`qris_verify.php`).
- **Pencatatan Aktivitas Transaksi Sukses**: Mengintegrasikan logging aktivitas (`TRANSACTION_SUCCESS`) saat transaksi QRIS berhasil, sehingga riwayat transaksi terbit secara real-time di halaman Log Aktivitas.
- **Log Gagal Session Router**: Menambahkan pencatatan log jika sesi router tidak ditemukan saat verifikasi transaksi QRIS.

### Diperbaiki
- **Keamanan Parameter Input**: Melakukan sanitasi parameter input URL (`$_GET`) pada file `admin.php` untuk mencegah potensi parameter injection dan menghilangkan PHP Notice.
- **Proteksi Double-Spend QRIS**: Mencegah request ganda dari webhook/MacroDroid dengan status `processing` sementara selama pembuatan voucher sebelum status diubah ke `settlement`.
- **Pengamanan Endpoint Cron QRIS**: Menambahkan validasi API Key pada `process/cron_qris.php` untuk mencegah pihak luar menjalankan pembersihan transaksi pending tanpa autentikasi.
- **Rotasi CSRF Token**: Meningkatkan keamanan dengan merotasi (regenerasi) token CSRF setiap kali pengiriman form POST berhasil diverifikasi di `include/csrf.php`.
- **Force HTTPS Redirect**: Mengatur pengalihan otomatis dari HTTP ke HTTPS melalui berkas `.htaccess` untuk mengamankan transmisi data.

### [MikhPay v2.0.1] - 2026-07-03

### Diperbaiki
- **Pencadangan Berkas .env.php**: Memperbaiki modul pencadangan data (`settings/pending_transactions.php`) baik format ZIP maupun TAR agar turut menyertakan berkas konfigurasi baru `.env.php` (jika tersedia), sehingga kredensial API dan kunci sistem tidak tertinggal saat melakukan backup.
- **Dinamisasi quickbt.php**: Mengubah file `include/quickbt.php` agar membaca pengaturan `quick_print_qr` secara dinamis dari database JSON (`Database`), alih-alih ditulis ulang secara statis dari halaman admin settings yang sering kali memicu error perizinan menulis berkas (*file permission denied*) di server Nginx/VPS.
- **Perbaikan Loading Loop di Admin Settings**: Menghapus penulisan file statis di `settings/sessions.php` sehingga penggantian password dan pengaturan admin tidak lagi tertahan di *infinite loading loop*.
- **Ketahanan Database (src/Database.php)**: Menambahkan fungsi `@chmod` otomatis sebelum penulisan database untuk menghindari error tulis file di OS Windows/Linux, serta mengamankan mekanisme penguncian berkas (`flock`) agar tidak gagal secara senyap (*silent failure*) jika sistem operasi memblokir lock file.
- **Panduan Instalasi & Izin Folder (README.md)**: Menambahkan petunjuk penting terkait kepemilikan owner (`www` atau `www-data`) dan hak akses tulis (`755`/`775`) pada folder `data/`, `voucher/`, `logs/`, dan `include/` saat melakukan instalasi pertama kali di VPS/Linux untuk mencegah transaksi gagal dibuat.

### [MikhPay v2.0] - 2026-06-29

### Ditambahkan
- **Sistem QRIS Dinamis Mandiri**: Merombak total metode pembayaran dengan menghilangkan dependensi ke pihak ketiga (Midtrans), digantikan dengan mesin pembuat QRIS dinamis mandiri (berjalan secara offline/lokal) yang secara otomatis menyisipkan kode nominal unik (1-99) dan meregenerasi checksum CRC16 pada kode QR statis GoPay pengguna. 
- **Endpoint Verifikasi Otomatis (qris_verify.php)**: Menambahkan antarmuka API khusus yang mendukung verifikasi otomatis berbasis nominal unik via webhook pihak ketiga atau MacroDroid.
- **Auto Cleanup Transaksi (cron_qris)**: Menambahkan *cron job* untuk membersihkan riwayat tagihan *pending* yang sudah berusia lebih dari 5 menit agar kode unik terbebaskan kembali untuk transaksi baru.
- **Batasi Limit Transaksi Pending per Pelanggan**: Mengintegrasikan sistem proteksi spamming di mana 1 IP pelanggan dibatasi hanya bisa memiliki maksimal 1 transaksi pending aktif. Jika mencoba memesan paket kembali, sistem secara cerdas akan langsung memulihkan (*restore*) modal QRIS transaksi aktif yang sama untuk mengamankan slot kode unik.
- **Sistem Pembatalan Pesanan Aktif**: Memperbarui tombol "Batalkan Pesanan" pada halaman utama agar langsung menghapus berkas transaksi pending terkait secara aman di server, membebaskan kode unik agar pelanggan bisa berganti pilihan paket internet secara instan.
- **Validasi Ketersediaan Router Real-Time**: Mengintegrasikan sistem verifikasi koneksi API MikroTik secara *real-time* sesaat sebelum transaksi QRIS dibuat, mencegah pembuatan tagihan baru jika router dalam kondisi offline/mati lampu demi menghindari transaksi gantung.
- **Panduan Screenshot untuk Browser Wi-Fi**: Menambahkan petunjuk alternatif bagi pelanggan jika tombol unduh QRIS gagal mengeksekusi penyimpanan berkas akibat batasan keamanan mini-browser Captive Portal bawaan HP.
- **Toast Notification & Audio Lonceng Real-Time di Dashboard Admin**: Menambahkan notifikasi visual melayang (*Toast*) dan suara lonceng asinkron yang disintesis secara lokal menggunakan Web Audio API saat ada transaksi sukses baru.
- **Kunci Otomatis Pembelian saat Router Offline**: Mengaktifkan pengecekan berkala (interval 15 detik) dari peramban pelanggan ke API MikroTik. Tombol beli akan otomatis terkunci (*disabled/Offline*) saat router mati, dan aktif kembali jika router online.
- **Endpoint Polling Pembaruan Dashboard (admin_check_updates.php)**: Menambahkan endpoint asinkron bagi dashboard admin untuk mengecek transaksi sukses baru secara berkala sebagai fallback otomatis jika WebSocket dinonaktifkan.
- **Live Activity Feed & Real-Time Logs Panel**: Menambahkan panel konsol terminal log interaktif pada dashboard admin untuk memantau pemesanan voucher, status pembayaran, dan kegagalan/error router secara *real-time*.
- **Endpoint Pembacaan Log Asinkron (admin_get_logs.php)**: Menambahkan API khusus untuk mem-parsing dan mengambil baris log aktivitas sistem terbaru sebagai fallback log viewer.
- **WebSocket Broadcast pada Logging Internal**: Mengintegrasikan trigger penyiar log asinkron pada fungsi `writeAppLog()` agar log baru langsung terkirim ke channel dasbor admin saat kejadian berlangsung.
- **Pengaturan Kontak Portal Dinamis**: Menambahkan opsi pengaturan dinamis untuk Email Resmi Support, Alamat Kantor, dan Jam Operasional pada formulir Pengaturan Portal di dasbor admin. Data ini akan langsung dirender secara dinamis di halaman depan portal pelanggan (*frontpage.php*) menggantikan data statis (hardcoded) sebelumnya.
- **Integrasi Form Kontak ke Telegram Bot**: Hubungkan formulir keluhan pelanggan di halaman depan (*frontpage.php*) ke Telegram Bot admin secara *real-time* via AJAX.
- **Submenu Sidebar Webhook Queue (Sidebar Only)**: Merestrukturisasi navigasi halaman Antrean Webhook (`pending_transactions.php`) dengan memindahkan 5 tab navigasi horizontal halaman ke dalam bentuk submenu dropdown pada sidebar admin, didukung inisialisasi tab berbasis parameter URL `tab` untuk navigasi yang lebih bersih dan bebas redundansi.
- **Desain Ulang Kartu Vouchers Dashboard**: Merombak total daftar profil voucher (`userbyprofile.php`) dengan layout CSS Grid responsif (`.voucher-grid-container`), avatar ikon tiket melingkar (`.voucher-avatar`), teks hitung item tebal, dan tombol aksi mini pill (Open & Generate) yang diwarnai mengikuti aksen.
- **Sub-Tab di Settings & Backup**: Memisahkan formulir pengaturan dan pencadangan yang awalnya panjang bercampur menjadi 3 sub-tab interaktif berbasis JavaScript: *Portal Pelanggan*, *Telegram & Retensi*, dan *Backup Data*.
- **Aplikasi Android MikhPay Forwarder (MikhPay-Forwarder)**: Membuat aplikasi Android kustom berbasis Native Kotlin untuk mendengarkan notifikasi pembayaran (seperti GoPay Merchant, Dana, OVO, ShopeePartner, BCA Mobile) secara otomatis di background (`NotificationListenerService`) dan meneruskannya ke server MikhPay via Webhook JSON. Dilengkapi pengaturan URL Webhook, Secret API Key, Whitelist Package, dan Test Connection.
- **Kompatibilitas JSON Payload & Pengujian Webhook**: Memperbarui endpoint verifikasi [`qris_verify.php`](qris_verify.php) agar mendukung pembacaan input berformat `application/json` dari aplikasi Android, serta mengintegrasikan pemotong nominal `12345` sebagai tanda respons sukses koneksi pengujian (Test Webhook).
- **Logo Resmi Baru & Ikon Vektor Adaptif**: Mengintegrasikan logo resmi baru (`img/logo.png`) serta merancang ikon peluncur adaptif berbasis vektor XML di aplikasi Android untuk branding sistem MikhPay yang seragam dan profesional.
- **Signed Release Compilation**: Menambahkan konfigurasi penandatanganan build Gradle (`signingConfigs`) dan kunci lokal `mikhpay.jks` agar aplikasi terkompilasi langsung menjadi APK produksi resmi yang bertanda tangan.
- **Auto-Start & Stabilisasi Latar Belakang Android**: Menambahkan izin `REQUEST_IGNORE_BATTERY_OPTIMIZATIONS` dan indikator status pengabaian optimasi daya baterai di MainActivity untuk kestabilan background service 24/7. Menambahkan pula `BootReceiver` dengan izin `RECEIVE_BOOT_COMPLETED` agar aplikasi otomatis menyala kembali ketika HP dinyalakan ulang (restart).
- **Pengatur Regex Kustom & Riwayat Log Notifikasi Lokal**: Mengintegrasikan input Regex kustom dinamis untuk pencarian nominal, panel daftar riwayat log notifikasi visual di MainActivity (sukses/gagal/error), tombol "Simulasi Notifikasi" untuk pengujian end-to-end terintegrasi, dan respon getaran (haptic feedback) saat forward berhasil.
- **Dukungan Android 13+ & Kompatibilitas AGP 9**: Menambahkan penanganan izin runtime `POST_NOTIFICATIONS` untuk mendukung pengiriman notifikasi pada Android 13 ke atas (mengatasi masalah pemblokiran notifikasi sistem). Menstabilkan sinkronisasi Gradle dengan mematikan built-in Kotlin dan DSL baru AGP 9 (`android.builtInKotlin=false`, `android.newDsl=false`) demi kelancaran kompilasi.

### Dihapus
- **Midtrans Payment Gateway**: Menghapus total seluruh integrasi SDK Snap JavaScript, antarmuka checkout Midtrans UI overlay, pemanggil webhook (`notification.php`), serta konfigurasi kredensial *server key* Midtrans dari dalam basis kode proyek.

### Diubah
- **Redesain Modern Welcome Banner**: Merombak total tampilan banner sambutan (`.dash-welcome`) dengan desain modern bernuansa gradien dinamis yang mengikuti pengaturan warna aksen, efek glassmorphic capsule pada indikator status, badge pencapaian lunas/antrean bernuansa blur transparan, jam asinkron premium, serta visual terpadu yang berlaku konsisten baik di halaman MikhPay Billing maupun di Dashboard Sesi (`dashboard/home.php`).
- **Skema Warna Aksen Dinamis & Konversi PHP-RGB**: Mengintegrasikan logika PHP-RGB dinamis pada [headhtml.php](file:///d:/mikhmonv3ws/Mikhmon%20Server/mikhmon/include/headhtml.php) untuk meng-override variabel CSS tema utama (`--primary`, `--primary-dim`, `--primary-glow`, `--primary-hover`, `--border-hover`, `--info`, `--welcome-bg`) secara global di seluruh admin panel dengan tingkat kompatibilitas peramban yang tinggi (WebView Android ramah). Warna aksen otomatis diikuti oleh sidebar, tombol, serta gradien banner.
- **Rombak Kartu Metrik & Pendapatan Dashboard Sesi**: Menyelaraskan desain 3 kartu data (System Resources, Storage & Memory, dan Income) di halaman depan dashboard sesi dengan struktur rounded-card premium (radius 20px), bayangan melayang (hover lift `translateY(-3px)` + scaling ikon `1.08`), progress bar tebal mengikuti warna aksen, serta ikon rounded-square (52×52px) yang seragam.
- **Mekanisme POST-Redirect-GET (PRG) untuk Warna Aksen**: Menambahkan interceptor POST di bagian awal `admin.php` sebelum output HTML dirender untuk aksi penyimpanan pengaturan portal. Sistem melakukan HTTP Redirect instan setelah save berhasil agar warna aksen baru langsung dimuat di sidebar, menu aktif, dan tombol tanpa perlu refresh manual.
- **Overhaul Halaman Pengaturan Admin & Daftar Router**: Merombak halaman pengaturan admin (`sessions.php`) dengan tata letak kartu grid responsif (`.router-grid-container`) untuk daftar router, visual indikator status online/offline, metrik kinerja detail, serta menyematkan tombol toggle password bermata interaktif.
- **Overhaul Halaman Quick Print**: Merombak formulir Quick Print (`listquickprint.php`) ke tata letak berbasis CSS Grid dengan tinggi field input `48px`, border radius `12px`, penataan tombol aksi di bagian bawah, serta merapikan tabel daftar paket quick print menggunakan shadow dan tombol aksi mini.
- **Reposisi Elemen Navbar Kanan**: Menukar posisi Jam (Idle Timeout) dengan tombol Logout pada navbar atas (`include/menu.php`), menempatkan Jam di sebelah kiri dan tombol Logout di ujung paling kanan demi navigasi yang lebih intuitif.
- **Penyelarasan Style Status Payment Gateway Halaman Login**: Mengubah visual indikator "QRIS Mandiri Aktif" pada kartu info login (`include/login.php`) agar selaras dengan indikator status router, menggunakan warna hijau sukses (`#34d399`) dan ditambahkan ikon lingkaran status (`fa-circle`).

### Diperbaiki
- **Status Expired Transaksi Usang**: Memperbaiki logika penentuan status pada tabel Riwayat Transaksi (`pending_transactions.php`) di mana transaksi berstatus `pending` yang umurnya telah melebihi batas waktu pembayaran (5 menit/300 detik) kini secara otomatis di-render sebagai status **Expired** (badge abu-abu) dan dapat disaring dengan tepat menggunakan dropdown filter.
- **Perbaikan MIME Type di Windows**: Menambahkan arahan `AddType` pada `.htaccess` untuk memetakan berkas `.js` ke `application/javascript` secara eksplisit. Perbaikan ini mencegah pemblokiran pemuatan pustaka jQuery oleh browser akibat kebijakan `X-Content-Type-Options: nosniff` pada web server lokal Windows (seperti Mikhmon Server/Apache).
- **Pemuatan Library jQuery di Halaman Utama**: Memperbaiki eror konsol `$ is not defined' di halaman `frontpage.php` dengan memuat berkas lokal `js/jquery.min.js` secara benar sebelum menjalankan skrip AJAX pada formulir kontak/keluhan pelanggan.
- **Penyelarasan Posisi Tombol Aksi di Kartu Sesi**: Mengubah susunan tata letak tombol *Open*, *Edit*, dan *Delete* pada kartu sesi di halaman `sessions.php` menjadi grid 3-kolom yang presisi dan rata tengah, menyelaraskan posisi masing-masing tombol aksi tepat di bawah kolom metrik CPU Load, Active Users, dan Uptime.
- **Batalkan Transaksi QRIS (Sticky Overlay)**: Memperbaiki *bug* pada halaman *frontpage* di mana *overlay* pop-up pembayaran QRIS tidak mau tertutup ketika tombol "Batalkan" ditekan. Tombol telah direstrukturisasi agar melakukan muat ulang halaman penuh (*hard reload*) alih-alih sekadar lompat *hash fragment*, sekaligus mencabut sistem pengecekan riwayat usang (*Resume Flow*) peninggalan Midtrans.
- **Penyelamatan Variabel Global `$data` (`qris_verify.php`)**: Memperbaiki konflik variabel kritis di mana `$data` hasil pembacaan JSON transaksi menimpa variabel global `$data` sesi router dari database, menyebabkan error "Session tidak ditemukan". Variabel internal diubah menjadi `$transData`.
- **Pembersihan PHP Warning (`qris_verify.php`)**: Menghapus pemanggilan file non-eksisten `include/functions.php` yang memicu peringatan PHP. Peringatan tersebut sebelumnya mengotori respons API sehingga peramban gagal melakukan *parsing* JSON (*SyntaxError*). Pembuatan username acak dialihkan menggunakan fungsi bawaan `randNLC` jika tersedia.
- **Pemasangan Script `qrious.min.js` (`frontpage.php`)**: Memperbaiki masalah QR Code auto-login voucher yang kosong (putih polos) di halaman struk sukses karena library *qrious* tidak dimuat.
- **Pengecekan Status Router Real-Time di Halaman Sukses**: Memperbaiki status router yang keliru tampil "Offline" pada halaman struk voucher sukses dengan tetap menjalankan fungsi cek koneksi MikroTik secara *real-time*.
- **Resolusi Latar Belakang Abu-Abu Sub-Tab**: Mengatasi bug visual di mana panel sub-tab pengaturan (`pending_transactions.php`) mewarisi latar belakang abu-abu pekat bawaan body dengan memaksa elemen card, card-body, dan sub-tab menggunakan variabel latar belakang tema (`var(--bg-card)`).
- **Bug Stuck Loading Vouchers**: Memperbaiki syntax error berupa kurung kurawal penutup `}` yang hilang di bagian akhir `userbyprofile.php` yang menyebabkan peramban mengalami *stuck loading* saat mengakses halaman daftar voucher.
- **Penyelarasan Versi Admin Dashboard**: Memperbarui teks penanda versi hardcoded pada banner utama dashboard admin (`settings/pending_transactions.php`) agar sesuai dengan rilis MikhPay v2.0 terbaru.
- **Optimalisasi Pop-up QRIS Seluler**: Mengubah desain overlay pop-up modal QRIS menjadi berbasis *block layout* dengan *auto margin* dan *overflow scrolling* agar tidak terpotong di layar HP ber-viewport kecil (CNA).
- **Resolusi Konflik Transaksi NAT (Satu IP Publik)**: Mengubah parameter pendeteksi transaksi aktif unik dari basis alamat IP menjadi basis Browser Session ID (`session_id()`). Perbaikan ini mencegah perangkat berbeda (seperti PC dan HP) di bawah jaringan Wi-Fi lokal yang sama saling menimpa pesanan QRIS yang sama.
- **Akurasi Hitung Mundur Pembayaran (Timer Freeze Fix)**: Mengubah logika hitung mundur JavaScript dari sistem pengurangan manual (`setInterval`) menjadi kalkulasi berbasis waktu nyata (`Date.now()`). Ini menjamin sisa waktu pembayaran tidak terhenti/beku ketika pengguna meminimalkan peramban atau berpindah ke tab lain.
- **Verifikasi WebSocket QRIS Mandiri**: Mengintegrasikan kembali sistem notifikasi real-time WebSocket (`triggerWebSocketPaidEvent`) pada endpoint verifikasi [`qris_verify.php`](qris_verify.php). Browser pelanggan akan langsung ter-refresh instan saat pembayaran berhasil dikonfirmasi.
- **Integrasi Inisialisasi WebSocket Client**: Memperbaiki pemanggilan fungsi client-side di [`frontpage.php`](frontpage.php) dengan mengaktifkan langganan event Pusher (`initWebSocketConnection`) untuk menyambungkan koneksi socket peramban pelanggan ke Pusher/Soketi.
- **Sinkronisasi Ambang Batas Pemulihan Transaksi**: Memperbaiki pemulihan transaksi aktif pending di [`frontpage.php`](frontpage.php) dengan menyelaraskan ambang batas kadaluwarsa dari 900 detik (15 menit) menjadi 300 detik (5 menit) demi mencegah loop modal kedaluwarsa instan pada browser pelanggan.
- **Pemicu On-Login Script MikroTik (Prefiks `vc-`)**: Menambahkan prefiks `vc-` pada komentar transaksi voucher QRIS agar skrip `On-Login` di profil MikroTik mendeteksinya sebagai voucher resmi, mencatat riwayat penjualan harian di Mikhmon, dan mengaktifkan scheduler pembatasan masa aktif secara otomatis.
- **Penyelarasan Zona Waktu Dasbor & API**: Menyetel zona waktu default PHP ke `Asia/Jakarta` (WIB) pada berkas dasbor admin, callback QRIS, dan cron retry agar jam pencatatan lunas pada dasbor web sinkron dengan jam lokal pada log MikroTik.
- **Kunci Posisi Scroll pada Auto-Refresh Tabel**: Menambahkan logika penyimpanan dan pemulihan posisi scroll peramban (*window*) serta elemen kontainer tabel (*.overflow*) di dalam fungsi AJAX `safeLoad()`. Perbaikan ini mencegah layar dan tabel melompat kembali ke atas secara mengganggu setiap kali daftar pengguna aktif (Hotspot Active) diperbarui secara otomatis.
- **Optimalisasi Tampilan Mobile & Layout Responsif**: Memperbaiki tata letak responsive tabel transaksi dan tombol aksi pada form tambah & generate user agar tidak bertumpuk/overlap, serta memulihkan tinggi dropdown filter select profile & comment yang gepeng/tipis di browser mobile WebKit.
- **Redesain Kartu Readme Sidebar**: Merombak tampilan readme sidebar di menu Add & Edit Profile menggunakan kartu modern bergaya premium dengan padding, bayangan, dan info box bertanda ikon informasi yang konsisten.
- **Form Kontrol Aksesibilitas**: Memperbaiki label & input ID mismatches di form tambah & generate user untuk menyelesaikan peringatan Chrome DevTools serta meningkatkan performa auto-fill peramban.

### Keamanan
- **Proteksi Berkas Transaksi via PHP Encapsulation**: Mengubah ekstensi penyimpanan berkas transaksi dari `.json` menjadi `.php` (`trans-*.php`) yang dilindungi header `403 Forbidden` di baris pertama. Ini mencegah unduhan langsung berkas transaksi berisi kode voucher secara ilegal pada web server Nginx/Apache.
- **Pencegahan Directory Listing Nginx**: Menambahkan berkas `index.php` berproteksi 403 di dalam direktori sensitif (`voucher/`, `data/`, dan `logs/`) untuk menutup celah keamanan perayapan folder (*folder traversal*).
- **HTTP Security Headers di .htaccess**: Menambahkan header keamanan standar industri (`X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, dan `X-XSS-Protection: 1; mode=block`) untuk mencegah serangan Clickjacking, MIME sniffing, dan Cross-Site Scripting (XSS).
- **Sanitasi Output Cegah Stored XSS**: Mengimplementasikan fungsi sanitasi `htmlspecialchars()` dan `urlencode()` secara ketat pada variabel-variabel dinamis keluaran MikroTik API dan database di halaman daftar user (`users.php`), detail user (`userbyname.php`), daftar profile (`userprofile.php`), detail edit profile (`userprofilebyname.php`), serta form pengaturan sesi (`settings.php`) guna menutup celah injeksi script (Stored XSS).


## [MikhPay v2.0] - 2026-06-25

### Rebranding
- **Rebranding Global**: Mengubah seluruh nama aplikasi dan referensi teks dari "MikhTrans" menjadi "MikhPay" di seluruh kode sumber, pengaturan, dan dokumentasi.

---

## [MikhPay v1.8] - 2026-06-21

### Keamanan / Pengerasan Sistem
- **Proteksi Brute-Force Login Admin**: Membatasi kegagalan percobaan login administrator maksimal 5 kali dalam waktu 10 menit per alamat IP di `admin.php` menggunakan database rate-limit terisolasi untuk melindungi sistem dari serangan menebak kata sandi.
- **Konfigurasi Lingkungan Aman `.env.php`**: Mengamankan penyimpanan variabel lingkungan dengan memigrasikan `.env` ke `.env.php` lengkap dengan tag PHP penolak akses (`exit;`), sehingga melindungi kunci rahasia dari kebocoran teks polos pada web server non-Apache (seperti Nginx, IIS, dan Caddy).
- **Verifikasi Status Ganda Midtrans**: Webhook handler (`notification.php`) kini melakukan verifikasi ganda (Dual-Check Verification) dengan menanyakan langsung status transaksi secara *asynchronous server-to-server* ke API Midtrans sebelum memproses pembuatan voucher di MikroTik.
- **Pembersihan Cache Logout**: Menambahkan pembersihan total cache peramban (`localStorage` & `sessionStorage` terkait data transaksi dan sesi) saat administrator menekan tombol logout.

### Diperbaiki
- **Layout Tabel Mobile**: Memperbaiki pemotongan tampilan baris pada tabel data standar (`table-bordered`) dan tabel log aktivitas Hotspot (`card-table-modern`) di perangkat seluler dengan mengecualikan tabel data dari skema penumpukan paksa (form stacking) dan menambahkan dukungan scroll horizontal.
- **ReferenceError safeLoad()**: Memperbaiki masalah gagalnya sistem memuat ulang (auto-refresh) tabel data secara asinkron di luar halaman Dashboard akibat deklarasi fungsi pembantu `safeLoad()` yang sebelumnya secara keliru terisolasi di dalam blok kondisional halaman utama. Fungsi kini telah ditarik ke scope global `index.php` dan tersedia di seluruh penjuru aplikasi.
- **Layout Welcome Banner Mobile**: Menyelaraskan teks waktu dan tanggal pada *banner* selamat datang (Dashboard) agar rata kiri dengan menyetel ulang aturan flexbox (`align-items: flex-start`) pada tampilan seluler, mencegah teks waktu tampil mengambang di tengah layar.
- **SyntaxError JSON.parse (Traffic Monitor)**: Memperbaiki kemunculan error konsol merah beruntun (`Unexpected token '<'`) pada grafik pantauan lalu lintas (Traffic Monitor) dan dasbor yang terjadi ketika sesi login admin telah kedaluwarsa. Sistem kini menangkap kegagalan *parsing* secara halus (`try-catch`) saat AJAX secara tak sengaja memuat halaman login HTML, mencegah *crash* pada *script* di peramban pengguna.
- **TypeError DOM Reference (Halaman Login)**: Memperbaiki *error javascript* (`Cannot read properties of null`) yang muncul di halaman *login* karena *script* UI (`mikhmon-ui.min.js` dan `mikhmon.js`) mencoba mengakses elemen antarmuka (*sidebar toggle*, penanda waktu sesi) yang tidak ada di halaman tersebut. Pengecekan elemen (*null check*) telah ditambahkan.
- **Error 404 GitHub Update Checker**: Menghapus *script* bawaan pengecek pembaruan (Update Checker) di halaman pengaturan Sesi (Sessions). *Script* lama tersebut mencoba memuat data `version.txt` dari repositori GitHub Mikhmonv3 versi orisinal yang saat ini sudah tidak tersedia, sehingga selalu menyebabkan *error* 404 *Not Found* di konsol peramban. Fitur ini tidak lagi relevan untuk versi *fork* MikhPay.
- **Toggle Tema Macet di Dashboard**: Memperbaiki isu di mana mengubah tema (gelap/terang) atau bahasa saat berada di halaman *Dashboard* menyebabkan antarmuka macet dengan pesan `Loading theme...` yang tidak berkesudahan. Ini disebabkan karena proses *background* (AJAX) secara tak sengaja ikut memuat seluruh halaman *Dashboard* ke dalam *buffer*, sehingga menyebabkan konflik *script*. Mekanisme penggantian tema (`settheme.php`) dan bahasa (`setlang.php`) kini secara eksplisit menghentikan *rendering* halaman setelah tema berhasil diubah (`exit;`), memastikan peramban selalu berhasil di-*refresh*.

---

## [MikhPay v1.7] - 2026-06-21

### Keamanan / Pengerasan Sistem
- **Session Fixation Protection**: Mengintegrasikan `session_regenerate_id(true)` secara dinamis pada saat login admin berhasil untuk mencegah pembajakan sesi.
- **Session Cookie Hardening**: Mengamankan parameter `session_start()` di semua entry point (`admin.php`, `frontpage.php`, `index.php`, `include/csrf.php`) dengan mengonfigurasi `HttpOnly`, `SameSite=Lax`, `use_only_cookies`, dan `Secure` dinamis yang menyesuaikan diri otomatis pada server lokal (HTTP non-SSL).
- **Otentikasi Header API Key**: Menambahkan dukungan otentikasi via header HTTP `X-API-Key` dan `x-api-key` pada modul cron web (`process/cron_retry.php`) dengan tetap menyediakan fallback aman ke query parameter `api_key` untuk kompatibilitas ke belakang.
- **Webhook Rate Limiting**: Menerapkan rate limiter tangguh (maksimal 60 request per menit per alamat IP) menggunakan pencatatan terenkripsi dengan *file locking* (`flock`) pada Midtrans webhook handler (`notification.php`) guna menangkal serangan Denial of Service (DoS).

---

## [MikhPay v1.6] - 2026-06-21

### Ditambahkan
- **Riwayat Pembelian Lokal (localStorage)**: Menambahkan kontainer riwayat voucher pembelian terakhir pelanggan yang terintegrasi di atas daftar paket produk, lengkap dengan tombol salin andal, status paket, dan tombol auto-connect.
- **Tombol Hubungi WhatsApp Admin**: Tombol bantuan berwarna hijau khas WhatsApp dengan pesan template otomatis terisi Order ID dan detail transaksi ketika pelanggan mengalami kendala router offline selama pembayaran.
- **Keandalan Tombol Salin Fallback**: Menyediakan fungsi salin teks fallback menggunakan elemen temporary textarea di frontpage untuk menjamin tombol salin 100% berfungsi di in-app browser HP pelanggan di bawah protokol non-HTTPS (HTTP).
- **Checkout Loading State (Spinner)**: Memberikan umpan balik loading dan melumpuhkan (disable) tombol beli seketika setelah formulir disubmit untuk mencegah checkout ganda.
- **Panduan QR Code Sukses**: Keterangan instruksi berbahasa Indonesia untuk scan QR Code di halaman sukses.

---

## [MikhPay v1.5] - 2026-06-21

### Ditambahkan
- **QR Code Voucher Offline (QRious)**: Integrasi pustaka Javascript QRious (`js/qrious.min.js`) pada halaman sukses portal pelanggan (`frontpage.php`). QR Code secara otomatis di-render secara *client-side* (offline-compatible) mengarah ke URL auto-login hotspot (jika DNS name aktif) atau ke kode voucher, diposisikan secara berdampingan (*side-by-side flex layout*) dengan kode voucher teks biasa.
- **Filter Status Riwayat Transaksi**: Ditambahkan dropdown filter status transaksi pada tab Riwayat Transaksi admin panel (`pending_transactions.php`) untuk menyaring baris tabel secara instan berdasarkan status (Semua, Lunas/Success, Pending, Gagal/Expired) menggunakan filter DOM Javascript *client-side* tanpa reload halaman.

### Diperbaiki / Keamanan
- **SSL Peer Verification**: Mengaktifkan kembali verifikasi sertifikat SSL (`verify_peer => true` dan `verify_peer_name => true`) pada koneksi API Midtrans dan integrasi Telegram Bot untuk mencegah serangan *Man-in-the-Middle* (MITM).
- **display_errors Dimatikan**: Mengubah `ini_set('display_errors', 0)` pada portal pelanggan (`frontpage.php`) dan webhook handler (`notification.php`) untuk menghentikan kebocoran stack trace/path internal server pada environment produksi.
- **Verifikasi IP Webhook Midtrans**: Menambahkan validasi alamat IP pengirim webhook Midtrans (`REMOTE_ADDR`) berbasis whitelist prefix IP resmi Midtrans di `notification.php` untuk environment produksi.
- **Validasi Parameter Retry**: Menerapkan validasi strict regex (`/^[a-zA-Z0-9\-]+$/`) dan validasi realpath pada parameter POST `order_id` di `pending_transactions.php` untuk mencegah serangan directory traversal.

---

## [MikhPay v1.4] - 2026-06-21

### Ditambahkan
- **Welcome Status Banner & Stats**: Banner `.dash-welcome` bernuansa gradient biru-ungu di bagian atas menu Antrean Webhook untuk menyajikan status bot Telegram, jumlah antrean, jumlah transaksi sukses, dan total omzet nominal secara dinamis.
- **Desain Tab Modern & Ikonik**: Navigasi tab panel dilengkapi dengan ikon FontAwesome pada masing-masing tombol dan aksen warna active/hover adaptif sesuai CSS variable (`--primary`, `--primary-glow`).
- **Visualisasi Grafik Penjualan Dinamis**: Integrasi Chart.js di tab Analitik Penjualan yang adaptif membaca computed CSS variable `--primary` untuk sinkronisasi warna chart otomatis saat tema admin diubah.
- **Pemisahan Tombol Simpan Pengaturan**: Menambahkan tombol simpan spesifik di masing-masing form pengaturan (Telegram Bot, Portal Pelanggan, Retensi Log) untuk fungsionalitas simpan terpisah yang lebih intuitif.

### Diubah
- **Penyelarasan Tata Letak Berdampingan (Side-by-Side Flex Layout)**: Menggunakan custom flexbox (`.row-flex` dan `.col-flex-6`) berbasis `box-sizing: border-box` di tab Pengaturan & Backup agar kolom konfigurasi seimbang, terbagi merata 50/50 secara sejajar di desktop, dan responsif menumpuk di perangkat seluler.

### Diperbaiki
- **Kebocoran Background Abu-Abu Tab Panel**: Menambahkan aturan override `.tab-panel.active { background: transparent !important; border-radius: 0 !important; }` guna mematikan pewarisan gaya latar belakang abu-abu dan border-radius dari kelas `.active` global bawaan tema Mikhmon.
- **Penyelarasan Tabel**: Membungkus tabel antrean tertunda dan riwayat transaksi sukses menggunakan container `.overflow` dengan border radius `12px` dan scrollbar kustom.
- **Tampilan Log Hotspot Mobile**: Menghidupkan kembali visibilitas kolom nama pengguna/kode voucher hotspot serta kolom status aktivitas pada tampilan mobile (mencegah kolom mengecil ke 0px akibat flexbox shrink dengan `min-width: 70px`, serta menolak pewarisan lebar 100% dari layout form-tabel default dengan `width: auto` yang sebelumnya mendorong kolom status keluar dari batas kanan layar).
- **Tata Letak Responsif Antrean Webhook**: Menyelaraskan tab navigasi pada halaman Antrean Webhook agar dapat di-scroll secara horizontal (`overflow-x: auto; white-space: nowrap;`) pada perangkat seluler alih-alih berantakan/wrap vertikal, serta mengoptimalkan padding dan arah flexbox welcome banner untuk layar kecil.

---

## [MikhPay v1.3] - 2026-06-21

### Ditambahkan
- **Notifikasi Telegram Bot (Admin Alert)**: Pengiriman notifikasi real-time instan ke admin via Telegram jika ada transaksi lunas Midtrans namun pembuatan voucher di MikroTik tertunda (`paid_pending_generate`) akibat router offline.
- **Sistem Backup Data Hibrida (ZIP & TAR)**: Fitur "Buat & Unduh Backup" pada halaman admin untuk mencadangkan berkas sensitif (`.env`, `data/database.php`, dan semua log transaksi `voucher/*.json`). Menggunakan kompresi `.zip` jika ekstensi PHP `ZipArchive` terpasang, dengan fallback otomatis ke arsip `.tar` menggunakan generator ustar murni (pure PHP) jika modul ZIP tidak tersedia di server.
- **Tab Pengaturan & Backup**: Panel baru di halaman Antrean Webhook (`settings/pending_transactions.php`) untuk mengelola kredensial Telegram Bot (Bot Token & Chat ID), melakukan pengujian pengiriman notifikasi, dan mengunduh cadangan data.

---

## [MikhPay v1.2] - 2026-06-21

### Ditambahkan
- **Antrean Webhook (Resilience Queue)**: Menyimpan transaksi dengan status `paid_pending_generate` jika router offline sewaktu webhook Midtrans melacak pelunasan. Ditambahkan tombol "Generate/Retry" di admin panel dan informasi error yang ramah di portal frontpage.
- **REST API Rate Limiting**: Membatasi laju request ke `api.php` hingga 30 request/menit/IP menggunakan pembacaan file cache `data/rate_limit.json` yang terproteksi file lock.
- **Dashboard Ringkasan Multi-Router**: Mengubah halaman daftar sesi di `sessions.php` menjadi grid visual interaktif yang menampilkan status online, CPU, uptime, dan jumlah user aktif yang dimuat secara asinkron (AJAX) secara paralel untuk tiap router.

---

## [MikhPay v1.1] - 2026-06-21

### Diubah
- **Pembersihan Kode Native PHP 8.2 (Depresiasi PHP 5.4)**: Menghapus seluruh polyfill kompatibilitas PHP versi lama (`hash_equals`, `password_hash`, `password_verify`) dan memfaktorkan ulang kode pada `include/csrf.php` serta `lib/routeros_api.class.php` agar memanfaatkan fungsi bawaan PHP 8.2+ secara langsung (seperti `random_bytes` untuk generate IV dan token CSRF).

### Dihapus
- **Binary PHP 5.4 Lama**: Menghapus folder cadangan `php_backup/` (PHP 5.4.17) secara permanen dari disk lokal untuk menyelesaikan migrasi penuh ke arsitektur PHP 8.2 modern.

---

## [MikhPay v1.0] - 2026-06-21

### Ditambahkan
- **Proteksi CSRF (Cross-Site Request Forgery)**: Menambahkan helper `include/csrf.php` dengan token per-sesi yang memproteksi seluruh form POST kritis (login admin, pembelian voucher frontpage) dari serangan CSRF.
- **Session Timeout Auto-Logout (30 Menit)**: Sesi admin otomatis kedaluwarsa setelah 30 menit tanpa aktivitas, meningkatkan keamanan panel admin pada perangkat bersama.
- **Enkripsi Kredensial AES-256-CBC**: Mengupgrade metode enkripsi kredensial router MikroTik di `data/database.php` menggunakan OpenSSL AES-256-CBC dengan `ENCRYPTION_KEY` dinamis dari berkas `.env` (dilengkapi fallback otomatis backward-compatible ke skema XOR lama).
- **Indikator Live Sync Status**: Menambahkan status koneksi realtime (`Connected`, `Syncing...`, `Offline`) dengan indikator dot berwarna dan animasi denyut (*pulsing dot*) di welcome banner dashboard utama untuk memantau status sinkronisasi dengan API MikroTik secara langsung.
- **Tema Overrides Dark Mode Global**: Menambahkan stylesheet kustom `css/modern-override.css` yang secara paksa menerapkan desain bertema gelap (Dark Mode Only) yang modern, premium, dan konsisten di seluruh halaman admin panel Mikhmon (sidebar, navbar, tabel, form, input, tombol, font).
- **Penyimpanan Database JSON Terstruktur**: Mengganti penyimpanan `config.php` yang rentan rusak dengan file database JSON terenkripsi/terlindungi (`data/database.json`) menggunakan mekanisme lock file (`flock`) untuk mencegah korupsi data saat akses simultan.
- **Arsitektur MVC & Autoloading**: Implementasi model OOP (`RouterSession` dan `AppSettings` di bawah namespace `App\Models`) dengan PSR-4 autoloader internal di `include/autoload.php`.
- **Skeleton Loading & Sukses Payment (Portal Pelanggan)**: Skeleton loading `.skeleton-card` glassmorphic shimmer animation saat menunggu status transaksi, notifikasi copy toast `#copyToast` dengan CSS transition, dan pulse animation pada CTA button.
- **Areaspline Bandwidth Charts**: Modifikasi grafik Highcharts dashboard (`home.php` & `trafficmonitor.php`) menjadi smooth spline curve dengan fill gradient warna (indigo/emerald ke transparan).
- **Dark/Light Mode Toggle Switch**: Menambahkan tombol switch (sun & moon icon) di navbar kanan yang terintegrasi ke switch theme otomatis.
- **Status Dot, Checkout Stepper, & Layout Switcher (Portal Pelanggan)**: Menambahkan indikator status online/offline berdenyut pada logo header, progress bar checkout stepper wizard (Pilih -> Bayar -> Hubungkan), dan tombol view switcher (Grid vs Carousel) dengan CSS Scroll Snap dan penyimpanan state di `localStorage`.
- **Sparkline Canvas & Badge Log Berwarna (Admin Dashboard)**: Grafik sparkline real-time berbasis HTML5 Canvas untuk melacak penggunaan CPU & Memory secara visual saat polling data, serta pewarnaan badge otomatis (`getLogBadge()`) untuk memetakan level log hotspot (Info, Warning, Error, System, User, Login/Logout) dengan badge tag berwarna.
- **Anti-Crawler/Anti-Indexing (SEO)**: Menambahkan robots.txt global, meta tag noindex pada halaman depan dan admin, serta pengaturan header X-Robots-Tag pada `.htaccess` untuk mencegah perayapan dan pengindeksan oleh search engine.
- **Proteksi Keamanan (.htaccess Root)**: Menambahkan berkas `.htaccess` utama untuk memblokir akses HTTP langsung ke berkas `.env`, `.git`, dan `.gitignore` di server Apache.
- **Diagram Pendapatan Bulanan (12 Bulan)**: Menambahkan diagram batang interaktif kustom berbasis Highcharts pada dashboard admin (`home.php`) yang menyajikan total pendapatan dan volume voucher terjual secara historis selama 12 bulan terakhir melalui pemrosesan transaksi yang dimuat secara asinkron dari API endpoint `dashboard/income_chart.php`.
- **Integrasi WebSockets (Pusher & Soketi)**: Dukungan notifikasi real-time instan ketika pembayaran QRIS/VA lunas, sehingga pengguna langsung mendapatkan voucher tanpa delay.
- **Sistem Fallback Polling Hybrid**: Jika koneksi WebSocket gagal terhubung dalam 5 detik, sistem otomatis mendegradasi layanan ke HTTP Polling berkala (setiap 3 detik) agar transaksi tetap aman.
- **Pemisahan Berkas Lingkungan (.env)**: Migrasi kunci API eksternal (Midtrans, WebSocket) dari kode program utama ke berkas `.env` di root direktori untuk keamanan maksimal.
- **Isolasi Konfigurasi (`env_config.php`)**: Memindahkan deklarasi variabel dinamis dari `config.php` ke `include/env_config.php` untuk mencegah kerusakan parsing sesi router di Web Admin Panel Mikhmon.
- **Sistem Log Aplikasi Terstruktur**: Fungsi `writeAppLog()` ditambahkan untuk mencatat error/warning penting seputar transaksi dan otentikasi di file `logs/error.log`.
- **Keamanan Berkas Transaksi**: File `.htaccess` otomatis dibuat di folder `voucher/` dan `logs/` untuk memblokir akses HTTP langsung dari luar (`Deny from all`).

### Diubah
- **Hashing Password Admin (bcrypt)**: Migrasi penyimpanan password admin dari skema base64/XOR ke bcrypt (`password_hash()` / `password_verify()`). Password lama di-upgrade otomatis saat login sukses pertama kali tanpa intervensi manual.
- **Validasi Sesi & Perbaikan Redirect Loop**: Memperbaiki masalah loop redireksi tak terbatas pada halaman login admin dengan hanya melakukan validasi parameter `$_GET['session']` di `readcfg.php` ketika parameter sesi tersebut tidak kosong, serta menyembunyikan PHP notices saat sesi tidak valid.
- **Konsolidasi Koneksi Router (Selling Report)**: Mengurangi 5x panggilan `$API->connect()` menjadi 1x koneksi tunggal di `report/selling.php`, serta menerapkan filter `.proplist` pada query `/system/script/print` untuk memangkas payload data.
- **Cache Profil Hotspot (Frontpage)**: Menambahkan file-based cache dengan TTL 5 menit untuk daftar profil paket voucher di halaman pelanggan (`frontpage.php`), mengurangi koneksi TCP ke router MikroTik pada setiap kunjungan halaman publik.
- **Optimasi Query Resource & System Clock**: Menghapus query `/system/clock/print` dari pemroses AJAX reloads (`aload.php`) karena banner jam terupdate secara mandiri di sisi client via JavaScript, serta menerapkan filter `.proplist` pada query `/system/resource/print` di dashboard (`home.php` & `aload.php`) untuk membatasi payload data hanya pada field yang digunakan.
- **Caching Info Routerboard**: Mengimplementasikan session-level caching untuk query `/system/routerboard/print` di dashboard dan pemroses AJAX (`aload.php`), memangkas ribuan request API tak perlu ke router.
- **Desain Dropdown Select Modern**: Memperbarui class `.dropd` pada stylesheet kustom untuk memberikan desain dropdown pilihan interface (*select inputs*) yang modern, premium, dan serasi dengan tema gelap TailAdmin.
- **Pembersihan Query Redundan & Optimasi Payload MikroTik**: Menghilangkan query `count-only` tambahan yang tidak perlu pada menu User Aktif dan Users List (jumlah baris dihitung secara lokal di PHP via `count()`), serta menerapkan filter `.proplist` pada query logs and user lists ke router untuk hanya memuat properti data yang digunakan saja (mengurangi ukuran payload data router hingga 70% dan memangkas waktu load halaman).
- **Desain Premium Dashboard & Layout Admin (Dark Mode Only)**: Mengubah total layout visual panel admin dengan gaya gelap premium, font Plus Jakarta Sans, card bergaya glassmorphism, spasi baris tabel yang renggang, tombol minimalis bershadow, input field bulat dengan focus-ring, serta menyembunyikan tombol pemilih tema agar tampilan konsisten gelap.
- **Desain Premium Dashboard Admin**: Merombak tampilan dashboard admin (`home.php`) dengan desain card modern, border tipis, bayangan lembut, font Plus Jakarta Sans, ikon bergaya lingkaran minimalis, serta penyesuaian otomatis warna background, border, dan teks yang beradaptasi secara dinamis ke tema aktif (Dark, Light, dll.) menggunakan CSS Variables.
- **Desain Premium 2-Panel Login (Admin)**: Merombak total tampilan login panel admin (`login.php`) menggunakan struktur 2-panel modern (panel visual info/branding di sisi kiri dengan efek blob & panel form interaktif di sisi kanan), font premium Plus Jakarta Sans, tombol input minimalis dengan ikon, eye-toggle untuk visibilitas password, serta layout responsive-collapse di mobile.
- **De-obfuscation Total Kode JavaScript**: Refaktor dan konversi seluruh script inline yang sebelumnya disamarkan (obfuscated) dengan array hex menjadi kode JavaScript/jQuery modern yang bersih, efisien, dan mudah dipelihara.
- **Penghapusan Proteksi DRM Logo/Brand**: Menghapus script validasi paksa innerHTML `#brand` (`You destroy MIKHMON`) agar visual dashboard dapat disesuaikan secara bebas untuk branding modern MikhPay.
- **Card-Based Log Feed**: Mengubah layout log hotspot dashboard dari tabel kaku menjadi daftar log card modern dengan shadow, margin lembut, dan transisi hover.
- **Floating Labels (Settings & Sessions)**: Form input settings dan sessions admin menggunakan pola floating label modern yang bergerak halus ke atas disertai focus-ring.
- **Penghapusan Data Sensitif Pribadi**: Mengganti data email, nomor WhatsApp, dan alamat kantor riil dalam berkas `frontpage.php` dan `composer.json` dengan data dummy demi menjaga privasi di repositori publik.
- **Pelacakan Berkas config.php**: Mengeluarkan `/include/config.php` dari daftar `.gitignore` dan menyertakannya di git agar sistem langsung dapat membaca database sesaat setelah dideploy tanpa manual rename berkas `.example`.
- **Rombak Tampilan Hotspot Log**: Merombak total daftar log hotspot dari tampilan bergaya card kaku menjadi daftar linier bertema *activity feed* yang bersih, borderless, dan hemat ruang. Mengubah tampilan waktu secara bertumpuk (Stacked Date & Time) dan mengelompokkan detail pengguna serta alamat IP secara vertikal agar tidak terpotong pada layar kecil.
- **Standardisasi Kartu Profil Voucher**: Merombak tampilan menu Vouchers (`userbyprofile.php`) dari warna latar belakang acak (*random color flash*) yang mengganggu menjadi kartu-kartu premium yang seragam menggunakan CSS Variable, lengkap dengan transisi hover bersinar (*primary glow*) dan ikon tiket modern yang disesuaikan secara dinamis di semua variasi tema.
- **Desain Premium Light Theme**: Antarmuka halaman depan diubah sepenuhnya dengan tema terang premium berbasis HSL (Soft whites, slate text, indigo & emerald accents).
- **Mobile Navigation Bar**: Ditambahkan bilah navigasi statis di bagian bawah (Bottom Nav) pada perangkat mobile dengan highlight otomatis tab aktif berdasarkan posisi scroll.
- **Peningkatan Idempotensi Webhook**: Refaktor file `notification.php` agar dapat mendeteksi pembayaran ganda (idempoten) dan langsung mengembalikan HTTP 200 tanpa memproses ulang/menerbitkan voucher baru.
- **Auto Cleanup Log**: Penghapusan otomatis file log transaksi usang (> 2 hari) dengan mekanisme acak (probabilitas 5% saat halaman dimuat).

### Diperbaiki
- **Penanganan Inaktivitas Tab Browser (Visibility API)**: Menghubungkan Page Visibility API pada dashboard utama dan halaman pemantau traffic real-time (`traffic/trafficmonitor.php`) agar otomatis menjeda (*pause*) polling/refresh ke router saat tab browser berada di background, lalu melanjutkan (*resume*) secara instan ketika tab kembali aktif, menghemat beban CPU MikroTik dan server.
- **Eror Disappearing & Invisible Cards**: Memperbaiki layout flexbox untuk kartu pendapatan di HP agar tidak tergencet/hilang, serta memulihkan visibilitas kartu sesi aktif di Router List dengan menstandardisasi warna teks dan latar belakang kartu sesuai variabel tema aktif.
- **Visual Flicker Polling Dashboard**: Sinkronisasi template markup AJAX `dashboard/aload.php` untuk widget status resource (`#r_1`) dan overview hotspot (`#r_2`) agar identik dengan `dashboard/home.php`, sehingga mencegah kedipan (flicker) visual ke template lama saat polling data otomatis berjalan.
- **Akses Forbidden Cetak/Lihat Voucher**: Memperbaiki masalah `403 Forbidden` saat mencoba mengakses cetak/lihat voucher hotspot (`print.php` & `vpreview.php`) di halaman settings, dengan memperbarui aturan keamanan di `voucher/.htaccess` agar hanya memblokir file transaksi `*.json` dan tetap mengizinkan eksekusi file PHP.
- **Eror Dropdown Sesi (Voucher Hotspot)**: Memperbaiki error pada dropdown pemilih sesi di navbar (`menu.php`) yang menampilkan variabel internal PHP dari file `config.php` alih-alih nama sesi router yang terdaftar, dengan mengalihkan loop untuk langsung membaca key dari array `$data` hasil query database.
- **Eror Daftar Sesi (Router List)**: Memperbaiki kesalahan parsing naif di `sessions.php` yang sebelumnya membaca parameter konfigurasi eksternal sebagai sesi router aktif dengan merutekan manajemen sesi langsung via database model.
- **Kerentanan Keamanan XSS/DOM Injection**: Memperbaiki alert code scanning GitHub Advanced Security pada `mikhmon.js` dengan mengubah fungsi manipulasi DOM `.html(n)` menjadi `.text(n)` yang lebih aman dari potensi manipulasi HTML tak tepercaya.
- **Kompatibilitas putenv() Nonaktif**: Penyesuaian pemuatan berkas `.env` di `env_config.php` dan `config.php.example` dengan mengecek ketersediaan fungsi `putenv()` serta membuat fungsi pembantu `mikhmonEnv()` sebagai fallback ke `$_ENV`/`$_SERVER` agar kompatibel di semua VPS.
- **Infinite Redirect Loop (Settings)**: Memperbaiki loop redirect tanpa henti di `settings/settings.php` dengan menambahkan fungsi `exit;` setelah redirect JavaScript serta menetapkan nilai mata uang default jika kosong.
- **Disappearing Income Card Bug**: Menyelesaikan bug di mana kartu pendapatan atas (Income card) mendadak hilang dari layar setiap 10 detik saat AJAX polling system resource terpicu. Solusi dilakukan dengan memisahkan penampung target update `#r_1` menggunakan CSS `display: contents;` sehingga kartu Pendapatan (`#r_4`) tetap menjadi sibling sejajar tanpa ikut terhapus atau tertimpa oleh response `aload.php`.
- **Theme Toggle Skewed Background Bug**: Memperbaiki distorsi latar belakang miring (jajaran genjang) pada tombol pemilih tema di navbar saat kursor diarahkan (hover), dengan mengisolasi transformasi rotasi 15 derajat secara khusus pada elemen ikon `<i>` alih-alih seluruh kontainer tombol `<a>`.
- **Teks Input & Ikon Mata Tumpang Tindih (Login Page)**: Memperbaiki masalah di mana ikon pengguna/gembok bertumpang tindih dengan teks placeholder akibat konflik spesifisitas CSS padding, serta menengahkan posisi ikon mata kata sandi secara vertikal (`top: 50%`, `transform: translateY(-50%)`) agar sejajar simetris di sisi kanan input.
- **Layout Overflow di HP**: Perbaikan CSS grid layout 1 kolom pada mobile view agar card paket internet tidak melebar melebihi layar.
- **Tag PHP Hilang**: Memulihkan tag pembuka `<?php` pada file `include/config.php` yang sempat terhapus.
- **Kompatibilitas Tanggal RouterOS v7.10+**: Penanganan perubahan format tanggal RouterOS dari `mmm/dd/yyyy` ke `yyyy-mm-dd` pada skrip profile hotspot `on-login` dan monitoring scheduler kedaluwarsa agar masa aktif voucher berfungsi sempurna di versi RouterOS baru maupun lama.

### Dihapus
- **Berkas Migrasi SQL/JSON Usang**: Menghapus file migrasi lawas yang tidak digunakan lagi (`system/migrate.php`, `system/migrate_v2.php`, `system/migrate_v3.php`) untuk merapikan struktur berkas proyek.
- **Berkas Sisa Tidak Terpakai**: Menghapus berkas `.profile` (chmod script yang tidak sesuai), `_config.yml` (konfigurasi Jekyll GitHub Pages milik penulis asli), dan `verson.txt` (berkas teks versi duplikat dengan nama typo) yang tidak dibaca oleh aplikasi dan tidak berkaitan dengan fungsionalitas MikhPay.
