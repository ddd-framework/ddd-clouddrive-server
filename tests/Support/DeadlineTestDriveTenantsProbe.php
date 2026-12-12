<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Symfony\Commands\CloudDrive\DriveTenantsProbe;
use Symfony\Component\Process\Process;

/** The prober with a scripted subprocess per tenant (a test cannot start the console): one that never ends, one that succeeds */
class DeadlineTestDriveTenantsProbe extends DriveTenantsProbe
{
    /** @var string[] tenant ids whose probe hangs past the deadline */
    public array $hangingTenantIds = [];

    public int $deadlineSeconds = 1;

    /** @var string[] tenant ids whose probe answers read-only ({@see DriveTenantsProbe::EXIT_CODE_READ_ONLY}) */
    public array $readOnlyTenantIds = [];

    protected function createProbeProcess(DriveTenant $driveTenant): Process
    {
        $process = new Process(match (true) {
            in_array($driveTenant->id, $this->hangingTenantIds, true) => ['sleep', '30'],
            in_array($driveTenant->id, $this->readOnlyTenantIds, true) => ['sh', '-c', 'exit ' . DriveTenantsProbe::EXIT_CODE_READ_ONLY],
            default => ['true'],
        });
        $process->setTimeout($this->deadlineSeconds);
        return $process;
    }
}
