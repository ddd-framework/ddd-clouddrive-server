<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Changes\DriveChangeEvent;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNode;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\MessageHandlers\DriveIndexTaskHandler;
use DDD\Domain\CloudDrive\MessageHandlers\DriveSpaceTransferMessage;
use DDD\Domain\CloudDrive\Repo\DB\Server\ContentIndex\DBDriveIndexTaskModel;
use DDD\Domain\CloudDrive\Services\Server\DriveAfterCommitService;
use DDD\Domain\CloudDrive\Services\Server\DriveChangesService;
use DDD\Domain\CloudDrive\Services\Server\DriveNodesService;
use DDD\Domain\CloudDrive\Services\Server\DriveTransactionsService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;

/**
 * Work queued for after a commit outside a request (a queue consumer, a command): the outermost transaction that
 * {@see DriveTransactionsService::runInTransaction()} opens runs it at its commit and drops it at its rollback. Before
 * 3.16.0 nothing ran it: an ingest consumer whose release recorded a change that dispatched a new index job (the
 * job's work hint waits for the commit in multi-tenant mode) ended before the ack, and the job came back every hour.
 */
class TenantAfterCommitWorkTest extends MultiTenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.enabled', true);
        Config::overrideSettingForTest('CloudDrive.Server.settings.contentIndex.engine', DriveContentIndexSettings::ENGINE_QDRANT);
    }

    protected function tearDown(): void
    {
        try {
            Config::resetSettingOverridesForTest();
        } finally {
            parent::tearDown();
        }
    }

    public function testAReleaseOutsideARequestThatDispatchesANewIndexJobLeavesNoWorkPending(): void
    {
        $driveSpace = $this->createSpaceAs('tenant-a', 'after-commit-release');
        $driveNodeId = (int)$this->uploadFileAs('tenant-a', (int)$driveSpace['id'], 'first.txt', 'the first file of an empty tenant')['driveNode']['id'];
        $hintBefore = $this->readHintSequence('tenant-a', DriveIndexTaskHandler::TRANSPORT);

        $this->runInTenant('tenant-a', function () use ($driveNodeId): void {
            $connection = EntityManagerFactory::getInstance()->getConnection();
            // the index job of the upload already ran: the release writes a new task row and dispatches its job
            $connection->executeStatement('DELETE FROM "' . DBDriveIndexTaskModel::getTableName() . '"');
            $this->assertFalse($connection->isTransactionActive(), 'as in a consumer: no transaction around the ingest');
            /** @var DriveNodesService $driveNodesService */
            $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
            $driveNode = $driveNodesService->find($driveNodeId, false);
            $this->assertInstanceOf(DriveNode::class, $driveNode);
            /** @var DriveChangesService $driveChangesService */
            $driveChangesService = DDDService::instance()->getService(DriveChangesService::class);
            $driveChangesService->recordChange($driveNode, DriveChangeEvent::EVENT_RELEASED, null, '/first.txt', actorPrincipalKey: 'system:ingest');

            $this->assertFalse($connection->isTransactionActive());
            $this->assertFalse($this->getDriveAfterCommitService()->hasPending(), 'the work queued in the change\'s transaction ran at its commit (else the consumer ends before the ack)');
            $this->assertSame(1, (int)$connection->fetchOne('SELECT COUNT(*) FROM "' . DBDriveIndexTaskModel::getTableName() . '"'), 'the release wrote a new index task');
        });
        $this->assertGreaterThan($hintBefore, $this->readHintSequence('tenant-a', DriveIndexTaskHandler::TRANSPORT), 'the index job\'s work hint was raised after the commit');
    }

    public function testARolledBackTransactionDropsOnlyItsOwnWork(): void
    {
        $driveDoctrineTransport = (new DriveDoctrineTransportFactory())->createTransport('drive-doctrine://default?queue_name=drive_transfer', [], new DriveQueueSerializer());
        $hintBefore = $this->readHintSequence('tenant-a', 'drive_transfer');

        $this->runInTenant('tenant-a', function () use ($driveDoctrineTransport): void {
            /** @var DriveTransactionsService $driveTransactionsService */
            $driveTransactionsService = DDDService::instance()->getService(DriveTransactionsService::class);
            try {
                $driveTransactionsService->runInTransaction(static function () use ($driveDoctrineTransport): void {
                    $driveDoctrineTransport->send(new Envelope(new DriveSpaceTransferMessage(4712)));
                    throw new RuntimeException('the work fails after its send');
                });
                $this->fail('the work\'s failure reaches the caller');
            } catch (RuntimeException $runtimeException) {
                $this->assertSame('the work fails after its send', $runtimeException->getMessage());
            }
            $this->assertFalse($this->getDriveAfterCommitService()->hasPending(), 'the rollback dropped the work of its transaction');
            $this->assertSame(0, (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne(
                'SELECT COUNT(*) FROM ' . DriveDoctrineTransportFactory::TABLE_NAME . ' WHERE queue_name = ?',
                ['drive_transfer']
            ), 'the send was rolled back');
        });
        $this->assertSame($hintBefore, $this->readHintSequence('tenant-a', 'drive_transfer'), 'no hint for a row that was rolled back');
    }

    protected function readHintSequence(string $tenantId, string $queueName): int
    {
        $controlConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        try {
            return (int)$controlConnection->fetchOne(
                'SELECT COALESCE(MAX(hint_seq), 0) FROM ' . static::$controlSchemaName . '.tenant_queues WHERE queue = ? AND tenant_id = ?',
                [$queueName, $tenantId]
            );
        } finally {
            $controlConnection->close();
        }
    }

    protected function getDriveAfterCommitService(): DriveAfterCommitService
    {
        /** @var DriveAfterCommitService $driveAfterCommitService */
        $driveAfterCommitService = DDDService::instance()->getService(DriveAfterCommitService::class);
        return $driveAfterCommitService;
    }
}
