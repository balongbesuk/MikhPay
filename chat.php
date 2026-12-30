<?php
/**
 * MikhPay chat.php — chatbot beli voucher di web (captive portal).
 *
 * Pengunjung hotspot yang belum login membuka halaman ini dari tombol
 * "Chat Beli Voucher" di login.html MikroTik (domain MikhPay sudah di
 * walled garden). Tanpa akun/login: kepemilikan pesanan hanya sesi
 * browser ini (H7, pola yang sama dengan portal), jadi QRIS dan kode
 * voucher hanya tampil di sesi yang membayar. Pembuatan pesanan, alokasi
 * kode unik QRIS, gerbang GoPay, dan batas global memakai jalur yang
 * sama dengan bot Telegram/portal (mikhpay_tg_create_order), bukan
 * logika pembayaran baru. Generik: judul/warna/nomor support dari
 * pengaturan portal, paket dari router, tidak ada domain/nama tertanam.
 */
error_reporting(E_ALL);
ini_set('display_errors', 0);
date_default_timezone_set('Asia/Jakarta');

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'cookie_samesite' => 'Lax',
        'use_only_cookies' => true,
    ]);
}
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

if (!file_exists(__DIR__ . '/include/config.php')) {
    die('Configuration file config.php not found.');
}
include_once(__DIR__ . '/include/config.php');
include_once(__DIR__ . '/include/env_config.php');
include_once(__DIR__ . '/include/autoload.php');
include_once(__DIR__ . '/include/csrf.php');
include_once(__DIR__ . '/include/telegram_bot.php');
include_once(__DIR__ . '/include/whatsapp_bot.php');
if (!isset($dbSettings) || !($dbSettings instanceof \App\Models\AppSettings)) {
    $dbSettings = new \App\Models\AppSettings();
}

define('MIKHPAY_CHAT_ORDER_TTL', MIKHPAY_ORDER_TTL); // 15 menit, aturan bersama di env_config.php

function mikhpay_chat_json($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}

function mikhpay_chat_order_payload($trans) {
    include_once(__DIR__ . '/lib/qr_png.php');
    $png = !empty($trans['qris_string']) ? mikhpay_qr_png((string)$trans['qris_string']) : null;
    $created = (int)($trans['created_at'] ?? 0);
    return [
        'status' => 'pending',
        'order_id' => (string)($trans['order_id'] ?? ''),
        'profile' => (string)($trans['profile'] ?? ''),
        'price' => (int)($trans['price'] ?? 0),
        'validity' => (string)($trans['validity'] ?? ''),
        'expires_at' => $created + MIKHPAY_CHAT_ORDER_TTL,
        'remaining' => max(0, $created + MIKHPAY_CHAT_ORDER_TTL - time()),
        'qr_png' => $png !== null ? 'data:image/png;base64,' . base64_encode($png) : '',
        'claim_token' => (string)($trans['webchat_claim_token'] ?? ''),
    ];
}

function mikhpay_chat_claim_ok($trans, $token) {
    $token = (string)$token;
    return $token !== '' && !empty($trans['webchat_claim_hash'])
        && hash_equals((string)$trans['webchat_claim_hash'], hash('sha256', $token));
}

function mikhpay_chat_ensure_claim(&$trans) {
    // Pesanan lama (sebelum token klaim ada) yang masih milik sesi ini:
    // terbitkan token sekarang agar browser bisa memulihkannya nanti.
    if (!empty($trans['webchat_claim_token'])) return;
    $token = bin2hex(random_bytes(16));
    $trans['webchat_claim_hash'] = hash('sha256', $token);
    writeTransactionFile(__DIR__ . '/voucher/trans-' . $trans['order_id'] . '.php', $trans);
    $trans['webchat_claim_token'] = $token;
}

function mikhpay_chat_find_owned($orderId, $claimToken = '') {
    $orderId = preg_replace('/[^a-zA-Z0-9\-]/', '', (string)$orderId);
    if ($orderId === '') return null;
    $file = __DIR__ . '/voucher/trans-' . $orderId . '.php';
    if (!file_exists($file)) $file = __DIR__ . '/voucher/trans-' . $orderId . '.json';
    if (!file_exists($file)) return null;
    $trans = readTransactionFile($file);
    if (!$trans) return null;
    $isOwner = (!empty($trans['session_id']) && $trans['session_id'] === session_id())
        || mikhpay_chat_claim_ok($trans, $claimToken)
        || isset($_SESSION['mikhmon']);
    return $isOwner ? $trans : null;
}

/**
 * Pesanan ini kandidat pembayaran ambigu yang masih ditahan admin?
 * Penanda ambiguous_held_id ditulis qris_core; daftar held_settlements
 * dicek ulang agar penanda basi (sudah diselesaikan) tidak menahan
 * tampilan. Pesanan lama sebelum penanda ada tetap terdeteksi lewat
 * daftar kandidat di berkas held yang sama.
 */
function mikhpay_chat_ambiguous_held($trans) {
    if (($trans['status'] ?? '') !== 'pending') return false;
    $file = __DIR__ . '/data/held_settlements.json';
    if (!file_exists($file)) return false;
    $held = json_decode((string)@file_get_contents($file), true);
    if (!is_array($held)) return false;
    foreach ($held as $h) {
        if (($h['status'] ?? 'held') !== 'held') continue;
        if (in_array((string)($trans['order_id'] ?? ''), $h['candidate_order_ids'] ?? [], true)) {
            return true;
        }
    }
    return false;
}

function mikhpay_chat_is_session_owner($trans) {
    return !empty($trans['session_id']) && $trans['session_id'] === session_id();
}

/** Umur pemulihan klaim: lunas/dibuat hanya dipulihkan 30 hari. */
function mikhpay_chat_claim_expired($trans) {
    $age = time() - (int)($trans['paid_at'] ?? $trans['created_at'] ?? 0);
    return $age > 30 * 86400;
}

function mikhpay_chat_cancel($trans) {
    if (($trans['status'] ?? '') !== 'pending') return false;
    // Kandidat pembayaran ambigu tidak boleh dibatalkan pelanggan:
    // admin masih bisa memilih pesanan ini di Pending Queue.
    if (mikhpay_chat_ambiguous_held($trans)) return false;
    $trans['status'] = 'cancelled';
    $trans['cancelled_at'] = time();
    writeTransactionFile(__DIR__ . '/voucher/trans-' . $trans['order_id'] . '.php', $trans);
    $json = __DIR__ . '/voucher/trans-' . $trans['order_id'] . '.json';
    if (file_exists($json)) @unlink($json);
    writeAppLog('WEBCHAT_ORDER_CANCELLED', 'Order ID: ' . $trans['order_id'] . ' dibatalkan dari chat web.');
    return true;
}

function mikhpay_chat_status_payload($trans) {
    $created = (int)($trans['created_at'] ?? 0);
    $status = (string)($trans['status'] ?? 'pending');
    if ($status === 'settlement' && !empty($trans['username'])) {
        return ['status' => 'success', 'order_id' => (string)$trans['order_id'],
            'username' => (string)$trans['username'],
            'password' => (string)($trans['password'] ?? $trans['username']),
            'profile' => (string)($trans['profile'] ?? ''),
            'price' => (int)($trans['price'] ?? 0),
            'validity' => (string)($trans['validity'] ?? ''),
            'claim_token' => (string)($trans['webchat_claim_token'] ?? '')];
    }
    if (in_array($status, ['paid_pending_generate', 'processing'], true)
        || ($status === 'settlement' && empty($trans['username']))) {
        $paidAt = (int)($trans['paid_at'] ?? $created);
        $waiting = max(0, time() - $paidAt);
        return ['status' => 'paid_pending_generate', 'order_id' => (string)$trans['order_id'],
            'profile' => (string)($trans['profile'] ?? ''),
            'waiting_seconds' => $waiting,
            // Lewat 3 menit voucher belum terbit: tampilkan eskalasi
            // hubungi admin, bukan hanya "tunggu sebentar" selamanya.
            'escalate' => $waiting >= 180,
            'claim_token' => (string)($trans['webchat_claim_token'] ?? '')];
    }
    if ($status === 'cancelled') return ['status' => 'cancelled', 'order_id' => (string)($trans['order_id'] ?? '')];
    if ($status === 'pending') {
        // Ambigu didahulukan dari kedaluwarsa: pembayaran pelanggan
        // sedang dicek admin, jangan suruh buat pesanan baru.
        if (mikhpay_chat_ambiguous_held($trans)) {
            return ['status' => 'ambiguous_held', 'order_id' => (string)$trans['order_id'],
                'profile' => (string)($trans['profile'] ?? ''),
                'price' => (int)($trans['price'] ?? 0),
                'claim_token' => (string)($trans['webchat_claim_token'] ?? '')];
        }
        if (mikhpay_order_is_expired($trans)) return ['status' => 'expired', 'order_id' => (string)($trans['order_id'] ?? '')];
        return mikhpay_chat_order_payload($trans);
    }
    return ['status' => 'pending', 'remaining' => max(0, $created + MIKHPAY_CHAT_ORDER_TTL - time())];
}

/**
 * Daftar pesanan milik pelanggan ini untuk Voucher Saya: pesanan sesi
 * browser ini + pesanan yang token klaimnya disimpan browser (beberapa
 * klaim, bukan satu slot). Kepemilikan tetap sesi/klaim per pesanan;
 * pemulihan lunas dibatasi 30 hari konsisten di kedua jalur.
 */
