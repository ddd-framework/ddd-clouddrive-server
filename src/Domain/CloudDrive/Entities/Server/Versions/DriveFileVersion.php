<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Versions;

use DDD\Domain\CloudDrive\Entities\Server\DriveServerEntityTrait;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion as ClientDriveFileVersion;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersion;
use DDD\Infrastructure\Traits\Serializer\Attributes\HideProperty;
use DDD\Presentation\Base\OpenApi\Attributes\Ignore;
use Symfony\Component\Validator\Constraints\Length;

/**
 * The server's binding of {@see ClientDriveFileVersion} to its database: every class attribute of the
 * client class is repeated here (PHP does not inherit attributes), only `LazyLoadRepo` differs. The container maps the
 * client class to this one (`config/services.yaml`), so `DriveFileVersion::newInstance()`, sets and relations give this class;
 * server code never uses `new`.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['driveNodeId', 'versionNumber'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'driveBlobId'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'trashedAt'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveFileVersion::class)]
class DriveFileVersion extends ClientDriveFileVersion
{
    use DriveServerEntityTrait;

    /** @var string|null The author (principal key, from the call context) */
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $authorPrincipalKey = null;

    /** @var string|null The operator behind an agent (principal key, from the call context) */
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $onBehalfOfPrincipalKey = null;

    #[DatabaseColumn(ignoreProperty: true)]
    #[HideProperty]
    #[Ignore]
    public ?int $authorAccountId = null;

    #[DatabaseColumn(ignoreProperty: true)]
    #[HideProperty]
    #[Ignore]
    public ?int $onBehalfOfAccountId = null;
}
