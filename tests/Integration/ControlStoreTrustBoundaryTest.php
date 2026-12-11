<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Infrastructure\Libs\Config;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestDatabaseSchema;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;

/**
 * The control store's trust boundary (docs/operations.md › Job queue › Control store role) on the test PostgreSQL: the
 * store created by a role of its own is consumed only while the application role cannot write it (not a superuser,
 * not a member of the control role, no write right on a table); shared credentials only in a non-production stage.
 * Roles are created in the suite's own PostgreSQL and dropped again.
 */
class ControlStoreTrustBoundaryTest extends ServerApiTestCase
{
    protected const string SCHEMA_NAME = 'drive_control_trust_test';

    protected string $controlRoleName = '';

    protected string $applicationRoleName = '';

    /** @var array<string, string|null> */
    protected array $previousEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();
        $suffix = (string)getmypid();
        $this->controlRoleName = 'drive_control_role_' . $suffix;
        $this->applicationRoleName = 'drive_application_role_' . $suffix;
        $superuserConnection = ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection();
        $superuserConnection->executeStatement("CREATE ROLE {$this->controlRoleName} LOGIN PASSWORD 'control-role-test'");
        $superuserConnection->executeStatement("CREATE ROLE {$this->applicationRoleName} LOGIN PASSWORD 'application-role-test'");
        $superuserConnection->executeStatement("GRANT CREATE ON DATABASE ddd_clouddrive_server_test TO {$this->controlRoleName}");
        Config::overrideSettingForTest('CloudDrive.Server.settings.controlStore.schema', self::SCHEMA_NAME);
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironment();
        Config::resetSettingOverridesForTest();
        ServerTestEnvironment::overrideSettings();
        Config::setStage(ServerTestEnvironment::STAGE);
        $superuserConnection = ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection();
        $superuserConnection->executeStatement('DROP SCHEMA IF EXISTS ' . self::SCHEMA_NAME . ' CASCADE');
        foreach ([$this->applicationRoleName, $this->controlRoleName] as $roleName) {
            $superuserConnection->executeStatement("DROP OWNED BY {$roleName}");
            $superuserConnection->executeStatement("DROP ROLE IF EXISTS {$roleName}");
        }
        parent::tearDown();
    }

    public function testTheStoreOfItsOwnRoleIsConsumedOnlyWhileTheApplicationRoleCannotWriteIt(): void
    {
        $this->setEnvironment([
            DriveControlStoreService::ENV_PREFIX . 'USER' => $this->controlRoleName,
            DriveControlStoreService::ENV_PREFIX . 'PASSWORD' => 'control-role-test',
        ]);
        $driveControlStoreService = new DriveControlStoreService();
        $driveControlStoreService->applySchema();
        $superuserConnection = ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection();
        $this->assertSame($this->controlRoleName, $superuserConnection->fetchOne("SELECT tableowner FROM pg_tables WHERE schemaname = ? AND tablename = 'replay_ledger'", [self::SCHEMA_NAME]), 'the store is its own role\'s');

        // the suite's application role is the superuser postgres: it could rewrite the ledger
        $this->assertStringContainsString('is a superuser', (string)$driveControlStoreService->findTrustBoundaryViolation());
        $this->assertFalse($driveControlStoreService->isAvailable(), 'refused before anything is consumed');
        $this->assertNull($driveControlStoreService->claimLease('trust-test', 'drive_render', 10), 'no lease, no fetch');

        // an application role of its own, without rights on the store: consumed
        $this->setEnvironment([
            'PLATFORM_DB_DEFAULT_USER' => $this->applicationRoleName,
            'PLATFORM_DB_DEFAULT_DIRECT_USER' => $this->applicationRoleName,
        ]);
        $driveControlStoreService->forgetAvailability();
        $this->assertNull($driveControlStoreService->findTrustBoundaryViolation());
        $this->assertTrue($driveControlStoreService->isAvailable());

        // a right to change the ledger, granted by mistake: refused
        $superuserConnection->executeStatement('GRANT USAGE ON SCHEMA ' . self::SCHEMA_NAME . ' TO ' . $this->applicationRoleName);
        $superuserConnection->executeStatement('GRANT DELETE ON ' . self::SCHEMA_NAME . '.replay_ledger TO ' . $this->applicationRoleName);
        $driveControlStoreService->forgetAvailability();
        $this->assertStringContainsString('may write ' . self::SCHEMA_NAME . '.replay_ledger', (string)$driveControlStoreService->findTrustBoundaryViolation());
        $this->assertFalse($driveControlStoreService->isAvailable());
        $superuserConnection->executeStatement('REVOKE DELETE ON ' . self::SCHEMA_NAME . '.replay_ledger FROM ' . $this->applicationRoleName);

        // a right through PUBLIC counts too
        $superuserConnection->executeStatement('GRANT UPDATE ON ' . self::SCHEMA_NAME . '.leases TO PUBLIC');
        $this->assertStringContainsString('may write ' . self::SCHEMA_NAME . '.leases', (string)$driveControlStoreService->findTrustBoundaryViolation());
        $superuserConnection->executeStatement('REVOKE UPDATE ON ' . self::SCHEMA_NAME . '.leases FROM PUBLIC');

        // membership in the control role (SET ROLE) is the control role's rights
        $superuserConnection->executeStatement("GRANT {$this->controlRoleName} TO {$this->applicationRoleName}");
        $this->assertStringContainsString('is a member of the control role', (string)$driveControlStoreService->findTrustBoundaryViolation());
        $superuserConnection->executeStatement("REVOKE {$this->controlRoleName} FROM {$this->applicationRoleName}");

        // the application role as the control role
        $this->setEnvironment(['PLATFORM_DB_DEFAULT_USER' => $this->controlRoleName]);
        $this->assertStringContainsString('is the control role', (string)$driveControlStoreService->findTrustBoundaryViolation());
    }

    public function testSharedCredentialsOnlyInANonProductionStage(): void
    {
        $driveControlStoreService = new DriveControlStoreService();
        $this->assertFalse($driveControlStoreService->hasOwnCredentials());
        $this->assertTrue($driveControlStoreService->isSharedCredentialsStage(), 'the suite\'s stage test');
        $this->assertNull($driveControlStoreService->findTrustBoundaryViolation(), 'allowed in test, with a warning');
        foreach (['prod', 'production', 'prod-eu', 'staging'] as $stage) {
            Config::setStage($stage);
            Config::overrideSettingForTest('CloudDrive.Server.settings.controlStore.schema', self::SCHEMA_NAME);
            $this->assertFalse($driveControlStoreService->isSharedCredentialsStage(), $stage);
            $this->assertStringContainsString('no role of its own', (string)$driveControlStoreService->findTrustBoundaryViolation(), $stage);
        }
        Config::setStage(null);
        $this->assertFalse($driveControlStoreService->isSharedCredentialsStage(), 'no stage: production rules');
        Config::setStage('test-async-ingest');
        $this->assertTrue($driveControlStoreService->isSharedCredentialsStage(), 'a variant of a listed stage');
    }

    /**
     * @param array<string, string> $values
     */
    protected function setEnvironment(array $values): void
    {
        foreach ($values as $variableName => $value) {
            if (!array_key_exists($variableName, $this->previousEnvironment)) {
                $this->previousEnvironment[$variableName] = $_ENV[$variableName] ?? null;
            }
            $_ENV[$variableName] = $_SERVER[$variableName] = $value;
        }
    }

    protected function restoreEnvironment(): void
    {
        foreach ($this->previousEnvironment as $variableName => $value) {
            if ($value === null) {
                unset($_ENV[$variableName], $_SERVER[$variableName]);
            } else {
                $_ENV[$variableName] = $_SERVER[$variableName] = $value;
            }
        }
        $this->previousEnvironment = [];
    }
}