function mikhpay_chat_my_orders($claims) {
    $byId = [];
    foreach (mikhpay_tg_trans_files() as $file) {
        $trans = readTransactionFile($file);
        if (!$trans || ($trans['channel'] ?? '') !== 'webchat') continue;
        if (!mikhpay_chat_is_session_owner($trans)) continue;
        $byId[(string)$trans['order_id']] = $trans;
    }
    foreach ((array)$claims as $claim) {
        if (!is_array($claim)) continue;
        $trans = mikhpay_chat_find_owned($claim['order_id'] ?? '', $claim['claim_token'] ?? '');
        if ($trans) {
            $trans['webchat_claim_token'] = (string)($claim['claim_token'] ?? '');
            $byId[(string)$trans['order_id']] = $trans;
        }
    }
    $orders = [];
    foreach ($byId as $trans) {
        $status = (string)($trans['status'] ?? '');
        if (in_array($status, ['settlement', 'paid_pending_generate', 'processing'], true)
            && mikhpay_chat_claim_expired($trans)) continue;
        if ($status === 'pending' && mikhpay_order_is_expired($trans)
            && !mikhpay_chat_ambiguous_held($trans)
            && (time() - (int)($trans['created_at'] ?? 0)) > 86400) continue;
        if ($status === 'cancelled'
            && (time() - (int)($trans['cancelled_at'] ?? $trans['created_at'] ?? 0)) > 86400) continue;
        if (mikhpay_chat_is_session_owner($trans)
            && in_array($status, ['pending', 'settlement', 'paid_pending_generate', 'processing'], true)) {
            mikhpay_chat_ensure_claim($trans);
        }
        $payload = mikhpay_chat_status_payload($trans);
        $payload['created_at'] = (int)($trans['created_at'] ?? 0);
        if (empty($payload['claim_token']) && !empty($trans['webchat_claim_token'])) {
            $payload['claim_token'] = (string)$trans['webchat_claim_token'];
        }
        $orders[] = $payload;
    }
    usort($orders, function ($a, $b) { return ($b['created_at'] ?? 0) <=> ($a['created_at'] ?? 0); });
    return array_slice($orders, 0, 10);
}

/**
 * Penunggu kabar GoPay aktif lagi untuk chat web: web tidak bisa push,
 * jadi sesi yang pesanannya ditolak gerbang GoPay dicatat (hash sesi,
 * 24 jam) dan dikabari saat chat dibuka lagi sesudah GoPay aktif.
 */
function mikhpay_chat_gopay_waiters_file() {
    return __DIR__ . '/data/webchat_gopay_waiters.json';
}
function mikhpay_chat_gopay_maintenance($dbSettings) {
    return $dbSettings->get('gopay_sync_enabled', false)
        && !empty($dbSettings->get('gopay_access_token', ''))
        && $dbSettings->get('gopay_token_status', 'active') === 'expired';
}
function mikhpay_chat_record_gopay_waiter() {
    $dir = __DIR__ . '/data';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $fp = @fopen(mikhpay_chat_gopay_waiters_file(), 'c+');
    if (!$fp || !flock($fp, LOCK_EX)) { if ($fp) fclose($fp); return; }
    $size = (int)(fstat($fp)['size'] ?? 0);
    $waiters = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
    if (!is_array($waiters)) $waiters = [];
    $now = time();
    foreach ($waiters as $k => $ts) if (($now - (int)$ts) >= 86400) unset($waiters[$k]);
    $waiters[hash('sha256', session_id())] = $now;
    if (count($waiters) > 500) { asort($waiters); $waiters = array_slice($waiters, -500, null, true); }
    ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($waiters)); fflush($fp);
    flock($fp, LOCK_UN); fclose($fp);
}
/** true sekali saja: sesi ini pernah ditolak dan GoPay kini aktif. */
function mikhpay_chat_gopay_recovered($dbSettings) {
    if (mikhpay_chat_gopay_maintenance($dbSettings)) return false;
    $file = mikhpay_chat_gopay_waiters_file();
    if (!file_exists($file)) return false;
    $fp = @fopen($file, 'c+');
    if (!$fp || !flock($fp, LOCK_EX)) { if ($fp) fclose($fp); return false; }
    $size = (int)(fstat($fp)['size'] ?? 0);
    $waiters = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
    $key = hash('sha256', session_id());
    $hit = is_array($waiters) && isset($waiters[$key])
        && (time() - (int)$waiters[$key]) < 86400;
    if (is_array($waiters)) {
        unset($waiters[$key]);
        ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($waiters)); fflush($fp);
    }
    flock($fp, LOCK_UN); fclose($fp);
    return $hit;
}

// --- Endpoint JSON -------------------------------------------------------
$action = $_POST['action'] ?? ($_GET['action'] ?? '');

if ($action === 'buy' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid()) {
        mikhpay_chat_json(['status' => 'error', 'error_kind' => 'csrf',
            'message' => 'Sesi halaman kedaluwarsa. Muat ulang halaman lalu coba lagi.'], 403);
    }
    $profile = trim((string)($_POST['profile'] ?? ''));
    if ($profile === '' || strlen($profile) > 100) {
        mikhpay_chat_json(['status' => 'error', 'error_kind' => 'package',
            'message' => 'Paket tidak valid.'], 422);
    }
    $existing = mikhpay_webchat_pending_order(session_id());
    if ($existing && (time() - (int)($existing['created_at'] ?? 0)) >= MIKHPAY_CHAT_ORDER_TTL
        && !mikhpay_chat_ambiguous_held($existing)) {
        // Pesanan lama sudah lewat batas bayar: tutup agar pesanan baru
        // tidak terus mengembalikan QRIS kedaluwarsa yang sama. Kandidat
        // ambigu tidak ditutup: admin masih bisa memilihnya.
        mikhpay_chat_cancel($existing);
        $existing = null;
    }
    if ($existing) {
        // Satu pending per pembeli: jangan diam-diam tampilkan QRIS lama
        // seolah pesanan paket yang baru dipilih. Beri tahu keadaan
        // sebenarnya (termasuk ambigu) + paket yang diminta.
        mikhpay_chat_ensure_claim($existing);
        $payload = mikhpay_chat_status_payload($existing);
        if (($payload['status'] ?? '') === 'pending') {
            $payload['status'] = 'pending_exists';
            $payload['requested_profile'] = $profile;
        }
        mikhpay_chat_json($payload);
    }
    if (isset($_SESSION['chat_last_checkout']) && (time() - (int)$_SESSION['chat_last_checkout'] < 10)) {
        mikhpay_chat_json(['status' => 'error', 'error_kind' => 'rate_limit',
            'message' => 'Harap tunggu 10 detik sebelum membuat pesanan baru.'], 429);
    }
    $_SESSION['chat_last_checkout'] = time();
    list($trans, $error) = mikhpay_tg_create_order('', '', $profile, session_id());
    if (!$trans) {
        $error = $error !== '' ? $error : 'Gagal membuat pesanan. Coba lagi nanti.';
        $kind = 'generic';
        if (strpos($error, 'pemeliharaan') !== false) {
            $kind = 'gopay_maintenance';
            mikhpay_chat_record_gopay_waiter();
        } elseif (strpos($error, 'offline') !== false) $kind = 'router_offline';
        elseif (strpos($error, 'tidak ditemukan') !== false) $kind = 'package_not_found';
        elseif (strpos($error, 'Terlalu banyak') !== false) $kind = 'rate_limit';
        mikhpay_chat_json(['status' => 'error', 'error_kind' => $kind, 'message' => $error]);
    }
    mikhpay_chat_ensure_claim($trans);
    mikhpay_chat_json(mikhpay_chat_order_payload($trans));
}

if ($action === 'cancel' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid()) {
        mikhpay_chat_json(['status' => 'error', 'error_kind' => 'csrf',
            'message' => 'Sesi halaman kedaluwarsa. Muat ulang halaman.'], 403);
    }
    $trans = mikhpay_chat_find_owned($_POST['order_id'] ?? '', $_POST['claim_token'] ?? '');
    if ($trans && mikhpay_chat_ambiguous_held($trans)) {
        mikhpay_chat_json(mikhpay_chat_status_payload($trans));
    }
    if ($trans && ($trans['status'] ?? '') === 'settlement') {
        mikhpay_chat_json(['status' => 'already_success',
            'message' => 'Pesanan ini sudah lunas dan vouchernya sudah terbit, jadi tidak bisa dibatalkan.']);
    }
    if ($trans) mikhpay_chat_cancel($trans);
    mikhpay_chat_json(['status' => 'cancelled']);
}

if ($action === 'vouchers' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid()) {
        mikhpay_chat_json(['status' => 'error', 'error_kind' => 'csrf',
            'message' => 'Sesi halaman kedaluwarsa. Muat ulang halaman.'], 403);
    }
    $claims = json_decode((string)($_POST['claims'] ?? '[]'), true);
    mikhpay_chat_json(['status' => 'ok',
        'orders' => mikhpay_chat_my_orders(is_array($claims) ? $claims : [])]);
}

