<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Archives;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNode;

/** E5: a file node of the selection and its unique path inside the archive, before its released blob is resolved */
class DriveArchiveNodeFile extends ValueObject
{
    public DriveNode $driveNode;

    public string $path = '';

    public static function create(DriveNode $driveNode, string $path): static
    {
        $driveArchiveNodeFile = new static();
        $driveArchiveNodeFile->driveNode = $driveNode;
        $driveArchiveNodeFile->path = $path;
        return $driveArchiveNodeFile;
    }
}
