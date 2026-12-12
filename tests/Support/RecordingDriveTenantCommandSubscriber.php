<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Symfony\Commands\CloudDrive\DriveTenantCommandSubscriber;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/** The command subscriber with the breaker and the children of `--all-tenants` replaced: records what would start */
class RecordingDriveTenantCommandSubscriber extends DriveTenantCommandSubscriber
{
    /** @var string[] tenant ids whose breaker is open */
    public array $openBreakerTenantIds = [];

    /** @var string[] the tenant ids a child was started for */
    public array $startedTenantIds = [];

    /** @var array<string, string[]> the command line per tenant, replacing the real one (e.g. one that hangs) */
    public array $commandLinesByTenantId = [];

    /** A shorter maintenance round than the real 900 s */
    public ?int $maintenanceRoundSecondsOverride = null;

    /** A shorter minimum share than the real 60 s */
    public ?int $minimumMaintenanceChildSecondsOverride = null;

    /** The maintenance round's number (the rotation of the tenants' order); 0 keeps the registry's order */
    public ?int $maintenanceRoundNumberOverride = 0;

    protected function findMaintenanceRoundNumber(int $roundSeconds): int
    {
        return $this->maintenanceRoundNumberOverride ?? parent::findMaintenanceRoundNumber($roundSeconds);
    }

    protected function getMinimumMaintenanceChildSeconds(): int
    {
        return $this->minimumMaintenanceChildSecondsOverride ?? parent::getMinimumMaintenanceChildSeconds();
    }

    protected function getMaintenanceRoundSeconds(): int
    {
        return $this->maintenanceRoundSecondsOverride ?? parent::getMaintenanceRoundSeconds();
    }

    public function runChildrenForEveryTenant(OutputInterface $output, int $parallel = 1, string $commandName = ''): int
    {
        return $this->runForEveryTenant($output, $parallel, $commandName);
    }

    protected function isTenantBreakerOpen(DriveTenant $driveTenant): bool
    {
        return in_array($driveTenant->id, $this->openBreakerTenantIds, true);
    }

    protected function createTenantChildProcess(array $commandLine, string $tenantId): Process
    {
        $this->startedTenantIds[] = $tenantId;
        return parent::createTenantChildProcess($this->commandLinesByTenantId[$tenantId] ?? ['true'], $tenantId);
    }
}
