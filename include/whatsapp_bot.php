<?php
/**
 * Bot WhatsApp pemesanan voucher MikhPay (opsional, default MATI).
 *
 * PERINGATAN: fitur ini memakai jalur TIDAK RESMI (library Baileys,
 * program Node kecil di whatsapp-bridge/ yang meniru WhatsApp Web).
 * Nomor WhatsApp yang dipakai bisa dibanned permanen oleh WhatsApp.
 * Gunakan nomor khusus bot, bukan nomor utama/pribadi. Risiko banned
 * sepenuhnya ditanggung pengguna; MikhPay tidak bertanggung jawab.
 * Admin wajib menyetujui peringatan ini di menu "Aplikasi WhatsApp"
 * sebelum fitur bisa diaktifkan.
 *
 * Generik untuk semua instalasi: tidak ada domain/nomor/token yang
 * di-hardcode. Token jembatan dibuat dari menu admin, hanya hash-nya
 * yang disimpan, dan hanya ditampilkan sekali saat dibuat.
 *
 * Alur sama dengan bot Telegram: chat masuk -> daftar paket -> pilih
 * paket -> pesanan nominal unik (mikhpay_tg_create_order, jalur order
 * bersama) -> QRIS -> settlement jalur yang sudah ada -> kode voucher
 * diantrekan ke outbox dan diambil program jembatan untuk dikirim.
 * Bot hanya membalas chat masuk; tidak ada broadcast.
 */

