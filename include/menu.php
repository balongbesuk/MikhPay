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
    // v3.2.54: halaman detail pengguna menyalakan daun Daftar Pengguna
    // (dulu kunci grup 'users', tidak ada daun yang menyala).
    return 'users-list';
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
    // v3.2.54: detail profil menyalakan daun Daftar Profil.
    return 'profiles-list';
  } elseif ($c['hotspot'] == "users-by-profile") {
    return 'vouchers';
  } elseif ($c['userbyname'] != "") {
    return 'users-list';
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
  } elseif ($c['id'] == "reboot") {
    return 'reboot';
  } elseif ($c['id'] == "shutdown") {
    return 'shutdown';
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
// tab aktif bila $_GET['tab'] cocok; tanpa tab, tab Pending yang aktif
// — sama seperti menu lama. v3.2.54: tab-tab itu kini tersebar di grup
// Pembayaran/Laporan/Log, dan Token GoPay/Aplikasi Android adalah daun
// biasa di Pembayaran dengan aturan tab yang sama.)
function mp_menu_leaf_active($item, $active_key, $is_billing, $billing_tab) {
  if (isset($item['tab'])) {
    if (!$is_billing) return false;
    if ($item['tab'] === 'tab-pending') {
      return ($billing_tab === 'tab-pending' || $billing_tab === '');
    }
    return ($billing_tab === $item['tab']);
  }
  if (isset($item['key']) && $item['key'] === 'android-app') {
    return ($is_billing && $billing_tab === 'tab-android');
  }
  if (isset($item['key']) && $item['key'] === 'gopay-token') {
    return ($is_billing && $billing_tab === 'tab-gopay');
  }
  return (isset($item['key']) && $item['key'] === $active_key);
}

// --- Apakah ada daun aktif di dalam $items (termasuk anak bertingkat)?
// Dipakai untuk membuka otomatis grup halaman aktif (akordeon) dan
// penanda halus kepala grup — termasuk daun tab Billing.
function mp_menu_items_have_active($items, $active_key, $is_billing, $billing_tab) {
  if (!is_array($items)) return false;
  foreach ($items as $item) {
    if (!empty($item['children'])) {
      if (mp_menu_items_have_active($item['children'], $active_key, $is_billing, $billing_tab)) return true;
    } elseif (mp_menu_leaf_active($item, $active_key, $is_billing, $billing_tab)) {
      return true;
    }
  }
  return false;
}

// --- Apakah satu grup dropdown berisi halaman aktif?
function mp_menu_group_active($group, $active_key, $is_billing, $billing_tab) {
  return mp_menu_items_have_active(isset($group['items']) ? $group['items'] : array(), $active_key, $is_billing, $billing_tab);
}

// --- Render satu daftar item (dipakai untuk grup datar maupun isi dropdown).
// v3.2.54: hanya daun aktif yang hijau terang (kelas active); kepala grup
// cukup penanda halus mp-group-active + mp-open bila terbuka. Akordeon
// satu grup terbuka ditegakkan js/mikhmon.js; di sini hanya grup halaman
// aktif yang ter-render terbuka.
function mp_menu_render_items($items, $active_key, $is_billing, $billing_tab) {
  foreach ($items as $item) {
    if (!empty($item['children'])) {
      $has_active = mp_menu_items_have_active($item['children'], $active_key, $is_billing, $billing_tab);
      $open = $has_active;
      $btn_cls = trim(($open ? 'mp-open ' : '') . ($has_active ? 'mp-group-active' : ''));
      $cont_cls = $open ? 'menu-open' : '';
      $badge = (!empty($item['badge'])) ? '<span class="mp-menu-badge">' . (int)$item['badge'] . '</span>' : '';
      echo '<div class="dropdown-btn ' . $btn_cls . '" role="button" tabindex="0" aria-expanded="' . ($open ? 'true' : 'false') . '"><i class="fa ' . $item['icon'] . '"></i><span class="mp-menu-label">' . $item['label'] . '</span>' . $badge . '<i class="fa fa-caret-down"></i></div>' . "\n";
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
      // Zona bahaya (Reboot/Shutdown): terpisah visual, perilaku sama.
      if (!empty($item['danger'])) {
        $cls = trim($cls . ' mp-menu-danger' . (!empty($item['danger_start']) ? ' mp-danger-start' : ''));
      }
      $badge = (!empty($item['badge'])) ? '<span class="mp-menu-badge">' . (int)$item['badge'] . '</span>' : '';
      // Badge status (Token GoPay): keadaan + label dari definisi menu,
      // tanpa nilai token.
      if (!empty($item['status_label'])) {
        $status_cls = ($item['status_state'] === 'active') ? 'is-ok' : (($item['status_state'] === 'expired') ? 'is-bad' : 'is-off');
        $badge .= '<span class="mp-status-badge ' . $status_cls . '">' . $item['status_label'] . '</span>';
      }
      echo '<a href="' . $item['url'] . '"' . $target . ' class="' . $cls . '"><i class="fa ' . $item['icon'] . '"></i><span class="mp-menu-label">' . $item['label'] . '</span>' . $badge . '</a>' . "\n";
    }
  }
}

// --- Render seluruh sidebar dari $MP_MENU.
function mp_menu_render_sidebar($groups, $active_key, $is_billing, $billing_tab) {
  if (!is_array($groups)) return;
  foreach ($groups as $group) {
    if (!empty($group['section'])) {
      echo '<div class="mp-menu-section">' . $group['section'] . '</div>' . "\n";
    }
    if (isset($group['label'])) {
      $open = mp_menu_group_active($group, $active_key, $is_billing, $billing_tab);
      $btn_cls = trim(($open ? 'mp-open ' : '') . ($open ? 'mp-group-active' : ''));
      $cont_cls = $open ? 'menu-open' : '';
      echo '<div class="dropdown-btn ' . $btn_cls . '" role="button" tabindex="0" aria-expanded="' . ($open ? 'true' : 'false') . '"><i class="fa ' . $group['icon'] . '"></i><span class="mp-menu-label">' . $group['label'] . '</span><i class="fa fa-caret-down"></i></div>' . "\n";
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
$mp_pending_count = 0;
$mp_gopay_token_state = 'off';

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
  // Antrean tertunda untuk badge Pembayaran/Antrean + navigasi bawah HP:
  // kriteria sama seperti dashboard/home.php & pending_transactions.php.
  $mp_pending_count = 0;
  $mp_trans_files = array_merge(glob(__DIR__ . '/../voucher/trans-*.json') ?: array(), glob(__DIR__ . '/../voucher/trans-*.php') ?: array());
  foreach ($mp_trans_files as $mp_trans_file) {
    $mp_trans_content = @file_get_contents($mp_trans_file);
    if ($mp_trans_content === false) continue;
    $mp_trans_data = json_decode(preg_replace('/^<\?php.*?\?>\s*/s', '', $mp_trans_content), true);
    if (!$mp_trans_data) continue;
    $mp_trans_status = isset($mp_trans_data['status']) ? $mp_trans_data['status'] : 'pending';
    $mp_trans_paid_at = isset($mp_trans_data['paid_at']) ? (int)$mp_trans_data['paid_at'] : (isset($mp_trans_data['created_at']) ? (int)$mp_trans_data['created_at'] : filemtime($mp_trans_file));
    if ($mp_trans_status === 'paid_pending_generate' || ($mp_trans_status === 'processing' && (time() - $mp_trans_paid_at) > 60)) {
      $mp_pending_count++;
    }
  }

  // v3.2.54: status Token GoPay dihitung sebelum definisi menu karena
  // daun Token GoPay kini di grup Pembayaran (badge Aktif/Kedaluwarsa/
  // Belum terhubung, tanpa nilai token). Blok sebelum appbar di bawah
  // memakai ulang nilai ini untuk popup avatar (tidak menghitung ulang).
  if (class_exists('App\\Models\\AppSettings')) {
    $mp_settings_menu = new \App\Models\AppSettings();
    if ((string)$mp_settings_menu->get('gopay_access_token', '') !== '') {
      $mp_gopay_token_state = ($mp_settings_menu->get('gopay_token_status', 'active') === 'expired') ? 'expired' : 'active';
    }
  }
  $mp_gopay_status_label = ($mp_gopay_token_state === 'active') ? $_status_active : (($mp_gopay_token_state === 'expired') ? $_expired : $_not_connected);

  // v3.2.54: restruktur menu disetujui pemilik sesudah cek desktop.
  // SEMUA 32 tujuan daun lama tetap ada persis (URL tidak berubah),
  // hanya pengelompokan + beberapa label yang berubah:
  //  MENU: Dashboard; Voucher (Voucher per Profil/Buat/Cetak Cepat);
  //  Pengguna Hotspot (Daftar/Tambah/Pengguna Aktif); Profil
  //  (Daftar/Tambah Profil).
  //  SISTEM: Pembayaran (Antrean Tertunda/Aplikasi Android/Token
  //  GoPay/Pengaturan & Cadangan); Laporan (Laporan Penjualan
  //  Voucher/Analitik/Riwayat); Jaringan (Monitor Lalu Lintas/Host/
  //  Ikatan IP/Kuki/Sewa DHCP); Log (Log Hotspot/Log Pengguna/Log
  //  Aktivitas Pembayaran); Pengaturan (Pengaturan Sesi/Tambah
  //  Router/Penjadwal/Unggah Logo/Editor Template/Portal
  //  Pelanggan/Tentang, lalu Reboot + Shutdown zona bahaya).
  // Token GoPay pindah dari blok bawah sidebar ke Pembayaran, jadi
  // daun menu kini 33 (32 lama + Token GoPay yang memang sudah ada
  // sebagai tujuan blok bawah); total tujuan sidebar tidak berubah
  // dan tidak ada duplikat. Badge antrean tampil di kepala grup
  // Pembayaran (terlihat saat grup tertutup) dan di daun Antrean.
  // Ikon tiap grup berbeda (gerigi hanya Pengaturan).
  $MP_MENU = array(
    array('section' => $_menu_label, 'items' => array(
      array('key' => 'home', 'label' => $_dashboard, 'icon' => 'fa-th-large', 'url' => './?session=' . $session, 'cls' => 'menu'),
      array('key' => 'voucher-group', 'label' => $_vouchers, 'icon' => 'fa-ticket', 'children' => array(
        array('key' => 'vouchers', 'label' => $_voucher_by_profile, 'icon' => 'fa-ticket', 'url' => './?hotspot=users-by-profile&session=' . $session, 'cls' => 'bare'),
        array('key' => 'generate-user', 'label' => $_create_voucher, 'icon' => 'fa-plus-square', 'url' => './?hotspot-user=generate&session=' . $session, 'cls' => 'bare'),
        array('key' => 'quickprint', 'label' => $_quick_print, 'icon' => 'fa-print', 'url' => './?hotspot=quick-print&session=' . $session, 'cls' => 'bare'),
      )),
      array('key' => 'users-group', 'label' => $_hotspot_users, 'icon' => 'fa-users', 'children' => array(
        array('key' => 'users-list', 'label' => $_user_list, 'icon' => 'fa-list', 'url' => './?hotspot=users&profile=all&session=' . $session, 'cls' => 'bare'),
        array('key' => 'add-user', 'label' => $_add_user, 'icon' => 'fa-user-plus', 'url' => './?hotspot-user=add&session=' . $session, 'cls' => 'bare'),
        array('key' => 'active', 'label' => $_hotspot_active, 'icon' => 'fa-wifi', 'url' => './?hotspot=active&session=' . $session, 'cls' => 'bare'),
      )),
      array('key' => 'profiles-group', 'label' => $_profile, 'icon' => 'fa-cube', 'children' => array(
        array('key' => 'profiles-list', 'label' => $_user_profile_list, 'icon' => 'fa-list', 'url' => './?hotspot=user-profiles&session=' . $session, 'cls' => 'bare'),
        array('key' => 'add-profile', 'label' => $_add_user_profile, 'icon' => 'fa-plus-square', 'url' => './?user-profile=add&session=' . $session, 'cls' => 'bare'),
      )),
    )),
    array('section' => $_system, 'items' => array(
      array('key' => 'payment-group', 'label' => $_menu_payment, 'icon' => 'fa-credit-card', 'badge' => $mp_pending_count, 'children' => array(
        array('key' => 'tab-pending', 'tab' => 'tab-pending', 'label' => $_pending_queue, 'icon' => 'fa-clock-o', 'url' => './admin.php?id=pending-transactions&tab=tab-pending', 'cls' => 'bare', 'badge' => $mp_pending_count),
        array('key' => 'android-app', 'label' => $_android_app, 'icon' => 'fa-mobile', 'url' => './admin.php?id=pending-transactions&tab=tab-android', 'cls' => 'bare'),
        array('key' => 'gopay-token', 'label' => $_gopay_token, 'icon' => 'fa-key', 'url' => './admin.php?id=pending-transactions&tab=tab-gopay', 'cls' => 'bare', 'status_state' => $mp_gopay_token_state, 'status_label' => $mp_gopay_status_label),
        array('key' => 'tab-settings', 'tab' => 'tab-settings', 'label' => $_settings_backup, 'icon' => 'fa-sliders', 'url' => './admin.php?id=pending-transactions&tab=tab-settings', 'cls' => 'bare'),
      )),
      array('key' => 'reports-group', 'label' => $_menu_reports, 'icon' => 'fa-bar-chart', 'children' => array(
        array('key' => 'selling', 'label' => $_voucher_sales_report, 'icon' => 'fa-shopping-cart', 'url' => './?report=selling&idbl=' . strtolower(date("M")) . date("Y") . '&session=' . $session, 'cls' => 'bare'),
        array('key' => 'tab-analytics', 'tab' => 'tab-analytics', 'label' => $_sales_analytics, 'icon' => 'fa-line-chart', 'url' => './admin.php?id=pending-transactions&tab=tab-analytics', 'cls' => 'bare'),
        array('key' => 'tab-history', 'tab' => 'tab-history', 'label' => $_transaction_history, 'icon' => 'fa-history', 'url' => './admin.php?id=pending-transactions&tab=tab-history', 'cls' => 'bare'),
      )),
      array('key' => 'network-group', 'label' => $_menu_network, 'icon' => 'fa-globe', 'children' => array(
        array('key' => 'traffic', 'label' => $_traffic_monitor, 'icon' => 'fa-area-chart', 'url' => './?interface=traffic-monitor&session=' . $session, 'cls' => 'bare'),
        array('key' => 'hosts', 'label' => $_hosts, 'icon' => 'fa-laptop', 'url' => './?hotspot=hosts&session=' . $session, 'cls' => 'bare'),
        array('key' => 'ipbinding', 'label' => $_ip_bindings, 'icon' => 'fa-address-book', 'url' => './?hotspot=ipbinding&session=' . $session, 'cls' => 'bare'),
        array('key' => 'cookies', 'label' => $_hotspot_cookies, 'icon' => 'fa-hourglass', 'url' => './?hotspot=cookies&session=' . $session, 'cls' => 'bare'),
        array('key' => 'dhcp', 'label' => $_dhcp_leases, 'icon' => 'fa-sitemap', 'url' => './?hotspot=dhcp-leases&session=' . $session, 'cls' => 'bare'),
      )),
      array('key' => 'log-group', 'label' => $_log, 'icon' => 'fa-list-alt', 'children' => array(
        array('key' => 'hotspot-log', 'label' => $_hotspot_log, 'icon' => 'fa-wifi', 'url' => './?hotspot=log&session=' . $session, 'cls' => 'bare'),
        array('key' => 'user-log', 'label' => $_user_log, 'icon' => 'fa-users', 'url' => './?report=userlog&idbl=' . strtolower(date("M")) . date("Y") . '&session=' . $session, 'cls' => 'bare'),
        array('key' => 'tab-logs', 'tab' => 'tab-logs', 'label' => $_payment_activity_log, 'icon' => 'fa-terminal', 'url' => './admin.php?id=pending-transactions&tab=tab-logs', 'cls' => 'bare'),
      )),
      array('key' => 'settings-group', 'label' => $_settings, 'icon' => 'fa-cog', 'children' => array(
        array('key' => 'session-settings', 'label' => $_session_settings, 'icon' => 'fa-server', 'url' => './admin.php?id=settings&session=' . $session, 'cls' => 'bare'),
        array('key' => 'add-router', 'label' => $_add_router, 'icon' => 'fa-plus', 'url' => './admin.php?id=settings&router=new-' . rand(1111, 9999), 'cls' => 'bare'),
        array('key' => 'scheduler', 'label' => $_system_scheduler, 'icon' => 'fa-clock-o', 'url' => './?system=scheduler&session=' . $session, 'cls' => 'bare'),
        array('key' => 'uplogo', 'label' => $_upload_logo, 'icon' => 'fa-upload', 'url' => './?hotspot=uplogo&session=' . $session, 'cls' => 'bare'),
        array('key' => 'template-editor', 'label' => $_template_editor, 'icon' => 'fa-edit', 'url' => './?hotspot=template-editor&template=default&session=' . $session, 'cls' => 'bare'),
        array('key' => 'portal', 'label' => $_customer_portal, 'icon' => 'fa-external-link', 'url' => './index.php?portal=1' . (!empty($session) ? '&session=' . urlencode($session) : ''), 'cls' => 'bare', 'target' => '_blank'),
        array('key' => 'about', 'label' => $_about, 'icon' => 'fa-info-circle', 'url' => './admin.php?id=about', 'cls' => 'bare'),
        array('key' => 'reboot', 'label' => $_system_reboot, 'icon' => 'fa-power-off', 'url' => './admin.php?id=reboot&session=' . $session, 'cls' => '', 'danger' => true, 'danger_start' => true),
        array('key' => 'shutdown', 'label' => $_system_off, 'icon' => 'fa-power-off', 'url' => './admin.php?id=shutdown&session=' . $session, 'cls' => '', 'danger' => true),
      )),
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
    'billing' => $_billing,
    'reboot' => $_system_reboot,
    'shutdown' => $_system_off,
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

<?php /* v3.2.39 shell baru (mockup): TIDAK ada topbar desktop dan TIDAK
   ada bilah merek putih. Sidebar hijau gelap los dari atas sampai bawah
   dengan blok logo di puncaknya; pemilih router/bahasa, idle timer,
   tema, dan logout hidup di blok bawah sidebar (tetap terjangkau di
   desktop maupun drawer HP). #navbar kini hanya kepala aplikasi HP
   (logo + nama + ikon tema + Admin), disembunyikan di desktop (CSS).
   v3.2.40: di HP #sidenav jadi bottom sheet slide-up dari bawah
   (bukan drawer kiri). Kontrak JS dipertahankan: select.connect, select.slang,
   .theme-toggle-btn, #timer, #logout, #sidenav, #mpNavScrim. */ ?>
<?php /* v3.2.49: status Token GoPay + URL logout + opsi pemilih
   router/bahasa dihitung SEKALI di sini dan dipakai bersama oleh popup
   avatar HP (di bawah) dan blok bawah sidebar/bottom sheet — satu
   sumber, perilaku identik. Opsi router versi sidebar membawa
   id="MikhmonSession" (dibaca trafficmonitor.php); versi popup TANPA
   id itu supaya tidak ada ID duplikat di DOM. Pemilih popup memakai
   kelas yang sama persis (select.connect / select.slang) sehingga
   pengikat change yang ada di bawah file ini berlaku untuk keduanya. */
/* v3.2.54: $mp_gopay_token_state sudah dihitung di atas (sebelum
   definisi menu) bila sesi ada; hitung di sini hanya sebagai cadangan
   konteks tanpa sesi. */
if (!isset($_SESSION["mikhmon"]) && class_exists('App\\Models\\AppSettings')) {
  $mp_settings = new \App\Models\AppSettings();
  if ((string)$mp_settings->get('gopay_access_token', '') !== '') {
    $mp_gopay_token_state = ($mp_settings->get('gopay_token_status', 'active') === 'expired') ? 'expired' : 'active';
  }
}
$mp_logout_url = (isset($id) && $id !== '') ? './admin.php?id=logout' : './?hotspot=logout&session=' . (isset($session) ? $session : '');
$mp_router_options_popup = '<option value="' . $session . '">' . (!empty($hotspotname) ? $hotspotname : $_choose_router) . '</option>';
$mp_router_options_sidebar = '<option id="MikhmonSession" value="' . $session . '">' . (!empty($hotspotname) ? $hotspotname : $_choose_router) . '</option>';
if (isset($data) && is_array($data)) {
  foreach (array_keys($data) as $sesname) {
    if ($sesname == "" || $sesname == "mikhmon") {
      continue;
    }
    $mp_router_option = '<option value="' . $sesname . '">' . $sesname . ($sesname == $session ? ' &#x2666;' : '') . '</option>';
    $mp_router_options_popup .= $mp_router_option;
    $mp_router_options_sidebar .= $mp_router_option;
  }
}
/* v3.2.53: daftar nama bahasa WAJIB dimuat di sini. Sebab menu bahasa
   popup kosong live: $isocodelang hanya dimuat admin.php, sedangkan
   halaman dashboard/router (index.php) tidak memuatnya, sehingga opsi
   bahasa ter-render dengan label kosong (error_reporting(0) menyembunyi-
   kan peringatannya) — berlaku untuk popup DAN sidebar/bottom sheet
   karena string opsinya dipakai bersama. */
if (empty($isocodelang) || !is_array($isocodelang)) {
  $mp_isocodelang_file = __DIR__ . '/../lang/isocodelang.php';
  if (is_file($mp_isocodelang_file)) {
    include $mp_isocodelang_file;
  }
}
$mp_lang_options = '<option> ' . $language . '</option>';
$fileList = glob(__DIR__ . '/../lang/*');
foreach ((array)$fileList as $mp_lang_file) {
  if (is_file($mp_lang_file)) {
    $filename = substr(basename($mp_lang_file), 0, -4);
    if ($filename == "isocodelang") {} else {
      $mp_lang_label = (isset($isocodelang[$filename]) && $isocodelang[$filename] !== '') ? $isocodelang[$filename] : $filename;
      $mp_lang_selected = (isset($langid) && $filename === $langid) ? ' selected' : '';
      $mp_lang_options .= '<option value="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '&setlang=' . $filename . '"' . $mp_lang_selected . '>' . htmlspecialchars($mp_lang_label, ENT_QUOTES, 'UTF-8') . '</option>';
    }
  }
}
?>
<div id="navbar" class="navbar mp-appbar">
  <a class="mp-appbar-brand" href="./?session=<?= $session; ?>">
    <span class="mp-logo-mark">M</span>
    <span class="mp-appbar-text"><strong>MikhPay</strong><small><?= $_hotspot_subtitle ?></small></span>
  </a>
  <div class="mp-appbar-actions">
    <a href="javascript:void(0)" title="<?= ($theme === 'dark') ? $_light_mode : $_dark_mode ?>" class="theme-toggle-btn mp-appbar-btn">
      <i class="fa <?= ($theme === 'dark') ? 'fa-sun-o' : 'fa-moon-o' ?>"></i>
    </a>
    <span class="mp-avatar-wrap">
      <a id="mpAvatarBtn" class="mp-appbar-avatar" href="./admin.php?id=sessions" title="<?= $_admin ?>" aria-haspopup="true" aria-expanded="false" aria-controls="mpAvatarMenu">A</a>
    </span>
  </div>
</div>
    <?php /* Popup menu avatar HP (v3.2.49, dipindah keluar appbar
       v3.2.52): ketuk ikon A membuka panel ini (script inline di
       bawah); panel SENGAJA di luar #navbar — CSS hulu mikhmon-ui
       memberi .navbar overflow:hidden dan aturan .navbar kita
       memberi backdrop-filter, yang menjadikan appbar containing
       block bagi keturunan fixed, sehingga panel di dalam appbar
       terpotong habis di bawah tinggi appbar walau handler klik
       dan kelas is-open bekerja (bukti live v3.2.49-v3.2.51).
       Tanpa JS tautan avatar tetap menuju
       Pengaturan Admin seperti sebelumnya. Isinya kontrol yang sama
       dengan blok bawah bottom sheet — pemilih router/bahasa (kelas
       connect/slang yang sama), cermin tampilan idle timer (tanpa
       id="timer" duplikat; nilai disalin dari #timer oleh JS,
       hitung mundur + auto-logout tetap milik #timer/#logout asli),
       kartu status Token GoPay yang sama, Admin (tujuan lama ikon A),
       dan Keluar (tanpa id="logout" duplikat). Tombol Mode
       Gelap/Terang SENGAJA tidak ada di popup (v3.2.53, permintaan
       ilham) — sudah ada ikon bulan/matahari di appbar/navbar;
       sakelar tema di appbar, bottom sheet, dan desktop tetap. */ ?>
    <div id="mpAvatarMenu" class="mp-avatar-menu" role="menu" aria-label="<?= $_admin ?>" hidden>
      <label class="mp-avatar-field">
        <span class="mp-avatar-label"><?= $_router ?></span>
        <select class="connect optfa ses mp-avatar-select" aria-label="<?= $_router ?>"><?= $mp_router_options_popup ?></select>
      </label>
      <label class="mp-avatar-field">
        <span class="mp-avatar-label"><?= $language ?></span>
        <select class="slang ses mp-avatar-select" aria-label="<?= $language ?>"><?= $mp_lang_options ?></select>
      </label>
      <?php if ($idleto != "disable") { ?>
      <div class="mp-avatar-item mp-avatar-idle" title="<?= $_idle_timeout ?>">
        <span class="mp-avatar-item-label"><i class="fa fa-clock-o"></i> <?= $_idle_timeout ?></span>
        <span class="mp-avatar-timer-value"></span>
      </div>
      <?php } ?>
      <a class="mp-avatar-item mp-avatar-gopay<?= ($mp_is_billing && $mp_billing_tab === 'tab-gopay') ? ' active' : '' ?>" href="./admin.php?id=pending-transactions&tab=tab-gopay">
        <span class="mp-avatar-item-label"><i class="fa fa-credit-card"></i> <?= $_gopay_token ?></span>
        <span class="mp-status-badge <?= $mp_gopay_token_state === 'active' ? 'is-ok' : ($mp_gopay_token_state === 'expired' ? 'is-bad' : 'is-off') ?>"><?= $mp_gopay_token_state === 'active' ? $_status_active : ($mp_gopay_token_state === 'expired' ? $_expired : $_not_connected) ?></span>
      </a>
      <a class="mp-avatar-item<?= $mp_active_key === 'admin-settings' ? ' active' : '' ?>" href="./admin.php?id=sessions">
        <i class="fa fa-user-circle-o"></i>
        <span class="mp-menu-label"><?= $_admin ?></span>
      </a>
      <a class="mp-avatar-item mp-avatar-logout" href="<?= $mp_logout_url; ?>">
        <i class="fa fa-sign-out"></i>
        <span class="mp-menu-label"><?= $_logout ?></span>
      </a>
    </div>
<script>
/* Popup menu avatar HP (v3.2.51-v3.2.52): pengikat klik dipasang INLINE tepat
   sesudah markup appbar, bukan di js/mikhmon.js yang dimuat di dasar
   halaman sesudah script hulu (highcharts/mikhmon-ui) — bukti live
   v3.2.49: ikon A berstatus collapsed/haspopup tetapi kliknya
   mengikuti tautan href (navigasi), artinya pengikat di dasar
   halaman tidak pernah terpasang/berjalan live. Di sini elemen
   #mpAvatarBtn/#mpAvatarMenu sudah ada di DOM di atas script ini,
   jadi pengikat pasti terpasang; fase capture + stopPropagation
   memastikan klik tidak ditelan handler lain dan preventDefault
   menghentikan navigasi tautan. Tanpa JS tautan avatar tetap menuju
   Pengaturan Admin. Isi popup, kontrol dipakai ulang, dan cara
   menutupnya sama seperti v3.2.49. v3.2.52: panel #mpAvatarMenu
   dipindah keluar #navbar (lihat komentar markup di atas) karena
   overflow:hidden hulu + backdrop-filter appbar memotong panel
   fixed di dalamnya; penutup klik dokumen kini juga mengecualikan
   klik di dalam panel itu sendiri. */
(function() {
  if (window.__mpAvatarBound) { return; }
  window.__mpAvatarBound = true;
  var mq = window.matchMedia("(max-width: 768px)");
  var btn = document.getElementById("mpAvatarBtn");
  var menu = document.getElementById("mpAvatarMenu");
  if (!btn || !menu) { return; }
  var wrap = btn.parentNode;
  var timerValue = menu.querySelector(".mp-avatar-timer-value");
  var timerMirror = null;
  function mpSyncTimer() {
    var src = document.getElementById("timer");
    if (timerValue && src) { timerValue.textContent = src.textContent; }
  }
  function mpIsAvatarOpen() { return menu.classList.contains("is-open"); }
  function mpCloseAvatar() {
    if (!mpIsAvatarOpen()) { return; }
    menu.classList.remove("is-open");
    menu.hidden = true;
    btn.setAttribute("aria-expanded", "false");
    if (timerMirror !== null) { clearInterval(timerMirror); timerMirror = null; }
  }
  function mpOpenAvatar() {
    menu.hidden = false;
    menu.classList.add("is-open");
    btn.setAttribute("aria-expanded", "true");
    try {
      mpSyncTimer();
      if (timerMirror === null) { timerMirror = setInterval(mpSyncTimer, 500); }
    } catch (err) { /* cermin timer tidak boleh menggagalkan popup */ }
  }
  btn.addEventListener("click", function(e) {
    e.preventDefault();
    e.stopPropagation();
    if (mpIsAvatarOpen()) { mpCloseAvatar(); } else { mpOpenAvatar(); }
  }, true);
  document.addEventListener("click", function(e) {
    if (!mpIsAvatarOpen()) { return; }
    if ((wrap && wrap.contains(e.target)) || menu.contains(e.target)) { return; }
    mpCloseAvatar();
  });
  document.addEventListener("keydown", function(e) {
    if (e.key === "Escape" && mpIsAvatarOpen()) { mpCloseAvatar(); btn.focus(); }
  });
  menu.addEventListener("click", function(e) {
    if (!e.target.closest) { return; }
    var link = e.target.closest("a[href]");
    if (!link || !menu.contains(link)) { return; }
    var href = link.getAttribute("href") || "";
    if ((href !== "" && href !== "javascript:void(0)" && href.charAt(0) !== "#")
        || link.classList.contains("theme-toggle-btn")) {
      mpCloseAvatar();
    }
  });
  menu.addEventListener("change", function(e) {
    if (e.target && e.target.tagName === "SELECT") { mpCloseAvatar(); }
  });
  var moreBtn = document.getElementById("mpBottomMore");
  if (moreBtn) { moreBtn.addEventListener("click", mpCloseAvatar); }
  function mpAvatarOnBreakpoint() { if (!mq.matches) { mpCloseAvatar(); } }
  if (typeof mq.addEventListener === "function") {
    mq.addEventListener("change", mpAvatarOnBreakpoint);
  } else if (typeof mq.addListener === "function") {
    mq.addListener(mpAvatarOnBreakpoint);
  }
  mpSyncTimer();
})();
</script>

<div id="sidenav" class="sidenav">
<?php /* v3.2.40: pegangan seret + tombol tutup bottom sheet HP.
   Disembunyikan di desktop (CSS); di HP jadi area seret ke bawah
   untuk menutup sheet (js/mikhmon.js). */ ?>
  <div class="mp-sheet-grab" id="mpSheetGrab">
    <span class="mp-sheet-handle" aria-hidden="true"></span>
    <button type="button" id="mpSheetClose" class="mp-sheet-close" aria-label="<?= $_close ?>"><i class="fa fa-times"></i></button>
  </div>
  <a class="mp-sidebar-brand" href="./?session=<?= $session; ?>">
    <span class="mp-logo-mark">M</span>
    <span class="mp-sidebar-brand-text"><strong>MikhPay</strong><small><?= $_hotspot_subtitle ?></small></span>
  </a>
<?php if ($mp_sidebar_title !== '') { ?>
  <div class="mp-router-chip"><span class="mp-router-chip-dot"></span><span><?= htmlspecialchars($mp_sidebar_title) ?></span></div>
<?php } ?>
  <nav class="mp-sidebar-nav">
<?php mp_menu_render_sidebar($MP_MENU, $mp_active_key, $mp_is_billing, $mp_billing_tab); ?>
  </nav>
<?php /* Blok bawah sidebar v3.2.54, tidak lengket sejak v3.2.55
   (keputusan ilham "ikut scroll saja": blok ini mengalir sesudah
   menu dan ikut scroll bersama sidebar/bottom sheet, muncul saat
   digeser sampai bawah): pemilih router
   + bahasa BERLABEL, idle timer netral (oranye hanya <1 menit,
   js/mikhmon.js), Mode Gelap/Terang (.theme-toggle-btn -> stheme),
   Akun Admin, dan Keluar terpisah jarak + tint merah. Token GoPay
   pindah ke grup Pembayaran (tidak lagi di sini); popup avatar HP
   tidak berubah isinya. URL logout + opsi pemilih dihitung sekali
   sebelum appbar (v3.2.49, dipakai bersama popup avatar). */ ?>
<div class="mp-sidebar-bottom">
  <div class="mp-sidebar-tools">
    <label class="mp-sidebar-field">
      <span class="mp-sidebar-field-label"><?= $_router ?></span>
      <select class="connect optfa ses mp-sidebar-select" aria-label="<?= $_router ?>"><?= $mp_router_options_sidebar ?></select>
    </label>
    <label class="mp-sidebar-field">
      <span class="mp-sidebar-field-label"><?= $language ?></span>
      <select class="slang ses mp-sidebar-select" aria-label="<?= $language ?>"><?= $mp_lang_options ?></select>
    </label>
    <span class="mp-sidebar-idle" title="<?= $_idle_timeout ?>" style="<?= $didleto; ?>"><i class="fa fa-clock-o"></i> <span id="timer"></span></span>
  </div>
  <a href="javascript:void(0)" class="theme-toggle-btn mp-sidebar-theme" title="<?= ($theme === 'dark') ? $_light_mode : $_dark_mode ?>">
    <i class="fa <?= ($theme === 'dark') ? 'fa-sun-o' : 'fa-moon-o' ?>"></i>
    <span class="mp-menu-label"><?= ($theme === 'dark') ? $_light_mode : $_dark_mode ?></span>
  </a>
  <a class="mp-sidebar-admin<?= $mp_active_key === 'admin-settings' ? ' active' : '' ?>" href="./admin.php?id=sessions">
    <i class="fa fa-user-circle-o"></i>
    <span class="mp-menu-label"><?= $_admin_account ?></span>
  </a>
  <a id="logout" class="mp-sidebar-logout" href="<?= $mp_logout_url; ?>">
    <i class="fa fa-sign-out"></i>
    <span class="mp-menu-label"><?= $_logout ?></span>
  </a>
</div>
</div>
<div id="mpNavScrim"></div>

<?php /* Navigasi bawah HP (mockup): 5 tombol, hanya tampil ≤768px (CSS).
   Lainnya membuka drawer menu lengkap (#sidenav) lewat js/mikhmon.js. */ ?>
<nav class="mp-bottom-nav" aria-label="<?= $_menu_label ?>">
  <a class="mp-bottom-item<?= $mp_active_key === 'home' ? ' is-active' : '' ?>" href="./?session=<?= $session; ?>"><i class="fa fa-th-large"></i><span><?= $_dashboard ?></span></a>
  <a class="mp-bottom-item<?= in_array($mp_active_key, array('vouchers', 'generate-user', 'quickprint'), true) ? ' is-active' : '' ?>" href="./?hotspot=users-by-profile&session=<?= $session; ?>"><i class="fa fa-ticket"></i><span><?= $_vouchers ?></span></a>
  <a class="mp-bottom-item<?= in_array($mp_active_key, array('users-list', 'add-user', 'active'), true) ? ' is-active' : '' ?>" href="./?hotspot=users&profile=all&session=<?= $session; ?>"><i class="fa fa-users"></i><span><?= $_users ?></span></a>
  <a class="mp-bottom-item<?= $mp_active_key === 'selling' ? ' is-active' : '' ?>" href="./?report=selling&idbl=<?= strtolower(date("M")) . date("Y") ?>&session=<?= $session; ?>"><i class="fa fa-shopping-cart"></i><span><?= $_sales ?></span><?php if ($mp_pending_count > 0) { ?><span class="mp-bottom-badge"><?= (int)$mp_pending_count ?></span><?php } ?></a>
  <button type="button" id="mpBottomMore" class="mp-bottom-item<?= (($mp_active_key !== '' && !in_array($mp_active_key, array('home', 'vouchers', 'generate-user', 'quickprint', 'users-list', 'add-user', 'active', 'selling'), true)) || $mp_is_billing) ? ' is-active' : '' ?>" aria-controls="sidenav" aria-expanded="false"><i class="fa fa-ellipsis-h"></i><span><?= $_more ?></span></button>
</nav>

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
