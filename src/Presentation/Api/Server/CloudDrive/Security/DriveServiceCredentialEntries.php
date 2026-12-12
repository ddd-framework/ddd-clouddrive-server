<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive\Security;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The entries of `CLOUDDRIVE_SERVER_API_KEYS` */
#[Exclude]
class DriveServiceCredentialEntries
{
    /** @var DriveServiceCredentialEntry[] */
    protected array $entries = [];

    public function add(DriveServiceCredentialEntry $driveServiceCredentialEntry): void
    {
        $this->entries[] = $driveServiceCredentialEntry;
    }

    /** @return DriveServiceCredentialEntry[] */
    public function getElements(): array
    {
        return $this->entries;
    }
}
