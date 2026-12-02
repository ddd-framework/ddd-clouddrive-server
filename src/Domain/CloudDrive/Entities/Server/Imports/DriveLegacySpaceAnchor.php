<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Imports;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What the host knows about one space of a 0.9 export: the key, the scope keys and the owner the space gets in the
 * service (docs/operations.md › Import of a 0.9 drive). A space without an anchor keeps no key and no scope key (only
 * callers with unrestricted rights reach it) and its owner comes from the 0.9 column `accountId`.
 */
class DriveLegacySpaceAnchor extends ValueObject
{
    /** The id of the space in the export (kept in the service) */
    public int $driveSpaceId = 0;

    /** The space key in the service (unique, 1-191 characters); null = none */
    public ?string $spaceKey = null;

    /** @var string[] The scope keys of the space (DriveSpaceScopeKeysService::normalizeScopeKeys()) */
    public array $scopeKeys = [];

    /** The owner in the service; null = from the 0.9 `accountId` with the export's account prefix */
    public ?string $ownerPrincipalKey = null;

    /**
     * @param string[] $scopeKeys
     */
    public static function create(int $driveSpaceId, ?string $spaceKey, array $scopeKeys, ?string $ownerPrincipalKey): static
    {
        $driveLegacySpaceAnchor = new static();
        $driveLegacySpaceAnchor->driveSpaceId = $driveSpaceId;
        $driveLegacySpaceAnchor->spaceKey = $spaceKey;
        $driveLegacySpaceAnchor->scopeKeys = array_values($scopeKeys);
        $driveLegacySpaceAnchor->ownerPrincipalKey = $ownerPrincipalKey;
        return $driveLegacySpaceAnchor;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->driveSpaceId);
    }
}
