<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Nodes;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeBulkSkip;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeBulkSkips;

/**
 * A node a bulk action (move, trash, restore, purge, empty trash, copy, transfer) left as it was, with the code a
 * screen translates (`reasonCode`) beside the readable `reason`. Pending client change: the client's
 * `DriveNodeBulkSkip::$reasonCode`; until then the service adds it here.
 */
class DriveNodeBulkSkipWithCode extends DriveNodeBulkSkip
{
    /** Not in this space, or not readable */
    public const string REASON_NOT_FOUND = 'NOT_FOUND';

    /** Move or trash of a node that is in the trash */
    public const string REASON_TRASHED = 'TRASHED';

    /** Restore or purge of a node that is not in the trash */
    public const string REASON_NOT_TRASHED = 'NOT_TRASHED';

    /** Restore or purge of a node that went to the trash with its folder: restore or purge the folder */
    public const string REASON_TRASHED_WITH_FOLDER = 'TRASHED_WITH_FOLDER';

    /** A folder moved into itself or one of its own folders */
    public const string REASON_INTO_ITSELF = 'INTO_ITSELF';

    /** The name exists in the target folder */
    public const string REASON_NAME_TAKEN = 'NAME_TAKEN';

    /** The root folder of a space is never moved, renamed, trashed or purged */
    public const string REASON_ROOT_FOLDER = 'ROOT_FOLDER';

    /** Held by a transfer between spaces until it is finalized */
    public const string REASON_LOCKED = 'LOCKED';

    /** Purge of a trashed folder that still holds a live node (moved in after the trash) */
    public const string REASON_HOLDS_LIVE_NODE = 'HOLDS_LIVE_NODE';

    /** Not released yet: upload or malware scan running */
    public const string REASON_NOT_RELEASED = 'NOT_RELEASED';

    /** Blocked: the malware scan found something, or the type rules refused it */
    public const string REASON_BLOCKED = 'BLOCKED';

    /** Its content is not available (failed, being purged, object missing) */
    public const string REASON_CONTENT_MISSING = 'CONTENT_MISSING';

    /** The target space has no room for it */
    public const string REASON_QUOTA_EXCEEDED = 'QUOTA_EXCEEDED';

    /** Larger than the largest file the target space takes */
    public const string REASON_TOO_LARGE = 'TOO_LARGE';

    /** The target's type rules refuse its name or type */
    public const string REASON_TYPE_POLICY = 'TYPE_POLICY';

    /** More files than one action takes */
    public const string REASON_TOO_MANY = 'TOO_MANY';

    /** A new or changed name holds a control, text-direction or invisible character (docs/api.md 4.14) */
    public const string REASON_NAME_UNSAFE_CHARACTERS = 'NAME_UNSAFE_CHARACTERS';

    /** Any other refusal (an invalid name, a target that is no folder, a write that failed) */
    public const string REASON_INVALID = 'INVALID';

    /** @var string|null One of the REASON_* codes */
    public ?string $reasonCode = null;

    /**
     * Adds a skip with its code to the skips of a bulk result, a transfer or its preview (instead of `addSkip()`, which
     * knows no code)
     */
    public static function addTo(DriveNodeBulkSkips $driveNodeBulkSkips, int $driveNodeId, string $reasonCode, string $reason): void
    {
        $driveNodeBulkSkip = new static();
        $driveNodeBulkSkip->driveNodeId = $driveNodeId;
        $driveNodeBulkSkip->reasonCode = $reasonCode;
        $driveNodeBulkSkip->reason = $reason;
        $driveNodeBulkSkips->add($driveNodeBulkSkip);
    }
}
