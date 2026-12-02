<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Operations;

use DDD\Domain\Base\Entities\ValueObject;

/** The operation key a request runs under: host, key, the holder's lease token and the result kind of its route */
class DriveRunningOperation extends ValueObject
{
    public string $hostId;

    public string $operationKey;

    public string $leaseToken;

    /** @var string The result kind of the route (DriveRoute::RESULT_*) */
    public string $resultKind = '';

    public static function create(string $hostId, string $operationKey, string $leaseToken, string $resultKind = ''): static
    {
        $driveRunningOperation = new static();
        $driveRunningOperation->hostId = $hostId;
        $driveRunningOperation->operationKey = $operationKey;
        $driveRunningOperation->leaseToken = $leaseToken;
        $driveRunningOperation->resultKind = $resultKind;
        return $driveRunningOperation;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->hostId . ':' . $this->operationKey . ':' . $this->leaseToken);
    }
}
