<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/scripts.php';

$staff = getAuthenticatedStaff();
if ($staff) {
    try {
        logActivity($staff['staff_id'], 'Staff Logout', 'Logged out of staff portal');
    } catch (Throwable $e) {
        // ignore
    }
}
try {
    staffRememberMeRevokeCurrent(getDB());
} catch (Throwable $e) {
    staffRememberMeClearCookie();
}
if ($staff) {
    // Other open tabs keep their own tab token; invalidate them so they cannot sign this browser back in.
    try {
        staffRevokeAuthTokens(getDB(), (string) $staff['staff_id']);
    } catch (Throwable $e) {
        // ignore: logout still ends this session
    }
}
staffSessionLogout();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?= faviconLinkTag() ?>
    <title>Logging out...</title>
</head>
<body>
<?= scriptTag('core/logout.js') ?>
</body>
</html>
