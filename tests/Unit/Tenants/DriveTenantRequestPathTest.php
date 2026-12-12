<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Domain\CloudDrive\Services\Server\DriveMaintenanceService;
use DDD\Domain\CloudDrive\Entities\Server\Transactions\DriveAfterCommitWork;
use DDD\Domain\CloudDrive\Services\Server\DriveAfterCommitService;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallClaims;
use DDD\Domain\CloudDrive\Entities\Server\Tokens\DriveDeliveryToken;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\CloudDrive\Services\Server\DriveContentTokensService;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\IssuesLogService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveServiceUnauthorizedException;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantIsolationException;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantShare;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRequestSubscriber;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveServiceCredentials;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotRecord;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotRecords;
use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionTenantShares;
use DDD\Tests\CloudDriveServer\Support\TenantFileFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The request path in multi-tenant mode (plan §7.1: C-D1, C-D2, C-D3, T-D1, F-D1 web part): a credential resolves to
 * exactly one tenant, the active tenant is the credential's, tokens carry and check `tn`, TRANSFER reaches only the
 * working-copy byte routes, the web admission keeps reserved and burst shares.
 */
class DriveTenantRequestPathTest extends TestCase
{
    protected TenantFileFixture $tenantFileFixture;

    protected function setUp(): void
    {
        $this->tenantFileFixture = new TenantFileFixture();
    }

    protected function tearDown(): void
    {
        DriveCallContextService::instance()->restoreClaims(null);
        $this->tenantFileFixture->uninstall();
    }

    public function testCredentialResolvesToItsTenantAndPlatformCredentialIsNoDriveCredential(): void
    {
        $credentialA = $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->addTenant('tenant-b');
        $platformCredential = 'platform-monitoring-credential-' . bin2hex(random_bytes(8));
        $this->tenantFileFixture->platform['credentials'] = [['sha256' => hash('sha256', $platformCredential)]];
        $this->tenantFileFixture->installMultiTenantProcess();

        $this->assertSame('tenant-a', DriveServiceCredentials::verifyAuthorizationHeader('Bearer ' . $credentialA)->tenantId);
        $this->assertTrue(DriveServiceCredentials::resolveAuthorizationHeader('Bearer ' . $platformCredential)->isPlatform);
        $this->expectException(DriveServiceUnauthorizedException::class);
        DriveServiceCredentials::verifyAuthorizationHeader('Bearer ' . $platformCredential);
    }

    public function testSingleTenantCredentialsOfTheEnvironmentAreIgnoredInMultiTenantMode(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $environmentCredential = 'test-credential-normal';
        $this->tenantFileFixture->installMultiTenantProcess();
        putenv(DriveServiceCredentials::ENV_NAME . '=test-host:NORMAL:' . hash('sha256', $environmentCredential));

        try {
            $this->expectException(DriveServiceUnauthorizedException::class);
            DriveServiceCredentials::verifyAuthorizationHeader('Bearer ' . $environmentCredential);
        } finally {
            putenv(DriveServiceCredentials::ENV_NAME);
        }
    }

    public function testCredentialOfAnotherTenantThanTheActiveOneIsAnIsolationFailure(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $credentialB = $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->installMultiTenantProcess();
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-a'));

        $this->expectException(DriveTenantIsolationException::class);
        DriveRequestSubscriber::assertCredentialOfActiveTenant(DriveServiceCredentials::verifyAuthorizationHeader('Bearer ' . $credentialB));
    }

    public function testNoActiveTenantFailsClosed(): void
    {
        $credentialA = $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->installMultiTenantProcess();

        $this->expectException(DriveTenantIsolationException::class);
        DriveRequestSubscriber::assertCredentialOfActiveTenant(DriveServiceCredentials::verifyAuthorizationHeader('Bearer ' . $credentialA));
    }

    public function testWorkWaitingForACommitIsAnIsolationFailureWhenTheTenantChanges(): void
    {
        // review finding: pending after-commit work was dropped silently at the next tenant's reset
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->installMultiTenantProcess();
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-a'));
        /** @var DriveAfterCommitService $driveAfterCommitService */
        $driveAfterCommitService = DDDService::instance()->getService(DriveAfterCommitService::class);
        (new \ReflectionProperty(DriveAfterCommitService::class, 'pendingWork'))->setValue($driveAfterCommitService, [DriveAfterCommitWork::create(static fn () => null, [])]);
        try {
            $driveTenantContextService->leaveTenant();
            $this->fail('the tenant was left with work waiting for its commit');
        } catch (DriveTenantIsolationException) {
            $this->assertSame('tenant-a', $driveTenantContextService->getActiveTenant()?->id);
        }
        $driveTenantContextService->abandonTenant();
        $this->assertFalse($driveAfterCommitService->hasPending(), 'abandoning (a rollback) drops the work');
        $this->assertNull($driveTenantContextService->getActiveTenant());
    }

