<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNode as ServerDriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchive;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveBlobEntries;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveBlobEntry;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveEntries;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveEntry;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveNodeFile;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveNodeFiles;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchivePaths;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchives;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveSettings;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveSkippedItem;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveSkippedItems;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveStreamEntries;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveStreamEntry;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveSummary;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveZipWriter;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveArchiveToken;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\Archives\DBDriveArchiveModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNodes;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceBadRequestException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceForbiddenException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ZIP downloads of several files and folders (docs/api.md E5–E7, K18). Preparing resolves the selection once under the
 * caller's rights: folders with their whole subtree, released content only (a file waiting for its scan, blocked,
 * refused or without content is left out and named in {@see DriveArchiveSettings::$skippedListFileName} inside the ZIP),
 * the limits of `archives` (files, bytes, selection), paths without characters a file system refuses and without two
 * entries of one name (`name (2).ext`; Unicode names stay, NFC). The prepared archive is a row; its delivery token names
 * only the row. The byte route streams the ZIP from the store, entry by entry, never a local copy: stored (no
 * compression, the files are mostly compressed already), so its exact size is known before the first byte
 * (`Content-Length`), Zip64 above 4 GiB, UTF-8 names.
 *
 * @method DriveArchive|null find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DriveArchives findAll(?int $offset = null, $limit = null, bool $useEntityRegistrCache = true)
 */
class DriveArchivesService extends EntitiesService
{
    public const string DEFAULT_ENTITY_CLASS = DriveArchive::class;

    public const string REASON_PENDING = 'PENDING';
    public const string REASON_BLOCKED = 'BLOCKED';
    public const string REASON_INFECTED = 'INFECTED';
    public const string REASON_FAILED = 'FAILED';
    public const string REASON_NO_CONTENT = 'NO_CONTENT';
    public const string REASON_NOT_FOUND = 'NOT_FOUND';
    public const string REASON_LINK = 'LINK';

    /** @var array<string, string> The sentence of each reason, as the list inside the ZIP shows it */
    public const array REASON_TEXTS = [
        self::REASON_PENDING => 'not checked yet (the malware scan is still running)',
        self::REASON_BLOCKED => 'blocked by the type rules or too large for the malware scan',
        self::REASON_INFECTED => 'blocked: the malware scan found something',
        self::REASON_FAILED => 'the malware scan failed',
        self::REASON_NO_CONTENT => 'no released content',
        self::REASON_NOT_FOUND => 'not found or in the trash',
        self::REASON_LINK => 'a link, not a file',
    ];

    /** @var string Characters no common file system takes in a name, replaced by `_` */
    public const string FORBIDDEN_NAME_CHARACTERS_PATTERN = '/[\x00-\x1F\x7F\/\\\\:*?"<>|]/u';

    /** @var int Node ids one IN list of the subtree query holds */
    public const int QUERY_CHUNK_SIZE = 1000;

