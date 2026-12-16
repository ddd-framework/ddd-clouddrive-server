<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveBlobCaption;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexDepthRule;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPoint;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPoints;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveQueryEmbedding;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveTextChunks;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndex;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveFakeTextEmbedder;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveIndexPointReader;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveNoContentIndex;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveOpenAiCompatibleTextEmbedder;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveQdrantContentIndex;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveSparseTextEncoder;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveTextChunker;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveTextEmbedder;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Infrastructure\Services\Service;
use Psr\Log\LogLevel;
use Throwable;

/**
 * The content index of the drive (plan 14): the engine and the embedder of the active tenant (both by setting, built
 * here: {@see createContentIndex()}, {@see createTextEmbedder()}), the `drive_index` job that brings a node's points in
 * line with PostgreSQL ({@see runTaskById()}), the query vector of a search ({@see embedQuery()}) and the operator's
 * provisioning. PostgreSQL stays the truth: the index holds no rights and no text; every hit is checked again when the
 * search reads it ({@see DriveContentSearchService}).
 */
class DriveContentIndexService extends Service
{
    /** The objects of the index next to a blob start with `<storageKey>.index-` (deleted with the blob) */
    public const string INDEX_OBJECT_INFIX = '.index-';

    public const string EMBEDDINGS_OBJECT_INFIX = '.index-embeddings-';

    /** Seconds a query vector is cached (per tenant and profile) */
    public const int QUERY_VECTOR_CACHE_SECONDS = 600;

    public const string QUERY_VECTOR_CACHE_KEY_PREFIX = 'clouddrive.indexQueryVector.';

    /**
     * Seconds a query whose vector did not come in time answers by words and name at once (per tenant, profile and
     * query): a repeated or parallel call never queues another request at a busy embedder
     */
    public const int QUERY_SKIP_CACHE_SECONDS = 30;

    public const string QUERY_SKIP_CACHE_KEY_PREFIX = 'clouddrive.indexQuerySkipped.';

    /**
     * Seconds every query answers by words and name at once after the query embedder REFUSED or failed a call (an
     * answer of 4xx or 5xx, a connection failure; not a slow answer): no request is sent meanwhile, the cause is logged
     * once when the pause starts. Per embedder URL and profile.
     */
    public const int QUERY_EMBEDDER_FAILURE_PAUSE_SECONDS = 15;

    public const string QUERY_EMBEDDER_FAILURE_PAUSE_KEY_PREFIX = 'clouddrive.queryEmbedderPaused.';

    /** When the query embedder last answered a vector (per embedder and profile, every tenant): a cold model is detected */
    public const string QUERY_EMBEDDER_LAST_ANSWER_KEY_PREFIX = 'clouddrive.queryEmbedderLastAnswer.';

    /**
     * Seconds the index tasks send no document vector request after the document embedder REFUSED or failed a call
     * (not a slow answer): a file's task writes its facts and words without the vectors and leaves them to its CONTENT
     * task; a CONTENT task is put back for these seconds without an attempt counted. Per embedder URL and profile.
     */
    public const int DOCUMENT_EMBEDDER_FAILURE_PAUSE_SECONDS = 15;

    public const string DOCUMENT_EMBEDDER_FAILURE_PAUSE_KEY_PREFIX = 'clouddrive.documentEmbedderPaused.';

    public const string QUERY_EMBEDDER_SHARED_LANE_LOGGED_KEY = 'clouddrive.queryEmbedderSharesIndexLane';

    /** Seconds the measured seconds per passage of the embedder are kept (the size of the next run's first batch) */
    public const int EMBEDDER_RATE_CACHE_SECONDS = 3600;

    public const string EMBEDDER_RATE_CACHE_KEY_PREFIX = 'clouddrive.embedderSecondsPerPassage.';

    /**
     * Seconds the last measured seconds per passage of one embedder (its URL and embedding profile) are kept in the
     * cache for every worker and tenant: a file's first batch is sized from it
     */
    public const int EMBEDDER_URL_RATE_CACHE_SECONDS = 600;

    /** Platform key prefix of that figure (no tenant: the embedder is the platform's) */
    public const string EMBEDDER_URL_RATE_CACHE_KEY_PREFIX = 'clouddrive.embedderUrlSecondsPerPassage.';

    /**
     * The passages of a first batch while no seconds per passage are known at all (no earlier batch of this worker,
     * nothing in the cache) and batches are bounded by time (`embedder.maxBatchSeconds`)
     */
    public const int FIRST_BATCH_SIZE_WITHOUT_MEASUREMENT = 4;

    /**
     * @var array<string, float> The last measured seconds per passage by embedder rate key ({@see buildEmbedderRateKey()}):
     *     this worker's own figure, kept across files and tenants (a property of the platform's embedder, no tenant data)
     */
    protected array $measuredSecondsPerPassageByEmbedderRateKey = [];

    public function getSettings(): DriveContentIndexSettings
    {
        return DriveContentIndexSettings::fromConfig();
    }

    /** Seconds one call to the search service may take in a job */
    public const float JOB_ENGINE_TIMEOUT_SECONDS = 10.0;

    /** Seconds one call to the search service may take while a person waits for a search */
    public const float SEARCH_ENGINE_TIMEOUT_SECONDS = 3.0;

    /** The engine of the active tenant's active slot; `none` when off or not configured */
    public function createContentIndex(?DriveContentIndexSettings $driveContentIndexSettings = null, float $timeoutSeconds = self::JOB_ENGINE_TIMEOUT_SECONDS): DriveContentIndex
    {
        $driveContentIndexSettings ??= $this->getSettings();
        $tenantId = DriveTenantContextService::instance()->getActiveTenantIdOrDefault();
        $qdrantUrl = DriveContentIndexSettings::findQdrantUrl();
        if ($driveContentIndexSettings->engine !== DriveContentIndexSettings::ENGINE_QDRANT || $qdrantUrl === null) {
            return new DriveNoContentIndex($tenantId);
        }
        return new DriveQdrantContentIndex($qdrantUrl, $this->findQdrantApiKey(), $driveContentIndexSettings->buildCollectionName($tenantId), $tenantId, $timeoutSeconds);
    }

    /** The embedder of the settings (the index's: `PLATFORM_CLOUDDRIVE_EMBEDDER_URL`); null for `none` or an adapter without its URL */
    public function createTextEmbedder(?DriveContentIndexSettings $driveContentIndexSettings = null): ?DriveTextEmbedder
    {
        return $this->createTextEmbedderForUrl($driveContentIndexSettings ?? $this->getSettings(), DriveContentIndexSettings::findEmbedderUrl());
    }

    /**
     * The embedder of query vectors: `PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL` when it is set (an embedder of their own
     * with the same model and settings: the same vector space), else the index's embedder ({@see createTextEmbedder()})
     */
    public function createQueryTextEmbedder(?DriveContentIndexSettings $driveContentIndexSettings = null): ?DriveTextEmbedder
    {
        return $this->createTextEmbedderForUrl($driveContentIndexSettings ?? $this->getSettings(), DriveContentIndexSettings::findQueryEmbedderUrl());
    }

    /** The embedder of the settings at `$embedderUrl`; null for `none` or without a URL (the fake adapter needs none) */
    protected function createTextEmbedderForUrl(DriveContentIndexSettings $driveContentIndexSettings, ?string $embedderUrl): ?DriveTextEmbedder
    {
        if ($driveContentIndexSettings->embedderAdapter === DriveContentIndexSettings::EMBEDDER_FAKE) {
            return new DriveFakeTextEmbedder($driveContentIndexSettings->dimensions);
        }
        if ($driveContentIndexSettings->embedderAdapter !== DriveContentIndexSettings::EMBEDDER_OPEN_AI_COMPATIBLE || $embedderUrl === null) {
            return null;
        }
        $embedderApiKey = trim((string)(Config::getEnv(DriveContentIndexSettings::EMBEDDER_API_KEY_ENV_NAME) ?: ''));
        return new DriveOpenAiCompatibleTextEmbedder($embedderUrl, $embedderApiKey !== '' ? $embedderApiKey : null, $driveContentIndexSettings->embedderModel, $driveContentIndexSettings->dimensions, $driveContentIndexSettings->isEmbedderLeavingCluster);
    }

