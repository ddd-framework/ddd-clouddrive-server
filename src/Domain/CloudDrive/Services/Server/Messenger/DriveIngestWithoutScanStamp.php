<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * An ingest job of K11 sent with `isScanned` false: the job releases an EXTERNAL space's blob after the type policy
 * without the malware scan ({@see \DDD\Domain\CloudDrive\Services\Server\DriveBlobsService::ingestCompletedBlobOfJobWithScanChoice()}).
 * A header of its own beside the message's fields (`X-Message-Stamp-<class>`, covered by the MAC), like
 * {@see DriveIngestDispatchStamp}: a consumer of an earlier release drops it unread and scans, a job of an earlier
 * release has none and is scanned. The codec moves it to and from the message's `isScanned`; it travels only for
 * `isScanned` false.
 */
#[Exclude]
class DriveIngestWithoutScanStamp implements StampInterface
{
    public function __construct(public readonly bool $isScanned = false)
    {
    }
}
