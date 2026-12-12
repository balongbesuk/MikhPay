<?php
/**
 * MikhPay REST API
 * Untuk integrasi sistem pembelian voucher otomatis.
 */

// Format output selalu JSON
header('Content-Type: application/json');

// Mematikan tampilan error mentah, diganti dengan respons JSON terstruktur
error_reporting(0);
ini_set('display_errors', 0);

// Rate Limiting (Maksimum 30 request per menit per IP)
$ipAddress = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0';

$rateLimitFile = __DIR__ . '/data/rate_limit.json';
$limit = 30; // request
$period = 60; // seconds

$allowed = true;
$remaining = $limit;
$now = time();

if (file_exists($rateLimitFile) || is_writable(dirname($rateLimitFile))) {
    $fp = fopen($rateLimitFile, 'c+');
    if ($fp) {
        if (flock($fp, LOCK_EX)) {
            $size = @filesize($rateLimitFile);
            $data = $size > 0 ? json_decode(fread($fp, $size), true) : [];
            if (!is_array($data)) $data = [];
            
            // Clean up expired records
            foreach ($data as $ip => $record) {
                if (isset($record['reset_time']) && $record['reset_time'] < $now) {
                    unset($data[$ip]);
                }
            }
            
            if (isset($data[$ipAddress])) {
                $record = $data[$ipAddress];
                if (isset($record['reset_time']) && $record['reset_time'] > $now) {
                    if (isset($record['count']) && $record['count'] >= $limit) {
                        $allowed = false;
                    } else {
                        $data[$ipAddress]['count'] = isset($data[$ipAddress]['count']) ? $data[$ipAddress]['count'] + 1 : 1;
                    }
                    $remaining = max(0, $limit - $data[$ipAddress]['count']);
                } else {
                    $data[$ipAddress] = [
                        'count' => 1,
                        'reset_time' => $now + $period
                    ];
                    $remaining = $limit - 1;
                }
            } else {
                $data[$ipAddress] = [
                    'count' => 1,
                    'reset_time' => $now + $period
                ];
                $remaining = $limit - 1;
            }
            
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($data));
            fflush($fp);
        }
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

if (!$allowed) {
    http_response_code(429);
    echo json_encode(['status' => 'error', 'message' => 'Too Many Requests. Rate limit exceeded. Try again later.']);
    exit;
}

// Add Rate Limit headers
header('X-RateLimit-Limit: ' . $limit);
header('X-RateLimit-Remaining: ' . $remaining);

// Load Config Utama
if (!file_exists(__DIR__ . '/include/config.php')) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Configuration file config.php not found.']);
    exit;
}
include_once(__DIR__ . '/include/config.php');

// Verifikasi API Key
$headers = function_exists('getallheaders') ? getallheaders() : [];
$inputBodyRaw = @file_get_contents('php://input');
$inputBodyJson = !empty($inputBodyRaw) ? json_decode($inputBodyRaw, true) : [];

$apiKey = isset($headers['X-API-Key']) 
    ? $headers['X-API-Key'] 
    : (isset($headers['x-api-key']) 
        ? $headers['x-api-key'] 
        : (isset($_SERVER['HTTP_X_API_KEY']) 
            ? $_SERVER['HTTP_X_API_KEY'] 
            : (isset($_REQUEST['api_key']) 
                ? $_REQUEST['api_key'] 
                : (isset($_POST['api_key']) 
                    ? $_POST['api_key'] 
                    : (isset($inputBodyJson['api_key']) ? $inputBodyJson['api_key'] : '')))));

$apiKey = trim((string)$apiKey);

// Validasi: Terima MIKHMON_API_KEY atau QRIS_SECRET_TOKEN
// (perbandingan waktu-konstan via verifySecret() — anti timing attack)
// Catatan (H6, v3.2.29): action=update_gopay_token di bawah memvalidasi ulang
// dan HANYA menerima MIKHMON_API_KEY lewat header/body POST — token QRIS /
// token webhook tidak berlaku untuk memutar token GoPay.
$isValidApiKey = verifySecret($apiKey, $mikhmon_api_key)
    || verifySecret($apiKey, $qris_secret_token);

