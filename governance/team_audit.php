<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar(permissions: ['check_admin' => true]);
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/team_audit.php'));

$events = team_audit_list(200);

$prettyJson = static function ($json): string {
    if ($json === null || $json === '') {
        return '';
    }
    $decoded = json_decode((string) $json, true);
    if ($decoded === null) {
        return (string) $json;
    }
    $encoded = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $encoded === false ? (string) $json : $encoded;
};
?>
<div class="card">
  <div class="card-header d-flex justify-content-between align-items-center">
    <h4 class="mb-0">Team CRUD Audit Trail</h4>
    <a href="manage_leaders.php" class="btn btn-sm btn-outline-secondary">Back to Team Management</a>
  </div>
  <div class="card-body">
    <p class="text-muted">
      Immutable records of Team create, update, move, center change, delete, leader change, and restoration events.
      Before/after snapshots include Team attributes, memberships, and role scopes. Historical events are not fabricated.
    </p>
    <?php if (empty($events)): ?>
      <div class="alert alert-info mb-0">No Team audit events recorded yet.</div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-bordered table-striped align-middle">
          <thead class="table-dark">
            <tr>
              <th>When</th>
              <th>Team</th>
              <th>Action</th>
              <th>Actor</th>
              <th>Operation</th>
              <th>Details</th>
              <th>Before</th>
              <th>After</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($events as $event): ?>
              <?php
                $actorName = (string) ($event['actor_name'] ?? '');
                if ($actorName !== '' && function_exists('try_decrypt')) {
                    $actorName = (string) try_decrypt($actorName);
                }
                $snapshotJson = $event['after_json'] ?? $event['before_json'] ?? null;
                $snapshotDecoded = $snapshotJson ? json_decode((string) $snapshotJson, true) : null;
                $snapshotTeamName = is_array($snapshotDecoded) ? (string) ($snapshotDecoded['team']['name'] ?? '') : '';
              ?>
              <tr>
                <td class="text-nowrap"><?= htmlspecialchars((string) $event['created_at']) ?></td>
                <td>
                  <strong>#<?= (int) $event['team_id'] ?></strong>
                  <?php if ($snapshotTeamName !== ''): ?>
                    <div><?= htmlspecialchars($snapshotTeamName) ?></div>
                  <?php endif; ?>
                  <?php if (!empty($event['ip_address'])): ?>
                    <div class="small text-muted"><?= htmlspecialchars((string) $event['ip_address']) ?></div>
                  <?php endif; ?>
                </td>
                <td><span class="badge text-bg-secondary"><?= htmlspecialchars((string) $event['action']) ?></span></td>
                <td>
                  <?= htmlspecialchars($actorName !== '' ? $actorName : ('User ' . (int) $event['actor_user_id'])) ?>
                  <div class="small text-muted">ID <?= (int) $event['actor_user_id'] ?></div>
                </td>
                <td><code class="small"><?= htmlspecialchars((string) ($event['operation_id'] ?? '')) ?></code></td>
                <td><?= htmlspecialchars((string) ($event['details'] ?? '')) ?></td>
                <td>
                  <?php $before = $prettyJson($event['before_json'] ?? null); ?>
                  <?php if ($before !== ''): ?>
                    <pre class="mb-0" style="max-height:220px;max-width:360px;overflow:auto;font-size:11px;"><?= htmlspecialchars($before) ?></pre>
                  <?php else: ?>
                    <span class="text-muted">—</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php $after = $prettyJson($event['after_json'] ?? null); ?>
                  <?php if ($after !== ''): ?>
                    <pre class="mb-0" style="max-height:220px;max-width:360px;overflow:auto;font-size:11px;"><?= htmlspecialchars($after) ?></pre>
                  <?php else: ?>
                    <span class="text-muted">—</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php render_footer(); ?>
