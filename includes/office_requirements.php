<?php
/**
 * Configurable special-service requirements (system_settings.office_requirements_json).
 */

require_once __DIR__ . '/office_fees.php';

function officeRequirementsEnsureBuiltinLoaded(): void
{
    if (!function_exists('appointmentServiceRequirementsBuiltinSpec')) {
        require_once __DIR__ . '/appointment_service_requirements.php';
    }
}

function officeRequirementsSettingKey(): string
{
    return 'office_requirements_json';
}

/** Service slugs that support a requirements list (excludes fast-track certificates-only row). */
function officeRequirementsEditableKeys(): array
{
    $keys = [];
    foreach (officeFeesCatalog() as $key => $meta) {
        if ($key === 'document_certificate') {
            continue;
        }
        $keys[] = $key;
    }

    return $keys;
}

function officeRequirementsEditable(string $key): bool
{
    return in_array($key, officeRequirementsEditableKeys(), true);
}

/** @return array<string, array{subtitle?: string, lead?: string, items?: list<array{text: string, sub?: list<string>}>, notes?: list<string>}> */
function getOfficeRequirementsConfigRaw(): array
{
    $json = getSetting(officeRequirementsSettingKey(), '');
    if ($json === '') {
        return [];
    }

    $decoded = json_decode($json, true);
    if (!is_array($decoded)) {
        return [];
    }

    $decoded = officeRequirementsUpgradeSupplementalReport($decoded);

    $out = [];
    foreach ($decoded as $key => $entry) {
        if (!is_string($key) || !is_array($entry)) {
            continue;
        }
        $out[$key] = $entry;
    }

    return $out;
}

/**
 * One-time: drop a saved Supplemental Report entry that still equals the old built-in text (the R.A. 10172 list),
 * so the official omitted-entry requirements show. Admin-edited wording is kept.
 *
 * @param array<string, mixed> $decoded
 * @return array<string, mixed>
 */
function officeRequirementsUpgradeSupplementalReport(array $decoded): array
{
    $markerKey = 'office_requirements_supplemental_v2';
    if (getSetting($markerKey, '') === '1') {
        return $decoded;
    }

    officeRequirementsEnsureBuiltinLoaded();
    $entry = $decoded['supplemental-report'] ?? null;
    if (is_array($entry) && function_exists('supplementalReportPreviousBuiltin')) {
        $old = supplementalReportPreviousBuiltin();
        $items = isset($entry['items']) && is_array($entry['items']) ? normalizeRequirementsItems($entry['items']) : [];
        $itemTexts = [];
        $hasSub = false;
        foreach ($items as $item) {
            $itemTexts[] = trim((string) ($item['text'] ?? ''));
            if (!empty($item['sub'])) {
                $hasSub = true;
            }
        }
        $notes = isset($entry['notes']) && is_array($entry['notes'])
            ? array_values(array_filter(array_map(static fn ($n): string => trim((string) $n), $entry['notes']), static fn (string $n): bool => $n !== ''))
            : [];
        $isOldDefault = trim((string) ($entry['subtitle'] ?? '')) === $old['subtitle']
            && trim((string) ($entry['lead'] ?? '')) === $old['lead']
            && !$hasSub
            && $itemTexts === $old['items']
            && $notes === $old['notes'];
        if ($isOldDefault) {
            unset($decoded['supplemental-report']);
            $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE);
            if ($encoded !== false) {
                setSetting(officeRequirementsSettingKey(), $encoded);
            }
        }
    }
    setSetting($markerKey, '1');

    return $decoded;
}

/**
 * @param list<array{text: string, sub?: list<string>}> $items
 */
function serializeRequirementsItemsToText(array $items): string
{
    $lines = [];
    foreach ($items as $item) {
        $text = trim((string) ($item['text'] ?? ''));
        if ($text === '') {
            continue;
        }
        $lines[] = $text;
        foreach ($item['sub'] ?? [] as $sub) {
            $sub = trim((string) $sub);
            if ($sub !== '') {
                $lines[] = '  - ' . $sub;
            }
        }
    }

    return implode("\n", $lines);
}

/**
 * @return list<array{text: string, sub?: list<string>}>
 */
