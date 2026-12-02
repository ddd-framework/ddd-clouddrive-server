<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\CloudDrive;

use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Services\Server\DriveSpacesService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Creates (or finds) a space by its `spaceKey` (the console twin of K1): by default the library. A host's spaces
 * come from its client through K1.
 */
#[AsCommand(name: 'app:drive:spaces:create', description: 'Creates a drive space (by default the library: kind library, internal audience)')]
class DriveSpacesCreate extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'The space\'s name for people', 'Library')
            ->addOption('spaceKind', null, InputOption::VALUE_REQUIRED, 'The kind (selects CloudDrive.Server.spaceKinds)', 'library')
            ->addOption('audience', null, InputOption::VALUE_REQUIRED, 'INTERNAL or SHARED (fixed at creation)', DriveSpace::AUDIENCE_INTERNAL)
            ->addOption('spaceKey', null, InputOption::VALUE_REQUIRED, 'The unique key of the space', 'library')
            ->addOption('scopeKey', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Scope keys of a new space (repeatable)', [])
            ->addOption('dryRun', null, InputOption::VALUE_NONE, 'Show the space, store nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // a command of the service runs as SYSTEM (DriveCallContextService's default without a verified context)
        $symfonyStyle = new SymfonyStyle($input, $output);
        $driveSpace = DriveSpace::newInstance();
        $driveSpace->title = (string)$input->getOption('title');
        $driveSpace->spaceKind = (string)$input->getOption('spaceKind');
        $driveSpace->audience = strtoupper((string)$input->getOption('audience'));
        $driveSpace->spaceKey = (string)$input->getOption('spaceKey');
        if ($input->getOption('dryRun')) {
            $symfonyStyle->text(sprintf('would create %s space "%s" (%s)', $driveSpace->spaceKind, $driveSpace->title, $driveSpace->audience));
            return Command::SUCCESS;
        }
        try {
            /** @var DriveSpacesService $driveSpacesService */
            $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
            $driveSpaceEnsureResult = $driveSpacesService->ensureSpaceByKey($driveSpace, (array)$input->getOption('scopeKey'));
            $driveSpace = $driveSpaceEnsureResult->driveSpace;
            $symfonyStyle->success(sprintf('%s space %d "%s" (key %s, root folder %d).', $driveSpaceEnsureResult->isCreated ? 'Created' : 'Found', (int)$driveSpace->id, $driveSpace->title, $driveSpace->spaceKey, (int)$driveSpace->rootNodeId));
            return Command::SUCCESS;
        } catch (Throwable $throwable) {
            $symfonyStyle->error($throwable->getMessage());
            return Command::FAILURE;
        }
    }
}
