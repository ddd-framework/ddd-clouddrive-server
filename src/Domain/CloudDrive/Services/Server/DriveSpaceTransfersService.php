<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeBulkSkipWithCode;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeSkipReason;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeCounts;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveSpaceTransferPreview;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEventPayload;
use DDD\Domain\CloudDrive\Entities\Server\Transfers\DriveSpaceTransferResult;
use DDD\Domain\CloudDrive\Entities\Server\Transfers\DriveTransfer;
use DDD\Domain\CloudDrive\Entities\Transfers\DriveTransferredNode;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceConflictException;
use DDD\Domain\CloudDrive\Entities\TypePolicies\DriveTypePolicy;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileWrite;
use DDD\Domain\CloudDrive\MessageHandlers\DriveSpaceTransferMessage;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceNotFoundException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use Throwable;

/**
 * Moves files and folders to another space in two steps (docs/api.md H1-H4):
 * - preview (H1): quota of the target, taken names, what the target's type policy refuses; `lostLinks` stays empty
 *   (the host adds them from its link tables);
 * - step 1, prepare (H2): inside the store a copy of each file's current content (no byte passes PHP), the file written
 *   in the target (its ingest scans it under the target's rules); the moved source nodes stay untouched and locked
 *   (`lockedByDriveTransferId`: move, trash, metadata and a new version answer 409 `NODE_LOCKED_BY_TRANSFER`). The id
 *   mapping is stored on the {@see DriveTransfer} (PREPARED). Synchronous by default; with `asyncTransfer` as a job
 *   ({@see DriveSpaceTransferMessage}, state QUEUED) that writes `TRANSFER_PREPARED` to the feed when done;
 * - step 2, finalize (H4): the host has moved its links; the moved source nodes are purged at once (no trash).
 * A folder moves with its live content; a file the target refuses stays in the source (and so does its folder). The
 * history of versions stays behind. Needs the write right on both spaces, checked when the transfer is asked (4.7).
 */
class DriveSpaceTransfersService extends Service
{
    /** @var int The most files one transfer moves (subtrees included) */
    public const int MAX_TRANSFERRED_FILES = 2000;

    /**
     * What moving the nodes (all of one space) into the target would do; nothing is written.
     *
     * @throws BadRequestException
     * @throws ForbiddenException
     * @throws NotFoundException
     */
    public function previewTransfer(DriveNodes $driveNodes, DriveSpace $targetDriveSpace, ?DriveNode $targetFolderNode): DriveSpaceTransferPreview
    {
        $sourceDriveSpace = $this->requireTransferSpaces($driveNodes, $targetDriveSpace);
        $targetFolderNode = $this->requireTargetFolder($targetDriveSpace, $targetFolderNode);
        $driveTypePolicy = $this->getDriveTypePoliciesService()->buildTypePolicyForSpace($targetDriveSpace, $this->getDriveSpacesService()->getCurrentAudience());
        $driveSpaceTransferPreview = new DriveSpaceTransferPreview();
        $driveSpaceTransferPreview->sourceDriveSpaceId = (int)$sourceDriveSpace->id;
        $driveSpaceTransferPreview->targetDriveSpaceId = (int)$targetDriveSpace->id;
        $subtreeNodes = new DriveNodes();
        foreach ($driveNodes->getElements() as $driveNode) {
            if ($this->getDriveNodesService()->findChildByName($targetFolderNode, (string)$driveNode->name) !== null) {
                DriveNodeBulkSkipWithCode::addTo($driveSpaceTransferPreview->nameConflicts, (int)$driveNode->id, DriveNodeBulkSkipWithCode::REASON_NAME_TAKEN, sprintf('"%s" exists in the target folder: it moves as "%s"', $driveNode->name, $this->getDriveNodesService()->findFreeName($targetFolderNode, (string)$driveNode->name)));
            }
            $this->collectSubtree($driveNode, $subtreeNodes);
        }
        foreach ($subtreeNodes->getElements() as $subtreeNode) {
            if ($subtreeNode->isFolder()) {
                $driveSpaceTransferPreview->folderCount++;
                continue;
            }
            $fileRefusal = $this->findFileRefusal($subtreeNode, $driveTypePolicy);
            if ($fileRefusal !== null) {
                DriveNodeBulkSkipWithCode::addTo($driveSpaceTransferPreview->refused, (int)$subtreeNode->id, $fileRefusal->reasonCode, $fileRefusal->reason);
                continue;
            }
            $driveSpaceTransferPreview->fileCount++;
            $driveSpaceTransferPreview->totalBytes += (int)$subtreeNode->sizeBytes;
        }
        $driveSpaceTransferPreview->targetFreeBytes = max(0, $targetDriveSpace->getEffectiveQuotaBytes() - (int)$targetDriveSpace->usedBytes);
        $driveSpaceTransferPreview->fitsTargetQuota = $driveSpaceTransferPreview->totalBytes <= $driveSpaceTransferPreview->targetFreeBytes;
        // lostLinks stays empty: the host adds the links of its own tables (docs/api.md H1)
        $driveSpaceTransferPreview->isTransferable = $driveSpaceTransferPreview->fitsTargetQuota
            && ($driveSpaceTransferPreview->fileCount > 0 || $driveSpaceTransferPreview->folderCount > 0)
            && $driveSpaceTransferPreview->fileCount <= static::MAX_TRANSFERRED_FILES;
        return $driveSpaceTransferPreview;
    }

