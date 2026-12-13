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
ini_set('max_execution_time', 300);

if (!isset($_SESSION["mikhmon"])) {
  header("Location:../admin.php?id=login");
} else {

  $proplist = array(".proplist" => ".id,server,name,password,profile,mac-address,uptime,bytes-in,bytes-out,comment");

  // Pencarian server-side (sebelum paginasi) — kotak cari lama hanya menyaring
  // 50 baris halaman aktif di browser, pengguna urutan >50 tidak pernah ketemu.
  $search = isset($_GET['q']) ? trim((string)$_GET['q']) : "";
  // Profil kosong = tampilkan semua, jangan query ?profile= kosong ke router.
  if ($prof == "" && $comm == "") {
    $prof = "all";
  }

  if ($prof == "all" || $prof == "") {
    $getuser = $API->comm("/ip/hotspot/user/print", $proplist);
    $TotalReg = count($getuser);
    $counttuser = $TotalReg;

  } elseif ($prof != "all") {
    $getuser = $API->comm("/ip/hotspot/user/print", array_merge(array(
      "?profile" => "$prof",
    ), $proplist));
    $TotalReg = count($getuser);
    $counttuser = $TotalReg;

  }
  if ($comm != "") {
    $is_group = (strpos($comm, "QRIS-") !== false || strpos($comm, "API-Retry") !== false);
    if ($is_group) {
      $all_users = $API->comm("/ip/hotspot/user/print", $proplist);
      $getuser = array();
      if (is_array($all_users)) {
        foreach ($all_users as $usr) {
          if (isset($usr['comment']) && strpos($usr['comment'], $comm) === 0) {
            $getuser[] = $usr;
          }
        }
      }
    } else {
      $getuser = $API->comm("/ip/hotspot/user/print", array_merge(array(
        "?comment" => "$comm",
      ), $proplist));
    }
    $TotalReg = count($getuser);
    $counttuser = $TotalReg;
  }
  $exp = $_GET['exp'];
  if ($exp != "") {
    $getuser = $API->comm("/ip/hotspot/user/print", array_merge(array(
      "?limit-uptime" => "1s",
    ), $proplist));
    $TotalReg = count($getuser);
    $counttuser = $TotalReg;
    
  }
  // Daftar komentar dropdown diambil dari daftar sebelum pencarian,
  // supaya pilihan komentar tidak ikut menyempit saat mencari.
  $users_for_comment = is_array($getuser) ? $getuser : array();
  if ($search !== "" && is_array($getuser)) {
    $getuser = array_values(array_filter($getuser, function ($usr) use ($search) {
      foreach (array('name', 'comment', 'profile', 'mac-address') as $field) {
        if (isset($usr[$field]) && stripos((string)$usr[$field], $search) !== false) {
          return true;
        }
      }
      return false;
    }));
    $TotalReg = count($getuser);
    $counttuser = $TotalReg;
  }
  // Pagination: 50 baris per halaman (render sekaligus memberatkan HP admin).
  $users_per_page = 50;
  $users_page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
  $users_total_pages = max(1, (int)ceil($TotalReg / $users_per_page));
  if ($users_page > $users_total_pages) $users_page = $users_total_pages;
  $users_offset = ($users_page - 1) * $users_per_page;
  $users_end = min($users_offset + $users_per_page, $TotalReg);
  $getprofile = $API->comm("/ip/hotspot/user/profile/print");
  $TotalReg2 = count($getprofile);
}
?>


<div class="row mp-users">
<div class="col-12">
<div class="mp-card">
<div class="mp-card-header" style="padding: 16px 24px !important;">
    <div class="header-actions-wrapper">
        <h3 style="margin: 0;"><i class="fa fa-users"></i> <?= $_users ?>
            <?php if ($counttuser == 0 && $search === "" && $comm == "" && $exp != "1" && $prof != "all") {
              // Profil tertentu kosong: kembali ke semua. Saat mencari/filter
              // aktif hasil kosong ditampilkan apa adanya, tidak mental.
              echo "<script>window.location='./?hotspot=users&profile=all&session=" . $session . "</script>";
            } ?>
            <small id="loader" style="display: none;" ><i><i class='fa fa-circle-o-notch fa-spin'></i> <?= $_processing ?> </i></small>
        </h3>
        
        <div class="gen-actions-wrapper" style="display: flex; gap: 8px; flex-wrap: wrap;">
          <a href="./?hotspot-user=add&session=<?= $session; ?>" class="btn-modern-filter-action btn-accent"><i class="fa fa-user-plus"></i> <?= $_add ?></a>
          <a href="./?hotspot-user=generate&session=<?= $session; ?>" class="btn-modern-filter-action btn-secondary"><i class="fa fa-users"></i> <?= $_generate ?></a>
          <a href="<?= str_replace("=users", "=export-users", $url); ?>&export=script" class="btn-modern-filter-action btn-secondary" title="Script"><i class="fa fa-download"></i> Script</a>
          <a href="<?= str_replace("=users", "=export-users", $url); ?>&export=csv" class="btn-modern-filter-action btn-secondary" title="CSV"><i class="fa fa-download"></i> CSV</a>
        </div>
    </div>
