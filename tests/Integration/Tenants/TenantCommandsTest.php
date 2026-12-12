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
}
