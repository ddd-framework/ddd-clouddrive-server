<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidate;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidates;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchRun;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use PHPUnit\Framework\TestCase;

/**
 * The meaning thresholds by cosine similarity (`qualityCut.meaningFloor`, `meaningBesideWordsMinSimilarity`,
 * `meaningBesideNamePrefixMaxLetters`) on synthetic similarities shaped like the field cases, and the similarities the
 * answer reports
 */
class DriveMeaningSimilarityThresholdsTest extends TestCase
{
    public function testTheFloorIsOffByDefaultAndMeaningIsCutBesideShortNameQueries(): void
    {
        $settings = DriveContentIndexSettings::fromArray([]);
        $this->assertSame(0.0, $settings->meaningFloor, 'off from 3.15.2: no value separates labelled paraphrase pairs');
        $this->assertSame(0.0, $settings->translationUnderstoodMinSimilarity);
        $this->assertSame(0.0, $settings->meaningBesideWordsMinSimilarity);
        $this->assertSame(5, $settings->meaningBesideNamePrefixMaxLetters);
        // "e-bike leasing": only weak meaning hits; with the floor switched off (3.15.0) they stay
        $weakOnly = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_MEANING, 0.41], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.38], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.37]]);
        $this->assertFalse(DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($weakOnly, DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloor' => 0]]), ['e', 'bike', 'leasing']));
        $this->assertSame([false, false, false], $this->findBelowCutFlags($weakOnly));
    }

    public function testMeaningHitsBelowTheFloorGoBelowTheCutAndTheAnswerIsUncertain(): void
    {
        $settings = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloor' => 0.45]]);
        // wrong: "e-bike leasing" (logos, a helmet), "quantenphysik" (word salad)
        $weakOnly = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_MEANING, 0.41], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.38], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.37]]);
        $this->assertTrue(DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($weakOnly, $settings, ['e', 'bike', 'leasing']));
        $this->assertSame([true, true, true], $this->findBelowCutFlags($weakOnly));
        // right: "Bild von einem wütenden Kind" -> feel-anger.png stays, the noise beside it goes
        $oneMatch = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_MEANING, 0.58], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.40]]);
        $this->assertFalse(DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($oneMatch, $settings, ['bild', 'wutenden', 'kind']));
        $this->assertSame([false, true], $this->findBelowCutFlags($oneMatch));
        // a word hit above the cut: not uncertain
        $besideWords = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_SOME_WORDS, null], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.30]]);
        $this->assertFalse(DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($besideWords, $settings, ['quanten', 'physik']));
        $this->assertSame([false, true], $this->findBelowCutFlags($besideWords));
    }

    public function testBesideTheQuerysOwnWordsMeaningNeedsItsOwnFloor(): void
    {
        $settings = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningBesideWordsMinSimilarity' => 0.55]]);
        // wrong: "knöchel" -> body-neck, body-knee beside the literal body-foot
        $candidates = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_ALL_WORDS, 0.62], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.51], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.56]]);
        $this->assertFalse(DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($candidates, $settings, ['knochel']));
        $this->assertSame([false, true, false], $this->findBelowCutFlags($candidates));
        // only a translation found a file: no literal word hit, the floor beside words does not apply
        $translated = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, null], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.51]]);
        DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($translated, $settings, ['wut']);
        $this->assertSame([false, false], $this->findBelowCutFlags($translated));
    }

    public function testAShortQueryNamingFilesKeepsNoMeaningHit(): void
    {
        $settings = DriveContentIndexSettings::fromArray([]);
        // wrong: "lernk" -> 18 meaning pictures behind the name hits
        $candidates = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_NAME_PREFIX, null], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.70]]);
        $this->assertFalse(DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($candidates, $settings, ['lernk']));
        $this->assertSame([false, true], $this->findBelowCutFlags($candidates));
        // a longer word, several words, or no name hit: unchanged
        foreach ([[['lernkarten'], DriveContentSearchHit::RANK_CLASS_NAME_PREFIX], [['herbst', 'aktion'], DriveContentSearchHit::RANK_CLASS_NAME_PREFIX], [['kinn'], DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS]] as [$queryTokens, $rankClass]) {
            $unchanged = $this->buildCandidates([[$rankClass, null], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.70]]);
            DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($unchanged, $settings, $queryTokens);
            $this->assertSame([false, false], $this->findBelowCutFlags($unchanged), implode(' ', $queryTokens));
        }
        // switched off
        $off = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_NAME_PREFIX, null], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.70]]);
        DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($off, DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningBesideNamePrefixMaxLetters' => 0]]), ['lernk']);
        $this->assertSame([false, false], $this->findBelowCutFlags($off));
    }

    public function testTheRunReportsItsBestMeaningSimilarities(): void
    {
        $driveContentSearchRun = new DriveContentSearchRun();
        $driveContentSearchRun->candidates = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_ALL_WORDS, 0.62], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.51], [DriveContentSearchHit::RANK_CLASS_NAME_PREFIX, null],
            [DriveContentSearchHit::RANK_CLASS_MEANING, 0.44], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.40], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.39], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.33]]);
        $this->assertSame([0.62, 0.51, 0.44, 0.40, 0.39], $driveContentSearchRun->findTopMeaningSimilarities(5));
        $driveContentSearchRun->candidates = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_NAME_PREFIX, null]]);
        $this->assertSame([], $driveContentSearchRun->findTopMeaningSimilarities(5));
    }

    /** @param array<int, array{0: string, 1: float|null}> $rankClassesAndSimilarities (method-local test rows) */
    protected function buildCandidates(array $rankClassesAndSimilarities): DriveContentSearchCandidates
    {
        $candidates = [];
        foreach ($rankClassesAndSimilarities as $index => [$rankClass, $meaningSimilarity]) {
            $driveContentSearchHit = new DriveContentSearchHit();
            $driveContentSearchHit->driveNodeId = $index + 1;
            $driveContentSearchHit->rankClass = $rankClass;
            $driveContentSearchHit->meaningSimilarity = $meaningSimilarity;
            $candidates[] = DriveContentSearchCandidate::create($driveContentSearchHit, null, $rankClass === DriveContentSearchHit::RANK_CLASS_MEANING ? 0.0 : 1.0);
        }
        return DriveContentSearchCandidates::fromCandidates($candidates);
    }

    /** @return bool[] */
    protected function findBelowCutFlags(DriveContentSearchCandidates $driveContentSearchCandidates): array
    {
        return array_values(array_map(static fn (DriveContentSearchCandidate $driveContentSearchCandidate): bool => $driveContentSearchCandidate->hit->isBelowCut, $driveContentSearchCandidates->getElements()));
    }
}
