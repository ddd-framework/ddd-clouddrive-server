<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\DDDBundle;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentDelivery;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Server\Content\DriveServerFileCard;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivatives;
use DDD\Domain\CloudDrive\Entities\Content\DriveFileCards;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Server\Uploads\DriveTransferSettings;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopy;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Domain\CloudDrive\Entities\Server\Content\DriveRestoreGrant;
use DDD\Domain\CloudDrive\Entities\Server\Content\DriveRestoreGrants;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveDeliveryToken;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveWorkingCopyToken;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\UntrustedContentHeaders;

/**
 * The one gate for file content: a short-lived URL per version and purpose, under the reader's rights. People read
 * only released content: DOWNLOAD as attachment; INLINE for JPEG, PNG, GIF, WebP and PDF in their own type and for
 * plain texts (Markdown, CSV, JSON, …) as `text/plain; charset=utf-8` — the type comes from the bytes at ingest;
 * anything else (HTML, SVG, XML, JavaScript, Office, archives) is an attachment even when INLINE is asked
 * ({@see resolveInlineContentType()}). Every byte is streamed by the backend: the URL is one of the host's content
 * route with a signed token ({@see DriveContentStreamsService}), with `nosniff`, a server-chosen type and the sandbox
 * CSP (not on a PDF). HTML and SVG never run in a browser (an SVG only as its sanitised copy); a host that wants
 * inline PDFs and texts off the application's origin points `transfer.contentUrlPrefix` at another host.
 * A working copy
 * gets its own unreleased content back (WORKSPACE_RESTORE): staged blobs of its entries and pending versions of its
 * space, never downloadable by people. RENDITION is the PDF a worker made of an Office file
 * ({@see DriveOfficeRenditionsService}): inline like a stored PDF, under the same checks as the file itself.
 */
class DriveContentGrantsService extends Service
{
    public const string SVG_CONTENT_TYPE = 'image/svg+xml';

    /** @var string[] Types never served inline (kept for callers; inline is decided by an allow-list now) */
    public const array NEVER_INLINE_CONTENT_TYPES = UntrustedContentHeaders::ACTIVE_CONTENT_TYPES;

    public const string PDF_CONTENT_TYPE = 'application/pdf';

    /** The state of a file card whose newest content the scan or the type rules blocked (no content URLs) */
    public const string CARD_STATE_BLOCKED = 'blocked';

    /** The state of a file card whose content is not released yet: waiting for its scan, or a scan run again (no content URLs) */
    public const string CARD_STATE_PENDING_SCAN = 'pending scan';

    /** The state of a file card of content a third party wrote */
    public const string CARD_STATE_WRITTEN_BY_THIRD_PARTY = 'written by a third party';

    /** The type a text is served inline as: never its own (a `text/markdown` or `text/csv` some browsers would download or render) */
    public const string TEXT_INLINE_CONTENT_TYPE = 'text/plain; charset=utf-8';

    /** @var string[] Plain texts a reader may open inline, served as {@see TEXT_INLINE_CONTENT_TYPE} */
    public const array TEXT_INLINE_SOURCE_CONTENT_TYPES = [
        'text/plain',
        'text/markdown',
        'text/x-markdown',
        'text/csv',
        'text/tab-separated-values',
        'text/x-log',
        'text/yaml',
        'text/x-yaml',
        'application/yaml',
        'application/x-yaml',
        'application/json',
        'application/x-ndjson',
    ];

    /**
     * The content URL of a file's released version (the current one when no version is given): a URL of the backend
     * with a signed token ({@see DriveContentTokensService}), valid for `CloudDrive.Server.settings.transfer.tokenLifetimeSeconds`;
     * the rights and the scan state are checked again on every fetch ({@see DriveContentStreamsService}).
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function createContentGrant(DriveNode $driveNode, string $purpose = DriveContentGrant::PURPOSE_DOWNLOAD, ?DriveFileVersion $driveFileVersion = null): DriveContentGrant
    {
        return $this->createContentGrantOfDelivery($this->resolveContentDelivery($driveNode, $purpose, $driveFileVersion));
    }

    /**
     * The grant of a delivery {@see resolveContentDelivery()} answered just now: the facts, `url` empty (docs/api.md 3.1:
     * the client mints the host's content URL; the bytes are fetched through E3 and E4).
     */
    public function createContentGrantOfDelivery(DriveContentDelivery $driveContentDelivery): DriveContentGrant
    {
        $driveContentGrant = new DriveContentGrant();
        $driveContentGrant->purpose = $driveContentDelivery->purpose;
        $driveContentGrant->url = '';
        $driveContentGrant->expiresAt = DateTime::fromTimestamp(time() + DriveTransferSettings::fromConfig()->tokenLifetimeSeconds);
        $driveContentGrant->fileName = $driveContentDelivery->fileName;
        $driveContentGrant->sizeBytes = $driveContentDelivery->sizeBytes;
        $driveContentGrant->contentType = $driveContentDelivery->contentType;
        $driveContentGrant->sha256 = $driveContentDelivery->sha256;
        $driveContentGrant->isInline = $driveContentDelivery->isInline();
        $driveContentGrant->driveNodeId = $driveContentDelivery->driveNodeId;
        $driveContentGrant->driveFileVersionId = $driveContentDelivery->driveFileVersionId;
        return $driveContentGrant;
    }

