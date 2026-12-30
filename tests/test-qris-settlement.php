<?php
/**
 * Uji lokal settlement QRIS (include/qris_core.php) tanpa router/jaringan.
 * Jalankan: php tests/test-qris-settlement.php
 *
 * Sesi router sengaja tidak ada, jadi voucher tidak terbuat dan status
 * akhir paid_pending_generate — yang diuji adalah pemilihan pesanan,
 * penahanan pembayaran ambigu, dedup, dan TTL, bukan pembuatan voucher.
 */
error_reporting(E_ALL);
ini_set('display_errors', 1);

$base = sys_get_temp_dir() . '/mikhpay-settlement-test-' . getmypid();
mkdir($base . '/voucher', 0755, true);
mkdir($base . '/data', 0755, true);
$GLOBALS['mikhpay_qris_base_dir'] = $base;
$GLOBALS['data'] = [];
define('MIKHPAY_ORDER_TTL', 900);

$logs = [];
function writeAppLog($type, $message) { global $logs; $logs[] = $type; }
function sendTelegramNotification($message) { return true; }
function readTransactionFile($filepath) {
    if (!file_exists($filepath)) return null;
    $content = @file_get_contents($filepath);
    if ($content === false) return null;
    return json_decode(preg_replace('/^<\?php.*?\?>\s*/s', '', $content), true);
}
function writeTransactionFile($filepath, $data) {
    return @file_put_contents($filepath,
        "<?php header('HTTP/1.0 403 Forbidden'); exit; ?>\n" . json_encode($data));
}

require_once dirname(__DIR__) . '/include/qris_core.php';

$fail = 0;
function check($label, $cond) {
    global $fail;
    echo ($cond ? "OK   " : "GAGAL") . " $label\n";
    if (!$cond) $fail++;
}
function writeOrder($base, $id, $price, $createdAt) {
    writeTransactionFile($base . '/voucher/trans-' . $id . '.php', [
        'status' => 'pending', 'order_id' => $id, 'session' => 'tidak-ada',
        'profile' => '1-Hari', 'price' => $price, 'created_at' => $createdAt,
    ]);
}
function orderStatus($base, $id) {
    $t = readTransactionFile($base . '/voucher/trans-' . $id . '.php');
    return $t['status'] ?? null;
}

// 1. Satu kandidat: settle seperti biasa.
writeOrder($base, 'MK-ONE', 5045, time());
$r = processQrisSettlement(5045, ['source' => 'webhook_android', 'ref_id' => 'evt-1', 'paid_time' => time()]);
check('satu kandidat: success', ($r['status'] ?? '') === 'success' && ($r['order_id'] ?? '') === 'MK-ONE');
check('satu kandidat: bukan pending lagi', orderStatus($base, 'MK-ONE') !== 'pending');

// 2. Replay event_id yang sama: already_processed, tidak settle ulang.
$r = processQrisSettlement(5045, ['source' => 'webhook_android', 'ref_id' => 'evt-1', 'paid_time' => time()]);
check('replay event_id: already_processed', ($r['status'] ?? '') === 'already_processed');

// 3. Dua kandidat senominal: ditahan, tidak ada yang dipilih diam-diam.
writeOrder($base, 'MK-A', 6045, time() - 60);
writeOrder($base, 'MK-B', 6045, time() - 10);
$r = processQrisSettlement(6045, ['source' => 'webhook_android', 'ref_id' => 'evt-2', 'paid_time' => time()]);
check('dua kandidat: ambiguous_held', ($r['status'] ?? '') === 'ambiguous_held');
check('dua kandidat: keduanya tetap pending',
    orderStatus($base, 'MK-A') === 'pending' && orderStatus($base, 'MK-B') === 'pending');
$held = mikhpay_held_settlements_read();
check('dua kandidat: tercatat untuk review admin', count($held) === 1
    && ($held[0]['candidate_order_ids'] ?? []) === ['MK-A', 'MK-B']);

// 4. Kiriman ulang pembayaran ambigu yang sama: tidak dobel tahan.
$r = processQrisSettlement(6045, ['source' => 'webhook_android', 'ref_id' => 'evt-2', 'paid_time' => time()]);
check('replay ambigu: already_processed', ($r['status'] ?? '') === 'already_processed');
check('replay ambigu: antrean tahan tetap satu', count(mikhpay_held_settlements_read()) === 1);

