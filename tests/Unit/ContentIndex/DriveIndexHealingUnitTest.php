<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHealingState;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTaskFailureCount;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTaskFailureCounts;
use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Entities\Server\Settings\DriveHealSettings;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService;
use DDD\Infrastructure\Libs\Config;
use PHPUnit\Framework\TestCase;

/**
 * The self-healing of the content index without a database: the `heal` settings and their defaults, which FAILED
 * reasons are retried and which are final, the retry count of a failed text extraction (also of a text stored before
 * the count existed), the stored state of the sweep, the retry mark beside the process deaths of a preview, which
 * swept file should have index points.
 */
class DriveIndexHealingUnitTest extends TestCase
{
    protected function tearDown(): void
    {
        Config::resetSettingOverridesForTest();
        parent::tearDown();
    }

    public function testTheHealSettingsHaveDefaultsAndPerRunBudgets(): void
    {
        $driveHealSettings = DriveHealSettings::fromConfig();
        $this->assertSame(20, $driveHealSettings->vectorsRatePerMinute);
        $this->assertSame(20, $driveHealSettings->sweepRatePerMinute);
        $this->assertSame(10, $driveHealSettings->textRequestsPerRun);
        $this->assertSame(6, $driveHealSettings->retryPauseHours);
        $this->assertSame(3, $driveHealSettings->maxRetries);
        $this->assertSame(300, $driveHealSettings->getVectorFilesPerRun(), '20 per minute over the 15 minutes between runs');
        $this->assertSame(300, $driveHealSettings->getSweepFilesPerRun());
        $this->assertSame(360, $driveHealSettings->getRetryPauseMinutes());
        $driveHealSettings = DriveHealSettings::fromArray(['vectorsRatePerMinute' => 0, 'maxRetries' => -2, 'retryPauseHours' => '1']);
        $this->assertSame(0, $driveHealSettings->getVectorFilesPerRun(), 'rate 0 switches the step off');
        $this->assertSame(0, $driveHealSettings->maxRetries, 'never below 0');
        $this->assertSame(60, $driveHealSettings->getRetryPauseMinutes());
    }

    public function testOnlyFailuresOutsideTheFileAreRetried(): void
    {
        foreach (DriveIndexTask::OUTSIDE_FAILURE_REASON_CODES as $reasonCode) {
            $this->assertFalse(DriveIndexTaskFailureCount::create($reasonCode, 1)->isFinal, $reasonCode . ' is retried');
        }
        $this->assertContains(DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE, DriveIndexTask::OUTSIDE_FAILURE_REASON_CODES);
        $this->assertContains(DriveContentIndexUnavailableException::REASON_ENGINE_UNAVAILABLE, DriveIndexTask::OUTSIDE_FAILURE_REASON_CODES);
        foreach ([DriveIndexTask::REASON_RETRIES_EXHAUSTED, DriveIndexTask::REASON_FAILED, DriveIndexTask::REASON_UNKNOWN] as $reasonCode) {
            $this->assertTrue(DriveIndexTaskFailureCount::create($reasonCode, 1)->isFinal, $reasonCode . ' is final');
        }
        $driveIndexTaskFailureCounts = new DriveIndexTaskFailureCounts();
        foreach ([DriveContentIndexUnavailableException::REASON_EMBEDDER_UNAVAILABLE => 7, DriveIndexTask::REASON_RETRIES_EXHAUSTED => 2, DriveIndexTask::REASON_FAILED => 1] as $reasonCode => $taskCount) {
            $driveIndexTaskFailureCount = DriveIndexTaskFailureCount::create($reasonCode, $taskCount);
            $driveIndexTaskFailureCounts->add($driveIndexTaskFailureCount);
        }
        $this->assertSame(7, $driveIndexTaskFailureCounts->countAwaitingRetry());
        $this->assertSame(3, $driveIndexTaskFailureCounts->countFinal());
        $this->assertSame(2, $driveIndexTaskFailureCounts->countOfReason(DriveIndexTask::REASON_RETRIES_EXHAUSTED));
        $this->assertSame(0, $driveIndexTaskFailureCounts->countOfReason(DriveContentIndexUnavailableException::REASON_NOT_CONFIGURED));
    }

    public function testAFailedExtractionIsRetriedAfterThePauseUntilItsRetriesAreUsedUp(): void
    {
        $now = 1_000_000;
        $driveDocumentText = DriveDocumentText::withoutText(DriveDocumentText::STATE_FAILED, DriveDocumentText::REASON_EXTRACTION_FAILED);
        $driveDocumentText->failedExtractionCount = 1;
        $driveDocumentText->failedAt = $now - 3600;
        $this->assertFalse($driveDocumentText->isExtractionRetriedByMaintenance(3, 6 * 3600, $now), 'within the pause');
        $this->assertTrue($driveDocumentText->isExtractionRetriedByMaintenance(3, 3000, $now), 'after the pause');
        $driveDocumentText->failedExtractionCount = 4;
        $this->assertFalse($driveDocumentText->isExtractionRetriedByMaintenance(3, 0, $now), 'the first extraction and 3 retries failed: final');

        // stored before the count existed: one failure, no time, retried at once
        $legacyDriveDocumentText = DriveDocumentText::fromStoredJson((string)json_encode(['generatorVersion' => DriveDocumentText::GENERATOR_VERSION, 'state' => DriveDocumentText::STATE_FAILED, 'reason' => DriveDocumentText::REASON_EXTRACTION_FAILED]));
        $this->assertSame(1, $legacyDriveDocumentText->countFailedExtractions());
        $this->assertNull($legacyDriveDocumentText->failedAt);
        $this->assertTrue($legacyDriveDocumentText->isExtractionRetriedByMaintenance(3, 6 * 3600, $now));
        $this->assertFalse($legacyDriveDocumentText->isExtractionRetriedByMaintenance(0, 0, $now), 'heal.maxRetries 0: never retried');

        $notApplicableText = DriveDocumentText::withoutText(DriveDocumentText::STATE_NOT_APPLICABLE, DriveDocumentText::REASON_TOO_LARGE);
        $this->assertFalse($notApplicableText->isFailedExtraction(), 'a refusal of the file itself is never retried');
        $this->assertFalse($notApplicableText->isExtractionRetriedByMaintenance(3, 0, $now));

        $readBack = DriveDocumentText::fromStoredJson($driveDocumentText->toStoredJson());
        $this->assertSame(4, $readBack->failedExtractionCount);
        $this->assertSame($now - 3600, $readBack->failedAt);
    }

