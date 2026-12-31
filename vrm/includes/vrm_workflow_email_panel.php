<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Render collapsible inline email notification panel (Jira/ServiceNow style).
 *
 * @param array<string, mixed> $options
 *   - user_select_id: dropdown that triggers recipient lookup (assign TL/reviewer)
 *   - recipient_user_id: fixed recipient user id (submit/approve/send)
 */
function vrm_render_workflow_email_panel(string $panelKey, array $options = []): void
{
    $panelId = 'vrm-email-panel-' . preg_replace('/[^a-z0-9_-]/i', '-', $panelKey);
    $collapseId = $panelId . '-body';
    $userSelectId = trim((string) ($options['user_select_id'] ?? ''));
    $recipientUserId = (int) ($options['recipient_user_id'] ?? 0);

    $attrs = 'class="vrm-email-panel mt-3 border rounded" '
        . 'data-vrm-email-panel="' . htmlspecialchars($panelKey, ENT_QUOTES, 'UTF-8') . '" '
        . 'id="' . htmlspecialchars($panelId, ENT_QUOTES, 'UTF-8') . '"';
    if ($userSelectId !== '') {
        $attrs .= ' data-vrm-email-user-select="' . htmlspecialchars($userSelectId, ENT_QUOTES, 'UTF-8') . '"';
    }
    if ($recipientUserId > 0) {
        $attrs .= ' data-vrm-email-recipient-user-id="' . $recipientUserId . '"';
    }
    ?>
    <div <?= $attrs ?>>
        <div class="vrm-email-panel-header d-flex align-items-center justify-content-between px-3 py-2 bg-light border-bottom"
             role="button"
             tabindex="0"
             aria-expanded="true"
             aria-controls="<?= htmlspecialchars($collapseId, ENT_QUOTES, 'UTF-8') ?>"
             data-bs-toggle="collapse"
             data-bs-target="#<?= htmlspecialchars($collapseId, ENT_QUOTES, 'UTF-8') ?>">
            <div class="form-check mb-0" onclick="event.stopPropagation();">
                <input class="form-check-input vrm-email-send-checkbox"
                       type="checkbox"
                       name="send_email"
                       id="<?= htmlspecialchars($panelId, ENT_QUOTES, 'UTF-8') ?>-send"
                       value="1"
                       checked>
                <label class="form-check-label fw-semibold small"
                       for="<?= htmlspecialchars($panelId, ENT_QUOTES, 'UTF-8') ?>-send">
                    <?= vrm_lang_esc('VrmSendEmailNotification', 'Send email notification') ?>
                </label>
            </div>
            <span class="small text-muted vrm-email-panel-chevron" aria-hidden="true">&#9660;</span>
        </div>
        <div class="collapse show vrm-email-panel-body" id="<?= htmlspecialchars($collapseId, ENT_QUOTES, 'UTF-8') ?>">
            <div class="p-3 bg-white">
                <div class="alert alert-warning d-none py-2 px-3 small mb-2 vrm-email-no-address" role="status"></div>
                <div class="mb-2">
                    <label class="form-label small mb-1" for="<?= htmlspecialchars($panelId, ENT_QUOTES, 'UTF-8') ?>-recipient">
                        <?= vrm_lang_esc('VrmEmailRecipient', 'Recipient email') ?>
                    </label>
                    <input type="email"
                           class="form-control form-control-sm vrm-email-recipient"
                           name="recipient_email"
                           id="<?= htmlspecialchars($panelId, ENT_QUOTES, 'UTF-8') ?>-recipient"
                           readonly
                           placeholder="<?= vrm_lang_esc('VrmEmailRecipientPlaceholder', 'Select a user or loading…') ?>">
                </div>
                <div class="mb-2">
                    <label class="form-label small mb-1" for="<?= htmlspecialchars($panelId, ENT_QUOTES, 'UTF-8') ?>-subject">
                        <?= vrm_lang_esc('VrmEmailSubject', 'Subject') ?>
                    </label>
                    <input type="text"
                           class="form-control form-control-sm vrm-email-subject"
                           name="email_subject"
                           id="<?= htmlspecialchars($panelId, ENT_QUOTES, 'UTF-8') ?>-subject"
                           maxlength="500">
                </div>
                <div class="mb-2">
                    <label class="form-label small mb-1" for="<?= htmlspecialchars($panelId, ENT_QUOTES, 'UTF-8') ?>-body">
                        <?= vrm_lang_esc('VrmEmailBody', 'Message') ?>
                    </label>
                    <textarea class="form-control form-control-sm vrm-email-body"
                              name="email_body"
                              id="<?= htmlspecialchars($panelId, ENT_QUOTES, 'UTF-8') ?>-body"
                              rows="6"></textarea>
                </div>
                <button type="button"
                        class="btn btn-outline-secondary btn-sm vrm-email-preview-btn"
                        data-vrm-email-preview="<?= htmlspecialchars($panelKey, ENT_QUOTES, 'UTF-8') ?>">
                    <?= vrm_lang_esc('VrmEmailPreview', 'Preview') ?>
                </button>
            </div>
        </div>
    </div>
    <?php
}
