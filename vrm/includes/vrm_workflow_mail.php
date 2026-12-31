<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../lib/VrmWorkflowService.php'));
require_once(realpath(__DIR__ . '/vrm_assignment_workflow.php'));

/** Mail action alias — Team Leader returned review (not a VrmWorkflowService transition). */
const VRM_MAIL_ACTION_RETURN_REVIEW = 'return_review';

/**
 * Consistent HTML wrapper for VRM workflow emails.
 */
function vrm_build_email_template(string $title, string $content): string
{
    $titleEsc = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');

    return '<!DOCTYPE html><html><head><meta charset="UTF-8"></head>'
        . '<body style="font-family: Arial, Helvetica, sans-serif; line-height: 1.5; color: #333; margin: 0; padding: 0;">'
        . '<div style="max-width: 600px; margin: 0 auto; padding: 24px;">'
        . '<div style="background: #0d6efd; color: #fff; padding: 16px 20px; border-radius: 6px 6px 0 0;">'
        . '<h2 style="margin: 0; font-size: 18px;">' . $titleEsc . '</h2></div>'
        . '<div style="border: 1px solid #dee2e6; border-top: none; padding: 20px; border-radius: 0 0 6px 6px;">'
        . $content
        . '<p style="margin-top: 24px; font-size: 12px; color: #6c757d;">'
        . '<em>This is an automated message from the VRM system.</em></p>'
        . '</div></div></body></html>';
}

/**
 * Optional audit hook — logs email attempt to workflow_logs (email_sent).
 *
 * @param array<string, mixed> $metadata
 */
function vrm_workflow_log_email_action(
    mysqli $db,
    int $assessmentId,
    int $actorUserId,
    string $parentAction,
    string $message,
    array $metadata = []
): void {
    $metadata['message'] = $message;
    VrmWorkflowService::logEmailSent($db, $assessmentId, $actorUserId, $parentAction, $metadata);
}

/**
 * Optional email notifications for VRM workflow actions.
 */
