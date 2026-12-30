<?php
/**
 * MikhPay frontpage.php
 * Halaman depan pelanggan untuk pembelian voucher hotspot otomatis menggunakan QRIS Mandiri.
 */

error_reporting(E_ALL);
ini_set('display_errors', 0); // Matikan display_errors di produksi untuk keamanan
date_default_timezone_set('Asia/Jakarta');

// Start session safely if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'cookie_samesite' => 'Lax',
        'use_only_cookies' => true
    ]);
}

// H7 (v3.2.30): MAC dari URL (?mac=) TIDAK lagi dipakai sebagai bukti
// kepemilikan. Parameter itu bisa diketik siapa pun di address bar, jadi
// MAC di sana bukan bukti bahwa pengunjung adalah perangkat pembeli.
// Pengganti server-side (IP klien -> MAC lewat RouterOS
// /ip/hotspot/active/print) juga TIDAK bisa diandalkan di jalur ini:
// portal diakses lewat domain publik via Cloudflare Tunnel, sehingga IP
// yang dilihat PHP ($_SERVER['REMOTE_ADDR']) adalah egress tunnel, dan
// kalaupun CF-Connecting-IP dibaca, isinya IP WAN publik router yang
// dipakai bersama semua klien hotspot sesudah NAT — bukan IP LAN hotspot
// klien yang tercatat di /ip/hotspot/active. Jadi kepemilikan kini hanya
// Order ID + session_id (dan sesi admin). Hapus juga kunci sesi lama
// supaya tidak ada kode lain yang sempat membacanya.
unset($_SESSION['verified_mac']);

// HTTP Security Headers
header("X-Frame-Options: SAMEORIGIN");
header("X-Content-Type-Options: nosniff");
header("X-XSS-Protection: 1; mode=block");


// Pastikan folder voucher ada dan aman (.htaccess)
if (!file_exists(__DIR__ . '/voucher')) {
    mkdir(__DIR__ . '/voucher', 0755, true);
}
$htaccess_content = "Options -Indexes\n<FilesMatch \"^(\\.htaccess|trans-.*\\.(json|php)|.*\\.json)$\">\n    Order Deny,Allow\n    Deny from all\n</FilesMatch>\n";
if (!file_exists(__DIR__ . '/voucher/.htaccess') || file_get_contents(__DIR__ . '/voucher/.htaccess') !== $htaccess_content) {
    file_put_contents(__DIR__ . '/voucher/.htaccess', $htaccess_content);
}

// Include config
if (!file_exists(__DIR__ . '/include/config.php')) {
    die("Configuration file config.php not found.");
}
include_once(__DIR__ . '/include/config.php');
include_once(__DIR__ . '/include/env_config.php');
include_once(__DIR__ . '/include/autoload.php');
include_once(__DIR__ . '/include/csrf.php');
if (!isset($dbSettings) || !($dbSettings instanceof \App\Models\AppSettings)) {
    $dbSettings = new \App\Models\AppSettings();
}

// Konstanta batas form kontak HARUS didefinisikan sebelum handler di bawah:
// handler keluar (exit) sebelum eksekusi mencapai define() di dekat fungsi
// mikhpay_contact_rate_allow(), dan konstanta tidak ter-hoist seperti fungsi.
// Sebelumnya handler selalu fatal "Undefined constant" -> respons bukan JSON
// -> pelanggan melihat "kesalahan koneksi" (form kontak rusak sejak v3.2.28).
define('MIKHPAY_CONTACT_RATE_LIMIT', 5);
define('MIKHPAY_CONTACT_RATE_WINDOW', 600);

// Handle AJAX contact form submission
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_contact') {
    header('Content-Type: application/json');
    
    // CSRF verification. csrf_verify() keluar dengan halaman HTML 403,
    // yang di sisi AJAX terbaca sebagai "kesalahan koneksi"; untuk endpoint
    // JSON ini pakai pemeriksaan tanpa exit agar balasannya tetap JSON.
    if (!csrf_is_valid()) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Sesi halaman sudah kedaluwarsa. Silakan muat ulang halaman lalu kirim lagi.']);
        exit;
    }

    // Rate limit form kontak (H9): maks 5 pesan per IP per 10 menit.
    if (!mikhpay_contact_rate_allow()) {
        echo json_encode(['status' => 'error', 'message' => 'Terlalu banyak pesan dalam waktu singkat. Silakan tunggu beberapa menit sebelum mengirim lagi.']);
        exit;
    }

    $c_name = isset($_POST['c_name']) ? trim($_POST['c_name']) : '';
    $c_email = isset($_POST['c_email']) ? trim($_POST['c_email']) : '';
    $c_msg = isset($_POST['c_msg']) ? trim($_POST['c_msg']) : '';
    
    if (empty($c_name) || empty($c_msg)) {
        echo json_encode(['status' => 'error', 'message' => 'Nama lengkap dan pesan wajib diisi.']);
        exit;
    }
    if ($c_email !== '' && !filter_var($c_email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['status' => 'error', 'message' => 'Format alamat email tidak valid. Periksa lagi atau kosongkan.']);
        exit;
    }
    // Batas panjang: pesan diteruskan ke Telegram (maks 4096 karakter per
    // pesan); tanpa batas, pesan panjang ditolak Telegram dan pelanggan
    // hanya melihat kegagalan umum.
    if (mb_strlen($c_name) > 100 || mb_strlen($c_email) > 254 || mb_strlen($c_msg) > 2000) {
        echo json_encode(['status' => 'error', 'message' => 'Isian terlalu panjang. Nama maks 100 karakter dan pesan maks 2000 karakter.']);
        exit;
    }
    
    // Check if telegram bot is configured
    $dbSettings = new \App\Models\AppSettings();
    $token = $dbSettings->get('telegram_bot_token', mikhmonEnv('TELEGRAM_BOT_TOKEN', ''));
    $chatId = $dbSettings->get('telegram_chat_id', mikhmonEnv('TELEGRAM_CHAT_ID', ''));
    
    if (empty($token) || empty($chatId)) {
        echo json_encode(['status' => 'error', 'message' => 'Fitur kontak pesan dinonaktifkan sementara karena Telegram Bot belum diaktifkan oleh admin.']);
        exit;
    }
    
    // Format Telegram message
    $telegramMessage = "📩 <b>[MikhPay] Pesan Baru dari Pelanggan</b>\n\n";
    $telegramMessage .= "👤 <b>Nama:</b> " . htmlspecialchars($c_name) . "\n";
    $telegramMessage .= "📧 <b>Email:</b> " . (!empty($c_email) ? htmlspecialchars($c_email) : "-") . "\n";
    $telegramMessage .= "💬 <b>Pesan:</b>\n" . htmlspecialchars($c_msg) . "\n\n";
    $telegramMessage .= "📅 <i>Dikirim: " . date("d/m/Y H:i:s") . " WIB</i>";
    
    if (sendTelegramNotification($telegramMessage)) {
        echo json_encode(['status' => 'success', 'message' => 'Pesan Anda berhasil terkirim ke Telegram Support kami!']);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Gagal mengirim pesan ke Telegram. Hubungi admin via WhatsApp/Telegram Support.']);
    }
    exit;
}

// Auto-cleanup berkas transaksi usang secara berkala berbasis konfigurasi retensi
if (rand(1, 100) <= 5) {
    $dir = __DIR__ . '/voucher/';
    if (is_dir($dir)) {
        $retention_days = isset($dbSettings) ? max(1, (int)$dbSettings->get('log_retention_days', 2)) : 2;
        $pending_ttl = $retention_days * 86400;
        $settled_ttl = max(30, $retention_days) * 86400;
        $files = array_merge(
            glob($dir . 'trans-*.json'),
            glob($dir . 'trans-*.php')
        );
        foreach ($files as $file) {
            $age = time() - filemtime($file);
            if ($age <= $pending_ttl) continue;
            $tData = readTransactionFile($file);
            $st = isset($tData['status']) ? $tData['status'] : 'pending';
            if ($st === 'paid_pending_generate' || $st === 'processing') continue;
            if (($st === 'settlement' || $st === 'capture') && $age <= $settled_ttl) continue;
            @unlink($file);
        }
    }
}

// Safety defaults for QRIS config
$qris_mode = isset($qris_mode) ? filter_var($qris_mode, FILTER_VALIDATE_BOOLEAN) : false;
$qris_static_string = isset($qris_static_string) ? $qris_static_string : '';

// Batalkan transaksi aktif dari pengguna
if (isset($_GET['cancel_order'])) {
    $cancel_id = preg_replace('/[^a-zA-Z0-9\-]/', '', $_GET['cancel_order']);
    $filepath = __DIR__ . "/voucher/trans-" . $cancel_id . ".php";
    if (!file_exists($filepath)) {
        $filepath = __DIR__ . "/voucher/trans-" . $cancel_id . ".json";
    }
    if (file_exists($filepath)) {
        $tData = readTransactionFile($filepath);
        if ($tData && isset($tData['status']) && $tData['status'] === 'pending') {
            $sess_ok = !isset($tData['session_id']) || $tData['session_id'] === session_id();
            if ($sess_ok) {
                $tData['status'] = 'cancelled';
                $tData['cancelled_at'] = time();
                writeTransactionFile(__DIR__ . "/voucher/trans-" . $cancel_id . ".php", $tData);
                if (substr($filepath, -5) === '.json') {
                    @unlink($filepath);
                }
                writeAppLog("TRANSACTION_CANCELLED", "Order ID: " . $cancel_id . " dibatalkan oleh pengguna.");
            }
        }
    }
    unset($_SESSION['active_order_id']);
    unset($_SESSION['active_snap_token']);
    
    header("Location: index.php?session=" . urlencode($selected_session));
    exit;
}

// Endpoint Polling Pengecekan Status Keaktifan Router (Client-side fetch)
if (isset($_GET['check_router'])) {
    header('Content-Type: application/json');
    $sess = isset($_GET['session']) ? preg_replace('/[^a-zA-Z0-9\-]/', '', $_GET['session']) : '';
    $online = false;
    if (!empty($sess) && isset($data[$sess])) {
        include_once(__DIR__ . '/lib/routeros_api.class.php');
        $iphost = explode('!', $data[$sess][1])[1];
        $userhost = explode('@|@', $data[$sess][2])[1];
        $passwdhost = explode('#|#', $data[$sess][3])[1];
        
        $API = new RouterosAPI();
        $API->debug = false;
        $API->timeout = 2; // Fast timeout of 2 seconds
        if (@$API->connect($iphost, $userhost, decrypt($passwdhost))) {
            $online = true;
            $API->disconnect();
        }
    }
    echo json_encode(['online' => $online]);
    exit;
}

// Endpoint Polling Pengecekan Status Pembayaran (Client-side fetch)
if (isset($_GET['check_order'])) {
    header('Content-Type: application/json');
    $order_id = preg_replace('/[^a-zA-Z0-9\-]/', '', $_GET['check_order']);
    $filepath = __DIR__ . "/voucher/trans-" . $order_id . ".php";
    if (!file_exists($filepath)) {
        $filepath = __DIR__ . "/voucher/trans-" . $order_id . ".json";
    }
    
    if (file_exists($filepath)) {
        $trans = readTransactionFile($filepath);
        $isOwner = empty($trans['session_id'])
            || $trans['session_id'] === session_id()
            || isset($_SESSION['mikhmon']);
        if (!$isOwner) {
            echo json_encode(['status' => 'pending']);
            exit;
        }

        // Jika status masih pending (dan belum kedaluwarsa) serta integrasi GoPay aktif, picu pengecekan langsung ke GoBiz (cooldown 5 detik)
        $orderCreated = isset($trans['created_at']) ? (int)$trans['created_at'] : 0;
        if (isset($trans['status']) && $trans['status'] === 'pending' && ($orderCreated === 0 || (time() - $orderCreated) < MIKHPAY_ORDER_TTL)) {
            try {
                $gopaySettings = new \App\Models\AppSettings();
                if ($gopaySettings->get('gopay_sync_enabled', false) && !empty($gopaySettings->get('gopay_access_token', ''))) {
                    $lastSync = (int)$gopaySettings->get('gopay_last_sync', 0);
                    if ((time() - $lastSync) >= 5) {
                        $gopaySvc = new \App\Services\GoPayMerchantService();
                        $gopaySvc->syncPendingOrders();
                        $trans = readTransactionFile($filepath);
                    }
                }
            } catch (\Throwable $e) {
                // Abaikan error sementara agar respons polling client tetap lancar
            }
        }

        if (isset($trans['status']) && $trans['status'] === 'settlement' && !empty($trans['username'])) {
            echo json_encode([
                'status' => 'success',
                'username' => $trans['username'],
                'password' => $trans['password'],
                'profile' => isset($trans['profile']) ? $trans['profile'] : '',
                'price' => isset($trans['price']) ? $trans['price'] : 0,
                'validity' => isset($trans['validity']) ? $trans['validity'] : ''
            ]);
            exit;
        } elseif (isset($trans['status']) && ($trans['status'] === 'paid_pending_generate' || ($trans['status'] === 'settlement' && empty($trans['username'])))) {
            echo json_encode([
                'status' => 'paid_pending_generate',
                'order_id' => $order_id
            ]);
            exit;
        }
    }
    echo json_encode(['status' => 'pending']);
    exit;
}

// Tentukan session router default (ambil dari sesi pertama yang tersedia di config)
$available_sessions = [];
foreach ($data as $key => $val) {
    if ($key !== 'mikhmon') {
        $available_sessions[] = $key;
    }
}

$selected_session = isset($_GET['session']) ? $_GET['session'] : (isset($available_sessions[0]) ? $available_sessions[0] : '');

// Validasi ketat keamanan (Parameter Tampering Protection)
if ($selected_session === 'mikhmon' || !in_array($selected_session, $available_sessions)) {
    $selected_session = isset($available_sessions[0]) ? $available_sessions[0] : '';
}

// Ambil DNS name untuk auto-login hotspot
$dnsname = "";
if (isset($data[$selected_session])) {
    $dnsname = explode('^', $data[$selected_session][5])[1];
}

// Ambil Profil Paket
$profiles = [];
$error_msg = "";
$success_voucher = null;
$pending_voucher = null;
$router_online = false;
$snap_token = "";
$snap_order_id = "";

