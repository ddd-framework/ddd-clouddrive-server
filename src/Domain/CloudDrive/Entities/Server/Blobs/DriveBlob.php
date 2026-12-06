<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Blobs;

use DDD\Domain\CloudDrive\Entities\Server\DriveServerEntityTrait;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob as ClientDriveBlob;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlob;
use DDD\Domain\Common\Entities\MediaItems\AIImageKind;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Traits\Serializer\Attributes\HideProperty;
use DDD\Presentation\Base\OpenApi\Attributes\Ignore;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;

/**
 * The server's binding of {@see ClientDriveBlob} to its database: every class attribute of the
 * client class is repeated here (PHP does not inherit attributes), only `LazyLoadRepo` differs. The container maps the
 * client class to this one (`config/services.yaml`), so `DriveBlob::newInstance()`, sets and relations give this class;
 * server code never uses `new`. Two columns are the server's own: `uploadAttemptsSweepAfter`, `isScanSkipped`; the picture facts
 * (`imageWidth`, `imageHeight`, `aiImageKind`) are repeated from the client class.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['storageKey'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'sha256'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['state', 'expiresAt'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['driveSpaceId', 'idempotencyKey'])]
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_INDEX, indexColumns: ['uploadAttemptsSweepAfter'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveBlob::class)]
class DriveBlob extends ClientDriveBlob
{
    use DriveServerEntityTrait;

    /**
     * @var int|null Width in pixels of a released raster picture, measured by the ingest
     *     ({@see \DDD\Domain\CloudDrive\Services\Server\DriveBlobsService::measurePictureOfFile()}); null for other
     *     files, a picture that could not be measured, and blobs ingested before the drive measured pictures. Declared here as well until the
     *     server requires a client that carries it
     */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $imageWidth = null;

    /** @var int|null Height in pixels (see {@see $imageWidth}) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $imageHeight = null;

    /**
     * @var string|null The AI mark of a released picture up to {@see \DDD\Domain\CloudDrive\Services\Server\DriveBlobsService::PICTURE_AI_MARK_MAX_BYTES}
     *     (`AIImageKind::GENERATED` or `EDITED`); null = no mark, not read, or ingested before the drive read marks
     */
    #[Choice(choices: AIImageKind::ALL_KINDS)]
    #[Length(max: 16)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $aiImageKind = null;

    /**
     * @var bool|null true: the ingest released the blob WITHOUT a malware scan (a file of a system folder whose
     *     `systemFolders.<name>.scan` is false, e.g. `work/`); false: released after a scan; null: ingested before the
     *     drive recorded it (0.4.0 and older). A blob with true is never reused for another write by its SHA-256 and is
     *     scanned before a file on it leaves its system folder. Never answered.
     */
    #[HideProperty]
    #[Ignore]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?bool $isScanSkipped = null;

    /**
     * @var DateTime|null Set before every single-PUT attempt ({@see \DDD\Domain\CloudDrive\Services\Server\DriveBlobsService::writeUploadContent()}):
     * from this moment the maintenance deletes the attempt objects below the blob's attempt prefix that the row does not
     * point at, then clears it. Never answered.
     */
    #[HideProperty]
    #[Ignore]
    public ?DateTime $uploadAttemptsSweepAfter = null;
}
