<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\ContentIndex;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The search service or the embedder did not answer, or answered with an error; `reasonCode` is short and stored on
 * the task ({@see \DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexTask::$lastErrorCode}).
 */
#[Exclude]
class DriveContentIndexUnavailableException extends RuntimeException
{
    public const string REASON_ENGINE_UNAVAILABLE = 'ENGINE_UNAVAILABLE';

    public const string REASON_NOT_PROVISIONED = 'NOT_PROVISIONED';

    public const string REASON_EMBEDDER_UNAVAILABLE = 'EMBEDDER_UNAVAILABLE';

    public const string REASON_NOT_CONFIGURED = 'NOT_CONFIGURED';

    public string $reasonCode = self::REASON_ENGINE_UNAVAILABLE;

    public static function withReason(string $reasonCode, string $message): static
    {
        $exception = new static($reasonCode . ': ' . $message);
        $exception->reasonCode = $reasonCode;
        return $exception;
    }
}