    /**
     * H2: checks the rights now (both spaces WRITE), stores the transfer and runs step 1 right here, or queues it
     * (`$async`, default `CloudDrive.Server.settings.asyncTransfer`): the answer is QUEUED then.
     *
     * @throws BadRequestException
     * @throws ForbiddenException
     * @throws NotFoundException
     * @throws InternalErrorException
     */
    public function transferNodes(DriveNodes $driveNodes, DriveSpace $targetDriveSpace, ?DriveNode $targetFolderNode, ?bool $async = null): DriveSpaceTransferResult
    {
        $sourceDriveSpace = $this->requireTransferSpaces($driveNodes, $targetDriveSpace);
        $targetFolderNode = $this->requireTargetFolder($targetDriveSpace, $targetFolderNode);
        $driveNodeIds = [];
        foreach ($driveNodes->getElements() as $driveNode) {
            if (($driveNode->lockedByDriveTransferId ?? null) !== null) {
                throw DriveServiceConflictException::withReason(DriveReasonCodes::NODE_LOCKED_BY_TRANSFER, sprintf('Node %d is held by transfer %d.', (int)$driveNode->id, (int)$driveNode->lockedByDriveTransferId));
            }
            $driveNodeIds[] = (int)$driveNode->id;
        }
        $driveCallContextService = DriveCallContextService::instance();
        $driveTransfer = DriveTransfer::newInstance();
        $driveTransfer->sourceDriveSpaceId = (int)$sourceDriveSpace->id;
        $driveTransfer->targetDriveSpaceId = (int)$targetDriveSpace->id;
        $driveTransfer->targetFolderNodeId = (int)$targetFolderNode->id;
        $driveTransfer->setDriveNodeIds($driveNodeIds);
        $driveTransfer->state = DriveTransfer::STATE_QUEUED;
        $driveTransfer->principalKey = $driveCallContextService->getPrincipalKey();
        $driveTransfer->onBehalfOfPrincipalKey = $driveCallContextService->getOnBehalfOfPrincipalKey();
        $driveTransfer->audience = $this->getDriveSpacesService()->getCurrentAudience();
        $driveTransfer = $this->getDriveTransfersService()->storeTransfer($driveTransfer);
        if ($async ?? (bool)DriveServerSettings::get('settings.asyncTransfer')) {
            // dispatched in the caller's transaction (Doctrine transport in the same database, docs/api.md 4.1)
            (new DriveSpaceTransferMessage((int)$driveTransfer->id))->dispatch();
            return $this->buildResultOfTransfer($driveTransfer);
        }
        return $this->prepareTransfer($driveTransfer, false);
    }

