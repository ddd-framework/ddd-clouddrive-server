<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveRestoreGenerationsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;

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

    // E. The epoch of the feed

    public function testFeedPagesCarryTheEpochAndRefuseAForeignOne(): void
    {
        $page = static::json($this->callApi('GET', '/api/drive/changes', null, static::systemClaims()));
        $epoch = (string)($page['epoch'] ?? '');
        $this->assertMatchesRegularExpression('/^\d+\.\d+$/', $epoch, 'system identifier and restore generation');
        $this->assertSame(200, $this->callApi('GET', '/api/drive/changes?epoch=' . rawurlencode($epoch), null, static::systemClaims())->getStatusCode());
        $foreign = $this->callApi('GET', '/api/drive/changes?after=1:1&epoch=1.0', null, static::systemClaims());
        $this->assertSame(409, $foreign->getStatusCode());
        $this->assertSame('CURSOR_FROM_OTHER_EPOCH', static::json($foreign)['reasonCode'] ?? null);
        $this->assertSame($epoch, static::json($foreign)['epoch'] ?? null, 'the refusal names the current epoch');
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
}
