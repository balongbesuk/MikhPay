<?php
/*
 *  Copyright (C) 2018 Laksamadi Guko.
 *  Modified for MikhPay in 2026.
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
  exit;
}

// Parse local changelog.md safely to display in the about page
include_once(__DIR__ . '/version.php');
include_once(__DIR__ . '/csrf.php');
$changelogHtml = '';
$changelogPath = __DIR__ . '/../changelog.md';
if (file_exists($changelogPath)) {
    $rawContent = file_get_contents($changelogPath);
    // Basic Markdown parser for HTML rendering
    $htmlContent = htmlspecialchars($rawContent, ENT_QUOTES, 'UTF-8');
    
    // Convert headers
    $htmlContent = preg_replace('/^# (.*)$/m', '<h2 style="font-weight: 800; border-bottom: 2px solid var(--border-color); padding-bottom: 8px; margin-bottom: 20px; color: var(--text-bright);">$1</h2>', $htmlContent);
    $htmlContent = preg_replace('/^## (.*)$/m', '<h3 style="font-weight: 700; margin-top: 24px; margin-bottom: 12px; color: var(--text-bright);">$1</h3>', $htmlContent);
    $htmlContent = preg_replace('/^### (.*)$/m', '<h4 style="font-weight: 700; margin-top: 14px; margin-bottom: 8px; color: var(--primary);">$1</h4>', $htmlContent);
    
    // Convert links: [text](url) -> <a href="url" target="_blank">text</a>
    $htmlContent = preg_replace('/\[(.*?)\]\((.*?)\)/', '<a href="$2" target="_blank" style="color: var(--primary); font-weight: 600; text-decoration: none;">$1</a>', $htmlContent);
    
    // Convert bold: **text** -> <strong>text</strong>
    $htmlContent = preg_replace('/\*\*(.*?)\*\*/', '<strong style="color: var(--text-bright);">$1</strong>', $htmlContent);
    
    // Convert lists: - item -> <li>item</li>
    $htmlContent = preg_replace('/^- (.*)$/m', '<li style="margin-bottom: 6px; line-height: 1.6; color: var(--text-main);">$1</li>', $htmlContent);
    
    // Wrap consecutive list items in ul
    $htmlContent = preg_replace('/((?:<li.*?>.*?<\/li>\s*)+)/s', '<ul style="padding-left: 20px; margin: 10px 0;">$1</ul>', $htmlContent);
    
    // Convert horizontal line: --- -> <hr style="border: 0; border-top: 1px solid var(--border-color); margin: 20px 0;">
    $htmlContent = preg_replace('/^---$/m', '<hr style="border: 0; border-top: 1px solid var(--border-color); margin: 20px 0;">', $htmlContent);
    
    // Replace double newlines with single linebreaks
    $htmlContent = nl2br($htmlContent);
    
    // Strip empty lines and extra brs next to tags to clean up rendering
    $htmlContent = preg_replace('/<(ul|li|h2|h3|h4|hr|p)(.*?)><br \/>/i', '<$1$2>', $htmlContent);
    $htmlContent = preg_replace('/<\/li><br \/>/i', '</li>', $htmlContent);
    $htmlContent = preg_replace('/<\/ul><br \/>/i', '</ul>', $htmlContent);
    
    $changelogHtml = $htmlContent;
} else {
    $changelogHtml = '<p style="color: var(--text-muted);">Berkas changelog.md tidak ditemukan di root direktori.</p>';
}
?>
<style>
.about-row-flex {
    display: flex !important;
    gap: 24px !important;
    width: 100% !important;
    flex-wrap: wrap !important;
    box-sizing: border-box !important;
}
.about-col-flex {
    flex: 1 1 calc(50% - 12px) !important;
    min-width: 320px !important;
    box-sizing: border-box !important;
    display: flex !important;
    flex-direction: column !important;
}
.about-card {
    background: var(--bg-card) !important;
    border: 1px solid var(--border-color) !important;
    border-radius: 20px !important;
    box-shadow: 0 4px 20px rgba(0, 0, 0, 0.04) !important;
    padding: 28px !important;
    box-sizing: border-box !important;
    flex: 1 !important;
    display: flex !important;
    flex-direction: column !important;
}
.about-logo {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 32px;
    width: 64px;
    height: 64px;
    border-radius: 18px;
    background: var(--primary-glow) !important;
    color: var(--primary) !important;
    border: 1px solid var(--border-color) !important;
    margin-bottom: 16px;
}
.changelog-container {
    flex: 1;
    max-height: 480px;
    overflow-y: auto;
    background: var(--bg-body) !important;
    border: 1px solid var(--border-color) !important;
    border-radius: 14px;
    padding: 24px;
    font-size: 13.5px;
    box-sizing: border-box;
}
.about-list {
    list-style: none;
    padding: 0;
    margin: 20px 0;
}
.about-list li {
    padding: 8px 0;
    border-bottom: 1px solid var(--border-color);
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 14px;
    color: var(--text-main);
}
.about-list li strong {
    color: var(--text-muted);
    font-weight: 500;
}
.about-list li a {
    color: var(--primary);
    text-decoration: none;
    font-weight: 700;
}
.update-box {
    margin-top: 16px;
    margin-bottom: 8px;
    padding: 14px 16px;
    background: var(--bg-body) !important;
    border: 1px solid var(--border-color) !important;
    border-radius: 14px;
}
.btn-update-subtle {
    background: transparent;
    border: 1px solid var(--border-color);
    color: var(--text-main);
    padding: 6px 12px;
    border-radius: 8px;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.2s;
}
.btn-update-subtle:hover {
    background: var(--border-color);
}
.btn-update-action {
    background: #10b981;
    border: none;
    color: #ffffff;
    padding: 6px 14px;
    border-radius: 8px;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
    transition: all 0.2s;
    animation: updatePulse 2s infinite;
}
.btn-update-action:hover {
    background: #059669;
}
@keyframes updatePulse {
    0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.4); }
    70% { box-shadow: 0 0 0 6px rgba(16, 185, 129, 0); }
    100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
}
</style>