if ($action === 'status') {
    // Token klaim hanya lewat POST (body), tidak lagi GET agar tidak
    // bocor ke log server/riwayat URL. Klaim lama di localStorage tetap
    // bekerja karena JS baru mengirimnya lewat POST yang sama.
    $claimToken = $_SERVER['REQUEST_METHOD'] === 'POST'
        ? (string)($_POST['claim_token'] ?? '') : '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_is_valid()) {
        mikhpay_chat_json(['status' => 'error', 'error_kind' => 'csrf',
            'message' => 'Sesi halaman kedaluwarsa. Muat ulang halaman.'], 403);
    }
    $orderId = $_SERVER['REQUEST_METHOD'] === 'POST'
        ? ($_POST['order_id'] ?? '') : ($_GET['order_id'] ?? '');
    $trans = mikhpay_chat_find_owned($orderId, $claimToken);
    if (!$trans) {
        // Bukan pemilik / tidak ditemukan: jangan bocorkan status apa pun.
        mikhpay_chat_json(['status' => 'pending']);
    }
    if ($claimToken !== '') $trans['webchat_claim_token'] = $claimToken;
    // Batas pemulihan 30 hari konsisten: jalur klaim sama dengan sesi.
    if (in_array($trans['status'] ?? '', ['settlement', 'paid_pending_generate', 'processing'], true)
        && mikhpay_chat_claim_expired($trans)) {
        mikhpay_chat_json(['status' => 'claim_expired', 'order_id' => (string)$trans['order_id']]);
    }
    // Picu cek GoBiz langsung seperti polling portal (cooldown 5 detik).
    $created = (int)($trans['created_at'] ?? 0);
    if (($trans['status'] ?? '') === 'pending' && ($created === 0 || (time() - $created) < MIKHPAY_ORDER_TTL)) {
        try {
            if ($dbSettings->get('gopay_sync_enabled', false) && !empty($dbSettings->get('gopay_access_token', ''))) {
                $lastSync = (int)$dbSettings->get('gopay_last_sync', 0);
                if ((time() - $lastSync) >= 5) {
                    (new \App\Services\GoPayMerchantService())->syncPendingOrders();
                    $fresh = mikhpay_chat_find_owned($trans['order_id'], $claimToken);
                    if ($fresh) {
                        $trans = $fresh;
                        if ($claimToken !== '') $trans['webchat_claim_token'] = $claimToken;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Polling tetap dijawab dari berkas transaksi.
        }
    }
    if (mikhpay_chat_is_session_owner($trans)) mikhpay_chat_ensure_claim($trans);
    mikhpay_chat_json(mikhpay_chat_status_payload($trans));
}

// --- Halaman chat --------------------------------------------------------
$portal_title = $dbSettings->get('portal_title', 'MikhPay');
$portal_accent = $dbSettings->get('portal_accent_color', '#17966D');
if (!preg_match('/^#[0-9a-fA-F]{3,8}$/', (string)$portal_accent)) $portal_accent = '#17966D';
$support_wa = preg_replace('/[^0-9]/', '', (string)$dbSettings->get('portal_support_wa', ''));
if (strpos($support_wa, '08') === 0) $support_wa = '62' . substr($support_wa, 1);
$profiles = mikhpay_tg_profiles();
$pending = mikhpay_webchat_pending_order(session_id());
$latest = $pending ?: mikhpay_webchat_latest_order(session_id());
$initial_status = null;
if ($latest && !$pending) {
    // Pulihkan keadaan pesanan terakhir sesi ini apa adanya: lunas,
    // dibayar-dibuat, dan kandidat ambigu (pending lewat TTL yang
    // pembayarannya ditahan admin) — jangan ulangi penawaran paket
    // seolah tidak terjadi apa-apa.
    $age = time() - (int)($latest['paid_at'] ?? $latest['created_at'] ?? 0);
    $recoverable = (in_array($latest['status'] ?? '',
            ['settlement', 'paid_pending_generate', 'processing'], true) && $age <= 30 * 86400)
        || mikhpay_chat_ambiguous_held($latest);
    if ($recoverable) {
        mikhpay_chat_ensure_claim($latest);
        $initial_status = mikhpay_chat_status_payload($latest);
    }
}
if ($pending) mikhpay_chat_ensure_claim($pending);
$dnsname = '';
$router_session = mikhpay_tg_router_session();
if ($router_session !== '' && isset($data[$router_session][5])) {
    $parts = explode('^', (string)$data[$router_session][5]);
    $candidate = $parts[1] ?? '';
    if (preg_match('/^[a-zA-Z0-9.\-]+$/', $candidate)) $dnsname = $candidate;
}
$initial_order = null;
if ($pending) {
    // Pending ambigu ditampilkan sebagai keadaan ambigu, bukan QRIS lagi.
    $initial_order = mikhpay_chat_ambiguous_held($pending)
        ? mikhpay_chat_status_payload($pending)
        : mikhpay_chat_order_payload($pending);
}
$initial_voucher = ($initial_status && ($initial_status['status'] ?? '') === 'success') ? $initial_status : null;
// Tawaran pengingat lewat bot (chat web tidak bisa push): hanya bila
// botnya benar-benar aktif di instalasi ini.
$bot_wa_url = function_exists('mikhpay_wa_portal_bot_url') ? mikhpay_wa_portal_bot_url() : '';
$bot_tg_url = function_exists('mikhpay_tg_portal_bot_url') ? mikhpay_tg_portal_bot_url() : '';
$gopay_recovered = mikhpay_chat_gopay_recovered($dbSettings);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow, noarchive">
<title>Chat Beli Voucher — <?= htmlspecialchars((string)$portal_title, ENT_QUOTES, 'UTF-8') ?></title>
<style>
  * { box-sizing: border-box; }
  html, body { margin: 0; padding: 0; height: 100%; overscroll-behavior: none; }
  body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: #eef2f0; color: #16211c; height: 100dvh; height: 100svh; overflow: hidden; }
  .chat-wrap { max-width: 560px; margin: 0 auto; height: 100dvh; height: 100svh; min-height: 0; display: flex; flex-direction: column; background: #f7faf8; padding-bottom: env(safe-area-inset-bottom, 0px); }
  .chat-wrap.embed { max-width: none; }
  header { background: <?= $portal_accent ?>; color: #fff; padding: 14px 16px; display: flex; align-items: center; gap: 12px; }
  header .avatar { width: 44px; height: 44px; border-radius: 50%; background: rgba(255,255,255,.22); display: flex; align-items: center; justify-content: center; font-size: 22px; flex: none; }
  header h1 { font-size: 17px; margin: 0; line-height: 1.25; }
  header p { margin: 2px 0 0; font-size: 12.5px; opacity: .92; }
  header a.back { color: #fff; text-decoration: none; font-size: 14px; min-height: 44px; display: inline-flex; align-items: center; margin-left: auto; padding: 0 6px; }
  .messages-wrap { flex: 1; min-height: 0; position: relative; display: flex; }
  #messages { flex: 1; min-width: 0; min-height: 0; padding: 16px 34px 16px 12px; display: flex; flex-direction: column; gap: 10px; overflow-y: auto; overscroll-behavior: contain; -webkit-overflow-scrolling: touch; touch-action: pan-y; scrollbar-width: none; }
  #messages > * { flex: none; }
  #messages::-webkit-scrollbar { display: none; }
  /* Scrollbar custom: area sentuh lebar (28px) agar bisa ditekan dan
     digeser manual pakai jari, thumb terlihat di dalamnya. Scrollbar
     bawaan disembunyikan supaya tidak dobel; yang ini sinkron dengan
     scroll biasa lewat JS di bawah. */
  .chat-scrollbar { position: absolute; top: 4px; right: 2px; bottom: 4px; width: 28px; touch-action: none; cursor: pointer; -webkit-tap-highlight-color: transparent; }
  .chat-scrollbar .chat-thumb { position: absolute; left: 50%; transform: translateX(-50%); width: 10px; min-height: 48px; border-radius: 5px; background: #7fa38d; opacity: .85; }
  .chat-scrollbar:active .chat-thumb, .chat-scrollbar.dragging .chat-thumb { background: <?= $portal_accent ?>; opacity: 1; width: 14px; }
  .chat-scrollbar.hidden { opacity: 0; pointer-events: none; }
  .bubble { max-width: 88%; padding: 11px 14px; border-radius: 16px; font-size: 15px; line-height: 1.5; overflow-wrap: anywhere; }
  .bubble.bot { background: #fff; border: 1px solid #dde6e0; border-bottom-left-radius: 4px; align-self: flex-start; }
  .bubble.me { background: <?= $portal_accent ?>; color: #fff; border-bottom-right-radius: 4px; align-self: flex-end; }
  .bubble .small { font-size: 12.5px; color: #5b6b62; }
  .bubble.me .small { color: rgba(255,255,255,.85); }
  .actions { display: flex; flex-direction: column; gap: 8px; align-self: flex-start; width: min(88%, 420px); }
  .actions button, .actions a.btn { min-height: 48px; padding: 11px 14px; border-radius: 12px; border: 1.5px solid <?= $portal_accent ?>; background: #fff; color: #0f5132; font-size: 15px; font-weight: 600; cursor: pointer; text-align: left; text-decoration: none; display: flex; justify-content: space-between; align-items: center; gap: 10px; }
  .actions button:active, .actions a.btn:active { background: #e7f4ec; }
  .actions button:disabled { opacity: .55; cursor: wait; }
  .actions .price { font-weight: 800; white-space: nowrap; }
  .actions button.primary, .actions a.btn.primary { background: <?= $portal_accent ?>; color: #fff; justify-content: center; text-align: center; }
  .actions button.ghost { border-color: #c8d4cc; color: #40534a; justify-content: center; text-align: center; font-weight: 500; }
  .qr-box { text-align: center; }
  .qr-box img { width: min(240px, 72vw); height: auto; border-radius: 10px; }
  .nominal { font-size: 24px; font-weight: 800; margin: 6px 0 2px; }
  .countdown { font-variant-numeric: tabular-nums; font-weight: 700; }
  .voucher-code { font-family: ui-monospace, Consolas, monospace; font-size: 26px; font-weight: 800; letter-spacing: 1px; text-align: center; padding: 12px 6px; background: #eef7f1; border: 1.5px dashed <?= $portal_accent ?>; border-radius: 12px; margin: 8px 0; overflow-wrap: anywhere; }
  /* Chip FAQ: di panel sempit chip terakhir terpotong, jadi wadahnya
     harus bisa digeser di semua perangkat — swipe di HP, roda mouse
     dan seret (drag) di PC (JS di bawah), scrollbar tipis terlihat
     sebagai petunjuk masih ada chip lain di kanan. */
  .faq-chips { display: flex; gap: 8px; padding: 8px 12px 6px; min-width: 0; max-width: 100%; overflow-x: auto; overflow-y: hidden; overscroll-behavior-x: contain; touch-action: pan-x; background: #f7faf8; scrollbar-width: thin; scrollbar-color: #7fa38d transparent; flex: none; cursor: grab; }
  .faq-chips.dragging { cursor: grabbing; }
  .faq-chips::-webkit-scrollbar { height: 6px; }
  .faq-chips::-webkit-scrollbar-track { background: transparent; }
  .faq-chips::-webkit-scrollbar-thumb { background: #7fa38d; border-radius: 3px; }
  .faq-chips button { flex: none; min-height: 40px; padding: 8px 14px; border-radius: 20px; border: 1.5px solid #c8d4cc; background: #fff; color: #0f5132; font-size: 13.5px; font-weight: 600; cursor: pointer; user-select: none; -webkit-user-select: none; -webkit-user-drag: none; }
  form.composer { display: flex; gap: 8px; padding: 10px 12px calc(16px + env(safe-area-inset-bottom, 0px)); background: #fff; border-top: 1px solid #dde6e0; flex: none; position: sticky; bottom: 0; }
  form.composer input { flex: 1; min-width: 0; min-height: 48px; padding: 11px 14px; border: 1.5px solid #c8d4cc; border-radius: 24px; font-size: 16px; }
  form.composer button { min-height: 48px; min-width: 72px; padding: 0 18px; border: 0; border-radius: 24px; background: <?= $portal_accent ?>; color: #fff; font-size: 15px; font-weight: 700; cursor: pointer; }
  button:focus-visible, a:focus-visible, input:focus-visible { outline: 3px solid #f2b705; outline-offset: 2px; }
  /* Indikator bot sedang mengetik: tiga titik beranimasi di gelembung bot. */
  .bubble.typing { display: inline-flex; gap: 5px; align-items: center; padding: 14px 16px; }
  .bubble.typing .dot { width: 8px; height: 8px; border-radius: 50%; background: #7fa38d; animation: typing-bounce 1.2s infinite ease-in-out; }
  .bubble.typing .dot:nth-child(2) { animation-delay: .15s; }
  .bubble.typing .dot:nth-child(3) { animation-delay: .3s; }
  @keyframes typing-bounce {
    0%, 60%, 100% { transform: translateY(0); opacity: .45; }
    30% { transform: translateY(-4px); opacity: 1; }
  }
  @media (prefers-reduced-motion: reduce) {
    * { scroll-behavior: auto !important; }
    .bubble.typing .dot { animation: none; opacity: .7; }
  }
</style>
</head>
<body>
<?php $chat_embed = isset($_GET['embed']); ?>
<div class="chat-wrap<?= $chat_embed ? ' embed' : '' ?>">
  <header>
    <div class="avatar" aria-hidden="true">💬</div>
    <div>
      <h1><?= htmlspecialchars((string)$portal_title, ENT_QUOTES, 'UTF-8') ?></h1>
      <p>Chat beli voucher · tanpa login</p>
    </div>
    <?php if (!$chat_embed): ?><a class="back" href="frontpage.php">Portal</a><?php endif; ?>
  </header>
  <div class="messages-wrap">
    <main id="messages" aria-live="polite"></main>
    <div class="chat-scrollbar hidden" id="chatScrollbar" role="scrollbar" aria-controls="messages"
         aria-orientation="vertical" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"
         aria-label="Geser untuk menggulir chat" tabindex="0"><div class="chat-thumb" id="chatThumb"></div></div>
  </div>
  <div class="faq-chips" aria-label="Pertanyaan umum">
    <button type="button" data-faq="harga">💰 Harga paket</button>
    <button type="button" data-faq="login">🔑 Cara login</button>
    <button type="button" data-faq="hilang">🎟️ Voucher hilang</button>
    <button type="button" data-faq="admin">💬 Hubungi admin</button>
  </div>
  <form class="composer" id="composer">
    <input id="chatInput" type="text" autocomplete="off" maxlength="100"
           placeholder="Ketik: paket, status, batal, bantuan…" aria-label="Pesan untuk chatbot">
    <button type="submit">Kirim</button>
  </form>
</div>
<script>
(function () {
  var CSRF = <?= json_encode(csrf_token()) ?>;
  var PROFILES = <?= json_encode(array_values(array_map(function ($p) {
      $v = strtolower(str_replace(' ', '', (string)($p['validity'] ?? '')));
      $labels = ['2h' => '2 jam', '4h' => '4 jam', '8h' => '8 jam', '24h' => '1 hari',
                 '1d' => '1 hari', '7d' => '7 hari', '1w' => '7 hari', '14d' => '14 hari',
                 '2w' => '14 hari', '30d' => '30 hari', '1mo' => '30 hari'];
      return ['name' => (string)$p['name'], 'price' => (int)$p['price'],
              'validity' => $labels[$v] ?? (string)($p['validity'] ?? ''),
              'rate' => (string)($p['rate_limit'] ?? '')];
  }, $profiles))) ?>;
  var INITIAL_ORDER = <?= json_encode($initial_order) ?>;
  var INITIAL_STATUS = <?= json_encode($initial_status) ?>;
  var INITIAL_VOUCHER = <?= json_encode($initial_voucher) ?>;
  var PRESELECTED = <?= json_encode(trim((string)($_GET['paket'] ?? ''))) ?>;
  var SUPPORT_WA = <?= json_encode(strlen($support_wa) >= 9 ? $support_wa : '') ?>;
  var DNSNAME = <?= json_encode($dnsname) ?>;
  var BOT_WA_URL = <?= json_encode($bot_wa_url) ?>;
  var BOT_TG_URL = <?= json_encode($bot_tg_url) ?>;
  var GOPAY_RECOVERED = <?= json_encode($gopay_recovered) ?>;
  var box = document.getElementById('messages');
  // Captive portal: cegah pull-to-refresh tanpa membatasi scroll chat.
  document.addEventListener('touchmove', function (e) {
    var t = e.target;
    if (box.contains(t)) {
      var y = (e.touches && e.touches[0]) ? e.touches[0].clientY : 0;
      var dy = y - (box._touchY || y);
      box._touchY = y;
      if (box.scrollTop <= 0 && dy > 0) e.preventDefault();
      return;
    }
    if (t.closest && (t.closest('.faq-chips') || t.closest('.chat-scrollbar'))) return;
    e.preventDefault();
  }, { passive: false });
  box.addEventListener('touchstart', function (e) {
    if (e.touches && e.touches[0]) box._touchY = e.touches[0].clientY;
  }, { passive: true });
  // Scrollbar custom yang bisa ditekan/digeser jari.
  var scrollbar = document.getElementById('chatScrollbar');
  var thumb = document.getElementById('chatThumb');
  function syncScrollbar() {
    var max = box.scrollHeight - box.clientHeight;
    if (max <= 1) { scrollbar.classList.add('hidden'); return; }
    scrollbar.classList.remove('hidden');
    var trackH = scrollbar.clientHeight;
    var thumbH = Math.max(48, Math.round(trackH * box.clientHeight / box.scrollHeight));
    var top = Math.round((trackH - thumbH) * box.scrollTop / max);
    thumb.style.height = thumbH + 'px';
    thumb.style.top = top + 'px';
    scrollbar.setAttribute('aria-valuenow', String(Math.round(100 * box.scrollTop / max)));
  }
  var syncQueued = false;
  function queueSync() {
    if (syncQueued) return;
    syncQueued = true;
    requestAnimationFrame(function () { syncQueued = false; syncScrollbar(); });
  }
  box.addEventListener('scroll', queueSync, { passive: true });
  window.addEventListener('resize', queueSync);
  if (window.MutationObserver) new MutationObserver(queueSync).observe(box, { childList: true, subtree: true });
  box.addEventListener('load', queueSync, true);
  function scrollToTrackY(clientY, grabOffset) {
    var rect = scrollbar.getBoundingClientRect();
    var max = box.scrollHeight - box.clientHeight;
    var thumbH = thumb.offsetHeight;
    var travel = Math.max(1, rect.height - thumbH);
    var top = Math.min(travel, Math.max(0, clientY - rect.top - grabOffset));
    box.scrollTop = max * top / travel;
    syncScrollbar();
  }
  scrollbar.addEventListener('pointerdown', function (e) {
    e.preventDefault();
    var rect = thumb.getBoundingClientRect();
    var grab = (e.clientY >= rect.top && e.clientY <= rect.bottom)
      ? e.clientY - rect.top : rect.height / 2;
    scrollbar.classList.add('dragging');
    try { scrollbar.setPointerCapture(e.pointerId); } catch (err) {}
    scrollToTrackY(e.clientY, grab);
    function move(ev) { if (ev.pointerId === e.pointerId) { ev.preventDefault(); scrollToTrackY(ev.clientY, grab); } }
    function up(ev) {
      if (ev.pointerId !== e.pointerId) return;
      scrollbar.classList.remove('dragging');
      scrollbar.removeEventListener('pointermove', move);
      scrollbar.removeEventListener('pointerup', up);
      scrollbar.removeEventListener('pointercancel', up);
    }
    scrollbar.addEventListener('pointermove', move);
    scrollbar.addEventListener('pointerup', up);
    scrollbar.addEventListener('pointercancel', up);
  });
  scrollbar.addEventListener('keydown', function (e) {
    var step = box.clientHeight * 0.9;
    if (e.key === 'ArrowDown' || e.key === 'PageDown') { e.preventDefault(); box.scrollTop += step; }
    else if (e.key === 'ArrowUp' || e.key === 'PageUp') { e.preventDefault(); box.scrollTop -= step; }
    else if (e.key === 'Home') { e.preventDefault(); box.scrollTop = 0; }
    else if (e.key === 'End') { e.preventDefault(); box.scrollTop = box.scrollHeight; }
  });
  queueSync();

  var currentOrder = null, lastVoucher = null;
  var pollTimer = null, tickTimer = null, expiresAt = 0;
  var panelOpen = true;
  var shownFor = {}; // gelembung keadaan sekali per pesanan (ambigu/dibuat/kedaluwarsa)
  var statusInFlight = false;

  // --- Klaim pemulihan: beberapa pesanan, bukan satu slot ---------------
  var CLAIMS_KEY = 'mikhpay_chat_claims';
  var OLD_CLAIM_KEY = 'mikhpay_chat_claim';
  function loadClaims() {
    var list = [];
    try { list = JSON.parse(localStorage.getItem(CLAIMS_KEY) || '[]'); } catch (e) {}
    if (!Array.isArray(list)) list = [];
    try {
      var old = JSON.parse(localStorage.getItem(OLD_CLAIM_KEY) || 'null');
      if (old && old.order_id && old.claim_token
          && !list.some(function (c) { return c.order_id === old.order_id; })) {
        list.unshift({ order_id: old.order_id, claim_token: old.claim_token, saved_at: Date.now() });
      }
      if (old) localStorage.removeItem(OLD_CLAIM_KEY);
    } catch (e) {}
    var cutoff = Date.now() - 30 * 86400000;
    return list.filter(function (c) {
      return c && c.order_id && c.claim_token && (!c.saved_at || c.saved_at >= cutoff);
    }).slice(0, 10);
  }
  function storeClaims(list) {
    try { localStorage.setItem(CLAIMS_KEY, JSON.stringify(list.slice(0, 10))); } catch (e) {}
  }
  function saveClaim(o) {
    if (!o || !o.order_id || !o.claim_token) return;
    var list = loadClaims().filter(function (c) { return c.order_id !== o.order_id; });
    list.unshift({ order_id: o.order_id, claim_token: o.claim_token, saved_at: Date.now() });
    storeClaims(list);
  }
  function removeClaim(orderId) {
    storeClaims(loadClaims().filter(function (c) { return c.order_id !== orderId; }));
  }
  function claimFor(orderId) {
    var found = loadClaims().filter(function (c) { return c.order_id === orderId; })[0];
    return found ? found.claim_token
      : (currentOrder && currentOrder.order_id === orderId ? (currentOrder.claim_token || '') : '');
  }

  function esc(s) { var d = document.createElement('div'); d.textContent = String(s == null ? '' : s); return d.innerHTML; }
  function rupiah(n) { return 'Rp ' + Number(n || 0).toLocaleString('id-ID'); }
  function formatValidity(v) {
    var labels = { '2h': '2 jam', '4h': '4 jam', '8h': '8 jam', '24h': '1 hari', '1d': '1 hari',
      '7d': '7 hari', '1w': '7 hari', '14d': '14 hari', '2w': '14 hari', '30d': '30 hari', '1mo': '30 hari' };
    var key = String(v || '').toLowerCase().replace(/\s/g, '');
    return labels[key] || String(v || '');
  }
  function scrollDown() { box.scrollTop = box.scrollHeight; }
  // Scroll balasan bot: yang diprioritaskan AWAL balasan terbaru,
  // bukan akhir pesan. Gelembung + tombol-tombol sesudahnya adalah
  // satu balasan, jadi scroll-nya digabung per batch (satu frame):
  // jangkar = elemen pertama batch itu. Balasan yang tidak muat
  // utuh dari posisi awalnya (atau awalnya di luar layar) digeser
  // sampai awalnya di atas, tombol di bawahnya tinggal scroll.
  // Balasan pendek yang sudah terlihat utuh tidak menggeser
  // layar sama sekali. Pesan pelanggan dan indikator mengetik tetap
  // scroll ke bawah seperti biasa.
  var replyAnchor = null, replyScrollQueued = false;
  var suppressReplyScroll = false; // daftar paket sambutan awal
  function queueReplyScroll(el) {
    if (!replyAnchor) replyAnchor = el;
    if (replyScrollQueued) return;
    replyScrollQueued = true;
    requestAnimationFrame(function () {
      replyScrollQueued = false;
      var target = replyAnchor;
      replyAnchor = null;
      var suppress = suppressReplyScroll;
      suppressReplyScroll = false;
      if (!target || !target.isConnected || suppress) { syncScrollbar(); return; }
      var boxRect = box.getBoundingClientRect();
      var rect = target.getBoundingClientRect();
      var last = box.lastElementChild;
      var batchHeight = (last ? last.getBoundingClientRect().bottom : rect.bottom) - rect.top;
      var startVisible = rect.top >= boxRect.top + 8 && rect.top <= boxRect.bottom - 40;
      var fitsFromAnchor = rect.top + batchHeight <= boxRect.bottom - 12;
      if (!startVisible || !fitsFromAnchor) {
        box.scrollTop = Math.max(0, box.scrollTop + rect.top - boxRect.top - 12);
      }
      syncScrollbar();
    });
  }
  function bubble(html, me) {
    var d = document.createElement('div');
    d.className = 'bubble ' + (me ? 'me' : 'bot');
    d.innerHTML = html;
    box.appendChild(d);
    if (me) scrollDown(); else queueReplyScroll(d);
    return d;
  }
  // --- Indikator bot sedang mengetik -----------------------------------
  // Satu gelembung saja (hitungan referensi) walau beberapa proses
  // berjalan berurutan/bersamaan; hilang begitu balasan tampil atau
  // request error. Polling otomatis tidak memakai indikator ini agar
  // pembayaran/voucher lunas tidak tertahan.
  var typingEl = null, typingDepth = 0;
  var reducedMotion = window.matchMedia
    && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  function showTyping() {
    typingDepth++;
    if (typingEl) { scrollDown(); return; }
    typingEl = document.createElement('div');
    typingEl.className = 'bubble bot typing';
    typingEl.setAttribute('role', 'status');
    typingEl.setAttribute('aria-label', 'Bot sedang mengetik');
    typingEl.innerHTML = '<span class="dot" aria-hidden="true"></span>'
      + '<span class="dot" aria-hidden="true"></span>'
      + '<span class="dot" aria-hidden="true"></span>';
    box.appendChild(typingEl); scrollDown();
  }
  function hideTyping() {
    typingDepth = Math.max(0, typingDepth - 1);
    if (typingDepth === 0 && typingEl) { typingEl.remove(); typingEl = null; }
  }
  function typingDelay(ms) {
    return new Promise(function (resolve) { setTimeout(resolve, ms); });
  }
  // Jalankan request sambil menampilkan indikator; bila respons datang
  // terlalu cepat, indikator ditahan sebentar (minMs) agar tidak
  // berkedip, tetapi tidak lebih dari itu. Error: indikator langsung
  // hilang, tanpa menunggu minMs.
  function withTyping(work, minMs) {
    showTyping();
    var started = Date.now();
    var min = reducedMotion ? Math.min(minMs || 600, 250) : (minMs || 600);
    return Promise.resolve().then(work).then(function (res) {
      var wait = Math.max(0, min - (Date.now() - started));
      return typingDelay(wait).then(function () { hideTyping(); return res; });
    }, function (err) {
      hideTyping();
      throw err;
    });
  }
  // Balasan lokal (tanpa request): tampilkan indikator sesaat dulu
  // seperti bot WhatsApp/Telegram mengetik, baru balasannya tampil.
  // Antrean menjaga urutan balasan bila pelanggan mengirim cepat.
  var replyChain = Promise.resolve();
  function replyLater(fn) {
    replyChain = replyChain.then(function () {
      showTyping();
      var ms = reducedMotion ? 250 : 650 + Math.round(Math.random() * 300);
      return typingDelay(ms).then(function () { hideTyping(); fn(); });
    });
    return replyChain;
  }
  function actions(buttons) {
    var wrap = document.createElement('div');
    wrap.className = 'actions';
    buttons.forEach(function (b) {
      var el;
      if (b.href) { el = document.createElement('a'); el.href = b.href; el.className = 'btn' + (b.primary ? ' primary' : ''); if (b.blank) { el.target = '_blank'; el.rel = 'noopener'; } }
      else { el = document.createElement('button'); el.type = 'button'; if (b.primary) el.className = 'primary'; if (b.ghost) el.className = 'ghost'; el.onclick = function () { b.onClick(el); }; }
      el.innerHTML = b.html;
      wrap.appendChild(el);
    });
    box.appendChild(wrap); queueReplyScroll(wrap);
    return wrap;
  }
  function adminButton() {
    return SUPPORT_WA
      ? { html: '💬 Hubungi admin (WhatsApp)', href: 'https://wa.me/' + SUPPORT_WA, blank: true }
      : null;
  }
  function commandButtons() {
    actions([
      { html: '📦 Paket', onClick: function () { replyLater(showPackages); } },
      { html: '🎟️ Voucher Saya', onClick: function () { showMyVouchers(false); } },
      { html: '🧾 Cek Status', onClick: checkStatusManual },
      { html: '❓ Bantuan', onClick: function () { replyLater(showHelp); } }
    ]);
  }
  function showHelp() {
    bubble('❓ <b>Perintah yang bisa kamu pakai:</b><br>'
      + '• <b>paket</b> — daftar paket &amp; beli voucher<br>'
      + '• <b>voucher saya</b> — voucher dan pesananmu<br>'
      + '• <b>status</b> — cek pesanan terakhir<br>'
      + '• <b>kirim ulang</b> — tampilkan lagi kode voucher terakhir<br>'
      + '• <b>batal</b> — batalkan pesanan yang belum dibayar<br>'
      + '• <b>harga</b> — harga paket<br>'
      + '• <b>cara login</b> — cara memakai voucher<br>'
      + '• <b>hubungi admin</b> — kontak admin<br>'
      + '• <b>bantuan</b> — daftar ini<br>'
      + '<span class="small">Atau tekan tombol di bawah.</span>');
    commandButtons();
  }
  // Tombol mengikuti jenis error, bukan selalu Lihat paket + WA.
  function errorActions(kind, retry) {
    var btns = [];
    if (kind === 'csrf') {
      btns.push({ html: '🔄 Muat ulang halaman', primary: true,
        onClick: function () { window.location.reload(); } });
    } else {
      btns.push({ html: '🔄 Coba lagi', primary: true,
        onClick: retry || function () { window.location.reload(); } });
    }
    var admin = adminButton();
    if (admin) btns.push(admin);
    btns.push({ html: '❓ Bantuan', ghost: true, onClick: showHelp });
    actions(btns);
  }
  function faqAnswer(kind) {
    if (kind === 'harga') {
      if (!PROFILES.length) {
        bubble('Daftar harga belum bisa dimuat (router mungkin sedang offline).');
        errorActions('router_offline', null);
        return;
      }
      bubble('💰 <b>Harga paket:</b><br>' + PROFILES.map(function (p, i) {
        return (i + 1) + '. <b>' + esc(p.name) + '</b>' + (p.validity ? ' (' + esc(p.validity) + ')' : '') + ' — ' + rupiah(p.price);
      }).join('<br>') + '<br><span class="small">Tekan tombol paket di bawah, atau ketik nomor/nama paketnya.</span>');
      showPackages();
    } else if (kind === 'login') {
      bubble('🔑 <b>Cara login voucher:</b><br>1. Sambungkan HP ke wifi hotspot ini.<br>2. Halaman login akan muncul (kalau tidak, buka browser dan kunjungi situs apa saja).<br>3. Masukkan kode voucher sebagai <b>username</b> dan <b>password</b>, lalu tekan <b>Login</b>.<br><span class="small">Satu kode hanya untuk satu perangkat.</span>');
    } else if (kind === 'hilang') {
      bubble('🎟️ Ini voucher dan pesanan yang tersimpan di browser ini:');
      showMyVouchers(false);
    } else if (kind === 'admin') {
      if (SUPPORT_WA) {
        bubble('💬 Tekan tombol di bawah untuk chat admin lewat WhatsApp. Sebutkan kendalamu, dan waktu + nominal pembelian bila soal pembayaran.');
        actions([adminButton()]);
      } else {
        bubble('💬 Nomor admin belum diatur di portal ini. Coba tanyakan langsung ke pengelola hotspot di lokasi.');
      }
    }
  }
  document.querySelectorAll('[data-faq]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      bubble(esc(btn.textContent.trim()), true);
      replyLater(function () { faqAnswer(btn.getAttribute('data-faq')); });
    });
  });
  // Chip FAQ di PC: roda mouse vertikal menggeser chip menyamping dan
  // chip bisa diseret dengan mouse/pena. Di HP swipe sentuh bawaan
  // (touch-action: pan-x) tetap jalan, jadi drag hanya untuk mouse/pena.
  // Seretan yang cukup jauh tidak boleh ikut menekan chip di bawahnya.
  var faqChips = document.querySelector('.faq-chips');
  if (faqChips) {
    faqChips.addEventListener('wheel', function (e) {
      if (faqChips.scrollWidth <= faqChips.clientWidth) return;
      var delta = Math.abs(e.deltaX) > Math.abs(e.deltaY) ? e.deltaX : e.deltaY;
      if (!delta) return;
      if (e.deltaMode === 1) delta *= 16;
      else if (e.deltaMode === 2) delta *= faqChips.clientWidth;
      var max = faqChips.scrollWidth - faqChips.clientWidth;
      if ((delta < 0 && faqChips.scrollLeft <= 0)
          || (delta > 0 && faqChips.scrollLeft >= max)) return;
      e.preventDefault();
      faqChips.scrollLeft += delta;
    }, { passive: false });
    var chipDrag = null, chipClickSuppressed = false;
    faqChips.addEventListener('pointerdown', function (e) {
      if (e.pointerType === 'touch') return;
      chipDrag = { id: e.pointerId, startX: e.clientX, startScroll: faqChips.scrollLeft, moved: false };
    });
    faqChips.addEventListener('pointermove', function (e) {
      if (!chipDrag || e.pointerId !== chipDrag.id) return;
      var dx = e.clientX - chipDrag.startX;
      if (!chipDrag.moved && Math.abs(dx) <= 4) return;
      chipDrag.moved = true;
      faqChips.classList.add('dragging');
      faqChips.scrollLeft = chipDrag.startScroll - dx;
    });
    function endChipDrag(e) {
      if (!chipDrag || e.pointerId !== chipDrag.id) return;
      if (chipDrag.moved) chipClickSuppressed = true;
      chipDrag = null;
      faqChips.classList.remove('dragging');
    }
    faqChips.addEventListener('pointerup', endChipDrag);
    faqChips.addEventListener('pointercancel', endChipDrag);
    faqChips.addEventListener('click', function (e) {
      if (!chipClickSuppressed) return;
      chipClickSuppressed = false;
      e.preventDefault();
      e.stopPropagation();
    }, true);
    faqChips.addEventListener('dragstart', function (e) { e.preventDefault(); });
  }
  function showPackages() {
    if (!PROFILES.length) {
      bubble('Maaf, daftar paket belum bisa dimuat (router mungkin sedang offline).');
      errorActions('router_offline', null);
      return;
    }
    bubble('Silakan pilih paketnya 👇 <span class="small">(atau ketik nomor/nama paket)</span>');
    actions(PROFILES.map(function (p) {
      var label = esc(p.name) + (p.validity ? ' <span class="small">(' + esc(p.validity) + ')</span>' : '');
      return { html: '<span>' + label + '</span><span class="price">' + rupiah(p.price) + '</span>',
               onClick: function (btn) { buy(p, btn); } };
    }));
  }
  function post(data) {
    var body = new URLSearchParams(data);
    body.set('_csrf_token', CSRF);
    return fetch('chat.php', { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (r) { return r.json(); });
  }
  function warnPendingActive(requestedName) {
    bubble('⚠️ Kamu masih punya pesanan <b>' + esc(currentOrder.profile || '') + '</b> yang belum dibayar'
      + (requestedName && requestedName !== currentOrder.profile
          ? ', jadi paket <b>' + esc(requestedName) + '</b> belum dibuatkan pesanan baru' : '')
      + '. Selesaikan atau batalkan dulu pesanan itu ya.');
    actions([
      { html: '🧾 Cek Status', primary: true, onClick: function () { checkStatus(true); } },
      { html: 'Batalkan pesanan', ghost: true, onClick: cancelOrder }
    ]);
  }
  function buy(p, btn) {
    if (currentOrder && !currentOrder.ambiguous && !currentOrder.paidPending) {
      replyLater(function () { warnPendingActive(p.name); });
      return;
    }
    if (currentOrder && currentOrder.ambiguous) {
      replyLater(function () { showAmbiguous(currentOrder, true); });
      return;
    }
    if (btn) btn.disabled = true;
    bubble('Saya pilih paket <b>' + esc(p.name) + '</b> (' + rupiah(p.price) + ')', true);
    withTyping(function () { return post({ action: 'buy', profile: p.name }); }, 600)
      .then(function (res) {
      if (btn) btn.disabled = false;
      if (res.status === 'pending') showOrder(res);
      else if (res.status === 'pending_exists') {
        bubble('⚠️ Kamu masih punya pesanan <b>' + esc(res.profile) + '</b> yang belum dibayar'
          + (res.requested_profile && res.requested_profile !== res.profile
              ? ', jadi paket <b>' + esc(res.requested_profile) + '</b> belum dibuatkan pesanan baru' : '')
          + '. Ini QRIS pesanan sebelumnya:');
        showOrder(res, true);
      } else if (res.status === 'ambiguous_held') showAmbiguous(res, true);
      else if (res.status === 'paid_pending_generate') showPaidPending(res, true);
      else if (res.status === 'success') showVoucher(res);
      else {
        bubble('⚠️ ' + esc(res.message || 'Gagal membuat pesanan.')
          + (res.error_kind === 'gopay_maintenance'
              ? '<br><span class="small">Buka lagi chat ini nanti — kami kabari di sini begitu pembayaran sudah bisa lagi.</span>' : ''));
        errorActions(res.error_kind || 'generic', function () { buy(p, null); });
      }
    }).catch(function () {
      if (btn) btn.disabled = false;
      bubble('⚠️ Koneksi ke server gagal. Periksa wifi/data lalu coba lagi.');
      errorActions('generic', function () { buy(p, null); });
    });
  }
  function stopTimers() {
    if (pollTimer) clearInterval(pollTimer);
    if (tickTimer) clearInterval(tickTimer);
    pollTimer = tickTimer = null;
  }
  function pollingVisible() { return panelOpen && !document.hidden; }
  function startPolling() {
    if (pollTimer) clearInterval(pollTimer);
    pollTimer = setInterval(function () {
      if (pollingVisible()) checkStatus(false);
    }, 4000);
  }
  document.addEventListener('visibilitychange', function () {
    if (pollingVisible() && currentOrder) checkStatus(false);
  });
  window.addEventListener('message', function (e) {
    if (e.data && e.data.type === 'mikhpay-chat-panel') {
      panelOpen = !!e.data.open;
      if (pollingVisible() && currentOrder) checkStatus(false);
    }
  });
  function showOrder(o, existing) {
    stopTimers();
    currentOrder = o;
    saveClaim(o);
    expiresAt = Date.now() + Math.max(0, o.remaining || 0) * 1000;
    var validity = formatValidity(o.validity);
    var html = (existing ? '🧾 <b>Pesanan sebelumnya masih aktif</b>' : '🧾 <b>Pesanan dibuat</b>')
      + '<br>Paket: <b>' + esc(o.profile) + '</b>'
      + (validity ? ' · masa aktif <b>' + esc(validity) + '</b>' : '')
      + '<div class="qr-box">'
      + (o.qr_png ? '<img alt="Kode QRIS untuk pembayaran" src="' + o.qr_png + '">' : '')
      + '<div class="nominal">' + rupiah(o.price) + '</div>'
      + '<div class="small">Bayar tepat nominal di atas (angka terakhir kode unik pesananmu).</div></div>'
      + '<div class="small">Order ID: ' + esc(o.order_id) + '</div>'
      + '⏳ Bayar sebelum <span class="countdown" id="cd">--:--</span> lagi.<br>'
      + '<span class="small">Bayar pakai data seluler atau HP lain — aplikasi bank/e-wallet belum bisa internet lewat wifi ini. '
      + 'Kode voucher muncul otomatis di chat ini begitu pembayaran terverifikasi.</span>';
    bubble(html);
    actions([
      { html: '🔄 Cek status pembayaran', primary: true, onClick: function () { checkStatus(true); } },
      { html: 'Batalkan pesanan', ghost: true, onClick: cancelOrder }
    ]);
    tick();
    tickTimer = setInterval(tick, 1000);
    startPolling();
  }
  function tick() {
    var el = document.getElementById('cd');
    if (!el || !currentOrder) return;
    var s = Math.max(0, Math.ceil((expiresAt - Date.now()) / 1000));
    el.textContent = String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0');
    if (s <= 0 && pollingVisible()) checkStatus(false);
  }
  function showAmbiguous(res, force) {
    saveClaim(res);
    currentOrder = { order_id: res.order_id, claim_token: res.claim_token || claimFor(res.order_id),
      profile: res.profile || '', price: res.price || 0, ambiguous: true };
    if (force || shownFor['amb:' + res.order_id] !== true) {
      shownFor['amb:' + res.order_id] = true;
      bubble('🕵️ <b>Pembayaranmu sedang dicek admin.</b><br>'
        + 'Nominal yang masuk cocok ke lebih dari satu pesanan, jadi voucher belum diterbitkan agar tidak salah kirim. '
        + '<b>Jangan bayar lagi</b> dan jangan buat pesanan baru dulu — admin akan memilih pesanan yang benar, '
        + 'lalu kode voucher muncul di chat ini. Hubungi admin bila ingin dibantu mempercepat.');
      var btns = [];
      var admin = adminButton();
      if (admin) btns.push(admin);
      btns.push({ html: '🔄 Cek lagi', onClick: function () { checkStatus(true); } });
      actions(btns);
    }
    startPolling();
  }
  function showPaidPending(res, force) {
    saveClaim(res);
    currentOrder = { order_id: res.order_id, claim_token: res.claim_token || claimFor(res.order_id),
      profile: res.profile || '', paidPending: true };
    var key = 'pp:' + res.order_id + (res.escalate ? ':esc' : '');
    if (force || shownFor[key] !== true) {
      shownFor[key] = true;
      bubble(res.escalate
        ? '⏳ <b>Pembayaran diterima, voucher masih dibuat.</b><br>Sudah lebih dari 3 menit — router mungkin sedang bermasalah. '
          + 'Kode akan muncul otomatis di chat ini begitu berhasil; hubungi admin dan sebutkan Order ID <b>' + esc(res.order_id) + '</b> bila ingin dibantu.'
        : '✅ <b>Pembayaran diterima, voucher sedang dibuat.</b> Tunggu sebentar ya, kode muncul otomatis di chat ini…');
      var btns = [{ html: '🔄 Cek lagi', primary: true, onClick: function () { checkStatus(true); } }];
      var admin = adminButton();
      if (admin) btns.push(admin);
      actions(btns);
    }
    startPolling();
  }
  function checkStatus(manual) {
    if (!currentOrder) { if (manual) checkStatusManual(); return; }
    if (statusInFlight) return;
    statusInFlight = true;
    var orderId = currentOrder.order_id;
    var statusWork = function () {
      return post({ action: 'status', order_id: orderId, claim_token: claimFor(orderId) });
    };
    // Indikator hanya untuk cek manual; polling otomatis tanpa
    // indikator agar voucher lunas tampil seketika.
    (manual ? withTyping(statusWork, 600) : statusWork())
      .then(function (res) {
        statusInFlight = false;
        if (res.status === 'success') showVoucher(res);
        else if (res.status === 'paid_pending_generate') {
          if (manual && shownFor['pp:' + orderId]) bubble('Vouchernya masih dibuat, tunggu sebentar lagi ya…');
          else showPaidPending(res, false);
        } else if (res.status === 'ambiguous_held') {
          if (manual && shownFor['amb:' + orderId]) bubble('Pembayaranmu masih dicek admin. Jangan bayar lagi ya.');
          else showAmbiguous(res, false);
        }
        else if (res.status === 'cancelled') {
          stopTimers(); currentOrder = null;
          bubble('Pesanan dibatalkan. Mau buat pesanan baru?');
          showPackages();
        } else if (res.status === 'claim_expired') {
          stopTimers(); currentOrder = null; removeClaim(orderId);
          bubble('Pesanan itu sudah lebih dari 30 hari, jadi tidak ditampilkan lagi di chat. Hubungi admin bila masih butuh bantuannya.');
          commandButtons();
        } else if (res.status === 'expired') {
          stopTimers();
          var wasAmbiguous = currentOrder && currentOrder.ambiguous;
          currentOrder = null;
          if (shownFor['exp:' + orderId] !== true) {
            shownFor['exp:' + orderId] = true;
            bubble('⌛ Waktu pembayaran habis. Kalau kamu sudah terlanjur bayar, tekan <b>Cek lagi</b>; kalau belum, buat pesanan baru.');
            actions([
              { html: '🔄 Cek lagi', onClick: function () {
                  currentOrder = { order_id: orderId, claim_token: claimFor(orderId) };
                  checkStatus(true);
                } },
              { html: '📦 Buat pesanan baru', primary: true, onClick: showPackages }
            ]);
          } else if (manual) {
            bubble(wasAmbiguous
              ? 'Pembayaranmu masih dicek admin. Jangan bayar lagi ya.'
              : 'Masih belum terdeteksi pembayaran untuk pesanan itu. Kalau kamu sudah bayar, hubungi admin dan sebutkan waktu + nominalnya.');
            var admin = adminButton();
            if (admin) actions([admin]);
          }
        } else if (manual) {
          if (currentOrder && currentOrder.ambiguous) {
            bubble('Pembayaranmu masih dicek admin. Jangan bayar lagi ya.');
          } else {
            bubble('Pembayaran belum terdeteksi. Pastikan nominalnya persis ' + rupiah(currentOrder ? currentOrder.price : 0) + ', lalu cek lagi sebentar.');
          }
        }
      })
      .catch(function () { statusInFlight = false; if (manual) bubble('⚠️ Gagal mengecek status. Coba lagi sebentar.'); });
  }
  function checkStatusManual() {
    if (currentOrder) { checkStatus(true); return; }
    if (lastVoucher) {
      bubble('Pesanan terakhirmu sudah lunas dan kodenya sudah tampil di atas. Ini daftar voucher/pesananmu:');
    }
    showMyVouchers(false);
  }
  function cancelOrder() {
    if (!currentOrder) {
      replyLater(function () {
        bubble(lastVoucher
          ? 'Pesanan terakhirmu sudah lunas dan vouchernya sudah terbit, jadi tidak ada yang bisa dibatalkan.'
          : 'Tidak ada pesanan aktif yang bisa dibatalkan.');
        commandButtons();
      });
      return;
    }
    if (currentOrder.ambiguous) {
      replyLater(function () {
        bubble('Pesanan ini sedang dicek admin karena pembayarannya ambigu, jadi tidak bisa dibatalkan dari sini. Jangan bayar lagi ya.');
        var admin = adminButton();
        if (admin) actions([admin]);
      });
      return;
    }
    var id = currentOrder.order_id;
    withTyping(function () {
      return post({ action: 'cancel', order_id: id, claim_token: claimFor(id) });
    }, 600).then(function (res) {
      if (res.status === 'ambiguous_held') { showAmbiguous(res, true); return; }
      if (res.status === 'already_success') {
        bubble('⚠️ ' + esc(res.message || 'Pesanan sudah lunas.'));
        checkStatus(true);
        return;
      }
      if (res.status === 'error') {
        bubble('⚠️ ' + esc(res.message || 'Gagal membatalkan.'));
        errorActions(res.error_kind || 'generic', cancelOrder);
        return;
      }
      stopTimers(); currentOrder = null;
      bubble('Pesanan dibatalkan. Silakan pilih paket untuk pesanan baru.');
      showPackages();
    }).catch(function () { bubble('⚠️ Gagal membatalkan. Coba lagi.'); });
  }
  function writePortalHistory(v) {
    // Samakan dengan riwayat lokal portal (Voucher Terakhir Anda).
    try {
      var history = JSON.parse(localStorage.getItem('mikhtrans_purchase_history') || '[]');
      if (!Array.isArray(history)) history = [];
      if (!history.some(function (item) { return item.order_id === v.order_id; })) {
        history.unshift({
          order_id: v.order_id || '', username: v.username,
          password: v.password || v.username, profile: v.profile || '',
          price: v.price || 0, validity: v.validity || '',
          login_url: DNSNAME ? 'http://' + DNSNAME + '/login?username='
            + encodeURIComponent(v.username) + '&password=' + encodeURIComponent(v.password || v.username) : '',
          date: new Date().toLocaleString('id-ID')
        });
        localStorage.setItem('mikhtrans_purchase_history', JSON.stringify(history.slice(0, 5)));
      }
    } catch (e) {}
  }
  function copyButton(code) {
    return {
      html: '📋 Salin kode voucher', primary: true,
      onClick: function (btn) {
        function done() { btn.textContent = '✅ Kode tersalin'; }
        if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(code).then(done, done);
        else {
          var t = document.createElement('textarea');
          t.value = code; t.style.position = 'fixed'; t.style.opacity = '0';
          document.body.appendChild(t); t.select();
          try { document.execCommand('copy'); } catch (e) {}
          document.body.removeChild(t); done();
        }
      }
    };
  }
  function showVoucher(v) {
    stopTimers(); currentOrder = null; lastVoucher = v;
    saveClaim(v);
    writePortalHistory(v);
    var code = v.username;
    var validity = formatValidity(v.validity);
    bubble('🎉 <b>Pembayaran berhasil!</b><br>Paket <b>' + esc(v.profile) + '</b>'
      + (validity ? ' · masa aktif <b>' + esc(validity) + '</b>' : '')
      + '<div class="voucher-code">' + esc(code) + '</div>'
      + '<span class="small">Masukkan kode ini sebagai username &amp; password di halaman login hotspot.</span>');
    var btns = [copyButton(code)];
    if (DNSNAME) btns.push({ html: '🔗 Hubungkan sekarang', href: 'http://' + DNSNAME + '/login?username='
      + encodeURIComponent(code) + '&password=' + encodeURIComponent(v.password || code) });
    // Beli lagi TIDAK menghapus klaim: voucher ini tetap bisa dipulihkan
    // dari Voucher Saya walau pesanan berikutnya batal/tidak jadi.
    btns.push({ html: '📦 Beli lagi', ghost: true, onClick: showPackages });
    btns.push({ html: '🎟️ Voucher Saya', ghost: true, onClick: function () { showMyVouchers(false); } });
    actions(btns);
    if (BOT_WA_URL || BOT_TG_URL) {
      bubble('🔔 Chat web tidak bisa mengirim pengingat sebelum voucher habis. '
        + 'Kalau mau diingatkan, beli lewat bot dan aktifkan <b>Ingatkan Saya</b> di sana:');
      var botBtns = [];
      if (BOT_WA_URL) botBtns.push({ html: '💬 Bot WhatsApp', href: BOT_WA_URL, blank: true });
      if (BOT_TG_URL) botBtns.push({ html: '✈️ Bot Telegram', href: BOT_TG_URL, blank: true });
      actions(botBtns);
    }
  }
  function showMyVouchers(resendOnly) {
    withTyping(function () {
      return post({ action: 'vouchers', claims: JSON.stringify(loadClaims()) });
    }, 600).then(function (res) {
      var orders = (res && res.orders) || [];
      orders.forEach(saveClaim);
      if (resendOnly) {
        var paid = orders.filter(function (o) { return o.status === 'success'; })[0];
        if (paid) { bubble('Ini kode voucher lunas terakhirmu:'); showVoucher(paid); return; }
        bubble('Belum ada voucher lunas yang bisa dikirim ulang dari browser ini.');
        commandButtons();
        return;
      }
      if (!orders.length) {
        bubble('Belum ada voucher atau pesanan yang tersimpan di browser ini. '
          + 'Kalau kamu membeli dari HP/browser lain, kodenya tidak tampil di sini — hubungi admin dan sebutkan waktu + nominal pembelian.');
        commandButtons();
        return;
      }
      bubble('🎟️ <b>Voucher &amp; pesananmu</b> (terbaru di atas):');
      orders.forEach(function (o) {
        if (o.status === 'success') {
          bubble('✅ <b>' + esc(o.profile) + '</b> — lunas'
            + '<div class="voucher-code">' + esc(o.username) + '</div>');
          var btns = [copyButton(o.username)];
          if (DNSNAME) btns.push({ html: '🔗 Hubungkan', href: 'http://' + DNSNAME + '/login?username='
            + encodeURIComponent(o.username) + '&password=' + encodeURIComponent(o.password || o.username) });
          actions(btns);
        } else if (o.status === 'pending') {
          bubble('⏳ <b>' + esc(o.profile) + '</b> — belum dibayar, nominal ' + rupiah(o.price) + '.');
          actions([
            { html: '🧾 Cek Status', primary: true, onClick: function () { showOrder(o, true); } },
            { html: 'Batalkan pesanan', ghost: true, onClick: function () {
                currentOrder = o; cancelOrder();
              } }
          ]);
        } else if (o.status === 'ambiguous_held') {
          bubble('🕵️ <b>' + esc(o.profile) + '</b> — pembayaran sedang dicek admin. Jangan bayar lagi.');
          var ambBtns = [{ html: '🔄 Cek lagi', onClick: function () {
            currentOrder = { order_id: o.order_id, claim_token: o.claim_token, ambiguous: true };
            checkStatus(true);
          } }];
          var admin1 = adminButton();
          if (admin1) ambBtns.unshift(admin1);
          actions(ambBtns);
        } else if (o.status === 'paid_pending_generate') {
          bubble('✅ <b>' + esc(o.profile) + '</b> — pembayaran diterima, voucher sedang dibuat.');
          actions([{ html: '🔄 Cek lagi', primary: true, onClick: function () {
            currentOrder = { order_id: o.order_id, claim_token: o.claim_token, paidPending: true };
            checkStatus(true);
          } }]);
        } else if (o.status === 'expired') {
          bubble('⌛ <b>' + esc(o.profile || 'Pesanan') + '</b> — waktu pembayaran habis.');
          actions([{ html: '📦 Buat pesanan baru', primary: true, onClick: showPackages }]);
        } else if (o.status === 'cancelled') {
          bubble('🚫 <b>' + esc(o.profile || 'Pesanan') + '</b> — dibatalkan.');
        }
      });
    }).catch(function () {
      bubble('⚠️ Gagal memuat voucher saya. Coba lagi sebentar.');
      errorActions('generic', function () { showMyVouchers(resendOnly); });
    });
  }

  document.getElementById('composer').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var input = document.getElementById('chatInput');
    var text = input.value.trim();
    if (!text) return;
    input.value = '';
    bubble(esc(text), true);
    var t = text.toLowerCase().replace(/\s+/g, ' ');
    var handleText = function () {
    // Perintah persis didahulukan agar tidak tertukar nama paket.
    if (/^(ya|stop)$/.test(t)) {
      bubble('🔔 Chat web tidak bisa mengirim pengingat (tidak ada notifikasi push di sini), '
        + 'jadi <b>YA</b>/<b>STOP</b> tidak berlaku di chat ini.'
        + ((BOT_WA_URL || BOT_TG_URL)
            ? ' Pengingat voucher mau habis tersedia di bot — beli lewat bot lalu aktifkan <b>Ingatkan Saya</b>.'
            : ''));
      var botBtns = [];
      if (BOT_WA_URL) botBtns.push({ html: '💬 Bot WhatsApp', href: BOT_WA_URL, blank: true });
      if (BOT_TG_URL) botBtns.push({ html: '✈️ Bot Telegram', href: BOT_TG_URL, blank: true });
      if (botBtns.length) actions(botBtns); else commandButtons();
      return;
    }
    if (/^(kirim ulang|kirimkan ulang|resend)$/.test(t)) { showMyVouchers(true); return; }
    if (/^(voucher saya|voucherku|kode saya)$/.test(t)) { showMyVouchers(false); return; }
    if (/^(bantuan|help|perintah|tolong)$/.test(t)) { showHelp(); return; }
    if (/^(status|cek status|cek|sudah bayar)$/.test(t)) { checkStatusManual(); return; }
    if (/^(batal|cancel)$/.test(t)) { cancelOrder(); return; }
    if (/^(paket|menu|mulai|start|beli)$/.test(t)) { showPackages(); return; }
    if (/^(hubungi admin|admin|kontak admin)$/.test(t)) { faqAnswer('admin'); return; }
    // Nomor pilihan ala bot: 1, 2, ... sesuai daftar paket.
    if (/^\d{1,2}$/.test(t)) {
      var byNumber = PROFILES[parseInt(t, 10) - 1];
      if (byNumber) { buy(byNumber, null); return; }
      bubble('Nomor paketnya tidak ada. Ini daftar paketnya:');
      showPackages();
      return;
    }
    // "beli <paket>" / nama paket persis: langsung pesan.
    var wanted = t.replace(/^(beli|pesan|order)\s+/, '');
    var exact = PROFILES.filter(function (p) { return p.name.toLowerCase() === wanted; })[0];
    if (exact) { buy(exact, null); return; }
    if (/harga|tarif|berapa/.test(t)) { faqAnswer('harga'); return; }
    if (/cara login|login|masuk|hubungkan|sambung/.test(t) && !currentOrder) { faqAnswer('login'); return; }
    if (/hilang|lupa|tidak muncul|belum muncul/.test(t)) { faqAnswer('hilang'); return; }
    if (/admin|kontak|whatsapp|\bwa\b/.test(t)) { faqAnswer('admin'); return; }
    if (/status|cek|sudah bayar/.test(t)) { checkStatusManual(); return; }
    if (/batal/.test(t)) { cancelOrder(); return; }
    // Potongan nama paket: minta konfirmasi, jangan langsung memesan
    // (rawan salah paket). Satu kandidat pun dikonfirmasi dulu.
    if (wanted.length >= 3) {
      var partial = PROFILES.filter(function (p) {
        return p.name.toLowerCase().indexOf(wanted) !== -1;
      });
      if (partial.length) {
        bubble('Maksudmu paket yang mana? Tekan untuk konfirmasi pembelian:');
        actions(partial.map(function (p) {
          return { html: '<span>✅ Ya, beli ' + esc(p.name) + '</span><span class="price">' + rupiah(p.price) + '</span>',
                   onClick: function (btn) { buy(p, btn); } };
        }).concat([{ html: '📦 Lihat semua paket', ghost: true, onClick: showPackages }]));
        return;
      }
    }
    bubble('Maaf, saya belum paham. Ini perintah yang bisa kamu pakai:');
    showHelp();
    };
    // Perintah yang langsung memicu request (beli/status/batal/voucher
    // saya) sudah menampilkan indikator selama request berjalan, jadi
    // tidak ditunda lagi di sini. Balasan lokal ditunda sesaat dengan
    // indikator mengetik agar terasa seperti bot WhatsApp/Telegram.
    var leadsAsync = /^(kirim ulang|kirimkan ulang|resend|voucher saya|voucherku|kode saya|status|cek status|cek|sudah bayar|batal|cancel)$/.test(t)
      || (/^\d{1,2}$/.test(t) && !!PROFILES[parseInt(t, 10) - 1])
      || PROFILES.some(function (p) {
           return p.name.toLowerCase() === t.replace(/^(beli|pesan|order)\s+/, '');
         });
    if (leadsAsync) handleText(); else replyLater(handleText);
  });

  function afterRecovery(preselected) {
    if (!preselected) return;
    if (currentOrder) {
      bubble('Paket <b>' + esc(preselected.name) + '</b> yang kamu pilih dari portal belum dibuatkan pesanan '
        + 'karena pesanan di atas masih berjalan. Selesaikan atau batalkan dulu ya.');
      return;
    }
    bubble('Kamu tadi memilih paket <b>' + esc(preselected.name) + '</b> (' + rupiah(preselected.price) + ') dari portal.');
    actions([
      { html: '✅ Beli paket ' + esc(preselected.name), primary: true,
        onClick: function (btn) { buy(preselected, btn); } },
      { html: '📦 Lihat paket lain', ghost: true, onClick: showPackages }
    ]);
  }

  bubble('Halo! 👋 Selamat datang di <b>' + esc(<?= json_encode((string)$portal_title) ?>) + '</b>. '
    + 'Di sini kamu bisa beli voucher wifi langsung lewat chat, tanpa login. '
    + 'Pilih paket, bayar QRIS, kode voucher muncul di chat ini.');
  if (GOPAY_RECOVERED) {
    bubble('✅ <b>Pembayaran QRIS sudah bisa lagi!</b> Maaf atas gangguannya — '
      + 'pembayaran otomatis tadi sempat pemeliharaan dan sekarang sudah aktif kembali.');
  }
  var preselected = PROFILES.filter(function (p) { return p.name === PRESELECTED; })[0] || null;
  if (INITIAL_ORDER && INITIAL_ORDER.status === 'ambiguous_held') {
    showAmbiguous(INITIAL_ORDER, true);
    afterRecovery(preselected);
  } else if (INITIAL_ORDER) {
    bubble('Kamu punya pesanan yang belum dibayar, ini QRIS-nya:');
    showOrder(INITIAL_ORDER, true);
    afterRecovery(preselected);
  } else if (INITIAL_STATUS) {
    // Pemulihan sesi dulu (lunas/dibuat/ambigu), paket terpilih sesudahnya.
    if (INITIAL_STATUS.status === 'success') {
      bubble('Pembayaran pesanan terakhirmu sudah berhasil, ini vouchernya:');
      showVoucher(INITIAL_STATUS);
    } else if (INITIAL_STATUS.status === 'paid_pending_generate') {
      showPaidPending(INITIAL_STATUS, true);
    } else if (INITIAL_STATUS.status === 'ambiguous_held') {
      showAmbiguous(INITIAL_STATUS, true);
    }
    afterRecovery(preselected);
  } else {
    // Cookie sesi captive portal gampang hilang: pulihkan lewat token
    // klaim localStorage (beberapa pesanan) sebelum menawarkan paket,
    // termasuk bila datang dengan ?paket= dari portal.
    var claims = loadClaims();
    if (claims.length) {
      withTyping(function () {
        return post({ action: 'vouchers', claims: JSON.stringify(claims) });
      }, 600).then(function (res) {
        var orders = (res && res.orders) || [];
        orders.forEach(saveClaim);
        var active = orders.filter(function (o) {
          return ['pending', 'ambiguous_held', 'paid_pending_generate'].indexOf(o.status) !== -1;
        })[0];
        var paid = orders.filter(function (o) { return o.status === 'success'; })[0];
        if (active && active.status === 'pending') {
          bubble('Kamu punya pesanan yang belum dibayar, ini QRIS-nya:');
          showOrder(active, true);
        } else if (active && active.status === 'ambiguous_held') {
          showAmbiguous(active, true);
        } else if (active && active.status === 'paid_pending_generate') {
          showPaidPending(active, true);
        } else if (paid) {
          bubble('Pembayaran pesanan terakhirmu sudah berhasil, ini vouchernya:');
          showVoucher(paid);
        }
        if (preselected) afterRecovery(preselected);
        else if (!active && !paid) showPackages();
      }).catch(function () {
        if (preselected) buy(preselected, null); else showPackages();
      });
    } else if (preselected) buy(preselected, null);
    // Daftar paket sambutan: jangan geser sapaan pembuka ke atas.
    else replyLater(function () { suppressReplyScroll = true; showPackages(); });
  }
})();
</script>
</body>
</html>
