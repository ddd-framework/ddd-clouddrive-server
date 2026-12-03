<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Archives;

use DDD\Infrastructure\ObjectStorage\StreamingObjectStorage;
use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use ZipStream\CompressionMethod;
use ZipStream\OperationMode;
use ZipStream\ZipStream;

/**
 * E7: writes the ZIP of a prepared archive: its entries stored (no compression), each file streamed from the store
 * ({@see DriveArchiveObjectChunkReader}), the list of what is left out last. A dry run gives the exact size before the
 * first byte ({@see calculateContentLength()}). Plumbing of one archive response, built with `new`.
 */
#[Exclude]
class DriveArchiveZipWriter
{
    public function __construct(
        protected DriveArchiveStreamEntries $driveArchiveStreamEntries,
        protected string $skippedListText,
        protected string $skippedListPath,
        protected StreamingObjectStorage $streamingObjectStorage,
        protected int $chunkBytes,
    ) {
    }

    /** The exact size of the ZIP: a dry run of the stored entries, without reading a byte */
    public function calculateContentLength(): int
    {
        $simulation = new ZipStream(operationMode: OperationMode::SIMULATE_STRICT, sendHttpHeaders: false, defaultCompressionMethod: CompressionMethod::STORE, defaultEnableZeroHeader: true, outputStream: fopen('php://memory', 'wb'));
        $this->addEntriesTo($simulation);
        return $simulation->finish();
    }

    /** Writes the ZIP to the output, the callback of the streamed response */
    public function writeArchive(): void
    {
        set_time_limit(0);
        // no flush of the output buffers in between: PHP's own buffer passes full chunks on (an ob_flush() would
        // also empty a caller's capturing buffer)
        $output = fopen('php://output', 'wb');
        $zipStream = new ZipStream(sendHttpHeaders: false, defaultCompressionMethod: CompressionMethod::STORE, defaultEnableZeroHeader: true, outputStream: $output, flushOutput: false);
        $this->addEntriesTo($zipStream);
        $zipStream->finish();
    }

    /** Adds the folders and files in their order, then the list of what is left out (when anything is) */
    public function addEntriesTo(ZipStream $zipStream): void
    {
        foreach ($this->driveArchiveStreamEntries->getElements() as $driveArchiveStreamEntry) {
            $driveArchiveEntry = $driveArchiveStreamEntry->driveArchiveEntry;
            $modifiedAt = $driveArchiveEntry->modifiedAt !== null ? (new DateTimeImmutable())->setTimestamp($driveArchiveEntry->modifiedAt) : null;
            if ($driveArchiveEntry->isFolder) {
                $zipStream->addDirectory(fileName: $driveArchiveEntry->path);
                continue;
            }
            $driveBlob = $driveArchiveStreamEntry->driveBlob;
            $driveArchiveObjectChunkReader = new DriveArchiveObjectChunkReader($this->streamingObjectStorage, (string)$driveBlob->storageKey, $this->chunkBytes);
            $zipStream->addFileFromCallback(
                fileName: $driveArchiveEntry->path,
                callback: $driveArchiveObjectChunkReader->openStream(...),
                compressionMethod: CompressionMethod::STORE,
                lastModificationDateTime: $modifiedAt,
                exactSize: (int)$driveBlob->sizeBytes,
            );
        }
        if ($this->skippedListText !== '') {
            $zipStream->addFileFromCallback(
                fileName: $this->skippedListPath,
                callback: $this->getSkippedListText(...),
                compressionMethod: CompressionMethod::STORE,
                exactSize: strlen($this->skippedListText),
            );
        }
    }

    /** The text of the list of what is left out, the callback of its entry */
    public function getSkippedListText(): string
    {
        return $this->skippedListText;
    }
}
