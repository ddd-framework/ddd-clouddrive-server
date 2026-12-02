<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Activities;

use DDD\Domain\CloudDrive\Entities\Server\DriveServerEntityTrait;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Entities\Activities\DriveActivityEvent as ClientDriveActivityEvent;
use DDD\Domain\CloudDrive\Services\Server\DriveActivityEventsService;
use DDD\Domain\CloudDrive\Repo\DB\Server\Activities\DBDriveActivityEvent;
use DDD\Infrastructure\Traits\Serializer\Attributes\HideProperty;
use DDD\Presentation\Base\OpenApi\Attributes\Ignore;
use Symfony\Component\Validator\Constraints\Length;

/**
 * The server's binding of {@see ClientDriveActivityEvent} to its database: every class attribute of the
 * client class is repeated here (PHP does not inherit attributes), only `LazyLoadRepo` differs. The container maps the
 * client class to this one (`config/services.yaml`), so `DriveActivityEvent::newInstance()`, sets and relations give this class;
 * server code never uses `new`.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveNodeId', 'id'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveChangeEventId'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveActivityEvent::class)]
class DriveActivityEvent extends ClientDriveActivityEvent
{
    use DriveServerEntityTrait;

    /** The client names a service it does not ship; without one, `insert()` writes nothing and returns null */
    public const string SERVICE_NAME = DriveActivityEventsService::class;

    /** @var string|null Who acted (principal key) */
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $actorPrincipalKey = null;

    /** @var string|null The operator behind an agent (principal key) */
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $onBehalfOfPrincipalKey = null;

    #[DatabaseColumn(ignoreProperty: true)]
    #[HideProperty]
    #[Ignore]
    public ?int $actorAccountId = null;

    #[DatabaseColumn(ignoreProperty: true)]
    #[HideProperty]
    #[Ignore]
    public ?int $onBehalfOfAccountId = null;
}
