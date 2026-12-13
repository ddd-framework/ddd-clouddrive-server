<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidate;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchCandidates;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use PHPUnit\Framework\TestCase;

/**
 * `qualityCut.meaningFloorMode` FIXED, RELATIVE, TEXT_LENGTH with the field values of 3.15.1: a short file about a fog
 * horn (0.4256, the only hit) is right, "quantenphysik" (0.4211) and "e-bike leasing" (0.4449) are wrong
 */
class DriveMeaningFloorModesTest extends TestCase
{
    public function testTheModeIsASettingAndAnUnknownModeIsFixed(): void
    {
        $this->assertSame(DriveContentIndexSettings::MEANING_FLOOR_MODE_FIXED, DriveContentIndexSettings::fromArray([])->meaningFloorMode);
        $settings = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloorMode' => 'text_length', 'meaningFloorShortText' => 0.38, 'meaningFloorFullTextCharacters' => 3000]]);
        $this->assertSame([DriveContentIndexSettings::MEANING_FLOOR_MODE_TEXT_LENGTH, 0.38, 3000], [$settings->meaningFloorMode, $settings->meaningFloorShortText, $settings->meaningFloorFullTextCharacters]);
        $this->assertSame(DriveContentIndexSettings::MEANING_FLOOR_MODE_FIXED, DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloorMode' => 'SOMETHING']])->meaningFloorMode);
    }

    public function testTheFloorOfAHitByMode(): void
    {
        $this->assertSame(0.0, DriveContentIndexSettings::fromArray([])->findMeaningFloorOfHit(200, 0.4256), 'off by default (3.15.2)');
        $fixed = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloor' => 0.48]]);
        $this->assertSame(0.48, $fixed->findMeaningFloorOfHit(200, 0.4256));

        $relative = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloorMode' => 'RELATIVE', 'meaningFloorMin' => 0.4, 'meaningFloorMargin' => 0.06]]);
        $this->assertEqualsWithDelta(0.4, $relative->findMeaningFloorOfHit(null, 0.4256), 1e-9, 'the minimum when the best is low');
        $this->assertEqualsWithDelta(0.5881, $relative->findMeaningFloorOfHit(null, 0.6481), 1e-9, 'the best less the margin');

        $textLength = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloor' => 0.48, 'meaningFloorMode' => 'TEXT_LENGTH', 'meaningFloorShortText' => 0.4, 'meaningFloorFullTextCharacters' => 2000]]);
        $this->assertEqualsWithDelta(0.4, $textLength->findMeaningFloorOfHit(0, 0.5), 1e-9);
        $this->assertEqualsWithDelta(0.416, $textLength->findMeaningFloorOfHit(400, 0.5), 1e-9, 'a short text: 400 characters');
        $this->assertEqualsWithDelta(0.48, $textLength->findMeaningFloorOfHit(50000, 0.5), 1e-9);
        $this->assertEqualsWithDelta(0.48, $textLength->findMeaningFloorOfHit(null, 0.5), 1e-9, 'not known: the fixed floor');

        $off = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloor' => 0, 'meaningFloorMode' => 'TEXT_LENGTH']]);
        $this->assertSame(0.0, $off->findMeaningFloorOfHit(100, 0.9), 'meaningFloor 0: FIXED and TEXT_LENGTH off');
        $relativeOnItsOwn = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloor' => 0, 'meaningFloorMode' => 'RELATIVE']]);
        $this->assertEqualsWithDelta(0.84, $relativeOnItsOwn->findMeaningFloorOfHit(null, 0.9), 1e-9, 'RELATIVE has its own values');
    }

    public function testAShortFileKeepsItsMeaningHitUnderTextLengthAndALongOneDoesNot(): void
    {
        $settings = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloor' => 0.48, 'meaningFloorMode' => 'TEXT_LENGTH']]);
        $fogHorn = $this->buildMeaningCandidates([[0.4256, $this->buildPayload(0, 0, 320, 320)]]);
        $this->assertFalse(DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($fogHorn, $settings, ['warnton']), 'the fog horn stays');
        $quantum = $this->buildMeaningCandidates([[0.4211, $this->buildPayload(3, 3600, 1200, 48000)]]);
        $this->assertTrue(DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($quantum, $settings, ['quantenphysik']), 'a long text: cut');
        $fixed = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloor' => 0.48]]);
        $fogHornFixed = $this->buildMeaningCandidates([[0.4256, $this->buildPayload(0, 0, 320, 320)]]);
        $this->assertTrue(DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($fogHornFixed, $fixed, ['warnton']), 'FIXED cuts it');
    }

    public function testRelativeCutsTheTailFarBelowTheBest(): void
    {
        $settings = DriveContentIndexSettings::fromArray(['qualityCut' => ['meaningFloorMode' => 'RELATIVE', 'meaningFloorMin' => 0.42, 'meaningFloorMargin' => 0.06]]);
        $candidates = $this->buildMeaningCandidates([[0.6481, null], [0.60, null], [0.55, null], [0.4449, null]]);
        DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut($candidates, $settings, ['kind']);
        $this->assertSame([false, false, true, true], array_map(static fn (DriveContentSearchCandidate $candidate): bool => $candidate->hit->isBelowCut, array_values($candidates->getElements())));
    }

    public function testTheTextLengthOfAPointIsStoredOrEstimatedFromAFirstShortPassage(): void
    {
        $this->assertSame(48000, $this->buildPayload(3, 3600, 1200, 48000)->findTextCharacters(1200));
        $this->assertSame(320, $this->buildPayload(0, 0, 320, null)->findTextCharacters(1200), 'an older point: the text ended in its first passage');
        $this->assertNull($this->buildPayload(0, 0, 1100, null)->findTextCharacters(1200), 'a full first passage: longer, not known');
        $this->assertNull($this->buildPayload(2, 2000, 300, null)->findTextCharacters(1200), 'a later passage: not known');
        $facts = new DriveIndexPointPayload();
        $this->assertNull($facts->findTextCharacters(1200), 'facts: no text');
        $roundTrip = DriveIndexPointPayload::fromEnginePayload($this->buildPayload(0, 0, 320, 320)->toEnginePayload());
        $this->assertSame(320, $roundTrip->textCharacters);
    }

    protected function buildPayload(int $chunkNumber, int $textStart, int $textLength, ?int $textCharacters): DriveIndexPointPayload
    {
        $payload = new DriveIndexPointPayload();
        $payload->kind = DriveIndexPointPayload::KIND_CONTENT;
        $payload->chunkNumber = $chunkNumber;
        $payload->page = 1;
        $payload->textStart = $textStart;
        $payload->textLength = $textLength;
        $payload->textCharacters = $textCharacters;
        return $payload;
    }

    /** @param array<int, array{0: float, 1: DriveIndexPointPayload|null}> $rows (method-local test rows) */
    protected function buildMeaningCandidates(array $rows): DriveContentSearchCandidates
    {
        $candidates = [];
        foreach ($rows as $index => [$meaningSimilarity, $payload]) {
            $driveContentSearchHit = new DriveContentSearchHit();
            $driveContentSearchHit->driveNodeId = $index + 1;
            $driveContentSearchHit->rankClass = DriveContentSearchHit::RANK_CLASS_MEANING;
            $driveContentSearchHit->meaningSimilarity = $meaningSimilarity;
            $driveIndexHit = null;
            if ($payload !== null) {
                $driveIndexHit = new DriveIndexHit();
                $driveIndexHit->payload = $payload;
                $driveIndexHit->isDenseMatch = true;
            }
            $candidates[] = DriveContentSearchCandidate::create($driveContentSearchHit, $driveIndexHit, 0.0);
        }
        return DriveContentSearchCandidates::fromCandidates($candidates);
    }
}
