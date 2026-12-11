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

// ======================================================================
// Fase 1 — Layout bersama + sidebar stabil.
// Satu definisi menu berbasis data ($MP_MENU) + satu penentu menu aktif
// (mp_menu_active()) + satu loop render untuk SEMUA konteks. Sebelum fase
// ini ada dua cabang (admin vs router) sehingga menu hilang-muncul
// menurut halaman — mis. menu router tidak tampil dari halaman Billing.
//
// Aturan yang dipertahankan dari menu lama:
//  - SEMUA URL disalin persis dari menu lama — tidak ada URL baru, tidak
//    ada URL yang dihapus (rute tetap hidup meski tidak lagi tertaut).
//  - Aturan active state disalin dari rantai elseif lama (baris 28-163
//    sebelum fase ini) dengan urutan yang sama — pertama cocok menang —
//    hanya keluarannya yang berubah: dulu ~30 variabel $s* tersebar,
//    kini satu kunci aktif ($mp_active_key).
//  - Kelas CSS/JS dipertahankan: dropdown-btn / dropdown-container /
//    menu-open / active / connect / slang / theme-toggle-btn / #timer.
//  - Fungsi JS di js/mikhmon.js tidak diubah (connect, stheme, notify,
//    idleTimer, postpage); yang berubah hanya selector pengikat di blok
//    <script> file ini (lihat catatan di sana).
// ======================================================================

// --- Penentu menu aktif: salinan rantai elseif lama, keluaran satu kunci.
// $c berisi variabel pemanggil yang sudah dibersihkan (lihat $mp_ctx).
// Mengembalikan kunci item $MP_MENU yang aktif, atau '' bila tidak ada.
function mp_menu_active($c) {
  if ($c['hotspot'] == "dashboard" || substr(end(explode("/", $c['url'])), 0, 8) == "?session") {
    return 'home';
  } elseif ($c['hotspot'] == "quick-print" || $c['hotspot'] == "list-quick-print") {
    return 'quickprint';
  } elseif ($c['hotspot'] == "users" || $c['userbyprofile'] != "" || $c['hotspot'] == "export-users" || $c['removehotspotuserbycomment'] != "" || $c['removehotspotuser'] != "" || $c['removehotspotusers'] != "" || !empty($c['disablehotspotuser']) || $c['enablehotspotuser'] != "") {
    return 'users-list';
  } elseif ($c['hotspotuser'] == "add") {
    return 'add-user';
  } elseif ($c['hotspotuser'] == "generate") {
    return 'generate-user';
  } elseif ($c['userbyname'] != "" || $c['resethotspotuser'] != "") {
    return 'users';
  } elseif ($c['hotspot'] == "user-profiles") {
    return 'profiles-list';
  } elseif ($c['hotspot'] == "active" || $c['removeuseractive'] != "") {
    return 'active';
  } elseif ($c['hotspot'] == "hosts" || $c['hotspot'] == "hostp" || $c['hotspot'] == "hosta" || $c['removehost'] != "") {
    return 'hosts';
  } elseif ($c['hotspot'] == "dhcp-leases") {
    return 'dhcp';
  } elseif ($c['minterface'] == "traffic-monitor") {
    return 'traffic';
  } elseif ($c['hotspot'] == "ipbinding" || $c['hotspot'] == "binding" || $c['removeipbinding'] != "" || $c['enableipbinding'] != "" || $c['disableipbinding'] != "") {
    return 'ipbinding';
  } elseif ($c['hotspot'] == "template-editor") {
    return 'template-editor';
  } elseif ($c['hotspot'] == "uplogo") {
    return 'uplogo';
  } elseif ($c['hotspot'] == "cookies" || $c['removecookie'] != "") {
    return 'cookies';
  } elseif ($c['hotspot'] == "log") {
    return 'hotspot-log';
  } elseif ($c['report'] == "userlog") {
    return 'user-log';
  } elseif ($c['ppp'] == "secrets" || $c['ppp'] == "addsecret" || $c['enablesecr'] != "" || $c['disablesecr'] != "" || $c['removesecr'] != "" || $c['secretbyname'] != "") {
    return 'ppp-secrets';
  } elseif ($c['ppp'] == "profiles" || $c['removepprofile'] != "" || $c['ppp'] == "add-profile" || $c['ppp'] == "edit-profile") {
    return 'ppp-profiles';
  } elseif ($c['ppp'] == "active" || $c['removepactive'] != "") {
    return 'ppp-active';
  } elseif ($c['sys'] == "scheduler" || $c['enablesch'] != "" || $c['disablesch'] != "" || $c['removesch'] != "") {
    return 'scheduler';
  } elseif ($c['report'] == "selling" || $c['report'] == "resume-report") {
    return 'selling';
  } elseif ($c['userprofile'] == "add") {
    return 'add-profile';
  } elseif ($c['userprofilebyname'] != "") {
    return 'profiles';
  } elseif ($c['hotspot'] == "users-by-profile") {
    return 'vouchers';
  } elseif ($c['userbyname'] != "") {
    return 'users';
  } elseif ($c['hotspot'] == "about") {
    return 'about';
  } elseif ($c['id'] == "sessions" || $c['id'] == "remove" || $c['router'] == "new") {
    return 'admin-settings';
  } elseif ($c['id'] == "settings" && $c['session'] == "new") {
    return 'add-router';
  } elseif ($c['id'] == "settings" || $c['id'] == "connect") {
    return 'session-settings';
  } elseif ($c['id'] == "about") {
    return 'about';
  } elseif ($c['id'] == "uplogo") {
    return 'uplogo';
  } elseif ($c['id'] == "editor") {
    return 'template-editor';
  } elseif ($c['id'] == "pending-transactions") {
    return 'billing';
  }
  return '';
}

