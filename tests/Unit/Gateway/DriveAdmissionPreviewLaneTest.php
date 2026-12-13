<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Gateway;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantShare;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionTenantShares;
use PHPUnit\Framework\TestCase;

/**
 * The preview lane of the admission (docs/operations.md › Web gateway › Preview lane): its slot file holds preview
 * calls only, without the reserves of the main lane, counts the children of the pool `preview`, keeps the class in
 * its records, and lets one tenant hold at most 75 % of it; `preview` outside the lane is an interactive call.
 */
class DriveAdmissionPreviewLaneTest extends TestCase
{
    protected string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/drive-preview-slot-test-' . bin2hex(random_bytes(4));
        mkdir($this->directory . '/proc', 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
        parent::tearDown();
    }

    public function testTheLaneComesFromTheServerParameters(): void
    {
        $previewSlotFile = DriveAdmissionSlotFile::fromServerParameters([DriveAdmissionSlotFile::LANE_PARAMETER => DriveAdmissionSlotFile::LANE_PREVIEW]);
        $this->assertTrue($previewSlotFile->isPreviewLane());
        $this->assertSame(DriveAdmissionSlotFile::DEFAULT_PREVIEW_PATH, $previewSlotFile->path);
        $this->assertSame(DriveAdmissionSlotFile::DEFAULT_PREVIEW_SLOT_COUNT, $previewSlotFile->slotCount);
        $this->assertSame(0, $previewSlotFile->getReservedSlotsOfCallClass(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE));
        $this->assertSame(DriveAdmissionSlotFile::PREVIEW_POOL_PROCESS_NAME, $previewSlotFile->getPoolProcessName());
        $this->assertSame(DriveAdmissionSlotFile::CALL_CLASS_PREVIEW, $previewSlotFile->findCallClassOfHeaderValue(null), 'every call of the lane is a preview call');
        $this->assertSame(DriveAdmissionSlotFile::CALL_CLASS_PREVIEW, DriveAdmissionSlotFile::findCallClassOfServerParameters([DriveAdmissionSlotFile::LANE_PARAMETER => DriveAdmissionSlotFile::LANE_PREVIEW]));

        $mainSlotFile = DriveAdmissionSlotFile::fromServerParameters([]);
        $this->assertFalse($mainSlotFile->isPreviewLane());
        $this->assertSame(DriveAdmissionSlotFile::MAIN_POOL_PROCESS_NAME, $mainSlotFile->getPoolProcessName());
        $this->assertSame(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE, $mainSlotFile->findCallClassOfHeaderValue('preview'), 'outside the lane: interactive, as an older server read it');
        $this->assertSame(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE, DriveAdmissionSlotFile::findCallClassOfServerParameters(['HTTP_X_DRIVE_CALL_CLASS' => 'preview']));
    }

    public function testTheLaneAdmitsUpToItsSlotsIndependentOfTheMainLane(): void
    {
        $mainSlotFile = new DriveAdmissionSlotFile($this->directory . '/slots', 4, null, 900, $this->directory . '/proc', 1, 1);
        $mainSlotFile->initialize();
        $previewSlotFile = $this->createPreviewSlotFile(40);
        $previewSlotFile->initialize();
        $this->assertNotNull($mainSlotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE));
        $this->assertNotNull($mainSlotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE));
        $this->assertNotNull($mainSlotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE));
        $this->assertNull($mainSlotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE), 'the interactive slots are full');
        $admissionIds = [];
        for ($readNumber = 0; $readNumber < 40; $readNumber++) {
            $admissionIds[] = $previewSlotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE);
        }
        $this->assertNotContains(null, $admissionIds, 'the main lane being full takes nothing from the preview lane');
        $this->assertNull($previewSlotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_PREVIEW), 'the lane has its own bound');
        $records = $previewSlotFile->readRecords();
        $this->assertSame(40, $records->countHeldOfCallClass(DriveAdmissionSlotFile::CALL_CLASS_PREVIEW), 'kept as preview calls in the records');

        $this->assertTrue($previewSlotFile->bindCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE, (string)$admissionIds[0], 4242));
        $boundRecord = $previewSlotFile->readRecords()->findByAdmissionId((string)$admissionIds[0]);
        $this->assertSame(DriveAdmissionSlotFile::CALL_CLASS_PREVIEW, $boundRecord?->callClass);
        $this->assertSame(DriveAdmissionSlotFile::STATE_BOUND, $boundRecord?->state);
    }

    public function testOneTenantHoldsAtMostThreeQuartersOfTheLane(): void
    {
        $previewSlotFile = $this->createPreviewSlotFile(8);
        $previewSlotFile->initialize();
        $driveAdmissionTenantShares = new DriveAdmissionTenantShares();
        foreach (['tenant-a', 'tenant-b'] as $tenantId) {
            $driveAdmissionTenantShares->setShareOfTenant($tenantId, new DriveTenantShare(DriveTenantShare::POOL_WEB, 0, 1));
        }
        $admittedCount = 0;
        while ($previewSlotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_PREVIEW, 'tenant-a', $driveAdmissionTenantShares) !== null) {
            $admittedCount++;
        }
        $this->assertSame(6, $admittedCount, '75 % of 8; the web burst of the main lane does not apply here');
        $this->assertNotNull($previewSlotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_PREVIEW, 'tenant-b', $driveAdmissionTenantShares), 'the rest is the other tenants\'');
    }

    public function testOneTenantHoldsAtMostThreeQuartersOfTheLaneSlots(): void
    {
        $previewSlotFile = $this->createPreviewSlotFile(64);
        $previewSlotFile->initialize();
        $driveAdmissionTenantShares = new DriveAdmissionTenantShares();
        foreach (['tenant-a', 'tenant-b'] as $tenantId) {
            $driveAdmissionTenantShares->setShareOfTenant($tenantId, new DriveTenantShare(DriveTenantShare::POOL_WEB, 0, 1));
        }
        $admittedCount = 0;
        while ($previewSlotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_PREVIEW, 'tenant-a', $driveAdmissionTenantShares) !== null) {
            $admittedCount++;
        }
        $this->assertSame(48, $admittedCount, '75 % of the 64 slots (reads beyond the 24 children wait in the pool\'s queue): a page of 40 tiles is admitted whole');
        $this->assertNotNull($previewSlotFile->admitCallOfClass(DriveAdmissionSlotFile::CALL_CLASS_PREVIEW, 'tenant-b', $driveAdmissionTenantShares));
    }

    protected function createPreviewSlotFile(int $slotCount): DriveAdmissionSlotFile
    {
        return new DriveAdmissionSlotFile($this->directory . '/preview-slots', $slotCount, null, 900, $this->directory . '/proc', 0, 0, DriveAdmissionSlotFile::LANE_PREVIEW);
    }
}
