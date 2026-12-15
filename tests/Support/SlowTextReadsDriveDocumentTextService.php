<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A store whose every stored-text read takes `$readDelayMicroseconds` (a slow or throttled bucket, the field's 28 s
 * passages): each read waits, then reads one text as the service does
 */
#[Exclude]
class SlowTextReadsDriveDocumentTextService extends DriveDocumentTextService
{
    public int $readCount = 0;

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
}
