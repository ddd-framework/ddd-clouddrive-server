<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentDelivery;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveDeliveryToken;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Server\Uploads\DriveTransferSettings;
use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersion;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Exceptions\ForbiddenException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\ObjectStorage\ObjectStorageObject;
use DDD\Infrastructure\ObjectStorage\StreamingObjectStorage;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceForbiddenException;
use DDD\Presentation\Base\Dtos\ObjectStorageStreamResponseDto;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The byte answers of the service (docs/api.md E4, K12, I19): streamed from the store, never buffered, with ranges,
 * validators and 304 ({@see ObjectStorageStreamResponseDto}); `Referrer-Policy: no-referrer` and `Cache-Control:
 * private` on every byte answer.
 *
 * E4 (`GET|HEAD /drive-content/deliveries?token=`, internal, with the host's credential): the delivery token's mac,
 * kind and host; a genuine token whose time is over answers 403 `TOKEN_EXPIRED` (the host asks for a fresh one on every
 * request, so a range request after a minute gets a new token); the rights were checked at issue (E3), the use checks again that the
 * version's blob is RELEASED, the node not trashed for a SHARED reader and the variant rule (inline allow-list, the
 * sanitised SVG, the rendition), then records VIEWED / DOWNLOADED (deduplicated) as the token's principal.
 */
class DriveContentStreamsService extends Service
{
    public const string REFERRER_POLICY = 'no-referrer';

