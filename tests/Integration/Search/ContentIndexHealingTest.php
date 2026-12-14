<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Search;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHealing;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHealingState;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTaskModel;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexTasksService;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Symfony\Commands\CloudDrive\DriveIndexStatus;
use DDD\Tests\CloudDriveServer\Support\MidRunOutageDriveIndexHealingService;
use DDD\Tests\CloudDriveServer\Support\OutageDriveContentIndexService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use DDD\Tests\CloudDriveServer\Support\StaleStateReadingDriveBlobsService;
use DDD\Tests\CloudDriveServer\Support\StaleStateReadingDriveIndexHealingService;
use DDD\Tests\CloudDriveServer\Support\StaleStateReadingObjectStorage;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The content index heals itself in `app:drive:maintain` (Qdrant, `DDD_CLOUDDRIVE_SERVER_TEST_QDRANT_URL`, a fake
 * embedder the test takes down): an embedder outage leaves passages without a vector and the CONTENT task FAILED
 * `EMBEDDER_UNAVAILABLE`; the maintenance puts the task back after `heal.retryPauseHours` and the vectors are filled
 * without any command; points without a vector and no task are found and queued; a file without any point is found by
 * the sweep; the retries are capped (`RETRIES_EXHAUSTED`, final); a file whose text cannot be read is retried and then
 * ends final with its reason. `app:drive:index:status` shows what is owed.
 */
class ContentIndexHealingTest extends ServerApiTestCase
{
    public const int PASSAGES = 12;

    protected string $collectionPrefix = '';

    protected ?OutageDriveContentIndexService $outageDriveContentIndexService = null;

