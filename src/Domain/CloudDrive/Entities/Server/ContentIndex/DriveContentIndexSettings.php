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

    /**
     * The base URL of the embedder for query vectors (a platform value), optional: a second embedder serving the same
     * model with the same settings, so a search never waits behind index batches; unset = {@see EMBEDDER_URL_ENV_NAME}
     */
    public const string EMBEDDER_QUERY_URL_ENV_NAME = 'PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL';

    /** The embedder's key (a secret), when it wants one */
    public const string EMBEDDER_API_KEY_ENV_NAME = 'PLATFORM_CLOUDDRIVE_EMBEDDER_API_KEY';

    /** Passages per call to the embedder when `embedder.batchSize` is not set (holds on a CPU-only embedder) */
    public const int DEFAULT_EMBEDDER_BATCH_SIZE = 8;

    /** The derived timeout of one embedder call in a job is at least this many seconds */
    public const int MIN_DERIVED_EMBEDDER_TIMEOUT_SECONDS = 30;

    /** Seconds per passage of a batch in the derived timeout ({@see deriveEmbedderTimeoutSeconds()}) */
    public const int DERIVED_EMBEDDER_TIMEOUT_SECONDS_PER_PASSAGE = 8;

    /** Passages a `drive_index` job embeds for one file at most before it queues the file's task again */
    public const int DEFAULT_MAX_PASSAGES_PER_TASK_RUN = 64;

    /** Seconds a `drive_index` job embeds for one file at most by default before it queues the file's task again */
    public const int DEFAULT_MAX_SECONDS_PER_TASK_RUN = 60;

    /** Passages of a file that get a meaning vector by default (the rest is found by its words); 0 = every passage */
    public const int DEFAULT_MAX_DENSE_PASSAGES_PER_FILE = 64;

    /** Hours a file counts as recently changed by default (its text, read later, is indexed before a backfill's) */
    public const int DEFAULT_FRESH_HOURS = 24;

    /** Seconds one index batch may take at most by default; past the measured rate the batch shrinks */
    public const int DEFAULT_MAX_BATCH_SECONDS = 15;

    /** Seconds of a query vector's call by default (the meaning deadline bounds it further) */
    public const float DEFAULT_QUERY_EMBEDDER_TIMEOUT_SECONDS = 6.0;

    /** Milliseconds the meaning part of a content search may take by default; past it the search answers by words and name */
    public const int DEFAULT_MEANING_DEADLINE_MILLISECONDS = 1500;

    /**
     * `meaningColdAfterIdleSeconds`: when no query vector was answered for this long (or none since the cache was
     * empty), the model may have been unloaded or the embedder restarted: the next query gets
     * `meaningColdDeadlineMilliseconds` (0 = off). 300 is Ollama's default `keep_alive`.
     */
    public const int DEFAULT_MEANING_COLD_AFTER_IDLE_SECONDS = 300;

    /** `meaningColdDeadlineMilliseconds`: the deadline of the first query vector after the idle time (a cold model loads) */
    public const int DEFAULT_MEANING_COLD_DEADLINE_MILLISECONDS = 6000;

    /**
     * An extra floor for a file found only by the meaning of its facts (name, path, description, tags); 0 = none (the
     * quality cut decides: {@see DEFAULT_MEANING_MIN_SCORE}, {@see DEFAULT_MEANING_RELATIVE_MARGIN}). Was 0.5 up to
     * 3.7.x: it dropped every one-word cross-language hit (a one-word query reaches about 0.3 to 0.45 on Qwen3-Embedding-0.6B)
     */
    public const float DEFAULT_FACTS_MEANING_SCORE_FLOOR = 0.0;

    /** The engine's similarity floor of the dense candidates (lower: the quality cut decides relative to the best) */
    public const float DEFAULT_DENSE_SCORE_THRESHOLD = 0.25;

    /**
     * `denseSearch.hnswEf` (3.15.6): the breadth of the engine's graph search for the meaning candidates (0 = the
     * engine's default). With {@see DEFAULT_DENSE_SEARCH_OVERSAMPLING} the closest passages are found as an exact search
     * finds them: up to 3.15.5 the engine ranked by its int8 copy of the vectors only, and a query whose best passage
     * is about 0.3–0.45 lost that passage to near neighbours (a file found one run, missed the next)
     */
    public const int DEFAULT_DENSE_SEARCH_HNSW_EF = 512;

    /**
     * `denseSearch.oversampling` (3.15.6): this many times the candidates are taken by the int8 copy and ranked again
     * by the full vectors (rescore); 0 = the engine's default (no oversampling)
     */
    public const float DEFAULT_DENSE_SEARCH_OVERSAMPLING = 3.0;

    /**
     * Quality cut: a hit found by meaning only needs at least this similarity (0.37 from 3.15.5, 0.32 before: the
     * replay of a field set, `tests/Unit/ContentIndex/Fixtures/meaning-cut-replay.json`, showed foreign queries at
     * 0.32–0.36 above the cut; right files start at 0.40 there, one at 0.368 is lost)
     */
    public const float DEFAULT_MEANING_MIN_SCORE = 0.37;

    /** Quality cut: a hit found by meaning only is at most this far below the best meaning hit of the search */
    public const float DEFAULT_MEANING_RELATIVE_MARGIN = 0.05;

    /**
     * `qualityCut.meaningUncertainMinSpread`: a search with only meaning hits keeps them above the cut only when the
     * best similarity stands at least this share above the fifth best (0 = the guard is off); 0.15 from 3.15.5 (0.1
     * before: a foreign query at 0.47 with a spread of 0.13 showed two hits as certain; the replay is the same from
     * 0.13 to 0.2)
     */
    public const float DEFAULT_MEANING_UNCERTAIN_MIN_SPREAD = 0.15;

    /** `qualityCut.meaningUncertainBestScoreFloor`: ... and the best similarity reaches this (0 = no floor) */
    public const float DEFAULT_MEANING_UNCERTAIN_BEST_SCORE_FLOOR = 0.0;

    /**
     * `qualityCut.meaningUncertainKeepMinSimilarity` (3.15.3): a weak spread empties the answer only while the best
     * similarity is below this; at or above it the meaning hits keep the normal cut and `isMeaningUncertain` is only
     * a signal (0 = the spread always empties). A wider scope holds more near-equal files, so the spread alone hid in
     * all places what one space showed: a question at 0.51 (the space: 44 hits), while a search whose best is 0.40
     * stays empty, and so does the field's noise at 0.46 beside 32 candidates as close. Calibrated for Qwen3-Embedding-0.6B with its query instruction
     */
    public const float DEFAULT_MEANING_UNCERTAIN_KEEP_MIN_SIMILARITY = 0.48;

    /**
     * `qualityCut.meaningUncertainGuessHits` (3.15.5): below `meaningUncertainKeepMinSimilarity` a weak spread keeps
     * this many of the closest MEANING hits above the cut as a guess (`isMeaningUncertain` true) instead of none; a
     * hidden right file costs more than a shown guess marked as one (0 = none, as up to 3.15.4)
     */
    public const int DEFAULT_MEANING_UNCERTAIN_GUESS_HITS = 1;

    /**
     * `qualityCut.meaningBesideWordsMinShare`: beside a file found by words, a meaning hit stays above the cut only with
     * at least this share of that file's similarity (0 = off)
     */
    public const float DEFAULT_MEANING_BESIDE_WORDS_MIN_SHARE = 0.9;

    /**
     * `qualityCut.meaningFloor`: a MEANING hit whose cosine similarity is below this lies below the cut; when no hit
     * stays above it, the answer says `isMeaningUncertain` (0 = off). Off by default (3.15.2; 0.48 in 3.15.1): 40
     * labelled pairs of paraphrase queries showed right files at 0.28 to 0.42 and wrong top hits at 0.29 to 0.54 with the
     * shipped embedder, no value separates them. Model-specific: tune it from `bestMeaningSimilarity` of known wrong and
     * right answers (`tests/Evaluation`).
     */
    public const float DEFAULT_MEANING_FLOOR = 0.0;

    /**
     * `qualityCut.translationUnderstoodMinSimilarity`: a translation hit above the cut at least this close by meaning
     * makes the query a word its translations understood, no typo: no spelling offer. 0 (3.15.3; 0.5 in 3.15.2) = any
     * translation hit above the cut (it holds the translated term as whole words): "zahn" found 13 tooth pictures in
     * the field, the best at 0.49, and still offered "zahl" at 0.5
     */
    public const float DEFAULT_TRANSLATION_UNDERSTOOD_MIN_SIMILARITY = 0.0;


    /** `qualityCut.meaningFloorMode` FIXED: every MEANING hit below `meaningFloor` lies below the cut */
    public const string MEANING_FLOOR_MODE_FIXED = 'FIXED';

    /**
     * `qualityCut.meaningFloorMode` RELATIVE: a MEANING hit stays with at least `meaningFloorMin` and at most
     * `meaningFloorMargin` below the answer's best MEANING hit (`meaningFloor` unused)
     */
    public const string MEANING_FLOOR_MODE_RELATIVE = 'RELATIVE';

    /**
     * `qualityCut.meaningFloorMode` TEXT_LENGTH: the floor of a hit rises with its file's text from
     * `meaningFloorShortText` (an empty text) to `meaningFloor` (`meaningFloorFullTextCharacters` and more); a hit
     * whose text length is not known (a picture's facts) has `meaningFloor`
     */
    public const string MEANING_FLOOR_MODE_TEXT_LENGTH = 'TEXT_LENGTH';

    /** @var string[] */
    public const array MEANING_FLOOR_MODES = [self::MEANING_FLOOR_MODE_FIXED, self::MEANING_FLOOR_MODE_RELATIVE, self::MEANING_FLOOR_MODE_TEXT_LENGTH];

    /** `qualityCut.meaningFloorMin` (RELATIVE) */
    public const float DEFAULT_MEANING_FLOOR_MIN = 0.4;

    /** `qualityCut.meaningFloorMargin` (RELATIVE) */
    public const float DEFAULT_MEANING_FLOOR_MARGIN = 0.06;

    /** `qualityCut.meaningFloorShortText` (TEXT_LENGTH) */
    public const float DEFAULT_MEANING_FLOOR_SHORT_TEXT = 0.4;

    /** `qualityCut.meaningFloorFullTextCharacters` (TEXT_LENGTH) */
    public const int DEFAULT_MEANING_FLOOR_FULL_TEXT_CHARACTERS = 2000;

    /**
     * `qualityCut.meaningBesideWordsMinSimilarity`: beside a file found by the query's own words (a literal class), a
     * MEANING hit needs at least this cosine similarity (0 = off until the field values are known)
     */
    public const float DEFAULT_MEANING_BESIDE_WORDS_MIN_SIMILARITY = 0.0;

    /**
     * `qualityCut.meaningBesideNamePrefixMaxLetters`: a one-word query of at most this many letters that names files
     * by their name (EXACT_NAME, NAME_PREFIX: "lernk") keeps no MEANING hit above the cut (0 = off)
     */
    public const int DEFAULT_MEANING_BESIDE_NAME_PREFIX_MAX_LETTERS = 5;

    /**
     * `qualityCut.translatedOnlyMaxHitsAboveCut`: when no file matched by its name or all its words, at most this many
     * translation hits (TRANSLATED_WORDS) stay above the cut, the best first (0 = no cap)
     */
    public const int DEFAULT_TRANSLATED_ONLY_MAX_HITS_ABOVE_CUT = 10;

    /**
     * `qualityCut.someWordsMaxHitsAboveCut`: beside a hit of a better class or a meaning hit above the cut, at most this
     * many hits holding only some of the query's words (SOME_WORDS) stay above it, the best first (0 = no cap)
     */
    public const int DEFAULT_SOME_WORDS_MAX_HITS_ABOVE_CUT = 5;

    /** Quality cut: a hit holding some, not all, of the query's words holds at least this share of them */
    public const float DEFAULT_MIN_WORD_COVERAGE = 0.5;

    /** Quality cut: a hit holding some of the query's words is at most this share of words behind the best hit */
    public const float DEFAULT_MAX_WORD_COVERAGE_GAP = 0.25;

    /**
     * The instruction before a query: Qwen3-Embedding wants it on the query only. The model's own web search
     * instruction (3.15.2): in the meaning evaluation (`tests/Evaluation`, 0.6B) 19 of 20 described files at rank 1
     * (the earlier "in any language, retrieve files" wording 17) and 9 of 12 word-like queries (names, numbers, file
     * names; before 5), German and English alike. A change needs no re-embedding (query side only, cached per prefix).
     */
    public const string DEFAULT_QUERY_PREFIX = "Instruct: Given a web search query, retrieve relevant passages that answer the query\nQuery: ";

    /** The slot S1 uses (plan: two slots per tenant, `a` and `b`) */
    public const string ACTIVE_SLOT = 'a';

    public bool $isEnabled = false;

    public string $engine = self::ENGINE_NONE;

    public string $collectionPrefix = 'drive';

    public string $embedderAdapter = self::EMBEDDER_NONE;

    public string $embedderModel = '';

    public int $dimensions = 1024;

    public string $queryPrefix = self::DEFAULT_QUERY_PREFIX;

    public string $documentPrefix = '';

    public bool $isEmbedderLeavingCluster = false;

    /**
     * @var int Seconds of one embedder call in a job: `embedder.timeoutSeconds` when set, else derived from the batch
     * size ({@see deriveEmbedderTimeoutSeconds()})
     */
    public int $embedderTimeoutSeconds = 64;

    /** @var bool Whether `embedder.timeoutSeconds` is set (an explicit setting always wins over the derived value) */
    public bool $isEmbedderTimeoutSet = false;

    public float $queryEmbedderTimeoutSeconds = self::DEFAULT_QUERY_EMBEDDER_TIMEOUT_SECONDS;

    /**
     * @var int Seconds one index batch may take: from the measured seconds per passage the next batch is cut to fit
     * (at least one passage, at most `batchSize`), so a query on the same embedder waits a few seconds at most (0 = off)
     */
    public int $embedderMaxBatchSeconds = self::DEFAULT_MAX_BATCH_SECONDS;

    /** @var int Milliseconds of the meaning part of a content search (query vector); past it: words and name only */
    public int $meaningDeadlineMilliseconds = self::DEFAULT_MEANING_DEADLINE_MILLISECONDS;

    /** `meaningColdAfterIdleSeconds` ({@see DEFAULT_MEANING_COLD_AFTER_IDLE_SECONDS}) */
    public int $meaningColdAfterIdleSeconds = self::DEFAULT_MEANING_COLD_AFTER_IDLE_SECONDS;

    /** `meaningColdDeadlineMilliseconds` ({@see DEFAULT_MEANING_COLD_DEADLINE_MILLISECONDS}) */
    public int $meaningColdDeadlineMilliseconds = self::DEFAULT_MEANING_COLD_DEADLINE_MILLISECONDS;

    /** @var float A hit found only by the meaning of a file's facts point needs this similarity (else it is dropped) */
    public float $factsMeaningScoreFloor = self::DEFAULT_FACTS_MEANING_SCORE_FLOOR;

    /** @var bool Whether the quality cut runs (`qualityCut.enabled`, default true): weak hits are left out and counted */
    public bool $isQualityCutEnabled = true;

    /** @var float `qualityCut.meaningMinScore` */
    public float $meaningMinScore = self::DEFAULT_MEANING_MIN_SCORE;

    /** @var float `qualityCut.meaningRelativeMargin` */
    public float $meaningRelativeMargin = self::DEFAULT_MEANING_RELATIVE_MARGIN;

    /** @var float `qualityCut.meaningUncertainMinSpread` */
    public float $meaningUncertainMinSpread = self::DEFAULT_MEANING_UNCERTAIN_MIN_SPREAD;

    /** @var float `qualityCut.meaningUncertainBestScoreFloor` */
    public float $meaningUncertainBestScoreFloor = self::DEFAULT_MEANING_UNCERTAIN_BEST_SCORE_FLOOR;

    /** @var float `qualityCut.meaningUncertainKeepMinSimilarity` ({@see DEFAULT_MEANING_UNCERTAIN_KEEP_MIN_SIMILARITY}) */
    public float $meaningUncertainKeepMinSimilarity = self::DEFAULT_MEANING_UNCERTAIN_KEEP_MIN_SIMILARITY;

    /** @var int `qualityCut.meaningUncertainGuessHits` ({@see DEFAULT_MEANING_UNCERTAIN_GUESS_HITS}) */
    public int $meaningUncertainGuessHits = self::DEFAULT_MEANING_UNCERTAIN_GUESS_HITS;

    /** @var float `qualityCut.meaningBesideWordsMinShare` */
    public float $meaningBesideWordsMinShare = self::DEFAULT_MEANING_BESIDE_WORDS_MIN_SHARE;

    /** @var float `qualityCut.meaningFloor` ({@see DEFAULT_MEANING_FLOOR}) */
    public float $meaningFloor = self::DEFAULT_MEANING_FLOOR;

    /** `qualityCut.translationUnderstoodMinSimilarity` ({@see DEFAULT_TRANSLATION_UNDERSTOOD_MIN_SIMILARITY}) */
    public float $translationUnderstoodMinSimilarity = self::DEFAULT_TRANSLATION_UNDERSTOOD_MIN_SIMILARITY;

    /** `qualityCut.meaningFloorMode` ({@see MEANING_FLOOR_MODES}; an unknown value is FIXED) */
    public string $meaningFloorMode = self::MEANING_FLOOR_MODE_FIXED;

    /** `qualityCut.meaningFloorMin` ({@see DEFAULT_MEANING_FLOOR_MIN}) */
    public float $meaningFloorMin = self::DEFAULT_MEANING_FLOOR_MIN;

    /** `qualityCut.meaningFloorMargin` ({@see DEFAULT_MEANING_FLOOR_MARGIN}) */
    public float $meaningFloorMargin = self::DEFAULT_MEANING_FLOOR_MARGIN;

    /** `qualityCut.meaningFloorShortText` ({@see DEFAULT_MEANING_FLOOR_SHORT_TEXT}) */
    public float $meaningFloorShortText = self::DEFAULT_MEANING_FLOOR_SHORT_TEXT;

    /** `qualityCut.meaningFloorFullTextCharacters` ({@see DEFAULT_MEANING_FLOOR_FULL_TEXT_CHARACTERS}) */
    public int $meaningFloorFullTextCharacters = self::DEFAULT_MEANING_FLOOR_FULL_TEXT_CHARACTERS;

    /** @var float `qualityCut.meaningBesideWordsMinSimilarity` ({@see DEFAULT_MEANING_BESIDE_WORDS_MIN_SIMILARITY}) */
    public float $meaningBesideWordsMinSimilarity = self::DEFAULT_MEANING_BESIDE_WORDS_MIN_SIMILARITY;

    /** `qualityCut.meaningBesideNamePrefixMaxLetters` ({@see DEFAULT_MEANING_BESIDE_NAME_PREFIX_MAX_LETTERS}) */
    public int $meaningBesideNamePrefixMaxLetters = self::DEFAULT_MEANING_BESIDE_NAME_PREFIX_MAX_LETTERS;

    /** `qualityCut.translatedOnlyMaxHitsAboveCut` ({@see DEFAULT_TRANSLATED_ONLY_MAX_HITS_ABOVE_CUT}) */
    public int $translatedOnlyMaxHitsAboveCut = self::DEFAULT_TRANSLATED_ONLY_MAX_HITS_ABOVE_CUT;

    /** `qualityCut.someWordsMaxHitsAboveCut` ({@see DEFAULT_SOME_WORDS_MAX_HITS_ABOVE_CUT}) */
    public int $someWordsMaxHitsAboveCut = self::DEFAULT_SOME_WORDS_MAX_HITS_ABOVE_CUT;

    /** `qualityCut.translationsBesideNameHits`: translation hits stay above the cut beside a file found by its name (default false) */
    public bool $isTranslationsBesideNameHitsKept = false;

    /** @var float `qualityCut.minWordCoverage` */
    public float $minWordCoverage = self::DEFAULT_MIN_WORD_COVERAGE;

    /** @var float `qualityCut.maxWordCoverageGap` */
    public float $maxWordCoverageGap = self::DEFAULT_MAX_WORD_COVERAGE_GAP;

    public int $embedderBatchSize = self::DEFAULT_EMBEDDER_BATCH_SIZE;

    /**
     * @var int Passages a job embeds for one file at most; past it the progress is stored and the file's task queued
     * again behind the other jobs (0 = the whole file in one job)
     */
    public int $maxPassagesPerTaskRun = self::DEFAULT_MAX_PASSAGES_PER_TASK_RUN;

    /**
     * @var int Seconds a job embeds for one file at most (checked after each batch); past it the progress is stored
     * and the file's task queued again, as after `maxPassagesPerTaskRun` (0 = no time bound)
     */
    public int $maxSecondsPerTaskRun = self::DEFAULT_MAX_SECONDS_PER_TASK_RUN;

    /**
     * @var bool `factsFirst` (default true): a file's task writes its facts (name, path, description, tags, caption) and
     * every passage by its words at once, with the meaning vectors already known; the vectors still owed follow in a
     * task of scope `CONTENT` below it. Off: the passages' vectors are made in the file's own task, the file's points
     * written once they are complete (up to 3.9.x)
     */
    public bool $isFactsFirst = true;

    /**
     * @var bool `freshFirst` (default true): a job takes the most urgent waiting task (a person's change before a
     * backfill, facts before passages), not only the one it was sent for. Needs the column `DriveIndexTasks.priority`
     * (`app:drive:schema:apply`); without it the tasks run in the order of their jobs
     */
    public bool $isFreshFirst = true;

    /**
     * @var bool `reuseVectors` (default true): a passage or facts text whose vector exists (the file's earlier version,
     * the same passage twice, unchanged facts in the index) is not embedded again
     */
    public bool $isVectorReuseEnabled = true;

    /** @var int `freshHours`: a file changed within these hours counts as a person's change when its text or caption is ready */
    public int $freshHours = self::DEFAULT_FRESH_HOURS;

    public float $denseScoreThreshold = self::DEFAULT_DENSE_SCORE_THRESHOLD;

    /** @var int `denseSearch.hnswEf` ({@see DEFAULT_DENSE_SEARCH_HNSW_EF}) */
    public int $denseSearchHnswEf = self::DEFAULT_DENSE_SEARCH_HNSW_EF;

    /** @var float `denseSearch.oversampling` ({@see DEFAULT_DENSE_SEARCH_OVERSAMPLING}) */
    public float $denseSearchOversampling = self::DEFAULT_DENSE_SEARCH_OVERSAMPLING;

    /** @var bool `denseSearch.exact`: every candidate compared with the full vectors (no graph; slower, for checks) */
    public bool $isDenseSearchExact = false;

    public int $chunkCharacters = 1200;

    public int $chunkOverlapPercent = 15;

    public int $maxChunksPerFile = 400;

    /**
     * @var int `chunk.maxDensePerFile`: the first passages of a file that get a meaning vector (dense); the others up
     * to `maxPerFile` are found by their words only and marked so (`isDenseSkipped`, never counted as missing). 0 =
     * every passage (as up to 3.9.x)
     */
    public int $maxDenseChunksPerFile = self::DEFAULT_MAX_DENSE_PASSAGES_PER_FILE;

    public int $maxSourceBytes = 50 * 1024 * 1024;

    public int $extractionTimeoutSeconds = 60;

    /** Bytes of text read from an extractor (`pdftotext`) at most; the rest of a longer text is not read */
    public int $maxExtractedTextBytes = 16 * 1024 * 1024;

    /** Pages of a PDF whose text is read at most (`pdftotext -l`) */
    public int $maxExtractedPages = 1000;

    public DriveIndexDepthRules $depthRules;

    /** @var DriveOcrSettings `contentIndex.ocr`: the pages of a scanned PDF read by tesseract */
    public DriveOcrSettings $ocr;

    public string $defaultDepth = self::DEPTH_CONTENT;

    public float $nameWeight = 1.5;

    public float $contentWeight = 1.0;

    public int $taskMaxAttempts = 5;

    public int $stalePendingTaskMinutes = 30;

    public function __construct()
    {
        $this->depthRules = new DriveIndexDepthRules();
        $this->ocr = new DriveOcrSettings();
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
        $settings->queryPrefix = (string)($embedderConfig['queryPrefix'] ?? self::DEFAULT_QUERY_PREFIX);
        $settings->documentPrefix = (string)($embedderConfig['documentPrefix'] ?? '');
        $settings->isEmbedderLeavingCluster = ($embedderConfig['leavesCluster'] ?? false) === true;
        $settings->queryEmbedderTimeoutSeconds = max(0.2, (float)($embedderConfig['queryTimeoutSeconds'] ?? self::DEFAULT_QUERY_EMBEDDER_TIMEOUT_SECONDS));
        $settings->embedderMaxBatchSeconds = max(0, (int)($embedderConfig['maxBatchSeconds'] ?? self::DEFAULT_MAX_BATCH_SECONDS));
        $settings->meaningDeadlineMilliseconds = max(100, (int)($contentIndexConfig['meaningDeadlineMilliseconds'] ?? self::DEFAULT_MEANING_DEADLINE_MILLISECONDS));
        $settings->meaningColdAfterIdleSeconds = max(0, (int)($contentIndexConfig['meaningColdAfterIdleSeconds'] ?? self::DEFAULT_MEANING_COLD_AFTER_IDLE_SECONDS));
        $settings->meaningColdDeadlineMilliseconds = max(100, (int)($contentIndexConfig['meaningColdDeadlineMilliseconds'] ?? self::DEFAULT_MEANING_COLD_DEADLINE_MILLISECONDS));
        $settings->factsMeaningScoreFloor = (float)($contentIndexConfig['factsMeaningScoreFloor'] ?? self::DEFAULT_FACTS_MEANING_SCORE_FLOOR);
        $settings->embedderBatchSize = max(1, min(256, (int)($embedderConfig['batchSize'] ?? self::DEFAULT_EMBEDDER_BATCH_SIZE)));
        $configuredTimeoutSeconds = $embedderConfig['timeoutSeconds'] ?? null;
        $settings->isEmbedderTimeoutSet = is_numeric($configuredTimeoutSeconds);
        $settings->embedderTimeoutSeconds = $settings->isEmbedderTimeoutSet
            ? max(1, (int)$configuredTimeoutSeconds)
            : static::deriveEmbedderTimeoutSeconds($settings->embedderBatchSize);
        $settings->maxPassagesPerTaskRun = max(0, (int)($contentIndexConfig['maxPassagesPerTaskRun'] ?? self::DEFAULT_MAX_PASSAGES_PER_TASK_RUN));
        $settings->maxSecondsPerTaskRun = max(0, (int)($contentIndexConfig['maxSecondsPerTaskRun'] ?? self::DEFAULT_MAX_SECONDS_PER_TASK_RUN));
        $settings->isFactsFirst = ($contentIndexConfig['factsFirst'] ?? true) !== false;
        $settings->isFreshFirst = ($contentIndexConfig['freshFirst'] ?? true) !== false;
        $settings->isVectorReuseEnabled = ($contentIndexConfig['reuseVectors'] ?? true) !== false;
        $settings->freshHours = max(0, (int)($contentIndexConfig['freshHours'] ?? self::DEFAULT_FRESH_HOURS));
        $settings->denseScoreThreshold = (float)($contentIndexConfig['denseScoreThreshold'] ?? self::DEFAULT_DENSE_SCORE_THRESHOLD);
        $denseSearchConfig = is_array($contentIndexConfig['denseSearch'] ?? null) ? $contentIndexConfig['denseSearch'] : [];
        $settings->denseSearchHnswEf = max(0, (int)($denseSearchConfig['hnswEf'] ?? self::DEFAULT_DENSE_SEARCH_HNSW_EF));
        $settings->denseSearchOversampling = max(0.0, (float)($denseSearchConfig['oversampling'] ?? self::DEFAULT_DENSE_SEARCH_OVERSAMPLING));
        $settings->isDenseSearchExact = ($denseSearchConfig['exact'] ?? false) === true;
        $qualityCutConfig = is_array($contentIndexConfig['qualityCut'] ?? null) ? $contentIndexConfig['qualityCut'] : [];
        $settings->isQualityCutEnabled = ($qualityCutConfig['enabled'] ?? true) !== false;
        $settings->meaningMinScore = (float)($qualityCutConfig['meaningMinScore'] ?? self::DEFAULT_MEANING_MIN_SCORE);
        $settings->meaningRelativeMargin = max(0.0, (float)($qualityCutConfig['meaningRelativeMargin'] ?? self::DEFAULT_MEANING_RELATIVE_MARGIN));
        $settings->meaningUncertainMinSpread = max(0.0, min(1.0, (float)($qualityCutConfig['meaningUncertainMinSpread'] ?? self::DEFAULT_MEANING_UNCERTAIN_MIN_SPREAD)));
        $settings->meaningUncertainBestScoreFloor = max(0.0, min(1.0, (float)($qualityCutConfig['meaningUncertainBestScoreFloor'] ?? self::DEFAULT_MEANING_UNCERTAIN_BEST_SCORE_FLOOR)));
        $settings->meaningUncertainKeepMinSimilarity = max(0.0, min(1.0, (float)($qualityCutConfig['meaningUncertainKeepMinSimilarity'] ?? self::DEFAULT_MEANING_UNCERTAIN_KEEP_MIN_SIMILARITY)));
        $settings->meaningUncertainGuessHits = max(0, (int)($qualityCutConfig['meaningUncertainGuessHits'] ?? self::DEFAULT_MEANING_UNCERTAIN_GUESS_HITS));
        $settings->meaningBesideWordsMinShare = max(0.0, min(1.0, (float)($qualityCutConfig['meaningBesideWordsMinShare'] ?? self::DEFAULT_MEANING_BESIDE_WORDS_MIN_SHARE)));
        $settings->meaningFloor = max(0.0, min(1.0, (float)($qualityCutConfig['meaningFloor'] ?? self::DEFAULT_MEANING_FLOOR)));
        $settings->translationUnderstoodMinSimilarity = max(0.0, min(1.0, (float)($qualityCutConfig['translationUnderstoodMinSimilarity'] ?? self::DEFAULT_TRANSLATION_UNDERSTOOD_MIN_SIMILARITY)));
        $meaningFloorMode = strtoupper((string)($qualityCutConfig['meaningFloorMode'] ?? self::MEANING_FLOOR_MODE_FIXED));
        $settings->meaningFloorMode = in_array($meaningFloorMode, self::MEANING_FLOOR_MODES, true) ? $meaningFloorMode : self::MEANING_FLOOR_MODE_FIXED;
        $settings->meaningFloorMin = max(0.0, min(1.0, (float)($qualityCutConfig['meaningFloorMin'] ?? self::DEFAULT_MEANING_FLOOR_MIN)));
        $settings->meaningFloorMargin = max(0.0, min(1.0, (float)($qualityCutConfig['meaningFloorMargin'] ?? self::DEFAULT_MEANING_FLOOR_MARGIN)));
        $settings->meaningFloorShortText = max(0.0, min(1.0, (float)($qualityCutConfig['meaningFloorShortText'] ?? self::DEFAULT_MEANING_FLOOR_SHORT_TEXT)));
        $settings->meaningFloorFullTextCharacters = max(1, (int)($qualityCutConfig['meaningFloorFullTextCharacters'] ?? self::DEFAULT_MEANING_FLOOR_FULL_TEXT_CHARACTERS));
        $settings->meaningBesideWordsMinSimilarity = max(0.0, min(1.0, (float)($qualityCutConfig['meaningBesideWordsMinSimilarity'] ?? self::DEFAULT_MEANING_BESIDE_WORDS_MIN_SIMILARITY)));
        $settings->meaningBesideNamePrefixMaxLetters = max(0, (int)($qualityCutConfig['meaningBesideNamePrefixMaxLetters'] ?? self::DEFAULT_MEANING_BESIDE_NAME_PREFIX_MAX_LETTERS));
        $settings->translatedOnlyMaxHitsAboveCut = max(0, (int)($qualityCutConfig['translatedOnlyMaxHitsAboveCut'] ?? self::DEFAULT_TRANSLATED_ONLY_MAX_HITS_ABOVE_CUT));
        $settings->someWordsMaxHitsAboveCut = max(0, (int)($qualityCutConfig['someWordsMaxHitsAboveCut'] ?? self::DEFAULT_SOME_WORDS_MAX_HITS_ABOVE_CUT));
        $settings->isTranslationsBesideNameHitsKept = ($qualityCutConfig['translationsBesideNameHits'] ?? false) === true;
        $settings->minWordCoverage = max(0.0, min(1.0, (float)($qualityCutConfig['minWordCoverage'] ?? self::DEFAULT_MIN_WORD_COVERAGE)));
        $settings->maxWordCoverageGap = max(0.0, min(1.0, (float)($qualityCutConfig['maxWordCoverageGap'] ?? self::DEFAULT_MAX_WORD_COVERAGE_GAP)));
        $chunkConfig = is_array($contentIndexConfig['chunk'] ?? null) ? $contentIndexConfig['chunk'] : [];
        $settings->chunkCharacters = max(200, (int)($chunkConfig['characters'] ?? 1200));
        $settings->chunkOverlapPercent = max(0, min(50, (int)($chunkConfig['overlapPercent'] ?? 15)));
        $settings->maxChunksPerFile = max(1, (int)($chunkConfig['maxPerFile'] ?? 400));
        $settings->maxDenseChunksPerFile = max(0, (int)($chunkConfig['maxDensePerFile'] ?? self::DEFAULT_MAX_DENSE_PASSAGES_PER_FILE));
        $settings->maxSourceBytes = max(1, (int)($contentIndexConfig['maxSourceBytes'] ?? 50 * 1024 * 1024));
        $settings->extractionTimeoutSeconds = max(1, (int)($contentIndexConfig['extractionTimeoutSeconds'] ?? 60));
        $settings->maxExtractedTextBytes = max(1024, (int)($contentIndexConfig['maxExtractedTextBytes'] ?? 16 * 1024 * 1024));
        $settings->maxExtractedPages = max(1, (int)($contentIndexConfig['maxExtractedPages'] ?? 1000));
        $settings->ocr = DriveOcrSettings::fromArray(is_array($contentIndexConfig['ocr'] ?? null) ? $contentIndexConfig['ocr'] : []);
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

    /**
     * The timeout of one embedder call in a job when `embedder.timeoutSeconds` is not set: 8 s per passage of a batch,
     * at least 30 s (a CPU-only embedder takes up to 2 s per passage; a batch of 8 gets 64 s).
     */
    public static function deriveEmbedderTimeoutSeconds(int $batchSize): int
    {
        return max(self::MIN_DERIVED_EMBEDDER_TIMEOUT_SECONDS, max(1, $batchSize) * self::DERIVED_EMBEDDER_TIMEOUT_SECONDS_PER_PASSAGE);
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

    /** Whether a passage gets a meaning vector: within `chunk.maxDensePerFile` (0 = every passage) */
    public function isDenseChunk(int $chunkNumber): bool
    {
        return $this->maxDenseChunksPerFile === 0 || $chunkNumber < $this->maxDenseChunksPerFile;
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

    /** The embedder of query vectors: {@see EMBEDDER_QUERY_URL_ENV_NAME} when set, else the index's embedder */
    public static function findQueryEmbedderUrl(): ?string
    {
        $queryEmbedderUrl = trim((string)(Config::getEnv(self::EMBEDDER_QUERY_URL_ENV_NAME) ?: ''));
        return $queryEmbedderUrl !== '' ? rtrim($queryEmbedderUrl, '/') : static::findEmbedderUrl();
    }

    public function uniqueKey(): string
    {
        return self::uniqueKeyStatic('contentIndexSettings');
    }

    /**
     * The meaning floor of one MEANING hit by `qualityCut.meaningFloorMode`: FIXED `meaningFloor`; RELATIVE the higher of
     * `meaningFloorMin` and the best MEANING similarity of the answer less `meaningFloorMargin`; TEXT_LENGTH from
     * `meaningFloorShortText` (no text) up to `meaningFloor` (`meaningFloorFullTextCharacters` or more), `meaningFloor`
     * when the length is not known. FIXED and TEXT_LENGTH are off with `meaningFloor` 0, RELATIVE has its own values.
     */
    public function findMeaningFloorOfHit(?int $textCharacters, float $bestMeaningSimilarity): float
    {
        if ($this->meaningFloor <= 0.0 && $this->meaningFloorMode !== self::MEANING_FLOOR_MODE_RELATIVE) {
            return 0.0;
        }
        return match ($this->meaningFloorMode) {
            self::MEANING_FLOOR_MODE_RELATIVE => max($this->meaningFloorMin, $bestMeaningSimilarity - $this->meaningFloorMargin),
            self::MEANING_FLOOR_MODE_TEXT_LENGTH => $textCharacters === null
                ? $this->meaningFloor
                : $this->meaningFloorShortText + ($this->meaningFloor - $this->meaningFloorShortText) * min(1.0, max(0, $textCharacters) / $this->meaningFloorFullTextCharacters),
            default => $this->meaningFloor,
        };
    }
}
