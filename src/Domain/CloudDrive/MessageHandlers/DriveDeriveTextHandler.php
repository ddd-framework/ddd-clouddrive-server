<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Extracts the text of one blob for the content index ({@see DriveDocumentTextService::deriveTextOfBlob()}) and
 * writes index tasks for the files that hold it. A system job; an extraction that fails is stored as FAILED, never
 * retried in a loop.
 */
#[AsMessageHandler(fromTransport: DriveDeriveTextHandler::TRANSPORT)]
class DriveDeriveTextHandler extends AppMessageHandler
{
    public const string TRANSPORT = 'drive_derive';

    public function __invoke(DriveDeriveTextMessage $message): void
    {
        DDDService::instance()->raiseMemoryLimitToAtLeast('768M');
        /** @var DriveDocumentTextService $driveDocumentTextService */
        $driveDocumentTextService = DDDService::instance()->getService(DriveDocumentTextService::class);
        $message->runWithJobClaims('derive', $driveDocumentTextService->deriveTextOfBlob(...), (int)$message->driveBlobId, (string)$message->fileName);
    }
}
