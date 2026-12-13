<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Symfony\Commands\CloudDrive\DriveScanRescanBlockedByScanLimit;
use DDD\Tests\CloudDriveServer\Support\LimitReportingTestDriveMalwareScanner;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** `app:drive:scan:rescan-blocked-by-scan-limit`: a file locked above a lower limit goes back to the scan at once */
class ScanLimitRescanCommandTest extends ServerApiTestCase
{
    public function testAFileLockedAboveALowerLimitIsScannedAgainAtOnce(): void
    {
        // the rescan takes the version's ingest dispatch lock (cache, keyed by the version id, outlives the test): a
        // version id no later test reuses (their tables restart at 1)
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'SELECT setval(pg_get_serial_sequence(\'"DriveFileVersions"\', \'id\'), 900000 + (extract(epoch from now())::bigint % 100000))'
        );
        $space = $this->createSpace('library', ['library']);
        $writer = static::writerClaims('account:1', ['library'], ['WRITE']);
        $driveNode = $this->uploadFile((int)$space['id'], 'large.txt', 'a file above the old limit', $writer)['driveNode'];
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $driveBlobId = (int)$connection->fetchOne(
            'SELECT "version"."driveBlobId" FROM "DriveFileVersions" "version" JOIN "DriveNodes" "node" ON "node"."latestVersionId" = "version"."id" WHERE "node"."id" = ?',
            [(int)$driveNode['id']]
        );
        // locked by a scan whose limit was below the file (clamd at its 25M of before)
        $connection->executeStatement(
            'UPDATE "DriveBlobs" SET "state" = \'BLOCKED\', "stateReasonCode" = \'SCAN_TOO_LARGE\', "scanLimitBytes" = 1 WHERE "id" = ?',
            [$driveBlobId]
        );

        $dryRunCommandTester = new CommandTester(new DriveScanRescanBlockedByScanLimit());
        $this->assertSame(Command::SUCCESS, $dryRunCommandTester->execute(['--dryRun' => true]));
        $this->assertStringContainsString(sprintf('would put blob %d of space %d back to the scan', $driveBlobId, (int)$space['id']), $dryRunCommandTester->getDisplay());
        $this->assertSame('BLOCKED', $connection->fetchOne('SELECT "state" FROM "DriveBlobs" WHERE "id" = ?', [$driveBlobId]), 'the dry run changes nothing');

        $commandTester = new CommandTester(new DriveScanRescanBlockedByScanLimit());
        $this->assertSame(Command::SUCCESS, $commandTester->execute([]));
        $this->assertStringContainsString(sprintf('put blob %d of space %d back to the scan', $driveBlobId, (int)$space['id']), $commandTester->getDisplay());
        $this->assertStringContainsString(sprintf('the limit is now %d', LimitReportingTestDriveMalwareScanner::MAX_SCANNABLE_FILE_BYTES), $commandTester->getDisplay());
        $this->assertContains($connection->fetchOne('SELECT "state" FROM "DriveBlobs" WHERE "id" = ?', [$driveBlobId]), ['SCAN_FAILED', 'RELEASED'], 'back on the scan path');
    }
}