// --- Apakah kunci $key ada di dalam $items (termasuk anak bertingkat)?
function mp_menu_has_key($items, $key) {
  if (!is_array($items)) return false;
  foreach ($items as $item) {
    if (isset($item['key']) && $item['key'] === $key) return true;
    if (!empty($item['children']) && mp_menu_has_key($item['children'], $key)) return true;
  }
  return false;
}

// --- Apakah satu item daun aktif? (tab Billing punya aturan sendiri:
// grup aktif bila di halaman Billing, tab aktif bila $_GET['tab'] cocok;
// tanpa tab, tab Pending yang aktif — sama seperti menu lama.)
function mp_menu_leaf_active($item, $active_key, $is_billing, $billing_tab) {
  if (isset($item['tab'])) {
    if (!$is_billing) return false;
    if ($item['tab'] === 'tab-pending') {
      return ($billing_tab === 'tab-pending' || $billing_tab === '');
    }
    return ($billing_tab === $item['tab']);
  }
  return (isset($item['key']) && $item['key'] === $active_key);
}

// --- Apakah satu grup dropdown aktif/terbuka?
function mp_menu_group_active($group, $active_key) {
  if (isset($group['key']) && $group['key'] === $active_key) return true;
  return mp_menu_has_key(isset($group['items']) ? $group['items'] : array(), $active_key);
}

// --- Render satu daftar item (dipakai untuk grup datar maupun isi dropdown).
function mp_menu_render_items($items, $active_key, $is_billing, $billing_tab) {
  foreach ($items as $item) {
    if (!empty($item['children'])) {
      $open = (isset($item['key']) && $item['key'] === $active_key) || mp_menu_has_key($item['children'], $active_key);
      $btn_cls = $open ? 'active' : '';
      $cont_cls = $open ? 'menu-open' : '';
      echo '<div class="dropdown-btn ' . $btn_cls . '"><i class="fa ' . $item['icon'] . '"></i> ' . $item['label'] . ' <i class="fa fa-caret-down"></i></div>' . "\n";
      echo '<div class="dropdown-container ' . $cont_cls . '">' . "\n";
      mp_menu_render_items($item['children'], $active_key, $is_billing, $billing_tab);
      echo '</div>' . "\n";
    } else {
      $active = mp_menu_leaf_active($item, $active_key, $is_billing, $billing_tab) ? 'active' : '';
      $target = !empty($item['target']) ? ' target="' . $item['target'] . '"' : '';
      if ($item['cls'] === 'menu') {
        $cls = 'menu' . ($active !== '' ? ' active' : '');
      } elseif ($item['cls'] === 'bare') {
        $cls = $active;
      } else {
        $cls = '';
      }
      echo '<a href="' . $item['url'] . '"' . $target . ' class="' . $cls . '"><i class="fa ' . $item['icon'] . '"></i> ' . $item['label'] . '</a>' . "\n";
    }
  }
}

