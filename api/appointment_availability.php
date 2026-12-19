<?php
if (!defined('ALCROS_PUBLIC_READ_API')) {
    define('ALCROS_PUBLIC_READ_API', true);
}
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/api_helpers.php';

$date = trim($_GET['date'] ?? '');
$time = trim($_GET['time'] ?? '');
$bookingType = normalizeAppointmentBookingType(trim($_GET['type'] ?? 'standalone'));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    apiError('A valid date is required (YYYY-MM-DD).');
}

try {
    $pdo = getDB();

    // ?find_next=1: the first day from $date (never before today) that still has a free time.
    if (($_GET['find_next'] ?? '') === '1') {
        $day = max($date, date('Y-m-d'));
        for ($i = 0; $i < 60; $i++) {
            $candidate = buildAppointmentAvailability($pdo, $day, $bookingType);
            $hasFree = false;
            foreach (array_merge($candidate['morning_slots'], $candidate['afternoon_slots']) as $slot) {
                if (!empty($slot['available'])) {
                    $hasFree = true;
                    break;
                }
            }
            if (!empty($candidate['bookable']) && $hasFree) {
                apiJsonResponse($candidate);
            }
            $day = date('Y-m-d', strtotime($day . ' +1 day'));
        }
        $payload = buildAppointmentAvailability($pdo, max($date, date('Y-m-d')), $bookingType);
        $payload['none_found'] = true;
        apiJsonResponse($payload);
    }

    $payload = buildAppointmentAvailability($pdo, $date, $bookingType);

    if ($time !== '') {
        $normalized = normalizeAppointmentTime($time);
        $pastToday = $date === date('Y-m-d')
            && $normalized !== ''
            && substr($normalized, 0, 5) <= date('H:i');
        $payload['available'] = (bool) ($payload['bookable'] ?? false)
            && isValidAppointmentSlot($time, $bookingType)
            && !$pastToday
            && !isAppointmentSlotTaken($pdo, $date, $time, null, $bookingType);
    }

    apiJsonResponse($payload);
} catch (Throwable $e) {
    apiError('Unable to check appointment availability.', 500);
}
