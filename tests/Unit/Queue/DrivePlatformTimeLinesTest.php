<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Queue;

use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueControlEvent;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueuePhaseReport;
use DDD\Domain\CloudDrive\Services\Server\DriveQueueConsumerService;
use PHPUnit\Framework\TestCase;

/**
 * Whose time a phase spends (the platform's: the control store; else the named lease's tenant's) survives the phase
 * pipe and the control event file, so a kill on the control store counts for no tenant (review finding).
 */
class DrivePlatformTimeLinesTest extends TestCase
{
    protected const string LEASE_ID = '00000000-0000-4000-8000-000000000001';

    public function testThePhaseLineCarriesThePlatformsTime(): void
    {
        $platformReport = DriveQueuePhaseReport::fromLine(DriveQueuePhaseReport::create(DriveQueueConsumerService::PHASE_ACK, 'drive_ingest', self::LEASE_ID, 1700000000, true)->toLine());
        $this->assertTrue($platformReport?->isPlatformTime);
        $this->assertSame(self::LEASE_ID, $platformReport->leaseId, 'the lease stays named');
        $tenantReport = DriveQueuePhaseReport::fromLine(DriveQueuePhaseReport::create(DriveQueueConsumerService::PHASE_ACK, 'drive_ingest', self::LEASE_ID, 1700000000)->toLine());
        $this->assertFalse($tenantReport?->isPlatformTime);
        $this->assertFalse(DriveQueuePhaseReport::fromLine('ACK drive_ingest ' . self::LEASE_ID . ' 1700000000')?->isPlatformTime, 'a line without the mark: the tenant\'s time');
        $this->assertNull(DriveQueuePhaseReport::fromLine('ACK drive_ingest ' . self::LEASE_ID . ' 1700000000 X'), 'only the platform mark is a fifth field');
    }

    public function testTheControlEventLineCarriesThePlatformsTime(): void
    {
        $platformKill = DriveQueueControlEvent::fromLine(DriveQueueControlEvent::createKill('host:drive_ingest', 'drive_ingest', DriveQueueConsumerService::PHASE_FETCH, self::LEASE_ID, true)->toLine());
        $this->assertTrue($platformKill?->isPlatformTime);
        $legacyLine = json_encode(['eventUuid' => self::LEASE_ID, 'consumerId' => 'host:drive_ingest', 'queueName' => 'drive_ingest', 'phase' => 'FETCH', 'leaseId' => self::LEASE_ID, 'occurredAt' => 1700000000]);
        $this->assertFalse(DriveQueueControlEvent::fromLine((string)$legacyLine)?->isPlatformTime, 'an event written before the field: the tenant\'s time');
    }
}