// Klaim / Cek Status Voucher via Order ID (untuk pembeli yang popup-nya tertutup atau beda browser)
if (isset($_GET['claim_order']) && !empty(trim($_GET['claim_order']))) {
    $claim_id = preg_replace('/[^a-zA-Z0-9\-]/', '', trim($_GET['claim_order']));
    $filepath = __DIR__ . "/voucher/trans-" . $claim_id . ".php";
    if (!file_exists($filepath)) {
        $filepath = __DIR__ . "/voucher/trans-" . $claim_id . ".json";
    }
    if (file_exists($filepath)) {
        $trans = readTransactionFile($filepath);
        // Cek kepemilikan (pola yang sama seperti check_order): order hanya
        // bisa diklaim oleh sesi browser yang membuatnya, atau oleh admin.
        // Tanpa ini, siapa pun yang menebak Order ID bisa mengambil voucher lunas.
        // H7 (v3.2.30): cabang MAC dihapus — ?mac= di URL bukan bukti
        // kepemilikan, dan lookup IP->MAC server-side tidak bisa
        // diandalkan di jalur domain publik (lihat komentar di atas).
        $isOwner = !$trans
            || empty($trans['session_id'])
            || $trans['session_id'] === session_id()
            || isset($_SESSION['mikhmon']);
        // Pembeli bot Telegram membuka tautan pembayaran dari chat-nya:
        // token klaim sekali pakai (hash tersimpan di transaksi) membuktikan
        // kepemilikan, lalu order diikat ke sesi browser ini dan token
        // dimatikan supaya tautan tidak bisa dipakai ulang/diteruskan.
        if (!$isOwner && $trans && !empty($_GET['claim_token'])
            && !empty($trans['telegram_claim_hash'])
            && hash_equals((string)$trans['telegram_claim_hash'], hash('sha256', (string)$_GET['claim_token']))) {
            $isOwner = true;
            $trans['session_id'] = session_id();
            unset($trans['telegram_claim_hash'], $trans['telegram_claim_token']);
            if (strpos($filepath, '.php') !== false) {
                writeTransactionFile($filepath, $trans);
            } else {
                file_put_contents($filepath, json_encode($trans));
            }
        }
        if (!$isOwner) {
            $error_msg = "Order ID ini tidak dapat diklaim dari perangkat/sesi ini. Silakan klaim dari perangkat yang sama saat membeli, atau hubungi Admin.";
            $trans = null;
        }
        // Jika masih pending dan auto-sync GoPay aktif, picu pengecekan langsung ke GoBiz
        if ($trans && isset($trans['status']) && $trans['status'] === 'pending') {
            $orderCreated = isset($trans['created_at']) ? (int)$trans['created_at'] : 0;
            if ($orderCreated === 0 || (time() - $orderCreated) < MIKHPAY_ORDER_TTL) {
                try {
                    if ($dbSettings->get('gopay_sync_enabled', false) && !empty($dbSettings->get('gopay_access_token', ''))) {
                        $lastSync = (int)$dbSettings->get('gopay_last_sync', 0);
                        if ((time() - $lastSync) >= 5) {
                            $gopaySvc = new \App\Services\GoPayMerchantService();
                            $gopaySvc->syncPendingOrders();
                            $trans = readTransactionFile($filepath);
                        }
                    }
                } catch (\Throwable $e) {}
            }
        }

        if ($trans && isset($trans['status']) && $trans['status'] === 'settlement' && !empty($trans['username'])) {
            $show_voucher_id = $claim_id;
            $success_voucher = [
                'username' => $trans['username'],
                'password' => isset($trans['password']) ? $trans['password'] : $trans['username'],
                'profile' => $trans['profile'],
                'price' => $trans['price'],
                'validity' => isset($trans['validity']) ? $trans['validity'] : ''
            ];
            $currency = isset($data[$selected_session]) ? explode('&', $data[$selected_session][6])[1] : 'Rp';
        } elseif ($trans && isset($trans['status']) && ($trans['status'] === 'paid_pending_generate' || ($trans['status'] === 'settlement' && empty($trans['username'])))) {
            $pending_voucher = [
                'order_id' => $claim_id,
                'profile' => isset($trans['profile']) ? $trans['profile'] : '',
                'price' => isset($trans['price']) ? $trans['price'] : 0,
                'validity' => isset($trans['validity']) ? $trans['validity'] : ''
            ];
            $currency = isset($data[$selected_session]) ? explode('&', $data[$selected_session][6])[1] : 'Rp';
        } elseif ($trans && isset($trans['status']) && $trans['status'] === 'pending') {
            $snap_order_id = $claim_id;
            $snap_token = isset($trans['qris_string']) ? $trans['qris_string'] : '';
            $transData = $trans;
            $_SESSION['active_order_id'] = $snap_order_id;
            $_SESSION['active_snap_token'] = $snap_token;
        } elseif ($trans && isset($trans['status']) && $trans['status'] === 'cancelled') {
            $error_msg = "Pesanan {$claim_id} berstatus dibatalkan. Jika Anda sudah terlanjur transfer, silakan hubungi Admin WhatsApp dengan menyertakan Order ID ini.";
        }
    } else {
        $error_msg = "Order ID '{$claim_id}' tidak ditemukan atau sudah kedaluwarsa.";
    }
}

// Tampilkan voucher sukses jika redirect kembali dari pembayaran
$show_voucher_id = isset($_GET['order_id']) ? preg_replace('/[^a-zA-Z0-9\-]/', '', $_GET['order_id']) : '';
if (isset($_GET['show_voucher']) && !empty($show_voucher_id)) {
    $filepath = __DIR__ . "/voucher/trans-" . $show_voucher_id . ".php";
    if (!file_exists($filepath)) {
        $filepath = __DIR__ . "/voucher/trans-" . $show_voucher_id . ".json";
    }
    if (file_exists($filepath)) {
        $trans = readTransactionFile($filepath);
        $isOwner = empty($trans['session_id'])
            || $trans['session_id'] === session_id()
            || isset($_SESSION['mikhmon']);
        if ($isOwner && isset($trans['status']) && $trans['status'] === 'settlement' && !empty($trans['username'])) {
            $success_voucher = [
                'username' => $trans['username'],
                'password' => $trans['password'],
                'profile' => $trans['profile'],
                'price' => $trans['price'],
                'validity' => $trans['validity']
            ];
            $currency = isset($data[$selected_session]) ? explode('&', $data[$selected_session][6])[1] : 'Rp';
        } elseif ($isOwner && isset($trans['status']) && ($trans['status'] === 'paid_pending_generate' || ($trans['status'] === 'settlement' && empty($trans['username'])))) {
            $pending_voucher = [
                'order_id' => $show_voucher_id,
                'profile' => isset($trans['profile']) ? $trans['profile'] : '',
                'price' => isset($trans['price']) ? $trans['price'] : 0,
                'validity' => isset($trans['validity']) ? $trans['validity'] : ''
            ];
            $currency = isset($data[$selected_session]) ? explode('&', $data[$selected_session][6])[1] : 'Rp';
        }
    }
}

// Konek ke MikroTik untuk list profil & cek status online (dengan cache 5 menit)
if (!empty($selected_session)) {
    include_once(__DIR__ . '/lib/routeros_api.class.php');
    include_once(__DIR__ . '/lib/formatbytesbites.php');

    if (isset($data[$selected_session])) {
        $iphost = explode('!', $data[$selected_session][1])[1];
        $userhost = explode('@|@', $data[$selected_session][2])[1];
        $passwdhost = explode('#|#', $data[$selected_session][3])[1];
        $currency = explode('&', $data[$selected_session][6])[1];

        // File-based profile cache (TTL: 5 menit)
        $cache_dir = __DIR__ . '/data';
        $cache_file = $cache_dir . '/profile_cache_' . preg_replace('/[^a-zA-Z0-9]/', '', $selected_session) . '.json';
        $cache_ttl = 300; // 5 menit
        $use_cache = false;

        if (file_exists($cache_file)) {
            $cache_age = time() - filemtime($cache_file);
            if ($cache_age < $cache_ttl) {
                $cached = json_decode(file_get_contents($cache_file), true);
                if (is_array($cached) && isset($cached['profiles'])) {
                    $profiles = $cached['profiles'];
                    $router_online = true;
                    $use_cache = true;
                }
            }
        }

        if (!$use_cache) {
            // Cache expired atau belum ada, query router
            $API = new RouterosAPI();
            $API->debug = false;

            if (@$API->connect($iphost, $userhost, decrypt($passwdhost))) {
                $router_online = true;
                $raw_profiles = $API->comm("/ip/hotspot/user/profile/print", array(
                    ".proplist" => "name,shared-users,rate-limit,on-login"
                ));
                if (is_array($raw_profiles)) {
                    foreach ($raw_profiles as $prof) {
                        if ($prof['name'] === 'default') continue;

                        $onLogin = isset($prof['on-login']) ? $prof['on-login'] : '';
                        $exploded = explode(',', $onLogin);
                        
                        $price = isset($exploded[2]) ? (float)$exploded[2] : 0;
                        if ($price <= 0) continue;
                        
                        $validity = isset($exploded[3]) ? $exploded[3] : '';
                        
                        $profiles[] = [
                            'name' => $prof['name'],
                            'shared_users' => isset($prof['shared-users']) ? $prof['shared-users'] : '1',
                            'rate_limit' => isset($prof['rate-limit']) ? $prof['rate-limit'] : 'Unlimited',
                            'price' => $price,
                            'validity' => $validity,
                            'currency' => $currency
                        ];
                    }

                    usort($profiles, function($a, $b) {
                        if ($a['price'] == $b['price']) return 0;
                        return ($a['price'] < $b['price']) ? -1 : 1;
                    });

                    // Simpan cache
                    @file_put_contents($cache_file, json_encode(['profiles' => $profiles, 'cached_at' => time()]));
                }
                $API->disconnect();
            } else {
                $router_online = false;
                $error_msg = "Sistem gagal terhubung ke router MikroTik.";
                writeAppLog("MIKROTIK_ERROR", "Gagal koneksi API MikroTik untuk sesi: " . $selected_session);
            }
        }
    } else {
        $router_online = false;
        $error_msg = "Sesi router belum dikonfigurasi.";
    }
}

// Fallback Paket Mockup (selalu didefinisikan agar ada deskripsi produk jika router offline)
$fallback_profiles = [
    [
        'name' => 'Paket Hemat 2 Jam',
        'rate_limit' => 'Up to 3 Mbps',
        'price' => 2000,
        'validity' => '2 Jam',
        'desc' => 'Cocok untuk browsing ringan, chatting, dan cek media sosial singkat.',
        'icon' => 'fa-bolt'
    ],
    [
        'name' => 'Paket Harian 24 Jam',
        'rate_limit' => 'Up to 5 Mbps',
        'price' => 5000,
        'validity' => '24 Jam',
        'desc' => 'Paket terpopuler untuk harian! Streaming video lancar dan bebas browsing seharian.',
        'icon' => 'fa-wifi'
    ],
    [
        'name' => 'Paket Mingguan 7 Hari',
        'rate_limit' => 'Up to 8 Mbps',
        'price' => 25000,
        'validity' => '7 Hari',
        'desc' => 'Lebih hemat untuk kebutuhan kerja atau sekolah dari rumah selama seminggu penuh.',
        'icon' => 'fa-calendar-week'
    ],
    [
        'name' => 'Paket Bulanan 30 Hari',
        'rate_limit' => 'Up to 15 Mbps',
        'price' => 90000,
        'validity' => '30 Hari',
        'desc' => 'Masa aktif terlama! Kecepatan prioritas, tanpa batas kuota, aktif sebulan penuh.',
        'icon' => 'fa-rocket'
    ]
];

// Pemetaan deskripsi + ikon paket berdasarkan DURASI (bukan indeks urutan).
// Dulu: deskripsi diambil dari $fallback_profiles[$idx % 4] sehingga dengan
// 6 profil router pemetaan bergeser (1-Hari dibilang "seminggu", 1-Minggu
// dibilang "sebulan", dst — H1). Kunci dinormalisasi dari validity router
// (mis. "4h", "1d", "7 Hari"); durasi tak dikenal memakai deskripsi generik
// yang netral, bukan deskripsi durasi lain.
// v3.2.56: label durasi Indonesia untuk kartu paket (4h -> "4 jam",
// 1d/24h -> "1 hari", 7d/1w -> "7 hari", 14d/2w -> "14 hari",
// 30d/1mo -> "30 hari"); nilai tak dikenal ditampilkan apa adanya.
function label_durasi_paket($validity) {
    $v = strtolower(str_replace(' ', '', trim((string)$validity)));
    $v = str_replace(['jam', 'hari', 'minggu', 'bulan'], ['h', 'd', 'w', 'mo'], $v);
    $peta = [
        '2h' => '2 jam', '4h' => '4 jam', '8h' => '8 jam',
        '24h' => '1 hari', '1d' => '1 hari',
        '7d' => '7 hari', '1w' => '7 hari',
        '14d' => '14 hari', '2w' => '14 hari',
        '30d' => '30 hari', '1mo' => '30 hari',
    ];
    return $peta[$v] ?? (string)$validity;
}

// v3.2.56: badge Terpopuler untuk paket harian (1 hari / 24 jam),
// mengikuti deskripsi paket harian yang memang menyebut terpopuler.
function paket_terpopuler($validity) {
    $v = strtolower(str_replace(' ', '', trim((string)$validity)));
    $v = str_replace(['jam', 'hari'], ['h', 'd'], $v);
    return in_array($v, ['1d', '24h'], true);
}

function deskripsi_paket($validity) {
    static $peta = [
        '4h'  => ['desc' => 'Cocok untuk browsing ringan, chatting, dan cek media sosial singkat.', 'icon' => 'fa-bolt'],
        '8h'  => ['desc' => 'Cukup untuk kerja atau belajar selama 8 jam, streaming lancar dan browsing bebas.', 'icon' => 'fa-wifi'],
        '1d'  => ['desc' => 'Paket terpopuler untuk harian! Streaming video lancar dan bebas browsing seharian.', 'icon' => 'fa-wifi'],
        '7d'  => ['desc' => 'Lebih hemat untuk kebutuhan kerja atau sekolah dari rumah selama seminggu penuh.', 'icon' => 'fa-calendar-week'],
        '14d' => ['desc' => 'Hemat untuk dua minggu penuh, cocok untuk kerja, sekolah, dan hiburan keluarga.', 'icon' => 'fa-calendar-alt'],
        '30d' => ['desc' => 'Masa aktif terlama! Kecepatan prioritas, tanpa batas kuota, aktif sebulan penuh.', 'icon' => 'fa-rocket'],
    ];
    static $generik = ['desc' => 'Akses internet hotspot cepat dan stabil tanpa batas kuota.', 'icon' => 'fa-wifi'];

    $v = strtolower(trim((string)$validity));
    $v = str_replace(' ', '', $v);
    // Samakan ejaan Indonesia dengan satuan singkat: "7hari" -> "7d", dst.
    $v = str_replace(['jam', 'hari', 'minggu', 'bulan'], ['h', 'd', 'w', 'mo'], $v);
    if (isset($peta[$v])) {
        return $peta[$v];
    }
    // Normalisasi numerik: "24h" -> "1d", "1w" -> "7d", "2w" -> "14d", "1mo" -> "30d".
    if (preg_match('/^(\d+)(h|d|w|mo)$/', $v, $m)) {
        $n = (int)$m[1];
        $u = $m[2];
        $key = null;
        if ($u === 'h') {
            $key = ($n === 24) ? '1d' : $n . 'h';
        } elseif ($u === 'd') {
            $key = $n . 'd';
        } elseif ($u === 'w') {
            $key = ($n * 7) . 'd';
        } elseif ($u === 'mo') {
            $key = '30d';
        }
        if ($key !== null && isset($peta[$key])) {
            return $peta[$key];
        }
    }
    return $generik;
}

