<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNode as ServerDriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeBulkSkipWithCode;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeCopyItem;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeCopyNameTemplates;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeCopyResult;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeCopySkip;
use DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileWriteFields;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\TypePolicies\DriveTypePolicy;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceBadRequestException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceConflictException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceNotFoundException;
use Throwable;

/**
 * G6: copies files and folders of a space into a folder of the same or another space (docs/api.md G6).
 *
 * - Rights: read on the source space, write on the target space.
 * - A folder is copied with its live subtree (empty folders too); a link is not copied.
 * - Only a file whose current content is RELEASED is copied; any other is left out with its reason (one item per node
 *   asked for, `skippedInside` for what lies inside a copied folder). One node never stops the others; there is no
 *   common transaction: what was copied stays.
 * - A name taken in the target folder gets the host's copy name (`%name% (copy)`, then `%name% (copy 2)` …).
 * - Content: in the same space the copy points at the source's released blob (no store copy, no scan, no extra bytes:
 *   the space's dedup by SHA-256 of {@see DriveBlobsService::copyBlobIntoSpace()}). Into another space the object is
 *   copied inside the store, the target's quota reserved and the copy scanned under the target's rules (a blob belongs
 *   to one space: its quota, `erase` and purge are per space), unless the target holds a released blob of the same
 *   SHA-256 already.
 */
class DriveNodeCopiesService extends Service
{
    public const string DEFAULT_COPY_NAME_TEMPLATE = '%name% (copy)';
    public const string DEFAULT_COPY_NAME_TEMPLATE_NUMBERED = '%name% (copy %number%)';

    /** @var int The longest copy name template */
    public const int MAX_COPY_NAME_TEMPLATE_LENGTH = 120;

    /** @var int Pages of children read per folder while the copy is planned */
    public const int CHILDREN_PAGE_SIZE = 1000;

