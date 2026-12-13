<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\ContentIndex;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use RuntimeException;
use Throwable;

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

    /** @var bool Whether the call timed out (an embedder batch that timed out is sent once more in two halves) */
    public bool $isTimeout = false;

    public static function withReason(string $reasonCode, string $message): static
    {
        $exception = new static($reasonCode . ': ' . $message);
        $exception->reasonCode = $reasonCode;
        return $exception;
    }

    /** {@see withReason()} of a call that timed out ({@see $isTimeout}) */
    public static function withTimeoutReason(string $reasonCode, string $message): static
    {
        $exception = static::withReason($reasonCode, $message);
        $exception->isTimeout = true;
        return $exception;
    }

    /** Whether a transport failure is a timeout (idle timeout, max duration, curl's "timed out") */
    public static function isTimeoutThrowable(Throwable $throwable): bool
    {
        return $throwable instanceof TimeoutExceptionInterface
            || preg_match('/timed out|timeout|max duration/i', $throwable->getMessage()) === 1;
    }
}