    /**
     * E3: the same checks as E1 under the current context, then a delivery token of 60 s bound to the context's
     * principal and audience and to the calling host (only its credential may use it on the internal byte route).
     *
     * The grant carries the facts and in `url` the `/drive-content/deliveries?token=…` path; a THUMBNAIL read or an
     * issue sent as `X-Drive-Call-Class: preview` gets the preview lane's `/drive-content/deliveries/preview?token=…`.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function createDelivery(DriveNode $driveNode, string $purpose, ?DriveFileVersion $driveFileVersion): DriveContentGrant
    {
        $driveContentDelivery = $this->resolveContentDelivery($driveNode, $purpose, $driveFileVersion);
        $driveDeliveryToken = $this->buildDeliveryToken();
        $driveDeliveryToken->driveNodeId = $driveContentDelivery->driveNodeId;
        $driveDeliveryToken->driveFileVersionId = $driveContentDelivery->driveFileVersionId;
        $driveDeliveryToken->purpose = $purpose;
        $driveDeliveryToken->isPreviewLane = $purpose === DriveContentGrant::PURPOSE_THUMBNAIL || $this->isPreviewCallOfCurrentRequest();
        $driveContentGrant = $this->createContentGrantOfDelivery($driveContentDelivery);
        $driveContentGrant->expiresAt = DateTime::fromTimestamp($driveDeliveryToken->expiresAt);
        $driveContentTokensService = $this->getDriveContentTokensService();
        $driveContentGrant->url = $driveContentTokensService->buildDeliveryUrl($driveContentTokensService->createDeliveryToken($driveDeliveryToken), $driveDeliveryToken->isPreviewLane);
        return $driveContentGrant;
    }

    /**
     * Whether the current request is a call of the preview lane: admitted on it (`DRIVE_SLOT_LANE` preview) or sent as
     * `X-Drive-Call-Class: preview` (an E3 issue of a folder page's read). False outside a request.
     */
    public function isPreviewCallOfCurrentRequest(): bool
    {
        try {
            $requestStack = DDDBundle::getContainer()->get('request_stack', ContainerInterface::NULL_ON_INVALID_REFERENCE);
            $request = $requestStack instanceof RequestStack ? $requestStack->getMainRequest() : null;
        } catch (Throwable) {
            return false;
        }
        if ($request === null) {
            return false;
        }
        if ($request->server->get(DriveAdmissionSlotFile::LANE_PARAMETER) === DriveAdmissionSlotFile::LANE_PREVIEW) {
            return true;
        }
        return strtolower(trim((string)$request->headers->get(DriveAdmissionSlotFile::CALL_CLASS_HEADER, ''))) === DriveAdmissionSlotFile::CALL_CLASS_PREVIEW;
    }

    /** A delivery token for the current context, valid for `deliveryTokenLifetimeSeconds` (60) */
    public function buildDeliveryToken(): DriveDeliveryToken
    {
        $driveCallContextService = DriveCallContextService::instance();
        $driveDeliveryToken = new DriveDeliveryToken();
        $driveDeliveryToken->principalKey = $driveCallContextService->getPrincipalKey();
        $driveDeliveryToken->onBehalfOfPrincipalKey = $driveCallContextService->getOnBehalfOfPrincipalKey();
        $driveDeliveryToken->audience = $this->getDriveSpacesService()->getCurrentAudience();
        $lifetimeSeconds = (int)(DriveServerSettings::get('settings.transfer.deliveryTokenLifetimeSeconds') ?? 60);
        $driveDeliveryToken->expiresAt = time() + max(1, $lifetimeSeconds);
        return $driveDeliveryToken;
    }

