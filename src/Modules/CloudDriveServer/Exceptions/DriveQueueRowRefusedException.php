<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Throwable;

/**
 * A row of the drive's job queue that is never handled: the drive transport moves it raw and undecoded to
 * `drive_failed` with {@see $reasonCode} (docs/operations.md › Job queue). Symfony's own Doctrine transport treats it
 * as an undecodable row.
 */
class DriveQueueRowRefusedException extends MessageDecodingFailedException
{
    /** Bad or missing signature, unknown type, malformed JSON, a field outside the flat schema */
    public const string REASON_DECODE_REFUSED = 'DECODE_REFUSED';

    /** A row of 1.0.x (PHP-serialized, unsigned): `app:drive:queue:resign` converts it */
    public const string REASON_LEGACY_FORMAT = 'LEGACY_FORMAT';

    /** Body and headers above `queue.maxRowBytes`: never read into PHP */
    public const string REASON_OVERSIZED = 'OVERSIZED';

    /** Its uuid was handled before (replay ledger), or it is older than `queue.maxMessageAgeSeconds` */
    public const string REASON_REPLAYED = 'REPLAYED';

    /** Its job (`originUuid`) took the worker down three times */
    public const string REASON_REPEATED_WORKER_DEATH = 'REPEATED_WORKER_DEATH';

    public const array REASON_CODES = [
        self::REASON_DECODE_REFUSED,
        self::REASON_LEGACY_FORMAT,
        self::REASON_OVERSIZED,
        self::REASON_REPLAYED,
        self::REASON_REPEATED_WORKER_DEATH,
    ];

    public string $reasonCode = self::REASON_DECODE_REFUSED;

    public static function withReason(string $reasonCode, string $detail, ?Throwable $previous = null): static
    {
        $driveQueueRowRefusedException = new static("Queue row refused ({$reasonCode}): {$detail}", 0, $previous);
        $driveQueueRowRefusedException->reasonCode = $reasonCode;
        return $driveQueueRowRefusedException;
    }
}
