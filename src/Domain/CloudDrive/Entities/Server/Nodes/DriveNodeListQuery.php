<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListQuery as ClientDriveNodeListQuery;

/**
 * {@see ClientDriveNodeListQuery} with principal keys instead of account ids (docs/api.md 3.1: every `…AccountId` becomes
 * `…PrincipalKey`, every name beside it is null in the service's answer and filled by the client). Until the client
 * carries these fields (pending client change), the server answers with this subclass; the account ids stay null.
 */
class DriveNodeListQuery extends ClientDriveNodeListQuery
{
    /** @var string|null Only nodes created by this principal (`createdByMe` reads the context's principal) (principal key); the client resolves the name */
    public ?string $createdByPrincipalKey = null;
}
