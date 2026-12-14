<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidate;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidates;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchRun;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveSparseTextEncoder;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use PHPUnit\Framework\TestCase;

/**
 * The quality cut replayed over recorded answers of a field set (`Fixtures/meaning-cut-replay.json`: 20 queries with a
 * right file, 10 related, 10 foreign; the similarities of the answer rows as recorded, Qwen3-Embedding-0.6B with its
 * query instruction). The calibration of 3.15.5 (`meaningMinScore` 0.37, `meaningUncertainMinSpread` 0.15,
 * `meaningUncertainGuessHits` 1, `meaningUncertainKeepMinSimilarity` 0.48) is the one these metrics hold for:
 *
 * - the right file on rank 1 and above the cut: 16 of 20 (3.15.3: 14). The four lost: two paraphrases whose file
 *   never says the query's words (rank 8 and past 50 by meaning: the embedder's limit), one at 0.368 (below the
 *   minimum: a foreign query reaches 0.363), one found by a word only in the recording (the index fault of 3.15.4);
 * - a foreign query: at most one hit above the cut, and then `isMeaningUncertain` (3.15.3: 4 of 10 broke it);
 * - related queries count as neither.
 *
 * The same metrics hold from 0.37 to 0.38 and from a spread of 0.13 to 0.2: the bars are not set on one query.
 */
class DriveMeaningCutReplayEvaluationTest extends TestCase
{
    public const int MIN_RIGHT_FILES_ON_TOP_ABOVE_CUT = 16;

    public function testTheShippedCutShowsTheRightFilesAndAtMostOneMarkedGuessForAForeignQuery(): void
    {
        [$rightOnTopCount, $foreignViolations] = static::evaluate(DriveContentIndexSettings::fromArray([]));
        $this->assertGreaterThanOrEqual(self::MIN_RIGHT_FILES_ON_TOP_ABOVE_CUT, $rightOnTopCount);
        $this->assertSame([], $foreignViolations);
    }

    public function testTheMetricsHoldAroundTheBars(): void
    {
        foreach ([['meaningMinScore' => 0.38], ['meaningUncertainMinSpread' => 0.13], ['meaningUncertainMinSpread' => 0.2], ['meaningUncertainKeepMinSimilarity' => 0.5]] as $qualityCut) {
            [$rightOnTopCount, $foreignViolations] = static::evaluate(DriveContentIndexSettings::fromArray(['qualityCut' => $qualityCut]));
            $this->assertGreaterThanOrEqual(self::MIN_RIGHT_FILES_ON_TOP_ABOVE_CUT, $rightOnTopCount, json_encode($qualityCut));
            $this->assertSame([], $foreignViolations, json_encode($qualityCut));
        }
    }

    public function testTheCutBefore3155FailedBothMetrics(): void
    {
        [$rightOnTopCount, $foreignViolations] = static::evaluate(DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningMinScore' => 0.32, 'meaningUncertainMinSpread' => 0.1, 'meaningUncertainGuessHits' => 0]]));
        $this->assertSame(14, $rightOnTopCount);
        $this->assertCount(4, $foreignViolations);
    }

    /**
     * The replay: each recorded answer's rows as candidates, the run's quality cut, then the metrics
     *
     * @return array{0: int, 1: string[]} right files on rank 1 above the cut, foreign queries breaking the rule (test-local)
     */
    protected static function evaluate(DriveContentIndexSettings $driveContentIndexSettings): array
    {
        $fixture = json_decode((string)file_get_contents(__DIR__ . '/Fixtures/meaning-cut-replay.json'), true);
        $rightOnTopCount = 0;
        $foreignViolations = [];
        foreach ($fixture['answers'] as $answer) {
            $driveContentSearchRun = new DriveContentSearchRun();
            $driveContentSearchRun->candidates = new DriveContentSearchCandidates();
            foreach ($answer['rows'] as $rowIndex => $row) {
                $driveContentSearchHit = new DriveContentSearchHit();
                $driveContentSearchHit->driveNodeId = $rowIndex + 1;
                $driveContentSearchHit->rankClass = $row['rankClass'];
                $driveContentSearchHit->meaningSimilarity = $row['similarity'];
                $driveIndexHit = new DriveIndexHit();
                $driveIndexHit->isDenseMatch = $row['similarity'] !== null;
                $driveIndexHit->denseScore = (float)($row['similarity'] ?? 0.0);
                $driveIndexHit->isSparseMatch = $row['rankClass'] !== DriveContentSearchHit::RANK_CLASS_MEANING;
                // the recording has no word coverage: a some-words hit holds half the words
                $driveContentSearchRun->candidates->add(DriveContentSearchCandidate::create($driveContentSearchHit, $driveIndexHit, $row['rankClass'] === DriveContentSearchHit::RANK_CLASS_SOME_WORDS ? 0.5 : 1.0));
            }
            $driveContentSearchRun->queryTokens = DriveSparseTextEncoder::findQueryContentTokens($answer['query']);
            $driveContentSearchRun->isQuestion = DriveContentSearchService::isQuestionQuery($answer['query']);
            DriveContentSearchService::markQualityCutOfRun($driveContentSearchRun, $driveContentIndexSettings);
            $candidates = array_values($driveContentSearchRun->candidates->getElements());
            $aboveCutCount = $driveContentSearchRun->countHitsAboveCut();
            if ($answer['kind'] === 'right' && $candidates !== [] && $answer['rows'][0]['name'] === $answer['target'] && !$candidates[0]->hit->isBelowCut) {
                $rightOnTopCount++;
            }
            if ($answer['kind'] === 'foreign' && !($aboveCutCount === 0 || ($aboveCutCount === 1 && $driveContentSearchRun->isMeaningUncertain))) {
                $foreignViolations[] = $answer['query'];
            }
        }
        return [$rightOnTopCount, $foreignViolations];
    }
}