    /**
     * Checks that the current caller may read a file's released version for `$purpose` and answers what to serve:
     * the read right on the space, the variant rule, a released blob (never one waiting for or refused by its scan),
     * the inline type (raster, PDF, plain text, an SVG only as its sanitised copy; everything else an attachment).
     * RENDITION serves the stored PDF rendition of an Office file ({@see DriveOfficeRenditionsService}) inline and
     * answers not found while there is none: only the rendition endpoint starts a conversion.
     * Called when a grant is made and again on every fetch of its URL.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function resolveContentDelivery(DriveNode $driveNode, string $purpose, ?DriveFileVersion $driveFileVersion = null): DriveContentDelivery
    {
        $driveFileVersion = $this->resolveReadableVersion($driveNode, $purpose, $driveFileVersion);
        $driveBlob = $this->resolveReadableBlobOfVersion($driveNode, $driveFileVersion);
        if ($purpose === DriveContentGrant::PURPOSE_RENDITION) {
            $renditionDelivery = $this->getDriveOfficeRenditionsService()->findRenditionDelivery($driveNode, $driveFileVersion, $driveBlob);
            if ($renditionDelivery === null) {
                throw new NotFoundException('This file has no PDF rendition (yet).');
            }
            return $renditionDelivery;
        }
        $driveContentDelivery = new DriveContentDelivery();
        $driveContentDelivery->driveNodeId = (int)$driveNode->id;
        $driveContentDelivery->driveFileVersionId = (int)$driveFileVersion->id;
        $driveContentDelivery->purpose = $purpose;
        $driveContentDelivery->storageKey = (string)$driveBlob->storageKey;
        $driveContentDelivery->fileName = (string)$driveNode->name;
        $driveContentDelivery->sizeBytes = (int)$driveBlob->sizeBytes;
        $driveContentDelivery->contentType = $driveBlob->contentType;
        $driveContentDelivery->sha256 = $driveBlob->sha256;
        if ($purpose !== DriveContentGrant::PURPOSE_DOWNLOAD && UntrustedContentHeaders::normalizeContentType($driveBlob->contentType) === self::SVG_CONTENT_TYPE) {
            $sanitizedStorageKey = $this->ensureSanitizedSvgCopy($driveBlob);
            if ($sanitizedStorageKey !== null) {
                $driveContentDelivery->storageKey = $sanitizedStorageKey;
                $driveContentDelivery->sizeBytes = null;
                $driveContentDelivery->contentType = self::SVG_CONTENT_TYPE;
                $driveContentDelivery->inlineContentType = self::SVG_CONTENT_TYPE;
                return $driveContentDelivery;
            }
        }
        if ($purpose === DriveContentGrant::PURPOSE_THUMBNAIL && !UntrustedContentHeaders::isInlineContentType($driveBlob->contentType)) {
            throw new BadRequestException('Only a JPEG, PNG, GIF or WebP image has a thumbnail.');
        }
        $driveContentDelivery->inlineContentType = $purpose === DriveContentGrant::PURPOSE_DOWNLOAD ? null : $this->resolveInlineContentType($driveBlob->contentType);
        return $driveContentDelivery;
    }

    /**
     * The first half of the content checks: a people purpose, the read right on the file's space, a file, the variant
     * rule (trash), and the version to read (the given one, else the current one) belonging to the file.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws BadRequestException
     */
    public function resolveReadableVersion(DriveNode $driveNode, string $purpose, ?DriveFileVersion $driveFileVersion = null): DriveFileVersion
    {
        if (!in_array($purpose, DriveContentGrant::PEOPLE_PURPOSES, true)) {
            throw new BadRequestException('Content for people is granted for DOWNLOAD, INLINE, THUMBNAIL or RENDITION.');
        }
        $driveSpacesService = $this->getDriveSpacesService();
        $driveSpacesService->requireSpaceWithRight((int)$driveNode->driveSpaceId, DBDriveSpace::RIGHT_READ);
        if (!$driveNode->isFile()) {
            throw new BadRequestException('Only a file has content.');
        }
        if (!$this->isVariantAllowed($driveNode, $purpose, $driveSpacesService->getCurrentAudience())) {
            throw new ForbiddenException($driveNode->isTrashed()
                ? 'The file is in the trash: only the staff can download it.'
                : sprintf('The %s variant of this file is not available.', strtolower($purpose)));
        }
        if ($driveFileVersion instanceof DriveFileVersion) {
            if ((int)$driveFileVersion->driveNodeId !== (int)$driveNode->id) {
                throw new NotFoundException('The version is no version of this file.');
            }
            return $driveFileVersion;
        }
        $driveFileVersion = $driveNode->currentVersionId !== null ? $this->getDriveVersionsService()->find((int)$driveNode->currentVersionId, false) : null;
        if (!$driveFileVersion instanceof DriveFileVersion || (int)$driveFileVersion->driveNodeId !== (int)$driveNode->id) {
            // never released: the newest version's blob tells why (blocked, refused, scan run again, or waiting)
            throw new NotFoundException(static::buildUnreadableBlobReason($this->findBlobOfNewestVersion($driveNode)));
        }
        return $driveFileVersion;
    }

