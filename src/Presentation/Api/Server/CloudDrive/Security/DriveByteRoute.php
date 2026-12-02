<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security;

use Attribute;

/**
 * A byte route below `/drive-content` (docs/api.md 1.5: bytes always pass the host's backend). Read by
 * {@see DriveRequestSubscriber} before the controller runs: the host's service credential is required as on every JSON
 * route (401 without it, also when the token is valid), a READ_ONLY credential answers 403 `READ_ONLY_CREDENTIAL` on a
 * `mutating` route. No call context: the token of the purpose names the node or blob and the principal, and it must
 * have been issued to the same host as the credential.
 */
#[Attribute(Attribute::TARGET_METHOD)]
class DriveByteRoute
{
    public function __construct(
        public bool $mutating = false,
    ) {
    }
}
