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
    /** The stored text of the blob; null when none was read */
    public function findTextOfBlob(int $driveBlobId): ?DriveDocumentText
    {
        return $this->getByUniqueKey(DriveBlobDocumentText::uniqueKeyStatic((string)$driveBlobId))?->documentText;
    }
}
