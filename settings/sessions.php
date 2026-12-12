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

// hide all error
error_reporting(0);
if (!isset($_SESSION["mikhmon"])) {
  header("Location:../admin.php?id=login");
} else {

// array color
  $color = array('1' => 'bg-blue', 'bg-indigo', 'bg-purple', 'bg-pink', 'bg-red', 'bg-yellow', 'bg-green', 'bg-teal', 'bg-cyan', 'bg-grey', 'bg-light-blue');

  if (isset($_POST['save'])) {
    include_once(__DIR__ . '/../include/csrf.php');
    csrf_verify();

    $suseradm = ($_POST['useradm']);
    $spassadm = ($_POST['passadm']);
    $qrbt = ($_POST['qrbt']);

    $dbSettings = new \App\Models\AppSettings();
    if (!empty($spassadm)) {
        $spassadm_hash = password_hash($spassadm, PASSWORD_BCRYPT);
        $dbSettings->saveAdminCredentials($suseradm, $spassadm_hash);
    } else {
        $adminCreds = $dbSettings->getAdminCredentials();
        $dbSettings->saveAdminCredentials($suseradm, $adminCreds['password_hash']);
    }
    $dbSettings->set('quick_print_qr', $qrbt);
  
    echo "<script>window.location='./admin.php?id=sessions'</script>";
  }

}
?>
<script>
  function togglePass() {
    var x = document.getElementById('passadm');
    var icon = document.getElementById('pass-icon');
    if (!x) return;
    if (x.type === 'password') {
      x.type = 'text';
      if (icon) icon.className = 'fa fa-eye-slash';
    } else {
      x.type = 'password';
      if (icon) icon.className = 'fa fa-eye';
    }
  }
  function Pass(id){
    var x = document.getElementById(id);
    if (x && x.type === 'password') {
      x.type = 'text';
    } else if (x) {
      x.type = 'password';
    }
  }
</script>

