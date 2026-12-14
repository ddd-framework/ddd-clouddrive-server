<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveFileFamily;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidate;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidates;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use PHPUnit\Framework\TestCase;

/**
 * Field retest of 3.14.0: a question over scanned word lists. "Was gibt es bei der Aktion im Frühling zu gewinnen?"
 * found the campaign notes (markdown) by meaning; four scans holding the word "Aktion" pushed them out of sight and
 * made the meaning look like noise. Synthetic similarities shaped like the field case.
 */
class DriveSearchFieldRetestSixTest extends TestCase
{
    public const string SPRING_QUESTION = 'Was gibt es bei der Aktion im Frühling zu gewinnen?';

    public const string AUTUMN_QUESTION = 'Präsentation zur Herbstaktion';

    public const string BREAD_QUERY = 'Brot backen in der Nacht';

    public function testALongQueryIsAQuestionAndKeywordsAreNot(): void
    {
        $this->assertTrue(DriveContentSearchService::isQuestionQuery(self::SPRING_QUESTION));
        $this->assertFalse(DriveContentSearchService::isQuestionQuery('Bild von einem wütenden Kind'), 'keywords with articles');
        $this->assertFalse(DriveContentSearchService::isQuestionQuery(self::BREAD_QUERY), 'keywords with articles');
        $this->assertTrue(DriveContentSearchService::isQuestionQuery('Wo finde ich die Präsentation zur Herbstaktion?'));
        $this->assertFalse(DriveContentSearchService::isQuestionQuery(self::AUTUMN_QUESTION), 'three words: keywords');
        $this->assertFalse(DriveContentSearchService::isQuestionQuery('Frühjahrsaktion gewinnen'));
        $this->assertFalse(DriveContentSearchService::isQuestionQuery('e-bike leasing'));
    }

    public function testScansHoldingOneWordOfAQuestionDoNotMakeItsMeaningLookLikeNoise(): void
    {
        $settings = DriveContentIndexSettings::fromArray([]);
        // the notes hold "gewinnen", the scans "Aktion": both found by words too; the rest by meaning only
        $rows = [[0.62, true], [0.61, true], [0.61, true], [0.60, true], [0.60, true], [0.50, false], [0.48, false], [0.47, false], [0.46, false], [0.45, false]];
        $this->assertFalse(DriveContentSearchService::markUncertainMeaningHitsBelowCut($this->buildMeaningCandidates($rows), $settings, true), 'question: the noise is read over meaning-only candidates');
        $this->assertTrue(DriveContentSearchService::markUncertainMeaningHitsBelowCut($this->buildMeaningCandidates($rows), $settings), 'keywords: unchanged');
        // a question whose meaning-only candidates are as close as the best: still uncertain
        $uniform = [[0.52, true], [0.51, false], [0.51, false], [0.50, false], [0.50, false], [0.50, false]];
        $this->assertTrue(DriveContentSearchService::markUncertainMeaningHitsBelowCut($this->buildMeaningCandidates($uniform), $settings, true));
    }

    /**
     * "Brot backen in der Nacht" found 8 pictures of the body (tummy, back, neck) and a text by meaning, not uncertain;
     * like "e-bike leasing" it must answer uncertain or nothing. Their similarities stand apart enough for the spread
     * guard: the meaning floor (`qualityCut.meaningFloor`, off by default from 3.15.2, 0.48 in 3.15.1 only; tuned from the answer's
     * `meaningSimilarity`) is the rule for it.
     */
    public function testBreadBakingAtNightIsUncertainOnceTheMeaningFloorIsSet(): void
    {
        // shaped like the field: one hit somewhat above a flat rest, none sharing a word
        $rows = [[0.47, false], [0.42, false], [0.41, false], [0.41, false], [0.40, false], [0.40, false], [0.39, false], [0.39, false]];
        // from 3.15.5 (spread 0.15) the spread makes it uncertain, the closest picture stays as a guess
        $spreadOnly = $this->buildMeaningCandidates($rows);
        $this->assertTrue(DriveContentSearchService::markUncertainMeaningHitsBelowCut($spreadOnly, DriveContentIndexSettings::fromArray([])), 'uncertain by the spread');
        $this->assertSame(1, count(array_filter($spreadOnly->getElements(), static fn (DriveContentSearchCandidate $driveContentSearchCandidate): bool => !$driveContentSearchCandidate->hit->isBelowCut)), 'one guess');
        $floored = $this->buildMeaningCandidates($rows);
        $settings = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloor' => 0.5]]);
        $isBelowFloor = DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($floored, $settings, ['brot', 'backen', 'nacht']);
        $this->assertTrue($isBelowFloor || DriveContentSearchService::markUncertainMeaningHitsBelowCut($floored, $settings), 'uncertain');
        $this->assertSame(0, count(array_filter($floored->getElements(), static fn (DriveContentSearchCandidate $driveContentSearchCandidate): bool => !$driveContentSearchCandidate->hit->isBelowCut)), 'nothing above the cut');
        // the same floor keeps a real meaning answer ("Bild von einem wütenden Kind" -> feel-anger.png)
        $real = $this->buildMeaningCandidates([[0.58, false], [0.44, false], [0.42, false]]);
        $this->assertFalse(DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($real, $settings, ['bild', 'wutenden', 'kind']));
    }

