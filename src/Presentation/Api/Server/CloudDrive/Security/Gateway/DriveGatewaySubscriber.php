<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security\Gateway;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveTenantRequestSubscriber;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The main pool's half of the web gateway (docs/operations.md › Web gateway), first on every request that came through
 * the gateway (FastCGI parameter `DRIVE_GATEWAY=1`; the probes and every request outside the shipped nginx have none):
 *
 * 1. **Bind.** The admission the `admit` pool answered is bound to this child's pid in the slot file. An admission that
 *    expired is taken again when a slot is free, else the request ends 429 at once.
 * 2. **Release when the child is free.** A shutdown function registered from within shutdown runs last — after the
 *    response was handed to nginx, `fastcgi_finish_request()` and `kernel.terminate` — and frees the record.
 * 3. **Body at a minimum rate.** PHP reads no body before the application (`enable_post_data_reading = Off`), and nginx
 *    streams it unbuffered. The body is read here, before routing and every other listener, at
 *    {@see MIN_BYTES_PER_SECOND} or faster over {@see MIN_RATE_WINDOW_SECONDS} (408 otherwise); nginx's
 *    `client_body_timeout 10s` ends a read that gets nothing. A read that blocks while bytes trickle in never returns
 *    to that check: the slot is READING_BODY, and the reconcile of the next admission measures the child's progress
 *    from outside and ends a child that does not keep the minimum rate per window, whatever length it declared
 *    ({@see DriveAdmissionSlotFile::judgeBodyProgress()}). `php://input` keeps the bytes (its spool in
 *    `upload_tmp_dir`), so the controllers read the same body again; the four PUT byte routes stream it from there.
 */
class DriveGatewaySubscriber implements EventSubscriberInterface
{
    public const int PRIORITY = 4096;

    public const int MIN_BYTES_PER_SECOND = DriveAdmissionSlotFile::MIN_BODY_BYTES_PER_SECOND;

    public const int MIN_RATE_WINDOW_SECONDS = DriveAdmissionSlotFile::BODY_PROGRESS_WINDOW_SECONDS;

    public const int READ_CHUNK_BYTES = 64 * 1024;

    public const string REASON_ADMISSION_REFUSED = 'TOO_MANY_REQUESTS';

    /** The `Retry-After` of a 429 for no free slot (nginx's refusal of the admission sends the same) */
    public const int NO_SLOT_RETRY_AFTER_SECONDS = 1;

    public const string REASON_GATEWAY_UNAVAILABLE = 'GATEWAY_UNAVAILABLE';

    public const string REASON_BODY_TOO_SLOW = 'BODY_TOO_SLOW';

    public const string INPUT_STREAM = 'php://input';

    /** The admission this child holds (null outside the gateway) */
    protected ?string $boundAdmissionId = null;

