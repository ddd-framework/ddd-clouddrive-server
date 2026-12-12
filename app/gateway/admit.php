<?php

declare(strict_types=1);

/**
 * The admission of the web gateway (docs/operations.md › Web gateway): nginx's `auth_request` subrequest, served by the
 * FPM pool `admit` before nginx reads any body byte. No kernel, no database: it checks the service credential against
 * the hashes of CLOUDDRIVE_SERVER_API_KEYS (multi-tenant: the tenant file) and reserves a slot in the pod's slot file —
 * multi-tenant within the tenant's web share (reserved, burst; docs/operations.md › Tenants › Shares).
 *
 * 200 + `X-Drive-Admission: <id>` admitted; 401 credential missing or unknown; 403 + `X-Drive-Refusal: 429` (no free
 * slot) or `503` (slot file unusable), which nginx turns into those statuses (only 2xx, 401 and 403 pass
 * `auth_request`). CLI: `php app/gateway/admit.php --init [<path> <slot count> <spool directory>]` empties the spool and writes a fresh
 * slot file (entrypoint; exit 1 when either fails: the container does not start).
 */

use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveServiceCredentials;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionTenantShares;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionUnavailableException;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveTenantRequestRate;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') !== '--init') {
        fwrite(STDERR, "usage: php app/gateway/admit.php --init [<slot file> <slot count> <spool directory>]\n");
        exit(2);
    }
    try {
        (new DriveAdmissionSlotFile(
            (string)($argv[2] ?? DriveAdmissionSlotFile::DEFAULT_PATH),
            max(1, (int)($argv[3] ?? DriveAdmissionSlotFile::DEFAULT_SLOT_COUNT)),
            (string)($argv[4] ?? ini_get('upload_tmp_dir')) !== '' ? (string)($argv[4] ?? ini_get('upload_tmp_dir')) : null
        ))->initialize();
    } catch (DriveAdmissionUnavailableException $driveAdmissionUnavailableException) {
        fwrite(STDERR, $driveAdmissionUnavailableException->getMessage() . "\n");
        exit(1);
    }
    exit(0);
}

$credentialsVariable = getenv(DriveServiceCredentials::ENV_NAME);
if (is_string($credentialsVariable)) {
    $_ENV[DriveServiceCredentials::ENV_NAME] ??= $credentialsVariable;
}
header('Content-Type: text/plain');
$tenantsFileVariable = getenv(DriveTenantRegistryLoader::TENANTS_FILE_ENV_NAME);
if (is_string($tenantsFileVariable)) {
    $_ENV[DriveTenantRegistryLoader::TENANTS_FILE_ENV_NAME] ??= $tenantsFileVariable;
}
try {
    $driveTenantCredentialMatch = DriveServiceCredentials::verifyAuthorizationHeader(isset($_SERVER['HTTP_AUTHORIZATION']) ? (string)$_SERVER['HTTP_AUTHORIZATION'] : null);
    $driveTenantRegistry = DriveTenantRegistryLoader::isMultiTenantMode() ? DriveTenantRegistryLoader::getCurrentRegistry() : null;
    if ($driveTenantRegistry !== null && $driveTenantRegistry->findServedTenant((string)$driveTenantCredentialMatch->tenantId) === null) {
        throw new RuntimeException('tenant not served');
    }
} catch (DriveTenantUnavailableException) {
    // the credential's entry waits for its secrets (§2.3): the drive answers 503 TENANT_UNAVAILABLE
    http_response_code(403);
    header('X-Drive-Refusal: 503');
    exit;
} catch (Throwable) {
    http_response_code(401);
    exit;
}
if ($driveTenantRegistry !== null && !DriveTenantRequestRate::countAndCheck(
    (string)$driveTenantCredentialMatch->tenantId,
    $driveTenantRegistry->findServedTenant((string)$driveTenantCredentialMatch->tenantId)?->limits->requestsPerMinute
)) {
    http_response_code(403);
    header('X-Drive-Refusal: 429');
    exit;
}
try {
    $admissionId = $driveTenantRegistry === null
        ? DriveAdmissionSlotFile::fromServerParameters($_SERVER)->admit()
        : DriveAdmissionSlotFile::fromServerParameters($_SERVER)->admit((string)$driveTenantCredentialMatch->tenantId, DriveAdmissionTenantShares::fromRegistry($driveTenantRegistry));
} catch (DriveAdmissionUnavailableException) {
    $admissionId = false;
}
if (!is_string($admissionId)) {
    http_response_code(403);
    header('X-Drive-Refusal: ' . ($admissionId === null ? '429' : '503'));
    exit;
}
http_response_code(200);
header('X-Drive-Admission: ' . $admissionId);
