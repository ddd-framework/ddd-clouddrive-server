<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Archives;

use DDD\Infrastructure\Exceptions\NotFoundException;
use DDD\Infrastructure\ObjectStorage\StreamingObjectStorage;
use Generator;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\StreamWrapper;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * E7: the bytes of one stored object as a stream for one ZIP entry, read chunk by chunk from the store only when the
 * ZIP asks for them (never a local copy). Plumbing of one archive response, built with `new`.
 */
#[Exclude]
class DriveArchiveObjectChunkReader
{
    /** @var Generator|null The chunks of the object, opened on the first read */
    protected ?Generator $chunks = null;

    public function __construct(
        protected StreamingObjectStorage $streamingObjectStorage,
        protected string $storageKey,
        protected int $chunkBytes,
    ) {
    }

    /**
     * The stream of the object, the callback of `ZipStream::addFileFromCallback()`
     *
     * @return resource
     */
    public function openStream()
    {
        $pumpStream = new PumpStream($this->readNextChunk(...));
        return StreamWrapper::getResource($pumpStream);
    }

    /**
     * The next chunk of the object, false at its end; the source of the pump stream
     *
     * @throws NotFoundException when the store holds no object of the key
     */
    public function readNextChunk(): string|false
    {
        if ($this->chunks === null) {
            $readChunks = $this->streamingObjectStorage->readObjectChunks($this->storageKey, null, $this->chunkBytes);
            if ($readChunks === null) {
                throw new NotFoundException(sprintf('The store holds no object for "%s".', $this->storageKey));
            }
            $this->chunks = $this->iterateChunks($readChunks);
        } else {
            $this->chunks->next();
        }
        return $this->chunks->valid() ? (string)$this->chunks->current() : false;
    }

    /** The chunks of an iterable as a generator (an array or an iterator alike) */
    protected function iterateChunks(iterable $readChunks): Generator
    {
        yield from $readChunks;
    }
}
