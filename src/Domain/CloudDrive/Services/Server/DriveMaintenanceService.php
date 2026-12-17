<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHealing;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSettings;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEventPayload;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlobs;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveContentTypeBackfillResult;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeBulkResult;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeBulkSkipWithCode;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeSkipReason;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeCounts;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlob;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Changes\DBDriveChangeEvent;
use DDD\Domain\CloudDrive\Repo\DB\Server\WorkingCopies\DBDriveWorkingCopy;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersions;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobs;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNode;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodes;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpaceModel;
use DDD\Domain\CloudDrive\Entities\Server\Settings\DriveSystemFolderSettingsList;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityRegistry;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersion;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersions;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\WorkingCopies\DBDriveWorkingCopyEntry;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestVersionHandler;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestVersionMessage;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\ObjectStorage\StreamingObjectStorage;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Throwable;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;

/**
 * Housekeeping without rights (a cron or an operator runs it): the trash past its retention, versions beyond the
 * kept ones and their retention, system folders (`work/`, `.agent/`: unmarked nodes marked, files past their folder's
 * expiry trashed), and the blob sweep — unfinished uploads,
 * unreferenced staged blobs and blobs marked for purge. Scans never run here: failed scans and lost ingests are
 * dispatched to the `drive_ingest` worker, so the maintenance cron needs no scanner and little memory. Every method answers lines of what it did (or would do with
 * `$isDryRun`).
 */
class DriveMaintenanceService extends Service
{
    public const int BATCH_SIZE = 500;

    /**
     * @var string Cache lock of a version whose ingest the maintenance dispatched (+ the active scope's key part + the
     * version id; {@see buildIngestDispatchLockKey()})
     */
    public const string INGEST_DISPATCH_LOCK_PREFIX = 'clouddrive.maintain.ingest-dispatched.';

    /** @var int Batches of BATCH_SIZE access events one maintenance run deletes at most, per table */
    public const int MAX_ACCESS_EVENT_PURGE_BATCHES = 20;

    /** @var int Open multipart uploads of the store one maintenance run looks at */
    public const int MAX_MULTIPART_UPLOADS_PER_SWEEP = 1000;

    /** @var int Pages of 1000 attempt objects an erase deletes below the space's attempt prefix at most */
    public const int MAX_ATTEMPT_LISTING_ROUNDS = 100;

    /**
     * @var int Released blobs without a scan record that one maintenance run puts back into the scan at most
     * ({@see scanReleasedBlobsWithoutScanRecord()}): the scans run in the bulk ingest's workers, a backlog over several runs
     */
    public const int MAX_UNRECORDED_BLOB_SCANS_PER_RUN = 200;

    /** @var int Trashed nodes one empty-trash call purges at most */
    public const int MAX_NODES_PER_EMPTY_TRASH = 200;

    /**
     * @return string[]
     */
    public function runMaintenance(bool $isDryRun = false): array
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            return [
                ...$this->markUnmarkedSystemFolderNodes($isDryRun),
                ...$this->expireSystemFolderFiles($isDryRun),
                ...$this->purgeExpiredTrash($isDryRun),
                ...$this->purgeVersionsBeyondRetention($isDryRun),
                ...$this->repairScanFailuresStoredAsBlocked($isDryRun),
                ...$this->rescanBlobsBlockedByScanLimit($isDryRun),
                ...$this->rescanFailedScans($isDryRun),
                ...$this->scanReleasedBlobsWithoutScanRecord($isDryRun),
                ...$this->reingestStaleVersions($isDryRun),
                ...$this->sweepBlobs($isDryRun),
                ...$this->maintainBlobDerivatives($isDryRun),
                ...$this->sweepAbandonedPendingBlobs($isDryRun),
                ...$this->sweepUploadAttempts($isDryRun),
                ...$this->abortUnfinishedMultipartUploads($isDryRun),
                ...$this->purgeAccessEventsBeyondRetention($isDryRun),
                ...$this->deleteExpiredOperationsAndContexts($isDryRun),
                ...$this->reportStalePreparedTransfers(),
                ...$this->reapQueueLeasesAndPruneControlStore($isDryRun),
                ...$this->compactIndexQueue($isDryRun),
                ...$this->dispatchStaleIndexTasks($isDryRun),
                ...$this->healContentIndex($isDryRun),
            ];
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    /**
     * The previews of pictures ({@see DriveBlobDerivativesService::runMaintenance()}): derivatives of blobs gone or no
     * longer released deleted, lost jobs sent again, released pictures without previews backfilled (rate-limited).
     * Nothing without the table `DriveBlobDerivatives`.
     *
     * @return string[]
     */
    public function maintainBlobDerivatives(bool $isDryRun): array
    {
        /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
        $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
        if (!$driveBlobDerivativesService->isAvailable()) {
            return [];
        }
        if ($isDryRun) {
            return ['previews: lost jobs sent again, previews FAILED ATTEMPTS_EXHAUSTED retried after heal.retryPauseHours, released pictures, PDFs, text files and (with renditions on) Office documents backfilled, previews of unreleased blobs deleted on a real run'];
        }
        $driveBlobDerivativesMaintenance = $driveBlobDerivativesService->runMaintenance();
        if (!$driveBlobDerivativesMaintenance->hasWork()) {
            return [];
        }
        return [sprintf(
            'previews: %d blobs backfilled, %d sent again, %d failed after their last attempt, %d retried after an outage, %d final after their retries (RETRIES_EXHAUSTED), %d blobs\' previews deleted',
            $driveBlobDerivativesMaintenance->backfilledBlobs,
            $driveBlobDerivativesMaintenance->resentBlobs,
            $driveBlobDerivativesMaintenance->exhaustedRows,
            $driveBlobDerivativesMaintenance->retriedRows,
            $driveBlobDerivativesMaintenance->finalRows,
            $driveBlobDerivativesMaintenance->deletedBlobs
        )];
    }

    /**
     * Compacts the `drive_index` queue before the lost jobs are looked for
     * ({@see DriveIndexTasksService::compactIndexQueue()}): jobs of tasks gone or not PENDING deleted, one kept per
     * PENDING task. Nothing while the content index is off; a dry run counts.
     *
     * @return string[]
     */
    public function compactIndexQueue(bool $isDryRun): array
    {
        if (!DriveContentIndexSettings::fromConfig()->isActive()) {
            return [];
        }
        /** @var DriveIndexTasksService $driveIndexTasksService */
        $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
        $driveIndexQueueCompaction = $driveIndexTasksService->compactIndexQueue($isDryRun);
        if (!$driveIndexQueueCompaction->hasWork()) {
            return [];
        }
        return [sprintf(
            'content index queue%s: %d of %d waiting jobs deleted (%d of tasks gone, %d of tasks not PENDING, %d duplicates), %d kept%s',
            $isDryRun ? ' (dry run, would)' : '',
            $driveIndexQueueCompaction->getDeletedJobCount(),
            $driveIndexQueueCompaction->checkedJobCount,
            $driveIndexQueueCompaction->deletedJobsOfMissingTaskCount,
            $driveIndexQueueCompaction->deletedJobsOfTaskNotPendingCount,
            $driveIndexQueueCompaction->deletedDuplicateJobCount,
            $driveIndexQueueCompaction->keptJobCount,
            $driveIndexQueueCompaction->isLimitReached ? '; limit reached, the next run goes on' : ''
        )];
    }

    /**
     * The content index's tasks whose job was lost get a new job, most urgent first ({@see DriveIndexTasksService::dispatchStaleTasks()}):
     * RUNNING untouched for `contentIndex.stalePendingTaskMinutes`, PENDING untouched as long without an undelivered
     * `drive_index` job of its own (counted per task). Nothing while the tenant's content index is off or the task table is missing.
     *
     * @return string[]
     */
    public function dispatchStaleIndexTasks(bool $isDryRun): array
    {
        $driveContentIndexSettings = DriveContentIndexSettings::fromConfig();
        if ($isDryRun || !$driveContentIndexSettings->isActive()) {
            return [];
        }
        /** @var DriveIndexTasksService $driveIndexTasksService */
        $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
        $dispatchedCount = $driveIndexTasksService->dispatchStaleTasks($driveContentIndexSettings->stalePendingTaskMinutes);
        return $dispatchedCount > 0 ? [sprintf('content index: %d stale tasks dispatched again', $dispatchedCount)] : [];
    }

    /**
     * The content index heals itself (docs/operations.md › Content index › Self-healing,
     * {@see DriveIndexHealingService::runHealing()}): FAILED tasks of a cause outside the file retried, files whose
     * points lack a meaning vector queued, the slow sweep over the files. Nothing while the content index is off; a
     * dry run counts what a real run would do.
     *
     * @return string[]
     */
    public function healContentIndex(bool $isDryRun): array
    {
        /** @var DriveIndexHealingService $driveIndexHealingService */
        $driveIndexHealingService = DDDService::instance()->getService(DriveIndexHealingService::class);
        $driveIndexHealing = $driveIndexHealingService->runHealing($isDryRun);
        if ($driveIndexHealing->skippedReason === DriveIndexHealingService::SKIPPED_INDEX_OFF) {
            return [];
        }
        return static::buildHealingResultLines($driveIndexHealing, $isDryRun);
    }

    /**
     * The lines of one run of the self-healing (`content index healing: …`): a missing collection provisioned (or due,
     * or failed), a collection of another size, retries, vectors, the sweep, a stop
     *
     * @return string[]
     */
    public static function buildHealingResultLines(DriveIndexHealing $driveIndexHealing, bool $isDryRun): array
    {
        $prefix = $isDryRun ? 'content index healing (dry run, would): ' : 'content index healing: ';
        $resultLines = [];
        if ($driveIndexHealing->collectionProvisioning === DriveIndexHealingService::COLLECTION_PROVISIONED) {
            $resultLines[] = $prefix . sprintf('the missing collection provisioned, %d files queued', $driveIndexHealing->collectionProvisionQueuedFileCount);
        } elseif ($driveIndexHealing->collectionProvisioning === DriveIndexHealingService::COLLECTION_PROVISION_DUE) {
            $resultLines[] = $prefix . 'provision the missing collection and queue every file';
        } elseif ($driveIndexHealing->collectionProvisioning === DriveIndexHealingService::COLLECTION_PROVISION_FAILED) {
            $resultLines[] = $prefix . 'the missing collection was not provisioned (' . $driveIndexHealing->collectionProvisionProblem . '); the next run tries again';
        }
        if ($driveIndexHealing->collectionDimensionsProblem !== null) {
            $resultLines[] = $prefix . $driveIndexHealing->collectionDimensionsProblem;
        }
        $failedTaskRetries = $driveIndexHealing->getFailedTaskRetries();
        if ($failedTaskRetries->hasWork()) {
            $resultLines[] = $prefix . sprintf('%d FAILED tasks of an outage put back, %d final after their retries (RETRIES_EXHAUSTED)', $failedTaskRetries->retriedTaskCount, $failedTaskRetries->finalTaskCount);
        }
        if ($driveIndexHealing->pointsWithoutVector !== null && $driveIndexHealing->pointsWithoutVector > 0) {
            $resultLines[] = $prefix . sprintf('%d points without a meaning vector, %d files queued', $driveIndexHealing->pointsWithoutVector, $driveIndexHealing->vectorQueuedFileCount);
        }
        $isSweepRun = $driveIndexHealing->sweepCheckedFileCount > 0 || $driveIndexHealing->isSweepPassCompleted || $driveIndexHealing->sweepStopReason !== null;
        if ($isSweepRun) {
            // every run names where the sweep stands, so a cursor that does not move shows in the log
            if ($driveIndexHealing->isSweepPassCompleted) {
                $sweepOutcome = '; pass over every file complete, the next starts at the first';
            } elseif ($driveIndexHealing->sweepStopReason !== null) {
                $sweepOutcome = sprintf('; stopped early (%s), the next run goes on after node %d', $driveIndexHealing->sweepStopReason, $driveIndexHealing->sweepToNodeId);
            } else {
                $sweepOutcome = sprintf('; the next run goes on after node %d', $driveIndexHealing->sweepToNodeId);
            }
            $resultLines[] = $prefix . sprintf(
                'sweep from node %d to %d looked at %d files: %d without any point queued, %d texts derived, %d failed texts derived again, %d failed texts final%s',
                $driveIndexHealing->sweepFromNodeId,
                $driveIndexHealing->sweepToNodeId,
                $driveIndexHealing->sweepCheckedFileCount,
                $driveIndexHealing->sweepQueuedFileCount,
                $driveIndexHealing->sweepRequestedTextCount,
                $driveIndexHealing->sweepRetriedTextCount,
                $driveIndexHealing->sweepFinalTextCount,
                ($driveIndexHealing->sweepOwedTextCount > 0 ? sprintf(', %d texts owed (heal.textRequestsPerRun 0)', $driveIndexHealing->sweepOwedTextCount) : '') . $sweepOutcome
            );
        } elseif ($driveIndexHealing->sweepSkippedReason !== null) {
            $resultLines[] = $prefix . 'sweep skipped: ' . $driveIndexHealing->sweepSkippedReason;
        }
        if ($driveIndexHealing->stateStoreProblem !== null) {
            $resultLines[] = $prefix . 'state not kept: ' . $driveIndexHealing->stateStoreProblem;
        }
        if ($driveIndexHealing->skippedReason !== null) {
            $resultLines[] = $prefix . 'stopped: ' . $driveIndexHealing->skippedReason;
        }
        return $resultLines;
    }

