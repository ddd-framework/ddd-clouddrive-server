<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A store whose every stored-text read takes `$readDelayMicroseconds` (a slow or throttled bucket, the field's 28 s
 * passages): each read waits, then reads one text (or one passage window) as the service does, one after another
 */
#[Exclude]
class SlowTextReadsDriveDocumentTextService extends DriveDocumentTextService
{
    public int $readCount = 0;

    /** @var int The passage windows read (3.20.0), counted in {@see $readCount} too */
    public int $windowReadCount = 0;

    public function __construct(public int $readDelayMicroseconds)
    {
    }

    protected function readTextObjectsWithinDeadline(ObjectStorage $objectStorage, array $textKeys, int $deadlineAtNanoseconds, int $maxBytes): array
    {
        $storedBytesByKey = [];
        foreach ($textKeys as $textKey) {
            if (hrtime(true) >= $deadlineAtNanoseconds) {
                break;
            }
            usleep($this->readDelayMicroseconds);
            $this->readCount++;
            foreach (parent::readTextObjectsWithinDeadline($objectStorage, [$textKey], PHP_INT_MAX, $maxBytes) as $readKey => $storedBytes) {
                if (hrtime(true) <= $deadlineAtNanoseconds) {
                    $storedBytesByKey[$readKey] = $storedBytes;
                }
            }
        }
        return $storedBytesByKey;
    }

    protected function readTextObjectRangesWithinDeadlines(ObjectStorage $objectStorage, array $textKeysByReadId, array $byteStartsByReadId, array $byteLengthsByReadId, array $deadlinesByReadId): array
    {
        $storedBytesByReadId = [];
        foreach ($textKeysByReadId as $readId => $textKey) {
            if (hrtime(true) >= (int)$deadlinesByReadId[$readId]) {
                continue;
            }
            usleep($this->readDelayMicroseconds);
            $this->readCount++;
            if (str_starts_with((string)$readId, self::WINDOW_READ_ID_PREFIX)) {
                $this->windowReadCount++;
            }
            foreach (parent::readTextObjectRangesWithinDeadlines($objectStorage, [$readId => $textKey], $byteStartsByReadId, $byteLengthsByReadId, [$readId => PHP_INT_MAX]) as $doneReadId => $storedBytes) {
                if (hrtime(true) <= (int)$deadlinesByReadId[$readId]) {
                    $storedBytesByReadId[$doneReadId] = $storedBytes;
                }
            }
        }
        return $storedBytesByReadId;
    }
}
