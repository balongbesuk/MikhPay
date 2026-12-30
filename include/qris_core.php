<?php
/**
 * QRIS Settlement Core Processor
 * MikhPay Engine
 * 
 * Fungsi modular untuk memproses verifikasi transaksi QRIS nominal unik
 * dan pembuatan voucher MikroTik secara otomatis.
 * Digunakan oleh:
 * 1. qris_verify.php (Webhook / Android MikhPay Forwarder / MacroDroid)
 * 2. GoPayMerchantService.php (Background API Poller & Scraper)
 */

if (!defined('MIKHPAY_QRIS_CORE_LOADED')) {
    define('MIKHPAY_QRIS_CORE_LOADED', true);
}

/**
 * Buat voucher hotspot di MikroTik untuk data transaksi dan perbarui statusnya.
 */
function generateHotspotVoucherForOrder(&$trans, $comment = '') {
    global $data;
    if (!isset($data)) {
        @include_once(__DIR__ . '/config.php');
    }
    $selected_session = isset($trans['session']) ? $trans['session'] : '';
    $profile_to_buy = isset($trans['profile']) ? $trans['profile'] : '';
    $order_id = isset($trans['order_id']) ? $trans['order_id'] : '';

    if (!isset($data[$selected_session])) {
        $trans['status'] = 'paid_pending_generate';
        $trans['router_error'] = "Session " . $selected_session . " tidak ditemukan di database.";
        return false;
    }

    include_once(__DIR__ . '/../lib/routeros_api.class.php');
    include_once(__DIR__ . '/../lib/formatbytesbites.php');

    $iphost = explode('!', $data[$selected_session][1])[1];
    $userhost = explode('@|@', $data[$selected_session][2])[1];
    $passwdhost = explode('#|#', $data[$selected_session][3])[1];

    $API = new RouterosAPI();
    $API->debug = false;

    if (!$API->connect($iphost, $userhost, decrypt($passwdhost))) {
        $trans['status'] = 'paid_pending_generate';
        $trans['router_error'] = "ErrNo: " . $API->error_no . ", ErrStr: " . $API->error_str;
        return false;
    }

    $userLength = 5;
    $username = function_exists('randNLC')
        ? randNLC($userLength)
        : substr(str_shuffle("abcdefghjkmnpqrstuvwxyz23456789"), 0, $userLength);
    $password = $username;
    if (empty($comment)) {
        $comment = "vc-QRIS-" . $order_id . "-" . date("m.d.y");
    }

    $result = $API->comm("/ip/hotspot/user/add", [
        "server" => "all",
        "name" => $username,
        "password" => $password,
        "profile" => $profile_to_buy,
        "comment" => $comment
    ]);
    $API->disconnect();

    if (is_array($result) && isset($result['!trap'])) {
        $trans['status'] = 'paid_pending_generate';
        $trans['router_error'] = json_encode($result);
        return false;
    }

    $trans['status'] = 'settlement';
    $trans['username'] = $username;
    $trans['password'] = $password;
    $trans['paid_at'] = time();
    unset($trans['router_error']);
    return true;
}


/** Direktori dasar instalasi (override global hanya untuk uji lokal). */
function mikhpay_qris_base_dir() {
    if (!empty($GLOBALS['mikhpay_qris_base_dir'])) {
        return rtrim((string)$GLOBALS['mikhpay_qris_base_dir'], '/');
    }
    return dirname(__DIR__);
}

/**
 * Pembayaran ambigu yang ditahan untuk review admin: nominal cocok ke
 * lebih dari satu pesanan pending, jadi voucher TIDAK diterbitkan ke
 * tebakan mana pun. Admin memilih pesanan yang benar di Pending Queue
 * (mikhpay_resolve_held_settlement).
 */
function mikhpay_held_settlements_read() {
    $file = mikhpay_qris_base_dir() . '/data/held_settlements.json';
    if (!file_exists($file)) return [];
    $decoded = json_decode(@file_get_contents($file), true);
    return is_array($decoded) ? $decoded : [];
}