    /**
     * Runs one task (the `drive_index` job): claims it (with `freshFirst` the most urgent waiting task,
     * {@see DriveIndexTasksService::claimNextTask()}; with `$isNamedTaskOnly` this task or none), brings the index in
     * line, ends it. A file whose passages are
     * not all embedded after `maxPassagesPerTaskRun` keeps its progress next to the blob and its task is queued again
     * behind the other jobs ({@see DriveIndexTasksService::requeueTask()}), so a large file never holds the queue. The
     * search service or the embedder not answering puts the task back with a short back-off, no attempt counted
     * ({@see DriveIndexTasksService::deferTask()}); when the tenant's collection is not provisioned or the index not
     * configured, the task is FAILED (the provisioning and the reconcile run take it up again).
     *
     * @throws DriveContentIndexUnavailableException
     */
    public function runTaskById(int $driveIndexTaskId, bool $isNamedTaskOnly = false): void
    {
        $driveIndexTasksService = $this->getDriveIndexTasksService();
        if (!$driveIndexTasksService->isTaskTablePresent()) {
            return;
        }
        $driveContentIndexSettings = $this->getSettings();
        // fresh first: the job runs the most urgent waiting task, not only the one it was sent for
        $driveIndexTask = $driveContentIndexSettings->isFreshFirst && !$isNamedTaskOnly
            ? $driveIndexTasksService->claimNextTask($driveIndexTaskId)
            : $driveIndexTasksService->claimTask($driveIndexTaskId);
        if ($driveIndexTask === null) {
            return;
        }
        if (!$driveContentIndexSettings->isActive()) {
            // switched off meanwhile: nothing is owed any more
            $driveIndexTasksService->finishTask($driveIndexTask);
            return;
        }
        try {
            if ($this->runTaskSlice($driveIndexTask, $driveContentIndexSettings)) {
                $driveIndexTasksService->finishTask($driveIndexTask);
            } else {
                $driveIndexTasksService->requeueTask($driveIndexTask);
            }
        } catch (DriveContentIndexUnavailableException $exception) {
            if (in_array($exception->reasonCode, DriveIndexTask::TRANSIENT_REASON_CODES, true)) {
                if ($exception->reasonCode === DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE && !$exception->isTimeout) {
                    $this->pauseDocumentEmbedderAfterFailure($driveContentIndexSettings, $exception);
                }
                // passes by itself: back after a short back-off, no attempt counted, no retry of the queue
                $driveIndexTasksService->deferTask($driveIndexTask, $exception->reasonCode);
                return;
            }
            $isGivenUp = in_array($exception->reasonCode, [DriveContentIndexUnavailableException::REASON_NOT_PROVISIONED, DriveContentIndexUnavailableException::REASON_NOT_CONFIGURED], true)
                ? $driveIndexTasksService->recordFailedAttempt($driveIndexTask, $exception->reasonCode, 1)
                : $driveIndexTasksService->recordFailedAttempt($driveIndexTask, $exception->reasonCode, $driveContentIndexSettings->taskMaxAttempts);
            if (!$isGivenUp) {
                throw $exception;
            }
            $this->logIndexFailure($exception, $driveIndexTask);
        } catch (Throwable $throwable) {
            $driveIndexTasksService->recordFailedAttempt($driveIndexTask, 'FAILED: ' . $throwable::class, 1);
            $this->logIndexFailure($throwable, $driveIndexTask);
        }
    }

    /**
     * Brings the index in line with PostgreSQL for one task, a file's passages all in this call (as up to 3.5.0;
     * {@see runTaskSlice()} with `$isSliced` false). The `drive_index` job runs {@see runTaskSlice()}.
     *
     * @throws DriveContentIndexUnavailableException
     */
    public function runTask(DriveIndexTask $driveIndexTask, DriveContentIndexSettings $driveContentIndexSettings): void
    {
        $this->runTaskSlice($driveIndexTask, $driveContentIndexSettings, false);
    }

    /**
     * Brings the index in line with PostgreSQL for one task: a space erased (its points deleted) or to be indexed
     * again (a task for each of its files); a node gone (its points and those below it deleted), a folder (a task for
     * each file below it, or their points deleted when it is trashed), a file ({@see indexFileSlice()}). With
     * `$isSliced` false when a slice of a file's passages was embedded and more are owed (the task is queued again);
     * true when the task is done.
     *
     * @throws DriveContentIndexUnavailableException
     */
    public function runTaskSlice(DriveIndexTask $driveIndexTask, DriveContentIndexSettings $driveContentIndexSettings, bool $isSliced = true): bool
    {
        $driveContentIndex = $this->createContentIndex($driveContentIndexSettings);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            if ($driveIndexTask->scope === DriveIndexTask::SCOPE_SPACE) {
                $driveSpace = $this->getDriveSpacesService()->find((int)$driveIndexTask->driveSpaceId, false);
                if (!$driveSpace instanceof DriveSpace) {
                    $driveContentIndex->deletePointsOfSpace((int)$driveIndexTask->driveSpaceId);
                    return true;
                }
                // a whole space indexed again is a backfill: its files never overtake the changes people make
                $this->getDriveIndexTasksService()->writeTasksForFilesOfSpace((int)$driveSpace->id, DriveIndexTask::PRIORITY_BACKFILL);
                return true;
            }
            $driveNode = $this->getDriveNodesService()->find((int)$driveIndexTask->driveNodeId, false);
            if (!$driveNode instanceof DriveNode || (int)$driveNode->driveSpaceId !== (int)$driveIndexTask->driveSpaceId) {
                $driveContentIndex->deletePointsOfNode((int)$driveIndexTask->driveNodeId);
                $driveContentIndex->deletePointsBelowFolder((int)$driveIndexTask->driveNodeId);
                return true;
            }
            if ($driveNode->isFolder()) {
                if ($driveNode->trashedAt !== null) {
                    $driveContentIndex->deletePointsBelowFolder((int)$driveNode->id);
                } else {
                    $this->getDriveIndexTasksService()->writeTasksForFilesBelowFolder((int)$driveNode->driveSpaceId, (int)$driveNode->id, (int)($driveIndexTask->priority ?? DriveIndexTask::PRIORITY_CHANGE));
                }
                return true;
            }
            if (!$driveNode->isFile()) {
                $driveContentIndex->deletePointsOfNode((int)$driveNode->id);
                return true;
            }
            return $this->indexFileSlice($driveNode, $driveContentIndex, $driveContentIndexSettings, $isSliced, $driveIndexTask);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    /**
     * The points of one file, its passages all in this call (as up to 3.5.0; {@see indexFileSlice()} with `$isSliced`
     * false)
     *
     * @throws DriveContentIndexUnavailableException
     */
    public function indexFile(DriveNode $driveNode, DriveContentIndex $driveContentIndex, DriveContentIndexSettings $driveContentIndexSettings): void
    {
        $this->indexFileSlice($driveNode, $driveContentIndex, $driveContentIndexSettings, false);
    }

    /**
     * The points of one file: none when it is trashed (or below a trashed folder), in a system folder, in a place of
     * depth `off`, or without a released current blob; else its `FACTS` point and, at depth `content` with a ready
     * `TEXT`, one `CONTENT` point per passage. A missing `TEXT` is asked for on `drive_derive` (its job brings the
     * task back). Points of another blob, text or chunk count are deleted after the write.
     *
     * No vector is made twice (`reuseVectors`): the facts point keeps its stored vector while its embedded text is the
     * same, a passage takes the vector stored next to its blob, of the file's previous version or of the same
     * passage earlier in the file ({@see collectChunkVectors()}). Passages past `chunk.maxDensePerFile` get no new
     * vector (found by their words, marked `isDenseSkipped`).
     *
     * With `$driveIndexTask` and `factsFirst` (the `drive_index` job): a `NODE` task writes every point at once —
     * the facts with their vector, the passages by their words with the vectors already known — and leaves the vectors
     * still owed to a task of scope `CONTENT` ({@see DriveIndexTasksService::writeContentTask()}); that task makes at
     * most `maxPassagesPerTaskRun` vectors within `maxSecondsPerTaskRun` per call, writes the file's points again and
     * answers false while some are owed (it is queued again).
     *
     * Without `factsFirst` (or without a task) and with `$isSliced`, as up to 3.9.x: the vectors are made in slices of
     * at most `maxPassagesPerTaskRun` (and `maxSecondsPerTaskRun`) per call; while some are owed the vectors made so
     * far are stored next to the blob (the `EMBEDDINGS` object of the profile, keyed by the text's hash), the index is
     * not touched (no half file is searchable) and the answer is false; the call that makes the last vectors writes
     * every point and deletes the stale ones. A new version is a new blob with its own object: the old version's
     * points are replaced only when the new version is complete.
     *
     * @return bool true when the file's points are written (or deleted) and this task owes nothing more, false when
     *     more slices are owed
     * @throws DriveContentIndexUnavailableException
     */
    public function indexFileSlice(DriveNode $driveNode, DriveContentIndex $driveContentIndex, DriveContentIndexSettings $driveContentIndexSettings, bool $isSliced = true, ?DriveIndexTask $driveIndexTask = null): bool
    {
        $driveSpace = $this->getDriveSpacesService()->find((int)$driveNode->driveSpaceId, false);
        $ancestorNodes = array_values($this->getDriveNodesService()->findAncestors($driveNode)->getElements());
        $isSystem = (bool)$driveNode->isSystem;
        $isTrashed = $driveNode->trashedAt !== null;
        $pathSegments = [];
        foreach ($ancestorNodes as $ancestorNode) {
            $isSystem = $isSystem || (bool)$ancestorNode->isSystem;
            $isTrashed = $isTrashed || $ancestorNode->trashedAt !== null;
            if (!$ancestorNode->isRoot()) {
                $pathSegments[] = (string)$ancestorNode->name;
            }
        }
        $rootFolderName = $pathSegments[0] ?? null;
        $driveIndexDepthRule = $driveContentIndexSettings->findPlaceRule(
            $driveSpace instanceof DriveSpace ? $driveSpace->spaceKind : null,
            $driveSpace instanceof DriveSpace ? $driveSpace->audience : null,
            $rootFolderName,
            $isSystem
        );
        $driveBlob = $this->findCurrentReleasedBlob($driveNode);
        if (!$driveSpace instanceof DriveSpace || $isTrashed || $driveIndexDepthRule->depth === DriveContentIndexSettings::DEPTH_OFF || $driveBlob === null) {
            $driveContentIndex->deletePointsOfNode((int)$driveNode->id);
            return true;
        }
        $isFactsFirst = $isSliced && $driveIndexTask !== null && $driveContentIndexSettings->isFactsFirst;
        $isContentTask = $isFactsFirst && $driveIndexTask->scope === DriveIndexTask::SCOPE_CONTENT;
        $driveTextEmbedder = $this->createTextEmbedder($driveContentIndexSettings);
        // a file's text never leaves the cluster: an embedder marked as outside it makes no document vectors
        $isDenseAllowed = $driveTextEmbedder !== null && !$driveTextEmbedder->isLeavingCluster();
        // the embedder refused a call moments ago: a NODE task writes facts and words without asking it, a CONTENT
        // task (only vectors) is put back without an attempt ({@see runTaskById()})
        $isDocumentEmbedderPaused = $isFactsFirst && $isDenseAllowed && $this->isDocumentEmbedderPaused($driveContentIndexSettings);
        if ($isContentTask && $isDocumentEmbedderPaused) {
            throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE, 'The document embedder failed moments ago; the vectors of this file wait for the end of its pause.');
        }
        $tenantId = $driveContentIndex->getTenantId();
        $factsPointId = DriveIndexPoint::buildPointId($tenantId, (int)$driveNode->id, DriveIndexPointPayload::KIND_FACTS, 0);
        // the file's facts point as indexed: its vector, and the blob the file was indexed from (vector reuse)
        $indexedFactsPoint = $isDenseAllowed && $driveContentIndexSettings->isVectorReuseEnabled ? $this->findIndexedPoint($driveContentIndex, $factsPointId) : null;
        // a picture's machine caption (the host's vision model, K20) joins its facts beside the description people write
        $driveBlobCaption = DriveBlobDerivativesService::isPictureSourceContentType($driveBlob->contentType) ? $this->findCaptionOfBlob((int)$driveBlob->id) : null;
        $basePayload = $this->buildBasePayload($driveNode, $driveBlob, $ancestorNodes, $tenantId, $driveBlobCaption);
        // the passages first: while slices are owed (without factsFirst) nothing else is embedded or written
        $contentPoints = new DriveIndexPoints();
        $owedPassageCount = 0;
        if ($driveIndexDepthRule->depth === DriveContentIndexSettings::DEPTH_CONTENT) {
            if ($isFactsFirst) {
                // a NODE task makes no passage vector (its CONTENT task does), a CONTENT task a bounded slice
                $maxPassagesToEmbed = $isContentTask ? ($driveContentIndexSettings->maxPassagesPerTaskRun > 0 ? $driveContentIndexSettings->maxPassagesPerTaskRun : null) : 0;
                $maxSecondsToEmbed = $driveContentIndexSettings->maxSecondsPerTaskRun;
            } else {
                $isSlicedRun = $isSliced && DriveCallContextService::instance()->isDerivedObjectWriteAllowed();
                $maxPassagesToEmbed = $isSlicedRun && $driveContentIndexSettings->maxPassagesPerTaskRun > 0 ? $driveContentIndexSettings->maxPassagesPerTaskRun : null;
                $maxSecondsToEmbed = $isSlicedRun ? $driveContentIndexSettings->maxSecondsPerTaskRun : 0;
            }
            $owedPassageCount = $this->addContentPointsWithinBudget(
                $contentPoints,
                $driveNode,
                $driveBlob,
                $basePayload,
                $driveContentIndexSettings,
                $isDenseAllowed ? $driveTextEmbedder : null,
                $maxPassagesToEmbed,
                $maxSecondsToEmbed,
                $driveContentIndexSettings->isVectorReuseEnabled ? $this->findPreviousVersionBlobId($driveNode, (int)$driveBlob->id) : null,
                $isDenseAllowed && $driveContentIndexSettings->isVectorReuseEnabled ? $driveContentIndex : null
            );
            if (!$isFactsFirst && $owedPassageCount > 0) {
                return false;
            }
        }
        $driveIndexPoints = new DriveIndexPoints();
        $factsText = trim(implode(' / ', [...$pathSegments, (string)$driveNode->name]) . "\n" . (string)$driveNode->description . "\n" . str_replace(',', ' ', (string)$driveNode->tags));
        if ($driveBlobCaption !== null) {
            $factsText .= "\n" . $driveBlobCaption->buildFactsText();
        }
        $factsPoint = new DriveIndexPoint();
        $factsPoint->pointId = $factsPointId;
        $factsPoint->payload = clone $basePayload;
        $factsPoint->payload->kind = DriveIndexPointPayload::KIND_FACTS;
        $factsPoint->sparseVector = DriveSparseTextEncoder::encode($factsText);
        $isFactsVectorOwed = false;
        if ($isDenseAllowed) {
            $factsInput = $driveContentIndexSettings->documentPrefix . $factsText;
            $factsInputSha256 = static::buildDenseInputSha256($factsInput, $driveContentIndexSettings);
            $isIndexedVectorKept = $indexedFactsPoint !== null
                && $indexedFactsPoint->payload->denseInputSha256 === $factsInputSha256
                && is_array($indexedFactsPoint->denseVector)
                && count($indexedFactsPoint->denseVector) === $driveContentIndexSettings->dimensions;
            if ($isIndexedVectorKept) {
                $factsPoint->denseVector = $indexedFactsPoint->denseVector;
            } elseif ($isFactsFirst && !$isContentTask && $isDocumentEmbedderPaused) {
                $isFactsVectorOwed = true;
            } else {
                try {
                    $factsPoint->denseVector = static::embedBatchRetryingInHalvesOnTimeout($driveTextEmbedder, [$factsInput], (float)$driveContentIndexSettings->embedderTimeoutSeconds)[0];
                } catch (DriveContentIndexUnavailableException $exception) {
                    if (!$isFactsFirst || $isContentTask || $exception->reasonCode !== DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE) {
                        throw $exception;
                    }
                    // facts first: the words are written now, the vector is owed to the file's CONTENT task
                    if (!$exception->isTimeout) {
                        $this->pauseDocumentEmbedderAfterFailure($driveContentIndexSettings, $exception);
                    }
                    $isFactsVectorOwed = true;
                }
            }
            if (!$isFactsVectorOwed) {
                $factsPoint->payload->denseInputSha256 = $factsInputSha256;
            }
        }
        $driveIndexPoints->add($factsPoint);
        foreach ($contentPoints->getElements() as $contentPoint) {
            $driveIndexPoints->add($contentPoint);
        }
        $driveContentIndex->upsertPoints($driveIndexPoints);
        $keptPointIds = [];
        foreach ($driveIndexPoints->getElements() as $driveIndexPoint) {
            $keptPointIds[] = $driveIndexPoint->pointId;
        }
        $driveContentIndex->deletePointsOfNode((int)$driveNode->id, $keptPointIds);
        if ($isFactsFirst && ($owedPassageCount > 0 || $isFactsVectorOwed)) {
            if ($isContentTask) {
                // more vectors are owed: this CONTENT task is queued again behind the other jobs
                return false;
            }
            $this->getDriveIndexTasksService()->writeContentTask((int)$driveNode->driveSpaceId, (int)$driveNode->id, (int)($driveIndexTask->priority ?? DriveIndexTask::PRIORITY_CHANGE));
        }
        return true;
    }

