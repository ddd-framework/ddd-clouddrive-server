<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Content;

use DDD\Domain\CloudDrive\Entities\Content\DriveFileCard;

/**
 * The card the server answers (`POST /cards`): the client's card plus what the server knows of the file's place and
 * picture. Declared here because the server builds against an older client card; a client that does not know a field
 * ignores it.
 */
class DriveServerFileCard extends DriveFileCard
{
    /** @var int|null The folder the file or folder sits in (the space's root folder for a top-level item) */
    public ?int $parentNodeId = null;

    /** @var string|null The AI mark of a picture (`AIImageKind`: GENERATED or EDITED), null when the file carries none */
    public ?string $aiImageKind = null;
}
