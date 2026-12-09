<?php

/**
 * Per-type civil registry number allocation (Birth, Death, Marriage).
 * Infers format from existing rows; uses MySQL advisory locks for safe concurrent inserts.
 */

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/civil_record_schema.php';

function ensureCivilRegistryNumberingSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo->query('SELECT registry_number FROM civil_records LIMIT 1');
    } catch (Throwable $e) {
        return;
    }

    $hasIndex = false;
    try {
        $stmt = $pdo->query(
            "SELECT 1 FROM information_schema.statistics
             WHERE table_schema = DATABASE()
               AND table_name = 'civil_records'
               AND index_name = 'uniq_civil_registry_per_type'
             LIMIT 1"
        );
        $hasIndex = (bool) $stmt->fetchColumn();
    } catch (Throwable $e) {
        $hasIndex = false;
    }

    if ($hasIndex) {
        return;
    }

    try {
        $pdo->exec(
            'CREATE UNIQUE INDEX uniq_civil_registry_per_type
             ON civil_records (record_type, registry_number)'
        );
    } catch (PDOException $e) {
        if (str_contains($e->getMessage(), 'Duplicate entry')) {
            error_log('ALCROS: Could not add uniq_civil_registry_per_type - duplicate registry numbers exist. Resolve duplicates and reload Records.');
        }
    }
}

function civilRegistryNormalizeRegistryNumber(?string $value): ?string
{
    $value = trim((string) ($value ?? ''));
    if ($value === '') {
        return null;
    }

    return $value;
}

/** @return array{separator: string, seq_width: int, uses_year_prefix: bool} */
function civilRegistryInferNumberFormat(PDO $pdo, string $recordType): array
{
    $defaults = [
        'separator'        => '-',
        'seq_width'        => 6,
        'uses_year_prefix' => true,
    ];

    if (!in_array($recordType, ['birth', 'death', 'marriage'], true)) {
        return $defaults;
    }

    $stmt = $pdo->prepare(
        "SELECT registry_number FROM civil_records
         WHERE record_type = ?
           AND deleted_at IS NULL
           AND registry_number IS NOT NULL
           AND registry_number != ''
         ORDER BY id DESC
         LIMIT 200"
    );
    $stmt->execute([$recordType]);
    $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if ($rows === []) {
        $stored = trim(getSetting('civil_registry_number_format_' . $recordType, ''));
        if ($stored !== '' && preg_match('/^(\d)-(\d+)$/', $stored, $m)) {
            return [
                'separator'        => $m[1] === '1' ? '-' : '.',
                'seq_width'        => max(4, (int) $m[2]),
                'uses_year_prefix' => true,
            ];
        }

        return $defaults;
    }

    $maxWidth = 6;
    $separator = '-';
    $usesYear = false;

    foreach ($rows as $raw) {
        $raw = trim((string) $raw);
        if (preg_match('/^(\d{4})([-\.])(\d+)$/', $raw, $m)) {
            $usesYear = true;
            $separator = $m[2];
            $maxWidth = max($maxWidth, strlen($m[3]));
        } elseif (preg_match('/^(\d+)$/', $raw, $m)) {
            $usesYear = false;
            $maxWidth = max($maxWidth, strlen($m[1]));
        }
    }

    return [
        'separator'        => $separator,
        'seq_width'        => $maxWidth,
        'uses_year_prefix' => $usesYear,
    ];
}

function civilRegistryFormatSequenceNumber(array $format, int $year, int $sequence): string
{
    $seqWidth = max(1, (int) ($format['seq_width'] ?? 6));
    $sep = (string) ($format['separator'] ?? '-');
    $seqPart = str_pad((string) max(1, $sequence), $seqWidth, '0', STR_PAD_LEFT);

    if (!empty($format['uses_year_prefix'])) {
        return $year . $sep . $seqPart;
    }

    return $seqPart;
}