    /**
     * The blob of a file's newest version (`latestVersionId`): the content a file without a released version is
     * waiting with, or that the scan refused. Null when the file has no newest version or its blob is gone.
     */
    protected function findBlobOfNewestVersion(DriveNode $driveNode): ?DriveBlob
    {
        $newestVersion = $driveNode->latestVersionId !== null ? $this->getDriveVersionsService()->find((int)$driveNode->latestVersionId, false) : null;
        if (!$newestVersion instanceof DriveFileVersion || (int)$newestVersion->driveNodeId !== (int)$driveNode->id) {
            return null;
        }
        $driveBlob = $this->getDriveBlobsService()->find((int)$newestVersion->driveBlobId, false);
        return $driveBlob instanceof DriveBlob ? $driveBlob : null;
    }

    /**
     * Why content of `$driveBlob` is not readable by people, as the 404 message says it (docs/api.md E1 / D4): blocked
     * by the malware scan, refused by the type rules, a scan that could not run and runs again, content not available,
     * or waiting for its scan (also for an unknown blob). The outcome only, never the scanner's words.
     */
    public static function buildUnreadableBlobReason(?DriveBlob $driveBlob): string
    {
        return match ($driveBlob?->state) {
            DriveBlob::STATE_BLOCKED => $driveBlob->findScanStatus() === DriveBlob::SCAN_STATUS_BLOCKED
                ? 'The file was refused by the type rules of this space.'
                : 'The file was blocked by the malware scan.',
            DriveBlob::STATE_SCAN_FAILED => 'The malware scan could not run yet; the file is scanned again shortly.',
            DriveBlob::STATE_FAILED => 'The content of the version is not available.',
            default => 'The version is not released yet (it waits for its scan).',
        };
    }

    /**
     * The file card state of content people cannot read, from its blob's state (never from a message): `blocked` for
     * a blob the malware scan or the type rules blocked, else `pending scan` (waiting, or a scan run again). Both are
     * the client's states without content URLs.
     */
    public static function findFileCardStateOfUnreadableBlob(?DriveBlob $driveBlob): string
    {
        return $driveBlob?->state === DriveBlob::STATE_BLOCKED ? self::CARD_STATE_BLOCKED : self::CARD_STATE_PENDING_SCAN;
    }

    /**
     * The second half of the content checks: the version's blob, released for people (never one waiting for or
     * refused by its scan). A blob stored without a telling type gets it from its bytes here, once.
     *
     * @throws NotFoundException
     * @throws InternalErrorException
     */
    public function resolveReadableBlobOfVersion(DriveNode $driveNode, DriveFileVersion $driveFileVersion): DriveBlob
    {
        $driveBlob = $this->getDriveBlobsService()->find((int)$driveFileVersion->driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob || !$driveBlob->isReadableByPeople()) {
            // docs/api.md E1 / D4: content that is not released answers 404 (the reason stays in the message)
            throw new NotFoundException(static::buildUnreadableBlobReason($driveBlob instanceof DriveBlob ? $driveBlob : null));
        }
        // a blob stored without a telling type (older writes kept only the writer's claim) gets it from its bytes once
        // and keeps it: a PDF an agent wrote opens inline like an uploaded one
        if (DriveBlobsService::isContentTypeUnknown($driveBlob->contentType)) {
            $driveBlob = $this->getDriveBlobsService()->detectAndStoreContentTypeOfStoredBlob($driveBlob, (string)$driveNode->name);
        }
        return $driveBlob;
    }

    /**
     * The type a released blob of `$contentType` is served inline as, or null when it is only ever an attachment:
     * JPEG, PNG, GIF, WebP and PDF in their own type, the plain texts of {@see TEXT_INLINE_SOURCE_CONTENT_TYPES} as
     * `text/plain; charset=utf-8`. HTML, SVG (only through its sanitised copy), XML, JavaScript and every other type:
     * null. Override in the application (same-path subclass) to narrow the list; widening it to a type a browser runs
     * defeats the untrusted-content rule.
     */
    public function resolveInlineContentType(?string $contentType): ?string
    {
        $normalizedContentType = UntrustedContentHeaders::normalizeContentType($contentType);
        if (UntrustedContentHeaders::isInlineContentType($normalizedContentType)) {
            return $normalizedContentType;
        }
        if ($normalizedContentType === self::PDF_CONTENT_TYPE) {
            return self::PDF_CONTENT_TYPE;
        }
        if (in_array($normalizedContentType, self::TEXT_INLINE_SOURCE_CONTENT_TYPES, true)) {
            return self::TEXT_INLINE_CONTENT_TYPE;
        }
        return null;
    }

    /**
     * Whether `$audience` may read the `$variant` (DOWNLOAD, INLINE, THUMBNAIL, RENDITION) of a file. Default: every variant of a
     * live file; of a trashed file only the staff's download. Override in the application (same-path subclass) for
     * other rules (e.g. originals of a kind only for the staff).
     */
    public function isVariantAllowed(DriveNode $driveNode, string $variant, string $audience): bool
    {
        if ($driveNode->isTrashed()) {
            return $audience === DriveSpace::AUDIENCE_INTERNAL && $variant === DriveContentGrant::PURPOSE_DOWNLOAD;
        }
        return true;
    }

