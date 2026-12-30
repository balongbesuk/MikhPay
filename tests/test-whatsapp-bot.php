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
check('pending aktif: diingatkan bertombol Cek Status/Batal',
    strpos($reply['text'], 'masih aktif') !== false
    && array_column($reply['buttons'] ?? [], 'id') === ['status', 'batal']
    && array_column($reply['buttons'] ?? [], 'text') === ['Cek Status', 'Batal']);

// Nomor lain tidak bisa melihat/membatalkan pesanan nomor ini.
$reply = mikhpay_wa_handle_message('6281111111111', 'status');
check('nomor lain: status kosong', strpos($reply['text'], 'Belum ada pesanan') !== false);
$reply = mikhpay_wa_handle_message('6281111111111', 'batal');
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

// Menu cepat: voucher saya / hubungi admin / bantuan.
mikhpay_wa_setting_set('whatsapp_bot_enabled', '1');
$GLOBALS['mikhpay_tg_active_users_override'] = function ($orders) { return []; };
// Tulis keadaan lunas pesanan pertama ke berkas (deliver tadi hanya
// mengubah array di memori, seperti settlement asli yang menulis berkas).
writeTransactionFile($base . '/voucher/trans-MK-WA-TEST-1.php', [
    'status' => 'settlement', 'order_id' => 'MK-WA-TEST-1', 'session' => 'sesi',
    'profile' => '1-Hari', 'price' => 5045, 'validity' => '1d',
    'created_at' => time() - 3600, 'paid_at' => time() - 3600,
    'channel' => 'whatsapp', 'whatsapp_number' => '6281234567890',
    'username' => 'abcd1234', 'password' => 'abcd1234',
]);
$reply = mikhpay_wa_handle_message('6281234567890', 'menu');
check('menu: perintah cepat tampil', strpos($reply['text'], 'voucher saya') !== false
    && strpos($reply['text'], 'hubungi admin') !== false);
$reply = mikhpay_wa_handle_message('6281234567890', '🎫 Voucher Saya');
check('voucher saya: voucher sendiri tampil', strpos($reply['text'], 'abcd1234') !== false);
$reply = mikhpay_wa_handle_message('6281111111111', 'voucher saya');
check('voucher saya: nomor lain kosong', strpos($reply['text'], 'abcd1234') === false
    && strpos($reply['text'], 'Belum ada voucher') !== false);
$reply = mikhpay_wa_handle_message('6281234567890', 'hubungi admin');
check('hubungi admin: belum diatur jujur', strpos($reply['text'], 'belum diatur') !== false);
mikhpay_wa_setting_set('portal_support_wa', '6287777777777');
$reply = mikhpay_wa_handle_message('6281234567890', 'hubungi admin');
check('hubungi admin: tombol URL Chat Admin + tautan fallback di teks',
    strpos($reply['text'], 'https://wa.me/6287777777777') !== false
    && ($reply['buttons'][0]['text'] ?? '') === 'Chat Admin'
    && ($reply['buttons'][0]['url'] ?? '') === 'https://wa.me/6287777777777'
    && count($reply['buttons']) === 1);
$reply = mikhpay_wa_handle_message('6281234567890', 'bantuan');
check('bantuan: daftar perintah', strpos($reply['text'], 'voucher saya') !== false
    && strpos($reply['text'], '*kirim ulang*') !== false
    && strpos($reply['text'], 'STOP') !== false);

// Opt-in pengingat: YA hanya sesudah membeli via WA, STOP berhenti.
$reply = mikhpay_wa_handle_message('6281111111111', 'YA');
check('opt-in: belum membeli ditolak', mikhpay_wa_reminder_optin_state('6289999999999') === ''
    && strpos($reply['text'], 'sudah membeli') !== false);
$reply = mikhpay_wa_handle_message('6281234567890', 'YA');
check('opt-in: pembeli bisa YA, balasan bertombol STOP/Menu', mikhpay_wa_reminder_optin_state('6281234567890') === 'in'
    && strpos($reply['text'], 'Pengingat aktif') !== false
    && array_column($reply['buttons'] ?? [], 'id') === ['STOP', 'menu']
    && array_column($reply['buttons'] ?? [], 'text') === ['STOP', 'Menu']);