/** @return array<int, int> year => max sequence */
function civilRegistryMaxSequencesByYear(PDO $pdo, string $recordType, array $format): array
{
    $stmt = $pdo->prepare(
        "SELECT registry_number FROM civil_records
         WHERE record_type = ?
           AND deleted_at IS NULL
           AND registry_number IS NOT NULL
           AND registry_number != ''"
    );
    $stmt->execute([$recordType]);
    $byYear = [];
    $sep = preg_quote((string) ($format['separator'] ?? '-'), '/');
    $plainMax = 0;

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $raw = trim((string) ($row['registry_number'] ?? ''));
        if ($raw === '') {
            continue;
        }
        if (!empty($format['uses_year_prefix']) && preg_match('/^(\d{4})' . $sep . '(\d+)$/', $raw, $m)) {
            $year = (int) $m[1];
            $seq = (int) $m[2];
            $byYear[$year] = isset($byYear[$year]) ? max($byYear[$year], $seq) : $seq;
        } elseif (preg_match('/^(\d+)$/', $raw, $m)) {
            $plainMax = max($plainMax, (int) $m[1]);
        }
    }

    if ($plainMax > 0 && $byYear === []) {
        $byYear[0] = $plainMax;
    }

    return $byYear;
}

function civilRegistryLockName(string $recordType): string
{
    return 'alcros_civil_registry_' . $recordType;
}

function civilRegistryAcquireLock(PDO $pdo, string $recordType): void
{
    $stmt = $pdo->prepare('SELECT GET_LOCK(?, 20)');
    $stmt->execute([civilRegistryLockName($recordType)]);
    if ((int) $stmt->fetchColumn() !== 1) {
        throw new RuntimeException('Could not acquire registry number lock. Try again in a moment.');
    }
}

function civilRegistryReleaseLock(PDO $pdo, string $recordType): void
{
    $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $stmt->execute([civilRegistryLockName($recordType)]);
}

function civilRegistryNumberExists(PDO $pdo, string $recordType, string $registryNumber, ?int $excludeRecordId = null): bool
{
    $registryNumber = civilRegistryNormalizeRegistryNumber($registryNumber);
    if ($registryNumber === null) {
        return false;
    }

    $sql = 'SELECT id FROM civil_records
            WHERE record_type = ?
              AND registry_number = ?
              AND deleted_at IS NULL';
    $params = [$recordType, $registryNumber];
    if ($excludeRecordId !== null && $excludeRecordId > 0) {
        $sql .= ' AND id != ?';
        $params[] = $excludeRecordId;
    }
    $sql .= ' LIMIT 1';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return (bool) $stmt->fetchColumn();
}

/**
 * Next registry number for a new record (manual create only - not imports).
 *
 * @param array{event_year?: int|null} $options
 */
function civilRegistryAllocateNextNumber(PDO $pdo, string $recordType, array $options = []): string
{
    if (!in_array($recordType, ['birth', 'death', 'marriage'], true)) {
        throw new InvalidArgumentException('Invalid record type for registry allocation.');
    }

    ensureCivilRegistryNumberingSchema($pdo);

    $format = civilRegistryInferNumberFormat($pdo, $recordType);
    $targetYear = (int) ($options['event_year'] ?? 0);
    if ($targetYear < 1900 || $targetYear > 2100) {
        $targetYear = (int) date('Y');
    }

    civilRegistryAcquireLock($pdo, $recordType);

    try {
        $byYear = civilRegistryMaxSequencesByYear($pdo, $recordType, $format);

        if (!empty($format['uses_year_prefix'])) {
            $nextSeq = ($byYear[$targetYear] ?? 0) + 1;
        } else {
            $nextSeq = ($byYear[0] ?? 0) + 1;
            $targetYear = 0;
        }

        for ($attempt = 0; $attempt < 50; $attempt++) {
            $candidate = !empty($format['uses_year_prefix'])
                ? civilRegistryFormatSequenceNumber($format, $targetYear, $nextSeq)
                : civilRegistryFormatSequenceNumber($format, $targetYear, $nextSeq);

            if (!civilRegistryNumberExists($pdo, $recordType, $candidate)) {
                return $candidate;
            }
            $nextSeq++;
        }

        throw new RuntimeException('Could not allocate a unique registry number.');
    } finally {
        civilRegistryReleaseLock($pdo, $recordType);
    }
}