// 5. Admin menyelesaikan ke pesanan yang benar; yang lain tetap pending.
$heldId = $held[0]['id'];
$r = mikhpay_resolve_held_settlement($heldId, 'MK-BUKAN-KANDIDAT');
check('resolve bukan kandidat: ditolak', ($r['status'] ?? '') === 'error');
$r = mikhpay_resolve_held_settlement($heldId, 'MK-A');
check('resolve admin: success ke MK-A', ($r['status'] ?? '') === 'success' && ($r['order_id'] ?? '') === 'MK-A');
check('resolve admin: MK-A bukan pending, MK-B tetap pending',
    orderStatus($base, 'MK-A') !== 'pending' && orderStatus($base, 'MK-B') === 'pending');
check('resolve admin: antrean tahan kosong', count(mikhpay_held_settlements_read()) === 0);

// 6. Tanpa event_id tapi ada timestamp: replay terdedup nominal+timestamp.
writeOrder($base, 'MK-NOREF', 7045, time());
$paidAt = time();
$r = processQrisSettlement(7045, ['source' => 'webhook_android', 'paid_time' => $paidAt]);
check('tanpa event_id: tetap diterima (forwarder lama)', ($r['status'] ?? '') === 'success');
$r = processQrisSettlement(7045, ['source' => 'webhook_android', 'paid_time' => $paidAt]);
check('tanpa event_id: replay timestamp sama terdedup', ($r['status'] ?? '') === 'already_processed');

// 7. TTL satu aturan: pesanan lewat TTL bukan kandidat settlement.
writeOrder($base, 'MK-OLD', 8045, time() - MIKHPAY_ORDER_TTL - 60);
$r = processQrisSettlement(8045, ['source' => 'webhook_android', 'ref_id' => 'evt-3', 'paid_time' => time()]);
check('lewat TTL: not_found', ($r['status'] ?? '') === 'not_found');
check('lewat TTL: tetap pending (cron yang membersihkan)', orderStatus($base, 'MK-OLD') === 'pending');

// 8. Kode unik dipakai ulang sesudah TTL: hanya pesanan baru yang kandidat.
writeOrder($base, 'MK-OLD2', 9045, time() - MIKHPAY_ORDER_TTL - 60);
writeOrder($base, 'MK-NEW2', 9045, time());
$r = processQrisSettlement(9045, ['source' => 'webhook_android', 'ref_id' => 'evt-4', 'paid_time' => time()]);
check('kode dipakai ulang: settle ke pesanan baru saja',
    ($r['status'] ?? '') === 'success' && ($r['order_id'] ?? '') === 'MK-NEW2');

// 9. Pemeriksaan statis: satu TTL & gate api.php admin saja.
$root = dirname(__DIR__);
foreach (['frontpage.php', 'chat.php', 'include/telegram_bot.php',
          'src/Services/GoPayMerchantService.php', 'process/cron_qris.php'] as $f) {
    $src = file_get_contents($root . '/' . $f);
    check("$f: memakai MIKHPAY_ORDER_TTL", strpos($src, 'MIKHPAY_ORDER_TTL') !== false);
}
$api = file_get_contents($root . '/api.php');
check('api.php: QRIS_SECRET_TOKEN tidak diterima',
    strpos($api, 'verifySecret($apiKey, $qris_secret_token)') === false);
check('api.php: kunci tidak lewat $_REQUEST',
    strpos($api, "\$_REQUEST['api_key']") === false);
$ignore = file_get_contents($root . '/.gitignore');
check('.gitignore: rahasia & runtime tertutup',
    strpos($ignore, '.env.php') !== false && strpos($ignore, 'data/*') !== false
    && strpos($ignore, '!data/.htaccess') !== false && strpos($ignore, 'logs/*') !== false
    && strpos($ignore, 'voucher/trans-*') !== false);

// 10. Pembayaran ambigu: kandidat WhatsApp dikabari sekali, kanal
// lain tidak diganggu, replay tidak dobel.
$GLOBALS['mikhpay_tg_base_dir'] = $base;
$GLOBALS['mikhpay_tg_settings_override'] = [
    'whatsapp_bot_enabled' => '1', 'whatsapp_bot_risk_ack' => '1',
    'whatsapp_bridge_token_hash' => hash('sha256', 'token-uji'),
];
$GLOBALS['mikhpay_wa_test'] = true;
writeTransactionFile($base . '/voucher/trans-MK-AMB-WA.php', [
    'status' => 'pending', 'order_id' => 'MK-AMB-WA', 'session' => 'sesi',
    'profile' => '1-Hari', 'price' => 11045, 'created_at' => time(),
    'channel' => 'whatsapp', 'whatsapp_number' => '6281234567890',
]);
writeTransactionFile($base . '/voucher/trans-MK-AMB-WEB.php', [
    'status' => 'pending', 'order_id' => 'MK-AMB-WEB', 'session' => 'sesi',
    'profile' => '1-Hari', 'price' => 11045, 'created_at' => time(),
    'channel' => 'webchat',
]);
$r = processQrisSettlement(11045, ['source' => 'webhook_android',
    'ref_id' => 'evt-amb-wa', 'paid_time' => time()]);