<div class="about-row-flex">
  <div class="about-col-flex">
    <div class="about-card">
      <div class="about-logo">
        <i class="fa fa-credit-card"></i>
      </div>
      <h2 style="font-weight: 800; color: var(--text-bright); margin: 0 0 6px 0; letter-spacing: -0.5px;">MikhPay v<?= htmlspecialchars(defined('MIKHPAY_VERSION_SHORT') ? MIKHPAY_VERSION_SHORT : '3.2', ENT_QUOTES, 'UTF-8') ?></h2>
      <p style="color: var(--text-muted); font-size: 13.5px; line-height: 1.6; margin: 0;">
        Billing Hotspot & Router Manager dengan sistem pembayaran QRIS Dinamis Mandiri. Aplikasi ini merupakan modifikasi modern dari basis MIKHMON v3 untuk mendukung transaksi asinkron bebas biaya gateway admin.
      </p>

      <!-- Widget Update In-App -->
      <div class="update-box">
        <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px;">
          <div>
            <div style="font-weight: 700; font-size: 13.5px; color: var(--text-bright); display: flex; align-items: center; gap: 6px;">
              <i class="fa fa-refresh" style="color: var(--primary);"></i> Pembaruan Sistem
            </div>
            <div id="updateStatusMsg" style="font-size: 12px; color: var(--text-muted); margin-top: 2px;">
              <i class="fa fa-circle-o-notch fa-spin"></i> Memeriksa versi terbaru...
            </div>
            <div id="updateLastPush" style="font-size: 11.5px; color: var(--text-muted); margin-top: 4px; display: none;"></div>
          </div>
          <div style="display: flex; gap: 8px;">
            <button type="button" id="btnCheckUpdate" onclick="checkMikhpayUpdate()" class="btn-update-subtle">
              <i class="fa fa-refresh"></i> Cek Ulang
            </button>
            <button type="button" id="btnApplyUpdate" onclick="applyMikhpayUpdate()" class="btn-update-action" style="display: none;">
              <i class="fa fa-cloud-download"></i> Perbarui Sekarang
            </button>
          </div>
        </div>
        <div id="updateNotesPreview" style="display: none; margin-top: 10px; padding: 10px 12px; background: var(--bg-card); border: 1px solid var(--border-color); border-radius: 8px; font-size: 12px; max-height: 120px; overflow-y: auto;"></div>
      </div>
      
      <ul class="about-list">
        <li>
          <strong>Author Asli (Mikhmon)</strong>
          <span>Laksamadi Guko</span>
        </li>
        <li>
          <strong>Developer (MikhPay)</strong>
          <span><a href="https://github.com/balongbesuk" target="_blank">Balongbesuk Dev</a></span>
        </li>
        <li>
          <strong>Repository Resmi</strong>
          <span><a href="https://github.com/balongbesuk/MikhPay" target="_blank">GitHub</a></span>
        </li>
        <li>
          <strong>Licence</strong>
          <span><a href="https://github.com/balongbesuk/MikhPay/blob/main/LICENSE" target="_blank">GPLv2</a></span>
        </li>
        <li>
          <strong>API RouterOS Class</strong>
          <span><a href="https://github.com/BenMenking/routeros-api" target="_blank">BenMenking Class</a></span>
        </li>
      </ul>
      
      <p style="font-size: 12.5px; color: var(--text-muted); line-height: 1.5; margin-top: 18px;">
        Terima kasih yang sebesar-besarnya untuk Laksamadi Guko atas pengembangan framework dasar Mikhmon, dan seluruh komunitas yang terus mendukung perbaikan aplikasi ini.
      </p>
      
      <div style="font-size: 12px; color: var(--text-muted); margin-top: 24px; border-top: 1px solid var(--border-color); padding-top: 14px; margin-top: auto;">
        Copyright &copy; 2018 Laksamadi Guko &bull; MikhPay modifications in 2026.
      </div>
    </div>
  </div>
  
  <div class="about-col-flex">
    <div class="about-card">
      <h3 style="font-weight: 800; color: var(--text-bright); margin: 0 0 16px 0; font-size: 18px; display: flex; align-items: center; gap: 8px;"><i class="fa fa-history" style="color: var(--primary);"></i> Pembaruan Sistem (Changelog)</h3>
      <div class="changelog-container">
        <?= $changelogHtml; ?>
      </div>
    </div>
  </div>
