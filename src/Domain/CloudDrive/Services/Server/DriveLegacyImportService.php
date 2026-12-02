<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveLegacyExportBundle;
use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveLegacyExportTable;
use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveLegacyImportReport;
use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveLegacyImportTableCount;
use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveLegacySkippedRows;
use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveLegacySkippedTableRows;
use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveLegacySpaceAnchor;
use DDD\Domain\CloudDrive\Repo\DB\Server\Activities\DBDriveActivityEventModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Changes\DBDriveChangeEventModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Contexts\DBDriveCallContextModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Feed\DBDriveRestoreGenerationModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Operations\DBDriveOperationModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpaceModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpaceScopeKeyModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Transfers\DBDriveTransferModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\WorkingCopies\DBDriveWorkingCopyEntryModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\WorkingCopies\DBDriveWorkingCopyModel;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use JsonException;
use Throwable;

/**
 * Takes the drive of a host that ran the embedded drive (ddd-clouddrive 0.9) into the service's database
 * (docs/operations.md › Import of a 0.9 drive). The host exports its 0.9 tables and its anchors (space key, scope keys,
 * owner per space) into one file ({@see DriveLegacyExportBundle}); this service checks the file, then writes every row
 * in ONE transaction:
 *
 * - ids and storage keys stay as they are (the objects are copied unchanged by {@see DriveObjectImportService});
 * - account ids become principal keys (`<accountPrincipalKeyPrefix><id>`), anchors give space keys and scope keys;
 * - every change event gets its gapless `spaceSeq` per space (in id order), `changeSeq` of the space is the last one,
 *   a working copy's cursor (a 0.9 event id) becomes the `spaceSeq` of that event; `txid` stays NULL, so the imported
 *   history is never in the global feed (J1) and a host's consumer starts with the first change made in the service;
 * - a new restore generation is started with the export's marker (`import-0.9 sha256:<hash>`): every host feed cursor
 *   from before is refused (409 `CURSOR_FROM_OTHER_EPOCH`), and a second run with the same file finds the marker;
 * - the identity sequences are set past the highest imported id.
 *
 * Refuses (nothing written) when the file is not a valid export, its rows break a reference the service relies on, or
 * the service's drive tables already hold rows that are not this export. A dry run writes everything and rolls back.
 * Only transaction locks and `SET LOCAL`: it runs through a transaction pooler.
 */
class DriveLegacyImportService extends Service
{
    /** @var string The reason of the restore generation an import starts: the marker of the export */
    public const string MARKER_PREFIX = 'import-0.9 sha256:';

    public const int INSERT_BATCH_ROWS = 200;

    public const int SELECT_BATCH_IDS = 1000;

    /** At most this many problems are listed (the count is always given) */
    public const int MAX_LISTED_PROBLEMS = 50;

    /** @var string The longest wait for a table lock of the import */
    public const string LOCK_TIMEOUT = '15s';

    public const string TABLE_SPACES = 'DriveSpaces';
    public const string TABLE_NODES = 'DriveNodes';
    public const string TABLE_VERSIONS = 'DriveFileVersions';
    public const string TABLE_BLOBS = 'DriveBlobs';
    public const string TABLE_CHANGES = 'DriveChangeEvents';
    public const string TABLE_ACTIVITIES = 'DriveActivityEvents';
    public const string TABLE_WORKING_COPIES = 'DriveWorkingCopies';
    public const string TABLE_WORKING_COPY_ENTRIES = 'DriveWorkingCopyEntries';

    /** @var array<string, string[]> The columns of every 0.9 table in an export, in insert order of the tables */
    public const array LEGACY_TABLE_COLUMNS = [
        self::TABLE_SPACES => ['id', 'accountId', 'spaceKind', 'audience', 'title', 'rootNodeId', 'quotaBytes', 'maxFileSizeBytes', 'usedBytes', 'fileCount', 'folderCount', 'scratchKey', 'isAudienceWriteLocked', 'created', 'updated'],
        self::TABLE_NODES => ['id', 'driveSpaceId', 'parentNodeId', 'nodeType', 'name', 'nameSlot', 'nameFolded', 'linkTargetNodeId', 'currentVersionId', 'latestVersionId', 'versionNumber', 'sizeBytes', 'contentType', 'sha256', 'tags', 'description', 'isSystem', 'isContentUntrusted', 'origin', 'copiedFromNodeId', 'copiedFromVersionId', 'childCount', 'expiresAt', 'trashedAt', 'trashedByAccountId', 'trashedWithNodeId', 'createdByAccountId', 'created', 'updated'],
        self::TABLE_VERSIONS => ['id', 'driveSpaceId', 'driveNodeId', 'versionNumber', 'driveBlobId', 'sizeBytes', 'contentType', 'sha256', 'comment', 'origin', 'isContentUntrusted', 'authorAccountId', 'onBehalfOfAccountId', 'conversationKey', 'copiedFromVersionId', 'importSourceName', 'importSourceReference', 'importAgentConnectionId', 'importProvider', 'created', 'updated'],
        self::TABLE_BLOBS => ['id', 'driveSpaceId', 'storageKey', 'state', 'sizeBytes', 'sha256', 'contentMd5', 'contentType', 'multipartUploadId', 'idempotencyKey', 'stateReason', 'stateReasonCode', 'scanLimitBytes', 'expiresAt', 'ingestDispatchedAt', 'ingestHandledAt', 'created', 'updated'],
        self::TABLE_CHANGES => ['id', 'driveSpaceId', 'driveNodeId', 'eventType', 'driveFileVersionId', 'path', 'previousPath', 'actorAccountId', 'workingCopyKey', 'created', 'updated'],
        self::TABLE_ACTIVITIES => ['id', 'driveSpaceId', 'driveNodeId', 'driveChangeEventId', 'eventType', 'driveFileVersionId', 'actorAccountId', 'onBehalfOfAccountId', 'audience', 'contentVariant', 'detail', 'clientIp', 'created', 'updated'],
        self::TABLE_WORKING_COPIES => ['id', 'driveSpaceId', 'workingCopyKey', 'changeCursor', 'created', 'updated'],
        self::TABLE_WORKING_COPY_ENTRIES => ['id', 'driveWorkingCopyId', 'driveSpaceId', 'path', 'changeKind', 'previousPath', 'driveNodeId', 'baseVersionId', 'stagedDriveBlobId', 'conflictReason', 'conflictVersionId', 'conversationKey', 'created', 'updated'],
    ];

    /** @var array<string, string[]> Boolean columns (an export from a database that stored them as numbers is accepted) */
    public const array BOOLEAN_COLUMNS = [
        self::TABLE_SPACES => ['isAudienceWriteLocked'],
        self::TABLE_NODES => ['isSystem', 'isContentUntrusted'],
        self::TABLE_VERSIONS => ['isContentUntrusted'],
    ];