    /**
     * E5: an archive of nodes of one space under the current context (READ was checked on the space). `$driveNodeIds`
     * are files and folders of the space; folders bring their whole subtree. System folders count only with
     * `$includeSystem` (MANAGE).
     *
     * @param int[] $driveNodeIds
     * @throws BadRequestException
     * @throws DriveServiceBadRequestException ARCHIVE_LIMIT_EXCEEDED, ARCHIVE_EMPTY
     */
    public function prepareNodeArchive(DriveSpace $driveSpace, array $driveNodeIds, ?string $fileName, bool $includeSystem): DriveArchiveSummary
    {
        $driveArchiveSettings = DriveArchiveSettings::fromConfig();
        $driveNodeIds = array_values(array_unique(array_filter(array_map('intval', $driveNodeIds), static fn(int $driveNodeId): bool => $driveNodeId > 0)));
        if ($driveNodeIds === []) {
            throw new BadRequestException('driveNodeIds names the files and folders of the archive.');
        }
        if (count($driveNodeIds) > $driveArchiveSettings->maxSelection) {
            throw DriveServiceBadRequestException::withReason(
                DriveReasonCodes::ARCHIVE_LIMIT_EXCEEDED,
                sprintf('An archive takes at most %d selected files and folders; %d were selected. Select their folder instead.', $driveArchiveSettings->maxSelection, count($driveNodeIds))
            );
        }
        $driveNodesService = $this->getDriveNodesService();
        $folderNodesById = [];
        $parentNodeIdByFolderId = [];
        foreach ($driveNodesService->findFoldersOfSpace($driveSpace, DriveNodesService::MAX_FOLDER_TREE_SIZE, true)->getElements() as $folderNode) {
            $folderNodesById[(int)$folderNode->id] = $folderNode;
            $parentNodeIdByFolderId[(int)$folderNode->id] = $folderNode->parentNodeId !== null ? (int)$folderNode->parentNodeId : null;
        }
        $driveArchivePaths = new DriveArchivePaths();
        $entries = new DriveArchiveEntries();
        $skippedItems = new DriveArchiveSkippedItems();
        $selectedFileNodes = [];
        $selectedFolderNodes = [];
        foreach ($driveNodeIds as $driveNodeId) {
            $driveNode = $driveNodesService->findNodeOfSpace($driveSpace, $driveNodeId);
            if ($driveNode === null || $driveNode->trashedAt !== null || $driveNode->parentNodeId === null) {
                static::addSkippedItem($skippedItems, '#' . $driveNodeId, self::REASON_NOT_FOUND);
                continue;
            }
            if ($driveNode->isFolder()) {
                $selectedFolderNodes[] = $driveNode;
            } else {
                $selectedFileNodes[] = $driveNode;
            }
        }
        // a selected node below a selected folder comes with that folder (once)
        $selectedFolderIds = array_map(static fn(DriveNode $folderNode): int => (int)$folderNode->id, $selectedFolderNodes);
        $selectedFileNodes = array_values(array_filter($selectedFileNodes, static fn(DriveNode $driveNode): bool => !static::isBelowSelectedFolder($driveNode, $selectedFolderIds, $parentNodeIdByFolderId)));
        $selectedFolderNodes = array_values(array_filter($selectedFolderNodes, static fn(DriveNode $driveNode): bool => !static::isBelowSelectedFolder($driveNode, $selectedFolderIds, $parentNodeIdByFolderId)));
        $childFolderIdsByParentId = [];
        foreach ($folderNodesById as $candidateFolderNode) {
            if ($candidateFolderNode->parentNodeId !== null) {
                $childFolderIdsByParentId[(int)$candidateFolderNode->parentNodeId][] = (int)$candidateFolderNode->id;
            }
        }
        $nodeFilesToResolve = new DriveArchiveNodeFiles();
        foreach ($selectedFileNodes as $driveNode) {
            $driveArchiveNodeFile = DriveArchiveNodeFile::create($driveNode, $driveArchivePaths->claimUniquePath(static::sanitizeName((string)$driveNode->name)));
            $nodeFilesToResolve->add($driveArchiveNodeFile);
        }
        foreach ($selectedFolderNodes as $folderNode) {
            $folderPath = $driveArchivePaths->claimUniquePath(static::sanitizeName((string)$folderNode->name));
            $subtreeFolderPaths = [(int)$folderNode->id => $folderPath];
            $folderEntry = DriveArchiveEntry::createFolder($folderPath . '/');
            $entries->add($folderEntry);
            // the folders below in breadth-first order, so every parent's path is known before its children
            foreach (array_slice(DriveNodesService::collectSubtreeIds((int)$folderNode->id, $childFolderIdsByParentId), 1) as $subFolderId) {
                $subFolderNode = $folderNodesById[$subFolderId];
                $parentPath = $subtreeFolderPaths[(int)$subFolderNode->parentNodeId] ?? null;
                if ($parentPath === null || ((bool)$subFolderNode->isSystem && !$includeSystem)) {
                    continue;
                }
                $subFolderPath = $driveArchivePaths->claimUniquePath($parentPath . '/' . static::sanitizeName((string)$subFolderNode->name));
                $subtreeFolderPaths[$subFolderId] = $subFolderPath;
                $subFolderEntry = DriveArchiveEntry::createFolder($subFolderPath . '/');
                $entries->add($subFolderEntry);
            }
            foreach ($this->findLiveChildrenOfFolders(array_keys($subtreeFolderPaths), $includeSystem)->getElements() as $childNode) {
                if ($childNode->isFolder()) {
                    continue;
                }
                $parentPath = $subtreeFolderPaths[(int)$childNode->parentNodeId];
                $driveArchiveNodeFile = DriveArchiveNodeFile::create($childNode, $driveArchivePaths->claimUniquePath($parentPath . '/' . static::sanitizeName((string)$childNode->name)));
                $nodeFilesToResolve->add($driveArchiveNodeFile);
            }
        }
        foreach ($this->buildFileEntries($nodeFilesToResolve, $skippedItems)->getElements() as $driveArchiveEntry) {
            $entries->add($driveArchiveEntry);
        }
        $defaultName = count($driveNodeIds) === 1 && count($selectedFolderNodes) + count($selectedFileNodes) === 1
            ? (string)($selectedFolderNodes[0] ?? $selectedFileNodes[0])->name
            : (trim((string)($driveSpace->title ?? '')) !== '' ? (string)$driveSpace->title : 'files');
        return $this->storeArchive($driveSpace, $entries, $skippedItems, $fileName ?? $defaultName, $driveArchiveSettings);
    }