    /**
     * Whether the server offers a file as a picture from its sanitised copy (what `hasSanitizedImage` of a list item
     * and a file card says): an SVG within {@see DriveSvgSanitizerService::MAX_SVG_BYTES} on a host with a sanitiser
     * ({@see DriveSvgSanitizer}). Whether the copy can be made is known only when it is asked for: the INLINE grant
     * of an SVG the sanitiser refuses is an attachment (`isInline` false).
     */
    public function isSanitizedImageOffered(?string $contentType, ?int $sizeBytes): bool
    {
        return UntrustedContentHeaders::normalizeContentType($contentType) === self::SVG_CONTENT_TYPE
            && $sizeBytes !== null && $sizeBytes <= DriveSvgSanitizerService::MAX_SVG_BYTES
            && $this->getDriveSvgSanitizerService()->hasSvgSanitizer();
    }

    /**
     * The key of an SVG's sanitised copy ({@see DriveSvgSanitizer}), made once per blob and kept next to it; null
     * without a sanitiser or when the SVG cannot be made safe (it stays an attachment). Where derived objects may
     * not be written ({@see DriveBlobsService::isDerivedObjectWriteAllowed()}) only a copy that exists is answered.
     */
    protected function ensureSanitizedSvgCopy(DriveBlob $driveBlob): ?string
    {
        $driveSvgSanitizerService = $this->getDriveSvgSanitizerService();
        if (!$driveSvgSanitizerService->hasSvgSanitizer() || (int)$driveBlob->sizeBytes > DriveSvgSanitizerService::MAX_SVG_BYTES) {
            return null;
        }
        $driveBlobsService = $this->getDriveBlobsService();
        $objectStorage = $driveBlobsService->getObjectStorage();
        $sanitizedStorageKey = DriveBlobsService::buildSanitizedSvgStorageKey((string)$driveBlob->storageKey);
        if (!$objectStorage->objectExists($sanitizedStorageKey)) {
            if (!$driveBlobsService->isDerivedObjectWriteAllowed()) {
                return null;
            }
            $svgBytes = $objectStorage->getObjectContent((string)$driveBlob->storageKey);
            $sanitizedSvg = $svgBytes !== null ? $driveSvgSanitizerService->sanitizeSvg($svgBytes) : null;
            if ($sanitizedSvg === null) {
                return null;
            }
            $objectStorage->putObjectIfAbsent($sanitizedStorageKey, $sanitizedSvg, self::SVG_CONTENT_TYPE);
        }
        return $sanitizedStorageKey;
    }

    /**
     * I14: the restore read of an unreleased blob for the working copy that holds it: a staged blob of one of its
     * entries, or the blob of a version in its space. Needs the write right on the space. A blob the scan found malware
     * in (BLOCKED) is never restored; one whose scan could not run (SCAN_FAILED) is, into the sandbox only. The answer
     * carries the I19 path and a working-copy token (READ_RESTORE) for `X-Drive-Token`.
     *
     * @throws NotFoundException
     * @throws ForbiddenException
     * @throws InternalErrorException
     */
    public function createWorkspaceRestoreGrant(DriveWorkingCopy $driveWorkingCopy, int $driveBlobId, string $fileName): DriveRestoreGrant
    {
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveWorkingCopy->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $driveBlob = $this->getDriveBlobsService()->find($driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob || !$this->isBlobOfRestorableState($driveWorkingCopy, $driveBlob)) {
            throw new NotFoundException(sprintf('Blob %d is not restorable into this working copy.', $driveBlobId));
        }
        if (!$this->getDriveWorkingCopiesService()->isBlobRestorableIntoWorkingCopy((int)$driveWorkingCopy->id, (int)$driveWorkingCopy->driveSpaceId, $driveBlobId)) {
            throw new NotFoundException(sprintf('Blob %d is neither staged in this working copy nor the blob of a version.', $driveBlobId));
        }
        return $this->buildWorkspaceRestoreGrant($driveWorkingCopy, $driveBlob, $fileName);
    }

