<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler;
use DDD\Domain\CloudDrive\Services\Server\DriveContentIndexService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs one task of the content index ({@see DriveContentIndexService::runTask()}). A system job: the rights were
 * checked by the change that wrote the task; the search checks them again at every read. A search service or embedder
 * that does not answer throws, so the queue retries with back-off; past `contentIndex.taskMaxAttempts` the task is
 * FAILED and reported.
 */
#[AsMessageHandler(fromTransport: DriveIndexTaskHandler::TRANSPORT)]
class DriveIndexTaskHandler extends AppMessageHandler
{
    public const string TRANSPORT = 'drive_index';

    public function __invoke(DriveIndexTaskMessage $message): void
    {
        DDDService::instance()->raiseMemoryLimitToAtLeast('512M');
        /** @var DriveContentIndexService $driveContentIndexService */
        $driveContentIndexService = DDDService::instance()->getService(DriveContentIndexService::class);
        $message->runWithJobClaims('index', $driveContentIndexService->runTaskById(...), (int)$message->driveIndexTaskId);
    }
}
