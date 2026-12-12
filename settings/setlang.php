<?php
/*
 *  Copyright (C) 2018 Laksamadi Guko.
 *
 *  This program is free software; you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation; either version 2 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */
session_start();
// hide all error
error_reporting(0);

// check url
// B-S1 (v3.2.27): REQUEST_URI mentah bisa diawali "//" (protocol-relative,
// jadi open redirect saat dipakai di window.location) — paksa satu "/".
$url2 = explode("&setlang", $url)[0];
if (strpos($url2, '//') === 0) {
    $url2 = '/' . ltrim($url2, '/');
}

$getlang = $_GET['setlang'];

if (empty($getlang)) {

} else {
    // B-S1 (v3.2.27): flag HEX supaya "<", ">", "&", kutip di URL tidak
    // bisa menutup string JS / memecah blok <script>.
    $safe_url2 = json_encode($url2, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $safe_lang = htmlspecialchars($getlang, ENT_QUOTES, 'UTF-8');
    if (!empty($isocodelang[$getlang]) && preg_match('/^[a-zA-Z0-9_-]+$/', $getlang)) {
        $is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
        if (!$is_ajax) {
            include_once('./include/headhtml.php');
        }
        $lang_write_failed = false;
        if (isset($_SESSION["mikhmon"])) {
            $gen = '<?php $langid="' . $getlang . '";?>';
            $slang = './include/lang.php';
            $handle = @fopen($slang, 'w');
            if ($handle) {
                if (@fwrite($handle, $gen) === false) {
                    $lang_write_failed = true;
                }
                fclose($handle);
            } else {
                $lang_write_failed = true;
            }
        }
        $_SESSION['lang'] = $getlang;
        if ($lang_write_failed) {
            // v3.2.59: gagal tulis include/lang.php jangan disenyapkan —
            // bahasa tidak akan berubah sesudah reload, jadi beri tahu admin
            // dan tahan redirect sebentar supaya pesannya sempat terbaca.
            // Jalur sukses tidak berubah sama sekali.
            echo '<center><div style="padding-top:10%;"><h3>Gagal menyimpan bahasa / Failed to save language</h3><p>include/lang.php tidak bisa ditulis server. Periksa izin/owner file itu, lalu coba lagi.</p></div></center>';
            echo "<script>setTimeout(function(){window.location=" . $safe_url2 . "},4000)</script>";
            exit;
        }
        if (!$is_ajax) {
            echo '<center><div style="padding-top:10%;"><i class="fa fa-circle-o-notch fa-spin" style="font-size:40px"></i></div><h3>Load '.$safe_lang.' lang...</h3></center>';
        }
        echo "<script>window.location=" . $safe_url2 . "</script>";
        exit;
    } else {
        $is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
        if (!$is_ajax) {
            include_once('./include/headhtml.php');
            echo '<center><div style="padding-top:10%;"><i class="fa fa-circle-o-notch fa-spin" style="font-size:40px"></i></div><h3>'.$safe_lang.' lang not found...</h3></center>';
        }
        echo "<script>window.location=" . $safe_url2 . "</script>";
        exit;
    }
}

?>