    /** @var array<string, array<string, string>> 0.9 account id column => principal key column of the service */
    public const array PRINCIPAL_KEY_COLUMNS = [
        self::TABLE_NODES => ['createdByAccountId' => 'createdByPrincipalKey', 'trashedByAccountId' => 'trashedByPrincipalKey'],
        self::TABLE_VERSIONS => ['authorAccountId' => 'authorPrincipalKey', 'onBehalfOfAccountId' => 'onBehalfOfPrincipalKey'],
        self::TABLE_CHANGES => ['actorAccountId' => 'actorPrincipalKey'],
        self::TABLE_ACTIVITIES => ['actorAccountId' => 'actorPrincipalKey', 'onBehalfOfAccountId' => 'onBehalfOfPrincipalKey'],
    ];

    /** @var array<string, string[]> The columns the verification compares, besides the id */
    public const array VERIFIED_COLUMNS = [
        self::TABLE_SPACES => ['spaceKey', 'ownerPrincipalKey', 'spaceKind', 'audience', 'rootNodeId', 'changeSeq', 'usedBytes', 'fileCount', 'folderCount'],
        self::TABLE_NODES => ['driveSpaceId', 'parentNodeId', 'nodeType', 'name', 'nameSlot', 'currentVersionId', 'latestVersionId', 'sha256', 'trashedAt', 'createdByPrincipalKey'],
        self::TABLE_VERSIONS => ['driveSpaceId', 'driveNodeId', 'versionNumber', 'driveBlobId', 'sizeBytes', 'sha256', 'authorPrincipalKey'],
        self::TABLE_BLOBS => ['driveSpaceId', 'storageKey', 'state', 'sizeBytes', 'sha256'],
        self::TABLE_CHANGES => ['driveSpaceId', 'driveNodeId', 'eventType', 'spaceSeq', 'actorPrincipalKey'],
        self::TABLE_ACTIVITIES => ['driveSpaceId', 'driveNodeId', 'eventType', 'actorPrincipalKey'],
        self::TABLE_WORKING_COPIES => ['driveSpaceId', 'workingCopyKey', 'changeCursor'],
        self::TABLE_WORKING_COPY_ENTRIES => ['driveWorkingCopyId', 'driveSpaceId', 'path', 'changeKind', 'stagedDriveBlobId'],
    ];

