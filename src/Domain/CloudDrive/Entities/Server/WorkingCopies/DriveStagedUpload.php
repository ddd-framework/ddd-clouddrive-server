<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\WorkingCopies;

use DDD\Domain\CloudDrive\Entities\Uploads\DriveStagedBlobUpload;
use DDD\Domain\CloudDrive\Entities\WorkingCopies\DriveStagedUpload as ClientDriveStagedUpload;

/**
 * {@see ClientDriveStagedUpload} of the service (docs/api.md I8, 3.1): `stagedBlob` carries the I16/I17/I18 URLs and
 * the working-copy token of its blob.
 */
class DriveStagedUpload extends ClientDriveStagedUpload
{
    public ?DriveStagedBlobUpload $stagedBlob = null;
}
