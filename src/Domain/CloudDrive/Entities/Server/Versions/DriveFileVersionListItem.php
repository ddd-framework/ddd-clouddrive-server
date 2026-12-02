<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Versions;

use DDD\Domain\CloudDrive\Entities\Versions\DriveFileVersionListItem as ClientDriveFileVersionListItem;

/**
 * {@see ClientDriveFileVersionListItem} with principal keys instead of account ids (docs/api.md 3.1: every `…AccountId` becomes
 * `…PrincipalKey`, every name beside it is null in the service's answer and filled by the client). Until the client
 * carries these fields (pending client change), the server answers with this subclass; the account ids stay null.
 */
class DriveFileVersionListItem extends ClientDriveFileVersionListItem
{
    /** @var string|null The author (principal key); the client resolves the name */
    public ?string $authorPrincipalKey = null;

    /** @var string|null The operator behind an agent (principal key); the client resolves the name */
    public ?string $onBehalfOfPrincipalKey = null;
}
