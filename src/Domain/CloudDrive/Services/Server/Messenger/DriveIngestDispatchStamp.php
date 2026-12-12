<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * The dispatch an ingest job belongs to: the blob's `ingestDispatchedAt` when it was sent (`Y-m-d H:i:s`, database
 * time). A header of its own beside the message's fields (`X-Message-Stamp-<class>`, covered by the MAC): a consumer
 * of an earlier release drops a stamp it does not know unread and runs the job as before, and a job of an earlier
 * release has none ({@see DriveQueueJsonCodec}). The codec moves it to and from the message's `ingestDispatchedAt`.
 */
#[Exclude]
class DriveIngestDispatchStamp implements StampInterface
{
    /** The shape of the stamp's value */
    public const string DISPATCHED_AT_PATTERN = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';

    public function __construct(public readonly string $ingestDispatchedAt)
    {
    }
}
