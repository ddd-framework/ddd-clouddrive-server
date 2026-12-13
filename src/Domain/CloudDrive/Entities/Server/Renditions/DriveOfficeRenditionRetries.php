<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Renditions;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The blobs of `app:drive:renditions:retry-failed` by blob id ({@see DriveOfficeRenditionRetry::uniqueKey()})
 *
 * @method DriveOfficeRenditionRetry[] getElements()
 * @method DriveOfficeRenditionRetry|null first()
 */
class DriveOfficeRenditionRetries extends ObjectSet
{
}
