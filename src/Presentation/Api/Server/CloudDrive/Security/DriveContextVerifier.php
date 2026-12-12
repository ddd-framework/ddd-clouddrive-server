<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security;

use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveScopeGrant;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Infrastructure\Libs\Config;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceUnauthorizedException;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;

/**
 * Verifies a call context (docs/api.md 1.3): a compact JWS signed by the host with Ed25519 (`alg` EdDSA; anything else,
 * `HS256` included, is refused), `kid` among the host's public keys (`CLOUDDRIVE_CONTEXT_PUBLIC_KEYS`: a comma list of
 * `<hostId>:<kid>:<public key>`, several per host during a rotation; multi-tenant: the `contextPublicKeys` of the
 * active tenant's host in the tenant file), `iss` = the credential's host, `aud`
 * `clouddrive-service`, `exp - iat` at most 60 s with a clock skew of 5 s, and `cb` = the hash of the call it rides on.
 * Answers the claims; every refusal is 401 with a reason code.
 *
 * Formats (docs/operations.md › Keys and credentials): `hostId` `[a-z0-9][a-z0-9._-]{0,63}` (e.g. `example`);
 * `kid` `[A-Za-z0-9._-]{1,64}` (e.g. `example-prod-2026-12`); the public key is the raw 32-byte Ed25519 key in
 * standard base64 (RFC 4648 §4, 44 characters with its `=`); the host signs with the raw 32-byte seed in the same
 * encoding. Entries in another form are ignored (the key is then unknown: 401).
 */
class DriveContextVerifier
{
    public const string ENV_NAME = 'CLOUDDRIVE_CONTEXT_PUBLIC_KEYS';

