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
if (!isset($dbSettings) || !($dbSettings instanceof \App\Models\AppSettings)) {
    $dbSettings = new \App\Models\AppSettings();
}

define('MIKHPAY_CHAT_ORDER_TTL', 900); // 15 menit, sama dengan bot Telegram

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

function mikhpay_chat_cancel($trans) {
    if (($trans['status'] ?? '') !== 'pending') return false;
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
            'validity' => (string)($trans['validity'] ?? '')];
    }
    if ($status === 'paid_pending_generate' || ($status === 'settlement' && empty($trans['username']))) {
        return ['status' => 'paid_pending_generate', 'order_id' => (string)$trans['order_id']];
    }
    if ($status === 'cancelled') return ['status' => 'cancelled'];
    if ($status === 'pending') {
        if ($created > 0 && (time() - $created) >= MIKHPAY_CHAT_ORDER_TTL) return ['status' => 'expired'];
        return mikhpay_chat_order_payload($trans);
    }
    return ['status' => 'pending', 'remaining' => max(0, $created + MIKHPAY_CHAT_ORDER_TTL - time())];
}

// --- Endpoint JSON -------------------------------------------------------
$action = $_POST['action'] ?? ($_GET['action'] ?? '');

if ($action === 'buy' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid()) {
        mikhpay_chat_json(['status' => 'error', 'message' => 'Sesi halaman kedaluwarsa. Muat ulang halaman lalu coba lagi.'], 403);
    }
    $profile = trim((string)($_POST['profile'] ?? ''));
    if ($profile === '' || strlen($profile) > 100) {
        mikhpay_chat_json(['status' => 'error', 'message' => 'Paket tidak valid.'], 422);
    }
    $existing = mikhpay_webchat_pending_order(session_id());
    if ($existing && (time() - (int)($existing['created_at'] ?? 0)) >= MIKHPAY_CHAT_ORDER_TTL) {
        // Pesanan lama sudah lewat batas bayar: tutup agar pesanan baru
        // tidak terus mengembalikan QRIS kedaluwarsa yang sama.
        mikhpay_chat_cancel($existing);
        $existing = null;
    }
    if (!$existing) {
        if (isset($_SESSION['chat_last_checkout']) && (time() - (int)$_SESSION['chat_last_checkout'] < 10)) {
            mikhpay_chat_json(['status' => 'error', 'message' => 'Harap tunggu 10 detik sebelum membuat pesanan baru.'], 429);
        }
        $_SESSION['chat_last_checkout'] = time();
    }
    list($trans, $error) = mikhpay_tg_create_order('', '', $profile, session_id());
    if (!$trans) {
        mikhpay_chat_json(['status' => 'error', 'message' => $error !== '' ? $error : 'Gagal membuat pesanan. Coba lagi nanti.']);
    }
    mikhpay_chat_ensure_claim($trans);
    mikhpay_chat_json(mikhpay_chat_order_payload($trans));
}

if ($action === 'cancel' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid()) {
        mikhpay_chat_json(['status' => 'error', 'message' => 'Sesi halaman kedaluwarsa. Muat ulang halaman.'], 403);
    }
    $trans = mikhpay_chat_find_owned($_POST['order_id'] ?? '', $_POST['claim_token'] ?? '');
    if ($trans) mikhpay_chat_cancel($trans);
    mikhpay_chat_json(['status' => 'cancelled']);
}

if ($action === 'status') {
    $trans = mikhpay_chat_find_owned($_GET['order_id'] ?? '', $_GET['claim_token'] ?? '');
    if (!$trans) {
        // Bukan pemilik / tidak ditemukan: jangan bocorkan status apa pun.
        mikhpay_chat_json(['status' => 'pending']);
    }
    // Picu cek GoBiz langsung seperti polling portal (cooldown 5 detik).
    $created = (int)($trans['created_at'] ?? 0);
    if (($trans['status'] ?? '') === 'pending' && ($created === 0 || (time() - $created) <= 1800)) {
        try {
            if ($dbSettings->get('gopay_sync_enabled', false) && !empty($dbSettings->get('gopay_access_token', ''))) {
                $lastSync = (int)$dbSettings->get('gopay_last_sync', 0);
                if ((time() - $lastSync) >= 5) {
                    (new \App\Services\GoPayMerchantService())->syncPendingOrders();
                    $fresh = mikhpay_chat_find_owned($trans['order_id'], $_GET['claim_token'] ?? '');
                    if ($fresh) $trans = $fresh;
                }
            }
        } catch (\Throwable $e) {
            // Polling tetap dijawab dari berkas transaksi.
        }
    }
    $status = (string)($trans['status'] ?? 'pending');
    if ($status === 'settlement' && !empty($trans['username'])) {
        mikhpay_chat_json([
            'status' => 'success',
            'username' => (string)$trans['username'],
            'password' => (string)($trans['password'] ?? $trans['username']),
            'profile' => (string)($trans['profile'] ?? ''),
            'price' => (int)($trans['price'] ?? 0),
            'validity' => (string)($trans['validity'] ?? ''),
        ]);
    }
    if ($status === 'paid_pending_generate' || ($status === 'settlement' && empty($trans['username']))) {
        mikhpay_chat_json(['status' => 'paid_pending_generate']);
    }
    if ($status === 'cancelled') {
        mikhpay_chat_json(['status' => 'cancelled']);
    }
    if ($status === 'pending' && $created > 0 && (time() - $created) >= MIKHPAY_CHAT_ORDER_TTL) {
        mikhpay_chat_json(['status' => 'expired']);
    }
    mikhpay_chat_json(['status' => 'pending', 'remaining' => max(0, $created + MIKHPAY_CHAT_ORDER_TTL - time())]);
}

