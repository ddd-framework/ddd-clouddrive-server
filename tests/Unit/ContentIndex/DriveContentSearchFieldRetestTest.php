<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\Captions\DriveBlobCaption;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidate;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidates;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchRun;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveQdrantContentIndex;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use PHPUnit\Framework\TestCase;

/**
 * The field retest of search release 2: translations match whole words only, weak meaning hits beside a word hit go
 * below the cut, a machine caption's words count as words.
 */
class DriveContentSearchFieldRetestTest extends TestCase
{
    public function testATranslationMatchesWholeWordsOnly(): void
    {
        // "ohr" translated to "ear": not a hit of "feel-fear.png"
        $this->assertNull(DriveContentSearchService::findTermHeldAsWords('feel-fear.png', ['ear']));
        $this->assertSame('ear', DriveContentSearchService::findTermHeldAsWords('body-ear.png', ['ear']));
        $this->assertSame('ear', DriveContentSearchService::findTermHeldAsWords('ear-ring.png', ['ear']), 'a part joined by a hyphen is a word of the index');
        $this->assertSame('eye drops', DriveContentSearchService::findTermHeldAsWords('Eye_Drops.pdf', ['eye drops']));
        $fear = new DriveNode();
        $fear->name = 'feel-fear.png';
        $fear->description = 'Fearful face';
        $this->assertNull(DriveContentSearchService::findTranslatedTermOfNode($fear, ['ear']));
    }

