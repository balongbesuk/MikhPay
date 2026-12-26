<?php
// Helper function to load environment variables from .env
if (!function_exists('loadMikhmonEnv')) {
    function loadMikhmonEnv($path) {
        if (!file_exists($path)) {
            return;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            // Skip comments, empty lines, and PHP execution protection tags
            if (empty($line) || strpos($line, '#') === 0 || strpos($line, '<?php') === 0 || strpos($line, 'exit;') !== false || strpos($line, '?>') !== false) {
                continue;
            }
            if (strpos($line, '=') !== false) {
                list($name, $value) = explode('=', $line, 2);
                $name = trim($name);
                $value = trim($value);
                // Strip surrounding quotes
                $value = trim($value, '"\'');
                if (!array_key_exists($name, $_SERVER) && !array_key_exists($name, $_ENV)) {
                    if (function_exists('putenv')) {
                        putenv(sprintf('%s=%s', $name, $value));
                    }
                    $_ENV[$name] = $value;
                    $_SERVER[$name] = $value;
                }
            }
        }
    }
}

// Helper function to safely read environment variables
if (!function_exists('mikhmonEnv')) {
    function mikhmonEnv($name, $default = null) {
        if (isset($_ENV[$name])) {
            return $_ENV[$name];
        }
        if (isset($_SERVER[$name])) {
            return $_SERVER[$name];
        }
        $val = function_exists('getenv') ? getenv($name) : false;
        return $val !== false ? $val : $default;
    }
}

// Load .env configuration from root (prefer secure .env.php)
if (file_exists(__DIR__ . '/../.env.php')) {
    loadMikhmonEnv(__DIR__ . '/../.env.php');
} else {
    loadMikhmonEnv(__DIR__ . '/../.env');
}

// Helper function for structured logging
if (!function_exists('writeAppLog')) {
    function writeAppLog($type, $message) {
        $logDir = __DIR__ . '/../logs';
        if (!file_exists($logDir)) {
            mkdir($logDir, 0755, true);
            file_put_contents($logDir . '/.htaccess', "Deny from all\n");
        }
        
        $logFile = $logDir . '/error.log.php';
        $prefix = "<?php header('HTTP/1.0 403 Forbidden'); exit; ?>\n";
        
        // Log Rotation if size > 5MB
        if (file_exists($logFile) && filesize($logFile) > 5 * 1024 * 1024) {
            $archiveFile = $logDir . '/error-' . date('Ymd-His') . '.log.php';
            @rename($logFile, $archiveFile);
            
            // Clean up old archives, keep only the latest 3
            $archives = glob($logDir . '/error-*.log.php');
            if (is_array($archives) && count($archives) > 3) {
                sort($archives);
                for ($i = 0; $i < count($archives) - 3; $i++) {
                    @unlink($archives[$i]);
                }
            }
        }
        
        $isNewFile = !file_exists($logFile);
        $fp = fopen($logFile, 'ab');
        if ($fp) {
            if (flock($fp, LOCK_EX)) {
                if ($isNewFile) {
                    fwrite($fp, $prefix);
                }
                $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'CLI';
                $logMessage = sprintf("[%s] [%s] [%s] %s\n", date('Y-m-d H:i:s'), $type, $ip, $message);
                fwrite($fp, $logMessage);
                fflush($fp);
                flock($fp, LOCK_UN);
            }
            fclose($fp);
        }

        // Siarkan log secara real-time via WebSocket ke dasbor admin jika aktif
        $ws_key = mikhmonEnv('WS_APP_KEY');
        if (!empty($ws_key) && function_exists('triggerWebSocketPaidEvent')) {
            $ws_id = mikhmonEnv('WS_APP_ID');
            $ws_sec = mikhmonEnv('WS_APP_SECRET');
            $ws_clus = mikhmonEnv('WS_CLUSTER');
            @triggerWebSocketPaidEvent(
                $ws_id,
                $ws_key,
                $ws_sec,
                $ws_clus,
                'admin-events',
                'new-log',
                [
                    'time' => date('Y-m-d H:i:s'),
                    'type' => $type,
                    'ip' => $ip,
                    'message' => $message
                ]
            );
        }
    }
}