function parseRequirementsItemsFromText(string $text): array
{
    $items = [];
    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        $line = rtrim((string) $line, "\r\n");
        if (trim($line) === '') {
            continue;
        }
        if (preg_match('/^\s{2,}[-•*]\s+(.*)$/', $line, $matches)) {
            if ($items === []) {
                continue;
            }
            $idx = count($items) - 1;
            $sub = trim((string) ($matches[1] ?? ''));
            if ($sub === '') {
                continue;
            }
            if (!isset($items[$idx]['sub'])) {
                $items[$idx]['sub'] = [];
            }
            $items[$idx]['sub'][] = $sub;
            continue;
        }

        $main = trim($line);
        if ($main !== '') {
            $items[] = ['text' => $main];
        }
    }

    return normalizeRequirementsItems($items);
}

/**
 * @param list<array{text: string, sub?: list<string>}> $items
 * @return list<array{text: string, sub?: list<string>}>
 */
function normalizeRequirementsItems(array $items): array
{
    $out = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $text = trim((string) ($item['text'] ?? ''));
        if ($text === '') {
            continue;
        }
        if (function_exists('mb_strlen') && mb_strlen($text) > 500) {
            $text = mb_substr($text, 0, 500);
        } elseif (strlen($text) > 500) {
            $text = substr($text, 0, 500);
        }
        $row = ['text' => $text];
        $subs = [];
        foreach ($item['sub'] ?? [] as $sub) {
            $sub = trim((string) $sub);
            if ($sub === '') {
                continue;
            }
            if (function_exists('mb_strlen') && mb_strlen($sub) > 500) {
                $sub = mb_substr($sub, 0, 500);
            } elseif (strlen($sub) > 500) {
                $sub = substr($sub, 0, 500);
            }
            $subs[] = $sub;
            if (count($subs) >= 20) {
                break;
            }
        }
        if ($subs !== []) {
            $row['sub'] = $subs;
        }
        $out[] = $row;
        if (count($out) >= 40) {
            break;
        }
    }

    return $out;
}

/** Checklist text as it would be saved (same parse rules as Save), for comparing with the default. */
function requirementsCanonicalItemsText(string $text): string
{
    return serializeRequirementsItemsToText(parseRequirementsItemsFromText($text));
}

/** Note lines as saved: trimmed, blank lines dropped, 500 characters each, at most 12. @return list<string> */
function requirementsCleanNoteLines(string $text): array
{
    $notes = [];
    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        $line = trim((string) $line);
        if ($line === '') {
            continue;
        }
        if (function_exists('mb_strlen') && mb_strlen($line) > 500) {
            $line = mb_substr($line, 0, 500);
        } elseif (strlen($line) > 500) {
            $line = substr($line, 0, 500);
        }
        $notes[] = $line;
        if (count($notes) >= 12) {
            break;
        }
    }

    return $notes;
}

/** Built-in (default) form values of one service. @return array{subtitle: string, lead: string, items: string, notes: string} */
function officeRequirementsDefaultFormEntry(string $key): array
{
    officeRequirementsEnsureBuiltinLoaded();
    $builtin = appointmentServiceRequirementsBuiltinSpec($key);

    return [
        'subtitle' => (string) ($builtin['subtitle'] ?? ''),
        'lead'     => (string) ($builtin['lead'] ?? ''),
        'items'    => serializeRequirementsItemsToText($builtin['items'] ?? []),
        'notes'    => implode("\n", appointmentServiceRequirementsNonFeeNotes($builtin)),
    ];
}

/** Form values normalized the way Save stores them. @return array{subtitle: string, lead: string, items: string, notes: string} */
function officeRequirementsCanonicalFormEntry(array $form): array
{
    $lead = trim((string) ($form['lead'] ?? ''));
    if (function_exists('mb_strlen') && mb_strlen($lead) > 2000) {
        $lead = mb_substr($lead, 0, 2000);
    } elseif (strlen($lead) > 2000) {
        $lead = substr($lead, 0, 2000);
    }

    return [
        'subtitle' => trim((string) ($form['subtitle'] ?? '')),
        'lead'     => $lead,
        'items'    => requirementsCanonicalItemsText((string) ($form['items'] ?? '')),
        'notes'    => implode("\n", requirementsCleanNoteLines((string) ($form['notes'] ?? ''))),
    ];
}

