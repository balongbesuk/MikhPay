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
	echo '
<html>
<head><title>403 Forbidden</title></head>
<body bgcolor="white">
<center><h1>403 Forbidden</h1></center>
<hr><center>nginx/1.14.0</center>
</body>
</html>
';
} else {


// get user profile
	$getprofile = $API->comm("/ip/hotspot/user/profile/print");
	$TotalReg = count($getprofile);
// count user profile
	$countprofile = $API->comm("/ip/hotspot/user/profile/print", array(
		"count-only" => "",
	));
}
?>
<div class="row">
<div class="col-12">
<div class="card">
<div class="card-header align-middle">
    <h3><i class=" fa fa-pie-chart"></i> User Profile 
    &nbsp; | &nbsp; <a class="mp-header-action" href="./?user-profile=add&session=<?= $session; ?>" title="Add User"><i class="fa fa-user-plus"></i> Add</a>
	</h3>
</div>
<!-- /.card-header -->
<div class="card-body">
<div class="mp-table-wrap"> 			   
<table id="tFilter" class="mp-table">
  <thead>
  <tr> 
		<th style="min-width:50px;" class="text-center mp-th-actions" >
		<?php
	if ($countprofile < 2) {
		echo "$countprofile item  ";
	} elseif ($countprofile > 1) {
		echo "$countprofile items   ";
	}
	?></th>
		<th class="align-middle"><?= $_name ?></th>
		<th class="align-middle mp-th-num"><?= $_shared_users ?></th>
		<th class="align-middle"><?= $_rate_limit ?></th>
		<th class="align-middle"><?= $_expired_mode ?></th>
		<th class="align-middle"><?= $_validity ?></th>
		<th class="mp-th-num align-middle" > <?= $_price." ".$currency; ?></th>
		<th class="mp-th-num align-middle" > <?= $_selling_price." ".$currency; ?></th>
		<th class="align-middle"><?= $_lock_user ?></th>
    </tr>
  </thead>
  <tbody>
<?php

for ($i = 0; $i < $TotalReg; $i++) {

	$profiledetalis = $getprofile[$i];
	$pid = $profiledetalis['.id'];
	$pname = $profiledetalis['name'];
	$psharedu = $profiledetalis['shared-users'];
	$pratelimit = $profiledetalis['rate-limit'];
	$ponlogin = $profiledetalis['on-login'];
	$getmonexpired = $API->comm("/system/scheduler/print", array(
    "?name" => "$pname",
  ));
  $monexpired = $getmonexpired[0];
  $monid = $monexpired['.id'];
	$pmon = $monexpired['name'];
	$chkpmon = $monexpired['disabled'];
	if(empty($pmon) || $chkpmon == "true"){$moncolor = "text-orange";}else{$moncolor = "text-green";}
	$s_pname = htmlspecialchars($pname, ENT_QUOTES, 'UTF-8');
	$js_pname = addslashes($pname);
	$s_psharedu = htmlspecialchars($psharedu, ENT_QUOTES, 'UTF-8');
	$s_pratelimit = htmlspecialchars($pratelimit, ENT_QUOTES, 'UTF-8');

	echo "<tr>";
	?>
  <td style='text-align:center;' class='mp-th-actions'><i class='fa fa-minus-square text-danger pointer' onclick="mpConfirm('Hapus Profil', 'Hapus profil <?= $js_pname; ?>? Tindakan ini tidak dapat dibatalkan.', 'Ya, Hapus', function(){postpage('./?remove-user-profile=<?= $pid; ?>&pname=<?= urlencode($pname) ?>&session=<?= $session; ?>');}); return false;" title='Remove <?= $s_pname; ?>'></i>&nbsp&nbsp&nbsp&nbsp&nbsp&nbsp
  <?php
	echo "<a title='Open User by profile " . $s_pname . "'  href='./?hotspot=users&profile=" . urlencode($pname) . "&session=" . $session . "'><i class='fa fa-users'></i></a></td>";
	echo "<td><a title='Open User Profile " . $s_pname . "' href='./?user-profile=" . $pid . "&session=" . $session . "'><i class='fa fa-edit'></i> <i class='fa fa-ci fa-circle ".$moncolor."'></i> " . $s_pname . "</a></td>";
	echo "<td class='mp-th-num'>" . $s_psharedu . "</td>";
	echo "<td>" . $s_pratelimit . "</td>";

	echo "<td>";
	$getexpmode = explode(",", $ponlogin);
// get expired mode
	$expmode = $getexpmode[1];
	if ($expmode == "rem") {
		echo "Remove";
	} elseif ($expmode == "ntf") {
		echo "Notice";
	} elseif ($expmode == "remc") {
		echo "Remove & Record";
	} elseif ($expmode == "ntfc") {
		echo "Notice & Record";
	} else {

	}
	echo "</td>";
	echo "<td>";
// get validity
	$getvalid = explode(",", $ponlogin);
	echo htmlspecialchars($getvalid[3], ENT_QUOTES, 'UTF-8');

	echo "</td>";

	echo "<td class='mp-th-num' style='text-align:right;'>";
// get price
	$getprice = explode(",", $ponlogin);
	$price = trim($getprice[2]);
	if ($price == "" || $price == "0") {
		echo "";
	} else {
		if ($currency == in_array($currency, $cekindo['indo'])) {
			echo htmlspecialchars(number_format((float)$price, 0, ",", "."), ENT_QUOTES, 'UTF-8');
		} else {
			echo htmlspecialchars(number_format((float)$price, 2), ENT_QUOTES, 'UTF-8');
		}
	}

	echo "</td>";
	echo "<td class='mp-th-num' style='text-align:right;'>";
// get price
	$getsprice = explode(",", $ponlogin);
	$price = trim($getsprice[4]);
	if ($price == "" || $price == "0") {
		echo "";
	} else {
		if ($currency == in_array($currency, $cekindo['indo'])) {
			echo htmlspecialchars(number_format((float)$price, 0, ",", "."), ENT_QUOTES, 'UTF-8');
		} else {
			echo htmlspecialchars(number_format((float)$price, 2), ENT_QUOTES, 'UTF-8');
		}
	}

	echo "</td>";
	echo "<td>";

	$getgracep = explode(",", $ponlogin);
	echo htmlspecialchars($getgracep[6], ENT_QUOTES, 'UTF-8');
	echo "</td>";
	echo "</tr>";
}
?>
  <?php if ($TotalReg == 0): ?><tr><td colspan="9" class="mp-empty mp-empty-sm"><i class="fa fa-id-card-o"></i><strong><?= $_empty_title ?></strong><span><?= $_empty_desc ?></span></td></tr><?php endif; ?>
</tbody>
</table>
</div>
</div>
</div>
</div>
</div>