// Helper untuk mengirim notifikasi Telegram
if (!function_exists('sendTelegramNotification')) {
    function sendTelegramNotification($message) {
        $dbSettings = new \App\Models\AppSettings();
        $token = $dbSettings->get('telegram_bot_token', mikhmonEnv('TELEGRAM_BOT_TOKEN', ''));
        $chatId = $dbSettings->get('telegram_chat_id', mikhmonEnv('TELEGRAM_CHAT_ID', ''));
        
        if (empty($token) || empty($chatId)) {
            return false;
        }
        
        $url = "https://api.telegram.org/bot" . $token . "/sendMessage";
        $data = array(
            'chat_id' => $chatId,
            'text' => $message,
            'parse_mode' => 'HTML'
        );
        
        $options = array(
            'http' => array(
                'header'  => "Content-type: application/x-www-form-urlencoded\r\n",
                'method'  => 'POST',
                'content' => http_build_query($data),
                'timeout' => 5,
            ),
            'ssl' => array(
                'verify_peer' => true,
                'verify_peer_name' => true,
            )
        );
        
        $context  = stream_context_create($options);
        $result = @file_get_contents($url, false, $context);

        if ($result === false) {
            writeAppLog("TELEGRAM_ERROR", "Gagal mengirim notifikasi Telegram (jaringan/HTTP).");
            return false;
        }
        // Telegram bisa membalas HTTP 200 dengan ok=false pada sebagian
        // kegagalan; jangan laporkan terkirim bila API menolaknya.
        $decoded = json_decode($result, true);
        if (!is_array($decoded) || empty($decoded['ok'])) {
            $desc = is_array($decoded) && isset($decoded['description']) ? (string)$decoded['description'] : 'respons tidak dikenal';
            writeAppLog("TELEGRAM_ERROR", "Telegram menolak notifikasi: " . $desc);
            return false;
        }
        return true;
    }
}

// Helper untuk mengirim event asinkron ke Pusher / Soketi WebSocket
if (!function_exists('triggerWebSocketPaidEvent')) {
    function triggerWebSocketPaidEvent($app_id, $key, $secret, $cluster, $channel, $event, $data) {
        $auth_version = '1.0';
        $auth_key = $key;
        $auth_timestamp = time();
        
        $body = json_encode([
            'name' => $event,
            'channel' => $channel,
            'data' => json_encode($data)
        ]);
        
        $body_md5 = md5($body);
        $path = "/apps/{$app_id}/events";
        
        // Buat signature Pusher REST API
        $params = "auth_key={$auth_key}&auth_timestamp={$auth_timestamp}&auth_version={$auth_version}&body_md5={$body_md5}";
        $string_to_sign = "POST\n{$path}\n{$params}";
        $auth_signature = hash_hmac('sha256', $string_to_sign, $secret);
        
        // Deteksi host WebSocket (Self-hosted Soketi atau official Cloud Pusher)
        $ws_host = mikhmonEnv('WS_HOST') ?: "api-{$cluster}.pusher.com";
        $ws_scheme = mikhmonEnv('WS_SCHEME') ?: "http";
        $ws_port = mikhmonEnv('WS_PORT') ?: ($ws_scheme === 'https' ? '443' : '80');
        
        $url = "{$ws_scheme}://{$ws_host}:{$ws_port}{$path}?{$params}&auth_signature={$auth_signature}";
        
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => $body,
                'timeout' => 5,
                'ignore_errors' => true
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true
            ]
        ]);
        
        $response = @file_get_contents($url, false, $context);
        return $response;
    }
}

// QRIS environment variables config overrides
// H6 (v3.2.29) — token webhook dipisah dari API key admin:
// - MIKHMON_API_KEY = API key admin (api.php). Satu-satunya kunci yang boleh
//   memanggil action=update_gopay_token (putar token GoPay).
// - QRIS_WEBHOOK_TOKEN = token KHUSUS verifikasi pembayaran (qris_verify.php).
//   Bisa diisi di .env.php server atau dibuat dari menu Aplikasi Android
//   (tersimpan di pengaturan aplikasi/database; nilai JANGAN ditulis di repo).
// - QRIS_SECRET_TOKEN = token lama. qris_verify.php masih menerimanya selama
//   masa transisi (fallback bila QRIS_WEBHOOK_TOKEN belum diset) — pencabutan
//   penerimaan token lama adalah LANGKAH TERPISAH, bukan di ronde ini.
$mikhmon_api_key = mikhmonEnv('MIKHMON_API_KEY', "");
$qris_mode = filter_var(mikhmonEnv('QRIS_MODE', false), FILTER_VALIDATE_BOOLEAN);
$qris_static_string = mikhmonEnv('QRIS_STATIC_STRING', "");
$qris_secret_token = mikhmonEnv('QRIS_SECRET_TOKEN', "");
$qris_webhook_token = mikhmonEnv('QRIS_WEBHOOK_TOKEN', "");