    /**
     * K18 (SYSTEM): an archive of released blobs of one space the host chose and checked itself (a connected drive):
     * each with its path inside the ZIP; `$skippedItems` are the host's own (items it could not fetch or that are not
     * released at the provider's side).
     *
     * @throws BadRequestException
     * @throws DriveServiceBadRequestException
     */
    public function prepareBlobArchive(DriveSpace $driveSpace, DriveArchiveBlobEntries $blobEntries, DriveArchiveSkippedItems $skippedItems, ?string $fileName): DriveArchiveSummary
    {
        $driveArchiveSettings = DriveArchiveSettings::fromConfig();
        if ($blobEntries->count() > $driveArchiveSettings->maxFiles) {
            throw DriveServiceBadRequestException::withReason(
                DriveReasonCodes::ARCHIVE_LIMIT_EXCEEDED,
                sprintf('The archive would hold %d files; it holds at most %d.', $blobEntries->count(), $driveArchiveSettings->maxFiles)
            );
        }
        $driveBlobsById = [];
        foreach ($this->getDriveBlobsService()->findBlobsByIds(array_map(static fn(DriveArchiveBlobEntry $blobEntry): int => $blobEntry->driveBlobId, $blobEntries->getElements()))->getElements() as $driveBlob) {
            $driveBlobsById[(int)$driveBlob->id] = $driveBlob;
        }
        $driveArchivePaths = new DriveArchivePaths();
        $entries = new DriveArchiveEntries();
        foreach ($blobEntries->getElements() as $blobEntry) {
            $segments = array_values(array_filter(explode('/', str_replace('\\', '/', $blobEntry->path)), static fn(string $segment): bool => trim($segment) !== '' && $segment !== '.' && $segment !== '..'));
            $path = implode('/', array_map(static fn(string $segment): string => static::sanitizeName($segment), $segments));
            $driveBlob = $driveBlobsById[$blobEntry->driveBlobId] ?? null;
            if ($path === '' || !$driveBlob instanceof DriveBlob || (int)$driveBlob->driveSpaceId !== (int)$driveSpace->id) {
                static::addSkippedItem($skippedItems, $path !== '' ? $path : '#' . $blobEntry->driveBlobId, self::REASON_NOT_FOUND);
                continue;
            }
            if (!$driveBlob->isReadableByPeople()) {
                $reason = static::findReasonOfBlob($driveBlob);
                static::addSkippedItem($skippedItems, $path, $reason);
                continue;
            }
            $driveArchiveEntry = DriveArchiveEntry::createFile($driveArchivePaths->claimUniquePath($path), (int)$driveBlob->id, null, (int)$driveBlob->sizeBytes, ($driveBlob->changeHistory?->createdTime ?? null)?->getTimestamp());
            $entries->add($driveArchiveEntry);
        }
        return $this->storeArchive($driveSpace, $entries, $skippedItems, $fileName ?? 'files', $driveArchiveSettings);
    }

