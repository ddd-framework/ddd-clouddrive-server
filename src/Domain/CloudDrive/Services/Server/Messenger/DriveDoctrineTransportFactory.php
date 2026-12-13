<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server\Messenger;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Modules\CloudDriveServer\Tenants\DriveTenantRegistryLoader;
use Doctrine\DBAL\DriverManager;
use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Infrastructure\Libs\Config;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The service's jobs travel in its own database (docs/api.md 4.1): `drive-doctrine://default?queue_name=<transport>`
 * builds Symfony's Doctrine transport on the DBAL connection of the DDD entity manager, so a job dispatched inside a
 * change commits or rolls back with it. Polling only (`use_notify` off: no LISTEN/NOTIFY, which PgBouncer in
 * transaction pooling does not carry); the table `messenger_messages` is created by `app:drive:schema:apply`
 * (`auto_setup` off: the application role creates no table at run time).
 *
 * Rows are written and read by {@see DriveQueueSerializer} only, whatever serializer the configuration passes.
 * Every fetch counts the row's deliveries ({@see DriveDoctrineConnection}); a job delivered more than
 * `CloudDrive.Server.settings.jobs.maxDeliveries` times goes to the failed queue ({@see DriveDoctrineTransport};
 * docs/operations.md › Poison messages).
 *
 * @implements TransportFactoryInterface<DriveDoctrineTransport>
 */
class DriveDoctrineTransportFactory implements TransportFactoryInterface
{
    public const string DSN_SCHEME = 'drive-doctrine://';

    public const string TABLE_NAME = 'messenger_messages';

    /** Multi-tenant: the host of the placeholder connection of a transport no tenant was entered for (never resolves) */
    public const string UNBOUND_HOST = 'unbound.invalid';

    /** The failure transport's queue (`failure_transport` of messenger.yaml) */
    public const string FAILED_QUEUE_NAME = 'drive_failed';

    /** Seconds after which a delivered row that was never acknowledged is due again (`redeliver_timeout`) */
    public const int DEFAULT_REDELIVER_TIMEOUT_SECONDS = 3600;

    /** Deliveries of one queue row before it goes to the failed queue, when the setting is missing */
    public const int DEFAULT_MAX_DELIVERIES = 5;

    /** The queues of the service's transports (app/config/symfony/default/packages/messenger.yaml), the failed one last */
    public const array QUEUE_NAMES = ['drive_ingest', 'drive_ingest_bulk', 'drive_render', 'drive_transfer', 'drive_derive', 'drive_index', self::FAILED_QUEUE_NAME];

    public function createTransport(#[\SensitiveParameter] string $dsn, array $options, SerializerInterface $serializer): TransportInterface
    {
        $driveDoctrineConnection = static::createConnection($dsn, $options);
        // always the queue serializer: Symfony decorates every transport serializer of the container with its own
        // SigningSerializer as soon as one handler of the application signs (kernel.secret); the drive's queue is
        // signed with its own key and never travels in another format (docs/operations.md › Job queue)
        return new DriveDoctrineTransport(
            $driveDoctrineConnection,
            $serializer instanceof DriveQueueSerializer ? $serializer : new DriveQueueSerializer(),
            static::findMaxDeliveries(),
            static::FAILED_QUEUE_NAME,
            (string)($options['transport_name'] ?? $driveDoctrineConnection->getQueueName())
        );
    }

    /**
     * `CloudDrive.Server.settings.jobs.maxDeliveries`: how often one queue row is handed to a worker before it goes to
     * the failed queue (default 5); 0 = never.
     */
    public static function findMaxDeliveries(): int
    {
        $maxDeliveries = DriveServerSettings::get('settings.jobs.maxDeliveries');
        return is_numeric($maxDeliveries) ? max(0, (int)$maxDeliveries) : static::DEFAULT_MAX_DELIVERIES;
    }

    public function supports(#[\SensitiveParameter] string $dsn, array $options): bool
    {
        return str_starts_with($dsn, self::DSN_SCHEME);
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function createConnection(string $dsn, array $options = []): DriveDoctrineConnection
    {
        $query = [];
        parse_str((string)parse_url($dsn, PHP_URL_QUERY), $query);
        $queueName = (string)($options['queue_name'] ?? $query['queue_name'] ?? 'default');
        if ($queueName === '' || preg_match('/^[a-z0-9_]{1,64}$/', $queueName) !== 1) {
            throw new InvalidArgumentException('The drive transport needs a queue_name of [a-z0-9_].');
        }
        return new DriveDoctrineConnection([
            'table_name' => self::TABLE_NAME,
            'queue_name' => $queueName,
            'redeliver_timeout' => (int)($options['redeliver_timeout'] ?? $query['redeliver_timeout'] ?? self::DEFAULT_REDELIVER_TIMEOUT_SECONDS),
            'auto_setup' => false,
        ], DriveTenantRegistryLoader::isMultiTenantMode() && DriveTenantContextService::instance()->getActiveTenant() === null
            // multi-tenant: no connection before a tenant is entered (the transport binds the tenant's at every use);
            // a placeholder that cannot connect anywhere, so a use without a tenant fails. A command run for one tenant
            // (`--tenant`: schema:apply, retry-failed, discard-failed) gets that tenant's connection.
            ? DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => self::UNBOUND_HOST])
            : EntityManagerFactory::getInstance()->getConnection());
    }
}
