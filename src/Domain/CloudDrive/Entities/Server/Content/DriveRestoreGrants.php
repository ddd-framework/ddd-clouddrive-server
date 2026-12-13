<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Content;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * I14B: the restore grants of several blobs of one working copy, one per blob (docs/api.md 3.1)
 *
 * @property DriveRestoreGrant[] $elements
 * @method DriveRestoreGrant[] getElements()
 * @method DriveRestoreGrant|null first()
 */
class DriveRestoreGrants extends ObjectSet
{
    /** The grant of a blob; null when the batch refused it */
    public function findByDriveBlobId(int $driveBlobId): ?DriveRestoreGrant
    {
        foreach ($this->getElements() as $driveRestoreGrant) {
            if ($driveRestoreGrant->driveBlobId === $driveBlobId) {
                return $driveRestoreGrant;
            }
        }
        return null;
    }
}
