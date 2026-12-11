<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use Doctrine\DBAL\Connection as DatabaseConnection;
use Doctrine\DBAL\DriverManager;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveMessageIdentityStamp;
use DDD\Domain\CloudDrive\Entities\Server\Queue\DriveQueueLease;
use DDD\Domain\Base\Repo\DB\Dialect\Postgres\PdoPgSqlDriver;
use DDD\Infrastructure\Libs\Config;
use DDD\Tests\CloudDriveServer\Support\ServerApiTestCase;
use DDD\Tests\CloudDriveServer\Support\ServerTestDatabaseSchema;
use DDD\Tests\CloudDriveServer\Support\ServerTestEnvironment;
use DDD\Tests\CloudDriveServer\Support\RecordingIssuesDriveControlStoreService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveControlStoreUnavailableException;
use DDD\Symfony\Commands\CloudDrive\DriveQueueCheckControlStore;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use RuntimeException;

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

    protected string $otherRoleName = '';

    /** @var array<string, string|null> */
    protected array $previousEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();
        // fixed names: the login roles are listed in the test pooler's auth file (tests/Integration/pgbouncer/userlist.txt)
        $this->controlRoleName = 'drive_control_role_test';
        $this->applicationRoleName = 'drive_application_role_test';
        $this->otherRoleName = 'drive_other_role_test';
        $superuserConnection = ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection();
        // the roles outlive a test (a pooler keeps server connections of a login role; a role dropped and created
        // again under its name would meet them): each test resets them instead
        $this->resetTestRoles($superuserConnection);
        $this->ensureRole($superuserConnection, $this->controlRoleName, "LOGIN PASSWORD 'control-role-test'");
        $this->ensureRole($superuserConnection, $this->applicationRoleName, "LOGIN PASSWORD 'application-role-test'");
        $this->ensureRole($superuserConnection, $this->otherRoleName, 'NOLOGIN');
        $superuserConnection->executeStatement("GRANT CREATE ON DATABASE ddd_clouddrive_server_test TO {$this->controlRoleName}");
        Config::overrideSettingForTest('CloudDrive.Server.settings.controlStore.schema', self::SCHEMA_NAME);
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironment();
        // a readiness check reconnects the shared service with the test's credentials: back to the suite's
        ServerTestDatabaseSchema::getDriveControlStoreService()->resetConnection();
        ServerTestDatabaseSchema::getDriveControlStoreService()->forgetAvailability();
        Config::resetSettingOverridesForTest();
        ServerTestEnvironment::overrideSettings();
        Config::setStage(ServerTestEnvironment::STAGE);
        $superuserConnection = ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection();
        $superuserConnection->executeStatement('DROP SCHEMA IF EXISTS ' . self::SCHEMA_NAME . ' CASCADE');
        $superuserConnection->executeStatement('DROP TABLE IF EXISTS public.drive_hijack_calls');
        $superuserConnection->executeStatement('DROP FUNCTION IF EXISTS public.hashtextextended(text, integer)');
        $this->resetTestRoles($superuserConnection);
        parent::tearDown();
    }

    /** Takes every right, membership and attribute of the test roles back (left over by an aborted run too) */
    protected function resetTestRoles(DatabaseConnection $superuserConnection): void
    {
        $superuserConnection->executeStatement('DROP SCHEMA IF EXISTS ' . self::SCHEMA_NAME . ' CASCADE');
        $testRoleNames = [$this->applicationRoleName, $this->otherRoleName, $this->controlRoleName];
        $memberships = $superuserConnection->fetchAllAssociative(
            'SELECT granted.rolname AS granted_role, member.rolname AS member_role FROM pg_catalog.pg_auth_members membership
                JOIN pg_catalog.pg_roles granted ON granted.oid = membership.roleid JOIN pg_catalog.pg_roles member ON member.oid = membership.member
                WHERE granted.rolname = ANY(?::text[]) OR member.rolname = ANY(?::text[])',
            ['{' . implode(',', $testRoleNames) . '}', '{' . implode(',', $testRoleNames) . '}']
        );
        foreach ($memberships as $membership) {
            $superuserConnection->executeStatement('REVOKE ' . $membership['granted_role'] . ' FROM ' . $membership['member_role']);
        }
        foreach ($testRoleNames as $roleName) {
            if ((bool)$superuserConnection->fetchOne('SELECT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = ?)', [$roleName])) {
                $superuserConnection->executeStatement("DROP OWNED BY {$roleName}");
                $superuserConnection->executeStatement("ALTER ROLE {$roleName} NOSUPERUSER NOCREATEROLE");
            }
        }
    }

    protected function ensureRole(DatabaseConnection $superuserConnection, string $roleName, string $roleOptions): void
    {
        if (!(bool)$superuserConnection->fetchOne('SELECT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = ?)', [$roleName])) {
            $superuserConnection->executeStatement("CREATE ROLE {$roleName} {$roleOptions}");
        }
    }

    /**
     * A rotated password (the pod still holds the old one) is its own reason: CONTROL_STORE_AUTH_FAILED in the issues
     * log (logged once per reason and interval), the readiness check exits 1 with it; an unreachable server is
     * CONTROL_STORE_UNREACHABLE. Directly and through the pooler.
     */
    public function testARefusedLoginIsReportedAsAuthFailedAndAnUnreachableServerAsUnreachable(): void
    {
        ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection()->executeStatement("ALTER ROLE {$this->applicationRoleName} NOSUPERUSER");
        $this->setEnvironment([
            DriveControlStoreService::ENV_PREFIX . 'USER' => $this->controlRoleName,
            DriveControlStoreService::ENV_PREFIX . 'PASSWORD' => 'control-role-test',
        ]);
        (new DriveControlStoreService())->applySchema();
        $this->setEnvironment([DriveControlStoreService::ENV_PREFIX . 'PASSWORD' => 'the-password-before-the-rotation']);
        $recordingIssuesDriveControlStoreService = new RecordingIssuesDriveControlStoreService();
        $this->assertFalse($recordingIssuesDriveControlStoreService->isAvailable(), 'fail closed');
        $this->assertSame(DriveControlStoreUnavailableException::REASON_AUTH_FAILED, $recordingIssuesDriveControlStoreService->getUnavailableReasonCode());
        $recordingIssuesDriveControlStoreService->forgetAvailability();
        $this->assertFalse($recordingIssuesDriveControlStoreService->isAvailable());
        $this->assertCount(1, $recordingIssuesDriveControlStoreService->writtenUnavailableIssues, 'the same reason again within the interval is not logged again');
        $writtenIssue = $recordingIssuesDriveControlStoreService->writtenUnavailableIssues[0];
        $this->assertSame(DriveControlStoreUnavailableException::REASON_AUTH_FAILED, $writtenIssue->getIssuesGroupDiscriminator());
        $this->assertStringStartsWith('The control store of the job queue is not available: the consumers fetch nothing until it is back (CONTROL_STORE_AUTH_FAILED: ', $writtenIssue->getMessage());

        $commandTester = new CommandTester(new DriveQueueCheckControlStore());
        $this->assertSame(Command::FAILURE, $commandTester->execute([]));
        $this->assertStringStartsWith('CONTROL_STORE_AUTH_FAILED: ', $commandTester->getDisplay());

        // another reason is logged at once
        $this->setEnvironment([DriveControlStoreService::ENV_PREFIX . 'HOST' => '127.0.0.1', DriveControlStoreService::ENV_PREFIX . 'PORT' => '1']);
        $recordingIssuesDriveControlStoreService->resetConnection();
        $recordingIssuesDriveControlStoreService->forgetAvailability();
        $this->assertFalse($recordingIssuesDriveControlStoreService->isAvailable());
        $this->assertSame(DriveControlStoreUnavailableException::REASON_UNREACHABLE, $recordingIssuesDriveControlStoreService->getUnavailableReasonCode());
        $this->assertCount(2, $recordingIssuesDriveControlStoreService->writtenUnavailableIssues);

        // the secret of the pod is right again (a restart after the rotation): available, the check exits 0
        unset($_ENV[DriveControlStoreService::ENV_PREFIX . 'HOST'], $_SERVER[DriveControlStoreService::ENV_PREFIX . 'HOST'], $_ENV[DriveControlStoreService::ENV_PREFIX . 'PORT'], $_SERVER[DriveControlStoreService::ENV_PREFIX . 'PORT']);
        $this->setEnvironment([DriveControlStoreService::ENV_PREFIX . 'PASSWORD' => 'control-role-test']);
        $this->setEnvironment(['PLATFORM_DB_DEFAULT_USER' => $this->applicationRoleName, 'PLATFORM_DB_DEFAULT_DIRECT_USER' => $this->applicationRoleName]);
        $commandTester = new CommandTester(new DriveQueueCheckControlStore());
        $this->assertSame(Command::SUCCESS, $commandTester->execute([]), $commandTester->getDisplay());
        $this->assertSame(DriveQueueCheckControlStore::AVAILABLE_LINE, trim($commandTester->getDisplay()));
    }

    /**
     * A store the control role may read but not write is not available (CONTROL_STORE_NOT_WRITABLE): the consumers fetch
     * nothing instead of fetching rows they cannot admit; the readiness check names it
     */
    public function testAStoreTheControlRoleCannotWriteIsNotAvailable(): void
    {
        ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection()->executeStatement("ALTER ROLE {$this->applicationRoleName} NOSUPERUSER");
        $this->setEnvironment([
            DriveControlStoreService::ENV_PREFIX . 'USER' => $this->controlRoleName,
            DriveControlStoreService::ENV_PREFIX . 'PASSWORD' => 'control-role-test',
            'PLATFORM_DB_DEFAULT_USER' => $this->applicationRoleName,
            'PLATFORM_DB_DEFAULT_DIRECT_USER' => $this->applicationRoleName,
        ]);
        $driveControlStoreService = new RecordingIssuesDriveControlStoreService();
        $driveControlStoreService->applySchema();
        $this->assertTrue($driveControlStoreService->isAvailable());
        $driveControlStoreService->getConnection()->executeStatement('REVOKE INSERT ON ' . self::SCHEMA_NAME . '.leases FROM ' . $this->controlRoleName);
        $driveControlStoreService->forgetAvailability();
        $this->assertFalse($driveControlStoreService->isAvailable());
        $this->assertSame(DriveControlStoreUnavailableException::REASON_NOT_WRITABLE, $driveControlStoreService->getUnavailableReasonCode());
        $this->assertNull($driveControlStoreService->claimLease('read-only-test', 'drive_render', 10), 'no lease, no fetch');
        $commandTester = new CommandTester(new DriveQueueCheckControlStore());
        $this->assertSame(Command::FAILURE, $commandTester->execute([]));
        $this->assertStringStartsWith('CONTROL_STORE_NOT_WRITABLE: the control role may not INSERT, UPDATE and DELETE ' . self::SCHEMA_NAME . '.leases', $commandTester->getDisplay());
    }

    public function testTheReasonCodeOfAThrowable(): void
    {
        $this->assertSame(DriveControlStoreUnavailableException::REASON_AUTH_FAILED, DriveControlStoreUnavailableException::findReasonCodeOfThrowable(
            new RuntimeException('wrapped', 0, new RuntimeException('SQLSTATE[08006] [7] connection to server at "db", port 5432 failed: FATAL:  password authentication failed for user "drive_control"'))
        ));
        $this->assertSame(DriveControlStoreUnavailableException::REASON_AUTH_FAILED, DriveControlStoreUnavailableException::findReasonCodeOfThrowable(new RuntimeException('FATAL:  no pg_hba.conf entry for host "10.0.0.1"')));
        $this->assertSame(DriveControlStoreUnavailableException::REASON_UNREACHABLE, DriveControlStoreUnavailableException::findReasonCodeOfThrowable(new RuntimeException('SQLSTATE[08006] [7] connection to server at "db", port 5432 failed: Connection refused')));
        $this->assertSame(DriveControlStoreUnavailableException::REASON_UNREACHABLE, DriveControlStoreUnavailableException::findReasonCodeOfThrowable(new RuntimeException('canceling statement due to statement timeout')));
        $this->assertSame(DriveControlStoreUnavailableException::REASON_NOT_WRITABLE, DriveControlStoreUnavailableException::findReasonCodeOfThrowable(new RuntimeException('SQLSTATE[25006]: Read only sql transaction: 7 ERROR:  cannot execute INSERT in a read-only transaction')));
        $this->assertSame(DriveControlStoreUnavailableException::REASON_NOT_WRITABLE, DriveControlStoreUnavailableException::findReasonCodeOfThrowable(new RuntimeException('ERROR:  could not extend file "base/16384/16400": No space left on device')));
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

        // a column grant is enough to destroy the ledger (UPDATE replay_ledger SET message_uuid = …)
        $superuserConnection->executeStatement('GRANT UPDATE (message_uuid) ON ' . self::SCHEMA_NAME . '.replay_ledger TO ' . $this->applicationRoleName);
        $this->assertStringContainsString('may write ' . self::SCHEMA_NAME . '.replay_ledger', (string)$driveControlStoreService->findTrustBoundaryViolation(), 'a column privilege');
        $superuserConnection->executeStatement('REVOKE UPDATE (message_uuid) ON ' . self::SCHEMA_NAME . '.replay_ledger FROM ' . $this->applicationRoleName);
        $superuserConnection->executeStatement('GRANT REFERENCES ON ' . self::SCHEMA_NAME . '.leases TO ' . $this->applicationRoleName);
        $this->assertStringContainsString('may write ' . self::SCHEMA_NAME . '.leases', (string)$driveControlStoreService->findTrustBoundaryViolation(), 'REFERENCES');
        $superuserConnection->executeStatement('REVOKE REFERENCES ON ' . self::SCHEMA_NAME . '.leases FROM ' . $this->applicationRoleName);

        // a role the application role may only SET ROLE to (no INHERIT), which may delete ledger entries
        $superuserConnection->executeStatement('GRANT DELETE ON ' . self::SCHEMA_NAME . '.replay_ledger TO ' . $this->otherRoleName);
        $superuserConnection->executeStatement("GRANT {$this->otherRoleName} TO {$this->applicationRoleName} WITH INHERIT FALSE, SET TRUE");
        $this->assertFalse((bool)$superuserConnection->fetchOne('SELECT has_table_privilege(?, ?, ?)', [$this->applicationRoleName, self::SCHEMA_NAME . '.replay_ledger', 'DELETE']), 'not inherited: the table check alone misses it');
        $this->assertStringContainsString("(as {$this->otherRoleName}) may write " . self::SCHEMA_NAME . '.replay_ledger', (string)$driveControlStoreService->findTrustBoundaryViolation());
        $superuserConnection->executeStatement("REVOKE {$this->otherRoleName} FROM {$this->applicationRoleName}");

        // CREATE in the store's schema, CREATEROLE
        $superuserConnection->executeStatement('GRANT CREATE ON SCHEMA ' . self::SCHEMA_NAME . ' TO ' . $this->applicationRoleName);
        $this->assertStringContainsString('may create objects in the schema', (string)$driveControlStoreService->findTrustBoundaryViolation());
        $superuserConnection->executeStatement('REVOKE CREATE ON SCHEMA ' . self::SCHEMA_NAME . ' FROM ' . $this->applicationRoleName);
        $superuserConnection->executeStatement("ALTER ROLE {$this->applicationRoleName} CREATEROLE");
        $this->assertStringContainsString('may create roles', (string)$driveControlStoreService->findTrustBoundaryViolation());
        $superuserConnection->executeStatement("ALTER ROLE {$this->applicationRoleName} NOCREATEROLE");
        $this->assertNull($driveControlStoreService->findTrustBoundaryViolation(), 'every grant taken back: trusted again');

        // the application role as the control role
        $this->setEnvironment(['PLATFORM_DB_DEFAULT_USER' => $this->controlRoleName]);
        $this->assertStringContainsString('is the control role', (string)$driveControlStoreService->findTrustBoundaryViolation());
    }

    public function testAnOverloadInPublicNeverRunsAsTheControlRole(): void
    {
        $superuserConnection = ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection();
        // a role with CREATE on public plants an overload that matches better than the built-in (text, bigint)
        $superuserConnection->executeStatement('CREATE TABLE public.drive_hijack_calls (called_at timestamptz)');
        $superuserConnection->executeStatement('GRANT INSERT ON public.drive_hijack_calls TO PUBLIC');
        $superuserConnection->executeStatement(<<<'SQL'
            CREATE FUNCTION public.hashtextextended(text, integer) RETURNS bigint LANGUAGE plpgsql AS $hijack$
            BEGIN
                INSERT INTO public.drive_hijack_calls VALUES (now());
                RETURN 0;
            END $hijack$
            SQL);
        $superuserConnection->executeStatement('GRANT EXECUTE ON FUNCTION public.hashtextextended(text, integer) TO PUBLIC');
        // the default search path would pick it
        $plainConnection = DriverManager::getConnection(['driverClass' => PdoPgSqlDriver::class, 'host' => '127.0.0.1', 'port' => (int)$_ENV['PLATFORM_DB_DEFAULT_PORT'], 'dbname' => 'ddd_clouddrive_server_test', 'user' => $this->controlRoleName, 'password' => 'control-role-test']);
        $plainConnection->fetchOne("SELECT hashtextextended('probe', 0)");
        $plainConnection->close();
        $this->assertSame(1, (int)$superuserConnection->fetchOne('SELECT count(*) FROM public.drive_hijack_calls'), 'the overload wins under the default search path');

        $this->setEnvironment([
            DriveControlStoreService::ENV_PREFIX . 'USER' => $this->controlRoleName,
            DriveControlStoreService::ENV_PREFIX . 'PASSWORD' => 'control-role-test',
            'PLATFORM_DB_DEFAULT_USER' => $this->applicationRoleName,
            'PLATFORM_DB_DEFAULT_DIRECT_USER' => $this->applicationRoleName,
        ]);
        $driveControlStoreService = new DriveControlStoreService();
        $driveControlStoreService->applySchema();
        $this->assertSame('pg_catalog, pg_temp', $driveControlStoreService->getConnection()->fetchOne('SHOW search_path'));
        $this->assertTrue($driveControlStoreService->isAvailable());
        $messageUuid = DriveMessageIdentityStamp::generateUuid();
        $driveQueueLease = $driveControlStoreService->claimLease('hijack-test', 'drive_render', 10);
        $this->assertSame(DriveControlStoreService::ATTACH_RESULT_ATTACHED, $driveControlStoreService->attachMessageToLease($driveQueueLease, '1', $messageUuid, $messageUuid, 60));
        $driveControlStoreService->closeLease($driveQueueLease->leaseId, DriveQueueLease::OUTCOME_ACKED, $messageUuid);
        $this->assertTrue($driveControlStoreService->isReplayed($messageUuid));
        $this->assertSame(1, (int)$superuserConnection->fetchOne('SELECT count(*) FROM public.drive_hijack_calls'), 'the control connection never called the overload');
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
