<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Queue;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The fields of a flat queue schema, keyed by name ({@see DriveQueueField::uniqueKey()}).
 *
 * @property DriveQueueField[] $elements
 * @method DriveQueueField[] getElements()
 * @method DriveQueueField|null getByUniqueKey(string $uniqueKey)
 */
class DriveQueueFields extends ObjectSet
{
    public static function fromFields(DriveQueueField ...$driveQueueFields): static
    {
        $fieldSet = new static();
        foreach ($driveQueueFields as $driveQueueField) {
            $fieldSet->add($driveQueueField);
        }
        return $fieldSet;
    }

    public function findFieldByName(string $name): ?DriveQueueField
    {
        return $this->getByUniqueKey(DriveQueueField::uniqueKeyStatic($name));
    }

    /** @return string[] the field names in declaration order */
    public function getFieldNames(): array
    {
        $fieldNames = [];
        foreach ($this->getElements() as $driveQueueField) {
            $fieldNames[] = $driveQueueField->name;
        }
        return $fieldNames;
    }
}
