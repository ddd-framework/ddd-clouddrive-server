<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ObjectSet;

/**
 * The passage windows of a text's chunks by chunk number ({@see DriveDocumentText::findPassageWindowsOfChunks()});
 * empty when the stored bytes could not be laid out (then the points carry none and a search reads the text's start).
 *
 * @property DriveTextPassageWindow[] $elements
 * @method DriveTextPassageWindow[] getElements()
 * @method DriveTextPassageWindow|null getByUniqueKey(string $uniqueKey)
 */
class DriveTextPassageWindows extends ObjectSet
{
    public function findWindowOfChunk(int $chunkNumber): ?DriveTextPassageWindow
    {
        return $this->getByUniqueKey(DriveTextPassageWindow::uniqueKeyStatic((string)$chunkNumber));
    }
}
