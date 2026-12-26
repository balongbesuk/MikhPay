<?php
/**
 * Cronjob / Cleaner untuk Transaksi QRIS Pending
 * Berfungsi untuk menghapus transaksi pending yang melewati TTL pesanan
 * agar kode unik bisa digunakan kembali.
 */

require_once dirname(__FILE__) . '/../include/config.php';

// Security check for HTTP/Web requests — wajib API Key
if (php_sapi_name() !== 'cli') {
    header('Content-Type: application/json');
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $apiKey = isset($headers['X-API-Key']) ? $headers['X-API-Key'] : (isset($headers['x-api-key']) ? $headers['x-api-key'] : (isset($_GET['api_key']) ? $_GET['api_key'] : ''));
    
    if (!verifySecret($apiKey, $mikhmon_api_key)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Forbidden. Invalid API Key.']);
        exit;
    }
}
$dir = __DIR__ . '/../voucher/';
$expiration_time = defined('MIKHPAY_ORDER_TTL') ? MIKHPAY_ORDER_TTL : 900; // satu TTL pesanan: alokasi, settlement, tampilan, countdown, cron
// Pesanan kandidat pembayaran ambigu yang ditahan untuk review admin
// tidak ikut terhapus walau lewat TTL, sampai admin menyelesaikannya.
$heldCandidateIds = [];
$heldFile = __DIR__ . '/../data/held_settlements.json';
if (file_exists($heldFile)) {
    $heldDecoded = json_decode(@file_get_contents($heldFile), true);
    if (is_array($heldDecoded)) {
        foreach ($heldDecoded as $h) {
            foreach (($h['candidate_order_ids'] ?? []) as $cid) $heldCandidateIds[] = (string)$cid;
        }
    }
}

if (is_dir($dir)) {
    $lockFile = __DIR__ . '/../data/settlement.lock';
    $lockFp = @fopen($lockFile, 'c+');
    if ($lockFp) {
        flock($lockFp, LOCK_EX);
    }

    $files = array_merge(
        glob($dir . 'trans-*.json'),
        glob($dir . 'trans-*.php')
    );
    $now = time();
    $deleted_count = 0;
    
    foreach ($files as $file) {
        $data = readTransactionFile($file);
        
        // Hapus hanya yang status pending dan usianya melebihi expiration_time
        if ($data && isset($data['status']) && $data['status'] === 'pending') {
            $created = isset($data['created_at']) ? $data['created_at'] : filemtime($file);
            if (($now - $created) >= $expiration_time
                && !in_array((string)($data['order_id'] ?? ''), $heldCandidateIds, true)) {
                @unlink($file);
                $deleted_count++;
            }
        }
    }

    if ($lockFp) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
    
    if (php_sapi_name() === 'cli' || isset($_GET['debug'])) {
        echo "Deleted $deleted_count expired pending transaction(s).\n";
    }
}
?>
