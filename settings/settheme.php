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
$url2 = explode("&set-theme", $url)[0];
if (strpos($url2, '//') === 0) {
    $url2 = '/' . ltrim($url2, '/');
}

$gettheme = $_GET['set-theme'];
$mtheme = array(
    "dark",
    "light",
    "blue",
    "green",
    "pink",
    
);
$theme_color = array(
    "#3a4149",
    "#008BC9",
    "#008BC9",
    "#4dbd74",
    "#e83e8c",
);


$themenum = array_search($gettheme, $mtheme);

$getthemecolor = $theme_color[$themenum];

if (empty($gettheme)) {  

} else {
    // B-S1 (v3.2.27): flag HEX supaya "<", ">", "&", kutip di URL tidak
    // bisa menutup string JS / memecah blok <script>.
    $safe_url2 = json_encode($url2, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $safe_theme = htmlspecialchars($gettheme, ENT_QUOTES, 'UTF-8');
    if (in_array($gettheme, $mtheme, true)) {
        $is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
        if (!$is_ajax) {
            include_once('./include/headhtml.php');
        }
        if (isset($_SESSION["mikhmon"])) {
            $gen = '<?php $theme="' . $gettheme . '"; $themecolor="'.$getthemecolor.'";?>';
            $stheme = './include/theme.php';
            $handle = @fopen($stheme, 'w');
            if ($handle) {
                fwrite($handle, $gen);
                fclose($handle);
            }
        }
        $_SESSION['theme'] = $gettheme;
        $_SESSION['themecolor'] = $getthemecolor;
        if (!$is_ajax) {
            echo '<center><div style="padding-top:10%;"><i class="fa fa-circle-o-notch fa-spin" style="font-size:40px"></i></div><h3>Load '.$safe_theme.' theme...</h3></center>';
        }
        echo "<script>window.location=" . $safe_url2 . "</script>";
        exit;
        
    } else {
        $is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
        if (!$is_ajax) {
            include_once('./include/headhtml.php');
            echo '<center><div style="padding-top:10%;"><i class="fa fa-circle-o-notch fa-spin" style="font-size:40px"></i></div><h3>'.$safe_theme.' theme not found...</h3></center>';
        }
        echo "<script>window.location=" . $safe_url2 . "</script>";
        exit;
    }
}

?>