<?php
/**
 * QRIS Verification Endpoint
 * Digunakan oleh MacroDroid atau admin secara manual untuk memverifikasi
 * pembayaran QRIS yang masuk, menggunakan pencocokan "nominal unik".
 */

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// Set timezone Asia/Jakarta agar catatan waktu lunas sinkron dengan MikroTik
date_default_timezone_set('Asia/Jakarta');

include_once(__DIR__ . '/include/config.php');
include_once(__DIR__ . '/include/env_config.php');

// Set header JSON
header('Content-Type: application/json');

// Ambil input GET atau POST
$token = isset($_REQUEST['token']) ? $_REQUEST['token'] : '';
$nominal = isset($_REQUEST['nominal']) ? (int)preg_replace('/[^0-9]/', '', $_REQUEST['nominal']) : 0;
$eventId = isset($_REQUEST['event_id']) ? (string)$_REQUEST['event_id'] : '';
$paidTime = isset($_REQUEST['timestamp']) ? (int)$_REQUEST['timestamp'] : 0;
// Penanda payload test/simulator (v3.2.26) — dibaca dari GET/POST maupun JSON
$sender = isset($_REQUEST['sender']) ? (string)$_REQUEST['sender'] : '';
$testFlag = isset($_REQUEST['test']) ? $_REQUEST['test'] : null;

// Ambil API key dari header X-API-Key (cara baru yang disukai, H-01).
// Header dibaca di sini agar mengalahkan nilai query/body bila ketiganya ada.
$headerApiKey = '';
if (function_exists('getallheaders')) {
    foreach (getallheaders() as $headerName => $headerValue) {
        if (strtolower((string)$headerName) === 'x-api-key') {
            $headerApiKey = trim((string)$headerValue);
            break;
        }
    }
}
if ($headerApiKey === '' && isset($_SERVER['HTTP_X_API_KEY'])) {
    $headerApiKey = trim((string)$_SERVER['HTTP_X_API_KEY']);
}

// Catatan (H-01): kunci lewat query string (?token= / ?api_key=) tetap
// diterima di bawah ini untuk MacroDroid & aplikasi lama, tapi DEPRECATED —
// kunci di URL tercatat di access log server/proxy. Klien baru wajib memakai
// header X-API-Key atau body (form/JSON). Bila semua HP sudah memakai
// aplikasi baru, putar (rotasi) token yang pernah terkirim lewat URL.

// Catatan (H6, v3.2.29): token yang dikirim ke endpoint ini sebaiknya
// QRIS_WEBHOOK_TOKEN (token khusus verifikasi pembayaran, terpisah dari
// API key admin). QRIS_SECRET_TOKEN (lama) masih diterima selama masa
// transisi — pencabutan penerimaan token lama adalah langkah terpisah.
// Sejak v3.2.37 token hasil generate menu Aplikasi Android (tersimpan di
// pengaturan aplikasi/database) juga diterima, di samping kedua token
// dari .env.php di atas.

// Cek jika request berupa JSON (dari Aplikasi Android MikhPay Forwarder)
$contentType = isset($_SERVER["CONTENT_TYPE"]) ? trim($_SERVER["CONTENT_TYPE"]) : '';
if (strpos($contentType, 'application/json') !== false) {
    $rawData = file_get_contents('php://input');
    $jsonData = json_decode($rawData, true);
    if (is_array($jsonData)) {
        if (isset($jsonData['api_key'])) {
            $token = $jsonData['api_key'];
        }
        if (isset($jsonData['amount'])) {
            $nominal = (int)preg_replace('/[^0-9]/', '', $jsonData['amount']);
        }
        if (isset($jsonData['event_id'])) {
            $eventId = (string)$jsonData['event_id'];
        }
        if (isset($jsonData['timestamp'])) {
            $paidTime = (int)$jsonData['timestamp'];
        }
        if (isset($jsonData['sender'])) {
            $sender = (string)$jsonData['sender'];
        }
        if (isset($jsonData['test'])) {
            $testFlag = $jsonData['test'];
        }
    }
}

