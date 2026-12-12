<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The credentials of one host deployment of a tenant */
#[Exclude]
class DriveTenantCredentials
{
    /** @var DriveTenantCredential[] */
    protected array $credentials = [];

    public function add(DriveTenantCredential $driveTenantCredential): void
    {
        $this->credentials[] = $driveTenantCredential;
    }

    /** @return DriveTenantCredential[] */
    public function getElements(): array
    {
        return $this->credentials;
    }

    /** A copy without the credentials of the given hashes (a conflict between entries drops the hash from both) */
    public function withoutHashes(array $sha256Hashes): static
    {
        $driveTenantCredentials = new static();
        foreach ($this->credentials as $driveTenantCredential) {
            if (!in_array($driveTenantCredential->sha256, $sha256Hashes, true)) {
                $driveTenantCredentials->add($driveTenantCredential);
            }
        }
        return $driveTenantCredentials;
    }
}
