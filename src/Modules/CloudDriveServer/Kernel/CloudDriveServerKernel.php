<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Kernel;

use DDD\Modules\CloudDriveServer\CloudDriveServerModule;
use DDD\Modules\CloudDrive\CloudDriveModule;
use DDD\Symfony\Kernels\DDDKernel;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * The reference kernel of the drive service: the framework (`mgamadeus/ddd`), the client module (`ddd-clouddrive`, it
 * holds the entity classes) and the server module. Its project directory is `app/` of this package: the image is
 * built from it (`Dockerfile`), the package's test suite boots the same kernel in the `test` environment.
 *
 * The modules are registered through {@see getAdditionalModuleClasses()}: the package's own vendor never lists the
 * package itself. The framework's own services are registered by `app/config/symfony/default/services.yaml` from the
 * framework source directory, passed as {@see self::FRAMEWORK_SOURCE_DIRECTORY_PARAMETER}.
 */
class CloudDriveServerKernel extends DDDKernel
{
    /** @var string Kernel parameter: the `src` directory of `mgamadeus/ddd`, wherever the autoloader found it */
    public const string FRAMEWORK_SOURCE_DIRECTORY_PARAMETER = 'clouddrive_server.framework_source_dir';

    public function __construct(string $environment, bool $debug, ?string $projectDirectory = null)
    {
        parent::__construct($environment, $debug);
        $this->projectDir = $projectDirectory ?? static::getReferenceProjectDirectory();
    }

    /** @return string `app/` of this package */
    public static function getReferenceProjectDirectory(): string
    {
        return dirname(__DIR__, 4) . '/app';
    }

    /** @return string[] the client module (entity classes) and the server module, in dependency order */
    public function getAdditionalModuleClasses(): array
    {
        return [CloudDriveModule::class, CloudDriveServerModule::class];
    }

    /** @return array<string, mixed> */
    protected function getKernelParameters(): array
    {
        $kernelParameters = parent::getKernelParameters();
        $kernelParameters[self::FRAMEWORK_SOURCE_DIRECTORY_PARAMETER] = static::getFrameworkSourceDirectory();
        return $kernelParameters;
    }

    /** @return string The `src` directory of `mgamadeus/ddd` */
    public static function getFrameworkSourceDirectory(): string
    {
        return dirname((string)(new ReflectionClass(DDDKernel::class))->getFileName(), 3);
    }

    /** The kernel's configuration, then the package's container map (`config/services.yaml`) */
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->import(static::getPackageDirectory() . '/config/services.yaml');
    }

    /** @return string The root of this package */
    public static function getPackageDirectory(): string
    {
        return dirname(__DIR__, 4);
    }
}
