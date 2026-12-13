<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentDelivery;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivatives;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivativesMaintenance;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\MessageHandlers\DriveDeriveBlobMessage;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivative;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivativeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivatives;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;
use DDD\Infrastructure\Untrusted\SvgRasterizer;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use DDD\Modules\CloudDriveServer\Exceptions\DriveDerivativeSourceException;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use Imagick;
use InvalidArgumentException;
use Throwable;

/**
 * The derivatives of a blob ({@see DriveBlobDerivative}): the WebP pictures of a released picture (JPEG, PNG, GIF,
 * WebP, HEIC through the pinned decoder; SVG sanitised and drawn by rsvg-convert, never by ImageMagick), made in a job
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

    /** @var array<string, array{longEdge: int, quality: int}> Defaults of `derivatives.kinds` */
    public const array DEFAULT_KIND_SETTINGS = [
        DriveBlobDerivative::KIND_THUMBNAIL => ['longEdge' => 320, 'quality' => 80],
        DriveBlobDerivative::KIND_TILE => ['longEdge' => 960, 'quality' => 82],
        DriveBlobDerivative::KIND_PREVIEW => ['longEdge' => 2048, 'quality' => 85],
    ];

    public const int DEFAULT_MAX_SOURCE_BYTES = 64 * 1024 * 1024;

    public const int DEFAULT_MAX_SOURCE_PIXELS = 50000000;

    public const int DEFAULT_URL_WINDOW_SECONDS = 3600;

    public const int DEFAULT_BACKFILL_RATE_PER_MINUTE = 20;

    public const int DEFAULT_PENDING_RESEND_SECONDS = 900;

    public const int DEFAULT_MAX_ATTEMPTS = 5;

    /** @var int The minutes between two maintenance runs (the loop's 900 s): the backfill sends ratePerMinute times this */
    public const int MAINTENANCE_INTERVAL_MINUTES = 15;

    /** @var int A RUNNING row older than this lost its job (a killed worker) and goes back to PENDING */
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

    public function getMaxSourcePixels(): int
    {
        return (int)(DriveServerSettings::get('settings.derivatives.maxSourcePixels') ?? self::DEFAULT_MAX_SOURCE_PIXELS);
    }

    /** `derivatives.urlWindowSeconds`: the longest a browser may keep a derivative (1 h at most) */
    public function getUrlWindowSeconds(): int
    {
        return min(3600, max(60, (int)(DriveServerSettings::get('settings.derivatives.urlWindowSeconds') ?? self::DEFAULT_URL_WINDOW_SECONDS)));
    }

    /**
     * After a blob's release: PENDING rows of the picture kinds and one job, for a released picture whose rows do not
     * exist yet. Nothing when derivatives are off, the table is missing, the blob is no released picture, or this
     * environment may not write derived objects. Never throws (a failure is logged; the maintenance sends it later).
     * Answers whether a job was sent.
     */
    public function requestDerivativesOfBlob(DriveBlob $driveBlob, int $priority = self::PRIORITY_RELEASE): bool
    {
        try {
            if ($driveBlob->state !== DriveBlob::STATE_RELEASED || !static::isPictureSourceContentType($driveBlob->contentType)
                || !$this->isAvailable() || !$this->getDriveBlobsService()->isDerivedObjectWriteAllowed()
            ) {
                return false;
            }
            if ($this->createPendingRowsOfBlob((int)$driveBlob->id, (int)$driveBlob->driveSpaceId, $priority) === 0) {
                return false;
            }
            $this->dispatchDerivationOfBlob((int)$driveBlob->id);
            return true;
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] derivatives of a blob could not be requested', [
                'driveBlobId' => (int)($driveBlob->id ?? 0),
                'error' => mb_substr($throwable->getMessage(), 0, 500),
            ]);
            return false;
        }
    }

    /** The PENDING rows of the picture kinds a blob does not have yet; answers how many were created */
    protected function createPendingRowsOfBlob(int $driveBlobId, int $driveSpaceId, int $priority): int
    {
        $values = [];
        $parameters = [];
        foreach (DriveBlobDerivative::PICTURE_KINDS as $kind) {
            $values[] = '(?, ?, ?, ?, ?, ?, 0, NOW(), NOW())';
            array_push($parameters, $driveSpaceId, $driveBlobId, $kind, DriveBlobDerivative::VARIANT_WEBP, DriveBlobDerivative::STATE_PENDING, $priority);
        }
        return (int)EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'INSERT INTO "' . DBDriveBlobDerivativeModel::getTableName() . '" ("driveSpaceId", "driveBlobId", "kind", "variant", "state", "priority", "attempts", "created", "updated")
             VALUES ' . implode(', ', $values) . '
             ON CONFLICT ("driveBlobId", "kind", "variant") DO NOTHING',
            $parameters
        );
    }

    /** Sends the job of a blob's derivatives (transport `drive_render`) */
    public function dispatchDerivationOfBlob(int $driveBlobId): void
    {
        (new DriveDeriveBlobMessage($driveBlobId))->dispatch();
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
        $claimedKinds = $this->claimPendingKindsOfBlob($driveBlobId);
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
             WHERE "driveBlobId" = ? AND "variant" = ? AND "state" = ? RETURNING "kind"',
            [DriveBlobDerivative::STATE_RUNNING, $driveBlobId, DriveBlobDerivative::VARIANT_WEBP, DriveBlobDerivative::STATE_PENDING]
        );
        return array_values(array_intersect(DriveBlobDerivative::PICTURE_KINDS, array_map('strval', $claimedRows)));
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
     * The first frame of a raster picture, upright, without metadata (the colour profile stays): pixels checked from
     * the header first; a JPEG is decoded at a reduced size when it is far larger than the largest kind.
     *
     * @throws DriveDerivativeSourceException
     */
    protected function decodeRasterFile(string $filePath): Imagick
    {
        $imagick = null;
        try {
            $pingedImagick = RasterImageDecoder::readFirstFrameOfFile($filePath, null, true);
            $width = (int)$pingedImagick->getImageWidth();
            $height = (int)$pingedImagick->getImageHeight();
            $pingedImagick->clear();
            if ($width < 1 || $height < 1) {
                throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_UNDECODABLE, 'the picture has no size');
            }
            if ($width * $height > $this->getMaxSourcePixels()) {
                throw DriveDerivativeSourceException::withReason(DriveBlobDerivative::FAILURE_TOO_MANY_PIXELS, sprintf('%d x %d pixels, at most %d', $width, $height, $this->getMaxSourcePixels()));
            }
            $imagick = new Imagick();
            if (RasterImageDecoder::detectFormatOfFile($filePath) === RasterImageDecoder::FORMAT_JPEG) {
                // libjpeg decodes at 1/2, 1/4 or 1/8 while the result stays at least this large
                $decodeEdgePixels = 2 * $this->getLongEdgeOfKind(DriveBlobDerivative::KIND_PREVIEW);
                $imagick->setOption('jpeg:size', $decodeEdgePixels . 'x' . $decodeEdgePixels);
            }
            RasterImageDecoder::readFirstFrameOfFile($filePath, $imagick);
            return $this->prepareDecodedPicture($imagick);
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
                self::GENERATOR_VERSION, $driveBlobId, $driveBlobDerivative->kind, DriveBlobDerivative::VARIANT_WEBP,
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
             WHERE "driveBlobId" = ? AND "variant" = ? AND "kind" IN (' . implode(', ', array_fill(0, count($kinds), '?')) . ')',
            [
                $isNotApplicable ? DriveBlobDerivative::STATE_NOT_APPLICABLE : DriveBlobDerivative::STATE_FAILED,
                $failureReasonCode, mb_substr($failureDetail, 0, self::MAX_FAILURE_DETAIL_LENGTH), self::GENERATOR_VERSION,
                $driveBlobId, DriveBlobDerivative::VARIANT_WEBP, ...$kinds,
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
                 WHERE "driveBlobId" = ? AND "variant" = ? AND "state" = ? AND "kind" IN (' . implode(', ', array_fill(0, count($kinds), '?')) . ')',
                [DriveBlobDerivative::STATE_PENDING, $driveBlobId, DriveBlobDerivative::VARIANT_WEBP, DriveBlobDerivative::STATE_RUNNING, ...$kinds]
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
             WHERE "variant" = ? AND "driveBlobId" IN (' . implode(', ', array_fill(0, count($driveBlobIds), '?')) . ')',
            [DriveBlobDerivative::VARIANT_WEBP, ...$driveBlobIds]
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
        $driveContentGrant = new DriveContentGrant();
        $driveContentGrant->driveNodeId = $driveContentDelivery->driveNodeId;
        $driveContentGrant->driveFileVersionId = $driveContentDelivery->driveFileVersionId;
        $driveContentGrant->purpose = DriveContentGrant::PURPOSE_THUMBNAIL;
        $driveContentGrant->contentType = self::CONTENT_TYPE_WEBP;
        $driveContentGrant->expiresAt = DateTime::fromTimestamp($driveDeliveryToken->expiresAt);
        $driveContentTokensService = $this->getDriveContentTokensService();
        $driveContentGrant->url = $driveContentTokensService->buildDeliveryUrl($driveContentTokensService->createDeliveryToken($driveDeliveryToken));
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
     * are sent again (FAILED after `maxAttempts` jobs); released pictures without derivatives get them, at most
     * `backfill.ratePerMinute` × 15 blobs per run. FAILED rows are never touched. Nothing without the table or with
     * derivatives off; nothing written where derived objects may not be written.
     */
    public function runMaintenance(): DriveBlobDerivativesMaintenance
    {
        $driveBlobDerivativesMaintenance = new DriveBlobDerivativesMaintenance();
        if (!$this->isAvailable() || !$this->getDriveBlobsService()->isDerivedObjectWriteAllowed()) {
            return $driveBlobDerivativesMaintenance;
        }
        $driveBlobDerivativesMaintenance->deletedBlobs = $this->sweepDerivativesOfUnreleasedBlobs();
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
        $connection->executeStatement(
            'UPDATE "' . $tableName . '" SET "state" = ?, "updated" = NOW() WHERE "state" = ? AND "updated" < NOW() - make_interval(secs => ?)',
            [DriveBlobDerivative::STATE_PENDING, DriveBlobDerivative::STATE_RUNNING, self::RUNNING_STALE_SECONDS]
        );
        $maxAttempts = max(1, (int)(DriveServerSettings::get('settings.derivatives.maxAttempts') ?? self::DEFAULT_MAX_ATTEMPTS));
        $driveBlobDerivativesMaintenance->exhaustedRows = (int)$connection->executeStatement(
            'UPDATE "' . $tableName . '" SET "state" = ?, "failureReasonCode" = ?, "failureDetail" = ?, "failedAt" = NOW(), "updated" = NOW()
             WHERE "state" = ? AND "attempts" >= ?',
            [DriveBlobDerivative::STATE_FAILED, DriveBlobDerivative::FAILURE_ATTEMPTS_EXHAUSTED, sprintf('%d jobs ended without a result', $maxAttempts), DriveBlobDerivative::STATE_PENDING, $maxAttempts]
        );
        $resendSeconds = max(60, (int)(DriveServerSettings::get('settings.derivatives.pendingResendSeconds') ?? self::DEFAULT_PENDING_RESEND_SECONDS));
        $driveBlobIds = $connection->fetchFirstColumn(
            'SELECT "driveBlobId" FROM "' . $tableName . '" WHERE "state" = ? AND "updated" < NOW() - make_interval(secs => ?)
             GROUP BY "driveBlobId" ORDER BY MAX("priority") DESC, MIN("updated") LIMIT ' . self::MAINTENANCE_BATCH_ROWS,
            [DriveBlobDerivative::STATE_PENDING, $resendSeconds]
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

    /** Released pictures without a THUMBNAIL row get their rows and a job; answers the blobs */
    protected function backfillReleasedPictures(): int
    {
        $ratePerMinute = max(0, (int)(DriveServerSettings::get('settings.derivatives.backfill.ratePerMinute') ?? self::DEFAULT_BACKFILL_RATE_PER_MINUTE));
        $limit = $ratePerMinute * self::MAINTENANCE_INTERVAL_MINUTES;
        if ($limit === 0) {
            return 0;
        }
        $rows = EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'SELECT "blob"."id", "blob"."driveSpaceId" FROM "' . DBDriveBlobModel::getTableName() . '" "blob"
             WHERE "blob"."state" = ? AND lower(split_part("blob"."contentType", \';\', 1)) IN (' . implode(', ', array_fill(0, count(self::PICTURE_SOURCE_CONTENT_TYPES), '?')) . ')
               AND NOT EXISTS (SELECT 1 FROM "' . DBDriveBlobDerivativeModel::getTableName() . '" "derivative"
                               WHERE "derivative"."driveBlobId" = "blob"."id" AND "derivative"."kind" = ? AND "derivative"."variant" = ?)
             ORDER BY "blob"."id" DESC LIMIT ' . $limit,
            [DriveBlob::STATE_RELEASED, ...self::PICTURE_SOURCE_CONTENT_TYPES, DriveBlobDerivative::KIND_THUMBNAIL, DriveBlobDerivative::VARIANT_WEBP]
        );
        $backfilledBlobs = 0;
        foreach ($rows as $row) {
            if ($this->createPendingRowsOfBlob((int)$row['id'], (int)$row['driveSpaceId'], self::PRIORITY_BACKFILL) > 0) {
                $this->dispatchDerivationOfBlob((int)$row['id']);
                $backfilledBlobs++;
            }
        }
        return $backfilledBlobs;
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

    public function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }
}
