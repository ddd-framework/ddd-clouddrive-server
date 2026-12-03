<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Tokens;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The archive token (docs/api.md E6/E7): names one prepared archive ({@see \DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchive}),
 * never its files (they stay in the archive row), 60 s, sent as `?token=` to the internal `GET /drive-content/archives`
 * with the issuing host's credential. An expired token answers 403 `TOKEN_EXPIRED`: the host asks E6 for a fresh one
 * per request.
 */
class DriveArchiveToken extends ValueObject
{
    public int $driveArchiveId = 0;

    /** @var string|null The host deployment the token was issued to; only its credential may use it */
    public ?string $hostId = null;

    public int $expiresAt = 0;

    /** @var string|null The token itself (E6's answer) */
    public ?string $token = null;

    /** @var string|null The service's internal byte path of the token (E6's answer) */
    public ?string $url = null;

    public function isExpired(?int $now = null): bool
    {
        return $this->expiresAt <= ($now ?? time());
    }
}
