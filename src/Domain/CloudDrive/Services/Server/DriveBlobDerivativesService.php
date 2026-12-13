<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentDelivery;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionSettings;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivatives;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivativesBackfill;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivativesMaintenance;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueSettings;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionRetries;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionRetry;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\MessageHandlers\DriveDeriveBlobMessage;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivative;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivativeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivatives;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineConnection;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;
use DDD\Infrastructure\Untrusted\SvgRasterizer;
use DDD\Infrastructure\Untrusted\UnsafeNameCharacters;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use DDD\Modules\CloudDriveServer\Exceptions\DriveDerivativeSourceException;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\CloudDrive\Entities\Server\Settings\DriveHealSettings;
use Imagick;
use InvalidArgumentException;
use Symfony\Component\Process\Exception\ProcessExceptionInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The derivatives of a blob ({@see DriveBlobDerivative}): the WebP pictures of a released picture (JPEG, PNG, GIF,
 * WebP, HEIC through the pinned decoder; SVG sanitised and drawn by rsvg-convert, never by ImageMagick) or of the first
 * page of a released PDF (drawn by poppler's pdftoppm as an isolated process, never by ImageMagick or Ghostscript; the
 * PNG it writes read by the pinned decoder), of the first page of a released Office document through its PDF rendition
 * (where the tenant has Office renditions on: {@see DriveOfficeRenditionsService}, the rendition made once and reused;
 * queued behind pictures and PDFs), and the EXCERPT of a released text, code, CSV or Markdown file (its first lines
 * as plain text, {@see buildExcerptOfText()}), made in a job
 * of the transport `drive_render` after the release ({@see requestDerivativesOfBlob()}), by the maintenance for
 * pictures released before ({@see runMaintenance()}), served by the delivery of a file for a kind
 * ({@see createDerivativeDelivery()}) and deleted with the blob ({@see deleteDerivativesOfBlob()}).
 *
 * A database without the table `DriveBlobDerivatives` works as before: nothing is requested, listed or served
 * ({@see isDerivativesTablePresent()}). Settings: `CloudDrive.Server.settings.derivatives`.
 *
 * @method DBDriveBlobDerivative getEntityRepoClassInstance()
 * @method DBDriveBlobDerivatives getEntitySetRepoClassInstance()
 */
class DriveBlobDerivativesService extends EntitiesService
{
    public const string DEFAULT_ENTITY_CLASS = DriveBlobDerivative::class;

    /** @var int Raised when the pictures are made differently (a maintenance may then make them again) */
    public const int GENERATOR_VERSION = 1;

    public const string CONTENT_TYPE_WEBP = 'image/webp';

    public const string SVG_CONTENT_TYPE = 'image/svg+xml';

    /** @var string[] The types whose released blobs get the picture kinds */
    public const array PICTURE_SOURCE_CONTENT_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/heic', 'image/heif', self::SVG_CONTENT_TYPE];

    public const string PDF_CONTENT_TYPE = 'application/pdf';

    /** @var string[] The types whose released blobs get the picture kinds from their first page */
    public const array PDF_SOURCE_CONTENT_TYPES = [self::PDF_CONTENT_TYPE];

    /** @var string[] Every type whose released blobs get the picture kinds without a conversion (pictures and PDFs) */
    public const array DERIVATIVE_SOURCE_CONTENT_TYPES = [...self::PICTURE_SOURCE_CONTENT_TYPES, ...self::PDF_SOURCE_CONTENT_TYPES];

    /**
     * @var string[] The Office types whose released blobs get the picture kinds from the first page of their PDF rendition
     * (docx, xlsx, pptx, odt, ods, odp: {@see DriveBlobsService::CONTAINER_CONTENT_TYPES_BY_EXTENSION}); the legacy binary
     * formats (doc, xls, ppt) have no rendition and no picture
     */
    public const array OFFICE_SOURCE_CONTENT_TYPES = [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation',
    ];

    /** @var string A source of the picture kinds: a picture ({@see PICTURE_SOURCE_CONTENT_TYPES}) */
    public const string SOURCE_FAMILY_PICTURE = 'PICTURE';

    /** @var string A source of the picture kinds from its first page: a PDF */
    public const string SOURCE_FAMILY_PDF = 'PDF';

    /** @var string A source of the picture kinds from the first page of its PDF rendition: an Office document */
    public const string SOURCE_FAMILY_OFFICE = 'OFFICE';

    /** @var string A source of the EXCERPT: a text, code, CSV or Markdown file ({@see isExcerptSourceContentType()}) */
    public const string SOURCE_FAMILY_TEXT = 'TEXT';

    /** @var string[] The source families in the order the backfill takes them (Office, the heaviest, last) */
    public const array SOURCE_FAMILIES = [self::SOURCE_FAMILY_PICTURE, self::SOURCE_FAMILY_PDF, self::SOURCE_FAMILY_TEXT, self::SOURCE_FAMILY_OFFICE];

    /**
     * @var int Default of `derivatives.office.queueDelaySeconds`: the job of an Office document waits this long in the
     * queue, so the pictures and PDFs released with it go first (the conversion is the heaviest step)
     */
    public const int DEFAULT_OFFICE_QUEUE_DELAY_SECONDS = 60;

    /** @var int An Office document's rows have this much less priority than a picture's (the maintenance sends them later) */
    public const int OFFICE_PRIORITY_OFFSET = 5;

    /** @var int Default of `derivatives.excerpt.maxLines` */
    public const int DEFAULT_EXCERPT_MAX_LINES = 8;

    /** @var int Default of `derivatives.excerpt.maxCharacters` */
    public const int DEFAULT_EXCERPT_MAX_CHARACTERS = 600;

    /** @var int The upper bounds of the two excerpt settings */
    public const int MAX_EXCERPT_LINES = 40;

    public const int MAX_EXCERPT_CHARACTERS = 4000;

    /** @var int Bytes read from the start of a text file for its excerpt (a ranged read) */
    public const int EXCERPT_SOURCE_BYTES = 16384;

    /** @var string The type an excerpt is recorded with */
    public const string EXCERPT_CONTENT_TYPE = 'text/plain';

    /** @var int Spaces a tab becomes in an excerpt */
    public const int EXCERPT_TAB_SPACES = 4;

    /** @var int Default of `derivatives.maxPdfSourceBytes`: a larger PDF is skipped (no derivative rows, no job) */
    public const int DEFAULT_MAX_PDF_SOURCE_BYTES = 512 * 1024 * 1024;

    /** @var int Default of `derivatives.pdfRenderTimeoutSeconds`: the seconds pdftoppm may draw page 1 */
    public const int DEFAULT_PDF_RENDER_TIMEOUT_SECONDS = 60;

    /** @var string The binary that draws a PDF's first page (poppler-utils) */
    public const string PDF_RENDER_BINARY = 'pdftoppm';

    /** @var string The PDF's name in the job's working directory (server-generated) */
    public const string PDF_SOURCE_FILE_NAME = 'source.pdf';

    /** @var string The rendered page's name root in the working directory (`-singlefile` adds `.png`) */
    public const string PDF_PAGE_FILE_ROOT = 'page';

    /** @var int Bytes of the rendered page's PNG read at most beyond 4 bytes per pixel of the PREVIEW square */
    public const int PDF_PAGE_PNG_EXTRA_BYTES = 1048576;

    /** @var array<string, array{longEdge: int, quality: int}> Defaults of `derivatives.kinds` */
    public const array DEFAULT_KIND_SETTINGS = [
        DriveBlobDerivative::KIND_THUMBNAIL => ['longEdge' => 320, 'quality' => 80],
        DriveBlobDerivative::KIND_TILE => ['longEdge' => 960, 'quality' => 82],
        DriveBlobDerivative::KIND_PREVIEW => ['longEdge' => 2048, 'quality' => 85],
    ];

    public const int DEFAULT_MAX_SOURCE_BYTES = 64 * 1024 * 1024;

    public const int DEFAULT_MAX_SOURCE_PIXELS = 50000000;

    /**
     * @var int Default of `derivatives.maxJpegSourcePixels`: the cap of a JPEG decoded shrunk on load (libjpeg decodes it
     * at 1/2 to 1/8, so its cost follows the reduced size: 200 MP phone modes and 61 MP cameras get previews)
     */
    public const int DEFAULT_MAX_JPEG_SOURCE_PIXELS = 200000000;

    public const int DEFAULT_URL_WINDOW_SECONDS = 3600;

    public const int DEFAULT_BACKFILL_RATE_PER_MINUTE = 20;

    public const int DEFAULT_PENDING_RESEND_SECONDS = 900;

    public const int DEFAULT_MAX_ATTEMPTS = 5;

    /**
     * @var int Default of `derivatives.maxProcessDeaths`: a derivative whose job took its consumer down this often is
     * FAILED `RENDER_PROCESS_DIED` (never more than `queue.maxDeathsPerJob` − 1: the job must reach its handler once more)
     */
    public const int DEFAULT_MAX_PROCESS_DEATHS = 2;

    /**
     * @var string How a PENDING or RUNNING row keeps the deaths of its render processes (`failureDetail`
     * `process deaths: <n>`, no schema step): counted when a stale RUNNING row is found, read by
     * {@see countProcessDeathsOfDetail()}
     */
    public const string PROCESS_DEATHS_DETAIL_PREFIX = 'process deaths: ';

    /**
     * @var int A PENDING row whose render process died waits this long before the maintenance sends a new job: the dead
     * job's own queue row comes back first (after `redeliver_timeout` 3600 s, behind fresh rows for at most
     * {@see DriveDoctrineConnection::REDELIVERY_DEFERRAL_SECONDS}), and a death of that redelivery never counts again
     * towards the tenant's quarantine; a new job's would
     */
    public const int PROCESS_DEATH_RESEND_SECONDS = 3600 + DriveDoctrineConnection::REDELIVERY_DEFERRAL_SECONDS;

    /** @var int ImageMagick threads of a picture's decode and scaling (a CPU-starved pod gains nothing from more) */
    public const int RENDER_THREAD_LIMIT = 1;

    /** @var int The minutes between two maintenance runs (the loop's 900 s): the backfill sends ratePerMinute times this */
    public const int MAINTENANCE_INTERVAL_MINUTES = 15;

    /**
     * @var int A RUNNING row older than this lost its job (a killed worker: one process death) and goes back to PENDING;
     * far above any handle deadline, so a row a live job holds is never taken
     */
    public const int RUNNING_STALE_SECONDS = 1800;

    /** @var int Priority of a derivative requested by a release (a person waits) */
    public const int PRIORITY_RELEASE = 10;

    /** @var int Priority of a derivative requested by the backfill */
    public const int PRIORITY_BACKFILL = 0;

    /** @var int The long edge of the placeholder picture */
    public const int PLACEHOLDER_EDGE_PIXELS = 16;

    public const int PLACEHOLDER_QUALITY = 40;

    /** @var int A larger placeholder is not stored */
    public const int PLACEHOLDER_MAX_BYTES = 2048;

    public const int MAX_FAILURE_DETAIL_LENGTH = 1000;

    /** @var int The SVG is drawn this large (or the renderer's own limit) before it is scaled down */
    public const int SVG_RENDER_EDGE_PIXELS = 2048;

    /** @var int Rows of a maintenance query */
    public const int MAINTENANCE_BATCH_ROWS = 500;

    /** `derivatives.enabled` (default on) */
    public function isEnabled(): bool
    {
        return (bool)(DriveServerSettings::get('settings.derivatives.enabled') ?? true);
    }

