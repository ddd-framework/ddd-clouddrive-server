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
    /**
     * @var string|null A content search hit found in a passage of its text that comes without it, and why
     *     (`DriveContentSearchHit::PASSAGE_OMITTED_REASONS`: BUDGET, READ_CAP, PAGE_LIMIT); null otherwise. The hit is
     *     never dropped for it. Declared here until the server requires a client that carries it
     */
    public ?string $passageOmittedReason = null;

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

    /**
     * @var string|null The previews of a released picture, PDF or Office document (`DriveBlobDerivative::STATE_*` of
     *     its THUMBNAIL: PENDING, RUNNING, READY, FAILED, NOT_APPLICABLE) or the excerpt of a text file (its EXCERPT's
     *     state); null for every other file, and where the service has no previews.
     *     Declared here until the server requires a client that carries it
     */
    public ?string $previewState = null;

    /** @var string[] The preview kinds that are READY (THUMBNAIL, TILE, PREVIEW): the host mints their URLs */
    public array $previewKinds = [];

    /** @var int|null The version the previews belong to (the shown version): part of the host's preview URL */
    public ?int $previewVersionId = null;

    /** @var string|null A tiny `data:image/webp;base64,…` picture to show while the thumbnail loads */
    public ?string $previewPlaceholder = null;

    /** @var int|null Width of the largest READY preview (its aspect is the picture's) */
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
