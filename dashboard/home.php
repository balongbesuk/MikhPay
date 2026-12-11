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
if (!isset($_SESSION["mikhmon"])) {
  header("Location:../admin.php?id=login");
} else {

  // get MikroTik system clock
  $getclock = $API->comm("/system/clock/print");
  $clock = is_array($getclock) ? $getclock[0] : null;
  $timezone = isset($clock['time-zone-name']) ? $clock['time-zone-name'] : (isset($_SESSION['timezone']) ? $_SESSION['timezone'] : '');
  if (!empty($timezone)) {
    $_SESSION['timezone'] = $timezone;
    date_default_timezone_set($timezone);
  }
  $_SESSION[$session.'sdate'] = isset($clock['date']) ? $clock['date'] : '';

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

  if ($livereport == "disable") {
    $logh = "457px";
    $lreport = "style='display:none;'";
  } else {
    $logh = "350px";
    $lreport = "style='display:contents;'";
  }

  // Antrean Tertunda (Billing) — hitungan yang sama seperti
  // settings/pending_transactions.php: berkas voucher/trans-* dengan status
  // paid_pending_generate, atau processing yang sudah > 60 detik.
  $pendingCount = 0;
  $pendingOldest = 0;
  $transFiles = array_merge(glob(__DIR__ . '/../voucher/trans-*.json') ?: [], glob(__DIR__ . '/../voucher/trans-*.php') ?: []);
  if (is_array($transFiles)) {
    foreach ($transFiles as $transFile) {
      $transContent = @file_get_contents($transFile);
      if ($transContent === false) continue;
      $transData = json_decode(preg_replace('/^<\?php.*?\?>\s*/s', '', $transContent), true);
      if (!$transData) continue;
      $transStatus = isset($transData['status']) ? $transData['status'] : 'pending';
      $transPaidAt = isset($transData['paid_at']) ? (int)$transData['paid_at'] : (isset($transData['created_at']) ? (int)$transData['created_at'] : filemtime($transFile));
      if ($transStatus === 'paid_pending_generate' || ($transStatus === 'processing' && (time() - $transPaidAt) > 60)) {
        $pendingCount++;
        if ($pendingOldest === 0 || $transPaidAt < $pendingOldest) $pendingOldest = $transPaidAt;
      }
    }
  }

  // Calculate resource percentages & define UI variables
  $board_name = isset($resource['board-name']) ? $resource['board-name'] : '-';
  $model = isset($routerboard['model']) ? $routerboard['model'] : '-';
  $version = isset($resource['version']) ? $resource['version'] : '-';
  $uptime = (isset($resource['uptime']) && !empty($resource['uptime'])) ? formatDTM($resource['uptime']) : '-';
  $time = isset($clock['time']) ? $clock['time'] : '-';
  $date = isset($clock['date']) ? $clock['date'] : '-';

  $cpu_load = (isset($resource['cpu-load']) && is_numeric($resource['cpu-load'])) ? $resource['cpu-load'] : '-';

  $total_mem = isset($resource['total-memory']) ? $resource['total-memory'] : 1;
  if ($total_mem <= 0) $total_mem = 1;
  $mem_pct = (isset($resource['free-memory']) && isset($resource['total-memory'])) ? round((($total_mem - $resource['free-memory']) / $total_mem) * 100) : '-';
  $free_mem_bytes = isset($resource['free-memory']) ? formatBytes($resource['free-memory'], 1) : '-';
  
  $total_hdd = isset($resource['total-hdd-space']) ? $resource['total-hdd-space'] : 1;
  if ($total_hdd <= 0) $total_hdd = 1;
  $hdd_pct = (isset($resource['free-hdd-space']) && isset($resource['total-hdd-space'])) ? round((($total_hdd - $resource['free-hdd-space']) / $total_hdd) * 100) : '-';
  $free_hdd_bytes = isset($resource['free-hdd-space']) ? formatBytes($resource['free-hdd-space'], 1) : '-';

  // ── Strip status layanan (v3.2.38) — semua dari sumber nyata ──
  // Router: hasil /system/resource/print di atas.
  $mpRouterOk = is_array($resource) && !empty($resource);
  // QRIS: konfigurasi env (QRIS_MODE + string statis) dari env_config.php
  // lewat include/config.php; nilai string-nya TIDAK ditampilkan.
  $mpQrisOk = !empty($qris_mode) && !empty($qris_static_string);
  $mpQrisConfigured = !empty($qris_static_string);
  // Token GoPay: AppSettings (keberadaan + status saja, tanpa nilai token,
  // tanpa panggilan jaringan — pola yang sama seperti sidebar menu.php).
  $mpGopayState = 'off';
  $mpGopayUpdatedAt = 0;
  include_once(__DIR__ . '/../include/autoload.php');
  if (class_exists('App\\Models\\AppSettings')) {
    $mpSettings = new \App\Models\AppSettings();
    if ((string)$mpSettings->get('gopay_access_token', '') !== '') {
      $mpGopayState = ($mpSettings->get('gopay_token_status', 'active') === 'expired') ? 'expired' : 'active';
      $mpGopayUpdatedAt = (int)$mpSettings->get('gopay_token_updated_at', 0);
    }
  }
  // Aplikasi Android: kontak forwarder terakhir dari app log
  // (QRIS_VERIFY_REQUEST dari webhook/Tes Koneksi, GOPAY_AUTH dari upload
  // token). Server tidak menyimpan penanda kontak khusus, jadi diturunkan
  // dari ekor log (maks 128 KB) — bukan data karangan.
  $mpAndroidLast = 0;
  $mpAppLog = __DIR__ . '/../logs/error.log.php';
  if (is_readable($mpAppLog)) {
    $mpLogSize = filesize($mpAppLog);
    $mpLogFp = @fopen($mpAppLog, 'rb');
    if ($mpLogFp) {
      if ($mpLogSize > 131072) fseek($mpLogFp, $mpLogSize - 131072);
      $mpLogTail = stream_get_contents($mpLogFp);
      fclose($mpLogFp);
      if ($mpLogTail !== false && preg_match_all('/\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] \[(?:QRIS_VERIFY_REQUEST|GOPAY_AUTH)\]/', $mpLogTail, $mpLogMatches)) {
        $mpLogTz = new DateTimeZone('Asia/Jakarta');
        foreach ($mpLogMatches[1] as $mpLogTime) {
          $mpLogDt = DateTime::createFromFormat('Y-m-d H:i:s', $mpLogTime, $mpLogTz);
          if ($mpLogDt && $mpLogDt->getTimestamp() > $mpAndroidLast) {
            $mpAndroidLast = $mpLogDt->getTimestamp();
          }
        }
      }
    }
  }
  if ($mpAndroidLast > time()) $mpAndroidLast = time();

  // ── Penjualan Terakhir + Paket Terlaris (bulan berjalan) ──
  // Sumber yang sama seperti report/livereport.php & report/selling.php:
  // script penjualan RouterOS owner=<mmmYYYY>, nama
  // tanggal-|-jam-|-username-|-harga-|-...-|-profil-|-komentar.
  $mpSales = array();
  $mpBestPackages = array();
  // Agregat nyata untuk kartu KPI: hari ini vs kemarin + rincian
  // QRIS/Tunai. QRIS dikenali dari komentar user voucher hasil generate
  // QRIS (vc-QRIS-... / mengandung "QRIS", lihat include/qris_core.php);
  // penjualan lain dihitung Tunai. Kemarin hanya bila masih bulan yang
  // sama (data yang diambil memang script bulan berjalan) — bila tidak,
  // badge tren tidak ditampilkan, bukan dikarang.
  $mpTodayIncome = 0; $mpTodayCount = 0; $mpTodayQris = 0; $mpTodayCash = 0;
  $mpYesterdayIncome = null;
  $mpTodayKey = date('Y-m-d');
  $mpYesterdayKey = date('Y-m-d', strtotime('-1 day'));
  if (date('Y-m', strtotime('-1 day')) === date('Y-m')) $mpYesterdayIncome = 0;
  $mpIdbl = strtolower(date("M")) . date("Y");
  $mpGetSales = $API->comm("/system/script/print", array(
    "?owner" => "$mpIdbl",
    ".proplist" => "name,owner"
  ));
  if (is_array($mpGetSales)) {
    foreach ($mpGetSales as $mpSaleRow) {
      if (!isset($mpSaleRow['name'])) continue;
      $mpParts = explode("-|-", $mpSaleRow['name']);
      if (count($mpParts) < 4) continue;
      $mpSaleTs = strtotime($mpParts[0] . ' ' . $mpParts[1]);
      $mpProfile = isset($mpParts[7]) && $mpParts[7] !== '' ? $mpParts[7] : '-';
      $mpPrice = (float)$mpParts[3];
      $mpSaleDay = $mpSaleTs ? date('Y-m-d', $mpSaleTs) : '';
      if ($mpSaleDay === $mpTodayKey) {
        $mpTodayIncome += $mpPrice;
        $mpTodayCount++;
        if (isset($mpParts[8]) && stripos($mpParts[8], 'qris') !== false) {
          $mpTodayQris += $mpPrice;
        } else {
          $mpTodayCash += $mpPrice;
        }
      } elseif ($mpYesterdayIncome !== null && $mpSaleDay === $mpYesterdayKey) {
        $mpYesterdayIncome += $mpPrice;
      }
      $mpSales[] = array(
        'ts' => $mpSaleTs ? $mpSaleTs : 0,
        'date' => $mpParts[0],
        'time' => $mpParts[1],
        'user' => $mpParts[2],
        'price' => $mpPrice,
        'profile' => $mpProfile,
      );
      if (!isset($mpBestPackages[$mpProfile])) {
        $mpBestPackages[$mpProfile] = array('profile' => $mpProfile, 'count' => 0, 'revenue' => 0);
      }
      $mpBestPackages[$mpProfile]['count']++;
      $mpBestPackages[$mpProfile]['revenue'] += $mpPrice;
    }
    usort($mpSales, function($a, $b) { return $b['ts'] - $a['ts']; });
    $mpSales = array_slice($mpSales, 0, 10);
    $mpBestPackages = array_values($mpBestPackages);
    usort($mpBestPackages, function($a, $b) {
      if ($b['count'] === $a['count']) return (int)($b['revenue'] - $a['revenue']);
      return $b['count'] - $a['count'];
    });
    $mpBestPackages = array_slice($mpBestPackages, 0, 5);
  }
  // Kepala dashboard: tanggal terlokalisasi + waktu pembaruan nyata.
  if (isset($langid) && $langid === 'id') {
    $mpDayNames = array('Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu');
    $mpMonthNames = array(1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember');
  } else {
    $mpDayNames = array('Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday');
    $mpMonthNames = array(1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December');
  }
  $mpDashDate = $mpDayNames[(int)date('w')] . ', ' . date('j') . ' ' . $mpMonthNames[(int)date('n')] . ' ' . date('Y');
  $mpDashUpdated = date('H.i') . ' ' . date('T');
  $mpTrendPct = null;
  if ($mpYesterdayIncome !== null && $mpYesterdayIncome > 0) {
    $mpTrendPct = (int)round((($mpTodayIncome - $mpYesterdayIncome) / $mpYesterdayIncome) * 100);
  }
  $mpPendingOldestMin = ($pendingCount > 0 && $pendingOldest > 0) ? max(1, (int)floor((time() - $pendingOldest) / 60)) : 0;
}
?>

<div id="reloadHome" class="mp-dash">

    <!-- ═══ Kepala dashboard (mockup): judul + tanggal + aksi ═══ -->
    <div class="mp-dash-head">
      <div class="mp-dash-head-text">
        <h2><?= $_dashboard ?></h2>
        <p><?= $mpDashDate ?> · <?= $_last_updated ?> <?= $mpDashUpdated ?></p>
      </div>
      <div class="mp-dash-head-actions">
        <button type="button" class="mp-btn mp-btn-ghost" onclick="mpRefreshDashboard(this)"><i class="fa fa-refresh"></i> <?= $_refresh ?></button>
        <a class="mp-btn mp-btn-primary" onclick="cancelPage()" href="./?hotspot-user=generate&session=<?= $session; ?>"><i class="fa fa-plus"></i> <?= $_create_voucher ?></a>
      </div>
    </div>

    <!-- ═══ Strip status: SATU kartu menyatu, 4 sel (mockup) ═══ -->
    <div class="mp-status-card" aria-label="<?= $_service_status ?>">
      <a class="mp-status-cell" onclick="cancelPage()" href="./?session=<?= $session; ?>">
        <span class="mp-icon-box"><i class="fa fa-server"></i></span>
        <span class="mp-status-text">
          <small><?= $_main_router ?></small>
          <strong><?= $mpRouterOk ? $_online : $_not_connected ?><?php if ($mpRouterOk) { ?> <span class="mp-pill is-ok"><span class="mp-pill-dot"></span><?= $_status_active ?></span><?php } ?></strong>
          <span class="mp-status-desc"><?= htmlspecialchars($board_name) ?> · <?= htmlspecialchars($model) ?></span>
        </span>
      </a>
      <a class="mp-status-cell" href="./admin.php?id=pending-transactions&tab=tab-gopay">
        <span class="mp-icon-box"><i class="fa fa-qrcode"></i></span>
        <span class="mp-status-text">
          <small><?= $_qris_payment ?></small>
          <strong><?= $mpQrisOk ? $_status_active : ($mpQrisConfigured ? $_status_inactive : $_not_configured) ?></strong>
          <span class="mp-status-desc"><?= $mpQrisOk ? $_qris_auto_verify : $_not_configured ?></span>
        </span>
      </a>
      <a class="mp-status-cell" href="./admin.php?id=pending-transactions&tab=tab-gopay">
        <span class="mp-icon-box"><i class="fa fa-key"></i></span>
        <span class="mp-status-text">
          <small><?= $_gopay_token ?></small>
          <strong><?= $mpGopayState === 'active' ? $_status_active : ($mpGopayState === 'expired' ? $_expired : $_not_connected) ?></strong>
          <?php if ($mpGopayUpdatedAt > 0) { ?><span class="mp-status-desc"><?= $_token_updated ?> <?= date('H.i', $mpGopayUpdatedAt) ?></span><?php } ?>
        </span>
      </a>
      <a class="mp-status-cell" href="./admin.php?id=pending-transactions&tab=tab-android">
        <span class="mp-icon-box"><i class="fa fa-mobile"></i></span>
        <span class="mp-status-text">
          <small><?= $_android_app ?></small>
          <strong><?= $mpAndroidLast > 0 ? $_android_connected : $_not_connected ?></strong>
          <span class="mp-status-desc"><?php
            if ($mpAndroidLast > 0) {
              $mpAgo = time() - $mpAndroidLast;
              if ($mpAgo < 120) {
                echo $_last_contact . ' ' . $_just_now;
              } elseif ($mpAgo < 3600) {
                echo $_last_contact . ' ' . floor($mpAgo / 60) . ' ' . $_minutes_ago;
              } elseif ($mpAgo < 86400) {
                echo $_last_contact . ' ' . floor($mpAgo / 3600) . ' ' . $_hours_ago;
              } else {
                echo $_last_contact . ' ' . floor($mpAgo / 86400) . ' ' . $_days_ago;
              }
            } else {
              echo $_no_contact_yet;
            }
          ?></span>
        </span>
      </a>
    </div>

    <!-- ═══ Kartu KPI putih sejajar (mockup). Hari Ini + Bulan Ini di
         #r_4 (dimuat ulang live dari report/livereport.php, display:
         contents + order CSS menempatkannya 1 dan 4). ═══ -->
    <div id="mpTopCards">
      <div id="r_4" <?= $lreport; ?>>
        <div class="mp-kpi mp-kpi-today">
          <div class="mp-kpi-top">
            <span class="mp-icon-box"><i class="fa fa-money"></i></span>
            <span class="mp-kpi-label"><?= $_income_today ?></span>
            <?php if ($mpTrendPct !== null) { ?><span class="mp-trend <?= $mpTrendPct >= 0 ? 'is-up' : 'is-down' ?>"><?= $mpTrendPct >= 0 ? '▲' : '▼' ?> <?= abs($mpTrendPct) ?>% <?= $_from_yesterday ?></span><?php } ?>
          </div>
          <?php if ($_SESSION[$session.'sdate'] == $_SESSION[$session.'idhr']): ?>
          <div class="mp-kpi-val is-green"><?= $currency ?><?= $_SESSION[$session.'dincome'] ?></div>
          <div class="mp-kpi-sub"><strong><?= $mpTodayCount ?> <?= $_transactions ?></strong><?php if ($mpTodayCount > 0) { ?> · <?= $_qris ?> <?= $currency ?><?= number_format($mpTodayQris, 0, ',', '.') ?> · <?= $_cash ?> <?= $currency ?><?= number_format($mpTodayCash, 0, ',', '.') ?><?php } ?></div>
          <?php else: ?>
          <div id='loader'><i><span><i class='fa fa-circle-o-notch fa-spin'></i> <?= $_processing ?></span></i></div>
          <?php endif; ?>
        </div>
        <div class="mp-kpi mp-kpi-month">
          <div class="mp-kpi-top">
            <span class="mp-icon-box"><i class="fa fa-calendar"></i></span>
            <span class="mp-kpi-label"><?= $_income_month ?></span>
          </div>
          <?php if ($_SESSION[$session.'sdate'] == $_SESSION[$session.'idhr']): ?>
          <div class="mp-kpi-val"><?= $currency ?><?= $_SESSION[$session.'mincome'] ?></div>
          <div class="mp-kpi-sub"><?= sprintf($_voucher_sold_month, $_SESSION[$session.'totalBl']) ?></div>
          <?php else: ?>
          <div id='loader'><i><span><i class='fa fa-circle-o-notch fa-spin'></i> <?= $_processing ?></span></i></div>
          <?php endif; ?>
        </div>
      </div>
      <a class="mp-kpi mp-kpi-active" onclick="cancelPage()" href="./?hotspot=active&session=<?= $session; ?>">
        <div class="mp-kpi-top">
          <span class="mp-icon-box"><i class="fa fa-users"></i></span>
          <span class="mp-kpi-label"><?= $_hotspot_active ?></span>
        </div>
        <div class="mp-kpi-val"><?= $counthotspotactive; ?></div>
        <div class="mp-kpi-sub"><?= $_online_now ?> · <?= sprintf($_of_all_users, $countallusers) ?></div>
      </a>
      <a class="mp-kpi mp-kpi-pending" href="./admin.php?id=pending-transactions&tab=tab-pending">
        <div class="mp-kpi-top">
          <span class="mp-icon-box is-amber"><i class="fa fa-clock-o"></i></span>
          <span class="mp-kpi-label"><?= $_pending_queue ?></span>
          <?php if ($pendingCount > 0) { ?><span class="mp-pill is-warn"><?= $_need_check ?></span><?php } ?>
        </div>
        <div class="mp-kpi-val"><?= $pendingCount; ?></div>
        <div class="mp-kpi-sub"><?= $_pending_waiting ?><?php if ($pendingCount > 0 && $mpPendingOldestMin > 0) { ?> · <?= $_oldest ?> <?= $mpPendingOldestMin >= 60 ? floor($mpPendingOldestMin / 60) . ' ' . $_hours : $mpPendingOldestMin . ' ' . $_minutes ?><?php } ?></div>
        <span class="mp-kpi-link"><?= $_view_queue ?> &rarr;</span>
      </a>
    </div>

    <!-- ═══ Aksi cepat: 4 kartu besar (mockup). #r_2 dimuat ulang live
         dari dashboard/aload.php — isi fragment sama persis. ═══ -->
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
        <?php if ($pendingCount > 0) { ?><span class="mp-action-badge"><?= $pendingCount ?></span><?php } ?>
      </a>
    </div>

    <!-- ═══ Grafik traffic + detail router (r_1) ═══ -->
    <div class="mp-dash-row-main">
      <div class="mp-card mp-traffic-card" id="trafficCard">
        <div class="mp-card-header mp-traffic-head">
          <h3><?= $_traffic_internet ?></h3>
          <span class="mp-traffic-legend">
            <span><span class="mp-legend-dot is-down"></span><?= $_download ?></span>
            <span><span class="mp-legend-dot is-up"></span><?= $_upload ?></span>
          </span>
        </div>
        <div class="mp-card-body">
            <p class="mp-traffic-desc"><?= $_traffic_desc ?></p>
            <?php $getinterface = $API->comm("/interface/print");
            $interface = $getinterface[$iface - 1]['name']; ?>
            <script type="text/javascript"> 
                var chart;
                var sessiondata = "<?= $session ?>";
                var interface = "<?= $interface ?>";
                var n = 3000;
                function requestDatta(session,iface) {
                  if (document.hidden) return; // Pause traffic requests when tab is hidden
                  $.ajax({
                    url: './traffic/traffic.php?session='+session+'&iface='+iface,
                    datatype: "json",
                    success: function(data) {
                      try {
                        var midata = JSON.parse(data);
                        if( midata.length > 0 ) {
                          var TX=parseInt(midata[0].data);
                          var RX=parseInt(midata[1].data);
                          var x = (new Date()).getTime(); 
                          shift=chart.series[0].data.length > 19;
                          chart.series[0].addPoint([x, TX], true, shift);
                          chart.series[1].addPoint([x, RX], true, shift);
                        }
                      } catch (e) {}
                    },
                    error: function(XMLHttpRequest, textStatus, errorThrown) { 
                      console.error("Status: " + textStatus + " request: " + XMLHttpRequest); console.error("Error: " + errorThrown); 
                    }       
                  });
                }	

                $(document).ready(function() {
                    Highcharts.setOptions({
                      global: {
                        useUTC: false
                      }
                    });

                    Highcharts.addEvent(Highcharts.Series, 'afterInit', function () {
                        this.symbolUnicode = {
                        circle: '●',
                      diamond: '♦',
                      square: '■',
                      triangle: '▲',
                      'triangle-down': '▼'
                      }[this.symbol] || '●';
                    });

                      chart = new Highcharts.Chart({
                      chart: {
                      renderTo: 'trafficMonitor',
                      animation: Highcharts.svg,
                      type: 'areaspline',
                      events: {
                        load: function () {
                          setInterval(function () {
                            requestDatta(sessiondata,interface);
                          }, 8000);
                        }				
                      }
                    },
                    title: {
                      text: null
                    },
                    
                    xAxis: {
                      type: 'datetime',
                      tickPixelInterval: 150,
                      maxZoom: 20 * 1000,
                    },
                    yAxis: {
                        minPadding: 0.2,
                        maxPadding: 0.2,
                        title: {
                          text: null
                        },
                        labels: {
                          formatter: function () {      
                            var bytes = this.value;                          
                            var sizes = ['bps', 'kbps', 'Mbps', 'Gbps', 'Tbps'];
                            if (bytes == 0) return '0 bps';
                            var i = parseInt(Math.floor(Math.log(bytes) / Math.log(1024)));
                            return parseFloat((bytes / Math.pow(1024, i)).toFixed(2)) + ' ' + sizes[i];                    
                          },
                        },       
                    },
                    
                    series: [{
                      name: '<?= $_upload ?>',
                      data: [],
                      color: '#f59e0b',
                      fillColor: {
                        linearGradient: { x1: 0, y1: 0, x2: 0, y2: 1 },
                        stops: [
                          [0, 'rgba(245, 158, 11, 0.22)'],
                          [1, 'rgba(245, 158, 11, 0)']
                        ]
                      },
                      marker: { symbol: 'circle' }
                    }, {
                      name: '<?= $_download ?>',
                      data: [],
                      color: '#17966D',
                      fillColor: {
                        linearGradient: { x1: 0, y1: 0, x2: 0, y2: 1 },
                        stops: [
                          [0, 'rgba(23, 150, 109, 0.25)'],
                          [1, 'rgba(23, 150, 109, 0)']
                        ]
                      },
                      marker: { symbol: 'circle' }
                    }],

                    tooltip: {
                      formatter: function () { 
                        var s = [];
                        $.each(this.points, function(i, point) {
                          var y = point.y;
                          var units = ["bps", "kbps", "Mbps", "Gbps", "Tbps"];
                          if (y == 0) {
                            s.push("<span style=\"color:" + this.series.color + "; font-size: 1.5em;\">" + this.series.symbolUnicode + "</span><b>" + this.series.name + ":</b> 0 bps");
                          } else {
                            var unitIndex = parseInt(Math.floor(Math.log(y) / Math.log(1024)));
                            s.push("<span style=\"color:" + this.series.color + "; font-size: 1.5em;\">" + this.series.symbolUnicode + "</span><b>" + this.series.name + ":</b> " + parseFloat((y / Math.pow(1024, unitIndex)).toFixed(2)) + " " + units[unitIndex]);
                          }
                        });
                        return "<b>MikhPay <?= $_traffic_monitor ?></b><br /><br /><b><?= $_time ?>: </b>" + Highcharts.dateFormat("%H:%M:%S", new Date(this.x)) + "<br />" + s.join(" <br/> ");
                      },
                      shared: true                                                      
                    },
                  });
                });
              </script>
            <div id="trafficMonitor"></div>
        </div>
      </div>

      <div id="r_1">
        <div class="mp-card mp-router-card" id="mpRouterStatus">
          <div class="mp-card-header mp-router-head">
            <h3><?= $_main_router ?></h3>
            <span class="mp-pill <?= $mpRouterOk ? 'is-ok' : 'is-bad' ?>"><span class="mp-pill-dot"></span><?= $mpRouterOk ? $_online : $_not_connected ?></span>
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
    </div>

    <!-- ═══ Performa penjualan bulanan (grafik lama dipertahankan) ═══ -->
    <div class="mp-card" id="salesCard">
      <div class="mp-card-header">
        <h3><i class="fa fa-line-chart"></i> <?= $_monthly_sales ?></h3>
      </div>
      <div class="mp-card-body">
        <div id="incomeChartLoader" class="text-center" style="padding: 40px 0; color: var(--text-muted);">
          <i class="fa fa-circle-o-notch fa-spin" style="font-size: 24px;"></i><br/>
          <span style="font-size: 12px; margin-top: 8px; display: inline-block;"><?= $_loading_chart ?></span>
        </div>
        <div id="incomeChartContainer" style="display: none;"></div>
      </div>
    </div>
    <script type="text/javascript">
          $(document).ready(function() {
            $.getJSON('./dashboard/income_chart.php?session=<?= $session ?>', function(data) {
              if (data.error) {
                $('#incomeChartLoader').html('<span class="text-danger"><i class="fa fa-warning"></i> ' + data.error + '</span>');
                return;
              }
              
              $('#incomeChartLoader').hide();
              $('#incomeChartContainer').show();
              
              Highcharts.chart('incomeChartContainer', {
                chart: {
                  type: 'column',
                  backgroundColor: 'transparent',
                  height: 300,
                  spacingLeft: window.innerWidth < 500 ? 5 : 10,
                  spacingRight: window.innerWidth < 500 ? 5 : 10,
                  style: {
                    fontFamily: "'Plus Jakarta Sans', sans-serif"
                  }
                },
                title: {
                  text: null
                },
                xAxis: {
                  categories: data.labels,
                  crosshair: true,
                  labels: {
                    style: {
                      color: 'var(--text-muted)'
                    }
                  },
                  lineColor: 'var(--border-color)',
                  tickColor: 'var(--border-color)'
                },
                yAxis: [{
                  title: {
                    text: window.innerWidth < 500 ? null : '<?= $_income ?>',
                    style: {
                      color: 'var(--text-muted)'
                    }
                  },
                  labels: {
                    formatter: function() {
                      var val = this.value;
                      if (window.innerWidth < 500) {
                        if (val >= 1000000) {
                          return 'Rp ' + (val / 1000000).toFixed(1).replace('.0', '') + 'M';
                        } else if (val >= 1000) {
                          return 'Rp ' + (val / 1000) + 'k';
                        }
                        return 'Rp ' + val;
                      }
                      return 'Rp ' + Highcharts.numberFormat(val, 0, ',', '.');
                    },
                    style: {
                      color: 'var(--text-muted)'
                    }
                  },
                  gridLineColor: 'var(--border-color)'
                }, {
                  title: {
                    text: window.innerWidth < 500 ? null : '<?= $_vouchers_sold ?>',
                    style: {
                      color: 'var(--text-muted)'
                    }
                  },
                  labels: {
                    style: {
                      color: 'var(--text-muted)'
                    }
                  },
                  opposite: true,
                  gridLineColor: 'transparent'
                }],
                tooltip: {
                  shared: true,
                  useHTML: true,
                  backgroundColor: 'var(--bg-card)',
                  borderColor: 'var(--border-color)',
                  style: {
                    color: 'var(--text-main)'
                  },
                  headerFormat: '<small style="font-weight: 700; color: var(--text-muted);">{point.key}</small><table style="margin-top: 5px;">',
                  pointFormat: '<tr><td style="color: {series.color}; padding-right: 10px;">{series.name}: </td>' +
                               '<td style="text-align: right;"><b>{point.y}</b></td></tr>',
                  footerFormat: '</table>',
                  valueDecimals: 0
                },
                plotOptions: {
                  column: {
                    pointPadding: 0.2,
                    borderWidth: 0,
                    borderRadius: 4
                  }
                },
                legend: {
                  itemStyle: {
                    color: 'var(--text-muted)'
                  },
                  itemHoverStyle: {
                    color: 'var(--text-main)'
                  }
                },
                series: [{
                  name: '<?= $_income ?> (Rupiah)',
                  data: data.income,
                  color: 'var(--primary)',
                  tooltip: {
                    valuePrefix: 'Rp '
                  }
                }, {
                  name: '<?= $_vouchers ?>',
                  data: data.vouchers,
                  color: '#34d399',
                  yAxis: 1,
                  type: 'spline',
                  marker: {
                    enabled: true,
                    radius: 4
                  }
                }]
              });
            }).fail(function() {
              $('#incomeChartLoader').html('<span class="text-danger"><i class="fa fa-warning"></i> <?= $_failed_load_chart ?></span>');
            });
          });
        </script>

    <!-- ═══ Hotspot Log / Penjualan Terakhir (tab) + Paket Terlaris ═══ -->
    <div class="mp-dash-row-log">
      <div class="mp-card">
        <div class="mp-card-header">
          <div class="mp-dash-tabs" role="tablist">
            <button type="button" class="mp-dash-tab-btn is-active" data-mp-dash-tab="log" role="tab" aria-selected="true"><i class="fa fa-align-justify"></i> <?= $_hotspot_log ?></button>
            <button type="button" class="mp-dash-tab-btn" data-mp-dash-tab="sales" role="tab" aria-selected="false"><i class="fa fa-shopping-cart"></i> <?= $_recent_sales ?></button>
          </div>
        </div>
        <div class="mp-card-body">
          <div class="mp-dash-tab-panel" data-mp-dash-panel="log">
            <div id="r_3">
              <div class="mp-dash-table-wrap overflow" style="height: <?= $logh; ?>;">
                <table class="mp-dash-table">
                  <thead>
                    <tr>
                      <th><?= $_time ?></th>
                      <th><?= $_users ?> (IP)</th>
                      <th><?= $_messages ?></th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr>
                      <td colspan="3" class="text-center">
                        <div id="loader"><i><i class='fa fa-circle-o-notch fa-spin'></i> <?= $_processing ?> </i></div>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
            <div style="margin-top: 10px; text-align: right;">
              <a onclick="cancelPage()" href="./?hotspot=log&session=<?= $session; ?>"><?= $_view_all ?> &rarr;</a>
            </div>
          </div>
          <div class="mp-dash-tab-panel" data-mp-dash-panel="sales" hidden>
            <?php if (!empty($mpSales)): ?>
            <div class="mp-dash-table-wrap">
              <table class="mp-dash-table">
                <thead>
                  <tr>
                    <th><?= $_time ?></th>
                    <th><?= $_users ?></th>
                    <th><?= $_profile ?></th>
                    <th style="text-align: right;"><?= $_price ?></th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($mpSales as $mpSale): ?>
                  <tr>
                    <td><?= htmlspecialchars($mpSale['date']) ?> <?= htmlspecialchars($mpSale['time']) ?></td>
                    <td><?= htmlspecialchars($mpSale['user']) ?></td>
                    <td><?= htmlspecialchars($mpSale['profile']) ?></td>
                    <td style="text-align: right;"><?= $currency ?> <?= number_format($mpSale['price'], 0, ',', '.') ?></td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <?php else: ?>
            <div class="mp-dash-empty"><?= $_no_sales_this_month ?></div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="mp-card">
        <div class="mp-card-header">
          <h3><i class="fa fa-trophy"></i> <?= $_best_packages ?></h3>
        </div>
        <div class="mp-card-body">
          <?php if (!empty($mpBestPackages)): ?>
          <div class="mp-dash-best">
            <?php foreach ($mpBestPackages as $mpBestIdx => $mpBest): ?>
            <div class="mp-dash-best-item">
              <span class="mp-dash-best-rank"><?= $mpBestIdx + 1 ?></span>
              <span class="mp-dash-best-body">
                <span class="mp-dash-best-name"><?= htmlspecialchars($mpBest['profile']) ?></span>
                <span class="mp-dash-best-sub" style="display: block;"><?= $mpBest['count'] ?> <?= $_sold ?></span>
              </span>
              <span class="mp-dash-best-val"><?= $currency ?> <?= number_format($mpBest['revenue'], 0, ',', '.') ?></span>
            </div>
            <?php endforeach; ?>
          </div>
          <?php else: ?>
          <div class="mp-dash-empty"><?= $_no_sales_this_month ?></div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <script type="text/javascript">
      // Tombol Perbarui (v3.2.39): muat ulang data dashboard lewat jalur
      // auto-reload yang sama (loadDashboardData + livereport di
      // index.php); bila fungsi itu tidak ada, muat ulang halaman.
      function mpRefreshDashboard(btn) {
        if (btn) btn.classList.add('is-spinning');
        if (typeof loadDashboardData === 'function') {
          loadDashboardData();
          if (typeof safeLoad === 'function') {
            safeLoad("#r_4", "./report/livereport.php?session=<?= $session ?>&_t=" + new Date().getTime(), "#r_4_inner");
          }
          setTimeout(function() { if (btn) btn.classList.remove('is-spinning'); }, 1200);
        } else {
          window.location.reload();
        }
      }
      // Tab Log/Penjualan dashboard (v3.2.38) — delegasi klik supaya
      // tetap bekerja sesudah fragment #r_3 dimuat ulang live.
      document.addEventListener('click', function(e) {
        var btn = e.target.closest ? e.target.closest('[data-mp-dash-tab]') : null;
        if (!btn) return;
        var card = btn.closest('.mp-card');
        if (!card) return;
        var target = btn.getAttribute('data-mp-dash-tab');
        var btns = card.querySelectorAll('[data-mp-dash-tab]');
        for (var i = 0; i < btns.length; i++) {
          var on = btns[i] === btn;
          btns[i].classList.toggle('is-active', on);
          btns[i].setAttribute('aria-selected', on ? 'true' : 'false');
        }
        var panels = card.querySelectorAll('[data-mp-dash-panel]');
        for (var j = 0; j < panels.length; j++) {
          panels[j].hidden = panels[j].getAttribute('data-mp-dash-panel') !== target;
        }
      });
    </script>
</div>
