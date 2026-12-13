<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchRun;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use DDD\Domain\CloudDrive\Services\Server\DriveSearchService;
use DDD\Infrastructure\Libs\Config;
use PHPUnit\Framework\TestCase;

/** The stages of a search as Server-Timing, one run serving page, counts and facets, the enrichment budget */
class DriveSearchLatencyTest extends TestCase
{
    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

    public function testTheStagesAreAnsweredAsServerTiming(): void
    {
        $this->assertSame(
            'spaces;dur=2, run;dur=120, total;dur=130, content-names;dur=3, content-embed;dur=40, content-index;dur=12',
            DriveSearchService::buildServerTiming(['spaces' => 2, 'run' => 120, 'total' => 130], 'names=3 embed=40 index=12 total=118')
        );
    }

    public function testARunOfTheCountingLimitServesCountsAndFacets(): void
    {
        $driveContentSearchRun = new DriveContentSearchRun();
        $driveContentSearchRun->isCandidateLimitReached = true;
        $driveContentSearchRun->candidateLimit = DriveContentSearchService::MIN_CANDIDATES;
        $this->assertFalse(DriveSearchService::isRunComplete($driveContentSearchRun), 'a page run stopped at 100: counted again');
        $driveContentSearchRun->candidateLimit = DriveContentSearchService::MAX_CANDIDATES;
        $this->assertTrue(DriveSearchService::isRunComplete($driveContentSearchRun), 'a run of 400 is what a counting run would be');
        $driveContentSearchRun->isCandidateLimitReached = false;
        $driveContentSearchRun->candidateLimit = DriveContentSearchService::MIN_CANDIDATES;
        $this->assertTrue(DriveSearchService::isRunComplete($driveContentSearchRun));
    }

    public function testTheEnrichmentBudget(): void
    {
        $this->assertFalse(DriveContentSearchService::isEnrichmentBudgetSpent(1499));
        $this->assertTrue(DriveContentSearchService::isEnrichmentBudgetSpent(DriveContentSearchService::DEFAULT_ENRICHMENT_BUDGET_MILLISECONDS));
        Config::overrideSettingForTest('CloudDrive.Server.settings.search.enrichmentBudgetMilliseconds', 0);
        $this->assertFalse(DriveContentSearchService::isEnrichmentBudgetSpent(60000), '0 = no budget');
    }
}