// --- Render seluruh sidebar dari $MP_MENU.
function mp_menu_render_sidebar($groups, $active_key, $is_billing, $billing_tab) {
  if (!is_array($groups)) return;
  foreach ($groups as $group) {
    if (isset($group['label'])) {
      $open = mp_menu_group_active($group, $active_key);
      $btn_cls = $open ? 'active' : '';
      $cont_cls = $open ? 'menu-open' : '';
      echo '<div class="dropdown-btn ' . $btn_cls . '"><i class="fa ' . $group['icon'] . '"></i> ' . $group['label'] . ' <i class="fa fa-caret-down"></i></div>' . "\n";
      echo '<div class="dropdown-container ' . $cont_cls . '">' . "\n";
      mp_menu_render_items($group['items'], $active_key, $is_billing, $billing_tab);
      echo '</div>' . "\n";
    } else {
      mp_menu_render_items($group['items'], $active_key, $is_billing, $billing_tab);
    }
  }
}

// Nilai awal (dipakai juga bila sesi tidak ada — halaman tetap me-render
// seperti sebelumnya, pengalihan login sudah dikirim lewat header).
$MP_MENU = array();
$mp_active_key = '';
$mpage = '';
$mp_is_billing = false;
$mp_billing_tab = '';
$mp_sidebar_title = '';

