<?php
/**
 * Uji lokal chatbot beli voucher web (chat.php) tanpa router/jaringan.
 * Jalankan: php tests/test-webchat.php
 */
error_reporting(E_ALL);
ini_set('display_errors', 1);

$base = sys_get_temp_dir() . '/mikhpay-webchat-test-' . getmypid();
mkdir($base . '/voucher', 0755, true);
mkdir($base . '/data', 0755, true);
$GLOBALS['mikhpay_tg_base_dir'] = $base;

require_once dirname(__DIR__) . '/include/env_config.php';
require_once dirname(__DIR__) . '/include/telegram_bot.php';

$fail = 0;
function check($label, $cond) {
    global $fail;
    echo ($cond ? "OK   " : "GAGAL") . " $label\n";
    if (!$cond) $fail++;
}

function writeTrans($base, $trans) {
    writeTransactionFile($base . '/voucher/trans-' . $trans['order_id'] . '.php', $trans);
}

writeTrans($base, [
    'status' => 'pending', 'order_id' => 'MK-WEB-1', 'profile' => '1-Hari',
    'price' => 5045, 'created_at' => time(), 'session_id' => 'sess-a',
    'channel' => 'webchat',
]);
writeTrans($base, [
    'status' => 'pending', 'order_id' => 'MK-WEB-OLD', 'profile' => '1-Hari',
    'price' => 5046, 'created_at' => time() - 1300, 'session_id' => 'sess-b',
    'channel' => 'webchat',
]);
writeTrans($base, [
    'status' => 'pending', 'order_id' => 'MK-TG-1', 'profile' => '1-Hari',
    'price' => 5047, 'created_at' => time(), 'session_id' => 'telegram:111',
    'channel' => 'telegram', 'telegram_chat_id' => '111',
]);

check('pending sesi sendiri ketemu',
    (mikhpay_webchat_pending_order('sess-a')['order_id'] ?? '') === 'MK-WEB-1');
check('sesi lain tidak melihat pesanan orang',
    mikhpay_webchat_pending_order('sess-lain') === null);
check('pending basi (>20 menit) tidak dipulihkan',
    mikhpay_webchat_pending_order('sess-b') === null);
check('sesi kosong tidak ketemu apa-apa',
    mikhpay_webchat_pending_order('') === null);
check('pesanan Telegram tidak tertukar ke chat web',
    mikhpay_webchat_pending_order('telegram:111') !== null
    && (mikhpay_tg_pending_order(111)['order_id'] ?? '') === 'MK-TG-1');

// create_order meneruskan pemilik sesi web ke jalur bersama
$captured = null;
$GLOBALS['mikhpay_tg_create_order_override'] = function ($chatId, $userId, $profile, $webSessionId = '') use (&$captured) {
    $captured = [$chatId, $userId, $profile, $webSessionId];
    return [['order_id' => 'MK-WEB-2', 'channel' => 'webchat'], ''];
};
list($trans, $err) = mikhpay_tg_create_order('', '', '1-Hari', 'sess-a');
check('create_order web: sesi diteruskan', $captured === ['', '', '1-Hari', 'sess-a'] && $err === '');
list($trans, $err) = mikhpay_tg_create_order(111, 111, '1-Hari');
check('create_order Telegram: tanpa sesi web', $captured === [111, 111, '1-Hari', '']);

// Pemeriksaan statis halaman chat: CSRF, kepemilikan sesi, tanpa hardcode
$chat = file_get_contents(dirname(__DIR__) . '/chat.php');
check('chat.php: buy/cancel wajib CSRF', substr_count($chat, 'csrf_is_valid()') >= 2);
check('chat.php: status hanya pemilik sesi',
    strpos($chat, "\$trans['session_id'] === session_id()") !== false);
check('chat.php: tidak ada domain/bot tertanam',
    strpos($chat, 'galaxynet') === false && strpos($chat, 'vc_galaxynet_bot') === false);
check('chat.php: QRIS digambar lokal', strpos($chat, 'mikhpay_qr_png') !== false);

