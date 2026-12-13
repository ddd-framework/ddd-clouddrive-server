<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveTextEmbedder;

/**
 * An embedder of the unit suite that times out for every batch larger than `$largestBatchAnswered` (a slow CPU-only
 * embedder) or fails without a timeout when `$isFailingWithoutTimeout`; records the size and timeout of every call.
 */
class ScriptedTimeoutDriveTextEmbedder implements DriveTextEmbedder
{
    /** @var int[] the number of texts of each call, in order */
    public array $batchSizes = [];

    /** @var float[] the timeout of each call, in order */
    public array $timeouts = [];

    public function __construct(public int $largestBatchAnswered, public bool $isFailingWithoutTimeout = false)
    {
    }

    public function embedTexts(array $texts, float $timeoutSeconds): array
    {
        $this->batchSizes[] = count($texts);
        $this->timeouts[] = $timeoutSeconds;
        if ($this->isFailingWithoutTimeout) {
            throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE, 'the embedder answered 500');
        }
        if (count($texts) > $this->largestBatchAnswered) {
            throw DriveContentIndexUnavailableException::withTimeoutReason(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE, 'timed out after ' . (int)($timeoutSeconds * 1000) . ' ms');
        }
        $vectors = [];
        foreach ($texts as $text) {
            $vectors[] = [(float)strlen((string)$text), 1.0];
        }
        return $vectors;
    }

    public function isLeavingCluster(): bool
    {
        return false;
    }
}