    protected ?DriveAdmissionSlotFile $driveAdmissionSlotFile = null;

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', self::PRIORITY]];
    }

    public function onRequest(RequestEvent $requestEvent): void
    {
        if (!$requestEvent->isMainRequest()) {
            return;
        }
        $request = $requestEvent->getRequest();
        if ((string)$request->server->get(DriveAdmissionSlotFile::GATEWAY_PARAMETER, '') !== '1') {
            return;
        }
        $refusalResponse = $this->bindAdmission($request) ?? $this->readBodyAtMinimumRate($request);
        if ($refusalResponse !== null) {
            $requestEvent->setResponse($refusalResponse);
            return;
        }
        $this->markBodyRead();
    }

    /**
     * Binds the request's admission to this child and registers its release; a response when it cannot.
     */
    public function bindAdmission(Request $request): ?Response
    {
        $driveAdmissionSlotFile = DriveAdmissionSlotFile::fromServerParameters($request->server->all());
        $admissionId = (string)$request->server->get(DriveAdmissionSlotFile::ADMISSION_ID_PARAMETER, '');
        if (preg_match('/^[0-9a-f]{32}$/', $admissionId) !== 1) {
            $admissionId = bin2hex(random_bytes(16));
        }
        try {
            // multi-tenant: the tenant of the credential (DriveTenantRequestSubscriber resolved it before this listener)
            $tenantId = (string)($request->attributes->get(DriveTenantRequestSubscriber::ATTRIBUTE_TENANT_ID) ?? DriveAdmissionSlotFile::DEFAULT_TENANT_ID);
            $driveTenantContextService = DriveTenantContextService::instance();
            $driveAdmissionTenantShares = $driveTenantContextService->isMultiTenantMode() ? DriveAdmissionTenantShares::fromRegistry($driveTenantContextService->getRegistry()) : null;
            $callClass = $driveAdmissionSlotFile->findCallClassOfHeaderValue($request->headers->get(DriveAdmissionSlotFile::CALL_CLASS_HEADER));
            $isBound = $driveAdmissionSlotFile->bindCallOfClass($callClass, $admissionId, (int)getmypid(), $tenantId, max(0, (int)$request->server->get('CONTENT_LENGTH', 0)), $driveAdmissionTenantShares);
        } catch (DriveAdmissionUnavailableException) {
            return static::buildRefusalResponse(Response::HTTP_SERVICE_UNAVAILABLE, self::REASON_GATEWAY_UNAVAILABLE, 'The admission of the service is not available.');
        }
        if (!$isBound) {
            $refusalResponse = static::buildRefusalResponse(Response::HTTP_TOO_MANY_REQUESTS, self::REASON_ADMISSION_REFUSED, 'The service has no free slot for this call; retry later.');
            $refusalResponse->headers->set('Retry-After', (string)self::NO_SLOT_RETRY_AFTER_SECONDS);
            $refusalResponse->headers->set('X-Drive-Refusal', 'slots');
            return $refusalResponse;
        }
        $this->boundAdmissionId = $admissionId;
        $this->driveAdmissionSlotFile = $driveAdmissionSlotFile;
        // registered from within shutdown: it runs after every other shutdown function, when the child is free
        register_shutdown_function(function (): void {
            register_shutdown_function($this->releaseAdmission(...));
        });
        return null;
    }

    /** The body was read whole: the slot leaves the progress rule */
    public function markBodyRead(): void
    {
        if ($this->boundAdmissionId === null || $this->driveAdmissionSlotFile === null) {
            return;
        }
        try {
            $this->driveAdmissionSlotFile->markBodyRead($this->boundAdmissionId, (int)getmypid());
        } catch (DriveAdmissionUnavailableException) {
            // the record stays READING_BODY: once the body is read the child reads nothing more, and the next
            // judgement ends it like a slow body (fail closed)
        }
    }

    /** Frees this child's slot (its last shutdown function) */
    public function releaseAdmission(): void
    {
        if ($this->boundAdmissionId === null || $this->driveAdmissionSlotFile === null) {
            return;
        }
        try {
            $this->driveAdmissionSlotFile->release($this->boundAdmissionId, (int)getmypid());
        } catch (DriveAdmissionUnavailableException) {
            // the next admission's reconcile frees it once this child no longer holds it
        }
        $this->boundAdmissionId = null;
    }

    /**
     * Reads the body before the application at the minimum rate; a 408 response when it is slower or ends short.
     */
    public function readBodyAtMinimumRate(Request $request, string $inputStream = self::INPUT_STREAM): ?Response
    {
        $declaredLength = (int)$request->server->get('CONTENT_LENGTH', 0);
        if ($declaredLength <= 0) {
            return null;
        }
        $bodyStream = @fopen($inputStream, 'rb');
        if ($bodyStream === false) {
            return null;
        }
        $startedAt = microtime(true);
        $readBytes = 0;
        try {
            while ($readBytes < $declaredLength) {
                $chunk = fread($bodyStream, min(self::READ_CHUNK_BYTES, $declaredLength - $readBytes));
                if ($chunk === false || $chunk === '') {
                    if (feof($bodyStream) || $chunk === false) {
                        break;
                    }
                    continue;
                }
                $readBytes += strlen($chunk);
                if (static::isBelowMinimumRate($readBytes, microtime(true) - $startedAt)) {
                    return static::buildRefusalResponse(Response::HTTP_REQUEST_TIMEOUT, self::REASON_BODY_TOO_SLOW, sprintf('The body arrived slower than %d KiB/s.', intdiv(self::MIN_BYTES_PER_SECOND, 1024)));
                }
            }
        } finally {
            fclose($bodyStream);
        }
        if ($readBytes < $declaredLength) {
            return static::buildRefusalResponse(Response::HTTP_REQUEST_TIMEOUT, self::REASON_BODY_TOO_SLOW, 'The body ended before its declared length.');
        }
        return null;
    }

    /** Whether `$readBytes` after `$elapsedSeconds` is below the minimum rate, judged once the window has passed */
    public static function isBelowMinimumRate(int $readBytes, float $elapsedSeconds): bool
    {
        return $elapsedSeconds >= self::MIN_RATE_WINDOW_SECONDS && $readBytes < self::MIN_BYTES_PER_SECOND * $elapsedSeconds;
    }

    public static function buildRefusalResponse(int $statusCode, string $reasonCode, string $message): JsonResponse
    {
        $jsonResponse = new JsonResponse(['error' => $message, 'reasonCode' => $reasonCode], $statusCode);
        $jsonResponse->headers->set('Connection', 'close');
        return $jsonResponse;
    }
}