    /**
     * The job of {@see DriveSpaceTransferMessage}: step 1 of a QUEUED transfer under the job's claims (no space rights);
     * a failure marks the transfer FAILED with its reason.
     *
     * @throws InternalErrorException
     */
    public function prepareQueuedTransfer(int $driveTransferId): DriveSpaceTransferResult
    {
        $driveTransfer = $this->getDriveTransfersService()->findTransfer($driveTransferId);
        if ($driveTransfer === null) {
            throw new NotFoundException(sprintf('Transfer %d not found.', $driveTransferId));
        }
        if ($driveTransfer->state !== DriveTransfer::STATE_QUEUED) {
            return $this->buildResultOfTransfer($driveTransfer);
        }
        try {
            return $this->prepareTransfer($driveTransfer, true);
        } catch (Throwable $throwable) {
            $driveTransfer->state = DriveTransfer::STATE_FAILED;
            $driveTransfer->failureReason = mb_substr($throwable->getMessage(), 0, 1000);
            $this->getDriveTransfersService()->storeTransfer($driveTransfer);
            throw $throwable;
        }
    }

    /**
     * Step 1: writes the target, locks the moved source nodes, stores the result (PREPARED). The nodes are read as they
     * are now (trashed ones skipped). With `$writesFeedEvent` (the queued way) the source space's feed gets
     * `TRANSFER_PREPARED` with the id mapping.
     *
     * @throws InternalErrorException
     */
    protected function prepareTransfer(DriveTransfer $driveTransfer, bool $writesFeedEvent): DriveSpaceTransferResult
    {
        $driveSpacesService = $this->getDriveSpacesService();
        $previousAudience = $driveSpacesService->enableAudience((string)($driveTransfer->audience ?? DriveSpace::AUDIENCE_INTERNAL));
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $sourceDriveSpace = $driveSpacesService->find((int)$driveTransfer->sourceDriveSpaceId, false);
            $targetDriveSpace = $driveSpacesService->find((int)$driveTransfer->targetDriveSpaceId, false);
            if (!$sourceDriveSpace instanceof DriveSpace || !$targetDriveSpace instanceof DriveSpace) {
                throw new NotFoundException('A space of the transfer no longer exists.');
            }
            $driveNodes = new DriveNodes();
            foreach ($driveTransfer->getDriveNodeIds() as $driveNodeId) {
                $driveNode = $this->getDriveNodesService()->findNodeOfSpace($sourceDriveSpace, (int)$driveNodeId);
                if ($driveNode !== null && !$driveNode->isTrashed()) {
                    $driveNodes->add($driveNode);
                }
            }
            $targetFolderNode = $this->getDriveNodesService()->findNodeOfSpace($targetDriveSpace, (int)$driveTransfer->targetFolderNodeId);
            $targetFolderNode = $this->requireTargetFolder($targetDriveSpace, $targetFolderNode);
            return $this->getDriveTransactionsService()->runInCurrentOrNewTransaction(
                $this->prepareTransferInTransaction(...),
                $driveTransfer,
                $sourceDriveSpace,
                $driveNodes,
                $targetDriveSpace,
                $targetFolderNode,
                $writesFeedEvent
            );
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
            $driveSpacesService->restoreAudience($previousAudience);
        }
    }

    /** {@see prepareTransfer()} inside its transaction: the target written, the sources locked, the record PREPARED */
    protected function prepareTransferInTransaction(
        DriveTransfer $driveTransfer,
        DriveSpace $sourceDriveSpace,
        DriveNodes $driveNodes,
        DriveSpace $targetDriveSpace,
        DriveNode $targetFolderNode,
        bool $writesFeedEvent
    ): DriveSpaceTransferResult {
        $driveSpaceTransferResult = $this->writeTarget($sourceDriveSpace, $driveNodes, $targetDriveSpace, $targetFolderNode);
        $lockedRootNodeIds = $driveSpaceTransferResult->lockedRootNodeIds;
        $lockedFileNodeIds = $driveSpaceTransferResult->lockedFileNodeIds;
        $this->lockSourceNodes((int)$driveTransfer->id, $lockedRootNodeIds, $lockedFileNodeIds);
        $driveTransfer->state = DriveTransfer::STATE_PREPARED;
        $driveTransfer->preparedAt = new DateTime();
        $driveTransfer->resultJson = json_encode([
            'processedCount' => $driveSpaceTransferResult->processedCount,
            'fileCount' => $driveSpaceTransferResult->fileCount,
            'folderCount' => $driveSpaceTransferResult->folderCount,
            'transferredNodes' => array_map(static fn(DriveTransferredNode $node) => [$node->sourceDriveNodeId, $node->targetDriveNodeId], $driveSpaceTransferResult->transferredNodes->getElements()),
            'skipped' => array_map(static fn($skip) => [(int)$skip->driveNodeId, (string)$skip->reason, $skip instanceof DriveNodeBulkSkipWithCode ? $skip->reasonCode : null], $driveSpaceTransferResult->skipped->getElements()),
            'purgeRootNodeIds' => $lockedRootNodeIds,
            'purgeFileNodeIds' => $lockedFileNodeIds,
        ], JSON_THROW_ON_ERROR);
        $this->getDriveTransfersService()->storeTransfer($driveTransfer);
        if ($writesFeedEvent) {
            $driveChangeEventPayload = new DriveChangeEventPayload();
            $driveChangeEventPayload->driveTransferId = (int)$driveTransfer->id;
            $driveChangeEventPayload->sourceDriveSpaceId = (int)$sourceDriveSpace->id;
            $driveChangeEventPayload->targetDriveSpaceId = (int)$targetDriveSpace->id;
            $driveChangeEventPayload->transferredNodes = $driveSpaceTransferResult->transferredNodes;
            $this->getDriveChangesService()->recordSpaceEvent((int)$sourceDriveSpace->id, DriveChangesService::EVENT_TRANSFER_PREPARED, $driveChangeEventPayload);
        }
        return $this->buildResultOfTransfer($driveTransfer);
    }

    /**
     * H4 step 2: purges the moved source nodes at once (no trash) and sweeps the source's unreferenced blobs. A
     * FINALIZED transfer answers as it is (repeatable); any other state but PREPARED answers 409 `TRANSFER_NOT_PREPARED`.
     *
     * @throws DriveServiceConflictException
     * @throws InternalErrorException
     */
    public function finalizeTransfer(DriveTransfer $driveTransfer): DriveSpaceTransferResult
    {
        if ($driveTransfer->state === DriveTransfer::STATE_FINALIZED) {
            return $this->buildResultOfTransfer($driveTransfer);
        }
        if ($driveTransfer->state !== DriveTransfer::STATE_PREPARED) {
            throw DriveServiceConflictException::withReason(DriveReasonCodes::TRANSFER_NOT_PREPARED, sprintf('Transfer %d is %s, not PREPARED.', (int)$driveTransfer->id, (string)$driveTransfer->state));
        }
        $storedResult = json_decode((string)$driveTransfer->resultJson, true) ?: [];
        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $purgeNodeIds = array_map('intval', [...($storedResult['purgeRootNodeIds'] ?? []), ...($storedResult['purgeFileNodeIds'] ?? [])]);
            $this->getDriveTransactionsService()->runInCurrentOrNewTransaction($this->finalizeTransferInTransaction(...), $driveTransfer, $purgeNodeIds, $driveMaintenanceService);
            $driveMaintenanceService->sweepBlobs(false, (int)$driveTransfer->sourceDriveSpaceId);
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return $this->buildResultOfTransfer($driveTransfer);
    }

    /**
     * {@see finalizeTransfer()} inside its transaction: the locked source nodes purged, the record FINALIZED
     *
     * @param int[] $purgeNodeIds
     */
    protected function finalizeTransferInTransaction(DriveTransfer $driveTransfer, array $purgeNodeIds, DriveMaintenanceService $driveMaintenanceService): void
    {
        foreach ($purgeNodeIds as $driveNodeId) {
            $driveNode = $this->getDriveNodesService()->find((int)$driveNodeId, false);
            if ($driveNode instanceof DriveNode && (int)($driveNode->lockedByDriveTransferId ?? 0) === (int)$driveTransfer->id
                && $driveMaintenanceService->findPurgeBlockReason($driveNode, (int)$driveTransfer->id) === null
            ) {
                $driveMaintenanceService->purgeNode($driveNode, new DriveNodeCounts());
            }
        }
        $driveTransfer->state = DriveTransfer::STATE_FINALIZED;
        $driveTransfer->finalizedAt = new DateTime();
        $this->getDriveTransfersService()->storeTransfer($driveTransfer);
    }

    /** The answer of H2/H3/H4 from the stored transfer */
    public function buildResultOfTransfer(DriveTransfer $driveTransfer): DriveSpaceTransferResult
    {
        $driveSpaceTransferResult = new DriveSpaceTransferResult();
        $driveSpaceTransferResult->driveTransferId = (int)$driveTransfer->id;
        $driveSpaceTransferResult->state = (string)$driveTransfer->state;
        $driveSpaceTransferResult->isQueued = $driveTransfer->state === DriveTransfer::STATE_QUEUED;
        $driveSpaceTransferResult->failureReason = $driveTransfer->failureReason;
        $storedResult = json_decode((string)$driveTransfer->resultJson, true) ?: [];
        $driveSpaceTransferResult->processedCount = (int)($storedResult['processedCount'] ?? 0);
        $driveSpaceTransferResult->fileCount = (int)($storedResult['fileCount'] ?? 0);
        $driveSpaceTransferResult->folderCount = (int)($storedResult['folderCount'] ?? 0);
        foreach ($storedResult['transferredNodes'] ?? [] as [$sourceDriveNodeId, $targetDriveNodeId]) {
            $driveSpaceTransferResult->addTransferredNode((int)$sourceDriveNodeId, (int)$targetDriveNodeId);
        }
        foreach ($storedResult['skipped'] ?? [] as $storedSkip) {
            // a transfer prepared before the codes stored two fields
            DriveNodeBulkSkipWithCode::addTo($driveSpaceTransferResult->skipped, (int)$storedSkip[0], (string)($storedSkip[2] ?? DriveNodeBulkSkipWithCode::REASON_INVALID), (string)$storedSkip[1]);
        }
        return $driveSpaceTransferResult;
    }

    /**
     * Writes the target (see the class) and answers the result and what step 2 purges: whole roots that moved
     * completely, single files of roots that moved only in part (their folders stay with what did not move).
     *
     * The two id lists land in the result's `lockedRootNodeIds` / `lockedFileNodeIds`.
     *
     * @throws InternalErrorException
     */
    protected function writeTarget(DriveSpace $sourceDriveSpace, DriveNodes $driveNodes, DriveSpace $targetDriveSpace, DriveNode $targetFolderNode): DriveSpaceTransferResult
    {
        $driveTypePolicy = $this->getDriveTypePoliciesService()->buildTypePolicyForSpace($targetDriveSpace, $this->getDriveSpacesService()->getCurrentAudience());
        $driveSpaceTransferResult = new DriveSpaceTransferResult();
        $fullyMovedRootNodeIds = [];
        $partlyMovedFileNodeIds = [];
        foreach ($driveNodes->getElements() as $driveNode) {
            DriveOperationsService::extendLeaseOfCurrentOperation();
            $subtreeMovedNodes = new DriveNodes();
            $isFullyMoved = $this->transferNode($driveNode, $targetDriveSpace, $targetFolderNode, $driveTypePolicy, $driveSpaceTransferResult, $subtreeMovedNodes);
            if ($isFullyMoved) {
                $fullyMovedRootNodeIds[] = (int)$driveNode->id;
                $driveSpaceTransferResult->processedCount++;
                continue;
            }
            foreach ($subtreeMovedNodes->getElements() as $subtreeMovedNode) {
                if ($subtreeMovedNode->isFile()) {
                    $partlyMovedFileNodeIds[] = (int)$subtreeMovedNode->id;
                }
            }
        }
        $driveSpaceTransferResult->lockedRootNodeIds = $fullyMovedRootNodeIds;
        $driveSpaceTransferResult->lockedFileNodeIds = $partlyMovedFileNodeIds;
        return $driveSpaceTransferResult;
    }

    /**
     * Locks the source nodes step 2 purges: each root with its whole subtree, each single file.
     *
     * @param int[] $rootNodeIds
     * @param int[] $fileNodeIds
     */
    protected function lockSourceNodes(int $driveTransferId, array $rootNodeIds, array $fileNodeIds): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveNodeModel::getTableName();
        if ($rootNodeIds !== []) {
            $connection->executeStatement(
                'WITH RECURSIVE subtree AS (SELECT "id" FROM "' . $tableName . '" WHERE "id" IN (' . implode(',', array_map('intval', $rootNodeIds)) . ')
                 UNION ALL SELECT n."id" FROM "' . $tableName . '" n JOIN subtree s ON n."parentNodeId" = s."id")
                 UPDATE "' . $tableName . '" SET "lockedByDriveTransferId" = ? WHERE "id" IN (SELECT "id" FROM subtree)',
                [$driveTransferId]
            );
        }
        if ($fileNodeIds !== []) {
            $connection->executeStatement(
                'UPDATE "' . $tableName . '" SET "lockedByDriveTransferId" = ? WHERE "id" IN (' . implode(',', array_map('intval', $fileNodeIds)) . ')',
                [$driveTransferId]
            );
        }
    }

    /**
     * Moves one node (a folder with its live content); true when everything of it moved.
     */
    protected function transferNode(
        DriveNode $driveNode,
        DriveSpace $targetDriveSpace,
        DriveNode $targetFolderNode,
        DriveTypePolicy $driveTypePolicy,
        DriveSpaceTransferResult $driveSpaceTransferResult,
        DriveNodes $movedSourceNodes
    ): bool {
        $targetName = $this->getDriveNodesService()->findFreeName($targetFolderNode, (string)$driveNode->name);
        if ($driveNode->isFolder()) {
            try {
                $targetSubfolderNode = $this->getDriveNodesService()->createFolder($targetDriveSpace, $targetFolderNode, $targetName, isNameCarriedOver: true);
            } catch (Throwable $throwable) {
                DriveNodeBulkSkipWithCode::addTo($driveSpaceTransferResult->skipped, (int)$driveNode->id, DriveNodeBulkSkipWithCode::REASON_INVALID, 'the folder could not be created in the target: ' . $throwable->getMessage());
                return false;
            }
            $driveSpaceTransferResult->folderCount++;
            $driveSpaceTransferResult->addTransferredNode((int)$driveNode->id, (int)$targetSubfolderNode->id);
            $movedSourceNodes->add($driveNode);
            $isFullyMoved = true;
            $childCursor = null;
            do {
                $childNodes = $this->getDriveNodesService()->findChildren($driveNode, $childCursor, DriveNodesService::MAX_LIST_LIMIT);
                $lastChildNode = null;
                foreach ($childNodes->getElements() as $childNode) {
                    $lastChildNode = $childNode;
                    DriveOperationsService::extendLeaseOfCurrentOperation();
                    $isFullyMoved = $this->transferNode($childNode, $targetDriveSpace, $targetSubfolderNode, $driveTypePolicy, $driveSpaceTransferResult, $movedSourceNodes) && $isFullyMoved;
                }
                $childCursor = $lastChildNode !== null && $childNodes->count() >= DriveNodesService::MAX_LIST_LIMIT ? DriveNodesService::buildListCursor($lastChildNode) : null;
            } while ($childCursor !== null);
            return $isFullyMoved;
        }
        if ($driveSpaceTransferResult->fileCount >= static::MAX_TRANSFERRED_FILES) {
            DriveNodeBulkSkipWithCode::addTo($driveSpaceTransferResult->skipped, (int)$driveNode->id, DriveNodeBulkSkipWithCode::REASON_TOO_MANY, sprintf('more than %d files in one transfer', static::MAX_TRANSFERRED_FILES));
            return false;
        }
        $fileRefusal = $this->findFileRefusal($driveNode, $driveTypePolicy);
        if ($fileRefusal !== null) {
            DriveNodeBulkSkipWithCode::addTo($driveSpaceTransferResult->skipped, (int)$driveNode->id, $fileRefusal->reasonCode, $fileRefusal->reason);
            return false;
        }
        try {
            $sourceVersion = $this->getDriveVersionsService()->find((int)$driveNode->currentVersionId, false);
            $sourceBlob = $sourceVersion instanceof DriveFileVersion ? $this->getDriveBlobsService()->find((int)$sourceVersion->driveBlobId, false) : null;
            if (!$sourceVersion instanceof DriveFileVersion || !$sourceBlob instanceof DriveBlob) {
                DriveNodeBulkSkipWithCode::addTo($driveSpaceTransferResult->skipped, (int)$driveNode->id, DriveNodeBulkSkipWithCode::REASON_CONTENT_MISSING, 'its content is missing');
                return false;
            }
            $copiedBlob = $this->getDriveBlobsService()->copyBlobIntoSpace($sourceBlob, $targetDriveSpace);
            $driveFileWrite = new DriveFileWrite();
            $driveFileWrite->driveBlobId = (int)$copiedBlob->id;
            $driveFileWrite->comment = sprintf(DriveVersionsService::TRANSFERRED_VERSION_COMMENT, (int)$driveNode->driveSpaceId);
            $driveFileWrite->origin = DriveNode::ORIGIN_COPY;
            $driveFileWrite->isContentUntrusted = (bool)$driveNode->isContentUntrusted;
            $driveFileWrite->ignoresExpectedVersion = true;
            /** @var DriveChangesService $driveChangesService */
            $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
            $driveFileWrite->authorPrincipalKey = $driveChangesService->findActingPrincipalKeyOfCurrentCaller();
            $driveFileWrite->onBehalfOfPrincipalKey = $driveChangesService->findOnBehalfOfPrincipalKeyOfCurrentCaller();
            $driveFileWrite->copiedFromNodeId = (int)$driveNode->id;
            $driveFileWrite->copiedFromVersionId = (int)$sourceVersion->id;
            $driveFileWriteResult = $this->getDriveVersionsService()->writeFile($targetDriveSpace, $targetFolderNode, $targetName, $driveFileWrite, isNameCarriedOver: true);
            if ($driveFileWriteResult->isConflict || $driveFileWriteResult->driveNode === null) {
                DriveNodeBulkSkipWithCode::addTo($driveSpaceTransferResult->skipped, (int)$driveNode->id, DriveNodeBulkSkipWithCode::REASON_INVALID, (string)($driveFileWriteResult->conflictReason ?? 'not written in the target'));
                return false;
            }
            if ($driveFileWriteResult->driveFileVersion !== null) {
                $this->getDriveVersionsService()->ingestVersion($driveFileWriteResult->driveFileVersion, $this->getDriveNodesService()->isContentScannedAt($targetFolderNode));
            }
        } catch (Throwable $throwable) {
            DriveNodeBulkSkipWithCode::addTo($driveSpaceTransferResult->skipped, (int)$driveNode->id, static::findTransferFailureCode($throwable), 'not moved: ' . mb_substr($throwable->getMessage(), 0, 300));
            return false;
        }
        $driveSpaceTransferResult->fileCount++;
        $driveSpaceTransferResult->addTransferredNode((int)$driveNode->id, (int)$driveFileWriteResult->driveNode->id);
        $movedSourceNodes->add($driveNode);
        return true;
    }

    /**
     * Why a file does not move into the target, with its code: its name or size refused by the target's type rules, or
     * no released version (BLOCKED when its newest version's blob is blocked, else NOT_RELEASED)
     * (null when the target takes it)
     */
    protected function findFileRefusal(DriveNode $driveNode, DriveTypePolicy $driveTypePolicy): ?DriveNodeSkipReason
    {
        $fileNameRefusalReason = $driveTypePolicy->findFileNameRefusalReason((string)$driveNode->name);
        if ($fileNameRefusalReason !== null) {
            return DriveNodeSkipReason::create(DriveNodeBulkSkipWithCode::REASON_TYPE_POLICY, $fileNameRefusalReason);
        }
        $sizeRefusalReason = $driveTypePolicy->findSizeRefusalReason((int)$driveNode->sizeBytes);
        if ($sizeRefusalReason !== null) {
            return DriveNodeSkipReason::create(DriveNodeBulkSkipWithCode::REASON_TOO_LARGE, $sizeRefusalReason);
        }
        if ($driveNode->currentVersionId === null) {
            $latestVersion = $driveNode->latestVersionId !== null ? $this->getDriveVersionsService()->find((int)$driveNode->latestVersionId, false) : null;
            $latestBlob = $latestVersion instanceof DriveFileVersion ? $this->getDriveBlobsService()->find((int)$latestVersion->driveBlobId, false) : null;
            return $latestBlob instanceof DriveBlob && $latestBlob->state === DriveBlob::STATE_BLOCKED
                ? DriveNodeSkipReason::create(DriveNodeBulkSkipWithCode::REASON_BLOCKED, 'it has no released version: the scan or the type rules blocked it')
                : DriveNodeSkipReason::create(DriveNodeBulkSkipWithCode::REASON_NOT_RELEASED, 'it has no released version yet (it waits for its scan, or its scan runs again)');
        }
        return null;
    }

    /** The code of a file that failed to move: the target's quota or size limit, a missing object, else INVALID */
    public static function findTransferFailureCode(Throwable $throwable): string
    {
        if ($throwable instanceof DriveServiceNotFoundException) {
            return DriveNodeBulkSkipWithCode::REASON_CONTENT_MISSING;
        }
        return $throwable instanceof BadRequestException ? DriveNodeBulkSkipWithCode::REASON_QUOTA_EXCEEDED : DriveNodeBulkSkipWithCode::REASON_INVALID;
    }

    /** The nodes and every live node below them */
    protected function collectSubtree(DriveNode $driveNode, DriveNodes $subtreeNodes): void
    {
        $subtreeNodes->add($driveNode);
        if (!$driveNode->isFolder() || $subtreeNodes->count() > static::MAX_TRANSFERRED_FILES * 2) {
            return;
        }
        $childCursor = null;
        do {
            $childNodes = $this->getDriveNodesService()->findChildren($driveNode, $childCursor, DriveNodesService::MAX_LIST_LIMIT);
            $lastChildNode = null;
            foreach ($childNodes->getElements() as $childNode) {
                $lastChildNode = $childNode;
                $this->collectSubtree($childNode, $subtreeNodes);
            }
            $childCursor = $lastChildNode !== null && $childNodes->count() >= DriveNodesService::MAX_LIST_LIMIT ? DriveNodesService::buildListCursor($lastChildNode) : null;
        } while ($childCursor !== null);
    }

    /**
     * The source space of the nodes (one for all), with the write right on it and on the target.
     *
     * @throws BadRequestException
     * @throws ForbiddenException
     * @throws NotFoundException
     */
    protected function requireTransferSpaces(DriveNodes $driveNodes, DriveSpace $targetDriveSpace): DriveSpace
    {
        $sourceDriveSpaceIds = [];
        foreach ($driveNodes->getElements() as $driveNode) {
            if ($driveNode->isRoot() || $driveNode->isTrashed()) {
                throw new BadRequestException(sprintf('Node %d cannot move (the root, or in the trash).', (int)$driveNode->id));
            }
            $sourceDriveSpaceIds[(int)$driveNode->driveSpaceId] = true;
        }
        if (count($sourceDriveSpaceIds) !== 1) {
            throw new BadRequestException('A transfer moves nodes of exactly one space.');
        }
        $sourceDriveSpaceId = (int)array_key_first($sourceDriveSpaceIds);
        if ($sourceDriveSpaceId === (int)$targetDriveSpace->id) {
            throw new BadRequestException('The target is the same space: move inside it instead.');
        }
        $sourceDriveSpace = $this->getDriveSpacesService()->requireSpaceWithRight($sourceDriveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$targetDriveSpace->id, DBDriveSpace::RIGHT_WRITE);
        return $sourceDriveSpace;
    }

    /**
     * @throws NotFoundException
     */
    protected function requireTargetFolder(DriveSpace $targetDriveSpace, ?DriveNode $targetFolderNode): DriveNode
    {
        $targetFolderNode ??= $this->getDriveNodesService()->findRootNode($targetDriveSpace);
        if ($targetFolderNode === null || !$targetFolderNode->isFolder() || $targetFolderNode->isTrashed() || (int)$targetFolderNode->driveSpaceId !== (int)$targetDriveSpace->id) {
            throw new NotFoundException('Target folder not found in the target space.');
        }
        return $targetFolderNode;
    }

    protected function getDriveTransactionsService(): DriveTransactionsService
    {
        /** @var DriveTransactionsService $driveTransactionsService */
        $driveTransactionsService = DDDService::instance()->getService(DriveTransactionsService::class);
        return $driveTransactionsService;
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

    protected function getDriveTypePoliciesService(): DriveTypePoliciesService
    {
        /** @var DriveTypePoliciesService $driveTypePoliciesService */
        $driveTypePoliciesService = DDDService::instance()->getService(DriveTypePoliciesService::class);
        return $driveTypePoliciesService;
    }

    protected function getDriveTransfersService(): DriveTransfersService
    {
        /** @var DriveTransfersService $driveTransfersService */
        $driveTransfersService = DDDService::instance()->getService(DriveTransfersService::class);
        return $driveTransfersService;
    }

    protected function getDriveChangesService(): DriveChangesService
    {
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
        return $driveChangesService;
    }
}
