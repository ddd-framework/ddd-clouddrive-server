<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantBreakerState;
use RuntimeException;

/** A control store whose reads fail (a stalled or unreachable store); counts the reads that were tried */
class UnreadableDriveControlStoreService extends DriveControlStoreService
{
    public int $breakerReadCount = 0;

    public int $identityClaimCount = 0;

    public function __construct()
    {
    }

    public function findTenantBreakerState(string $tenantId): DriveTenantBreakerState
    {
        $this->breakerReadCount++;
        throw new RuntimeException('the control store cannot be reached');
    }

    /** @return string[] */
    public function findOpenBreakerTenantIds(): array
    {
        throw new RuntimeException('the control store cannot be reached');
    }

    /** The memo and the recovery in this object only (no cache shared with other tests) */
    public function rememberReadFailure(): void
    {
        $this->readFailureRememberedUntil = time() + self::READ_FAILURE_MEMO_SECONDS;
        $this->readRecoveryUntil = time() + self::READ_RECOVERY_SECONDS;
    }

    public function isReadFailureRemembered(): bool
    {
        return $this->readFailureRememberedUntil > time();
    }

    public function noteStoreReadSucceeded(): void
    {
        $this->readFailureRememberedUntil = 0;
        $this->readRecoveryUntil = 0;
    }

    protected function isInReadRecovery(): bool
    {
        return $this->readRecoveryUntil > time();
    }

    protected function extendReadFailureMemo(int $seconds): void
    {
        $this->readFailureRememberedUntil = time() + $seconds;
    }

    public function claimTenantDatabaseIdentity(string $systemIdentifier, int $databaseOid, string $tenantId): string
    {
        $this->identityClaimCount++;
        throw new RuntimeException('the control store cannot be reached');
    }
}
