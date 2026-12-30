<?php
/**
 * Bot Telegram pemesanan voucher MikhPay (opsional, default MATI).
 *
 * Generik untuk semua instalasi: tidak ada domain/username bot/token yang
 * di-hardcode. Cara utama mengaktifkan: menu admin "Aplikasi Telegram"
 * (tempel token -> Sambungkan; server memvalidasi getMe, membuat webhook
 * secret acak, menyimpan token+secret di pengaturan aplikasi/database,
 * lalu memasang setWebhook sendiri). Instalasi lama yang sudah mengisi
 * .env.php tetap bekerja sebagai fallback:
 *   TELEGRAM_BOT_TOKEN      token bot dari @BotFather
 *   TELEGRAM_WEBHOOK_SECRET string acak panjang (secret_token webhook)
 * Prioritas: database (menu aplikasi) lebih dulu, lalu .env.php.
 * Tombol Putuskan di menu menyimpan flag nonaktif yang mengalahkan
 * keduanya, jadi bot benar-benar mati tanpa mengedit berkas.
 * Opsional:
 *   TELEGRAM_ROUTER_SESSION nama sesi router (default: sesi pertama)
 *   MIKHPAY_PUBLIC_URL      URL publik instalasi, mis. https://contoh.com
 *                           (default: host dari request webhook)
 * Panduan lengkap: docs/telegram-bot.md
 *
 * Alur: /start -> tombol paket -> pesanan pending + QRIS nominal unik
 * (persis portal frontpage.php) -> pembayaran terverifikasi jalur yang
 * sudah ada (forwarder/GoPay -> processQrisSettlement) -> voucher dibuat
 * di MikroTik -> kode dikirim ke chat pembeli (mikhpay_tg_deliver_voucher,
 * dipanggil dari include/qris_core.php & process/cron_retry.php).
 * Admin terdeteksi (ID Admin Telegram) juga bisa /buatvoucher tanpa
 * bayar dan /putuskan (daftar voucher online, atau /putuskan <kode>)
 * untuk memutuskan koneksi voucher siapa
 * saja, keduanya dengan konfirmasi + audit log.
 */