// Pengingat masa habis: hanya opt-in, sekali per voucher.
$now = time();
foreach ([['MK-WA-REM-1', '6281234567890', 'remind123'], ['MK-WA-REM-2', '6289999999999', 'noremind1']] as $r) {
    writeTransactionFile($base . '/voucher/trans-' . $r[0] . '.php', [
        'status' => 'settlement', 'order_id' => $r[0], 'session' => 'sesi',
        'profile' => '1-Hari', 'price' => 5045, 'validity' => '1d',
        'created_at' => $now - 23 * 3600, 'paid_at' => $now - 23 * 3600,
        'channel' => 'whatsapp', 'whatsapp_number' => $r[1],
        'username' => $r[2], 'password' => $r[2],
    ]);
}
$GLOBALS['mikhpay_tg_voucher_expiry_override'] = function ($trans) use ($now) {
    return $now + 3600;
};
$sent = mikhpay_wa_send_expiry_reminders($now);
$outbox = mikhpay_wa_outbox_list();
check('pengingat: hanya opt-in terkirim', $sent === 1 && count($outbox) === 1
    && $outbox[0]['number'] === '6281234567890'
    && strpos($outbox[0]['text'], 'mau habis') !== false);
check('pengingat habis: tombol Menu + STOP',
    array_column($outbox[0]['buttons'] ?? [], 'id') === ['menu', 'STOP']
    && array_column($outbox[0]['buttons'] ?? [], 'text') === ['Menu', 'STOP']);
check('pengingat: sekali per voucher', mikhpay_wa_send_expiry_reminders($now) === 0);
$reply = mikhpay_wa_handle_message('6281234567890', 'STOP');
check('opt-out: STOP berhenti, balasan bertombol Ingatkan Lagi/Menu', mikhpay_wa_reminder_optin_state('6281234567890') === 'out'
    && strpos($reply['text'], 'dimatikan') !== false
    && array_column($reply['buttons'] ?? [], 'id') === ['YA', 'menu']
    && array_column($reply['buttons'] ?? [], 'text') === ['Ingatkan Lagi', 'Menu']);
unset($GLOBALS['mikhpay_tg_voucher_expiry_override']);

// Notifikasi admin: hanya transisi connected -> putus, ada cooldown.
$adminMsgs = [];
$GLOBALS['mikhpay_wa_admin_notify_override'] = function ($msg) use (&$adminMsgs) {
    $adminMsgs[] = $msg;
    return true;
};
check('notif admin: qr->offline diam',
    mikhpay_wa_notify_admin_disconnected('qr', 'offline') === false && count($adminMsgs) === 0);
mikhpay_wa_status_save(['state' => 'offline', 'number' => '', 'qr' => '']);
check('notif admin: putus biasa ditahan 30 detik',
    mikhpay_wa_notify_admin_disconnected('connected', 'offline', '', 428) === false
    && count($adminMsgs) === 0
    && mikhpay_wa_check_pending_disconnect(time() + 10) === false
    && count($adminMsgs) === 0);
check('notif admin: masih putus sesudah 30 detik terkirim',
    mikhpay_wa_check_pending_disconnect(time() + 31) === true
    && count($adminMsgs) === 1
    && strpos($adminMsgs[0], 'tidak bisa pesan voucher lewat WhatsApp') !== false);
check('notif admin: cooldown anti-spam',
    mikhpay_wa_notify_admin_disconnected('connected', 'offline', 'logged_out') === false
    && count($adminMsgs) === 1);
@unlink($base . '/data/whatsapp_admin_notify.json');
check('notif admin: loggedOut disebut mungkin banned',
    mikhpay_wa_notify_admin_disconnected('connected', 'offline', 'logged_out') === true
    && strpos($adminMsgs[1], 'dibanned') !== false);
check('notif admin: pulih sesudah putus terkirim',
    mikhpay_wa_notify_admin_reconnected('offline', 'connected') === true
    && count($adminMsgs) === 3
    && strpos($adminMsgs[2], 'terkoneksi lagi') !== false);
check('notif admin: pulih kedua diam (tidak ada pending)',
    mikhpay_wa_notify_admin_reconnected('offline', 'connected') === false
    && count($adminMsgs) === 3);
check('notif admin: pairing pertama diam',
    mikhpay_wa_notify_admin_reconnected('qr', 'connected') === false
    && count($adminMsgs) === 3);
check('notif admin: pulih sebelum 30 detik diam total',
    mikhpay_wa_notify_admin_disconnected('connected', 'offline') === false
    && mikhpay_wa_notify_admin_reconnected('offline', 'connected') === false
    && count($adminMsgs) === 3);
unset($GLOBALS['mikhpay_wa_admin_notify_override']);