</div>
<div class="mp-card-body">
  <div class="filter-row-flex">
    <div class="filter-inputs-group">
      <form method="get" action="./" style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
        <input type="hidden" name="hotspot" value="users">
        <?php if ($comm != "") { ?>
        <input type="hidden" name="comment" value="<?= htmlspecialchars($comm, ENT_QUOTES, 'UTF-8'); ?>">
        <?php } else { ?>
        <input type="hidden" name="profile" value="<?= htmlspecialchars($prof != "" ? $prof : "all", ENT_QUOTES, 'UTF-8'); ?>">
        <?php } ?>
        <?php if ($exp == "1") { ?>
        <input type="hidden" name="exp" value="1">
        <?php } ?>
        <input type="hidden" name="session" value="<?= htmlspecialchars($session, ENT_QUOTES, 'UTF-8'); ?>">
        <input id="searchUsers" name="q" type="text" class="filter-control-modern" placeholder="<?= $_search ?>" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>">
        <button type="submit" class="btn-modern-filter-action btn-secondary" title="<?= $_search ?>"><i class="fa fa-search"></i> <?= $_search ?></button>
        <?php if ($search !== "") {
          $clear_qs = array('hotspot' => 'users', 'session' => $session);
          if ($comm != "") { $clear_qs['comment'] = $comm; } else { $clear_qs['profile'] = ($prof != "" ? $prof : "all"); }
          if ($exp == "1") { $clear_qs['exp'] = "1"; }
        ?>
        <a href="./?<?= htmlspecialchars(http_build_query($clear_qs), ENT_QUOTES, 'UTF-8'); ?>" class="btn-modern-filter-action btn-secondary" title="<?= $_show_all ?>">&times;</a>
        <?php } ?>
      </form>
      
      <select class="filter-control-modern" onchange="location = this.value; loader()" title="<?= $_filter ?>: <?= $_profile ?>">
        <option value="./?hotspot=users&profile=all&session=<?= $session; ?><?= $search !== "" ? "&q=" . urlencode($search) : ""; ?>"><?= $_profile ?> </option>
        <option value="./?hotspot=users&profile=all&session=<?= $session; ?><?= $search !== "" ? "&q=" . urlencode($search) : ""; ?>"<?= ($prof == "all" || $prof == "") && $comm == "" ? " selected" : ""; ?>><?= $_show_all ?></option>
        <?php
        for ($i = 0; $i < $TotalReg2; $i++) {
          $profile = $getprofile[$i];
          $pname = $profile['name'];
          echo "<option value='./?hotspot=users&profile=" . urlencode($pname) . "&session=" . $session . ($search !== "" ? "&q=" . urlencode($search) : "") . "'" . ($prof === $pname ? " selected" : "") . ">" . htmlspecialchars($pname, ENT_QUOTES, 'UTF-8') . "</option>";
        }
        ?>
      </select>

      <select class="filter-control-modern" id="comment" name="comment" onchange="location = './?hotspot=users&comment='+ encodeURIComponent(this.value) +'&session=<?= $session;?><?= $search !== "" ? "&q=" . urlencode($search) : ""; ?>';">
        <?php
        if ($comm != "") {
        } else {
          echo "<option value=''>".$_comment."</option>";
        }
        $acomment_arr = array();
        $comment_total = count($users_for_comment);
        for ($i = 0; $i < $comment_total; $i++) {
          $ucomment = $users_for_comment[$i]['comment'];
          $uprofile = $users_for_comment[$i]['profile'];
          
          $group_comment = $ucomment;
          if (strpos($ucomment, "QRIS-") !== false) {
             $parts = explode("-", $ucomment);
             if (count($parts) > 3) {
                 array_pop($parts); // remove date
                 array_pop($parts); // remove timestamp
                 $group_comment = implode("-", $parts);
             }
          } elseif (strpos($ucomment, "API-Retry-") !== false) {
             $group_comment = "vc-API-Retry";
          }
          
          $is_qris = (strpos($group_comment, "QRIS-") !== false || strpos($group_comment, "API-Retry") !== false);
          $is_standard = is_numeric(substr($group_comment, 3, 3));
          
          if ($is_standard || $is_qris) {
             $acomment_arr[] = $group_comment . "#" . $uprofile;
          }
        }

        $comments = array_count_values($acomment_arr);
        foreach ($comments as $tcomment => $value) {
          $clean_comment = explode("#", $tcomment)[0];
          $uprof = explode("#", $tcomment)[1];
          echo "<option value='" . htmlspecialchars($clean_comment, ENT_QUOTES, 'UTF-8') . "'" . ($comm === $clean_comment ? " selected" : "") . ">". htmlspecialchars($clean_comment, ENT_QUOTES, 'UTF-8')." ".htmlspecialchars($uprof, ENT_QUOTES, 'UTF-8'). " [".$value. "]</option>";
        }
        ?>
      </select>
    </div>
 
    <div class="filter-actions-group">
      <?php if ($comm != "") { ?>
        <button class="btn-modern-filter-action btn-danger" onclick="mpConfirm('Hapus Pengguna', 'Hapus semua pengguna dengan komentar (<?= addslashes($comm); ?>)? Tindakan ini tidak dapat dibatalkan.', 'Ya, Hapus', function(){postpage('./?remove-hotspot-user-by-comment=<?= urlencode($comm); ?>&session=<?= $session; ?>');loader();}); return false;" title="Remove user by comment <?= htmlspecialchars($comm, ENT_QUOTES); ?>"><i class="fa fa-trash"></i> <?= $_by_comment ?></button>
      <?php } else if ($exp == "1") { ?>
        <button class="btn-modern-filter-action btn-danger" onclick="mpConfirm('Hapus Pengguna Kedaluwarsa', 'Hapus semua pengguna yang sudah kedaluwarsa? Tindakan ini tidak dapat dibatalkan.', 'Ya, Hapus', function(){postpage('./?remove-hotspot-user-expired=1&session=<?= $session; ?>');loader();}); return false;" title="Remove user expired"><i class="fa fa-trash"></i> <?= $_expired_users ?></button>
      <?php } ?>

      <script>
        function printV(a,b){
          var comm = document.getElementById('comment').value;
          var url = "./voucher/print.php?id="+comm+"&"+a+"="+b+"&session=<?= $session; ?>";
          if (comm === "" ){
            <?php if ($currency == in_array($currency, $cekindo['indo'])) { ?>
              notify('Silakan pilih salah satu Comment terlebih dulu!');
            <?php } else { ?>
              notify('Please choose one of the Comments first!');
            <?php } ?>
          } else {
            var win = window.open(url, '_blank');
            win.focus();
          }
        }
      </script>
      <button class="btn-modern-filter-action btn-secondary" title='Print' onclick="printV('qr','no');"><i class="fa fa-print"></i> <?= $_print_default ?></button>
      <button class="btn-modern-filter-action btn-secondary" title='Print QR' onclick="printV('qr','yes');"><i class="fa fa-print"></i> <?= $_print_qr ?></button>
      <button class="btn-modern-filter-action btn-secondary" title='Print Small' onclick="printV('small','yes');"><i class="fa fa-print"></i> <?= $_print_small ?></button>
    </div>
  </div>
