<?php
/**
 * Uji lokal bot Telegram dengan transport mock (tanpa token asli/jaringan).
 * Jalankan: php tests/test-telegram-bot.php
 */
error_reporting(E_ALL);
ini_set('display_errors', 1);

$base = sys_get_temp_dir() . '/mikhpay-tg-test-' . getmypid();
mkdir($base . '/voucher', 0755, true);
mkdir($base . '/data', 0755, true);
$GLOBALS['mikhpay_tg_base_dir'] = $base;

// Isolasi konfigurasi live: uji ini juga dijalankan di server yang bot
// Telegram-nya aktif. Kosongkan env terkait SEBELUM env_config.php
// memuat .env.php (pemuatnya tidak menimpa kunci yang sudah ada), dan
// pakai override pengaturan kosong agar database live tidak terbaca.
// Tanpa ini, "default mati tanpa env" dan "token salah ditolak" gagal
// di server karena token+secret live membuat bot terbaca aktif.
foreach (['TELEGRAM_BOT_TOKEN', 'TELEGRAM_WEBHOOK_SECRET',
    'TELEGRAM_CHAT_ID', 'TELEGRAM_ROUTER_SESSION',
    'MIKHPAY_PUBLIC_URL'] as $envKey) {
    $_ENV[$envKey] = '';
    $_SERVER[$envKey] = '';
    putenv($envKey . '=');
}
$GLOBALS['mikhpay_tg_settings_override'] = [];

require_once dirname(__DIR__) . '/include/env_config.php';
require_once dirname(__DIR__) . '/include/telegram_bot.php';

$sent = [];
$GLOBALS['mikhpay_tg_transport'] = function ($method, $params) use (&$sent) {
    $sent[] = [$method, $params];
    return true;
};
$GLOBALS['mikhpay_tg_profiles_override'] = [
    ['name' => '2-Jam', 'price' => 2000, 'validity' => '2h'],
    ['name' => '1-Hari', 'price' => 5000, 'validity' => '1d'],
];
$ordersCreated = 0;
$GLOBALS['mikhpay_tg_create_order_override'] = function ($chatId, $userId, $profileName) use (&$ordersCreated, $base) {
    $existing = mikhpay_tg_pending_order($chatId);
    if ($existing) return [$existing, ''];
    $ordersCreated++;
    $trans = [
        'status' => 'pending', 'order_id' => 'MK-TEST-' . $ordersCreated,
        'session' => 'sesi', 'profile' => $profileName, 'price' => 5045,
        'base_price' => 5000, 'validity' => '1d', 'created_at' => time(),
        'session_id' => 'telegram:' . $chatId,
        'qris_string' => '00020101021226670018ID.CO.QRIS.WWW011893600915315590123402091234567890303UMI51440014ID.CO.QRIS.WWW0215ID20231234567890303UMI52045414530336054075045.005802ID5910CONTOH TOKO6007JAKARTA61051011062070703A016304ABCD',
        'channel' => 'telegram', 'telegram_chat_id' => (string)$chatId,
        'telegram_user_id' => (string)$userId,
        'telegram_claim_hash' => hash('sha256', 'token-uji'),
        'telegram_claim_token' => 'token-uji',
    ];
    writeTransactionFile($base . '/voucher/trans-' . $trans['order_id'] . '.php', $trans);
    return [$trans, ''];
};
$_ENV['MIKHPAY_PUBLIC_URL'] = 'https://contoh.com';

$fail = 0;
function check($label, $cond) {
    global $fail;
    echo ($cond ? "OK   " : "GAGAL") . " $label\n";
    if (!$cond) $fail++;
}
function lastText($sent) {
    for ($i = count($sent) - 1; $i >= 0; $i--) {
        if ($sent[$i][0] === 'sendMessage') return $sent[$i][1]['text'];
    }
    return '';
}

// /start menampilkan tombol paket
mikhpay_tg_handle_update(['update_id' => 1, 'message' => [
    'chat' => ['id' => 111, 'type' => 'private'], 'from' => ['id' => 111], 'text' => '/start',
]]);
$kb = $sent[count($sent) - 1][1]['reply_markup']['inline_keyboard'] ?? [];
check('/start: 2 tombol paket', count($kb) === 2);
check('/start: label harga', strpos($kb[1][0]['text'], 'Rp 5.000') !== false);

// Grup diabaikan (kode tidak boleh bocor ke grup)
$before = count($sent);
mikhpay_tg_handle_update(['update_id' => 2, 'message' => [
    'chat' => ['id' => -999, 'type' => 'group'], 'from' => ['id' => 111], 'text' => '/start',
]]);
check('grup diabaikan', count($sent) === $before);

// Pilih paket -> pesanan + nominal unik + tombol QRIS
$buyData = $kb[1][0]['callback_data'];
mikhpay_tg_handle_update(['update_id' => 3, 'callback_query' => [
    'id' => 'cb1', 'from' => ['id' => 111], 'data' => $buyData,
    'message' => ['chat' => ['id' => 111, 'type' => 'private']],
]]);
check('pesanan dibuat sekali', $ordersCreated === 1);
$photoCall = $sent[count($sent) - 1];
check('QRIS dikirim sebagai gambar di chat', $photoCall[0] === 'sendPhoto'
    && substr($photoCall[1]['_photo_png'] ?? '', 0, 8) === "\x89PNG\r\n\x1a\n");
check('caption nominal unik + order', strpos($photoCall[1]['caption'] ?? '', 'Rp 5.045') !== false
    && strpos($photoCall[1]['caption'] ?? '', 'MK-TEST-1') !== false);
$payKb = $photoCall[1]['reply_markup']['inline_keyboard'] ?? [];
check('tombol QRIS ke portal+token klaim',
    isset($payKb[0][0]['url']) && strpos($payKb[0][0]['url'], 'https://contoh.com/frontpage.php?claim_order=MK-TEST-1&claim_token=') === 0);

// Gambar QR gagal kirim -> jatuh ke pesan teks + tombol portal
$realTransport = $GLOBALS['mikhpay_tg_transport'];
$GLOBALS['mikhpay_tg_transport'] = function ($method, $params) use (&$sent) {
    $sent[] = [$method, $params];
    return $method !== 'sendPhoto';
};
$fallbackTrans = mikhpay_tg_pending_order(111);
check('fallback teks bila gambar gagal', mikhpay_tg_send_payment(111, $fallbackTrans) === true
    && strpos(lastText($sent), 'Rp 5.045') !== false);
$GLOBALS['mikhpay_tg_transport'] = $realTransport;

// Ketuk lagi -> pesanan pending yang sama (anti-dobel)
mikhpay_tg_handle_update(['update_id' => 4, 'callback_query' => [
    'id' => 'cb2', 'from' => ['id' => 111], 'data' => $buyData,
    'message' => ['chat' => ['id' => 111, 'type' => 'private']],
]]);
check('anti-dobel: tetap 1 pesanan', $ordersCreated === 1);

// Tekan paket LAIN saat pesanan belum dibayar -> notif pesanan aktif,
// tidak ada pesanan baru, ada tombol bayar/status/batal
$otherBuyData = $kb[0][0]['callback_data'];
mikhpay_tg_handle_update(['update_id' => 41, 'callback_query' => [
    'id' => 'cb2b', 'from' => ['id' => 111], 'data' => $otherBuyData,
    'message' => ['chat' => ['id' => 111, 'type' => 'private']],
]]);
$activeText = lastText($sent);
$activeKb = $sent[count($sent) - 1][1]['reply_markup']['inline_keyboard'] ?? [];
$activeCallbacks = [];
foreach ($activeKb as $row) {
    foreach ($row as $btn) $activeCallbacks[] = $btn['callback_data'] ?? '';
}
check('paket lain saat pending: tetap 1 pesanan', $ordersCreated === 1);
check('notif pesanan masih aktif + paket/nominal/order aktif',
    strpos($activeText, 'masih aktif') !== false
    && strpos($activeText, '2-Jam') !== false
    && strpos($activeText, '1-Hari') !== false
    && strpos($activeText, 'Rp 5.045') !== false
    && strpos($activeText, 'MK-TEST-1') !== false
    && strpos($activeText, 'batalkan dulu') !== false);
check('notif aktif: tombol bayar/status/batal',
    $activeCallbacks === ['tg:pay', 'tg:status', 'tg:cancel']);

// /start saat pending juga mengingatkan, bukan daftar paket baru
mikhpay_tg_handle_update(['update_id' => 42, 'message' => [
    'chat' => ['id' => 111, 'type' => 'private'], 'from' => ['id' => 111], 'text' => '/start',
]]);
check('/start saat pending: notif aktif', strpos(lastText($sent), 'masih aktif') !== false
    && $ordersCreated === 1);

// Tombol Bayar pada notif aktif mengirim ulang QRIS pesanan aktif
mikhpay_tg_handle_update(['update_id' => 43, 'callback_query' => [
    'id' => 'cb2c', 'from' => ['id' => 111], 'data' => 'tg:pay',
    'message' => ['chat' => ['id' => 111, 'type' => 'private']],
]]);
check('tombol bayar: QRIS pesanan aktif terkirim ulang',
    $sent[count($sent) - 1][0] === 'sendPhoto'
    && strpos($sent[count($sent) - 1][1]['caption'] ?? '', 'MK-TEST-1') !== false
    && $ordersCreated === 1);