// Variasi kalimat: menu berturut-turut ke nomor sama tidak identik,
// pilihan terakhir tersimpan per nomor (hash, bukan nomor mentah).
$menuA = mikhpay_wa_handle_message('6285555555555', 'menu')['text'];
$menuB = mikhpay_wa_handle_message('6285555555555', 'menu')['text'];
check('variasi: menu berturut-turut tidak identik', $menuA !== $menuB
    && strpos($menuB, '1-Hari') !== false && strpos($menuB, 'Rp 5.000') !== false);
$variantRaw = (string)@file_get_contents($base . '/data/whatsapp_variants.json');
check('variasi: tersimpan per nomor ter-hash',
    strpos($variantRaw, hash('sha256', '6285555555555')) !== false
    && strpos($variantRaw, '6285555555555') === false);
$pickA = mikhpay_wa_variant('6285555555555', 'uji_slot', ['satu', 'dua', 'tiga']);
$pickB = mikhpay_wa_variant('6285555555555', 'uji_slot', ['satu', 'dua', 'tiga']);
check('variasi: slot sama tidak berulang berturut-turut', $pickA !== $pickB);
$payA = mikhpay_wa_payment_reply(['whatsapp_number' => '6285555555555',
    'profile' => '1-Hari', 'price' => 5045, 'order_id' => 'MK-UJI-1'])['text'];
$payB = mikhpay_wa_payment_reply(['whatsapp_number' => '6285555555555',
    'profile' => '1-Hari', 'price' => 5045, 'order_id' => 'MK-UJI-1'])['text'];
check('variasi: caption pembayaran berubah, nominal/order tetap',
    $payA !== $payB && strpos($payB, 'Rp 5.045') !== false
    && strpos($payB, 'MK-UJI-1') !== false && strpos($payB, '15 menit') !== false);


// Fitur kaya Baileys v7: tombol menu, reaksi, terjadwal.
$menuReply = mikhpay_wa_handle_message('6284444444444', 'menu');
check('tombol: menu berisi quick-reply per paket + slot kosong Voucher Saya/Bantuan',
    isset($menuReply['buttons']) && count($menuReply['buttons']) === 4
    && $menuReply['buttons'][1]['id'] === 'paket:1-Hari'
    && $menuReply['buttons'][2]['id'] === 'voucher saya'
    && $menuReply['buttons'][3]['id'] === 'bantuan'
    && strpos($menuReply['text'], '1. *2-Jam*') !== false);
$manyProfiles = [];
for ($i = 1; $i <= 12; $i++) {
    $manyProfiles[] = ['name' => 'Paket-' . $i, 'price' => 1000 * $i, 'validity' => '1d'];
}
$listReply = mikhpay_wa_packages_reply($manyProfiles, '6284444444444');
check('list: paket >10 memakai list maks 10 baris, teks tetap lengkap',
    isset($listReply['list']) && count($listReply['list']['rows']) === 10
    && strpos($listReply['text'], '12. *Paket-12*') !== false);
$reply = mikhpay_wa_handle_message('6284444444444', 'paket:1-Hari',
    ['id' => 'MSGKEY1', 'remoteJid' => '6284444444444@s.whatsapp.net']);
check('tombol: klik paket membuat pesanan seperti ketik nomor',
    strpos($reply['text'], 'Rp 5.045') !== false);
check('pesanan: tanpa kartu salin nominal, tombol Cek Status/Batal',
    !isset($reply['copy_code']) && !isset($reply['copy_expires_at'])
    && ($reply['buttons'][0]['id'] ?? '') === 'status'
    && ($reply['buttons'][0]['text'] ?? '') === 'Cek Status'
    && ($reply['buttons'][1]['id'] ?? '') === 'batal'
    && ($reply['buttons'][1]['text'] ?? '') === 'Batal'
    && !empty($reply['buttons_body']));
check('pesanan: tanpa kartu promotion, batas bayar tertulis di body',
    !isset($reply['offer_expires_at']) && !isset($reply['offer_title'])
    && strpos($reply['buttons_body'], 'Batas bayar sampai pukul') !== false
    && strpos($reply['text'], '15 menit') !== false);
$replyStatus = mikhpay_wa_handle_message('6284444444444', 'status');
check('tombol: klik Cek Status (id status) menampilkan pesanan aktif',
    strpos($replyStatus['text'], 'Rp 5.045') !== false
    && ($replyStatus['buttons'][1]['id'] ?? '') === 'batal');
$pendingRich = mikhpay_wa_pending_order('6284444444444');
check('reaksi: kunci pesan pemesan tersimpan di transaksi',
    ($pendingRich['whatsapp_msg_key']['id'] ?? '') === 'MSGKEY1');