</div>

<script>
var updateCsrfToken = "<?= csrf_token() ?>";

function checkMikhpayUpdate() {
    var statusMsg = document.getElementById("updateStatusMsg");
    var lastPushEl = document.getElementById("updateLastPush");
    var btnCheck = document.getElementById("btnCheckUpdate");
    var btnApply = document.getElementById("btnApplyUpdate");
    var notesBox = document.getElementById("updateNotesPreview");

    statusMsg.innerHTML = '<i class="fa fa-circle-o-notch fa-spin"></i> Menghubungi GitHub...';
    lastPushEl.style.display = "none";
    btnCheck.disabled = true;

    fetch("./process/admin_system_update.php?action=check")
        .then(function(res) { return res.json(); })
        .then(function(data) {
            btnCheck.disabled = false;
            if (data.status === "success") {
                if (data.remote_commit_hash) {
                    var escMsg = (data.remote_commit_msg || '').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                    var pushInfo = '<i class="fa fa-git-square"></i> Push terakhir: <strong>' + data.remote_commit_hash + '</strong>';
                    if (data.remote_commit_date) pushInfo += ' &bull; ' + data.remote_commit_date;
                    if (escMsg) pushInfo += '<br><span style="opacity:0.85;">"' + escMsg + '"</span>';
                    lastPushEl.innerHTML = pushInfo;
                    lastPushEl.style.display = "block";
                }

                if (data.has_update) {
                    var label = (data.latest_version !== data.current_version)
                        ? 'Versi baru tersedia: v' + data.latest_version + ' (' + (data.release_date || 'terbaru') + ')'
                        : 'Pembaruan commit baru tersedia (' + (data.remote_commit_hash || 'terbaru') + ')';
                    statusMsg.innerHTML = '<span style="color: #10b981; font-weight: 700;"><i class="fa fa-arrow-circle-up"></i> ' + label + '</span>';
                    btnApply.style.display = "inline-flex";
                    btnApply.innerHTML = '<i class="fa fa-cloud-download"></i> Update Sekarang';
                    if (data.notes) {
                        notesBox.style.display = "block";
                        notesBox.innerHTML = '<strong>Catatan Rilis Baru:</strong><br><pre style="white-space: pre-wrap; margin: 4px 0 0 0; font-family: inherit;">' + data.notes.replace(/</g, '&lt;').replace(/>/g, '&gt;') + '</pre>';
                    }
                } else {
                    statusMsg.innerHTML = '<span style="color: #10b981;"><i class="fa fa-check-circle"></i> Sistem sudah mutakhir (v' + data.current_version + ').</span>';
                    btnApply.style.display = "none";
                    notesBox.style.display = "none";
                }
            } else {
                statusMsg.innerHTML = '<span style="color: #ef4444;"><i class="fa fa-exclamation-triangle"></i> ' + (data.message || 'Gagal memeriksa') + '</span>';
            }
        })
        .catch(function(err) {
            btnCheck.disabled = false;
            statusMsg.innerHTML = '<span style="color: #ef4444;"><i class="fa fa-exclamation-triangle"></i> Gagal koneksi ke server updater.</span>';
        });
}

