<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\Settings\DriveHealSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHealing;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHealingState;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndex;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\DriveIndexHealingService;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The self-healing of the suite whose search service answers the first check and drops during the work */
#[Exclude]
class MidRunOutageDriveIndexHealingService extends DriveIndexHealingService
{
    public function queueFilesWithoutMeaningVector(DriveIndexHealing $driveIndexHealing, DriveIndexHealingState $driveIndexHealingState, DriveContentIndex $driveContentIndex, DriveContentIndexSettings $driveContentIndexSettings, DriveHealSettings $driveHealSettings, bool $isDryRun): void
    {
        throw DriveContentIndexUnavailableException::withReason(DriveContentIndexUnavailableException::REASON_ENGINE_UNAVAILABLE, 'The search service dropped during the run (test).');
    }
}
