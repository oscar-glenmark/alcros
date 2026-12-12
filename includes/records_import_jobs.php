<?php
/**
 * Background CSV import jobs (Records > Import).
 *
 * The browser uploads the CSV in pieces to storage/imports/, then any open staff page keeps
 * the job moving by calling "tick", which imports the next batches with the same rules as the
 * in-page import (importCsvParsedRows: validation, duplicate registry skip, book/page numbering).
 * Progress is committed per batch together with the rows, so a closed tab or failed request
 * never imports a batch twice: the next tick continues from the saved file position.
 */

require_once __DIR__ . '/records_csv_import.php';

const RECORDS_IMPORT_JOB_BATCH_ROWS = 250;
const RECORDS_IMPORT_JOB_TICK_SECONDS = 8;
const RECORDS_IMPORT_JOB_LEASE_SECONDS = 120;
const RECORDS_IMPORT_JOB_MAX_BYTES = 200 * 1024 * 1024;
const RECORDS_IMPORT_JOB_CHUNK_MAX_BYTES = 4 * 1024 * 1024;
const RECORDS_IMPORT_JOB_STALE_UPLOAD_SECONDS = 600;
const RECORDS_IMPORT_JOB_MAX_RETRIES = 5;
const RECORDS_IMPORT_JOB_MAX_ERRORS = 50;

function ensureRecordsImportJobsTable(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS records_import_jobs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            staff_id VARCHAR(50) NOT NULL,
            import_type VARCHAR(20) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'uploading',
            file_name VARCHAR(255) NOT NULL DEFAULT '',
            file_path VARCHAR(255) NOT NULL DEFAULT '',
            file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
            uploaded_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            processing_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
            csv_delimiter VARCHAR(2) NOT NULL DEFAULT ',',
            headers_json MEDIUMTEXT NULL,
            byte_offset BIGINT UNSIGNED NOT NULL DEFAULT 0,
            next_line INT UNSIGNED NOT NULL DEFAULT 1,
            imported INT UNSIGNED NOT NULL DEFAULT 0,
            skipped INT UNSIGNED NOT NULL DEFAULT 0,
            sample_skipped INT UNSIGNED NOT NULL DEFAULT 0,
            errors_json MEDIUMTEXT NULL,
            message VARCHAR(500) NOT NULL DEFAULT '',
            stop_requested TINYINT(1) NOT NULL DEFAULT 0,
            retry_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
            lease_until INT UNSIGNED NULL,
            notified TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            finished_at TIMESTAMP NULL DEFAULT NULL,
            INDEX idx_import_jobs_staff_status (staff_id, status)
        ) ENGINE=InnoDB"
    );
    $done = true;
}

function recordsImportJobsDir(): string
{
    $dir = __DIR__ . '/../storage/imports';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    return $dir;
}

function recordsImportJobAbsolutePath(array $job): string
{
    $name = basename((string) ($job['file_path'] ?? ''));

    return recordsImportJobsDir() . '/' . $name;
}

function recordsImportJobDeleteFile(array $job): void
{
    if (($job['file_path'] ?? '') === '') {
        return;
    }
    $path = recordsImportJobAbsolutePath($job);
    if (is_file($path)) {
        @unlink($path);
    }
}

function recordsImportJobIsActiveStatus(string $status): bool
{
    return in_array($status, ['uploading', 'queued', 'running'], true);
}