if (!function_exists('mikhpay_tg_token')) {
    /**
     * Baca/tulis pengaturan aplikasi (AppSettings/database, pola yang sama
     * dengan qris_webhook_token & telegram_bot_token notifikasi). Nilai
     * rahasia tidak pernah ditulis ke .env.php dari web dan tidak pernah
     * dimasukkan ke HTML awal. Override global hanya untuk uji lokal.
     */
    function mikhpay_tg_setting($key) {
        if (isset($GLOBALS['mikhpay_tg_settings_override'])
            && is_array($GLOBALS['mikhpay_tg_settings_override'])) {
            $v = $GLOBALS['mikhpay_tg_settings_override'][$key] ?? '';
            return is_string($v) ? trim($v) : '';
        }
        if (!class_exists('App\\Models\\AppSettings')) {
            return '';
        }
        try {
            $v = (new \App\Models\AppSettings())->get($key, '');
        } catch (Throwable $e) {
            return '';
        }
        return is_string($v) ? trim($v) : '';
    }
    function mikhpay_tg_setting_set($key, $value) {
        if (isset($GLOBALS['mikhpay_tg_settings_override'])
            && is_array($GLOBALS['mikhpay_tg_settings_override'])) {
            $GLOBALS['mikhpay_tg_settings_override'][$key] = $value;
            return true;
        }
        if (!class_exists('App\\Models\\AppSettings')) {
            return false;
        }
        try {
            return (bool)(new \App\Models\AppSettings())->set($key, $value);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Token bot: database (menu Aplikasi Telegram) > .env.php (lama). */
    function mikhpay_tg_token() {
        $db = mikhpay_tg_setting('telegram_bot_token');
        return $db !== '' ? $db : trim((string)mikhmonEnv('TELEGRAM_BOT_TOKEN', ''));
    }
    function mikhpay_tg_webhook_secret() {
        $db = mikhpay_tg_setting('telegram_webhook_secret');
        return $db !== '' ? $db : trim((string)mikhmonEnv('TELEGRAM_WEBHOOK_SECRET', ''));
    }
    function mikhpay_tg_disabled() {
        return mikhpay_tg_setting('telegram_bot_disabled') === '1';
    }
    function mikhpay_tg_enabled() {
        return !mikhpay_tg_disabled()
            && mikhpay_tg_token() !== '' && mikhpay_tg_webhook_secret() !== '';
    }

    /** Metadata status untuk menu admin — tanpa nilai rahasia apa pun. */
    function mikhpay_tg_status() {
        $dbToken = mikhpay_tg_setting('telegram_bot_token') !== '';
        $dbSecret = mikhpay_tg_setting('telegram_webhook_secret') !== '';
        return [
            'connected' => mikhpay_tg_enabled(),
            'disabled' => mikhpay_tg_disabled(),
            'username' => mikhpay_tg_setting('telegram_bot_username'),
            'token_source' => $dbToken ? 'database'
                : (trim((string)mikhmonEnv('TELEGRAM_BOT_TOKEN', '')) !== '' ? 'env' : 'none'),
            'secret_source' => $dbSecret ? 'database'
                : (trim((string)mikhmonEnv('TELEGRAM_WEBHOOK_SECRET', '')) !== '' ? 'env' : 'none'),
        ];
    }

    /**
     * URL bot untuk tautan "Pesan lewat Bot Telegram" di portal publik.
     * Hanya bila bot benar-benar aktif (terhubung, tidak diputuskan) dan
     * username tersimpan valid; selain itu '' agar tautan tidak tampil.
     * Username berasal dari getMe saat Sambungkan, bukan hardcode.
     */
    function mikhpay_tg_portal_bot_url() {
        if (!mikhpay_tg_enabled()) {
            return '';
        }
        $username = ltrim(mikhpay_tg_setting('telegram_bot_username'), '@');
        if (!preg_match('/^[A-Za-z0-9_]{5,32}$/', $username)) {
            return '';
        }
        return 'https://t.me/' . $username;
    }

    /**
     * Tautan Hubungi Admin untuk bot: nomor WhatsApp Support yang sudah
     * diatur admin di pengaturan portal (portal_support_wa), tanpa
     * hardcode nomor siapa pun. '' bila belum diisi/tidak valid, agar
     * tombolnya tidak tampil.
     */
    function mikhpay_tg_admin_contact_url() {
        $digits = preg_replace('/[^0-9]/', '', mikhpay_tg_setting('portal_support_wa'));
        if (strlen($digits) < 9 || strlen($digits) > 15) {
            return '';
        }
        return 'https://wa.me/' . $digits;
    }

    /**
     * ID Telegram admin yang boleh membuat voucher tanpa bayar lewat bot:
     * daftar di pengaturan telegram_admin_ids (menu Aplikasi Telegram,
     * pisahkan koma), ditambah Chat ID notifikasi admin yang sudah ada
     * (telegram_chat_id) agar instalasi lama langsung terdeteksi.
     */
    function mikhpay_tg_admin_ids() {
        $ids = [];
        foreach (preg_split('/[^0-9]+/', mikhpay_tg_setting('telegram_admin_ids')) as $id) {
            if ($id !== '') $ids[] = $id;
        }
        $chatId = preg_replace('/[^0-9]/', '', mikhpay_tg_setting('telegram_chat_id'));
        if ($chatId !== '') $ids[] = $chatId;
        return array_values(array_unique($ids));
    }
    function mikhpay_tg_is_admin($userId) {
        $userId = preg_replace('/[^0-9]/', '', (string)$userId);
        return $userId !== '' && in_array($userId, mikhpay_tg_admin_ids(), true);
    }

    /** Direktori runtime; bisa dialihkan saat pengujian lokal. */
    function mikhpay_tg_base_dir() {
        return isset($GLOBALS['mikhpay_tg_base_dir'])
            ? rtrim($GLOBALS['mikhpay_tg_base_dir'], '/')
            : dirname(__DIR__);
    }

    /**
     * Panggil Bot API dengan token tertentu, kembalikan respons terdecode
     * (array) atau null bila jaringan gagal. Transport bisa diganti saat
     * pengujian lokal lewat $GLOBALS['mikhpay_tg_transport'] =
     * callable($method, $params, $token): bool|array sehingga uji tidak
     * butuh token asli / jaringan.
     */
    function mikhpay_tg_api_raw($token, $method, $params) {
        if (isset($GLOBALS['mikhpay_tg_transport']) && is_callable($GLOBALS['mikhpay_tg_transport'])) {
            $res = call_user_func($GLOBALS['mikhpay_tg_transport'], $method, $params, $token);
            return is_array($res) ? $res : ['ok' => (bool)$res];
        }
        if ($token === '') {
            return null;
        }
        // sendPhoto: unggah PNG lokal sebagai multipart; string QRIS
        // tidak pernah dikirim ke layanan gambar pihak ketiga.
        if (!empty($params['_photo_png'])) {
            $png = $params['_photo_png'];
            unset($params['_photo_png']);
            $boundary = '----mikhpay' . bin2hex(random_bytes(12));
            $body = '';
            foreach ($params as $key => $value) {
                $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $key . "\"\r\n\r\n"
                    . (is_array($value) ? json_encode($value) : (string)$value) . "\r\n";
            }
            $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"photo\"; filename=\"qris.png\"\r\n"
                . "Content-Type: image/png\r\n\r\n" . $png . "\r\n--" . $boundary . "--\r\n";
            $context = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => 'Content-Type: multipart/form-data; boundary=' . $boundary . "\r\n",
                    'content' => $body,
                    'timeout' => 15,
                    'ignore_errors' => true,
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $result = @file_get_contents('https://api.telegram.org/bot' . $token . '/' . $method, false, $context);
            if ($result === false) {
                writeAppLog('TELEGRAM_BOT_ERROR', 'Gagal memanggil Bot API: ' . $method);
                return null;
            }
            $decoded = json_decode($result, true);
            return is_array($decoded) ? $decoded : null;
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => json_encode($params),
                'timeout' => 8,
                'ignore_errors' => true,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $result = @file_get_contents('https://api.telegram.org/bot' . $token . '/' . $method, false, $context);
        if ($result === false) {
            writeAppLog('TELEGRAM_BOT_ERROR', 'Gagal memanggil Bot API: ' . $method);
            return null;
        }
        $decoded = json_decode($result, true);
        return is_array($decoded) ? $decoded : null;
    }

    function mikhpay_tg_api($method, $params) {
        $res = mikhpay_tg_api_raw(mikhpay_tg_token(), $method, $params);
        return is_array($res) && !empty($res['ok']);
    }

    /** Host[:port] valid untuk URL publik (tanpa userinfo/path). */
    function mikhpay_tg_valid_host($host) {
        return (bool)preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)*|\[[0-9A-Fa-f:]+\])(?::[0-9]{1,5})?$/', (string)$host);
    }

    /**
     * Normalisasi alamat webhook yang diketik admin di menu: terima
     * https://host[/direktori] atau URL penuh .../telegram_webhook.php.
     * Wajib HTTPS, tanpa userinfo/query/fragment. '' bila tidak valid.
     */
    function mikhpay_tg_normalize_webhook_url($url) {
        $url = trim((string)$url);
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            return '';
        }
        $host = (string)$parts['host'];
        if (strpos($host, ':') !== false) {
            $host = '[' . $host . ']';
        }
        if (!empty($parts['port'])) {
            if ((int)$parts['port'] < 1 || (int)$parts['port'] > 65535) {
                return '';
            }
            $host .= ':' . (int)$parts['port'];
        }
        if (!mikhpay_tg_valid_host($host)) {
            return '';
        }
        $path = rtrim((string)($parts['path'] ?? ''), '/');
        if ($path === '' || substr($path, -strlen('/telegram_webhook.php')) !== '/telegram_webhook.php') {
            $path .= '/telegram_webhook.php';
        }
        return 'https://' . $host . $path;
    }

    /** Basis URL publik tersimpan: .env.php > menu aplikasi (database). */
    function mikhpay_tg_saved_public_base() {
        $base = trim((string)mikhmonEnv('MIKHPAY_PUBLIC_URL', ''));
        if ($base === '') {
            $base = mikhpay_tg_setting('telegram_public_url');
        }
        return rtrim($base, '/');
    }

    /**
     * URL webhook instalasi ini (tanpa hardcode domain), berurutan:
     * MIKHPAY_PUBLIC_URL (.env.php) > alamat yang disimpan admin lewat
     * menu Aplikasi Telegram > turunan request admin saat ini.
     *
     * Di belakang tunnel/reverse proxy (mis. Cloudflare Tunnel) PHP
     * hanya melihat HTTP lokal, jadi skema+host publik dibaca dari
     * header forwarded (X-Forwarded-Proto/Host, Forwarded, CF-Visitor)
     * HANYA bila koneksi langsung datang dari alamat privat/loopback
     * (proxy lokal) — dari internet header itu bisa dipalsukan, jadi
     * diabaikan. Host forwarded tetap divalidasi ketat. Bila skema
     * tetap http tapi host-nya domain publik, dinaikkan ke https:
     * Telegram memang hanya mengirim webhook ke HTTPS bersertifikat
     * valid untuk domain itu, dan Sambungkan hanya bisa ditekan admin
     * login + CSRF; bila domain itu ternyata tidak punya HTTPS,
     * setWebhook gagal dengan pesan jelas. Host lokal/IP/.test tetap
     * http sehingga ditolak pemanggil, dan admin bisa mengoreksi
     * alamatnya langsung di kolom menu (tersimpan, tanpa edit berkas).
     */
    function mikhpay_tg_webhook_url() {
        $base = mikhpay_tg_saved_public_base();
        if ($base !== '') {
            $normalized = mikhpay_tg_normalize_webhook_url($base);
            if ($normalized !== '') {
                return $normalized;
            }
        }
        $host = isset($_SERVER['HTTP_HOST']) ? trim((string)$_SERVER['HTTP_HOST'])
            : (isset($_SERVER['SERVER_NAME']) ? trim((string)$_SERVER['SERVER_NAME']) : '');
        $scheme = 'http';
        if ((!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (string)$_SERVER['SERVER_PORT'] === '443')) {
            $scheme = 'https';
        }
        $remoteAddr = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '';
        $trustedProxy = $remoteAddr === ''
            || filter_var($remoteAddr, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        if ($trustedProxy) {
            $forwardedProto = '';
            $forwardedHost = '';
            if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
                $forwardedProto = strtolower(trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_PROTO'])[0]));
            }
            if (!empty($_SERVER['HTTP_X_FORWARDED_HOST'])) {
                $forwardedHost = trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_HOST'])[0]);
            }
            if (!empty($_SERVER['HTTP_FORWARDED'])) {
                $first = explode(',', (string)$_SERVER['HTTP_FORWARDED'])[0];
                foreach (explode(';', $first) as $pair) {
                    $kv = explode('=', $pair, 2);
                    if (count($kv) !== 2) {
                        continue;
                    }
                    $k = strtolower(trim($kv[0]));
                    $v = trim(trim($kv[1]), '"');
                    if ($k === 'proto' && $forwardedProto === '') {
                        $forwardedProto = strtolower($v);
                    } elseif ($k === 'host' && $forwardedHost === '') {
                        $forwardedHost = $v;
                    }
                }
            }
            if ($forwardedProto === '' && !empty($_SERVER['HTTP_CF_VISITOR'])) {
                $cf = json_decode((string)$_SERVER['HTTP_CF_VISITOR'], true);
                if (is_array($cf) && isset($cf['scheme'])) {
                    $forwardedProto = strtolower(trim((string)$cf['scheme']));
                }
            }
            if (in_array($forwardedProto, ['http', 'https'], true)) {
                $scheme = $forwardedProto;
            }
            if ($forwardedHost !== '' && mikhpay_tg_valid_host($forwardedHost)) {
                $host = $forwardedHost;
            }
        }
        if (!mikhpay_tg_valid_host($host)) {
            return '';
        }
        // Buang port bawaan yang bertabrakan dengan skema publik
        // (mis. host lokal :80 di belakang tunnel HTTPS).
        if ($scheme === 'https' && substr($host, -3) === ':80') {
            $host = substr($host, 0, -3);
        } elseif ($scheme === 'http' && substr($host, -4) === ':443') {
            $host = substr($host, 0, -4);
        }
        if ($scheme === 'http') {
            $bareHost = preg_replace('/:\d+$/', '', $host);
            $tld = strtolower((string)substr(strrchr($bareHost, '.'), 1));
            if (strpos($bareHost, '.') !== false
                && filter_var(trim($bareHost, '[]'), FILTER_VALIDATE_IP) === false
                && !in_array($tld, ['local', 'test', 'lan', 'internal', 'home', 'arpa', 'invalid', 'example'], true)) {
                $scheme = 'https';
            }
        }
        $scriptDir = str_replace('\\', '/', dirname(isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : '/admin.php'));
        if ($scriptDir === '.' || $scriptDir === '') {
            $scriptDir = '/';
        }
        return $scheme . '://' . $host . rtrim($scriptDir, '/') . '/telegram_webhook.php';
    }

    /**
     * Sambungkan bot dari menu admin: validasi token (getMe), buat
     * webhook secret acak, simpan token+secret+username di database,
     * pasang setWebhook. Token kosong = pakai token tersimpan (pasang
     * ulang). Mengembalikan [sukses, pesan, username]; pesan & log tidak
     * pernah memuat token/secret.
     */
    function mikhpay_tg_connect($token, $webhookUrl) {
        $token = trim((string)$token);
        if ($token === '') {
            $token = mikhpay_tg_token();
        }
        if ($token === '') {
            return [false, 'Tempel token bot dari @BotFather dulu.', ''];
        }
        $webhookUrl = mikhpay_tg_normalize_webhook_url($webhookUrl);
        if ($webhookUrl === '') {
            return [false, 'Alamat webhook wajib HTTPS yang valid, mis. https://domain-anda.com/telegram_webhook.php. Periksa kolom Alamat Webhook lalu coba lagi.', ''];
        }
        $me = mikhpay_tg_api_raw($token, 'getMe', []);
        if (!is_array($me) || empty($me['ok']) || empty($me['result']['username'])) {
            writeAppLog('TELEGRAM_BOT_CONNECT_FAILED', 'Validasi token bot (getMe) gagal dari menu Aplikasi Telegram.');
            return [false, 'Token tidak diterima Telegram. Periksa token dari @BotFather lalu coba lagi.', ''];
        }
        $username = (string)$me['result']['username'];
        $secret = bin2hex(random_bytes(32));
        // Simpan dulu sebelum setWebhook: webhook yang terpasang harus
        // selalu cocok dengan secret yang endpoint kenal.
        // Simpan basis alamat publik agar Tes Koneksi & tautan
        // pembayaran memakai alamat yang sama walau admin berikutnya
        // membuka panel lewat alamat lokal.
        mikhpay_tg_setting_set('telegram_public_url',
            substr($webhookUrl, 0, -strlen('/telegram_webhook.php')));
        if (!mikhpay_tg_setting_set('telegram_bot_token', $token)
            || !mikhpay_tg_setting_set('telegram_webhook_secret', $secret)
            || !mikhpay_tg_setting_set('telegram_bot_username', $username)
            || !mikhpay_tg_setting_set('telegram_bot_disabled', '')) {
            writeAppLog('TELEGRAM_BOT_CONNECT_FAILED', 'Gagal menyimpan pengaturan bot dari menu Aplikasi Telegram.');
            return [false, 'Gagal menyimpan pengaturan. Periksa izin tulis folder data/.', ''];
        }
        $hook = mikhpay_tg_api_raw($token, 'setWebhook', [
            'url' => $webhookUrl,
            'secret_token' => $secret,
            'allowed_updates' => ['message', 'callback_query'],
        ]);
        if (!is_array($hook) || empty($hook['ok'])) {
            writeAppLog('TELEGRAM_BOT_CONNECT_FAILED', 'setWebhook gagal untuk bot @' . $username . ' dari menu Aplikasi Telegram.');
            return [false, 'Token valid (@' . $username . ') dan tersimpan, tapi memasang webhook gagal. Pastikan server bisa diakses publik lewat HTTPS, lalu tekan Sambungkan lagi.', $username];
        }
        // Shortcut chat: daftar perintah (muncul saat mengetik "/") +
        // tombol menu di samping kolom ketik. Kegagalan di sini tidak
        // membatalkan sambungan — bot tetap bekerja tanpa shortcut.
        mikhpay_tg_install_shortcuts($token);
        writeAppLog('TELEGRAM_BOT_CONNECTED', 'Bot Telegram @' . $username . ' terhubung dari menu Aplikasi Telegram.');
        return [true, 'Bot @' . $username . ' terhubung. Chat bot itu lalu ketik /start untuk uji.', $username];
    }

    /** Tes koneksi: getMe + getWebhookInfo, tanpa mengirim pesan. */
    function mikhpay_tg_test() {
        $token = mikhpay_tg_token();
        if ($token === '') {
            return [false, 'Belum ada token bot. Tempel token lalu tekan Sambungkan.', ''];
        }
        $me = mikhpay_tg_api_raw($token, 'getMe', []);
        if (!is_array($me) || empty($me['ok']) || empty($me['result']['username'])) {
            return [false, 'Token bot tidak diterima Telegram (mungkin sudah di-revoke di @BotFather).', ''];
        }
        $username = (string)$me['result']['username'];
        if (mikhpay_tg_disabled()) {
            return [false, 'Bot @' . $username . ' valid, tapi pemesanan sedang diputuskan dari menu ini. Tekan Sambungkan untuk mengaktifkan lagi.', $username];
        }
        $info = mikhpay_tg_api_raw($token, 'getWebhookInfo', []);
        $url = is_array($info) && !empty($info['ok']) ? (string)($info['result']['url'] ?? '') : '';
        if ($url === '') {
            return [false, 'Bot @' . $username . ' valid, tapi webhook belum terpasang. Tekan Sambungkan.', $username];
        }
        if ($url !== mikhpay_tg_webhook_url()) {
            return [false, 'Webhook bot @' . $username . ' menunjuk ke alamat lain. Tekan Sambungkan untuk memasangnya ke instalasi ini.', $username];
        }
        $pending = (int)($info['result']['pending_update_count'] ?? 0);
        return [true, 'Bot @' . $username . ' terhubung, webhook aktif di instalasi ini'
            . ($pending > 0 ? ' (' . $pending . ' update antre).' : '.'), $username];
    }

    /**
     * Putuskan pemesanan via bot: hapus webhook + flag nonaktif (mengalahkan
     * token/secret .env.php lama). Token TIDAK dihapus — token yang sama
     * dipakai notifikasi admin; Sambungkan mengaktifkan lagi tanpa tempel
     * ulang.
     */
    /** Pasang shortcut perintah + tombol menu bot (setMyCommands). */
    function mikhpay_tg_install_shortcuts($token) {
        $commands = mikhpay_tg_api_raw($token, 'setMyCommands', [
            'commands' => [
                ['command' => 'start', 'description' => 'Pilih paket voucher'],
                ['command' => 'paket', 'description' => 'Lihat daftar paket'],
                ['command' => 'status', 'description' => 'Cek pesanan / kirim ulang kode'],
                ['command' => 'voucher', 'description' => 'Voucher saya & putuskan koneksi'],
                ['command' => 'batal', 'description' => 'Batalkan pesanan pending'],
                ['command' => 'admin', 'description' => 'Hubungi admin / menu admin'],
                ['command' => 'buatvoucher', 'description' => 'Admin: buat voucher tanpa bayar'],
                ['command' => 'putuskan', 'description' => 'Admin: putuskan koneksi voucher'],
                ['command' => 'bantuan', 'description' => 'Cara membeli voucher'],
                ['command' => 'kirim_ulang', 'description' => 'Kirim ulang kode voucher terakhir'],
                ['command' => 'ya', 'description' => 'Aktifkan pengingat voucher mau habis'],
                ['command' => 'stop', 'description' => 'Berhenti menerima pengingat'],
            ],
        ]);
        $menu = mikhpay_tg_api_raw($token, 'setChatMenuButton', [
            'menu_button' => ['type' => 'commands'],
        ]);
        if (empty($commands['ok']) || empty($menu['ok'])) {
            writeAppLog('TELEGRAM_BOT_ERROR', 'Gagal memasang shortcut perintah bot (bot tetap terhubung).');
            return false;
        }
        return true;
    }

    function mikhpay_tg_disconnect() {
        $token = mikhpay_tg_token();
        if ($token !== '') {
            mikhpay_tg_api_raw($token, 'deleteWebhook', ['drop_pending_updates' => false]);
            mikhpay_tg_api_raw($token, 'deleteMyCommands', []);
        }
        mikhpay_tg_setting_set('telegram_webhook_secret', '');
        mikhpay_tg_setting_set('telegram_bot_disabled', '1');
        writeAppLog('TELEGRAM_BOT_DISCONNECTED', 'Bot Telegram pemesanan diputuskan dari menu Aplikasi Telegram.');
        return [true, 'Bot diputuskan. Pelanggan tidak bisa pesan lewat Telegram sampai Anda menekan Sambungkan lagi. Notifikasi admin tidak berubah.'];
    }

    /**
     * Keyboard shortcut persisten di bawah kolom ketik. Menempel pada
     * pesan teks (bukan pesan bertombol inline — Telegram hanya
     * mengizinkan satu reply_markup per pesan) dan tetap tampil sampai
     * diganti; labelnya dikenali mikhpay_tg_handle_update.
     */
    function mikhpay_tg_shortcut_keyboard() {
        $rows = [
            [['text' => '📦 Paket'], ['text' => '🎫 Voucher Saya']],
            [['text' => '🧾 Status'], ['text' => '❌ Batal']],
        ];
        // Tombol Hubungi Admin hanya bila kontak admin sudah diatur.
        $rows[] = mikhpay_tg_admin_contact_url() !== ''
            ? [['text' => '❓ Bantuan'], ['text' => '🆘 Hubungi Admin']]
            : [['text' => '❓ Bantuan']];
        return [
            'keyboard' => $rows,
            'resize_keyboard' => true,
            'is_persistent' => true,
        ];
    }

    /** Hubungi Admin: tombol WhatsApp dari pengaturan instalasi. */
    function mikhpay_tg_handle_admin($chatId) {
        $url = mikhpay_tg_admin_contact_url();
        if ($url === '') {
            return mikhpay_tg_send($chatId,
                'Kontak admin belum diatur di instalasi ini. '
                . 'Sampaikan kendalamu ke admin lewat jalur yang biasa kamu pakai, '
                . 'sertakan Order ID bila soal pesanan.', null, true);
        }
        return mikhpay_tg_send($chatId,
            "🆘 <b>Hubungi Admin</b>\n\nTekan tombol di bawah untuk chat admin via WhatsApp. "
            . 'Sertakan Order ID / kode voucher bila soal pesanan, supaya cepat dicek.',
            [[['text' => '💬 Chat Admin via WhatsApp', 'url' => $url]]]);
    }

    /** Tombol Hubungi Admin: URL WhatsApp bila diatur, selain itu callback. */
    function mikhpay_tg_admin_button() {
        $url = mikhpay_tg_admin_contact_url();
        return $url !== ''
            ? ['text' => '🆘 Hubungi Admin', 'url' => $url]
            : ['text' => '🆘 Hubungi Admin', 'callback_data' => 'tg:admin'];
    }

    /** Tombol perintah utama (chat acak & bantuan). */
    function mikhpay_tg_command_keyboard($includeHelp = true) {
        $rows = [
            [
                ['text' => '📦 Paket', 'callback_data' => 'tg:packages'],
                ['text' => '🎫 Voucher Saya', 'callback_data' => 'tg:voucher'],
            ],
            [['text' => '🧾 Cek Status', 'callback_data' => 'tg:status']],
        ];
        if ($includeHelp) {
            $rows[1][] = ['text' => '❓ Bantuan', 'callback_data' => 'tg:help'];
        }
        return $rows;
    }

    /** Error pembuatan pesanan bertombol Paket + Hubungi Admin. */
    function mikhpay_tg_send_order_error($chatId, $error) {
        return mikhpay_tg_send($chatId, '⚠️ ' . htmlspecialchars((string)$error),
            [[
                ['text' => '📦 Paket', 'callback_data' => 'tg:packages'],
                mikhpay_tg_admin_button(),
            ]]);
    }

    /** Balasan gangguan generik bertombol Hubungi Admin + Paket. */
    function mikhpay_tg_send_generic_error($chatId) {
        return mikhpay_tg_send($chatId,
            '⚠️ Maaf, bot sedang ada gangguan dan pesanmu belum bisa diproses. '
            . 'Coba lagi sebentar lagi, atau hubungi admin bila mendesak.',
            [[
                mikhpay_tg_admin_button(),
                ['text' => '📦 Paket', 'callback_data' => 'tg:packages'],
            ]]);
    }

    /**
     * Pilihan pengingat masa habis per chat di data/:
     * '' = belum memilih, 'in' = opt-in (YA/Ingatkan Saya sesudah
     * membeli), 'out' = opt-out (STOP). Kunci chat disimpan ter-hash.
     * Voucher lama yang terkirim sebelum opt-in ada (sudah ada
     * telegram_delivered_at tetapi belum pernah ditawari pengingat)
     * tetap diingatkan sekali seperti sebelumnya, kecuali chatnya
     * sudah STOP — pelanggan lama tidak dirugikan mendadak.
     */
    function mikhpay_tg_reminder_optin_file() {
        return mikhpay_tg_base_dir() . '/data/telegram_reminder_optin.json';
    }
    function mikhpay_tg_reminder_optin_state($chatId) {
        $data = json_decode((string)@file_get_contents(mikhpay_tg_reminder_optin_file()), true);
        $entry = is_array($data) ? ($data[hash('sha256', (string)$chatId)] ?? null) : null;
        return is_array($entry) ? (string)($entry['state'] ?? '') : '';
    }
    function mikhpay_tg_reminder_optin_set($chatId, $state) {
        if ((string)$chatId === '' || !in_array($state, ['in', 'out'], true)) return false;
        $file = mikhpay_tg_reminder_optin_file();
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
        $data[hash('sha256', (string)$chatId)] = ['state' => $state, 'updated_at' => time()];
        if (count($data) > 5000) {
            uasort($data, function ($a, $b) {
                return (int)($b['updated_at'] ?? 0) <=> (int)($a['updated_at'] ?? 0);
            });
            $data = array_slice($data, 0, 5000, true);
        }
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        return true;
    }
    /** Boleh diingatkan? Opt-in, atau voucher lama pra-opt-in. */
    function mikhpay_tg_reminder_allowed($trans) {
        $state = mikhpay_tg_reminder_optin_state($trans['telegram_chat_id'] ?? '');
        if ($state === 'in') return true;
        if ($state === 'out') return false;
        return !empty($trans['telegram_delivered_at'])
            && empty($trans['telegram_reminder_offered_at']);
    }

    /**
     * Jeda minimum kirim ulang kode per chat (anti-spam, di luar batas
     * laju umum webhook): 60 detik sejak kirim ulang terakhir.
     * Mengembalikan sisa detik, atau 0 bila boleh (dan mencatatnya).
     */
    function mikhpay_tg_resend_wait($chatId, $now = null) {
        $now = $now === null ? time() : (int)$now;
        if ((string)$chatId === '') return 0;
        $file = mikhpay_tg_base_dir() . '/data/telegram_resend.json';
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
        $key = hash('sha256', (string)$chatId);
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
     * Batas laju webhook: balasan "terlalu banyak pesan" cukup sekali
     * per jendela per chat, bukan membalas tiap pesan spam. $state
     * adalah keadaan webhook (diubah di tempat, disimpan pemanggil).
     */
    function mikhpay_tg_rate_limit_should_notify(&$state, $chatId, $now = null) {
        $now = $now === null ? time() : (int)$now;
        if (!isset($state['rate_notified']) || !is_array($state['rate_notified'])) {
            $state['rate_notified'] = [];
        }
        foreach ($state['rate_notified'] as $id => $ts) {
            if (($now - (int)$ts) >= 600) unset($state['rate_notified'][$id]);
        }
        if (isset($state['rate_notified'][(string)$chatId])) {
            return false;
        }
        $state['rate_notified'][(string)$chatId] = $now;
        return true;
    }

    function mikhpay_tg_send($chatId, $text, $keyboard = null, $withShortcuts = false) {
        $params = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];
        if ($keyboard !== null) {
            $params['reply_markup'] = ['inline_keyboard' => $keyboard];
        } elseif ($withShortcuts) {
            $params['reply_markup'] = mikhpay_tg_shortcut_keyboard();
        }
        return mikhpay_tg_api('sendMessage', $params);
    }

    function mikhpay_tg_rupiah($amount) {
        return 'Rp ' . number_format((float)$amount, 0, ',', '.');
    }

    /** Sesi router tujuan bot: env, atau sesi pertama yang terkonfigurasi. */
    function mikhpay_tg_router_session() {
        global $data;
        if (!isset($data)) {
            @include_once(__DIR__ . '/config.php');
        }
        $wanted = trim((string)mikhmonEnv('TELEGRAM_ROUTER_SESSION', ''));
        if ($wanted !== '' && isset($data[$wanted])) {
            return $wanted;
        }
        foreach (array_keys(is_array($data) ? $data : []) as $key) {
            if ($key !== 'mikhmon') {
                return $key;
            }
        }
        return '';
    }

    /**
     * Daftar paket berbayar dari router (cache profil portal dipakai ulang
     * bila masih segar). Mengembalikan [] bila router offline/tidak ada.
     */
    function mikhpay_tg_profiles() {
        if (isset($GLOBALS['mikhpay_tg_profiles_override'])) {
            return $GLOBALS['mikhpay_tg_profiles_override'];
        }
        global $data;
        $session = mikhpay_tg_router_session();
        if ($session === '' || !isset($data[$session])) {
            return [];
        }
        $cacheFile = mikhpay_tg_base_dir() . '/data/profile_cache_'
            . preg_replace('/[^a-zA-Z0-9]/', '', $session) . '.json';
        if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 300) {
            $cached = json_decode((string)@file_get_contents($cacheFile), true);
            if (is_array($cached) && isset($cached['profiles']) && is_array($cached['profiles'])) {
                return $cached['profiles'];
            }
        }
        include_once(__DIR__ . '/../lib/routeros_api.class.php');
        $iphost = explode('!', $data[$session][1])[1];
        $userhost = explode('@|@', $data[$session][2])[1];
        $passwdhost = explode('#|#', $data[$session][3])[1];
        $currency = explode('&', $data[$session][6])[1];
        $api = new RouterosAPI();
        $api->debug = false;
        if (!@$api->connect($iphost, $userhost, decrypt($passwdhost))) {
            writeAppLog('TELEGRAM_BOT_ERROR', 'Gagal koneksi MikroTik untuk daftar paket bot.');
            return [];
        }
        $raw = $api->comm('/ip/hotspot/user/profile/print', [
            '.proplist' => 'name,shared-users,rate-limit,on-login',
        ]);
        $api->disconnect();
        $profiles = [];
        if (is_array($raw)) {
            foreach ($raw as $prof) {
                if (!isset($prof['name']) || $prof['name'] === 'default') {
                    continue;
                }
                $exploded = explode(',', isset($prof['on-login']) ? $prof['on-login'] : '');
                $price = isset($exploded[2]) ? (float)$exploded[2] : 0;
                if ($price <= 0) {
                    continue;
                }
                $profiles[] = [
                    'name' => $prof['name'],
                    'shared_users' => isset($prof['shared-users']) ? $prof['shared-users'] : '1',
                    'rate_limit' => isset($prof['rate-limit']) ? $prof['rate-limit'] : 'Unlimited',
                    'price' => $price,
                    'validity' => isset($exploded[3]) ? $exploded[3] : '',
                    'currency' => $currency,
                ];
            }
            usort($profiles, function ($a, $b) {
                return $a['price'] <=> $b['price'];
            });
            @file_put_contents($cacheFile, json_encode(['profiles' => $profiles, 'cached_at' => time()]));
        }
        return $profiles;
    }

    /** Semua berkas transaksi, pola yang sama dengan portal/settlement. */
    function mikhpay_tg_trans_files() {
        $dir = mikhpay_tg_base_dir() . '/voucher/';
        if (!is_dir($dir)) {
            return [];
        }
        return array_merge(glob($dir . 'trans-*.json') ?: [], glob($dir . 'trans-*.php') ?: []);
    }

    /** Pesanan pending aktif milik satu chat (satu pending per pembeli). */
    function mikhpay_tg_pending_order($chatId) {
        $now = time();
        foreach (mikhpay_tg_trans_files() as $file) {
            $trans = readTransactionFile($file);
            if (!$trans || ($trans['status'] ?? '') !== 'pending') {
                continue;
            }
            if ((string)($trans['telegram_chat_id'] ?? '') !== (string)$chatId) {
                continue;
            }
            if (($now - (int)($trans['created_at'] ?? 0)) < MIKHPAY_ORDER_TTL) {
                return $trans;
            }
        }
        return null;
    }

    /** Pesanan pending aktif milik satu sesi browser (chat web). */
    function mikhpay_webchat_pending_order($sessionId) {
        if ((string)$sessionId === '') return null;
        $now = time();
        foreach (mikhpay_tg_trans_files() as $file) {
            $trans = readTransactionFile($file);
            if (!$trans || ($trans['status'] ?? '') !== 'pending') continue;
            if ((string)($trans['session_id'] ?? '') !== (string)$sessionId) continue;
            if (($now - (int)($trans['created_at'] ?? 0)) < MIKHPAY_ORDER_TTL) return $trans;
        }
        return null;
    }

    /** Pesanan terakhir milik satu sesi browser, apa pun statusnya (pulihkan lunas). */
    function mikhpay_webchat_latest_order($sessionId) {
        if ((string)$sessionId === '') return null;
        $latest = null;
        foreach (mikhpay_tg_trans_files() as $file) {
            $trans = readTransactionFile($file);
            if (!$trans || (string)($trans['session_id'] ?? '') !== (string)$sessionId) continue;
            if (($trans['channel'] ?? '') !== 'webchat') continue;
            if ($latest === null || (int)($trans['created_at'] ?? 0) >= (int)($latest['created_at'] ?? 0)) $latest = $trans;
        }
        return $latest;
    }

    /** Pesanan terakhir milik satu chat, apa pun statusnya. */
    function mikhpay_tg_latest_order($chatId) {
        $latest = null;
        foreach (mikhpay_tg_trans_files() as $file) {
            $trans = readTransactionFile($file);
            if (!$trans || (string)($trans['telegram_chat_id'] ?? '') !== (string)$chatId) {
                continue;
            }
            if ($latest === null || (int)($trans['created_at'] ?? 0) >= (int)($latest['created_at'] ?? 0)) {
                $latest = $trans;
            }
        }
        return $latest;
    }

    /**
     * Batas global pesanan baru per harga — berkas & kunci yang sama dengan
     * portal (data/checkout_rate_limit.json) supaya bot dan portal berbagi
     * kuota kode unik, bukan menggandakannya.
     */
    function mikhpay_tg_checkout_rate_allow($basePrice) {
        $dir = mikhpay_tg_base_dir() . '/data';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $file = $dir . '/checkout_rate_limit.json';
        $now = time();
        $key = 'price:' . (int)$basePrice;
        $fp = @fopen($file, 'c+');
        if (!$fp || !flock($fp, LOCK_EX)) {
            if ($fp) fclose($fp);
            writeAppLog('TELEGRAM_BOT_ERROR', 'Batas checkout bot dilewati terbuka (berkas/kunci gagal).');
            return true;
        }
        $size = @filesize($file);
        $data = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
        if (!is_array($data)) $data = [];
        foreach ($data as $k => $stamps) {
            if (!is_array($stamps)) { unset($data[$k]); continue; }
            $data[$k] = array_values(array_filter($stamps, function ($t) use ($now) {
                return ($now - (int)$t) < 600;
            }));
            if (empty($data[$k])) unset($data[$k]);
        }
        $allowed = count($data[$key] ?? []) < 30;
        if ($allowed) {
            $data[$key][] = $now;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($data));
            fflush($fp);
        }
        flock($fp, LOCK_UN);
        fclose($fp);
        return $allowed;
    }

    /**
     * Daftar tunggu kabar GoPay aktif lagi: hanya chat yang pesanannya
     * ditolak gerbang GoPay expired yang dicatat (bukan broadcast semua
     * pengguna). Dedupe per chat, kedaluwarsa 24 jam, dibatasi 500 chat
     * tertua dibuang. Berkas di data/ pola yang sama dengan state bot.
     */
    function mikhpay_tg_gopay_waiters_file() {
        return mikhpay_tg_base_dir() . '/data/telegram_gopay_waiters.json';
    }

    function mikhpay_tg_record_gopay_waiter($chatId) {
        $dir = mikhpay_tg_base_dir() . '/data';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $fp = @fopen(mikhpay_tg_gopay_waiters_file(), 'c+');
        if (!$fp || !flock($fp, LOCK_EX)) {
            if ($fp) fclose($fp);
            return false;
        }
        $size = (int)(fstat($fp)['size'] ?? 0);
        $waiters = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
        if (!is_array($waiters)) $waiters = [];
        $now = time();
        foreach ($waiters as $id => $ts) {
            if (($now - (int)$ts) >= 86400) unset($waiters[$id]);
        }
        $waiters[(string)$chatId] = $now;
        if (count($waiters) > 500) {
            asort($waiters);
            $waiters = array_slice($waiters, -500, null, true);
        }
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($waiters));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        return true;
    }

    /**
     * GoPay kembali aktif: kabari sekali saja chat yang sempat ditolak
     * (belum kedaluwarsa 24 jam), lengkap tombol paket. Daftar diklaim
     * dan dikosongkan di bawah kunci sebelum mengirim, jadi pemanggilan
     * bersamaan/berulang tidak menggandakan kabar dan kejadian berikutnya
     * mulai dari daftar kosong. Mengembalikan jumlah terkirim.
     */
    function mikhpay_tg_notify_gopay_recovered() {
        if (!mikhpay_tg_enabled()) {
            return 0;
        }
        $file = mikhpay_tg_gopay_waiters_file();
        if (!file_exists($file)) {
            return 0;
        }
        $fp = @fopen($file, 'c+');
        if (!$fp || !flock($fp, LOCK_EX)) {
            if ($fp) fclose($fp);
            return 0;
        }
        $size = (int)(fstat($fp)['size'] ?? 0);
        $waiters = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
        ftruncate($fp, 0);
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        if (!is_array($waiters)) {
            return 0;
        }
        $now = time();
        $sent = 0;
        foreach ($waiters as $chatId => $ts) {
            if (($now - (int)$ts) >= 86400) {
                continue;
            }
            if (mikhpay_tg_send($chatId,
                "✅ <b>Pembayaran QRIS sudah bisa lagi!</b>\n\n"
                . 'Maaf atas gangguannya — pembayaran otomatis tadi sempat '
                . 'pemeliharaan dan sekarang sudah aktif kembali. '
                . 'Silakan pilih paket untuk membeli voucher.',
                [[['text' => '📦 Lihat Paket', 'callback_data' => 'tg:packages']]])) {
                $sent++;
            }
        }
        if ($sent > 0) {
            writeAppLog('TELEGRAM_BOT_GOPAY_RECOVERED',
                'Kabar GoPay aktif lagi dikirim ke ' . $sent . ' chat yang sempat ditolak.');
        }
        return $sent;
    }

    /**
     * Buat pesanan pending + QRIS nominal unik, meniru persis checkout
     * portal: harga dibaca ulang dari router, gerbang token GoPay,
     * alokasi kode unik 1-99 di bawah settlement.lock.
     * Mengembalikan [trans|null, pesan_error].
     */
    function mikhpay_tg_create_order($chatId, $userId, $profileName, $webSessionId = '', $channel = 'telegram') {
        $isWebChat = (string)$webSessionId !== '';
        $isWhatsApp = !$isWebChat && $channel === 'whatsapp';
        if (isset($GLOBALS['mikhpay_tg_create_order_override'])) {
            return call_user_func($GLOBALS['mikhpay_tg_create_order_override'], $chatId, $userId, $profileName, $webSessionId);
        }
        global $data, $qris_mode, $qris_static_string, $dbSettings;
        $existing = $isWebChat ? mikhpay_webchat_pending_order($webSessionId)
            : ($isWhatsApp ? mikhpay_wa_pending_order($chatId) : mikhpay_tg_pending_order($chatId));
        if ($existing) {
            return [$existing, ''];
        }
        $session = mikhpay_tg_router_session();
        if ($session === '' || !isset($data[$session])) {
            return [null, 'Sesi router belum dikonfigurasi. Hubungi admin.'];
        }
        if (!$qris_mode || empty($qris_static_string)) {
            return [null, 'Pembayaran QRIS belum dikonfigurasi. Hubungi admin.'];
        }
        // Gerbang yang sama dengan portal: jangan jual bila verifikasi
        // otomatis GoPay sedang mati (pembayaran tidak akan terdeteksi).
        if (isset($dbSettings) && $dbSettings->get('gopay_sync_enabled', false)
            && !empty($dbSettings->get('gopay_access_token', ''))
            && $dbSettings->get('gopay_token_status', 'active') === 'expired') {
            $svc = new \App\Services\GoPayMerchantService();
            if (!$svc->tryRefreshAccessToken()) {
                writeAppLog('TELEGRAM_BOT_BLOCKED', 'Pembuatan QRIS bot dicegah: token GoPay expired.');
                if (!$isWebChat && !$isWhatsApp) {
                    // Catat chat ini saja: dikabari sekali saat GoPay aktif
                    // lagi (mikhpay_tg_notify_gopay_recovered), bukan broadcast.
                    mikhpay_tg_record_gopay_waiter($chatId);
                }
                return [null, 'Pembayaran QRIS otomatis sedang pemeliharaan. '
                    . ($isWebChat ? 'Buka lagi chat ini nanti, kami kabari di sini begitu pembayaran sudah bisa lagi; '
                        : 'Kami kabari di chat ini begitu pembayaran sudah bisa lagi; ')
                    . 'hubungi admin bila mendesak.'];
            }
        }
        include_once(__DIR__ . '/../lib/routeros_api.class.php');
        $iphost = explode('!', $data[$session][1])[1];
        $userhost = explode('@|@', $data[$session][2])[1];
        $passwdhost = explode('#|#', $data[$session][3])[1];
        $api = new RouterosAPI();
        $api->debug = false;
        if (!@$api->connect($iphost, $userhost, decrypt($passwdhost))) {
            return [null, 'Router sedang offline. Coba lagi nanti.'];
        }
        $found = $api->comm('/ip/hotspot/user/profile/print', ['?name' => $profileName]);
        $api->disconnect();
        if (empty($found)) {
            return [null, $isWebChat ? 'Paket tidak ditemukan. Muat ulang halaman untuk daftar paket.' : ($isWhatsApp ? 'Paket tidak ditemukan. Ketik menu untuk daftar paket.' : 'Paket tidak ditemukan. Ketik /start untuk daftar paket.')];
        }
        $exploded = explode(',', isset($found[0]['on-login']) ? $found[0]['on-login'] : '');
        $price = isset($exploded[2]) ? (float)$exploded[2] : 0;
        $validity = isset($exploded[3]) ? $exploded[3] : '';
        if ($price <= 0) {
            return [null, 'Paket ini tidak dijual online. Hubungi admin.'];
        }
        if (!mikhpay_tg_checkout_rate_allow($price)) {
            return [null, 'Terlalu banyak pesanan untuk paket ini. Coba lagi beberapa menit lagi.'];
        }

        $orderId = 'MK-' . preg_replace('/[^a-zA-Z0-9]/', '', $session) . '-'
            . preg_replace('/[^a-zA-Z0-9]/', '', $profileName) . '-' . time() . '-'
            . strtoupper(bin2hex(random_bytes(8)));
        $claimToken = bin2hex(random_bytes(16));

        $base = mikhpay_tg_base_dir();
        if (!is_dir($base . '/data')) @mkdir($base . '/data', 0755, true);
        if (!is_dir($base . '/voucher')) @mkdir($base . '/voucher', 0755, true);
        $lockFp = @fopen($base . '/data/settlement.lock', 'c+');
        if ($lockFp) flock($lockFp, LOCK_EX);
        // Cek ulang pending di dalam kunci: dua ketukan tombol bersamaan
        // tidak boleh membuat dua pesanan untuk chat yang sama.
        $existing = $isWebChat ? mikhpay_webchat_pending_order($webSessionId)
            : ($isWhatsApp ? mikhpay_wa_pending_order($chatId) : mikhpay_tg_pending_order($chatId));
        if ($existing) {
            if ($lockFp) { flock($lockFp, LOCK_UN); fclose($lockFp); }
            return [$existing, ''];
        }
        $now = time();
        $activeCodes = [];
        foreach (mikhpay_tg_trans_files() as $file) {
            $t = readTransactionFile($file);
            if (!$t || !isset($t['status'], $t['price'])) continue;
            $diff = (int)$t['price'] - (int)$price;
            if ($diff < 1 || $diff > 99) continue;
            $createdAt = (int)($t['created_at'] ?? 0);
            $paidAt = (int)($t['paid_at'] ?? $createdAt);
            if ($t['status'] === 'pending' && ($createdAt === 0 || ($now - $createdAt) < MIKHPAY_ORDER_TTL)) {
                $activeCodes[] = $diff;
            } elseif (in_array($t['status'], ['processing', 'settlement', 'paid_pending_generate'], true)
                && $paidAt > 0 && ($now - $paidAt) <= 600) {
                $activeCodes[] = $diff;
            }
        }
        $available = array_diff(range(1, 99), $activeCodes);
        if (empty($available)) {
            if ($lockFp) { flock($lockFp, LOCK_UN); fclose($lockFp); }
            return [null, 'Antrean pembayaran paket ini sedang penuh. Coba lagi dalam 1 menit.'];
        }
        $totalPrice = $price + $available[array_rand($available)];
        include_once(__DIR__ . '/../lib/qris.php');
        $dynamicQris = (new QrisGenerator($qris_static_string))->generateDynamic($totalPrice);
        $trans = [
            'status' => 'pending',
            'order_id' => $orderId,
            'session' => $session,
            'profile' => $profileName,
            'price' => $totalPrice,
            'base_price' => $price,
            'validity' => $validity,
            'created_at' => $now,
            'client_ip' => $isWebChat ? (string)($_SERVER['REMOTE_ADDR'] ?? '') : '',
            // Telegram: bukan session_id browser, kepemilikan lewat chat +
            // token klaim sekali pakai. Chat web: session_id browser ini
            // sendiri (H7), voucher hanya tampil di sesi yang membayar.
            'session_id' => $isWebChat ? (string)$webSessionId : ($isWhatsApp ? 'whatsapp:' . $chatId : 'telegram:' . $chatId),
            'qris_string' => $dynamicQris,
            'channel' => $isWebChat ? 'webchat' : ($isWhatsApp ? 'whatsapp' : 'telegram'),
        ];
        if ($isWebChat) {
            // Token klaim tahan lama: hanya hash yang disimpan, token asli
            // dikembalikan sekali ke browser untuk localStorage. Captive
            // portal sering membuang cookie sesi, token ini yang memulihkan
            // pesanan lunas saat chat dibuka lagi.
            $trans['webchat_claim_hash'] = hash('sha256', $claimToken);
        } elseif ($isWhatsApp) {
            $trans['whatsapp_number'] = (string)$chatId;
            $trans['whatsapp_claim_hash'] = hash('sha256', $claimToken);
        } else {
            $trans['telegram_chat_id'] = (string)$chatId;
            $trans['telegram_user_id'] = (string)$userId;
            $trans['telegram_claim_hash'] = hash('sha256', $claimToken);
            $trans['telegram_claim_token'] = $claimToken;
        }
        writeTransactionFile($base . '/voucher/trans-' . $orderId . '.php', $trans);
        if ($isWebChat) $trans['webchat_claim_token'] = $claimToken;
        if ($lockFp) { flock($lockFp, LOCK_UN); fclose($lockFp); }
        writeAppLog($isWebChat ? 'WEBCHAT_ORDER' : ($isWhatsApp ? 'WHATSAPP_BOT_ORDER' : 'TELEGRAM_BOT_ORDER'), ($isWebChat ? 'Pesanan chat web dibuat: ' : 'Pesanan bot dibuat: ') . $orderId . ' paket ' . $profileName
            . ' nominal ' . mikhpay_tg_rupiah($totalPrice));
        return [$trans, ''];
    }

    /** URL publik instalasi untuk tautan pembayaran (env > menu > host). */
    function mikhpay_tg_public_url() {
        $url = mikhpay_tg_saved_public_base();
        if ($url !== '') {
            return $url;
        }
        $host = isset($_SERVER['HTTP_HOST']) ? preg_replace('/[^a-zA-Z0-9.\-:]/', '', $_SERVER['HTTP_HOST']) : '';
        return $host !== '' ? 'https://' . $host : '';
    }

    /**
     * Kirim instruksi bayar: gambar QRIS langsung di chat (digambar lokal
     * server-side, lib/qr_png.php) dengan caption nominal persis + order,
     * tombol halaman QRIS portal tetap sebagai cadangan. Bila gambar
     * gagal dibuat/dikirim, jatuh ke pesan teks lama.
     */
    function mikhpay_tg_send_payment($chatId, $trans) {
        $keyboard = [];
        $base = mikhpay_tg_public_url();
        if ($base !== '' && !empty($trans['telegram_claim_token'])) {
            $link = $base . '/frontpage.php?claim_order=' . urlencode($trans['order_id'])
                . '&claim_token=' . urlencode($trans['telegram_claim_token']);
            $keyboard[] = [['text' => '📷 Tampilkan QRIS', 'url' => $link]];
        }
        $keyboard[] = [
            ['text' => '🧾 Cek Status', 'callback_data' => 'tg:status'],
            ['text' => '❌ Batal', 'callback_data' => 'tg:cancel'],
        ];
        $deadline = (int)($trans['created_at'] ?? 0) + MIKHPAY_ORDER_TTL;
        $deadlineText = 'Batas bayar sampai pukul ' . date('H.i', $deadline)
            . ' (pesanan berlaku 15 menit).';
        $caption = "🧾 <b>Pesanan dibuat</b>\n\n"
            . 'Paket: <b>' . htmlspecialchars((string)$trans['profile']) . "</b>\n"
            . 'Bayar tepat: <b>' . mikhpay_tg_rupiah($trans['price']) . "</b>\n"
            . 'Order ID: <code>' . htmlspecialchars((string)$trans['order_id']) . "</code>\n\n"
            . 'Pindai QRIS di atas dan bayar dengan nominal persis (angka terakhir adalah kode unik '
            . 'pesananmu). Kode voucher dikirim otomatis ke chat ini begitu pembayaran terverifikasi.\n\n'
            . $deadlineText . ' Tekan Cek Status atau ketik /status, Batal atau /batal untuk membatalkan.';
        if (!empty($trans['qris_string'])) {
            include_once(__DIR__ . '/../lib/qr_png.php');
            $png = mikhpay_qr_png((string)$trans['qris_string']);
            if ($png !== null) {
                $params = [
                    'chat_id' => $chatId,
                    'caption' => $caption,
                    'parse_mode' => 'HTML',
                    '_photo_png' => $png,
                ];
                if ($keyboard !== null) {
                    $params['reply_markup'] = ['inline_keyboard' => $keyboard];
                }
                if (mikhpay_tg_api('sendPhoto', $params)) {
                    return true;
                }
                writeAppLog('TELEGRAM_BOT_ERROR', 'Gagal mengirim gambar QRIS, jatuh ke teks, order '
                    . ($trans['order_id'] ?? '?'));
            }
        }
        $text = "🧾 <b>Pesanan dibuat</b>\n\n"
            . 'Paket: <b>' . htmlspecialchars((string)$trans['profile']) . "</b>\n"
            . 'Bayar tepat: <b>' . mikhpay_tg_rupiah($trans['price']) . "</b>\n"
            . 'Order ID: <code>' . htmlspecialchars((string)$trans['order_id']) . "</code>\n\n"
            . "Tekan tombol di bawah untuk menampilkan QRIS, lalu bayar dengan nominal persis di atas "
            . "(angka terakhir adalah kode unik pesananmu). Kode voucher dikirim otomatis ke chat ini "
            . "begitu pembayaran terverifikasi.\n\n"
            . $deadlineText . ' Tekan Cek Status atau ketik /status, Batal atau /batal untuk membatalkan.';
        return mikhpay_tg_send($chatId, $text, $keyboard);
    }

    /**
     * Kirim kode voucher ke chat pembeli setelah settlement. Idempoten:
     * hanya sekali (telegram_delivered_at), kecuali $force untuk /status.
     * Mengembalikan true bila tidak ada yang perlu dikirim / terkirim.
     */
    function mikhpay_tg_deliver_voucher(&$trans, $force = false) {
        if (!empty($trans['whatsapp_number'])) {
            include_once(__DIR__ . '/whatsapp_bot.php');
            return mikhpay_wa_deliver_voucher($trans, $force);
        }
        if (empty($trans['telegram_chat_id']) || ($trans['status'] ?? '') !== 'settlement'
            || empty($trans['username'])) {
            return true;
        }
        if (!$force && !empty($trans['telegram_delivered_at'])) {
            return true;
        }
        if (!mikhpay_tg_enabled() && !isset($GLOBALS['mikhpay_tg_transport'])) {
            return false;
        }
        $text = "✅ <b>Pembayaran diterima!</b>\n\n"
            . 'Paket: <b>' . htmlspecialchars((string)($trans['profile'] ?? '')) . "</b>\n"
            . 'Kode voucher: <code>' . htmlspecialchars((string)$trans['username']) . "</code>\n"
            . 'Password: <code>' . htmlspecialchars((string)($trans['password'] ?? $trans['username'])) . "</code>\n\n"
            . 'Sambungkan ke wifi hotspot lalu masukkan kode di atas sebagai username & password. '
            . 'Simpan chat ini — kodemu tetap ada di sini.';
        // Pengingat opt-in seperti WhatsApp: hanya yang menekan
        // Ingatkan Saya / membalas YA yang diingatkan. Sudah opt-in
        // tombolnya STOP; sudah STOP tidak disodori lagi.
        $optin = mikhpay_tg_reminder_optin_state($trans['telegram_chat_id']);
        if (!$force && $optin === '') {
            $text .= "\n\n🔔 Mau diingatkan sebelum voucher ini habis? Tekan "
                . '<b>Ingatkan Saya</b> atau balas <b>YA</b>. Abaikan saja bila '
                . 'tidak perlu; balas <b>STOP</b> kapan saja untuk berhenti.';
        }
        $keyboard = [];
        if ($optin === 'in') {
            $keyboard[] = [['text' => '🔕 STOP', 'callback_data' => 'tg:stop']];
        } elseif ($optin === '') {
            $keyboard[] = [['text' => '🔔 Ingatkan Saya', 'callback_data' => 'tg:ya']];
        }
        $keyboard[] = [
            ['text' => '🔁 Beli Lagi', 'callback_data' => 'rebuy:' . mikhpay_tg_order_hash($trans)],
            ['text' => '🎫 Voucher Saya', 'callback_data' => 'tg:voucher'],
        ];
        if (!mikhpay_tg_send($trans['telegram_chat_id'], $text, $keyboard)) {
            writeAppLog('TELEGRAM_BOT_ERROR', 'Gagal mengirim voucher ke chat pembeli, order '
                . ($trans['order_id'] ?? '?'));
            return false;
        }
        if (empty($trans['telegram_delivered_at'])) {
            $trans['telegram_delivered_at'] = time();
        }
        if (empty($trans['telegram_reminder_offered_at'])) {
            // Penanda voucher ini sudah melewati tawaran opt-in, jadi
            // pengingatnya tidak lagi memakai jalur lama (grandfather).
            $trans['telegram_reminder_offered_at'] = time();
        }
        return true;
    }

    /** Kabari pembeli pembayaran diterima tapi voucher belum terbit. */
    function mikhpay_tg_notify_paid_pending($trans) {
        if (!empty($trans['whatsapp_number'])) {
            include_once(__DIR__ . '/whatsapp_bot.php');
            mikhpay_wa_notify_paid_pending($trans);
            return;
        }
        if (empty($trans['telegram_chat_id']) || !mikhpay_tg_enabled()) {
            return;
        }
        mikhpay_tg_send($trans['telegram_chat_id'],
            "💰 Pembayaranmu sudah diterima, voucher sedang dibuat. "
            . 'Kode akan dikirim ke chat ini; tekan Cek Status atau ketik /status untuk mengecek.',
            [[
                ['text' => '🧾 Cek Status', 'callback_data' => 'tg:status'],
                mikhpay_tg_admin_button(),
            ]]);
    }

    /**
     * Kabari pelanggan Telegram yang pesanannya menjadi kandidat
     * pembayaran ambigu yang ditahan untuk review admin. Hanya
     * kandidat ber-telegram_chat_id yang dikabari; kandidat
     * WhatsApp/webchat tidak diganggu di sini. Sekali per pembayaran
     * tertahan per chat (penanda ter-hash), pemanggilan ulang tidak
     * dobel. Mengembalikan jumlah chat yang dikabari.
     */
    function mikhpay_tg_notify_ambiguous_held($candidates, $heldId) {
        if (!isset($GLOBALS['mikhpay_tg_transport'])
            && (!function_exists('mikhmonEnv') || !mikhpay_tg_enabled())) return 0;
        $chats = [];
        foreach ((array)$candidates as $trans) {
            $chatId = (string)($trans['telegram_chat_id'] ?? '');
            if ($chatId !== '' && empty($trans['whatsapp_number'])) $chats[$chatId] = true;
        }
        if (empty($chats)) return 0;
        $file = mikhpay_tg_base_dir() . '/data/telegram_ambiguous_notified.json';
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
        foreach (array_keys($chats) as $chatId) {
            $key = hash('sha256', (string)$heldId . '|' . $chatId);
            if (!empty($data[$key])) continue;
            if (mikhpay_tg_send($chatId,
                "⚠️ <b>Pembayaran sedang dicek admin</b>\n\n"
                . 'Pembayaranmu sudah kami terima, tetapi nominalnya cocok ke lebih dari satu '
                . 'pesanan, jadi ditahan untuk dicek admin dulu agar voucher tidak salah kirim. '
                . 'Voucher akan dikirim ke chat ini begitu admin memastikan pesanannya. '
                . 'Tekan Hubungi Admin bila ingin bertanya, sertakan Order ID.',
                [[mikhpay_tg_admin_button()]])) {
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

    /**
     * Notifikasi pesanan sebelumnya masih aktif/belum dibayar: pelanggan
     * yang menekan paket lain (atau /start) tidak dibuatkan pesanan baru,
     * melainkan diingatkan pesanan aktifnya + tombol bayar/status/batal.
     */
    function mikhpay_tg_send_active_order($chatId, $trans, $attemptedProfile = null) {
        $remaining = (int)($trans['created_at'] ?? 0) + MIKHPAY_ORDER_TTL - time();
        $text = "⚠️ <b>Pesanan sebelumnya masih aktif</b>\n\n";
        if ($attemptedProfile !== null && $attemptedProfile !== ''
            && $attemptedProfile !== (string)($trans['profile'] ?? '')) {
            $text .= 'Kamu menekan paket <b>' . htmlspecialchars((string)$attemptedProfile)
                . '</b>, tapi pesanan di bawah ini belum dibayar:' . "\n\n";
        }
        $text .= 'Paket: <b>' . htmlspecialchars((string)($trans['profile'] ?? '')) . "</b>\n"
            . 'Bayar tepat: <b>' . mikhpay_tg_rupiah($trans['price'] ?? 0) . "</b>\n"
            . 'Order ID: <code>' . htmlspecialchars((string)($trans['order_id'] ?? '')) . "</code>\n";
        $text .= $remaining > 0
            ? 'Sisa waktu bayar: ±' . max(1, (int)ceil($remaining / 60)) . " menit.\n\n"
            : "Masa bayar 15 menit pesanan ini sudah lewat.\n\n";
        $text .= 'Silakan <b>bayar pesanan ini</b> atau <b>batalkan dulu</b> '
            . 'sebelum pesan paket yang lain.';
        $keyboard = [
            [['text' => '📷 Bayar / Tampilkan QRIS', 'callback_data' => 'tg:pay']],
            [
                ['text' => '🧾 Cek Status', 'callback_data' => 'tg:status'],
                ['text' => '❌ Batalkan Pesanan', 'callback_data' => 'tg:cancel'],
            ],
        ];
        return mikhpay_tg_send($chatId, $text, $keyboard);
    }

    function mikhpay_tg_send_packages($chatId) {
        $pending = mikhpay_tg_pending_order($chatId);
        if ($pending) {
            return mikhpay_tg_send_active_order($chatId, $pending);
        }
        $profiles = mikhpay_tg_profiles();
        if (empty($profiles)) {
            return mikhpay_tg_send($chatId,
                'Maaf, paket belum bisa ditampilkan (router offline atau belum ada paket berbayar). '
                . 'Coba lagi nanti atau hubungi admin.',
                [[
                    mikhpay_tg_admin_button(),
                    ['text' => '❓ Bantuan', 'callback_data' => 'tg:help'],
                ]]);
        }
        $keyboard = [];
        foreach ($profiles as $prof) {
            $label = $prof['name'] . ' — ' . mikhpay_tg_rupiah($prof['price']);
            if (!empty($prof['validity'])) {
                $label .= ' (' . $prof['validity'] . ')';
            }
            // callback_data maks 64 byte: pakai sidik nama profil.
            $keyboard[] = [[
                'text' => $label,
                'callback_data' => 'buy:' . substr(sha1((string)$prof['name']), 0, 16),
            ]];
        }
        return mikhpay_tg_send($chatId,
            "👋 <b>Beli voucher wifi</b>\nPilih paket di bawah, bayar QRIS, kode voucher langsung dikirim ke chat ini.",
            $keyboard);
    }

    /** Voucher lunas terakhir milik chat ini (untuk kirim ulang). */
    function mikhpay_tg_latest_paid_voucher($chatId) {
        foreach (mikhpay_tg_orders($chatId) as $order) {
            if (($order['status'] ?? '') === 'settlement' && !empty($order['username'])) {
                return $order;
            }
        }
        return null;
    }

    /**
     * Kirim ulang kode voucher lunas terakhir (perintah kirim ulang
     * dan /status lunas memakai jalur yang sama), jeda minimum
     * 60 detik per chat agar tombolnya tidak jadi spam.
     */
    function mikhpay_tg_resend_latest_voucher($chatId) {
        $trans = mikhpay_tg_latest_paid_voucher($chatId);
        if (!$trans) {
            return mikhpay_tg_send($chatId,
                'Belum ada voucher lunas yang dibeli lewat bot ini, jadi belum ada kode '
                . 'yang bisa dikirim ulang. Tekan Paket atau ketik /start untuk memilih paket.',
                [[['text' => '📦 Paket', 'callback_data' => 'tg:packages']]]);
        }
        $wait = mikhpay_tg_resend_wait($chatId);
        if ($wait > 0) {
            return mikhpay_tg_send($chatId,
                'Kode voucher baru saja dikirim ulang. Tunggu ±' . $wait
                . ' detik lagi sebelum menekan Kirim Ulang lagi ya, supaya tidak spam.',
                [[
                    ['text' => '🔁 Kirim Ulang', 'callback_data' => 'tg:resend'],
                    ['text' => '📦 Paket', 'callback_data' => 'tg:packages'],
                ]]);
        }
        return mikhpay_tg_deliver_voucher($trans, true);
    }

    /** YA: aktifkan pengingat (hanya sesudah pernah membeli lunas). */
    function mikhpay_tg_handle_reminder_ya($chatId) {
        if (!mikhpay_tg_latest_paid_voucher($chatId)) {
            return mikhpay_tg_send($chatId,
                'Pengingat hanya untuk pelanggan yang sudah membeli voucher lewat bot ini. '
                . 'Tekan Paket atau ketik /start untuk membeli, lalu balas YA sesudah voucher terkirim.',
                [[['text' => '📦 Paket', 'callback_data' => 'tg:packages']]]);
        }
        mikhpay_tg_reminder_optin_set($chatId, 'in');
        return mikhpay_tg_send($chatId,
            "🔔 <b>Pengingat aktif.</b>\n\nKamu akan dikabari di chat ini sebelum voucher "
            . 'yang dibeli lewat bot ini habis. Tekan STOP atau balas STOP kapan saja untuk berhenti.',
            [[
                ['text' => '🔕 STOP', 'callback_data' => 'tg:stop'],
                ['text' => '📦 Paket', 'callback_data' => 'tg:packages'],
            ]]);
    }

    /** STOP: matikan pengingat; Ingatkan Lagi hanya bila bisa diaktifkan. */
    function mikhpay_tg_handle_reminder_stop($chatId) {
        mikhpay_tg_reminder_optin_set($chatId, 'out');
        $keyboard = [['text' => '📦 Paket', 'callback_data' => 'tg:packages']];
        if (mikhpay_tg_latest_paid_voucher($chatId)) {
            array_unshift($keyboard,
                ['text' => '🔔 Ingatkan Lagi', 'callback_data' => 'tg:ya']);
        }
        return mikhpay_tg_send($chatId,
            '🔕 Pengingat voucher mau habis dimatikan untuk chat ini. '
            . 'Tekan Paket atau ketik /start bila ingin beli voucher.',
            [$keyboard]);
    }

    function mikhpay_tg_handle_status($chatId) {
        $trans = mikhpay_tg_latest_order($chatId);
        if (!$trans) {
            return mikhpay_tg_send($chatId, 'Belum ada pesanan. Ketik /start untuk memilih paket.', null, true);
        }
        $status = (string)($trans['status'] ?? 'pending');
        if ($status === 'settlement' && !empty($trans['username'])) {
            // Kirim ulang atas permintaan pemilik chat (aman: chat yang
            // sama), dengan jeda anti-spam yang sama seperti kirim ulang.
            return mikhpay_tg_resend_latest_voucher($chatId);
        }
        if ($status === 'pending'
            && (time() - (int)($trans['created_at'] ?? 0)) < MIKHPAY_ORDER_TTL) {
            return mikhpay_tg_send_payment($chatId, $trans);
        }
        if (in_array($status, ['processing', 'paid_pending_generate'], true)) {
            return mikhpay_tg_send($chatId,
                '💰 Pembayaran sudah diterima, voucher sedang dibuat. '
                . 'Tunggu sebentar lalu tekan Cek Status atau ketik /status lagi.',
                [[
                    ['text' => '🧾 Cek Status', 'callback_data' => 'tg:status'],
                    mikhpay_tg_admin_button(),
                ]]);
        }
        $labels = [
            'pending' => 'Kedaluwarsa',
            'expired' => 'Kedaluwarsa',
            'cancelled' => 'Dibatalkan',
            'canceled' => 'Dibatalkan',
            'failed' => 'Gagal',
        ];
        $label = $labels[$status] ?? 'Tidak aktif';
        return mikhpay_tg_send($chatId,
            'Pesanan terakhir berstatus <b>' . $label . '</b>. '
            . 'Tekan Paket atau ketik /start untuk pesanan baru.',
            [[['text' => '📦 Paket', 'callback_data' => 'tg:packages']]]);
    }

    function mikhpay_tg_handle_cancel($chatId) {
        $trans = mikhpay_tg_pending_order($chatId);
        if (!$trans) {
            return mikhpay_tg_send($chatId, 'Tidak ada pesanan pending yang bisa dibatalkan.', null, true);
        }
        $trans['status'] = 'cancelled';
        $trans['cancelled_at'] = time();
        $file = mikhpay_tg_base_dir() . '/voucher/trans-' . $trans['order_id'] . '.php';
        if (!file_exists($file)) {
            $file = mikhpay_tg_base_dir() . '/voucher/trans-' . $trans['order_id'] . '.json';
            file_put_contents($file, json_encode($trans));
        } else {
            writeTransactionFile($file, $trans);
        }
        return mikhpay_tg_send($chatId,
            'Pesanan <code>' . htmlspecialchars((string)$trans['order_id']) . '</code> dibatalkan. '
            . 'Ketik /start untuk pesanan baru.', null, true);
    }


    /** Semua pesanan milik satu chat, terbaru dulu (riwayat Voucher Saya). */
    function mikhpay_tg_orders($chatId) {
        $orders = [];
        foreach (mikhpay_tg_trans_files() as $file) {
            $trans = readTransactionFile($file);
            if (!$trans || (string)($trans['telegram_chat_id'] ?? '') !== (string)$chatId) {
                continue;
            }
            $orders[] = $trans;
        }
        usort($orders, function ($a, $b) {
            return (int)($b['created_at'] ?? 0) <=> (int)($a['created_at'] ?? 0);
        });
        return $orders;
    }

    /** Sidik order untuk callback_data (maks 64 byte), bukan order_id penuh. */
    function mikhpay_tg_order_hash($trans) {
        return substr(sha1((string)($trans['order_id'] ?? '')), 0, 16);
    }

    /**
     * Cari pesanan dari sidik callback HANYA di antara pesanan chat ini.
     * Tombol voucher orang lain (diteruskan/diutak-atik) tidak akan cocok
     * di chat lain, jadi kepemilikan terbukti dari chat + order sekaligus.
     */
    function mikhpay_tg_order_by_hash($chatId, $hash) {
        foreach (mikhpay_tg_orders($chatId) as $trans) {
            if (hash_equals(mikhpay_tg_order_hash($trans), (string)$hash)) {
                return $trans;
            }
        }
        return null;
    }

    /** Koneksi RouterOS sesi tertentu; [api|null, pesan_error]. */
    function mikhpay_tg_router_api($session) {
        global $data;
        if (!isset($data)) {
            @include_once(__DIR__ . '/config.php');
        }
        if ($session === '' || !isset($data[$session])) {
            $session = mikhpay_tg_router_session();
        }
        if ($session === '' || !isset($data[$session])) {
            return [null, 'Sesi router belum dikonfigurasi. Hubungi admin.'];
        }
        include_once(__DIR__ . '/../lib/routeros_api.class.php');
        $iphost = explode('!', $data[$session][1])[1];
        $userhost = explode('@|@', $data[$session][2])[1];
        $passwdhost = explode('#|#', $data[$session][3])[1];
        $api = new RouterosAPI();
        $api->debug = false;
        if (!@$api->connect($iphost, $userhost, decrypt($passwdhost))) {
            return [null, 'Router sedang offline. Coba lagi nanti atau hubungi admin.'];
        }
        return [$api, ''];
    }

    /**
     * Username voucher yang sedang terhubung (sesi aktif hotspot), untuk
     * status di Voucher Saya. Mengembalikan peta username=>jumlah sesi,
     * atau null bila router tidak bisa ditanya (status tidak ditampilkan
     * sebagai "tidak terhubung" yang menyesatkan).
     */
    function mikhpay_tg_active_users($orders) {
        if (isset($GLOBALS['mikhpay_tg_active_users_override'])) {
            return call_user_func($GLOBALS['mikhpay_tg_active_users_override'], $orders);
        }
        $sessions = [];
        foreach ($orders as $trans) {
            if (($trans['status'] ?? '') === 'settlement' && !empty($trans['username'])) {
                $sessions[(string)($trans['session'] ?? '')] = true;
            }
        }
        if (empty($sessions)) {
            return [];
        }
        $active = [];
        foreach (array_keys($sessions) as $session) {
            list($api, $error) = mikhpay_tg_router_api($session);
            if ($api === null) {
                return null;
            }
            $rows = $api->comm('/ip/hotspot/active/print', ['.proplist' => 'user']);
            $api->disconnect();
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    if (!empty($row['user'])) {
                        $active[(string)$row['user']] = ($active[(string)$row['user']] ?? 0) + 1;
                    }
                }
            }
        }
        return $active;
    }

    /**
     * "Voucher Saya": voucher lunas + pesanan menunggu bayar yang masih
     * aktif milik chat ini (paket, kode, tanggal, status). Tombol Beli
     * Lagi hanya satu, untuk paket voucher lunas terbaru, tanpa kode
     * voucher (ini pesanan baru paket yang sama, bukan perpanjangan
     * voucher itu). Tombol Putuskan Koneksi hanya untuk voucher lunas
     * yang sedang terhubung (label paket + kode); bila tidak ada yang
     * terhubung — atau koneksi tidak bisa dicek — tombolnya tidak
     * ditampilkan. Pesanan dibatalkan, kedaluwarsa, dan pending yang
     * sudah lewat masa bayarnya tidak ditampilkan. Hanya pesanan chat
     * ini yang pernah dibaca/ditampilkan.
     */
    function mikhpay_tg_send_my_vouchers($chatId) {
        $now = time();
        $orders = array_values(array_filter(mikhpay_tg_orders($chatId),
            function ($trans) use ($now) {
                $status = (string)($trans['status'] ?? '');
                if (in_array($status, ['settlement', 'processing', 'paid_pending_generate'], true)) {
                    return true;
                }
                // Menunggu bayar aktif: batas yang sama dengan
                // mikhpay_tg_pending_order().
                return $status === 'pending'
                    && ($now - (int)($trans['created_at'] ?? 0)) < MIKHPAY_ORDER_TTL;
            }));
        $orders = array_slice($orders, 0, 10);
        if (empty($orders)) {
            return mikhpay_tg_send($chatId,
                'Belum ada voucher lunas atau pesanan menunggu bayar lewat bot ini. '
                . 'Ketik /start untuk memilih paket.',
                null, true);
        }
        $active = mikhpay_tg_active_users($orders);
        $statusLabel = [
            'pending' => '⏳ Belum dibayar',
            'processing' => '💰 Dibayar, voucher dibuat',
            'paid_pending_generate' => '💰 Dibayar, voucher dibuat',
        ];
        $text = "🎫 <b>Voucher Saya</b>\n";
        $keyboard = [];
        $paidSeen = false;
        $hasDisconnect = false;
        $hasPending = false;
        $hasProcessing = false;
        foreach ($orders as $trans) {
            $status = (string)($trans['status'] ?? 'pending');
            $when = (int)($trans['paid_at'] ?? $trans['created_at'] ?? 0);
            $text .= "\n• <b>" . htmlspecialchars((string)($trans['profile'] ?? '')) . '</b>'
                . ($when > 0 ? ' — ' . date('d/m/Y H:i', $when) : '') . "\n";
            if ($status === 'settlement' && !empty($trans['username'])) {
                $text .= '  Kode: <code>' . htmlspecialchars((string)$trans['username']) . "</code>\n";
                if ($active === null) {
                    $text .= "  Status: ✅ Lunas (koneksi tidak bisa dicek saat ini)\n";
                } elseif (!empty($active[(string)$trans['username']])) {
                    $text .= '  Status: 🟢 Terhubung (' . (int)$active[(string)$trans['username']]
                        . " sesi aktif)\n";
                } else {
                    $text .= "  Status: ⚪ Lunas, tidak sedang terhubung\n";
                }
                // Beli Lagi: satu tombol untuk paket voucher lunas
                // terbaru, tanpa kode (pesanan baru, bukan perpanjangan).
                // Putuskan Koneksi: hanya voucher yang sedang terhubung,
                // berlabel paket + kode; tidak terhubung = tanpa tombol.
                $isNewestPaid = !$paidSeen;
                $paidSeen = true;
                $isConnected = $active !== null
                    && !empty($active[(string)$trans['username']]);
                if ($isNewestPaid) {
                    $keyboard[] = [[
                        'text' => '🔁 Beli Lagi — ' . (string)($trans['profile'] ?? ''),
                        'callback_data' => 'rebuy:' . mikhpay_tg_order_hash($trans),
                    ]];
                }
                if ($isConnected) {
                    $hasDisconnect = true;
                    $keyboard[] = [[
                        'text' => '🔌 Putuskan Koneksi — ' . (string)($trans['profile'] ?? '')
                            . ' • ' . (string)$trans['username'],
                        'callback_data' => 'dc:' . mikhpay_tg_order_hash($trans),
                    ]];
                }
            } else {
                if ($status === 'pending') $hasPending = true;
                if (in_array($status, ['processing', 'paid_pending_generate'], true)) {
                    $hasProcessing = true;
                }
                $text .= '  Status: ' . ($statusLabel[$status] ?? 'Tidak aktif') . "\n";
            }
        }
        // Tombol mengikuti isi: pending diutamakan (Cek Status/Batal),
        // lalu dibayar-dibuat (Cek Status); lunas tetap Beli
        // Lagi/Putuskan di atas.
        if ($hasPending) {
            $keyboard[] = [
                ['text' => '🧾 Cek Status', 'callback_data' => 'tg:status'],
                ['text' => '❌ Batal', 'callback_data' => 'tg:cancel'],
            ];
            $text .= "\nAda pesanan menunggu bayar: tekan <b>Cek Status</b> untuk QRIS-nya, "
                . 'atau <b>Batal</b> untuk membatalkannya.';
        } elseif ($hasProcessing) {
            $keyboard[] = [['text' => '🧾 Cek Status', 'callback_data' => 'tg:status']];
            $text .= "\nVoucher sedang dibuat: tekan <b>Cek Status</b> untuk mengeceknya.";
        }
        if ($paidSeen) {
            $text .= "\nMasa aktif mau habis? Tekan <b>Beli Lagi</b> untuk paket yang sama.";
            if ($hasDisconnect) {
                $text .= ' Gagal masuk karena MAC acak / ganti perangkat? Tekan '
                    . '<b>Putuskan Koneksi</b> pada voucher itu, lalu login lagi. '
                    . 'Sebaiknya matikan MAC acak untuk jaringan wifi ini agar tidak terulang.';
            }
        }
        return mikhpay_tg_send($chatId, $text, $keyboard !== [] ? $keyboard : null, $keyboard === []);
    }

    /**
     * Cooldown putuskan koneksi per chat+voucher (anti-spam router):
     * mengembalikan sisa detik bila masih cooldown, 0 bila boleh dan
     * percobaan ini dicatat. Berkas di data/ pola flock yang sama.
     */
    function mikhpay_tg_disconnect_cooldown($chatId, $orderHash, $seconds = 300) {
        $dir = mikhpay_tg_base_dir() . '/data';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $fp = @fopen($dir . '/telegram_disconnect_cooldown.json', 'c+');
        if (!$fp || !flock($fp, LOCK_EX)) {
            if ($fp) fclose($fp);
            return 0;
        }
        $size = (int)(fstat($fp)['size'] ?? 0);
        $data = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
        if (!is_array($data)) $data = [];
        $now = time();
        foreach ($data as $k => $ts) {
            if (($now - (int)$ts) >= 86400) unset($data[$k]);
        }
        $key = (string)$chatId . ':' . (string)$orderHash;
        $remaining = isset($data[$key]) ? ($seconds - ($now - (int)$data[$key])) : 0;
        if ($remaining <= 0) {
            $data[$key] = $now;
            if (count($data) > 1000) {
                asort($data);
                $data = array_slice($data, -1000, null, true);
            }
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($data));
            fflush($fp);
            $remaining = 0;
        }
        flock($fp, LOCK_UN);
        fclose($fp);
        return $remaining;
    }

    /**
     * Putuskan sesi aktif hotspot + cookie login untuk username voucher
     * ini saja di MikroTik (kasus MAC acak: sesi lama menahan shared-users).
     * Mengembalikan [sukses, jumlah_sesi_diputus, pesan_error].
     */
    function mikhpay_tg_disconnect_voucher($trans) {
        if (isset($GLOBALS['mikhpay_tg_disconnect_override'])) {
            return call_user_func($GLOBALS['mikhpay_tg_disconnect_override'], $trans);
        }
        $username = (string)($trans['username'] ?? '');
        if ($username === '') {
            return [false, 0, 'Voucher ini belum terbit.'];
        }
        list($api, $error) = mikhpay_tg_router_api((string)($trans['session'] ?? ''));
        if ($api === null) {
            return [false, 0, $error];
        }
        $removed = 0;
        $rows = $api->comm('/ip/hotspot/active/print', [
            '?user' => $username,
            '.proplist' => '.id,user',
        ]);
        if (is_array($rows)) {
            foreach ($rows as $row) {
                // Verifikasi ulang di sisi router: hanya sesi username ini.
                if (($row['user'] ?? '') !== $username || empty($row['.id'])) {
                    continue;
                }
                $api->comm('/ip/hotspot/active/remove', ['.id' => $row['.id']]);
                $removed++;
            }
        }
        // Cookie login MAC lama bisa membuat perangkat lama masuk lagi
        // otomatis; hapus cookie username ini juga.
        $cookies = $api->comm('/ip/hotspot/cookie/print', [
            '?user' => $username,
            '.proplist' => '.id,user',
        ]);
        if (is_array($cookies)) {
            foreach ($cookies as $row) {
                if (($row['user'] ?? '') !== $username || empty($row['.id'])) {
                    continue;
                }
                $api->comm('/ip/hotspot/cookie/remove', ['.id' => $row['.id']]);
            }
        }
        $api->disconnect();
        return [true, $removed, ''];
    }

    /** Samarkan kode voucher untuk log audit (jangan log kode penuh). */
    function mikhpay_tg_mask_code($code) {
        $code = (string)$code;
        return strlen($code) <= 2 ? '**' : substr($code, 0, 2) . '***';
    }

    /** Langkah 1 putuskan: konfirmasi dulu, belum menyentuh router. */
    function mikhpay_tg_handle_disconnect_ask($chatId, $userId, $hash) {
        $trans = mikhpay_tg_order_by_hash($chatId, $hash);
        if (!$trans || ($trans['status'] ?? '') !== 'settlement' || empty($trans['username'])
            || (!empty($trans['telegram_user_id']) && (string)$trans['telegram_user_id'] !== (string)$userId)) {
            return mikhpay_tg_send($chatId,
                'Voucher itu tidak ditemukan di riwayat chat ini. Ketik /voucher untuk voucher kamu.',
                null, true);
        }
        $text = "🔌 <b>Putuskan koneksi voucher ini?</b>\n\n"
            . 'Paket: <b>' . htmlspecialchars((string)($trans['profile'] ?? '')) . "</b>\n"
            . 'Kode: <code>' . htmlspecialchars((string)$trans['username']) . "</code>\n\n"
            . 'Semua perangkat yang sedang memakai voucher ini akan terputus. '
            . 'Setelah itu login lagi dengan kode yang sama (sebaiknya matikan '
            . 'MAC acak untuk jaringan wifi ini).';
        $keyboard = [[
            ['text' => '✅ Ya, Putuskan', 'callback_data' => 'dcok:' . $hash],
            ['text' => 'Batal', 'callback_data' => 'tg:voucher'],
        ]];
        return mikhpay_tg_send($chatId, $text, $keyboard);
    }

    /** Langkah 2 putuskan: verifikasi kepemilikan lagi, cooldown, eksekusi. */
    function mikhpay_tg_handle_disconnect_confirm($chatId, $userId, $hash) {
        $trans = mikhpay_tg_order_by_hash($chatId, $hash);
        if (!$trans || ($trans['status'] ?? '') !== 'settlement' || empty($trans['username'])
            || (!empty($trans['telegram_user_id']) && (string)$trans['telegram_user_id'] !== (string)$userId)) {
            writeAppLog('TELEGRAM_BOT_DISCONNECT_DENIED',
                'Putuskan koneksi ditolak: voucher bukan milik chat peminta.');
            return mikhpay_tg_send($chatId,
                'Voucher itu tidak ditemukan di riwayat chat ini. Ketik /voucher untuk voucher kamu.',
                null, true);
        }
        $remaining = mikhpay_tg_disconnect_cooldown($chatId, $hash);
        if ($remaining > 0) {
            return mikhpay_tg_send($chatId,
                'Baru saja dicoba. Tunggu ±' . max(1, (int)ceil($remaining / 60))
                . ' menit sebelum memutuskan koneksi voucher ini lagi, '
                . 'atau hubungi admin bila tetap gagal masuk.', null, true);
        }
        list($ok, $removed, $error) = mikhpay_tg_disconnect_voucher($trans);
        writeAppLog($ok ? 'TELEGRAM_BOT_DISCONNECT' : 'TELEGRAM_BOT_DISCONNECT_FAILED',
            'Putuskan koneksi via bot: order ' . ($trans['order_id'] ?? '?')
            . ' paket ' . ($trans['profile'] ?? '?')
            . ' kode ' . mikhpay_tg_mask_code($trans['username'])
            . ' sesi diputus ' . (int)$removed . ($ok ? '' : ' gagal: ' . $error));
        if (!$ok) {
            return mikhpay_tg_send($chatId, '⚠️ ' . htmlspecialchars($error), null, true);
        }
        if ($removed === 0) {
            return mikhpay_tg_send($chatId,
                'Tidak ada sesi aktif untuk voucher ini — koneksi lama sudah tidak menahan. '
                . 'Coba login lagi; bila tetap gagal, matikan MAC acak untuk jaringan wifi ini '
                . 'lalu lupakan dan sambungkan ulang jaringannya.', null, true);
        }
        return mikhpay_tg_send($chatId,
            '✅ Koneksi voucher <b>' . htmlspecialchars((string)($trans['profile'] ?? ''))
            . '</b> diputuskan (' . (int)$removed . ' sesi). Silakan login lagi dengan kode '
            . '<code>' . htmlspecialchars((string)$trans['username']) . '</code>.',
            null, true);
    }

    /**
     * Beli Lagi sekali tekan: pesanan baru paket yang sama dengan voucher
     * milik chat ini (dari Voucher Saya / pengingat masa habis). Harga
     * tetap dibaca ulang dari router oleh mikhpay_tg_create_order, dan
     * aturan satu pesanan pending tetap berlaku.
     */
    function mikhpay_tg_handle_rebuy($chatId, $userId, $hash) {
        $trans = mikhpay_tg_order_by_hash($chatId, $hash);
        if (!$trans || ($trans['status'] ?? '') !== 'settlement'
            || (!empty($trans['telegram_user_id']) && (string)$trans['telegram_user_id'] !== (string)$userId)) {
            return mikhpay_tg_send($chatId,
                'Voucher itu tidak ditemukan di riwayat chat ini. Ketik /voucher untuk voucher kamu.',
                null, true);
        }
        $profileName = (string)($trans['profile'] ?? '');
        $pending = mikhpay_tg_pending_order($chatId);
        if ($pending) {
            return mikhpay_tg_send_active_order($chatId, $pending, $profileName);
        }
        list($order, $error) = mikhpay_tg_create_order($chatId, $userId, $profileName);
        if (!$order) {
            return mikhpay_tg_send_order_error($chatId, $error);
        }
        if ((string)($order['profile'] ?? '') !== $profileName) {
            return mikhpay_tg_send_active_order($chatId, $order, $profileName);
        }
        return mikhpay_tg_send_payment($chatId, $order);
    }

    /** Durasi validity profil (2h, 1d, 7d, 1w, 1d12h, "2 Jam") ke detik; 0 bila tak dikenal. */
    function mikhpay_tg_validity_seconds($validity) {
        $v = strtolower(trim((string)$validity));
        if ($v === '') {
            return 0;
        }
        $units = ['w' => 604800, 'd' => 86400, 'h' => 3600, 'm' => 60, 's' => 1];
        $words = ['minggu' => 'w', 'hari' => 'd', 'jam' => 'h', 'menit' => 'm', 'detik' => 's'];
        foreach ($words as $word => $unit) {
            $v = str_replace($word, $unit, $v);
        }
        $v = str_replace(' ', '', $v);
        if (!preg_match('/^(\d+[wdhms])+$/', $v)) {
            return 0;
        }
        $total = 0;
        preg_match_all('/(\d+)([wdhms])/', $v, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $total += (int)$m[1] * $units[$m[2]];
        }
        return $total;
    }

    /** Ambang pengingat sebelum habis, sebanding durasi paket. */
    function mikhpay_tg_expiry_reminder_threshold($durationSeconds) {
        if ($durationSeconds > 0 && $durationSeconds <= 6 * 3600) {
            return 1800; // paket jam-an: 30 menit sebelum habis
        }
        if ($durationSeconds > 0 && $durationSeconds <= 2 * 86400) {
            return 3 * 3600; // paket 1-2 hari: 3 jam
        }
        if ($durationSeconds > 0 && $durationSeconds <= 14 * 86400) {
            return 86400; // paket mingguan: 1 hari
        }
        return 3 * 86400; // paket bulanan / durasi tak dikenal: 3 hari
    }

    function mikhpay_tg_human_duration($seconds) {
        $seconds = max(0, (int)$seconds);
        if ($seconds < 3600) {
            return '±' . max(1, (int)round($seconds / 60)) . ' menit';
        }
        if ($seconds < 86400) {
            return '±' . max(1, (int)round($seconds / 3600)) . ' jam';
        }
        return '±' . max(1, (int)round($seconds / 86400)) . ' hari';
    }

    /**
     * Waktu habis voucher dari komentar user hotspot MikroTik (diisi
     * skrip on-login profil saat login pertama, jadi akurat walau
     * pelanggan baru login jauh setelah membeli). Mengembalikan
     * timestamp, 0 bila voucher belum pernah login / sudah tidak ada,
     * atau null bila router tidak bisa ditanya (coba lagi nanti).
     * Koneksi API per sesi dipakai ulang lewat $apis.
     */
    function mikhpay_tg_voucher_expiry($trans, &$apis = null) {
        if (isset($GLOBALS['mikhpay_tg_voucher_expiry_override'])) {
            return call_user_func($GLOBALS['mikhpay_tg_voucher_expiry_override'], $trans);
        }
        $username = (string)($trans['username'] ?? '');
        if ($username === '') {
            return 0;
        }
        $session = (string)($trans['session'] ?? '');
        if ($apis === null) {
            $apis = [];
        }
        if (!array_key_exists($session, $apis)) {
            list($api) = mikhpay_tg_router_api($session);
            $apis[$session] = $api;
        }
        $api = $apis[$session];
        if ($api === null) {
            return null;
        }
        $rows = $api->comm('/ip/hotspot/user/print', [
            '?name' => $username,
            '.proplist' => 'name,comment',
        ]);
        if (!is_array($rows) || empty($rows)) {
            return 0;
        }
        foreach ($rows as $row) {
            if (($row['name'] ?? '') !== $username) {
                continue;
            }
            $comment = trim((string)($row['comment'] ?? ''));
            $expiry = $comment !== '' ? strtotime($comment) : false;
            return $expiry === false ? 0 : $expiry;
        }
        return 0;
    }

    /**
     * Pengingat voucher mau habis ke chat pembeli bot, sekali per
     * voucher, lengkap tombol Beli Lagi. Dipanggil berkala dari
     * process/cron_retry.php. Kandidat disaring dulu dari perkiraan
     * beli+validity (masa aktif sebenarnya mulai login pertama, jadi
     * habis asli tidak pernah lebih awal dari perkiraan itu), lalu
     * waktu habis pastinya dibaca dari MikroTik — voucher yang belum
     * pernah login tidak diingatkan, router offline dicoba lagi pada
     * jalan cron berikutnya. Mengembalikan jumlah terkirim.
     */
    function mikhpay_tg_send_expiry_reminders($now = null) {
        if (!mikhpay_tg_enabled() && !isset($GLOBALS['mikhpay_tg_transport'])) {
            return 0;
        }
        $now = $now === null ? time() : (int)$now;
        $dir = mikhpay_tg_base_dir() . '/data';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $lockFp = @fopen($dir . '/telegram_expiry_reminders.lock', 'c+');
        if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
            if ($lockFp) fclose($lockFp);
            return 0; // jalan cron lain sedang memindai
        }
        $sent = 0;
        $apis = [];
        foreach (mikhpay_tg_trans_files() as $file) {
            $trans = readTransactionFile($file);
            if (!$trans || ($trans['status'] ?? '') !== 'settlement'
                || empty($trans['telegram_chat_id']) || empty($trans['username'])
                || !empty($trans['telegram_expiry_reminded_at'])) {
                continue;
            }
            if (!mikhpay_tg_reminder_allowed($trans)) {
                continue; // belum opt-in / sudah STOP: tidak diingatkan
            }
            $paidAt = (int)($trans['paid_at'] ?? $trans['created_at'] ?? 0);
            if ($paidAt <= 0 || ($now - $paidAt) > 120 * 86400) {
                continue;
            }
            $duration = mikhpay_tg_validity_seconds($trans['validity'] ?? '');
            $threshold = mikhpay_tg_expiry_reminder_threshold($duration);
            if ($duration > 0 && ($paidAt + $duration - $now) > $threshold) {
                continue; // perkiraan saja belum masuk jendela pengingat
            }
            $expiry = mikhpay_tg_voucher_expiry($trans, $apis);
            if ($expiry === null || $expiry === 0) {
                continue; // router offline / belum login: coba lagi nanti
            }
            $remaining = $expiry - $now;
            if ($remaining <= 0) {
                // Sudah habis: tandai agar tidak dipindai terus, tanpa
                // mengirim pengingat yang terlambat.
                $trans['telegram_expiry_reminded_at'] = $now;
                if (substr($file, -4) === '.php') {
                    writeTransactionFile($file, $trans);
                } else {
                    file_put_contents($file, json_encode($trans));
                }
                continue;
            }
            if ($remaining > $threshold) {
                continue;
            }
            $keyboard = [
                [['text' => '🔁 Beli Lagi — ' . (string)($trans['profile'] ?? ''),
                    'callback_data' => 'rebuy:' . mikhpay_tg_order_hash($trans)]],
                [
                    ['text' => '📦 Lihat Paket Lain', 'callback_data' => 'tg:packages'],
                    ['text' => '🔕 STOP', 'callback_data' => 'tg:stop'],
                ],
            ];
            if (mikhpay_tg_send($trans['telegram_chat_id'],
                "⏰ <b>Voucher kamu mau habis</b>\n\n"
                . 'Paket: <b>' . htmlspecialchars((string)($trans['profile'] ?? '')) . "</b>\n"
                . 'Kode: <code>' . htmlspecialchars((string)$trans['username']) . "</code>\n"
                . 'Sisa masa aktif: <b>' . mikhpay_tg_human_duration($remaining) . "</b>\n\n"
                . 'Tekan <b>Beli Lagi</b> untuk paket yang sama, bayar QRIS, '
                . 'kode baru langsung dikirim ke chat ini. '
                . 'Tekan <b>STOP</b> atau balas STOP untuk berhenti menerima pengingat.',
                $keyboard)) {
                $trans['telegram_expiry_reminded_at'] = $now;
                if (substr($file, -4) === '.php') {
                    writeTransactionFile($file, $trans);
                } else {
                    file_put_contents($file, json_encode($trans));
                }
                $sent++;
            }
        }
        foreach ($apis as $api) {
            if ($api !== null) {
                $api->disconnect();
            }
        }
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
        if ($sent > 0) {
            writeAppLog('TELEGRAM_BOT_EXPIRY_REMINDER',
                'Pengingat voucher mau habis dikirim ke ' . $sent . ' chat pembeli bot.');
        }
        return $sent;
    }

    /** Tolak akses admin: catat audit, jawab sopan. */
    function mikhpay_tg_admin_denied($chatId, $action = 'buat voucher') {
        writeAppLog('TELEGRAM_BOT_ADMIN_DENIED',
            'Akses ' . $action . ' admin ditolak: ID Telegram tidak terdaftar sebagai admin.');
        return mikhpay_tg_send($chatId,
            '⛔ Fitur ini khusus admin. ID Telegram kamu belum terdaftar '
            . 'sebagai admin di pengaturan MikhPay.', null, true);
    }

    /** Menu admin: pilih paket untuk voucher tanpa bayar. */
    function mikhpay_tg_send_admin_packages($chatId, $userId) {
        if (!mikhpay_tg_is_admin($userId)) {
            return mikhpay_tg_admin_denied($chatId);
        }
        $profiles = mikhpay_tg_profiles();
        if (empty($profiles)) {
            return mikhpay_tg_send($chatId,
                'Paket belum bisa ditampilkan (router offline atau belum ada paket).', null, true);
        }
        $keyboard = [];
        foreach ($profiles as $prof) {
            $label = '🎟️ ' . $prof['name'];
            if (!empty($prof['validity'])) $label .= ' (' . $prof['validity'] . ')';
            $keyboard[] = [['text' => $label,
                'callback_data' => 'admbuy:' . substr(sha1((string)$prof['name']), 0, 16)]];
        }
        return mikhpay_tg_send($chatId,
            "👑 <b>Menu Admin</b>\nPilih paket untuk membuat voucher <b>tanpa bayar</b> "
            . "(tanpa login web).\n\n🔌 Putuskan koneksi voucher siapa saja: "
            . 'ketik <code>/putuskan</code> untuk daftar voucher yang sedang '
            . 'online, atau <code>/putuskan &lt;kode voucher&gt;</code>.', $keyboard);
    }

    function mikhpay_tg_profile_by_hash($hash) {
        foreach (mikhpay_tg_profiles() as $prof) {
            if (hash_equals(substr(sha1((string)$prof['name']), 0, 16), (string)$hash)) {
                return $prof;
            }
        }
        return null;
    }

    /** Konfirmasi sebelum voucher admin dibuat. */
    function mikhpay_tg_handle_admin_ask($chatId, $userId, $hash) {
        if (!mikhpay_tg_is_admin($userId)) {
            return mikhpay_tg_admin_denied($chatId);
        }
        $prof = mikhpay_tg_profile_by_hash($hash);
        if (!$prof) {
            return mikhpay_tg_send($chatId, 'Paket itu sudah tidak tersedia. Ketik /buatvoucher.', null, true);
        }
        $keyboard = [[
            ['text' => '✅ Ya, Buat Voucher', 'callback_data' => 'admok:' . $hash],
            ['text' => 'Batal', 'callback_data' => 'tg:admmenu'],
        ]];
        return mikhpay_tg_send($chatId,
            "🎟️ <b>Buat voucher tanpa bayar?</b>\n\nPaket: <b>"
            . htmlspecialchars((string)$prof['name']) . '</b>'
            . (!empty($prof['validity']) ? ' (' . htmlspecialchars((string)$prof['validity']) . ')' : '')
            . "\nHarga normal: " . mikhpay_tg_rupiah($prof['price'] ?? 0)
            . "\n\nVoucher langsung dibuat di router dan tercatat di log audit.",
            $keyboard);
    }

    /**
     * Buat voucher admin di router (jalur generate yang sama dengan
     * settlement QRIS), simpan transaksi harga 0 channel telegram_admin.
     * Mengembalikan [trans|null, pesan_error].
     */
    function mikhpay_tg_admin_create_voucher($chatId, $userId, $prof) {
        if (isset($GLOBALS['mikhpay_tg_admin_create_override'])) {
            return call_user_func($GLOBALS['mikhpay_tg_admin_create_override'], $chatId, $userId, $prof);
        }
        $session = mikhpay_tg_router_session();
        if ($session === '') {
            return [null, 'Sesi router belum dikonfigurasi.'];
        }
        $orderId = 'MK-ADMIN-' . preg_replace('/[^a-zA-Z0-9]/', '', (string)$prof['name'])
            . '-' . time() . '-' . strtoupper(bin2hex(random_bytes(4)));
        $trans = [
            'status' => 'processing', 'order_id' => $orderId, 'session' => $session,
            'profile' => (string)$prof['name'], 'price' => 0,
            'base_price' => (float)($prof['price'] ?? 0),
            'validity' => (string)($prof['validity'] ?? ''), 'created_at' => time(),
            'session_id' => 'telegram:' . $chatId, 'channel' => 'telegram_admin',
            'telegram_chat_id' => (string)$chatId, 'telegram_user_id' => (string)$userId,
            'verified_by' => 'telegram_admin',
        ];
        include_once(__DIR__ . '/qris_core.php');
        if (!generateHotspotVoucherForOrder($trans, 'vc-ADMIN-' . $orderId . '-' . date('m.d.y'))) {
            writeAppLog('TELEGRAM_BOT_ADMIN_VOUCHER_FAILED',
                'Voucher admin gagal dibuat paket ' . $prof['name'] . ': '
                . (string)($trans['router_error'] ?? 'router offline'));
            return [null, 'Gagal membuat voucher di router. Coba lagi nanti.'];
        }
        $base = mikhpay_tg_base_dir();
        if (!is_dir($base . '/voucher')) @mkdir($base . '/voucher', 0755, true);
        writeTransactionFile($base . '/voucher/trans-' . $orderId . '.php', $trans);
        writeAppLog('TELEGRAM_BOT_ADMIN_VOUCHER',
            'Voucher tanpa bayar dibuat admin via bot: order ' . $orderId
            . ' paket ' . $prof['name'] . ' kode ' . mikhpay_tg_mask_code($trans['username'])
            . ' oleh ID Telegram ' . preg_replace('/[^0-9]/', '', (string)$userId));
        return [$trans, ''];
    }

    /** Eksekusi voucher admin sesudah konfirmasi; admin dicek ulang. */
    function mikhpay_tg_handle_admin_confirm($chatId, $userId, $hash) {
        if (!mikhpay_tg_is_admin($userId)) {
            return mikhpay_tg_admin_denied($chatId);
        }
        $prof = mikhpay_tg_profile_by_hash($hash);
        if (!$prof) {
            return mikhpay_tg_send($chatId, 'Paket itu sudah tidak tersedia. Ketik /buatvoucher.', null, true);
        }
        list($trans, $error) = mikhpay_tg_admin_create_voucher($chatId, $userId, $prof);
        if (!$trans) {
            return mikhpay_tg_send($chatId, '⚠️ ' . htmlspecialchars($error), null, true);
        }
        return mikhpay_tg_send($chatId,
            "✅ <b>Voucher admin dibuat</b>\n\nPaket: <b>"
            . htmlspecialchars((string)$trans['profile']) . "</b>\nKode voucher: <code>"
            . htmlspecialchars((string)$trans['username']) . "</code>\nPassword: <code>"
            . htmlspecialchars((string)($trans['password'] ?? $trans['username']))
            . "</code>\n\nSambungkan ke wifi hotspot lalu masukkan kode di atas "
            . 'sebagai username & password. Ketik /buatvoucher untuk membuat lagi.',
            null, true);
    }

    /**
     * Kode voucher yang aman diteruskan ke router & callback_data
     * (maks 64 byte): huruf/angka plus . _ @ -, tanpa spasi/simbol lain.
     * Kode voucher hasil generate memang alfanumerik; username hotspot
     * manual yang memakai karakter di luar ini tetap bisa diputuskan
     * lewat panel web/router.
     */
    function mikhpay_tg_valid_voucher_code($code) {
        return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._@-]{0,47}$/', (string)$code);
    }

    /**
     * Voucher yang sedang online (sesi aktif hotspot MikroTik),
     * dikelompokkan per username. Mengembalikan daftar
     * [user, sessions, uptime, address], atau null bila router tidak
     * bisa ditanya (jangan tampilkan "tidak ada yang online" palsu).
     */
    function mikhpay_tg_online_vouchers() {
        if (isset($GLOBALS['mikhpay_tg_online_vouchers_override'])) {
            return call_user_func($GLOBALS['mikhpay_tg_online_vouchers_override']);
        }
        list($api, $error) = mikhpay_tg_router_api('');
        if ($api === null) {
            return null;
        }
        $rows = $api->comm('/ip/hotspot/active/print', [
            '.proplist' => 'user,address,uptime',
        ]);
        $api->disconnect();
        $grouped = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $user = (string)($row['user'] ?? '');
                if ($user === '') {
                    continue;
                }
                if (!isset($grouped[$user])) {
                    $grouped[$user] = [
                        'user' => $user, 'sessions' => 0,
                        'uptime' => (string)($row['uptime'] ?? ''),
                        'address' => (string)($row['address'] ?? ''),
                    ];
                }
                $grouped[$user]['sessions']++;
            }
        }
        ksort($grouped, SORT_NATURAL | SORT_FLAG_CASE);
        return array_values($grouped);
    }

    /**
     * Admin: /putuskan tanpa kode — daftar voucher yang sedang online,
     * satu tombol per voucher. Menekan tombol lanjut ke konfirmasi yang
     * sama dengan /putuskan <kode>; router belum diubah di langkah ini.
     */
    function mikhpay_tg_send_admin_online($chatId, $userId) {
        if (!mikhpay_tg_is_admin($userId)) {
            return mikhpay_tg_admin_denied($chatId, 'putuskan koneksi voucher');
        }
        $online = mikhpay_tg_online_vouchers();
        if ($online === null) {
            return mikhpay_tg_send($chatId,
                '⚠️ Daftar online tidak bisa dicek saat ini (router offline?). '
                . 'Coba lagi nanti, atau ketik <code>/putuskan &lt;kode voucher&gt;</code>.',
                null, true);
        }
        if (empty($online)) {
            return mikhpay_tg_send($chatId,
                "🟢 <b>Voucher online (admin)</b>\n\nTidak ada voucher yang "
                . 'sedang terhubung saat ini. Untuk voucher tertentu ketik '
                . '<code>/putuskan &lt;kode voucher&gt;</code>.', null, true);
        }
        $totalSessions = 0;
        foreach ($online as $row) {
            $totalSessions += (int)$row['sessions'];
        }
        $text = "🟢 <b>Voucher online (admin)</b>\n"
            . count($online) . ' voucher, ' . $totalSessions . " sesi aktif.\n"
            . 'Tekan voucher untuk memutuskan koneksinya (konfirmasi dulu).';
        $keyboard = [];
        $shown = 0;
        $skipped = 0;
        foreach ($online as $row) {
            $code = (string)$row['user'];
            if (!mikhpay_tg_valid_voucher_code($code)) {
                $skipped++;
                continue;
            }
            if ($shown >= 20) {
                continue;
            }
            $shown++;
            $detail = (int)$row['sessions'] . ' sesi';
            if ((string)$row['uptime'] !== '') {
                $detail .= ' • ' . (string)$row['uptime'];
            }
            $text .= "\n• <code>" . htmlspecialchars($code) . '</code> — '
                . htmlspecialchars($detail)
                . ((string)$row['address'] !== ''
                    ? ' • ' . htmlspecialchars((string)$row['address']) : '');
            $keyboard[] = [[
                'text' => '🔌 Putuskan — ' . $code . ' (' . $detail . ')',
                'callback_data' => 'admdc:' . $code,
            ]];
        }
        if (count($online) - $skipped > $shown) {
            $text .= "\n\nMenampilkan " . $shown . ' dari '
                . (count($online) - $skipped)
                . ' voucher. Untuk yang lain ketik '
                . '<code>/putuskan &lt;kode voucher&gt;</code>.';
        }
        if ($skipped > 0) {
            $text .= "\n" . $skipped . ' username online tidak ditampilkan '
                . 'sebagai tombol (karakter di luar kode voucher); putuskan '
                . 'lewat panel web/router.';
        }
        return mikhpay_tg_send($chatId, $text,
            $keyboard !== [] ? $keyboard : null, $keyboard === []);
    }

    /**
     * Admin: /putuskan <kode voucher> — putuskan koneksi voucher siapa
     * saja (bukan hanya voucher chat ini). Langkah 1: cek admin, validasi
     * kode, tampilkan status terhubung + konfirmasi; router belum diubah.
     */
    function mikhpay_tg_handle_admin_disconnect_ask($chatId, $userId, $code) {
        if (!mikhpay_tg_is_admin($userId)) {
            return mikhpay_tg_admin_denied($chatId, 'putuskan koneksi voucher');
        }
        $code = trim((string)$code);
        if ($code === '') {
            // Tanpa kode: deteksi yang sedang online, tombol per voucher.
            return mikhpay_tg_send_admin_online($chatId, $userId);
        }
        if (!mikhpay_tg_valid_voucher_code($code)) {
            return mikhpay_tg_send($chatId,
                'Kode voucher tidak valid. Ketik satu kode saja, contoh: '
                . '<code>/putuskan abc12</code>', null, true);
        }
        // Status terhubung saat ini agar admin yakin sasarannya benar
        // sebelum menekan konfirmasi (jalur cek yang sama dengan
        // Voucher Saya; sesi '' = sesi router bawaan instalasi).
        $active = mikhpay_tg_active_users([[
            'status' => 'settlement', 'username' => $code, 'session' => '',
        ]]);
        if ($active === null) {
            $status = '⚠️ Koneksi tidak bisa dicek saat ini (router offline?)';
        } elseif (!empty($active[$code])) {
            $status = '🟢 Terhubung (' . (int)$active[$code] . ' sesi aktif)';
        } else {
            $status = '⚪ Tidak sedang terhubung';
        }
        $text = "🔌 <b>Putuskan koneksi voucher ini? (Admin)</b>\n\n"
            . 'Kode: <code>' . htmlspecialchars($code) . "</code>\n"
            . 'Status: ' . $status . "\n\n"
            . 'Semua perangkat yang sedang memakai voucher ini akan terputus '
            . 'dan cookie loginnya dihapus. Voucher tidak dihapus/dinonaktifkan '
            . '— pemiliknya bisa login lagi dengan kode yang sama.';
        $keyboard = [[
            ['text' => '✅ Ya, Putuskan', 'callback_data' => 'admdcok:' . $code],
            ['text' => 'Batal', 'callback_data' => 'admdc:batal'],
        ]];
        return mikhpay_tg_send($chatId, $text, $keyboard);
    }

    /**
     * Langkah 2: admin dicek ulang saat konfirmasi (tombol bisa saja
     * diteruskan ke chat lain), cooldown 1 menit per admin+voucher,
     * lalu hapus sesi aktif + cookie hotspot yang sama persis dengan
     * Putuskan Koneksi milik pelanggan. Audit kode tersamar.
     */
    function mikhpay_tg_handle_admin_disconnect_confirm($chatId, $userId, $code) {
        if (!mikhpay_tg_is_admin($userId)) {
            return mikhpay_tg_admin_denied($chatId, 'putuskan koneksi voucher');
        }
        $code = trim((string)$code);
        if (!mikhpay_tg_valid_voucher_code($code)) {
            return mikhpay_tg_send($chatId,
                'Kode voucher tidak valid. Ketik ulang: '
                . '<code>/putuskan &lt;kode voucher&gt;</code>', null, true);
        }
        $remaining = mikhpay_tg_disconnect_cooldown(
            $chatId, 'admin-' . substr(sha1($code), 0, 16), 60);
        if ($remaining > 0) {
            return mikhpay_tg_send($chatId,
                'Baru saja dicoba untuk voucher ini. Tunggu ±'
                . max(1, (int)ceil($remaining / 60))
                . ' menit sebelum memutuskan koneksinya lagi.', null, true);
        }
        list($ok, $removed, $error) = mikhpay_tg_disconnect_voucher([
            'username' => $code, 'session' => '', 'profile' => '',
        ]);
        writeAppLog($ok ? 'TELEGRAM_BOT_ADMIN_DISCONNECT' : 'TELEGRAM_BOT_ADMIN_DISCONNECT_FAILED',
            'Putuskan koneksi voucher oleh admin via bot: kode '
            . mikhpay_tg_mask_code($code)
            . ' sesi diputus ' . (int)$removed
            . ' oleh ID Telegram ' . preg_replace('/[^0-9]/', '', (string)$userId)
            . ($ok ? '' : ' gagal: ' . $error));
        if (!$ok) {
            return mikhpay_tg_send($chatId, '⚠️ ' . htmlspecialchars($error), null, true);
        }
        if ($removed === 0) {
            return mikhpay_tg_send($chatId,
                'ℹ️ Tidak ada sesi aktif untuk voucher <code>'
                . htmlspecialchars($code) . '</code> — tidak ada koneksi yang '
                . 'diputuskan (cookie loginnya, bila ada, sudah dibersihkan). '
                . 'Periksa lagi kodenya bila pelanggan merasa sedang terhubung.',
                null, true);
        }
        return mikhpay_tg_send($chatId,
            '✅ Koneksi voucher <code>' . htmlspecialchars($code)
            . '</code> diputuskan (' . (int)$removed . ' sesi) dan cookie '
            . 'loginnya dibersihkan. Pemilik voucher bisa login lagi dengan '
            . 'kode yang sama.', null, true);
    }

    /** Daftar perintah bot (chat acak & bantuan), fallback teks lengkap. */
    function mikhpay_tg_command_list_text($userId = '') {
        $adminUrl = mikhpay_tg_admin_contact_url();
        return "👋 <b>Perintah bot voucher</b>\n"
            . "/start atau <b>menu</b> — daftar paket & beli voucher\n"
            . "/voucher atau <b>voucher saya</b> — voucher yang dibeli chat ini\n"
            . "/status atau <b>status</b> — cek pesanan / kirim ulang kode\n"
            . "/batal atau <b>batal</b> — batalkan pesanan yang belum dibayar\n"
            . "<b>kirim ulang</b> — kirim ulang kode voucher lunas terakhir\n"
            . ($adminUrl !== '' ? "/admin atau <b>hubungi admin</b> — kontak admin\n" : '')
            . "/bantuan atau <b>bantuan</b> — daftar semua perintah\n"
            . "<b>YA</b> — aktifkan pengingat voucher mau habis (sesudah membeli)\n"
            . "<b>STOP</b> — berhenti menerima pengingat\n"
            . (mikhpay_tg_is_admin($userId)
                ? "/buatvoucher — admin: buat voucher tanpa bayar\n/putuskan &lt;kode&gt; — admin: putuskan koneksi voucher\n" : '')
            . "\nTekan salah satu tombol di bawah, atau ketik perintahnya. "
            . 'Bayar QRIS sesuai nominal persis, kode voucher dikirim otomatis ke chat ini.';
    }

    /** Bantuan: daftar perintah + tombol Paket/Voucher Saya/Cek Status. */
    function mikhpay_tg_send_help($chatId, $userId = '') {
        $keyboard = mikhpay_tg_command_keyboard(false);
        if (mikhpay_tg_admin_contact_url() !== '') {
            $keyboard[1][] = mikhpay_tg_admin_button();
        }
        return mikhpay_tg_send($chatId, mikhpay_tg_command_list_text($userId), $keyboard);
    }

    /** Chat acak: daftar perintah + 4 tombol cepat, bukan langsung paket. */
    function mikhpay_tg_send_command_list($chatId, $userId = '') {
        return mikhpay_tg_send($chatId, mikhpay_tg_command_list_text($userId),
            mikhpay_tg_command_keyboard(true));
    }

    /**
     * Proses satu update Telegram. Deduplikasi update_id + batas frekuensi
     * per chat ada di telegram_webhook.php; fungsi ini murni logika bot
     * supaya bisa diuji lokal dengan transport mock.
     */
    function mikhpay_tg_handle_update($update) {
        if (isset($update['callback_query']) && is_array($update['callback_query'])) {
            $cb = $update['callback_query'];
            $chatId = $cb['message']['chat']['id'] ?? null;
            $chatType = $cb['message']['chat']['type'] ?? '';
            $userId = $cb['from']['id'] ?? '';
            mikhpay_tg_api('answerCallbackQuery', ['callback_query_id' => $cb['id'] ?? '']);
            if ($chatId === null || $chatType !== 'private') {
                return;
            }
            $data = (string)($cb['data'] ?? '');
            // Tombol pada notifikasi pesanan aktif.
            if ($data === 'tg:pay') {
                $pending = mikhpay_tg_pending_order($chatId);
                if ($pending) {
                    mikhpay_tg_send_payment($chatId, $pending);
                } else {
                    mikhpay_tg_send($chatId, 'Tidak ada pesanan aktif. Ketik /start untuk memilih paket.', null, true);
                }
                return;
            }
            if ($data === 'tg:packages') {
                mikhpay_tg_send_packages($chatId);
                return;
            }
            if ($data === 'tg:status') {
                mikhpay_tg_handle_status($chatId);
                return;
            }
            if ($data === 'tg:cancel') {
                mikhpay_tg_handle_cancel($chatId);
                return;
            }
            if ($data === 'tg:voucher') {
                mikhpay_tg_send_my_vouchers($chatId);
                return;
            }
            if ($data === 'tg:help') {
                mikhpay_tg_send_help($chatId, $userId);
                return;
            }
            if ($data === 'tg:admin') {
                mikhpay_tg_handle_admin($chatId);
                return;
            }
            if ($data === 'tg:ya') {
                mikhpay_tg_handle_reminder_ya($chatId);
                return;
            }
            if ($data === 'tg:stop') {
                mikhpay_tg_handle_reminder_stop($chatId);
                return;
            }
            if ($data === 'tg:resend') {
                mikhpay_tg_resend_latest_voucher($chatId);
                return;
            }
            if ($data === 'tg:admmenu') {
                mikhpay_tg_send_admin_packages($chatId, $userId);
                return;
            }
            if (strpos($data, 'rebuy:') === 0) {
                mikhpay_tg_handle_rebuy($chatId, $userId, substr($data, 6));
                return;
            }
            if (strpos($data, 'dcok:') === 0) {
                mikhpay_tg_handle_disconnect_confirm($chatId, $userId, substr($data, 5));
                return;
            }
            if (strpos($data, 'dc:') === 0) {
                mikhpay_tg_handle_disconnect_ask($chatId, $userId, substr($data, 3));
                return;
            }
            if (strpos($data, 'admdcok:') === 0) {
                mikhpay_tg_handle_admin_disconnect_confirm($chatId, $userId, substr($data, 8));
                return;
            }
            if ($data === 'admdc:batal') {
                if (!mikhpay_tg_is_admin($userId)) {
                    mikhpay_tg_admin_denied($chatId, 'putuskan koneksi voucher');
                } else {
                    mikhpay_tg_send($chatId,
                        'Dibatalkan — koneksi voucher tidak diubah. '
                        . 'Ketik /putuskan &lt;kode voucher&gt; bila perlu.', null, true);
                }
                return;
            }
            if (strpos($data, 'admdc:') === 0) {
                mikhpay_tg_handle_admin_disconnect_ask($chatId, $userId, substr($data, 6));
                return;
            }
            if (strpos($data, 'admok:') === 0) {
                mikhpay_tg_handle_admin_confirm($chatId, $userId, substr($data, 6));
                return;
            }
            if (strpos($data, 'admbuy:') === 0) {
                mikhpay_tg_handle_admin_ask($chatId, $userId, substr($data, 7));
                return;
            }
            if (strpos($data, 'buy:') !== 0) {
                // Tombol lama/tidak dikenal: jelaskan, jangan diam.
                mikhpay_tg_send($chatId,
                    '⚠️ Tombol itu sudah tidak berlaku. Tekan Paket untuk mulai lagi, '
                    . 'atau hubungi admin bila kendalamu belum selesai.',
                    [[
                        ['text' => '📦 Paket', 'callback_data' => 'tg:packages'],
                        mikhpay_tg_admin_button(),
                    ]]);
                return;
            }
            $hash = substr($data, 4);
            $profileName = null;
            foreach (mikhpay_tg_profiles() as $prof) {
                if (hash_equals(substr(sha1((string)$prof['name']), 0, 16), $hash)) {
                    $profileName = $prof['name'];
                    break;
                }
            }
            if ($profileName === null) {
                mikhpay_tg_send($chatId,
                    'Paket itu sudah tidak tersedia. Tekan Paket atau ketik /start untuk daftar terbaru.',
                    [[['text' => '📦 Paket', 'callback_data' => 'tg:packages']]]);
                return;
            }
            // Pesanan sebelumnya belum dibayar: ingatkan dulu, jangan
            // buat pesanan baru (satu pending per pelanggan).
            $pending = mikhpay_tg_pending_order($chatId);
            if ($pending) {
                mikhpay_tg_send_active_order($chatId, $pending, $profileName);
                return;
            }
            list($trans, $error) = mikhpay_tg_create_order($chatId, $userId, $profileName);
            if (!$trans) {
                mikhpay_tg_send_order_error($chatId, $error);
                return;
            }
            // Balapan dua ketukan: yang kembali pesanan lama paket lain.
            if ((string)($trans['profile'] ?? '') !== (string)$profileName) {
                mikhpay_tg_send_active_order($chatId, $trans, $profileName);
                return;
            }
            mikhpay_tg_send_payment($chatId, $trans);
            return;
        }

        $message = $update['message'] ?? null;
        if (!is_array($message)) {
            return;
        }
        $chatId = $message['chat']['id'] ?? null;
        $chatType = $message['chat']['type'] ?? '';
        if ($chatId === null || $chatType !== 'private') {
            return; // hanya chat pribadi: kode voucher tidak boleh bocor ke grup
        }
        $userId = $message['from']['id'] ?? '';
        $text = trim((string)($message['text'] ?? ''));
        $command = strtolower(strtok($text, " \t\n@"));
        // Label keyboard shortcut persisten = perintah yang sama.
        $shortcutLabels = [
            '📦 paket' => '/paket',
            '🧾 status' => '/status',
            '🎫 voucher saya' => '/voucher',
            '❌ batal' => '/batal',
            '🆘 hubungi admin' => '/admin',
            '❓ bantuan' => '/bantuan',
        ];
        $lowerText = function_exists('mb_strtolower') ? mb_strtolower($text) : strtolower($text);
        $lowerText = preg_replace('/\s+/', ' ', trim($lowerText));
        if (isset($shortcutLabels[$lowerText])) {
            $command = $shortcutLabels[$lowerText];
        }
        // Kata polos ala WhatsApp dikenali sama seperti perintah garis miring.
        $plainWords = [
            'menu' => '/paket', 'paket' => '/paket', 'start' => '/paket',
            'status' => '/status', 'cek status' => '/status',
            'batal' => '/batal',
            'voucher saya' => '/voucher', 'voucher' => '/voucher',
            'bantuan' => '/bantuan', 'help' => '/bantuan',
            'hubungi admin' => '/admin', 'admin' => '/admin',
            'kirim ulang' => '/kirim_ulang', 'kirimkan ulang' => '/kirim_ulang',
            'ya' => '/ya', 'stop' => '/stop',
        ];
        if (isset($plainWords[$lowerText])) {
            $command = $plainWords[$lowerText];
        }
        // Argumen sesudah perintah (mis. /putuskan abc12, juga bentuk
        // /putuskan@namabot abc12 dari shortcut Telegram).
        $commandArg = '';
        if (preg_match('/^\/[a-z]+(?:@\S+)?\s+(.+)$/is', $text, $argMatch)) {
            $commandArg = trim($argMatch[1]);
        }
        switch ($command) {
            case '/start':
            case '/paket':
            case '/beli':
                mikhpay_tg_send_packages($chatId);
                break;
            case '/status':
                mikhpay_tg_handle_status($chatId);
                break;
            case '/voucher':
            case '/vouchersaya':
                mikhpay_tg_send_my_vouchers($chatId);
                break;
            case '/batal':
                mikhpay_tg_handle_cancel($chatId);
                break;
            case '/admin':
                if (mikhpay_tg_is_admin($userId)) {
                    mikhpay_tg_send_admin_packages($chatId, $userId);
                } else {
                    mikhpay_tg_handle_admin($chatId);
                }
                break;
            case '/buatvoucher':
            case '/vouchergratis':
                mikhpay_tg_send_admin_packages($chatId, $userId);
                break;
            case '/putuskan':
                mikhpay_tg_handle_admin_disconnect_ask($chatId, $userId, $commandArg);
                break;
            case '/kirim_ulang':
            case '/kirimulang':
                mikhpay_tg_resend_latest_voucher($chatId);
                break;
            case '/ya':
                mikhpay_tg_handle_reminder_ya($chatId);
                break;
            case '/stop':
                mikhpay_tg_handle_reminder_stop($chatId);
                break;
            case '/bantuan':
            case '/help':
                mikhpay_tg_send_help($chatId, $userId);
                break;
            default:
                mikhpay_tg_send_command_list($chatId, $userId);
        }
    }
}
