<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidate;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidates;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchOutcome;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchDayWindow;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveQdrantContentIndex;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use DDD\Domain\CloudDrive\Services\Server\DriveSearchSpellingService;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Release 2 of the ranking: the weak-separation guard of meaning (with the field numbers), description-only hits and
 * compounds, translated terms, the spelling pick, the meaning sentence and the fixed periods.
 */
class DriveContentSearchReleaseTwoRankingTest extends TestCase
{
    public function testUniformMeaningScoresOfTheFieldAreWeak(): void
    {
        // "auge" in one folder: three meaning hits at 0.016; across the space 43 from 0.016 down to 0.010
        $this->assertTrue(DriveContentSearchService::isMeaningSeparationWeak([0.016, 0.016, 0.016], 0.1, 0.0));
        $spaceScores = [];
        for ($rank = 0; $rank < 43; ++$rank) {
            $spaceScores[] = 0.016 - $rank * (0.006 / 42);
        }
        $this->assertTrue(DriveContentSearchService::isMeaningSeparationWeak($spaceScores, 0.1, 0.0));
        // a clear winner stands apart; a single hit is judged by the floor alone
        $this->assertFalse(DriveContentSearchService::isMeaningSeparationWeak([0.62, 0.41, 0.40, 0.40, 0.39], 0.1, 0.35));
        $this->assertFalse(DriveContentSearchService::isMeaningSeparationWeak([0.5], 0.1, 0.35));
        $this->assertTrue(DriveContentSearchService::isMeaningSeparationWeak([0.33], 0.1, 0.35), 'below the floor');
        $this->assertTrue(DriveContentSearchService::isMeaningSeparationWeak([0.62, 0.61, 0.60, 0.60, 0.59], 0.1, 0.35), 'close together');
    }

    public function testOnlyLongQueriesAreCorrectedOverTheirTranslations(): void
    {
        $this->assertTrue(DriveSearchOutcome::isLongEnoughToCorrectOverTranslations('lernkatren'));
        $this->assertTrue(DriveSearchOutcome::isLongEnoughToCorrectOverTranslations('frühjarsaktion'));
        $this->assertFalse(DriveSearchOutcome::isLongEnoughToCorrectOverTranslations('zahn'));
        $this->assertFalse(DriveSearchOutcome::isLongEnoughToCorrectOverTranslations('lernkatren bio'));
        $this->assertFalse(DriveSearchOutcome::isLongEnoughToCorrectOverTranslations(' - '));
    }

