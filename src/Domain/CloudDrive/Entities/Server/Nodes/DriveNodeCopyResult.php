<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeBulkResult;

/**
 * What a copy of files and folders did (G6 `POST /spaces/{driveSpaceId}/nodes/copy`): the counts and `skipped` as
 * every bulk action, one item per node asked for, and what was left out inside copied folders. Pending client change: the client's `DriveNodeCopyResult`.
 */
class DriveNodeCopyResult extends DriveNodeBulkResult
{
    /** @var int The most nodes one copy is asked for */
    public const int MAX_COPY_NODES = 500;

    /** @var int The most nodes one copy writes, subtrees included (checked before anything is written) */
    public const int MAX_COPY_TREE_NODES = 5000;

    /** @var string Not in the source space (or not readable) */
    public const string REASON_NOT_FOUND = 'NOT_FOUND';
    /** @var string In the trash */
    public const string REASON_TRASHED = 'TRASHED';
    /** @var string A file whose content is not released yet (upload or scan running) */
    public const string REASON_NOT_RELEASED = 'NOT_RELEASED';
    /** @var string A file blocked by the malware scan or the type rules */
    public const string REASON_BLOCKED = 'BLOCKED';
    /** @var string A file whose content is missing from the store */
    public const string REASON_CONTENT_MISSING = 'CONTENT_MISSING';
    /** @var string A folder into itself or into one of its own folders */
    public const string REASON_INTO_ITSELF = 'INTO_ITSELF';
    /** @var string The target space is full */
    public const string REASON_QUOTA_EXCEEDED = 'QUOTA_EXCEEDED';
    /** @var string A file larger than the target space takes */
    public const string REASON_TOO_LARGE = 'TOO_LARGE';
    /** @var string The type rules of the target space refuse the file */
    public const string REASON_TYPE_POLICY = 'TYPE_POLICY';
    /** @var string The copy's name holds a control, text-direction or invisible character (docs/api.md 4.14) */
    public const string REASON_NAME_UNSAFE_CHARACTERS = 'NAME_UNSAFE_CHARACTERS';
    /** @var string Any other refusal (a link, a name the target refuses, a conflict) */
    public const string REASON_INVALID = 'INVALID';

    public DriveNodeCopyItems $items;

    public DriveNodeCopySkips $skippedInside;

    public function __construct()
    {
        parent::__construct();
        $this->items = new DriveNodeCopyItems();
        $this->skippedInside = new DriveNodeCopySkips();
    }
}
