<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallContext;
use DDD\Domain\CloudDrive\Entities\Server\Contexts\DriveCallContexts;
use DDD\Domain\CloudDrive\Repo\DB\Server\Contexts\DBDriveCallContextModel;

/**
 * Registered call contexts (docs/api.md 1.3, A1): a context whose header would reach 6 KiB is posted once and sent as
 * `X-Drive-Context-Id`. Stored in the database (shared by every replica), bound to the SHA-256 of the JWS, valid until
 * the JWS's `exp`. A second registration of the same JWS answers the same id. Expired rows go with the maintenance.
 *
 * @method DriveCallContext find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DriveCallContexts findAll(?int $offset = null, $limit = null, bool $useEntityRegistryCache = true)
 */
class DriveCallContextsService extends EntitiesService
{
    public const string DEFAULT_ENTITY_CLASS = DriveCallContext::class;

    /**
     * Stores the JWS (verified by the caller) and answers its id; the same JWS answers the same id.
     */
    public function registerContext(string $jws, int $expiresAt): string
    {
        $jwsSha256 = hash('sha256', $jws);
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveCallContextModel::getTableName();
        $contextId = 'ctx_' . bin2hex(random_bytes(16));
        $storedContextId = $connection->fetchOne(
            'INSERT INTO "' . $tableName . '" ("contextId", "jwsSha256", "jws", "expiresAt", "created", "updated") VALUES (?, ?, ?, TO_TIMESTAMP(?), NOW(), NOW())
             ON CONFLICT ("jwsSha256") DO UPDATE SET "updated" = NOW() RETURNING "contextId"',
            [$contextId, $jwsSha256, $jws, $expiresAt]
        );
        return (string)$storedContextId;
    }

    /** The JWS of a registered, unexpired context; null for an unknown or expired id */
    public function findJwsOfContextId(string $contextId): ?string
    {
        if (preg_match('/^ctx_[0-9a-f]{32}$/', $contextId) !== 1) {
            return null;
        }
        $jws = EntityManagerFactory::getInstance()->getConnection()->fetchOne(
            'SELECT "jws" FROM "' . DBDriveCallContextModel::getTableName() . '" WHERE "contextId" = ? AND "expiresAt" > NOW()',
            [$contextId]
        );
        return is_string($jws) ? $jws : null;
    }

    /** Deletes expired registrations; answers how many */
    public function deleteExpiredContexts(): int
    {
        return (int)EntityManagerFactory::getInstance()->getConnection()->executeStatement(
            'DELETE FROM "' . DBDriveCallContextModel::getTableName() . '" WHERE "expiresAt" < NOW() - INTERVAL \'1 minute\''
        );
    }
}