    /**
     * @param int[] $driveNodeIds
     * @throws BadRequestException no nodes, too many, a subtree above {@see DriveNodeCopyResult::MAX_COPY_TREE_NODES},
     *   a template without `%name%`
     * @throws NotFoundException the source or target space, or the target folder, not readable / writable
     */
    public function copyNodes(
        DriveSpace $sourceSpace,
        array $driveNodeIds,
        DriveSpace $targetSpace,
        ?int $targetFolderNodeId,
        ?string $copyNameTemplate = null,
        ?string $copyNameTemplateNumbered = null
    ): DriveNodeCopyResult {
        $driveSpacesService = $this->getDriveSpacesService();
        $driveNodesService = $this->getDriveNodesService();
        $sourceSpace = $driveSpacesService->requireSpaceWithRight((int)$sourceSpace->id, DBDriveSpace::RIGHT_READ);
        $targetSpace = $driveSpacesService->requireSpaceWithRight((int)$targetSpace->id, DBDriveSpace::RIGHT_WRITE);
        $driveNodeIds = static::normalizeCopyNodeIds($driveNodeIds);
        $driveNodeCopyNameTemplates = static::requireCopyNameTemplates($copyNameTemplate, $copyNameTemplateNumbered);
        $targetFolderNode = $targetFolderNodeId !== null
            ? $driveNodesService->findNodeOfSpace($targetSpace, $targetFolderNodeId)
            : $driveNodesService->findRootNode($targetSpace);
        if ($targetFolderNode === null || !$targetFolderNode->isFolder() || $targetFolderNode->isTrashed()) {
            throw new NotFoundException('Target folder not found.');
        }
        $targetAncestorIds = (int)$sourceSpace->id === (int)$targetSpace->id ? $this->findAncestorIds($targetSpace, $targetFolderNode) : [];
        $driveNodeCopyResult = new DriveNodeCopyResult();
        // plan first: every node asked for and its subtree, so a copy above the limit writes nothing
        $plannedNodes = [];
        $treeNodeCount = 0;
        foreach ($driveNodeIds as $driveNodeId) {
            $driveNode = $driveNodesService->findNodeOfSpace($sourceSpace, $driveNodeId);
            $refusal = match (true) {
                $driveNode === null => [DriveNodeCopyResult::REASON_NOT_FOUND, 'not found in this space'],
                $driveNode->isTrashed() => [DriveNodeCopyResult::REASON_TRASHED, 'in the trash'],
                $driveNode->isRoot() => [DriveNodeCopyResult::REASON_INVALID, 'the root of a space is not copied (copy its content)'],
                !$driveNode->isFolder() && !$driveNode->isFile() => [DriveNodeCopyResult::REASON_INVALID, 'a link is not copied'],
                $driveNode->isFolder() && in_array((int)$driveNode->id, $targetAncestorIds, true) => [DriveNodeCopyResult::REASON_INTO_ITSELF, 'a folder is not copied into itself or into one of its own folders'],
                default => null,
            };
            if ($refusal !== null) {
                static::addSkippedItem($driveNodeCopyResult, $driveNodeId, $refusal[0], $refusal[1]);
                continue;
            }
            $subtree = $driveNode->isFolder() ? $this->findSubtree($driveNode) : new DriveNodes();
            $treeNodeCount += 1 + $subtree->count();
            if ($treeNodeCount > DriveNodeCopyResult::MAX_COPY_TREE_NODES) {
                throw new BadRequestException(sprintf('At most %d files and folders per copy, subtrees included: copy fewer or smaller folders.', DriveNodeCopyResult::MAX_COPY_TREE_NODES));
            }
            $plannedNodes[] = [$driveNode, $subtree];
        }
        $typePolicy = $this->getDriveTypePoliciesService()->buildTypePolicyForSpace($targetSpace, $driveSpacesService->getCurrentAudience());
        foreach ($plannedNodes as [$driveNode, $subtree]) {
            $copyName = $this->findFreeCopyName($targetFolderNode, (string)$driveNode->name, $driveNode->isFile(), $driveNodeCopyNameTemplates->copyNameTemplate, $driveNodeCopyNameTemplates->copyNameTemplateNumbered);
            $driveNodeCopyItem = $driveNode->isFolder()
                ? $this->copyFolder($driveNode, $subtree, $targetSpace, $targetFolderNode, $copyName, $typePolicy, $driveNodeCopyResult)
                : $this->copyFile($driveNode, $targetSpace, $targetFolderNode, $copyName, $typePolicy, $driveNodeCopyResult);
            $driveNodeCopyResult->items->add($driveNodeCopyItem);
            if ($driveNodeCopyItem->isCopied) {
                $driveNodeCopyResult->processedCount++;
            } else {
                DriveNodeBulkSkipWithCode::addTo($driveNodeCopyResult->skipped, (int)$driveNode->id, (string)$driveNodeCopyItem->reasonCode, (string)$driveNodeCopyItem->reason);
            }
        }
        return $driveNodeCopyResult;
    }

