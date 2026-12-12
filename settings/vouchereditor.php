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
error_reporting(0);
if (!isset($_SESSION["mikhmon"])) {
	header("Location:../admin.php?id=login");
	exit;
} else {
	$session = $_GET['session'];
    $save_error = '';

    include('../include/config.php');
    include('../include/readcfg.php');

    $url = $_SERVER['REQUEST_URI'];
    $telplate = $_GET['template'];
    if ($telplate == "default" || $telplate == "rdefault") {
        $telplatet = "template";
        $popup = "javascript:window.open('./voucher/vpreview.php?usermode=up&qr=no&session=" . $session . "','_blank','width=310,height=310')";
        $popupQR = "javascript:window.open('./voucher/vpreview.php?usermode=up&qr=yes&session=" . $session . "','_blank','width=310,height=310')";
    } elseif ($telplate == "thermal" || $telplate == "rthermal") {
        $telplatet = "template-thermal";
        $popup = "javascript:window.open('./voucher/vpreview.php?usermode=up&user=m&qr=no&session=" . $session . "','_blank','width=310,height=310')";
        $popupQR = "javascript:window.open('./voucher/vpreview.php?usermode=up&user=m&qr=yes&session=" . $session . "','_blank','width=310,height=310')";
    } elseif ($telplate == "small" || $telplate == "rsmall") {
        $telplatet = "template-small";
        $popup = "javascript:window.open('./voucher/vpreview.php?usermode=up&small=yes&qr=no&session=" . $session . "','_blank','width=310,height=310')";
        $popupQR = "javascript:window.open('./voucher/vpreview.php?usermode=up&small=yes&qr=yes&session=" . $session . "','_blank','width=310,height=310')";
    }
    if (isset($_POST['save'])) {
        include_once(__DIR__ . '/../include/csrf.php');
        csrf_verify();
        include_once('./src/Database.php');
        include_once('./src/Models/AppSettings.php');
        $settingsModel = new \App\Models\AppSettings();
        
        $template_key = '';
        if ($telplatet === 'template') {
            $template_key = 'template_default';
        } elseif ($telplatet === 'template-thermal') {
            $template_key = 'template_thermal';
        } elseif ($telplatet === 'template-small') {
            $template_key = 'template_small';
        }
        
        $data = ($_POST['editor']);

        // v3.2.31: template voucher kini format placeholder (tanpa eksekusi
        // kode). Tolak template yang masih memakai tag PHP / eval / backtick
        // / variabel $ — jangan simpan ke database MAUPUN file fisik.
        include_once(__DIR__ . '/../include/voucher_template.php');
        $template_errors = voucher_template_validate($data);
        if (!empty($template_errors)) {
            $save_error = 'Template tidak disimpan: ' . implode(' ', $template_errors);
        } else {
            // Save to Database Settings (Main Storage)
            if (!empty($template_key)) {
                $settingsModel->set($template_key, $data);
            }

            // Silently try to save to physical file as a backup, without dying on failure
            $template_file = './voucher/' . $telplatet . '.php';
            $handle = @fopen($template_file, 'w');
            if ($handle) {
                @fwrite($handle, $data);
                @fclose($handle);
            }
        }
    }
}
?>
<!-- Create a simple CodeMirror instance -->
<link rel="stylesheet" href="./css/editor.min.css?v=<?= @filemtime(__DIR__ . '/../css/editor.min.css') ?: 1 ?>">
<script src="./js/editor.min.js?v=<?= @filemtime(__DIR__ . '/../js/editor.min.js') ?: 1 ?>"></script>	