if (!isset($_SESSION["mikhmon"])) {
  header("Location:../admin.php?id=login");
} else {

  include ('./include/version.php');

  $btnmenuactive = "font-weight: bold;background-color: #f9f9f9; color: #000000";

  // --- Definisi menu berbasis data: grup + item (key, label, icon, url).
  // 'cls': 'menu' = tautan biasa (class="menu ..."), 'bare' = tautan di
  // dalam dropdown (class hanya "active"/kosong, seperti menu lama),
  // '' = tanpa kelas aktif (tautan Reboot/Shutdown, seperti menu lama).
  // 'tab': hanya untuk tab Billing — aturan aktifnya memakai $_GET['tab'].
  // URL disalin persis dari menu lama. Dua pengecualian yang disengaja:
  //  - Dasbor memakai tautan biasa ./?session=... (bukan tautan .connect
  //    cabang admin lama — pendaratan login sudah langsung ke sana, dan
  //    index.php menyambung ke router di tiap muat halaman).
  //  - Tentang memakai ./admin.php?id=about (bukan ./?hotspot=about&...)
  //    agar tetap bisa dibuka dari konteks admin tanpa sesi router.
  // Unggah Logo / Ubah Templat memakai rute index.php (.?hotspot=...)
  // seperti cabang router lama; rute admin.php (id=uplogo/id=editor)
  // tetap hidup dan memetakan ke item yang sama (lihat mp_menu_active).
  $MP_MENU = array(
    array('items' => array(
      array('key' => 'home', 'label' => $_dashboard, 'icon' => 'fa-dashboard', 'url' => './?session=' . $session, 'cls' => 'menu'),
    )),
    array('label' => 'Hotspot', 'icon' => 'fa-wifi', 'items' => array(
      array('key' => 'users', 'label' => $_users, 'icon' => 'fa-users', 'children' => array(
        array('key' => 'users-list', 'label' => $_user_list, 'icon' => 'fa-list', 'url' => './?hotspot=users&profile=all&session=' . $session, 'cls' => 'bare'),
        array('key' => 'add-user', 'label' => $_add_user, 'icon' => 'fa-user-plus', 'url' => './?hotspot-user=add&session=' . $session, 'cls' => 'bare'),
        array('key' => 'generate-user', 'label' => $_generate, 'icon' => 'fa-user-plus', 'url' => './?hotspot-user=generate&session=' . $session, 'cls' => 'bare'),
      )),
      array('key' => 'profiles', 'label' => $_user_profile, 'icon' => 'fa-pie-chart', 'children' => array(
        array('key' => 'profiles-list', 'label' => $_user_profile_list, 'icon' => 'fa-list', 'url' => './?hotspot=user-profiles&session=' . $session, 'cls' => 'bare'),
        array('key' => 'add-profile', 'label' => $_add_user_profile, 'icon' => 'fa-plus-square', 'url' => './?user-profile=add&session=' . $session, 'cls' => 'bare'),
      )),
      array('key' => 'active', 'label' => $_hotspot_active, 'icon' => 'fa-wifi', 'url' => './?hotspot=active&session=' . $session, 'cls' => 'menu'),
      array('key' => 'hosts', 'label' => $_hosts, 'icon' => 'fa-laptop', 'url' => './?hotspot=hosts&session=' . $session, 'cls' => 'menu'),
      array('key' => 'ipbinding', 'label' => $_ip_bindings, 'icon' => 'fa-address-book', 'url' => './?hotspot=ipbinding&session=' . $session, 'cls' => 'menu'),
      array('key' => 'cookies', 'label' => $_hotspot_cookies, 'icon' => 'fa-hourglass', 'url' => './?hotspot=cookies&session=' . $session, 'cls' => 'menu'),
    )),
    array('items' => array(
      array('key' => 'quickprint', 'label' => $_quick_print, 'icon' => 'fa-print', 'url' => './?hotspot=quick-print&session=' . $session, 'cls' => 'menu'),
    )),
    array('items' => array(
      array('key' => 'vouchers', 'label' => $_vouchers, 'icon' => 'fa-ticket', 'url' => './?hotspot=users-by-profile&session=' . $session, 'cls' => 'menu'),
    )),
    array('label' => $_log, 'icon' => 'fa-align-justify', 'items' => array(
      array('key' => 'hotspot-log', 'label' => $_hotspot_log, 'icon' => 'fa-wifi', 'url' => './?hotspot=log&session=' . $session, 'cls' => 'bare'),
      array('key' => 'user-log', 'label' => $_user_log, 'icon' => 'fa-users', 'url' => './?report=userlog&idbl=' . strtolower(date("M")) . date("Y") . '&session=' . $session, 'cls' => 'bare'),
    )),
    array('label' => $_system, 'icon' => 'fa-gear', 'items' => array(
      array('key' => 'scheduler', 'label' => $_system_scheduler, 'icon' => 'fa-clock-o', 'url' => './?system=scheduler&session=' . $session, 'cls' => 'bare'),
      array('key' => 'reboot', 'label' => $_system_reboot, 'icon' => 'fa-power-off', 'url' => './admin.php?id=reboot&session=' . $session, 'cls' => ''),
      array('key' => 'shutdown', 'label' => $_system_off, 'icon' => 'fa-power-off', 'url' => './admin.php?id=shutdown&session=' . $session, 'cls' => ''),
    )),
    array('items' => array(
      array('key' => 'dhcp', 'label' => $_dhcp_leases, 'icon' => 'fa-sitemap', 'url' => './?hotspot=dhcp-leases&session=' . $session, 'cls' => 'menu'),
    )),
    array('items' => array(
      array('key' => 'traffic', 'label' => $_traffic_monitor, 'icon' => 'fa-area-chart', 'url' => './?interface=traffic-monitor&session=' . $session, 'cls' => 'menu'),
    )),
    array('items' => array(
      array('key' => 'selling', 'label' => $_report, 'icon' => 'fa-money', 'url' => './?report=selling&idbl=' . strtolower(date("M")) . date("Y") . '&session=' . $session, 'cls' => 'menu'),
    )),
    // MikhPay Billing — hotfix regresi GoPay 2026-12-10: grup ini wajib
    // ada di sidebar (dulu hanya di cabang admin; login yang mendarat di
    // dasbor router tidak bisa mencapai GoPay Merchant). Kini satu definisi
    // untuk semua konteks, dengan ketujuh tab yang sama persis.
    array('key' => 'billing', 'label' => 'MikhPay Billing', 'icon' => 'fa-credit-card', 'items' => array(
      array('key' => 'tab-pending', 'tab' => 'tab-pending', 'label' => ($langid == 'id') ? 'Antrean Tertunda' : 'Pending Queue', 'icon' => 'fa-clock-o', 'url' => './admin.php?id=pending-transactions&tab=tab-pending', 'cls' => 'bare'),
      array('key' => 'tab-analytics', 'tab' => 'tab-analytics', 'label' => ($langid == 'id') ? 'Analitik Penjualan' : 'Sales Analytics', 'icon' => 'fa-line-chart', 'url' => './admin.php?id=pending-transactions&tab=tab-analytics', 'cls' => 'bare'),
      array('key' => 'tab-history', 'tab' => 'tab-history', 'label' => ($langid == 'id') ? 'Riwayat Transaksi' : 'Transaction History', 'icon' => 'fa-history', 'url' => './admin.php?id=pending-transactions&tab=tab-history', 'cls' => 'bare'),
      array('key' => 'tab-logs', 'tab' => 'tab-logs', 'label' => 'Log Aktivitas', 'icon' => 'fa-terminal', 'url' => './admin.php?id=pending-transactions&tab=tab-logs', 'cls' => 'bare'),
      array('key' => 'tab-gopay', 'tab' => 'tab-gopay', 'label' => 'GoPay Merchant', 'icon' => 'fa-qrcode', 'url' => './admin.php?id=pending-transactions&tab=tab-gopay', 'cls' => 'bare'),
      array('key' => 'tab-android', 'tab' => 'tab-android', 'label' => 'Aplikasi Android', 'icon' => 'fa-android', 'url' => './admin.php?id=pending-transactions&tab=tab-android', 'cls' => 'bare'),
      array('key' => 'tab-settings', 'tab' => 'tab-settings', 'label' => ($langid == 'id') ? 'Pengaturan & Backup' : 'Settings & Backup', 'icon' => 'fa-sliders', 'url' => './admin.php?id=pending-transactions&tab=tab-settings', 'cls' => 'bare'),
    )),
    array('label' => $_settings, 'icon' => 'fa-gear', 'items' => array(
      array('key' => 'session-settings', 'label' => $_session_settings, 'icon' => 'fa-gear', 'url' => './admin.php?id=settings&session=' . $session, 'cls' => 'menu'),
      array('key' => 'admin-settings', 'label' => $_admin_settings, 'icon' => 'fa-gear', 'url' => './admin.php?id=sessions', 'cls' => 'menu'),
      array('key' => 'uplogo', 'label' => $_upload_logo, 'icon' => 'fa-upload', 'url' => './?hotspot=uplogo&session=' . $session, 'cls' => 'menu'),
      array('key' => 'template-editor', 'label' => $_template_editor, 'icon' => 'fa-edit', 'url' => './?hotspot=template-editor&template=default&session=' . $session, 'cls' => 'menu'),
    )),
    array('items' => array(
      array('key' => 'add-router', 'label' => $_add_router, 'icon' => 'fa-plus', 'url' => './admin.php?id=settings&router=new-' . rand(1111, 9999), 'cls' => 'menu'),
    )),
    array('items' => array(
      array('key' => 'portal', 'label' => ($langid == 'id') ? 'Lihat Portal Voucher' : 'Customer Portal', 'icon' => 'fa-external-link', 'url' => './index.php?portal=1' . (!empty($session) ? '&session=' . urlencode($session) : ''), 'cls' => 'menu', 'target' => '_blank'),
    )),
    array('items' => array(
      array('key' => 'about', 'label' => $_about, 'icon' => 'fa-info-circle', 'url' => './admin.php?id=about', 'cls' => 'menu'),
    )),
  );

  // --- Konteks untuk mp_menu_active(): variabel pemanggil (isset = aman
  // di kedua konteks: index.php tidak mendefinisikan $id/$router, dan
  // admin.php tidak mendefinisikan $hotspot/$report/dst).
  $mp_ctx = array(
    'hotspot' => isset($hotspot) ? $hotspot : '',
    'hotspotuser' => isset($hotspotuser) ? $hotspotuser : '',
    'userbyname' => isset($userbyname) ? $userbyname : '',
    'userbyprofile' => isset($userbyprofile) ? $userbyprofile : '',
    'userprofile' => isset($userprofile) ? $userprofile : '',
    'userprofilebyname' => isset($userprofilebyname) ? $userprofilebyname : '',
    'removeuseractive' => isset($removeuseractive) ? $removeuseractive : '',
    'removehost' => isset($removehost) ? $removehost : '',
    'removecookie' => isset($removecookie) ? $removecookie : '',
    'removeipbinding' => isset($removeipbinding) ? $removeipbinding : '',
    'removehotspotuser' => isset($removehotspotuser) ? $removehotspotuser : '',
    'removehotspotusers' => isset($removehotspotusers) ? $removehotspotusers : '',
    'removehotspotuserbycomment' => isset($removehotspotuserbycomment) ? $removehotspotuserbycomment : '',
    'enablehotspotuser' => isset($enablehotspotuser) ? $enablehotspotuser : '',
    'disablehotspotuser' => isset($disablehotspotuser) ? $disablehotspotuser : '',
    'enableipbinding' => isset($enableipbinding) ? $enableipbinding : '',
    'disableipbinding' => isset($disableipbinding) ? $disableipbinding : '',
    'resethotspotuser' => isset($resethotspotuser) ? $resethotspotuser : '',
    'enablesch' => isset($enablesch) ? $enablesch : '',
    'disablesch' => isset($disablesch) ? $disablesch : '',
    'removesch' => isset($removesch) ? $removesch : '',
    'enablesecr' => isset($enablesecr) ? $enablesecr : '',
    'disablesecr' => isset($disablesecr) ? $disablesecr : '',
    'removesecr' => isset($removesecr) ? $removesecr : '',
    'secretbyname' => isset($secretbyname) ? $secretbyname : '',
    'removepprofile' => isset($removepprofile) ? $removepprofile : '',
    'removepactive' => isset($removepactive) ? $removepactive : '',
    'ppp' => isset($ppp) ? $ppp : '',
    'sys' => isset($sys) ? $sys : '',
    'report' => isset($report) ? $report : '',
    'minterface' => isset($minterface) ? $minterface : '',
    'id' => isset($id) ? $id : '',
    'router' => isset($router) ? $router : '',
    'session' => isset($session) ? $session : '',
    'url' => isset($url) ? $url : '',
  );

  $mp_active_key = mp_menu_active($mp_ctx);

  // --- Judul halaman di navbar (#cpage): sama seperti rantai lama.
  // Kunci tanpa item menu (ppp-*) tetap mengatur judul, tanpa highlight.
  $mp_titles = array(
    'home' => $_dashboard,
    'quickprint' => $_quick_print,
    'users-list' => $_users,
    'add-user' => $_users,
    'generate-user' => $_users,
    'users' => $_users,
    'profiles-list' => $_user_profile,
    'add-profile' => $_user_profile,
    'profiles' => $_user_profile,
    'active' => $_hotspot_active,
    'hosts' => $_hosts,
    'dhcp' => $_dhcp_leases,
    'traffic' => $_traffic_monitor,
    'ipbinding' => $_ip_bindings,
    'template-editor' => $_template_editor,
    'uplogo' => $_upload_logo,
    'cookies' => $_hotspot_cookies,
    'hotspot-log' => $_hotspot_log,
    'user-log' => $_user_log,
    'ppp-secrets' => $_ppp_secrets,
    'ppp-profiles' => $_ppp_profiles,
    'ppp-active' => $_ppp_active,
    'scheduler' => $_system_scheduler,
    'selling' => $_report,
    'vouchers' => $_vouchers,
    'about' => $_about,
    'admin-settings' => $_admin_settings,
    'add-router' => $_add_router,
    'session-settings' => $_session_settings,
    'billing' => 'MikhPay Billing',
  );
  $mpage = isset($mp_titles[$mp_active_key]) ? $mp_titles[$mp_active_key] : '';

  // --- Konteks Billing untuk aturan aktif tab.
  $mp_is_billing = ($mp_active_key === 'billing');
  $mp_billing_tab = isset($_GET['tab']) ? $_GET['tab'] : '';

  // --- Judul header sidebar: identitas router bila ada, bila tidak nama
  // sesi (konteks admin); kosong bila keduanya kosong (mis. daftar sesi)
  // sehingga header tidak tampil — seperti cabang admin lama.
  // Sengaja TANPA id="MikhmonSession": id itu dipakai trafficmonitor.php
  // untuk membaca <option> pemilih sesi di navbar; duplikat id di <h3>
  // akan merusaknya.
  $mp_sidebar_title = '';
  if (!empty($identity)) {
    $mp_sidebar_title = $identity;
  } elseif (!empty($session)) {
    $mp_sidebar_title = $session;
  }
}

