<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Integration\Tenants;

use Throwable;
use Doctrine\DBAL\Connection;
use DDD\Modules\CloudDriveServer\Exceptions\DriveControlStoreUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantFingerprints;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use DDD\Tests\CloudDriveServer\Support\MultiTenantApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantBreakerService;
use DDD\Infrastructure\Cache\Cache;
use DDD\Tests\CloudDriveServer\Support\PoolMemoDriveTenantContextService;
use DDD\Tests\CloudDriveServer\Support\UnreadableDriveControlStoreService;

/**
 * The control store's trust boundary in multi-tenant mode (§3.3.16, review finding): there is no platform application
 * connection; each tenant's own roles are checked when a process first enters it, and a tenant whose role can write
 * the store is not served while the others are and jobs keep being admitted.
 */
class TenantControlStoreBoundaryTest extends MultiTenantApiTestCase
{
    public function testTheStoreIsAvailableWithoutAPlatformDatabase(): void
    {
        $driveControlStoreService = $this->getTenantControlStoreService();
        $driveControlStoreService->forgetAvailability();
        $this->assertTrue($driveControlStoreService->isAvailable(), 'no DEFAULT database is configured in multi-tenant mode');
    }

    public function testAStoreWithoutTheTenantTablesIsNotAvailableInMultiTenantMode(): void
    {
        $superuserConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        $superuserConnection->executeStatement('ALTER TABLE ' . static::$controlSchemaName . '.tenant_breakers RENAME TO tenant_breakers_away');
        try {
            $driveControlStoreService = $this->getTenantControlStoreService();
            $driveControlStoreService->forgetAvailability();
            $this->assertFalse($driveControlStoreService->isAvailable(), 'the breakers are part of the store in multi-tenant mode');
        } finally {
            $superuserConnection->executeStatement('ALTER TABLE ' . static::$controlSchemaName . '.tenant_breakers_away RENAME TO tenant_breakers');
            $superuserConnection->close();
            $this->getTenantControlStoreService()->forgetAvailability();
        }
    }

    /** @return array<string, string[]> */
    public static function provideControlStoreTableNames(): array
    {
        return ['leases' => ['leases'], 'tenant_breakers' => ['tenant_breakers'], 'tenant_queues' => ['tenant_queues'], 'tenant_databases' => ['tenant_databases']];
    }

    #[DataProvider('provideControlStoreTableNames')]
    public function testATenantWhoseRoleCanWriteTheControlStoreIsNotServed(string $tableName): void
    {
        $roleName = static::getTenantRoleName('tenant-b');
        $superuserConnection = static::openSuperuserConnection('ddd_clouddrive_server_test');
        $superuserConnection->executeStatement('GRANT USAGE ON SCHEMA ' . static::$controlSchemaName . ' TO ' . $roleName);
        $superuserConnection->executeStatement('GRANT INSERT ON ' . static::$controlSchemaName . '.' . $tableName . ' TO ' . $roleName);
        try {
            $driveTenantContextService = DriveTenantContextService::instance();
            try {
                $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-b'));
                $this->fail('a tenant whose role can write the control store was served');
            } catch (DriveTenantUnavailableException) {
                $this->assertNull($driveTenantContextService->getActiveTenant());
            }
            $this->assertSame(503, $this->callAs('tenant-b', 'GET', '/api/drive/spaces', null, static::systemClaims())->getStatusCode());
            $this->createSpaceAs('tenant-a', 'still-served');
        } finally {
            $superuserConnection->executeStatement('REVOKE ALL ON ' . static::$controlSchemaName . '.' . $tableName . ' FROM ' . $roleName);
            $superuserConnection->executeStatement('REVOKE USAGE ON SCHEMA ' . static::$controlSchemaName . ' FROM ' . $roleName);
            $superuserConnection->close();
        }
    }

