<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\StoreProbes;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * @property DriveStoreProbeResult[] $elements
 * @method DriveStoreProbeResult[] getElements()
 */
class DriveStoreProbeResults extends ObjectSet
{
    public function hasMissingGuarantee(): bool
    {
        foreach ($this->getElements() as $driveStoreProbeResult) {
            if ($driveStoreProbeResult->isMissingGuarantee()) {
                return true;
            }
        }
        return false;
    }

    public function findResult(string $check): ?DriveStoreProbeResult
    {
        foreach ($this->getElements() as $driveStoreProbeResult) {
            if ($driveStoreProbeResult->check === $check) {
                return $driveStoreProbeResult;
            }
        }
        return null;
    }
}
