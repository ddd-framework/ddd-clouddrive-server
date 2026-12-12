<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Domain\CloudDrive\Entities\Merges\DriveTextMergeResult;
use DDD\Domain\CloudDrive\Entities\Renditions\DriveOfficeRendition;
use DDD\Domain\CloudDrive\Entities\Server\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Server\Renditions\DriveOfficeRenditionSettings;
use DDD\Domain\CloudDrive\Exceptions\DriveOfficeRenditionFailedException;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveConverterIsolationService;
use DDD\Domain\CloudDrive\Services\Server\DriveOfficeRenditionsService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveTextMergeService;
use DDD\Infrastructure\ObjectStorage\FilesystemObjectStorage;
use DDD\Tests\CloudDriveServer\Support\ScratchTestDriveBlobsService;
use DDD\Tests\CloudDriveServer\Support\ScratchTestDriveOfficeRenditionsService;
use DDD\Tests\CloudDriveServer\Support\ScratchTestDriveTextMergeService;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use DDD\Tests\CloudDriveServer\Support\VanishingDirectoryDriveTenantContextService;
use DDD\Tests\CloudDriveServer\Support\WebProcessDriveTenantContextService;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * A converter job's scratch (docs/operations.md › Tenants › Scratch): reserved before a byte is written, refused jobs
 * never reach the converter, every exit path gives the reservation back; the pod's room and a tenant's budget are two
 * budgets (another tenant's reservations never count against a tenant's allowance); a rendition's source is read only up
 * to its recorded size; a merge runs only while its reservation is held.
 */
class DriveConverterScratchReservationTest extends TestCase
{
    protected const string STORAGE_KEY = 'blobs/source-docx';

    protected TenantFileFixture $tenantFileFixture;

    protected string $directory;

    protected string $reservationsDirectory;

    protected function setUp(): void
    {
        $this->tenantFileFixture = new TenantFileFixture();
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->entriesById['tenant-a']['limits'] = ['webScratchBytes' => 4096];
        $this->tenantFileFixture->installMultiTenantProcess();
        $this->directory = sys_get_temp_dir() . '/drive-scratch-reservation-' . bin2hex(random_bytes(4));
        mkdir($this->directory . '/store', 0700, true);
        $this->reservationsDirectory = sys_get_temp_dir() . '/' . DriveTenantContextService::TEMPORARY_DIRECTORY_NAME . '/.reservations';
        @mkdir($this->reservationsDirectory, 0700, true);
        DriveConverterIsolationService::rememberSandboxRuntimeProblem(null);
    }