    /**
     * E6: a 60-second delivery path of an archive for the principal and host that prepared it (anyone else: 404)
     *
     * @throws NotFoundException
     * @throws DriveServiceBadRequestException
     * @throws InternalErrorException
     */
    public function createDelivery(int $driveArchiveId): DriveArchiveToken
    {
        $driveArchive = $this->requireArchiveOfCaller($driveArchiveId);
        $driveArchiveToken = new DriveArchiveToken();
        $driveArchiveToken->driveArchiveId = (int)$driveArchive->id;
        $driveArchiveToken->expiresAt = time() + DriveArchiveSettings::fromConfig()->deliveryTokenLifetimeSeconds;
        $driveArchiveToken->token = $this->getDriveContentTokensService()->createArchiveToken($driveArchiveToken);
        $driveArchiveToken->url = $this->getDriveContentTokensService()->getContentPathPrefix() . '/archives?token=' . rawurlencode($driveArchiveToken->token);
        return $driveArchiveToken;
    }

    /**
     * The archive of the caller: same host, same principal, not expired; else 404
     *
     * @throws NotFoundException
     */
    public function requireArchiveOfCaller(int $driveArchiveId): DriveArchive
    {
        $claims = DriveCallContextService::instance()->getClaims();
        $driveArchive = $this->find($driveArchiveId, false);
        if (!$driveArchive instanceof DriveArchive || $driveArchive->isExpired() || $driveArchive->hostId !== $claims->hostId || $driveArchive->principalKey !== $claims->principalKey) {
            throw new NotFoundException('Archive not found or expired: prepare it again.');
        }
        return $driveArchive;
    }

    /**
     * E7: the ZIP of an archive token, streamed (`GET`; `HEAD` answers the headers). Entries whose blob is no longer
     * released are moved to the list of what is left out before the first byte, so `Content-Length` stays exact.
     *
     * @throws DriveServiceForbiddenException TOKEN_INVALID, TOKEN_EXPIRED
     * @throws NotFoundException
     * @throws InternalErrorException
     */
    public function createArchiveResponse(string $token, Request $request): Response
    {
        $driveArchiveToken = $this->getDriveContentTokensService()->readArchiveToken($token);
        if ($driveArchiveToken === null) {
            throw DriveServiceForbiddenException::withReason(DriveReasonCodes::TOKEN_INVALID, 'The archive link is invalid.');
        }
        if ($driveArchiveToken->isExpired()) {
            throw DriveServiceForbiddenException::withReason(DriveReasonCodes::TOKEN_EXPIRED, 'The archive token has expired; ask for a fresh one (E6).');
        }
        $callerClaims = DriveCallContextService::instance()->getClaims();
        $claims = DriveCallClaims::forSystem('archive');
        $claims->hostId = $callerClaims->hostId;
        $claims->credentialKind = $callerClaims->credentialKind;
        /** @var Response $response */
        $response = DriveCallContextService::instance()->runWithClaims($claims, $this->buildArchiveResponse(...), $driveArchiveToken, $request);
        return $response;
    }

