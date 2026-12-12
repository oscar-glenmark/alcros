<?php
/**
 * Background CSV import jobs (see includes/records_import_jobs.php).
 *
 * GET  ?action=status[&id=N]          current job of this staff member (active, or finished but not yet shown)
 * POST ?action=create                 JSON {import_type, file_name, file_size}
 * POST ?action=chunk&id=N&offset=B    raw file bytes (application/octet-stream)
 * POST ?action=start&id=N             upload complete: read header row, queue the job
 * POST ?action=tick&id=N              import the next batches (a few seconds of work)
 * POST ?action=stop&id=N              stop after the current batch
 * POST ?action=ack&id=N               result pop-up shown
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/api_helpers.php';
require_once __DIR__ . '/../includes/printing.php';
require_once __DIR__ . '/../includes/record_locks.php';
require_once __DIR__ . '/../includes/civil_record_schema.php';
require_once __DIR__ . '/../includes/cascading_location.php';
require_once __DIR__ . '/../includes/records_form.php';
require_once __DIR__ . '/../includes/records_csv_import.php';
require_once __DIR__ . '/../includes/records_import_jobs.php';

requireStaffLogin();
requirePageAccess('records.php');
assertStaffCanManageCivilRecords();

// A PHP notice printed into the reply would break the JSON the pages read.
@ini_set('display_errors', '0');
while (ob_get_level() > 0) {
    ob_end_clean();
}

$action = (string) ($_GET['action'] ?? '');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$staffId = staffId();

if ($action !== 'status' && $method !== 'POST') {
    apiError('Method not allowed.', 405);
}
if ($method === 'POST') {
    requireStaffPostCsrf();
}

@set_time_limit(120);

try {
    $pdo = getDB();
    ensureRecordsImportJobsTable($pdo);

    if ($action === 'status') {
        $id = (int) ($_GET['id'] ?? 0);
        $job = $id > 0 ? recordsImportJobForStaff($pdo, $id, $staffId) : null;
        if (!$job) {
            $job = recordsImportJobCurrentForStaff($pdo, $staffId);
        }
        apiJsonResponse(['ok' => true, 'job' => recordsImportJobPublic($job)]);
    }

    if ($action === 'create') {
        $payload = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($payload)) {
            apiError('Invalid request.', 422);
        }
        $job = recordsImportJobCreate(
            $pdo,
            $staffId,
            (string) ($payload['import_type'] ?? ''),
            (string) ($payload['file_name'] ?? ''),
            (int) ($payload['file_size'] ?? 0)
        );
        apiJsonResponse(['ok' => true, 'job' => recordsImportJobPublic($job)]);
    }

    $id = (int) ($_GET['id'] ?? 0);
    $job = $id > 0 ? recordsImportJobForStaff($pdo, $id, $staffId) : null;
    if (!$job) {
        apiError('Import not found.', 404);
    }

    switch ($action) {
        case 'chunk':
            $data = (string) file_get_contents('php://input');
            $job = recordsImportJobAppendChunk($pdo, $job, (int) ($_GET['offset'] ?? -1), $data);
            apiJsonResponse(['ok' => true, 'job' => recordsImportJobPublic($job)]);
            break;
        case 'start':
            $job = recordsImportJobStart($pdo, $job);
            apiJsonResponse(['ok' => true, 'job' => recordsImportJobPublic($job)]);
            break;
        case 'tick':
            $result = recordsImportJobTick($pdo, $job);
            apiJsonResponse(['ok' => true, 'busy' => $result['busy'], 'job' => recordsImportJobPublic($result['job'])]);
            break;
        case 'stop':
            $job = recordsImportJobStop($pdo, $job);
            apiJsonResponse(['ok' => true, 'job' => recordsImportJobPublic($job)]);
            break;
        case 'ack':
            $job = recordsImportJobAcknowledge($pdo, $job);
            apiJsonResponse(['ok' => true, 'job' => recordsImportJobPublic($job)]);
            break;
        default:
            apiError('Unknown action.', 400);
    }
} catch (InvalidArgumentException $e) {
    apiError($e->getMessage(), 422);
} catch (PDOException $e) {
    // PDOException is a RuntimeException: never show database messages to the page.
    error_log('ALCROS import job API database error: ' . $e->getMessage());
    apiError('The import request failed. Please try again.', 500);
} catch (RuntimeException $e) {
    apiError($e->getMessage(), 409);
} catch (Throwable $e) {
    error_log('ALCROS import job API failed: ' . $e->getMessage());
    apiError('The import request failed. Please try again.', 500);
}
