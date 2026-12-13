<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\Date;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Whole days of a recognised time word (first and last day inclusive, in the caller's time zone) and how many words
 * of the query it took
 */
class DriveSearchDayWindow extends ValueObject
{
    /** The fixed periods of the facets, as `DriveSearchFacets::RECENT_PERIODS` of the client names them */
    public const string PERIOD_TODAY = 'TODAY';

    public const string PERIOD_LAST_7_DAYS = 'LAST_7_DAYS';

    public const string PERIOD_LAST_30_DAYS = 'LAST_30_DAYS';

    public const string PERIOD_THIS_YEAR = 'THIS_YEAR';

    public ?Date $firstDay = null;

    public ?Date $lastDay = null;

    /** @var int The query words the time word took (0 for a window not read from a query) */
    public int $wordCount = 0;

    /** @var string|null The fixed period it stands for (`DriveSearchFacets::PERIOD_*`), null for a time word's window */
    public ?string $period = null;

    public static function create(string $firstDay, string $lastDay, int $wordCount = 0): static
    {
        $driveSearchDayWindow = new static();
        $driveSearchDayWindow->firstDay = Date::fromString($firstDay) ?: null;
        $driveSearchDayWindow->lastDay = Date::fromString($lastDay) ?: null;
        $driveSearchDayWindow->wordCount = $wordCount;
        return $driveSearchDayWindow;
    }

    /**
     * The windows of the fixed periods of the facets (TODAY, LAST_7_DAYS, LAST_30_DAYS, THIS_YEAR), each ending today
     * in the given time zone
     */
    public static function createRecentPeriodWindows(DateTimeZone $dateTimeZone, int $nowTimestamp): DriveSearchDayWindows
    {
        $today = (new DateTimeImmutable('@' . $nowTimestamp))->setTimezone($dateTimeZone);
        $firstDaysByPeriod = [
            self::PERIOD_TODAY => $today,
            self::PERIOD_LAST_7_DAYS => $today->modify('-6 days'),
            self::PERIOD_LAST_30_DAYS => $today->modify('-29 days'),
            self::PERIOD_THIS_YEAR => $today->setDate((int)$today->format('Y'), 1, 1),
        ];
        $driveSearchDayWindows = new DriveSearchDayWindows();
        foreach ($firstDaysByPeriod as $period => $firstDay) {
            $driveSearchDayWindow = static::create($firstDay->format('Y-m-d'), $today->format('Y-m-d'));
            $driveSearchDayWindow->period = $period;
            $driveSearchDayWindows->add($driveSearchDayWindow);
        }
        return $driveSearchDayWindows;
    }

    /** `Y-m-d..Y-m-d`, the value of a recognised `changed` filter */
    public function buildFilterValue(): string
    {
        return $this->firstDay?->format('Y-m-d') . '..' . $this->lastDay?->format('Y-m-d');
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)spl_object_id($this));
    }
}
