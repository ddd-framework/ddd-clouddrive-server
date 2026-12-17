<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\CloudDrive\Repo\DB\Server\WorkingCopies\DBDriveWorkingCopyModel;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileWrite;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResolution;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResolutions;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveCommitResult;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedChange;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedChanges;
use DDD\Domain\CloudDrive\Entities\Server\WorkingCopies\DriveStagedUpload;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveStagedBlobUpload;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveWorkingCopyToken;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadReservation;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedUploads;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyChanges;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyEntries;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyEntry;
use DDD\Domain\CloudDrive\Entities\Server\WorkingCopies\DriveWorkingCopyFile;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyFiles;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\WorkingCopies\DBDriveWorkingCopy;
use DDD\Domain\CloudDrive\Repo\DB\Server\WorkingCopies\DBDriveWorkingCopyEntries;
use DDD\Domain\CloudDrive\Repo\DB\Server\WorkingCopies\DBDriveWorkingCopyEntry;
use DDD\Domain\CloudDrive\Repo\DB\Server\WorkingCopies\DBDriveWorkingCopyEntryModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Cache\Cache;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use Throwable;

/**
 * A sandbox works on a space through a working copy, like git without git: the runner keeps the base version of
 * every path, saves changed content after each call (`stageChanges()`, staged blobs, nothing visible yet), and a
 * commit turns the saved changes into versions with a compare and swap on each node's write head. A pull
 * (`findChangesSince()`) hands over what others changed. A conflict never overwrites anything: the entry stays saved
 * with its reason until it is resolved (MINE, THEIRS, BOTH).
 *
 * @method DriveWorkingCopy|null find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DBDriveWorkingCopy getEntityRepoClassInstance()
 */
class DriveWorkingCopiesService extends EntitiesService
{
    public const DEFAULT_ENTITY_CLASS = DriveWorkingCopy::class;

    public const int MAX_BASE_MAP_FILES = 50000;
    public const int MAX_STAGED_CHANGES = 1000;

    /** @var int Seconds a pull mark waits for the sandbox's next call (older marks count as none) */
    public const int PULL_MARK_TTL_SECONDS = 86400;

