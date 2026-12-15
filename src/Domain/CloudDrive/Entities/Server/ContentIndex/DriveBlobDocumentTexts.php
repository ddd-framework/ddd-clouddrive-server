<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The stored texts of several blobs, one per blob ({@see DriveBlobDocumentTexts::findTextOfBlob()}).
 *
 * @property DriveBlobDocumentText[] $elements
 * @method DriveBlobDocumentText[] getElements()
 * @method DriveBlobDocumentText|null getByUniqueKey(string $uniqueKey)
 */
class DriveBlobDocumentTexts extends ObjectSet
{
    /**
     * @var int[] The blobs whose stored text was not read in time ({@see \DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService::findTextsOfBlobsWithinDeadline()}):
     *     their text may exist, the read was stopped (a blob without a stored text is not listed)
     */
    public array $notReadInTimeBlobIds = [];

    /** Whether the stored text of the blob was not read in time ({@see $notReadInTimeBlobIds}) */
    public function isTextOfBlobNotReadInTime(int $driveBlobId): bool
    {
        return in_array($driveBlobId, $this->notReadInTimeBlobIds, true);
    }

    /** The stored text of the blob; null when none was read */
    public function findTextOfBlob(int $driveBlobId): ?DriveDocumentText
    {
        return $this->getByUniqueKey(DriveBlobDocumentText::uniqueKeyStatic((string)$driveBlobId))?->documentText;
    }
}