if($idleto != "disable"){
  $didleto = 'display:block;';
}else{
  $didleto = 'display:none;';
}
?>
<span style="display:none;" id="idto"><?= $idleto ;?></span>

<div id="navbar" class="navbar">
  <div class="navbar-left">
    <a id="brand" class="text-center" href="./?session=<?= $session; ?>">MikhPay</a>

<a id="openNav" class="navbar-hover" href="javascript:void(0)"><i class="fa fa-bars"></i></a>
<a id="closeNav" class="navbar-hover" href="javascript:void(0)"><i class="fa fa-bars"></i></a>
<a id="cpage" class="navbar-left" href="javascript:void(0)"><?= $mpage; ?></a>
</div>
 <div class="navbar-right">
  <a title="Idle Timeout" style="<?= $didleto; ?>"><span style="width:70px;" class="pd-5 radius-3"><i class="fa fa-clock-o mr-1"></i>  <span class="mr-1" id="timer"></span></span></a>
  <a href="javascript:void(0)" title="Toggle Theme" class="theme-toggle-btn navbar-hover" style="float: right; padding: 14px 16px; color: #f2f2f2; display: inline-block; text-align: center; transition: 0.3s;">
    <i class="fa <?= ($theme === 'dark') ? 'fa-sun-o' : 'fa-moon-o' ?>" style="font-size: 16px;"></i>
  </a>
  <select class="connect optfa ses text-right mr-t-10 pd-5">
    <option id="MikhmonSession" value="<?= $session; ?>"><?= !empty($hotspotname) ? $hotspotname : 'Pilih Router'; ?></option>
      <?php
      if (isset($data) && is_array($data)) {
        foreach (array_keys($data) as $sesname) {
          if ($sesname == "" || $sesname == "mikhmon") {
            continue;
          }
          if ($sesname == $session) {
            echo '<option value="' . $sesname . '">'.$sesname. ' &#x2666;</option>';
          } else {
            echo '<option value="' . $sesname . '">'.$sesname. '</option>';
          }
        }
      }
      ?>

  </select>
  <select class="slang ses text-right mr-t-10 pd-5">
    <option> <?= $language ?></option>
    <?php
      $fileList = glob('lang/*');
      foreach($fileList as $filename){
        if(is_file($filename)){
          $filename = substr(explode("/",$filename)[1],0,-4);
          if($filename == "isocodelang"){}else{
            // B-S1 (v3.2.27): $url dari REQUEST_URI — escape untuk atribut HTML.
            echo '<option value="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'&setlang=' . $filename . '">'. $isocodelang[$filename]. '</option>';
         }
        }
      }
    ?>
  </select>
  <?php $mp_logout_url = (isset($id) && $id !== '') ? './admin.php?id=logout' : './?hotspot=logout&session=' . (isset($session) ? $session : ''); ?>
  <a id="logout" href="<?= $mp_logout_url; ?>" ><i class="fa fa-sign-out mr-1"></i> <?= $_logout ?></a>
