<?php
/**
 * Uji lokal bot WhatsApp (tanpa nomor/jaringan asli).
 * Jalankan: php tests/test-whatsapp-bot.php
 */
error_reporting(E_ALL);
ini_set('display_errors', 1);

$base = sys_get_temp_dir() . '/mikhpay-wa-test-' . getmypid();
mkdir($base . '/voucher', 0755, true);
mkdir($base . '/data', 0755, true);
$GLOBALS['mikhpay_tg_base_dir'] = $base;
$GLOBALS['mikhpay_tg_settings_override'] = [];
$GLOBALS['mikhpay_wa_test'] = true;

require_once dirname(__DIR__) . '/include/env_config.php';
require_once dirname(__DIR__) . '/include/telegram_bot.php';
require_once dirname(__DIR__) . '/include/whatsapp_bot.php';

$GLOBALS['mikhpay_tg_profiles_override'] = [
    ['name' => '2-Jam', 'price' => 2000, 'validity' => '2h'],
    ['name' => '1-Hari', 'price' => 5000, 'validity' => '1d'],
];
$ordersCreated = 0;
$GLOBALS['mikhpay_tg_create_order_override'] =
    function ($chatId, $userId, $profileName, $webSessionId = '', $channel = 'telegram')
        use (&$ordersCreated, $base) {
        $existing = mikhpay_wa_pending_order($chatId);
        if ($existing) return [$existing, ''];
        $ordersCreated++;
        $trans = [
            'status' => 'pending', 'order_id' => 'MK-WA-TEST-' . $ordersCreated,
            'session' => 'sesi', 'profile' => $profileName, 'price' => 5045,
            'base_price' => 5000, 'validity' => '1d', 'created_at' => time(),
            'session_id' => 'whatsapp:' . $chatId, 'channel' => $channel,
            'whatsapp_number' => (string)$chatId,
            'qris_string' => '00020101021226670018ID.CO.QRIS.WWW011893600915315590123402091234567890303UMI51440014ID.CO.QRIS.WWW0215ID20231234567890303UMI52045414530336054075045.005802ID5910CONTOH TOKO6007JAKARTA61051011062070703A016304ABCD',
        ];
        writeTransactionFile($base . '/voucher/trans-' . $trans['order_id'] . '.php', $trans);
        return [$trans, ''];
    };

$fail = 0;
function check($label, $cond) {
    global $fail;
    echo ($cond ? "OK   " : "GAGAL") . " $label\n";
    if (!$cond) $fail++;
}

// Default mati: belum aktif, belum ack, belum token.
check('default nonaktif', mikhpay_wa_enabled() === false);
mikhpay_wa_setting_set('whatsapp_bot_enabled', '1');
check('aktif tanpa ack peringatan tetap mati', mikhpay_wa_enabled() === false);
mikhpay_wa_setting_set('whatsapp_bot_risk_ack', '1');
check('aktif+ack tanpa token tetap mati', mikhpay_wa_enabled() === false);
$token = mikhpay_wa_generate_token();
check('token dibuat', strlen($token) === 64);
check('token valid', mikhpay_wa_token_valid($token));
check('token salah ditolak', !mikhpay_wa_token_valid(str_repeat('0', 64)));
check('hash saja yang disimpan',
    mikhpay_wa_setting('whatsapp_bridge_token_hash') === hash('sha256', $token));
check('aktif+ack+token = hidup', mikhpay_wa_enabled() === true);

// Normalisasi nomor.
check('nomor valid', mikhpay_wa_normalize_number('+62 812-3456-7890') === '6281234567890');
check('nomor pendek ditolak', mikhpay_wa_normalize_number('0812') === '');

// Menu paket.
$reply = mikhpay_wa_handle_message('6281234567890', 'menu');
check('menu: daftar paket', strpos($reply['text'], '1-Hari') !== false
    && strpos($reply['text'], 'Rp 5.000') !== false);

// Pilih paket nomor 2 -> pesanan + QRIS.
$reply = mikhpay_wa_handle_message('6281234567890', '2');
check('pilih paket: pesanan dibuat', $ordersCreated === 1);
check('pilih paket: nominal unik', strpos($reply['text'], 'Rp 5.045') !== false);
check('pilih paket: gambar QRIS', !empty($reply['image_base64']));

// Pesanan kedua saat pending aktif: diingatkan, tidak buat baru.
$reply = mikhpay_wa_handle_message('6281234567890', '1');
check('pending aktif: tidak buat pesanan baru', $ordersCreated === 1);
check('pending aktif: diingatkan', strpos($reply['text'], 'masih aktif') !== false);

