<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Trash;

use DDD\Domain\CloudDrive\Entities\Trash\DriveTrashEntry as ClientDriveTrashEntry;
use ReflectionClass;
use ReflectionProperty;

/**
 * {@see ClientDriveTrashEntry} with the origins of a trashed file (C20). Declared here until the server requires a
 * client that carries them; the client hydrates them from its next release on.
 */
class DriveTrashEntry extends ClientDriveTrashEntry
{
    /**
     * @var string|null A trashed file's origin (`DriveNode::ORIGIN_*`), set by its first write; null for folders and
     *     for versions trashed on their own
     */
    public ?string $origin = null;

    /** @var string|null The origin of the version the trashed file shows; null for folders and versions */
    public ?string $currentVersionOrigin = null;

    /** The entry `$clientDriveTrashEntry` as this class: every public field of the client class copied */
    public static function fromClientEntry(ClientDriveTrashEntry $clientDriveTrashEntry): static
    {
        $driveTrashEntry = new static();
        foreach ((new ReflectionClass(ClientDriveTrashEntry::class))->getProperties(ReflectionProperty::IS_PUBLIC) as $reflectionProperty) {
            if ($reflectionProperty->isStatic() || $reflectionProperty->getDeclaringClass()->getName() !== ClientDriveTrashEntry::class
                || !$reflectionProperty->isInitialized($clientDriveTrashEntry)) {
                continue;
            }
            $propertyName = $reflectionProperty->getName();
            $driveTrashEntry->$propertyName = $clientDriveTrashEntry->$propertyName;
        }
        return $driveTrashEntry;
    }
}
