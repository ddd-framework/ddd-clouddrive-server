<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveRestoreGenerationsService;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Presentation\Api\Server\CloudDrive\DriveMetricsController;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use DateTimeImmutable;
use DateTimeZone;

/**
 * What operating the service needs beside its API (docs/operations.md): the release header on every answer, `/metrics`
 * for the monitoring, the epoch of the feed (docs/api.md J1, 3.4).
 */
class OperationsReadinessTest extends ServerApiTestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['APP_RELEASE'], $_SERVER['APP_RELEASE']);
        parent::tearDown();
    }

    // A. X-App-Release

    public function testEveryAnswerCarriesTheRelease(): void
    {
        unset($_ENV['APP_RELEASE'], $_SERVER['APP_RELEASE']);
        $this->assertSame('dev', $this->callApi('GET', '/healthz', credential: '')->headers->get('X-App-Release'), 'without a value: dev');
        $_ENV['APP_RELEASE'] = $_SERVER['APP_RELEASE'] = '0.1.0+abc123';
        foreach ([
            $this->callApi('GET', '/healthz', credential: ''),
            $this->callApi('GET', '/readyz', credential: ''),
            $this->callApi('GET', '/api/drive/settings', null, static::systemClaims()),
            $this->callApi('GET', '/api/drive/settings', credential: ''),
            $this->callApi('GET', '/api/drive/nothing-here', null, static::systemClaims()),
            $this->callApi('DELETE', '/api/drive/settings', null, static::systemClaims()),
            $this->callBytes('GET', '/drive-content/deliveries?token=forged'),
        ] as $response) {
            $this->assertSame('0.1.0+abc123', $response->headers->get('X-App-Release'), (string)$response->getStatusCode());
        }
    }

    // D. /metrics

    public function testMetricsNeedTheCredentialOnly(): void
    {
        $this->assertSame(401, $this->callApi('GET', '/metrics', credential: '')->getStatusCode());
        $metrics = $this->callApi('GET', '/metrics', credential: ServerTestEnvironment::READ_ONLY_CREDENTIAL);
        $this->assertSame(200, $metrics->getStatusCode(), (string)$metrics->getContent());
        $this->assertStringStartsWith('text/plain; version=0.0.4', (string)$metrics->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string)$metrics->headers->get('Cache-Control'));
    }

    public function testMetricsCountQueuesScannerAndStaleTransfers(): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        foreach (['drive_ingest', 'drive_ingest', 'drive_failed'] as $queueName) {
            $connection->executeStatement(
                "INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('{}', '{}', ?, NOW(), NOW())",
                [$queueName]
            );
        }
        $text = (string)$this->callApi('GET', '/metrics')->getContent();
        $this->assertStringContainsString("# TYPE drive_messenger_messages gauge\n", $text);
        $this->assertStringContainsString('drive_messenger_messages{queue_name="drive_ingest"} 2', $text);
        $this->assertStringContainsString('drive_messenger_messages{queue_name="drive_failed"} 1', $text);
        $this->assertStringContainsString('drive_messenger_messages{queue_name="drive_render"} 0', $text, 'every queue of the service, also empty ones');
        $this->assertStringContainsString('drive_messenger_messages{queue_name="drive_transfer"} 0', $text);
        $this->assertMatchesRegularExpression('/^drive_scanner_up [01]$/m', $text);
        $this->assertMatchesRegularExpression('/^drive_transfers_stale \d+$/m', $text);
        $this->assertMatchesRegularExpression('/^drive_up 1$/m', $text);
        foreach (explode("\n", trim($text)) as $line) {
            $this->assertMatchesRegularExpression('/^(# (HELP|TYPE) [a-z_]+ .+|[a-z_]+(\{[a-z_]+="[^"]*"(,[a-z_]+="[^"]*")*\})? -?[0-9.e+]+)$/', $line);
        }
    }

    public function testOldestReadyMessageAgeCountsOnlyMessagesAConsumerCouldTakeNow(): void
    {
        $now = new DateTimeImmutable('2026-01-01 12:00:00', new DateTimeZone('UTC'));
        $this->assertSame(
            array_fill_keys(['drive_ingest', 'drive_ingest_bulk', 'drive_render', 'drive_transfer', 'drive_derive', 'drive_index', 'drive_failed'], 0),
            DriveMetricsController::findOldestReadyMessageAgeSecondsPerQueue($now),
            'every queue of the service, 0 while empty'
        );
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $insertMessage = static function (string $queueName, string $availableAt, ?string $deliveredAt = null) use ($connection): void {
            $connection->executeStatement(
                "INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at, delivered_at) VALUES ('{}', '{}', ?, ?, ?, ?)",
                [$queueName, '2026-01-01 11:00:00', $availableAt, $deliveredAt]
            );
        };
        $insertMessage('drive_ingest', '2026-01-01 11:55:00');                         // ready for 300 s: the oldest
        $insertMessage('drive_ingest', '2026-01-01 11:59:00');                         // ready for 60 s
        $insertMessage('drive_ingest', '2026-01-01 11:30:00', '2026-01-01 11:58:00');  // under a lease: not counted
        $insertMessage('drive_render', '2099-01-01 00:00:00');                         // delayed into the future: not counted
        $insertMessage('drive_transfer', '2026-01-01 12:00:00');                       // available just now
        $ages = DriveMetricsController::findOldestReadyMessageAgeSecondsPerQueue($now);
        $this->assertSame(300, $ages['drive_ingest']);
        $this->assertSame(0, $ages['drive_render'], 'a message delayed into the future is not waiting yet');
        $this->assertSame(0, $ages['drive_transfer']);
        $this->assertSame(0, $ages['drive_failed']);

        $text = (string)$this->callApi('GET', '/metrics')->getContent();
        $this->assertStringContainsString("# TYPE drive_queue_oldest_age_seconds gauge\n", $text);
        $this->assertMatchesRegularExpression('/^drive_queue_oldest_age_seconds\{queue_name="drive_ingest"\} [1-9][0-9]*$/m', $text);
        $this->assertStringContainsString('drive_queue_oldest_age_seconds{queue_name="drive_render"} 0', $text);
        $this->assertStringContainsString('drive_queue_oldest_age_seconds{queue_name="drive_failed"} 0', $text);
        $this->assertStringContainsString('drive_queue_oldest_age_seconds{queue_name="drive_ingest_bulk"} 0', $text);
    }

    // E. The epoch of the feed

    public function testFeedPagesCarryTheEpochAndRefuseAForeignOne(): void
    {
        $page = static::json($this->callApi('GET', '/api/drive/changes', null, static::systemClaims()));
        $epoch = (string)($page['epoch'] ?? '');
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $epoch, 'system identifier, timeline and restore generation');
        $connection = EntityManagerFactory::getInstance()->getConnection();
        [$systemIdentifier, $timelineId] = explode('.', $epoch);
        $this->assertSame((string)$connection->fetchOne('SELECT system_identifier::text FROM pg_control_system()'), $systemIdentifier);
        $this->assertSame((int)$connection->fetchOne('SELECT timeline_id FROM pg_control_checkpoint()'), (int)$timelineId, 'a cluster without promotion: the WAL timeline is the checkpoint\'s');
        $withoutTimeline = $systemIdentifier . '.' . substr($epoch, strrpos($epoch, '.') + 1);
        $this->assertSame(409, $this->callApi('GET', '/api/drive/changes?epoch=' . rawurlencode($withoutTimeline), null, static::systemClaims())->getStatusCode(), 'an epoch without the timeline is another epoch');
        $this->assertSame(200, $this->callApi('GET', '/api/drive/changes?epoch=' . rawurlencode($epoch), null, static::systemClaims())->getStatusCode());
        $foreign = $this->callApi('GET', '/api/drive/changes?after=1:1&epoch=1.0', null, static::systemClaims());
        $this->assertSame(409, $foreign->getStatusCode());
        $this->assertSame('CURSOR_FROM_OTHER_EPOCH', static::json($foreign)['reasonCode'] ?? null);
        $this->assertSame($epoch, static::json($foreign)['epoch'] ?? null, 'the refusal names the current epoch');
    }

    /**
     * A failover keeps the system identifier and hands lost xids out again: the timeline in the epoch makes the host
     * start over. Where a provider revoked the functions the epoch needs, the feed fails with the GRANT to give, it
     * never answers an epoch without the timeline.
     */
    public function testTheEpochNamesTheTimelineAndARevokedFunctionFailsLoudly(): void
    {
        $this->assertSame('7714774977187815453.2.5', DriveRestoreGenerationsService::buildEpoch('7714774977187815453', 2, 5));
        $this->assertSame(1, DriveRestoreGenerationsService::parseTimelineOfWalFileName('00000001000000000000000E'));
        $this->assertSame(2, DriveRestoreGenerationsService::parseTimelineOfWalFileName('000000020000000A000000FF'));
        $this->assertSame(16, DriveRestoreGenerationsService::parseTimelineOfWalFileName('000000100000000000000001'));
        try {
            DriveRestoreGenerationsService::parseTimelineOfWalFileName('');
            $this->fail('no WAL file name, no epoch');
        } catch (InternalErrorException $internalErrorException) {
            $this->assertStringContainsString('no WAL file name', $internalErrorException->getMessage());
        }

        // in one rolled-back transaction: a role without EXECUTE on pg_walfile_name
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $roleName = 'drive_epoch_probe_' . bin2hex(random_bytes(4));
        $connection->beginTransaction();
        try {
            $connection->executeStatement('CREATE ROLE ' . $roleName . ' NOLOGIN');
            $connection->executeStatement('REVOKE EXECUTE ON FUNCTION pg_walfile_name(pg_lsn) FROM PUBLIC');
            $connection->executeStatement('GRANT SELECT ON ALL TABLES IN SCHEMA public TO ' . $roleName);
            $connection->executeStatement('SET LOCAL ROLE ' . $roleName);
            try {
                $this->getDriveRestoreGenerationsService()->getCurrentEpoch();
                $this->fail('the epoch must not be built without the timeline');
            } catch (InternalErrorException $internalErrorException) {
                $this->assertStringContainsString('GRANT EXECUTE ON FUNCTION', $internalErrorException->getMessage());
            }
        } finally {
            $connection->rollBack();
        }
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $this->getDriveRestoreGenerationsService()->getCurrentEpoch(), 'the rollback restored the grant');
    }

    public function testACursorAboveTheCurrentTransactionIsRefused(): void
    {
        $nextTxid = (int)EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT pg_snapshot_xmax(pg_current_snapshot())::text');
        $future = $this->callApi('GET', '/api/drive/changes?after=' . ($nextTxid + 1000) . ':1', null, static::systemClaims());
        $this->assertSame(409, $future->getStatusCode(), (string)$future->getContent());
        $this->assertSame('CURSOR_FROM_OTHER_EPOCH', static::json($future)['reasonCode'] ?? null);
    }

    public function testANewRestoreGenerationChangesTheEpoch(): void
    {
        $before = (string)static::json($this->callApi('GET', '/api/drive/changes', null, static::systemClaims()))['epoch'];
        /** @var DriveRestoreGenerationsService $driveRestoreGenerationsService */
        $driveRestoreGenerationsService = DDDService::instance()->getService(DriveRestoreGenerationsService::class);
        $driveRestoreGenerationsService->startNewRestoreGeneration('restored from a backup');
        $after = (string)static::json($this->callApi('GET', '/api/drive/changes', null, static::systemClaims()))['epoch'];
        $this->assertNotSame($before, $after);
        $this->assertSame(409, $this->callApi('GET', '/api/drive/changes?epoch=' . rawurlencode($before), null, static::systemClaims())->getStatusCode());
    }

    protected function getDriveRestoreGenerationsService(): DriveRestoreGenerationsService
    {
        /** @var DriveRestoreGenerationsService $driveRestoreGenerationsService */
        $driveRestoreGenerationsService = DDDService::instance()->getService(DriveRestoreGenerationsService::class);
        return $driveRestoreGenerationsService;
    }
}
