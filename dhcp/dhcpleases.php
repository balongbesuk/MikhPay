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

	$getlease = $API->comm("/ip/dhcp-server/lease/print");
	$TotalReg = count($getlease);

	$countlease = $API->comm("/ip/dhcp-server/lease/print", array(
		"count-only" => "",
	));

}
?>
<div class="row">
<div class="col-12">
<div class="mp-card">
<div class="mp-card-header">
	<h3><i class=" fa fa-sitemap"></i> DHCP Leases 
<?php
if ($countlease == 1) {
	echo "$countlease item";
} else {
	echo "$countlease items";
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
    <th class="pointer" title="<?= $_filter ?>"><i class="fa fa-sort"></i> <?= $_address ?></th>
    <th class="pointer" title="<?= $_filter ?>"><i class="fa fa-sort"></i> <?= $_mac_address ?></th>
    <th class="pointer" title="<?= $_filter ?>"><i class="fa fa-sort"></i> <?= $_hotspot_server ?></th>
    <th class="pointer" title="<?= $_filter ?>"><i class="fa fa-sort"></i> <?= $_active_address ?></th>
    <th class="pointer" title="<?= $_filter ?>"><i class="fa fa-sort"></i> <?= $_active_mac_address ?></th>
    <th class="pointer" title="<?= $_filter ?>"><i class="fa fa-sort"></i> <?= $_active_host_name ?></th>
    <th class="pointer" title="<?= $_filter ?>"><i class="fa fa-sort"></i> <?= $_status ?></th>
  </tr>
  </thead>
  <tbody> 
<?php
for ($i = 0; $i < $TotalReg; $i++) {
	$lease = $getlease[$i];
	$id = $lease['.id'];


	$addr = $lease['address'];
	$maca = $lease['mac-address'];
	$server = $lease['server'];
	$aaddr = $lease['active-address'];
	$amaca = $lease['active-mac-address'];
	$ahostname = $lease['host-name'];
	$status = $lease['status'];


	echo "<tr>";
	echo "</td>";
	echo "<td style='text-align:center;'>";
	if ($lease['dynamic'] == "true") {
		echo "<b title='D - dynamic'>D</b>";
	} else {
		echo "<b title='S - static'>S</b>";
	}
	echo "</td>";
	echo "<td>" . $addr . "</td>";
	echo "<td>" . $maca . "</td>";
	echo "<td>" . $server . "</td>";
	echo "<td>" . $aaddr . "</a></td>";
	echo "<td>" . $amaca . "</td>";
	echo "<td class=\"wrap-cell\">" . $ahostname . "</td>";
	echo "<td>" . $status . "</td>";
	echo "</tr>";
}
?>
  <?php if ($TotalReg == 0): ?><tr><td colspan="8" class="mp-empty mp-empty-sm"><i class="fa fa-sitemap"></i><strong><?= $_empty_title ?></strong><span><?= $_empty_desc ?></span></td></tr><?php endif; ?>
</tbody>
</table>
</div>
</div>
</div>
</div>
</div>
</div>