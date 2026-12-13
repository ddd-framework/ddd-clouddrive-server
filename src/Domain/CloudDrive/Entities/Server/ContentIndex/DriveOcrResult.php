<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What OCR read of a PDF: the text of each page it read (index-aligned with {@see $pageNumbers}), its state
 * ({@see DriveDocumentText}::OCR_STATE_*) and whether a cap (pages, seconds) ended it early.
 */
class DriveOcrResult extends ValueObject
{
    public string $state = DriveDocumentText::OCR_STATE_EMPTY;

    /** @var int[] The 1-based pages read, in order */
    public array $pageNumbers = [];

    /** @var string[] The text of each read page, index-aligned with {@see $pageNumbers} */
    public array $pageTexts = [];

    /** @var bool A cap (pages or seconds) left pages unread */
    public bool $isCut = false;

    /** @var string[] The languages tesseract read with */
    public array $languages = [];

    public static function withState(string $state): static
    {
        $driveOcrResult = new static();
        $driveOcrResult->state = $state;
        return $driveOcrResult;
    }

    /** The text OCR read of a page; null when it did not read the page */
    public function findTextOfPage(int $page): ?string
    {
        $position = array_search($page, $this->pageNumbers, true);
        return $position === false ? null : $this->pageTexts[$position];
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}
