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

    /** Found in a passage of the file's text */
    public const string MATCHED_PART_PASSAGE = 'PASSAGE';

    /** Found by the file's facts: its name, path, description or tags ("matched by its description") */
    public const string MATCHED_PART_DESCRIPTION = 'DESCRIPTION';

    public int $driveNodeId = 0;

    public float $score = 0.0;

    public string $matchedBy = self::MATCHED_BY_NAME;

    public ?string $passage = null;

    public ?int $page = null;

    /** @var string|null Which part of the file the index found (`PASSAGE`, `DESCRIPTION`); null for a name hit */
    public ?string $matchedPart = null;

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->driveNodeId);
    }
}