    /**
     * Whether the database has the table: a database whose schema step has not run yet works as before (code before
     * schema); asked again on every call (one catalog lookup), never cached across scopes
     */
    public function isDerivativesTablePresent(): bool
    {
        try {
            return (bool)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
                'SELECT pg_catalog.to_regclass(?) IS NOT NULL',
                ['"' . DBDriveBlobDerivativeModel::getTableName() . '"']
            );
        } catch (Throwable) {
            return false;
        }
    }

    /** Whether derivatives are made and served here: on, and the table exists */
    public function isAvailable(): bool
    {
        return $this->isEnabled() && $this->isDerivativesTablePresent();
    }

    /** Whether a released blob of this type gets the picture kinds */
    public static function isPictureSourceContentType(?string $contentType): bool
    {
        return in_array(UntrustedContentHeaders::normalizeContentType($contentType), self::PICTURE_SOURCE_CONTENT_TYPES, true);
    }

    /** Whether a released blob of this type gets the picture kinds from its first page (a PDF) */
    public static function isPdfSourceContentType(?string $contentType): bool
    {
        return in_array(UntrustedContentHeaders::normalizeContentType($contentType), self::PDF_SOURCE_CONTENT_TYPES, true);
    }

    /** Whether a released blob of this type gets the picture kinds from its PDF rendition (an Office document) */
    public static function isOfficeSourceContentType(?string $contentType): bool
    {
        return in_array(UntrustedContentHeaders::normalizeContentType($contentType), self::OFFICE_SOURCE_CONTENT_TYPES, true);
    }

    /**
     * Whether a released blob of this type gets an EXCERPT: a passive `text/*` type (plain text, Markdown, CSV, code; never
     * HTML, XML, JavaScript or another active type) or a type the drive serves as text (JSON, YAML)
     */
    public static function isExcerptSourceContentType(?string $contentType): bool
    {
        return DriveBlobsService::isPassiveTextContentType($contentType) || DriveBlobsService::isServedAsTextContentType($contentType);
    }

    /**
     * Whether a released blob of this type may get derivatives at all (a picture, a PDF, an Office document, a text
     * file); the limits and switches of {@see findSourceFamilyOfBlob()} still apply
     */
    public static function isDerivativeSourceContentType(?string $contentType): bool
    {
        return in_array(UntrustedContentHeaders::normalizeContentType($contentType), self::DERIVATIVE_SOURCE_CONTENT_TYPES, true)
            || static::isOfficeSourceContentType($contentType)
            || static::isExcerptSourceContentType($contentType);
    }

    /**
     * Whether a blob is a source of derivatives: a picture (an oversized one gets FAILED rows, as before), a PDF
     * within `derivatives.maxPdfSourceBytes` (a larger PDF is skipped: no rows, no job, no preview fields), an Office
     * document where Office previews are on ({@see isOfficePreviewEnabled()}) within `officeRenditions.maxSourceBytes`,
     * or a text file (its EXCERPT)
     */
    public function isDerivativeSourceBlob(DriveBlob $driveBlob): bool
    {
        return $this->findSourceFamilyOfBlob($driveBlob) !== null;
    }

    /** The source family of a blob ({@see SOURCE_FAMILIES}); null when it gets no derivatives (here, now) */
    public function findSourceFamilyOfBlob(DriveBlob $driveBlob): ?string
    {
        if (static::isPictureSourceContentType($driveBlob->contentType)) {
            return self::SOURCE_FAMILY_PICTURE;
        }
        if (static::isPdfSourceContentType($driveBlob->contentType)) {
            return (int)$driveBlob->sizeBytes <= $this->getMaxPdfSourceBytes() ? self::SOURCE_FAMILY_PDF : null;
        }
        if (static::isOfficeSourceContentType($driveBlob->contentType)) {
            return $this->isOfficePreviewEnabled() && (int)$driveBlob->sizeBytes <= $this->getMaxOfficeSourceBytes() ? self::SOURCE_FAMILY_OFFICE : null;
        }
        return static::isExcerptSourceContentType($driveBlob->contentType) ? self::SOURCE_FAMILY_TEXT : null;
    }

    /** @return string[] The kinds a source family gets: the EXCERPT for a text file, the picture kinds for every other */
    public static function findKindsOfSourceFamily(string $sourceFamily): array
    {
        return $sourceFamily === self::SOURCE_FAMILY_TEXT ? [DriveBlobDerivative::KIND_EXCERPT] : DriveBlobDerivative::PICTURE_KINDS;
    }

    /**
     * Whether Office documents get the pictures of their first page here: Office renditions are on for the tenant
     * (`officeRenditions.enabled`, off by default; off too while the converter sandbox cannot run in multi-tenant
     * mode) and `derivatives.office.enabled` (default on; a tenant can only switch it off) keeps the conversion at
     * upload
     */
    public function isOfficePreviewEnabled(): bool
    {
        return $this->isOfficePreviewSwitchedOn() && $this->getDriveOfficeRenditionsService()->getSettings()->enabled;
    }

    /**
     * Why a backfill leaves Office documents out, null when it requests them: only the tenant's switches count
     * (`officeRenditions.enabled`, `derivatives.office.enabled`). Whether the converter sandbox runs is decided where
     * the job runs (the `drive_render` consumer), not in the process that requests the backfill: a maintenance pod
     * without the sandbox's runtime requests the jobs all the same, and a consumer whose sandbox cannot run ends them
     * NOT_APPLICABLE `OFFICE_RENDITIONS_OFF`, which a later backfill requests again.
     */
    public function findOfficeBackfillSkippedReason(): ?string
    {
        if (!$this->isOfficePreviewSwitchedOn()) {
            return 'derivatives.office.enabled is false for this tenant: Office documents get no picture';
        }
        if (!DriveOfficeRenditionSettings::fromConfig()->enabled) {
            return 'officeRenditions.enabled is off for this tenant: Office documents get no picture';
        }
        return null;
    }

    /** `derivatives.office.enabled` (default on): the conversion at upload, where Office renditions are on */
    public function isOfficePreviewSwitchedOn(): bool
    {
        return (bool)(DriveServerSettings::get('settings.derivatives.office.enabled') ?? true);
    }

    /** The largest Office document converted for its picture: the rendition's `officeRenditions.maxSourceBytes` */
    public function getMaxOfficeSourceBytes(): int
    {
        return $this->getDriveOfficeRenditionsService()->getSettings()->maxSourceBytes;
    }

    /** `derivatives.office.queueDelaySeconds` (60): the wait of an Office document's job behind the pictures (0 to 3600) */
    public function getOfficeQueueDelaySeconds(): int
    {
        return min(3600, max(0, (int)(DriveServerSettings::get('settings.derivatives.office.queueDelaySeconds') ?? self::DEFAULT_OFFICE_QUEUE_DELAY_SECONDS)));
    }

    /** `derivatives.excerpt.maxLines` (8, at most {@see MAX_EXCERPT_LINES}) */
    public function getExcerptMaxLines(): int
    {
        return min(self::MAX_EXCERPT_LINES, max(1, (int)(DriveServerSettings::get('settings.derivatives.excerpt.maxLines') ?? self::DEFAULT_EXCERPT_MAX_LINES)));
    }

    /** `derivatives.excerpt.maxCharacters` (600, at most {@see MAX_EXCERPT_CHARACTERS}) */
    public function getExcerptMaxCharacters(): int
    {
        return min(self::MAX_EXCERPT_CHARACTERS, max(20, (int)(DriveServerSettings::get('settings.derivatives.excerpt.maxCharacters') ?? self::DEFAULT_EXCERPT_MAX_CHARACTERS)));
    }

    /** `<blob key>.derivative.<kind>.<variant>`: next to the blob, deleted with it */
    public static function buildStorageKey(string $blobStorageKey, string $kind, string $variant = DriveBlobDerivative::VARIANT_WEBP): string
    {
        return $blobStorageKey . '.derivative.' . strtolower($kind) . '.' . $variant;
    }

    /** @return string[] The keys of every picture derivative a blob may have */
    public static function buildStorageKeysOfBlob(string $blobStorageKey): array
    {
        $storageKeys = [];
        foreach (DriveBlobDerivative::PICTURE_KINDS as $kind) {
            $storageKeys[] = static::buildStorageKey($blobStorageKey, $kind);
        }
        return $storageKeys;
    }

    /** The long edge of a kind (`derivatives.kinds.<KIND>.longEdge`) */
    public function getLongEdgeOfKind(string $kind): int
    {
        $longEdge = DriveServerSettings::get('settings.derivatives.kinds.' . $kind . '.longEdge');
        return max(16, (int)($longEdge ?? self::DEFAULT_KIND_SETTINGS[$kind]['longEdge'] ?? 320));
    }

    /** The WebP quality of a kind (`derivatives.kinds.<KIND>.quality`) */
    public function getQualityOfKind(string $kind): int
    {
        $quality = DriveServerSettings::get('settings.derivatives.kinds.' . $kind . '.quality');
        return min(100, max(1, (int)($quality ?? self::DEFAULT_KIND_SETTINGS[$kind]['quality'] ?? 80)));
    }

    public function getMaxSourceBytes(): int
    {
        return (int)(DriveServerSettings::get('settings.derivatives.maxSourceBytes') ?? self::DEFAULT_MAX_SOURCE_BYTES);
    }

    /**
     * `derivatives.maxPdfSourceBytes` (512 MiB): the largest PDF that gets a preview, never more than the configured
     * local scratch (`ingest.localScratchBytes`): the PDF is read whole into it before page 1 is drawn
     */
    public function getMaxPdfSourceBytes(): int
    {
        $maxPdfSourceBytes = (int)(DriveServerSettings::get('settings.derivatives.maxPdfSourceBytes') ?? self::DEFAULT_MAX_PDF_SOURCE_BYTES);
        $configuredScratchBytes = $this->getDriveBlobsService()->findConfiguredScratchBytes();
        return $configuredScratchBytes !== null ? min($maxPdfSourceBytes, $configuredScratchBytes) : $maxPdfSourceBytes;
    }

    /** `derivatives.pdfRenderTimeoutSeconds` (60): the seconds pdftoppm may draw page 1 (at least 1) */
    public function getPdfRenderTimeoutSeconds(): int
    {
        return max(1, (int)(DriveServerSettings::get('settings.derivatives.pdfRenderTimeoutSeconds') ?? self::DEFAULT_PDF_RENDER_TIMEOUT_SECONDS));
    }

    /**
     * `derivatives.maxProcessDeaths` (2): how often the job of a picture may take its consumer down before the picture's
     * derivatives are FAILED `RENDER_PROCESS_DIED`; at least 1, at most `queue.maxDeathsPerJob` − 1
     */
    public function getMaxProcessDeaths(): int
    {
        $maxProcessDeaths = (int)(DriveServerSettings::get('settings.derivatives.maxProcessDeaths') ?? self::DEFAULT_MAX_PROCESS_DEATHS);
        return max(1, min($maxProcessDeaths, DriveQueueSettings::fromConfig()->maxDeathsPerJob - 1));
    }

    /** The long edge of the largest picture kind (PREVIEW): a picture is decoded and scaled once to it */
    public function getLargestKindLongEdge(): int
    {
        $largestLongEdge = 16;
        foreach (DriveBlobDerivative::PICTURE_KINDS as $kind) {
            $largestLongEdge = max($largestLongEdge, $this->getLongEdgeOfKind($kind));
        }
        return $largestLongEdge;
    }

    public function getMaxSourcePixels(): int
    {
        return (int)(DriveServerSettings::get('settings.derivatives.maxSourcePixels') ?? self::DEFAULT_MAX_SOURCE_PIXELS);
    }

    /**
     * `derivatives.maxJpegSourcePixels` (200 M): the cap of a JPEG that is decoded shrunk on load (a long edge of at
     * least twice the PREVIEW edge); never below `maxSourcePixels`. Other formats and smaller JPEGs keep `maxSourcePixels`.
     */
    public function getMaxJpegSourcePixels(): int
    {
        return max($this->getMaxSourcePixels(), (int)(DriveServerSettings::get('settings.derivatives.maxJpegSourcePixels') ?? self::DEFAULT_MAX_JPEG_SOURCE_PIXELS));
    }

    /**
     * The process deaths a row's `failureDetail` records ({@see PROCESS_DEATHS_DETAIL_PREFIX}); 0 for any other text
     * (a row of an older release counts from 0)
     */
    public static function countProcessDeathsOfDetail(?string $failureDetail): int
    {
        if ($failureDetail === null || !str_starts_with($failureDetail, self::PROCESS_DEATHS_DETAIL_PREFIX)) {
            return 0;
        }
        // the maintenance's retry count may follow the deaths (` (maintenance retry 2)`)
        $deathsText = (string)preg_replace('/ \\(' . DriveBlobDerivative::MAINTENANCE_RETRY_DETAIL_PREFIX . '[0-9]{1,4}\\)$/', '', substr($failureDetail, strlen(self::PROCESS_DEATHS_DETAIL_PREFIX)));
        return ctype_digit($deathsText) ? (int)$deathsText : 0;
    }

    /** `derivatives.urlWindowSeconds`: the longest a browser may keep a derivative (1 h at most) */
    public function getUrlWindowSeconds(): int
    {
        return min(3600, max(60, (int)(DriveServerSettings::get('settings.derivatives.urlWindowSeconds') ?? self::DEFAULT_URL_WINDOW_SECONDS)));
    }

    /**
     * After a blob's release: PENDING rows of its kinds and one job, for a released picture, PDF, Office document or text
     * file whose rows do not exist yet. Nothing when derivatives are off, the table is missing, the blob is no source
     * within its limits and switches ({@see findSourceFamilyOfBlob()}), or this environment may not write derived
     * objects. An Office document's rows get {@see OFFICE_PRIORITY_OFFSET} less priority and its job waits
     * `derivatives.office.queueDelaySeconds` in the queue, so the pictures and PDFs of the same upload go first. Never
     * throws (a failure is logged; the maintenance sends it later). Answers whether a job was sent.
     */
    public function requestDerivativesOfBlob(DriveBlob $driveBlob, int $priority = self::PRIORITY_RELEASE): bool
    {
        try {
            if ($driveBlob->state !== DriveBlob::STATE_RELEASED || !$this->isAvailable() || !$this->getDriveBlobsService()->isDerivedObjectWriteAllowed()) {
                return false;
            }
            $sourceFamily = $this->findSourceFamilyOfBlob($driveBlob);
            if ($sourceFamily === null) {
                return false;
            }
            $isOffice = $sourceFamily === self::SOURCE_FAMILY_OFFICE;
            $createdRows = $this->createPendingRowsOfBlob(
                (int)$driveBlob->id,
                (int)$driveBlob->driveSpaceId,
                $isOffice ? $priority - self::OFFICE_PRIORITY_OFFSET : $priority,
                static::findKindsOfSourceFamily($sourceFamily)
            );
            if ($createdRows === 0) {
                return false;
            }
            $this->dispatchDerivationOfBlob((int)$driveBlob->id, $isOffice ? $this->getOfficeQueueDelaySeconds() : 0);
            return true;
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] derivatives of a blob could not be requested', [
                'driveBlobId' => (int)($driveBlob->id ?? 0),
                'error' => mb_substr($throwable->getMessage(), 0, 500),
            ]);
            return false;
        }
    }

    /**
     * The PENDING rows of the given kinds (the picture kinds by default) a blob does not have yet; answers how many were
     * created
     *
     * @param string[] $kinds
     */
    protected function createPendingRowsOfBlob(int $driveBlobId, int $driveSpaceId, int $priority, array $kinds = DriveBlobDerivative::PICTURE_KINDS): int
    {
        $values = [];
        $parameters = [];
        foreach ($kinds as $kind) {
            $values[] = '(?, ?, ?, ?, ?, ?, 0, NOW(), NOW())';
            array_push($parameters, $driveSpaceId, $driveBlobId, $kind, DriveBlobDerivative::findVariantOfKind($kind), DriveBlobDerivative::STATE_PENDING, $priority);
        }
        if ($values === []) {
            return 0;
        }
        return (int)EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'INSERT INTO "' . DBDriveBlobDerivativeModel::getTableName() . '" ("driveSpaceId", "driveBlobId", "kind", "variant", "state", "priority", "attempts", "created", "updated")
             VALUES ' . implode(', ', $values) . '
             ON CONFLICT ("driveBlobId", "kind", "variant") DO NOTHING',
            $parameters
        );
    }

    /** Sends the job of a blob's derivatives (transport `drive_render`), after `$delaySeconds` in the queue */
    public function dispatchDerivationOfBlob(int $driveBlobId, int $delaySeconds = 0): void
    {
        (new DriveDeriveBlobMessage($driveBlobId))->dispatch($delaySeconds > 0 ? [new DelayStamp($delaySeconds * 1000)] : []);
    }

    /**
     * The job: makes the PENDING derivatives of a blob. Claims them (RUNNING, one more attempt), reads the blob once
     * into a local file and makes every claimed kind from one decode. A failure caused by the file is FAILED with its
     * reason (never tried again); a failure of the environment (store, scratch) leaves the rows PENDING for the
     * maintenance. A blob that is gone or no longer released loses its derivatives.
     */
    public function deriveBlob(int $driveBlobId): void
    {
        if (!$this->isAvailable() || !$this->getDriveBlobsService()->isDerivedObjectWriteAllowed()) {
            return;
        }
        $driveBlob = $this->getDriveBlobsService()->find($driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob || $driveBlob->state !== DriveBlob::STATE_RELEASED) {
            $this->deleteDerivativesOfBlob($driveBlobId, $driveBlob instanceof DriveBlob ? (string)$driveBlob->storageKey : null);
            return;
        }
        // rows a dead process left RUNNING (stale: no live job holds one) count one death each and are taken over, or
        // FAILED at derivatives.maxProcessDeaths (a poison picture ends here, never in another death)
        $takenOverKinds = [];
        foreach ($this->recordDeathsOfStaleRunningRows($driveBlobId, DriveBlobDerivative::STATE_RUNNING)->getElements() as $driveBlobDerivative) {
            if ($driveBlobDerivative->state === DriveBlobDerivative::STATE_RUNNING) {
                $takenOverKinds[] = (string)$driveBlobDerivative->kind;
            }
        }
        $claimedKinds = array_values(array_intersect(DriveBlobDerivative::JOB_KINDS, [...$takenOverKinds, ...$this->claimPendingKindsOfBlob($driveBlobId)]));
        if ($claimedKinds === []) {
            return;
        }
        try {
            $this->deriveClaimedKindsOfBlob($driveBlob, $claimedKinds);
        } catch (DriveDerivativeSourceException $driveDerivativeSourceException) {
            $this->markKindsFailed($driveBlobId, $claimedKinds, $driveDerivativeSourceException->failureReasonCode, $driveDerivativeSourceException->getMessage(), $driveDerivativeSourceException->isNotApplicable);
        } catch (Throwable $throwable) {
            // the environment (store, scratch, memory): PENDING again, the maintenance sends it later
            $this->markKindsPending($driveBlobId, $claimedKinds);
            throw $throwable;
        }
    }

    /**
     * @return string[] The kinds this job claimed (PENDING → RUNNING, one attempt more)
     */
    protected function claimPendingKindsOfBlob(int $driveBlobId): array
    {
        $claimedRows = EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn(
            'UPDATE "' . DBDriveBlobDerivativeModel::getTableName() . '" SET "state" = ?, "attempts" = "attempts" + 1, "updated" = NOW()
             WHERE "driveBlobId" = ? AND "variant" IN (' . static::buildPlaceholders(DriveBlobDerivative::JOB_VARIANTS) . ') AND "state" = ? RETURNING "kind"',
            [DriveBlobDerivative::STATE_RUNNING, $driveBlobId, ...DriveBlobDerivative::JOB_VARIANTS, DriveBlobDerivative::STATE_PENDING]
        );
        return array_values(array_intersect(DriveBlobDerivative::JOB_KINDS, array_map('strval', $claimedRows)));
    }

    /**
     * Records one process death on each RUNNING row older than {@see RUNNING_STALE_SECONDS} (its job's process died: no
     * live job holds a row that long), of one blob or of all: a row at `derivatives.maxProcessDeaths` deaths is FAILED
     * `RENDER_PROCESS_DIED` (released, never tried again; a warning logged), any other goes to `$stateAfterDeath` with
     * its deaths in `failureDetail` ({@see PROCESS_DEATHS_DETAIL_PREFIX}): RUNNING (taken over by the job in hand, one
     * attempt more) or PENDING (the maintenance). One statement, so each death counts once whichever path sees it.
     *
     * @return DriveBlobDerivatives the rows changed: `id`, `driveBlobId`, `kind`, `state` after the death, `failureDetail`
     */
    protected function recordDeathsOfStaleRunningRows(?int $driveBlobId, string $stateAfterDeath): DriveBlobDerivatives
    {
        $tableName = DBDriveBlobDerivativeModel::getTableName();
        $maxProcessDeaths = $this->getMaxProcessDeaths();
        $deathsExpression = 'COALESCE(CAST(substring(d."failureDetail" COLLATE "C" from \'^' . self::PROCESS_DEATHS_DETAIL_PREFIX . '([0-9]{1,9})( \\(' . DriveBlobDerivative::MAINTENANCE_RETRY_DETAIL_PREFIX . '[0-9]{1,4}\\))?$\') AS integer), 0) + 1';
        // the maintenance's retry count of the row ({@see retryExhaustedDerivatives()}) stays behind the deaths
        $retryMarkerExpression = 'COALESCE(\' (\' || substring(t."failureDetail" COLLATE "C" from \'' . DriveBlobDerivative::MAINTENANCE_RETRY_DETAIL_PREFIX . '[0-9]{1,4}\') || \')\', \'\')';
        $rows = EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'WITH "stale" AS (
                SELECT d."id", ' . $deathsExpression . ' AS "deaths" FROM "' . $tableName . '" d
                WHERE d."state" = ? AND d."variant" IN (' . static::buildPlaceholders(DriveBlobDerivative::JOB_VARIANTS) . ') AND d."updated" < NOW() - make_interval(secs => ?)' . ($driveBlobId !== null ? ' AND d."driveBlobId" = ?' : '') . '
                ORDER BY d."id" LIMIT ' . self::MAINTENANCE_BATCH_ROWS . ' FOR UPDATE SKIP LOCKED
             )
             UPDATE "' . $tableName . '" t SET
                "state" = CASE WHEN "stale"."deaths" >= CAST(? AS integer) THEN CAST(? AS varchar) ELSE CAST(? AS varchar) END,
                "failureReasonCode" = CASE WHEN "stale"."deaths" >= CAST(? AS integer) THEN CAST(? AS varchar) ELSE NULL END,
                "failureDetail" = CASE WHEN "stale"."deaths" >= CAST(? AS integer)
                    THEN \'the render process died \' || "stale"."deaths" || \' times on this file (see the supervisor\'\'s death log line)\'
                    ELSE CAST(? AS varchar) || "stale"."deaths" || ' . $retryMarkerExpression . ' END,
                "failedAt" = CASE WHEN "stale"."deaths" >= CAST(? AS integer) THEN NOW() ELSE NULL END,
                "generatorVersion" = CASE WHEN "stale"."deaths" >= CAST(? AS integer) THEN CAST(? AS integer) ELSE t."generatorVersion" END,
                "attempts" = t."attempts" + CASE WHEN "stale"."deaths" < CAST(? AS integer) AND CAST(? AS varchar) = CAST(? AS varchar) THEN 1 ELSE 0 END,
                "updated" = NOW()
             FROM "stale" WHERE t."id" = "stale"."id" AND t."state" = ?
             RETURNING t."id", t."driveBlobId", t."kind", t."state", t."failureDetail"',
            [
                DriveBlobDerivative::STATE_RUNNING, ...DriveBlobDerivative::JOB_VARIANTS, self::RUNNING_STALE_SECONDS, ...($driveBlobId !== null ? [$driveBlobId] : []),
                $maxProcessDeaths, DriveBlobDerivative::STATE_FAILED, $stateAfterDeath,
                $maxProcessDeaths, DriveBlobDerivative::FAILURE_RENDER_PROCESS_DIED,
                $maxProcessDeaths, self::PROCESS_DEATHS_DETAIL_PREFIX,
                $maxProcessDeaths,
                $maxProcessDeaths, self::GENERATOR_VERSION,
                $maxProcessDeaths, $stateAfterDeath, DriveBlobDerivative::STATE_RUNNING,
                DriveBlobDerivative::STATE_RUNNING,
            ]
        );
        $driveBlobDerivatives = new DriveBlobDerivatives();
        foreach ($rows as $row) {
            $driveBlobDerivative = new DriveBlobDerivative();
            $driveBlobDerivative->id = (int)$row['id'];
            $driveBlobDerivative->driveBlobId = (int)$row['driveBlobId'];
            $driveBlobDerivative->kind = (string)$row['kind'];
            $driveBlobDerivative->state = (string)$row['state'];
            $driveBlobDerivative->failureDetail = $row['failureDetail'] !== null ? (string)$row['failureDetail'] : null;
            $driveBlobDerivatives->add($driveBlobDerivative);
            if ($driveBlobDerivative->state === DriveBlobDerivative::STATE_FAILED) {
                DDDService::instance()->getLogger()->warning('[CloudDrive] preview of a blob FAILED: its render process died repeatedly', [
                    'driveBlobId' => $driveBlobDerivative->driveBlobId,
                    'kind' => $driveBlobDerivative->kind,
                    'deaths' => $maxProcessDeaths,
                    'failureReasonCode' => DriveBlobDerivative::FAILURE_RENDER_PROCESS_DIED,
                ]);
            }
        }
        return $driveBlobDerivatives;
    }

    /**
     * Reads the blob into a local file (reserved against the pod's scratch), decodes it once and stores every claimed
     * kind.
     *
     * @param string[] $claimedKinds
     * @throws DriveDerivativeSourceException the file cannot give a picture
     * @throws InternalErrorException the store or the scratch failed
     */
    protected function deriveClaimedKindsOfBlob(DriveBlob $driveBlob, array $claimedKinds): void
    {
        if (in_array(DriveBlobDerivative::KIND_EXCERPT, $claimedKinds, true)) {
            $this->deriveExcerptOfBlob($driveBlob);
        }
        $claimedKinds = array_values(array_intersect(DriveBlobDerivative::PICTURE_KINDS, $claimedKinds));
        if ($claimedKinds === []) {
            return;
        }
        if (static::isPdfSourceContentType($driveBlob->contentType)) {
            $this->deriveClaimedKindsOfPdfBlob($driveBlob, $claimedKinds);
            return;
        }
        if (static::isOfficeSourceContentType($driveBlob->contentType)) {
            $this->deriveClaimedKindsOfOfficeBlob($driveBlob, $claimedKinds);
            return;
        }
        $sizeBytes = (int)$driveBlob->sizeBytes;
        if ($sizeBytes > $this->getMaxSourceBytes()) {
            throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_SOURCE_TOO_LARGE, sprintf('%d bytes, at most %d are read for a picture', $sizeBytes, $this->getMaxSourceBytes()));
        }
        $isSvg = UntrustedContentHeaders::normalizeContentType($driveBlob->contentType) === self::SVG_CONTENT_TYPE;
        if ($isSvg && SvgRasterizer::findUnavailabilityReason() !== null) {
            throw DriveDerivativeSourceException::notApplicable(DriveBlobDerivative::FAILURE_RENDERER_UNAVAILABLE, (string)SvgRasterizer::findUnavailabilityReason());
        }
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveBlobsService = $this->getDriveBlobsService();
        if (!$driveTenantContextService->reserveScratchBytes($sizeBytes, $driveBlobsService->findConfiguredScratchBytes() ?? PHP_INT_MAX)) {
            throw new InternalErrorException(sprintf('Drive blob %d: no local room for its picture now.', (int)$driveBlob->id));
        }
        $sourceFilePath = $driveTenantContextService->createTemporaryFile('drive-derive-');
        try {
            if (!is_string($sourceFilePath)) {
                throw new InternalErrorException('No temporary file for a picture.');
            }
            $copiedBytes = DriveBlobsService::copyObjectToFileUpTo($driveBlobsService->getObjectStorage(), (string)$driveBlob->storageKey, $sourceFilePath, $sizeBytes);
            if ($copiedBytes !== $sizeBytes) {
                throw new InternalErrorException(sprintf('Drive blob %d: the store delivered %s of %d bytes.', (int)$driveBlob->id, $copiedBytes === null ? 'none' : (string)$copiedBytes, $sizeBytes));
            }
            $imagick = $isSvg ? $this->decodeSvgFile($sourceFilePath) : $this->decodeRasterFile($sourceFilePath);
            try {
                $this->storeKindsOfPicture($driveBlob, $imagick, $claimedKinds);
            } finally {
                $imagick->clear();
            }
        } finally {
            if (is_string($sourceFilePath)) {
                @unlink($sourceFilePath);
            }
            $driveTenantContextService->releaseScratchBytes();
        }
    }

    /**
     * A PDF's kinds from its first page: the PDF is read into a private working directory (reserved against the pod's
     * scratch), page 1 drawn by pdftoppm as a PNG of the PREVIEW edge ({@see renderFirstPdfPage()}), the PNG decoded
     * by the pinned decoder under a pixel cap, every claimed kind stored from it. A PDF that cannot be drawn (encrypted,
     * damaged, too slow) is FAILED; no pdftoppm, or no sandbox in multi-tenant mode, is NOT_APPLICABLE.
     *
     * @param string[] $claimedKinds
     * @throws DriveDerivativeSourceException the PDF cannot give a picture
     * @throws InternalErrorException the store or the scratch failed
     */
    protected function deriveClaimedKindsOfPdfBlob(DriveBlob $driveBlob, array $claimedKinds): void
    {
        $sizeBytes = (int)$driveBlob->sizeBytes;
        if ($sizeBytes > $this->getMaxPdfSourceBytes()) {
            throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_SOURCE_TOO_LARGE, sprintf('%d bytes, at most %d are read for the preview of a PDF', $sizeBytes, $this->getMaxPdfSourceBytes()));
        }
        $isMultiTenantMode = DriveTenantContextService::instance()->isMultiTenantMode();
        $rendererUnavailabilityReason = $this->findPdfRendererUnavailabilityReason($isMultiTenantMode);
        if ($rendererUnavailabilityReason !== null) {
            throw DriveDerivativeSourceException::notApplicable(DriveBlobDerivative::FAILURE_RENDERER_UNAVAILABLE, $rendererUnavailabilityReason);
        }
        $this->deriveClaimedKindsOfPdfObject($driveBlob, (string)$driveBlob->storageKey, $sizeBytes, $claimedKinds, $isMultiTenantMode);
    }

    /**
     * The claimed kinds from page 1 of a PDF in the store (the blob itself, or the PDF rendition of an Office document):
     * read into a private working directory (reserved against the pod's scratch), page 1 drawn ({@see renderFirstPdfPage()}),
     * decoded under a pixel cap, every claimed kind stored for the blob.
     *
     * @param string[] $claimedKinds
     * @throws DriveDerivativeSourceException the PDF cannot give a picture
     * @throws InternalErrorException the store or the scratch failed
     */
    protected function deriveClaimedKindsOfPdfObject(DriveBlob $driveBlob, string $pdfStorageKey, int $sizeBytes, array $claimedKinds, bool $isMultiTenantMode): void
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveBlobsService = $this->getDriveBlobsService();
        if (!$driveTenantContextService->reserveScratchBytes($sizeBytes, $driveBlobsService->findConfiguredScratchBytes() ?? PHP_INT_MAX)) {
            throw new InternalErrorException(sprintf('Drive blob %d: no local room for the preview of its PDF now.', (int)$driveBlob->id));
        }
        $workingDirectory = null;
        try {
            $workingDirectory = $this->getDriveConverterIsolationService()->createJobWorkingDirectory('derive-pdf');
            $sourceFilePath = $workingDirectory . '/' . self::PDF_SOURCE_FILE_NAME;
            $copiedBytes = DriveBlobsService::copyObjectToFileUpTo($driveBlobsService->getObjectStorage(), $pdfStorageKey, $sourceFilePath, $sizeBytes);
            if ($copiedBytes !== $sizeBytes) {
                throw new InternalErrorException(sprintf('Drive blob %d: the store delivered %s of %d bytes of a PDF.', (int)$driveBlob->id, $copiedBytes === null ? 'none' : (string)$copiedBytes, $sizeBytes));
            }
            $imagick = $this->decodeRenderedPdfPage($this->renderFirstPdfPage($workingDirectory, $isMultiTenantMode));
            try {
                $this->storeKindsOfPicture($driveBlob, $imagick, $claimedKinds);
            } finally {
                $imagick->clear();
            }
        } finally {
            if ($workingDirectory !== null) {
                IsolatedProcess::removeWorkingDirectory($workingDirectory);
            }
            $driveTenantContextService->releaseScratchBytes();
        }
    }

    /**
     * An Office document's kinds from page 1 of its PDF rendition ({@see DriveOfficeRenditionsService}): a rendition
     * that exists is reused; else it is made here, once (the rendition's own checks, sandbox, page cap `maxPages`,
     * size cap `maxSourceBytes` and timeout), and kept for readers too. A document the converter refused (now or
     * before: its failure marker) is FAILED `OFFICE_UNCONVERTIBLE`, never converted again; renditions off here is
     * NOT_APPLICABLE `OFFICE_RENDITIONS_OFF`; a failure that says nothing about the file (the store, no room, the
     * converter unavailable for a moment) leaves the rows PENDING.
     *
     * @param string[] $claimedKinds
     * @throws DriveDerivativeSourceException
     * @throws InternalErrorException
     */
    protected function deriveClaimedKindsOfOfficeBlob(DriveBlob $driveBlob, array $claimedKinds): void
    {
        $driveOfficeRenditionsService = $this->getDriveOfficeRenditionsService();
        $driveOfficeRenditionSettings = $driveOfficeRenditionsService->getSettings();
        if ($driveOfficeRenditionSettings->converterSandboxProblem !== null) {
            // renditions are off while the converter sandbox cannot run: the backfill asks again once it can
            throw DriveDerivativeSourceException::notApplicable(DriveBlobDerivative::FAILURE_OFFICE_RENDITIONS_OFF, $driveOfficeRenditionSettings->converterSandboxProblem);
        }
        if (!$driveOfficeRenditionSettings->enabled || !$this->isOfficePreviewSwitchedOn()) {
            throw DriveDerivativeSourceException::notApplicable(
                DriveBlobDerivative::FAILURE_OFFICE_RENDITIONS_OFF,
                'Office renditions are off here (officeRenditions.enabled, derivatives.office.enabled): Office documents get no picture'
            );
        }
        $sizeBytes = (int)$driveBlob->sizeBytes;
        if ($sizeBytes > $driveOfficeRenditionSettings->maxSourceBytes) {
            throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_SOURCE_TOO_LARGE, sprintf('%d bytes, at most %d are converted for the preview of an Office document (officeRenditions.maxSourceBytes)', $sizeBytes, $driveOfficeRenditionSettings->maxSourceBytes));
        }
        $extension = DriveOfficeRenditionsService::findExtensionOfContentType($driveBlob->contentType);
        if ($extension === null) {
            throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_OFFICE_UNCONVERTIBLE, 'the stored type names no Office format with a rendition');
        }
        $isMultiTenantMode = DriveTenantContextService::instance()->isMultiTenantMode();
        $rendererUnavailabilityReason = $this->findPdfRendererUnavailabilityReason($isMultiTenantMode);
        if ($rendererUnavailabilityReason !== null) {
            throw DriveDerivativeSourceException::notApplicable(DriveBlobDerivative::FAILURE_RENDERER_UNAVAILABLE, $rendererUnavailabilityReason);
        }
        // the conversion, then page 1: more than a picture's time (the queue supervisor's HANDLE deadline still holds)
        set_time_limit($driveOfficeRenditionSettings->timeoutSeconds + $this->getPdfRenderTimeoutSeconds() + 120);
        $objectStorage = $this->getDriveBlobsService()->getObjectStorage();
        $renditionStorageKey = DriveOfficeRenditionsService::buildRenditionStorageKey((string)$driveBlob->storageKey);
        $renditionObject = $objectStorage->headObject($renditionStorageKey);
        if ($renditionObject === null) {
            $earlierFailureReasonCode = $driveOfficeRenditionsService->findFailureReasonCodeOfBlob($driveBlob);
            if ($earlierFailureReasonCode !== null && !DriveOfficeRenditionsService::isTransientFailure($earlierFailureReasonCode)) {
                throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_OFFICE_UNCONVERTIBLE, sprintf('the PDF rendition failed before (%s); it is not converted again', $earlierFailureReasonCode));
            }
            $driveOfficeRendition = $driveOfficeRenditionsService->renderRenditionOfBlob($driveBlob, 'document.' . $extension);
            if ($driveOfficeRendition->state !== DriveOfficeRendition::STATE_READY) {
                $failureReasonCode = $driveOfficeRenditionsService->findFailureReasonCodeOfBlob($driveBlob);
                if ($failureReasonCode === null || DriveOfficeRenditionsService::isTransientFailure($failureReasonCode)) {
                    throw new InternalErrorException(sprintf('Drive blob %d: its PDF rendition could not be made now (%s).', (int)$driveBlob->id, $failureReasonCode ?? 'no reason stored'));
                }
                throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_OFFICE_UNCONVERTIBLE, sprintf('the PDF rendition failed (%s)', $failureReasonCode));
            }
            $renditionObject = $objectStorage->headObject($renditionStorageKey);
            if ($renditionObject === null) {
                throw new InternalErrorException(sprintf('Drive blob %d: its PDF rendition is not in the store after the conversion.', (int)$driveBlob->id));
            }
        }
        $renditionBytes = (int)$renditionObject->size;
        if ($renditionBytes < 1 || $renditionBytes > $this->getMaxPdfSourceBytes()) {
            throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_SOURCE_TOO_LARGE, sprintf('its PDF rendition has %d bytes, at most %d are read for a preview', $renditionBytes, $this->getMaxPdfSourceBytes()));
        }
        $this->deriveClaimedKindsOfPdfObject($driveBlob, $renditionStorageKey, $renditionBytes, $claimedKinds, $isMultiTenantMode);
    }

    /**
     * The EXCERPT of a text file: the first {@see EXCERPT_SOURCE_BYTES} of the blob (a ranged read), turned into its
     * first lines ({@see buildExcerptOfText()}) and kept in the row (`placeholder`). A file without a printable line is
     * NOT_APPLICABLE `NO_TEXT`.
     *
     * @throws DriveDerivativeSourceException
     * @throws InternalErrorException the store failed
     */
    protected function deriveExcerptOfBlob(DriveBlob $driveBlob): void
    {
        $objectStorage = $this->getDriveBlobsService()->getObjectStorage();
        $storageKey = (string)$driveBlob->storageKey;
        $textBytes = (int)$driveBlob->sizeBytes > self::EXCERPT_SOURCE_BYTES
            ? $objectStorage->getObjectContentRange($storageKey, 0, self::EXCERPT_SOURCE_BYTES)
            : $objectStorage->getObjectContent($storageKey);
        if ($textBytes === null) {
            throw new InternalErrorException(sprintf('Drive blob %d: the store has no object for its excerpt.', (int)$driveBlob->id));
        }
        $excerpt = static::buildExcerptOfText($textBytes, $this->getExcerptMaxLines(), $this->getExcerptMaxCharacters());
        if ($excerpt === '') {
            throw DriveDerivativeSourceException::notApplicable(DriveBlobDerivative::FAILURE_NO_TEXT, 'the start of the file has no printable line');
        }
        $driveBlobDerivative = new DriveBlobDerivative();
        $driveBlobDerivative->kind = DriveBlobDerivative::KIND_EXCERPT;
        $driveBlobDerivative->contentType = self::EXCERPT_CONTENT_TYPE;
        $driveBlobDerivative->byteSize = strlen($excerpt);
        $driveBlobDerivative->sha256 = hash('sha256', $excerpt);
        $driveBlobDerivative->placeholder = $excerpt;
        $this->markKindReady((int)$driveBlob->id, $driveBlobDerivative);
    }

    /**
     * The first lines of a text as plain text for a tile: the bytes read as UTF-8 (else Windows-1252, as the content
     * index reads them), line ends normalised, tabs as {@see EXCERPT_TAB_SPACES} spaces, every control, text-direction
     * and invisible character written visibly as `<U+XXXX>` (Core's {@see UnsafeNameCharacters} set: no line can turn
     * or hide another), trailing spaces cut, leading blank lines dropped and runs of blank lines kept as one; at most
     * `$maxLines` lines and `$maxCharacters` characters (line ends counted), a longer line cut. Empty when the text has
     * no printable line. Still foreign: a reader shows it as text, never as markup.
     */
    public static function buildExcerptOfText(string $textBytes, int $maxLines = self::DEFAULT_EXCERPT_MAX_LINES, int $maxCharacters = self::DEFAULT_EXCERPT_MAX_CHARACTERS): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", DriveDocumentTextService::convertToUtf8($textBytes));
        $excerptLines = [];
        $characterCount = 0;
        $isBlankLinePending = false;
        foreach (explode("\n", $text) as $line) {
            if (count($excerptLines) >= $maxLines || $characterCount >= $maxCharacters) {
                break;
            }
            $line = str_replace("\t", str_repeat(' ', self::EXCERPT_TAB_SPACES), $line);
            $line = rtrim((string)preg_replace_callback(
                UnsafeNameCharacters::UNSAFE_NAME_CHARACTERS_PATTERN,
                static fn(array $characterMatches): string => sprintf('<U+%04X>', mb_ord($characterMatches[0], 'UTF-8')),
                $line
            ));
            if ($line === '') {
                $isBlankLinePending = $excerptLines !== [];
                continue;
            }
            if ($isBlankLinePending) {
                if (count($excerptLines) + 1 >= $maxLines || $characterCount + 1 >= $maxCharacters) {
                    break;
                }
                $excerptLines[] = '';
                $characterCount++;
                $isBlankLinePending = false;
            }
            $line = rtrim(mb_substr($line, 0, $maxCharacters - $characterCount));
            $excerptLines[] = $line;
            $characterCount += mb_strlen($line) + 1;
        }
        return implode("\n", $excerptLines);
    }

    /**
     * Why no PDF is drawn here, null when one is: pdftoppm not installed, or multi-tenant mode without a sandbox (a
     * tenant's PDF is never parsed outside a sandbox of its own, as its text: {@see DriveDocumentTextService})
     */
    public function findPdfRendererUnavailabilityReason(bool $isMultiTenantMode): ?string
    {
        $binary = $this->getPdfRenderBinary();
        if (!str_starts_with($binary, '/') && (new ExecutableFinder())->find($binary) === null) {
            return sprintf('%s (poppler-utils) is not installed: PDFs get no preview here', $binary);
        }
        if ($isMultiTenantMode && !IsolatedProcess::isSandboxAvailable()) {
            return 'no converter sandbox (bubblewrap) in multi-tenant mode: PDFs get no preview here';
        }
        return null;
    }

    /**
     * Draws page 1 of `source.pdf` in the working directory with `pdftoppm -f 1 -l 1 -png -singlefile -scale-to <PREVIEW
     * edge>` (argument array, stripped environment, `derivatives.pdfRenderTimeoutSeconds`; in multi-tenant mode in a
     * sandbox of its own) and answers the path of the PNG it wrote. A failed, killed or timed-out run is the file's
     * fault: FAILED, never tried again.
     *
     * @throws DriveDerivativeSourceException
     */
    protected function renderFirstPdfPage(string $workingDirectory, bool $isMultiTenantMode): string
    {
        $arguments = [
            '-q', '-f', '1', '-l', '1', '-png', '-singlefile',
            '-scale-to', (string)$this->getLongEdgeOfKind(DriveBlobDerivative::KIND_PREVIEW),
            self::PDF_SOURCE_FILE_NAME, self::PDF_PAGE_FILE_ROOT,
        ];
        $timeoutSeconds = $this->getPdfRenderTimeoutSeconds();
        $process = $this->createPdfRenderProcess($arguments, $workingDirectory, $timeoutSeconds, $isMultiTenantMode);
        // nothing of the tool's output is kept (a damaged PDF can write a line per object)
        $process->disableOutput();
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE, sprintf('page 1 was not drawn within %d seconds', $timeoutSeconds));
        } catch (ProcessExceptionInterface $processException) {
            throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE, 'pdftoppm failed: ' . mb_substr($processException->getMessage(), 0, 300));
        } finally {
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }
        if (!$process->isSuccessful()) {
            // `timeout` answers 124 (137 after its kill): the time ran out; anything else is a PDF pdftoppm refuses
            $exitCode = $process->getExitCode();
            throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE, in_array($exitCode, [124, 137], true)
                ? sprintf('page 1 was not drawn within %d seconds', $timeoutSeconds)
                : sprintf('pdftoppm ended with exit code %s (encrypted, damaged or no PDF)', (string)$exitCode));
        }
        $pagePngPath = $workingDirectory . '/' . self::PDF_PAGE_FILE_ROOT . '.png';
        if (!is_file($pagePngPath) || is_link($pagePngPath)) {
            throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE, 'pdftoppm drew no page');
        }
        return $pagePngPath;
    }

    /** The pdftoppm process (in multi-tenant mode in a sandbox of its own), not started */
    protected function createPdfRenderProcess(array $arguments, string $workingDirectory, int $timeoutSeconds, bool $isMultiTenantMode): Process
    {
        if ($isMultiTenantMode) {
            return IsolatedProcess::createSandboxed($this->getPdfRenderBinary(), $arguments, $workingDirectory, null, $timeoutSeconds)->process;
        }
        return IsolatedProcess::create($this->getPdfRenderBinary(), $arguments, $workingDirectory, $timeoutSeconds);
    }

    /** The binary that draws a PDF's first page */
    protected function getPdfRenderBinary(): string
    {
        return self::PDF_RENDER_BINARY;
    }

    /**
     * The PNG pdftoppm wrote, decoded by the pinned decoder: a PNG by its magic bytes, at most 4 bytes per pixel of the
     * PREVIEW square (plus {@see PDF_PAGE_PNG_EXTRA_BYTES}), its pixels checked from the header first (neither edge
     * beyond the PREVIEW edge, at most `derivatives.maxSourcePixels`)
     *
     * @throws DriveDerivativeSourceException
     */
    protected function decodeRenderedPdfPage(string $pagePngPath): Imagick
    {
        $longEdge = $this->getLongEdgeOfKind(DriveBlobDerivative::KIND_PREVIEW);
        $maxPngBytes = 4 * ($longEdge + 1) * ($longEdge + 1) + self::PDF_PAGE_PNG_EXTRA_BYTES;
        $pngBytes = (int)@filesize($pagePngPath);
        if ($pngBytes < 1 || $pngBytes > $maxPngBytes) {
            throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE, sprintf('the drawn page has %d bytes, at most %d are read', $pngBytes, $maxPngBytes));
        }
        $imagick = null;
        try {
            if (RasterImageDecoder::detectFormatOfFile($pagePngPath) !== RasterImageDecoder::FORMAT_PNG) {
                throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE, 'the drawn page is no PNG');
            }
            $pingedImagick = RasterImageDecoder::readFirstFrameOfFile($pagePngPath, null, true);
            $width = (int)$pingedImagick->getImageWidth();
            $height = (int)$pingedImagick->getImageHeight();
            $pingedImagick->clear();
            $maxPixels = min($this->getMaxSourcePixels(), ($longEdge + 1) * ($longEdge + 1));
            if ($width < 1 || $height < 1 || max($width, $height) > $longEdge + 1 || $width * $height > $maxPixels) {
                throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_TOO_MANY_PIXELS, sprintf('the drawn page has %d x %d pixels, at most %d on the long edge and %d in all', $width, $height, $longEdge, $maxPixels));
            }
            $imagick = RasterImageDecoder::readFirstFrameOfFile($pagePngPath);
            return $this->prepareDecodedPicture($imagick);
        } catch (DriveDerivativeSourceException $driveDerivativeSourceException) {
            $imagick?->clear();
            throw $driveDerivativeSourceException;
        } catch (Throwable $throwable) {
            $imagick?->clear();
            throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE, $throwable->getMessage());
        }
    }

    /**
     * The first frame of a raster picture, upright, without metadata (the colour profile stays), at most the largest
     * kind's long edge: its size probed from the header first ({@see RasterImageDecoder::probe()}, nothing decoded) and
     * refused above `derivatives.maxSourcePixels` (FAILED `TOO_MANY_PIXELS`); a JPEG at least twice the largest kind is
     * decoded shrunk on load ({@see buildJpegDecodeSizeHint()}); the decoded picture is scaled once to the largest kind,
     * so every kind is cut from a small picture. The decoder's resource limits are applied before the decode and after
     * it (no time limit: see {@see applyRenderResourceLimits()}), and ImageMagick runs with {@see RENDER_THREAD_LIMIT}
     * thread.
     *
     * @throws DriveDerivativeSourceException
     */
    protected function decodeRasterFile(string $filePath): Imagick
    {
        $imagick = null;
        try {
            $rasterImageInfo = RasterImageDecoder::probe((string)file_get_contents($filePath));
            $width = (int)$rasterImageInfo->width;
            $height = (int)$rasterImageInfo->height;
            if ($width < 1 || $height < 1) {
                throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_UNDECODABLE, 'the picture has no size');
            }
            $largestLongEdge = $this->getLargestKindLongEdge();
            $jpegDecodeSizeHint = $rasterImageInfo->format === RasterImageDecoder::FORMAT_JPEG ? static::buildJpegDecodeSizeHint($width, $height, $largestLongEdge) : null;
            // a JPEG shrunk on load costs what its reduced size costs: its own, higher cap
            $maxPixels = $jpegDecodeSizeHint !== null ? $this->getMaxJpegSourcePixels() : $this->getMaxSourcePixels();
            if ($width * $height > $maxPixels || max($width, $height) > RasterImageDecoder::MAX_SIDE_PIXELS) {
                throw DriveDerivativeSourceException::withReason(
                    DriveBlobDerivative::FAILURE_TOO_MANY_PIXELS,
                    sprintf('%d x %d pixels, at most %d (and %d per side)', $width, $height, $maxPixels, RasterImageDecoder::MAX_SIDE_PIXELS)
                );
            }
            $imagick = new Imagick();
            if ($jpegDecodeSizeHint !== null) {
                $imagick->setOption('jpeg:size', $jpegDecodeSizeHint);
            }
            $this->applyRenderResourceLimits();
            RasterImageDecoder::readFirstFrameOfFile($filePath, $imagick);
            $this->applyRenderResourceLimits();
            $imagick = $this->prepareDecodedPicture($imagick);
            $this->scaleToLongEdge($imagick, $largestLongEdge);
            return $imagick;
        } catch (DriveDerivativeSourceException $driveDerivativeSourceException) {
            $imagick?->clear();
            throw $driveDerivativeSourceException;
        } catch (Throwable $throwable) {
            // an unsupported format or a decoder refusal: the file's fault
            $imagick?->clear();
            throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_UNDECODABLE, $throwable->getMessage());
        }
    }

    /**
     * The `jpeg:size` hint that lets libjpeg decode a JPEG shrunk on load (1/2, 1/4, 1/8) while its long edge stays at
     * least `$targetLongEdge`: the picture's own aspect scaled to that edge, rounded down, so both ratios ImageMagick
     * compares are at least 2. Null below twice the target (no shrink possible): ImageMagick 6 turns a hint larger than
     * the picture into a scale of 0, which libjpeg answers with an UPSCALE (a 12-megapixel photo decoded as 48).
     */
    public static function buildJpegDecodeSizeHint(int $width, int $height, int $targetLongEdge): ?string
    {
        $longEdge = max($width, $height);
        if ($targetLongEdge < 1 || $width < 1 || $height < 1 || $longEdge < 2 * $targetLongEdge) {
            return null;
        }
        $scale = $targetLongEdge / $longEdge;
        return max(1, (int)floor($width * $scale)) . 'x' . max(1, (int)floor($height * $scale));
    }

    /**
     * Applies the decoder's resource limits and caps ImageMagick's threads at {@see RENDER_THREAD_LIMIT}. No time limit:
     * on ImageMagick 6 an exceeded one ends the whole process, not the call, so {@see RasterImageDecoder::applyResourceLimits()}
     * lifts any finite one (`MAGICK_TIME_LIMIT`, other code) and nothing here sets a time resource. A picture's time
     * is bounded by the queue supervisor's HANDLE deadline instead.
     */
    protected function applyRenderResourceLimits(): void
    {
        RasterImageDecoder::applyResourceLimits();
        Imagick::setResourceLimit(Imagick::RESOURCETYPE_THREAD, self::RENDER_THREAD_LIMIT);
    }

    /**
     * An SVG sanitised and drawn by rsvg-convert ({@see SvgRasterizer}), then read as the PNG it became
     *
     * @throws DriveDerivativeSourceException
     */
    protected function decodeSvgFile(string $filePath): Imagick
    {
        $svgBytes = (string)file_get_contents($filePath);
        try {
            $rasterizedSvg = SvgRasterizer::rasterizeToPng($svgBytes, self::SVG_RENDER_EDGE_PIXELS);
        } catch (InvalidArgumentException) {
            // the renderer's own limit is lower
            $rasterizedSvg = SvgRasterizer::rasterizeToPng($svgBytes, $this->getLongEdgeOfKind(DriveBlobDerivative::KIND_TILE));
        }
        if ($rasterizedSvg === null) {
            throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_SVG_REFUSED, 'the SVG was refused by the sanitiser or could not be drawn');
        }
        try {
            return $this->prepareDecodedPicture(RasterImageDecoder::readBlob($rasterizedSvg->pngBytes));
        } catch (Throwable $throwable) {
            throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_SVG_REFUSED, $throwable->getMessage());
        }
    }

    /** The first frame only, turned upright, every profile but the colour profile removed */
    protected function prepareDecodedPicture(Imagick $imagick): Imagick
    {
        if ($imagick->getNumberImages() > 1) {
            $imagick->setFirstIterator();
            $firstFrame = $imagick->getImage();
            $imagick->clear();
            $imagick = $firstFrame;
        }
        $imagick->autoOrient();
        $colourProfiles = $imagick->getImageProfiles('icc', true);
        $imagick->stripImage();
        foreach ($colourProfiles as $profileName => $profileBytes) {
            $imagick->profileImage((string)$profileName, $profileBytes);
        }
        $imagick->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);
        return $imagick;
    }

    /**
     * Every claimed kind from the decoded picture: scaled down to its long edge (never enlarged), WebP, stored next to
     * the blob, the row READY; THUMBNAIL also carries the placeholder
     *
     * @param string[] $claimedKinds
     * @throws InternalErrorException
     */
    protected function storeKindsOfPicture(DriveBlob $driveBlob, Imagick $imagick, array $claimedKinds): void
    {
        $objectStorage = $this->getDriveBlobsService()->getObjectStorage();
        foreach ($claimedKinds as $kind) {
            // the limits again before each kind: the thread cap holds whatever ran between the kinds
            $this->applyRenderResourceLimits();
            $kindImagick = clone $imagick;
            try {
                $this->scaleToLongEdge($kindImagick, $this->getLongEdgeOfKind($kind));
                RasterImageDecoder::setOutputFormat($kindImagick, RasterImageDecoder::FORMAT_WEBP);
                $kindImagick->setImageCompressionQuality($this->getQualityOfKind($kind));
                $webpBytes = $kindImagick->getImageBlob();
                $storageKey = static::buildStorageKey((string)$driveBlob->storageKey, $kind);
                $objectStorage->putObject($storageKey, $webpBytes, self::CONTENT_TYPE_WEBP);
                $driveBlobDerivative = new DriveBlobDerivative();
                $driveBlobDerivative->kind = $kind;
                $driveBlobDerivative->contentType = self::CONTENT_TYPE_WEBP;
                $driveBlobDerivative->byteSize = strlen($webpBytes);
                $driveBlobDerivative->width = (int)$kindImagick->getImageWidth();
                $driveBlobDerivative->height = (int)$kindImagick->getImageHeight();
                $driveBlobDerivative->storageKey = $storageKey;
                $driveBlobDerivative->sha256 = hash('sha256', $webpBytes);
                $driveBlobDerivative->placeholder = $kind === DriveBlobDerivative::KIND_THUMBNAIL ? $this->buildPlaceholder($kindImagick) : null;
                $this->markKindReady((int)$driveBlob->id, $driveBlobDerivative);
            } finally {
                $kindImagick->clear();
            }
        }
    }

    protected function scaleToLongEdge(Imagick $imagick, int $longEdge): void
    {
        $width = (int)$imagick->getImageWidth();
        $height = (int)$imagick->getImageHeight();
        if (max($width, $height) <= $longEdge) {
            return;
        }
        $scale = $longEdge / max($width, $height);
        $imagick->thumbnailImage(max(1, (int)round($width * $scale)), max(1, (int)round($height * $scale)));
    }

    /** A `data:image/webp;base64,…` URL of a 16-pixel picture; null when it comes out too large */
    protected function buildPlaceholder(Imagick $imagick): ?string
    {
        $placeholderImagick = clone $imagick;
        try {
            $this->scaleToLongEdge($placeholderImagick, self::PLACEHOLDER_EDGE_PIXELS);
            $placeholderImagick->stripImage();
            RasterImageDecoder::setOutputFormat($placeholderImagick, RasterImageDecoder::FORMAT_WEBP);
            $placeholderImagick->setImageCompressionQuality(self::PLACEHOLDER_QUALITY);
            $placeholderBytes = $placeholderImagick->getImageBlob();
            return strlen($placeholderBytes) <= self::PLACEHOLDER_MAX_BYTES ? 'data:' . self::CONTENT_TYPE_WEBP . ';base64,' . base64_encode($placeholderBytes) : null;
        } catch (Throwable) {
            return null;
        } finally {
            $placeholderImagick->clear();
        }
    }

    protected function markKindReady(int $driveBlobId, DriveBlobDerivative $driveBlobDerivative): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . DBDriveBlobDerivativeModel::getTableName() . '" SET "state" = ?, "contentType" = ?, "byteSize" = ?, "width" = ?, "height" = ?,
                    "storageKey" = ?, "sha256" = ?, "placeholder" = ?, "generatorVersion" = ?, "failureReasonCode" = NULL, "failureDetail" = NULL,
                    "failedAt" = NULL, "updated" = NOW()
             WHERE "driveBlobId" = ? AND "kind" = ? AND "variant" = ?',
            [
                DriveBlobDerivative::STATE_READY, $driveBlobDerivative->contentType, $driveBlobDerivative->byteSize, $driveBlobDerivative->width,
                $driveBlobDerivative->height, $driveBlobDerivative->storageKey, $driveBlobDerivative->sha256, $driveBlobDerivative->placeholder,
                self::GENERATOR_VERSION, $driveBlobId, $driveBlobDerivative->kind, DriveBlobDerivative::findVariantOfKind((string)$driveBlobDerivative->kind),
            ]
        );
    }

    /**
     * @param string[] $kinds
     */
    protected function markKindsFailed(int $driveBlobId, array $kinds, string $failureReasonCode, string $failureDetail, bool $isNotApplicable = false): void
    {
        if ($kinds === []) {
            return;
        }
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . DBDriveBlobDerivativeModel::getTableName() . '" SET "state" = ?, "failureReasonCode" = ?, "failureDetail" = ?, "failedAt" = NOW(),
                    "generatorVersion" = ?, "updated" = NOW()
             WHERE "driveBlobId" = ? AND "variant" IN (' . static::buildPlaceholders(DriveBlobDerivative::JOB_VARIANTS) . ') AND "kind" IN (' . implode(', ', array_fill(0, count($kinds), '?')) . ')',
            [
                $isNotApplicable ? DriveBlobDerivative::STATE_NOT_APPLICABLE : DriveBlobDerivative::STATE_FAILED,
                $failureReasonCode, mb_substr($failureDetail, 0, self::MAX_FAILURE_DETAIL_LENGTH), self::GENERATOR_VERSION,
                $driveBlobId, ...DriveBlobDerivative::JOB_VARIANTS, ...$kinds,
            ]
        );
    }

    /**
     * @param string[] $kinds
     */
    protected function markKindsPending(int $driveBlobId, array $kinds): void
    {
        if ($kinds === []) {
            return;
        }
        try {
            EntityManagerFactory::getInstance()->getConnection()->executeStatement(
                'UPDATE "' . DBDriveBlobDerivativeModel::getTableName() . '" SET "state" = ?, "updated" = NOW()
                 WHERE "driveBlobId" = ? AND "variant" IN (' . static::buildPlaceholders(DriveBlobDerivative::JOB_VARIANTS) . ') AND "state" = ? AND "kind" IN (' . implode(', ', array_fill(0, count($kinds), '?')) . ')',
                [DriveBlobDerivative::STATE_PENDING, $driveBlobId, ...DriveBlobDerivative::JOB_VARIANTS, DriveBlobDerivative::STATE_RUNNING, ...$kinds]
            );
        } catch (Throwable) {
            // the maintenance turns a stale RUNNING row back to PENDING
        }
    }

    /**
     * The derivatives of the given blobs (empty without the table)
     *
     * @param int[] $driveBlobIds
     */
    public function findDerivativesOfBlobIds(array $driveBlobIds): DriveBlobDerivatives
    {
        $driveBlobDerivatives = new DriveBlobDerivatives();
        $driveBlobIds = array_values(array_unique(array_filter(array_map('intval', $driveBlobIds))));
        if ($driveBlobIds === [] || !$this->isAvailable()) {
            return $driveBlobDerivatives;
        }
        $rows = EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'SELECT "id", "driveSpaceId", "driveBlobId", "kind", "variant", "state", "contentType", "byteSize", "width", "height", "storageKey", "sha256",
                    "placeholder", "generatorVersion", "failureReasonCode"
             FROM "' . DBDriveBlobDerivativeModel::getTableName() . '"
             WHERE "variant" IN (' . static::buildPlaceholders(DriveBlobDerivative::JOB_VARIANTS) . ') AND "driveBlobId" IN (' . implode(', ', array_fill(0, count($driveBlobIds), '?')) . ')',
            [...DriveBlobDerivative::JOB_VARIANTS, ...$driveBlobIds]
        );
        foreach ($rows as $row) {
            $driveBlobDerivative = static::buildDerivativeOfRow($row);
            $driveBlobDerivatives->add($driveBlobDerivative);
        }
        return $driveBlobDerivatives;
    }

    /** @param array<string, mixed> $row */
    protected static function buildDerivativeOfRow(array $row): DriveBlobDerivative
    {
        $driveBlobDerivative = new DriveBlobDerivative();
        $driveBlobDerivative->id = (int)$row['id'];
        $driveBlobDerivative->driveSpaceId = (int)$row['driveSpaceId'];
        $driveBlobDerivative->driveBlobId = (int)$row['driveBlobId'];
        $driveBlobDerivative->kind = (string)$row['kind'];
        $driveBlobDerivative->variant = (string)$row['variant'];
        $driveBlobDerivative->state = (string)$row['state'];
        $driveBlobDerivative->contentType = $row['contentType'] !== null ? (string)$row['contentType'] : null;
        $driveBlobDerivative->byteSize = $row['byteSize'] !== null ? (int)$row['byteSize'] : null;
        $driveBlobDerivative->width = $row['width'] !== null ? (int)$row['width'] : null;
        $driveBlobDerivative->height = $row['height'] !== null ? (int)$row['height'] : null;
        $driveBlobDerivative->storageKey = $row['storageKey'] !== null ? (string)$row['storageKey'] : null;
        $driveBlobDerivative->sha256 = $row['sha256'] !== null ? (string)$row['sha256'] : null;
        $driveBlobDerivative->placeholder = $row['placeholder'] !== null ? (string)$row['placeholder'] : null;
        $driveBlobDerivative->generatorVersion = $row['generatorVersion'] !== null ? (int)$row['generatorVersion'] : null;
        $driveBlobDerivative->failureReasonCode = $row['failureReasonCode'] !== null ? (string)$row['failureReasonCode'] : null;
        return $driveBlobDerivative;
    }

    /**
     * The delivery of a file's derivative for the current caller: the checks of a THUMBNAIL read (read right on the
     * space, a file, a released blob of the given or the current version), a file in the trash answers not found, and
     * the derivative of that blob must be READY.
     *
     * @throws NotFoundException
     * @throws BadRequestException
     * @throws InternalErrorException
     * @throws ForbiddenException
     */
    public function resolveDerivativeDelivery(DriveNode $driveNode, string $kind, ?DriveFileVersion $driveFileVersion = null): DriveContentDelivery
    {
        $kind = static::requireKind($kind);
        if ($driveNode->isTrashed()) {
            throw new NotFoundException('The file is in the trash.');
        }
        $driveContentGrantsService = $this->getDriveContentGrantsService();
        $driveFileVersion = $driveContentGrantsService->resolveReadableVersion($driveNode, DriveContentGrant::PURPOSE_THUMBNAIL, $driveFileVersion);
        $driveBlob = $driveContentGrantsService->resolveReadableBlobOfVersion($driveNode, $driveFileVersion);
        $driveBlobDerivative = $this->findDerivativesOfBlobIds([(int)$driveBlob->id])->findByBlobIdAndKind((int)$driveBlob->id, $kind);
        if ($driveBlobDerivative === null || !$driveBlobDerivative->isReady()) {
            throw new NotFoundException('This file has no preview (yet).');
        }
        $driveContentDelivery = new DriveContentDelivery();
        $driveContentDelivery->driveNodeId = (int)$driveNode->id;
        $driveContentDelivery->driveFileVersionId = (int)$driveFileVersion->id;
        $driveContentDelivery->driveBlobId = (int)$driveBlob->id;
        $driveContentDelivery->purpose = DriveContentGrant::PURPOSE_THUMBNAIL;
        $driveContentDelivery->storageKey = (string)$driveBlobDerivative->storageKey;
        $driveContentDelivery->fileName = pathinfo((string)$driveNode->name, PATHINFO_FILENAME) . '-' . strtolower($kind) . '.webp';
        $driveContentDelivery->sizeBytes = $driveBlobDerivative->byteSize;
        $driveContentDelivery->contentType = self::CONTENT_TYPE_WEBP;
        $driveContentDelivery->sha256 = $driveBlobDerivative->sha256;
        $driveContentDelivery->etag = $driveBlobDerivative->sha256 !== null ? $driveBlobDerivative->sha256 . '-' . strtolower($kind) . '-g' . (int)$driveBlobDerivative->generatorVersion : null;
        $driveContentDelivery->inlineContentType = self::CONTENT_TYPE_WEBP;
        return $driveContentDelivery;
    }

    /**
     * E3 for a derivative: the delivery token of a file's derivative for the current caller ({@see resolveDerivativeDelivery()}),
     * with the time until which the reader's browser may keep it (`$cacheUntil`, at most `urlWindowSeconds` ahead)
     *
     * @throws NotFoundException
     * @throws BadRequestException
     * @throws InternalErrorException
     * @throws ForbiddenException
     */
    public function createDerivativeDelivery(DriveNode $driveNode, string $kind, ?DriveFileVersion $driveFileVersion, ?int $cacheUntil): DriveContentGrant
    {
        $driveContentDelivery = $this->resolveDerivativeDelivery($driveNode, $kind, $driveFileVersion);
        $driveContentGrantsService = $this->getDriveContentGrantsService();
        $driveDeliveryToken = $driveContentGrantsService->buildDeliveryToken();
        $driveDeliveryToken->driveNodeId = $driveContentDelivery->driveNodeId;
        $driveDeliveryToken->driveFileVersionId = $driveContentDelivery->driveFileVersionId;
        $driveDeliveryToken->purpose = DriveContentGrant::PURPOSE_THUMBNAIL;
        $driveDeliveryToken->derivativeKind = static::requireKind($kind);
        $driveDeliveryToken->cacheUntil = $this->clampCacheUntil($cacheUntil);
        // a picture of a folder page: the preview lane's URL, whatever the host forwards
        $driveDeliveryToken->isPreviewLane = true;
        $driveContentGrant = new DriveContentGrant();
        $driveContentGrant->driveNodeId = $driveContentDelivery->driveNodeId;
        $driveContentGrant->driveFileVersionId = $driveContentDelivery->driveFileVersionId;
        $driveContentGrant->purpose = DriveContentGrant::PURPOSE_THUMBNAIL;
        $driveContentGrant->contentType = self::CONTENT_TYPE_WEBP;
        $driveContentGrant->expiresAt = DateTime::fromTimestamp($driveDeliveryToken->expiresAt);
        $driveContentTokensService = $this->getDriveContentTokensService();
        $driveContentGrant->url = $driveContentTokensService->buildDeliveryUrl($driveContentTokensService->createDeliveryToken($driveDeliveryToken), true);
        return $driveContentGrant;
    }

    /** The time a browser may keep a derivative until: never in the past, at most `urlWindowSeconds` ahead; null = none */
    public function clampCacheUntil(?int $cacheUntil): ?int
    {
        if ($cacheUntil === null || $cacheUntil <= time()) {
            return null;
        }
        return min($cacheUntil, time() + $this->getUrlWindowSeconds());
    }

    /**
     * @throws BadRequestException
     */
    public static function requireKind(?string $kind): string
    {
        $kind = strtoupper(trim((string)$kind));
        if (!in_array($kind, DriveBlobDerivative::PICTURE_KINDS, true)) {
            throw new BadRequestException(sprintf('derivative is one of %s.', implode(', ', DriveBlobDerivative::PICTURE_KINDS)));
        }
        return $kind;
    }

    /**
     * The objects and the rows of a blob's derivatives (purge, a blob no longer released); the objects first. Without
     * the table only the objects (their keys are known from the blob's key).
     */
    public function deleteDerivativesOfBlob(int $driveBlobId, ?string $blobStorageKey): void
    {
        if ($blobStorageKey !== null && $blobStorageKey !== '') {
            $this->getDriveBlobsService()->getObjectStorage()->deleteObjects(static::buildStorageKeysOfBlob($blobStorageKey));
        }
        if (!$this->isDerivativesTablePresent()) {
            return;
        }
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'DELETE FROM "' . DBDriveBlobDerivativeModel::getTableName() . '" WHERE "driveBlobId" = ?',
            [$driveBlobId]
        );
    }

    /**
     * The maintenance's step (`app:drive:maintain`): derivatives of blobs that are gone or no longer released are
     * deleted; RUNNING rows whose job died go back to PENDING; PENDING rows waiting longer than `pendingResendSeconds`
     * are sent again (FAILED after `maxAttempts` jobs); rows FAILED `ATTEMPTS_EXHAUSTED` (not the file's fault) are made
     * again after `heal.retryPauseHours`, at most `heal.maxRetries` times, then final `RETRIES_EXHAUSTED`
     * ({@see retryExhaustedDerivatives()}); released pictures without derivatives get them, at most
     * `backfill.ratePerMinute` × 15 blobs per run. FAILED rows of a cause of the file are never touched. Nothing without the table or with
     * derivatives off; nothing written where derived objects may not be written.
     */
    public function runMaintenance(): DriveBlobDerivativesMaintenance
    {
        $driveBlobDerivativesMaintenance = new DriveBlobDerivativesMaintenance();
        if (!$this->isAvailable() || !$this->getDriveBlobsService()->isDerivedObjectWriteAllowed()) {
            return $driveBlobDerivativesMaintenance;
        }
        $driveBlobDerivativesMaintenance->deletedBlobs = $this->sweepDerivativesOfUnreleasedBlobs();
        $driveHealSettings = DriveHealSettings::fromConfig();
        $driveBlobDerivativesMaintenance->finalRows = $this->markRetriedExhaustedDerivativesFinal($driveHealSettings->maxRetries);
        // before the resend: the rows made PENDING here are sent in this run
        $driveBlobDerivativesMaintenance->retriedRows = $this->retryExhaustedDerivatives($driveHealSettings->getRetryPauseMinutes(), $driveHealSettings->maxRetries);
        $driveBlobDerivativesMaintenance->resentBlobs = $this->resendPendingDerivatives($driveBlobDerivativesMaintenance);
        $driveBlobDerivativesMaintenance->backfilledBlobs = $this->backfillReleasedPictures();
        return $driveBlobDerivativesMaintenance;
    }

    /** Deletes the derivatives whose blob is gone or not RELEASED (objects and rows); answers the blobs */
    protected function sweepDerivativesOfUnreleasedBlobs(): int
    {
        $rows = EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'SELECT DISTINCT "derivative"."driveBlobId", "blob"."storageKey"
             FROM "' . DBDriveBlobDerivativeModel::getTableName() . '" "derivative"
             LEFT JOIN "' . DBDriveBlobModel::getTableName() . '" "blob" ON "blob"."id" = "derivative"."driveBlobId"
             WHERE "blob"."id" IS NULL OR "blob"."state" <> ?
             LIMIT ' . self::MAINTENANCE_BATCH_ROWS,
            [DriveBlob::STATE_RELEASED]
        );
        foreach ($rows as $row) {
            $this->deleteDerivativesOfBlob((int)$row['driveBlobId'], $row['storageKey'] !== null ? (string)$row['storageKey'] : null);
        }
        return count($rows);
    }

    /** RUNNING rows of a dead job back to PENDING; PENDING rows waiting too long sent again; answers the blobs sent */
    protected function resendPendingDerivatives(DriveBlobDerivativesMaintenance $driveBlobDerivativesMaintenance): int
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveBlobDerivativeModel::getTableName();
        // a stale RUNNING row's job died with its process: one death recorded, PENDING again or FAILED at maxProcessDeaths
        $processDiedRows = 0;
        foreach ($this->recordDeathsOfStaleRunningRows(null, DriveBlobDerivative::STATE_PENDING)->getElements() as $driveBlobDerivative) {
            $processDiedRows += $driveBlobDerivative->state === DriveBlobDerivative::STATE_FAILED ? 1 : 0;
        }
        $maxAttempts = max(1, (int)(DriveServerSettings::get('settings.derivatives.maxAttempts') ?? self::DEFAULT_MAX_ATTEMPTS));
        // the maintenance's retry count stays in the detail ({@see retryExhaustedDerivatives()})
        $driveBlobDerivativesMaintenance->exhaustedRows = (int)$connection->executeStatement(
            'UPDATE "' . $tableName . '" SET "state" = ?, "failureReasonCode" = ?, "failedAt" = NOW(), "updated" = NOW(),
                "failureDetail" = CAST(? AS varchar) || COALESCE(\' (\' || substring("failureDetail" COLLATE "C" from \'' . DriveBlobDerivative::MAINTENANCE_RETRY_DETAIL_PREFIX . '[0-9]{1,4}\') || \')\', \'\')
             WHERE "state" = ? AND "attempts" >= ?',
            [DriveBlobDerivative::STATE_FAILED, DriveBlobDerivative::FAILURE_ATTEMPTS_EXHAUSTED, sprintf('%d jobs ended without a result', $maxAttempts), DriveBlobDerivative::STATE_PENDING, $maxAttempts]
        ) + $processDiedRows;
        $resendSeconds = max(60, (int)(DriveServerSettings::get('settings.derivatives.pendingResendSeconds') ?? self::DEFAULT_PENDING_RESEND_SECONDS));
        $driveBlobIds = $connection->fetchFirstColumn(
            'SELECT "driveBlobId" FROM "' . $tableName . '" WHERE "state" = ?
                AND "updated" < NOW() - make_interval(secs => CASE WHEN "failureDetail" COLLATE "C" LIKE ? THEN CAST(? AS integer) ELSE CAST(? AS integer) END)
             GROUP BY "driveBlobId" ORDER BY MAX("priority") DESC, MAX("attempts") ASC, MIN("updated") LIMIT ' . self::MAINTENANCE_BATCH_ROWS,
            [DriveBlobDerivative::STATE_PENDING, self::PROCESS_DEATHS_DETAIL_PREFIX . '%', max($resendSeconds, self::PROCESS_DEATH_RESEND_SECONDS), $resendSeconds]
        );
        foreach ($driveBlobIds as $driveBlobId) {
            // the row's time moves on, so the next run waits again before it sends the same blob
            $connection->executeStatement(
                'UPDATE "' . $tableName . '" SET "updated" = NOW() WHERE "driveBlobId" = ? AND "state" = ?',
                [(int)$driveBlobId, DriveBlobDerivative::STATE_PENDING]
            );
            $this->dispatchDerivationOfBlob((int)$driveBlobId);
        }
        return count($driveBlobIds);
    }

    /**
     * The maintenance's retry of derivatives FAILED `ATTEMPTS_EXHAUSTED` (their jobs ended without a result: the store,
     * the worker or the queue failed, not the file) that failed more than `$pauseMinutes` ago and were retried fewer than
     * `$maxRetries` times: back to PENDING with their attempts reset, at backfill priority at most, aged past
     * `pendingResendSeconds` so the same run sends their jobs; the retry is counted in `failureDetail`
     * ({@see DriveBlobDerivative::MAINTENANCE_RETRY_DETAIL_PREFIX}). At most {@see MAINTENANCE_BATCH_ROWS} rows per
     * run, the oldest failure first. Reasons of the file (`UNDECODABLE`, `RENDER_PROCESS_DIED`, …) are never touched.
     * Answers the rows.
     */
    public function retryExhaustedDerivatives(int $pauseMinutes, int $maxRetries): int
    {
        if ($maxRetries < 1) {
            return 0;
        }
        $tableName = DBDriveBlobDerivativeModel::getTableName();
        $resendSeconds = max(60, (int)(DriveServerSettings::get('settings.derivatives.pendingResendSeconds') ?? self::DEFAULT_PENDING_RESEND_SECONDS));
        return (int)EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . $tableName . '" t SET "state" = ?, "attempts" = 0, "failureReasonCode" = NULL, "failedAt" = NULL,
                "priority" = LEAST(t."priority", CAST(? AS integer)),
                "failureDetail" = CAST(? AS varchar) || ("retried"."retries" + 1),
                "updated" = NOW() - make_interval(secs => CAST(? AS integer))
             FROM (SELECT "id", ' . static::buildMaintenanceRetriesSql() . ' AS "retries" FROM "' . $tableName . '"
                WHERE "state" = ? AND "failureReasonCode" = ? AND "variant" IN (' . static::buildPlaceholders(DriveBlobDerivative::JOB_VARIANTS) . ')
                AND COALESCE("failedAt", "updated") < NOW() - make_interval(mins => CAST(? AS integer)) AND ' . static::buildMaintenanceRetriesSql() . ' < CAST(? AS integer)
                ORDER BY COALESCE("failedAt", "updated"), "id" LIMIT ' . self::MAINTENANCE_BATCH_ROWS . ' FOR UPDATE SKIP LOCKED) "retried"
             WHERE t."id" = "retried"."id" AND t."state" = ?',
            [
                DriveBlobDerivative::STATE_PENDING, self::PRIORITY_BACKFILL, DriveBlobDerivative::MAINTENANCE_RETRY_DETAIL_PREFIX, $resendSeconds + 1,
                DriveBlobDerivative::STATE_FAILED, DriveBlobDerivative::FAILURE_ATTEMPTS_EXHAUSTED, ...DriveBlobDerivative::JOB_VARIANTS,
                max(0, $pauseMinutes), $maxRetries, DriveBlobDerivative::STATE_FAILED,
            ]
        );
    }

    /**
     * Derivatives FAILED `ATTEMPTS_EXHAUSTED` that the maintenance retried `$maxRetries` times are final: their reason
     * becomes {@see DriveBlobDerivative::FAILURE_RETRIES_EXHAUSTED} (never retried again; `failureDetail` keeps the
     * count). With `$maxRetries` 0 every such row is final at once. Answers the rows.
     */
    public function markRetriedExhaustedDerivativesFinal(int $maxRetries): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . DBDriveBlobDerivativeModel::getTableName() . '" SET "failureReasonCode" = ?, "updated" = NOW()
             WHERE "state" = ? AND "failureReasonCode" = ? AND ' . static::buildMaintenanceRetriesSql() . ' >= CAST(? AS integer)',
            [DriveBlobDerivative::FAILURE_RETRIES_EXHAUSTED, DriveBlobDerivative::STATE_FAILED, DriveBlobDerivative::FAILURE_ATTEMPTS_EXHAUSTED, max(0, $maxRetries)]
        );
    }

    /** SQL: the maintenance's retries a row's `failureDetail` counts (0 without the mark) */
    protected static function buildMaintenanceRetriesSql(): string
    {
        return 'COALESCE(CAST(substring("failureDetail" COLLATE "C" from \'' . DriveBlobDerivative::MAINTENANCE_RETRY_DETAIL_PREFIX . '([0-9]{1,4})\') AS integer), 0)';
    }

    /**
     * FAILED derivatives of the given failure reason codes (also codes an operator set by hand), of the given blobs or of
     * all, back to PENDING to be made again: attempts 0, failure and death marks cleared, aged past
     * `pendingResendSeconds`, so the next maintenance sends their jobs (fewest attempts and highest priority first,
     * {@see MAINTENANCE_BATCH_ROWS} blobs per run). A dry run changes nothing. `app:drive:derivatives:retry-failed`.
     *
     * @param string[] $failureReasonCodes at least one
     * @param int[] $driveBlobIds empty: every blob
     * @return DriveBlobDerivatives the rows found (`id`, `driveBlobId`, `kind`, `failureReasonCode`), PENDING unless a dry run
     * @throws BadRequestException without a failure reason code, or with one that is no code
     */
    public function retryFailedDerivatives(array $failureReasonCodes, array $driveBlobIds = [], bool $isDryRun = false): DriveBlobDerivatives
    {
        $failureReasonCodes = array_values(array_unique(array_filter(array_map('trim', $failureReasonCodes), static fn(string $code): bool => $code !== '')));
        if ($failureReasonCodes === []) {
            throw new BadRequestException('Name the failure reason codes of the derivatives to retry (e.g. RENDER_PROCESS_DIED)');
        }
        foreach ($failureReasonCodes as $failureReasonCode) {
            if (preg_match('/^[A-Z][A-Z0-9_]{0,63}$/', $failureReasonCode) !== 1) {
                throw new BadRequestException(sprintf('"%s" is no failure reason code: upper case letters, digits and underscores, as RENDER_PROCESS_DIED', $failureReasonCode));
            }
        }
        $driveBlobDerivatives = new DriveBlobDerivatives();
        if (!$this->isAvailable()) {
            return $driveBlobDerivatives;
        }
        $driveBlobIds = array_values(array_unique(array_filter(array_map('intval', $driveBlobIds), static fn(int $driveBlobId): bool => $driveBlobId > 0)));
        $whereSql = '"state" = ? AND "variant" IN (' . static::buildPlaceholders(DriveBlobDerivative::JOB_VARIANTS) . ') AND "failureReasonCode" IN (' . implode(', ', array_fill(0, count($failureReasonCodes), '?')) . ')'
            . ($driveBlobIds !== [] ? ' AND "driveBlobId" IN (' . implode(', ', array_fill(0, count($driveBlobIds), '?')) . ')' : '');
        $whereParameters = [DriveBlobDerivative::STATE_FAILED, ...DriveBlobDerivative::JOB_VARIANTS, ...$failureReasonCodes, ...$driveBlobIds];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveBlobDerivativeModel::getTableName();
        if ($isDryRun) {
            $rows = $connection->fetchAllAssociative('SELECT "id", "driveBlobId", "kind", "failureReasonCode" FROM "' . $tableName . '" WHERE ' . $whereSql . ' ORDER BY "driveBlobId", "kind"', $whereParameters);
        } else {
            $resendSeconds = max(60, (int)(DriveServerSettings::get('settings.derivatives.pendingResendSeconds') ?? self::DEFAULT_PENDING_RESEND_SECONDS));
            $rows = $connection->fetchAllAssociative(
                'WITH "retried" AS (SELECT "id", "failureReasonCode" FROM "' . $tableName . '" WHERE ' . $whereSql . ' FOR UPDATE)
                 UPDATE "' . $tableName . '" t SET "state" = ?, "attempts" = 0, "failureReasonCode" = NULL, "failureDetail" = NULL, "failedAt" = NULL,
                    "updated" = NOW() - make_interval(secs => CAST(? AS integer))
                 FROM "retried" WHERE t."id" = "retried"."id"
                 RETURNING t."id", t."driveBlobId", t."kind", "retried"."failureReasonCode"',
                [...$whereParameters, DriveBlobDerivative::STATE_PENDING, $resendSeconds + 1]
            );
        }
        foreach ($rows as $row) {
            $driveBlobDerivative = new DriveBlobDerivative();
            $driveBlobDerivative->id = (int)$row['id'];
            $driveBlobDerivative->driveBlobId = (int)$row['driveBlobId'];
            $driveBlobDerivative->kind = (string)$row['kind'];
            $driveBlobDerivative->state = $isDryRun ? DriveBlobDerivative::STATE_FAILED : DriveBlobDerivative::STATE_PENDING;
            $driveBlobDerivative->failureReasonCode = (string)$row['failureReasonCode'];
            $driveBlobDerivatives->add($driveBlobDerivative);
        }
        return $driveBlobDerivatives;
    }

    /** The most blobs one `app:drive:renditions:retry-failed` run looks at without `--limit` */
    public const int DEFAULT_RENDITION_RETRY_LIMIT = 500;

    /**
     * Office documents whose PDF rendition failed before, converted again (`app:drive:renditions:retry-failed`): a
     * failure marker other than a transient one blocks the conversion for good, and the document's derivatives end
     * FAILED `OFFICE_UNCONVERTIBLE` ("the PDF rendition failed before") — after a fixed converter, a missing font, an
     * older setup. The markers cannot be listed cheaply (one object next to each blob), so the blobs come from the
     * FAILED `OFFICE_UNCONVERTIBLE` rows (oldest blob first, at most `$limit`) or from `$driveBlobIds`. For each blob
     * whose marker reason is one of `$markerReasonCodes` (empty: any, a blob without a marker included): the marker is
     * deleted, its FAILED `OFFICE_UNCONVERTIBLE` rows go back to PENDING (attempts 0) and its derivative job is sent
     * (after `derivatives.office.queueDelaySeconds`). `$isDryRun` reads only.
     *
     * @param string[] $markerReasonCodes
     * @param int[] $driveBlobIds
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function retryFailedOfficeRenditions(array $markerReasonCodes = [], array $driveBlobIds = [], int $limit = self::DEFAULT_RENDITION_RETRY_LIMIT, bool $isDryRun = false): DriveOfficeRenditionRetries
    {
        $markerReasonCodes = array_values(array_unique(array_filter(array_map('trim', $markerReasonCodes), static fn(string $code): bool => $code !== '')));
        foreach ($markerReasonCodes as $markerReasonCode) {
            if (preg_match('/^[A-Z][A-Z0-9_]{0,63}$/', $markerReasonCode) !== 1) {
                throw new BadRequestException(sprintf('"%s" is no rendition failure reason code: upper case letters, digits and underscores, as CONVERSION', $markerReasonCode));
            }
        }
        $driveOfficeRenditionRetries = new DriveOfficeRenditionRetries();
        if (!$this->isAvailable()) {
            return $driveOfficeRenditionRetries;
        }
        $limit = max(1, $limit);
        $driveBlobIds = array_values(array_unique(array_filter(array_map('intval', $driveBlobIds), static fn(int $driveBlobId): bool => $driveBlobId > 0)));
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveBlobDerivativeModel::getTableName();
        if ($driveBlobIds === []) {
            $driveBlobIds = array_map('intval', $connection->fetchFirstColumn(
                'SELECT "driveBlobId" FROM "' . $tableName . '" WHERE "state" = ? AND "failureReasonCode" = ? GROUP BY "driveBlobId" ORDER BY "driveBlobId" LIMIT ' . $limit,
                [DriveBlobDerivative::STATE_FAILED, DriveBlobDerivative::FAILURE_OFFICE_UNCONVERTIBLE]
            ));
        } else {
            $driveBlobIds = array_slice($driveBlobIds, 0, $limit);
        }
        $driveOfficeRenditionsService = $this->getDriveOfficeRenditionsService();
        $driveBlobsService = $this->getDriveBlobsService();
        foreach ($driveBlobIds as $driveBlobId) {
            $driveBlob = $driveBlobsService->find($driveBlobId, false);
            if (!$driveBlob instanceof DriveBlob) {
                continue;
            }
            $markerReasonCode = $driveOfficeRenditionsService->findFailureReasonCodeOfBlob($driveBlob);
            if ($markerReasonCodes !== [] && !in_array($markerReasonCode, $markerReasonCodes, true)) {
                continue;
            }
            $driveOfficeRenditionRetry = new DriveOfficeRenditionRetry();
            $driveOfficeRenditionRetry->driveBlobId = $driveBlobId;
            $driveOfficeRenditionRetry->markerReasonCode = $markerReasonCode;
            $driveOfficeRenditionRetry->resetDerivativeCount = $this->retryFailedDerivatives([DriveBlobDerivative::FAILURE_OFFICE_UNCONVERTIBLE], [$driveBlobId], $isDryRun)->count();
            if (!$isDryRun) {
                $driveOfficeRenditionRetry->isMarkerDeleted = $markerReasonCode !== null && $driveOfficeRenditionsService->deleteFailureMarkerOfBlob($driveBlob);
                if ($driveOfficeRenditionRetry->resetDerivativeCount > 0) {
                    $this->dispatchDerivationOfBlob($driveBlobId, $this->getOfficeQueueDelaySeconds());
                    $driveOfficeRenditionRetry->isJobRequested = true;
                }
            }
            $driveOfficeRenditionRetries->add($driveOfficeRenditionRetry);
        }
        return $driveOfficeRenditionRetries;
    }

    /**
     * The maintenance's backfill: released blobs without their derivatives get their rows and a job, at most
     * `backfill.ratePerMinute` × {@see MAINTENANCE_INTERVAL_MINUTES} blobs per run, Office documents last; answers the
     * blobs
     */
    protected function backfillReleasedPictures(): int
    {
        $ratePerMinute = max(0, (int)(DriveServerSettings::get('settings.derivatives.backfill.ratePerMinute') ?? self::DEFAULT_BACKFILL_RATE_PER_MINUTE));
        $limit = $ratePerMinute * self::MAINTENANCE_INTERVAL_MINUTES;
        if ($limit === 0) {
            return 0;
        }
        return $this->backfillDerivatives(self::SOURCE_FAMILIES, $limit)->countBlobs();
    }

    /**
     * Released blobs of the given source families ({@see SOURCE_FAMILIES}) without their derivatives get PENDING rows
     * and a job, at low priority ({@see PRIORITY_BACKFILL}), newest first, at most `$limit` blobs in all, the families in
     * the order of {@see SOURCE_FAMILIES} (Office documents last, their jobs behind the others by
     * `derivatives.office.queueDelaySeconds`). Office documents only where the tenant's switches allow them
     * ({@see findOfficeBackfillSkippedReason()}; the converter sandbox is checked where the job runs); then also those whose rows ended NOT_APPLICABLE `OFFICE_RENDITIONS_OFF` while
     * they were off. FAILED rows are never touched. A dry run writes and sends nothing and answers what a real run would
     * request. Nothing without the table, with derivatives off, or where derived objects may not be written (a dry run
     * still counts). `app:drive:derivatives:backfill`.
     *
     * @param string[] $sourceFamilies
     * @throws BadRequestException a family that is none of {@see SOURCE_FAMILIES}
     */
    public function backfillDerivatives(array $sourceFamilies, int $limit, bool $isDryRun = false): DriveBlobDerivativesBackfill
    {
        $driveBlobDerivativesBackfill = new DriveBlobDerivativesBackfill();
        $driveBlobDerivativesBackfill->isDryRun = $isDryRun;
        $sourceFamilies = array_values(array_unique(array_map(static fn(string $sourceFamily): string => strtoupper(trim($sourceFamily)), $sourceFamilies)));
        foreach ($sourceFamilies as $sourceFamily) {
            if (!in_array($sourceFamily, self::SOURCE_FAMILIES, true)) {
                throw new BadRequestException(sprintf('"%s" is no source family of derivatives: one of %s', $sourceFamily, implode(', ', self::SOURCE_FAMILIES)));
            }
        }
        if ($limit < 1 || !$this->isAvailable() || (!$isDryRun && !$this->getDriveBlobsService()->isDerivedObjectWriteAllowed())) {
            return $driveBlobDerivativesBackfill;
        }
        $remainingBlobs = $limit;
        foreach (self::SOURCE_FAMILIES as $sourceFamily) {
            if ($remainingBlobs < 1 || !in_array($sourceFamily, $sourceFamilies, true)) {
                continue;
            }
            if ($sourceFamily === self::SOURCE_FAMILY_OFFICE) {
                $officeBackfillSkippedReason = $this->findOfficeBackfillSkippedReason();
                if ($officeBackfillSkippedReason !== null) {
                    $driveBlobDerivativesBackfill->officeSkippedReason = $officeBackfillSkippedReason;
                    continue;
                }
            }
            $rows = $this->findBlobsWithoutDerivativesOfSourceFamily($sourceFamily, $remainingBlobs);
            $requestedBlobIds = [];
            foreach ($rows as $row) {
                if ($isDryRun || $this->requestBackfillOfBlob((int)$row['id'], (int)$row['driveSpaceId'], $sourceFamily)) {
                    $requestedBlobIds[] = (int)$row['id'];
                }
            }
            $driveBlobDerivativesBackfill->addBlobsOfSourceFamily($sourceFamily, $requestedBlobIds);
            $remainingBlobs -= count($rows);
        }
        return $driveBlobDerivativesBackfill;
    }

    /**
     * Released blobs of a source family that lack the rows of its kinds (Office: or whose rows ended NOT_APPLICABLE
     * `OFFICE_RENDITIONS_OFF`), newest first
     *
     * @return array<int, array<string, mixed>> rows `id`, `driveSpaceId`
     */
    protected function findBlobsWithoutDerivativesOfSourceFamily(string $sourceFamily, int $limit): array
    {
        $contentTypeSql = 'lower(split_part("blob"."contentType", \';\', 1))';
        $kind = $sourceFamily === self::SOURCE_FAMILY_TEXT ? DriveBlobDerivative::KIND_EXCERPT : DriveBlobDerivative::KIND_THUMBNAIL;
        $missingRowSql = 'NOT EXISTS (SELECT 1 FROM "' . DBDriveBlobDerivativeModel::getTableName() . '" "derivative"
            WHERE "derivative"."driveBlobId" = "blob"."id" AND "derivative"."kind" = ? AND "derivative"."variant" = ?)';
        $missingRowParameters = [$kind, DriveBlobDerivative::findVariantOfKind($kind)];
        [$familySql, $familyParameters] = match ($sourceFamily) {
            self::SOURCE_FAMILY_PICTURE => [
                $contentTypeSql . ' IN (' . static::buildPlaceholders(self::PICTURE_SOURCE_CONTENT_TYPES) . ') AND ' . $missingRowSql,
                [...self::PICTURE_SOURCE_CONTENT_TYPES, ...$missingRowParameters],
            ],
            self::SOURCE_FAMILY_PDF => [
                $contentTypeSql . ' IN (' . static::buildPlaceholders(self::PDF_SOURCE_CONTENT_TYPES) . ') AND "blob"."sizeBytes" <= ? AND ' . $missingRowSql,
                [...self::PDF_SOURCE_CONTENT_TYPES, $this->getMaxPdfSourceBytes(), ...$missingRowParameters],
            ],
            self::SOURCE_FAMILY_OFFICE => [
                $contentTypeSql . ' IN (' . static::buildPlaceholders(self::OFFICE_SOURCE_CONTENT_TYPES) . ') AND "blob"."sizeBytes" <= ? AND (' . $missingRowSql . '
                    OR EXISTS (SELECT 1 FROM "' . DBDriveBlobDerivativeModel::getTableName() . '" "switchedOff"
                        WHERE "switchedOff"."driveBlobId" = "blob"."id" AND "switchedOff"."state" = ? AND "switchedOff"."failureReasonCode" = ?))',
                [...self::OFFICE_SOURCE_CONTENT_TYPES, $this->getMaxOfficeSourceBytes(), ...$missingRowParameters, DriveBlobDerivative::STATE_NOT_APPLICABLE, DriveBlobDerivative::FAILURE_OFFICE_RENDITIONS_OFF],
            ],
            default => [
                '((' . $contentTypeSql . ' LIKE ? AND ' . $contentTypeSql . ' NOT IN (' . static::buildPlaceholders(UntrustedContentHeaders::ACTIVE_CONTENT_TYPES) . '))
                    OR ' . $contentTypeSql . ' IN (' . static::buildPlaceholders(DriveContentGrantsService::TEXT_INLINE_SOURCE_CONTENT_TYPES) . ')) AND ' . $missingRowSql,
                ['text/%', ...UntrustedContentHeaders::ACTIVE_CONTENT_TYPES, ...DriveContentGrantsService::TEXT_INLINE_SOURCE_CONTENT_TYPES, ...$missingRowParameters],
            ],
        };
        return EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'SELECT "blob"."id", "blob"."driveSpaceId" FROM "' . DBDriveBlobModel::getTableName() . '" "blob"
             WHERE "blob"."state" = ? AND ' . $familySql . '
             ORDER BY "blob"."id" DESC LIMIT ' . max(1, $limit),
            [DriveBlob::STATE_RELEASED, ...$familyParameters]
        );
    }

    /**
     * The rows and the job of one blob of the backfill (Office: less priority, its job delayed, rows of a time when
     * renditions were off made PENDING again); answers whether a job was sent
     */
    protected function requestBackfillOfBlob(int $driveBlobId, int $driveSpaceId, string $sourceFamily): bool
    {
        $isOffice = $sourceFamily === self::SOURCE_FAMILY_OFFICE;
        $priority = $isOffice ? self::PRIORITY_BACKFILL - self::OFFICE_PRIORITY_OFFSET : self::PRIORITY_BACKFILL;
        $changedRows = $this->createPendingRowsOfBlob($driveBlobId, $driveSpaceId, $priority, static::findKindsOfSourceFamily($sourceFamily));
        if ($isOffice) {
            $changedRows += (int)EntityManagerFactory::getInstance()->getConnection()->executeStatement(
                'UPDATE "' . DBDriveBlobDerivativeModel::getTableName() . '" SET "state" = ?, "attempts" = 0, "priority" = ?, "failureReasonCode" = NULL,
                    "failureDetail" = NULL, "failedAt" = NULL, "updated" = NOW()
                 WHERE "driveBlobId" = ? AND "state" = ? AND "failureReasonCode" = ?',
                [DriveBlobDerivative::STATE_PENDING, $priority, $driveBlobId, DriveBlobDerivative::STATE_NOT_APPLICABLE, DriveBlobDerivative::FAILURE_OFFICE_RENDITIONS_OFF]
            );
        }
        if ($changedRows === 0) {
            return false;
        }
        $this->dispatchDerivationOfBlob($driveBlobId, $isOffice ? $this->getOfficeQueueDelaySeconds() : 0);
        return true;
    }

    /** `?, ?, …` for the values of an IN list */
    protected static function buildPlaceholders(array $values): string
    {
        return implode(', ', array_fill(0, max(1, count($values)), '?'));
    }

    public function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    public function getDriveContentGrantsService(): DriveContentGrantsService
    {
        /** @var DriveContentGrantsService $driveContentGrantsService */
        $driveContentGrantsService = DDDService::instance()->getService(DriveContentGrantsService::class);
        return $driveContentGrantsService;
    }

    public function getDriveConverterIsolationService(): DriveConverterIsolationService
    {
        /** @var DriveConverterIsolationService $driveConverterIsolationService */
        $driveConverterIsolationService = DDDService::instance()->getService(DriveConverterIsolationService::class);
        return $driveConverterIsolationService;
    }

    public function getDriveOfficeRenditionsService(): DriveOfficeRenditionsService
    {
        /** @var DriveOfficeRenditionsService $driveOfficeRenditionsService */
        $driveOfficeRenditionsService = DDDService::instance()->getService(DriveOfficeRenditionsService::class);
        return $driveOfficeRenditionsService;
    }

    public function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }
}
