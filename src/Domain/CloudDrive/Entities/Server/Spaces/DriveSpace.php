<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\Spaces;

use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use DDD\Domain\CloudDrive\Entities\Server\DriveServerEntityTrait;
use DDD\Infrastructure\Services\DDDService;
use DDD\Domain\CloudDrive\Services\Server\DriveSpaceScopeKeysService;
use DDD\Domain\CloudDrive\Services\Server\DriveCallContextService;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoad;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Repo\DB\Database\DatabaseColumn;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace as ClientDriveSpace;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Traits\Serializer\Attributes\HideProperty;
use DDD\Presentation\Base\OpenApi\Attributes\Ignore;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * The server's binding of {@see ClientDriveSpace} to its database: every class attribute of the
 * client class is repeated here (PHP does not inherit attributes), only `LazyLoadRepo` differs. The container maps the
 * client class to this one (`config/services.yaml`), so `DriveSpace::newInstance()`, sets and relations give this class;
 * server code never uses `new`.
 * Until the client carries them (pending client change, ServerEntityParityTest::PENDING_CLIENT_ATTRIBUTES), this class adds
 * the class attributes after the client's and the properties below.
 */
#[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE, indexColumns: ['spaceKey'])]
#[LazyLoadRepo(LazyLoadRepo::DB, DBDriveSpace::class)]
class DriveSpace extends ClientDriveSpace
{
    use DriveServerEntityTrait;

    /** @var string|null The host-given unique key the space is found or created by (`agentSpace:7`, `world:45:files`; E10) */
    #[Length(max: 191)]
    public ?string $spaceKey = null;

    /** @var string|null Optional owner as an opaque principal key (`account:123`); decides no right */
    #[Length(max: 191)]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    public ?string $ownerPrincipalKey = null;

    /** @var int The space's change sequence: the last `spaceSeq` given to one of its change events (docs/api.md 3.4) */
    #[NotNull]
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_NONE)]
    #[DatabaseColumn(sqlType: DatabaseColumn::SQL_TYPE_BIGINT)]
    public ?int $changeSeq = 0;

    /**
     * @var string[]|null The scope keys of the space (table DriveSpaceScopeKeys); set only in answers to SYSTEM (a
     * USER answer leaves it uninitialized, so it is never serialized). No column: loaded by {@see loadScopeKeys()}.
     */
    #[LazyLoad(LazyLoadRepo::CLASS_METHOD, 'loadScopeKeys')]
    public ?array $scopeKeys;

    #[DatabaseColumn(ignoreProperty: true)]
    #[HideProperty]
    #[Ignore]
    public ?string $scratchKey = null;

    /** One setting of the space's kind, read from the service's `CloudDrive.Server.spaceKinds` */
    /** The space's largest file, capped by the deployment's `limits.maxFileBytes` in multi-tenant mode */
    public function getEffectiveMaxFileSizeBytes(): int
    {
        $maxFileSizeBytes = parent::getEffectiveMaxFileSizeBytes();
        $tenantMaxFileBytes = DriveTenantContextService::instance()->getActiveTenantIfMultiTenant()?->limits->maxFileBytes;
        return $tenantMaxFileBytes === null ? $maxFileSizeBytes : min($maxFileSizeBytes, $tenantMaxFileBytes);
    }

    public function getSpaceKindSetting(string $settingName, mixed $defaultValue = null): mixed
    {
        $spaceKinds = DriveServerSettings::get('spaceKinds');
        $spaceKinds = is_array($spaceKinds) ? $spaceKinds : [];
        return $spaceKinds[$this->spaceKind ?? self::DEFAULT_SPACE_KIND][$settingName]
            ?? $spaceKinds[self::DEFAULT_SPACE_KIND][$settingName]
            ?? $defaultValue;
    }

    /** The scope keys of this space for a SYSTEM caller; null for anyone else (USER answers never carry them) */
    public function loadScopeKeys(): ?array
    {
        if (!isset($this->id) || !DriveCallContextService::instance()->isSystem()) {
            return null;
        }
        /** @var DriveSpaceScopeKeysService $driveSpaceScopeKeysService */
        $driveSpaceScopeKeysService = DDDService::instance()->getService(DriveSpaceScopeKeysService::class);
        return $driveSpaceScopeKeysService->findScopeKeysOfSpaces([(int)$this->id])[(int)$this->id] ?? [];
    }
}
