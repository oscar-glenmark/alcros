<?php
/**
 * Requirement document uploads (beyond the valid ID) for certificate requests and special service appointments.
 *
 * Checklists follow PSA citizen's charters, the RA 9048 / RA 10172 / RA 9255 implementing rules,
 * AO 1 s. 1993 (delayed registration), and PSA supplemental report guidelines.
 * Files are stored with the same rules as valid IDs (uploads/ids, 5 MB, JPG/PNG/WEBP/PDF).
 */

const REQUIREMENT_UPLOAD_OWNER_REQUEST = 'request';
const REQUIREMENT_UPLOAD_OWNER_APPOINTMENT = 'appointment';

function ensureRequirementUploadsTable(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS citizen_requirement_uploads (
            id INT AUTO_INCREMENT PRIMARY KEY,
            owner_type VARCHAR(20) NOT NULL,
            owner_id INT NOT NULL,
            req_key VARCHAR(60) NOT NULL,
            label VARCHAR(255) NOT NULL,
            is_required TINYINT(1) NOT NULL DEFAULT 0,
            file_path VARCHAR(255) DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            staff_note VARCHAR(255) DEFAULT NULL,
            reviewed_by VARCHAR(50) DEFAULT NULL,
            reviewed_at DATETIME DEFAULT NULL,
            notified_at DATETIME DEFAULT NULL,
            reuploaded_at DATETIME DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_req_uploads_owner (owner_type, owner_id)
        ) ENGINE=InnoDB"
    );

    try {
        $columns = $pdo->query('SHOW COLUMNS FROM citizen_requirement_uploads')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if (!in_array('notified_at', $columns, true)) {
            $pdo->exec('ALTER TABLE citizen_requirement_uploads ADD COLUMN notified_at DATETIME DEFAULT NULL AFTER reviewed_at');
        }
        if (!in_array('reuploaded_at', $columns, true)) {
            $pdo->exec('ALTER TABLE citizen_requirement_uploads ADD COLUMN reuploaded_at DATETIME DEFAULT NULL AFTER notified_at');
        }
    } catch (Throwable $e) {
        error_log('ALCROS requirement uploads columns: ' . $e->getMessage());
    }
}

/** @return array{key: string, label: string, hint: string, required: bool} */
/** Examples of accepted valid IDs, shown under every valid ID upload. */
const REQUIREMENT_UPLOAD_ID_EXAMPLES = 'e.g. National ID (PhilSys), Driver\'s License, Passport, UMID, PRC ID, Postal ID, Voter\'s ID, or Senior Citizen ID.';

function requirementUploadItem(string $key, string $label, bool $required, string $hint = ''): array
{
    return ['key' => $key, 'label' => $label, 'hint' => $hint, 'required' => $required];
}

/** @return list<array{key: string, label: string, hint: string, required: bool}> */
function requirementUploadCertificateChecklist(string $documentType, string $relationship): array
{
    $req = static fn (string $k, string $l, string $h = ''): array => requirementUploadItem($k, $l, true, $h);
    $opt = static fn (string $k, string $l, string $h = ''): array => requirementUploadItem($k, $l, false, $h);

    $authLetterOwner = $req('authorization_letter', 'Authorization letter or SPA', 'Signed by the document owner. States the document, number of copies, and purpose.');
    $ownerId = $req('owner_valid_id', 'Valid ID of the document owner', 'Name and signature must match the authorization letter. ' . REQUIREMENT_UPLOAD_ID_EXAMPLES);

    $map = [
        'birth' => [
            'parent' => [
                $req('proof_relationship', 'Proof of parent-child relationship', 'A document that names you as the parent, for example the child\'s baptismal certificate or school record.'),
            ],
            'legal_spouse' => [
                $req('marriage_certificate', 'Marriage certificate', 'Proof that you are the legal spouse.'),
            ],
            'son_daughter' => [
                $req('own_birth_certificate', 'Your birth certificate', 'Shows the document owner as your parent.'),
            ],
            'other_relative' => [
                $req('proof_authority', 'Proof of legal authority', 'For example an SPA, court order, or guardianship papers. LCRO staff will verify.'),
            ],
            'non_family_representative' => [$authLetterOwner, $ownerId],
        ],
        'death' => [
            'legal_spouse' => [
                $req('marriage_certificate', 'Marriage certificate', 'Proof that you are the legal spouse of the deceased.'),
            ],
            'parent' => [
                $req('deceased_birth_certificate', 'Birth certificate of the deceased', 'Shows you as the parent.'),
            ],
            'son_daughter' => [
                $req('own_birth_certificate', 'Your birth certificate', 'Shows the deceased as your parent.'),
            ],
            'sibling' => [
                $req('proof_kinship', 'Affidavit of Kinship or proof of relationship', 'LCRO staff will verify if you qualify as nearest surviving kin.'),
            ],
            'other_relative' => [
                $req('proof_kinship', 'Affidavit of Kinship or proof of relationship', 'LCRO staff will verify if you qualify as nearest surviving kin.'),
            ],
            'non_family_representative' => [
                $req('authorization_letter', 'Authorization letter or SPA', 'From the spouse, child, or parent of the deceased.'),
                $req('authorizer_valid_id', 'Valid ID of the person who authorized you', 'Name and signature must match the authorization letter. ' . REQUIREMENT_UPLOAD_ID_EXAMPLES),
            ],
        ],
        'marriage' => [
            'parent' => [
                $req('child_birth_certificate', 'Birth certificate of your child (husband or wife)', 'Shows you as the parent.'),
            ],
            'son_daughter' => [
                $req('own_birth_certificate', 'Your birth certificate', 'Shows the couple as your parents.'),
            ],
            'other_relative' => [
                $req('authorization_letter', 'Authorization letter or SPA', 'Signed by the husband or wife.'),
                $req('owner_valid_id', 'Valid ID of the husband or wife', 'Name and signature must match the authorization letter. ' . REQUIREMENT_UPLOAD_ID_EXAMPLES),
            ],
            'non_family_representative' => [
                $req('authorization_letter', 'Authorization letter or SPA', 'Signed by the husband or wife.'),
                $req('owner_valid_id', 'Valid ID of the husband or wife', 'Name and signature must match the authorization letter. ' . REQUIREMENT_UPLOAD_ID_EXAMPLES),
            ],
        ],
    ];

    return $map[trim($documentType)][trim($relationship)] ?? [];
}

