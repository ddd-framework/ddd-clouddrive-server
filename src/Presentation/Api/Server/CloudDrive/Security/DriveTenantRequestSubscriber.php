<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceUnauthorizedException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveGatewaySubscriber;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Multi-tenant mode (docs/operations.md › Tenants): the tenant of a request of the API or the byte routes is the
 * tenant of its credential, entered before any route, rights or database work runs. Single-tenant: nothing here runs.
 *
 * 1. {@see PRIORITY_RESOLVE} (before the gateway's bind): the credential's tenant as the request attribute
 *    {@see ATTRIBUTE_TENANT_ID}, so the admission is bound for that tenant; nothing is refused yet.
 * 2. {@see PRIORITY_ENTER} (after the gateway): the credential again — missing or unknown 401, a tenant not served
 *    (disabled, skipped) 401 like an unknown credential, a tenant whose breaker is open or whose secrets do not match
 *    its generation 503 `TENANT_UNAVAILABLE`; then the tenant is entered ({@see DriveTenantContextService::enterTenant()}).
 *    `/metrics` with a tenant credential is entered the same way (the tenant view); with the platform credential it
 *    enters no tenant (the platform view).
 * 3. At the end of the request (`kernel.terminate`, last) the tenant is left; an open transaction is rolled back first.
 *
 * {@see DriveRequestSubscriber} checks at every route that the credential's tenant is the active one.
 */
class DriveTenantRequestSubscriber implements EventSubscriberInterface
{
    public const int PRIORITY_RESOLVE = DriveGatewaySubscriber::PRIORITY + 64;

    public const int PRIORITY_ENTER = 2048;

    public const int PRIORITY_LEAVE = -4096;

    public const string ATTRIBUTE_TENANT_ID = '_drive_tenant_id';

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => [['onRequestResolveTenant', self::PRIORITY_RESOLVE], ['onRequestEnterTenant', self::PRIORITY_ENTER]],
            KernelEvents::TERMINATE => ['onTerminateLeaveTenant', self::PRIORITY_LEAVE],
        ];
    }

    public function onRequestResolveTenant(RequestEvent $requestEvent): void
    {
        $request = $requestEvent->getRequest();
        if (!$requestEvent->isMainRequest() || !DriveTenantContextService::instance()->isMultiTenantMode() || !DriveRequestSubscriber::isTenantPath($request->getPathInfo())) {
            return;
        }
        try {
            $driveTenantCredentialMatch = DriveServiceCredentials::verifyAuthorizationHeader($request->headers->get('Authorization'));
        } catch (DriveServiceUnauthorizedException|DriveTenantUnavailableException) {
            return;
        }
        $request->attributes->set(self::ATTRIBUTE_TENANT_ID, $driveTenantCredentialMatch->tenantId);
    }

    /**
     * @throws DriveServiceUnauthorizedException
     * @throws DriveTenantUnavailableException
     */
    public function onRequestEnterTenant(RequestEvent $requestEvent): void
    {
        $request = $requestEvent->getRequest();
        $driveTenantContextService = DriveTenantContextService::instance();
        if (!$requestEvent->isMainRequest() || !$driveTenantContextService->isMultiTenantMode() || !DriveRequestSubscriber::isTenantPath($request->getPathInfo())) {
            return;
        }
        if ($request->getPathInfo() === DriveRequestSubscriber::METRICS_PATH
            && DriveServiceCredentials::resolveAuthorizationHeader($request->headers->get('Authorization'))->isPlatform) {
            // the platform's monitoring: the platform view of `/metrics`, inside no tenant
            return;
        }
        $driveTenantCredentialMatch = DriveServiceCredentials::verifyAuthorizationHeader($request->headers->get('Authorization'));
        $driveTenant = $driveTenantContextService->getRegistry()->findServedTenant((string)$driveTenantCredentialMatch->tenantId);
        if ($driveTenant === null) {
            throw DriveServiceUnauthorizedException::withReason(DriveReasonCodes::CREDENTIAL_UNKNOWN, 'The service credential is not known.');
        }
        if (!$driveTenantContextService->isTenantServable($driveTenant)) {
            throw DriveTenantUnavailableException::forCaller();
        }
        try {
            $driveTenantContextService->enterTenant($driveTenant);
        } catch (DriveTenantUnavailableException $driveTenantUnavailableException) {
            // the tenant's own resources count for its breaker; the control store failing to confirm it never does
            if (!$driveTenantUnavailableException->isPlatformCause) {
                /** @var DriveTenantBreakerService $driveTenantBreakerService */
                $driveTenantBreakerService = DDDService::instance()->getService(DriveTenantBreakerService::class);
                $driveTenantBreakerService->recordFailure($driveTenant);
            }
            throw $driveTenantUnavailableException;
        }
    }

    public function onTerminateLeaveTenant(TerminateEvent $terminateEvent): void
    {
        if (!$terminateEvent->isMainRequest()) {
            return;
        }
        DriveTenantContextService::instance()->abandonTenant();
    }
}