// Chat melayang portal: panel di halaman sama, bukan tab baru
$front = file_get_contents(dirname(__DIR__) . '/frontpage.php');
$css = file_get_contents(dirname(__DIR__) . '/css/frontpage.css');
check('portal: tombol melayang + panel chat', strpos($front, 'id="chatFab"') !== false && strpos($front, 'id="chatPanel"') !== false);
check('portal: panel memuat chat.php?embed=1', strpos($front, 'chat.php?embed=1') !== false);
check('portal: tombol chat membuka panel', substr_count($front, 'data-open-chat') >= 2);
check('portal: CSS panel mobile lembar bawah', strpos($css, '.chat-panel') !== false && strpos($css, '92dvh') !== false);
check('chat.php: mode embed tanpa tautan Portal', strpos($chat, 'chat_embed') !== false);

check('portal: beli per paket ke chat dengan paket terpilih', strpos($front, 'data-chat-package') !== false && strpos($front, 'chat.php?paket=') !== false);
check('portal: tidak ada form beli QRIS lama di kartu paket', strpos($front, 'name="buy_profile"') === false);
check('chat.php: paket terpilih dari portal diproses', strpos($chat, 'PRESELECTED') !== false);

// Pulihkan pesanan lunas: latest order + token klaim localStorage
writeTrans($base, [
    'status' => 'settlement', 'order_id' => 'MK-WEB-PAID', 'profile' => '1-Hari',
    'price' => 5048, 'created_at' => time() - 600, 'paid_at' => time() - 300,
    'session_id' => 'sess-paid', 'channel' => 'webchat', 'username' => 'VC-TEST',
    'webchat_claim_hash' => hash('sha256', 'token-rahasia-uji'),
]);
check('latest order sesi lunas ketemu',
    (mikhpay_webchat_latest_order('sess-paid')['order_id'] ?? '') === 'MK-WEB-PAID');
check('latest order sesi lain kosong', mikhpay_webchat_latest_order('sess-lain') === null);
check('chat.php: pulihkan voucher lunas saat dibuka lagi',
    strpos($chat, 'INITIAL_VOUCHER') !== false && strpos($chat, 'mikhpay_webchat_latest_order') !== false);
check('chat.php: token klaim localStorage',
    strpos($chat, 'mikhpay_chat_claim') !== false && strpos($chat, 'webchat_claim_hash') !== false
    && strpos($chat, 'hash_equals') !== false);

check('portal: scroll body dikunci saat panel chat terbuka',
    strpos($css, 'body.chat-open') !== false && strpos($front, 'lockScroll') !== false
    && strpos($front, 'unlockScroll') !== false);
check('chat.php: area pesan menahan overscroll',
    strpos($chat, 'overscroll-behavior: contain') !== false);

check('chat.php: tombol FAQ siap pakai', substr_count($chat, 'data-faq=') === 4
    && strpos($chat, 'Harga paket') !== false && strpos($chat, 'Cara login') !== false
    && strpos($chat, 'Voucher hilang') !== false && strpos($chat, 'Hubungi admin') !== false
    && strpos($chat, 'function faqAnswer') !== false);
check('chat.php: kata kunci FAQ dijawab', strpos($chat, "faqAnswer('harga')") !== false
    && strpos($chat, "faqAnswer('login')") !== false && strpos($chat, "faqAnswer('hilang')") !== false
    && strpos($chat, "faqAnswer('admin')") !== false);
check('chat.php: pull-to-refresh dicegah (overscroll none + touch-action)',
    strpos($chat, 'html, body { margin: 0; padding: 0; height: 100%; overscroll-behavior: none; }') !== false
    && strpos($chat, 'body { touch-action: none') === false
    && strpos($chat, 'overscroll-behavior: contain; -webkit-overflow-scrolling: touch; touch-action: pan-y;') !== false
    && strpos($chat, 'touch-action: pan-x;') !== false);
check('chat.php: input aman dari nav HP (dvh + safe-area)',
    strpos($chat, 'height: 100dvh') !== false && strpos($chat, 'env(safe-area-inset-bottom') !== false
    && strpos($chat, 'position: sticky; bottom: 0') !== false);

