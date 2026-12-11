<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveControlStoreUnavailableException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The readiness check of a consumer pod (docs/operations.md › Job queue › Control store alerts): whether the control
 * store answers with this pod's credentials, has its tables and keeps its trust boundary, the check the consumers make
 * before they fetch. Prints one line, {@see AVAILABLE_LINE} or the reason code
 * ({@see DriveControlStoreUnavailableException::REASON_CODES}) and its detail; exit 0 available, 1 not. Writes nothing
 * to the issues log (an exec probe runs it every few seconds; the consumers log the reason themselves).
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Checks that the job queue\'s control store is available to this pod (readiness of the consumers); exit 1 with the reason code otherwise')]
class DriveQueueCheckControlStore extends Command
{
    public const string COMMAND_NAME = 'app:drive:queue:check-control-store';

    public const string AVAILABLE_LINE = 'CONTROL_STORE_AVAILABLE';

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var DriveControlStoreService $driveControlStoreService */
        $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
        $unavailableReason = $driveControlStoreService->findUnavailableReasonWithoutLogging();
        if ($unavailableReason === null) {
            $output->writeln(self::AVAILABLE_LINE);
            return Command::SUCCESS;
        }
        $output->writeln($unavailableReason);
        return Command::FAILURE;
    }
}