    /**
     * The job queue's control store (docs/operations.md › Job queue): leases past their deadline + `queue.leaseGraceSeconds`
     * whose consumer has no fresh heartbeat (its pod is gone) are recorded as deaths of their job (or abandoned, without
     * a job); ledger entries, death counters, closed leases, kill records and heartbeats older than
     * `queue.replayLedgerRetentionSeconds` are deleted, closed leases without a message at once
     * ({@see DriveControlStoreService::pruneOldRecords()}). Nothing while the control store is not available (a line
     * with its reason code; the run still exits 0).
     *
     * @return string[]
     */
    public function reapQueueLeasesAndPruneControlStore(bool $isDryRun): array
    {
        /** @var DriveControlStoreService $driveControlStoreService */
        $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
        if (!$driveControlStoreService->isAvailable()) {
            // the consumers fetch nothing meanwhile (fail closed); the reason went to the issues log with its code
            return ['job queue control store: not available (' . ($driveControlStoreService->getUnavailableReasonCode() ?? 'unknown') . '); the consumers fetch nothing, leases are neither reaped nor pruned'];
        }
        if ($isDryRun) {
            return ['job queue control store: abandoned leases reaped and old records pruned on a real run'];
        }
        $driveQueueSettings = DriveQueueSettings::fromConfig();
        $resultLines = [];
        $reapedLeaseCount = $driveControlStoreService->reapAbandonedLeases($driveQueueSettings->leaseGraceSeconds, $driveQueueSettings->heartbeatStaleSeconds);
        if ($reapedLeaseCount > 0) {
            $resultLines[] = sprintf('job queue: %d leases of gone consumers reaped', $reapedLeaseCount);
        }
        $prunedRecordCount = $driveControlStoreService->pruneOldRecords($driveQueueSettings->replayLedgerRetentionSeconds, $driveQueueSettings->maxMessageAgeSeconds);
        if ($prunedRecordCount > 0) {
            $resultLines[] = sprintf('job queue: %d control records past their retention deleted', $prunedRecordCount);
        }
        return $resultLines;
    }

    /**
     * Operation keys past their retention (`operations.retentionDays`, 7) and registered call contexts past their
     * expiry are deleted (docs/api.md 4.2, A1), and prepared archives past theirs (E5).
     *
     * @return string[]
     */
    public function deleteExpiredOperationsAndContexts(bool $isDryRun): array
    {
        if ($isDryRun) {
            return ['operation keys, registered contexts and prepared archives past their time: deleted on a real run'];
        }
        /** @var DriveOperationsService $driveOperationsService */
        $driveOperationsService = DDDService::instance()->getService(DriveOperationsService::class);
        /** @var DriveCallContextsService $driveCallContextsService */
        $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
        $resultLines = [];
        $deletedOperationCount = $driveOperationsService->deleteExpiredOperations();
        if ($deletedOperationCount > 0) {
            $resultLines[] = sprintf('operation keys: %d past their retention deleted', $deletedOperationCount);
        }
        $deletedContextCount = $driveCallContextsService->deleteExpiredContexts();
        if ($deletedContextCount > 0) {
            $resultLines[] = sprintf('registered call contexts: %d expired deleted', $deletedContextCount);
        }
        /** @var DriveArchivesService $driveArchivesService */
        $driveArchivesService = DDDService::instance()->getService(DriveArchivesService::class);
        $deletedArchiveCount = $driveArchivesService->deleteExpiredArchives();
        if ($deletedArchiveCount > 0) {
            $resultLines[] = sprintf('prepared archives: %d expired deleted', $deletedArchiveCount);
        }
        return $resultLines;
    }

    /**
     * Transfers PREPARED for longer than `preparedTransferWarningMinutes`: their source stays locked until the host
     * finalizes them (H4). Reported, never finalized by the service (the host decides, docs/api.md 3.4).
     *
     * @return string[]
     */
    public function reportStalePreparedTransfers(): array
    {
        /** @var DriveTransfersService $driveTransfersService */
        $driveTransfersService = DDDService::instance()->getService(DriveTransfersService::class);
        $warningMinutes = (int)(DriveServerSettings::get('settings.preparedTransferWarningMinutes') ?? 60);
        $resultLines = [];
        foreach ($driveTransfersService->findTransfersPreparedLongerThan($warningMinutes)->getElements() as $driveTransfer) {
            $resultLines[] = sprintf('transfer %d: PREPARED for more than %d minutes, its source nodes stay locked until the host finalizes it', (int)$driveTransfer->id, $warningMinutes);
        }
        return $resultLines;
    }

    /**
     * The retention of access events in days from `CloudDrive.Server.settings.accessEventRetentionDays`; null = unlimited
     * (0, null, a negative or non-numeric value).
     */
    public static function resolveAccessEventRetentionDays(mixed $configuredRetentionDays): ?int
    {
        if (!is_numeric($configuredRetentionDays) || (int)$configuredRetentionDays <= 0) {
            return null;
        }
        return (int)$configuredRetentionDays;
    }

    /** The configured retention of access events in days; null = unlimited */
    public function getAccessEventRetentionDays(): ?int
    {
        return static::resolveAccessEventRetentionDays(DriveServerSettings::get('settings.accessEventRetentionDays'));
    }

    /**
     * Deletes access events (VIEWED, DOWNLOADED, READ_BY_AGENT) older than `accessEventRetentionDays`, where each is
     * stored: `READ_BY_AGENT` in the change table (with its context rows), the others in the activity table (skipped
     * without it). Changes of other types are never deleted by age. Unlimited (the default 0): nothing is deleted.
     * At most MAX_ACCESS_EVENT_PURGE_BATCHES × BATCH_SIZE rows per table and run; the next run continues.
     *
     * @return string[]
     */
    public function purgeAccessEventsBeyondRetention(bool $isDryRun): array
    {
        $retentionDays = $this->getAccessEventRetentionDays();
        if ($retentionDays === null) {
            return ['access events: kept without a time limit (accessEventRetentionDays not set), skipped'];
        }
        $createdBefore = DateTime::fromTimestamp(time() - $retentionDays * 86400);
        $driveChangesService = $this->getDriveChangesService();
        $driveActivityEventsService = $this->getDriveActivityEventsService();
        if ($isDryRun) {
            $changeTableCount = $driveChangesService->countAccessEventsCreatedBefore($createdBefore);
            $activityTableCount = $driveActivityEventsService->countAccessEventsCreatedBefore($createdBefore);
            if ($changeTableCount + $activityTableCount === 0) {
                return [];
            }
            return [sprintf(
                'would delete %d access event(s) older than %d days (%d in the change feed, %d in the activity table; at most %d per table and run)',
                $changeTableCount + $activityTableCount, $retentionDays, $changeTableCount, $activityTableCount,
                static::MAX_ACCESS_EVENT_PURGE_BATCHES * static::BATCH_SIZE
            )];
        }
        $deletedChangeEventCount = 0;
        $deletedActivityEventCount = 0;
        for ($batchIndex = 0; $batchIndex < static::MAX_ACCESS_EVENT_PURGE_BATCHES; $batchIndex++) {
            $driveChangeEventIds = $driveChangesService->findAccessEventIdsCreatedBefore($createdBefore, static::BATCH_SIZE);
            if ($driveChangeEventIds === []) {
                break;
            }
            $driveActivityEventsService->deleteContextsOfChangeEvents($driveChangeEventIds);
            $deletedChangeEventCount += $driveChangesService->deleteAccessEventsByIds($driveChangeEventIds);
        }
        for ($batchIndex = 0; $batchIndex < static::MAX_ACCESS_EVENT_PURGE_BATCHES; $batchIndex++) {
            $driveActivityEventIds = $driveActivityEventsService->findAccessEventIdsCreatedBefore($createdBefore, static::BATCH_SIZE);
            if ($driveActivityEventIds === []) {
                break;
            }
            $deletedActivityEventCount += $driveActivityEventsService->deleteAccessEventsByIds($driveActivityEventIds);
        }
        if ($deletedChangeEventCount + $deletedActivityEventCount === 0) {
            return [];
        }
        return [sprintf(
            'deleted %d access event(s) older than %d days (%d in the change feed, %d in the activity table)',
            $deletedChangeEventCount + $deletedActivityEventCount, $retentionDays, $deletedChangeEventCount, $deletedActivityEventCount
        )];
    }

    /**
     * Marks as system nodes what lies in a system folder but is not marked: a root folder whose name is configured in
     * `systemFolders` (`work`, `.agent`) and everything below it, made before the name was configured, by the 0.9 drive
     * or moved in under another name. Only ever sets `isSystem` (hides, never reveals an unscanned file); connected
     * drives (`externalDrive`) are left out. Idempotent: a second run finds nothing.
     *
     * @return string[]
     */
    public function markUnmarkedSystemFolderNodes(bool $isDryRun): array
    {
        $resultLines = [];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        foreach (DriveSystemFolderSettingsList::fromConfig()->getElements() as $driveSystemFolderSettings) {
            $subtreeSql = static::buildSystemFolderSubtreeSql();
            $parameters = [
                'systemFolderName' => $driveSystemFolderSettings->name,
                'folderNodeType' => DriveNode::NODE_TYPE_FOLDER,
                'externalSpaceKind' => DriveSpace::EXTERNAL_SPACE_KIND,
            ];
            $nodeTableName = DBDriveNodeModel::getTableName();
            $markedRows = $isDryRun
                ? $connection->fetchAllAssociative(
                    $subtreeSql . ' SELECT "node"."id", "node"."driveSpaceId" FROM "' . $nodeTableName . '" "node" JOIN "subtree" ON "node"."id" = "subtree"."id" WHERE "node"."isSystem" = FALSE',
                    $parameters
                )
                : $connection->fetchAllAssociative(
                    $subtreeSql . ' UPDATE "' . $nodeTableName . '" "node" SET "isSystem" = TRUE FROM "subtree" WHERE "node"."id" = "subtree"."id" AND "node"."isSystem" = FALSE RETURNING "node"."id", "node"."driveSpaceId"',
                    $parameters
                );
            if ($markedRows === []) {
                continue;
            }
            $spaceIds = array_values(array_unique(array_map(static fn(array $markedRow): int => (int)$markedRow['driveSpaceId'], $markedRows)));
            sort($spaceIds);
            $resultLines[] = sprintf(
                '%s %d node(s) in the system folder "%s" as system nodes (spaces %s)',
                $isDryRun ? 'would mark' : 'marked',
                count($markedRows),
                $driveSystemFolderSettings->name,
                implode(', ', $spaceIds)
            );
        }
        if ($resultLines !== [] && !$isDryRun) {
            DoctrineEntityRegistry::getInstance()->forgetSetsOfRepoClass(DBDriveNodes::class);
        }
        return $resultLines;
    }

