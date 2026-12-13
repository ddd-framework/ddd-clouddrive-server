<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantFingerprints;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;

/**
 * The commands that work on a tenant's job table run on that tenant's database (review finding): `schema:apply`
 * creates the table there, `discard-failed` reads and deletes the tenant's failed rows, never the other tenant's.
 */
class TenantCommandsTest extends MultiTenantApiTestCase
{
    public function testSchemaApplyCreatesTheJobTableInTheTenantsDatabase(): void
    {
        $this->runInTenant('tenant-a', static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->executeStatement('DROP TABLE ' . DriveDoctrineTransportFactory::TABLE_NAME));
        $process = $this->runConsole(['app:drive:schema:apply', '--tenant=tenant-a', '--no-ansi']);
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame(0, $this->countRows('tenant-a', 'drive_failed'), 'the job table exists again');
    }

    /**
     * Onboarding: an entry with `enabled: false` gets its schema with `--tenant` before anything can call it; every
     * other command (and every request or job) still treats it as not served.
     */
    public function testSchemaApplyRunsForADisabledEntryAndNothingElseDoes(): void
    {
        $this->runInTenant('tenant-a', static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->executeStatement('DROP TABLE ' . DriveDoctrineTransportFactory::TABLE_NAME));
        $this->tenantFileFixture->entriesById['tenant-a']['enabled'] = false;
        $this->tenantFileFixture->install();
        try {
            $dryRun = $this->runConsole(['app:drive:schema:apply', '--tenant=tenant-a', '--dryRun', '--no-ansi']);
            $this->assertSame(0, $dryRun->getExitCode(), $dryRun->getOutput() . $dryRun->getErrorOutput());
            $this->assertMatchesRegularExpression('/^-- target database: \S+ on \S+ \(tenant tenant-a\)$/m', $dryRun->getOutput(), 'the dry run names the tenant database');
            $this->assertMatchesRegularExpression('/^-- target database: \S+ on \S+ \(the control store, schema \S+\)$/m', $dryRun->getOutput(), 'and the control store');
            $apply = $this->runConsole(['app:drive:schema:apply', '--tenant=tenant-a', '--no-ansi']);
            $this->assertSame(0, $apply->getExitCode(), $apply->getOutput() . $apply->getErrorOutput());
            $refused = $this->runConsole(['app:drive:queue:discard-failed', '--tenant=tenant-a', '--all', '--no-ansi']);
            $this->assertNotSame(0, $refused->getExitCode());
            $this->assertStringContainsString('is not served', $refused->getOutput() . $refused->getErrorOutput());
        } finally {
            $this->tenantFileFixture->entriesById['tenant-a']['enabled'] = true;
            $this->tenantFileFixture->install();
        }
        $this->assertSame(0, $this->countRows('tenant-a', 'drive_failed'), 'the job table exists again');
    }

    public function testDiscardFailedWorksOnTheTenantsOwnRows(): void
    {
        foreach (['tenant-a', 'tenant-b'] as $tenantId) {
            $this->runInTenant($tenantId, static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->executeStatement(
                'INSERT INTO ' . DriveDoctrineTransportFactory::TABLE_NAME . ' (body, headers, queue_name, created_at, available_at) VALUES (?, ?, ?, pg_catalog.now(), pg_catalog.now())',
                ['{}', '{}', 'drive_failed']
            ));
        }
        $process = $this->runConsole(['app:drive:queue:discard-failed', '--tenant=tenant-a', '--all', '--deleteUnverified', '--no-ansi']);
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame(0, $this->countRows('tenant-a', 'drive_failed'), 'tenant-a\'s failed row is gone');
        $this->assertSame(1, $this->countRows('tenant-b', 'drive_failed'), 'tenant-b\'s is untouched');
    }

