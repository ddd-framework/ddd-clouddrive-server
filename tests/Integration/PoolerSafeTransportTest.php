<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;

/**
 * The job queue on the Doctrine transport keeps no session state (docs/operations.md › Pooler): send, get (row lock
 * inside a transaction, SKIP LOCKED) and ack, polling only. With DDD_CLOUDDRIVE_SERVER_TEST_PG_PORT=5437 the whole
 * suite runs through PgBouncer in transaction mode (tests/Integration/docker-compose.yml, profile `pooler`).
 */
class PoolerSafeTransportTest extends ServerApiTestCase
{
    public function testSendGetAckWithoutNotify(): void
    {
        $connection = DriveDoctrineTransportFactory::createConnection('drive-doctrine://default?queue_name=drive_transfer');
        $this->assertFalse($connection->getConfiguration()['use_notify'] ?? false);
        $messageId = $connection->send('{"probe":true}', ['type' => 'probe']);
        $this->assertSame(1, $connection->getMessageCount());
        $received = $connection->get();
        $this->assertNotNull($received);
        $this->assertSame((string)$messageId, (string)$received['id']);
        $this->assertNull($connection->get(), 'a delivered message is not handed out twice');
        $this->assertTrue($connection->ack((string)$received['id']));
        $this->assertSame(0, $connection->getMessageCount());
    }

    public function testNoSessionSettingLeaks(): void
    {
        $databaseConnection = EntityManagerFactory::getInstance()->getConnection();
        $this->assertSame('0', (string)$databaseConnection->fetchOne("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()"), 'no advisory lock outlives its transaction');
        $this->createSpace('pooler:space', ['pooler']);
        $this->assertSame('0', (string)$databaseConnection->fetchOne("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()"));
        $this->assertSame('0', (string)$databaseConnection->fetchOne("SELECT count(*) FROM pg_listening_channels()"), 'no LISTEN');
    }
}