    public function testTheSweepStateIsStoredAndAPassStartsAtTheFirstFile(): void
    {
        $emptyState = DriveIndexHealingState::fromStoredJson(null);
        $this->assertSame(0, $emptyState->sweepAfterNodeId);
        $this->assertNull($emptyState->lastSweepAt);
        $this->assertSame(0, DriveIndexHealingState::fromStoredJson('not json')->sweepAfterNodeId);

        $driveIndexHealingState = new DriveIndexHealingState();
        $driveIndexHealingState->sweepAfterNodeId = 4711;
        $driveIndexHealingState->lastSweepAt = 1_700_000_000;
        $driveIndexHealingState->passQueuedFileCount = 3;
        $driveIndexHealingState->pointsWithoutVector = 12;
        $readBack = DriveIndexHealingState::fromStoredJson($driveIndexHealingState->toStoredJson());
        $this->assertSame(4711, $readBack->sweepAfterNodeId);
        $this->assertSame(1_700_000_000, $readBack->lastSweepAt);
        $this->assertSame(3, $readBack->passQueuedFileCount);
        $this->assertSame(12, $readBack->pointsWithoutVector);
        $this->assertNull($readBack->lastSweepPassCompletedAt);

        $readBack->startNextPass(1_700_000_900);
        $this->assertSame(0, $readBack->sweepAfterNodeId);
        $this->assertSame(0, $readBack->passQueuedFileCount);
        $this->assertSame(1_700_000_900, $readBack->lastSweepPassCompletedAt);
        $this->assertStringContainsString('.index-', DriveIndexHealingService::STATE_STORAGE_KEY, 'dropping the index deletes the state with it');
    }

    public function testTheRetryMarkOfAPreviewKeepsItsProcessDeathsReadable(): void
    {
        $detail = DriveBlobDerivativesService::PROCESS_DEATHS_DETAIL_PREFIX . '2 (' . DriveBlobDerivative::MAINTENANCE_RETRY_DETAIL_PREFIX . '1)';
        $this->assertSame(2, DriveBlobDerivativesService::countProcessDeathsOfDetail($detail));
        $this->assertSame(0, DriveBlobDerivativesService::countProcessDeathsOfDetail(DriveBlobDerivative::MAINTENANCE_RETRY_DETAIL_PREFIX . '1'));
        $this->assertNotSame(DriveBlobDerivative::FAILURE_ATTEMPTS_EXHAUSTED, DriveBlobDerivative::FAILURE_RETRIES_EXHAUSTED);
    }

    public function testASweptFileShouldHaveIndexPointsOnlyWhenLiveReleasedAndNotOff(): void
    {
        $driveContentIndexSettings = DriveContentIndexSettings::fromArray(['enabled' => true, 'engine' => DriveContentIndexSettings::ENGINE_QDRANT]);
        $sweptFileRow = [
            'isTrashed' => false, 'isSystem' => false, 'hasTask' => false, 'blobState' => DriveBlob::STATE_RELEASED,
            'spaceKind' => 'account', 'audience' => null, 'rootFolderName' => 'Projects',
        ];
        $this->assertTrue(DriveIndexHealingService::isSweptFileIndexable($sweptFileRow, $driveContentIndexSettings));
        $this->assertFalse(DriveIndexHealingService::isSweptFileIndexable(['isTrashed' => true] + $sweptFileRow, $driveContentIndexSettings));
        $this->assertFalse(DriveIndexHealingService::isSweptFileIndexable(['isSystem' => true] + $sweptFileRow, $driveContentIndexSettings));
        $this->assertFalse(DriveIndexHealingService::isSweptFileIndexable(['hasTask' => true] + $sweptFileRow, $driveContentIndexSettings), 'a file with a task is left to it');
        $this->assertFalse(DriveIndexHealingService::isSweptFileIndexable(['blobState' => null] + $sweptFileRow, $driveContentIndexSettings));
        $this->assertFalse(DriveIndexHealingService::isSweptFileIndexable(['spaceKind' => DriveSpace::EXTERNAL_SPACE_KIND] + $sweptFileRow, $driveContentIndexSettings));
        $offSettings = DriveContentIndexSettings::fromArray(['enabled' => true, 'engine' => DriveContentIndexSettings::ENGINE_QDRANT, 'defaultDepth' => DriveContentIndexSettings::DEPTH_OFF]);
        $this->assertFalse(DriveIndexHealingService::isSweptFileIndexable($sweptFileRow, $offSettings));
    }
}