// Tombol Batalkan pada notif aktif membatalkan, lalu bisa pesan lagi
mikhpay_tg_handle_update(['update_id' => 44, 'callback_query' => [
    'id' => 'cb2d', 'from' => ['id' => 333], 'data' => $buyData,
    'message' => ['chat' => ['id' => 333, 'type' => 'private']],
]]);
mikhpay_tg_handle_update(['update_id' => 45, 'callback_query' => [
    'id' => 'cb2e', 'from' => ['id' => 333], 'data' => 'tg:cancel',
    'message' => ['chat' => ['id' => 333, 'type' => 'private']],
]]);
check('tombol batalkan: pending batal + keyboard shortcut',
    mikhpay_tg_pending_order(333) === null
    && strpos(lastText($sent), 'dibatalkan') !== false
    && !empty($sent[count($sent) - 1][1]['reply_markup']['is_persistent']));

// Label keyboard shortcut bekerja seperti perintah
mikhpay_tg_handle_update(['update_id' => 46, 'message' => [
    'chat' => ['id' => 444, 'type' => 'private'], 'from' => ['id' => 444], 'text' => '📦 Paket',
]]);
$shortcutKb = $sent[count($sent) - 1][1]['reply_markup']['inline_keyboard'] ?? [];
check('shortcut Paket: daftar paket tampil', count($shortcutKb) === 2);
mikhpay_tg_handle_update(['update_id' => 47, 'message' => [
    'chat' => ['id' => 444, 'type' => 'private'], 'from' => ['id' => 444], 'text' => '❓ Bantuan',
]]);
$helpKbTexts = [];
foreach ($sent[count($sent) - 1][1]['reply_markup']['inline_keyboard'] ?? [] as $row) {
    foreach ($row as $btn) $helpKbTexts[] = $btn['text'];
}
check('shortcut Bantuan: daftar perintah + tombol Paket/Voucher/Cek Status',
    strpos(lastText($sent), 'Perintah bot voucher') !== false
    && strpos(lastText($sent), 'kirim ulang') !== false
    && $helpKbTexts === ['📦 Paket', '🎫 Voucher Saya', '🧾 Cek Status']);
mikhpay_tg_handle_update(['update_id' => 48, 'message' => [
    'chat' => ['id' => 444, 'type' => 'private'], 'from' => ['id' => 444], 'text' => '🧾 Status',
]]);
check('shortcut Status bekerja', strpos(lastText($sent), 'Belum ada pesanan') !== false);

// Paket tidak dikenal ditolak
mikhpay_tg_handle_update(['update_id' => 5, 'callback_query' => [
    'id' => 'cb3', 'from' => ['id' => 111], 'data' => 'buy:0000000000000000',
    'message' => ['chat' => ['id' => 111, 'type' => 'private']],
]]);
check('paket tak dikenal ditolak', strpos(lastText($sent), 'tidak tersedia') !== false);

// Settlement -> voucher terkirim sekali saja (idempoten)
$trans = mikhpay_tg_pending_order(111);
$trans['status'] = 'settlement';
$trans['username'] = 'abc12';
$trans['password'] = 'abc12';
$before = count($sent);
check('deliver pertama terkirim', mikhpay_tg_deliver_voucher($trans) && count($sent) === $before + 1);
check('kode voucher di chat', strpos(lastText($sent), 'abc12') !== false);
check('deliver kedua tidak dobel', mikhpay_tg_deliver_voucher($trans) && count($sent) === $before + 1);
writeTransactionFile($base . '/voucher/trans-' . $trans['order_id'] . '.php', $trans);

// /status mengirim ulang atas permintaan pemilik chat
mikhpay_tg_handle_update(['update_id' => 6, 'message' => [
    'chat' => ['id' => 111, 'type' => 'private'], 'from' => ['id' => 111], 'text' => '/status',
]]);
check('/status kirim ulang kode', strpos(lastText($sent), 'abc12') !== false);

// Chat lain tidak melihat pesanan orang
mikhpay_tg_handle_update(['update_id' => 7, 'message' => [
    'chat' => ['id' => 222, 'type' => 'private'], 'from' => ['id' => 222], 'text' => '/status',
]]);
check('chat lain: belum ada pesanan', strpos(lastText($sent), 'Belum ada pesanan') !== false);

// /batal membatalkan pending milik sendiri
mikhpay_tg_handle_update(['update_id' => 8, 'callback_query' => [
    'id' => 'cb4', 'from' => ['id' => 222], 'data' => $buyData,
    'message' => ['chat' => ['id' => 222, 'type' => 'private']],
]]);
mikhpay_tg_handle_update(['update_id' => 9, 'message' => [
    'chat' => ['id' => 222, 'type' => 'private'], 'from' => ['id' => 222], 'text' => '/batal',
]]);
check('/batal bekerja', strpos(lastText($sent), 'dibatalkan') !== false
    && mikhpay_tg_pending_order(222) === null);

// Default mati tanpa token+secret
check('default mati tanpa env', mikhpay_tg_enabled() === false);

// --- Deteksi URL publik di belakang tunnel/proxy (tanpa env) ---
unset($_ENV['MIKHPAY_PUBLIC_URL']);
$GLOBALS['mikhpay_tg_settings_override'] = [];
$_SERVER['SCRIPT_NAME'] = '/admin.php';
unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT'],
    $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_X_FORWARDED_HOST'],
    $_SERVER['HTTP_FORWARDED'], $_SERVER['HTTP_CF_VISITOR']);
// Tunnel: PHP melihat HTTP lokal, header forwarded dari proxy privat
$_SERVER['REMOTE_ADDR'] = '172.16.0.5';
$_SERVER['HTTP_HOST'] = 'situs-lokal:2727';
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
$_SERVER['HTTP_X_FORWARDED_HOST'] = 'contoh.com';
check('tunnel: forwarded proto+host dihormati',
    mikhpay_tg_webhook_url() === 'https://contoh.com/telegram_webhook.php');
