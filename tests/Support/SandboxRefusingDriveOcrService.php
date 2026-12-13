<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveOcrService;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use Symfony\Component\Process\Process;

/** OCR whose tools cannot be started (as a sandbox that refuses to start): every tool process throws */
class SandboxRefusingDriveOcrService extends DriveOcrService
{
    public int $startAttempts = 0;

    public function __construct()
    {
    }

    public function findUnavailabilityReason(bool $isMultiTenantMode): ?string
    {
        return null;
    }

    protected function createToolProcess(string $binary, array $arguments, string $workingDirectory, int $timeoutSeconds, bool $isMultiTenantMode): Process
    {
        $this->startAttempts++;
        throw new InternalErrorException('The sandbox info file cannot be created exclusively (it exists already or the directory is not writable)');
    }
}
