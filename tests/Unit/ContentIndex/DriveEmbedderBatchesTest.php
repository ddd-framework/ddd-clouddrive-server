<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Tests\CloudDriveServer\Support\ScriptedTimeoutDriveTextEmbedder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * The embedder defaults that hold on a CPU-only node: batches of 8, a timeout derived from the batch size unless
 * `embedder.timeoutSeconds` is set (an explicit setting always wins), the slice size per job, and a batch that timed
 * out sent once more in two halves before the job fails.
 */
class DriveEmbedderBatchesTest extends TestCase
{
    public function testTheTimeoutIsDerivedFromTheBatchSizeUnlessItIsSet(): void
    {
        $defaults = DriveContentIndexSettings::fromArray([]);
        $this->assertSame(8, $defaults->embedderBatchSize);
        $this->assertSame(64, $defaults->embedderTimeoutSeconds, '8 passages × 8 s');
        $this->assertFalse($defaults->isEmbedderTimeoutSet);
        $this->assertSame(64, $defaults->maxPassagesPerTaskRun);

        $this->assertSame(30, DriveContentIndexSettings::deriveEmbedderTimeoutSeconds(1), 'at least 30 s');
        $this->assertSame(30, DriveContentIndexSettings::deriveEmbedderTimeoutSeconds(3));
        $this->assertSame(32, DriveContentIndexSettings::deriveEmbedderTimeoutSeconds(4));
        $this->assertSame(128, DriveContentIndexSettings::deriveEmbedderTimeoutSeconds(16));

        $largerBatches = DriveContentIndexSettings::fromArray(['embedder' => ['batchSize' => 32]]);
        $this->assertSame(256, $largerBatches->embedderTimeoutSeconds, 'the derived timeout follows the batch size');
        $nullTimeout = DriveContentIndexSettings::fromArray(['embedder' => ['batchSize' => 2, 'timeoutSeconds' => null]]);
        $this->assertSame(30, $nullTimeout->embedderTimeoutSeconds, 'null is not set: derived');
        $this->assertFalse($nullTimeout->isEmbedderTimeoutSet);

        $explicit = DriveContentIndexSettings::fromArray(['embedder' => ['batchSize' => 8, 'timeoutSeconds' => 120]]);
        $this->assertSame(120, $explicit->embedderTimeoutSeconds, 'an explicit setting wins');
        $this->assertTrue($explicit->isEmbedderTimeoutSet);
        $explicitLow = DriveContentIndexSettings::fromArray(['embedder' => ['batchSize' => 32, 'timeoutSeconds' => 10]]);
        $this->assertSame(10, $explicitLow->embedderTimeoutSeconds, 'also when it is below the derived value');

        $this->assertSame(0, DriveContentIndexSettings::fromArray(['maxPassagesPerTaskRun' => 0])->maxPassagesPerTaskRun, '0 = the whole file in one job');
        $this->assertSame(0, DriveContentIndexSettings::fromArray(['maxPassagesPerTaskRun' => -5])->maxPassagesPerTaskRun);
        $this->assertSame(200, DriveContentIndexSettings::fromArray(['maxPassagesPerTaskRun' => 200])->maxPassagesPerTaskRun);
    }

    public function testThePackageConfigLeavesTheTimeoutDerived(): void
    {
        $packageSettings = require dirname(__DIR__, 3) . '/config/app/CloudDrive/Server/settings.php';
        $contentIndexSettings = DriveContentIndexSettings::fromArray($packageSettings['contentIndex']);
        $this->assertFalse($contentIndexSettings->isEmbedderTimeoutSet, 'the package default sets no timeout');
        $this->assertSame(8, $contentIndexSettings->embedderBatchSize);
        $this->assertSame(64, $contentIndexSettings->embedderTimeoutSeconds);
        $this->assertSame(64, $contentIndexSettings->maxPassagesPerTaskRun);
    }

