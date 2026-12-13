<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\CloudDrive\Entities\Content\DriveContentGrant;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveArchiveToken;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveDeliveryToken;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveUploadToken;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveWorkingCopyToken;
use DDD\Modules\CloudDriveServer\Exceptions\DriveReasonCodes;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceBadRequestException;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\Service;

/**
 * The three token kinds of the service (docs/api.md 1.5): `<base64url payload>.<base64url mac>`, the mac an HMAC-SHA256
 * with a key derived per kind from `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` (no fallback to `APP_SECRET`: the service holds
 * its own key, at least 32 bytes). A token of one kind is never valid as another (the kind is part of the derived key).
 * Rotation: the variable is a comma list; the first secret signs, every listed one verifies (docs/operations.md).
 *
 * The byte routes are internal (bytes always pass the host's backend): every use carries the
 * host's service credential as well, and every token names the host it was issued to (`h`, the credential's host of
 * the issuing call); a token used with another host's credential is refused like a forged one. Delivery tokens
 * travel as `?token=` (the host's `X-Accel-Redirect` target carries nothing else); upload and working-copy tokens
 * only in the header `X-Drive-Token`. No token carries a list; a token longer than
 * `CloudDrive.Server.settings.tokens.maxTokenLength` is refused at issue (400 `TOKEN_TOO_LONG`), never cut.
 */
class DriveContentTokensService extends Service
{
    /** E4's path below the content prefix */
    public const string DELIVERY_PATH = '/deliveries';

    /** E4's path of the preview lane below the content prefix: nginx maps the lane from it (docs/api.md 1.7) */
    public const string PREVIEW_DELIVERY_PATH = '/deliveries/preview';

    public const string SECRET_ENV_NAME = 'CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS';

    public const int MIN_SECRET_BYTES = 32;

    public const string KIND_DELIVERY = 'delivery';

    public const string KIND_UPLOAD = 'upload';

    public const string KIND_WORKING_COPY = 'workingCopy';

    /** @var string A prepared ZIP archive (E6/E7): names only the archive row, never a list of files */
    public const string KIND_ARCHIVE = 'archive';

    /**
     * @var string The job queue's MAC key (docs/operations.md › Job queue): derived from the same secrets, so a
     * rotation of `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` rotates it too (`app:drive:queue:resign` re-signs the rows)
     */
    public const string KIND_QUEUE = 'queue';

    /** Context of the key derivation: `<prefix>:<kind>` */
    public const string KEY_CONTEXT_PREFIX = 'ddd-clouddrive-server-token-v1';

    /** Multi-tenant: the claim naming the token's tenant; a token of another tenant never verifies */
    public const string TENANT_CLAIM = 'tn';

    /** Multi-tenant: the platform secret file of the token secrets (a comma list during a rotation) */
    public const string PLATFORM_SECRET_FILE = 'token-signing-keys';

    /**
     * @throws DriveServiceBadRequestException TOKEN_TOO_LONG
     * @throws InternalErrorException without a secret
     */
    public function createDeliveryToken(DriveDeliveryToken $driveDeliveryToken): string
    {
        $tokenSettings = $this->getTokenSettings();
        if ($driveDeliveryToken->fileName !== null && mb_strlen($driveDeliveryToken->fileName) > (int)$tokenSettings['maxFileNameLength']) {
            throw DriveServiceBadRequestException::withReason(DriveReasonCodes::TOKEN_TOO_LONG, 'The file name is longer than the service accepts.');
        }
        return $this->sign(self::KIND_DELIVERY, [
            'n' => $driveDeliveryToken->driveNodeId,
            'v' => $driveDeliveryToken->driveFileVersionId,
            'b' => $driveDeliveryToken->driveBlobId,
            'f' => $driveDeliveryToken->fileName,
            't' => $driveDeliveryToken->contentType,
            'c' => $driveDeliveryToken->isOfficeRendition,
            'p' => $driveDeliveryToken->purpose,
            'k' => $driveDeliveryToken->principalKey,
            'o' => $driveDeliveryToken->onBehalfOfPrincipalKey,
            'u' => $driveDeliveryToken->audience,
            'e' => $driveDeliveryToken->expiresAt,
            ...($driveDeliveryToken->derivativeKind !== null ? ['d' => $driveDeliveryToken->derivativeKind, 'm' => $driveDeliveryToken->cacheUntil] : []),
            ...($driveDeliveryToken->isPreviewLane ? ['l' => true] : []),
        ]);
    }

