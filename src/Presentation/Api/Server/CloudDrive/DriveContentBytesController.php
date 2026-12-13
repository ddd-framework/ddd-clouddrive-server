<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Presentation\Api\Server\CloudDrive\Security\DriveByteRoute;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveUploadToken;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveWorkingCopyToken;
use DDD\Domain\CloudDrive\Services\Server\DriveArchivesService;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentStreamsService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentTokensService;
use DDD\Domain\CloudDrive\Services\Server\DriveWorkingCopiesService;
use DDD\Infrastructure\ObjectStorage\ObjectStorageUploadedPart;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceBadRequestException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceForbiddenException;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveUploadBytesResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveStagedBlobBytesRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveStagedBlobRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveStagedBlobResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveUploadPartBytesRequestDto;
use DDD\Presentation\Base\Controller\HttpController;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Get;
use DDD\Presentation\Base\Router\Routes\Post;
use DDD\Presentation\Base\Router\Routes\Put;
use DDD\Presentation\Base\Router\Routes\Route;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The byte routes below `/drive-content` (docs/api.md 1.5, E4, F3, F4, I16–I19). Internal only (bytes
 * always pass the host's backend, no public link of the service): every call carries the host's service credential
 * ({@see DriveByteRoute}, 401 without it) and the token of its purpose, which names the node or blob and must have been
 * issued to the same host. Callers: the host's PHP (stream mode, uploads), the host's nginx (`X-Accel-Redirect`, it
 * adds the credential) and the sandbox runner's transfer proxy (it adds the credential). A delivery token comes as
 * `?token=`; upload and working-copy tokens only in `X-Drive-Token`. The work runs under SYSTEM claims named after
 * the token's principal.
 */
#[Route('/drive-content')]
class DriveContentBytesController extends HttpController
{
    public const string HEADER_TOKEN = 'X-Drive-Token';

    /** I19 reads these (as I14 grants them): never BLOCKED, FAILED, UPLOADING or PURGING */
    public const array RESTORABLE_STATES = [DriveBlob::STATE_PENDING, DriveBlob::STATE_STAGED, DriveBlob::STATE_RELEASED, DriveBlob::STATE_SCAN_FAILED];

    /** E4: the bytes of a delivery (206 / 304 / 416 as the stream answers; 403 `TOKEN_EXPIRED` after 60 s) */
    #[Get('/deliveries')]
    #[DriveByteRoute]
    #[Summary('DriveContent Stream')]
    public function streamDriveDelivery(Request $request, DriveContentStreamsService $driveContentStreamsService): Response
    {
        return $driveContentStreamsService->createDeliveryResponse((string)$request->query->get('token', ''), $request);
    }

    /**
     * E4 on the preview lane's path (docs/api.md 1.7): nginx admits it on the preview lane from the path alone; served
     * only for a token issued for that lane (a derivative, a THUMBNAIL read, an issue sent as preview), else 403
     * `TOKEN_INVALID`
     */
    #[Get('/deliveries/preview')]
    #[DriveByteRoute]
    #[Summary('DriveContent Stream Preview')]
    public function streamDriveDeliveryOfPreviewLane(Request $request, DriveContentStreamsService $driveContentStreamsService): Response
    {
        return $driveContentStreamsService->createDeliveryResponse((string)$request->query->get('token', ''), $request, true);
    }

    /** E7: the ZIP of a prepared archive, streamed from the store (403 `TOKEN_EXPIRED` after 60 s; no ranges) */
    #[Get('/archives')]
    #[DriveByteRoute]
    #[Summary('DriveArchive Stream')]
    public function streamDriveArchive(Request $request, DriveArchivesService $driveArchivesService): Response
    {
        return $driveArchivesService->createArchiveResponse((string)$request->query->get('token', ''), $request);
    }

    /** F3: the whole content of a single-part upload, streamed into the store; a second PUT replaces the first */
    #[Put('/uploads/content')]
    #[DriveByteRoute(mutating: true)]
    #[Summary('DriveUpload Content')]
    public function putDriveUploadContent(Request $request, DriveContentTokensService $driveContentTokensService, DriveBlobsService $driveBlobsService): DriveUploadBytesResponseDto
    {
        $driveUploadToken = static::requireUploadToken($request, $driveContentTokensService);
        $contentLength = static::requireContentLength($request);
        return static::runAsTokenHolder($driveUploadToken->principalKey, static::writeUploadContentOfToken(...), $driveUploadToken, $driveBlobsService, $request, $contentLength);
    }

    /** F3 as the token's holder */
    protected static function writeUploadContentOfToken(DriveUploadToken $driveUploadToken, DriveBlobsService $driveBlobsService, Request $request, int $contentLength): DriveUploadBytesResponseDto
    {
        $driveBlob = static::requireUploadingBlobOfToken($driveUploadToken, $driveBlobsService);
        $driveBlobsService->writeUploadContent($driveBlob, $request->getContent(true), $contentLength);
        return static::buildContentResponse($driveBlob, $contentLength);
    }

    /** F4: one part of a multipart upload, streamed into the store's part; answers the part's `etag` */
    #[Put('/uploads/parts/{partNumber}', requirements: ['partNumber' => '\d+'])]
    #[DriveByteRoute(mutating: true)]
    #[Summary('DriveUpload Part')]
    public function putDriveUploadPart(DriveUploadPartBytesRequestDto $requestDto, Request $request, DriveContentTokensService $driveContentTokensService, DriveBlobsService $driveBlobsService): DriveUploadBytesResponseDto
    {
        $driveUploadToken = static::requireUploadToken($request, $driveContentTokensService);
        $contentLength = static::requireContentLength($request);
        return static::runAsTokenHolder($driveUploadToken->principalKey, static::writeUploadPartOfToken(...), $driveUploadToken, $driveBlobsService, $request, $contentLength, (int)$requestDto->partNumber);
    }

    /** F4 as the token's holder */
    protected static function writeUploadPartOfToken(DriveUploadToken $driveUploadToken, DriveBlobsService $driveBlobsService, Request $request, int $contentLength, int $partNumber): DriveUploadBytesResponseDto
    {
        $driveBlob = static::requireUploadingBlobOfToken($driveUploadToken, $driveBlobsService);
        $uploadedPart = $driveBlobsService->writeUploadPart($driveBlob, $partNumber, $request->getContent(true), $contentLength, $request->headers->get('Content-MD5'));
        return static::buildPartResponse($driveBlob, $uploadedPart, $contentLength);
    }

    /** I16: the whole content of a staged blob (a blob reserved for parts: its multipart upload is aborted first) */
    #[Put('/workingCopies/blobs/{driveBlobId}/content')]
    #[DriveByteRoute(mutating: true)]
    #[Summary('DriveStagedBlob Content')]
    public function putDriveStagedBlobContent(DriveStagedBlobBytesRequestDto $requestDto, Request $request, DriveContentTokensService $driveContentTokensService, DriveBlobsService $driveBlobsService): DriveUploadBytesResponseDto
    {
        $driveWorkingCopyToken = static::requireWorkingCopyToken($request, DriveWorkingCopyToken::OPERATION_PUT_STAGED, $driveContentTokensService);
        $contentLength = static::requireContentLength($request);
        return static::runAsTokenHolder($driveWorkingCopyToken->principalKey, static::writeStagedBlobContentOfToken(...), $driveWorkingCopyToken, $driveBlobsService, $request, $contentLength, (int)$requestDto->driveBlobId);
    }

    /** I16 as the token's holder */
    protected static function writeStagedBlobContentOfToken(DriveWorkingCopyToken $driveWorkingCopyToken, DriveBlobsService $driveBlobsService, Request $request, int $contentLength, int $driveBlobId): DriveUploadBytesResponseDto
    {
        $driveBlob = static::requireBlobOfWorkingCopyToken($driveBlobId, $driveWorkingCopyToken, [DriveBlob::STATE_UPLOADING], $driveBlobsService);
        $driveBlobsService->writeUploadContent($driveBlob, $request->getContent(true), $contentLength);
        return static::buildContentResponse($driveBlob, $contentLength);
    }

    /** I17: one part of a staged blob; answers the part's `etag` */
    #[Put('/workingCopies/blobs/{driveBlobId}/parts/{partNumber}', requirements: ['partNumber' => '\d+'])]
    #[DriveByteRoute(mutating: true)]
    #[Summary('DriveStagedBlob Part')]
    public function putDriveStagedBlobPart(DriveStagedBlobBytesRequestDto $requestDto, Request $request, DriveContentTokensService $driveContentTokensService, DriveBlobsService $driveBlobsService): DriveUploadBytesResponseDto
    {
        $driveWorkingCopyToken = static::requireWorkingCopyToken($request, DriveWorkingCopyToken::OPERATION_PUT_STAGED, $driveContentTokensService);
        $contentLength = static::requireContentLength($request);
        return static::runAsTokenHolder($driveWorkingCopyToken->principalKey, static::writeStagedBlobPartOfToken(...), $driveWorkingCopyToken, $driveBlobsService, $request, $contentLength, (int)$requestDto->driveBlobId, (int)$requestDto->partNumber);
    }

    /** I17 as the token's holder */
    protected static function writeStagedBlobPartOfToken(DriveWorkingCopyToken $driveWorkingCopyToken, DriveBlobsService $driveBlobsService, Request $request, int $contentLength, int $driveBlobId, int $partNumber): DriveUploadBytesResponseDto
    {
        $driveBlob = static::requireBlobOfWorkingCopyToken($driveBlobId, $driveWorkingCopyToken, [DriveBlob::STATE_UPLOADING], $driveBlobsService);
        $uploadedPart = $driveBlobsService->writeUploadPart($driveBlob, $partNumber, $request->getContent(true), $contentLength, $request->headers->get('Content-MD5'));
        return static::buildPartResponse($driveBlob, $uploadedPart, $contentLength);
    }

    /** I18: completes a staged blob (STAGED); repeatable: a STAGED blob answers its state. The parts are listed. */
    #[Post('/workingCopies/blobs/{driveBlobId}/complete')]
    #[DriveByteRoute(mutating: true)]
    #[Summary('DriveStagedBlob Completion')]
    public function completeDriveStagedBlob(DriveStagedBlobRequestDto $requestDto, Request $request, DriveContentTokensService $driveContentTokensService, DriveBlobsService $driveBlobsService): DriveStagedBlobResponseDto
    {
        $driveWorkingCopyToken = static::requireWorkingCopyToken($request, DriveWorkingCopyToken::OPERATION_PUT_STAGED, $driveContentTokensService);
        return static::runAsTokenHolder($driveWorkingCopyToken->principalKey, static::completeStagedBlobOfToken(...), $driveWorkingCopyToken, $driveBlobsService, (int)$requestDto->driveBlobId);
    }

    /** I18 as the token's holder */
    protected static function completeStagedBlobOfToken(DriveWorkingCopyToken $driveWorkingCopyToken, DriveBlobsService $driveBlobsService, int $driveBlobId): DriveStagedBlobResponseDto
    {
        $driveBlob = static::requireBlobOfWorkingCopyToken($driveBlobId, $driveWorkingCopyToken, [DriveBlob::STATE_UPLOADING, DriveBlob::STATE_STAGED], $driveBlobsService);
        $responseDto = new DriveStagedBlobResponseDto();
        $responseDto->driveBlob = $driveBlobsService->completeUpload($driveBlob, DriveBlob::STATE_STAGED);
        return $responseDto;
    }

    /** I19: the restore read of a blob of the working copy's space (BLOCKED, FAILED, UPLOADING and PURGING never) */
    #[Get('/workingCopies/blobs/{driveBlobId}')]
    #[DriveByteRoute]
    #[Summary('DriveStagedBlob Restore Read')]
    public function readDriveStagedBlob(DriveStagedBlobRequestDto $requestDto, Request $request, DriveContentTokensService $driveContentTokensService, DriveBlobsService $driveBlobsService, DriveContentStreamsService $driveContentStreamsService): Response
    {
        $driveWorkingCopyToken = static::requireWorkingCopyToken($request, DriveWorkingCopyToken::OPERATION_READ_RESTORE, $driveContentTokensService);
        return static::runAsTokenHolder($driveWorkingCopyToken->principalKey, static::streamRestorableBlobOfToken(...), $driveWorkingCopyToken, $driveBlobsService, $driveContentStreamsService, $request, (int)$requestDto->driveBlobId);
    }

    /** I19 as the token's holder */
    protected static function streamRestorableBlobOfToken(DriveWorkingCopyToken $driveWorkingCopyToken, DriveBlobsService $driveBlobsService, DriveContentStreamsService $driveContentStreamsService, Request $request, int $driveBlobId): Response
    {
        $driveBlob = static::requireBlobOfWorkingCopyToken($driveBlobId, $driveWorkingCopyToken, static::RESTORABLE_STATES, $driveBlobsService);
        return $driveContentStreamsService->createBlobResponse($driveBlob, $request);
    }

    protected static function buildContentResponse(DriveBlob $driveBlob, int $contentLength): DriveUploadBytesResponseDto
    {
        $responseDto = new DriveUploadBytesResponseDto();
        $responseDto->driveBlobId = (int)$driveBlob->id;
        $responseDto->sizeBytes = $contentLength;
        return $responseDto;
    }

    protected static function buildPartResponse(DriveBlob $driveBlob, ObjectStorageUploadedPart $uploadedPart, int $contentLength): DriveUploadBytesResponseDto
    {
        $responseDto = new DriveUploadBytesResponseDto();
        $responseDto->driveBlobId = (int)$driveBlob->id;
        $responseDto->partNumber = $uploadedPart->partNumber;
        $responseDto->sizeBytes = (int)($uploadedPart->size ?? $contentLength);
        $responseDto->etag = $uploadedPart->etag !== '' ? $uploadedPart->etag : null;
        return $responseDto;
    }

    /**
     * @throws DriveServiceForbiddenException
     */
    public static function requireWorkingCopyToken(Request $request, string $operation, DriveContentTokensService $driveContentTokensService): DriveWorkingCopyToken
    {
        $driveWorkingCopyToken = $driveContentTokensService->readWorkingCopyToken((string)$request->headers->get(self::HEADER_TOKEN, ''));
        if ($driveWorkingCopyToken === null || $driveWorkingCopyToken->isExpired() || !$driveWorkingCopyToken->allows($operation)) {
            throw DriveServiceForbiddenException::withReason(DriveReasonCodes::TOKEN_INVALID, 'The working-copy token is invalid, expired or not meant for this.');
        }
        return $driveWorkingCopyToken;
    }

    /**
     * The token's own blob in one of `$states` (403 otherwise: the token names nothing usable here). PUT_STAGED opens
     * only a blob staged in an entry of the token's working copy; READ_RESTORE also the blob of a version of its space.
     *
     * @param string[] $states
     * @throws DriveServiceForbiddenException
     */
    public static function requireBlobOfWorkingCopyToken(int $driveBlobId, DriveWorkingCopyToken $driveWorkingCopyToken, array $states, DriveBlobsService $driveBlobsService): DriveBlob
    {
        $driveBlob = $driveBlobId === $driveWorkingCopyToken->driveBlobId ? $driveBlobsService->find($driveBlobId, false) : null;
        /** @var DriveWorkingCopiesService $driveWorkingCopiesService */
        $driveWorkingCopiesService = DDDService::instance()->getService(DriveWorkingCopiesService::class);
        $isOfTheCopy = $driveBlob instanceof DriveBlob && (
            $driveWorkingCopyToken->allows(DriveWorkingCopyToken::OPERATION_PUT_STAGED)
                ? $driveWorkingCopiesService->isBlobStagedInWorkingCopy($driveWorkingCopyToken->driveWorkingCopyId, $driveBlobId)
                : $driveWorkingCopiesService->isBlobRestorableIntoWorkingCopy($driveWorkingCopyToken->driveWorkingCopyId, $driveWorkingCopyToken->driveSpaceId, $driveBlobId)
        );
        if (!$isOfTheCopy || (int)$driveBlob->driveSpaceId !== $driveWorkingCopyToken->driveSpaceId || !in_array($driveBlob->state, $states, true)) {
            throw DriveServiceForbiddenException::withReason(DriveReasonCodes::TOKEN_INVALID, 'The blob is not open to this working-copy token.');
        }
        return $driveBlob;
    }

    /**
     * @throws DriveServiceForbiddenException
     */
    public static function requireUploadToken(Request $request, DriveContentTokensService $driveContentTokensService): DriveUploadToken
    {
        $driveUploadToken = $driveContentTokensService->readUploadToken((string)$request->headers->get(self::HEADER_TOKEN, ''));
        if ($driveUploadToken === null || $driveUploadToken->isExpired()) {
            throw DriveServiceForbiddenException::withReason(DriveReasonCodes::TOKEN_INVALID, 'The upload token is invalid or expired; ask for the upload\'s parts again.');
        }
        return $driveUploadToken;
    }

    /**
     * The token's blob, still uploading (403 otherwise: the token names nothing writable any more)
     *
     * @throws DriveServiceForbiddenException
     */
    public static function requireUploadingBlobOfToken(DriveUploadToken $driveUploadToken, DriveBlobsService $driveBlobsService): DriveBlob
    {
        $driveBlob = $driveBlobsService->find($driveUploadToken->driveBlobId, false);
        if (!$driveBlob instanceof DriveBlob || (int)$driveBlob->driveSpaceId !== $driveUploadToken->driveSpaceId || $driveBlob->state !== DriveBlob::STATE_UPLOADING) {
            throw DriveServiceForbiddenException::withReason(DriveReasonCodes::TOKEN_INVALID, 'The upload of this token is no longer open.');
        }
        return $driveBlob;
    }

    /**
     * @throws DriveServiceBadRequestException
     */
    public static function requireContentLength(Request $request): int
    {
        $contentLength = $request->headers->get('Content-Length');
        if ($contentLength === null || !ctype_digit((string)$contentLength)) {
            throw DriveServiceBadRequestException::withReason(DriveReasonCodes::CONTENT_LENGTH_REQUIRED, 'Send the bytes with a Content-Length header.');
        }
        return (int)$contentLength;
    }

    /**
     * @template T
     * @param callable(mixed ...): T $work
     * @return T
     */
    public static function runAsTokenHolder(string $principalKey, callable $work, mixed ...$arguments): mixed
    {
        $driveCallContextService = DriveCallContextService::instance();
        $claims = DriveCallClaims::forSystem('token');
        $claims->principalKey = $principalKey !== '' ? $principalKey : 'system:token';
        $claims->hostId = $driveCallContextService->getClaims()->hostId;
        $claims->credentialKind = $driveCallContextService->getClaims()->credentialKind;
        return $driveCallContextService->runWithClaims($claims, $work, ...$arguments);
    }
}