    /**
     * A folder: a new folder in the target, then its subtree in order (parents before children); a node below a
     * folder that could not be made is left out with it. `$subtree`: the live nodes below, parents before children.
     */
    protected function copyFolder(DriveNode $folderNode, DriveNodes $subtree, DriveSpace $targetSpace, DriveNode $targetFolderNode, string $copyName, DriveTypePolicy $typePolicy, DriveNodeCopyResult $driveNodeCopyResult): DriveNodeCopyItem
    {
        $driveNodesService = $this->getDriveNodesService();
        try {
            $copiedFolder = $driveNodesService->createFolder($targetSpace, $targetFolderNode, $copyName);
        } catch (BadRequestException|DriveServiceConflictException $refusal) {
            return static::buildSkippedItem((int)$folderNode->id, static::findReasonCodeOfWriteRefusal($refusal), $refusal->getMessage());
        }
        $driveNodeCopyResult->folderCount++;
        /** @var array<int, DriveNode> $copiedFolderBySourceId */
        $copiedFolderBySourceId = [(int)$folderNode->id => $copiedFolder];
        foreach ($subtree->getElements() as $childNode) {
            $copiedParent = $copiedFolderBySourceId[(int)$childNode->parentNodeId] ?? null;
            if ($copiedParent === null) {
                // its folder was not copied: listed there already
                continue;
            }
            if ($childNode->isFolder()) {
                try {
                    $copiedFolderBySourceId[(int)$childNode->id] = $driveNodesService->createFolder($targetSpace, $copiedParent, (string)$childNode->name);
                    $driveNodeCopyResult->folderCount++;
                } catch (BadRequestException|DriveServiceConflictException $refusal) {
                    $this->addSkippedInside($driveNodeCopyResult, $childNode, static::findReasonCodeOfWriteRefusal($refusal), $refusal->getMessage());
                }
                continue;
            }
            if (!$childNode->isFile()) {
                $this->addSkippedInside($driveNodeCopyResult, $childNode, DriveNodeCopyResult::REASON_INVALID, 'a link is not copied');
                continue;
            }
            $childItem = $this->copyFile($childNode, $targetSpace, $copiedParent, (string)$childNode->name, $typePolicy, $driveNodeCopyResult);
            if (!$childItem->isCopied) {
                $this->addSkippedInside($driveNodeCopyResult, $childNode, (string)$childItem->reasonCode, (string)$childItem->reason);
            }
        }
        $driveNodeCopyItem = new DriveNodeCopyItem();
        $driveNodeCopyItem->sourceDriveNodeId = (int)$folderNode->id;
        $driveNodeCopyItem->isCopied = true;
        $driveNodeCopyItem->driveNodeId = (int)$copiedFolder->id;
        $driveNodeCopyItem->name = (string)$copiedFolder->name;
        $driveNodeCopyItem->nodeType = DriveNode::NODE_TYPE_FOLDER;
        return $driveNodeCopyItem;
    }

