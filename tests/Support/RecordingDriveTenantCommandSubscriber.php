<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantBreakerState;
use DDD\Symfony\Commands\CloudDrive\DriveTenantCommandSubscriber;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/** The command subscriber with the breaker and the children of `--all-tenants` replaced: records what would start */
class RecordingDriveTenantCommandSubscriber extends DriveTenantCommandSubscriber
{
    /** @var string[] tenant ids whose breaker is open */
    public array $openBreakerTenantIds = [];

    /** @var array<string, string> tenant id => the read failure of a control store that could not be read */
    public array $unreadBreakerReasonsByTenantId = [];

    /** @var string[] the tenant ids a child was started for */
    public array $startedTenantIds = [];

    /** @var array<string, string[]> the command line per tenant, replacing the real one (e.g. one that hangs) */
    public array $commandLinesByTenantId = [];

    /** A shorter maintenance round than the real 900 s */
    public ?int $maintenanceRoundSecondsOverride = null;

    /** A shorter minimum share than the real 60 s */
    public ?int $minimumMaintenanceChildSecondsOverride = null;

    /** The maintenance round's number (the rotation of the tenants' order); 0 keeps the registry's order, null counts it */
    public ?int $maintenanceRoundNumberOverride = 0;

    protected function findMaintenanceRoundNumber(): int
    {
        return $this->maintenanceRoundNumberOverride ?? parent::findMaintenanceRoundNumber();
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

    protected function findTenantBreakerState(DriveTenant $driveTenant): DriveTenantBreakerState
    {
        if (isset($this->unreadBreakerReasonsByTenantId[$driveTenant->id])) {
            return DriveTenantBreakerState::createUnread($driveTenant->id, time(), $this->unreadBreakerReasonsByTenantId[$driveTenant->id]);
        }
        return new DriveTenantBreakerState($driveTenant->id, in_array($driveTenant->id, $this->openBreakerTenantIds, true), 0, null, 0, time());
    }

    protected function createTenantChildProcess(array $commandLine, string $tenantId): Process
    {
        $this->startedTenantIds[] = $tenantId;
        return parent::createTenantChildProcess($this->commandLinesByTenantId[$tenantId] ?? ['true'], $tenantId);
    }
}