    public function testABatchThatTimesOutIsSentOnceMoreInTwoHalves(): void
    {
        $scriptedEmbedder = new ScriptedTimeoutDriveTextEmbedder(4);
        $texts = [];
        for ($chunkNumber = 10; $chunkNumber < 26; $chunkNumber++) {
            $texts[$chunkNumber] = str_repeat('x', $chunkNumber);
        }
        $vectors = DriveContentIndexService::embedTextsInBatches($scriptedEmbedder, $texts, 8, 64.0);
        $this->assertSame([8, 4, 4, 8, 4, 4], $scriptedEmbedder->batchSizes, 'each batch of 8 timed out once, then two halves of 4');
        $this->assertSame([64.0, 64.0, 64.0, 64.0, 64.0, 64.0], $scriptedEmbedder->timeouts);
        $this->assertSame(array_keys($texts), array_keys($vectors), 'the vectors keep the keys and order of the texts');
        foreach ($texts as $chunkNumber => $text) {
            $this->assertSame((float)strlen($text), $vectors[$chunkNumber][0], 'each vector belongs to its own text');
        }
    }

    public function testABatchAnsweredInTimeIsSentOnce(): void
    {
        $scriptedEmbedder = new ScriptedTimeoutDriveTextEmbedder(8);
        $vectors = DriveContentIndexService::embedTextsInBatches($scriptedEmbedder, ['a', 'bb', 'ccc', 'dddd', 'eeeee', 'ffffff', 'g', 'h', 'i', 'j'], 8, 64.0);
        $this->assertSame([8, 2], $scriptedEmbedder->batchSizes);
        $this->assertCount(10, $vectors);
    }

    public function testAHalfThatTimesOutAgainFailsTheJob(): void
    {
        $scriptedEmbedder = new ScriptedTimeoutDriveTextEmbedder(2);
        try {
            DriveContentIndexService::embedTextsInBatches($scriptedEmbedder, ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'], 8, 64.0);
            $this->fail('a half that times out again throws');
        } catch (DriveContentIndexUnavailableException $exception) {
            $this->assertSame(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE, $exception->reasonCode);
            $this->assertTrue($exception->isTimeout);
        }
        $this->assertSame([8, 4], $scriptedEmbedder->batchSizes, 'one retry in halves, never a third try');
    }

    public function testAFailureThatIsNoTimeoutIsNotRetried(): void
    {
        $scriptedEmbedder = new ScriptedTimeoutDriveTextEmbedder(8, true);
        try {
            DriveContentIndexService::embedTextsInBatches($scriptedEmbedder, ['a', 'b', 'c'], 8, 64.0);
            $this->fail('the failure is thrown');
        } catch (DriveContentIndexUnavailableException $exception) {
            $this->assertFalse($exception->isTimeout);
        }
        $this->assertSame([3], $scriptedEmbedder->batchSizes);
    }

    public function testASingleTextThatTimesOutIsSentOnceMore(): void
    {
        $scriptedEmbedder = new ScriptedTimeoutDriveTextEmbedder(0);
        $this->expectException(DriveContentIndexUnavailableException::class);
        try {
            DriveContentIndexService::embedBatchRetryingInHalvesOnTimeout($scriptedEmbedder, ['facts'], 30.0);
        } finally {
            $this->assertSame([1, 1], $scriptedEmbedder->batchSizes);
        }
    }

    public function testTimeoutsOfTheHttpClientAreRecognised(): void
    {
        $this->assertTrue(DriveContentIndexUnavailableException::isTimeoutThrowable(new TimeoutException('Idle timeout reached for "http://embedder/v1/embeddings".')));
        $this->assertTrue(DriveContentIndexUnavailableException::isTimeoutThrowable(new TransportException('Operation timed out after 30000 milliseconds with 0 bytes received')));
        $this->assertTrue(DriveContentIndexUnavailableException::isTimeoutThrowable(new TransportException('Max duration was reached for "http://embedder/v1/embeddings".')));
        $this->assertFalse(DriveContentIndexUnavailableException::isTimeoutThrowable(new TransportException('Could not resolve host: embedder')));
    }
}
