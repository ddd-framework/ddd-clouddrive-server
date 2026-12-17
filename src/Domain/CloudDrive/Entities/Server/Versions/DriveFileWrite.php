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

    /**
     * @var int|null F5 only: the host copied the bytes from a connected drive whose provider checks files for malware
     *     itself, up to this many bytes (its adapter's declaration); the ingest decides whether that verdict stands for
     *     our scan ({@see \DDD\Domain\CloudDrive\Services\Server\DriveProviderMalwareScansService})
     */
    public ?int $providerMalwareScanMaxBytes = null;
}
