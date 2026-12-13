<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidate;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidates;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The default meaning floor on the best similarities the field measured with the shipped embedder (3.15.0 retest):
 * every wrong meaning answer lies below it and answers uncertain, every right one stays; translation hits are never
 * cut by it. Monotonic: a weaker best similarity is never kept where a stronger one is cut.
 */
class DriveMeaningFloorFieldValuesTest extends TestCase
{
    /** @return array<string, array{0: float}> */
    public static function provideWrongMeaningAnswers(): array
    {
        return ['e-bike leasing' => [0.4449], 'Papageientaucher' => [0.4418], 'quantenphysik' => [0.4211], 'Brot backen in der Nacht' => [0.3646], 'Sauerteig' => [0.3135]];
    }

    /** @return array<string, array{0: float}> */
    public static function provideRightMeaningAnswers(): array
    {
        return ['Bild von einem wütenden Kind' => [0.6481], 'Was gibt es bei der Aktion im Frühling zu gewinnen?' => [0.5208]];
    }

    #[DataProvider('provideWrongMeaningAnswers')]
    public function testAWrongMeaningAnswerIsUncertain(float $bestMeaningSimilarity): void
    {
        $candidates = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_MEANING, $bestMeaningSimilarity], [DriveContentSearchHit::RANK_CLASS_MEANING, $bestMeaningSimilarity - 0.02], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.3328]]);
        $this->assertTrue(DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($candidates, DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloor' => 0.48]]), ['query']));
        $this->assertSame([true, true, true], $this->findBelowCutFlags($candidates));
    }

    #[DataProvider('provideRightMeaningAnswers')]
    public function testARightMeaningAnswerStays(float $bestMeaningSimilarity): void
    {
        $candidates = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_MEANING, $bestMeaningSimilarity], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.4449]]);
        $this->assertFalse(DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($candidates, DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloor' => 0.48]]), ['query']));
        $this->assertSame([false, true], $this->findBelowCutFlags($candidates), 'the right hit stays, the noise beside it goes');
    }

    public function testTranslationHitsAreNeverCutByTheFloor(): void
    {
        // "zahn": the tooth pictures by their translation "tooth", 0.60 down to 0.47
        $candidates = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, 0.60], [DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS, 0.47], [DriveContentSearchHit::RANK_CLASS_MEANING, 0.44]]);
        $this->assertFalse(DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($candidates, DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloor' => 0.48]]), ['zahn']));
        $this->assertSame([false, false, true], $this->findBelowCutFlags($candidates));
    }

    public function testTheCutIsMonotonic(): void
    {
        $settings = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloor' => 0.48]]);
        $isKeptBySimilarity = [];
        foreach ([0.3135, 0.3328, 0.3646, 0.4211, 0.4418, 0.4449, 0.5208, 0.6481] as $similarity) {
            $candidates = $this->buildCandidates([[DriveContentSearchHit::RANK_CLASS_MEANING, $similarity]]);
            DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($candidates, $settings, ['query']);
            $isKeptBySimilarity[] = !$this->findBelowCutFlags($candidates)[0];
        }
        $this->assertSame([false, false, false, false, false, false, true, true], $isKeptBySimilarity);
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
