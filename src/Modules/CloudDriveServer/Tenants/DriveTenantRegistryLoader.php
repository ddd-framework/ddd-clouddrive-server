<?php

declare(strict_types=1);

namespace DDD\Modules\CloudDriveServer\Tenants;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Loads the tenant file (`CLOUDDRIVE_SERVER_TENANTS_FILE`, JSON or YAML; docs/operations.md › Tenants) into a
 * {@see DriveTenantRegistry}. Without that variable the service runs single-tenant and nothing here is read.
 *
 * Plain PHP: no kernel, no container, no settings — the gateway's `admit` pool runs it too.
 *
 * - **Per entry** (decision 5): every entry is checked on its own; an invalid one is skipped with a reason, the others
 *   are served. A strict schema (unknown fields skip the entry), the id rule, reserved and retired ids, credential
 *   hashes, context keys, shares, limits and the settings allowlist ({@see DriveTenantSettingsAllowlist}).
 * - **Secrets bound to the entry.** The secret directory is always `<secretsRoot>/<id>/` (no free path); its
 *   `tenant-id` file must equal the id; the database and bucket the secrets point at must match the entry's
 *   `resourceFingerprints` under the platform fingerprint key; a secret equal to one of the entry's
 *   `retiredCredentialFingerprints` skips it (`CREDENTIAL_RETIRED`). Any mismatch: `SECRET_BINDING_MISMATCH`.
 * - **Across entries.** A credential hash in two entries is dropped from both; a hostId in two entries leaves both; a
 *   duplicate id disables every entry with it; two entries on one database or bucket fingerprint are both skipped;
 *   per queue Σ reserved ≤ consumers − 1 and burst ≤ consumers − 1 (consumers > 1), on the web Σ reserved ≤ webSlots
 *   and burst ≤ webSlots — the entries that overflow are skipped in file order.
 * - **Reload.** {@see getCurrentRegistry()} compares a digest of the file and of every secret directory each
 *   `reloadIntervalSeconds` (and at once after {@see forgetCurrentRegistry()}); a changed digest loads again. A file
 *   that cannot be read or parsed keeps the last good registry, or, at the first load, an empty one (zero tenants).
 */
#[Exclude]
class DriveTenantRegistryLoader
{
    /** The fingerprints an entry's `resourceFingerprints` holds (sorted): the pooled and the direct database, the bucket */
    public const array RESOURCE_FINGERPRINT_NAMES = ['bucket', 'database', 'directDatabase'];

    public const string TENANTS_FILE_ENV_NAME = 'CLOUDDRIVE_SERVER_TENANTS_FILE';

    public const string API_VERSION = 'clouddrive.tenants/v1';

    public const int MAX_FILE_BYTES = 4 * 1024 * 1024;

    /** The queues a share may name (app/config/symfony/default/packages/messenger.yaml, without drive_failed) */
    public const array QUEUE_POOLS = ['drive_ingest', 'drive_ingest_bulk', 'drive_render', 'drive_transfer', 'drive_derive', 'drive_index'];

    public const array ENTRY_FIELD_NAMES = [
        'id', 'enabled', 'hosts', 'shares', 'limits', 'settings', 'resourceFingerprints', 'retiredCredentialFingerprints',
        'legacyTokenKeysUntil', 'sourceStores',
    ];

    public const string REASON_INVALID_ENTRY = 'INVALID_ENTRY';
    public const string REASON_INVALID_ID = 'INVALID_ID';
    public const string REASON_RESERVED_ID = 'RESERVED_ID';
    public const string REASON_RETIRED_ID = 'RETIRED_ID';
    public const string REASON_DUPLICATE_ID = 'DUPLICATE_ID';
    public const string REASON_SETTING_NOT_ALLOWED = 'SETTING_NOT_ALLOWED';
    public const string REASON_SECRET_BINDING_MISMATCH = 'SECRET_BINDING_MISMATCH';

    /** The tenant's `storage/prefix` is not a valid key prefix ({@see DriveTenantStoragePrefix::findProblem()}) */
    public const string REASON_INVALID_STORAGE_PREFIX = 'INVALID_STORAGE_PREFIX';
    public const string REASON_CREDENTIAL_RETIRED = 'CREDENTIAL_RETIRED';
    public const string REASON_SHARED_RESOURCE = 'SHARED_RESOURCE';
    public const string REASON_RESERVED_EXCEEDS_CONSUMERS = 'RESERVED_EXCEEDS_CONSUMERS';
    public const string REASON_BURST_EXCEEDS_CONSUMERS = 'BURST_EXCEEDS_CONSUMERS';
    public const string REASON_RESERVED_EXCEEDS_WEB_SLOTS = 'RESERVED_EXCEEDS_WEB_SLOTS';
    public const string REASON_NO_HOST = 'NO_HOST';

    /** How far ahead `legacyTokenKeysUntil` may be (the move of one single-tenant deployment, its tokens' lifetime) */
    public const int MAX_LEGACY_TOKEN_KEYS_SECONDS = 31 * 86400;

    /** Seconds a tenant keeps its previous generation while its secrets do not match before the mismatch alerts */
    public const int BINDING_MISMATCH_ALERT_SECONDS = 120;

    public const string SHARED_STATE_KEY_PREFIX = 'clouddrive.platform.tenants.';

    protected static ?DriveTenantRegistry $currentRegistry = null;

    protected static ?string $currentSourceDigest = null;

    protected static int $currentCheckedAt = 0;

    /** Whether the process runs multi-tenant (the tenant file variable is set) */
    public static function isMultiTenantMode(): bool
    {
        return static::findTenantsFilePath() !== null;
    }

