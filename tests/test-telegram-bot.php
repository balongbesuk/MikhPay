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
        'session_id' => 'telegram:' . $chatId, 'qris_string' => 'QRIS',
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
check('nominal unik tampil', strpos(lastText($sent), 'Rp 5.045') !== false);
$payKb = $sent[count($sent) - 1][1]['reply_markup']['inline_keyboard'] ?? [];
check('tombol QRIS ke portal+token klaim',
    isset($payKb[0][0]['url']) && strpos($payKb[0][0]['url'], 'https://contoh.com/frontpage.php?claim_order=MK-TEST-1&claim_token=') === 0);

// Ketuk lagi -> pesanan pending yang sama (anti-dobel)
mikhpay_tg_handle_update(['update_id' => 4, 'callback_query' => [
    'id' => 'cb2', 'from' => ['id' => 111], 'data' => $buyData,
    'message' => ['chat' => ['id' => 111, 'type' => 'private']],
]]);
check('anti-dobel: tetap 1 pesanan', $ordersCreated === 1);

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

foreach (glob($base . '/voucher/*') ?: [] as $f) unlink($f);
foreach (glob($base . '/data/*') ?: [] as $f) unlink($f);
@rmdir($base . '/voucher'); @rmdir($base . '/data'); @rmdir($base);

echo $fail === 0 ? "\nSEMUA LULUS\n" : "\n$fail GAGAL\n";
exit($fail === 0 ? 0 : 1);