// Nomor lain tidak bisa melihat/membatalkan pesanan nomor ini.
$reply = mikhpay_wa_handle_message('6289999999999', 'status');
check('nomor lain: status kosong', strpos($reply['text'], 'Belum ada pesanan') !== false);
$reply = mikhpay_wa_handle_message('6289999999999', 'batal');
check('nomor lain: batal tidak menyentuh pesanan orang',
    mikhpay_wa_pending_order('6281234567890') !== null);

// Settlement -> voucher masuk antrean outbox sekali saja.
$trans = mikhpay_wa_pending_order('6281234567890');
$trans['status'] = 'settlement';
$trans['username'] = 'abcd1234';
$trans['password'] = 'abcd1234';
check('deliver voucher', mikhpay_tg_deliver_voucher($trans) === true);
$outbox = mikhpay_wa_outbox_list();
check('outbox berisi kode voucher', count($outbox) === 1
    && strpos($outbox[0]['text'], 'abcd1234') !== false
    && $outbox[0]['number'] === '6281234567890');
mikhpay_tg_deliver_voucher($trans);
check('deliver idempoten', count(mikhpay_wa_outbox_list()) === 1);
check('ack menghapus antrean', mikhpay_wa_outbox_ack([$outbox[0]['id']]) === 1
    && count(mikhpay_wa_outbox_list()) === 0);

// Batal pesanan pending.
mikhpay_wa_handle_message('6281234567890', '1');
$reply = mikhpay_wa_handle_message('6281234567890', 'batal');
check('batal pesanan', strpos($reply['text'], 'dibatalkan') !== false
    && mikhpay_wa_pending_order('6281234567890') === null);

// Pairing pakai nomor HP (kode 8 digit).
check('pairing: 08 -> 62', mikhpay_wa_normalize_pairing_number('0812-3456-7890') === '6281234567890');
check('pairing: +62 tetap', mikhpay_wa_normalize_pairing_number('+62 812 3456 7890') === '6281234567890');
check('pairing: nomor pendek ditolak', mikhpay_wa_normalize_pairing_number('0812') === '');
list($pairOk, $pairMsg) = mikhpay_wa_pairing_request('081234567890');
check('pairing: permintaan diterima', $pairOk === true);
$pairReq = mikhpay_wa_pairing_take_pending();
check('pairing: jembatan mengambil permintaan', $pairReq !== null
    && $pairReq['number'] === '6281234567890');
check('pairing: permintaan hanya diambil sekali', mikhpay_wa_pairing_take_pending() === null);
check('pairing: id salah ditolak', mikhpay_wa_pairing_report('salah', 'ABCD1234', '') === false);
check('pairing: kode dilaporkan', mikhpay_wa_pairing_report($pairReq['id'], 'abcd-1234', '') === true);
$pairStatus = mikhpay_wa_pairing_status();
check('pairing: kode tampil untuk admin', $pairStatus['code'] === 'ABCD1234'
    && strpos($pairStatus['number_masked'], '7890') === false);
list($pairOk2, $pairMsg2) = mikhpay_wa_pairing_request('081234567890');
check('pairing: minta ulang terlalu cepat ditolak', $pairOk2 === false);
mikhpay_wa_pairing_clear();
check('pairing: dibersihkan', mikhpay_wa_pairing_status()['code'] === '');

// Status jembatan tersimpan tanpa rahasia.
mikhpay_wa_status_save(['state' => 'qr', 'qr' => 'qr-data-uji', 'number' => '']);
$status = mikhpay_wa_status();
check('status QR tersimpan', $status['state'] === 'qr' && $status['qr'] === 'qr-data-uji');

// Tautan portal hanya tampil bila bot aktif + jembatan terhubung.
check('portal: belum terhubung = tanpa tautan', mikhpay_wa_portal_bot_url() === '');
mikhpay_wa_status_save(['state' => 'connected', 'number' => '6281234567890', 'qr' => '']);
check('portal: terhubung = tautan wa.me menu',
    mikhpay_wa_portal_bot_url() === 'https://wa.me/6281234567890?text=menu');
mikhpay_wa_setting_set('whatsapp_bot_enabled', '0');
check('portal: dinonaktifkan = tanpa tautan', mikhpay_wa_portal_bot_url() === '');

echo $fail === 0 ? "\nSemua uji lulus.\n" : "\n$fail uji GAGAL.\n";
exit($fail === 0 ? 0 : 1);
