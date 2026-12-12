<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

/** A stream wrapper (`drive-full-disk://`) that takes one byte and then none: a disk that fills up mid-write */
class FailingWriteStreamWrapper
{
    public const string PROTOCOL = 'drive-full-disk';

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    protected int $writtenBytes = 0;

    public function stream_write(string $data): int
    {
        if ($this->writtenBytes > 0) {
            return 0;
        }
        $this->writtenBytes = min(1, strlen($data));
        return $this->writtenBytes;
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
    }

    public function url_stat(string $path, int $flags): array|false
    {
        return false;
    }
}
