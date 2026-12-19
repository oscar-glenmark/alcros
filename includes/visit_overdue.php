<?php
/**
 * Late requests and appointments: Overdue lists, "Visit today / tomorrow" tags, staff counts,
 * a new schedule when an overdue visit is accepted or confirmed, and the optional auto No-show.
 *
 * Only warnings and an explicit staff choice change anything, except auto No-show, which is
 * off unless an administrator turns it on in Settings.
 */

const VISIT_OVERDUE_REQUEST_DAYS_DEFAULT = 2;
const VISIT_AUTO_NO_SHOW_MAX_PER_RUN = 20;

/** Days a request can stay Pending before it counts as overdue (Settings, 1–30). */
function overdueRequestDays(): int
{
    $days = (int) getSetting('overdue_request_days', (string) VISIT_OVERDUE_REQUEST_DAYS_DEFAULT);

    return max(1, min(30, $days > 0 ? $days : VISIT_OVERDUE_REQUEST_DAYS_DEFAULT));
}

/** Days after the visit date before a Confirmed appointment is marked No-show (0 = off). */
function autoNoShowDays(): int
{
    return max(0, min(30, (int) getSetting('auto_no_show_days', '0')));
}

function visitOverdueNow(): string
{
    return date('Y-m-d H:i:s');
}

function visitOverdueTomorrow(): string
{
    return date('Y-m-d', strtotime(alcrosTodayDate() . ' +1 day'));
}

function visitOverdueRequestCutoff(): string
{
    return date('Y-m-d H:i:s', time() - overdueRequestDays() * 86400);
}

/** True when the visit date and time are already over. */
function visitScheduleHasPassed(?string $date, ?string $time): bool
{
    $date = trim((string) $date);
    $time = trim((string) $time);
    if ($date === '' || $time === '') {
        return false;
    }
    $ts = strtotime($date . ' ' . $time);

    return $ts !== false && $ts <= time();
}

function visitOverdueColumn(string $alias, string $column): string
{
    return $alias !== '' ? $alias . '.' . $column : $column;
}

/**
 * Pending requests that need attention now: the visit time has passed, or the request has
 * waited longer than the overdue days setting.
 *
 * @return array{0: string, 1: list<string>}
 */
function overdueRequestSql(string $alias = ''): array
{
    $status = visitOverdueColumn($alias, 'status');
    $date = visitOverdueColumn($alias, 'appointment_date');
    $time = visitOverdueColumn($alias, 'appointment_time');
    $submitted = visitOverdueColumn($alias, 'submitted_at');

    return [
        "({$status} = 'pending' AND (
            ({$date} IS NOT NULL AND {$time} IS NOT NULL AND TIMESTAMP({$date}, {$time}) <= ?)
            OR {$submitted} <= ?
        ))",
        [visitOverdueNow(), visitOverdueRequestCutoff()],
    ];
}

/**
 * Standalone appointments not handled on time: still awaiting confirmation after the visit
 * time, or still Confirmed after the visit day ended.
 *
 * @return array{0: string, 1: list<string>}
 */
function overdueAppointmentSql(string $alias = 'a'): array
{
    $status = visitOverdueColumn($alias, 'status');
    $date = visitOverdueColumn($alias, 'appointment_date');
    $time = visitOverdueColumn($alias, 'appointment_time');

    return [
        "(({$status} = 'scheduled' AND {$date} IS NOT NULL AND {$time} IS NOT NULL AND TIMESTAMP({$date}, {$time}) <= ?)
          OR ({$status} = 'confirmed' AND {$date} < ?))",
        [visitOverdueNow(), alcrosTodayDate()],
    ];
}

/**
 * Pending list order: passed visits first, then visits today / tomorrow, then requests waiting
 * too long, then the usual newest first.
 *
 * @return array{0: string, 1: list<string>}
 */