    /**
     * @throws NotFoundException
     * @throws InternalErrorException
     */
    protected function buildArchiveResponse(DriveArchiveToken $driveArchiveToken, Request $request): Response
    {
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveArchive = $this->find($driveArchiveToken->driveArchiveId, false);
            if (!$driveArchive instanceof DriveArchive || $driveArchive->isExpired() || $driveArchive->hostId !== DriveCallContextService::instance()->getClaims()->hostId) {
                throw new NotFoundException('Archive not found or expired: prepare it again.');
            }
            $entries = DriveArchiveEntries::fromStoredJson((string)$driveArchive->entries);
            $skippedItems = DriveArchiveSkippedItems::fromStoredJson((string)$driveArchive->skippedItems);
            $driveBlobsById = [];
            $blobIds = [];
            foreach ($entries->getElements() as $driveArchiveEntry) {
                if (!$driveArchiveEntry->isFolder) {
                    $blobIds[] = (int)$driveArchiveEntry->driveBlobId;
                }
            }
            foreach ($this->getDriveBlobsService()->findBlobsByIds($blobIds)->getElements() as $driveBlob) {
                $driveBlobsById[(int)$driveBlob->id] = $driveBlob;
            }
            $streamEntries = new DriveArchiveStreamEntries();
            foreach ($entries->getElements() as $driveArchiveEntry) {
                $driveBlob = $driveArchiveEntry->isFolder ? null : ($driveBlobsById[(int)$driveArchiveEntry->driveBlobId] ?? null);
                if (!$driveArchiveEntry->isFolder && (!$driveBlob instanceof DriveBlob || !$driveBlob->isReadableByPeople())) {
                    $reason = $driveBlob instanceof DriveBlob ? static::findReasonOfBlob($driveBlob) : self::REASON_NO_CONTENT;
                    static::addSkippedItem($skippedItems, $driveArchiveEntry->path, $reason);
                    continue;
                }
                $driveArchiveStreamEntry = DriveArchiveStreamEntry::create($driveArchiveEntry, $driveBlob);
                $streamEntries->add($driveArchiveStreamEntry);
            }
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        $driveArchiveSettings = DriveArchiveSettings::fromConfig();
        $skippedListText = static::buildSkippedListText($skippedItems);
        $driveArchivePaths = new DriveArchivePaths();
        foreach ($streamEntries->getElements() as $driveArchiveStreamEntry) {
            $driveArchivePaths->markPathTaken(rtrim($driveArchiveStreamEntry->driveArchiveEntry->path, '/'));
        }
        $skippedListPath = $driveArchivePaths->claimUniquePath(static::sanitizeName($driveArchiveSettings->skippedListFileName));
        $driveArchiveZipWriter = new DriveArchiveZipWriter(
            $streamEntries,
            $skippedListText,
            $skippedListPath,
            $this->getDriveBlobsService()->getStreamingObjectStorage(),
            max(64 * 1024, $driveArchiveSettings->streamChunkBytes)
        );
        // a dry run of the stored entries gives the exact size without reading a byte
        $contentLength = $driveArchiveZipWriter->calculateContentLength();
        $fileName = (string)$driveArchive->fileName;
        $response = new StreamedResponse($driveArchiveZipWriter->writeArchive(...));
        if ($request->isMethod('HEAD')) {
            $response = new Response();
        }
        $response->headers->set('Content-Type', 'application/zip');
        $response->headers->set('Content-Length', (string)$contentLength);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName, static::buildAsciiFallbackName($fileName)));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Accel-Buffering', 'no');
        DriveContentStreamsService::applyByteAnswerHeaders($response);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    /** Expired archives (maintenance) */
    public function deleteExpiredArchives(): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'DELETE FROM "' . DBDriveArchiveModel::getTableName() . '" WHERE "expiresAt" < NOW()'
        );
    }

    /**
     * The live children (not trashed) of the folders; system nodes only with `$includeSystem`
     *
     * @param int[] $folderNodeIds
     */
    protected function findLiveChildrenOfFolders(array $folderNodeIds, bool $includeSystem): DriveNodes
    {
        $childNodes = new DriveNodes();
        foreach (array_chunk(array_values(array_unique($folderNodeIds)), self::QUERY_CHUNK_SIZE) as $folderNodeIdChunk) {
            $queryBuilder = DBDriveNodes::createQueryBuilder(true);
            $alias = DBDriveNodes::getBaseModelAlias();
            $queryBuilder->andWhere("{$alias}.parentNodeId IN (:archiveParentNodeIds)")
                ->andWhere("{$alias}.trashedAt IS NULL")
                ->setParameter('archiveParentNodeIds', $folderNodeIdChunk)
                ->orderBy("{$alias}.id", 'ASC');
            if (!$includeSystem) {
                $queryBuilder->andWhere("{$alias}.isSystem = :isSystem")->setParameter('isSystem', false);
            }
            $driveNodes = (new DBDriveNodes())->find($queryBuilder, false);
            foreach ($driveNodes?->getElements() ?? [] as $driveNode) {
                $childNodes->add($driveNode);
            }
        }
        return $childNodes;
    }

    /**
     * The file entries of nodes (each with its path): the shown version's blob when released, else a skipped line
     */
    protected function buildFileEntries(DriveArchiveNodeFiles $nodeFilesToResolve, DriveArchiveSkippedItems $skippedItems): DriveArchiveEntries
    {
        $versionIds = [];
        foreach ($nodeFilesToResolve->getElements() as $driveArchiveNodeFile) {
            $driveNode = $driveArchiveNodeFile->driveNode;
            foreach ([$driveNode->currentVersionId, $driveNode->latestVersionId] as $versionId) {
                if ($versionId !== null) {
                    $versionIds[] = (int)$versionId;
                }
            }
        }
        $versionsById = [];
        $blobIds = [];
        foreach (array_chunk(array_values(array_unique($versionIds)), self::QUERY_CHUNK_SIZE) as $versionIdChunk) {
            foreach ($this->getDriveVersionsService()->findVersionsByIds($versionIdChunk)->getElements() as $driveFileVersion) {
                $versionsById[(int)$driveFileVersion->id] = $driveFileVersion;
                $blobIds[] = (int)$driveFileVersion->driveBlobId;
            }
        }
        $blobsById = [];
        foreach (array_chunk(array_values(array_unique($blobIds)), self::QUERY_CHUNK_SIZE) as $blobIdChunk) {
            foreach ($this->getDriveBlobsService()->findBlobsByIds($blobIdChunk)->getElements() as $driveBlob) {
                $blobsById[(int)$driveBlob->id] = $driveBlob;
            }
        }
        $entries = new DriveArchiveEntries();
        foreach ($nodeFilesToResolve->getElements() as $driveArchiveNodeFile) {
            $driveNode = $driveArchiveNodeFile->driveNode;
            $path = $driveArchiveNodeFile->path;
            if (!$driveNode->isFile()) {
                static::addSkippedItem($skippedItems, $path, self::REASON_LINK);
                continue;
            }
            $currentVersion = $driveNode->currentVersionId !== null ? ($versionsById[(int)$driveNode->currentVersionId] ?? null) : null;
            $currentBlob = $currentVersion !== null ? ($blobsById[(int)$currentVersion->driveBlobId] ?? null) : null;
            if ($currentBlob instanceof DriveBlob && $currentBlob->isReadableByPeople()) {
                $driveArchiveEntry = DriveArchiveEntry::createFile($path, (int)$currentBlob->id, (int)$driveNode->id, (int)$currentBlob->sizeBytes, static::findModifiedTimestamp($driveNode));
                $entries->add($driveArchiveEntry);
                continue;
            }
            $latestVersion = $driveNode->latestVersionId !== null ? ($versionsById[(int)$driveNode->latestVersionId] ?? null) : null;
            $shownBlob = $currentBlob ?? ($latestVersion !== null ? ($blobsById[(int)$latestVersion->driveBlobId] ?? null) : null);
            $reason = $shownBlob instanceof DriveBlob ? static::findReasonOfBlob($shownBlob) : self::REASON_NO_CONTENT;
            static::addSkippedItem($skippedItems, $path, $reason);
        }
        return $entries;
    }

    /**
     * Checks the limits, stores the archive row and answers its summary
     *
     * @throws DriveServiceBadRequestException
     */
    protected function storeArchive(DriveSpace $driveSpace, DriveArchiveEntries $entries, DriveArchiveSkippedItems $skippedItems, string $fileName, DriveArchiveSettings $driveArchiveSettings): DriveArchiveSummary
    {
        $fileCount = 0;
        $folderCount = 0;
        $totalBytes = 0;
        foreach ($entries->getElements() as $driveArchiveEntry) {
            if ($driveArchiveEntry->isFolder) {
                $folderCount++;
                continue;
            }
            $fileCount++;
            $totalBytes += (int)$driveArchiveEntry->sizeBytes;
        }
        if ($fileCount > $driveArchiveSettings->maxFiles) {
            throw DriveServiceBadRequestException::withReason(
                DriveReasonCodes::ARCHIVE_LIMIT_EXCEEDED,
                sprintf('The archive would hold %d files; it holds at most %d. Download fewer files or folders at once.', $fileCount, $driveArchiveSettings->maxFiles)
            );
        }
        if ($totalBytes > $driveArchiveSettings->maxTotalBytes) {
            throw DriveServiceBadRequestException::withReason(
                DriveReasonCodes::ARCHIVE_LIMIT_EXCEEDED,
                sprintf('The archive would hold %s; it holds at most %s. Download fewer files or folders at once.', static::formatBytes($totalBytes), static::formatBytes($driveArchiveSettings->maxTotalBytes))
            );
        }
        if ($fileCount === 0 && $folderCount === 0) {
            throw DriveServiceBadRequestException::withReason(
                DriveReasonCodes::ARCHIVE_EMPTY,
                $skippedItems->count() > 0
                    ? sprintf('None of the selected files can be downloaded (%d left out, e.g. "%s": %s).', $skippedItems->count(), $skippedItems->first()?->path, $skippedItems->first()?->reason)
                    : 'Nothing to download.'
            );
        }
        $claims = DriveCallContextService::instance()->getClaims();
        $driveArchive = new DriveArchive();
        $driveArchive->driveSpaceId = (int)$driveSpace->id;
        $driveArchive->hostId = (string)$claims->hostId;
        $driveArchive->principalKey = $claims->principalKey;
        $driveArchive->onBehalfOfPrincipalKey = $claims->onBehalfOfPrincipalKey;
        $driveArchive->audience = $claims->audience;
        $driveArchive->fileName = static::buildArchiveFileName($fileName);
        $driveArchive->entries = $entries->toStoredJson();
        $driveArchive->skippedItems = $skippedItems->toStoredJson();
        $driveArchive->fileCount = $fileCount;
        $driveArchive->folderCount = $folderCount;
        $driveArchive->totalBytes = $totalBytes;
        $driveArchive->expiresAt = DateTime::fromTimestamp(time() + $driveArchiveSettings->lifetimeSeconds);
        DDDService::instance()->deactivateEntityRightsRestrictions();
        try {
            $driveArchive = $driveArchive->update();
        } finally {
            DDDService::instance()->restoreEntityRightsRestrictionsStateSnapshot();
        }
        return DriveArchiveSummary::ofArchive($driveArchive, $skippedItems);
    }

    /** The time of a node's last change (else its creation), the ZIP entry's time */
    public static function findModifiedTimestamp(DriveNode $driveNode): ?int
    {
        $changeHistory = $driveNode->changeHistory ?? null;
        return ($changeHistory?->modifiedTime ?? null)?->getTimestamp() ?? ($changeHistory?->createdTime ?? null)?->getTimestamp();
    }

    /** Adds a left-out item with the sentence of its reason */
    public static function addSkippedItem(DriveArchiveSkippedItems $skippedItems, string $path, string $reasonCode): void
    {
        $driveArchiveSkippedItem = DriveArchiveSkippedItem::create($path, $reasonCode, self::REASON_TEXTS[$reasonCode] ?? $reasonCode);
        $skippedItems->add($driveArchiveSkippedItem);
    }

    /** The reason a blob is not in an archive, by its scan status */
    public static function findReasonOfBlob(DriveBlob $driveBlob): string
    {
        return match ($driveBlob->findScanStatus()) {
            DriveBlob::SCAN_STATUS_UPLOADING, DriveBlob::SCAN_STATUS_PENDING => self::REASON_PENDING,
            DriveBlob::SCAN_STATUS_BLOCKED => self::REASON_BLOCKED,
            DriveBlob::SCAN_STATUS_INFECTED => self::REASON_INFECTED,
            DriveBlob::SCAN_STATUS_FAILED => self::REASON_FAILED,
            default => self::REASON_NO_CONTENT,
        };
    }

    /**
     * A name as one path segment: Unicode kept (NFC), characters a file system refuses (`/ \ : * ? " < > |`, control
     * characters) and the text-direction and invisible characters of a stored name
     * ({@see ServerDriveNode::UNSAFE_NAME_CHARACTERS_PATTERN}: an unpacked `Invoice<U+202E>fdp.exe` would show as
     * `Invoiceexe.pdf`) replaced by `_`, no trailing dots or blanks, never empty, `.` or `..`, at most 200 characters
     */
    public static function sanitizeName(string $name): string
    {
        if (class_exists(\Normalizer::class)) {
            $name = (string)(\Normalizer::normalize($name, \Normalizer::FORM_C) ?: $name);
        }
        $name = (string)preg_replace(self::FORBIDDEN_NAME_CHARACTERS_PATTERN, '_', $name);
        $name = (string)preg_replace(ServerDriveNode::UNSAFE_NAME_CHARACTERS_PATTERN, '_', $name);
        $name = rtrim(trim($name), '. ');
        if ($name === '' || $name === '.' || $name === '..') {
            return '_';
        }
        return mb_strlen($name) > 200 ? mb_substr($name, 0, 200) : $name;
    }

    /**
     * Whether a node lies below one of the selected folders (it comes with that folder, once)
     *
     * @param int[] $selectedFolderIds
     * @param int[] $parentNodeIdByFolderId the parent of every folder of the space (null: the root)
     */
    public static function isBelowSelectedFolder(DriveNode $driveNode, array $selectedFolderIds, array $parentNodeIdByFolderId): bool
    {
        $parentNodeId = $driveNode->parentNodeId !== null ? (int)$driveNode->parentNodeId : null;
        for ($depth = 0; $parentNodeId !== null && $depth < 1000; $depth++) {
            if (in_array($parentNodeId, $selectedFolderIds, true)) {
                return true;
            }
            $parentNodeId = $parentNodeIdByFolderId[$parentNodeId] ?? null;
        }
        return false;
    }

    /** The name of the ZIP: sanitized, ending in `.zip` */
    public static function buildArchiveFileName(string $fileName): string
    {
        $fileName = static::sanitizeName(trim($fileName) !== '' ? $fileName : 'files');
        return str_ends_with(mb_strtolower($fileName), '.zip') ? $fileName : $fileName . '.zip';
    }

    /** The plain ASCII name of `Content-Disposition` beside `filename*` */
    public static function buildAsciiFallbackName(string $fileName): string
    {
        $asciiName = class_exists(\Transliterator::class)
            ? (string)(\Transliterator::create('Any-Latin; Latin-ASCII')?->transliterate($fileName) ?? $fileName)
            : $fileName;
        $asciiName = (string)preg_replace('/[^\x20-\x7E]|["%\\\\\/]/', '_', $asciiName);
        return trim($asciiName) !== '' ? $asciiName : 'files.zip';
    }

    /** The text file of what the archive leaves out: one line per item, `path: reason`; '' when nothing */
    public static function buildSkippedListText(DriveArchiveSkippedItems $skippedItems): string
    {
        if ($skippedItems->count() === 0) {
            return '';
        }
        $lines = [sprintf('%d selected files are not in this archive:', $skippedItems->count()), ''];
        foreach ($skippedItems->getElements() as $driveArchiveSkippedItem) {
            $lines[] = $driveArchiveSkippedItem->path . ': ' . $driveArchiveSkippedItem->reason;
        }
        return implode("\r\n", $lines) . "\r\n";
    }

    public static function formatBytes(int $bytes): string
    {
        foreach (['GB' => 1024 ** 3, 'MB' => 1024 ** 2, 'KB' => 1024] as $unit => $unitBytes) {
            if ($bytes >= $unitBytes) {
                return rtrim(rtrim(number_format($bytes / $unitBytes, 1, '.', ''), '0'), '.') . ' ' . $unit;
            }
        }
        return $bytes . ' bytes';
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $service */
        $service = DDDService::instance()->getService(DriveNodesService::class);
        return $service;
    }

    protected function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $service */
        $service = DDDService::instance()->getService(DriveVersionsService::class);
        return $service;
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $service */
        $service = DDDService::instance()->getService(DriveBlobsService::class);
        return $service;
    }

    protected function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $service */
        $service = DDDService::instance()->getService(DriveContentTokensService::class);
        return $service;
    }
}
