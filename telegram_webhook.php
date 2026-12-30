<?php
/**
 * Webhook bot Telegram pemesanan voucher MikhPay.
 *
 * Default MATI: tanpa token + webhook secret (menu admin "Aplikasi
 * Telegram", atau .env.php instalasi lama) endpoint ini menjawab 503
 * dan tidak memproses apa pun. Tombol Putuskan di menu juga mematikan
 * endpoint ini walau .env.php lama masih terisi.
 * Keamanan: header X-Telegram-Bot-Api-Secret-Token wajib cocok
 * (hash_equals) dengan webhook secret — hanya Telegram yang tahu
 * nilainya karena dipasang lewat setWebhook secret_token.
 * Panduan pemasangan: docs/telegram-bot.md
 */

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
date_default_timezone_set('Asia/Jakarta');

include_once(__DIR__ . '/include/config.php');
include_once(__DIR__ . '/include/env_config.php');
include_once(__DIR__ . '/include/telegram_bot.php');

header('Content-Type: application/json');

if (!mikhpay_tg_enabled()) {
    http_response_code(503);
    echo json_encode(['status' => 'disabled']);
    exit;
}

$secretHeader = isset($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'])
    ? (string)$_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] : '';
if (!verifySecret($secretHeader, mikhpay_tg_webhook_secret())) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Forbidden.']);
    exit;
}

$update = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($update) || !isset($update['update_id'])) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Update tidak valid.']);
    exit;
}

// Idempotensi + anti-spam dalam satu berkas keadaan terkunci:
// - update_id yang sama (retry Telegram) tidak diproses dua kali;
// - maks 20 update per chat per 10 menit.
$chatId = $update['message']['chat']['id']
    ?? $update['callback_query']['message']['chat']['id'] ?? 'unknown';
$stateDir = __DIR__ . '/data';
if (!is_dir($stateDir)) {
    @mkdir($stateDir, 0755, true);
}
$stateFile = $stateDir . '/telegram_bot_state.json';
$fp = @fopen($stateFile, 'c+');
$duplicate = false;
$rateLimited = false;
$rateNotify = false;
if ($fp && flock($fp, LOCK_EX)) {
    $size = @filesize($stateFile);
    $state = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
    if (!is_array($state)) $state = [];
    $seen = isset($state['updates']) && is_array($state['updates']) ? $state['updates'] : [];
    $duplicate = in_array((int)$update['update_id'], $seen, true);
    if (!$duplicate) {
        $seen[] = (int)$update['update_id'];
        $state['updates'] = array_slice($seen, -500);
        $now = time();
        $hits = isset($state['chats'][(string)$chatId]) && is_array($state['chats'][(string)$chatId])
            ? $state['chats'][(string)$chatId] : [];
        $hits = array_values(array_filter($hits, function ($t) use ($now) {
            return ($now - (int)$t) < 600;
        }));
        $rateLimited = count($hits) >= 20;
        if (!$rateLimited) {
            $hits[] = $now;
        } else {
            // Balasan batas laju cukup sekali per jendela per chat,
            // jangan membalas tiap pesan spam dengan spam balasan.
            $rateNotify = mikhpay_tg_rate_limit_should_notify($state, $chatId, $now);
        }
        $state['chats'][(string)$chatId] = $hits;
        // Buang chat yang sudah tidak aktif supaya berkas tidak membengkak.
        foreach ($state['chats'] as $id => $stamps) {
            $state['chats'][$id] = array_values(array_filter((array)$stamps, function ($t) use ($now) {
                return ($now - (int)$t) < 600;
            }));
            if (empty($state['chats'][$id])) unset($state['chats'][$id]);
        }
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($state));
        fflush($fp);
    }
    flock($fp, LOCK_UN);
    fclose($fp);
} else {
    if ($fp) fclose($fp);
    writeAppLog('TELEGRAM_BOT_ERROR', 'Berkas keadaan bot tidak bisa dikunci; update dilewati.');
    http_response_code(500);
    echo json_encode(['status' => 'error']);
    exit;
}

if ($duplicate) {
    echo json_encode(['status' => 'duplicate']);
    exit;
}
if ($rateLimited) {
    // Tetap 200 supaya Telegram tidak retry; pembeli diberi tahu
    // sekali saja per jendela (pesan berikutnya diam).
    if ($rateNotify) {
        mikhpay_tg_send($chatId, 'Terlalu banyak pesan. Tunggu beberapa menit lalu ketik /start lagi.');
    }
    echo json_encode(['status' => 'rate_limited']);
    exit;
}

try {
    mikhpay_tg_handle_update($update);
} catch (Throwable $e) {
    writeAppLog('TELEGRAM_BOT_ERROR', 'Gagal memproses update bot: ' . $e->getMessage());
    // Jangan diam: pelanggan mengira bot mati. Balas generik
    // bertombol Hubungi Admin/Paket (hanya chat pribadi).
    $chatType = $update['message']['chat']['type']
        ?? $update['callback_query']['message']['chat']['type'] ?? '';
    if ($chatType === 'private' && $chatId !== 'unknown') {
        try {
            mikhpay_tg_send_generic_error($chatId);
        } catch (Throwable $ignored) {
        }
    }
}

echo json_encode(['status' => 'ok']);
