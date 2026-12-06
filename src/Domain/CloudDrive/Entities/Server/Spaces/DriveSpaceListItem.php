<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Spaces;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaceListItem as ClientDriveSpaceListItem;

/**
 * {@see ClientDriveSpaceListItem} with the caller's right to empty the space's trash. Declared here until the server
 * requires a client that carries it; the client hydrates it from its next release on.
 */
class DriveSpaceListItem extends ClientDriveSpaceListItem
{
    /**
     * @var bool The caller may empty the space's trash and purge its trashed entries (EMPTY_TRASH: the manage right, or
     *     the write right with a grant's `canEmptyTrash`)
     */
    public bool $canEmptyTrash = false;
}