if (!function_exists('mikhpay_wa_enabled')) {
    function mikhpay_wa_setting($key) {
        return function_exists('mikhpay_tg_setting') ? mikhpay_tg_setting($key) : '';
    }
    function mikhpay_wa_setting_set($key, $value) {
        return function_exists('mikhpay_tg_setting_set')
            ? mikhpay_tg_setting_set($key, $value) : false;
    }

    /** Aktif hanya bila admin mengaktifkan + menyetujui peringatan + token ada. */
    function mikhpay_wa_enabled() {
        return mikhpay_wa_setting('whatsapp_bot_enabled') === '1'
            && mikhpay_wa_setting('whatsapp_bot_risk_ack') === '1'
            && mikhpay_wa_setting('whatsapp_bridge_token_hash') !== '';
    }

    /** Buat token jembatan baru; kembalikan token asli SEKALI (hash disimpan). */
    function mikhpay_wa_generate_token() {
        $token = bin2hex(random_bytes(32));
        if (!mikhpay_wa_setting_set('whatsapp_bridge_token_hash', hash('sha256', $token))) {
            return '';
        }
        return $token;
    }

    function mikhpay_wa_token_valid($token) {
        $hash = mikhpay_wa_setting('whatsapp_bridge_token_hash');
        return $hash !== '' && is_string($token) && $token !== ''
            && hash_equals($hash, hash('sha256', $token));
    }

    function mikhpay_wa_base_dir() {
        return function_exists('mikhpay_tg_base_dir')
            ? mikhpay_tg_base_dir() : dirname(__DIR__);
    }

    /** Nomor hanya digit, 9-15 digit (format internasional tanpa +). */
    function mikhpay_wa_normalize_number($raw) {
        $digits = preg_replace('/[^0-9]/', '', (string)$raw);
        $digits = preg_replace('/@.*$/', '', $digits);
        return (strlen($digits) >= 9 && strlen($digits) <= 15) ? $digits : '';
    }

    function mikhpay_wa_pending_order($number) {
        $now = time();
        foreach (mikhpay_tg_trans_files() as $file) {
            $trans = readTransactionFile($file);
            if (!$trans || ($trans['status'] ?? '') !== 'pending') continue;
            if ((string)($trans['whatsapp_number'] ?? '') !== (string)$number) continue;
            if (($now - (int)($trans['created_at'] ?? 0)) < MIKHPAY_ORDER_TTL) return $trans;
        }
        return null;
    }

    function mikhpay_wa_latest_order($number) {
        $latest = null;
        foreach (mikhpay_tg_trans_files() as $file) {
            $trans = readTransactionFile($file);
            if (!$trans || (string)($trans['whatsapp_number'] ?? '') !== (string)$number) continue;
            if ($latest === null || (int)($trans['created_at'] ?? 0) >= (int)($latest['created_at'] ?? 0)) {
                $latest = $trans;
            }
        }
        return $latest;
    }

    /** Antrean pesan keluar (voucher/status) untuk diambil jembatan Node. */
    function mikhpay_wa_outbox_dir() {
        $dir = mikhpay_wa_base_dir() . '/data/whatsapp_outbox';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
            @file_put_contents($dir . '/.htaccess', "Deny from all\n");
            @file_put_contents($dir . '/index.php', "<?php header('HTTP/1.0 403 Forbidden'); exit;\n");
        }
        return $dir;
    }

    /**
     * Antrekan pesan keluar. $extra opsional untuk fitur kaya Baileys v7
     * (semua degradasi ke teks biasa di jembatan bila gagal):
     * react_key (kunci pesan pelanggan untuk reaksi ✅),
     * scheduled_at (unix detik; pesan terjadwal WhatsApp),
     * type='unschedule' + msg_key (batalkan pesan terjadwal),
     * order_id (untuk menyimpan kunci terjadwal saat ack),
     * buttons (tombol quick-reply, mis. tombol cepat Menu).
     */
    function mikhpay_wa_enqueue($number, $text, $extra = []) {
        $number = mikhpay_wa_normalize_number($number);
        if ($number === '' || (trim((string)$text) === ''
            && ($extra['type'] ?? '') !== 'unschedule')) return false;
        $id = date('YmdHis') . '-' . bin2hex(random_bytes(6));
        $payload = ['id' => $id, 'number' => $number, 'text' => (string)$text,
            'created_at' => time()];
        foreach (['react_key',
                  'scheduled_at', 'type', 'msg_key', 'order_id', 'buttons'] as $k) {
            if (isset($extra[$k]) && $extra[$k] !== '' && $extra[$k] !== null) {
                $payload[$k] = $extra[$k];
            }
        }
        return @file_put_contents(mikhpay_wa_outbox_dir() . '/' . $id . '.json',
            json_encode($payload), LOCK_EX) !== false;
    }

    function mikhpay_wa_outbox_list($limit = 20) {
        $out = [];
        foreach (glob(mikhpay_wa_outbox_dir() . '/*.json') ?: [] as $file) {
            $data = json_decode((string)@file_get_contents($file), true);
            if (is_array($data) && !empty($data['id'])) $out[] = $data;
            if (count($out) >= $limit) break;
        }
        usort($out, function ($a, $b) {
            return (int)($a['created_at'] ?? 0) <=> (int)($b['created_at'] ?? 0);
        });
        return $out;
    }

    function mikhpay_wa_outbox_ack($ids, $scheduled = []) {
        $done = 0;
        foreach ((array)$ids as $id) {
            $id = preg_replace('/[^a-zA-Z0-9\-]/', '', (string)$id);
            if ($id !== '' && @unlink(mikhpay_wa_outbox_dir() . '/' . $id . '.json')) $done++;
        }
        // Kunci pesan terjadwal dari jembatan disimpan ke transaksi agar
        // bisa dibatalkan (unschedule) bila pelanggan membalas STOP.
        foreach ((array)$scheduled as $item) {
            $orderId = preg_replace('/[^a-zA-Z0-9\-]/', '', (string)($item['order_id'] ?? ''));
            $key = mikhpay_wa_clean_msg_key($item['key'] ?? null);
            if ($orderId === '' || $key === null) continue;
            foreach (['.php', '.json'] as $ext) {
                $file = mikhpay_wa_base_dir() . '/voucher/trans-' . $orderId . $ext;
                if (!file_exists($file)) continue;
                $trans = readTransactionFile($file);
                if (is_array($trans)) {
                    $trans['whatsapp_reminder_scheduled_key'] = $key;
                    if ($ext === '.php') writeTransactionFile($file, $trans);
                    else @file_put_contents($file, json_encode($trans));
                }
                break;
            }
        }
        return $done;
    }

    /** Bersihkan kunci pesan Baileys dari jembatan (id + remoteJid saja). */
    function mikhpay_wa_clean_msg_key($key) {
        if (!is_array($key)) return null;
        $id = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($key['id'] ?? ''));
        $jid = (string)($key['remoteJid'] ?? '');
        if ($id === '' || !preg_match('/^[0-9]+@(s\.whatsapp\.net|lid)$/', $jid)) {
            return null;
        }
        return ['id' => $id, 'remoteJid' => $jid, 'fromMe' => false];
    }

    /**
     * Variasi kalimat anti-banned: pilih satu varian untuk satu slot
     * pesan (sapaan, instruksi menu, caption pembayaran, dst) dengan
     * menghindari varian yang sama berturut-turut untuk nomor yang
     * sama. Pilihan terakhir per nomor disimpan ringan di
     * data/whatsapp_variants.json (kunci hash nomor, bukan nomor
     * mentah; entri lama dibersihkan). Isi penting pesan (paket,
     * harga, nominal persis, kode, Order ID, batas waktu) tidak
     * ikut divariasikan.
     */
    function mikhpay_wa_variant($number, $slot, $variants) {
        $variants = array_values($variants);
        if (count($variants) <= 1) return (string)($variants[0] ?? '');
        $number = mikhpay_wa_normalize_number($number);
        if ($number === '') return $variants[random_int(0, count($variants) - 1)];
        $file = mikhpay_wa_base_dir() . '/data/whatsapp_variants.json';
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $fp = @fopen($file, 'c+');
        if (!$fp || !flock($fp, LOCK_EX)) {
            if ($fp) fclose($fp);
            return $variants[random_int(0, count($variants) - 1)];
        }
        $size = (int)(fstat($fp)['size'] ?? 0);
        $data = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
        if (!is_array($data)) $data = [];
        $key = hash('sha256', $number);
        $last = isset($data[$key][$slot]) ? (int)$data[$key][$slot] : -1;
        $choices = [];
        foreach ($variants as $i => $v) {
            if ($i !== $last) $choices[] = $i;
        }
        $pick = $choices[random_int(0, count($choices) - 1)];
        if (!isset($data[$key]) || !is_array($data[$key])) $data[$key] = [];
        $data[$key][$slot] = $pick;
        $data[$key]['updated_at'] = time();
        // Ringan: buang entri yang tidak aktif >90 hari, batasi jumlah.
        foreach ($data as $k => $entry) {
            if (!is_array($entry) || time() - (int)($entry['updated_at'] ?? 0) > 90 * 86400) {
                unset($data[$k]);
            }
        }
        if (count($data) > 1000) {
            uasort($data, function ($a, $b) {
                return (int)($b['updated_at'] ?? 0) <=> (int)($a['updated_at'] ?? 0);
            });
            $data = array_slice($data, 0, 1000, true);
        }
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        return $variants[$pick];
    }

    /** Kirim kode voucher ke antrean WhatsApp setelah settlement (idempoten). */
    function mikhpay_wa_deliver_voucher(&$trans, $force = false) {
        if (empty($trans['whatsapp_number']) || ($trans['status'] ?? '') !== 'settlement'
            || empty($trans['username'])) {
            return true;
        }
        if (!$force && !empty($trans['whatsapp_delivered_at'])) return true;
        if (!mikhpay_wa_enabled() && !isset($GLOBALS['mikhpay_wa_test'])) return false;
        $num = (string)$trans['whatsapp_number'];
        $text = mikhpay_wa_variant($num, 'voucher_heading', [
                "✅ *Pembayaran diterima!*",
                "✅ *Berhasil! Pembayaranmu sudah masuk.*",
                "🎉 *Pembayaran terverifikasi, voucher siap.*",
                "✅ *Lunas! Ini voucher wifi kamu.*",
            ]) . "\n\n"
            . 'Paket: *' . (string)($trans['profile'] ?? '') . "*\n"
            . 'Kode voucher: ```' . (string)$trans['username'] . "```\n"
            . 'Password: ```' . (string)($trans['password'] ?? $trans['username']) . "```\n\n"
            . mikhpay_wa_variant($num, 'voucher_instruction', [
                'Sambungkan ke wifi hotspot lalu masukkan kode di atas sebagai username & password. Simpan chat ini — kodemu tetap ada di sini.',
                'Hubungkan perangkat ke wifi hotspot, lalu isi username & password dengan kode di atas. Chat ini jangan dihapus, kodemu tersimpan di sini.',
                'Pilih jaringan wifi hotspot-nya, masukkan kode tadi sebagai username sekaligus password. Simpan pesan ini untuk berjaga-jaga.',
                'Tinggal sambung ke wifi hotspot dan login memakai kode di atas (username & password sama). Kode tetap bisa dilihat lagi di chat ini.',
            ]);
        // Tawarkan pengingat masa habis sekali saat voucher pertama
        // terkirim (bukan saat kirim ulang *status*, bukan bila sudah
        // opt-in/opt-out): pengingat hanya untuk yang membalas YA.
        if (!$force && mikhpay_wa_reminder_optin_state($trans['whatsapp_number']) === '') {
            $text .= "\n\n" . mikhpay_wa_variant($num, 'reminder_offer', [
                '🔔 Mau diingatkan sebelum voucher ini habis? Balas *YA* untuk mengaktifkan pengingat, atau abaikan pesan ini. Balas *STOP* kapan saja untuk berhenti.',
                '🔔 Kalau mau, kami kabari sebelum masa aktif voucher ini habis — balas *YA* untuk mengaktifkan. Abaikan saja bila tidak perlu; *STOP* untuk berhenti kapan pun.',
                '🔔 Pengingat masa habis bisa diaktifkan dengan membalas *YA*. Tidak mau? Abaikan pesan ini, atau balas *STOP*.',
            ]);
        }
        // Teks biasa (kartu salin offer/cta_copy terbukti dibuang
        // diam-diam oleh WhatsApp) + tombol kontekstual sesuai isi
        // pesan: pengingat belum aktif -> Ingatkan Saya; sudah
        // aktif -> STOP. Kirim Ulang tidak di sini (voucher sudah
        // terkirim); ia tetap ada di balasan *status* lunas.
        $optin = mikhpay_wa_reminder_optin_state($trans['whatsapp_number']);
        if ($optin === 'in') {
            $voucherButtons = [['id' => 'STOP', 'text' => 'STOP'],
               ['id' => 'menu', 'text' => 'Menu']];
        } elseif ($optin === 'out') {
            // Sudah opt-out: teks tidak menawarkan pengingat, jadi
            // tombol Ingatkan Saya tidak disodorkan lagi (mis. saat
            // kirim ulang); cukup Menu.
            $voucherButtons = [['id' => 'menu', 'text' => 'Menu']];
        } else {
            $voucherButtons = [['id' => 'YA', 'text' => 'Ingatkan Saya'],
               ['id' => 'menu', 'text' => 'Menu']];
        }
        if (!mikhpay_wa_enqueue($trans['whatsapp_number'], $text, [
            'buttons' => $voucherButtons,
            'react_key' => mikhpay_wa_clean_msg_key($trans['whatsapp_msg_key'] ?? null),
        ])) {
            writeAppLog('WHATSAPP_BOT_ERROR', 'Gagal mengantrekan voucher WhatsApp, order '
                . ($trans['order_id'] ?? '?'));
            return false;
        }
        $trans['whatsapp_delivered_at'] = time();
        return true;
    }

    function mikhpay_wa_notify_paid_pending($trans) {
        if (empty($trans['whatsapp_number'])
            || (!mikhpay_wa_enabled() && !isset($GLOBALS['mikhpay_wa_test']))) return;
        mikhpay_wa_enqueue($trans['whatsapp_number'],
            mikhpay_wa_variant((string)$trans['whatsapp_number'], 'paid_pending', [
                '💰 Pembayaranmu sudah diterima, voucher sedang dibuat. Kode akan dikirim ke chat ini; ketuk *Cek Status* atau ketik *status* untuk mengecek.',
                '💰 Uangmu sudah masuk, vouchernya lagi disiapkan. Nanti kodenya muncul di chat ini; ketuk *Cek Status* atau ketik *status* bila ingin cek.',
                '💰 Terima kasih, pembayaran terverifikasi. Voucher sedang dibuat dan akan dikirim ke sini; ketuk *Cek Status* atau ketik *status* untuk melihat perkembangannya.',
            ]), ['buttons' => [
                ['id' => 'status', 'text' => 'Cek Status'],
                ['id' => 'hubungi admin', 'text' => 'Hubungi Admin'],
            ]]);
    }

    /**
     * Kabari pelanggan WhatsApp yang pesanannya menjadi kandidat
     * pembayaran ambigu yang ditahan untuk review admin (nominal
     * cocok ke >1 pesanan, voucher belum diterbitkan ke tebakan
     * mana pun). Hanya kandidat ber-whatsapp_number (kanal WhatsApp)
     * yang dikabari; kandidat Telegram/webchat tidak diganggu di
     * sini. Sekali per pembayaran tertahan per nomor: penanda
     * ter-hash di data/whatsapp_ambiguous_notified.json, jadi
     * pemanggilan ulang tidak mengirim dobel. Mengembalikan jumlah
     * nomor yang dikabari.
     */
    function mikhpay_wa_notify_ambiguous_held($candidates, $heldId) {
        if (!mikhpay_wa_enabled() && !isset($GLOBALS['mikhpay_wa_test'])) return 0;
        $numbers = [];
        foreach ((array)$candidates as $trans) {
            $num = mikhpay_wa_normalize_number($trans['whatsapp_number'] ?? '');
            if ($num !== '') $numbers[$num] = true;
        }
        if (empty($numbers)) return 0;
        $file = mikhpay_wa_base_dir() . '/data/whatsapp_ambiguous_notified.json';
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $fp = @fopen($file, 'c+');
        if (!$fp || !flock($fp, LOCK_EX)) {
            if ($fp) fclose($fp);
            return 0;
        }
        $size = (int)(fstat($fp)['size'] ?? 0);
        $data = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
        if (!is_array($data)) $data = [];
        $sent = 0;
        foreach (array_keys($numbers) as $num) {
            $key = hash('sha256', (string)$heldId . '|' . $num);
            if (!empty($data[$key])) continue;
            $text = mikhpay_wa_variant($num, 'ambiguous_held', [
                '⚠️ Pembayaranmu sudah kami terima, tetapi nominalnya cocok ke lebih dari satu pesanan, jadi sedang dicek admin dulu agar voucher tidak salah kirim. Voucher akan dikirim ke chat ini begitu admin memastikan pesanannya. Ketuk *Hubungi Admin* atau ketik *hubungi admin* bila ingin bertanya, sertakan Order ID.',
                '⚠️ Terima kasih, pembayaranmu masuk. Karena nominal yang sama cocok ke beberapa pesanan, pembayaran ini ditahan untuk dicek admin dulu dan voucher belum diterbitkan. Begitu dipastikan, kodenya dikirim ke chat ini. Ketuk *Hubungi Admin* atau ketik *hubungi admin* bila perlu, sertakan Order ID.',
            ]);
            if (mikhpay_wa_enqueue($num, $text, ['buttons' => [
                    ['id' => 'hubungi admin', 'text' => 'Hubungi Admin'],
                ]])) {
                $data[$key] = time();
                $sent++;
            }
        }
        foreach ($data as $k => $t) {
            if (time() - (int)$t > 30 * 86400) unset($data[$k]);
        }
        if (count($data) > 1000) {
            arsort($data);
            $data = array_slice($data, 0, 1000, true);
        }
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        return $sent;
    }

    /** Status koneksi dari jembatan Node (tanpa rahasia). */
    function mikhpay_wa_status_file() {
        return mikhpay_wa_base_dir() . '/data/whatsapp_status.json';
    }
    function mikhpay_wa_status_save($status) {
        $allowed = ['state', 'number', 'qr', 'updated_at'];
        $clean = [];
        foreach ($allowed as $k) {
            if (isset($status[$k])) $clean[$k] = is_string($status[$k])
                ? substr($status[$k], 0, 4096) : $status[$k];
        }
        $clean['updated_at'] = time();
        $dir = dirname(mikhpay_wa_status_file());
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        return @file_put_contents(mikhpay_wa_status_file(),
            json_encode($clean), LOCK_EX) !== false;
    }
    function mikhpay_wa_status() {
        $data = json_decode((string)@file_get_contents(mikhpay_wa_status_file()), true);
        if (!is_array($data)) $data = [];
        return [
            'enabled' => mikhpay_wa_enabled(),
            'risk_ack' => mikhpay_wa_setting('whatsapp_bot_risk_ack') === '1',
            'has_token' => mikhpay_wa_setting('whatsapp_bridge_token_hash') !== '',
            'state' => (string)($data['state'] ?? 'offline'),
            'number' => mikhpay_wa_normalize_number($data['number'] ?? ''),
            'qr' => (string)($data['qr'] ?? ''),
            'updated_at' => (int)($data['updated_at'] ?? 0),
        ];
    }

    /**
     * Tautan "Beli via WhatsApp" untuk portal: hanya bila bot aktif
     * (enabled + persetujuan rawan banned + token jembatan) DAN
     * jembatan terhubung dengan nomor bot diketahui. '' selain itu,
     * agar tombolnya tidak tampil. Nomor berasal dari status
     * jembatan instalasi ini, tidak ada nomor tertanam di kode.
     */
    function mikhpay_wa_portal_bot_url() {
        if (!mikhpay_wa_enabled()) {
            return '';
        }
        $status = mikhpay_wa_status();
        if (($status['state'] ?? '') !== 'connected'
            || ($status['number'] ?? '') === '') {
            return '';
        }
        return 'https://wa.me/' . $status['number'] . '?text=menu';
    }

    /** Nomor pairing: 08xx -> 628xx, +62/62 tetap; hanya digit 10-15. */
    function mikhpay_wa_normalize_pairing_number($raw) {
        $digits = preg_replace('/[^0-9]/', '', (string)$raw);
        if (strpos($digits, '0') === 0) $digits = '62' . substr($digits, 1);
        return (strlen($digits) >= 10 && strlen($digits) <= 15) ? $digits : '';
    }

    /**
     * Permintaan pairing pakai nomor HP (kode 8 digit) — berkas sementara
     * di data/ (tertutup web): nomor+kode hanya hidup selama proses
     * pairing (maks 5 menit), tidak dicatat ke log, dan dihapus saat
     * terhubung/kedaluwarsa. Jembatan mengambil permintaan pending lewat
     * polling outbox, memanggil requestPairingCode, lalu melaporkan kode.
     */
    function mikhpay_wa_pairing_file() {
        return mikhpay_wa_base_dir() . '/data/whatsapp_pairing.json';
    }
    function mikhpay_wa_pairing_load() {
        $data = json_decode((string)@file_get_contents(mikhpay_wa_pairing_file()), true);
        if (!is_array($data) || empty($data['id'])) return null;
        if (time() - (int)($data['requested_at'] ?? 0) > 300) {
            @unlink(mikhpay_wa_pairing_file());
            return null;
        }
        return $data;
    }
    function mikhpay_wa_pairing_save($data) {
        $dir = dirname(mikhpay_wa_pairing_file());
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        return @file_put_contents(mikhpay_wa_pairing_file(),
            json_encode($data), LOCK_EX) !== false;
    }
    /** Admin meminta kode pairing. Mengembalikan [sukses, pesan]. */
    function mikhpay_wa_pairing_request($rawNumber) {
        if (!mikhpay_wa_enabled()) {
            return [false, 'Aktifkan Bot WhatsApp dulu sebelum meminta kode pairing.'];
        }
        $number = mikhpay_wa_normalize_pairing_number($rawNumber);
        if ($number === '') {
            return [false, 'Nomor HP bot tidak valid. Isi nomor khusus bot, mis. 0812xxxxxxx.'];
        }
        $status = mikhpay_wa_status();
        if ($status['state'] === 'connected'
            && (time() - $status['updated_at']) < 300) {
            return [false, 'Bot WhatsApp sudah terhubung, tidak perlu pairing lagi.'];
        }
        $existing = mikhpay_wa_pairing_load();
        if ($existing && time() - (int)$existing['requested_at'] < 30
            && ($existing['state'] ?? '') !== 'error') {
            return [false, 'Kode pairing baru saja diminta. Tunggu sebentar, lalu minta lagi bila belum muncul.'];
        }
        $data = [
            'id' => bin2hex(random_bytes(8)),
            'number' => $number,
            'state' => 'pending',
            'code' => '',
            'error' => '',
            'requested_at' => time(),
        ];
        if (!mikhpay_wa_pairing_save($data)) {
            return [false, 'Gagal menyimpan permintaan pairing. Periksa izin tulis folder data/.'];
        }
        return [true, 'Permintaan kode pairing dikirim ke jembatan. Kode 8 digit akan muncul di halaman ini — ketik di HP nomor bot: WhatsApp > Perangkat tertaut > Tautkan dengan nomor telepon.'];
    }
    /** Permintaan pending untuk jembatan (diambil sekali, lalu ditandai proses). */
    function mikhpay_wa_pairing_take_pending() {
        // Kunci eksklusif selama baca+ubah+tulis agar dua polling yang
        // bersamaan tidak bisa mengambil permintaan yang sama.
        $lock = @fopen(mikhpay_wa_pairing_file() . '.lock', 'c');
        if ($lock) flock($lock, LOCK_EX);
        try {
            $data = mikhpay_wa_pairing_load();
            if (!$data || ($data['state'] ?? '') !== 'pending') return null;
            $data['state'] = 'processing';
            mikhpay_wa_pairing_save($data);
            return ['id' => $data['id'], 'number' => $data['number']];
        } finally {
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }
    /** Jembatan melaporkan hasil requestPairingCode (kode hanya ke admin). */
    function mikhpay_wa_pairing_report($id, $code, $error) {
        $data = mikhpay_wa_pairing_load();
        if (!$data || !hash_equals((string)$data['id'], (string)$id)) return false;
        $code = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', (string)$code));
        if (strlen($code) === 8) {
            $data['state'] = 'code';
            $data['code'] = $code;
            $data['error'] = '';
        } else {
            $data['state'] = 'error';
            $data['code'] = '';
            $data['error'] = substr(trim((string)$error), 0, 200);
            if ($data['error'] === '') $data['error'] = 'Jembatan gagal meminta kode pairing. Coba lagi atau pakai QR.';
        }
        return mikhpay_wa_pairing_save($data);
    }
    /** Keadaan pairing untuk admin: kode hanya bila masih segar. */
    function mikhpay_wa_pairing_status() {
        $data = mikhpay_wa_pairing_load();
        if (!$data) return ['state' => '', 'code' => '', 'error' => '', 'number_masked' => ''];
        $number = (string)($data['number'] ?? '');
        return [
            'state' => (string)($data['state'] ?? ''),
            'code' => ($data['state'] ?? '') === 'code' ? (string)$data['code'] : '',
            'error' => (string)($data['error'] ?? ''),
            'number_masked' => $number !== ''
                ? substr($number, 0, 4) . '••••' . substr($number, -3) : '',
        ];
    }
    function mikhpay_wa_pairing_clear() {
        @unlink(mikhpay_wa_pairing_file());
    }

    function mikhpay_wa_admin_notify_file() {
        return mikhpay_wa_base_dir() . '/data/whatsapp_admin_notify.json';
    }
    function mikhpay_wa_admin_notify_load_locked($fp) {
        $size = (int)(fstat($fp)['size'] ?? 0);
        $data = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
        return is_array($data) ? $data : [];
    }
    function mikhpay_wa_admin_notify_save_locked($fp, $data) {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data));
        fflush($fp);
    }
    function mikhpay_wa_admin_notify_send($message) {
        if (isset($GLOBALS['mikhpay_wa_admin_notify_override'])
            && is_callable($GLOBALS['mikhpay_wa_admin_notify_override'])) {
            return (bool)call_user_func($GLOBALS['mikhpay_wa_admin_notify_override'], $message);
        }
        return function_exists('sendTelegramNotification')
            ? (bool)sendTelegramNotification($message) : false;
    }

    /**
     * Notifikasi admin (Telegram) pada transisi connected -> putus.
     * Putus biasa DITAHAN 30 detik: kebanyakan putus pulih sendiri
     * dalam hitungan detik dan admin tidak perlu dikabari sama sekali.
     * Bila lewat 30 detik masih putus, mikhpay_wa_check_pending_
     * disconnect() (dipanggil tiap polling outbox jembatan, ~5 detik)
     * mengirim kabarnya. logged_out (mungkin banned) dikabari seketika.
     * Cooldown 30 menit antar kabar putus. $reasonCode = kode putus
     * Baileys, dicatat di log untuk diagnosis.
     */
    function mikhpay_wa_notify_admin_disconnected($prevState, $newState, $reason = '', $reasonCode = 0) {
        if ($prevState !== 'connected' || $newState === 'connected') return false;
        $file = mikhpay_wa_admin_notify_file();
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $fp = @fopen($file, 'c+');
        if (!$fp || !flock($fp, LOCK_EX)) {
            if ($fp) fclose($fp);
            return false;
        }
        $data = mikhpay_wa_admin_notify_load_locked($fp);
        $loggedOut = ($reason === 'logged_out');
        if (!$loggedOut) {
            if (empty($data['disconnected_at'])) {
                $data['disconnected_at'] = time();
                $data['disconnect_reason_code'] = (int)$reasonCode;
                mikhpay_wa_admin_notify_save_locked($fp, $data);
                writeAppLog('WHATSAPP_BOT_DISCONNECTED',
                    'Bot WhatsApp terputus dari keadaan connected'
                    . ((int)$reasonCode ? ' (kode ' . (int)$reasonCode . ')' : '')
                    . '; notifikasi admin ditahan 30 detik menunggu pulih sendiri.');
            }
            flock($fp, LOCK_UN);
            fclose($fp);
            return false;
        }
        $last = (int)($data['last_notified_at'] ?? 0);
        if (time() - $last < 1800) {
            flock($fp, LOCK_UN);
            fclose($fp);
            return false;
        }
        unset($data['disconnected_at'], $data['disconnect_reason_code']);
        $data['last_notified_at'] = time();
        $data['pending_recovery'] = true;
        mikhpay_wa_admin_notify_save_locked($fp, $data);
        flock($fp, LOCK_UN);
        fclose($fp);
        $sent = mikhpay_wa_admin_notify_send(
            "⚠️ <b>[MikhPay] Bot WhatsApp terputus</b>\n\n"
            . 'Sesi WhatsApp bot keluar (loggedOut) — nomor bot mungkin dibanned atau perangkat tertaut dicabut. '
            . "Pelanggan sementara tidak bisa pesan voucher lewat WhatsApp.\n\n"
            . 'Cek menu admin <b>Pembayaran &gt; Aplikasi WhatsApp</b> untuk status dan pairing ulang bila perlu.');
        writeAppLog('WHATSAPP_BOT_DISCONNECTED',
            'Bot WhatsApp terputus dari keadaan connected (loggedOut, mungkin dibanned)'
            . ((int)$reasonCode ? ' (kode ' . (int)$reasonCode . ')' : '')
            . '; notifikasi Telegram admin ' . ($sent ? 'terkirim.' : 'tidak terkirim/belum diatur.'));
        return $sent;
    }

    /** Kirim kabar putus yang tertahan bila sudah >=30 detik masih putus. */
    function mikhpay_wa_check_pending_disconnect($now = null) {
        $now = $now === null ? time() : (int)$now;
        $file = mikhpay_wa_admin_notify_file();
        if (!is_file($file)) return false;
        $fp = @fopen($file, 'c+');
        if (!$fp || !flock($fp, LOCK_EX)) {
            if ($fp) fclose($fp);
            return false;
        }
        $data = mikhpay_wa_admin_notify_load_locked($fp);
        $since = (int)($data['disconnected_at'] ?? 0);
        if (!$since || $now - $since < 30
            || mikhpay_wa_status()['state'] === 'connected') {
            flock($fp, LOCK_UN);
            fclose($fp);
            return false;
        }
        $code = (int)($data['disconnect_reason_code'] ?? 0);
        unset($data['disconnected_at'], $data['disconnect_reason_code']);
        $last = (int)($data['last_notified_at'] ?? 0);
        if ($now - $last < 1800) {
            mikhpay_wa_admin_notify_save_locked($fp, $data);
            flock($fp, LOCK_UN);
            fclose($fp);
            return false;
        }
        $data['last_notified_at'] = $now;
        $data['pending_recovery'] = true;
        mikhpay_wa_admin_notify_save_locked($fp, $data);
        flock($fp, LOCK_UN);
        fclose($fp);
        $sent = mikhpay_wa_admin_notify_send(
            "⚠️ <b>[MikhPay] Bot WhatsApp terputus</b>\n\n"
            . 'Koneksi jembatan Bot WhatsApp terputus lebih dari 30 detik dan belum pulih sendiri. '
            . "Pelanggan sementara tidak bisa pesan voucher lewat WhatsApp.\n\n"
            . 'Cek menu admin <b>Pembayaran &gt; Aplikasi WhatsApp</b> untuk status dan pairing ulang bila perlu.');
        writeAppLog('WHATSAPP_BOT_DISCONNECTED',
            'Bot WhatsApp masih terputus sesudah 30 detik'
            . ($code ? ' (kode ' . $code . ')' : '')
            . '; notifikasi Telegram admin ' . ($sent ? 'terkirim.' : 'tidak terkirim/belum diatur.'));
        return $sent;
    }

    /**
     * Kabar pulih: hanya bila putusnya tadi memang dinotifikasikan.
     * Putus sesaat yang pulih sebelum 30 detik dibersihkan diam-diam.
     */
    function mikhpay_wa_notify_admin_reconnected($prevState, $newState) {
        if ($newState !== 'connected' || $prevState === 'connected') return false;
        $file = mikhpay_wa_admin_notify_file();
        $fp = @fopen($file, 'c+');
        if (!$fp || !flock($fp, LOCK_EX)) {
            if ($fp) fclose($fp);
            return false;
        }
        $data = mikhpay_wa_admin_notify_load_locked($fp);
        $wasHeld = !empty($data['disconnected_at']);
        unset($data['disconnected_at'], $data['disconnect_reason_code']);
        if (empty($data['pending_recovery'])) {
            mikhpay_wa_admin_notify_save_locked($fp, $data);
            flock($fp, LOCK_UN);
            fclose($fp);
            if ($wasHeld) {
                writeAppLog('WHATSAPP_BOT_RECONNECTED',
                    'Bot WhatsApp terkoneksi lagi sebelum 30 detik; admin tidak dikabari.');
            }
            return false;
        }
        unset($data['pending_recovery']);
        mikhpay_wa_admin_notify_save_locked($fp, $data);
        flock($fp, LOCK_UN);
        fclose($fp);
        $sent = mikhpay_wa_admin_notify_send(
            "✅ <b>[MikhPay] Bot WhatsApp terkoneksi lagi</b>\n\n"
            . "Koneksi jembatan Bot WhatsApp sudah pulih. "
            . "Pelanggan sudah bisa pesan voucher lewat WhatsApp lagi, "
            . "tidak perlu pairing ulang.");
        writeAppLog('WHATSAPP_BOT_RECONNECTED',
            'Bot WhatsApp terkoneksi lagi; notifikasi Telegram admin '
            . ($sent ? 'terkirim.' : 'tidak terkirim/belum diatur.'));
        return $sent;
    }

    /**
     * Pilihan pengingat masa habis per nomor di data/ (tertutup web):
     * '' = belum memilih, 'in' = opt-in (balas YA sesudah membeli),
     * 'out' = opt-out (balas STOP). Pengingat HANYA dikirim ke 'in';
     * tidak ada broadcast ke nomor yang tidak pernah menyetujui.
     */
    function mikhpay_wa_reminder_optin_file() {
        return mikhpay_wa_base_dir() . '/data/whatsapp_reminder_optin.json';
    }
    function mikhpay_wa_reminder_optin_state($number) {
        $data = json_decode((string)@file_get_contents(mikhpay_wa_reminder_optin_file()), true);
        $entry = is_array($data) ? ($data[(string)$number] ?? null) : null;
        return is_array($entry) ? (string)($entry['state'] ?? '') : '';
    }
    function mikhpay_wa_reminder_optin_set($number, $state) {
        $number = mikhpay_wa_normalize_number($number);
        if ($number === '' || !in_array($state, ['in', 'out'], true)) return false;
        $file = mikhpay_wa_reminder_optin_file();
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $fp = @fopen($file, 'c+');
        if (!$fp || !flock($fp, LOCK_EX)) {
            if ($fp) fclose($fp);
            return false;
        }
        $size = (int)(fstat($fp)['size'] ?? 0);
        $data = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
        if (!is_array($data)) $data = [];
        $data[$number] = ['state' => $state, 'updated_at' => time()];
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        return true;
    }

    /** Semua pesanan WhatsApp milik satu nomor, terbaru dulu. */
    function mikhpay_wa_orders($number) {
        $orders = [];
        foreach (mikhpay_tg_trans_files() as $file) {
            $trans = readTransactionFile($file);
            if (!$trans || (string)($trans['whatsapp_number'] ?? '') !== (string)$number) continue;
            $trans['_file'] = $file;
            $orders[] = $trans;
        }
        usort($orders, function ($a, $b) {
            return (int)($b['created_at'] ?? 0) <=> (int)($a['created_at'] ?? 0);
        });
        return $orders;
    }

    function mikhpay_wa_help_text($number = '') {
        return mikhpay_wa_variant($number, 'help_heading', [
                "❓ *Bantuan Bot WhatsApp*",
                "❓ *Perintah yang bisa kamu ketik*",
                "🧭 *Panduan singkat bot ini*",
            ]) . "\n\n"
            . "• *menu* — daftar paket & beli voucher\n"
            . "• *voucher saya* — voucher yang dibeli nomor ini\n"
            . "• *status* — cek pesanan terakhir / kirim ulang kode\n"
            . "• *kirim ulang* — kirim ulang kode voucher lunas terakhir\n"
            . "• *batal* — batalkan pesanan yang belum dibayar\n"
            . "• *hubungi admin* — kontak admin\n"
            . "• *YA* — aktifkan pengingat voucher mau habis (sesudah membeli)\n"
            . "• *STOP* — berhenti menerima pengingat\n\n"
            . mikhpay_wa_variant($number, 'help_footer', [
                'Ketuk salah satu tombol di bawah, atau ketik perintahnya.',
                'Tinggal ketuk tombolnya, atau ketik perintahnya di chat ini.',
                'Pilih tombol di bawah ini, atau ketik perintahnya biasa tanpa garis miring.',
            ]);
    }

    /** Pesanan tampil di "Voucher Saya" milik satu nomor. */
    function mikhpay_wa_my_voucher_orders($number) {
        $now = time();
        $orders = array_values(array_filter(mikhpay_wa_orders($number),
            function ($trans) use ($now) {
                $status = (string)($trans['status'] ?? '');
                if (in_array($status, ['settlement', 'processing', 'paid_pending_generate'], true)) {
                    return true;
                }
                return $status === 'pending'
                    && ($now - (int)($trans['created_at'] ?? 0)) < MIKHPAY_ORDER_TTL;
            }));
        return array_slice($orders, 0, 5);
    }

    /**
     * "Voucher Saya" + tombol mengikuti isi daftar: ada pesanan
     * pending -> Cek Status/Batal (paling mendesak, utamakan ini
     * walau ada voucher lunas juga); dibayar voucher dibuat ->
     * Cek Status/Menu; hanya lunas -> Kirim Ulang/Menu; kosong ->
     * Menu.
     */
    function mikhpay_wa_my_vouchers_reply($number) {
        $orders = mikhpay_wa_my_voucher_orders($number);
        $statuses = array_map(function ($t) {
            return (string)($t['status'] ?? '');
        }, $orders);
        if (in_array('pending', $statuses, true)) {
            $buttons = [['id' => 'status', 'text' => 'Cek Status'],
                ['id' => 'batal', 'text' => 'Batal']];
        } elseif (in_array('processing', $statuses, true)
            || in_array('paid_pending_generate', $statuses, true)) {
            $buttons = [['id' => 'status', 'text' => 'Cek Status'],
                ['id' => 'menu', 'text' => 'Menu']];
        } elseif (in_array('settlement', $statuses, true)) {
            $buttons = [['id' => 'kirim ulang', 'text' => 'Kirim Ulang'],
                ['id' => 'menu', 'text' => 'Menu']];
        } else {
            $buttons = [['id' => 'menu', 'text' => 'Menu']];
        }
        return ['text' => mikhpay_wa_my_vouchers_text($number, $orders),
            'buttons' => $buttons];
    }

    /** "Voucher Saya": hanya voucher/pesanan nomor pengirim itu sendiri. */
    function mikhpay_wa_my_vouchers_text($number, $orders = null) {
        if ($orders === null) $orders = mikhpay_wa_my_voucher_orders($number);
        if (empty($orders)) {
            return mikhpay_wa_variant($number, 'my_vouchers_empty', [
                'Belum ada voucher lunas atau pesanan menunggu bayar yang dibeli lewat nomor WhatsApp ini. Ketuk *Menu* atau ketik *menu* untuk memilih paket.',
                'Belum ada voucher dari nomor ini lewat bot. Mau mulai? Ketuk *Menu* atau ketik *menu* untuk lihat paketnya.',
                'Belum ada voucher atas nomor WhatsApp ini. Ketuk *Menu* atau ketik *menu* kalau ingin membeli.',
            ]);
        }
        $active = function_exists('mikhpay_tg_active_users')
            ? mikhpay_tg_active_users($orders) : null;
        $text = "🎫 *Voucher Saya*\n"
            . mikhpay_wa_variant($number, 'my_vouchers_note', [
                '_Hanya voucher yang dibeli lewat nomor WhatsApp ini._',
                '_Daftar ini khusus pembelian dari nomor kamu._',
                '_Voucher nomor lain tidak ditampilkan di sini._',
            ]) . "\n";
        foreach ($orders as $trans) {
            $status = (string)($trans['status'] ?? 'pending');
            $when = (int)($trans['paid_at'] ?? $trans['created_at'] ?? 0);
            $text .= "\n• *" . (string)($trans['profile'] ?? '') . '*'
                . ($when > 0 ? ' — ' . date('d/m/Y H:i', $when) : '') . "\n";
            if ($status === 'settlement' && !empty($trans['username'])) {
                $text .= '  Kode: *' . (string)$trans['username'] . "*\n";
                if ($active === null) {
                    $text .= "  Status: ✅ Lunas (koneksi tidak bisa dicek saat ini)\n";
                } elseif (!empty($active[(string)$trans['username']])) {
                    $text .= '  Status: 🟢 Terhubung (' . (int)$active[(string)$trans['username']]
                        . " sesi aktif)\n";
                } else {
                    $text .= "  Status: ⚪ Lunas, tidak sedang terhubung\n";
                }
            } elseif ($status === 'pending') {
                $text .= "  Status: ⏳ Belum dibayar (ketuk *Cek Status* atau ketik *status* untuk QRIS-nya)\n";
            } else {
                $text .= "  Status: 💰 Dibayar, voucher dibuat\n";
            }
        }
        $text .= "\n" . mikhpay_wa_variant($number, 'my_vouchers_footer', [
            'Mau beli paket yang sama lagi? Ketuk *Menu* atau ketik *menu* lalu pilih paketnya.',
            'Perlu voucher baru? Ketuk *Menu* atau ketik *menu* untuk memilih paket lagi.',
            'Untuk pembelian berikutnya, ketuk *Menu* atau ketik *menu* saja.',
        ]);
        return $text;
    }

    /** Hubungi Admin: nomor WhatsApp Support dari pengaturan portal. */
    function mikhpay_wa_admin_contact_text($number = '') {
        $url = function_exists('mikhpay_tg_admin_contact_url')
            ? mikhpay_tg_admin_contact_url() : '';
        if ($url === '') {
            return mikhpay_wa_variant($number, 'admin_unset', [
                'Kontak admin belum diatur di instalasi ini. Sampaikan kendalamu ke admin lewat jalur yang biasa kamu pakai, sertakan Order ID bila soal pesanan.',
                'Nomor admin belum diatur di sini. Hubungi admin lewat jalur biasanya ya, jangan lupa sertakan Order ID kalau soal pesanan.',
            ]);
        }
        $support = preg_replace('/[^0-9]/', '', $url);
        if ($support !== '' && $support === mikhpay_wa_status()['number']) {
            return "🆘 *Hubungi Admin*\n\n" . mikhpay_wa_variant($number, 'admin_same_number', [
                'Nomor admin sama dengan nomor bot ini. Sampaikan kendalamu di chat ini dengan menyertakan Order ID / kode voucher, admin akan membacanya dari HP nomor ini.',
                'Admin memakai nomor yang sama dengan bot ini, jadi tulis saja kendalamu di chat ini (sertakan Order ID / kode voucher). Admin membacanya dari HP nomor ini.',
            ]);
        }
        return "🆘 *Hubungi Admin*\n\n" . mikhpay_wa_variant($number, 'admin_contact', [
                'Chat admin via WhatsApp: ',
                'Kamu bisa menghubungi admin di: ',
                'Silakan chat admin lewat tautan ini: ',
            ]) . $url . "\n"
            . mikhpay_wa_variant($number, 'admin_contact_note', [
                'Sertakan Order ID / kode voucher bila soal pesanan, supaya cepat dicek.',
                'Bila soal pesanan, sebutkan Order ID / kode voucher-nya agar cepat ditelusuri.',
            ]);
    }

    /**
     * Balasan hubungi admin + tombolnya. Bila nomor admin diatur dan
     * BERBEDA dari nomor bot, tombolnya satu tombol URL "Chat Admin"
     * (cta_url, satu ketuk membuka chat admin); teksnya tetap memuat
     * tautan wa.me sebagai fallback bila tombol tidak tampil.
     * Tombol URL tidak dicampur quick-reply (WhatsApp Web menolak
     * campuran keduanya), jadi Menu/Bantuan tidak ikut di pesan ini
     * dan teksnya menyebut perintah ketiknya. Bila nomor admin sama
     * dengan bot atau belum diatur: tombol Menu + Bantuan.
     */
    function mikhpay_wa_admin_contact_reply($number = '') {
        $text = mikhpay_wa_admin_contact_text($number);
        $url = function_exists('mikhpay_tg_admin_contact_url')
            ? mikhpay_tg_admin_contact_url() : '';
        $support = preg_replace('/[^0-9]/', '', $url);
        if ($url !== '' && $support !== ''
            && $support !== mikhpay_wa_status()['number']) {
            return ['text' => $text . "\n"
                . 'Ketuk tombol *Chat Admin* di bawah, atau ketik *menu*/*bantuan* untuk perintah bot.',
                'buttons' => [['text' => 'Chat Admin', 'url' => $url]]];
        }
        return ['text' => $text, 'buttons' => [
            ['id' => 'menu', 'text' => 'Menu'],
            ['id' => 'bantuan', 'text' => 'Bantuan'],
        ]];
    }

    /** Balasan generik bila handler error tak terduga. */
    function mikhpay_wa_error_reply($number = '') {
        return ['text' => mikhpay_wa_variant($number, 'handler_error', [
                'Maaf, bot sedang ada gangguan dan pesanmu belum bisa diproses. Coba lagi sebentar lagi, atau ketuk *Hubungi Admin* / ketik *hubungi admin* bila mendesak.',
                'Ups, ada gangguan di bot saat memproses pesanmu. Silakan coba lagi beberapa saat lagi; bila tetap gagal, ketuk *Hubungi Admin* atau ketik *hubungi admin*.',
            ]), 'buttons' => [
                ['id' => 'hubungi admin', 'text' => 'Hubungi Admin'],
                ['id' => 'menu', 'text' => 'Menu'],
            ]];
    }

    /**
     * Pengingat voucher mau habis lewat WhatsApp, sekali per voucher,
     * HANYA untuk nomor yang opt-in (balas YA sesudah membeli) dan
     * pernah membeli via WhatsApp. Waktu habis pasti dibaca dari
     * komentar user hotspot MikroTik (pola pengingat Telegram:
     * mikhpay_tg_voucher_expiry) — voucher belum pernah login tidak
     * diingatkan, router offline dicoba lagi jalan cron berikutnya.
     * Dikirim lewat outbox yang sama (jeda acak jembatan berlaku),
     * dibatasi per jalan cron agar tidak jadi broadcast massal.
     * Dipanggil berkala dari process/cron_retry.php.
     */
    function mikhpay_wa_send_expiry_reminders($now = null, $limit = 20) {
        if (!mikhpay_wa_enabled() && !isset($GLOBALS['mikhpay_wa_test'])) return 0;
        $now = $now === null ? time() : (int)$now;
        $dir = mikhpay_wa_base_dir() . '/data';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $lockFp = @fopen($dir . '/whatsapp_expiry_reminders.lock', 'c+');
        if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
            if ($lockFp) fclose($lockFp);
            return 0;
        }
        $sent = 0;
        $apis = [];
        foreach (mikhpay_tg_trans_files() as $file) {
            if ($sent >= $limit) break;
            $trans = readTransactionFile($file);
            if (!$trans || ($trans['status'] ?? '') !== 'settlement'
                || empty($trans['whatsapp_number']) || empty($trans['username'])
                || !empty($trans['whatsapp_expiry_reminded_at'])) {
                continue;
            }
            if (mikhpay_wa_reminder_optin_state($trans['whatsapp_number']) !== 'in') {
                continue; // tidak opt-in: tidak pernah diingatkan
            }
            $paidAt = (int)($trans['paid_at'] ?? $trans['created_at'] ?? 0);
            if ($paidAt <= 0 || ($now - $paidAt) > 120 * 86400) continue;
            $duration = mikhpay_tg_validity_seconds($trans['validity'] ?? '');
            $threshold = mikhpay_tg_expiry_reminder_threshold($duration);
            if ($duration > 0 && ($paidAt + $duration - $now) > $threshold) {
                continue; // perkiraan saja belum masuk jendela pengingat
            }
            $expiry = mikhpay_tg_voucher_expiry($trans, $apis);
            if ($expiry === null || $expiry === 0) continue;
            $remaining = $expiry - $now;
            if ($remaining <= 0) {
                $trans['whatsapp_expiry_reminded_at'] = $now;
                if (substr($file, -4) === '.php') writeTransactionFile($file, $trans);
                else @file_put_contents($file, json_encode($trans));
                continue;
            }
            if ($remaining > $threshold) continue;
            // Pesan terjadwal Baileys: cron tetap penentu waktu habis
            // pasti dari MikroTik; bila masih ada sisa >2 menit,
            // pengiriman dijadwalkan ke WhatsApp menjelang habis
            // (server WhatsApp yang memposting, tetap terkirim walau
            // jembatan/server mati saat itu). Teks sisa masa aktif
            // dihitung untuk waktu terjadwal, bukan waktu cron.
            // Bila penjadwalan ditolak WhatsApp, jembatan mengirim
            // langsung sebagai fallback. STOP membatalkannya lewat
            // unschedule (kunci tersimpan saat ack).
            $scheduledAt = 0;
            $displayRemaining = $remaining;
            if ($remaining > 120) {
                $lead = max(60, min(900, intdiv($remaining, 2)));
                $scheduledAt = $expiry - $lead;
                if ($scheduledAt > $now + 60) $displayRemaining = $lead;
                else $scheduledAt = 0;
            }
            $text = mikhpay_wa_variant((string)$trans['whatsapp_number'], 'expiry_heading', [
                    "⏰ *Voucher kamu mau habis*",
                    "⏰ *Pengingat: voucher mau habis, masa aktif hampir selesai*",
                    "🔔 *Voucher wifi kamu mau habis sebentar lagi*",
                ]) . "\n\n"
                . 'Paket: *' . (string)($trans['profile'] ?? '') . "*\n"
                . 'Kode: *' . (string)$trans['username'] . "*\n"
                . 'Sisa masa aktif: *' . mikhpay_tg_human_duration($displayRemaining) . "*\n\n"
                . mikhpay_wa_variant((string)$trans['whatsapp_number'], 'expiry_footer', [
                    "Ketuk *Menu* atau ketik *menu* untuk beli lagi, bayar QRIS, kode baru langsung dikirim ke chat ini.\nKetuk *STOP* atau balas *STOP* untuk berhenti menerima pengingat.",
                    "Mau lanjut? Ketuk *Menu* atau ketik *menu*, pilih paket, bayar QRIS — kode baru masuk ke chat ini.\nKetuk *STOP* atau balas *STOP* bila tidak ingin diingatkan lagi.",
                    "Untuk memperpanjang, ketuk *Menu* atau ketik *menu* dan selesaikan pembayaran QRIS-nya.\nKetuk *STOP* atau balas *STOP* untuk mematikan pengingat.",
                ]);
            if (mikhpay_wa_enqueue($trans['whatsapp_number'], $text, [
                    'buttons' => [['id' => 'menu', 'text' => 'Menu'],
                        ['id' => 'STOP', 'text' => 'STOP']],
                    'scheduled_at' => $scheduledAt > 0 ? $scheduledAt : null,
                    'order_id' => (string)($trans['order_id'] ?? ''),
                ])) {
                $trans['whatsapp_expiry_reminded_at'] = $now;
                if (substr($file, -4) === '.php') writeTransactionFile($file, $trans);
                else @file_put_contents($file, json_encode($trans));
                $sent++;
            }
        }
        foreach ($apis as $api) {
            if ($api !== null) $api->disconnect();
        }
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
        if ($sent > 0) {
            writeAppLog('WHATSAPP_BOT_EXPIRY_REMINDER',
                'Pengingat voucher mau habis diantrekan ke ' . $sent . ' nomor opt-in.');
        }
        return $sent;
    }

    function mikhpay_wa_greeting($number = '') {
        return mikhpay_wa_variant($number, 'greeting', [
            'Halo! 👋',
            'Hai, selamat datang! 👋',
            'Halo, terima kasih sudah chat. 👋',
            'Hai! Senang bisa membantu. 👋',
            'Halo, silakan. 👋',
            'Hai, terima kasih sudah mampir. 👋',
        ]);
    }

    function mikhpay_wa_packages_text($profiles, $number = '') {
        $text = mikhpay_wa_greeting($number) . "\n"
            . mikhpay_wa_variant($number, 'menu_title', [
                "*Beli voucher wifi*",
                "*Pilih paket wifi kamu*",
                "*Daftar paket voucher wifi*",
                "*Voucher wifi yang tersedia*",
            ]) . "\n"
            . mikhpay_wa_variant($number, 'menu_instruction', [
                'Balas dengan nomor paket yang dipilih:',
                'Ketik nomor paketnya saja, mis. *1*:',
                'Pilih salah satu, balas nomornya:',
                'Silakan balas nomor paket yang kamu mau:',
            ]) . "\n";
        foreach ($profiles as $i => $prof) {
            $text .= "\n" . ($i + 1) . '. *' . $prof['name'] . '* — '
                . mikhpay_tg_rupiah($prof['price']);
            if (!empty($prof['validity'])) $text .= ' (' . $prof['validity'] . ')';
        }
        $text .= "\n\n" . mikhpay_wa_variant($number, 'menu_footer', [
            'Ketik *voucher saya* untuk voucher nomor ini, *status* cek pesanan, *batal* membatalkan, *hubungi admin* kontak admin, *bantuan* semua perintah.',
            'Perintah lain: *voucher saya*, *status*, *batal*, *hubungi admin*, atau *bantuan* untuk daftar lengkapnya.',
            'Selain memilih paket, kamu juga bisa ketik *voucher saya*, *status*, *batal*, *hubungi admin*, dan *bantuan*.',
            'Butuh yang lain? Ada *voucher saya*, *status*, *batal*, *hubungi admin*, dan *bantuan*.',
        ]);
        return $text;
    }

    /**
     * Balasan menu: teks daftar paket (fallback nomor tetap ada) +
     * tombol quick-reply per paket bila <=10 paket, list pilihan bila
     * lebih. Id tombol/baris 'paket:<nama>' diproses handler sama
     * seperti pelanggan mengetik nama/nomor paket.
     */
    function mikhpay_wa_packages_reply($profiles, $number = '') {
        $reply = ['text' => mikhpay_wa_packages_text($profiles, $number)];
        $items = [];
        foreach ($profiles as $prof) {
            $items[] = ['id' => 'paket:' . (string)$prof['name'],
                'text' => mb_substr((string)$prof['name'], 0, 20),
                'title' => (string)$prof['name'],
                'description' => mikhpay_tg_rupiah($prof['price'])
                    . (!empty($prof['validity']) ? ' (' . $prof['validity'] . ')' : '')];
        }
        if (count($items) >= 1 && count($items) <= 10) {
            $reply['buttons'] = array_map(function ($i) {
                return ['id' => $i['id'], 'text' => $i['text']];
            }, $items);
            // Slot tombol kosong (maks 10) diisi perintah yang
            // disebut footer menu, tanpa menggeser tombol paket:
            // Voucher Saya lalu Bantuan sejauh slotnya cukup.
            foreach ([['id' => 'voucher saya', 'text' => 'Voucher Saya'],
                      ['id' => 'bantuan', 'text' => 'Bantuan']] as $extra) {
                if (count($reply['buttons']) >= 10) break;
                $reply['buttons'][] = $extra;
            }
        } elseif (count($items) > 10) {
            // List WhatsApp maks 10 baris; paket selebihnya tetap bisa
            // dipilih dengan mengetik nomor/nama dari teks daftar.
            $reply['list'] = ['button_text' => 'Pilih paket',
                'rows' => array_slice(array_map(function ($i) {
                    return ['id' => $i['id'], 'title' => $i['title'],
                        'description' => $i['description']];
                }, $items), 0, 10)];
        }
        return $reply;
    }

    function mikhpay_wa_payment_reply($trans) {
        $num = (string)($trans['whatsapp_number'] ?? '');
        $caption = mikhpay_wa_variant($num, 'payment_heading', [
                "🧾 *Pesanan dibuat*",
                "🧾 *Pesananmu sudah dibuat*",
                "✅ *Siap, ini pesanan kamu*",
                "🧾 *Detail pembayaran*",
            ]) . "\n\n"
            . 'Paket: *' . (string)$trans['profile'] . "*\n"
            . 'Bayar tepat: *' . mikhpay_tg_rupiah($trans['price']) . "*\n"
            . 'Order ID: ' . (string)$trans['order_id'] . "\n\n"
            . mikhpay_wa_variant($num, 'payment_instruction', [
                'Pindai QRIS di atas dan bayar dengan nominal persis (angka terakhir adalah kode unik pesananmu). Kode voucher dikirim otomatis ke chat ini begitu pembayaran terverifikasi.',
                'Scan QRIS-nya lalu bayar sesuai nominal persis di atas — digit terakhirnya kode unik pesananmu. Begitu pembayaran terverifikasi, kode voucher langsung dikirim ke chat ini.',
                'Silakan pindai QRIS dan transfer dengan jumlah yang persis sama (termasuk kode unik di akhir nominal). Voucher dikirim otomatis ke sini setelah pembayaran masuk.',
                'Bayar lewat QRIS di atas dengan nominal persis ya, jangan dibulatkan, karena angka terakhir penanda pesananmu. Kode voucher menyusul ke chat ini begitu lunas.',
            ]) . "\n\n"
            . mikhpay_wa_variant($num, 'payment_footer', [
                'Pesanan berlaku 15 menit. Ketik *status* untuk cek, *batal* untuk membatalkan.',
                'Batas bayarnya 15 menit. *status* untuk mengecek, *batal* bila berubah pikiran.',
                'Selesaikan dalam 15 menit ya. Ketik *status* untuk cek pesanan, *batal* untuk membatalkannya.',
            ]);
        // Nominal QRIS sudah terisi otomatis saat dipindai, jadi tidak
        // perlu kartu salin nominal, dan kartu promotion/hitung
        // mundur tidak berdetik di HP pelanggan jadi tidak dipakai.
        // Bridge menyatukan gambar QRIS (header), teks pesanan,
        // batas bayar tertulis, dan tombol Cek Status / Batal dalam
        // satu pesan interaktif; id tombol diproses handler sama
        // seperti mengetik status/batal.
        $expiresAt = (int)($trans['created_at'] ?? time())
            + (defined('MIKHPAY_ORDER_TTL') ? MIKHPAY_ORDER_TTL : 900);
        $reply = ['text' => $caption,
            'buttons' => [
                ['id' => 'status', 'text' => 'Cek Status'],
                ['id' => 'batal', 'text' => 'Batal'],
            ],
            'buttons_body' => '⏳ Batas bayar sampai pukul '
                . date('H.i', $expiresAt)
                . '. Sudah bayar atau berubah pikiran?',
        ];
        if (!empty($trans['qris_string'])) {
            include_once(__DIR__ . '/../lib/qr_png.php');
            $png = mikhpay_qr_png((string)$trans['qris_string']);
            if ($png !== null) $reply['image_base64'] = base64_encode($png);
        }
        return $reply;
    }

    /**
     * Balasan teks + tombol cepat Menu: pelanggan tinggal mengetuk
     * tombolnya, mengetik *menu* tetap bisa (fallback teks).
     */
    function mikhpay_wa_menu_button_reply($text) {
        return ['text' => $text,
            'buttons' => [['id' => 'menu', 'text' => 'Menu']]];
    }

    /** Balasan teks + tombol Kirim Ulang/Menu (status/kirim ulang lunas). */
    function mikhpay_wa_resend_button_reply($text) {
        return ['text' => $text, 'buttons' => [
            ['id' => 'kirim ulang', 'text' => 'Kirim Ulang'],
            ['id' => 'menu', 'text' => 'Menu'],
        ]];
    }

    /** Voucher lunas terakhir milik nomor ini (untuk *kirim ulang*). */
    function mikhpay_wa_latest_paid_voucher($number) {
        foreach (mikhpay_wa_orders($number) as $order) {
            if (($order['status'] ?? '') === 'settlement'
                && !empty($order['username'])) {
                return $order;
            }
        }
        return null;
    }

    /**
     * Jeda minimum kirim ulang kode per nomor (anti-spam, di luar
     * batas laju umum webhook): 60 detik sejak kirim ulang terakhir
     * yang berhasil diantrekan. Mengembalikan sisa detik tunggu, atau
     * 0 bila boleh sekarang (dan mencatat waktunya). Kunci berkas
     * sama seperti keadaan bot lain; nomor disimpan ter-hash.
     */
    function mikhpay_wa_resend_wait($number, $now = null) {
        $now = $now === null ? time() : (int)$now;
        $number = mikhpay_wa_normalize_number($number);
        if ($number === '') return 0;
        $file = mikhpay_wa_base_dir() . '/data/whatsapp_resend.json';
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $fp = @fopen($file, 'c+');
        if (!$fp || !flock($fp, LOCK_EX)) {
            if ($fp) fclose($fp);
            return 0; // gagal mengunci: jangan halangi pelanggan
        }
        $size = (int)(fstat($fp)['size'] ?? 0);
        $data = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
        if (!is_array($data)) $data = [];
        $key = hash('sha256', $number);
        $last = (int)($data[$key] ?? 0);
        $wait = $last > 0 ? 60 - ($now - $last) : 0;
        if ($wait <= 0) {
            $data[$key] = $now;
            foreach ($data as $k => $t) {
                if ($now - (int)$t > 86400) unset($data[$k]);
            }
            if (count($data) > 1000) {
                arsort($data);
                $data = array_slice($data, 0, 1000, true);
            }
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($data));
            fflush($fp);
            $wait = 0;
        }
        flock($fp, LOCK_UN);
        fclose($fp);
        return $wait;
    }

    /**
     * Kirim ulang kode voucher lunas terakhir (perintah *kirim ulang*
     * dan *status* lunas memakai jalur yang sama), dengan jeda
     * minimum per nomor agar tombolnya tidak jadi spam.
     */
    function mikhpay_wa_resend_latest_voucher($number) {
        $trans = mikhpay_wa_latest_paid_voucher($number);
        if (!$trans) {
            return mikhpay_wa_menu_button_reply(mikhpay_wa_variant($number, 'resend_none', [
                'Belum ada voucher lunas yang dibeli lewat nomor WhatsApp ini, jadi belum ada kode yang bisa dikirim ulang. Ketuk *Menu* atau ketik *menu* untuk memilih paket.',
                'Belum ada pembelian lunas dari nomor ini, belum ada kode untuk dikirim ulang. Ketuk *Menu* atau ketik *menu* untuk membeli.',
                'Kode yang bisa dikirim ulang belum ada karena nomor ini belum pernah membeli sampai lunas. Ketuk *Menu* atau ketik *menu* untuk mulai.',
            ]));
        }
        $wait = mikhpay_wa_resend_wait($number);
        if ($wait > 0) {
            return mikhpay_wa_resend_button_reply(mikhpay_wa_variant($number, 'resend_too_fast', [
                'Kode voucher baru saja dikirim ulang. Tunggu ±' . $wait . ' detik lagi sebelum mengetuk *Kirim Ulang* lagi ya, supaya tidak spam.',
                'Sabar sebentar, kirim ulang dibatasi jeda 1 menit. Coba lagi ±' . $wait . ' detik lagi bila kodenya belum juga masuk.',
                'Permintaan kirim ulang terlalu cepat. Tunggu ±' . $wait . ' detik, lalu ketuk *Kirim Ulang* lagi bila perlu.',
            ]));
        }
        mikhpay_wa_deliver_voucher($trans, true);
        return mikhpay_wa_resend_button_reply(mikhpay_wa_variant($number, 'status_paid', [
            'Pembayaran sudah diterima, kode voucher dikirim ulang ke chat ini.',
            'Sudah lunas kok, kodenya kukirim ulang ke chat ini.',
            'Pesanan terakhir sudah dibayar, kode voucher-nya dikirim lagi di sini.',
        ]));
    }

    /** Tombol cepat perintah utama (chat acak & bantuan). */
    function mikhpay_wa_command_buttons($includeHelp = true) {
        $buttons = [
            ['id' => 'menu', 'text' => 'Menu'],
            ['id' => 'voucher saya', 'text' => 'Voucher Saya'],
            ['id' => 'status', 'text' => 'Cek Status'],
        ];
        if ($includeHelp) $buttons[] = ['id' => 'bantuan', 'text' => 'Bantuan'];
        return $buttons;
    }

    /**
     * Balasan chat acak/bukan perintah dikenal: jangan langsung
     * menampilkan daftar paket, tapi perkenalkan perintah bot.
     * Tombol cepat perintah utama; teksnya memuat daftar lengkap
     * sebagai fallback bila tombol tidak tampil.
     */
    function mikhpay_wa_unknown_reply($number = '') {
        $text = mikhpay_wa_greeting($number) . "\n"
            . mikhpay_wa_variant($number, 'unknown_intro', [
                'Bot ini bisa membantu lewat perintah berikut:',
                'Silakan pilih perintah yang kamu butuhkan:',
                'Ini perintah yang bisa kamu pakai di chat ini:',
            ]) . "\n\n"
            . "• *menu* — daftar paket & beli voucher\n"
            . "• *voucher saya* — voucher yang dibeli nomor ini\n"
            . "• *status* — cek pesanan terakhir / kirim ulang kode\n"
            . "• *kirim ulang* — kirim ulang kode voucher lunas terakhir\n"
            . "• *batal* — batalkan pesanan yang belum dibayar\n"
            . "• *hubungi admin* — kontak admin\n"
            . "• *bantuan* — daftar semua perintah\n"
            . "• *YA* — aktifkan pengingat voucher mau habis (sesudah membeli)\n"
            . "• *STOP* — berhenti menerima pengingat\n\n"
            . mikhpay_wa_variant($number, 'unknown_footer', [
                'Ketuk salah satu tombol di bawah, atau ketik perintahnya.',
                'Tinggal ketuk tombolnya, atau ketik perintahnya di chat ini.',
                'Pilih tombol di bawah ini, atau ketik perintahnya biasa.',
            ]);
        return ['text' => $text, 'buttons' => mikhpay_wa_command_buttons()];
    }

    /**
     * Tangani satu pesan masuk. Mengembalikan balasan untuk jembatan
     * Node: ['text'=>..., 'image_base64'=>...] atau null (diam).
     * Pesanan hanya dibuat untuk nomor pengirim itu sendiri.
     */
    function mikhpay_wa_handle_message($number, $text, $msgKey = null) {
        $number = mikhpay_wa_normalize_number($number);
        $text = trim(substr((string)$text, 0, 500));
        if ($number === '' || $text === '') return null;
        $lower = strtolower($text);
        // Perintah teks dinormalisasi: emoji/simbol di depan diabaikan
        // ("🎫 Voucher Saya" dari tombol pintas tetap dikenali).
        $command = trim(preg_replace('/[^a-z0-9 ]+/', ' ', $lower));
        $command = preg_replace('/\s+/', ' ', $command);

        if (in_array($command, ['stop', 'berhenti', 'unsubscribe'], true)) {
            mikhpay_wa_reminder_optin_set($number, 'out');
            // Batalkan pengingat yang sudah terjadwal di WhatsApp agar
            // STOP benar-benar menghentikannya.
            foreach (mikhpay_wa_orders($number) as $order) {
                $schedKey = mikhpay_wa_clean_msg_key(
                    $order['whatsapp_reminder_scheduled_key'] ?? null);
                if ($schedKey !== null) {
                    mikhpay_wa_enqueue($number, '', [
                        'type' => 'unschedule', 'msg_key' => $schedKey,
                        'order_id' => (string)($order['order_id'] ?? '')]);
                    // Kunci dibersihkan agar STOP berikutnya tidak
                    // mengantrekan pembatalan yang sama berulang.
                    if (!empty($order['_file']) && file_exists($order['_file'])) {
                        $clean = $order;
                        unset($clean['_file'], $clean['whatsapp_reminder_scheduled_key']);
                        if (substr($order['_file'], -4) === '.php') {
                            writeTransactionFile($order['_file'], $clean);
                        } else {
                            @file_put_contents($order['_file'], json_encode($clean));
                        }
                    }
                }
            }
            // Tombol Ingatkan Lagi hanya bila YA memang bisa
            // diaktifkan (sudah pernah membeli sampai lunas);
            // selain itu cukup Menu.
            $canRemind = mikhpay_wa_latest_paid_voucher($number) !== null;
            $stopText = mikhpay_wa_variant($number, 'stop_reply', [
                'Pengingat voucher mau habis dimatikan untuk nomor ini. Ketuk *Menu* atau ketik *menu* bila ingin beli voucher, atau *YA* sesudah membeli bila ingin mengaktifkannya lagi.',
                'Siap, pengingat untuk nomor ini sudah dimatikan. Ketuk *Menu* atau ketik *menu* untuk membeli, dan *YA* sesudahnya bila ingin pengingat lagi.',
                'Pengingat dimatikan, tidak akan ada kabar masa habis ke nomor ini. Ketuk *Menu* atau ketik *menu* untuk beli voucher.',
            ]);
            if (!$canRemind) return mikhpay_wa_menu_button_reply($stopText);
            return ['text' => $stopText, 'buttons' => [
                ['id' => 'YA', 'text' => 'Ingatkan Lagi'],
                ['id' => 'menu', 'text' => 'Menu'],
            ]];
        }
        if (in_array($command, ['ya', 'iya', 'aktifkan pengingat'], true)) {
            $bought = false;
            foreach (mikhpay_wa_orders($number) as $order) {
                if (($order['status'] ?? '') === 'settlement') { $bought = true; break; }
            }
            if (!$bought) {
                return mikhpay_wa_menu_button_reply(mikhpay_wa_variant($number, 'ya_not_bought', [
                    'Pengingat hanya untuk pelanggan yang sudah membeli voucher lewat WhatsApp ini. Ketuk *Menu* atau ketik *menu* untuk membeli, lalu balas *YA* sesudah voucher terkirim.',
                    'Pengingat hanya untuk yang sudah membeli lewat bot ini; nomor ini belum pernah membeli. Ketuk *Menu* atau ketik *menu*, selesaikan pembelian, lalu balas *YA*.',
                ]));
            }
            mikhpay_wa_reminder_optin_set($number, 'in');
            return ['text' => mikhpay_wa_variant($number, 'ya_reply', [
                '🔔 Pengingat aktif. Kamu akan dikabari di chat ini sebelum voucher yang dibeli lewat nomor ini habis. Ketuk *STOP* atau balas *STOP* kapan saja untuk berhenti.',
                '🔔 Pengingat aktif untuk nomor ini, siap. Nanti ada kabar sebelum voucher habis; ketuk *STOP* atau balas *STOP* bila ingin berhenti.',
                '🔔 Beres, Pengingat aktif dan menyala. Ketuk *STOP* atau balas *STOP* kapan pun untuk mematikannya.',
            ]), 'buttons' => [
                ['id' => 'STOP', 'text' => 'STOP'],
                ['id' => 'menu', 'text' => 'Menu'],
            ]];
        }
        if (in_array($command, ['voucher saya', 'voucherku', 'voucher'], true)) {
            return mikhpay_wa_my_vouchers_reply($number);
        }
        if (in_array($command, ['hubungi admin', 'admin', 'kontak admin'], true)) {
            return mikhpay_wa_admin_contact_reply($number);
        }
        if (in_array($command, ['bantuan', 'help', 'perintah'], true)) {
            // Sama seperti chat acak, tanpa tombol Bantuan karena
            // pelanggan sedang membaca bantuan itu sendiri.
            return ['text' => mikhpay_wa_help_text($number),
                'buttons' => mikhpay_wa_command_buttons(false)];
        }

        if (in_array($command, ['kirim ulang', 'kirimkan ulang', 'resend'], true)) {
            return mikhpay_wa_resend_latest_voucher($number);
        }

        $pending = mikhpay_wa_pending_order($number);
        if (in_array($lower, ['batal', '/batal', 'cancel'], true)) {
            if (!$pending) return mikhpay_wa_menu_button_reply(mikhpay_wa_variant($number, 'cancel_none', [
                'Tidak ada pesanan aktif. Ketuk *Menu* atau ketik *menu* untuk memilih paket.',
                'Belum ada pesanan yang bisa dibatalkan. Ketuk *Menu* atau ketik *menu* untuk mulai.',
                'Tidak ada pesanan berjalan saat ini. Ketuk *Menu* atau ketik *menu* untuk lihat paket.',
            ]));
            $file = mikhpay_wa_base_dir() . '/voucher/trans-' . $pending['order_id'] . '.php';
            if (!file_exists($file)) $file = mikhpay_wa_base_dir() . '/voucher/trans-' . $pending['order_id'] . '.json';
            $pending['status'] = 'cancelled';
            if (substr($file, -4) === '.php') writeTransactionFile($file, $pending);
            else @file_put_contents($file, json_encode($pending));
            return mikhpay_wa_menu_button_reply(mikhpay_wa_variant($number, 'cancel_reply', [
                'Pesanan dibatalkan. Ketuk *Menu* atau ketik *menu* bila ingin pesan lagi.',
                'Siap, pesanan dibatalkan. Ketuk *Menu* atau ketik *menu* untuk memilih paket lain.',
                'Pesanan dibatalkan, tidak ada tagihan untuk pesanan itu. Ketuk *Menu* atau ketik *menu* bila ingin pesan lagi.',
            ]));
        }
        if (in_array($lower, ['status', '/status'], true)) {
            $trans = mikhpay_wa_latest_order($number);
            if (!$trans) return mikhpay_wa_menu_button_reply(mikhpay_wa_variant($number, 'status_none', [
                'Belum ada pesanan. Ketuk *Menu* atau ketik *menu* untuk memilih paket.',
                'Belum ada pesanan dari nomor ini. Ketuk *Menu* atau ketik *menu* untuk mulai membeli.',
                'Belum ada pesanan tercatat untuk nomor ini. Ketuk *Menu* atau ketik *menu* untuk lihat paket.',
            ]));
            if (($trans['status'] ?? '') === 'settlement' && !empty($trans['username'])) {
                // Jalur yang sama dengan perintah *kirim ulang*
                // (termasuk jeda minimum anti-spam dan tombolnya).
                return mikhpay_wa_resend_latest_voucher($number);
            }
            if (in_array($trans['status'] ?? '',
                    ['processing', 'paid_pending_generate'], true)) {
                // Sudah bayar, voucher sedang dibuat: jangan dibilang
                // tidak aktif, pelanggan bisa panik.
                return ['text' => mikhpay_wa_variant($number, 'status_paid_pending', [
                        '💰 Pembayaranmu sudah diterima, voucher sedang dibuat. Kodenya akan dikirim ke chat ini begitu siap; ketuk *Cek Status* atau ketik *status* untuk mengecek lagi.',
                        '💰 Sudah lunas, vouchernya lagi disiapkan. Kode akan muncul di chat ini; ketuk *Cek Status* atau ketik *status* bila ingin melihat perkembangannya.',
                        '💰 Pembayaran terverifikasi, voucher sedang dibuat. Tunggu sebentar ya, kodenya dikirim ke sini; ketuk *Cek Status* atau ketik *status* untuk cek ulang.',
                    ]), 'buttons' => [
                        ['id' => 'status', 'text' => 'Cek Status'],
                        ['id' => 'hubungi admin', 'text' => 'Hubungi Admin'],
                    ]];
            }
            if (($trans['status'] ?? '') === 'pending'
                && (time() - (int)($trans['created_at'] ?? 0)) < MIKHPAY_ORDER_TTL) {
                return mikhpay_wa_payment_reply($trans);
            }
            return mikhpay_wa_menu_button_reply(mikhpay_wa_variant($number, 'status_inactive', [
                'Pesanan terakhir sudah tidak aktif. Ketuk *Menu* atau ketik *menu* untuk pesan lagi.',
                'Pesanan terakhir sudah kedaluwarsa/dibatalkan. Ketuk *Menu* atau ketik *menu* untuk membuat yang baru.',
                'Tidak ada pesanan aktif dari yang terakhir. Ketuk *Menu* atau ketik *menu* untuk pesan lagi.',
            ]));
        }

        $profiles = mikhpay_tg_profiles();
        $chosen = null;
        if (strpos($lower, 'paket:') === 0) {
            // Klik tombol/list menu: id 'paket:<nama>' dari jembatan.
            $want = trim(substr($text, strlen('paket:')));
            foreach ($profiles as $prof) {
                if (strtolower((string)$prof['name']) === strtolower($want)) {
                    $chosen = $prof;
                    break;
                }
            }
        }
        if ($chosen === null && preg_match('/^[0-9]{1,2}$/', $lower)) {
            $idx = (int)$lower - 1;
            if (isset($profiles[$idx])) $chosen = $profiles[$idx];
        } elseif ($chosen === null) {
            foreach ($profiles as $prof) {
                if (strtolower((string)$prof['name']) === $lower) { $chosen = $prof; break; }
            }
        }
        if ($chosen !== null) {
            if ($pending) {
                $remaining = max(1, (int)ceil(((int)$pending['created_at'] + MIKHPAY_ORDER_TTL - time()) / 60));
                return ['text' => mikhpay_wa_variant($number, 'pending_active_heading', [
                        "⚠️ *Pesanan sebelumnya masih aktif*",
                        "⚠️ *Pesanan sebelumnya masih aktif, belum dibayar*",
                        "⏳ *Pesanan sebelumnya masih aktif, belum selesai*",
                    ]) . "\n\n"
                    . 'Paket: *' . (string)$pending['profile'] . "*\n"
                    . 'Bayar tepat: *' . mikhpay_tg_rupiah($pending['price']) . "*\n"
                    . 'Sisa waktu bayar: ±' . $remaining . " menit.\n\n"
                    . mikhpay_wa_variant($number, 'pending_active_footer', [
                        'Silakan bayar pesanan ini, ketuk *Cek Status* untuk QRIS-nya, atau ketuk *Batal* / ketik *batal* dulu sebelum pesan paket lain.',
                        'Selesaikan pembayaran ini dulu (ketuk *Cek Status* untuk QRIS-nya), atau ketuk *Batal* / ketik *batal* bila mau ganti paket.',
                        'Bayar yang ini dulu ya, atau ketuk *Batal* / ketik *batal* untuk membatalkannya sebelum pesan lagi.',
                    ]), 'buttons' => [
                        ['id' => 'status', 'text' => 'Cek Status'],
                        ['id' => 'batal', 'text' => 'Batal'],
                    ]];
            }
            list($trans, $error) = mikhpay_tg_create_order($number, $number,
                (string)$chosen['name'], '', 'whatsapp');
            if (!$trans) {
                $failText = $error !== '' ? $error
                    : 'Pesanan gagal dibuat. Coba lagi nanti.';
                return ['text' => $failText . "\n"
                    . 'Ketuk *Menu* atau ketik *menu* untuk mencoba lagi, '
                    . 'atau *Hubungi Admin* / ketik *hubungi admin* bila terus gagal.',
                    'buttons' => [
                        ['id' => 'menu', 'text' => 'Menu'],
                        ['id' => 'hubungi admin', 'text' => 'Hubungi Admin'],
                    ]];
            }
            // Simpan kunci pesan pelanggan pemesan agar jembatan bisa
            // memberi reaksi ✅ pada pesan itu saat pembayaran lunas.
            $cleanKey = mikhpay_wa_clean_msg_key($msgKey);
            if ($cleanKey !== null) {
                $trans['whatsapp_msg_key'] = $cleanKey;
                foreach (['.php', '.json'] as $ext) {
                    $file = mikhpay_wa_base_dir() . '/voucher/trans-'
                        . $trans['order_id'] . $ext;
                    if (!file_exists($file)) continue;
                    if ($ext === '.php') writeTransactionFile($file, $trans);
                    else @file_put_contents($file, json_encode($trans));
                    break;
                }
            }
            return mikhpay_wa_payment_reply($trans);
        }

        // Daftar paket hanya untuk perintah menu eksplisit; chat
        // acak/bukan perintah dikenal dibalas daftar perintah bot.
        if ($command !== 'menu' && $lower !== '/menu') {
            return mikhpay_wa_unknown_reply($number);
        }
        if (empty($profiles)) {
            return ['text' => mikhpay_wa_variant($number, 'no_profiles', [
                'Maaf, paket belum bisa ditampilkan (router offline atau belum ada paket berbayar). Coba lagi nanti, atau ketuk *Hubungi Admin* / ketik *hubungi admin*.',
                'Daftar paket lagi tidak tersedia saat ini. Coba beberapa saat lagi, atau ketuk *Hubungi Admin* / ketik *hubungi admin*.',
            ]), 'buttons' => [
                ['id' => 'hubungi admin', 'text' => 'Hubungi Admin'],
                ['id' => 'bantuan', 'text' => 'Bantuan'],
            ]];
        }
        return mikhpay_wa_packages_reply($profiles, $number);
    }
}