function overdueRequestOrderSql(): array
{
    $now = visitOverdueNow();
    $tomorrow = visitOverdueTomorrow();
    $hasVisit = "status = 'pending' AND appointment_date IS NOT NULL AND appointment_time IS NOT NULL";

    return [
        " ORDER BY CASE
            WHEN {$hasVisit} AND TIMESTAMP(appointment_date, appointment_time) <= ? THEN 0
            WHEN {$hasVisit} AND appointment_date <= ? THEN 1
            WHEN status = 'pending' AND submitted_at <= ? THEN 2
            ELSE 3
          END,
          CASE WHEN {$hasVisit} AND appointment_date <= ? THEN TIMESTAMP(appointment_date, appointment_time) END ASC,
          submitted_at DESC",
        [$now, $tomorrow, visitOverdueRequestCutoff(), $tomorrow],
    ];
}

function countOverdueRequests(PDO $pdo): int
{
    try {
        ensureSoftDeleteColumns($pdo);
        [$sql, $params] = overdueRequestSql();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM document_requests WHERE ' . documentRequestActiveSql() . ' AND ' . $sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function countOverdueAppointments(PDO $pdo): int
{
    try {
        ensureSoftDeleteColumns($pdo);
        [$sql, $params] = overdueAppointmentSql('a');
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM appointments a
             WHERE a.deleted_at IS NULL AND ' . appointmentStandaloneSql('a') . ' AND ' . $sql
        );
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Tag for a request row: overdue, or the visit is today / tomorrow. Pending requests only.
 *
 * @return array{key: string, label: string, tone: string}|null
 */
function requestVisitAlert(array $row): ?array
{
    if (!empty($row['deleted_at']) || normalizeRequestStatus((string) ($row['status'] ?? '')) !== 'pending') {
        return null;
    }

    $date = trim((string) ($row['appointment_date'] ?? ''));
    $time = trim((string) ($row['appointment_time'] ?? ''));
    if ($date !== '' && $time !== '') {
        if (visitScheduleHasPassed($date, $time)) {
            return ['key' => 'overdue', 'label' => 'Visit date passed', 'tone' => 'danger'];
        }
        if ($date === alcrosTodayDate()) {
            return ['key' => 'today', 'label' => 'Visit today', 'tone' => 'danger'];
        }
        if ($date === visitOverdueTomorrow()) {
            return ['key' => 'tomorrow', 'label' => 'Visit tomorrow', 'tone' => 'warn'];
        }
    }

    $submitted = strtotime((string) ($row['submitted_at'] ?? ''));
    if ($submitted !== false && $submitted <= time() - overdueRequestDays() * 86400) {
        $days = max(1, (int) floor((time() - $submitted) / 86400));

        return ['key' => 'overdue', 'label' => 'Waiting ' . $days . ' day' . ($days === 1 ? '' : 's'), 'tone' => 'danger'];
    }

    return null;
}

/**
 * Tag for an appointment row.
 *
 * @return array{key: string, label: string, tone: string}|null
 */
function appointmentVisitAlert(array $row): ?array
{
    if (!empty($row['deleted_at'])) {
        return null;
    }
    $status = (string) ($row['status'] ?? '');
    $date = trim((string) ($row['appointment_date'] ?? ''));
    $time = trim((string) ($row['appointment_time'] ?? ''));
    if ($date === '') {
        return null;
    }

    if ($status === 'scheduled') {
        if (visitScheduleHasPassed($date, $time)) {
            return ['key' => 'overdue', 'label' => 'Time passed · not confirmed', 'tone' => 'danger'];
        }
        if ($date === alcrosTodayDate()) {
            return ['key' => 'today', 'label' => 'Today · not confirmed', 'tone' => 'danger'];
        }
        if ($date === visitOverdueTomorrow()) {
            return ['key' => 'tomorrow', 'label' => 'Tomorrow · not confirmed', 'tone' => 'warn'];
        }

        return null;
    }

    if ($status === 'confirmed' && $date < alcrosTodayDate()) {
        return ['key' => 'overdue', 'label' => 'Not closed · mark completed or no-show', 'tone' => 'danger'];
    }

    return null;
}

function visitAlertTagHtml(?array $alert): string
{
    if ($alert === null) {
        return '';
    }

    return '<span class="visit-alert-tag visit-alert-tag--' . htmlspecialchars($alert['tone']) . '">'
        . htmlspecialchars($alert['label']) . '</span>';
}

/** Red strip above the list: "3 overdue · View". */
function visitOverdueBannerHtml(int $count, string $kind, string $href, bool $isActive): string
{
    if ($count <= 0 && !$isActive) {
        return '';
    }
    $noun = $kind === 'request' ? 'request' : 'appointment';
    $text = $count > 0
        ? $count . ' ' . $noun . ($count === 1 ? ' is' : 's are') . ' overdue'
        : 'No overdue ' . $noun . 's';
    $hint = $kind === 'request'
        ? 'Visit date passed, or pending longer than ' . overdueRequestDays() . ' day' . (overdueRequestDays() === 1 ? '' : 's') . '.'
        : 'Time passed without confirmation, or confirmed but not closed after the visit day.';

    return '<div class="visit-overdue-banner' . ($count > 0 ? '' : ' is-clear') . '" role="status">'
        . '<span class="visit-overdue-banner__icon" aria-hidden="true">!</span>'
        . '<div class="visit-overdue-banner__text"><strong>' . htmlspecialchars($text) . '</strong>'
        . '<span>' . htmlspecialchars($hint) . '</span></div>'
        . ($isActive
            ? '<span class="visit-overdue-banner__btn is-active">Showing overdue</span>'
            : '<a class="visit-overdue-banner__btn" href="' . htmlspecialchars($href) . '">View overdue</a>')
        . '</div>';
}

/**
 * Bell items for staff: one per kind while anything is overdue. A new count or a new day gives
 * a new id, so the alert shows as unread again.
 *
 * @return list<array<string, mixed>>
 */
function fetchOverdueNotifications(PDO $pdo): array
{
    $items = [];
    $today = alcrosTodayDate();
    $now = visitOverdueNow();

    $requests = countOverdueRequests($pdo);
    if ($requests > 0) {
        $items[] = [
            'id'         => 'overdue-requests-' . $today . '-' . $requests,
            'type'       => 'overdue',
            'title'      => $requests . ' overdue request' . ($requests === 1 ? '' : 's'),
            'message'    => 'Pending past the visit date or for more than ' . overdueRequestDays() . ' day' . (overdueRequestDays() === 1 ? '' : 's') . '.',
            'detail'     => 'Manage Requests',
            'created_at' => $now,
            'href'       => 'manage_request.php?' . http_build_query(['status' => 'overdue']),
        ];
    }

    $appointments = countOverdueAppointments($pdo);
    if ($appointments > 0) {
        $items[] = [
            'id'         => 'overdue-appointments-' . $today . '-' . $appointments,
            'type'       => 'overdue',
            'title'      => $appointments . ' overdue appointment' . ($appointments === 1 ? '' : 's'),
            'message'    => 'Not confirmed in time, or confirmed but not closed after the visit day.',
            'detail'     => 'Manage Appointments',
            'created_at' => $now,
            'href'       => 'appointment.php?' . http_build_query(['status' => 'overdue']),
        ];
    }

    return $items;
}

/* ---------- New schedule for an overdue visit ---------- */

/**
 * Staff choice sent with Accept / Confirm when the visit is overdue.
 *
 * @return array{mode: string, date?: string, time?: string}|null
 */
function visitRescheduleChoiceFromPost(): ?array
{
    $mode = trim((string) ($_POST['visit_reschedule'] ?? ''));
    if ($mode === 'skip') {
        return ['mode' => 'skip'];
    }
    if ($mode !== 'new') {
        return null;
    }

    return [
        'mode' => 'new',
        'date' => trim((string) ($_POST['visit_new_date'] ?? '')),
        'time' => trim((string) ($_POST['visit_new_time'] ?? '')),
    ];
}

/** Message for the citizen notice sent with this status change: null, 'new' or 'skip'. */
function visitRescheduleNotice(?string $set = null, bool $clear = false): ?string
{
    static $mode = null;
    if ($clear) {
        $mode = null;
    } elseif ($set !== null) {
        $mode = $set;
    }

    return $mode;
}

/** @param array{0: ?string, 1: string, 2: string}|null $entry */
function visitReschedulePendingLog(?array $entry = null, bool $take = false): ?array
{
    static $pending = null;
    if ($take) {
        $out = $pending;
        $pending = null;

        return $out;
    }
    $pending = $entry;

    return $pending;
}

/** After Accept / Confirm is saved: write the reschedule to the activity log. */
function visitRescheduleCommitLog(): void
{
    $entry = visitReschedulePendingLog(null, true);
    if ($entry !== null) {
        logActivity($entry[0], $entry[1], $entry[2]);
    }
}

/** Status change failed: put the old schedule back and forget the log entry. */
function visitRescheduleRollback(?callable $undo): void
{
    visitReschedulePendingLog(null, true);
    visitRescheduleNotice(null, true);
    if ($undo !== null) {
        $undo();
    }
}

/** @return list<string> reminder "sent" columns that exist on the table */
function visitRescheduleReminderColumns(PDO $pdo, string $table): array
{
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }
    $wanted = ['reminder_5h_sent_at', 'reminder_3h_sent_at', 'reminder_1h_sent_at', 'sms_reminder_3h_sent_at', 'sms_reminder_1h_sent_at'];
    $have = [];
    try {
        foreach ($pdo->query('SHOW COLUMNS FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC) as $col) {
            if (in_array((string) $col['Field'], $wanted, true)) {
                $have[] = (string) $col['Field'];
            }
        }
    } catch (Throwable $e) {
        $have = [];
    }

    return $cache[$table] = $have;
}

/**
 * Move an overdue visit to a new free date and time. Returns an error message, or null when
 * saved. $undo receives a callback that puts the old schedule back if the status change fails.
 */
function visitRescheduleApply(PDO $pdo, string $kind, int $id, string $date, string $time, ?callable &$undo = null): ?string
{
    $undo = null;
    $bookingType = $kind === 'request' ? 'certificate' : 'standalone';
    $table = $kind === 'request' ? 'document_requests' : 'appointments';

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return 'Please choose a new date.';
    }
    $normalized = normalizeAppointmentTime($time);
    if ($normalized === '') {
        return 'Please choose a new time.';
    }

    if (!acquireAppointmentDayLock($pdo, $date, 10, $bookingType)) {
        return 'This day is busy right now. Please try again.';
    }
    if (!acquireAppointmentSlotLock($pdo, $date, $normalized, 10, $bookingType)) {
        releaseAppointmentDayLock($pdo, $date, $bookingType);

        return 'This time is busy right now. Please try again.';
    }

    try {
        $error = validateAppointmentBooking($pdo, $date, $normalized, null, false, $bookingType);
        if ($error !== null) {
            return $error;
        }

        $columns = visitRescheduleReminderColumns($pdo, $table);
        $select = 'SELECT id, appointment_date, appointment_time'
            . ($kind === 'request' ? ', tracking_code' : '')
            . ($columns ? ', ' . implode(', ', $columns) : '')
            . " FROM {$table} WHERE id = ? AND deleted_at IS NULL LIMIT 1";
        $stmt = $pdo->prepare($select);
        $stmt->execute([$id]);
        $old = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$old) {
            return 'This record could not be found.';
        }

        // The old reminders were for the old time; clear them so the new time gets reminders.
        $set = 'appointment_date = ?, appointment_time = ?';
        foreach ($columns as $col) {
            $set .= ", {$col} = NULL";
        }
        $pdo->prepare("UPDATE {$table} SET {$set} WHERE id = ?")->execute([$date, $normalized, $id]);

        $undo = static function () use ($pdo, $table, $columns, $old, $id): void {
            $set = 'appointment_date = ?, appointment_time = ?';
            $params = [$old['appointment_date'], $old['appointment_time']];
            foreach ($columns as $col) {
                $set .= ", {$col} = ?";
                $params[] = $old[$col];
            }
            $params[] = $id;
            try {
                $pdo->prepare("UPDATE {$table} SET {$set} WHERE id = ?")->execute($params);
            } catch (Throwable $e) {
                error_log('ALCROS reschedule undo failed: ' . $e->getMessage());
            }
        };

        // Must be a real staff id (or null): activity_logs.staff_id references staff.
        $actor = function_exists('staffId') && staffId() !== '' ? staffId() : null;
        $code = (string) ($old['tracking_code'] ?? '');
        if ($code === '' && $kind !== 'request') {
            $codeStmt = $pdo->prepare('SELECT appointment_code FROM appointments WHERE id = ? LIMIT 1');
            $codeStmt->execute([$id]);
            $code = (string) $codeStmt->fetchColumn();
        }
        // Logged only after the status change is saved (see visitRescheduleCommitLog).
        visitReschedulePendingLog([
            $actor,
            $kind === 'request' ? 'Request Rescheduled' : 'Appointment Rescheduled',
            'Moved ' . $code . ' from ' . formatAppointmentDisplay($old['appointment_date'], $old['appointment_time'])
                . ' to ' . formatAppointmentDisplay($date, $normalized),
        ]);

        return null;
    } catch (Throwable $e) {
        error_log('ALCROS reschedule failed: ' . $e->getMessage());

        return 'Could not save the new schedule. Please try again.';
    } finally {
        releaseAppointmentSlotLock($pdo, $date, $normalized, $bookingType);
        releaseAppointmentDayLock($pdo, $date, $bookingType);
    }
}

/**
 * Accept / Confirm on an overdue visit: staff must pick a new schedule or choose "any working
 * day". Returns an error message, or null when the status change may go ahead.
 */
function visitReschedulePrepare(PDO $pdo, string $kind, int $id, ?callable &$undo = null): ?string
{
    $undo = null;
    visitRescheduleNotice(null, true);
    visitReschedulePendingLog(null, true);

    $table = $kind === 'request' ? 'document_requests' : 'appointments';
    $stmt = $pdo->prepare("SELECT appointment_date, appointment_time FROM {$table} WHERE id = ? AND deleted_at IS NULL LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || !visitScheduleHasPassed($row['appointment_date'] ?? null, $row['appointment_time'] ?? null)) {
        return null;
    }

    $choice = visitRescheduleChoiceFromPost();
    if ($choice === null) {
        return 'The visit date has already passed. Please choose a new schedule first.';
    }
    if ($choice['mode'] === 'skip') {
        visitRescheduleNotice('skip');

        return null;
    }

    $error = visitRescheduleApply($pdo, $kind, $id, $choice['date'] ?? '', $choice['time'] ?? '', $undo);
    if ($error === null) {
        visitRescheduleNotice('new');
    }

    return $error;
}

/* ---------- Auto No-show (off unless turned on in Settings) ---------- */

/** Confirmed standalone appointments still open N days after the visit date become No-show. */
function runAutoNoShow(PDO $pdo): int
{
    $days = autoNoShowDays();
    if ($days <= 0) {
        return 0;
    }

    try {
        ensureSoftDeleteColumns($pdo);
        ensureAppointmentUpdatedColumn($pdo);
        $cutoff = date('Y-m-d', strtotime(alcrosTodayDate() . ' -' . $days . ' days'));
        $stmt = $pdo->prepare(
            "SELECT a.id, a.appointment_code FROM appointments a
             WHERE a.status = 'confirmed' AND a.deleted_at IS NULL
               AND a.appointment_date <= ? AND " . appointmentStandaloneSql('a') . '
             ORDER BY a.appointment_date ASC LIMIT ' . VISIT_AUTO_NO_SHOW_MAX_PER_RUN
        );
        $stmt->execute([$cutoff]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('ALCROS auto no-show: ' . $e->getMessage());

        return 0;
    }

    $done = 0;
    foreach ($rows as $row) {
        $id = (int) $row['id'];
        try {
            $update = $pdo->prepare("UPDATE appointments SET status = 'no_show', updated_at = NOW() WHERE id = ? AND status = 'confirmed'");
            $update->execute([$id]);
            if ($update->rowCount() === 0) {
                continue;
            }
            $done++;
            logActivity(null, 'Appointment Updated', 'Auto no-show: ' . $row['appointment_code'] . ' (not closed ' . $days . ' day' . ($days === 1 ? '' : 's') . ' after the visit)');
        } catch (Throwable $e) {
            error_log('ALCROS auto no-show update: ' . $e->getMessage());
            continue;
        }

        try {
            notifyAppointmentStatusChange($pdo, $id, 'no_show');
        } catch (Throwable $e) {
            // Saved; a failed email does not undo it.
        }
        try {
            require_once __DIR__ . '/sms.php';
            notifyAppointmentStatusSms($pdo, $id, 'no_show');
        } catch (Throwable $e) {
            // Saved; a failed SMS does not undo it.
        }
    }

    return $done;
}
