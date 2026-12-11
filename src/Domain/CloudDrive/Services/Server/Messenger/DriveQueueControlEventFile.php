<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueControlEvent;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueControlEvents;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The control event file of one supervised consumer (`<scratchRoot>/<consumer id>.control-events`, beside its scratch
 * directory, never emptied with it): JSON lines of {@see DriveQueueControlEvent}, appended by the supervisor before
 * it restarts its child (a local write, no database), applied to the control store by the control agent and by the
 * next child before it counts deaths, removed only by a child that applied them all. Read and written under `flock`.
 */
#[Exclude]
class DriveQueueControlEventFile
{
    public const string FILE_SUFFIX = '.control-events';

    public function __construct(public readonly string $path)
    {
    }

    /** The file of a consumer's scratch directory (`<scratchRoot>/<consumer dir>` → `<scratchRoot>/<consumer dir>.control-events`) */
    public static function forScratchDirectory(string $scratchDirectory): static
    {
        return new static(rtrim($scratchDirectory, '/') . self::FILE_SUFFIX);
    }

    /** Appends an event and flushes it to the file; false when the file cannot be written */
    public function append(DriveQueueControlEvent $driveQueueControlEvent): bool
    {
        $fileHandle = @fopen($this->path, 'ab');
        if ($fileHandle === false) {
            return false;
        }
        try {
            @chmod($this->path, 0600);
            if (!flock($fileHandle, LOCK_EX)) {
                return false;
            }
            $line = $driveQueueControlEvent->toLine();
            $isWritten = fwrite($fileHandle, $line) === strlen($line) && fflush($fileHandle);
            flock($fileHandle, LOCK_UN);
            return $isWritten;
        } finally {
            fclose($fileHandle);
        }
    }

    /** The events in the file (none when there is no file) */
    public function readEvents(): DriveQueueControlEvents
    {
        $driveQueueControlEvents = new DriveQueueControlEvents();
        $fileHandle = is_file($this->path) ? @fopen($this->path, 'rb') : false;
        if ($fileHandle === false) {
            return $driveQueueControlEvents;
        }
        try {
            flock($fileHandle, LOCK_SH);
            while (($line = fgets($fileHandle)) !== false) {
                $driveQueueControlEvent = DriveQueueControlEvent::fromLine($line);
                if ($driveQueueControlEvent !== null) {
                    $driveQueueControlEvents->add($driveQueueControlEvent);
                }
            }
            flock($fileHandle, LOCK_UN);
        } finally {
            fclose($fileHandle);
        }
        return $driveQueueControlEvents;
    }

    /**
     * Removes the events that were applied (by uuid); an event appended in the meantime stays.
     *
     * @param string[] $appliedEventUuids
     */
    public function removeAppliedEvents(array $appliedEventUuids): void
    {
        $fileHandle = is_file($this->path) ? @fopen($this->path, 'r+b') : false;
        if ($fileHandle === false) {
            return;
        }
        try {
            if (!flock($fileHandle, LOCK_EX)) {
                return;
            }
            $remainingLines = '';
            while (($line = fgets($fileHandle)) !== false) {
                $driveQueueControlEvent = DriveQueueControlEvent::fromLine($line);
                if ($driveQueueControlEvent !== null && !in_array($driveQueueControlEvent->eventUuid, $appliedEventUuids, true)) {
                    $remainingLines .= $driveQueueControlEvent->toLine();
                }
            }
            ftruncate($fileHandle, 0);
            rewind($fileHandle);
            fwrite($fileHandle, $remainingLines);
            fflush($fileHandle);
            flock($fileHandle, LOCK_UN);
        } finally {
            fclose($fileHandle);
        }
    }
}