function requirementUploadDraftContext(array $draft): string
{
    return trim((string) ($draft['document_type'] ?? '')) . '|' . trim((string) ($draft['requester_relationship'] ?? ''));
}

/**
 * Saved uploads in the request wizard draft, only when they belong to the current certificate type and relationship.
 *
 * @return array<string, string>
 */
function requirementUploadDraftPaths(array $draft): array
{
    if (($draft['req_uploads_ctx'] ?? '') !== requirementUploadDraftContext($draft)) {
        return [];
    }

    return array_filter((array) ($draft['req_uploads'] ?? []), static fn ($p): bool => is_string($p) && $p !== '');
}

/** Services where the citizen may book on behalf of someone else. */
function requirementUploadServiceAllowsRepresentative(string $serviceSlug): bool
{
    return in_array(trim($serviceSlug), ['cenomar', 'cenodeath', 'request-psa-documents'], true);
}

/** @return list<array{key: string, label: string, hint: string, required: bool}> */
function requirementUploadServiceChecklist(string $serviceSlug, string $psaTypeKey = '', bool $forSomeoneElse = false): array
{
    $req = static fn (string $k, string $l, string $h = ''): array => requirementUploadItem($k, $l, true, $h);
    $opt = static fn (string $k, string $l, string $h = ''): array => requirementUploadItem($k, $l, false, $h);

    $supportingHint = 'For example a baptismal certificate, earliest school record, medical record, or barangay certification. Must show the name, date and place of birth, and parents.';
    $correctHint = 'Shows the correct entry. For example a baptismal certificate, school record, voter\'s record, or SSS/GSIS record.';
    $ra10172Hint = 'Optional. Needed for change of first name, or correction of sex or day/month of birth (RA 10172).';

    switch (trim($serviceSlug)) {
        case 'delayed-registration-birth':
            return [
                $req('psa_negative_cert', 'PSA negative certification', 'Shows that PSA has no birth record for the registrant.'),
                $req('supporting_doc_1', 'Supporting document 1', $supportingHint),
                $req('supporting_doc_2', 'Supporting document 2', 'A different document from the first. ' . $supportingHint),
                $opt('affidavit_two_persons', 'Affidavit of two disinterested persons', 'Optional now. Two adults who know the facts of the birth. LCRO staff can assist.'),
                $opt('marriage_certificate', 'Marriage certificate of the registrant', 'Only if the registrant is married.'),
            ];
        case 'report-correction':
            return [
                $req('record_to_correct', 'Copy of the record to be corrected', 'PSA or LCRO copy of the birth, marriage, or death record.'),
                $req('supporting_doc_1', 'Supporting document 1', $correctHint),
                $req('supporting_doc_2', 'Supporting document 2', 'A different document from the first. ' . $correctHint),
                $opt('nbi_clearance', 'NBI clearance', $ra10172Hint),
                $opt('police_clearance', 'Police clearance', $ra10172Hint),
                $opt('medical_record', 'Medical record or earliest school record', 'Optional. Needed for correction of sex or day/month of birth (RA 10172).'),
            ];
        case 'supplemental-report':
            return [
                $req('affidavit_supplemental', 'Affidavit for supplemental report', 'States the omitted entries (up to 2) and why they were left out.'),
                $req('record_copy', 'Copy of the record with the omitted entry', 'PSA or LCRO copy.'),
                $opt('supporting_doc', 'Supporting document for the omitted entry', 'Optional. Any record that shows the correct information.'),
            ];
        case 'legitimation':
            return [
                $req('affidavit_legitimation', 'Affidavit of Legitimation', 'Signed by both parents.'),
                $req('child_birth_certificate', 'Child\'s birth certificate'),
                $req('parents_marriage_certificate', 'Parents\' marriage certificate'),
                $opt('parents_cenomar', 'CENOMAR of both parents', 'Optional. LCRO may ask for this.'),
            ];
        case 'acknowledgement':
            return [
                $req('child_birth_certificate', 'Child\'s birth certificate'),
                $req('admission_paternity', 'Affidavit of Admission of Paternity or Private Handwritten Instrument'),
                $req('father_valid_id', 'Father\'s valid ID', REQUIREMENT_UPLOAD_ID_EXAMPLES),
                $opt('ausf', 'AUSF (Affidavit to Use the Surname of the Father)', 'If the child will use the father\'s surname. A child aged 7 to 17 signs it.'),
                $opt('mother_valid_id', 'Mother\'s valid ID', REQUIREMENT_UPLOAD_ID_EXAMPLES),
            ];
        case 'cenomar':
            return $forSomeoneElse ? [
                $req('authorization_letter', 'Authorization letter or SPA', 'Signed by the document owner.'),
                $req('owner_valid_id', 'Valid ID of the document owner', 'Name and signature must match the authorization letter. ' . REQUIREMENT_UPLOAD_ID_EXAMPLES),
            ] : [];
        case 'cenodeath':
            return $forSomeoneElse ? [
                $req('authorization_letter', 'Authorization letter or SPA', 'Signed by the person who authorized you.'),
                $req('authorizer_valid_id', 'Valid ID of the person who authorized you', 'Name and signature must match the authorization letter. ' . REQUIREMENT_UPLOAD_ID_EXAMPLES),
            ] : [];
        case 'request-psa-documents':
            if (!$forSomeoneElse) {
                return [];
            }
            if ($psaTypeKey === 'psa-death') {
                return [
                    $req('proof_relationship', 'Proof of relationship or authorization', 'Your marriage or birth certificate showing your relationship to the deceased, or an authorization letter from the spouse, child, or parent.'),
                    $opt('authorizer_valid_id', 'Valid ID of the person who authorized you', 'Only if you were authorized by the spouse, child, or parent. ' . REQUIREMENT_UPLOAD_ID_EXAMPLES),
                ];
            }
            if ($psaTypeKey === 'psa-birth' || $psaTypeKey === 'psa-marriage') {
                return [
                    $req('authorization_letter', 'Authorization letter or SPA', 'Signed by the document owner. States the document, number of copies, and purpose.'),
                    $req('owner_valid_id', 'Valid ID of the document owner', 'Name and signature must match the authorization letter. ' . REQUIREMENT_UPLOAD_ID_EXAMPLES),
                ];
            }

            return [];
        default:
            return [];
    }
}

