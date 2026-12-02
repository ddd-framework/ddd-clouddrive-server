<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\MessageHandlers;

use DDD\Domain\Base\Entities\MessageHandlers\AppMessageHandler;
use DDD\Domain\CloudDrive\Services\Server\DriveSpaceTransfersService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/** Runs step 1 of a queued transfer ({@see DriveSpaceTransfersService::prepareQueuedTransfer()}) */
#[AsMessageHandler(fromTransport: DriveSpaceTransferHandler::TRANSPORT)]
class DriveSpaceTransferHandler extends AppMessageHandler
{
    public const string TRANSPORT = 'drive_transfer';

    public function __invoke(DriveSpaceTransferMessage $message): void
    {
        set_time_limit(1800);
        DDDService::instance()->raiseMemoryLimitToAtLeast('512M');
        $this->getLogger()->info("Transfer {$message->driveTransferId}: step 1");
        try {
            /** @var DriveSpaceTransfersService $driveSpaceTransfersService */
            $driveSpaceTransfersService = DDDService::instance()->getService(DriveSpaceTransfersService::class);
            $message->runWithJobClaims('transfer', $driveSpaceTransfersService->prepareQueuedTransfer(...), (int)$message->driveTransferId);
        } catch (Throwable $throwable) {
            // the transfer row is FAILED with its reason (prepareQueuedTransfer); the log names it too
            $this->logShortException($this->getLogger(), "Transfer {$message->driveTransferId}", $throwable);
        }
    }
}
