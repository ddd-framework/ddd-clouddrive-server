<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHealing;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHealingState;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPoint;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;
use DDD\Domain\CloudDrive\Entities\Server\Settings\DriveHealSettings;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTaskModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpaceModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveCollectionInspector;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndex;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveIndexPointReader;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The content index heals itself in `app:drive:maintain` (docs/operations.md › Content index › Self-healing), so no
 * operator command is needed after an outage of the embedder or the search service:
 *
 * 1. FAILED tasks of a cause outside the file go back after `heal.retryPauseHours`, at most `heal.maxRetries` times,
 *    then final `RETRIES_EXHAUSTED` ({@see DriveIndexTasksService::retryFailedTasksOfOutsideCauses()}); not while the
 *    search service does not answer (no retry is spent on a known outage).
 * 2. Files whose points lack a meaning vector (the embedder was down, or added later) are queued at backfill priority,
 *    `heal.vectorsRatePerMinute` × 15 per run ({@see queueFilesWithoutMeaningVector()}); passages left without one on
 *    purpose (`isDenseSkipped`) never count; nothing while no document embedder is configured.
 * 3. A slow sweep over the files, `heal.sweepRatePerMinute` × 15 per run ({@see sweepFiles()}): a file that should be
 *    indexed but has no point at all is queued at backfill priority; a file without a stored text gets its text
 *    derived; a text whose extraction FAILED (a tool or the sandbox failing, a timeout; the selection of
 *    {@see DriveDocumentTextService::isBackfillCandidate()} for `EXTRACTION_FAILED`) is derived again after
 *    `heal.retryPauseHours`, until it failed `heal.maxRetries` + 1 times — then it is final (a damaged file keeps its
 *    reason). At most `heal.textRequestsPerRun` text derivations per run (`drive_derive` has no priority).
 *
 * Before the steps, a tenant whose collection is missing while the search service answers gets it provisioned and every
 * file queued, as `app:drive:index:provision` and `app:drive:index:reconcile` do ({@see provisionMissingCollection()});
 * an existing collection is never dropped or created again, also one whose dense vectors have another size than the
 * settings (said in the run's lines and in `app:drive:index:status`).
 *
 * A file that has a task row (work owed, or FAILED and left to step 1) is left alone by steps 2 and 3. Where the sweep
 * stands, when it ran and what step 2 counted is kept in the tenant's store ({@see STATE_STORAGE_KEY}) and shown by
 * `app:drive:index:status` and `/metrics`. Nothing runs while the content index is off, without the task table, or
 * where derived objects may not be written.
 */
class DriveIndexHealingService extends Service
{
    /**
     * The state of the self-healing in the tenant's store; it holds `.index-`, so `app:drive:index:drop` deletes it
     * with the index's other objects ({@see DriveContentIndexService::deleteStoredIndexObjects()})
     */
    public const string STATE_STORAGE_KEY = '_maintenance/content.index-healing.json';

    /** Of the points without a meaning vector, this many times the run's budget of files is read (some have a task already) */
    public const int VECTOR_CANDIDATE_FACTOR = 2;

    public const string SKIPPED_INDEX_OFF = 'the content index is off for this tenant';

    public const string SKIPPED_NO_TASK_TABLE = 'the task table is missing (app:drive:schema:apply)';

    public const string SKIPPED_NO_WRITE = 'derived objects may not be written here (a READ_ONLY credential)';

    public const string SKIPPED_ENGINE_UNAVAILABLE = 'the search service does not answer or the collection is not provisioned';

    /**
     * The code of a run stopped because the search service did not answer (kept in the state, `app:drive:index:status`
     * `healLastStoppedReason`, metric `drive_index_heal_stopped_runs`): the maintenance pod cannot reach it (a
     * NetworkPolicy without the search service) or it is down
     */
    public const string STOP_REASON_ENGINE_UNAVAILABLE = 'ENGINE_UNAVAILABLE';

    /** The maintenance created the tenant's missing collection and queued every file ({@see DriveIndexHealing::$collectionProvisioning}) */
    public const string COLLECTION_PROVISIONED = 'PROVISIONED';

    /** A dry run found the tenant's collection missing while the search service answers: a real run provisions it */
    public const string COLLECTION_PROVISION_DUE = 'PROVISION_DUE';

    /** Creating the missing collection failed (a key without the right to create collections, an error of the engine); the next run tries again */
    public const string COLLECTION_PROVISION_FAILED = 'PROVISION_FAILED';

    public const string SKIPPED_NO_DOCUMENT_EMBEDDER = 'no document embedder (none configured, or it leaves the cluster)';

    public const string SKIPPED_RATE_ZERO = 'switched off (rate 0)';

    public const string SKIPPED_NO_POINT_READER = 'the engine cannot read points by id';

    /** Why a sweep ended before its batch was through: the run's `heal.textRequestsPerRun` text derivations were requested */
    public const string SWEEP_STOP_TEXT_BUDGET = 'the text derivations of the run (heal.textRequestsPerRun) are requested';

    /**
     * Why a sweep handled nothing: the batch query answered files at or below the cursor, so storing its last file would
     * not move the cursor; the state stays as it was
     */
    public const string SWEEP_STOP_BATCH_NOT_AFTER_CURSOR = 'the batch query answered files at or below the cursor';

    /**
     * One run of the self-healing (rights lifted: a system job over every space). A dry run counts and lists, writes
     * and sends nothing and keeps the sweep where it stands.
     */
    public function runHealing(bool $isDryRun = false): DriveIndexHealing
    {
        $driveIndexHealing = new DriveIndexHealing();
        $driveIndexHealing->isDryRun = $isDryRun;
        $driveContentIndexSettings = $this->getDriveContentIndexService()->getSettings();
        if (!$driveContentIndexSettings->isActive()) {
            $driveIndexHealing->skippedReason = self::SKIPPED_INDEX_OFF;
            return $driveIndexHealing;
        }
        if (!$this->getDriveIndexTasksService()->isTaskTablePresent()) {
            $driveIndexHealing->skippedReason = self::SKIPPED_NO_TASK_TABLE;
            return $driveIndexHealing;
        }
        if (!$isDryRun && !DriveCallContextService::instance()->isDerivedObjectWriteAllowed()) {
            $driveIndexHealing->skippedReason = self::SKIPPED_NO_WRITE;
            return $driveIndexHealing;
        }
        $driveContentIndex = $this->getDriveContentIndexService()->createContentIndex($driveContentIndexSettings);
        if (!$driveContentIndex->isAvailable() && !$this->provisionMissingCollection($driveIndexHealing, $driveContentIndex, $isDryRun)) {
            // no retry is spent and no file looked at while the search service is known to be down; the stop is kept so
            // that runs on end of it show (status, metrics)
            $driveIndexHealing->skippedReason = self::SKIPPED_ENGINE_UNAVAILABLE;
            if (!$isDryRun) {
                $driveIndexHealingState = $this->findHealingState();
                $driveIndexHealingState->noteStoppedRun(self::STOP_REASON_ENGINE_UNAVAILABLE, time());
                $driveIndexHealing->stateStoreProblem = $this->storeHealingState($driveIndexHealingState);
            }
            return $driveIndexHealing;
        }
        $this->checkCollectionDimensions($driveIndexHealing, $driveContentIndex, $driveContentIndexSettings);
        $driveHealSettings = DriveHealSettings::fromConfig();
        $driveIndexHealingState = $this->findHealingState();
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveIndexHealing->failedTaskRetries = $this->getDriveIndexTasksService()->retryFailedTasksOfOutsideCauses(
                $driveHealSettings->getRetryPauseMinutes(),
                $driveHealSettings->maxRetries,
                max(1, $driveHealSettings->getVectorFilesPerRun()),
                $isDryRun
            );
            try {
                $this->queueFilesWithoutMeaningVector($driveIndexHealing, $driveIndexHealingState, $driveContentIndex, $driveContentIndexSettings, $driveHealSettings, $isDryRun);
                $this->sweepFiles($driveIndexHealing, $driveIndexHealingState, $driveContentIndex, $driveContentIndexSettings, $driveHealSettings, $isDryRun);
            } catch (DriveContentIndexUnavailableException) {
                // went down meanwhile: the rest waits for the next run (the sweep keeps its place)
                $driveIndexHealing->skippedReason = self::SKIPPED_ENGINE_UNAVAILABLE;
                $driveIndexHealingState->noteStoppedRun(self::STOP_REASON_ENGINE_UNAVAILABLE, time());
            }
            if ($driveIndexHealing->skippedReason === null) {
                // only a run whose work went through ends a stop streak (a service dropping mid-run builds it)
                $driveIndexHealingState->noteCompletedRun();
            }
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        if (!$isDryRun) {
            $driveIndexHealing->stateStoreProblem = $this->storeHealingState($driveIndexHealingState);
        }
        return $driveIndexHealing;
    }

    /**
     * Provisions the tenant's collection when the search service answers that it does not exist (the content index was
     * switched on, nobody ran `app:drive:index:provision`): the idempotent path of that command
     * ({@see DriveContentIndexService::provisionTenant()}: the collection, its payload indexes, the waiting tasks
     * dispatched), then a task for every file as `app:drive:index:reconcile` writes them
     * ({@see DriveContentIndexService::reconcile()}); one INFO line names the tenant and the files queued. True when the
     * collection exists now.
     *
     * Nothing is attempted when the engine does not tell a missing collection from one that does not answer (no
     * {@see DriveCollectionInspector}, e.g. no search service configured in this pod) or does not answer: the run stops
     * with `ENGINE_UNAVAILABLE` as before. A failed creation is logged as a warning and tried again by the next run; a
     * dry run only notes {@see COLLECTION_PROVISION_DUE}. An existing collection is never dropped or created again.
     */
    public function provisionMissingCollection(DriveIndexHealing $driveIndexHealing, DriveContentIndex $driveContentIndex, bool $isDryRun): bool
    {
        if (!$driveContentIndex instanceof DriveCollectionInspector) {
            return false;
        }
        try {
            $collectionDenseDimensions = $driveContentIndex->findCollectionDenseDimensions();
        } catch (DriveContentIndexUnavailableException) {
            // the search service does not answer: no attempt, the run stops as before
            return false;
        }
        if ($collectionDenseDimensions !== null) {
            // it answers now (the first check met a short outage): nothing to create
            return true;
        }
        if ($isDryRun) {
            $driveIndexHealing->collectionProvisioning = self::COLLECTION_PROVISION_DUE;
            return false;
        }
        $tenantId = $driveContentIndex->getTenantId();
        try {
            $this->getDriveContentIndexService()->provisionTenant();
        } catch (DriveContentIndexUnavailableException $exception) {
            $driveIndexHealing->collectionProvisioning = self::COLLECTION_PROVISION_FAILED;
            $driveIndexHealing->collectionProvisionProblem = substr($exception->getMessage(), 0, 300);
            $this->getLogger()->warning(sprintf(
                '[CloudDrive] tenant %s: the missing collection of the content index was not provisioned by the maintenance (%s); the next run tries again, app:drive:index:provision does it at once',
                $tenantId,
                $driveIndexHealing->collectionProvisionProblem
            ));
            return false;
        }
        $driveIndexHealing->collectionProvisioning = self::COLLECTION_PROVISIONED;
        $driveIndexHealing->collectionProvisionQueuedFileCount = $this->getDriveContentIndexService()->reconcile();
        $this->getLogger()->info(sprintf(
            '[CloudDrive] tenant %s: the collection of the content index was missing; the maintenance provisioned it and queued %d files (as app:drive:index:provision and app:drive:index:reconcile)',
            $tenantId,
            $driveIndexHealing->collectionProvisionQueuedFileCount
        ));
        return true;
    }

    /**
     * Notes a collection whose dense vectors have another size than `contentIndex.embedder.dimensions`
     * ({@see DriveIndexHealing::$collectionDimensionsProblem}, a warning in the log): its writes fail until an operator
     * rebuilds it; the maintenance never drops or creates an existing collection again. Nothing when the engine cannot
     * say or does not answer.
     */
    public function checkCollectionDimensions(DriveIndexHealing $driveIndexHealing, DriveContentIndex $driveContentIndex, DriveContentIndexSettings $driveContentIndexSettings): void
    {
        if (!$driveContentIndex instanceof DriveCollectionInspector) {
            return;
        }
        try {
            $collectionDenseDimensions = $driveContentIndex->findCollectionDenseDimensions();
        } catch (DriveContentIndexUnavailableException) {
            return;
        }
        $driveIndexHealing->collectionDimensionsProblem = static::buildCollectionDimensionsProblem($collectionDenseDimensions, $driveContentIndexSettings->dimensions);
        if ($driveIndexHealing->collectionDimensionsProblem !== null) {
            $this->getLogger()->warning(sprintf('[CloudDrive] tenant %s: %s', $driveContentIndex->getTenantId(), $driveIndexHealing->collectionDimensionsProblem));
        }
    }

    /**
     * What is wrong with a collection whose dense vectors have `$collectionDenseDimensions` while the settings want
     * `$settingsDimensions`; null when they agree or the collection is missing (null)
     */
    public static function buildCollectionDimensionsProblem(?int $collectionDenseDimensions, int $settingsDimensions): ?string
    {
        if ($collectionDenseDimensions === null || $collectionDenseDimensions === $settingsDimensions) {
            return null;
        }
        return sprintf(
            'the collection of the content index holds vectors of %d dimensions, contentIndex.embedder.dimensions is %d: its writes fail; the maintenance never recreates an existing collection (app:drive:index:drop --confirm, then app:drive:index:provision and app:drive:index:reconcile rebuild it)',
            $collectionDenseDimensions,
            $settingsDimensions
        );
    }

    /**
     * Step 2: counts the tenant's points without a meaning vector and queues up to `heal.vectorsRatePerMinute` × 15 of
     * their files (those without a task row) at {@see DriveIndexTask::PRIORITY_BACKFILL}; the count goes into the
     * state. Nothing while no document embedder is configured (or it leaves the cluster), or with the rate 0.
     *
     * @throws DriveContentIndexUnavailableException
     */
    public function queueFilesWithoutMeaningVector(DriveIndexHealing $driveIndexHealing, DriveIndexHealingState $driveIndexHealingState, DriveContentIndex $driveContentIndex, DriveContentIndexSettings $driveContentIndexSettings, DriveHealSettings $driveHealSettings, bool $isDryRun): void
    {
        $driveTextEmbedder = $this->getDriveContentIndexService()->createTextEmbedder($driveContentIndexSettings);
        if ($driveTextEmbedder === null || $driveTextEmbedder->isLeavingCluster()) {
            $driveIndexHealing->vectorsSkippedReason = self::SKIPPED_NO_DOCUMENT_EMBEDDER;
            return;
        }
        $vectorFilesPerRun = $driveHealSettings->getVectorFilesPerRun();
        if ($vectorFilesPerRun < 1) {
            $driveIndexHealing->vectorsSkippedReason = self::SKIPPED_RATE_ZERO;
            return;
        }
        $driveIndexHealing->pointsWithoutVector = $driveContentIndex->countPointsWithoutDenseVector();
        $driveIndexHealingState->pointsWithoutVector = $driveIndexHealing->pointsWithoutVector;
        $driveIndexHealingState->pointsWithoutVectorCountedAt = time();
        if ($driveIndexHealing->pointsWithoutVector === 0) {
            return;
        }
        $spaceIdsByNodeId = $driveContentIndex->findSpaceIdsOfNodesWithoutDenseVector($vectorFilesPerRun * self::VECTOR_CANDIDATE_FACTOR);
        $nodeIdsWithTask = array_flip($this->getDriveIndexTasksService()->findNodeIdsWithTask(array_keys($spaceIdsByNodeId)));
        foreach ($spaceIdsByNodeId as $driveNodeId => $driveSpaceId) {
            if ($driveIndexHealing->vectorQueuedFileCount >= $vectorFilesPerRun) {
                break;
            }
            if ($driveSpaceId <= 0 || isset($nodeIdsWithTask[$driveNodeId])) {
                continue;
            }
            if ($isDryRun || $this->getDriveIndexTasksService()->writeTask($driveSpaceId, (int)$driveNodeId, DriveIndexTask::SCOPE_NODE, DriveIndexTask::PRIORITY_BACKFILL)) {
                $driveIndexHealing->vectorQueuedFileCount++;
            }
        }
    }

    /**
     * Step 3: the next `heal.sweepRatePerMinute` × 15 files after the state's place, by id. Looked at: a live file
     * with a released current version, outside a system folder and an `externalDrive` space, at a depth other than
     * `off`, without a task row. Without its `FACTS` point (no point at all) it is queued at backfill priority (its
     * task derives a missing text itself); at depth `content` with an extractable type and its facts indexed, a
     * missing (or outdated) stored text is derived, a FAILED extraction derived again after `heal.retryPauseHours`
     * while it failed at most `heal.maxRetries` times, else counted as final. At most `heal.textRequestsPerRun` text
     * derivations: past them the sweep stops at the file before and goes on there in the next run. At the last file
     * the pass is complete and the next starts at the first.
     *
     * @throws DriveContentIndexUnavailableException
     */
    public function sweepFiles(DriveIndexHealing $driveIndexHealing, DriveIndexHealingState $driveIndexHealingState, DriveContentIndex $driveContentIndex, DriveContentIndexSettings $driveContentIndexSettings, DriveHealSettings $driveHealSettings, bool $isDryRun): void
    {
        $sweepFilesPerRun = $driveHealSettings->getSweepFilesPerRun();
        if ($sweepFilesPerRun < 1) {
            $driveIndexHealing->sweepSkippedReason = self::SKIPPED_RATE_ZERO;
            return;
        }
        if (!$driveContentIndex instanceof DriveIndexPointReader) {
            $driveIndexHealing->sweepSkippedReason = self::SKIPPED_NO_POINT_READER;
            return;
        }
        $now = time();
        $sweptFileRows = $this->findSweptFileRows($driveIndexHealingState->sweepAfterNodeId, $sweepFilesPerRun);
        $driveIndexHealing->sweepFromNodeId = $driveIndexHealingState->sweepAfterNodeId;
        $driveIndexHealing->sweepToNodeId = $driveIndexHealingState->sweepAfterNodeId;
        foreach ($sweptFileRows as $sweptFileRow) {
            if ((int)$sweptFileRow['id'] <= $driveIndexHealingState->sweepAfterNodeId) {
                // a cursor that cannot move is never stored as progress: the run says so and leaves the state as it was
                $driveIndexHealing->sweepStopReason = self::SWEEP_STOP_BATCH_NOT_AFTER_CURSOR;
                DDDService::instance()->getLogger()->warning(sprintf('[CloudDrive] the sweep of the content index self-healing read node %d after the cursor %d: nothing handled', (int)$sweptFileRow['id'], $driveIndexHealingState->sweepAfterNodeId));
                return;
            }
        }
        $candidateRows = [];
        $factsPointIdsByNodeId = [];
        $tenantId = $driveContentIndex->getTenantId();
        foreach ($sweptFileRows as $sweptFileRow) {
            if (!static::isSweptFileIndexable($sweptFileRow, $driveContentIndexSettings)) {
                continue;
            }
            $driveNodeId = (int)$sweptFileRow['id'];
            $candidateRows[$driveNodeId] = $sweptFileRow;
            $factsPointIdsByNodeId[$driveNodeId] = DriveIndexPoint::buildPointId($tenantId, $driveNodeId, DriveIndexPointPayload::KIND_FACTS, 0);
        }
        $indexedFactsPointIds = [];
        foreach ($driveContentIndex->findPointsWithDenseVector(array_values($factsPointIdsByNodeId))->getElements() as $driveIndexPoint) {
            $indexedFactsPointIds[$driveIndexPoint->pointId] = true;
        }
        $storedTextsByBlobId = $this->findStoredTextsOfCandidates($candidateRows, $factsPointIdsByNodeId, $indexedFactsPointIds, $driveContentIndexSettings);
        $driveDocumentTextService = $this->getDriveDocumentTextService();
        $requestedTextCount = 0;
        $lastHandledNodeId = $driveIndexHealingState->sweepAfterNodeId;
        $isBudgetReached = false;
        foreach ($sweptFileRows as $sweptFileRow) {
            $driveNodeId = (int)$sweptFileRow['id'];
            $candidateRow = $candidateRows[$driveNodeId] ?? null;
            if ($candidateRow !== null) {
                $isFactsIndexed = isset($indexedFactsPointIds[$factsPointIdsByNodeId[$driveNodeId]]);
                if (!$isFactsIndexed) {
                    // no point at all: its task indexes the facts and derives a missing text itself
                    if ($isDryRun || $this->getDriveIndexTasksService()->writeTask((int)$candidateRow['driveSpaceId'], $driveNodeId, DriveIndexTask::SCOPE_NODE, DriveIndexTask::PRIORITY_BACKFILL)) {
                        $driveIndexHealing->sweepQueuedFileCount++;
                    }
                } elseif (array_key_exists((int)$candidateRow['driveBlobId'], $storedTextsByBlobId)) {
                    $driveDocumentText = $storedTextsByBlobId[(int)$candidateRow['driveBlobId']];
                    $isMissing = $driveDocumentText === null || $driveDocumentText->generatorVersion < DriveDocumentText::GENERATOR_VERSION;
                    // the selection of `app:drive:index:text-backfill --reason=EXTRACTION_FAILED`, paced and capped here
                    $isFailedExtraction = !$isMissing && DriveDocumentTextService::isBackfillCandidate($driveDocumentText, DriveDocumentTextService::BACKFILL_REASON_EXTRACTION_FAILED);
                    $isRetried = $isFailedExtraction && $driveDocumentText->isExtractionRetriedByMaintenance($driveHealSettings->maxRetries, $driveHealSettings->retryPauseHours * 3600, $now);
                    if (($isMissing || $isRetried) && $driveHealSettings->textRequestsPerRun < 1) {
                        // no text derivation in any run: the file waits for a later pass, the sweep goes on (a budget
                        // of 0 that stopped here would hold the cursor at this file for ever)
                        $driveIndexHealing->sweepOwedTextCount++;
                    } elseif ($isMissing || $isRetried) {
                        if ($requestedTextCount >= $driveHealSettings->textRequestsPerRun) {
                            // the budget of text derivations is spent: this file is the next run's first
                            $isBudgetReached = true;
                            $driveIndexHealing->sweepStopReason = self::SWEEP_STOP_TEXT_BUDGET;
                            break;
                        }
                        if (!$isDryRun) {
                            $driveBlob = new DriveBlob();
                            $driveBlob->id = (int)$candidateRow['driveBlobId'];
                            $driveBlob->storageKey = (string)$candidateRow['storageKey'];
                            $driveDocumentTextService->dispatchTextDerivation($driveBlob, (string)$candidateRow['name']);
                        }
                        $requestedTextCount++;
                        $isMissing ? $driveIndexHealing->sweepRequestedTextCount++ : $driveIndexHealing->sweepRetriedTextCount++;
                    } elseif ($isFailedExtraction && $driveDocumentText->countFailedExtractions() > $driveHealSettings->maxRetries) {
                        $driveIndexHealing->sweepFinalTextCount++;
                    }
                }
            }
            $driveIndexHealing->sweepCheckedFileCount++;
            $lastHandledNodeId = $driveNodeId;
        }
        $driveIndexHealing->sweepToNodeId = $lastHandledNodeId;
        $driveIndexHealingState->lastSweepAt = $now;
        $driveIndexHealingState->passCheckedFileCount += $driveIndexHealing->sweepCheckedFileCount;
        $driveIndexHealingState->passQueuedFileCount += $driveIndexHealing->sweepQueuedFileCount;
        $driveIndexHealingState->passRequestedTextCount += $driveIndexHealing->sweepRequestedTextCount + $driveIndexHealing->sweepRetriedTextCount;
        $driveIndexHealingState->passFinalTextCount += $driveIndexHealing->sweepFinalTextCount;
        if (!$isBudgetReached && count($sweptFileRows) < $sweepFilesPerRun) {
            $driveIndexHealing->isSweepPassCompleted = true;
            $driveIndexHealingState->startNextPass($now);
            return;
        }
        $driveIndexHealingState->sweepAfterNodeId = $lastHandledNodeId;
    }

    /**
     * Whether a swept file should have index points: live, its current blob RELEASED, not a system node, in a space
     * that is not `externalDrive`, at a depth other than `off`, without a task row
     *
     * @param array<string, mixed> $sweptFileRow a row of {@see findSweptFileRows()} (database row shape, method-local)
     */
    public static function isSweptFileIndexable(array $sweptFileRow, DriveContentIndexSettings $driveContentIndexSettings): bool
    {
        if ((bool)$sweptFileRow['isTrashed'] || (bool)$sweptFileRow['isSystem'] || (bool)$sweptFileRow['hasTask']
            || ($sweptFileRow['blobState'] ?? null) !== DriveBlob::STATE_RELEASED || $sweptFileRow['spaceKind'] === null
            || $sweptFileRow['spaceKind'] === DriveSpace::EXTERNAL_SPACE_KIND) {
            return false;
        }
        $depth = $driveContentIndexSettings->findDepth(
            (string)$sweptFileRow['spaceKind'],
            $sweptFileRow['audience'] !== null ? (string)$sweptFileRow['audience'] : null,
            $sweptFileRow['rootFolderName'] !== null ? (string)$sweptFileRow['rootFolderName'] : null,
            false
        );
        return $depth !== DriveContentIndexSettings::DEPTH_OFF;
    }

    /**
     * The next files after `$afterNodeId` by id (trashed and system ones included, so the place moves over them), with
     * their current blob, space, the name of their root folder (null for a file at the root) and whether a task row
     * exists for them
     *
     * @return array<int, array<string, mixed>> rows `id`, `driveSpaceId`, `name`, `isTrashed`, `isSystem`, `driveBlobId`,
     *     `blobState`, `storageKey`, `contentType`, `spaceKind`, `audience`, `rootFolderName`, `hasTask`
     */
    protected function findSweptFileRows(int $afterNodeId, int $limit): array
    {
        $nodeTableName = DBDriveNodeModel::getTableName();
        return EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'WITH RECURSIVE "batch" AS (
                SELECT "id", "driveSpaceId", "parentNodeId", "name", "currentVersionId", "isSystem", "trashedAt" FROM "' . $nodeTableName . '"
                WHERE "nodeType" = ? AND "id" > ? ORDER BY "id" LIMIT ' . max(1, $limit) . '
             ), "chain" AS (
                SELECT "batch"."id" AS "fileId", "batch"."parentNodeId" AS "ancestorId" FROM "batch" WHERE "batch"."parentNodeId" IS NOT NULL
                UNION ALL
                SELECT "chain"."fileId", "ancestor"."parentNodeId" FROM "chain"
                    JOIN "' . $nodeTableName . '" "ancestor" ON "ancestor"."id" = "chain"."ancestorId" WHERE "ancestor"."parentNodeId" IS NOT NULL
             )
             SELECT "batch"."id", "batch"."driveSpaceId", "batch"."name", "batch"."trashedAt" IS NOT NULL AS "isTrashed", "batch"."isSystem",
                "blob"."id" AS "driveBlobId", "blob"."state" AS "blobState", "blob"."storageKey", "blob"."contentType",
                "space"."spaceKind", "space"."audience",
                (SELECT "rootFolder"."name" FROM "chain"
                    JOIN "' . $nodeTableName . '" "rootFolder" ON "rootFolder"."id" = "chain"."ancestorId"
                    JOIN "' . $nodeTableName . '" "root" ON "root"."id" = "rootFolder"."parentNodeId"
                    WHERE "chain"."fileId" = "batch"."id" AND "root"."parentNodeId" IS NULL LIMIT 1) AS "rootFolderName",
                EXISTS (SELECT 1 FROM "' . DBDriveIndexTaskModel::getTableName() . '" "task" WHERE "task"."driveNodeId" = "batch"."id") AS "hasTask"
             FROM "batch"
                LEFT JOIN "' . DBDriveFileVersionModel::getTableName() . '" "version" ON "version"."id" = "batch"."currentVersionId"
                LEFT JOIN "' . DBDriveBlobModel::getTableName() . '" "blob" ON "blob"."id" = "version"."driveBlobId"
                LEFT JOIN "' . DBDriveSpaceModel::getTableName() . '" "space" ON "space"."id" = "batch"."driveSpaceId"
             ORDER BY "batch"."id"',
            [DriveNode::NODE_TYPE_FILE, $afterNodeId]
        );
    }

    /**
     * The stored texts of the candidates that are indexed by their facts, at depth `content` and of an extractable
     * type, read together; a blob without a stored text maps to null
     *
     * @param array<int, array<string, mixed>> $candidateRows by node id (method-local)
     * @param array<int, string> $factsPointIdsByNodeId
     * @param array<string, bool> $indexedFactsPointIds
     * @return array<int, DriveDocumentText|null> by blob id (method-local lookup)
     */
    protected function findStoredTextsOfCandidates(array $candidateRows, array $factsPointIdsByNodeId, array $indexedFactsPointIds, DriveContentIndexSettings $driveContentIndexSettings): array
    {
        $driveDocumentTextService = $this->getDriveDocumentTextService();
        $driveBlobs = [];
        foreach ($candidateRows as $driveNodeId => $candidateRow) {
            $depth = $driveContentIndexSettings->findDepth((string)$candidateRow['spaceKind'], $candidateRow['audience'] !== null ? (string)$candidateRow['audience'] : null, $candidateRow['rootFolderName'] !== null ? (string)$candidateRow['rootFolderName'] : null, false);
            if ($depth !== DriveContentIndexSettings::DEPTH_CONTENT || !isset($indexedFactsPointIds[$factsPointIdsByNodeId[$driveNodeId]])
                || !$driveDocumentTextService->isTextExtractable($candidateRow['contentType'] !== null ? (string)$candidateRow['contentType'] : null, (string)$candidateRow['name'])) {
                continue;
            }
            $driveBlob = new DriveBlob();
            $driveBlob->id = (int)$candidateRow['driveBlobId'];
            $driveBlob->storageKey = (string)$candidateRow['storageKey'];
            $driveBlobs[(int)$driveBlob->id] = $driveBlob;
        }
        if ($driveBlobs === []) {
            return [];
        }
        $driveBlobDocumentTexts = $driveDocumentTextService->findTextsOfBlobs(array_values($driveBlobs));
        $storedTextsByBlobId = [];
        foreach (array_keys($driveBlobs) as $driveBlobId) {
            $storedTextsByBlobId[$driveBlobId] = $driveBlobDocumentTexts->findTextOfBlob($driveBlobId);
        }
        return $storedTextsByBlobId;
    }

    /** The stored state of the self-healing; an empty one when none is stored or the store cannot be read */
    public function findHealingState(): DriveIndexHealingState
    {
        try {
            $storedJson = $this->getDriveBlobsService()->getObjectStorage()->getObjectContent(self::STATE_STORAGE_KEY);
        } catch (Throwable) {
            $storedJson = null;
        }
        return DriveIndexHealingState::fromStoredJson(is_string($storedJson) ? $storedJson : null);
    }

    /**
     * Stores the state and reads it back. A failing write, or a store that answers another object than the one just
     * written (a cache or a lagging replica in front of the bucket: the next run would start at the old cursor), is
     * logged and answered; null when the state reads back as written. A second maintenance run of the tenant writing
     * between the two calls shows the same way.
     */
    protected function storeHealingState(DriveIndexHealingState $driveIndexHealingState): ?string
    {
        $storedJson = $driveIndexHealingState->toStoredJson();
        try {
            $objectStorage = $this->getDriveBlobsService()->getObjectStorage();
            $objectStorage->putObject(self::STATE_STORAGE_KEY, $storedJson, 'application/json');
            $readBackJson = $objectStorage->getObjectContent(self::STATE_STORAGE_KEY);
        } catch (Throwable $throwable) {
            $stateStoreProblem = 'the state was not stored: ' . substr($throwable->getMessage(), 0, 300);
            DDDService::instance()->getLogger()->warning('[CloudDrive] content index self-healing: ' . $stateStoreProblem);
            return $stateStoreProblem;
        }
        if ($readBackJson === $storedJson) {
            return null;
        }
        $readBackState = DriveIndexHealingState::fromStoredJson(is_string($readBackJson) ? $readBackJson : null);
        $stateStoreProblem = sprintf(
            'the store answers another state than the one written (%s): cursor %d written, %d read back; the next run starts at the cursor it reads',
            self::STATE_STORAGE_KEY,
            $driveIndexHealingState->sweepAfterNodeId,
            $readBackState->sweepAfterNodeId
        );
        DDDService::instance()->getLogger()->warning('[CloudDrive] content index self-healing: ' . $stateStoreProblem);
        return $stateStoreProblem;
    }

    /** The log of the provisioning and dimension lines (a test records them) */
    protected function getLogger(): LoggerInterface
    {
        return DDDService::instance()->getLogger();
    }

    protected function getDriveContentIndexService(): DriveContentIndexService
    {
        /** @var DriveContentIndexService $driveContentIndexService */
        $driveContentIndexService = DDDService::instance()->getService(DriveContentIndexService::class);
        return $driveContentIndexService;
    }

    protected function getDriveIndexTasksService(): DriveIndexTasksService
    {
        /** @var DriveIndexTasksService $driveIndexTasksService */
        $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
        return $driveIndexTasksService;
    }

    protected function getDriveDocumentTextService(): DriveDocumentTextService
    {
        /** @var DriveDocumentTextService $driveDocumentTextService */
        $driveDocumentTextService = DDDService::instance()->getService(DriveDocumentTextService::class);
        return $driveDocumentTextService;
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }
}
