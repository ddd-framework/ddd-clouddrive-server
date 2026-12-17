<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Presentation\Api\Admin\CloudDrive\Dtos\DriveUploadCompleteRequestDto as ClientDriveUploadCompleteRequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/**
 * F5: the client's request with the write fields, a folder path instead of an id, the expiry of a file of a
 * system folder and how long to wait for the scan (pending client change)
 */
class DriveUploadCompleteRequestDto extends ClientDriveUploadCompleteRequestDto
{
    /** @var string|null A folder path of the blob's space, created when missing (instead of `folderNodeId`) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $folderPath = null;

    /** @var array<string, mixed>|null {@see \DDD\Domain\CloudDrive\Entities\Server\Versions\DriveFileWriteFields} */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?array $fileWrite = null;

    /** @var string|null ISO 8601: the maintenance deletes the file then */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $expiresAt = null;

    /**
     * @var int|null Above 0: the scan runs inside the call (at most 60 s) and the answer shows the released file;
     * multi-tenant the call waits for its scan job, at most 10 s, and shows the state reached
     */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $scanWaitSeconds = null;

    /**
     * @var int|null A copy from a connected drive whose provider checks files for malware itself, up to this many bytes
     *     (the provider adapter's declaration): the ingest releases the file on the provider's verdict instead of our
     *     scan when the stored object is at most this size (and at most 100 MiB) and no archive; else our scan runs.
     *     Needs `fileWrite.origin` IMPORT and `fileWrite.importProvider` (400 `PROVIDER_SCAN_CLAIM_INVALID`)
     */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?int $providerMalwareScanMaxBytes = null;
}
