<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * One consumer's admission to fetch from one tenant's queue ({@see \DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService::admitTenantFetch()}):
 * written in the transaction that chose the tenant, so it counts as running for every other consumer at once (burst and
 * reserved shares hold under concurrency). Closed after the fetch; one whose deadline passes is a stalled fetch.
 */
#[Exclude]
class DriveTenantAdmission
{
    public function __construct(
        public readonly string $admissionId,
        public readonly string $tenantId,
        public readonly string $queueName,
        public readonly int $deadline,
        /**
         * @var string[] tenants whose earlier admissions this one found expired (not asked in this round; whether the
         * tenant or the platform spent the time, and so whether its breaker counts it, the fetch's kill event decides)
         */
        public readonly array $stalledTenantIds = [],
        /** The tenant's hint sequence when it was admitted (an empty fetch lowers the hint only if no send raised it since) */
        public readonly int $hintSequence = 0,
    ) {
    }
}