check('chat.php: touchmove luar area pesan ditahan non-passive',
    strpos($chat, "addEventListener('touchmove'") !== false
    && strpos($chat, '{ passive: false }') !== false
    && strpos($chat, "closest('.faq-chips')") !== false);

check('chat.php: scroll bebas tanpa spacer',
    strpos($chat, 'overflow-y: auto;') !== false
    && strpos($chat, '#messages > * { flex: none; }') !== false
    && strpos($chat, 'scrollSpacer') === false
    && strpos($chat, 'ensureScrollable') === false
    && strpos($chat, 'box.scrollTop <= 0 && dy > 0') !== false);

check('chat.php: scrollbar custom bisa ditekan/digeser jari',
    strpos($chat, 'id="chatScrollbar"') !== false
    && strpos($chat, 'id="chatThumb"') !== false
    && strpos($chat, '.chat-scrollbar {') !== false
    && strpos($chat, 'width: 28px; touch-action: none;') !== false
    && strpos($chat, '#messages::-webkit-scrollbar { display: none; }') !== false
    && strpos($chat, "scrollbar.addEventListener('pointerdown'") !== false
    && strpos($chat, 'setPointerCapture') !== false
    && strpos($chat, 'function scrollToTrackY') !== false
    && strpos($chat, 'function syncScrollbar') !== false
    && strpos($chat, "box.addEventListener('scroll', queueSync") !== false
    && strpos($chat, "closest('.chat-scrollbar')") !== false
    && strpos($chat, 'role="scrollbar"') !== false);

// Aturan expiry bersama: pending lewat 15 menit tampil Expired di
// riwayat & status chat; yang sudah lunas tidak pernah berubah.
$now = time();
check('pending lewat batas bayar kedaluwarsa',
    mikhpay_order_is_expired(['status' => 'pending', 'created_at' => $now - 901], $now)
    && mikhpay_order_is_expired(['status' => 'pending', 'created_at' => $now - 7200,
        'paid_at' => $now, 'file_time' => $now], $now));
check('pending masih dalam batas bayar belum kedaluwarsa',
    !mikhpay_order_is_expired(['status' => 'pending', 'created_at' => $now - 899], $now));
check('order lunas tidak kedaluwarsa oleh aturan ini',
    !mikhpay_order_is_expired(['status' => 'settlement', 'created_at' => $now - 7200], $now)
    && !mikhpay_order_is_expired(['status' => 'paid_pending_generate', 'created_at' => $now - 7200], $now));
$history = file_get_contents(dirname(__DIR__) . '/settings/pending_transactions.php');
check('riwayat transaksi memakai aturan expiry bersama',
    strpos($history, 'mikhpay_order_is_expired($ht)') !== false
    && strpos($history, 'time() - $txTime > 600') === false);

// --- Audit webchat 1-10 (v3.2.140) ---------------------------------------
check('audit1 chat: ambigu ditampilkan dicek admin, bukan kedaluwarsa',
    strpos($chat, 'ambiguous_held') !== false
    && strpos($chat, 'Pembayaranmu sedang dicek admin') !== false
    && strpos($chat, 'Jangan bayar lagi') !== false
    && strpos($chat, 'function mikhpay_chat_ambiguous_held') !== false);
check('audit1 chat: kandidat ambigu tidak bisa dibatalkan/ditutup otomatis',
    strpos($chat, 'Kandidat pembayaran ambigu tidak boleh dibatalkan') !== false
    && strpos($chat, '!mikhpay_chat_ambiguous_held($existing)') !== false);
check('audit2 chat: beli lagi tidak menghapus klaim',
    strpos($chat, 'clearClaim') === false
    && strpos($chat, 'Beli lagi TIDAK menghapus klaim') !== false
    && strpos($chat, "mikhpay_chat_ensure_claim(\$latest)") !== false);
check('audit3 chat: paket terpilih sesudah pemulihan',
    strpos($chat, 'function afterRecovery') !== false
    && strpos($chat, 'afterRecovery(preselected)') !== false
    && strpos($chat, 'claim && claim.order_id && claim.claim_token && !pre') === false);
