<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Scan;

use DDD\Domain\CloudDrive\Services\Server\ClamdDriveMalwareScannerService;
use DDD\Infrastructure\Libs\Config;
use DDD\Tests\CloudDriveServer\Support\FixedSpacesDriveScanLimitsService;
use DDD\Tests\CloudDriveServer\Support\ScriptedClamdDriveMalwareScannerService;
use PHPUnit\Framework\TestCase;

/**
 * The malware scan checks every file the drive accepts: its limit follows the largest accepted file unless the settings
 * cap it, is capped by what clamd takes (probed), and the wait for clamd stays above MaxScanTime.
 */
class DriveScanLimitsTest extends TestCase
{
    protected const int MEGABYTE = 1024 * 1024;

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
    }

    public function testTheLargestAcceptedFileIsTheLargestOfTheKindsAndTheSpaces(): void
    {
        Config::overrideSettingForTest('CloudDrive.Server.spaceKinds', [
            'default' => ['maxFileSizeBytes' => 250 * self::MEGABYTE],
            'archive' => ['maxFileSizeBytes' => 1024 * self::MEGABYTE],
            'agentSpace' => ['label' => 'Agent drives'],
        ]);

        self::assertSame(1024 * self::MEGABYTE, (new FixedSpacesDriveScanLimitsService())->findLargestAcceptedFileBytes());
        self::assertSame(2048 * self::MEGABYTE, (new FixedSpacesDriveScanLimitsService(2048 * self::MEGABYTE))->findLargestAcceptedFileBytes(), 'a space\'s own larger limit counts');
    }

    public function testAKindWithoutALimitCountsWithTheDefaultAndNoSettingsWith250Megabytes(): void
    {
        Config::overrideSettingForTest('CloudDrive.Server.spaceKinds', ['default' => ['label' => 'Default']]);

        self::assertSame(250 * self::MEGABYTE, (new FixedSpacesDriveScanLimitsService())->findLargestAcceptedFileBytes());
    }

    public function testUnsetSizeLimitsFollowTheLargestAcceptedFileAndASetLowerOneWins(): void
    {
        $unsetLimits = new ScriptedClamdDriveMalwareScannerService(['maxFileSize' => null, 'maxScanSize' => null, 'streamMaxLength' => null], 1024 * self::MEGABYTE);
        self::assertSame(1024 * self::MEGABYTE, $unsetLimits->findMaxScannableFileBytes());

        $cappedLimits = new ScriptedClamdDriveMalwareScannerService(['streamMaxLength' => '100M'], 1024 * self::MEGABYTE);
        self::assertSame(100 * self::MEGABYTE, $cappedLimits->findMaxScannableFileBytes());
        self::assertStringContainsString('setting clamd.streamMaxLength (104857600 bytes) is below the largest file the drive accepts (1073741824 bytes)', (string)$cappedLimits->findScanLimitProblem(false));
        self::assertNull($unsetLimits->findScanLimitProblem(false));
    }

    public function testWhatClamdTakesCapsTheLimitOnceProbed(): void
    {
        $clamdScanner = new ScriptedClamdDriveMalwareScannerService([], 1024 * self::MEGABYTE, 256 * self::MEGABYTE);
        self::assertSame(1024 * self::MEGABYTE, $clamdScanner->findMaxScannableFileBytes(), 'a process that never probed reads the settings');

        $clamdScanner->probeClamdStreamMaxLengthIfDue();

        self::assertEqualsWithDelta(256 * self::MEGABYTE, $clamdScanner->findMaxScannableFileBytes(), ClamdDriveMalwareScannerService::STREAM_PROBE_PRECISION_BYTES);
        self::assertLessThanOrEqual(256 * self::MEGABYTE, $clamdScanner->findMaxScannableFileBytes(), 'never above what clamd takes');
        self::assertLessThanOrEqual(12, count($clamdScanner->probedSizes), 'a search, not a scan of every size');
        $probesBefore = count($clamdScanner->probedSizes);
        $clamdScanner->probeClamdStreamMaxLengthIfDue();
        self::assertCount($probesBefore, $clamdScanner->probedSizes, 'reused inside the process');
        self::assertStringContainsString('raise it in clamd.conf to at least 1073741824 bytes', (string)$clamdScanner->findScanLimitProblem());
    }

    public function testAClamdThatTakesTheLargestFileIsAskedOnceAndAnUnreachableOneCapsNothing(): void
    {
        $largeClamd = new ScriptedClamdDriveMalwareScannerService([], 256 * self::MEGABYTE, 1024 * self::MEGABYTE);
        $largeClamd->probeClamdStreamMaxLengthIfDue();
        self::assertSame([256 * self::MEGABYTE], $largeClamd->probedSizes);
        self::assertSame(256 * self::MEGABYTE, $largeClamd->findMaxScannableFileBytes());
        self::assertNull($largeClamd->findScanLimitProblem());

        $unreachableClamd = new ScriptedClamdDriveMalwareScannerService([], 256 * self::MEGABYTE);
        $unreachableClamd->probeClamdStreamMaxLengthIfDue();
        self::assertSame(256 * self::MEGABYTE, $unreachableClamd->findMaxScannableFileBytes());
    }

    public function testTheWaitForClamdStaysAboveMaxScanTime(): void
    {
        self::assertSame(660, (new ScriptedClamdDriveMalwareScannerService([], self::MEGABYTE))->findScanTimeoutSeconds());
        self::assertSame(960, (new ScriptedClamdDriveMalwareScannerService(['maxScanTimeSeconds' => 900], self::MEGABYTE))->findScanTimeoutSeconds());
        $shortTimeout = new ScriptedClamdDriveMalwareScannerService(['timeoutSeconds' => 300], self::MEGABYTE);
        self::assertSame(660, $shortTimeout->findScanTimeoutSeconds(), 'a lower setting is raised');
        self::assertStringContainsString('setting clamd.timeoutSeconds (300) is below maxScanTimeSeconds + 60 (660)', (string)$shortTimeout->findScanLimitProblem(false));
        self::assertSame(1200, (new ScriptedClamdDriveMalwareScannerService(['timeoutSeconds' => 1200], self::MEGABYTE))->findScanTimeoutSeconds());
    }

    public function testTheProbeReadsClamdsSizeRefusal(): void
    {
        self::assertTrue(ClamdDriveMalwareScannerService::interpretStreamProbeReply(null), 'no answer: clamd waits for the data');
        self::assertFalse(ClamdDriveMalwareScannerService::interpretStreamProbeReply('INSTREAM size limit exceeded. ERROR'));
        self::assertNull(ClamdDriveMalwareScannerService::interpretStreamProbeReply('UNKNOWN COMMAND'));
    }
}
