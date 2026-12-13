<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveTextChunk;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveTextChunks;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Cuts a document's text into passages of about `characters`, overlapping by `overlapPercent`, never across a page
 * border, cut at a paragraph, sentence or word border where one lies near the end; each passage knows its page and its
 * place in the text (pages joined by {@see DriveDocumentText::PAGE_SEPARATOR}). At most `maxChunks`; the rest is not
 * indexed (`isCut`).
 */
#[Exclude]
class DriveTextChunker
{
    public static function chunkText(DriveDocumentText $driveDocumentText, int $characters, int $overlapPercent, int $maxChunks): DriveTextChunks
    {
        $driveTextChunks = new DriveTextChunks();
        $pageStart = 0;
        $chunkNumber = 0;
        $overlapCharacters = (int)floor($characters * $overlapPercent / 100);
        foreach ($driveDocumentText->pageTexts as $pageIndex => $pageText) {
            $pageLength = mb_strlen($pageText);
            $start = 0;
            while ($start < $pageLength) {
                // skip white space at the start of a passage
                while ($start < $pageLength && trim(mb_substr($pageText, $start, 1)) === '') {
                    $start++;
                }
                if ($start >= $pageLength) {
                    break;
                }
                $end = min($pageLength, $start + $characters);
                if ($end < $pageLength) {
                    $end = static::findBreak($pageText, $start, $end);
                }
                $text = trim(mb_substr($pageText, $start, $end - $start));
                if ($text !== '') {
                    if ($chunkNumber >= $maxChunks) {
                        $driveTextChunks->isCut = true;
                        return $driveTextChunks;
                    }
                    $driveTextChunk = new DriveTextChunk();
                    $driveTextChunk->chunkNumber = $chunkNumber++;
                    $driveTextChunk->page = $pageIndex + 1;
                    $driveTextChunk->textStart = $pageStart + $start;
                    $driveTextChunk->textLength = $end - $start;
                    $driveTextChunk->text = $text;
                    $driveTextChunks->add($driveTextChunk);
                }
                if ($end >= $pageLength) {
                    break;
                }
                $start = max($start + 1, $end - $overlapCharacters);
            }
            // the page and its separator
            $pageStart += $pageLength + 1;
        }
        return $driveTextChunks;
    }

    /** The end of a passage: the last paragraph, sentence or word border in its last fifth, else the hard end */
    protected static function findBreak(string $pageText, int $start, int $end): int
    {
        $window = mb_substr($pageText, $start, $end - $start);
        $minimum = (int)floor(mb_strlen($window) * 0.8);
        foreach (["\n\n", '. ', "\n", ' '] as $separator) {
            $position = mb_strrpos($window, $separator);
            if ($position !== false && $position >= $minimum) {
                return $start + $position + mb_strlen($separator);
            }
        }
        return $end;
    }
}