check('audit4 chat: dibayar-dibuat bertombol admin + eskalasi + pulih sesi',
    strpos($chat, "'escalate' => \$waiting >= 180") !== false
    && strpos($chat, 'function showPaidPending') !== false
    && strpos($chat, 'INITIAL_STATUS') !== false);
check('audit5 chat: pilih paket saat pending diperingatkan',
    strpos($chat, "'pending_exists'") !== false
    && strpos($chat, 'Pesanan sebelumnya masih aktif') !== false
    && strpos($chat, 'function warnPendingActive') !== false);
check('audit6 chat: voucher saya beberapa klaim + riwayat portal',
    strpos($chat, 'mikhpay_chat_claims') !== false
    && strpos($chat, 'OLD_CLAIM_KEY') !== false
    && strpos($chat, 'function mikhpay_chat_my_orders') !== false
    && strpos($chat, "action: 'vouchers'") !== false
    && strpos($chat, 'mikhtrans_purchase_history') !== false
    && strpos($chat, 'showMyVouchers(true)') !== false);
check('audit7 chat: potongan nama konfirmasi, nomor + beli paket',
    strpos($chat, 'Ya, beli ') !== false
    && strpos($chat, 'Maksudmu paket yang mana') !== false
    && strpos($chat, "replace(/^(beli|pesan|order)") !== false
    && strpos($chat, 'byNumber') !== false);
check('audit8 chat: error kontekstual + penunggu GoPay + muat ulang CSRF',
    strpos($chat, 'function errorActions') !== false
    && strpos($chat, "'gopay_maintenance'") !== false
    && strpos($chat, 'mikhpay_chat_record_gopay_waiter') !== false
    && strpos($chat, 'mikhpay_chat_gopay_recovered') !== false
    && strpos($chat, 'Muat ulang halaman') !== false);
check('audit9 chat: bantuan daftar perintah bertombol + YA/STOP jujur',
    strpos($chat, 'function showHelp') !== false
    && strpos($chat, 'function commandButtons') !== false
    && strpos($chat, 'tidak bisa mengirim pengingat') !== false);
check('audit10 chat: masa aktif QRIS + cek lagi tidak menumpuk',
    strpos($chat, 'masa aktif <b>') !== false
    && strpos($chat, "shownFor['exp:' + orderId]") !== false);
check('audit10 chat: tombol lama sesudah lunas dijelaskan',
    strpos($chat, 'sudah lunas dan vouchernya sudah terbit, jadi tidak ada yang bisa dibatalkan') !== false
    && strpos($chat, "'already_success'") !== false);
check('audit10 chat: polling berhenti panel tertutup/tab tersembunyi',
    strpos($chat, 'mikhpay-chat-panel') !== false
    && strpos($chat, 'document.hidden') !== false
    && strpos($front, 'notifyChatPanel') !== false);
check('audit10 chat: token klaim POST bukan GET',
    strpos($chat, "\$_GET['claim_token']") === false
    && strpos($chat, "action=status&order_id=") === false
    && strpos($chat, "post({ action: 'status'") !== false);
check('audit10 chat: batas klaim 30 hari + tawaran bot pengingat',
    strpos($chat, 'function mikhpay_chat_claim_expired') !== false
    && strpos($chat, "'claim_expired'") !== false
    && strpos($chat, 'BOT_WA_URL') !== false
    && strpos($chat, 'BOT_TG_URL') !== false
    && strpos($chat, 'Ingatkan Saya') !== false);

// --- Indikator bot sedang mengetik (v3.2.141) ----------------------------
check('mengetik: gelembung tiga titik beranimasi',
    strpos($chat, '.bubble.typing .dot') !== false
    && strpos($chat, '@keyframes typing-bounce') !== false
    && substr_count($chat, 'class="dot"') === 3);
check('mengetik: aria sopan + reduced-motion tanpa animasi',
    strpos($chat, "setAttribute('role', 'status')") !== false
    && strpos($chat, "setAttribute('aria-label', 'Bot sedang mengetik')") !== false
    && strpos($chat, 'aria-hidden="true"') !== false
    && strpos($chat, '.bubble.typing .dot { animation: none;') !== false
    && strpos($chat, "matchMedia('(prefers-reduced-motion: reduce)')") !== false);
