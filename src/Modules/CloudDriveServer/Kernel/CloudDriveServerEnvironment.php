<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Kernel;

use Symfony\Component\Dotenv\Dotenv;

/**
 * The process environment of the service. The image gets every value from its deployment (docs/operations.md); a
 * local run may put them into the git-ignored `app/.env.local`. The process environment always wins, whatever
 * `variables_order` says. Only values
 * that are no secret have a default here.
 */
class CloudDriveServerEnvironment
{
    /**
     * @var string[] Defaults of the platform values that are no secret. The settings (database driver, proxy mode,
     *     table prefix) are in the reference kernel's `app/config/app/Base/Database.php`.
     */
    public const array DEFAULT_VALUES = [
        'APP_ENV' => 'prod',
        'APP_DEBUG' => '0',
        'PLATFORM_DB_DEFAULT_SERVER_VERSION' => '18.0',
    ];

    public static function load(string $projectDirectory): void
    {
        // Core reads `$_ENV` only, which stays empty when php.ini's variables_order lacks `E` (php.ini-production, many
        // workspace images): the process environment is copied in, so the service runs the same under any php.ini
        foreach (getenv() as $variableName => $processValue) {
            if (!isset($_ENV[$variableName])) {
                $_ENV[$variableName] = $processValue;
            }
            if (!isset($_SERVER[$variableName])) {
                $_SERVER[$variableName] = $processValue;
            }
        }
        $localEnvironmentFile = $projectDirectory . '/.env.local';
        if (is_file($localEnvironmentFile)) {
            (new Dotenv())->usePutenv(false)->load($localEnvironmentFile);
        }
        foreach (static::DEFAULT_VALUES as $variableName => $defaultValue) {
            $processValue = getenv($variableName);
            $value = $_ENV[$variableName] ?? ($processValue !== false ? $processValue : $defaultValue);
            $_SERVER[$variableName] = $_ENV[$variableName] = $value;
        }
    }
}