    protected function tearDown(): void
    {
        @unlink($this->reservationsDirectory . '/' . posix_getppid());
        DriveTenantContextService::instance()->releaseScratchBytes();
        DriveConverterIsolationService::resetProbedConverterIdentities();
        $this->tenantFileFixture->uninstall();
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    public function testATenantsAllowanceIsNotFilledByAnotherTenantsReservations(): void
    {
        $webProcessDriveTenantContextService = $this->enterTenantAsWebProcess();
        // another live process of the pod (this test's parent stands in for it) holds 64 MiB for tenant-b
        file_put_contents($this->reservationsDirectory . '/' . posix_getppid(), (64 * 1024 * 1024) . ' tenant-b');
        $this->assertTrue($webProcessDriveTenantContextService->reserveScratchBytes(3000, 1024 * 1024 * 1024), 'tenant-a\'s 4096 bytes are its own; the pod has room');
        $this->assertSame('3000 tenant-a', file_get_contents($this->reservationsDirectory . '/' . getmypid()));
        $this->assertFalse($webProcessDriveTenantContextService->reserveScratchBytes(3000, 64 * 1024 * 1024 + 2000), 'the pod\'s room counts every tenant');
        file_put_contents($this->reservationsDirectory . '/' . posix_getppid(), '3000 tenant-a');
        $this->assertFalse($webProcessDriveTenantContextService->reserveScratchBytes(3000, 1024 * 1024 * 1024), 'tenant-a\'s other process counts against tenant-a');
        file_put_contents($this->reservationsDirectory . '/' . posix_getppid(), '3000');
        $this->assertTrue($webProcessDriveTenantContextService->reserveScratchBytes(3000, 1024 * 1024 * 1024), 'a reservation of a release before 3.1.0 names no tenant: pod only');
        $webProcessDriveTenantContextService->releaseScratchBytes();
        $webProcessDriveTenantContextService->abandonTenant();
    }

    public function testBytesWrittenUnderAReservationCountOnce(): void
    {
        $webProcessDriveTenantContextService = $this->enterTenantAsWebProcess();
        // tenant-a's other process reserved 3000 bytes and has written 2000 of them
        file_put_contents($this->reservationsDirectory . '/' . posix_getppid(), '3000 tenant-a');
        $otherProcessDirectory = $webProcessDriveTenantContextService->getTenantTemporaryDirectory('tenant-a') . '/' . posix_getppid();
        @mkdir($otherProcessDirectory, 0700, true);
        file_put_contents($otherProcessDirectory . '/written', str_repeat('x', 2000));
        try {
            $this->assertTrue($webProcessDriveTenantContextService->reserveScratchBytes(1000, 1024 * 1024 * 1024), 'max(3000 reserved, 2000 written) + 1000 fit 4096 (counted twice: 5000)');
            $this->assertFalse($webProcessDriveTenantContextService->reserveScratchBytes(1200, 1024 * 1024 * 1024), '3000 + 1200 do not');
            $this->assertTrue($webProcessDriveTenantContextService->reserveScratchBytes(1000, 4000), 'the configured pod room counts the same way');
            $this->assertFalse($webProcessDriveTenantContextService->reserveScratchBytes(1001, 4000));
            file_put_contents($otherProcessDirectory . '/written', str_repeat('x', 3500));
            $this->assertFalse($webProcessDriveTenantContextService->reserveScratchBytes(1000, 1024 * 1024 * 1024), 'written beyond its reservation: the written bytes count');
        } finally {
            DriveTenantContextService::deleteDirectory($otherProcessDirectory);
            $webProcessDriveTenantContextService->releaseScratchBytes();
            $webProcessDriveTenantContextService->abandonTenant();
        }
    }

    public function testADirectoryRemovedWhileItIsMeasuredIsNoError(): void
    {
        $vanishingDirectoryDriveTenantContextService = new VanishingDirectoryDriveTenantContextService();
        $driveTenant = $vanishingDirectoryDriveTenantContextService->getRegistry()->findServedTenant('tenant-a');
        $vanishingDirectoryDriveTenantContextService->assumeDatabaseIdentitiesVerified([$driveTenant->id . '@' . $driveTenant->generation]);
        $vanishingDirectoryDriveTenantContextService->enterTenant($driveTenant);
        // another process's job directory, removed between its listing and the measurement of its entries
        $otherJobDirectory = $vanishingDirectoryDriveTenantContextService->getTenantTemporaryDirectory('tenant-a') . '/' . posix_getppid() . '/ddd-drive-merge-ended';
        @mkdir($otherJobDirectory . '/nested', 0700, true);
        file_put_contents($otherJobDirectory . '/nested/mine', str_repeat('x', 100));
        file_put_contents($otherJobDirectory . '/base', str_repeat('x', 100));
        VanishingDirectoryDriveTenantContextService::$directoryRemovedAfterListing = $otherJobDirectory;
        try {
            $this->assertTrue($vanishingDirectoryDriveTenantContextService->reserveScratchBytes(1000, 1024 * 1024 * 1024));
            $this->assertNull(VanishingDirectoryDriveTenantContextService::$directoryRemovedAfterListing, 'the seam removed the directory during the measurement');
            $this->assertDirectoryDoesNotExist($otherJobDirectory);
            $this->assertSame(0, VanishingDirectoryDriveTenantContextService::measureDirectoryBytes($otherJobDirectory), 'a directory that is gone holds nothing');
        } finally {
            VanishingDirectoryDriveTenantContextService::$directoryRemovedAfterListing = null;
            DriveTenantContextService::deleteDirectory(dirname($otherJobDirectory));
            $vanishingDirectoryDriveTenantContextService->releaseScratchBytes();
            $vanishingDirectoryDriveTenantContextService->abandonTenant();
        }
    }

    public function testAReservationThatThrowsIsNoMergeNotAnError(): void
    {
        $this->enterTenant();
        $throwingDriveTenantContextService = new class () extends DriveTenantContextService {
            public function reserveScratchBytes(int $bytes, int $configuredLimitBytes): bool
            {
                throw new \RuntimeException('the scratch cannot be measured');
            }
        };
        $driveTextMergeService = new ScratchTestDriveTextMergeService(
            new ScratchTestDriveBlobsService(new FilesystemObjectStorage($this->directory . '/store'), null),
            $this->reservationsDirectory,
            $throwingDriveTenantContextService
        );
        $this->assertSame(DriveTextMergeResult::OUTCOME_NOT_MERGEABLE, $driveTextMergeService->mergeTexts("a\n", "b\n", "c\n")->outcome);
        $this->assertSame([], $driveTextMergeService->reservationHeldByRun, 'git never ran');
    }

    public function testARefusedReservationNeverReachesTheConverterAndHoldsNothing(): void
    {
        $this->enterTenant();
        file_put_contents($this->reservationsDirectory . '/' . posix_getppid(), '1000 tenant-b');
        $sourceBytes = $this->storeDocx();
        $scratchTestDriveOfficeRenditionsService = $this->createRenditionsService($sourceBytes + DriveOfficeRenditionsService::MAX_RENDITION_BYTES + 500);

        $driveOfficeRendition = $scratchTestDriveOfficeRenditionsService->renderRenditionOfBlob($this->createBlob($sourceBytes), 'report.docx');

        $this->assertSame(DriveOfficeRendition::STATE_FAILED, $driveOfficeRendition->state);
        $this->assertSame([], $scratchTestDriveOfficeRenditionsService->convertedWorkingDirectories, 'no converter without the reservation');
        $this->assertFileDoesNotExist($this->reservationsDirectory . '/' . getmypid());
        $this->assertStringContainsString(DriveOfficeRenditionsService::FAILURE_UNAVAILABLE, (string)$scratchTestDriveOfficeRenditionsService->scratchTestDriveBlobsService->testObjectStorage->getObjectContent(DriveOfficeRenditionsService::buildFailureMarkerStorageKey(static::STORAGE_KEY)));
    }

    public function testAFailedConversionGivesItsReservationAndItsJobDirectoryBack(): void
    {
        $this->enterTenant();
        $sourceBytes = $this->storeDocx();
        $scratchTestDriveOfficeRenditionsService = $this->createRenditionsService($sourceBytes + DriveOfficeRenditionsService::MAX_RENDITION_BYTES + 500);

        $driveOfficeRendition = $scratchTestDriveOfficeRenditionsService->renderRenditionOfBlob($this->createBlob($sourceBytes), 'report.docx');

        $this->assertSame(DriveOfficeRendition::STATE_FAILED, $driveOfficeRendition->state);
        $this->assertCount(1, $scratchTestDriveOfficeRenditionsService->convertedWorkingDirectories);
        $this->assertDirectoryDoesNotExist($scratchTestDriveOfficeRenditionsService->convertedWorkingDirectories[0]);
        $this->assertFileDoesNotExist($this->reservationsDirectory . '/' . getmypid(), 'released after the failure');
    }

    public function testTheSourceIsReadOnlyUpToItsRecordedSize(): void
    {
        $this->enterTenant();
        $sourceBytes = $this->storeDocx();
        $scratchTestDriveOfficeRenditionsService = $this->createRenditionsService(null);
        $objectStorage = $scratchTestDriveOfficeRenditionsService->scratchTestDriveBlobsService->testObjectStorage;

        $exactDirectory = $this->createJobDirectory('exact');
        $this->assertSame($sourceBytes, filesize($scratchTestDriveOfficeRenditionsService->downloadSourceForTest($objectStorage, static::STORAGE_KEY, $exactDirectory, 'docx', $sourceBytes)));
        foreach (['larger than its record' => 100, 'smaller than its record' => $sourceBytes + 100] as $case => $recordedBytes) {
            $jobDirectory = $this->createJobDirectory(str_replace(' ', '-', $case));
            try {
                $scratchTestDriveOfficeRenditionsService->downloadSourceForTest($objectStorage, static::STORAGE_KEY, $jobDirectory, 'docx', $recordedBytes);
                $this->fail('a stored object ' . $case . ' is refused');
            } catch (DriveOfficeRenditionFailedException $driveOfficeRenditionFailedException) {
                $this->assertSame(DriveOfficeRenditionsService::FAILURE_UNAVAILABLE, $driveOfficeRenditionFailedException->reasonCode);
                $this->assertStringContainsString('recorded size', $driveOfficeRenditionFailedException->getMessage());
            }
            $this->assertLessThanOrEqual($recordedBytes + 1, (int)@filesize($jobDirectory . '/in/source.docx'), 'never more than one byte past the reserved size');
        }
    }

    public function testAMergeRunsOnlyWithItsReservationAndGivesItBack(): void
    {
        $this->enterTenant();
        $objectStorage = new FilesystemObjectStorage($this->directory . '/store');
        $refusingDriveTextMergeService = new ScratchTestDriveTextMergeService(new ScratchTestDriveBlobsService($objectStorage, DriveTextMergeService::MAX_MERGE_OUTPUT_BYTES), $this->reservationsDirectory);
        $this->assertSame(DriveTextMergeResult::OUTCOME_NOT_MERGEABLE, $refusingDriveTextMergeService->mergeTexts("a\n", "b\n", "c\n")->outcome, 'the texts and the result do not fit the pod\'s room');
        $this->assertSame([], $refusingDriveTextMergeService->reservationHeldByRun, 'git never ran');
        $this->assertFileDoesNotExist($this->reservationsDirectory . '/' . getmypid());

        $grantingDriveTextMergeService = new ScratchTestDriveTextMergeService(new ScratchTestDriveBlobsService($objectStorage, 64 * 1024 * 1024), $this->reservationsDirectory);
        $this->assertSame(DriveTextMergeResult::OUTCOME_MERGED, $grantingDriveTextMergeService->mergeTexts("a\n", "b\n", "c\n")->outcome);
        $this->assertSame([true], $grantingDriveTextMergeService->reservationHeldByRun, 'git ran while the reservation was held');
        $this->assertFileDoesNotExist($this->reservationsDirectory . '/' . getmypid(), 'given back afterwards');
    }

    protected function enterTenant(): void
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-a'));
    }

