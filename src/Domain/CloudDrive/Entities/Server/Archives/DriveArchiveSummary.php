<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Archives;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * The answer of E5 and K18: the prepared archive's id (E6 asks for its delivery), its name, what it holds and what it
 * leaves out
 */
class DriveArchiveSummary extends ValueObject
{
    public int $driveArchiveId = 0;

    public string $fileName = '';

    public int $fileCount = 0;

    public int $folderCount = 0;

    /** @var int The bytes of every file together */
    public int $totalBytes = 0;

    public ?DateTime $expiresAt = null;

    /** @var DriveArchiveSkippedItems What the archive leaves out (also listed in a text file inside it) */
    public DriveArchiveSkippedItems $skippedItems;

    public static function ofArchive(DriveArchive $driveArchive, DriveArchiveSkippedItems $skippedItems): static
    {
        $driveArchiveSummary = new static();
        $driveArchiveSummary->driveArchiveId = (int)$driveArchive->id;
        $driveArchiveSummary->fileName = (string)$driveArchive->fileName;
        $driveArchiveSummary->fileCount = (int)$driveArchive->fileCount;
        $driveArchiveSummary->folderCount = (int)$driveArchive->folderCount;
        $driveArchiveSummary->totalBytes = (int)$driveArchive->totalBytes;
        $driveArchiveSummary->expiresAt = $driveArchive->expiresAt;
        $driveArchiveSummary->skippedItems = $skippedItems;
        return $driveArchiveSummary;
    }
}
