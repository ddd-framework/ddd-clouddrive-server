<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\ContentIndex;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The embedder `fake` of the suite: a deterministic vector from the folded words of a text (each word adds to a few
 * dimensions picked by its hash), so texts that share words are near; no network, no model. Never for production.
 */
#[Exclude]
class DriveFakeTextEmbedder implements DriveTextEmbedder
{
    public function __construct(protected int $dimensions = 64)
    {
    }

    public function embedTexts(array $texts, float $timeoutSeconds): array
    {
        $vectors = [];
        foreach ($texts as $text) {
            $vector = array_fill(0, $this->dimensions, 0.0);
            foreach (DriveSparseTextEncoder::tokenize((string)$text) as $token) {
                $hash = crc32($token);
                $vector[$hash % $this->dimensions] += 1.0;
                $vector[($hash >> 8) % $this->dimensions] += 0.5;
            }
            $vectors[] = DriveOpenAiCompatibleTextEmbedder::normaliseVector($vector);
        }
        return $vectors;
    }

    public function isLeavingCluster(): bool
    {
        return false;
    }
}
