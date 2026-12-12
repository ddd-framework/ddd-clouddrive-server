<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\ObjectStorage\FilesystemObjectStorage;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;
use DDD\Infrastructure\ObjectStorage\ObjectStorageByteRange;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Tests\CloudDriveServer\Support\FailingWriteStreamWrapper;
use PHPUnit\Framework\TestCase;

/**
 * Every temporary download of an object (ingest, picture facts, imports) goes through
 * {@see DriveBlobsService::copyObjectToFileUpTo()} (review finding): at most one byte past the checked size, even from
 * a store that ignores the range, and a write that does not take every byte throws instead of leaving a short file.
 */
class DriveBoundedObjectCopyTest extends TestCase
{
    protected string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/drive-bounded-copy-' . bin2hex(random_bytes(4));
        mkdir($this->directory . '/store', 0700, true);
    }

    protected function tearDown(): void
    {
        if (in_array(FailingWriteStreamWrapper::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(FailingWriteStreamWrapper::PROTOCOL);
        }
        exec('rm -rf ' . escapeshellarg($this->directory));
        parent::tearDown();
    }

    public function testTheCopyStopsOneBytePastTheCheckedSizeEvenWhenTheStoreIgnoresTheRange(): void
    {
        $rangeIgnoringStore = new class ($this->directory . '/store') extends FilesystemObjectStorage {
            public function readObjectChunks(string $key, ?ObjectStorageByteRange $byteRange = null, int $chunkBytes = self::DEFAULT_CHUNK_BYTES): ?iterable
            {
                return parent::readObjectChunks($key, null, 3);
            }
        };
        $rangeIgnoringStore->putObject('grown', str_repeat('x', 100));
        $filePath = $this->directory . '/copy';
        $this->assertSame(11, DriveBlobsService::copyObjectToFileUpTo($rangeIgnoringStore, 'grown', $filePath, 10));
        $this->assertSame(11, filesize($filePath));
        $this->assertSame(100, DriveBlobsService::copyObjectToFileUpTo($rangeIgnoringStore, 'grown', $filePath, 100), 'the exact size when nothing grew');
        $this->assertNull(DriveBlobsService::copyObjectToFileUpTo($rangeIgnoringStore, 'missing', $filePath, 10));
    }

    public function testAWriteThatDoesNotTakeEveryByteThrows(): void
    {
        $filesystemStore = new FilesystemObjectStorage($this->directory . '/store');
        $filesystemStore->putObject('object', str_repeat('y', 50));
        stream_wrapper_register(FailingWriteStreamWrapper::PROTOCOL, FailingWriteStreamWrapper::class);
        $this->expectException(InternalErrorException::class);
        DriveBlobsService::copyObjectToFileUpTo($filesystemStore, 'object', FailingWriteStreamWrapper::PROTOCOL . '://scratch', 50);
    }

    public function testAStoreWithoutRangedReadsIsRefusedInMultiTenantModeBeforeAByteIsRead(): void
    {
        // review finding: a custom store without StreamingObjectStorage wrote the whole object, unbounded by the scratch
        $wholeObjectOnlyStore = $this->createMock(ObjectStorage::class);
        $wholeObjectOnlyStore->expects($this->never())->method('saveObjectToFile');
        putenv(DriveTenantRegistryLoader::TENANTS_FILE_ENV_NAME . '=' . $this->directory . '/tenants.yaml');
        try {
            DriveBlobsService::copyObjectToFileUpTo($wholeObjectOnlyStore, 'object', $this->directory . '/copy', 10);
            $this->fail('refused');
        } catch (InternalErrorException $internalErrorException) {
            $this->assertStringContainsString('cannot read in ranges', $internalErrorException->getMessage());
        } finally {
            putenv(DriveTenantRegistryLoader::TENANTS_FILE_ENV_NAME);
        }
    }

    public function testAStoreWithoutRangedReadsStillCopiesWholeObjectsSingleTenant(): void
    {
        $wholeObjectOnlyStore = $this->createMock(ObjectStorage::class);
        $wholeObjectOnlyStore->expects($this->once())->method('saveObjectToFile')->willReturnCallback(static fn (string $key, string $filePath): bool => file_put_contents($filePath, str_repeat('z', 40)) === 40);
        $this->assertSame(40, DriveBlobsService::copyObjectToFileUpTo($wholeObjectOnlyStore, 'object', $this->directory . '/copy', 10), 'unchanged without tenants');
    }
}