<div class="mp-table-wrap">
<table id="dataTable" class="mp-table">
  <thead>
  <tr>
    <th style="min-width:50px;" class="align-middle text-center" id="cuser"><?= $counttuser; ?></th>
    <th style="min-width:50px;" class="pointer" title="Click to sort"><i class="fa fa-sort"></i> <?= $_hotspot_server ?></th>
    <th class="pointer" title="Click to sort"><i class="fa fa-sort"></i> <?= $_name ?></th>
    <th><?= $_print ?></th>
    <th class="pointer" title="Click to sort"><i class="fa fa-sort"></i> <?= $_profile ?></th>
	  <th class="pointer" title="Click to sort"><i class="fa fa-sort"></i> <?= $_mac_address ?></th>
    <th class="text-right align-middle pointer" title="Click to sort"><i class="fa fa-sort"></i> <?= $_uptime_user ?></th>
    <th class="text-right align-middle pointer" title="Click to sort"><i class="fa fa-sort"></i> <?= $_bytes_in ?></th>
    <th class="text-right align-middle pointer" title="Click to sort"><i class="fa fa-sort"></i> <?= $_bytes_out ?></th>
    <th class="pointer" title="Click to sort"><i class="fa fa-sort"></i> <?= $_comment ?></th>
    </tr>
  </thead>
  <tbody id="tbody">
