<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * The query vector of a content search, or why the meaning part was skipped: the embedder did not answer within the
 * meaning deadline (`DEADLINE`, also for a query whose vector timed out moments ago) or failed (`EMBEDDER_UNAVAILABLE`).
 * Without an embedder neither is set (no meaning search, nothing skipped).
 */
class DriveQueryEmbedding extends ValueObject
{
    public const string SKIPPED_REASON_DEADLINE = 'DEADLINE';

    public const string SKIPPED_REASON_EMBEDDER_UNAVAILABLE = 'EMBEDDER_UNAVAILABLE';

    /**
     * The content search did not answer (the index failed or passed its time): the answer is by name only and says so
     * (`meaningSkippedReason`, `skippedStages` CONTENT; 3.15.2: such an answer had no reason)
     */
    public const string SKIPPED_REASON_INDEX_UNAVAILABLE = 'INDEX_UNAVAILABLE';

    /** @var float[]|null The query's dense vector */
    public ?array $vector = null;

    public ?string $skippedReason = null;

    public static function withVector(array $vector): static
    {
        $driveQueryEmbedding = new static();
        $driveQueryEmbedding->vector = array_values(array_map('floatval', $vector));
        return $driveQueryEmbedding;
    }

    public static function skipped(string $skippedReason): static
    {
        $driveQueryEmbedding = new static();
        $driveQueryEmbedding->skippedReason = $skippedReason;
        return $driveQueryEmbedding;
    }

    public function isSkipped(): bool
    {
        return $this->skippedReason !== null;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}
