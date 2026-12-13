<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Creates the tenant's collection in the search service (named vectors, payload indexes; idempotent) and dispatches the
 * index tasks that waited for it. Run once per tenant after the content index is switched on, then
 * `app:drive:index:reconcile` to fill it. Exit 1 when the search service is not configured or does not answer.
 */
#[AsCommand(name: self::COMMAND_NAME, description: 'Creates the tenant\'s collection of the content index (idempotent)')]
class DriveIndexProvision extends Command
{
    public const string COMMAND_NAME = 'app:drive:index:provision';

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        /** @var DriveContentIndexService $driveContentIndexService */
        $driveContentIndexService = DDDService::instance()->getService(DriveContentIndexService::class);
        if (!$driveContentIndexService->getSettings()->isActive()) {
            $symfonyStyle->warning('The content index is off for this tenant (contentIndex.enabled, contentIndex.engine): nothing to provision.');
            return Command::SUCCESS;
        }
        try {
            $dispatchedCount = $driveContentIndexService->provisionTenant();
        } catch (DriveContentIndexUnavailableException $exception) {
            $symfonyStyle->error($exception->reasonCode . ': ' . $exception->getMessage());
            return Command::FAILURE;
        }
        $symfonyStyle->success(sprintf('Collection ready; %d waiting tasks dispatched.', $dispatchedCount));
        return Command::SUCCESS;
    }
}
