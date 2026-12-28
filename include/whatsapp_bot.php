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
        // Tawarkan pengingat masa habis sekali saat voucher pertama
        // terkirim (bukan saat kirim ulang *status*, bukan bila sudah
        // opt-in/opt-out): pengingat hanya untuk yang membalas YA.
        if (!$force && mikhpay_wa_reminder_optin_state($trans['whatsapp_number']) === '') {
            $text .= "\n\n🔔 Mau diingatkan sebelum voucher ini habis? Balas *YA* "
                . 'untuk mengaktifkan pengingat, atau abaikan pesan ini. '
                . 'Balas *STOP* kapan saja untuk berhenti.';
        }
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

    /**
     * Notifikasi admin (Telegram, pola sendTelegramNotification yang
     * sudah ada) hanya pada transisi connected -> offline/qr, dengan
     * cooldown 30 menit yang tersimpan di data/ agar koneksi yang
     * putus-nyambung tidak men-spam admin. $reason 'logged_out' berarti
     * sesi keluar/dibanned menurut jembatan. Mengembalikan true bila
     * notifikasi terkirim. Transport bisa diganti saat pengujian lewat
     * $GLOBALS['mikhpay_wa_admin_notify_override'].
     */
    function mikhpay_wa_notify_admin_disconnected($prevState, $newState, $reason = '') {
        if ($prevState !== 'connected' || $newState === 'connected') return false;
        $file = mikhpay_wa_base_dir() . '/data/whatsapp_admin_notify.json';
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $fp = @fopen($file, 'c+');
        if (!$fp || !flock($fp, LOCK_EX)) {
            if ($fp) fclose($fp);
            return false;
        }
        $size = (int)(fstat($fp)['size'] ?? 0);
        $data = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
        $last = is_array($data) ? (int)($data['last_notified_at'] ?? 0) : 0;
        if (time() - $last < 1800) {
            flock($fp, LOCK_UN);
            fclose($fp);
            return false;
        }
        // Catat dulu sebelum mengirim: kegagalan kirim tidak boleh
        // berubah jadi spam percobaan ulang tiap laporan status.
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode(['last_notified_at' => time()]));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        $loggedOut = ($reason === 'logged_out');
        $message = "⚠️ <b>[MikhPay] Bot WhatsApp terputus</b>\n\n"
            . ($loggedOut
                ? 'Sesi WhatsApp bot keluar (loggedOut) — nomor bot mungkin dibanned atau perangkat tertaut dicabut. '
                : 'Koneksi jembatan Bot WhatsApp terputus. ')
            . "Pelanggan sementara tidak bisa pesan voucher lewat WhatsApp.\n\n"
            . 'Cek menu admin <b>Pembayaran &gt; Aplikasi WhatsApp</b> untuk status dan pairing ulang bila perlu.';
        $sent = false;
        if (isset($GLOBALS['mikhpay_wa_admin_notify_override'])
            && is_callable($GLOBALS['mikhpay_wa_admin_notify_override'])) {
            $sent = (bool)call_user_func($GLOBALS['mikhpay_wa_admin_notify_override'], $message);
        } elseif (function_exists('sendTelegramNotification')) {
            $sent = (bool)sendTelegramNotification($message);
        }
        writeAppLog('WHATSAPP_BOT_DISCONNECTED',
            'Bot WhatsApp terputus dari keadaan connected'
            . ($loggedOut ? ' (loggedOut, mungkin dibanned)' : '')
            . '; notifikasi Telegram admin ' . ($sent ? 'terkirim.' : 'tidak terkirim/belum diatur.'));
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

    function mikhpay_wa_help_text() {
        return "❓ *Bantuan Bot WhatsApp*\n\n"
            . "• *menu* — daftar paket & beli voucher\n"
            . "• *voucher saya* — voucher yang dibeli nomor ini\n"
            . "• *status* — cek pesanan terakhir / kirim ulang kode\n"
            . "• *batal* — batalkan pesanan yang belum dibayar\n"
            . "• *hubungi admin* — kontak admin\n"
            . "• *YA* — aktifkan pengingat voucher mau habis (sesudah membeli)\n"
            . "• *STOP* — berhenti menerima pengingat";
    }

    /** "Voucher Saya": hanya voucher/pesanan nomor pengirim itu sendiri. */
    function mikhpay_wa_my_vouchers_text($number) {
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
        $orders = array_slice($orders, 0, 5);
        if (empty($orders)) {
            return 'Belum ada voucher lunas atau pesanan menunggu bayar yang dibeli '
                . 'lewat nomor WhatsApp ini. Ketik *menu* untuk memilih paket.';
        }
        $active = function_exists('mikhpay_tg_active_users')
            ? mikhpay_tg_active_users($orders) : null;
        $text = "🎫 *Voucher Saya*\n"
            . "_Hanya voucher yang dibeli lewat nomor WhatsApp ini._\n";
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
                $text .= "  Status: ⏳ Belum dibayar (ketik *status* untuk QRIS-nya)\n";
            } else {
                $text .= "  Status: 💰 Dibayar, voucher dibuat\n";
            }
        }
        $text .= "\nMau beli paket yang sama lagi? Ketik *menu* lalu pilih paketnya.";
        return $text;
    }

    /** Hubungi Admin: nomor WhatsApp Support dari pengaturan portal. */
    function mikhpay_wa_admin_contact_text() {
        $url = function_exists('mikhpay_tg_admin_contact_url')
            ? mikhpay_tg_admin_contact_url() : '';
        if ($url === '') {
            return 'Kontak admin belum diatur di instalasi ini. '
                . 'Sampaikan kendalamu ke admin lewat jalur yang biasa kamu pakai, '
                . 'sertakan Order ID bila soal pesanan.';
        }
        $support = preg_replace('/[^0-9]/', '', $url);
        if ($support !== '' && $support === mikhpay_wa_status()['number']) {
            return "🆘 *Hubungi Admin*\n\nNomor admin sama dengan nomor bot ini. "
                . 'Sampaikan kendalamu di chat ini dengan menyertakan Order ID / kode voucher, '
                . 'admin akan membacanya dari HP nomor ini.';
        }
        return "🆘 *Hubungi Admin*\n\nChat admin via WhatsApp: " . $url . "\n"
            . 'Sertakan Order ID / kode voucher bila soal pesanan, supaya cepat dicek.';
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
            $text = "⏰ *Voucher kamu mau habis*\n\n"
                . 'Paket: *' . (string)($trans['profile'] ?? '') . "*\n"
                . 'Kode: *' . (string)$trans['username'] . "*\n"
                . 'Sisa masa aktif: *' . mikhpay_tg_human_duration($remaining) . "*\n\n"
                . 'Ketik *menu* untuk beli lagi, bayar QRIS, kode baru langsung '
                . "dikirim ke chat ini.\nBalas *STOP* untuk berhenti menerima pengingat.";
            if (mikhpay_wa_enqueue($trans['whatsapp_number'], $text)) {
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
        $text .= "\n\nKetik *voucher saya* untuk voucher nomor ini, *status* cek pesanan, "
            . '*batal* membatalkan, *hubungi admin* kontak admin, *bantuan* semua perintah.';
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
        // Perintah teks dinormalisasi: emoji/simbol di depan diabaikan
        // ("🎫 Voucher Saya" dari tombol pintas tetap dikenali).
        $command = trim(preg_replace('/[^a-z0-9 ]+/', ' ', $lower));
        $command = preg_replace('/\s+/', ' ', $command);

        if (in_array($command, ['stop', 'berhenti', 'unsubscribe'], true)) {
            mikhpay_wa_reminder_optin_set($number, 'out');
            return ['text' => 'Pengingat voucher mau habis dimatikan untuk nomor ini. '
                . 'Ketik *menu* bila ingin beli voucher, atau *YA* sesudah membeli '
                . 'bila ingin mengaktifkannya lagi.'];
        }
        if (in_array($command, ['ya', 'iya', 'aktifkan pengingat'], true)) {
            $bought = false;
            foreach (mikhpay_wa_orders($number) as $order) {
                if (($order['status'] ?? '') === 'settlement') { $bought = true; break; }
            }
            if (!$bought) {
                return ['text' => 'Pengingat hanya untuk pelanggan yang sudah membeli '
                    . 'voucher lewat WhatsApp ini. Ketik *menu* untuk membeli, lalu '
                    . 'balas *YA* sesudah voucher terkirim.'];
            }
            mikhpay_wa_reminder_optin_set($number, 'in');
            return ['text' => "🔔 Pengingat aktif. Kamu akan dikabari di chat ini "
                . 'sebelum voucher yang dibeli lewat nomor ini habis. '
                . 'Balas *STOP* kapan saja untuk berhenti.'];
        }
        if (in_array($command, ['voucher saya', 'voucherku', 'voucher'], true)) {
            return ['text' => mikhpay_wa_my_vouchers_text($number)];
        }
        if (in_array($command, ['hubungi admin', 'admin', 'kontak admin'], true)) {
            return ['text' => mikhpay_wa_admin_contact_text()];
        }
        if (in_array($command, ['bantuan', 'help', 'perintah'], true)) {
            return ['text' => mikhpay_wa_help_text()];
        }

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
