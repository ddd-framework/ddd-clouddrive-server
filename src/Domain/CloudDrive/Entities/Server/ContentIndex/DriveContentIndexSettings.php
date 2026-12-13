<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Entities\Server\ContentIndex;

use DDD\Domain\Base\Entities\ValueObject;
use DDD\Infrastructure\Libs\Config;
use DDD\Modules\CloudDriveServer\Tenants\DriveServerSettings;

/**
 * `CloudDrive.Server.settings.contentIndex` of the active tenant (config/app/CloudDrive/Server/settings.php): whether
 * the content index is on, its engine and embedder, chunks, depth rules and fusion weights. The URLs and keys of the
 * search service and the embedder are platform values and secrets ({@see QDRANT_URL_ENV_NAME},
 * {@see EMBEDDER_URL_ENV_NAME}), never settings.
 */
class DriveContentIndexSettings extends ValueObject
{
    public const string ENGINE_NONE = 'none';

    public const string ENGINE_QDRANT = 'qdrant';

    public const string EMBEDDER_NONE = 'none';

    public const string EMBEDDER_OPEN_AI_COMPATIBLE = 'openAiCompatible';

    public const string EMBEDDER_FAKE = 'fake';

    public const string DEPTH_OFF = 'off';

    public const string DEPTH_FACTS = 'facts';

    public const string DEPTH_CONTENT = 'content';

    public const array DEPTHS = [self::DEPTH_OFF, self::DEPTH_FACTS, self::DEPTH_CONTENT];

    /** The search service's base URL (a platform value) */
    public const string QDRANT_URL_ENV_NAME = 'PLATFORM_CLOUDDRIVE_QDRANT_URL';

    /** The search service's key (a secret); a tenant's own token file {@see TENANT_QDRANT_TOKEN_FILE} wins */
    public const string QDRANT_API_KEY_ENV_NAME = 'PLATFORM_CLOUDDRIVE_QDRANT_API_KEY';

    /** The file of a tenant's token in its secret directory (multi-tenant mode) */
    public const string TENANT_QDRANT_TOKEN_FILE = 'contentIndexToken';

    /** The embedder's base URL (a platform value): `<url>/v1/embeddings` */
    public const string EMBEDDER_URL_ENV_NAME = 'PLATFORM_CLOUDDRIVE_EMBEDDER_URL';

    /** The embedder's key (a secret), when it wants one */
    public const string EMBEDDER_API_KEY_ENV_NAME = 'PLATFORM_CLOUDDRIVE_EMBEDDER_API_KEY';

    /** The slot S1 uses (plan: two slots per tenant, `a` and `b`) */
    public const string ACTIVE_SLOT = 'a';

    public bool $isEnabled = false;

    public string $engine = self::ENGINE_NONE;

    public string $collectionPrefix = 'drive';

    public string $embedderAdapter = self::EMBEDDER_NONE;

    public string $embedderModel = '';

    public int $dimensions = 1024;

    public string $queryPrefix = '';

    public string $documentPrefix = '';

    public bool $isEmbedderLeavingCluster = false;

    public int $embedderTimeoutSeconds = 30;

    public float $queryEmbedderTimeoutSeconds = 3.0;

    public int $embedderBatchSize = 16;

    public float $denseScoreThreshold = 0.35;

    public int $chunkCharacters = 1200;

    public int $chunkOverlapPercent = 15;

    public int $maxChunksPerFile = 400;

    public int $maxSourceBytes = 50 * 1024 * 1024;

    public int $extractionTimeoutSeconds = 60;

    /** Bytes of text read from an extractor (`pdftotext`) at most; the rest of a longer text is not read */
    public int $maxExtractedTextBytes = 16 * 1024 * 1024;

    /** Pages of a PDF whose text is read at most (`pdftotext -l`) */
    public int $maxExtractedPages = 1000;

    public DriveIndexDepthRules $depthRules;

    public string $defaultDepth = self::DEPTH_CONTENT;

    public float $nameWeight = 1.5;

    public float $contentWeight = 1.0;

    public int $taskMaxAttempts = 5;

    public int $stalePendingTaskMinutes = 30;

    public function __construct()
    {
        $this->depthRules = new DriveIndexDepthRules();
        parent::__construct();
    }

    /** The settings of the active tenant (single-tenant: the platform's) */
    public static function fromConfig(): static
    {
        $contentIndexConfig = DriveServerSettings::get('settings.contentIndex');
        return static::fromArray(is_array($contentIndexConfig) ? $contentIndexConfig : []);
    }