$pendingRich['status'] = 'settlement';
$pendingRich['username'] = 'rich1234';
$pendingRich['password'] = 'rich1234';
mikhpay_wa_deliver_voucher($pendingRich);
$richOut = null;
foreach (mikhpay_wa_outbox_list() as $item) {
    if ($item['number'] === '6284444444444') $richOut = $item;
}
check('voucher: antrean teks biasa tanpa kartu salin, bertombol Ingatkan Saya/Menu, react_key tetap',
    $richOut !== null && !isset($richOut['copy_code'])
    && !isset($richOut['copy_title'])
    && strpos($richOut['text'], 'rich1234') !== false
    && array_column($richOut['buttons'] ?? [], 'id') === ['YA', 'menu']
    && array_column($richOut['buttons'] ?? [], 'text') === ['Ingatkan Saya', 'Menu']
    && ($richOut['react_key']['id'] ?? '') === 'MSGKEY1');
if ($richOut) mikhpay_wa_outbox_ack([$richOut['id']]);
writeTransactionFile($base . '/voucher/trans-' . $pendingRich['order_id'] . '.php', $pendingRich);
$resendReply = mikhpay_wa_handle_message('6284444444444', 'status');
$resendOut = null;
foreach (mikhpay_wa_outbox_list() as $item) {
    if ($item['number'] === '6284444444444') $resendOut = $item;
}
check('status: kirim ulang kode teks biasa bertombol Kirim Ulang/Menu, tanpa kartu salin',
    array_column($resendReply['buttons'] ?? [], 'id') === ['kirim ulang', 'menu']
    && $resendOut !== null && !isset($resendOut['copy_code'])
    && strpos($resendOut['text'], 'rich1234') !== false
    && array_column($resendOut['buttons'] ?? [], 'id') === ['YA', 'menu']);
if ($resendOut) mikhpay_wa_outbox_ack([$resendOut['id']]);
// Kirim ulang lagi seketika: jeda minimum 60 detik per nomor,
// tidak ada antrean baru, teks menyebut sisa tunggunya.
$tooFast = mikhpay_wa_handle_message('6284444444444', 'kirim ulang');
$tooFastOut = array_filter(mikhpay_wa_outbox_list(),
    function ($item) { return $item['number'] === '6284444444444'; });
check('kirim ulang: terlalu cepat ditahan jeda minimum, tanpa antrean baru',
    count($tooFastOut) === 0
    && (strpos($tooFast['text'], 'detik') !== false)
    && array_column($tooFast['buttons'] ?? [], 'id') === ['kirim ulang', 'menu']);
// Lewat jeda minimum, perintah *kirim ulang* mengirim kode lagi.
$resendState = json_decode((string)@file_get_contents(
    $base . '/data/whatsapp_resend.json'), true);
$resendState[hash('sha256', '6284444444444')] = time() - 61;
file_put_contents($base . '/data/whatsapp_resend.json', json_encode($resendState));
$againReply = mikhpay_wa_handle_message('6284444444444', 'kirim ulang');
$againOut = null;
foreach (mikhpay_wa_outbox_list() as $item) {
    if ($item['number'] === '6284444444444') $againOut = $item;
}
check('kirim ulang: sesudah jeda, kode voucher lunas terakhir terkirim lagi',
    array_column($againReply['buttons'] ?? [], 'id') === ['kirim ulang', 'menu']
    && $againOut !== null && strpos($againOut['text'], 'rich1234') !== false
    && array_column($againOut['buttons'] ?? [], 'id') === ['YA', 'menu']);
if ($againOut) mikhpay_wa_outbox_ack([$againOut['id']]);
$noPaid = mikhpay_wa_handle_message('6281111111111', 'kirim ulang');
check('kirim ulang: belum pernah lunas dibalas sopan bertombol Menu',
    (strpos($noPaid['text'], 'Belum ada') !== false
        || strpos($noPaid['text'], 'belum pernah membeli') !== false)
    && ($noPaid['buttons'][0]['id'] ?? '') === 'menu'
    && count($noPaid['buttons']) === 1);
// Pulihkan pesanan uji ke pending untuk uji batal/status berikutnya.
$pendingRich['status'] = 'pending';
unset($pendingRich['username'], $pendingRich['password']);
writeTransactionFile($base . '/voucher/trans-' . $pendingRich['order_id'] . '.php', $pendingRich);