/**
 * Every checklist the booking form may show, keyed "slug|psaType|rep" for the client-side switcher.
 *
 * @return array<string, list<array{key: string, label: string, hint: string, required: bool}>>
 */
function requirementUploadServiceGroups(): array
{
    $groups = [];
    foreach (getAppointmentServices() as $svc) {
        $slug = (string) ($svc['slug'] ?? '');
        if ($slug === '') {
            continue;
        }
        if ($slug === 'request-psa-documents') {
            foreach (array_keys(getPsaDocumentAppointmentTypes()) as $psaKey) {
                $items = requirementUploadServiceChecklist($slug, $psaKey, true);
                if ($items !== []) {
                    $groups[$slug . '|' . $psaKey . '|1'] = $items;
                }
            }
            continue;
        }
        foreach ([0, 1] as $rep) {
            if ($rep === 1 && !requirementUploadServiceAllowsRepresentative($slug)) {
                continue;
            }
            $items = requirementUploadServiceChecklist($slug, '', $rep === 1);
            if ($items !== []) {
                $groups[$slug . '||' . $rep] = $items;
            }
        }
    }

    return $groups;
}

function requirementUploadFieldName(string $key): string
{
    return 'req_' . preg_replace('/[^a-z0-9_]/', '', strtolower($key));
}

/**
 * Save posted requirement files. Keeps earlier saved paths when no new file is chosen.
 *
 * @param list<array{key: string, label: string, hint: string, required: bool}> $items
 * @param array<string, string> $existing key => saved relative path
 * @return array{paths: array<string, string>, new: list<string>, error: ?string}
 */
function requirementUploadSavePosted(array $items, array $existing = []): array
{
    $paths = [];
    $new = [];
    foreach ($items as $item) {
        $key = $item['key'];
        $file = $_FILES[requirementUploadFieldName($key)] ?? [];
        $hasFile = is_array($file) && !empty($file['name']) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if ($hasFile) {
            $saved = saveIdUpload($file, 'req');
            if ($saved === null) {
                deleteIdUploadFiles(...$new);

                return [
                    'paths' => [],
                    'new'   => [],
                    'error' => 'Invalid file for "' . $item['label'] . '". Use JPG, PNG, WEBP, or PDF up to 5 MB.',
                ];
            }
            $paths[$key] = $saved;
            $new[] = $saved;
            continue;
        }
        if (!empty($existing[$key])) {
            $paths[$key] = (string) $existing[$key];
            continue;
        }
        if ($item['required']) {
            deleteIdUploadFiles(...$new);

            return [
                'paths' => [],
                'new'   => [],
                'error' => 'Please upload the required document: ' . $item['label'] . '.',
            ];
        }
    }

    return ['paths' => $paths, 'new' => $new, 'error' => null];
}

/** @param list<array{key: string, label: string, hint: string, required: bool}> $items */
function requirementUploadMissingRequired(array $items, array $paths): ?string
{
    foreach ($items as $item) {
        if ($item['required'] && empty($paths[$item['key']])) {
            return $item['label'];
        }
    }

    return null;
}

/**
 * Snapshot the checklist with the uploaded files. Call ensureRequirementUploadsTable() before any transaction.
 *
 * @param list<array{key: string, label: string, hint: string, required: bool}> $items
 * @param array<string, string> $paths
 */
function requirementUploadInsertRows(PDO $pdo, string $ownerType, int $ownerId, array $items, array $paths): void
{
    if ($items === [] || $ownerId <= 0) {
        return;
    }
    $stmt = $pdo->prepare(
        'INSERT INTO citizen_requirement_uploads (owner_type, owner_id, req_key, label, is_required, file_path, status)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($items as $item) {
        $path = $paths[$item['key']] ?? null;
        $stmt->execute([
            $ownerType,
            $ownerId,
            $item['key'],
            substr($item['label'], 0, 255),
            $item['required'] ? 1 : 0,
            $path,
            $path ? 'pending' : 'missing',
        ]);
    }
}

/** Valid ID sides reviewed in the same checklist (rows point at the owner's id_front_path / id_back_path). */
function requirementUploadIdKeys(): array
{
    return ['id_front' => 'Valid ID (front)', 'id_back' => 'Valid ID (back)'];
}

/** Row key of the "selfie holding the valid ID" photo (no owner column, the row holds the file). */
const REQUIREMENT_UPLOAD_SELFIE_KEY = 'id_selfie';
const REQUIREMENT_UPLOAD_SELFIE_LABEL = 'Selfie holding the valid ID';

/** Valid ID rows shown in the IDs section for staff review: front, back, and the selfie. */
function requirementUploadIsIdKey(string $key): bool
{
    return array_key_exists($key, requirementUploadIdKeys()) || $key === REQUIREMENT_UPLOAD_SELFIE_KEY;
}

