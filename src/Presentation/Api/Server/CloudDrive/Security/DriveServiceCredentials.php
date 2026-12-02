<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security;

use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Infrastructure\Libs\Config;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceUnauthorizedException;

/**
 * The service credentials (docs/api.md 1.2): `Authorization: Bearer <credential>`, one credential per host deployment.
 * The service holds only SHA-256 hashes, from `CLOUDDRIVE_SERVER_CREDENTIALS`: a comma list of
 * `<hostId>:<NORMAL|READ_ONLY>:<sha256 hex>`; several entries of one host are valid at once and without a time limit
 * (rotation, and one credential per caller: the host's PHP and nginx, the transfer proxy). The hash is the lowercase
 * hex SHA-256 of the credential's exact bytes (no trailing newline). A credential is 32 random bytes in base64url
 * without padding (43 characters `[A-Za-z0-9_-]`); the service accepts 16–512 non-space characters.
 */
class DriveServiceCredentials
{
    public const string ENV_NAME = 'CLOUDDRIVE_SERVER_CREDENTIALS';

    /**
     * @return array{hostId: string, kind: string} the host and kind of the credential
     * @throws DriveServiceUnauthorizedException CREDENTIAL_MISSING, CREDENTIAL_UNKNOWN
     */
    public static function verifyAuthorizationHeader(?string $authorizationHeader): array
    {
        if ($authorizationHeader === null || preg_match('/^Bearer\s+(\S{16,512})$/', trim($authorizationHeader), $headerMatches) !== 1) {
            throw DriveServiceUnauthorizedException::withReason(DriveReasonCodes::CREDENTIAL_MISSING, 'The service credential is missing.');
        }
        $credentialHash = hash('sha256', $headerMatches[1]);
        $matchedEntry = null;
        foreach (static::readEntries() as $entry) {
            // compare every entry (no early return): the time does not tell which entry matched
            if (hash_equals($entry['hash'], $credentialHash)) {
                $matchedEntry = $entry;
            }
        }
        if ($matchedEntry === null) {
            throw DriveServiceUnauthorizedException::withReason(DriveReasonCodes::CREDENTIAL_UNKNOWN, 'The service credential is not known.');
        }
        return ['hostId' => $matchedEntry['hostId'], 'kind' => $matchedEntry['kind']];
    }

    /** @return array<int, array{hostId: string, kind: string, hash: string}> */
    public static function readEntries(): array
    {
        $entries = [];
        foreach (explode(',', (string)(Config::getEnv(self::ENV_NAME) ?: '')) as $rawEntry) {
            $parts = explode(':', trim($rawEntry));
            if (count($parts) !== 3 || preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $parts[0]) !== 1
                || !in_array($parts[1], [DriveCallClaims::CREDENTIAL_NORMAL, DriveCallClaims::CREDENTIAL_READ_ONLY], true)
                || preg_match('/^[0-9a-f]{64}$/', $parts[2]) !== 1
            ) {
                continue;
            }
            $entries[] = ['hostId' => $parts[0], 'kind' => $parts[1], 'hash' => $parts[2]];
        }
        return $entries;
    }
}
