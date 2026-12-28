<?php
/*
 *  Copyright (C) 2018 Laksamadi Guko.
 *
 *  This program is free software; you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation; either version 2 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'cookie_samesite' => 'Lax',
        'use_only_cookies' => true
    ]);
}
// hide all error
error_reporting(0);

// CSRF protection
include_once('./include/csrf.php');

// Session timeout (30 menit idle)
$session_timeout = 1800; // 30 minutes in seconds
if (isset($_SESSION['mikhmon']) && isset($_SESSION['last_activity'])) {
    if (time() - $_SESSION['last_activity'] > $session_timeout) {
        session_unset();
        session_destroy();
        session_start();
    }
}
if (isset($_SESSION['mikhmon'])) {
    $_SESSION['last_activity'] = time();
}

ob_start("ob_gzhandler");

// check url
$url = $_SERVER['REQUEST_URI'];

// load session MikroTik
$session = isset($_GET['session']) ? preg_replace('/[^a-zA-Z0-9\-]/', '', $_GET['session']) : '';
$id = isset($_GET['id']) ? preg_replace('/[^a-zA-Z0-9\-]/', '', $_GET['id']) : '';
$c = isset($_GET['c']) ? preg_replace('/[^a-zA-Z0-9\-]/', '', $_GET['c']) : '';
$router = isset($_GET['router']) ? preg_replace('/[^a-zA-Z0-9\-]/', '', $_GET['router']) : '';
$logo = isset($_GET['logo']) ? preg_replace('/[^a-zA-Z0-9.\-_]/', '', $_GET['logo']) : '';

$ids = array(
  "editor",
  "uplogo",
  "settings",
);

// lang
include('./lang/isocodelang.php');
include('./include/lang.php');
include('./lang/'.$langid.'.php');

// quick bt
include('./include/quickbt.php');

// theme
include('./include/theme.php');
include('./settings/settheme.php');
include('./settings/setlang.php');
if ($_SESSION['theme'] == "") {
    $theme = $theme;
    $themecolor = $themecolor;
  } else {
    $theme = $_SESSION['theme'];
    $themecolor = $_SESSION['themecolor'];
}

// Load essential dependencies for early PRG processing
include_once('./include/config.php');
include_once('./include/env_config.php');
include_once('./include/autoload.php');

// Landing setelah login: bila hanya ada 1 sesi router, langsung ke dashboard-nya;
// bila ada 0 atau >1 sesi, tetap ke daftar sesi (admin.php?id=sessions).
function mikhpay_post_login_url() {
  try {
    $sessions = isset($GLOBALS['dbSessions']) ? $GLOBALS['dbSessions']->getAll() : array();
  } catch (Throwable $e) {
    $sessions = array();
  }
  if (is_array($sessions) && count($sessions) === 1 && !empty($sessions[0]['session_name'])) {
    return './?session=' . urlencode($sessions[0]['session_name']);
  }
  return './admin.php?id=sessions';
}

// Tulis data/login_rate_limit.json di bawah LOCK_EX (B-N1, v3.2.28).
// Pola api.php: fopen 'c+' + flock() yang hasilnya dicek; tanpa lock, dua
// gagal login bersamaan bisa saling menimpa hitungan. $mutate menerima
// (&$data, $ip) dan mengubahnya di tempat; pengembalian = catatan IP itu
// sesudah tulis, atau null bila berkas tidak bisa dibuka/dikunci (pemanggil
// memakai fallback best-effort; login sendiri tidak dimatikan).
function mikhpay_login_limit_update($file, $ip, $mutate) {
  $fp = @fopen($file, 'c+');
  if (!$fp) {
    return null;
  }
  if (!flock($fp, LOCK_EX)) {
    fclose($fp);
    return null;
  }
  $size = @filesize($file);
  $data = ($size > 0) ? json_decode(fread($fp, $size), true) : array();
  if (!is_array($data)) $data = array();
  $mutate($data, $ip);
  ftruncate($fp, 0);
  rewind($fp);
  fwrite($fp, json_encode($data));
  fflush($fp);
  $record = isset($data[$ip]) ? $data[$ip] : null;
  flock($fp, LOCK_UN);
  fclose($fp);
  return $record;
}

// Menu Aplikasi Android (v3.2.37): tampilkan/salin kunci koneksi dan
// generate token webhook. Nilai kunci TIDAK pernah ada di HTML awal dan
// tidak pernah lewat URL — hanya dikirim sebagai JSON pada POST ini,
// sesudah gerbang sesi admin + CSRF. Token hasil generate disimpan di
// pengaturan aplikasi/database (pola telegram_bot_token), bukan .env.php.
if ($id == 'pending-transactions' && $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action'])
    && in_array($_POST['action'], array('android_connection_reveal', 'android_connection_generate'), true)) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    $mpAndroidJson = function($payload, $status = 200) {
        http_response_code($status);
        echo json_encode($payload);
        exit;
    };
    if (!isset($_SESSION['mikhmon'])) {
        $mpAndroidJson(array('success' => false, 'message' => 'Sesi admin berakhir. Silakan login ulang.'), 403);
    }
    $mpAndroidCsrf = isset($_POST['_csrf_token']) ? (string)$_POST['_csrf_token'] : '';
    if ($mpAndroidCsrf === '' || empty($_SESSION['_csrf_token'])
        || !hash_equals($_SESSION['_csrf_token'], $mpAndroidCsrf)) {
        $mpAndroidJson(array('success' => false, 'message' => 'Token CSRF tidak valid. Muat ulang halaman lalu coba lagi.'), 403);
    }

    if ($_POST['action'] === 'android_connection_reveal') {
        $kind = isset($_POST['kind']) ? (string)$_POST['kind'] : '';
        if ($kind === 'webhook') {
            $info = mikhpayAndroidWebhookTokenInfo();
            if ($info['value'] === '') {
                $mpAndroidJson(array('success' => false, 'message' => 'Token Webhook QRIS belum diatur. Buat token baru dari menu ini.'));
            }
            $mpAndroidJson(array('success' => true, 'kind' => 'webhook', 'value' => $info['value'], 'source' => $info['source']));
        }
        if ($kind === 'admin') {
            if (!isset($mikhmon_api_key) || !is_string($mikhmon_api_key) || $mikhmon_api_key === '') {
                $mpAndroidJson(array('success' => false, 'message' => 'API Key Admin belum diatur di .env.php.'));
            }
            $mpAndroidJson(array('success' => true, 'kind' => 'admin', 'value' => $mikhmon_api_key, 'source' => 'env'));
        }
        $mpAndroidJson(array('success' => false, 'message' => 'Jenis kunci tidak dikenal.'), 400);
    }

    // android_connection_generate: ganti token database sebelumnya.
    // Token .env.php dan token lama tetap diterima qris_verify.php
    // selama masa transisi; hanya token hasil generate sebelumnya yang
    // berhenti berlaku (dialog konfirmasi di panel memperingatkan ini).
    try {
        $newToken = bin2hex(random_bytes(32));
        $androidSettings = new \App\Models\AppSettings();
        if (!$androidSettings->set('qris_webhook_token', $newToken)) {
            writeAppLog("ANDROID_WEBHOOK_TOKEN_GENERATE_FAILED", "Gagal menyimpan token webhook QRIS baru dari menu Aplikasi Android.");
            $mpAndroidJson(array('success' => false, 'message' => 'Gagal menyimpan token baru. Periksa izin tulis folder data/.'), 500);
        }
    } catch (Throwable $e) {
        writeAppLog("ANDROID_WEBHOOK_TOKEN_GENERATE_FAILED", "Gagal membuat token webhook QRIS baru dari menu Aplikasi Android.");
        $mpAndroidJson(array('success' => false, 'message' => 'Gagal membuat token baru.'), 500);
    }
    writeAppLog("ANDROID_WEBHOOK_TOKEN_GENERATED", "Token webhook QRIS baru dibuat dari menu Aplikasi Android oleh admin.");
    $mpAndroidJson(array(
        'success' => true,
        'kind' => 'webhook',
        'value' => $newToken,
        'source' => 'database',
        'message' => 'Token Webhook QRIS baru dibuat. Salin ke aplikasi Android sekarang.'
    ));
}

// Menu Aplikasi Telegram: sambungkan/tes/putuskan bot pemesanan voucher.
// Token hanya lewat POST ini sesudah gerbang sesi admin + CSRF, tidak
// pernah ada di HTML awal/URL/log; server yang memvalidasi getMe,
// membuat webhook secret, menyimpan ke database, dan memasang
// setWebhook (include/telegram_bot.php). .env.php tidak ditulis dari web.
if ($id == 'pending-transactions' && $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action'])
    && in_array($_POST['action'], array('telegram_bot_connect', 'telegram_bot_test', 'telegram_bot_disconnect', 'telegram_admin_ids_save'), true)) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    $mpTgJson = function($payload, $status = 200) {
        http_response_code($status);
        echo json_encode($payload);
        exit;
    };
    if (!isset($_SESSION['mikhmon'])) {
        $mpTgJson(array('success' => false, 'message' => 'Sesi admin berakhir. Silakan login ulang.'), 403);
    }
    $mpTgCsrf = isset($_POST['_csrf_token']) ? (string)$_POST['_csrf_token'] : '';
    if ($mpTgCsrf === '' || empty($_SESSION['_csrf_token'])
        || !hash_equals($_SESSION['_csrf_token'], $mpTgCsrf)) {
        $mpTgJson(array('success' => false, 'message' => 'Token CSRF tidak valid. Muat ulang halaman lalu coba lagi.'), 403);
    }
    include_once('./include/telegram_bot.php');
    if ($_POST['action'] === 'telegram_bot_connect') {
        $mpTgWebhookUrl = isset($_POST['telegram_webhook_url'])
            ? trim((string)$_POST['telegram_webhook_url']) : '';
        list($ok, $message, $username) = mikhpay_tg_connect(
            isset($_POST['telegram_token']) ? (string)$_POST['telegram_token'] : '',
            $mpTgWebhookUrl !== '' ? $mpTgWebhookUrl : mikhpay_tg_webhook_url()
        );
    } elseif ($_POST['action'] === 'telegram_admin_ids_save') {
        $rawIds = isset($_POST['telegram_admin_ids']) ? (string)$_POST['telegram_admin_ids'] : '';
        $ids = array_values(array_unique(array_filter(
            preg_split('/[^0-9]+/', $rawIds), function($v) { return $v !== ''; })));
        $ok = mikhpay_tg_setting_set('telegram_admin_ids', implode(',', $ids));
        $message = $ok
            ? (count($ids) > 0
                ? 'ID admin Telegram tersimpan (' . count($ids) . ' ID). Admin bisa ketik /buatvoucher di bot untuk membuat voucher tanpa bayar, dan /putuskan untuk daftar voucher online + memutuskan koneksi voucher siapa saja.'
                : 'Daftar ID admin Telegram dikosongkan. Chat ID notifikasi admin tetap terdeteksi sebagai admin.')
            : 'Gagal menyimpan ID admin Telegram.';
        $username = mikhpay_tg_setting('telegram_bot_username');
    } elseif ($_POST['action'] === 'telegram_bot_test') {
        list($ok, $message, $username) = mikhpay_tg_test();
    } else {
        list($ok, $message) = mikhpay_tg_disconnect();
        $username = mikhpay_tg_setting('telegram_bot_username');
    }
    $status = mikhpay_tg_status();
    $mpTgJson(array(
        'success' => $ok,
        'message' => $message,
        'connected' => $status['connected'],
        'disabled' => $status['disabled'],
        'username' => $username !== '' ? $username : $status['username'],
        'token_source' => $status['token_source'],
        'webhook_url' => mikhpay_tg_webhook_url(),
    ), $ok ? 200 : 400);
}


// Menu Aplikasi WhatsApp: aktif/nonaktif bot + token jembatan + status.
// PERINGATAN rawan banned wajib disetujui admin sebelum aktivasi;
// token jembatan hanya ditampilkan sekali saat dibuat, hash-nya saja
// yang disimpan. Semua lewat POST + sesi admin + CSRF.
if ($id == 'pending-transactions' && $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action'])
    && in_array($_POST['action'], array('whatsapp_bot_enable', 'whatsapp_bot_disable', 'whatsapp_bridge_token_generate', 'whatsapp_bot_status', 'whatsapp_pairing_request'), true)) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    $mpWaJson = function($payload, $status = 200) {
        http_response_code($status);
        echo json_encode($payload);
        exit;
    };
    if (!isset($_SESSION['mikhmon'])) {
        $mpWaJson(array('success' => false, 'message' => 'Sesi admin berakhir. Silakan login ulang.'), 403);
    }
    $mpWaCsrf = isset($_POST['_csrf_token']) ? (string)$_POST['_csrf_token'] : '';
    if ($mpWaCsrf === '' || empty($_SESSION['_csrf_token'])
        || !hash_equals($_SESSION['_csrf_token'], $mpWaCsrf)) {
        $mpWaJson(array('success' => false, 'message' => 'Token CSRF tidak valid. Muat ulang halaman lalu coba lagi.'), 403);
    }
    include_once('./include/telegram_bot.php');
    include_once('./include/whatsapp_bot.php');
    $mpWaPayload = array('success' => true, 'message' => 'Berhasil.');
    if ($_POST['action'] === 'whatsapp_bot_enable') {
        if (($_POST['whatsapp_risk_ack'] ?? '') !== '1') {
            $mpWaJson(array('success' => false, 'message' => 'Centang persetujuan peringatan rawan banned dulu sebelum mengaktifkan Bot WhatsApp.'), 400);
        }
        mikhpay_wa_setting_set('whatsapp_bot_risk_ack', '1');
        mikhpay_wa_setting_set('whatsapp_bot_enabled', '1');
        if (mikhpay_wa_setting('whatsapp_bridge_token_hash') === '') {
            $mpWaToken = mikhpay_wa_generate_token();
            if ($mpWaToken === '') {
                $mpWaJson(array('success' => false, 'message' => 'Gagal membuat token jembatan. Periksa izin tulis folder data/.'), 500);
            }
            $mpWaPayload['bridge_token'] = $mpWaToken;
            $mpWaPayload['message'] = 'Bot WhatsApp diaktifkan dan token jembatan dibuat. Salin token ini sekarang — hanya ditampilkan sekali — ke konfigurasi whatsapp-bridge di server Anda.';
        } else {
            $mpWaPayload['message'] = 'Bot WhatsApp diaktifkan. Jalankan whatsapp-bridge di server lalu scan QR pairing di halaman ini.';
        }
        writeAppLog('WHATSAPP_BOT_ENABLED', 'Bot WhatsApp diaktifkan admin sesudah menyetujui peringatan rawan banned.');
    } elseif ($_POST['action'] === 'whatsapp_bot_disable') {
        mikhpay_wa_setting_set('whatsapp_bot_enabled', '0');
        $mpWaPayload['message'] = 'Bot WhatsApp dinonaktifkan. Endpoint jembatan menolak semua pesan sampai diaktifkan lagi.';
        writeAppLog('WHATSAPP_BOT_DISABLED', 'Bot WhatsApp dinonaktifkan admin.');
    } elseif ($_POST['action'] === 'whatsapp_bridge_token_generate') {
        $mpWaToken = mikhpay_wa_generate_token();
        if ($mpWaToken === '') {
            $mpWaJson(array('success' => false, 'message' => 'Gagal membuat token jembatan baru.'), 500);
        }
        $mpWaPayload['bridge_token'] = $mpWaToken;
        $mpWaPayload['message'] = 'Token jembatan baru dibuat, token lama tidak berlaku. Salin sekarang — hanya ditampilkan sekali — dan perbarui konfigurasi whatsapp-bridge.';
        writeAppLog('WHATSAPP_BRIDGE_TOKEN_GENERATED', 'Token jembatan WhatsApp baru dibuat admin.');
    } elseif ($_POST['action'] === 'whatsapp_pairing_request') {
        // Pairing pakai nomor HP: nomor tidak dicatat ke log; kode 8 digit
        // hanya tampil di halaman admin ini lewat polling status.
        list($mpWaPairOk, $mpWaPairMsg) = mikhpay_wa_pairing_request(
            isset($_POST['whatsapp_pairing_number']) ? (string)$_POST['whatsapp_pairing_number'] : '');
        if (!$mpWaPairOk) {
            $mpWaJson(array('success' => false, 'message' => $mpWaPairMsg), 400);
        }
        $mpWaPayload['message'] = $mpWaPairMsg;
    }
    $mpWaStatus = mikhpay_wa_status();
    $mpWaPayload['enabled'] = $mpWaStatus['enabled'];
    $mpWaPayload['state'] = $mpWaStatus['state'];
    $mpWaPayload['number'] = $mpWaStatus['number'];
    $mpWaPayload['has_token'] = $mpWaStatus['has_token'];
    $mpWaPairing = mikhpay_wa_pairing_status();
    $mpWaPayload['pairing_state'] = $mpWaPairing['state'];
    $mpWaPayload['pairing_code'] = $mpWaPairing['code'];
    $mpWaPayload['pairing_error'] = $mpWaPairing['error'];
    $mpWaPayload['pairing_number_masked'] = $mpWaPairing['number_masked'];
    if ($mpWaStatus['state'] === 'qr' && $mpWaStatus['qr'] !== ''
        && (time() - $mpWaStatus['updated_at']) < 120) {
        include_once('./lib/qr_png.php');
        $mpWaQrPng = mikhpay_qr_png($mpWaStatus['qr']);
        if ($mpWaQrPng !== null) {
            $mpWaPayload['qr_image_base64'] = base64_encode($mpWaQrPng);
        }
    }
    $mpWaJson($mpWaPayload);
}

// PRG: Intercept save_settings POST before any HTML output
// so accent color changes take effect immediately on redirect
if ($id == 'pending-transactions' && isset($_POST['action']) && $_POST['action'] === 'save_settings' && isset($_SESSION['mikhmon'])) {
    csrf_verify();
    $earlySettings = new \App\Models\AppSettings();
    // Token bot tidak pernah dirender ke HTML; kolom kosong = pertahankan
    // token tersimpan (kelola lewat menu Aplikasi Telegram).
    $postedTgToken = isset($_POST['telegram_bot_token']) ? trim($_POST['telegram_bot_token']) : '';
    if ($postedTgToken !== '') {
        $earlySettings->set('telegram_bot_token', $postedTgToken);
    }
    $earlySettings->set('telegram_chat_id', isset($_POST['telegram_chat_id']) ? trim($_POST['telegram_chat_id']) : '');
    $earlySettings->set('log_retention_days', isset($_POST['log_retention_days']) ? (int)$_POST['log_retention_days'] : 2);
    $earlySettings->set('portal_title', isset($_POST['portal_title']) ? trim($_POST['portal_title']) : '');
    $earlySettings->set('portal_logo_url', isset($_POST['portal_logo_url']) ? trim($_POST['portal_logo_url']) : '');
    $earlySettings->set('portal_accent_color', isset($_POST['portal_accent_color']) ? trim($_POST['portal_accent_color']) : '#008BC9');
    $earlySettings->set('portal_support_wa', isset($_POST['portal_support_wa']) ? trim($_POST['portal_support_wa']) : '');
    $earlySettings->set('portal_support_telegram', isset($_POST['portal_support_telegram']) ? trim($_POST['portal_support_telegram']) : '');
    $earlySettings->set('portal_support_email', isset($_POST['portal_support_email']) ? trim($_POST['portal_support_email']) : '');
    $earlySettings->set('portal_office_address', isset($_POST['portal_office_address']) ? trim($_POST['portal_office_address']) : '');
    $earlySettings->set('portal_operational_hours', isset($_POST['portal_operational_hours']) ? trim($_POST['portal_operational_hours']) : '');
    $_SESSION['mikhtrans_success_msg'] = 'Sukses! Pengaturan MikhPay berhasil disimpan.';
    header('Location: ./admin.php?id=pending-transactions&tab=tab-settings');
    exit;
}

// PRG: Intercept gopay_* POST actions before any HTML output
if ($id == 'pending-transactions' && isset($_POST['action']) && strpos($_POST['action'], 'gopay_') === 0 && isset($_SESSION['mikhmon'])) {
    include_once('./include/csrf.php');
    csrf_verify();
    
    try {
        $gopaySvc = new \App\Services\GoPayMerchantService();

        if ($_POST['action'] === 'gopay_request_otp') {
            $phone = isset($_POST['phone']) ? trim($_POST['phone']) : '';
            $res = $gopaySvc->requestOtp($phone);
            if ($res['success']) {
                $_SESSION['mikhtrans_success_msg'] = $res['message'];
            } else {
                $_SESSION['mikhtrans_error_msg'] = $res['message'];
            }
        } elseif ($_POST['action'] === 'gopay_verify_otp') {
            $otp = isset($_POST['otp']) ? trim($_POST['otp']) : '';
            $otpToken = isset($_POST['otp_token']) ? trim($_POST['otp_token']) : '';
            $res = $gopaySvc->verifyOtp($otp, $otpToken);
            if ($res['success']) {
                $_SESSION['mikhtrans_success_msg'] = $res['message'];
            } else {
                $_SESSION['mikhtrans_error_msg'] = $res['message'];
            }
        } elseif ($_POST['action'] === 'gopay_save_manual_token') {
            $token = isset($_POST['token']) ? trim($_POST['token']) : '';
            $phone = isset($_POST['phone']) ? trim($_POST['phone']) : '';
            $merchantId = isset($_POST['merchant_id']) ? trim($_POST['merchant_id']) : '';
            $res = $gopaySvc->saveManualToken($token, $phone, $merchantId);
            if ($res['success']) {
                $_SESSION['mikhtrans_success_msg'] = $res['message'];
            } else {
                $_SESSION['mikhtrans_error_msg'] = $res['message'];
            }
        } elseif ($_POST['action'] === 'gopay_disconnect') {
            $res = $gopaySvc->disconnect();
            $_SESSION['mikhtrans_success_msg'] = $res['message'];
        } elseif ($_POST['action'] === 'gopay_update_sync') {
            $enabled = isset($_POST['gopay_sync_enabled']);
            $interval = isset($_POST['gopay_sync_interval']) ? (int)$_POST['gopay_sync_interval'] : 30;
            $gopaySvc->updateSyncSettings($enabled, $interval);
            $_SESSION['mikhtrans_success_msg'] = 'Pengaturan Auto-Sync GoPay berhasil diperbarui.';
        } elseif ($_POST['action'] === 'gopay_sync_now') {
            $res = $gopaySvc->syncPendingOrders();
            if ($res['success']) {
                $_SESSION['mikhtrans_success_msg'] = $res['message'];
            } else {
                $_SESSION['mikhtrans_error_msg'] = $res['message'];
            }
        }
    } catch (\Throwable $e) {
        $_SESSION['mikhtrans_error_msg'] = 'Gagal memproses aksi GoPay: ' . $e->getMessage();
    }

    header('Location: ./admin.php?id=pending-transactions&tab=tab-gopay');
    exit;
}

// load config
include_once('./include/headhtml.php');
include('./include/config.php');
include('./include/readcfg.php');

include_once('./lib/routeros_api.class.php');
include_once('./lib/formatbytesbites.php');
?>
    
<?php
if ($id == "login" || ($id === '' && substr(parse_url($url, PHP_URL_PATH), -4) == ".php")) {

  // Brute-force rate limiting check
  $ipAddress = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
  
  $loginLimitFile = __DIR__ . '/data/login_rate_limit.json';
  $loginMaxAttempts = 5;
  $loginCooldownPeriod = 600; // 10 minutes
  
  $loginBlocked = false;
  $cooldownRemaining = 0;
  $now = time();
  
  if (file_exists($loginLimitFile)) {
      $loginData = json_decode(@file_get_contents($loginLimitFile), true);
      if (is_array($loginData) && isset($loginData[$ipAddress])) {
          $attempt = $loginData[$ipAddress];
          if ($attempt['count'] >= $loginMaxAttempts && $attempt['reset_time'] > $now) {
              $loginBlocked = true;
              $cooldownRemaining = $attempt['reset_time'] - $now;
          }
      }
  }

  if (isset($_POST['login'])) {
    csrf_verify();
    
    if ($loginBlocked) {
        $minutesLeft = ceil($cooldownRemaining / 60);
        $error = '<div style="width: 100%; padding:5px 0px 5px 0px; border-radius:5px;" class="bg-danger"><i class="fa fa-ban"></i> Alert!<br>IP Anda diblokir sementara. Silakan tunggu ' . $minutesLeft . ' menit lagi.</div>';
    } else {
        $user = $_POST['user'];
        $pass = $_POST['pass'];
        
        // Verifikasi password: support bcrypt hash, legacy base64+XOR, dan plaintext fallback
        $password_valid = false;
        if ($user == $useradm) {
          // Cek apakah hash sudah bcrypt (dimulai dengan $2y$ atau $2a$)
          if (substr($passadm, 0, 4) === '$2y$' || substr($passadm, 0, 4) === '$2a$') {
            $password_valid = password_verify($pass, $passadm);
          } else {
            // Legacy: password disimpan sebagai base64-encoded XOR ciphertext.
            // Perbandingan waktu-konstan (B-N1): hash_equals() bila kedua sisi
            // string; decrypt() yang mengembalikan non-string tidak valid.
            $legacy_pass = decrypt($passadm);
            $password_valid = is_string($legacy_pass) && is_string($pass) && hash_equals($legacy_pass, $pass);
            
            // Auto-upgrade ke bcrypt jika login berhasil
            if ($password_valid) {
              $bcrypt_hash = password_hash($pass, PASSWORD_BCRYPT);
              $dbSettings = new \App\Models\AppSettings();
              $dbSettings->saveAdminCredentials($useradm, $bcrypt_hash);
            }
          }
        }
        
        if ($password_valid) {
          // Clear login attempts on success (tulis terkunci, B-N1)
          mikhpay_login_limit_update($loginLimitFile, $ipAddress, function (&$data, $ip) {
              unset($data[$ip]);
          });
          session_regenerate_id(true);
          $_SESSION["mikhmon"] = $user;
          $_SESSION['last_activity'] = time();
          echo "<script>window.location='" . mikhpay_post_login_url() . "'</script>";
        } else {
          // Record/Increment login attempt on failure (tulis terkunci, B-N1).
          // Hitungan diambil dari catatan sesudah tulis agar "sisa percobaan"
          // cocok dengan berkas; bila berkas tidak bisa ditulis, pakai 1
          // (upaya pertama) sebagai fallback best-effort.
          $loginRecord = mikhpay_login_limit_update($loginLimitFile, $ipAddress, function (&$data, $ip) use ($now, $loginCooldownPeriod) {
              if (isset($data[$ip])) {
                  if (isset($data[$ip]['reset_time']) && $data[$ip]['reset_time'] > $now) {
                      $data[$ip]['count'] = (isset($data[$ip]['count']) ? (int)$data[$ip]['count'] : 0) + 1;
                  } else {
                      $data[$ip] = [
                          'count' => 1,
                          'reset_time' => $now + $loginCooldownPeriod
                      ];
                  }
              } else {
                  $data[$ip] = [
                      'count' => 1,
                      'reset_time' => $now + $loginCooldownPeriod
                  ];
              }
          });
          $loginCount = ($loginRecord && isset($loginRecord['count'])) ? (int)$loginRecord['count'] : 1;

          $attemptsLeft = $loginMaxAttempts - $loginCount;
          if ($attemptsLeft > 0) {
              $error = '<div style="width: 100%; padding:5px 0px 5px 0px; border-radius:5px;" class="bg-danger"><i class="fa fa-ban"></i> Alert!<br>Invalid username or password. Sisa percobaan: ' . $attemptsLeft . ' kali.</div>';
          } else {
              $error = '<div style="width: 100%; padding:5px 0px 5px 0px; border-radius:5px;" class="bg-danger"><i class="fa fa-ban"></i> Alert!<br>IP Anda diblokir sementara karena terlalu banyak percobaan masuk. Silakan coba lagi dalam 10 menit.</div>';
          }
        }
    }
  }
  

  include_once('./include/login.php');
} elseif (!isset($_SESSION["mikhmon"])) {
  echo "<script>window.location='./admin.php?id=login'</script>";
} elseif (substr($url, -1) == "/" || substr($url, -4) == ".php") {
  echo "<script>window.location='" . mikhpay_post_login_url() . "'</script>";

} elseif ($id == "sessions") {
  $_SESSION["connect"] = "";
  include_once('./include/menu.php');
  include_once('./settings/sessions.php');
  /*echo '
  <script type="text/javascript">
    document.getElementById("sessname").onkeypress = function(e) {
    var chr = String.fromCharCode(e.which);
    if (" _!@#$%^&*()+=;|?,~".indexOf(chr) >= 0)
        return false;
    };
    </script>';*/
} elseif ($id == "settings" && !empty($session) || $id == "settings" && !empty($router)) {
  include_once('./include/menu.php');
  include_once('./settings/settings.php');
  echo '
  <script type="text/javascript">
    document.getElementById("sessname").onkeypress = function(e) {
    var chr = String.fromCharCode(e.which);
    if (" _!@#$%^&*()+=;|?,~".indexOf(chr) >= 0)
        return false;
    };
    </script>';
} elseif ($id == "connect"  && !empty($session)) {
  ini_set("max_execution_time",5);  
  include_once('./include/menu.php');
  $API = new RouterosAPI();
  $API->debug = false;
  if ($API->connect($iphost, $userhost, decrypt($passwdhost))){
    $_SESSION["connect"] = "<b class='text-green'>Connected</b>";
    echo "<script>window.location='./?session=" . $session . "'</script>";
  } else {
    $_SESSION["connect"] = "<b class='text-red'>Not Connected</b>";
    $nl = '\n';
    if ($currency == in_array($currency, $cekindo['indo'])) {
      echo "<script>alert('MikhPay not connected!".$nl."Silakan periksa kembali IP, User, Password dan port API harus enable.".$nl."Jika menggunakan koneksi VPN, pastikan VPN tersebut terkoneksi.')</script>";
    }else{
      echo "<script>alert('MikhPay not connected!".$nl."Please check the IP, User, Password and port API must be enabled.')</script>";
    }
    if($c == "settings"){
      echo "<script>window.location='./admin.php?id=settings&session=" . $session . "'</script>";
    }else{
      echo "<script>window.location='./admin.php?id=sessions'</script>";
    }
  }
} elseif ($id == "uplogo"  && !empty($session)) {
  include_once('./include/menu.php');
  include_once('./settings/uplogo.php');
} elseif ($id == "reboot"  && !empty($session)) {
  include_once('./process/reboot.php');
} elseif ($id == "shutdown"  && !empty($session)) {
  include_once('./process/shutdown.php');
} elseif ($id == "remove-session" && $session != "") {
  csrf_verify();
  include_once('./include/menu.php');
  $dbSessions = new \App\Models\RouterSession();
  $dbSessions->delete($session);
  echo "<script>window.location='./admin.php?id=sessions'</script>";
} elseif ($id == "pending-transactions") {
  include_once('./include/menu.php');
  include_once('./settings/pending_transactions.php');
} elseif ($id == "about") {
  include_once('./include/menu.php');
  include_once('./include/about.php');
} elseif ($id == "logout") {
  include_once('./include/menu.php');
  echo "<b class='cl-w'><i class='fa fa-circle-o-notch fa-spin' style='font-size:24px'></i> Logout...</b>";
  session_destroy();
  echo "<script>
    sessionStorage.clear();
    localStorage.removeItem('active_order_id');
    localStorage.removeItem('active_snap_token');
    window.location='./admin.php?id=login';
  </script>";
} elseif ($id == "remove-logo" && $logo != ""  && !empty($session)) {
  csrf_verify();
  include_once('./include/menu.php');
  $safeLogo = basename($logo);
  $remlogo = "./img/" . $safeLogo;
  if (preg_match('/^logo-.*\.(png|jpg|jpeg|gif)$/i', $safeLogo) && is_file($remlogo)) {
    @unlink($remlogo);
  }
  echo "<script>window.location='./admin.php?id=uplogo&session=" . urlencode($session) . "'</script>";
} elseif ($id == "editor"  && !empty($session)) {
  include_once('./include/menu.php');
  include_once('./settings/vouchereditor.php');
} elseif (empty($id)) {
  echo "<script>window.location='./admin.php?id=sessions'</script>";
} elseif(in_array($id, $ids) && empty($session)){
	// Jebakan navigasi (v3.2.23): sama seperti fallback index.php —
	// tautan Pengaturan Sesi / Ubah Templat / Unggah Logo dari daftar sesi
	// membawa session kosong dan memantul ke daftar sesi. Pakai sesi
	// terakhir yang masih terdaftar, atau satu-satunya sesi; tanpa itu
	// tetap ke daftar sesi. Alur Tambah Router tidak kena (cabang
	// id=settings dengan router=new cocok lebih dulu di atas, dan
	// dijaga lagi oleh syarat $router kosong di sini). Validasi simpan
	// di settings.php tidak berubah (tetap butuh session saat menyimpan).
	$fallbackSession = '';
	if (empty($router)) {
		try {
			$sessionsList = isset($GLOBALS['dbSessions']) ? $GLOBALS['dbSessions']->getAll() : array();
			if (!empty($_SESSION['mikhpay_last_session'])) {
				foreach ($sessionsList as $s) {
					if (isset($s['session_name']) && $s['session_name'] === $_SESSION['mikhpay_last_session']) {
						$fallbackSession = $_SESSION['mikhpay_last_session'];
						break;
					}
				}
			}
			if ($fallbackSession === '' && is_array($sessionsList) && count($sessionsList) === 1 && !empty($sessionsList[0]['session_name'])) {
				$fallbackSession = $sessionsList[0]['session_name'];
			}
		} catch (Throwable $e) {
			$fallbackSession = '';
		}
	}
	if ($fallbackSession !== '') {
		echo "<script>window.location='./admin.php?id=" . $id . "&session=" . urlencode($fallbackSession) . "'</script>";
	} else {
		echo "<script>window.location='./admin.php?id=sessions'</script>";
	}
}
?>
<script src="js/mikhmon-ui.<?= $theme; ?>.min.js?v=<?= @filemtime(__DIR__ . '/js/mikhmon-ui.' . $theme . '.min.js') ?: 1 ?>"></script>
<script src="js/mikhmon.js?v=<?= @filemtime(__DIR__ . '/js/mikhmon.js') ?: 1 ?>"></script>
</body>
</html>

