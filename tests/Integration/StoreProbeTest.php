<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use AsyncAws\S3\S3Client;
use DDD\Domain\CloudDrive\Entities\Server\StoreProbes\DriveStoreProbeResult;
use DDD\Domain\CloudDrive\Entities\Server\StoreProbes\DriveStoreProbeResults;
use DDD\Domain\CloudDrive\Services\Server\DriveStoreProbeService;
use DDD\Infrastructure\ObjectStorage\FilesystemObjectStorage;
use DDD\Infrastructure\ObjectStorage\ObjectStorageSettings;
use DDD\Infrastructure\ObjectStorage\S3CompatibleObjectStorage;
use DDD\Infrastructure\Services\DDDService;
use DDD\Symfony\Commands\CloudDrive\DriveStoreProbe;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:drive:store-probe` (docs/operations.md › Store probe): against the filesystem store of the test environment, a
 * store that ignores conditions (a double), and an S3 store (SeaweedFS of tests/Integration/docker-compose.yml,
 * profile `store`, with DDD_CLOUDDRIVE_SERVER_TEST_S3=1).
 */
class StoreProbeTest extends TestCase
{
    public const string S3_ACCESS_KEY = 'ddd-clouddrive-test';

    public const string S3_SECRET_KEY = 'ddd-clouddrive-test-secret';

    protected function setUp(): void
    {
        ServerTestEnvironment::apply();
    }

    public function testTheFilesystemStorePassesAndLeavesNothing(): void
    {
        $commandTester = new CommandTester(new DriveStoreProbe());
        $exitCode = $commandTester->execute([]);
        $display = $commandTester->getDisplay();
        $this->assertSame(Command::SUCCESS, $exitCode, $display);
        $this->assertStringContainsString(DriveStoreProbeService::CHECK_CONDITIONAL_PUT, $display);
        $this->assertMatchesRegularExpression('/store honours If-None-Match on CopyObject\s+unsupported\s+no/', $display);
        $this->assertMatchesRegularExpression('/cleanup of the probe prefix\s+pass/', $display);
        /** @var \DDD\Domain\CloudDrive\Services\Server\DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(\DDD\Domain\CloudDrive\Services\Server\DriveBlobsService::class);
        $this->assertSame(0, $driveBlobsService->getObjectStorage()->listObjects(DriveStoreProbeService::PROBE_PREFIX)->count(), 'nothing left below the probe prefix');
    }

    public function testAStoreThatIgnoresConditionsMissesAGuarantee(): void
    {
        $storeDirectory = sys_get_temp_dir() . '/drive-store-probe-' . bin2hex(random_bytes(4));
        $ignoringStore = new class ($storeDirectory) extends FilesystemObjectStorage {
            public function putObjectIfAbsent(string $key, string $content, ?string $contentType = null): bool
            {
                $this->putObject($key, $content, $contentType);
                return true;
            }
        };
        $driveStoreProbeResults = $this->getService()->probeStore($ignoringStore);
        $this->assertTrue($driveStoreProbeResults->hasMissingGuarantee());
        $this->assertSame(DriveStoreProbeResult::OUTCOME_FAIL, $driveStoreProbeResults->findResult(DriveStoreProbeService::CHECK_CONDITIONAL_PUT)?->outcome);
        $this->assertSame(DriveStoreProbeResult::OUTCOME_PASS, $driveStoreProbeResults->findResult(DriveStoreProbeService::CHECK_RANGE)?->outcome);
        $this->assertSame(DriveStoreProbeResult::OUTCOME_PASS, $driveStoreProbeResults->findResult(DriveStoreProbeService::CHECK_CLEANUP)?->outcome);
    }

    public function testAnS3StoreWithAndWithoutVersioning(): void
    {
        if (getenv('DDD_CLOUDDRIVE_SERVER_TEST_S3') !== '1') {
            $this->markTestSkipped('Needs the S3 store of tests/Integration/docker-compose.yml (profile store) and DDD_CLOUDDRIVE_SERVER_TEST_S3=1.');
        }
        $bucket = 'probe-' . bin2hex(random_bytes(4));
        $objectStorageSettings = new ObjectStorageSettings(
            name: 'probe',
            driver: ObjectStorageSettings::DRIVER_S3,
            endpoint: 'http://127.0.0.1:' . (getenv('DDD_CLOUDDRIVE_SERVER_TEST_S3_PORT') ?: '9215'),
            bucket: $bucket,
            accessKey: self::S3_ACCESS_KEY,
            secretKey: self::S3_SECRET_KEY,
            pathStyle: true,
            prefix: 'ws-a/',
        );
        $s3Client = DriveStoreProbeService::createS3Client($objectStorageSettings);
        $s3Client->createBucket(['Bucket' => $bucket])->resolve();
        $objectStorage = S3CompatibleObjectStorage::fromSettings($objectStorageSettings);

        $plainResults = $this->getService()->probeStore($objectStorage, $s3Client, $objectStorageSettings);
        $this->assertSame([], static::describeMissingGuarantees($plainResults), static::describeAll($plainResults));
        $this->assertSame(DriveStoreProbeResult::OUTCOME_PASS, $plainResults->findResult(DriveStoreProbeService::CHECK_VERSIONING)?->outcome);
        $this->assertNotNull($plainResults->findResult(DriveStoreProbeService::CHECK_CONDITIONAL_COMPLETE_STORE), 'the raw completion is reported');
        $this->assertSame(0, static::countKeys($s3Client, $bucket), 'nothing left in the bucket');

        $s3Client->putBucketVersioning(['Bucket' => $bucket, 'VersioningConfiguration' => ['Status' => 'Enabled']])->resolve();
        $versionedResults = $this->getService()->probeStore($objectStorage, $s3Client, $objectStorageSettings);
        $versioning = $versionedResults->findResult(DriveStoreProbeService::CHECK_VERSIONING);
        $this->assertSame(DriveStoreProbeResult::OUTCOME_FAIL, $versioning?->outcome, static::describeAll($versionedResults));
        $this->assertStringContainsString('NoncurrentVersionExpiration', (string)$versioning?->detail);
        $this->assertTrue($versionedResults->hasMissingGuarantee());
        $this->assertSame(DriveStoreProbeResult::OUTCOME_PASS, $versionedResults->findResult(DriveStoreProbeService::CHECK_CLEANUP)?->outcome, static::describeAll($versionedResults));
        $this->assertSame(0, static::countKeys($s3Client, $bucket), 'versions and delete markers removed too');
    }

    protected function getService(): DriveStoreProbeService
    {
        /** @var DriveStoreProbeService $driveStoreProbeService */
        $driveStoreProbeService = DDDService::instance()->getService(DriveStoreProbeService::class);
        return $driveStoreProbeService;
    }

    protected static function countKeys(S3Client $s3Client, string $bucket): int
    {
        $count = 0;
        $listObjectVersionsOutput = $s3Client->listObjectVersions(['Bucket' => $bucket]);
        foreach ($listObjectVersionsOutput->getVersions() as $objectVersion) {
            $count++;
        }
        foreach ($listObjectVersionsOutput->getDeleteMarkers() as $deleteMarkerEntry) {
            $count++;
        }
        return $count;
    }

    /** @return string[] */
    protected static function describeMissingGuarantees(DriveStoreProbeResults $driveStoreProbeResults): array
    {
        $missingGuarantees = [];
        foreach ($driveStoreProbeResults->getElements() as $driveStoreProbeResult) {
            if ($driveStoreProbeResult->isMissingGuarantee()) {
                $missingGuarantees[] = $driveStoreProbeResult->check . ': ' . $driveStoreProbeResult->detail;
            }
        }
        return $missingGuarantees;
    }

    protected static function describeAll(DriveStoreProbeResults $driveStoreProbeResults): string
    {
        $lines = [];
        foreach ($driveStoreProbeResults->getElements() as $driveStoreProbeResult) {
            $lines[] = $driveStoreProbeResult->check . ' | ' . $driveStoreProbeResult->outcome . ' | ' . $driveStoreProbeResult->detail;
        }
        return implode("\n", $lines);
    }
}
