<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Tokens;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The upload token (docs/api.md 1.5): issued with a reservation (F1, F2, K9, K15, K17), valid `uploadUrlLifetimeSeconds`,
 * sent in `X-Drive-Token` to F3 / F4.
 */
class DriveUploadToken extends ValueObject
{
    public int $driveBlobId = 0;

    public int $driveSpaceId = 0;

    public string $principalKey = '';

    /** @var string|null The host deployment the token was issued to; only its credential may use it */
    public ?string $hostId = null;

    public int $sizeBytes = 0;

    /** @var int 0 = one single PUT */
    public int $partCount = 0;

    public int $expiresAt = 0;

    public function isExpired(?int $now = null): bool
    {
        return $this->expiresAt <= ($now ?? time());
    }
}
