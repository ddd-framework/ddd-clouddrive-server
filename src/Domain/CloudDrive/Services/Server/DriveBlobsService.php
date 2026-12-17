<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\MessageHandlers\DriveIngestBlobMessage;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantIsolationException;
use DDD\Infrastructure\ObjectStorage\ObjectStorageByteRange;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\CloudDrive\Entities\Server\Uploads\DriveUploadObject;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceConflictException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceNotFoundException;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlobs;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveHashingChunkReader;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveHeadTypeCheck;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveScanResult;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceUsage;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceUsages;
use DDD\Domain\CloudDrive\Entities\TypePolicies\DriveTypePolicy;
use DDD\Domain\Common\Entities\MediaItems\AIImageDigitalSourceType;
use DDD\Domain\Common\Entities\MediaItems\AIImageKind;
use DDD\Domain\CloudDrive\Entities\Server\Uploads\DriveTransferSettings;
use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadRequest;
use DDD\Domain\CloudDrive\Entities\Server\Uploads\DriveUploadReservation;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveUploadToken;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlob;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobs;
use DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\WorkingCopies\DBDriveWorkingCopyEntryModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Nodes\DBDriveNode;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineQueryBuilder;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersion;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;
use DDD\Infrastructure\ObjectStorage\ObjectStorageSettings;
use DDD\Infrastructure\ObjectStorage\ObjectStorageUploadedPart;
use DDD\Domain\Base\Repo\DB\Doctrine\DoctrineEntityRegistry;
use DDD\Infrastructure\ObjectStorage\StreamingObjectStorage;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantStoragePrefix;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\ObjectStorageService;
use DDD\Infrastructure\Untrusted\RasterImageDecoder;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;
use finfo;
use Throwable;

/**
 * The bytes of a space: reserving an upload against the quota, the presigned requests (create-only, MD5-verified), the
 * completion the server does itself, the ingest (SHA-256 from the stored bytes, the malware scan, dedup inside the
 * space) and the sweep of what nothing references. PHP never proxies bytes except during the ingest's read.
 *
 * Write-once: every blob gets a key of its own (`<space>/<blob id>-<random>`), a presigned PUT carries
 * `If-None-Match: *`, and a multipart upload is completed only by the server and only onto a key without an object
 * (stores ignore `If-None-Match` on the completion).
 *
 * @method DriveBlob|null find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DBDriveBlob getEntityRepoClassInstance()
 * @method DBDriveBlobs getEntitySetRepoClassInstance()
 */
class DriveBlobsService extends EntitiesService
{
    /** Multi-tenant: the store of the tenant generation {@see $tenantObjectStorageKey} (`<tenant>@<generation>`) */
    protected ?ObjectStorage $tenantObjectStorage = null;

    protected ?string $tenantObjectStorageKey = null;

    /** A working copy's runner (presigned, server side) sends uploads from this size in parts */
    public const int RUNNER_MULTIPART_THRESHOLD_BYTES = 64 * 1024 * 1024;

    /** @var int The chunks a blob above the scan limit is hashed in, straight from the store (never a local copy) */
    public const int STREAMED_HASH_CHUNK_BYTES = 8 * 1024 * 1024;

    /** The longest wait of K11's `scanWaitSeconds` in multi-tenant mode (§3.3.17) */
    public const int MAX_SCAN_WAIT_SECONDS = 10;

    public const int SCAN_WAIT_POLL_MICROSECONDS = 200000;

    /** @var int The first bytes the type rules read of a blob that is not fetched whole */
    public const int CONTENT_HEAD_BYTES = 65536;

    /**
     * @var int The largest picture whose bytes the ingest reads for the AI mark ({@see measurePictureOfFile()}); a
     *     larger one keeps `aiImageKind` null (a reader falls back to the bytes it reads anyway)
     */
    public const int PICTURE_AI_MARK_MAX_BYTES = 25 * 1024 * 1024;

    /** @var string[] The blob columns {@see measurePictureOfFile()} sets, written with the ingest's other columns */
    public const array PICTURE_FACT_COLUMNS = ['imageWidth', 'imageHeight', 'aiImageKind'];

    public const DEFAULT_ENTITY_CLASS = DriveBlob::class;

    /** @var string The object store of the file bytes when `CloudDrive.Server.settings.objectStorageName` is not set */
    public const string DEFAULT_OBJECT_STORAGE_NAME = 'clouddrive';

    public const int MAX_PARTS = 10000;
    public const int MIN_PART_BYTES = 5 * 1024 * 1024;

    /** @var string The start of a blob's state reason when the type policy blocked it (not the malware scan) */
    public const string TYPE_POLICY_REFUSAL_PREFIX = DriveBlob::STATE_REASON_TYPE_POLICY_PREFIX;

    /** @var string What libmagic answers for empty content */
    public const string EMPTY_CONTENT_TYPE = 'application/x-empty';

    /** @var int The first bytes read from the store to tell a stored blob's type */
    public const int CONTENT_TYPE_DETECTION_HEAD_BYTES = 8192;

    /** @var string[] Text subtypes by extension, used only when the bytes are plain text */
    public const array TEXT_CONTENT_TYPES_BY_EXTENSION = [
        'md' => 'text/markdown',
        'markdown' => 'text/markdown',
        'txt' => 'text/plain',
        'log' => 'text/plain',
        'csv' => 'text/csv',
        'tsv' => 'text/tab-separated-values',
        'json' => 'application/json',
        'ndjson' => 'application/x-ndjson',
        'jsonl' => 'application/x-ndjson',
        'yaml' => 'application/yaml',
        'yml' => 'application/yaml',
    ];

    /** @var string[] What libmagic answers for a ZIP container whose office format it does not name */
    public const array ZIP_CONTENT_TYPES = ['application/zip', 'application/x-zip-compressed', 'application/octet-stream+zip'];

    /** @var string[] Office and ODF types by extension, used only when the bytes are a ZIP container */
    public const array CONTAINER_CONTENT_TYPES_BY_EXTENSION = [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
    ];

