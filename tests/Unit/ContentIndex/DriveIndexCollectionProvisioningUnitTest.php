<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHealing;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Infrastructure\Libs\Config;
use DDD\Tests\CloudDriveServer\Support\ProvisionRecordingDriveContentIndexService;
use DDD\Tests\CloudDriveServer\Support\ProvisionTestDriveIndexHealingService;
use DDD\Tests\CloudDriveServer\Support\ScriptedCollectionDriveQdrantContentIndex;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * The maintenance provisions a tenant's missing collection itself (the content index switched on, nobody ran
 * `app:drive:index:provision`): once, with every file queued as `app:drive:index:reconcile` does and one INFO line
 * naming the tenant; an existing collection is left alone (also one of another size, which is said); a search service
 * that does not answer gets no attempt; a refused creation is logged and tried again by the next run.
 */
class DriveIndexCollectionProvisioningUnitTest extends TestCase
{
    protected ScriptedCollectionDriveQdrantContentIndex $scriptedCollectionDriveQdrantContentIndex;

    protected ProvisionRecordingDriveContentIndexService $provisionRecordingDriveContentIndexService;

    protected ProvisionTestDriveIndexHealingService $provisionTestDriveIndexHealingService;

    protected function setUp(): void
    {
        parent::setUp();
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.embedder.dimensions', 64);
        $this->scriptedCollectionDriveQdrantContentIndex = new ScriptedCollectionDriveQdrantContentIndex('tenant-one');
        $this->provisionRecordingDriveContentIndexService = new ProvisionRecordingDriveContentIndexService($this->scriptedCollectionDriveQdrantContentIndex, 155);
        $this->provisionTestDriveIndexHealingService = new ProvisionTestDriveIndexHealingService($this->provisionRecordingDriveContentIndexService);
    }

    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

    public function testAMissingCollectionIsProvisionedAndReconciledOnce(): void
    {
        $firstHealing = new DriveIndexHealing();
        $this->assertTrue($this->provisionTestDriveIndexHealingService->provisionMissingCollection($firstHealing, $this->scriptedCollectionDriveQdrantContentIndex, false));
        $this->assertSame(DriveIndexHealingService::COLLECTION_PROVISIONED, $firstHealing->collectionProvisioning);
        $this->assertSame(155, $firstHealing->collectionProvisionQueuedFileCount);
        $this->assertSame(64, $this->scriptedCollectionDriveQdrantContentIndex->collectionDenseDimensions, 'created with the settings\' dimensions');
        $infoLines = $this->provisionTestDriveIndexHealingService->recordingLogger->findLinesOfLevel(LogLevel::INFO);
        $this->assertCount(1, $infoLines, 'one INFO line');
        $this->assertStringContainsString('tenant tenant-one', $infoLines[0]);
        $this->assertStringContainsString('queued 155 files', $infoLines[0]);
        $this->assertContains('content index healing: the missing collection provisioned, 155 files queued', DriveMaintenanceService::buildHealingResultLines($firstHealing, false));

        // the next run finds it: nothing created or queued again
        $secondHealing = new DriveIndexHealing();
        $this->assertTrue($this->scriptedCollectionDriveQdrantContentIndex->isAvailable());
        $this->assertTrue($this->provisionTestDriveIndexHealingService->provisionMissingCollection($secondHealing, $this->scriptedCollectionDriveQdrantContentIndex, false));
        $this->assertNull($secondHealing->collectionProvisioning);
        $this->assertSame(1, $this->provisionRecordingDriveContentIndexService->provisionTenantCount);
        $this->assertSame(1, $this->provisionRecordingDriveContentIndexService->reconcileCount);
    }