<div class="editor-row-flex mp-vouchereditor">
    <div class="editor-col-left">
        <div class="mp-card">
            <div class="mp-card-header">
                <h3><i class="fa fa-edit"></i> <?= $_template_editor ?></h3>
            </div>
            <div class="mp-card-body">
                <form autocomplete="off" method="post" action="">
                    <?php include_once(__DIR__ . '/../include/csrf.php'); echo csrf_field(); ?>
                    <?php if (!empty($save_error)) { ?>
                    <div style="background:#fef2f2;border:1px solid #b91c1c;color:#7f1d1d;padding:12px 14px;margin-bottom:16px;border-radius:8px;font-size:13px;"><?= htmlspecialchars($save_error, ENT_QUOTES, 'UTF-8'); ?></div>
                    <?php } ?>
                    <div class="editor-toolbar" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px; margin-bottom: 20px; border-bottom: 1px solid var(--border-color); padding-bottom: 16px;">
                        <div class="editor-toolbar-actions" style="display: flex; gap: 8px;">
                            <button type="submit" title="<?= $_save ?>" class="btn-editor-action bg-primary" name="save"><i class="fa fa-save"></i> <?= $_save ?></button>
                            <a class="btn-editor-action bg-success" href="<?= $popup?>" title="Logo"><i class="fa fa-image"></i> Logo</a>
                            <a class="btn-editor-action bg-success" href="<?= $popupQR?>" title="QR Code"><i class="fa fa-qrcode"></i> QR Code</a>
                        </div>
                        
                        <div class="editor-toolbar-selects" style="display: flex; gap: 14px; align-items: center;">
                            <div class="editor-select-group" style="display: flex; align-items: center; gap: 6px;">
                                <span style="font-size: 12px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px;">Template:</span>
                                <select class="editor-select-modern" onchange="window.location.href=this.value+'&session=<?= $session; ?>';">
                                    <option><?= ucfirst($telplate); ?></option>
                                    <option value="./admin.php?id=editor&template=default">Default</option>
                                    <option value="./admin.php?id=editor&template=thermal">Thermal</option>
                                    <option value="./admin.php?id=editor&template=small">Small</option>
                                </select>
                            </div>
                            
                            <div class="editor-select-group" style="display: flex; align-items: center; gap: 6px;">
                                <span style="font-size: 12px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px;">Reset:</span>
                                <select class="editor-select-modern" onchange="window.location.href=this.value+'&session=<?= $session; ?>';">
                                    <option><?= ucfirst($telplate); ?></option>
                                    <option value="./admin.php?id=editor&template=rdefault">Default</option>
                                    <option value="./admin.php?id=editor&template=rthermal">Thermal</option>
                                    <option value="./admin.php?id=editor&template=rsmall">Small</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    
                    <textarea class="bg-dark" id="editorMikhmon" name="editor" style="width:100%" height="700">
                        <?php
                        include_once('./src/Database.php');
                        include_once('./src/Models/AppSettings.php');
                        $settingsModel = new \App\Models\AppSettings();

                        // Bila simpan gagal validasi, tampilkan kembali isi
                        // yang baru dikirim supaya tidak hilang.
                        if (!empty($save_error) && isset($_POST['editor'])) {
                            echo htmlspecialchars($_POST['editor']);
                        } elseif ($telplate == "default") {
                            $db_val = $settingsModel->get('template_default');
                            echo !empty($db_val) ? htmlspecialchars($db_val) : htmlspecialchars(file_get_contents('./voucher/template.php'));
                        } elseif ($telplate == "thermal") {
                            $db_val = $settingsModel->get('template_thermal');
                            echo !empty($db_val) ? htmlspecialchars($db_val) : htmlspecialchars(file_get_contents('./voucher/template-thermal.php'));
                        } elseif ($telplate == "small") {
                            $db_val = $settingsModel->get('template_small');
                            echo !empty($db_val) ? htmlspecialchars($db_val) : htmlspecialchars(file_get_contents('./voucher/template-small.php'));
                        } elseif ($telplate == "rdefault") {
                            echo htmlspecialchars(file_get_contents('./voucher/default.php'));
                        } elseif ($telplate == "rthermal") {
                            echo htmlspecialchars(file_get_contents('./voucher/default-thermal.php'));
                        } elseif ($telplate == "rsmall") {
                            echo htmlspecialchars(file_get_contents('./voucher/default-small.php'));
                        }
                        ?>
                    </textarea>
                </form>
            </div>
        </div>
    </div>
    
    <div class="editor-col-right">
        <div class="mp-card" style="height: 100%;">
            <div class="mp-card-header">
                <h3>Variable</h3>
            </div>
            <div class="mp-card-body">
                <textarea id="var" class="variable-box-modern" readonly><?= file_get_contents('./voucher/variable.php'); ?></textarea>
            </div>
        </div>
    </div>
</div>

<script>
  if (typeof(Storage) !== "undefined") {
    var sessionElem = document.getElementById("MikhmonSession");
    if (sessionElem) {
      sessionStorage.setItem("MikhmonSession", sessionElem.innerHTML);
    }
  } else {
    notify("Please use Google Chrome");
  }

  var editor = CodeMirror.fromTextArea(document.getElementById("editorMikhmon"), {
    lineNumbers: true,
    matchBrackets: true,
    mode: "text/html",
    indentUnit: 4,
    indentWithTabs: true,
    lineWrapping: true,
    viewportMargin: Infinity,
    matchTags: { bothTags: true },
    extraKeys: { "Ctrl-J": "toMatchingTag" }
  });
  editor.setOption("theme", "material");
</script>
