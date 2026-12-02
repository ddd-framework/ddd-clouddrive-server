<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Kernel;

use DDD\Domain\Common\Entities\Workers\WorkersCheckFinding;
use DDD\Domain\Common\Services\WorkerDefinitionsService;
use DDD\Infrastructure\Services\DDDService;
use DDD\Tests\CloudDriveServer\Support\TestKernelRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The worker list is the package's `config/system/workers.yaml`, beside `app/`: the reference kernel's
 * `config/app/Common/Workers.php` points Core there (Core's default is relative to the kernel's root dir `app/`, where
 * `app:workers:check` reported DEFINITION_FILE_MISSING).
 */
class WorkerDefinitionFileTest extends TestCase
{
    public function testTheWorkerListIsThePackagesFileAndMatchesTheMessengerConfiguration(): void
    {
        self::assertNotNull(TestKernelRegistry::get()->getContainer());
        /** @var WorkerDefinitionsService $workerDefinitionsService */
        $workerDefinitionsService = DDDService::instance()->getService(WorkerDefinitionsService::class);
        $definitionFilePath = $workerDefinitionsService->getDefinitionFilePath();
        self::assertSame(realpath(dirname(__DIR__, 2) . '/config/system/workers.yaml'), realpath($definitionFilePath));

        $workerDefinitions = $workerDefinitionsService->getWorkerDefinitions(true);
        self::assertTrue($workerDefinitions->definitionFileExists);

        $findings = [];
        foreach ($workerDefinitionsService->checkWorkerDefinitions()->getElements() as $workersCheckFinding) {
            $findings[] = $workersCheckFinding->severity . ' ' . $workersCheckFinding->code;
        }
        self::assertNotContains(WorkersCheckFinding::SEVERITY_ERROR . ' ' . WorkersCheckFinding::CODE_DEFINITION_FILE_MISSING, $findings);
        self::assertSame([], array_values(array_filter($findings, static fn(string $finding): bool => str_starts_with($finding, WorkersCheckFinding::SEVERITY_ERROR))));
    }
}