    public function testAnExistingCollectionIsLeftAloneAlsoWithAnotherSize(): void
    {
        $this->scriptedCollectionDriveQdrantContentIndex->collectionDenseDimensions = 64;
        $driveIndexHealing = new DriveIndexHealing();
        $this->assertTrue($this->provisionTestDriveIndexHealingService->provisionMissingCollection($driveIndexHealing, $this->scriptedCollectionDriveQdrantContentIndex, false));
        $this->provisionTestDriveIndexHealingService->checkCollectionDimensions($driveIndexHealing, $this->scriptedCollectionDriveQdrantContentIndex, $this->provisionRecordingDriveContentIndexService->getSettings());
        $this->assertNull($driveIndexHealing->collectionProvisioning);
        $this->assertNull($driveIndexHealing->collectionDimensionsProblem);

        // another size than the settings: never recreated (the scripted engine throws on a drop), said in the run's lines
        $this->scriptedCollectionDriveQdrantContentIndex->collectionDenseDimensions = 1024;
        $driveIndexHealing = new DriveIndexHealing();
        $this->assertTrue($this->provisionTestDriveIndexHealingService->provisionMissingCollection($driveIndexHealing, $this->scriptedCollectionDriveQdrantContentIndex, false));
        $this->provisionTestDriveIndexHealingService->checkCollectionDimensions($driveIndexHealing, $this->scriptedCollectionDriveQdrantContentIndex, $this->provisionRecordingDriveContentIndexService->getSettings());
        $this->assertStringContainsString('vectors of 1024 dimensions, contentIndex.embedder.dimensions is 64', (string)$driveIndexHealing->collectionDimensionsProblem);
        $this->assertCount(1, $this->provisionTestDriveIndexHealingService->recordingLogger->findLinesOfLevel(LogLevel::WARNING));
        $this->assertSame(1024, $this->scriptedCollectionDriveQdrantContentIndex->collectionDenseDimensions);
        $this->assertSame(0, $this->scriptedCollectionDriveQdrantContentIndex->provisionCount);
        $this->assertSame(0, $this->provisionRecordingDriveContentIndexService->reconcileCount);
        $this->assertNull(DriveIndexHealingService::buildCollectionDimensionsProblem(null, 64), 'a missing collection is no size problem');
    }

    public function testASearchServiceThatDoesNotAnswerGetsNoAttempt(): void
    {
        $this->scriptedCollectionDriveQdrantContentIndex->isEngineDown = true;
        for ($run = 1; $run <= 3; $run++) {
            $driveIndexHealing = new DriveIndexHealing();
            $this->assertFalse($this->provisionTestDriveIndexHealingService->provisionMissingCollection($driveIndexHealing, $this->scriptedCollectionDriveQdrantContentIndex, false));
            $this->assertNull($driveIndexHealing->collectionProvisioning, 'the run stops with ENGINE_UNAVAILABLE as before');
        }
        $this->assertSame(0, $this->scriptedCollectionDriveQdrantContentIndex->provisionCount);
        $this->assertSame(0, $this->provisionRecordingDriveContentIndexService->provisionTenantCount);
        $this->assertSame([], $this->provisionTestDriveIndexHealingService->recordingLogger->lines);
    }

    public function testARefusedCreationIsLoggedAndTriedAgainByTheNextRun(): void
    {
        $this->scriptedCollectionDriveQdrantContentIndex->isProvisionRefused = true;
        $driveIndexHealing = new DriveIndexHealing();
        $this->assertFalse($this->provisionTestDriveIndexHealingService->provisionMissingCollection($driveIndexHealing, $this->scriptedCollectionDriveQdrantContentIndex, false));
        $this->assertSame(DriveIndexHealingService::COLLECTION_PROVISION_FAILED, $driveIndexHealing->collectionProvisioning);
        $this->assertStringContainsString('403', (string)$driveIndexHealing->collectionProvisionProblem);
        $warningLines = $this->provisionTestDriveIndexHealingService->recordingLogger->findLinesOfLevel(LogLevel::WARNING);
        $this->assertCount(1, $warningLines);
        $this->assertStringContainsString('tenant tenant-one', $warningLines[0]);
        $this->assertSame(0, $this->provisionRecordingDriveContentIndexService->reconcileCount, 'no files queued without a collection');

        $this->scriptedCollectionDriveQdrantContentIndex->isProvisionRefused = false;
        $driveIndexHealing = new DriveIndexHealing();
        $this->assertTrue($this->provisionTestDriveIndexHealingService->provisionMissingCollection($driveIndexHealing, $this->scriptedCollectionDriveQdrantContentIndex, false));
        $this->assertSame(DriveIndexHealingService::COLLECTION_PROVISIONED, $driveIndexHealing->collectionProvisioning);
        $this->assertSame(1, $this->provisionRecordingDriveContentIndexService->reconcileCount);
    }

    public function testADryRunOnlySaysWhatARealRunWouldDo(): void
    {
        $driveIndexHealing = new DriveIndexHealing();
        $driveIndexHealing->isDryRun = true;
        $this->assertFalse($this->provisionTestDriveIndexHealingService->provisionMissingCollection($driveIndexHealing, $this->scriptedCollectionDriveQdrantContentIndex, true));
        $this->assertSame(DriveIndexHealingService::COLLECTION_PROVISION_DUE, $driveIndexHealing->collectionProvisioning);
        $this->assertSame(0, $this->scriptedCollectionDriveQdrantContentIndex->provisionCount);
        $this->assertSame(0, $this->provisionRecordingDriveContentIndexService->reconcileCount);
        $this->assertContains('content index healing (dry run, would): provision the missing collection and queue every file', DriveMaintenanceService::buildHealingResultLines($driveIndexHealing, true));
    }
}
