<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Tokens;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The working-copy token (docs/api.md 1.5): issued by I8 (inside each staged upload) and I14 (a restore grant), sent in
 * `X-Drive-Token` to I16-I19. It names one blob (`driveBlobId`): PUT_STAGED only a blob staged in an entry of this
 * copy, READ_RESTORE a blob staged in this copy or the blob of a version in its space (the use checks both).
 */
class DriveWorkingCopyToken extends ValueObject
{
    public const string OPERATION_PUT_STAGED = 'PUT_STAGED';

    public const string OPERATION_READ_RESTORE = 'READ_RESTORE';

    public int $driveWorkingCopyId = 0;

    public int $driveSpaceId = 0;

    /** @var int The one blob the token opens */
    public int $driveBlobId = 0;

    public string $principalKey = '';

    /** @var string|null The host deployment the token was issued to; only its credential may use it */
    public ?string $hostId = null;

    /** @var string[] PUT_STAGED, READ_RESTORE */
    public array $operations = [];

    public int $expiresAt = 0;

    public function isExpired(?int $now = null): bool
    {
        return $this->expiresAt <= ($now ?? time());
    }

    public function allows(string $operation): bool
    {
        return in_array($operation, $this->operations, true);
    }
}
