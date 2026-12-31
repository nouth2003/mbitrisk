                </div>
                <!-- End of content -->
                <!-- footer -->
                <footer class="footer text-center">
                  Copyright 2025 SimpleRisk, Inc.  All rights reserved.
                  <a href="#"></a>
                </footer>
                <!-- End footer -->
        	</div>
        	<!-- End of content-wrapper -->
		</div>
		<!-- End of scroll-content -->
  	</div>
  <!-- End Page wrapper  -->
</div>
<!-- End Wrapper -->
    
    <!-- ============================================================== -->

    
    
    
<?php
    // Alerts have to be at the end because this way it can display alerts that were generated during the rendering of the page
    setup_alert_requirements("..");
    get_alert();
?>
	<script>
    	$(function() {
    		// Fading out the preloader once everything is done rendering
    		$(".preloader").fadeOut();
        });
	</script>
	<style>
	/* Bell animation for pending approval notifications */
	.bell-animation {
		animation: bellShake 2s ease-in-out infinite;
	}
	
	@keyframes bellShake {
		0%, 100% { transform: rotate(0deg); }
		10%, 30%, 50%, 70%, 90% { transform: rotate(-15deg); }
		20%, 40%, 60%, 80% { transform: rotate(15deg); }
	}
	
	/* Alternative pulse animation if needed */
	.bell-pulse {
		animation: bellPulse 1.5s ease-in-out infinite;
	}
	
	@keyframes bellPulse {
		0%, 100% { transform: scale(1); opacity: 1; }
		50% { transform: scale(1.2); opacity: 0.8; }
	}
	</style>
<?php
    // Review Cycle Approval Notification Popup
    // Shows pending approval tasks for the current user (Team Lead / Center Director)
    if (isset($_SESSION['uid'])) {
        $rc_file = realpath(__DIR__ . '/includes/review_cycles.php');
        if ($rc_file && file_exists($rc_file)) {
            require_once($rc_file);
            
            $notif_items = [];
            
            // 1. Check for pending approval records assigned to this user (Level 1 / Level 2)
            if (function_exists('get_pending_approvals_for_user')) {
                $my_pending = get_pending_approvals_for_user();
                foreach ($my_pending as $pa) {
                    $level_label = (int)$pa['approval_level'] === 1 ? 'Level 1 (Department)' : 'Level 2 (Director)';
                    $notif_items[] = [
                        'type' => 'approval',
                        'cycle_id' => (int)$pa['review_cycle_id'],
                        'cycle_name' => $pa['cycle_name'] ?: 'Cycle #' . $pa['review_cycle_id'],
                        'center' => $pa['center_name'] ?? '',
                        'year' => (int)$pa['year'],
                        'label' => $level_label,
                    ];
                }
                // Deduplicate by cycle_id + label
                $seen = [];
                $unique_items = [];
                foreach ($notif_items as $item) {
                    $key = $item['cycle_id'] . '_' . $item['label'];
                    if (!isset($seen[$key])) {
                        $seen[$key] = true;
                        $unique_items[] = $item;
                    }
                }
                $notif_items = $unique_items;
            }

            $notif_count = count($notif_items);
            $last_notif_count = isset($_SESSION['review_cycle_notif_count']) ? (int)$_SESSION['review_cycle_notif_count'] : 0;
            
            if ($notif_count > 0 && $notif_count !== $last_notif_count) {
                $_SESSION['review_cycle_notif_count'] = $notif_count;
?>
<!-- Review Cycle Approval Notification Modal -->
<div class="modal fade" id="reviewCycleNotifModal" tabindex="-1" aria-labelledby="reviewCycleNotifLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-warning text-dark">
                <h5 class="modal-title" id="reviewCycleNotifLabel">
                    <i class="fas fa-bell bell-animation text-danger"></i> Pending Approval Tasks
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>You have <strong><?= $notif_count ?></strong> pending approval task<?= $notif_count > 1 ? 's' : '' ?>:</p>
                <div class="list-group">
<?php               foreach ($notif_items as $ni):
                        $ni_url = '../governance/review_cycle_detail.php?id=' . $ni['cycle_id'];
?>
                    <a href="<?= $ni_url ?>" class="list-group-item list-group-item-action">
                        <div class="d-flex w-100 justify-content-between">
                            <h6 class="mb-1"><i class="fas fa-clipboard-check text-primary"></i> <?= htmlspecialchars($ni['cycle_name']) ?></h6>
                            <span class="badge bg-info text-dark"><?= htmlspecialchars($ni['label']) ?></span>
                        </div>
                        <small class="text-muted">Center: <?= htmlspecialchars($ni['center']) ?> &middot; Year: <?= $ni['year'] ?></small>
                    </a>
<?php               endforeach; ?>
                </div>
            </div>
            <div class="modal-footer">
                <a href="../governance/review_cycles.php" class="btn btn-primary btn-sm">
                    <i class="fas fa-list"></i> View All Review Cycles
                </a>
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Dismiss</button>
            </div>
        </div>
    </div>
</div>
<script>
    $(function() {
        var notifModal = new bootstrap.Modal(document.getElementById('reviewCycleNotifModal'));
        setTimeout(function() { notifModal.show(); }, 800);
    });
</script>
<?php
            }
        }
    }
?>
  </body>
</html>