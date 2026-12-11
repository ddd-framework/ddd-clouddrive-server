<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;

/**
 * The slot file with a write step that fails on demand (in memory only, the file itself stays writable): the `fwrite`
 * answers false, or writes only its first {@see $shortWriteBytes} bytes and then makes no progress; the flush or the
 * truncate answers false.
 */
class FailingWriteDriveAdmissionSlotFile extends DriveAdmissionSlotFile
{
    public const string FAILURE_NONE = 'NONE';

    public const string FAILURE_WRITE = 'WRITE';

    public const string FAILURE_SHORT_WRITE = 'SHORT_WRITE';

    public const string FAILURE_FLUSH = 'FLUSH';

    public const string FAILURE_TRUNCATE = 'TRUNCATE';

    public string $failure = self::FAILURE_NONE;

    /** The bytes a short write lets through before it stops making progress */
    public int $shortWriteBytes = 50;

    protected bool $isShortWriteSpent = false;

    protected function writeBytes(mixed $fileHandle, string $bytes): int|false
    {
        if ($this->failure === self::FAILURE_WRITE) {
            return false;
        }
        if ($this->failure === self::FAILURE_SHORT_WRITE) {
            if ($this->isShortWriteSpent) {
                return 0;
            }
            $this->isShortWriteSpent = true;
            return parent::writeBytes($fileHandle, substr($bytes, 0, $this->shortWriteBytes));
        }
        return parent::writeBytes($fileHandle, $bytes);
    }

    protected function flushBytes(mixed $fileHandle): bool
    {
        return $this->failure !== self::FAILURE_FLUSH && parent::flushBytes($fileHandle);
    }

    protected function truncateFile(mixed $fileHandle, int $length): bool
    {
        return $this->failure !== self::FAILURE_TRUNCATE && parent::truncateFile($fileHandle, $length);
    }

    public function failWith(string $failure): void
    {
        $this->failure = $failure;
        $this->isShortWriteSpent = false;
    }
}