    public function testEnteringATenantSetsItsScopeAndRefusesNesting(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->installMultiTenantProcess();
        $driveTenantContextService = DriveTenantContextService::instance();
        $tenantA = $driveTenantContextService->getRegistry()->findServedTenant('tenant-a');
        $driveTenantContextService->enterTenant($tenantA);

        $this->assertSame('T_TENANT_A', EntityManagerFactory::getActiveScope());
        $this->assertSame($tenantA->generation, EntityManagerFactory::getActiveScopeGeneration());
        $this->assertStringStartsWith('clouddrive.t.tenant-a.' . $tenantA->getDatabaseIdentity() . '.', $driveTenantContextService->buildCacheKey('clouddrive.nodes.5'));
        $this->assertStringContainsString('/drive/tenant-a', $driveTenantContextService->getTemporaryDirectory());
        try {
            $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-b'));
            $this->fail('a second tenant is never entered while one is active');
        } catch (DriveTenantIsolationException) {
        }
        $driveTenantContextService->leaveTenant();
        $this->assertNull(EntityManagerFactory::getActiveScope());
        $this->expectException(DriveTenantIsolationException::class);
        $driveTenantContextService->buildCacheKey('clouddrive.nodes.5');
    }

    /** @return array<string, string[]> */
    public static function provideSingleTenantDatabaseVariables(): array
    {
        return ['host' => ['PLATFORM_DB_DEFAULT_HOST'], 'direct host' => ['PLATFORM_DB_DEFAULT_DIRECT_HOST']];
    }

