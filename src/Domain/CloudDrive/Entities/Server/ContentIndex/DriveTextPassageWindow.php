<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * Where the passage of one chunk lies in the stored text object of its blob (`<storageKey>.index-text.json`): the bytes
 * of the JSON string part a search reads with one ranged GET instead of the text's start
 * ({@see DriveDocumentText::findPassageWindowsOfChunks()}). The window is the chunk's shown part (at most the passage's
 * characters) and {@see DriveDocumentText::PASSAGE_WORD_REACH_CHARACTERS} on each side, never beyond its page.
 */
class DriveTextPassageWindow extends ValueObject
{
    public int $chunkNumber = 0;

    /** @var int The first byte of the window in the stored JSON (inside the page's JSON string) */
    public int $byteStart = 0;

    /** @var int The bytes of the window in the stored JSON (escaped as stored) */
    public int $byteLength = 0;

    /** @var int The first character of the window in the joined text (pages joined by a form feed) */
    public int $textStart = 0;

    /** @var string The first 16 hex characters of the sha256 of the window's stored bytes: a text written again since does not match */
    public string $sha256 = '';

    /** @var int|null The 1-based line of the chunk's start in a text of one page; null for a text of several pages */
    public ?int $line = null;

    /** The window's text from its stored bytes, or null when they are not the window's (another length, another hash, no JSON string) */
    public function findWindowTextOfStoredBytes(string $storedBytes): ?string
    {
        if (strlen($storedBytes) !== $this->byteLength || static::buildSha256OfStoredBytes($storedBytes) !== $this->sha256) {
            return null;
        }
        $windowText = json_decode('"' . $storedBytes . '"', true);
        return is_string($windowText) ? $windowText : null;
    }

    /** {@see $sha256} of stored bytes */
    public static function buildSha256OfStoredBytes(string $storedBytes): string
    {
        return substr(hash('sha256', $storedBytes), 0, 16);
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->chunkNumber);
    }
}
