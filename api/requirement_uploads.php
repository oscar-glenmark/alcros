<?php
/**
 * Staff: list and review a citizen's requirement document uploads.
 * GET  ?context=request|appointment&id=N
 * POST context, id, upload_id, status (accepted|reupload|pending), note (reason from the list), note_detail (optional)
 * POST context, id, action=notify  (email / SMS the citizen the re-upload list and link)
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/api_helpers.php';
require_once __DIR__ . '/../includes/requirement_uploads.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$input = $method === 'POST' ? $_POST : $_GET;
$context = trim((string) ($input['context'] ?? ''));
$contextId = (int) ($input['id'] ?? 0);

if ($context === 'request') {
    requirePageAccess('manage_request.php');
} elseif ($context === 'appointment') {
    requirePageAccess('appointment.php');
} else {
    requireStaffLogin();
    apiError('Invalid context.', 422);
}

if ($contextId <= 0) {
    apiError('Invalid record.', 422);
}

/** @return array{0: string, 1: int}|null owner type and id holding the uploads */
function requirementUploadsResolveOwner(PDO $pdo, string $context, int $id): ?array
{
    if ($context === 'request') {
        $stmt = $pdo->prepare('SELECT id FROM document_requests WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);

        return $stmt->fetchColumn() !== false ? [REQUIREMENT_UPLOAD_OWNER_REQUEST, $id] : null;
    }

    $stmt = $pdo->prepare('SELECT id, tracking_code FROM appointments WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    $trackingCode = trim((string) ($row['tracking_code'] ?? ''));
    if ($trackingCode !== '') {
        $reqStmt = $pdo->prepare('SELECT id FROM document_requests WHERE tracking_code = ? ORDER BY id DESC LIMIT 1');
        $reqStmt->execute([$trackingCode]);
        $requestId = $reqStmt->fetchColumn();
        if ($requestId !== false) {
            return [REQUIREMENT_UPLOAD_OWNER_REQUEST, (int) $requestId];
        }
    }

    return [REQUIREMENT_UPLOAD_OWNER_APPOINTMENT, $id];
}

try {
    $pdo = getDB();
    ensureRequirementUploadsTable($pdo);

    $owner = requirementUploadsResolveOwner($pdo, $context, $contextId);
    if ($owner === null) {
        apiError('Record not found.', 404);
    }
    [$ownerType, $ownerId] = $owner;

    $notice = null;
    if ($method === 'POST' && ($_POST['action'] ?? '') === 'notify') {
        $result = requirementUploadNotifyReupload($pdo, $ownerType, $ownerId);
        if ($result['count'] === 0) {
            apiError($result['message'], 422);
        }
        $notice = $result;
        logActivity(
            staffId(),
            'Requirement Re-upload Requested',
            $result['count'] . ' document(s) (' . $ownerType . ' #' . $ownerId . ')'
            . ($result['ok'] ? ' - sent by ' . trim(($result['email'] ? 'email ' : '') . ($result['sms'] ? 'SMS' : '')) : ' - not sent')
        );
    } elseif ($method === 'POST') {
        $uploadId = (int) ($_POST['upload_id'] ?? 0);
        $status = trim((string) ($_POST['status'] ?? ''));
        $note = trim((string) ($_POST['note'] ?? ''));
        if (!in_array($status, ['accepted', 'reupload', 'pending'], true)) {
            apiError('Invalid review status.', 422);
        }
        if ($status === 'reupload' && $note === '') {
            apiError('Please give a reason for re-upload.', 422);
        }
        if ($status === 'reupload' && !in_array($note, requirementUploadReuploadReasons(), true)) {
            apiError('Please choose a reason from the list.', 422);
        }
        // Optional note to the citizen, saved after the reason ("Reason - note").
        $noteDetail = requirementUploadCleanStaffNote((string) ($_POST['note_detail'] ?? ''));
        if ($status === 'reupload' && $noteDetail !== '') {
            $note .= ' - ' . $noteDetail;
        }

        $stmt = $pdo->prepare(
            'SELECT id, label, file_path FROM citizen_requirement_uploads WHERE id = ? AND owner_type = ? AND owner_id = ? LIMIT 1'
        );
        $stmt->execute([$uploadId, $ownerType, $ownerId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$item) {
            apiError('Document not found.', 404);
        }
        if (empty($item['file_path'])) {
            apiError('This document was not uploaded.', 422);
        }

        $pdo->prepare(
            'UPDATE citizen_requirement_uploads
             SET status = ?, staff_note = ?, reviewed_by = ?, reviewed_at = NOW(), notified_at = NULL
             WHERE id = ?'
        )->execute([
            $status,
            $status === 'reupload' ? substr($note, 0, 255) : null,
            $status === 'pending' ? null : staffId(),
            $uploadId,
        ]);

        $statusText = ['accepted' => 'Accepted', 'reupload' => 'Needs re-upload', 'pending' => 'Reset'][$status];
        logActivity(
            staffId(),
            'Requirement Reviewed',
            $statusText . ': ' . $item['label'] . ' (' . $ownerType . ' #' . $ownerId . ')'
            . ($status === 'reupload' ? ' - ' . substr($note, 0, 200) : '')
        );
    }

    $payload = requirementUploadViewPayload(requirementUploadFetchRows($pdo, $ownerType, $ownerId));
    $open = false;
    $contact = requirementUploadOwnerContact($pdo, $ownerType, $ownerId);
    if ($contact) {
        $open = requirementUploadOwnerIsOpen($ownerType, $contact);
    }
    apiJsonResponse([
        'items'   => $payload['items'],
        'summary' => $payload['summary'],
        'badge'   => requirementUploadBadgeInfo($payload['summary']),
        'can_notify' => $open,
        'notice'  => $notice,
    ]);
} catch (Throwable $e) {
    error_log('ALCROS requirement uploads API: ' . $e->getMessage());
    apiError('Unable to load requirement documents.', 500);
}
