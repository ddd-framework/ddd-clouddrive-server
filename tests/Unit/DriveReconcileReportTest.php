<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Reconciles\DriveReconcileReport;
use PHPUnit\Framework\TestCase;

/** The progress and summary lines of app:drive:reconcile: blobs checked of the run, findings so far, bytes read */
class DriveReconcileReportTest extends TestCase
{
    public function testProgressAndSummaryLines(): void
    {
        $driveReconcileReport = new DriveReconcileReport();
        $driveReconcileReport->totalBlobs = 3900;
        $driveReconcileReport->checkedBlobs = 1200;
        $driveReconcileReport->missingBlobs = 2;
        $this->assertSame('progress: 1200 of 3900 blobs checked, 2 without their object, 125 s', $driveReconcileReport->buildProgressLine(125.4));
        $this->assertSame('reconcile: 1200 blobs checked, 2 without their object (report only; --apply marks them)', $driveReconcileReport->buildSummaryLine());
        $this->assertTrue($driveReconcileReport->hasFindings());

        $driveReconcileReport->isContentVerified = true;
        $driveReconcileReport->isApplied = true;
        $driveReconcileReport->mismatchedBlobs = 1;
        $driveReconcileReport->verifiedBytes = 1288490189;
        $this->assertSame('progress: 1200 of 3900 blobs checked, 2 without their object, 1 with other content, 1.20 GB read, 9.8 MB/s, 125 s', $driveReconcileReport->buildProgressLine(125.4));
        $this->assertSame('reconcile: 1200 blobs checked, 2 without their object, 1 with other content (size, sha256 compared) (marked FAILED)', $driveReconcileReport->buildSummaryLine());
        $this->assertFalse((new DriveReconcileReport())->hasFindings());
    }
}