check('mengetik: satu indikator saja, hilang saat error',
    strpos($chat, 'typingDepth') !== false
    && strpos($chat, 'if (typingEl) { scrollDown(); return; }') !== false
    && strpos($chat, 'function withTyping(work, minMs)') !== false
    && strpos($chat, 'hideTyping();' . "\n" . '      throw err;') !== false);
check('mengetik: request beli/status manual/batal/voucher saya',
    substr_count($chat, 'withTyping(function ()') >= 4
    && strpos($chat, "post({ action: 'buy'") !== false
    && strpos($chat, "post({ action: 'cancel'") !== false
    && strpos($chat, "post({ action: 'vouchers'") !== false);
check('mengetik: polling otomatis tanpa indikator',
    strpos($chat, 'manual ? withTyping(statusWork, 600) : statusWork()') !== false
    && strpos($chat, 'if (pollingVisible()) checkStatus(false);') !== false);
check('mengetik: balasan lokal ditunda sesaat, request tidak dobel',
    strpos($chat, 'function replyLater(fn)') !== false
    && strpos($chat, 'replyLater(handleText)') !== false
    && strpos($chat, 'leadsAsync') !== false
    && strpos($chat, '650 + Math.round(Math.random() * 300)') !== false);


// --- Scroll awal balasan + chip FAQ desktop (v3.2.142) -------------------
check('scroll balasan: gelembung bot + tombol satu batch, jangkar elemen pertama',
    strpos($chat, 'function queueReplyScroll(el)') !== false
    && strpos($chat, 'if (!replyAnchor) replyAnchor = el;') !== false
    && strpos($chat, 'if (me) scrollDown(); else queueReplyScroll(d);') !== false
    && strpos($chat, 'box.appendChild(wrap); queueReplyScroll(wrap);') !== false
    && strpos($chat, 'box.appendChild(wrap); scrollDown();') === false);
check('scroll balasan: panjang/luar layar ke awal, pendek terlihat diam',
    strpos($chat, 'var fitsFromAnchor = rect.top + batchHeight <= boxRect.bottom - 12;') !== false
    && strpos($chat, 'if (!startVisible || !fitsFromAnchor)') !== false
    && strpos($chat, 'var startVisible = rect.top >= boxRect.top + 8') !== false
    && strpos($chat, 'box.scrollTop + rect.top - boxRect.top - 12') !== false
    && strpos($chat, 'suppressReplyScroll = true; showPackages();') !== false);
check('scroll balasan: pesan pelanggan + mengetik tetap ke bawah',
    strpos($chat, 'function scrollDown() { box.scrollTop = box.scrollHeight; }') !== false
    && substr_count($chat, 'scrollDown();') >= 3);
check('chip FAQ: scrollbar tipis terlihat, wadah tidak terpotong frame',
    strpos($chat, '.faq-chips { display: flex;') !== false
    && strpos($chat, 'min-width: 0; max-width: 100%; overflow-x: auto; overflow-y: hidden;') !== false
    && strpos($chat, 'scrollbar-width: thin;') !== false
    && strpos($chat, '.faq-chips::-webkit-scrollbar { height: 6px; }') !== false
    && strpos($chat, '.faq-chips::-webkit-scrollbar { display: none; }') === false);
check('chip FAQ: roda mouse + seret di PC, swipe sentuh tetap, klik seretan ditahan',
    strpos($chat, "faqChips.addEventListener('wheel'") !== false
    && strpos($chat, 'faqChips.scrollLeft += delta;') !== false
    && strpos($chat, "faqChips.addEventListener('pointerdown'") !== false
    && strpos($chat, "if (e.pointerType === 'touch') return;") !== false
    && strpos($chat, 'faqChips.scrollLeft = chipDrag.startScroll - dx;') !== false
    && strpos($chat, 'chipClickSuppressed = true;') !== false
    && strpos($chat, 'touch-action: pan-x;') !== false);

echo $fail === 0 ? "\nSEMUA LULUS\n" : "\n$fail GAGAL\n";
exit($fail === 0 ? 0 : 1);