// Harga termurah untuk klaim hero ("Mulai dari Rp ...") — dinamis dari profil
// router saat online, atau dari harga contoh fallback saat router offline.
$harga_termurah = 0;
if ($router_online && !empty($profiles)) {
    $harga_termurah = min(array_column($profiles, 'price'));
    $harga_termurah_contoh = false;
} else {
    $harga_termurah = min(array_column($fallback_profiles, 'price'));
    $harga_termurah_contoh = true;
}

// Batas global order pending baru per harga (B-S2, v3.2.27).
// Cooldown 10 detik + "satu pending per sesi" saja tidak cukup: penyerang
// bisa memutar session_id untuk membuat order pending baru sampai 99 kode
// unik satu harga habis. Karena itu hitung juga pembuatan order BARU per
// harga dasar secara global (semua sesi, semua pembeli) dalam jendela
// bergulir, disimpan di data/checkout_rate_limit.json (file runtime baru,
// pola api.php: fopen 'c+' + flock() yang hasilnya dicek).
// Angka: maks 30 order baru per harga per 10 menit. Pending menempati kode
// maks 15 menit, jadi penyerang paling banter menahan ~45 kode (< 99);
// pembeli sah di hotspot ini hanya segelintir per jam, jadi 30/10 menit
// jauh di atas kebutuhan normal. Yang dihitung hanya order yang lolos
// sampai alokasi kode (bukan percobaan gagal / order lama yang dipulihkan
// lewat satu-pending-per-sesi di atas). Kunci = harga dasar, karena
// alokasi kode unik memang per harga (bukan per nama profil).
define('MIKHPAY_CHECKOUT_RATE_LIMIT', 30);
define('MIKHPAY_CHECKOUT_RATE_WINDOW', 600);
function mikhpay_checkout_rate_allow($basePrice) {
    $file = __DIR__ . '/data/checkout_rate_limit.json';
    $now = time();
    $key = 'price:' . (int)$basePrice;
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        // Berkas tidak bisa dibuka: jangan matikan penjualan karena masalah
        // berkas (pola api.php), tapi catat supaya ketahuan.
        writeAppLog("CHECKOUT_RATE_LIMIT", "Tidak bisa membuka data/checkout_rate_limit.json; batas global dilewati terbuka.");
        return true;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        writeAppLog("CHECKOUT_RATE_LIMIT", "Gagal mengunci data/checkout_rate_limit.json; batas global dilewati terbuka.");
        return true;
    }
    $size = @filesize($file);
    $data = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
    if (!is_array($data)) $data = [];
    // Buang stempel di luar jendela + kunci yang sudah kosong.
    foreach ($data as $k => $stamps) {
        if (!is_array($stamps)) { unset($data[$k]); continue; }
        $data[$k] = array_values(array_filter($stamps, function ($t) use ($now) {
            return ($now - (int)$t) < MIKHPAY_CHECKOUT_RATE_WINDOW;
        }));
        if (empty($data[$k])) unset($data[$k]);
    }
    $count = isset($data[$key]) ? count($data[$key]) : 0;
    $allowed = $count < MIKHPAY_CHECKOUT_RATE_LIMIT;
    if ($allowed) {
        $data[$key][] = $now;
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data));
        fflush($fp);
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    return $allowed;
}

// Batas frekuensi form kontak (H9, v3.2.28).
// submit_contact punya CSRF tapi tanpa batas frekuensi: siapa pun bisa
// membanjiri Telegram admin dengan pesan. Pola yang sama dengan batas
// global checkout di atas (fopen 'c+' + flock() yang hasilnya dicek,
// fail-open + log bila berkas/kunci gagal), tapi kuncinya per IP karena
// yang dibatasi adalah pengirim, bukan harga. Angka: maks 5 pesan per IP
// per 10 menit — jauh di atas pemakaian wajar (satu-dua pesan per kunjungan)
// dan cukup rendah untuk membuat spam Telegram tidak berguna. Hanya
// frekuensi yang dibatasi; isi dan validasi pesan tidak berubah.
// (Konstanta MIKHPAY_CONTACT_RATE_* didefinisikan di atas, sebelum handler.)
function mikhpay_contact_rate_allow() {
    $file = __DIR__ . '/data/contact_rate_limit.json';
    $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
    $now = time();
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        // Berkas tidak bisa dibuka: jangan matikan form kontak karena masalah
        // berkas (pola api.php), tapi catat supaya ketahuan.
        writeAppLog("CONTACT_RATE_LIMIT", "Tidak bisa membuka data/contact_rate_limit.json; batas form kontak dilewati terbuka.");
        return true;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        writeAppLog("CONTACT_RATE_LIMIT", "Gagal mengunci data/contact_rate_limit.json; batas form kontak dilewati terbuka.");
        return true;
    }
    $size = @filesize($file);
    $data = ($size > 0) ? json_decode(fread($fp, $size), true) : [];
    if (!is_array($data)) $data = [];
    // Buang stempel di luar jendela + kunci yang sudah kosong.
    foreach ($data as $k => $stamps) {
        if (!is_array($stamps)) { unset($data[$k]); continue; }
        $data[$k] = array_values(array_filter($stamps, function ($t) use ($now) {
            return ($now - (int)$t) < MIKHPAY_CONTACT_RATE_WINDOW;
        }));
        if (empty($data[$k])) unset($data[$k]);
    }
    $count = isset($data[$ip]) ? count($data[$ip]) : 0;
    $allowed = $count < MIKHPAY_CONTACT_RATE_LIMIT;
    if ($allowed) {
        $data[$ip][] = $now;
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data));
        fflush($fp);
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    return $allowed;
}

// Proses Pembuatan Transaksi QRIS Snap
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['buy_profile'])) {
    // CSRF verification
    csrf_verify();
    // Cooldown rate limit check (10 detik)
    if (isset($_SESSION['last_checkout_time']) && (time() - $_SESSION['last_checkout_time'] < 10)) {
        $error_msg = "Harap tunggu 10 detik sebelum melakukan pesanan kembali.";
    } else {
        $_SESSION['last_checkout_time'] = time();

        // Pastikan tidak ada transaksi pending aktif milik Session ID browser ini
        $found_existing = null;
        $current_session_id = session_id();
        if (!empty($current_session_id)) {
            $dir = __DIR__ . '/voucher/';
            if (is_dir($dir)) {
                $files = array_merge(
                    glob($dir . 'trans-*.json'),
                    glob($dir . 'trans-*.php')
                );
                $now = time();
                foreach ($files as $file) {
                    $tData = readTransactionFile($file);
                    if ($tData && isset($tData['status']) && $tData['status'] === 'pending'
                        && isset($tData['session_id']) && $tData['session_id'] === $current_session_id
                        && ($now - $tData['created_at']) < MIKHPAY_ORDER_TTL) {
                        $found_existing = $tData;
                        break;
                    }
                }
            }
        }

        if ($found_existing) {
            // Restore transaksi pending yang sudah ada secara otomatis
            $snap_order_id = $found_existing['order_id'];
            $snap_token = isset($found_existing['qris_string']) ? $found_existing['qris_string'] : '';
            $transData = $found_existing;
            $_SESSION['active_order_id'] = $snap_order_id;
            $_SESSION['active_snap_token'] = $snap_token;
        } else {
            // Pastikan router harus online untuk membeli
            if (!$router_online) {
                $error_msg = "Gagal memproses transaksi: MikroTik sedang offline.";
            } else {
            $profile_to_buy = $_POST['buy_profile'];
            
            if (!empty($selected_session)) {
                include_once(__DIR__ . '/lib/routeros_api.class.php');
                include_once(__DIR__ . '/lib/formatbytesbites.php');

                $iphost = explode('!', $data[$selected_session][1])[1];
                $userhost = explode('@|@', $data[$selected_session][2])[1];
                $passwdhost = explode('#|#', $data[$selected_session][3])[1];
                $currency = explode('&', $data[$selected_session][6])[1];

                $API = new RouterosAPI();
                $API->debug = false;

                if ($API->connect($iphost, $userhost, decrypt($passwdhost))) {
                    $getProfile = $API->comm("/ip/hotspot/user/profile/print", [
                        "?name" => $profile_to_buy
                    ]);

                    if (!empty($getProfile)) {
                        $onLogin = isset($getProfile[0]['on-login']) ? $getProfile[0]['on-login'] : '';
                        $exploded = explode(',', $onLogin);
                        $price = isset($exploded[2]) ? (float)$exploded[2] : 0;
                        $validity = isset($exploded[3]) ? $exploded[3] : '';

                        // Generate Order ID unik dengan suffix acak agar tidak bisa ditebak
                        $rand_suffix = strtoupper(bin2hex(random_bytes(8)));
                        $snap_order_id = "MK-" . preg_replace('/[^a-zA-Z0-9]/', '', $selected_session) . "-" . preg_replace('/[^a-zA-Z0-9]/', '', $profile_to_buy) . "-" . time() . "-" . $rand_suffix;
                        
                        if ($qris_mode && !empty($qris_static_string)) {
                            // Cek status gateway GoPay jika auto-sync aktif
                            $gopaySyncActive = $dbSettings->get('gopay_sync_enabled', false) && !empty($dbSettings->get('gopay_access_token', ''));
                            if ($gopaySyncActive) {
                                $tokenStatus = $dbSettings->get('gopay_token_status', 'active');
                                if ($tokenStatus === 'expired') {
                                    $gopaySvc = new \App\Services\GoPayMerchantService();
                                    if ($gopaySvc->tryRefreshAccessToken()) {
                                        $tokenStatus = 'active';
                                    }
                                }
                                if ($tokenStatus === 'expired') {
                                    $snap_order_id = "";
                                    $error_msg = "Pembayaran QRIS otomatis sedang dalam pemeliharaan berkala. Silakan hubungi Admin WhatsApp untuk pembelian manual.";
                                    writeAppLog("QRIS_BLOCKED", "Pembuatan QRIS dicegah untuk paket '$profile_to_buy' karena token GoPay expired.");
                                }
                            }

                            // Batas global order pending baru per harga (B-S2):
                            // tolak SEBELUM alokasi kode unik bila jendela
                            // sudah penuh — pola yang sama seperti blok
                            // GoPay di atas (kosongkan order id + pesan).
                            if (!empty($snap_order_id) && !mikhpay_checkout_rate_allow($price)) {
                                $snap_order_id = "";
                                $error_msg = "Terlalu banyak pesanan untuk paket ini dalam waktu singkat. Silakan coba lagi beberapa menit lagi.";
                            }

                            if (!empty($snap_order_id)) {
                            // MODE QRIS MANDIRI
                            include_once(__DIR__ . '/lib/qris.php');

                            // Kunci settlement.lock saat mengalokasikan kode unik agar 2 pembeli bersamaan tidak mendapat nominal kembar
                            $lockFile = __DIR__ . '/data/settlement.lock';
                            $lockFp = @fopen($lockFile, 'c+');
                            if ($lockFp) {
                                flock($lockFp, LOCK_EX);
                            }

                            // Cari kode unik (1 - 99) pada harga paket yang sama yang sedang aktif (pending <= 15m) atau baru lunas (cooldown <= 10m)
                            $active_codes = [];
                            $dir = __DIR__ . '/voucher/';
                            $now = time();
                            if (is_dir($dir)) {
                                $files = array_merge(
                                    glob($dir . 'trans-*.json'),
                                    glob($dir . 'trans-*.php')
                                );
                                foreach ($files as $file) {
                                    $tData = readTransactionFile($file);
                                    if (!$tData || !isset($tData['status']) || !isset($tData['price'])) {
                                        continue;
                                    }
                                    $diff = (int)$tData['price'] - (int)$price;
                                    if ($diff < 1 || $diff > 99) {
                                        continue;
                                    }
                                    $st = $tData['status'];
                                    $createdAt = isset($tData['created_at']) ? (int)$tData['created_at'] : 0;
                                    $paidAt = isset($tData['paid_at']) ? (int)$tData['paid_at'] : $createdAt;
                                    if ($st === 'pending' && ($createdAt === 0 || ($now - $createdAt) < MIKHPAY_ORDER_TTL)) {
                                        $active_codes[] = $diff;
                                    } elseif (in_array($st, ['processing', 'settlement', 'paid_pending_generate'], true) && $paidAt > 0 && ($now - $paidAt) <= 600) {
                                        $active_codes[] = $diff;
                                    }
                                }
                            }
                            // Dapatkan angka 1-99 yang tidak sedang dipakai di paket harga ini
                            $available_codes = array_diff(range(1, 99), $active_codes);
                            if (empty($available_codes)) {
                                if ($lockFp) {
                                    flock($lockFp, LOCK_UN);
                                    fclose($lockFp);
                                }
                                $snap_order_id = "";
                                $error_msg = "Antrean pembayaran untuk paket ini sedang penuh. Silakan coba lagi dalam 1 menit.";
                            } else {
                                $unique_code = $available_codes[array_rand($available_codes)];
                                $total_price = $price + $unique_code;

                                $qrisGen = new QrisGenerator($qris_static_string);
                                $dynamic_qris_string = $qrisGen->generateDynamic($total_price);

                                $snap_token = $dynamic_qris_string;

                                // Simpan data pending transaksi
                                $transData = [
                                    'status' => 'pending',
                                    'order_id' => $snap_order_id,
                                    'session' => $selected_session,
                                    'profile' => $profile_to_buy,
                                    'price' => $total_price,
                                    'base_price' => $price,
                                    'validity' => $validity,
                                    'created_at' => $now,
                                    'client_ip' => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '',
                                    'session_id' => session_id(),
                                    'qris_string' => $dynamic_qris_string
                                ];

                                if (!file_exists(__DIR__ . '/voucher')) {
                                    mkdir(__DIR__ . '/voucher', 0755, true);
                                }
                                writeTransactionFile(__DIR__ . "/voucher/trans-" . $snap_order_id . ".php", $transData);
                                if ($lockFp) {
                                    flock($lockFp, LOCK_UN);
                                    fclose($lockFp);
                                }
                            }
                            }
                        } else {
                            $error_msg = "Sistem QRIS Mandiri belum dikonfigurasi.";
                            writeAppLog("QRIS_ERROR", "Gagal membuat qris untuk Order ID: " . $snap_order_id . ". QRIS Mode mati atau string kosong.");
                        }
                    } else {
                        $error_msg = "Profil paket tidak ditemukan.";
                        writeAppLog("CHECKOUT_ERROR", "Profil paket '" . $profile_to_buy . "' tidak ditemukan di router.");
                    }
                    $API->disconnect();
                } else {
                    $error_msg = "Gagal terhubung ke router MikroTik.";
                    writeAppLog("MIKROTIK_ERROR", "Gagal koneksi API MikroTik saat checkout profil: " . $profile_to_buy);
                }
            }
        }
        }
    }
}
// Load portal customization settings
$portal_title = isset($dbSettings) ? $dbSettings->get('portal_title', 'GalaxyNet') : 'GalaxyNet';
$portal_logo_url = isset($dbSettings) ? $dbSettings->get('portal_logo_url', '') : '';
$portal_accent_color = isset($dbSettings) ? $dbSettings->get('portal_accent_color', '#17966D') : '#17966D';
if (!preg_match('/^#[0-9a-fA-F]{3,8}$/', (string)$portal_accent_color)) {
    $portal_accent_color = '#17966D';
}
$portal_support_wa = isset($dbSettings) ? $dbSettings->get('portal_support_wa', '') : '';
$portal_support_telegram = isset($dbSettings) ? $dbSettings->get('portal_support_telegram', '') : '';
$portal_support_email = isset($dbSettings) ? $dbSettings->get('portal_support_email', '') : '';
$portal_office_address = isset($dbSettings) ? $dbSettings->get('portal_office_address', '') : '';
$portal_operational_hours = isset($dbSettings) ? $dbSettings->get('portal_operational_hours', '') : '';

