<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveFakeTextEmbedder;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveTextEmbedder;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The fake embedder, keeping every text it was asked to embed (what an index run costs on a real embedder) */
#[Exclude]
class CountingDriveTextEmbedder extends DriveFakeTextEmbedder implements DriveTextEmbedder
{
    /** @var string[] Every text embedded, in order */
    public array $embeddedTexts = [];

    public function embedTexts(array $texts, float $timeoutSeconds): array
    {
        foreach ($texts as $text) {
            $this->embeddedTexts[] = (string)$text;
        }
        return parent::embedTexts($texts, $timeoutSeconds);
    }
}