check('ambigu WA: ditahan untuk review admin',
    ($r['status'] ?? '') === 'ambiguous_held');
$ambOut = glob($base . '/data/whatsapp_outbox/*.json') ?: [];
$ambPayload = count($ambOut) === 1
    ? json_decode((string)file_get_contents($ambOut[0]), true) : null;
check('ambigu WA: 1 notif outbox ke nomor WhatsApp bertombol Hubungi Admin',
    $ambPayload !== null && ($ambPayload['number'] ?? '') === '6281234567890'
    && strpos($ambPayload['text'] ?? '', 'dicek admin') !== false
    && ($ambPayload['buttons'][0]['id'] ?? '') === 'hubungi admin');
$r = processQrisSettlement(11045, ['source' => 'webhook_android',
    'ref_id' => 'evt-amb-wa', 'paid_time' => time()]);
check('ambigu WA: replay tidak mengirim notif dobel',
    ($r['status'] ?? '') === 'already_processed'
    && count(glob($base . '/data/whatsapp_outbox/*.json') ?: []) === 1);

// 11. Pembayaran ambigu: kandidat Telegram dikabari sekali lewat
// qris_core, replay tidak dobel.
$tgSent = [];
$GLOBALS['mikhpay_tg_settings_override']['telegram_bot_token'] = 'token-uji';
$GLOBALS['mikhpay_tg_settings_override']['telegram_webhook_secret'] = 'secret-uji';
$GLOBALS['mikhpay_tg_transport'] = function ($method, $params) use (&$tgSent) {
    $tgSent[] = [$method, $params];
    return true;
};
writeTransactionFile($base . '/voucher/trans-MK-AMB-TG.php', [
    'status' => 'pending', 'order_id' => 'MK-AMB-TG', 'session' => 'sesi',
    'profile' => '1-Hari', 'price' => 12045, 'created_at' => time(),
    'channel' => 'telegram', 'telegram_chat_id' => '7001',
]);
writeTransactionFile($base . '/voucher/trans-MK-AMB-WEB2.php', [
    'status' => 'pending', 'order_id' => 'MK-AMB-WEB2', 'session' => 'sesi',
    'profile' => '1-Hari', 'price' => 12045, 'created_at' => time(),
    'channel' => 'webchat',
]);
$r = processQrisSettlement(12045, ['source' => 'webhook_android',
    'ref_id' => 'evt-amb-tg', 'paid_time' => time()]);
check('ambigu TG: ditahan + 1 notif ke chat Telegram bertombol Hubungi Admin',
    ($r['status'] ?? '') === 'ambiguous_held'
    && count($tgSent) === 1
    && (string)($tgSent[0][1]['chat_id'] ?? '') === '7001'
    && strpos($tgSent[0][1]['text'] ?? '', 'dicek admin') !== false
    && ($tgSent[0][1]['reply_markup']['inline_keyboard'][0][0]['text'] ?? '') === '🆘 Hubungi Admin');
$r = processQrisSettlement(12045, ['source' => 'webhook_android',
    'ref_id' => 'evt-amb-tg', 'paid_time' => time()]);
check('ambigu TG: replay tidak mengirim notif dobel',
    ($r['status'] ?? '') === 'already_processed' && count($tgSent) === 1);

// 12. Pembayaran ambigu: pesanan kandidat webchat ditandai agar chat
// web menampilkan "dicek admin" saat polling/dibuka lagi; penanda
// dibersihkan dari kandidat lain saat admin menyelesaikan.
$ambWeb = readTransactionFile($base . '/voucher/trans-MK-AMB-WEB.php');
check('ambigu webchat: kandidat ditandai ambiguous_held_id',
    !empty($ambWeb['ambiguous_held_id']));
$heldNow = mikhpay_held_settlements_read();
$heldWeb = null;
foreach ($heldNow as $h) {
    if (in_array('MK-AMB-WEB', $h['candidate_order_ids'] ?? [], true)) $heldWeb = $h;
}
$res = $heldWeb ? mikhpay_resolve_held_settlement($heldWeb['id'], 'MK-AMB-WA') : null;
$ambWebAfter = readTransactionFile($base . '/voucher/trans-MK-AMB-WEB.php');
check('ambigu webchat: penanda kandidat lain dibersihkan sesudah resolve',
    ($res['status'] ?? '') === 'success'
    && empty($ambWebAfter['ambiguous_held_id']));


echo $fail === 0 ? "\nSemua tes settlement lulus.\n" : "\n$fail tes GAGAL.\n";
exit($fail === 0 ? 0 : 1);