<?php
for ($i = $users_offset; $i < $users_end; $i++) {
  $userdetails = $getuser[$i];
  $uid = $userdetails['.id'];
  $userver = $userdetails['server'];
  $uname = $userdetails['name'];
  $upass = $userdetails['password'];
  $uprofile = $userdetails['profile'];
  $umacadd = $userdetails['mac-address'];
  $uuptime = formatDTM($userdetails['uptime']);
  $ubytesi = formatBytes($userdetails['bytes-in'], 2);
  $ubyteso = formatBytes($userdetails['bytes-out'], 2);

  $ucomment = $userdetails['comment'];
  $udisabled = $userdetails['disabled'];
  $utimelimit = $userdetails['limit-uptime'];
  if ($utimelimit == '1s') {
    $utimelimit = ' expired';
  } else {
    $utimelimit = ' ' . $utimelimit;
  }
  $udatalimit = $userdetails['limit-bytes-total'];
  if ($udatalimit == '') {
    $udatalimit = '';
  } else {
    $udatalimit = ' ' . formatBytes($udatalimit, 2);
  }

  $s_uname = htmlspecialchars($uname, ENT_QUOTES, 'UTF-8');
  $js_uname = addslashes($uname);
  $s_userver = htmlspecialchars($userver, ENT_QUOTES, 'UTF-8');
  $s_uprofile = htmlspecialchars($uprofile, ENT_QUOTES, 'UTF-8');
  $s_umacadd = htmlspecialchars($umacadd, ENT_QUOTES, 'UTF-8');
  $s_uuptime = htmlspecialchars($uuptime, ENT_QUOTES, 'UTF-8');
  $s_ubytesi = htmlspecialchars($ubytesi, ENT_QUOTES, 'UTF-8');
  $s_ubyteso = htmlspecialchars($ubyteso, ENT_QUOTES, 'UTF-8');
  $s_ucomment = htmlspecialchars($ucomment, ENT_QUOTES, 'UTF-8');
  $s_udatalimit = htmlspecialchars($udatalimit, ENT_QUOTES, 'UTF-8');
  $s_utimelimit = htmlspecialchars($utimelimit, ENT_QUOTES, 'UTF-8');

  echo "<tr>";
  ?>
  <td style='text-align:center;' data-label="Aksi">  <i class='fa fa-minus-square text-danger pointer' onclick="mpConfirm('Hapus Pengguna', 'Hapus pengguna <?= $js_uname; ?>? Tindakan ini tidak dapat dibatalkan.', 'Ya, Hapus', function(){postpage('./?remove-hotspot-user=<?= $uid; ?>&session=<?= $session; ?>');}); return false;" title='Hapus user <?= $s_uname; ?>' aria-label='Hapus user <?= $s_uname; ?>'></i>&nbsp&nbsp&nbsp&nbsp&nbsp&nbsp
  <?php
  if ($udisabled == "true") {
    $uriprocess = "'./?enable-hotspot-user=" . $uid . "&session=" . $session."'";
    echo '<span class="text-warning pointer" title="Aktifkan user ' . $s_uname . '" aria-label="Aktifkan user ' . $s_uname . '"  onclick="postpage('.$uriprocess.')"><i class="fa fa-lock "></i></span></td>';
  } else {
    $uriprocess = "'./?disable-hotspot-user=" . $uid . "&session=" . $session."'";
    echo '<span class="pointer" title="Nonaktifkan user ' . $s_uname . '" aria-label="Nonaktifkan user ' . $s_uname . '"  onclick="postpage('.$uriprocess.')"><i class="fa fa-unlock "></i></span></td>';
  }
  echo "<td data-label=\"Server\">" . $s_userver . "</td>";
  if ($uname == $upass) {
    $usermode = "vc";
  } else {
    $usermode = "up";
  }
  $popup = "javascript:window.open('./voucher/print.php?user=" . $usermode . "-" . urlencode($uname) . "&qr=no&session=" . $session . "','_blank','width=320,height=550').print();";
  $popupQR = "javascript:window.open('./voucher/print.php?user=" . $usermode . "-" . urlencode($uname) . "&qr=yes&session=" . $session . "','_blank','width=320,height=550').print();";
  echo "<td data-label=\"" . $_name . "\"><a title='Open User " . $s_uname . "' href=./?hotspot-user=" . $uid . "&session=" . $session . "><i class='fa fa-edit'></i> " . $s_uname . " </a>";
  echo '</td><td data-label="Print" class="text-center"><a title="Print ' . $s_uname . '" href="' . $popup . '"><i class="fa fa-print"></i></a> &nbsp <a title="Print ' . $s_uname . '" href="' . $popupQR . '"><i class="fa fa-qrcode"></i> </a></td>';
  echo "<td data-label=\"" . $_profile . "\">" . $s_uprofile . "</td>";
  echo "<td data-label=\"Mac Address\" style=' text-align:left'>" . $s_umacadd . "</td>";
  echo "<td data-label=\"" . $_uptime_user . "\" style=' text-align:right'>" . $s_uuptime . "</td>";
  echo "<td data-label=\"Bytes In\" style=' text-align:right'>" . $s_ubytesi . "</td>";
  echo "<td data-label=\"Bytes Out\" style=' text-align:right'>" . $s_ubyteso . "</td>";
  echo "<td data-label=\"" . $_comment . "\">";
  if ($uname == "default-trial") {
  } else if (substr($ucomment,0,3) == "vc-" || substr($ucomment,0,3) == "up-") {
    echo "<a href=./?hotspot=users&comment=" . urlencode($ucomment) . "&session=" . $session . " title='Filter by " . $s_ucomment . "'><i class='fa fa-search'></i> ". $s_ucomment." ". $s_udatalimit ." ".$s_utimelimit . "</a>";
  } else if ($utimelimit == ' expired') {
    echo "<a href=./?hotspot=users&profile=all&exp=1&session=" . $session . " title='Filter by expired'><i class='fa fa-search'></i> " . $s_ucomment." ". $s_udatalimit ." ".$s_utimelimit . "</a>";
  }else{
    echo $s_ucomment.' ';
  }
  echo  "</td>";


}
?>
  </tr>