/** Save the selfie photo (JPG, PNG or WEBP only, 5 MB). Returns the stored path or null. */
function requirementUploadSaveSelfie(array $file): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
        return null;
    }
    $mime = @mime_content_type((string) $file['tmp_name']);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        return null;
    }

    return saveIdUpload($file, 'selfie');
}

/** Selfie saved in the request wizard draft, only when it belongs to the current certificate type and relationship. */
function requirementUploadDraftSelfiePath(array $draft): string
{
    if (($draft['id_selfie_ctx'] ?? '') !== requirementUploadDraftContext($draft)) {
        return '';
    }
    $path = $draft['id_selfie_path'] ?? '';

    return is_string($path) ? $path : '';
}

/**
 * Section heading with its description behind an info icon (tap, hover or keyboard focus).
 * $titleHtml is already escaped; $tip is plain text.
 */
function renderRequirementInfoHeading(string $titleHtml, string $tip, string $tipId, string $class = 'text-[11px] font-bold mb-2 block', string $tag = 'label'): string
{
    $tipIdAttr = htmlspecialchars($tipId, ENT_QUOTES);

    return '<div class="citizen-field-info"><' . $tag . ' class="' . htmlspecialchars($class, ENT_QUOTES) . '">' . $titleHtml
        . ' <button type="button" class="citizen-req-upload__info align-middle" data-req-info aria-expanded="false" aria-controls="' . $tipIdAttr
        . '" aria-label="More information"><i data-lucide="info" class="w-3.5 h-3.5"></i></button></' . $tag . '>'
        . '<p class="citizen-req-upload__tip" id="' . $tipIdAttr . '" role="tooltip">' . htmlspecialchars($tip) . '</p></div>';
}

/** Selfie review row, added right after the ID rows so it lists under them. */
function requirementUploadInsertSelfieRow(PDO $pdo, string $ownerType, int $ownerId, string $path): void
{
    if ($ownerId <= 0 || $path === '') {
        return;
    }
    $pdo->prepare(
        "INSERT INTO citizen_requirement_uploads (owner_type, owner_id, req_key, label, is_required, file_path, status)
         VALUES (?, ?, ?, ?, 1, ?, 'pending')"
    )->execute([$ownerType, $ownerId, REQUIREMENT_UPLOAD_SELFIE_KEY, REQUIREMENT_UPLOAD_SELFIE_LABEL, $path]);
}

function requirementUploadOwnerTable(string $ownerType): string
{
    return $ownerType === REQUIREMENT_UPLOAD_OWNER_REQUEST ? 'document_requests' : 'appointments';
}

/** Add the valid ID rows for an owner that does not have them yet (new submissions, and older records when first opened). */
function requirementUploadEnsureIdRows(PDO $pdo, string $ownerType, int $ownerId): void
{
    if ($ownerId <= 0) {
        return;
    }
    $table = requirementUploadOwnerTable($ownerType);
    $stmt = $pdo->prepare("SELECT id_front_path, id_back_path FROM {$table} WHERE id = ? LIMIT 1");
    $stmt->execute([$ownerId]);
    $owner = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$owner) {
        return;
    }
    $stmt = $pdo->prepare('SELECT req_key FROM citizen_requirement_uploads WHERE owner_type = ? AND owner_id = ? AND req_key IN (\'id_front\', \'id_back\')');
    $stmt->execute([$ownerType, $ownerId]);
    $have = array_flip(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
    $insert = $pdo->prepare(
        "INSERT INTO citizen_requirement_uploads (owner_type, owner_id, req_key, label, is_required, file_path, status)
         VALUES (?, ?, ?, ?, 1, ?, 'pending')"
    );
    foreach (requirementUploadIdKeys() as $key => $label) {
        $path = trim((string) ($owner[$key . '_path'] ?? ''));
        if ($path === '' || isset($have[$key])) {
            continue;
        }
        $insert->execute([$ownerType, $ownerId, $key, $label, $path]);
    }
}

