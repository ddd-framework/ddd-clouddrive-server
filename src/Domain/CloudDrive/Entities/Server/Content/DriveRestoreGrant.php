<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Content;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * I14: the restore read of a blob into a working copy (docs/api.md 3.1, new type; pending client change): the I19 path
 * and the working-copy token the runner sends as `X-Drive-Token`.
 */
class DriveRestoreGrant extends ValueObject
{
    public int $driveBlobId = 0;

    public string $fileName = '';

    public ?int $sizeBytes = null;

    public ?string $contentType = null;

    public ?string $sha256 = null;

    /** @var string `/drive-content/workingCopies/blobs/<id>` (I19) */
    public string $url = '';

    /** @var string Sent as `X-Drive-Token`, never in the URL */
    public string $workingCopyToken = '';

    public ?DateTime $expiresAt = null;

    /** One grant per blob (I14B answers each blob once) */
    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic((string)$this->driveBlobId);
    }
}
