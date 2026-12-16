<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One hit's passage window to read from its blob's stored text, and what the read gave
 * ({@see \DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService::readPassageWindowsWithinDeadline()})
 */
class DriveTextPassageWindowRead extends ValueObject
{
    public int $driveNodeId = 0;

    public int $driveBlobId = 0;

    /** @var string The storage key of the blob (its stored text is `<storageKey>.index-text.json`) */
    public string $blobStorageKey = '';

    public DriveTextPassageWindow $passageWindow;

    /** @var bool The read ended before the deadline (with or without the window's text) */
    public bool $isReadInTime = false;

    /** @var string|null The window's text; null when not read in time, missing, or the stored bytes are no longer the window's */
    public ?string $windowText = null;

    public static function create(int $driveNodeId, int $driveBlobId, string $blobStorageKey, DriveTextPassageWindow $driveTextPassageWindow): static
    {
        $driveTextPassageWindowRead = new static();
        $driveTextPassageWindowRead->driveNodeId = $driveNodeId;
        $driveTextPassageWindowRead->driveBlobId = $driveBlobId;
        $driveTextPassageWindowRead->blobStorageKey = $blobStorageKey;
        $driveTextPassageWindowRead->passageWindow = $driveTextPassageWindow;
        return $driveTextPassageWindowRead;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->driveNodeId);
    }
}
