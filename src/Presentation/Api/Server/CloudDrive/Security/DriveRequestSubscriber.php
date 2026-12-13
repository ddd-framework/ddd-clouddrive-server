<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Entities\Server\Operations\DriveRunningOperation;
use DDD\Domain\CloudDrive\Entities\Server\Operations\DriveStoredOperation;
use DDD\Domain\CloudDrive\Services\Server\DriveAfterCommitService;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextsService;
use DDD\Domain\CloudDrive\Services\Server\DriveOperationsService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveTransactionsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveDatabaseContentionException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceBadRequestException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceConflictException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceForbiddenException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceUnauthorizedException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceUnavailableException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantIsolationException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantCredentialMatch;
use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveNodeGetResponseDto;
use DDD\Presentation\Api\Server\CloudDrive\DriveServerResponses;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Throwable;

/**
 * The access of the JSON API `/api/drive` (docs/api.md 1.2-1.4, 4.1, 4.2), for every route that carries {@see DriveRoute}:
 * 1. the service credential (401), the call context from `X-Drive-Context` or a registered `X-Drive-Context-Id` (401,
 *    the call binding `cb` compared with this request), the claims set for the request;
 * 2. a READ_ONLY credential on a mutating route: 403 `READ_ONLY_CREDENTIAL`; a USER context on a SYSTEM route: 403
 *    `SYSTEM_ONLY`;
 * 3. an operation key: required, claimed (RUNNING record committed with its lease), then the controller runs in one
 *    transaction that also turns the record DONE with the ids of the answer; a key already DONE with the same request
 *    is answered from those ids (`X-Drive-Operation-Replayed: true`); in use → 409 `OPERATION_IN_PROGRESS` with
 *    `Retry-After: 1`; another request → 409 `OPERATION_KEY_MISMATCH`. A failed run rolls back and gives the key back.
 *    A controller that loses a deadlock or a serialization conflict runs again inside that transaction, after a
 *    savepoint per try ({@see DriveTransactionsService::runRetryingOnContention()}, at most 3 tries with a random wait).
 * A lost database answers 503 `DATABASE_UNAVAILABLE`; a deadlock or serialization conflict that is not retried or
 * lost every try answers 503 `DATABASE_CONTENTION` with `Retry-After: 1`, never a 500.
 */
class DriveRequestSubscriber implements EventSubscriberInterface
{
    public const string METRICS_PATH = '/metrics';

    public const string HEADER_CONTEXT = 'X-Drive-Context';

    public const string HEADER_CONTEXT_ID = 'X-Drive-Context-Id';

    public const string HEADER_OPERATION_KEY = 'X-Drive-Operation-Key';

    public const string HEADER_REPLAYED = 'X-Drive-Operation-Replayed';

    /** Request attribute: the running operation ({@see DriveRunningOperation}) */
    public const string ATTRIBUTE_OPERATION = '_drive_operation';

    /** Request attribute: the claims the request set before (restored at its end) */
    public const string ATTRIBUTE_PREVIOUS_CLAIMS = '_drive_previous_claims';

    public const string ATTRIBUTE_RETRY_AFTER = '_drive_retry_after';

    /** Request attribute: the request ends 503 TENANT_UNAVAILABLE (answered with a Retry-After) */
    public const string ATTRIBUTE_TENANT_UNAVAILABLE = '_drive_tenant_unavailable';

    /** The stages of a search, answered as the `Server-Timing` header ({@see \DDD\Domain\CloudDrive\Services\Server\DriveSearchService::buildServerTiming()}) */
    public const string ATTRIBUTE_SERVER_TIMING = '_drive_server_timing';

    /** The only paths a TRANSFER credential reaches (the transfer proxy's working-copy bytes) */
    public const string TRANSFER_CREDENTIAL_PATH_PREFIX = '/drive-content/workingCopies/';

