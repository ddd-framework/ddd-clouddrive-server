<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

/**
 * A seekable stream (`drive-test-callback://`) over fixed bytes that calls a callable once, on its first read: a test
 * runs something "while the bytes arrive", e.g. the completion of an upload in the middle of a PUT.
 */
class CallbackOnReadStream
{
    public const string PROTOCOL = 'drive-test-callback';

    protected static string $nextContent = '';

    /** @var callable|null */
    protected static $nextCallback = null;

    /** @var resource|null set by PHP for every stream wrapper */
    public $context;

    protected string $content = '';

    protected int $position = 0;

    /** @var callable|null */
    protected $callback = null;

    /**
     * A stream over `$content` that calls `$onFirstRead` once before its first byte is read
     *
     * @return resource
     */
    public static function open(string $content, callable $onFirstRead): mixed
    {
        if (!in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, static::class);
        }
        static::$nextContent = $content;
        static::$nextCallback = $onFirstRead;
        return fopen(self::PROTOCOL . '://content', 'rb');
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->content = static::$nextContent;
        $this->callback = static::$nextCallback;
        static::$nextCallback = null;
        return true;
    }

    public function stream_read(int $count): string
    {
        if ($this->callback !== null) {
            $callback = $this->callback;
            $this->callback = null;
            $callback();
        }
        $bytes = substr($this->content, $this->position, $count);
        $this->position += strlen($bytes);
        return $bytes;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->content);
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        $target = match ($whence) {
            SEEK_CUR => $this->position + $offset,
            SEEK_END => strlen($this->content) + $offset,
            default => $offset,
        };
        if ($target < 0 || $target > strlen($this->content)) {
            return false;
        }
        $this->position = $target;
        return true;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['size' => strlen($this->content)];
    }
}
