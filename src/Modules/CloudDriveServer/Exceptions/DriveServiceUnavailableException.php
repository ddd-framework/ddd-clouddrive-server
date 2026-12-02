<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Exceptions;

use DDD\Infrastructure\Exceptions\Exception;
use Symfony\Component\HttpFoundation\Response;

/**
 * 503: the service's database is not reachable (docs/api.md 2, errors common to every JSON route; the readiness probe).
 */
class DriveServiceUnavailableException extends Exception
{
    protected static int $defaultCode = Response::HTTP_SERVICE_UNAVAILABLE;

    public ?string $reasonCode = 'DATABASE_UNAVAILABLE';
}
