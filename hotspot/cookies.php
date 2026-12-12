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

	$getcookies = $API->comm("/ip/hotspot/cookie/print");
	$TotalReg = count($getcookies);

	$countcookies = $API->comm("/ip/hotspot/cookie/print", array(
		"count-only" => "",
	));

}
?>
<div class="row">
<div class="col-12">
<div class="mp-card">
<div class="mp-card-header">
	<h3><i class=" fa fa-sitemap"></i> Hotspot Cookies 
<?php
if ($countcookies < 2) {
	echo "$countcookies item";
} elseif ($countcookies > 1) {
	echo "$countcookies items";
};
echo "</th>";
?>
&nbsp;&nbsp; | &nbsp;&nbsp;<i onclick="location.reload();" class="fa fa-refresh pointer" title="Reload data"></i>
    </h3>
</div>
<div class="mp-card-body">	   
<div class="w-6">
    <input id="filterTable" type="text" class="form-control" placeholder="<?= $_search ?>">
  </div>
<div class="mp-table-wrap">   	   
<table id="dataTable" class="mp-table">
  <thead>
  <tr>
  	<th></th>
    <th class="pointer" title="<?= $_filter ?>"><i class="fa fa-sort"></i> <?= $_users ?></th>
    <th class="pointer" title="<?= $_filter ?>"><i class="fa fa-sort"></i> <?= $_mac_address ?></th>
    <th class="pointer" title="<?= $_filter ?>"><i class="fa fa-sort"></i> <?= $_domain ?></th>
    <th class="pointer" title="<?= $_filter ?>"><i class="fa fa-sort"></i> <?= $_expires_in ?></th>
  </tr>
  </thead>
  <tbody> 
<?php
for ($i = 0; $i < $TotalReg; $i++) {
	$cookies = $getcookies[$i];
	$id = $cookies['.id'];
	$user = $cookies['user'];
	$maca = $cookies['mac-address'];
	$domain = $cookies['domain'];
	$exp = formatDTM($cookies['expires-in']);

	$uriprocess = "'./?remove-cookie=" . $id . "&session=" . $session . "'";

	echo "<tr>";
	echo "<td style='text-align:center;'><span class='pointer'  title='Remove " . $user . "' onclick=postpage(".$uriprocess.")><i class='fa fa-minus-square text-danger'></i></span></td>";
	echo "<td>" . $user . "</td>";
	echo "<td>" . $maca . "</td>";
	echo "<td>" . $domain . "</td>";
	echo "<td>" . $exp . "</a></td>";
	echo "</tr>";
}
?>
  <?php if ($TotalReg == 0): ?><tr><td colspan="5" class="mp-empty mp-empty-sm"><i class="fa fa-circle-o"></i><strong><?= $_empty_title ?></strong><span><?= $_empty_desc ?></span></td></tr><?php endif; ?>
</tbody>
</table>
</div>
</div>
</div>
</div>
</div>
</div>