<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRecognizedFilter;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchQueryUnderstanding;
use DDD\Domain\CloudDrive\Services\Server\DriveSearchQueryUnderstandingService;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Query understanding: type words, wildcards and time words of the configured languages become filters with the
 * words they took; a declined filter leaves its words as text; days are whole days in the caller's time zone.
 */
class DriveSearchQueryUnderstandingTest extends TestCase
{
    /** Sunday 2026-12-13, 10:00 UTC */
    protected const int NOW = 1797156000;

    public function testTypeWordsAndTimeWordsBecomeFilters(): void
    {
        $understanding = $this->understand('rechnung pdf letzte woche');
        $this->assertSame('rechnung', $understanding->remainingQuery);
        $this->assertSame(['PDF'], $understanding->kinds);
        $this->assertSame(['2026-11-30', '2026-12-06'], [$understanding->changedSince?->format('Y-m-d'), $understanding->changedUntil?->format('Y-m-d')]);
        $this->assertSame(['changed:2026-11-30..2026-12-06/letzte woche/TIME_WORD', 'kinds:PDF/pdf/TYPE_WORD'], $this->describeFilters($understanding));
    }

    public function testWordsMatchFoldedAndInEveryConfiguredLanguage(): void
    {
        $understanding = $this->understand('Präsentationen Heute Folien');
        $this->assertSame('', $understanding->remainingQuery);
        $this->assertSame(['PRESENTATION'], $understanding->kinds, 'one kind, taken by two words');
        $this->assertSame('2026-12-13', $understanding->changedSince?->format('Y-m-d'));
        $this->assertSame(['IMAGE'], $this->understand('photos', ['de'])->kinds, 'English always');
        $this->assertSame([], $this->understand('imagenes', ['de'])->kinds, 'Spanish only when configured');
        $this->assertSame(['IMAGE'], $this->understand('imagenes', ['es'])->kinds);
    }

    public function testWildcardsNameAKindOrStayText(): void
    {
        $understanding = $this->understand('*.xlsx budget');
        $this->assertSame(['SPREADSHEET'], $understanding->kinds);
        $this->assertSame(['kinds:SPREADSHEET/*.xlsx/WILDCARD'], $this->describeFilters($understanding));
        $this->assertSame('urlaub mp4', $this->understand('urlaub *.mp4')->remainingQuery, 'a family without kind: its extension stays as text');
        $this->assertSame('budget', $this->understand('budget *')->remainingQuery);
    }

    public function testRecentDaysAndCalendarPeriods(): void
    {
        $this->assertSame(['2026-11-14', '2026-12-13'], $this->findDays('last 30 days'));
        $this->assertSame(['2026-12-12', '2026-12-12'], $this->findDays('gestern'));
        $this->assertSame(['2026-11-01', '2026-11-30'], $this->findDays('letzten monat'));
        $this->assertSame(['2025-01-01', '2025-12-31'], $this->findDays('last year'));
        $this->assertSame(['2026-12-07', '2026-12-13'], $this->findDays('diese woche'));
        // 10:00 UTC is already the next day at UTC+14
        $understanding = (new DriveSearchQueryUnderstandingService())->understandQuery('today', [], ['en'], new DateTimeZone('Pacific/Kiritimati'), self::NOW);
        $this->assertSame('2026-12-14', $understanding->changedSince?->format('Y-m-d'));
    }

    public function testADeclinedFilterLeavesItsWordsAsText(): void
    {
        $understanding = (new DriveSearchQueryUnderstandingService())->understandQuery('rechnung pdf heute', ['kinds:PDF', 'changed:2026-12-13..2026-12-13'], ['de'], new DateTimeZone('UTC'), self::NOW);
        $this->assertSame('rechnung pdf heute', $understanding->remainingQuery);
        $this->assertSame([], $understanding->kinds);
        $this->assertNull($understanding->changedSince);
        $this->assertNull($understanding->recognizedFilters);
    }

    public function testAnExplicitFilterTurnsTheRecognitionOff(): void
    {
        $understanding = (new DriveSearchQueryUnderstandingService())->understandQuery('pdf heute', [], ['de'], new DateTimeZone('UTC'), self::NOW, false, false);
        $this->assertSame('pdf heute', $understanding->remainingQuery);
        $this->assertFalse($understanding->hasRecognizedFilters());
    }

    /** @param string[] $languages */
    protected function understand(string $query, array $languages = ['de', 'en']): DriveSearchQueryUnderstanding
    {
        return (new DriveSearchQueryUnderstandingService())->understandQuery($query, [], $languages, new DateTimeZone('Europe/Berlin'), self::NOW);
    }

    /** @return string[] */
    protected function findDays(string $query): array
    {
        $understanding = $this->understand($query);
        return [$understanding->changedSince?->format('Y-m-d'), $understanding->changedUntil?->format('Y-m-d')];
    }

    /** @return string[] */
    protected function describeFilters(DriveSearchQueryUnderstanding $understanding): array
    {
        $descriptions = array_map(static fn (DriveSearchRecognizedFilter $filter): string => $filter->buildDeclineKey() . '/' . $filter->queryText . '/' . $filter->recognizedAs, array_values($understanding->recognizedFilters?->getElements() ?? []));
        sort($descriptions);
        return $descriptions;
    }
}