    /**
     * The blob of the file's newest other version (the version a new upload replaced), null without one: the vectors
     * of its unchanged passages are reused ({@see collectChunkVectors()})
     */
    protected function findPreviousVersionBlobId(DriveNode $driveNode, int $currentDriveBlobId): ?int
    {
        try {
            $driveBlobId = EntityManagerFactory::getInstance()->getConnection()->fetchOne(
                'SELECT "driveBlobId" FROM "' . DBDriveFileVersionModel::getTableName() . '" WHERE "driveNodeId" = ? AND "driveBlobId" <> ? ORDER BY "versionNumber" DESC, "id" DESC LIMIT 1',
                [(int)$driveNode->id, $currentDriveBlobId]
            );
        } catch (Throwable) {
            return null;
        }
        return $driveBlobId !== false && $driveBlobId !== null ? (int)$driveBlobId : null;
    }

    /** The sha256 of the embedding profile and the text a dense vector is made from: the same value, the same vector */
    public static function buildDenseInputSha256(string $embeddedText, DriveContentIndexSettings $driveContentIndexSettings): string
    {
        return hash('sha256', $driveContentIndexSettings->getEmbeddingProfileKey() . "\n" . $embeddedText);
    }

    /**
     * The stored point of the index with its dense vector; null when the engine cannot answer stored points
     * ({@see DriveIndexPointReader}), the point is not stored, or the engine failed (the reuse is an optimisation: the
     * write that follows meets a failure itself)
     */
    protected function findIndexedPoint(DriveContentIndex $driveContentIndex, string $pointId): ?DriveIndexPoint
    {
        if (!$driveContentIndex instanceof DriveIndexPointReader) {
            return null;
        }
        try {
            foreach ($driveContentIndex->findPointsWithDenseVector([$pointId])->getElements() as $driveIndexPoint) {
                if ($driveIndexPoint->pointId === $pointId) {
                    return $driveIndexPoint;
                }
            }
        } catch (Throwable) {
        }
        return null;
    }

    /**
     * The query vector of a search ({@see embedQueryWithinDeadline()} with the meaning deadline of the settings); null
     * without an embedder or when it did not answer in time.
     *
     * @return float[]|null
     */
    public function embedQuery(string $query, DriveContentIndexSettings $driveContentIndexSettings): ?array
    {
        return $this->embedQueryWithinDeadline($query, $driveContentIndexSettings, $driveContentIndexSettings->meaningDeadlineMilliseconds / 1000)->vector;
    }