if (!$isValidApiKey) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized. Invalid or missing API Key.']);
    exit;
}

// Aksi khusus pengelolaan token GoPay (tidak memerlukan koneksi router MikroTik)
$action = isset($_REQUEST['action']) ? $_REQUEST['action'] : '';

if ($action === 'gopay_status') {
    include_once(__DIR__ . '/include/autoload.php');
    $gopaySvc = new \App\Services\GoPayMerchantService();
    $status = $gopaySvc->getStatus();
    
    echo json_encode([
        'status' => 'success',
        'version' => defined('MIKHPAY_VERSION_SHORT') ? MIKHPAY_VERSION_SHORT : '3.2',
        'version_full' => defined('MIKHPAY_VERSION') ? MIKHPAY_VERSION : '3.2.0',
        'is_connected' => $status['is_connected'],
        'token_status' => isset($status['token_status']) ? $status['token_status'] : 'active',
        'merchant_name' => $status['merchant_name'],
        'merchant_id' => $status['merchant_id'],
        'last_sync' => $status['last_sync']
    ]);
    exit;
}

if ($action === 'update_gopay_token') {
    include_once(__DIR__ . '/include/autoload.php');

    // H6 (v3.2.29): memutar token GoPay hanya boleh dengan API key ADMIN
    // (MIKHMON_API_KEY) lewat header X-API-Key atau body POST/JSON — TIDAK
    // PERNAH lewat $_GET (kunci di URL tercatat di access log server/proxy).
    // Token QRIS / token webhook TIDAK boleh memutar token GoPay: kunci itu
    // disebar ke HP/MacroDroid dan pernah terkirim lewat URL, jadi tidak
    // boleh setara dengan kunci admin. Gate umum di atas sengaja TIDAK
    // dipakai di sini karena gate itu juga menerima $_REQUEST['api_key']
    // (termasuk query string) dan QRIS_SECRET_TOKEN.
    $adminKey = '';
    if (isset($headers['X-API-Key'])) {
        $adminKey = trim((string)$headers['X-API-Key']);
    } elseif (isset($headers['x-api-key'])) {
        $adminKey = trim((string)$headers['x-api-key']);
    } elseif (isset($_SERVER['HTTP_X_API_KEY'])) {
        $adminKey = trim((string)$_SERVER['HTTP_X_API_KEY']);
    } elseif (isset($_POST['api_key'])) {
        $adminKey = trim((string)$_POST['api_key']);
    } elseif (isset($inputBodyJson['api_key'])) {
        $adminKey = trim((string)$inputBodyJson['api_key']);
    }
    if (!verifySecret($adminKey, $mikhmon_api_key)) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Unauthorized. update_gopay_token membutuhkan API key admin (MIKHMON_API_KEY) lewat header X-API-Key atau body POST.']);
        exit;
    }

    // Token GoPay juga TIDAK PERNAH lewat $_GET (rahasia di URL tercatat di
    // access log) — hanya POST form atau body JSON. Aplikasi forwarder sudah
    // mengirim ketiganya lewat POST sejak v3.2.28 (H-01), jadi tidak ada
    // klien yang diputus oleh perubahan ini.
    $token = isset($_POST['token'])
        ? trim($_POST['token'])
        : (isset($inputBodyJson['token']) ? trim($inputBodyJson['token']) : '');

    $refreshToken = isset($_POST['refresh_token'])
        ? trim($_POST['refresh_token'])
        : (isset($inputBodyJson['refresh_token']) ? trim($inputBodyJson['refresh_token']) : '');

    $phone = isset($_POST['phone']) 
        ? trim($_POST['phone']) 
        : (isset($inputBodyJson['phone']) ? trim($inputBodyJson['phone']) : '');
        
    $merchantId = isset($_POST['merchant_id']) 
        ? trim($_POST['merchant_id']) 
        : (isset($inputBodyJson['merchant_id']) ? trim($inputBodyJson['merchant_id']) : '');
        
    if (empty($token)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Token sesi GoPay wajib diisi.']);
        exit;
    }
    
    $gopaySvc = new \App\Services\GoPayMerchantService();
    $res = $gopaySvc->saveManualToken($token, $phone, $merchantId);
    
    $settings = new \App\Models\AppSettings();
    if ($res['success'] && !empty($refreshToken)) {
        $settings->set('gopay_refresh_token', $refreshToken);
    }
    
    http_response_code($res['success'] ? 200 : 400);
    echo json_encode([
        'status' => $res['success'] ? 'success' : 'error',
        'message' => $res['message'],
        'merchant_name' => $settings->get('gopay_merchant_name', ''),
        'merchant_id' => $settings->get('gopay_merchant_id', '')
    ]);
    exit;
}