    /**
     * @throws DriveServiceForbiddenException TOKEN_INVALID
     * @throws ForbiddenException
     * @throws NotFoundException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    public function createDeliveryResponse(string $token, Request $request, bool $isPreviewLanePath = false): Response
    {
        $driveDeliveryToken = $this->getDriveContentTokensService()->readDeliveryToken($token);
        if ($driveDeliveryToken === null) {
            throw DriveServiceForbiddenException::withReason(DriveReasonCodes::TOKEN_INVALID, 'The content link is invalid.');
        }
        if ($isPreviewLanePath && !$driveDeliveryToken->isPreviewLane) {
            // the preview lane's slots and budget are for the reads of a folder page only
            throw DriveServiceForbiddenException::withReason(DriveReasonCodes::TOKEN_INVALID, 'This content link is not one of the preview lane; fetch it on the delivery path the issue (E3) answered.');
        }
        if ($driveDeliveryToken->isExpired()) {
            throw DriveServiceForbiddenException::withReason(DriveReasonCodes::TOKEN_EXPIRED, 'The delivery token has expired; ask for a fresh one (E3).');
        }
        $claims = $this->buildClaimsOfToken($driveDeliveryToken);
        /** @var Response $response */
        $response = DriveCallContextService::instance()->runWithClaims($claims, $this->streamDeliveryOfToken(...), $driveDeliveryToken, $request);
        return $response;
    }

    /** E4 under the token's claims */
    protected function streamDeliveryOfToken(DriveDeliveryToken $driveDeliveryToken, Request $request): Response
    {
        if ($driveDeliveryToken->derivativeKind !== null && !$driveDeliveryToken->isOfBlob()) {
            return $this->streamDerivativeOfToken($driveDeliveryToken, $request);
        }
        $driveContentDelivery = $driveDeliveryToken->isOfBlob()
            ? $this->resolveDeliveryOfBlobToken($driveDeliveryToken)
            : $this->resolveDeliveryOfNodeToken($driveDeliveryToken, $request);
        return $this->streamDelivery($driveContentDelivery, $request, max(0, $driveDeliveryToken->expiresAt - time()));
    }

    /**
     * A derivative of a file (the WebP picture of a kind): the checks of a THUMBNAIL read again, a file in the trash or
     * a derivative not READY answers 404; no access record (a list shows pictures, nobody opened the file). The
     * reader's browser may keep it until the token's `cacheUntil` (`private, max-age, immutable`): the host's URL of
     * it stays the same within its window.
     *
     * @throws NotFoundException
     * @throws InternalErrorException
     */
    protected function streamDerivativeOfToken(DriveDeliveryToken $driveDeliveryToken, Request $request): Response
    {
        $driveNode = $this->getDriveNodesService()->find((int)$driveDeliveryToken->driveNodeId, false);
        $driveFileVersion = $this->getDriveVersionsService()->find((int)$driveDeliveryToken->driveFileVersionId, false);
        if (!$driveNode instanceof DriveNode || !$driveFileVersion instanceof DriveFileVersion) {
            throw new NotFoundException('The file of this preview no longer exists.');
        }
        /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
        $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
        $driveContentDelivery = $driveBlobDerivativesService->resolveDerivativeDelivery($driveNode, (string)$driveDeliveryToken->derivativeKind, $driveFileVersion);
        $cacheUntil = $driveBlobDerivativesService->clampCacheUntil($driveDeliveryToken->cacheUntil);
        $response = $this->streamDelivery($driveContentDelivery, $request, $cacheUntil !== null ? $cacheUntil - time() : 0);
        if ($cacheUntil !== null) {
            $response->headers->set('Cache-Control', sprintf('private, max-age=%d, immutable', max(0, $cacheUntil - time())));
        }
        return $response;
    }

    /**
     * K12 / I19: the bytes of a blob, as stored (attachment). K12 serves RELEASED blobs only; I19 the blobs a
     * working-copy token may read (checked by the caller).
     *
     * @throws NotFoundException
     * @throws InternalErrorException
     */
    public function createBlobResponse(DriveBlob $driveBlob, Request $request, ?string $fileName = null): Response
    {
        $driveContentDelivery = new DriveContentDelivery();
        $driveContentDelivery->driveFileVersionId = 0;
        $driveContentDelivery->purpose = DriveContentGrant::PURPOSE_DOWNLOAD;
        $driveContentDelivery->storageKey = (string)$driveBlob->storageKey;
        $driveContentDelivery->fileName = $fileName ?? ('blob-' . (int)$driveBlob->id);
        $driveContentDelivery->sizeBytes = $driveBlob->sizeBytes;
        $driveContentDelivery->contentType = $driveBlob->contentType;
        $driveContentDelivery->sha256 = $driveBlob->sha256;
        return $this->streamDelivery($driveContentDelivery, $request, 0);
    }

    /**
     * The token's principal and audience as the context of the use: the rights were checked at issue, so every right
     * is unrestricted here; the audience rules (SHARED) still apply.
     */
    protected function buildClaimsOfToken(DriveDeliveryToken $driveDeliveryToken): DriveCallClaims
    {
        $callerClaims = DriveCallContextService::instance()->getClaims();
        if ($driveDeliveryToken->isOfBlob()) {
            $claims = DriveCallClaims::forSystem('delivery');
            $claims->hostId = $callerClaims->hostId;
            // the credential of the byte call decides whether the read may write a derived object (READ_ONLY: never)
            $claims->credentialKind = $callerClaims->credentialKind;
            return $claims;
        }
        $claims = new DriveCallClaims();
        $claims->hostId = $callerClaims->hostId;
        $claims->credentialKind = $callerClaims->credentialKind;
        $claims->mode = DriveCallClaims::MODE_USER;
        $claims->principalKey = $driveDeliveryToken->principalKey;
        $claims->onBehalfOfPrincipalKey = $driveDeliveryToken->onBehalfOfPrincipalKey;
        $claims->audience = $driveDeliveryToken->audience !== '' ? $driveDeliveryToken->audience : DriveSpace::AUDIENCE_INTERNAL;
        $claims->unrestrictedRights = DriveCallClaims::RIGHTS_IN_ORDER;
        return $claims;
    }

    /**
     * @throws ForbiddenException
     * @throws NotFoundException
     * @throws BadRequestException
     * @throws InternalErrorException
     */
    protected function resolveDeliveryOfNodeToken(DriveDeliveryToken $driveDeliveryToken, Request $request): DriveContentDelivery
    {
        $driveNode = $this->getDriveNodesService()->find((int)$driveDeliveryToken->driveNodeId, false);
        $driveFileVersion = $this->getDriveVersionsService()->find((int)$driveDeliveryToken->driveFileVersionId, false);
        if (!$driveNode instanceof DriveNode || !$driveFileVersion instanceof DriveFileVersion) {
            throw new NotFoundException('The file of this content link no longer exists.');
        }
        $driveContentDelivery = $this->getDriveContentGrantsService()->resolveContentDelivery($driveNode, $driveDeliveryToken->purpose, $driveFileVersion);
        if (!$request->isMethod('HEAD')) {
            $this->recordAccess($driveNode, $driveContentDelivery, $driveDeliveryToken);
        }
        return $driveContentDelivery;
    }

    /**
     * K13's token: a blob of an EXTERNAL space the host checked at the provider; RELEASED only, the rendition when the
     * token asks for it.
     *
     * @throws ForbiddenException
     * @throws NotFoundException
     * @throws InternalErrorException
     */
    protected function resolveDeliveryOfBlobToken(DriveDeliveryToken $driveDeliveryToken): DriveContentDelivery
    {
        $driveBlob = $this->getDriveBlobsService()->find((int)$driveDeliveryToken->driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob || !$driveBlob->isReadableByPeople()) {
            throw new ForbiddenException('The content of this link is not released.');
        }
        $fileName = $driveDeliveryToken->fileName ?? ('file-' . (int)$driveBlob->id);
        if ($driveDeliveryToken->isOfficeRendition) {
            $renditionDelivery = $this->getDriveOfficeRenditionsService()->findRenditionDeliveryOfBlob($driveBlob, $fileName);
            if ($renditionDelivery === null) {
                throw new NotFoundException('This file has no PDF rendition (yet).');
            }
            return $renditionDelivery;
        }
        $driveContentDelivery = new DriveContentDelivery();
        $driveContentDelivery->purpose = $driveDeliveryToken->purpose;
        $driveContentDelivery->storageKey = (string)$driveBlob->storageKey;
        $driveContentDelivery->fileName = $fileName;
        $driveContentDelivery->sizeBytes = $driveBlob->sizeBytes;
        $driveContentDelivery->contentType = $driveDeliveryToken->contentType ?? $driveBlob->contentType;
        $driveContentDelivery->sha256 = $driveBlob->sha256;
        $driveContentDelivery->inlineContentType = $driveDeliveryToken->purpose === DriveContentGrant::PURPOSE_DOWNLOAD
            ? null : $this->getDriveContentGrantsService()->resolveInlineContentType($driveBlob->contentType);
        return $driveContentDelivery;
    }

    /**
     * @throws NotFoundException
     * @throws InternalErrorException
     */
    protected function streamDelivery(DriveContentDelivery $driveContentDelivery, Request $request, int $cacheMaxAgeSeconds): Response
    {
        $objectStorageObject = null;
        if ($driveContentDelivery->sizeBytes !== null && ($driveContentDelivery->etag !== null || $driveContentDelivery->sha256 !== null)) {
            // a released blob never changes: its size and hash are the store's HEAD without a request
            $objectStorageObject = new ObjectStorageObject();
            $objectStorageObject->key = $driveContentDelivery->storageKey;
            $objectStorageObject->size = $driveContentDelivery->sizeBytes;
            $objectStorageObject->etag = $driveContentDelivery->etag ?? ($driveContentDelivery->sha256 . '-' . strtolower($driveContentDelivery->purpose));
        }
        $response = ObjectStorageStreamResponseDto::fromObjectStorage(
            $this->getStreamingObjectStorage(),
            $driveContentDelivery->storageKey,
            $request,
            $driveContentDelivery->contentType,
            $driveContentDelivery->fileName,
            false,
            $driveContentDelivery->inlineContentType,
            $objectStorageObject,
            $cacheMaxAgeSeconds,
            DriveTransferSettings::fromConfig()->streamChunkBytes
        );
        static::applyByteAnswerHeaders($response);
        return $response;
    }

    /** `private` caching (validators stay), no referrer */
    public static function applyByteAnswerHeaders(Response $response): void
    {
        $response->headers->set('Referrer-Policy', self::REFERRER_POLICY);
        $response->setPrivate();
    }

    /**
     * VIEWED / DOWNLOADED, once per reader, file, version and kind within `accessEventDedupSeconds`. Recorded before a
     * byte is sent: an access that cannot be recorded fails the fetch.
     */
    protected function recordAccess(DriveNode $driveNode, DriveContentDelivery $driveContentDelivery, DriveDeliveryToken $driveDeliveryToken): void
    {
        $driveContentGrant = new DriveContentGrant();
        $driveContentGrant->purpose = $driveContentDelivery->purpose;
        $driveContentGrant->driveNodeId = $driveContentDelivery->driveNodeId;
        $driveContentGrant->driveFileVersionId = $driveContentDelivery->driveFileVersionId;
        $this->getDriveActivityEventsService()->recordContentAccess($driveNode, $driveContentGrant, $this->getDriveSpacesService()->getCurrentAudience(), $driveDeliveryToken->onBehalfOfPrincipalKey);
    }

    /**
     * @throws InternalErrorException
     */
    protected function getStreamingObjectStorage(): StreamingObjectStorage
    {
        return $this->getDriveBlobsService()->getStreamingObjectStorage();
    }

    protected function getDriveContentTokensService(): DriveContentTokensService
    {
        /** @var DriveContentTokensService $service */
        $service = DDDService::instance()->getService(DriveContentTokensService::class);
        return $service;
    }

    protected function getDriveContentGrantsService(): DriveContentGrantsService
    {
        /** @var DriveContentGrantsService $service */
        $service = DDDService::instance()->getService(DriveContentGrantsService::class);
        return $service;
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $service */
        $service = DDDService::instance()->getService(DriveSpacesService::class);
        return $service;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $service */
        $service = DDDService::instance()->getService(DriveNodesService::class);
        return $service;
    }

    protected function getDriveVersionsService(): DriveVersionsService
    {
        /** @var DriveVersionsService $service */
        $service = DDDService::instance()->getService(DriveVersionsService::class);
        return $service;
    }

    protected function getDriveBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $service */
        $service = DDDService::instance()->getService(DriveBlobsService::class);
        return $service;
    }

    protected function getDriveOfficeRenditionsService(): DriveOfficeRenditionsService
    {
        /** @var DriveOfficeRenditionsService $service */
        $service = DDDService::instance()->getService(DriveOfficeRenditionsService::class);
        return $service;
    }

    protected function getDriveActivityEventsService(): DriveActivityEventsService
    {
        /** @var DriveActivityEventsService $service */
        $service = DDDService::instance()->getService(DriveActivityEventsService::class);
        return $service;
    }
}