// Cloudflare: hanya CF-Visitor, host publik diteruskan apa adanya
unset($_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_X_FORWARDED_HOST']);
$_SERVER['HTTP_HOST'] = 'contoh.com';
$_SERVER['HTTP_CF_VISITOR'] = '{"scheme":"https"}';
check('tunnel: CF-Visitor https',
    mikhpay_tg_webhook_url() === 'https://contoh.com/telegram_webhook.php');
unset($_SERVER['HTTP_CF_VISITOR']);
// RFC 7239 Forwarded
$_SERVER['HTTP_HOST'] = 'situs-lokal';
$_SERVER['HTTP_FORWARDED'] = 'for=203.0.113.9;proto=https;host=contoh.com';
check('tunnel: header Forwarded',
    mikhpay_tg_webhook_url() === 'https://contoh.com/telegram_webhook.php');
unset($_SERVER['HTTP_FORWARDED']);
// Tanpa header apa pun, domain publik -> https (TLS di proxy/tunnel)
$_SERVER['HTTP_HOST'] = 'contoh.com';
check('tanpa header: domain publik naik https',
    mikhpay_tg_webhook_url() === 'https://contoh.com/telegram_webhook.php');
// Tanpa header, host lokal tetap http (ditolak saat Sambungkan)
$_SERVER['HTTP_HOST'] = '192.168.1.10:2727';
check('tanpa header: IP lokal tetap http',
    mikhpay_tg_webhook_url() === 'http://192.168.1.10:2727/telegram_webhook.php');
$_SERVER['HTTP_HOST'] = 'mikhpay.test';
check('tanpa header: .test tetap http',
    mikhpay_tg_webhook_url() === 'http://mikhpay.test/telegram_webhook.php');
// Header forwarded dari internet (REMOTE publik) = palsu, diabaikan
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_HOST'] = '192.168.1.10';
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
$_SERVER['HTTP_X_FORWARDED_HOST'] = 'jahat.example.com';
check('forwarded dari publik diabaikan',
    mikhpay_tg_webhook_url() === 'http://192.168.1.10/telegram_webhook.php');
unset($_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_X_FORWARDED_HOST']);
// Host forwarded tidak valid diabaikan walau dari proxy privat
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'contoh.com';
$_SERVER['HTTP_X_FORWARDED_HOST'] = 'jahat.com@evil.com';
check('forwarded host tidak valid diabaikan',
    mikhpay_tg_webhook_url() === 'https://contoh.com/telegram_webhook.php');
unset($_SERVER['HTTP_X_FORWARDED_HOST'], $_SERVER['REMOTE_ADDR']);
// Normalisasi alamat ketikan admin
check('normalisasi basis domain',
    mikhpay_tg_normalize_webhook_url('https://contoh.com') === 'https://contoh.com/telegram_webhook.php');
check('normalisasi subdirektori',
    mikhpay_tg_normalize_webhook_url('https://contoh.com/mikhpay/') === 'https://contoh.com/mikhpay/telegram_webhook.php');
check('normalisasi tolak http/userinfo/query',
    mikhpay_tg_normalize_webhook_url('http://contoh.com') === ''
    && mikhpay_tg_normalize_webhook_url('https://user:pass@contoh.com') === ''
    && mikhpay_tg_normalize_webhook_url('https://contoh.com/?x=1') === '');

// --- Menu Aplikasi Telegram: sambungkan/tes/putuskan (mock Bot API) ---
$GLOBALS['mikhpay_tg_settings_override'] = [];
$apiCalls = [];
$GLOBALS['mikhpay_tg_transport'] = function ($method, $params, $token = '') use (&$apiCalls) {
    $apiCalls[] = [$method, $params, $token];
    if ($method === 'getMe') {
        return $token === 'token-uji-valid'
            ? ['ok' => true, 'result' => ['username' => 'bot_uji']]
            : ['ok' => false, 'description' => 'Unauthorized'];
    }
    if ($method === 'getWebhookInfo') {
        return ['ok' => true, 'result' => ['url' => 'https://contoh.com/telegram_webhook.php', 'pending_update_count' => 0]];
    }
    return ['ok' => true, 'result' => true];
};
$_SERVER['HTTP_HOST'] = 'contoh.com';
$_SERVER['HTTPS'] = 'on';
$_SERVER['SCRIPT_NAME'] = '/admin.php';
check('webhook url dari host request', mikhpay_tg_webhook_url() === 'https://contoh.com/telegram_webhook.php');

// Token salah ditolak, tidak ada yang tersimpan
list($ok) = mikhpay_tg_connect('token-salah', mikhpay_tg_webhook_url());
check('token salah ditolak', $ok === false && mikhpay_tg_enabled() === false
    && ($GLOBALS['mikhpay_tg_settings_override']['telegram_bot_token'] ?? '') === '');

// URL non-HTTPS ditolak sebelum memanggil Telegram
$callsBefore = count($apiCalls);
list($ok) = mikhpay_tg_connect('token-uji-valid', 'http://contoh.com/telegram_webhook.php');
check('webhook http ditolak', $ok === false && count($apiCalls) === $callsBefore);

// Sambungkan: getMe -> secret acak tersimpan -> setWebhook secret sama
list($ok, $msg, $username) = mikhpay_tg_connect('token-uji-valid', mikhpay_tg_webhook_url());
$savedSecret = $GLOBALS['mikhpay_tg_settings_override']['telegram_webhook_secret'] ?? '';
$hookCall = null;
foreach ($apiCalls as $call) {
    if ($call[0] === 'setWebhook') $hookCall = $call;
}
check('sambungkan berhasil + username', $ok === true && $username === 'bot_uji');
check('secret acak 64 hex tersimpan', (bool)preg_match('/^[0-9a-f]{64}$/', $savedSecret));
check('setWebhook url+secret cocok', $hookCall !== null
    && $hookCall[1]['url'] === 'https://contoh.com/telegram_webhook.php'
    && $hookCall[1]['secret_token'] === $savedSecret
    && $hookCall[2] === 'token-uji-valid');
$commandsCall = null;
$menuCall = null;
foreach ($apiCalls as $call) {
    if ($call[0] === 'setMyCommands') $commandsCall = $call;
    if ($call[0] === 'setChatMenuButton') $menuCall = $call;
}
$commandNames = array_column($commandsCall[1]['commands'] ?? [], 'command');
check('shortcut: setMyCommands 12 perintah saat sambungkan',
    $commandNames === ['start', 'paket', 'status', 'voucher', 'batal', 'admin', 'buatvoucher', 'putuskan', 'bantuan', 'kirim_ulang', 'ya', 'stop']
    && ($commandsCall[2] ?? '') === 'token-uji-valid');
check('shortcut: tombol menu bot = commands',
    ($menuCall[1]['menu_button']['type'] ?? '') === 'commands');
check('bot aktif dari database', mikhpay_tg_enabled() === true
    && mikhpay_tg_token() === 'token-uji-valid'
    && mikhpay_tg_webhook_secret() === $savedSecret);
$status = mikhpay_tg_status();
check('status tanpa nilai rahasia', $status['connected'] === true
    && $status['username'] === 'bot_uji' && $status['token_source'] === 'database'
    && strpos(json_encode($status), 'token-uji-valid') === false
    && strpos(json_encode($status), $savedSecret) === false);

// Database mengalahkan .env.php lama
$_ENV['TELEGRAM_BOT_TOKEN'] = 'token-env-lama';
$_ENV['TELEGRAM_WEBHOOK_SECRET'] = 'secret-env-lama';
check('database prioritas atas env', mikhpay_tg_token() === 'token-uji-valid'
    && mikhpay_tg_webhook_secret() === $savedSecret);

// Tes koneksi
list($ok, $msg) = mikhpay_tg_test();
check('tes koneksi ok', $ok === true && strpos($msg, '@bot_uji') !== false);

// Putuskan: deleteWebhook + mati walau env lama terisi, token tetap ada
list($ok) = mikhpay_tg_disconnect();
$deleted = false;
foreach ($apiCalls as $call) {
    if ($call[0] === 'deleteWebhook') $deleted = true;
}
check('putuskan: webhook dihapus + bot mati', $ok === true && $deleted
    && mikhpay_tg_enabled() === false);
check('putuskan: token tetap untuk notifikasi', mikhpay_tg_token() === 'token-uji-valid');

// Sambungkan lagi tanpa tempel token (pakai tersimpan)
list($ok) = mikhpay_tg_connect('', mikhpay_tg_webhook_url());
check('sambungkan ulang token tersimpan', $ok === true && mikhpay_tg_enabled() === true);
check('alamat publik tersimpan dari menu',
    ($GLOBALS['mikhpay_tg_settings_override']['telegram_public_url'] ?? '') === 'https://contoh.com');

// Admin mengoreksi alamat webhook di kolom menu (panel via alamat lokal):
// basis domain diterima, tersimpan, dan mengalahkan turunan request.
$_SERVER['HTTP_HOST'] = '192.168.1.10';
unset($_SERVER['HTTPS']);
list($ok) = mikhpay_tg_connect('', 'https://toko.contoh.com');
$hookCall = null;
foreach ($apiCalls as $call) {
    if ($call[0] === 'setWebhook') $hookCall = $call;
}
check('sambungkan alamat koreksi admin', $ok === true
    && $hookCall !== null
    && $hookCall[1]['url'] === 'https://toko.contoh.com/telegram_webhook.php'
    && mikhpay_tg_webhook_url() === 'https://toko.contoh.com/telegram_webhook.php'
    && mikhpay_tg_public_url() === 'https://toko.contoh.com');
unset($_ENV['TELEGRAM_BOT_TOKEN'], $_ENV['TELEGRAM_WEBHOOK_SECRET']);

// Tautan portal "Pesan lewat Bot Telegram": hanya saat bot aktif +
// username tersimpan valid, mengarah t.me/<username> tanpa hardcode.
check('tautan portal bot saat aktif',
    mikhpay_tg_portal_bot_url() === 'https://t.me/bot_uji');
$GLOBALS['mikhpay_tg_settings_override']['telegram_bot_username'] = '@bot_uji';
check('tautan portal bot username ber-@', mikhpay_tg_portal_bot_url() === 'https://t.me/bot_uji');
$GLOBALS['mikhpay_tg_settings_override']['telegram_bot_username'] = 'bot uji!';
check('tautan portal bot username tidak valid disembunyikan',
    mikhpay_tg_portal_bot_url() === '');
$GLOBALS['mikhpay_tg_settings_override']['telegram_bot_username'] = 'bot_uji';
$GLOBALS['mikhpay_tg_settings_override']['telegram_bot_disabled'] = '1';
check('tautan portal bot saat diputuskan disembunyikan',
    mikhpay_tg_portal_bot_url() === '');
$GLOBALS['mikhpay_tg_settings_override']['telegram_bot_disabled'] = '';

// Kabar GoPay aktif lagi: hanya chat yang sempat ditolak, dedupe,
// kedaluwarsa 24 jam, sekali saja per kejadian, tombol paket.
mikhpay_tg_record_gopay_waiter(111);
mikhpay_tg_record_gopay_waiter(111);
mikhpay_tg_record_gopay_waiter(222);
$waiters = json_decode(file_get_contents($base . '/data/telegram_gopay_waiters.json'), true);
$waiters['333'] = time() - 90000; // ditolak >24 jam lalu: tidak dikabari
file_put_contents($base . '/data/telegram_gopay_waiters.json', json_encode($waiters));
check('daftar tunggu dedupe per chat', count($waiters) === 3);
$callsBefore = count($apiCalls);
check('kabar GoPay aktif terkirim ke yang ditolak saja',
    mikhpay_tg_notify_gopay_recovered() === 2);
$recoveryCalls = array_slice($apiCalls, $callsBefore);
$recoveryChats = array_map(function ($c) { return (string)$c[1]['chat_id']; }, $recoveryCalls);
sort($recoveryChats);
check('kabar hanya ke 111+222, bukan broadcast/kedaluwarsa',
    $recoveryChats === ['111', '222']
    && strpos($recoveryCalls[0][1]['text'], 'sudah bisa lagi') !== false
    && ($recoveryCalls[0][1]['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '') === 'tg:packages');
check('kabar sekali saja per kejadian', mikhpay_tg_notify_gopay_recovered() === 0);
// Bot diputuskan: kabar ditahan, daftar tidak hangus.
mikhpay_tg_record_gopay_waiter(444);
$GLOBALS['mikhpay_tg_settings_override']['telegram_bot_disabled'] = '1';
check('bot mati: kabar ditahan', mikhpay_tg_notify_gopay_recovered() === 0);
$GLOBALS['mikhpay_tg_settings_override']['telegram_bot_disabled'] = '';
check('bot hidup lagi: kabar tertahan terkirim', mikhpay_tg_notify_gopay_recovered() === 1);
// Tombol Lihat Paket pada kabar membuka daftar paket.
mikhpay_tg_handle_update(['update_id' => 99, 'callback_query' => [
    'id' => 'cb99', 'from' => ['id' => 111], 'data' => 'tg:packages',
    'message' => ['chat' => ['id' => 555, 'type' => 'private']],
]]);
$lastCall = $apiCalls[count($apiCalls) - 1];
check('tombol paket kabar membuka daftar paket',
    $lastCall[0] === 'sendMessage'
    && count($lastCall[1]['reply_markup']['inline_keyboard'] ?? []) === 2);


// Voucher Saya + Putuskan Koneksi: hanya voucher milik chat itu.
$mine = [
    'status' => 'settlement', 'order_id' => 'MK-TEST-VOUCHER-1',
    'session' => 'sesi', 'profile' => '1-Hari', 'price' => 5045,
    'created_at' => time() - 3600, 'paid_at' => time() - 3500,
    'username' => 'kode1234', 'password' => 'kode1234',
    'channel' => 'telegram', 'telegram_chat_id' => '111', 'telegram_user_id' => '111',
];
writeTransactionFile($base . '/voucher/trans-' . $mine['order_id'] . '.php', $mine);
$theirs = $mine;
$theirs['order_id'] = 'MK-TEST-VOUCHER-2';
$theirs['username'] = 'milik999';
$theirs['telegram_chat_id'] = '222';
$theirs['telegram_user_id'] = '222';
writeTransactionFile($base . '/voucher/trans-' . $theirs['order_id'] . '.php', $theirs);
$GLOBALS['mikhpay_tg_active_users_override'] = function ($orders) {
    return ['kode1234' => 1];
};
mikhpay_tg_handle_update(['update_id' => 100, 'message' => [
    'chat' => ['id' => 111, 'type' => 'private'], 'from' => ['id' => 111], 'text' => '/voucher',
]]);
$listCall = $apiCalls[count($apiCalls) - 1];
$listText = $listCall[1]['text'] ?? '';
$listKb = $listCall[1]['reply_markup']['inline_keyboard'] ?? [];
check('voucher saya: kode+paket+status terhubung tampil',
    strpos($listText, 'kode1234') !== false && strpos($listText, '1-Hari') !== false
    && strpos($listText, 'Terhubung') !== false);
check('voucher saya: voucher chat lain tidak tampil',
    strpos($listText, 'milik999') === false);
$dcData = '';
foreach ($listKb as $row) {
    foreach ($row as $btn) {
        if (strpos($btn['callback_data'] ?? '', 'dc:') === 0) $dcData = $btn['callback_data'];
    }
}
check('voucher saya: tombol putuskan per voucher', $dcData !== '');

// Tekan Putuskan -> konfirmasi dulu, router belum disentuh.
$disconnectCalls = 0;
$GLOBALS['mikhpay_tg_disconnect_override'] = function ($trans) use (&$disconnectCalls) {
    $disconnectCalls++;
    return [true, 1, ''];
};
mikhpay_tg_handle_update(['update_id' => 101, 'callback_query' => [
    'id' => 'cb101', 'from' => ['id' => 111], 'data' => $dcData,
    'message' => ['chat' => ['id' => 111, 'type' => 'private']],
]]);
$askCall = $apiCalls[count($apiCalls) - 1];
check('putuskan: konfirmasi dulu sebelum eksekusi',
    $disconnectCalls === 0
    && strpos($askCall[1]['text'] ?? '', 'Putuskan koneksi voucher ini?') !== false
    && strpos($askCall[1]['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '', 'dcok:') === 0);

// Konfirmasi pemilik -> sesi diputus.
mikhpay_tg_handle_update(['update_id' => 102, 'callback_query' => [
    'id' => 'cb102', 'from' => ['id' => 111],
    'data' => $askCall[1]['reply_markup']['inline_keyboard'][0][0]['callback_data'],
    'message' => ['chat' => ['id' => 111, 'type' => 'private']],
]]);
check('putuskan: pemilik berhasil, 1 sesi diputus',
    $disconnectCalls === 1
    && strpos(lastText($apiCalls), 'diputuskan (1 sesi)') !== false);

// Cooldown: konfirmasi lagi langsung ditolak tanpa menyentuh router.
mikhpay_tg_handle_update(['update_id' => 103, 'callback_query' => [
    'id' => 'cb103', 'from' => ['id' => 111],
    'data' => $askCall[1]['reply_markup']['inline_keyboard'][0][0]['callback_data'],
    'message' => ['chat' => ['id' => 111, 'type' => 'private']],
]]);
check('putuskan: cooldown anti-spam',
    $disconnectCalls === 1 && strpos(lastText($apiCalls), 'Tunggu') !== false);

// Chat lain memakai tombol voucher 111 -> ditolak, router tidak disentuh.
mikhpay_tg_handle_update(['update_id' => 104, 'callback_query' => [
    'id' => 'cb104', 'from' => ['id' => 222],
    'data' => $askCall[1]['reply_markup']['inline_keyboard'][0][0]['callback_data'],
    'message' => ['chat' => ['id' => 222, 'type' => 'private']],
]]);
check('putuskan: voucher orang lain ditolak',
    $disconnectCalls === 1
    && strpos(lastText($apiCalls), 'tidak ditemukan di riwayat chat ini') !== false);

// Label shortcut Voucher Saya = /voucher.
mikhpay_tg_handle_update(['update_id' => 105, 'message' => [
    'chat' => ['id' => 111, 'type' => 'private'], 'from' => ['id' => 111],
    'text' => '🎫 Voucher Saya',
]]);
check('shortcut Voucher Saya membuka riwayat',
    strpos(lastText($apiCalls), 'Voucher Saya') !== false);
check('mask kode untuk log audit', mikhpay_tg_mask_code('kode1234') === 'ko***');

// Voucher Saya hanya menampilkan lunas + menunggu bayar aktif;
// dibatalkan/kedaluwarsa/pending basi disembunyikan.
$mkOrder = function ($orderId, $chatId, $status, $profile, $createdAgo, $username = null) use ($base) {
    $t = [
        'status' => $status, 'order_id' => $orderId, 'session' => 'sesi',
        'profile' => $profile, 'price' => 5045,
        'created_at' => time() - $createdAgo,
        'channel' => 'telegram', 'telegram_chat_id' => (string)$chatId,
        'telegram_user_id' => (string)$chatId,
    ];
    if ($status === 'settlement') {
        $t['paid_at'] = time() - $createdAgo;
        $t['username'] = $username ?? ('kode' . $chatId);
        $t['password'] = $t['username'];
    }
    writeTransactionFile($base . '/voucher/trans-' . $orderId . '.php', $t);
};
$mkOrder('MK-TEST-VS-LUNAS', 333, 'settlement', 'PaketLunas', 3600);
$mkOrder('MK-TEST-VS-TERHUBUNG', 333, 'settlement', 'PaketTerhubung', 5400, 'kode333aktif');
$mkOrder('MK-TEST-VS-LAMA', 333, 'settlement', 'PaketLama', 7200, 'kode333lama');
$mkOrder('MK-TEST-VS-PENDING', 333, 'pending', 'PaketPendingAktif', 60);
$mkOrder('MK-TEST-VS-BATAL', 333, 'cancelled', 'PaketBatal', 30);
$mkOrder('MK-TEST-VS-KEDALUWARSA', 333, 'expired', 'PaketKedaluwarsa', 40);
$mkOrder('MK-TEST-VS-BASI', 333, 'pending', 'PaketPendingBasi', 3600);
$GLOBALS['mikhpay_tg_active_users_override'] = function ($orders) {
    return ['kode1234' => 1, 'kode333aktif' => 1];
};
mikhpay_tg_handle_update(['update_id' => 1051, 'message' => [
    'chat' => ['id' => 333, 'type' => 'private'], 'from' => ['id' => 333], 'text' => '/voucher',
]]);
$vsText = lastText($apiCalls);
$vsKbTexts = [];
foreach ($apiCalls[count($apiCalls) - 1][1]['reply_markup']['inline_keyboard'] ?? [] as $row) {
    foreach ($row as $btn) $vsKbTexts[] = $btn['text'];
}
$GLOBALS['mikhpay_tg_active_users_override'] = function ($orders) {
    return ['kode1234' => 1];
};
check('voucher saya: lunas + pending aktif tampil',
    strpos($vsText, 'PaketLunas') !== false
    && strpos($vsText, 'PaketPendingAktif') !== false
    && strpos($vsText, 'Belum dibayar') !== false);
check('voucher saya: dibatalkan/kedaluwarsa/pending basi disembunyikan',
    strpos($vsText, 'PaketBatal') === false
    && strpos($vsText, 'Dibatalkan') === false
    && strpos($vsText, 'PaketKedaluwarsa') === false
    && strpos($vsText, 'PaketPendingBasi') === false);
check('voucher saya: beli lagi satu tombol paket terbaru tanpa kode',
    in_array('🔁 Beli Lagi — PaketLunas', $vsKbTexts, true)
    && count(array_filter($vsKbTexts, function ($t) {
        return strpos($t, 'Beli Lagi') !== false;
    })) === 1
    && strpos(implode('|', $vsKbTexts), 'Beli Lagi — PaketLunas •') === false);
check('voucher saya: putuskan koneksi hanya yang terhubung, label paket+kode',
    in_array('🔌 Putuskan Koneksi — PaketTerhubung • kode333aktif', $vsKbTexts, true)
    && !in_array('🔌 Putuskan Koneksi — PaketLunas • kode333', $vsKbTexts, true));
check('voucher saya: voucher lama tidak terhubung tanpa tombol',
    count($vsKbTexts) === 4
    && in_array('🧾 Cek Status', $vsKbTexts, true)
    && in_array('❌ Batal', $vsKbTexts, true)
    && strpos(implode('|', $vsKbTexts), 'PaketLama') === false);
// Tidak ada voucher terhubung -> tombol Putuskan Koneksi tidak tampil,
// Beli Lagi tetap satu untuk paket lunas terbaru.
$GLOBALS['mikhpay_tg_active_users_override'] = function ($orders) {
    return [];
};
mikhpay_tg_handle_update(['update_id' => 1053, 'message' => [
    'chat' => ['id' => 333, 'type' => 'private'], 'from' => ['id' => 333], 'text' => '/voucher',
]]);
$vsKbTexts2 = [];
foreach ($apiCalls[count($apiCalls) - 1][1]['reply_markup']['inline_keyboard'] ?? [] as $row) {
    foreach ($row as $btn) $vsKbTexts2[] = $btn['text'];
}
check('voucher saya: tidak ada terhubung = tanpa tombol putuskan koneksi',
    $vsKbTexts2 === ['🔁 Beli Lagi — PaketLunas', '🧾 Cek Status', '❌ Batal']
    && strpos(lastText($apiCalls), 'Putuskan Koneksi</b> pada voucher') === false);
$GLOBALS['mikhpay_tg_active_users_override'] = function ($orders) {
    return ['kode1234' => 1];
};
// Chat yang isinya hanya pesanan dibatalkan -> pesan kosong yang ramah.
$mkOrder('MK-TEST-VS-HANYA-BATAL', 334, 'cancelled', 'PaketBatalSaja', 30);
mikhpay_tg_handle_update(['update_id' => 1052, 'message' => [
    'chat' => ['id' => 334, 'type' => 'private'], 'from' => ['id' => 334], 'text' => '/voucher',
]]);
check('voucher saya: hanya dibatalkan = pesan kosong ramah',
    strpos(lastText($apiCalls), 'Belum ada voucher lunas') !== false
    && strpos(lastText($apiCalls), 'PaketBatalSaja') === false
    && strpos(lastText($apiCalls), '/start') !== false);

// Hubungi Admin: nomor dari pengaturan portal_support_wa instalasi,
// tombol hanya tampil bila nomor valid terisi.
check('hubungi admin: belum diatur = tidak ada tautan',
    mikhpay_tg_admin_contact_url() === '');
$kbTexts = [];
foreach (mikhpay_tg_shortcut_keyboard()['keyboard'] as $row) {
    foreach ($row as $btn) $kbTexts[] = $btn['text'];
}
check('hubungi admin: tombol shortcut tidak tampil sebelum diatur',
    !in_array('🆘 Hubungi Admin', $kbTexts, true));
$GLOBALS['mikhpay_tg_settings_override']['portal_support_wa'] = '+62 812-3456-7890';
check('hubungi admin: tautan wa.me dari pengaturan',
    mikhpay_tg_admin_contact_url() === 'https://wa.me/6281234567890');
$kbTexts = [];
foreach (mikhpay_tg_shortcut_keyboard()['keyboard'] as $row) {
    foreach ($row as $btn) $kbTexts[] = $btn['text'];
}
check('hubungi admin: tombol shortcut tampil setelah diatur',
    in_array('🆘 Hubungi Admin', $kbTexts, true));
mikhpay_tg_handle_update(['update_id' => 106, 'message' => [
    'chat' => ['id' => 111, 'type' => 'private'], 'from' => ['id' => 111],
    'text' => '🆘 Hubungi Admin',
]]);
$adminCall = $apiCalls[count($apiCalls) - 1];
check('hubungi admin: tombol inline WhatsApp admin',
    ($adminCall[1]['reply_markup']['inline_keyboard'][0][0]['url'] ?? '') === 'https://wa.me/6281234567890');
$GLOBALS['mikhpay_tg_settings_override']['portal_support_wa'] = '123';
check('hubungi admin: nomor tidak valid disembunyikan',
    mikhpay_tg_admin_contact_url() === '');
mikhpay_tg_handle_update(['update_id' => 107, 'message' => [
    'chat' => ['id' => 111, 'type' => 'private'], 'from' => ['id' => 111], 'text' => '/admin',
]]);
check('hubungi admin: belum diatur dijawab wajar',
    strpos(lastText($apiCalls), 'belum diatur') !== false);
$GLOBALS['mikhpay_tg_settings_override']['portal_support_wa'] = '';

// Beli Lagi di Voucher Saya: tombol per voucher, pesanan paket sama.
mikhpay_tg_handle_update(['update_id' => 108, 'message' => [
    'chat' => ['id' => 111, 'type' => 'private'], 'from' => ['id' => 111], 'text' => '/voucher',
]]);
$listKb = $apiCalls[count($apiCalls) - 1][1]['reply_markup']['inline_keyboard'] ?? [];
$rebuyData = '';
foreach ($listKb as $row) {
    foreach ($row as $btn) {
        if (strpos($btn['callback_data'] ?? '', 'rebuy:') === 0) $rebuyData = $btn['callback_data'];
    }
}
check('beli lagi: tombol di voucher saya', $rebuyData !== '');
$ordersBefore = $ordersCreated;
mikhpay_tg_handle_update(['update_id' => 109, 'callback_query' => [
    'id' => 'cb109', 'from' => ['id' => 222], 'data' => $rebuyData,
    'message' => ['chat' => ['id' => 222, 'type' => 'private']],
]]);
check('beli lagi: voucher orang lain ditolak',
    $ordersCreated === $ordersBefore
    && strpos(lastText($apiCalls), 'tidak ditemukan di riwayat chat ini') !== false);
mikhpay_tg_handle_update(['update_id' => 110, 'callback_query' => [
    'id' => 'cb110', 'from' => ['id' => 111], 'data' => $rebuyData,
    'message' => ['chat' => ['id' => 111, 'type' => 'private']],
]]);
check('beli lagi: pesanan paket sama + QRIS terkirim',
    $ordersCreated === $ordersBefore + 1
    && $apiCalls[count($apiCalls) - 1][0] === 'sendPhoto'
    && strpos($apiCalls[count($apiCalls) - 1][1]['caption'] ?? '', '1-Hari') !== false);
mikhpay_tg_handle_cancel(111); // bersihkan pending hasil beli lagi

// Pengingat voucher mau habis: ambang per durasi, sekali per voucher.
check('validity ke detik', mikhpay_tg_validity_seconds('2h') === 7200
    && mikhpay_tg_validity_seconds('7d') === 604800
    && mikhpay_tg_validity_seconds('1w') === 604800
    && mikhpay_tg_validity_seconds('1d12h') === 129600
    && mikhpay_tg_validity_seconds('2 Jam') === 7200
    && mikhpay_tg_validity_seconds('') === 0);
check('ambang pengingat per durasi',
    mikhpay_tg_expiry_reminder_threshold(2 * 3600) === 1800
    && mikhpay_tg_expiry_reminder_threshold(86400) === 3 * 3600
    && mikhpay_tg_expiry_reminder_threshold(7 * 86400) === 86400
    && mikhpay_tg_expiry_reminder_threshold(30 * 86400) === 3 * 86400);
$now = time();
$mkVoucher = function ($orderId, $chatId, $validity, $paidAgo) use ($base, $now) {
    $t = [
        'status' => 'settlement', 'order_id' => $orderId, 'session' => 'sesi',
        'profile' => '1-Hari', 'price' => 5045, 'validity' => $validity,
        'created_at' => $now - $paidAgo, 'paid_at' => $now - $paidAgo,
        'username' => 'kode' . $chatId, 'password' => 'kode' . $chatId,
        'channel' => 'telegram', 'telegram_chat_id' => (string)$chatId,
        'telegram_user_id' => (string)$chatId,
        'telegram_delivered_at' => $now - $paidAgo,
    ];
    writeTransactionFile($base . '/voucher/trans-' . $orderId . '.php', $t);
    return $t;
};
// 777: habis 2 jam lagi (ambang 3 jam) -> diingatkan.
// 888: habis 23 jam lagi -> belum. 999: sudah habis -> tidak dikirim.
// 666: belum pernah login (expiry 0) -> tidak diingatkan.
$mkVoucher('MK-TEST-EXP-777', 777, '1d', 21 * 3600);
$mkVoucher('MK-TEST-EXP-888', 888, '1d', 3600);
$mkVoucher('MK-TEST-EXP-999', 999, '1d', 25 * 3600);
$mkVoucher('MK-TEST-EXP-666', 666, '1d', 21 * 3600);
$expiryMap = [
    'MK-TEST-EXP-777' => $now + 2 * 3600,
    'MK-TEST-EXP-888' => $now + 23 * 3600,
    'MK-TEST-EXP-999' => $now - 3600,
    'MK-TEST-EXP-666' => 0,
];
$GLOBALS['mikhpay_tg_voucher_expiry_override'] = function ($trans) use ($expiryMap) {
    return $expiryMap[$trans['order_id'] ?? ''] ?? 0;
};
$callsBefore = count($apiCalls);
check('pengingat: hanya yang mau habis terkirim',
    mikhpay_tg_send_expiry_reminders($now) === 1);
$reminderCall = $apiCalls[count($apiCalls) - 1];
check('pengingat: isi + tombol beli lagi',
    count($apiCalls) === $callsBefore + 1
    && (string)$reminderCall[1]['chat_id'] === '777'
    && strpos($reminderCall[1]['text'], 'mau habis') !== false
    && strpos($reminderCall[1]['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '', 'rebuy:') === 0);
check('pengingat: sekali saja per voucher',
    mikhpay_tg_send_expiry_reminders($now) === 0);
$expiredTrans = readTransactionFile($base . '/voucher/trans-MK-TEST-EXP-999.php');
$notStartedTrans = readTransactionFile($base . '/voucher/trans-MK-TEST-EXP-666.php');
check('pengingat: sudah habis ditandai, belum login tidak ditandai',
    !empty($expiredTrans['telegram_expiry_reminded_at'])
    && empty($notStartedTrans['telegram_expiry_reminded_at']));


// --- Admin: buat voucher tanpa bayar ---
$GLOBALS['mikhpay_tg_settings_override'] = [
    'telegram_admin_ids' => '555, 666',
    'telegram_chat_id' => '777',
];
check('admin terdeteksi dari daftar + chat id notifikasi',
    mikhpay_tg_is_admin(555) && mikhpay_tg_is_admin('777') && !mikhpay_tg_is_admin(111));
$adminCreated = 0;
$GLOBALS['mikhpay_tg_admin_create_override'] = function ($chatId, $userId, $prof) use (&$adminCreated) {
    $adminCreated++;
    return [[
        'status' => 'settlement', 'order_id' => 'MK-ADMIN-TEST', 'profile' => $prof['name'],
        'username' => 'adm42', 'password' => 'adm42',
    ], ''];
};
// Non-admin ditolak di perintah dan callback
mikhpay_tg_handle_update(['update_id' => 900, 'message' => [
    'chat' => ['id' => 111, 'type' => 'private'], 'from' => ['id' => 111], 'text' => '/buatvoucher',
]]);
check('non-admin /buatvoucher ditolak', strpos(lastText($apiCalls), 'khusus admin') !== false);
$admHash = substr(sha1('1-Hari'), 0, 16);
mikhpay_tg_handle_update(['update_id' => 901, 'callback_query' => [
    'id' => 'cbadm1', 'from' => ['id' => 111], 'data' => 'admok:' . $admHash,
    'message' => ['chat' => ['id' => 111, 'type' => 'private']],
]]);
check('non-admin callback admok ditolak, voucher tidak dibuat',
    $adminCreated === 0 && strpos(lastText($apiCalls), 'khusus admin') !== false);
// Admin: menu paket -> konfirmasi -> voucher
mikhpay_tg_handle_update(['update_id' => 902, 'message' => [
    'chat' => ['id' => 555, 'type' => 'private'], 'from' => ['id' => 555], 'text' => '/buatvoucher',
]]);
$admKb = $apiCalls[count($apiCalls) - 1][1]['reply_markup']['inline_keyboard'] ?? [];
check('admin: menu paket tanpa bayar', count($admKb) === 2
    && strpos($admKb[0][0]['callback_data'], 'admbuy:') === 0
    && strpos(lastText($apiCalls), 'Menu Admin') !== false);
mikhpay_tg_handle_update(['update_id' => 903, 'callback_query' => [
    'id' => 'cbadm2', 'from' => ['id' => 555], 'data' => 'admbuy:' . $admHash,
    'message' => ['chat' => ['id' => 555, 'type' => 'private']],
]]);
check('admin: konfirmasi sebelum buat', strpos(lastText($apiCalls), 'tanpa bayar?') !== false
    && $adminCreated === 0);
mikhpay_tg_handle_update(['update_id' => 904, 'callback_query' => [
    'id' => 'cbadm3', 'from' => ['id' => 555], 'data' => 'admok:' . $admHash,
    'message' => ['chat' => ['id' => 555, 'type' => 'private']],
]]);
check('admin: voucher dibuat + kode terkirim', $adminCreated === 1
    && strpos(lastText($apiCalls), 'adm42') !== false);
// /admin untuk admin = menu admin, bukan Hubungi Admin
mikhpay_tg_handle_update(['update_id' => 905, 'message' => [
    'chat' => ['id' => 555, 'type' => 'private'], 'from' => ['id' => 555], 'text' => '/admin',
]]);
check('/admin admin: menu admin', strpos(lastText($apiCalls), 'Menu Admin') !== false);

// --- Admin: putuskan koneksi voucher siapa saja (/putuskan <kode>) ---
$logFile = dirname(__DIR__) . '/logs/error.log.php';
clearstatcache(true, $logFile);
$logOffset = file_exists($logFile) ? filesize($logFile) : 0;
$adminDcCalls = [];
$GLOBALS['mikhpay_tg_disconnect_override'] = function ($trans) use (&$adminDcCalls) {
    $adminDcCalls[] = $trans['username'] ?? '';
    return [true, ($trans['username'] ?? '') === 'milik999' ? 2 : 0, ''];
};
$GLOBALS['mikhpay_tg_active_users_override'] = function ($orders) {
    return ['milik999' => 2];
};
check('validasi kode voucher admin',
    mikhpay_tg_valid_voucher_code('abc12')
    && !mikhpay_tg_valid_voucher_code('')
    && !mikhpay_tg_valid_voucher_code('kode jahat')
    && !mikhpay_tg_valid_voucher_code('a/b')
    && !mikhpay_tg_valid_voucher_code(str_repeat('a', 49)));
// Non-admin ditolak di perintah maupun tombol konfirmasi (cek ulang).
mikhpay_tg_handle_update(['update_id' => 910, 'message' => [
    'chat' => ['id' => 111, 'type' => 'private'], 'from' => ['id' => 111],
    'text' => '/putuskan milik999',
]]);
check('non-admin /putuskan ditolak', strpos(lastText($apiCalls), 'khusus admin') !== false
    && $adminDcCalls === []);
mikhpay_tg_handle_update(['update_id' => 911, 'callback_query' => [
    'id' => 'cbadmdc1', 'from' => ['id' => 111], 'data' => 'admdcok:milik999',
    'message' => ['chat' => ['id' => 111, 'type' => 'private']],
]]);
check('non-admin callback admdcok ditolak, router tidak disentuh',
    $adminDcCalls === [] && strpos(lastText($apiCalls), 'khusus admin') !== false);
// Admin tanpa kode: daftar voucher online + tombol per voucher.
$GLOBALS['mikhpay_tg_online_vouchers_override'] = function () {
    return [
        ['user' => 'milik999', 'sessions' => 2, 'uptime' => '1h2m', 'address' => '10.0.0.2'],
        ['user' => 'online42', 'sessions' => 1, 'uptime' => '5m', 'address' => '10.0.0.3'],
    ];
};
mikhpay_tg_handle_update(['update_id' => 912, 'message' => [
    'chat' => ['id' => 555, 'type' => 'private'], 'from' => ['id' => 555], 'text' => '/putuskan',
]]);
$admOnline = $apiCalls[count($apiCalls) - 1];
check('admin /putuskan tanpa kode: daftar online + tombol per voucher',
    $adminDcCalls === []
    && strpos($admOnline[1]['text'] ?? '', '2 voucher, 3 sesi aktif') !== false
    && strpos($admOnline[1]['text'] ?? '', 'milik999') !== false
    && ($admOnline[1]['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '') === 'admdc:milik999'
    && ($admOnline[1]['reply_markup']['inline_keyboard'][1][0]['callback_data'] ?? '') === 'admdc:online42');
// Non-admin tanpa kode: ditolak, daftar online tidak bocor.
mikhpay_tg_handle_update(['update_id' => 9121, 'message' => [
    'chat' => ['id' => 111, 'type' => 'private'], 'from' => ['id' => 111], 'text' => '/putuskan',
]]);
check('non-admin /putuskan tanpa kode ditolak tanpa daftar online',
    strpos(lastText($apiCalls), 'khusus admin') !== false
    && strpos(lastText($apiCalls), 'milik999') === false && $adminDcCalls === []);
// Tombol voucher online -> konfirmasi yang sama, belum eksekusi.
mikhpay_tg_handle_update(['update_id' => 9122, 'callback_query' => [
    'id' => 'cbadmdc0', 'from' => ['id' => 555], 'data' => 'admdc:online42',
    'message' => ['chat' => ['id' => 555, 'type' => 'private']],
]]);
check('tombol online: lanjut konfirmasi putuskan',
    $adminDcCalls === []
    && strpos(lastText($apiCalls), 'online42') !== false
    && ($apiCalls[count($apiCalls) - 1][1]['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '') === 'admdcok:online42');
// Tidak ada online / router offline: pesan jujur, tanpa tombol.
$GLOBALS['mikhpay_tg_online_vouchers_override'] = function () { return []; };
mikhpay_tg_handle_update(['update_id' => 9123, 'message' => [
    'chat' => ['id' => 555, 'type' => 'private'], 'from' => ['id' => 555], 'text' => '/putuskan',
]]);
check('admin /putuskan: tidak ada online',
    strpos(lastText($apiCalls), 'Tidak ada voucher yang sedang terhubung') !== false);
$GLOBALS['mikhpay_tg_online_vouchers_override'] = function () { return null; };
mikhpay_tg_handle_update(['update_id' => 9124, 'message' => [
    'chat' => ['id' => 555, 'type' => 'private'], 'from' => ['id' => 555], 'text' => '/putuskan',
]]);
check('admin /putuskan: router offline jujur',
    strpos(lastText($apiCalls), 'tidak bisa dicek') !== false && $adminDcCalls === []);
unset($GLOBALS['mikhpay_tg_online_vouchers_override']);
mikhpay_tg_handle_update(['update_id' => 913, 'message' => [
    'chat' => ['id' => 555, 'type' => 'private'], 'from' => ['id' => 555],
    'text' => '/putuskan kode jahat!',
]]);
check('admin /putuskan kode tidak valid ditolak',
    strpos(lastText($apiCalls), 'tidak valid') !== false && $adminDcCalls === []);
// Admin + kode voucher orang lain: konfirmasi + status terhubung dulu.
mikhpay_tg_handle_update(['update_id' => 914, 'message' => [
    'chat' => ['id' => 555, 'type' => 'private'], 'from' => ['id' => 555],
    'text' => '/putuskan milik999',
]]);
$admDcAsk = $apiCalls[count($apiCalls) - 1];
check('admin /putuskan: konfirmasi + status terhubung, belum eksekusi',
    $adminDcCalls === []
    && strpos($admDcAsk[1]['text'] ?? '', 'milik999') !== false
    && strpos($admDcAsk[1]['text'] ?? '', 'Terhubung (2 sesi aktif)') !== false
    && ($admDcAsk[1]['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '') === 'admdcok:milik999'
    && ($admDcAsk[1]['reply_markup']['inline_keyboard'][0][1]['callback_data'] ?? '') === 'admdc:batal');
// Batal: tidak ada yang diubah.
mikhpay_tg_handle_update(['update_id' => 915, 'callback_query' => [
    'id' => 'cbadmdc2', 'from' => ['id' => 555], 'data' => 'admdc:batal',
    'message' => ['chat' => ['id' => 555, 'type' => 'private']],
]]);
check('admin /putuskan batal: koneksi tidak diubah',
    $adminDcCalls === [] && strpos(lastText($apiCalls), 'Dibatalkan') !== false);
// Konfirmasi admin: sesi voucher orang lain diputuskan.
mikhpay_tg_handle_update(['update_id' => 916, 'callback_query' => [
    'id' => 'cbadmdc3', 'from' => ['id' => 555], 'data' => 'admdcok:milik999',
    'message' => ['chat' => ['id' => 555, 'type' => 'private']],
]]);
check('admin konfirmasi: voucher siapa saja diputuskan (2 sesi)',
    $adminDcCalls === ['milik999']
    && strpos(lastText($apiCalls), 'diputuskan (2 sesi)') !== false);
// Cooldown: konfirmasi ulang langsung ditolak tanpa menyentuh router.
mikhpay_tg_handle_update(['update_id' => 917, 'callback_query' => [
    'id' => 'cbadmdc4', 'from' => ['id' => 555], 'data' => 'admdcok:milik999',
    'message' => ['chat' => ['id' => 555, 'type' => 'private']],
]]);
check('admin /putuskan: cooldown anti-spam',
    $adminDcCalls === ['milik999'] && strpos(lastText($apiCalls), 'Tunggu') !== false);
// Bentuk /putuskan@namabot + voucher tidak terhubung: 0 sesi, pesan jujur.
$GLOBALS['mikhpay_tg_active_users_override'] = function ($orders) {
    return [];
};
mikhpay_tg_handle_update(['update_id' => 918, 'message' => [
    'chat' => ['id' => 555, 'type' => 'private'], 'from' => ['id' => 555],
    'text' => '/putuskan@bot_uji kodeLain1',
]]);
check('admin /putuskan@bot: status tidak terhubung tampil',
    strpos(lastText($apiCalls), 'Tidak sedang terhubung') !== false
    && ($apiCalls[count($apiCalls) - 1][1]['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '') === 'admdcok:kodeLain1');
mikhpay_tg_handle_update(['update_id' => 919, 'callback_query' => [
    'id' => 'cbadmdc5', 'from' => ['id' => 555], 'data' => 'admdcok:kodeLain1',
    'message' => ['chat' => ['id' => 555, 'type' => 'private']],
]]);
check('admin konfirmasi 0 sesi: pesan tidak ada sesi aktif',
    $adminDcCalls === ['milik999', 'kodeLain1']
    && strpos(lastText($apiCalls), 'Tidak ada sesi aktif') !== false);
// Menu admin + bantuan admin menyebut /putuskan; bantuan pelanggan tidak.
mikhpay_tg_handle_update(['update_id' => 920, 'message' => [
    'chat' => ['id' => 555, 'type' => 'private'], 'from' => ['id' => 555], 'text' => '/admin',
]]);
check('menu admin menyebut /putuskan', strpos(lastText($apiCalls), '/putuskan') !== false);
mikhpay_tg_handle_update(['update_id' => 921, 'message' => [
    'chat' => ['id' => 555, 'type' => 'private'], 'from' => ['id' => 555], 'text' => '/bantuan',
]]);
check('bantuan admin menyebut /putuskan', strpos(lastText($apiCalls), '/putuskan') !== false);
mikhpay_tg_handle_update(['update_id' => 922, 'message' => [
    'chat' => ['id' => 111, 'type' => 'private'], 'from' => ['id' => 111], 'text' => '/bantuan',
]]);
check('bantuan non-admin tanpa /putuskan', strpos(lastText($apiCalls), '/putuskan') === false);
// Audit: penolakan + sukses tercatat, kode tersamar (bukan kode penuh).
clearstatcache(true, $logFile);
$newLog = file_exists($logFile) ? (string)substr((string)file_get_contents($logFile), $logOffset) : '';
check('audit admin putuskan: denied + sukses kode tersamar',
    strpos($newLog, 'TELEGRAM_BOT_ADMIN_DENIED') !== false
    && strpos($newLog, 'TELEGRAM_BOT_ADMIN_DISCONNECT') !== false
    && strpos($newLog, 'mi***') !== false
    && strpos($newLog, 'milik999') === false);
unset($GLOBALS['mikhpay_tg_settings_override'], $GLOBALS['mikhpay_tg_admin_create_override']);

// --- Audit Telegram 1-10 ---
$GLOBALS['mikhpay_tg_settings_override'] = ['portal_support_wa' => '6281234567890'];
$kbTextsOf = function ($call) {
    $texts = [];
    foreach ($call[1]['reply_markup']['inline_keyboard'] ?? [] as $row) {
        foreach ($row as $btn) $texts[] = $btn['text'];
    }
    return $texts;
};
$kbDataOf = function ($call) {
    $data = [];
    foreach ($call[1]['reply_markup']['inline_keyboard'] ?? [] as $row) {
        foreach ($row as $btn) $data[] = $btn['callback_data'] ?? ($btn['url'] ?? '');
    }
    return $data;
};
$msg = function ($id, $chat, $text) {
    mikhpay_tg_handle_update(['update_id' => $id, 'message' => [
        'chat' => ['id' => $chat, 'type' => 'private'], 'from' => ['id' => $chat], 'text' => $text,
    ]]);
};
$cb = function ($id, $chat, $data) {
    mikhpay_tg_handle_update(['update_id' => $id, 'callback_query' => [
        'id' => 'cb' . $id, 'from' => ['id' => $chat], 'data' => $data,
        'message' => ['chat' => ['id' => $chat, 'type' => 'private']],
    ]]);
};

// 1. Ambigu: pelanggan Telegram dikabari sekali, kanal lain tidak.
$callsBefore = count($apiCalls);
$ambCandidates = [
    ['order_id' => 'MK-AMB-1', 'telegram_chat_id' => '7001'],
    ['order_id' => 'MK-AMB-2', 'telegram_chat_id' => '7001'],
    ['order_id' => 'MK-AMB-3', 'whatsapp_number' => '6281200000000'],
    ['order_id' => 'MK-AMB-4', 'channel' => 'webchat'],
];
check('audit1 ambigu Telegram terkirim sekali per chat',
    mikhpay_tg_notify_ambiguous_held($ambCandidates, 'held-uji-1') === 1
    && count($apiCalls) === $callsBefore + 1
    && strpos(lastText($apiCalls), 'dicek admin') !== false
    && in_array('🆘 Hubungi Admin', $kbTextsOf($apiCalls[count($apiCalls) - 1]), true));
check('audit1 ambigu replay tidak dobel',
    mikhpay_tg_notify_ambiguous_held($ambCandidates, 'held-uji-1') === 0
    && count($apiCalls) === $callsBefore + 1);

// 2. QRIS: Cek Status/Batal + jam batas bayar.
$payTrans = [
    'order_id' => 'MK-AUDIT-QRIS', 'profile' => '1-Hari', 'price' => 5045,
    'created_at' => time(), 'qris_string' => '', 'telegram_claim_token' => 'token-uji',
];
mikhpay_tg_send_payment(7002, $payTrans);
$payCall = $apiCalls[count($apiCalls) - 1];
check('audit2 QRIS tombol Cek Status/Batal + jam batas bayar',
    in_array('🧾 Cek Status', $kbTextsOf($payCall), true)
    && in_array('❌ Batal', $kbTextsOf($payCall), true)
    && in_array('📷 Tampilkan QRIS', $kbTextsOf($payCall), true)
    && strpos($payCall[1]['text'] ?? '', 'Batas bayar sampai pukul ' . date('H.i', $payTrans['created_at'] + MIKHPAY_ORDER_TTL)) !== false);

// 3. Chat acak daftar perintah + kata polos.
$msg(2001, 7003, 'halo bos');
check('audit3 chat acak daftar perintah + 4 tombol',
    strpos(lastText($apiCalls), 'Perintah bot voucher') !== false
    && strpos(lastText($apiCalls), 'kirim ulang') !== false
    && $kbTextsOf($apiCalls[count($apiCalls) - 1])
        === ['📦 Paket', '🎫 Voucher Saya', '🧾 Cek Status', '❓ Bantuan']);
$msg(2002, 7003, 'menu');
check('audit3 kata polos menu membuka paket',
    strpos(lastText($apiCalls), 'Beli voucher wifi') !== false);
$msg(2003, 7003, 'bantuan');
check('audit3 kata polos bantuan', strpos(lastText($apiCalls), 'Perintah bot voucher') !== false);
$msg(2004, 7003, 'hubungi admin');
check('audit3 kata polos hubungi admin',
    in_array('💬 Chat Admin via WhatsApp', $kbTextsOf($apiCalls[count($apiCalls) - 1]), true));

// 4+5. Voucher Saya mengikuti isi; dibayar-dibuat bertombol.
$mkOrder('MK-AUDIT-PENDING', 7004, 'pending', 'PaketPending', 60);
$msg(2010, 7004, 'voucher saya');
check('audit4 voucher saya pending Cek Status/Batal',
    $kbTextsOf($apiCalls[count($apiCalls) - 1]) === ['🧾 Cek Status', '❌ Batal']);
$mkOrder('MK-AUDIT-PROC', 7005, 'processing', 'PaketProses', 60);
$msg(2011, 7005, '/voucher');
check('audit4 voucher saya dibayar-dibuat Cek Status',
    $kbTextsOf($apiCalls[count($apiCalls) - 1]) === ['🧾 Cek Status']);
$msg(2012, 7005, 'status');
check('audit5 status dibayar-dibuat Cek Status/Hubungi Admin',
    strpos(lastText($apiCalls), 'voucher sedang dibuat') !== false
    && $kbTextsOf($apiCalls[count($apiCalls) - 1]) === ['🧾 Cek Status', '🆘 Hubungi Admin']);
mikhpay_tg_notify_paid_pending(['telegram_chat_id' => '7005', 'order_id' => 'MK-AUDIT-PROC']);
check('audit5 notif dibayar-dibuat bertombol',
    $kbTextsOf($apiCalls[count($apiCalls) - 1]) === ['🧾 Cek Status', '🆘 Hubungi Admin']);

// 6+10. Voucher terkirim opt-in + Beli Lagi/Voucher Saya; YA/STOP.
$voucherTrans = [
    'status' => 'settlement', 'order_id' => 'MK-AUDIT-VOUCHER', 'profile' => '1-Hari',
    'username' => 'audit42', 'password' => 'audit42', 'validity' => '1d',
    'created_at' => time() - 21 * 3600, 'paid_at' => time() - 21 * 3600,
    'channel' => 'telegram', 'telegram_chat_id' => '7006', 'telegram_user_id' => '7006',
];
writeTransactionFile($base . '/voucher/trans-MK-AUDIT-VOUCHER.php', $voucherTrans);
check('audit6 voucher terkirim Ingatkan Saya/Beli Lagi/Voucher Saya',
    mikhpay_tg_deliver_voucher($voucherTrans)
    && $kbTextsOf($apiCalls[count($apiCalls) - 1])
        === ['🔔 Ingatkan Saya', '🔁 Beli Lagi', '🎫 Voucher Saya']
    && !empty($voucherTrans['telegram_reminder_offered_at']));
$GLOBALS['mikhpay_tg_voucher_expiry_override'] = function ($trans) {
    return ($trans['order_id'] ?? '') === 'MK-AUDIT-VOUCHER' ? time() + 3600 : 0;
};
check('audit6 belum opt-in tidak diingatkan',
    mikhpay_tg_send_expiry_reminders(time()) === 0);
$msg(2020, 7006, 'YA');
check('audit6 YA mengaktifkan + tombol STOP',
    mikhpay_tg_reminder_optin_state(7006) === 'in'
    && in_array('🔕 STOP', $kbTextsOf($apiCalls[count($apiCalls) - 1]), true));
check('audit6 opt-in diingatkan + tombol STOP',
    mikhpay_tg_send_expiry_reminders(time()) === 1
    && in_array('🔕 STOP', $kbTextsOf($apiCalls[count($apiCalls) - 1]), true));
$msg(2021, 7006, 'STOP');
check('audit6 STOP mematikan + Ingatkan Lagi',
    mikhpay_tg_reminder_optin_state(7006) === 'out'
    && in_array('🔔 Ingatkan Lagi', $kbTextsOf($apiCalls[count($apiCalls) - 1]), true));
$msg(2022, 7007, 'YA');
check('audit6 YA belum membeli ditolak sopan',
    mikhpay_tg_reminder_optin_state(7007) === ''
    && strpos(lastText($apiCalls), 'sudah membeli') !== false);

// 7. Callback tak dikenal + balasan generik.
$cb(2030, 7008, 'tombol:lama');
check('audit7 callback tak dikenal dibalas Paket/Hubungi Admin',
    strpos(lastText($apiCalls), 'sudah tidak berlaku') !== false
    && $kbTextsOf($apiCalls[count($apiCalls) - 1]) === ['📦 Paket', '🆘 Hubungi Admin']);
mikhpay_tg_send_generic_error(7008);
check('audit7 error generik Hubungi Admin/Paket',
    $kbTextsOf($apiCalls[count($apiCalls) - 1]) === ['🆘 Hubungi Admin', '📦 Paket']);

// 8. Batas laju sekali per jendela; jeda kirim ulang 60 detik.
$rateState = [];
check('audit8 batas laju dibalas sekali per jendela',
    mikhpay_tg_rate_limit_should_notify($rateState, 7009, 1000) === true
    && mikhpay_tg_rate_limit_should_notify($rateState, 7009, 1100) === false
    && mikhpay_tg_rate_limit_should_notify($rateState, 7009, 1700) === true);
$msg(2040, 7006, 'kirim ulang');
check('audit8 kirim ulang pertama terkirim',
    strpos(lastText($apiCalls), 'audit42') !== false);
$msg(2041, 7006, 'kirim ulang');
check('audit8 kirim ulang kedua kena jeda 60 detik',
    strpos(lastText($apiCalls), 'Tunggu ±') !== false
    && in_array('🔁 Kirim Ulang', $kbTextsOf($apiCalls[count($apiCalls) - 1]), true));

// 9. Menu kosong + error buat pesanan.
$profilesBackup = $GLOBALS['mikhpay_tg_profiles_override'];
$GLOBALS['mikhpay_tg_profiles_override'] = [];
$msg(2050, 7010, '/start');
check('audit9 menu kosong Hubungi Admin/Bantuan',
    $kbTextsOf($apiCalls[count($apiCalls) - 1]) === ['🆘 Hubungi Admin', '❓ Bantuan']);
$GLOBALS['mikhpay_tg_profiles_override'] = $profilesBackup;
$createBackup = $GLOBALS['mikhpay_tg_create_order_override'];
$GLOBALS['mikhpay_tg_create_order_override'] = function () {
    return [null, 'Router sedang offline. Coba lagi nanti.'];
};
$cb(2051, 7011, 'buy:' . substr(sha1('1-Hari'), 0, 16));
check('audit9 error buat pesanan Paket/Hubungi Admin',
    strpos(lastText($apiCalls), 'Router sedang offline') !== false
    && $kbTextsOf($apiCalls[count($apiCalls) - 1]) === ['📦 Paket', '🆘 Hubungi Admin']);
$GLOBALS['mikhpay_tg_create_order_override'] = $createBackup;

// 10. Status kedaluwarsa bahasa Indonesia; Batal admin ke menu admin.
$mkOrder('MK-AUDIT-EXPIRED', 7012, 'expired', 'PaketHabis', 3600);
$msg(2060, 7012, '/status');
check('audit10 status kedaluwarsa bahasa Indonesia',
    strpos(lastText($apiCalls), 'Kedaluwarsa') !== false
    && strpos(lastText($apiCalls), 'expired') === false);
$GLOBALS['mikhpay_tg_settings_override']['telegram_admin_ids'] = '7013';
mikhpay_tg_handle_admin_ask(7013, 7013, substr(sha1('1-Hari'), 0, 16));
check('audit10 Batal konfirmasi admin kembali menu admin',
    in_array('tg:admmenu', $kbDataOf($apiCalls[count($apiCalls) - 1]), true));
unset($GLOBALS['mikhpay_tg_settings_override'], $GLOBALS['mikhpay_tg_voucher_expiry_override']);

foreach (glob($base . '/voucher/*') ?: [] as $f) unlink($f);
foreach (glob($base . '/data/*') ?: [] as $f) unlink($f);
@rmdir($base . '/voucher'); @rmdir($base . '/data'); @rmdir($base);

echo $fail === 0 ? "\nSEMUA LULUS\n" : "\n$fail GAGAL\n";
exit($fail === 0 ? 0 : 1);
