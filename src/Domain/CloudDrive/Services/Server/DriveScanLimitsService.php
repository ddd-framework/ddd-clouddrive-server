<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpaceModel;
use DDD\Infrastructure\Services\Service;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;
use Throwable;

/**
 * The largest file the drive accepts, which is the size the malware scan must check: a file a space takes is scanned,
 * never locked for its size. The scanner's limits follow it unless the settings name lower ones
 * ({@see ClamdDriveMalwareScannerService::findMaxScannableFileBytes()}).
 *
 * The largest accepted file is the largest `maxFileSizeBytes` of the space kinds (`CloudDrive.Server.spaceKinds`, the
 * tenant's overrides applied; a kind without one takes `default`, else {@see DEFAULT_MAX_FILE_SIZE_BYTES}) and of the
 * spaces' own values, capped by the active tenant's `limits.maxFileBytes` in multi-tenant mode (the same cap as
 * {@see \DDD\Domain\CloudDrive\Entities\Server\Spaces\DriveSpace::getEffectiveMaxFileSizeBytes()}). Read on every call,
 * no process state: one `MAX()` over the spaces table, skipped when it fails (the kinds still count).
 */
class DriveScanLimitsService extends Service
{
    /** @var int A space kind's largest file when the settings name none (the client's default) */
    public const int DEFAULT_MAX_FILE_SIZE_BYTES = 250 * 1024 * 1024;

    /**
     * The largest file any space of the active deployment (or tenant) accepts, in bytes.
     */
    public function findLargestAcceptedFileBytes(): int
    {
        $largestAcceptedFileBytes = max($this->findLargestSpaceKindMaxFileSizeBytes(), $this->findLargestSpaceOwnMaxFileSizeBytes() ?? 0);
        $tenantMaxFileBytes = DriveTenantContextService::instance()->getActiveTenantIfMultiTenant()?->limits->maxFileBytes;
        return $tenantMaxFileBytes === null ? $largestAcceptedFileBytes : min($largestAcceptedFileBytes, $tenantMaxFileBytes);
    }

    /** The largest `maxFileSizeBytes` over the space kinds; a kind without one counts with `default`'s */
    public function findLargestSpaceKindMaxFileSizeBytes(): int
    {
        $spaceKinds = DriveServerSettings::get('spaceKinds');
        $spaceKinds = is_array($spaceKinds) ? $spaceKinds : [];
        $defaultMaxFileSizeBytes = static::readMaxFileSizeBytes($spaceKinds['default'] ?? null) ?? static::DEFAULT_MAX_FILE_SIZE_BYTES;
        $largestMaxFileSizeBytes = $defaultMaxFileSizeBytes;
        foreach ($spaceKinds as $spaceKindSettings) {
            $largestMaxFileSizeBytes = max($largestMaxFileSizeBytes, static::readMaxFileSizeBytes($spaceKindSettings) ?? $defaultMaxFileSizeBytes);
        }
        return $largestMaxFileSizeBytes;
    }

    /**
     * The largest own `maxFileSizeBytes` of a space (a space's limit set by its owner or the host); null when no space
     * sets one, outside a tenant in multi-tenant mode, or when the table cannot be read (no schema yet, no database).
     */
    public function findLargestSpaceOwnMaxFileSizeBytes(): ?int
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        if ($driveTenantContextService->isMultiTenantMode() && $driveTenantContextService->getActiveTenant() === null) {
            // a platform process outside a tenant has no spaces table to read
            return null;
        }
        try {
            $largestOwnMaxFileSizeBytes = EntityManagerFactory::getInstance()->getConnection()->fetchOne(
                'SELECT MAX("maxFileSizeBytes") FROM "' . DBDriveSpaceModel::getTableName() . '"'
            );
        } catch (Throwable) {
            return null;
        }
        return is_numeric($largestOwnMaxFileSizeBytes) && (int)$largestOwnMaxFileSizeBytes > 0 ? (int)$largestOwnMaxFileSizeBytes : null;
    }

    /** A kind's `maxFileSizeBytes` as a positive number; null when the kind names none */
    protected static function readMaxFileSizeBytes(mixed $spaceKindSettings): ?int
    {
        $maxFileSizeBytes = is_array($spaceKindSettings) ? ($spaceKindSettings['maxFileSizeBytes'] ?? null) : null;
        return is_numeric($maxFileSizeBytes) && (int)$maxFileSizeBytes > 0 ? (int)$maxFileSizeBytes : null;
    }
}
