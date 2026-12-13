<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One file or folder a content search found, accepted by PostgreSQL: its node, how it matched and, for a passage of its
 * text, the passage (foreign text: shown as text, never interpreted) and its page.
 */
class DriveContentSearchHit extends ValueObject
{
    public const string MATCHED_BY_MEANING = 'MEANING';

    public const string MATCHED_BY_WORDS = 'WORDS';

    public const string MATCHED_BY_NAME = 'NAME';

    public int $driveNodeId = 0;

    public float $score = 0.0;

    public string $matchedBy = self::MATCHED_BY_NAME;

    public ?string $passage = null;

    public ?int $page = null;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->driveNodeId);
    }
}