    public static function getSubscribedEvents(): array
    {
        return [
            // after the argument resolution (the request DTO is valid) and before the controller
            KernelEvents::CONTROLLER_ARGUMENTS => ['onControllerArguments', -100],
            KernelEvents::RESPONSE => ['onResponse', 100],
            KernelEvents::EXCEPTION => ['onException', 100],
            KernelEvents::FINISH_REQUEST => ['onFinishRequest', 0],
        ];
    }

    /**
     * A byte route: the host's credential (401 without it, whatever token is sent), READ_ONLY refused on a writing
     * route; the claims of the call are SYSTEM `bytes` of the credential's host, so a token is read against that host.
     *
     * @throws DriveServiceForbiddenException
     */
    public function checkByteRoute(Request $request, DriveByteRoute $driveByteRoute): void
    {
        $credential = DriveServiceCredentials::verifyAuthorizationHeader($request->headers->get('Authorization'));
        static::assertCredentialOfActiveTenant($credential);
        if ($driveByteRoute->mutating && $credential->kind === DriveCallClaims::CREDENTIAL_READ_ONLY) {
            throw DriveServiceForbiddenException::withReason(DriveReasonCodes::READ_ONLY_CREDENTIAL, 'A read-only credential cannot write bytes.');
        }
        if ($credential->kind === DriveCallClaims::CREDENTIAL_TRANSFER && !str_starts_with($request->getPathInfo(), self::TRANSFER_CREDENTIAL_PATH_PREFIX)) {
            throw DriveServiceForbiddenException::withReason(DriveReasonCodes::TRANSFER_CREDENTIAL, 'A transfer credential reaches the working-copy byte routes only.');
        }
        $claims = DriveCallClaims::forSystem('bytes');
        $claims->hostId = $credential->hostId;
        $claims->credentialKind = $credential->kind;
        $claims->tenantId = $credential->tenantId;
        $request->attributes->set(self::ATTRIBUTE_PREVIOUS_CLAIMS, [DriveCallContextService::instance()->setClaims($claims)]);
    }