// Tautan "Pesan lewat Bot Telegram": hanya tampil bila bot pemesanan
// terhubung (menu Aplikasi Telegram) dan username-nya tersimpan.
include_once(__DIR__ . '/include/telegram_bot.php');
$portal_telegram_bot_url = function_exists('mikhpay_tg_portal_bot_url')
    ? mikhpay_tg_portal_bot_url() : '';

// Tautan "Beli via WhatsApp": hanya tampil bila bot WhatsApp aktif
// dan jembatannya terhubung (menu Aplikasi WhatsApp).
include_once(__DIR__ . '/include/whatsapp_bot.php');
$portal_whatsapp_bot_url = function_exists('mikhpay_wa_portal_bot_url')
    ? mikhpay_wa_portal_bot_url() : '';

// Safety defaults for env config
$qris_mode = isset($qris_mode) ? filter_var($qris_mode, FILTER_VALIDATE_BOOLEAN) : false;?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($portal_title) ?> - Layanan Internet Wifi Voucher</title>
    <!-- SEO Meta Tags -->
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="description" content="Layanan internet hotspot instan berkecepatan tinggi dengan sistem voucher otomatis via QRIS dan E-Wallet. Cepat, stabil, dan tanpa kontrak bulanan.">
    <meta name="keywords" content="hotspot, voucher hotspot, internet murah, qris hotspot, mikhpay qris">
    
    <!-- Modern Typography & Icons (Local Offline-First for Captive Portal / Walled Garden) -->
    <link rel="stylesheet" href="css/font-awesome/css/font-awesome.min.css">
    <link rel="stylesheet" href="css/frontpage.css?v=<?= @filemtime(__DIR__ . '/css/frontpage.css') ?: 1 ?>">
    <style>
        :root {
            --primary: <?= $portal_accent_color ?>;
            --primary-glow: <?= $portal_accent_color ?>26;
        }
    </style>
