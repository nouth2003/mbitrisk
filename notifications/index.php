<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/../includes/renderutils.php');
require_once realpath(__DIR__ . '/../includes/api_rbac.php');
require_once realpath(__DIR__ . '/../includes/notifications.php');

$breadcrumb_title_key = 'Notifications';
render_header_and_sidebar(breadcrumb_title_key: $breadcrumb_title_key);

$user_id = (int) ($_SESSION['uid'] ?? 0);
rbac_authorize($user_id, 'notifications.view', null, false);

$notifications = [];
try {
    $db = db_open();
    if (!notifications_ensure_schema($db)) {
        throw new RuntimeException('Notification schema unavailable');
    }
    $stmt = $db->prepare(
        'SELECT id, type, title, message, link, is_read, priority, created_at
           FROM user_notifications
          WHERE user_id = :user_id
          ORDER BY created_at DESC, id DESC
          LIMIT 100'
    );
    $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
} catch (Throwable $e) {
    error_log('[NOTIFICATION_PAGE_FAILED] user_id=' . $user_id);
}
?>
<div class="row">
  <div class="col-12">
    <div class="card">
      <div class="card-body">
        <h4 class="card-title mb-3">Notifications</h4>
<?php if ($notifications === []): ?>
        <div class="text-muted">No notifications.</div>
<?php else: ?>
        <div class="list-group list-group-flush">
<?php foreach ($notifications as $notification):
    $link = notification_normalize_link((string) ($notification['link'] ?? ''));
    $is_read = !empty($notification['is_read']);
?>
          <a href="<?= $escaper->escapeHtml($link !== '' ? $link : '#') ?>"
             class="list-group-item list-group-item-action notification-page-item<?= $is_read ? '' : ' fw-bold' ?>"
             data-notification-id="<?= (int) $notification['id'] ?>">
            <div class="d-flex justify-content-between gap-3">
              <span>
<?php if (!$is_read): ?>
                <span class="badge bg-primary rounded-circle p-1 me-2" aria-label="Unread">&nbsp;</span>
<?php endif; ?>
                <?= $escaper->escapeHtml((string) $notification['title']) ?>
              </span>
              <small class="text-muted text-nowrap"><?= $escaper->escapeHtml((string) $notification['created_at']) ?></small>
            </div>
            <div class="small text-muted mt-1<?= $is_read ? '' : ' fw-normal' ?>">
              <?= $escaper->escapeHtml((string) $notification['message']) ?>
            </div>
          </a>
<?php endforeach; ?>
        </div>
<?php endif; ?>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
    var csrfToken = <?= json_encode(get_csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    document.querySelectorAll('.notification-page-item').forEach(function (item) {
        item.addEventListener('click', function (event) {
            var href = item.getAttribute('href') || '';
            var id = item.getAttribute('data-notification-id') || '';
            event.preventDefault();
            var body = new URLSearchParams({id: id, csrf_token: csrfToken});
            fetch(window.BASE_URL + '/api/notifications/mark_read.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
                body: body.toString()
            }).finally(function () {
                if (href && href !== '#') window.location.assign(href);
                else window.location.reload();
            });
        });
    });
})();
</script>
<?php render_footer(); ?>

