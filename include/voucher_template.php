<?php
/*
 *  MikhPay — Voucher template engine (placeholder, tanpa eksekusi kode).
 *
 *  Menggantikan pemakaian eval pada voucher/print.php dan voucher/vpreview.php
 *  (v3.2.31). Template voucher kini HANYA substitusi placeholder dari
 *  allowlist + kondisional sederhana — tidak ada lagi kode PHP yang
 *  dieksekusi dari isi template yang disimpan admin.
 *
 *  Format baru:
 *    {{username}} {{password}} {{profile}} {{price}} {{validity}}
 *    {{timelimit}} {{datalimit}} {{comment}} {{hotspotname}} {{dnsname}}
 *    {{logo}} {{num}} {{date}}            -> disisipkan dengan escaping HTML
 *    {{qrcode}}                            -> HTML mentah (dibuat server,
 *                                             bukan input pengguna)
 *    {{#if vc}} ... {{#elif up}} ... {{else}} ... {{/if}}
 *    {{#if qr}} ... {{else}} ... {{/if}}
 *    Kondisi yang dikenal: vc (usermode=vc), up (usermode=up),
 *    qr (qr=yes). Kondisi tak dikenal bernilai false.
 *
 *  Template lama (campuran HTML + PHP, mis. <?= $username; ?> dan
 *  <?php if ($usermode == "vc") { ?>) tetap BISA dibaca lewat
 *  voucher_template_render_stored(): pola-pola yang dipakai template
 *  bawaan dikonversi otomatis di memori saat render — TANPA mengubah
 *  template yang tersimpan di database. Template lama yang memakai
 *  konstruksi PHP di luar pola yang dikenal TIDAK dirender; sebagai
 *  gantinya tampil pemberitahuan untuk ditinjau manual, dan aslinya
 *  disimpan sekali ke kunci backup (<kunci>_legacy_backup) supaya
 *  tidak hilang bila admin menimpa template di editor.
 *
 *  Ditulis agar kompatibel dengan PHP 5.x ke atas (array(), tanpa
 *  scalar type hint / null coalescing).
 */

