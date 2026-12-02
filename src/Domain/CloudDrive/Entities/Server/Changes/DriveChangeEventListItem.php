<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Changes;

use DDD\Domain\CloudDrive\Entities\Changes\DriveChangeEventListItem as ClientDriveChangeEventListItem;

/**
 * {@see ClientDriveChangeEventListItem} with principal keys instead of account ids (docs/api.md 3.1: every `…AccountId` becomes
 * `…PrincipalKey`, every name beside it is null in the service's answer and filled by the client). Until the client
 * carries these fields (pending client change), the server answers with this subclass; the account ids stay null.
 */
class DriveChangeEventListItem extends ClientDriveChangeEventListItem
{
    /** @var string|null Who acted (principal key); the client resolves the name */
    public ?string $actorPrincipalKey = null;

    /** @var string|null For whom (principal key); the client resolves the name */
    public ?string $onBehalfOfPrincipalKey = null;
}
