<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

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
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveTextChunks;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndex;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveFakeTextEmbedder;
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

    /** The embedder of the settings; null for `none` or an adapter without its URL */
    public function createTextEmbedder(?DriveContentIndexSettings $driveContentIndexSettings = null): ?DriveTextEmbedder
    {
        $driveContentIndexSettings ??= $this->getSettings();
        if ($driveContentIndexSettings->embedderAdapter === DriveContentIndexSettings::EMBEDDER_FAKE) {
            return new DriveFakeTextEmbedder($driveContentIndexSettings->dimensions);
        }
        $embedderUrl = DriveContentIndexSettings::findEmbedderUrl();
        if ($driveContentIndexSettings->embedderAdapter !== DriveContentIndexSettings::EMBEDDER_OPEN_AI_COMPATIBLE || $embedderUrl === null) {
            return null;
        }
        $embedderApiKey = trim((string)(Config::getEnv(DriveContentIndexSettings::EMBEDDER_API_KEY_ENV_NAME) ?: ''));
        return new DriveOpenAiCompatibleTextEmbedder($embedderUrl, $embedderApiKey !== '' ? $embedderApiKey : null, $driveContentIndexSettings->embedderModel, $driveContentIndexSettings->dimensions, $driveContentIndexSettings->isEmbedderLeavingCluster);
    }

    /**
     * Runs one task (the `drive_index` job): claims it, brings the index in line, ends it. The search service or the
     * embedder not answering throws for the queue's retry; past `taskMaxAttempts`, or when the tenant's collection is
     * not provisioned, the task is FAILED (the provisioning and the reconcile run take it up again).
     *
     * @throws DriveContentIndexUnavailableException
     */
    public function runTaskById(int $driveIndexTaskId): void
    {
        $driveIndexTasksService = $this->getDriveIndexTasksService();
        if (!$driveIndexTasksService->isTaskTablePresent()) {
            return;
        }
        $driveIndexTask = $driveIndexTasksService->claimTask($driveIndexTaskId);
        if ($driveIndexTask === null) {
            return;
        }
        $driveContentIndexSettings = $this->getSettings();
        if (!$driveContentIndexSettings->isActive()) {
            // switched off meanwhile: nothing is owed any more
            $driveIndexTasksService->finishTask($driveIndexTask);
            return;
        }
        try {
            $this->runTask($driveIndexTask, $driveContentIndexSettings);
            $driveIndexTasksService->finishTask($driveIndexTask);
        } catch (DriveContentIndexUnavailableException $exception) {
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
     * Brings the index in line with PostgreSQL for one task: a space erased (its points deleted) or to be indexed
     * again (a task for each of its files); a node gone (its points and those below it deleted), a folder (a task for
     * each file below it, or their points deleted when it is trashed), a file ({@see indexFile()}).
     *
     * @throws DriveContentIndexUnavailableException
     */
    public function runTask(DriveIndexTask $driveIndexTask, DriveContentIndexSettings $driveContentIndexSettings): void
    {
        $driveContentIndex = $this->createContentIndex($driveContentIndexSettings);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            if ($driveIndexTask->scope === DriveIndexTask::SCOPE_SPACE) {
                $driveSpace = $this->getDriveSpacesService()->find((int)$driveIndexTask->driveSpaceId, false);
                if (!$driveSpace instanceof DriveSpace) {
                    $driveContentIndex->deletePointsOfSpace((int)$driveIndexTask->driveSpaceId);
                    return;
                }
                $this->getDriveIndexTasksService()->writeTasksForFilesOfSpace((int)$driveSpace->id);
                return;
            }
            $driveNode = $this->getDriveNodesService()->find((int)$driveIndexTask->driveNodeId, false);
            if (!$driveNode instanceof DriveNode || (int)$driveNode->driveSpaceId !== (int)$driveIndexTask->driveSpaceId) {
                $driveContentIndex->deletePointsOfNode((int)$driveIndexTask->driveNodeId);
                $driveContentIndex->deletePointsBelowFolder((int)$driveIndexTask->driveNodeId);
                return;
            }
            if ($driveNode->isFolder()) {
                if ($driveNode->trashedAt !== null) {
                    $driveContentIndex->deletePointsBelowFolder((int)$driveNode->id);
                } else {
                    $this->getDriveIndexTasksService()->writeTasksForFilesBelowFolder((int)$driveNode->driveSpaceId, (int)$driveNode->id);
                }
                return;
            }
            if (!$driveNode->isFile()) {
                $driveContentIndex->deletePointsOfNode((int)$driveNode->id);
                return;
            }
            $this->indexFile($driveNode, $driveContentIndex, $driveContentIndexSettings);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
    }

    /**
     * The points of one file: none when it is trashed (or below a trashed folder), in a system folder, in a place of
     * depth `off`, or without a released current blob; else its `FACTS` point and, at depth `content` with a ready
     * `TEXT`, one `CONTENT` point per passage. A missing `TEXT` is asked for on `drive_derive` (its job brings the
     * task back). Points of another blob, text or chunk count are deleted after the write.
     *
     * @throws DriveContentIndexUnavailableException
     */
    public function indexFile(DriveNode $driveNode, DriveContentIndex $driveContentIndex, DriveContentIndexSettings $driveContentIndexSettings): void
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
            return;
        }
        $driveTextEmbedder = $this->createTextEmbedder($driveContentIndexSettings);
        // a file's text never leaves the cluster: an embedder marked as outside it makes no document vectors
        $isDenseAllowed = $driveTextEmbedder !== null && !$driveTextEmbedder->isLeavingCluster();
        $tenantId = $driveContentIndex->getTenantId();
        $basePayload = $this->buildBasePayload($driveNode, $driveBlob, $ancestorNodes, $tenantId);
        $driveIndexPoints = new DriveIndexPoints();
        $factsText = trim(implode(' / ', [...$pathSegments, (string)$driveNode->name]) . "\n" . (string)$driveNode->description . "\n" . str_replace(',', ' ', (string)$driveNode->tags));
        $factsPoint = new DriveIndexPoint();
        $factsPoint->pointId = DriveIndexPoint::buildPointId($tenantId, (int)$driveNode->id, DriveIndexPointPayload::KIND_FACTS, 0);
        $factsPoint->payload = clone $basePayload;
        $factsPoint->payload->kind = DriveIndexPointPayload::KIND_FACTS;
        $factsPoint->sparseVector = DriveSparseTextEncoder::encode($factsText);
        if ($isDenseAllowed) {
            $factsPoint->denseVector = $driveTextEmbedder->embedTexts([$driveContentIndexSettings->documentPrefix . $factsText], (float)$driveContentIndexSettings->embedderTimeoutSeconds)[0];
        }
        $driveIndexPoints->add($factsPoint);
        if ($driveIndexDepthRule->depth === DriveContentIndexSettings::DEPTH_CONTENT) {
            $this->addContentPoints($driveIndexPoints, $driveNode, $driveBlob, $basePayload, $driveContentIndexSettings, $isDenseAllowed ? $driveTextEmbedder : null);
        }
        $driveContentIndex->upsertPoints($driveIndexPoints);
        $keptPointIds = [];
        foreach ($driveIndexPoints->getElements() as $driveIndexPoint) {
            $keptPointIds[] = $driveIndexPoint->pointId;
        }
        $driveContentIndex->deletePointsOfNode((int)$driveNode->id, $keptPointIds);
    }

    /**
     * The query vector of a search, cached for {@see QUERY_VECTOR_CACHE_SECONDS} under a key with the tenant and the
     * profile; null without an embedder or when it did not answer within `queryTimeoutSeconds` (the search then
     * answers by words and names).
     *
     * @return float[]|null
     */
    public function embedQuery(string $query, DriveContentIndexSettings $driveContentIndexSettings): ?array
    {
        $driveTextEmbedder = $this->createTextEmbedder($driveContentIndexSettings);
        if ($driveTextEmbedder === null) {
            return null;
        }
        $cacheKey = DriveTenantContextService::instance()->buildCacheKey(self::QUERY_VECTOR_CACHE_KEY_PREFIX . $driveContentIndexSettings->getEmbeddingProfileKey() . '.' . sha1($query));
        try {
            $cachedVector = Cache::instance()->get($cacheKey);
            if (is_array($cachedVector) && count($cachedVector) === $driveContentIndexSettings->dimensions) {
                return array_map('floatval', $cachedVector);
            }
        } catch (Throwable) {
            // a cache outage only costs the call
        }
        try {
            $queryVector = $driveTextEmbedder->embedTexts([$driveContentIndexSettings->queryPrefix . $query], $driveContentIndexSettings->queryEmbedderTimeoutSeconds)[0] ?? null;
        } catch (DriveContentIndexUnavailableException) {
            return null;
        }
        if (is_array($queryVector)) {
            try {
                Cache::instance()->set($cacheKey, $queryVector, self::QUERY_VECTOR_CACHE_SECONDS);
            } catch (Throwable) {
            }
        }
        return $queryVector;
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
        return $this->getDriveIndexTasksService()->dispatchStaleTasks(0, true);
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
     * dispatches the tasks that stayed PENDING or FAILED: what the index lacks is filled in, what it holds too much is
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
            $this->getDriveIndexTasksService()->dispatchStaleTasks(0, true);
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
     * The `CONTENT` points of a file: its passages with their vectors (the stored `EMBEDDINGS` of the profile when they
     * match the text, else made now and stored); a missing or outdated `TEXT` is asked for instead.
     *
     * @throws DriveContentIndexUnavailableException
     */
    protected function addContentPoints(DriveIndexPoints $driveIndexPoints, DriveNode $driveNode, DriveBlob $driveBlob, DriveIndexPointPayload $basePayload, DriveContentIndexSettings $driveContentIndexSettings, ?DriveTextEmbedder $driveTextEmbedder): void
    {
        $driveDocumentTextService = $this->getDriveDocumentTextService();
        if (!$driveDocumentTextService->isTextExtractable($driveBlob->contentType ?? $driveNode->contentType, (string)$driveNode->name)) {
            return;
        }
        $driveDocumentText = $driveDocumentTextService->findTextOfBlob($driveBlob);
        if ($driveDocumentText === null || $driveDocumentText->generatorVersion < DriveDocumentText::GENERATOR_VERSION) {
            if (DriveCallContextService::instance()->isDerivedObjectWriteAllowed()) {
                $driveDocumentTextService->dispatchTextDerivation($driveBlob, (string)$driveNode->name);
            }
            return;
        }
        if (!$driveDocumentText->isReady()) {
            return;
        }
        $driveTextChunks = DriveTextChunker::chunkText($driveDocumentText, $driveContentIndexSettings->chunkCharacters, $driveContentIndexSettings->chunkOverlapPercent, $driveContentIndexSettings->maxChunksPerFile);
        $chunkVectors = $driveTextEmbedder !== null ? $this->findOrMakeChunkVectors($driveBlob, $driveDocumentText, $driveTextChunks, $driveContentIndexSettings, $driveTextEmbedder) : [];
        $tenantId = $basePayload->tenantId;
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
            $contentPoint->sparseVector = DriveSparseTextEncoder::encode($driveTextChunk->text);
            $contentPoint->denseVector = $chunkVectors[$driveTextChunk->chunkNumber] ?? null;
            $driveIndexPoints->add($contentPoint);
        }
    }

    /**
     * The vectors of a text's passages: read from the stored `EMBEDDINGS` of the profile when they were made from the
     * same text and chunks (a rebuild buys no vector twice), else made in batches and stored.
     *
     * @return array<int, float[]> vectors by chunk number (method-local)
     * @throws DriveContentIndexUnavailableException
     */
    protected function findOrMakeChunkVectors(DriveBlob $driveBlob, DriveDocumentText $driveDocumentText, DriveTextChunks $driveTextChunks, DriveContentIndexSettings $driveContentIndexSettings, DriveTextEmbedder $driveTextEmbedder): array
    {
        $objectStorage = $this->getDriveBlobsService()->getObjectStorage();
        $embeddingsKey = static::buildEmbeddingsStorageKey((string)$driveBlob->storageKey, $driveContentIndexSettings->getEmbeddingProfileKey());
        $chunkCount = $driveTextChunks->count();
        try {
            $stored = json_decode((string)$objectStorage->getObjectContent($embeddingsKey), true);
            if (is_array($stored) && ($stored['textSha256'] ?? null) === $driveDocumentText->textSha256 && (int)($stored['chunkCount'] ?? -1) === $chunkCount && is_array($stored['vectors'] ?? null)) {
                $vectors = [];
                foreach ($stored['vectors'] as $chunkNumber => $packedVector) {
                    $unpacked = unpack('g*', (string)base64_decode((string)$packedVector, true));
                    if (is_array($unpacked) && count($unpacked) === $driveContentIndexSettings->dimensions) {
                        $vectors[(int)$chunkNumber] = array_values($unpacked);
                    }
                }
                if (count($vectors) === $chunkCount) {
                    return $vectors;
                }
            }
        } catch (Throwable) {
            // unreadable: made again below
        }
        $vectors = [];
        $chunkTexts = [];
        foreach ($driveTextChunks->getElements() as $driveTextChunk) {
            $chunkTexts[$driveTextChunk->chunkNumber] = $driveContentIndexSettings->documentPrefix . $driveTextChunk->text;
        }
        foreach (array_chunk($chunkTexts, $driveContentIndexSettings->embedderBatchSize, true) as $chunkTextBatch) {
            $batchVectors = $driveTextEmbedder->embedTexts(array_values($chunkTextBatch), (float)$driveContentIndexSettings->embedderTimeoutSeconds);
            foreach (array_keys($chunkTextBatch) as $position => $chunkNumber) {
                $vectors[$chunkNumber] = $batchVectors[$position];
            }
        }
        if (DriveCallContextService::instance()->isDerivedObjectWriteAllowed()) {
            $packedVectors = [];
            foreach ($vectors as $chunkNumber => $vector) {
                $packedVectors[$chunkNumber] = base64_encode(pack('g*', ...$vector));
            }
            $objectStorage->putObject($embeddingsKey, (string)json_encode([
                'textSha256' => $driveDocumentText->textSha256, 'chunkCount' => $chunkCount, 'model' => $driveContentIndexSettings->embedderModel,
                'dimensions' => $driveContentIndexSettings->dimensions, 'vectors' => (object)$packedVectors,
            ]), 'application/json');
        }
        return $vectors;
    }

    /** @param DriveNode[] $ancestorNodes */
    protected function buildBasePayload(DriveNode $driveNode, DriveBlob $driveBlob, array $ancestorNodes, string $tenantId): DriveIndexPointPayload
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
        $payload->factsHash = hash('sha256', implode('|', [(string)$driveNode->name, (string)$driveNode->parentNodeId, (string)$driveNode->description, (string)$driveNode->tags]));
        return $payload;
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