    protected function setUp(): void
    {
        parent::setUp();
        $qdrantUrl = (string)getenv(ContentSearchTest::QDRANT_URL_TEST_ENV_NAME);
        if ($qdrantUrl === '' || @file_get_contents(rtrim($qdrantUrl, '/') . '/collections') === false) {
            $this->markTestSkipped('Needs a Qdrant (' . ContentSearchTest::QDRANT_URL_TEST_ENV_NAME . ').');
        }
        $this->collectionPrefix = 'test' . bin2hex(random_bytes(4));
        static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, $qdrantUrl);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.enabled', true);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.engine', DriveContentIndexSettings::ENGINE_QDRANT);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.collectionPrefix', $this->collectionPrefix);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.adapter', DriveContentIndexSettings::EMBEDDER_FAKE);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.dimensions', 64);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.chunk.characters', 200);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.chunk.overlapPercent', 0);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.taskMaxAttempts', 2);
        Config::overrideSettingForTest('CloudDrive.Server.settings.heal.retryPauseHours', 6);
        Config::overrideSettingForTest('CloudDrive.Server.settings.heal.maxRetries', 1);
        $this->outageDriveContentIndexService = new OutageDriveContentIndexService(64);
        $this->outageDriveContentIndexService->endDocumentEmbedderPause();
        $this->getContentIndexService()->provisionTenant();
        $this->deleteQueuedJobs();
    }

    protected function tearDown(): void
    {
        try {
            // the pause lives in the cache, beyond this test
            $this->outageDriveContentIndexService?->endDocumentEmbedderPause();
            if ($this->collectionPrefix !== '') {
                static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, (string)getenv(ContentSearchTest::QDRANT_URL_TEST_ENV_NAME));
                $this->getContentIndexService()->dropTenant();
            }
        } finally {
            Config::resetSettingOverridesForTest();
            ServerTestEnvironment::overrideSettings();
            static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, null);
            parent::tearDown();
        }
    }

    public function testAnEmbedderOutageIsHealedByTheMaintenanceWithoutACommand(): void
    {
        $space = $this->createSpace('heal-outage', ['heal-outage']);
        $claims = static::writerClaims('account:1', ['heal-outage']);
        $driveNodeId = (int)$this->uploadFile((int)$space['id'], 'handbook.md', ContentIndexPriorityTest::buildPassagesText(self::PASSAGES, 'handbook', []), $claims, [], 'outage')['driveNode']['id'];

        // facts first: the file is found by its words; then the embedder goes down while its CONTENT task runs
        $this->runQueues(static fn (DriveIndexTask $driveIndexTask): bool => $driveIndexTask->scope === DriveIndexTask::SCOPE_CONTENT);
        $this->outageDriveContentIndexService->outageDriveTextEmbedder->isDown = true;
        $this->runQueues();
        // from 3.15.0 the task waits with a back-off instead; an older release left it FAILED
        $this->failDeferredTasksAsAnOlderRelease();
        $this->assertSame(1, $this->countPointsWithDenseVector($driveNodeId), 'only the facts have their vector');
        $this->assertSame(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE, $this->findLastErrorCodeOfNode($driveNodeId));
        $failureCounts = $this->getIndexTasksService()->countTasks()->getFailureCounts();
        $this->assertSame(1, $failureCounts->countAwaitingRetry());
        $this->assertSame(0, $failureCounts->countFinal());
        $status = $this->runStatusCommand();
        $this->assertSame(self::PASSAGES, $status['pointsWithoutVector']);
        $this->assertSame([DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE => 1], $status['failedTasksByReason']);
        $this->assertSame(1, $status['failedTasksAwaitingRetry']);

        // within the pause nothing is retried; the files of the points are not queued twice (the task row owes them)
        $driveIndexHealing = $this->runHealing();
        $this->assertSame(0, $driveIndexHealing->getFailedTaskRetries()->retriedTaskCount);
        $this->assertSame(self::PASSAGES, $driveIndexHealing->pointsWithoutVector);
        $this->assertSame(0, $driveIndexHealing->vectorQueuedFileCount);

        // the embedder is back; after the pause the maintenance's own run puts the task back and its job fills them
        $this->outageDriveContentIndexService->outageDriveTextEmbedder->isDown = false;
        $this->ageTasks(7 * 3600);
        $this->passEmbedderPause();
        $resultLines = $this->runMaintenance();
        $this->assertStringContainsString('1 FAILED tasks of an outage put back', implode("\n", $resultLines));
        $this->assertSame(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE . ' (' . DriveIndexTask::MAINTENANCE_RETRY_MARKER . '1)', $this->findLastErrorCodeOfNode($driveNodeId));
        $this->runQueues();
        $this->assertSame(1 + self::PASSAGES, $this->countPointsWithDenseVector($driveNodeId), 'every vector filled');
        $this->assertSame(0, $this->countTasks());
        $this->assertSame(0, $this->runHealing()->pointsWithoutVector);
    }

    /**
     * The embedder is down when a file arrives: its task writes the facts and the passages by their words at once (found
     * by a word of its text, no attempt counted), the vectors wait for the CONTENT task, which is put back with a short
     * back-off (15 s, 30 s, then 60 s; no attempt, never FAILED) and fills them within that back-off once the embedder
     * is back, without any command
     */
    public function testANewFileIsFoundByItsWordsWhileTheEmbedderIsDown(): void
    {
        $space = $this->createSpace('heal-words', ['heal-words']);
        $claims = static::writerClaims('account:1', ['heal-words']);
        $this->outageDriveContentIndexService->outageDriveTextEmbedder->isDown = true;
        $text = ContentIndexPriorityTest::buildPassagesText(3, 'birds', []) . "\n\nThe puffin colony nests on the cliffs of the northern island.\n";
        $driveNodeId = (int)$this->uploadFile((int)$space['id'], 'seabirds.md', $text, $claims, [], 'words')['driveNode']['id'];
        $this->runQueues();

        $answer = static::json($this->callApi('GET', '/api/drive/search?inContent=true&query=' . rawurlencode('puffin colony'), null, $claims));
        $items = static::elements($answer['items'] ?? []);
        $this->assertSame('seabirds.md', $items[0]['name'] ?? null, 'found by a word of its text: ' . json_encode($answer));
        $this->assertStringContainsString('puffin colony', (string)($items[0]['passage'] ?? ''));
        $this->assertSame(0, $this->countPointsWithDenseVector($driveNodeId), 'no vector yet');
        $points = $this->scrollPointsOfNode($driveNodeId);
        $this->assertGreaterThan(1, count($points), 'the facts and the passages are written');
        $contentTask = EntityManagerFactory::getInstance()->getConnection()->fetchAssociative(
            'SELECT "state", "attempts", "lastErrorCode" FROM "' . DBDriveIndexTaskModel::getTableName() . '" WHERE "driveNodeId" = ? AND "scope" = ?',
            [$driveNodeId, DriveIndexTask::SCOPE_CONTENT]
        );
        $this->assertSame(DriveIndexTask::STATE_PENDING, $contentTask['state'] ?? null, 'the vectors are owed to the CONTENT task');
        $this->assertSame(0, (int)$contentTask['attempts'], 'put back for the pause without an attempt');
        $this->assertSame(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE . ' (' . DriveIndexTask::DEFERRAL_MARKER . '1)', $contentTask['lastErrorCode']);
        $this->assertEqualsWithDelta(15, $this->findSecondsUntilNextIndexJob(), 3, 'first back-off 15 s');

        // still down when it comes due: the back-off grows, still no attempt
        $this->passEmbedderPause();
        $this->runQueues();
        $this->assertSame(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE . ' (' . DriveIndexTask::DEFERRAL_MARKER . '2)', $this->findLastErrorCodeOfNode($driveNodeId));
        $this->assertEqualsWithDelta(30, $this->findSecondsUntilNextIndexJob(), 3, 'second back-off 30 s');
        $this->assertSame(60, DriveIndexTasksService::findTransientRetryDelaySeconds(7), 'capped at a minute');
        $this->assertNull(EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "id" FROM "' . DBDriveIndexTaskModel::getTableName() . '" WHERE "driveNodeId" = ? AND "scope" = ?',
            [$driveNodeId, DriveIndexTask::SCOPE_NODE]
        ) ?: null, 'the file\'s own task is done');

        // the embedder is back: the job put back comes due within its back-off and fills the vectors, no command
        $this->outageDriveContentIndexService->outageDriveTextEmbedder->isDown = false;
        $this->passEmbedderPause();
        $this->runQueues();
        $this->assertSame(count($points), $this->countPointsWithDenseVector($driveNodeId), 'every vector filled');
        $this->assertSame(0, $this->countTasks());
    }

    /**
     * A maintenance that cannot reach the search service (a NetworkPolicy without it) stops its healing every run: the
     * stop is kept with its runs in a row and shown by `app:drive:index:status` and `/metrics`; a run that does its
     * work clears it
     */
    public function testAStoppedHealingIsKeptAndShown(): void
    {
        static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, 'http://127.0.0.1:9');
        $driveIndexHealing = $this->runHealing();
        $this->assertSame(DriveIndexHealingService::SKIPPED_ENGINE_UNAVAILABLE, $driveIndexHealing->skippedReason);
        $this->assertNull($driveIndexHealing->collectionProvisioning, 'no provisioning attempt while the search service does not answer');
        $this->runHealing();
        $healingState = $this->getHealingService()->findHealingState();
        $this->assertSame(DriveIndexHealingService::STOP_REASON_ENGINE_UNAVAILABLE, $healingState->lastStoppedReason);
        $this->assertSame(2, $healingState->stoppedRunCount);
        $status = $this->runStatusCommand();
        $this->assertSame(DriveIndexHealingService::STOP_REASON_ENGINE_UNAVAILABLE, $status['healLastStoppedReason']);
        $this->assertSame(2, $status['healStoppedRuns']);
        $this->assertNotNull($status['healLastStoppedAt']);
        $this->assertStringContainsString('does not answer', (string)$status['collectionHint']);

        static::setEnvironmentValue(DriveContentIndexSettings::QDRANT_URL_ENV_NAME, (string)getenv(ContentSearchTest::QDRANT_URL_TEST_ENV_NAME));
        $this->assertNull($this->runHealing()->skippedReason);
        $healingState = $this->getHealingService()->findHealingState();
        $this->assertNull($healingState->lastStoppedReason);
        $this->assertSame(0, $healingState->stoppedRunCount);
        $this->assertNotNull($healingState->lastStoppedAt, 'the time of the last stop stays');
    }

    /**
     * The content index switched on without `app:drive:index:provision`: the collection is missing while the search
     * service answers; `app:drive:index:status` says the maintenance provisions it, the next `app:drive:maintain` does
     * (every file queued, filled by the jobs), the run after leaves it alone; a collection of another size than the
     * settings is never recreated, only said
     */
    public function testAMissingCollectionIsProvisionedByTheMaintenance(): void
    {
        $space = $this->createSpace('heal-provision', ['heal-provision']);
        $claims = static::writerClaims('account:1', ['heal-provision']);
        $driveNodeId = (int)$this->uploadFile((int)$space['id'], 'guide.md', ContentIndexPriorityTest::buildPassagesText(3, 'guide', []), $claims, [], 'provision')['driveNode']['id'];
        $this->getContentIndexService()->createContentIndex()->dropCollection();
        $this->deleteQueuedJobs();
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('DELETE FROM "' . DBDriveIndexTaskModel::getTableName() . '"');

        $status = $this->runStatusCommand();
        $this->assertFalse($status['collectionAvailable']);
        $this->assertNull($status['collectionDimensions']);
        $this->assertStringContainsString('the next app:drive:maintain provisions it', (string)$status['collectionHint']);
        $this->assertStringContainsString('app:drive:index:provision, then app:drive:index:reconcile', (string)$status['collectionHint']);

        $resultLines = implode("\n", $this->runMaintenance());
        $this->assertStringContainsString('the missing collection provisioned, 1 files queued', $resultLines);
        $this->assertStringNotContainsString('stopped', $resultLines);
        $status = $this->runStatusCommand();
        $this->assertTrue($status['collectionAvailable']);
        $this->assertSame(64, $status['collectionDimensions']);
        $this->assertNull($status['collectionHint']);
        $this->assertSame(1, $this->countTasks());
        $this->runQueues();
        $this->assertSame(1 + 3, $this->countPointsWithDenseVector($driveNodeId), 'filled by the queued task');
        $this->assertStringNotContainsString('provisioned', implode("\n", $this->runMaintenance()), 'the next run leaves it alone');

        // another size in the settings: the collection stays with its points, the run and the status say so
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.dimensions', 32);
        $driveIndexHealing = $this->runHealing();
        $this->assertNull($driveIndexHealing->collectionProvisioning);
        $this->assertStringContainsString('vectors of 64 dimensions, contentIndex.embedder.dimensions is 32', (string)$driveIndexHealing->collectionDimensionsProblem);
        $this->assertStringContainsString('vectors of 64 dimensions', (string)$this->runStatusCommand()['collectionHint']);
        $this->assertSame(1 + 3, $this->countPointsWithDenseVector($driveNodeId), 'never recreated');
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.dimensions', 64);
    }

    /** A search service that drops during every run builds the stop streak (it reached the alert of > 2) */
    public function testASearchServiceDroppingMidRunBuildsTheStopStreak(): void
    {
        $midRunOutageDriveIndexHealingService = new MidRunOutageDriveIndexHealingService();
        for ($run = 1; $run <= 3; $run++) {
            $driveIndexHealing = DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('maintain'), $midRunOutageDriveIndexHealingService->runHealing(...), false);
            $this->assertSame(DriveIndexHealingService::SKIPPED_ENGINE_UNAVAILABLE, $driveIndexHealing->skippedReason);
        }
        $healingState = $this->getHealingService()->findHealingState();
        $this->assertSame(DriveIndexHealingService::STOP_REASON_ENGINE_UNAVAILABLE, $healingState->lastStoppedReason);
        $this->assertSame(3, $healingState->stoppedRunCount);
        $this->assertNull($this->runHealing()->skippedReason);
        $this->assertSame(0, $this->getHealingService()->findHealingState()->stoppedRunCount);
    }

    public function testPointsWithoutAVectorAndNoTaskAreQueuedAndAFileWithoutPointsIsSwept(): void
    {
        $space = $this->createSpace('heal-lost', ['heal-lost']);
        $claims = static::writerClaims('account:1', ['heal-lost']);
        $vectorlessNodeId = (int)$this->uploadFile((int)$space['id'], 'notes.md', ContentIndexPriorityTest::buildPassagesText(self::PASSAGES, 'notes', []), $claims, [], 'lost')['driveNode']['id'];
        $pointlessNodeId = (int)$this->uploadFile((int)$space['id'], 'minutes.md', ContentIndexPriorityTest::buildPassagesText(3, 'minutes', []), $claims, [], 'gone')['driveNode']['id'];
        $this->runQueues();
        $this->assertSame(1 + self::PASSAGES, $this->countPointsWithDenseVector($vectorlessNodeId));

        // the vectors and the task were lost (an older release, an operator's delete), the other file's points too
        $this->deleteDenseVectorsOfNode($vectorlessNodeId);
        $this->getContentIndexService()->createContentIndex()->deletePointsOfNode($pointlessNodeId);
        $this->assertSame(0, $this->countPointsWithDenseVector($vectorlessNodeId));
        $driveIndexHealing = $this->runHealing();
        $this->assertSame(1 + self::PASSAGES, $driveIndexHealing->pointsWithoutVector);
        $this->assertSame(1, $driveIndexHealing->vectorQueuedFileCount, 'the file of the points without a vector');
        $this->assertSame(1, $driveIndexHealing->sweepQueuedFileCount, 'the file without any point');
        $this->assertTrue($driveIndexHealing->isSweepPassCompleted);
        $this->assertSame(2, $this->countTasksOfPriority(DriveIndexTask::PRIORITY_BACKFILL), 'at backfill priority');
        $this->runQueues();
        $this->assertSame(1 + self::PASSAGES, $this->countPointsWithDenseVector($vectorlessNodeId));
        $this->assertSame(1 + 3, $this->countPointsWithDenseVector($pointlessNodeId));
        $healingState = $this->getHealingService()->findHealingState();
        $this->assertNotNull($healingState->lastSweepAt);
        $this->assertNotNull($healingState->lastSweepPassCompletedAt);
        $this->assertSame(0, $this->runHealing()->pointsWithoutVector);
    }

    public function testRetriesAreCappedAndTheLastStateIsFinal(): void
    {
        $space = $this->createSpace('heal-capped', ['heal-capped']);
        $claims = static::writerClaims('account:1', ['heal-capped']);
        $driveNodeId = (int)$this->uploadFile((int)$space['id'], 'guide.md', ContentIndexPriorityTest::buildPassagesText(4, 'guide', []), $claims, [], 'capped')['driveNode']['id'];
        $this->outageDriveContentIndexService->outageDriveTextEmbedder->isDown = true;
        $this->runQueues();
        $this->failDeferredTasksAsAnOlderRelease();
        $this->ageTasks(7 * 3600);
        $this->assertSame(1, $this->runHealing()->getFailedTaskRetries()->retriedTaskCount, 'heal.maxRetries 1: one retry');
        $this->passEmbedderPause();
        $this->runQueues();
        $this->failDeferredTasksAsAnOlderRelease();
        $this->assertStringStartsWith(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE . ' (' . DriveIndexTask::MAINTENANCE_RETRY_MARKER . '1)', (string)$this->findLastErrorCodeOfNode($driveNodeId), 'the outage lasts');
        $this->ageTasks(7 * 3600);
        $driveIndexHealing = $this->runHealing();
        $this->assertSame(0, $driveIndexHealing->getFailedTaskRetries()->retriedTaskCount);
        $this->assertSame(1, $driveIndexHealing->getFailedTaskRetries()->finalTaskCount);
        $this->assertStringStartsWith(DriveIndexTask::REASON_RETRIES_EXHAUSTED . ': ', (string)$this->findLastErrorCodeOfNode($driveNodeId));
        $failureCounts = $this->getIndexTasksService()->countTasks()->getFailureCounts();
        $this->assertSame(1, $failureCounts->countFinal());
        $this->assertSame(1, $failureCounts->countOfReason(DriveIndexTask::REASON_RETRIES_EXHAUSTED));
        $this->ageTasks(7 * 3600);
        $this->assertFalse($this->runHealing()->getFailedTaskRetries()->hasWork(), 'final: never retried again');

        // a change of the file revives the task: its retries start again
        $this->getIndexTasksService()->writeTask((int)$space['id'], $driveNodeId);
        $this->assertNull($this->findLastErrorCodeOfNode($driveNodeId));
    }

    public function testAFileWhoseTextCannotBeReadIsRetriedAndThenFinalWithItsReason(): void
    {
        $space = $this->createSpace('heal-unreadable', ['heal-unreadable']);
        $claims = static::writerClaims('account:1', ['heal-unreadable']);
        $file = $this->uploadFile((int)$space['id'], 'scan.pdf', "%PDF-1.4\n" . str_repeat('not a pdf body ', 40), $claims, [], 'unreadable');
        $this->runQueues();
        $driveDocumentText = $this->findTextOfNode((int)$file['driveNode']['id']);
        if ($driveDocumentText === null || !$driveDocumentText->isFailedExtraction()) {
            $this->markTestSkipped('The PDF text tool of this machine does not fail on the fixture (' . json_encode($driveDocumentText?->state) . ').');
        }
        $this->assertSame(1, $driveDocumentText->countFailedExtractions());
        $this->assertSame(0, $this->countTasks());

        // within the pause: no retry; after it: derived again once (heal.maxRetries 1), then final
        $this->assertSame(0, $this->runHealing()->sweepRetriedTextCount);
        $this->ageTextOfNode((int)$file['driveNode']['id'], 7 * 3600);
        $driveIndexHealing = $this->runHealing();
        $this->assertSame(1, $driveIndexHealing->sweepRetriedTextCount);
        $this->runQueues();
        $driveDocumentText = $this->findTextOfNode((int)$file['driveNode']['id']);
        $this->assertSame(2, $driveDocumentText?->countFailedExtractions());
        $this->ageTextOfNode((int)$file['driveNode']['id'], 7 * 3600);
        $driveIndexHealing = $this->runHealing();
        $this->assertSame(0, $driveIndexHealing->sweepRetriedTextCount);
        $this->assertSame(1, $driveIndexHealing->sweepFinalTextCount, 'final');
        $this->assertSame(DriveDocumentText::REASON_EXTRACTION_FAILED, $this->findTextOfNode((int)$file['driveNode']['id'])?->reason, 'its reason stays');
    }

    /**
     * The sweep moves its cursor run after run over many files and ends its pass at the last one (a field drive kept
     * its cursor at the 300th file run after run)
     */
    public function testTheSweepCursorMovesOverManyFilesRunAfterRun(): void
    {
        Config::overrideSettingForTest('CloudDrive.Server.settings.heal.sweepRatePerMinute', 1);
        Config::overrideSettingForTest('CloudDrive.Server.settings.heal.vectorsRatePerMinute', 0);
        $space = $this->createSpace('heal-cursor', ['heal-cursor']);
        $claims = static::writerClaims('account:1', ['heal-cursor']);
        $templateNodeId = (int)$this->uploadFile((int)$space['id'], 'template.md', ContentIndexPriorityTest::buildPassagesText(2, 'template', []), $claims, [], 'cursor')['driveNode']['id'];
        $this->runQueues();
        $copiedNodeIds = $this->copyFileNodeRows($templateNodeId, 40);
        $this->assertCount(40, $copiedNodeIds);
        $sweepFilesPerRun = 15;

        $driveIndexHealing = $this->runHealing();
        $healingState = $this->getHealingService()->findHealingState();
        $this->assertSame($sweepFilesPerRun, $driveIndexHealing->sweepCheckedFileCount);
        $this->assertSame(0, $driveIndexHealing->sweepFromNodeId);
        $this->assertSame($copiedNodeIds[13], $healingState->sweepAfterNodeId, 'the template and 14 copies');
        $this->assertSame($copiedNodeIds[13], $driveIndexHealing->sweepToNodeId);

        $driveIndexHealing = $this->runHealing();
        $healingState = $this->getHealingService()->findHealingState();
        $this->assertSame($copiedNodeIds[13], $driveIndexHealing->sweepFromNodeId);
        $this->assertSame($copiedNodeIds[28], $healingState->sweepAfterNodeId, 'the second run goes on after the first');
        $this->assertSame(2 * $sweepFilesPerRun, $healingState->passCheckedFileCount);
        $this->assertNull($healingState->lastSweepPassCompletedAt);

        $driveIndexHealing = $this->runHealing();
        $healingState = $this->getHealingService()->findHealingState();
        $this->assertSame(11, $driveIndexHealing->sweepCheckedFileCount, 'the rest');
        $this->assertTrue($driveIndexHealing->isSweepPassCompleted);
        $this->assertSame($copiedNodeIds[39], $driveIndexHealing->sweepToNodeId);
        $this->assertSame(0, $healingState->sweepAfterNodeId);
        $this->assertNotNull($healingState->lastSweepPassCompletedAt);
        $this->assertStringContainsString('from node ' . $copiedNodeIds[28] . ' to ' . $copiedNodeIds[39], implode("\n", $this->runMaintenanceAfterReset($copiedNodeIds[28])));
    }

    /**
     * `heal.textRequestsPerRun` 0 asks for no text derivation: a file that owes its text is counted and the sweep goes on
     * (it stopped at that file, run after run, and kept its cursor)
     */
    public function testAZeroTextBudgetNeverHoldsTheSweepCursor(): void
    {
        Config::overrideSettingForTest('CloudDrive.Server.settings.heal.sweepRatePerMinute', 1);
        Config::overrideSettingForTest('CloudDrive.Server.settings.heal.vectorsRatePerMinute', 0);
        Config::overrideSettingForTest('CloudDrive.Server.settings.heal.textRequestsPerRun', 0);
        $space = $this->createSpace('heal-budget', ['heal-budget']);
        $claims = static::writerClaims('account:1', ['heal-budget']);
        $driveNodeId = (int)$this->uploadFile((int)$space['id'], 'agenda.md', ContentIndexPriorityTest::buildPassagesText(2, 'agenda', []), $claims, [], 'budget')['driveNode']['id'];
        $this->runQueues();
        $this->assertNotNull($this->findTextOfNode($driveNodeId));
        // the stored text was lost: the sweep owes it
        $this->getBlobsService()->getObjectStorage()->deleteObject(DriveDocumentTextService::buildTextStorageKey($this->findStorageKeyOfNode($driveNodeId)));

        $driveIndexHealing = $this->runHealing();
        $this->assertSame(1, $driveIndexHealing->sweepOwedTextCount);
        $this->assertSame(0, $driveIndexHealing->sweepRequestedTextCount);
        $this->assertNull($driveIndexHealing->sweepStopReason);
        $this->assertTrue($driveIndexHealing->isSweepPassCompleted, 'the sweep went past the file');
        $this->assertSame($driveNodeId, $driveIndexHealing->sweepToNodeId);
        $this->assertStringContainsString('1 texts owed (heal.textRequestsPerRun 0)', implode("\n", $this->runMaintenance()));
    }

    /**
     * A store that answers an older state than the one just written (a cache or a lagging replica before the bucket)
     * would start every run at the old cursor: the run reads its state back and says so
     */
    public function testAStoreAnsweringAnOlderStateIsSaid(): void
    {
        Config::overrideSettingForTest('CloudDrive.Server.settings.heal.sweepRatePerMinute', 1);
        Config::overrideSettingForTest('CloudDrive.Server.settings.heal.vectorsRatePerMinute', 0);
        $space = $this->createSpace('heal-stale', ['heal-stale']);
        $claims = static::writerClaims('account:1', ['heal-stale']);
        $templateNodeId = (int)$this->uploadFile((int)$space['id'], 'template.md', ContentIndexPriorityTest::buildPassagesText(2, 'template', []), $claims, [], 'stale')['driveNode']['id'];
        $this->runQueues();
        $copiedNodeIds = $this->copyFileNodeRows($templateNodeId, 20);
        $storeDirectory = sys_get_temp_dir() . '/clouddrive-stale-state-' . bin2hex(random_bytes(6));
        $staleStateReadingObjectStorage = new StaleStateReadingObjectStorage($storeDirectory);
        $staleStateReadingObjectStorage->putObject(DriveIndexHealingService::STATE_STORAGE_KEY, (new DriveIndexHealingState())->toStoredJson(), 'application/json');
        $staleStateReadingDriveIndexHealingService = new StaleStateReadingDriveIndexHealingService(new StaleStateReadingDriveBlobsService($staleStateReadingObjectStorage));
        try {
            $driveIndexHealing = DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('maintain'), $staleStateReadingDriveIndexHealingService->runHealing(...), false);
        } finally {
            (new Filesystem())->remove($storeDirectory);
        }
        $this->assertSame($copiedNodeIds[13], $driveIndexHealing->sweepToNodeId);
        $this->assertStringContainsString('cursor ' . $copiedNodeIds[13] . ' written, 0 read back', (string)$driveIndexHealing->stateStoreProblem);
        $this->assertNull($this->runHealing()->stateStoreProblem, 'the suite\'s own store reads back what it wrote');
    }

    /** Stores a sweep cursor and runs the maintenance's self-healing step; its lines */
    protected function runMaintenanceAfterReset(int $sweepAfterNodeId): array
    {
        $healingState = $this->getHealingService()->findHealingState();
        $healingState->sweepAfterNodeId = $sweepAfterNodeId;
        $this->getBlobsService()->getObjectStorage()->putObject(DriveIndexHealingService::STATE_STORAGE_KEY, $healingState->toStoredJson(), 'application/json');
        return $this->runMaintenance();
    }

    /**
     * Copies the row of a file node `$count` times under new names (the same current version): many files without
     * uploading them; the new ids in order
     *
     * @return int[]
     */
    protected function copyFileNodeRows(int $driveNodeId, int $count): array
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $columnNames = $connection->fetchFirstColumn(
            'SELECT "column_name" FROM "information_schema"."columns" WHERE "table_schema" = current_schema() AND "table_name" = ? AND "column_name" NOT IN (?, ?, ?, ?) AND "is_generated" = ? ORDER BY "ordinal_position"',
            ['DriveNodes', 'id', 'name', 'nameSlot', 'nameFolded', 'NEVER']
        );
        $columnNames = array_values(array_filter($columnNames, static fn (string $columnName): bool => !str_starts_with($columnName, 'virtual')));
        $columnList = implode(', ', array_map(static fn (string $columnName): string => '"' . $columnName . '"', $columnNames));
        $copiedNodeIds = [];
        for ($copyNumber = 1; $copyNumber <= $count; $copyNumber++) {
            $copiedNodeIds[] = (int)$connection->fetchOne(
                'INSERT INTO "DriveNodes" (' . $columnList . ', "name", "nameSlot", "nameFolded") SELECT ' . $columnList . ', ?, ?, ? FROM "DriveNodes" WHERE "id" = ? RETURNING "id"',
                ['copy-' . $copyNumber . '.md', 'copy-' . $copyNumber . '.md', 'copy-' . $copyNumber . '.md', $driveNodeId]
            );
        }
        return $copiedNodeIds;
    }

    protected function runHealing(): DriveIndexHealing
    {
        return DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('maintain'), $this->getHealingService()->runHealing(...), false);
    }

    /** @return string[] the lines of the maintenance's self-healing step */
    protected function runMaintenance(): array
    {
        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        return DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('maintain'), $driveMaintenanceService->healContentIndex(...), false);
    }

    /** @return array<string, mixed> the JSON of `app:drive:index:status` (test-local) */
    protected function runStatusCommand(): array
    {
        /** @var DriveIndexStatus $driveIndexStatus */
        $driveIndexStatus = new DriveIndexStatus();
        $commandTester = new CommandTester($driveIndexStatus);
        $commandTester->execute(['--format' => 'json']);
        return (array)json_decode($commandTester->getDisplay(), true);
    }

    /**
     * Runs `drive_derive` and `drive_index` one job at a time on the outage service (a job whose embedder is down
     * fails as the queue's attempt; the test sends it again as the queue's retry would); stops when the queues are
     * empty or `$stopBeforeTask` answers true for the next task
     */
    protected function runQueues(?callable $stopBeforeTask = null): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        for ($jobNumber = 0; $jobNumber < 100; $jobNumber++) {
            foreach ($connection->fetchAllAssociative('SELECT "id", "body" FROM "messenger_messages" WHERE "queue_name" = ? ORDER BY "available_at", "id"', ['drive_derive']) as $row) {
                $connection->executeStatement('DELETE FROM "messenger_messages" WHERE "id" = ?', [$row['id']]);
                $fields = static::decodeMessageFields((string)$row['body']);
                if (isset($fields['driveBlobId'])) {
                    DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('derive'), $this->getDocumentTextService()->deriveTextOfBlob(...), (int)$fields['driveBlobId'], (string)($fields['fileName'] ?? ''));
                }
            }
            // a job put back for the embedder's pause waits for its time, as in the queue
            $row = $connection->fetchAssociative('SELECT "id", "body" FROM "messenger_messages" WHERE "queue_name" = ? AND "available_at" <= now() ORDER BY "available_at", "id" LIMIT 1', ['drive_index']);
            if ($row === false) {
                return;
            }
            $driveIndexTaskId = (int)(static::decodeMessageFields((string)$row['body'])['driveIndexTaskId'] ?? 0);
            if ($stopBeforeTask !== null) {
                $driveIndexTask = $this->findTask($driveIndexTaskId);
                if ($driveIndexTask !== null && $stopBeforeTask($driveIndexTask)) {
                    return;
                }
            }
            try {
                $this->outageDriveContentIndexService->runTaskById($driveIndexTaskId, true);
                $connection->executeStatement('DELETE FROM "messenger_messages" WHERE "id" = ?', [$row['id']]);
            } catch (DriveContentIndexUnavailableException) {
                // the queue's retry: the same message again (until the task is FAILED)
                if ($this->findTask($driveIndexTaskId)?->state !== DriveIndexTask::STATE_PENDING) {
                    $connection->executeStatement('DELETE FROM "messenger_messages" WHERE "id" = ?', [$row['id']]);
                }
            }
        }
        $this->fail('the queues did not drain');
    }

    /** The embedder's pause ends and the tasks put back and their jobs are due (the seconds of the back-off passing) */
    protected function passEmbedderPause(): void
    {
        $this->outageDriveContentIndexService->endDocumentEmbedderPause();
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('UPDATE "messenger_messages" SET "available_at" = now() - interval \'1 second\' WHERE "queue_name" = ?', ['drive_index']);
        $connection->executeStatement('UPDATE "' . DBDriveIndexTaskModel::getTableName() . '" SET "updated" = now() WHERE "updated" > clock_timestamp()');
    }

    /** The tasks put back for the outage end FAILED as a release before 3.15.0 left them (`taskMaxAttempts` used up) */
    protected function failDeferredTasksAsAnOlderRelease(): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement(
            'UPDATE "' . DBDriveIndexTaskModel::getTableName() . '" SET "state" = ?, "attempts" = 2, "updated" = now(), '
            . '"lastErrorCode" = regexp_replace("lastErrorCode" COLLATE "C", \' \\(' . DriveIndexTask::DEFERRAL_MARKER . '[0-9]+\\)\', \'\') WHERE "state" = ? AND "lastErrorCode" COLLATE "C" LIKE ?',
            [DriveIndexTask::STATE_FAILED, DriveIndexTask::STATE_PENDING, '%(' . DriveIndexTask::DEFERRAL_MARKER . '%']
        );
        $connection->executeStatement('DELETE FROM "messenger_messages" WHERE "queue_name" = ?', ['drive_index']);
    }

    /** Seconds until the next `drive_index` job is due */
    protected function findSecondsUntilNextIndexJob(): float
    {
        return (float)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT EXTRACT(EPOCH FROM min("available_at") - now()) FROM "messenger_messages" WHERE "queue_name" = ?',
            ['drive_index']
        );
    }

    protected function findTask(int $driveIndexTaskId): ?DriveIndexTask
    {
        $row = EntityManagerFactory::getInstance()->getConnection()->fetchAssociative('SELECT "id", "scope", "state" FROM "' . DBDriveIndexTaskModel::getTableName() . '" WHERE "id" = ?', [$driveIndexTaskId]);
        if ($row === false) {
            return null;
        }
        $driveIndexTask = new DriveIndexTask();
        $driveIndexTask->id = (int)$row['id'];
        $driveIndexTask->scope = (string)$row['scope'];
        $driveIndexTask->state = (string)$row['state'];
        return $driveIndexTask;
    }

    protected function findLastErrorCodeOfNode(int $driveNodeId): ?string
    {
        $lastErrorCode = EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT "lastErrorCode" FROM "' . DBDriveIndexTaskModel::getTableName() . '" WHERE "driveNodeId" = ? ORDER BY "id" DESC LIMIT 1', [$driveNodeId]);
        return is_string($lastErrorCode) ? $lastErrorCode : null;
    }

    /** Ages every task's last change (the pause of the maintenance's retry has passed) */
    protected function ageTasks(int $seconds): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('UPDATE "' . DBDriveIndexTaskModel::getTableName() . '" SET "updated" = now() - make_interval(secs => ?)', [$seconds]);
    }

    protected function countTasks(): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT count(*) FROM "' . DBDriveIndexTaskModel::getTableName() . '"');
    }

    protected function countTasksOfPriority(int $priority): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT count(*) FROM "' . DBDriveIndexTaskModel::getTableName() . '" WHERE "priority" = ?', [$priority]);
    }

    protected function findStorageKeyOfNode(int $driveNodeId): string
    {
        return (string)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "blob"."storageKey" FROM "DriveNodes" AS "node" JOIN "DriveFileVersions" AS "version" ON "version"."id" = "node"."currentVersionId" '
            . 'JOIN "DriveBlobs" AS "blob" ON "blob"."id" = "version"."driveBlobId" WHERE "node"."id" = ?',
            [$driveNodeId]
        );
    }

    protected function findTextOfNode(int $driveNodeId): ?DriveDocumentText
    {
        $storedJson = $this->getBlobsService()->getObjectStorage()->getObjectContent(DriveDocumentTextService::buildTextStorageKey($this->findStorageKeyOfNode($driveNodeId)));
        return is_string($storedJson) ? DriveDocumentText::fromStoredJson($storedJson) : null;
    }

    /** Moves the failure time of the node's stored text `$seconds` back (the pause of the maintenance's retry has passed) */
    protected function ageTextOfNode(int $driveNodeId, int $seconds): void
    {
        $storageKey = DriveDocumentTextService::buildTextStorageKey($this->findStorageKeyOfNode($driveNodeId));
        $driveDocumentText = DriveDocumentText::fromStoredJson((string)$this->getBlobsService()->getObjectStorage()->getObjectContent($storageKey));
        $driveDocumentText->failedAt = time() - $seconds;
        $this->getBlobsService()->getObjectStorage()->putObject($storageKey, $driveDocumentText->toStoredJson(), 'application/json');
    }

    /** The node's points with a dense vector, as Qdrant answers them */
    protected function countPointsWithDenseVector(int $driveNodeId): int
    {
        $points = $this->scrollPointsOfNode($driveNodeId);
        return count(array_filter($points, static fn (array $point): bool => is_array($point['vector']['dense'] ?? null) && $point['vector']['dense'] !== []));
    }

    /** Deletes the dense vectors of the node's points in Qdrant (what an outage on an older release left) */
    protected function deleteDenseVectorsOfNode(int $driveNodeId): void
    {
        $pointIds = array_column($this->scrollPointsOfNode($driveNodeId), 'id');
        file_get_contents($this->buildCollectionUrl() . '/points/vectors/delete?wait=true', false, stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => json_encode(['points' => $pointIds, 'vector' => ['dense']]),
        ]]));
    }

    /** @return array<int, array<string, mixed>> the node's points with their dense vector, as Qdrant answers them (test-local) */
    protected function scrollPointsOfNode(int $driveNodeId): array
    {
        $answer = file_get_contents($this->buildCollectionUrl() . '/points/scroll', false, stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => json_encode(['limit' => 1000, 'with_payload' => true, 'with_vector' => ['dense'], 'filter' => ['must' => [['key' => 'driveNodeId', 'match' => ['value' => $driveNodeId]]]]]),
        ]]));
        $decoded = json_decode((string)$answer, true);
        return is_array($decoded['result']['points'] ?? null) ? $decoded['result']['points'] : [];
    }

    protected function buildCollectionUrl(): string
    {
        $tenantId = $this->getContentIndexService()->createContentIndex()->getTenantId();
        return rtrim((string)getenv(ContentSearchTest::QDRANT_URL_TEST_ENV_NAME), '/') . '/collections/' . rawurlencode(DriveContentIndexSettings::fromConfig()->buildCollectionName($tenantId));
    }

    protected function deleteQueuedJobs(): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement('DELETE FROM "messenger_messages" WHERE "queue_name" IN (?, ?)', ['drive_derive', 'drive_index']);
    }

    /** @return array<string, mixed> the fields of a queued message (test-local) */
    protected static function decodeMessageFields(string $body): array
    {
        $decoded = json_decode($body, true);
        return is_array($decoded['fields'] ?? null) ? $decoded['fields'] : (is_array($decoded) ? $decoded : []);
    }

    protected static function setEnvironmentValue(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
            return;
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    protected function getContentIndexService(): DriveContentIndexService
    {
        /** @var DriveContentIndexService $driveContentIndexService */
        $driveContentIndexService = DDDService::instance()->getService(DriveContentIndexService::class);
        return $driveContentIndexService;
    }

    protected function getIndexTasksService(): DriveIndexTasksService
    {
        /** @var DriveIndexTasksService $driveIndexTasksService */
        $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
        return $driveIndexTasksService;
    }

    protected function getHealingService(): DriveIndexHealingService
    {
        /** @var DriveIndexHealingService $driveIndexHealingService */
        $driveIndexHealingService = DDDService::instance()->getService(DriveIndexHealingService::class);
        return $driveIndexHealingService;
    }

    protected function getDocumentTextService(): DriveDocumentTextService
    {
        /** @var DriveDocumentTextService $driveDocumentTextService */
        $driveDocumentTextService = DDDService::instance()->getService(DriveDocumentTextService::class);
        return $driveDocumentTextService;
    }

    protected function getBlobsService(): DriveBlobsService
    {
        /** @var DriveBlobsService $driveBlobsService */
        $driveBlobsService = DDDService::instance()->getService(DriveBlobsService::class);
        return $driveBlobsService;
    }
}