    public static function findTenantsFilePath(): ?string
    {
        $path = getenv(self::TENANTS_FILE_ENV_NAME);
        if (!is_string($path) || $path === '') {
            $path = $_ENV[self::TENANTS_FILE_ENV_NAME] ?? $_SERVER[self::TENANTS_FILE_ENV_NAME] ?? null;
        }
        return is_string($path) && $path !== '' ? $path : null;
    }

    /**
     * The registry of this process, reloaded when the file or a secret changed (at most every
     * `reloadIntervalSeconds`). An empty registry without a tenant file.
     */
    public static function getCurrentRegistry(?int $now = null): DriveTenantRegistry
    {
        $now ??= time();
        $tenantsFilePath = static::findTenantsFilePath();
        if ($tenantsFilePath === null) {
            return static::$currentRegistry ??= DriveTenantRegistry::createEmpty();
        }
        if (static::$currentRegistry === null) {
            // a new request of a web worker: the last state of the pool (no file read, no secret read) when it is fresh
            static::restoreSharedState($tenantsFilePath);
        }
        if (static::$currentRegistry !== null && $now - static::$currentCheckedAt < static::$currentRegistry->platform->reloadIntervalSeconds) {
            return static::$currentRegistry;
        }
        static::$currentCheckedAt = $now;
        $fileContent = static::readTenantsFile($tenantsFilePath);
        $sourceDigest = static::buildSourceDigest($fileContent);
        if (static::$currentRegistry !== null && $sourceDigest === static::$currentSourceDigest) {
            static::storeSharedState($tenantsFilePath);
            return static::$currentRegistry;
        }
        $driveTenantRegistry = $fileContent === null
            ? DriveTenantRegistry::createEmpty('The tenant file cannot be read.')
            : static::loadFromContent($fileContent, $tenantsFilePath);
        static::logLoadWarningsOncePerPod($driveTenantRegistry, $tenantsFilePath);
        if ($driveTenantRegistry->loadError !== null && static::$currentRegistry !== null && static::$currentRegistry->loadError === null) {
            // a reload that cannot read or parse the file keeps the last good registry (also for the next requests)
            static::storeSharedState($tenantsFilePath);
            return static::$currentRegistry;
        }
        if (static::$currentRegistry !== null) {
            $driveTenantRegistry = static::retainPreviousGenerations($driveTenantRegistry, static::$currentRegistry, $now);
        }
        static::$currentRegistry = $driveTenantRegistry;
        static::$currentSourceDigest = $sourceDigest;
        static::storeSharedState($tenantsFilePath);
        return $driveTenantRegistry;
    }

    /**
     * §2.3.4: an entry whose secrets do not match it after a reload (the file and the secret volume change at
     * different moments) keeps its previous generation while it matched before; the generation serves only what was
     * built from its own bytes (a new connection or store verifies the secrets again and fails). The time of the
     * mismatch is kept across reloads (an alert after {@see BINDING_MISMATCH_ALERT_SECONDS}). A previous tenant one of
     * whose credential hashes now belongs to another entry or the platform is not kept, nor one whose entry now says
     * `enabled: false`, nor one that would break a rule across entries together with the served ones (database or bucket,
     * hostId, credential hash, legacy token keys, shares): the new file wins every such conflict.
     */
    public static function retainPreviousGenerations(DriveTenantRegistry $driveTenantRegistry, DriveTenantRegistry $previousRegistry, int $now): DriveTenantRegistry
    {
        $retainedTenants = new DriveTenants();
        $bindingMismatchSinceByTenantId = [];
        foreach ($driveTenantRegistry->skippedEntries->getElements() as $driveTenantSkippedEntry) {
            if ($driveTenantSkippedEntry->reason !== self::REASON_SECRET_BINDING_MISMATCH || $driveTenantSkippedEntry->isEntryDisabled) {
                continue;
            }
            $previousTenant = $previousRegistry->findServedTenant($driveTenantSkippedEntry->tenantIdOrIndex);
            if ($previousTenant === null || $driveTenantRegistry->tenants->findById($previousTenant->id) !== null) {
                continue;
            }
            $isConflicting = false;
            foreach ($previousTenant->hosts->getElements() as $driveTenantHost) {
                foreach ($driveTenantHost->credentials->getElements() as $driveTenantCredential) {
                    $isConflicting = $isConflicting || $driveTenantRegistry->isCredentialHashTaken($driveTenantCredential->sha256);
                }
            }
            if ($isConflicting || !$previousTenant->isEnabled || !static::isRetentionCompatible($driveTenantRegistry, $retainedTenants, $previousTenant)) {
                continue;
            }
            $retainedTenants->add($previousTenant);
            $bindingMismatchSinceByTenantId[$previousTenant->id] = $previousRegistry->findBindingMismatchSince($previousTenant->id) ?? $now;
        }
        return $retainedTenants->getElements() === [] ? $driveTenantRegistry : $driveTenantRegistry->withRetainedTenants($retainedTenants, $bindingMismatchSinceByTenantId);
    }

    /**
     * Whether a previous generation can be served beside the tenants of the new file (and the generations kept so far)
     * without breaking a rule across entries: the rules run on the combined set and must leave every tenant and the
     * platform's credentials exactly as they are.
     */
    protected static function isRetentionCompatible(DriveTenantRegistry $driveTenantRegistry, DriveTenants $retainedTenants, DriveTenant $candidateTenant): bool
    {
        $combinedTenants = new DriveTenants();
        foreach ([...$driveTenantRegistry->tenants->getElements(), ...$retainedTenants->getElements(), $candidateTenant] as $driveTenant) {
            $combinedTenants->add($driveTenant);
        }
        $signaturesBefore = static::buildCrossEntrySignatures($combinedTenants);
        $driveTenantPlatform = static::applyCrossEntryRules($combinedTenants, new DriveTenantSkippedEntries(), $driveTenantRegistry->platform);
        return $driveTenantPlatform->credentialHashes === $driveTenantRegistry->platform->credentialHashes
            && static::buildCrossEntrySignatures($combinedTenants) === $signaturesBefore;
    }