    /**
     * The query vector of a search: one attempt at the query embedder, never a retry, within the smaller of
     * `queryTimeoutSeconds` and `$deadlineSeconds`; cached for {@see QUERY_VECTOR_CACHE_SECONDS} under a key with the
     * tenant and the profile (one vector per query across spaces, mounts and calls). A call that did not answer in
     * time (or failed) is skipped with its reason, and the same query is skipped at once for
     * {@see QUERY_SKIP_CACHE_SECONDS} (no queue of query requests at a busy embedder). Without an embedder: no vector,
     * not skipped.
     */
    public function embedQueryWithinDeadline(string $query, DriveContentIndexSettings $driveContentIndexSettings, float $deadlineSeconds): DriveQueryEmbedding
    {
        $driveTextEmbedder = $this->createQueryTextEmbedder($driveContentIndexSettings);
        if ($driveTextEmbedder === null) {
            return new DriveQueryEmbedding();
        }
        $driveTenantContextService = DriveTenantContextService::instance();
        // the prefix is part of the key: a changed instruction never answers a vector made with the old one
        $querySuffix = $driveContentIndexSettings->getEmbeddingProfileKey() . '.' . sha1($driveContentIndexSettings->queryPrefix . "\0" . $query);
        $cacheKey = $driveTenantContextService->buildCacheKey(self::QUERY_VECTOR_CACHE_KEY_PREFIX . $querySuffix);
        $skipCacheKey = $driveTenantContextService->buildCacheKey(self::QUERY_SKIP_CACHE_KEY_PREFIX . $querySuffix);
        try {
            $cachedVector = Cache::instance()->get($cacheKey);
            if (is_array($cachedVector) && count($cachedVector) === $driveContentIndexSettings->dimensions) {
                return DriveQueryEmbedding::withVector($cachedVector);
            }
            $cachedSkippedReason = Cache::instance()->get($skipCacheKey);
            if (is_string($cachedSkippedReason) && $cachedSkippedReason !== '') {
                return DriveQueryEmbedding::skipped($cachedSkippedReason);
            }
        } catch (Throwable) {
            // a cache outage only costs the call
        }
        if (trim($query) === '') {
            // nothing to embed: words and name only, no request
            return DriveQueryEmbedding::skipped(DriveQueryEmbedding::SKIPPED_REASON_EMBEDDER_UNAVAILABLE);
        }
        $pauseCacheKey = self::QUERY_EMBEDDER_FAILURE_PAUSE_KEY_PREFIX . static::buildEmbedderRateKey(DriveContentIndexSettings::findQueryEmbedderUrl(), $driveContentIndexSettings->getEmbeddingProfileKey());
        try {
            if (Cache::instance()->get($pauseCacheKey)) {
                return DriveQueryEmbedding::skipped(DriveQueryEmbedding::SKIPPED_REASON_EMBEDDER_UNAVAILABLE);
            }
        } catch (Throwable) {
        }
        $this->logOnceWhenQueriesShareTheIndexLane($driveContentIndexSettings);
        $lastAnswerCacheKey = self::QUERY_EMBEDDER_LAST_ANSWER_KEY_PREFIX . static::buildEmbedderRateKey(DriveContentIndexSettings::findQueryEmbedderUrl(), $driveContentIndexSettings->getEmbeddingProfileKey());
        if ($this->isQueryEmbedderCold($lastAnswerCacheKey, $driveContentIndexSettings)) {
            // the first query after an idle time loads the model (field: DEADLINE after a restart): one longer attempt
            $deadlineSeconds = max($deadlineSeconds, $driveContentIndexSettings->meaningColdDeadlineMilliseconds / 1000);
            $timeoutSeconds = max(0.1, $deadlineSeconds);
        } else {
            $timeoutSeconds = max(0.1, min($driveContentIndexSettings->queryEmbedderTimeoutSeconds, $deadlineSeconds));
        }
        $startedAt = microtime(true);
        try {
            // one attempt, never a retry: a refusal or a failure answers by words at once
            $queryVector = $driveTextEmbedder->embedTexts([$driveContentIndexSettings->queryPrefix . $query], $timeoutSeconds)[0] ?? null;
            $skippedReason = is_array($queryVector) ? null : DriveQueryEmbedding::SKIPPED_REASON_EMBEDDER_UNAVAILABLE;
        } catch (DriveContentIndexUnavailableException $exception) {
            $queryVector = null;
            $skippedReason = $exception->isTimeout ? DriveQueryEmbedding::SKIPPED_REASON_DEADLINE : DriveQueryEmbedding::SKIPPED_REASON_EMBEDDER_UNAVAILABLE;
            if (!$exception->isTimeout) {
                $this->pauseQueryEmbedderAfterFailure($pauseCacheKey, $exception);
            }
        }
        if ($skippedReason === null && microtime(true) - $startedAt > $deadlineSeconds) {
            // answered, but past the deadline (a client without its own cap): kept for the next call, skipped now
            $skippedReason = DriveQueryEmbedding::SKIPPED_REASON_DEADLINE;
        }
        try {
            if (is_array($queryVector)) {
                Cache::instance()->set($cacheKey, $queryVector, self::QUERY_VECTOR_CACHE_SECONDS);
                Cache::instance()->set($lastAnswerCacheKey, time(), max(60, 2 * $driveContentIndexSettings->meaningColdAfterIdleSeconds));
            } elseif ($skippedReason !== null) {
                Cache::instance()->set($skipCacheKey, $skippedReason, self::QUERY_SKIP_CACHE_SECONDS);
            }
        } catch (Throwable) {
        }
        return $skippedReason !== null ? DriveQueryEmbedding::skipped($skippedReason) : DriveQueryEmbedding::withVector($queryVector);
    }

    /**
     * Whether the query embedder may hold no loaded model: no vector answered for `meaningColdAfterIdleSeconds` (or
     * none known: a fresh cache, a restart). False when the setting is 0 or the cache does not answer.
     */
    public function isQueryEmbedderCold(string $lastAnswerCacheKey, DriveContentIndexSettings $driveContentIndexSettings): bool
    {
        if ($driveContentIndexSettings->meaningColdAfterIdleSeconds <= 0) {
            return false;
        }
        try {
            $lastAnswerAt = Cache::instance()->get($lastAnswerCacheKey);
        } catch (Throwable) {
            return false;
        }
        return !is_int($lastAnswerAt) || time() - $lastAnswerAt > $driveContentIndexSettings->meaningColdAfterIdleSeconds;
    }

