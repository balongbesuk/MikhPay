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
}
?>
    
<div id="reloadHome">

    <!-- ═══ Welcome Banner ═══ -->
    <div class="dash-welcome">
      <div class="dash-welcome-content">
        <div>
          <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 8px; flex-wrap: wrap;">
            <div class="dash-welcome-tag" style="margin-bottom: 0 !important;"><?= $_active_connection ?></div>
            <div id="sync-status-badge" class="sync-status connected"><span class="status-dot connected"></span> <?= $_connected ?></div>
          </div>
          <h2><?= $board_name ?></h2>
          <div class="dash-welcome-badges">
            <span class="welcome-badge"><i class="fa fa-microchip"></i> <?= $model ?></span>
            <span class="welcome-badge"><i class="fa fa-code-fork"></i> v<?= $version ?></span>
            <span class="welcome-badge"><i class="fa fa-clock-o"></i> <?= $uptime ?></span>
          </div>
        </div>
        <div class="dash-welcome-time">
          <div class="time-big"><?= $time ?></div>
          <div class="time-date"><i class="fa fa-calendar"></i> <?= ucfirst($date) ?> &bull; <?= $timezone ?></div>
        </div>
      </div>
    </div>

    <!-- ═══ Kartu Atas (Fase 4) ═══ -->
    <div class="row" id="mpTopCards" style="display: flex !important; flex-wrap: wrap !important;">
      <!-- Pendapatan Hari Ini + Bulan Ini (r_4: dimuat ulang live dari report/livereport.php) -->
      <div id="r_4" <?= $lreport; ?>>
        <div class="col-3 col-box-6">
          <div class="box bg-green-modern">
            <div class="action-card-icon"><i class="fa fa-money"></i></div>
            <?php if ($_SESSION[$session.'sdate'] == $_SESSION[$session.'idhr']): ?>
            <div class="action-card-val"><?= $currency ?> <?= $_SESSION[$session.'dincome'] ?></div>
            <div class="action-card-label"><?= $_income_today ?></div>
            <div class="stat-sub-val"><?= $_SESSION[$session.'totalHr'] ?> voucher</div>
            <?php else: ?>
            <div id='loader'><i><span><i class='fa fa-circle-o-notch fa-spin'></i> <?= $_processing ?></span></i></div>
            <?php endif; ?>
          </div>
        </div>
        <div class="col-3 col-box-6">
          <div class="box bg-green-modern">
            <div class="action-card-icon"><i class="fa fa-line-chart"></i></div>
            <?php if ($_SESSION[$session.'sdate'] == $_SESSION[$session.'idhr']): ?>
            <div class="action-card-val"><?= $currency ?> <?= $_SESSION[$session.'mincome'] ?></div>
            <div class="action-card-label"><?= $_income_month ?></div>
            <div class="stat-sub-val"><?= $_SESSION[$session.'totalBl'] ?> voucher</div>
            <?php else: ?>
            <div id='loader'><i><span><i class='fa fa-circle-o-notch fa-spin'></i> <?= $_processing ?></span></i></div>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <!-- Pengguna Aktif -->
      <div class="col-3 col-box-6">
        <div class="box bg-blue-modern">
          <a onclick="cancelPage()" href="./?hotspot=active&session=<?= $session; ?>">
            <div class="action-card-icon"><i class="fa fa-laptop"></i></div>
            <div class="action-card-val"><?= $counthotspotactive; ?></div>
            <div class="action-card-label"><?= $_hotspot_active ?></div>
          </a>
        </div>
      </div>
      <!-- Antrean Tertunda (Billing) -->
      <div class="col-3 col-box-6">
        <div class="box bg-red-modern">
          <a onclick="cancelPage()" href="./admin.php?id=pending-transactions&tab=tab-pending">
            <div class="action-card-icon"><i class="fa fa-clock-o"></i></div>
            <div class="action-card-val"><?= $pendingCount; ?></div>
            <div class="action-card-label"><?= $_pending_queue ?></div>
          </a>
        </div>
      </div>
    </div>

    <!-- ═══ Status Router (r_1 — Fase 4: dua kartu lama digabung jadi satu) ═══ -->
    <div id="r_1">
      <div class="mp-card" id="mpRouterStatus">
        <div class="mp-card-header">
          <h3><i class="fa fa-microchip"></i> <?= $_system_resources ?></h3>
        </div>
        <div class="mp-card-body">
          <div class="sys-metric">
            <div class="metric-info">
              <span>CPU <strong id="cpuVal" data-val="<?= $cpu_load ?>"><?= $cpu_load ?><?= is_numeric($cpu_load) ? '%' : '' ?></strong></span>
              <canvas id="cpuSparkline" width="60" height="14"></canvas>
            </div>
            <div class="metric-bar"><div class="metric-bar-fill" style="width: <?= is_numeric($cpu_load) ? $cpu_load : 0 ?>%;"></div></div>
          </div>
          <div class="sys-metric" style="margin-top: 10px;">
            <div class="metric-info">
              <span>RAM <strong id="memVal" data-val="<?= $mem_pct ?>"><?= $mem_pct ?><?= is_numeric($mem_pct) ? '%' : '' ?></strong></span>
              <canvas id="memorySparkline" width="60" height="14"></canvas>
            </div>
            <div class="metric-bar"><div class="metric-bar-fill bg-emerald" style="width: <?= is_numeric($mem_pct) ? $mem_pct : 0 ?>%;"></div></div>
          </div>
          <div class="sys-metric" style="margin-top: 14px;">
            <div class="stat-title" style="margin-bottom: 6px;"><?= $_storage_memory ?></div>
            <div class="stat-main-val"><?= $free_mem_bytes ?> <span style="font-size:13px;color:var(--text-muted);font-weight:600;"><?= $_free_memory ?></span></div>
            <div class="metric-info" style="margin-top: 8px;">
              <span>HDD <?= $hdd_pct ?><?= is_numeric($hdd_pct) ? '%' : '' ?></span>
              <span style="color:var(--text-muted);"><?= $free_hdd_bytes ?> <?= $_free_hdd ?></span>
            </div>
            <div class="metric-bar"><div class="metric-bar-fill bg-amber" style="width: <?= is_numeric($hdd_pct) ? $hdd_pct : 0 ?>%;"></div></div>
          </div>
        </div>
      </div>
    </div>

    <!-- ═══ Main Content Row ═══ -->
    <div class="row">
      <div class="col-12">
        <!-- Hotspot Overview (r_2) -->
        <div id="r_2" class="mp-card card-hotspot-panel">
          <div class="mp-card-header">
            <h3><i class="fa fa-wifi"></i> <?= $_hotspot_overview ?></h3>
          </div>
          <div class="mp-card-body">
            <div class="row">
              <div class="col-3 col-box-6">
                <div class="box bg-blue-modern">
                  <a onclick="cancelPage()" href="./?hotspot=active&session=<?= $session; ?>">
                    <div class="action-card-icon"><i class="fa fa-laptop"></i></div>
                    <div class="action-card-val"><?= $counthotspotactive; ?></div>
                    <div class="action-card-label"><?= $_hotspot_active ?></div>
                  </a>
                </div>
              </div>
              <div class="col-3 col-box-6">
                <div class="box bg-green-modern">
                  <a onclick="cancelPage()" href="./?hotspot=users&profile=all&session=<?= $session; ?>">
                    <div class="action-card-icon"><i class="fa fa-users"></i></div>
                    <div class="action-card-val"><?= $countallusers; ?></div>
                    <div class="action-card-label"><?= $_hotspot_users ?></div>
                  </a>
                </div>
              </div>
              <div class="col-3 col-box-6">
                <div class="box bg-yellow-modern">
                  <a onclick="cancelPage()" href="./?hotspot-user=add&session=<?= $session; ?>">
                    <div class="action-card-icon"><i class="fa fa-user-plus"></i></div>
                    <div class="action-card-val"><i class="fa fa-plus"></i></div>
                    <div class="action-card-label"><?= $_add_user ?></div>
                  </a>
                </div>
              </div>
              <div class="col-3 col-box-6">
                <div class="box bg-red-modern">
                  <a onclick="cancelPage()" href="./?hotspot-user=generate&session=<?= $session; ?>">
                    <div class="action-card-icon"><i class="fa fa-ticket"></i></div>
                    <div class="action-card-val"><i class="fa fa-magic"></i></div>
                    <div class="action-card-label"><?= $_generate ?></div>
                  </a>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- Traffic Monitor -->
        <div class="mp-card" id="trafficCard">
          <div class="mp-card-header"><h3><i class="fa fa-area-chart"></i> <?= $_traffic ?></h3></div>
          <div class="mp-card-body">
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
                      text: '<?= $_interface ?> ' + interface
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
                      name: 'Tx',
                      data: [],
                      color: '#818cf8',
                      fillColor: {
                        linearGradient: { x1: 0, y1: 0, x2: 0, y2: 1 },
                        stops: [
                          [0, 'rgba(129, 140, 248, 0.25)'],
                          [1, 'rgba(129, 140, 248, 0)']
                        ]
                      },
                      marker: { symbol: 'circle' }
                    }, {
                      name: 'Rx',
                      data: [],
                      color: '#34d399',
                      fillColor: {
                        linearGradient: { x1: 0, y1: 0, x2: 0, y2: 1 },
                        stops: [
                          [0, 'rgba(52, 211, 153, 0.25)'],
                          [1, 'rgba(52, 211, 153, 0)']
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

        <!-- Monthly Sales Performance Chart -->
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
            // Live clock for welcome banner
            var welcomeTime = $('.dash-welcome-time .time-big');
            if (welcomeTime.length > 0) {
              var timeParts = welcomeTime.text().split(':');
              if (timeParts.length === 3) {
                var hours = parseInt(timeParts[0]);
                var minutes = parseInt(timeParts[1]);
                var seconds = parseInt(timeParts[2]);
                
                setInterval(function() {
                  seconds++;
                  if (seconds >= 60) {
                    seconds = 0;
                    minutes++;
                    if (minutes >= 60) {
                      minutes = 0;
                      hours++;
                      if (hours >= 24) {
                        hours = 0;
                      }
                    }
                  }
                  var hStr = (hours < 10 ? '0' : '') + hours;
                  var mStr = (minutes < 10 ? '0' : '') + minutes;
                  var sStr = (seconds < 10 ? '0' : '') + seconds;
                  welcomeTime.text(hStr + ':' + mStr + ':' + sStr);
                }, 1000);
              }
            }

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
      </div>  

    </div>

    <!-- ═══ Hotspot Log (r_3) — lebar penuh di bawah grafik (Fase 4) ═══ -->
    <div id="r_3" class="row">
      <div class="mp-card">
        <div class="mp-card-header">
          <h3><a onclick="cancelPage()" href="./?hotspot=log&session=<?= $session; ?>" title="Open Hotspot Log"><i class="fa fa-align-justify"></i> <?= $_hotspot_log ?></a></h3>
        </div>
        <div class="mp-card-body">
          <div style="padding: 0; height: <?= $logh; ?>;" class="mr-t-10 overflow" style="border:none !important; box-shadow:none !important;">
            <table class="table table-sm table-hover card-table-modern" style="font-size: 12px;">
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
      </div>
    </div>
</div>