</div>
</div>

<div id="sidenav" class="sidenav">
<?php if ($mp_sidebar_title !== '') { ?>
  <div class="menu text-center align-middle card-header" style="border-radius:0;"><h3><?= $mp_sidebar_title; ?></h3></div>
<?php } ?>
<?php mp_menu_render_sidebar($MP_MENU, $mp_active_key, $mp_is_billing, $mp_billing_tab); ?>
<?php /* Fase 5 (v3.2.21): wadah perkakas drawer HP — kosong di desktop
   (JS js/mikhmon.js memindahkan ke sini, hanya ≤768px, pemilih sesi
   router + pemilih bahasa + idle timer dari navbar; tanpa node di
   dalamnya div ini tingginya nol sehingga desktop tidak berubah). */ ?>
<div id="mpDrawerTools"></div>
<?php /* v3.2.38: blok bawah sidebar (mockup dashboard disetujui ilham) —
   tombol Mode gelap/terang memakai mekanisme tema yang sama
   (.theme-toggle-btn -> stheme), kartu status Token GoPay dari
   AppSettings (tanpa nilai token), dan tautan Admin. Menempel di
   dasar sidebar hijau yang los sampai bawah (CSS .mp-sidebar-bottom). */
$mp_gopay_token_state = 'off';
if (class_exists('App\\Models\\AppSettings')) {
  $mp_settings = new \App\Models\AppSettings();
  if ((string)$mp_settings->get('gopay_access_token', '') !== '') {
    $mp_gopay_token_state = ($mp_settings->get('gopay_token_status', 'active') === 'expired') ? 'expired' : 'active';
  }
}
?>
<div class="mp-sidebar-bottom">
  <a href="javascript:void(0)" class="theme-toggle-btn mp-sidebar-theme" title="<?= ($theme === 'dark') ? $_light_mode : $_dark_mode ?>">
    <i class="fa <?= ($theme === 'dark') ? 'fa-sun-o' : 'fa-moon-o' ?>"></i>
    <span><?= ($theme === 'dark') ? $_light_mode : $_dark_mode ?></span>
  </a>
  <a class="mp-sidebar-gopay" href="./admin.php?id=pending-transactions&tab=tab-gopay">
    <span class="mp-sidebar-gopay-label"><i class="fa fa-credit-card"></i> <?= $_gopay_token ?></span>
    <span class="mp-status-badge <?= $mp_gopay_token_state === 'active' ? 'is-ok' : ($mp_gopay_token_state === 'expired' ? 'is-bad' : 'is-off') ?>"><?= $mp_gopay_token_state === 'active' ? $_status_active : ($mp_gopay_token_state === 'expired' ? $_expired : $_not_connected) ?></span>
  </a>
  <a class="mp-sidebar-admin" href="./admin.php?id=sessions">
    <i class="fa fa-user-circle-o"></i>
    <span><?= $_admin ?></span>
  </a>
