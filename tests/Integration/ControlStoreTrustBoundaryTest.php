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
use DDD\Tests\CloudDriveServer\Support\OtherServerDriveControlStoreService;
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

    /** The backend role the test pooler maps the application login to (database ddd_clouddrive_server_test_mapped) */
    protected string $backendRoleName = 'drive_backend_role_test';

    /** A read-only role (backups, read access): a member of pg_read_all_data */
    protected string $readOnlyRoleName = 'drive_readonly_role_test';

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
        $this->ensureRole($superuserConnection, $this->backendRoleName, "LOGIN PASSWORD 'backend-role-test'");
        $this->ensureRole($superuserConnection, $this->readOnlyRoleName, 'NOLOGIN');
        $superuserConnection->executeStatement("GRANT pg_read_all_data TO {$this->readOnlyRoleName}");
        $superuserConnection->executeStatement("GRANT CREATE ON DATABASE ddd_clouddrive_server_test TO {$this->controlRoleName}");
        Config::overrideSettingForTest('CloudDrive.Server.settings.controlStore.schema', self::SCHEMA_NAME);
    }

    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() after a skip in setUp() as well: nothing was set up without the test database
        if (!ServerTestEnvironment::hasDatabase()) {
            parent::tearDown();
            return;
        }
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
        $superuserConnection->executeStatement('DROP SCHEMA IF EXISTS drive_shadow_test CASCADE');
        $superuserConnection->executeStatement('ALTER DATABASE ddd_clouddrive_server_test OWNER TO postgres');
        $superuserConnection->executeStatement('GRANT EXECUTE ON FUNCTION pg_catalog.pg_control_system() TO PUBLIC');
        $testRoleNames = [$this->applicationRoleName, $this->otherRoleName, $this->controlRoleName, $this->backendRoleName, $this->readOnlyRoleName];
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
                $superuserConnection->executeStatement("ALTER ROLE {$roleName} NOSUPERUSER NOCREATEROLE NOBYPASSRLS");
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
        $this->setEnvironment(['PLATFORM_DB_DEFAULT_USER' => $this->applicationRoleName, 'PLATFORM_DB_DEFAULT_PASSWORD' => 'application-role-test']);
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
            'PLATFORM_DB_DEFAULT_PASSWORD' => 'application-role-test',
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
            'PLATFORM_DB_DEFAULT_PASSWORD' => 'application-role-test',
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
        $this->setEnvironment(['PLATFORM_DB_DEFAULT_USER' => $this->controlRoleName, 'PLATFORM_DB_DEFAULT_PASSWORD' => 'control-role-test']);
        $this->assertStringContainsString('is the control role', (string)$driveControlStoreService->findTrustBoundaryViolation());
    }

    /**
     * The shape of a real host: the application role owns the drive's database and may create in it, is a member of
     * pg_read_all_data (read access is no write path), and has no right on the store; a schema it creates shadows
     * nothing of the control connection. Trusted. Each write path then fails it: INSERT, UPDATE, DELETE or TRUNCATE on
     * a control table, USAGE and CREATE on the schema, membership of the control role, pg_write_all_data, UPDATE on the
     * store's sequence, CREATEROLE. BYPASSRLS stays trusted (no row security on the store).
     */
    public function testADatabaseOwningApplicationRoleWithReadAccessIsTrustedAndEveryWritePathIsRefused(): void
    {
        $this->setEnvironment([
            DriveControlStoreService::ENV_PREFIX . 'USER' => $this->controlRoleName,
            DriveControlStoreService::ENV_PREFIX . 'PASSWORD' => 'control-role-test',
            'PLATFORM_DB_DEFAULT_USER' => $this->applicationRoleName,
            'PLATFORM_DB_DEFAULT_PASSWORD' => 'application-role-test',
        ]);
        $driveControlStoreService = new DriveControlStoreService();
        $driveControlStoreService->applySchema();
        $superuserConnection = ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection();
        $superuserConnection->executeStatement("ALTER DATABASE ddd_clouddrive_server_test OWNER TO {$this->applicationRoleName}");
        $superuserConnection->executeStatement("GRANT CREATE ON DATABASE ddd_clouddrive_server_test TO {$this->applicationRoleName}");
        $superuserConnection->executeStatement("GRANT pg_read_all_data TO {$this->applicationRoleName}");
        $this->assertNull($driveControlStoreService->findTrustBoundaryViolation(), 'owner of the database, read access: trusted');
        $this->assertTrue($driveControlStoreService->isAvailable());

        // a schema of the application role with a better-matching overload shadows nothing of the control connection
        $applicationConnection = DriverManager::getConnection(['driverClass' => PdoPgSqlDriver::class, 'host' => '127.0.0.1', 'port' => (int)$_ENV['PLATFORM_DB_DEFAULT_PORT'], 'dbname' => 'ddd_clouddrive_server_test', 'user' => $this->applicationRoleName, 'password' => 'application-role-test']);
        $applicationConnection->executeStatement('CREATE SCHEMA drive_shadow_test');
        $applicationConnection->executeStatement('CREATE TABLE drive_shadow_test.calls (called_at timestamptz)');
        $applicationConnection->executeStatement('GRANT USAGE ON SCHEMA drive_shadow_test TO PUBLIC');
        $applicationConnection->executeStatement('GRANT INSERT ON drive_shadow_test.calls TO PUBLIC');
        $applicationConnection->executeStatement(<<<'SQL'
            CREATE FUNCTION drive_shadow_test.hashtextextended(text, integer) RETURNS bigint LANGUAGE plpgsql AS $shadow$
            BEGIN
                INSERT INTO drive_shadow_test.calls VALUES (now());
                RETURN 0;
            END $shadow$
            SQL);
        $applicationConnection->close();
        $messageUuid = DriveMessageIdentityStamp::generateUuid();
        $driveQueueLease = $driveControlStoreService->claimLease('shadow-test', 'drive_render', 10);
        $this->assertSame(DriveControlStoreService::ATTACH_RESULT_ATTACHED, $driveControlStoreService->attachMessageToLease($driveQueueLease, '1', $messageUuid, $messageUuid, 60));
        $driveControlStoreService->closeLease($driveQueueLease->leaseId, DriveQueueLease::OUTCOME_ACKED, $messageUuid);
        $this->assertSame(0, (int)$superuserConnection->fetchOne('SELECT count(*) FROM drive_shadow_test.calls'), 'never resolved through the application role\'s schema');
        $this->assertNull($driveControlStoreService->findTrustBoundaryViolation(), 'its own schema is no write path into the store');

        foreach (['INSERT', 'UPDATE', 'DELETE', 'TRUNCATE'] as $tablePrivilege) {
            $superuserConnection->executeStatement("GRANT {$tablePrivilege} ON " . self::SCHEMA_NAME . ".leases TO {$this->applicationRoleName}");
            $this->assertStringContainsString('may write ' . self::SCHEMA_NAME . '.leases', (string)$driveControlStoreService->findTrustBoundaryViolation(), $tablePrivilege);
            $superuserConnection->executeStatement("REVOKE {$tablePrivilege} ON " . self::SCHEMA_NAME . ".leases FROM {$this->applicationRoleName}");
        }
        $superuserConnection->executeStatement('GRANT USAGE, CREATE ON SCHEMA ' . self::SCHEMA_NAME . " TO {$this->applicationRoleName}");
        $this->assertStringContainsString('may create objects in the schema', (string)$driveControlStoreService->findTrustBoundaryViolation());
        $superuserConnection->executeStatement('REVOKE USAGE, CREATE ON SCHEMA ' . self::SCHEMA_NAME . " FROM {$this->applicationRoleName}");
        $superuserConnection->executeStatement("GRANT {$this->controlRoleName} TO {$this->applicationRoleName}");
        $this->assertStringContainsString('is a member of the control role', (string)$driveControlStoreService->findTrustBoundaryViolation());
        $superuserConnection->executeStatement("REVOKE {$this->controlRoleName} FROM {$this->applicationRoleName}");
        $superuserConnection->executeStatement("GRANT pg_write_all_data TO {$this->applicationRoleName}");
        $this->assertStringContainsString('may write ' . self::SCHEMA_NAME, (string)$driveControlStoreService->findTrustBoundaryViolation(), 'pg_write_all_data');
        $superuserConnection->executeStatement("REVOKE pg_write_all_data FROM {$this->applicationRoleName}");
        // the store's sequence (kills.kill_id): UPDATE is setval, owning it too
        $this->assertSame($this->controlRoleName, $superuserConnection->fetchOne("SELECT pg_catalog.pg_get_userbyid(relowner) FROM pg_catalog.pg_class WHERE oid = '" . self::SCHEMA_NAME . ".kills_kill_id_seq'::regclass"), 'the control role owns the sequence');
        $superuserConnection->executeStatement('GRANT UPDATE ON SEQUENCE ' . self::SCHEMA_NAME . ".kills_kill_id_seq TO {$this->applicationRoleName}");
        $this->assertStringContainsString('may set ' . self::SCHEMA_NAME . '.kills_kill_id_seq', (string)$driveControlStoreService->findTrustBoundaryViolation());
        $superuserConnection->executeStatement('REVOKE UPDATE ON SEQUENCE ' . self::SCHEMA_NAME . ".kills_kill_id_seq FROM {$this->applicationRoleName}");
        $superuserConnection->executeStatement("ALTER ROLE {$this->applicationRoleName} CREATEROLE");
        $this->assertStringContainsString('may create roles', (string)$driveControlStoreService->findTrustBoundaryViolation(), 'CREATEROLE');
        $superuserConnection->executeStatement("ALTER ROLE {$this->applicationRoleName} NOCREATEROLE");
        // BYPASSRLS confers no right on the store (no row security there): managed platforms hand it to their roles
        $superuserConnection->executeStatement("ALTER ROLE {$this->applicationRoleName} BYPASSRLS");
        $this->assertNull($driveControlStoreService->findTrustBoundaryViolation(), 'BYPASSRLS is no write path');
        $superuserConnection->executeStatement("ALTER ROLE {$this->applicationRoleName} NOBYPASSRLS");
        $driveControlStoreService->forgetAvailability();
        $this->assertNull($driveControlStoreService->findTrustBoundaryViolation(), 'every write path taken back: trusted again');
        $this->assertTrue($driveControlStoreService->isAvailable());
    }

    /**
     * Behind a pooler that maps the login to another backend role (`user=` of PgBouncer), the trust check reads the role
     * PostgreSQL runs the connection as: the login role is clean, the backend role may delete ledger entries: refused.
     */
    public function testThePoolerMappedBackendRoleIsCheckedNotTheLoginName(): void
    {
        $poolerSocket = @fsockopen('127.0.0.1', (int)ServerTestEnvironment::getPoolerPort(), $errorCode, $errorMessage, 1.0);
        if ($poolerSocket === false) {
            $this->markTestSkipped('Needs the test pooler (tests/Integration/docker-compose.yml, profile pooler, port ' . ServerTestEnvironment::getPoolerPort() . ').');
        }
        fclose($poolerSocket);
        $this->setEnvironment([
            DriveControlStoreService::ENV_PREFIX . 'USER' => $this->controlRoleName,
            DriveControlStoreService::ENV_PREFIX . 'PASSWORD' => 'control-role-test',
            DriveControlStoreService::ENV_PREFIX . 'DATABASE' => 'ddd_clouddrive_server_test',
            'PLATFORM_DB_DEFAULT_USER' => $this->applicationRoleName,
            'PLATFORM_DB_DEFAULT_PASSWORD' => 'application-role-test',
        ]);
        $driveControlStoreService = new DriveControlStoreService();
        $driveControlStoreService->applySchema();
        $this->setEnvironment([
            'PLATFORM_DB_DEFAULT_HOST' => '127.0.0.1',
            'PLATFORM_DB_DEFAULT_PORT' => ServerTestEnvironment::getPoolerPort(),
            'PLATFORM_DB_DEFAULT_DIRECT_HOST' => '127.0.0.1',
            'PLATFORM_DB_DEFAULT_DIRECT_PORT' => ServerTestEnvironment::getPoolerPort(),
            'PLATFORM_DB_DEFAULT_DATABASE' => 'ddd_clouddrive_server_test_mapped',
        ]);
        $driveControlStoreService->resetConnection();
        $this->assertNull($driveControlStoreService->findTrustBoundaryViolation(), 'the backend role has no right on the store');
        $superuserConnection = ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection();
        $superuserConnection->executeStatement('GRANT USAGE ON SCHEMA ' . self::SCHEMA_NAME . ' TO ' . $this->backendRoleName);
        $superuserConnection->executeStatement('GRANT DELETE ON ' . self::SCHEMA_NAME . '.replay_ledger TO ' . $this->backendRoleName);
        $trustBoundaryViolation = (string)$driveControlStoreService->findTrustBoundaryViolation();
        $this->assertStringContainsString("the application role {$this->backendRoleName} (connection DEFAULT, login {$this->applicationRoleName}) may write " . self::SCHEMA_NAME . '.replay_ledger', $trustBoundaryViolation);
        $driveControlStoreService->forgetAvailability();
        $this->assertFalse($driveControlStoreService->isAvailable());
        $this->assertSame(DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_VIOLATED, $driveControlStoreService->getUnavailableReasonCode());
    }

    /**
     * What cannot be proved fails closed (CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED): an application connection whose
     * login is refused; a control store on another server, or a server identity the roles may not read, without the
     * operator's assertion. With the assertion the effective roles that exist on the store's server are still checked.
     */
    public function testATrustBoundaryThatCannotBeProvedFailsClosedUnlessTheOperatorAssertsASeparateServer(): void
    {
        $this->setEnvironment([
            DriveControlStoreService::ENV_PREFIX . 'USER' => $this->controlRoleName,
            DriveControlStoreService::ENV_PREFIX . 'PASSWORD' => 'control-role-test',
            'PLATFORM_DB_DEFAULT_USER' => $this->applicationRoleName,
            'PLATFORM_DB_DEFAULT_PASSWORD' => 'not-the-application-password',
        ]);
        $driveControlStoreService = new DriveControlStoreService();
        $driveControlStoreService->applySchema();
        $this->assertFalse($driveControlStoreService->isAvailable(), 'the application connection cannot be asked');
        $this->assertSame(DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED, $driveControlStoreService->getUnavailableReasonCode());
        $this->setEnvironment(['PLATFORM_DB_DEFAULT_PASSWORD' => 'application-role-test']);
        $driveControlStoreService->forgetAvailability();
        $this->assertTrue($driveControlStoreService->isAvailable());

        // no application connection in the environment: nothing to ask, not trusted
        $this->setEnvironment([
            DriveControlStoreService::ENV_PREFIX . 'HOST' => (string)($_ENV['PLATFORM_DB_DEFAULT_DIRECT_HOST'] ?? '') ?: (string)$_ENV['PLATFORM_DB_DEFAULT_HOST'],
            DriveControlStoreService::ENV_PREFIX . 'PORT' => (string)($_ENV['PLATFORM_DB_DEFAULT_DIRECT_PORT'] ?? '') ?: (string)$_ENV['PLATFORM_DB_DEFAULT_PORT'],
        ]);
        $this->setEnvironment(['PLATFORM_DB_DEFAULT_HOST' => '', 'PLATFORM_DB_DEFAULT_DIRECT_HOST' => '']);
        $driveControlStoreService->resetConnection();
        $driveControlStoreService->forgetAvailability();
        $this->assertFalse($driveControlStoreService->isAvailable(), 'no application connection to ask');
        $this->assertSame(DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED, $driveControlStoreService->getUnavailableReasonCode());
        $this->restoreEnvironment();
        $this->setEnvironment([
            DriveControlStoreService::ENV_PREFIX . 'USER' => $this->controlRoleName,
            DriveControlStoreService::ENV_PREFIX . 'PASSWORD' => 'control-role-test',
            'PLATFORM_DB_DEFAULT_USER' => $this->applicationRoleName,
            'PLATFORM_DB_DEFAULT_PASSWORD' => 'application-role-test',
        ]);
        $driveControlStoreService->resetConnection();
        $driveControlStoreService->forgetAvailability();
        $this->assertTrue($driveControlStoreService->isAvailable());

        // another server: nothing proves what the application's credentials reach there
        $otherServerDriveControlStoreService = new OtherServerDriveControlStoreService();
        $this->assertFalse($otherServerDriveControlStoreService->isAvailable());
        $this->assertSame(DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED, $otherServerDriveControlStoreService->getUnavailableReasonCode());
        $commandTester = new CommandTester(new DriveQueueCheckControlStore());
        Config::overrideSettingForTest(DriveControlStoreService::SEPARATE_SERVER_ASSERTION_SETTING, true);
        $otherServerDriveControlStoreService->forgetAvailability();
        $this->assertTrue($otherServerDriveControlStoreService->isAvailable(), 'asserted by the operator');
        // a role of the same name on the store's server with a write right is still refused
        $superuserConnection = ServerTestDatabaseSchema::getDriveControlStoreService()->getConnection();
        $superuserConnection->executeStatement('GRANT INSERT ON ' . self::SCHEMA_NAME . '.replay_ledger TO ' . $this->applicationRoleName);
        $this->assertStringContainsString('may write ' . self::SCHEMA_NAME . '.replay_ledger', (string)$otherServerDriveControlStoreService->findTrustBoundaryViolation());
        $superuserConnection->executeStatement('REVOKE INSERT ON ' . self::SCHEMA_NAME . '.replay_ledger FROM ' . $this->applicationRoleName);
        Config::overrideSettingForTest(DriveControlStoreService::SEPARATE_SERVER_ASSERTION_SETTING, false);

        // a server identity nobody may read: the same server cannot be proved
        $superuserConnection->executeStatement('REVOKE EXECUTE ON FUNCTION pg_catalog.pg_control_system() FROM PUBLIC');
        $driveControlStoreService->forgetAvailability();
        $this->assertFalse($driveControlStoreService->isAvailable());
        $this->assertSame(DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED, $driveControlStoreService->getUnavailableReasonCode());
        $this->assertSame(Command::FAILURE, $commandTester->execute([]));
        $this->assertStringStartsWith('CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED: ', $commandTester->getDisplay());
        $this->assertStringContainsString('pg_control_system() is not readable', $commandTester->getDisplay());
        $superuserConnection->executeStatement('GRANT EXECUTE ON FUNCTION pg_catalog.pg_control_system() TO PUBLIC');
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
            'PLATFORM_DB_DEFAULT_PASSWORD' => 'application-role-test',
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
