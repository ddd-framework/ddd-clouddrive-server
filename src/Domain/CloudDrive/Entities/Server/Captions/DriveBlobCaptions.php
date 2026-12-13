<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Captions;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * Machine captions by blob ({@see DriveBlobCaption::uniqueKey()}: the blob id)
 *
 * @method DriveBlobCaption[] getElements()
 * @method DriveBlobCaption|null first()
 */
class DriveBlobCaptions extends ObjectSet
{
    public function findCaptionOfBlob(int $driveBlobId): ?DriveBlobCaption
    {
        $driveBlobCaption = $this->getByUniqueKey(DriveBlobCaption::uniqueKeyStatic((string)$driveBlobId));
        return $driveBlobCaption instanceof DriveBlobCaption ? $driveBlobCaption : null;
    }
}