function mikhpay_held_settlements_write($held) {
    $file = mikhpay_qris_base_dir() . '/data/held_settlements.json';
    return @file_put_contents($file, json_encode(array_values($held)));
}

/**
 * Selesaikan pembayaran yang ditahan ke pesanan pilihan admin.
 * Pesanan harus salah satu kandidat pembayaran itu dan masih pending
 * (boleh sudah lewat TTL — pembayarannya sendiri yang ditahan).
 */
function mikhpay_resolve_held_settlement($heldId, $orderId) {
    $base = mikhpay_qris_base_dir();
    $lockFp = @fopen($base . '/data/settlement.lock', 'c+');
    if ($lockFp) flock($lockFp, LOCK_EX);

    $held = mikhpay_held_settlements_read();
    $entry = null;
    foreach ($held as $i => $h) {
        if (($h['id'] ?? '') === $heldId) { $entry = $h; unset($held[$i]); break; }
    }
    $candidates = $entry['candidate_order_ids'] ?? [];
    if (!$entry || !in_array($orderId, $candidates, true)) {
        if ($lockFp) { flock($lockFp, LOCK_UN); fclose($lockFp); }
        return ['status' => 'error', 'message' => 'Pembayaran tertahan / pesanan tidak ditemukan.'];
    }
    $file = $base . '/voucher/trans-' . $orderId . '.php';
    if (!file_exists($file)) $file = $base . '/voucher/trans-' . $orderId . '.json';
    $trans = file_exists($file) ? readTransactionFile($file) : null;
    if (!$trans || ($trans['status'] ?? '') !== 'pending') {
        if ($lockFp) { flock($lockFp, LOCK_UN); fclose($lockFp); }
        return ['status' => 'error', 'message' => 'Pesanan tidak lagi pending.'];
    }
    $trans['status'] = 'processing';
    $trans['paid_at'] = (int)($entry['paid_time'] ?? 0) ?: (int)($entry['received_at'] ?? time());
    $trans['verified_by'] = 'admin_review';
    unset($trans['ambiguous_held_id'], $trans['ambiguous_held_at']);
    // Kandidat lain bukan pemilik pembayaran ini: bersihkan penanda
    // ambigu mereka agar statusnya kembali pending/kedaluwarsa biasa.
    foreach ($candidates as $otherId) {
        if ($otherId === $orderId) continue;
        $otherFile = $base . '/voucher/trans-' . $otherId . '.php';
        if (!file_exists($otherFile)) $otherFile = $base . '/voucher/trans-' . $otherId . '.json';
        $other = file_exists($otherFile) ? readTransactionFile($otherFile) : null;
        if ($other && (($other['ambiguous_held_id'] ?? '') === $heldId)) {
            unset($other['ambiguous_held_id'], $other['ambiguous_held_at']);
            if (substr($otherFile, -4) === '.php') writeTransactionFile($otherFile, $other);
            else @file_put_contents($otherFile, json_encode($other));
        }
    }
    if (!empty($entry['ref_id'])) $trans['payment_ref'] = $entry['ref_id'];
    if (substr($file, -4) === '.php') writeTransactionFile($file, $trans);
    else file_put_contents($file, json_encode($trans));
    mikhpay_held_settlements_write($held);
    if ($lockFp) { flock($lockFp, LOCK_UN); fclose($lockFp); }

    $generated = generateHotspotVoucherForOrder($trans);
    if (substr($file, -4) === '.php') writeTransactionFile($file, $trans);
    else file_put_contents($file, json_encode($trans));
    if (function_exists('writeAppLog')) {
        writeAppLog('QRIS_HELD_RESOLVED', 'Pembayaran ambigu Rp ' . number_format((int)$entry['nominal'], 0, ',', '.')
            . ' diselesaikan admin ke Order ID: ' . $orderId . ' (status: ' . $trans['status'] . ').');
    }
    include_once(__DIR__ . '/telegram_bot.php');
    if ($generated) mikhpay_tg_deliver_voucher($trans);
    else mikhpay_tg_notify_paid_pending($trans);
    return ['status' => 'success', 'order_id' => $orderId,
        'voucher_status' => $trans['status'],
        'username' => $trans['username'] ?? null];
}