/** @return list<array<string, mixed>> */
function requirementUploadFetchRows(PDO $pdo, string $ownerType, int $ownerId): array
{
    ensureRequirementUploadsTable($pdo);
    requirementUploadEnsureIdRows($pdo, $ownerType, $ownerId);
    $stmt = $pdo->prepare(
        "SELECT * FROM citizen_requirement_uploads WHERE owner_type = ? AND owner_id = ?
         ORDER BY (req_key IN ('id_front', 'id_back', 'id_selfie')) DESC, id ASC"
    );
    $stmt->execute([$ownerType, $ownerId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Reasons staff can pick when asking for a document again (the staff checklist uses the same list). */
function requirementUploadReuploadReasons(): array
{
    return ['Blurry or unreadable', 'Wrong document', 'Incomplete or cut off', 'Expired', 'Name does not match'];
}

/** Staff note to the citizen: one line, no links, at most 150 characters. */
function requirementUploadCleanStaffNote(string $text): string
{
    $text = preg_replace('~\b(?:https?://|www\.)\S*~iu', '', strip_tags($text)) ?? '';
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

    return trim(mb_substr($text, 0, 150));
}

/** The list reason at the start of a saved note ("Reason - note"), for short messages like SMS. */
function requirementUploadReasonOnly(string $savedNote): string
{
    $savedNote = trim($savedNote);
    foreach (requirementUploadReuploadReasons() as $reason) {
        if ($savedNote === $reason || str_starts_with($savedNote, $reason . ' - ')) {
            return $reason;
        }
    }

    return $savedNote;
}

/** @return array<string, int> */
function requirementUploadSummarize(array $rows): array
{
    $summary = [
        'total' => 0, 'required' => 0, 'accepted' => 0, 'required_open' => 0,
        'reupload' => 0, 'reupload_unnotified' => 0, 'reuploaded' => 0,
    ];
    foreach ($rows as $row) {
        $status = (string) ($row['status'] ?? 'pending');
        $required = !empty($row['is_required']);
        $summary['total']++;
        if ($required) {
            $summary['required']++;
            if ($status !== 'accepted') {
                $summary['required_open']++;
            }
        }
        if ($status === 'accepted') {
            $summary['accepted']++;
        }
        if ($status === 'reupload') {
            $summary['reupload']++;
            if (empty($row['notified_at'])) {
                $summary['reupload_unnotified']++;
            }
        }
        if ($status === 'pending' && !empty($row['reuploaded_at'])) {
            $summary['reuploaded']++;
        }
    }

    return $summary;
}

/** @return array{items: list<array<string, mixed>>, summary: array<string, int>} */
function requirementUploadViewPayload(array $rows): array
{
    $items = [];
    foreach ($rows as $row) {
        $status = (string) ($row['status'] ?? 'pending');
        $key = (string) ($row['req_key'] ?? '');
        $items[] = [
            'id'          => (int) $row['id'],
            'key'         => $key,
            'is_id'       => requirementUploadIsIdKey($key),
            'label'       => (string) $row['label'],
            'required'    => !empty($row['is_required']),
            'url'         => protectedUploadUrl(!empty($row['file_path']) ? (string) $row['file_path'] : null),
            'status'      => $status,
            'note'        => (string) ($row['staff_note'] ?? ''),
            'reviewed_at' => !empty($row['reviewed_at']) ? formatReportDateTime((string) $row['reviewed_at']) : '',
            'notified_at' => $status === 'reupload' && !empty($row['notified_at']) ? formatReportDateTime((string) $row['notified_at']) : '',
            'reuploaded'  => $status === 'pending' && !empty($row['reuploaded_at']),
        ];
    }

    return ['items' => $items, 'summary' => requirementUploadSummarize($rows)];
}

/**
 * Summaries for many owners at once (list badges). Missing table or no rows => owner not in the map.
 *
 * @param list<int> $ownerIds
 * @return array<int, array<string, int>>
 */
function requirementUploadSummariesFor(PDO $pdo, string $ownerType, array $ownerIds): array
{
    $ownerIds = array_values(array_unique(array_filter(array_map('intval', $ownerIds), static fn (int $id): bool => $id > 0)));
    if ($ownerIds === []) {
        return [];
    }
    try {
        $placeholders = implode(',', array_fill(0, count($ownerIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT owner_id, status, is_required, notified_at, reuploaded_at
             FROM citizen_requirement_uploads WHERE owner_type = ? AND owner_id IN ($placeholders)"
        );
        $stmt->execute(array_merge([$ownerType], $ownerIds));
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $grouped[(int) $row['owner_id']][] = $row;
        }
    } catch (Throwable $e) {
        return [];
    }

    $out = [];
    foreach ($grouped as $id => $rows) {
        $out[$id] = requirementUploadSummarize($rows);
    }

    return $out;
}

/**
 * Appointment list: standalone bookings own their uploads; request visits use the request's uploads.
 *
 * @param list<array<string, mixed>> $appointments
 * @return array<int, array<string, int>> appointment id => summary
 */
function requirementUploadSummariesForAppointments(PDO $pdo, array $appointments): array
{
    $apptIds = [];
    $codes = [];
    foreach ($appointments as $ap) {
        $code = trim((string) ($ap['tracking_code'] ?? ''));
        if ($code !== '') {
            $codes[(int) $ap['id']] = $code;
        } else {
            $apptIds[] = (int) $ap['id'];
        }
    }

    $out = requirementUploadSummariesFor($pdo, REQUIREMENT_UPLOAD_OWNER_APPOINTMENT, $apptIds);
    if ($codes !== []) {
        try {
            $unique = array_values(array_unique($codes));
            $placeholders = implode(',', array_fill(0, count($unique), '?'));
            $stmt = $pdo->prepare("SELECT id, tracking_code FROM document_requests WHERE tracking_code IN ($placeholders)");
            $stmt->execute($unique);
            $requestIdByCode = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $requestIdByCode[(string) $row['tracking_code']] = (int) $row['id'];
            }
            $requestSummaries = requirementUploadSummariesFor($pdo, REQUIREMENT_UPLOAD_OWNER_REQUEST, array_values($requestIdByCode));
            foreach ($codes as $apptId => $code) {
                $rid = $requestIdByCode[$code] ?? 0;
                if ($rid > 0 && isset($requestSummaries[$rid])) {
                    $out[$apptId] = $requestSummaries[$rid];
                }
            }
        } catch (Throwable $e) {
            // badges are optional
        }
    }

    return $out;
}

/** @return array{label: string, tone: string}|null */
function requirementUploadBadgeInfo(?array $summary): ?array
{
    if (!$summary || empty($summary['total'])) {
        return null;
    }
    if (!empty($summary['reupload'])) {
        return ['label' => 'Re-upload requested', 'tone' => 'reupload'];
    }
    if (!empty($summary['reuploaded'])) {
        return ['label' => 'Re-uploaded - review', 'tone' => 'reuploaded'];
    }
    if (empty($summary['required_open']) && (!empty($summary['required']) || $summary['accepted'] === $summary['total'])) {
        return ['label' => 'Docs accepted', 'tone' => 'accepted'];
    }
    if (!empty($summary['required'])) {
        $done = (int) $summary['required'] - (int) $summary['required_open'];

        return ['label' => 'Docs ' . $done . '/' . (int) $summary['required'], 'tone' => 'pending'];
    }

    return ['label' => 'Docs to review', 'tone' => 'pending'];
}

/** List badge under the certificate / service name. Always renders a holder so the staff page can update it. */
function requirementUploadBadgeHtml(?array $summary, string $context, int $id): string
{
    $info = requirementUploadBadgeInfo($summary);
    $attr = ' data-req-badge-for="' . htmlspecialchars($context . ':' . $id, ENT_QUOTES) . '"';
    if ($info === null) {
        return '<span class="admin-req-badge hidden"' . $attr . '></span>';
    }

    return '<span class="admin-req-badge is-' . $info['tone'] . '"' . $attr . '>' . htmlspecialchars($info['label']) . '</span>';
}

/** Code shown to the citizen for an owner (tracking code or appointment code). */
function requirementUploadOwnerContact(PDO $pdo, string $ownerType, int $ownerId): ?array
{
    if ($ownerType === REQUIREMENT_UPLOAD_OWNER_REQUEST) {
        if (function_exists('ensureDocumentRequestRequesterColumns')) {
            ensureDocumentRequestRequesterColumns($pdo);
        }
        $stmt = $pdo->prepare(
            'SELECT id, tracking_code AS code, status, first_name, middle_name, last_name,
                    requester_first_name, requester_middle_name, requester_last_name,
                    email, phone, notify_email, notify_sms, deleted_at
             FROM document_requests WHERE id = ? LIMIT 1'
        );
    } else {
        $stmt = $pdo->prepare(
            'SELECT id, appointment_code AS code, status, first_name, middle_name, last_name,
                    email, phone, notify_email, notify_sms, deleted_at
             FROM appointments WHERE id = ? LIMIT 1'
        );
    }
    $stmt->execute([$ownerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

/**
 * Owner holding the uploads for a staff screen: an appointment linked to a certificate request
 * (same tracking code) uses the request's uploads.
 *
 * @return array{0: string, 1: int}|null
 */
function requirementUploadResolveOwnerForContext(PDO $pdo, string $context, int $id): ?array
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

/**
 * Documents are reviewed only before the decision: while a request is Pending or an appointment
 * is awaiting confirmation. After Accept / Confirm (or a close) they are view only.
 */
function requirementUploadReviewLocked(string $ownerType, string $status): bool
{
    if ($ownerType === REQUIREMENT_UPLOAD_OWNER_REQUEST) {
        return normalizeRequestStatus($status) !== 'pending';
    }

    return !in_array($status, ['scheduled', 'pending'], true);
}

function requirementUploadLockMessage(string $ownerType): string
{
    return $ownerType === REQUIREMENT_UPLOAD_OWNER_REQUEST
        ? 'Documents are locked because this request was already accepted or closed.'
        : 'Documents are locked because this appointment was already confirmed or closed.';
}

/** Uploaded documents not accepted yet (Not reviewed or Needs re-upload). Documents never uploaded do not count. */
function requirementUploadOpenCount(PDO $pdo, string $ownerType, int $ownerId): int
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM citizen_requirement_uploads
         WHERE owner_type = ? AND owner_id = ? AND file_path IS NOT NULL AND file_path <> '' AND status <> 'accepted'"
    );
    $stmt->execute([$ownerType, $ownerId]);

    return (int) $stmt->fetchColumn();
}

/**
 * Accept Request / Confirm appointment: every uploaded document must be accepted first.
 * Returns the message to show, or null when the action may go ahead. Call outside a transaction.
 */
function requirementUploadAcceptBlockMessage(PDO $pdo, string $context, int $id): ?string
{
    try {
        $owner = requirementUploadResolveOwnerForContext($pdo, $context, $id);
        if ($owner === null) {
            return null;
        }
        [$ownerType, $ownerId] = $owner;
        ensureRequirementUploadsTable($pdo);
        requirementUploadEnsureIdRows($pdo, $ownerType, $ownerId);
        $open = requirementUploadOpenCount($pdo, $ownerType, $ownerId);
    } catch (Throwable $e) {
        error_log('ALCROS requirement accept check: ' . $e->getMessage());

        return null;
    }
    if ($open === 0) {
        return null;
    }
    $what = $context === 'request' ? 'accepting this request' : 'confirming this appointment';

    return 'Please accept all documents before ' . $what . '. '
        . $open . ' document' . ($open === 1 ? ' is' : 's are') . ' still not accepted.';
}

/** Re-upload is allowed only while the request / appointment is still open. */
function requirementUploadOwnerIsOpen(string $ownerType, array $contact): bool
{
    if (!empty($contact['deleted_at'])) {
        return false;
    }
    $status = (string) ($contact['status'] ?? '');
    if ($ownerType === REQUIREMENT_UPLOAD_OWNER_REQUEST) {
        return !in_array(normalizeRequestStatus($status), ['rejected', 'completed'], true);
    }

    return !in_array($status, ['cancelled', 'completed', 'no_show'], true);
}

function requirementUploadReuploadToken(string $ownerType, int $ownerId, string $code): string
{
    return substr(hash_hmac('sha256', 'reupload|' . $ownerType . '|' . $ownerId . '|' . strtoupper($code), authSecretKey()), 0, 32);
}

function requirementUploadReuploadUrl(string $code, ?string $token = null): string
{
    $query = ['code' => strtoupper($code)];
    if ($token !== null && $token !== '') {
        $query['t'] = $token;
    }

    return appBaseUrl() . '/reupload.php?' . http_build_query($query);
}

/**
 * Resolve a tracking code (ALR-...) or appointment code (APT-...) to the owner of the uploads.
 *
 * @return array{owner_type: string, owner_id: int, contact: array<string, mixed>}|null
 */
function requirementUploadResolveCode(PDO $pdo, string $code): ?array
{
    $code = strtoupper(trim($code));
    if ($code === '' || !preg_match('/^[A-Z0-9-]{4,40}$/', $code)) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT id FROM document_requests WHERE tracking_code = ? AND deleted_at IS NULL LIMIT 1');
    $stmt->execute([$code]);
    $requestId = $stmt->fetchColumn();
    if ($requestId === false) {
        $stmt = $pdo->prepare('SELECT id, tracking_code FROM appointments WHERE appointment_code = ? AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([$code]);
        $appt = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$appt) {
            return null;
        }
        if (trim((string) ($appt['tracking_code'] ?? '')) !== '') {
            $stmt = $pdo->prepare('SELECT id FROM document_requests WHERE tracking_code = ? AND deleted_at IS NULL LIMIT 1');
            $stmt->execute([(string) $appt['tracking_code']]);
            $requestId = $stmt->fetchColumn();
        }
        if ($requestId === false || $requestId === null) {
            $contact = requirementUploadOwnerContact($pdo, REQUIREMENT_UPLOAD_OWNER_APPOINTMENT, (int) $appt['id']);

            return $contact ? ['owner_type' => REQUIREMENT_UPLOAD_OWNER_APPOINTMENT, 'owner_id' => (int) $appt['id'], 'contact' => $contact] : null;
        }
    }
    $contact = requirementUploadOwnerContact($pdo, REQUIREMENT_UPLOAD_OWNER_REQUEST, (int) $requestId);

    return $contact ? ['owner_type' => REQUIREMENT_UPLOAD_OWNER_REQUEST, 'owner_id' => (int) $requestId, 'contact' => $contact] : null;
}

/** Items the citizen must upload again, for Track Request. */
function requirementUploadPendingReupload(PDO $pdo, string $ownerType, int $ownerId): array
{
    try {
        $stmt = $pdo->prepare(
            "SELECT id, req_key, label, staff_note FROM citizen_requirement_uploads
             WHERE owner_type = ? AND owner_id = ? AND status = 'reupload'
             ORDER BY (req_key IN ('id_front', 'id_back', 'id_selfie')) DESC, id ASC"
        );
        $stmt->execute([$ownerType, $ownerId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Email (and SMS when opted in) the citizen the list of documents to upload again, with the re-upload link.
 *
 * @return array{ok: bool, count: int, email: bool, sms: bool, message: string}
 */
function requirementUploadNotifyReupload(PDO $pdo, string $ownerType, int $ownerId): array
{
    $items = requirementUploadPendingReupload($pdo, $ownerType, $ownerId);
    $contact = requirementUploadOwnerContact($pdo, $ownerType, $ownerId);
    if ($items === [] || !$contact) {
        return ['ok' => false, 'count' => 0, 'email' => false, 'sms' => false, 'message' => 'No documents are marked for re-upload.'];
    }
    if (!requirementUploadOwnerIsOpen($ownerType, $contact)) {
        return ['ok' => false, 'count' => 0, 'email' => false, 'sms' => false, 'message' => 'This record is closed, so the citizen cannot re-upload.'];
    }

    $code = (string) $contact['code'];
    $url = requirementUploadReuploadUrl($code, requirementUploadReuploadToken($ownerType, $ownerId, $code));
    $isRequest = $ownerType === REQUIREMENT_UPLOAD_OWNER_REQUEST;

    $details = [];
    foreach ($items as $i => $item) {
        $note = trim((string) ($item['staff_note'] ?? ''));
        $details[($i + 1) . '. ' . $item['label']] = $note !== '' ? 'Reason: ' . $note : 'Please upload a clear copy.';
    }

    $emailSent = false;
    if (citizenWantsEmailNotify($contact)) {
        $mail = [
            'heading'      => 'Please re-upload documents',
            'name'         => citizenNotifyPersonName($contact),
            'intro'        => 'Our staff checked your uploaded documents. The ' . (count($items) === 1 ? 'document below needs' : 'documents below need')
                . ' to be uploaded again before we can continue with your ' . ($isRequest ? 'request' : 'appointment') . '.',
            'code_label'   => $isRequest ? 'Tracking code' : 'Appointment code',
            'code'         => $code,
            'details'      => $details,
            'note'         => 'Use the button below to upload a clear photo or scan. You can also open Track Request on the ALCROS website and enter your code.',
            'button_label' => 'Re-upload documents',
            'button_url'   => $url,
            'accent'       => '#d97706',
        ];
        $emailSent = sendCitizenNotice((string) $contact['email'], 'ALCROS - Please re-upload documents (' . $code . ')', $mail, 'requirement_reupload');
    }

    $smsSent = false;
    require_once __DIR__ . '/sms.php';
    if (isSmsConfigured() && citizenWantsSmsNotify($contact)) {
        $labels = array_map(static fn (array $item): string => (string) $item['label'], $items);
        $message = smsComposeCitizenMessage([
            smsCitizenGreeting($contact),
            'Please re-upload: ' . implode(', ', $labels) . '.',
            count($items) === 1 && trim((string) ($items[0]['staff_note'] ?? '')) !== '' ? 'Reason: ' . requirementUploadReasonOnly((string) $items[0]['staff_note']) . '.' : '',
        ], 'Open Track Request, code ' . $code . '.');
        $smsSent = sendCitizenSms((string) $contact['phone'], $message, 'requirement_reupload', $code);
    }

    if ($emailSent || $smsSent) {
        $pdo->prepare(
            "UPDATE citizen_requirement_uploads SET notified_at = NOW()
             WHERE owner_type = ? AND owner_id = ? AND status = 'reupload'"
        )->execute([$ownerType, $ownerId]);
    }

    $channels = array_filter([$emailSent ? 'email' : '', $smsSent ? 'SMS' : '']);
    $message = $channels !== []
        ? 'Re-upload request sent by ' . implode(' and ', $channels) . '.'
        : 'Could not send the email or SMS. Please call the citizen at ' . ((string) ($contact['phone'] ?? '') ?: 'the number on file') . '.';

    return ['ok' => $emailSent || $smsSent, 'count' => count($items), 'email' => $emailSent, 'sms' => $smsSent, 'message' => $message];
}

/** Remove the files and rows of one owner (used when a request or appointment is purged). */
function requirementUploadDeleteForOwner(PDO $pdo, string $ownerType, int $ownerId): void
{
    try {
        // No CREATE TABLE here: callers may be inside a transaction (DDL would commit it).
        $stmt = $pdo->prepare('SELECT file_path FROM citizen_requirement_uploads WHERE owner_type = ? AND owner_id = ?');
        $stmt->execute([$ownerType, $ownerId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $path) {
            deleteIdUploadFiles(is_string($path) ? $path : null);
        }
        $pdo->prepare('DELETE FROM citizen_requirement_uploads WHERE owner_type = ? AND owner_id = ?')
            ->execute([$ownerType, $ownerId]);
    } catch (Throwable $e) {
        if ($e instanceof PDOException && (string) $e->getCode() === '42S02') {
            return; // table not created yet: nothing to remove
        }
        error_log('ALCROS requirement uploads cleanup: ' . $e->getMessage());
    }
}

/** Remove every requirement file and row of one owner type (used by Clear Data). */
function requirementUploadDeleteAllForType(PDO $pdo, string $ownerType): void
{
    try {
        // No CREATE TABLE here: callers may be inside a transaction (DDL would commit it).
        $stmt = $pdo->prepare('SELECT file_path FROM citizen_requirement_uploads WHERE owner_type = ?');
        $stmt->execute([$ownerType]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $path) {
            deleteIdUploadFiles(is_string($path) ? $path : null);
        }
        $pdo->prepare('DELETE FROM citizen_requirement_uploads WHERE owner_type = ?')->execute([$ownerType]);
    } catch (Throwable $e) {
        if ($e instanceof PDOException && (string) $e->getCode() === '42S02') {
            return; // table not created yet: nothing to remove
        }
        error_log('ALCROS requirement uploads clear: ' . $e->getMessage());
    }
}

/**
 * Upload cards in the same style as the valid ID cards.
 *
 * @param list<array{key: string, label: string, hint: string, required: bool}> $items
 * @param array<string, string> $existing key => saved path (request wizard draft)
 */
function renderRequirementUploadCards(array $items, string $idPrefix, array $existing = [], bool $disabled = false): string
{
    if ($items === []) {
        return '';
    }
    $html = '<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">';
    foreach ($items as $item) {
        $key = $item['key'];
        $inputId = 'reqUp_' . preg_replace('/[^A-Za-z0-9_]/', '_', $idPrefix) . '_' . $key;
        $hasExisting = !empty($existing[$key]);
        $requiredAttr = ($item['required'] && !$hasExisting) ? ' required' : '';
        $disabledAttr = $disabled ? ' disabled' : '';
        $label = $item['label'];
        $badge = $item['required']
            ? '<span class="citizen-req-upload__tag citizen-req-upload__tag--required">Required</span>'
            : '<span class="citizen-req-upload__tag">Optional</span>';

        $html .= '<div class="citizen-req-upload" data-req-upload-input-id="' . htmlspecialchars($inputId, ENT_QUOTES) . '">';
        $info = '';
        if ($item['hint'] !== '') {
            // Hint behind an info icon (tap or hover); keeps the card short.
            $tipId = $inputId . '_tip';
            $info = ' <button type="button" class="citizen-req-upload__info" data-req-info aria-expanded="false" aria-controls="' . htmlspecialchars($tipId, ENT_QUOTES)
                . '" aria-label="' . htmlspecialchars('More information: ' . $label, ENT_QUOTES) . '"><i data-lucide="info" class="w-3.5 h-3.5"></i></button>';
            $info .= '</p><p class="citizen-req-upload__tip" id="' . htmlspecialchars($tipId, ENT_QUOTES) . '" role="tooltip">' . htmlspecialchars($item['hint']);
        }
        $html .= '<p class="citizen-req-upload__title">' . htmlspecialchars($label) . ' ' . $badge . $info . '</p>';
        $html .= '<label class="citizen-id-upload" data-id-upload>';
        $html .= '<input type="file" name="' . htmlspecialchars(requirementUploadFieldName($key), ENT_QUOTES) . '" accept="image/*,.pdf" class="hidden" id="'
            . htmlspecialchars($inputId, ENT_QUOTES) . '" data-upload-label="' . htmlspecialchars($label, ENT_QUOTES) . '"' . $requiredAttr . $disabledAttr . '>';
        $html .= '<div class="citizen-id-upload__empty" data-id-upload-empty>'
            . '<i data-lucide="upload" class="w-6 h-6 text-gray-300 mx-auto mb-2"></i>'
            . '<p class="text-xs font-bold text-gray-600">' . ($hasExisting ? 'Previously uploaded' : 'Tap to upload or take a photo') . '</p>'
            . '<p class="text-[10px] text-gray-400 mt-1">JPG, PNG, WEBP, or PDF up to 5 MB</p>'
            . '</div>';
        $html .= '<div class="citizen-id-upload__preview hidden" data-id-upload-preview>'
            . '<img class="citizen-id-upload__image hidden" data-id-upload-image alt="">'
            . '<div class="citizen-id-upload__pdf hidden" data-id-upload-pdf>'
            . '<i data-lucide="file-text" class="w-8 h-8 mx-auto mb-2 opacity-60"></i><span>PDF uploaded</span></div>'
            . '<p class="citizen-id-upload__caption" data-id-upload-caption></p>'
            . '</div>';
        $html .= '</label></div>';
    }
    $html .= '</div>';

    return $html;
}

/**
 * Track Request: documents the citizen must upload again (null when none or the record is closed).
 *
 * @return array{count: int, labels: list<string>, url: string}|null
 */
function requirementUploadTrackInfo(PDO $pdo, string $code): ?array
{
    try {
        $owner = requirementUploadResolveCode($pdo, $code);
        if ($owner === null || !requirementUploadOwnerIsOpen($owner['owner_type'], $owner['contact'])) {
            return null;
        }
        $items = requirementUploadPendingReupload($pdo, $owner['owner_type'], $owner['owner_id']);
    } catch (Throwable $e) {
        return null;
    }
    if ($items === []) {
        return null;
    }

    return [
        'count'  => count($items),
        'labels' => array_map(static fn (array $row): string => (string) $row['label'], $items),
        'url'    => 'reupload.php?code=' . rawurlencode(strtoupper(trim($code))),
    ];
}