    /** @return string[] per tenant what the rules across entries may change: hosts, credential hashes, legacy keys */
    protected static function buildCrossEntrySignatures(DriveTenants $driveTenants): array
    {
        $signatures = [];
        foreach ($driveTenants->getElements() as $driveTenant) {
            $signature = $driveTenant->id . '|' . $driveTenant->legacyTokenKeysUntil;
            foreach ($driveTenant->hosts->getElements() as $driveTenantHost) {
                $signature .= '|' . $driveTenantHost->hostId;
                foreach ($driveTenantHost->credentials->getElements() as $driveTenantCredential) {
                    $signature .= ',' . $driveTenantCredential->sha256;
                }
            }
            $signatures[] = $signature;
        }
        sort($signatures);
        return $signatures;
    }

    /** The key of a pool's shared state (APCu) of one tenant file */
    public static function buildSharedStateKey(string $tenantsFilePath): string
    {
        return self::SHARED_STATE_KEY_PREFIX . hash('sha256', $tenantsFilePath);
    }

    /**
     * Web workers (one request per PHP lifetime of the statics): the pool's last registry, its source digest and the
     * time of its check from APCu, so a request neither parses the file nor reads the secrets while it is fresh, and
     * a broken file keeps the last good registry for every following request (I11). The registry holds no secret.
     * Without APCu (the CLI) the statics of the process are the state.
     */
    protected static function restoreSharedState(string $tenantsFilePath): void
    {
        if (!static::isSharedStateAvailable()) {
            return;
        }
        $sharedState = apcu_fetch(static::buildSharedStateKey($tenantsFilePath));
        if (!$sharedState instanceof DriveTenantRegistrySharedState) {
            return;
        }
        static::$currentRegistry = $sharedState->registry;
        static::$currentSourceDigest = $sharedState->sourceDigest;
        static::$currentCheckedAt = $sharedState->checkedAt;
    }

    protected static function storeSharedState(string $tenantsFilePath): void
    {
        if (!static::isSharedStateAvailable() || static::$currentRegistry === null || static::$currentSourceDigest === null) {
            return;
        }
        apcu_store(static::buildSharedStateKey($tenantsFilePath), new DriveTenantRegistrySharedState(static::$currentRegistry, static::$currentSourceDigest, static::$currentCheckedAt));
    }

    protected static function isSharedStateAvailable(): bool
    {
        return PHP_SAPI !== 'cli' && function_exists('apcu_enabled') && apcu_enabled();
    }

    /** The next {@see getCurrentRegistry()} reads the file again (SIGHUP, tests) */
    public static function forgetCurrentRegistry(): void
    {
        static::$currentRegistry = null;
        static::$currentSourceDigest = null;
        static::$currentCheckedAt = 0;
    }

    /**
     * The lines that say why a load serves less than the file names: the load error, then one per skipped entry
     * (id or `#<index>`, reason code, detail; for a capacity reason the queue and its limit). Plain text, no secret:
     * the logs and `app:drive:tenants:check` print them.
     *
     * @return string[]
     */
    public static function buildLoadWarningLines(DriveTenantRegistry $driveTenantRegistry): array
    {
        $loadWarningLines = [];
        if ($driveTenantRegistry->loadError !== null) {
            $loadWarningLines[] = 'tenant file not loaded: ' . $driveTenantRegistry->loadError;
        }
        foreach ($driveTenantRegistry->skippedEntries->getElements() as $driveTenantSkippedEntry) {
            $loadWarningLines[] = 'tenant entry ' . $driveTenantSkippedEntry->tenantIdOrIndex . ' skipped: ' . $driveTenantSkippedEntry->reason
                . static::describeSkippedEntryDetail($driveTenantSkippedEntry, $driveTenantRegistry->platform);
        }
        return $loadWarningLines;
    }

    protected static function describeSkippedEntryDetail(DriveTenantSkippedEntry $driveTenantSkippedEntry, DriveTenantPlatform $driveTenantPlatform): string
    {
        $queueName = $driveTenantSkippedEntry->detail;
        return match ($driveTenantSkippedEntry->reason) {
            self::REASON_RESERVED_EXCEEDS_CONSUMERS => sprintf(
                ', queue %s (platform.consumers.%s is %d, 1 when not listed; the reserved shares of a queue sum to at most consumers - 1)',
                $queueName, $queueName, $driveTenantPlatform->getConsumersOfQueue($queueName)
            ),
            self::REASON_BURST_EXCEEDS_CONSUMERS => sprintf(
                ', queue %s (platform.consumers.%s is %d; burst is at most consumers - 1)',
                $queueName, $queueName, $driveTenantPlatform->getConsumersOfQueue($queueName)
            ),
            self::REASON_RESERVED_EXCEEDS_WEB_SLOTS => sprintf(', web (platform.webSlots is %d)', $driveTenantPlatform->webSlots),
            default => $driveTenantSkippedEntry->detail !== '' ? ' (' . $driveTenantSkippedEntry->detail . ')' : '',
        };
    }

    /**
     * Logs {@see buildLoadWarningLines()} as warnings, once per pod for each distinct set of lines: the web pool
     * claims it in APCu, other processes with a marker file in the temporary directory. A request or a short command
     * that loads the same file again logs nothing; a changed file or secret that changes the lines logs them again.
     */
    protected static function logLoadWarningsOncePerPod(DriveTenantRegistry $driveTenantRegistry, string $tenantsFilePath): void
    {
        $loadWarningLines = static::buildLoadWarningLines($driveTenantRegistry);
        if ($loadWarningLines === []) {
            return;
        }
        $warningsDigest = hash('sha256', $tenantsFilePath . "\n" . implode("\n", $loadWarningLines));
        if (!static::claimLoadWarnings($warningsDigest)) {
            return;
        }
        foreach ($loadWarningLines as $loadWarningLine) {
            static::writeLoadWarningLine('WARNING clouddrive tenants: ' . $loadWarningLine);
        }
    }