function civilRegistryEventYearFromRecordData(array $data): ?int
{
    foreach (['event_date', 'birth_date', 'death_date', 'marriage_date'] as $key) {
        $raw = trim((string) ($data[$key] ?? ''));
        if ($raw !== '' && preg_match('/^(\d{4})/', $raw, $m)) {
            return (int) $m[1];
        }
    }

    return null;
}

/** Recently used book numbers for suggestions (datalist), not an exhaustive closed list. */
function civilRegistryBookSuggestionLimit(): int
{
    return 80;
}

/** @return list<string> */
function civilRegistryDistinctBookNumbers(PDO $pdo, string $recordType, ?int $limit = null): array
{
    if (!in_array($recordType, ['birth', 'death', 'marriage'], true)) {
        return [];
    }

    $limit = $limit ?? civilRegistryBookSuggestionLimit();
    $limit = max(1, min(200, $limit));

    $stmt = $pdo->prepare(
        "SELECT book_number FROM civil_records
         WHERE record_type = ?
           AND deleted_at IS NULL
           AND book_number IS NOT NULL
           AND book_number != ''
         GROUP BY book_number
         ORDER BY MAX(id) DESC, book_number + 0, book_number
         LIMIT " . (int) $limit
    );
    $stmt->execute([$recordType]);

    $books = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $book) {
        $book = trim((string) $book);
        if ($book !== '') {
            $books[] = $book;
        }
    }

    return $books;
}

function civilRegistryImportDuplicateMessage(string $recordType, string $registryNumber, int $existingId): string
{
    return 'Duplicate registry number "' . $registryNumber . '" for '
        . civilRecordTypeLabel($recordType)
        . ' (already used by record #' . $existingId . '). Row skipped - source data unchanged.';
}

/** @param array<string, true> $seenInFile */
function civilRegistryCsvImportRowError(PDO $pdo, array $parsed, string $importType, array &$seenInFile): ?string
{
    $registry = civilRegistryNormalizeRegistryNumber($parsed['registry_number'] ?? null);
    if ($registry === null) {
        return 'registry number is missing - add the original register number from the source file (imports are not auto-numbered).';
    }

    $key = $importType . "\0" . $registry;
    if (isset($seenInFile[$key])) {
        return 'duplicate registry number "' . $registry . '" in this file (same ' . civilRecordTypeLabel($importType) . ' type). Row skipped.';
    }

    $stmt = $pdo->prepare(
        'SELECT id FROM civil_records
         WHERE record_type = ?
           AND registry_number = ?
           AND deleted_at IS NULL
         LIMIT 1'
    );
    $stmt->execute([$importType, $registry]);
    $existingId = (int) $stmt->fetchColumn();
    if ($existingId > 0) {
        return civilRegistryImportDuplicateMessage($importType, $registry, $existingId);
    }

    $seenInFile[$key] = true;

    return null;
}

function civilRegistryCsvImportSaveError(PDOException $e, array $parsed, string $importType): string
{
    if ($e->getCode() === '23000' || str_contains($e->getMessage(), 'uniq_civil_registry_per_type')) {
        $registry = civilRegistryNormalizeRegistryNumber($parsed['registry_number'] ?? null) ?? '?';

        return 'conflicting registry number "' . $registry . '" for ' . civilRecordTypeLabel($importType) . '. Row skipped.';
    }

    $name = civilRecordDisplayName($parsed);

    return 'could not save "' . $name . '".';
}

/*
 * Book and page numbering (per record type).
 * Each register book holds CIVIL_REGISTRY_PAGES_PER_BOOK pages of CIVIL_REGISTRY_RECORDS_PER_PAGE records.
 * Book numbers never restart; only plain-number book/page values are counted.
 * Records in Recently deleted still occupy their page (the entry exists in the physical book).
 */
const CIVIL_REGISTRY_RECORDS_PER_PAGE = 20;
const CIVIL_REGISTRY_PAGES_PER_BOOK = 500;

function civilRegistryPlainNumber(mixed $value): ?int
{
    $value = trim((string) ($value ?? ''));
    if ($value === '' || !preg_match('/^\d{1,9}$/', $value)) {
        return null;
    }
    $number = (int) $value;

    return $number > 0 ? $number : null;
}