    /**
     * I14B: the restore reads of several blobs in one call, by the rules of {@see createWorkspaceRestoreGrant()}: the
     * right is checked once and the blobs are read in one query, so a sandbox claim of a drive with many files costs one
     * call instead of two per file. A blob that is not restorable gets no grant (the caller lists it as refused); the
     * file name of a grant is empty (the runner names the file by its path).
     *
     * @param int[] $driveBlobIds
     * @throws ForbiddenException
     * @throws InternalErrorException
     */
    public function createWorkspaceRestoreGrants(DriveWorkingCopy $driveWorkingCopy, array $driveBlobIds): DriveRestoreGrants
    {
        $this->getDriveSpacesService()->requireSpaceWithRight((int)$driveWorkingCopy->driveSpaceId, DBDriveSpace::RIGHT_WRITE);
        $driveRestoreGrants = new DriveRestoreGrants();
        $driveWorkingCopiesService = $this->getDriveWorkingCopiesService();
        foreach ($this->getDriveBlobsService()->findBlobsByIds($driveBlobIds)->getElements() as $driveBlob) {
            if (!$this->isBlobOfRestorableState($driveWorkingCopy, $driveBlob)
                || !$driveWorkingCopiesService->isBlobRestorableIntoWorkingCopy((int)$driveWorkingCopy->id, (int)$driveWorkingCopy->driveSpaceId, (int)$driveBlob->id)
            ) {
                continue;
            }
            $driveRestoreGrant = $this->buildWorkspaceRestoreGrant($driveWorkingCopy, $driveBlob, '');
            $driveRestoreGrants->add($driveRestoreGrant);
        }
        return $driveRestoreGrants;
    }

    /** Whether a blob of the working copy's space is in a state a restore read may serve (never BLOCKED, FAILED …) */
    protected function isBlobOfRestorableState(DriveWorkingCopy $driveWorkingCopy, DriveBlob $driveBlob): bool
    {
        return $driveBlob->driveSpaceId === $driveWorkingCopy->driveSpaceId
            && !in_array($driveBlob->state, [DriveBlob::STATE_UPLOADING, DriveBlob::STATE_PURGING, DriveBlob::STATE_FAILED, DriveBlob::STATE_BLOCKED], true);
    }

    /** The grant of a checked blob: the I19 path and a working-copy token (READ_RESTORE) bound to the blob */
    protected function buildWorkspaceRestoreGrant(DriveWorkingCopy $driveWorkingCopy, DriveBlob $driveBlob, string $fileName): DriveRestoreGrant
    {
        $driveWorkingCopyToken = new DriveWorkingCopyToken();
        $driveWorkingCopyToken->driveWorkingCopyId = (int)$driveWorkingCopy->id;
        $driveWorkingCopyToken->driveSpaceId = (int)$driveWorkingCopy->driveSpaceId;
        $driveWorkingCopyToken->driveBlobId = (int)$driveBlob->id;
        $driveWorkingCopyToken->principalKey = DriveCallContextService::instance()->getPrincipalKey();
        $driveWorkingCopyToken->operations = [DriveWorkingCopyToken::OPERATION_READ_RESTORE];
        $driveWorkingCopyToken->expiresAt = time() + DriveTransferSettings::fromConfig()->tokenLifetimeSeconds;
        $driveContentTokensService = $this->getDriveContentTokensService();
        $driveRestoreGrant = new DriveRestoreGrant();
        $driveRestoreGrant->driveBlobId = (int)$driveBlob->id;
        $driveRestoreGrant->fileName = $fileName;
        $driveRestoreGrant->sizeBytes = $driveBlob->sizeBytes;
        $driveRestoreGrant->contentType = $driveBlob->contentType;
        $driveRestoreGrant->sha256 = $driveBlob->sha256;
        $driveRestoreGrant->url = $driveContentTokensService->getContentPathPrefix() . '/workingCopies/blobs/' . (int)$driveBlob->id;
        $driveRestoreGrant->workingCopyToken = $driveContentTokensService->createWorkingCopyToken($driveWorkingCopyToken);
        $driveRestoreGrant->expiresAt = DateTime::fromTimestamp($driveWorkingCopyToken->expiresAt);
        return $driveRestoreGrant;
    }

    protected function getDriveWorkingCopiesService(): DriveWorkingCopiesService
    {
        /** @var DriveWorkingCopiesService $driveWorkingCopiesService */
        $driveWorkingCopiesService = DDDService::instance()->getService(DriveWorkingCopiesService::class);
        return $driveWorkingCopiesService;
    }

