<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\Base\Services\EntitiesService;
use DDD\Domain\CloudDrive\Entities\Server\Spaces\DriveSpaceScopeKey;
use DDD\Domain\CloudDrive\Entities\Server\Spaces\DriveSpaceScopeKeys;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpaceScopeKeyModel;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;

/**
 * The scope keys of the spaces (docs/api.md 3.1): the keys a context's `scopeGrants` are matched against.
 * Written only by SYSTEM (K1, K3); read by the rights filter of {@see \DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace}
 * and answered to SYSTEM callers only.
 *
 * @method DriveSpaceScopeKey find(int|string|null $entityId, bool $useEntityRegistrCache = true)
 * @method DriveSpaceScopeKeys findAll(?int $offset = null, $limit = null, bool $useEntityRegistryCache = true)
 */
class DriveSpaceScopeKeysService extends EntitiesService
{
    public const string DEFAULT_ENTITY_CLASS = DriveSpaceScopeKey::class;

    /** @var int A space holds at most this many scope keys */
    public const int MAX_SCOPE_KEYS_PER_SPACE = 100;

    /** @var int A scope key is at most this long */
    public const int MAX_SCOPE_KEY_LENGTH = 191;

    /**
     * Replaces the scope keys of a space with `$scopeKeys` in the caller's transaction (or one of its own).
     *
     * @param string[] $scopeKeys
     * @return string[] the stored keys, sorted
     * @throws BadRequestException
     */
    public function replaceScopeKeys(int $driveSpaceId, array $scopeKeys): array
    {
        $scopeKeys = static::normalizeScopeKeys($scopeKeys);
        /** @var DriveTransactionsService $driveTransactionsService */
        $driveTransactionsService = DDDService::instance()->getService(DriveTransactionsService::class);
        $driveTransactionsService->runInCurrentOrNewTransaction(static::writeScopeKeys(...), $driveSpaceId, $scopeKeys);
        return $scopeKeys;
    }

    /**
     * {@see replaceScopeKeys()} inside a transaction
     *
     * @param string[] $scopeKeys
     */
    protected static function writeScopeKeys(int $driveSpaceId, array $scopeKeys): void
    {
        $connection = EntityManagerFactory::getInstance()->getConnection();
        $tableName = DBDriveSpaceScopeKeyModel::getTableName();
        $connection->executeStatement('DELETE FROM "' . $tableName . '" WHERE "driveSpaceId" = ?', [$driveSpaceId]);
        foreach ($scopeKeys as $scopeKey) {
            $connection->executeStatement(
                'INSERT INTO "' . $tableName . '" ("driveSpaceId", "scopeKey", "created", "updated") VALUES (?, ?, NOW(), NOW()) ON CONFLICT DO NOTHING',
                [$driveSpaceId, $scopeKey]
            );
        }
    }

    /**
     * @param int[] $driveSpaceIds
     * @return array<int, string[]> space id => its scope keys (sorted)
     */
    public function findScopeKeysOfSpaces(array $driveSpaceIds): array
    {
        $driveSpaceIds = array_values(array_unique(array_filter(array_map('intval', $driveSpaceIds))));
        if ($driveSpaceIds === []) {
            return [];
        }
        $rows = EntityManagerFactory::getInstance()->getConnection()->fetchAllAssociative(
            'SELECT "driveSpaceId", "scopeKey" FROM "' . DBDriveSpaceScopeKeyModel::getTableName() . '" WHERE "driveSpaceId" IN (' . implode(',', $driveSpaceIds) . ') ORDER BY "driveSpaceId", "scopeKey"'
        );
        $scopeKeysBySpaceId = [];
        foreach ($rows as $row) {
            $scopeKeysBySpaceId[(int)$row['driveSpaceId']][] = (string)$row['scopeKey'];
        }
        return $scopeKeysBySpaceId;
    }

    /**
     * Trimmed, unique, sorted; a key is 1-191 printable characters without whitespace and never a bare prefix pattern
     * (a stored key is exact; only a grant ends in `:*`).
     *
     * @param mixed[] $scopeKeys
     * @return string[]
     * @throws BadRequestException
     */
    public static function normalizeScopeKeys(array $scopeKeys): array
    {
        $normalizedScopeKeys = [];
        foreach ($scopeKeys as $scopeKey) {
            if (!is_string($scopeKey)) {
                throw new BadRequestException('A scope key is a string.');
            }
            $scopeKey = trim($scopeKey);
            if ($scopeKey === '' || strlen($scopeKey) > self::MAX_SCOPE_KEY_LENGTH || preg_match('/\s/', $scopeKey) === 1 || str_ends_with($scopeKey, '*')) {
                throw new BadRequestException(sprintf('The scope key "%s" is not valid (1-%d characters, no whitespace, no "*").', mb_substr($scopeKey, 0, 60), self::MAX_SCOPE_KEY_LENGTH));
            }
            $normalizedScopeKeys[$scopeKey] = $scopeKey;
        }
        if (count($normalizedScopeKeys) > self::MAX_SCOPE_KEYS_PER_SPACE) {
            throw new BadRequestException(sprintf('A space holds at most %d scope keys.', self::MAX_SCOPE_KEYS_PER_SPACE));
        }
        $normalizedScopeKeys = array_values($normalizedScopeKeys);
        sort($normalizedScopeKeys);
        return $normalizedScopeKeys;
    }
}