/**
 * Per-request state: which types hold the book/page lock, and (inside an import transaction)
 * the last occupied slot so large imports don't rescan the table for every row.
 *
 * @return array{held: array<string, true>, last: array<string, array{0:int,1:int,2:int}>}
 */
function &civilRegistryBookPageState(): array
{
    static $state = ['held' => [], 'last' => []];

    return $state;
}

function civilRegistryBookPageLockName(string $recordType): string
{
    return 'alcros_civil_book_page_' . $recordType;
}

function civilRegistryBookPageLock(PDO $pdo, string $recordType): void
{
    $state = &civilRegistryBookPageState();
    if (isset($state['held'][$recordType])) {
        return;
    }
    $stmt = $pdo->prepare('SELECT GET_LOCK(?, 20)');
    $stmt->execute([civilRegistryBookPageLockName($recordType)]);
    if ((int) $stmt->fetchColumn() !== 1) {
        throw new InvalidArgumentException('Another save is assigning book and page numbers right now. Please try again in a moment.');
    }
    $state['held'][$recordType] = true;
    unset($state['last'][$recordType]);
}

/** Inside a transaction the lock stays until the connection closes (after commit), so uncommitted rows are never missed. */
function civilRegistryBookPageUnlock(PDO $pdo, string $recordType): void
{
    $state = &civilRegistryBookPageState();
    if (!isset($state['held'][$recordType]) || $pdo->inTransaction()) {
        return;
    }
    try {
        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute([civilRegistryBookPageLockName($recordType)]);
    } finally {
        unset($state['held'][$recordType], $state['last'][$recordType]);
    }
}

function civilRegistryNumericBookPageSql(): string
{
    return "book_number REGEXP '^[0-9]+$' AND page_number REGEXP '^[0-9]+$'
            AND CAST(book_number AS UNSIGNED) > 0 AND CAST(page_number AS UNSIGNED) > 0";
}

/** Inside a transaction, read the latest committed rows (not the transaction snapshot taken before the lock). */
function civilRegistryLatestReadSql(PDO $pdo): string
{
    return $pdo->inTransaction() ? ' LOCK IN SHARE MODE' : '';
}

function civilRegistryCountRecordsOnPage(PDO $pdo, string $recordType, int $book, int $page, ?int $excludeRecordId = null): int
{
    $sql = 'SELECT COUNT(*) FROM civil_records
            WHERE record_type = ? AND ' . civilRegistryNumericBookPageSql() . '
              AND CAST(book_number AS UNSIGNED) = ? AND CAST(page_number AS UNSIGNED) = ?';
    $params = [$recordType, $book, $page];
    if ($excludeRecordId !== null && $excludeRecordId > 0) {
        $sql .= ' AND id != ?';
        $params[] = $excludeRecordId;
    }
    $stmt = $pdo->prepare($sql . civilRegistryLatestReadSql($pdo));
    $stmt->execute($params);

    return (int) $stmt->fetchColumn();
}

/** @return array{0:int,1:int,2:int}|null [book, page, records on that page] of the highest occupied slot */
function civilRegistryLastOccupiedSlot(PDO $pdo, string $recordType): ?array
{
    $numeric = civilRegistryNumericBookPageSql();
    $stmt = $pdo->prepare("SELECT MAX(CAST(book_number AS UNSIGNED)) FROM civil_records WHERE record_type = ? AND {$numeric}" . civilRegistryLatestReadSql($pdo));
    $stmt->execute([$recordType]);
    $book = (int) $stmt->fetchColumn();
    if ($book <= 0) {
        return null;
    }
    $stmt = $pdo->prepare(
        "SELECT MAX(CAST(page_number AS UNSIGNED)) FROM civil_records
         WHERE record_type = ? AND {$numeric} AND CAST(book_number AS UNSIGNED) = ?" . civilRegistryLatestReadSql($pdo)
    );
    $stmt->execute([$recordType, $book]);
    $page = (int) $stmt->fetchColumn();

    return [$book, $page, civilRegistryCountRecordsOnPage($pdo, $recordType, $book, $page)];
}

