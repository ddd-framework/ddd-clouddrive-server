<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Server\Blobs\DriveProviderMalwareScanClaim;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceConflictException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceNotFoundException;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileWriteFields;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNode as ServerDriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\TypePolicies\DriveTypePolicy;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionCommentParameters;
use DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileVersionListItem;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionListItems;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersions;
use DDD\Domain\CloudDrive\Entities\Versions\DriveTrashedVersion;
use DDD\Domain\CloudDrive\Entities\Versions\DriveTrashedVersions;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionListItem as ClientDriveFileVersionListItem;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceBadRequestException;
use DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileWrite;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWriteResult;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestVersionMessage;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNode;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersion;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersions;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Throwable;

/**
 * Writing files: a new file or a new version of one, guarded by a compare and swap on the node's write head
 * (`latestVersionId`), never a silent overwrite. Releasing a version after its blob's ingest moves the read head
 * (`currentVersionId`). Equal content to the newest version writes no version.
 *
 * @method DriveFileVersion|null find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DBDriveFileVersion getEntityRepoClassInstance()
 * @method DBDriveFileVersions getEntitySetRepoClassInstance()
 */
class DriveVersionsService extends EntitiesService
{
    public const DEFAULT_ENTITY_CLASS = DriveFileVersion::class;

    /** @var string The comment of a restored version (`%d` = the restored version's number) */
    public const string RESTORED_VERSION_COMMENT = 'Restored from v%d';

    /** @var string The stored form of a restore note, read back into a note code */
    public const string RESTORED_VERSION_COMMENT_PATTERN = '/^Restored from v(\d+)$/';

    /** @var string The stored form of a move between spaces (`%d` = the source space id; never shown, read back into a note code) */
    public const string TRANSFERRED_VERSION_COMMENT = 'moved from space %d';

    /** @var string The stored form of a move between spaces, read back */
    public const string TRANSFERRED_VERSION_COMMENT_PATTERN = '/^moved from space (\d+)$/';

    /** @var string The stored form of an agent copy (`%s` = the workspace path), read back */
    public const string COPIED_VERSION_COMMENT_PATTERN = '/^copied from (.+)$/s';

