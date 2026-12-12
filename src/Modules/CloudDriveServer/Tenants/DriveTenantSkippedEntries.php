<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The skipped entries of one load of the tenant file, in file order */
#[Exclude]
class DriveTenantSkippedEntries
{
    /** @var DriveTenantSkippedEntry[] */
    protected array $skippedEntries = [];

    public function add(DriveTenantSkippedEntry $driveTenantSkippedEntry): void
    {
        $this->skippedEntries[] = $driveTenantSkippedEntry;
    }

    /** @return DriveTenantSkippedEntry[] */
    public function getElements(): array
    {
        return $this->skippedEntries;
    }

    public function findReasonOfTenant(string $tenantId): ?string
    {
        foreach ($this->skippedEntries as $driveTenantSkippedEntry) {
            if ($driveTenantSkippedEntry->tenantIdOrIndex === $tenantId) {
                return $driveTenantSkippedEntry->reason;
            }
        }
        return null;
    }

    public function count(): int
    {
        return count($this->skippedEntries);
    }
}