    /**
     * `WITH RECURSIVE "subtree"`: every node (live or trashed) of the root folders named `:systemFolderName` (node type
     * `:folderNodeType`, a child of a space's root) and the folders themselves, outside the spaces of kind
     * `:externalSpaceKind`
     */
    public static function buildSystemFolderSubtreeSql(): string
    {
        $nodeTableName = DBDriveNodeModel::getTableName();
        $spaceTableName = DBDriveSpaceModel::getTableName();
        return 'WITH RECURSIVE "subtree" AS (
                SELECT "folder"."id" FROM "' . $nodeTableName . '" "folder"
                    JOIN "' . $nodeTableName . '" "root" ON "root"."id" = "folder"."parentNodeId" AND "root"."parentNodeId" IS NULL
                    JOIN "' . $spaceTableName . '" "space" ON "space"."id" = "folder"."driveSpaceId"
                    WHERE "folder"."name" = :systemFolderName AND "folder"."nodeType" = :folderNodeType AND "space"."spaceKind" <> :externalSpaceKind
                UNION ALL
                SELECT "child"."id" FROM "' . $nodeTableName . '" "child" JOIN "subtree" ON "child"."parentNodeId" = "subtree"."id"
            )';
    }

    /**
     * Trashes the files of each system folder unchanged for longer than THAT folder's `expiryDays` (`work/` 7 days);
     * a folder whose `expiryDays` is null (`.agent/`) keeps its files. Only marked system files below a root folder of
     * a configured name are trashed (at most {@see BATCH_SIZE} per folder and run); a system file elsewhere, e.g. below
     * a folder no longer configured, stays.
     *
     * @return string[]
     */
    public function expireSystemFolderFiles(bool $isDryRun): array
    {
        $resultLines = [];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $nodeTableName = DBDriveNodeModel::getTableName();
        foreach (DriveSystemFolderSettingsList::fromConfig()->getElements() as $driveSystemFolderSettings) {
            $expiryDays = $driveSystemFolderSettings->expiryDays;
            if ($expiryDays === null) {
                continue;
            }
            $expiredNodeIds = $connection->fetchFirstColumn(
                static::buildSystemFolderSubtreeSql()
                . ' SELECT "node"."id" FROM "' . $nodeTableName . '" "node" JOIN "subtree" ON "node"."id" = "subtree"."id"
                    WHERE "node"."isSystem" = TRUE AND "node"."nodeType" = :fileNodeType AND "node"."trashedAt" IS NULL
                    AND COALESCE("node"."updated", "node"."created") < :expiredBefore
                    ORDER BY "node"."id" LIMIT ' . self::BATCH_SIZE,
                [
                    'systemFolderName' => $driveSystemFolderSettings->name,
                    'folderNodeType' => DriveNode::NODE_TYPE_FOLDER,
                    'externalSpaceKind' => DriveSpace::EXTERNAL_SPACE_KIND,
                    'fileNodeType' => DriveNode::NODE_TYPE_FILE,
                    'expiredBefore' => DateTime::fromTimestamp(time() - max(0, $expiryDays) * 86400)->format('Y-m-d H:i:s'),
                ]
            );
            if ($expiredNodeIds === []) {
                continue;
            }
            $repoClass = new DBDriveNodes();
            $queryBuilder = $repoClass::createQueryBuilder(true);
            $alias = $repoClass::getBaseModelAlias();
            $queryBuilder->andWhere("{$alias}.id IN (:expiredNodeIds)")
                ->setParameter('expiredNodeIds', array_map('intval', $expiredNodeIds))
                ->orderBy("{$alias}.id", 'ASC');
            $expiredNodes = $repoClass->find($queryBuilder, false);
            foreach (($expiredNodes instanceof DriveNodes ? $expiredNodes->getElements() : []) as $expiredNode) {
                $resultLines[] = sprintf(
                    '%s system file %d of space %d in "%s" (unchanged for %d days)',
                    $isDryRun ? 'would trash' : 'trashed',
                    (int)$expiredNode->id,
                    (int)$expiredNode->driveSpaceId,
                    $driveSystemFolderSettings->name,
                    $expiryDays
                );
                if (!$isDryRun) {
                    $this->getDriveNodesService()->trashNode($expiredNode);
                }
            }
        }
        return $resultLines;
    }

    /**
     * Deletes trashed nodes past their space's trash retention, with their versions.
     *
     * @return string[]
     */
    public function purgeExpiredTrash(bool $isDryRun): array
    {
        $resultLines = [];
        foreach ($this->findSpaces()->getElements() as $driveSpace) {
            $repoClass = new DBDriveNodes();
            $queryBuilder = $repoClass::createQueryBuilder(true);
            $alias = $repoClass::getBaseModelAlias();
            $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
                ->andWhere("{$alias}.trashedAt < :trashedBefore")
                ->setParameter('driveSpaceId', (int)$driveSpace->id)
                ->setParameter('trashedBefore', DateTime::fromTimestamp(time() - $driveSpace->getTrashRetentionDays() * 86400)->format('Y-m-d H:i:s'))
                ->setMaxResults(self::BATCH_SIZE);
            $trashedNodes = $repoClass->find($queryBuilder, false);
            foreach (($trashedNodes instanceof DriveNodes ? $trashedNodes->getElements() : []) as $trashedNode) {
                $resultLines[] = sprintf('%s trashed node %d of space %d', $isDryRun ? 'would purge' : 'purged', (int)$trashedNode->id, (int)$driveSpace->id);
                if (!$isDryRun) {
                    $purgedCounts = new DriveNodeCounts();
                    $this->purgeNode($trashedNode, $purgedCounts);
                }
            }
            $trashedBefore = DateTime::fromTimestamp(time() - $driveSpace->getTrashRetentionDays() * 86400);
            foreach ($this->findTrashedVersionsOfSpace($driveSpace, self::BATCH_SIZE, $trashedBefore)->getElements() as $trashedVersion) {
                $resultLines[] = sprintf('%s trashed version %d of node %d of space %d', $isDryRun ? 'would purge' : 'purged', (int)$trashedVersion->id, (int)$trashedVersion->driveNodeId, (int)$driveSpace->id);
                if (!$isDryRun) {
                    $this->purgeTrashedVersion($trashedVersion);
                }
            }
        }
        return $resultLines;
    }

    /**
     * Deletes versions that are neither among the newest kept ones nor younger than the retention, never the current
     * or the newest version of a file.
     *
     * @return string[]
     */
    public function purgeVersionsBeyondRetention(bool $isDryRun): array
    {
        $resultLines = [];
        foreach ($this->findSpaces()->getElements() as $driveSpace) {
            $repoClass = new DBDriveFileVersions();
            $queryBuilder = $repoClass::createQueryBuilder(true);
            $alias = $repoClass::getBaseModelAlias();
            $nodeModel = DBDriveNode::BASE_ORM_MODEL;
            // a version in the trash on its own is left to the trash retention (purgeExpiredTrash)
            $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
                ->andWhere("{$alias}.trashedAt IS NULL")
                ->andWhere("{$alias}.created < :createdBefore")
                ->andWhere("{$alias}.versionNumber + :keptVersions <= (SELECT MAX(retentionNode.versionNumber) FROM {$nodeModel} retentionNode WHERE retentionNode.id = {$alias}.driveNodeId)")
                ->andWhere("{$alias}.id NOT IN (SELECT COALESCE(currentNode.currentVersionId, 0) FROM {$nodeModel} currentNode WHERE currentNode.id = {$alias}.driveNodeId)")
                ->setParameter('driveSpaceId', (int)$driveSpace->id)
                ->setParameter('createdBefore', DateTime::fromTimestamp(time() - $driveSpace->getVersionRetentionDays() * 86400)->format('Y-m-d H:i:s'))
                ->setParameter('keptVersions', max(1, $driveSpace->getKeptVersionCount()))
                ->setMaxResults(self::BATCH_SIZE);
            $expiredVersions = $repoClass->find($queryBuilder, false);
            foreach (($expiredVersions instanceof DriveFileVersions ? $expiredVersions->getElements() : []) as $expiredVersion) {
                $resultLines[] = sprintf('%s version %d of node %d', $isDryRun ? 'would purge' : 'purged', (int)$expiredVersion->id, (int)$expiredVersion->driveNodeId);
                if (!$isDryRun) {
                    $this->purgeVersion($expiredVersion);
                }
            }
        }
        return $resultLines;
    }

    /**
     * Puts blobs that were stored BLOCKED although their scan only failed (rc.1) back on the retry path, so the next
     * step ({@see rescanFailedScans()}) scans them again and releases their versions when clean. Idempotent: once
     * repaired, nothing matches any more. Answers one line per blob and a count.
     *
     * @return string[]
     */
    public function repairScanFailuresStoredAsBlocked(bool $isDryRun): array
    {
        $resultLines = [];
        $repairedCount = 0;
        foreach ($this->getDriveBlobsService()->findBlobsBlockedByFailedScan(self::BATCH_SIZE)->getElements() as $blockedBlob) {
            if ($isDryRun) {
                $resultLines[] = sprintf('would put blob %d of space %d back to the scan (stored BLOCKED, but its scan failed)', (int)$blockedBlob->id, (int)$blockedBlob->driveSpaceId);
                $repairedCount++;
                continue;
            }
            if ($this->getDriveBlobsService()->markBlockedScanFailureForRescan($blockedBlob)) {
                $resultLines[] = sprintf('put blob %d of space %d back to the scan (stored BLOCKED, but its scan failed)', (int)$blockedBlob->id, (int)$blockedBlob->driveSpaceId);
                $repairedCount++;
            }
        }
        if ($repairedCount > 0) {
            $resultLines[] = sprintf('%s %d blob(s) stored BLOCKED after a failed scan', $isDryRun ? 'would repair' : 'repaired', $repairedCount);
        }
        return $resultLines;
    }

    /**
     * The scan-limit part of the maintenance at once (`app:drive:scan:rescan-blocked-by-scan-limit`): blobs blocked
     * only for their size go back on the scan path once the limit allows them ({@see rescanBlobsBlockedByScanLimit()}),
     * then every failed scan is dispatched again ({@see rescanFailedScans()}), so the raised limit applies without
     * waiting for the next `app:drive:maintain` round. Rights lifted as in {@see runMaintenance()}.
     *
     * @return string[]
     */
    public function rescanBlobsBlockedByScanLimitNow(bool $isDryRun = false): array
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            return [
                ...$this->rescanBlobsBlockedByScanLimit($isDryRun),
                ...$this->rescanFailedScans($isDryRun),
            ];
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    /**
     * Puts blobs that were blocked only because they were above the scanner's limit back on the scan path once the
     * limit allows them (`stateReasonCode` SCAN_TOO_LARGE, size at most the current limit, `scanLimitBytes` lower or
     * unknown: an unknown limit counts as raised). The next step ({@see rescanFailedScans()}) scans them; a finding
     * (SCAN_INFECTED) never matches. Answers one line per blob and a count.
     *
     * @return string[]
     */
    public function rescanBlobsBlockedByScanLimit(bool $isDryRun): array
    {
        // the limit clamd takes now (a raised StreamMaxLength), not the one this process probed before
        $configuredScanner = $this->getDriveBlobsService()->getDriveMalwareScannersService()->findConfiguredScanner();
        if ($configuredScanner instanceof ClamdDriveMalwareScannerService) {
            $configuredScanner->probeClamdStreamMaxLengthIfDue();
        }
        $maxScannableBytes = $this->getDriveBlobsService()->getDriveMalwareScannersService()->findMaxScannableFileBytes();
        if ($maxScannableBytes === null) {
            return [];
        }
        $resultLines = [];
        $movedCount = 0;
        // the query already keeps only blobs the current limit allows and whose limit was lower or unknown
        foreach ($this->getDriveBlobsService()->findBlobsBlockedByScanLimit($maxScannableBytes, self::BATCH_SIZE)->getElements() as $blockedBlob) {
            $limitWhenBlocked = $blockedBlob->scanLimitBytes ?? null;
            $line = sprintf(
                'blob %d of space %d back to the scan (%d bytes, blocked above the scan limit %s, the limit is now %d)',
                (int)$blockedBlob->id,
                (int)$blockedBlob->driveSpaceId,
                (int)$blockedBlob->sizeBytes,
                $limitWhenBlocked !== null ? (string)$limitWhenBlocked : 'unknown',
                $maxScannableBytes
            );
            if ($isDryRun) {
                $resultLines[] = 'would put ' . $line;
                $movedCount++;
                continue;
            }
            if ($this->getDriveBlobsService()->markScanLimitBlockForRescan($blockedBlob)) {
                $resultLines[] = 'put ' . $line;
                $movedCount++;
            }
        }
        if ($movedCount > 0) {
            $resultLines[] = sprintf('%s %d blob(s) blocked above the scan limit back to the scan', $isDryRun ? 'would put' : 'put', $movedCount);
        }
        return $resultLines;
    }

    /**
     * Scans blobs again whose scan failed (scanner missing, no signatures): one ingest message per version of such a
     * blob to the transport `drive_ingest` ({@see dispatchIngestOfVersions()}); the worker scans and releases (or
     * blocks). No scan runs in the maintenance process. A failed blob without a version (an EXTERNAL space's blob of
     * K9-K11) gets its blob ingest again ({@see DriveBlobsService::dispatchIngestOfBlobWithoutVersion()}, once while
     * one waits).
     *
     * @return string[]
     */
    public function rescanFailedScans(bool $isDryRun): array
    {
        $failedBlobs = $this->getDriveBlobsService()->findBlobsWithFailedScan(self::BATCH_SIZE);
        $versionsToRescan = new DriveFileVersions();
        $resultLines = [];
        $nowTimestamp = time();
        $lostMessageHours = DriveBlobsService::findIngestLostMessageHours();
        foreach ($failedBlobs->getElements() as $failedBlob) {
            // the query leaves them out already; kept here for blobs read before their message was dispatched
            if ($failedBlob->hasPendingIngestMessage($nowTimestamp, $lostMessageHours)) {
                continue;
            }
            $versionsOfBlob = $this->getDriveVersionsService()->findVersionsOfBlob($failedBlob);
            if ($versionsOfBlob->count() === 0) {
                if ($isDryRun) {
                    $resultLines[] = sprintf('would dispatch the ingest of blob %d of space %d (no version): scan again (its scan failed)', (int)$failedBlob->id, (int)$failedBlob->driveSpaceId);
                    continue;
                }
                try {
                    $isDispatched = $this->getDriveBlobsService()->dispatchIngestOfBlobWithoutVersion((int)$failedBlob->id);
                    $resultLines[] = sprintf($isDispatched ? 'dispatched the ingest of blob %d of space %d (no version): scan again (its scan failed)' : 'the ingest of blob %d of space %d (no version) is already queued', (int)$failedBlob->id, (int)$failedBlob->driveSpaceId);
                } catch (Throwable $throwable) {
                    $resultLines[] = sprintf('the ingest of blob %d could not be dispatched: %s', (int)$failedBlob->id, $throwable->getMessage());
                }
                continue;
            }
            foreach ($versionsOfBlob->getElements() as $versionOfBlob) {
                $versionsToRescan->add($versionOfBlob);
            }
        }
        return [...$resultLines, ...$this->dispatchIngestOfVersions($versionsToRescan, 'scan again (its scan failed)', $isDryRun)];
    }

    /**
     * Scans what an earlier version released without a scan and a person can read: RELEASED blobs without a scan
     * record (`scanLimitBytes` null, {@see DriveBlobsService::buildRecordedScanCondition()}) that at least one live node
     * shows outside a system folder without `scan` (an ordinary folder, `.agent/`, a folder removed from
     * `systemFolders`). The leftovers of 0.4.0 and older: `work/` blobs shared with an ordinary folder by the dedup, and
     * blobs ingested before the scanner's limit was recorded. Each goes back to PENDING (compare and set; served as scan
     * pending meanwhile, like after a move out of `work/`) and its ingest with the scan is sent as a bulk ingest
     * (`drive_ingest_bulk` when `bulkIngestTransport` is on). At most {@see MAX_UNRECORDED_BLOB_SCANS_PER_RUN} per run, oldest first; the
     * scan records the limit, so a second run finds nothing more (idempotent). Skipped with the scanner `none`
     * (development: nothing is scanned) and with a scanner that announces no limit (its scans would record nothing and
     * every run would scan the same blobs again). `--dryRun` lists the blobs.
     *
     * @return string[]
     */
    public function scanReleasedBlobsWithoutScanRecord(bool $isDryRun): array
    {
        $driveBlobsService = $this->getDriveBlobsService();
        if ($driveBlobsService->isScanSwitchedOff() || $driveBlobsService->getDriveMalwareScannersService()->findMaxScannableFileBytes() === null) {
            return [];
        }
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $nodeTableName = DBDriveNodeModel::getTableName();
        $blobTableName = DBDriveBlobModel::getTableName();
        $versionTableName = DBDriveFileVersionModel::getTableName();
        $unscannedFolderNames = [];
        foreach (DriveSystemFolderSettingsList::fromConfig()->getElements() as $driveSystemFolderSettings) {
            if (!$driveSystemFolderSettings->scan) {
                $unscannedFolderNames[] = $driveSystemFolderSettings->name;
            }
        }
        $parameters = ['releasedState' => DriveBlob::STATE_RELEASED, 'maxBlobs' => self::MAX_UNRECORDED_BLOB_SCANS_PER_RUN];
        $types = ['maxBlobs' => ParameterType::INTEGER];
        $unscannedSubtreeSql = '';
        $outsideUnscannedFolderCondition = 'TRUE';
        if ($unscannedFolderNames !== []) {
            // every node below a root folder of a system folder without `scan` (`work/`): there a release without a scan is allowed
            $unscannedSubtreeSql = 'WITH RECURSIVE "unscannedSubtree" AS (
                    SELECT "folder"."id" FROM "' . $nodeTableName . '" "folder"
                        JOIN "' . $nodeTableName . '" "root" ON "root"."id" = "folder"."parentNodeId" AND "root"."parentNodeId" IS NULL
                        WHERE "folder"."name" IN (:unscannedFolderNames) AND "folder"."nodeType" = :folderNodeType
                    UNION ALL
                    SELECT "child"."id" FROM "' . $nodeTableName . '" "child" JOIN "unscannedSubtree" ON "child"."parentNodeId" = "unscannedSubtree"."id"
                ) ';
            $outsideUnscannedFolderCondition = '("node"."isSystem" = FALSE OR NOT EXISTS (SELECT 1 FROM "unscannedSubtree" WHERE "unscannedSubtree"."id" = "node"."id"))';
            $parameters['unscannedFolderNames'] = $unscannedFolderNames;
            $parameters['folderNodeType'] = DriveNode::NODE_TYPE_FOLDER;
            $types['unscannedFolderNames'] = ArrayParameterType::STRING;
        }
        $rows = $connection->fetchAllAssociative(
            $unscannedSubtreeSql . 'SELECT "blob"."id" AS "driveBlobId", "blob"."driveSpaceId", MIN("version"."id") AS "driveFileVersionId"
             FROM "' . $blobTableName . '" "blob"
                JOIN "' . $versionTableName . '" "version" ON "version"."driveBlobId" = "blob"."id" AND "version"."trashedAt" IS NULL
                JOIN "' . $nodeTableName . '" "node" ON "node"."id" = "version"."driveNodeId" AND "node"."trashedAt" IS NULL
             WHERE "blob"."state" = :releasedState AND NOT (' . $driveBlobsService->buildRecordedVerdictCondition('blob') . ')
                AND ' . $outsideUnscannedFolderCondition . '
             GROUP BY "blob"."id", "blob"."driveSpaceId"
             ORDER BY "blob"."id" ASC
             LIMIT :maxBlobs',
            $parameters,
            $types
        );
        if ($rows === []) {
            return [];
        }
        $resultLines = [];
        $versionIdsToScan = [];
        foreach ($rows as $row) {
            $driveBlobId = (int)$row['driveBlobId'];
            $line = sprintf('blob %d of space %d back into the scan (released without a scan record, shown outside a system folder without the scan)', $driveBlobId, (int)$row['driveSpaceId']);
            if ($isDryRun) {
                $resultLines[] = 'would put ' . $line;
                continue;
            }
            // compare and set: a blob another process changed meanwhile is left to it; `updated` starts the wait the
            // lost-ingest pass measures
            $changedRows = $connection->executeStatement(
                'UPDATE "' . $blobTableName . '" "blob" SET "state" = :pendingState, "updated" = NOW()
                 WHERE "blob"."id" = :blobId AND "blob"."state" = :releasedState AND NOT (' . $driveBlobsService->buildRecordedVerdictCondition('blob') . ')',
                ['pendingState' => DriveBlob::STATE_PENDING, 'releasedState' => DriveBlob::STATE_RELEASED, 'blobId' => $driveBlobId]
            );
            if ($changedRows !== 1) {
                continue;
            }
            DoctrineEntityRegistry::getInstance()->forgetEntity(DBDriveBlob::class, $driveBlobId);
            $resultLines[] = 'put ' . $line;
            $versionIdsToScan[] = (int)$row['driveFileVersionId'];
        }
        $resultLines[] = sprintf('%s %d released blob(s) without a scan record back into the scan (at most %d per run)', $isDryRun ? 'would put' : 'put', $isDryRun ? count($rows) : count($versionIdsToScan), self::MAX_UNRECORDED_BLOB_SCANS_PER_RUN);
        if ($versionIdsToScan === []) {
            return $resultLines;
        }
        // the compare and set above guards against a second send: no dispatch lock; a failed send leaves the blob
        // PENDING for the lost-ingest pass ({@see reingestStaleVersions()})
        $failedCount = 0;
        foreach ($versionIdsToScan as $driveFileVersionId) {
            try {
                $driveFileVersion = $this->getDriveVersionsService()->find($driveFileVersionId, false);
                if ($driveFileVersion instanceof DriveFileVersion) {
                    $this->getDriveVersionsService()->ingestVersion($driveFileVersion, true, null, true, true);
                }
            } catch (Throwable $throwable) {
                $resultLines[] = sprintf('the ingest of version %d could not be dispatched (left to the lost-ingest pass): %s', $driveFileVersionId, $throwable->getMessage());
                $failedCount++;
            }
        }
        $resultLines[] = sprintf(
            'dispatched %d ingest message(s) with the scan to %s, %d failed',
            count($versionIdsToScan) - $failedCount,
            DriveIngestVersionMessage::findBulkTransportName() ?? DriveIngestVersionHandler::TRANSPORT,
            $failedCount
        );
        return $resultLines;
    }

    /**
     * Redoes the ingest of versions whose blob still waits (PENDING or STAGED) longer than `staleIngestMinutes`: a worker
     * run that was lost (retries exhausted, a crash). One ingest message per version to the transport `drive_ingest`
     * ({@see dispatchIngestOfVersions()}), never the ingest in this process. The age is the blob's last change, or its
     * creation when no change was stamped (partial writes leave `updated` empty); a second ingest is harmless. A blob
     * whose last ingest message was not handled yet is left out until `ingestLostMessageHours` (lost message).
     *
     * @return string[]
     */
    public function reingestStaleVersions(bool $isDryRun): array
    {
        $staleMinutes = max(1, (int)(DriveServerSettings::get('settings.staleIngestMinutes') ?? 15));
        $repoClass = new DBDriveFileVersions();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $blobModel = DBDriveBlob::BASE_ORM_MODEL;
        // a blob whose last ingest message still waits is not sent again (DriveBlob::hasPendingIngestMessage()): a backlog
        // longer than the dispatch lock would otherwise grow by one message per version and maintenance run
        $queryBuilder->andWhere("{$alias}.driveBlobId IN (SELECT staleBlob.id FROM {$blobModel} staleBlob WHERE staleBlob.state IN (:waitingStates) AND COALESCE(staleBlob.updated, staleBlob.created) < :staleBefore AND (staleBlob.ingestDispatchedAt IS NULL OR staleBlob.ingestHandledAt >= staleBlob.ingestDispatchedAt OR staleBlob.ingestDispatchedAt < :ingestLostBefore))")
            ->setParameter('waitingStates', [DriveBlob::STATE_PENDING, DriveBlob::STATE_STAGED])
            ->setParameter('staleBefore', DateTime::fromTimestamp(time() - $staleMinutes * 60)->format('Y-m-d H:i:s'))
            ->setParameter('ingestLostBefore', DateTime::fromTimestamp(time() - DriveBlobsService::findIngestLostMessageHours() * 3600)->format('Y-m-d H:i:s'))
            ->orderBy("{$alias}.id", 'ASC')
            ->setMaxResults(self::BATCH_SIZE);
        $staleVersions = $repoClass->find($queryBuilder, false);
        return $this->dispatchIngestOfVersions(
            $staleVersions instanceof DriveFileVersions ? $staleVersions : new DriveFileVersions(),
            sprintf('ingest again (waiting over %d minutes)', $staleMinutes),
            $isDryRun
        );
    }

    /**
     * Dispatches one {@see DriveIngestVersionMessage} per version to the transport `drive_ingest` (hash, scan, dedup,
     * release run in its worker), as a bulk ingest: with `bulkIngestTransport` on it waits on `drive_ingest_bulk`, never in
     * front of a person's upload. A version dispatched by an earlier run within `ingestDispatchLockMinutes` (default 60)
     * is not dispatched again (a cache lock per version that expires on its own: a lost message is dispatched again
     * after it); a cache without locks, or one that refuses every lock (APCu switched off for the CLI or full), dispatches
     * every time (a second ingest is harmless). A failing dispatch is reported, releases its lock and does not stop the
     * batch. A host that routes the message synchronously runs the ingest here, in this process (correct, but the scan's
     * memory then counts against the maintenance process).
     * Answers one line per version and a count.
     *
     * @return string[]
     */
    public function dispatchIngestOfVersions(DriveFileVersions $driveFileVersions, string $reason, bool $isDryRun): array
    {
        $lockSeconds = 60 * max(1, (int)(DriveServerSettings::get('settings.ingestDispatchLockMinutes') ?? 60));
        $resultLines = [];
        $dispatchedCount = 0;
        $alreadyQueuedCount = 0;
        $failedCount = 0;
        foreach ($driveFileVersions->getElements() as $driveFileVersion) {
            $versionId = (int)$driveFileVersion->id;
            if ($isDryRun) {
                $resultLines[] = sprintf('would dispatch the ingest of version %d of node %d: %s', $versionId, (int)$driveFileVersion->driveNodeId, $reason);
                $dispatchedCount++;
                continue;
            }
            $lockToken = $this->acquireIngestDispatchLock($versionId, $lockSeconds);
            if ($lockToken === false) {
                $alreadyQueuedCount++;
                continue;
            }
            try {
                $driveNode = $this->getDriveNodesService()->find((int)$driveFileVersion->driveNodeId, false);
                // the scan is decided again when the ingest runs (DriveVersionsService::ingestAndReleaseVersion())
                $this->getDriveVersionsService()->ingestVersion($driveFileVersion, $this->getDriveNodesService()->isContentScannedAt($driveNode instanceof DriveNode ? $driveNode : null), null, true, true);
                $resultLines[] = sprintf('dispatched the ingest of version %d of node %d: %s', $versionId, (int)$driveFileVersion->driveNodeId, $reason);
                $dispatchedCount++;
            } catch (Throwable $throwable) {
                $this->releaseIngestDispatchLock($versionId, $lockToken);
                $resultLines[] = sprintf('the ingest of version %d could not be dispatched: %s', $versionId, $throwable->getMessage());
                $failedCount++;
            }
        }
        if ($dispatchedCount + $alreadyQueuedCount + $failedCount > 0) {
            $resultLines[] = sprintf(
                '%s %d ingest message(s) to %s (%s), %d already queued, %d failed',
                $isDryRun ? 'would dispatch' : 'dispatched',
                $dispatchedCount,
                DriveIngestVersionMessage::findBulkTransportName() ?? DriveIngestVersionHandler::TRANSPORT,
                $reason,
                $alreadyQueuedCount,
                $failedCount
            );
        }
        return $resultLines;
    }

    /**
     * The dispatch lock of one version's ingest: its token, null when the cache has no locks (dispatch anyway), false
     * when an earlier run dispatched it within the lock's lifetime. A refused lock counts as held only when the cache
     * takes a fresh lock ({@see canCacheHoldLocks()}): a cache that refuses every lock (APCu loaded but switched off for
     * the CLI, `apc.enable_cli=0`, PHP's default) would otherwise report every version as already queued and leave its
     * blob waiting for ever.
     */
    protected function acquireIngestDispatchLock(int $driveFileVersionId, int $lockSeconds): string|false|null
    {
        try {
            $lockToken = $this->getIngestDispatchLockCache()->acquireLock(static::buildIngestDispatchLockKey($driveFileVersionId), $lockSeconds);
        } catch (Throwable) {
            return null;
        }
        if ($lockToken !== null) {
            return $lockToken;
        }
        return $this->canCacheHoldLocks() ? false : null;
    }

    /**
     * Whether the cache takes a lock at all: a probe lock under a key nobody else uses, released right away. False when
     * it refuses the probe or throws.
     */
    protected function canCacheHoldLocks(): bool
    {
        $probeKey = self::INGEST_DISPATCH_LOCK_PREFIX . static::buildScopeKeyPart() . 'probe.' . bin2hex(random_bytes(8));
        try {
            $cache = $this->getIngestDispatchLockCache();
            $probeToken = $cache->acquireLock($probeKey, 1);
            if ($probeToken === null) {
                return false;
            }
            $cache->releaseLock($probeKey, $probeToken);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The dispatch lock key of one version: {@see INGEST_DISPATCH_LOCK_PREFIX}, the active database scope's key part
     * ({@see buildScopeKeyPart()}) and the version id. Without an active scope the key is unchanged; a version id of one
     * tenant never blocks the same id of another (tenants are separated by the key, never by clearing the cache).
     */
    public static function buildIngestDispatchLockKey(int $driveFileVersionId): string
    {
        return self::INGEST_DISPATCH_LOCK_PREFIX . static::buildScopeKeyPart() . $driveFileVersionId;
    }

    /**
     * The active database scope in a cache key: `''` without a scope (keys unchanged), else 16 hex characters of the
     * scope ({@see EntityManagerFactory::getActiveScopeCacheKeyPrefix()}, hashed: it holds `@` and `|`, which PSR-6
     * reserves) and `_`; multi-tenant 16 hex characters of {@see DriveTenantContextService::buildCacheKey()} (tenant
     * and database identity, the same for every generation).
     */
    public static function buildScopeKeyPart(): string
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        if ($driveTenantContextService->isMultiTenantMode()) {
            // multi-tenant: the tenant and its database identity, not its generation (a lock survives a change of
            // the entry); without a tenant it fails closed (a key shared by every tenant, I5)
            return substr(sha1($driveTenantContextService->buildCacheKey('')), 0, 16) . '_';
        }
        $activeScopeCacheKeyPrefix = EntityManagerFactory::getActiveScopeCacheKeyPrefix();
        return $activeScopeCacheKeyPrefix === '' ? '' : substr(sha1($activeScopeCacheKeyPrefix), 0, 16) . '_';
    }

    /** The cache that holds the dispatch locks: the default cache group */
    protected function getIngestDispatchLockCache(): Cache
    {
        return Cache::instance();
    }

    protected function releaseIngestDispatchLock(int $driveFileVersionId, ?string $lockToken): void
    {
        if ($lockToken === null) {
            return;
        }
        try {
            $this->getIngestDispatchLockCache()->releaseLock(static::buildIngestDispatchLockKey($driveFileVersionId), $lockToken);
        } catch (Throwable) {
        }
    }

    /**
     * Removes blobs nothing needs: unfinished uploads and staged blobs past their expiry that no entry and no version
     * references, and blobs marked for purge; of one space when `$driveSpaceId` is given.
     *
     * @return string[]
     */
    public function sweepBlobs(bool $isDryRun, ?int $driveSpaceId = null): array
    {
        $repoClass = new DBDriveBlobs();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        if ($driveSpaceId !== null) {
            $queryBuilder->andWhere("{$alias}.driveSpaceId = :sweptDriveSpaceId")->setParameter('sweptDriveSpaceId', $driveSpaceId);
        }
        $versionModel = DBDriveFileVersion::BASE_ORM_MODEL;
        $entryModel = DBDriveWorkingCopyEntry::BASE_ORM_MODEL;
        $queryBuilder->andWhere("({$alias}.state = :purgingState OR ({$alias}.state IN (:expiringStates) AND {$alias}.expiresAt < :now))")
            ->andWhere("{$alias}.id NOT IN (SELECT COALESCE(sweepVersion.driveBlobId, 0) FROM {$versionModel} sweepVersion WHERE sweepVersion.driveBlobId = {$alias}.id)")
            ->andWhere("{$alias}.id NOT IN (SELECT COALESCE(sweepEntry.stagedDriveBlobId, 0) FROM {$entryModel} sweepEntry WHERE sweepEntry.stagedDriveBlobId = {$alias}.id)")
            ->setParameter('purgingState', DriveBlob::STATE_PURGING)
            ->setParameter('expiringStates', [DriveBlob::STATE_UPLOADING, DriveBlob::STATE_STAGED, DriveBlob::STATE_FAILED])
            ->setParameter('now', DateTime::fromTimestamp(time())->format('Y-m-d H:i:s'))
            ->setMaxResults(self::BATCH_SIZE);
        $sweptBlobs = $repoClass->find($queryBuilder, false);
        $resultLines = [];
        foreach (($sweptBlobs instanceof DriveBlobs ? $sweptBlobs->getElements() : []) as $sweptBlob) {
            $resultLines[] = sprintf('%s blob %d (%s, %d bytes) of space %d', $isDryRun ? 'would sweep' : 'swept', (int)$sweptBlob->id, (string)$sweptBlob->state, (int)$sweptBlob->sizeBytes, (int)$sweptBlob->driveSpaceId);
            if (!$isDryRun) {
                try {
                    $this->getDriveBlobsService()->purgeBlob($sweptBlob);
                } catch (Throwable $throwable) {
                    $resultLines[] = sprintf('blob %d could not be swept: %s', (int)$sweptBlob->id, $throwable->getMessage());
                }
            }
        }
        return $resultLines;
    }

    /**
     * Removes abandoned PENDING blobs: a completed upload or a server copy whose file was never written (F5, F7, G6,
     * K15 or a space transfer answered with a conflict or broke off; the client may send F5 again with the blob for a
     * while), or an EXTERNAL blob whose K11 broke off. Such a blob holds its object and its reserved bytes, and no other
     * pass takes it (the blob sweep takes only unfinished, staged and failed blobs past their expiry; a completed
     * upload has none). Swept when it is PENDING, no version and no working-copy entry uses it, and nothing touched it
     * for `unfinishedUploadExpiryHours` ({@see DriveBlobsService::findAbandonedPendingBlobs()}), at most
     * {@see BATCH_SIZE} per run, oldest first. Each is taken `FOR UPDATE SKIP LOCKED` and checked again under the lock
     * ({@see DriveBlobsService::purgeBlob()}): a write that holds the blob right now keeps it, and a write that comes
     * after the sweep finds no blob (F5 404, a write 409 `BLOB_PURGED`, K11 409 `BLOB_PURGED`). Object (and its derived
     * objects and upload attempts) first, row last; the reserved bytes go back to the space's quota.
     *
     * @return string[]
     */
    public function sweepAbandonedPendingBlobs(bool $isDryRun): array
    {
        $driveBlobsService = $this->getDriveBlobsService();
        $abandonedBlobs = $driveBlobsService->findAbandonedPendingBlobs(self::BATCH_SIZE);
        $resultLines = [];
        $sweptCount = 0;
        $sweptBytes = 0;
        foreach ($abandonedBlobs->getElements() as $abandonedBlob) {
            if ($isDryRun) {
                $resultLines[] = sprintf('would sweep abandoned pending blob %d (%d bytes) of space %d', (int)$abandonedBlob->id, (int)$abandonedBlob->sizeBytes, (int)$abandonedBlob->driveSpaceId);
                $sweptCount++;
                $sweptBytes += (int)$abandonedBlob->sizeBytes;
                continue;
            }
            try {
                if ($driveBlobsService->purgeBlob($abandonedBlob, true)) {
                    $resultLines[] = sprintf('swept abandoned pending blob %d (%d bytes) of space %d', (int)$abandonedBlob->id, (int)$abandonedBlob->sizeBytes, (int)$abandonedBlob->driveSpaceId);
                    $sweptCount++;
                    $sweptBytes += (int)$abandonedBlob->sizeBytes;
                }
            } catch (Throwable $throwable) {
                // one blob never blocks the batch; its row stays for the next run
                $resultLines[] = sprintf('abandoned pending blob %d could not be swept: %s', (int)$abandonedBlob->id, $throwable->getMessage());
            }
        }
        if ($sweptCount > 0) {
            $resultLines[] = sprintf('%s %d abandoned pending blobs (%d bytes)', $isDryRun ? 'would sweep' : 'swept', $sweptCount, $sweptBytes);
        }
        return $resultLines;
    }

    /**
     * Deletes the single-PUT attempt objects no row points at ({@see DriveBlobsService::writeUploadContent()}): for each
     * blob whose `uploadAttemptsSweepAfter` passed (at least `unfinishedUploadExpiryHours` after its last attempt began)
     * and that is no longer UPLOADING (no attempt can start any more), the objects below its attempt prefix
     * `<space>/uploads/<blob id>-` except its own key and what is derived from it; then the mark is cleared. Lists only
     * those prefixes, never the bucket.
     *
     * @return string[]
     */
    public function sweepUploadAttempts(bool $isDryRun): array
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveBlobModel::getTableName();
        $rows = $connection->fetchAllAssociative(
            'SELECT "id", "driveSpaceId", "storageKey" FROM "' . $tableName . '"
             WHERE "uploadAttemptsSweepAfter" < NOW() AND "state" <> ? ORDER BY "id" LIMIT ' . self::BATCH_SIZE,
            [DriveBlob::STATE_UPLOADING]
        );
        $resultLines = [];
        foreach ($rows as $row) {
            try {
                $deletedKeys = $this->getDriveBlobsService()->deleteUploadAttemptObjects((int)$row['driveSpaceId'], (int)$row['id'], (string)$row['storageKey'], $isDryRun);
                foreach ($deletedKeys as $deletedKey) {
                    $resultLines[] = sprintf('%s upload attempt %s of blob %d', $isDryRun ? 'would delete' : 'deleted', $deletedKey, (int)$row['id']);
                }
                if (!$isDryRun) {
                    $connection->executeStatement(
                        'UPDATE "' . $tableName . '" SET "uploadAttemptsSweepAfter" = NULL WHERE "id" = ? AND "uploadAttemptsSweepAfter" < NOW() AND "state" <> ?',
                        [(int)$row['id'], DriveBlob::STATE_UPLOADING]
                    );
                }
            } catch (Throwable $throwable) {
                // one blob never blocks the batch
                $resultLines[] = sprintf('upload attempts of blob %d could not be swept: %s', (int)$row['id'], $throwable->getMessage());
            }
        }
        return $resultLines;
    }

    /**
     * Aborts the multipart uploads of the drive's store that were started more than `unfinishedUploadExpiryHours` ago
     * and never completed (a client that gave up, a blob swept before): their parts cost storage until they are
     * aborted. With this sweep a host needs no lifecycle rule on the bucket.
     *
     * @return string[]
     */
    public function abortUnfinishedMultipartUploads(bool $isDryRun, ?int $now = null): array
    {
        $objectStorage = $this->getDriveBlobsService()->getObjectStorage();
        if (!$objectStorage instanceof StreamingObjectStorage) {
            return [];
        }
        $expiryHours = $this->getDriveBlobsService()->getUnfinishedUploadExpiryHours();
        $abortBefore = ($now ?? time()) - 3600 * $expiryHours;
        $resultLines = [];
        foreach ($objectStorage->listMultipartUploads('', self::MAX_MULTIPART_UPLOADS_PER_SWEEP)->getElements() as $multipartUpload) {
            if ($multipartUpload->initiatedAt === null || $multipartUpload->initiatedAt->getTimestamp() >= $abortBefore) {
                continue;
            }
            $resultLines[] = sprintf('%s unfinished multipart upload of %s (started %s)', $isDryRun ? 'would abort' : 'aborted', $multipartUpload->key !== '' ? $multipartUpload->key : $multipartUpload->uploadId, $multipartUpload->initiatedAt->format('Y-m-d H:i'));
            if (!$isDryRun) {
                try {
                    $objectStorage->abortMultipartUpload($multipartUpload->key !== '' ? $multipartUpload->key : 'unknown', $multipartUpload->uploadId);
                } catch (Throwable $throwable) {
                    $resultLines[] = sprintf('multipart upload %s could not be aborted: %s', $multipartUpload->uploadId, $throwable->getMessage());
                }
            }
        }
        return $resultLines;
    }

    /**
     * Erases a space with everything in it: nodes, versions, blobs (objects deleted from the store), the feed, the
     * working copies and the space row. Without rights (an operator or a harness decided it).
     *
     * @return string[]
     */
    public function eraseSpace(DriveSpace $driveSpace): array
    {
        $driveSpaceId = (int)$driveSpace->id;
        DriveOperationsService::extendLeaseOfCurrentOperation();
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $erasedNodeIds = array_values(array_map('intval', DBDriveNode::createQueryBuilder()
                ->select('erasedNode.id')->from(DBDriveNode::BASE_ORM_MODEL, 'erasedNode')
                ->where('erasedNode.driveSpaceId = :driveSpaceId')->setParameter('driveSpaceId', $driveSpaceId)
                ->getQuery()->getSingleColumnResult()));
            $blobRepoClass = new DBDriveBlobs();
            $queryBuilder = $blobRepoClass::createQueryBuilder(true);
            $alias = $blobRepoClass::getBaseModelAlias();
            $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")->setParameter('driveSpaceId', $driveSpaceId);
            $driveBlobs = $blobRepoClass->find($queryBuilder, false);
            $objectStorage = $this->getDriveBlobsService()->getObjectStorage();
            $storageKeys = [];
            $multipartUploads = [];
            foreach (($driveBlobs instanceof DriveBlobs ? $driveBlobs->getElements() : []) as $driveBlob) {
                if ($driveBlob->multipartUploadId !== null) {
                    $multipartUploads[(string)$driveBlob->storageKey] = (string)$driveBlob->multipartUploadId;
                }
                $storageKeys[] = (string)$driveBlob->storageKey;
            }
            $lastChangeSeq = (int)($driveSpace->changeSeq ?? 0);
            // the rows, the scope keys and the SPACE_ERASED event in one transaction; the event stays after the rows
            /** @var DriveTransactionsService $driveTransactionsService */
            $driveTransactionsService = DDDService::instance()->getService(DriveTransactionsService::class);
            $driveTransactionsService->runInTransaction($this->deleteRowsOfSpace(...), $driveSpace, $erasedNodeIds, $lastChangeSeq);
            DriveOperationsService::extendLeaseOfCurrentOperation();
            // the objects after the outermost commit (values taken now): a rolled back transaction leaves every object
            $this->getDriveBlobsService()->getDriveAfterCommitService()->runAfterCommit(static::deleteObjectsOfErasedSpace(...), $objectStorage, $multipartUploads, $storageKeys, $driveSpaceId);
            // and what lies next to each blob: previews, renditions, the content index's text and vectors
            $this->getDriveBlobsService()->getDriveAfterCommitService()->runAfterCommit($this->deleteDerivedObjectsOfErasedSpace(...), $driveBlobs instanceof DriveBlobs ? $driveBlobs : new DriveBlobs());
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return [sprintf('erased drive space %d (%d objects)', $driveSpaceId, count($storageKeys ?? []))];
    }

    /**
     * After the commit of an erase: the objects next to each blob of the space ({@see DriveBlobsService::deleteDerivedObjects()}:
     * previews, Office renditions, the sanitised SVG, the content index's stored text and passage vectors). The index's
     * points go with the SPACE task the SPACE_ERASED event writes.
     */
    protected function deleteDerivedObjectsOfErasedSpace(DriveBlobs $driveBlobs): void
    {
        foreach ($driveBlobs->getElements() as $driveBlob) {
            DriveOperationsService::extendLeaseOfCurrentOperation();
            $this->getDriveBlobsService()->deleteDerivedObjects($driveBlob);
        }
    }

    /**
     * {@see eraseSpace()}'s transaction: every row of the space, its scope keys and activity, then SPACE_ERASED
     *
     * @param int[] $erasedNodeIds
     */
    protected function deleteRowsOfSpace(DriveSpace $driveSpace, array $erasedNodeIds, int $lastChangeSeq): void
    {
        $driveSpaceId = (int)$driveSpace->id;
        foreach ([
            DBDriveWorkingCopyEntry::BASE_ORM_MODEL,
            DBDriveWorkingCopy::BASE_ORM_MODEL,
            DBDriveChangeEvent::BASE_ORM_MODEL,
            DBDriveFileVersion::BASE_ORM_MODEL,
            DBDriveBlob::BASE_ORM_MODEL,
        ] as $modelClass) {
            DBDriveNode::createQueryBuilder()->delete($modelClass, 'row')->where('row.driveSpaceId = :driveSpaceId')
                ->setParameter('driveSpaceId', $driveSpaceId)->getQuery()->execute();
        }
        // children before parents: a folder's foreign key holds no node, so one statement removes them all
        DBDriveNode::createQueryBuilder()->delete(DBDriveNode::BASE_ORM_MODEL, 'node')->where('node.driveSpaceId = :driveSpaceId')
            ->setParameter('driveSpaceId', $driveSpaceId)->getQuery()->execute();
        $this->getDriveSpaceScopeKeysService()->replaceScopeKeys($driveSpaceId, []);
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        DBDriveNode::createQueryBuilder()->delete($driveSpacesService->getSpaceModelClass(), 'space')->where('space.id = :driveSpaceId')
            ->setParameter('driveSpaceId', $driveSpaceId)->getQuery()->execute();
        /** @var DriveActivityEventsService $driveActivityEventsService */
        $driveActivityEventsService = DDDService::instance()->getService(DriveActivityEventsService::class);
        $driveActivityEventsService->deleteActivityOfSpace($driveSpaceId);
        $driveChangeEventPayload = new DriveChangeEventPayload();
        $driveChangeEventPayload->spaceKey = $driveSpace->spaceKey ?? null;
        $driveChangeEventPayload->driveSpaceId = $driveSpaceId;
        $driveChangeEventPayload->driveNodeIds = $erasedNodeIds;
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
        $driveChangesService->recordSpaceEvent($driveSpaceId, DriveChangesService::EVENT_SPACE_ERASED, $driveChangeEventPayload, $lastChangeSeq);
    }

    /**
     * After the commit of an erase: the open multipart uploads aborted, the objects deleted, then whatever is left below
     * the space's attempt prefix (`<space>/uploads/`: attempts no row pointed at any more)
     *
     * @param array<string, string> $multipartUploads storage key => upload id
     * @param string[] $storageKeys
     */
    protected static function deleteObjectsOfErasedSpace(ObjectStorage $objectStorage, array $multipartUploads, array $storageKeys, int $driveSpaceId): void
    {
        foreach ($multipartUploads as $storageKey => $multipartUploadId) {
            $objectStorage->abortMultipartUpload((string)$storageKey, $multipartUploadId);
        }
        $objectStorage->deleteObjects($storageKeys);
        $attemptPrefix = DriveBlobsService::buildUploadAttemptSpacePrefix($driveSpaceId);
        // pages of 1000; bounded, so a store that keeps refusing a delete never holds the call
        for ($round = 0; $round < self::MAX_ATTEMPT_LISTING_ROUNDS; $round++) {
            $leftKeys = [];
            foreach ($objectStorage->listObjects($attemptPrefix)->getElements() as $objectStorageObject) {
                $leftKeys[] = $objectStorageObject->key;
            }
            if ($leftKeys === []) {
                return;
            }
            $objectStorage->deleteObjects($leftKeys);
        }
    }

    /**
     * Deletes trashed nodes of a space for good, now: each with its subtree and versions, a PURGED change each; then
     * the space's blobs nothing references any more are deleted from the store and their bytes given back to the
     * quota. Needs the EMPTY_TRASH right on the space (MANAGE, or WRITE with a grant's `canEmptyTrash`). A node that
     * is not in the trash, or was trashed with its folder, is skipped with its reason.
     *
     * @param int[] $driveNodeIds
     * @throws BadRequestException
     * @throws ForbiddenException
     * @throws NotFoundException
     */
    public function purgeTrashedNodes(DriveSpace $driveSpace, array $driveNodeIds): DriveNodeBulkResult
    {
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveSpace->id, DBDriveSpace::RIGHT_EMPTY_TRASH);
        $driveNodeIds = DriveNodesService::normalizeBulkNodeIds($driveNodeIds);
        $driveNodeBulkResult = new DriveNodeBulkResult();
        $trashedNodes = new DriveNodes();
        foreach ($driveNodeIds as $driveNodeId) {
            $driveNode = $this->getDriveNodesService()->findNodeOfSpace($driveSpace, $driveNodeId);
            $skip = match (true) {
                $driveNode === null => DriveNodeSkipReason::create(DriveNodeBulkSkipWithCode::REASON_NOT_FOUND, 'not found in this space'),
                !$driveNode->isTrashed() => DriveNodeSkipReason::create(DriveNodeBulkSkipWithCode::REASON_NOT_TRASHED, 'not in the trash'),
                $driveNode->trashedWithNodeId !== null => DriveNodeSkipReason::create(DriveNodeBulkSkipWithCode::REASON_TRASHED_WITH_FOLDER, 'trashed with its folder: purge the folder'),
                default => $this->findPurgeBlock($driveNode),
            };
            if ($skip !== null) {
                DriveNodeBulkSkipWithCode::addTo($driveNodeBulkResult->skipped, $driveNodeId, $skip->reasonCode, $skip->reason);
                continue;
            }
            $trashedNodes->add($driveNode);
        }
        $this->purgeNodesOfSpace($driveSpace, $trashedNodes, $driveNodeBulkResult);
        return $driveNodeBulkResult;
    }

    /**
     * Empties a space's trash for good (see {@see purgeTrashedNodes()}); at most {@see MAX_NODES_PER_EMPTY_TRASH}
     * trashed nodes per call — `hasMore` asks for another call.
     *
     * @throws ForbiddenException
     * @throws NotFoundException
     */
    public function emptyTrash(DriveSpace $driveSpace): DriveNodeBulkResult
    {
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveSpace->id, DBDriveSpace::RIGHT_EMPTY_TRASH);
        $driveNodeBulkResult = new DriveNodeBulkResult();
        $trashedNodes = $this->getDriveNodesService()->findTrashedNodes($driveSpace, 0, self::MAX_NODES_PER_EMPTY_TRASH + 1);
        $trashedNodesToPurge = new DriveNodes();
        foreach ($trashedNodes->getElements() as $trashedNode) {
            if ($trashedNodesToPurge->count() >= self::MAX_NODES_PER_EMPTY_TRASH) {
                $driveNodeBulkResult->hasMore = true;
                break;
            }
            $purgeBlock = $this->findPurgeBlock($trashedNode);
            if ($purgeBlock !== null) {
                DriveNodeBulkSkipWithCode::addTo($driveNodeBulkResult->skipped, (int)$trashedNode->id, $purgeBlock->reasonCode, $purgeBlock->reason);
                continue;
            }
            $trashedNodesToPurge->add($trashedNode);
        }
        $this->purgeNodesOfSpace($driveSpace, $trashedNodesToPurge, $driveNodeBulkResult);
        // the versions in the trash on their own go too (in the same budget of one call)
        $versionBudget = self::MAX_NODES_PER_EMPTY_TRASH - $driveNodeBulkResult->processedCount;
        if ($versionBudget > 0) {
            $trashedVersions = $this->findTrashedVersionsOfSpace($driveSpace, $versionBudget + 1);
            $trashedVersionsToPurge = new DriveFileVersions();
            foreach ($trashedVersions->getElements() as $trashedVersion) {
                if ($trashedVersionsToPurge->count() >= $versionBudget) {
                    $driveNodeBulkResult->hasMore = true;
                    break;
                }
                $trashedVersionsToPurge->add($trashedVersion);
            }
            $driveNodeBulkResult->versionCount += $this->purgeVersionsOfSpace($driveSpace, $trashedVersionsToPurge);
        } elseif ($this->findTrashedVersionsOfSpace($driveSpace, 1)->count() > 0) {
            $driveNodeBulkResult->hasMore = true;
        }
        return $driveNodeBulkResult;
    }

    /**
     * Deletes versions a space holds in its trash on their own for good, now (at most 200): each a VERSION_PURGED
     * change; then the space's blobs nothing references any more are deleted from the store and their bytes given back
     * to the quota at once. Needs the EMPTY_TRASH right on the space (the right that deletes trashed files for good). A
     * version that is not in the trash is skipped with its reason (`skipped` carries the version ids).
     *
     * @param int[] $driveFileVersionIds
     * @throws BadRequestException
     * @throws ForbiddenException
     * @throws NotFoundException
     */
    public function purgeTrashedVersions(DriveSpace $driveSpace, array $driveFileVersionIds): DriveNodeBulkResult
    {
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveSpace->id, DBDriveSpace::RIGHT_EMPTY_TRASH);
        $driveFileVersionIds = DriveNodesService::normalizeBulkNodeIds($driveFileVersionIds);
        $driveNodeBulkResult = new DriveNodeBulkResult();
        $trashedVersionsToPurge = new DriveFileVersions();
        $versionsById = [];
        foreach ($this->getDriveVersionsService()->findVersionsByIds($driveFileVersionIds)->getElements() as $driveFileVersion) {
            $versionsById[(int)$driveFileVersion->id] = $driveFileVersion;
        }
        foreach ($driveFileVersionIds as $driveFileVersionId) {
            $driveFileVersion = $versionsById[$driveFileVersionId] ?? null;
            $skip = match (true) {
                $driveFileVersion === null || (int)$driveFileVersion->driveSpaceId !== (int)$driveSpace->id
                    => DriveNodeSkipReason::create(DriveNodeBulkSkipWithCode::REASON_NOT_FOUND, 'not found in this space'),
                !$driveFileVersion->isTrashed() => DriveNodeSkipReason::create(DriveNodeBulkSkipWithCode::REASON_NOT_TRASHED, 'not in the trash'),
                default => null,
            };
            if ($skip !== null) {
                DriveNodeBulkSkipWithCode::addTo($driveNodeBulkResult->skipped, $driveFileVersionId, $skip->reasonCode, $skip->reason);
                continue;
            }
            $trashedVersionsToPurge->add($driveFileVersion);
        }
        $driveNodeBulkResult->versionCount = $this->purgeVersionsOfSpace($driveSpace, $trashedVersionsToPurge);
        $driveNodeBulkResult->processedCount = $driveNodeBulkResult->versionCount;
        return $driveNodeBulkResult;
    }

    /**
     * The versions a space holds in its trash on their own (of live files; a trashed file purges its versions with it),
     * oldest trashed first; `$trashedBefore`: only those trashed before (the retention)
     */
    public function findTrashedVersionsOfSpace(DriveSpace $driveSpace, int $limit, ?DateTime $trashedBefore = null): DriveFileVersions
    {
        $repoClass = new DBDriveFileVersions();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $nodeModel = DBDriveNode::BASE_ORM_MODEL;
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.trashedAt IS NOT NULL")
            ->andWhere("{$alias}.driveNodeId IN (SELECT liveNode.id FROM {$nodeModel} liveNode WHERE liveNode.driveSpaceId = :driveSpaceId AND liveNode.trashedAt IS NULL)")
            ->setParameter('driveSpaceId', (int)$driveSpace->id)
            ->orderBy("{$alias}.trashedAt", 'ASC')
            ->addOrderBy("{$alias}.id", 'ASC')
            ->setMaxResults(max(1, $limit));
        if ($trashedBefore !== null) {
            $queryBuilder->andWhere("{$alias}.trashedAt < :trashedBefore")->setParameter('trashedBefore', $trashedBefore->format('Y-m-d H:i:s'));
        }
        $driveFileVersions = $repoClass->find($queryBuilder, false);
        return $driveFileVersions instanceof DriveFileVersions ? $driveFileVersions : new DriveFileVersions();
    }

    /** Deletes one trashed version for good with its VERSION_PURGED change; its blob is marked when nothing else shares it */
    public function purgeTrashedVersion(DriveFileVersion $driveFileVersion): bool
    {
        // only while it is still in the trash: a version taken back meanwhile stays (and records no purge)
        if (!$this->purgeVersion($driveFileVersion, true)) {
            return false;
        }
        $driveNode = $this->getDriveNodesService()->find((int)$driveFileVersion->driveNodeId, false);
        if ($driveNode instanceof DriveNode) {
            $this->getDriveChangesService()->recordChange($driveNode, DriveChangeEvent::EVENT_VERSION_PURGED, (int)$driveFileVersion->id, $this->getDriveNodesService()->buildPath($driveNode));
        }
        return true;
    }

    /** Purges trashed versions in one transaction, then sweeps the space's unreferenced blobs (the quota frees at once) */
    protected function purgeVersionsOfSpace(DriveSpace $driveSpace, DriveFileVersions $trashedVersions): int
    {
        if ($trashedVersions->count() === 0) {
            return 0;
        }
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->beginTransaction();
        $purgedCount = 0;
        try {
            foreach ($trashedVersions->getElements() as $trashedVersion) {
                if ($this->purgeTrashedVersion($trashedVersion)) {
                    $purgedCount++;
                }
            }
            $connection->commit();
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $this->sweepBlobs(false, (int)$driveSpace->id);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $purgedCount;
    }

    /**
     * Purges the given trashed nodes in one transaction, then sweeps the space's unreferenced blobs (store deletes
     * are no part of a transaction; a sweep that fails is redone by the maintenance).
     */
    /**
     * K7 (SYSTEM): deletes live or trashed nodes for good, without the trash (at most 200, over any spaces). A live
     * node's counters (its folder's child count, its space's file and folder counts) are given back; a node trashed
     * with its folder goes with the folder. One transaction per space; then the space's unreferenced blobs are swept.
     *
     * @param int[] $driveNodeIds
     * @throws BadRequestException
     */
    public function purgeNodesBySystem(array $driveNodeIds): DriveNodeBulkResult
    {
        $driveNodeBulkResult = new DriveNodeBulkResult();
        $nodesBySpaceId = [];
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            foreach (DriveNodesService::normalizeBulkNodeIds($driveNodeIds) as $driveNodeId) {
                $driveNode = $this->getDriveNodesService()->find($driveNodeId, false);
                $skip = match (true) {
                    !$driveNode instanceof DriveNode => DriveNodeSkipReason::create(DriveNodeBulkSkipWithCode::REASON_NOT_FOUND, 'not found'),
                    $driveNode->isRoot() => DriveNodeSkipReason::create(DriveNodeBulkSkipWithCode::REASON_ROOT_FOLDER, 'the root folder of a space is erased with its space'),
                    $driveNode->trashedWithNodeId !== null => DriveNodeSkipReason::create(DriveNodeBulkSkipWithCode::REASON_TRASHED_WITH_FOLDER, 'trashed with its folder: purge the folder'),
                    default => $this->findPurgeBlock($driveNode),
                };
                if ($skip !== null) {
                    DriveNodeBulkSkipWithCode::addTo($driveNodeBulkResult->skipped, $driveNodeId, $skip->reasonCode, $skip->reason);
                    continue;
                }
                $nodesBySpaceId[(int)$driveNode->driveSpaceId][] = $driveNode;
            }
            $connection = EntityManagerFactory::getInstance()->getConnection();
            foreach ($nodesBySpaceId as $driveSpaceId => $driveNodesOfSpace) {
                $connection->beginTransaction();
                try {
                    foreach ($driveNodesOfSpace as $driveNode) {
                        $isLive = !$driveNode->isTrashed();
                        $purgedCounts = new DriveNodeCounts();
                        $this->purgeNode($driveNode, $purgedCounts);
                        if ($isLive) {
                            $this->getDriveNodesService()->adjustChildCount((int)$driveNode->parentNodeId, -1);
                            $this->getDriveSpacesService()->adjustCounters((int)$driveSpaceId, -$purgedCounts->fileCount, -$purgedCounts->folderCount);
                        }
                        $driveNodeBulkResult->processedCount++;
                        $driveNodeBulkResult->fileCount += $purgedCounts->fileCount;
                        $driveNodeBulkResult->folderCount += $purgedCounts->folderCount;
                    }
                    $connection->commit();
                } catch (Throwable $throwable) {
                    if ($connection->isTransactionActive()) {
                        $connection->rollBack();
                    }
                    throw $throwable;
                }
                $this->sweepBlobs(false, (int)$driveSpaceId);
            }
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $driveNodeBulkResult;
    }

    protected function purgeNodesOfSpace(DriveSpace $driveSpace, DriveNodes $trashedNodes, DriveNodeBulkResult $driveNodeBulkResult): void
    {
        if ($trashedNodes->count() === 0) {
            return;
        }
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->beginTransaction();
        $purgedNodeIds = [];
        try {
            foreach ($trashedNodes->getElements() as $trashedNode) {
                $purgedCounts = new DriveNodeCounts();
                $this->purgeNode($trashedNode, $purgedCounts);
                $driveNodeBulkResult->processedCount++;
                $driveNodeBulkResult->fileCount += $purgedCounts->fileCount;
                $driveNodeBulkResult->folderCount += $purgedCounts->folderCount;
                array_push($purgedNodeIds, ...$purgedCounts->driveNodeIds);
            }
            $connection->commit();
        } catch (Throwable $throwable) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $throwable;
        }
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $this->sweepBlobs(false, (int)$driveSpace->id);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    /**
     * Why a node may not be purged with its subtree now (null: it may): a trashed folder that holds a live node (it
     * would go with the folder), or a node of the subtree held by a transfer other than `$ownDriveTransferId`.
     */
    public function findPurgeBlockReason(DriveNode $driveNode, ?int $ownDriveTransferId = null): ?string
    {
        return $this->findPurgeBlock($driveNode, $ownDriveTransferId)?->reason;
    }

    /**
     * {@see findPurgeBlockReason()} with its code: `HOLDS_LIVE_NODE` or `LOCKED` ({@see DriveNodeBulkSkipWithCode})
     * (null when nothing blocks the purge)
     */
    public function findPurgeBlock(DriveNode $driveNode, ?int $ownDriveTransferId = null): ?DriveNodeSkipReason
    {
        $tableName = DBDriveNodeModel::getTableName();
        $row = EntityManagerFactory::getInstance()->getConnection()->fetchAssociative(
            'WITH RECURSIVE "subtree" AS (
                 SELECT "id", "trashedAt", "lockedByDriveTransferId", 0 AS "depth" FROM "' . $tableName . '" WHERE "id" = :rootNodeId
                 UNION ALL
                 SELECT "child"."id", "child"."trashedAt", "child"."lockedByDriveTransferId", "subtree"."depth" + 1
                 FROM "' . $tableName . '" "child" JOIN "subtree" ON "child"."parentNodeId" = "subtree"."id"
             )
             SELECT COALESCE(bool_or("trashedAt" IS NULL AND "depth" > 0), false) AS "hasLiveNode",
                    COALESCE(bool_or("lockedByDriveTransferId" IS NOT NULL AND "lockedByDriveTransferId" <> :ownTransferId), false) AS "hasForeignLock"
             FROM "subtree"',
            ['rootNodeId' => (int)$driveNode->id, 'ownTransferId' => $ownDriveTransferId ?? 0]
        );
        if ($row === false) {
            return null;
        }
        if ($driveNode->isTrashed() && $row['hasLiveNode']) {
            return DriveNodeSkipReason::create(DriveNodeBulkSkipWithCode::REASON_HOLDS_LIVE_NODE, 'holds a live node that is not in the trash: move it out first');
        }
        return $row['hasForeignLock'] ? DriveNodeSkipReason::create(DriveNodeBulkSkipWithCode::REASON_LOCKED, 'held by a transfer until it is finalized') : null;
    }

    /** Deletes a node (a folder with everything below it) and its versions; their blobs are swept when unreferenced */
    public function purgeNode(DriveNode $driveNode, ?DriveNodeCounts $purgedCounts = null): void
    {
        if ($purgedCounts !== null) {
            $driveNode->isFolder() ? $purgedCounts->folderCount++ : $purgedCounts->fileCount++;
            $purgedCounts->driveNodeIds[] = (int)$driveNode->id;
        }
        if ($driveNode->isFolder()) {
            $repoClass = new DBDriveNodes();
            $queryBuilder = $repoClass::createQueryBuilder(true);
            $alias = $repoClass::getBaseModelAlias();
            $queryBuilder->andWhere("{$alias}.parentNodeId = :parentNodeId")->setParameter('parentNodeId', (int)$driveNode->id);
            $childNodes = $repoClass->find($queryBuilder, false);
            foreach (($childNodes instanceof DriveNodes ? $childNodes->getElements() : []) as $childNode) {
                $this->purgeNode($childNode, $purgedCounts);
            }
        }
        foreach ($this->getDriveVersionsService()->findVersionsOfNode($driveNode, 500, true)->getElements() as $driveFileVersion) {
            $this->purgeVersion($driveFileVersion);
        }
        $this->getDriveChangesService()->recordChange($driveNode, DriveChangeEvent::EVENT_PURGED);
        DBDriveNode::createQueryBuilder()
            ->delete(DBDriveNode::BASE_ORM_MODEL, 'node')
            ->where('node.id = :nodeId')
            ->setParameter('nodeId', (int)$driveNode->id)
            ->getQuery()->execute();
    }

    /**
     * Deletes a version row; its blob is marked for purge when no other version shares it. `$onlyIfTrashed`: only while
     * the row is in the trash, checked in the delete itself (a version restored meanwhile stays). Answers whether the
     * row was deleted.
     */
    public function purgeVersion(DriveFileVersion $driveFileVersion, bool $onlyIfTrashed = false): bool
    {
        $driveBlobId = (int)$driveFileVersion->driveBlobId;
        $deleteQueryBuilder = DBDriveFileVersion::createQueryBuilder()
            ->delete(DBDriveFileVersion::BASE_ORM_MODEL, 'version')
            ->where('version.id = :versionId')
            ->setParameter('versionId', (int)$driveFileVersion->id);
        if ($onlyIfTrashed) {
            $deleteQueryBuilder->andWhere('version.trashedAt IS NOT NULL');
        }
        $deletedCount = (int)$deleteQueryBuilder->getQuery()->execute();
        if ($deletedCount === 0) {
            return false;
        }
        $remainingReferenceCount = (int)DBDriveFileVersion::createQueryBuilder()
            ->select('COUNT(version.id)')
            ->from(DBDriveFileVersion::BASE_ORM_MODEL, 'version')
            ->where('version.driveBlobId = :driveBlobId')
            ->setParameter('driveBlobId', $driveBlobId)
            ->getQuery()->getSingleScalarResult();
        if ($remainingReferenceCount === 0) {
            $driveBlob = $this->getDriveBlobsService()->find($driveBlobId, false);
            if ($driveBlob instanceof DriveBlob) {
                $this->getDriveBlobsService()->markForPurge($driveBlob);
            }
        }
        return true;
    }

    protected function findSpaces(): DriveSpaces
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        $driveSpaces = $driveSpacesService->findAll(null, 10000, false);
        return $driveSpaces instanceof DriveSpaces ? $driveSpaces : new DriveSpaces();
    }


    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }

    /**
     * Gives blobs stored without a telling type (missing or `application/octet-stream`; older writes kept only the
     * writer's claim) the type their first bytes name, and the versions and files on them too. Batched by id, at most
     * `$limit` blobs per run; idempotent (a blob whose bytes name no more than `application/octet-stream` is left as
     * it is and counted as unchanged).
     *
     * @param int $limit blobs read in this run
     * @param int|null $driveSpaceId one space only
     * @param bool $isDryRun read and count, write nothing
     */
    public function backfillContentTypes(int $limit = 1000, ?int $driveSpaceId = null, bool $isDryRun = false): DriveContentTypeBackfillResult
    {
        // a system job over every space: the rights of the account the console runs as do not narrow it
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            return $this->backfillContentTypesOfAllSpaces($limit, $driveSpaceId, $isDryRun);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    protected function backfillContentTypesOfAllSpaces(int $limit, ?int $driveSpaceId, bool $isDryRun): DriveContentTypeBackfillResult
    {
        $driveContentTypeBackfillResult = new DriveContentTypeBackfillResult();
        $driveContentTypeBackfillResult->isDryRun = $isDryRun;
        $driveBlobsService = $this->getDriveBlobsService();
        $afterDriveBlobId = 0;
        $limit = max(1, $limit);
        while ($driveContentTypeBackfillResult->checkedBlobCount < $limit) {
            $batchSize = min(self::BATCH_SIZE, $limit - $driveContentTypeBackfillResult->checkedBlobCount);
            $driveBlobs = $driveBlobsService->findBlobsWithUnknownContentType($afterDriveBlobId, $batchSize, $driveSpaceId);
            if ($driveBlobs->count() === 0) {
                return $driveContentTypeBackfillResult;
            }
            foreach ($driveBlobs->getElements() as $driveBlob) {
                $afterDriveBlobId = max($afterDriveBlobId, (int)$driveBlob->id);
                $driveContentTypeBackfillResult->checkedBlobCount++;
                $detectedContentType = $driveBlobsService->readContentTypeOfStoredBlob($driveBlob, $this->getDriveNodesService()->findFileNameOfBlob($driveBlob));
                if ($detectedContentType === null) {
                    $driveContentTypeBackfillResult->unreadableBlobCount++;
                    continue;
                }
                if (DriveBlobsService::isContentTypeUnknown($detectedContentType)) {
                    $driveContentTypeBackfillResult->unchangedBlobCount++;
                    continue;
                }
                $driveContentTypeBackfillResult->updatedBlobCount++;
                $driveContentTypeBackfillResult->detectedContentTypes->countContentType($detectedContentType);
                if (!$isDryRun) {
                    $driveBlob->contentType = $detectedContentType;
                    $driveBlob->updatePartialIgnoringRights('contentType');
                    $this->getDriveVersionsService()->applyContentTypeOfBlob($driveBlob);
                }
            }
        }
        $driveContentTypeBackfillResult->hasMore = $driveBlobsService->findBlobsWithUnknownContentType($afterDriveBlobId, 1, $driveSpaceId)->count() > 0;
        return $driveContentTypeBackfillResult;
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    protected function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }

    protected function getDriveChangesService(): DriveChangesService
    {
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
        return $driveChangesService;
    }

    protected function getDriveActivityEventsService(): DriveActivityEventsService
    {
        /** @var DriveActivityEventsService $driveActivityEventsService */
        $driveActivityEventsService = DDDService::instance()->getService(DriveActivityEventsService::class);
        return $driveActivityEventsService;
    }

    protected function getDriveSpaceScopeKeysService(): DriveSpaceScopeKeysService
    {
        /** @var DriveSpaceScopeKeysService $driveSpaceScopeKeysService */
        $driveSpaceScopeKeysService = DDDService::instance()->getService(DriveSpaceScopeKeysService::class);
        return $driveSpaceScopeKeysService;
    }
}
