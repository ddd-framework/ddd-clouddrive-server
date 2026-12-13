<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchDayWindow;
use DDD\Infrastructure\Base\DateTime\Date;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * The day filters and the facets' periods are whole days of the caller's zone, compared as stored times (3.15.3): a
 * file changed at 00:10 in Berlin (23:10 UTC the day before) is "today" for a caller in Berlin at every hour.
 */
class DriveDayBoundsInTheCallersTimeZoneTest extends TestCase
{
    protected string $defaultTimeZone;

    protected function setUp(): void
    {
        $this->defaultTimeZone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->defaultTimeZone);
    }

    public function testADayOfBerlinIsComparedAsItsUtcTimes(): void
    {
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->timeZone = 'Europe/Berlin';
        $day = Date::fromString('2026-12-14');
        $this->assertSame('2026-12-13 23:00:00', $driveNodeListQuery->buildStoredStartOfDay($day));
        $this->assertSame('2026-12-14 22:59:59', $driveNodeListQuery->buildStoredEndOfDay($day));
        // summer time: two hours
        $this->assertSame('2026-07-01 22:00:00', $driveNodeListQuery->buildStoredStartOfDay(Date::fromString('2026-07-02')));
    }

    public function testWithoutAZoneTheDayIsUtc(): void
    {
        $driveNodeListQuery = new DriveNodeListQuery();
        $this->assertSame('2026-12-14 00:00:00', $driveNodeListQuery->buildStoredStartOfDay(Date::fromString('2026-12-14')));
        $driveNodeListQuery->timeZone = 'Not/AZone';
        $this->assertSame('2026-12-14 23:59:59', $driveNodeListQuery->buildStoredEndOfDay(Date::fromString('2026-12-14')));
    }

    public function testAFileChangedAtTenPastMidnightInBerlinIsTodayAtElevenPmUtc(): void
    {
        $nowTimestamp = (int)strtotime('2026-12-13 23:30:00 UTC');
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->timeZone = 'Europe/Berlin';
        $todayWindow = DriveSearchDayWindow::createRecentPeriodWindows(new DateTimeZone('Europe/Berlin'), $nowTimestamp)->getElements()[0];
        $this->assertSame(DriveSearchDayWindow::PERIOD_TODAY, $todayWindow->period);
        $storedChangedTime = '2026-12-13 23:10:00';
        $this->assertGreaterThanOrEqual($driveNodeListQuery->buildStoredStartOfDay($todayWindow->firstDay), $storedChangedTime);
        $this->assertLessThanOrEqual($driveNodeListQuery->buildStoredEndOfDay($todayWindow->lastDay), $storedChangedTime);
    }
}