<?php if ($TotalReg == 0): ?>
  <tr><td colspan="10" class="mp-empty mp-empty-sm"><i class="fa fa-users"></i><strong><?= $_empty_title ?></strong><span><?= $_empty_search_desc ?></span></td></tr>
<?php endif; ?>
  </tbody>
</table>
<?php if ($users_total_pages > 1): ?>
<div class="users-pagination" style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; margin-top:16px;">
  <span style="font-size:13px; color:var(--text-muted);"><?= sprintf($_showing_users, $users_offset + 1, $users_end, $TotalReg) ?></span>
  <span style="display:flex; gap:6px; align-items:center;">
    <?php
    $users_qs = $_GET;
    unset($users_qs['page']);
    $users_page_base = './?' . http_build_query($users_qs) . '&page=';
    ?>
    <?php if ($users_page > 1): ?>
      <a href="<?= htmlspecialchars($users_page_base . ($users_page - 1)) ?>" class="btn-modern-filter-action btn-secondary">&laquo; <?= $_previous ?></a>
    <?php endif; ?>
    <span style="font-size:13px; font-weight:700;"><?= $_page ?> <?= $users_page ?> / <?= $users_total_pages ?></span>
    <?php if ($users_page < $users_total_pages): ?>
      <a href="<?= htmlspecialchars($users_page_base . ($users_page + 1)) ?>" class="btn-modern-filter-action btn-secondary"><?= $_next ?> &raquo;</a>
    <?php endif; ?>
  </span>
</div>
<?php endif; ?>
</div>
</div>
</div>
</div>
</div>

	
	
