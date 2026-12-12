<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveQueueSerializer;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantIsolationException;
use DDD\Domain\CloudDrive\MessageHandlers\DriveSpaceTransferMessage;
use DDD\Domain\CloudDrive\Services\Server\DriveAfterCommitService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;
use Symfony\Component\Messenger\Envelope;

/**
 * The multi-tenant job queue end to end (review finding): uploads of two tenants queue their ingests in their own
 * databases; real consumer processes (no platform database, the control store on its own role) fetch, handle and
 * acknowledge both, each job under its own tenant, and the control store records each lease under its tenant.
 */
class TenantTransportEndToEndTest extends MultiTenantApiTestCase
{
    public function testConsumersFetchHandleAndAcknowledgeTheJobsOfTwoTenants(): void
    {
        $startedAt = time() - 1;
        foreach (['tenant-a', 'tenant-b'] as $tenantId) {
            $driveSpace = $this->createSpaceAs($tenantId, 'space-' . $tenantId);
            $this->uploadFileAs($tenantId, (int)$driveSpace['id'], 'job.txt', 'job of ' . $tenantId);
            $this->assertSame(1, $this->countQueuedRows($tenantId), $tenantId . ' queues its ingest in its own database');
        }

        $consumer = $this->runConsumer('drive_ingest', 2);
        $this->assertSame(0, $consumer->getExitCode(), $consumer->getOutput() . $consumer->getErrorOutput());

        foreach (['tenant-a', 'tenant-b'] as $tenantId) {
            $this->assertSame(0, $this->countQueuedRows($tenantId), $tenantId . '\'s job was acknowledged (its row deleted)');
            $this->assertSame([DriveBlob::STATE_RELEASED], $this->findBlobStates($tenantId), $tenantId . '\'s job was handled in its own database');
        }
        $ackedLeasesByTenant = static::openSuperuserConnection('ddd_clouddrive_server_test')->fetchAllKeyValue(
            'SELECT tenant_id, pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.leases WHERE outcome = \'ACKED\' AND admitted_at >= pg_catalog.to_timestamp(' . $startedAt . ') GROUP BY tenant_id ORDER BY tenant_id'
        );
        $this->assertSame(['tenant-a' => 1, 'tenant-b' => 1], array_map('intval', $ackedLeasesByTenant), 'one acknowledged lease per tenant, under its tenant');
    }

    public function testTheCountAndSetupOfATransportUseTheActiveTenant(): void
    {
        $driveSpace = $this->createSpaceAs('tenant-a', 'space-count');
        $this->uploadFileAs('tenant-a', (int)$driveSpace['id'], 'c.txt', 'count');
        // built like the container's transport: before any tenant is entered (an unbound placeholder connection)
        $driveDoctrineTransport = (new DriveDoctrineTransportFactory())->createTransport('drive-doctrine://default?queue_name=drive_ingest', [], new DriveQueueSerializer());
        $this->assertSame(1, $this->runInTenant('tenant-a', static fn (): int => $driveDoctrineTransport->getMessageCount()));
        $this->assertSame(0, $this->runInTenant('tenant-b', static fn (): int => $driveDoctrineTransport->getMessageCount()));
        $this->runInTenant('tenant-b', static fn () => $driveDoctrineTransport->setup());
        try {
            $driveDoctrineTransport->getMessageCount();
            $this->fail('a count without a tenant must fail closed');
        } catch (DriveTenantIsolationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testTheWorkHintIsRaisedOnlyAfterTheSendersCommit(): void
    {
        $driveDoctrineTransport = (new DriveDoctrineTransportFactory())->createTransport('drive-doctrine://default?queue_name=drive_transfer', [], new DriveQueueSerializer());
        $controlConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        $readHintSequence = static fn (): int => (int)$controlConnection->fetchOne(
            'SELECT COALESCE(MAX(hint_seq), 0) FROM ' . static::$controlSchemaName . '.tenant_queues WHERE queue = ? AND tenant_id = ?',
            ['drive_transfer', 'tenant-a']
        );
        $hintBefore = $readHintSequence();
        $this->runInTenant('tenant-a', function () use ($driveDoctrineTransport, $readHintSequence, $hintBefore): void {
            $connection = EntityManagerFactory::getInstance()->getConnection();
            $connection->beginTransaction();
            $driveDoctrineTransport->send(new Envelope(new DriveSpaceTransferMessage(4711)));
            $this->assertSame($hintBefore, $readHintSequence(), 'no hint while the row is not committed (a poll would lower it again)');
            $connection->commit();
            /** @var DriveAfterCommitService $driveAfterCommitService */
            $driveAfterCommitService = DDDService::instance()->getService(DriveAfterCommitService::class);
            $driveAfterCommitService->runPending();
        });
        $this->assertSame($hintBefore + 1, $readHintSequence(), 'raised after the commit');
        $controlConnection->close();
    }

    public function testAJobWhoseConsumerDiedKeepsItsTenantAsked(): void
    {
        // a row delivered two hours ago and never acknowledged: its consumer died (OOM) in the middle of the job
        $this->runInTenant('tenant-a', static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'INSERT INTO ' . DriveDoctrineTransportFactory::TABLE_NAME . ' (body, headers, queue_name, created_at, available_at, delivered_at)
             VALUES (?, ?, ?, pg_catalog.now() - interval \'3 hours\', pg_catalog.now() - interval \'3 hours\', pg_catalog.now() - interval \'2 hours\')',
            ['{}', '{}', 'drive_transfer']
        ));
        $driveDoctrineConnection = DriveDoctrineTransportFactory::createConnection('drive-doctrine://default?queue_name=drive_transfer');
        $nextAvailableAt = $this->runInTenant('tenant-a', static function () use ($driveDoctrineConnection): ?int {
            $driveDoctrineConnection->bindToActiveScope();
            return $driveDoctrineConnection->findNextAvailableAt();
        });
        $this->assertNotNull($nextAvailableAt, 'the hint of an empty fetch names the row due again');
        $this->assertLessThanOrEqual(time(), $nextAvailableAt);

        $controlConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        $controlConnection->executeStatement('DELETE FROM ' . static::$controlSchemaName . '.tenant_queues');
        $probe = $this->runConsole(['app:drive:tenants:probe', '--probeTenant=tenant-a', '--no-ansi'], 60);
        $this->assertSame(0, $probe->getExitCode(), $probe->getOutput() . $probe->getErrorOutput());
        $notBefore = $controlConnection->fetchOne(
            'SELECT pg_catalog.date_part(\'epoch\', not_before)::bigint FROM ' . static::$controlSchemaName . '.tenant_queues WHERE queue = ? AND tenant_id = ?',
            ['drive_transfer', 'tenant-a']
        );
        $controlConnection->close();
        $this->assertNotFalse($notBefore, 'the prober hints the tenant of a row due again');
        $this->assertLessThanOrEqual(time(), (int)$notBefore);
    }

    protected function countQueuedRows(string $tenantId): int
    {
        return (int)$this->runInTenant($tenantId, static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ' . DriveDoctrineTransportFactory::TABLE_NAME
        ));
    }

    /** @return string[] */
    protected function findBlobStates(string $tenantId): array
    {
        return $this->runInTenant($tenantId, static fn (): array => EntityManagerFactory::getInstance()->getConnection()->fetchFirstColumn(
            'SELECT "state" FROM "' . \DDD\Domain\CloudDrive\Repo\DB\Server\Blobs\DBDriveBlobModel::getTableName() . '" ORDER BY "id"'
        ));
    }
}