// Pengingat terjadwal: cron menentukan, kirim dijadwalkan ke WhatsApp.
mikhpay_wa_reminder_optin_set('6284444444444', 'in');
$now2 = time();
writeTransactionFile($base . '/voucher/trans-MK-WA-SCHED-1.php', [
    'status' => 'settlement', 'order_id' => 'MK-WA-SCHED-1', 'session' => 'sesi',
    'profile' => '1-Hari', 'price' => 5045, 'validity' => '1d',
    'created_at' => $now2 - 21 * 3600, 'paid_at' => $now2 - 21 * 3600,
    'channel' => 'whatsapp', 'whatsapp_number' => '6284444444444',
    'username' => 'sched123', 'password' => 'sched123',
]);
$GLOBALS['mikhpay_tg_voucher_expiry_override'] = function ($trans) use ($now2) {
    return $now2 + 2 * 3600;
};
$sentSched = mikhpay_wa_send_expiry_reminders($now2);
$schedItem = null;
foreach (mikhpay_wa_outbox_list() as $item) {
    if (($item['order_id'] ?? '') === 'MK-WA-SCHED-1') $schedItem = $item;
}
check('terjadwal: pengingat diantrekan dengan scheduled_at sebelum habis',
    $sentSched >= 1 && $schedItem !== null
    && array_column($schedItem['buttons'] ?? [], 'id') === ['menu', 'STOP']
    && ($schedItem['scheduled_at'] ?? 0) > $now2
    && ($schedItem['scheduled_at'] ?? 0) < $now2 + 2 * 3600
    && strpos($schedItem['text'], 'mau habis') !== false);
// Ack kunci terjadwal tersimpan; STOP mengantrekan unschedule.
mikhpay_wa_outbox_ack([$schedItem['id']], [[
    'id' => $schedItem['id'], 'order_id' => 'MK-WA-SCHED-1',
    'key' => ['id' => 'SCHEDKEY1', 'remoteJid' => '6284444444444@s.whatsapp.net'],
]]);
$reply = mikhpay_wa_handle_message('6284444444444', 'STOP');
$unsched = null;
foreach (mikhpay_wa_outbox_list() as $item) {
    if (($item['type'] ?? '') === 'unschedule') $unsched = $item;
}
check('terjadwal: STOP mengantrekan unschedule dengan kunci tersimpan',
    $unsched !== null && ($unsched['msg_key']['id'] ?? '') === 'SCHEDKEY1');
unset($GLOBALS['mikhpay_tg_voucher_expiry_override']);

// Tombol cepat Menu pada balasan yang menyuruh ketik menu.
$menuBtn = function ($reply) {
    return ($reply['buttons'][0]['id'] ?? '') === 'menu'
        && ($reply['buttons'][0]['text'] ?? '') === 'Menu'
        && count($reply['buttons']) === 1;
};
check('tombol Menu: status tanpa pesanan',
    $menuBtn(mikhpay_wa_handle_message('6281111111111', 'status')));
check('tombol Menu: batal tanpa pesanan aktif',
    $menuBtn(mikhpay_wa_handle_message('6281111111111', 'batal')));
check('tombol Menu: voucher saya kosong',
    $menuBtn(mikhpay_wa_handle_message('6281111111111', 'voucher saya')));
$reply = mikhpay_wa_handle_message('6281111111111', 'bantuan');
check('bantuan: tombol Menu/Voucher Saya/Cek Status tanpa Bantuan',
    array_column($reply['buttons'] ?? [], 'id') === ['menu', 'voucher saya', 'status']
    && array_column($reply['buttons'] ?? [], 'text') === ['Menu', 'Voucher Saya', 'Cek Status']
    && strpos($reply['text'], '*kirim ulang*') !== false
    && strpos($reply['text'], '*YA*') !== false
    && strpos($reply['text'], '*STOP*') !== false);
$reply = mikhpay_wa_handle_message('6281111111111', 'hubungi admin');
check('hubungi admin: nomor admin beda dari bot = tombol URL Chat Admin saja',
    ($reply['buttons'][0]['url'] ?? '') === 'https://wa.me/6287777777777'
    && count($reply['buttons']) === 1);
check('tombol Menu: YA sebelum membeli',
    $menuBtn(mikhpay_wa_handle_message('6281111111111', 'YA')));
check('tombol Menu: STOP belum pernah membeli hanya Menu',
    $menuBtn(mikhpay_wa_handle_message('6281111111111', 'STOP')));
$reply = mikhpay_wa_handle_message('6289999999999', 'menu');
check('tombol Menu: klik id menu membuka daftar paket bertombol paket',
    strpos($reply['text'], '1-Hari') !== false
    && ($reply['buttons'][0]['id'] ?? '') === 'paket:2-Jam');
