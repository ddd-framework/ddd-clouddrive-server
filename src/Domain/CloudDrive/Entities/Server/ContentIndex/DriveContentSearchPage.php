<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One page of a content search: the accepted hits of the page in order, whether more follow, and whether the meaning
 * (dense) part answered or was skipped (and why).
 */
class DriveContentSearchPage extends ValueObject
{
    public DriveContentSearchHits $hits;

    public bool $hasMore = false;

    public bool $isMeaningSearchAvailable = false;

    /** @var bool The meaning part was skipped (the query vector did not come within the meaning deadline): words and name only */
    public bool $isMeaningSkipped = false;

    /** @var string|null Why ({@see DriveQueryEmbedding::SKIPPED_REASON_DEADLINE}, `EMBEDDER_UNAVAILABLE`) */
    public ?string $meaningSkippedReason = null;

    public function __construct()
    {
        $this->hits = new DriveContentSearchHits();
        parent::__construct();
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}
