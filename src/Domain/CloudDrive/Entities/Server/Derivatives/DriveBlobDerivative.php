<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Derivatives;

use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivative;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * A file made from a blob's content and stored next to it: the WebP pictures of a picture or of a PDF's first page
 * (THUMBNAIL 320 px, TILE 960 px, PREVIEW 2048 px on the long edge). It belongs to the content, not to a file: every file that shows the blob
 * shows its derivatives, and they go with the blob (purge, a blob that is no longer RELEASED). One row per blob, kind
 * and variant; the job of {@see DriveBlobDerivativesService} fills it. A failure caused by the file (it cannot be
 * decoded, too many pixels) is FAILED with its reason and never tried again; a failure of the environment (the store)
 * leaves the row PENDING for the maintenance. Service-internal: no client class.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['driveBlobId', 'kind', 'variant'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveBlobDerivative::class)]
class DriveBlobDerivative extends Entity
{
    use ChangeHistoryTrait, QueryOptionsTrait;

    public const string SERVICE_NAME = DriveBlobDerivativesService::class;

    /** @var string Waits for its job */
    public const string STATE_PENDING = 'PENDING';

    /** @var string A job makes it now */
    public const string STATE_RUNNING = 'RUNNING';

    /** @var string Stored, served */
    public const string STATE_READY = 'READY';

    /** @var string The file cannot give it (reason in `failureReasonCode`); never tried again */
    public const string STATE_FAILED = 'FAILED';

    /** @var string Nothing to make for this content (e.g. no renderer for it here) */
    public const string STATE_NOT_APPLICABLE = 'NOT_APPLICABLE';

    public const array STATES = [self::STATE_PENDING, self::STATE_RUNNING, self::STATE_READY, self::STATE_FAILED, self::STATE_NOT_APPLICABLE];

    /** @var string 320 px on the long edge: list rows, small tiles */
    public const string KIND_THUMBNAIL = 'THUMBNAIL';

    /** @var string 960 px on the long edge: the tiles of a grid */
    public const string KIND_TILE = 'TILE';

    /** @var string 2048 px on the long edge: the preview of one file */
    public const string KIND_PREVIEW = 'PREVIEW';

    /** @var string[] The kinds a picture gets */
    public const array PICTURE_KINDS = [self::KIND_THUMBNAIL, self::KIND_TILE, self::KIND_PREVIEW];

    /** @var string The variant of the picture kinds */
    public const string VARIANT_WEBP = 'webp';

    /** @var string The blob is too large to be read for a picture (`derivatives.maxSourceBytes`) */
    public const string FAILURE_SOURCE_TOO_LARGE = 'SOURCE_TOO_LARGE';

    /** @var string The picture has more pixels than `derivatives.maxSourcePixels` */
    public const string FAILURE_TOO_MANY_PIXELS = 'TOO_MANY_PIXELS';

    /** @var string The content is no picture the decoder reads (damaged, another format than its type says) */
    public const string FAILURE_UNDECODABLE = 'UNDECODABLE';

    /** @var string An SVG the sanitiser refuses or the renderer cannot draw */
    public const string FAILURE_SVG_REFUSED = 'SVG_REFUSED';

    /** @var string No renderer in this environment (SVG: rsvg-convert with prlimit; PDF: pdftoppm, in multi-tenant mode in a sandbox) */
    public const string FAILURE_RENDERER_UNAVAILABLE = 'RENDERER_UNAVAILABLE';

    /** @var string A PDF whose first page pdftoppm cannot draw (encrypted, damaged, not within `derivatives.pdfRenderTimeoutSeconds`) */
    public const string FAILURE_PDF_UNRENDERABLE = 'PDF_UNRENDERABLE';

    /** @var string The job ran out of attempts without an answer (the store kept failing) */
    public const string FAILURE_ATTEMPTS_EXHAUSTED = 'ATTEMPTS_EXHAUSTED';

    /**
     * @var string The process that made it died `derivatives.maxProcessDeaths` times on this file (a decoder crash, a
     * decoder time limit, the sandbox's or the container's memory): never tried again
     */
    public const string FAILURE_RENDER_PROCESS_DIED = 'RENDER_PROCESS_DIED';

    /** @var int The space of the blob */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $driveSpaceId = null;

    /** @var int The blob the derivative is made from */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $driveBlobId = null;

    /** @var string One of the KIND_* constants */
    #[NotNull]
    #[Length(max: 24)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $kind = null;

    /** @var string The form of the kind ({@see VARIANT_WEBP}) */
    #[NotNull]
    #[Length(max: 32)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $variant = self::VARIANT_WEBP;

    /** @var string One of {@see STATES} */
    #[NotNull]
    #[Length(max: 16)]
    public ?string $state = self::STATE_PENDING;

    /** @var string|null The stored type (`image/webp`) */
    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $contentType = null;

    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $byteSize = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $width = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $height = null;

    /** @var int|null Pages of a document's derivative (null for a picture) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $pageCount = null;

    /** @var string|null The object key: next to the blob's (`<blob key>.derivative.<kind>.<variant>`) */
    #[Length(max: 255)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $storageKey = null;

    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $sha256 = null;

    /** @var string|null A tiny picture as a `data:image/webp;base64,…` URL, shown while the thumbnail loads (THUMBNAIL only) */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_TEXT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $placeholder = null;

    /** @var int|null The generator that made it ({@see DriveBlobDerivativesService::GENERATOR_VERSION}) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $generatorVersion = null;

    /** @var int|null Higher first (a person's upload before a backfill) */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $priority = 0;

    /** @var int|null Jobs that started on it */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?int $attempts = 0;

    /** @var string|null Why it FAILED (one of the FAILURE_* constants) */
    #[Length(max: 64)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $failureReasonCode = null;

    /** @var string|null The failure for an operator (the decoder's message, cut) */
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_TEXT)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $failureDetail = null;

    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?DateTime $failedAt = null;

    public function isReady(): bool
    {
        return $this->state === self::STATE_READY && $this->storageKey !== null && $this->storageKey !== '';
    }
}
