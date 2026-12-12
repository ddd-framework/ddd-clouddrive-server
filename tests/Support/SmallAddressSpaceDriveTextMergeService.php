<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveTextMergeService;

/** The merge service with a merge address space too small for the largest texts (tests/Sandbox: the cap holds) */
class SmallAddressSpaceDriveTextMergeService extends DriveTextMergeService
{
    public const int MERGE_ADDRESS_SPACE_BYTES = 128 * 1024 * 1024;
}
