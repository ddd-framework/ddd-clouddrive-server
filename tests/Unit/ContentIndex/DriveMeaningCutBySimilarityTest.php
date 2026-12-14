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

    public function testAWeakSpreadKeepsAMeaningfulBestAndStillEmptiesAWeakOne(): void
    {
        // the field's question in all places (one space showed 44 hits, all places none): best 0.5129, a weak spread
        $question = [0.5129, 0.5055, 0.4983, 0.4933, 0.4913, 0.4911, 0.49, 0.4897, 0.4889, 0.4878, 0.4874, 0.4866, 0.4864, 0.4837, 0.4834, 0.4817, 0.4812, 0.4804, 0.4802, 0.4792];
        $driveContentSearchRun = static::buildMeaningRun($question);
        $driveContentSearchRun->isQuestion = true;
        DriveContentSearchService::markQualityCutOfRun($driveContentSearchRun, DriveContentIndexSettings::fromArray([]));
        $this->assertTrue($driveContentSearchRun->isMeaningUncertain, 'still said');
        $this->assertFalse($driveContentSearchRun->candidates->getElements()[0]->hit->isBelowCut, 'the best stays above the cut');
        $this->assertSame(20, $driveContentSearchRun->countHitsAboveCut(), 'the normal relative cut: all within 0.05 of the best');
        // "geänderter Fahrplan am Dorfbahnhof": best 0.4023, below the bar: uncertain, the closest file as a guess (3.15.5;
        // it is the right one)
        $timetable = [0.4023, 0.3935, 0.3934, 0.3881, 0.3876, 0.3872, 0.3859, 0.3854, 0.3799, 0.3794, 0.3791, 0.3777];
        $driveContentSearchRun = static::buildMeaningRun($timetable);
        DriveContentSearchService::markQualityCutOfRun($driveContentSearchRun, DriveContentIndexSettings::fromArray([]));
        $this->assertTrue($driveContentSearchRun->isMeaningUncertain);
        $this->assertSame(1, $driveContentSearchRun->countHitsAboveCut());
        $this->assertFalse($driveContentSearchRun->candidates->getElements()[0]->hit->isBelowCut);
        // 0 restores the spread alone
        $driveContentSearchRun = static::buildMeaningRun($question);
        DriveContentSearchService::markQualityCutOfRun($driveContentSearchRun, DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningUncertainKeepMinSimilarity' => 0.0, 'meaningUncertainGuessHits' => 0]]));
        $this->assertSame(0, $driveContentSearchRun->countHitsAboveCut());
    }

    /** @param float[] $similarities */
    protected static function buildMeaningRun(array $similarities): DriveContentSearchRun
    {
        $rows = [];
        foreach ($similarities as $position => $similarity) {
            $rows[] = [$position + 1, DriveContentSearchHit::RANK_CLASS_MEANING, $similarity, 1.0];
        }
        $driveContentSearchRun = new DriveContentSearchRun();
        $driveContentSearchRun->candidates = static::buildCandidates($rows);
        return $driveContentSearchRun;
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
