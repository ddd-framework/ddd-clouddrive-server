<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The creators of a scope (C18), most nodes first
 *
 * @property DriveUploader[] $elements
 * @method DriveUploader[] getElements()
 * @method DriveUploader|null getByUniqueKey(string $uniqueKey)
 */
class DriveUploaders extends ObjectSet
{
}
