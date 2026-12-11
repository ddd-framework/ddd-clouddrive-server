<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Presentation\Api\Server\CloudDrive\Security\Gateway\DriveAdmissionSlotFile;

/** The slot file against a fake `/proc`: a kill removes the child's entry there and is recorded */
class FakeKillDriveAdmissionSlotFile extends DriveAdmissionSlotFile
{
    /** @var int[] */
    public array $killedProcessIds = [];

    protected function killProcess(int $processId): bool
    {
        $this->killedProcessIds[] = $processId;
        exec('rm -rf ' . escapeshellarg($this->procRoot . '/' . $processId));
        return true;
    }
}