// Validasi Parameter Router Session
$session = isset($_REQUEST['session']) ? $_REQUEST['session'] : '';
if (empty($session) || !isset($data[$session])) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid or missing router session name.']);
    exit;
}

// Load routeros_api.class.php dan dependencies
include_once(__DIR__ . '/lib/routeros_api.class.php');
include_once(__DIR__ . '/lib/formatbytesbites.php');

// Parse data koneksi router dari data session
$iphost = explode('!', $data[$session][1])[1];
$userhost = explode('@|@', $data[$session][2])[1];
$passwdhost = explode('#|#', $data[$session][3])[1];
$currency = explode('&', $data[$session][6])[1];

$API = new RouterosAPI();
$API->debug = false;

// Konek ke MikroTik
if (!$API->connect($iphost, $userhost, decrypt($passwdhost))) {
    http_response_code(503);
    echo json_encode(['status' => 'error', 'message' => 'Failed to connect to MikroTik router. Check router status and API configuration.']);
    exit;
}

// Handle Aksi
$action = isset($_REQUEST['action']) ? $_REQUEST['action'] : '';

switch ($action) {
    case 'profiles':
        // Menampilkan daftar paket/profil hotspot
        $profiles = $API->comm("/ip/hotspot/user/profile/print");
        $resultList = [];

        foreach ($profiles as $prof) {
            if ($prof['name'] === 'default') continue;

            $onLogin = isset($prof['on-login']) ? $prof['on-login'] : '';
            $exploded = explode(',', $onLogin);
            
            $price = isset($exploded[2]) ? (float)$exploded[2] : 0;
            $validity = isset($exploded[3]) ? $exploded[3] : '';
            
            $resultList[] = [
                'name' => $prof['name'],
                'shared_users' => isset($prof['shared-users']) ? $prof['shared-users'] : '',
                'rate_limit' => isset($prof['rate-limit']) ? $prof['rate-limit'] : 'Unlimited',
                'price' => $price,
                'validity' => $validity,
                'currency' => $currency
            ];
        }

        echo json_encode(['status' => 'success', 'data' => $resultList]);
        break;

    case 'generate':
        // Generate voucher baru
        $profileName = isset($_REQUEST['profile']) ? $_REQUEST['profile'] : '';
        if (empty($profileName)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Profile name is required.']);
            exit;
        }

        // Ambil info profil untuk mendapatkan validitas dan harga
        $getProfile = $API->comm("/ip/hotspot/user/profile/print", [
            "?name" => $profileName
        ]);

        if (empty($getProfile)) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Profile not found on router.']);
            exit;
        }

        $onLogin = isset($getProfile[0]['on-login']) ? $getProfile[0]['on-login'] : '';
        $exploded = explode(',', $onLogin);
        $price = isset($exploded[2]) ? (float)$exploded[2] : 0;
        $validity = isset($exploded[3]) ? $exploded[3] : '';

        // Parameter Kustom Pembuatan Voucher
        $qty = isset($_REQUEST['qty']) ? (int)$_REQUEST['qty'] : 1;
        $qty = ($qty > 100) ? 100 : (($qty < 1) ? 1 : $qty); // Batasan qty 1-100 per request
        
        $userMode = isset($_REQUEST['user_mode']) ? $_REQUEST['user_mode'] : 'vc'; // vc (user=pass) atau up (user & pass)
        $userLength = isset($_REQUEST['user_length']) ? (int)$_REQUEST['user_length'] : 5;
        $userLength = ($userLength < 3 || $userLength > 12) ? 5 : $userLength;
        
        $charSet = isset($_REQUEST['char_set']) ? $_REQUEST['char_set'] : 'mix'; // mix, lower, upper, num, mix1, mix2
        $prefix = isset($_REQUEST['prefix']) ? preg_replace('/[^a-zA-Z0-9]/', '', $_REQUEST['prefix']) : '';
        $commentInput = isset($_REQUEST['comment']) ? $_REQUEST['comment'] : 'API Auto';
        
        $timelimit = isset($_REQUEST['timelimit']) ? $_REQUEST['timelimit'] : '';
        $datalimit = isset($_REQUEST['datalimit']) ? (float)$_REQUEST['datalimit'] : 0; // dalam bytes
        
        $server = isset($_REQUEST['server']) ? $_REQUEST['server'] : 'all';

        // Set Comment Format
        $comment = "API-" . rand(100, 999) . "-" . date("m.d.y") . "-" . $commentInput;
        
        $generatedVouchers = [];

        // Loop pembuatan voucher
        for ($i = 0; $i < $qty; $i++) {
            $username = '';
            $password = '';

            // Generate Username & Password berdasarkan charSet
            if ($userMode === 'up') {
                // User & Password terpisah
                switch ($charSet) {
                    case 'lower': $username = randLC($userLength); break;
                    case 'upper': $username = randUC($userLength); break;
                    case 'upplow': $username = randULC($userLength); break;
                    case 'mix1': $username = randNUC($userLength); break;
                    case 'mix2': $username = randNULC($userLength); break;
                    case 'num': $username = randN($userLength); break;
                    case 'mix':
                    default: $username = randNLC($userLength); break;
                }
                $password = randN($userLength);
            } else {
                // User = Password
                $shuf = $userLength;
                if ($charSet !== 'num' && $charSet !== 'mix' && $charSet !== 'mix1' && $charSet !== 'mix2') {
                    $a = ["1" => "", "", 1, 2, 2, 3, 3, 4, 4, 5, 5, 6, 6];
                    $shuf = $userLength - (isset($a[$userLength]) ? (int)$a[$userLength] : 2);
                }

                switch ($charSet) {
                    case 'lower': $username = randLC($shuf) . randN($userLength - $shuf); break;
                    case 'upper': $username = randUC($shuf) . randN($userLength - $shuf); break;
                    case 'upplow': $username = randULC($shuf) . randN($userLength - $shuf); break;
                    case 'num': $username = randN($userLength); break;
                    case 'mix1': $username = randNUC($userLength); break;
                    case 'mix2': $username = randNULC($userLength); break;
                    case 'mix':
                    default: $username = randNLC($userLength); break;
                }
                $password = $username;
            }

            $username = $prefix . $username;

            // Parameter tambah user ke RouterOS
            $addParams = [
                "server" => $server,
                "name" => $username,
                "password" => $password,
                "profile" => $profileName,
                "comment" => $comment
            ];

            if (!empty($timelimit)) {
                $addParams["limit-uptime"] = $timelimit;
            }
            if ($datalimit > 0) {
                $addParams["limit-bytes-total"] = (string)$datalimit;
            }

            // Daftarkan ke MikroTik
            $addRes = $API->comm("/ip/hotspot/user/add", $addParams);
            if (is_array($addRes) && isset($addRes['!trap'])) {
                continue;
            }

            $generatedVouchers[] = [
                'username' => $username,
                'password' => $password,
                'profile' => $profileName,
                'price' => $price,
                'validity' => $validity,
                'timelimit' => $timelimit ? $timelimit : 'Unlimited',
                'datalimit' => $datalimit ? formatBytes($datalimit, 2) : 'Unlimited',
                'comment' => $comment
            ];
        }

        echo json_encode([
            'status' => 'success',
            'message' => "Successfully generated $qty voucher(s).",
            'data' => $generatedVouchers
        ]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Invalid action. Supported actions: profiles, generate.']);
        break;
}

$API->disconnect();
