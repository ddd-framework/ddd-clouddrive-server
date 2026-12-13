<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveFakeTextEmbedder;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveTextEmbedder;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The fake embedder that can be down: while {@see $isDown} every call answers EMBEDDER_UNAVAILABLE (an outage) */
#[Exclude]
class OutageDriveTextEmbedder extends DriveFakeTextEmbedder implements DriveTextEmbedder
{
    public bool $isDown = false;

    public function embedTexts(array $texts, float $timeoutSeconds): array
    {
        if ($this->isDown) {
            throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE, 'the test embedder is down');
        }
        return parent::embedTexts($texts, $timeoutSeconds);
    }
}
