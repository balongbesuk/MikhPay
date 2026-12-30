<?php
/**
 * Endpoint jembatan Bot WhatsApp MikhPay (whatsapp-bridge/, Baileys).
 *
 * Default MATI: tanpa aktivasi + persetujuan peringatan rawan banned +
 * token jembatan dari menu admin "Aplikasi WhatsApp", endpoint ini
 * menjawab 503. Semua aksi wajib header X-MikhPay-Bridge-Token yang
 * cocok (hash_equals terhadap hash tersimpan).
 *
 * Aksi (POST JSON):
 *   incoming {number, text, message_key} -> balasan bot {reply:{text,image_base64,buttons,list,...}}
 *   outbox   {}              -> antrean pesan keluar (voucher/status)
 *                               + pairing_request pending bila ada
 *   ack      {ids:[...], scheduled:[{order_id,key}]} -> hapus antrean terkirim + simpan kunci terjadwal
 *   status   {state,number,qr} -> status koneksi/pairing untuk admin
 *   pairing_code {id,code|error} -> hasil requestPairingCode jembatan
 */

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
date_default_timezone_set('Asia/Jakarta');

include_once(__DIR__ . '/include/config.php');
include_once(__DIR__ . '/include/env_config.php');
include_once(__DIR__ . '/include/telegram_bot.php');
include_once(__DIR__ . '/include/whatsapp_bot.php');

header('Content-Type: application/json');
header('Cache-Control: no-store, private');

if (!mikhpay_wa_enabled()) {
    http_response_code(503);
    echo json_encode(['status' => 'disabled']);
    exit;
}
$token = isset($_SERVER['HTTP_X_MIKHPAY_BRIDGE_TOKEN'])
    ? (string)$_SERVER['HTTP_X_MIKHPAY_BRIDGE_TOKEN'] : '';
if (!mikhpay_wa_token_valid($token)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Forbidden.']);
    exit;
}

$body = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($body)) $body = [];
$action = isset($body['action']) ? (string)$body['action'] : '';

if ($action === 'status') {
    $state = in_array($body['state'] ?? '', ['offline', 'connecting', 'qr', 'connected'], true)
        ? $body['state'] : 'offline';
    $prevState = mikhpay_wa_status()['state'];
    mikhpay_wa_status_save([
        'state' => $state,
        'number' => mikhpay_wa_normalize_number($body['number'] ?? ''),
        'qr' => $state === 'qr' ? (string)($body['qr'] ?? '') : '',
    ]);
    if ($state === 'connected') mikhpay_wa_pairing_clear();
    // Kabari admin (Telegram) hanya pada transisi connected -> putus,
    // dengan cooldown di dalam fungsinya agar tidak spam.
    mikhpay_wa_notify_admin_disconnected($prevState, $state,
        (string)($body['reason'] ?? ''), (int)($body['reason_code'] ?? 0));
    // Kabar pulih hanya bila putusnya tadi dinotifikasikan ke admin.
    mikhpay_wa_notify_admin_reconnected($prevState, $state);
    echo json_encode(['status' => 'ok']);
    exit;
}
if ($action === 'pairing_code') {
    $ok = mikhpay_wa_pairing_report($body['id'] ?? '', $body['code'] ?? '',
        $body['error'] ?? '');
    echo json_encode(['status' => $ok ? 'ok' : 'stale']);
    exit;
}
if ($action === 'outbox') {
    // Polling jembatan (~5 detik) jadi pemicu kabar putus tertahan.
    mikhpay_wa_check_pending_disconnect();
    echo json_encode(['status' => 'ok', 'messages' => mikhpay_wa_outbox_list(),
        'pairing_request' => mikhpay_wa_pairing_take_pending()]);
    exit;
}
if ($action === 'ack') {
    echo json_encode(['status' => 'ok',
        'acked' => mikhpay_wa_outbox_ack($body['ids'] ?? [], $body['scheduled'] ?? [])]);
    exit;
}
if ($action !== 'incoming') {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Aksi tidak dikenal.']);
    exit;
}

$number = mikhpay_wa_normalize_number($body['number'] ?? '');
$text = trim(substr((string)($body['text'] ?? ''), 0, 500));
if ($number === '' || $text === '') {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Nomor/pesan tidak valid.']);
    exit;
}

// Batas laju per nomor: maks 20 pesan per 10 menit (anti-spam/anti-banned).
$stateFile = __DIR__ . '/data/whatsapp_bot_state.json';
$fp = @fopen($stateFile, 'c+');
$rateLimited = false;
if ($fp && flock($fp, LOCK_EX)) {
    $size = @filesize($stateFile);
    $state = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
    if (!is_array($state)) $state = [];
    $now = time();
    foreach ($state as $id => $stamps) {
        $state[$id] = array_values(array_filter((array)$stamps, function ($t) use ($now) {
            return ($now - (int)$t) < 600;
        }));
        if (empty($state[$id])) unset($state[$id]);
    }
    $rateLimited = count($state[$number] ?? []) >= 20;
    if (!$rateLimited) $state[$number][] = $now;
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($state));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
} else {
    if ($fp) fclose($fp);
    writeAppLog('WHATSAPP_BOT_ERROR', 'Berkas keadaan bot WhatsApp tidak bisa dikunci; pesan dilewati.');
    http_response_code(500);
    echo json_encode(['status' => 'error']);
    exit;
}
if ($rateLimited) {
    // Tanpa tombol: tombol apa pun yang diketuk saat masih kena
    // batas laju hanya akan dibalas pesan batas laju lagi.
    echo json_encode(['status' => 'rate_limited',
        'reply' => ['text' => 'Terlalu banyak pesan. Tunggu beberapa menit, '
            . 'lalu ketik *menu* lagi ya.']]);
    exit;
}

try {
    $reply = mikhpay_wa_handle_message($number, $text, $body['message_key'] ?? null);
} catch (Throwable $e) {
    writeAppLog('WHATSAPP_BOT_ERROR', 'Gagal memproses pesan bot WhatsApp: ' . $e->getMessage());
    // Jangan diam: pelanggan bisa mengira bot mati.
    $reply = mikhpay_wa_error_reply($number);
}
echo json_encode(['status' => 'ok', 'reply' => $reply]);
