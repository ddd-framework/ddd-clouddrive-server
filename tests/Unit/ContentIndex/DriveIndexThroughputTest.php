<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveFakeTextEmbedder;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Tests\CloudDriveServer\Support\CountingDriveTextEmbedder;
use PHPUnit\Framework\TestCase;

/**
 * The settings of the index throughput (facts first, fresh first, vector reuse, the dense cap per file, the time per
 * task run), their defaults and the code they drive without a database: the task priorities, the stop of a run's
 * batches after its time, the stored vectors read back, the payload marks.
 */
class DriveIndexThroughputTest extends TestCase
{
    public function testTheDefaultsPutChangesAndFactsFirstAndCapTheDenseVectorsOfAFile(): void
    {
        $settings = DriveContentIndexSettings::fromArray([]);
        $this->assertTrue($settings->isFactsFirst);
        $this->assertTrue($settings->isFreshFirst);
        $this->assertTrue($settings->isVectorReuseEnabled);
        $this->assertSame(DriveContentIndexSettings::DEFAULT_FRESH_HOURS, $settings->freshHours);
        $this->assertSame(DriveContentIndexSettings::DEFAULT_MAX_DENSE_PASSAGES_PER_FILE, $settings->maxDenseChunksPerFile);
        $this->assertSame(DriveContentIndexSettings::DEFAULT_MAX_SECONDS_PER_TASK_RUN, $settings->maxSecondsPerTaskRun);
        $this->assertTrue($settings->isDenseChunk(0));
        $this->assertTrue($settings->isDenseChunk(63));
        $this->assertFalse($settings->isDenseChunk(64));

        $legacy = DriveContentIndexSettings::fromArray(['factsFirst' => false, 'freshFirst' => false, 'reuseVectors' => false, 'freshHours' => -3, 'maxSecondsPerTaskRun' => 0, 'chunk' => ['maxDensePerFile' => 0]]);
        $this->assertFalse($legacy->isFactsFirst);
        $this->assertFalse($legacy->isFreshFirst);
        $this->assertFalse($legacy->isVectorReuseEnabled);
        $this->assertSame(0, $legacy->freshHours);
        $this->assertSame(0, $legacy->maxSecondsPerTaskRun);
        $this->assertTrue($legacy->isDenseChunk(399), '0: every passage, as up to 3.9.x');
    }

    public function testThePrioritiesOrderOperatorChangeTheirVectorsBeforeTheBackfill(): void
    {
        $this->assertGreaterThan(DriveIndexTask::PRIORITY_CHANGE, DriveIndexTask::PRIORITY_OPERATOR);
        $this->assertGreaterThan(DriveIndexTask::PRIORITY_BACKFILL, DriveIndexTask::PRIORITY_CHANGE - DriveIndexTask::CONTENT_PRIORITY_OFFSET, 'the vectors of a change before the facts of a backfill');
        $this->assertGreaterThan(DriveIndexTask::PRIORITY_CHANGE - DriveIndexTask::CONTENT_PRIORITY_OFFSET, DriveIndexTask::PRIORITY_CHANGE, 'a change before the vectors of another');
        $this->assertContains(DriveIndexTask::SCOPE_CONTENT, DriveIndexTask::SCOPES);
    }

    public function testARunStopsStartingBatchesAfterItsTime(): void
    {
        $slowEmbedder = new class (8) extends DriveFakeTextEmbedder {
            public int $callCount = 0;

            public function embedTexts(array $texts, float $timeoutSeconds): array
            {
                $this->callCount++;
                usleep(120000);
                return parent::embedTexts($texts, $timeoutSeconds);
            }
        };
        $texts = [];
        for ($textNumber = 0; $textNumber < 10; $textNumber++) {
            $texts['h' . $textNumber] = 'passage ' . $textNumber;
        }
        $vectors = DriveContentIndexService::embedTextsInBatches($slowEmbedder, $texts, 2, 30.0, 0.0, 0.01, null, 0.2);
        $this->assertSame(2, $slowEmbedder->callCount, 'no batch starts after 0.2 s');
        $this->assertSame(['h0', 'h1', 'h2', 'h3'], array_keys($vectors), 'the texts left out are absent');

        $allVectors = DriveContentIndexService::embedTextsInBatches(new CountingDriveTextEmbedder(8), $texts, 2, 30.0);
        $this->assertCount(10, $allVectors, 'without a time every text');
    }

    public function testStoredVectorsAreReadBackWithinTheChunkCountAndTheDimensions(): void
    {
        $packed = [
            0 => base64_encode(pack('g*', 0.5, 0.25)),
            1 => base64_encode(pack('g*', 1.0)),
            2 => base64_encode(pack('g*', 0.75, 0.125)),
            '3' => 'not base64 !',
        ];
        $vectors = DriveContentIndexService::unpackStoredVectors($packed, 3, 2);
        $this->assertSame([0, 2], array_keys($vectors), 'the wrong dimension and the broken entry are left out');
        $this->assertSame([0.5, 0.25], $vectors[0]);
        $this->assertSame([0], array_keys(DriveContentIndexService::unpackStoredVectors($packed, 1, 2)), 'past the chunk count left out');
    }

    public function testThePayloadKeepsTheEmbeddedTextHashAndTheDenseSkipMark(): void
    {
        $payload = new DriveIndexPointPayload();
        $payload->tenantId = 'tenant';
        $payload->kind = DriveIndexPointPayload::KIND_CONTENT;
        $payload->denseInputSha256 = hash('sha256', 'x');
        $payload->isDenseSkipped = true;
        $readBack = DriveIndexPointPayload::fromEnginePayload($payload->toEnginePayload());
        $this->assertSame(hash('sha256', 'x'), $readBack->denseInputSha256);
        $this->assertTrue($readBack->isDenseSkipped);
        $legacy = DriveIndexPointPayload::fromEnginePayload(['tenantId' => 'tenant', 'kind' => DriveIndexPointPayload::KIND_FACTS]);
        $this->assertNull($legacy->denseInputSha256, 'a point of 3.9.x has none: its facts are embedded once more');
        $this->assertFalse($legacy->isDenseSkipped);

        $settings = DriveContentIndexSettings::fromArray([]);
        $other = DriveContentIndexSettings::fromArray(['chunk' => ['characters' => 600]]);
        $this->assertSame(DriveContentIndexService::buildDenseInputSha256('text', $settings), DriveContentIndexService::buildDenseInputSha256('text', $settings));
        $this->assertNotSame(DriveContentIndexService::buildDenseInputSha256('text', $settings), DriveContentIndexService::buildDenseInputSha256('text', $other), 'another profile, another vector');
    }
}
