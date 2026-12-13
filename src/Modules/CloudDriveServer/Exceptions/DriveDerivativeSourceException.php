<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

use RuntimeException;

/**
 * A blob's content cannot give a derivative (too large, too many pixels, not decodable, an SVG refused), or there is
 * nothing to make here (no renderer): the derivative is FAILED (or NOT_APPLICABLE) with the reason and never tried
 * again. Never thrown for a failure of the environment (store, scratch): those leave the derivative PENDING.
 */
class DriveDerivativeSourceException extends RuntimeException
{
    /** @var string One of the `DriveBlobDerivative::FAILURE_*` constants */
    public string $failureReasonCode = '';

    /** @var bool NOT_APPLICABLE instead of FAILED */
    public bool $isNotApplicable = false;

    public static function withReason(string $failureReasonCode, string $detail): static
    {
        $exception = new static($detail);
        $exception->failureReasonCode = $failureReasonCode;
        return $exception;
    }

    public static function notApplicable(string $failureReasonCode, string $detail): static
    {
        $exception = static::withReason($failureReasonCode, $detail);
        $exception->isNotApplicable = true;
        return $exception;
    }
}
