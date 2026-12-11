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

// Antrean tertunda untuk badge aksi Periksa Antrean (v3.2.39) — kriteria
// sama seperti dashboard/home.php.
if (!function_exists('mp_aload_pending_count')) {
  function mp_aload_pending_count() {
    $count = 0;
    $files = array_merge(glob(__DIR__ . '/../voucher/trans-*.json') ?: array(), glob(__DIR__ . '/../voucher/trans-*.php') ?: array());
    foreach ($files as $file) {
      $content = @file_get_contents($file);
      if ($content === false) continue;
      $data = json_decode(preg_replace('/^<\?php.*?\?>\s*/s', '', $content), true);
      if (!$data) continue;
      $status = isset($data['status']) ? $data['status'] : 'pending';
      $paidAt = isset($data['paid_at']) ? (int)$data['paid_at'] : (isset($data['created_at']) ? (int)$data['created_at'] : filemtime($file));
      if ($status === 'paid_pending_generate' || ($status === 'processing' && (time() - $paidAt) > 60)) {
        $count++;
      }
    }
    return $count;
  }
}
if (!isset($_SESSION["mikhmon"])) {
  header("Location:../admin.php?id=login");
} else {
// load session MikroTik
  $session = $_GET['session'];
  $load = $_GET['load'];

// lang
include('../include/lang.php');
include('../lang/'.$langid.'.php');

// load config
  include('../include/config.php');
  include('../include/readcfg.php');

// routeros api
  include_once('../lib/routeros_api.class.php');
  include_once('../lib/formatbytesbites.php');
  $API = new RouterosAPI();
  $API->debug = false;



  if ($load == "sysresource") {

    $connected = $API->connect($iphost, $userhost, decrypt($passwdhost));
    if (!$connected) exit; // safeLoad() will skip empty response

    // Use timezone from session
    $timezone = isset($_SESSION['timezone']) ? $_SESSION['timezone'] : '';
    if (!empty($timezone)) {
      date_default_timezone_set($timezone);
    }

    // get system resource MikroTik
    $getresource = $API->comm("/system/resource/print", array(
      ".proplist" => "uptime,version,free-memory,total-memory,cpu-load,free-hdd-space,total-hdd-space,board-name"
    ));
    $resource = is_array($getresource) ? $getresource[0] : null;

    // get routeboard info
    if (isset($_SESSION[$session.'_routerboard'])) {
      $routerboard = $_SESSION[$session.'_routerboard'];
    } else {
      $getrouterboard = $API->comm("/system/routerboard/print");
      $routerboard = is_array($getrouterboard) ? $getrouterboard[0] : null;
      if (is_array($routerboard)) {
        $_SESSION[$session.'_routerboard'] = $routerboard;
      }
    }

    // Calculate resource percentages & define UI variables
    $board_name = isset($resource['board-name']) ? $resource['board-name'] : '-';
    $model = isset($routerboard['model']) ? $routerboard['model'] : '-';
    $version = isset($resource['version']) ? $resource['version'] : '-';
    $uptime = (isset($resource['uptime']) && !empty($resource['uptime'])) ? formatDTM($resource['uptime']) : '-';
    $time = '-';
    $date = '-';

    $cpu_load = (isset($resource['cpu-load']) && is_numeric($resource['cpu-load'])) ? $resource['cpu-load'] : '-';

    $total_mem = isset($resource['total-memory']) ? $resource['total-memory'] : 1;
    if ($total_mem <= 0) $total_mem = 1;
    $mem_pct = (isset($resource['free-memory']) && isset($resource['total-memory'])) ? round((($total_mem - $resource['free-memory']) / $total_mem) * 100) : '-';
    $free_mem_bytes = isset($resource['free-memory']) ? formatBytes($resource['free-memory'], 1) : '-';
    
    $total_hdd = isset($resource['total-hdd-space']) ? $resource['total-hdd-space'] : 1;
    if ($total_hdd <= 0) $total_hdd = 1;
    $hdd_pct = (isset($resource['free-hdd-space']) && isset($resource['total-hdd-space'])) ? round((($total_hdd - $resource['free-hdd-space']) / $total_hdd) * 100) : '-';
    $free_hdd_bytes = isset($resource['free-hdd-space']) ? formatBytes($resource['free-hdd-space'], 1) : '-';

    ?>
    
    <div id="r_1_inner" style="display: contents;">
      <div class="mp-card mp-router-card" id="mpRouterStatus">
        <div class="mp-card-header mp-router-head">
          <h3><?= $_main_router ?></h3>
          <span class="mp-pill is-ok"><span class="mp-pill-dot"></span><?= $_online ?></span>
        </div>
        <div class="mp-card-body">
          <p class="mp-router-sub"><?= htmlspecialchars($board_name) ?> · <?= htmlspecialchars($model) ?> · v<?= htmlspecialchars($version) ?></p>
          <div class="mp-router-row">
            <span><?= $_active_time ?></span>
            <strong><?= $uptime ?></strong>
          </div>
          <div class="mp-router-row">
            <span>CPU <canvas id="cpuSparkline" width="60" height="14"></canvas></span>
            <span class="mp-router-bar"><span class="mp-router-bar-fill" style="width: <?= is_numeric($cpu_load) ? $cpu_load : 0 ?>%;"></span></span>
            <strong id="cpuVal" data-val="<?= $cpu_load ?>"><?= $cpu_load ?><?= is_numeric($cpu_load) ? '%' : '' ?></strong>
          </div>
          <div class="mp-router-row">
            <span><?= $_memory ?> <canvas id="memorySparkline" width="60" height="14"></canvas></span>
            <span class="mp-router-bar"><span class="mp-router-bar-fill" style="width: <?= is_numeric($mem_pct) ? $mem_pct : 0 ?>%;"></span></span>
            <strong id="memVal" data-val="<?= $mem_pct ?>"><?= $mem_pct ?><?= is_numeric($mem_pct) ? '%' : '' ?></strong>
          </div>
          <div class="mp-router-row">
            <span><?= $_storage_memory ?></span>
            <span class="mp-router-bar"><span class="mp-router-bar-fill is-amber" style="width: <?= is_numeric($hdd_pct) ? $hdd_pct : 0 ?>%;"></span></span>
            <strong><?= $hdd_pct ?><?= is_numeric($hdd_pct) ? '%' : '' ?></strong>
          </div>
          <p class="mp-router-foot"><?= $free_mem_bytes ?> <?= $_free_memory ?> · <?= $free_hdd_bytes ?> <?= $_free_hdd ?></p>
        </div>
      </div>
    </div>

<?php 
} else if ($load == "hotspot") {

  $connected = $API->connect($iphost, $userhost, decrypt($passwdhost));
  if (!$connected) exit; // safeLoad() will skip empty response
  // get & counting hotspot users
  $countallusers = $API->comm("/ip/hotspot/user/print", array("count-only" => ""));
  if (!is_numeric($countallusers)) {
    $countallusers = '-';
    $uunit = "items";
  } elseif ($countallusers < 2) {
    $uunit = "item";
  } else {
    $uunit = "items";
  }

  // get & counting hotspot active
  $counthotspotactive = $API->comm("/ip/hotspot/active/print", array("count-only" => ""));
  if (!is_numeric($counthotspotactive)) {
    $counthotspotactive = '-';
    $hunit = "items";
  } elseif ($counthotspotactive < 2) {
    $hunit = "item";
  } else {
    $hunit = "items";
  }

  ?>
    
    <div id="r_2" class="mp-actions">
      <a class="mp-action-card" onclick="cancelPage()" href="./?hotspot-user=generate&session=<?= $session; ?>">
        <span class="mp-icon-box"><i class="fa fa-ticket"></i></span>
        <span class="mp-action-text"><strong><?= $_create_voucher ?></strong><small><?= $_action_create_desc ?></small></span>
      </a>
      <a class="mp-action-card" onclick="cancelPage()" href="./?hotspot=quick-print&session=<?= $session; ?>">
        <span class="mp-icon-box"><i class="fa fa-print"></i></span>
        <span class="mp-action-text"><strong><?= $_quick_print ?></strong><small><?= $_action_print_desc ?></small></span>
      </a>
      <a class="mp-action-card" onclick="cancelPage()" href="./?hotspot-user=add&session=<?= $session; ?>">
        <span class="mp-icon-box"><i class="fa fa-user-plus"></i></span>
        <span class="mp-action-text"><strong><?= $_add_user ?></strong><small><?= $_action_add_user_desc ?></small></span>
      </a>
      <a class="mp-action-card" href="./admin.php?id=pending-transactions&tab=tab-pending">
        <span class="mp-icon-box"><i class="fa fa-list-ul"></i></span>
        <span class="mp-action-text"><strong><?= $_action_queue ?></strong><small><?= $_action_queue_desc ?></small></span>
        <?php $mpPendingCount = mp_aload_pending_count(); if ($mpPendingCount > 0) { ?><span class="mp-action-badge"><?= $mpPendingCount ?></span><?php } ?>
      </a>
    </div>

<?php 
} else if ($load == "logs") {

  $connected = $API->connect($iphost, $userhost, decrypt($passwdhost));
  if (!$connected) exit; // safeLoad() will skip empty response

  // move hotspot log to disk
  $getlogging = $API->comm("/system/logging/print", array("?prefix" => "->", ));
  $logging = $getlogging[0];
  if ($logging['prefix'] == "->") {
  } else {
    $API->comm("/system/logging/add", array("action" => "disk", "prefix" => "->", "topics" => "hotspot,info,debug", ));
  }
  
  // get hotspot log
  $getlog = $API->comm("/log/print", array(".proplist" => ".id,time,message", "?topics" => "hotspot,info,debug", ));
  $log = array_reverse($getlog);

  if ($livereport == "disable") {
    $logh = "457px";
    $lreport = "style='display:none;'";
  } else {
    $logh = "350px";
    $lreport = "style='display:block;'";
  }



  ?>
  
              <div id="r_3">
                <div class="mp-dash-table-wrap overflow" style="height: <?= $logh; ?>;">
                  <table class="mp-dash-table">
                          <thead>
                            <tr>
                            <th><?= $_time; ?></th>
                            <th><?= $_users ?> (IP)</th>
                            <th><?= $_messages ?></th>
                            </tr>
                          </thead>
                          <tbody>
                      
  <?php


  for ($i = 0; $i < 20; $i++) {
    $mess = explode(":", $log[$i]['message']);
    $time = $log[$i]['time'];
    echo "<tr>";
    if (substr($log[$i]['message'], 0, 2) == "->") {
      // Column 1: Time
      echo "<td>";
      if (strpos($time, ' ') !== false) {
          $parts = explode(' ', $time);
          $date_parts = explode('/', $parts[0]);
          $day = $date_parts[1];
          $month = ucfirst($date_parts[0]);
          echo "<div style='display: flex; flex-direction: column; align-items: flex-start; gap: 2px;'>";
          echo "  <span style='font-size: 9px; font-weight: 700; color: var(--text-muted); text-transform: uppercase;'>$day $month</span>";
          echo "  <span style='font-size: 11px; font-weight: 500; color: var(--text-muted); font-variant-numeric: tabular-nums;'>$parts[1]</span>";
          echo "</div>";
      } else {
          echo "<span style='font-size: 11px; font-weight: 500; color: var(--text-muted); font-variant-numeric: tabular-nums;'>$time</span>";
      }
      echo "</td>";

      // Column 2: User & IP
      echo "<td>";
      $user_ip_str = (count($mess) > 6) ? ($mess[1] . ":" . $mess[2] . ":" . $mess[3] . ":" . $mess[4] . ":" . $mess[5] . ":" . $mess[6]) : $mess[1];
      $user_ip_str = trim($user_ip_str);
      
      $user = $user_ip_str;
      $ip = '';
      if (preg_match('/^(.*?)\s*\((.*?)\)$/', $user_ip_str, $matches)) {
          $user = trim($matches[1]);
          $ip = trim($matches[2]);
      }
      
      echo "<div style='display: flex; flex-direction: column; gap: 2px;'>";
      echo "  <span style='font-weight: 700; color: var(--text-bright); font-size: 12.5px;'>" . htmlspecialchars($user) . "</span>";
      if (!empty($ip)) {
          echo "  <span style='font-weight: 500; color: var(--text-muted); font-size: 11px;'>" . htmlspecialchars($ip) . "</span>";
      }
      echo "</div>";
      echo "</td>";

      // Column 3: Action
      echo "<td>";
      if (count($mess) > 6) {
        $action_msg = $mess[7] . " " . $mess[8] . " " . $mess[9] . " " . $mess[10];
      } else {
        $action_msg = $mess[2] . " " . $mess[3] . " " . $mess[4] . " " . $mess[5];
      }
      $action_msg = trim(str_replace("trying to", "", $action_msg));
      $msg_lower = strtolower($action_msg);
      
      $status_html = '';
      if (strpos($msg_lower, 'logged in') !== false) {
          $status_html = '<span class="log-status success"><i class="fa fa-sign-in"></i> ' . $_logged_in . '</span>';
      } elseif (strpos($msg_lower, 'logged out') !== false) {
          $status_html = '<span class="log-status danger"><i class="fa fa-sign-out"></i> ' . $_logged_out . '</span>';
      } elseif (strpos($msg_lower, 'trying') !== false || strpos($msg_lower, 'login') !== false) {
          if (strpos($msg_lower, 'failed') !== false) {
              $status_html = '<span class="log-status warning"><i class="fa fa-warning"></i> ' . $_failed . '</span>';
          } else {
              $status_html = '<span class="log-status info"><i class="fa fa-spinner fa-spin"></i> ' . $_trying . '</span>';
          }
      } elseif (strpos($msg_lower, 'timeout') !== false) {
          $status_html = '<span class="log-status dark"><i class="fa fa-clock-o"></i> ' . $_timeout . '</span>';
      } else {
          $status_html = '<span class="log-status default"><i class="fa fa-info-circle"></i> ' . htmlspecialchars($action_msg) . '</span>';
      }
      echo $status_html;
      echo "</td>";
    } else {
    }
    echo "</tr>";
  }
  ?>
                  </tbody>
                </table>
              </div>
            </div>

<?php 
} else if ($load == "all") {

    $connected = $API->connect($iphost, $userhost, decrypt($passwdhost));
    if (!$connected) exit; // safeLoad() will skip empty response

    // ==========================================
    // 1. SYSTEM RESOURCE DATA & RENDER
    // ==========================================
    // Use timezone from session
    $timezone = isset($_SESSION['timezone']) ? $_SESSION['timezone'] : '';
    if (!empty($timezone)) {
      date_default_timezone_set($timezone);
    }

    $getresource = $API->comm("/system/resource/print", array(
      ".proplist" => "uptime,version,free-memory,total-memory,cpu-load,free-hdd-space,total-hdd-space,board-name"
    ));
    $resource = is_array($getresource) ? $getresource[0] : null;

    $getrouterboard = isset($_SESSION[$session.'_routerboard']) ? $_SESSION[$session.'_routerboard'] : null;
    if (!$getrouterboard) {
      $getrouterboard_res = $API->comm("/system/routerboard/print");
      $routerboard = is_array($getrouterboard_res) ? $getrouterboard_res[0] : null;
      if (is_array($routerboard)) {
        $_SESSION[$session.'_routerboard'] = $routerboard;
      }
    } else {
      $routerboard = $getrouterboard;
    }

    $board_name = isset($resource['board-name']) ? $resource['board-name'] : '-';
    $model = isset($routerboard['model']) ? $routerboard['model'] : '-';
    $version = isset($resource['version']) ? $resource['version'] : '-';
    $uptime = (isset($resource['uptime']) && !empty($resource['uptime'])) ? formatDTM($resource['uptime']) : '-';
    $time = '-';
    $date = '-';

    $cpu_load = (isset($resource['cpu-load']) && is_numeric($resource['cpu-load'])) ? $resource['cpu-load'] : '-';

    $total_mem = isset($resource['total-memory']) ? $resource['total-memory'] : 1;
    if ($total_mem <= 0) $total_mem = 1;
    $mem_pct = (isset($resource['free-memory']) && isset($resource['total-memory'])) ? round((($total_mem - $resource['free-memory']) / $total_mem) * 100) : '-';
    $free_mem_bytes = isset($resource['free-memory']) ? formatBytes($resource['free-memory'], 1) : '-';
    
    $total_hdd = isset($resource['total-hdd-space']) ? $resource['total-hdd-space'] : 1;
    if ($total_hdd <= 0) $total_hdd = 1;
    $hdd_pct = (isset($resource['free-hdd-space']) && isset($resource['total-hdd-space'])) ? round((($total_hdd - $resource['free-hdd-space']) / $total_hdd) * 100) : '-';
    $free_hdd_bytes = isset($resource['free-hdd-space']) ? formatBytes($resource['free-hdd-space'], 1) : '-';

    ?>
    <div id="r_1_inner" style="display: contents;">
      <div class="mp-card mp-router-card" id="mpRouterStatus">
        <div class="mp-card-header mp-router-head">
          <h3><?= $_main_router ?></h3>
          <span class="mp-pill is-ok"><span class="mp-pill-dot"></span><?= $_online ?></span>
        </div>
        <div class="mp-card-body">
          <p class="mp-router-sub"><?= htmlspecialchars($board_name) ?> · <?= htmlspecialchars($model) ?> · v<?= htmlspecialchars($version) ?></p>
          <div class="mp-router-row">
            <span><?= $_active_time ?></span>
            <strong><?= $uptime ?></strong>
          </div>
          <div class="mp-router-row">
            <span>CPU <canvas id="cpuSparkline" width="60" height="14"></canvas></span>
            <span class="mp-router-bar"><span class="mp-router-bar-fill" style="width: <?= is_numeric($cpu_load) ? $cpu_load : 0 ?>%;"></span></span>
            <strong id="cpuVal" data-val="<?= $cpu_load ?>"><?= $cpu_load ?><?= is_numeric($cpu_load) ? '%' : '' ?></strong>
          </div>
          <div class="mp-router-row">
            <span><?= $_memory ?> <canvas id="memorySparkline" width="60" height="14"></canvas></span>
            <span class="mp-router-bar"><span class="mp-router-bar-fill" style="width: <?= is_numeric($mem_pct) ? $mem_pct : 0 ?>%;"></span></span>
            <strong id="memVal" data-val="<?= $mem_pct ?>"><?= $mem_pct ?><?= is_numeric($mem_pct) ? '%' : '' ?></strong>
          </div>
          <div class="mp-router-row">
            <span><?= $_storage_memory ?></span>
            <span class="mp-router-bar"><span class="mp-router-bar-fill is-amber" style="width: <?= is_numeric($hdd_pct) ? $hdd_pct : 0 ?>%;"></span></span>
            <strong><?= $hdd_pct ?><?= is_numeric($hdd_pct) ? '%' : '' ?></strong>
          </div>
          <p class="mp-router-foot"><?= $free_mem_bytes ?> <?= $_free_memory ?> · <?= $free_hdd_bytes ?> <?= $_free_hdd ?></p>
        </div>
      </div>
    </div>
    <?php

    // ==========================================
    // 2. HOTSPOT DATA & RENDER
    // ==========================================
    $countallusers = $API->comm("/ip/hotspot/user/print", array("count-only" => ""));
    if (!is_numeric($countallusers)) {
      $countallusers = '-';
      $uunit = "items";
    } elseif ($countallusers < 2) {
      $uunit = "item";
    } else {
      $uunit = "items";
    }

    $counthotspotactive = $API->comm("/ip/hotspot/active/print", array("count-only" => ""));
    if (!is_numeric($counthotspotactive)) {
      $counthotspotactive = '-';
      $hunit = "items";
    } elseif ($counthotspotactive < 2) {
      $hunit = "item";
    } else {
      $hunit = "items";
    }
    ?>
    <div id="r_2" class="mp-actions">
      <a class="mp-action-card" onclick="cancelPage()" href="./?hotspot-user=generate&session=<?= $session; ?>">
        <span class="mp-icon-box"><i class="fa fa-ticket"></i></span>
        <span class="mp-action-text"><strong><?= $_create_voucher ?></strong><small><?= $_action_create_desc ?></small></span>
      </a>
      <a class="mp-action-card" onclick="cancelPage()" href="./?hotspot=quick-print&session=<?= $session; ?>">
        <span class="mp-icon-box"><i class="fa fa-print"></i></span>
        <span class="mp-action-text"><strong><?= $_quick_print ?></strong><small><?= $_action_print_desc ?></small></span>
      </a>
      <a class="mp-action-card" onclick="cancelPage()" href="./?hotspot-user=add&session=<?= $session; ?>">
        <span class="mp-icon-box"><i class="fa fa-user-plus"></i></span>
        <span class="mp-action-text"><strong><?= $_add_user ?></strong><small><?= $_action_add_user_desc ?></small></span>
      </a>
      <a class="mp-action-card" href="./admin.php?id=pending-transactions&tab=tab-pending">
        <span class="mp-icon-box"><i class="fa fa-list-ul"></i></span>
        <span class="mp-action-text"><strong><?= $_action_queue ?></strong><small><?= $_action_queue_desc ?></small></span>
        <?php $mpPendingCount = mp_aload_pending_count(); if ($mpPendingCount > 0) { ?><span class="mp-action-badge"><?= $mpPendingCount ?></span><?php } ?>
      </a>
    </div>
    <?php

    // ==========================================
    // 3. LOGS DATA & RENDER
    // ==========================================
    $getlogging = $API->comm("/system/logging/print", array("?prefix" => "->", ));
    $logging = $getlogging[0];
    if ($logging['prefix'] != "->") {
      $API->comm("/system/logging/add", array("action" => "disk", "prefix" => "->", "topics" => "hotspot,info,debug", ));
    }
    
    $getlog = $API->comm("/log/print", array(".proplist" => ".id,time,message", "?topics" => "hotspot,info,debug", ));
    $log = array_reverse($getlog);

    if ($livereport == "disable") {
      $logh = "457px";
      $lreport = "style='display:none;'";
    } else {
      $logh = "350px";
      $lreport = "style='display:block;'";
    }
    ?>
              <div id="r_3">
                <div class="mp-dash-table-wrap overflow" style="height: <?= $logh; ?>;">
                  <table class="mp-dash-table">
                  <thead>
                    <tr>
                    <th><?= $_time; ?></th>
                    <th><?= $_users ?> (IP)</th>
                    <th><?= $_messages ?></th>
                    </tr>
                  </thead>
                  <tbody>
                  <?php
                  for ($i = 0; $i < 20; $i++) {
                    $mess = explode(":", $log[$i]['message']);
                    $time = $log[$i]['time'];
                    echo "<tr>";
                    if (substr($log[$i]['message'], 0, 2) == "->") {
                      // Column 1: Time
                      echo "<td>";
                      if (strpos($time, ' ') !== false) {
                          $parts = explode(' ', $time);
                          $date_parts = explode('/', $parts[0]);
                          $day = $date_parts[1];
                          $month = ucfirst($date_parts[0]);
                          echo "<div style='display: flex; flex-direction: column; align-items: flex-start; gap: 2px;'>";
                          echo "  <span style='font-size: 9px; font-weight: 700; color: var(--text-muted); text-transform: uppercase;'>$day $month</span>";
                          echo "  <span style='font-size: 11px; font-weight: 500; color: var(--text-muted); font-variant-numeric: tabular-nums;'>$parts[1]</span>";
                          echo "</div>";
                      } else {
                          echo "<span style='font-size: 11px; font-weight: 500; color: var(--text-muted); font-variant-numeric: tabular-nums;'>$time</span>";
                      }
                      echo "</td>";

                      // Column 2: User & IP
                      echo "<td>";
                      $user_ip_str = (count($mess) > 6) ? ($mess[1] . ":" . $mess[2] . ":" . $mess[3] . ":" . $mess[4] . ":" . $mess[5] . ":" . $mess[6]) : $mess[1];
                      $user_ip_str = trim($user_ip_str);
                      
                      $user = $user_ip_str;
                      $ip = '';
                      if (preg_match('/^(.*?)\s*\((.*?)\)$/', $user_ip_str, $matches)) {
                          $user = trim($matches[1]);
                          $ip = trim($matches[2]);
                      }
                      
                      echo "<div style='display: flex; flex-direction: column; gap: 2px;'>";
                      echo "  <span style='font-weight: 700; color: var(--text-bright); font-size: 12.5px;'>" . htmlspecialchars($user) . "</span>";
                      if (!empty($ip)) {
                          echo "  <span style='font-weight: 500; color: var(--text-muted); font-size: 11px;'>" . htmlspecialchars($ip) . "</span>";
                      }
                      echo "</div>";
                      echo "</td>";

                      // Column 3: Action
                      echo "<td>";
                      if (count($mess) > 6) {
                        $action_msg = $mess[7] . " " . $mess[8] . " " . $mess[9] . " " . $mess[10];
                      } else {
                        $action_msg = $mess[2] . " " . $mess[3] . " " . $mess[4] . " " . $mess[5];
                      }
                      $action_msg = trim(str_replace("trying to", "", $action_msg));
                      $msg_lower = strtolower($action_msg);
                      
                      $status_html = '';
                      if (strpos($msg_lower, 'logged in') !== false) {
                          $status_html = '<span class="log-status success"><i class="fa fa-sign-in"></i> ' . $_logged_in . '</span>';
                      } elseif (strpos($msg_lower, 'logged out') !== false) {
                          $status_html = '<span class="log-status danger"><i class="fa fa-sign-out"></i> ' . $_logged_out . '</span>';
                      } elseif (strpos($msg_lower, 'trying') !== false || strpos($msg_lower, 'login') !== false) {
                          if (strpos($msg_lower, 'failed') !== false) {
                              $status_html = '<span class="log-status warning"><i class="fa fa-warning"></i> ' . $_failed . '</span>';
                          } else {
                              $status_html = '<span class="log-status info"><i class="fa fa-spinner fa-spin"></i> ' . $_trying . '</span>';
                          }
                      } elseif (strpos($msg_lower, 'timeout') !== false) {
                          $status_html = '<span class="log-status dark"><i class="fa fa-clock-o"></i> ' . $_timeout . '</span>';
                      } else {
                          $status_html = '<span class="log-status default"><i class="fa fa-info-circle"></i> ' . htmlspecialchars($action_msg) . '</span>';
                      }
                      echo $status_html;
                      echo "</td>";
                    }
                    echo "</tr>";
                  }
                  ?>
                  </tbody>
                </table>
              </div>
            </div>
<?php
}

}

?>