if (!defined('VOUCHER_TEMPLATE_ENGINE')) {
define('VOUCHER_TEMPLATE_ENGINE', true);

/**
 * Allowlist placeholder. Nilai true = disisipkan mentah (HTML yang
 * dibuat server sendiri); false = di-escape dengan htmlspecialchars.
 */
function voucher_template_placeholders() {
    return array(
        'username'    => false,
        'password'    => false,
        'profile'     => false,
        'price'       => false,
        'validity'    => false,
        'timelimit'   => false,
        'datalimit'   => false,
        'comment'     => false,
        'hotspotname' => false,
        'dnsname'     => false,
        'logo'        => false,
        'num'         => false,
        'date'        => false,
        'qrcode'      => true,
    );
}

/** True bila template masih memakai sintaks PHP lama (<? ... ?>). */
function voucher_template_is_legacy($template) {
    return strpos($template, '<?') !== false || strpos($template, '?>') !== false;
}

/**
 * Validasi template format baru. Mengembalikan array pesan galat
 * (kosong = valid). Menolak semua yang bisa mengeksekusi kode:
 * tag PHP, eval, backtick, dan variabel $.
 */
function voucher_template_validate($template) {
    $errors = array();
    if (strpos($template, '<?') !== false || strpos($template, '?>') !== false) {
        $errors[] = 'Template tidak boleh memakai tag PHP (<?php, <?=, ?>). Pakai placeholder {{nama}}.';
    }
    if (strpos($template, '<%') !== false || strpos($template, '%>') !== false) {
        $errors[] = 'Template tidak boleh memakai tag ASP (<% ... %>).';
    }
    if (stripos($template, 'eval') !== false) {
        $errors[] = 'Template tidak boleh memakai eval.';
    }
    if (strpos($template, '`') !== false) {
        $errors[] = 'Template tidak boleh memakai backtick (`).';
    }
    if (strpos($template, '$') !== false) {
        $errors[] = 'Template tidak boleh memakai variabel $ (mis. $username). Pakai placeholder {{username}}.';
    }
    return $errors;
}

/**
 * Konversi template PHP lama ke format placeholder.
 * Mengembalikan string hasil konversi, atau false bila template memakai
 * konstruksi di luar pola yang dikenal ($reason diisi alasannya).
 * Pola yang dikenali = tepat yang dipakai template bawaan MikhPay:
 * echo <?= $var; ?> / <?php echo $var; ?>, tanggal
 * <?= date("Y-m-d h:i:sa") ?>, " [$num]", dan kondisional
 * if/elseif/else atas $usermode ("vc"/"up") dan $qr ("yes").
 */
function voucher_template_convert_legacy($template, &$reason = null) {
    $allowed = voucher_template_placeholders();
    $vars = array();
    foreach ($allowed as $name => $raw) {
        if ($name !== 'date') {
            $vars[] = $name;
        }
    }
    $var_alt = implode('|', $vars);

    $out = $template;

    /* Tanggal: <?= date("Y-m-d h:i:sa") ?> -> {{date}} */
    $out = preg_replace('/<\?=\s*date\(\s*["\']Y-m-d h:i:sa["\']\s*\)\s*\?>/i', '{{date}}', $out);

    /* Nomor voucher: <?= " [$num]"; ?> / <?php echo " [$num]"; ?> ->  [{{num}}] */
    $out = preg_replace('/<\?(?:php\s+echo|=)\s*["\'] \[\$num\]";\s*\?>/', ' [{{num}}]', $out);

    /* Echo variabel: <?= $var; ?>, <?= $var ?>, <?php echo $var; ?>, <?php echo $var ?> */
    $out = preg_replace_callback(
        '/<\?(?:php\s+echo|=)\s*\$(' . $var_alt . ')\s*;?\s*\?>/i',
        'voucher_template_convert_echo_cb',
        $out
    );

    /* Kondisional buka: <?php if ($usermode == "vc") { ?> -> {{#if vc}} */
    $out = preg_replace('/<\?php\s+if\s*\(\s*\$usermode\s*==\s*["\'](vc|up)["\']\s*\)\s*\{\s*\?>/i', '{{#if $1}}', $out);
    /* Kondisional buka: <?php if ($qr == "yes") { ?> -> {{#if qr}} */
    $out = preg_replace('/<\?php\s+if\s*\(\s*\$qr\s*==\s*["\']yes["\']\s*\)\s*\{\s*\?>/i', '{{#if qr}}', $out);
    /* elseif: <?php } elseif ($usermode == "up") { ?> -> {{#elif up}} */
    $out = preg_replace('/<\?php\s*\}\s*elseif\s*\(\s*\$usermode\s*==\s*["\'](vc|up)["\']\s*\)\s*\{\s*\?>/i', '{{#elif $1}}', $out);
    $out = preg_replace('/<\?php\s*\}\s*elseif\s*\(\s*\$qr\s*==\s*["\']yes["\']\s*\)\s*\{\s*\?>/i', '{{#elif qr}}', $out);
    /* else: <?php } else { ?> -> {{else}} */
    $out = preg_replace('/<\?php\s*\}\s*else\s*\{\s*\?>/i', '{{else}}', $out);
    /* Tutup ganda: <?php } } ?> -> {{/if}}{{/if}} (harus sebelum tutup tunggal) */
    $out = preg_replace('/<\?php\s*\}\s*\}\s*\?>/i', '{{/if}}{{/if}}', $out);
    /* Tutup tunggal: <?php } ?> -> {{/if}} */
    $out = preg_replace('/<\?php\s*\}\s*\?>/i', '{{/if}}', $out);

    // Sisa PHP apa pun = konstruksi tak dikenal -> gagal konversi.
    if (strpos($out, '<?') !== false || strpos($out, '?>') !== false) {
        $reason = 'masih ada tag PHP yang tidak dikenali';
        return false;
    }
    if (strpos($out, '$') !== false) {
        $reason = 'masih ada variabel $ yang tidak dikenali';
        return false;
    }
    if (strpos($out, '`') !== false || stripos($out, 'eval') !== false) {
        $reason = 'masih ada konstruksi berbahaya (eval/backtick)';
        return false;
    }
    return $out;
}

/** Callback echo untuk voucher_template_convert_legacy(). */
function voucher_template_convert_echo_cb($m) {
    return '{{' . strtolower($m[1]) . '}}';
}

/** Nilai kondisi vc/up/qr dari data voucher. */
function voucher_template_condition_values($data) {
    return array(
        'vc' => isset($data['usermode']) && $data['usermode'] === 'vc',
        'up' => isset($data['usermode']) && $data['usermode'] === 'up',
        'qr' => isset($data['qr']) && ($data['qr'] === 'yes' || $data['qr'] === true),
    );
}

/**
 * Render blok kondisional {{#if c}} A {{#elif d}} B {{else}} C {{/if}}
 * (mendukung bersarang). Segmen pertama yang kondisinya true yang
 * dirender; kondisi tak dikenal = false; {{else}} selalu true.
 */
function voucher_template_render_conditionals($template, $conds) {
    $out = '';
    $pos = 0;
    while (preg_match('/\{\{#if\s+([a-z_]+)\}\}/', $template, $m, PREG_OFFSET_CAPTURE, $pos)) {
        $start = $m[0][1];
        $open_len = strlen($m[0][0]);
        $out .= substr($template, $pos, $start - $pos);
        // Cari {{/if}} penutup + pemisah segmen di kedalaman 1.
        $depth = 1;
        $i = $start + $open_len;
        $segments = array();
        $seg_cond = $m[1][0];
        $seg_start = $start + $open_len;
        $end_pos = null;
        $end_len = 0;
        while ($depth > 0 && preg_match('/\{\{(#if\s+[a-z_]+|#elif\s+[a-z_]+|\/if|else)\}\}/', $template, $m2, PREG_OFFSET_CAPTURE, $i)) {
            $tag = $m2[1][0];
            $tag_pos = $m2[0][1];
            $tag_len = strlen($m2[0][0]);
            if (strpos($tag, '#if') === 0) {
                $depth++;
            } elseif ($tag === '/if') {
                $depth--;
                if ($depth === 0) {
                    $segments[] = array($seg_cond, substr($template, $seg_start, $tag_pos - $seg_start));
                    $end_pos = $tag_pos;
                    $end_len = $tag_len;
                }
            } elseif ($depth === 1 && strpos($tag, '#elif') === 0) {
                $segments[] = array($seg_cond, substr($template, $seg_start, $tag_pos - $seg_start));
                $seg_cond = trim(substr($tag, 5));
                $seg_start = $tag_pos + $tag_len;
            } elseif ($depth === 1 && $tag === 'else') {
                $segments[] = array($seg_cond, substr($template, $seg_start, $tag_pos - $seg_start));
                $seg_cond = true;
                $seg_start = $tag_pos + $tag_len;
            }
            $i = $tag_pos + $tag_len;
        }
        if ($end_pos === null) {
            // {{#if}} tanpa penutup: tampilkan apa adanya, jangan hang.
            $out .= substr($template, $start);
            return $out;
        }
        foreach ($segments as $seg) {
            $on = ($seg[0] === true) ? true : (!empty($conds[$seg[0]]));
            if ($on) {
                $out .= voucher_template_render_conditionals($seg[1], $conds);
                break;
            }
        }
        $pos = $end_pos + $end_len;
    }
    $out .= substr($template, $pos);
    return $out;
}

/**
 * Render template format placeholder dengan data voucher.
 * $data: username, password, profile, price, validity, timelimit,
 * datalimit, comment, hotspotname, dnsname, logo, num, qrcode,
 * usermode, qr. 'date' diisi engine sendiri.
 */
function voucher_template_render($template, $data) {
    if (!isset($data['date'])) {
        $data['date'] = date('Y-m-d h:i:sa');
    }
    $GLOBALS['voucher_template_render_data'] = $data;
    $conds = voucher_template_condition_values($data);
    $template = voucher_template_render_conditionals($template, $conds);
    return preg_replace_callback(
        '/\{\{([a-z_]+)\}\}/',
        'voucher_template_render_placeholder_cb',
        $template
    );
}

/** Callback placeholder; memakai $GLOBALS karena preg_replace_callback tanpa closure-state. */
function voucher_template_render_placeholder_cb($m) {
    $name = $m[1];
    $allowed = voucher_template_placeholders();
    if (!isset($allowed[$name])) {
        return $m[0];
    }
    $data = $GLOBALS['voucher_template_render_data'];
    $value = isset($data[$name]) ? (string) $data[$name] : '';
    if (!empty($allowed[$name])) {
        return $value;
    }
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/** Kartu pemberitahuan bila template lama tak bisa dikonversi. */
function voucher_template_review_notice($template_key) {
    $key = ($template_key === null || $template_key === '') ? 'template voucher' : $template_key;
    $key = htmlspecialchars($key, ENT_QUOTES, 'UTF-8');
    return '<div style="border:2px solid #b91c1c;padding:12px;margin:4px;max-width:320px;font-family:sans-serif;font-size:13px;color:#7f1d1d;background:#fef2f2;">'
        . '<strong>Template voucher perlu ditinjau manual.</strong><br>'
        . 'Template (' . $key . ') masih memakai kode PHP lama yang tidak bisa '
        . 'dikonversi otomatis, jadi voucher ini tidak dicetak demi keamanan. '
        . 'Salinan aslinya sudah disimpan sebagai backup. '
        . 'Perbaiki template di Pengaturan &rarr; Editor Voucher memakai format '
        . 'placeholder baru ({{username}}, {{password}}, dst).'
        . '</div>';
}

/**
 * Render template tersimpan (database / file) dengan baca ganda:
 * - Format placeholder baru -> render langsung.
 * - Format PHP lama -> konversi otomatis di memori (tanpa mengubah
 *   yang tersimpan); bila tak terkonversi -> kartu pemberitahuan +
 *   backup sekali ke kunci <template_key>_legacy_backup (bila
 *   $settingsModel diberikan).
 * Mengembalikan array('html' => ..., 'legacy' => bool,
 * 'converted' => bool, 'needs_review' => bool).
 */
function voucher_template_render_stored($template, $data, $template_key = null, $settingsModel = null) {
    if ($template === null || $template === '') {
        return array('html' => '', 'legacy' => false, 'converted' => false, 'needs_review' => false);
    }
    if (voucher_template_is_legacy($template)) {
        $reason = '';
        $converted = voucher_template_convert_legacy($template, $reason);
        if ($converted === false) {
            if ($template_key !== null && $template_key !== '' && $settingsModel !== null
                && method_exists($settingsModel, 'get') && method_exists($settingsModel, 'set')
            ) {
                $backup_key = $template_key . '_legacy_backup';
                $existing = $settingsModel->get($backup_key);
                if (empty($existing)) {
                    $settingsModel->set($backup_key, $template);
                }
            }
            error_log('MikhPay voucher template needs manual review: ' . (string) $template_key . ' (' . $reason . ')');
            return array('html' => voucher_template_review_notice($template_key), 'legacy' => true, 'converted' => false, 'needs_review' => true);
        }
        return array('html' => voucher_template_render($converted, $data), 'legacy' => true, 'converted' => true, 'needs_review' => false);
    }
    $errors = voucher_template_validate($template);
    if (!empty($errors)) {
        if ($template_key !== null && $template_key !== '' && $settingsModel !== null
            && method_exists($settingsModel, 'get') && method_exists($settingsModel, 'set')
        ) {
            $backup_key = $template_key . '_legacy_backup';
            $existing = $settingsModel->get($backup_key);
            if (empty($existing)) {
                $settingsModel->set($backup_key, $template);
            }
        }
        error_log('MikhPay voucher template needs manual review: ' . (string) $template_key . ' (validasi gagal)');
        return array('html' => voucher_template_review_notice($template_key), 'legacy' => false, 'converted' => false, 'needs_review' => true);
    }
    return array('html' => voucher_template_render($template, $data), 'legacy' => false, 'converted' => false, 'needs_review' => false);
}

} // defined(VOUCHER_TEMPLATE_ENGINE)