</head>
<body>

    <!-- Translucent Navigation Bar -->
    <header class="nav-header">
        <div class="wrapper">
            <div style="display: flex; align-items: center; gap: 8px;">
                <a href="#" class="logo">
                    <span class="logo-tile" aria-hidden="true"><?php if (!empty($portal_logo_url)): ?><img src="<?= htmlspecialchars($portal_logo_url) ?>" alt=""><?php else: ?>M<?php endif; ?></span>
                    <span class="logo-text"><?= htmlspecialchars($portal_title) ?></span>
                </a>
                <span class="status-indicator-dot <?= $router_online ? 'online' : 'offline' ?>" title="<?= htmlspecialchars($portal_title) ?> Server: <?= $router_online ? 'Online' : 'Offline' ?>"></span>
            </div>
            <nav class="menu-links">
                <a href="#home" class="nav-active">Beranda</a>
                <a href="#paket">Paket Internet</a>
                <a href="#panduan">Cara Beli</a>
                <a href="#syarat">Syarat & Ketentuan</a>
                <a href="#kontak">Kontak</a>
                <a href="chat.php" data-open-chat>Chat Beli</a>
                <?php if ($portal_telegram_bot_url !== ''): ?>
                <a href="<?= htmlspecialchars($portal_telegram_bot_url) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-telegram" aria-hidden="true"></i> Bot Telegram</a>
                <?php endif; ?>
                <?php if ($portal_whatsapp_bot_url !== ''): ?>
                <a href="<?= htmlspecialchars($portal_whatsapp_bot_url) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Bot WhatsApp</a>
                <?php endif; ?>
            </nav>
        </div>
    </header>

    <div id="home"></div>

    <!-- Hero Section -->
    <section class="hero wrapper">
      <div class="hero-panel">
        <div class="hero-main">
          <span class="status-badge <?= $router_online ? 'status-online' : 'status-offline' ?>">
            <i class="fa <?= $router_online ? 'fa-circle-check' : 'fa-circle-exclamation' ?>" aria-hidden="true"></i>
            Status Router: <?= $router_online ? 'Online' : 'Offline / Maintenance' ?>
          </span>
          <h1>Internet Hotspot Cepat &amp; Stabil, Tanpa Kontrak Bulanan</h1>
          <p>Pilih paket sesuai kebutuhan, bayar dengan QRIS atau e-wallet, lalu masukkan kode voucher di halaman login hotspot.</p>
          <div class="cta-group">
            <a href="chat.php" data-open-chat class="btn-primary-action">Beli Voucher via Chat</a>
            <?php if ($portal_telegram_bot_url !== ''): ?>
            <a href="<?= htmlspecialchars($portal_telegram_bot_url) ?>" target="_blank" rel="noopener" class="btn-secondary-action"><i class="fa-brands fa-telegram" aria-hidden="true"></i> Pesan lewat Bot Telegram</a>
            <?php endif; ?>
            <?php if ($portal_whatsapp_bot_url !== ''): ?>
            <a href="<?= htmlspecialchars($portal_whatsapp_bot_url) ?>" target="_blank" rel="noopener" class="btn-secondary-action"><i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Beli via WhatsApp</a>
            <?php endif; ?>
            <a href="#panduan" class="hero-text-link">Cara beli</a>
          </div>
        </div>
        <aside class="hero-summary" aria-label="Ringkasan pembelian">
          <span class="hero-price-label">Paket mulai</span>
          <strong class="hero-price">Rp <?= number_format($harga_termurah, 0, ',', '.') ?><?= $harga_termurah_contoh ? ' (contoh)' : '' ?></strong>
          <ol class="hero-steps">
            <li><span>1</span>Pilih paket</li>
            <li><span>2</span>Bayar QRIS / e-wallet</li>
            <li><span>3</span>Masukkan kode voucher</li>
          </ol>
        </aside>
        <p class="hero-notice" role="note"><i class="fa fa-circle-info" aria-hidden="true"></i><span><strong>Pembelian online wajib pakai koneksi internet/data seluler dulu.</strong> Setelah mendapat kode voucher, sambungkan ke wifi hotspot ini lalu masukkan kodenya di halaman login.</span></p>

        <?php if (count($available_sessions) > 1): ?>
            <div>
                <div class="session-switcher">
                    <!-- S6 (v3.2.27): <label> untuk select pemilih sesi. -->
                    <label for="sessionSelect"><i class="fa fa-map-marker-alt"></i> Lokasi Hotspot:</label>
                    <form method="GET" id="sessionForm">
                        <input type="hidden" name="portal" value="1">
                        <select name="session" id="sessionSelect" onchange="document.getElementById('sessionForm').submit()">
                            <?php foreach ($available_sessions as $sess): ?>
                                <option value="<?= htmlspecialchars($sess) ?>" <?= ($selected_session === $sess) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($sess) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>
            </div>
        <?php endif; ?>
      </div>
    </section>

    <!-- Products Catalog Section -->
    <section class="products wrapper" id="paket">
        <?php
        $checkout_step = 1;
        if ($success_voucher) {
            $checkout_step = 3;
        } elseif (!empty($snap_token)) {
            $checkout_step = 2;
        }
        ?>
        <div class="section-header">
            <h2>Pilihan Paket Voucher</h2>
            <p>Pilih paket internet terbaik untuk menemani aktivitas harian Anda</p>
        </div>

        <!-- Checkout Stepper Tracker -->
        <div class="checkout-stepper">
            <div class="step <?= ($checkout_step === 1) ? 'active' : (($checkout_step > 1) ? 'completed' : '') ?>"<?= ($checkout_step === 1) ? ' aria-current="step"' : '' ?>>
                <div class="step-num"><?= ($checkout_step > 1) ? '<i class="fa fa-check"></i>' : '1' ?></div>
                <span class="step-label">Pilih Paket</span>
            </div>
            <div class="step-line"></div>
            <div class="step <?= ($checkout_step === 2) ? 'active' : (($checkout_step > 2) ? 'completed' : '') ?>"<?= ($checkout_step === 2) ? ' aria-current="step"' : '' ?>>
                <div class="step-num"><?= ($checkout_step > 2) ? '<i class="fa fa-check"></i>' : '2' ?></div>
                <span class="step-label">Pembayaran</span>
            </div>
            <div class="step-line"></div>
            <div class="step <?= ($checkout_step === 3) ? 'active' : '' ?>"<?= ($checkout_step === 3) ? ' aria-current="step"' : '' ?>>
                <div class="step-num">3</div>
                <span class="step-label">Hubungkan</span>
            </div>
        </div>

        <?php if (!empty($error_msg)): ?>
            <div class="alert-bar" style="flex-wrap: wrap;">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <div style="flex: 1; min-width: 220px;">
                    <strong>Pemberitahuan Sistem:</strong> <?= htmlspecialchars($error_msg) ?><br>
                    <small>
                        <?= !$router_online ? 'Pembelian sementara dinonaktifkan hingga router terhubung kembali. ' : '' ?>
                        Untuk detail harga &amp; produk tetap dapat dilihat di bawah ini.
                    </small>
                    <?php if (!empty($portal_support_wa)):
                        $clean_wa = preg_replace('/[^0-9]/', '', $portal_support_wa);
                        if (strpos($clean_wa, '08') === 0) {
                            $clean_wa = '62' . substr($clean_wa, 1);
                        }
                        $wa_manual_msg = "Halo Admin, saya ingin membeli voucher hotspot secara manual"
                            . (!empty($_POST['buy_profile']) ? " (Paket: " . $_POST['buy_profile'] . ")" : "")
                            . " karena pembayaran QRIS otomatis sedang maintenance.";
                        $wa_manual_url = "https://api.whatsapp.com/send?phone=" . urlencode($clean_wa) . "&text=" . urlencode($wa_manual_msg);
                    ?>
                        <div style="margin-top: 10px;">
                            <a href="<?= htmlspecialchars($wa_manual_url) ?>" target="_blank" style="display: inline-flex; align-items: center; gap: 6px; background: #10b981; color: #ffffff; padding: 7px 14px; border-radius: 8px; font-size: 12.5px; font-weight: 700; text-decoration: none;">
                                <i class="fa-brands fa-whatsapp" style="font-size: 15px;"></i> Beli Manual via WhatsApp (<?= htmlspecialchars($portal_support_wa) ?>)
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- Container Riwayat Pembelian (Dinamis via JS) -->
        <div id="voucherHistoryContainer" class="history-card" style="display: none; margin-bottom: 24px;">
            <div class="history-card-header">
                <h3><i class="fa fa-history"></i> Voucher Terakhir Anda</h3>
                <button type="button" onclick="clearVoucherHistory()" class="btn-clear-history">
                    <i class="fa fa-trash-can"></i> Hapus Riwayat
                </button>
            </div>
            <div class="history-card-body" id="voucherHistoryList">
                <!-- Diisi secara dinamis via JavaScript -->
            </div>
            <!-- S4 (v3.2.27): beri tahu bahwa riwayat tersimpan lokal di HP ini. -->
            <div class="history-card-note">Riwayat tersimpan di HP ini saja &mdash; hapus bila HP dipakai bersama.</div>
        </div>

        <!-- Cek Status / Ambil Voucher via Order ID -->
        <div class="order-lookup-card">
            <div class="order-lookup-label">
                <i class="fa fa-search" style="color: var(--primary);"></i> Sudah transfer namun popup tertutup? Ambil voucher via Order ID:
            </div>
            <form method="get" action="index.php" class="order-lookup-form">
                <input type="hidden" name="session" value="<?= htmlspecialchars($selected_session) ?>" />
                <input type="text" name="claim_order" value="<?= isset($_GET['claim_order']) ? htmlspecialchars($_GET['claim_order']) : '' ?>" placeholder="Masukkan Order ID (contoh: MK-...)" required class="order-lookup-input" />
                <button type="submit" class="order-lookup-btn">
                    Cek / Ambil
                </button>
            </form>
        </div>

        <?php if ($success_voucher): ?>
            <?php
            $login_url = "";
            if (!empty($dnsname)) {
                $login_url = "http://" . $dnsname . "/login?username=" . urlencode($success_voucher['username']) . "&password=" . urlencode($success_voucher['password']);
            }
            ?>
            <!-- Menampilkan Voucher Hasil Pembelian Sukses -->
            <div class="receipt-card">
                <div class="success-icon">
                    <i class="fa fa-check"></i>
                </div>
                <div class="receipt-title">Pembayaran Berhasil!</div>
                <div class="receipt-subtitle">Voucher internet Anda telah berhasil diterbitkan</div>

                <div class="voucher-box" style="text-align: left; padding: 20px; border-radius: 16px; background: rgba(99, 102, 241, 0.02); border: 1px dashed rgba(99, 102, 241, 0.2);">
                    <?php if ($success_voucher['username'] === $success_voucher['password']): ?>
                        <div>
                            <div style="font-size: 11px; font-weight: 800; color: var(--text-muted); margin-bottom: 8px; display: flex; align-items: center; gap: 6px; text-transform: uppercase; letter-spacing: 0.5px;">
                                <i class="fa fa-ticket" style="color: var(--primary);"></i> KODE VOUCHER / LOGIN HOTSPOT
                            </div>
                            <div class="voucher-code" id="voucherCode" style="margin-bottom: 4px; font-size: 28px; font-weight: 800; color: var(--primary); letter-spacing: 1.5px;"><?= htmlspecialchars($success_voucher['username']) ?></div>
                            <div style="font-size: 11px; color: var(--text-muted);">Gunakan kode di atas sebagai <b>Kode Voucher</b> (atau isi pada kolom <b>Username &amp; Password</b>).</div>
                        </div>
                    <?php else: ?>
                        <div>
                            <div style="font-size: 11px; font-weight: 800; color: var(--text-muted); margin-bottom: 8px; display: flex; align-items: center; gap: 6px; text-transform: uppercase; letter-spacing: 0.5px;">
                                <i class="fa fa-user-lock" style="color: var(--primary);"></i> LOGIN VIA USERNAME &amp; PASSWORD
                            </div>
                            <div style="display: flex; gap: 24px; flex-wrap: wrap;">
                                <div>
                                    <div class="voucher-code-label" style="font-size: 10px; text-transform: uppercase; color: var(--text-muted); font-weight: 600; margin-bottom: 2px;">Username</div>
                                    <div class="voucher-code" id="voucherCode" style="margin-bottom: 0; font-size: 24px; font-weight: 800; color: var(--primary); letter-spacing: 1px;"><?= htmlspecialchars($success_voucher['username']) ?></div>
                                </div>
                                <div style="border-left: 1px solid var(--border-color); padding-left: 20px;">
                                    <div class="voucher-code-label" style="font-size: 10px; text-transform: uppercase; color: var(--text-muted); font-weight: 600; margin-bottom: 2px;">Password</div>
                                    <div class="voucher-code" id="voucherPassword" style="margin-bottom: 0; font-size: 24px; font-weight: 800; color: var(--primary); letter-spacing: 1px;"><?= htmlspecialchars($success_voucher['password']) ?></div>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Peringatan Wifi (PENTING) -->
                <div style="background: #FFFBEB; border: 1px solid #FDE68A; border-radius: 16px; padding: 14px 18px; margin: 20px 0; text-align: left; font-size: 12px; color: #B45309; line-height: 1.5; display: flex; align-items: flex-start; gap: 10px; box-shadow: 0 4px 6px -1px rgba(217, 119, 6, 0.05);">
                    <i class="fa fa-triangle-exclamation" style="font-size: 18px; color: #D97706; margin-top: 1px; flex-shrink: 0;"></i>
                    <div>
                        <strong>PENTING!</strong> HP Anda harus sudah terhubung ke jaringan Wi-Fi Hotspot kami terlebih dahulu sebelum menekan tombol <b>Hubungkan Sekarang</b> atau memindai <b>QR Code</b> di bawah.
                    </div>
                </div>

                <!-- QR Code Section -->
                <div class="voucher-qrcode-section" style="background: rgba(0,0,0,0.01); border: 1px solid var(--border-color); border-radius: 20px; padding: 24px; text-align: center; margin-bottom: 28px;">
                    <div style="display: flex; flex-direction: column; align-items: center; gap: 12px;">
                        <canvas id="voucherQrCanvas" style="background: white; border: 1px solid var(--border-color); border-radius: 16px; padding: 10px; width: 160px; height: 160px; box-shadow: 0 10px 25px rgba(0,0,0,0.05);"></canvas>
                        <div>
                            <div style="font-size: 12px; font-weight: 800; color: var(--text-main); text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 4px;">Pindai QR untuk Masuk Otomatis</div>
                            <div style="font-size: 11px; color: var(--text-muted); max-width: 320px; margin: 0 auto; line-height: 1.4;">
                                Arahkan kamera HP Anda ke QR Code di atas untuk login secara otomatis tanpa memasukkan kode voucher secara manual.
                            </div>
                        </div>
                    </div>
                </div>

                <div class="receipt-info-grid">
                    <div class="receipt-info-item">
                        <span>Nama Paket</span>
                        <strong><?= htmlspecialchars($success_voucher['profile']) ?></strong>
                    </div>
                    <div class="receipt-info-item">
                        <span>Masa Aktif</span>
                        <strong><?= htmlspecialchars($success_voucher['validity'] ?: '-') ?></strong>
                    </div>
                    <div class="receipt-info-item">
                        <span>Total Bayar</span>
                        <strong>
                            <?php
                            if ($currency === 'RP' || $currency === 'Rp') {
                                echo "Rp " . number_format($success_voucher['price'], 0, ',', '.');
                            } else {
                                echo htmlspecialchars($currency) . " " . number_format($success_voucher['price']);
                            }
                            ?>
                        </strong>
                    </div>
                    <div class="receipt-info-item">
                        <span>Status</span>
                        <strong style="color: var(--accent);">Lunas / Aktif</strong>
                    </div>
                </div>

                <div class="receipt-actions" style="flex-direction: column; width: 100%; gap: 12px;">
                    <?php if (!empty($login_url)): ?>
                        <a href="<?= htmlspecialchars($login_url) ?>" onclick="autoCopyBeforeConnect(event, '<?= htmlspecialchars($success_voucher['username']) ?>')" class="btn-connect btn-connect-pulse">Hubungkan Sekarang</a>
                    <?php endif; ?>
                    <div style="display: flex; gap: 12px; width: 100%;">
                        <button class="btn-copy" onclick="copyVoucherCode()">Salin Kode</button>
                        <a href="index.php?portal=1&session=<?= urlencode($selected_session) ?>" class="btn-done">Selesai</a>
                    </div>
                    <?php
                    $wa_success_url = "";
                    if (!empty($portal_support_wa)) {
                        $clean_wa = preg_replace('/[^0-9]/', '', $portal_support_wa);
                        if (strpos($clean_wa, '08') === 0) {
                            $clean_wa = '62' . substr($clean_wa, 1);
                        }
                        $wa_msg = "Halo Admin, saya baru saja membeli voucher hotspot.\n\n"
                                . "Detail Transaksi:\n"
                                . "- Order ID: " . $show_voucher_id . "\n"
                                . "- Username: " . $success_voucher['username'] . "\n"
                                . "- Password: " . $success_voucher['password'] . "\n"
                                . "- Paket: " . $success_voucher['profile'] . "\n"
                                . "- Nominal: Rp " . number_format($success_voucher['price'], 0, ',', '.') . "\n\n"
                                . "Saya ada pertanyaan atau butuh bantuan mengenai voucher ini. Terima kasih.";
                        $wa_success_url = "https://api.whatsapp.com/send?phone=" . urlencode($clean_wa) . "&text=" . urlencode($wa_msg);
                    }
                    ?>
                    <?php if (!empty($wa_success_url)): ?>
                        <a href="<?= htmlspecialchars($wa_success_url) ?>" target="_blank" class="btn-wa-support" style="text-decoration: none; width: 100%; display: flex; align-items: center; justify-content: center; gap: 8px;">
                            <i class="fa-brands fa-whatsapp" style="font-size: 16px;"></i> Hubungi Support WhatsApp
                        </a>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Toast Copy Notification -->
            <div id="copyToast" class="toast-copy">
                <i class="fa fa-circle-check" style="color: #10b981; font-size: 16px;"></i>
                <span>Kode voucher berhasil disalin!</span>
            </div>

            <script src="js/qrious.min.js"></script>
            <script>
                function autoCopyBeforeConnect(event, codeText) {
                    event.preventDefault();
                    var targetUrl = event.currentTarget.getAttribute("href");
                    
                    if (typeof copyTextToClipboard === "function") {
                        copyTextToClipboard(codeText, function() {
                            window.location.href = targetUrl;
                        }, function() {
                            window.location.href = targetUrl;
                        });
                    } else {
                        window.location.href = targetUrl;
                    }
                }

                // Bersihkan data transaksi aktif dari localStorage setelah voucher sukses dimuat
                localStorage.removeItem('active_order_id');
                localStorage.removeItem('active_snap_token');

                // Simpan transaksi sukses ke riwayat pembelian lokal
                (function() {
                    try {
                        var history = JSON.parse(localStorage.getItem('mikhtrans_purchase_history') || '[]');
                        var orderId = <?= json_encode($show_voucher_id) ?>;
                        var username = <?= json_encode($success_voucher['username']) ?>;
                        var password = <?= json_encode($success_voucher['password']) ?>;
                        var profile = <?= json_encode($success_voucher['profile']) ?>;
                        var price = <?= json_encode($success_voucher['price']) ?>;
                        var validity = <?= json_encode($success_voucher['validity']) ?>;
                        var loginUrl = <?= json_encode($login_url) ?>;
                        var dateStr = new Date().toLocaleString('id-ID');
                        
                        var exists = history.some(function(item) { return item.order_id === orderId; });
                        if (!exists && orderId && username) {
                            history.unshift({
                                order_id: orderId,
                                username: username,
                                password: password,
                                profile: profile,
                                price: price,
                                validity: validity,
                                login_url: loginUrl,
                                date: dateStr
                            });
                            if (history.length > 5) {
                                history.pop();
                            }
                            localStorage.setItem('mikhtrans_purchase_history', JSON.stringify(history));
                        }
                    } catch (e) {
                        console.error('Error saving history:', e);
                    }
                })();

                // Inisialisasi QR Code
                var qr = new QRious({
                    element: document.getElementById('voucherQrCanvas'),
                    value: <?= json_encode($login_url ?: $success_voucher['username']) ?>,
                    size: 250
                });
            </script>
        <?php elseif ($pending_voucher): ?>
            <?php
            $wa_url = "";
            if (!empty($portal_support_wa)) {
                $clean_wa = preg_replace('/[^0-9]/', '', $portal_support_wa);
                if (strpos($clean_wa, '08') === 0) {
                    $clean_wa = '62' . substr($clean_wa, 1);
                }
                $wa_msg = "Halo Admin, saya baru saja membeli voucher di portal hotspot Anda.\n\n"
                        . "Detail Transaksi:\n"
                        . "- Order ID: " . $pending_voucher['order_id'] . "\n"
                        . "- Paket: " . $pending_voucher['profile'] . "\n"
                        . "- Nominal: Rp " . number_format($pending_voucher['price'], 0, ',', '.') . "\n\n"
                        . "Status transaksi lunas tetapi pembuatan voucher di router tertunda (router offline). Mohon bantuannya untuk diproses manual. Terima kasih.";
                $wa_url = "https://api.whatsapp.com/send?phone=" . urlencode($clean_wa) . "&text=" . urlencode($wa_msg);
            }
            ?>
            <!-- Menampilkan Info Transaksi Pending Karena Router Offline -->
            <div class="receipt-card" style="border-top: 5px solid #F59E0B;">
                <div class="success-icon" style="background: rgba(245, 158, 11, 0.1); color: #F59E0B;">
                    <i class="fa fa-exclamation-triangle"></i>
                </div>
                <div class="receipt-title">Pembayaran Diterima!</div>
                <div class="receipt-subtitle" style="margin-bottom: 24px;">Pembayaran Anda sukses, tetapi koneksi ke router hotspot sedang terganggu.</div>

                <div class="voucher-box" style="background: #FFFBEB; border: 1px dashed #FCD34D;">
                    <div style="font-size: 14px; color: #92400E; font-weight: bold; margin-bottom: 8px;">
                        Status: Pembuatan Voucher Tertunda
                    </div>
                    <div style="font-size: 12px; color: #B45309; line-height: 1.5; text-align: left;">
                        Sistem sedang mengantrekan pembuatan voucher Anda. Silakan hubungi pemilik hotspot dengan menunjukkan Order ID di bawah ini jika voucher tidak terbit secara otomatis dalam beberapa menit.
                    </div>
                </div>

                <div class="receipt-info-grid">
                    <div class="receipt-info-item">
                        <span>Order ID</span>
                        <strong id="pendingOrderId" style="font-family: monospace; display: inline-flex; align-items: center; gap: 6px;">
                            <?= htmlspecialchars($pending_voucher['order_id']) ?>
                            <i class="fa-regular fa-copy" style="cursor: pointer; color: var(--primary); font-size: 14px;" onclick="copyPendingOrderId()" title="Salin Order ID"></i>
                        </strong>
                    </div>
                    <div class="receipt-info-item">
                        <span>Nama Paket</span>
                        <strong><?= htmlspecialchars($pending_voucher['profile']) ?></strong>
                    </div>
                    <div class="receipt-info-item">
                        <span>Total Bayar</span>
                        <strong>
                            <?php
                            if ($currency === 'RP' || $currency === 'Rp') {
                                echo "Rp " . number_format($pending_voucher['price'], 0, ',', '.');
                            } else {
                                echo htmlspecialchars($currency) . " " . number_format($pending_voucher['price']);
                            }
                            ?>
                        </strong>
                    </div>
                </div>

                <div class="receipt-actions" style="flex-direction: column; width: 100%; gap: 12px;">
                    <?php if (!empty($wa_url)): ?>
                        <a href="<?= htmlspecialchars($wa_url) ?>" target="_blank" class="btn-wa-support" style="text-decoration: none; width: 100%; display: flex; align-items: center; justify-content: center; gap: 8px;">
                            <i class="fa-brands fa-whatsapp" style="font-size: 16px;"></i> Hubungi Admin via WhatsApp
                        </a>
                    <?php endif; ?>
                    <div style="display: flex; gap: 12px; width: 100%;">
                        <button class="btn-copy" onclick="copyPendingOrderId()" style="flex: 1;">Salin Order ID</button>
                        <a href="index.php?portal=1&session=<?= urlencode($selected_session) ?>" class="btn-done" style="flex: 1;">Selesai</a>
                    </div>
                </div>
            </div>

            <!-- Toast Copy Notification -->
            <div id="copyToastPending" class="toast-copy">
                <i class="fa fa-circle-check" style="color: #10b981; font-size: 16px;"></i>
                <span>Order ID berhasil disalin!</span>
            </div>

            <script>
                // Bersihkan data transaksi aktif dari localStorage
                localStorage.removeItem('active_order_id');
                localStorage.removeItem('active_snap_token');
            </script>
        <?php else: ?>
            <!-- Toolbar paket: petunjuk Geser (kiri) + Layout Switcher
                 Daftar/Geser (kanan) dalam satu baris aliran normal tepat
                 di atas kartu (v3.2.57; dulu toggle float:right melayang
                 di samping baris kartu pertama). -->
            <div class="products-toolbar">
                <div class="carousel-hint" id="carouselHint">&larr; Geser untuk melihat paket lainnya &rarr;</div>
                <div class="layout-toggle-container">
                    <button type="button" id="btnGridView" class="layout-toggle">
                        <i class="fa fa-th"></i> Daftar
                    </button>
                    <button type="button" id="btnCarouselView" class="layout-toggle">
                        <i class="fa fa-columns"></i> Geser
                    </button>
                </div>
            </div>
            <!-- Grid / Carousel Produk -->
            <div class="products-wrapper products-grid">
                <?php if ($router_online && !empty($profiles)): ?>
                    <!-- List paket dinamis dari router yang sedang online -->
                    <?php foreach ($profiles as $idx => $prof): ?>
                        <?php $fb = deskripsi_paket($prof['validity']); ?>
                        <div class="product-card">
                            <?php if (paket_terpopuler($prof['validity'])): ?><span class="plan-badge-popular">Terpopuler</span><?php endif; ?>
                            <div class="card-top">
                                <div class="plan-icon">
                                    <i class="fa <?= $fb['icon'] ?>"></i>
                                </div>
                                <h3 class="plan-title"><?= htmlspecialchars($prof['name']) ?></h3>
                                <p class="plan-description"><?= htmlspecialchars($fb['desc']) ?></p>
                                
                                <div class="plan-meta">
                                    <span><i class="fa-regular fa-clock"></i> Aktif: <?= htmlspecialchars($prof['validity'] ? label_durasi_paket($prof['validity']) : '-') ?></span>
                                    <?php if ($prof['rate_limit'] !== 'Unlimited'): ?>
                                        <span><i class="fa-solid fa-gauge-high"></i> Kecepatan: <?= htmlspecialchars($prof['rate_limit']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div>
                                <div class="plan-price-wrapper">
                                    <div class="plan-price-label">Harga</div>
                                    <div class="plan-price">
                                        <?php
                                        if ($prof['currency'] === 'RP' || $prof['currency'] === 'Rp') {
                                            echo "Rp " . number_format($prof['price'], 0, ',', '.');
                                        } else {
                                            echo htmlspecialchars($prof['currency']) . " " . number_format($prof['price']);
                                        }
                                        ?>
                                    </div>
                                </div>
                                <a href="chat.php?paket=<?= urlencode($prof['name']) ?>" data-open-chat data-chat-package="<?= htmlspecialchars($prof['name'], ENT_QUOTES, 'UTF-8') ?>" class="btn-buy-voucher">
                                    <i class="fa fa-comments"></i> Beli via Chat
                                </a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <!-- Tampilan paket fallback offline (tetap memajang deskripsi produk) -->
                    <?php foreach ($fallback_profiles as $mock): ?>
                        <div class="product-card card-offline">
                            <?php if (paket_terpopuler($mock['validity'])): ?><span class="plan-badge-popular">Terpopuler</span><?php endif; ?>
                            <div class="card-top">
                                <span class="status-badge status-offline" style="margin-bottom: 12px;">
                                    <i class="fa fa-ban"></i> Offline
                                </span>
                                <div class="plan-icon">
                                    <i class="fa <?= $mock['icon'] ?>"></i>
                                </div>
                                <h3 class="plan-title"><?= htmlspecialchars($mock['name']) ?></h3>
                                <p class="plan-description"><?= htmlspecialchars($mock['desc']) ?></p>
                                
                                <div class="plan-meta">
                                    <span><i class="fa-regular fa-clock"></i> Aktif: <?= htmlspecialchars(label_durasi_paket($mock['validity'])) ?></span>
                                    <span><i class="fa-solid fa-gauge-high"></i> Kecepatan: <?= htmlspecialchars($mock['rate_limit']) ?></span>
                                </div>
                            </div>
                            <div>
                                <div class="plan-price-wrapper">
                                    <div class="plan-price-label">Harga (contoh)</div>
                                    <div class="plan-price">Rp <?= number_format($mock['price'], 0, ',', '.') ?></div>
                                </div>
                                <button class="btn-buy-voucher" disabled>
                                    <i class="fa fa-shopping-cart"></i> Offline
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- How it Works Section -->
    <section class="how-it-works" id="panduan">
        <div class="wrapper">
            <div class="section-header">
                <h2>Langkah Mudah Menggunakan Hotspot</h2>
                <p>Ikuti 3 tahapan praktis berikut untuk memulai akses internet cepat Anda</p>
            </div>
            
            <div class="steps-container">
                <div class="step-card">
                    <div class="step-number">1</div>
                    <h3>Pilih Paket Internet</h3>
                    <p>Pilih paket voucher yang paling cocok dengan kebutuhan durasi dan kecepatan internet Anda di atas.</p>
                </div>
                <div class="step-card">
                    <div class="step-number">2</div>
                    <h3>Lakukan Pembayaran</h3>
                    <p>Klik tombol beli, lakukan pembayaran instan secara aman melalui QRIS (Gopay, OVO, Dana, LinkAja) atau transfer e-wallet. Pembelian online wajib pakai koneksi internet/data seluler dulu.</p>
                </div>
                <div class="step-card">
                    <div class="step-number">3</div>
                    <h3>Masukkan Kode Voucher</h3>
                    <p>Setelah pembayaran selesai, kode voucher akan otomatis muncul di layar Anda. Masukkan kode tersebut di halaman login hotspot kami.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Terms & Policies Section -->
    <section class="compliance-docs wrapper" id="syarat">
        <div class="section-header">
            <h2>Syarat, Ketentuan & Kebijakan</h2>
            <p>Harap luangkan waktu untuk membaca informasi kebijakan layanan kami secara transparan</p>
        </div>

        <div class="tabs-header" role="tablist">
            <button class="tab-btn active" role="tab" aria-selected="true" aria-controls="syarat-ketentuan" onclick="switchTab('syarat-ketentuan', this)">Syarat & Ketentuan</button>
            <button class="tab-btn" role="tab" aria-selected="false" aria-controls="kebijakan-pengembalian" onclick="switchTab('kebijakan-pengembalian', this)">Pengembalian Dana</button>
        </div>

        <!-- Syarat & Ketentuan Content -->
        <div class="tab-content active" id="syarat-ketentuan">
            <h3>Syarat & Ketentuan Layanan</h3>
            <p>Selamat datang di layanan <?= htmlspecialchars($portal_title) ?> Hotspot. Dengan membeli dan menggunakan voucher kami, Anda menyetujui seluruh ketentuan berikut:</p>
            <ol>
                <li><strong>Penggunaan Voucher:</strong> Setiap voucher hotspot hanya berlaku untuk 1 (satu) perangkat dalam satu satuan waktu akses, kecuali dinyatakan lain pada jenis paket.</li>
                <li><strong>Masa Berlaku Voucher:</strong> Masa aktif voucher dimulai sejak pengguna pertama kali melakukan koneksi (login) ke jaringan hotspot kami.</li>
                <li><strong>Batas Tanggung Jawab:</strong> Kami berupaya memberikan konektivitas terbaik. Namun, kami tidak bertanggung jawab atas gangguan sinyal yang disebabkan oleh faktor geografis, interferensi perangkat pengguna, atau kendala teknis tak terduga di luar jangkauan infrastruktur kami.</li>
                <li><strong>Larangan Penggunaan:</strong> Pengguna dilarang menggunakan layanan internet hotspot kami untuk aktivitas ilegal, penyebaran konten berhak cipta secara tidak sah, peretasan, spamming, serta tindakan kriminal siber lainnya yang melanggar hukum Negara Republik Indonesia.</li>
                <li><strong>Perubahan Layanan:</strong> <?= htmlspecialchars($portal_title) ?> Hotspot berhak menyesuaikan tarif, alokasi bandwidth, dan kebijakan operasional hotspot sewaktu-waktu demi menjaga kualitas layanan yang optimal bagi semua pelanggan.</li>
            </ol>
        </div>

        <!-- Kebijakan Pengembalian Dana Content -->
        <div class="tab-content" id="kebijakan-pengembalian">
            <h3>Kebijakan Pengembalian Dana & Layanan</h3>
            <p>Kepuasan Anda adalah komitmen utama kami. Berikut adalah rincian kebijakan pengembalian dana (refund) atas layanan kami:</p>
            <ol>
                <li><strong>Kriteria Pengembalian Dana:</strong> Pelanggan berhak mengajukan pengembalian dana penuh jika sistem hotspot mengalami gangguan total (down time) berkelanjutan lebih dari 24 jam berturut-turut yang disebabkan langsung oleh kendala server atau infrastruktur kami.</li>
                <li><strong>Pembatalan Transaksi:</strong> Transaksi pembayaran yang telah berhasil diproses tidak dapat dibatalkan atau dikembalikan apabila kode voucher telah aktif atau digunakan oleh pembeli.</li>
                <li><strong>Prosedur Pengajuan:</strong> Untuk mengajukan pengembalian dana, silakan kirimkan bukti mutasi pembayaran yang sah dan tangkapan layar kendala ke kontak bisnis resmi kami.</li>
                <li><strong>Waktu Proses:</strong> Dana pengembalian yang disetujui akan ditransfer kembali ke rekening bank atau e-wallet asal pelanggan dalam kurun waktu maksimal 3 (tiga) hari kerja sejak pengajuan disetujui.</li>
            </ol>
        </div>
    </section>

    <!-- Contact Section -->
    <section class="contact" id="kontak">
        <div class="wrapper">
            <div class="section-header">
                <h2>Hubungi Kontak Bisnis Kami</h2>
                <p>Ada kendala koneksi atau pertanyaan seputar voucher? Tim support kami siap membantu Anda</p>
            </div>

            <div class="contact-grid">
                <div class="contact-info-card">
                    <?php if (!empty($portal_support_email)): ?>
                    <div class="contact-item">
                        <i class="fa fa-envelope" aria-hidden="true"></i>
                        <div class="contact-item-text">
                            <h4>Email Support</h4>
                            <p><a href="mailto:<?= htmlspecialchars($portal_support_email) ?>"><?= htmlspecialchars($portal_support_email) ?></a></p>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($portal_support_wa)): ?>
                    <div class="contact-item">
                        <i class="fa-brands fa-whatsapp" style="color: #25D366; font-size: 20px;"></i>
                        <div class="contact-item-text">
                            <h4>WhatsApp Support</h4>
                            <p><a href="https://wa.me/<?= preg_replace('/[^0-9]/', '', $portal_support_wa) ?>" target="_blank" style="color: var(--primary); font-weight: 600; text-decoration: none;"><?= htmlspecialchars($portal_support_wa) ?></a></p>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($portal_support_telegram)): ?>
                    <div class="contact-item">
                        <i class="fa-brands fa-telegram" style="color: #0088cc; font-size: 20px;"></i>
                        <div class="contact-item-text">
                            <h4>Telegram Support</h4>
                            <p><a href="https://t.me/<?= htmlspecialchars($portal_support_telegram) ?>" target="_blank" style="color: var(--primary); font-weight: 600; text-decoration: none;">@<?= htmlspecialchars($portal_support_telegram) ?></a></p>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($portal_office_address)): ?>
                    <div class="contact-item">
                        <i class="fa fa-location-dot" aria-hidden="true"></i>
                        <div class="contact-item-text">
                            <h4>Alamat Kantor</h4>
                            <p><?= nl2br(htmlspecialchars($portal_office_address)) ?></p>
                        </div>
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($portal_operational_hours)): ?>
                    <div class="contact-item">
                        <i class="fa fa-clock" aria-hidden="true"></i>
                        <div class="contact-item-text">
                            <h4>Jam Operasional Support</h4>
                            <p><?= htmlspecialchars($portal_operational_hours) ?></p>
                        </div>
                    </div>
                    <?php endif; ?>
                    <?php if (empty($portal_support_email) && empty($portal_support_wa) && empty($portal_support_telegram) && empty($portal_office_address) && empty($portal_operational_hours)): ?>
                    <p class="contact-empty">Kontak support belum diatur. Gunakan formulir pesan di samping.</p>
                    <?php endif; ?>
                </div>

                <!-- Contact Message Form -->
                <form class="contact-form" id="customerContactForm">
                    <?= csrf_field() ?>
                    <div class="form-group">
                        <label for="c_name">Nama Lengkap</label>
                        <input type="text" id="c_name" name="c_name" required maxlength="100" autocomplete="name" placeholder="Masukkan nama Anda">
                    </div>
                    <div class="form-group">
                        <label for="c_email">Alamat Email</label>
                        <input type="email" id="c_email" name="c_email" maxlength="254" autocomplete="email" placeholder="name@example.com">
                    </div>
                    <div class="form-group">
                        <label for="c_msg">Pesan / Keluhan</label>
                        <textarea id="c_msg" name="c_msg" rows="4" required maxlength="2000" placeholder="Tuliskan keluhan atau pertanyaan Anda di sini..."></textarea>
                    </div>
                    <button type="submit" class="btn-submit">Kirim Pesan</button>
                </form>
            </div>
        </div>
    </section>

    <!-- Translucent Footer -->
    <footer>
        <div class="wrapper">
            <div class="footer-links">
                <a href="#home">Beranda</a>
                <a href="chat.php" data-open-chat>Beli Voucher</a>
                <a href="#syarat">Syarat & Ketentuan</a>
                <a href="#kontak">Hubungi Kami</a>
            </div>
            <p>&copy; <?= date("Y") ?> <?= htmlspecialchars($portal_title) ?> Hotspot. All Rights Reserved. Seluruh transaksi diproses dalam Rupiah (IDR).</p>
            <p style="font-size: 11px; color: var(--text-muted); padding-bottom: 60px;">Diintegrasikan dengan sistem billing otomatis MikhPay.</p>
        </div>
    </footer>

    <!-- Fixed Bottom Navigation Bar for Mobile -->
    <nav class="bottom-nav">
        <a href="#home" class="nav-item active">
            <i class="fa fa-home"></i>
            <span>Beranda</span>
        </a>
        <a href="chat.php" data-open-chat class="nav-item" aria-label="Beli Voucher via Chat">
            <i class="fa fa-ticket-alt" aria-hidden="true"></i>
            <span>Voucher</span>
        </a>
        <a href="#syarat" class="nav-item">
            <i class="fa fa-file-shield"></i>
            <span>Kebijakan</span>
        </a>
        <a href="#kontak" class="nav-item">
            <i class="fa fa-comments"></i>
            <span>Kontak</span>
        </a>
        <?php if ($portal_telegram_bot_url !== ''): ?>
        <a href="<?= htmlspecialchars($portal_telegram_bot_url) ?>" target="_blank" rel="noopener" class="nav-item" aria-label="Bot Telegram">
            <i class="fa-brands fa-telegram" aria-hidden="true"></i>
            <span>Telegram</span>
        </a>
        <?php endif; ?>
        <?php if ($portal_whatsapp_bot_url !== ''): ?>
        <a href="<?= htmlspecialchars($portal_whatsapp_bot_url) ?>" target="_blank" rel="noopener" class="nav-item" aria-label="Beli via WhatsApp">
            <i class="fa-brands fa-whatsapp" aria-hidden="true"></i>
            <span>WhatsApp</span>
        </a>
        <?php endif; ?>
    </nav>

    <!-- QRIS Transaction Overlay -->
    <?php if (!empty($snap_token)): ?>
        <style id="qrisModalLockStyle">
            body { overflow: hidden !important; }
            .loading-overlay {
                background: rgba(15, 23, 42, 0.7) !important;
                backdrop-filter: blur(12px) !important;
                -webkit-backdrop-filter: blur(12px) !important;
                display: block !important;
                padding: 20px 10px;
                position: fixed;
                top: 0;
                left: 0;
                width: 100%;
                height: 100%;
                z-index: 9999;
                overflow-y: auto;
                box-sizing: border-box;
            }
            .qris-modal-card {
                background: #ffffff;
                position: relative;
                border-radius: 16px;
                padding: 20px 16px;
                width: 100%;
                max-width: 360px;
                box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
                text-align: center;
                animation: qrisModalFade 0.4s cubic-bezier(0.16, 1, 0.3, 1);
                color: #1e293b;
                box-sizing: border-box;
                margin: 20px auto;
            }
            @keyframes qrisModalFade {
                from { opacity: 0; transform: scale(0.95) translateY(10px); }
                to { opacity: 1; transform: scale(1) translateY(0); }
            }
            .qris-header-title {
                font-size: 20px;
                font-weight: 800;
                color: #0f172a;
                margin: 0 0 6px 0;
                letter-spacing: -0.5px;
            }
            .qris-header-desc {
                font-size: 13px;
                color: #64748b;
                margin: 0 0 16px 0;
            }
            .timer-badge {
                background: #fef2f2;
                border: 1px solid #fca5a5;
                color: #ef4444;
                padding: 6px 14px;
                border-radius: 20px;
                font-size: 13px;
                font-weight: 700;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                margin-bottom: 20px;
                animation: timerPulse 2s infinite;
            }
            @keyframes timerPulse {
                0% { transform: scale(1); box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.2); }
                70% { transform: scale(1.02); box-shadow: 0 0 0 6px rgba(239, 68, 68, 0); }
                100% { transform: scale(1); box-shadow: 0 0 0 0 rgba(239, 68, 68, 0); }
            }
            .qris-qr-container {
                background: #ffffff;
                padding: 12px;
                border-radius: 16px;
                border: 1px solid #e2e8f0;
                display: inline-block;
                margin-bottom: 16px;
                box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
            }
            .btn-download-qris-new {
                background: #10b981;
                color: white;
                border: none;
                padding: 10px 18px;
                border-radius: 12px;
                font-weight: 700;
                cursor: pointer;
                font-size: 13px;
                display: inline-flex;
                align-items: center;
                gap: 8px;
                transition: all 0.2s;
                box-shadow: 0 4px 12px rgba(16, 185, 129, 0.2);
                margin-top: 10px;
                text-decoration: none;
            }
            .btn-download-qris-new:hover {
                background: #059669;
                transform: translateY(-1px);
                box-shadow: 0 6px 16px rgba(16, 185, 129, 0.3);
            }
            /* Tombol tutup modal TANPA membatalkan pesanan (U-K1)
               S5 (v3.2.27): 36x36 -> 44x44 (target sentuh). */
            .qris-modal-close {
                position: absolute;
                top: 12px;
                right: 12px;
                width: 44px;
                height: 44px;
                border-radius: 50%;
                background: #f1f5f9;
                color: #475569;
                border: 1px solid #e2e8f0;
                font-size: 20px;
                line-height: 1;
                cursor: pointer;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                padding: 0;
            }
            .qris-modal-close:hover {
                background: #e2e8f0;
                color: #1e293b;
            }
            /* Tombol cek status manual (U-K1) */
            .btn-check-status-new {
                background: #3b82f6;
                color: white;
                border: none;
                padding: 12px 18px;
                border-radius: 12px;
                font-weight: 700;
                cursor: pointer;
                font-size: 13.5px;
                width: 100%;
                display: flex;
                align-items: center;
                justify-content: center;
                gap: 8px;
                margin-bottom: 10px;
                box-sizing: border-box;
            }
            .btn-check-status-new:hover {
                background: #2563eb;
            }
            .btn-check-status-new:disabled {
                opacity: 0.6;
                cursor: wait;
            }
            /* Pesan status polling di dalam modal (U-K1) */
            .poll-status-msg {
                display: none;
                background: #fef3c7;
                border: 1px solid #fcd34d;
                color: #92400e;
                border-radius: 10px;
                padding: 10px 12px;
                font-size: 12px;
                line-height: 1.5;
                margin-bottom: 10px;
                text-align: center;
            }
            .qris-total-amount {
                font-size: 26px;
                color: #10b981;
                font-weight: 800;
                margin: 0 0 4px 0;
                letter-spacing: -0.5px;
            }
            .qris-warning-text {
                color: #ef4444;
                font-size: 13px;
                margin: 0 0 16px 0;
                font-weight: 700;
            }
            .qris-info-box {
                background: #f8fafc;
                border: 1px solid #e2e8f0;
                border-radius: 14px;
                padding: 12px;
                font-size: 11px;
                line-height: 1.5;
                color: #475569;
                text-align: left;
                margin-bottom: 20px;
            }
            .qris-info-box i {
                color: #3b82f6;
                font-size: 14px;
                float: left;
                margin-right: 8px;
                margin-top: 2px;
            }
            .btn-cancel-qris-new {
                background: transparent;
                border: 1px solid #cbd5e1;
                color: #64748b;
                padding: 10px 24px;
                border-radius: 12px;
                font-weight: 600;
                cursor: pointer;
                font-size: 14px;
                transition: all 0.2s;
                width: 100%;
                display: block;
                box-sizing: border-box;
                text-decoration: none;
            }
            .btn-cancel-qris-new:hover {
                background: #f1f5f9;
                color: #334155;
                border-color: #94a3b8;
            }
        </style>
        <div class="loading-overlay" id="loadingPayment">
            <div class="qris-modal-card">
                <button type="button" class="qris-modal-close" aria-label="Tutup tanpa membatalkan pesanan" title="Tutup (pesanan tetap berjalan, bisa dicek via Order ID)" onclick="closeQrisModal()">&times;</button>
                <h3 class="qris-header-title">Selesaikan Pembayaran</h3>
                <p class="qris-header-desc">Scan atau unduh QRIS di bawah ini</p>
                
                <?php
                // Sisa waktu pembayaran: TTL pesanan yang sama dengan
                // settlement/alokasi kode unik (MIKHPAY_ORDER_TTL).
                $remaining_seconds = MIKHPAY_ORDER_TTL;
                if (isset($transData['created_at'])) {
                    $elapsed = time() - $transData['created_at'];
                    $remaining_seconds = MIKHPAY_ORDER_TTL - $elapsed;
                    if ($remaining_seconds < 0) $remaining_seconds = 0;
                }
                
                $total_harga_unik = 0;
                $kode_unik_harga = 0;
                if (isset($transData['price']) && isset($transData['base_price'])) {
                    $total_harga_unik = $transData['price'];
                    $kode_unik_harga = $transData['price'] - $transData['base_price'];
                }
                ?>
                
                <div class="timer-badge">
                    <i class="fa fa-clock"></i> Bayar sebelum: <span id="countdownTimer"><?= sprintf('%02d:%02d', intdiv(max(0, $remaining_seconds), 60), max(0, $remaining_seconds) % 60) ?></span>
                </div>
                
                <div class="qris-qr-container" style="width: 100%; max-width: 280px; box-sizing: border-box; display: inline-flex; flex-direction: column; align-items: center;">
                    <div id="qrisCanvas" style="padding: 10px; background: white; border-radius: 12px; display: inline-block;"></div>
                    <button type="button" id="btnDownloadQris" class="btn-download-qris-new" style="width: 100%; justify-content: center; box-sizing: border-box;">
                        <i class="fa fa-download"></i> Simpan QRIS ke Galeri
                    </button>
                    <div class="qris-helper-tip" style="font-size: 11px; color: #64748b; margin-top: 8px; font-style: italic; line-height: 1.4; text-align: center;">
                        * Jika tombol tidak merespons di browser Wi-Fi, silakan ambil <b>Tangkapan Layar (Screenshot)</b> QR Code di atas.
                    </div>
                </div>
                
                <div class="qris-total-amount">
                    Rp <?= number_format($total_harga_unik, 0, ',', '.') ?>
                </div>
                <div class="qris-warning-text">
                    (Mohon transfer TEPAT hingga 3 digit terakhir!)
                </div>
                
                <div class="qris-info-box">
                    <i class="fa fa-info-circle"></i> Angka unik sebesar <b>Rp <?= $kode_unik_harga ?></b> ditambahkan sebagai verifikasi otomatis oleh sistem.<br>
                    <span style="display:inline-block; margin-top:4px;">Jika sudah transfer namun popup tertutup atau menunggu verifikasi bank, catat <b>Order ID</b> Anda untuk klaim voucher di halaman utama.</span>
                </div>
                
                <div style="font-size: 11px; color: #94a3b8; margin-bottom: 20px; display: flex; align-items: center; justify-content: center; gap: 6px; flex-wrap: wrap;">
                    <span>Order ID: <strong id="qrisOrderIdText" style="color: #475569;"><?= htmlspecialchars($snap_order_id) ?></strong></span>
                    <button type="button" onclick="(function(btn){ var t=document.getElementById('qrisOrderIdText').innerText; if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t);}else{var a=document.createElement('textarea');a.value=t;a.style.position='fixed';a.style.opacity='0';document.body.appendChild(a);a.select();document.execCommand('copy');document.body.removeChild(a);} btn.innerHTML='<i class=\'fa fa-check\'></i> Disalin!'; btn.style.background='#10b981'; btn.style.color='#fff'; btn.style.borderColor='#10b981'; setTimeout(function(){btn.innerHTML='<i class=\'fa fa-copy\'></i> Salin'; btn.style.background='#f1f5f9'; btn.style.color='#475569'; btn.style.borderColor='#cbd5e1';},1800); })(this)" style="background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px 12px; font-size: 11px; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; transition: all 0.2s;">
                        <i class="fa fa-copy"></i> Salin
                    </button>
                </div>
                
                <div id="pollStatusMsg" class="poll-status-msg" role="status"></div>
                <button type="button" id="btnCheckStatus" class="btn-check-status-new" onclick="checkOrderNow('<?= htmlspecialchars($snap_order_id) ?>')">
                    <i class="fa fa-check-circle"></i> Saya Sudah Bayar, Cek Status
                </button>
                <button type="button" id="btnShowCancelConfirm" onclick="document.getElementById('btnShowCancelConfirm').style.display='none'; document.getElementById('cancelConfirmBox').style.display='block';" class="btn-cancel-qris-new">Batalkan Pesanan (Jika Belum Bayar)</button>
                <div id="cancelConfirmBox" style="display: none; background: #fef2f2; border: 1px solid #fecaca; border-radius: 14px; padding: 14px; text-align: center; margin-top: 4px;">
                    <div style="color: #dc2626; font-weight: 800; font-size: 13px; margin-bottom: 4px;">
                        <i class="fa fa-exclamation-triangle"></i> Jangan batalkan jika SUDAH transfer!
                    </div>
                    <div style="color: #7f1d1d; font-size: 11.5px; line-height: 1.4; margin-bottom: 12px;">
                        Jika sudah transfer namun voucher belum muncul, tunggu beberapa menit lalu cek via Order ID.
                    </div>
                    <div style="display: flex; gap: 8px;">
                        <button type="button" onclick="document.getElementById('cancelConfirmBox').style.display='none'; document.getElementById('btnShowCancelConfirm').style.display='block';" style="flex: 1; background: #ffffff; color: #475569; border: 1px solid #cbd5e1; padding: 8px 12px; border-radius: 10px; font-weight: 700; font-size: 12.5px; cursor: pointer;">
                            Kembali
                        </button>
                        <button type="button" onclick="window.location.href='index.php?cancel_order=<?= urlencode($snap_order_id) ?>&session=<?= urlencode($selected_session) ?>'" style="flex: 1; background: #ef4444; color: #ffffff; border: none; padding: 8px 12px; border-radius: 10px; font-weight: 700; font-size: 12.5px; cursor: pointer;">
                            Ya, Batalkan
                        </button>
                    </div>
                </div>
                <?php if (!empty($portal_support_wa)):
                    $clean_wa_qris = preg_replace('/[^0-9]/', '', $portal_support_wa);
                    if (strpos($clean_wa_qris, '08') === 0) {
                        $clean_wa_qris = '62' . substr($clean_wa_qris, 1);
                    }
                    $wa_qris_msg = "Halo Admin, saya butuh bantuan pembayaran QRIS.\n"
                        . "- Order ID: " . $snap_order_id . "\n"
                        . "- Nominal: Rp " . number_format($total_harga_unik, 0, ',', '.');
                    $wa_qris_url = "https://api.whatsapp.com/send?phone=" . urlencode($clean_wa_qris) . "&text=" . urlencode($wa_qris_msg);
                ?>
                    <div style="margin-top: 14px; font-size: 11.5px; color: #64748b; line-height: 1.4;">
                        Sudah transfer tapi lama / ada kendala?<br>
                        <a href="<?= htmlspecialchars($wa_qris_url) ?>" target="_blank" style="color: #10b981; font-weight: 700; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; margin-top: 4px;">
                            <i class="fa-brands fa-whatsapp"></i> Hubungi Admin (<?= htmlspecialchars($portal_support_wa) ?>)
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <script src="js/qrcode.min.js"></script>
        <script>
            document.addEventListener("DOMContentLoaded", function() {
                var orderId = "<?= $snap_order_id ?>";
                var qrisString = "<?= $snap_token ?>";
                
                // Render QR Code
                var qrcode = new QRCode(document.getElementById("qrisCanvas"), {
                    text: qrisString,
                    width: 230,
                    height: 230,
                    colorDark : "#000000",
                    colorLight : "#ffffff",
                    correctLevel : QRCode.CorrectLevel.M
                });

                // Download QRIS Handler
                var btnDownload = document.getElementById("btnDownloadQris");
                if (btnDownload) {
                    btnDownload.addEventListener("click", function() {
                        var container = document.getElementById("qrisCanvas");
                        var img = container.querySelector("img");
                        var canvas = container.querySelector("canvas");
                        var dataUrl = "";
                        
                        if (img && img.src && img.src.indexOf("data:image") === 0) {
                            dataUrl = img.src;
                        } else if (canvas) {
                            dataUrl = canvas.toDataURL("image/png");
                        }
                        
                        if (dataUrl) {
                            var link = document.createElement("a");
                            link.href = dataUrl;
                            link.download = "qris_mikhpay_" + orderId + ".png";
                            document.body.appendChild(link);
                            link.click();
                            document.body.removeChild(link);
                        } else {
                            alert("Gagal mengunduh QRIS. Silakan ambil tangkapan layar (screenshot) kode QR di atas.");
                        }
                    });
                }

                // Countdown Timer Logic
                var duration = <?= $remaining_seconds ?>;
                var endTime = Date.now() + (duration * 1000);
                var countdownEl = document.getElementById("countdownTimer");
                
                function updateTimer() {
                    var now = Date.now();
                    var remainingSeconds = Math.ceil((endTime - now) / 1000);
                    
                    if (remainingSeconds <= 0) {
                        clearInterval(timerInterval);
                        if (typeof stopTransactionPolling === 'function') stopTransactionPolling();
                        countdownEl.innerHTML = "Kedaluwarsa!";
                        alert("Waktu batas pembayaran Anda telah habis. Silakan buat pesanan paket baru.");
                        // Tunda redirect 5 detik agar pesan (toast, tampil 4 detik) sempat dibaca.
                        setTimeout(function() {
                            window.location.href = 'index.php?portal=1&session=<?= urlencode($selected_session) ?>';
                        }, 5000);
                        return;
                    }
                    var minutes = Math.floor(remainingSeconds / 60);
                    var seconds = remainingSeconds % 60;
                    countdownEl.innerHTML = (minutes < 10 ? "0" : "") + minutes + ":" + (seconds < 10 ? "0" : "") + seconds;
                }
                
                updateTimer();
                var timerInterval = setInterval(updateTimer, 1000);
                
                // Inisialisasi koneksi WebSocket dengan fallback Polling otomatis
                initWebSocketConnection(orderId);

                // Tutup modal TANPA membatalkan pesanan — pembeli bisa klaim via Order ID.
                window.closeQrisModal = function() {
                    clearInterval(timerInterval);
                    if (typeof stopTransactionPolling === 'function') stopTransactionPolling();
                    var overlay = document.getElementById('loadingPayment');
                    if (overlay) overlay.style.display = 'none';
                    var lock = document.getElementById('qrisModalLockStyle');
                    if (lock) lock.disabled = true;
                };
            });
        </script>
    <?php endif; ?>

    <?php
    // H7 (v3.2.30): riwayat pembelian server-side berbasis MAC dihapus.
    // Daftar ini dulu menampilkan semua voucher lunas milik sebuah MAC
    // hanya karena pengunjung membawa ?mac= di URL — celah yang sama
    // dengan klaim (siapa pun yang menebak/mengetahui MAC bisa melihat
    // voucher orang lain). Riwayat per-browser tetap tersedia lewat
    // localStorage (js/frontpage.js menggabungkannya di bawah).
    $server_purchase_history = [];
    ?>

    <!-- Global Config and Javascript Controller -->
    <script>
        window.serverPurchaseHistory = <?= json_encode($server_purchase_history) ?>;
        var FrontpageConfig = {
            session: "<?= urlencode($selected_session) ?>",
            ws: {
                enabled: <?= !empty($ws_app_key) ? 'true' : 'false' ?>,
                key: "<?= htmlspecialchars($ws_app_key) ?>",
                cluster: "<?= htmlspecialchars($ws_cluster) ?>",
                host: "<?= htmlspecialchars($ws_host) ?>",
                port: "<?= htmlspecialchars($ws_port) ?>",
                scheme: "<?= htmlspecialchars($ws_scheme) ?>"
            }
        };
    </script>
    
    <!-- Load Pusher script if WebSocket is enabled -->
    <?php if (!empty($ws_app_key)): ?>
        <!-- S10 (v3.2.27): Pusher di-self-host (js/pusher.min.js, v8.0.2 —
             byte yang sama dengan yang disajikan https://js.pusher.com/8.0/
             pusher.min.js; API new Pusher()/subscribe()/bind() tidak
             berubah). Fallback ke polling di initWebSocketConnection
             dipertahankan bila berkas tak termuat. -->
        <script src="js/pusher.min.js"></script>
    <?php endif; ?>

    <script src="js/jquery.min.js"></script>
    <script src="js/frontpage.js?v=<?= @filemtime(__DIR__ . '/js/frontpage.js') ?: 1 ?>"></script>
    <!-- View Switcher Controller -->
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            var btnGrid = document.getElementById("btnGridView");
            var btnCarousel = document.getElementById("btnCarouselView");
            var wrapper = document.querySelector(".products-wrapper");
            var carouselHint = document.getElementById("carouselHint");

            if (btnGrid && btnCarousel && wrapper) {
                function setGrid() {
                    wrapper.className = "products-wrapper products-grid";
                    btnGrid.classList.add("active");
                    btnCarousel.classList.remove("active");
                    if (carouselHint) carouselHint.classList.remove("show");
                    localStorage.setItem("mikhmon_vcr_layout", "grid");
                }
                function setCarousel() {
                    wrapper.className = "products-wrapper products-carousel";
                    btnCarousel.classList.add("active");
                    btnGrid.classList.remove("active");
                    if (carouselHint) carouselHint.classList.add("show");
                    localStorage.setItem("mikhmon_vcr_layout", "carousel");
                }

                btnGrid.addEventListener("click", setGrid);
                btnCarousel.addEventListener("click", setCarousel);

                // Initialize layout (default carousel on mobile, grid on desktop)
                var stored = localStorage.getItem("mikhmon_vcr_layout");
                if (stored === "grid") {
                    setGrid();
                } else if (stored === "carousel") {
                    setCarousel();
                } else {
                    if (window.innerWidth <= 768) {
                        setCarousel();
                    } else {
                        setGrid();
                    }
                }
            }
        });

        /* Custom App Toast Notification Styles */
        const style = document.createElement('style');
        style.textContent = `
            .app-toast-container {
                position: fixed;
                top: 24px;
                left: 50%;
                transform: translateX(-50%) translateY(-100px);
                background: rgba(255, 255, 255, 0.95);
                backdrop-filter: blur(12px);
                -webkit-backdrop-filter: blur(12px);
                border-radius: 16px;
                box-shadow: 0 20px 40px rgba(0, 0, 0, 0.08), 0 1px 3px rgba(0, 0, 0, 0.02);
                border: 1px solid rgba(0, 0, 0, 0.06);
                padding: 16px 20px;
                display: flex;
                align-items: center;
                gap: 12px;
                z-index: 999999;
                max-width: 90%;
                width: 360px;
                box-sizing: border-box;
                transition: transform 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275), opacity 0.3s ease;
                opacity: 0;
                pointer-events: none;
                overflow: hidden;
            }
            .app-toast-container.show {
                transform: translateX(-50%) translateY(0);
                opacity: 1;
                pointer-events: auto;
            }
            .app-toast-icon {
                font-size: 20px;
                flex-shrink: 0;
            }
            .app-toast-icon.success { color: #10b981; }
            .app-toast-icon.error { color: #ef4444; }
            .app-toast-icon.info { color: #3b82f6; }
            .app-toast-message {
                font-size: 13px;
                font-weight: 700;
                color: #1e293b;
                line-height: 1.5;
                flex: 1;
                text-align: left;
            }
            .app-toast-close {
                background: none;
                border: none;
                color: #64748b;
                cursor: pointer;
                padding: 4px;
                font-size: 14px;
                display: flex;
                align-items: center;
                justify-content: center;
                border-radius: 50%;
                transition: background 0.2s, color 0.2s;
                margin-left: 8px;
            }
            .app-toast-close:hover {
                background: rgba(0, 0, 0, 0.05);
                color: #0f172a;
            }
            .app-toast-progress {
                position: absolute;
                bottom: 0;
                left: 0;
                height: 3px;
                width: 100%;
            }
            .app-toast-container.success .app-toast-progress { background: #10b981; }
            .app-toast-container.error .app-toast-progress { background: #ef4444; }
            .app-toast-container.info .app-toast-progress { background: #3b82f6; }
        `;
        document.head.appendChild(style);

        // Toast Javascript helper
        window.showAppNotification = function(message, type) {
            var existingToast = document.querySelector('.app-toast-container');
            if (existingToast) {
                existingToast.remove();
            }
            
            var toast = document.createElement('div');
            toast.className = 'app-toast-container ' + type;
            
            var iconClass = 'fa-circle-check app-toast-icon success';
            if (type === 'error') {
                iconClass = 'fa-circle-xmark app-toast-icon error';
            } else if (type === 'info') {
                iconClass = 'fa-circle-info app-toast-icon info';
            }
            
            var safeMessage = String(message).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/\n/g, '<br>');
            toast.innerHTML = `
                <i class="fa-solid ${iconClass}"></i>
                <div class="app-toast-message">${safeMessage}</div>
                <button type="button" class="app-toast-close" onclick="closeAppToast(this.parentElement)">
                    <i class="fa-solid fa-xmark"></i>
                </button>
                <div class="app-toast-progress"></div>
            `;
            
            document.body.appendChild(toast);
            
            var progressBar = toast.querySelector('.app-toast-progress');
            progressBar.style.transition = 'width 4s linear';
            progressBar.style.width = '100%';
            
            setTimeout(function() {
                toast.classList.add('show');
                setTimeout(function() {
                    progressBar.style.width = '0%';
                }, 50);
            }, 10);
            
            var autoCloseTimeout = setTimeout(function() {
                closeAppToast(toast);
            }, 4000);
            
            toast.dataset.timeoutId = autoCloseTimeout;
        };

        window.closeAppToast = function(toast) {
            if (!toast) return;
            if (toast.dataset.timeoutId) {
                clearTimeout(toast.dataset.timeoutId);
            }
            toast.classList.remove('show');
            setTimeout(function() {
                if (toast && toast.parentNode) {
                    toast.remove();
                }
            }, 400);
        };

        // Override default window.alert
        window.alert = function(message) {
            if (!message) return;
            var type = 'success';
            var lowerMsg = message.toLowerCase();
            if (lowerMsg.includes('gagal') || lowerMsg.includes('kesalahan') || lowerMsg.includes('habis') || lowerMsg.includes('tidak valid') || lowerMsg.includes('error')) {
                type = 'error';
            } else if (lowerMsg.includes('salin secara manual') || lowerMsg.includes('tangkapan layar') || lowerMsg.includes('username:')) {
                type = 'info';
            }
            showAppNotification(message, type);
        };

        // AJAX handler untuk Formulir Kontak & Keluhan Pelanggan ke Telegram Admin
        $(document).ready(function() {
            $('#customerContactForm').on('submit', function(e) {
                e.preventDefault();
                
                var $form = $(this);
                var $submitBtn = $form.find('.btn-submit');
                var originalBtnText = $submitBtn.text();
                
                $submitBtn.prop('disabled', true).text('Mengirim...');
                
                $.ajax({
                    url: window.location.href,
                    type: 'POST',
                    data: {
                        action: 'submit_contact',
                        _csrf_token: $form.find('input[name="_csrf_token"]').val(),
                        c_name: $('#c_name').val(),
                        c_email: $('#c_email').val(),
                        c_msg: $('#c_msg').val()
                    },
                    dataType: 'json',
                    timeout: 20000,
                    success: function(response) {
                        $submitBtn.prop('disabled', false).text(originalBtnText);
                        if (response.status === 'success') {
                            alert(response.message);
                            $form[0].reset();
                        } else {
                            alert(response.message);
                        }
                    },
                    error: function(xhr, textStatus) {
                        $submitBtn.prop('disabled', false).text(originalBtnText);
                        // Tampilkan pesan server bila ada (mis. sesi kedaluwarsa),
                        // jangan samarkan semua kegagalan sebagai masalah koneksi.
                        var serverMsg = xhr && xhr.responseJSON && xhr.responseJSON.message;
                        if (serverMsg) {
                            alert(serverMsg);
                        } else if (textStatus === 'timeout') {
                            alert('Pengiriman pesan terlalu lama. Periksa koneksi Anda lalu coba lagi.');
                        } else {
                            alert('Terjadi kesalahan koneksi saat mengirim pesan.');
                        }
                    }
                });
            });
        });
    </script>

    <!-- Chat melayang: panel chat.php di halaman yang sama, bukan tab baru -->
    <button type="button" id="chatFab" class="chat-fab" aria-label="Chat beli voucher" aria-expanded="false" aria-controls="chatPanel">
        <i class="fa fa-comments" aria-hidden="true"></i><span>Chat Beli</span>
    </button>
    <section id="chatPanel" class="chat-panel" hidden role="dialog" aria-label="Chat beli voucher">
        <div class="chat-panel-bar">
            <strong>Chat Beli Voucher</strong>
            <button type="button" id="chatMin" aria-label="Kecilkan chat"><i class="fa fa-minus" aria-hidden="true"></i></button>
            <button type="button" id="chatClose" aria-label="Tutup chat"><i class="fa fa-times" aria-hidden="true"></i></button>
        </div>
        <iframe id="chatFrame" title="Chat beli voucher" loading="lazy"></iframe>
    </section>
    <script>
    (function () {
        var fab = document.getElementById('chatFab'), panel = document.getElementById('chatPanel'),
            frame = document.getElementById('chatFrame');
        var savedScrollY = 0;
        function lockScroll() {
            savedScrollY = window.scrollY || window.pageYOffset || 0;
            document.body.style.position = 'fixed';
            document.body.style.top = (-savedScrollY) + 'px';
            document.body.style.left = '0'; document.body.style.right = '0';
            document.body.style.width = '100%';
        }
        function unlockScroll() {
            document.body.style.position = ''; document.body.style.top = '';
            document.body.style.left = ''; document.body.style.right = '';
            document.body.style.width = '';
            window.scrollTo(0, savedScrollY);
        }
        function notifyChatPanel(open) {
            // Chat di iframe berhenti polling saat panel tertutup dan
            // langsung cek status lagi saat dibuka.
            try { frame.contentWindow.postMessage({ type: 'mikhpay-chat-panel', open: open }, window.location.origin); } catch (e) {}
        }
        function openChat(pkg) {
            var src = 'chat.php?embed=1' + (pkg ? '&paket=' + encodeURIComponent(pkg) : '');
            if (frame.getAttribute('src') !== src) frame.setAttribute('src', src);
            if (panel.hidden) lockScroll();
            panel.hidden = false; fab.setAttribute('aria-expanded', 'true');
            document.body.classList.add('chat-open');
            notifyChatPanel(true);
        }
        function closeChat() {
            if (panel.hidden) return;
            panel.hidden = true; fab.setAttribute('aria-expanded', 'false');
            document.body.classList.remove('chat-open'); unlockScroll(); fab.focus();
            notifyChatPanel(false);
        }
        fab.addEventListener('click', function () { panel.hidden ? openChat() : closeChat(); });
        document.getElementById('chatClose').addEventListener('click', closeChat);
        document.getElementById('chatMin').addEventListener('click', closeChat);
        document.querySelectorAll('[data-open-chat]').forEach(function (a) {
            a.addEventListener('click', function (e) { e.preventDefault(); openChat(a.getAttribute('data-chat-package') || ''); });
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !panel.hidden) closeChat();
        });
    })();
    </script>
</body>
</html>
