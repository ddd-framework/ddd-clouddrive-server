<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\WorkingCopies;

use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveWorkingCopyFile as ClientDriveWorkingCopyFile;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * A file of a working copy with the facts of its blob (docs/api.md 3.1; pending client change): the staged
 * blob's, else the one of `driveBlobId`. The runner reads the first scan state here instead of polling the blob.
 */
class DriveWorkingCopyFile extends ClientDriveWorkingCopyFile
{
    public ?string $blobState = null;

    public ?string $blobStateReasonCode = null;

    public ?DateTime $blobCreatedAt = null;
}