    /** Whether this process is the first of the pod to log the warnings of this digest */
    protected static function claimLoadWarnings(string $warningsDigest): bool
    {
        $claimKey = self::SHARED_STATE_KEY_PREFIX . 'warned.' . $warningsDigest;
        if (static::isSharedStateAvailable()) {
            return apcu_add($claimKey, 1, 86400);
        }
        $markerPath = static::findLoadWarningsMarkerDirectory() . '/clouddrive-tenants-warned-' . substr($warningsDigest, 0, 32);
        $markerHandle = @fopen($markerPath, 'x');
        if ($markerHandle === false) {
            // already claimed; an unwritable directory logs every time rather than never
            return !is_file($markerPath);
        }
        fclose($markerHandle);
        return true;
    }

    protected static function findLoadWarningsMarkerDirectory(): string
    {
        return rtrim(sys_get_temp_dir(), '/');
    }

    protected static function writeLoadWarningLine(string $loadWarningLine): void
    {
        error_log($loadWarningLine);
    }

    /**
     * Parses and checks a tenant file's content. A file that is no object of this apiVersion yields an empty registry
     * with a load error; everything below is per entry.
     */
    public static function loadFromContent(string $fileContent, string $tenantsFilePath = 'tenants.json'): DriveTenantRegistry
    {
        try {
            $fileData = static::parseFileContent($fileContent, $tenantsFilePath);
        } catch (Throwable) {
            return DriveTenantRegistry::createEmpty('The tenant file cannot be parsed.');
        }
        if (!is_array($fileData) || ($fileData['apiVersion'] ?? null) !== self::API_VERSION || array_diff(array_keys($fileData), ['apiVersion', 'platform', 'tenants']) !== []
            || !is_array($fileData['tenants'] ?? null) || !array_is_list($fileData['tenants'])) {
            return DriveTenantRegistry::createEmpty('The tenant file is no ' . self::API_VERSION . ' file (apiVersion, platform, tenants).');
        }
        $driveTenantPlatform = static::buildPlatform(is_array($fileData['platform'] ?? null) ? $fileData['platform'] : []);
        if ($driveTenantPlatform === null) {
            return DriveTenantRegistry::createEmpty('The platform block of the tenant file is invalid.');
        }
        $fingerprintKey = DriveTenantSecretFiles::readDirectory($driveTenantPlatform->platformSecretsDirectory, [DriveTenantFingerprints::FINGERPRINT_KEY_FILE])
            ->findValue(DriveTenantFingerprints::FINGERPRINT_KEY_FILE);
        if ($fingerprintKey !== null && strlen($fingerprintKey) < DriveTenantFingerprints::MIN_FINGERPRINT_KEY_BYTES) {
            $fingerprintKey = null;
        }
        $driveTenants = new DriveTenants();
        $driveTenantSkippedEntries = new DriveTenantSkippedEntries();
        $entryCountsById = [];
        foreach ($fileData['tenants'] as $entry) {
            if (is_array($entry) && is_string($entry['id'] ?? null)) {
                $entryCountsById[$entry['id']] = ($entryCountsById[$entry['id']] ?? 0) + 1;
            }
        }
        foreach ($fileData['tenants'] as $entryIndex => $entry) {
            $entryLabel = is_array($entry) && is_string($entry['id'] ?? null) && preg_match(DriveTenant::ID_PATTERN, $entry['id']) === 1 ? $entry['id'] : '#' . $entryIndex;
            if (($entryCountsById[$entryLabel] ?? 0) > 1) {
                $driveTenantSkippedEntries->add(new DriveTenantSkippedEntry($entryLabel, self::REASON_DUPLICATE_ID));
                continue;
            }
            $tenantOrSkippedEntry = is_array($entry)
                ? static::buildTenant($entry, $driveTenantPlatform, $fingerprintKey)
                : new DriveTenantSkippedEntry($entryLabel, self::REASON_INVALID_ENTRY, 'not an object');
            if ($tenantOrSkippedEntry instanceof DriveTenantSkippedEntry) {
                $driveTenantSkippedEntries->add($tenantOrSkippedEntry);
                continue;
            }
            $driveTenants->add($tenantOrSkippedEntry);
        }
        $driveTenantPlatform = static::applyCrossEntryRules($driveTenants, $driveTenantSkippedEntries, $driveTenantPlatform);
        $generationSource = '';
        foreach ($driveTenants->getElements() as $driveTenant) {
            $generationSource .= $driveTenant->id . '=' . $driveTenant->generation . ';';
        }
        return new DriveTenantRegistry(substr(hash('sha256', $fileContent . '|' . $generationSource), 0, 16), $driveTenants, $driveTenantSkippedEntries, $driveTenantPlatform);
    }