/** @return array{subtitle: string, lead: string, items: string, notes: string} */
function officeRequirementsFormEntryForKey(string $key): array
{
    officeRequirementsEnsureBuiltinLoaded();
    $builtin = appointmentServiceRequirementsBuiltinSpec($key);
    $raw = getOfficeRequirementsConfigRaw();
    $entry = $raw[$key] ?? null;

    if (!is_array($entry)) {
        return [
            'subtitle' => (string) ($builtin['subtitle'] ?? ''),
            'lead'     => (string) ($builtin['lead'] ?? ''),
            'items'    => serializeRequirementsItemsToText($builtin['items'] ?? []),
            'notes'    => implode("\n", appointmentServiceRequirementsNonFeeNotes($builtin)),
        ];
    }

    $items = isset($entry['items']) && is_array($entry['items'])
        ? normalizeRequirementsItems($entry['items'])
        : ($builtin['items'] ?? []);

    $notes = isset($entry['notes']) && is_array($entry['notes'])
        ? array_values(array_filter(array_map(static fn ($n): string => trim((string) $n), $entry['notes']), static fn (string $n): bool => $n !== ''))
        : appointmentServiceRequirementsNonFeeNotes($builtin);

    return [
        'subtitle' => array_key_exists('subtitle', $entry)
            ? trim((string) $entry['subtitle'])
            : (string) ($builtin['subtitle'] ?? ''),
        'lead' => array_key_exists('lead', $entry)
            ? trim((string) $entry['lead'])
            : (string) ($builtin['lead'] ?? ''),
        'items' => serializeRequirementsItemsToText($items),
        'notes' => implode("\n", $notes),
    ];
}

/** @return array<string, array{subtitle: string, lead: string, items: string, notes: string}> */
function officeRequirementsFormValues(): array
{
    $values = [];
    foreach (officeRequirementsEditableKeys() as $key) {
        $values[$key] = officeRequirementsFormEntryForKey($key);
    }

    return $values;
}

/** @param array<string, mixed> $postRequirements */
function saveOfficeRequirementsFromPost(array $postRequirements): void
{
    $out = [];

    foreach (officeRequirementsEditableKeys() as $key) {
        $block = $postRequirements[$key] ?? [];
        if (!is_array($block)) {
            $block = [];
        }

        $canonical = officeRequirementsCanonicalFormEntry($block);
        // Unchanged from the built-in default: not stored, so the service keeps following the default.
        if ($canonical === officeRequirementsCanonicalFormEntry(officeRequirementsDefaultFormEntry($key))) {
            continue;
        }

        $subtitle = $canonical['subtitle'];
        $lead = $canonical['lead'];
        $items = parseRequirementsItemsFromText((string) ($block['items'] ?? ''));
        $notes = requirementsCleanNoteLines((string) ($block['notes'] ?? ''));

        $out[$key] = [
            'subtitle' => $subtitle,
            'lead'     => $lead,
            'items'    => $items,
            'notes'    => $notes,
        ];
    }

    $encoded = json_encode($out, JSON_UNESCAPED_UNICODE);
    if ($encoded === false) {
        return;
    }

    setSetting(officeRequirementsSettingKey(), $encoded);
}

/** @param array{title: string, subtitle: string, lead: string, items: list<array{text: string, sub?: list<string>}>, notes: list<string>} $spec */
function applyConfiguredOfficeRequirements(array $spec, string $key): array
{
    if ($key === 'general' || !officeRequirementsEditable($key)) {
        return $spec;
    }

    $raw = getOfficeRequirementsConfigRaw();
    if (!array_key_exists($key, $raw) || !is_array($raw[$key])) {
        return $spec;
    }

    $entry = $raw[$key];

    if (array_key_exists('subtitle', $entry)) {
        $spec['subtitle'] = trim((string) $entry['subtitle']);
    }
    if (array_key_exists('lead', $entry)) {
        $spec['lead'] = trim((string) $entry['lead']);
    }
    if (array_key_exists('items', $entry) && is_array($entry['items'])) {
        $spec['items'] = normalizeRequirementsItems($entry['items']);
    }
    if (array_key_exists('notes', $entry) && is_array($entry['notes'])) {
        $spec['notes'] = array_values(array_filter(
            array_map(static fn ($note): string => trim((string) $note), $entry['notes']),
            static fn (string $note): bool => $note !== ''
        ));
    }

    return $spec;
}