function recordsImportJobFetch(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM records_import_jobs WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

/** The job only if it belongs to this staff member. */
function recordsImportJobForStaff(PDO $pdo, int $id, string $staffId): ?array
{
    $job = recordsImportJobFetch($pdo, $id);
    if (!$job || (string) $job['staff_id'] !== $staffId) {
        return null;
    }

    return $job;
}

/** Uploads abandoned mid-way (page closed during upload) are stopped after 10 minutes without data. */
function recordsImportJobExpireStaleUploads(PDO $pdo, string $staffId): void
{
    $stmt = $pdo->prepare(
        "SELECT * FROM records_import_jobs
         WHERE staff_id = ? AND status = 'uploading'
           AND updated_at < (NOW() - INTERVAL " . (int) RECORDS_IMPORT_JOB_STALE_UPLOAD_SECONDS . " SECOND)"
    );
    $stmt->execute([$staffId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $job) {
        recordsImportJobFinish($pdo, $job, 'stopped', 'Upload did not finish.', false);
    }
}

function recordsImportJobActiveForStaff(PDO $pdo, string $staffId): ?array
{
    recordsImportJobExpireStaleUploads($pdo, $staffId);
    $stmt = $pdo->prepare(
        "SELECT * FROM records_import_jobs
         WHERE staff_id = ? AND status IN ('uploading', 'queued', 'running')
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$staffId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

/** Active job, or the latest finished one whose result pop-up was not shown yet. */
function recordsImportJobCurrentForStaff(PDO $pdo, string $staffId): ?array
{
    $active = recordsImportJobActiveForStaff($pdo, $staffId);
    if ($active) {
        return $active;
    }
    $stmt = $pdo->prepare(
        "SELECT * FROM records_import_jobs
         WHERE staff_id = ? AND status IN ('done', 'stopped', 'failed') AND notified = 0
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$staffId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function recordsImportJobPublic(?array $job): ?array
{
    if (!$job) {
        return null;
    }
    $status = (string) $job['status'];
    $fileSize = (int) $job['file_size'];
    $processingSize = max(1, (int) $job['processing_size']);
    if ($status === 'uploading') {
        $percent = $fileSize > 0 ? (int) floor(((int) $job['uploaded_bytes'] / $fileSize) * 100) : 0;
    } elseif ($status === 'done') {
        $percent = 100;
    } else {
        $percent = (int) floor(((int) $job['byte_offset'] / $processingSize) * 100);
    }
    $errors = json_decode((string) ($job['errors_json'] ?? ''), true);

    return [
        'id' => (int) $job['id'],
        'import_type' => (string) $job['import_type'],
        'status' => $status,
        'active' => recordsImportJobIsActiveStatus($status),
        'file_name' => (string) $job['file_name'],
        'file_size' => $fileSize,
        'uploaded_bytes' => (int) $job['uploaded_bytes'],
        'percent' => max(0, min(100, $percent)),
        'imported' => (int) $job['imported'],
        'skipped' => (int) $job['skipped'],
        'sample_skipped' => (int) $job['sample_skipped'],
        'errors' => is_array($errors) ? array_slice($errors, 0, 3) : [],
        'message' => (string) $job['message'],
        'stop_requested' => (int) $job['stop_requested'] === 1,
        'notified' => (int) $job['notified'] === 1,
    ];
}

function recordsImportJobCreate(PDO $pdo, string $staffId, string $importType, string $fileName, int $fileSize): array
{
    if (!in_array($importType, ['birth', 'death', 'marriage'], true)) {
        throw new InvalidArgumentException('Invalid import type.');
    }
    if ($fileSize <= 0) {
        throw new InvalidArgumentException('The CSV file is empty.');
    }
    if ($fileSize > RECORDS_IMPORT_JOB_MAX_BYTES) {
        throw new InvalidArgumentException('The CSV file is too large (maximum ' . (int) (RECORDS_IMPORT_JOB_MAX_BYTES / 1048576) . ' MB).');
    }
    if (recordsImportJobActiveForStaff($pdo, $staffId)) {
        throw new RuntimeException('An import is already running. Wait for it to finish or stop it first.');
    }

    $dir = recordsImportJobsDir();
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('The server cannot store the import file (storage/imports is not writable).');
    }

    $cleanName = trim(preg_replace('/[^\w .()\-]+/u', '_', basename($fileName)) ?? '');
    $cleanName = mb_substr($cleanName !== '' ? $cleanName : 'import.csv', 0, 200);

    $stmt = $pdo->prepare(
        "INSERT INTO records_import_jobs (staff_id, import_type, status, file_name, file_size)
         VALUES (?, ?, 'uploading', ?, ?)"
    );
    $stmt->execute([$staffId, $importType, $cleanName, $fileSize]);
    $id = (int) $pdo->lastInsertId();

    $storedName = 'job_' . $id . '_' . bin2hex(random_bytes(8)) . '.csv';
    if (@file_put_contents($dir . '/' . $storedName, '') === false) {
        $pdo->prepare("UPDATE records_import_jobs SET status = 'failed', message = 'Could not create the import file.', finished_at = NOW(), notified = 1 WHERE id = ?")->execute([$id]);
        throw new RuntimeException('The server cannot store the import file.');
    }
    $pdo->prepare('UPDATE records_import_jobs SET file_path = ? WHERE id = ?')->execute([$storedName, $id]);

    return recordsImportJobFetch($pdo, $id) ?? [];
}

/** Appends one uploaded piece. A piece at the wrong offset is ignored so the browser can resend from uploaded_bytes. */
function recordsImportJobAppendChunk(PDO $pdo, array $job, int $offset, string $data): array
{
    if ($job['status'] !== 'uploading') {
        throw new InvalidArgumentException('This import is no longer accepting file data.');
    }
    $uploaded = (int) $job['uploaded_bytes'];
    if ($offset !== $uploaded) {
        return $job;
    }
    $length = strlen($data);
    if ($length === 0 || $length > RECORDS_IMPORT_JOB_CHUNK_MAX_BYTES) {
        throw new InvalidArgumentException('Invalid upload piece.');
    }
    if ($uploaded + $length > (int) $job['file_size']) {
        throw new InvalidArgumentException('The upload is larger than the selected file.');
    }

    $path = recordsImportJobAbsolutePath($job);
    clearstatcache(true, $path);
    if (!is_file($path) || filesize($path) !== $uploaded) {
        // File and record disagree (e.g. a lost write): truncate back to what the record says.
        $fh = @fopen($path, 'c');
        if ($fh === false) {
            throw new RuntimeException('Could not write the import file.');
        }
        ftruncate($fh, $uploaded);
        fclose($fh);
    }
    if (@file_put_contents($path, $data, FILE_APPEND | LOCK_EX) !== $length) {
        throw new RuntimeException('Could not write the import file.');
    }

    $pdo->prepare('UPDATE records_import_jobs SET uploaded_bytes = ? WHERE id = ? AND uploaded_bytes = ?')
        ->execute([$uploaded + $length, (int) $job['id'], $uploaded]);

    return recordsImportJobFetch($pdo, (int) $job['id']) ?? $job;
}

/**
 * Same as readCsvRow(), with fgetcsv's escape argument passed explicitly
 * (PHP 8.4+ deprecates relying on its default; a notice must not break the JSON reply).
 */
function recordsImportJobReadCsvRow($handle, string $delimiter): array|false
{
    $row = fgetcsv($handle, 0, $delimiter, '"', '\\');
    if ($row === false) {
        return false;
    }
    if (isset($row[0])) {
        $row[0] = preg_replace('/^\xEF\xBB\xBF/u', '', (string) $row[0]);
    }

    return trimLeadingEmptyCsvCells(expandCsvRowIfMerged($row, $delimiter));
}

/** Upload complete: read the header row and queue the job for processing. */
function recordsImportJobStart(PDO $pdo, array $job): array
{
    if ($job['status'] !== 'uploading') {
        return $job;
    }
    if ((int) $job['uploaded_bytes'] !== (int) $job['file_size']) {
        throw new InvalidArgumentException('The file upload is not complete yet.');
    }

    $path = recordsImportJobAbsolutePath($job);
    [$csvPath, $tempPath] = prepareCsvImportFile($path);
    if ($tempPath !== null) {
        // UTF-16 file: keep the converted UTF-8 copy as the job file.
        if (!@copy($tempPath, $path)) {
            @unlink($tempPath);
            throw new RuntimeException('Could not prepare the import file.');
        }
        @unlink($tempPath);
    }

    $delimiter = detectCsvDelimiter($path);
    $handle = @fopen($path, 'r');
    if ($handle === false) {
        throw new RuntimeException('Could not read the import file.');
    }
    try {
        $first = recordsImportJobReadCsvRow($handle, $delimiter);
        while ($first !== false && isCsvRowEmpty($first)) {
            $first = recordsImportJobReadCsvRow($handle, $delimiter);
        }
        if ($first === false) {
            recordsImportJobFinish($pdo, $job, 'failed', 'The CSV file has no data rows to import.', false);
            return recordsImportJobFetch($pdo, (int) $job['id']) ?? $job;
        }

        if (csvRowLooksLikeHeader($first)) {
            $headers = normalizeCsvHeaderRow($first);
            $byteOffset = (int) ftell($handle);
            $nextLine = 2;
            if (recordsImportJobReadCsvRow($handle, $delimiter) === false) {
                recordsImportJobFinish($pdo, $job, 'failed', 'The CSV file has no data rows to import.', false);
                return recordsImportJobFetch($pdo, (int) $job['id']) ?? $job;
            }
        } else {
            $headers = [];
            $byteOffset = 0;
            $nextLine = 1;
        }
    } finally {
        fclose($handle);
    }

    clearstatcache(true, $path);
    $pdo->prepare(
        "UPDATE records_import_jobs
         SET status = 'queued', csv_delimiter = ?, headers_json = ?, byte_offset = ?, next_line = ?, processing_size = ?
         WHERE id = ? AND status = 'uploading'"
    )->execute([$delimiter, json_encode($headers), $byteOffset, $nextLine, (int) filesize($path), (int) $job['id']]);

    return recordsImportJobFetch($pdo, (int) $job['id']) ?? $job;
}

/** Ends a job: final status, file removed, activity logged when rows were imported. */
function recordsImportJobFinish(PDO $pdo, array $job, string $status, string $message, bool $logActivity = true): void
{
    $pdo->prepare(
        'UPDATE records_import_jobs
         SET status = ?, message = ?, lease_until = NULL, finished_at = NOW()
         WHERE id = ?'
    )->execute([$status, mb_substr($message, 0, 500), (int) $job['id']]);
    recordsImportJobDeleteFile($job);

    if ($logActivity) {
        $fresh = recordsImportJobFetch($pdo, (int) $job['id']) ?? $job;
        $total = (int) $fresh['imported'];
        if ($total > 0) {
            logActivity(
                (string) $fresh['staff_id'],
                'CSV Import',
                'Imported ' . number_format($total) . ' ' . $fresh['import_type'] . ' record(s) via bulk upload'
                    . ($status === 'stopped' ? ' (stopped before the end)' : '')
                    . ($status === 'failed' ? ' (ended early)' : '')
            );
        }
    }
}

/** Stop requested: if every row was already read, it simply finished. */
function recordsImportJobFinishStopped(PDO $pdo, array $job): void
{
    if ((int) $job['processing_size'] > 0 && (int) $job['byte_offset'] >= (int) $job['processing_size']) {
        recordsImportJobFinish($pdo, $job, 'done', 'Import complete.');
        return;
    }
    recordsImportJobFinish($pdo, $job, 'stopped', 'Import stopped before the end. Import the same file again to add the rest; rows already imported are skipped.');
}

function recordsImportJobAcquireLease(PDO $pdo, int $id): bool
{
    $now = time();
    $stmt = $pdo->prepare(
        "UPDATE records_import_jobs
         SET lease_until = ?
         WHERE id = ? AND status IN ('queued', 'running') AND (lease_until IS NULL OR lease_until < ?)"
    );
    $stmt->execute([$now + RECORDS_IMPORT_JOB_LEASE_SECONDS, $id, $now]);

    return $stmt->rowCount() > 0;
}

/**
 * Imports the next batches for up to RECORDS_IMPORT_JOB_TICK_SECONDS.
 * Returns ['job' => row, 'busy' => bool]; busy = another request is processing this job.
 */
function recordsImportJobTick(PDO $pdo, array $job): array
{
    $id = (int) $job['id'];
    if (!in_array($job['status'], ['queued', 'running'], true)) {
        return ['job' => $job, 'busy' => false];
    }
    if (!recordsImportJobAcquireLease($pdo, $id)) {
        return ['job' => recordsImportJobFetch($pdo, $id) ?? $job, 'busy' => true];
    }
    $pdo->prepare("UPDATE records_import_jobs SET status = 'running' WHERE id = ? AND status = 'queued'")->execute([$id]);

    ensurePersonNamePartColumns($pdo);
    ensureCivilRecordTypeTables($pdo);
    ensureCivilRecordPrintSchema($pdo);
    ensurePrintDocumentKindColumn($pdo);

    $job = recordsImportJobFetch($pdo, $id) ?? $job;
    $path = recordsImportJobAbsolutePath($job);
    $handle = is_file($path) ? @fopen($path, 'r') : false;
    if ($handle === false) {
        recordsImportJobFinish($pdo, $job, 'failed', 'The import file is missing on the server. Import the file again; rows already imported are skipped.');
        return ['job' => recordsImportJobFetch($pdo, $id) ?? $job, 'busy' => false];
    }

    $headers = json_decode((string) ($job['headers_json'] ?? '[]'), true);
    $headers = is_array($headers) ? $headers : [];
    $delimiter = (string) ($job['csv_delimiter'] ?: ',');
    $started = microtime(true);

    try {
        while (true) {
            $flags = $pdo->prepare('SELECT stop_requested FROM records_import_jobs WHERE id = ?');
            $flags->execute([$id]);
            if ((int) $flags->fetchColumn() === 1) {
                fclose($handle);
                $handle = null;
                recordsImportJobFinishStopped($pdo, $job);
                break;
            }

            fseek($handle, (int) $job['byte_offset']);
            $rows = [];
            while (count($rows) < RECORDS_IMPORT_JOB_BATCH_ROWS) {
                $row = recordsImportJobReadCsvRow($handle, $delimiter);
                if ($row === false) {
                    break;
                }
                $rows[] = $row;
            }

            if ($rows === []) {
                fclose($handle);
                $handle = null;
                recordsImportJobFinish($pdo, $job, 'done', 'Import complete.');
                break;
            }

            $newOffset = (int) ftell($handle);
            $startLine = (int) $job['next_line'];

            try {
                $pdo->beginTransaction();
                $result = importCsvParsedRows($pdo, (string) $job['import_type'], $headers, $rows, $startLine);

                $errors = json_decode((string) ($job['errors_json'] ?? ''), true);
                $errors = is_array($errors) ? $errors : [];
                foreach (($result['errors'] ?? []) as $err) {
                    if (count($errors) >= RECORDS_IMPORT_JOB_MAX_ERRORS) {
                        break;
                    }
                    $errors[] = (string) $err;
                }

                $pdo->prepare(
                    'UPDATE records_import_jobs
                     SET byte_offset = ?, next_line = ?, imported = imported + ?, skipped = skipped + ?,
                         sample_skipped = sample_skipped + ?, errors_json = ?, retry_count = 0, lease_until = ?
                     WHERE id = ?'
                )->execute([
                    $newOffset,
                    $startLine + count($rows),
                    (int) ($result['imported'] ?? 0),
                    (int) ($result['skipped'] ?? 0),
                    (int) ($result['sample_skipped'] ?? 0),
                    json_encode($errors),
                    time() + RECORDS_IMPORT_JOB_LEASE_SECONDS,
                    $id,
                ]);

                if ($pdo->inTransaction()) {
                    try {
                        $pdo->commit();
                    } catch (PDOException $commitErr) {
                        // Same as the in-page import: MySQL may have committed implicitly after DDL.
                        if ((int) ($result['imported'] ?? 0) <= 0) {
                            throw $commitErr;
                        }
                        error_log('ALCROS import job commit skipped: ' . $commitErr->getMessage());
                    }
                }
            } catch (Throwable $batchErr) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                // Nothing of this batch was saved; the next tick retries it from the same position.
                $retries = (int) $job['retry_count'] + 1;
                error_log('ALCROS import job ' . $id . ' batch failed (try ' . $retries . '): ' . $batchErr->getMessage());
                if ($retries >= RECORDS_IMPORT_JOB_MAX_RETRIES || $batchErr instanceof InvalidArgumentException) {
                    fclose($handle);
                    $handle = null;
                    $message = $batchErr instanceof InvalidArgumentException
                        ? $batchErr->getMessage()
                        : 'An import batch kept failing. Import the same file again to add the rest; rows already imported are skipped.';
                    recordsImportJobFinish($pdo, $job, 'failed', $message);
                } else {
                    $pdo->prepare('UPDATE records_import_jobs SET retry_count = ?, lease_until = NULL WHERE id = ?')->execute([$retries, $id]);
                }
                break;
            }

            $job = recordsImportJobFetch($pdo, $id) ?? $job;
            if ((microtime(true) - $started) >= RECORDS_IMPORT_JOB_TICK_SECONDS) {
                break;
            }
        }
    } finally {
        if (is_resource($handle)) {
            fclose($handle);
        }
    }

    // Release the lease if the job is still going, so the next tick (any tab) can continue.
    $pdo->prepare("UPDATE records_import_jobs SET lease_until = NULL WHERE id = ? AND status IN ('queued', 'running')")->execute([$id]);

    return ['job' => recordsImportJobFetch($pdo, $id) ?? $job, 'busy' => false];
}

function recordsImportJobStop(PDO $pdo, array $job): array
{
    $id = (int) $job['id'];
    if ($job['status'] === 'uploading') {
        recordsImportJobFinish($pdo, $job, 'stopped', 'Import stopped during upload. Nothing was imported.', false);
        return recordsImportJobFetch($pdo, $id) ?? $job;
    }
    if (!in_array($job['status'], ['queued', 'running'], true)) {
        return $job;
    }
    $pdo->prepare('UPDATE records_import_jobs SET stop_requested = 1 WHERE id = ?')->execute([$id]);
    // Nobody processing right now: stop immediately. Otherwise the running tick stops after its batch.
    if (recordsImportJobAcquireLease($pdo, $id)) {
        $fresh = recordsImportJobFetch($pdo, $id) ?? $job;
        recordsImportJobFinishStopped($pdo, $fresh);
    }

    return recordsImportJobFetch($pdo, $id) ?? $job;
}

function recordsImportJobAcknowledge(PDO $pdo, array $job): array
{
    if (!recordsImportJobIsActiveStatus((string) $job['status'])) {
        $pdo->prepare('UPDATE records_import_jobs SET notified = 1 WHERE id = ?')->execute([(int) $job['id']]);
    }

    return recordsImportJobFetch($pdo, (int) $job['id']) ?? $job;
}