    public function testFoundByMeaningMarkdownNotesAndCodeRankLikeAnyDocument(): void
    {
        $this->assertSame(1, DriveContentSearchService::findMatchedPartOrder($this->buildPassageCandidate(DriveContentSearchHit::RANK_CLASS_MEANING, DriveFileFamily::FAMILY_TEXT, 'md')), 'kampagnen-notizen.md');
        $this->assertSame(1, DriveContentSearchService::findMatchedPartOrder($this->buildPassageCandidate(DriveContentSearchHit::RANK_CLASS_MEANING, DriveFileFamily::FAMILY_PDF, 'pdf')), 'rel-6.pdf');
        $this->assertSame(1, DriveContentSearchService::findMatchedPartOrder($this->buildPassageCandidate(DriveContentSearchHit::RANK_CLASS_MEANING, DriveFileFamily::FAMILY_CODE, 'css')), 'by meaning code is ordered by its similarity too (3.15.3)');
        $this->assertSame(2, DriveContentSearchService::findMatchedPartOrder($this->buildPassageCandidate(DriveContentSearchHit::RANK_CLASS_ALL_WORDS, DriveFileFamily::FAMILY_TEXT, 'md')), 'a literal hit in markup stays last ("zahn")');
    }

    /** @param array<int, array{0: float, 1: bool}> $similaritiesAndWordMatches (method-local test rows) */
    protected function buildMeaningCandidates(array $similaritiesAndWordMatches): DriveContentSearchCandidates
    {
        $candidates = [];
        foreach ($similaritiesAndWordMatches as $index => [$similarity, $isSparseMatch]) {
            $driveContentSearchHit = new DriveContentSearchHit();
            $driveContentSearchHit->driveNodeId = $index + 1;
            $driveContentSearchHit->rankClass = DriveContentSearchHit::RANK_CLASS_MEANING;
            $driveContentSearchHit->meaningSimilarity = $similarity;
            $driveIndexHit = new DriveIndexHit();
            $driveIndexHit->payload = DriveIndexPointPayload::fromEnginePayload(['tenantId' => 't', 'driveNodeId' => $index + 1, 'driveSpaceId' => 1, 'kind' => 'CONTENT']);
            $driveIndexHit->isDenseMatch = true;
            $driveIndexHit->isSparseMatch = $isSparseMatch;
            $driveIndexHit->denseScore = $similarity;
            $candidates[] = DriveContentSearchCandidate::create($driveContentSearchHit, $driveIndexHit, 0.0);
        }
        return DriveContentSearchCandidates::fromCandidates($candidates);
    }

    protected function buildPassageCandidate(string $rankClass, string $family, string $extension): DriveContentSearchCandidate
    {
        $driveContentSearchHit = new DriveContentSearchHit();
        $driveContentSearchHit->driveNodeId = 1;
        $driveContentSearchHit->rankClass = $rankClass;
        $driveContentSearchHit->matchedPart = DriveContentSearchHit::MATCHED_PART_PASSAGE;
        $driveIndexHit = new DriveIndexHit();
        $driveIndexHit->payload = DriveIndexPointPayload::fromEnginePayload(['tenantId' => 't', 'driveNodeId' => 1, 'driveSpaceId' => 1, 'kind' => 'CONTENT', 'family' => $family, 'extension' => $extension]);
        return DriveContentSearchCandidate::create($driveContentSearchHit, $driveIndexHit, 1.0);
    }
}