    protected function countRows(string $tenantId, string $queueName): int
    {
        return (int)$this->runInTenant($tenantId, static fn (): mixed => EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ' . DriveDoctrineTransportFactory::TABLE_NAME . ' WHERE queue_name = ?',
            [$queueName]
        ));
    }

    public function testTheCheckCommandRunsAsAPlatformCommandAndNamesASkippedEntry(): void
    {
        [$tenantId] = $this->getTenantIds();
        $candidateEntriesById = $this->tenantFileFixture->entriesById;
        $this->tenantFileFixture->entriesById[$tenantId]['shares']['drive_index'] = ['reserved' => 1, 'burst' => 1];
        $candidateFilePath = sys_get_temp_dir() . '/drive-tenants-candidate-' . bin2hex(random_bytes(6)) . '.json';
        file_put_contents($candidateFilePath, $this->tenantFileFixture->buildFileContent());
        $this->tenantFileFixture->entriesById = $candidateEntriesById;
        try {
            $check = $this->runConsole(['app:drive:tenants:check', $candidateFilePath, '--no-ansi']);
        } finally {
            unlink($candidateFilePath);
        }
        $this->assertSame(1, $check->getExitCode(), $check->getOutput() . $check->getErrorOutput());
        $this->assertStringContainsString('tenant entry ' . $tenantId . ' skipped: RESERVED_EXCEEDS_CONSUMERS, queue drive_index', $check->getOutput());
    }

    public function testTheFingerprintCommandPrintsTheEntrysFingerprintsWithoutASecret(): void
    {
        [$tenantId] = $this->getTenantIds();
        $fingerprint = $this->runConsole(['app:drive:tenants:fingerprint', $tenantId]);
        $this->assertSame(0, $fingerprint->getExitCode(), $fingerprint->getOutput() . $fingerprint->getErrorOutput());
        $printed = json_decode($fingerprint->getOutput(), true);
        $this->assertSame($this->tenantFileFixture->entriesById[$tenantId]['resourceFingerprints'], $printed['resourceFingerprints'] ?? null, 'the fingerprints the entry needs');
        $secretDirectory = $this->tenantFileFixture->secretsRoot . '/' . $tenantId;
        foreach (['db/password', 'storage/secretAccessKey', 'queue/signingKey'] as $secretFileName) {
            $this->assertStringNotContainsString((string)file_get_contents($secretDirectory . '/' . $secretFileName), $fingerprint->getOutput());
        }

        $credentialFile = $this->tenantFileFixture->rootDirectory . '/retired-credential';
        file_put_contents($credentialFile, $this->tenantFileFixture->credentialsById[$tenantId] . "\n");
        $retired = $this->runConsole(['app:drive:tenants:fingerprint', $tenantId, '--credentialFile=' . $credentialFile]);
        $this->assertSame(0, $retired->getExitCode(), $retired->getErrorOutput());
        $this->assertSame(
            DriveTenantFingerprints::buildCredentialFingerprint($this->tenantFileFixture->fingerprintKey, $this->tenantFileFixture->credentialsById[$tenantId]),
            trim($retired->getOutput())
        );
        $this->assertSame(1, $this->runConsole(['app:drive:tenants:fingerprint', '../' . $tenantId])->getExitCode(), 'no path outside secretsRoot');
    }

    public function testTheBreakerResetClosesAnOpenBreaker(): void
    {
        [$tenantId] = $this->getTenantIds();
        $controlConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        $controlConnection->executeStatement(
            'INSERT INTO ' . static::$controlSchemaName . '.tenant_breakers (tenant_id, failure_count, window_started_at, is_open, probe_due_at, open_count, changed_at)
             VALUES (?, 3, pg_catalog.now(), true, pg_catalog.now() + interval \'30 minutes\', 5, pg_catalog.now())
             ON CONFLICT (tenant_id) DO UPDATE SET failure_count = 3, is_open = true, probe_due_at = EXCLUDED.probe_due_at, open_count = 5',
            [$tenantId]
        );
        $reset = $this->runConsole(['app:drive:tenants:breaker-reset', $tenantId]);
        $this->assertSame(0, $reset->getExitCode(), $reset->getOutput() . $reset->getErrorOutput());
        $breakerRow = $controlConnection->fetchAssociative('SELECT is_open, failure_count, probe_due_at, open_count FROM ' . static::$controlSchemaName . '.tenant_breakers WHERE tenant_id = ?', [$tenantId]);
        $controlConnection->close();
        $this->assertSame([false, 0, null, 0], [(bool)$breakerRow['is_open'], (int)$breakerRow['failure_count'], $breakerRow['probe_due_at'], (int)$breakerRow['open_count']]);
        $this->assertSame(1, $this->runConsole(['app:drive:tenants:breaker-reset', '../x'])->getExitCode());
    }

    public function testTheQueueUnpauseLiftsAQuarantine(): void
    {
        [$tenantId] = $this->getTenantIds();
        $controlConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        $controlConnection->executeStatement(
            'INSERT INTO ' . static::$controlSchemaName . '.tenant_queue_pauses (queue, tenant_id, paused_at, paused_until) VALUES (?, ?, pg_catalog.now(), pg_catalog.now() + interval \'30 minutes\')
             ON CONFLICT (queue, tenant_id) DO UPDATE SET paused_at = EXCLUDED.paused_at, paused_until = EXCLUDED.paused_until',
            ['drive_ingest', $tenantId]
        );
        $unpause = $this->runConsole(['app:drive:tenants:queue-unpause', $tenantId, 'drive_ingest']);
        $this->assertSame(0, $unpause->getExitCode(), $unpause->getOutput() . $unpause->getErrorOutput());
        $this->assertStringContainsString('is lifted', $unpause->getOutput());
        $this->assertSame(0, (int)$controlConnection->fetchOne('SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.tenant_queue_pauses WHERE tenant_id = ? AND paused_until > pg_catalog.now()', [$tenantId]), 'no running pause');
        $this->assertSame(1, (int)$controlConnection->fetchOne('SELECT pg_catalog.count(*) FROM ' . static::$controlSchemaName . '.tenant_queue_pauses WHERE tenant_id = ?', [$tenantId]), 'its row stays (the deaths before its end never count again)');
        $controlConnection->close();
        $this->assertSame(1, $this->runConsole(['app:drive:tenants:queue-unpause', $tenantId, 'no_such_queue'])->getExitCode());
    }
}
