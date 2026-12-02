<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Changes;

use DDD\Domain\CloudDrive\Entities\Server\DriveServerEntityTrait;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEvent as ClientDriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEventPayload;
use DDD\Domain\CloudDrive\Repo\DB\Server\Changes\DBDriveChangeEvent;
use DDD\Infrastructure\Traits\Serializer\Attributes\HideProperty;
use DDD\Presentation\Base\OpenApi\Attributes\Ignore;
use Symfony\Component\Validator\Constraints\Length;

/**
 * The server's binding of {@see ClientDriveChangeEvent} to its database: every class attribute of the
 * client class is repeated here (PHP does not inherit attributes), only `LazyLoadRepo` differs. The container maps the
 * client class to this one (`config/services.yaml`), so `DriveChangeEvent::newInstance()`, sets and relations give this class;
 * server code never uses `new`.
 * Until the client carries them (pending client change, ServerEntityParityTest::PENDING_CLIENT_ATTRIBUTES), this class adds
 * the class attributes after the client's and the properties below.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'id'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveNodeId'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['txid', 'id'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'spaceSeq'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveChangeEvent::class)]
class DriveChangeEvent extends ClientDriveChangeEvent
{
    use DriveServerEntityTrait;

    /** @var string|null Who acted (principal key) */
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $actorPrincipalKey = null;

    /** @var int|null The space's gapless sequence number of this event, in commit order (docs/api.md 3.4) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $spaceSeq = null;

    /** @var string|null The id of the writing transaction (`pg_current_xact_id()`), the first half of the feed cursor */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?string $txid = null;

    /** @var DriveChangeEventPayload|null Only on TRANSFER_PREPARED and SPACE_ERASED */
    public ?DriveChangeEventPayload $payload = null;

    #[DatabaseColumn(ignoreProperty: true)]
    #[HideProperty]
    #[Ignore]
    public ?int $actorAccountId = null;
}