    /**
     * Writes a file at `$name` in a folder: a new node when none is live there (and none is expected), else a new
     * version on top of `expectedLatestVersionId`. A moved write head or a taken name is a conflict, not an error.
     *
     * The character rule of new names ({@see DriveNodesService::requireNameWithoutUnsafeCharacters()}) applies when
     * the write makes a new node, not to a new version of a live file of that name, nor with `$isNameCarriedOver`
     * (the name is a stored node's: a transfer between spaces).
     *
     * @throws BadRequestException
     * @throws DriveServiceBadRequestException NAME_UNSAFE_CHARACTERS
     * @throws InternalErrorException
     */
    public function writeFile(DriveSpace $driveSpace, DriveNode $folderNode, string $name, DriveFileWrite $driveFileWrite, bool $isNameCarriedOver = false): DriveFileWriteResult
    {
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveSpace->id, DBDriveSpace::RIGHT_WRITE);
        // the folder is looked up only for a name that breaks the rule: a stored name of a live file takes new versions
        if (!$isNameCarriedOver && ServerDriveNode::findUnsafeNameCharactersReason($name) !== null && $this->getDriveNodesService()->findChildByName($folderNode, $name) === null) {
            DriveNodesService::requireNameWithoutUnsafeCharacters($name);
        }
        $invalidNameReason = DriveNode::findInvalidNameReason($name);
        if ($invalidNameReason !== null) {
            throw new BadRequestException(sprintf('"%s": %s.', $name, $invalidNameReason));
        }
        $fileNameRefusalReason = $this->getDriveTypePoliciesService()
            ->buildTypePolicyForSpace($driveSpace, $this->getDriveSpacesService()->getCurrentAudience())
            ->findFileNameRefusalReason($name);
        if ($fileNameRefusalReason !== null) {
            throw new BadRequestException(sprintf('"%s" is not taken: %s.', $name, $fileNameRefusalReason));
        }
        $driveBlob = $this->getDriveBlobsService()->find($driveFileWrite->driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob || $driveBlob->driveSpaceId !== $driveSpace->id) {
            throw new BadRequestException(sprintf('Blob %d is no blob of this space.', $driveFileWrite->driveBlobId));
        }
        // the blob held FOR SHARE until the write commits: the purge cannot take it, and one it took meanwhile is refused
        $lockedBlobState = $this->getDriveBlobsService()->lockBlobForUse((int)$driveBlob->id);
        if ($lockedBlobState === null || $lockedBlobState === DriveBlob::STATE_PURGING) {
            throw DriveServiceConflictException::withReason(DriveReasonCodes::BLOB_PURGED, sprintf('Blob %d is being purged: upload the content again.', (int)$driveBlob->id));
        }
        $existingNode = $this->getDriveNodesService()->findChildByName($folderNode, $name);
        if ($existingNode === null) {
            // a new name is claimed under the folder's lock, taken before the folder's check (a FOR SHARE lock first and
            // the child count's update later is the upgrade two writes deadlock on), then looked up again: a write at
            // the same moment may have taken it meanwhile. A new version of an existing file needs no folder lock.
            $this->getDriveNodesService()->lockFolderForNameClaim($folderNode);
            DriveNodesService::requireWritableFolder($folderNode);
            $existingNode = $this->getDriveNodesService()->findChildByName($folderNode, $name);
        } else {
            DriveNodesService::requireWritableFolder($folderNode);
        }
        if ($existingNode !== null && !$existingNode->isFile()) {
            return $this->buildConflict($existingNode, null, sprintf('"%s" is a folder', $name));
        }
        if ($existingNode === null) {
            if (!$driveFileWrite->ignoresExpectedVersion && $driveFileWrite->expectedLatestVersionId !== null) {
                return $this->buildConflict(null, null, sprintf('"%s" was trashed or moved meanwhile', $name));
            }
            return $this->writeNewFile($driveSpace, $folderNode, $name, $driveBlob, $driveFileWrite);
        }
        return $this->writeVersionOfNode($existingNode, $driveBlob, $driveFileWrite);
    }

    /**
     * A new version of an existing file node (compare and swap on its write head).
     *
     * @throws InternalErrorException
     */
    public function writeVersionOfNode(DriveNode $driveNode, DriveBlob $driveBlob, DriveFileWrite $driveFileWrite): DriveFileWriteResult
    {
        DriveNodesService::requireNodeNotLockedByTransfer($driveNode);
        $baseVersionId = $driveFileWrite->ignoresExpectedVersion ? $driveNode->latestVersionId : $driveFileWrite->expectedLatestVersionId;
        // the newest version before this write (the write head may move in memory with the swap below)
        $previousVersionId = $driveNode->latestVersionId;
        if (!$driveFileWrite->ignoresExpectedVersion && $baseVersionId !== $driveNode->latestVersionId) {
            return $this->buildConflict($driveNode, $driveNode->latestVersionId, 'the file has a newer version');
        }
        if ($driveBlob->sha256 !== null && $driveBlob->sha256 === $driveNode->sha256 && (int)$driveBlob->id !== 0) {
            $driveFileWriteResult = new DriveFileWriteResult();
            $driveFileWriteResult->driveNode = $driveNode;
            $driveFileWriteResult->isUnchanged = true;
            return $driveFileWriteResult;
        }
        $driveFileVersion = $this->buildVersion($driveNode, $driveBlob, $driveFileWrite, (int)$driveNode->versionNumber + 1);
        try {
            $driveFileVersion = $this->storeVersion($driveFileVersion);
        } catch (UniqueConstraintViolationException) {
            return $this->buildConflict($driveNode, null, 'another version was written at the same moment');
        }
        if (!$this->swapWriteHead($driveNode, $baseVersionId, $driveFileVersion, $driveBlob)) {
            $this->deleteVersionRow($driveFileVersion);
            $freshNode = $this->getDriveNodesService()->find((int)$driveNode->id, false);
            return $this->buildConflict($driveNode, $freshNode instanceof DriveNode ? $freshNode->latestVersionId : null, 'the file has a newer version');
        }
        $this->getDriveChangesService()->recordChange($driveNode, DriveChangeEvent::EVENT_VERSIONED, (int)$driveFileVersion->id, $this->getDriveNodesService()->buildPath($driveNode), workingCopyKey: $driveFileWrite->workingCopyKey, onBehalfOfPrincipalKey: $driveFileWrite->onBehalfOfPrincipalKey);
        $driveFileWriteResult = new DriveFileWriteResult();
        $driveFileWriteResult->driveNode = $driveNode;
        $driveFileWriteResult->driveFileVersion = $driveFileVersion;
        $driveFileWriteResult->previousVersionId = $previousVersionId !== null ? (int)$previousVersionId : null;
        return $driveFileWriteResult;
    }

    /**
     * The version's blob was released by the ingest: the node's read head moves to it when it is the newest released
     * one and not in the trash (a rescan may release a trashed version later). A blocked blob leaves the read head where
     * it was.
     */
    public function releaseVersion(DriveFileVersion $driveFileVersion, DriveBlob $releasedBlob, ?string $workingCopyKey = null): void
    {
        if ($releasedBlob->state !== DriveBlob::STATE_RELEASED) {
            return;
        }
        if ((int)$driveFileVersion->driveBlobId !== (int)$releasedBlob->id) {
            $driveFileVersion->driveBlobId = (int)$releasedBlob->id;
            $driveFileVersion->updatePartialIgnoringRights('driveBlobId');
        }
        $driveFileVersion->sha256 = $releasedBlob->sha256;
        // the type the ingest read from the bytes replaces what the writer claimed when the version was written
        $driveFileVersion->contentType = $releasedBlob->contentType;
        $driveFileVersion->updatePartialIgnoringRights('sha256', 'contentType');
        DBDriveNode::createQueryBuilder()
            ->update(DBDriveNode::BASE_ORM_MODEL, 'node')
            ->set('node.currentVersionId', ':versionId')
            ->set('node.contentType', ':contentType')
            ->setParameter('contentType', $releasedBlob->contentType)
            ->set('node.sha256', 'CASE WHEN node.latestVersionId = :versionId THEN :sha256 ELSE node.sha256 END')
            // the picture facts the ingest measured follow the newest version, like its SHA-256
            ->set('node.imageWidth', 'CASE WHEN node.latestVersionId = :versionId THEN :imageWidth ELSE node.imageWidth END')
            ->set('node.imageHeight', 'CASE WHEN node.latestVersionId = :versionId THEN :imageHeight ELSE node.imageHeight END')
            ->set('node.aiImageKind', 'CASE WHEN node.latestVersionId = :versionId THEN :aiImageKind ELSE node.aiImageKind END')
            ->setParameter('imageWidth', $releasedBlob->imageWidth ?? null, ParameterType::INTEGER)
            ->setParameter('imageHeight', $releasedBlob->imageHeight ?? null, ParameterType::INTEGER)
            ->setParameter('aiImageKind', $releasedBlob->aiImageKind ?? null, ParameterType::STRING)
            ->where('node.id = :nodeId')
            ->andWhere('(node.currentVersionId IS NULL OR node.currentVersionId < :versionId)')
            // a version in the trash never becomes the one the file shows (checked in the same statement: no race)
            ->andWhere('EXISTS (SELECT liveVersion.id FROM ' . DBDriveFileVersion::BASE_ORM_MODEL . ' liveVersion WHERE liveVersion.id = :versionId AND liveVersion.trashedAt IS NULL)')
            ->setParameter('versionId', (int)$driveFileVersion->id)
            ->setParameter('sha256', (string)$releasedBlob->sha256)
            ->setParameter('nodeId', (int)$driveFileVersion->driveNodeId)
            ->getQuery()->execute();
        $driveNode = $this->getDriveNodesService()->find((int)$driveFileVersion->driveNodeId, false);
        if ($driveNode instanceof DriveNode) {
            // the release is the version's: its author and the account it was written for, also in a worker that knows
            // nothing of the person (the ingest runs as a system job)
            $this->getDriveChangesService()->recordChange($driveNode, DriveChangeEvent::EVENT_RELEASED, (int)$driveFileVersion->id, $this->getDriveNodesService()->buildPath($driveNode), workingCopyKey: $workingCopyKey, onBehalfOfPrincipalKey: $driveFileVersion->onBehalfOfPrincipalKey, actorPrincipalKey: $driveFileVersion->authorPrincipalKey);
        }
    }

    /**
     * Gives the versions on a blob the blob's content type where their own type is unknown (missing or
     * `application/octet-stream`), and the files that show them ({@see DriveNodesService::applyContentTypeOfBlob()}):
     * after the type of an older blob was read from its bytes.
     */
    public function applyContentTypeOfBlob(DriveBlob $driveBlob): void
    {
        if ($driveBlob->id === null || DriveBlobsService::isContentTypeUnknown($driveBlob->contentType)) {
            return;
        }
        $repoClass = $this->getEntitySetRepoClassInstance();
        $alias = $repoClass::getBaseModelAlias();
        $repoClass::createQueryBuilder()
            ->update(DBDriveFileVersion::BASE_ORM_MODEL, $alias)
            ->set("{$alias}.contentType", ':contentType')->setParameter('contentType', (string)$driveBlob->contentType)
            ->andWhere("{$alias}.driveBlobId = :driveBlobId")->setParameter('driveBlobId', (int)$driveBlob->id)
            ->andWhere("({$alias}.contentType IS NULL OR {$alias}.contentType = '' OR {$alias}.contentType = :opaqueContentType)")
            ->setParameter('opaqueContentType', UntrustedContentHeaders::OPAQUE_CONTENT_TYPE)
            ->getQuery()->execute();
        $this->getDriveNodesService()->applyContentTypeOfBlob($driveBlob);
    }

    /**
     * The ingest of a new version: in a worker when `CloudDrive.Server.settings.asyncIngest` is on (or `$async` says so) —
     * {@see DriveIngestVersionMessage} on the transport `drive_ingest` — else right here. Every write path (upload,
     * working copy commit, copy) goes through it; a lost worker run is redone by the maintenance. `$isBulk` marks an
     * ingest nobody waits for (maintenance, many files of a download job): it goes to `drive_ingest_bulk` when `bulkIngestTransport` is on.
     * A dispatch stamps the blob's `ingestDispatchedAt` first (the maintenance sends no second message while it waits);
     * a failed dispatch clears it again.
     *
     * @throws InternalErrorException
     */
    public function ingestVersion(DriveFileVersion $driveFileVersion, bool $isScanned = true, ?string $workingCopyKey = null, ?bool $async = null, bool $isBulk = false): void
    {
        if (DriveTenantContextService::instance()->isMultiTenantMode()
            && !$this->getDriveBlobsService()->getDriveMalwareScannersService()->isIngestConsumerProcess()) {
            // multi-tenant: an ingest (its scan) runs only in an ingest consumer, whatever the caller asked (a seed
            // write, `scanWaitSeconds`, an import); the consumer itself ingests in place
            $async = true;
        }
        if ($async ?? (bool)DriveServerSettings::get('settings.asyncIngest')) {
            $driveBlobId = (int)$driveFileVersion->driveBlobId;
            $ingestDispatchedAt = $this->getDriveBlobsService()->markIngestDispatched($driveBlobId);
            try {
                $driveIngestVersionMessage = new DriveIngestVersionMessage((int)$driveFileVersion->id, $isScanned, $workingCopyKey, $isBulk);
                $driveIngestVersionMessage->ingestDispatchedAt = $ingestDispatchedAt;
                $driveIngestVersionMessage->dispatch();
            } catch (Throwable $throwable) {
                $this->getDriveBlobsService()->markIngestDispatched($driveBlobId, false);
                throw $throwable;
            }
            return;
        }
        $this->ingestAndReleaseVersion($driveFileVersion, $isScanned, $workingCopyKey);
    }

    /**
     * True for a version whose content must go through the malware scan in every folder: content a third party wrote
     * (`isContentUntrusted`, set by the writer's field, e.g. the client's browser file sink, or by a shared space). A
     * folder whose `scan` is off (`work/`), a client's stale settings and a folder removed from `systemFolders` whose
     * files stay system never release such content unscanned.
     */
    public static function isScanRequiredForVersion(DriveFileVersion $driveFileVersion): bool
    {
        return (bool)($driveFileVersion->isContentUntrusted ?? false);
    }

    /**
     * Runs the ingest of a new version's blob and releases the version (synchronously; a host may move it to a
     * worker). Whether the content is scanned is decided HERE, when the ingest runs, not when the file was written
     * (`$isScanned` is the write's view: false only for a write into a system folder without `scan`, `work/`). The scan
     * runs when the write asked for it, when the version holds content of a third party
     * ({@see DriveFileVersion::$isContentUntrusted}: a web download of the agent's browser, a file of a shared space;
     * {@see isScanRequiredForVersion()}), or when any node that shows the blob lies where scanning is required now
     * ({@see DriveNodesService::findNodeIdsShowingBlobWhereContentIsScanned()}): a file moved out of `work/` while its
     * ingest waited in the queue, or a blob of 0.4.0 shared between `work/` and an ordinary folder. A release without
     * the scan that a move overtook while it ran is put back into the scan right after it
     * ({@see requeueBlobReleasedUnscannedIfShownWhereScanned()}).
     *
     * @throws InternalErrorException
     */
    public function ingestAndReleaseVersion(DriveFileVersion $driveFileVersion, bool $isScanned = true, ?string $workingCopyKey = null): DriveBlob
    {
        $isScanned = $isScanned
            || static::isScanRequiredForVersion($driveFileVersion)
            || $this->getDriveNodesService()->isBlobShownWhereContentIsScanned((int)$driveFileVersion->driveBlobId);
        $driveBlob = $this->getDriveBlobsService()->find((int)$driveFileVersion->driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob) {
            throw new InternalErrorException(sprintf('Version %d has no blob.', (int)$driveFileVersion->id));
        }
        $driveNode = $this->getDriveNodesService()->find((int)$driveFileVersion->driveNodeId, false);
        $driveSpace = $driveNode instanceof DriveNode ? $this->getDriveSpacesService()->find((int)$driveNode->driveSpaceId, false) : null;
        // the staff's policy of the kind: an audience's own narrower rules were checked when the file was written
        $driveTypePolicy = $driveSpace instanceof DriveSpace
            ? $this->getDriveTypePoliciesService()->buildTypePolicyForSpace($driveSpace, DriveSpace::AUDIENCE_INTERNAL)
            : null;
        $effectiveBlob = $this->getDriveBlobsService()->ingestBlob($driveBlob, $isScanned, $driveTypePolicy, $driveNode instanceof DriveNode ? (string)$driveNode->name : null);
        // lease fencing: an ingest that outlived its queue lease (taken over) releases nothing
        DriveQueueConsumerService::assertLeaseOfCurrentJobIsLive('releasing the version');
        $this->releaseVersion($driveFileVersion, $effectiveBlob, $workingCopyKey);
        // a released picture gets its previews (a job of drive_render; nothing without the derivatives table)
        $this->getDriveBlobDerivativesService()->requestDerivativesOfBlob($effectiveBlob);
        if (!$isScanned) {
            $this->requeueBlobReleasedUnscannedIfShownWhereScanned($effectiveBlob);
        }
        if ($effectiveBlob->state === DriveBlob::STATE_BLOCKED) {
            $driveNode = $this->getDriveNodesService()->find((int)$driveFileVersion->driveNodeId, false);
            if ($driveNode instanceof DriveNode) {
                $this->getDriveChangesService()->recordChange($driveNode, DriveChangeEvent::EVENT_BLOCKED, (int)$driveFileVersion->id, $this->getDriveNodesService()->buildPath($driveNode), workingCopyKey: $workingCopyKey, onBehalfOfPrincipalKey: $driveFileVersion->onBehalfOfPrincipalKey, actorPrincipalKey: $driveFileVersion->authorPrincipalKey);
            }
        }
        return $effectiveBlob;
    }

    /**
     * After a release without the scan: a move out of the system folder that ran while the ingest ran found the blob
     * still PENDING and could not put it back into the scan. Checked again now, under the lock of the blob's row that
     * such a move holds until its commit ({@see DriveNodesService::requeueReleasedUnscannedBlobIfShownWhereContentIsScanned()}):
     * when a node shows the blob where scanning is required, the blob goes back to PENDING and its ingest with the scan
     * is sent. Nothing to do for a blob with a scan record or one that is not RELEASED.
     */
    protected function requeueBlobReleasedUnscannedIfShownWhereScanned(DriveBlob $releasedBlob): void
    {
        if ($releasedBlob->state !== DriveBlob::STATE_RELEASED || $releasedBlob->scanLimitBytes !== null
            || DriveProviderMalwareScansService::findScanVerdictOriginOfBlob($releasedBlob) === DriveProviderMalwareScansService::SCAN_VERDICT_ORIGIN_PROVIDER
        ) {
            return;
        }
        $this->getDriveNodesService()->requeueReleasedUnscannedBlobIfShownWhereContentIsScanned((int)$releasedBlob->id);
    }

    /**
     * A person's upload arrived: completes it, writes the file (a new version on top of `$expectedLatestVersionId`, or
     * on top of whatever is there with `$replaceExisting`) and runs the ingest. A conflict leaves the blob for the sweep.
     *
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function writeUploadedFile(DriveBlob $driveBlob, DriveNode $folderNode, string $name, ?string $comment, ?int $expectedLatestVersionId, bool $replaceExisting, ?bool $asyncIngest = null, ?DriveFileWriteFields $driveFileWriteFields = null, ?DateTime $expiresAt = null, bool $isCopyOriginSetByService = false): DriveFileWriteResult
    {
        $driveSpace = $this->getDriveSpacesService()->requireSpaceWithRight((int)$folderNode->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        if (!$folderNode->isFolder() || $driveBlob->driveSpaceId !== $folderNode->driveSpaceId) {
            throw new BadRequestException('The upload belongs to another space, or the target is no folder.');
        }
        $driveBlob = $this->getDriveBlobsService()->completeUpload($driveBlob);
        if ($this->getDriveTypePoliciesService()->buildTypePolicyForSpace($driveSpace, $this->getDriveSpacesService()->getCurrentAudience())->isRestricted()) {
            $name = DriveTypePolicy::sanitizeFileName($name);
        }
        $driveFileWrite = new DriveFileWrite();
        $driveFileWrite->driveBlobId = (int)$driveBlob->id;
        $driveFileWrite->comment = $comment;
        $driveFileWrite->origin = DriveNode::ORIGIN_UPLOAD;
        $driveFileWrite->isContentUntrusted = $driveSpace->isShared();
        $driveFileWrite->expectedLatestVersionId = $expectedLatestVersionId;
        $driveFileWrite->ignoresExpectedVersion = $replaceExisting;
        $driveFileWrite->authorPrincipalKey = $this->getDriveChangesService()->findActingPrincipalKeyOfCurrentCaller();
        $driveFileWrite->onBehalfOfPrincipalKey = $this->getDriveChangesService()->findOnBehalfOfPrincipalKeyOfCurrentCaller();
        // `copiedFrom*` of a caller counts only in SYSTEM; F7 sets it itself from the source
        $driveFileWriteFields?->applyTo($driveFileWrite, $isCopyOriginSetByService || DriveCallContextService::instance()->getClaims()->isSystem());
        $driveFileWriteResult = $this->writeFile($driveSpace, $folderNode, $name, $driveFileWrite);
        if ($driveFileWriteResult->driveFileVersion !== null) {
            if ($expiresAt !== null) {
                // a file of a system folder that the maintenance deletes after its expiry (`systemFolders.*.expiryDays`)
                $driveFileWriteResult->driveNode->expiresAt = $expiresAt;
                $driveFileWriteResult->driveNode->updatePartialIgnoringRights('expiresAt');
            }
            if ($driveFileWrite->providerMalwareScanMaxBytes !== null && $driveFileWrite->importProvider !== null) {
                // F5 of a copy from a connected drive whose provider checks files itself: the claim waits on the blob,
                // the ingest decides it from what it measures (DriveProviderMalwareScansService)
                $this->getDriveBlobsService()->getDriveProviderMalwareScansService()->recordClaim(
                    $driveBlob,
                    DriveProviderMalwareScanClaim::create($driveFileWrite->importProvider, $driveFileWrite->providerMalwareScanMaxBytes)
                );
            }
            $this->ingestVersion($driveFileWriteResult->driveFileVersion, $this->getDriveNodesService()->isContentScannedAt($folderNode), $driveFileWrite->workingCopyKey, $asyncIngest, $driveFileWrite->isBulk);
            $freshNode = $this->getDriveNodesService()->find((int)$driveFileWriteResult->driveNode->id, false);
            $driveFileWriteResult->driveNode = $freshNode instanceof DriveNode ? $freshNode : $driveFileWriteResult->driveNode;
        }
        return $driveFileWriteResult;
    }

    /**
     * Queues the scan of a blob: one ingest message (with the scan) per version on it, to `drive_ingest`; the consumer
     * scans and releases or blocks. Answers the blob's state now (SCAN_FAILED stays SCAN_FAILED until the consumer
     * scanned it; never a PENDING the blob does not have), {@see DriveVersionRescanResponseDto::$isQueued} says it is
     * queued.
     *
     * @throws InternalErrorException
     */
    public function queueRescanOfBlob(DriveBlob $driveBlob): string
    {
        $driveFileVersions = $this->findVersionsOfBlob($driveBlob);
        if ($driveFileVersions->count() === 0) {
            throw new InternalErrorException(sprintf('Blob %d has no version to scan.', (int)$driveBlob->id));
        }
        foreach ($driveFileVersions->getElements() as $driveFileVersion) {
            $this->ingestVersion($driveFileVersion, true, null, true);
        }
        return (string)$driveBlob->state;
    }

    /**
     * Scans a blob whose scan failed again and releases (or blocks) every version on it. Answers the blob's state;
     * multi-tenant the scan is queued ({@see queueRescanOfBlob()}).
     *
     * @throws InternalErrorException
     */
    public function rescanBlob(DriveBlob $driveBlob): string
    {
        if (DriveTenantContextService::instance()->isMultiTenantMode()) {
            // multi-tenant: a scan runs only in an ingest consumer, never in the request; the rescan is queued
            return $this->queueRescanOfBlob($driveBlob);
        }
        $effectiveBlob = $this->getDriveBlobsService()->ingestBlob($driveBlob);
        foreach ($this->findVersionsOfBlob($driveBlob, $effectiveBlob)->getElements() as $driveFileVersion) {
            $this->releaseVersion($driveFileVersion, $effectiveBlob);
        }
        return (string)$effectiveBlob->state;
    }

    /** The versions on a blob (and on `$otherDriveBlob`, e.g. the blob a dedup pointed them at), without rights. */
    public function findVersionsOfBlob(DriveBlob $driveBlob, ?DriveBlob $otherDriveBlob = null): DriveFileVersions
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveBlobId IN (:driveBlobIds)")
            ->setParameter('driveBlobIds', array_values(array_unique([(int)$driveBlob->id, (int)($otherDriveBlob?->id ?? $driveBlob->id)])))
            ->orderBy("{$alias}.id", 'ASC');
        $driveFileVersions = $repoClass->find($queryBuilder, false);
        return $driveFileVersions instanceof DriveFileVersions ? $driveFileVersions : new DriveFileVersions();
    }

    /**
     * Writes a file from content the server holds (a seed, an import): the bytes go to the store from PHP, then the
     * file is written at the path (folders created) and ingested. Small content only (it is in memory).
     *
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function writeFileContent(DriveSpace $driveSpace, string $path, string $content, ?string $contentType = null, ?string $comment = null, string $origin = DriveNode::ORIGIN_UPLOAD): DriveFileWriteResult
    {
        $pathSegments = DriveNodesService::splitPath($path);
        $fileName = (string)array_pop($pathSegments);
        $folderNode = $this->getDriveNodesService()->findOrCreateFolderPath($driveSpace, implode('/', $pathSegments));
        $driveUploadRequest = new DriveUploadRequest();
        $driveUploadRequest->sizeBytes = strlen($content);
        $driveUploadRequest->contentType = $contentType;
        $driveUploadReservation = $this->getDriveBlobsService()->reserveUpload($driveSpace, $driveUploadRequest);
        $driveBlob = $this->getDriveBlobsService()->find($driveUploadReservation->driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob) {
            throw new InternalErrorException('The reserved blob is missing.');
        }
        if ($driveBlob->state === DriveBlob::STATE_UPLOADING) {
            if ($driveBlob->multipartUploadId !== null) {
                $this->getDriveBlobsService()->getObjectStorage()->abortMultipartUpload((string)$driveBlob->storageKey, $driveBlob->multipartUploadId);
                $driveBlob->multipartUploadId = null;
                $driveBlob->updatePartialIgnoringRights('multipartUploadId');
            }
            $this->getDriveBlobsService()->getObjectStorage()->putObjectIfAbsent((string)$driveBlob->storageKey, $content, $contentType);
        }
        $existingNode = $this->getDriveNodesService()->findChildByName($folderNode, $fileName);
        $driveFileWriteFields = new DriveFileWriteFields();
        $driveFileWriteFields->origin = $origin;
        // the content is wanted at once (a seed): its ingest runs here
        return $this->writeUploadedFile($driveBlob, $folderNode, $fileName, $comment, $existingNode?->latestVersionId, $existingNode !== null, false, $driveFileWriteFields);
    }

    /**
     * The versions of a file, newest first: its history, without the versions in the trash on their own (`$includeTrashed`
     * also those: the purge of the file takes every version)
     */
    public function findVersionsOfNode(DriveNode $driveNode, int $limit = 50, bool $includeTrashed = false): DriveFileVersions
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        if (!$includeTrashed) {
            $queryBuilder->andWhere("{$alias}.trashedAt IS NULL");
        }
        $queryBuilder->andWhere("{$alias}.driveNodeId = :driveNodeId")
            ->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->setParameter('driveNodeId', (int)$driveNode->id)
            ->setParameter('driveSpaceId', (int)$driveNode->driveSpaceId)
            ->orderBy("{$alias}.versionNumber", 'DESC')
            ->setMaxResults(max(1, min(500, $limit)));
        $driveFileVersions = $repoClass->find($queryBuilder, false);
        return $driveFileVersions instanceof DriveFileVersions ? $driveFileVersions : new DriveFileVersions();
    }

    /**
     * Versions by id (a list's batch lookup), under the caller's rights; missing ids are left out.
     *
     * @param int[] $driveFileVersionIds
     */
    public function findVersionsByIds(array $driveFileVersionIds): DriveFileVersions
    {
        $driveFileVersionIds = array_values(array_unique(array_filter(array_map('intval', $driveFileVersionIds))));
        if ($driveFileVersionIds === []) {
            return new DriveFileVersions();
        }
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.id IN (:driveFileVersionIds)")->setParameter('driveFileVersionIds', $driveFileVersionIds);
        $driveFileVersions = $repoClass->find($queryBuilder, false);
        return $driveFileVersions instanceof DriveFileVersions ? $driveFileVersions : new DriveFileVersions();
    }

    /**
     * The bytes of one version of a file, for a caller that compares versions: read through the checks of a download
     * ({@see DriveContentGrantsService::resolveContentDelivery()}: the read right on the space, the trash rule, a
     * released blob — never one waiting for or refused by its scan), by the backend, never through a URL. A version
     * larger than `$maxBytes` is refused before a byte is read (`CONTENT_TOO_LARGE`); a released blob without its object
     * in the store is refused as `CONTENT_OBJECT_MISSING`, never as "too large" — the two need different moves.
     *
     * @param DriveNode $driveNode the file
     * @param DriveFileVersion $driveFileVersion a version of that file
     * @param int $maxBytes the most bytes read
     * @return string
     * @throws DriveServiceNotFoundException `CONTENT_TOO_LARGE` or `CONTENT_OBJECT_MISSING`
     * @throws NotFoundException the version is not readable for the caller (no content released)
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function readVersionContent(DriveNode $driveNode, DriveFileVersion $driveFileVersion, int $maxBytes): string
    {
        /** @var DriveContentGrantsService $driveContentGrantsService */
        $driveContentGrantsService = DDDService::instance()->getService(DriveContentGrantsService::class);
        $driveContentDelivery = $driveContentGrantsService->resolveContentDelivery($driveNode, DriveContentGrant::PURPOSE_DOWNLOAD, $driveFileVersion);
        if ($driveContentDelivery->sizeBytes !== null && $driveContentDelivery->sizeBytes > $maxBytes) {
            throw static::buildContentTooLargeException($driveContentDelivery->sizeBytes, $maxBytes);
        }
        $contentBytes = $this->getDriveBlobsService()->getObjectStorage()->getObjectContent($driveContentDelivery->storageKey);
        if ($contentBytes === null) {
            throw static::buildContentObjectMissingException();
        }
        if (strlen($contentBytes) > $maxBytes) {
            throw static::buildContentTooLargeException(strlen($contentBytes), $maxBytes);
        }
        return $contentBytes;
    }

    /** 404 `CONTENT_TOO_LARGE`: the version is larger than the read takes (D4) */
    public static function buildContentTooLargeException(int $sizeBytes, int $maxBytes): DriveServiceNotFoundException
    {
        return DriveServiceNotFoundException::withReason(
            DriveReasonCodes::CONTENT_TOO_LARGE,
            sprintf('The version has %d bytes, more than the %d bytes this read takes.', $sizeBytes, $maxBytes)
        );
    }

    /**
     * 404 `CONTENT_OBJECT_MISSING`: the file and its released version are listed, but the store holds no object for its
     * content (D4, F7, K15)
     */
    public static function buildContentObjectMissingException(): DriveServiceNotFoundException
    {
        return DriveServiceNotFoundException::withReason(
            DriveReasonCodes::CONTENT_OBJECT_MISSING,
            'The content of this file is missing from the drive\'s store: the file is listed, but its bytes cannot be read or copied now (e.g. while a data move still copies the content).'
        );
    }

    /**
     * The version a version replaced: the one of the same file with the next lower number; null for a file's first
     * version. Under the caller's rights.
     *
     * @param DriveFileVersion $driveFileVersion
     * @return DriveFileVersion|null
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function findPreviousVersion(DriveFileVersion $driveFileVersion): ?DriveFileVersion
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveNodeId = :driveNodeId")
            ->andWhere("{$alias}.trashedAt IS NULL")
            ->andWhere("{$alias}.versionNumber < :versionNumber")
            ->setParameter('driveNodeId', (int)$driveFileVersion->driveNodeId)
            ->setParameter('versionNumber', (int)$driveFileVersion->versionNumber)
            ->addOrderBy("{$alias}.versionNumber", 'DESC')
            ->setMaxResults(1);
        $previousVersion = $repoClass->find($queryBuilder, false);
        return $previousVersion instanceof DriveFileVersion ? $previousVersion : null;
    }

    /**
     * Makes an older version the newest again: a new version on top of the file's write head with the old version's
     * released content (no bytes are copied; the blob is shared, so the quota does not grow). Only released content
     * is restored — a version the scan blocked, or one still waiting for its scan, is refused.
     *
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function restoreVersion(DriveNode $driveNode, DriveFileVersion $driveFileVersion): DriveFileWriteResult
    {
        DriveNodesService::requireNodeNotLockedByTransfer($driveNode);
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveNode->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        if (!$driveNode->isFile() || $driveNode->isTrashed()) {
            throw new BadRequestException('Only a live file has versions to restore.');
        }
        if ((int)$driveFileVersion->driveNodeId !== (int)$driveNode->id) {
            throw new BadRequestException(sprintf('Version %d is no version of this file.', (int)$driveFileVersion->id));
        }
        if ($driveFileVersion->isTrashed()) {
            throw DriveServiceBadRequestException::withReason(DriveReasonCodes::VERSION_TRASHED, sprintf('Version %d is in the trash: restore it from the trash first.', (int)$driveFileVersion->versionNumber));
        }
        $driveBlob = $this->getDriveBlobsService()->find((int)$driveFileVersion->driveBlobId, false);
        $restoreRefusalReason = static::findRestoreRefusalReason($driveBlob);
        if ($restoreRefusalReason !== null) {
            throw new BadRequestException(sprintf('Version %d cannot be restored: %s.', (int)$driveFileVersion->versionNumber, $restoreRefusalReason));
        }
        $driveFileWrite = new DriveFileWrite();
        $driveFileWrite->driveBlobId = (int)$driveBlob->id;
        $driveFileWrite->comment = sprintf(static::RESTORED_VERSION_COMMENT, (int)$driveFileVersion->versionNumber);
        $driveFileWrite->origin = DriveNode::ORIGIN_UPLOAD;
        $driveFileWrite->isContentUntrusted = (bool)$driveFileVersion->isContentUntrusted;
        $driveFileWrite->copiedFromVersionId = (int)$driveFileVersion->id;
        $driveFileWrite->ignoresExpectedVersion = true;
        $driveFileWrite->authorPrincipalKey = $this->getDriveChangesService()->findActingPrincipalKeyOfCurrentCaller();
        $driveFileWrite->onBehalfOfPrincipalKey = $this->getDriveChangesService()->findOnBehalfOfPrincipalKeyOfCurrentCaller();
        $driveFileWriteResult = $this->writeVersionOfNode($driveNode, $driveBlob, $driveFileWrite);
        if ($driveFileWriteResult->driveFileVersion !== null) {
            // the content is released already: the read head moves at once
            $this->releaseVersion($driveFileWriteResult->driveFileVersion, $driveBlob);
            $freshNode = $this->getDriveNodesService()->find((int)$driveNode->id, false);
            $driveFileWriteResult->driveNode = $freshNode instanceof DriveNode ? $freshNode : $driveFileWriteResult->driveNode;
        }
        return $driveFileWriteResult;
    }

    /** Why a version's content cannot be restored; null when it can (released by the scan) */
    public static function findRestoreRefusalReason(?DriveBlob $driveBlob): ?string
    {
        if (!$driveBlob instanceof DriveBlob) {
            return 'its content is gone';
        }
        return match ($driveBlob->state) {
            DriveBlob::STATE_RELEASED => null,
            DriveBlob::STATE_BLOCKED => 'the malware scan blocked its content',
            DriveBlob::STATE_PURGING => 'its content is being deleted',
            default => 'its content is not released (it waits for its scan, or the scan could not run)',
        };
    }

    /**
     * Turns a note the drive itself wrote (restore, move between spaces, agent copy) into a code with parameters, so
     * a client renders it in its own language and no internal id reaches it. The stored text stays as written; it is
     * recognised only together with the version's own marker (restored-from version, origin COPY), so free text that
     * happens to read the same stays free text. A SHARED caller gets no source space and no source path.
     */
    public function applySystemNoteToVersionListItem(DriveFileVersionListItem $driveFileVersionListItem, DriveFileVersion $driveFileVersion): void
    {
        $comment = (string)($driveFileVersion->comment ?? '');
        if ($comment === '') {
            return;
        }
        $isInternalAudience = $this->getDriveSpacesService()->getCurrentAudience() === DriveSpace::AUDIENCE_INTERNAL;
        $commentParameters = new DriveFileVersionCommentParameters();
        $matches = [];
        if ($driveFileVersion->copiedFromVersionId !== null && preg_match(static::RESTORED_VERSION_COMMENT_PATTERN, $comment, $matches) === 1) {
            $driveFileVersionListItem->commentCode = DriveFileVersionListItem::COMMENT_CODE_RESTORED_FROM_VERSION;
            $commentParameters->versionNumber = (int)$matches[1];
        } elseif ($driveFileVersion->origin === DriveNode::ORIGIN_COPY && preg_match(static::TRANSFERRED_VERSION_COMMENT_PATTERN, $comment, $matches) === 1) {
            $driveFileVersionListItem->commentCode = DriveFileVersionListItem::COMMENT_CODE_TRANSFERRED_FROM_SPACE;
            if ($isInternalAudience) {
                $sourceDriveSpace = $this->getDriveSpacesService()->findSpaceWithRight((int)$matches[1], DBDriveSpace::RIGHT_READ);
                $commentParameters->sourceSpaceDisplayName = $sourceDriveSpace !== null ? $this->getDriveSpacesService()->buildSpaceDisplayName($sourceDriveSpace) : null;
            }
        } elseif ($driveFileVersion->origin === DriveNode::ORIGIN_COPY && preg_match(static::COPIED_VERSION_COMMENT_PATTERN, $comment, $matches) === 1) {
            $driveFileVersionListItem->commentCode = DriveFileVersionListItem::COMMENT_CODE_COPIED_FROM_PATH;
            $commentParameters->sourcePath = $isInternalAudience ? $matches[1] : null;
        } else {
            return;
        }
        $driveFileVersionListItem->comment = null;
        $driveFileVersionListItem->commentParameters = $commentParameters;
    }

    /**
     * The version history of a file for a file manager: scan status of each blob, author names, which version the
     * file shows and which is its newest, and whether each can be restored.
     */
    public function buildVersionListItems(DriveNode $driveNode, DriveFileVersions $driveFileVersions): DriveFileVersionListItems
    {
        $driveBlobIds = [];
        foreach ($driveFileVersions->getElements() as $driveFileVersion) {
            $driveBlobIds[] = (int)$driveFileVersion->driveBlobId;
        }
        $driveBlobsById = [];
        foreach ($this->getDriveBlobsService()->findBlobsByIds($driveBlobIds)->getElements() as $driveBlob) {
            $driveBlobsById[(int)$driveBlob->id] = $driveBlob;
        }
        $canWriteFile = $this->getDriveSpacesService()->findSpaceWithRight((int)$driveNode->driveSpaceId, DBDriveSpace::RIGHT_WRITE) !== null;
        $driveFileVersionListItems = new DriveFileVersionListItems();
        foreach ($driveFileVersions->getElements() as $driveFileVersion) {
            $driveBlob = $driveBlobsById[(int)$driveFileVersion->driveBlobId] ?? null;
            $driveFileVersionListItem = new DriveFileVersionListItem();
            $driveFileVersionListItem->id = (int)$driveFileVersion->id;
            $driveFileVersionListItem->driveNodeId = (int)$driveFileVersion->driveNodeId;
            $driveFileVersionListItem->versionNumber = (int)$driveFileVersion->versionNumber;
            $driveFileVersionListItem->sizeBytes = $driveFileVersion->sizeBytes;
            $driveFileVersionListItem->contentType = $driveBlob?->contentType ?? $driveFileVersion->contentType;
            $driveFileVersionListItem->comment = $driveFileVersion->comment;
            $this->applySystemNoteToVersionListItem($driveFileVersionListItem, $driveFileVersion);
            $driveFileVersionListItem->origin = $driveFileVersion->origin;
            // principal keys only: the client fills the names (docs/api.md 3.1)
            $driveFileVersionListItem->authorPrincipalKey = $driveFileVersion->authorPrincipalKey ?? null;
            $driveFileVersionListItem->onBehalfOfPrincipalKey = $driveFileVersion->onBehalfOfPrincipalKey ?? null;
            $driveFileVersionListItem->createdAt = $driveFileVersion->getCreatedTime();
            $driveFileVersionListItem->scanStatus = $driveBlob?->findScanStatus();
            $driveFileVersionListItem->scanDetail = $driveBlob?->stateReason;
            $driveFileVersionListItem->isCurrent = (int)$driveFileVersion->id === (int)$driveNode->currentVersionId;
            $driveFileVersionListItem->isLatest = (int)$driveFileVersion->id === (int)$driveNode->latestVersionId;
            $driveFileVersionListItem->isRestorable = !$driveFileVersionListItem->isLatest && static::findRestoreRefusalReason($driveBlob) === null;
            $driveFileVersionListItem->trashRefusalCode = static::findTrashRefusalCode($driveNode, $driveFileVersion, $canWriteFile);
            $driveFileVersionListItem->isTrashable = $driveFileVersionListItem->trashRefusalCode === null;
            $driveFileVersionListItems->add($driveFileVersionListItem);
        }
        return $driveFileVersionListItems;
    }

    /**
     * Why a version of a file cannot be put in the trash on its own; null when it can. Never the version the file shows
     * (`currentVersionId`), its newest (`latestVersionId`, maybe still in its scan) nor one newer than the shown one
     * (`VERSION_IS_PENDING`: still in its scan, it becomes the shown one when released): a file always keeps the
     * version it shows and the ones it may become; to be rid of those, restore an older version first or trash the
     * file. The caller needs the write right (the right that trashes the file); a transfer that holds the file blocks it.
     */
    public static function findTrashRefusalCode(DriveNode $driveNode, DriveFileVersion $driveFileVersion, bool $canWriteFile): ?string
    {
        $currentVersionId = (int)($driveNode->currentVersionId ?? 0);
        return match (true) {
            (int)$driveFileVersion->id === $currentVersionId => ClientDriveFileVersionListItem::TRASH_REFUSAL_IS_CURRENT,
            (int)$driveFileVersion->id === (int)($driveNode->latestVersionId ?? 0) => ClientDriveFileVersionListItem::TRASH_REFUSAL_IS_LATEST,
            (int)$driveFileVersion->id > $currentVersionId => ClientDriveFileVersionListItem::TRASH_REFUSAL_IS_PENDING,
            !$canWriteFile => ClientDriveFileVersionListItem::TRASH_REFUSAL_NO_RIGHT,
            ($driveNode->lockedByDriveTransferId ?? null) !== null => ClientDriveFileVersionListItem::TRASH_REFUSAL_LOCKED,
            default => null,
        };
    }

    /**
     * Puts an older version of a live file in the trash on its own: it leaves the history, keeps its blob (its bytes
     * stay in the quota as trash) and is deleted for good after the space's trash retention, or earlier from the
     * trash. A compare and set on the row: a version that became the current or the newest one meanwhile is refused,
     * a second call for a trashed version changes nothing. A refused write names why from the file as it is then
     * (current, newest, pending, or the file left meanwhile). Records VERSION_TRASHED (the activity and the feed).
     *
     * @throws BadRequestException not a version of this live file, or the current / newest / a pending version (`reasonCode`)
     * @throws ForbiddenException no write right
     * @throws NotFoundException
     */
    public function trashVersion(DriveNode $driveNode, DriveFileVersion $driveFileVersion): DriveFileVersion
    {
        DriveNodesService::requireNodeNotLockedByTransfer($driveNode);
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveNode->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        static::requireVersionOfLiveFile($driveNode, $driveFileVersion);
        if ($driveFileVersion->isTrashed()) {
            return $driveFileVersion;
        }
        $trashRefusalCode = static::findTrashRefusalCode($driveNode, $driveFileVersion, true);
        if ($trashRefusalCode !== null) {
            throw DriveServiceBadRequestException::withReason($trashRefusalCode, static::buildTrashRefusalMessage($trashRefusalCode, (int)$driveFileVersion->versionNumber));
        }
        $trashedAt = DateTime::fromTimestamp(time());
        $trashedByPrincipalKey = $this->getDriveChangesService()->findActingPrincipalKeyOfCurrentCaller();
        $versionTableName = DBDriveFileVersionModel::getTableName();
        $nodeTableName = DBDriveNodeModel::getTableName();
        // compare and set: never the version the file shows, its newest or one newer than the shown one (pending) at
        // the moment of the write
        $updatedCount = (int)EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . $versionTableName . '" "version" SET "trashedAt" = :trashedAt, "trashedByPrincipalKey" = :trashedBy, "updated" = NOW()
             WHERE "version"."id" = :versionId AND "version"."trashedAt" IS NULL
               AND NOT EXISTS (SELECT 1 FROM "' . $nodeTableName . '" "node" WHERE "node"."id" = "version"."driveNodeId"
                   AND ("node"."currentVersionId" IS NULL OR "node"."currentVersionId" <= "version"."id"
                        OR "node"."latestVersionId" = "version"."id" OR "node"."trashedAt" IS NOT NULL))',
            ['trashedAt' => $trashedAt->format('Y-m-d H:i:s'), 'trashedBy' => $trashedByPrincipalKey, 'versionId' => (int)$driveFileVersion->id]
        );
        $freshVersion = $this->find((int)$driveFileVersion->id, false);
        if ($updatedCount === 0) {
            if ($freshVersion instanceof DriveFileVersion && $freshVersion->isTrashed()) {
                return $freshVersion;
            }
            throw $this->buildTrashRefusalAfterChange($driveNode, $driveFileVersion);
        }
        $this->getDriveChangesService()->recordChange($driveNode, DriveChangeEvent::EVENT_VERSION_TRASHED, (int)$driveFileVersion->id, $this->getDriveNodesService()->buildPath($driveNode));
        return $freshVersion instanceof DriveFileVersion ? $freshVersion : $driveFileVersion;
    }

    /**
     * Puts a trashed version back into its file's history, under its number, never as the current version (to show
     * it, restore it from the history afterwards). Needs the write right; the file must be live (a version of a
     * trashed file comes back with the file). Records VERSION_RESTORED. A version not in the trash changes nothing.
     *
     * @throws BadRequestException
     * @throws ForbiddenException
     * @throws NotFoundException
     */
    public function restoreTrashedVersion(DriveNode $driveNode, DriveFileVersion $driveFileVersion): DriveFileVersion
    {
        DriveNodesService::requireNodeNotLockedByTransfer($driveNode);
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveNode->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        static::requireVersionOfLiveFile($driveNode, $driveFileVersion);
        if (!$driveFileVersion->isTrashed()) {
            return $driveFileVersion;
        }
        $updatedCount = (int)EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . DBDriveFileVersionModel::getTableName() . '" SET "trashedAt" = NULL, "trashedByPrincipalKey" = NULL, "updated" = NOW()
             WHERE "id" = :versionId AND "trashedAt" IS NOT NULL',
            ['versionId' => (int)$driveFileVersion->id]
        );
        if ($updatedCount > 0) {
            // the version shows its blob again: a blob without a scan record (0.4.0) is scanned where the file lies
            // outside `work/`, like at an ingest (the trash kept it out of the maintenance's pass)
            $this->getDriveNodesService()->requeueReleasedUnscannedBlobIfShownWhereContentIsScanned((int)$driveFileVersion->driveBlobId);
            $this->getDriveChangesService()->recordChange($driveNode, DriveChangeEvent::EVENT_VERSION_RESTORED, (int)$driveFileVersion->id, $this->getDriveNodesService()->buildPath($driveNode));
        }
        $freshVersion = $this->find((int)$driveFileVersion->id, false);
        return $freshVersion instanceof DriveFileVersion ? $freshVersion : $driveFileVersion;
    }

    /**
     * One page of the versions a space holds in its trash on their own, most recently trashed first: only versions of
     * live files (a version of a trashed file is in the trash with its file). At most `MAX_LIST_LIMIT + 1` rows: a caller
     * asks for one more than its page to know whether a next page exists.
     */
    public function findTrashedVersions(DriveSpace $driveSpace, int $offset = 0, int $limit = 100): DriveFileVersions
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $nodeModel = DBDriveNode::BASE_ORM_MODEL;
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.trashedAt IS NOT NULL")
            ->andWhere("{$alias}.driveNodeId IN (SELECT liveNode.id FROM {$nodeModel} liveNode WHERE liveNode.driveSpaceId = :driveSpaceId AND liveNode.trashedAt IS NULL)")
            ->setParameter('driveSpaceId', (int)$driveSpace->id)
            ->orderBy("{$alias}.trashedAt", 'DESC')
            ->addOrderBy("{$alias}.id", 'DESC')
            ->setFirstResult(max(0, $offset))
            // one row past the page tells the caller whether another page exists (no empty last page)
            ->setMaxResults(max(1, min(DriveNodesService::MAX_LIST_LIMIT + 1, $limit)));
        $driveFileVersions = $repoClass->find($queryBuilder, false);
        return $driveFileVersions instanceof DriveFileVersions ? $driveFileVersions : new DriveFileVersions();
    }

    /** The trash list's view of trashed versions: the file's name and path, the dates, when it is deleted for good */
    public function buildTrashedVersionItems(DriveSpace $driveSpace, DriveFileVersions $driveFileVersions): DriveTrashedVersions
    {
        $driveTrashedVersions = new DriveTrashedVersions();
        $driveNodesById = [];
        foreach ($driveFileVersions->getElements() as $driveFileVersion) {
            $driveNodeId = (int)$driveFileVersion->driveNodeId;
            if (!array_key_exists($driveNodeId, $driveNodesById)) {
                $driveNode = $this->getDriveNodesService()->find($driveNodeId, false);
                $driveNodesById[$driveNodeId] = $driveNode instanceof DriveNode ? $driveNode : null;
            }
            $driveNode = $driveNodesById[$driveNodeId];
            $driveTrashedVersion = new DriveTrashedVersion();
            $driveTrashedVersion->id = (int)$driveFileVersion->id;
            $driveTrashedVersion->driveSpaceId = (int)$driveFileVersion->driveSpaceId;
            $driveTrashedVersion->driveNodeId = $driveNodeId;
            $driveTrashedVersion->versionNumber = (int)$driveFileVersion->versionNumber;
            $driveTrashedVersion->sizeBytes = $driveFileVersion->sizeBytes;
            $driveTrashedVersion->contentType = $driveFileVersion->contentType;
            $driveTrashedVersion->fileName = $driveNode?->name;
            $driveTrashedVersion->filePath = $driveNode !== null ? $this->getDriveNodesService()->buildPath($driveNode) : null;
            $driveTrashedVersion->versionCreatedAt = $driveFileVersion->getCreatedTime();
            $driveTrashedVersion->trashedAt = $driveFileVersion->trashedAt;
            // principal key only: the client fills the name (docs/api.md 3.1)
            $driveTrashedVersion->trashedByPrincipalKey = $driveFileVersion->trashedByPrincipalKey;
            $driveTrashedVersion->purgeAfter = $driveFileVersion->trashedAt !== null
                ? DateTime::fromTimestamp($driveFileVersion->trashedAt->getTimestamp() + $driveSpace->getTrashRetentionDays() * 86400) : null;
            $driveTrashedVersions->add($driveTrashedVersion);
        }
        return $driveTrashedVersions;
    }

    /**
     * The refusal of a compare and set that matched nothing: why, from the file as it is now (it became current, got
     * newer versions, or left for the trash meanwhile)
     *
     * @throws NotFoundException
     */
    protected function buildTrashRefusalAfterChange(DriveNode $driveNode, DriveFileVersion $driveFileVersion): BadRequestException
    {
        $freshNode = $this->getDriveNodesService()->find((int)$driveNode->id, false);
        if (!$freshNode instanceof DriveNode || !$freshNode->isFile() || $freshNode->isTrashed()) {
            return new BadRequestException('Only a live file has versions to put in the trash or take back.');
        }
        $trashRefusalCode = static::findTrashRefusalCode($freshNode, $driveFileVersion, true) ?? ClientDriveFileVersionListItem::TRASH_REFUSAL_IS_PENDING;
        return DriveServiceBadRequestException::withReason($trashRefusalCode, static::buildTrashRefusalMessage($trashRefusalCode, (int)$driveFileVersion->versionNumber));
    }

    /** @throws BadRequestException */
    protected static function requireVersionOfLiveFile(DriveNode $driveNode, DriveFileVersion $driveFileVersion): void
    {
        if (!$driveNode->isFile() || $driveNode->isTrashed()) {
            throw new BadRequestException('Only a live file has versions to put in the trash or take back.');
        }
        if ((int)$driveFileVersion->driveNodeId !== (int)$driveNode->id) {
            throw new BadRequestException(sprintf('Version %d is no version of this file.', (int)$driveFileVersion->id));
        }
    }

    protected static function buildTrashRefusalMessage(string $trashRefusalCode, int $versionNumber): string
    {
        return match ($trashRefusalCode) {
            ClientDriveFileVersionListItem::TRASH_REFUSAL_IS_CURRENT => sprintf('Version %d is the one the file shows: restore an older version first, or trash the file.', $versionNumber),
            ClientDriveFileVersionListItem::TRASH_REFUSAL_IS_LATEST => sprintf('Version %d is the newest version of the file: it becomes the current one next.', $versionNumber),
            ClientDriveFileVersionListItem::TRASH_REFUSAL_IS_PENDING => sprintf('Version %d is newer than the one the file shows: it becomes the current one when its check is done.', $versionNumber),
            ClientDriveFileVersionListItem::TRASH_REFUSAL_NO_RIGHT => 'You may not change this file.',
            default => sprintf('Version %d cannot be put in the trash now.', $versionNumber),
        };
    }

    /**
     * @throws InternalErrorException
     */
    protected function writeNewFile(DriveSpace $driveSpace, DriveNode $folderNode, string $name, DriveBlob $driveBlob, DriveFileWrite $driveFileWrite): DriveFileWriteResult
    {
        $driveNode = DriveNode::newInstance();
        $driveNode->driveSpaceId = (int)$driveSpace->id;
        $driveNode->parentNodeId = (int)$folderNode->id;
        $driveNode->nodeType = DriveNode::NODE_TYPE_FILE;
        $driveNode->name = $name;
        $driveNode->nameSlot = $name;
        $driveNode->nameFolded = DriveNode::foldName($name);
        $driveNode->isSystem = (bool)$folderNode->isSystem;
        $driveNode->origin = $driveFileWrite->origin;
        $driveNode->isContentUntrusted = $driveFileWrite->isContentUntrusted;
        $driveNode->createdByPrincipalKey = $driveFileWrite->authorPrincipalKey;
        $driveNode->copiedFromNodeId = $driveFileWrite->copiedFromNodeId;
        $driveNode->copiedFromVersionId = $driveFileWrite->copiedFromVersionId;
        $driveNode->contentType = $driveBlob->contentType;
        $driveNode->sizeBytes = (int)$driveBlob->sizeBytes;
        $driveNode->versionNumber = 0;
        try {
            /** @var DriveNode $driveNode */
            $driveNode = $driveNode->update();
        } catch (UniqueConstraintViolationException) {
            $takenNode = $this->getDriveNodesService()->findChildByName($folderNode, $name);
            return $this->buildConflict($takenNode, $takenNode?->latestVersionId, sprintf('"%s" was written meanwhile', $name));
        }
        $driveFileVersion = $this->storeVersion($this->buildVersion($driveNode, $driveBlob, $driveFileWrite, 1));
        $this->swapWriteHead($driveNode, null, $driveFileVersion, $driveBlob);
        $this->getDriveNodesService()->adjustChildCount((int)$folderNode->id, 1);
        $this->getDriveSpacesService()->adjustCounters((int)$driveSpace->id, 1, 0);
        $path = $this->getDriveNodesService()->buildPath($driveNode);
        $eventType = $driveFileWrite->copiedFromNodeId !== null ? DriveChangeEvent::EVENT_COPIED_IN : DriveChangeEvent::EVENT_CREATED;
        $this->getDriveChangesService()->recordChange($driveNode, $eventType, (int)$driveFileVersion->id, $path, workingCopyKey: $driveFileWrite->workingCopyKey, onBehalfOfPrincipalKey: $driveFileWrite->onBehalfOfPrincipalKey);
        $driveFileWriteResult = new DriveFileWriteResult();
        $driveFileWriteResult->driveNode = $driveNode;
        $driveFileWriteResult->driveFileVersion = $driveFileVersion;
        $driveFileWriteResult->isNewFile = true;
        return $driveFileWriteResult;
    }

    protected function buildVersion(DriveNode $driveNode, DriveBlob $driveBlob, DriveFileWrite $driveFileWrite, int $versionNumber): DriveFileVersion
    {
        $driveFileVersion = DriveFileVersion::newInstance();
        $driveFileVersion->driveSpaceId = (int)$driveNode->driveSpaceId;
        $driveFileVersion->driveNodeId = (int)$driveNode->id;
        $driveFileVersion->versionNumber = $versionNumber;
        $driveFileVersion->driveBlobId = (int)$driveBlob->id;
        $driveFileVersion->sizeBytes = (int)$driveBlob->sizeBytes;
        $driveFileVersion->contentType = $driveBlob->contentType;
        $driveFileVersion->sha256 = $driveBlob->sha256;
        $driveFileVersion->comment = $driveFileWrite->comment !== null ? mb_substr($driveFileWrite->comment, 0, 2000) : null;
        $driveFileVersion->origin = $driveFileWrite->origin;
        $driveFileVersion->isContentUntrusted = $driveFileWrite->isContentUntrusted;
        $driveFileVersion->authorPrincipalKey = $driveFileWrite->authorPrincipalKey;
        $driveFileVersion->onBehalfOfPrincipalKey = $driveFileWrite->onBehalfOfPrincipalKey;
        $driveFileVersion->conversationKey = $driveFileWrite->conversationKey;
        $driveFileVersion->copiedFromVersionId = $driveFileWrite->copiedFromVersionId;
        $driveFileVersion->importSourceName = $driveFileWrite->importSourceName;
        $driveFileVersion->importSourceReference = $driveFileWrite->importSourceReference;
        $driveFileVersion->importAgentConnectionId = $driveFileWrite->importAgentConnectionId;
        $driveFileVersion->importProvider = $driveFileWrite->importProvider;
        return $driveFileVersion;
    }

    protected function storeVersion(DriveFileVersion $driveFileVersion): DriveFileVersion
    {
        /** @var DriveFileVersion $storedVersion */
        $storedVersion = $driveFileVersion->insert();
        return $storedVersion;
    }

    /** Moves the write head from the base to the new version in one statement; false when the head moved meanwhile */
    protected function swapWriteHead(DriveNode $driveNode, ?int $baseVersionId, DriveFileVersion $driveFileVersion, DriveBlob $driveBlob): bool
    {
        $queryBuilder = DBDriveNode::createQueryBuilder()
            ->update(DBDriveNode::BASE_ORM_MODEL, 'node')
            ->set('node.latestVersionId', ':versionId')
            ->set('node.versionNumber', ':versionNumber')
            ->set('node.sizeBytes', ':sizeBytes')
            ->set('node.contentType', ':contentType')
            ->set('node.sha256', ':sha256')
            ->set('node.imageWidth', ':imageWidth')
            ->set('node.imageHeight', ':imageHeight')
            ->set('node.aiImageKind', ':aiImageKind')
            ->where('node.id = :nodeId')
            ->setParameter('versionId', (int)$driveFileVersion->id)
            ->setParameter('versionNumber', (int)$driveFileVersion->versionNumber)
            ->setParameter('sizeBytes', (int)$driveBlob->sizeBytes)
            ->setParameter('contentType', $driveBlob->contentType)
            ->setParameter('sha256', $driveBlob->sha256)
            ->setParameter('imageWidth', $driveBlob->imageWidth ?? null, ParameterType::INTEGER)
            ->setParameter('imageHeight', $driveBlob->imageHeight ?? null, ParameterType::INTEGER)
            ->setParameter('aiImageKind', $driveBlob->aiImageKind ?? null, ParameterType::STRING)
            ->setParameter('nodeId', (int)$driveNode->id);
        if ($baseVersionId === null) {
            $queryBuilder->andWhere('node.latestVersionId IS NULL');
        } else {
            $queryBuilder->andWhere('node.latestVersionId = :baseVersionId')->setParameter('baseVersionId', $baseVersionId);
        }
        if ((int)$queryBuilder->getQuery()->execute() !== 1) {
            return false;
        }
        if ($driveBlob->state === DriveBlob::STATE_RELEASED) {
            DBDriveNode::createQueryBuilder()
                ->update(DBDriveNode::BASE_ORM_MODEL, 'node')
                ->set('node.currentVersionId', ':versionId')
                ->where('node.id = :nodeId')
                ->setParameter('versionId', (int)$driveFileVersion->id)
                ->setParameter('nodeId', (int)$driveNode->id)
                ->getQuery()->execute();
            $driveNode->currentVersionId = (int)$driveFileVersion->id;
        }
        $driveNode->latestVersionId = (int)$driveFileVersion->id;
        $driveNode->versionNumber = (int)$driveFileVersion->versionNumber;
        $driveNode->sizeBytes = (int)$driveBlob->sizeBytes;
        $driveNode->contentType = $driveBlob->contentType;
        $driveNode->sha256 = $driveBlob->sha256;
        $driveNode->imageWidth = $driveBlob->imageWidth ?? null;
        $driveNode->imageHeight = $driveBlob->imageHeight ?? null;
        $driveNode->aiImageKind = $driveBlob->aiImageKind ?? null;
        return true;
    }

    protected function deleteVersionRow(DriveFileVersion $driveFileVersion): void
    {
        try {
            DBDriveFileVersion::createQueryBuilder()
                ->delete(DBDriveFileVersion::BASE_ORM_MODEL, 'version')
                ->where('version.id = :versionId')
                ->setParameter('versionId', (int)$driveFileVersion->id)
                ->getQuery()->execute();
        } catch (Throwable) {
            // an orphaned version row is harmless: no node points at it, the maintenance purges it
        }
    }

    protected function buildConflict(?DriveNode $driveNode, ?int $conflictVersionId, string $conflictReason): DriveFileWriteResult
    {
        $driveFileWriteResult = new DriveFileWriteResult();
        $driveFileWriteResult->driveNode = $driveNode;
        $driveFileWriteResult->isConflict = true;
        $driveFileWriteResult->conflictVersionId = $conflictVersionId;
        $driveFileWriteResult->conflictReason = $conflictReason;
        return $driveFileWriteResult;
    }

    protected function getDriveTypePoliciesService(): DriveTypePoliciesService
    {
        /** @var DriveTypePoliciesService $driveTypePoliciesService */
        $driveTypePoliciesService = DDDService::instance()->getService(DriveTypePoliciesService::class);
        return $driveTypePoliciesService;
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

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    protected function getDriveChangesService(): DriveChangesService
    {
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
        return $driveChangesService;
    }

    public function getDriveBlobDerivativesService(): DriveBlobDerivativesService
    {
        /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
        $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
        return $driveBlobDerivativesService;
    }
}
