<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveScanResult;
use DDD\Domain\CloudDrive\Services\Server\ClamdDriveMalwareScannerService;
use DDD\Tests\CloudDriveServer\Support\SettingsGivenClamdDriveMalwareScannerService;
use PHPUnit\Framework\TestCase;

/**
 * Large files against a real clamd (docs/operations.md › Malware scan). Needs two clamd:
 * DDD_CLOUDDRIVE_SERVER_TEST_CLAMD_URL with StreamMaxLength, MaxFileSize 300M and MaxScanSize 1000M, and
 * DDD_CLOUDDRIVE_SERVER_TEST_CLAMD_DEFAULT_URL with clamd's defaults (StreamMaxLength 100M); skipped without them.
 */
class ClamdLargeFileScanTest extends TestCase
{
    protected const int MEGABYTE = 1024 * 1024;

    protected ?string $addressBefore = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->addressBefore = getenv(ClamdDriveMalwareScannerService::ADDRESS_ENV_NAME) ?: null;
    }

    protected function tearDown(): void
    {
        static::useClamdAddress($this->addressBefore);
        parent::tearDown();
    }

    public function testASixtyMegabyteFileIsScannedCleanWholeOnARaisedClamd(): void
    {
        static::useClamdAddress(static::findClamdAddressOrSkip('DDD_CLOUDDRIVE_SERVER_TEST_CLAMD_URL'));
        $clamdScanner = new SettingsGivenClamdDriveMalwareScannerService(['chunkBytes' => '1M', 'unreachableRetrySeconds' => 0], 250 * self::MEGABYTE);
        $totalBytes = 60 * self::MEGABYTE;

        $driveScanResult = $clamdScanner->scanChunks(static::generateChunks($totalBytes, self::MEGABYTE), $totalBytes);

        self::assertSame(DriveScanResult::OUTCOME_CLEAN, $driveScanResult->outcome, (string)$driveScanResult->finding);
        self::assertSame(250 * self::MEGABYTE, $clamdScanner->findMaxScannableFileBytes(), 'clamd takes the largest accepted file');
        self::assertNull($clamdScanner->findScanLimitProblem());
    }

    public function testTheProbeReadsStreamMaxLengthOfARealClamd(): void
    {
        static::useClamdAddress(static::findClamdAddressOrSkip('DDD_CLOUDDRIVE_SERVER_TEST_CLAMD_URL'));
        $raisedClamd = new SettingsGivenClamdDriveMalwareScannerService([], 250 * self::MEGABYTE);
        self::assertTrue($raisedClamd->probeStreamMaxLength(250 * self::MEGABYTE));
        self::assertFalse($raisedClamd->probeStreamMaxLength(400 * self::MEGABYTE), 'above StreamMaxLength 300M');

        static::useClamdAddress(static::findClamdAddressOrSkip('DDD_CLOUDDRIVE_SERVER_TEST_CLAMD_DEFAULT_URL'));
        $defaultClamd = new SettingsGivenClamdDriveMalwareScannerService([], 250 * self::MEGABYTE);
        $probedStreamMaxLengthBytes = $defaultClamd->findClamdStreamMaxLengthBytes(250 * self::MEGABYTE);
        self::assertNotNull($probedStreamMaxLengthBytes);
        self::assertEqualsWithDelta(100 * self::MEGABYTE, $probedStreamMaxLengthBytes, ClamdDriveMalwareScannerService::STREAM_PROBE_PRECISION_BYTES);
        self::assertStringContainsString('raise it in clamd.conf to at least 262144000 bytes', (string)$defaultClamd->findScanLimitProblem());

        // a file above what this clamd takes is locked with the scan-limit reason, never sent
        $totalBytes = 120 * self::MEGABYTE;
        $driveScanResult = $defaultClamd->scanChunks(static::generateChunks($totalBytes, self::MEGABYTE), $totalBytes);
        self::assertSame(DriveScanResult::OUTCOME_TOO_LARGE, $driveScanResult->outcome);
        self::assertLessThanOrEqual(100 * self::MEGABYTE, $driveScanResult->scanLimitBytes);
    }

    protected static function findClamdAddressOrSkip(string $envName): string
    {
        $clamdAddress = getenv($envName);
        if (!is_string($clamdAddress) || $clamdAddress === '') {
            self::markTestSkipped('Needs a clamd: ' . $envName . ' (tcp://host:port).');
        }
        return $clamdAddress;
    }

    protected static function useClamdAddress(?string $clamdAddress): void
    {
        $envName = ClamdDriveMalwareScannerService::ADDRESS_ENV_NAME;
        if ($clamdAddress === null) {
            putenv($envName);
            unset($_ENV[$envName], $_SERVER[$envName]);
            return;
        }
        putenv($envName . '=' . $clamdAddress);
        $_ENV[$envName] = $clamdAddress;
        $_SERVER[$envName] = $clamdAddress;
    }

    /** @return iterable<string> harmless bytes in chunks */
    protected static function generateChunks(int $totalBytes, int $chunkBytes): iterable
    {
        $chunk = str_repeat('drive large file scan ', intdiv($chunkBytes, 22) + 1);
        for ($sentBytes = 0; $sentBytes < $totalBytes; $sentBytes += $chunkBytes) {
            yield substr($chunk, 0, min($chunkBytes, $totalBytes - $sentBytes));
        }
    }
}