$reply = mikhpay_wa_handle_message('6284444444444', 'batal');
check('tombol Menu: pesanan dibatalkan bertombol Menu, teks ketuk/ketik',
    $menuBtn($reply) && strpos($reply['text'], 'dibatalkan') !== false
    && strpos($reply['text'], 'Ketuk *Menu* atau ketik *menu*') !== false);
$reply = mikhpay_wa_handle_message('6284444444444', 'status');
check('tombol Menu: status tidak aktif bertombol Menu',
    $menuBtn($reply)
    && (strpos($reply['text'], 'tidak aktif') !== false
        || strpos($reply['text'], 'kedaluwarsa') !== false
        || strpos($reply['text'], 'Tidak ada pesanan aktif') !== false));

// Chat acak: daftar perintah + tombol cepat, bukan daftar paket.
$reply = mikhpay_wa_handle_message('6287777777777', 'halo kak mau tanya');
check('chat acak: daftar perintah lengkap, bukan paket',
    strpos($reply['text'], '*menu*') !== false
    && strpos($reply['text'], '*voucher saya*') !== false
    && strpos($reply['text'], '*status*') !== false
    && strpos($reply['text'], '*kirim ulang*') !== false
    && strpos($reply['text'], '*batal*') !== false
    && strpos($reply['text'], '*hubungi admin*') !== false
    && strpos($reply['text'], '*bantuan*') !== false
    && strpos($reply['text'], '*YA*') !== false
    && strpos($reply['text'], '*STOP*') !== false
    && strpos($reply['text'], '1-Hari') === false);
check('chat acak: tombol Menu/Voucher Saya/Cek Status/Bantuan',
    array_column($reply['buttons'] ?? [], 'id')
        === ['menu', 'voucher saya', 'status', 'bantuan']
    && array_column($reply['buttons'] ?? [], 'text')
        === ['Menu', 'Voucher Saya', 'Cek Status', 'Bantuan']);
$reply = mikhpay_wa_handle_message('6287777777777', 'menu');
check('chat acak: klik Menu tetap membuka daftar paket',
    strpos($reply['text'], '1-Hari') !== false);

// --- Audit tombol 1-10 (v3.2.136) ---
$btnIds = function ($reply) {
    return array_column($reply['buttons'] ?? [], 'id');
};
$writeWaOrder = function ($id, $number, $status, $age = 60) use ($base) {
    writeTransactionFile($base . '/voucher/trans-' . $id . '.php', [
        'status' => $status, 'order_id' => $id, 'session' => 'sesi',
        'profile' => '1-Hari', 'price' => 5045, 'validity' => '1d',
        'created_at' => time() - $age, 'paid_at' => time() - $age,
        'channel' => 'whatsapp', 'whatsapp_number' => $number,
        'username' => $status === 'settlement' ? 'kode' . $id : '',
        'password' => $status === 'settlement' ? 'kode' . $id : '',
    ]);
};
// 1. Status processing/paid_pending_generate bukan "tidak aktif".
$writeWaOrder('MK-PROC-1', '6282222222222', 'processing');
$reply = mikhpay_wa_handle_message('6282222222222', 'status');
check('audit1: status processing = pembayaran diterima, voucher dibuat',
    (strpos($reply['text'], 'sudah diterima') !== false
        || strpos($reply['text'], 'Sudah lunas') !== false
        || strpos($reply['text'], 'terverifikasi') !== false)
    && (strpos($reply['text'], 'sedang dibuat') !== false
        || strpos($reply['text'], 'lagi disiapkan') !== false)
    && strpos($reply['text'], 'tidak aktif') === false
    && $btnIds($reply) === ['status', 'hubungi admin']);
$writeWaOrder('MK-PROC-2', '6282222222223', 'paid_pending_generate');
$reply = mikhpay_wa_handle_message('6282222222223', 'status');
check('audit1: status paid_pending_generate sama benarnya',
    (strpos($reply['text'], 'sedang dibuat') !== false
        || strpos($reply['text'], 'lagi disiapkan') !== false)
    && $btnIds($reply) === ['status', 'hubungi admin']);
// 3. Notif outbox pembayaran diterima voucher belum terbit.
mikhpay_wa_notify_paid_pending(['whatsapp_number' => '6282222222222']);
$paidItem = null;
foreach (mikhpay_wa_outbox_list() as $item) {
    if ($item['number'] === '6282222222222') $paidItem = $item;
}
check('audit3: notif paid-pending bertombol Cek Status/Hubungi Admin',
    $paidItem !== null && (strpos($paidItem['text'], 'sedang dibuat') !== false
        || strpos($paidItem['text'], 'lagi disiapkan') !== false)
    && array_column($paidItem['buttons'] ?? [], 'id') === ['status', 'hubungi admin']);
