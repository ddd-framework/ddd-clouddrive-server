<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security\Gateway;

use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveServiceCredentials;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Throwable;

/**
 * The decision of the gateway's `admit` pool (`app/gateway/admit.php`; docs/operations.md › Web gateway): plain PHP, no
 * kernel, no database. The credential is checked against the hashes of `CLOUDDRIVE_SERVER_API_KEYS` (multi-tenant:
 * the tenant file); a tenant credential is admitted within its tenant's web share and the request budget of the call
 * ({@see DriveTenantRequestRate}: interactive, background or preview, counted once per admitted request). In multi-tenant
 * mode a platform credential is admitted for {@see METRICS_PATH} only (the platform view), as the default tenant with
 * no reserved share. A credential whose entry waits for its secrets is refused {@see REFUSAL_TENANT_UNAVAILABLE}
 * (503 `TENANT_UNAVAILABLE` with `Retry-After`, docs/api.md › 1.8).
 */
#[Exclude]
class DriveGatewayAdmission
{
    public const string METRICS_PATH = '/metrics';

    /** The value of `X-Drive-Refusal` nginx turns into 429 `TOO_MANY_REQUESTS` */
    public const string REFUSAL_NO_SLOT = '429';

    /**
     * … into 429 `REQUEST_RATE_EXCEEDED` with `X-Drive-Refusal: rate`: the tenant's `requestsPerMinute` of this pod is
     * used up, a refusal for the rest of the minute (`Retry-After` = the seconds until the next minute), not a short
     * wait for a slot (`X-Drive-Refusal: slots`)
     */
    public const string REFUSAL_REQUEST_RATE = 'rate';

    /** … into 503 `GATEWAY_UNAVAILABLE` (the slot file is unusable) */
    public const string REFUSAL_GATEWAY_UNAVAILABLE = '503';

    /** … into 503 `TENANT_UNAVAILABLE` with `Retry-After` */
    public const string REFUSAL_TENANT_UNAVAILABLE = 'tenant';

    /**
     * The result for one request's server parameters (`HTTP_AUTHORIZATION`, `REQUEST_URI` of the client's request, the
     * slot file parameters)
     */
    public static function admitRequest(array $serverParameters): DriveGatewayAdmissionResult
    {
        $authorizationHeader = isset($serverParameters['HTTP_AUTHORIZATION']) ? (string)$serverParameters['HTTP_AUTHORIZATION'] : null;
        $isMultiTenantMode = DriveTenantRegistryLoader::isMultiTenantMode();
        try {
            $driveTenantCredentialMatch = $isMultiTenantMode && static::isMetricsRequest($serverParameters)
                ? DriveServiceCredentials::resolveAuthorizationHeader($authorizationHeader)
                : DriveServiceCredentials::verifyAuthorizationHeader($authorizationHeader);
            $driveTenantRegistry = $isMultiTenantMode ? DriveTenantRegistryLoader::getCurrentRegistry() : null;
            if ($driveTenantRegistry !== null && !$driveTenantCredentialMatch->isPlatform && $driveTenantRegistry->findServedTenant((string)$driveTenantCredentialMatch->tenantId) === null) {
                return DriveGatewayAdmissionResult::createUnauthorized();
            }
        } catch (DriveTenantUnavailableException) {
            // the credential's entry waits for its secrets (§2.3)
            return DriveGatewayAdmissionResult::createRefused(self::REFUSAL_TENANT_UNAVAILABLE);
        } catch (Throwable) {
            return DriveGatewayAdmissionResult::createUnauthorized();
        }
        // the platform view is admitted as the default tenant: no reserved share, only slots no tenant's reservation needs
        $tenantId = $driveTenantCredentialMatch->isPlatform ? DriveAdmissionSlotFile::DEFAULT_TENANT_ID : (string)$driveTenantCredentialMatch->tenantId;
        // the tenant's request budget of the call (interactive, background or preview; DriveTenantRequestRate), counted
        // once and only when the call is admitted: a refusal below gives the count back
        $requestBudget = DriveTenantRequestRate::findBudgetOfServerParameters($serverParameters);
        $requestsPerMinute = $driveTenantRegistry !== null && !$driveTenantCredentialMatch->isPlatform
            ? DriveTenantRequestRate::findRequestsPerMinuteOfBudget($driveTenantRegistry->findServedTenant($tenantId)?->limits, $requestBudget)
            : null;
        $countedAt = time();
        if (!DriveTenantRequestRate::countAndCheckOfBudget($tenantId, $requestBudget, $requestsPerMinute, $countedAt)) {
            return DriveGatewayAdmissionResult::createRefused(self::REFUSAL_REQUEST_RATE, DriveTenantRequestRate::findSecondsUntilNextMinute($countedAt));
        }
        try {
            $driveAdmissionSlotFile = DriveAdmissionSlotFile::fromServerParameters($serverParameters);
            $callClass = DriveAdmissionSlotFile::findCallClassOfServerParameters($serverParameters);
            $admissionId = $driveTenantRegistry === null
                ? $driveAdmissionSlotFile->admitCallOfClass($callClass)
                : $driveAdmissionSlotFile->admitCallOfClass($callClass, $tenantId, DriveAdmissionTenantShares::fromRegistry($driveTenantRegistry));
        } catch (DriveAdmissionUnavailableException) {
            DriveTenantRequestRate::giveBack($tenantId, $requestBudget, $requestsPerMinute, $countedAt);
            return DriveGatewayAdmissionResult::createRefused(self::REFUSAL_GATEWAY_UNAVAILABLE);
        }
        if ($admissionId === null) {
            // no free slot: the caller retries, and only the attempt that is admitted counts
            DriveTenantRequestRate::giveBack($tenantId, $requestBudget, $requestsPerMinute, $countedAt);
            return DriveGatewayAdmissionResult::createRefused(self::REFUSAL_NO_SLOT);
        }
        return DriveGatewayAdmissionResult::createAdmitted($admissionId);
    }

    /** Whether the client's request is `GET /metrics` (the path of `REQUEST_URI`, without its query) */
    public static function isMetricsRequest(array $serverParameters): bool
    {
        $requestPath = parse_url((string)($serverParameters['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        return $requestPath === self::METRICS_PATH;
    }
}
