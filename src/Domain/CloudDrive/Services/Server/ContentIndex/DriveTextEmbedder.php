<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\ContentIndex;

/**
 * Texts in, dense vectors out (setting `contentIndex.embedder.adapter`): an OpenAI-compatible endpoint
 * ({@see DriveOpenAiCompatibleTextEmbedder}: a model served in the cluster, or a provider) and a fake for the suite
 * ({@see DriveFakeTextEmbedder}). A failure throws {@see DriveContentIndexUnavailableException}.
 */
interface DriveTextEmbedder
{
    /**
     * One vector per text, in the order of the texts.
     *
     * @param string[] $texts
     * @return array<int, float[]> (a list of vectors: plain numbers, the engine's input)
     */
    public function embedTexts(array $texts, float $timeoutSeconds): array;

    /** Whether the texts leave the cluster (a provider): a place that may not leave it then gets no dense vector */
    public function isLeavingCluster(): bool;
}