    /**
     * The delivery token, or null for a forged, altered or malformed one, or one of another host. A genuine token
     * whose time is over is answered too (`isExpired()` true): the caller refuses it with `TOKEN_EXPIRED`.
     */
    public function readDeliveryToken(string $token): ?DriveDeliveryToken
    {
        $payload = $this->verify(self::KIND_DELIVERY, $token);
        if ($payload === null || !is_int($payload['e'] ?? null) || !is_string($payload['k'] ?? null)
            || !in_array($payload['p'] ?? null, DriveContentGrant::PEOPLE_PURPOSES, true)
        ) {
            return null;
        }
        $isOfBlob = is_int($payload['b'] ?? null);
        if (!$isOfBlob && (!is_int($payload['n'] ?? null) || !is_int($payload['v'] ?? null))) {
            return null;
        }
        $driveDeliveryToken = new DriveDeliveryToken();
        $driveDeliveryToken->driveNodeId = $isOfBlob ? null : $payload['n'];
        $driveDeliveryToken->driveFileVersionId = $isOfBlob ? null : $payload['v'];
        $driveDeliveryToken->driveBlobId = $isOfBlob ? $payload['b'] : null;
        $driveDeliveryToken->fileName = is_string($payload['f'] ?? null) ? $payload['f'] : null;
        $driveDeliveryToken->contentType = is_string($payload['t'] ?? null) ? $payload['t'] : null;
        $driveDeliveryToken->isOfficeRendition = ($payload['c'] ?? false) === true;
        $driveDeliveryToken->purpose = $payload['p'];
        $driveDeliveryToken->principalKey = $payload['k'];
        $driveDeliveryToken->onBehalfOfPrincipalKey = is_string($payload['o'] ?? null) ? $payload['o'] : null;
        $driveDeliveryToken->audience = is_string($payload['u'] ?? null) ? $payload['u'] : '';
        $driveDeliveryToken->hostId = is_string($payload['h'] ?? null) ? $payload['h'] : null;
        $driveDeliveryToken->expiresAt = $payload['e'];
        $driveDeliveryToken->derivativeKind = !$isOfBlob && is_string($payload['d'] ?? null) ? $payload['d'] : null;
        $driveDeliveryToken->cacheUntil = is_int($payload['m'] ?? null) ? $payload['m'] : null;
        $driveDeliveryToken->isPreviewLane = ($payload['l'] ?? false) === true;
        return $driveDeliveryToken;
    }

    /**
     * @throws DriveServiceBadRequestException
     * @throws InternalErrorException
     */
    public function createUploadToken(DriveUploadToken $driveUploadToken): string
    {
        return $this->sign(self::KIND_UPLOAD, [
            'b' => $driveUploadToken->driveBlobId,
            's' => $driveUploadToken->driveSpaceId,
            'k' => $driveUploadToken->principalKey,
            'z' => $driveUploadToken->sizeBytes,
            'p' => $driveUploadToken->partCount,
            'e' => $driveUploadToken->expiresAt,
        ]);
    }

    /** A valid, unexpired upload token; null otherwise */
    public function readUploadToken(string $token, ?int $now = null): ?DriveUploadToken
    {
        $payload = $this->verify(self::KIND_UPLOAD, $token);
        foreach (['b', 's', 'z', 'p', 'e'] as $intKey) {
            if (!is_int($payload[$intKey] ?? null)) {
                return null;
            }
        }
        $driveUploadToken = new DriveUploadToken();
        $driveUploadToken->driveBlobId = $payload['b'];
        $driveUploadToken->driveSpaceId = $payload['s'];
        $driveUploadToken->principalKey = is_string($payload['k'] ?? null) ? $payload['k'] : '';
        $driveUploadToken->sizeBytes = $payload['z'];
        $driveUploadToken->partCount = $payload['p'];
        $driveUploadToken->expiresAt = $payload['e'];
        $driveUploadToken->hostId = is_string($payload['h'] ?? null) ? $payload['h'] : null;
        return $driveUploadToken->isExpired($now) ? null : $driveUploadToken;
    }

    /**
     * @throws DriveServiceBadRequestException
     * @throws InternalErrorException
     */
    public function createWorkingCopyToken(DriveWorkingCopyToken $driveWorkingCopyToken): string
    {
        return $this->sign(self::KIND_WORKING_COPY, [
            'w' => $driveWorkingCopyToken->driveWorkingCopyId,
            's' => $driveWorkingCopyToken->driveSpaceId,
            'b' => $driveWorkingCopyToken->driveBlobId,
            'k' => $driveWorkingCopyToken->principalKey,
            'o' => array_values($driveWorkingCopyToken->operations),
            'e' => $driveWorkingCopyToken->expiresAt,
        ]);
    }

