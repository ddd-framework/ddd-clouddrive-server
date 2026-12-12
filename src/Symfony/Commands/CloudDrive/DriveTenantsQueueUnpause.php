<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Domain\CloudDrive\Services\Server\Messenger\DriveDoctrineTransportFactory;
use DDD\Infrastructure\Services\DDDService;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Multi-tenant platform command (docs/operations.md › Tenants › Job queue): lifts a tenant's quarantine on a queue
 * at once, for an operator who fixed what killed its jobs and does not want to wait out the pause. Enters no tenant;
 * the deaths that caused the pause never count towards the next one.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Multi-tenant: lifts a tenant\'s quarantine on a queue')]
class DriveTenantsQueueUnpause extends Command
{
    public const string COMMAND_NAME = 'app:drive:tenants:queue-unpause';

    protected function configure(): void
    {
        $this->addArgument('tenantId', InputArgument::REQUIRED, 'The tenant whose queue is paused');
        $this->addArgument('queueName', InputArgument::REQUIRED, 'The queue (drive_ingest, drive_render, …)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!DriveTenantRegistryLoader::isMultiTenantMode()) {
            $output->writeln('<error>Queue pauses belong to multi-tenant mode (no tenant file).</error>');
            return Command::FAILURE;
        }
        $tenantId = (string)$input->getArgument('tenantId');
        $queueName = (string)$input->getArgument('queueName');
        if (preg_match(DriveTenant::ID_PATTERN, $tenantId) !== 1 || !in_array($queueName, DriveDoctrineTransportFactory::QUEUE_NAMES, true)) {
            $output->writeln('<error>The tenant id does not follow the id rule, or the queue is not one of the drive\'s.</error>');
            return Command::FAILURE;
        }
        try {
            /** @var DriveControlStoreService $driveControlStoreService */
            $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
            $wasPaused = $driveControlStoreService->liftTenantQueuePause($queueName, $tenantId);
        } catch (Throwable $throwable) {
            $output->writeln('<error>The control store could not be written (' . $throwable::class . ').</error>');
            return Command::FAILURE;
        }
        $output->writeln($wasPaused
            ? sprintf('The quarantine of tenant %s on %s is lifted.', $tenantId, $queueName)
            : sprintf('Tenant %s was not paused on %s.', $tenantId, $queueName));
        return Command::SUCCESS;
    }
}
