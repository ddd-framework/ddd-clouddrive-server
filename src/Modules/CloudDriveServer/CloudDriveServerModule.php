<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer;

use DDD\Infrastructure\Modules\DDDModule;

/**
 * The drive service (docs/api.md): the drive's tables in its own PostgreSQL database, the bytes
 * in its own bucket, the JSON API under `/api/drive` for the hosts' `ddd-clouddrive` clients, the byte routes under
 * `/drive-content`, the probes `/healthz` and `/readyz`, the ingest, scan, rendition and transfer workers and the
 * maintenance (`app:drive:maintain`).
 *
 * The entity classes live once, in `mgamadeus/ddd-clouddrive`; this module derives each persisted one under
 * `Entities\Server\` with the database binding and maps the client's class to it in its
 * `config/services.yaml`. It never calls a host.
 */
class CloudDriveServerModule extends DDDModule
{
    /** @var string[] The only prefixes this package ships classes under */
    public const array OWNED_NAMESPACES = [
        'DDD\\Modules\\CloudDriveServer\\',
        'DDD\\Domain\\CloudDrive\\Entities\\Server\\',
        'DDD\\Domain\\CloudDrive\\Repo\\DB\\Server\\',
        'DDD\\Domain\\CloudDrive\\Services\\Server\\',
        'DDD\\Domain\\CloudDrive\\MessageHandlers\\',
        'DDD\\Presentation\\Api\\Server\\CloudDrive\\',
        'DDD\\Symfony\\Commands\\CloudDrive\\',
    ];

    public static function getSourcePath(): string
    {
        return __DIR__ . '/../..';
    }

    public static function getConfigPath(): ?string
    {
        return __DIR__ . '/../../../config/app';
    }

    public static function getPublicServiceNamespaces(): array
    {
        return [
            'DDD\\Domain\\CloudDrive\\Services\\Server\\',
            'DDD\\Presentation\\Api\\Server\\CloudDrive\\Security\\',
        ];
    }

    public static function getExcludePatterns(): array
    {
        return [...parent::getExcludePatterns(), 'Dtos', 'Kernel'];
    }

    public static function getOwnedNamespaces(): array
    {
        return self::OWNED_NAMESPACES;
    }

    public static function getControllerPaths(): array
    {
        return ['' => __DIR__ . '/../../Presentation/Api/Server/CloudDrive'];
    }
}
