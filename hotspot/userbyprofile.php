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
  header("Location:../admin.php?id=login");
} else {
  ?>

<div class="row">
<div class="col-12">
<div class="mp-card">
<div class="mp-card-header" style="padding: 14px 20px !important;">
	<h3 class="card-title" style="margin: 0;"><i class=" fa fa-users"></i> <?= $_vouchers ?> &nbsp;&nbsp; | &nbsp;&nbsp;<i onclick="location.reload();" class="fa fa-refresh pointer" title="Reload data"></i></h3>
</div>
<div class="mp-card-body" style="padding: 24px !important;">
    
    <div class="voucher-grid-container">
        
      <!-- Profile: All Card -->
      <div class="voucher-card-premium">
        <div class="voucher-avatar">
          <i class="fa fa-ticket"></i>
        </div>
        <div class="voucher-details">
          <div class="voucher-title">Profile: all</div>
          <div class="voucher-count">
            <?php $countuser = $API->comm("/ip/hotspot/user/print", array("count-only" => ""));
            if ($countuser == 1) {
              echo $countuser . " Item";
            } else {
              echo $countuser . " Items";
            }
            ?>
          </div>
          <div class="voucher-actions">
            <a class="action-btn btn-open" title="Open User by profile all" href="./?hotspot=users&profile=all&session=<?= $session; ?>"><i class="fa fa-external-link"></i> <?= $_open ?></a>
            <a class="action-btn btn-generate" title="Generate User by profile all" href="./?hotspot-user=generate&session=<?= $session; ?>"><i class="fa fa-users"></i> <?= $_generate ?></a>
          </div>
        </div>
      </div>

      <?php
      // get user profile
      $getprofile = $API->comm("/ip/hotspot/user/profile/print");
      $TotalReg = count($getprofile);
      for ($i = 0; $i < $TotalReg; $i++) {
        $profiledetalis = $getprofile[$i];
        $pname = $profiledetalis['name'];
        ?>
        <div class="voucher-card-premium">
          <div class="voucher-avatar">
            <i class="fa fa-ticket"></i>
          </div>
          <div class="voucher-details">
            <div class="voucher-title">Profile: <?= htmlspecialchars($pname); ?></div>
            <div class="voucher-count">
              <?php	$countuser = $API->comm("/ip/hotspot/user/print", array("count-only" => "", "?profile" => "$pname", ));
              if ($countuser == 1) {
                echo $countuser . " Item";
              } else {
                echo $countuser . " Items";
              }
              ?>
            </div>
            <div class="voucher-actions">
              <a class="action-btn btn-open" title="Open User by profile <?= $pname; ?>" href="./?hotspot=users&profile=<?= $pname; ?>&session=<?= $session; ?>"><i class="fa fa-external-link"></i> <?= $_open ?></a>
              <a class="action-btn btn-generate" title="Generate User by profile <?= $pname; ?>" href="./?hotspot-user=generate&genprof=<?= $pname; ?>&session=<?= $session; ?>"><i class="fa fa-users"></i> <?= $_generate ?></a>
            </div>
          </div>
        </div>
      <?php 
      }
    }
      ?>
      
    </div>
</div>
</div>
</div>
</div>