    public const string KEY_ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    /**
     * @param string|null $expectedCallHash the `cb` the context must carry; null = any well-formed `cb` (A1)
     * @throws DriveServiceUnauthorizedException
     */
    public static function verify(string $jws, string $hostId, string $credentialKind, ?string $expectedCallHash, ?int $now = null): DriveCallClaims
    {
        $now ??= time();
        $settings = static::getSettings();
        if (strlen($jws) > 65536 || substr_count($jws, '.') !== 2) {
            throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'The call context is no compact JWS.');
        }
        [$encodedHeader, $encodedPayload, $encodedSignature] = explode('.', $jws);
        $header = json_decode((string)static::decodeBase64Url($encodedHeader), true);
        $payload = json_decode((string)static::decodeBase64Url($encodedPayload), true);
        $signature = static::decodeBase64Url($encodedSignature);
        if (!is_array($header) || !is_array($payload) || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'The call context cannot be read.');
        }
        if (($header['alg'] ?? null) !== 'EdDSA') {
            throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'The call context must be signed with EdDSA.');
        }
        $publicKey = static::findPublicKey($hostId, is_string($header['kid'] ?? null) ? $header['kid'] : '');
        if ($publicKey === null) {
            throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'The key of the call context is not known.');
        }
        if (!sodium_crypto_sign_verify_detached($signature, $encodedHeader . '.' . $encodedPayload, $publicKey)) {
            throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'The signature of the call context is wrong.');
        }
        // the key is the credential's host's, so a payload is read only once its signature holds
        if (($payload['iss'] ?? null) !== $hostId) {
            throw static::refuse(DriveReasonCodes::CONTEXT_ISSUER_MISMATCH, 'The call context names another host than the credential.');
        }
        $audience = $payload['aud'] ?? null;
        if (!($audience === $settings['audience'] || (is_array($audience) && in_array($settings['audience'], $audience, true)))) {
            throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'The call context is not meant for this service.');
        }
        $issuedAt = $payload['iat'] ?? null;
        $expiresAt = $payload['exp'] ?? null;
        if (!is_int($issuedAt) || !is_int($expiresAt) || $expiresAt < $issuedAt || $expiresAt - $issuedAt > $settings['maxLifetimeSeconds']) {
            throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, sprintf('A call context lives at most %d seconds.', $settings['maxLifetimeSeconds']));
        }
        if ($issuedAt > $now + $settings['clockSkewSeconds'] || $expiresAt < $now - $settings['clockSkewSeconds']) {
            throw static::refuse(DriveReasonCodes::CONTEXT_EXPIRED, 'The call context has expired.');
        }
        $callBinding = $payload['cb'] ?? null;
        if (!is_string($callBinding) || preg_match('/^[0-9a-f]{64}$/', $callBinding) !== 1) {
            throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'The call context carries no call binding.');
        }
        if ($expectedCallHash !== null && !hash_equals($expectedCallHash, $callBinding)) {
            throw static::refuse(DriveReasonCodes::CONTEXT_BINDING_MISMATCH, 'The call context was made for another call.');
        }
        return static::buildClaims($payload, $hostId, $credentialKind);
    }

    /** The `exp` of a JWS (read without a check; only after {@see verify()}) */
    public static function readExpiry(string $jws): int
    {
        $parts = explode('.', $jws);
        $payload = json_decode((string)static::decodeBase64Url($parts[1] ?? ''), true);
        return is_array($payload) && is_int($payload['exp'] ?? null) ? $payload['exp'] : 0;
    }

    /**
     * @param array<string, mixed> $payload
     * @throws DriveServiceUnauthorizedException
     */
    protected static function buildClaims(array $payload, string $hostId, string $credentialKind): DriveCallClaims
    {
        $driveCallClaims = new DriveCallClaims();
        $driveCallClaims->hostId = $hostId;
        $driveCallClaims->credentialKind = $credentialKind;
        $mode = $payload['mode'] ?? null;
        if (!in_array($mode, [DriveCallClaims::MODE_USER, DriveCallClaims::MODE_SYSTEM], true)) {
            throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'The call context names no mode (USER or SYSTEM).');
        }
        $driveCallClaims->mode = $mode;
        $principalKey = $payload['principalKey'] ?? null;
        if (!is_string($principalKey) || $principalKey === '' || strlen($principalKey) > 191) {
            throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'The call context names no principal.');
        }
        $driveCallClaims->principalKey = $principalKey;
        $onBehalfOfPrincipalKey = $payload['onBehalfOfPrincipalKey'] ?? null;
        $driveCallClaims->onBehalfOfPrincipalKey = is_string($onBehalfOfPrincipalKey) && $onBehalfOfPrincipalKey !== '' ? mb_substr($onBehalfOfPrincipalKey, 0, 191) : null;
        $audience = $payload['audience'] ?? DriveCallClaims::AUDIENCE_INTERNAL;
        if (!in_array($audience, [DriveCallClaims::AUDIENCE_INTERNAL, DriveCallClaims::AUDIENCE_SHARED], true)) {
            throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'The audience of the call context is INTERNAL or SHARED.');
        }
        $driveCallClaims->audience = $audience;
        if ($mode === DriveCallClaims::MODE_SYSTEM) {
            // ignored in SYSTEM (1.3): SYSTEM holds every right
            return $driveCallClaims;
        }
        $unrestrictedRights = $payload['unrestrictedRights'] ?? [];
        if (!is_array($unrestrictedRights) || array_diff($unrestrictedRights, DriveCallClaims::RIGHTS_IN_ORDER) !== []) {
            throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'unrestrictedRights is a subset of READ, WRITE, MANAGE.');
        }
        $driveCallClaims->unrestrictedRights = array_values(array_unique($unrestrictedRights));
        $scopeGrants = $payload['scopeGrants'] ?? [];
        if (!is_array($scopeGrants) || count($scopeGrants) > 200) {
            throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'scopeGrants is a list of at most 200 grants.');
        }
        foreach ($scopeGrants as $scopeGrantData) {
            $scopeKeys = is_array($scopeGrantData) ? ($scopeGrantData['scopeKeys'] ?? null) : null;
            $rights = is_array($scopeGrantData) ? ($scopeGrantData['rights'] ?? null) : null;
            if (!is_array($scopeKeys) || !is_array($rights) || array_diff($rights, DriveCallClaims::RIGHTS_IN_ORDER) !== []) {
                throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'A scope grant is {scopeKeys: [...], rights: [READ|WRITE|MANAGE]}.');
            }
            $driveScopeGrant = new DriveScopeGrant();
            foreach ($scopeKeys as $scopeKey) {
                if (!is_string($scopeKey) || $scopeKey === '' || strlen($scopeKey) > 191) {
                    throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'A scope key of a grant is 1-191 characters.');
                }
            }
            $driveScopeGrant->scopeKeys = array_values(array_unique($scopeKeys));
            $driveScopeGrant->rights = array_values(array_unique($rights));
            // optional (clients from 0.13 on): EMPTY_TRASH beside WRITE; an older client sends no key
            $canEmptyTrash = $scopeGrantData['canEmptyTrash'] ?? false;
            if (!is_bool($canEmptyTrash)) {
                throw static::refuse(DriveReasonCodes::CONTEXT_INVALID, 'canEmptyTrash of a scope grant is true or false.');
            }
            $driveScopeGrant->canEmptyTrash = $canEmptyTrash;
            $driveCallClaims->scopeGrants->add($driveScopeGrant);
        }
        return $driveCallClaims;
    }

    protected static function findPublicKey(string $hostId, string $keyId): ?string
    {
        if (DriveTenantRegistryLoader::isMultiTenantMode()) {
            // the keys of the active tenant's host only (the variable is refused in multi-tenant mode)
            $activeTenant = DriveTenantContextService::instance()->requireActiveTenant();
            $publicKeyBase64 = DriveTenantRegistryLoader::getCurrentRegistry()->findContextPublicKey($activeTenant->id, $hostId, $keyId);
            $publicKey = $publicKeyBase64 === null ? false : base64_decode($publicKeyBase64, true);
            return $publicKey !== false && strlen($publicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $publicKey : null;
        }
        foreach (explode(',', (string)(Config::getEnv(self::ENV_NAME) ?: '')) as $rawEntry) {
            $parts = explode(':', trim($rawEntry), 3);
            if (count($parts) !== 3 || $parts[0] !== $hostId || preg_match(self::KEY_ID_PATTERN, $parts[1]) !== 1 || !hash_equals($parts[1], $keyId)) {
                continue;
            }
            $publicKey = base64_decode($parts[2], true);
            if ($publicKey !== false && strlen($publicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                return $publicKey;
            }
        }
        return null;
    }

    /** @return array{audience: string, maxLifetimeSeconds: int, clockSkewSeconds: int, registrationThresholdBytes: int} */
    public static function getSettings(): array
    {
        $contextSettings = DriveServerSettings::get('settings.contexts');
        return [
            'audience' => (string)($contextSettings['audience'] ?? 'clouddrive-service'),
            'maxLifetimeSeconds' => (int)($contextSettings['maxLifetimeSeconds'] ?? 60),
            'clockSkewSeconds' => (int)($contextSettings['clockSkewSeconds'] ?? 5),
            'registrationThresholdBytes' => (int)($contextSettings['registrationThresholdBytes'] ?? 6144),
        ];
    }

    protected static function refuse(string $reasonCode, string $message): DriveServiceUnauthorizedException
    {
        return DriveServiceUnauthorizedException::withReason($reasonCode, $message);
    }

    protected static function decodeBase64Url(string $encoded): string|false
    {
        return base64_decode(strtr($encoded, '-_', '+/'), true);
    }
}
