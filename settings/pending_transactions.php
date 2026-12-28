<?php
/**
 * Webhook Pending Transactions & History Manager
 * MikhPay v1.1
 */

if (!isset($_SESSION["mikhmon"])) {
    header("Location:./admin.php?id=login");
    exit;
}

// Set timezone untuk menyinkronkan jam tampilan dengan MikroTik
$timezone = isset($_SESSION['timezone']) ? $_SESSION['timezone'] : 'Asia/Jakarta';
date_default_timezone_set($timezone);

// CSRF check
include_once('./include/csrf.php');

$dbSessions = new \App\Models\RouterSession();
$settingsModel = new \App\Models\AppSettings();
$success_msg = '';
$error_msg = '';
if (isset($_SESSION['mikhtrans_success_msg'])) {
    $success_msg = $_SESSION['mikhtrans_success_msg'];
    unset($_SESSION['mikhtrans_success_msg']);
}
if (isset($_SESSION['mikhtrans_error_msg'])) {
    $error_msg = $_SESSION['mikhtrans_error_msg'];
    unset($_SESSION['mikhtrans_error_msg']);
}

// Inisialisasi GoPay Merchant Service
$gopayService = new \App\Services\GoPayMerchantService();
$gopayStatus = $gopayService->getStatus();
$gopayTransactions = [];
if ($gopayStatus['is_connected'] && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $gopayFetch = $gopayService->getRecentTransactions(10);
    if ($gopayFetch['success']) {
        $gopayTransactions = $gopayFetch['transactions'];
    }
    $gopayStatus = $gopayService->getStatus();
}
if ($gopayStatus['is_connected'] && $gopayStatus['enabled'] && $gopayStatus['token_status'] === 'expired' && empty($error_msg)) {
    $error_msg = "⚠️ Token GoPay Merchant KEDALUWARSA! Pembuatan QRIS otomatis sementara dinonaktifkan. Silakan perbarui token di tab GoPay Merchant atau aplikasi MikhPay Mobile.";
}

// Helper to generate backup ZIP file
function createBackupZip() {
    if (!class_exists('ZipArchive')) {
        return false;
    }
    
    $backupDir = __DIR__ . '/../data';
    if (!file_exists($backupDir)) {
        mkdir($backupDir, 0755, true);
    }
    foreach (glob($backupDir . '/mikhtrans-backup-*.*') as $oldBackup) {
        @unlink($oldBackup);
    }
    
    $zipFile = $backupDir . '/mikhtrans-backup-' . date('Ymd-His') . '.zip';
    $zip = new \ZipArchive();
    
    if ($zip->open($zipFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
        return false;
    }
    
    // 1. Add .env & .env.php (if exist)
    $envFile = __DIR__ . '/../.env';
    if (file_exists($envFile)) {
        $zip->addFile($envFile, '.env');
    }
    $envPhpFile = __DIR__ . '/../.env.php';
    if (file_exists($envPhpFile)) {
        $zip->addFile($envPhpFile, '.env.php');
    }
    
    // 2. Add data/database.php
    $dbFile = __DIR__ . '/../data/database.php';
    if (file_exists($dbFile)) {
        $zip->addFile($dbFile, 'data/database.php');
    }
    
    // 3. Add voucher/* files
    $voucherDir = __DIR__ . '/../voucher/';
    if (file_exists($voucherDir)) {
        $files = array_merge(
            glob($voucherDir . 'trans-*.json'),
            glob($voucherDir . 'trans-*.php')
        );
        if (is_array($files)) {
            foreach ($files as $file) {
                if (file_exists($file)) {
                    $zip->addFile($file, 'voucher/' . basename($file));
                }
            }
        }
    }
    
    $zip->close();
    return $zipFile;
}

// Helper to generate backup TAR file (Pure PHP Fallback)
function createBackupTar() {
    $backupDir = __DIR__ . '/../data';
    if (!file_exists($backupDir)) {
        mkdir($backupDir, 0755, true);
    }
    foreach (glob($backupDir . '/mikhtrans-backup-*.*') as $oldBackup) {
        @unlink($oldBackup);
    }
    
    $tarFile = $backupDir . '/mikhtrans-backup-' . date('Ymd-His') . '.tar';
    $handle = fopen($tarFile, 'wb');
    if (!$handle) {
        return false;
    }
    
    $filesToArchive = array();
    
    // Add .env & .env.php
    $envFile = __DIR__ . '/../.env';
    if (file_exists($envFile)) {
        $filesToArchive['.env'] = $envFile;
    }
    $envPhpFile = __DIR__ . '/../.env.php';
    if (file_exists($envPhpFile)) {
        $filesToArchive['.env.php'] = $envPhpFile;
    }
    
    // Add data/database.php
    $dbFile = __DIR__ . '/../data/database.php';
    if (file_exists($dbFile)) {
        $filesToArchive['data/database.php'] = $dbFile;
    }
    
    // Add voucher/*
    $voucherDir = __DIR__ . '/../voucher/';
    if (file_exists($voucherDir)) {
        $files = array_merge(
            glob($voucherDir . 'trans-*.json'),
            glob($voucherDir . 'trans-*.php')
        );
        if (is_array($files)) {
            foreach ($files as $file) {
                if (file_exists($file)) {
                    $filesToArchive['voucher/' . basename($file)] = $file;
                }
            }
        }
    }
    
    foreach ($filesToArchive as $archivePath => $realPath) {
        $content = file_get_contents($realPath);
        $size = strlen($content);
        
        // Build Tar Header (UStar format)
        $header = pack('a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155',
            $archivePath, // file name
            '0000644',    // file mode
            '0000000',    // owner ID
            '0000000',    // group ID
            sprintf('%011o', $size), // size
            sprintf('%011o', filemtime($realPath)), // mtime
            '        ',   // checksum placeholder
            '0',          // type flag (regular file)
            '',           // link name
            'ustar',      // magic
            '00',         // version
            '',           // owner name
            '',           // group name
            '',           // device major
            '',           // device minor
            ''            // prefix
        );
        
        // Pad header to 512 bytes
        $header = str_pad($header, 512, "\0");
        
        // Calculate checksum
        $checksum = 0;
        for ($i = 0; $i < 512; $i++) {
            $checksum += ord($header[$i]);
        }
        $checksumStr = sprintf('%06o', $checksum) . "\0 ";
        $header = substr_replace($header, $checksumStr, 148, 8);
        
        // Write header & content
        fwrite($handle, $header);
        fwrite($handle, $content);
        $padSize = (512 - ($size % 512)) % 512;
        if ($padSize > 0) {
            fwrite($handle, str_repeat("\0", $padSize));
        }
    }
    
    // End of tar: two 512-byte null blocks
    fwrite($handle, str_repeat("\0", 1024));
    fclose($handle);
    
    return $tarFile;
}

// Handle Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    csrf_verify();
    
    if ($_POST['action'] === 'retry') {
        $order_id = isset($_POST['order_id']) ? $_POST['order_id'] : '';
        
        if (empty($order_id) || !preg_match('/^[a-zA-Z0-9\-]+$/', $order_id)) {
            $error_msg = "Order ID tidak valid.";
        } else {
            $filepath = __DIR__ . '/../voucher/trans-' . $order_id . '.php';
            if (!file_exists($filepath)) {
                $filepath = __DIR__ . '/../voucher/trans-' . $order_id . '.json';
            }
            $real_path = realpath(dirname($filepath));
            $voucher_dir = realpath(__DIR__ . '/../voucher');
            
            if ($real_path !== $voucher_dir || !file_exists($filepath)) {
                $error_msg = "Berkas data transaksi tidak ditemukan.";
            } else {
                $trans = readTransactionFile($filepath);
                $paidAt = isset($trans['paid_at']) ? (int)$trans['paid_at'] : (isset($trans['created_at']) ? (int)$trans['created_at'] : 0);
                if (isset($trans['status']) && ($trans['status'] === 'paid_pending_generate' || ($trans['status'] === 'processing' && ($paidAt === 0 || (time() - $paidAt) > 60)))) {
                    require_once __DIR__ . '/../include/qris_core.php';
                    $session = $trans['session'];
                    $comment = "vc-API-Retry-" . rand(100, 999) . "-" . date("m.d.y") . "-Paid QRIS";
                    if (generateHotspotVoucherForOrder($trans, $comment)) {
                        $username = $trans['username'];
                        if (strpos($filepath, '.php') !== false) {
                            writeTransactionFile($filepath, $trans);
                        } else {
                            file_put_contents($filepath, json_encode($trans));
                        }
                        $success_msg = ($langid == 'id') 
                            ? "Sukses! Voucher {$username} berhasil dibuat untuk Order ID: {$order_id}." 
                            : "Success! Voucher {$username} generated for Order ID: {$order_id}.";
                        writeAppLog("WEBHOOK_RETRY_SUCCESS", "Voucher " . $username . " sukses digenerate manual via retry queue untuk Order ID: " . $order_id);
                    } else {
                        $error_msg = ($langid == 'id')
                            ? "Gagal membuat voucher di router untuk sesi '{$session}' (" . (isset($trans['router_error']) ? $trans['router_error'] : 'pastikan router online') . ")."
                            : "Failed to generate voucher on router for session '{$session}'.";
                    }
                } else {
                    $error_msg = "Transaksi tidak dalam status tertunda atau sudah terproses.";
                }
            }
        }
    } elseif ($_POST['action'] === 'resolve_held') {
        // Pembayaran ambigu yang ditahan settlement: admin memilih
        // pesanan pemilik pembayaran yang benar.
        $held_id = isset($_POST['held_id']) ? (string)$_POST['held_id'] : '';
        $order_id = isset($_POST['order_id']) ? (string)$_POST['order_id'] : '';
        if (!preg_match('/^[a-zA-Z0-9\-]+$/', $held_id) || !preg_match('/^[a-zA-Z0-9\-]+$/', $order_id)) {
            $error_msg = "ID pembayaran tertahan / pesanan tidak valid.";
        } else {
            require_once __DIR__ . '/../include/qris_core.php';
            $res = mikhpay_resolve_held_settlement($held_id, $order_id);
            if (($res['status'] ?? '') === 'success') {
                $success_msg = "Pembayaran tertahan diselesaikan ke Order ID: {$order_id} (status: {$res['voucher_status']}).";
            } else {
                $error_msg = $res['message'] ?? 'Gagal menyelesaikan pembayaran tertahan.';
            }
        }
    } elseif ($_POST['action'] === 'test_telegram') {
        $testMsg = "🔔 <b>[MikhPay] Test Notifikasi Sukses!</b>\n\nIntegrasi Telegram Bot Anda telah berhasil dikonfigurasi.";
        if (sendTelegramNotification($testMsg)) {
            $success_msg = ($langid == 'id')
                ? "Sukses! Test notifikasi terkirim ke Telegram."
                : "Success! Test notification sent to Telegram.";
        } else {
            $error_msg = ($langid == 'id')
                ? "Gagal mengirim notifikasi. Pastikan Bot Token dan Chat ID benar, serta Bot telah di-start (/start) oleh akun Anda."
                : "Failed to send notification. Make sure Bot Token and Chat ID are correct, and Bot has been started (/start) by your account.";
        }
    } elseif ($_POST['action'] === 'download_backup') {
        if (class_exists('ZipArchive')) {
            $backupPath = createBackupZip();
            $mimeType = 'application/zip';
            $ext = 'zip';
        } else {
            $backupPath = createBackupTar();
            $mimeType = 'application/x-tar';
            $ext = 'tar';
        }
        
        if ($backupPath && file_exists($backupPath)) {
            if (ob_get_level()) {
                ob_end_clean();
            }
            header('Content-Type: ' . $mimeType);
            header('Content-Disposition: attachment; filename="mikhtrans-backup-' . date('Ymd-His') . '.' . $ext . '"');
            header('Content-Length: ' . filesize($backupPath));
            header('Pragma: no-cache');
            header('Expires: 0');
            readfile($backupPath);
            @unlink($backupPath);
            exit;
        } else {
            $error_msg = ($langid == 'id')
                ? "Gagal membuat file backup. Periksa izin menulis pada direktori 'data/'."
                : "Failed to generate backup file. Check write permissions in the 'data/' directory.";
        }
    }
}

// Load MikhPay credentials and configs
$telegram_bot_token = $settingsModel->get('telegram_bot_token', mikhmonEnv('TELEGRAM_BOT_TOKEN', ''));
$telegram_chat_id = $settingsModel->get('telegram_chat_id', mikhmonEnv('TELEGRAM_CHAT_ID', ''));
$log_retention_days = (int)$settingsModel->get('log_retention_days', 2);
$portal_title = $settingsModel->get('portal_title', 'MikhPay Portal');
$portal_logo_url = $settingsModel->get('portal_logo_url', '');
$portal_accent_color = $settingsModel->get('portal_accent_color', '#008BC9');
$portal_support_wa = $settingsModel->get('portal_support_wa', '');
$portal_support_telegram = $settingsModel->get('portal_support_telegram', '');
$portal_support_email = $settingsModel->get('portal_support_email', '');
$portal_office_address = $settingsModel->get('portal_office_address', '');
$portal_operational_hours = $settingsModel->get('portal_operational_hours', '');

