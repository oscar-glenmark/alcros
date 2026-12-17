<?php
/**
 * Citizen: upload again the requirement documents that staff marked "Needs re-upload".
 * Open with ?code=TRACKING_OR_APPOINTMENT_CODE. The link in the staff email also carries a signed token (t);
 * without it the citizen confirms the mobile number or email on file.
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/requirement_uploads.php';
require_once __DIR__ . '/includes/sms.php';
require_once __DIR__ . '/includes/scripts.php';

if (isMaintenanceMode()) {
    header('Location: index.php');
    exit;
}

$citizenMobileTab = '';
$citizenMobileTabbarCompact = true;

const REUPLOAD_VERIFY_MAX = 5;
const REUPLOAD_VERIFY_WINDOW = 900;

$code = strtoupper(trim((string) ($_POST['code'] ?? $_GET['code'] ?? '')));
$token = trim((string) ($_GET['t'] ?? ''));
$error = null;
$success = null;
$owner = null;
$items = [];
$verified = false;
$closed = false;

$pdo = getDB();
if ($code !== '') {
    try {
        ensureRequirementUploadsTable($pdo);
        $owner = requirementUploadResolveCode($pdo, $code);
    } catch (Throwable $e) {
        error_log('ALCROS reupload resolve: ' . $e->getMessage());
        $owner = null;
    }
    if ($owner === null) {
        $error = 'We could not find that code. Check your tracking code or appointment code and try again.';
    }
}

if ($owner !== null) {
    $sessionKey = $owner['owner_type'] . ':' . $owner['owner_id'];
    $ownerCode = (string) $owner['contact']['code'];
    $_SESSION['alcros_reupload_ok'] = is_array($_SESSION['alcros_reupload_ok'] ?? null) ? $_SESSION['alcros_reupload_ok'] : [];

    if ($token !== '' && hash_equals(requirementUploadReuploadToken($owner['owner_type'], $owner['owner_id'], $ownerCode), $token)) {
        $_SESSION['alcros_reupload_ok'][$sessionKey] = time();
    }
    $verifiedAt = (int) ($_SESSION['alcros_reupload_ok'][$sessionKey] ?? 0);
    $verified = $verifiedAt > 0 && $verifiedAt > time() - 7200;

    if (!$verified && ($_POST['action'] ?? '') === 'verify') {
        requirePublicPostCsrf();
        $limitKey = rateLimitKey('reupload_verify', $sessionKey);
        if (rateLimitIsBlocked($limitKey, REUPLOAD_VERIFY_MAX, REUPLOAD_VERIFY_WINDOW)) {
            $error = 'Too many tries. Please wait 15 minutes, or use the link in your email.';
        } else {
            $answer = trim((string) ($_POST['contact'] ?? ''));
            $phoneOnFile = normalizeSmsPhone((string) ($owner['contact']['phone'] ?? ''));
            $emailOnFile = strtolower(trim((string) ($owner['contact']['email'] ?? '')));
            $matches = $answer !== '' && (
                ($phoneOnFile !== '' && normalizeSmsPhone($answer) === $phoneOnFile)
                || ($emailOnFile !== '' && strtolower($answer) === $emailOnFile)
            );
            if ($matches) {
                $_SESSION['alcros_reupload_ok'][$sessionKey] = time();
                $verified = true;
            } else {
                rateLimitRecordFailedAttempt($limitKey, REUPLOAD_VERIFY_MAX, REUPLOAD_VERIFY_WINDOW);
                $error = 'That does not match the mobile number or email on this ' . ($owner['owner_type'] === REQUIREMENT_UPLOAD_OWNER_REQUEST ? 'request' : 'appointment') . '.';
            }
        }
    }

    $closed = !requirementUploadOwnerIsOpen($owner['owner_type'], $owner['contact']);

    if ($verified && !$closed && ($_POST['action'] ?? '') === 'upload') {
        requirePublicPostCsrf();
        $pending = requirementUploadPendingReupload($pdo, $owner['owner_type'], $owner['owner_id']);
        $saveItems = [];
        foreach ($pending as $row) {
            $saveItems[] = requirementUploadItem('u' . (int) $row['id'], (string) $row['label'], false);
        }
        $saved = requirementUploadSavePosted($saveItems);
        if ($saved['error'] !== null) {
            $error = $saved['error'];
        } elseif ($saved['paths'] === []) {
            $error = 'Please choose at least one file to upload.';
        } else {
            $done = [];
            $oldFiles = [];
            try {
                $pdo->beginTransaction();
                $select = $pdo->prepare(
                    "SELECT id, req_key, label, file_path FROM citizen_requirement_uploads
                     WHERE id = ? AND owner_type = ? AND owner_id = ? AND status = 'reupload' FOR UPDATE"
                );
                $update = $pdo->prepare(
                    "UPDATE citizen_requirement_uploads
                     SET file_path = ?, status = 'pending', staff_note = NULL, reviewed_by = NULL, reviewed_at = NULL,
                         notified_at = NULL, reuploaded_at = NOW()
                     WHERE id = ?"
                );
                $unused = [];
                foreach ($saved['paths'] as $key => $path) {
                    $rowId = (int) substr((string) $key, 1);
                    $select->execute([$rowId, $owner['owner_type'], $owner['owner_id']]);
                    $row = $select->fetch(PDO::FETCH_ASSOC);
                    if (!$row) {
                        $unused[] = $path;
                        continue;
                    }
                    $update->execute([$path, $rowId]);
                    $rowKey = (string) ($row['req_key'] ?? '');
                    if (array_key_exists($rowKey, requirementUploadIdKeys())) {
                        $column = $rowKey . '_path';
                        $ownerTable = requirementUploadOwnerTable($owner['owner_type']);
                        $pdo->prepare("UPDATE {$ownerTable} SET {$column} = ? WHERE id = ?")->execute([$path, $owner['owner_id']]);
                        if ($owner['owner_type'] === REQUIREMENT_UPLOAD_OWNER_REQUEST && !empty($row['file_path'])) {
                            $pdo->prepare("UPDATE appointments SET {$column} = ? WHERE tracking_code = ? AND {$column} = ?")
                                ->execute([$path, $ownerCode, (string) $row['file_path']]);
                        }
                    }
                    if (!empty($row['file_path'])) {
                        $oldFiles[] = (string) $row['file_path'];
                    }
                    $done[] = (string) $row['label'];
                }
                if ($done !== []) {
                    $ownerTable = $owner['owner_type'] === REQUIREMENT_UPLOAD_OWNER_REQUEST ? 'document_requests' : 'appointments';
                    $pdo->prepare("UPDATE {$ownerTable} SET updated_at = NOW() WHERE id = ?")->execute([$owner['owner_id']]);
                }
                $pdo->commit();
                deleteIdUploadFiles(...$unused);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                deleteIdUploadFiles(...$saved['new']);
                error_log('ALCROS reupload save: ' . $e->getMessage());
                $done = [];
                $oldFiles = [];
                $error = 'We could not save your files. Please try again.';
            }

            if ($done !== []) {
                deleteIdUploadFiles(...$oldFiles);
                logActivity(null, 'Requirement Re-uploaded', $ownerCode . ' - citizen uploaded: ' . implode(', ', $done));
                $_SESSION['alcros_reupload_flash'] = 'Thank you. We received ' . count($done) . ' document' . (count($done) === 1 ? '' : 's')
                    . '. Staff will check ' . (count($done) === 1 ? 'it' : 'them') . ' again.';
                header('Location: reupload.php?code=' . rawurlencode($ownerCode));
                exit;
            }
            if ($error === null) {
                $error = 'These documents were already updated. Please refresh the page.';
            }
        }
    }

    if ($verified) {
        $items = requirementUploadPendingReupload($pdo, $owner['owner_type'], $owner['owner_id']);
    }
}

if (!empty($_SESSION['alcros_reupload_flash'])) {
    $success = (string) $_SESSION['alcros_reupload_flash'];
    unset($_SESSION['alcros_reupload_flash']);
}

$cardItems = [];
foreach ($items as $row) {
    $note = trim((string) ($row['staff_note'] ?? ''));
    $cardItems[] = requirementUploadItem('u' . (int) $row['id'], (string) $row['label'], true, $note !== '' ? 'Reason: ' . $note : '');
}
$ownerLabel = $owner !== null && $owner['owner_type'] === REQUIREMENT_UPLOAD_OWNER_APPOINTMENT ? 'appointment' : 'request';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?= faviconLinkTag() ?>
    <?= alcrosCitizenHeadMeta() ?>
    <meta name="robots" content="noindex">
    <title>Re-upload Documents - ALCROS</title>
    <?= vendorScriptTag('tailwindcss.js') ?>
    <?= vendorScriptTag('lucide.min.js') ?>
    <?= interFontTags() ?>
    <?= publicStylesheet('citizen-site') ?>
    <?= publicStylesheet('citizen-request') ?>
    <?= publicStylesheet('id-upload') ?>
    <?= publicStylesheet('back-home') ?>
</head>
<body class="citizen-site citizen-portal citizen-mobile-tabbar-compact">

    <header class="citizen-site-header">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex items-center justify-between gap-4 py-3">
                <a href="index.php" class="flex items-center gap-3 min-w-0">
                    <?= alcrosFaviconImg(48, 'citizen-brand-logo shrink-0') ?>
                    <div class="site-brand-text">
                        <div class="site-brand-title">ALCROS</div>
                        <div class="site-brand-subtitle">Aloran Local Civil Registry Online System</div>
                    </div>
                </a>
                <nav class="hidden lg:flex items-center gap-1 xl:gap-2">
                    <a href="index.php" class="citizen-nav-link">Home</a>
                    <a href="services.php" class="citizen-nav-link">Services</a>
                    <button type="button" data-open-track class="citizen-nav-link cursor-pointer bg-transparent border-0 border-b-2 border-transparent">Track Request</button>
                    <a href="index.php#contact" class="citizen-nav-link">Contact Us</a>
                </nav>
            </div>
        </div>
    </header>

    <main class="citizen-site-main">
        <section class="citizen-page-hero citizen-page-hero--compact">
            <div class="max-w-2xl mx-auto">
                <h1>Re-upload Documents</h1>
                <p>Upload a clearer or correct copy of the documents our staff asked for.</p>
            </div>
        </section>

        <section class="max-w-2xl mx-auto px-4 pb-12">
            <div class="citizen-request-card p-4 sm:p-6 md:p-8">
                <?php if ($success !== null): ?>
                <p class="citizen-request-notice citizen-request-notice--success mb-5">
                    <i data-lucide="check-circle" class="w-4 h-4 shrink-0 mt-0.5"></i>
                    <span><?= htmlspecialchars($success) ?></span>
                </p>
                <?php endif; ?>

                <?php if ($owner === null): ?>
                <form method="GET" class="space-y-4">
                    <div>
                        <label for="reuploadCode" class="text-[11px] font-bold text-gray-700 mb-1 block">Tracking code or appointment code</label>
                        <input type="text" id="reuploadCode" name="code" value="<?= htmlspecialchars($code) ?>" required maxlength="40" autocomplete="off"
                               class="w-full border border-gray-200 rounded-xl px-4 py-3 text-sm uppercase" placeholder="ALR-... or APT-...">
                    </div>
                    <?php if ($error !== null): ?><p class="text-xs text-red-600"><?= htmlspecialchars($error) ?></p><?php endif; ?>
                    <button type="submit" class="citizen-btn-gold px-8 py-3 rounded-full text-sm">Continue</button>
                </form>

                <?php elseif (!$verified): ?>
                <p class="text-sm text-slate-600 mb-4">
                    Code <strong><?= htmlspecialchars((string) $owner['contact']['code']) ?></strong>.
                    To keep your documents private, enter the mobile number or email you used for this <?= $ownerLabel ?>.
                </p>
                <form method="POST" action="reupload.php?code=<?= htmlspecialchars(rawurlencode((string) $owner['contact']['code'])) ?>" class="space-y-4" data-no-confirm>
                    <?= publicCsrfField() ?>
                    <input type="hidden" name="action" value="verify">
                    <div>
                        <label for="reuploadContact" class="text-[11px] font-bold text-gray-700 mb-1 block">Mobile number or email</label>
                        <input type="text" id="reuploadContact" name="contact" required maxlength="150" autocomplete="off"
                               class="w-full border border-gray-200 rounded-xl px-4 py-3 text-sm" placeholder="09XXXXXXXXX or name@gmail.com">
                    </div>
                    <?php if ($error !== null): ?><p class="text-xs text-red-600"><?= htmlspecialchars($error) ?></p><?php endif; ?>
                    <button type="submit" class="citizen-btn-gold px-8 py-3 rounded-full text-sm">Continue</button>
                </form>

                <?php elseif ($closed): ?>
                <p class="text-sm text-slate-600">This <?= $ownerLabel ?> is already closed, so documents can no longer be uploaded online. Please contact the registry office.</p>

                <?php elseif ($cardItems === []): ?>
                <p class="text-sm text-slate-600">
                    There are no documents to re-upload for <strong><?= htmlspecialchars((string) $owner['contact']['code']) ?></strong>.
                    You can follow your <?= $ownerLabel ?> with Track Request.
                </p>
                <button type="button" data-open-track class="mt-4 citizen-btn-gold px-6 py-2.5 rounded-full text-sm">Track Request</button>

                <?php else: ?>
                <p class="text-sm text-slate-600 mb-4">
                    Code <strong><?= htmlspecialchars((string) $owner['contact']['code']) ?></strong>.
                    Staff asked for <?= count($cardItems) === 1 ? 'this document' : 'these documents' ?> again. Upload a clear photo or scan. Bring the originals when you visit.
                </p>
                <?php if ($error !== null): ?><p class="text-xs text-red-600 mb-3"><?= htmlspecialchars($error) ?></p><?php endif; ?>
                <form method="POST" enctype="multipart/form-data" action="reupload.php?code=<?= htmlspecialchars(rawurlencode((string) $owner['contact']['code'])) ?>" class="space-y-5" data-req-uploads-root data-confirm="Upload these documents?">
                    <?= publicCsrfField() ?>
                    <input type="hidden" name="action" value="upload">
                    <?= renderRequirementUploadCards($cardItems, 'reup') ?>
                    <div class="citizen-form-actions">
                        <a href="index.php" class="back-home back-home--step">
                            <i data-lucide="chevron-left" class="back-home__icon w-4 h-4"></i>
                            <span>Home</span>
                        </a>
                        <div class="citizen-form-actions__forward">
                            <button type="submit" class="citizen-btn-gold px-8 py-3 rounded-full text-sm inline-flex items-center gap-2 ml-auto" data-loading-text="Uploading…">Upload <i data-lucide="upload" class="w-4 h-4"></i></button>
                        </div>
                    </div>
                </form>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <?= actionCoreScripts() ?>
    <?= actionResultScript(null) ?>
    <?= scriptTag('public/citizen-site.js') ?>
    <?= scriptTag('public/forms.js') ?>
    <?php if ($cardItems !== []): ?>
    <?= scriptTag('public/requirement-uploads.js') ?>
    <?php endif; ?>
    <?php require __DIR__ . '/includes/citizen_mobile_tabbar.php'; ?>
    <?php
    // The Track panel opens itself for ?code=; on this page the code belongs to the re-upload form.
    $reuploadGet = $_GET;
    unset($_GET['code'], $_GET['track']);
    require __DIR__ . '/includes/track_floating.php';
    $_GET = $reuploadGet;
    ?>
    <?= scriptTag('public/track-floating.js') ?>
    <?= lucideInitScript() ?>
</body>
</html>