/** Records a saved slot in the import-transaction cache (call while holding the lock). */
function civilRegistryBookPageNoteSaved(PDO $pdo, string $recordType, int $book, int $page): void
{
    $state = &civilRegistryBookPageState();
    if (!$pdo->inTransaction() || !isset($state['last'][$recordType])) {
        return;
    }
    [$lastBook, $lastPage, $count] = $state['last'][$recordType];
    if ($book === $lastBook && $page === $lastPage) {
        $state['last'][$recordType][2] = $count + 1;
    } elseif ($book > $lastBook || ($book === $lastBook && $page > $lastPage)) {
        // Beyond the previous highest slot, so nothing else was on this page yet.
        $state['last'][$recordType] = [$book, $page, 1];
    }
}

/** @return array{0:int,1:int} Next free [book, page]. Call while holding the lock. */
function civilRegistryNextBookPage(PDO $pdo, string $recordType): array
{
    $state = &civilRegistryBookPageState();
    $useCache = $pdo->inTransaction();
    $last = ($useCache && isset($state['last'][$recordType]))
        ? $state['last'][$recordType]
        : civilRegistryLastOccupiedSlot($pdo, $recordType);

    if ($last === null) {
        $next = [1, 1];
    } else {
        [$book, $page, $count] = $last;
        if ($count < CIVIL_REGISTRY_RECORDS_PER_PAGE) {
            $next = [$book, $page];
        } elseif ($page + 1 > CIVIL_REGISTRY_PAGES_PER_BOOK) {
            $next = [$book + 1, 1];
        } else {
            $next = [$book, $page + 1];
        }
    }

    if ($useCache) {
        $state['last'][$recordType] = $last ?? [$next[0], $next[1], 0];
    }

    return $next;
}

/**
 * Fills a blank book/page on new records and checks manually typed ones.
 * Returns true when the caller must call civilRegistryBookPageUnlock() after saving.
 */
