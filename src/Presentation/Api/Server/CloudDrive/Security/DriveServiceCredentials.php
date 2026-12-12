<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security;

use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Infrastructure\Libs\Config;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceUnauthorizedException;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantCredentialMatch;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;

/**
 * The service credentials (docs/api.md 1.2): `Authorization: Bearer <credential>`, one credential per host deployment.
 * The service holds only SHA-256 hashes, from `CLOUDDRIVE_SERVER_API_KEYS`: a comma list of
 * `<hostId>:<NORMAL|READ_ONLY|TRANSFER>:<sha256 hex>`; several entries of one host are valid at once and without a time limit
 * (rotation, and one credential per caller: the host's PHP and nginx, the transfer proxy). The hash is the lowercase
 * hex SHA-256 of the credential's exact bytes (no trailing newline). A credential is 32 random bytes in base64url
 * without padding (43 characters `[A-Za-z0-9_-]`); the service accepts 16–512 non-space characters.
 */
class DriveServiceCredentials
{
    public const string ENV_NAME = 'CLOUDDRIVE_SERVER_API_KEYS';

    public const string AUTHORIZATION_PATTERN = '/^Bearer\s+(\S{16,512})$/';

    /**
     * The tenant, host and kind of a drive credential. Single-tenant: the entries of `CLOUDDRIVE_SERVER_API_KEYS`
     * (tenant null). Multi-tenant: the tenant file only (the variable is refused there); a credential resolves to
     * exactly one tenant, and a platform credential is no drive credential (401 here, `/metrics` only).
     *
     * @throws DriveServiceUnauthorizedException CREDENTIAL_MISSING, CREDENTIAL_UNKNOWN
     */
    public static function verifyAuthorizationHeader(?string $authorizationHeader): DriveTenantCredentialMatch
    {
        $driveTenantCredentialMatch = static::resolveAuthorizationHeader($authorizationHeader);
        if ($driveTenantCredentialMatch->isPlatform) {
            throw DriveServiceUnauthorizedException::withReason(DriveReasonCodes::CREDENTIAL_UNKNOWN, 'The service credential is not known.');
        }
        return $driveTenantCredentialMatch;
    }

    /**
     * Like {@see verifyAuthorizationHeader()}, a platform credential included (multi-tenant `/metrics`).
     *
     * @throws DriveServiceUnauthorizedException CREDENTIAL_MISSING, CREDENTIAL_UNKNOWN
     */
    public static function resolveAuthorizationHeader(?string $authorizationHeader): DriveTenantCredentialMatch
    {
        if ($authorizationHeader === null || preg_match(self::AUTHORIZATION_PATTERN, trim($authorizationHeader), $headerMatches) !== 1) {
            throw DriveServiceUnauthorizedException::withReason(DriveReasonCodes::CREDENTIAL_MISSING, 'The service credential is missing.');
        }
        if (DriveTenantRegistryLoader::isMultiTenantMode()) {
            $driveTenantRegistry = DriveTenantRegistryLoader::getCurrentRegistry();
            $driveTenantCredentialMatch = $driveTenantRegistry->resolveCredential($headerMatches[1]);
            if ($driveTenantCredentialMatch === null && $driveTenantRegistry->findBindingPendingTenantIdOfCredential($headerMatches[1]) !== null) {
                // the entry of this credential waits for its secrets to match (§2.3): unavailable, not unknown
                throw DriveTenantUnavailableException::forCaller();
            }
            if ($driveTenantCredentialMatch === null) {
                throw DriveServiceUnauthorizedException::withReason(DriveReasonCodes::CREDENTIAL_UNKNOWN, 'The service credential is not known.');
            }
            return $driveTenantCredentialMatch;
        }
        $credentialHash = hash('sha256', $headerMatches[1]);
        $matchedEntry = null;
        foreach (static::readEntries()->getElements() as $driveServiceCredentialEntry) {
            // compare every entry (no early return): the time does not tell which entry matched
            if (hash_equals($driveServiceCredentialEntry->sha256, $credentialHash)) {
                $matchedEntry = $driveServiceCredentialEntry;
            }
        }
        if ($matchedEntry === null) {
            throw DriveServiceUnauthorizedException::withReason(DriveReasonCodes::CREDENTIAL_UNKNOWN, 'The service credential is not known.');
        }
        return new DriveTenantCredentialMatch(null, $matchedEntry->hostId, $matchedEntry->kind);
    }

    /** The entries of `CLOUDDRIVE_SERVER_API_KEYS` (single-tenant mode); entries in another form are ignored */
    public static function readEntries(): DriveServiceCredentialEntries
    {
        $driveServiceCredentialEntries = new DriveServiceCredentialEntries();
        foreach (explode(',', (string)(Config::getEnv(self::ENV_NAME) ?: '')) as $rawEntry) {
            $parts = explode(':', trim($rawEntry));
            if (count($parts) !== 3 || preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $parts[0]) !== 1
                || !in_array($parts[1], DriveCallClaims::CREDENTIAL_KINDS, true)
                || preg_match('/^[0-9a-f]{64}$/', $parts[2]) !== 1
            ) {
                continue;
            }
            $driveServiceCredentialEntries->add(new DriveServiceCredentialEntry($parts[0], $parts[1], $parts[2]));
        }
        return $driveServiceCredentialEntries;
    }
}