function applyMikhpayUpdate() {
    if (!confirm("Apakah Anda yakin ingin memperbarui MikhPay sekarang?\n\nProses ini akan memperbarui file sistem ke versi rilis terbaru tanpa mengubah file konfigurasi (.env.php), database sesi router, atau data transaksi.")) {
        return;
    }

    var statusMsg = document.getElementById("updateStatusMsg");
    var btnCheck = document.getElementById("btnCheckUpdate");
    var btnApply = document.getElementById("btnApplyUpdate");

    btnCheck.disabled = true;
    btnApply.disabled = true;
    btnApply.innerHTML = '<i class="fa fa-circle-o-notch fa-spin"></i> Memperbarui...';
    statusMsg.innerHTML = '<i class="fa fa-circle-o-notch fa-spin"></i> Sedang mengunduh dan menerapkan pembaruan sistem...';

    var formData = new FormData();
    formData.append("_csrf_token", updateCsrfToken);
    formData.append("action", "apply");

    fetch("./process/admin_system_update.php?action=apply", {
        method: "POST",
        body: formData
    })
    .then(function(res) { return res.json(); })
    .then(function(data) {
        if (data.status === "success") {
            statusMsg.innerHTML = '<span style="color: #10b981; font-weight: 700;"><i class="fa fa-check-circle"></i> ' + data.message + '</span>';
            btnApply.style.display = "none";
            setTimeout(function() {
                window.location.reload();
            }, 2000);
        } else {
            btnCheck.disabled = false;
            btnApply.disabled = false;
            btnApply.innerHTML = '<i class="fa fa-cloud-download"></i> Coba Lagi';
            statusMsg.innerHTML = '<span style="color: #ef4444;"><i class="fa fa-times-circle"></i> ' + (data.message || 'Pembaruan gagal') + '</span>';
            if (data.log) {
                alert("Detail Log: " + data.log);
            }
        }
    })
    .catch(function(err) {
        btnCheck.disabled = false;
        btnApply.disabled = false;
        btnApply.innerHTML = '<i class="fa fa-cloud-download"></i> Coba Lagi';
        statusMsg.innerHTML = '<span style="color: #ef4444;"><i class="fa fa-times-circle"></i> Terjadi kesalahan jaringan saat proses pembaruan.</span>';
    });
}

document.addEventListener("DOMContentLoaded", function() {
    checkMikhpayUpdate();
});
</script>
