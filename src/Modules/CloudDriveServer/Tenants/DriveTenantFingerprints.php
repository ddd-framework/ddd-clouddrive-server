<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * HMAC fingerprints under the platform's fingerprint key (`fingerprint-key` of the platform secret directory): of what
 * a tenant's secrets point at (database `host|port|name`, bucket `endpoint|region|bucket`, normalised) and of
 * credentials that must never be in force again (`retiredCredentialFingerprints`). `app:drive:tenant:fingerprint`
 * prints them from the mounted secrets; no fingerprint reveals the value it was made of.
 */
#[Exclude]
class DriveTenantFingerprints
{
    public const string PREFIX = 'hmac:';

    public const string FINGERPRINT_KEY_FILE = 'fingerprint-key';

    public const int MIN_FINGERPRINT_KEY_BYTES = 16;

    public static function buildDatabaseFingerprint(string $fingerprintKey, string $host, string $port, string $database): string
    {
        return static::buildFingerprint($fingerprintKey, 'database|' . strtolower(trim($host)) . '|' . (int)trim($port) . '|' . trim($database));
    }

    public static function buildBucketFingerprint(string $fingerprintKey, string $endpoint, string $region, string $bucket): string
    {
        return static::buildFingerprint($fingerprintKey, 'bucket|' . strtolower(rtrim(trim($endpoint), '/')) . '|' . strtolower(trim($region)) . '|' . trim($bucket));
    }

    public static function buildCredentialFingerprint(string $fingerprintKey, string $credential): string
    {
        return static::buildFingerprint($fingerprintKey, 'credential|' . $credential);
    }

    public static function buildFingerprint(string $fingerprintKey, string $identity): string
    {
        return self::PREFIX . hash_hmac('sha256', $identity, $fingerprintKey);
    }

    /** The database fingerprint of a tenant's secret files; null when a file is missing */
    public static function buildDatabaseFingerprintOfSecretFiles(string $fingerprintKey, DriveTenantSecretFiles $driveTenantSecretFiles): ?string
    {
        $host = $driveTenantSecretFiles->findValue('db/host');
        $port = $driveTenantSecretFiles->findValue('db/port');
        $database = $driveTenantSecretFiles->findValue('db/database');
        return $host === null || $port === null || $database === null ? null : static::buildDatabaseFingerprint($fingerprintKey, $host, $port, $database);
    }

    /** The bucket fingerprint of a tenant's secret files; null when a file is missing */
    public static function buildBucketFingerprintOfSecretFiles(string $fingerprintKey, DriveTenantSecretFiles $driveTenantSecretFiles): ?string
    {
        $endpoint = $driveTenantSecretFiles->findValue('storage/url');
        $bucket = $driveTenantSecretFiles->findValue('storage/bucket');
        return $endpoint === null || $bucket === null ? null : static::buildBucketFingerprint($fingerprintKey, $endpoint, $driveTenantSecretFiles->findValue('storage/region') ?? '', $bucket);
    }
}