    #[DataProvider('provideSingleTenantDatabaseVariables')]
    public function testMultiTenantModeRefusesSingleTenantEnvironmentValues(string $variableName): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->installMultiTenantProcess();
        putenv($variableName . '=127.0.0.1');
        try {
            $this->tenantFileFixture->entriesById['tenant-a']['limits'] = ['maxFileBytes' => 1000];
            $this->tenantFileFixture->install();
            $driveTenantContextService = DriveTenantContextService::instance();
            $this->assertStringContainsString($variableName, (string)$driveTenantContextService->findMultiTenantConfigurationError());
            $this->expectException(DriveTenantIsolationException::class);
            $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-a'));
        } finally {
            putenv($variableName);
        }
    }

    public function testTokensCarryTheirTenantAndAnotherTenantNeverReadsThem(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a', hostId: 'shared-host-a');
        $this->tenantFileFixture->addTenant('tenant-b', hostId: 'shared-host-b');
        $this->tenantFileFixture->installMultiTenantProcess();
        $driveTenantContextService = DriveTenantContextService::instance();
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);

        $this->enterTenantWithHost('tenant-a', 'shared-host-a');
        $token = $driveContentTokensService->createDeliveryToken(static::buildDeliveryToken());
        $payload = json_decode((string)base64_decode(strtr(explode('.', $token)[0], '-_', '+/')), true);
        $this->assertSame('tenant-a', $payload[DriveContentTokensService::TENANT_CLAIM]);
        $this->assertNotNull($driveContentTokensService->readDeliveryToken($token));
        $driveTenantContextService->leaveTenant();

        $this->enterTenantWithHost('tenant-b', 'shared-host-a');
        $this->assertNull($driveContentTokensService->readDeliveryToken($token), 'tenant b never reads a token of tenant a (I4), even with the same host id');
    }

    public function testCallerWithoutHostReadsNoToken(): void
    {
        // review finding: h = null matched a caller without a host
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->installMultiTenantProcess();
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        $this->enterTenantWithHost('tenant-a', 'host-tenant-a');
        DriveCallContextService::instance()->getClaims()->hostId = null;
        $token = $driveContentTokensService->createDeliveryToken(static::buildDeliveryToken());
        $this->assertNull($driveContentTokensService->readDeliveryToken($token));
    }

    public function testLockKeysOfATenantStayTheSameAcrossItsGenerations(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->installMultiTenantProcess();
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant('tenant-a'));
        $firstKeyPart = DriveMaintenanceService::buildScopeKeyPart();
        $driveTenantContextService->leaveTenant();
        $this->tenantFileFixture->entriesById['tenant-a']['settings'] = ['maxBytesRead' => 1000];
        $this->tenantFileFixture->install();
        $driveTenant = $driveTenantContextService->getRegistry()->findServedTenant('tenant-a');
        $driveTenantContextService->enterTenant($driveTenant);
        $this->assertSame($firstKeyPart, DriveMaintenanceService::buildScopeKeyPart(), 'a new generation keeps the locks of the tenant');
        $driveTenantContextService->leaveTenant();
    }

    public function testLegacyTokensAreReadOnlyUntilTheirDeadline(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->entriesById['tenant-a']['legacyTokenKeysUntil'] = time() + 3600;
        $legacySecret = base64_encode(random_bytes(32));
        $this->tenantFileFixture->installMultiTenantProcess();
        file_put_contents($this->tenantFileFixture->platformSecretsDirectory . '/' . DriveContentTokensService::PLATFORM_SECRET_FILE, $legacySecret);
        /** @var DriveContentTokensService $driveContentTokensService */
        $driveContentTokensService = DDDService::instance()->getService(DriveContentTokensService::class);
        // a token of the single-tenant derivation (no tn), as a host still holds it from before the move
        $encodedPayload = rtrim(strtr(base64_encode((string)json_encode(['n' => 5, 'v' => 6, 'p' => 'DOWNLOAD', 'k' => 'account:9', 'u' => 'INTERNAL', 'e' => time() + 60, 'h' => 'host-tenant-a'])), '+/', '-_'), '=');
        $legacyKey = hash_hmac('sha256', DriveContentTokensService::KEY_CONTEXT_PREFIX . ':' . DriveContentTokensService::KIND_DELIVERY, (string)base64_decode($legacySecret), true);
        $legacyToken = $encodedPayload . '.' . rtrim(strtr(base64_encode(hash_hmac('sha256', $encodedPayload, $legacyKey, true)), '+/', '-_'), '=');

        $this->enterTenantWithHost('tenant-a', 'host-tenant-a');
        $this->assertNotNull($driveContentTokensService->readDeliveryToken($legacyToken));
        DriveTenantContextService::instance()->leaveTenant();

        $this->tenantFileFixture->entriesById['tenant-a']['legacyTokenKeysUntil'] = time() - 1;
        $this->tenantFileFixture->install();
        $this->enterTenantWithHost('tenant-a', 'host-tenant-a');
        $this->assertNull($driveContentTokensService->readDeliveryToken($legacyToken), 'after the deadline the legacy key reads nothing');
    }

    public function testTransferCredentialIsAcceptedFromTheEnvironmentSingleTenant(): void
    {
        $transferCredential = 'test-credential-transfer-' . bin2hex(random_bytes(6));
        $previousEnvValue = $_ENV[DriveServiceCredentials::ENV_NAME] ?? null;
        $previousServerValue = $_SERVER[DriveServiceCredentials::ENV_NAME] ?? null;
        $_ENV[DriveServiceCredentials::ENV_NAME] = $_SERVER[DriveServiceCredentials::ENV_NAME]
            = $previousEnvValue . ',test-host:TRANSFER:' . hash('sha256', $transferCredential);
        try {
            $driveTenantCredentialMatch = DriveServiceCredentials::verifyAuthorizationHeader('Bearer ' . $transferCredential);
            $this->assertSame(DriveCallClaims::CREDENTIAL_TRANSFER, $driveTenantCredentialMatch->kind);
            $this->assertNull($driveTenantCredentialMatch->tenantId);
        } finally {
            $_ENV[DriveServiceCredentials::ENV_NAME] = $previousEnvValue;
            $_SERVER[DriveServiceCredentials::ENV_NAME] = $previousServerValue;
        }
    }

    public function testTheIssuesContextCarriesTheEnteredTenantAndNeverTheOneBefore(): void
    {
        $this->tenantFileFixture->addTenant('tenant-a');
        $this->tenantFileFixture->addTenant('tenant-b');
        $this->tenantFileFixture->installMultiTenantProcess();
        $driveTenantContextService = DriveTenantContextService::instance();
        /** @var IssuesLogService $issuesLogService */
        $issuesLogService = DDDService::instance()->getService(IssuesLogService::class);
        $registry = $driveTenantContextService->getRegistry();

        $driveTenantContextService->enterTenant($registry->findServedTenant('tenant-a'));
        $this->assertSame('tenant-a', $issuesLogService->getContextValues()[DriveTenantContextService::ISSUES_CONTEXT_TENANT] ?? null);
        // a value code of tenant a set during its call: the switch of the scope empties it with the tenant label
        $issuesLogService->setContextValue('driveProbe', 'set-under-tenant-a');
        $driveTenantContextService->leaveTenant();
        $this->assertSame([], $issuesLogService->getContextValues(), 'outside a tenant no tenant label is left');

        $driveTenantContextService->enterTenant($registry->findServedTenant('tenant-b'));
        $this->assertSame(
            [DriveTenantContextService::ISSUES_CONTEXT_TENANT => 'tenant-b'],
            $issuesLogService->getContextValues(),
            'the second tenant\'s events carry its own label, nothing of the tenant before'
        );
        $driveTenantContextService->abandonTenant();

        // a consumer that leaves a job half-way and serves the first tenant again: its label is set after the switch
        $issuesLogService->setContextValue('driveProbe', 'set-between-tenants');
        $driveTenantContextService->enterTenant($registry->findServedTenant('tenant-a'));
        $this->assertSame([DriveTenantContextService::ISSUES_CONTEXT_TENANT => 'tenant-a'], $issuesLogService->getContextValues());
    }

    public function testWebAdmissionKeepsReservedSharesOfOtherTenants(): void
    {
        // 6 slots; tenant a reserved 2 / burst 4, tenant b reserved 2 / burst 4, tenant c reserved 0 / burst 6
        $driveAdmissionTenantShares = new DriveAdmissionTenantShares();
        $driveAdmissionTenantShares->setShareOfTenant('tenant-a', new DriveTenantShare(DriveTenantShare::POOL_WEB, 2, 4));
        $driveAdmissionTenantShares->setShareOfTenant('tenant-b', new DriveTenantShare(DriveTenantShare::POOL_WEB, 2, 4));
        $driveAdmissionTenantShares->setShareOfTenant('tenant-c', new DriveTenantShare(DriveTenantShare::POOL_WEB, 0, 6));
        $records = static::buildRecords(6);

        // tenant c floods: it gets the 2 slots nobody reserved, never the 4 reserved ones
        $this->assertSame(2, static::admitUntilRefused($records, 'tenant-c', $driveAdmissionTenantShares));
        // a and b still get their reserved slots at once
        $this->assertSame(2, static::admitUntilRefused($records, 'tenant-a', $driveAdmissionTenantShares));
        $this->assertSame(2, static::admitUntilRefused($records, 'tenant-b', $driveAdmissionTenantShares));
        // a tenant never holds more than its burst, even on an empty pod
        $this->assertSame(4, static::admitUntilRefused(static::buildRecords(14), 'tenant-a', $driveAdmissionTenantShares));
        // single-tenant: no shares
        $this->assertTrue(DriveAdmissionSlotFile::isWithinTenantShare($records, DriveAdmissionSlotFile::DEFAULT_TENANT_ID, null));
    }

    public function testAdmissionRecordHoldsTheLongestTenantId(): void
    {
        $tenantId = 'a' . str_repeat('b', 38) . 'c';
        $record = DriveAdmissionSlotRecord::create(DriveAdmissionSlotFile::STATE_ADMITTED, 0, time(), bin2hex(random_bytes(16)), $tenantId);
        $packedRecord = DriveAdmissionSlotFile::packRecord($record);

        $this->assertSame(DriveAdmissionSlotFile::RECORD_BYTES, strlen($packedRecord));
        $this->assertSame($tenantId, DriveAdmissionSlotFile::unpackRecord($packedRecord, 0, time())->tenantId);
    }

    protected function enterTenantWithHost(string $tenantId, string $hostId): void
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        $driveTenantContextService->enterTenant($driveTenantContextService->getRegistry()->findServedTenant($tenantId));
        $driveCallClaims = DriveCallClaims::forSystem('bytes');
        $driveCallClaims->hostId = $hostId;
        $driveCallClaims->tenantId = $tenantId;
        DriveCallContextService::instance()->setClaims($driveCallClaims);
    }

    protected static function buildDeliveryToken(): DriveDeliveryToken
    {
        $driveDeliveryToken = new DriveDeliveryToken();
        $driveDeliveryToken->driveNodeId = 5;
        $driveDeliveryToken->driveFileVersionId = 6;
        $driveDeliveryToken->purpose = 'DOWNLOAD';
        $driveDeliveryToken->principalKey = 'account:9';
        $driveDeliveryToken->audience = 'INTERNAL';
        $driveDeliveryToken->expiresAt = time() + 60;
        return $driveDeliveryToken;
    }

    protected static function buildRecords(int $slotCount): DriveAdmissionSlotRecords
    {
        $records = new DriveAdmissionSlotRecords();
        for ($slotIndex = 0; $slotIndex < $slotCount; $slotIndex++) {
            $records->add(DriveAdmissionSlotRecord::free($slotIndex));
        }
        return $records;
    }

    protected static function admitUntilRefused(DriveAdmissionSlotRecords $records, string $tenantId, DriveAdmissionTenantShares $driveAdmissionTenantShares): int
    {
        $admittedCount = 0;
        while (DriveAdmissionSlotFile::isWithinTenantShare($records, $tenantId, $driveAdmissionTenantShares)) {
            $freeRecord = $records->findFirstInState(DriveAdmissionSlotFile::STATE_FREE);
            if ($freeRecord === null) {
                break;
            }
            $records->replace($freeRecord->slotIndex, DriveAdmissionSlotRecord::create(DriveAdmissionSlotFile::STATE_ADMITTED, 0, time(), bin2hex(random_bytes(16)), $tenantId));
            $admittedCount++;
        }
        return $admittedCount;
    }
}
