<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Archives;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Repo\DB\Server\Archives\DBDriveArchive;
use DDD\Domain\CloudDrive\Services\Server\DriveArchivesService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * A prepared ZIP download (docs/api.md E5–E7, K18): what it holds was resolved and checked when it was prepared (the
 * caller's rights, released content only, the limits of `archives`), so the byte route streams the entries without a
 * list in its token. Bound to the host and the principal that prepared it; deleted by the maintenance after
 * `expiresAt`. Service-internal: no client class.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['expiresAt'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveArchive::class)]
class DriveArchive extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveArchivesService::class;

    /** @var int The space whose files the archive holds */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $driveSpaceId = null;

    /** @var string The host deployment that prepared it (`iss` of the context); only its credential reads it */
    #[NotNull]
    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $hostId = null;

    /** @var string The principal that prepared it (`system:<job>` for K18); only it asks for a delivery */
    #[NotNull]
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $principalKey = null;

    /** @var string|null For whom the principal acted */
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $onBehalfOfPrincipalKey = null;

    /** @var string The audience of the preparing context (INTERNAL, SHARED) */
    #[NotNull]
    #[Length(max: 16)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $audience = null;

    /** @var string The name of the ZIP file (`….zip`) */
    #[NotNull]
    #[Length(max: 255)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $fileName = null;

    /** @var string JSON list of {@see DriveArchiveEntry} ({@see DriveArchiveEntries::toStoredJson()}): the files (`p` path, `b` blob, `n` node, `s` size, `m` modified) and folders (`d`) */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_TEXT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $entries = null;

    /** @var string JSON list of {@see DriveArchiveSkippedItem}: what the archive leaves out and why */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_TEXT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $skippedItems = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $fileCount = 0;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $folderCount = 0;

    /** @var int|null The bytes of every file together (the ZIP is slightly larger) */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $totalBytes = 0;

    /** @var DateTime|null No delivery after this; the maintenance deletes the row */
    public ?DateTime $expiresAt = null;

    public function isExpired(): bool
    {
        return $this->expiresAt === null || $this->expiresAt->getTimestamp() < time();
    }
}
