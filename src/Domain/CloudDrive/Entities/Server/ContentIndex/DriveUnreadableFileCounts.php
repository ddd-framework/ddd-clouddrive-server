<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The files of a search's place whose content the index cannot read yet, split by why: scanned PDFs that OCR did not
 * read, pictures without description, tags or machine caption (the answer's `unreadableFiles` of a client that
 * declares it, the sum as `unreadableFileCount`).
 */
class DriveUnreadableFileCounts extends ValueObject
{
    public int $scannedPdfCount = 0;

    public int $pictureWithoutDescriptionCount = 0;

    public static function create(int $scannedPdfCount, int $pictureWithoutDescriptionCount): static
    {
        $driveUnreadableFileCounts = new static();
        $driveUnreadableFileCounts->scannedPdfCount = max(0, $scannedPdfCount);
        $driveUnreadableFileCounts->pictureWithoutDescriptionCount = max(0, $pictureWithoutDescriptionCount);
        return $driveUnreadableFileCounts;
    }

    public function getTotalCount(): int
    {
        return $this->scannedPdfCount + $this->pictureWithoutDescriptionCount;
    }

    /** The client's answer object (`DriveSearchUnreadableFiles`) when the installed client declares it, else null */
    public function toAnswerObject(): ?object
    {
        $answerClass = 'DDD\\Domain\\CloudDrive\\Entities\\Nodes\\DriveSearchUnreadableFiles';
        return class_exists($answerClass) ? $answerClass::create($this->scannedPdfCount, $this->pictureWithoutDescriptionCount) : null;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}