    /**
     * Multi-tenant mode: the credential's tenant is the active tenant of the request ({@see DriveTenantRequestSubscriber}
     * entered it from the same header); anything else is an isolation failure, never served.
     */
    public static function assertCredentialOfActiveTenant(DriveTenantCredentialMatch $driveTenantCredentialMatch): void
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        if (!$driveTenantContextService->isMultiTenantMode()) {
            return;
        }
        if ($driveTenantCredentialMatch->tenantId === null || $driveTenantCredentialMatch->tenantId !== $driveTenantContextService->requireActiveTenant()->id) {
            throw DriveTenantIsolationException::withMessage('The credential belongs to another tenant than the active one.');
        }
    }

    /**
     * @throws DriveServiceUnauthorizedException
     * @throws DriveServiceForbiddenException
     * @throws DriveServiceBadRequestException
     * @throws DriveServiceConflictException
     */
    public function onControllerArguments(ControllerArgumentsEvent $event): void
    {
        // a sub-request (the error controller rendering a 404/405 or another error) carries no drive route
        if (!$event->isMainRequest()) {
            return;
        }
        $driveByteRoutes = $event->getAttributes(DriveByteRoute::class);
        if ($driveByteRoutes !== []) {
            $this->checkByteRoute($event->getRequest(), $driveByteRoutes[0]);
            return;
        }
        $driveRoutes = $event->getAttributes(DriveRoute::class);
        if ($driveRoutes === []) {
            // fail closed: a route of the service without its attribute would skip credential, context and rights checks
            if (static::isDrivePath($event->getRequest()->getPathInfo())) {
                throw new DriveServiceForbiddenException('The route declares neither DriveRoute nor DriveByteRoute.');
            }
            return;
        }
        /** @var DriveRoute $driveRoute */
        $driveRoute = $driveRoutes[0];
        $request = $event->getRequest();
        if ($driveRoute->platformCredential && DriveTenantContextService::instance()->isMultiTenantMode()) {
            $platformCredential = DriveServiceCredentials::resolveAuthorizationHeader($request->headers->get('Authorization'));
            if ($platformCredential->isPlatform) {
                // the platform credential (monitoring): no tenant, no host, no database of a tenant
                if (DriveTenantContextService::instance()->getActiveTenant() !== null) {
                    throw DriveTenantIsolationException::withMessage('A platform request runs inside a tenant.');
                }
                $claims = DriveCallClaims::forSystem('platform');
                $claims->credentialKind = $platformCredential->kind;
                $request->attributes->set(self::ATTRIBUTE_PREVIOUS_CLAIMS, [DriveCallContextService::instance()->setClaims($claims)]);
                return;
            }
        }
        $credential = DriveServiceCredentials::verifyAuthorizationHeader($request->headers->get('Authorization'));
        static::assertCredentialOfActiveTenant($credential);
        if ($credential->kind === DriveCallClaims::CREDENTIAL_TRANSFER) {
            throw DriveServiceForbiddenException::withReason(DriveReasonCodes::TRANSFER_CREDENTIAL, 'A transfer credential reaches the working-copy byte routes only.');
        }
        if ($driveRoute->mutating && $credential->kind === DriveCallClaims::CREDENTIAL_READ_ONLY) {
            throw DriveServiceForbiddenException::withReason(DriveReasonCodes::READ_ONLY_CREDENTIAL, 'A read-only credential cannot change anything.');
        }
        $driveCallContextService = DriveCallContextService::instance();
        if ($driveRoute->withoutContext) {
            $claims = DriveCallClaims::forSystem('registration');
            $claims->hostId = $credential->hostId;
            $claims->credentialKind = $credential->kind;
        } else {
            $claims = DriveContextVerifier::verify(
                $this->findContextJws($request),
                (string)$credential->hostId,
                $credential->kind,
                DriveCallBinding::hashOfRequest($request)
            );
        }
        $claims->tenantId = $credential->tenantId;
        if ($driveRoute->systemOnly && !$claims->isSystem()) {
            throw DriveServiceForbiddenException::withReason(DriveReasonCodes::SYSTEM_ONLY, 'Only a SYSTEM context may call this route.');
        }
        $request->attributes->set(self::ATTRIBUTE_PREVIOUS_CLAIMS, [$driveCallContextService->setClaims($claims)]);
        if (!$driveRoute->operationKey) {
            return;
        }
        $operationKey = $request->headers->get(self::HEADER_OPERATION_KEY);
        if ($operationKey === null || $operationKey === '') {
            throw DriveServiceBadRequestException::withReason(DriveReasonCodes::OPERATION_KEY_REQUIRED, 'This route needs the header X-Drive-Operation-Key.');
        }
        if (preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $operationKey) !== 1) {
            throw DriveServiceBadRequestException::withReason(DriveReasonCodes::OPERATION_KEY_INVALID, 'An operation key is 1-128 characters of [A-Za-z0-9._:-].');
        }
        $hostId = (string)$claims->hostId;
        $driveOperationsService = $this->getDriveOperationsService();
        $driveOperationClaim = $driveOperationsService->claimOperation(
            $hostId,
            $operationKey,
            DriveCallBinding::hashOfOperation($request, $claims->principalKey, $claims->mode)
        );
        if ($driveOperationClaim->claim === DriveOperationsService::CLAIM_MISMATCH) {
            throw DriveServiceConflictException::withReason(DriveReasonCodes::OPERATION_KEY_MISMATCH, 'The operation key was used for another request.');
        }
        if ($driveOperationClaim->claim === DriveOperationsService::CLAIM_RUNNING) {
            $request->attributes->set(self::ATTRIBUTE_RETRY_AFTER, true);
            throw DriveServiceConflictException::withReason(DriveReasonCodes::OPERATION_IN_PROGRESS, 'The operation is still running; ask again shortly.');
        }
        if ($driveOperationClaim->claim === DriveOperationsService::CLAIM_DONE && $driveOperationClaim->storedOperation !== null) {
            $event->setController(static::answerReplayedResponse(...), []);
            $event->setArguments([$this->rebuildResponse($driveOperationClaim->storedOperation)]);
            return;
        }
        EntityManagerFactory::getInstance()->getConnection()->beginTransaction();
        $driveRunningOperation = DriveRunningOperation::create($hostId, $operationKey, (string)$driveOperationClaim->leaseToken, $driveRoute->resultKind);
        $request->attributes->set(self::ATTRIBUTE_OPERATION, $driveRunningOperation);
        $driveOperationsService->startCurrentOperation($driveRunningOperation);
        // the controller runs again when it loses a deadlock against writes at the same moment (one folder, one blob)
        $event->setArguments([$event->getController(), $event->getArguments()]);
        $event->setController($this->runControllerRetryingOnContention(...));
    }

    /**
     * The controller of a route with an operation key, inside the request's transaction: run again after a lost
     * deadlock or serialization conflict ({@see DriveTransactionsService::runRetryingOnContention()})
     *
     * @param mixed[] $controllerArguments
     */
    public function runControllerRetryingOnContention(callable $controller, array $controllerArguments): mixed
    {
        /** @var DriveTransactionsService $driveTransactionsService */
        $driveTransactionsService = DDDService::instance()->getService(DriveTransactionsService::class);
        return $driveTransactionsService->runRetryingOnContention($controller, ...$controllerArguments);
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (str_starts_with($request->getPathInfo(), '/drive-content/')) {
            static::applyByteAnswerHeaders($event->getResponse());
        }
        if ($request->attributes->get(self::ATTRIBUTE_RETRY_AFTER)) {
            $event->getResponse()->headers->set('Retry-After', '1');
        }
        $serverTiming = $request->attributes->get(self::ATTRIBUTE_SERVER_TIMING);
        if (is_string($serverTiming) && $serverTiming !== '') {
            $event->getResponse()->headers->set('Server-Timing', $serverTiming);
        }
        if ($request->attributes->get(self::ATTRIBUTE_TENANT_UNAVAILABLE)) {
            $event->getResponse()->headers->set('Retry-After', (string)DriveTenantUnavailableException::RETRY_AFTER_SECONDS);
        }
        $driveRunningOperation = $request->attributes->get(self::ATTRIBUTE_OPERATION);
        if (!$driveRunningOperation instanceof DriveRunningOperation) {
            return;
        }
        $request->attributes->remove(self::ATTRIBUTE_OPERATION);
        $isCompletedEarly = $this->getDriveOperationsService()->isCurrentOperationCompleted();
        $this->getDriveOperationsService()->endCurrentOperation();
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $response = $event->getResponse();
        if ($isCompletedEarly) {
            // its result was stored and committed with its work before a wait: what the answer read since is committed
            // as well (reads only), and a retry replays the stored result
            while ($connection->isTransactionActive()) {
                $connection->commit();
            }
            $this->getDriveAfterCommitService()->runPending();
            return;
        }
        try {
            if ($response->getStatusCode() >= 400) {
                throw new \RuntimeException('The operation answered ' . $response->getStatusCode());
            }
            // the answer is serialized inside the transaction (lazy loads read the uncommitted state)
            $body = (string)$response->getContent();
            $this->getDriveOperationsService()->completeOperation(
                $driveRunningOperation->hostId,
                $driveRunningOperation->operationKey,
                $driveRunningOperation->leaseToken,
                $response->getStatusCode(),
                $driveRunningOperation->resultKind,
                static::extractResultIds($driveRunningOperation->resultKind, $body, $request->attributes->get('driveWorkingCopyId'))
            );
            while ($connection->isTransactionActive()) {
                $connection->commit();
            }
        } catch (Throwable $throwable) {
            $this->getDriveAfterCommitService()->discardPending();
            $this->rollBackAndRelease($driveRunningOperation);
            if ($response->getStatusCode() < 400) {
                throw $throwable;
            }
            return;
        }
        // the store deletes of the work (purges, erases, cancels) once its rows are committed
        $this->getDriveAfterCommitService()->runPending();
    }

    /**
     * Every answer of a byte route carries its own `Referrer-Policy: no-referrer` and `X-Content-Type-Options: nosniff`
     * (after an `X-Accel-Redirect` the host's headers do not reach the browser, the service's do: docs/api.md 1.7); a
     * refusal or error (401/403/404/416/5xx) is `Cache-Control: no-store`. Bytes (200/206) and 304 keep `private` with
     * their validators. The host sets no `Cache-Control` of its own on an `X-Accel-Redirect` answer.
     */
    public static function applyByteAnswerHeaders(Response $response): void
    {
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        if (!in_array($response->getStatusCode(), [Response::HTTP_OK, Response::HTTP_PARTIAL_CONTENT, Response::HTTP_NOT_MODIFIED], true)) {
            $response->headers->set('Cache-Control', 'no-store');
        }
    }

    public function onException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        $driveRunningOperation = $request->attributes->get(self::ATTRIBUTE_OPERATION);
        if ($driveRunningOperation instanceof DriveRunningOperation) {
            $request->attributes->remove(self::ATTRIBUTE_OPERATION);
            $this->getDriveOperationsService()->endCurrentOperation();
            $this->rollBackAndRelease($driveRunningOperation);
        }
        $throwable = $event->getThrowable();
        $tenantUnavailableException = $throwable;
        while ($tenantUnavailableException !== null && !$tenantUnavailableException instanceof DriveTenantUnavailableException) {
            $tenantUnavailableException = $tenantUnavailableException->getPrevious();
        }
        if ($tenantUnavailableException instanceof DriveTenantUnavailableException) {
            // the tenant's own resources failed while it was served (its secrets no longer match, its database or
            // store refused): its breaker counts it (a refusal before the tenant was entered has no active tenant)
            if (!$tenantUnavailableException->isPlatformCause) {
                DriveTenantContextService::instance()->recordFailureOfActiveTenant();
            }
            $request->attributes->set(self::ATTRIBUTE_TENANT_UNAVAILABLE, true);
            $event->setThrowable($tenantUnavailableException);
            $throwable = $tenantUnavailableException;
        }
        // a deadlock or serialization conflict is no error of the service: 503 with `Retry-After`, the caller sends again
        if (!$throwable instanceof DriveDatabaseContentionException && DriveTransactionsService::isContentionFailure($throwable)) {
            $throwable = DriveDatabaseContentionException::forLostContention($throwable);
            $event->setThrowable($throwable);
        }
        if ($throwable instanceof DriveDatabaseContentionException) {
            $request->attributes->set(self::ATTRIBUTE_RETRY_AFTER, true);
            return;
        }
        // an unknown route or a method the route does not take, on any path of the service (its API, its byte routes,
        // `/healthz`, `/metrics`, anything else): JSON in the error format of docs/api.md, never the HTML error page of
        // the framework
        if ($throwable instanceof MethodNotAllowedHttpException) {
            $event->setResponse(new JsonResponse(
                ['error' => 'The route does not take the method ' . $request->getMethod() . '.'],
                Response::HTTP_METHOD_NOT_ALLOWED,
                $throwable->getHeaders()
            ));
            return;
        }
        if ($throwable instanceof NotFoundHttpException && $throwable->getPrevious() instanceof ResourceNotFoundException) {
            $event->setResponse(new JsonResponse(['error' => 'The route does not exist.'], Response::HTTP_NOT_FOUND));
            return;
        }
        if ($throwable instanceof ConnectionException || ($throwable instanceof DriverException && $throwable->getPrevious() instanceof \PDOException && str_contains($throwable->getMessage(), 'SQLSTATE[08'))) {
            $driveTenantContextService = DriveTenantContextService::instance();
            if ($driveTenantContextService->isMultiTenantMode()) {
                // multi-tenant: the tenant's own database; its breaker counts it, the caller learns nothing else
                $driveTenantContextService->recordFailureOfActiveTenant();
                $request->attributes->set(self::ATTRIBUTE_TENANT_UNAVAILABLE, true);
                $event->setThrowable(DriveTenantUnavailableException::forCaller());
                return;
            }
            $event->setThrowable(new DriveServiceUnavailableException('The database of the drive service is not reachable.', 503, $throwable));
        }
    }

    /** Multi-tenant: a path whose request runs inside the credential's tenant (the API, the byte routes, `/metrics`) */
    public static function isTenantPath(string $pathInfo): bool
    {
        return static::isDrivePath($pathInfo) || $pathInfo === self::METRICS_PATH;
    }

    /** A path of the service's own API (`/api/drive/`) or byte routes (`/drive-content/`) */
    public static function isDrivePath(string $pathInfo): bool
    {
        return str_starts_with($pathInfo, '/api/drive/') || str_starts_with($pathInfo, '/drive-content/');
    }

    public function onFinishRequest(FinishRequestEvent $event): void
    {
        $previousClaims = $event->getRequest()->attributes->get(self::ATTRIBUTE_PREVIOUS_CLAIMS);
        if (is_array($previousClaims)) {
            DriveCallContextService::instance()->restoreClaims($previousClaims[0]);
            $event->getRequest()->attributes->remove(self::ATTRIBUTE_PREVIOUS_CLAIMS);
        }
    }

    /**
     * @throws DriveServiceUnauthorizedException
     */
    protected function findContextJws(Request $request): string
    {
        $jws = $request->headers->get(self::HEADER_CONTEXT);
        if ($jws !== null && $jws !== '') {
            return trim($jws);
        }
        $contextId = $request->headers->get(self::HEADER_CONTEXT_ID);
        if ($contextId !== null && $contextId !== '') {
            /** @var DriveCallContextsService $driveCallContextsService */
            $driveCallContextsService = DDDService::instance()->getService(DriveCallContextsService::class);
            $registeredJws = $driveCallContextsService->findJwsOfContextId(trim($contextId));
            if ($registeredJws === null) {
                throw DriveServiceUnauthorizedException::withReason(DriveReasonCodes::CONTEXT_ID_UNKNOWN, 'The registered call context is unknown or expired.');
            }
            return $registeredJws;
        }
        throw DriveServiceUnauthorizedException::withReason(DriveReasonCodes::CONTEXT_MISSING, 'The call context (X-Drive-Context or X-Drive-Context-Id) is missing.');
    }

    /**
     * The ids of an answer by its kind (docs/api.md 4.2: ids and per-item results, never entity images)
     *
     * @param mixed $driveWorkingCopyId the route's working copy (RESULT_STAGE)
     * @return array<string, mixed>
     */
    public static function extractResultIds(string $resultKind, string $body, mixed $driveWorkingCopyId = null): array
    {
        $data = json_decode($body, true);
        $data = is_array($data) ? $data : [];
        return match ($resultKind) {
            DriveRoute::RESULT_NODE => [
                'driveNodeId' => $data['driveNode']['id'] ?? null,
                'isConflict' => $data['isConflict'] ?? null,
                'conflictReason' => $data['conflictReason'] ?? null,
            ],
            DriveRoute::RESULT_SPACE => ['driveSpaceId' => $data['driveSpace']['id'] ?? null],
            DriveRoute::RESULT_WORKING_COPY => ['driveWorkingCopyId' => $data['driveWorkingCopy']['id'] ?? null],
            DriveRoute::RESULT_BLOB => ['driveBlobId' => $data['driveBlob']['id'] ?? null],
            DriveRoute::RESULT_UPLOAD => [
                'driveBlobId' => $data['reservation']['driveBlobId'] ?? null,
                'isContentKnown' => $data['reservation']['isContentKnown'] ?? false,
                'sizeBytes' => $data['reservation']['sizeBytes'] ?? 0,
            ],
            DriveRoute::RESULT_TRANSFER => ['driveTransferId' => $data['result']['driveTransferId'] ?? null],
            DriveRoute::RESULT_STAGE => [
                'driveWorkingCopyId' => is_numeric($driveWorkingCopyId) ? (int)$driveWorkingCopyId : null,
                'stagedUploads' => array_values(array_map(
                    static fn(array $stagedUpload): array => [(string)($stagedUpload['path'] ?? ''), (int)($stagedUpload['stagedBlob']['driveBlobId'] ?? 0)],
                    array_filter((array)($data['stagedUploads']['elements'] ?? $data['stagedUploads'] ?? []), 'is_array')
                )),
            ],
            default => ['body' => $data],
        };
    }

    /** The controller of a replayed key: the answer rebuilt before it */
    public static function answerReplayedResponse(Response $replayedResponse): Response
    {
        return $replayedResponse;
    }

    /** The answer of a DONE key from its ids, under the replaying call's context */
    protected function rebuildResponse(DriveStoredOperation $driveStoredOperation): Response
    {
        $resultIds = $driveStoredOperation->resultIds;
        $response = match ($driveStoredOperation->resultKind !== '' ? $driveStoredOperation->resultKind : DriveRoute::RESULT_RAW) {
            DriveRoute::RESULT_NODE => static::rebuildNodeResponse($resultIds),
            DriveRoute::RESULT_SPACE => DriveServerResponses::buildSpaceResponseOfId((int)$resultIds['driveSpaceId']),
            DriveRoute::RESULT_WORKING_COPY => DriveServerResponses::buildWorkingCopyResponseOfId((int)$resultIds['driveWorkingCopyId']),
            DriveRoute::RESULT_BLOB => DriveServerResponses::buildBlobResponseOfId((int)$resultIds['driveBlobId']),
            DriveRoute::RESULT_UPLOAD => DriveServerResponses::buildUploadReservationResponseOfBlobId((int)$resultIds['driveBlobId']),
            DriveRoute::RESULT_TRANSFER => DriveServerResponses::buildTransferResponseOfId((int)$resultIds['driveTransferId']),
            DriveRoute::RESULT_STAGE => DriveServerResponses::buildStagedUploadsResponse((int)$resultIds['driveWorkingCopyId'], (array)($resultIds['stagedUploads'] ?? [])),
            default => new JsonResponse($resultIds['body'] ?? new \stdClass()),
        };
        $response->setStatusCode($driveStoredOperation->responseStatus);
        $response->headers->set(self::HEADER_REPLAYED, 'true');
        return $response;
    }

    /**
     * A node answer with the conflict fields of the first run
     *
     * @param array<string, mixed> $resultIds
     */
    protected static function rebuildNodeResponse(array $resultIds): DriveNodeGetResponseDto
    {
        $nodeResponse = DriveServerResponses::buildNodeResponseOfId((int)$resultIds['driveNodeId']);
        $nodeResponse->isConflict = $resultIds['isConflict'] ?? null;
        $nodeResponse->conflictReason = $resultIds['conflictReason'] ?? null;
        return $nodeResponse;
    }

    protected function rollBackAndRelease(DriveRunningOperation $driveRunningOperation): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        $this->getDriveAfterCommitService()->discardPending();
        $this->getDriveOperationsService()->releaseOperation($driveRunningOperation->hostId, $driveRunningOperation->operationKey, $driveRunningOperation->leaseToken);
    }

    protected function getDriveAfterCommitService(): DriveAfterCommitService
    {
        /** @var DriveAfterCommitService $driveAfterCommitService */
        $driveAfterCommitService = DDDService::instance()->getService(DriveAfterCommitService::class);
        return $driveAfterCommitService;
    }

    protected function getDriveOperationsService(): DriveOperationsService
    {
        /** @var DriveOperationsService $driveOperationsService */
        $driveOperationsService = DDDService::instance()->getService(DriveOperationsService::class);
        return $driveOperationsService;
    }
}
