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

// load session MikroTik
	$session = $_GET['session'];
	$serveractive = $_GET['server'];

// load config
	include('../include/config.php');
	include('../include/readcfg.php');
	
// lang
  include('../include/lang.php');
  include('../lang/'.$langid.'.php');

// routeros api
	include_once('../lib/routeros_api.class.php');
	include_once('../lib/formatbytesbites.php');
	$API = new RouterosAPI();
	$API->debug = false;
	$connected = $API->connect($iphost, $userhost, decrypt($passwdhost));
	if (!$connected) exit; // safeLoad() will skip empty response

	$proplist = array(".proplist" => ".id,server,user,address,mac-address,uptime,session-time-left,bytes-in,bytes-out,login-by,comment");

	if ($serveractive != "") {
		$gethotspotactive = $API->comm("/ip/hotspot/active/print", array_merge(array("?server" => "" . $serveractive . ""), $proplist));
		$TotalReg = count($gethotspotactive);
		$counthotspotactive = $TotalReg;

	} else {
		$gethotspotactive = $API->comm("/ip/hotspot/active/print", $proplist);
		$TotalReg = count($gethotspotactive);
		$counthotspotactive = $TotalReg;
	}
}
?>
<div class="row">
<div id="reloadHotspotActive">
<div class="col-12">
	<div class="mp-card">
		<div class="mp-card-header">
    		<h3><i class="fa fa-wifi"></i> <?= $_hotspot_active ?> <?php
				if ($serveractive == "") {
				} else {
					echo $serveractive . " ";
				}
				if ($counthotspotactive == 1) {
					echo "$counthotspotactive item";
				} else {
					echo "$counthotspotactive items";
				};
				if ($serveractive == "") {
				} else {
					echo " | <a href='./?hotspot=active&session=" . $session . "'> <i class='fa fa-search'></i> Show all</a>";
				}
				?>			</h3>
        </div>
         <div class="mp-card-body">
<div style="max-width: 350px; margin-bottom: 10px;">
    <input id="filterTable" type="text" class="form-control" placeholder="<?= isset($_search) ? $_search : 'Search' ?>">
</div>
<div class="mp-table-wrap">
<table id="tFilter" class="mp-table">
  <thead>
  <tr>
    <th></th>
    <th><?= $_hotspot_server ?></th>
    <th><?= $_users ?></th>
    <th><?= $_address ?></th>
    <th><?= $_mac_address ?></th>
    <th class="text-right"><?= $_uptime_user ?></th>
    <th class="text-right"><?= $_bytes_in ?></th>
    <th class="text-right"><?= $_bytes_out ?></th>
    <th class="text-right"><?= $_time_left ?></th>
    <th><?= $_login_by ?></th>
    <th><?= $_comment ?></th>
  </tr>
  </thead>
  <tbody>
<?php
for ($i = 0; $i < $TotalReg; $i++) {
	$hotspotactive = $gethotspotactive[$i];
	$id = $hotspotactive['.id'];
	$server = $hotspotactive['server'];
	$user = $hotspotactive['user'];
	$address = $hotspotactive['address'];
	$mac = $hotspotactive['mac-address'];
	$uptime = formatDTM($hotspotactive['uptime']);
	$usesstime = formatDTM($hotspotactive['session-time-left']);
	$bytesi = formatBytes($hotspotactive['bytes-in'], 2);
	$byteso = formatBytes($hotspotactive['bytes-out'], 2);
	$loginby = $hotspotactive['login-by'];
	$comment = $hotspotactive['comment'];
	$uriprocess = "'./?remove-user-active=" . $id . "&session=" . $session . "'";
	echo "<tr>";
	echo "<td style='text-align:center;'><span class='pointer'  title='Remove " . $user . "' aria-label='Hapus " . htmlspecialchars($user, ENT_QUOTES, 'UTF-8') . "' onclick=postpage(".$uriprocess.")><i class='fa fa-minus-square text-danger'></i></span></td>";
	echo "<td><a  title='filter " . $server . "' href='./?hotspot=active&server=" . $server . "&session=" . $session . "'><i class='fa fa-server'></i> " . $server . "</a></td>";
	echo "<td><a title='Open User " . $user . "' href=./?hotspot-user=" . $user . "&session=" . $session . "><i class='fa fa-edit'></i> " . $user . "</a></td>";
	echo "<td>" . $address . "</td>";
	echo "<td>" . $mac . "</td>";
	echo "<td style='text-align:right;'>" . $uptime . "</td>";
	echo "<td style='text-align:right;'>" . $bytesi . "</td>";
	echo "<td style='text-align:right;'>" . $byteso . "</td>";
	echo "<td style='text-align:right;'>" . $usesstime . "</td>";
	echo "<td>" . $loginby . "</td>";
	echo "<td>" . $comment . "</td>";
	echo "</tr>";
}
?>
  <?php if ($TotalReg == 0): ?><tr><td colspan="11" class="mp-empty mp-empty-sm"><i class="fa fa-users"></i><strong><?= $_empty_title ?></strong><span><?= $_empty_desc ?></span></td></tr><?php endif; ?>
</tbody>
</table>
</div>
</div>
</div>
</div>
</div>
</div>