/**
 * Memproses verifikasi transaksi QRIS berdasarkan nominal unik.
 *
 * @param int   $nominal Nominal transfer masuk dalam Rupiah (contoh: 10045)
 * @param array $meta    Metadata opsional: ['source' => 'gopay_api'|'webhook_android', 'ref_id' => string, 'paid_time' => int]
 * @return array Hasil pemrosesan status, pesan, dan order_id
 */
function processQrisSettlement($nominal, $meta = []) {
    global $data, $qris_secret_token, $ws_app_id, $ws_app_key, $ws_app_secret, $ws_cluster;

    // Load config jika belum dimuat
    if (!isset($data)) {
        @include_once(__DIR__ . '/config.php');
    }
    if (!function_exists('writeAppLog')) {
        @include_once(__DIR__ . '/env_config.php');
    }

    $nominal = (int)$nominal;
    if ($nominal <= 0) {
        return [
            'status' => 'error',
            'code' => 400,
            'message' => 'Nominal tidak valid.'
        ];
    }

    // Jika ini adalah request pengujian koneksi
    if ($nominal === 12345) {
        return [
            'status' => 'success',
            'code' => 200,
            'message' => 'Koneksi ke Webhook MikhPay Berhasil! (Test OK)'
        ];
    }

    $refId = isset($meta['ref_id']) ? trim((string)$meta['ref_id']) : '';
    $source = isset($meta['source']) && !empty($meta['source']) ? (string)$meta['source'] : 'webhook';
    $paidTime = isset($meta['paid_time']) ? (int)$meta['paid_time'] : 0;

    // Cari transaksi pending dengan nominal tersebut di bawah exclusive lock agar bebas race condition
    $base = mikhpay_qris_base_dir();
    $dir = $base . '/voucher/';
    $lockFile = $base . '/data/settlement.lock';
    $refsFile = $base . '/data/processed_refs.json';
    $lockFp = @fopen($lockFile, 'c+');
    if ($lockFp) {
        flock($lockFp, LOCK_EX);
    }

    // Deduplikasi berdasarkan ref_id / event_id jika dikirim
    $processedRefs = [];
    if (file_exists($refsFile)) {
        $decodedRefs = json_decode(@file_get_contents($refsFile), true);
        if (is_array($decodedRefs)) {
            $processedRefs = $decodedRefs;
        }
    }
    // event_id wajib untuk forwarder baru (aplikasi Android sudah
    // mengirimnya) agar kiriman ulang tidak dobel. Pengirim lama tanpa
    // event_id (mis. MacroDroid) tetap diterima agar tidak putus, tapi
    // dedup-nya hanya dari nominal+timestamp bila timestamp dikirim;
    // tanpa keduanya replay tidak bisa dibedakan dari pembayaran baru.
    $effectiveRef = $refId !== '' ? $refId
        : ($paidTime > 0 ? 'noref:' . $nominal . ':' . $paidTime : '');
    if ($refId === '' && function_exists('writeAppLog')) {
        writeAppLog('QRIS_NO_EVENT_ID', 'Pembayaran Rp ' . number_format($nominal, 0, ',', '.')
            . ' dari ' . $source . ' tanpa event_id; dedup replay terbatas. Perbarui forwarder agar mengirim event_id.');
    }
    if ($effectiveRef !== '' && in_array($effectiveRef, $processedRefs, true)) {
        if ($lockFp) {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
        return [
            'status' => 'already_processed',
            'code' => 200,
            'message' => 'Referensi pembayaran ini sudah pernah diproses.'
        ];
    }

    $found_order_id = null;
    $trans = null;
    $candidates = [];
    $now = time();
    // Satu TTL pesanan untuk semua jalur (alokasi kode unik, settlement,
    // tampilan/riwayat/chat, countdown, cron): MIKHPAY_ORDER_TTL.
    $orderTtl = defined('MIKHPAY_ORDER_TTL') ? MIKHPAY_ORDER_TTL : 900;

    if (is_dir($dir)) {
        $files = array_merge(
            glob($dir . 'trans-*.json'),
            glob($dir . 'trans-*.php')
        );
        foreach ($files as $file) {
            $transData = readTransactionFile($file);
            if (!$transData || !isset($transData['status']) || $transData['status'] !== 'pending') {
                continue;
            }
            if (!isset($transData['price']) || (int)$transData['price'] !== $nominal) {
                continue;
            }
            $createdAt = isset($transData['created_at']) ? (int)$transData['created_at'] : 0;
            // Pesanan pending yang sudah melewati TTL tidak lagi kandidat:
            // kode uniknya boleh dipakai pesanan baru tanpa tabrakan.
            if ($createdAt > 0 && ($now - $createdAt) >= $orderTtl) {
                continue;
            }
            // Jika waktu bayar diketahui (GoPay API / notifikasi HP), pastikan
            // pembayaran terjadi dalam jendela TTL pesanan (toleransi 120
            // detik sebelum pesanan dibuat untuk selisih jam).
            if ($paidTime > 0 && $createdAt > 0
                && ($paidTime < ($createdAt - 120) || ($paidTime - $createdAt) >= $orderTtl)) {
                continue;
            }
            $candidates[] = $transData;
        }
    }

    if (count($candidates) > 1) {
        // Nominal sama cocok ke >1 pesanan pending: JANGAN tebak pemiliknya
        // (dulu dipilih yang paling baru — voucher bisa jatuh ke orang
        // salah). Tahan untuk review admin di Pending Queue.
        $candidateIds = array_map(function ($c) { return (string)$c['order_id']; }, $candidates);
        sort($candidateIds);
        $held = mikhpay_held_settlements_read();
        foreach ($held as $h) {
            $hIds = $h['candidate_order_ids'] ?? [];
            sort($hIds);
            if ((int)($h['nominal'] ?? 0) === $nominal && $hIds === $candidateIds
                && (($h['ref_id'] ?? '') === $refId && $refId !== ''
                    || (int)($h['paid_time'] ?? 0) === $paidTime && $paidTime > 0
                    || $refId === '' && $paidTime === 0 && ($now - (int)($h['received_at'] ?? 0)) < $orderTtl)) {
                if ($lockFp) { flock($lockFp, LOCK_UN); fclose($lockFp); }
                return [
                    'status' => 'ambiguous_held',
                    'code' => 200,
                    'message' => 'Pembayaran ambigu sudah ditahan untuk review admin.',
                    'held_id' => $h['id'] ?? null,
                    'candidate_order_ids' => $candidateIds,
                ];
            }
        }
        $heldId = 'held-' . substr(hash('sha256', $effectiveRef !== '' ? $effectiveRef
            : $nominal . '|' . implode(',', $candidateIds) . '|' . $now . '|' . bin2hex(random_bytes(4))), 0, 16);
        $held[] = [
            'id' => $heldId,
            'nominal' => $nominal,
            'source' => $source,
            'ref_id' => $refId,
            'paid_time' => $paidTime,
            'received_at' => $now,
            'candidate_order_ids' => $candidateIds,
            'status' => 'held',
        ];
        if (count($held) > 200) $held = array_slice($held, -200);
        mikhpay_held_settlements_write($held);
        // Tandai tiap pesanan kandidat agar kanal tanpa push (chat web)
        // bisa menampilkan "pembayaran sedang dicek admin" saat polling /
        // dibuka lagi, bukan pending -> kedaluwarsa -> buat pesanan baru
        // (risiko bayar dua kali). Penanda dibersihkan saat admin
        // menyelesaikan pembayaran tertahan ini.
        foreach ($candidates as $cand) {
            $cand['ambiguous_held_id'] = $heldId;
            $cand['ambiguous_held_at'] = $now;
            $candFile = $dir . 'trans-' . $cand['order_id'] . '.php';
            if (!file_exists($candFile)) $candFile = $dir . 'trans-' . $cand['order_id'] . '.json';
            if (substr($candFile, -4) === '.php') writeTransactionFile($candFile, $cand);
            else @file_put_contents($candFile, json_encode($cand));
        }
        if ($effectiveRef !== '') {
            $processedRefs[] = $effectiveRef;
            if (count($processedRefs) > 500) $processedRefs = array_slice($processedRefs, -500);
            @file_put_contents($refsFile, json_encode($processedRefs));
        }
        if ($lockFp) { flock($lockFp, LOCK_UN); fclose($lockFp); }
        if (function_exists('writeAppLog')) {
            writeAppLog('QRIS_AMBIGUOUS_HELD', 'Pembayaran Rp ' . number_format($nominal, 0, ',', '.')
                . ' cocok ke ' . count($candidateIds) . ' pesanan pending (' . implode(', ', $candidateIds)
                . '); ditahan untuk review admin, voucher belum diterbitkan.');
        }
        // Kabari pelanggan WhatsApp & Telegram yang pesanannya jadi
        // kandidat (sekali per pembayaran tertahan per nomor/chat,
        // anti dobel di dalam fungsinya). Kandidat webchat tidak bisa
        // di-push: penanda ambiguous_held_id di atas yang membuat chat
        // web menampilkan keadaan ini saat polling/dibuka lagi. Admin
        // tetap dikabari lewat Telegram.
        include_once(__DIR__ . '/telegram_bot.php');
        include_once(__DIR__ . '/whatsapp_bot.php');
        if (function_exists('mikhpay_wa_notify_ambiguous_held')) {
            mikhpay_wa_notify_ambiguous_held($candidates, $heldId);
        }
        if (function_exists('mikhpay_tg_notify_ambiguous_held')) {
            mikhpay_tg_notify_ambiguous_held($candidates, $heldId);
        }
        if (function_exists('sendTelegramNotification')) {
            sendTelegramNotification("⚠️ <b>[MikhPay] Pembayaran ambigu ditahan</b>

"
                . '<b>Nominal:</b> Rp ' . number_format($nominal, 0, ',', '.') . "
"
                . '<b>Kandidat pesanan:</b> <code>' . implode('</code>, <code>', $candidateIds) . "</code>
"
                . 'Voucher belum diterbitkan. Pilih pesanan yang benar di menu Pembayaran &gt; Pending Queue.');
        }
        return [
            'status' => 'ambiguous_held',
            'code' => 200,
            'message' => 'Pembayaran cocok ke lebih dari satu pesanan; ditahan untuk review admin.',
            'held_id' => $heldId,
            'candidate_order_ids' => $candidateIds,
        ];
    }

    if (count($candidates) === 1) {
        $trans = $candidates[0];
        $found_order_id = $trans['order_id'];
    }

    if (!$found_order_id) {
        if ($lockFp) {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
        return [
            'status' => 'not_found',
            'code' => 404,
            'message' => 'Transaksi pending aktif dengan nominal ' . $nominal . ' tidak ditemukan.'
        ];
    }

    // Proteksi Idempotency: Segera tandai sebagai 'processing' dan simpan metadata verifikasi
    $trans['status'] = 'processing';
    $trans['paid_at'] = $now;
    $trans['verified_by'] = $source;
    if ($refId !== '') {
        $trans['payment_ref'] = $refId;
    }
    if ($effectiveRef !== '') {
        $processedRefs[] = $effectiveRef;
        if (count($processedRefs) > 500) {
            $processedRefs = array_slice($processedRefs, -500);
        }
        @file_put_contents($refsFile, json_encode($processedRefs));
    }

    // Simpan status 'processing' ke file SEBELUM melepas lock & generate voucher
    $file_ext_lock = file_exists($dir . "trans-" . $found_order_id . ".php") ? ".php" : (file_exists($dir . "trans-" . $found_order_id . ".json") ? ".json" : ".php");
    if ($file_ext_lock === ".php") {
        writeTransactionFile($dir . "trans-" . $found_order_id . ".php", $trans);
    } else {
        file_put_contents($dir . "trans-" . $found_order_id . ".json", json_encode($trans));
    }

    if ($lockFp) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }

    // Hubungkan ke MikroTik untuk buat voucher
    $selected_session = $trans['session'];
    $profile_to_buy = $trans['profile'];

    if (generateHotspotVoucherForOrder($trans)) {
        $username = $trans['username'];
        writeAppLog("TRANSACTION_SUCCESS", "Voucher " . $username . " berhasil digenerate via QRIS untuk Order ID: " . $found_order_id . " | Profil: " . $profile_to_buy . " | Nominal: Rp " . number_format($nominal, 0, ',', '.'));

        $telegramMessage = "✅ <b>[MikhPay] Pembayaran QRIS Berhasil!</b>\n\n"
            . "<b>Order ID:</b> <code>{$found_order_id}</code>\n"
            . "<b>Sesi Router:</b> <code>{$selected_session}</code>\n"
            . "<b>Profil:</b> <code>{$profile_to_buy}</code>\n"
            . "<b>Voucher:</b> <code>{$username}</code>\n"
            . "<b>Nominal:</b> Rp " . number_format($nominal, 0, ',', '.') . "\n"
            . "Voucher telah otomatis diterbitkan.";
        sendTelegramNotification($telegramMessage);
        // Pembeli via bot Telegram: kirim kode voucher ke chat-nya.
        include_once(__DIR__ . '/telegram_bot.php');
        mikhpay_tg_deliver_voucher($trans);
    } else {
        writeAppLog("QRIS_VERIFY_ERROR", "Gagal generate voucher (" . (isset($trans['router_error']) ? $trans['router_error'] : 'unknown') . ") saat verifikasi QRIS nominal: " . $nominal);
        include_once(__DIR__ . '/telegram_bot.php');
        mikhpay_tg_notify_paid_pending($trans);
    }

    // Simpan kembali data transaksi
    $file_ext = file_exists($dir . "trans-" . $found_order_id . ".php") ? ".php" : (file_exists($dir . "trans-" . $found_order_id . ".json") ? ".json" : ".php");
    if ($file_ext === ".php") {
        writeTransactionFile($dir . "trans-" . $found_order_id . ".php", $trans);
    } else {
        file_put_contents($dir . "trans-" . $found_order_id . ".json", json_encode($trans));
    }

    // Jika integrasi WebSocket diaktifkan, push notifikasi langsung ke browser pelanggan & admin
    if (!empty($ws_app_key)) {
        $total_revenue = 0;
        $success_count = 0;
        $pending_count = 0;
        if (is_dir($dir)) {
            $all_files = array_merge(glob($dir . 'trans-*.json'), glob($dir . 'trans-*.php'));
            foreach ($all_files as $file) {
                $tData = readTransactionFile($file);
                if ($tData) {
                    $st = isset($tData['status']) ? $tData['status'] : 'pending';
                    $pr = isset($tData['price']) ? (float)$tData['price'] : 0.0;
                    if ($st === 'settlement' || $st === 'capture') {
                        $total_revenue += $pr;
                        $success_count++;
                    } elseif ($st === 'paid_pending_generate') {
                        $pending_count++;
                    }
                }
            }
        }

        // 1. Kirim ke channel pelanggan (order individual)
        triggerWebSocketPaidEvent(
            $ws_app_id, 
            $ws_app_key, 
            $ws_app_secret, 
            $ws_cluster, 
            'order-' . $found_order_id, 
            'paid', 
            [
                'status' => 'success',
                'order_id' => $found_order_id
            ]
        );

        // 2. Kirim ke channel admin (global events)
        triggerWebSocketPaidEvent(
            $ws_app_id, 
            $ws_app_key, 
            $ws_app_secret, 
            $ws_cluster, 
            'admin-events', 
            'new-payment', 
            [
                'order_id' => $found_order_id,
                'profile' => $trans['profile'],
                'price' => $trans['price'],
                'total_revenue' => $total_revenue,
                'success_count' => $success_count,
                'pending_count' => $pending_count
            ]
        );
    }

    return [
        'status' => 'success',
        'code' => 200,
        'message' => 'Pembayaran berhasil dikonfirmasi.',
        'order_id' => $found_order_id,
        'voucher_status' => $trans['status'],
        'username' => isset($trans['username']) ? $trans['username'] : null,
        'password' => isset($trans['password']) ? $trans['password'] : null,
        'router_error' => isset($trans['router_error']) ? $trans['router_error'] : null
    ];
}