    /**
     * After a refusal or failure of the query embedder (not a timeout): every query answers by words for
     * {@see QUERY_EMBEDDER_FAILURE_PAUSE_SECONDS}; the cause is logged once, when the pause starts (a second process
     * that finds the pause set logs nothing)
     */
    /** Whether the document embedder is in its pause after a failure ({@see DOCUMENT_EMBEDDER_FAILURE_PAUSE_SECONDS}) */
    public function isDocumentEmbedderPaused(DriveContentIndexSettings $driveContentIndexSettings): bool
    {
        try {
            return (bool)Cache::instance()->get(static::buildDocumentEmbedderPauseCacheKey($driveContentIndexSettings));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Starts the document embedder's pause after a refusal or failure (logged once per pause); true when this call
     * started it, false when it was running already
     */
    public function pauseDocumentEmbedderAfterFailure(DriveContentIndexSettings $driveContentIndexSettings, DriveContentIndexUnavailableException $exception): bool
    {
        $pauseCacheKey = static::buildDocumentEmbedderPauseCacheKey($driveContentIndexSettings);
        try {
            if (Cache::instance()->get($pauseCacheKey)) {
                return false;
            }
            Cache::instance()->set($pauseCacheKey, true, self::DOCUMENT_EMBEDDER_FAILURE_PAUSE_SECONDS);
        } catch (Throwable) {
        }
        DDDService::instance()->getLogger()->warning(sprintf(
            '[CloudDrive] the document embedder failed (%s); index tasks write facts and words without vectors for %d s: %s',
            $exception->reasonCode,
            self::DOCUMENT_EMBEDDER_FAILURE_PAUSE_SECONDS,
            substr($exception->getMessage(), 0, 300)
        ));
        return true;
    }

    protected static function buildDocumentEmbedderPauseCacheKey(DriveContentIndexSettings $driveContentIndexSettings): string
    {
        return self::DOCUMENT_EMBEDDER_FAILURE_PAUSE_KEY_PREFIX . static::buildEmbedderRateKey(DriveContentIndexSettings::findEmbedderUrl(), $driveContentIndexSettings->getEmbeddingProfileKey());
    }

    protected function pauseQueryEmbedderAfterFailure(string $pauseCacheKey, DriveContentIndexUnavailableException $exception): void
    {
        try {
            if (Cache::instance()->get($pauseCacheKey)) {
                return;
            }
            Cache::instance()->set($pauseCacheKey, true, self::QUERY_EMBEDDER_FAILURE_PAUSE_SECONDS);
        } catch (Throwable) {
        }
        DDDService::instance()->getLogger()->warning(sprintf(
            '[CloudDrive] the query embedder failed (%s); searches answer by words and names for %d s: %s',
            $exception->reasonCode,
            self::QUERY_EMBEDDER_FAILURE_PAUSE_SECONDS,
            substr($exception->getMessage(), 0, 300)
        ));
    }

    /**
     * Logs once an hour that query vectors go to the index's embedder (`PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL` not
     * set): a search then waits behind index batches up to its deadline
     */
    protected function logOnceWhenQueriesShareTheIndexLane(DriveContentIndexSettings $driveContentIndexSettings): void
    {
        if ($driveContentIndexSettings->embedderAdapter !== DriveContentIndexSettings::EMBEDDER_OPEN_AI_COMPATIBLE || DriveContentIndexSettings::findQueryEmbedderUrl() !== DriveContentIndexSettings::findEmbedderUrl()) {
            return;
        }
        try {
            if (Cache::instance()->get(self::QUERY_EMBEDDER_SHARED_LANE_LOGGED_KEY)) {
                return;
            }
            Cache::instance()->set(self::QUERY_EMBEDDER_SHARED_LANE_LOGGED_KEY, true, 3600);
        } catch (Throwable) {
            return;
        }
        DDDService::instance()->getLogger()->warning('[CloudDrive] query vectors go to the index embedder (' . DriveContentIndexSettings::EMBEDDER_QUERY_URL_ENV_NAME . ' is not set): searches wait behind index batches up to their deadline');
    }

    /**
     * Creates the active tenant's collection and its payload indexes (the operator's command; the search service's
     * key never reaches a web or worker pod in production), then dispatches the tasks that waited for it.
     *
     * @throws DriveContentIndexUnavailableException
     */
    public function provisionTenant(): int
    {
        $driveContentIndexSettings = $this->getSettings();
        $this->createContentIndex($driveContentIndexSettings)->provisionCollection($driveContentIndexSettings->dimensions);
        return $this->getDriveIndexTasksService()->dispatchStaleTasks(0, true, 1000, $driveContentIndexSettings->stalePendingTaskMinutes);
    }

    /**
     * Drops the active tenant's collection (its points: vectors and passages) and deletes the index's objects in its
     * store (`<storageKey>.index-text.json`, `<storageKey>.index-embeddings-<profile>.json`): a retired tenant, or one
     * whose content search is switched off for good. Nothing of the index is left.
     */
    public function dropTenant(): void
    {
        $this->createContentIndex()->dropCollection();
        $this->deleteStoredIndexObjects();
    }

    /**
     * Deletes every object of the content index in the active tenant's store (keys holding {@see INDEX_OBJECT_INFIX}),
     * listed in pages of 1,000; the number deleted. The blobs and their other objects stay.
     */
    public function deleteStoredIndexObjects(): int
    {
        $objectStorage = $this->getDriveBlobsService()->getObjectStorage();
        $deletedCount = 0;
        $startAfterKey = null;
        do {
            $objectStorageObjects = $objectStorage->listObjects('', 1000, $startAfterKey);
            $keys = $objectStorageObjects->getKeys();
            $indexObjectKeys = array_values(array_filter($keys, static fn(string $key): bool => str_contains($key, self::INDEX_OBJECT_INFIX)));
            if ($indexObjectKeys !== []) {
                $objectStorage->deleteObjects($indexObjectKeys);
                $deletedCount += count($indexObjectKeys);
            }
            $startAfterKey = $keys !== [] ? $keys[count($keys) - 1] : null;
        } while (count($keys) >= 1000);
        return $deletedCount;
    }

    /**
     * Writes a task for every file of every space of the tenant (`$driveSpaceIds` empty) or of the given spaces, and
     * dispatches the FAILED tasks, the RUNNING ones untouched for `stalePendingTaskMinutes` (a live worker keeps its
     * task) and the PENDING ones without a waiting job
     * ({@see DriveIndexTasksService::dispatchStaleTasks()}): what the index lacks is filled in, what it holds too much is
     * deleted. The number of files.
     */
    public function reconcile(array $driveSpaceIds = []): int
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            if ($driveSpaceIds === []) {
                $driveSpaces = $this->getDriveSpacesService()->findAll(null, null, false);
                foreach ($driveSpaces?->getElements() ?? [] as $driveSpace) {
                    if (!$driveSpace->isExternal()) {
                        $driveSpaceIds[] = (int)$driveSpace->id;
                    }
                }
            }
            $fileCount = 0;
            foreach ($driveSpaceIds as $driveSpaceId) {
                $fileCount += $this->getDriveIndexTasksService()->writeTasksForFilesOfSpace((int)$driveSpaceId);
            }
            $this->getDriveIndexTasksService()->dispatchStaleTasks(0, true, 1000, $this->getSettings()->stalePendingTaskMinutes);
            return $fileCount;
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    /** The released blob of a file's current version, null without one */
    public function findCurrentReleasedBlob(DriveNode $driveNode): ?DriveBlob
    {
        if ($driveNode->currentVersionId === null) {
            return null;
        }
        $driveFileVersion = $this->getDriveVersionsService()->find((int)$driveNode->currentVersionId, false);
        if (!$driveFileVersion instanceof DriveFileVersion || $driveFileVersion->driveBlobId === null || $driveFileVersion->trashedAt !== null) {
            return null;
        }
        $driveBlob = $this->getDriveBlobsService()->find((int)$driveFileVersion->driveBlobId, false);
        return $driveBlob instanceof DriveBlob && $driveBlob->state === DriveBlob::STATE_RELEASED ? $driveBlob : null;
    }

    /** `<storageKey>.index-embeddings-<profile>.json`: the vectors of a blob's passages per profile, deleted with it */
    public static function buildEmbeddingsStorageKey(string $storageKey, string $profileKey): string
    {
        return $storageKey . self::EMBEDDINGS_OBJECT_INFIX . $profileKey . '.json';
    }

    /**
     * The `CONTENT` points of a file, every vector in this call (as up to 3.5.0; {@see addContentPointsOfSlice()})
     *
     * @throws DriveContentIndexUnavailableException
     */
    protected function addContentPoints(DriveIndexPoints $driveIndexPoints, DriveNode $driveNode, DriveBlob $driveBlob, DriveIndexPointPayload $basePayload, DriveContentIndexSettings $driveContentIndexSettings, ?DriveTextEmbedder $driveTextEmbedder): void
    {
        $this->addContentPointsOfSlice($driveIndexPoints, $driveNode, $driveBlob, $basePayload, $driveContentIndexSettings, $driveTextEmbedder, false);
    }

    /**
     * The `CONTENT` points of a file: its passages with their vectors (the stored `EMBEDDINGS` of the profile when they
     * match the text, else made now and stored); a missing or outdated `TEXT` is asked for instead. With `$isSliced`
     * false (no point added) when a slice of the vectors was made and more are owed ({@see addContentPointsWithinBudget()}).
     *
     * @throws DriveContentIndexUnavailableException
     */
    protected function addContentPointsOfSlice(DriveIndexPoints $driveIndexPoints, DriveNode $driveNode, DriveBlob $driveBlob, DriveIndexPointPayload $basePayload, DriveContentIndexSettings $driveContentIndexSettings, ?DriveTextEmbedder $driveTextEmbedder, bool $isSliced): bool
    {
        $isSlicedRun = $isSliced && DriveCallContextService::instance()->isDerivedObjectWriteAllowed();
        $contentPoints = new DriveIndexPoints();
        $owedPassageCount = $this->addContentPointsWithinBudget(
            $contentPoints,
            $driveNode,
            $driveBlob,
            $basePayload,
            $driveContentIndexSettings,
            $driveTextEmbedder,
            $isSlicedRun && $driveContentIndexSettings->maxPassagesPerTaskRun > 0 ? $driveContentIndexSettings->maxPassagesPerTaskRun : null,
            $isSlicedRun ? $driveContentIndexSettings->maxSecondsPerTaskRun : 0
        );
        if ($owedPassageCount > 0) {
            return false;
        }
        foreach ($contentPoints->getElements() as $contentPoint) {
            $driveIndexPoints->add($contentPoint);
        }
        return true;
    }

    /**
     * The `CONTENT` points of a file, each passage with its words and the vector known or made within the budget
     * ({@see collectChunkVectors()}): at most `$maxPassagesToEmbed` new vectors (null = no limit, 0 = none) within
     * `$maxSecondsToEmbed` (0 = no limit). A missing or outdated `TEXT` is asked for instead (no point). Answers how
     * many passages within `chunk.maxDensePerFile` are still without a vector (0 without an embedder: nothing is owed).
     *
     * With `$driveContentIndex` the vectors of the file's passages as indexed now are kept for the same embedded text
     * (`denseInputSha256` of the point, 3.15.4): a run again over an unchanged passage never writes it without its
     * vector, so the file keeps its meaning while its task runs (field: a reindex wrote the passages by their words
     * and the file was found only by a word, without similarity, until the CONTENT task came).
     *
     * @throws DriveContentIndexUnavailableException
     */
    protected function addContentPointsWithinBudget(DriveIndexPoints $driveIndexPoints, DriveNode $driveNode, DriveBlob $driveBlob, DriveIndexPointPayload $basePayload, DriveContentIndexSettings $driveContentIndexSettings, ?DriveTextEmbedder $driveTextEmbedder, ?int $maxPassagesToEmbed, int $maxSecondsToEmbed, ?int $previousDriveBlobId = null, ?DriveContentIndex $driveContentIndex = null): int
    {
        $driveDocumentTextService = $this->getDriveDocumentTextService();
        if (!$driveDocumentTextService->isTextExtractable($driveBlob->contentType ?? $driveNode->contentType, (string)$driveNode->name)) {
            return 0;
        }
        $driveDocumentText = $driveDocumentTextService->findTextOfBlob($driveBlob);
        if ($driveDocumentText === null || $driveDocumentText->generatorVersion < DriveDocumentText::GENERATOR_VERSION) {
            if (DriveCallContextService::instance()->isDerivedObjectWriteAllowed()) {
                $driveDocumentTextService->dispatchTextDerivation($driveBlob, (string)$driveNode->name);
            }
            return 0;
        }
        if (!$driveDocumentText->isReady()) {
            return 0;
        }
        $driveTextChunks = DriveTextChunker::chunkText($driveDocumentText, $driveContentIndexSettings->chunkCharacters, $driveContentIndexSettings->chunkOverlapPercent, $driveContentIndexSettings->maxChunksPerFile);
        $tenantId = $basePayload->tenantId;
        $indexedVectorsByDenseInputSha256 = $driveTextEmbedder !== null && $driveContentIndex !== null
            ? $this->findIndexedVectorsOfPassages($driveContentIndex, $tenantId, (int)$driveNode->id, $driveTextChunks, $driveContentIndexSettings)
            : [];
        $chunkVectors = $driveTextEmbedder !== null
            ? $this->collectChunkVectors($driveBlob, $driveDocumentText, $driveTextChunks, $driveContentIndexSettings, $driveTextEmbedder, $maxPassagesToEmbed, $maxSecondsToEmbed, $previousDriveBlobId, $indexedVectorsByDenseInputSha256)
            : [];
        $owedPassageCount = 0;
        $textCharacters = mb_strlen($driveDocumentText->getJoinedText());
        // where each passage lies in the stored text object: a search reads only those bytes (3.20.0)
        $driveTextPassageWindows = $driveDocumentText->findPassageWindowsOfChunks($driveTextChunks, DriveContentSearchService::PASSAGE_CHARACTERS);
        foreach ($driveTextChunks->getElements() as $driveTextChunk) {
            $contentPoint = new DriveIndexPoint();
            $contentPoint->pointId = DriveIndexPoint::buildPointId($tenantId, (int)$driveNode->id, DriveIndexPointPayload::KIND_CONTENT, $driveTextChunk->chunkNumber);
            $contentPoint->payload = clone $basePayload;
            $contentPoint->payload->kind = DriveIndexPointPayload::KIND_CONTENT;
            $contentPoint->payload->chunkNumber = $driveTextChunk->chunkNumber;
            $contentPoint->payload->page = $driveTextChunk->page;
            $contentPoint->payload->textStart = $driveTextChunk->textStart;
            $contentPoint->payload->textLength = $driveTextChunk->textLength;
            $contentPoint->payload->textSha256 = $driveDocumentText->textSha256;
            $contentPoint->payload->textCharacters = $textCharacters;
            $driveTextPassageWindow = $driveTextPassageWindows->findWindowOfChunk($driveTextChunk->chunkNumber);
            if ($driveTextPassageWindow !== null) {
                $contentPoint->payload->setPassageWindow($driveTextPassageWindow, $driveDocumentText->isPageReadByOcr($driveTextChunk->page));
            }
            $contentPoint->sparseVector = DriveSparseTextEncoder::encode($driveTextChunk->text);
            $contentPoint->denseVector = $chunkVectors[$driveTextChunk->chunkNumber] ?? null;
            if ($contentPoint->denseVector !== null) {
                // the text the vector was made from: a later run keeps the vector for the same text (3.15.4)
                $contentPoint->payload->denseInputSha256 = static::buildDenseInputSha256($driveContentIndexSettings->documentPrefix . $driveTextChunk->text, $driveContentIndexSettings);
            }
            if ($driveTextEmbedder !== null && $contentPoint->denseVector === null) {
                if ($driveContentIndexSettings->isDenseChunk($driveTextChunk->chunkNumber)) {
                    $owedPassageCount++;
                } else {
                    $contentPoint->payload->isDenseSkipped = true;
                }
            }
            $driveIndexPoints->add($contentPoint);
        }
        return $owedPassageCount;
    }

    /**
     * The vectors of a text's passages, every one in this call (as up to 3.5.0; {@see findOrMakeChunkVectorsOfSlice()})
     *
     * @return array<int, float[]> vectors by chunk number (method-local)
     * @throws DriveContentIndexUnavailableException
     */
    protected function findOrMakeChunkVectors(DriveBlob $driveBlob, DriveDocumentText $driveDocumentText, DriveTextChunks $driveTextChunks, DriveContentIndexSettings $driveContentIndexSettings, DriveTextEmbedder $driveTextEmbedder): array
    {
        return $this->findOrMakeChunkVectorsOfSlice($driveBlob, $driveDocumentText, $driveTextChunks, $driveContentIndexSettings, $driveTextEmbedder, false) ?? [];
    }

    /**
     * The vectors of a text's passages ({@see collectChunkVectors()}). With `$isSliced` and `maxPassagesPerTaskRun` (and
     * a credential that may write derived objects) at most that many are made per call, within `maxSecondsPerTaskRun`:
     * the stored object then holds the vectors made so far and the answer is null while some are owed. Without the
     * right to write, or with the setting 0, every vector is made in one call, as before.
     *
     * @return array<int, float[]>|null vectors by chunk number (method-local); null when more slices are owed
     * @throws DriveContentIndexUnavailableException
     */
    protected function findOrMakeChunkVectorsOfSlice(DriveBlob $driveBlob, DriveDocumentText $driveDocumentText, DriveTextChunks $driveTextChunks, DriveContentIndexSettings $driveContentIndexSettings, DriveTextEmbedder $driveTextEmbedder, bool $isSliced): ?array
    {
        $isSlicedRun = $isSliced && DriveCallContextService::instance()->isDerivedObjectWriteAllowed();
        $vectors = $this->collectChunkVectors(
            $driveBlob,
            $driveDocumentText,
            $driveTextChunks,
            $driveContentIndexSettings,
            $driveTextEmbedder,
            $isSlicedRun && $driveContentIndexSettings->maxPassagesPerTaskRun > 0 ? $driveContentIndexSettings->maxPassagesPerTaskRun : null,
            $isSlicedRun ? $driveContentIndexSettings->maxSecondsPerTaskRun : 0
        );
        foreach ($driveTextChunks->getElements() as $driveTextChunk) {
            if (!isset($vectors[$driveTextChunk->chunkNumber]) && $driveContentIndexSettings->isDenseChunk($driveTextChunk->chunkNumber)) {
                return null;
            }
        }
        return $vectors;
    }

    /**
     * The vectors of a text's passages, none made twice: the stored `EMBEDDINGS` of the profile next to the blob when
     * it was made from the same text (whatever its passage count: a changed `chunk.maxPerFile` keeps them); with
     * `reuseVectors` the vectors of the file's previous version (`$previousDriveBlobId`: its stored object,
     * passages matched by their exact text) and of an identical passage of the same text; the rest of the passages
     * within `chunk.maxDensePerFile` made now — at most `$maxPassagesToEmbed` (null = all, 0 = none) within
     * `$maxSecondsToEmbed` (0 = no limit; checked after each batch). What is new is stored next to the blob (with the
     * sha1 of each passage's embedded text, `inputSha1`) when derived objects may be written.
     *
     * From 3.15.4 with `reuseVectors` also: the vectors of the passages as indexed now
     * (`$indexedVectorsByDenseInputSha256`, {@see findIndexedVectorsOfPassages()}), and the object next to this blob
     * by passage when its text changed (a text derived again: the unchanged passages keep their vectors).
     *
     * @param array<string, float[]> $indexedVectorsByDenseInputSha256 method-local lookup
     * @return array<int, float[]> vectors by chunk number (method-local); the passages still owed are absent
     * @throws DriveContentIndexUnavailableException
     */
    protected function collectChunkVectors(DriveBlob $driveBlob, DriveDocumentText $driveDocumentText, DriveTextChunks $driveTextChunks, DriveContentIndexSettings $driveContentIndexSettings, DriveTextEmbedder $driveTextEmbedder, ?int $maxPassagesToEmbed, int $maxSecondsToEmbed, ?int $previousDriveBlobId = null, array $indexedVectorsByDenseInputSha256 = []): array
    {
        $objectStorage = $this->getDriveBlobsService()->getObjectStorage();
        $embeddingsKey = static::buildEmbeddingsStorageKey((string)$driveBlob->storageKey, $driveContentIndexSettings->getEmbeddingProfileKey());
        $chunkCount = $driveTextChunks->count();
        $vectors = [];
        try {
            $stored = json_decode((string)$objectStorage->getObjectContent($embeddingsKey), true);
            if (is_array($stored) && ($stored['textSha256'] ?? null) === $driveDocumentText->textSha256 && is_array($stored['vectors'] ?? null)) {
                // the chunker cuts the same text the same way: passage n is passage n whatever the cap per file was
                $vectors = static::unpackStoredVectors($stored['vectors'], $chunkCount, $driveContentIndexSettings->dimensions);
            }
        } catch (Throwable) {
            // unreadable: made again below
            $vectors = [];
        }
        $storedVectorCount = count($vectors);
        $isReuseEnabled = $driveContentIndexSettings->isVectorReuseEnabled;
        // method-local lookups: the known vectors by the sha1 of their embedded text, the sha1 of each passage
        $vectorsByInputHash = [];
        $inputHashesByChunkNumber = [];
        $missingInputsByChunkNumber = [];
        foreach ($driveTextChunks->getElements() as $driveTextChunk) {
            $input = $driveContentIndexSettings->documentPrefix . $driveTextChunk->text;
            $inputHash = sha1($input);
            $inputHashesByChunkNumber[$driveTextChunk->chunkNumber] = $inputHash;
            if (isset($vectors[$driveTextChunk->chunkNumber])) {
                $vectorsByInputHash[$inputHash] = $vectors[$driveTextChunk->chunkNumber];
            } elseif ($driveContentIndexSettings->isDenseChunk($driveTextChunk->chunkNumber)) {
                $missingInputsByChunkNumber[$driveTextChunk->chunkNumber] = $input;
            }
        }
        if ($missingInputsByChunkNumber !== [] && $isReuseEnabled && $previousDriveBlobId !== null && $previousDriveBlobId !== (int)$driveBlob->id) {
            $vectorsByInputHash += $this->findStoredVectorsByInputHashOfBlob($previousDriveBlobId, $driveContentIndexSettings);
        }
        if ($missingInputsByChunkNumber !== [] && $isReuseEnabled) {
            // the passages as indexed now, and this blob's object made from an earlier text (passage by passage)
            foreach ($missingInputsByChunkNumber as $chunkNumber => $input) {
                $indexedVector = $indexedVectorsByDenseInputSha256[static::buildDenseInputSha256($input, $driveContentIndexSettings)] ?? null;
                if ($indexedVector !== null) {
                    $vectorsByInputHash[$inputHashesByChunkNumber[$chunkNumber]] ??= $indexedVector;
                }
            }
            if ($storedVectorCount === 0) {
                $vectorsByInputHash += $this->findStoredVectorsByInputHashOfBlob((int)$driveBlob->id, $driveContentIndexSettings);
            }
        }
        $chunkNumbersByInputKey = [];
        $inputsToEmbedByInputKey = [];
        foreach ($missingInputsByChunkNumber as $chunkNumber => $input) {
            $inputHash = $inputHashesByChunkNumber[$chunkNumber];
            if ($isReuseEnabled && isset($vectorsByInputHash[$inputHash])) {
                $vectors[$chunkNumber] = $vectorsByInputHash[$inputHash];
                continue;
            }
            // the same passage twice is embedded once (a string key keeps the passages' order)
            $inputKey = 'h' . $inputHash;
            $chunkNumbersByInputKey[$inputKey][] = $chunkNumber;
            $inputsToEmbedByInputKey[$inputKey] ??= $input;
        }
        if ($inputsToEmbedByInputKey !== [] && $maxPassagesToEmbed !== 0) {
            $inputsOfThisRun = $maxPassagesToEmbed !== null ? array_slice($inputsToEmbedByInputKey, 0, $maxPassagesToEmbed, true) : $inputsToEmbedByInputKey;
            $embedderRateKey = static::buildEmbedderRateKey(DriveContentIndexSettings::findEmbedderUrl(), $driveContentIndexSettings->getEmbeddingProfileKey());
            $madeVectorsByInputKey = static::embedTextsInBatches(
                $driveTextEmbedder,
                $inputsOfThisRun,
                $driveContentIndexSettings->embedderBatchSize,
                (float)$driveContentIndexSettings->embedderTimeoutSeconds,
                (float)$driveContentIndexSettings->embedderMaxBatchSeconds,
                $this->findKnownSecondsPerPassage($embedderRateKey),
                function (float $secondsPerPassage) use ($embedderRateKey): void {
                    $this->rememberSecondsPerPassage($embedderRateKey, $secondsPerPassage);
                },
                (float)$maxSecondsToEmbed
            );
            foreach ($madeVectorsByInputKey as $inputKey => $vector) {
                foreach ($chunkNumbersByInputKey[$inputKey] ?? [] as $chunkNumber) {
                    $vectors[$chunkNumber] = $vector;
                }
            }
        }
        ksort($vectors);
        if (count($vectors) > $storedVectorCount && DriveCallContextService::instance()->isDerivedObjectWriteAllowed()) {
            $packedVectors = [];
            $inputHashes = [];
            foreach ($vectors as $chunkNumber => $vector) {
                $packedVectors[$chunkNumber] = base64_encode(pack('g*', ...$vector));
                $inputHashes[$chunkNumber] = $inputHashesByChunkNumber[$chunkNumber] ?? '';
            }
            $objectStorage->putObject($embeddingsKey, (string)json_encode([
                'textSha256' => $driveDocumentText->textSha256, 'chunkCount' => $chunkCount, 'model' => $driveContentIndexSettings->embedderModel,
                'dimensions' => $driveContentIndexSettings->dimensions, 'vectors' => (object)$packedVectors, 'inputSha1' => (object)$inputHashes,
            ]), 'application/json');
        }
        return $vectors;
    }

    /**
     * The dense vectors of a file's passages as indexed now, by the `denseInputSha256` of their point (points written
     * from 3.15.4 carry it; older ones without it are not reused: their profile is not known). Empty when the engine
     * cannot answer stored points ({@see DriveIndexPointReader}) or fails: the vectors are then made again.
     *
     * @return array<string, float[]> vectors by the sha256 of the profile and the embedded text (method-local)
     */
    protected function findIndexedVectorsOfPassages(DriveContentIndex $driveContentIndex, string $tenantId, int $driveNodeId, DriveTextChunks $driveTextChunks, DriveContentIndexSettings $driveContentIndexSettings): array
    {
        if (!$driveContentIndex instanceof DriveIndexPointReader) {
            return [];
        }
        $pointIds = [];
        foreach ($driveTextChunks->getElements() as $driveTextChunk) {
            $pointIds[] = DriveIndexPoint::buildPointId($tenantId, $driveNodeId, DriveIndexPointPayload::KIND_CONTENT, $driveTextChunk->chunkNumber);
        }
        $vectorsByDenseInputSha256 = [];
        try {
            foreach ($driveContentIndex->findPointsWithDenseVector($pointIds)->getElements() as $driveIndexPoint) {
                $denseInputSha256 = $driveIndexPoint->payload->denseInputSha256;
                if ($denseInputSha256 !== null && $denseInputSha256 !== '' && is_array($driveIndexPoint->denseVector)
                    && count($driveIndexPoint->denseVector) === $driveContentIndexSettings->dimensions) {
                    $vectorsByDenseInputSha256[$denseInputSha256] = $driveIndexPoint->denseVector;
                }
            }
        } catch (Throwable) {
            return [];
        }
        return $vectorsByDenseInputSha256;
    }

    /**
     * The vectors stored next to another blob (a file's previously indexed version) by the sha1 of each passage's
     * embedded text: from the object's `inputSha1` (3.10.0), else by cutting that blob's stored `TEXT` again with the
     * same profile. Empty when the blob, its object or its text is gone; never throws (the vectors are made instead).
     *
     * @return array<string, float[]> vectors by the sha1 of the passage's embedded text (method-local)
     */
    protected function findStoredVectorsByInputHashOfBlob(int $driveBlobId, DriveContentIndexSettings $driveContentIndexSettings): array
    {
        try {
            $driveBlob = $this->getDriveBlobsService()->find($driveBlobId, false);
            if (!$driveBlob instanceof DriveBlob) {
                return [];
            }
            $stored = json_decode((string)$this->getDriveBlobsService()->getObjectStorage()->getObjectContent(
                static::buildEmbeddingsStorageKey((string)$driveBlob->storageKey, $driveContentIndexSettings->getEmbeddingProfileKey())
            ), true);
            if (!is_array($stored) || !is_array($stored['vectors'] ?? null)) {
                return [];
            }
            $inputHashesByChunkNumber = is_array($stored['inputSha1'] ?? null) ? array_map('strval', $stored['inputSha1']) : null;
            if ($inputHashesByChunkNumber === null) {
                // an object of 3.9.x or older: the passages of the blob's stored text, cut again
                $driveDocumentText = $this->getDriveDocumentTextService()->findTextOfBlob($driveBlob);
                if ($driveDocumentText === null || $driveDocumentText->textSha256 !== ($stored['textSha256'] ?? null)) {
                    return [];
                }
                $inputHashesByChunkNumber = [];
                $driveTextChunks = DriveTextChunker::chunkText($driveDocumentText, $driveContentIndexSettings->chunkCharacters, $driveContentIndexSettings->chunkOverlapPercent, $driveContentIndexSettings->maxChunksPerFile);
                foreach ($driveTextChunks->getElements() as $driveTextChunk) {
                    $inputHashesByChunkNumber[$driveTextChunk->chunkNumber] = sha1($driveContentIndexSettings->documentPrefix . $driveTextChunk->text);
                }
            }
            $vectorsByInputHash = [];
            foreach (static::unpackStoredVectors($stored['vectors'], PHP_INT_MAX, $driveContentIndexSettings->dimensions) as $chunkNumber => $vector) {
                $inputHash = $inputHashesByChunkNumber[$chunkNumber] ?? '';
                if ($inputHash !== '') {
                    $vectorsByInputHash[$inputHash] = $vector;
                }
            }
            return $vectorsByInputHash;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * The vectors of a stored `EMBEDDINGS` object (base64 of big-endian floats by chunk number): those of a chunk
     * number below `$chunkCount` with `$dimensions` dimensions
     *
     * @param array<int|string, mixed> $packedVectors the object's `vectors` (stored shape, method-local)
     * @return array<int, float[]> vectors by chunk number (method-local)
     */
    public static function unpackStoredVectors(array $packedVectors, int $chunkCount, int $dimensions): array
    {
        $vectors = [];
        foreach ($packedVectors as $chunkNumber => $packedVector) {
            $unpacked = unpack('g*', (string)base64_decode((string)$packedVector, true));
            if ((int)$chunkNumber >= 0 && (int)$chunkNumber < $chunkCount && is_array($unpacked) && count($unpacked) === $dimensions) {
                $vectors[(int)$chunkNumber] = array_values($unpacked);
            }
        }
        return $vectors;
    }

    /**
     * Texts in batches to the embedder, each call with `$timeoutSeconds`; a batch that times out is sent once more in
     * two halves (a slow embedder answers a smaller batch in time) before the failure is thrown. With
     * `$maxBatchSeconds` the batches are bounded by time as well: from the seconds per passage measured so far (or
     * `$secondsPerPassage` of an earlier run) the next batch holds as many passages as fit, at least one, at most
     * `$batchSize`; `$onSecondsPerPassageMeasured` gets every new measurement (the caller keeps it for the next run).
     * With `$stopAfterSeconds` no further batch starts once that many seconds have passed since the first: the texts
     * left out are absent from the answer (the caller makes them in a later run).
     *
     * @param array<int|string, string> $textsByKey texts by their key (method-local: chunk numbers)
     * @return array<int|string, float[]> vectors by the same keys
     * @throws DriveContentIndexUnavailableException
     */
    public static function embedTextsInBatches(DriveTextEmbedder $driveTextEmbedder, array $textsByKey, int $batchSize, float $timeoutSeconds, float $maxBatchSeconds = 0.0, ?float $secondsPerPassage = null, ?callable $onSecondsPerPassageMeasured = null, float $stopAfterSeconds = 0.0): array
    {
        $vectorsByKey = [];
        $remainingTexts = $textsByKey;
        $runStartedAt = microtime(true);
        while ($remainingTexts !== []) {
            if ($stopAfterSeconds > 0.0 && $vectorsByKey !== [] && microtime(true) - $runStartedAt >= $stopAfterSeconds) {
                break;
            }
            $currentBatchSize = static::findBatchSizeForTime(max(1, $batchSize), $maxBatchSeconds, $secondsPerPassage);
            $textBatch = array_slice($remainingTexts, 0, $currentBatchSize, true);
            $remainingTexts = array_slice($remainingTexts, $currentBatchSize, null, true);
            $startedAt = microtime(true);
            $batchVectors = static::embedBatchRetryingInHalvesOnTimeout($driveTextEmbedder, array_values($textBatch), $timeoutSeconds);
            $secondsPerPassage = (microtime(true) - $startedAt) / count($textBatch);
            if ($onSecondsPerPassageMeasured !== null) {
                $onSecondsPerPassageMeasured($secondsPerPassage);
            }
            foreach (array_keys($textBatch) as $position => $key) {
                $vectorsByKey[$key] = $batchVectors[$position];
            }
        }
        return $vectorsByKey;
    }

    /**
     * The passages of the next batch: `$batchSize`, cut to what fits `$maxBatchSeconds` at the measured rate (at least
     * 1); without any measured rate {@see FIRST_BATCH_SIZE_WITHOUT_MEASUREMENT} at most (a first batch on a slow
     * embedder never takes the whole batch's time)
     */
    public static function findBatchSizeForTime(int $batchSize, float $maxBatchSeconds, ?float $secondsPerPassage): int
    {
        if ($maxBatchSeconds <= 0.0) {
            return max(1, $batchSize);
        }
        if ($secondsPerPassage === null || $secondsPerPassage <= 0.0) {
            return max(1, min($batchSize, self::FIRST_BATCH_SIZE_WITHOUT_MEASUREMENT));
        }
        return max(1, min($batchSize, (int)floor($maxBatchSeconds / $secondsPerPassage)));
    }

    /**
     * One batch to the embedder; on a timeout the same texts once more in two halves (each with the same timeout). A
     * half that fails again, or any other failure, throws.
     *
     * @param string[] $texts
     * @return array<int, float[]> one vector per text, in order
     * @throws DriveContentIndexUnavailableException
     */
    public static function embedBatchRetryingInHalvesOnTimeout(DriveTextEmbedder $driveTextEmbedder, array $texts, float $timeoutSeconds): array
    {
        try {
            return $driveTextEmbedder->embedTexts($texts, $timeoutSeconds);
        } catch (DriveContentIndexUnavailableException $exception) {
            if (!$exception->isTimeout) {
                throw $exception;
            }
        }
        $vectors = [];
        foreach (array_chunk($texts, max(1, (int)ceil(count($texts) / 2))) as $halfBatch) {
            foreach ($driveTextEmbedder->embedTexts($halfBatch, $timeoutSeconds) as $vector) {
                $vectors[] = $vector;
            }
        }
        return $vectors;
    }

    /**
     * The key of one embedder's speed: its URL (the platform's, `PLATFORM_CLOUDDRIVE_EMBEDDER_URL`) and the embedding
     * profile (adapter, model, dimensions, chunking); the same for every tenant that uses that embedder and profile
     */
    public static function buildEmbedderRateKey(?string $embedderUrl, string $embeddingProfileKey): string
    {
        return substr(hash('sha256', (string)$embedderUrl . '|' . $embeddingProfileKey), 0, 24);
    }

    /**
     * The last known seconds per passage of an embedder: this worker's own measurement (any earlier file, any tenant),
     * else the cache's of any worker (`EMBEDDER_URL_RATE_CACHE_SECONDS`); null when nothing is known
     */
    public function findKnownSecondsPerPassage(string $embedderRateKey): ?float
    {
        $secondsPerPassage = $this->measuredSecondsPerPassageByEmbedderRateKey[$embedderRateKey] ?? null;
        if ($secondsPerPassage !== null && $secondsPerPassage > 0.0) {
            return $secondsPerPassage;
        }
        return $this->findMeasuredSecondsPerPassage(self::EMBEDDER_URL_RATE_CACHE_KEY_PREFIX . $embedderRateKey);
    }

    /** Keeps a measured seconds per passage of an embedder for this worker's next batch and, briefly, in the cache */
    public function rememberSecondsPerPassage(string $embedderRateKey, float $secondsPerPassage): void
    {
        if ($secondsPerPassage <= 0.0) {
            return;
        }
        $this->measuredSecondsPerPassageByEmbedderRateKey[$embedderRateKey] = $secondsPerPassage;
        try {
            Cache::instance()->set(self::EMBEDDER_URL_RATE_CACHE_KEY_PREFIX . $embedderRateKey, $secondsPerPassage, self::EMBEDDER_URL_RATE_CACHE_SECONDS);
        } catch (Throwable) {
            // without a cache the worker's own figure still sizes its next file's first batch
        }
    }

    /** The embedder's seconds per passage measured by an earlier run (cache), null when unknown */
    protected function findMeasuredSecondsPerPassage(string $rateCacheKey): ?float
    {
        try {
            $secondsPerPassage = Cache::instance()->get($rateCacheKey);
        } catch (Throwable) {
            return null;
        }
        return is_numeric($secondsPerPassage) && (float)$secondsPerPassage > 0.0 ? (float)$secondsPerPassage : null;
    }

    /** @param DriveNode[] $ancestorNodes */
    protected function buildBasePayload(DriveNode $driveNode, DriveBlob $driveBlob, array $ancestorNodes, string $tenantId, ?DriveBlobCaption $driveBlobCaption = null): DriveIndexPointPayload
    {
        $payload = new DriveIndexPointPayload();
        $payload->tenantId = $tenantId;
        $payload->driveSpaceId = (int)$driveNode->driveSpaceId;
        $payload->driveNodeId = (int)$driveNode->id;
        $payload->driveBlobId = (int)$driveBlob->id;
        $payload->ancestorNodeIds = array_values(array_map(static fn (DriveNode $ancestorNode): int => (int)$ancestorNode->id, $ancestorNodes));
        $payload->family = DriveFileFamily::findFamily($driveBlob->contentType ?? $driveNode->contentType, (string)$driveNode->name);
        $payload->contentType = $driveBlob->contentType ?? $driveNode->contentType;
        $payload->extension = DriveFileFamily::findExtension((string)$driveNode->name);
        $payload->createdByPrincipalKey = $driveNode->createdByPrincipalKey;
        $payload->origin = $driveNode->origin;
        $payload->modifiedAt = $driveNode->getLastEditTime()?->getTimestamp();
        $payload->isSystem = (bool)$driveNode->isSystem;
        $factsParts = [(string)$driveNode->name, (string)$driveNode->parentNodeId, (string)$driveNode->description, (string)$driveNode->tags];
        if ($driveBlobCaption !== null) {
            // only with a caption: the hash of a file without one stays as it was (no reindex of every file)
            $factsParts[] = $driveBlobCaption->buildFactsText();
        }
        $payload->factsHash = hash('sha256', implode('|', $factsParts));
        return $payload;
    }

    /** A picture's machine caption, null when it has none or captions are off; never throws (the facts index without it) */
    protected function findCaptionOfBlob(int $driveBlobId): ?DriveBlobCaption
    {
        try {
            /** @var DriveBlobCaptionsService $driveBlobCaptionsService */
            $driveBlobCaptionsService = DDDService::instance()->getService(DriveBlobCaptionsService::class);
            return $driveBlobCaptionsService->findCaptionOfBlob($driveBlobId);
        } catch (Throwable) {
            return null;
        }
    }

    protected function findQdrantApiKey(): ?string
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        if ($driveTenantContextService->isMultiTenantMode()) {
            $tenantToken = trim((string)$driveTenantContextService->findTenantSecretValue(DriveContentIndexSettings::TENANT_QDRANT_TOKEN_FILE));
            if ($tenantToken !== '') {
                return $tenantToken;
            }
        }
        $qdrantApiKey = trim((string)(Config::getEnv(DriveContentIndexSettings::QDRANT_API_KEY_ENV_NAME) ?: ''));
        return $qdrantApiKey !== '' ? $qdrantApiKey : null;
    }

    protected function logIndexFailure(Throwable $throwable, DriveIndexTask $driveIndexTask): void
    {
        try {
            /** @var IssuesLogService $issuesLogService */
            $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
            $issuesLogService->logThrowable($throwable, LogLevel::ERROR, ['driveIndexTaskId' => $driveIndexTask->id, 'driveSpaceId' => $driveIndexTask->driveSpaceId, 'driveNodeId' => $driveIndexTask->driveNodeId]);
        } catch (Throwable) {
            DDDService::instance()->getLogger()->error('[CloudDrive] index task ' . $driveIndexTask->id . ' failed: ' . $throwable->getMessage());
        }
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

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    protected function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }
}
