<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Transfers;

use DDD\Domain\CloudDrive\Entities\Transfers\DriveSpaceTransferResult as ClientDriveSpaceTransferResult;
use DDD\Infrastructure\Traits\Serializer\Attributes\HideProperty;
use DDD\Presentation\Base\OpenApi\Attributes\Ignore;

/**
 * {@see ClientDriveSpaceTransferResult} with the two-step transfer's record (docs/api.md 3.1, H2-H4; pending client
 * change): `driveTransferId` and `state` (`QUEUED`, `PREPARED`, `FINALIZED`, `FAILED`); `isQueued` = state QUEUED.
 */
class DriveSpaceTransferResult extends ClientDriveSpaceTransferResult
{
    public ?int $driveTransferId = null;

    public ?string $state = null;

    public ?string $failureReason = null;

    /** @var int[] Step 1 inside the service: roots that moved whole, locked for step 2's purge (never answered) */
    #[HideProperty]
    #[Ignore]
    public array $lockedRootNodeIds = [];

    /** @var int[] Step 1 inside the service: single files of roots that moved in part, locked for step 2 (never answered) */
    #[HideProperty]
    #[Ignore]
    public array $lockedFileNodeIds = [];
}