// --- Halaman chat --------------------------------------------------------
$portal_title = $dbSettings->get('portal_title', 'MikhPay');
$portal_accent = $dbSettings->get('portal_accent_color', '#17966D');
if (!preg_match('/^#[0-9a-fA-F]{3,8}$/', (string)$portal_accent)) $portal_accent = '#17966D';
$support_wa = preg_replace('/[^0-9]/', '', (string)$dbSettings->get('portal_support_wa', ''));
if (strpos($support_wa, '08') === 0) $support_wa = '62' . substr($support_wa, 1);
$profiles = mikhpay_tg_profiles();
$pending = mikhpay_webchat_pending_order(session_id());
if ($pending && (time() - (int)($pending['created_at'] ?? 0)) >= MIKHPAY_CHAT_ORDER_TTL) {
    $pending = null; // kedaluwarsa: tampilkan paket, pesanan baru menutup yang lama
}
$latest = $pending ?: mikhpay_webchat_latest_order(session_id());
$initial_status = null;
if ($latest && !$pending) {
    // Pesanan terakhir sesi ini sudah lunas/dibuat: pulihkan vouchernya,
    // jangan ulangi penawaran paket (bug uji captive portal 2026-12-25).
    $age = time() - (int)($latest['paid_at'] ?? $latest['created_at'] ?? 0);
    if (in_array($latest['status'] ?? '', ['settlement', 'paid_pending_generate'], true) && $age <= 30 * 86400) {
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
$initial_order = $pending ? mikhpay_chat_order_payload($pending) : null;
$initial_voucher = ($initial_status && ($initial_status['status'] ?? '') === 'success') ? $initial_status : null;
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
  .faq-chips { display: flex; gap: 8px; padding: 8px 12px 2px; overflow-x: auto; overscroll-behavior-x: contain; touch-action: pan-x; background: #f7faf8; scrollbar-width: none; flex: none; }
  .faq-chips::-webkit-scrollbar { display: none; }
  .faq-chips button { flex: none; min-height: 40px; padding: 8px 14px; border-radius: 20px; border: 1.5px solid #c8d4cc; background: #fff; color: #0f5132; font-size: 13.5px; font-weight: 600; cursor: pointer; }
  form.composer { display: flex; gap: 8px; padding: 10px 12px calc(16px + env(safe-area-inset-bottom, 0px)); background: #fff; border-top: 1px solid #dde6e0; flex: none; position: sticky; bottom: 0; }
  form.composer input { flex: 1; min-width: 0; min-height: 48px; padding: 11px 14px; border: 1.5px solid #c8d4cc; border-radius: 24px; font-size: 16px; }
  form.composer button { min-height: 48px; min-width: 72px; padding: 0 18px; border: 0; border-radius: 24px; background: <?= $portal_accent ?>; color: #fff; font-size: 15px; font-weight: 700; cursor: pointer; }
  button:focus-visible, a:focus-visible, input:focus-visible { outline: 3px solid #f2b705; outline-offset: 2px; }
  @media (prefers-reduced-motion: reduce) { * { scroll-behavior: auto !important; } }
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
  var INITIAL_VOUCHER = <?= json_encode($initial_voucher) ?>;
  var PRESELECTED = <?= json_encode(trim((string)($_GET['paket'] ?? ''))) ?>;
  var SUPPORT_WA = <?= json_encode(strlen($support_wa) >= 9 ? $support_wa : '') ?>;
  var DNSNAME = <?= json_encode($dnsname) ?>;
  var box = document.getElementById('messages');
  // Captive portal: cegah pull-to-refresh tanpa membatasi scroll chat.
  // Geseran di luar area pesan (dan di luar baris FAQ yang digeser
  // mendatar) ditahan; di dalam area pesan scroll bebas sampai pesan
  // paling atas, hanya tarikan ke bawah saat sudah di paling atas yang
  // ditahan supaya tidak jadi pull-to-refresh. Tombol dan input tetap
  // menerima tap/ketik karena yang dicegah hanya touchmove.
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
  // Scrollbar custom yang bisa ditekan/digeser jari: thumb di-drag,
  // tap di track melompat ke posisi itu, posisi thumb selalu sinkron
  // dengan scroll biasa. Pointer Events dipakai agar sentuh dan mouse
  // satu jalur; touch-action:none di CSS mencegah browser mengambil
  // alih gerakan jadi scroll/pull-to-refresh.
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
  box.addEventListener('load', queueSync, true); // gambar QRIS selesai dimuat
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
      ? e.clientY - rect.top          // tekan thumb: geser dari titik pegang
      : rect.height / 2;              // tap track: lompat, thumb berpusat di jari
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
  var currentOrder = null, pollTimer = null, tickTimer = null, expiresAt = 0;
  var CLAIM_KEY = 'mikhpay_chat_claim';
  function saveClaim(o) {
    try { if (o && o.order_id && o.claim_token) localStorage.setItem(CLAIM_KEY, JSON.stringify({order_id: o.order_id, claim_token: o.claim_token})); } catch (e) {}
  }
  function loadClaim() {
    try { return JSON.parse(localStorage.getItem(CLAIM_KEY) || 'null'); } catch (e) { return null; }
  }
  function clearClaim() { try { localStorage.removeItem(CLAIM_KEY); } catch (e) {} }

  function esc(s) { var d = document.createElement('div'); d.textContent = String(s == null ? '' : s); return d.innerHTML; }
  function rupiah(n) { return 'Rp ' + Number(n || 0).toLocaleString('id-ID'); }
  function scrollDown() { box.scrollTop = box.scrollHeight; }
  function bubble(html, me) {
    var d = document.createElement('div');
    d.className = 'bubble ' + (me ? 'me' : 'bot');
    d.innerHTML = html;
    box.appendChild(d); scrollDown();
    return d;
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
    box.appendChild(wrap); scrollDown();
    return wrap;
  }
  function faqAnswer(kind) {
    if (kind === 'harga') {
      if (!PROFILES.length) { bubble('Daftar harga belum bisa dimuat (router mungkin sedang offline). Coba lagi nanti atau hubungi admin.'); return; }
      bubble('💰 <b>Harga paket:</b><br>' + PROFILES.map(function (p) {
        return '• <b>' + esc(p.name) + '</b>' + (p.validity ? ' (' + esc(p.validity) + ')' : '') + ' — ' + rupiah(p.price);
      }).join('<br>') + '<br><span class="small">Tekan tombol paket di bawah untuk membeli.</span>');
      showPackages();
    } else if (kind === 'login') {
      bubble('🔑 <b>Cara login voucher:</b><br>1. Sambungkan HP ke wifi hotspot ini.<br>2. Halaman login akan muncul (kalau tidak, buka browser dan kunjungi situs apa saja).<br>3. Masukkan kode voucher sebagai <b>username</b> dan <b>password</b>, lalu tekan <b>Login</b>.<br><span class="small">Satu kode hanya untuk satu perangkat.</span>');
    } else if (kind === 'hilang') {
      bubble('🎟️ <b>Voucher hilang / lupa kode?</b><br>Buka lagi chat ini dari HP dan browser yang sama — voucher pesanan terakhirmu yang sudah lunas akan tampil kembali otomatis.<br>Kalau tetap tidak tampil, hubungi admin dan sebutkan waktu pembelian serta nominal yang kamu bayar agar bisa dicek.');
      if (SUPPORT_WA) actions([{ html: '💬 Hubungi admin (WhatsApp)', href: 'https://wa.me/' + SUPPORT_WA, blank: true }]);
    } else if (kind === 'admin') {
      if (SUPPORT_WA) {
        bubble('💬 Tekan tombol di bawah untuk chat admin lewat WhatsApp. Sebutkan kendalamu, dan waktu + nominal pembelian bila soal pembayaran.');
        actions([{ html: '💬 Hubungi admin (WhatsApp)', href: 'https://wa.me/' + SUPPORT_WA, blank: true }]);
      } else {
        bubble('💬 Nomor admin belum diatur di portal ini. Coba tanyakan langsung ke pengelola hotspot di lokasi.');
      }
    }
  }
  document.querySelectorAll('[data-faq]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      bubble(esc(btn.textContent.trim()), true);
      faqAnswer(btn.getAttribute('data-faq'));
    });
  });
  function helpButtons() {
    var b = [{ html: '📦 Lihat paket', onClick: showPackages }];
    if (SUPPORT_WA) b.push({ html: '💬 Hubungi admin (WhatsApp)', href: 'https://wa.me/' + SUPPORT_WA, blank: true });
    actions(b);
  }
  function showPackages() {
    if (!PROFILES.length) {
      bubble('Maaf, daftar paket belum bisa dimuat (router mungkin sedang offline). Coba lagi nanti atau hubungi admin.');
      helpButtons(); return;
    }
    bubble('Silakan pilih paketnya 👇');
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
  function buy(p, btn) {
    if (btn) btn.disabled = true;
    bubble('Saya pilih paket <b>' + esc(p.name) + '</b> (' + rupiah(p.price) + ')', true);
    post({ action: 'buy', profile: p.name }).then(function (res) {
      if (btn) btn.disabled = false;
      if (res.status === 'pending') showOrder(res);
      else { bubble('⚠️ ' + esc(res.message || 'Gagal membuat pesanan.')); helpButtons(); }
    }).catch(function () {
      if (btn) btn.disabled = false;
      bubble('⚠️ Koneksi ke server gagal. Periksa wifi/data lalu coba lagi.');
      helpButtons();
    });
  }
  function stopTimers() {
    if (pollTimer) clearInterval(pollTimer);
    if (tickTimer) clearInterval(tickTimer);
    pollTimer = tickTimer = null;
  }
  function showOrder(o) {
    stopTimers();
    currentOrder = o;
    saveClaim(o);
    expiresAt = Date.now() + Math.max(0, o.remaining || 0) * 1000;
    var html = '🧾 <b>Pesanan dibuat</b><br>Paket: <b>' + esc(o.profile) + '</b>'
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
    pollTimer = setInterval(function () { checkStatus(false); }, 4000);
  }
  function tick() {
    var el = document.getElementById('cd');
    if (!el) return;
    var s = Math.max(0, Math.ceil((expiresAt - Date.now()) / 1000));
    el.textContent = String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0');
    if (s <= 0) checkStatus(false);
  }
  function checkStatus(manual) {
    if (!currentOrder) { if (manual) bubble('Belum ada pesanan aktif. Pilih paket dulu ya.'); return; }
    fetch('chat.php?action=status&order_id=' + encodeURIComponent(currentOrder.order_id) + '&claim_token=' + encodeURIComponent((loadClaim() || {}).claim_token || currentOrder.claim_token || ''), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (res.status === 'success') showVoucher(res);
        else if (res.status === 'paid_pending_generate') {
          if (manual) bubble('✅ Pembayaran diterima, voucher sedang dibuat. Tunggu sebentar ya…');
        } else if (res.status === 'cancelled') {
          stopTimers(); currentOrder = null;
          bubble('Pesanan dibatalkan. Mau buat pesanan baru?');
          showPackages();
        } else if (res.status === 'expired') {
          stopTimers();
          bubble('⌛ Waktu pembayaran habis. Kalau kamu sudah terlanjur bayar, tekan <b>Cek lagi</b>; kalau belum, buat pesanan baru.');
          actions([
            { html: '🔄 Cek lagi', onClick: function () { checkStatus(true); } },
            { html: '📦 Buat pesanan baru', primary: true, onClick: function () { currentOrder = null; showPackages(); } }
          ]);
        } else if (manual) {
          bubble('Pembayaran belum terdeteksi. Pastikan nominalnya persis ' + rupiah(currentOrder.price) + ', lalu cek lagi sebentar.');
        }
      })
      .catch(function () { if (manual) bubble('⚠️ Gagal mengecek status. Coba lagi sebentar.'); });
  }
  function cancelOrder() {
    if (!currentOrder) return;
    var id = currentOrder.order_id;
    post({ action: 'cancel', order_id: id, claim_token: (loadClaim() || {}).claim_token || '' }).then(function () {
      stopTimers(); currentOrder = null;
      bubble('Pesanan dibatalkan. Silakan pilih paket untuk pesanan baru.');
      showPackages();
    }).catch(function () { bubble('⚠️ Gagal membatalkan. Coba lagi.'); });
  }
  function showVoucher(v) {
    stopTimers(); currentOrder = null;
    var code = v.username;
    bubble('🎉 <b>Pembayaran berhasil!</b><br>Paket <b>' + esc(v.profile) + '</b>'
      + '<div class="voucher-code">' + esc(code) + '</div>'
      + '<span class="small">Masukkan kode ini sebagai username &amp; password di halaman login hotspot.</span>');
    var btns = [{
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
    }];
    if (DNSNAME) btns.push({ html: '🔗 Hubungkan sekarang', href: 'http://' + DNSNAME + '/login?username='
      + encodeURIComponent(code) + '&password=' + encodeURIComponent(v.password || code) });
    btns.push({ html: '📦 Beli lagi', ghost: true, onClick: function () { clearClaim(); showPackages(); } });
    actions(btns);
  }

  document.getElementById('composer').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var input = document.getElementById('chatInput');
    var text = input.value.trim();
    if (!text) return;
    input.value = '';
    bubble(esc(text), true);
    var t = text.toLowerCase();
    var match = PROFILES.filter(function (p) { return p.name.toLowerCase() === t; })[0]
      || PROFILES.filter(function (p) { return t.length >= 3 && p.name.toLowerCase().indexOf(t) !== -1; })[0];
    if (match && !currentOrder) buy(match, null);
    else if (/harga|tarif|berapa/.test(t)) faqAnswer('harga');
    else if (/cara login|login|masuk|hubungkan|sambung/.test(t) && !currentOrder) faqAnswer('login');
    else if (/hilang|lupa|voucher saya|kode saya|tidak muncul|belum muncul/.test(t)) faqAnswer('hilang');
    else if (/admin|cs\b|kontak|whatsapp|\bwa\b/.test(t)) faqAnswer('admin');
    else if (/paket|beli|mulai|start/.test(t)) showPackages();
    else if (/status|cek|sudah bayar/.test(t)) checkStatus(true);
    else if (/batal/.test(t)) { if (currentOrder) cancelOrder(); else bubble('Tidak ada pesanan aktif yang bisa dibatalkan.'); }
    else if (/bantuan|admin|tolong|help/.test(t)) {
      bubble('Saya bisa bantu lewat tombol pertanyaan di atas kotak ketik, atau ketik <b>paket</b> untuk membeli, <b>harga</b>, <b>cara login</b>, <b>voucher hilang</b>, <b>status</b> untuk cek pembayaran, <b>batal</b> untuk membatalkan pesanan.');
      helpButtons();
    } else {
      bubble('Maaf, saya belum paham. Tekan tombol pertanyaan di atas kotak ketik (Harga paket, Cara login, Voucher hilang, Hubungi admin), atau ketik <b>paket</b> untuk membeli.');
      helpButtons();
    }
  });

  bubble('Halo! 👋 Selamat datang di <b>' + esc(<?= json_encode((string)$portal_title) ?>) + '</b>. '
    + 'Di sini kamu bisa beli voucher wifi langsung lewat chat, tanpa login. '
    + 'Pilih paket, bayar QRIS, kode voucher muncul di chat ini.');
  if (INITIAL_ORDER) {
    bubble('Kamu punya pesanan yang belum dibayar, ini QRIS-nya:');
    showOrder(INITIAL_ORDER);
  } else if (INITIAL_VOUCHER) {
    bubble('Pembayaran pesanan terakhirmu sudah berhasil, ini vouchernya:');
    showVoucher(INITIAL_VOUCHER);
  } else {
    // Cookie sesi captive portal gampang hilang: pulihkan lewat token
    // klaim localStorage sebelum menawarkan paket lagi.
    var claim = loadClaim();
    var pre = PROFILES.filter(function (p) { return p.name === PRESELECTED; })[0];
    if (claim && claim.order_id && claim.claim_token && !pre) {
      fetch('chat.php?action=status&order_id=' + encodeURIComponent(claim.order_id)
          + '&claim_token=' + encodeURIComponent(claim.claim_token), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res.status === 'success') { bubble('Pembayaran pesanan terakhirmu sudah berhasil, ini vouchernya:'); showVoucher(res); }
          else if (res.status === 'pending' && res.qr_png) { bubble('Kamu punya pesanan yang belum dibayar, ini QRIS-nya:'); res.claim_token = claim.claim_token; showOrder(res); }
          else if (res.status === 'paid_pending_generate') {
            bubble('✅ Pembayaran diterima, voucher sedang dibuat. Tunggu sebentar ya…');
            currentOrder = { order_id: claim.order_id, claim_token: claim.claim_token, price: 0 };
            pollTimer = setInterval(function () { checkStatus(false); }, 4000);
          } else { clearClaim(); showPackages(); }
        })
        .catch(function () { showPackages(); });
    } else if (pre) buy(pre, null); else showPackages();
  }
})();
</script>
</body>
</html>
