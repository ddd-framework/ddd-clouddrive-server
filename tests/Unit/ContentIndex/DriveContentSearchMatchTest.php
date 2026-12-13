<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveQueryEmbedding;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveQdrantContentIndex;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveSparseTextEncoder;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use DDD\Domain\CloudDrive\Services\Server\DriveSearchService;
use DDD\Tests\CloudDriveServer\Support\ScriptedTimeoutDriveTextEmbedder;
use PHPUnit\Framework\TestCase;

/**
 * The search lane of the content index: its defaults (query timeout with headroom, meaning deadline, time-bounded
 * index batches, facts floor), the query embedder URL, `matchedBy` (WORDS only for a word of the query's content,
 * never a function word; MEANING for a hit only the vectors found), `matchedPart` and the facts-only meaning hits.
 */
class DriveContentSearchMatchTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach ([DriveContentIndexSettings::EMBEDDER_URL_ENV_NAME, DriveContentIndexSettings::EMBEDDER_QUERY_URL_ENV_NAME] as $envName) {
            putenv($envName);
            unset($_ENV[$envName], $_SERVER[$envName]);
        }
        parent::tearDown();
    }

    public function testTheSearchLaneDefaults(): void
    {
        $settings = DriveContentIndexSettings::fromArray([]);
        $this->assertSame(6.0, $settings->queryEmbedderTimeoutSeconds, 'headroom above a 3 s query');
        $this->assertSame(1500, $settings->meaningDeadlineMilliseconds, 'the names never wait; about 1 s per search');
        $this->assertSame(15, $settings->embedderMaxBatchSeconds);
        $this->assertSame(0.0, $settings->factsMeaningScoreFloor, 'the quality cut decides relative to the best meaning hit');
        $explicit = DriveContentIndexSettings::fromArray(['meaningDeadlineMilliseconds' => 1500, 'factsMeaningScoreFloor' => 0.7, 'embedder' => ['queryTimeoutSeconds' => 2, 'maxBatchSeconds' => 0]]);
        $this->assertSame(1500, $explicit->meaningDeadlineMilliseconds);
        $this->assertSame(0.7, $explicit->factsMeaningScoreFloor);
        $this->assertSame(2.0, $explicit->queryEmbedderTimeoutSeconds);
        $this->assertSame(0, $explicit->embedderMaxBatchSeconds, '0 = batches bounded by count only');
    }

    public function testQueryVectorsUseTheQueryEmbedderWhenItIsSet(): void
    {
        $this->setEnvironmentValue(DriveContentIndexSettings::EMBEDDER_URL_ENV_NAME, 'http://embedder:11434/');
        $this->assertSame('http://embedder:11434', DriveContentIndexSettings::findQueryEmbedderUrl(), 'unset: the index embedder');
        $this->setEnvironmentValue(DriveContentIndexSettings::EMBEDDER_QUERY_URL_ENV_NAME, 'http://embedder-query:11434/');
        $this->assertSame('http://embedder-query:11434', DriveContentIndexSettings::findQueryEmbedderUrl());
        $this->assertSame('http://embedder:11434', DriveContentIndexSettings::findEmbedderUrl(), 'the index jobs keep theirs');
    }

    public function testIndexBatchesShrinkToTheTimeTheyMayTake(): void
    {
        $this->assertSame(DriveContentIndexService::FIRST_BATCH_SIZE_WITHOUT_MEASUREMENT, DriveContentIndexService::findBatchSizeForTime(8, 15.0, null), 'no measurement at all: a small first batch');
        $this->assertSame(2, DriveContentIndexService::findBatchSizeForTime(2, 15.0, null), 'never above the batch size');
        $this->assertSame(8, DriveContentIndexService::findBatchSizeForTime(8, 0.0, null), 'not bounded by time: the batch size');
        $this->assertSame(2, DriveContentIndexService::findBatchSizeForTime(8, 15.0, 5.2), '5.2 s per passage: 2 fit into 15 s');
        $this->assertSame(1, DriveContentIndexService::findBatchSizeForTime(8, 15.0, 40.0), 'at least one passage');
        $this->assertSame(8, DriveContentIndexService::findBatchSizeForTime(8, 15.0, 0.5), 'never above the batch size');
        $this->assertSame(8, DriveContentIndexService::findBatchSizeForTime(8, 0.0, 5.2), '0 = off');

        $scriptedEmbedder = new ScriptedTimeoutDriveTextEmbedder(8);
        $measuredRates = [];
        $vectors = DriveContentIndexService::embedTextsInBatches($scriptedEmbedder, array_fill(0, 7, 'passage'), 8, 64.0, 15.0, 5.2, static function (float $secondsPerPassage) use (&$measuredRates): void {
            $measuredRates[] = $secondsPerPassage;
        });
        $this->assertCount(7, $vectors);
        // the first batch follows the earlier run's rate (2 passages); the scripted embedder answers at once, so the
        // next batches grow back to the batch size
        $this->assertSame([2, 5], $scriptedEmbedder->batchSizes);
        $this->assertCount(2, $measuredRates, 'every batch is measured');
    }

    public function testAFilesFirstBatchIsSizedFromTheLastMeasuredRateOfTheEmbedder(): void
    {
        $driveContentIndexService = new DriveContentIndexService();
        $embedderRateKey = DriveContentIndexService::buildEmbedderRateKey('http://embedder-' . bin2hex(random_bytes(6)) . ':11434', 'profile');
        $this->assertNotSame($embedderRateKey, DriveContentIndexService::buildEmbedderRateKey('http://other-embedder:11434', 'profile'), 'one figure per embedder URL');
        $this->assertNull($driveContentIndexService->findKnownSecondsPerPassage($embedderRateKey), 'nothing measured yet');

        // the first file: no figure at all, the first batch is small; every batch is remembered for the next file
        $firstFileEmbedder = new ScriptedTimeoutDriveTextEmbedder(8);
        DriveContentIndexService::embedTextsInBatches($firstFileEmbedder, array_fill(0, 6, 'passage'), 8, 64.0, 15.0, $driveContentIndexService->findKnownSecondsPerPassage($embedderRateKey), static function (float $secondsPerPassage) use ($driveContentIndexService, $embedderRateKey): void {
            $driveContentIndexService->rememberSecondsPerPassage($embedderRateKey, $secondsPerPassage);
        });
        $this->assertSame(DriveContentIndexService::FIRST_BATCH_SIZE_WITHOUT_MEASUREMENT, $firstFileEmbedder->batchSizes[0]);
        $this->assertNotNull($driveContentIndexService->findKnownSecondsPerPassage($embedderRateKey), 'kept by the worker across files');

        // a slow embedder measured on an earlier file: the next file's first batch fits maxBatchSeconds at once
        $driveContentIndexService->rememberSecondsPerPassage($embedderRateKey, 5.2);
        $this->assertSame(5.2, $driveContentIndexService->findKnownSecondsPerPassage($embedderRateKey));
        $nextFileEmbedder = new ScriptedTimeoutDriveTextEmbedder(8);
        DriveContentIndexService::embedTextsInBatches($nextFileEmbedder, array_fill(0, 3, 'passage'), 8, 64.0, 15.0, $driveContentIndexService->findKnownSecondsPerPassage($embedderRateKey));
        $this->assertSame(2, $nextFileEmbedder->batchSizes[0], '5.2 s per passage: 2 fit into 15 s, not the batch size of 8');

        $driveContentIndexService->rememberSecondsPerPassage($embedderRateKey, 0.0);
        $this->assertSame(5.2, $driveContentIndexService->findKnownSecondsPerPassage($embedderRateKey), 'no figure of 0 is kept');
    }

    public function testFunctionWordsAreNoWordMatchOfAQuery(): void
    {
        $this->assertTrue(DriveSparseTextEncoder::encodeQuery('die und der in the of')->isEmpty());
        $queryVector = DriveSparseTextEncoder::encodeQuery('Wann ist im Frühling die Aktion, bei der man gewinnen kann?');
        $passageVector = DriveSparseTextEncoder::encode('Die Frühjahrsaktion läuft im März: der Hauptpreis wird unter allen Teilnehmern verlost.');
        $this->assertSame([], array_values(array_intersect($queryVector->indices, $passageVector->indices)), 'no content word shared: no word match');
        $this->assertNotSame([], array_values(array_intersect(DriveSparseTextEncoder::encode('Wann ist im Frühling die Aktion')->indices, $passageVector->indices)), 'with function words it would have matched');
        $this->assertSame(DriveSparseTextEncoder::encode('Hauptpreis verlost')->indices, DriveSparseTextEncoder::encodeQuery('der Hauptpreis wird verlost')->indices);
    }

    public function testAHitOnlyTheVectorsFoundIsMatchedByMeaning(): void
    {
        $denseOnly = DriveQdrantContentIndex::fuseRankings(
            [['id' => 'p1', 'score' => 0.62, 'payload' => ['tenantId' => 't', 'driveNodeId' => 4, 'driveSpaceId' => 1, 'kind' => 'CONTENT']]],
            [],
            10,
            't'
        );
        $driveIndexHit = array_values($denseOnly->getElements())[0];
        $this->assertSame(0.62, $driveIndexHit->denseScore);
        $this->assertSame(DriveContentSearchHit::MATCHED_BY_MEANING, DriveContentSearchService::findMatchedBy($driveIndexHit));
        $this->assertSame(DriveContentSearchHit::MATCHED_PART_PASSAGE, DriveContentSearchService::findMatchedPart($driveIndexHit));
        $this->assertFalse(DriveContentSearchService::isFactsMeaningOnlyHit($driveIndexHit), 'a passage is no facts hit');

        $both = DriveQdrantContentIndex::fuseRankings(
            [['id' => 'p1', 'score' => 0.62, 'payload' => ['tenantId' => 't', 'driveNodeId' => 4, 'driveSpaceId' => 1, 'kind' => 'CONTENT']]],
            [['id' => 'p2', 'score' => 3.1, 'payload' => ['tenantId' => 't', 'driveNodeId' => 4, 'driveSpaceId' => 1, 'kind' => 'CONTENT']]],
            10,
            't'
        );
        $this->assertSame(DriveContentSearchHit::MATCHED_BY_WORDS, DriveContentSearchService::findMatchedBy(array_values($both->getElements())[0]), 'WORDS when the words part found it');
        $this->assertSame(DriveContentSearchHit::MATCHED_BY_NAME, DriveContentSearchService::findMatchedBy(null));
        $this->assertNull(DriveContentSearchService::findMatchedPart(null));
    }

    public function testAFileFoundOnlyByTheMeaningOfItsFactsIsMarkedAndGetsADescriptionLine(): void
    {
        $factsHit = new DriveIndexHit();
        $factsHit->isDenseMatch = true;
        $factsHit->denseScore = 0.4;
        $factsHit->payload->kind = DriveIndexPointPayload::KIND_FACTS;
        $this->assertTrue(DriveContentSearchService::isFactsMeaningOnlyHit($factsHit));
        $this->assertSame(DriveContentSearchHit::MATCHED_PART_DESCRIPTION, DriveContentSearchService::findMatchedPart($factsHit));
        $factsHit->isSparseMatch = true;
        $this->assertFalse(DriveContentSearchService::isFactsMeaningOnlyHit($factsHit), 'a word of its name or description: no facts-only meaning hit');

        $driveContentSearchHit = new DriveContentSearchHit();
        $driveContentSearchHit->matchedPart = DriveContentSearchHit::MATCHED_PART_DESCRIPTION;
        $listItem = new \stdClass();
        $listItem->description = '  Summer party in the garden  ';
        $listItem->tags = ['party'];
        $this->assertSame('Summer party in the garden', DriveSearchService::buildDescriptionMatchLine($driveContentSearchHit, $listItem));
        $listItem->description = null;
        $this->assertSame('party', DriveSearchService::buildDescriptionMatchLine($driveContentSearchHit, $listItem), 'the tags without a description');
        $driveContentSearchHit->matchedPart = DriveContentSearchHit::MATCHED_PART_PASSAGE;
        $this->assertNull(DriveSearchService::buildDescriptionMatchLine($driveContentSearchHit, $listItem));
    }

    public function testASkippedQueryVectorNamesItsReason(): void
    {
        $this->assertTrue(DriveQueryEmbedding::skipped(DriveQueryEmbedding::SKIPPED_REASON_DEADLINE)->isSkipped());
        $this->assertNull(DriveQueryEmbedding::skipped(DriveQueryEmbedding::SKIPPED_REASON_DEADLINE)->vector);
        $this->assertFalse(DriveQueryEmbedding::withVector([1, 0])->isSkipped());
        $this->assertSame([1.0, 0.0], DriveQueryEmbedding::withVector([1, 0])->vector);
        $this->assertFalse((new DriveQueryEmbedding())->isSkipped(), 'no embedder: nothing skipped');
    }

    protected function setEnvironmentValue(string $name, string $value): void
    {
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
