<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\Base\Entities\ValueObject;

/**
 * What a copy (G6 `nodes/copy`) did with one of the nodes asked for: its copy, or why it was left out. Pending client change: the client's `DriveNodeCopyItem`.
 */
class DriveNodeCopyItem extends ValueObject
{
    /** @var int The node asked for */
    public int $sourceDriveNodeId = 0;

    /** @var bool The copy exists (a folder: with what of its subtree could be copied) */
    public bool $isCopied = false;

    /** @var int|null The copy */
    public ?int $driveNodeId = null;

    /** @var string|null The copy's name (`… (copy)` when the name was taken in the target folder) */
    public ?string $name = null;

    /** @var string|null FILE or FOLDER */
    public ?string $nodeType = null;

    /** @var bool A file copied into another space waits for its scan there: not readable until it is released */
    public bool $isPending = false;

    /** @var string|null Left out: one of `DriveNodeCopyResult::REASON_*` */
    public ?string $reasonCode = null;

    /** @var string|null Left out: the reason, readable */
    public ?string $reason = null;

    public function uniqueKey(): string
    {
        return static::uniqueKeyStatic((string)$this->sourceDriveNodeId);
    }
}
