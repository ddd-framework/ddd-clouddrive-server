<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextsService;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceBadRequestException;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveCallContextRegisterRequestDto;
use DDD\Presentation\Api\Server\CloudDrive\Dtos\DriveCallContextRegisterResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveContextVerifier;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRoute;
use DDD\Presentation\Base\OpenApi\Attributes\Summary;
use DDD\Presentation\Base\Router\Routes\Post;
use DDD\Presentation\Base\Router\Routes\Route;

/** A. Contexts (docs/api.md 1.3, A1) */
#[Route('/api/drive')]
class DriveContextsController extends DriveServiceController
{
    /**
     * A1: registers a large call context. The JWS is verified like a header context (signature, issuer = the
     * credential's host, audience, lifetime) except the call binding, which names the later call; the same JWS
     * answers the same id.
     */
    #[Post('/contexts')]
    #[Summary('DriveCallContext Registration')]
    #[DriveRoute(withoutContext: true)]
    public function registerDriveCallContext(DriveCallContextRegisterRequestDto $requestDto, DriveCallContextsService $driveCallContextsService): DriveCallContextRegisterResponseDto
    {
        $jws = trim($requestDto->context);
        if ($jws === '' || substr_count($jws, '.') !== 2) {
            throw DriveServiceBadRequestException::withReason(DriveReasonCodes::CONTEXT_INVALID, 'The body names no compact JWS.');
        }
        $registrationClaims = DriveCallContextService::instance()->getClaims();
        DriveContextVerifier::verify($jws, (string)$registrationClaims->hostId, $registrationClaims->credentialKind, null);
        $expiresAt = DriveContextVerifier::readExpiry($jws);
        $responseDto = new DriveCallContextRegisterResponseDto();
        $responseDto->contextId = $driveCallContextsService->registerContext($jws, $expiresAt);
        $responseDto->expiresAt = DateTime::fromTimestamp($expiresAt);
        return $responseDto;
    }
}
