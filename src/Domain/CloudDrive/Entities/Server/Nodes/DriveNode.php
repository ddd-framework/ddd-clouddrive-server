<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\CloudDrive\Entities\Server\DriveServerEntityTrait;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode as ClientDriveNode;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNode;
use DDD\Infrastructure\Traits\Serializer\Attributes\HideProperty;
use DDD\Presentation\Base\OpenApi\Attributes\Ignore;
use DDD\Domain\Common\Entities\MediaItems\AIImageKind;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;

/**
 * The server's binding of {@see ClientDriveNode} to its database: every class attribute of the
 * client class is repeated here (PHP does not inherit attributes), only `LazyLoadRepo` differs. The container maps the
 * client class to this one (`config/services.yaml`), so `DriveNode::newInstance()`, sets and relations give this class;
 * server code never uses `new`.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['driveSpaceId', 'parentNodeId', 'nameSlot'], nullsNotDistinct: true)]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'nameFolded'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'trashedAt'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'expiresAt'])]
// the uploader filter of file lists and C18 (the creators of a space): server-only, the drive's tables live here
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'createdByPrincipalKey'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveNode::class)]
class DriveNode extends ClientDriveNode
{
    use DriveServerEntityTrait;

    /** @var string|null Who created the node (principal key) */
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $createdByPrincipalKey = null;

    /** @var string|null Who trashed the node (principal key) */
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $trashedByPrincipalKey = null;

    /** @var int|null The PREPARED transfer that holds this node until its finalize (docs/api.md 4.3: 409 NODE_LOCKED_BY_TRANSFER) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $lockedByDriveTransferId = null;

    /**
     * @var int|null The newest version's width in pixels, from its blob ({@see \DDD\Domain\CloudDrive\Entities\Server\Blobs\DriveBlob::$imageWidth});
     *     declared here as well until the server requires a client that carries it
     */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $imageWidth = null;

    /** @var int|null The newest version's height in pixels, from its blob */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $imageHeight = null;

    /** @var string|null The AI mark of the newest version's bytes (`AIImageKind::GENERATED` or `EDITED`), from its blob; null = none found or not read */
    #[Choice(choices: AIImageKind::ALL_KINDS)]
    #[Length(max: 16)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $aiImageKind = null;

    #[DatabaseColumn(ignoreProperty: true)]
    #[HideProperty]
    #[Ignore]
    public ?int $createdByAccountId = null;

    #[DatabaseColumn(ignoreProperty: true)]
    #[HideProperty]
    #[Ignore]
    public ?int $trashedByAccountId = null;

    public function isLockedByTransfer(): bool
    {
        return ($this->lockedByDriveTransferId ?? null) !== null;
    }
}