if ($paidItem) mikhpay_wa_outbox_ack([$paidItem['id']]);
// 5. Voucher Saya mengikuti isi.
$writeWaOrder('MK-VS-PEND', '6283333333333', 'pending', 30);
check('audit5: voucher saya pending = Cek Status/Batal',
    $btnIds(mikhpay_wa_handle_message('6283333333333', 'voucher saya'))
        === ['status', 'batal']);
$writeWaOrder('MK-VS-LUNAS', '6283333333334', 'settlement');
check('audit5: voucher saya hanya lunas = Kirim Ulang/Menu',
    $btnIds(mikhpay_wa_handle_message('6283333333334', 'voucher saya'))
        === ['kirim ulang', 'menu']);
$writeWaOrder('MK-VS-MIX1', '6283333333335', 'settlement', 3600);
$writeWaOrder('MK-VS-MIX2', '6283333333335', 'pending', 30);
check('audit5: voucher saya campuran utamakan pending',
    $btnIds(mikhpay_wa_handle_message('6283333333335', 'voucher saya'))
        === ['status', 'batal']);
$writeWaOrder('MK-VS-PROC', '6283333333336', 'processing');
check('audit5: voucher saya dibayar-dibuat = Cek Status/Menu',
    $btnIds(mikhpay_wa_handle_message('6283333333336', 'voucher saya'))
        === ['status', 'menu']);
// 6. Menu paket kosong + pembuatan pesanan gagal.
$savedProfiles = $GLOBALS['mikhpay_tg_profiles_override'];
$GLOBALS['mikhpay_tg_profiles_override'] = [];
$reply = mikhpay_wa_handle_message('6283333333337', 'menu');
check('audit6: menu paket kosong bertombol Hubungi Admin/Bantuan',
    $btnIds($reply) === ['hubungi admin', 'bantuan']);
$GLOBALS['mikhpay_tg_profiles_override'] = $savedProfiles;
$savedCreate = $GLOBALS['mikhpay_tg_create_order_override'];
$GLOBALS['mikhpay_tg_create_order_override'] = function () {
    return [null, 'Router offline uji.'];
};
$reply = mikhpay_wa_handle_message('6283333333337', '1');
check('audit6: pembuatan pesanan gagal bertombol Menu/Hubungi Admin',
    strpos($reply['text'], 'Router offline uji.') !== false
    && $btnIds($reply) === ['menu', 'hubungi admin']);
$GLOBALS['mikhpay_tg_create_order_override'] = $savedCreate;
// 7. Notif ambigu: hanya kandidat WhatsApp, sekali per pembayaran.
$ambCandidates = [
    ['order_id' => 'MK-AMB-1', 'whatsapp_number' => '6283333333338'],
    ['order_id' => 'MK-AMB-2', 'telegram_chat_id' => '12345'],
    ['order_id' => 'MK-AMB-3', 'whatsapp_number' => '6283333333338'],
];
check('audit7: ambigu mengabari 1 nomor WhatsApp saja',
    mikhpay_wa_notify_ambiguous_held($ambCandidates, 'held-uji-1') === 1);
$ambItem = null;
foreach (mikhpay_wa_outbox_list() as $item) {
    if ($item['number'] === '6283333333338') $ambItem = $item;
}
check('audit7: teks ambigu + tombol Hubungi Admin',
    $ambItem !== null && strpos($ambItem['text'], 'dicek admin') !== false
    && array_column($ambItem['buttons'] ?? [], 'id') === ['hubungi admin']);
check('audit7: ambigu tidak dobel pada pemanggilan ulang',
    mikhpay_wa_notify_ambiguous_held($ambCandidates, 'held-uji-1') === 0);
if ($ambItem) mikhpay_wa_outbox_ack([$ambItem['id']]);
// 8. Kirim ulang saat opt-out cukup Menu.
mikhpay_wa_reminder_optin_set('6283333333339', 'out');
$outTrans = ['status' => 'settlement', 'order_id' => 'MK-OUT-1',
    'profile' => '1-Hari', 'whatsapp_number' => '6283333333339',
    'username' => 'out12345', 'password' => 'out12345'];
