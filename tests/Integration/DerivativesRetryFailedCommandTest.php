<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Repo\DB\Server\Derivatives\DBDriveBlobDerivativeModel;
use DDD\Domain\CloudDrive\Repo\DB\Server\Versions\DBDriveFileVersionModel;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Infrastructure\Services\DDDService;
use DDD\Symfony\Commands\CloudDrive\DriveDerivativesRetryFailed;
use DDD\Tests\CloudDriveServer\Support\DrivePictureFixtures;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:drive:derivatives:retry-failed`: FAILED previews of the named reasons (also set by hand) go back to PENDING and
 * the next maintenance sends their jobs; `--blob` narrows, `--dryRun` changes nothing, other reasons stay FAILED
 */
class DerivativesRetryFailedCommandTest extends ServerApiTestCase
{
    public function testFailedPreviewsOfTheNamedReasonsGoBackToPendingAndAreSentAgain(): void
    {
        $space = $this->createSpace('retry', ['retry']);
        $claims = static::writerClaims('account:3', ['retry']);
        $blobIds = [];
        foreach ([[40, 30], [41, 30], [42, 30], [43, 30]] as [$width, $height]) {
            $node = $this->uploadFile((int)$space['id'], "picture-{$width}.png", DrivePictureFixtures::buildPng($width, $height), $claims)['driveNode'];
            $blobIds[] = $this->findBlobIdOfVersion((int)$node['currentVersionId']);
        }
        [$diedBlobId, $setByHandBlobId, $exhaustedBlobId, $otherReasonBlobId] = $blobIds;
        $this->failRows($diedBlobId, 'RENDER_PROCESS_DIED', 'the render process died 2 times on this file');
        $this->failRows($setByHandBlobId, 'UNDECODABLE', 'set by devops: poison item, held back');
        $this->failRows($exhaustedBlobId, 'ATTEMPTS_EXHAUSTED', '5 jobs ended without a result');
        $this->failRows($otherReasonBlobId, 'TOO_MANY_PIXELS', '16000 x 15000 pixels');
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $connection->executeStatement('DELETE FROM ' . DriveDoctrineTransportFactory::TABLE_NAME);

        $dryRunCommandTester = new CommandTester(new DriveDerivativesRetryFailed());
        $this->assertSame(Command::SUCCESS, $dryRunCommandTester->execute(['--reason' => ['RENDER_PROCESS_DIED,UNDECODABLE'], '--dryRun' => true]));
        $this->assertStringContainsString(sprintf('UNDECODABLE: 1 blobs would be retried: %d', $setByHandBlobId), $dryRunCommandTester->getDisplay());
        $this->assertStringContainsString(sprintf('RENDER_PROCESS_DIED: 1 blobs would be retried: %d', $diedBlobId), $dryRunCommandTester->getDisplay());
        $this->assertSame('FAILED', $this->findState($diedBlobId), 'the dry run changes nothing');

        // --blob narrows to the named blobs
        $commandTester = new CommandTester(new DriveDerivativesRetryFailed());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--reason' => ['RENDER_PROCESS_DIED', 'UNDECODABLE', 'ATTEMPTS_EXHAUSTED'], '--blob' => [(string)$setByHandBlobId, (string)$exhaustedBlobId]]));
        $this->assertStringContainsString('6 derivatives of 2 blobs back to PENDING', preg_replace('/\s+/', ' ', $commandTester->getDisplay()));
        $this->assertSame(['PENDING', 'PENDING', 'FAILED', 'FAILED'], [$this->findState($setByHandBlobId), $this->findState($exhaustedBlobId), $this->findState($diedBlobId), $this->findState($otherReasonBlobId)]);
        $retriedRow = $connection->fetchAssociative(
            'SELECT "attempts", "failureReasonCode", "failureDetail" FROM "' . DBDriveBlobDerivativeModel::getTableName() . '" WHERE "driveBlobId" = ? AND "kind" = \'TILE\'',
            [$setByHandBlobId]
        );
        $this->assertSame([0, null, null], [(int)$retriedRow['attempts'], $retriedRow['failureReasonCode'], $retriedRow['failureDetail']]);

        $this->assertSame(Command::SUCCESS, (new CommandTester(new DriveDerivativesRetryFailed()))->execute(['--reason' => ['RENDER_PROCESS_DIED']]));
        $this->assertSame('PENDING', $this->findState($diedBlobId));
        $this->assertSame('FAILED', $this->findState($otherReasonBlobId), 'a reason not named stays FAILED');

        // the next maintenance sends a job for each retried blob, and the job makes the previews
        $this->runDerivativesMaintenance();
        $this->assertSame(3, $this->countQueuedMessages('drive_render'));
        $this->deriveBlob($setByHandBlobId);
        $this->assertSame('READY', $this->findState($setByHandBlobId));
    }

    public function testAReasonMustBeNamed(): void
    {
        $commandTester = new CommandTester(new DriveDerivativesRetryFailed());
        $this->assertSame(Command::FAILURE, $commandTester->execute([]));
        $this->assertStringContainsString('Name the failure reason codes', $commandTester->getDisplay());
        $this->assertSame(Command::FAILURE, (new CommandTester(new DriveDerivativesRetryFailed()))->execute(['--reason' => ['died; DROP']]));
    }

    protected function failRows(int $driveBlobId, string $failureReasonCode, string $failureDetail): void
    {
        EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'UPDATE "' . DBDriveBlobDerivativeModel::getTableName() . '" SET "state" = \'FAILED\', "attempts" = 2, "failureReasonCode" = ?, "failureDetail" = ?, "failedAt" = NOW() WHERE "driveBlobId" = ?',
            [$failureReasonCode, $failureDetail, $driveBlobId]
        );
    }

    protected function deriveBlob(int $driveBlobId): void
    {
        /** @var DriveBlobDerivativesService $driveBlobDerivativesService */
        $driveBlobDerivativesService = DDDService::instance()->getService(DriveBlobDerivativesService::class);
        DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('derive'), $driveBlobDerivativesService->deriveBlob(...), $driveBlobId);
    }

    protected function runDerivativesMaintenance(): void
    {
        /** @var DriveMaintenanceService $driveMaintenanceService */
        $driveMaintenanceService = DDDService::instance()->getService(DriveMaintenanceService::class);
        DriveCallContextService::instance()->runWithClaims(DriveCallClaims::forSystem('maintain'), $driveMaintenanceService->maintainBlobDerivatives(...), false);
    }

    protected function findBlobIdOfVersion(int $driveFileVersionId): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "driveBlobId" FROM "' . DBDriveFileVersionModel::getTableName() . '" WHERE "id" = ?',
            [$driveFileVersionId]
        );
    }

    protected function countQueuedMessages(string $queueName): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ' . DriveDoctrineTransportFactory::TABLE_NAME . ' WHERE queue_name = ?',
            [$queueName]
        );
    }

    protected function findState(int $driveBlobId): string
    {
        $states = EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT "state" FROM "' . DBDriveBlobDerivativeModel::getTableName() . '" WHERE "driveBlobId" = ?',
            [$driveBlobId]
        );
        return implode(',', $states);
    }
}
