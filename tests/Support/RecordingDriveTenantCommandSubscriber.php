<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Symfony\Commands\CloudDrive\DriveTenantCommandSubscriber;
use Symfony\Component\Console\Output\OutputInterface;

/** The command subscriber with the breaker and the children of `--all-tenants` replaced: records what would start */
class RecordingDriveTenantCommandSubscriber extends DriveTenantCommandSubscriber
{
    /** @var string[] tenant ids whose breaker is open */
    public array $openBreakerTenantIds = [];

    /** @var string[] the tenant ids a child was started for */
    public array $startedTenantIds = [];

    /** @var array<string, string[]> the command line per tenant, replacing the real one (e.g. one that hangs) */
    public array $commandLinesByTenantId = [];

    public function runChildrenForEveryTenant(OutputInterface $output): int
    {
        return $this->runForEveryTenant($output);
    }

    protected function isTenantBreakerOpen(DriveTenant $driveTenant): bool
    {
        return in_array($driveTenant->id, $this->openBreakerTenantIds, true);
    }

    protected function runTenantChild(array $commandLine, int $timeoutSeconds, OutputInterface $output, string $tenantId): int
    {
        $this->startedTenantIds[] = $tenantId;
        return parent::runTenantChild($this->commandLinesByTenantId[$tenantId] ?? ['true'], $timeoutSeconds, $output, $tenantId);
    }
}
