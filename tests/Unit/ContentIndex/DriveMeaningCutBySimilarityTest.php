<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidate;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidates;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchRun;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use PHPUnit\Framework\TestCase;

/**
 * The cut of MEANING hits follows their similarity (3.15.3): a scanned word list holding one word of the query no
 * longer sets the bar of the meaning hits, and no MEANING hit above the cut is less similar than one below it.
 */
class DriveMeaningCutBySimilarityTest extends TestCase
{
    public function testAWordListHoldingOneWordNoLongerPutsTheClosestFileBelowTheCut(): void
    {
        // the field's "Spende von Spielmaterial durch den Elternverein": the right file at 0.4529, a scan holding "Spende"
        $driveContentSearchRun = new DriveContentSearchRun();
        $driveContentSearchRun->candidates = static::buildCandidates([
            [1, DriveContentSearchHit::RANK_CLASS_SOME_WORDS, 0.52, 0.34],
            [2, DriveContentSearchHit::RANK_CLASS_MEANING, 0.4529, 1.0],
            [3, DriveContentSearchHit::RANK_CLASS_MEANING, 0.34, 1.0],
            [4, DriveContentSearchHit::RANK_CLASS_MEANING, 0.335, 1.0],
        ]);
        DriveContentSearchService::markQualityCutOfRun($driveContentSearchRun, DriveContentIndexSettings::fromArray([]));
        $this->assertSame([2 => false, 3 => true, 4 => true], static::findBelowCutOfMeaningHits($driveContentSearchRun->candidates));
    }

    public function testTheMeaningHitsAboveTheCutAreTheClosestOnes(): void
    {
        $driveContentSearchCandidates = static::buildCandidates([
            [1, DriveContentSearchHit::RANK_CLASS_MEANING, 0.36, 1.0],
            [2, DriveContentSearchHit::RANK_CLASS_MEANING, 0.45, 1.0],
            [3, DriveContentSearchHit::RANK_CLASS_MEANING, 0.40, 1.0],
        ]);
        $driveContentSearchCandidates->getElements()[0]->hit->isBelowCut = false;
        $driveContentSearchCandidates->getElements()[1]->hit->isBelowCut = true;
        $driveContentSearchCandidates->getElements()[2]->hit->isBelowCut = true;
        DriveContentSearchService::markMeaningCutBySimilarity($driveContentSearchCandidates);
        $this->assertSame([1 => true, 2 => false, 3 => true], static::findBelowCutOfMeaningHits($driveContentSearchCandidates), 'one stays above: the closest');
    }

    /** @param array<int, array{0: int, 1: string, 2: float, 3: float}> $rows node id, class, similarity, word coverage (method-local test rows) */
    protected static function buildCandidates(array $rows): DriveContentSearchCandidates
    {
        $driveContentSearchCandidates = new DriveContentSearchCandidates();
        foreach ($rows as [$driveNodeId, $rankClass, $similarity, $wordCoverage]) {
            $driveContentSearchHit = new DriveContentSearchHit();
            $driveContentSearchHit->driveNodeId = $driveNodeId;
            $driveContentSearchHit->rankClass = $rankClass;
            $driveContentSearchHit->meaningSimilarity = $similarity;
            $driveIndexHit = new DriveIndexHit();
            $driveIndexHit->isDenseMatch = true;
            $driveIndexHit->isSparseMatch = $rankClass !== DriveContentSearchHit::RANK_CLASS_MEANING;
            $driveIndexHit->denseScore = $similarity;
            $driveContentSearchCandidates->add(DriveContentSearchCandidate::create($driveContentSearchHit, $driveIndexHit, $wordCoverage));
        }
        return $driveContentSearchCandidates;
    }

    /** @return array<int, bool> below the cut by node id (method-local) */
    protected static function findBelowCutOfMeaningHits(DriveContentSearchCandidates $driveContentSearchCandidates): array
    {
        $belowCutByNodeId = [];
        foreach ($driveContentSearchCandidates->getElements() as $driveContentSearchCandidate) {
            if ($driveContentSearchCandidate->hit->rankClass === DriveContentSearchHit::RANK_CLASS_MEANING) {
                $belowCutByNodeId[$driveContentSearchCandidate->hit->driveNodeId] = $driveContentSearchCandidate->hit->isBelowCut;
            }
        }
        ksort($belowCutByNodeId);
        return $belowCutByNodeId;
    }
}