    public function testOnlyMeaningHitsCloseTogetherGoBelowTheCut(): void
    {
        $settings = DriveContentIndexSettings::fromArray([]);
        $this->assertSame(0.15, $settings->meaningUncertainMinSpread);
        $this->assertSame(0.0, $settings->meaningUncertainBestScoreFloor);
        $uniform = DriveContentSearchCandidates::fromCandidates([
            $this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_MEANING, 0.46),
            $this->buildCandidate(2, DriveContentSearchHit::RANK_CLASS_MEANING, 0.46),
            $this->buildCandidate(3, DriveContentSearchHit::RANK_CLASS_MEANING, 0.45),
        ]);
        $this->assertTrue(DriveContentSearchService::markUncertainMeaningHitsBelowCut($uniform, $settings));
        // from 3.15.5 the closest one stays as a guess (`meaningUncertainGuessHits` 1), the rest goes below the cut
        $this->assertSame([false, true, true], array_map(static fn ($candidate): bool => $candidate->hit->isBelowCut, array_values($uniform->getElements())));
        // one match standing apart from the noise below the cut stays
        $standsApart = DriveContentSearchCandidates::fromCandidates([
            $this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_MEANING, 0.62),
            $this->buildCandidate(2, DriveContentSearchHit::RANK_CLASS_MEANING, 0.41, isBelowCut: true),
            $this->buildCandidate(3, DriveContentSearchHit::RANK_CLASS_MEANING, 0.40, isBelowCut: true),
            $this->buildCandidate(4, DriveContentSearchHit::RANK_CLASS_MEANING, 0.40, isBelowCut: true),
            $this->buildCandidate(5, DriveContentSearchHit::RANK_CLASS_MEANING, 0.39, isBelowCut: true),
        ]);
        $this->assertFalse(DriveContentSearchService::markUncertainMeaningHitsBelowCut($standsApart, $settings));
        $this->assertFalse(array_values($standsApart->getElements())[0]->hit->isBelowCut);
        // the field: a hit above the cut no better than the 32 below it
        $noise = [$this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_MEANING, 0.46)];
        for ($nodeId = 2; $nodeId <= 33; ++$nodeId) {
            $noise[] = $this->buildCandidate($nodeId, DriveContentSearchHit::RANK_CLASS_MEANING, 0.455 - $nodeId * 0.0005, isBelowCut: true);
        }
        $this->assertTrue(DriveContentSearchService::markUncertainMeaningHitsBelowCut(DriveContentSearchCandidates::fromCandidates($noise), $settings));
        // a words hit above the cut: the meaning hits stay as the quality cut left them
        $mixed = DriveContentSearchCandidates::fromCandidates([
            $this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_ALL_WORDS, null),
            $this->buildCandidate(2, DriveContentSearchHit::RANK_CLASS_MEANING, 0.46),
        ]);
        $this->assertFalse(DriveContentSearchService::markUncertainMeaningHitsBelowCut($mixed, $settings));
        $this->assertFalse(array_values($mixed->getElements())[1]->hit->isBelowCut);
        $configured = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningUncertainMinSpread' => 0.0, 'meaningUncertainBestScoreFloor' => 0.0]]);
        $this->assertFalse(DriveContentSearchService::markUncertainMeaningHitsBelowCut(DriveContentSearchCandidates::fromCandidates([$this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_MEANING, 0.46)]), $configured), 'switched off');
    }

    public function testDescriptionOnlyWordsAndCompoundsAreToldApart(): void
    {
        $factsHit = $this->buildIndexHit(7, 'FACTS');
        $contentHit = $this->buildIndexHit(7, 'CONTENT');
        $generatedPicture = $this->buildNode('body knee.png', 'A hand-drawn vocabulary card of a knee, soft colours');
        $this->assertTrue(DriveContentSearchService::isFactsOnlyWordsHit($generatedPicture, $factsHit, ['hand']));
        $this->assertFalse(DriveContentSearchService::isFactsOnlyWordsHit($generatedPicture, $contentHit, ['hand']), 'found in the text');
        $this->assertFalse(DriveContentSearchService::isFactsOnlyWordsHit($this->buildNode('hand.png', 'A hand'), $factsHit, ['hand']), 'the name holds it');
        $this->assertFalse(DriveContentSearchService::holdsWholeWords(DriveNode::foldName('A hand-drawn card'), ['hand']));
        $this->assertFalse(DriveContentSearchService::holdsWholeWords(DriveNode::foldName('handwerk'), ['hand']));
        $this->assertTrue(DriveContentSearchService::holdsWholeWords(DriveNode::foldName('Die Hand, gezeichnet.'), ['hand']));
        $this->assertTrue(DriveContentSearchService::holdsWholeWords(DriveNode::foldName('Ärger und Hand'), ['arger', 'hand']));
        $this->assertTrue(DriveContentSearchService::holdsTokensAsParts(DriveNode::foldName('A hand-drawn card'), ['hand']));
        $this->assertFalse(DriveContentSearchService::holdsTokensAsParts('', ['bicycle']), 'a machine caption is no description');
        $this->assertTrue(in_array(DriveContentSearchHit::RANK_CLASS_DESCRIPTION_WORDS, DriveContentSearchHit::RANK_CLASSES, true));
        $this->assertGreaterThan(array_search(DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, DriveContentSearchHit::RANK_CLASSES, true), array_search(DriveContentSearchHit::RANK_CLASS_DESCRIPTION_WORDS, DriveContentSearchHit::RANK_CLASSES, true));
        $this->assertLessThan(array_search(DriveContentSearchHit::RANK_CLASS_MEANING, DriveContentSearchHit::RANK_CLASSES, true), array_search(DriveContentSearchHit::RANK_CLASS_DESCRIPTION_WORDS, DriveContentSearchHit::RANK_CLASSES, true));
    }

    public function testDescriptionHitsGoBelowTheCutBesideNameOrTextHits(): void
    {
        $settings = DriveContentIndexSettings::fromArray([]);
        $candidates = DriveContentSearchCandidates::fromCandidates([
            $this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_EXACT_NAME, null),
            $this->buildCandidate(2, DriveContentSearchHit::RANK_CLASS_DESCRIPTION_WORDS, null),
        ]);
        DriveContentSearchService::markHitsBelowQualityCut($candidates, $settings);
        $this->assertTrue(array_values($candidates->getElements())[1]->hit->isBelowCut);
        $alone = DriveContentSearchCandidates::fromCandidates([$this->buildCandidate(2, DriveContentSearchHit::RANK_CLASS_DESCRIPTION_WORDS, null)]);
        DriveContentSearchService::markHitsBelowQualityCut($alone, $settings);
        $this->assertFalse(array_values($alone->getElements())[0]->hit->isBelowCut, 'the only hits there are');
        $compound = DriveContentSearchCandidates::fromCandidates([$this->buildCandidate(3, DriveContentSearchHit::RANK_CLASS_DESCRIPTION_WORDS, null, true)]);
        DriveContentSearchService::markHitsBelowQualityCut($compound, $settings);
        $this->assertTrue(array_values($compound->getElements())[0]->hit->isBelowCut, 'a compound alone is no hit');
    }

    public function testTranslatedTermsAreCleanedAndFoundInFacts(): void
    {
        $this->assertSame(['eye', 'eyes'], DriveContentSearchService::normalizeTranslatedTerms([' eye ', 'Auge', 'EYE', 'eyes', ''], 'auge'));
        $this->assertCount(6, DriveContentSearchService::normalizeTranslatedTerms(['a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'a7'], 'x'));
        $this->assertSame([], DriveContentSearchService::normalizeTranslatedTerms([str_repeat('x', 61)], 'auge'));
        $this->assertSame('eye', DriveContentSearchService::findTranslatedTermOfNode($this->buildNode('body-eye (2).png'), ['eye', 'eyes']));
        $this->assertNull(DriveContentSearchService::findTranslatedTermOfNode($this->buildNode('body ear.png'), ['eye']));
    }

    public function testSpellingPicksTheClosestNameWord(): void
    {
        $this->assertSame('lernkarten', DriveSearchSpellingService::findClosestWord('lernkraten', ['lernkarten.typ', 'body knee.png']));
        $this->assertNull(DriveSearchSpellingService::findClosestWord('quantenphysik', ['lernkarten.typ', 'scan-a.pdf']));
    }

    public function testMeaningSentenceAndCosine(): void
    {
        $sentences = DriveContentSearchService::splitIntoSentences('Erstens kurz. Die Wärmepumpe läuft seit Montag wieder. Noch ein weiterer Satz hier.');
        $this->assertSame(['Erstens kurz. Die Wärmepumpe läuft seit Montag wieder.', 'Noch ein weiterer Satz hier.'], $sentences, 'a short sentence joins the next');
        $this->assertEqualsWithDelta(1.0, DriveContentSearchService::findCosineSimilarity([1.0, 0.0], [2.0, 0.0]), 1e-9);
        $this->assertEqualsWithDelta(0.0, DriveContentSearchService::findCosineSimilarity([1.0, 0.0], [0.0, 1.0]), 1e-9);
        $driveContentSearchHit = new DriveContentSearchHit();
        $driveContentSearchHit->passage = 'Erstens. Die Wärmepumpe läuft.';
        DriveContentSearchService::setMeaningMatchInPassage($driveContentSearchHit, 'Die Wärmepumpe läuft.');
        $this->assertSame('Die Wärmepumpe läuft.', $driveContentSearchHit->meaningMatchText);
        $this->assertSame(9, $driveContentSearchHit->meaningMatchStart);
    }

    public function testRecentPeriodsStartOnLocalDays(): void
    {
        // Sunday 2026-12-13 10:00 UTC
        $driveSearchDayWindows = DriveSearchDayWindow::createRecentPeriodWindows(new DateTimeZone('Europe/Berlin'), 1797156000);
        $firstDaysByPeriod = [];
        foreach ($driveSearchDayWindows->getElements() as $driveSearchDayWindow) {
            $firstDaysByPeriod[$driveSearchDayWindow->period] = (string)$driveSearchDayWindow->firstDay;
        }
        $this->assertSame([
            DriveSearchDayWindow::PERIOD_TODAY => '2026-12-13',
            DriveSearchDayWindow::PERIOD_LAST_7_DAYS => '2026-12-07',
            DriveSearchDayWindow::PERIOD_LAST_30_DAYS => '2026-11-14',
            DriveSearchDayWindow::PERIOD_THIS_YEAR => '2026-01-01',
        ], $firstDaysByPeriod);
    }

    protected function buildNode(string $name, ?string $description = null): DriveNode
    {
        $driveNode = new DriveNode();
        $driveNode->name = $name;
        $driveNode->description = $description;
        return $driveNode;
    }

    protected function buildIndexHit(int $driveNodeId, string $kind, ?float $denseScore = null): DriveIndexHit
    {
        $payload = ['tenantId' => 't', 'driveNodeId' => $driveNodeId, 'driveSpaceId' => 1, 'kind' => $kind];
        $driveIndexHits = DriveQdrantContentIndex::fuseRankings(
            $denseScore !== null ? [['id' => 'd' . $driveNodeId, 'score' => $denseScore, 'payload' => $payload]] : [],
            $denseScore === null ? [['id' => 's' . $driveNodeId, 'score' => 2.0, 'payload' => $payload]] : [],
            10,
            't'
        );
        return array_values($driveIndexHits->getElements())[0];
    }

    protected function buildCandidate(int $driveNodeId, string $rankClass, ?float $denseScore, bool $isPartialWordMatch = false, bool $isBelowCut = false): DriveContentSearchCandidate
    {
        $driveContentSearchHit = new DriveContentSearchHit();
        $driveContentSearchHit->isBelowCut = $isBelowCut;
        $driveContentSearchHit->driveNodeId = $driveNodeId;
        $driveContentSearchHit->rankClass = $rankClass;
        $driveContentSearchHit->isPartialWordMatch = $isPartialWordMatch;
        return DriveContentSearchCandidate::create($driveContentSearchHit, $denseScore !== null ? $this->buildIndexHit($driveNodeId, 'CONTENT', $denseScore) : null, $rankClass === DriveContentSearchHit::RANK_CLASS_MEANING ? 0.0 : 1.0);
    }
}