</div>
</div>
<?php /* Fase 5 (v3.2.21): scrim penutup drawer — klik menutup drawer;
   hanya tampil saat body.mp-nav-open di ≤768px (CSS). */ ?>
<div id="mpNavScrim"></div>

<script>
$(document).ready(function(){
  // Tombol Connect di halaman (span.connect di Pengaturan Sesi / daftar
  // sesi) dan tautan a.connect — dulu diikat $(".connect").click di cabang
  // admin. Selector dipersempit ke a/span supaya <select> pemilih sesi
  // (juga class "connect") tidak ikut memicu connect('') saat diklik.
  $("a.connect, span.connect").click(function(){
    notify("<?= $_connecting ?>");
    connect(this.id)
  });
  // Pemilih sesi router di navbar — dulu diikat $(".connect").change di
  // cabang router; dipersempit ke select.connect dengan alasan yang sama.
  $("select.connect").change(function(){
    notify("<?= $_connecting ?>");
    connect(this.value)
  });
  $(".theme-toggle-btn").click(function(){
    var targetTheme = "<?= ($theme === 'dark') ? 'light' : 'dark' ?>";
    // B-S1 (v3.2.27): $url dari REQUEST_URI — json_encode HEX supaya tidak
    // memecah string JS.
    var targetUrl = <?= json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> + "&set-theme=" + targetTheme;
    notify("<?= $_loading_theme ?>");
    stheme(targetUrl);
  });
  $(".slang").change(function(){
    notify("<?= $_loading ?>");
    stheme(this.value)
  });
});
</script>
<div id="notify"><div class="message"></div></div>
<div id="temp"></div>

<div id="main">
<div id="loading" class="lds-dual-ring"></div>
<?php if($hotspot == 'template-editor' || $id == 'editor'){
echo '<div class="main-container">';
}else{
  echo '<div class="main-container" style="display:none">';
}
?>