mikhpay_wa_deliver_voucher($outTrans, true);
$outItem = null;
foreach (mikhpay_wa_outbox_list() as $item) {
    if ($item['number'] === '6283333333339') $outItem = $item;
}
check('audit8: voucher opt-out hanya bertombol Menu',
    $outItem !== null
    && array_column($outItem['buttons'] ?? [], 'id') === ['menu']);
if ($outItem) mikhpay_wa_outbox_ack([$outItem['id']]);
// 9. Tidak ada bug teks dobel di sumber.
$waSrc = (string)file_get_contents(dirname(__DIR__) . '/include/whatsapp_bot.php');
check('audit9: tidak ada teks dobel ketik Ketuk',
    strpos($waSrc, 'ketik Ketuk') === false);
// 10. Footer bantuan selalu menyebut tombol.
$helpFootersOk = true;
for ($i = 0; $i < 6; $i++) {
    if (strpos(mikhpay_wa_help_text('6283333333340'), 'tombol') === false) {
        $helpFootersOk = false;
    }
}
check('audit10: footer bantuan menyebut tombol di semua varian', $helpFootersOk);
// 10. Hubungi admin: nomor sama dengan bot / belum diatur = Menu/Bantuan,
// berbeda = satu tombol URL Chat Admin. Nomor bot ditetapkan sendiri di
// sini (status uji di atas sudah dioffline-kan dengan nomor kosong),
// agar hasil tidak bergantung urutan uji maupun konfigurasi live.
mikhpay_wa_status_save(['state' => 'connected', 'number' => '6281234567890', 'qr' => '']);
mikhpay_wa_setting_set('portal_support_wa', '6281234567890');
$reply = mikhpay_wa_handle_message('6283333333341', 'hubungi admin');
check('audit10: admin sama dengan bot = tombol Menu/Bantuan',
    $btnIds($reply) === ['menu', 'bantuan']
    && empty($reply['buttons'][0]['url']));
mikhpay_wa_setting_set('portal_support_wa', '6287777777777');
$reply = mikhpay_wa_handle_message('6283333333341', 'hubungi admin');
check('audit10: admin beda dari bot = tombol URL Chat Admin',
    count($reply['buttons']) === 1
    && ($reply['buttons'][0]['text'] ?? '') === 'Chat Admin'
    && ($reply['buttons'][0]['url'] ?? '') === 'https://wa.me/6287777777777');
mikhpay_wa_setting_set('portal_support_wa', '');
$reply = mikhpay_wa_handle_message('6283333333341', 'hubungi admin');
check('audit10: admin belum diatur = tombol Menu/Bantuan',
    $btnIds($reply) === ['menu', 'bantuan']);
mikhpay_wa_setting_set('portal_support_wa', '6287777777777');
// 10. Error handler generik + batas laju tanpa tombol (cek sumber webhook).
$errReply = mikhpay_wa_error_reply('6283333333341');
check('audit10: balasan error generik bertombol Hubungi Admin/Menu',
    strpos($errReply['text'], 'gangguan') !== false
    && $btnIds($errReply) === ['hubungi admin', 'menu']);
$webhookSrc = (string)file_get_contents(dirname(__DIR__) . '/whatsapp_webhook.php');
check('audit10: webhook memakai balasan error, batas laju tanpa tombol Menu',
    strpos($webhookSrc, 'mikhpay_wa_error_reply($number)') !== false
    && strpos($webhookSrc, 'ketuk *Menu* atau ketik *menu* lagi') === false);
// 10. Slot menu paket: 8 paket -> 10 tombol, 9 -> 10, 10 -> 10 paket.
foreach ([8, 9, 10] as $n) {
    $profs = [];
    for ($i = 1; $i <= $n; $i++) {
        $profs[] = ['name' => 'P' . $i, 'price' => 1000, 'validity' => '1d'];
    }
    $r = mikhpay_wa_packages_reply($profs, '6283333333342');
    check("audit10: menu $n paket = 10 tombol, paket tidak bergeser",
        count($r['buttons']) === 10
        && $r['buttons'][0]['id'] === 'paket:P1'
        && $r['buttons'][$n - 1]['id'] === 'paket:P' . $n);
}
$r8 = mikhpay_wa_packages_reply(array_slice($profs, 0, 8), '6283333333342');
check('audit10: 8 paket + Voucher Saya + Bantuan',
    $r8['buttons'][8]['id'] === 'voucher saya'
    && $r8['buttons'][9]['id'] === 'bantuan');

echo $fail === 0 ? "\nSemua uji lulus.\n" : "\n$fail uji GAGAL.\n";
exit($fail === 0 ? 0 : 1);
