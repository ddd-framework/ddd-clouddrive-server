<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/** The stored text of one blob, as read for a page of search hits */
class DriveBlobDocumentText extends ValueObject
{
    public int $driveBlobId;

    public DriveDocumentText $documentText;

    public static function create(int $driveBlobId, DriveDocumentText $driveDocumentText): static
    {
        $driveBlobDocumentText = new static();
        $driveBlobDocumentText->driveBlobId = $driveBlobId;
        $driveBlobDocumentText->documentText = $driveDocumentText;
        return $driveBlobDocumentText;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->driveBlobId);
    }
}