    /** A valid, unexpired working-copy token; null otherwise */
    public function readWorkingCopyToken(string $token, ?int $now = null): ?DriveWorkingCopyToken
    {
        $payload = $this->verify(self::KIND_WORKING_COPY, $token);
        if (!is_int($payload['w'] ?? null) || !is_int($payload['s'] ?? null) || !is_int($payload['b'] ?? null) || !is_int($payload['e'] ?? null) || !is_array($payload['o'] ?? null)) {
            return null;
        }
        $driveWorkingCopyToken = new DriveWorkingCopyToken();
        $driveWorkingCopyToken->driveWorkingCopyId = $payload['w'];
        $driveWorkingCopyToken->driveSpaceId = $payload['s'];
        $driveWorkingCopyToken->driveBlobId = $payload['b'];
        $driveWorkingCopyToken->principalKey = is_string($payload['k'] ?? null) ? $payload['k'] : '';
        $driveWorkingCopyToken->operations = array_values(array_intersect(
            $payload['o'],
            [DriveWorkingCopyToken::OPERATION_PUT_STAGED, DriveWorkingCopyToken::OPERATION_READ_RESTORE]
        ));
        $driveWorkingCopyToken->expiresAt = $payload['e'];
        $driveWorkingCopyToken->hostId = is_string($payload['h'] ?? null) ? $payload['h'] : null;
        return $driveWorkingCopyToken->isExpired($now) ? null : $driveWorkingCopyToken;
    }

    /**
     * @throws DriveServiceBadRequestException
     * @throws InternalErrorException
     */
    public function createArchiveToken(DriveArchiveToken $driveArchiveToken): string
    {
        return $this->sign(self::KIND_ARCHIVE, ['a' => $driveArchiveToken->driveArchiveId, 'e' => $driveArchiveToken->expiresAt]);
    }

    /**
     * The archive token, or null for a forged, altered or malformed one, or one of another host. An expired one is
     * answered too (`isExpired()` true): the caller refuses it with `TOKEN_EXPIRED`.
     */
    public function readArchiveToken(string $token): ?DriveArchiveToken
    {
        $payload = $this->verify(self::KIND_ARCHIVE, $token);
        if ($payload === null || !is_int($payload['a'] ?? null) || !is_int($payload['e'] ?? null)) {
            return null;
        }
        $driveArchiveToken = new DriveArchiveToken();
        $driveArchiveToken->driveArchiveId = $payload['a'];
        $driveArchiveToken->expiresAt = $payload['e'];
        $driveArchiveToken->hostId = is_string($payload['h'] ?? null) ? $payload['h'] : null;
        return $driveArchiveToken;
    }

    /**
     * The path of a delivery on the service (internal; the host proxies it by `X-Accel-Redirect` or streams it). A token
     * of the preview lane ({@see DriveDeliveryToken::$isPreviewLane}, `$isPreviewLane`) gets the lane's path
     * {@see PREVIEW_DELIVERY_PATH} (`/drive-content/deliveries/preview?token=`): nginx takes the lane from the path, the
     * host's `X-Accel-Redirect` keeps the path after `/drive-content`, so no header has to be forwarded.
     */
    public function buildDeliveryUrl(string $token, bool $isPreviewLane = false): string
    {
        return $this->getContentPathPrefix() . ($isPreviewLane ? self::PREVIEW_DELIVERY_PATH : self::DELIVERY_PATH) . '?token=' . rawurlencode($token);
    }

    public function getContentPathPrefix(): string
    {
        return rtrim((string)(DriveServerSettings::get('settings.transfer.contentPathPrefix') ?? '/drive-content'), '/');
    }

