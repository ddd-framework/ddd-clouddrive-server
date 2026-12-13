<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A dry run of a tenant file before it is rolled out (docs/operations.md › Tenants › Skipped entries): loads the given
 * file with the rules of the registry, against the secrets mounted where its platform block points, and prints the
 * entries it would serve and every entry it would skip with the reason (for a capacity reason the queue and its
 * `platform.consumers` value). Exit code 1 when the file does not load or an entry would be skipped. Changes nothing:
 * the registry of the running processes stays as it is; prints no secret; opens no connection.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Multi-tenant: checks a tenant file without loading it (served entries, skipped entries with their reasons)')]
class DriveTenantsCheck extends Command
{
    public const string COMMAND_NAME = 'app:drive:tenants:check';

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::REQUIRED, 'The tenant file to check (JSON or YAML, as CLOUDDRIVE_SERVER_TENANTS_FILE takes it)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tenantsFilePath = (string)$input->getArgument('file');
        $fileContent = is_file($tenantsFilePath) ? @file_get_contents($tenantsFilePath, false, null, 0, DriveTenantRegistryLoader::MAX_FILE_BYTES + 1) : false;
        if (!is_string($fileContent) || strlen($fileContent) > DriveTenantRegistryLoader::MAX_FILE_BYTES) {
            $output->writeln('<error>The tenant file cannot be read (missing, unreadable or above ' . DriveTenantRegistryLoader::MAX_FILE_BYTES . ' bytes).</error>');
            return Command::FAILURE;
        }
        $driveTenantRegistry = DriveTenantRegistryLoader::loadFromContent($fileContent, $tenantsFilePath);
        $output->writeln(sprintf('%d entries served: %s', count($driveTenantRegistry->tenants->getIds()), implode(', ', $driveTenantRegistry->tenants->getIds()) ?: '-'));
        $loadWarningLines = DriveTenantRegistryLoader::buildLoadWarningLines($driveTenantRegistry);
        foreach ($loadWarningLines as $loadWarningLine) {
            $output->writeln('<comment>' . $loadWarningLine . '</comment>');
        }
        if ($loadWarningLines === []) {
            $output->writeln('No entry skipped.');
            return Command::SUCCESS;
        }
        return Command::FAILURE;
    }
}
