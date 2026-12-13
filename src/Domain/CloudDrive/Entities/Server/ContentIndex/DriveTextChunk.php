<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One passage of a document's text: its number, page, place in the text and the text itself.
 */
class DriveTextChunk extends ValueObject
{
    public int $chunkNumber = 0;

    public int $page = 1;

    /** @var int Characters before the passage in the text (pages joined by a form feed) */
    public int $textStart = 0;

    public int $textLength = 0;

    public string $text = '';

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->chunkNumber);
    }
}