    /**
     * Reserves an upload into a space: checks the largest file, reserves the bytes against the quota and answers how to
     * send them. Known content (same SHA-256, released in the space) needs no upload.
     *
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function reserveUpload(DriveSpace $driveSpace, DriveUploadRequest $driveUploadRequest, string $initialState = DriveBlob::STATE_UPLOADING, bool $withPresignedRequests = false): DriveUploadReservation
    {
        $sizeBytes = $driveUploadRequest->sizeBytes;
        if ($sizeBytes < 0) {
            throw new BadRequestException('The size of an upload cannot be negative.');
        }
        if ($sizeBytes > $driveSpace->getEffectiveMaxFileSizeBytes()) {
            throw new BadRequestException(sprintf('The file is larger than the largest file this space takes (%d bytes).', $driveSpace->getEffectiveMaxFileSizeBytes()));
        }
        $driveTypePolicy = $this->getDriveTypePoliciesService()->buildTypePolicyForSpace($driveSpace, $this->getDriveSpacesService()->getCurrentAudience());
        $typePolicyRefusalReason = $driveTypePolicy->findSizeRefusalReason($sizeBytes)
            ?? $driveTypePolicy->findAnnouncedContentTypeRefusalReason($driveUploadRequest->contentType)
            ?? ($driveUploadRequest->fileName !== null ? $driveTypePolicy->findFileNameRefusalReason(DriveTypePolicy::sanitizeFileName($driveUploadRequest->fileName)) : null);
        if ($typePolicyRefusalReason !== null) {
            throw new BadRequestException('Not taken: ' . $typePolicyRefusalReason . '.');
        }
        if ($driveUploadRequest->idempotencyKey !== null) {
            $existingBlob = $this->findBlobByIdempotencyKey($driveSpace, $driveUploadRequest->idempotencyKey);
            if ($existingBlob !== null && $this->isBlobResumable($existingBlob, $sizeBytes)) {
                return $this->buildReservation($existingBlob, null, $withPresignedRequests);
            }
        }
        if ($driveUploadRequest->sha256 !== null && preg_match('/^[0-9a-f]{64}$/', $driveUploadRequest->sha256) === 1) {
            $releasedBlob = $this->findReleasedBlobBySha256((int)$driveSpace->id, $driveUploadRequest->sha256);
            if ($releasedBlob !== null && (int)$releasedBlob->sizeBytes === $sizeBytes) {
                $driveUploadReservation = new DriveUploadReservation();
                $driveUploadReservation->driveBlobId = (int)$releasedBlob->id;
                $driveUploadReservation->sizeBytes = $sizeBytes;
                $driveUploadReservation->isContentKnown = true;
                return $driveUploadReservation;
            }
        }
        if (!$this->getDriveSpacesService()->reserveBytes($driveSpace, $sizeBytes)) {
            throw new BadRequestException('The space is full: this upload would exceed its quota.');
        }
        $driveBlob = DriveBlob::newInstance();
        $driveBlob->driveSpaceId = (int)$driveSpace->id;
        $driveBlob->state = $initialState;
        $driveBlob->sizeBytes = $sizeBytes;
        $driveBlob->contentType = $driveUploadRequest->contentType;
        $driveBlob->contentMd5 = $driveUploadRequest->contentMd5;
        $driveBlob->sha256 = $driveUploadRequest->sha256;
        $driveBlob->idempotencyKey = $driveUploadRequest->idempotencyKey;
        $driveBlob->storageKey = 'pending/' . bin2hex(random_bytes(16));
        $driveBlob->expiresAt = DateTime::fromTimestamp(time() + 3600 * (int)DriveServerSettings::get('settings.unfinishedUploadExpiryHours'));
        try {
            /** @var DriveBlob $driveBlob */
            $driveBlob = $driveBlob->update();
            $driveBlob->storageKey = static::buildStorageKey((int)$driveSpace->id, (int)$driveBlob->id);
            // a client sends parts above singlePartMaxBytes; the runner keeps its presigned threshold (protocol unchanged)
            $multipartAboveBytes = $withPresignedRequests
                ? (int)(DriveServerSettings::get('settings.multipartThresholdBytes') ?: self::RUNNER_MULTIPART_THRESHOLD_BYTES) - 1
                : DriveTransferSettings::fromConfig()->singlePartMaxBytes;
            if ($sizeBytes > $multipartAboveBytes) {
                $driveBlob->multipartUploadId = $this->getObjectStorage()->createMultipartUpload($driveBlob->storageKey, $driveBlob->contentType);
            }
            $driveBlob->updatePartialIgnoringRights('storageKey', 'multipartUploadId');
        } catch (Throwable $throwable) {
            $this->getDriveSpacesService()->releaseBytes($driveSpace, $sizeBytes);
            throw $throwable;
        }
        return $this->buildReservation($driveBlob, null, $withPresignedRequests);
    }

    /**
     * How to send the bytes of a reserved upload (again, e.g. to resume one): the service's byte routes with an upload
     * token (docs/api.md F1-F4): `uploadUrl` for one PUT, `partUploadUrlPrefix` for parts; a resumed multipart upload
     * answers the parts the store holds already (`uploadedPartNumbers`). No presigned store request ever leaves the
     * service (files only through the service). `$isForRunner` keeps the runner's multipart threshold only.
     *
     * @param int[]|null $partNumbers unused (kept for the callers of the copied code)
     */
    public function buildReservation(DriveBlob $driveBlob, ?array $partNumbers = null, bool $isForRunner = false): DriveUploadReservation
    {
        $driveUploadReservation = new DriveUploadReservation();
        $driveUploadReservation->driveBlobId = (int)$driveBlob->id;
        $driveUploadReservation->sizeBytes = (int)$driveBlob->sizeBytes;
        if ($driveBlob->state !== DriveBlob::STATE_UPLOADING && $driveBlob->state !== DriveBlob::STATE_STAGED) {
            $driveUploadReservation->isContentKnown = true;
            return $driveUploadReservation;
        }
        if ($driveBlob->state === DriveBlob::STATE_STAGED) {
            // a staged blob is uploaded through the working copy's routes (I16-I18); here only its facts
            return $driveUploadReservation;
        }
        $lifetimeSeconds = max(60, (int)(DriveServerSettings::get('settings.uploadUrlLifetimeSeconds') ?: 3600));
        $partCount = 0;
        if ($driveBlob->multipartUploadId !== null) {
            $partSizeBytes = $this->findPartSizeBytes((int)$driveBlob->sizeBytes);
            $partCount = max(1, (int)ceil((int)$driveBlob->sizeBytes / $partSizeBytes));
            $driveUploadReservation->isMultipart = true;
            $driveUploadReservation->partSizeBytes = $partSizeBytes;
            $driveUploadReservation->partCount = $partCount;
            $driveUploadReservation->uploadedPartNumbers = array_map(
                static fn (ObjectStorageUploadedPart $uploadedPart): int => $uploadedPart->partNumber,
                $this->getObjectStorage()->listUploadedParts((string)$driveBlob->storageKey, (string)$driveBlob->multipartUploadId)->getElements()
            );
        }
        $driveUploadToken = new DriveUploadToken();
        $driveUploadToken->driveBlobId = (int)$driveBlob->id;
        $driveUploadToken->driveSpaceId = (int)$driveBlob->driveSpaceId;
        $driveUploadToken->principalKey = DriveCallContextService::instance()->getPrincipalKey();
        $driveUploadToken->sizeBytes = (int)$driveBlob->sizeBytes;
        $driveUploadToken->partCount = $partCount;
        $driveUploadToken->expiresAt = time() + $lifetimeSeconds;
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        $contentPathPrefix = $driveContentTokensService->getContentPathPrefix();
        $driveUploadReservation->uploadToken = $driveContentTokensService->createUploadToken($driveUploadToken);
        $driveUploadReservation->uploadUrlExpiresAt = DateTime::fromTimestamp($driveUploadToken->expiresAt);
        if ($partCount > 0) {
            $driveUploadReservation->partUploadUrlPrefix = $contentPathPrefix . '/uploads/parts';
        } else {
            $driveUploadReservation->uploadUrl = $contentPathPrefix . '/uploads/content';
        }
        return $driveUploadReservation;
    }

    /**
     * The job of {@see \DDD\Domain\CloudDrive\MessageHandlers\DriveIngestBlobMessage}: the scan and type policy of a
     * completed blob without a version (K11 in multi-tenant mode), in an ingest consumer. A blob already RELEASED or
     * BLOCKED, or gone, is left as it is.
     *
     * @throws InternalErrorException
     */
    public function ingestCompletedBlobOfJob(int $driveBlobId, ?string $fileName, string $audience): ?DriveBlob
    {
        return $this->ingestCompletedBlobOfJobWithScanChoice($driveBlobId, $fileName, $audience, true);
    }

    /**
     * {@see ingestCompletedBlobOfJob()} with K11's `isScanned`: false releases the blob after the type policy without
     * the malware scan, and only for a blob of an EXTERNAL space (any other space's blob is scanned whatever the job
     * says).
     *
     * @throws InternalErrorException
     */
    public function ingestCompletedBlobOfJobWithScanChoice(int $driveBlobId, ?string $fileName, string $audience, bool $isScanned): ?DriveBlob
    {
        $driveBlob = $this->find($driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob || in_array($driveBlob->state, [DriveBlob::STATE_RELEASED, DriveBlob::STATE_BLOCKED, DriveBlob::STATE_PURGING], true)) {
            return $driveBlob instanceof DriveBlob ? $driveBlob : null;
        }
        $driveSpace = $this->getDriveSpacesService()->find((int)$driveBlob->driveSpaceId, false);
        $driveTypePolicy = $driveSpace instanceof DriveSpace ? $this->getDriveTypePoliciesService()->buildTypePolicyForSpace($driveSpace, $audience) : null;
        $isScanned = $isScanned || !($driveSpace instanceof DriveSpace && $driveSpace->isExternal());
        return $this->ingestBlob($driveBlob, $isScanned, $driveTypePolicy, $fileName);
    }

    /**
     * The upload's bytes arrived: the server completes a multipart upload (never onto an existing object), reads the
     * stored size and compares it with the announced one. Answers the blob in the state `$nextState` (PENDING for a
     * version, STAGED for a working copy).
     *
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function completeUpload(DriveBlob $driveBlob, string $nextState = DriveBlob::STATE_PENDING): DriveBlob
    {
        if ($driveBlob->state !== DriveBlob::STATE_UPLOADING) {
            return $driveBlob;
        }
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveBlob->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $this->getDriveTransactionsService()->runInTransaction($this->completeLockedUpload(...), $driveBlob, $nextState);
        if ($driveBlob->state === DriveBlob::STATE_FAILED) {
            throw new BadRequestException(sprintf('The upload failed: %s.', (string)$driveBlob->stateReason));
        }
        return $driveBlob;
    }

    /**
     * {@see completeUpload()} inside its transaction: the row locked FOR UPDATE and read again (a single PUT may have
     * pointed it at another object meanwhile, {@see writeUploadContent()}), the object checked, the state changed. A
     * PUT that ends later finds the blob no longer UPLOADING and is discarded. A stored size that differs marks the blob
     * FAILED (committed; the caller refuses).
     *
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    protected function completeLockedUpload(DriveBlob $driveBlob, string $nextState): void
    {
        $row = EntityManagerFactory::getInstance()->getConnection()->fetchAssociative(
            'SELECT "state", "storageKey", "multipartUploadId" FROM "' . DBDriveBlobModel::getTableName() . '" WHERE "id" = ? FOR UPDATE',
            [(int)$driveBlob->id]
        );
        if ($row === false) {
            throw new BadRequestException('This upload is gone; reserve a new one.');
        }
        $driveBlob->storageKey = (string)$row['storageKey'];
        $driveBlob->multipartUploadId = $row['multipartUploadId'] !== null ? (string)$row['multipartUploadId'] : null;
        if ($row['state'] !== DriveBlob::STATE_UPLOADING) {
            // completed by another call meanwhile: nothing to do again
            $driveBlob->state = (string)$row['state'];
            return;
        }
        $objectStorage = $this->getObjectStorage();
        if ($driveBlob->multipartUploadId !== null) {
            $uploadedParts = $objectStorage->listUploadedParts((string)$driveBlob->storageKey, $driveBlob->multipartUploadId);
            $expectedPartCount = max(1, (int)ceil((int)$driveBlob->sizeBytes / $this->findPartSizeBytes((int)$driveBlob->sizeBytes)));
            if ($uploadedParts->count() !== $expectedPartCount || $uploadedParts->getTotalSize() !== (int)$driveBlob->sizeBytes) {
                throw new BadRequestException(sprintf('The upload is incomplete: %d of %d parts, %d of %d bytes.', $uploadedParts->count(), $expectedPartCount, $uploadedParts->getTotalSize(), (int)$driveBlob->sizeBytes));
            }
            if (!$objectStorage->completeMultipartUpload((string)$driveBlob->storageKey, $driveBlob->multipartUploadId, $uploadedParts, true)) {
                throw new InternalErrorException(sprintf('Drive blob %d: an object exists already under its key; the upload was not completed.', (int)$driveBlob->id));
            }
            $driveBlob->multipartUploadId = null;
        }
        $storedObject = $objectStorage->headObject((string)$driveBlob->storageKey);
        if ($storedObject === null) {
            throw new BadRequestException('The upload has not arrived in the store yet.');
        }
        if ((int)$storedObject->size !== (int)$driveBlob->sizeBytes) {
            $this->markFailed($driveBlob, sprintf('stored %d bytes instead of the announced %d', (int)$storedObject->size, (int)$driveBlob->sizeBytes));
            return;
        }
        $driveBlob->state = $nextState;
        $driveBlob->expiresAt = $nextState === DriveBlob::STATE_STAGED ? $driveBlob->expiresAt : null;
        $driveBlob->updatePartialIgnoringRights('state', 'multipartUploadId', 'expiresAt');
        // the completion is activity: the sweep of abandoned PENDING blobs counts its window from here, not from the reservation
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . DBDriveBlobModel::getTableName() . '" SET "updated" = CURRENT_TIMESTAMP WHERE "id" = ?',
            [(int)$driveBlob->id]
        );
    }

    /**
     * Reads the stored bytes once: SHA-256, the type policy (`$driveTypePolicy` with the file's name: a refused type or
     * bytes that do not fit the name are BLOCKED), the malware scan (unless `$isScanned` is false, e.g. for system
     * folders), then RELEASED or BLOCKED. Equal content released in the space before wins: the version is pointed at
     * that blob and this one is purged. Answers the blob the version keeps. A streaming scanner (clamd) reads the
     * store's chunks directly ({@see ingestBlobByStreamingScan()}); a file scanner gets one local copy.
     *
     * @throws InternalErrorException
     */
    public function ingestBlob(DriveBlob $driveBlob, bool $isScanned = true, ?DriveTypePolicy $driveTypePolicy = null, ?string $fileName = null): DriveBlob
    {
        if (!in_array($driveBlob->state, [DriveBlob::STATE_PENDING, DriveBlob::STATE_STAGED, DriveBlob::STATE_SCAN_FAILED], true)) {
            return $driveBlob;
        }
        // the size before any byte comes down: the ingest keeps one local copy of the file and the scanner unpacks next to it
        $storedObject = $this->getObjectStorage()->headObject((string)$driveBlob->storageKey);
        if ($storedObject === null) {
            $this->markFailedWithCode($driveBlob, 'the object is missing in the store', DriveBlob::STATE_REASON_CODE_STORE_OBJECT_MISSING);
            return $driveBlob;
        }
        $storedBytes = (int)($storedObject->size ?? $driveBlob->sizeBytes ?? 0);
        $tenantMaxFileBytes = DriveTenantContextService::instance()->getActiveTenantIfMultiTenant()?->limits->maxFileBytes;
        if ($tenantMaxFileBytes !== null && $storedBytes > $tenantMaxFileBytes) {
            // the upload was refused above the tenant's limit: a larger object is not what was announced
            $this->markFailedWithCode($driveBlob, sprintf('the stored object is larger than the deployment\'s largest file (%d bytes)', $tenantMaxFileBytes), DriveBlob::STATE_REASON_CODE_CONTENT_MISMATCH);
            return $driveBlob;
        }
        $driveMalwareScannersService = $this->getDriveMalwareScannersService();
        // a copy from a connected drive whose provider checks files itself: its verdict stands for our scan when the
        // object's size and first bytes fit the claim (no archive); decided here from what the ingest measures
        $acceptedProviderMalwareScanClaim = $isScanned
            ? $this->getDriveProviderMalwareScansService()->findAcceptedClaimOfBlob($driveBlob, $storedBytes, $fileName, $this->getObjectStorage())
            : null;
        if ($acceptedProviderMalwareScanClaim !== null) {
            $isScanned = false;
        }
        if ($isScanned) {
            // above the scanner's limit the scan cannot check it: hashed from the store, never fetched
            $maxScannableBytes = $driveMalwareScannersService->findMaxScannableFileBytes();
            if ($maxScannableBytes !== null && $storedBytes > $maxScannableBytes) {
                return $this->ingestBlobAboveScanLimit($driveBlob, $storedBytes, $maxScannableBytes, $driveTypePolicy, $fileName);
            }
            // a scanner that reads a stream (clamd) gets the store's chunks: no local copy, no local room needed
            if ($driveMalwareScannersService->findStreamingScanner() !== null) {
                return $this->ingestBlobByStreamingScan($driveBlob, $storedBytes, $driveTypePolicy, $fileName);
            }
        }
        $neededScratchBytes = $storedBytes + ($isScanned ? $driveMalwareScannersService->findScanScratchBytes() : 0);
        $localScratchBytes = $this->findLocalScratchBytes();
        if ($localScratchBytes !== null && $neededScratchBytes > $localScratchBytes) {
            // refused before the download instead of filling the worker's disk (the pod is evicted without a word in the log)
            $driveBlob->state = DriveBlob::STATE_SCAN_FAILED;
            $driveBlob->stateReason = mb_substr(sprintf(
                '%s: not enough local room to check the file (needs %d bytes, the worker has %d); checked again by the maintenance',
                DriveBlob::STATE_REASON_SCAN_FAILED_PREFIX,
                $neededScratchBytes,
                $localScratchBytes
            ), 0, 1000);
            $driveBlob->stateReasonCode = DriveBlob::STATE_REASON_CODE_SCAN_NO_LOCAL_ROOM;
            $driveBlob->updatePartialIgnoringRights('state', 'stateReason', 'stateReasonCode');
            return $driveBlob;
        }
        $driveTenantContextService = DriveTenantContextService::instance();
        if ($driveTenantContextService->isMultiTenantMode() && !$driveMalwareScannersService->isIngestConsumerProcess()) {
            // multi-tenant: a tenant's bytes are downloaded for an ingest in an ingest consumer only, never in a web
            // process (the callers queue the ingest there; this guard keeps any other path closed)
            throw DriveTenantIsolationException::withMessage('An ingest runs in an ingest consumer only in multi-tenant mode.');
        }
        // multi-tenant: the bytes are reserved against the pod's scratch before they are written (every consumer of
        // the pod together), and the write stops at the size that was checked
        if (!$driveTenantContextService->reserveScratchBytes($neededScratchBytes, $this->findConfiguredScratchBytes() ?? PHP_INT_MAX)) {
            $driveBlob->state = DriveBlob::STATE_SCAN_FAILED;
            $driveBlob->stateReason = mb_substr(sprintf('%s: not enough local room to check the file now (needs %d bytes); checked again by the maintenance', DriveBlob::STATE_REASON_SCAN_FAILED_PREFIX, $neededScratchBytes), 0, 1000);
            $driveBlob->stateReasonCode = DriveBlob::STATE_REASON_CODE_SCAN_NO_LOCAL_ROOM;
            $driveBlob->updatePartialIgnoringRights('state', 'stateReason', 'stateReasonCode');
            return $driveBlob;
        }
        $temporaryFilePath = $driveTenantContextService->createTemporaryFile('drive-ingest-');
        try {
            $writtenBytes = $this->saveObjectToFileUpTo((string)$driveBlob->storageKey, $temporaryFilePath, $storedBytes);
            if ($writtenBytes === null) {
                $this->markFailedWithCode($driveBlob, 'the object is missing in the store', DriveBlob::STATE_REASON_CODE_STORE_OBJECT_MISSING);
                return $driveBlob;
            }
            if ($writtenBytes > $storedBytes) {
                // the object changed between its head and the read: no more bytes than were checked stay on the disk
                $this->markFailedWithCode($driveBlob, 'the stored object changed while it was read', DriveBlob::STATE_REASON_CODE_CONTENT_MISMATCH);
                return $driveBlob;
            }
            if ($writtenBytes < $storedBytes) {
                // a read cut short: a partial file is never scanned or hashed; the job's handler leaves the blob
                // SCAN_FAILED, sent again by the failed-scan maintenance (DriveIngestBlobHandler)
                throw new InternalErrorException(sprintf('Drive blob %d: the store delivered %d of %d bytes.', (int)$driveBlob->id, $writtenBytes, $storedBytes));
            }
            $sha256 = (string)hash_file('sha256', $temporaryFilePath);
            if ($driveBlob->sha256 !== null && $driveBlob->sha256 !== '' && $driveBlob->sha256 !== $sha256) {
                $this->markFailedWithCode($driveBlob, 'the stored bytes do not match the announced SHA-256', DriveBlob::STATE_REASON_CODE_CONTENT_MISMATCH);
                return $driveBlob;
            }
            $driveBlob->sha256 = $sha256;
            if ($driveTypePolicy !== null && $driveTypePolicy->isRestricted()) {
                $contentRefusalReason = $driveTypePolicy->findContentRefusalReason(
                    $fileName,
                    static::detectContentTypeOfFile($temporaryFilePath, $driveBlob->contentType, $fileName),
                    static::sniffContentTypeOfFile($temporaryFilePath)
                );
                if ($contentRefusalReason !== null) {
                    return $this->storeBlockedBlob(
                        $driveBlob,
                        static::detectContentTypeOfFile($temporaryFilePath, $driveBlob->contentType, $fileName),
                        self::TYPE_POLICY_REFUSAL_PREFIX . $contentRefusalReason,
                        DriveBlob::STATE_REASON_CODE_TYPE_POLICY
                    );
                }
            }
            $releasedBlob = $this->reuseReleasedBlobFor($driveBlob, $sha256);
            if ($releasedBlob !== null) {
                return $releasedBlob;
            }
            $driveBlob->contentType = static::detectContentTypeOfFile($temporaryFilePath, $driveBlob->contentType, $fileName);
            DriveOperationsService::extendLeaseOfCurrentOperation();
            $driveScanResult = $isScanned ? $this->scanFile($temporaryFilePath) : DriveScanResult::create(DriveScanResult::OUTCOME_CLEAN);
            DriveOperationsService::extendLeaseOfCurrentOperation();
            $driveBlob->state = match ($driveScanResult->outcome) {
                DriveScanResult::OUTCOME_CLEAN => DriveBlob::STATE_RELEASED,
                DriveScanResult::OUTCOME_INFECTED, DriveScanResult::OUTCOME_TOO_LARGE => DriveBlob::STATE_BLOCKED,
                default => DriveBlob::STATE_SCAN_FAILED,
            };
            $driveBlob->stateReason = $this->getDriveMalwareScannersService()->buildStoredScanDetail($driveScanResult);
            $driveBlob->stateReasonCode = $driveScanResult->findStateReasonCode();
            // the record of the scan ({@see buildRecordedScanCondition()}): the scanner's limit; null = released without a
            // scan (a system folder without `scan`), never reused for another write and scanned before it leaves the folder
            $driveBlob->scanLimitBytes = $isScanned ? ($driveScanResult->scanLimitBytes ?? $driveMalwareScannersService->findMaxScannableFileBytes()) : null;
            if ($acceptedProviderMalwareScanClaim !== null && $driveBlob->state === DriveBlob::STATE_RELEASED) {
                // the verdict's origin, for an audit beside our own scans (D5 `scanVerdictOrigin`); no scan record
                $driveBlob->stateReasonCode = DriveProviderMalwareScansService::STATE_REASON_CODE_PROVIDER_SCANNED;
                $driveBlob->stateReason = DriveProviderMalwareScansService::buildReleasedStateReason($acceptedProviderMalwareScanClaim);
            }
            $driveBlob->expiresAt = null;
            // a picture people may read is measured once, here, from the local copy (never before the scan released it)
            if ($driveBlob->state === DriveBlob::STATE_RELEASED) {
                static::measurePictureOfFile($driveBlob, $temporaryFilePath);
            }
            $driveBlob->updatePartialIgnoringRights('sha256', 'contentType', 'state', 'stateReason', 'stateReasonCode', 'scanLimitBytes', 'expiresAt', ...self::PICTURE_FACT_COLUMNS);
            return $driveBlob;
        } finally {
            @unlink($temporaryFilePath);
            $driveTenantContextService->releaseScratchBytes();
        }
    }

    /**
     * The ingest of a blob above the scanner's limit, without a local copy: SHA-256 from the store's chunks, the type
     * from the first bytes, the type policy as for every blob, equal released content wins; otherwise BLOCKED with the
     * scan-limit reason ({@see DriveBlob::buildScanLimitReason()}): stored, not checked, nobody can read it, scanned again
     * by the maintenance once the limit allows its size.
     */
    protected function ingestBlobAboveScanLimit(DriveBlob $driveBlob, int $storedBytes, int $maxScannableBytes, ?DriveTypePolicy $driveTypePolicy, ?string $fileName): DriveBlob
    {
        $storedChunks = $this->readStoredChunks((string)$driveBlob->storageKey, $storedBytes);
        if ($storedChunks === null) {
            $this->markFailedWithCode($driveBlob, 'the object is missing in the store', DriveBlob::STATE_REASON_CODE_STORE_OBJECT_MISSING);
            return $driveBlob;
        }
        $driveHashingChunkReader = new DriveHashingChunkReader($storedChunks, self::CONTENT_HEAD_BYTES);
        $driveHashingChunkReader->readToEnd($driveHashingChunkReader->readChunks());
        $sha256 = $driveHashingChunkReader->findSha256();
        $headBytes = $driveHashingChunkReader->headBytes;
        if ($driveBlob->sha256 !== null && $driveBlob->sha256 !== '' && $driveBlob->sha256 !== $sha256) {
            $this->markFailedWithCode($driveBlob, 'the stored bytes do not match the announced SHA-256', DriveBlob::STATE_REASON_CODE_CONTENT_MISMATCH);
            return $driveBlob;
        }
        $driveBlob->sha256 = $sha256;
        $driveHeadTypeCheck = $this->findContentTypeAndRefusalOfHead($headBytes, $driveBlob->contentType, $driveTypePolicy, $fileName);
        $contentType = $driveHeadTypeCheck->contentType;
        if ($driveHeadTypeCheck->refusalReason !== null) {
            return $this->storeBlockedBlob($driveBlob, $contentType, self::TYPE_POLICY_REFUSAL_PREFIX . $driveHeadTypeCheck->refusalReason, DriveBlob::STATE_REASON_CODE_TYPE_POLICY);
        }
        $releasedBlob = $this->reuseReleasedBlobFor($driveBlob, $sha256);
        if ($releasedBlob !== null) {
            return $releasedBlob;
        }
        return $this->storeBlockedBlob(
            $driveBlob,
            $contentType,
            DriveBlob::buildScanLimitReason($maxScannableBytes, $storedBytes),
            DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE,
            $maxScannableBytes
        );
    }

    /**
     * The ingest with a streaming scanner ({@see DriveStreamingMalwareScanner}, e.g. clamd), without a local copy: one
     * pass over the store's chunks feeds the scanner and the SHA-256 at once (the scanner may stop early; the rest is
     * read for the hash). Then as for every blob: a hash that differs from the announced one is FAILED, the type policy
     * on the first bytes, equal released content wins, else the scan's outcome (CLEAN → RELEASED, INFECTED or TOO_LARGE
     * → BLOCKED, FAILED → SCAN_FAILED). A store that delivers fewer bytes than it announced throws (the message is
     * retried; a partial hash is never stored).
     *
     * @throws InternalErrorException
     */
    protected function ingestBlobByStreamingScan(DriveBlob $driveBlob, int $storedBytes, ?DriveTypePolicy $driveTypePolicy, ?string $fileName): DriveBlob
    {
        $storedChunks = $this->readStoredChunks((string)$driveBlob->storageKey, $storedBytes);
        if ($storedChunks === null) {
            $this->markFailedWithCode($driveBlob, 'the object is missing in the store', DriveBlob::STATE_REASON_CODE_STORE_OBJECT_MISSING);
            return $driveBlob;
        }
        $driveHashingChunkReader = new DriveHashingChunkReader($storedChunks, self::CONTENT_HEAD_BYTES);
        $hashedChunks = $driveHashingChunkReader->readChunks();
        DriveOperationsService::extendLeaseOfCurrentOperation();
        $driveScanResult = $this->getDriveMalwareScannersService()->scanChunks($hashedChunks, $storedBytes);
        DriveOperationsService::extendLeaseOfCurrentOperation();
        // what the scanner left unread still counts for the hash
        $driveHashingChunkReader->readToEnd($hashedChunks);
        if ($driveHashingChunkReader->readBytes !== $storedBytes) {
            throw new InternalErrorException(sprintf('Drive blob %d: the store delivered %d of %d bytes.', (int)$driveBlob->id, $driveHashingChunkReader->readBytes, $storedBytes));
        }
        $sha256 = $driveHashingChunkReader->findSha256();
        $headBytes = $driveHashingChunkReader->headBytes;
        if ($driveBlob->sha256 !== null && $driveBlob->sha256 !== '' && $driveBlob->sha256 !== $sha256) {
            $this->markFailedWithCode($driveBlob, 'the stored bytes do not match the announced SHA-256', DriveBlob::STATE_REASON_CODE_CONTENT_MISMATCH);
            return $driveBlob;
        }
        $driveBlob->sha256 = $sha256;
        $driveHeadTypeCheck = $this->findContentTypeAndRefusalOfHead($headBytes, $driveBlob->contentType, $driveTypePolicy, $fileName);
        $contentType = $driveHeadTypeCheck->contentType;
        if ($driveHeadTypeCheck->refusalReason !== null) {
            return $this->storeBlockedBlob($driveBlob, $contentType, self::TYPE_POLICY_REFUSAL_PREFIX . $driveHeadTypeCheck->refusalReason, DriveBlob::STATE_REASON_CODE_TYPE_POLICY);
        }
        $releasedBlob = $this->reuseReleasedBlobFor($driveBlob, $sha256);
        if ($releasedBlob !== null) {
            return $releasedBlob;
        }
        $driveBlob->contentType = $contentType;
        $driveBlob->state = match ($driveScanResult->outcome) {
            DriveScanResult::OUTCOME_CLEAN => DriveBlob::STATE_RELEASED,
            DriveScanResult::OUTCOME_INFECTED, DriveScanResult::OUTCOME_TOO_LARGE => DriveBlob::STATE_BLOCKED,
            default => DriveBlob::STATE_SCAN_FAILED,
        };
        $driveBlob->stateReason = $this->getDriveMalwareScannersService()->buildStoredScanDetail($driveScanResult);
        $driveBlob->stateReasonCode = $driveScanResult->findStateReasonCode();
        $driveBlob->scanLimitBytes = $driveScanResult->scanLimitBytes ?? $this->getDriveMalwareScannersService()->findMaxScannableFileBytes();
        $driveBlob->expiresAt = null;
        if ($driveBlob->state === DriveBlob::STATE_RELEASED) {
            $this->measurePictureOfStoredBlob($driveBlob, $headBytes, $storedBytes);
        }
        $driveBlob->updatePartialIgnoringRights('sha256', 'contentType', 'state', 'stateReason', 'stateReasonCode', 'scanLimitBytes', 'expiresAt', ...self::PICTURE_FACT_COLUMNS);
        return $driveBlob;
    }

    /**
     * The picture facts of a released blob the streaming ingest never held whole ({@see measurePictureOfFile()}): only
     * for a raster picture by its first bytes; up to {@see PICTURE_AI_MARK_MAX_BYTES} the object is read once more into
     * a local file (dimensions and AI mark), above it the dimensions come from the first bytes alone (a header the
     * decoder cannot read there leaves them null) and the AI mark stays null. A store that fails the read leaves all
     * three null: the facts never stop a release.
     */
    protected function measurePictureOfStoredBlob(DriveBlob $driveBlob, string $headBytes, int $storedBytes): void
    {
        static::clearPictureFacts($driveBlob);
        if (RasterImageDecoder::detectMimeType($headBytes) === null) {
            return;
        }
        $driveTenantContextService = DriveTenantContextService::instance();
        $pictureFilePath = $driveTenantContextService->createTemporaryFile('drive-picture-');
        try {
            if ($storedBytes <= static::PICTURE_AI_MARK_MAX_BYTES) {
                // the copy is reserved against the pod's scratch and stops at the checked size; no room, or bytes that
                // differ from the checked size, leave the facts null (they never stop a release)
                if (!$driveTenantContextService->reserveScratchBytes($storedBytes, $this->findConfiguredScratchBytes() ?? PHP_INT_MAX)) {
                    return;
                }
                if (static::copyObjectToFileUpTo($this->getObjectStorage(), (string)$driveBlob->storageKey, $pictureFilePath, $storedBytes) !== $storedBytes) {
                    return;
                }
                static::measurePictureOfFile($driveBlob, $pictureFilePath);
                return;
            }
            file_put_contents($pictureFilePath, $headBytes);
            static::measurePictureOfFile($driveBlob, $pictureFilePath, false);
        } catch (Throwable) {
            static::clearPictureFacts($driveBlob);
        } finally {
            @unlink($pictureFilePath);
            $driveTenantContextService->releaseScratchBytes();
        }
    }

    /**
     * Sets a blob's picture facts from a local file of its bytes: for a raster picture (JPEG, PNG, GIF, WebP, HEIC by
     * its magic bytes) the width and height of the first frame by a ping of the pinned decoder (header only, no pixel
     * decode, as stored: an EXIF rotation is not applied), and for a file of at most {@see PICTURE_AI_MARK_MAX_BYTES}
     * the AI mark its XMP carries (`AIImageKind::GENERATED` / `EDITED`, {@see AIImageDigitalSourceType}). Anything else,
     * or a picture the decoder refuses, leaves the facts null; never throws.
     *
     * @param string $filePath server-generated
     * @param bool $isWholeContent false when the file holds only the first bytes: dimensions only, no AI mark
     */
    public static function measurePictureOfFile(DriveBlob $driveBlob, string $filePath, bool $isWholeContent = true): void
    {
        static::clearPictureFacts($driveBlob);
        try {
            if (RasterImageDecoder::detectMimeType(RasterImageDecoder::readHead($filePath)) === null) {
                return;
            }
        } catch (Throwable) {
            return;
        }
        $imagick = null;
        try {
            $imagick = RasterImageDecoder::readFirstFrameOfFile($filePath, null, true);
            $imageWidth = (int)$imagick->getImageWidth();
            $imageHeight = (int)$imagick->getImageHeight();
            if ($imageWidth > 0 && $imageHeight > 0) {
                $driveBlob->imageWidth = $imageWidth;
                $driveBlob->imageHeight = $imageHeight;
            }
        } catch (Throwable) {
            // a header the decoder cannot read: no dimensions, the reader's decoder measures after its read
        } finally {
            $imagick?->clear();
        }
        $fileBytes = @filesize($filePath);
        if (!$isWholeContent || !is_int($fileBytes) || $fileBytes > static::PICTURE_AI_MARK_MAX_BYTES) {
            return;
        }
        try {
            $pictureBytes = file_get_contents($filePath);
            $aiImageKind = is_string($pictureBytes) ? AIImageDigitalSourceType::findAIImageKindOfImageBytes($pictureBytes) : null;
            $driveBlob->aiImageKind = AIImageKind::isKnownAIImageKind($aiImageKind) ? $aiImageKind : null;
        } catch (Throwable) {
            // unreadable XMP (a broken compressed chunk): no mark known
        }
    }

    /** Sets the picture facts to unknown (before a measurement, for a blob that is no picture) */
    public static function clearPictureFacts(DriveBlob $driveBlob): void
    {
        $driveBlob->imageWidth = null;
        $driveBlob->imageHeight = null;
        $driveBlob->aiImageKind = null;
    }

    /**
     * The content type from a file's first bytes and the type policy's refusal of them: the type rules read the first
     * bytes only (a small file of them, never the whole object).
     *
     */
    protected function findContentTypeAndRefusalOfHead(string $headBytes, ?string $announcedContentType, ?DriveTypePolicy $driveTypePolicy, ?string $fileName): DriveHeadTypeCheck
    {
        $headFilePath = DriveTenantContextService::instance()->createTemporaryFile('drive-ingest-head-');
        try {
            file_put_contents($headFilePath, $headBytes);
            $contentType = static::detectContentTypeOfFile($headFilePath, $announcedContentType, $fileName);
            $contentRefusalReason = $driveTypePolicy !== null && $driveTypePolicy->isRestricted()
                ? $driveTypePolicy->findContentRefusalReason($fileName, $contentType, static::sniffContentTypeOfFile($headFilePath))
                : null;
            return DriveHeadTypeCheck::create($contentType, $contentRefusalReason);
        } finally {
            @unlink($headFilePath);
        }
    }

    /**
     * A blob the ingest blocks (type policy, scan limit): its hash, type, readable reason, typed reason and the scan
     * limit stored, the pending expiry cleared
     */
    protected function storeBlockedBlob(DriveBlob $driveBlob, string $contentType, string $stateReason, string $stateReasonCode, ?int $scanLimitBytes = null): DriveBlob
    {
        $driveBlob->contentType = $contentType;
        $driveBlob->state = DriveBlob::STATE_BLOCKED;
        $driveBlob->stateReason = mb_substr($stateReason, 0, 1000);
        $driveBlob->stateReasonCode = $stateReasonCode;
        $driveBlob->scanLimitBytes = $scanLimitBytes;
        $driveBlob->expiresAt = null;
        $driveBlob->updatePartialIgnoringRights('sha256', 'contentType', 'state', 'stateReason', 'stateReasonCode', 'scanLimitBytes', 'expiresAt');
        return $driveBlob;
    }

    /** FAILED with the readable and the typed reason ({@see markFailed()} without a code stays for the other paths) */
    protected function markFailedWithCode(DriveBlob $driveBlob, string $reason, string $stateReasonCode): void
    {
        $driveBlob->state = DriveBlob::STATE_FAILED;
        $driveBlob->stateReason = mb_substr($reason, 0, 1000);
        $driveBlob->stateReasonCode = $stateReasonCode;
        $driveBlob->updatePartialIgnoringRights('state', 'stateReason', 'stateReasonCode');
    }

    /**
     * The stored object as chunks without a local copy: the store's stream, or byte ranges of a store that cannot stream.
     *
     * @return iterable<string>|null null when the object is missing
     */
    protected function readStoredChunks(string $storageKey, int $storedBytes): ?iterable
    {
        $objectStorage = $this->getObjectStorage();
        if ($objectStorage instanceof StreamingObjectStorage) {
            return $objectStorage->readObjectChunks($storageKey, null, self::STREAMED_HASH_CHUNK_BYTES);
        }
        $firstChunk = $objectStorage->getObjectContentRange($storageKey, 0, self::STREAMED_HASH_CHUNK_BYTES);
        if ($firstChunk === null) {
            return null;
        }
        return $this->readStoredChunksByRange($objectStorage, $storageKey, $storedBytes, $firstChunk);
    }

    /**
     * The chunks of a store that cannot stream: byte ranges one after another, starting with the first one read.
     *
     * @return \Generator<string>
     */
    protected function readStoredChunksByRange(ObjectStorage $objectStorage, string $storageKey, int $storedBytes, string $firstChunk): \Generator
    {
        yield $firstChunk;
        for ($offset = strlen($firstChunk); $firstChunk !== '' && $offset < $storedBytes; $offset += strlen($chunk)) {
            $chunk = (string)$objectStorage->getObjectContentRange($storageKey, $offset, self::STREAMED_HASH_CHUNK_BYTES);
            if ($chunk === '') {
                return;
            }
            yield $chunk;
        }
    }

    /**
     * The local room an ingest may fill, in bytes: the pod's room ({@see findPodScratchBytes()}) and, in a multi-tenant
     * web pod, the tenant's own scratch budget (all its processes of this pod together), the smaller. Null when none is
     * known. A reservation takes the pod's room as its limit and checks the tenant's budget itself
     * ({@see DriveTenantContextService::reserveScratchBytes()}).
     */
    public function findLocalScratchBytes(): ?int
    {
        $limits = [];
        $podScratchBytes = $this->findPodScratchBytes();
        if ($podScratchBytes !== null) {
            $limits[] = $podScratchBytes;
        }
        $tenantScratchRoomBytes = DriveTenantContextService::instance()->findTenantScratchRoomBytes();
        if ($tenantScratchRoomBytes !== null) {
            $limits[] = $tenantScratchRoomBytes;
        }
        return $limits === [] ? null : min($limits);
    }

    /**
     * The pod's local room for every tenant together, in bytes: the smaller of {@see findConfiguredScratchBytes()} and
     * the free space of the temporary directory. Null when neither is known.
     */
    public function findPodScratchBytes(): ?int
    {
        $limits = [];
        $configuredScratchBytes = $this->findConfiguredScratchBytes();
        if ($configuredScratchBytes !== null) {
            $limits[] = $configuredScratchBytes;
        }
        $freeBytes = @disk_free_space(DriveTenantContextService::instance()->getTemporaryDirectory());
        if ($freeBytes !== false) {
            $limits[] = (int)$freeBytes;
        }
        return $limits === [] ? null : min($limits);
    }

    /**
     * Multi-tenant a store without ranged reads ({@see StreamingObjectStorage}) is refused for every local copy or
     * digest: its only read is the whole object, unbounded by the scratch reserved for it. Single-tenant it is allowed.
     *
     * @throws InternalErrorException
     */
    public static function throwUnlessWholeObjectCopyAllowed(ObjectStorage $objectStorage): void
    {
        if (DriveTenantRegistryLoader::isMultiTenantMode()) {
            throw new InternalErrorException(sprintf('The object store (%s) cannot read in ranges: multi-tenant, only stores with ranged reads (StreamingObjectStorage) are copied.', $objectStorage::class));
        }
    }

    /**
     * Writes an object of the drive's store to a file, multi-tenant at most `$maxBytes + 1` bytes
     * ({@see copyObjectToFileUpTo()}); single-tenant the whole object, unchanged. Answers the bytes written (the caller
     * compares them with the size it checked), null when the object is missing.
     *
     * @throws InternalErrorException a write to the file that failed
     */
    protected function saveObjectToFileUpTo(string $storageKey, string $filePath, int $maxBytes): ?int
    {
        $objectStorage = $this->getObjectStorage();
        if (!DriveTenantContextService::instance()->isMultiTenantMode()) {
            if (!$objectStorage->saveObjectToFile($storageKey, $filePath)) {
                return null;
            }
            clearstatcache(true, $filePath);
            return (int)filesize($filePath);
        }
        return static::copyObjectToFileUpTo($objectStorage, $storageKey, $filePath, $maxBytes);
    }

    /**
     * Writes an object to a local file, at most `$maxBytes + 1` bytes from a streaming store (a ranged read: an object
     * that grew after its head never fills more of the scratch than was reserved; the caller sees the extra byte and
     * refuses it). Every write is checked (a full disk throws, never a silently short file). A store that cannot read
     * in ranges writes the whole object, single-tenant only: multi-tenant it is refused before a byte is read (the
     * scratch reserved for the checked size would not bound it). Answers the bytes written, null when the object is
     * missing.
     *
     * @throws InternalErrorException a write to the file that failed, or a store without ranged reads (multi-tenant)
     */
    public static function copyObjectToFileUpTo(ObjectStorage $objectStorage, string $storageKey, string $filePath, int $maxBytes): ?int
    {
        if (!$objectStorage instanceof StreamingObjectStorage) {
            static::throwUnlessWholeObjectCopyAllowed($objectStorage);
            if (!$objectStorage->saveObjectToFile($storageKey, $filePath)) {
                return null;
            }
            clearstatcache(true, $filePath);
            return (int)filesize($filePath);
        }
        $chunks = $objectStorage->readObjectChunks($storageKey, ObjectStorageByteRange::fromFirstAndLastByte(0, max(0, $maxBytes)));
        if ($chunks === null) {
            return null;
        }
        $fileHandle = fopen($filePath, 'wb');
        if ($fileHandle === false) {
            throw new InternalErrorException('The scratch file cannot be written.');
        }
        $writtenBytes = 0;
        $isClosed = false;
        try {
            foreach ($chunks as $chunk) {
                $chunkBytes = strlen($chunk);
                if ($writtenBytes + $chunkBytes > $maxBytes + 1) {
                    // a store that ignores the range: never more than the one byte that tells the object grew
                    $chunk = substr($chunk, 0, $maxBytes + 1 - $writtenBytes);
                    $chunkBytes = strlen($chunk);
                }
                if ($chunkBytes > 0 && fwrite($fileHandle, $chunk) !== $chunkBytes) {
                    throw new InternalErrorException('The scratch file could not be written whole.');
                }
                $writtenBytes += $chunkBytes;
                if ($writtenBytes > $maxBytes) {
                    break;
                }
            }
            if (!fflush($fileHandle)) {
                throw new InternalErrorException('The scratch file could not be written whole.');
            }
            $isClosed = fclose($fileHandle);
            if (!$isClosed) {
                throw new InternalErrorException('The scratch file could not be written whole.');
            }
        } finally {
            if (!$isClosed) {
                @fclose($fileHandle);
            }
        }
        clearstatcache(true, $filePath);
        if ((int)filesize($filePath) !== $writtenBytes) {
            throw new InternalErrorException('The scratch file does not hold the bytes written.');
        }
        return $writtenBytes;
    }

    /**
     * `CloudDrive.Server.settings.ingest.localScratchBytes` (the worker's ephemeral storage minus what else lives there;
     * a size such as `1024M`): the limit of a scratch reservation, which checks the free space itself
     * ({@see DriveTenantContextService::reserveScratchBytes()}). Null when it is not set.
     */
    public function findConfiguredScratchBytes(): ?int
    {
        $configuredScratch = DriveServerSettings::get('settings.ingest.localScratchBytes');
        if (is_int($configuredScratch)) {
            return $configuredScratch;
        }
        if (is_string($configuredScratch) && trim($configuredScratch) !== '') {
            return ClamdDriveMalwareScannerService::parseSizeBytes($configuredScratch);
        }
        return null;
    }

    public function getDriveMalwareScannersService(): DriveMalwareScannersService
    {
        /** @var DriveMalwareScannersService $driveMalwareScannersService */
        $driveMalwareScannersService = DDDService::instance()->getService(DriveMalwareScannersService::class);
        return $driveMalwareScannersService;
    }

    /**
     * The content of a blob in another (or the same) space, copied inside the store: a released blob of the target
     * with the same SHA-256 is reused, else a new blob is reserved against the target's quota and copied on the
     * server (no byte passes PHP). The copy is PENDING: the target's ingest decides its release. A source blob whose
     * object is missing from the store is refused with 404 `CONTENT_OBJECT_MISSING` (nothing reserved, nothing written);
     * a reused released blob of the target is a row only, so nothing is read for it.
     *
     * @throws DriveServiceNotFoundException `CONTENT_OBJECT_MISSING`
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function copyBlobIntoSpace(DriveBlob $sourceBlob, DriveSpace $targetSpace): DriveBlob
    {
        if ($sourceBlob->sha256 !== null && $sourceBlob->sha256 !== '') {
            $releasedBlob = $this->findReleasedBlobBySha256((int)$targetSpace->id, $sourceBlob->sha256);
            if ($releasedBlob !== null) {
                return $releasedBlob;
            }
        }
        if ((int)$sourceBlob->sizeBytes > $targetSpace->getEffectiveMaxFileSizeBytes()) {
            throw new BadRequestException(sprintf('The file is larger than the largest file the target space takes (%d bytes).', $targetSpace->getEffectiveMaxFileSizeBytes()));
        }
        // a released blob without its object (a restore, an object import still running) is the caller's 404 with a
        // reason, never an internal error of the copy; looked at before the quota is reserved and a blob row is written
        if ($this->getObjectStorage()->headObject((string)$sourceBlob->storageKey) === null) {
            throw DriveVersionsService::buildContentObjectMissingException();
        }
        if (!$this->getDriveSpacesService()->reserveBytes($targetSpace, (int)$sourceBlob->sizeBytes)) {
            throw new BadRequestException('The target space is full: the copy would exceed its quota.');
        }
        $copiedBlob = DriveBlob::newInstance();
        $copiedBlob->driveSpaceId = (int)$targetSpace->id;
        $copiedBlob->state = DriveBlob::STATE_UPLOADING;
        $copiedBlob->sizeBytes = (int)$sourceBlob->sizeBytes;
        $copiedBlob->contentType = $sourceBlob->contentType;
        $copiedBlob->contentMd5 = $sourceBlob->contentMd5;
        $copiedBlob->sha256 = $sourceBlob->sha256;
        // the same bytes: the picture facts travel with them (the copy's ingest measures them again on its release)
        $copiedBlob->imageWidth = $sourceBlob->imageWidth ?? null;
        $copiedBlob->imageHeight = $sourceBlob->imageHeight ?? null;
        $copiedBlob->aiImageKind = $sourceBlob->aiImageKind ?? null;
        $copiedBlob->storageKey = 'pending/' . bin2hex(random_bytes(16));
        try {
            /** @var DriveBlob $copiedBlob */
            $copiedBlob = $copiedBlob->update();
            $copiedBlob->storageKey = static::buildStorageKey((int)$targetSpace->id, (int)$copiedBlob->id);
            if (!$this->getObjectStorage()->copyObject((string)$sourceBlob->storageKey, $copiedBlob->storageKey, true)) {
                throw new InternalErrorException(sprintf('Drive blob %d: an object exists already under its key.', (int)$copiedBlob->id));
            }
            $copiedBlob->state = DriveBlob::STATE_PENDING;
            $copiedBlob->updatePartialIgnoringRights('storageKey', 'state');
        } catch (Throwable $throwable) {
            $this->getDriveSpacesService()->releaseBytes($targetSpace, (int)$sourceBlob->sizeBytes);
            if (isset($copiedBlob->id)) {
                $this->markFailed($copiedBlob, 'the copy failed: ' . $throwable->getMessage());
            }
            throw $throwable;
        }
        return $copiedBlob;
    }

    /**
     * The malware scan of a file by the scanner the setting `malwareScanner` names ({@see DriveMalwareScannersService}):
     * CLEAN, INFECTED (blocked for good) or FAILED (not installed, no signatures, a timeout, no scanner configured;
     * fail closed: never released, scanned again by `app:drive:maintain`). Only `malwareScanner: none` releases
     * unscanned.
     */
    public function scanFile(string $filePath): DriveScanResult
    {
        /** @var DriveMalwareScannersService $driveMalwareScannersService */
        $driveMalwareScannersService = DDDService::instance()->getService(DriveMalwareScannersService::class);
        return $driveMalwareScannersService->scanFile($filePath);
    }

    /**
     * The content type a blob keeps, from its bytes ({@see chooseContentTypeFromSniffedType()}): what the ingest of
     * every write path stores (upload, working-copy commit, agent write, writeFileContent, copies).
     *
     * @param string $filePath server-generated
     * @param string|null $declaredContentType what the writer said (never trusted alone)
     * @param string|null $fileName the file's name (only to tell text subtypes and office formats apart)
     * @return string
     */
    public static function detectContentTypeOfFile(string $filePath, ?string $declaredContentType, ?string $fileName = null): string
    {
        $rasterMimeType = RasterImageDecoder::detectMimeType(RasterImageDecoder::readHead($filePath));
        if ($rasterMimeType !== null) {
            return $rasterMimeType;
        }
        return static::chooseContentTypeFromSniffedType(static::sniffContentTypeOfFile($filePath), $declaredContentType, $fileName);
    }

    /**
     * The content type of bytes in memory, by the same rule as {@see detectContentTypeOfFile()}: for a host's own write
     * path that holds the content (or its first bytes) and wants the type the drive would store.
     *
     * @param string $bytes the content, or at least its first bytes (a few KB)
     * @param string|null $fileName the file's name (only to tell text subtypes and office formats apart)
     * @param string|null $declaredContentType what the writer said (never trusted alone)
     */
    public static function detectContentTypeOfBytes(string $bytes, ?string $fileName = null, ?string $declaredContentType = null): string
    {
        $rasterMimeType = RasterImageDecoder::detectMimeType($bytes);
        if ($rasterMimeType !== null) {
            return $rasterMimeType;
        }
        $sniffedContentType = UntrustedContentHeaders::OPAQUE_CONTENT_TYPE;
        if ($bytes === '') {
            $sniffedContentType = self::EMPTY_CONTENT_TYPE;
        } elseif (class_exists(finfo::class)) {
            $bufferType = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            $sniffedContentType = is_string($bufferType) && $bufferType !== '' ? strtolower($bufferType) : UntrustedContentHeaders::OPAQUE_CONTENT_TYPE;
        }
        return static::chooseContentTypeFromSniffedType($sniffedContentType, $declaredContentType, $fileName);
    }

    /**
     * The type a blob is stored with, decided by the bytes:
     * - a specific type libmagic reads from the bytes is kept (`application/pdf`, `text/html`, `image/svg+xml`, an
     *   office type, video, …) — a PDF is a PDF only when its bytes say so;
     * - plain text is refined by the name's extension to a text subtype (`.md` → `text/markdown`, `.csv`, `.json`, …),
     *   else by a declared text type, else stays `text/plain`;
     * - a ZIP container takes the office/ODF type its extension names (`.docx`, `.pptx`, …), else a declared
     *   `application/vnd.*` type, else stays `application/zip`;
     * - bytes libmagic cannot name keep a declared `application/*` type (never an image, PDF or text claim), else
     *   `application/octet-stream`.
     * The name never makes bytes a PDF, an image or active content.
     */
    protected static function chooseContentTypeFromSniffedType(string $sniffedContentType, ?string $declaredContentType, ?string $fileName): string
    {
        $sniffedContentType = UntrustedContentHeaders::normalizeContentType($sniffedContentType);
        if ($sniffedContentType === 'inode/x-empty') {
            $sniffedContentType = self::EMPTY_CONTENT_TYPE;
        }
        $declaredContentType = UntrustedContentHeaders::normalizeContentType($declaredContentType);
        $extension = strtolower(pathinfo((string)$fileName, PATHINFO_EXTENSION));
        // every passive text libmagic names (`text/plain`, but also `text/x-objective-c`, `text/x-c`, … for a markup or
        // config file it misreads as code) is text: refined by the known text extensions, else kept when it is a text
        // type the drive serves as text, else `text/plain` — never an active type (HTML, XML, JavaScript stay what they are)
        if (static::isPassiveTextContentType($sniffedContentType) || $sniffedContentType === self::EMPTY_CONTENT_TYPE) {
            if (isset(self::TEXT_CONTENT_TYPES_BY_EXTENSION[$extension])) {
                return self::TEXT_CONTENT_TYPES_BY_EXTENSION[$extension];
            }
            if ($sniffedContentType === self::EMPTY_CONTENT_TYPE) {
                return UntrustedContentHeaders::OPAQUE_CONTENT_TYPE;
            }
            if ($sniffedContentType !== 'text/plain' && static::isServedAsTextContentType($sniffedContentType)) {
                return $sniffedContentType;
            }
            return static::isPassiveTextContentType($declaredContentType) && static::isServedAsTextContentType($declaredContentType)
                ? $declaredContentType
                : 'text/plain';
        }
        if (in_array($sniffedContentType, self::ZIP_CONTENT_TYPES, true)) {
            if (isset(self::CONTAINER_CONTENT_TYPES_BY_EXTENSION[$extension])) {
                return self::CONTAINER_CONTENT_TYPES_BY_EXTENSION[$extension];
            }
            return str_starts_with($declaredContentType, 'application/vnd.') ? $declaredContentType : 'application/zip';
        }
        if ($sniffedContentType === '' || $sniffedContentType === UntrustedContentHeaders::OPAQUE_CONTENT_TYPE) {
            $isTrustworthyClaim = str_starts_with($declaredContentType, 'application/')
                && $declaredContentType !== 'application/pdf'
                && !in_array($declaredContentType, DriveContentGrantsService::TEXT_INLINE_SOURCE_CONTENT_TYPES, true);
            return $isTrustworthyClaim ? $declaredContentType : UntrustedContentHeaders::OPAQUE_CONTENT_TYPE;
        }
        return $sniffedContentType;
    }

    /**
     * Whether a stored type says nothing about the bytes (missing or `application/octet-stream`): such a blob gets its
     * type from its bytes before it is served ({@see detectAndStoreContentTypeOfStoredBlob()}) or by the backfill.
     */
    public static function isContentTypeUnknown(?string $contentType): bool
    {
        $normalizedContentType = UntrustedContentHeaders::normalizeContentType($contentType);
        return $normalizedContentType === '' || $normalizedContentType === UntrustedContentHeaders::OPAQUE_CONTENT_TYPE
            // a passive text subtype the drive does not serve as text (`text/x-objective-c` for a misread markup file):
            // older writes stored libmagic's guess unrefined; the bytes are read again so it becomes a text type
            || (static::isPassiveTextContentType($normalizedContentType) && !static::isServedAsTextContentType($normalizedContentType));
    }

    /** A `text/*` type that is not active content (HTML, XML, JavaScript, VTT… stay active, {@see UntrustedContentHeaders::ACTIVE_CONTENT_TYPES}) */
    public static function isPassiveTextContentType(?string $contentType): bool
    {
        $normalizedContentType = UntrustedContentHeaders::normalizeContentType($contentType);
        return str_starts_with($normalizedContentType, 'text/')
            && !in_array($normalizedContentType, UntrustedContentHeaders::ACTIVE_CONTENT_TYPES, true);
    }

    /** A text type the drive serves inline as text ({@see DriveContentGrantsService::TEXT_INLINE_SOURCE_CONTENT_TYPES}) */
    public static function isServedAsTextContentType(?string $contentType): bool
    {
        return in_array(UntrustedContentHeaders::normalizeContentType($contentType), DriveContentGrantsService::TEXT_INLINE_SOURCE_CONTENT_TYPES, true);
    }

    /**
     * The type of a stored blob whose stored type is unknown, from its first bytes (a ranged read), written back to
     * the blob and to the versions and nodes that show it (only where their own type is unknown too), so the next
     * grant is cheap. A blob with a known type, or bytes the store cannot give, is returned unchanged.
     *
     * @param string|null $fileName a file's name for the blob (text subtypes, office formats)
     * @param bool $isDryRun detect only, write nothing
     */
    public function detectAndStoreContentTypeOfStoredBlob(DriveBlob $driveBlob, ?string $fileName, bool $isDryRun = false): DriveBlob
    {
        if (!static::isContentTypeUnknown($driveBlob->contentType)) {
            return $driveBlob;
        }
        $detectedContentType = $this->readContentTypeOfStoredBlob($driveBlob, $fileName);
        if ($detectedContentType === null || $detectedContentType === UntrustedContentHeaders::normalizeContentType($driveBlob->contentType)) {
            return $driveBlob;
        }
        $driveBlob->contentType = $detectedContentType;
        if ($isDryRun) {
            return $driveBlob;
        }
        $driveBlob->updatePartialIgnoringRights('contentType');
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        $driveVersionsService->applyContentTypeOfBlob($driveBlob);
        return $driveBlob;
    }

    /**
     * The type a stored blob's first bytes name ({@see detectContentTypeOfBytes()}, a ranged read of
     * {@see CONTENT_TYPE_DETECTION_HEAD_BYTES}); null when the store cannot give the bytes.
     *
     * @param string|null $fileName a file's name for the blob (text subtypes, office formats)
     */
    public function readContentTypeOfStoredBlob(DriveBlob $driveBlob, ?string $fileName): ?string
    {
        if ($driveBlob->storageKey === null || $driveBlob->storageKey === '') {
            return null;
        }
        if ($driveBlob->sizeBytes !== null && (int)$driveBlob->sizeBytes === 0) {
            return static::detectContentTypeOfBytes('', $fileName, $driveBlob->contentType);
        }
        $headLength = (int)$driveBlob->sizeBytes > 0 ? min((int)$driveBlob->sizeBytes, self::CONTENT_TYPE_DETECTION_HEAD_BYTES) : self::CONTENT_TYPE_DETECTION_HEAD_BYTES;
        try {
            $headBytes = $this->getObjectStorage()->getObjectContentRange((string)$driveBlob->storageKey, 0, $headLength);
        } catch (Throwable) {
            return null;
        }
        return $headBytes === null ? null : static::detectContentTypeOfBytes($headBytes, $fileName, $driveBlob->contentType);
    }

    /**
     * Blobs whose stored type is unknown (missing or `application/octet-stream`) or an unrefined `text/x-*` guess, by
     * id after `$afterDriveBlobId`, for the content type backfill (a `text/x-*` type the drive serves as text, e.g.
     * `text/x-markdown`, is re-read and stays as it is). Every space (a system job; the caller runs as the CLI account).
     */
    public function findBlobsWithUnknownContentType(int $afterDriveBlobId, int $limit, ?int $driveSpaceId = null): DriveBlobs
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.id > :afterDriveBlobId")->setParameter('afterDriveBlobId', $afterDriveBlobId)
            ->andWhere("({$alias}.contentType IS NULL OR {$alias}.contentType = '' OR {$alias}.contentType = :opaqueContentType OR {$alias}.contentType LIKE :textSubtypePattern)")
            ->setParameter('opaqueContentType', UntrustedContentHeaders::OPAQUE_CONTENT_TYPE)
            ->setParameter('textSubtypePattern', 'text/x-%')
            ->andWhere("{$alias}.storageKey IS NOT NULL")
            ->orderBy("{$alias}.id", 'ASC')->setMaxResults(max(1, $limit));
        if ($driveSpaceId !== null) {
            $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")->setParameter('driveSpaceId', $driveSpaceId);
        }
        $driveBlobs = $repoClass->find($queryBuilder, false);
        return $driveBlobs instanceof DriveBlobs ? $driveBlobs : new DriveBlobs();
    }

    /**
     * The type libmagic reads from a file's bytes (`application/octet-stream` when it cannot tell): for the type
     * policy's check that the bytes fit the name; never stored or served.
     *
     * @param string $filePath server-generated
     */
    public static function sniffContentTypeOfFile(string $filePath): string
    {
        $rasterMimeType = RasterImageDecoder::detectMimeType(RasterImageDecoder::readHead($filePath));
        if ($rasterMimeType !== null) {
            return $rasterMimeType;
        }
        if (!class_exists(finfo::class)) {
            return UntrustedContentHeaders::OPAQUE_CONTENT_TYPE;
        }
        $sniffedContentType = (new finfo(FILEINFO_MIME_TYPE))->file($filePath);
        return is_string($sniffedContentType) && $sniffedContentType !== '' ? strtolower($sniffedContentType) : UntrustedContentHeaders::OPAQUE_CONTENT_TYPE;
    }

    /**
     * The released bytes of the spaces by what they hold ({@see DriveSpaceUsage}): one grouped query; each released blob
     * counts once, as a current version of a live file, else as trash (a version of a trashed file, or a version in the
     * trash on its own), else as an older
     * version (or unreferenced, until the sweep). Not released blobs are left out (the quota's `pendingBytes`). A space
     * without released blobs is missing from the answer. Reads every blob of the spaces: no rights condition (counters
     * of spaces the caller already holds).
     *
     * @param int[] $driveSpaceIds
     */
    public function findSpaceUsages(array $driveSpaceIds): DriveSpaceUsages
    {
        $driveSpaceUsages = new DriveSpaceUsages();
        $driveSpaceIds = array_values(array_unique(array_filter(array_map('intval', $driveSpaceIds))));
        if ($driveSpaceIds === []) {
            return $driveSpaceUsages;
        }
        $blobTableName = (DBDriveBlob::BASE_ORM_MODEL)::getTableName();
        $versionTableName = (DBDriveFileVersion::BASE_ORM_MODEL)::getTableName();
        $nodeTableName = (DBDriveNode::BASE_ORM_MODEL)::getTableName();
        $rows = EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'SELECT `blobUse`.`driveSpaceId`,'
            . ' SUM(CASE WHEN `blobUse`.`isCurrentOfLiveFile` = 1 THEN `blobUse`.`sizeBytes` ELSE 0 END) AS `currentVersionBytes`,'
            . ' SUM(CASE WHEN `blobUse`.`isCurrentOfLiveFile` = 0 AND `blobUse`.`isOfTrashedFile` = 1 THEN `blobUse`.`sizeBytes` ELSE 0 END) AS `trashedBytes`,'
            . ' SUM(CASE WHEN `blobUse`.`isCurrentOfLiveFile` = 0 AND `blobUse`.`isOfTrashedFile` = 0 THEN `blobUse`.`sizeBytes` ELSE 0 END) AS `olderVersionBytes`'
            . ' FROM (SELECT `blob`.`id`, `blob`.`driveSpaceId`, MAX(COALESCE(`blob`.`sizeBytes`, 0)) AS `sizeBytes`,'
            . ' MAX(CASE WHEN `node`.`id` IS NOT NULL AND `node`.`trashedAt` IS NULL AND `node`.`currentVersionId` = `version`.`id` THEN 1 ELSE 0 END) AS `isCurrentOfLiveFile`,'
            . ' MAX(CASE WHEN `node`.`trashedAt` IS NOT NULL OR `version`.`trashedAt` IS NOT NULL THEN 1 ELSE 0 END) AS `isOfTrashedFile`'
            . ' FROM `' . $blobTableName . '` `blob`'
            . ' LEFT JOIN `' . $versionTableName . '` `version` ON `version`.`driveBlobId` = `blob`.`id`'
            . ' LEFT JOIN `' . $nodeTableName . '` `node` ON `node`.`id` = `version`.`driveNodeId`'
            . ' WHERE `blob`.`driveSpaceId` IN (:driveSpaceIds) AND `blob`.`state` = :releasedState'
            . ' GROUP BY `blob`.`id`, `blob`.`driveSpaceId`) `blobUse`'
            . ' GROUP BY `blobUse`.`driveSpaceId`',
            ['driveSpaceIds' => $driveSpaceIds, 'releasedState' => DriveBlob::STATE_RELEASED],
            ['driveSpaceIds' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
        );
        foreach ($rows as $row) {
            $driveSpaceUsage = new DriveSpaceUsage();
            $driveSpaceUsage->driveSpaceId = (int)$row['driveSpaceId'];
            $driveSpaceUsage->currentVersionBytes = (int)$row['currentVersionBytes'];
            $driveSpaceUsage->olderVersionBytes = (int)$row['olderVersionBytes'];
            $driveSpaceUsage->trashedBytes = (int)$row['trashedBytes'];
            $driveSpaceUsages->add($driveSpaceUsage);
        }
        return $driveSpaceUsages;
    }

    /**
     * Blobs stored BLOCKED although their scan only failed (the scanner could not run): rc.1 wrote a failed scan as
     * BLOCKED with the reason `scan failed (exit …): …`, so they were never scanned again. Matched by state BLOCKED and a
     * reason starting with {@see DriveBlob::STATE_REASON_SCAN_FAILED_PREFIX}; a malware finding (`malware: …`, the
     * scanner's signature) and a type-policy refusal (`type policy: …`) never match. Oldest first.
     */
    public function findBlobsBlockedByFailedScan(int $limit = 100): DriveBlobs
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.state = :state")->setParameter('state', DriveBlob::STATE_BLOCKED)
            ->andWhere("{$alias}.stateReason LIKE :scanFailedReason")->setParameter('scanFailedReason', DriveBlob::STATE_REASON_SCAN_FAILED_PREFIX . '%')
            ->orderBy("{$alias}.id", 'ASC')->setMaxResults(max(1, $limit));
        $driveBlobs = $repoClass->find($queryBuilder, false);
        return $driveBlobs instanceof DriveBlobs ? $driveBlobs : new DriveBlobs();
    }

    /**
     * Blobs blocked only because they were above the scanner's limit (`stateReasonCode` SCAN_TOO_LARGE) that the
     * current limit allows: size at most `$maxScannableBytes`, and the limit of their last check lower than it or
     * unknown (`scanLimitBytes` null: written before the field). Oldest first.
     */
    public function findBlobsBlockedByScanLimit(int $maxScannableBytes, int $limit = 100): DriveBlobs
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.state = :state")->setParameter('state', DriveBlob::STATE_BLOCKED)
            ->andWhere("{$alias}.stateReasonCode = :stateReasonCode")->setParameter('stateReasonCode', DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE)
            ->andWhere("{$alias}.sizeBytes <= :maxScannableBytes")->setParameter('maxScannableBytes', $maxScannableBytes)
            ->andWhere($queryBuilder->expr()->orX("{$alias}.scanLimitBytes IS NULL", "{$alias}.scanLimitBytes < :maxScannableBytes"))
            ->orderBy("{$alias}.id", 'ASC')->setMaxResults(max(1, $limit));
        $driveBlobs = $repoClass->find($queryBuilder, false);
        return $driveBlobs instanceof DriveBlobs ? $driveBlobs : new DriveBlobs();
    }

    /**
     * Puts a blob {@see findBlobsBlockedByScanLimit()} found back on the scan path (SCAN_FAILED; reason, code and limit
     * kept until the scan writes new ones): compare-and-set from BLOCKED with the code SCAN_TOO_LARGE, so a blob another
     * process changed meanwhile is left alone.
     *
     * @return bool true when this call moved it
     */
    public function markScanLimitBlockForRescan(DriveBlob $driveBlob): bool
    {
        if (!$driveBlob->isBlockedByScanLimit()) {
            return false;
        }
        $repoClass = $this->getEntitySetRepoClassInstance();
        $alias = $repoClass::getBaseModelAlias();
        $movedRowCount = (int)$repoClass::createQueryBuilder()
            ->update(DBDriveBlob::BASE_ORM_MODEL, $alias)
            ->set("{$alias}.state", ':scanFailedState')->setParameter('scanFailedState', DriveBlob::STATE_SCAN_FAILED)
            ->andWhere("{$alias}.id = :driveBlobId")->setParameter('driveBlobId', (int)$driveBlob->id)
            ->andWhere("{$alias}.state = :blockedState")->setParameter('blockedState', DriveBlob::STATE_BLOCKED)
            ->andWhere("{$alias}.stateReasonCode = :stateReasonCode")->setParameter('stateReasonCode', DriveBlob::STATE_REASON_CODE_SCAN_TOO_LARGE)
            ->getQuery()->execute();
        if ($movedRowCount === 1) {
            $driveBlob->state = DriveBlob::STATE_SCAN_FAILED;
            return true;
        }
        return false;
    }

    /**
     * Puts a blob {@see findBlobsBlockedByFailedScan()} found back on the retry path (SCAN_FAILED, reason kept):
     * compare-and-set from BLOCKED, so a blob another process changed meanwhile is left alone.
     *
     * @return bool true when this call moved it
     */
    public function markBlockedScanFailureForRescan(DriveBlob $driveBlob): bool
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $alias = $repoClass::getBaseModelAlias();
        $movedRowCount = (int)$repoClass::createQueryBuilder()
            ->update(DBDriveBlob::BASE_ORM_MODEL, $alias)
            ->set("{$alias}.state", ':scanFailedState')->setParameter('scanFailedState', DriveBlob::STATE_SCAN_FAILED)
            ->andWhere("{$alias}.id = :driveBlobId")->setParameter('driveBlobId', (int)$driveBlob->id)
            ->andWhere("{$alias}.state = :blockedState")->setParameter('blockedState', DriveBlob::STATE_BLOCKED)
            ->andWhere("{$alias}.stateReason LIKE :scanFailedReason")->setParameter('scanFailedReason', DriveBlob::STATE_REASON_SCAN_FAILED_PREFIX . '%')
            ->getQuery()->execute();
        if ($movedRowCount === 1) {
            $driveBlob->state = DriveBlob::STATE_SCAN_FAILED;
            return true;
        }
        return false;
    }

    /**
     * Blobs whose scan failed, oldest first: the maintenance scans them again. A blob whose last ingest message still
     * waits is left out ({@see addNoPendingIngestMessageCondition()}).
     */
    public function findBlobsWithFailedScan(int $limit = 100): DriveBlobs
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.state = :state")->setParameter('state', DriveBlob::STATE_SCAN_FAILED);
        $this->addNoPendingIngestMessageCondition($queryBuilder, $alias);
        $queryBuilder->orderBy("{$alias}.id", 'ASC')->setMaxResults(max(1, $limit));
        $driveBlobs = $repoClass->find($queryBuilder, false);
        return $driveBlobs instanceof DriveBlobs ? $driveBlobs : new DriveBlobs();
    }

    /**
     * Keeps only blobs without a waiting ingest message: never dispatched, handled since the last dispatch, or the last
     * dispatch older than `ingestLostMessageHours` (a lost message). Every dispatch clears `ingestHandledAt`, so
     * "handled since" is never a completion of an earlier message in the same second (the stamps keep whole seconds).
     * The maintenance filters in SQL so a batch never fills with blobs it skips.
     */
    public function addNoPendingIngestMessageCondition(DoctrineQueryBuilder $queryBuilder, string $blobAlias, string $parameterSuffix = ''): DoctrineQueryBuilder
    {
        $lostBeforeParameter = 'ingestLostBefore' . $parameterSuffix;
        return $queryBuilder
            ->andWhere($queryBuilder->expr()->orX(
                "{$blobAlias}.ingestDispatchedAt IS NULL",
                "{$blobAlias}.ingestHandledAt >= {$blobAlias}.ingestDispatchedAt",
                "{$blobAlias}.ingestDispatchedAt < :{$lostBeforeParameter}"
            ))
            ->setParameter($lostBeforeParameter, DateTime::fromTimestamp(time() - static::findIngestLostMessageHours() * 3600)->format('Y-m-d H:i:s'));
    }

    /** `CloudDrive.Server.settings.ingestLostMessageHours`: after this long an unhandled ingest message counts as lost (default 6) */
    public static function findIngestLostMessageHours(): int
    {
        return max(1, (int)(DriveServerSettings::get('settings.ingestLostMessageHours') ?? 6));
    }

    /**
     * Stamps the dispatch of an ingest message for the blob (database time), before the message is sent, and clears
     * the handled stamp of the message before it ({@see addNoPendingIngestMessageCondition()}); `$isDispatched` false
     * clears the dispatch again when it failed. Answers the stamp ({@see findIngestDispatchedAt()}): the message
     * carries it, so its completion is matched to this dispatch ({@see markIngestHandled()}).
     */
    public function markIngestDispatched(int $driveBlobId, bool $isDispatched = true): ?string
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder = $repoClass::createQueryBuilder()
            ->update(DBDriveBlob::BASE_ORM_MODEL, $alias)
            ->set("{$alias}.ingestDispatchedAt", $isDispatched ? 'CURRENT_TIMESTAMP()' : 'NULL');
        if ($isDispatched) {
            $queryBuilder->set("{$alias}.ingestHandledAt", 'NULL');
        }
        $queryBuilder
            ->andWhere("{$alias}.id = :driveBlobId")->setParameter('driveBlobId', $driveBlobId)
            ->getQuery()->execute();
        return $isDispatched ? $this->findIngestDispatchedAt($driveBlobId) : null;
    }

    /**
     * The blob's dispatch stamp as stored (`Y-m-d H:i:s`, database time): the dispatch an ingest message belongs to.
     * Two dispatches never share one while a message waits (a new one needs the last handled, or lost for
     * `ingestLostMessageHours`).
     */
    public function findIngestDispatchedAt(int $driveBlobId): ?string
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $alias = $repoClass::getBaseModelAlias();
        $rows = $repoClass::createQueryBuilder()
            ->select("{$alias}.ingestDispatchedAt AS ingestDispatchedAt")
            ->from(DBDriveBlob::BASE_ORM_MODEL, $alias)
            ->andWhere("{$alias}.id = :driveBlobId")->setParameter('driveBlobId', $driveBlobId)
            ->getQuery()->getArrayResult();
        $dispatchedAt = $rows[0]['ingestDispatchedAt'] ?? null;
        return $dispatchedAt instanceof \DateTimeInterface ? $dispatchedAt->format('Y-m-d H:i:s') : (is_string($dispatchedAt) && $dispatchedAt !== '' ? substr($dispatchedAt, 0, 19) : null);
    }

    /**
     * Sends the ingest of a blob without a version ({@see DriveIngestBlobMessage}, K11's job) once: the dispatch stamp
     * is set by one compare-and-set that holds only while the blob is PENDING or SCAN_FAILED and has no waiting ingest
     * message ({@see addNoPendingIngestMessageCondition()}), so a repeated K11 call or maintenance run sends no second
     * message. False: nothing sent (another message waits, or the blob left those states).
     */
    public function dispatchIngestOfBlobWithoutVersion(int $driveBlobId, ?string $fileName = null): bool
    {
        return $this->dispatchIngestOfBlobWithoutVersionWithScanChoice($driveBlobId, $fileName, true);
    }

    /**
     * {@see dispatchIngestOfBlobWithoutVersion()} with K11's `isScanned`: false sends the job with a
     * {@see \DDD\Domain\CloudDrive\Services\Server\Messenger\DriveIngestWithoutScanStamp} (the job releases an
     * EXTERNAL space's blob without the malware scan; a consumer of an earlier release drops the stamp and scans).
     */
    public function dispatchIngestOfBlobWithoutVersionWithScanChoice(int $driveBlobId, ?string $fileName, bool $isScanned): bool
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder = $repoClass::createQueryBuilder()
            ->update(DBDriveBlob::BASE_ORM_MODEL, $alias)
            ->set("{$alias}.ingestDispatchedAt", 'CURRENT_TIMESTAMP()')
            // the new message is not handled yet: a completion of the last one in this same second never reads as its
            ->set("{$alias}.ingestHandledAt", 'NULL')
            ->andWhere("{$alias}.id = :driveBlobId")->setParameter('driveBlobId', $driveBlobId)
            ->andWhere("{$alias}.state IN (:ingestibleStates)")->setParameter('ingestibleStates', [DriveBlob::STATE_PENDING, DriveBlob::STATE_SCAN_FAILED]);
        $this->addNoPendingIngestMessageCondition($queryBuilder, $alias);
        if ((int)$queryBuilder->getQuery()->execute() !== 1) {
            return false;
        }
        try {
            $driveIngestBlobMessage = new DriveIngestBlobMessage($driveBlobId, $fileName);
            $driveIngestBlobMessage->isScanned = $isScanned;
            // the message completes only this dispatch: an older one that runs late never marks it handled
            $driveIngestBlobMessage->ingestDispatchedAt = $this->findIngestDispatchedAt($driveBlobId);
            $driveIngestBlobMessage->dispatch();
        } catch (Throwable $throwable) {
            $this->markIngestDispatched($driveBlobId, false);
            throw $throwable;
        }
        return true;
    }

    /**
     * Multi-tenant K11, F5 and F7 with `scanWaitSeconds`: waits until the blob's ingest job settled it (a state other than PENDING
     * and SCAN_FAILED, or its job handled since the last dispatch) or `$waitSeconds` (at most
     * {@see MAX_SCAN_WAIT_SECONDS}) passed, polling the blob's row; the dispatch must be committed before
     * ({@see DriveOperationsService::completeCurrentOperationAndCommit()}, with the operation's result). The wait holds the call's gateway slot, so it counts
     * against the tenant's web share. Answers the blob as it is then, null when it is gone.
     */
    public function waitForIngestOfBlob(int $driveBlobId, int $waitSeconds): ?DriveBlob
    {
        $waitEndsAt = microtime(true) + max(0, min($waitSeconds, self::MAX_SCAN_WAIT_SECONDS));
        while (!$this->isIngestOfBlobSettled($driveBlobId) && microtime(true) < $waitEndsAt) {
            usleep(self::SCAN_WAIT_POLL_MICROSECONDS);
        }
        DoctrineEntityRegistry::getInstance()->forgetEntity(DBDriveBlob::class, $driveBlobId);
        $driveBlob = $this->find($driveBlobId, false);
        return $driveBlob instanceof DriveBlob ? $driveBlob : null;
    }

    /** Whether the blob's ingest has settled: neither PENDING nor SCAN_FAILED, or its job handled since the last dispatch */
    protected function isIngestOfBlobSettled(int $driveBlobId): bool
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $alias = $repoClass::getBaseModelAlias();
        $rows = $repoClass::createQueryBuilder()
            ->select("{$alias}.state AS state", "{$alias}.ingestHandledAt AS ingestHandledAt", "{$alias}.ingestDispatchedAt AS ingestDispatchedAt")
            ->from(DBDriveBlob::BASE_ORM_MODEL, $alias)
            ->andWhere("{$alias}.id = :driveBlobId")->setParameter('driveBlobId', $driveBlobId)
            ->getQuery()->getArrayResult();
        if ($rows === []) {
            return true;
        }
        $row = $rows[0];
        if (!in_array($row['state'], [DriveBlob::STATE_PENDING, DriveBlob::STATE_SCAN_FAILED], true)) {
            return true;
        }
        // every dispatch clears the handled stamp: a stamp at all is the completion of the last dispatch's job
        return $row['ingestHandledAt'] !== null && ($row['ingestDispatchedAt'] === null || $row['ingestHandledAt'] >= $row['ingestDispatchedAt']);
    }

    /**
     * An ingest job of a blob without a version failed on the way (a read cut short, a scratch write, a store or
     * database hiccup): a PENDING blob becomes SCAN_FAILED with `$reason`, so the failed-scan maintenance
     * ({@see findBlobsWithFailedScan()}) or the next K11 call sends it again. A blob in any other state keeps
     * it. Throws when it cannot be written (the caller lets the job be retried instead).
     */
    public function markIngestFailedForRetry(int $driveBlobId, string $reason): void
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $alias = $repoClass::getBaseModelAlias();
        $repoClass::createQueryBuilder()
            ->update(DBDriveBlob::BASE_ORM_MODEL, $alias)
            ->set("{$alias}.state", ':scanFailedState')->setParameter('scanFailedState', DriveBlob::STATE_SCAN_FAILED)
            ->set("{$alias}.stateReason", ':stateReason')->setParameter('stateReason', mb_substr(DriveBlob::STATE_REASON_SCAN_FAILED_PREFIX . ': ' . $reason . '; sent again by the maintenance', 0, 1000))
            ->andWhere("{$alias}.id = :driveBlobId")->setParameter('driveBlobId', $driveBlobId)
            ->andWhere("{$alias}.state = :pendingState")->setParameter('pendingState', DriveBlob::STATE_PENDING)
            ->getQuery()->execute();
    }

    /**
     * Stamps that an ingest worker finished a message for the blob (database time; also after a failed ingest). A
     * message that carries its dispatch's stamp (`$ingestDispatchedAt`) completes only that dispatch: an older message
     * that runs after a newer dispatch replaced it (lost past `ingestLostMessageHours`) leaves the newer one waiting.
     * A message without one (sent by an earlier release) stamps as before. Answers whether it stamped.
     */
    public function markIngestHandled(int $driveBlobId, ?string $ingestDispatchedAt = null): bool
    {
        $repoClass = $this->getEntitySetRepoClassInstance();
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder = $repoClass::createQueryBuilder()
            ->update(DBDriveBlob::BASE_ORM_MODEL, $alias)
            ->set("{$alias}.ingestHandledAt", 'CURRENT_TIMESTAMP()')
            ->andWhere("{$alias}.id = :driveBlobId")->setParameter('driveBlobId', $driveBlobId);
        if ($ingestDispatchedAt !== null) {
            $queryBuilder->andWhere("{$alias}.ingestDispatchedAt = :ingestDispatchedAt")->setParameter('ingestDispatchedAt', $ingestDispatchedAt);
        }
        return (int)$queryBuilder->getQuery()->execute() > 0;
    }

    /**
     * Blobs by id (a list's batch lookup), under the caller's rights; missing ids are left out.
     *
     * @param int[] $driveBlobIds
     */
    public function findBlobsByIds(array $driveBlobIds): DriveBlobs
    {
        $driveBlobIds = array_values(array_unique(array_filter(array_map('intval', $driveBlobIds))));
        if ($driveBlobIds === []) {
            return new DriveBlobs();
        }
        $repoClass = $this->getEntitySetRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder(true);
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.id IN (:driveBlobIds)")->setParameter('driveBlobIds', $driveBlobIds);
        $driveBlobs = $repoClass->find($queryBuilder, false);
        return $driveBlobs instanceof DriveBlobs ? $driveBlobs : new DriveBlobs();
    }

    /**
     * The oldest released blob of the space with this SHA-256 that carries the record of a scan
     * ({@see buildRecordedScanCondition()}): a blob released without a scan (a system folder without `scan`), or one
     * whose scan nothing records (ingested before the scanner's limit was stored, or by a scanner that reports no
     * limit), is never answered, so it is never reused for another write. `$isForReuse` (default) takes its row FOR
     * SHARE: until the caller's transaction ends the purge cannot mark it ({@see markForPurge()} takes it FOR UPDATE),
     * and a blob marked meanwhile is no longer RELEASED and not answered. Without an open transaction the lock ends
     * with the statement: a caller that reuses the blob opens one ({@see reuseReleasedBlobFor()}).
     */
    public function findReleasedBlobBySha256(int $driveSpaceId, string $sha256, bool $isForReuse = true): ?DriveBlob
    {
        $foundBlobId = EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "blob"."id" FROM "' . DBDriveBlobModel::getTableName() . '" "blob"
             WHERE "blob"."driveSpaceId" = ? AND "blob"."sha256" = ? AND "blob"."state" = ? AND ' . $this->buildRecordedScanCondition('blob') . '
             ORDER BY "blob"."id" ASC LIMIT 1' . ($isForReuse ? ' FOR SHARE' : ''),
            [$driveSpaceId, $sha256, DriveBlob::STATE_RELEASED]
        );
        $driveBlob = $foundBlobId !== false ? $this->find((int)$foundBlobId, false) : null;
        return $driveBlob instanceof DriveBlob ? $driveBlob : null;
    }

    /**
     * The SQL condition (PostgreSQL, on the blob table under `$blobAlias`) of a blob whose scan is recorded: the ingest
     * stored the limit of the scanner that checked it (`scanLimitBytes`). Every scanned release stores it (clamd always
     * reports its limit); a release without a scan (a system folder without `scan`) stores null, and so did blobs
     * ingested before the limit was stored and scanners that report no limit: those prove nothing and count as
     * unscanned. Only blobs with the record are reused by their SHA-256 ({@see findReleasedBlobBySha256()}); a move out
     * of a system folder scans the others ({@see DriveNodesService::requeueUnscannedBlobsOfNodes()}). With the scanner
     * `none` (development only) nothing is scanned and a fresh write is released unchecked as well: every released
     * blob counts.
     */
    public function buildRecordedScanCondition(string $blobAlias): string
    {
        if ($this->isScanSwitchedOff()) {
            return 'TRUE';
        }
        return '"' . $blobAlias . '"."scanLimitBytes" IS NOT NULL';
    }

    /**
     * The SQL condition of a blob whose release rests on a verdict: our scan's record ({@see buildRecordedScanCondition()})
     * or the provider's verdict of a copy from a connected drive ({@see DriveProviderMalwareScansService::STATE_REASON_CODE_PROVIDER_SCANNED}).
     * The passes that put unscanned releases back into the scan (a move out of `work/`, the maintenance) leave such a
     * blob alone; the reuse by SHA-256 still needs our own record.
     */
    public function buildRecordedVerdictCondition(string $blobAlias): string
    {
        // COALESCE: a NULL code must make the condition false, never unknown (a NOT of it would skip the row)
        return '(' . $this->buildRecordedScanCondition($blobAlias) . ' OR COALESCE("' . $blobAlias . '"."stateReasonCode", \'\') = \''
            . DriveProviderMalwareScansService::STATE_REASON_CODE_PROVIDER_SCANNED . '\')';
    }

    public function getDriveProviderMalwareScansService(): DriveProviderMalwareScansService
    {
        /** @var DriveProviderMalwareScansService $driveProviderMalwareScansService */
        $driveProviderMalwareScansService = DDDService::instance()->getService(DriveProviderMalwareScansService::class);
        return $driveProviderMalwareScansService;
    }

    /** True while the setting `malwareScanner` is `none` (development only): the ingest scans nothing */
    public function isScanSwitchedOff(): bool
    {
        return $this->getDriveMalwareScannersService()->findConfiguredScannerName() === DriveMalwareScannersService::SCANNER_NONE;
    }

    /**
     * Whether a reserve with a known idempotency key answers this blob again (a resumed or retried upload): the same
     * size, and neither failed, being purged nor an expired unfinished upload (its parts may be gone) — else the reserve
     * starts a new blob.
     */
    public function isBlobResumable(DriveBlob $driveBlob, int $sizeBytes): bool
    {
        if ((int)$driveBlob->sizeBytes !== $sizeBytes) {
            return false;
        }
        if (in_array($driveBlob->state, [DriveBlob::STATE_FAILED, DriveBlob::STATE_SCAN_FAILED, DriveBlob::STATE_PURGING], true)) {
            return false;
        }
        return !($driveBlob->state === DriveBlob::STATE_UPLOADING && isset($driveBlob->expiresAt) && $driveBlob->expiresAt->getTimestamp() <= time());
    }

    /** The newest blob of a space reserved with this idempotency key. */
    public function findBlobByIdempotencyKey(DriveSpace $driveSpace, string $idempotencyKey): ?DriveBlob
    {
        $repoClass = $this->getEntityRepoClassInstance();
        $queryBuilder = $repoClass::createQueryBuilder();
        $alias = $repoClass::getBaseModelAlias();
        $queryBuilder->andWhere("{$alias}.driveSpaceId = :driveSpaceId")
            ->andWhere("{$alias}.idempotencyKey = :idempotencyKey")
            ->setParameter('driveSpaceId', (int)$driveSpace->id)
            ->setParameter('idempotencyKey', $idempotencyKey)
            ->orderBy("{$alias}.id", 'DESC')
            ->setMaxResults(1);
        $driveBlob = $repoClass->find($queryBuilder, false);
        return $driveBlob instanceof DriveBlob ? $driveBlob : null;
    }

    /**
     * Writes the whole content of a single-part upload from a stream (the request body), never into memory; a second
     * PUT before the completion replaces the first. An announced MD5 is checked against the bytes.
     *
     * Every attempt writes an object of its own ({@see buildUploadAttemptStorageKey()}), never the blob's current key,
     * and only then points the row at it, if the blob is still UPLOADING (compare and set, {@see pointUploadAtAttempt()}).
     * A PUT that ends after the completion ({@see completeUpload()} holds the row FOR UPDATE) therefore never becomes
     * the blob's content: its object is deleted and it answers 409 `UPLOAD_COMPLETED`. The object it replaced (an
     * earlier attempt) is deleted and a multipart upload of the blob aborted after the commit. Before the bytes the row is
     * marked (`uploadAttemptsSweepAfter`), so an attempt object a crash leaves behind is found by the maintenance
     * ({@see DriveMaintenanceService::sweepUploadAttempts()}).
     *
     * @param resource $stream
     * @throws BadRequestException not an open single-part upload, another length, another MD5
     * @throws DriveServiceConflictException the upload was completed or given up while the bytes arrived
     * @throws InternalErrorException
     */
    public function writeUploadContent(DriveBlob $driveBlob, mixed $stream, int $contentLength): void
    {
        $this->requireOpenUpload($driveBlob);
        if ($contentLength !== (int)$driveBlob->sizeBytes) {
            throw new BadRequestException(sprintf('The upload has %d bytes; the body has %d.', (int)$driveBlob->sizeBytes, $contentLength));
        }
        $stream = static::requireSeekableStream($stream);
        if ($driveBlob->contentMd5 !== null && $driveBlob->contentMd5 !== '' && !hash_equals($driveBlob->contentMd5, static::calculateBase64Md5OfStream($stream))) {
            throw new BadRequestException('The body does not match the announced Content-MD5.');
        }
        if (!$this->markUploadAttempt((int)$driveBlob->id)) {
            throw DriveServiceConflictException::withReason(DriveReasonCodes::UPLOAD_COMPLETED, 'This upload is complete or gone; reserve a new one.');
        }
        $attemptStorageKey = static::buildUploadAttemptStorageKey((int)$driveBlob->driveSpaceId, (int)$driveBlob->id);
        $this->getStreamingObjectStorage()->putObjectFromStream($attemptStorageKey, $stream, $contentLength, $driveBlob->contentType);
        $replacedUpload = $this->getDriveTransactionsService()->runInTransaction($this->pointUploadAtAttempt(...), (int)$driveBlob->id, $attemptStorageKey);
        if ($replacedUpload === null) {
            // completed or given up while the bytes arrived: this attempt is never the blob's content
            $this->getObjectStorage()->deleteObject($attemptStorageKey);
            throw DriveServiceConflictException::withReason(DriveReasonCodes::UPLOAD_COMPLETED, 'The upload was completed or given up while this content arrived; it was discarded.');
        }
        // what the attempt replaced, once the new key is committed: an earlier attempt's object, a multipart upload
        $this->getDriveAfterCommitService()->runAfterCommit($this->deleteCancelledUploadObject(...), $replacedUpload->storageKey, $replacedUpload->multipartUploadId);
        $driveBlob->storageKey = $attemptStorageKey;
        $driveBlob->multipartUploadId = null;
    }

    /**
     * Marks the row before an attempt's bytes go to the store (outside the work's transaction, so it stays even if the
     * attempt crashes): the maintenance looks below the blob's attempt prefix from `unfinishedUploadExpiryHours` on.
     * Answers false when the blob is no longer UPLOADING.
     */
    protected function markUploadAttempt(int $driveBlobId): bool
    {
        return EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . DBDriveBlobModel::getTableName() . '" SET "uploadAttemptsSweepAfter" = NOW() + make_interval(hours => ?), "updated" = NOW()
             WHERE "id" = ? AND "state" = ?',
            [$this->getUnfinishedUploadExpiryHours(), $driveBlobId, DriveBlob::STATE_UPLOADING]
        ) > 0;
    }

    /**
     * {@see writeUploadContent()}'s compare and set, inside its transaction: the row locked, still UPLOADING, then
     * pointed at the attempt's object with its multipart upload forgotten. Answers what the row pointed at before, null
     * when the blob is no longer UPLOADING.
     */
    protected function pointUploadAtAttempt(int $driveBlobId, string $attemptStorageKey): ?DriveUploadObject
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveBlobModel::getTableName();
        $row = $connection->fetchAssociative('SELECT "state", "storageKey", "multipartUploadId" FROM "' . $tableName . '" WHERE "id" = ? FOR UPDATE', [$driveBlobId]);
        if ($row === false || $row['state'] !== DriveBlob::STATE_UPLOADING) {
            return null;
        }
        $connection->executeStatement(
            'UPDATE "' . $tableName . '" SET "storageKey" = ?, "multipartUploadId" = NULL, "updated" = NOW() WHERE "id" = ?',
            [$attemptStorageKey, $driveBlobId]
        );
        return DriveUploadObject::create((string)$row['storageKey'], $row['multipartUploadId'] !== null ? (string)$row['multipartUploadId'] : null);
    }

    /**
     * Writes one part of a multipart upload from a stream (the request body) into the store's multipart upload: every
     * part but the last has `partSizeBytes`, the last the rest. Sending a part again replaces it (resume after a stall).
     *
     * @param resource $stream
     * @throws BadRequestException not an open multipart upload, a part number or length that does not fit
     * @throws InternalErrorException
     */
    public function writeUploadPart(DriveBlob $driveBlob, int $partNumber, mixed $stream, int $contentLength, ?string $contentMd5 = null): ObjectStorageUploadedPart
    {
        $this->requireOpenUpload($driveBlob);
        if ($driveBlob->multipartUploadId === null) {
            throw new BadRequestException('This upload is sent in one request: PUT the content to …/content.');
        }
        $partSizeBytes = $this->findPartSizeBytes((int)$driveBlob->sizeBytes);
        $partCount = max(1, (int)ceil((int)$driveBlob->sizeBytes / $partSizeBytes));
        if ($partNumber < 1 || $partNumber > $partCount) {
            throw new BadRequestException(sprintf('The upload has parts 1 to %d.', $partCount));
        }
        $expectedLength = $partNumber < $partCount ? $partSizeBytes : (int)$driveBlob->sizeBytes - ($partCount - 1) * $partSizeBytes;
        if ($contentLength !== $expectedLength) {
            throw new BadRequestException(sprintf('Part %d has %d bytes; the body has %d.', $partNumber, $expectedLength, $contentLength));
        }
        return $this->getStreamingObjectStorage()->uploadPartFromStream(
            (string)$driveBlob->storageKey,
            (string)$driveBlob->multipartUploadId,
            $partNumber,
            static::requireSeekableStream($stream),
            $contentLength,
            $contentMd5 !== null && $contentMd5 !== '' ? $contentMd5 : null
        );
    }

    /**
     * The store of the file bytes as a streaming store: every byte between a client and the store passes the backend.
     *
     * @throws InternalErrorException
     */
    public function getStreamingObjectStorage(): StreamingObjectStorage
    {
        $objectStorage = $this->getObjectStorage();
        if (!$objectStorage instanceof StreamingObjectStorage) {
            throw new InternalErrorException(sprintf('The cloud drive streams its files: the store driver %s must implement %s.', $objectStorage::class, StreamingObjectStorage::class));
        }
        return $objectStorage;
    }

    /**
     * @throws BadRequestException
     */
    protected function requireOpenUpload(DriveBlob $driveBlob): void
    {
        if ($driveBlob->state !== DriveBlob::STATE_UPLOADING) {
            throw new BadRequestException('This upload is complete or gone; reserve a new one.');
        }
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveBlob->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
    }

    /**
     * The stream itself when it can be read twice (a file, `php://temp`, `php://input` under PHP-FPM); otherwise its
     * bytes copied once into `php://temp` (2 MB in memory, the rest on disk).
     *
     * @param resource $stream
     * @return resource
     * @throws BadRequestException
     */
    public static function requireSeekableStream(mixed $stream): mixed
    {
        if (!is_resource($stream)) {
            throw new BadRequestException('The request has no body.');
        }
        if (stream_get_meta_data($stream)['seekable']) {
            return $stream;
        }
        $temporaryStream = fopen('php://temp/maxmemory:2097152', 'r+b');
        stream_copy_to_stream($stream, $temporaryStream);
        rewind($temporaryStream);
        return $temporaryStream;
    }

    /** @param resource $stream a seekable stream, read from its start and rewound */
    public static function calculateBase64Md5OfStream(mixed $stream): string
    {
        rewind($stream);
        $hashContext = hash_init('md5');
        hash_update_stream($hashContext, $stream);
        rewind($stream);
        return base64_encode(hash_final($hashContext, true));
    }

    /** The reason code of an upload its caller cancelled (F8): its bytes went back at once, the sweep's purge keeps them */
    public const string REASON_UPLOAD_CANCELLED = 'UPLOAD_CANCELLED';

    /**
     * F8: an UPLOADING blob is given up: its multipart upload is aborted, what arrived is deleted, its reserved bytes go
     * back to the quota at once and it becomes FAILED (`UPLOAD_CANCELLED`). A cancelled blob answers the same again;
     * any other state is refused. Answers the bytes given back.
     *
     * @throws BadRequestException
     */
    public function cancelUpload(DriveBlob $driveBlob): int
    {
        if ($driveBlob->state === DriveBlob::STATE_FAILED && ($driveBlob->stateReasonCode ?? null) === self::REASON_UPLOAD_CANCELLED) {
            return (int)$driveBlob->sizeBytes;
        }
        if ($driveBlob->state !== DriveBlob::STATE_UPLOADING) {
            throw \DDD\Modules\CloudDriveServer\Exceptions\DriveServiceBadRequestException::withReason(\DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes::UPLOAD_NOT_CANCELLABLE, sprintf('Only an upload still uploading can be cancelled (this one is %s).', $driveBlob->state));
        }
        $storageKey = (string)$driveBlob->storageKey;
        $multipartUploadId = $driveBlob->multipartUploadId;
        // the store after the commit: a rolled back cancel keeps the upload whole
        $this->getDriveAfterCommitService()->runAfterCommit($this->deleteCancelledUploadObject(...), $storageKey, $multipartUploadId);
        $this->getDriveSpacesService()->releaseBytes((int)$driveBlob->driveSpaceId, (int)$driveBlob->sizeBytes);
        $driveBlob->state = DriveBlob::STATE_FAILED;
        $driveBlob->stateReason = 'the upload was cancelled';
        $driveBlob->stateReasonCode = self::REASON_UPLOAD_CANCELLED;
        $driveBlob->multipartUploadId = null;
        $driveBlob->updatePartialIgnoringRights('state', 'stateReason', 'stateReasonCode', 'multipartUploadId');
        return (int)$driveBlob->sizeBytes;
    }

    /** After the commit of a cancel: the multipart upload aborted, the object deleted */
    protected function deleteCancelledUploadObject(string $storageKey, ?string $multipartUploadId): void
    {
        $objectStorage = $this->getObjectStorage();
        if ($multipartUploadId !== null) {
            $objectStorage->abortMultipartUpload($storageKey, $multipartUploadId);
        }
        $objectStorage->deleteObject($storageKey);
    }

    /**
     * Deletes the single-PUT attempt objects of a blob below its attempt prefix, except `$keptStorageKey` (the blob's
     * current key) and what is derived from it; answers the deleted keys
     *
     * @return string[]
     */
    public function deleteUploadAttemptObjects(int $driveSpaceId, int $driveBlobId, ?string $keptStorageKey, bool $isDryRun = false): array
    {
        $objectStorage = $this->getObjectStorage();
        $deletedKeys = [];
        foreach ($objectStorage->listObjects(static::buildUploadAttemptBlobPrefix($driveSpaceId, $driveBlobId))->getElements() as $objectStorageObject) {
            if ($keptStorageKey !== null && ($objectStorageObject->key === $keptStorageKey || str_starts_with($objectStorageObject->key, $keptStorageKey . '.'))) {
                continue;
            }
            $deletedKeys[] = $objectStorageObject->key;
        }
        if ($deletedKeys !== [] && !$isDryRun) {
            $objectStorage->deleteObjects($deletedKeys);
        }
        return $deletedKeys;
    }

    public function markFailed(DriveBlob $driveBlob, string $reason): void
    {
        $driveBlob->state = DriveBlob::STATE_FAILED;
        $driveBlob->stateReason = mb_substr($reason, 0, 1000);
        $driveBlob->updatePartialIgnoringRights('state', 'stateReason');
    }

    /**
     * Marks a blob for purge (PURGING) when nothing references it: no version, no working-copy entry (staged or base).
     * The row is taken FOR UPDATE first, so a reuse holding it FOR SHARE ({@see findReleasedBlobBySha256()}) finishes
     * before; the references are read after the lock (a new statement sees what that reuse committed). Answers whether
     * it was marked. The sweep ({@see purgeBlob()}) deletes object and row after the mark is committed.
     */
    public function markForPurge(DriveBlob $driveBlob): bool
    {
        $isMarked = (bool)$this->getDriveTransactionsService()->runInTransaction($this->markForPurgeIfUnreferenced(...), (int)$driveBlob->id);
        if ($isMarked) {
            $driveBlob->state = DriveBlob::STATE_PURGING;
        }
        return $isMarked;
    }

    /** {@see markForPurge()} inside its transaction: the row locked FOR UPDATE, then the references read */
    protected function markForPurgeIfUnreferenced(int $driveBlobId): bool
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $state = $connection->fetchOne('SELECT "state" FROM "' . DBDriveBlobModel::getTableName() . '" WHERE "id" = ? FOR UPDATE', [$driveBlobId]);
        if ($state === false || $this->isBlobReferenced($driveBlobId)) {
            return false;
        }
        $connection->executeStatement('UPDATE "' . DBDriveBlobModel::getTableName() . '" SET "state" = ?, "updated" = NOW() WHERE "id" = ?', [DriveBlob::STATE_PURGING, $driveBlobId]);
        return true;
    }

    /** Whether a version or a working-copy entry (its staged blob, or the blob of its base version) uses the blob */
    public function isBlobReferenced(int $driveBlobId): bool
    {
        return (bool)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM "' . DBDriveFileVersionModel::getTableName() . '" WHERE "driveBlobId" = :driveBlobId)
                 OR EXISTS (SELECT 1 FROM "' . DBDriveWorkingCopyEntryModel::getTableName() . '" WHERE "stagedDriveBlobId" = :driveBlobId)
                 OR EXISTS (SELECT 1 FROM "' . DBDriveWorkingCopyEntryModel::getTableName() . '" baseEntry
                            JOIN "' . DBDriveFileVersionModel::getTableName() . '" baseVersion ON baseVersion."id" = baseEntry."baseVersionId"
                            WHERE baseVersion."driveBlobId" = :driveBlobId)',
            ['driveBlobId' => $driveBlobId]
        );
    }

    /**
     * Deletes the object and the row of a blob the sweep found: marked PURGING, an unfinished upload, staged or failed
     * blob past its expiry, or an abandoned PENDING blob ({@see buildAbandonedPendingCondition()}); never while
     * something references it. Runs only outside a transaction: inside one it waits for the outermost commit
     * ({@see DriveAfterCommitService}), so a rolled back purge finds its objects. The row is locked and checked again;
     * the objects go first and the row last, so a crash in between leaves a row the next sweep finishes.
     * `$isSkippedWhenLocked` takes the row `FOR UPDATE SKIP LOCKED`: a row a write holds right now (a version being
     * written on the blob holds it FOR SHARE, {@see lockBlobForUse()}) is left for the next run instead of waited for.
     * Answers whether it was purged.
     */
    public function purgeBlob(DriveBlob $driveBlob, bool $isSkippedWhenLocked = false): bool
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        if ($connection->isTransactionActive()) {
            $this->getDriveAfterCommitService()->runAfterCommit($this->purgeBlob(...), $driveBlob, $isSkippedWhenLocked);
            return false;
        }
        return (bool)$this->getDriveTransactionsService()->runInTransaction($this->purgeLockedBlob(...), $driveBlob, $isSkippedWhenLocked);
    }

    /** {@see purgeBlob()} inside its transaction: the row locked and checked again, objects first, the row last */
    protected function purgeLockedBlob(DriveBlob $driveBlob, bool $isSkippedWhenLocked = false): bool
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $row = $connection->fetchAssociative(
            'SELECT "state", "stateReasonCode", "storageKey", "multipartUploadId", "sizeBytes", "driveSpaceId", ("expiresAt" < NOW()) AS "isExpired",
                    ("uploadAttemptsSweepAfter" IS NOT NULL) AS "hasUploadAttempts",
                    (' . $this->buildAbandonedPendingCondition('"blob"') . ') AS "isAbandonedPending"
             FROM "' . DBDriveBlobModel::getTableName() . '" "blob" WHERE "id" = ? FOR UPDATE' . ($isSkippedWhenLocked ? ' SKIP LOCKED' : ''),
            [(int)$driveBlob->id]
        );
        if ($row === false) {
            return false;
        }
        $isSweepable = $row['state'] === DriveBlob::STATE_PURGING
            || (in_array($row['state'], [DriveBlob::STATE_UPLOADING, DriveBlob::STATE_STAGED, DriveBlob::STATE_FAILED], true) && $row['isExpired'])
            || $row['isAbandonedPending'];
        if (!$isSweepable || $this->isBlobReferenced((int)$driveBlob->id)) {
            return false;
        }
        $objectStorage = $this->getObjectStorage();
        if ($row['multipartUploadId'] !== null) {
            $objectStorage->abortMultipartUpload((string)$row['storageKey'], (string)$row['multipartUploadId']);
        }
        $objectStorage->deleteObject((string)$row['storageKey']);
        if ($row['hasUploadAttempts']) {
            // the row goes: attempt objects it never pointed at would stay unseen
            $this->deleteUploadAttemptObjects((int)$row['driveSpaceId'], (int)$driveBlob->id, null);
        }
        $driveBlob->storageKey = (string)$row['storageKey'];
        $this->deleteDerivedObjects($driveBlob);
        if (($row['stateReasonCode'] ?? null) !== self::REASON_UPLOAD_CANCELLED) {
            // a cancelled upload gave its bytes back when it was cancelled
            $this->getDriveSpacesService()->releaseBytes((int)$row['driveSpaceId'], (int)$row['sizeBytes']);
        }
        $connection->executeStatement('DELETE FROM "' . DBDriveBlobModel::getTableName() . '" WHERE "id" = ?', [(int)$driveBlob->id]);
        return true;
    }

    /**
     * The released blob of the space with the same content, reused for `$driveBlob`'s versions (the duplicate is marked
     * for purge). Locked FOR SHARE in a transaction of its own when none is open, so the purge cannot take the released
     * blob between the lookup and the repointing. Null: no such blob, or it is `$driveBlob` itself.
     */
    protected function reuseReleasedBlobFor(DriveBlob $driveBlob, string $sha256): ?DriveBlob
    {
        return $this->getDriveTransactionsService()->runInTransaction($this->reuseLockedReleasedBlobFor(...), $driveBlob, $sha256);
    }

    /** {@see reuseReleasedBlobFor()} inside its transaction */
    protected function reuseLockedReleasedBlobFor(DriveBlob $driveBlob, string $sha256): ?DriveBlob
    {
        $releasedBlob = $this->findReleasedBlobBySha256((int)$driveBlob->driveSpaceId, $sha256);
        if ($releasedBlob === null || $releasedBlob->id === $driveBlob->id) {
            return null;
        }
        $this->pointVersionsAtBlob($driveBlob, $releasedBlob);
        $this->markForPurge($driveBlob);
        return $releasedBlob;
    }

    public function getDriveTransactionsService(): DriveTransactionsService
    {
        /** @var DriveTransactionsService $driveTransactionsService */
        $driveTransactionsService = DDDService::instance()->getService(DriveTransactionsService::class);
        return $driveTransactionsService;
    }

    /**
     * Holds a blob a write is about to use FOR SHARE and answers its state now (null: gone). A blob the purge marked
     * meanwhile answers PURGING: the write refuses it (409 `BLOB_PURGED`).
     */
    public function lockBlobForUse(int $driveBlobId): ?string
    {
        $state = EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "state" FROM "' . DBDriveBlobModel::getTableName() . '" WHERE "id" = ? FOR SHARE', [$driveBlobId]);
        return $state !== false ? (string)$state : null;
    }

    public function getDriveAfterCommitService(): DriveAfterCommitService
    {
        /** @var DriveAfterCommitService $driveAfterCommitService */
        $driveAfterCommitService = DDDService::instance()->getService(DriveAfterCommitService::class);
        return $driveAfterCommitService;
    }

    /**
     * Whether this environment may write objects that are derived from a blob and stored next to it while a file is
     * only read: the sanitised copy of an SVG ({@see DriveContentGrantsService}) and the PDF rendition of an Office
     * file with its markers and its conversion message ({@see DriveOfficeRenditionsService}). Default true. A host
     * overrides it (same-path subclass) where a read must leave the store and the queue untouched, e.g. a workspace
     * that reads another environment's data: there a derived object that exists is served, and one that does not is
     * not made (the file has no preview). Uploads, versions and purges are writes of their own and do not ask here.
     */
    public function isDerivedObjectWriteAllowed(): bool
    {
        // a READ_ONLY credential (a dev workspace on production data) never writes a rendition or a sanitised SVG
        return DriveCallContextService::instance()->isDerivedObjectWriteAllowed();
    }

    /**
     * Deletes what was derived from a blob and stored next to it: the sanitised copy of an SVG, and the PDF rendition
     * of an Office file with its markers ({@see DriveOfficeRenditionsService}). Asked only for the types that can
     * have them, so the purge of any other blob costs no extra request.
     *
     * @throws InternalErrorException
     */
    public function deleteDerivedObjects(DriveBlob $driveBlob): void
    {
        $objectStorage = $this->getObjectStorage();
        if (UntrustedContentHeaders::normalizeContentType($driveBlob->contentType) === DriveContentGrantsService::SVG_CONTENT_TYPE) {
            $objectStorage->deleteObject(static::buildSanitizedSvgStorageKey((string)$driveBlob->storageKey));
        }
        if (DriveOfficeRenditionsService::isRenditionSourceContentType($driveBlob->contentType)) {
            $objectStorage->deleteObjects(DriveOfficeRenditionsService::buildDerivedStorageKeys((string)$driveBlob->storageKey));
        }
        if (DriveBlobDerivativesService::isDerivativeSourceContentType($driveBlob->contentType)) {
            // the previews of a picture or a PDF (objects next to the blob, and their rows)
            /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
            $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
            $driveBlobDerivativesService->deleteDerivativesOfBlob((int)$driveBlob->id, (string)$driveBlob->storageKey);
        }
        // the content index's text and passage vectors (`<key>.index-text.json`, `<key>.index-embeddings-<profile>.json`)
        $indexObjectKeys = $objectStorage->listObjects((string)$driveBlob->storageKey . DriveContentIndexService::INDEX_OBJECT_INFIX)->getKeys();
        if ($indexObjectKeys !== []) {
            $objectStorage->deleteObjects($indexObjectKeys);
        }
    }

    /** The key of a blob's sanitised SVG copy ({@see DriveSvgSanitizer}): next to the blob, deleted with it */
    public static function buildSanitizedSvgStorageKey(string $storageKey): string
    {
        return $storageKey . '.sanitized.svg';
    }

    /** `<space id>/<yyyy>/<blob id>-<random>`: unique per blob, never reused */
    public static function buildStorageKey(int $driveSpaceId, int $driveBlobId): string
    {
        return $driveSpaceId . '/' . gmdate('Y') . '/' . $driveBlobId . '-' . bin2hex(random_bytes(8));
    }

    /** The prefix of a space's single-PUT attempt objects: `<space id>/uploads/` */
    public static function buildUploadAttemptSpacePrefix(int $driveSpaceId): string
    {
        return $driveSpaceId . '/uploads/';
    }

    /** The prefix of one blob's single-PUT attempt objects: `<space id>/uploads/<blob id>-` */
    public static function buildUploadAttemptBlobPrefix(int $driveSpaceId, int $driveBlobId): string
    {
        return static::buildUploadAttemptSpacePrefix($driveSpaceId) . $driveBlobId . '-';
    }

    /**
     * The object of one single-PUT attempt: `<space id>/uploads/<blob id>-<random>`, new for every attempt; the attempt
     * that wins stays the blob's key
     */
    public static function buildUploadAttemptStorageKey(int $driveSpaceId, int $driveBlobId): string
    {
        return static::buildUploadAttemptBlobPrefix($driveSpaceId, $driveBlobId) . bin2hex(random_bytes(8));
    }

    /**
     * The SQL condition (PostgreSQL) of an abandoned PENDING blob over the blob row `$blobAlias`: PENDING and no activity
     * (`created`, `updated`, last ingest sent or handled) for `unfinishedUploadExpiryHours`. A completed upload whose
     * file was never written (F5 or a copy, F7, G6, K15, a space transfer, answered with a conflict) or an EXTERNAL
     * blob whose K11 broke off stays PENDING without a version; the caller adds that no version and no working-copy
     * entry uses it ({@see findAbandonedPendingBlobs()}, and {@see isBlobReferenced()} under the row's lock).
     */
    public function buildAbandonedPendingCondition(string $blobAlias): string
    {
        return $blobAlias . '."state" = \'' . DriveBlob::STATE_PENDING . '\'
            AND GREATEST(' . $blobAlias . '."created", ' . $blobAlias . '."updated", ' . $blobAlias . '."ingestDispatchedAt", ' . $blobAlias . '."ingestHandledAt")
                < NOW() - make_interval(hours => ' . $this->getUnfinishedUploadExpiryHours() . ')';
    }

    /**
     * Abandoned PENDING blobs ({@see buildAbandonedPendingCondition()}) that no version and no working-copy entry (its
     * staged blob, or the blob of its base version) uses, oldest first, at most `$limit`. Blobs have no read rights.
     */
    public function findAbandonedPendingBlobs(int $limit): DriveBlobs
    {
        $versionTableName = DBDriveFileVersionModel::getTableName();
        $entryTableName = DBDriveWorkingCopyEntryModel::getTableName();
        $driveBlobIds = EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn(
            'SELECT "blob"."id" FROM "' . DBDriveBlobModel::getTableName() . '" "blob"
             WHERE ' . $this->buildAbandonedPendingCondition('"blob"') . '
               AND NOT EXISTS (SELECT 1 FROM "' . $versionTableName . '" "version" WHERE "version"."driveBlobId" = "blob"."id")
               AND NOT EXISTS (SELECT 1 FROM "' . $entryTableName . '" "entry" WHERE "entry"."stagedDriveBlobId" = "blob"."id")
               AND NOT EXISTS (SELECT 1 FROM "' . $entryTableName . '" "baseEntry"
                               JOIN "' . $versionTableName . '" "baseVersion" ON "baseVersion"."id" = "baseEntry"."baseVersionId"
                               WHERE "baseVersion"."driveBlobId" = "blob"."id")
             ORDER BY "blob"."id" LIMIT ' . max(1, $limit)
        );
        return $this->findBlobsByIds($driveBlobIds);
    }

    /** Hours an unfinished upload is kept (`unfinishedUploadExpiryHours`, 24); also the age of a sweepable attempt */
    public function getUnfinishedUploadExpiryHours(): int
    {
        return max(1, (int)(DriveServerSettings::get('settings.unfinishedUploadExpiryHours') ?: 24));
    }

    /** The part size: the configured one, raised so that no upload needs more than 10,000 parts */
    public function findPartSizeBytes(int $sizeBytes): int
    {
        $configuredPartBytes = max(self::MIN_PART_BYTES, DriveTransferSettings::fromConfig()->partBytes);
        return max($configuredPartBytes, (int)ceil($sizeBytes / self::MAX_PARTS));
    }

    /** The name of the object store of the file bytes (`CloudDrive.Server.settings.objectStorageName`, default `clouddrive`) */
    public function getObjectStorageName(): string
    {
        return (string)(DriveServerSettings::get('settings.objectStorageName') ?: self::DEFAULT_OBJECT_STORAGE_NAME);
    }

    /**
     * The store of the file bytes. Single-tenant: the named store of `Common.ObjectStorage` (`PLATFORM_STORAGE_<NAME>_*`).
     * Multi-tenant: the active tenant's own bucket, built from its verified secret files (`storage/…`) with the named
     * store's committed options (timeouts, retries, HTTP version), once per tenant generation; no other tenant's
     * store is ever answered (I3).
     *
     * @throws InternalErrorException
     */
    public function getObjectStorage(): ObjectStorage
    {
        /** @var ObjectStorageService $objectStorageService */
        $objectStorageService = DDDService::instance()->getService(ObjectStorageService::class);
        $driveTenantContextService = DriveTenantContextService::instance();
        if ($driveTenantContextService->isMultiTenantMode()) {
            $driveTenant = $driveTenantContextService->requireActiveTenant();
            $tenantStoreKey = $driveTenant->id . '@' . $driveTenant->generation;
            if ($this->tenantObjectStorage === null || $this->tenantObjectStorageKey !== $tenantStoreKey) {
                $this->tenantObjectStorage = null;
                $objectStorage = $objectStorageService->createObjectStorageFromSettings($this->getObjectStorageSettings());
                if (!$objectStorage instanceof ObjectStorage) {
                    throw new InternalErrorException('The store driver of the drive implements only BasicObjectStorage.');
                }
                $this->tenantObjectStorage = $objectStorage;
                $this->tenantObjectStorageKey = $tenantStoreKey;
            }
            return $this->tenantObjectStorage;
        }
        $storeName = $this->getObjectStorageName();
        $objectStorage = $objectStorageService->getObjectStorage($storeName);
        if ($objectStorage === null) {
            throw new InternalErrorException(sprintf('The cloud drive needs the object store "%s" (Common.ObjectStorage, PLATFORM_STORAGE_%s_*).', $storeName, strtoupper($storeName)));
        }
        return $objectStorage;
    }

    /**
     * The settings of the store of the file bytes: single-tenant those of the named store; multi-tenant the active
     * tenant's bucket, keys and key prefix (its secret files, `storage/prefix` optional: every key, listing and sweep
     * stays below it) with the named store's committed options. The named store's own prefix is not applied to a
     * tenant's bucket.
     *
     * @throws InternalErrorException
     */
    public function getObjectStorageSettings(): ObjectStorageSettings
    {
        /** @var ObjectStorageService $objectStorageService */
        $objectStorageService = DDDService::instance()->getService(ObjectStorageService::class);
        $platformSettings = $objectStorageService->getObjectStorageSettings($this->getObjectStorageName());
        $driveTenantContextService = DriveTenantContextService::instance();
        if (!$driveTenantContextService->isMultiTenantMode()) {
            return $platformSettings;
        }
        $driveTenant = $driveTenantContextService->requireActiveTenant();
        $storagePrefix = (string)$driveTenantContextService->findTenantSecretValue(DriveTenantStoragePrefix::SECRET_FILE_NAME);
        $storagePrefixProblem = DriveTenantStoragePrefix::findProblem($storagePrefix);
        if ($storagePrefixProblem !== null) {
            // verified when the entry was loaded; a file changed since then is refused, never guessed
            throw new InternalErrorException('The tenant\'s key prefix is refused: ' . $storagePrefixProblem . '.');
        }
        return new ObjectStorageSettings(
            name: $platformSettings->name . '-' . $driveTenant->id,
            driver: ObjectStorageSettings::DRIVER_S3,
            endpoint: $driveTenantContextService->findTenantSecretValue('storage/url'),
            region: $driveTenantContextService->findTenantSecretValue('storage/region') ?: ObjectStorageSettings::DEFAULT_REGION,
            bucket: $driveTenantContextService->findTenantSecretValue('storage/bucket'),
            accessKey: $driveTenantContextService->findTenantSecretValue('storage/accessKeyId'),
            secretKey: $driveTenantContextService->findTenantSecretValue('storage/secretAccessKey'),
            pathStyle: in_array(strtolower((string)$driveTenantContextService->findTenantSecretValue('storage/pathStyle')), ['1', 'true', 'yes'], true),
            prefix: DriveTenantStoragePrefix::normalize($storagePrefix),
            timeoutSeconds: $platformSettings->timeoutSeconds,
            maxDurationSeconds: $platformSettings->maxDurationSeconds,
            maxRetries: $platformSettings->maxRetries,
            httpVersion: $platformSettings->httpVersion,
            conditionalWrites: $platformSettings->conditionalWrites,
        );
    }

    /** Points every version of the duplicate blob at the released one */
    protected function pointVersionsAtBlob(DriveBlob $duplicateBlob, DriveBlob $releasedBlob): void
    {
        DBDriveBlob::createQueryBuilder()
            ->update(DBDriveFileVersion::BASE_ORM_MODEL, 'version')
            ->set('version.driveBlobId', ':releasedBlobId')
            ->where('version.driveBlobId = :duplicateBlobId')
            ->setParameter('releasedBlobId', (int)$releasedBlob->id)
            ->setParameter('duplicateBlobId', (int)$duplicateBlob->id)
            ->getQuery()->execute();
    }

    protected function getDriveTypePoliciesService(): DriveTypePoliciesService
    {
        /** @var DriveTypePoliciesService $driveTypePoliciesService */
        $driveTypePoliciesService = DDDService::instance()->getService(DriveTypePoliciesService::class);
        return $driveTypePoliciesService;
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }
}
