<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Versions;

use DDD\Domain\CloudDrive\Entities\Versions\DriveFileWrite as ClientDriveFileWrite;

/**
 * {@see ClientDriveFileWrite} inside the service: author and on-behalf as principal keys (always from the call context,
 * never from a request body, docs/api.md 3.1 `DriveFileWriteFields`), and `isBulk` (the ingest goes to
 * `drive_ingest_bulk`, docs/api.md F5). The account ids of the client class stay unused.
 */
class DriveFileWrite extends ClientDriveFileWrite
{
    public ?string $authorPrincipalKey = null;

    public ?string $onBehalfOfPrincipalKey = null;

    /** @var bool The ingest of the written version is a bulk ingest (`drive_ingest_bulk`) */
    public bool $isBulk = false;
}
