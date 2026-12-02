<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\StoreProbes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * One check of `app:drive:store-probe` (docs/operations.md › Store probe). A required check names a guarantee the
 * service builds on: anything but PASS there is a missing guarantee (the command exits non-zero).
 */
class DriveStoreProbeResult extends ValueObject
{
    public const string OUTCOME_PASS = 'pass';
    public const string OUTCOME_FAIL = 'fail';
    public const string OUTCOME_UNSUPPORTED = 'unsupported';

    public string $check = '';

    public string $outcome = self::OUTCOME_PASS;

    /** The service builds on it */
    public bool $isRequired = true;

    /** What was seen (status codes, settings), never a credential */
    public string $detail = '';

    public static function create(string $check, string $outcome, bool $isRequired, string $detail): static
    {
        $driveStoreProbeResult = new static();
        $driveStoreProbeResult->check = $check;
        $driveStoreProbeResult->outcome = $outcome;
        $driveStoreProbeResult->isRequired = $isRequired;
        $driveStoreProbeResult->detail = $detail;
        return $driveStoreProbeResult;
    }

    public function isMissingGuarantee(): bool
    {
        return $this->isRequired && $this->outcome !== self::OUTCOME_PASS;
    }

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic($this->check);
    }
}
