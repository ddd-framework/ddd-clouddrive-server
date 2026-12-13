<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Captions;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * A picture the host may caption (K19): a live file whose current version is a released picture with a READY TILE and
 * no description; its caption when it has one (a re-run replaces it)
 */
class DriveCaptionCandidate extends ValueObject
{
    public int $driveNodeId = 0;

    public int $driveSpaceId = 0;

    /** @var int The current version: the host reads its TILE or PREVIEW through E3 with this version */
    public int $driveFileVersionId = 0;

    /** @var int The blob the caption is written for (K20 refuses another one) */
    public int $driveBlobId = 0;

    /** @var string The file's name (foreign: shown as text) */
    public string $name = '';

    /** @var string|null The measured type of the blob */
    public ?string $contentType = null;

    /** @var bool The PREVIEW (2048 px) is READY too */
    public bool $hasPreview = false;

    /** @var DriveBlobCaption|null The caption it has; null when none */
    public ?DriveBlobCaption $caption = null;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->driveNodeId);
    }
}
