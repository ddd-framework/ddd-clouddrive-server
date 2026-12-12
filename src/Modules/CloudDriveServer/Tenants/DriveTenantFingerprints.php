<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use DDD\Infrastructure\ObjectStorage\ObjectStorageSettings;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * HMAC fingerprints under the platform's fingerprint key (`fingerprint-key` of the platform secret directory): of what
 * a tenant's secrets point at (database `host|port|name` through the pooler and on the direct host, bucket
 * `endpoint|region|bucket`, normalised, and `|prefix` when the tenant has a key prefix, so a tenant without one keeps
 * its fingerprint) and of
 * credentials that must never be in force again (`retiredCredentialFingerprints`). `app:drive:tenants:fingerprint`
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

    /** The fingerprint of the database on the direct (non-pooled) host: schema applies and named locks connect there */
    public static function buildDirectDatabaseFingerprint(string $fingerprintKey, string $directHost, string $directPort, string $database): string
    {
        return static::buildFingerprint($fingerprintKey, 'directDatabase|' . strtolower(trim($directHost)) . '|' . (int)trim($directPort) . '|' . trim($database));
    }

    /**
     * The fingerprint of the bucket the client is built for: the same defaults as the client (an empty region is
     * {@see ObjectStorageSettings::DEFAULT_REGION}), the endpoint normalised (scheme and host lower case, the default
     * port of the scheme and trailing slashes dropped), so two spellings of one bucket get one fingerprint. A key prefix
     * ({@see DriveTenantStoragePrefix}, normalised) is part of it: changing it is changing the store.
     */
    public static function buildBucketFingerprint(string $fingerprintKey, string $endpoint, string $region, string $bucket, string $storagePrefix = ''): string
    {
        $normalizedRegion = strtolower(trim($region));
        $normalizedStoragePrefix = DriveTenantStoragePrefix::normalize($storagePrefix);
        return static::buildFingerprint($fingerprintKey, 'bucket|' . static::normalizeEndpoint($endpoint) . '|'
            . ($normalizedRegion === '' ? ObjectStorageSettings::DEFAULT_REGION : $normalizedRegion) . '|' . trim($bucket)
            . ($normalizedStoragePrefix !== '' ? '|' . $normalizedStoragePrefix : ''));
    }

    /** `scheme://host[:port]/path` with scheme and host in lower case, no default port, no trailing slash */
    public static function normalizeEndpoint(string $endpoint): string
    {
        $trimmedEndpoint = trim($endpoint);
        $endpointParts = parse_url($trimmedEndpoint);
        if (!is_array($endpointParts) || !isset($endpointParts['host'])) {
            return strtolower(rtrim($trimmedEndpoint, '/'));
        }
        $scheme = strtolower($endpointParts['scheme'] ?? 'https');
        $port = $endpointParts['port'] ?? null;
        if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
            $port = null;
        }
        return $scheme . '://' . strtolower($endpointParts['host']) . ($port !== null ? ':' . $port : '') . rtrim($endpointParts['path'] ?? '', '/');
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

    /** The direct database fingerprint of a tenant's secret files (`db/directHost`, `db/directPort`); null when a file is missing */
    public static function buildDirectDatabaseFingerprintOfSecretFiles(string $fingerprintKey, DriveTenantSecretFiles $driveTenantSecretFiles): ?string
    {
        $directHost = $driveTenantSecretFiles->findValue('db/directHost');
        $directPort = $driveTenantSecretFiles->findValue('db/directPort');
        $database = $driveTenantSecretFiles->findValue('db/database');
        return $directHost === null || $directPort === null || $database === null ? null : static::buildDirectDatabaseFingerprint($fingerprintKey, $directHost, $directPort, $database);
    }

    /**
     * The bucket fingerprint of a tenant's secret files, the key prefix included (the entry's
     * `resourceFingerprints.bucket`); with `$isPrefixIncluded` false the bucket alone (no two entries may share a
     * bucket, whatever their prefixes). Null when a file is missing or the prefix is refused.
     */
    public static function buildBucketFingerprintOfSecretFiles(string $fingerprintKey, DriveTenantSecretFiles $driveTenantSecretFiles, bool $isPrefixIncluded = true): ?string
    {
        $endpoint = $driveTenantSecretFiles->findValue('storage/url');
        $bucket = $driveTenantSecretFiles->findValue('storage/bucket');
        $storagePrefix = $isPrefixIncluded ? (string)$driveTenantSecretFiles->findValue(DriveTenantStoragePrefix::SECRET_FILE_NAME) : '';
        if ($endpoint === null || $bucket === null || DriveTenantStoragePrefix::findProblem($storagePrefix) !== null) {
            return null;
        }
        return static::buildBucketFingerprint($fingerprintKey, $endpoint, $driveTenantSecretFiles->findValue('storage/region') ?? '', $bucket, $storagePrefix);
    }
}
