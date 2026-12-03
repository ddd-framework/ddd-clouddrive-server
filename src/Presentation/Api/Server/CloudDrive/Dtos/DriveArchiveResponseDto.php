<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Dtos;

use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveSkippedItems;
use DDD\Domain\CloudDrive\Entities\Server\Archives\DriveArchiveSummary;
use DDD\Infrastructure\Base\DateTime\DateTime;
use DDD\Presentation\Base\Dtos\RestResponseDto;
use DDD\Presentation\Base\OpenApi\Attributes\Parameter;

/** E5 / K18: the prepared archive (E6 asks for its delivery), what it holds and what it leaves out */
class DriveArchiveResponseDto extends RestResponseDto
{
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $driveArchiveId = 0;

    /** @var string The ZIP's name (`….zip`) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public string $fileName = '';

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $fileCount = 0;

    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $folderCount = 0;

    /** @var int The bytes of every file together (the ZIP is slightly larger) */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public int $totalBytes = 0;

    /** @var DateTime|null No delivery after this */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public ?DateTime $expiresAt = null;

    /** @var DriveArchiveSkippedItems Selected files the ZIP leaves out (`path`, `reasonCode`, `reason`); also listed inside it */
    #[Parameter(in: Parameter::RESPONSE, required: true)]
    public DriveArchiveSkippedItems $skippedItems;

    public static function ofSummary(DriveArchiveSummary $driveArchiveSummary): static
    {
        $responseDto = new static();
        $responseDto->driveArchiveId = $driveArchiveSummary->driveArchiveId;
        $responseDto->fileName = $driveArchiveSummary->fileName;
        $responseDto->fileCount = $driveArchiveSummary->fileCount;
        $responseDto->folderCount = $driveArchiveSummary->folderCount;
        $responseDto->totalBytes = $driveArchiveSummary->totalBytes;
        $responseDto->expiresAt = $driveArchiveSummary->expiresAt;
        $responseDto->skippedItems = $driveArchiveSummary->skippedItems;
        return $responseDto;
    }
}
