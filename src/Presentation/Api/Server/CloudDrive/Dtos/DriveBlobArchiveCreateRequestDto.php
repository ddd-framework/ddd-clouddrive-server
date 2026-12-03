<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveBlobEntries;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveSkippedItems;
use DDD\Presentation\Base\Dtos\RequestDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** K18: released blobs of a space, each with its path, as one ZIP (a connected drive's selection the host resolved) */
class DriveBlobArchiveCreateRequestDto extends RequestDto
{
    #[Parameter(in: Parameter::PATH, required: true)]
    public int $driveSpaceId;

    /** @var DriveArchiveBlobEntries The blobs and their paths inside the ZIP */
    #[Parameter(in: Parameter::BODY, required: true)]
    public DriveArchiveBlobEntries $entries;

    /** @var DriveArchiveSkippedItems|null What the host left out itself (`path`, `reasonCode`, `reason`); listed in the ZIP */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?DriveArchiveSkippedItems $skippedItems = null;

    /** @var string|null The ZIP's name (`.zip` is added) */
    #[Parameter(in: Parameter::BODY, required: false)]
    public ?string $fileName = null;
}