    /** A file: its current released content written as a new file in the target folder */
    protected function copyFile(DriveNode $fileNode, DriveSpace $targetSpace, DriveNode $targetFolderNode, string $copyName, DriveTypePolicy $typePolicy, DriveNodeCopyResult $driveNodeCopyResult): DriveNodeCopyItem
    {
        // the released version people read; a file never released (its first upload pending, blocked or infected) has
        // none, and its newest version tells why it is not copied
        $sourceVersionId = $fileNode->currentVersionId ?? $fileNode->latestVersionId;
        $sourceVersion = $sourceVersionId !== null ? $this->getDriveVersionsService()->find((int)$sourceVersionId, false) : null;
        $sourceBlob = $sourceVersion instanceof DriveFileVersion ? $this->getDriveBlobsService()->find((int)$sourceVersion->driveBlobId, false) : null;
        if (!$sourceVersion instanceof DriveFileVersion || !$sourceBlob instanceof DriveBlob || $sourceBlob->state !== DriveBlob::STATE_RELEASED) {
            return match ($sourceBlob?->state) {
                DriveBlob::STATE_BLOCKED => static::buildSkippedItem((int)$fileNode->id, DriveNodeCopyResult::REASON_BLOCKED, $sourceBlob->findScanStatus() === DriveBlob::SCAN_STATUS_BLOCKED ? 'refused by the type rules' : 'blocked by the malware scan'),
                DriveBlob::STATE_FAILED, DriveBlob::STATE_PURGING => static::buildSkippedItem((int)$fileNode->id, DriveNodeCopyResult::REASON_CONTENT_MISSING, 'its content is not available'),
                default => static::buildSkippedItem((int)$fileNode->id, DriveNodeCopyResult::REASON_NOT_RELEASED, 'not released yet (upload or scan running)'),
            };
        }
        $sizeBytes = (int)$sourceBlob->sizeBytes;
        if ($sizeBytes > $targetSpace->getEffectiveMaxFileSizeBytes()) {
            return static::buildSkippedItem((int)$fileNode->id, DriveNodeCopyResult::REASON_TOO_LARGE, sprintf('larger than the largest file the target takes (%d bytes)', $targetSpace->getEffectiveMaxFileSizeBytes()));
        }
        // the copy is a new name: checked before the store copy and the quota (a copy of a stored name that breaks the
        // character rule is left out; the source keeps its name)
        $unsafeNameCharactersReason = ServerDriveNode::findUnsafeNameCharactersReason($copyName);
        if ($unsafeNameCharactersReason !== null) {
            return static::buildSkippedItem((int)$fileNode->id, DriveNodeCopyResult::REASON_NAME_UNSAFE_CHARACTERS, $unsafeNameCharactersReason);
        }
        $policyRefusal = $typePolicy->findFileNameRefusalReason($copyName)
            ?? $typePolicy->findSizeRefusalReason($sizeBytes)
            ?? $typePolicy->findAnnouncedContentTypeRefusalReason($sourceBlob->contentType);
        if ($policyRefusal !== null) {
            return static::buildSkippedItem((int)$fileNode->id, DriveNodeCopyResult::REASON_TYPE_POLICY, $policyRefusal);
        }
        try {
            // the same space: its released blob of this SHA-256 (the source's own), else a copy inside the store
            $copiedBlob = $this->getDriveBlobsService()->copyBlobIntoSpace($sourceBlob, $targetSpace);
        } catch (DriveServiceNotFoundException $missingException) {
            return static::buildSkippedItem((int)$fileNode->id, DriveNodeCopyResult::REASON_CONTENT_MISSING, $missingException->getMessage());
        } catch (BadRequestException $quotaException) {
            // the size was checked above: what copyBlobIntoSpace() still refuses is the quota
            return static::buildSkippedItem((int)$fileNode->id, DriveNodeCopyResult::REASON_QUOTA_EXCEEDED, $quotaException->getMessage());
        }
        $driveFileWriteFields = new DriveFileWriteFields();
        // a copy is a copy, whoever copies (the upload path would write UPLOAD)
        $driveFileWriteFields->origin = DriveNode::ORIGIN_COPY;
        $driveFileWriteFields->copiedFromNodeId = (int)$fileNode->id;
        $driveFileWriteFields->copiedFromVersionId = (int)$sourceVersion->id;
        // a copy keeps the third-party mark of its source: it is scanned wherever it lands, also in `work/`
        if ((bool)($sourceVersion->isContentUntrusted ?? false)) {
            $driveFileWriteFields->isContentUntrusted = true;
        }
        try {
            $driveFileWriteResult = $this->getDriveVersionsService()->writeUploadedFile($copiedBlob, $targetFolderNode, $copyName, null, null, false, null, $driveFileWriteFields, null, true);
        } catch (BadRequestException|DriveServiceConflictException $refusal) {
            return static::buildSkippedItem((int)$fileNode->id, static::findReasonCodeOfWriteRefusal($refusal), $refusal->getMessage());
        }
        $copiedNode = $driveFileWriteResult->driveNode;
        if ($driveFileWriteResult->isConflict || $copiedNode === null) {
            return static::buildSkippedItem((int)$fileNode->id, DriveNodeCopyResult::REASON_INVALID, (string)($driveFileWriteResult->conflictReason ?? 'the target changed while the copy was written'));
        }
        $driveNodeCopyResult->fileCount++;
        $copiedVersion = $driveFileWriteResult->driveFileVersion;
        $copiedVersionBlob = $copiedVersion instanceof DriveFileVersion ? $this->getDriveBlobsService()->find((int)$copiedVersion->driveBlobId, false) : null;
        $driveNodeCopyItem = new DriveNodeCopyItem();
        $driveNodeCopyItem->sourceDriveNodeId = (int)$fileNode->id;
        $driveNodeCopyItem->isCopied = true;
        $driveNodeCopyItem->driveNodeId = (int)$copiedNode->id;
        $driveNodeCopyItem->name = (string)$copiedNode->name;
        $driveNodeCopyItem->nodeType = DriveNode::NODE_TYPE_FILE;
        $driveNodeCopyItem->isPending = !$copiedVersionBlob instanceof DriveBlob || $copiedVersionBlob->state !== DriveBlob::STATE_RELEASED;
        return $driveNodeCopyItem;
    }