    public function testWeakMeaningHitsBesideATranslatedHitGoBelowTheCut(): void
    {
        $settings = DriveContentIndexSettings::fromArray([]);
        $this->assertSame(0.9, $settings->meaningBesideWordsMinShare);
        // "auge": the eye picture by translation (similarity 0.60), anger, ear and knee by meaning
        $candidates = DriveContentSearchCandidates::fromCandidates([
            $this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, 0.60),
            $this->buildCandidate(2, DriveContentSearchHit::RANK_CLASS_MEANING, 0.47),
            $this->buildCandidate(3, DriveContentSearchHit::RANK_CLASS_MEANING, 0.46),
            $this->buildCandidate(4, DriveContentSearchHit::RANK_CLASS_MEANING, 0.45),
            $this->buildCandidate(5, DriveContentSearchHit::RANK_CLASS_MEANING, 0.57),
        ]);
        DriveContentSearchService::markMeaningHitsBesideWordHitsBelowCut($candidates, $settings);
        $belowCutByNodeId = [];
        foreach ($candidates->getElements() as $candidate) {
            $belowCutByNodeId[$candidate->hit->driveNodeId] = $candidate->hit->isBelowCut;
        }
        $this->assertSame([1 => false, 2 => true, 3 => true, 4 => true, 5 => false], $belowCutByNodeId, 'only a meaning hit as close as the eye picture stays');
    }

    public function testWithoutASimilarityOfTheWordHitTheMeaningHitsMustStandApart(): void
    {
        $settings = DriveContentIndexSettings::fromArray([]);
        // "wut": one word hit without similarity, 16 meaning hits close together
        $candidates = [$this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_ALL_WORDS, null)];
        for ($nodeId = 2; $nodeId <= 17; ++$nodeId) {
            $candidates[] = $this->buildCandidate($nodeId, DriveContentSearchHit::RANK_CLASS_MEANING, 0.50 - $nodeId * 0.002);
        }
        $noise = DriveContentSearchCandidates::fromCandidates($candidates);
        DriveContentSearchService::markMeaningHitsBesideWordHitsBelowCut($noise, $settings);
        $aboveCut = array_filter($noise->getElements(), static fn (DriveContentSearchCandidate $candidate): bool => !$candidate->hit->isBelowCut);
        $this->assertCount(1, $aboveCut);
        // a meaning hit standing apart stays
        $standsApart = DriveContentSearchCandidates::fromCandidates([
            $this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_ALL_WORDS, null),
            $this->buildCandidate(2, DriveContentSearchHit::RANK_CLASS_MEANING, 0.70),
            $this->buildCandidate(3, DriveContentSearchHit::RANK_CLASS_MEANING, 0.40, isBelowCut: true),
        ]);
        DriveContentSearchService::markMeaningHitsBesideWordHitsBelowCut($standsApart, $settings);
        $this->assertFalse(array_values($standsApart->getElements())[1]->hit->isBelowCut);
        // a compound in a description is no word hit; switched off nothing changes
        $compoundOnly = DriveContentSearchCandidates::fromCandidates([
            $this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_DESCRIPTION_WORDS, 0.9, isPartialWordMatch: true, isBelowCut: true),
            $this->buildCandidate(2, DriveContentSearchHit::RANK_CLASS_MEANING, 0.5),
        ]);
        DriveContentSearchService::markMeaningHitsBesideWordHitsBelowCut($compoundOnly, $settings);
        $this->assertFalse(array_values($compoundOnly->getElements())[1]->hit->isBelowCut);
        $off = DriveContentSearchCandidates::fromCandidates([
            $this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_ALL_WORDS, 0.9),
            $this->buildCandidate(2, DriveContentSearchHit::RANK_CLASS_MEANING, 0.3),
        ]);
        DriveContentSearchService::markMeaningHitsBesideWordHitsBelowCut($off, DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningBesideWordsMinShare' => 0]]));
        $this->assertFalse(array_values($off->getElements())[1]->hit->isBelowCut);
    }

    public function testAMachineCaptionHoldsTheWordsAsWholeWords(): void
    {
        $driveBlobCaption = DriveBlobCaption::sanitize(7, 'Ein gezeichnetes Ohr. Der Bauch daneben.', ['ear', 'belly'], null, false, 'de', 'TEST', 'tile');
        $this->assertTrue(DriveContentSearchService::captionHoldsWholeWords($driveBlobCaption, ['ohr']));
        $this->assertTrue(DriveContentSearchService::captionHoldsWholeWords($driveBlobCaption, ['bauch']));
        $this->assertTrue(DriveContentSearchService::captionHoldsWholeWords($driveBlobCaption, ['belly']), 'its keywords');
        $this->assertFalse(DriveContentSearchService::captionHoldsWholeWords($driveBlobCaption, ['rohr']));
        $this->assertFalse(DriveContentSearchService::captionHoldsWholeWords($driveBlobCaption, []));
    }

    protected function buildIndexHit(int $driveNodeId, float $denseScore): DriveIndexHit
    {
        $payload = ['tenantId' => 't', 'driveNodeId' => $driveNodeId, 'driveSpaceId' => 1, 'kind' => 'FACTS'];
        return array_values(DriveQdrantContentIndex::fuseRankings([['id' => 'd' . $driveNodeId, 'score' => $denseScore, 'payload' => $payload]], [], 10, 't')->getElements())[0];
    }

    public function testSomeWordsHitsAreCappedBesideBetterOrMeaningHits(): void
    {
        $settings = DriveContentIndexSettings::fromArray([]);
        $this->assertSame(5, $settings->someWordsMaxHitsAboveCut);
        // "e-bike leasing" over all spaces: three meaning hits and 47 files holding only "leasing"
        $candidates = [];
        for ($driveNodeId = 1; $driveNodeId <= 3; ++$driveNodeId) {
            $candidates[] = $this->buildCandidate($driveNodeId, DriveContentSearchHit::RANK_CLASS_MEANING, null);
        }
        for ($driveNodeId = 10; $driveNodeId < 57; ++$driveNodeId) {
            $candidate = $this->buildCandidate($driveNodeId, DriveContentSearchHit::RANK_CLASS_SOME_WORDS, null);
            $candidate->hit->score = 1.0 / $driveNodeId;
            $candidates[] = $candidate;
        }
        $driveContentSearchCandidates = DriveContentSearchCandidates::fromCandidates($candidates);
        DriveContentSearchService::markSurplusSomeWordsHitsBelowCut($driveContentSearchCandidates, $settings);
        $this->assertSame([1, 2, 3, 10, 11, 12, 13, 14], $this->findNodeIdsAboveCut($driveContentSearchCandidates), 'the best five of the some-words hits');

        // only some-words hits: nothing better to show, all stay
        $someWordsOnly = [];
        for ($driveNodeId = 1; $driveNodeId <= 9; ++$driveNodeId) {
            $someWordsOnly[] = $this->buildCandidate($driveNodeId, DriveContentSearchHit::RANK_CLASS_SOME_WORDS, null);
        }
        $someWordsOnlyCandidates = DriveContentSearchCandidates::fromCandidates($someWordsOnly);
        DriveContentSearchService::markSurplusSomeWordsHitsBelowCut($someWordsOnlyCandidates, $settings);
        $this->assertCount(9, $this->findNodeIdsAboveCut($someWordsOnlyCandidates));
        $uncapped = DriveContentSearchCandidates::fromCandidates(array_map(fn (DriveContentSearchCandidate $candidate) => $this->buildCandidate($candidate->hit->driveNodeId, (string)$candidate->hit->rankClass, null), $candidates));
        DriveContentSearchService::markSurplusSomeWordsHitsBelowCut($uncapped, DriveContentIndexSettings::fromArray(['qualityCut' => ['someWordsMaxHitsAboveCut' => 0]]));
        $this->assertCount(50, $this->findNodeIdsAboveCut($uncapped), '0 = no cap');
    }

    public function testTranslationHitsGoBelowTheCutBesideANameHitAndAreCappedWithoutWordHits(): void
    {
        $settings = DriveContentIndexSettings::fromArray([]);
        $this->assertSame(10, $settings->translatedOnlyMaxHitsAboveCut);
        // "lernk": four name-prefix hits and the translations of a name fragment behind them
        $candidates = [$this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_NAME_PREFIX, null)];
        for ($driveNodeId = 2; $driveNodeId <= 6; ++$driveNodeId) {
            $candidates[] = $this->buildCandidate($driveNodeId, DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, null);
        }
        $besideName = DriveContentSearchCandidates::fromCandidates($candidates);
        DriveContentSearchService::markTranslatedHitsBelowCut($besideName, $settings);
        $this->assertSame([1], $this->findNodeIdsAboveCut($besideName));
        $kept = DriveContentSearchCandidates::fromCandidates(array_map(fn (DriveContentSearchCandidate $candidate) => $this->buildCandidate($candidate->hit->driveNodeId, (string)$candidate->hit->rankClass, null), $candidates));
        DriveContentSearchService::markTranslatedHitsBelowCut($kept, DriveContentIndexSettings::fromArray(['qualityCut' => ['translationsBesideNameHits' => true]]));
        $this->assertCount(6, $this->findNodeIdsAboveCut($kept), 'switched on: kept beside the name');

        // "quantenphysik": 36 translation hits and nothing by name or words: the best ten stay
        $translatedOnly = [];
        for ($driveNodeId = 1; $driveNodeId <= 36; ++$driveNodeId) {
            $candidate = $this->buildCandidate($driveNodeId, DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, null);
            $candidate->hit->score = 1.0 / $driveNodeId;
            $translatedOnly[] = $candidate;
        }
        $translatedOnlyCandidates = DriveContentSearchCandidates::fromCandidates($translatedOnly);
        DriveContentSearchService::markTranslatedHitsBelowCut($translatedOnlyCandidates, $settings);
        $this->assertSame(range(1, 10), $this->findNodeIdsAboveCut($translatedOnlyCandidates));

        // beside a file holding all words ("auge": the caption hits), the translations are not capped
        $besideWords = [$this->buildCandidate(100, DriveContentSearchHit::RANK_CLASS_ALL_WORDS, null)];
        for ($driveNodeId = 1; $driveNodeId <= 12; ++$driveNodeId) {
            $besideWords[] = $this->buildCandidate($driveNodeId, DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, null);
        }
        $besideWordsCandidates = DriveContentSearchCandidates::fromCandidates($besideWords);
        DriveContentSearchService::markTranslatedHitsBelowCut($besideWordsCandidates, $settings);
        $this->assertCount(13, $this->findNodeIdsAboveCut($besideWordsCandidates));
    }

    public function testSomeWordsHitsDoNotStopTheUncertaintyGuard(): void
    {
        // "gewinnspiel preise": ten logos by meaning, close together, and one file holding "preise"
        $settings = DriveContentIndexSettings::fromArray([]);
        $candidates = [$this->buildCandidate(50, DriveContentSearchHit::RANK_CLASS_SOME_WORDS, null)];
        for ($driveNodeId = 1; $driveNodeId <= 10; ++$driveNodeId) {
            $candidates[] = $this->buildCandidate($driveNodeId, DriveContentSearchHit::RANK_CLASS_MEANING, 0.41 - $driveNodeId * 0.001);
        }
        $driveContentSearchCandidates = DriveContentSearchCandidates::fromCandidates($candidates);
        $this->assertTrue(DriveContentSearchService::markUncertainMeaningHitsBelowCut($driveContentSearchCandidates, $settings));
        $this->assertSame([1], $this->findNodeIdsAboveCut($driveContentSearchCandidates), 'the closest logo as a guess (3.15.5), the some-words hit below');
        // some-words hits alone (no meaning hit above the cut) are left as the quality cut decided
        $someWordsOnly = DriveContentSearchCandidates::fromCandidates([
            $this->buildCandidate(50, DriveContentSearchHit::RANK_CLASS_SOME_WORDS, null),
            $this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_MEANING, 0.40, false, true),
        ]);
        $this->assertFalse(DriveContentSearchService::markUncertainMeaningHitsBelowCut($someWordsOnly, $settings));
        $this->assertSame([50], $this->findNodeIdsAboveCut($someWordsOnly));
    }

    public function testATranslationEqualToTheQueryButForCaseAndSeparatorsIsDropped(): void
    {
        $this->assertSame(['bicycle leasing'], DriveContentSearchService::normalizeTranslatedTerms(['E-Bike-Leasing', 'e bike leasing', 'EBike_Leasing', 'bicycle leasing'], 'e-bike leasing'));
    }

    public function testTranslationHitsDoNotHideASpellingCorrection(): void
    {
        // "lernkraten": 50 translation hits only, the correction must still be looked for
        $driveContentSearchRun = new DriveContentSearchRun();
        $driveContentSearchRun->candidates = DriveContentSearchCandidates::fromCandidates([$this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, null)]);
        $this->assertFalse($driveContentSearchRun->hasLiteralHitsAboveCut());
        $driveContentSearchRun->candidates = DriveContentSearchCandidates::fromCandidates([$this->buildCandidate(1, DriveContentSearchHit::RANK_CLASS_NAME_PREFIX, null)]);
        $this->assertTrue($driveContentSearchRun->hasLiteralHitsAboveCut());
    }

    /** @return int[] */
    protected function findNodeIdsAboveCut(DriveContentSearchCandidates $driveContentSearchCandidates): array
    {
        $driveNodeIds = [];
        foreach ($driveContentSearchCandidates->getElements() as $candidate) {
            if (!$candidate->hit->isBelowCut) {
                $driveNodeIds[] = $candidate->hit->driveNodeId;
            }
        }
        sort($driveNodeIds);
        return $driveNodeIds;
    }

    protected function buildCandidate(int $driveNodeId, string $rankClass, ?float $denseScore, bool $isPartialWordMatch = false, bool $isBelowCut = false): DriveContentSearchCandidate
    {
        $driveContentSearchHit = new DriveContentSearchHit();
        $driveContentSearchHit->driveNodeId = $driveNodeId;
        $driveContentSearchHit->rankClass = $rankClass;
        $driveContentSearchHit->isPartialWordMatch = $isPartialWordMatch;
        $driveContentSearchHit->isBelowCut = $isBelowCut;
        return DriveContentSearchCandidate::create($driveContentSearchHit, $denseScore !== null ? $this->buildIndexHit($driveNodeId, $denseScore) : null, 1.0);
    }
}
