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
include_once('./include/env_config.php');

$is_qris_configured = isset($qris_mode) ? filter_var($qris_mode, FILTER_VALIDATE_BOOLEAN) : false;

$dbSessions = new \App\Models\RouterSession();
$sessionsCount = count($dbSessions->getAll());

$dbSettings = new \App\Models\AppSettings();
$portal_accent_color = $dbSettings->get('portal_accent_color', '#17966D');
if (!preg_match('/^#[0-9a-fA-F]{3,8}$/', (string)$portal_accent_color)) {
    $portal_accent_color = '#17966D';
}
?>

<style>
/* Gelombang 2h: seluruh gaya login dipindah ke css/modern-override.css.
   Tersisa dua aturan yang TIDAK bisa pindah ke CSS statis: --login-accent
   diisi warna aksen portal dinamis dari DB (portal_accent_color) dan
   dipakai semua aturan login lewat var(--login-accent); .wrapper adalah
   leluhur .login-page-wrapper sehingga tidak bisa dilingkupi per-halaman. */
.login-page-wrapper { --login-accent: <?= $portal_accent_color ?>; }
.wrapper {
    background: transparent !important;
    box-shadow: none !important;
}
</style>

<div class="login-page-wrapper">
    <!-- Left Panel (Visuals) -->
    <div class="login-left-panel">
        <div class="login-left-content">
            <div class="login-brand">
                <span class="login-logo-tile" aria-hidden="true">M</span>
                <h2 class="login-left-title">MikhPay</h2>
            </div>
            <p class="login-left-desc">Billing Hotspot & Router Manager dengan sistem pembayaran QRIS Mandiri. Manajemen terstruktur, cepat, dan aman tanpa potongan admin payment gateway.</p>
            
            <div class="login-left-stats">
                <div class="stat-card">
                    <span class="stat-icon"><i class="fa fa-server"></i></span>
                    <div class="stat-text">
                        <strong>Router Online</strong>
                        <span class="text-green"><i class="fa fa-circle"></i> Aktif &middot; <?= $sessionsCount ?> sesi router</span>
                    </div>
                </div>
                <div class="stat-card">
                    <span class="stat-icon"><i class="fa fa-credit-card"></i></span>
                    <div class="stat-text">
                        <strong>Pembayaran QRIS</strong>
                        <?php if ($is_qris_configured): ?>
                            <span class="text-green"><i class="fa fa-circle"></i> QRIS Mandiri Aktif</span>
                        <?php else: ?>
                            <span class="text-muted" style="color: #cbd5e1;">Belum dikonfigurasi</span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="left-panel-bg-blobs">
            <div class="left-blob left-blob-1"></div>
            <div class="left-blob left-blob-2"></div>
        </div>
    </div>
    
    <!-- Right Panel (Form) -->
    <div class="login-right-panel">
        <div class="login-form-container">

            <h1 class="login-form-title"><?= $_welcome ?? 'Selamat Datang' ?></h1>
            <p class="login-form-subtitle"><?= $_login_subtitle ?? 'Silakan masukkan akun administratif Anda' ?></p>
            
            <form action="" method="post">
                <?= csrf_field() ?>
                <div class="login-form-group">
                    <label class="login-field-label" for="_username"><?= $_login_username_label ?? 'Nama pengguna' ?></label>
                    <div class="login-input-wrap">
                        <i class="fa fa-user"></i>
                        <input class="login-input" type="text" name="user" id="_username" placeholder="<?= $_login_username_placeholder ?? 'masukkan nama pengguna' ?>" autocomplete="username" required autofocus>
                    </div>
                </div>
                
                <div class="login-form-group">
                    <label class="login-field-label" for="_password"><?= $_login_password_label ?? 'Kata sandi' ?></label>
                    <div class="login-input-wrap">
                        <i class="fa fa-lock"></i>
                        <input class="login-input" type="password" name="pass" id="_password" placeholder="<?= $_password ?? 'Kata sandi' ?>" autocomplete="current-password" required>
                        <i class="fa fa-eye password-toggle-icon" id="togglePassword"></i>
                    </div>
                </div>
                
                <button type="submit" name="login" class="login-submit-btn">
                    <span><?= $_login_button ?? 'Masuk' ?></span> <i class="fa fa-arrow-right"></i>
                </button>
            </form>

            <?php if (!empty($error)): ?>
                <?= $error; ?>
            <?php endif; ?>
            
            <div class="login-right-footer">
                <span>&copy; <?= date("Y") ?> <a href="https://github.com/balongbesuk/MikhPay" target="_blank">MikhPay</a> v<?= htmlspecialchars(defined('MIKHPAY_VERSION_SHORT') ? MIKHPAY_VERSION_SHORT : '3.2', ENT_QUOTES, 'UTF-8') ?>. All rights reserved.</span>
            </div>
        </div>
    </div>
</div>

<script>
$(document).ready(function() {
    // Add page class for body styling
    $('body').addClass('login-page');
    
    // Toggle password view
    $('#togglePassword').on('click', function() {
        const passwordField = $('#_password');
        const type = passwordField.attr('type') === 'password' ? 'text' : 'password';
        passwordField.attr('type', type);
        
        $(this).toggleClass('fa-eye fa-eye-slash');
    });
});
</script>
