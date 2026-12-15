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

	$getsch = $API->comm("/system/scheduler/print");
	$TotalReg = count($getsch);

	$countsch = $API->comm("/system/scheduler/print", array(
		"count-only" => "",
	));

}
?>
<div class="row mp-scheduler">
<div class="col-12">
<div class="mp-card">
<div class="mp-card-header">
	<h3><i class=" fa fa-clock-o"></i> System Scheduler 
<?php
if ($countsch == 1) {
	echo "$countsch item";
} else {
	echo "$countsch items";
};
echo "</th>";
?>
&nbsp;&nbsp; | &nbsp;&nbsp;<i onclick="location.reload();" class="fa fa-refresh pointer" title="Reload data"></i>
    </h3>
</div>
<div class="mp-card-body">	   
<div class="w-6">
    <input id="filterTable" type="text" class="form-control" placeholder="<?= isset($_search) ? $_search : 'Search..' ?>">
  </div>
<div class="mp-table-wrap">   	   
<table id="dataTable" class="mp-table">
  <thead>
  <tr>
  	<th></th>
    <th class="pointer" title="Click to sort"><i class="fa fa-sort"></i> Name</th>
    <th class="pointer" title="Click to sort"><i class="fa fa-sort"></i> Start Date</th>
    <th class="pointer" title="Click to sort"><i class="fa fa-sort"></i> Start Time</th>
    <th class="pointer" title="Click to sort"><i class="fa fa-sort"></i> Interval</th>
    <th class="pointer" title="Click to sort"><i class="fa fa-sort"></i> Next Run</th>
		<th class="pointer" title="Click to sort"><i class="fa fa-sort"></i> Run Count</th>
    <th class="pointer" title="Click to sort"><i class="fa fa-sort"></i> Comment</th>
  </tr>
  </thead>
  <tbody> 
<?php
for ($i = 0; $i < $TotalReg; $i++) {
	$sch = $getsch[$i];
	$id = $sch['.id'];
	$name = $sch['name'];
	$startd = $sch['start-date'];
	$startt = $sch['start-time'];
	$interval = formatInterval($sch['interval']);
	$nextrun = $sch['next-run'];
	$runcount = $sch['run-count'];
	$comment = $sch['comment'];
	$disabled = $sch['disabled'];

	echo "<tr>";
	?>
  	<td style='text-align:center;'><i class='fa fa-minus-square text-danger pointer' onclick="mpConfirm('Hapus Scheduler', 'Hapus scheduler <?= addslashes($name); ?>? Tindakan ini tidak dapat dibatalkan.', 'Ya, Hapus', function(){postpage('./?remove-scheduler=<?= $id; ?>&session=<?= $session; ?>');}); return false;" title='Remove <?= $name; ?>' aria-label='Hapus scheduler <?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8'); ?>'></i>&nbsp&nbsp&nbsp&nbsp&nbsp&nbsp
  	<?php

		if ($disabled == "true") {
			$uriprocess = "'./?enable-scheduler=" . $id . "&session=" . $session . "'";
			echo "<span class='text-warning pointer' title='Enable Scheduler " . $name . "' aria-label='Aktifkan scheduler " . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "'  onclick=postpage(".$uriprocess.")><i class='fa fa-lock '></i></span></td>";
		} else {
			$uriprocess = "'./?disable-scheduler=" . $id . "&session=" . $session . "'";
			echo "<span  class='pointer' title='Disable Scheduler " . $name . "' aria-label='Nonaktifkan scheduler " . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "'  onclick=postpage(".$uriprocess.")><i class='fa fa-unlock '></i></span></td>";
		}
		echo "<td>" . $name . "</td>";
		echo "<td>" . $startd . "</td>";
		echo "<td>" . $startt . "</td>";
		echo "<td>" . $interval . "</td>";
		echo "<td>" . $nextrun . "</a></td>";
		echo "<td>" . $runcount . "</a></td>";
		echo "<td>" . $comment . "</a></td>";
		echo "</tr>";
	}
	?>
  <?php if ($TotalReg == 0): ?><tr><td colspan="8" class="mp-empty mp-empty-sm"><i class="fa fa-clock-o"></i><strong><?= isset($_empty_title) ? $_empty_title : 'No data yet' ?></strong><span><?= isset($_empty_desc) ? $_empty_desc : 'Data will appear here once available.' ?></span></td></tr><?php endif; ?>
  </tbody>
</table>
</div>
</div>
</div>
</div>
</div>
</div>