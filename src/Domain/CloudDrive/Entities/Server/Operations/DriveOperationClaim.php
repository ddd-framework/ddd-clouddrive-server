<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Operations;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Domain\CloudDrive\Services\Server\DriveOperationsService;

/**
 * The answer of {@see DriveOperationsService::claimOperation()}: the claim (DriveOperationsService::CLAIM_*), for DONE
 * the stored result, for TAKEN the lease token
 */
class DriveOperationClaim extends ValueObject
{
    public string $claim;

    public ?DriveStoredOperation $storedOperation = null;

    public ?string $leaseToken = null;

    public static function create(string $claim, ?DriveStoredOperation $storedOperation = null, ?string $leaseToken = null): static
    {
        $driveOperationClaim = new static();
        $driveOperationClaim->claim = $claim;
        $driveOperationClaim->storedOperation = $storedOperation;
        $driveOperationClaim->leaseToken = $leaseToken;
        return $driveOperationClaim;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->claim . ':' . ($this->leaseToken ?? ''));
    }
}
