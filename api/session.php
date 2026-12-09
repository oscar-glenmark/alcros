<?php
/**
 * Staff session timeout.
 *   GET  - seconds left before an idle sign-out (sent as an automatic request: not activity).
 *   POST - "Stay signed in": counts as activity and returns a renewed tab token.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/api_helpers.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    requireStaffLogin();

    $staff = getAuthenticatedStaff(true);
    $remaining = staffSecondsUntilTimeout();
    if ($staff !== null && isset($staff['token_exp'])) {
        $remaining = max(0, min(STAFF_IDLE_TIMEOUT, (int) ($staff['auth_at'] ?? 0) + STAFF_ABSOLUTE_TIMEOUT - time()));
    }

    apiJsonResponse([
        'remaining' => $remaining,
        'token'     => staffAuthToken(),
    ]);

    return;
}

$staff = getAuthenticatedStaff(true);
releaseSessionLock();
if ($staff === null) {
    jsonClientError(401, 'auth_expired', 'Session expired. Please sign in again.');
}

apiJsonResponse([
    'remaining' => staffSecondsUntilTimeout(),
]);
