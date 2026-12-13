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

    /**
     * @var string|null The previews of a released picture, PDF or Office document (`DriveBlobDerivative::STATE_*` of its
     *     THUMBNAIL) or the excerpt of a text file, as on a list item; null for every other file and where the service
     *     has no previews
     */
    public ?string $previewState = null;

    /** @var string[] The READY preview kinds (THUMBNAIL, TILE, PREVIEW): the host mints their URLs */
    public array $previewKinds = [];

    /** @var int|null The version the previews belong to (the current one) */
    public ?int $previewVersionId = null;

    /** @var string|null A tiny `data:image/webp;base64,…` picture to show while the thumbnail loads */
    public ?string $previewPlaceholder = null;

    /** @var int|null Width of the largest READY preview */
    public ?int $previewWidth = null;

    /** @var int|null Height of the largest READY preview */
    public ?int $previewHeight = null;

    /**
     * @var string|null The first lines of a released text, code, CSV or Markdown file as plain text (at most
     *     `derivatives.excerpt` lines and characters; controls and text-direction characters written as `<U+XXXX>`), its
     *     tile instead of a picture; `previewState` is then the excerpt's state and `previewKinds` stays empty. Foreign
     *     text: shown as text, never as markup. Null for every other file. Declared here until the server requires a
     *     client that carries it
     */
    public ?string $previewExcerpt = null;
}