    /** The working copy of a sandbox on a space, created on first use; needs the write right */
    public function findOrCreateWorkingCopy(DriveSpace $driveSpace, string $workingCopyKey): DriveWorkingCopy
    {
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveSpace->id, DBDriveSpace::RIGHT_WRITE);
        $driveWorkingCopy = $this->findWorkingCopy($driveSpace, $workingCopyKey);
        if ($driveWorkingCopy !== null) {
            return $driveWorkingCopy;
        }
        $driveWorkingCopy = DriveWorkingCopy::newInstance();
        $driveWorkingCopy->driveSpaceId = (int)$driveSpace->id;
        $driveWorkingCopy->workingCopyKey = $workingCopyKey;
        $driveWorkingCopy->changeCursor = $this->getDriveChangesService()->findNewestChangeId((int)$driveSpace->id);
        try {
            /** @var DriveWorkingCopy $driveWorkingCopy */
            $driveWorkingCopy = $driveWorkingCopy->insert();
        } catch (Throwable $throwable) {
            $existingWorkingCopy = $this->findWorkingCopy($driveSpace, $workingCopyKey);
            if ($existingWorkingCopy === null) {
                throw $throwable;
            }
            return $existingWorkingCopy;
        }
        return $driveWorkingCopy;
    }

    /** The working copy of the space changed last (a sandbox that did not name its key) */
    public function findNewestWorkingCopy(DriveSpace $driveSpace): ?DriveWorkingCopy
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $alias = $repoClass::getBaseModelAlias();
        // DQL orders by a selected value only, never by an expression: the last change is a hidden select
        $queryBuilder->addSelect("COALESCE({$alias}.updated, {$alias}.created) AS HIDDEN lastChangeOrder")
            ->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->setParameter('driveSpaceId', (int)$driveSpace->id)
            ->orderBy('lastChangeOrder', 'DESC')
            ->addOrderBy("{$alias}.id", 'DESC')
            ->setMaxResults(1);
        $driveWorkingCopy = $repoClass->find($queryBuilder, false);
        return $driveWorkingCopy instanceof DriveWorkingCopy ? $this->repairCursorBeyondSpaceSequence($driveWorkingCopy) : null;
    }

    public function findWorkingCopy(DriveSpace $driveSpace, string $workingCopyKey): ?DriveWorkingCopy
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.workingCopyKey = :workingCopyKey")
            ->setParameter('driveSpaceId', (int)$driveSpace->id)
            ->setParameter('workingCopyKey', $workingCopyKey);
        $driveWorkingCopy = $repoClass->find($queryBuilder, false);
        return $driveWorkingCopy instanceof DriveWorkingCopy ? $this->repairCursorBeyondSpaceSequence($driveWorkingCopy) : null;
    }

    /**
     * A working copy whose cursor lies beyond its space's sequence gets the `spaceSeq` it stands for: up to 1.0.1 the
     * change feed answered the id of the newest change event it read as `toCursor`, and an acknowledgement stored that
     * id. Event ids count over every space, so such a cursor ran ahead of the space's sequence and the feed left out
     * every later change of the space (a pull answered nothing new until a fresh claim). The repaired cursor is the
     * `spaceSeq` of the newest event of the space up to that id ({@see DriveChangesService::findSpaceSeqOfCursor()});
     * it is stored, so the copy's readers (I1, I2, I3, I5) and the next acknowledgement see it. A cursor within the
     * sequence stays as it is. Under a READ_ONLY credential (a development workspace on production data) the repair
     * stays in the answer and nothing is written.
     */
    public function repairCursorBeyondSpaceSequence(DriveWorkingCopy $driveWorkingCopy): DriveWorkingCopy
    {
        $storedCursor = (int)$driveWorkingCopy->changeCursor;
        if ($storedCursor <= 0) {
            return $driveWorkingCopy;
        }
        $repairedCursor = $this->getDriveChangesService()->findSpaceSeqOfCursor((int)$driveWorkingCopy->driveSpaceId, $storedCursor);
        if ($repairedCursor === $storedCursor) {
            return $driveWorkingCopy;
        }
        $driveWorkingCopy->changeCursor = $repairedCursor;
        if (!DriveCallContextService::instance()->getClaims()->isReadOnly()) {
            $driveWorkingCopy->updatePartialIgnoringRights('changeCursor');
        }
        return $driveWorkingCopy;
    }

    /**
     * The base map the runner gets at claim: every live file of the space at its newest written version, overlaid with
     * the saved entries (so a lost runner gets its uncommitted state back), and the cursor to pull from afterwards.
     */
    public function buildBaseMap(DriveWorkingCopy $driveWorkingCopy): DriveWorkingCopyFiles
    {
        $driveSpace = $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveWorkingCopy->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $driveWorkingCopyFiles = new DriveWorkingCopyFiles();
        $rootNode = $this->getDriveNodesService()->findRootNode($driveSpace);
        if ($rootNode !== null) {
            $this->addFilesBelowFolder($driveWorkingCopyFiles, $rootNode, '');
        }
        foreach ($this->findEntries($driveWorkingCopy)->getElements() as $driveWorkingCopyEntry) {
            $previousFile = $driveWorkingCopyEntry->previousPath !== null ? $driveWorkingCopyFiles->findByPath($driveWorkingCopyEntry->previousPath) : null;
            if ($previousFile !== null && $driveWorkingCopyEntry->changeKind === DriveWorkingCopyEntry::CHANGE_MOVED) {
                $driveWorkingCopyFiles->remove($previousFile);
            }
            $driveWorkingCopyFile = $driveWorkingCopyFiles->findByPath((string)$driveWorkingCopyEntry->path) ?? new DriveWorkingCopyFile();
            $driveWorkingCopyFile->path = (string)$driveWorkingCopyEntry->path;
            $driveWorkingCopyFile->previousPath = $driveWorkingCopyEntry->previousPath;
            $driveWorkingCopyFile->driveNodeId ??= $driveWorkingCopyEntry->driveNodeId;
            $driveWorkingCopyFile->versionId = $driveWorkingCopyEntry->baseVersionId ?? $driveWorkingCopyFile->versionId;
            $driveWorkingCopyFile->changeKind = $driveWorkingCopyEntry->changeKind;
            $driveWorkingCopyFile->stagedDriveBlobId = $driveWorkingCopyEntry->stagedDriveBlobId;
            $driveWorkingCopyFile->conflictReason = $driveWorkingCopyEntry->conflictReason;
            $driveWorkingCopyFile->conflictVersionId = $driveWorkingCopyEntry->conflictVersionId;
            $driveWorkingCopyFiles->add($driveWorkingCopyFile);
        }
        return $driveWorkingCopyFiles;
    }

    /**
     * Saves changes of the sandbox: one entry per path (replacing an earlier saved change of the path) and, for new
     * content, a staged blob with its upload. Content the space knows (same SHA-256) is not uploaded again.
     *
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function stageChanges(DriveWorkingCopy $driveWorkingCopy, DriveStagedChanges $driveStagedChanges): DriveStagedUploads
    {
        if ($driveStagedChanges->count() > self::MAX_STAGED_CHANGES) {
            throw new BadRequestException(sprintf('At most %d changes are saved per call.', self::MAX_STAGED_CHANGES));
        }
        $driveSpace = $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveWorkingCopy->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $driveStagedUploads = new DriveStagedUploads();
        foreach ($driveStagedChanges->getElements() as $driveStagedChange) {
            $path = implode('/', DriveNodesService::splitPath($driveStagedChange->path));
            if ($path === '' || !in_array($driveStagedChange->changeKind, DriveWorkingCopyEntry::CHANGES, true)) {
                throw new BadRequestException(sprintf('"%s": a saved change needs a path and a kind of %s.', $driveStagedChange->path, implode(', ', DriveWorkingCopyEntry::CHANGES)));
            }
            if ($this->isExcludedPath($path)) {
                continue;
            }
            $driveWorkingCopyEntry = $this->findEntryByPath($driveWorkingCopy, $path) ?? DriveWorkingCopyEntry::newInstance();
            $driveWorkingCopyEntry->driveWorkingCopyId = (int)$driveWorkingCopy->id;
            $driveWorkingCopyEntry->driveSpaceId = (int)$driveSpace->id;
            $driveWorkingCopyEntry->path = $path;
            $driveWorkingCopyEntry->changeKind = $driveStagedChange->changeKind;
            $driveWorkingCopyEntry->previousPath = $driveStagedChange->previousPath !== null ? implode('/', DriveNodesService::splitPath($driveStagedChange->previousPath)) : null;
            $driveWorkingCopyEntry->conversationKey = $driveStagedChange->conversationKey ?? $driveWorkingCopyEntry->conversationKey;
            $driveWorkingCopyEntry->conflictReason = null;
            $driveWorkingCopyEntry->conflictVersionId = null;
            if (!isset($driveWorkingCopyEntry->id)) {
                $baseNode = $this->getDriveNodesService()->findNodeByPath($driveSpace, $driveWorkingCopyEntry->previousPath ?? $path);
                $driveWorkingCopyEntry->driveNodeId = $baseNode !== null && $baseNode->isFile() ? (int)$baseNode->id : null;
                $driveWorkingCopyEntry->baseVersionId = $driveStagedChange->baseVersionId ?? ($baseNode?->isFile() ? $baseNode->latestVersionId : null);
            }
            $driveWorkingCopyEntry->stagedDriveBlobId = null;
            if (in_array($driveStagedChange->changeKind, [DriveWorkingCopyEntry::CHANGE_ADDED, DriveWorkingCopyEntry::CHANGE_MODIFIED, DriveWorkingCopyEntry::CHANGE_MOVED], true)
                && ($driveStagedChange->sha256 !== null || $driveStagedChange->changeKind !== DriveWorkingCopyEntry::CHANGE_MOVED)
            ) {
                $driveUploadRequest = new DriveUploadRequest();
                $driveUploadRequest->sizeBytes = $driveStagedChange->sizeBytes;
                $driveUploadRequest->contentType = $driveStagedChange->contentType;
                $driveUploadRequest->contentMd5 = $driveStagedChange->contentMd5;
                $driveUploadRequest->sha256 = $driveStagedChange->sha256 !== null ? strtolower($driveStagedChange->sha256) : null;
                // the runner sends the bytes to the service's working-copy routes (I16-I18) with the copy's token
                $driveUploadReservation = $this->getDriveBlobsService()->reserveUpload($driveSpace, $driveUploadRequest, DriveBlob::STATE_UPLOADING, true);
                $driveWorkingCopyEntry->stagedDriveBlobId = $driveUploadReservation->driveBlobId;
                $driveStagedUpload = new DriveStagedUpload();
                $driveStagedUpload->path = $path;
                $driveStagedUpload->stagedBlob = $this->buildStagedBlobUpload($driveWorkingCopy, $driveUploadReservation);
                $driveStagedUploads->add($driveStagedUpload);
            }
            $driveWorkingCopyEntry->update();
        }
        return $driveStagedUploads;
    }

    /** The I16/I17/I18 facts of a staged blob with a working-copy token (PUT_STAGED) */
    public function buildStagedBlobUpload(DriveWorkingCopy $driveWorkingCopy, DriveUploadReservation $driveUploadReservation): DriveStagedBlobUpload
    {
        $driveStagedBlobUpload = new DriveStagedBlobUpload();
        $driveStagedBlobUpload->driveBlobId = $driveUploadReservation->driveBlobId;
        $driveStagedBlobUpload->sizeBytes = $driveUploadReservation->sizeBytes;
        $driveStagedBlobUpload->isContentKnown = $driveUploadReservation->isContentKnown;
        $driveStagedBlobUpload->isMultipart = $driveUploadReservation->isMultipart;
        $driveStagedBlobUpload->partSizeBytes = $driveUploadReservation->partSizeBytes;
        $driveStagedBlobUpload->partCount = $driveUploadReservation->partCount;
        if ($driveUploadReservation->isContentKnown) {
            return $driveStagedBlobUpload;
        }
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        $blobPath = $driveContentTokensService->getContentPathPrefix() . '/workingCopies/blobs/' . $driveUploadReservation->driveBlobId;
        $driveStagedBlobUpload->contentUrl = $blobPath . '/content';
        $driveStagedBlobUpload->partUrlPrefix = $driveUploadReservation->isMultipart ? $blobPath . '/parts' : null;
        $driveStagedBlobUpload->completeUrl = $blobPath . '/complete';
        $driveWorkingCopyToken = new DriveWorkingCopyToken();
        $driveWorkingCopyToken->driveWorkingCopyId = (int)$driveWorkingCopy->id;
        $driveWorkingCopyToken->driveSpaceId = (int)$driveWorkingCopy->driveSpaceId;
        $driveWorkingCopyToken->driveBlobId = (int)$driveUploadReservation->driveBlobId;
        $driveWorkingCopyToken->principalKey = DriveCallContextService::instance()->getPrincipalKey();
        $driveWorkingCopyToken->operations = [DriveWorkingCopyToken::OPERATION_PUT_STAGED];
        $driveWorkingCopyToken->expiresAt = time() + max(60, (int)(DriveServerSettings::get('settings.uploadUrlLifetimeSeconds') ?: 3600));
        $driveStagedBlobUpload->workingCopyToken = $driveContentTokensService->createWorkingCopyToken($driveWorkingCopyToken);
        $driveStagedBlobUpload->expiresAt = DateTime::fromTimestamp($driveWorkingCopyToken->expiresAt);
        return $driveStagedBlobUpload;
    }

    /**
     * Drops saved changes the sandbox reverted (the file equals its base again).
     *
     * @param string[] $paths
     */
    public function discardChanges(DriveWorkingCopy $driveWorkingCopy, array $paths): void
    {
        foreach ($paths as $path) {
            $driveWorkingCopyEntry = $this->findEntryByPath($driveWorkingCopy, (string)$path);
            if ($driveWorkingCopyEntry !== null) {
                $this->deleteEntry($driveWorkingCopyEntry);
            }
        }
    }

    /**
     * Commits saved changes: the given paths, or every entry (of one conversation when `$conversationKey` is given).
     * Each path is its own compare and swap; a conflict leaves that entry saved with its reason, the rest is committed.
     *
     * @param string[]|null $paths
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function commitChanges(
        DriveWorkingCopy $driveWorkingCopy,
        string $message,
        ?array $paths = null,
        ?DriveCommitResolutions $driveCommitResolutions = null,
        ?string $conversationKey = null,
        string $origin = DriveNode::ORIGIN_AGENT
    ): DriveCommitResult {
        $driveSpace = $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveWorkingCopy->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $driveCommitResult = new DriveCommitResult();
        $driveCommitResult->committedFiles = new DriveWorkingCopyFiles();
        $driveCommitResult->conflictedFiles = new DriveWorkingCopyFiles();
        $wantedPaths = $paths !== null ? array_flip(array_map('strval', $paths)) : null;
        foreach ($this->findEntries($driveWorkingCopy)->getElements() as $driveWorkingCopyEntry) {
            DriveOperationsService::extendLeaseOfCurrentOperation();
            if ($wantedPaths !== null && !isset($wantedPaths[(string)$driveWorkingCopyEntry->path])) {
                continue;
            }
            if ($wantedPaths === null && $conversationKey !== null && $driveWorkingCopyEntry->conversationKey !== null && $driveWorkingCopyEntry->conversationKey !== $conversationKey) {
                continue;
            }
            $driveCommitResolution = $driveCommitResolutions?->findByPath((string)$driveWorkingCopyEntry->path);
            try {
                $this->commitEntry($driveSpace, $driveWorkingCopy, $driveWorkingCopyEntry, $message, $driveCommitResolution, $origin, $driveCommitResult);
            } catch (BadRequestException|NotFoundException $refusal) {
                $driveCommitResult->refusedLines[] = $driveWorkingCopyEntry->path . ': ' . $refusal->getMessage();
            }
        }
        return $driveCommitResult;
    }

    /**
     * The files others changed in the space since the working copy's cursor, in their current state (a removed flag
     * for trashed or moved-away files). The runner applies them and acknowledges the cursor
     * ({@see acknowledgeChanges()}).
     */
    public function findChangesSince(DriveWorkingCopy $driveWorkingCopy, ?int $afterChangeId = null, int $limit = DriveChangesService::MAX_CHANGES_PER_PAGE): DriveWorkingCopyChanges
    {
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveWorkingCopy->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $this->repairCursorBeyondSpaceSequence($driveWorkingCopy);
        // a client that read the copy before its repair still sends the old cursor (an event id): read it as its spaceSeq
        $fromCursor = $this->getDriveChangesService()->findSpaceSeqOfCursor((int)$driveWorkingCopy->driveSpaceId, $afterChangeId ?? (int)$driveWorkingCopy->changeCursor);
        $driveChangeEvents = $this->getDriveChangesService()->findChangesSince((int)$driveWorkingCopy->driveSpaceId, $fromCursor, $limit + 1, null);
        $driveWorkingCopyChanges = new DriveWorkingCopyChanges();
        $driveWorkingCopyChanges->fromCursor = $fromCursor;
        $driveWorkingCopyChanges->toCursor = $fromCursor;
        $driveWorkingCopyChanges->changedFiles = new DriveWorkingCopyFiles();
        $changedNodeIds = [];
        $previousPathsByNodeId = [];
        $eventCount = 0;
        foreach ($driveChangeEvents->getElements() as $driveChangeEvent) {
            if ($eventCount >= $limit) {
                $driveWorkingCopyChanges->hasMore = true;
                break;
            }
            $eventCount++;
            // the cursor is the space's sequence (I11, I13), never the event id: ids count over every space
            $driveWorkingCopyChanges->toCursor = (int)($driveChangeEvent->spaceSeq ?? $driveWorkingCopyChanges->toCursor);
            if ($driveChangeEvent->workingCopyKey === $driveWorkingCopy->workingCopyKey || $driveChangeEvent->driveNodeId === null) {
                continue;
            }
            if ($driveChangeEvent->eventType === DriveChangeEvent::EVENT_READ_BY_AGENT) {
                continue;
            }
            $changedNodeIds[(int)$driveChangeEvent->driveNodeId] = true;
            if ($driveChangeEvent->previousPath !== null && !isset($previousPathsByNodeId[(int)$driveChangeEvent->driveNodeId])) {
                $previousPathsByNodeId[(int)$driveChangeEvent->driveNodeId] = $driveChangeEvent->previousPath;
            }
        }
        foreach (array_keys($changedNodeIds) as $changedNodeId) {
            $driveNode = $this->getDriveNodesService()->find($changedNodeId, false);
            if (!$driveNode instanceof DriveNode || $driveNode->isRoot()) {
                continue;
            }
            $driveWorkingCopyFile = new DriveWorkingCopyFile();
            $driveWorkingCopyFile->driveNodeId = (int)$driveNode->id;
            $driveWorkingCopyFile->path = $this->getDriveNodesService()->buildPath($driveNode);
            $driveWorkingCopyFile->previousPath = $previousPathsByNodeId[$changedNodeId] ?? null;
            $driveWorkingCopyFile->isRemoved = $driveNode->isTrashed();
            $driveWorkingCopyFile->isSystem = (bool)$driveNode->isSystem;
            if ($driveNode->isFile()) {
                $this->fillFileFacts($driveWorkingCopyFile, $driveNode);
            } elseif (!$driveNode->isFolder()) {
                continue;
            }
            $driveWorkingCopyChanges->changedFiles->add($driveWorkingCopyFile);
        }
        return $driveWorkingCopyChanges;
    }

    /**
     * Marks the working copy for a pull at the sandbox's next call: a writer outside the sandbox (a browser file sink,
     * an import) stored files the sandbox should see in the same turn. The change feed alone does not do: a file still
     * in the malware scan holds the cursor back. The mark is a column of the copy (docs/api.md E4, I15: no Redis mark in
     * the service), valid for a day; the sandbox's store reads it with {@see consumePullRequest()}.
     */
    public function requestPull(DriveWorkingCopy $driveWorkingCopy): void
    {
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveWorkingCopy->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $driveWorkingCopy->isPullRequested = true;
        $driveWorkingCopy->pullRequestedAt = new DateTime();
        $driveWorkingCopy->updatePartialIgnoringRights('isPullRequested', 'pullRequestedAt');
    }

    /** Whether a pull is requested for the working copy ({@see requestPull()}); leaves the mark in place */
    public function isPullRequested(DriveWorkingCopy $driveWorkingCopy): bool
    {
        if (!($driveWorkingCopy->isPullRequested ?? false)) {
            return false;
        }
        $pullRequestedAt = $driveWorkingCopy->pullRequestedAt ?? null;
        return $pullRequestedAt === null || $pullRequestedAt->getTimestamp() > time() - self::PULL_MARK_TTL_SECONDS;
    }

    /**
     * Whether a pull was requested; removes the mark (the caller pulls now). One conditional UPDATE: of two callers
     * at once only one consumes the mark.
     */
    public function consumePullRequest(DriveWorkingCopy $driveWorkingCopy): bool
    {
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveWorkingCopy->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $isPullRequested = $this->isPullRequested($driveWorkingCopy);
        $affectedRows = EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . DBDriveWorkingCopyModel::getTableName() . '" SET "isPullRequested" = false, "pullRequestedAt" = NULL WHERE "id" = ? AND "isPullRequested" = true',
            [(int)$driveWorkingCopy->id]
        );
        $driveWorkingCopy->isPullRequested = false;
        $driveWorkingCopy->pullRequestedAt = null;
        return $isPullRequested && $affectedRows > 0;
    }

    /**
     * The runner applied the changes up to the cursor (a `spaceSeq`). A cursor beyond the space's sequence is never
     * stored (it would hide every later change from the feed): it is read as the `spaceSeq` it stands for.
     */
    public function acknowledgeChanges(DriveWorkingCopy $driveWorkingCopy, int $toCursor): void
    {
        $this->repairCursorBeyondSpaceSequence($driveWorkingCopy);
        $toCursor = $this->getDriveChangesService()->findSpaceSeqOfCursor((int)$driveWorkingCopy->driveSpaceId, $toCursor);
        if ($toCursor <= (int)$driveWorkingCopy->changeCursor) {
            return;
        }
        $driveWorkingCopy->changeCursor = $toCursor;
        $driveWorkingCopy->updatePartialIgnoringRights('changeCursor');
    }

    /**
     * The saved entries after the host flushed its live sandbox ({@see DriveWorkingCopyListener::beforeWorkingCopyRead()}):
     * what a status shows.
     */
    public function findCurrentEntries(DriveWorkingCopy $driveWorkingCopy): DriveWorkingCopyEntries
    {
        return $this->findEntries($driveWorkingCopy);
    }

    /** The saved entries of a working copy, by path (as saved; {@see findCurrentEntries()} flushes the sandbox first) */
    public function findEntries(DriveWorkingCopy $driveWorkingCopy): DriveWorkingCopyEntries
    {
        $repoClass = new DBDriveWorkingCopyEntries();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveWorkingCopyId = :driveWorkingCopyId")
            ->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->setParameter('driveWorkingCopyId', (int)$driveWorkingCopy->id)
            ->setParameter('driveSpaceId', (int)$driveWorkingCopy->driveSpaceId)
            ->orderBy("{$alias}.path", 'ASC');
        $driveWorkingCopyEntries = $repoClass->find($queryBuilder, false);
        return $driveWorkingCopyEntries instanceof DriveWorkingCopyEntries ? $driveWorkingCopyEntries : new DriveWorkingCopyEntries();
    }

    /**
     * The nodes among `$driveNodeIds` that a working copy of the space holds saved, uncommitted changes of.
     *
     * @param int[] $driveNodeIds
     * @return int[]
     */
    public function findNodeIdsWithStagedChanges(int $driveSpaceId, array $driveNodeIds): array
    {
        $driveNodeIds = array_values(array_unique(array_filter(array_map('intval', $driveNodeIds))));
        if ($driveNodeIds === []) {
            return [];
        }
        $repoClass = new DBDriveWorkingCopyEntries();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->select("DISTINCT {$alias}.driveNodeId")
            ->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.driveNodeId IN (:driveNodeIds)")
            ->setParameter('driveSpaceId', $driveSpaceId)
            ->setParameter('driveNodeIds', $driveNodeIds);
        DBDriveWorkingCopyEntry::applyReadRightsQuery($queryBuilder);
        return array_values(array_map('intval', $queryBuilder->getQuery()->getSingleColumnResult()));
    }

    public function findEntryByPath(DriveWorkingCopy $driveWorkingCopy, string $path): ?DriveWorkingCopyEntry
    {
        $repoClass = new DBDriveWorkingCopyEntry();
        $queryBuilder = $repoClass::createQueryBuilder();
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveWorkingCopyId = :driveWorkingCopyId")
            ->andWhere("{$alias}.path = :path")
            ->setParameter('driveWorkingCopyId', (int)$driveWorkingCopy->id)
            ->setParameter('path', $path);
        $driveWorkingCopyEntry = $repoClass->find($queryBuilder, false);
        return $driveWorkingCopyEntry instanceof DriveWorkingCopyEntry && $driveWorkingCopyEntry->path === $path ? $driveWorkingCopyEntry : null;
    }

    /** True for a path the working copy never commits (`.venv`, `node_modules`, `.git`, …) */
    /**
     * Fills the blob facts of files (B5): the staged blob's, else the one of `driveBlobId`; one query for all.
     *
     * @param iterable<\DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyFile> $driveWorkingCopyFiles
     */
    public function applyBlobFacts(iterable $driveWorkingCopyFiles): void
    {
        $driveBlobIds = [];
        foreach ($driveWorkingCopyFiles as $driveWorkingCopyFile) {
            $driveBlobId = $driveWorkingCopyFile->stagedDriveBlobId ?? $driveWorkingCopyFile->driveBlobId;
            if ($driveBlobId !== null) {
                $driveBlobIds[(int)$driveBlobId] = true;
            }
        }
        if ($driveBlobIds === []) {
            return;
        }
        $driveBlobsById = [];
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            foreach ($this->getDriveBlobsService()->findBlobsByIds(array_keys($driveBlobIds))->getElements() as $driveBlob) {
                $driveBlobsById[(int)$driveBlob->id] = $driveBlob;
            }
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        foreach ($driveWorkingCopyFiles as $driveWorkingCopyFile) {
            $driveBlob = $driveBlobsById[(int)($driveWorkingCopyFile->stagedDriveBlobId ?? $driveWorkingCopyFile->driveBlobId ?? 0)] ?? null;
            if ($driveBlob === null || !$driveWorkingCopyFile instanceof DriveWorkingCopyFile) {
                continue;
            }
            $driveWorkingCopyFile->blobState = $driveBlob->state;
            $driveWorkingCopyFile->blobStateReasonCode = DriveProviderMalwareScansService::findStateReasonCodeForCaller($driveBlob);
            $driveWorkingCopyFile->blobCreatedAt = $driveBlob->changeHistory?->createdTime ?? null;
        }
    }

    public function isExcludedPath(string $path): bool
    {
        $excludedNames = DriveServerSettings::get('settings.workingCopyExcludedNames');
        $excludedNames = is_array($excludedNames) ? array_flip($excludedNames) : [];
        foreach (explode('/', $path) as $pathSegment) {
            if (isset($excludedNames[$pathSegment])) {
                return true;
            }
        }
        return false;
    }

    /**
     * @throws BadRequestException
     * @throws NotFoundException
     * @throws InternalErrorException
     */
    protected function commitEntry(
        DriveSpace $driveSpace,
        DriveWorkingCopy $driveWorkingCopy,
        DriveWorkingCopyEntry $driveWorkingCopyEntry,
        string $message,
        ?DriveCommitResolution $driveCommitResolution,
        string $origin,
        DriveCommitResult $driveCommitResult
    ): void {
        $path = (string)$driveWorkingCopyEntry->path;
        if ($driveCommitResolution?->resolution === DriveCommitResolution::RESOLUTION_THEIRS) {
            $this->deleteEntry($driveWorkingCopyEntry);
            return;
        }
        $baseNode = $driveWorkingCopyEntry->driveNodeId !== null ? $this->getDriveNodesService()->find((int)$driveWorkingCopyEntry->driveNodeId, false) : null;
        $baseNode = $baseNode instanceof DriveNode && $baseNode->driveSpaceId === $driveSpace->id ? $baseNode : null;
        $ignoresExpectedVersion = $driveCommitResolution?->resolution === DriveCommitResolution::RESOLUTION_MINE;

        if ($driveWorkingCopyEntry->changeKind === DriveWorkingCopyEntry::CHANGE_DELETED) {
            if ($baseNode === null || $baseNode->isTrashed()) {
                $this->deleteEntry($driveWorkingCopyEntry);
                return;
            }
            if (!$ignoresExpectedVersion && $baseNode->latestVersionId !== $driveWorkingCopyEntry->baseVersionId) {
                $this->markConflict($driveWorkingCopyEntry, 'the file has a newer version in the drive; deleting it would drop that version', $baseNode->latestVersionId, $driveCommitResult);
                return;
            }
            $this->getDriveNodesService()->trashNode($baseNode, $driveWorkingCopy->workingCopyKey);
            $this->addCommittedFile($driveCommitResult, $driveWorkingCopyEntry, $baseNode, null, $baseNode->latestVersionId !== null ? (int)$baseNode->latestVersionId : null);
            $this->deleteEntry($driveWorkingCopyEntry);
            return;
        }

        $targetPath = $path;
        if ($driveCommitResolution?->resolution === DriveCommitResolution::RESOLUTION_BOTH) {
            $bothName = trim((string)$driveCommitResolution->bothName);
            if ($bothName === '' || DriveNode::findInvalidNameReason($bothName) !== null) {
                throw new BadRequestException('resolution "both" needs a valid file name for your version');
            }
            DriveNodesService::requireNameWithoutUnsafeCharacters($bothName);
            $targetPath = (dirname($path) !== '.' ? dirname($path) . '/' : '') . $bothName;
            $baseNode = null;
        }
        $targetPathSegments = DriveNodesService::splitPath($targetPath);
        $fileName = (string)array_pop($targetPathSegments);
        $folderPath = implode('/', $targetPathSegments);

        if ($baseNode !== null && $baseNode->isTrashed()) {
            if (!$ignoresExpectedVersion) {
                $this->markConflict($driveWorkingCopyEntry, 'the file was trashed in the drive', $baseNode->latestVersionId, $driveCommitResult);
                return;
            }
            $this->getDriveNodesService()->restoreNode($baseNode, $driveWorkingCopy->workingCopyKey);
        }

        $folderNode = $this->getDriveNodesService()->findOrCreateFolderPath($driveSpace, $folderPath, null, $driveWorkingCopy->workingCopyKey);
        if ($baseNode !== null && ($baseNode->parentNodeId !== $folderNode->id || $baseNode->name !== $fileName)) {
            $this->getDriveNodesService()->moveNode($baseNode, $folderNode, $fileName, $driveWorkingCopy->workingCopyKey);
        }

        if ($driveWorkingCopyEntry->stagedDriveBlobId === null) {
            // a move without new content
            if ($baseNode !== null) {
                $this->addCommittedFile($driveCommitResult, $driveWorkingCopyEntry, $baseNode);
            }
            $this->deleteEntry($driveWorkingCopyEntry);
            return;
        }
        $stagedBlob = $this->requireUploadedBlob((int)$driveWorkingCopyEntry->stagedDriveBlobId);

        $driveFileWrite = new DriveFileWrite();
        $driveFileWrite->driveBlobId = (int)$stagedBlob->id;
        $driveFileWrite->comment = $message;
        $driveFileWrite->origin = $origin;
        $driveFileWrite->isContentUntrusted = (bool)($baseNode?->isContentUntrusted ?? false);
        $driveFileWrite->expectedLatestVersionId = $baseNode !== null ? $driveWorkingCopyEntry->baseVersionId : null;
        $driveFileWrite->ignoresExpectedVersion = $ignoresExpectedVersion;
        $driveFileWrite->authorPrincipalKey = $this->findActingPrincipalKey();
        $driveFileWrite->onBehalfOfPrincipalKey = $this->findOnBehalfOfPrincipalKey();
        $driveFileWrite->conversationKey = $driveWorkingCopyEntry->conversationKey;
        $driveFileWrite->workingCopyKey = $driveWorkingCopy->workingCopyKey;
        $driveFileWriteResult = $baseNode !== null
            ? $this->getDriveVersionsService()->writeVersionOfNode($baseNode, $stagedBlob, $driveFileWrite)
            : $this->getDriveVersionsService()->writeFile($driveSpace, $folderNode, $fileName, $driveFileWrite);
        if ($driveFileWriteResult->isConflict) {
            $this->markConflict($driveWorkingCopyEntry, (string)$driveFileWriteResult->conflictReason, $driveFileWriteResult->conflictVersionId, $driveCommitResult);
            return;
        }
        if ($driveFileWriteResult->driveFileVersion !== null) {
            $isScanned = $this->getDriveNodesService()->isContentScannedAt($driveFileWriteResult->driveNode);
            $this->getDriveVersionsService()->ingestVersion($driveFileWriteResult->driveFileVersion, $isScanned, $driveWorkingCopy->workingCopyKey);
        } elseif ($driveFileWriteResult->isUnchanged && $stagedBlob->state !== DriveBlob::STATE_RELEASED) {
            $this->getDriveBlobsService()->markForPurge($stagedBlob);
        }
        $committedNode = $driveFileWriteResult->driveNode ?? $baseNode;
        if ($committedNode !== null) {
            $freshNode = $this->getDriveNodesService()->find((int)$committedNode->id, false);
            // the version the commit replaced: only when it wrote one (the entry is deleted below)
            $previousVersionId = $driveFileWriteResult->driveFileVersion !== null ? $driveFileWriteResult->previousVersionId : null;
            $this->addCommittedFile($driveCommitResult, $driveWorkingCopyEntry, $freshNode instanceof DriveNode ? $freshNode : $committedNode, $targetPath, $previousVersionId);
        }
        $this->deleteEntry($driveWorkingCopyEntry);
    }

    /**
     * The staged blob of an entry with its bytes in the store (completes its upload on first use).
     *
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    protected function requireUploadedBlob(int $driveBlobId): DriveBlob
    {
        $driveBlob = $this->getDriveBlobsService()->find($driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob) {
            throw new BadRequestException(sprintf('The saved content (blob %d) is gone: save the file again.', $driveBlobId));
        }
        if ($driveBlob->state === DriveBlob::STATE_UPLOADING) {
            $driveBlob = $this->getDriveBlobsService()->completeUpload($driveBlob, DriveBlob::STATE_STAGED);
        }
        if (in_array($driveBlob->state, [DriveBlob::STATE_FAILED, DriveBlob::STATE_PURGING], true)) {
            throw new BadRequestException(sprintf('The saved content (blob %d) failed: %s. Save the file again.', $driveBlobId, (string)$driveBlob->stateReason));
        }
        return $driveBlob;
    }

    protected function markConflict(DriveWorkingCopyEntry $driveWorkingCopyEntry, string $conflictReason, ?int $conflictVersionId, DriveCommitResult $driveCommitResult): void
    {
        $driveWorkingCopyEntry->conflictReason = mb_substr($conflictReason, 0, 1000);
        $driveWorkingCopyEntry->conflictVersionId = $conflictVersionId;
        $driveWorkingCopyEntry->updatePartialIgnoringRights('conflictReason', 'conflictVersionId');
        $driveWorkingCopyFile = new DriveWorkingCopyFile();
        $driveWorkingCopyFile->path = (string)$driveWorkingCopyEntry->path;
        $driveWorkingCopyFile->driveNodeId = $driveWorkingCopyEntry->driveNodeId;
        $driveWorkingCopyFile->versionId = $driveWorkingCopyEntry->baseVersionId;
        $driveWorkingCopyFile->changeKind = $driveWorkingCopyEntry->changeKind;
        $driveWorkingCopyFile->stagedDriveBlobId = $driveWorkingCopyEntry->stagedDriveBlobId;
        $driveWorkingCopyFile->conflictReason = $driveWorkingCopyEntry->conflictReason;
        $driveWorkingCopyFile->conflictVersionId = $conflictVersionId;
        $driveCommitResult->conflictedFiles->add($driveWorkingCopyFile);
    }

    /**
     * @param int|null $previousVersionId the version that was the file's newest before the commit, when the commit
     *     wrote a new one or trashed the file
     */
    protected function addCommittedFile(DriveCommitResult $driveCommitResult, DriveWorkingCopyEntry $driveWorkingCopyEntry, DriveNode $driveNode, ?string $path = null, ?int $previousVersionId = null): void
    {
        $driveWorkingCopyFile = new DriveWorkingCopyFile();
        $driveWorkingCopyFile->path = $path ?? (string)$driveWorkingCopyEntry->path;
        $driveWorkingCopyFile->previousPath = $driveWorkingCopyEntry->previousPath;
        $driveWorkingCopyFile->previousVersionId = $previousVersionId;
        $driveWorkingCopyFile->conversationKey = $driveWorkingCopyEntry->conversationKey ?? null;
        $driveWorkingCopyFile->changeKind = $driveWorkingCopyEntry->driveNodeId === null ? DriveWorkingCopyEntry::CHANGE_ADDED : $driveWorkingCopyEntry->changeKind;
        $driveWorkingCopyFile->driveNodeId = (int)$driveNode->id;
        $this->fillFileFacts($driveWorkingCopyFile, $driveNode);
        $driveCommitResult->committedFiles->add($driveWorkingCopyFile);
    }

    protected function fillFileFacts(DriveWorkingCopyFile $driveWorkingCopyFile, DriveNode $driveNode): void
    {
        $driveWorkingCopyFile->versionId = $driveNode->latestVersionId;
        $driveWorkingCopyFile->versionNumber = $driveNode->versionNumber;
        $driveWorkingCopyFile->sha256 = $driveNode->sha256;
        $driveWorkingCopyFile->sizeBytes = $driveNode->sizeBytes;
        $driveWorkingCopyFile->contentType = $driveNode->contentType;
        $driveWorkingCopyFile->isSystem = (bool)$driveNode->isSystem;
        if ($driveNode->latestVersionId !== null) {
            $driveFileVersion = $this->getDriveVersionsService()->find((int)$driveNode->latestVersionId, false);
            $driveWorkingCopyFile->driveBlobId = $driveFileVersion?->driveBlobId;
        }
    }

    protected function addFilesBelowFolder(DriveWorkingCopyFiles $driveWorkingCopyFiles, DriveNode $folderNode, string $folderPath): void
    {
        $cursor = null;
        do {
            $childNodes = $this->getDriveNodesService()->findChildren($folderNode, $cursor, DriveNodesService::MAX_LIST_LIMIT);
            $lastChildNode = null;
            foreach ($childNodes->getElements() as $childNode) {
                $lastChildNode = $childNode;
                if ($driveWorkingCopyFiles->count() >= self::MAX_BASE_MAP_FILES) {
                    return;
                }
                $childPath = ($folderPath !== '' ? $folderPath . '/' : '') . $childNode->name;
                if ($childNode->isFolder()) {
                    $this->addFilesBelowFolder($driveWorkingCopyFiles, $childNode, $childPath);
                    continue;
                }
                if (!$childNode->isFile() || $childNode->latestVersionId === null) {
                    continue;
                }
                $driveWorkingCopyFile = new DriveWorkingCopyFile();
                $driveWorkingCopyFile->path = $childPath;
                $driveWorkingCopyFile->driveNodeId = (int)$childNode->id;
                $this->fillFileFacts($driveWorkingCopyFile, $childNode);
                $driveWorkingCopyFiles->add($driveWorkingCopyFile);
            }
            $cursor = $lastChildNode !== null && $childNodes->count() >= DriveNodesService::MAX_LIST_LIMIT ? DriveNodesService::buildListCursor($lastChildNode) : null;
        } while ($cursor !== null);
    }

    protected function deleteEntry(DriveWorkingCopyEntry $driveWorkingCopyEntry): void
    {
        DBDriveWorkingCopyEntry::createQueryBuilder()
            ->delete(DBDriveWorkingCopyEntry::BASE_ORM_MODEL, 'entry')
            ->where('entry.id = :entryId')
            ->setParameter('entryId', (int)$driveWorkingCopyEntry->id)
            ->getQuery()->execute();
    }

    /** The acting account ({@see DriveChangesService::findActingPrincipalKeyOfCurrentCaller()}, the one hook a host overrides) */
    protected function findActingPrincipalKey(): ?string
    {
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
        return $driveChangesService->findActingPrincipalKeyOfCurrentCaller();
    }

    /** The account the acting account acts for ({@see DriveChangesService::findOnBehalfOfPrincipalKeyOfCurrentCaller()}) */
    protected function findOnBehalfOfPrincipalKey(): ?string
    {
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
        return $driveChangesService->findOnBehalfOfPrincipalKeyOfCurrentCaller();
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

    /** Whether the blob is staged (`stagedDriveBlobId`) in an entry of exactly this working copy */
    public function isBlobStagedInWorkingCopy(int $driveWorkingCopyId, int $driveBlobId): bool
    {
        return (bool)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM "' . DBDriveWorkingCopyEntryModel::getTableName() . '" WHERE "driveWorkingCopyId" = ? AND "stagedDriveBlobId" = ?)',
            [$driveWorkingCopyId, $driveBlobId]
        );
    }

    /** Whether a restore read may give the blob to this working copy: staged in it, or the blob of a version of its space */
    public function isBlobRestorableIntoWorkingCopy(int $driveWorkingCopyId, int $driveSpaceId, int $driveBlobId): bool
    {
        return $this->isBlobStagedInWorkingCopy($driveWorkingCopyId, $driveBlobId) || (bool)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM "' . DBDriveFileVersionModel::getTableName() . '" WHERE "driveSpaceId" = ? AND "driveBlobId" = ?)',
            [$driveSpaceId, $driveBlobId]
        );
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
}
