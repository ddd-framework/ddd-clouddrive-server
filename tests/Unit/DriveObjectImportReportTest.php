<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveObjectImportReport;
use PHPUnit\Framework\TestCase;

/** The progress line of app:drive:import-objects: blobs of the run, bytes, rate, seconds */
class DriveObjectImportReportTest extends TestCase
{
    public function testProgressLine(): void
    {
        $driveObjectImportReport = new DriveObjectImportReport();
        $driveObjectImportReport->totalBlobs = 3900;
        $driveObjectImportReport->checkedBlobs = 1200;
        $driveObjectImportReport->transferredBytes = 1288490189;
        $this->assertSame('progress: 1200 of 3900 blobs, 1.20 GB copied, 9.8 MB/s, 125 s', $driveObjectImportReport->buildProgressLine(125.4));
        $driveObjectImportReport->isDryRun = true;
        $this->assertSame('progress: 1200 of 3900 blobs, 1.20 GB to copy, 0 B/s, 0 s', $driveObjectImportReport->buildProgressLine(0.0));
        $this->assertSame('512 B', DriveObjectImportReport::formatBytes(512));
        $this->assertSame('1.5 KB', DriveObjectImportReport::formatBytes(1536));
    }
}
