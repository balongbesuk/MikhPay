<?php
/**
 * Uji regresi form kontak frontpage.
 * Jalankan: php tests/test-contact-form.php
 *
 * Bug asal: handler submit_contact memanggil mikhpay_contact_rate_allow()
 * sebelum define() konstanta rate-limit dieksekusi (handler exit sebelum
 * mencapai define di bawah), sehingga selalu fatal "Undefined constant",
 * respons bukan JSON, dan pelanggan melihat "kesalahan koneksi".
 */
error_reporting(E_ALL);
ini_set('display_errors', 1);
// Sesi dimulai sebelum output agar csrf.php tidak memperingatkan headers.
session_save_path(sys_get_temp_dir());
session_start();

$fail = 0;
function check($label, $cond) {
    global $fail;
    echo ($cond ? "OK   " : "GAGAL") . " $label\n";
    if (!$cond) $fail++;
}

$front = file_get_contents(dirname(__DIR__) . '/frontpage.php');
$definePos = strpos($front, "define('MIKHPAY_CONTACT_RATE_LIMIT'");
$handlerPos = strpos($front, "'submit_contact'");
check('konstanta rate-limit kontak didefinisikan sebelum handler', $definePos !== false && $handlerPos !== false && $definePos < $handlerPos);
check('define konstanta kontak hanya sekali', substr_count($front, "define('MIKHPAY_CONTACT_RATE_LIMIT'") === 1);
check('handler kontak memakai csrf_is_valid (balasan JSON)', strpos($front, 'if (!csrf_is_valid())') !== false);
check('validasi email kontak ada', strpos($front, 'FILTER_VALIDATE_EMAIL') !== false);
check('batas panjang pesan kontak ada', strpos($front, 'mb_strlen($c_msg) > 2000') !== false);

// csrf_is_valid: benar/salah/kosong, tanpa exit.
require_once dirname(__DIR__) . '/include/csrf.php';
$_SESSION['_csrf_token'] = 'token-uji';
$_POST['_csrf_token'] = 'token-uji';
check('csrf_is_valid menerima token benar', csrf_is_valid() === true);
$_POST['_csrf_token'] = 'token-salah';
check('csrf_is_valid menolak token salah', csrf_is_valid() === false);
unset($_POST['_csrf_token']);
check('csrf_is_valid menolak token kosong', csrf_is_valid() === false);

echo $fail === 0 ? "SEMUA LULUS\n" : "$fail GAGAL\n";
exit($fail === 0 ? 0 : 1);