    /** @return mixed the decoded file (JSON for `.json`, YAML without objects or custom tags otherwise) */
    public static function parseFileContent(string $fileContent, string $tenantsFilePath): mixed
    {
        if (str_ends_with(strtolower($tenantsFilePath), '.json')) {
            return json_decode($fileContent, true, 32, JSON_THROW_ON_ERROR);
        }
        // no PHP objects, no custom tags, no constants: the file is data (I12); an object tag is an error, not null
        return Yaml::parse($fileContent, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
    }

    /** @param array<string, mixed> $platformData */
    protected static function buildPlatform(array $platformData): ?DriveTenantPlatform
    {
        if (array_diff(array_keys($platformData), DriveTenantPlatform::FIELD_NAMES) !== []) {
            return null;
        }
        $consumersByQueue = [];
        foreach ((array)($platformData['consumers'] ?? []) as $queueName => $consumerCount) {
            if (!in_array($queueName, self::QUEUE_POOLS, true) || !is_int($consumerCount) || $consumerCount < 1) {
                return null;
            }
            $consumersByQueue[$queueName] = $consumerCount;
        }
        $credentialHashes = [];
        foreach ((array)($platformData['credentials'] ?? []) as $credentialData) {
            $credentialHash = is_array($credentialData) ? ($credentialData['sha256'] ?? null) : null;
            if (!is_string($credentialHash) || preg_match('/^[0-9a-f]{64}$/', $credentialHash) !== 1) {
                return null;
            }
            $credentialHashes[] = $credentialHash;
        }
        $retiredTenantIds = array_values(array_filter((array)($platformData['retiredTenantIds'] ?? []), 'is_string'));
        $webSlots = $platformData['webSlots'] ?? DriveTenantPlatform::DEFAULT_WEB_SLOTS;
        $reloadIntervalSeconds = $platformData['reloadIntervalSeconds'] ?? DriveTenantPlatform::DEFAULT_RELOAD_INTERVAL_SECONDS;
        $secretsRoot = $platformData['secretsRoot'] ?? DriveTenantPlatform::DEFAULT_SECRETS_ROOT;
        $platformSecretsDirectory = $platformData['platformSecretsDirectory'] ?? DriveTenantPlatform::DEFAULT_PLATFORM_SECRETS_DIRECTORY;
        if (!is_int($webSlots) || $webSlots < 1 || !is_int($reloadIntervalSeconds) || $reloadIntervalSeconds < 1
            || !is_string($secretsRoot) || !str_starts_with($secretsRoot, '/') || !is_string($platformSecretsDirectory) || !str_starts_with($platformSecretsDirectory, '/')) {
            return null;
        }
        return new DriveTenantPlatform($consumersByQueue, $webSlots, $credentialHashes, $retiredTenantIds, rtrim($secretsRoot, '/'), rtrim($platformSecretsDirectory, '/'), $reloadIntervalSeconds);
    }

    /**
     * One entry: the tenant, or the skipped entry with its reason.
     *
     * @param array<string, mixed> $entry
     */
    protected static function buildTenant(array $entry, DriveTenantPlatform $driveTenantPlatform, ?string $fingerprintKey): DriveTenant|DriveTenantSkippedEntry
    {
        $tenantId = $entry['id'] ?? null;
        $label = is_string($tenantId) && preg_match(DriveTenant::ID_PATTERN, $tenantId) === 1 ? $tenantId : '#?';
        $refuse = static fn (string $reason, string $detail = ''): DriveTenantSkippedEntry => new DriveTenantSkippedEntry($label, $reason, $detail);
        if (!is_string($tenantId) || preg_match(DriveTenant::ID_PATTERN, $tenantId) !== 1) {
            return $refuse(self::REASON_INVALID_ID);
        }
        if (in_array($tenantId, DriveTenant::RESERVED_IDS, true)) {
            return $refuse(self::REASON_RESERVED_ID);
        }
        if (in_array($tenantId, $driveTenantPlatform->retiredTenantIds, true)) {
            return $refuse(self::REASON_RETIRED_ID);
        }
        $unknownFields = array_diff(array_keys($entry), self::ENTRY_FIELD_NAMES);
        if ($unknownFields !== []) {
            return $refuse(self::REASON_INVALID_ENTRY, 'unknown field ' . implode(', ', $unknownFields));
        }
        $isEnabled = $entry['enabled'] ?? true;
        if (!is_bool($isEnabled)) {
            return $refuse(self::REASON_INVALID_ENTRY, 'enabled is true or false');
        }
        $driveTenantHosts = static::buildHosts($entry['hosts'] ?? null);
        if ($driveTenantHosts === null) {
            return $refuse(self::REASON_INVALID_ENTRY, 'hosts');
        }
        $driveTenantShares = static::buildShares($entry['shares'] ?? []);
        if ($driveTenantShares === null) {
            return $refuse(self::REASON_INVALID_ENTRY, 'shares');
        }
        $driveTenantLimits = static::buildLimits($entry['limits'] ?? []);
        if ($driveTenantLimits === null) {
            return $refuse(self::REASON_INVALID_ENTRY, 'limits');
        }
        $settings = $entry['settings'] ?? [];
        if (!is_array($settings)) {
            return $refuse(self::REASON_SETTING_NOT_ALLOWED, 'settings is an object');
        }
        $settingsRefusalReason = DriveTenantSettingsAllowlist::findRefusalReason($settings);
        if ($settingsRefusalReason !== null) {
            return $refuse(self::REASON_SETTING_NOT_ALLOWED, $settingsRefusalReason);
        }
        $resourceFingerprints = $entry['resourceFingerprints'] ?? null;
        $resourceFingerprintNames = is_array($resourceFingerprints) ? array_keys($resourceFingerprints) : [];
        sort($resourceFingerprintNames);
        if ($resourceFingerprintNames !== self::RESOURCE_FINGERPRINT_NAMES
            || !static::isFingerprint($resourceFingerprints['database'] ?? null) || !static::isFingerprint($resourceFingerprints['bucket'] ?? null)
            || !static::isFingerprint($resourceFingerprints['directDatabase'] ?? null)) {
            return $refuse(self::REASON_INVALID_ENTRY, 'resourceFingerprints {database, directDatabase, bucket}');
        }
        $retiredCredentialFingerprints = $entry['retiredCredentialFingerprints'] ?? [];
        if (!is_array($retiredCredentialFingerprints) || array_filter($retiredCredentialFingerprints, static fn (mixed $fingerprint): bool => !static::isFingerprint($fingerprint)) !== []) {
            return $refuse(self::REASON_INVALID_ENTRY, 'retiredCredentialFingerprints');
        }
        $legacyTokenKeysUntil = static::parseTime($entry['legacyTokenKeysUntil'] ?? null);
        if ((($entry['legacyTokenKeysUntil'] ?? null) !== null && $legacyTokenKeysUntil === null)
            || ($legacyTokenKeysUntil !== null && $legacyTokenKeysUntil > time() + self::MAX_LEGACY_TOKEN_KEYS_SECONDS)) {
            // a transition window only: at most MAX_LEGACY_TOKEN_KEYS_SECONDS ahead
            return $refuse(self::REASON_INVALID_ENTRY, 'legacyTokenKeysUntil');
        }
        $sourceStores = $entry['sourceStores'] ?? [];
        if (!is_array($sourceStores) || array_filter($sourceStores, static fn (mixed $storeName): bool => !is_string($storeName) || preg_match('/^[a-z][a-z0-9_-]{0,63}$/i', $storeName) !== 1) !== []) {
            return $refuse(self::REASON_INVALID_ENTRY, 'sourceStores');
        }
        // the secrets: always <secretsRoot>/<id>/, bound to the entry by the marker and the fingerprints; a mismatch
        // keeps the entry's credential hashes (503 for its caller instead of 401, §2.3)
        $pendingCredentialHashes = [];
        foreach ($driveTenantHosts->getElements() as $driveTenantHost) {
            foreach ($driveTenantHost->credentials->getElements() as $driveTenantCredential) {
                $pendingCredentialHashes[] = $driveTenantCredential->sha256;
            }
        }
        $refuseBinding = static fn (string $detail): DriveTenantSkippedEntry => new DriveTenantSkippedEntry($label, self::REASON_SECRET_BINDING_MISMATCH, $detail, $isEnabled ? $pendingCredentialHashes : [], !$isEnabled);
        $secretDirectory = $driveTenantPlatform->secretsRoot . '/' . $tenantId;
        $driveTenantSecretFiles = DriveTenantSecretFiles::readDirectory($secretDirectory, DriveTenantSecretFiles::TENANT_FILE_NAMES);
        foreach (DriveTenantSecretFiles::TENANT_FILE_NAMES as $fileName) {
            if (!in_array($fileName, DriveTenantSecretFiles::OPTIONAL_TENANT_FILE_NAMES, true) && !$driveTenantSecretFiles->hasFile($fileName)) {
                return $refuseBinding('secret file ' . $fileName . ' missing');
            }
        }
        if (!hash_equals($tenantId, (string)$driveTenantSecretFiles->findValue('tenant-id'))) {
            return $refuseBinding('tenant-id marker');
        }
        $storagePrefixProblem = DriveTenantStoragePrefix::findProblem((string)$driveTenantSecretFiles->findValue(DriveTenantStoragePrefix::SECRET_FILE_NAME));
        if ($storagePrefixProblem !== null) {
            return $refuse(self::REASON_INVALID_STORAGE_PREFIX, $storagePrefixProblem);
        }
        if ($fingerprintKey === null
            || !hash_equals((string)$resourceFingerprints['database'], (string)DriveTenantFingerprints::buildDatabaseFingerprintOfSecretFiles($fingerprintKey, $driveTenantSecretFiles))
            || !hash_equals((string)$resourceFingerprints['directDatabase'], (string)DriveTenantFingerprints::buildDirectDatabaseFingerprintOfSecretFiles($fingerprintKey, $driveTenantSecretFiles))
            || !hash_equals((string)$resourceFingerprints['bucket'], (string)DriveTenantFingerprints::buildBucketFingerprintOfSecretFiles($fingerprintKey, $driveTenantSecretFiles))) {
            return $refuseBinding('resource fingerprints');
        }
        foreach (['db/password', 'storage/accessKeyId', 'storage/secretAccessKey', 'queue/signingKey'] as $secretFileName) {
            $secretFingerprint = DriveTenantFingerprints::buildCredentialFingerprint($fingerprintKey, (string)$driveTenantSecretFiles->findValue($secretFileName));
            foreach ($retiredCredentialFingerprints as $retiredCredentialFingerprint) {
                if (hash_equals($retiredCredentialFingerprint, $secretFingerprint)) {
                    return $refuse(self::REASON_CREDENTIAL_RETIRED, $secretFileName);
                }
            }
        }
        $secretDigests = $driveTenantSecretFiles->buildDigests();
        $normalizedEntry = $entry;
        ksort($normalizedEntry);
        $generation = substr(hash('sha256', json_encode($normalizedEntry) . '|' . json_encode($secretDigests) . '|' . $secretDirectory), 0, 16);
        return new DriveTenant(
            $tenantId,
            $generation,
            $isEnabled,
            $driveTenantHosts,
            $driveTenantShares,
            $driveTenantLimits,
            (string)$resourceFingerprints['database'],
            // the bucket alone, whatever the prefix: the rule across entries forbids two entries in one bucket
            (string)DriveTenantFingerprints::buildBucketFingerprintOfSecretFiles($fingerprintKey, $driveTenantSecretFiles, false),
            $secretDirectory,
            $secretDigests,
            $settings,
            $legacyTokenKeysUntil,
            array_values($sourceStores)
        );
    }

    protected static function buildHosts(mixed $hostsData): ?DriveTenantHosts
    {
        if (!is_array($hostsData) || !array_is_list($hostsData) || $hostsData === []) {
            return null;
        }
        $driveTenantHosts = new DriveTenantHosts();
        foreach ($hostsData as $hostData) {
            if (!is_array($hostData) || array_diff(array_keys($hostData), ['hostId', 'keys', 'contextPublicKeys']) !== []) {
                return null;
            }
            $hostId = $hostData['hostId'] ?? null;
            if (!is_string($hostId) || preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $hostId) !== 1 || $driveTenantHosts->findByHostId($hostId) !== null) {
                return null;
            }
            $driveTenantCredentials = new DriveTenantCredentials();
            foreach ((array)($hostData['keys'] ?? []) as $keyData) {
                $kind = is_array($keyData) ? ($keyData['kind'] ?? null) : null;
                $sha256 = is_array($keyData) ? ($keyData['sha256'] ?? null) : null;
                if (!is_array($keyData) || array_diff(array_keys($keyData), ['kind', 'sha256']) !== []
                    || !in_array($kind, DriveTenantRegistry::CREDENTIAL_KINDS, true) || !is_string($sha256) || preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
                    return null;
                }
                $driveTenantCredentials->add(new DriveTenantCredential($kind, $sha256));
            }
            $driveTenantContextKeys = new DriveTenantContextKeys();
            foreach ((array)($hostData['contextPublicKeys'] ?? []) as $contextKeyData) {
                $keyId = is_array($contextKeyData) ? ($contextKeyData['kid'] ?? null) : null;
                $publicKeyBase64 = is_array($contextKeyData) ? ($contextKeyData['key'] ?? null) : null;
                $publicKey = is_string($publicKeyBase64) ? base64_decode($publicKeyBase64, true) : false;
                if (!is_array($contextKeyData) || array_diff(array_keys($contextKeyData), ['kid', 'key']) !== []
                    || !is_string($keyId) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $keyId) !== 1 || $publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                    return null;
                }
                $driveTenantContextKeys->add(new DriveTenantContextKey($keyId, (string)$publicKeyBase64));
            }
            $driveTenantHosts->add(new DriveTenantHost($hostId, $driveTenantCredentials, $driveTenantContextKeys));
        }
        return $driveTenantHosts;
    }

    protected static function buildShares(mixed $sharesData): ?DriveTenantShares
    {
        if (!is_array($sharesData)) {
            return null;
        }
        $driveTenantShares = new DriveTenantShares();
        foreach ($sharesData as $pool => $shareData) {
            if (!in_array($pool, [DriveTenantShare::POOL_WEB, ...self::QUEUE_POOLS], true) || !is_array($shareData)
                || array_diff(array_keys($shareData), ['reserved', 'burst']) !== []) {
                return null;
            }
            $reserved = $shareData['reserved'] ?? 0;
            $burst = $shareData['burst'] ?? max(1, is_int($reserved) ? $reserved : 1);
            if (!is_int($reserved) || !is_int($burst) || $reserved < 0 || $burst < 1 || $burst < $reserved) {
                return null;
            }
            $driveTenantShares->add(new DriveTenantShare((string)$pool, $reserved, $burst));
        }
        return $driveTenantShares;
    }

    protected static function buildLimits(mixed $limitsData): ?DriveTenantLimits
    {
        if (!is_array($limitsData) || array_diff(array_keys($limitsData), DriveTenantLimits::FIELD_NAMES) !== []) {
            return null;
        }
        foreach ($limitsData as $limitValue) {
            if (!is_int($limitValue) || $limitValue < 1) {
                return null;
            }
        }
        return new DriveTenantLimits(
            $limitsData['maxFileBytes'] ?? null,
            $limitsData['renditionScratchBytes'] ?? null,
            $limitsData['webScratchBytes'] ?? null,
            $limitsData['requestsPerMinute'] ?? null,
            $limitsData['backgroundRequestsPerMinute'] ?? null,
            $limitsData['previewRequestsPerMinute'] ?? null
        );
    }

    /**
     * Conflicts between entries (class docblock › Across entries), in file order. Answers the platform without the
     * credential hashes that are also a tenant's (a conflicting hash authenticates nobody).
     */
    protected static function applyCrossEntryRules(DriveTenants $driveTenants, DriveTenantSkippedEntries $driveTenantSkippedEntries, DriveTenantPlatform $driveTenantPlatform): DriveTenantPlatform
    {
        $skip = static function (DriveTenant $driveTenant, string $reason, string $detail = '') use ($driveTenants, $driveTenantSkippedEntries): void {
            $driveTenants->remove($driveTenant->id);
            $driveTenantSkippedEntries->add(new DriveTenantSkippedEntry($driveTenant->id, $reason, $detail));
        };
        // two entries on one database or bucket: both skipped, whatever the secrets say
        foreach (['databaseFingerprint', 'bucketFingerprint'] as $fingerprintProperty) {
            $tenantIdsByFingerprint = [];
            foreach ($driveTenants->getElements() as $driveTenant) {
                $tenantIdsByFingerprint[$driveTenant->{$fingerprintProperty}][] = $driveTenant->id;
            }
            foreach ($tenantIdsByFingerprint as $tenantIds) {
                if (count($tenantIds) < 2) {
                    continue;
                }
                foreach ($tenantIds as $tenantId) {
                    $driveTenant = $driveTenants->findById($tenantId);
                    if ($driveTenant !== null) {
                        $skip($driveTenant, self::REASON_SHARED_RESOURCE, $fingerprintProperty === 'databaseFingerprint' ? 'database' : 'bucket');
                    }
                }
            }
        }
        // the legacy token keys come from the platform's single-tenant secret: at most one entry (the deployment that
        // moved) may accept them; with two or more, none does
        $legacyTenants = array_filter($driveTenants->getElements(), static fn (DriveTenant $driveTenant): bool => $driveTenant->legacyTokenKeysUntil !== null);
        if (count($legacyTenants) > 1) {
            foreach ($legacyTenants as $legacyTenant) {
                $driveTenants->replace($legacyTenant->withoutLegacyTokenKeys());
            }
        }
        // a hostId in two entries leaves both; a credential hash in two entries (or twice) is dropped everywhere
        $tenantIdsByHostId = [];
        $countsByHash = [];
        foreach ($driveTenants->getElements() as $driveTenant) {
            foreach ($driveTenant->hosts->getElements() as $driveTenantHost) {
                $tenantIdsByHostId[$driveTenantHost->hostId][] = $driveTenant->id;
                foreach ($driveTenantHost->credentials->getElements() as $driveTenantCredential) {
                    $countsByHash[$driveTenantCredential->sha256] = ($countsByHash[$driveTenantCredential->sha256] ?? 0) + 1;
                }
            }
        }
        foreach ($driveTenantPlatform->credentialHashes as $platformCredentialHash) {
            $countsByHash[$platformCredentialHash] = ($countsByHash[$platformCredentialHash] ?? 0) + 1;
        }
        $conflictingHashes = array_keys(array_filter($countsByHash, static fn (int $count): bool => $count > 1));
        $driveTenantPlatform = $driveTenantPlatform->withoutCredentialHashes($conflictingHashes);
        foreach ($driveTenants->getElements() as $driveTenant) {
            $driveTenantHosts = new DriveTenantHosts();
            foreach ($driveTenant->hosts->getElements() as $driveTenantHost) {
                if (count($tenantIdsByHostId[$driveTenantHost->hostId] ?? []) > 1) {
                    continue;
                }
                $driveTenantHosts->add(new DriveTenantHost($driveTenantHost->hostId, $driveTenantHost->credentials->withoutHashes($conflictingHashes), $driveTenantHost->contextKeys));
            }
            if ($driveTenantHosts->getElements() === []) {
                $skip($driveTenant, self::REASON_NO_HOST, 'every host is in another entry too');
                continue;
            }
            $driveTenants->replace($driveTenant->withHosts($driveTenantHosts));
        }
        // capacity: Σ reserved ≤ consumers − 1, burst ≤ consumers − 1 (consumers > 1) per queue; web Σ reserved ≤ slots
        $reservedSumsByPool = [];
        foreach ($driveTenants->getElements() as $driveTenant) {
            $overflowReason = null;
            foreach (self::QUEUE_POOLS as $queueName) {
                $driveTenantShare = $driveTenant->shares->findShareOfPool($queueName);
                $consumers = $driveTenantPlatform->getConsumersOfQueue($queueName);
                if ($consumers > 1 && $driveTenantShare->burst > $consumers - 1) {
                    $overflowReason ??= [self::REASON_BURST_EXCEEDS_CONSUMERS, $queueName];
                }
                if (($reservedSumsByPool[$queueName] ?? 0) + $driveTenantShare->reserved > max(0, $consumers - 1)) {
                    $overflowReason ??= [self::REASON_RESERVED_EXCEEDS_CONSUMERS, $queueName];
                }
            }
            $webShare = $driveTenant->shares->findShareOfPool(DriveTenantShare::POOL_WEB);
            if (($reservedSumsByPool[DriveTenantShare::POOL_WEB] ?? 0) + $webShare->reserved > $driveTenantPlatform->webSlots || $webShare->burst > $driveTenantPlatform->webSlots) {
                $overflowReason ??= [self::REASON_RESERVED_EXCEEDS_WEB_SLOTS, DriveTenantShare::POOL_WEB];
            }
            if ($overflowReason !== null) {
                $skip($driveTenant, $overflowReason[0], $overflowReason[1]);
                continue;
            }
            foreach ($driveTenant->shares->getElements() as $driveTenantShare) {
                $reservedSumsByPool[$driveTenantShare->pool] = ($reservedSumsByPool[$driveTenantShare->pool] ?? 0) + $driveTenantShare->reserved;
            }
        }
        return $driveTenantPlatform;
    }

    protected static function isFingerprint(mixed $value): bool
    {
        return is_string($value) && preg_match('/^hmac:[0-9a-f]{64}$/', $value) === 1;
    }

    protected static function parseTime(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    protected static function readTenantsFile(string $tenantsFilePath): ?string
    {
        if (!is_file($tenantsFilePath)) {
            return null;
        }
        $fileContent = @file_get_contents($tenantsFilePath, false, null, 0, self::MAX_FILE_BYTES + 1);
        return is_string($fileContent) && strlen($fileContent) <= self::MAX_FILE_BYTES ? $fileContent : null;
    }

    /**
     * The digest that decides a reload: the file and every secret directory the file names (a rotation is a change
     * even when the file stays the same).
     */
    protected static function buildSourceDigest(?string $fileContent): string
    {
        if ($fileContent === null) {
            return 'unreadable';
        }
        $digestSource = hash('sha256', $fileContent);
        $currentRegistry = static::$currentRegistry;
        $driveTenantPlatform = $currentRegistry?->platform ?? new DriveTenantPlatform();
        try {
            $fileData = static::parseFileContent($fileContent, (string)static::findTenantsFilePath());
        } catch (Throwable) {
            return $digestSource;
        }
        foreach ((array)($fileData['tenants'] ?? []) as $entry) {
            $tenantId = is_array($entry) ? ($entry['id'] ?? null) : null;
            if (is_string($tenantId) && preg_match(DriveTenant::ID_PATTERN, $tenantId) === 1) {
                $secretsRoot = is_string($fileData['platform']['secretsRoot'] ?? null) ? rtrim($fileData['platform']['secretsRoot'], '/') : $driveTenantPlatform->secretsRoot;
                $digestSource .= '|' . $tenantId . ':' . json_encode(DriveTenantSecretFiles::readDirectory($secretsRoot . '/' . $tenantId, DriveTenantSecretFiles::TENANT_FILE_NAMES)->buildDigests());
            }
        }
        $platformSecretsDirectory = is_string($fileData['platform']['platformSecretsDirectory'] ?? null) ? $fileData['platform']['platformSecretsDirectory'] : $driveTenantPlatform->platformSecretsDirectory;
        $digestSource .= '|platform:' . json_encode(DriveTenantSecretFiles::readDirectory($platformSecretsDirectory, [DriveTenantFingerprints::FINGERPRINT_KEY_FILE])->buildDigests());
        return hash('sha256', $digestSource);
    }
}
