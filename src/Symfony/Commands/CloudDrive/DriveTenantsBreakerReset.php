<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenant;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Multi-tenant platform command (docs/operations.md › Tenants › Breaker and prober): closes a tenant's breaker and
 * clears its counted failures and backoff, for an operator who fixed the tenant's database or store and does not want
 * to wait for the prober's next half-open probe. Enters no tenant; the web follows within the mirror lifetime.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Multi-tenant: closes a tenant\'s breaker and clears its failures and backoff')]
class DriveTenantsBreakerReset extends Command
{
    public const string COMMAND_NAME = 'app:drive:tenants:breaker-reset';

    protected function configure(): void
    {
        $this->addArgument('tenantId', InputArgument::REQUIRED, 'The tenant whose breaker is closed');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!DriveTenantRegistryLoader::isMultiTenantMode()) {
            $output->writeln('<error>Breakers belong to multi-tenant mode (no tenant file).</error>');
            return Command::FAILURE;
        }
        $tenantId = (string)$input->getArgument('tenantId');
        if (preg_match(DriveTenant::ID_PATTERN, $tenantId) !== 1) {
            $output->writeln('<error>The tenant id does not follow the id rule.</error>');
            return Command::FAILURE;
        }
        try {
            /** @var DriveControlStoreService $driveControlStoreService */
            $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
            // a successful probe's write: closed, no failures, no backoff
            $driveControlStoreService->recordTenantBreakerProbe($tenantId, true, 0, 0);
        } catch (Throwable $throwable) {
            $output->writeln('<error>The control store could not be written (' . $throwable::class . ').</error>');
            return Command::FAILURE;
        }
        $output->writeln(sprintf('The breaker of tenant %s is closed.', $tenantId));
        return Command::SUCCESS;
    }
}