    /**
     * File cards for references (`drive/<id>`): facts and short-lived content URLs under the viewer's rights; a
     * reference the viewer may not read is left out.
     *
     * @param string[] $references
     */
    public function findFileCards(array $references): DriveFileCards
    {
        $driveFileCards = new DriveFileCards();
        // method-local: the readable picture cards and the current version their previews belong to
        $pictureCards = [];
        $pictureVersions = [];
        foreach (array_slice(array_values(array_unique($references)), 0, 100) as $reference) {
            if (preg_match('#^drive/(\d+)$#', (string)$reference, $referenceMatches) !== 1) {
                continue;
            }
            $driveNode = $this->getDriveNodesService()->find((int)$referenceMatches[1], false);
            if (!$driveNode instanceof DriveNode || $driveNode->isTrashed()) {
                continue;
            }
            $driveFileCard = new DriveServerFileCard();
            $driveFileCard->reference = $driveNode->buildReference();
            $driveFileCard->driveSpaceId = (int)$driveNode->driveSpaceId;
            $driveFileCard->name = (string)$driveNode->name;
            $driveFileCard->path = $this->getDriveNodesService()->buildPath($driveNode);
            $driveFileCard->isFolder = $driveNode->isFolder();
            $driveFileCard->parentNodeId = $driveNode->parentNodeId !== null ? (int)$driveNode->parentNodeId : null;
            $driveFileCard->aiImageKind = $driveNode->aiImageKind;
            $driveFileCard->sizeBytes = $driveNode->isFile() ? $driveNode->sizeBytes : null;
            $driveFileCard->contentType = $driveNode->contentType;
            $driveFileCard->modifiedAt = $driveNode->getLastEditTime();
            $driveFileCard->versionNumber = $driveNode->versionNumber;
            $driveFileCard->childCount = $driveNode->isFolder() ? (int)$driveNode->childCount : null;
            $driveFileCard->state = $driveNode->isContentUntrusted ? self::CARD_STATE_WRITTEN_BY_THIRD_PARTY : null;
            if ($driveNode->isFile()) {
                try {
                    // the checks of a grant without its URLs: the client mints the host URLs (docs/api.md C16)
                    $downloadGrant = $this->createContentGrant($driveNode, DriveContentGrant::PURPOSE_DOWNLOAD);
                    $inlineGrant = $this->createContentGrant($driveNode, DriveContentGrant::PURPOSE_INLINE);
                    if (DriveBlobsService::isContentTypeUnknown($driveFileCard->contentType) && !DriveBlobsService::isContentTypeUnknown($downloadGrant->contentType)) {
                        // the type the grant just read from the bytes (stored on the file for the next read)
                        $driveFileCard->contentType = $downloadGrant->contentType;
                    }
                    $driveFileCard->hasPdfRendition = $this->getDriveOfficeRenditionsService()->isRenditionOffered($driveNode, $downloadGrant->sizeBytes, $driveFileCard->contentType);
                    // the inline grant of an SVG is its sanitised copy, or an attachment when none could be made
                    $driveFileCard->hasSanitizedImage = $inlineGrant->isInline
                        && UntrustedContentHeaders::normalizeContentType($inlineGrant->contentType) === self::SVG_CONTENT_TYPE;
                    $pictureVersion = $this->findReleasedPreviewSourceVersionOfFile($driveFileCard, $driveNode);
                    if ($pictureVersion !== null) {
                        $pictureCards[] = $driveFileCard;
                        $pictureVersions[] = $pictureVersion;
                    }
                } catch (ForbiddenException|NotFoundException) {
                    // the state comes from the blob a reader would get (the current version's, else the newest one's)
                    $driveFileCard->state = static::findFileCardStateOfUnreadableBlob($this->findBlobOfReadOrNewestVersion($driveNode));
                }
            }
            $driveFileCards->add($driveFileCard);
        }
        if ($pictureCards !== []) {
            /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
            $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
            // the previews of the cards' pictures: one query (nothing without the derivatives table)
            $driveBlobDerivatives = $driveBlobDerivativesService->findDerivativesOfBlobIds(array_map(static fn(DriveFileVersion $driveFileVersion): int => (int)$driveFileVersion->driveBlobId, $pictureVersions));
            if ($driveBlobDerivativesService->isAvailable()) {
                foreach ($pictureCards as $pictureIndex => $pictureCard) {
                    static::applyPreviewToFileCard($pictureCard, $driveBlobDerivatives, (int)$pictureVersions[$pictureIndex]->driveBlobId, (int)$pictureVersions[$pictureIndex]->id);
                }
            }
        }
        return $driveFileCards;
    }

    /** The current version of a readable picture card whose blob is released (its previews belong to it); null otherwise */
    protected function findReleasedPictureVersionOfFile(DriveServerFileCard $driveServerFileCard, DriveNode $driveNode): ?DriveFileVersion
    {
        if ($driveNode->currentVersionId === null || !DriveBlobDerivativesService::isPictureSourceContentType($driveServerFileCard->contentType)) {
            return null;
        }
        $currentVersion = $this->getDriveVersionsService()->find((int)$driveNode->currentVersionId, false);
        if (!$currentVersion instanceof DriveFileVersion) {
            return null;
        }
        $driveBlob = $this->getDriveBlobsService()->find((int)$currentVersion->driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob || $driveBlob->state !== DriveBlob::STATE_RELEASED || !DriveBlobDerivativesService::isPictureSourceContentType($driveBlob->contentType)) {
            return null;
        }
        return $currentVersion;
    }