function civilRegistryPrepareBookPage(PDO $pdo, string $recordType, array &$data, ?int $recordId, bool $fromCsvImport): bool
{
    if (!in_array($recordType, ['birth', 'death', 'marriage'], true)) {
        return false;
    }
    $isInsert = $recordId === null;
    $bookRaw = trim((string) ($data['book_number'] ?? ''));
    $pageRaw = trim((string) ($data['page_number'] ?? ''));

    if ($isInsert && $bookRaw === '' && $pageRaw === '') {
        civilRegistryBookPageLock($pdo, $recordType);
        try {
            [$book, $page] = civilRegistryNextBookPage($pdo, $recordType);
        } catch (Throwable $e) {
            civilRegistryBookPageUnlock($pdo, $recordType);
            throw $e;
        }
        $data['book_number'] = (string) $book;
        $data['page_number'] = (string) $page;
        civilRegistrySyncBookPageIntoPrintFill($data);

        return true;
    }

    $book = civilRegistryPlainNumber($bookRaw);
    $page = civilRegistryPlainNumber($pageRaw);
    if ($book === null || $page === null) {
        return false; // Partial or non-numeric values are saved exactly as entered.
    }

    if (!$isInsert) {
        $stmt = $pdo->prepare('SELECT book_number, page_number FROM civil_records WHERE id = ? LIMIT 1');
        $stmt->execute([$recordId]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        if (civilRegistryPlainNumber($current['book_number'] ?? null) === $book
            && civilRegistryPlainNumber($current['page_number'] ?? null) === $page) {
            return false; // Book/page unchanged on edit: never re-checked or renumbered.
        }
    }

    civilRegistryBookPageLock($pdo, $recordType);
    try {
        if (!$fromCsvImport) {
            if ($page > CIVIL_REGISTRY_PAGES_PER_BOOK) {
                throw new InvalidArgumentException(
                    'Page ' . $page . ' does not exist: each register book has '
                    . CIVIL_REGISTRY_PAGES_PER_BOOK . ' pages. Leave book and page blank to assign them automatically.'
                );
            }
            if (civilRegistryCountRecordsOnPage($pdo, $recordType, $book, $page, $recordId) >= CIVIL_REGISTRY_RECORDS_PER_PAGE) {
                throw new InvalidArgumentException(
                    'Book ' . $book . ', page ' . $page . ' already has ' . CIVIL_REGISTRY_RECORDS_PER_PAGE
                    . ' ' . civilRecordTypeLabel($recordType) . ' records. Choose another page, or leave book and page blank to assign them automatically.'
                );
            }
        }
    } catch (Throwable $e) {
        civilRegistryBookPageUnlock($pdo, $recordType);
        throw $e;
    }

    return true;
}

/** Keeps the print fill copy of book/page in step with the columns (same as registry_number). */
function civilRegistrySyncBookPageIntoPrintFill(array &$data): void
{
    if (empty($data['print_fill_data']) || !is_string($data['print_fill_data'])) {
        return;
    }
    $fill = json_decode($data['print_fill_data'], true);
    if (!is_array($fill)) {
        return;
    }
    $fill['book_number'] = (string) ($data['book_number'] ?? '');
    $fill['page_number'] = (string) ($data['page_number'] ?? '');
    $encoded = json_encode($fill, JSON_UNESCAPED_UNICODE);
    if ($encoded !== false) {
        $data['print_fill_data'] = $encoded;
    }
}

/**
 * Read-only preview for the record form: latest used slot and the slot a blank book/page would get now.
 * The actual numbers are assigned under lock when the record is saved.
 *
 * @return array{last: array{book:int,page:int,count:int}|null, next: array{book:int,page:int}}
 */
function civilRegistryBookPagePreview(PDO $pdo, string $recordType): array
{
    $last = in_array($recordType, ['birth', 'death', 'marriage'], true)
        ? civilRegistryLastOccupiedSlot($pdo, $recordType)
        : null;
    if ($last === null) {
        return ['last' => null, 'next' => ['book' => 1, 'page' => 1]];
    }
    [$book, $page, $count] = $last;
    if ($count < CIVIL_REGISTRY_RECORDS_PER_PAGE) {
        $next = ['book' => $book, 'page' => $page];
    } elseif ($page + 1 > CIVIL_REGISTRY_PAGES_PER_BOOK) {
        $next = ['book' => $book + 1, 'page' => 1];
    } else {
        $next = ['book' => $book, 'page' => $page + 1];
    }

    return ['last' => ['book' => $book, 'page' => $page, 'count' => $count], 'next' => $next];
}

/**
 * Read-only preview for the record form: latest saved registry number and the one a new record
 * with an event in the current year would get now. The real number is assigned under lock on save.
 *
 * @return array{last: string|null, next: string, year: int, uses_year: bool}
 */
function civilRegistryRegistryNumberPreview(PDO $pdo, string $recordType): array
{
    $year = (int) date('Y');
    if (!in_array($recordType, ['birth', 'death', 'marriage'], true)) {
        return ['last' => null, 'next' => '', 'year' => $year, 'uses_year' => false];
    }

    $format = civilRegistryInferNumberFormat($pdo, $recordType);
    $byYear = civilRegistryMaxSequencesByYear($pdo, $recordType, $format);
    $usesYear = !empty($format['uses_year_prefix']);

    $last = null;
    if ($usesYear) {
        if (isset($byYear[$year])) {
            $last = civilRegistryFormatSequenceNumber($format, $year, $byYear[$year]);
        } else {
            $years = array_filter(array_keys($byYear), static fn ($y) => $y > 0);
            if ($years !== []) {
                $latestYear = max($years);
                $last = civilRegistryFormatSequenceNumber($format, $latestYear, $byYear[$latestYear]);
            }
        }
        $next = civilRegistryFormatSequenceNumber($format, $year, ($byYear[$year] ?? 0) + 1);
    } else {
        if (isset($byYear[0])) {
            $last = civilRegistryFormatSequenceNumber($format, 0, $byYear[0]);
        }
        $next = civilRegistryFormatSequenceNumber($format, 0, ($byYear[0] ?? 0) + 1);
    }

    return ['last' => $last, 'next' => $next, 'year' => $year, 'uses_year' => $usesYear];
}
