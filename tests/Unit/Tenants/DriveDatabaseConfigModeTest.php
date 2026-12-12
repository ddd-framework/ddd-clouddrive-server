<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\Tenants;

use DDD\Modules\CloudDriveServer\Kernel\CloudDriveServerKernel;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use PHPUnit\Framework\TestCase;

/**
 * The image's `Base/Database.php` switches `requireActiveScope` with the mode: on with a tenant file, off without one
 * (a multi-tenant deployment mounts no database file of its own).
 */
class DriveDatabaseConfigModeTest extends TestCase
{
    protected ?string $previousTenantsFile = null;

    protected function setUp(): void
    {
        parent::setUp();
        $previousTenantsFile = getenv(DriveTenantRegistryLoader::TENANTS_FILE_ENV_NAME);
        $this->previousTenantsFile = is_string($previousTenantsFile) ? $previousTenantsFile : null;
    }

    protected function tearDown(): void
    {
        $this->setTenantsFile($this->previousTenantsFile);
        parent::tearDown();
    }

    public function testTheScopeRequirementFollowsTheTenantFile(): void
    {
        $this->setTenantsFile(null);
        $this->assertFalse($this->readImageDatabaseSettings()['requireActiveScope'], 'single-tenant: unchanged');
        $this->setTenantsFile('/var/run/clouddrive-tenants/tenants.yaml');
        $this->assertTrue($this->readImageDatabaseSettings()['requireActiveScope'], 'multi-tenant: every access inside a tenant');
    }

    /** @return array<string, mixed> */
    protected function readImageDatabaseSettings(): array
    {
        return require CloudDriveServerKernel::getReferenceProjectDirectory() . '/config/app/Base/Database.php';
    }

    protected function setTenantsFile(?string $path): void
    {
        $name = DriveTenantRegistryLoader::TENANTS_FILE_ENV_NAME;
        if ($path === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
            return;
        }
        putenv($name . '=' . $path);
        $_ENV[$name] = $_SERVER[$name] = $path;
    }
}