    /**
     * The current version of a readable card whose blob is released and gets previews (a picture, or a PDF within
     * `derivatives.maxPdfSourceBytes`: {@see DriveBlobDerivativesService::isDerivativeSourceBlob()}); null otherwise
     */
    protected function findReleasedPreviewSourceVersionOfFile(DriveServerFileCard $driveServerFileCard, DriveNode $driveNode): ?DriveFileVersion
    {
        if ($driveNode->currentVersionId === null || !DriveBlobDerivativesService::isDerivativeSourceContentType($driveServerFileCard->contentType)) {
            return null;
        }
        $currentVersion = $this->getDriveVersionsService()->find((int)$driveNode->currentVersionId, false);
        if (!$currentVersion instanceof DriveFileVersion) {
            return null;
        }
        $driveBlob = $this->getDriveBlobsService()->find((int)$currentVersion->driveBlobId, false);
        /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
        $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
        if (!$driveBlob instanceof DriveBlob || $driveBlob->state !== DriveBlob::STATE_RELEASED || !$driveBlobDerivativesService->isDerivativeSourceBlob($driveBlob)) {
            return null;
        }
        return $currentVersion;
    }

    /** The preview facts of a card's picture, as {@see DriveNodesService::applyPreviewToListItem()} gives a list item */
    public static function applyPreviewToFileCard(DriveServerFileCard $driveServerFileCard, DriveBlobDerivatives $driveBlobDerivatives, int $driveBlobId, int $driveFileVersionId): void
    {
        $excerptDerivative = $driveBlobDerivatives->findByBlobIdAndKind($driveBlobId, DriveBlobDerivative::KIND_EXCERPT);
        if ($excerptDerivative !== null) {
            $driveServerFileCard->previewState = $excerptDerivative->state;
            $driveServerFileCard->previewVersionId = $driveFileVersionId;
            $driveServerFileCard->previewExcerpt = $excerptDerivative->isExcerptReady() ? $excerptDerivative->placeholder : null;
            $driveServerFileCard->previewKinds = [];
            return;
        }
        $thumbnailDerivative = $driveBlobDerivatives->findByBlobIdAndKind($driveBlobId, DriveBlobDerivative::KIND_THUMBNAIL);
        $driveServerFileCard->previewState = $thumbnailDerivative?->state ?? DriveBlobDerivative::STATE_PENDING;
        $driveServerFileCard->previewVersionId = $driveFileVersionId;
        $driveServerFileCard->previewPlaceholder = $thumbnailDerivative?->placeholder;
        $previewKinds = [];
        foreach (DriveBlobDerivative::PICTURE_KINDS as $kind) {
            $driveBlobDerivative = $driveBlobDerivatives->findByBlobIdAndKind($driveBlobId, $kind);
            if ($driveBlobDerivative === null || !$driveBlobDerivative->isReady()) {
                continue;
            }
            $previewKinds[] = $kind;
            $driveServerFileCard->previewWidth = $driveBlobDerivative->width;
            $driveServerFileCard->previewHeight = $driveBlobDerivative->height;
        }
        $driveServerFileCard->previewKinds = $previewKinds;
    }

    /** The blob of the file's current version, else of its newest version (a file never released); null when none */
    protected function findBlobOfReadOrNewestVersion(DriveNode $driveNode): ?DriveBlob
    {
        if ($driveNode->currentVersionId === null) {
            return $this->findBlobOfNewestVersion($driveNode);
        }
        $currentVersion = $this->getDriveVersionsService()->find((int)$driveNode->currentVersionId, false);
        $driveBlob = $currentVersion instanceof DriveFileVersion ? $this->getDriveBlobsService()->find((int)$currentVersion->driveBlobId, false) : null;
        return $driveBlob instanceof DriveBlob ? $driveBlob : null;
    }

    /** The account an agent acts for (recorded with the access) */
    protected function findOnBehalfOfPrincipalKey(): ?string
    {
        /** @var DriveChangesService $driveChangesService */
        $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
        $onBehalfOfPrincipalKey = $driveChangesService->findOnBehalfOfPrincipalKeyOfCurrentCaller();
        return $onBehalfOfPrincipalKey !== null ? (string)$onBehalfOfPrincipalKey : null;
    }

    protected function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        return $driveContentTokensService;
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }

    protected function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $driveVersionsService */
        $driveVersionsService = DDDService::instance()->getService(DriveVersionsService::class);
        return $driveVersionsService;
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }

    protected function getDriveSvgSanitizerService(): DriveSvgSanitizerService
    {
        /** @var DriveSvgSanitizerService $driveSvgSanitizerService */
        $driveSvgSanitizerService = DDDService::instance()->getService(DriveSvgSanitizerService::class);
        return $driveSvgSanitizerService;
    }

    protected function getDriveOfficeRenditionsService(): DriveOfficeRenditionsService
    {
        /** @var DriveOfficeRenditionsService $driveOfficeRenditionsService */
        $driveOfficeRenditionsService = DDDService::instance()->getService(DriveOfficeRenditionsService::class);
        return $driveOfficeRenditionsService;
    }
}