final class VrmWorkflowMailService
{
    /**
     * Checkbox POST: send_email=1 sends; omitted or 0 skips.
     */
    public static function parseSendEmailFlag(array $input): bool
    {
        return isset($input['send_email']) && (int) $input['send_email'] === 1;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $transitionResult
     */
    public static function sendForAction(
        mysqli $db,
        string $action,
        int $assessmentId,
        int $actorUserId,
        array $payload,
        array $transitionResult
    ): bool {
        $recipientId = self::resolveRecipientUserId($db, $action, $assessmentId, $payload, $transitionResult);
        if ($recipientId <= 0) {
            vrm_workflow_log_email_action($db, $assessmentId, $actorUserId, $action, 'Email skipped: no recipient', [
                'success' => false,
                'reason' => 'no_recipient',
            ]);

            return false;
        }

        $recipient = self::loadUserContact($recipientId);
        if ($recipient === null) {
            $recipient = ['name' => 'User ' . $recipientId, 'email' => ''];
        }

        $recipientEmailOverride = trim((string) ($payload['recipient_email'] ?? ''));
        if ($recipientEmailOverride !== '') {
            $recipient['email'] = $recipientEmailOverride;
        }

        if ($recipient['email'] === '') {
            vrm_workflow_log_email_action($db, $assessmentId, $actorUserId, $action, 'Email skipped: recipient has no email', [
                'recipient_user_id' => $recipientId,
                'success' => false,
                'reason' => 'no_email',
            ]);

            return false;
        }

        $ctx = vrm_assessment_load_context($db, $assessmentId) ?? ['id' => $assessmentId];
        $assessmentName = trim((string) ($ctx['assessment_name'] ?? ''));
        [$defaultSubject, $defaultBody, $title] = self::buildMessage(
            $action,
            $assessmentId,
            $assessmentName,
            $payload,
            $ctx,
            $transitionResult
        );

        $subject = trim((string) ($payload['email_subject'] ?? ''));
        $bodyRaw = trim((string) ($payload['email_body'] ?? ''));
        if ($subject === '') {
            $subject = $defaultSubject;
        }
        if ($bodyRaw === '') {
            $body = $defaultBody;
        } else {
            $body = self::formatCustomBody($bodyRaw, $title);
        }

        if (!function_exists('send_email')) {
            require_once(realpath(__DIR__ . '/../../includes/mail.php'));
        }

        try {
            send_email($recipient['name'], $recipient['email'], $subject, $body);
            vrm_workflow_log_email_action($db, $assessmentId, $actorUserId, $action, 'Email sent to ' . $recipient['email'], [
                'recipient_user_id' => $recipientId,
                'success' => true,
                'subject' => $subject,
            ]);

            return true;
        } catch (Throwable $e) {
            error_log('[VRM WORKFLOW MAIL] ' . $e->getMessage());
            vrm_workflow_log_email_action($db, $assessmentId, $actorUserId, $action, 'Email send failed', [
                'recipient_user_id' => $recipientId,
                'success' => false,
                'reason' => 'send_failed',
            ]);

            return false;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $transitionResult
     */
    private static function resolveRecipientUserId(
        mysqli $db,
        string $action,
        int $assessmentId,
        array $payload,
        array $transitionResult
    ): int {
        switch ($action) {
            case VrmWorkflowService::ACTION_ASSIGN_TEAM_LEADER:
                return (int) (
                    $payload['user_id']
                    ?? $payload['assigned_user_id']
                    ?? $transitionResult['team_leader_user_id']
                    ?? 0
                );

            case VrmWorkflowService::ACTION_SEND_TO_TEAM_LEADER:
                $tl = (int) ($transitionResult['team_leader_user_id'] ?? 0);
                if ($tl > 0) {
                    return $tl;
                }
                $row = vrm_get_active_assignment($db, $assessmentId, VRM_ASSIGN_ROLE_TEAM_LEADER);

                return (int) ($row['assigned_user_id'] ?? 0);

            case VrmWorkflowService::ACTION_ASSIGN_REVIEWER:
                return (int) ($payload['user_id'] ?? $payload['assigned_user_id'] ?? 0);

            case VrmWorkflowService::ACTION_SUBMIT_REVIEW:
                $tl = (int) ($transitionResult['team_leader_user_id'] ?? 0);
                if ($tl > 0) {
                    return $tl;
                }
                $row = vrm_get_active_assignment($db, $assessmentId, VRM_ASSIGN_ROLE_TEAM_LEADER);
                if ($row === null) {
                    $row = vrm_get_latest_assignment($db, $assessmentId, VRM_ASSIGN_ROLE_TEAM_LEADER);
                }

                return (int) ($row['assigned_user_id'] ?? 0);

            case VrmWorkflowService::ACTION_APPROVE:
            case VRM_MAIL_ACTION_RETURN_REVIEW:
                $ctx = vrm_assessment_load_context($db, $assessmentId);

                return (int) ($ctx['requested_by'] ?? 0);

            default:
                return 0;
        }
    }

    /**
     * @return array{name: string, email: string}|null
     */
    private static function loadUserContact(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        if (!function_exists('get_user_by_id')) {
            require_once(realpath(__DIR__ . '/../../includes/functions.php'));
        }

        $user = get_user_by_id($userId);
        if (!is_array($user) || empty($user['value'])) {
            return null;
        }

        $name = trim((string) ($user['name'] ?? ''));
        $email = trim((string) ($user['email'] ?? ''));
        if (function_exists('try_decrypt')) {
            $decrypted = trim((string) try_decrypt($email));
            if ($decrypted !== '') {
                $email = $decrypted;
            }
        }

        if ($name === '') {
            $name = 'User ' . $userId;
        }

        return ['name' => $name, 'email' => $email];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $transitionResult
     * @return array{0: string, 1: string, 2: string}
     */
    private static function buildMessage(
        string $action,
        int $assessmentId,
        string $assessmentName,
        array $payload,
        array $ctx,
        array $transitionResult
    ): array {
        $link = self::assessmentLink($assessmentId);
        $vendorName = trim((string) ($ctx['vendor_name'] ?? ''));
        $label = $assessmentName !== '' ? $assessmentName : ('Assessment #' . $assessmentId);
        if ($vendorName !== '') {
            $label .= ' (' . $vendorName . ')';
        }

        $notes = trim((string) ($payload['notes'] ?? $payload['comment'] ?? ''));
        $toStatus = trim((string) ($transitionResult['to_status'] ?? $transitionResult['new_status'] ?? ''));

        switch ($action) {
            case VrmWorkflowService::ACTION_ASSIGN_TEAM_LEADER:
                $subject = '[VRM] New Risk Assessment Assigned';
                $title = 'New Risk Assessment Assigned';
                $intro = 'You have been assigned as Team Leader for a vendor risk assessment.';
                $instruction = 'Please log in to review the assessment and assign a reviewer when ready.';
                break;

            case VrmWorkflowService::ACTION_SEND_TO_TEAM_LEADER:
                $subject = '[VRM] New Risk Assessment Assigned';
                $title = 'Risk Assessment Sent to You';
                $intro = 'A vendor risk assessment has been sent to you as Team Leader.';
                $instruction = 'Please log in to review the assessment and assign a reviewer when ready.';
                break;

            case VrmWorkflowService::ACTION_ASSIGN_REVIEWER:
                $subject = '[VRM] Review Task Assigned';
                $title = 'Review Task Assigned';
                $intro = 'You have been assigned as Reviewer for a vendor risk assessment.';
                $instruction = 'Please log in, start the review, and submit your findings when complete.';
                break;

            case VrmWorkflowService::ACTION_SUBMIT_REVIEW:
                $subject = '[VRM] Review Completed — Awaiting Your Approval';
                $title = 'Review Submitted for Approval';
                $intro = 'The assigned reviewer has completed their review. The assessment is awaiting your final approval.';
                $instruction = 'Please log in to approve or return the assessment to the reviewer.';
                break;

            case VrmWorkflowService::ACTION_APPROVE:
                $subject = '[VRM] Assessment Final Approved';
                $title = 'Assessment Approved';
                $intro = 'Your vendor risk assessment has been final approved by the Team Leader.';
                $instruction = 'No further action is required unless the assessment is reopened.';
                break;

            case VRM_MAIL_ACTION_RETURN_REVIEW:
                $subject = '[VRM] Assessment Returned for Revision';
                $title = 'Assessment Returned';
                $intro = 'The Team Leader has returned your vendor risk assessment for further review.';
                $instruction = 'Please log in to review the feedback and coordinate with the reviewer.';
                break;

            default:
                $subject = '[VRM] Workflow Notification';
                $title = 'VRM Notification';
                $intro = 'You have a new task in the VRM system.';
                $instruction = 'Please log in to the system to proceed.';
        }

        $content = '<p>Hello,</p>';
        $content .= '<p>' . htmlspecialchars($intro, ENT_QUOTES, 'UTF-8') . '</p>';
        $content .= '<p><strong>Assessment:</strong> ' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '<br>';
        $content .= '<strong>Assessment ID:</strong> ' . (int) $assessmentId;
        if ($toStatus !== '') {
            $content .= '<br><strong>Status:</strong> ' . htmlspecialchars($toStatus, ENT_QUOTES, 'UTF-8');
        }
        $content .= '</p>';
        if ($notes !== '') {
            $content .= '<p><strong>Notes:</strong> ' . nl2br(htmlspecialchars($notes, ENT_QUOTES, 'UTF-8')) . '</p>';
        }
        $content .= '<p>' . htmlspecialchars($instruction, ENT_QUOTES, 'UTF-8') . '</p>';
        if ($link !== '') {
            $content .= '<p><a href="' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '" '
                . 'style="display:inline-block;padding:10px 16px;background:#0d6efd;color:#fff;text-decoration:none;border-radius:4px;">'
                . 'Open Assessment in VRM</a></p>';
        }

        $body = vrm_build_email_template($title, $content);

        return [$subject, $body, $title];
    }

    /**
     * Wrap user-edited plain text in the standard HTML template.
     */
    private static function formatCustomBody(string $bodyRaw, string $title): string
    {
        if (stripos($bodyRaw, '<html') !== false || stripos($bodyRaw, '<p') !== false) {
            return $bodyRaw;
        }

        $content = '<p>' . nl2br(htmlspecialchars($bodyRaw, ENT_QUOTES, 'UTF-8')) . '</p>';

        return vrm_build_email_template($title, $content);
    }

    /**
     * Plain-text default body for UI textarea prefills.
     *
     * @param array<string, mixed> $ctx
     */
    public static function defaultPlainBody(
        string $action,
        int $assessmentId,
        string $assessmentName,
        array $ctx,
        ?string $recipientName = null,
        ?string $notes = null
    ): string {
        $vendorName = trim((string) ($ctx['vendor_name'] ?? ''));
        $label = $assessmentName !== '' ? $assessmentName : ('Assessment #' . $assessmentId);
        if ($vendorName !== '') {
            $label .= ' (' . $vendorName . ')';
        }
        $link = self::assessmentLink($assessmentId);
        $greeting = $recipientName !== null && $recipientName !== ''
            ? 'Hello ' . $recipientName . ','
            : 'Hello,';

        $intro = match ($action) {
            VrmWorkflowService::ACTION_ASSIGN_TEAM_LEADER,
            VrmWorkflowService::ACTION_SEND_TO_TEAM_LEADER => 'You have been assigned as Team Leader for a vendor risk assessment.',
            VrmWorkflowService::ACTION_ASSIGN_REVIEWER => 'You have been assigned as Reviewer for a vendor risk assessment.',
            VrmWorkflowService::ACTION_SUBMIT_REVIEW => 'The assigned reviewer has completed their review. The assessment is awaiting your final approval.',
            VrmWorkflowService::ACTION_APPROVE => 'Your vendor risk assessment has been final approved by the Team Leader.',
            VRM_MAIL_ACTION_RETURN_REVIEW => 'The Team Leader has returned your vendor risk assessment for further review.',
            default => 'You have a new task in the VRM system.',
        };

        $lines = [
            $greeting,
            '',
            $intro,
            '',
            'Assessment: ' . $label,
            'Assessment ID: ' . $assessmentId,
        ];
        if ($notes !== null && trim($notes) !== '') {
            $lines[] = '';
            $lines[] = 'Notes: ' . trim($notes);
        }
        $lines[] = '';
        $lines[] = 'Please log in to the system to proceed.';
        if ($link !== '') {
            $lines[] = '';
            $lines[] = 'Open assessment: ' . $link;
        }

        return implode("\n", $lines);
    }

    /**
     * Default subject line for workflow email UI.
     */
    public static function defaultSubject(string $action): string
    {
        return match ($action) {
            VrmWorkflowService::ACTION_ASSIGN_TEAM_LEADER,
            VrmWorkflowService::ACTION_SEND_TO_TEAM_LEADER => '[VRM] New Risk Assessment Assigned',
            VrmWorkflowService::ACTION_ASSIGN_REVIEWER => '[VRM] Review Task Assigned',
            VrmWorkflowService::ACTION_SUBMIT_REVIEW => '[VRM] Review Completed — Awaiting Your Approval',
            VrmWorkflowService::ACTION_APPROVE => '[VRM] Assessment Final Approved',
            VRM_MAIL_ACTION_RETURN_REVIEW => '[VRM] Assessment Returned for Revision',
            default => '[VRM] Workflow Notification',
        };
    }

    private static function assessmentLink(int $assessmentId): string
    {
        if ($assessmentId <= 0) {
            return '';
        }

        $base = '';
        if (function_exists('get_base_url')) {
            $base = (string) get_base_url();
        } elseif (defined('BASE_URL')) {
            $base = (string) BASE_URL;
        }

        $base = rtrim($base, '/');
        if ($base === '') {
            return '/vrm/risk_assessment.php?id=' . $assessmentId;
        }

        return $base . '/vrm/risk_assessment.php?id=' . $assessmentId;
    }
}
