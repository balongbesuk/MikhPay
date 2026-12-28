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

    function mikhpay_wa_enqueue($number, $text) {
        $number = mikhpay_wa_normalize_number($number);
        if ($number === '' || trim((string)$text) === '') return false;
        $id = date('YmdHis') . '-' . bin2hex(random_bytes(6));
        $payload = ['id' => $id, 'number' => $number, 'text' => (string)$text,
            'created_at' => time()];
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

    function mikhpay_wa_outbox_ack($ids) {
        $done = 0;
        foreach ((array)$ids as $id) {
            $id = preg_replace('/[^a-zA-Z0-9\-]/', '', (string)$id);
            if ($id !== '' && @unlink(mikhpay_wa_outbox_dir() . '/' . $id . '.json')) $done++;
        }
        return $done;
    }

    /** Kirim kode voucher ke antrean WhatsApp setelah settlement (idempoten). */
    function mikhpay_wa_deliver_voucher(&$trans, $force = false) {
        if (empty($trans['whatsapp_number']) || ($trans['status'] ?? '') !== 'settlement'
            || empty($trans['username'])) {
            return true;
        }
        if (!$force && !empty($trans['whatsapp_delivered_at'])) return true;
        if (!mikhpay_wa_enabled() && !isset($GLOBALS['mikhpay_wa_test'])) return false;
        $text = "✅ *Pembayaran diterima!*\n\n"
            . 'Paket: *' . (string)($trans['profile'] ?? '') . "*\n"
            . 'Kode voucher: *' . (string)$trans['username'] . "*\n"
            . 'Password: *' . (string)($trans['password'] ?? $trans['username']) . "*\n\n"
            . 'Sambungkan ke wifi hotspot lalu masukkan kode di atas sebagai username & password. '
            . 'Simpan chat ini — kodemu tetap ada di sini.';
        if (!mikhpay_wa_enqueue($trans['whatsapp_number'], $text)) {
            writeAppLog('WHATSAPP_BOT_ERROR', 'Gagal mengantrekan voucher WhatsApp, order '
                . ($trans['order_id'] ?? '?'));
            return false;
        }
        $trans['whatsapp_delivered_at'] = time();
        return true;
    }

    function mikhpay_wa_notify_paid_pending($trans) {
        if (empty($trans['whatsapp_number']) || !mikhpay_wa_enabled()) return;
        mikhpay_wa_enqueue($trans['whatsapp_number'],
            '💰 Pembayaranmu sudah diterima, voucher sedang dibuat. '
            . 'Kode akan dikirim ke chat ini; ketik *status* untuk mengecek.');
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

    function mikhpay_wa_greeting() {
        $variants = [
            'Halo! 👋',
            'Hai, selamat datang! 👋',
            'Halo, terima kasih sudah chat. 👋',
            'Hai! Senang bisa membantu. 👋',
        ];
        return $variants[array_rand($variants)];
    }

    function mikhpay_wa_packages_text($profiles) {
        $text = mikhpay_wa_greeting() . "\n*Beli voucher wifi*\n"
            . "Balas dengan nomor paket yang dipilih:\n";
        foreach ($profiles as $i => $prof) {
            $text .= "\n" . ($i + 1) . '. *' . $prof['name'] . '* — '
                . mikhpay_tg_rupiah($prof['price']);
            if (!empty($prof['validity'])) $text .= ' (' . $prof['validity'] . ')';
        }
        $text .= "\n\nKetik *status* untuk cek pesanan, *batal* untuk membatalkan.";
        return $text;
    }

    function mikhpay_wa_payment_reply($trans) {
        $caption = "🧾 *Pesanan dibuat*\n\n"
            . 'Paket: *' . (string)$trans['profile'] . "*\n"
            . 'Bayar tepat: *' . mikhpay_tg_rupiah($trans['price']) . "*\n"
            . 'Order ID: ' . (string)$trans['order_id'] . "\n\n"
            . 'Pindai QRIS di atas dan bayar dengan nominal persis (angka terakhir adalah kode unik '
            . "pesananmu). Kode voucher dikirim otomatis ke chat ini begitu pembayaran terverifikasi.\n\n"
            . 'Pesanan berlaku 15 menit. Ketik *status* untuk cek, *batal* untuk membatalkan.';
        $reply = ['text' => $caption];
        if (!empty($trans['qris_string'])) {
            include_once(__DIR__ . '/../lib/qr_png.php');
            $png = mikhpay_qr_png((string)$trans['qris_string']);
            if ($png !== null) $reply['image_base64'] = base64_encode($png);
        }
        return $reply;
    }

    /**
     * Tangani satu pesan masuk. Mengembalikan balasan untuk jembatan
     * Node: ['text'=>..., 'image_base64'=>...] atau null (diam).
     * Pesanan hanya dibuat untuk nomor pengirim itu sendiri.
     */
    function mikhpay_wa_handle_message($number, $text) {
        $number = mikhpay_wa_normalize_number($number);
        $text = trim(substr((string)$text, 0, 500));
        if ($number === '' || $text === '') return null;
        $lower = strtolower($text);

        $pending = mikhpay_wa_pending_order($number);
        if (in_array($lower, ['batal', '/batal', 'cancel'], true)) {
            if (!$pending) return ['text' => 'Tidak ada pesanan aktif. Ketik *menu* untuk memilih paket.'];
            $file = mikhpay_wa_base_dir() . '/voucher/trans-' . $pending['order_id'] . '.php';
            if (!file_exists($file)) $file = mikhpay_wa_base_dir() . '/voucher/trans-' . $pending['order_id'] . '.json';
            $pending['status'] = 'cancelled';
            if (substr($file, -4) === '.php') writeTransactionFile($file, $pending);
            else @file_put_contents($file, json_encode($pending));
            return ['text' => 'Pesanan dibatalkan. Ketik *menu* bila ingin pesan lagi.'];
        }
        if (in_array($lower, ['status', '/status'], true)) {
            $trans = mikhpay_wa_latest_order($number);
            if (!$trans) return ['text' => 'Belum ada pesanan. Ketik *menu* untuk memilih paket.'];
            if (($trans['status'] ?? '') === 'settlement' && !empty($trans['username'])) {
                mikhpay_wa_deliver_voucher($trans, true);
                return ['text' => 'Pembayaran sudah diterima, kode voucher dikirim ulang ke chat ini.'];
            }
            if (($trans['status'] ?? '') === 'pending'
                && (time() - (int)($trans['created_at'] ?? 0)) < MIKHPAY_ORDER_TTL) {
                return mikhpay_wa_payment_reply($trans);
            }
            return ['text' => 'Pesanan terakhir sudah tidak aktif. Ketik *menu* untuk pesan lagi.'];
        }

        $profiles = mikhpay_tg_profiles();
        $chosen = null;
        if (preg_match('/^[0-9]{1,2}$/', $lower)) {
            $idx = (int)$lower - 1;
            if (isset($profiles[$idx])) $chosen = $profiles[$idx];
        } else {
            foreach ($profiles as $prof) {
                if (strtolower((string)$prof['name']) === $lower) { $chosen = $prof; break; }
            }
        }
        if ($chosen !== null) {
            if ($pending) {
                $remaining = max(1, (int)ceil(((int)$pending['created_at'] + MIKHPAY_ORDER_TTL - time()) / 60));
                return ['text' => "⚠️ *Pesanan sebelumnya masih aktif*\n\n"
                    . 'Paket: *' . (string)$pending['profile'] . "*\n"
                    . 'Bayar tepat: *' . mikhpay_tg_rupiah($pending['price']) . "*\n"
                    . 'Sisa waktu bayar: ±' . $remaining . " menit.\n\n"
                    . 'Silakan bayar pesanan ini atau ketik *batal* dulu sebelum pesan paket lain.'];
            }
            list($trans, $error) = mikhpay_tg_create_order($number, $number,
                (string)$chosen['name'], '', 'whatsapp');
            if (!$trans) return ['text' => $error !== '' ? $error : 'Pesanan gagal dibuat. Coba lagi nanti.'];
            return mikhpay_wa_payment_reply($trans);
        }

        if (empty($profiles)) {
            return ['text' => 'Maaf, paket belum bisa ditampilkan (router offline atau belum ada paket berbayar). Coba lagi nanti atau hubungi admin.'];
        }
        return ['text' => mikhpay_wa_packages_text($profiles)];
    }
}