$insecure_placeholders = ['YOUR_MIKHMON_API_KEY_HERE', 'isi_dengan_api_key_rahasia_anda', 'token_rahasia', 'isi_dengan_token_rahasia_anda', 'isi_dengan_token_webhook_anda'];
if (in_array($mikhmon_api_key, $insecure_placeholders, true)) $mikhmon_api_key = '';
if (in_array($qris_secret_token, $insecure_placeholders, true)) $qris_secret_token = '';
if (in_array($qris_webhook_token, $insecure_placeholders, true)) $qris_webhook_token = '';

$ws_app_id = mikhmonEnv('WS_APP_ID', "");
$ws_app_key = mikhmonEnv('WS_APP_KEY', "");
$ws_app_secret = mikhmonEnv('WS_APP_SECRET', "");
$ws_cluster = mikhmonEnv('WS_CLUSTER', "ap1");

$ws_host = mikhmonEnv('WS_HOST', "");
$ws_port = mikhmonEnv('WS_PORT', "");
$ws_scheme = mikhmonEnv('WS_SCHEME', "");

$encryption_key = mikhmonEnv('ENCRYPTION_KEY', "128");

// Kunci enkripsi default/placeholder diketahui publik — password router yang
// disimpan dengan kunci ini praktis tidak terenkripsi. Jangan ubah logika
// enkripsi/dekripsi yang sudah berjalan (data lama tetap harus bisa dibaca),
// tapi tandai agar penyimpanan password router BARU ditolak sampai kunci
// diganti dengan nilai acak (lihat settings/settings.php).
$encryption_key_insecure = ($encryption_key === '' || $encryption_key === '128'
    || in_array($encryption_key, ['mikhmon_secure_key_placeholder', 'ganti_dengan_kunci_enkripsi_unik_anda'], true));

/**
 * Perbandingan rahasia dalam waktu konstan (anti timing attack).
 * Dipakai untuk API key dan token QRIS. Mengembalikan false bila salah
 * satu sisi kosong — hash_equals() melempar ValueError untuk string kosong.
 */
if (!function_exists('verifySecret')) {
    function verifySecret($input, $expected) {
        if (!is_string($input) || !is_string($expected) || $input === '' || $expected === '') {
            return false;
        }
        return hash_equals($expected, $input);
    }
}

/**
 * Token webhook QRIS yang dibuat dari menu Aplikasi Android (v3.2.37).
 * Tersimpan di pengaturan aplikasi/database (pola telegram_bot_token),
 * BUKAN ditulis ke .env.php dari web. Mengembalikan '' bila belum dibuat,
 * kelas pengaturan tidak tersedia, atau database tidak bisa dibaca —
 * pemanggil tetap memakai token dari .env.php seperti sebelumnya.
 */
if (!function_exists('mikhpayDbQrisWebhookToken')) {
    function mikhpayDbQrisWebhookToken() {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $cached = '';
        if (!class_exists('App\\Models\\AppSettings')) {
            return $cached;
        }
        try {
            $settings = new \App\Models\AppSettings();
            $token = $settings->get('qris_webhook_token', '');
        } catch (Throwable $e) {
            return $cached;
        }
        if (!is_string($token)) {
            return $cached;
        }
        $token = trim($token);
        $insecurePlaceholders = ['YOUR_MIKHMON_API_KEY_HERE', 'isi_dengan_api_key_rahasia_anda', 'token_rahasia', 'isi_dengan_token_rahasia_anda', 'isi_dengan_token_webhook_anda'];
        if ($token === '' || in_array($token, $insecurePlaceholders, true)) {
            return $cached;
        }
        $cached = $token;
        return $cached;
    }
}