// Menu Aplikasi Android (v3.2.37): metadata tampilan SAJA — nilai kunci
// tidak dimasukkan ke HTML awal; Tampilkan/Salin mengambilnya lewat POST
// + CSRF ke handler di admin.php. Alamat Server mengikuti format kolom
// aplikasi forwarder: URL penuh endpoint qris_verify.php, diturunkan dari
// host/skema request saat ini (bukan hardcode domain).
if (!function_exists('mikhpayAndroidServerUrl')) {
    function mikhpayAndroidServerUrl() {
        $host = isset($_SERVER['HTTP_HOST']) ? trim((string)$_SERVER['HTTP_HOST'])
            : (isset($_SERVER['SERVER_NAME']) ? trim((string)$_SERVER['SERVER_NAME']) : '');
        $scriptDir = str_replace('\\', '/', dirname(isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : '/admin.php'));
        if ($scriptDir === '.' || $scriptDir === '') {
            $scriptDir = '/';
        }
        $path = rtrim($scriptDir, '/') . '/qris_verify.php';
        $hostValid = (bool)preg_match('/^(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:]+\])(?::[0-9]{1,5})?$/', $host);
        if (!$hostValid) {
            return $path;
        }
        $scheme = 'http';
        if ((!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (string)$_SERVER['SERVER_PORT'] === '443')) {
            $scheme = 'https';
        } elseif (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
            // Di belakang tunnel/proxy lokal, skema publik diteruskan lewat
            // header ini; hanya dipercaya dari egress lokal/privat.
            $remoteAddr = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '';
            $remotePrivate = $remoteAddr === ''
                || filter_var($remoteAddr, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
            $forwardedProto = strtolower(trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_PROTO'])[0]));
            if ($remotePrivate && in_array($forwardedProto, array('http', 'https'), true)) {
                $scheme = $forwardedProto;
            }
        }
        return $scheme . '://' . $host . $path;
    }
}
$androidServerUrl = mikhpayAndroidServerUrl();
$androidWebhookInfo = mikhpayAndroidWebhookTokenInfo();
$androidWebhookSource = $androidWebhookInfo['source'];
unset($androidWebhookInfo);
$androidWebhookSourceLabels = array(
    'database' => 'Sumber: pengaturan aplikasi (hasil generate menu ini). Token .env.php dan token lama juga masih diterima selama masa transisi.',
    'env' => 'Sumber: .env.php (QRIS_WEBHOOK_TOKEN). Token lama juga masih diterima selama masa transisi.',
    'legacy' => 'Sumber: token lama (QRIS_SECRET_TOKEN) masa transisi. Buat token baru agar aplikasi memakai token webhook khusus.',
    'none' => 'Belum diatur. Buat token baru dari menu ini, lalu salin ke aplikasi Android.'
);
$androidWebhookSourceLabel = isset($androidWebhookSourceLabels[$androidWebhookSource])
    ? $androidWebhookSourceLabels[$androidWebhookSource] : $androidWebhookSourceLabels['none'];
$androidAdminConfigured = isset($GLOBALS['mikhmon_api_key'])
    && is_string($GLOBALS['mikhmon_api_key']) && $GLOBALS['mikhmon_api_key'] !== '';

// Menu Aplikasi Telegram: metadata status SAJA — token/secret tidak
// dimasukkan ke HTML awal; Sambungkan/Tes/Putuskan lewat POST + CSRF
// ke handler di admin.php.
include_once(__DIR__ . '/../include/telegram_bot.php');
$tgStatus = mikhpay_tg_status();
$tgWebhookUrl = mikhpay_tg_webhook_url();
$tgStatusLabel = $tgStatus['connected']
    ? 'Terhubung' . ($tgStatus['username'] !== '' ? ' — @' . $tgStatus['username'] : '')
    : ($tgStatus['disabled'] ? 'Diputuskan (pemesanan via bot mati)' : 'Belum terhubung');
$tgSourceLabel = $tgStatus['token_source'] === 'database'
    ? 'Token tersimpan di pengaturan aplikasi. Kosongkan kolom token untuk memakai token tersimpan.'
    : ($tgStatus['token_source'] === 'env'
        ? 'Token dari .env.php (instalasi lama). Tekan Sambungkan untuk memindahkannya ke pengaturan aplikasi, atau tempel token baru.'
        : 'Belum ada token. Buat bot di @BotFather, salin tokennya, tempel di sini.');

// Menu Aplikasi WhatsApp: status SAJA di HTML awal — token jembatan
// tidak pernah dirender; dibuat sekali lewat POST + CSRF di admin.php.
include_once(__DIR__ . '/../include/whatsapp_bot.php');
$waStatus = mikhpay_wa_status();
$waStateLabels = array('connected' => 'Terhubung', 'qr' => 'Menunggu scan QR pairing',
    'connecting' => 'Menghubungkan…', 'offline' => 'Jembatan offline');
$waStatusLabel = !$waStatus['enabled'] ? 'Nonaktif'
    : (($waStateLabels[$waStatus['state']] ?? 'Offline')
        . ($waStatus['number'] !== '' ? ' — ' . $waStatus['number'] : ''));

// Load and group transactions + Calculate Sales Analytics (Omzet 30 hari & Paket Terlaris)
$dir = __DIR__ . '/../voucher/';
$files = array_merge(
    glob($dir . 'trans-*.json'),
    glob($dir . 'trans-*.php')
);

$pendingTransactions = [];
// Pembayaran ambigu yang ditahan untuk review admin (nominal cocok ke
// lebih dari satu pesanan pending — voucher belum diterbitkan).
$heldSettlements = [];
$heldFile = __DIR__ . '/../data/held_settlements.json';
if (file_exists($heldFile)) {
    $heldDecoded = json_decode(@file_get_contents($heldFile), true);
    if (is_array($heldDecoded)) $heldSettlements = $heldDecoded;
}
$historyTransactions = [];
$totalRevenue = 0;
$successCount = 0;
$dailySales = [];
for ($i = 29; $i >= 0; $i--) {
    $dailySales[date('Y-m-d', strtotime("-$i days"))] = 0;
}
$profileSales = [];

if (is_array($files)) {
    usort($files, function($a, $b) {
        return filemtime($b) - filemtime($a);
    });

    foreach ($files as $file) {
        $dataTrans = readTransactionFile($file);
        if (!$dataTrans) continue;

        $mtime = filemtime($file);
        $order = isset($dataTrans['order_id']) ? $dataTrans['order_id'] : basename($file, (strpos($file, '.php') !== false ? '.php' : '.json'));
        $status = isset($dataTrans['status']) ? $dataTrans['status'] : 'pending';
        $dataTrans['order_id'] = $order;
        $dataTrans['file_time'] = $mtime;

        $paidAt = isset($dataTrans['paid_at']) ? (int)$dataTrans['paid_at'] : (isset($dataTrans['created_at']) ? (int)$dataTrans['created_at'] : $mtime);
        if ($status === 'paid_pending_generate' || ($status === 'processing' && (time() - $paidAt) > 60)) {
            $pendingTransactions[] = $dataTrans;
        } elseif (count($historyTransactions) < 50) {
            $historyTransactions[] = $dataTrans;
        }

        if ($status === 'settlement' || $status === 'capture') {
            $price = isset($dataTrans['price']) ? (float)$dataTrans['price'] : 0.0;
            $profile = isset($dataTrans['profile']) ? $dataTrans['profile'] : 'Unknown';
            $time = isset($dataTrans['paid_at']) ? $dataTrans['paid_at'] : (isset($dataTrans['created_at']) ? $dataTrans['created_at'] : $mtime);

            $totalRevenue += $price;
            $successCount++;

            $dateStr = date('Y-m-d', $time);
            if (isset($dailySales[$dateStr])) {
                $dailySales[$dateStr] += $price;
            }

            if (!isset($profileSales[$profile])) {
                $profileSales[$profile] = ['revenue' => 0, 'count' => 0];
            }
            $profileSales[$profile]['revenue'] += $price;
            $profileSales[$profile]['count']++;
        }
    }
}

// Sort profile sales by count descending to show top packages
uasort($profileSales, function($a, $b) {
    return $b['count'] - $a['count'];
});
?>

<style>
/* Welcome Status Banner Styles — TETAP inline (gelombang 2i commit 1):
   aturan ini memakai <?= $portal_accent_color ?> (nilai dinamis dari
   Pengaturan Portal) sehingga tidak bisa dibekukan ke CSS statis.
   Aturan tab (.tab-*), .badge-status, .alert-box, dan toast sudah pindah
   ke css/modern-override.css (bagian "Gelombang 2i (1/2)", pelingkup
   .mp-billing). Blok <style> tab History/Logs/GoPay/Settings sudah pindah
   ke css/modern-override.css (bagian "Gelombang 2i (2/2)", pelingkup
   .mp-billing) — blok ini satu-satunya <style> yang tersisa di file. */
.dash-welcome {
    background: <?= $portal_accent_color ?> !important;
    /* Lapisan gelap di atas gradien agar teks putih tetap terbaca apapun warna aksen portal (mis. hijau muda). */
    background: linear-gradient(135deg, rgba(0, 0, 0, 0.38) 0%, rgba(0, 0, 0, 0.30) 100%), linear-gradient(135deg, <?= $portal_accent_color ?> 0%, color-mix(in srgb, <?= $portal_accent_color ?>, #000 25%) 50%, color-mix(in srgb, <?= $portal_accent_color ?>, #000 45%) 100%) !important;
    border-radius: 24px;
    padding: 36px 40px;
    margin-bottom: 28px;
    position: relative;
    overflow: hidden;
    border: none !important;
    box-shadow: 0 20px 40px -15px color-mix(in srgb, <?= $portal_accent_color ?>, transparent 60%) !important;
}
@media (max-width: 750px) {
    .dash-welcome {
        padding: 24px 28px !important;
        border-radius: 16px !important;
    }
    .dash-welcome h2 {
        font-size: 20px !important;
        margin-bottom: 12px !important;
    }
}
@media (max-width: 576px) {
    .dash-welcome-content {
        flex-direction: column !important;
        align-items: flex-start !important;
        gap: 20px !important;
    }
    .dash-welcome-time {
        align-self: flex-end !important;
    }
}
.dash-welcome::before {
    content: '';
    position: absolute;
    top: -80px;
    right: -80px;
    width: 320px;
    height: 320px;
    background: radial-gradient(circle, rgba(255, 255, 255, 0.25) 0%, transparent 70%);
    border-radius: 50%;
    pointer-events: none;
}
.dash-welcome::after {
    content: '';
    position: absolute;
    bottom: -100px;
    left: -60px;
    width: 360px;
    height: 360px;
    background: radial-gradient(circle, rgba(255, 255, 255, 0.15) 0%, transparent 70%);
    border-radius: 50%;
    pointer-events: none;
}
.dash-welcome-content {
    position: relative;
    z-index: 2;
    display: flex;
    justify-content: space-between;
    align-items: center;
    width: 100%;
}
.dash-welcome h2 {
    font-size: 28px;
    font-weight: 800;
    color: #ffffff !important;
    margin: 8px 0 16px 0;
    letter-spacing: -0.5px;
    text-shadow: 0 2px 4px rgba(0, 0, 0, 0.15);
}
.dash-welcome-tag {
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 1.5px;
    font-weight: 700;
    color: rgba(255, 255, 255, 0.8) !important;
}
.sync-status.connected {
    background: rgba(16, 185, 129, 0.22) !important;
    color: #a7f3d0 !important;
    border: 1px solid rgba(16, 185, 129, 0.35) !important;
    padding: 4px 14px !important;
    border-radius: 30px !important;
    font-size: 11px !important;
    font-weight: 700 !important;
    display: inline-flex !important;
    align-items: center !important;
    gap: 6px !important;
}
.sync-status.disconnected {
    background: rgba(239, 68, 68, 0.22) !important;
    color: #fca5a5 !important;
    border: 1px solid rgba(239, 68, 68, 0.35) !important;
    padding: 4px 14px !important;
    border-radius: 30px !important;
    font-size: 11px !important;
    font-weight: 700 !important;
    display: inline-flex !important;
    align-items: center !important;
    gap: 6px !important;
}
.status-dot.connected {
    background: #10B981 !important;
    box-shadow: 0 0 8px #10B981 !important;
}
.status-dot.disconnected {
    background: #EF4444 !important;
    box-shadow: 0 0 8px #EF4444 !important;
}
.dash-welcome-badges {
    display: flex;
    gap: 14px;
    flex-wrap: wrap;
}
.welcome-badge {
    background: rgba(255, 255, 255, 0.12) !important;
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    border: 1px solid rgba(255, 255, 255, 0.2) !important;
    color: #ffffff !important;
    padding: 10px 18px !important;
    border-radius: 14px !important;
    font-size: 13px !important;
    font-weight: 700 !important;
    display: inline-flex !important;
    align-items: center !important;
    gap: 8px !important;
    transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.05);
}
.welcome-badge:hover {
    background: rgba(255, 255, 255, 0.2) !important;
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(0, 0, 0, 0.1);
}
.dash-welcome-time {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    background: rgba(255, 255, 255, 0.15) !important;
    border: 1px solid rgba(255, 255, 255, 0.25) !important;
    width: 84px;
    height: 84px;
    border-radius: 50%;
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    box-shadow: 0 10px 25px rgba(0, 0, 0, 0.08);
    transition: all 0.3s ease;
}
.dash-welcome-time:hover {
    transform: rotate(15deg) scale(1.05);
    background: rgba(255, 255, 255, 0.2) !important;
}
.dash-welcome-time i {
    font-size: 32px;
    color: #ffffff;
    text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
}
.dash-welcome-time .time-date {
    font-size: 10px;
    font-weight: 800;
    color: rgba(255, 255, 255, 0.85);
    margin-top: 4px;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

</style>

<div class="row mp-billing">
    <div class="col-12">
        <div id="toastContainer" class="toast-container" aria-live="polite" aria-atomic="false"></div>
        
        <!-- Welcome Status Banner -->
        <div class="dash-welcome">
            <div class="dash-welcome-content">
                <div>
                    <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 8px; flex-wrap: wrap;">
                        <div class="dash-welcome-tag" style="margin-bottom: 0 !important;"><?= $_system_status ?></div>
                        <?php if (!empty($telegram_bot_token) && !empty($telegram_chat_id)): ?>
                            <div class="sync-status connected"><span class="status-dot connected"></span> <?= $_telegram_bot_active ?></div>
                        <?php else: ?>
                            <div class="sync-status disconnected"><span class="status-dot disconnected"></span> <?= $_telegram_config_required ?></div>
                        <?php endif; ?>
                    </div>
                    <h2><?= $_billing_manager ?></h2>
                    <div class="dash-welcome-badges">
                        <span class="welcome-badge"><i class="fa fa-clock-o"></i> <?= ($langid == 'id') ? 'Antrean' : 'Queue' ?>: <?= count($pendingTransactions) ?></span>
                        <span class="welcome-badge"><i class="fa fa-check-circle"></i> <?= ($langid == 'id') ? 'Sukses' : 'Success' ?>: <?= $successCount ?></span>
                        <span class="welcome-badge"><i class="fa fa-money"></i> Omzet: Rp <?= number_format($totalRevenue, 0, ',', '.') ?></span>
                    </div>
                </div>
                <div class="dash-welcome-time">
                    <i class="fa fa-credit-card"></i>
                    <div class="time-date">v<?= htmlspecialchars(defined('MIKHPAY_VERSION_SHORT') ? MIKHPAY_VERSION_SHORT : '3.2', ENT_QUOTES, 'UTF-8') ?></div>
                </div>
            </div>
        </div>

        <?php if (!empty($success_msg)): ?>
            <div class="alert-box success" role="status">
                <i class="fa fa-check-circle"></i>
                <div><?= htmlspecialchars($success_msg) ?></div>
            </div>
        <?php endif; ?>
        
        <?php if (!empty($error_msg)): ?>
            <div class="alert-box error" role="alert">
                <i class="fa fa-exclamation-circle"></i>
                <div><?= htmlspecialchars($error_msg) ?></div>
            </div>
        <?php endif; ?>

        <div class="tab-container">
            <div class="tab-headers" role="tablist" aria-label="Menu Pembayaran">
                <button type="button" role="tab" id="btn-tab-pending" aria-controls="tab-pending" aria-selected="true" tabindex="0" class="tab-header-btn active" onclick="openTab('tab-pending', this)">
                    <i class="fa fa-clock-o"></i> <?= $_pending_queue ?> (<?= count($pendingTransactions) ?>)
                </button>
                <button type="button" role="tab" id="btn-tab-analytics" aria-controls="tab-analytics" aria-selected="false" tabindex="-1" class="tab-header-btn" onclick="openTab('tab-analytics', this)">
                    <i class="fa fa-line-chart"></i> <?= $_sales_analytics ?>
                </button>
                <button type="button" role="tab" id="btn-tab-history" aria-controls="tab-history" aria-selected="false" tabindex="-1" class="tab-header-btn" onclick="openTab('tab-history', this)">
                    <i class="fa fa-history"></i> <?= $_transaction_history ?>
                </button>
                <button type="button" role="tab" id="btn-tab-logs" aria-controls="tab-logs" aria-selected="false" tabindex="-1" class="tab-header-btn" onclick="openTab('tab-logs', this)">
                    <i class="fa fa-terminal"></i> <?= $_activity_log ?> <span id="wsStatusBadge" class="mp-badge mp-badge-neutral" style="margin-left: 6px;">Mengecek...</span>
                </button>
                <button type="button" role="tab" id="btn-tab-gopay" aria-controls="tab-gopay" aria-selected="false" tabindex="-1" class="tab-header-btn" onclick="openTab('tab-gopay', this)">
                    <i class="fa fa-qrcode"></i> GoPay Merchant
                </button>
                <button type="button" role="tab" id="btn-tab-android" aria-controls="tab-android" aria-selected="false" tabindex="-1" class="tab-header-btn" onclick="openTab('tab-android', this)">
                    <i class="fa fa-android"></i> <?= $_android_app ?>
                </button>
                <button type="button" role="tab" id="btn-tab-telegram" aria-controls="tab-telegram" aria-selected="false" tabindex="-1" class="tab-header-btn" onclick="openTab('tab-telegram', this)">
                    <i class="fa fa-paper-plane"></i> <?= $_telegram_app ?>
                </button>
                <button type="button" role="tab" id="btn-tab-whatsapp" aria-controls="tab-whatsapp" aria-selected="false" tabindex="-1" class="tab-header-btn" onclick="openTab('tab-whatsapp', this)">
                    <i class="fa fa-whatsapp"></i> <?= $_whatsapp_app ?>
                </button>
                <button type="button" role="tab" id="btn-tab-settings" aria-controls="tab-settings" aria-selected="false" tabindex="-1" class="tab-header-btn" onclick="openTab('tab-settings', this)">
                    <i class="fa fa-sliders"></i> <?= $_settings ?>
                </button>
            </div>

            <!-- Panel Pending Transactions -->
            <div id="tab-pending" role="tabpanel" tabindex="0" aria-labelledby="btn-tab-pending" class="tab-panel active">
                <?php if (!empty($heldSettlements)): ?>
                    <div class="mp-card" style="margin-bottom: 16px;">
                        <div class="mp-card-header">
                            <h3><i class="fa fa-exclamation-triangle"></i> Pembayaran Ambigu — Perlu Review Admin (<?= count($heldSettlements) ?>)</h3>
                        </div>
                        <div class="mp-card-body">
                            <p style="margin-top: 0;">Nominal pembayaran di bawah cocok ke lebih dari satu pesanan pending, jadi voucher <strong>belum diterbitkan</strong> agar tidak jatuh ke orang yang salah. Hubungi pembeli untuk memastikan pesanan miliknya, lalu pilih pesanan yang benar.</p>
                            <?php foreach ($heldSettlements as $held): ?>
                                <div style="border-top: 1px solid #e5e7eb; padding: 10px 0;">
                                    <strong>Rp <?= number_format((int)($held['nominal'] ?? 0), 0, ',', '.') ?></strong>
                                    <span style="color: #6b7280;">— diterima <?= date("Y-m-d H:i:s", (int)($held['received_at'] ?? time())) ?> via <?= htmlspecialchars((string)($held['source'] ?? '')) ?></span>
                                    <div style="margin-top: 8px; display: flex; flex-wrap: wrap; gap: 8px;">
                                        <?php foreach (($held['candidate_order_ids'] ?? []) as $candidateId): ?>
                                            <form method="post" action="" style="display: inline;" onsubmit="return confirm('Selesaikan pembayaran ini ke pesanan <?= htmlspecialchars((string)$candidateId, ENT_QUOTES, 'UTF-8') ?>?');">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="resolve_held" />
                                                <input type="hidden" name="held_id" value="<?= htmlspecialchars((string)($held['id'] ?? '')) ?>" />
                                                <input type="hidden" name="order_id" value="<?= htmlspecialchars((string)$candidateId) ?>" />
                                                <button type="submit" class="btn bg-green" style="margin: 0; padding: 6px 12px; font-size: 12px;">
                                                    <i class="fa fa-check"></i> Milik <?= htmlspecialchars((string)$candidateId) ?>
                                                </button>
                                            </form>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
                <?php if (empty($pendingTransactions)): ?>
                    <div class="mp-card">
                        <div class="mp-card-body mp-empty">
                            <i class="fa fa-check-circle" style="color: #17966D !important;"></i>
                            <strong>
                                <?= $_queue_clean ?>
                            </strong>
                            <span>
                                <?= $_queue_clean_desc ?>
                            </span>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="mp-card">
                        <div class="mp-card-header">
                            <h3><i class="fa fa-clock-o"></i> <?= $_pending_queue_title ?></h3>
                        </div>
                        <div class="mp-card-body">
                            <div class="mp-table-wrap" tabindex="0" role="region" aria-label="Tabel antrean tertunda, geser horizontal untuk kolom lain">
                                <table class="mp-table">
                                    <thead>
                                        <tr>
                                            <th scope="col"><?= $_payment_time ?></th>
                                            <th scope="col"><?= $_order_id ?></th>
                                            <th scope="col"><?= $_router_session ?></th>
                                            <th scope="col"><?= $_package_profile ?></th>
                                            <th scope="col"><?= $_amount ?></th>
                                            <th scope="col" style="text-align: center;"><?= $_status ?></th>
                                            <th scope="col" style="text-align: center;"><?= $_action ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($pendingTransactions as $pt): ?>
                                            <tr>
                                                <td><?= date("Y-m-d H:i:s", isset($pt['paid_at']) ? $pt['paid_at'] : $pt['file_time']) ?></td>
                                                <td style="font-family: monospace; font-weight: bold;"><?= htmlspecialchars($pt['order_id']) ?></td>
                                                <td><span class="mp-badge mp-badge-info"><?= htmlspecialchars($pt['session']) ?></span></td>
                                                <td><strong><?= htmlspecialchars($pt['profile']) ?></strong></td>
                                                <td>Rp <?= number_format($pt['price'], 0, ',', '.') ?></td>
                                                <td style="text-align: center;">
                                                    <span class="badge-status paid_pending">Router Offline</span>
                                                </td>
                                                <td style="text-align: center;">
                                                    <form method="post" action="" style="display: inline;" onsubmit="this.querySelector('button[type=submit]').disabled = true;">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="retry" />
                                                        <input type="hidden" name="order_id" value="<?= htmlspecialchars($pt['order_id']) ?>" />
                                                        <button type="submit" class="btn bg-red mp-retry-btn" aria-label="<?= htmlspecialchars($_retry_generate . ' ' . $pt['order_id'], ENT_QUOTES, 'UTF-8') ?>" style="margin: 0; padding: 6px 12px; font-size: 12px;">
                                                            <i class="fa fa-refresh"></i> <?= $_retry_generate ?>
                                                        </button>
                                                    </form>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Panel Sales Analytics -->
            <div id="tab-analytics" role="tabpanel" tabindex="0" aria-labelledby="btn-tab-analytics" class="tab-panel">
                <!-- Summary Stats -->
                <div class="row" style="margin-bottom: 20px;">
                    <div class="col-4" style="display: flex !important; flex-direction: column !important;">
                        <div class="box bmh-75 box-bordered" style="height: 100%; padding: 16px !important; box-shadow: var(--shadow-card) !important; flex: 1 !important;">
                            <div class="box-group" style="display: flex !important; align-items: center !important;">
                                <div class="box-group-icon icon-cyan" style="color: #10b981 !important; background: rgba(16, 185, 129, 0.12) !important; width: 44px !important; height: 44px !important; border-radius: 50% !important; display: flex !important; align-items: center !important; justify-content: center !important; margin-right: 14px !important; flex-shrink: 0;"><i class="fa fa-money"></i></div>
                                <div class="box-group-area" style="flex: 1; text-align: left !important;">
                                    <div class="stat-title" style="font-size: 11px !important; font-weight: 700 !important; color: #6b7280 !important; text-transform: uppercase; letter-spacing: 0.8px; margin-bottom: 4px;"><?= ($langid == 'id') ? 'Total Omzet' : 'Total Revenue' ?></div>
                                    <div class="stat-main-val" style="font-size: 20px !important; font-weight: 800 !important; color: var(--success, #10b981) !important; margin-bottom: 3px; letter-spacing: -0.5px; line-height: 1.2;">Rp <?= number_format($totalRevenue, 0, ',', '.') ?></div>
                                    <div class="stat-sub-val" style="font-size: 11px !important; color: #6b7280 !important; font-weight: 500;"><?= ($langid == 'id') ? 'Semua transaksi sukses' : 'All successful transactions' ?></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-4" style="display: flex !important; flex-direction: column !important;">
                        <div class="box bmh-75 box-bordered" style="height: 100%; padding: 16px !important; box-shadow: var(--shadow-card) !important; flex: 1 !important;">
                            <div class="box-group" style="display: flex !important; align-items: center !important;">
                                <div class="box-group-icon icon-indigo" style="color: var(--primary) !important; background: var(--primary-glow) !important; width: 44px !important; height: 44px !important; border-radius: 50% !important; display: flex !important; align-items: center !important; justify-content: center !important; margin-right: 14px !important; flex-shrink: 0;"><i class="fa fa-check-circle"></i></div>
                                <div class="box-group-area" style="flex: 1; text-align: left !important;">
                                    <div class="stat-title" style="font-size: 11px !important; font-weight: 700 !important; color: #6b7280 !important; text-transform: uppercase; letter-spacing: 0.8px; margin-bottom: 4px;"><?= ($langid == 'id') ? 'Transaksi Sukses' : 'Successful' ?></div>
                                    <div class="stat-main-val" style="font-size: 20px !important; font-weight: 800 !important; color: var(--primary) !important; margin-bottom: 3px; letter-spacing: -0.5px; line-height: 1.2;"><?= $successCount ?></div>
                                    <div class="stat-sub-val" style="font-size: 11px !important; color: #6b7280 !important; font-weight: 500;"><?= ($langid == 'id') ? 'Voucher berhasil diterbitkan' : 'Vouchers generated' ?></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-4" style="display: flex !important; flex-direction: column !important;">
                        <div class="box bmh-75 box-bordered" style="height: 100%; padding: 16px !important; box-shadow: var(--shadow-card) !important; flex: 1 !important;">
                            <div class="box-group" style="display: flex !important; align-items: center !important;">
                                <div class="box-group-icon icon-violet" style="color: var(--danger) !important; background: rgba(211,64,83,0.12) !important; width: 44px !important; height: 44px !important; border-radius: 50% !important; display: flex !important; align-items: center !important; justify-content: center !important; margin-right: 14px !important; flex-shrink: 0;"><i class="fa fa-clock-o"></i></div>
                                <div class="box-group-area" style="flex: 1; text-align: left !important;">
                                    <div class="stat-title" style="font-size: 11px !important; font-weight: 700 !important; color: #6b7280 !important; text-transform: uppercase; letter-spacing: 0.8px; margin-bottom: 4px;"><?= ($langid == 'id') ? 'Antrean Tertunda' : 'Pending Queue' ?></div>
                                    <div class="stat-main-val" style="font-size: 20px !important; font-weight: 800 !important; color: var(--danger) !important; margin-bottom: 3px; letter-spacing: -0.5px; line-height: 1.2;"><?= count($pendingTransactions) ?></div>
                                    <div class="stat-sub-val" style="font-size: 11px !important; color: #6b7280 !important; font-weight: 500;"><?= ($langid == 'id') ? 'Menunggu router online' : 'Waiting for router' ?></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Charts -->
                <div class="row">
                    <div class="col-8">
                        <div class="mp-card">
                            <div class="mp-card-header">
                                <h3><i class="fa fa-line-chart"></i> <?= ($langid == 'id') ? 'Tren Omzet Harian (30 Hari)' : 'Daily Revenue (30 Days)' ?></h3>
                            </div>
                            <div class="mp-card-body" style="position: relative; min-height: 250px;">
                                <canvas id="dailySalesChart" role="img" aria-label="Grafik tren omzet harian 30 hari" style="max-height: 300px; width: 100%;"></canvas>
                                <div id="chart-offline-msg" style="display:none; text-align:center; padding:40px 20px; color:var(--text-muted);">
                                    <i class="fa fa-wifi" style="font-size:24px; margin-bottom:8px; display:block; opacity:0.4;"></i>
                                    <?= ($langid == 'id') ? 'Chart.js tidak termuat (offline).' : 'Chart.js could not load (offline).' ?>
                                    <div style="max-height:120px; overflow-y:auto; margin-top:10px; font-size:11px; font-family:monospace; text-align:left; background:var(--bg-card-hover); padding:10px; border-radius:var(--radius); border:1px solid var(--border-color);">
                                        <?php foreach($dailySales as $date => $rev): ?>
                                            <?php if($rev > 0): ?>
                                                <?= $date ?>: Rp <?= number_format($rev, 0, ',', '.') ?><br>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="mp-card">
                            <div class="mp-card-header">
                                <h3><i class="fa fa-pie-chart"></i> <?= ($langid == 'id') ? 'Distribusi Paket' : 'Top Packages' ?></h3>
                            </div>
                            <div class="mp-card-body" style="position: relative; min-height: 250px;">
                                <canvas id="profileSalesChart" role="img" aria-label="Grafik distribusi paket terjual" style="max-height: 300px; width: 100%;"></canvas>
                                <div id="doughnut-offline-msg" style="display:none; text-align:center; padding:40px 20px; color:var(--text-muted);">
                                    <i class="fa fa-wifi" style="font-size:24px; margin-bottom:8px; display:block; opacity:0.4;"></i>
                                    <?= ($langid == 'id') ? 'Chart.js tidak termuat.' : 'Chart.js could not load.' ?>
                                    <div style="max-height:120px; overflow-y:auto; margin-top:10px; font-size:11px; font-family:monospace; text-align:left; background:var(--bg-card-hover); padding:10px; border-radius:var(--radius); border:1px solid var(--border-color);">
                                        <?php foreach($profileSales as $prof => $pdata): ?>
                                            <?= htmlspecialchars($prof) ?>: <?= $pdata['count'] ?>x (Rp <?= number_format($pdata['revenue'], 0, ',', '.') ?>)<br>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Panel Transaction History -->
            <div id="tab-history" role="tabpanel" tabindex="0" aria-labelledby="btn-tab-history" class="tab-panel">
                <?php if (empty($historyTransactions)): ?>
                    <div class="mp-card">
                        <div class="mp-card-body mp-empty">
                            <i class="fa fa-folder-open" style="color: var(--text-muted) !important;"></i>
                            <span>
                                <?= ($langid == 'id') ? 'Belum ada riwayat transaksi.' : 'No transaction history available.' ?>
                            </span>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="mp-card">
                        <div class="mp-card-header">
                            <h3><i class="fa fa-history"></i> <?= ($langid == 'id') ? 'Riwayat Transaksi' : 'Transaction History' ?></h3>
                        </div>
                        <div class="mp-card-body">
                            <!-- Filter Status Dropdown -->
                            <div class="form-group" style="max-width: 250px; margin-bottom: 16px; display: flex; align-items: center; gap: 8px;">
                                <label for="historyStatusFilter" style="font-size: 13px; font-weight: 700; color: var(--text-muted); margin: 0; white-space: nowrap;">
                                    <i class="fa fa-filter"></i> Filter Status:
                                </label>
                                <select id="historyStatusFilter" class="form-control" onchange="filterHistoryTable()" style="padding: 6px 12px; border-radius: 8px; font-size: 13px; cursor: pointer;">
                                    <option value="all"><?= $_all_statuses ?></option>
                                    <option value="success"><?= $_paid_success ?></option>
                                    <option value="pending"><?= $_pending ?></option>
                                    <option value="failed"><?= $_failed_expired ?></option>
                                </select>
                            </div>
                            
                            <div class="mp-table-wrap" tabindex="0" role="region" aria-label="Tabel riwayat transaksi, geser horizontal untuk kolom lain">
                                <table class="mp-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Waktu Transaksi</th>
                                            <th scope="col">Order ID</th>
                                            <th scope="col">Sesi Router</th>
                                            <th scope="col">Paket / Profil</th>
                                            <th scope="col">Nominal</th>
                                            <th scope="col">Voucher (User / Pass)</th>
                                            <th scope="col" style="text-align: center;">Status</th>
                                        </tr>
                                    </thead>
                                    <tbody id="historyTableBody">
                                        <?php foreach ($historyTransactions as $ht): ?>
                                            <?php
                                            $stVal = isset($ht['status']) ? $ht['status'] : 'pending';
                                            $badgeClass = 'pending';
                                            $badgeLabel = $_pending;
                                            
                                            if ($stVal === 'settlement' || $stVal === 'capture') {
                                                $badgeClass = 'success';
                                                $badgeLabel = $_paid;
                                            } elseif ($stVal === 'failed') {
                                                $badgeClass = 'failed';
                                                $badgeLabel = $_failed;
                                            } elseif ($stVal === 'expired' || $stVal === 'cancelled' || mikhpay_order_is_expired($ht)) {
                                                // Pending lewat batas bayar (15 menit dari
                                                // created_at, aturan sama dengan chat)
                                                // tampil Expired, bukan Pending selamanya.
                                                $badgeClass = 'failed';
                                                $badgeLabel = $_expired;
                                            }
                                            ?>
                                            <tr data-status="<?= $badgeClass ?>">
                                                <td><?= date("Y-m-d H:i:s", isset($ht['paid_at']) ? $ht['paid_at'] : (isset($ht['created_at']) ? $ht['created_at'] : $ht['file_time'])) ?></td>
                                                <td style="font-family: monospace;"><?= htmlspecialchars($ht['order_id']) ?></td>
                                                <td><span class="mp-badge mp-badge-neutral"><?= htmlspecialchars($ht['session']) ?></span></td>
                                                <td><?= htmlspecialchars($ht['profile']) ?></td>
                                                <td>Rp <?= number_format($ht['price'], 0, ',', '.') ?></td>
                                                <td style="font-family: monospace; font-weight: bold;">
                                                    <?php if (isset($ht['username'])): ?>
                                                        <?= htmlspecialchars($ht['username']) ?> / <?= htmlspecialchars(isset($ht['password']) ? $ht['password'] : $ht['username']) ?>
                                                    <?php else: ?>
                                                        -
                                                    <?php endif; ?>
                                                </td>
                                                <td style="text-align: center;">
                                                    <span class="badge-status <?= $badgeClass ?>"><?= $badgeLabel ?></span>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div style="font-size: 11px; color: var(--text-muted); margin-top: 16px; text-align: left;">
                                * Menampilkan hingga 50 transaksi terbaru. Log transaksi di disk dibersihkan secara otomatis jika usia berkas lebih dari 2 hari.
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Panel Live Activity Logs -->
            <div id="tab-logs" role="tabpanel" tabindex="0" aria-labelledby="btn-tab-logs" class="tab-panel">
                <div class="mp-card">
                    <div class="mp-card-header">
                        <div class="console-header">
                            <h3><i class="fa fa-terminal"></i> Log Aktivitas Real-Time</h3>
                            <div style="display: flex; gap: 8px; align-items: center;">
                                <select id="logFilterLevel" aria-label="Filter level log" onchange="filterConsoleLogs()" class="form-control" style="padding: 4px 8px; font-size: 12px; border-radius: 6px; width: 130px; display: inline-block; height: auto; cursor: pointer; background: var(--input-bg); color: var(--text-main); border: 1px solid var(--border-color);">
                                    <option value="all">Semua Level</option>
                                    <option value="success">Sukses / Settlement</option>
                                    <option value="error">Error / Gagal</option>
                                    <option value="info">Info / <?= $_pending ?></option>
                                </select>
                                <button type="button" class="btn mp-btn-secondary" onclick="clearConsoleLogUI()" style="margin: 0; padding: 4px 10px; font-size: 12px;">
                                    <i class="fa fa-trash-o"></i> Clear UI
                                </button>
                            </div>
                        </div>
                    </div>
                    <div class="mp-card-body">
                        <div id="logsConsole" class="console-container" tabindex="0" role="region" aria-label="Konsol log aktivitas, dapat digulir">
                            <div class="console-line" style="color: #64748b;"><i class="fa fa-info-circle"></i> Memuat catatan log aktivitas...</div>
                        </div>
                        <div style="font-size: 11px; color: var(--text-muted); margin-top: 10px; text-align: left;">
                            * Menampilkan 30 aktivitas sistem terbaru. Log aktivitas disinkronkan secara otomatis.
                        </div>
                    </div>
                </div>
            </div>

            <!-- Panel GoPay Merchant Integration -->
            <div id="tab-gopay" role="tabpanel" tabindex="0" aria-labelledby="btn-tab-gopay" class="tab-panel">

                <!-- Header Info & Mode Explanation -->
                <div class="mp-card">
                    <div class="mp-card-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
                        <h3><i class="fa fa-qrcode" aria-hidden="true"></i> Integrasi GoPay Merchant</h3>
                        <?php if ($gopayStatus['is_connected'] && $gopayStatus['token_status'] === 'expired'): ?>
                            <div class="sync-status syncing"><span class="status-dot syncing"></span> Terhubung — Token Kedaluwarsa</div>
                        <?php elseif ($gopayStatus['is_connected']): ?>
                            <div class="sync-status connected"><span class="status-dot connected"></span> Terhubung: <?= htmlspecialchars(!empty($gopayStatus['merchant_name']) ? $gopayStatus['merchant_name'] : ($gopayStatus['phone'] ?: 'Manual Sesi')) ?></div>
                        <?php else: ?>
                            <div class="sync-status syncing"><span class="status-dot syncing"></span> Belum Terhubung</div>
                        <?php endif; ?>
                    </div>
                    <div class="mp-card-body">
                        <div class="gopay-guide-box">
                            <strong><i class="fa fa-info-circle"></i> Mode Verifikasi Fleksibel (Hybrid):</strong>
                            <div style="margin-top: 4px;">
                                Aplikasi Android <b>MikhPay Forwarder</b> di HP Anda <b>tidak perlu dihapus</b> dan <b>sama sekali tidak membebani server</b> karena hanya mengirim data saat ada transfer masuk. Anda dapat membiarkan Forwarder di HP tetap aktif untuk respon instan (&lt; 2 detik), sementara modul GoPay ini bertindak sebagai <b>safety net</b> yang otomatis menyapu transaksi jika notifikasi di HP Anda macet atau tidak muncul. Sistem MikhPay sudah dilengkapi proteksi kunci transaksi sehingga voucher dijamin tidak akan terbuat dobel.
                            </div>
                        </div>

                        <?php if (!$gopayStatus['is_connected']): ?>
                            <!-- Belum Terhubung: Tampilkan Form Koneksi -->
                            <div class="gopay-grid">
                                <!-- Metode 1: Login OTP Otomatis -->
                                <div class="gopay-info-card">
                                    <h4 style="margin: 0 0 14px 0; font-size: 15px; color: var(--text-main); display: flex; align-items: center; gap: 8px;">
                                        <i class="fa fa-mobile" style="font-size: 20px; color: #10B981;"></i> 
                                        Metode 1: Login via Nomor HP & OTP
                                     <span class="mp-badge mp-badge-success">Direkomendasikan</span></h4>
                                    <p style="font-size: 12px; color: var(--text-muted); margin-bottom: 16px;">
                                        Koneksikan langsung ke akun <b>com.gojek.gopaymerchant</b> Anda. Sistem akan meminta kode OTP via SMS atau WhatsApp.
                                    </p>

                                    <!-- Form Request OTP -->
                                    <form method="post" action="" style="margin-bottom: 16px;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="gopay_request_otp" />
                                        <div class="form-group" style="margin-bottom: 12px;">
                                            <label for="gopayPhone" style="font-size: 12px; font-weight: bold; color: var(--text-muted); display: block; margin-bottom: 6px;">Nomor HP Akun GoPay Merchant:</label>
                                            <input type="tel" inputmode="tel" autocomplete="tel" id="gopayPhone" name="phone" class="form-control" placeholder="Contoh: 08123456789 atau +628123456789" value="<?= isset($_SESSION['gopay_temp_phone']) ? htmlspecialchars($_SESSION['gopay_temp_phone']) : '' ?>" required style="height: 42px; font-size: 13px;" />
                                        </div>
                                        <button type="submit" class="btn bg-blue" style="width: 100%; padding: 10px; font-weight: bold; border-radius: 8px;">
                                            <i class="fa fa-paper-plane"></i> Kirim Kode OTP
                                        </button>
                                    </form>

                                    <?php if (isset($_SESSION['gopay_temp_otp_token'])): ?>
                                        <!-- Form Verifikasi OTP -->
                                        <div style="background: rgba(16, 185, 129, 0.08); border: 1px solid rgba(16, 185, 129, 0.3); border-radius: 8px; padding: 14px; margin-top: 14px;">
                                            <div style="font-size: 12px; font-weight: bold; color: #047857; margin-bottom: 8px;">
                                                <i class="fa fa-check-circle"></i> OTP Dikirim ke <?= htmlspecialchars($_SESSION['gopay_temp_phone']) ?>
                                            </div>
                                            <form method="post" action="">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="gopay_verify_otp" />
                                                <input type="hidden" name="otp_token" value="<?= htmlspecialchars($_SESSION['gopay_temp_otp_token']) ?>" />
                                                <div class="form-group" style="margin-bottom: 12px;">
                                                    <label for="gopayOtp" style="font-size: 12px; font-weight: bold; color: var(--text-muted); display: block; margin-bottom: 6px;">Masukkan Kode OTP (4-6 Digit):</label>
                                                    <input type="text" inputmode="numeric" autocomplete="one-time-code" id="gopayOtp" name="otp" maxlength="8" class="form-control" placeholder="1234" required style="height: 42px; font-size: 16px; font-weight: bold; letter-spacing: 4px; text-align: center;" />
                                                </div>
                                                <button type="submit" class="btn bg-green" style="width: 100%; padding: 10px; font-weight: bold; border-radius: 8px;">
                                                    <i class="fa fa-key"></i> Verifikasi & Hubungkan Akun
                                                </button>
                                            </form>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <!-- Metode 2: Input Manual Bearer Token -->
                                <div class="gopay-info-card">
                                    <h4 style="margin: 0 0 14px 0; font-size: 15px; color: var(--text-main); display: flex; align-items: center; gap: 8px;">
                                        <i class="fa fa-shield" style="font-size: 20px; color: #8B5CF6;"></i> 
                                        Metode 2: Input Token Manual (Bypass Captcha)
                                    </h4>
                                    <p style="font-size: 12px; color: var(--text-muted); margin-bottom: 16px;">
                                        Gunakan metode ini jika server Gojek memicu verifikasi captcha atau Anda telah memiliki Bearer Token sesi dari portal web GoBiz/GoPay.
                                    </p>

                                    <form method="post" action="">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="gopay_save_manual_token" />
                                        <div class="form-group" style="margin-bottom: 12px;">
                                            <label for="gopayToken" style="font-size: 12px; font-weight: bold; color: var(--text-muted); display: block; margin-bottom: 6px;">Bearer Access Token:</label>
                                            <textarea id="gopayToken" name="token" rows="3" autocomplete="off" class="form-control" placeholder="Contoh: eyJhbGciOiJSUzI1NiIs..." required style="font-family: monospace; font-size: 11px; height: auto; padding: 10px;"></textarea>
                                        </div>
                                        <div class="form-group" style="margin-bottom: 14px;">
                                            <label for="gopayPhoneManual" style="font-size: 12px; font-weight: bold; color: var(--text-muted); display: block; margin-bottom: 6px;">Nomor HP Terdaftar (Opsional):</label>
                                            <input type="tel" inputmode="tel" autocomplete="tel" id="gopayPhoneManual" name="phone" class="form-control" placeholder="08123456789" style="height: 42px; font-size: 13px;" />
                                        </div>
                                        <div class="form-group" style="margin-bottom: 14px;">
                                            <label for="gopayMerchantId" style="font-size: 12px; font-weight: bold; color: var(--text-muted); display: block; margin-bottom: 6px;">Merchant ID GoBiz (Opsional):</label>
                                            <input type="text" id="gopayMerchantId" name="merchant_id" class="form-control" placeholder="Contoh: G123456789" style="height: 42px; font-size: 13px;" />
                                            <div style="font-size: 11px; color: var(--text-muted); margin-top: 4px;">Isi langsung jika auto-deteksi nama toko di VPS/Hosting gagal.</div>
                                        </div>
                                        <button type="submit" class="btn mp-btn-secondary" style="width: 100%; padding: 10px; font-weight: bold; border-radius: 8px;">
                                            <i class="fa fa-save"></i> Simpan & Uji Token
                                        </button>
                                    </form>
                                </div>
                            </div>
                        <?php else: ?>
                            <!-- Sudah Terhubung: Tampilkan Detail & Kontrol -->
                            <div class="gopay-grid">
                                <!-- Status Akun & Tombol Aksi -->
                                <div class="gopay-info-card">
                                    <h4 style="margin: 0 0 14px 0; font-size: 15px; color: var(--text-main); display: flex; align-items: center; gap: 8px;">
                                        <?php if ($gopayStatus['token_status'] === 'expired'): ?>
                                            <i class="fa fa-exclamation-triangle" style="color: #EF4444;"></i> Status Akun GoPay Merchant
                                        <?php else: ?>
                                            <i class="fa fa-check-circle" style="color: #10B981;"></i> Status Akun GoPay Merchant
                                        <?php endif; ?>
                                    </h4>
                                    <?php if (!empty($gopayStatus['merchant_name'])): ?>
                                    <div class="gopay-stat-item">
                                        <span class="gopay-stat-label">Merchant GoBiz:</span>
                                        <span class="gopay-stat-val" style="font-weight: bold; color: var(--accent);"><?= htmlspecialchars($gopayStatus['merchant_name']) ?> <span style="font-size: 11px; opacity: 0.8;">(<?= htmlspecialchars($gopayStatus['merchant_id']) ?>)</span></span>
                                    </div>
                                    <?php endif; ?>
                                    <div class="gopay-stat-item">
                                        <span class="gopay-stat-label">Nomor HP Terdaftar:</span>
                                        <span class="gopay-stat-val"><?= htmlspecialchars($gopayStatus['phone'] ?: 'Manual Token') ?></span>
                                    </div>
                                    <div class="gopay-stat-item">
                                        <span class="gopay-stat-label">Metode Otentikasi:</span>
                                        <span class="gopay-stat-val"><?= ($gopayStatus['auth_mode'] === 'otp') ? 'Login OTP Otomatis' : 'Manual Bearer Token' ?></span>
                                    </div>
                                    <div class="gopay-stat-item">
                                        <span class="gopay-stat-label">Status Token:</span>
                                        <span class="gopay-stat-val">
                                            <?= ($gopayStatus['token_status'] === 'expired') ? '<span class="mp-badge mp-badge-danger">Kedaluwarsa (Perlu Refresh)</span>' : '<span class="mp-badge mp-badge-success">Aktif</span>' ?>
                                        </span>
                                    </div>
                                    <div class="gopay-stat-item">
                                        <span class="gopay-stat-label">Status Auto-Sync:</span>
                                        <span class="gopay-stat-val">
                                            <?= $gopayStatus['enabled'] ? '<span class="mp-badge mp-badge-success">Aktif</span>' : '<span class="mp-badge mp-badge-neutral">Nonaktif</span>' ?>
                                        </span>
                                    </div>
                                    <div class="gopay-stat-item">
                                        <span class="gopay-stat-label">Sinkronisasi Terakhir:</span>
                                        <span class="gopay-stat-val"><?= htmlspecialchars($gopayStatus['last_sync']) ?></span>
                                    </div>
                                    <div class="gopay-stat-item">
                                        <span class="gopay-stat-label">Token Sesi:</span>
                                        <span class="gopay-stat-val" style="font-family: monospace; font-size: 11px;"><?= htmlspecialchars($gopayStatus['token_preview']) ?></span>
                                    </div>

                                    <div style="margin-top: 18px; display: flex; gap: 10px; flex-wrap: wrap;">
                                        <form method="post" action="./admin.php?id=pending-transactions&tab=tab-gopay" style="flex: 1;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="gopay_sync_now" />
                                            <button type="submit" class="btn bg-blue" style="width: 100%; padding: 10px; font-weight: bold; border-radius: 8px;">
                                                <i class="fa fa-refresh"></i> Cek & Sinkronkan Sekarang
                                            </button>
                                        </form>
                                    </div>
                                    <!-- Zona berbahaya: dipisah jelas dari tombol aman di atas. -->
                                    <div style="margin-top: 16px; padding-top: 14px; border-top: 1px dashed var(--border-color);">
                                        <div style="font-size: 12px; color: var(--text-muted); margin-bottom: 8px;">Putuskan koneksi hanya bila ingin mengganti akun GoPay Merchant.</div>
                                        <form id="mp-gopay-disconnect-form" method="post" action="./admin.php?id=pending-transactions&tab=tab-gopay" onsubmit="mpConfirm('Putuskan GoPay', 'Yakin ingin memutuskan koneksi akun GoPay Merchant? Anda perlu menghubungkan ulang akun untuk memakai GoPay lagi.', 'Ya, Putuskan', function(){document.getElementById('mp-gopay-disconnect-form').submit();}); return false;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="gopay_disconnect" />
                                            <button type="submit" class="btn bg-red" style="padding: 10px 16px; font-weight: bold; border-radius: 8px;">
                                                <i class="fa fa-unlink"></i> Putuskan
                                            </button>
                                        </form>
                                    </div>
                                </div>

                                <!-- Pengaturan Auto-Sync Poller -->
                                <div class="gopay-info-card">
                                    <h4 style="margin: 0 0 14px 0; font-size: 15px; color: var(--text-main); display: flex; align-items: center; gap: 8px;">
                                        <i class="fa fa-sliders" style="color: #008BC9;"></i> Konfigurasi Auto-Sync Background
                                    </h4>
                                    <form method="post" action="./admin.php?id=pending-transactions&tab=tab-gopay">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="gopay_update_sync" />
                                        
                                        <div class="form-group" style="margin-bottom: 16px;">
                                            <label style="display: flex; align-items: center; gap: 10px; font-size: 13px; font-weight: 700; color: var(--text-main); cursor: pointer;">
                                                <input type="checkbox" name="gopay_sync_enabled" value="1" <?= $gopayStatus['enabled'] ? 'checked' : '' ?> style="width: 18px; height: 18px; cursor: pointer;" />
                                                Aktifkan Pemeriksaan Mutasi Otomatis (Auto-Sync)
                                            </label>
                                            <div style="font-size: 11px; color: var(--text-muted); margin-top: 4px; margin-left: 28px;">
                                                Secara otomatis mengambil mutasi transaksi terbaru dari GoPay untuk menyelesaikan transaksi pending.
                                            </div>
                                        </div>

                                        <div class="form-group" style="margin-bottom: 16px;">
                                            <label for="gopaySyncInterval" style="font-size: 12px; font-weight: bold; color: var(--text-muted); display: block; margin-bottom: 6px;">Interval Pengecekan (Detik):</label>
                                            <select id="gopaySyncInterval" name="gopay_sync_interval" class="form-control" style="height: 42px; font-size: 13px;">
                                                <option value="15" <?= ($gopayStatus['sync_interval'] == 15) ? 'selected' : '' ?>>15 Detik (Sangat Responsif)</option>
                                                <option value="30" <?= ($gopayStatus['sync_interval'] == 30) ? 'selected' : '' ?>>30 Detik (Direkomendasikan)</option>
                                                <option value="60" <?= ($gopayStatus['sync_interval'] == 60) ? 'selected' : '' ?>>60 Detik (Hemat Bandwidth)</option>
                                            </select>
                                        </div>

                                        <button type="submit" class="btn bg-green" style="width: 100%; padding: 10px; font-weight: bold; border-radius: 8px;">
                                            <i class="fa fa-save"></i> Simpan Konfigurasi Auto-Sync
                                        </button>
                                    </form>

                                    <!-- Panduan Task Scheduler / Cron -->
                                    <div style="margin-top: 18px; background: rgba(0,0,0,0.03); border-radius: 8px; padding: 12px; font-size: 11px; color: var(--text-muted);">
                                        <strong><i class="fa fa-terminal"></i> Otomasi 24 Jam via Cron (Linux) — jalankan setiap menit:</strong>
                                        <div style="margin-top: 4px; font-family: monospace; word-break: break-all; background: var(--bg-card); padding: 6px; border-radius: 4px; border: 1px solid var(--border-color);">
                                            */1 * * * * php "<?= realpath(__DIR__ . '/../process/gopay_sync.php') ?>"
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Tabel Mutasi GoPay Terkini -->
                            <div class="mp-card" style="margin-top: 10px;">
                                <div class="mp-card-header" style="display: flex; justify-content: space-between; align-items: center;">
                                    <h3><i class="fa fa-list"></i> Mutasi Transaksi Terakhir (Live dari GoPay)</h3>
                                    <span style="font-size: 12px; color: var(--text-muted);">Maks. 10 Transaksi Terbaru</span>
                                </div>
                                <div class="mp-card-body">
                                    <?php if (empty($gopayTransactions)): ?>
                                        <div class="mp-empty mp-empty-sm">
                                            <i class="fa fa-inbox"></i>
                                            <strong>Belum ada mutasi</strong>
                                            <span>Mutasi akan tampil setelah sinkronisasi berhasil. Tekan Cek &amp; Sinkronkan Sekarang untuk mencoba lagi.</span>
                                        </div>
                                    <?php else: ?>
                                        <div class="mp-table-wrap" tabindex="0" role="region" aria-label="Tabel mutasi GoPay, geser horizontal untuk kolom lain">
                                            <table class="mp-table">
                                                <thead>
                                                    <tr>
                                                        <th scope="col">Waktu Transaksi</th>
                                                        <th scope="col">ID Transaksi GoPay</th>
                                                        <th scope="col">Keterangan / Pengirim</th>
                                                        <th scope="col" style="text-align: center;">Tipe</th>
                                                        <th scope="col" style="text-align: center;">Status</th>
                                                        <th scope="col" style="text-align: right;">Nominal</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($gopayTransactions as $gt): ?>
                                                        <tr>
                                                            <td><?= htmlspecialchars($gt['time']) ?></td>
                                                            <td style="font-family: monospace; font-weight: bold; font-size: 12px;"><?= htmlspecialchars($gt['id']) ?></td>
                                                            <td><?= htmlspecialchars($gt['description']) ?></td>
                                                            <td style="text-align: center;">
                                                                <?php if ($gt['type'] === 'credit'): ?>
                                                                    <span class="mp-badge mp-badge-success">Masuk</span>
                                                                <?php else: ?>
                                                                    <span class="mp-badge mp-badge-neutral">Keluar</span>
                                                                <?php endif; ?>
                                                            </td>
                                                            <td style="text-align: center;">
                                                                <?php
                                                                $gtStatus = strtoupper((string) $gt['status']);
                                                                if (in_array($gtStatus, ['SETTLEMENT', 'SETTLED', 'SUCCESS', 'COMPLETED', 'CAPTURE'], true)) {
                                                                    $gtStatusClass = 'mp-badge-success';
                                                                } elseif (in_array($gtStatus, ['PENDING', 'PROCESSING'], true)) {
                                                                    $gtStatusClass = 'mp-badge-warning';
                                                                } elseif (in_array($gtStatus, ['EXPIRE', 'EXPIRED', 'CANCEL', 'CANCELLED', 'DENY', 'FAILED', 'FAILURE', 'REFUND', 'PARTIAL_REFUND'], true)) {
                                                                    $gtStatusClass = 'mp-badge-danger';
                                                                } else {
                                                                    $gtStatusClass = 'mp-badge-info';
                                                                }
                                                                ?>
                                                                <span class="mp-badge <?= $gtStatusClass ?>"><?= htmlspecialchars($gt['status']) ?></span>
                                                            </td>
                                                            <td style="text-align: right; font-weight: bold; font-family: monospace; font-size: 13px; color: var(--text-main);">
                                                                <?= ($gt['type'] === 'credit' ? '+' : '-') ?> Rp <?= number_format($gt['amount'], 0, ',', '.') ?>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Panel Aplikasi Android -->
            <div id="tab-android" role="tabpanel" tabindex="0" aria-labelledby="btn-tab-android" class="tab-panel">
                <div class="mp-card">
                    <div class="mp-card-header">
                        <h3><i class="fa fa-android"></i> Aplikasi Android (MikhPay-Forwarder)</h3>
                    </div>
                    <div class="mp-card-body">
                        <div class="gopay-guide-box">
                            Salin tiga nilai di bawah ini ke aplikasi MikhPay-Forwarder di HP. Nilai kunci tertutup secara bawaan dan hanya diambil saat Anda menekan <b>Tampilkan</b> atau <b>Salin</b> — jangan bagikan ke siapa pun.
                        </div>

                        <input type="hidden" id="mpAndroidCsrfToken" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>" />

                        <div class="mp-android-grid">
                            <div class="mp-android-field">
                                <label for="mpAndroidServerUrl">Alamat Server (Webhook URL)</label>
                                <div class="mp-android-control">
                                    <input class="mp-android-input" type="text" id="mpAndroidServerUrl" value="<?= htmlspecialchars($androidServerUrl, ENT_QUOTES, 'UTF-8') ?>" readonly />
                                    <button type="button" class="mp-android-btn" onclick="mpAndroidCopyServer(this)" aria-label="Salin Alamat Server"><i class="fa fa-copy"></i> Salin</button>
                                </div>
                                <div class="mp-android-hint">Isi ke kolom <b>Alamat Server</b> di aplikasi. Formatnya URL penuh endpoint <code>qris_verify.php</code>.</div>
                            </div>

                            <div class="mp-android-field">
                                <label for="mpAndroidWebhookToken">Token Webhook QRIS</label>
                                <div class="mp-android-control">
                                    <input class="mp-android-input" type="text" id="mpAndroidWebhookToken" value="<?= $androidWebhookSource === 'none' ? 'Belum diatur' : '••••••••••••••••' ?>" readonly data-revealed="0" autocomplete="off" />
                                    <button type="button" class="mp-android-btn" id="mpAndroidWebhookToggle" aria-label="Tampilkan Token Webhook QRIS" aria-pressed="false" onclick="mpAndroidToggleSecret('webhook', this)" <?= $androidWebhookSource === 'none' ? 'disabled' : '' ?>><i class="fa fa-eye"></i> Tampilkan</button>
                                    <button type="button" class="mp-android-btn" id="mpAndroidWebhookCopy" aria-label="Salin Token Webhook QRIS" onclick="mpAndroidCopySecret('webhook', this)" <?= $androidWebhookSource === 'none' ? 'disabled' : '' ?>><i class="fa fa-copy"></i> Salin</button>
                                    <button type="button" class="mp-android-btn<?= $androidWebhookSource === 'none' ? ' mp-android-btn-primary' : '' ?>" onclick="mpAndroidGenerateWebhookToken(this)"><i class="fa fa-refresh"></i> Buat Token Baru</button>
                                </div>
                                <div class="mp-android-hint" id="mpAndroidWebhookSource"><?= htmlspecialchars($androidWebhookSourceLabel, ENT_QUOTES, 'UTF-8') ?></div>
                                <div class="mp-android-hint">Isi ke kolom pertama <b>Token Webhook QRIS (Token Rahasia)</b> di aplikasi.</div>
                            </div>

                            <div class="mp-android-field">
                                <label for="mpAndroidAdminKey">API Key Admin</label>
                                <div class="mp-android-control">
                                    <input class="mp-android-input" type="text" id="mpAndroidAdminKey" value="<?= $androidAdminConfigured ? '••••••••••••••••' : 'Belum diatur' ?>" readonly data-revealed="0" autocomplete="off" />
                                    <button type="button" class="mp-android-btn" id="mpAndroidAdminToggle" aria-label="Tampilkan API Key Admin" aria-pressed="false" onclick="mpAndroidToggleSecret('admin', this)" <?= $androidAdminConfigured ? '' : 'disabled' ?>><i class="fa fa-eye"></i> Tampilkan</button>
                                    <button type="button" class="mp-android-btn" aria-label="Salin API Key Admin" onclick="mpAndroidCopySecret('admin', this)" <?= $androidAdminConfigured ? '' : 'disabled' ?>><i class="fa fa-copy"></i> Salin</button>
                                </div>
                                <div class="mp-android-hint"><?= $androidAdminConfigured ? 'Sumber: .env.php (MIKHMON_API_KEY). Menu ini hanya menampilkan; rotasi API key admin adalah langkah terpisah.' : 'Belum diatur. Isi MIKHMON_API_KEY pada berkas konfigurasi server (.env.php), lalu muat ulang halaman ini.' ?></div>
                                <div class="mp-android-hint">Isi ke kolom kedua <b>API Key Admin (Upload Token GoPay)</b> di aplikasi. Jangan tertukar dengan token webhook.</div>
                            </div>
                        </div>

                        <div class="mp-android-steps">
                            <strong>Cara menghubungkan:</strong>
                            <ol>
                                <li>Di aplikasi Android, isi <b>Alamat Server</b>, <b>Token Webhook QRIS</b>, dan <b>API Key Admin</b> dari menu ini, lalu tekan <b>Simpan Pengaturan</b>.</li>
                                <li>Tekan <b>Tes Koneksi</b> di aplikasi dan pastikan hasilnya berhasil.</li>
                                <li>Login GoBiz dari aplikasi agar token GoPay tersinkron ke server.</li>
                            </ol>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Panel Aplikasi Telegram -->
            <div id="tab-telegram" role="tabpanel" tabindex="0" aria-labelledby="btn-tab-telegram" class="tab-panel">
                <div class="mp-card">
                    <div class="mp-card-header">
                        <h3><i class="fa fa-paper-plane"></i> Aplikasi Telegram (Bot Pemesanan Voucher)</h3>
                    </div>
                    <div class="mp-card-body">
                        <div class="gopay-guide-box">
                            Pelanggan pesan voucher lewat bot Telegram Anda: pilih paket, bayar QRIS, kode voucher dikirim ke chat. Cukup tempel token bot lalu tekan <b>Sambungkan</b> — server memvalidasi token, membuat secret, dan memasang webhook sendiri. Token tidak ditampilkan kembali di halaman ini; jangan bagikan ke siapa pun.
                        </div>

                        <div class="mp-android-grid">
                            <div class="mp-android-field">
                                <label for="mpTgStatus">Status Bot</label>
                                <div class="mp-android-control">
                                    <input class="mp-android-input" type="text" id="mpTgStatus" value="<?= htmlspecialchars($tgStatusLabel, ENT_QUOTES, 'UTF-8') ?>" readonly />
                                    <button type="button" class="mp-android-btn" id="mpTgTestBtn" onclick="mpTgAction('telegram_bot_test', this)" <?= $tgStatus['connected'] ? '' : 'disabled' ?>><i class="fa fa-check-circle"></i> Tes Koneksi</button>
                                    <button type="button" class="mp-android-btn mp-btn-danger-ghost" id="mpTgDisconnectBtn" onclick="mpTgDisconnect(this)" <?= $tgStatus['connected'] ? '' : 'disabled' ?>><i class="fa fa-unlink"></i> Putuskan</button>
                                </div>
                                <div class="mp-android-hint" id="mpTgSource"><?= htmlspecialchars($tgSourceLabel, ENT_QUOTES, 'UTF-8') ?></div>
                            </div>

                            <div class="mp-android-field">
                                <label for="mpTgWebhookUrl">Alamat Webhook (dipasang otomatis)</label>
                                <div class="mp-android-control">
                                    <input class="mp-android-input" type="url" id="mpTgWebhookUrl" value="<?= htmlspecialchars($tgWebhookUrl, ENT_QUOTES, 'UTF-8') ?>" placeholder="https://domain-anda.com/telegram_webhook.php" autocomplete="off" />
                                </div>
                                <div class="mp-android-hint">Terisi otomatis dari alamat panel ini, termasuk di belakang tunnel/proxy HTTPS. Telegram mewajibkan HTTPS; bila alamat di atas belum benar (mis. panel dibuka lewat alamat lokal), ganti dengan alamat HTTPS publik instalasi ini lalu tekan Sambungkan — alamatnya tersimpan.</div>
                            </div>

                            <div class="mp-android-field">
                                <label for="mpTgAdminIds">ID Admin Telegram (buat voucher &amp; putuskan koneksi)</label>
                                <div class="mp-android-control">
                                    <input class="mp-android-input" type="text" id="mpTgAdminIds" value="<?= htmlspecialchars($settingsModel->get('telegram_admin_ids', ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="123456789, 987654321" inputmode="numeric" autocomplete="off" />
                                    <button type="button" class="mp-android-btn mp-android-btn-primary" onclick="mpTgAction('telegram_admin_ids_save', this)"><i class="fa fa-save"></i> Simpan</button>
                                </div>
                                <div class="mp-android-hint">ID Telegram admin, pisahkan koma bila lebih dari satu. Admin terdeteksi bisa ketik <b>/buatvoucher</b> di bot untuk membuat voucher tanpa bayar dan tanpa login web, serta <b>/putuskan</b> untuk melihat daftar voucher yang sedang online dan memutuskan koneksi voucher siapa saja (dengan konfirmasi; atau <b>/putuskan &lt;kode voucher&gt;</b> langsung); non-admin ditolak. Chat ID notifikasi admin (Pengaturan &gt; Telegram &amp; Retensi) otomatis ikut terdeteksi. Lihat ID Anda lewat bot @userinfobot.</div>
                            </div>

                            <div class="mp-android-field">
                                <label for="mpTgToken">Token Bot (dari @BotFather)</label>
                                <div class="mp-android-control">
                                    <input class="mp-android-input" type="password" id="mpTgToken" value="" placeholder="123456789:ABCdef..." autocomplete="off" />
                                    <button type="button" class="mp-android-btn mp-android-btn-primary" onclick="mpTgAction('telegram_bot_connect', this)"><i class="fa fa-plug"></i> Sambungkan</button>
                                </div>
                                <div class="mp-android-hint">Kosongkan bila token sudah tersimpan dan Anda hanya ingin memasang ulang webhook. Token yang sama juga dipakai notifikasi admin (Chat ID di Pengaturan &gt; Telegram &amp; Retensi).</div>
                            </div>
                        </div>

                        <div class="mp-android-steps">
                            <strong>Cara menghubungkan:</strong>
                            <ol>
                                <li>Di Telegram buka <b>@BotFather</b>, kirim <b>/newbot</b>, ikuti petunjuknya, lalu salin token bot.</li>
                                <li>Tempel token di kolom di atas dan tekan <b>Sambungkan</b>.</li>
                                <li>Buka bot Anda di Telegram, ketik <b>/start</b>, dan uji beli paket termurah sampai kode voucher masuk chat.</li>
                            </ol>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Panel Aplikasi WhatsApp -->
            <div id="tab-whatsapp" role="tabpanel" tabindex="0" aria-labelledby="btn-tab-whatsapp" class="tab-panel">
                <div class="mp-card">
                    <div class="mp-card-header">
                        <h3><i class="fa fa-whatsapp"></i> Aplikasi WhatsApp (Bot Pemesanan Voucher)</h3>
                    </div>
                    <div class="mp-card-body">
                        <div style="border:2px solid #dc2626;background:#fef2f2;color:#7f1d1d;border-radius:10px;padding:14px 16px;margin-bottom:16px;">
                            <strong style="font-size:15px;">⚠️ PERINGATAN RAWAN BANNED — BACA DULU</strong>
                            <ul style="margin:8px 0 0 18px;padding:0;line-height:1.55;">
                                <li>Bot WhatsApp ini memakai <strong>jalur tidak resmi</strong> (program jembatan Baileys yang meniru WhatsApp Web), bukan API resmi WhatsApp/Meta.</li>
                                <li>Nomor WhatsApp yang dipakai <strong>bisa dibanned permanen oleh WhatsApp</strong> kapan saja, tanpa pemberitahuan.</li>
                                <li>Gunakan <strong>nomor khusus bot</strong>, jangan nomor utama/pribadi/usaha yang penting. Nomor yang dibanned biasanya tidak bisa dipulihkan.</li>
                                <li><strong>Risiko banned sepenuhnya ditanggung pengguna.</strong> MikhPay dan pembuatnya tidak bertanggung jawab atas nomor yang dibanned, kehilangan chat, atau kerugian lain akibat fitur ini.</li>
                                <li>Fitur ini <strong>nonaktif secara bawaan</strong>. Aktifkan hanya bila Anda memahami dan menerima risiko di atas.</li>
                            </ul>
                            <label style="display:flex;gap:8px;align-items:flex-start;margin-top:12px;font-weight:600;cursor:pointer;">
                                <input type="checkbox" id="mpWaRiskAck" <?= $waStatus['risk_ack'] ? 'checked' : '' ?> style="margin-top:3px;">
                                <span>Saya memahami peringatan di atas: jalur ini tidak resmi, nomor bot bisa dibanned permanen oleh WhatsApp, saya memakai nomor khusus bot, dan risikonya saya tanggung sendiri — bukan tanggung jawab MikhPay.</span>
                            </label>
                        </div>

                        <div class="mp-android-grid">
                            <div class="mp-android-field">
                                <label for="mpWaStatus">Status Bot WhatsApp</label>
                                <div class="mp-android-control">
                                    <input class="mp-android-input" type="text" id="mpWaStatus" value="<?= htmlspecialchars($waStatusLabel, ENT_QUOTES, 'UTF-8') ?>" readonly />
                                    <button type="button" class="mp-android-btn mp-android-btn-primary" id="mpWaEnableBtn" onclick="mpWaAction('whatsapp_bot_enable', this)" <?= $waStatus['enabled'] ? 'disabled' : '' ?>><i class="fa fa-power-off"></i> Aktifkan</button>
                                    <button type="button" class="mp-android-btn mp-btn-danger-ghost" id="mpWaDisableBtn" onclick="mpWaAction('whatsapp_bot_disable', this)" <?= $waStatus['enabled'] ? '' : 'disabled' ?>><i class="fa fa-ban"></i> Nonaktifkan</button>
                                </div>
                                <div class="mp-android-hint">Pelanggan chat ke nomor bot, pilih paket, bayar QRIS, kode voucher dikirim ke chat — sama seperti bot Telegram. Bot hanya membalas chat masuk, tidak broadcast.</div>
                            </div>

                            <div class="mp-android-field">
                                <label>Token Jembatan (whatsapp-bridge)</label>
                                <div class="mp-android-control">
                                    <input class="mp-android-input" type="text" id="mpWaToken" value="" placeholder="<?= $waStatus['has_token'] ? '•••••••• (tersimpan, hanya ditampilkan sekali saat dibuat)' : 'Belum dibuat — dibuat otomatis saat Aktifkan' ?>" readonly autocomplete="off" />
                                    <button type="button" class="mp-android-btn" onclick="mpWaAction('whatsapp_bridge_token_generate', this)"><i class="fa fa-refresh"></i> Buat Token Baru</button>
                                </div>
                                <div class="mp-android-hint">Token hanya ditampilkan <strong>sekali</strong> saat dibuat. Salin ke konfigurasi <code>whatsapp-bridge</code> di server Anda (MIKHPAY_BRIDGE_TOKEN). Membuat token baru membatalkan token lama.</div>
                            </div>

                            <div class="mp-android-field">
                                <label>QR Pairing WhatsApp</label>
                                <div class="mp-android-control" style="align-items:flex-start;">
                                    <img id="mpWaQr" alt="QR pairing WhatsApp" style="width:220px;height:220px;border:1px solid #e5e7eb;border-radius:10px;display:none;background:#fff;" />
                                    <div class="mp-android-hint" id="mpWaQrHint">QR muncul di sini saat jembatan berjalan dan menunggu pairing. Scan dari HP nomor bot: WhatsApp &gt; Perangkat tertaut &gt; Tautkan perangkat.</div>
                                </div>
                            </div>

                            <div class="mp-android-field">
                                <label for="mpWaPairNumber">Pairing Pakai Nomor HP (Kode 8 Digit)</label>
                                <div class="mp-android-control">
                                    <input class="mp-android-input" type="tel" id="mpWaPairNumber" placeholder="Nomor HP bot, mis. 0812xxxxxxx" autocomplete="off" inputmode="tel" />
                                    <button type="button" class="mp-android-btn mp-android-btn-primary" onclick="mpWaAction('whatsapp_pairing_request', this)"><i class="fa fa-key"></i> Minta Kode</button>
                                </div>
                                <div id="mpWaPairCode" style="display:none;font-size:28px;font-weight:700;letter-spacing:4px;margin-top:8px;"></div>
                                <div class="mp-android-hint" id="mpWaPairHint">Alternatif tanpa scan QR: isi nomor khusus bot, tekan Minta Kode, lalu ketik kode 8 digit yang muncul di HP nomor bot: WhatsApp &gt; Perangkat tertaut &gt; Tautkan dengan nomor telepon. Kode cepat kedaluwarsa — minta ulang bila gagal.</div>
                            </div>
                        </div>

                        <div class="mp-android-steps">
                            <strong>Cara menghubungkan:</strong>
                            <ol>
                                <li>Siapkan <strong>nomor WhatsApp khusus bot</strong> (bukan nomor utama), baca peringatan di atas, centang persetujuan, lalu tekan <strong>Aktifkan</strong>.</li>
                                <li>Salin token jembatan yang tampil sekali itu, jalankan program <code>whatsapp-bridge</code> di server yang sama (panduan: <code>docs/whatsapp-bot.md</code>).</li>
                                <li>Pairing dari HP nomor bot: scan QR yang muncul di halaman ini, <strong>atau</strong> pakai nomor HP — isi nomor bot, tekan <strong>Minta Kode</strong>, lalu ketik kode 8 digitnya di WhatsApp &gt; Perangkat tertaut &gt; Tautkan dengan nomor telepon.</li>
                                <li>Uji dari nomor lain: chat <b>menu</b> ke nomor bot, beli paket termurah sampai kode voucher masuk chat.</li>
                            </ol>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Panel Settings & Backup -->
            <div id="tab-settings" role="tabpanel" tabindex="0" aria-labelledby="btn-tab-settings" class="tab-panel">

                <div class="mp-card">
                    <div class="mp-card-header">
                        <h3 class="card-title"><i class="fa fa-sliders"></i> <?= ($langid == 'id') ? 'Pengaturan & Backup' : 'Settings & Backup' ?></h3>
                    </div>
                    <div class="mp-card-body">
                        
                        <!-- Segmented local sub-tabs navigation -->
                        <div class="settings-subtabs-nav" role="tablist" aria-label="Submenu Pengaturan">
                            <button type="button" role="tab" id="btn-subtab-portal" aria-controls="subtab-portal" aria-selected="true" tabindex="0" class="subtab-btn active" onclick="openSubTab('subtab-portal', this)">
                                <i class="fa fa-paint-brush"></i> <?= ($langid == 'id') ? 'Portal Pelanggan' : 'Customer Portal' ?>
                            </button>
                            <button type="button" role="tab" id="btn-subtab-telegram" aria-controls="subtab-telegram" aria-selected="false" tabindex="-1" class="subtab-btn" onclick="openSubTab('subtab-telegram', this)">
                                <i class="fa fa-paper-plane"></i> <?= ($langid == 'id') ? 'Telegram & Retensi' : 'Telegram & Retention' ?>
                            </button>
                            <button type="button" role="tab" id="btn-subtab-backup" aria-controls="subtab-backup" aria-selected="false" tabindex="-1" class="subtab-btn" onclick="openSubTab('subtab-backup', this)">
                                <i class="fa fa-file-archive-o"></i> Backup Data
                            </button>
                        </div>

                        <!-- Subtab 1: Portal Pelanggan -->
                        <div id="subtab-portal" role="tabpanel" tabindex="0" aria-labelledby="btn-subtab-portal" class="subtab-panel active">
                            <form method="post" action="" autocomplete="off">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="save_settings" />
                                <input type="hidden" name="telegram_bot_token" value="" />
                                <input type="hidden" name="telegram_chat_id" value="<?= htmlspecialchars($telegram_chat_id) ?>" />
                                <input type="hidden" name="log_retention_days" value="<?= $log_retention_days ?>" />

                                <div class="subtab-panel-title">Tampilan & Informasi Kontak Portal</div>

                                <div class="settings-form-grid">
                                    <div class="form-group">
                                        <label for="portal_title">Judul Portal</label>
                                        <input class="form-control" type="text" id="portal_title" name="portal_title" value="<?= htmlspecialchars($portal_title) ?>" required placeholder="Masukkan judul portal"/>
                                    </div>
                                    
                                    <div class="form-group">
                                        <label for="portal_logo_url">URL Logo (Opsional)</label>
                                        <input class="form-control" type="url" inputmode="url" id="portal_logo_url" name="portal_logo_url" autocomplete="url" value="<?= htmlspecialchars($portal_logo_url) ?>" placeholder="https://domain.com/logo.png"/>
                                    </div>

                                    <div class="form-group">
                                        <label for="portal_accent_color">Warna Aksen</label>
                                        <div class="mt-color-row">
                                            <input type="color" id="portal_accent_color" name="portal_accent_color" value="<?= htmlspecialchars($portal_accent_color) ?>" oninput="this.nextElementSibling.textContent = this.value.toUpperCase()"/>
                                            <span><?= htmlspecialchars(strtoupper($portal_accent_color)) ?></span>
                                        </div>
                                    </div>

                                    <div class="form-group">
                                        <label for="portal_support_wa">WhatsApp Support</label>
                                        <input class="form-control" type="tel" inputmode="tel" id="portal_support_wa" name="portal_support_wa" autocomplete="tel" value="<?= htmlspecialchars($portal_support_wa) ?>" placeholder="Contoh: +628123456789"/>
                                    </div>

                                    <div class="form-group">
                                        <label for="portal_support_telegram">Telegram Support</label>
                                        <input class="form-control" type="text" id="portal_support_telegram" name="portal_support_telegram" value="<?= htmlspecialchars($portal_support_telegram) ?>" placeholder="Username Telegram tanpa @"/>
                                    </div>

                                    <div class="form-group">
                                        <label for="portal_support_email">Email Resmi Support</label>
                                        <input class="form-control" type="email" id="portal_support_email" name="portal_support_email" autocomplete="email" value="<?= htmlspecialchars($portal_support_email) ?>" placeholder="support@domain.my.id"/>
                                    </div>

                                    <div class="form-group settings-form-full">
                                        <label for="portal_operational_hours">Jam Operasional Support</label>
                                        <input class="form-control" type="text" id="portal_operational_hours" name="portal_operational_hours" value="<?= htmlspecialchars($portal_operational_hours) ?>" placeholder="Contoh: Setiap Hari: 08.00 WIB - 22.00 WIB"/>
                                    </div>

                                    <div class="form-group settings-form-full">
                                        <label for="portal_office_address">Alamat Kantor</label>
                                        <textarea class="form-control" id="portal_office_address" name="portal_office_address" rows="3" style="resize: vertical; min-height: 80px;" placeholder="Tuliskan Alamat Kantor Pusat / Cabang..."><?= htmlspecialchars($portal_office_address) ?></textarea>
                                    </div>

                                    <div class="settings-form-full">
                                        <button type="submit" class="btn-modern-settings btn-save">
                                            <i class="fa fa-save"></i> Simpan Pengaturan Portal
                                        </button>
                                    </div>
                                </div>
                            </form>
                        </div>

                        <!-- Subtab 2: Telegram Bot & Retensi Log -->
                        <div id="subtab-telegram" role="tabpanel" tabindex="0" aria-labelledby="btn-subtab-telegram" class="subtab-panel">
                            
                            <!-- Bot Credentials Form -->
                            <form method="post" action="" autocomplete="off" style="margin-bottom: 24px;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="save_settings" />
                                <input type="hidden" name="portal_title" value="<?= htmlspecialchars($portal_title) ?>" />
                                <input type="hidden" name="portal_logo_url" value="<?= htmlspecialchars($portal_logo_url) ?>" />
                                <input type="hidden" name="portal_accent_color" value="<?= htmlspecialchars($portal_accent_color) ?>" />
                                <input type="hidden" name="portal_support_wa" value="<?= htmlspecialchars($portal_support_wa) ?>" />
                                <input type="hidden" name="portal_support_telegram" value="<?= htmlspecialchars($portal_support_telegram) ?>" />
                                <input type="hidden" name="portal_support_email" value="<?= htmlspecialchars($portal_support_email) ?>" />
                                <input type="hidden" name="portal_office_address" value="<?= htmlspecialchars($portal_office_address) ?>" />
                                <input type="hidden" name="portal_operational_hours" value="<?= htmlspecialchars($portal_operational_hours) ?>" />
                                <input type="hidden" name="log_retention_days" value="<?= $log_retention_days ?>" />

                                <div class="subtab-panel-title">Pengaturan Bot Notifikasi</div>
                                <div class="mt-hint" style="margin-bottom: 16px;">Bot pemesanan voucher pelanggan diatur di tab <b>Aplikasi Telegram</b>; di sini hanya Chat ID untuk notifikasi admin.</div>

                                <div class="settings-form-grid">
                                    <div class="form-group">
                                        <label for="telegram_bot_token">Bot Token</label>
                                        <input class="form-control" type="password" id="telegram_bot_token" name="telegram_bot_token" value="" autocomplete="off" placeholder="<?= !empty($telegram_bot_token) ? '•••••••• (tersimpan, kosongkan bila tidak diganti)' : '123456789:ABCdef...' ?>"/>
                                    </div>
                                    
                                    <div class="form-group">
                                        <label for="telegram_chat_id">Chat ID</label>
                                        <input class="form-control" type="text" id="telegram_chat_id" name="telegram_chat_id" inputmode="numeric" autocomplete="off" value="<?= htmlspecialchars($telegram_chat_id) ?>" placeholder="987654321"/>
                                    </div>

                                    <div class="settings-form-full mt-hint" style="margin-top: -8px; margin-bottom: 16px;">
                                        Tips: Buat bot via <a href="https://t.me/BotFather" target="_blank" rel="noopener noreferrer" style="font-weight: 700; color: var(--primary);">@BotFather</a> · Dapatkan Chat ID Anda via <a href="https://t.me/userinfobot" target="_blank" rel="noopener noreferrer" style="font-weight: 700; color: var(--primary);">@userinfobot</a>
                                    </div>

                                    <div class="settings-form-full">
                                        <button type="submit" class="btn-modern-settings btn-save">
                                            <i class="fa fa-save"></i> Simpan Pengaturan Bot
                                        </button>
                                    </div>
                                </div>
                            </form>

                            <!-- Test Telegram Notification -->
                            <hr style="border: 0; border-top: 1px solid var(--border-color); margin: 28px 0;">
                            <div style="margin-bottom: 24px;">
                                <div class="subtab-panel-title">Uji Coba Notifikasi</div>
                                <?php if (!empty($telegram_bot_token) && !empty($telegram_chat_id)): ?>
                                    <p style="font-size: 13px; color: var(--text-muted); margin-bottom: 16px; text-align: left;">Kirim pesan uji coba ke Telegram Anda untuk memastikan kredensial bot Telegram di atas sudah benar.</p>
                                    <button type="submit" form="testTelegramForm" class="btn-modern-settings btn-test">
                                        <i class="fa fa-paper-plane"></i> Kirim Test Notifikasi ke Telegram
                                    </button>
                                <?php else: ?>
                                    <p style="font-size: 13px; color: var(--text-muted); margin-bottom: 16px; text-align: left;">Isi Bot Token dan Chat ID di atas lalu simpan untuk menguji notifikasi.</p>
                                    <button type="button" class="btn-modern-settings btn-test" disabled aria-disabled="true" style="opacity: 0.55; cursor: not-allowed;">
                                        <i class="fa fa-paper-plane"></i> Kirim Test Notifikasi ke Telegram
                                    </button>
                                <?php endif; ?>
                            </div>

                            <!-- Log Retention Form -->
                            <hr style="border: 0; border-top: 1px solid var(--border-color); margin: 28px 0;">
                            <form method="post" action="" style="margin: 0;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="save_settings" />
                                <input type="hidden" name="telegram_bot_token" value="" />
                                <input type="hidden" name="telegram_chat_id" value="<?= htmlspecialchars($telegram_chat_id) ?>" />
                                <input type="hidden" name="portal_title" value="<?= htmlspecialchars($portal_title) ?>" />
                                <input type="hidden" name="portal_logo_url" value="<?= htmlspecialchars($portal_logo_url) ?>" />
                                <input type="hidden" name="portal_accent_color" value="<?= htmlspecialchars($portal_accent_color) ?>" />
                                <input type="hidden" name="portal_support_wa" value="<?= htmlspecialchars($portal_support_wa) ?>" />
                                <input type="hidden" name="portal_support_telegram" value="<?= htmlspecialchars($portal_support_telegram) ?>" />
                                <input type="hidden" name="portal_support_email" value="<?= htmlspecialchars($portal_support_email) ?>" />
                                <input type="hidden" name="portal_office_address" value="<?= htmlspecialchars($portal_office_address) ?>" />
                                <input type="hidden" name="portal_operational_hours" value="<?= htmlspecialchars($portal_operational_hours) ?>" />
                                
                                <div class="subtab-panel-title">Pengaturan Masa Simpan Log</div>
                                
                                <div class="settings-form-grid">
                                    <div class="form-group settings-form-full">
                                        <label for="log_retention_days">Masa Simpan Berkas Transaksi</label>
                                        <select class="form-control" id="log_retention_days" name="log_retention_days">
                                            <option value="1" <?= $log_retention_days === 1 ? 'selected' : '' ?>>1 Hari</option>
                                            <option value="2" <?= $log_retention_days === 2 ? 'selected' : '' ?>>2 Hari (Default)</option>
                                            <option value="7" <?= $log_retention_days === 7 ? 'selected' : '' ?>>7 Hari</option>
                                            <option value="30" <?= $log_retention_days === 30 ? 'selected' : '' ?>>30 Hari</option>
                                            <option value="0" <?= $log_retention_days === 0 ? 'selected' : '' ?>>Simpan Selamanya</option>
                                        </select>
                                        <div class="mt-hint">Berkas log lama di atas batas masa simpan akan dibersihkan sistem secara otomatis.</div>
                                    </div>
                                    
                                    <div class="settings-form-full">
                                        <button type="submit" class="btn-modern-settings btn-save">
                                            <i class="fa fa-save"></i> Simpan Retensi Log
                                        </button>
                                    </div>
                                </div>
                            </form>
                        </div>

                        <!-- Subtab 3: Backup Data -->
                        <div id="subtab-backup" role="tabpanel" tabindex="0" aria-labelledby="btn-subtab-backup" class="subtab-panel">
                            <div class="subtab-panel-title">MikhPay System Backup</div>
                            
                            <div class="mt-info-box">
                                <strong style="font-size: 14px;"><i class="fa fa-info-circle" style="color: var(--primary);"></i> Isi File Cadangan (Backup):</strong>
                                <ul style="margin-top: 10px;">
                                    <li style="margin-bottom: 6px;"><code>.env</code> / <code>.env.php</code> — Berkas konfigurasi kredensial API & Kunci sistem.</li>
                                    <li style="margin-bottom: 6px;"><code>data/database.php</code> — Kredensial Admin & Informasi sesi router MikroTik.</li>
                                    <li style="margin-bottom: 6px;"><code>voucher/*.json</code> — Log transaksi logis & arsip voucher billing.</li>
                                </ul>
                                <em style="display:block; margin-top:10px; font-weight: 600; color: var(--text-muted);">* Sistem akan menggunakan format cadangan TAR jika modul php-ZipArchive tidak aktif di server.</em>
                                <strong style="display:block; margin-top:10px; color: #B91C1C;">Berkas cadangan berisi kredensial — simpan di tempat aman dan jangan bagikan ke siapa pun.</strong>
                            </div>
                            
                            <button type="submit" form="backupForm" class="btn-modern-settings btn-save" style="max-width: 320px; margin-top: 10px;">
                                <i class="fa fa-file-archive-o"></i> Buat & Unduh Berkas Backup
                            </button>
                        </div>

                    </div>
                </div>
                
                <script type="text/javascript">
                    function openSubTab(tabId, btn) {
                        var panels = document.querySelectorAll('.subtab-panel');
                        for (var i = 0; i < panels.length; i++) {
                            panels[i].classList.remove('active');
                            panels[i].style.display = 'none';
                        }
                        var targetPanel = document.getElementById(tabId);
                        if (targetPanel) {
                            targetPanel.classList.add('active');
                            targetPanel.style.display = 'block';
                        }

                        var buttons = document.querySelectorAll('.subtab-btn');
                        for (var i = 0; i < buttons.length; i++) {
                            buttons[i].classList.remove('active');
                            buttons[i].setAttribute('aria-selected', 'false');
                            buttons[i].setAttribute('tabindex', '-1');
                        }
                        if (btn) {
                            btn.classList.add('active');
                            btn.setAttribute('aria-selected', 'true');
                            btn.setAttribute('tabindex', '0');
                        }
                        localStorage.setItem('mikhtrans_active_subtab', tabId);
                    }
                </script>
            </div>
            </div>
        </div>

    </div>
</div>

<!-- Forms declared outside the main layout grid to avoid nesting forms -->
<form id="backupForm" method="post" action="" style="display: none;">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="download_backup" />
</form>

<form id="testTelegramForm" method="post" action="" style="display: none;">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="test_telegram" />
</form>

<?php if (!empty($ws_app_key)): ?>
    <!-- S10 (v3.2.27): sama seperti frontpage.php — Pusher di-self-host. -->
    <script src="js/pusher.min.js?v=<?= @filemtime(__DIR__ . '/../js/pusher.min.js') ?: 1 ?>"></script>
<?php endif; ?>

<script>
var salesChartInstance = null;
var profileChartInstance = null;

function renderCharts() {
    var salesData = <?= json_encode($dailySales) ?>;
    var profileData = <?= json_encode($profileSales) ?>;
    
    // Get computed primary theme color dynamically
    var primaryColor = window.getComputedStyle(document.body).getPropertyValue('--primary').trim() || '<?= $portal_accent_color ?>';
    
    // Convert theme primary to rgba for line area fill background
    var primaryGlow = 'rgba(60, 80, 224, 0.1)';
    if (primaryColor.startsWith('#')) {
        var r = parseInt(primaryColor.slice(1, 3), 16);
        var g = parseInt(primaryColor.slice(3, 5), 16);
        var b = parseInt(primaryColor.slice(5, 7), 16);
        if (!isNaN(r) && !isNaN(g) && !isNaN(b)) {
            primaryGlow = `rgba(${r}, ${g}, ${b}, 0.1)`;
        }
    } else if (primaryColor.startsWith('rgb')) {
        primaryGlow = primaryColor.replace('rgb', 'rgba').replace(')', ', 0.1)');
    }
    
    // Setup Sales Chart
    var salesCtx = document.getElementById('dailySalesChart');
    if (salesCtx) {
        if (salesChartInstance) {
            salesChartInstance.destroy();
        }
        
        var labels = Object.keys(salesData);
        var values = Object.values(salesData);
        
        salesChartInstance = new Chart(salesCtx, {
            type: 'line',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Omzet (Rp)',
                    data: values,
                    borderColor: primaryColor,
                    backgroundColor: primaryGlow,
                    borderWidth: 2,
                    tension: 0.3,
                    fill: true
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            callback: function(value) {
                                return 'Rp ' + value.toLocaleString('id-ID');
                            }
                        }
                    }
                }
            }
        });
    }
    
    // Setup Profile Chart
    var profileCtx = document.getElementById('profileSalesChart');
    if (profileCtx) {
        if (profileChartInstance) {
            profileChartInstance.destroy();
        }
        
        var pLabels = [];
        var pCounts = [];
        for (var prof in profileData) {
            pLabels.push(prof);
            pCounts.push(profileData[prof].count);
        }
        
        if (pLabels.length === 0) {
            pLabels.push('Tidak Ada Transaksi');
            pCounts.push(0);
        }
        
        profileChartInstance = new Chart(profileCtx, {
            type: 'doughnut',
            data: {
                labels: pLabels,
                datasets: [{
                    data: pCounts,
                    backgroundColor: [
                        '#008BC9', '#10B981', '#F59E0B', '#EF4444', '#8B5CF6', '#EC4899', '#6B7280'
                    ]
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: {
                            boxWidth: 12,
                            // S7 (v3.2.27): tampilkan persentase di legenda
                            // ("4-Jam — 68%") supaya pembagian langsung
                            // terbaca tanpa hover.
                            generateLabels: function(chart) {
                                var data = chart.data;
                                var ds = data.datasets[0];
                                var total = ds.data.reduce(function(a, b) { return a + b; }, 0);
                                return data.labels.map(function(label, i) {
                                    var value = ds.data[i];
                                    var pct = total > 0 ? Math.round(value / total * 100) : 0;
                                    return {
                                        text: label + ' — ' + pct + '%',
                                        fillStyle: ds.backgroundColor[i],
                                        hidden: !chart.getDataVisibility(i),
                                        index: i,
                                        datasetIndex: 0
                                    };
                                });
                            }
                        }
                    },
                    tooltip: {
                        callbacks: {
                            label: function(ctx) {
                                var total = ctx.dataset.data.reduce(function(a, b) { return a + b; }, 0);
                                var pct = total > 0 ? Math.round(ctx.parsed / total * 100) : 0;
                                return ' ' + ctx.label + ': ' + ctx.parsed + ' (' + pct + '%)';
                            }
                        }
                    }
                }
            }
        });
    }
}

function loadChartJsAndRender() {
    if (window.Chart) {
        renderCharts();
        return;
    }
    
    var timeout = setTimeout(function() {
        if (!window.Chart) {
            showFallback();
        }
    }, 5000);

    // S7 (v3.2.27): Chart.js di-self-host (js/chart.min.js, UMD v4.6.3 —
    // build yang sama dengan yang disajikan CDN tanpa pin versi, API
    // new Chart()/destroy() tidak berubah). Fallback offline di bawah
    // ("Chart.js tidak termuat." + daftar teks) dipertahankan.
    var script = document.createElement('script');
    script.src = "js/chart.min.js?v=<?= @filemtime(__DIR__ . '/../js/chart.min.js') ?: 1 ?>";
    script.onload = function() {
        clearTimeout(timeout);
        renderCharts();
    };
    script.onerror = function() {
        clearTimeout(timeout);
        showFallback();
    };
    document.head.appendChild(script);
}

function showFallback() {
    var salesCanvas = document.getElementById('dailySalesChart');
    var profileCanvas = document.getElementById('profileSalesChart');
    if (salesCanvas) salesCanvas.style.display = 'none';
    if (profileCanvas) profileCanvas.style.display = 'none';
    
    var salesMsg = document.getElementById('chart-offline-msg');
    var profileMsg = document.getElementById('doughnut-offline-msg');
    if (salesMsg) salesMsg.style.display = 'block';
    if (profileMsg) profileMsg.style.display = 'block';
}

function escapeAdminHtml(str) {
    return String(str == null ? '' : str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

function openTab(panelId, btnEl) {
    document.querySelectorAll('.tab-panel').forEach(panel => panel.classList.remove('active'));
    document.querySelectorAll('.tab-header-btn').forEach(btn => { btn.classList.remove('active'); btn.setAttribute('aria-selected', 'false'); btn.setAttribute('tabindex', '-1'); });
    
    var panelEl = document.getElementById(panelId);
    if (panelEl) panelEl.classList.add('active');
    if (btnEl) { btnEl.classList.add('active'); btnEl.setAttribute('aria-selected', 'true'); btnEl.setAttribute('tabindex', '0'); btnEl.scrollIntoView({block: 'nearest', inline: 'nearest'}); }

    // Sync active highlight in sidebar dropdown menu
    document.querySelectorAll('.dropdown-container a[href*="id=pending-transactions"]').forEach(function(link) {
        if (link.getAttribute('href').indexOf('tab=' + panelId) !== -1) {
            link.classList.add('active');
        } else {
            link.classList.remove('active');
        }
    });
    
    // Store active tab in localStorage
    localStorage.setItem('mikhtrans_active_tab', panelId);
    
    if (panelId === 'tab-analytics') {
        loadChartJsAndRender();
    } else if (panelId === 'tab-logs') {
        fetchLatestLogs();
    }
}

// Pola tab APG: panah/Home/End berpindah + mengaktifkan tab.
document.addEventListener('keydown', function(e) {
    var btn = e.target.closest ? e.target.closest('.tab-header-btn, .subtab-btn') : null;
    if (!btn || ['ArrowLeft','ArrowRight','Home','End'].indexOf(e.key) === -1) return;
    var group = Array.from(document.querySelectorAll(btn.classList.contains('subtab-btn') ? '.subtab-btn' : '.tab-header-btn'));
    var i = group.indexOf(btn);
    var next = e.key === 'Home' ? 0 : e.key === 'End' ? group.length - 1
        : (i + (e.key === 'ArrowRight' ? 1 : -1) + group.length) % group.length;
    e.preventDefault();
    group[next].focus();
    group[next].click();
});

// Menu Aplikasi Android (v3.2.37): nilai kunci tidak ada di HTML awal.
// Tampilkan/Salin/Buat Token Baru mengambilnya lewat POST + CSRF ke
// admin.php; kunci tidak pernah lewat URL.
function mpAndroidInput(kind) {
    return document.getElementById(kind === 'admin' ? 'mpAndroidAdminKey' : 'mpAndroidWebhookToken');
}

function mpAndroidSourceLabel(source) {
    if (source === 'database') return 'Sumber: pengaturan aplikasi (hasil generate menu ini). Token .env.php dan token lama juga masih diterima selama masa transisi.';
    if (source === 'env') return 'Sumber: .env.php (QRIS_WEBHOOK_TOKEN). Token lama juga masih diterima selama masa transisi.';
    if (source === 'legacy') return 'Sumber: token lama (QRIS_SECRET_TOKEN) masa transisi. Buat token baru agar aplikasi memakai token webhook khusus.';
    return 'Belum diatur. Buat token baru dari menu ini, lalu salin ke aplikasi Android.';
}

function mpAndroidPost(action, extra) {
    var csrfEl = document.getElementById('mpAndroidCsrfToken');
    var body = new FormData();
    body.append('action', action);
    body.append('_csrf_token', csrfEl ? csrfEl.value : '');
    if (extra) {
        Object.keys(extra).forEach(function(key) { body.append(key, extra[key]); });
    }
    return fetch('./admin.php?id=pending-transactions', {
        method: 'POST',
        body: body,
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
    }).then(function(response) {
        return response.text().then(function(text) {
            var data = null;
            try { data = JSON.parse(text); } catch (e) { data = null; }
            if (!response.ok || !data || !data.success) {
                throw new Error((data && data.message) ? data.message : 'Permintaan gagal. Muat ulang halaman lalu coba lagi.');
            }
            return data;
        });
    });
}

function mpAndroidCopyText(text) {
    if (navigator.clipboard && window.isSecureContext) {
        return navigator.clipboard.writeText(text);
    }
    return new Promise(function(resolve, reject) {
        var area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        try {
            if (!document.execCommand('copy')) throw new Error('copy gagal');
            resolve();
        } catch (e) {
            reject(e);
        } finally {
            document.body.removeChild(area);
        }
    });
}

function mpAndroidCopyServer(btn) {
    var input = document.getElementById('mpAndroidServerUrl');
    if (!input) return;
    btn.disabled = true;
    mpAndroidCopyText(input.value).then(function() {
        showToastNotification('Aplikasi Android', 'Alamat Server tersalin.');
    }).catch(function() {
        input.select();
        showToastNotification('Aplikasi Android', 'Gagal menyalin otomatis. Alamat Server sudah dipilih, salin manual.');
    }).finally(function() { btn.disabled = false; });
}

function mpAndroidFetchSecret(kind) {
    return mpAndroidPost('android_connection_reveal', { kind: kind });
}

function mpAndroidToggleSecret(kind, btn) {
    var input = mpAndroidInput(kind);
    if (!input) return;
    if (input.getAttribute('data-revealed') === '1') {
        input.value = '••••••••••••••••';
        input.setAttribute('data-revealed', '0');
        btn.innerHTML = '<i class="fa fa-eye"></i> Tampilkan';
        btn.setAttribute('aria-pressed', 'false');
        btn.setAttribute('aria-label', 'Tampilkan ' + (kind === 'admin' ? 'API Key Admin' : 'Token Webhook QRIS'));
        return;
    }
    btn.disabled = true;
    mpAndroidFetchSecret(kind).then(function(data) {
        input.value = data.value;
        input.setAttribute('data-revealed', '1');
        btn.innerHTML = '<i class="fa fa-eye-slash"></i> Sembunyikan';
        btn.setAttribute('aria-pressed', 'true');
        btn.setAttribute('aria-label', 'Sembunyikan ' + (kind === 'admin' ? 'API Key Admin' : 'Token Webhook QRIS'));
        if (kind === 'webhook') {
            var sourceEl = document.getElementById('mpAndroidWebhookSource');
            if (sourceEl) sourceEl.textContent = mpAndroidSourceLabel(data.source);
        }
    }).catch(function(err) {
        showToastNotification('Aplikasi Android', err.message);
    }).finally(function() { btn.disabled = false; });
}

function mpAndroidCopySecret(kind, btn) {
    var input = mpAndroidInput(kind);
    if (!input) return;
    btn.disabled = true;
    var valuePromise = (input.getAttribute('data-revealed') === '1')
        ? Promise.resolve(input.value)
        : mpAndroidFetchSecret(kind).then(function(data) { return data.value; });
    valuePromise.then(function(value) {
        return mpAndroidCopyText(value);
    }).then(function() {
        showToastNotification('Aplikasi Android', (kind === 'admin' ? 'API Key Admin' : 'Token Webhook QRIS') + ' tersalin.');
    }).catch(function(err) {
        showToastNotification('Aplikasi Android', err && err.message ? err.message : 'Gagal menyalin. Gunakan tombol Tampilkan lalu salin manual.');
    }).finally(function() { btn.disabled = false; });
}

function mpAndroidGenerateWebhookToken(btn) {
    mpConfirm(
        'Buat Token Webhook Baru',
        'Token hasil generate sebelumnya tidak berlaku lagi. Aplikasi Android yang memakainya harus diperbarui dengan token baru ini.\n\nToken dari .env.php dan token lama tetap diterima selama masa transisi, jadi MacroDroid/aplikasi lama tidak langsung putus.',
        'Ya, Buat Token Baru',
        function() {
            btn.disabled = true;
            mpAndroidPost('android_connection_generate').then(function(data) {
                var input = mpAndroidInput('webhook');
                var toggleBtn = document.getElementById('mpAndroidWebhookToggle');
                var copyBtn = document.getElementById('mpAndroidWebhookCopy');
                var sourceEl = document.getElementById('mpAndroidWebhookSource');
                if (input) {
                    input.value = data.value;
                    input.setAttribute('data-revealed', '1');
                }
                if (toggleBtn) {
                    toggleBtn.disabled = false;
                    toggleBtn.innerHTML = '<i class="fa fa-eye-slash"></i> Sembunyikan';
                    toggleBtn.setAttribute('aria-pressed', 'true');
                    toggleBtn.setAttribute('aria-label', 'Sembunyikan Token Webhook QRIS');
                }
                if (copyBtn) copyBtn.disabled = false;
                if (sourceEl) sourceEl.textContent = mpAndroidSourceLabel(data.source);
                showToastNotification('Aplikasi Android', data.message || 'Token Webhook QRIS baru dibuat.');
            }).catch(function(err) {
                showToastNotification('Aplikasi Android', err.message);
            }).finally(function() { btn.disabled = false; });
        }
    );
}

// Menu Aplikasi Telegram: token hanya dikirim lewat POST + CSRF ke
// admin.php dan langsung dikosongkan dari kolom sesudahnya.
function mpTgAction(action, btn) {
    var tokenEl = document.getElementById('mpTgToken');
    var extra = {};
    if (action === 'telegram_admin_ids_save') {
        var adminEl = document.getElementById('mpTgAdminIds');
        extra.telegram_admin_ids = adminEl ? adminEl.value.trim() : '';
    }
    if (action === 'telegram_bot_connect') {
        extra.telegram_token = tokenEl ? tokenEl.value.trim() : '';
        var webhookEl = document.getElementById('mpTgWebhookUrl');
        extra.telegram_webhook_url = webhookEl ? webhookEl.value.trim() : '';
    }
    btn.disabled = true;
    mpAndroidPost(action, extra).then(function(data) {
        if (tokenEl) tokenEl.value = '';
        var statusEl = document.getElementById('mpTgStatus');
        if (statusEl) {
            statusEl.value = data.connected
                ? 'Terhubung' + (data.username ? ' — @' + data.username : '')
                : (data.disabled ? 'Diputuskan (pemesanan via bot mati)' : 'Belum terhubung');
        }
        var disconnectBtn = document.getElementById('mpTgDisconnectBtn');
        if (disconnectBtn) disconnectBtn.disabled = !data.connected;
        var testBtn = document.getElementById('mpTgTestBtn');
        if (testBtn) testBtn.disabled = !data.connected;
        var webhookEl2 = document.getElementById('mpTgWebhookUrl');
        if (webhookEl2 && data.webhook_url) webhookEl2.value = data.webhook_url;
        var sourceEl = document.getElementById('mpTgSource');
        if (sourceEl && data.token_source === 'database') {
            sourceEl.textContent = 'Token tersimpan di pengaturan aplikasi. Kosongkan kolom token untuk memakai token tersimpan.';
        }
        showToastNotification('Aplikasi Telegram', data.message || 'Berhasil.');
    }).catch(function(err) {
        showToastNotification('Aplikasi Telegram', err.message);
        btn.disabled = false;
    }).finally(function() {
        if (action === 'telegram_bot_connect' || action === 'telegram_admin_ids_save') btn.disabled = false;
    });
}

function mpTgDisconnect(btn) {
    mpConfirm(
        'Putuskan Bot Telegram',
        'Pelanggan tidak bisa pesan voucher lewat Telegram sampai Anda menekan Sambungkan lagi. Token tetap tersimpan dan notifikasi admin tidak berubah.',
        'Ya, Putuskan',
        function() { mpTgAction('telegram_bot_disconnect', btn); }
    );
}

// Menu Aplikasi WhatsApp: aktif/nonaktif + token jembatan + status/QR.
function mpWaApply(data) {
    var statusEl = document.getElementById('mpWaStatus');
    var labels = {connected:'Terhubung', qr:'Menunggu scan QR pairing', connecting:'Menghubungkan…', offline:'Jembatan offline'};
    if (statusEl) {
        statusEl.value = !data.enabled ? 'Nonaktif'
            : ((labels[data.state] || 'Offline') + (data.number ? ' — ' + data.number : ''));
    }
    var en = document.getElementById('mpWaEnableBtn');
    var dis = document.getElementById('mpWaDisableBtn');
    if (en) en.disabled = !!data.enabled;
    if (dis) dis.disabled = !data.enabled;
    if (data.bridge_token) {
        var tok = document.getElementById('mpWaToken');
        if (tok) tok.value = data.bridge_token;
    }
    var qr = document.getElementById('mpWaQr');
    var hint = document.getElementById('mpWaQrHint');
    if (qr && data.qr_image_base64) {
        qr.src = 'data:image/png;base64,' + data.qr_image_base64;
        qr.style.display = 'block';
        if (hint) hint.textContent = 'Scan QR ini dari HP nomor bot: WhatsApp > Perangkat tertaut > Tautkan perangkat. QR berganti berkala.';
    } else if (qr) {
        qr.style.display = 'none';
        if (hint) hint.textContent = data.state === 'connected'
            ? 'Sudah terhubung, tidak perlu scan QR.'
            : 'QR muncul di sini saat jembatan berjalan dan menunggu pairing. Scan dari HP nomor bot: WhatsApp > Perangkat tertaut > Tautkan perangkat.';
    }
    var pairCode = document.getElementById('mpWaPairCode');
    var pairHint = document.getElementById('mpWaPairHint');
    if (pairCode && data.pairing_code) {
        pairCode.textContent = data.pairing_code.slice(0, 4) + '-' + data.pairing_code.slice(4);
        pairCode.style.display = 'block';
        if (pairHint) pairHint.textContent = 'Ketik kode ini di HP nomor bot' + (data.pairing_number_masked ? ' (' + data.pairing_number_masked + ')' : '') + ': WhatsApp > Perangkat tertaut > Tautkan dengan nomor telepon. Kode cepat kedaluwarsa.';
    } else if (pairCode) {
        pairCode.style.display = 'none';
        if (pairHint && data.pairing_state === 'error' && data.pairing_error) {
            pairHint.textContent = data.pairing_error;
        } else if (pairHint && (data.pairing_state === 'pending' || data.pairing_state === 'processing')) {
            pairHint.textContent = 'Meminta kode ke WhatsApp lewat jembatan… tunggu beberapa detik.';
        }
    }
}
function mpWaAction(action, btn) {
    var extra = {};
    if (action === 'whatsapp_bot_enable') {
        var ack = document.getElementById('mpWaRiskAck');
        if (!ack || !ack.checked) {
            showToastNotification('Aplikasi WhatsApp', 'Centang persetujuan peringatan rawan banned dulu sebelum mengaktifkan.');
            return;
        }
        extra.whatsapp_risk_ack = '1';
    }
    if (action === 'whatsapp_pairing_request') {
        var num = document.getElementById('mpWaPairNumber');
        if (!num || !num.value.trim()) {
            showToastNotification('Aplikasi WhatsApp', 'Isi nomor HP khusus bot dulu, mis. 0812xxxxxxx.');
            return;
        }
        extra.whatsapp_pairing_number = num.value.trim();
    }
    btn.disabled = true;
    mpAndroidPost(action, extra).then(function(data) {
        mpWaApply(data);
        showToastNotification('Aplikasi WhatsApp', data.message || 'Berhasil.');
    }).catch(function(err) {
        showToastNotification('Aplikasi WhatsApp', err.message);
    }).finally(function() { btn.disabled = false; mpWaPoll(); });
}
function mpWaPoll() {
    var panel = document.getElementById('tab-whatsapp');
    if (!panel || !panel.classList.contains('active')) return;
    mpAndroidPost('whatsapp_bot_status', {}).then(mpWaApply).catch(function(){});
}
setInterval(mpWaPoll, 5000);

// Filter History Table by Status
function filterHistoryTable() {
    var select = document.getElementById('historyStatusFilter');
    if (!select) return;
    var filterValue = select.value;
    var rows = document.querySelectorAll('#historyTableBody tr');
    
    rows.forEach(function(row) {
        var status = row.getAttribute('data-status');
        if (filterValue === 'all' || status === filterValue) {
            row.style.display = '';
        } else {
            row.style.display = 'none';
        }
    });
}

// Restore active tab and initialize real-time features on load
document.addEventListener("DOMContentLoaded", function() {
    var urlParams = new URLSearchParams(window.location.search);
    var activeTab = urlParams.get('tab');
    
    if (!activeTab) {
        activeTab = localStorage.getItem('mikhtrans_active_tab');
    }
    
    if (activeTab && document.getElementById(activeTab)) {
        var btn = Array.from(document.querySelectorAll('.tab-header-btn')).find(b => b.getAttribute('onclick').includes(activeTab));
        if (btn) {
            openTab(activeTab, btn);
        }
    } else {
        // Default to pending tab if nothing is set
        var defaultBtn = document.querySelector('.tab-header-btn');
        if (defaultBtn) {
            openTab('tab-pending', defaultBtn);
        }
    }

    // Restore active settings subtab
    var savedSubtab = localStorage.getItem('mikhtrans_active_subtab');
    if (savedSubtab && document.getElementById(savedSubtab)) {
        var subBtn = Array.from(document.querySelectorAll('.subtab-btn')).find(b => (b.getAttribute('onclick') || '').indexOf(savedSubtab) !== -1);
        if (subBtn) {
            openSubTab(savedSubtab, subBtn);
        }
    }

    // Initialize Real-time Dashboard Updates
    initDashboardRealtimeFeatures();
});

// Play audio chime using Web Audio API (Synthesized client-side)
function playChimeSound() {
    try {
        var audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        var now = audioCtx.currentTime;
        
        // Tone 1: D5 (587.33 Hz)
        var osc1 = audioCtx.createOscillator();
        var gain1 = audioCtx.createGain();
        osc1.type = 'sine';
        osc1.frequency.setValueAtTime(587.33, now);
        gain1.gain.setValueAtTime(0.2, now);
        gain1.gain.exponentialRampToValueAtTime(0.001, now + 0.35);
        osc1.connect(gain1);
        gain1.connect(audioCtx.destination);
        osc1.start(now);
        osc1.stop(now + 0.35);
        
        // Tone 2: A5 (880.00 Hz) - played slightly later
        var osc2 = audioCtx.createOscillator();
        var gain2 = audioCtx.createGain();
        osc2.type = 'sine';
        osc2.frequency.setValueAtTime(880.00, now + 0.08);
        gain2.gain.setValueAtTime(0.2, now + 0.08);
        gain2.gain.exponentialRampToValueAtTime(0.001, now + 0.43);
        osc2.connect(gain2);
        gain2.connect(audioCtx.destination);
        osc2.start(now + 0.08);
        osc2.stop(now + 0.43);
    } catch (e) {
        console.warn("Web Audio API blocked or not supported: ", e);
    }
}

// Show Toast Notification
function showToastNotification(title, message) {
    var container = document.getElementById("toastContainer");
    if (!container) return;
    
    var toast = document.createElement("div");
    toast.className = "toast-notification";
    toast.innerHTML = `
        <i class="fa fa-bell" style="color: #10b981; font-size: 20px;"></i>
        <div class="toast-content">
            <div class="toast-title">${title}</div>
            <div class="toast-desc">${message}</div>
        </div>
    `;
    
    container.appendChild(toast);
    
    // Play sound notification
    playChimeSound();
    
    // Auto-remove toast after 6 seconds
    setTimeout(function() {
        toast.classList.add("fade-out");
        toast.addEventListener("animationend", function() {
            toast.remove();
        });
    }, 6000);
}

// Update UI dashboard statistics
function updateDashboardStats(data) {
    if (!data) return;
    
    // Welcome status banner stats update
    var welcomeBadges = document.querySelector('.dash-welcome-badges');
    if (welcomeBadges) {
        // Pending Queue count
        var antreanEl = Array.from(welcomeBadges.querySelectorAll('.welcome-badge')).find(el => el.innerHTML.includes('Antrean') || el.innerHTML.includes('Queue'));
        if (antreanEl) {
            var label = antreanEl.innerHTML.includes('Antrean') ? 'Antrean' : 'Queue';
            antreanEl.innerHTML = `<i class="fa fa-clock-o"></i> ${label}: ${data.pending_count}`;
        }
        // Success count
        var suksesEl = Array.from(welcomeBadges.querySelectorAll('.welcome-badge')).find(el => el.innerHTML.includes('Sukses') || el.innerHTML.includes('Success'));
        if (suksesEl) {
            var label = suksesEl.innerHTML.includes('Sukses') ? 'Sukses' : 'Success';
            suksesEl.innerHTML = `<i class="fa fa-check-circle"></i> ${label}: ${data.success_count}`;
        }
        // Revenue count
        var revenueEl = Array.from(welcomeBadges.querySelectorAll('.welcome-badge')).find(el => el.innerHTML.includes('Rp'));
        if (revenueEl) {
            revenueEl.innerHTML = `<i class="fa fa-money"></i> Rp ${data.total_revenue.toLocaleString('id-ID')}`;
        }
    }
    
    // Tab Analytics stats area update
    var statArea = document.querySelector('#tab-analytics');
    if (statArea) {
        var statVals = statArea.querySelectorAll('.stat-main-val');
        if (statVals.length >= 3) {
            statVals[0].textContent = `Rp ${data.total_revenue.toLocaleString('id-ID')}`;
            statVals[1].textContent = data.success_count;
            statVals[2].textContent = data.pending_count;
        }
    }
    
    // Tab Headers Queue Count update
    var pendingTabBtn = Array.from(document.querySelectorAll('.tab-header-btn')).find(b => b.innerHTML.includes('Antrean Tertunda') || b.innerHTML.includes('Pending Queue'));
    if (pendingTabBtn) {
        var label = pendingTabBtn.innerHTML.includes('Antrean/Queue') ? 'Antrean/Queue' : (pendingTabBtn.innerHTML.includes('Antrean Tertunda') ? 'Antrean Tertunda' : 'Pending Queue');
        pendingTabBtn.innerHTML = `<i class="fa fa-clock-o"></i> ${label} (${data.pending_count})`;
    }
}

// Append log line to console UI
function appendLogToConsole(log) {
    var consoleEl = document.getElementById("logsConsole");
    if (!consoleEl) return;
    
    // Remove loading indicator if present
    var loadingEl = consoleEl.querySelector(".fa-info-circle");
    if (loadingEl && loadingEl.parentElement) {
        loadingEl.parentElement.remove();
    }
    
    // Map log types to CSS classes
    var typeLower = log.type.toLowerCase();
    var levelClass = "info";
    if (typeLower.includes("success") || typeLower.includes("settlement") || typeLower.includes("capture")) {
        levelClass = "success";
    } else if (typeLower.includes("error") || typeLower.includes("fail")) {
        levelClass = "error";
    } else if (typeLower.includes("warn")) {
        levelClass = "warning";
    }
    
    var line = document.createElement("div");
    line.className = "console-line";
    line.setAttribute("data-level", levelClass);
    line.innerHTML = `
        <span class="log-time">[${escapeAdminHtml(log.time)}]</span>
        <span class="log-type ${levelClass}">${escapeAdminHtml(log.type)}</span>
        <span class="log-ip">[${escapeAdminHtml(log.ip)}]</span>
        <span class="log-msg">${escapeAdminHtml(log.message)}</span>
    `;
    
    consoleEl.appendChild(line);
    
    // Keep maximum 30 log lines
    var lines = consoleEl.querySelectorAll(".console-line");
    if (lines.length > 30) {
        lines[0].remove();
    }
    
    // Apply current filter settings
    filterConsoleLogs();
    
    // Auto-scroll to bottom
    consoleEl.scrollTop = consoleEl.scrollHeight;
}

// Fetch latest logs from backend API
function fetchLatestLogs() {
    var consoleEl = document.getElementById("logsConsole");
    if (!consoleEl) return;
    
    fetch("process/admin_get_logs.php")
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.status === 'success') {
                consoleEl.innerHTML = "";
                if (data.logs && data.logs.length > 0) {
                    data.logs.forEach(function(log) {
                        appendLogToConsole(log);
                    });
                } else {
                    consoleEl.innerHTML = '<div class="console-line" style="color: #64748b;"><i class="fa fa-info-circle"></i> Belum ada catatan aktivitas log.</div>';
                }
            }
        })
        .catch(function(e) {
            console.error("Error loading console logs:", e);
            consoleEl.innerHTML = '<div class="console-line" style="color: #ef4444;"><i class="fa fa-exclamation-triangle"></i> Gagal memuat catatan log dari server.</div>';
        });
}

// Filter console logs based on selected level dropdown
function filterConsoleLogs() {
    var select = document.getElementById("logFilterLevel");
    if (!select) return;
    var filterValue = select.value;
    var lines = document.querySelectorAll("#logsConsole .console-line");
    
    lines.forEach(function(line) {
        var level = line.getAttribute("data-level");
        if (filterValue === "all" || level === filterValue) {
            line.style.display = "";
        } else {
            line.style.display = "none";
        }
    });
}

// Clear logs in the console UI
function clearConsoleLogUI() {
    var consoleEl = document.getElementById("logsConsole");
    if (consoleEl) {
        consoleEl.innerHTML = '<div class="console-line" style="color: #64748b;"><i class="fa fa-info-circle"></i> Tampilan log dibersihkan secara lokal.</div>';
    }
}

// Global configurations for updates
var AdminWSConfig = {
    enabled: <?= !empty($ws_app_key) ? 'true' : 'false' ?>,
    key: "<?= htmlspecialchars($ws_app_key) ?>",
    cluster: "<?= htmlspecialchars($ws_cluster) ?>",
    host: "<?= htmlspecialchars($ws_host) ?>",
    port: "<?= htmlspecialchars($ws_port) ?>",
    scheme: "<?= htmlspecialchars($ws_scheme) ?>",
    lastCheckTime: Math.floor(Date.now() / 1000)
};

// Initialize features on load
function initDashboardRealtimeFeatures() {
    var statusBadge = document.getElementById("wsStatusBadge");
    
    // Define helper to trigger UI reload if viewing pending or history queue
    function reloadQueueUiIfSafe() {
        var activeTab = localStorage.getItem('mikhtrans_active_tab') || 'tab-pending';
        var isEditing = document.activeElement && (document.activeElement.tagName === 'INPUT' || document.activeElement.tagName === 'TEXTAREA' || document.activeElement.tagName === 'SELECT');
        if ((activeTab === 'tab-pending' || activeTab === 'tab-history') && !isEditing) {
            setTimeout(function() {
                window.location.reload();
            }, 2500);
        }
    }

    if (AdminWSConfig.enabled && typeof Pusher !== 'undefined') {
        // Mode WebSocket: Pusher / Soketi
        var pusherConfig = {};
        if (AdminWSConfig.host) {
            var portVal = AdminWSConfig.port ? parseInt(AdminWSConfig.port, 10) : 6001;
            var isSecure = AdminWSConfig.scheme === 'https' || AdminWSConfig.scheme === 'wss';
            pusherConfig = {
                wsHost: AdminWSConfig.host,
                wsPort: portVal,
                wssPort: portVal,
                forceTLS: isSecure,
                disableStats: true,
                enabledTransports: ['ws', 'wss']
            };
        } else {
            pusherConfig = {
                cluster: AdminWSConfig.cluster
            };
        }
        
        try {
            var pusher = new Pusher(AdminWSConfig.key, pusherConfig);
            var channel = pusher.subscribe('admin-events');
            
            // Set status badge to WebSocket
            if (statusBadge) {
                statusBadge.textContent = "WS (Aktif)";
                statusBadge.className = "mp-badge mp-badge-success";
            }
            
            channel.bind('new-payment', function(data) {
                // Tampilkan notifikasi toast dan suara bel
                showToastNotification(
                    "Pemasukan Baru!",
                    `Paket <b>${escapeAdminHtml(data.profile)}</b> seharga <b>Rp ${Number(data.price || 0).toLocaleString('id-ID')}</b> baru saja dibayar.`
                );
                
                // Update dashboard statistics
                if (data.total_revenue && data.success_count) {
                    updateDashboardStats({
                        total_revenue: data.total_revenue,
                        success_count: data.success_count,
                        pending_count: data.pending_count
                    });
                }
                
                reloadQueueUiIfSafe();
            });
            
            channel.bind('new-log', function(data) {
                appendLogToConsole(data);
            });
            
            console.log("WebSocket Dashboard Listener connected.");
        } catch (e) {
            console.error("Failed to connect WebSocket on admin panel. Falling back to HTTP polling...", e);
            startAdminHttpPolling();
        }
    } else {
        // Fallback Mode: HTTP Polling (Setiap 15 detik)
        startAdminHttpPolling();
    }
    
    function startAdminHttpPolling() {
        console.log("HTTP Polling Dashboard Listener started (15s intervals).");
        if (statusBadge) {
            statusBadge.textContent = "Polling";
            statusBadge.className = "mp-badge mp-badge-warning";
        }
        
        setInterval(function() {
            fetch(`process/admin_check_updates.php?last_check_time=${AdminWSConfig.lastCheckTime}`)
                .then(r => r.json())
                .then(data => {
                    if (data.status === 'success') {
                        // Perbarui data timestamp pengecekan
                        AdminWSConfig.lastCheckTime = data.server_time;
                        
                        // Perbarui dashboard stats
                        updateDashboardStats(data);
                        
                        // Cek jika ada pembayaran baru
                        if (data.new_payments && data.new_payments.length > 0) {
                            data.new_payments.forEach(function(pay) {
                                showToastNotification(
                                    "Pemasukan Baru!",
                                    `Paket <b>${escapeAdminHtml(pay.profile)}</b> seharga <b>Rp ${Number(pay.price || 0).toLocaleString('id-ID')}</b> baru saja dibayar.`
                                );
                            });
                            
                            reloadQueueUiIfSafe();
                        }
                    }
                })
                .catch(e => console.error("Error checking dashboard updates: ", e));
        }, 15000);

        // Poll for logs console updates
        setInterval(function() {
            var activeTab = localStorage.getItem('mikhtrans_active_tab') || 'tab-pending';
            if (activeTab === 'tab-logs') {
                fetchLatestLogs();
            }
        }, 15000);
    }
}
</script>
