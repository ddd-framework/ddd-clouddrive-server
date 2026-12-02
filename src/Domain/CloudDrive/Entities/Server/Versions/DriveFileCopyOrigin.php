<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Versions;

use DDD\Domain\CloudDrive\Entities\Versions\DriveFileCopyOrigin as ClientDriveFileCopyOrigin;

/**
 * {@see ClientDriveFileCopyOrigin} with principal keys instead of account ids (docs/api.md 3.1: every `…AccountId` becomes
 * `…PrincipalKey`, every name beside it is null in the service's answer and filled by the client). Until the client
 * carries these fields (pending client change), the server answers with this subclass; the account ids stay null.
 */
class DriveFileCopyOrigin extends ClientDriveFileCopyOrigin
{
    /** @var string|null Who made the copy (principal key); the client resolves the name */
    public ?string $copiedByPrincipalKey = null;
}