/**
 * Token webhook yang ditampilkan menu Aplikasi Android untuk disalin ke
 * aplikasi: hasil generate database lebih dulu, lalu QRIS_WEBHOOK_TOKEN
 * .env.php, lalu token lama masa transisi. 'source' hanya kode sumber
 * (database/env/legacy/none) — aman ditampilkan tanpa nilai tokennya.
 */
if (!function_exists('mikhpayAndroidWebhookTokenInfo')) {
    function mikhpayAndroidWebhookTokenInfo() {
        global $qris_webhook_token, $qris_secret_token;
        $dbToken = mikhpayDbQrisWebhookToken();
        if ($dbToken !== '') {
            return array('value' => $dbToken, 'source' => 'database');
        }
        if (is_string($qris_webhook_token) && $qris_webhook_token !== '') {
            return array('value' => $qris_webhook_token, 'source' => 'env');
        }
        if (is_string($qris_secret_token) && $qris_secret_token !== '') {
            return array('value' => $qris_secret_token, 'source' => 'legacy');
        }
        return array('value' => '', 'source' => 'none');
    }
}

/**
 * Himpunan token yang diterima qris_verify.php: token database hasil
 * generate menu Aplikasi Android + QRIS_WEBHOOK_TOKEN .env.php + token
 * lama QRIS_SECRET_TOKEN masa transisi (MacroDroid/aplikasi lama tidak
 * putus). API key admin sengaja TIDAK masuk himpunan ini.
 */
if (!function_exists('mikhpayAcceptedQrisWebhookTokens')) {
    function mikhpayAcceptedQrisWebhookTokens() {
        global $qris_webhook_token, $qris_secret_token;
        $tokens = array();
        foreach (array(mikhpayDbQrisWebhookToken(), $qris_webhook_token, $qris_secret_token) as $token) {
            if (is_string($token) && $token !== '' && !in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }
        }
        return $tokens;
    }
}

/**
 * Membaca data transaksi dengan aman (mendukung enkapsulasi PHP pelindung)
 */
if (!function_exists('readTransactionFile')) {
    function readTransactionFile($filepath) {
        if (!file_exists($filepath)) {
            return null;
        }
        $content = @file_get_contents($filepath);
        if ($content === false) {
            return null;
        }
        // Bersihkan tag pembuka PHP jika ada
        $jsonContent = preg_replace('/^<\?php.*?\?>\s*/s', '', $content);
        return json_decode($jsonContent, true);
    }
}

/**
 * Menulis data transaksi dengan aman dengan menyematkan header pelindung PHP 403 Forbidden
 */
if (!function_exists('writeTransactionFile')) {
    function writeTransactionFile($filepath, $data) {
        $prefix = "<?php header('HTTP/1.0 403 Forbidden'); exit; ?>\n";
        return @file_put_contents($filepath, $prefix . json_encode($data));
    }
}

/**
 * Batas waktu bayar pesanan QRIS (detik), SATU aturan untuk semua jalur:
 * alokasi kode unik, settlement, tampilan/riwayat/chat, countdown portal,
 * pemulihan pesanan pending, dan cron pembersih. Jangan buat batas lain
 * (dulu 15/20/30 menit bercampur — kode unik bisa dipakai ulang sementara
 * pesanan lama masih bisa di-settle, pembayaran tertukar orang).
 */
if (!defined('MIKHPAY_ORDER_TTL')) {
    define('MIKHPAY_ORDER_TTL', 900); // 15 menit
}

/**
 * Pesanan pending yang sudah melewati batas waktu bayar dianggap
 * kedaluwarsa untuk tampilan/status. Umur dihitung dari created_at
 * (bukan paid_at/file_time yang bisa berubah saat berkas ditulis ulang).
 * Status selain pending (settlement/paid_pending_generate/dll) tidak
 * pernah kedaluwarsa oleh aturan ini.
 */
if (!function_exists('mikhpay_order_is_expired')) {
    function mikhpay_order_is_expired($trans, $now = null) {
        if (!is_array($trans) || ($trans['status'] ?? '') !== 'pending') {
            return false;
        }
        $created = (int)($trans['created_at'] ?? 0);
        if ($created <= 0) {
            $created = (int)($trans['file_time'] ?? 0);
        }
        if ($created <= 0) {
            return false;
        }
        return (($now === null ? time() : (int)$now) - $created) >= MIKHPAY_ORDER_TTL;
    }
}

require_once __DIR__ . '/version.php';