    /**
     * The name a copy takes in the folder: its own while free, else the copy name (`%name%` = the name without its
     * extension, the extension kept for a file), then the numbered one from 2 on.
     */
    public function findFreeCopyName(DriveNode $folderNode, string $name, bool $isFile, string $copyNameTemplate, string $copyNameTemplateNumbered): string
    {
        $driveNodesService = $this->getDriveNodesService();
        if ($driveNodesService->findChildByName($folderNode, $name) === null) {
            return $name;
        }
        $extensionPosition = $isFile ? strrpos($name, '.') : false;
        $baseName = $extensionPosition !== false && $extensionPosition > 0 ? substr($name, 0, $extensionPosition) : $name;
        $extension = $extensionPosition !== false && $extensionPosition > 0 ? substr($name, $extensionPosition) : '';
        $candidateName = static::fillCopyNameTemplate($copyNameTemplate, $baseName, null) . $extension;
        for ($number = 2; $driveNodesService->findChildByName($folderNode, $candidateName) !== null; $number++) {
            if ($number >= 1000) {
                return static::fillCopyNameTemplate($copyNameTemplateNumbered, $baseName, bin2hex(random_bytes(3))) . $extension;
            }
            $candidateName = static::fillCopyNameTemplate($copyNameTemplateNumbered, $baseName, (string)$number) . $extension;
        }
        return $candidateName;
    }

    public static function fillCopyNameTemplate(string $copyNameTemplate, string $baseName, ?string $number): string
    {
        $copyName = str_replace('%name%', $baseName, $copyNameTemplate);
        return $number !== null ? str_replace('%number%', $number, $copyName) : $copyName;
    }

    /**
     * The templates as given or the defaults: each holds `%name%` (the numbered one `%number%` too), no `/`, at most
     * {@see MAX_COPY_NAME_TEMPLATE_LENGTH} characters.
     *
     * @throws BadRequestException
     */
    public static function requireCopyNameTemplates(?string $copyNameTemplate, ?string $copyNameTemplateNumbered): DriveNodeCopyNameTemplates
    {
        $copyNameTemplate = $copyNameTemplate !== null && trim($copyNameTemplate) !== '' ? trim($copyNameTemplate) : static::DEFAULT_COPY_NAME_TEMPLATE;
        $copyNameTemplateNumbered = $copyNameTemplateNumbered !== null && trim($copyNameTemplateNumbered) !== '' ? trim($copyNameTemplateNumbered) : static::DEFAULT_COPY_NAME_TEMPLATE_NUMBERED;
        foreach ([$copyNameTemplate, $copyNameTemplateNumbered] as $template) {
            if (!str_contains($template, '%name%') || str_contains($template, '/') || mb_strlen($template) > static::MAX_COPY_NAME_TEMPLATE_LENGTH) {
                throw new BadRequestException(sprintf('A copy name template holds %%name%%, no "/" and at most %d characters.', static::MAX_COPY_NAME_TEMPLATE_LENGTH));
            }
        }
        if (!str_contains($copyNameTemplateNumbered, '%number%')) {
            throw new BadRequestException('The numbered copy name template holds %number%.');
        }
        return DriveNodeCopyNameTemplates::create($copyNameTemplate, $copyNameTemplateNumbered);
    }

    /**
     * @param int[] $driveNodeIds
     * @return int[] distinct, positive, at most {@see DriveNodeCopyResult::MAX_COPY_NODES}
     * @throws BadRequestException
     */
    public static function normalizeCopyNodeIds(array $driveNodeIds): array
    {
        $normalizedNodeIds = array_values(array_unique(array_filter(array_map('intval', $driveNodeIds), static fn(int $driveNodeId): bool => $driveNodeId > 0)));
        if ($normalizedNodeIds === []) {
            throw new BadRequestException('No nodes given.');
        }
        if (count($normalizedNodeIds) > DriveNodeCopyResult::MAX_COPY_NODES) {
            throw new BadRequestException(sprintf('At most %d nodes per copy (%d given).', DriveNodeCopyResult::MAX_COPY_NODES, count($normalizedNodeIds)));
        }
        return $normalizedNodeIds;
    }

