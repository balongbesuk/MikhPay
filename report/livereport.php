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
// load session MikroTik
  $session = $_GET['session'];
// set  timezone
date_default_timezone_set($_SESSION['timezone']);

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
  $connected = $API->connect($iphost, $userhost, decrypt($passwdhost));
  
  // If connection failed, exit silently — safeLoad() will skip the empty response
  if (!$connected) {
    exit;
  }

  if ($livereport == "disable") {
    $logh = "457px";
    $lreport = "style='display:none;'";
    $col_class = "col-6";
  } else {
    $logh = "350px";
    $lreport = "style='display:block;'";
    $col_class = "col-4";
// get selling report
    $thisD = date("d");
    $thisM = strtolower(date("M"));
    $thisY = date("Y");

    if (strlen($thisD) == 1) {
      $thisD = "0" . $thisD;
    } else {
      $thisD = $thisD;
    }

    $idhr = $thisM . "/" . $thisD . "/" . $thisY;
    $idbl = $thisM . $thisY;

    $_SESSION[$session.'idhr'] = $idhr;

   /* $getSRHr = $API->comm("/system/script/print", array(
      "?source" => "$idhr",
    ));
    $TotalRHr = count($getSRHr);
    $_SESSION[$session.'totalHr'] = $TotalRHr;*/
    $getSRBl = $API->comm("/system/script/print", array(
      "?owner" => "$idbl",
    ));
    $TotalRBl = count($getSRBl);
    $_SESSION[$session.'totalBl'] = $TotalRBl;
/*
    for ($i = 0; $i < $TotalRHr; $i++) {

      $tHr += explode("-|-", $getSRHr[$i]['name'])[3];

    }*/
    // Agregat kartu KPI (v3.2.39) — sama seperti dashboard/home.php:
    // tren vs kemarin hanya bila kemarin masih bulan berjalan (data
    // script yang diambil bulan ini), rincian QRIS dari komentar
    // vc-QRIS-.../mengandung QRIS, sisanya Tunai.
    $mpTodayCount = 0; $mpTodayQris = 0; $mpTodayCash = 0;
    $mpYesterdayIncome = (date('Y-m', strtotime('-1 day')) === date('Y-m')) ? 0 : null;
    $mpTodayKey = date('Y-m-d');
    $mpYesterdayKey = date('Y-m-d', strtotime('-1 day'));
    foreach($getSRBl as $row){
      $mpParts = explode("-|-", $row['name']);
      $mpSaleTs = (count($mpParts) >= 2) ? strtotime($mpParts[0] . ' ' . $mpParts[1]) : false;
      $mpSaleDay = $mpSaleTs ? date('Y-m-d', $mpSaleTs) : '';
      $mpPrice = isset($mpParts[3]) ? (float)$mpParts[3] : 0;
      if ($mpSaleDay === $mpTodayKey) {
        $mpTodayCount++;
        if (isset($mpParts[8]) && stripos($mpParts[8], 'qris') !== false) {
          $mpTodayQris += $mpPrice;
        } else {
          $mpTodayCash += $mpPrice;
        }
      } elseif ($mpYesterdayIncome !== null && $mpSaleDay === $mpYesterdayKey) {
        $mpYesterdayIncome += $mpPrice;
      }
    
      if((explode("-|-", $row['name'])[0]) == $idhr){
         $tHr += explode("-|-", $row['name'])[3];
         $TotalRHr += count((array)$row['source']); /*Modif line add (array) by github https://github.com/MasKawer*/
 
       }
       $tBl += explode("-|-", $row['name'])[3];

      if($TotalRHr == ""){
        $TotalRHr = "0";
        $_SESSION[$session.'totalHr'] = "0";
      }else{
        $_SESSION[$session.'totalHr'] = $TotalRHr;
      }
      
    }
  }
}
?>
            <div id="r_4_inner" style="height: 100%;">
                      <?php 
                        if ($currency == in_array($currency, $cekindo['indo'])) {
                          $dincome = number_format((float)$tHr, 0, ",", ".");
                          $mincome = number_format((float)$tBl, 0, ",", ".");
                          $_SESSION[$session.'dincome'] = $dincome;
                          $_SESSION[$session.'mincome'] = $mincome;
                        }else{
                          $dincome = number_format((float)$tHr, 2);
                          $mincome = number_format((float)$tBl, 2);
                          $_SESSION[$session.'dincome'] = $dincome;
                          $_SESSION[$session.'mincome'] = $mincome;
                        }
                      ?>
              <?php
                $mpTrendPct = null;
                if (isset($mpYesterdayIncome) && $mpYesterdayIncome !== null && $mpYesterdayIncome > 0) {
                  $mpTrendPct = (int)round((((float)$tHr - $mpYesterdayIncome) / $mpYesterdayIncome) * 100);
                }
              ?>
              <!-- Pendapatan Hari Ini + Bulan Ini (v3.2.39: kartu KPI putih mockup, sama seperti home.php) -->
              <div class="mp-kpi mp-kpi-today">
                <div class="mp-kpi-top">
                  <span class="mp-icon-box"><i class="fa fa-money"></i></span>
                  <span class="mp-kpi-label"><?= $_income_today ?></span>
                  <?php if ($mpTrendPct !== null) { ?><span class="mp-trend <?= $mpTrendPct >= 0 ? 'is-up' : 'is-down' ?>"><?= $mpTrendPct >= 0 ? '▲' : '▼' ?> <?= abs($mpTrendPct) ?>% <?= $_from_yesterday ?></span><?php } ?>
                </div>
                <div class="mp-kpi-val is-green"><?= $currency ?><?= $dincome ?></div>
                <div class="mp-kpi-sub"><strong><?= isset($mpTodayCount) ? $mpTodayCount : $TotalRHr ?> <?= $_transactions ?></strong><?php if (!empty($mpTodayCount)) { ?> · <?= $_qris ?> <?= $currency ?><?= number_format($mpTodayQris, 0, ',', '.') ?> · <?= $_cash ?> <?= $currency ?><?= number_format($mpTodayCash, 0, ',', '.') ?><?php } ?></div>
              </div>
              <div class="mp-kpi mp-kpi-month">
                <div class="mp-kpi-top">
                  <span class="mp-icon-box"><i class="fa fa-calendar"></i></span>
                  <span class="mp-kpi-label"><?= $_income_month ?></span>
                </div>
                <div class="mp-kpi-val"><?= $currency ?><?= $mincome ?></div>
                <div class="mp-kpi-sub"><?= sprintf($_voucher_sold_month, $TotalRBl) ?></div>
              </div>
            </div>
