<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The passages of a text in their order; `$isCut` when the text had more than the cap per file.
 *
 * @property DriveTextChunk[] $elements
 * @method DriveTextChunk[] getElements()
 */
class DriveTextChunks extends ObjectSet
{
    public bool $isCut = false;
}