    /**
     * The live nodes below a folder, parents before their children (each names its parent by `parentNodeId`); at most
     * one more than {@see DriveNodeCopyResult::MAX_COPY_TREE_NODES} (the caller refuses then).
     */
    protected function findSubtree(DriveNode $folderNode): DriveNodes
    {
        $subtree = new DriveNodes();
        $folderQueue = [$folderNode];
        while ($folderQueue !== []) {
            $currentFolder = array_shift($folderQueue);
            $cursor = null;
            do {
                $children = $this->getDriveNodesService()->findChildren($currentFolder, $cursor, static::CHILDREN_PAGE_SIZE);
                $lastChild = null;
                foreach ($children->getElements() as $childNode) {
                    $subtree->add($childNode);
                    if ($childNode->isFolder()) {
                        $folderQueue[] = $childNode;
                    }
                    $lastChild = $childNode;
                    if ($subtree->count() > DriveNodeCopyResult::MAX_COPY_TREE_NODES) {
                        return $subtree;
                    }
                }
                $cursor = $lastChild !== null && count($children->getElements()) >= static::CHILDREN_PAGE_SIZE
                    ? DriveNodesService::buildListCursor($lastChild)
                    : null;
            } while ($cursor !== null);
        }
        return $subtree;
    }

    /** @return int[] the folder and every folder above it */
    protected function findAncestorIds(DriveSpace $driveSpace, DriveNode $folderNode): array
    {
        $ancestorIds = [];
        $currentNode = $folderNode;
        while ($currentNode !== null && count($ancestorIds) < 1000) {
            $ancestorIds[] = (int)$currentNode->id;
            $currentNode = $currentNode->parentNodeId !== null ? $this->getDriveNodesService()->findNodeOfSpace($driveSpace, (int)$currentNode->parentNodeId) : null;
        }
        return $ancestorIds;
    }

    protected function addSkippedInside(DriveNodeCopyResult $driveNodeCopyResult, DriveNode $driveNode, string $reasonCode, string $reason): void
    {
        $driveNodeCopySkip = new DriveNodeCopySkip();
        $driveNodeCopySkip->driveNodeId = (int)$driveNode->id;
        $driveNodeCopySkip->path = $this->getDriveNodesService()->buildPath($driveNode);
        $driveNodeCopySkip->reasonCode = $reasonCode;
        $driveNodeCopySkip->reason = $reason;
        $driveNodeCopyResult->skippedInside->add($driveNodeCopySkip);
    }

    protected static function addSkippedItem(DriveNodeCopyResult $driveNodeCopyResult, int $driveNodeId, string $reasonCode, string $reason): void
    {
        $driveNodeCopyItem = static::buildSkippedItem($driveNodeId, $reasonCode, $reason);
        $driveNodeCopyResult->items->add($driveNodeCopyItem);
        DriveNodeBulkSkipWithCode::addTo($driveNodeCopyResult->skipped, $driveNodeId, $reasonCode, $reason);
    }

    /** The copy's `reasonCode` of a refused folder or file write: NAME_UNSAFE_CHARACTERS passes through, the rest is INVALID */
    protected static function findReasonCodeOfWriteRefusal(Throwable $refusal): string
    {
        return $refusal instanceof DriveServiceBadRequestException && $refusal->reasonCode === DriveReasonCodes::NAME_UNSAFE_CHARACTERS
            ? DriveNodeCopyResult::REASON_NAME_UNSAFE_CHARACTERS
            : DriveNodeCopyResult::REASON_INVALID;
    }

    protected static function buildSkippedItem(int $driveNodeId, string $reasonCode, string $reason): DriveNodeCopyItem
    {
        $driveNodeCopyItem = new DriveNodeCopyItem();
        $driveNodeCopyItem->sourceDriveNodeId = $driveNodeId;
        $driveNodeCopyItem->reasonCode = $reasonCode;
        $driveNodeCopyItem->reason = $reason;
        return $driveNodeCopyItem;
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
}