    /**
     * Reads and checks the shape of an export file (format, version, tables, anchors); the references are checked by
     * {@see importBundle()}.
     *
     * @throws BadRequestException
     */
    public function readBundleFile(string $filePath): DriveLegacyExportBundle
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new BadRequestException(sprintf('The export file %s cannot be read.', $filePath));
        }
        $json = (string)file_get_contents($filePath);
        return $this->parseBundleJson($json);
    }

    /**
     * @throws BadRequestException
     */
    public function parseBundleJson(string $json): DriveLegacyExportBundle
    {
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $jsonException) {
            throw new BadRequestException('The export is no valid JSON: ' . $jsonException->getMessage());
        }
        if (!is_array($decoded)) {
            throw new BadRequestException('The export is no JSON object.');
        }
        if (($decoded['format'] ?? null) !== DriveLegacyExportBundle::FORMAT || ($decoded['formatVersion'] ?? null) !== DriveLegacyExportBundle::FORMAT_VERSION) {
            throw new BadRequestException(sprintf('The export is not of format %s version %d.', DriveLegacyExportBundle::FORMAT, DriveLegacyExportBundle::FORMAT_VERSION));
        }
        $driveLegacyExportBundle = new DriveLegacyExportBundle();
        $driveLegacyExportBundle->sha256 = hash('sha256', $json);
        $driveLegacyExportBundle->exportedAt = isset($decoded['exportedAt']) ? (string)$decoded['exportedAt'] : null;
        $driveLegacyExportBundle->sourceDatabase = isset($decoded['sourceDatabase']) ? (string)$decoded['sourceDatabase'] : null;
        $accountPrincipalKeyPrefix = (string)($decoded['accountPrincipalKeyPrefix'] ?? DriveLegacyExportBundle::DEFAULT_ACCOUNT_PRINCIPAL_KEY_PREFIX);
        if ($accountPrincipalKeyPrefix === '' || strlen($accountPrincipalKeyPrefix) > 64 || preg_match('/\s/', $accountPrincipalKeyPrefix) === 1) {
            throw new BadRequestException('accountPrincipalKeyPrefix is 1-64 characters without whitespace.');
        }
        $driveLegacyExportBundle->accountPrincipalKeyPrefix = $accountPrincipalKeyPrefix;
        $tables = $decoded['tables'] ?? null;
        if (!is_array($tables)) {
            throw new BadRequestException('The export has no `tables` object.');
        }
        foreach (array_keys($tables) as $tableName) {
            if (!isset(static::LEGACY_TABLE_COLUMNS[$tableName])) {
                throw new BadRequestException(sprintf('The export holds the unknown table %s.', $tableName));
            }
        }
        foreach (static::LEGACY_TABLE_COLUMNS as $tableName => $columnNames) {
            if (!isset($tables[$tableName]) || !is_array($tables[$tableName]) || !array_is_list($tables[$tableName])) {
                throw new BadRequestException(sprintf('The export has no row list for %s (an empty table is []).', $tableName));
            }
            foreach ($tables[$tableName] as $rowIndex => $row) {
                if (!is_array($row)) {
                    throw new BadRequestException(sprintf('%s row %d is no object.', $tableName, $rowIndex));
                }
                $missingColumns = array_diff($columnNames, array_keys($row));
                $unknownColumns = array_diff(array_keys($row), $columnNames);
                if ($missingColumns !== [] || $unknownColumns !== []) {
                    throw new BadRequestException(sprintf(
                        '%s row %d: columns %s missing, %s unknown (the export must hold exactly the 0.9 columns).',
                        $tableName,
                        $rowIndex,
                        $missingColumns === [] ? 'none' : implode(', ', $missingColumns),
                        $unknownColumns === [] ? 'none' : implode(', ', $unknownColumns)
                    ));
                }
                foreach ($row as $columnName => $value) {
                    if ($value !== null && !is_scalar($value)) {
                        throw new BadRequestException(sprintf('%s row %d: column %s is no scalar.', $tableName, $rowIndex, $columnName));
                    }
                }
            }
            $driveLegacyExportTable = DriveLegacyExportTable::create($tableName, $tables[$tableName]);
            $driveLegacyExportBundle->tables->add($driveLegacyExportTable);
        }
        $anchors = $decoded['spaceAnchors'] ?? [];
        if (!is_array($anchors) || !array_is_list($anchors)) {
            throw new BadRequestException('spaceAnchors is a list.');
        }
        foreach ($anchors as $anchorIndex => $anchor) {
            if (!is_array($anchor) || !isset($anchor['driveSpaceId']) || !is_int($anchor['driveSpaceId'])) {
                throw new BadRequestException(sprintf('spaceAnchors[%d] has no integer driveSpaceId.', $anchorIndex));
            }
            $scopeKeys = $anchor['scopeKeys'] ?? [];
            if (!is_array($scopeKeys) || !array_is_list($scopeKeys)) {
                throw new BadRequestException(sprintf('spaceAnchors[%d].scopeKeys is a list.', $anchorIndex));
            }
            if ($driveLegacyExportBundle->spaceAnchors->findAnchorOfSpace($anchor['driveSpaceId']) !== null) {
                throw new BadRequestException(sprintf('Space %d has two anchors.', $anchor['driveSpaceId']));
            }
            $driveLegacySpaceAnchor = DriveLegacySpaceAnchor::create(
                $anchor['driveSpaceId'],
                isset($anchor['spaceKey']) ? (string)$anchor['spaceKey'] : null,
                DriveSpaceScopeKeysService::normalizeScopeKeys($scopeKeys),
                isset($anchor['ownerPrincipalKey']) ? (string)$anchor['ownerPrincipalKey'] : null
            );
            $driveLegacyExportBundle->spaceAnchors->add($driveLegacySpaceAnchor);
        }
        return $driveLegacyExportBundle;
    }

    /**
     * Imports the export (or, with `$isDryRun`, writes it in a transaction that is rolled back). With
     * `$wipeTargetDatabaseName` (= the service's `current_database()`; development only) the service's drive tables,
     * operation keys, registered contexts, transfers and queued messages are emptied first, in the same transaction.
     *
     * @throws Throwable a database error after the rollback (nothing written)
     */
    public function importBundle(DriveLegacyExportBundle $driveLegacyExportBundle, bool $isDryRun, ?string $wipeTargetDatabaseName = null, ?string $expectedSourceDatabase = null): DriveLegacyImportReport
    {
        $driveLegacyImportReport = DriveLegacyImportReport::create(DriveLegacyImportReport::OUTCOME_REFUSED, $driveLegacyExportBundle->sha256);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $driveLegacyImportReport->epochBefore = $this->getDriveRestoreGenerationsService()->getCurrentEpoch();
        $problems = $this->findBundleProblems($driveLegacyExportBundle, $expectedSourceDatabase);
        $currentDatabaseName = (string)$connection->fetchOne('SELECT current_database()');
        if ($wipeTargetDatabaseName !== null && $wipeTargetDatabaseName !== $currentDatabaseName) {
            $problems[] = sprintf('--wipeTarget names %s, the service runs on another database: nothing emptied.', $wipeTargetDatabaseName);
        }
        if ($problems !== []) {
            return $this->withProblems($driveLegacyImportReport, $problems);
        }
        $connection->beginTransaction();
        try {
            $connection->executeStatement("SET LOCAL lock_timeout = '" . static::LOCK_TIMEOUT . "'");
            $connection->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['clouddrive.legacyImport']);
            if ($wipeTargetDatabaseName !== null) {
                $this->emptyTargetTables($connection);
                $driveLegacyImportReport->lines[] = sprintf('database %s: drive tables, operation keys, contexts, transfers and queued messages emptied', $currentDatabaseName);
            }
            $this->lockTargetTables($connection);
            $targetRowCount = $this->countTargetContentRows($connection);
            if ($targetRowCount > 0) {
                if ($this->isMarkerOfBundlePresent($connection, $driveLegacyExportBundle)) {
                    $connection->rollBack();
                    $driveLegacyVerifyReport = $this->verifyBundle($driveLegacyExportBundle);
                    if ($driveLegacyVerifyReport->outcome === DriveLegacyImportReport::OUTCOME_VERIFIED) {
                        $driveLegacyVerifyReport->outcome = DriveLegacyImportReport::OUTCOME_ALREADY_IMPORTED;
                    }
                    array_unshift($driveLegacyVerifyReport->lines, 'the service already holds this export (its marker): nothing written, verified instead');
                    return $driveLegacyVerifyReport;
                }
                return $this->withProblems($driveLegacyImportReport, [sprintf(
                    'the service\'s drive tables hold %d rows that are not this export (no marker %s…): nothing written. Import into an empty drive database only.',
                    $targetRowCount,
                    static::MARKER_PREFIX . substr($driveLegacyExportBundle->sha256, 0, 12)
                )]);
            }
            $this->writeBundle($connection, $driveLegacyExportBundle, $driveLegacyImportReport);
            $this->startRestoreGenerationOfBundle($connection, $driveLegacyExportBundle);
            $this->addTableCounts($connection, $driveLegacyExportBundle, $driveLegacyImportReport);
            foreach ($driveLegacyImportReport->tableCounts->getElements() as $driveLegacyImportTableCount) {
                if ($driveLegacyImportTableCount->importedRows !== $driveLegacyImportTableCount->exportedRows - $driveLegacyImportTableCount->skippedRows) {
                    $driveLegacyImportReport->problems[] = sprintf('%s: %d of %d rows written', $driveLegacyImportTableCount->tableName, $driveLegacyImportTableCount->importedRows, $driveLegacyImportTableCount->exportedRows - $driveLegacyImportTableCount->skippedRows);
                }
            }
            if ($driveLegacyImportReport->problems !== []) {
                return $driveLegacyImportReport;
            }
            if ($isDryRun) {
                $driveLegacyImportReport->outcome = DriveLegacyImportReport::OUTCOME_DRY_RUN;
                $driveLegacyImportReport->lines[] = 'dry run: every row was written and checked by the database, then rolled back; sequences and epoch unchanged';
                return $driveLegacyImportReport;
            }
            $this->setSequencesPastImportedIds($connection, $driveLegacyImportReport);
            $connection->commit();
            $driveLegacyImportReport->outcome = DriveLegacyImportReport::OUTCOME_IMPORTED;
            $driveLegacyImportReport->epochAfter = $this->getDriveRestoreGenerationsService()->getCurrentEpoch();
            $driveLegacyImportReport->lines[] = sprintf('new feed epoch %s (marker %s): hosts start their feed over', $driveLegacyImportReport->epochAfter, static::MARKER_PREFIX . $driveLegacyExportBundle->sha256);
            return $driveLegacyImportReport;
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
    }

    /**
     * Read only: every row of the export is in the service with the compared columns as the import writes them, the
     * scope keys of every anchor, the sequences past the highest id, and the marker.
     */
    public function verifyBundle(DriveLegacyExportBundle $driveLegacyExportBundle): DriveLegacyImportReport
    {
        $driveLegacyImportReport = DriveLegacyImportReport::create(DriveLegacyImportReport::OUTCOME_VERIFIED, $driveLegacyExportBundle->sha256);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->beginTransaction();
        try {
            $connection->executeStatement('SET TRANSACTION READ ONLY');
            $driveLegacyImportReport->epochBefore = $this->getDriveRestoreGenerationsService()->getCurrentEpoch();
            $problems = [];
            if (!$this->isMarkerOfBundlePresent($connection, $driveLegacyExportBundle)) {
                $problems[] = 'the service has no marker of this export (another file, or not imported)';
            }
            $targetRowsByTable = $this->buildTargetRowsOfBundle($driveLegacyExportBundle);
            foreach ($targetRowsByTable as $legacyTableName => $targetRows) {
                $targetTableName = static::getTargetTableName($legacyTableName);
                $storedRowsById = $this->findStoredRowsById($connection, $targetTableName, array_keys($targetRows));
                foreach ($targetRows as $rowId => $targetRow) {
                    $storedRow = $storedRowsById[$rowId] ?? null;
                    if ($storedRow === null) {
                        $problems[] = sprintf('%s %d: missing', $targetTableName, $rowId);
                        continue;
                    }
                    foreach (static::VERIFIED_COLUMNS[$legacyTableName] as $columnName) {
                        $expectedValue = static::normalizeComparedValue($targetRow[$columnName] ?? null);
                        $storedValue = static::normalizeComparedValue($storedRow[$columnName] ?? null);
                        if ($expectedValue !== $storedValue) {
                            $problems[] = sprintf('%s %d: %s differs', $targetTableName, $rowId, $columnName);
                        }
                    }
                }
            }
            foreach ($driveLegacyExportBundle->spaceAnchors->getElements() as $driveLegacySpaceAnchor) {
                $storedScopeKeys = $connection->fetchFirstColumn(
                    'SELECT "scopeKey" FROM "' . DBDriveSpaceScopeKeyModel::getTableName() . '" WHERE "driveSpaceId" = ? ORDER BY "scopeKey"',
                    [$driveLegacySpaceAnchor->driveSpaceId]
                );
                if (array_map('strval', $storedScopeKeys) !== $driveLegacySpaceAnchor->scopeKeys) {
                    $problems[] = sprintf('space %d: scope keys differ from the anchor', $driveLegacySpaceAnchor->driveSpaceId);
                }
            }
            $problems = array_merge($problems, $this->findSequenceProblems($connection));
            $this->addTableCounts($connection, $driveLegacyExportBundle, $driveLegacyImportReport);
            if ($problems !== []) {
                return $this->withProblems($driveLegacyImportReport, $problems);
            }
            $driveLegacyImportReport->lines = array_merge($driveLegacyImportReport->lines, static::buildSkippedRowsLines($this->findSkippedRows($driveLegacyExportBundle)));
            $driveLegacyImportReport->lines[] = 'every exported row (but the left-out ones), anchor and sequence is in the service as the import writes it';
            return $driveLegacyImportReport;
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
    }

    /**
     * The references the service relies on, checked before anything is written: ids unique, nodes in existing spaces
     * below existing parents of the same space, the root of every space, versions on existing nodes and blobs, blobs
     * and working copies in existing spaces, entries on existing working copies and staged blobs, anchors on existing
     * spaces with unique keys.
     *
     * @return string[]
     */
    public function findBundleProblems(DriveLegacyExportBundle $driveLegacyExportBundle, ?string $expectedSourceDatabase = null): array
    {
        $problems = [];
        if ($expectedSourceDatabase !== null && $expectedSourceDatabase !== $driveLegacyExportBundle->sourceDatabase) {
            $problems[] = sprintf('the export comes from database %s, expected %s', $driveLegacyExportBundle->sourceDatabase ?? 'unknown', $expectedSourceDatabase);
        }
        $rowsById = [];
        foreach (array_keys(static::LEGACY_TABLE_COLUMNS) as $tableName) {
            $rowsById[$tableName] = [];
            foreach ($driveLegacyExportBundle->getRowsOfTable($tableName) as $row) {
                $rowId = static::readIntegerOrNull($row['id']);
                if ($rowId === null || $rowId <= 0) {
                    $problems[] = sprintf('%s: a row without a positive integer id', $tableName);
                    continue;
                }
                if (isset($rowsById[$tableName][$rowId])) {
                    $problems[] = sprintf('%s %d: id twice', $tableName, $rowId);
                }
                $rowsById[$tableName][$rowId] = $row;
            }
        }
        // rows of a space the export does not hold that nothing points to are left out (findSkippedRows()): the checks
        // below treat them as absent, so a row that is imported and points to one is refused
        $driveLegacySkippedRows = $this->findSkippedRows($driveLegacyExportBundle);
        foreach ($driveLegacySkippedRows->getElements() as $driveLegacySkippedTableRows) {
            foreach ($driveLegacySkippedTableRows->rowIds as $skippedRowId) {
                unset($rowsById[$driveLegacySkippedTableRows->tableName][$skippedRowId]);
            }
        }
        $spaces = $rowsById[static::TABLE_SPACES];
        $nodes = $rowsById[static::TABLE_NODES];
        $versions = $rowsById[static::TABLE_VERSIONS];
        $blobs = $rowsById[static::TABLE_BLOBS];
        $workingCopies = $rowsById[static::TABLE_WORKING_COPIES];
        foreach ($spaces as $spaceId => $space) {
            $rootNodeId = static::readIntegerOrNull($space['rootNodeId']);
            if ($rootNodeId !== null && static::readIntegerOrNull($nodes[$rootNodeId]['driveSpaceId'] ?? null) !== $spaceId) {
                $problems[] = sprintf('space %d: its root node %d is not a node of the space', $spaceId, $rootNodeId);
            }
        }
        foreach ($nodes as $nodeId => $node) {
            $spaceId = static::readIntegerOrNull($node['driveSpaceId']);
            if (!isset($spaces[$spaceId])) {
                $problems[] = sprintf('node %d: space %s does not exist, and a space, node, version or working copy entry points to the node', $nodeId, $spaceId ?? 'null');
            }
            $parentNodeId = static::readIntegerOrNull($node['parentNodeId']);
            if ($parentNodeId !== null && static::readIntegerOrNull($nodes[$parentNodeId]['driveSpaceId'] ?? null) !== $spaceId) {
                $problems[] = sprintf('node %d: parent %d is no node of the same space', $nodeId, $parentNodeId);
            }
            foreach (['currentVersionId', 'latestVersionId'] as $versionColumn) {
                $versionId = static::readIntegerOrNull($node[$versionColumn]);
                if ($versionId !== null && static::readIntegerOrNull($versions[$versionId]['driveNodeId'] ?? null) !== $nodeId) {
                    $problems[] = sprintf('node %d: %s %d is no version of the node', $nodeId, $versionColumn, $versionId);
                }
            }
        }
        foreach ($versions as $versionId => $version) {
            $versionSpaceId = static::readIntegerOrNull($version['driveSpaceId']);
            if (!isset($spaces[$versionSpaceId])) {
                $problems[] = sprintf('version %d: space %s does not exist', $versionId, $versionSpaceId ?? 'null');
            }
            $nodeId = static::readIntegerOrNull($version['driveNodeId']);
            if (!isset($nodes[$nodeId])) {
                $problems[] = sprintf('version %d: node %s does not exist', $versionId, $nodeId ?? 'null');
            }
            $blobId = static::readIntegerOrNull($version['driveBlobId']);
            if (!isset($blobs[$blobId])) {
                $problems[] = sprintf('version %d: blob %s does not exist', $versionId, $blobId ?? 'null');
            }
        }
        foreach ($blobs as $blobId => $blob) {
            if (!isset($spaces[static::readIntegerOrNull($blob['driveSpaceId'])])) {
                $problems[] = sprintf('blob %d: its space does not exist, and a version or working copy entry points to the blob', $blobId);
            }
            if (!is_string($blob['storageKey']) || $blob['storageKey'] === '') {
                $problems[] = sprintf('blob %d: no storage key', $blobId);
            }
        }
        foreach ($workingCopies as $workingCopyId => $workingCopy) {
            if (!isset($spaces[static::readIntegerOrNull($workingCopy['driveSpaceId'])])) {
                $problems[] = sprintf('working copy %d: its space does not exist, and a working copy entry points to it', $workingCopyId);
            }
        }
        foreach ($rowsById[static::TABLE_WORKING_COPY_ENTRIES] as $entryId => $entry) {
            $entrySpaceId = static::readIntegerOrNull($entry['driveSpaceId']);
            if (!isset($spaces[$entrySpaceId])) {
                $problems[] = sprintf('working copy entry %d: space %s does not exist', $entryId, $entrySpaceId ?? 'null');
            }
            if (!isset($workingCopies[static::readIntegerOrNull($entry['driveWorkingCopyId'])])) {
                $problems[] = sprintf('working copy entry %d: its working copy does not exist', $entryId);
            }
            $stagedBlobId = static::readIntegerOrNull($entry['stagedDriveBlobId']);
            if ($stagedBlobId !== null && !isset($blobs[$stagedBlobId])) {
                $problems[] = sprintf('working copy entry %d: staged blob %d does not exist', $entryId, $stagedBlobId);
            }
        }
        $spaceKeys = [];
        foreach ($driveLegacyExportBundle->spaceAnchors->getElements() as $driveLegacySpaceAnchor) {
            if (!isset($spaces[$driveLegacySpaceAnchor->driveSpaceId])) {
                $problems[] = sprintf('anchor of space %d: the space is not in the export', $driveLegacySpaceAnchor->driveSpaceId);
            }
            $spaceKey = $driveLegacySpaceAnchor->spaceKey;
            if ($spaceKey !== null) {
                if ($spaceKey === '' || strlen($spaceKey) > 191 || trim($spaceKey) !== $spaceKey) {
                    $problems[] = sprintf('anchor of space %d: the space key is not 1-191 characters without outer spaces', $driveLegacySpaceAnchor->driveSpaceId);
                }
                if (isset($spaceKeys[$spaceKey])) {
                    $problems[] = sprintf('anchors of spaces %d and %d: the same space key', $spaceKeys[$spaceKey], $driveLegacySpaceAnchor->driveSpaceId);
                }
                $spaceKeys[$spaceKey] = $driveLegacySpaceAnchor->driveSpaceId;
            }
            $ownerPrincipalKey = $driveLegacySpaceAnchor->ownerPrincipalKey;
            if ($ownerPrincipalKey !== null && ($ownerPrincipalKey === '' || strlen($ownerPrincipalKey) > 191)) {
                $problems[] = sprintf('anchor of space %d: the owner is not 1-191 characters', $driveLegacySpaceAnchor->driveSpaceId);
            }
        }
        return $problems;
    }

    /**
     * The rows the import leaves out. 0.9 had no foreign keys: a deleted space could leave rows behind. Such a row
     * (its `driveSpaceId` names no space of the export) is left out when it is history or nothing points to it:
     * - change and activity events of such a space: history, always left out;
     * - blobs that no version and no working copy entry points to;
     * - nodes that no space (root), no version, no working copy entry and no imported node (parent, link target)
     *   points to; nodes of the same left-out tree may point to each other;
     * - working copies that no working copy entry points to.
     * Versions and working copy entries of such a space are content: never left out, so the reference check refuses
     * them and everything they point to (REFUSED). Change and activity events of an existing space that name a node
     * no longer there stay: the service keeps the history of purged nodes too.
     */
    public function findSkippedRows(DriveLegacyExportBundle $driveLegacyExportBundle): DriveLegacySkippedRows
    {
        $spaceIds = [];
        foreach ($driveLegacyExportBundle->getRowsOfTable(static::TABLE_SPACES) as $spaceRow) {
            $spaceIds[(int)$spaceRow['id']] = true;
        }
        $candidateIdsByTable = [];
        foreach ([static::TABLE_NODES, static::TABLE_BLOBS, static::TABLE_CHANGES, static::TABLE_ACTIVITIES, static::TABLE_WORKING_COPIES] as $tableName) {
            $candidateIdsByTable[$tableName] = [];
            foreach ($driveLegacyExportBundle->getRowsOfTable($tableName) as $row) {
                if (!isset($spaceIds[(int)static::readIntegerOrNull($row['driveSpaceId'])])) {
                    $candidateIdsByTable[$tableName][(int)$row['id']] = true;
                }
            }
        }
        $referencedIdsByTable = $this->findReferencedIds($driveLegacyExportBundle, $candidateIdsByTable[static::TABLE_NODES]);
        $driveLegacySkippedRows = new DriveLegacySkippedRows();
        foreach ($candidateIdsByTable as $tableName => $candidateIds) {
            $skippedRowIds = [];
            foreach (array_keys($candidateIds) as $candidateId) {
                if (!isset($referencedIdsByTable[$tableName][$candidateId])) {
                    $skippedRowIds[] = $candidateId;
                }
            }
            if ($skippedRowIds !== []) {
                $driveLegacySkippedTableRows = DriveLegacySkippedTableRows::create($tableName, $skippedRowIds);
                $driveLegacySkippedRows->add($driveLegacySkippedTableRows);
            }
        }
        return $driveLegacySkippedRows;
    }

    /**
     * The nodes, blobs and working copies something points to that the import cannot leave out: a space's root, an
     * imported node's parent or link target, any version, any working copy entry.
     *
     * @param array<int, true> $candidateNodeIds nodes that may be left out (their references do not count)
     * @return array<string, array<int, true>> ids by 0.9 table
     */
    protected function findReferencedIds(DriveLegacyExportBundle $driveLegacyExportBundle, array $candidateNodeIds): array
    {
        $referencedValues = [static::TABLE_NODES => [], static::TABLE_BLOBS => [], static::TABLE_WORKING_COPIES => []];
        foreach ($driveLegacyExportBundle->getRowsOfTable(static::TABLE_SPACES) as $spaceRow) {
            $referencedValues[static::TABLE_NODES][] = $spaceRow['rootNodeId'];
        }
        foreach ($driveLegacyExportBundle->getRowsOfTable(static::TABLE_NODES) as $nodeRow) {
            if (!isset($candidateNodeIds[(int)$nodeRow['id']])) {
                $referencedValues[static::TABLE_NODES][] = $nodeRow['parentNodeId'];
                $referencedValues[static::TABLE_NODES][] = $nodeRow['linkTargetNodeId'];
            }
        }
        foreach ($driveLegacyExportBundle->getRowsOfTable(static::TABLE_VERSIONS) as $versionRow) {
            $referencedValues[static::TABLE_NODES][] = $versionRow['driveNodeId'];
            $referencedValues[static::TABLE_BLOBS][] = $versionRow['driveBlobId'];
        }
        foreach ($driveLegacyExportBundle->getRowsOfTable(static::TABLE_WORKING_COPY_ENTRIES) as $entryRow) {
            $referencedValues[static::TABLE_WORKING_COPIES][] = $entryRow['driveWorkingCopyId'];
            $referencedValues[static::TABLE_BLOBS][] = $entryRow['stagedDriveBlobId'];
            $referencedValues[static::TABLE_NODES][] = $entryRow['driveNodeId'];
        }
        $referencedIdsByTable = [];
        foreach ($referencedValues as $tableName => $values) {
            $referencedIdsByTable[$tableName] = [];
            foreach ($values as $value) {
                $rowId = static::readIntegerOrNull($value);
                if ($rowId !== null) {
                    $referencedIdsByTable[$tableName][$rowId] = true;
                }
            }
        }
        return $referencedIdsByTable;
    }

    /**
     * One line per table with left-out rows: count and the first ids
     *
     * @return string[]
     */
    public static function buildSkippedRowsLines(DriveLegacySkippedRows $driveLegacySkippedRows): array
    {
        $lines = [];
        foreach ($driveLegacySkippedRows->getElements() as $driveLegacySkippedTableRows) {
            $rowIds = $driveLegacySkippedTableRows->rowIds;
            $lines[] = sprintf(
                'left out, %s of a space the export does not hold and nothing imported points to: %d (%s)',
                $driveLegacySkippedTableRows->tableName,
                count($rowIds),
                implode(', ', array_slice($rowIds, 0, 50)) . (count($rowIds) > 50 ? ' …' : '')
            );
        }
        return $lines;
    }

    /**
     * The rows as the service stores them, by table (0.9 name) and id: renamed principal columns, anchors, sequence
     * numbers of the changes, converted working-copy cursors.
     *
     * @return array<string, array<int, array<string, scalar|null>>>
     */
    public function buildTargetRowsOfBundle(DriveLegacyExportBundle $driveLegacyExportBundle): array
    {
        $accountPrincipalKeyPrefix = $driveLegacyExportBundle->accountPrincipalKeyPrefix;
        $driveLegacySkippedRows = $this->findSkippedRows($driveLegacyExportBundle);
        $spaceIds = [];
        foreach ($driveLegacyExportBundle->getRowsOfTable(static::TABLE_SPACES) as $spaceRow) {
            $spaceIds[(int)$spaceRow['id']] = true;
        }
        // gapless spaceSeq per space in id order; the event ids of each space for the cursor conversion
        $changeRows = $driveLegacyExportBundle->getRowsOfTable(static::TABLE_CHANGES);
        usort($changeRows, static::compareRowsById(...));
        $spaceSeqByChangeId = [];
        $changeIdsBySpaceId = [];
        foreach ($changeRows as $changeRow) {
            $spaceId = (int)$changeRow['driveSpaceId'];
            if (!isset($spaceIds[$spaceId])) {
                continue;
            }
            $changeIdsBySpaceId[$spaceId][] = (int)$changeRow['id'];
            $spaceSeqByChangeId[(int)$changeRow['id']] = count($changeIdsBySpaceId[$spaceId]);
        }
        $targetRowsByTable = [];
        foreach (array_keys(static::LEGACY_TABLE_COLUMNS) as $tableName) {
            $targetRowsByTable[$tableName] = [];
            foreach ($driveLegacyExportBundle->getRowsOfTable($tableName) as $legacyRow) {
                if ($driveLegacySkippedRows->isSkipped($tableName, (int)$legacyRow['id'])) {
                    continue;
                }
                $targetRow = $legacyRow;
                foreach (static::BOOLEAN_COLUMNS[$tableName] ?? [] as $booleanColumn) {
                    $targetRow[$booleanColumn] = static::readBoolean($legacyRow[$booleanColumn]);
                }
                foreach (static::PRINCIPAL_KEY_COLUMNS[$tableName] ?? [] as $accountColumn => $principalKeyColumn) {
                    $targetRow[$principalKeyColumn] = static::buildPrincipalKeyOfAccountId($accountPrincipalKeyPrefix, $legacyRow[$accountColumn]);
                    unset($targetRow[$accountColumn]);
                }
                $rowId = (int)$legacyRow['id'];
                switch ($tableName) {
                    case static::TABLE_SPACES:
                        $driveLegacySpaceAnchor = $driveLegacyExportBundle->spaceAnchors->findAnchorOfSpace($rowId);
                        $targetRow['spaceKey'] = $driveLegacySpaceAnchor?->spaceKey;
                        $targetRow['ownerPrincipalKey'] = $driveLegacySpaceAnchor?->ownerPrincipalKey
                            ?? static::buildPrincipalKeyOfAccountId($accountPrincipalKeyPrefix, $legacyRow['accountId']);
                        $targetRow['changeSeq'] = count($changeIdsBySpaceId[$rowId] ?? []);
                        unset($targetRow['accountId'], $targetRow['scratchKey']);
                        break;
                    case static::TABLE_NODES:
                        $targetRow['lockedByDriveTransferId'] = null;
                        break;
                    case static::TABLE_BLOBS:
                        // a multipart upload of the old store cannot be finished in the service's store
                        $targetRow['multipartUploadId'] = null;
                        $targetRow['uploadAttemptsSweepAfter'] = null;
                        break;
                    case static::TABLE_CHANGES:
                        $targetRow['spaceSeq'] = $spaceSeqByChangeId[$rowId] ?? null;
                        $targetRow['txid'] = null;
                        $targetRow['payload'] = null;
                        break;
                    case static::TABLE_WORKING_COPIES:
                        $targetRow['changeCursor'] = static::countIdsUpTo($changeIdsBySpaceId[(int)$legacyRow['driveSpaceId']] ?? [], (int)$legacyRow['changeCursor']);
                        $targetRow['isPullRequested'] = false;
                        $targetRow['pullRequestedAt'] = null;
                        break;
                }
                $targetRowsByTable[$tableName][$rowId] = $targetRow;
            }
        }
        return $targetRowsByTable;
    }

    public static function getTargetTableName(string $legacyTableName): string
    {
        return match ($legacyTableName) {
            static::TABLE_SPACES => DBDriveSpaceModel::getTableName(),
            static::TABLE_NODES => DBDriveNodeModel::getTableName(),
            static::TABLE_VERSIONS => DBDriveFileVersionModel::getTableName(),
            static::TABLE_BLOBS => DBDriveBlobModel::getTableName(),
            static::TABLE_CHANGES => DBDriveChangeEventModel::getTableName(),
            static::TABLE_ACTIVITIES => DBDriveActivityEventModel::getTableName(),
            static::TABLE_WORKING_COPIES => DBDriveWorkingCopyModel::getTableName(),
            static::TABLE_WORKING_COPY_ENTRIES => DBDriveWorkingCopyEntryModel::getTableName(),
        };
    }

    /** @return string[] The service's tables that must be empty before an import */
    public static function getTargetContentTableNames(): array
    {
        $tableNames = array_map(static::getTargetTableName(...), array_keys(static::LEGACY_TABLE_COLUMNS));
        $tableNames[] = DBDriveSpaceScopeKeyModel::getTableName();
        $tableNames[] = DBDriveTransferModel::getTableName();
        return $tableNames;
    }

    public static function buildMarkerOfBundle(DriveLegacyExportBundle $driveLegacyExportBundle): string
    {
        return static::MARKER_PREFIX . $driveLegacyExportBundle->sha256;
    }

    protected function writeBundle(Connection $connection, DriveLegacyExportBundle $driveLegacyExportBundle, DriveLegacyImportReport $driveLegacyImportReport): void
    {
        foreach ($this->buildTargetRowsOfBundle($driveLegacyExportBundle) as $legacyTableName => $targetRows) {
            $this->insertRows($connection, static::getTargetTableName($legacyTableName), array_values($targetRows));
        }
        $scopeKeyCount = 0;
        foreach ($driveLegacyExportBundle->spaceAnchors->getElements() as $driveLegacySpaceAnchor) {
            foreach ($driveLegacySpaceAnchor->scopeKeys as $scopeKey) {
                $connection->executeStatement(
                    'INSERT INTO "' . DBDriveSpaceScopeKeyModel::getTableName() . '" ("driveSpaceId", "scopeKey", "created", "updated") VALUES (?, ?, NOW(), NOW())',
                    [$driveLegacySpaceAnchor->driveSpaceId, $scopeKey]
                );
                $scopeKeyCount++;
            }
        }
        $driveLegacyImportReport->lines[] = sprintf(
            '%d anchors: %d space keys, %d scope keys',
            $driveLegacyExportBundle->spaceAnchors->count(),
            $this->countSpaceKeysOfAnchors($driveLegacyExportBundle),
            $scopeKeyCount
        );
        $driveLegacySkippedRows = $this->findSkippedRows($driveLegacyExportBundle);
        $driveLegacyImportReport->lines = array_merge($driveLegacyImportReport->lines, static::buildSkippedRowsLines($driveLegacySkippedRows));
        $uploadingBlobCount = 0;
        foreach ($driveLegacyExportBundle->getRowsOfTable(static::TABLE_BLOBS) as $blobRow) {
            if ($driveLegacySkippedRows->isSkipped(static::TABLE_BLOBS, (int)$blobRow['id'])) {
                continue;
            }
            if ($blobRow['state'] === 'UPLOADING') {
                $uploadingBlobCount++;
            }
        }
        if ($uploadingBlobCount > 0) {
            $driveLegacyImportReport->lines[] = sprintf('%d unfinished uploads (UPLOADING) taken over without their multipart upload; the maintenance sweeps them when they expire', $uploadingBlobCount);
        }
    }

    /**
     * @param array<int, array<string, scalar|null>> $rows
     */
    protected function insertRows(Connection $connection, string $tableName, array $rows): void
    {
        foreach (array_chunk($rows, static::INSERT_BATCH_ROWS) as $batchRows) {
            $columnNames = array_keys($batchRows[0]);
            $quotedColumns = implode(', ', array_map(static::quoteIdentifier(...), $columnNames));
            $rowPlaceholder = '(' . implode(', ', array_fill(0, count($columnNames), '?')) . ')';
            $parameters = [];
            $parameterTypes = [];
            foreach ($batchRows as $row) {
                foreach ($columnNames as $columnName) {
                    $value = $row[$columnName];
                    $parameters[] = $value;
                    $parameterTypes[] = match (true) {
                        $value === null => ParameterType::NULL,
                        is_bool($value) => ParameterType::BOOLEAN,
                        is_int($value) => ParameterType::INTEGER,
                        default => ParameterType::STRING,
                    };
                }
            }
            $connection->executeStatement(
                'INSERT INTO "' . $tableName . '" (' . $quotedColumns . ') VALUES ' . implode(', ', array_fill(0, count($batchRows), $rowPlaceholder)),
                $parameters,
                $parameterTypes
            );
        }
    }

    protected function startRestoreGenerationOfBundle(Connection $connection, DriveLegacyExportBundle $driveLegacyExportBundle): void
    {
        $tableName = DBDriveRestoreGenerationModel::getTableName();
        $connection->executeStatement(
            'INSERT INTO "' . $tableName . '" ("restoreGeneration", "reason", "created", "updated") SELECT COALESCE(MAX("restoreGeneration"), 0) + 1, ?, NOW(), NOW() FROM "' . $tableName . '"',
            [static::buildMarkerOfBundle($driveLegacyExportBundle)]
        );
    }

    /**
     * A count, never a boolean: drivers and poolers hand a boolean back as `true`, `1`, `'1'` or `'t'`, and `'f'` cast to
     * bool would be true.
     */
    protected function isMarkerOfBundlePresent(Connection $connection, DriveLegacyExportBundle $driveLegacyExportBundle): bool
    {
        return (int)$connection->fetchOne(
            'SELECT COUNT(*) FROM "' . DBDriveRestoreGenerationModel::getTableName() . '" WHERE "reason" = ?',
            [static::buildMarkerOfBundle($driveLegacyExportBundle)]
        ) > 0;
    }

    /** Writes of the running service wait (reads go on) until the import commits; the wait is bounded by lock_timeout */
    protected function lockTargetTables(Connection $connection): void
    {
        $quotedTableNames = array_map(static::quoteIdentifier(...), static::getTargetContentTableNames());
        $connection->executeStatement('LOCK TABLE ' . implode(', ', $quotedTableNames) . ' IN EXCLUSIVE MODE');
    }

    protected function countTargetContentRows(Connection $connection): int
    {
        $rowCount = 0;
        foreach (static::getTargetContentTableNames() as $tableName) {
            $rowCount += (int)$connection->fetchOne('SELECT COUNT(*) FROM "' . $tableName . '"');
        }
        return $rowCount;
    }

    protected function emptyTargetTables(Connection $connection): void
    {
        $tableNames = array_merge(
            static::getTargetContentTableNames(),
            [DBDriveOperationModel::getTableName(), DBDriveCallContextModel::getTableName()]
        );
        $tableNames[] = DriveDoctrineTransportFactory::TABLE_NAME;
        $quotedTableNames = array_map(static::quoteIdentifier(...), $tableNames);
        $connection->executeStatement('TRUNCATE TABLE ' . implode(', ', $quotedTableNames) . ' RESTART IDENTITY CASCADE');
    }

    protected function addTableCounts(Connection $connection, DriveLegacyExportBundle $driveLegacyExportBundle, DriveLegacyImportReport $driveLegacyImportReport): void
    {
        $driveLegacySkippedRows = $this->findSkippedRows($driveLegacyExportBundle);
        foreach (array_keys(static::LEGACY_TABLE_COLUMNS) as $legacyTableName) {
            $targetTableName = static::getTargetTableName($legacyTableName);
            $exportedIds = [];
            $skippedRowCount = 0;
            foreach ($driveLegacyExportBundle->getRowsOfTable($legacyTableName) as $exportedRow) {
                if ($driveLegacySkippedRows->isSkipped($legacyTableName, (int)$exportedRow['id'])) {
                    $skippedRowCount++;
                    continue;
                }
                $exportedIds[] = (int)$exportedRow['id'];
            }
            $importedRowCount = 0;
            foreach (array_chunk($exportedIds, static::SELECT_BATCH_IDS) as $batchIds) {
                $importedRowCount += (int)$connection->fetchOne(
                    'SELECT COUNT(*) FROM "' . $targetTableName . '" WHERE "id" IN (?)',
                    [$batchIds],
                    [ArrayParameterType::INTEGER]
                );
            }
            $driveLegacyImportTableCount = DriveLegacyImportTableCount::create(
                $targetTableName,
                count($exportedIds) + $skippedRowCount,
                $importedRowCount,
                (int)$connection->fetchOne('SELECT COUNT(*) FROM "' . $targetTableName . '"'),
                $skippedRowCount
            );
            $driveLegacyImportReport->tableCounts->add($driveLegacyImportTableCount);
        }
        $scopeKeyCount = 0;
        foreach ($driveLegacyExportBundle->spaceAnchors->getElements() as $driveLegacySpaceAnchor) {
            $scopeKeyCount += count($driveLegacySpaceAnchor->scopeKeys);
        }
        $scopeKeyTableName = DBDriveSpaceScopeKeyModel::getTableName();
        $targetScopeKeyCount = (int)$connection->fetchOne('SELECT COUNT(*) FROM "' . $scopeKeyTableName . '"');
        $driveLegacyImportTableCount = DriveLegacyImportTableCount::create($scopeKeyTableName, $scopeKeyCount, $targetScopeKeyCount, $targetScopeKeyCount);
        $driveLegacyImportReport->tableCounts->add($driveLegacyImportTableCount);
    }

    /** Sets each imported table's identity sequence so that the next id lies past the highest one */
    protected function setSequencesPastImportedIds(Connection $connection, DriveLegacyImportReport $driveLegacyImportReport): void
    {
        $sequenceLines = [];
        foreach (array_keys(static::LEGACY_TABLE_COLUMNS) as $legacyTableName) {
            $targetTableName = static::getTargetTableName($legacyTableName);
            $maxId = (int)$connection->fetchOne('SELECT COALESCE(MAX("id"), 0) FROM "' . $targetTableName . '"');
            if ($maxId === 0) {
                continue;
            }
            $connection->fetchOne('SELECT setval(pg_get_serial_sequence(?, \'id\'), ?, true)', ['"' . $targetTableName . '"', $maxId]);
            $sequenceLines[] = $targetTableName . ' ' . ($maxId + 1);
        }
        $driveLegacyImportReport->lines[] = 'next ids: ' . ($sequenceLines === [] ? 'unchanged (nothing imported)' : implode(', ', $sequenceLines));
    }

    /** @return string[] tables whose next id would not lie past their highest id */
    protected function findSequenceProblems(Connection $connection): array
    {
        $problems = [];
        foreach (array_keys(static::LEGACY_TABLE_COLUMNS) as $legacyTableName) {
            $targetTableName = static::getTargetTableName($legacyTableName);
            $maxId = (int)$connection->fetchOne('SELECT COALESCE(MAX("id"), 0) FROM "' . $targetTableName . '"');
            if ($maxId === 0) {
                continue;
            }
            $lastValue = $connection->fetchOne('SELECT pg_sequence_last_value(pg_get_serial_sequence(?, \'id\')::regclass)', ['"' . $targetTableName . '"']);
            if ($lastValue === null || (int)$lastValue < $maxId) {
                $problems[] = sprintf('%s: the next id is not past the highest id %d (sequence at %s)', $targetTableName, $maxId, $lastValue ?? 'start');
            }
        }
        return $problems;
    }

    /**
     * @param int[] $rowIds
     * @return array<int, array<string, mixed>>
     */
    protected function findStoredRowsById(Connection $connection, string $tableName, array $rowIds): array
    {
        $storedRowsById = [];
        foreach (array_chunk($rowIds, static::SELECT_BATCH_IDS) as $batchIds) {
            foreach ($connection->fetchAllAssociative('SELECT * FROM "' . $tableName . '" WHERE "id" IN (?)', [$batchIds], [ArrayParameterType::INTEGER]) as $storedRow) {
                $storedRowsById[(int)$storedRow['id']] = $storedRow;
            }
        }
        return $storedRowsById;
    }

    /**
     * @param string[] $problems
     */
    protected function withProblems(DriveLegacyImportReport $driveLegacyImportReport, array $problems): DriveLegacyImportReport
    {
        $driveLegacyImportReport->outcome = DriveLegacyImportReport::OUTCOME_REFUSED;
        $listedProblems = array_slice($problems, 0, static::MAX_LISTED_PROBLEMS);
        if (count($problems) > count($listedProblems)) {
            $listedProblems[] = sprintf('… and %d more', count($problems) - count($listedProblems));
        }
        $driveLegacyImportReport->problems = $listedProblems;
        return $driveLegacyImportReport;
    }

    protected function countSpaceKeysOfAnchors(DriveLegacyExportBundle $driveLegacyExportBundle): int
    {
        $spaceKeyCount = 0;
        foreach ($driveLegacyExportBundle->spaceAnchors->getElements() as $driveLegacySpaceAnchor) {
            if ($driveLegacySpaceAnchor->spaceKey !== null) {
                $spaceKeyCount++;
            }
        }
        return $spaceKeyCount;
    }

    /** A table or column name in double quotes (names of this service: letters only) */
    protected static function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public static function buildPrincipalKeyOfAccountId(string $accountPrincipalKeyPrefix, mixed $accountId): ?string
    {
        $accountId = static::readIntegerOrNull($accountId);
        return $accountId !== null && $accountId > 0 ? $accountPrincipalKeyPrefix . $accountId : null;
    }

    /** @param int[] $sortedIds */
    protected static function countIdsUpTo(array $sortedIds, int $upToId): int
    {
        $count = 0;
        foreach ($sortedIds as $sortedId) {
            if ($sortedId > $upToId) {
                break;
            }
            $count++;
        }
        return $count;
    }

    /**
     * @param array<string, scalar|null> $firstRow
     * @param array<string, scalar|null> $secondRow
     */
    protected static function compareRowsById(array $firstRow, array $secondRow): int
    {
        return (int)$firstRow['id'] <=> (int)$secondRow['id'];
    }

    protected static function readIntegerOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d{1,18}$/', $value) === 1) {
            return (int)$value;
        }
        return null;
    }

    public static function readBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(is_string($value) ? strtolower($value) : $value, [1, '1', 't', 'true'], true);
    }

    protected static function normalizeComparedValue(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'true' : 'false',
            default => (string)$value,
        };
    }

    protected function getDriveRestoreGenerationsService(): DriveRestoreGenerationsService
    {
        /** @var DriveRestoreGenerationsService $driveRestoreGenerationsService */
        $driveRestoreGenerationsService = DDDService::instance()->getService(DriveRestoreGenerationsService::class);
        return $driveRestoreGenerationsService;
    }
}
