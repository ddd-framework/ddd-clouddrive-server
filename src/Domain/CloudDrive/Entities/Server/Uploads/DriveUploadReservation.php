<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Uploads;

use DDD\Domain\CloudDrive\Entities\Uploads\DriveUploadReservation as ClientDriveUploadReservation;
use DDD\Infrastructure\Base\DateTime\DateTime;

/**
 * {@see ClientDriveUploadReservation} of the service (docs/api.md 3.1, F1; pending client change): no presigned store
 * requests (`uploadRequest`, `partRequests` stay null); the bytes go to the service's byte routes with the upload token
 * in `X-Drive-Token`: `uploadUrl` (F3, one PUT) or `partUploadUrlPrefix` + `/<partNumber>` (F4).
 */
class DriveUploadReservation extends ClientDriveUploadReservation
{
    /** @var string|null `/drive-content/uploads/content` for a single PUT */
    public ?string $uploadUrl = null;

    /** @var string|null `/drive-content/uploads/parts` for a multipart upload; a part goes to `<prefix>/<partNumber>` */
    public ?string $partUploadUrlPrefix = null;

    /** @var string|null The upload token, sent as `X-Drive-Token` (never in the URL) */
    public ?string $uploadToken = null;

    public ?DateTime $uploadUrlExpiresAt = null;
}
