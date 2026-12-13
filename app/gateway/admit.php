<?php

declare(strict_types=1);

/**
 * The admission of the web gateway (docs/operations.md › Web gateway): nginx's `auth_request` subrequest, served by the
 * FPM pool `admit` before nginx reads any body byte. No kernel, no database: it checks the service credential against
 * the hashes of CLOUDDRIVE_SERVER_API_KEYS (multi-tenant: the tenant file) and reserves a slot in the pod's slot file —
 * multi-tenant within the tenant's web share (reserved, burst; docs/operations.md › Tenants › Shares).
 *
 * The decision is {@see DriveGatewayAdmission::admitRequest()}: 200 + `X-Drive-Admission: <id>` admitted; 401 credential
 * missing or unknown; 403 + `X-Drive-Refusal: 429` (no free slot), `rate` (the tenant's requests of this minute are
 * used up, with `X-Drive-Retry-After`), `503` (slot file unusable) or `tenant` (the tenant waits for its secrets), which
 * nginx turns into 429 `TOO_MANY_REQUESTS`, 429 `REQUEST_RATE_EXCEEDED`, 503 and 503 `TENANT_UNAVAILABLE` (only 2xx, 401 and 403 pass
 * `auth_request`). Multi-tenant: a platform credential is admitted for `/metrics` only. CLI: `php app/gateway/admit.php --init [<path> <slot count> <spool directory>]` empties the spool and writes a fresh
 * slot file (entrypoint; exit 1 when either fails: the container does not start).
 */

use DDD\Presentation\Api\Server\CloudDrive\Security\DriveServiceCredentials;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionUnavailableException;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveGatewayAdmission;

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
$driveGatewayAdmissionResult = DriveGatewayAdmission::admitRequest($_SERVER);
http_response_code($driveGatewayAdmissionResult->statusCode);
if ($driveGatewayAdmissionResult->refusal !== null) {
    header('X-Drive-Refusal: ' . $driveGatewayAdmissionResult->refusal);
}
if ($driveGatewayAdmissionResult->retryAfterSeconds !== null) {
    header('X-Drive-Retry-After: ' . $driveGatewayAdmissionResult->retryAfterSeconds);
}
if ($driveGatewayAdmissionResult->admissionId !== null) {
    header('X-Drive-Admission: ' . $driveGatewayAdmissionResult->admissionId);
}