    public function testATenantWhoseDirectHostReachesAnotherDatabaseIsNotServed(): void
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-a'));
        $pooledIdentity = EntityManagerFactory::getInstance()->getConnection()->fetchAssociative(
            'SELECT (SELECT system_identifier::text FROM pg_catalog.pg_control_system()) AS system_identifier,
                    (SELECT oid::bigint FROM pg_catalog.pg_database WHERE datname = pg_catalog.current_database()) AS database_oid'
        );
        $directHostCheck = new \ReflectionMethod(DriveTenantContextService::class, 'assertDirectHostReachesTheSameDatabase');
        // the direct host answers the pooled connection's database: served
        $directHostCheck->invoke($driveTenantContextService, (string)$pooledIdentity['system_identifier'], (int)$pooledIdentity['database_oid']);
        try {
            // as if the pooled connection had reached another database than the direct host
            $directHostCheck->invoke($driveTenantContextService, (string)$pooledIdentity['system_identifier'], (int)$pooledIdentity['database_oid'] + 1);
            $this->fail('a direct host that reaches another database was accepted');
        } catch (DriveTenantUnavailableException $driveTenantUnavailableException) {
            $this->assertInstanceOf(DriveTenantUnavailableException::class, $driveTenantUnavailableException);
        } finally {
            $driveTenantContextService->leaveTenant();
        }
    }

    public function testATenantWhoseDirectHostCannotBeAskedIsNotServed(): void
    {
        $this->tenantFileFixture->writeSecretFile($this->tenantFileFixture->secretsRoot . '/tenant-b', 'db/directPort', '1');
        $this->tenantFileFixture->entriesById['tenant-b']['resourceFingerprints']['directDatabase'] = DriveTenantFingerprints::buildDirectDatabaseFingerprint(
            $this->tenantFileFixture->fingerprintKey,
            '127.0.0.1',
            '1',
            static::getTenantDatabaseName('tenant-b')
        );
        $this->tenantFileFixture->install();
        $this->assertNotNull(DriveTenantContextService::instance()->getRegistry()->findServedTenant('tenant-b'), 'the entry names its direct host: served by the registry');
        $this->assertSame(503, $this->callAs('tenant-b', 'GET', '/api/drive/spaces', null, static::systemClaims())->getStatusCode(), 'its direct host does not answer: fail closed');
        $this->createSpaceAs('tenant-a', 'still-served-direct');
    }

    public function testATrustCheckFailureIsTheTenantsCauseOnlyWhenItsOwnConnectionFailed(): void
    {
        // review finding: every failure of the trust check was the platform's cause, the tenant's own connection too
        $driveTenant = DriveTenantContextService::instance()->getRegistry()->findServedTenant('tenant-a');
        $memoKey = DriveTenantContextService::buildDatabaseIdentityMemoKey($driveTenant->id . '@' . $driveTenant->generation);
        $enterWithTrustCheckFailure = function (Throwable $trustCheckFailure) use ($driveTenant, $memoKey): ?DriveTenantUnavailableException {
            Cache::instance()->delete($memoKey);
            $poolMemoDriveTenantContextService = new PoolMemoDriveTenantContextService();
            $poolMemoDriveTenantContextService->driveControlStoreServiceOverride = new class ($trustCheckFailure) extends DriveControlStoreService {
                public function __construct(protected Throwable $trustCheckFailure)
                {
                }

                public function findTenantTrustBoundaryViolation(string $tenantId, Connection $tenantConnection, string $loginRoleName, ?\Closure $controlStoreTimeReporter = null): ?string
                {
                    throw $this->trustCheckFailure;
                }

                public function rememberReadFailure(): void
                {
                }
            };
            try {
                $poolMemoDriveTenantContextService->enterTenant($driveTenant);
                $poolMemoDriveTenantContextService->leaveTenant();
                return null;
            } catch (DriveTenantUnavailableException $driveTenantUnavailableException) {
                return $driveTenantUnavailableException;
            }
        };
        try {
            $tenantConnectionFailure = DriveControlStoreUnavailableException::withReason(DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED, 'the tenant connection cannot be asked');
            $tenantConnectionFailure->isApplicationConnectionFailure = true;
            $this->assertFalse($enterWithTrustCheckFailure($tenantConnectionFailure)?->isPlatformCause, 'its own connection: the tenant\'s cause, counted');
            $this->assertTrue($enterWithTrustCheckFailure(new \RuntimeException('the control store cannot be reached'))?->isPlatformCause, 'the store: the platform\'s');
        } finally {
            Cache::instance()->delete($memoKey);
        }
    }

    public function testATenantConnectionFailingAtTheTrustChecksBeginIsTheTenantsCause(): void
    {
        // review finding: the tenant's connection failing at BEGIN / SET LOCAL of the bounded trust check was classed
        // as a store failure (the platform's cause) and armed the store's failure memo
        $driveTenant = DriveTenantContextService::instance()->getRegistry()->findServedTenant('tenant-a');
        $memoKey = DriveTenantContextService::buildDatabaseIdentityMemoKey($driveTenant->id . '@' . $driveTenant->generation);
        Cache::instance()->delete($memoKey);
        $recordingDriveControlStoreService = new class () extends DriveControlStoreService {
            public bool $isReadFailureRememberedByCheck = false;

            public function __construct()
            {
            }

            public function rememberReadFailure(): void
            {
                $this->isReadFailureRememberedByCheck = true;
            }
        };
        $connectionFailingDriveTenantContextService = new class () extends PoolMemoDriveTenantContextService {
            public ?Connection $failedTenantConnection = null;

            protected function findDirectHostDatabaseIdentity(\DDD\Modules\CloudDriveServer\Tenants\DriveTenantSecretFiles $driveTenantSecretFiles): ?array
            {
                $directIdentity = parent::findDirectHostDatabaseIdentity($driveTenantSecretFiles);
                // the tenant's connection is left unusable right before the trust check (an aborted transaction: its
                // BEGIN fails)
                $tenantConnection = EntityManagerFactory::getInstance()->getConnection();
                $this->failedTenantConnection = $tenantConnection;
                $tenantConnection->beginTransaction();
                try {
                    $tenantConnection->executeQuery('SELECT 1 / 0');
                } catch (Throwable) {
                }
                return $directIdentity;
            }
        };
        $connectionFailingDriveTenantContextService->driveControlStoreServiceOverride = $recordingDriveControlStoreService;
        try {
            $connectionFailingDriveTenantContextService->enterTenant($driveTenant);
            $connectionFailingDriveTenantContextService->leaveTenant();
            $this->fail('the trust check could not run: not served');
        } catch (DriveTenantUnavailableException $driveTenantUnavailableException) {
            $this->assertFalse($driveTenantUnavailableException->isPlatformCause, 'its own connection: the tenant\'s cause, counted');
        } finally {
            Cache::instance()->delete($memoKey);
            $failedTenantConnection = $connectionFailingDriveTenantContextService->failedTenantConnection;
            while ($failedTenantConnection?->isTransactionActive()) {
                $failedTenantConnection->rollBack();
            }
            $connectionFailingDriveTenantContextService->abandonTenant();
        }
        $this->assertFalse($recordingDriveControlStoreService->isReadFailureRememberedByCheck, 'the store\'s failure memo stays unarmed');
    }

    public function testAVerifiedIdentityIsServedStaleWhileTheStoreCannotConfirmIt(): void
    {
        // review finding: the identity memo expired into a 503 during a store outage, although the breaker served stale
        $driveTenant = DriveTenantContextService::instance()->getRegistry()->findServedTenant('tenant-a');
        $memoKey = DriveTenantContextService::buildDatabaseIdentityMemoKey($driveTenant->id . '@' . $driveTenant->generation);
        $enterWithUnreadableStore = function (?int $verifiedSecondsAgo) use ($driveTenant, $memoKey): ?DriveTenantUnavailableException {
            $verifiedSecondsAgo === null ? Cache::instance()->delete($memoKey) : Cache::instance()->set($memoKey, time() - $verifiedSecondsAgo, 3600);
            $poolMemoDriveTenantContextService = new PoolMemoDriveTenantContextService();
            $poolMemoDriveTenantContextService->driveControlStoreServiceOverride = new UnreadableDriveControlStoreService();
            try {
                $poolMemoDriveTenantContextService->enterTenant($driveTenant);
                $poolMemoDriveTenantContextService->leaveTenant();
                return null;
            } catch (DriveTenantUnavailableException $driveTenantUnavailableException) {
                return $driveTenantUnavailableException;
            }
        };
        try {
            // the web path writes the memo it reads (a key the cache refused was never stored)
            $writingDriveTenantContextService = new PoolMemoDriveTenantContextService();
            Cache::instance()->delete($memoKey);
            $writingDriveTenantContextService->enterTenant($driveTenant);
            $writingDriveTenantContextService->leaveTenant();
            $this->assertIsInt(Cache::instance()->get($memoKey), 'the verification is remembered for the pool');
            $this->assertNull($enterWithUnreadableStore(DriveTenantContextService::DATABASE_IDENTITY_MEMO_SECONDS + 60), 'verified 6 minutes ago, the store down: served on within the stale-serving bound');
            $pastTheBound = $enterWithUnreadableStore(DriveTenantContextService::DATABASE_IDENTITY_MEMO_SECONDS + DriveTenantBreakerService::DEFAULT_STALE_SERVING_SECONDS + 10);
            $this->assertNotNull($pastTheBound, 'past the bound: fail closed');
            $this->assertTrue($pastTheBound->isPlatformCause, 'the store\'s outage, never counted for the tenant\'s breaker');
            $this->assertTrue($enterWithUnreadableStore(null)?->isPlatformCause, 'never verified: 503, the platform\'s cause');
        } finally {
            Cache::instance()->delete($memoKey);
        }
    }
}