// Prioritas kunci: header X-API-Key > body JSON/form > query string (?token=).
if ($headerApiKey !== '') {
    $token = $headerApiKey;
}

// Validasi Token (perbandingan waktu-konstan via verifySecret() — anti timing attack)
// H6 (v3.2.29): endpoint ini HANYA menerima token webhook — QRIS_WEBHOOK_TOKEN
// (baru, utama) atau QRIS_SECRET_TOKEN (lama, masa transisi). API key admin
// (MIKHMON_API_KEY) TIDAK diterima di sini. Bila QRIS_WEBHOOK_TOKEN belum diset
// di .env.php, perilaku sama seperti sebelum ronde ini (token lama diterima);
// bila sudah diset, kedua token diterima sampai pencabutan token lama diputuskan
// pada langkah terpisah.
// v3.2.37: himpunan diterima kini token database hasil generate menu
// Aplikasi Android + QRIS_WEBHOOK_TOKEN .env.php + token lama (lihat
// mikhpayAcceptedQrisWebhookTokens() di include/env_config.php). Setiap
// kandidat tetap dibandingkan dengan verifySecret()/hash_equals.
$tokenValid = false;
foreach (mikhpayAcceptedQrisWebhookTokens() as $acceptedToken) {
    if (verifySecret($token, $acceptedToken)) {
        $tokenValid = true;
        break;
    }
}
if (!$tokenValid) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Token tidak valid.']);
    exit;
}

// Tolak payload test/simulator secara eksplisit (v3.2.26) — SEBELUM settlement
// apa pun. Tidak ada settlement, tidak ada voucher, tidak ada perubahan order.
// - `test: true` = tombol Test Webhook aplikasi forwarder (MainActivity mengirim
//   test:true + sender com.mikhpay.forwarder + nominal 12345).
// - `sender` = com.mikhpay.forwarder = notifikasi simulasi dari paket forwarder
//   sendiri; pembayaran asli selalu berasal dari paket e-wallet/bank pengirim
//   (GoPay/DANA/OVO/BCA/dll), dan MacroDroid tidak mengirim field ini.
// - Nominal 12345 DIKECUALIKAN: itu jalur uji koneksi ("Test OK") yang memang
//   harus tetap jalan; processQrisSettlement() menanganinya tanpa settlement.
// - Nominal 25045 TIDAK ditolak berdasarkan nominal: 25.000 + kode unik 45
//   adalah harga sah (frontpage.php: harga paket + kode unik 1-99).
$isTestFlag = false;
if (is_bool($testFlag)) {
    $isTestFlag = $testFlag;
} elseif (is_numeric($testFlag)) {
    $isTestFlag = ((int)$testFlag) !== 0;
} elseif (is_string($testFlag)) {
    $isTestFlag = in_array(strtolower(trim($testFlag)), ['1', 'true', 'yes', 'on'], true);
}
$isSimulatorSender = strtolower(trim($sender)) === 'com.mikhpay.forwarder';
if ($nominal !== 12345 && ($isTestFlag || $isSimulatorSender)) {
    writeAppLog("QRIS_VERIFY_REJECTED_TEST", "Menolak payload test/simulator (sender: " . $sender . ", test: " . ($isTestFlag ? 'true' : 'false') . ", nominal: Rp " . number_format($nominal, 0, ',', '.') . "). Tidak ada settlement / voucher.");
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Payload test/simulator ditolak. Gunakan tombol Test Webhook (nominal 12345) untuk uji koneksi.']);
    exit;
}

// Catat notifikasi masuk ke log audit untuk melacak sinkronisasi nominal
writeAppLog("QRIS_VERIFY_REQUEST", "Menerima request verifikasi pembayaran nominal: Rp " . number_format($nominal, 0, ',', '.'));

// Muat engine core QRIS
require_once(__DIR__ . '/include/qris_core.php');

// Jalankan pemrosesan settlement
$result = processQrisSettlement($nominal, [
    'source' => 'webhook_android',
    'ref_id' => $eventId,
    'paid_time' => $paidTime
]);

if (isset($result['code'])) {
    http_response_code($result['code']);
    unset($result['code']);
}

echo json_encode($result);
exit;

