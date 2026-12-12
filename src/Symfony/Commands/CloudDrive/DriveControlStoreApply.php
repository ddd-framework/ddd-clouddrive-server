<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\DriveControlStoreService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The platform's bootstrap of the job queue's control store (docs/operations.md › Tenants › Rollout): its schema and
 * tables (additive, idempotent; {@see DriveControlStoreService::applySchema()}) with the store's own role, without
 * entering any tenant. Multi-tenant mode needs it before `app:drive:schema:apply --all-tenants`: entering a tenant
 * claims its database identity in the store's `tenant_databases` table. Single-tenant `app:drive:schema:apply` applies
 * the same statements; this command is harmless there.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Creates or upgrades the control store of the job queue (its schema and tables) without entering a tenant')]
class DriveControlStoreApply extends Command
{
    public const string COMMAND_NAME = 'app:drive:control-store:apply';

    protected function configure(): void
    {
        $this->addOption('dryRun', null, InputOption::VALUE_NONE, 'Print the statements; nothing is applied');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var DriveControlStoreService $driveControlStoreService */
        $driveControlStoreService = DDDService::instance()->getService(DriveControlStoreService::class);
        if ((bool)$input->getOption('dryRun')) {
            foreach ($driveControlStoreService->buildSchemaStatements() as $controlStoreStatement) {
                $output->writeln(preg_replace('/\s+/', ' ', $controlStoreStatement) . ';');
            }
            return Command::SUCCESS;
        }
        $driveControlStoreService->applySchema();
        $driveControlStoreService->forgetAvailability();
        $output->writeln('Control store ' . $driveControlStoreService->getSchemaName() . ' ready.');
        return Command::SUCCESS;
    }
}
