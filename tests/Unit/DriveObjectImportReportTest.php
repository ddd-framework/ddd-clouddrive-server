<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Imports\DriveObjectImportReport;
use PHPUnit\Framework\TestCase;

/** The progress and summary lines of app:drive:import-objects: blobs of the run, bytes, rate, seconds; blobs and objects apart */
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

    public function testSummaryLineCountsBlobsAndObjectsApart(): void
    {
        $driveObjectImportReport = new DriveObjectImportReport();
        $driveObjectImportReport->checkedBlobs = 5;
        $driveObjectImportReport->copiedObjects = 4;
        $driveObjectImportReport->copiedDerivedObjects = 2;
        $driveObjectImportReport->presentObjects = 1;
        $driveObjectImportReport->presentDerivedObjects = 1;
        $driveObjectImportReport->skippedBlobs = 1;
        $driveObjectImportReport->mismatchedObjects = 1;
        $driveObjectImportReport->transferredBytes = 2048;
        $this->assertSame(2, $driveObjectImportReport->countCopiedBlobObjects());
        $this->assertSame(
            'import-objects: 5 blobs checked: 2 copied, 1 already present, 1 skipped by state, 0 missing in the source, 1 mismatched, 0 failed; 4 objects copied (2 derived), 1 derived already present, 0 derived failed; 2.0 KB copied',
            $driveObjectImportReport->buildSummaryLine()
        );
        $driveObjectImportReport->mismatchedObjects = 0;
        $this->assertFalse($driveObjectImportReport->hasProblems());
        $driveObjectImportReport->failedDerivedObjects = 1;
        $this->assertTrue($driveObjectImportReport->hasProblems(), 'a derived object that failed fails the run');
    }
}