<div class="row mp-settings-page">
	<div class="col-12">
  	<div class="mp-card">
  		<div class="mp-card-header">
  			<h3 class="card-title"><i class="fa fa-gear"></i> <?= $_admin_settings ?> &nbsp; | &nbsp;&nbsp;<i onclick="location.reload();" class="fa fa-refresh pointer " title="Reload data"></i></h3>
  		</div>
      <div class="mp-card-body">
        <div class="settings-row-flex">
          <div class="settings-col-flex">
            <div class="mp-card" style="margin: 0 !important;">
              <div class="mp-card-header">
                <h3 class="card-title"><i class="fa fa-server"></i> <?= $_router_list ?></h3>
              </div>
            <div class="mp-card-body">
            
            <div class="router-grid-container">
              <?php
              $dbSessions = new \App\Models\RouterSession();
              $sessionsList = $dbSessions->getAll();
              foreach ($sessionsList as $sessionData) {
                $value = $sessionData['session_name'];
                $s_val = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
                $u_val = urlencode($value);
                ?>
                <div class="session-card-modern session-card" data-session="<?= $s_val; ?>">
                  <div class="session-card-header">
                    <div class="session-card-meta">
                      <div class="session-icon-avatar">
                        <i class="fa fa-server"></i>
                      </div>
                      <div class="session-title-details">
                        <h4><?= htmlspecialchars($sessionData['hotspot_name'] ?: $value); ?></h4>
                        <span class="session-name-tag">Sesi: <strong><?= $s_val; ?></strong></span>
                      </div>
                    </div>
                    <div class="session-status-badge">
                      <span class="status-indicator">
                        <span class="dot-pulse" style="width: 8px; height: 8px; border-radius: 50%; background: #9CA3AF; display: inline-block;"></span>
                        <span class="status-text"><?= $_checking ?></span>
                      </span>
                    </div>
                  </div>
                  
                  <div class="session-card-body">
                    <div class="metric-pill">
                      <div class="metric-pill-icon cpu-icon"><i class="fa fa-microchip"></i></div>
                      <div class="metric-pill-info">
                        <span class="metric-pill-label"><?= $_cpu_load ?></span>
                        <strong class="metric-cpu">-</strong>
                      </div>
                    </div>
                    
                    <div class="metric-pill">
                      <div class="metric-pill-icon users-icon"><i class="fa fa-users"></i></div>
                      <div class="metric-pill-info">
                        <span class="metric-pill-label"><?= $_hotspot_active ?></span>
                        <strong class="metric-active">-</strong>
                      </div>
                    </div>
                    
                    <div class="metric-pill">
                      <div class="metric-pill-icon uptime-icon"><i class="fa fa-clock-o"></i></div>
                      <div class="metric-pill-info">
                        <span class="metric-pill-label"><?= $_uptime ?></span>
                        <strong class="metric-uptime">-</strong>
                      </div>
                    </div>
                  </div>
                  
                  <div class="session-card-footer">
                    <span class="connect pointer action-btn btn-open" id="<?= $s_val; ?>"><i class="fa fa-external-link"></i> <?= $_open ?></span>
                    <a class="action-btn btn-edit" href="./admin.php?id=settings&session=<?= $u_val; ?>"><i class="fa fa-edit"></i> <?= $_edit ?></a>
                    <a class="action-btn btn-delete" href="javascript:void(0)" onclick="mpConfirm('Hapus Sesi Router', 'Hapus data sesi router <?= $s_val; ?>? Tindakan ini tidak dapat dibatalkan.', 'Ya, Hapus', function(){postpage('./admin.php?id=remove-session&session=<?= $u_val; ?>');}); return false;"><i class="fa fa-remove"></i> <?= $_delete ?></a>
                  </div>
                </div>
              <?php
              }
              if (empty($sessionsList)) { echo '<div class="mp-empty mp-empty-sm"><i class="fa fa-server"></i><strong>'.$_no_session_title.'</strong><span>'.$_no_session_desc.'</span></div>'; }
              ?>
            </div>
            </div>
            </div>
          </div>
          <div class="settings-col-flex">
          <form autocomplete="off" method="post" action="" style="display: flex; flex-direction: column; flex: 1;">
            <?= function_exists('csrf_field') ? csrf_field() : '' ?>
            <div class="mp-card" style="margin: 0 !important; height: 100%; display: flex; flex-direction: column;">
              <div class="mp-card-header" style="padding: 14px 20px !important;">
                <h3 class="card-title"><i class="fa fa-user-circle"></i> <?= $_admin ?></h3>
              </div>
            <div class="mp-card-body" style="flex: 1;">
                        
            <div style="padding: 10px 0;">
              
              <div class="form-field-group">
                <label class="mp-label" for="useradm"><?= $_user_name ?></label>
                <input class="form-control mp-input" id="useradm" type="text" name="useradm" placeholder="Username Admin" value="<?= htmlspecialchars($useradm, ENT_QUOTES, 'UTF-8'); ?>" required="1"/>
              </div>
              
              <div class="form-field-group">
                <label class="mp-label" for="passadm"><?= $_password ?> <?= ($langid == 'id') ? '(Kosongkan jika tidak diubah)' : '(Leave blank if unchanged)' ?></label>
                <div class="modern-password-wrapper">
                  <input class="form-control mp-input" id="passadm" type="password" name="passadm" placeholder="Password Admin baru"/>
                  <button type="button" class="password-toggle-btn" onclick="togglePass();" title="Tampilkan Password">
                    <i id="pass-icon" class="fa fa-eye"></i>
                  </button>
                </div>
              </div>

              <div class="form-field-group">
                <label class="mp-label" for="qrbt"><?= $_quick_print ?> QR</label>
                <select class="form-control mp-input" name="qrbt" id="qrbt">
                  <option value="enable" <?= ($qrbt === 'enable') ? 'selected' : '' ?>>enable</option>
                  <option value="disable" <?= ($qrbt === 'disable') ? 'selected' : '' ?>>disable</option>
                </select>
              </div>

              <div class="mp-action-row-wrap" style="display: flex; justify-content: space-between; align-items: center; margin-top: 24px;">
                <div id="loadV" style="font-size: 12px; color: var(--text-muted);">v<?= htmlspecialchars($_SESSION['v'] ?? '', ENT_QUOTES, 'UTF-8'); ?> </div>
                <div class="mp-action-row" style="display: flex; gap: 8px;">
                  <button type="submit" name="save" class="btn-modern-action btn-save"><?= $_save ?></button>
                  <div class="btn-modern-action btn-reload pointer" onclick="location.reload();" title="<?= $_reload_data ?>"><i class="fa fa-refresh"></i></div>
                </div>
              </div>
              <div><b id="newVer" class="text-green"></b></div>
            </div>
            </div>
            </div>
          </form>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
document.addEventListener("DOMContentLoaded", function() {
    // Perform status checking for each session card
    document.querySelectorAll('.session-card').forEach(function(card) {
        var sessionName = card.getAttribute('data-session');
        var dot = card.querySelector('.dot-pulse');
        var statusText = card.querySelector('.status-text');
        var metricCpu = card.querySelector('.metric-cpu');
        var metricActive = card.querySelector('.metric-active');
        var metricUptime = card.querySelector('.metric-uptime');
        
        // Add pulse animation class to dot during loading
        dot.style.animation = "pulse-dot-checking 1.2s infinite ease-in-out";
        
        fetch('./dashboard/session_status.php?session=' + encodeURIComponent(sessionName))
            .then(response => response.json())
            .then(data => {
                dot.style.animation = "none";
                if (data.status === "online") {
                    dot.style.background = "#10B981"; // Emerald green
                    statusText.innerText = "Online";
                    statusText.style.color = "#10B981";
                    
                    metricCpu.innerText = data.cpu;
                    metricActive.innerText = data.active_users + " / " + data.total_users;
                    metricUptime.innerText = data.uptime;
                    metricUptime.title = data.uptime;
                } else {
                    dot.style.background = "#EF4444"; // Red
                    statusText.innerText = "Offline";
                    statusText.style.color = "#EF4444";
                    
                    metricCpu.innerText = "Offline";
                    metricActive.innerText = "Offline";
                    metricUptime.innerText = "Offline";
                }
            })
            .catch(err => {
                dot.style.animation = "none";
                dot.style.background = "#EF4444";
                statusText.innerText = "Offline";
                statusText.style.color = "#EF4444";
                
                metricCpu.innerText = "Error";
                metricActive.innerText = "Error";
                metricUptime.innerText = "Error";
            });
    });
});
</script>









