<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\StoreProbes;

use DDD\Domain\Base\Entities\ValueObject;

/** What a versioned bucket keeps below a key prefix: old versions and delete markers, or why it could not be listed */
class DriveStoreVersionCount extends ValueObject
{
    public int $oldVersions = 0;

    public int $deleteMarkers = 0;

    /** @var string|null Why ListObjectVersions failed (status and code, never a credential); null: listed */
    public ?string $listingProblem = null;

    public static function create(int $oldVersions, int $deleteMarkers, ?string $listingProblem = null): static
    {
        $driveStoreVersionCount = new static();
        $driveStoreVersionCount->oldVersions = $oldVersions;
        $driveStoreVersionCount->deleteMarkers = $deleteMarkers;
        $driveStoreVersionCount->listingProblem = $listingProblem;
        return $driveStoreVersionCount;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->oldVersions . ':' . $this->deleteMarkers . ':' . ($this->listingProblem ?? ''));
    }
}
