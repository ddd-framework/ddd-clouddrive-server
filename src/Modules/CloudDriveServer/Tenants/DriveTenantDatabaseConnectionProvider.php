<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeConnectionProviderInterface;
use DDD\Domain\Base\Repo\DB\Doctrine\Scopes\DatabaseScopeConnectionValues;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Modules\CloudDriveServer\Exceptions\DriveTenantUnavailableException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Core's connection values of a tenant scope (`T_<ID>`, generation = the tenant generation): built from the tenant's
 * secret files, read again and verified against the generation's digests (I18). A scope that is no tenant scope
 * answers null (Core reads the environment as before; with `requireActiveScope` such an access is refused anyway).
 * A generation that is not the registry's current one is refused: an operation of an older generation only finishes
 * on the connection it already holds.
 */
#[Exclude]
class DriveTenantDatabaseConnectionProvider implements DatabaseScopeConnectionProviderInterface
{
    /** The connect timeout of a tenant database: a silent server fails the connect instead of holding a slot */
    public const int TENANT_CONNECT_TIMEOUT_SECONDS = 3;

    public const string DEFAULT_SERVER_VERSION = '18.0';

    public function getConnectionValues(string $scope, ?string $generation = null): ?DatabaseScopeConnectionValues
    {
        if (!str_starts_with($scope, DriveTenant::SCOPE_PREFIX)) {
            return null;
        }
        $driveTenant = static::findTenantOfScope($scope);
        if ($driveTenant === null || $generation === null || !hash_equals($driveTenant->generation, $generation)) {
            throw DriveTenantUnavailableException::forCaller();
        }
        $driveTenantSecretFiles = DriveTenantSecretFiles::readVerified($driveTenant->secretDirectory, $driveTenant->getSecretDigests());
        $databaseScopeConnectionValues = new DatabaseScopeConnectionValues();
        $databaseScopeConnectionValues->host = (string)$driveTenantSecretFiles->findValue('db/host');
        $databaseScopeConnectionValues->port = (int)$driveTenantSecretFiles->findValue('db/port');
        $databaseScopeConnectionValues->database = (string)$driveTenantSecretFiles->findValue('db/database');
        $databaseScopeConnectionValues->user = (string)$driveTenantSecretFiles->findValue('db/user');
        $databaseScopeConnectionValues->password = $driveTenantSecretFiles->findValue('db/password');
        $databaseScopeConnectionValues->directHost = $driveTenantSecretFiles->findValue('db/directHost');
        $databaseScopeConnectionValues->directPort = (int)$driveTenantSecretFiles->findValue('db/directPort');
        $databaseScopeConnectionValues->driver = 'pdo_pgsql';
        $databaseScopeConnectionValues->serverVersion = self::DEFAULT_SERVER_VERSION;
        $databaseScopeConnectionValues->connectTimeoutSeconds = self::TENANT_CONNECT_TIMEOUT_SECONDS;
        $databaseScopeConnectionValues->generation = $generation;
        return $databaseScopeConnectionValues;
    }

    /**
     * The enabled tenant of a scope; a disabled one only while it is the process's active tenant (an onboarding command
     * entered it: DriveTenantCommandSubscriber::DISABLED_TENANT_COMMANDS)
     */
    public static function findTenantOfScope(string $scope): ?DriveTenant
    {
        $activeTenantId = DriveTenantContextService::instance()->getActiveTenant()?->id;
        foreach (DriveTenantRegistryLoader::getCurrentRegistry()->tenants->getElements() as $driveTenant) {
            if (($driveTenant->isEnabled || $driveTenant->id === $activeTenantId) && $driveTenant->getScope() === $scope) {
                return $driveTenant;
            }
        }
        return null;
    }
}
