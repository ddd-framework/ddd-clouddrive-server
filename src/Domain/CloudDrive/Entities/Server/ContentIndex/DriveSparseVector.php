<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A sparse vector of a text: term ids (a hash of the folded word) and their weights; the engine applies the IDF.
 */
class DriveSparseVector extends ValueObject
{
    /** @var int[] */
    public array $indices = [];

    /** @var float[] */
    public array $values = [];

    public function isEmpty(): bool
    {
        return $this->indices === [];
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}