    /** @param array<string, mixed> $contentIndexConfig the `contentIndex` block (internal configuration array) */
    public static function fromArray(array $contentIndexConfig): static
    {
        $settings = new static();
        $settings->isEnabled = ($contentIndexConfig['enabled'] ?? false) === true;
        $settings->engine = (string)($contentIndexConfig['engine'] ?? self::ENGINE_NONE);
        $collectionPrefix = (string)($contentIndexConfig['collectionPrefix'] ?? 'drive');
        $settings->collectionPrefix = preg_match('/^[a-z][a-z0-9_]{0,31}$/', $collectionPrefix) === 1 ? $collectionPrefix : 'drive';
        $embedderConfig = is_array($contentIndexConfig['embedder'] ?? null) ? $contentIndexConfig['embedder'] : [];
        $settings->embedderAdapter = (string)($embedderConfig['adapter'] ?? self::EMBEDDER_NONE);
        $settings->embedderModel = (string)($embedderConfig['model'] ?? '');
        $settings->dimensions = max(1, (int)($embedderConfig['dimensions'] ?? 1024));
        $settings->queryPrefix = (string)($embedderConfig['queryPrefix'] ?? '');
        $settings->documentPrefix = (string)($embedderConfig['documentPrefix'] ?? '');
        $settings->isEmbedderLeavingCluster = ($embedderConfig['leavesCluster'] ?? false) === true;
        $settings->embedderTimeoutSeconds = max(1, (int)($embedderConfig['timeoutSeconds'] ?? 30));
        $settings->queryEmbedderTimeoutSeconds = max(0.2, (float)($embedderConfig['queryTimeoutSeconds'] ?? 3));
        $settings->embedderBatchSize = max(1, min(256, (int)($embedderConfig['batchSize'] ?? 16)));
        $settings->denseScoreThreshold = (float)($contentIndexConfig['denseScoreThreshold'] ?? 0.35);
        $chunkConfig = is_array($contentIndexConfig['chunk'] ?? null) ? $contentIndexConfig['chunk'] : [];
        $settings->chunkCharacters = max(200, (int)($chunkConfig['characters'] ?? 1200));
        $settings->chunkOverlapPercent = max(0, min(50, (int)($chunkConfig['overlapPercent'] ?? 15)));
        $settings->maxChunksPerFile = max(1, (int)($chunkConfig['maxPerFile'] ?? 400));
        $settings->maxSourceBytes = max(1, (int)($contentIndexConfig['maxSourceBytes'] ?? 50 * 1024 * 1024));
        $settings->extractionTimeoutSeconds = max(1, (int)($contentIndexConfig['extractionTimeoutSeconds'] ?? 60));
        $settings->maxExtractedTextBytes = max(1024, (int)($contentIndexConfig['maxExtractedTextBytes'] ?? 16 * 1024 * 1024));
        $settings->maxExtractedPages = max(1, (int)($contentIndexConfig['maxExtractedPages'] ?? 1000));
        foreach (is_array($contentIndexConfig['depthRules'] ?? null) ? $contentIndexConfig['depthRules'] : [] as $ruleConfig) {
            if (is_array($ruleConfig)) {
                $driveIndexDepthRule = DriveIndexDepthRule::fromArray($ruleConfig);
                $settings->depthRules->add($driveIndexDepthRule);
            }
        }
        $defaultDepth = strtolower((string)($contentIndexConfig['defaultDepth'] ?? self::DEPTH_CONTENT));
        $settings->defaultDepth = in_array($defaultDepth, self::DEPTHS, true) ? $defaultDepth : self::DEPTH_OFF;
        $settings->nameWeight = (float)($contentIndexConfig['nameWeight'] ?? 1.5);
        $settings->contentWeight = (float)($contentIndexConfig['contentWeight'] ?? 1.0);
        $settings->taskMaxAttempts = max(1, (int)($contentIndexConfig['taskMaxAttempts'] ?? 5));
        $settings->stalePendingTaskMinutes = max(1, (int)($contentIndexConfig['stalePendingTaskMinutes'] ?? 30));
        return $settings;
    }

    /** Whether the content index runs for this tenant: switched on and an engine configured */
    public function isActive(): bool
    {
        return $this->isEnabled && $this->engine !== self::ENGINE_NONE;
    }

    /** Whether the index has dense vectors at all (an embedder is configured) */
    public function hasEmbedder(): bool
    {
        return $this->embedderAdapter !== self::EMBEDDER_NONE;
    }

    /**
     * The rule of a place: system nodes are never indexed (depth off); else the first matching rule, else the default
     * depth.
     */
    public function findPlaceRule(?string $spaceKind, ?string $audience, ?string $rootFolderName, bool $isSystem): DriveIndexDepthRule
    {
        if (!$isSystem) {
            foreach ($this->depthRules->getElements() as $driveIndexDepthRule) {
                if ($driveIndexDepthRule->matches($spaceKind, $audience, $rootFolderName)) {
                    return $driveIndexDepthRule;
                }
            }
        }
        $defaultRule = new DriveIndexDepthRule();
        $defaultRule->depth = $isSystem ? self::DEPTH_OFF : $this->defaultDepth;
        return $defaultRule;
    }

    /** The depth of a place ({@see findPlaceRule()}) */
    public function findDepth(?string $spaceKind, ?string $audience, ?string $rootFolderName, bool $isSystem): string
    {
        return $this->findPlaceRule($spaceKind, $audience, $rootFolderName, $isSystem)->depth;
    }

    /** The embedding profile: model, dimension and chunk rule; a change of it is a new `EMBEDDINGS` derivative */
    public function getEmbeddingProfileKey(): string
    {
        return substr(hash('sha256', implode('|', [$this->embedderAdapter, $this->embedderModel, $this->dimensions, $this->documentPrefix, $this->chunkCharacters, $this->chunkOverlapPercent])), 0, 16);
    }

    /** The collection of a tenant's slot: `<prefix>_<tenant id>_<slot>` (named from the tenant's id only) */
    public function buildCollectionName(string $tenantId, string $slot = self::ACTIVE_SLOT): string
    {
        return $this->collectionPrefix . '_' . str_replace('-', '_', $tenantId) . '_' . $slot;
    }

    public static function findQdrantUrl(): ?string
    {
        $qdrantUrl = trim((string)(Config::getEnv(self::QDRANT_URL_ENV_NAME) ?: ''));
        return $qdrantUrl !== '' ? rtrim($qdrantUrl, '/') : null;
    }

    public static function findEmbedderUrl(): ?string
    {
        $embedderUrl = trim((string)(Config::getEnv(self::EMBEDDER_URL_ENV_NAME) ?: ''));
        return $embedderUrl !== '' ? rtrim($embedderUrl, '/') : null;
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic('contentIndexSettings');
    }
}
