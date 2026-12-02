<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileCopyOrigin;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileCopyOrigins;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersions;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;

/**
 * The origin of a copy in our spaces, read from the typed import fields of its versions: the oldest version with an
 * import source is the copy. Only the internal audience sees it (partners never see connected drives); the
 * connection's details are the client's to add.
 * Versions without the typed fields (older copies) have no origin: the free-text comment is never parsed.
 */
class DriveCopyOriginsService extends Service
{
    /**
     * The snapshot origin of a file, or null (no typed import, a folder, or not the internal audience). The client
     * completes it from the connection (docs/api.md C7); the service reads no connection.
     */
    public function findCopyOriginOfNode(DriveNode $driveNode): ?DriveFileCopyOrigin
    {
        if (!$driveNode->isFile() || !$this->isOriginShown()) {
            return null;
        }
        $driveFileVersion = $this->findOldestImportVersionsOfNodes([(int)$driveNode->id])->first();
        if ($driveFileVersion === null) {
            return null;
        }
        return $this->buildSnapshotOrigin($driveFileVersion);
    }

    /**
     * The snapshot origins of several files for a list (source and provider only, no connection read), by node id.
     *
     * @param int[] $driveNodeIds
     */
    public function findSnapshotOriginsOfNodes(array $driveNodeIds): DriveFileCopyOrigins
    {
        $driveFileCopyOrigins = new DriveFileCopyOrigins();
        if ($driveNodeIds === [] || !$this->isOriginShown()) {
            return $driveFileCopyOrigins;
        }
        foreach ($this->findOldestImportVersionsOfNodes($driveNodeIds)->getElements() as $driveFileVersion) {
            $driveFileCopyOrigin = $this->buildSnapshotOrigin($driveFileVersion);
            $driveFileCopyOrigins->add($driveFileCopyOrigin);
        }
        return $driveFileCopyOrigins;
    }

    /**
     * The oldest version with a typed import origin of each file, by node id, under the caller's rights (one query).
     *
     * @param int[] $driveNodeIds
     */
    public function findOldestImportVersionsOfNodes(array $driveNodeIds): DriveFileVersions
    {
        $driveNodeIds = array_values(array_unique(array_filter(array_map('intval', $driveNodeIds))));
        if ($driveNodeIds === []) {
            return new DriveFileVersions();
        }
        $oldestImportVersionsByNodeId = [];
        foreach ($this->findImportVersionsOfNodes($driveNodeIds)->getElements() as $driveFileVersion) {
            if ($driveFileVersion->importSourceName === null) {
                continue;
            }
            $driveNodeId = (int)$driveFileVersion->driveNodeId;
            $oldestVersion = $oldestImportVersionsByNodeId[$driveNodeId] ?? null;
            if ($oldestVersion === null || (int)$driveFileVersion->versionNumber < (int)$oldestVersion->versionNumber) {
                $oldestImportVersionsByNodeId[$driveNodeId] = $driveFileVersion;
            }
        }
        $oldestImportVersions = new DriveFileVersions();
        foreach ($oldestImportVersionsByNodeId as $oldestImportVersion) {
            $oldestImportVersions->add($oldestImportVersion);
        }
        return $oldestImportVersions;
    }

    /**
     * The versions of the files with a typed import origin (older versions without one are left out by the query).
     *
     * @param int[] $driveNodeIds
     */
    protected function findImportVersionsOfNodes(array $driveNodeIds): DriveFileVersions
    {
        // the server's set: a static call on the client class would read the client's repository attribute
        $repoClass = \DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileVersions::getRepoClassInstance();
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $queryBuilder->andWhere("{$alias}.driveNodeId IN (:driveNodeIds)")
            ->andWhere("{$alias}.importSourceName IS NOT NULL")
            ->setParameter('driveNodeIds', $driveNodeIds)
            ->orderBy("{$alias}.driveNodeId", 'ASC')
            ->addOrderBy("{$alias}.versionNumber", 'ASC');
        $driveFileVersions = $repoClass->find($queryBuilder, false);
        return $driveFileVersions instanceof DriveFileVersions ? $driveFileVersions : new DriveFileVersions();
    }

    /** The part of the origin every viewer of the internal audience sees: source, provider, when and by whom */
    public function buildSnapshotOrigin(DriveFileVersion $driveFileVersion): DriveFileCopyOrigin
    {
        $driveFileCopyOrigin = new DriveFileCopyOrigin();
        $driveFileCopyOrigin->driveNodeId = (int)$driveFileVersion->driveNodeId;
        $driveFileCopyOrigin->sourceName = (string)$driveFileVersion->importSourceName;
        $driveFileCopyOrigin->provider = $driveFileVersion->importProvider;
        $driveFileCopyOrigin->driveFileVersionId = (int)$driveFileVersion->id;
        $driveFileCopyOrigin->versionNumber = $driveFileVersion->versionNumber;
        $driveFileCopyOrigin->copiedAt = $driveFileVersion->getCreatedTime();
        $driveFileCopyOrigin->copiedByPrincipalKey = $driveFileVersion->authorPrincipalKey;
        return $driveFileCopyOrigin;
    }

    /** Only the internal audience sees where a copy came from (a partner never sees connected drives) */
    protected function isOriginShown(): bool
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService->getCurrentAudience() === DriveSpace::AUDIENCE_INTERNAL;
    }
}