    protected function enterTenantAsWebProcess(): WebProcessDriveTenantContextService
    {
        $webProcessDriveTenantContextService = new WebProcessDriveTenantContextService();
        $driveTenant = $webProcessDriveTenantContextService->getRegistry()->findServedTenant('tenant-a');
        $webProcessDriveTenantContextService->assumeDatabaseIdentitiesVerified([$driveTenant->id . '@' . $driveTenant->generation]);
        $webProcessDriveTenantContextService->enterTenant($driveTenant);
        return $webProcessDriveTenantContextService;
    }

    protected function createRenditionsService(?int $podScratchBytes): ScratchTestDriveOfficeRenditionsService
    {
        $driveOfficeRenditionSettings = DriveOfficeRenditionSettings::fromArray(['enabled' => true, 'isolation' => 'sandbox']);
        return new ScratchTestDriveOfficeRenditionsService(
            new ScratchTestDriveBlobsService(new FilesystemObjectStorage($this->directory . '/store'), $podScratchBytes),
            $driveOfficeRenditionSettings
        );
    }

    /** A minimal Office container in the store; answers its size */
    protected function storeDocx(): int
    {
        $zipFilePath = $this->directory . '/source.docx';
        $zipArchive = new ZipArchive();
        $zipArchive->open($zipFilePath, ZipArchive::CREATE);
        $zipArchive->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zipArchive->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>');
        $zipArchive->close();
        (new FilesystemObjectStorage($this->directory . '/store'))->putObject(static::STORAGE_KEY, (string)file_get_contents($zipFilePath));
        return (int)filesize($zipFilePath);
    }

    protected function createBlob(int $sizeBytes): DriveBlob
    {
        $driveBlob = new DriveBlob();
        $driveBlob->storageKey = static::STORAGE_KEY;
        $driveBlob->state = DriveBlob::STATE_RELEASED;
        $driveBlob->contentType = DriveBlobsService::CONTAINER_CONTENT_TYPES_BY_EXTENSION['docx'];
        $driveBlob->sizeBytes = $sizeBytes;
        return $driveBlob;
    }

    protected function createJobDirectory(string $name): string
    {
        $jobDirectory = $this->directory . '/' . $name;
        mkdir($jobDirectory, 0700);
        return $jobDirectory;
    }
}
