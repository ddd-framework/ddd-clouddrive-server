<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItem as ClientDriveNodeListItem;

/**
 * {@see ClientDriveNodeListItem} with principal keys instead of account ids (docs/api.md 3.1: every `…AccountId` becomes
 * `…PrincipalKey`, every name beside it is null in the service's answer and filled by the client). Until the client
 * carries these fields (pending client change), the server answers with this subclass; the account ids stay null.
 */
class DriveNodeListItem extends ClientDriveNodeListItem
{
    /** @var string|null Who created the node (principal key); the client resolves the name */
    public ?string $createdByPrincipalKey = null;

    /** @var string|null For whom it was created (principal key); the client resolves the name */
    public ?string $createdOnBehalfOfPrincipalKey = null;

    /** @var string|null Who trashed it (principal key); the client resolves the name */
    public ?string $trashedByPrincipalKey = null;

    /**
     * @var string|null The AI mark of the file's picture (`AIImageKind::GENERATED` or `EDITED`) from the node; null for
     *     folders, other files and pictures without a known mark. Declared here until the server requires a client
     *     that carries it
     */
    public ?string $aiImageKind = null;

    /**
     * @var string|null A file's origin (`DriveNode::ORIGIN_*`: UPLOAD, AGENT, COPY, IMPORT, MIGRATED): how the file came
     *     into being, set by its first write and never changed by later versions; null for folders and links. Declared
     *     here until the server requires a client that carries it
     */
    public ?string $origin = null;

    /**
     * @var string|null The origin of the version the file shows (`DriveFileVersion::$origin`: the current version, while
     *     none is released the newest); null for folders and links
     */
    public ?string $currentVersionOrigin = null;
}
