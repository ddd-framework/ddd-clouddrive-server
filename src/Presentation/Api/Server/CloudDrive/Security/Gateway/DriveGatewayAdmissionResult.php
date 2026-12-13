<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security\Gateway;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What the `admit` pool answers nginx ({@see DriveGatewayAdmission}): 200 with the admission id, 401, or 403 with the
 * refusal nginx maps to its status (only 2xx, 401 and 403 pass `auth_request`)
 */
#[Exclude]
class DriveGatewayAdmissionResult
{
    public function __construct(
        public readonly int $statusCode,
        public readonly ?string $admissionId = null,
        public readonly ?string $refusal = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
    }

    public static function createAdmitted(string $admissionId): static
    {
        return new static(200, $admissionId);
    }

    public static function createUnauthorized(): static
    {
        return new static(401);
    }

    /** `$retryAfterSeconds` goes to nginx as `X-Drive-Retry-After` (the refusal's `Retry-After`) */
    public static function createRefused(string $refusal, ?int $retryAfterSeconds = null): static
    {
        return new static(403, null, $refusal, $retryAfterSeconds);
    }
}
