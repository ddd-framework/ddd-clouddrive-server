<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security\Gateway;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The admission slot file cannot be opened or locked: the gateway answers 503 (docs/operations.md › Web gateway) */
#[Exclude]
class DriveAdmissionUnavailableException extends RuntimeException
{
}