    /**
     * @param array<string, mixed> $payload
     * @throws DriveServiceBadRequestException
     * @throws InternalErrorException
     */
    protected function sign(string $kind, array $payload): string
    {
        $payload['h'] = static::getCallerHostId();
        $activeTenant = $this->getDriveTenantContextService()->getActiveTenantIfMultiTenant();
        if ($activeTenant !== null) {
            // multi-tenant: the token names its tenant and is signed with that tenant's key (docs/api.md 1.5)
            $payload[self::TENANT_CLAIM] = $activeTenant->id;
        }
        $encodedPayload = static::encodeBase64Url((string)json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $token = $encodedPayload . '.' . static::encodeBase64Url(hash_hmac('sha256', $encodedPayload, $this->getSigningKeys($kind)[0], true));
        if (strlen($token) > (int)$this->getTokenSettings()['maxTokenLength']) {
            throw DriveServiceBadRequestException::withReason(DriveReasonCodes::TOKEN_TOO_LONG, 'The token would be longer than the service accepts.');
        }
        return $token;
    }

    /**
     * The payload of a token of `$kind` with a genuine mac; null for anything else (expiry is the caller's check)
     *
     * @return array<string, mixed>|null
     */
    protected function verify(string $kind, string $token): ?array
    {
        if ($token === '' || strlen($token) > (int)$this->getTokenSettings()['maxTokenLength'] || substr_count($token, '.') !== 1) {
            return null;
        }
        [$encodedPayload, $mac] = explode('.', $token);
        try {
            $signingKeys = $this->getSigningKeys($kind);
        } catch (InternalErrorException) {
            return null;
        }
        $isGenuine = false;
        foreach ($signingKeys as $signingKey) {
            // every key is compared (no early exit): the time does not tell which secret matched
            $isGenuine = hash_equals(static::encodeBase64Url(hash_hmac('sha256', $encodedPayload, $signingKey, true)), $mac) || $isGenuine;
        }
        $isLegacyGenuine = false;
        foreach ($this->getLegacySigningKeysOfActiveTenant($kind) as $legacySigningKey) {
            $isLegacyGenuine = hash_equals(static::encodeBase64Url(hash_hmac('sha256', $encodedPayload, $legacySigningKey, true)), $mac) || $isLegacyGenuine;
        }
        if (!$isGenuine && !$isLegacyGenuine) {
            return null;
        }
        $decodedPayload = json_decode((string)static::decodeBase64Url($encodedPayload), true);
        if (!is_array($decodedPayload) || ($decodedPayload['h'] ?? null) !== static::getCallerHostId()) {
            return null;
        }
        $activeTenant = $this->getDriveTenantContextService()->getActiveTenantIfMultiTenant();
        if ($activeTenant !== null && (string)static::getCallerHostId() === '') {
            // multi-tenant: a token is bound to a host of the tenant; a caller without a host reads none (§3.3.4)
            return null;
        }
        if ($activeTenant !== null && $isGenuine && ($decodedPayload[self::TENANT_CLAIM] ?? null) !== $activeTenant->id) {
            // a tenant key verifies only a token that names the active tenant (I4)
            return null;
        }
        if ($activeTenant !== null && !$isGenuine && array_key_exists(self::TENANT_CLAIM, $decodedPayload)) {
            // a legacy key (before multi-tenant mode) never signed a token with a tenant
            return null;
        }
        return $decodedPayload;
    }

    /** The host of the running call's credential (null outside a request: commands, tests of the service alone) */
    public static function getCallerHostId(): ?string
    {
        return DriveCallContextService::instance()->getClaims()->hostId;
    }

    /**
     * The MAC keys of the job queue ({@see KIND_QUEUE}), one per listed secret, the signing one first.
     *
     * @return string[]
     * @throws InternalErrorException without a secret, or with one shorter than {@see MIN_SECRET_BYTES}
     */
    public function getQueueSigningKeys(): array
    {
        return $this->getSigningKeys(self::KIND_QUEUE);
    }

    /**
     * The keys of `$kind`, one per secret, the signing one first. Single-tenant: the secrets of
     * `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS`, key `HMAC(<prefix>:<kind>, secret)`. Multi-tenant: the platform's secret
     * file `token-signing-keys` (the variable is refused there), key `HMAC(<prefix>:<kind>:<tenant>, secret)` of the
     * active tenant; the queue kind takes the tenant's own `queue/signingKey`. Each secret is raw or base64 and holds
     * at least {@see MIN_SECRET_BYTES} bytes; a raw secret holds no comma.
     *
     * @return non-empty-list<string>
     * @throws InternalErrorException without a secret, or with one shorter than {@see MIN_SECRET_BYTES}
     */
    protected function getSigningKeys(string $kind): array
    {
        $driveTenantContextService = $this->getDriveTenantContextService();
        if (!$driveTenantContextService->isMultiTenantMode()) {
            return static::deriveSigningKeys(
                static::parseSecrets((string)(Config::getEnv(self::SECRET_ENV_NAME) ?: ''), self::SECRET_ENV_NAME),
                self::KEY_CONTEXT_PREFIX . ':' . $kind
            );
        }
        $activeTenant = $driveTenantContextService->requireActiveTenant();
        if ($kind === self::KIND_QUEUE) {
            return static::deriveSigningKeys(
                static::parseSecrets((string)$driveTenantContextService->findTenantSecretValue('queue/signingKey'), 'the tenant secret queue/signingKey'),
                self::KEY_CONTEXT_PREFIX . ':' . $kind . ':' . $activeTenant->id
            );
        }
        return static::deriveSigningKeys(
            static::parseSecrets((string)$driveTenantContextService->findPlatformSecretValue(self::PLATFORM_SECRET_FILE), 'the platform secret ' . self::PLATFORM_SECRET_FILE),
            self::KEY_CONTEXT_PREFIX . ':' . $kind . ':' . $activeTenant->id
        );
    }

    /**
     * Multi-tenant: the keys of the single-tenant derivation, accepted (never used to sign) for the active tenant until
     * its `legacyTokenKeysUntil` — the tokens a host still holds from before the move to multi-tenant mode.
     *
     * @return string[]
     */
    protected function getLegacySigningKeysOfActiveTenant(string $kind, ?int $now = null): array
    {
        $activeTenant = $this->getDriveTenantContextService()->getActiveTenantIfMultiTenant();
        if ($activeTenant === null || $kind === self::KIND_QUEUE || $activeTenant->legacyTokenKeysUntil === null || $activeTenant->legacyTokenKeysUntil < ($now ?? time())) {
            return [];
        }
        try {
            return static::deriveSigningKeys(
                static::parseSecrets((string)$this->getDriveTenantContextService()->findPlatformSecretValue(self::PLATFORM_SECRET_FILE), self::PLATFORM_SECRET_FILE),
                self::KEY_CONTEXT_PREFIX . ':' . $kind
            );
        } catch (InternalErrorException) {
            return [];
        }
    }

    /**
     * @return string[] the secrets of a comma list, each at least {@see MIN_SECRET_BYTES} bytes (raw or base64)
     * @throws InternalErrorException
     */
    protected static function parseSecrets(string $secretList, string $sourceName): array
    {
        $secrets = [];
        foreach (explode(',', $secretList) as $secret) {
            $secret = trim($secret);
            if ($secret === '') {
                continue;
            }
            $decodedSecret = base64_decode($secret, true);
            $secretBytes = $decodedSecret !== false && strlen($decodedSecret) >= self::MIN_SECRET_BYTES ? $decodedSecret : $secret;
            if (strlen($secretBytes) < self::MIN_SECRET_BYTES) {
                throw new InternalErrorException(sprintf('Every secret of %s needs at least %d bytes (base64 allowed); entry %d is shorter.', $sourceName, self::MIN_SECRET_BYTES, count($secrets) + 1));
            }
            $secrets[] = $secretBytes;
        }
        if ($secrets === []) {
            throw new InternalErrorException(sprintf('The drive service signs its tokens with %s: set it (at least %d bytes, base64 allowed; a comma list during a rotation). There is no fallback.', $sourceName, self::MIN_SECRET_BYTES));
        }
        return $secrets;
    }

    /**
     * @param string[] $secrets
     * @return non-empty-list<string>
     */
    protected static function deriveSigningKeys(array $secrets, string $keyContext): array
    {
        $signingKeys = [];
        foreach ($secrets as $secretBytes) {
            $signingKeys[] = hash_hmac('sha256', $keyContext, $secretBytes, true);
        }
        return $signingKeys;
    }

    protected function getDriveTenantContextService(): DriveTenantContextService
    {
        return DriveTenantContextService::instance();
    }

    /** @return array{maxTokenLength: int, maxFileNameLength: int} */
    protected function getTokenSettings(): array
    {
        $tokenSettings = DriveServerSettings::get('settings.tokens');
        return [
            'maxTokenLength' => (int)($tokenSettings['maxTokenLength'] ?? 4096),
            'maxFileNameLength' => (int)($tokenSettings['maxFileNameLength'] ?? 255),
        ];
    }

    protected static function encodeBase64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    protected static function decodeBase64Url(string $encoded): string|false
    {
        return base64_decode(strtr($encoded, '-_', '+/'), true);
    }
}
