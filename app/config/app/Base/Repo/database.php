<?php

declare(strict_types=1);

/**
 * The service's database holds the drive's tables, the Messenger table and Core's worker monitoring tables
 * (`Worker*`, written only with `Common.Workers` `enabled`). Everything else the generator would create is left out of
 * its schema diff, its SQL create and its copy to PostgreSQL (a write through their repositories is refused). The list
 * names entity classes, never table names (Core 3.53.0, EntityModelGeneratorService::getExcludedSqlTableNames()).
 * Modules ship no Base/Repo/database.php: this file belongs to the kernel the image is built from. Guarded by
 * tests/Kernel/ExcludedTablesTest.php.
 *
 * - The mirror tables of connected drives stay with the application (docs/api.md 3.2), and so do the client's host
 *   tables: the outbox of drive calls and the feed consumer cursors.
 * - Roles and login tokens: callers are host deployments with a credential (CLOUDDRIVE_SERVER_CREDENTIALS), people are
 *   only principal keys inside the signed context; no login, no role.
 * - Accounts: a space's owner is the opaque `ownerPrincipalKey`; the service knows no account.
 * - Crons: the service runs no cron runner; its periodic work is the `drive-maintain` loop of config/system/workers.yaml.
 * - Issues: the issues registry (log query, alerts) runs in the application or the platform; the service only
 *   logs to the `issues` channel (stdout).
 * - Encryption scopes: the service encrypts nothing with Core's Encrypt.
 * - Cache scope invalidations: no drive entity declares `#[EntityCache(cacheScopes: …)]`.
 */
return [
    'excludedTables' => [
        \DDD\Domain\CloudDrive\Entities\External\DriveExternalSpace::class,
        \DDD\Domain\CloudDrive\Entities\External\DriveExternalItem::class,
        \DDD\Domain\CloudDrive\Entities\External\DriveExternalRendition::class,
        \DDD\Domain\CloudDrive\Entities\Outbox\DriveOutboxEntry::class,
        \DDD\Domain\CloudDrive\Entities\Feed\DriveFeedConsumerCursor::class,
        \DDD\Domain\Common\Entities\Accounts\Account::class,
        \DDD\Domain\Common\Entities\Accounts\LoginTokens\LoginToken::class,
        \DDD\Domain\Common\Entities\Roles\Role::class,
        \DDD\Domain\Common\Entities\Crons\Cron::class,
        \DDD\Domain\Common\Entities\Crons\CronExecution::class,
        \DDD\Domain\Common\Entities\Issues\Issue::class,
        \DDD\Domain\Common\Entities\Issues\IssueGroup::class,
        \DDD\Domain\Common\Entities\Issues\IssuesJobState::class,
        \DDD\Domain\Common\Entities\Encryption\EncryptionScope::class,
        \DDD\Domain\Common\Entities\Encryption\EncryptionScopePassword::class,
        \DDD\Domain\Common\Entities\CacheScopes\Invalidations\CacheScopeInvalidation::class,
    ],
];
