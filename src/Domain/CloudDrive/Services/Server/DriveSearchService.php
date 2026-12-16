<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodeListItems;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchFacets;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchPlaceCount;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchPlaceCounts;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRecognizedFilters;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveTextRange;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchRun;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveQueryEmbedding;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchDayWindow;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchOutcome;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchPage;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveNodeListQuery;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveNodes;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchScope;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveTextRanges;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Nodes\DriveSearchResult;
use DDD\Domain\CloudDrive\Entities\Server\Nodes\DriveSearchRequest as ServerDriveSearchRequest;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpace;
use DDD\Domain\CloudDrive\Entities\Spaces\DriveSpaces;
use DDD\Domain\CloudDrive\Repo\DB\Server\Spaces\DBDriveSpace;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveSparseTextEncoder;
use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\DDDService;
use DDD\Infrastructure\Services\Service;
use DDD\Presentation\Api\Server\CloudDrive\Security\DriveRequestSubscriber;
use DDD\DDDBundle;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use DateTimeZone;
use Throwable;

/**
 * A person's search over our own spaces at once (the file manager's "search in every place"): every space the caller
 * reads by the drive's space rights ({@see \DDD\Domain\CloudDrive\Repo\DB\Spaces\DBDriveSpace::applyRightsToSpaceQuery()},
 * with the caller's audience), external spaces never (they are searched one by one through their connection). One
 * query over all those spaces ({@see DriveNodesService::findNodesOfSpacesByListQuery()}), offset pages. `inContent`
 * true searches the files' content where the tenant has the content index ({@see DriveContentSearchService}: names,
 * words and meaning fused, every hit accepted by PostgreSQL); without it, or when the index does not answer, the
 * search answers by name and names `inContent` an unsupported filter, never dropped silently and never an error.
 */
class DriveSearchService extends Service
{
    /** A search taking this long logs its stages (`[CloudDrive] search took … ms: …`) */
    public const int SLOW_SEARCH_MILLISECONDS = 1000;

    /** Values of the answer's `skippedStages` (the client's `DriveSearchResult::SKIPPED_STAGE_*` name the same) */
    public const string SKIPPED_STAGE_MEANING = 'MEANING';

    public const string SKIPPED_STAGE_FURTHER_MATCHES = 'FURTHER_MATCHES';

    public const string SKIPPED_STAGE_MEANING_SENTENCES = 'MEANING_SENTENCES';

    public const string SKIPPED_STAGE_PLACE_COUNTS = 'PLACE_COUNTS';

    public const string SKIPPED_STAGE_FACETS = 'FACETS';

    /** Some hits of the page come without their passage: the passages' time or the request's deadline was spent (`passageOmittedReason` BUDGET) */
    public const string SKIPPED_STAGE_PASSAGES = 'PASSAGES';

    /** The smallest and largest `deadlineMilliseconds` a request may give (a value outside is clamped) */
    public const int MIN_DEADLINE_MILLISECONDS = 500;

    public const int MAX_DEADLINE_MILLISECONDS = 120000;

    /** The content search did not answer: the answer is by name only ({@see DriveQueryEmbedding::SKIPPED_REASON_INDEX_UNAVAILABLE}) */
    public const string SKIPPED_STAGE_CONTENT = 'CONTENT';

    /** The answer's `orderedBy` for a search without words: newest change first (the client's `DriveSearchResult::ORDERED_BY_MODIFIED`) */
    public const string ORDERED_BY_MODIFIED = 'MODIFIED';

    /** @var int The most spaces one search covers; more readable spaces mark the answer as cut */
    public const int MAX_SPACES = 500;

    public const int DEFAULT_LIMIT = 50;

    public const int MAX_LIMIT = 200;

    /**
     * One page of hits in every readable space of ours (or only in those of `$onlySpaceIds` the caller reads; an id
     * the caller does not read yields no hit), files first, each with its space. System nodes (`work/`, `.agent/`) by
     * `$includeSystem` as the lists take it: true everywhere, false nowhere, null only in the spaces the caller manages
     * ({@see findSpaceIdsShowingSystemNodes()}).
     *
     * Around the search, on request: filters recognised in the words ({@see applyQueryUnderstanding()}), a spelling
     * suggestion or correction when nothing was found ({@see DriveSearchSpellingService}), the counts of the places
     * and the facets; always the breadcrumb of each hit (`folderNames`). `$scopeSpace` names the space of a space
     * search (C3): its places are the folder, the space and every space; else every space only.
     *
     * @param int[] $onlySpaceIds
     * @throws BadRequestException no words and no filter, a bad continuation or size
     */
    public function searchReadableSpaces(DriveSearchRequest $driveSearchRequest, array $onlySpaceIds = [], ?bool $includeSystem = null, ?DriveSpace $scopeSpace = null): DriveSearchResult
    {
        $startedAt = hrtime(true);
        $deadlineMilliseconds = static::findDeadlineMillisecondsOfRequest($driveSearchRequest);
        $driveContentSearchService = $this->getDriveContentSearchService();
        $searchDeadlineBefore = $driveContentSearchService->enableSearchDeadline($deadlineMilliseconds !== null ? $startedAt + $deadlineMilliseconds * 1_000_000 : null);
        try {
            return $this->searchReadableSpacesWithinDeadline($driveSearchRequest, $onlySpaceIds, $includeSystem, $scopeSpace, $startedAt);
        } finally {
            $driveContentSearchService->restoreSearchDeadline($searchDeadlineBefore);
        }
    }

    /**
     * The request's `deadlineMilliseconds` (a server request, 3.16.1), clamped to {@see MIN_DEADLINE_MILLISECONDS} ..
     * {@see MAX_DEADLINE_MILLISECONDS}; null when it gives none
     */
    public static function findDeadlineMillisecondsOfRequest(DriveSearchRequest $driveSearchRequest): ?int
    {
        $deadlineMilliseconds = property_exists($driveSearchRequest, 'deadlineMilliseconds') ? $driveSearchRequest->deadlineMilliseconds : null;
        if (!is_int($deadlineMilliseconds) || $deadlineMilliseconds <= 0) {
            return null;
        }
        return max(static::MIN_DEADLINE_MILLISECONDS, min(static::MAX_DEADLINE_MILLISECONDS, $deadlineMilliseconds));
    }

    /**
     * {@see searchReadableSpaces()} under the deadline it set: the ranking runs in full; the passages are read while
     * time is left, a second run for a spelling correction, the place counts and the facets only before the deadline
     *
     * @param int[] $onlySpaceIds
     * @throws BadRequestException
     */
    protected function searchReadableSpacesWithinDeadline(DriveSearchRequest $driveSearchRequest, array $onlySpaceIds, ?bool $includeSystem, ?DriveSpace $scopeSpace, int|float $startedAt): DriveSearchResult
    {
        $stageMilliseconds = [];
        $driveSearchRequest->requireValidSizes();
        $recognizedFilters = $this->applyQueryUnderstanding($driveSearchRequest);
        $stageMilliseconds['understand'] = static::findElapsedMilliseconds($startedAt);
        if (trim($driveSearchRequest->query) === '' && !$driveSearchRequest->hasFilters()) {
            throw new BadRequestException('A search needs words or a filter.');
        }
        $offset = static::parseContinuation($driveSearchRequest->continuation);
        $limit = max(1, min(static::MAX_LIMIT, $driveSearchRequest->limit ?? static::DEFAULT_LIMIT));
        $stageStartedAt = hrtime(true);
        $readableSpaces = $this->findReadableSpaces();
        $searchedSpaces = $this->selectSearchedSpaces($readableSpaces, $onlySpaceIds);
        $includeSystemOfSpaceIds = $this->findSpaceIdsShowingSystemNodes($searchedSpaces, $includeSystem);
        $stageMilliseconds['spaces'] = static::findElapsedMilliseconds($stageStartedAt);
        $stageStartedAt = hrtime(true);
        // a page that also counts its places or facets ranks the counting run's candidates at once: the one run serves
        // the page, the count of every searched space and the facets (instead of up to three runs)
        $countingCandidateLimit = ((bool)($driveSearchRequest->placeCounts ?? false) || (bool)($driveSearchRequest->facets ?? false)) ? DriveContentSearchService::MAX_CANDIDATES : null;
        // a "translation" that is the query spelt right ("lernkartne" -> "lernkarten") is a correction, not a translation:
        // it leaves the translated terms and is searched as the corrected query (with every name class) when the query
        // finds nothing literally
        $spellingOfTranslations = ($driveSearchRequest->literalQuery ?? false) === true ? null : static::findSpellingOfTranslatedTerms($driveSearchRequest->query, static::findTranslatedTermsOfRequest($driveSearchRequest));
        if ($spellingOfTranslations !== null) {
            $driveSearchRequest = clone $driveSearchRequest;
            $driveSearchRequest->translatedTerms = array_values(array_filter(static::findTranslatedTermsOfRequest($driveSearchRequest), static fn (string $term): bool => $term !== $spellingOfTranslations));
        }
        $driveSearchOutcome = $this->runSearch($driveSearchRequest, $readableSpaces, $searchedSpaces, $includeSystemOfSpaceIds, $offset, $limit, $countingCandidateLimit);
        $stageMilliseconds['run'] = static::findElapsedMilliseconds($stageStartedAt);
        $stageStartedAt = hrtime(true);
        $driveSearchResult = $driveSearchOutcome->driveSearchResult;
        static::setPropertyWhenKnown($driveSearchResult, 'recognizedFilters', $recognizedFilters);
        $searchedRequest = $driveSearchRequest;
        // nothing found literally (no hit, or only meaning, some-words or description hits): a spelling suggestion
        if ($offset === 0 && !$driveSearchOutcome->hasLiteralHits() && $searchedSpaces->count() > 0 && !$this->getDriveContentSearchService()->isSearchDeadlineSpent()) {
            $correctedQuery = $spellingOfTranslations ?? $this->findSpellingCorrection($driveSearchRequest, static::findSpaceIds($searchedSpaces));
            // the correction replaces the query only when the query and its translations found no file by a word, or
            // when the translations themselves name it (the model spelt the query right); else (a real word found by
            // its translations, a query of which some words hit) it is offered only
            $isCorrectionNamedByTranslations = $correctedQuery !== null && ($spellingOfTranslations !== null || static::findSpellingOfTranslatedTerms($driveSearchRequest->query, static::findTranslatedTermsOfRequest($driveSearchRequest)) === $correctedQuery
                || in_array(DriveContentSearchService::foldTermWithoutSeparators($correctedQuery), array_map([DriveContentSearchService::class, 'foldTermWithoutSeparators'], static::findTranslatedTermsOfRequest($driveSearchRequest)), true));
            $correctedOutcome = null;
            // a typo found only by its translations ("lernkatren" -> "flashcards"): its translations say what was meant
            $isTypoFoundByTranslations = $correctedQuery !== null && $driveSearchOutcome->contentSearchPage?->run?->hasWordHits() === true
                && $driveSearchOutcome->isCorrectionAllowed($driveSearchRequest->query);
            if ($correctedQuery !== null && (bool)($driveSearchRequest->autoCorrect ?? false) && ($isCorrectionNamedByTranslations || $driveSearchOutcome->isCorrectionAllowed($driveSearchRequest->query))) {
                $correctedRequest = clone $driveSearchRequest;
                $correctedRequest->query = $correctedQuery;
                // translations of the misspelt word are searched beside a correction the model gave (they translate the
                // same thing); else they were made of the misspelt word and are left out
                if (property_exists($correctedRequest, 'translatedTerms')) {
                    $correctedRequest->translatedTerms = $isCorrectionNamedByTranslations || $isTypoFoundByTranslations
                        ? array_values(array_filter(static::findTranslatedTermsOfRequest($driveSearchRequest), static fn (string $term): bool => DriveContentSearchService::foldTermWithoutSeparators($term) !== DriveContentSearchService::foldTermWithoutSeparators($correctedQuery)))
                        : [];
                }
                // the meaning of the typed query serves the corrected one (no second embedder call)
                $correctedOutcome = $this->runSearch($correctedRequest, $readableSpaces, $searchedSpaces, $includeSystemOfSpaceIds, $offset, $limit, $countingCandidateLimit, $driveSearchOutcome->contentSearchPage?->run?->queryEmbedding);
                // a correction that finds nothing by its words either is no answer: the query's own result stays
                if ($correctedOutcome->hasLiteralHits()) {
                    $searchedRequest = $correctedRequest;
                    $driveSearchOutcome = $correctedOutcome;
                    $driveSearchResult = $driveSearchOutcome->driveSearchResult;
                    static::setPropertyWhenKnown($driveSearchResult, 'recognizedFilters', $recognizedFilters);
                    static::setPropertyWhenKnown($driveSearchResult, 'correctedQuery', $correctedQuery);
                    static::setPropertyWhenKnown($driveSearchResult, 'originalQueryHadNoHits', true);
                } else {
                    $correctedQuery = null;
                }
            }
            // a word its translations found close by meaning ("zahn": tooth pictures at 0.60) is no typo: no "zahl" offered
            // (a correction the translations name, "lernkartne" -> "lernkarten", is still offered)
            $isUnderstoodByTranslations = $spellingOfTranslations === null && !$isCorrectionNamedByTranslations
                && $driveSearchOutcome->contentSearchPage?->run?->hasStrongTranslationHitsAboveCut(DriveContentIndexSettings::fromConfig()->translationUnderstoodMinSimilarity) === true;
            if ($correctedQuery !== null && $driveSearchOutcome !== $correctedOutcome && !$isUnderstoodByTranslations) {
                static::setPropertyWhenKnown($driveSearchResult, 'didYouMean', $correctedQuery);
            }
        }
        $stageMilliseconds['spelling'] = static::findElapsedMilliseconds($stageStartedAt);
        if ($searchedSpaces->count() === 0) {
            $this->noteSearchTimings($stageMilliseconds, $driveSearchOutcome, $startedAt);
            return $driveSearchResult;
        }
        $stageStartedAt = hrtime(true);
        $this->getDriveNodesService()->applyFolderNamesToListItems($driveSearchResult->items);
        $stageMilliseconds['folders'] = static::findElapsedMilliseconds($stageStartedAt);
        $driveNodeListQuery = $this->buildListQuery($searchedRequest);
        $contentSearchPage = $driveSearchOutcome->contentSearchPage;
        // past the enrichment budget the answer comes without place counts and facets (null: the screen hides them); the
        // page's passages, further matches and sentences do not count against it (only adds, never the counts' cost)
        $isWithinBudget = !DriveContentSearchService::isEnrichmentBudgetSpent(static::findElapsedMilliseconds($startedAt) - ($contentSearchPage?->enrichmentMilliseconds ?? 0))
            && !$this->getDriveContentSearchService()->isSearchDeadlineSpent();
        if ((bool)($searchedRequest->placeCounts ?? false) && $isWithinBudget) {
            $stageStartedAt = hrtime(true);
            static::setPropertyWhenKnown($driveSearchResult, 'placeCounts', $this->countSearchPlaces($searchedRequest, $driveNodeListQuery, $scopeSpace, $scopeSpace !== null ? $driveNodeListQuery->belowFolderNodeId : null, $includeSystem, $onlySpaceIds, $contentSearchPage?->run, $searchedSpaces, $includeSystemOfSpaceIds));
            $stageMilliseconds['placeCounts'] = static::findElapsedMilliseconds($stageStartedAt);
        }
        if ((bool)($searchedRequest->facets ?? false) && $isWithinBudget) {
            $stageStartedAt = hrtime(true);
            static::setPropertyWhenKnown($driveSearchResult, 'facets', $this->findSearchFacets($searchedRequest, $driveNodeListQuery, static::findSpaceIds($searchedSpaces), $includeSystemOfSpaceIds, $contentSearchPage));
            $stageMilliseconds['facets'] = static::findElapsedMilliseconds($stageStartedAt);
        }
        $skippedStages = [];
        if (!$isWithinBudget && (bool)($searchedRequest->placeCounts ?? false)) {
            $skippedStages[] = static::SKIPPED_STAGE_PLACE_COUNTS;
        }
        if (!$isWithinBudget && (bool)($searchedRequest->facets ?? false)) {
            $skippedStages[] = static::SKIPPED_STAGE_FACETS;
        }
        $this->noteSearchTimings($stageMilliseconds, $driveSearchOutcome, $startedAt, $skippedStages);
        return $driveSearchResult;
    }

    /**
     * The term among a query's translations that is the query spelt right, not a translation: within two edits of it
     * (one for a query of five or six letters; none below), compared folded and without separators, but not equal to
     * it ("lernkarten" for "lernkartne" or "lernkraten"); null when there is none
     *
     * @param string[] $translatedTerms
     */
    public static function findSpellingOfTranslatedTerms(string $query, array $translatedTerms): ?string
    {
        $foldedQuery = DriveContentSearchService::foldTermWithoutSeparators($query);
        $queryLength = strlen($foldedQuery);
        // short words lie one edit apart by chance ("hand"/"hund", "zahn"/"zahl"): one edit from five letters, two from seven
        $maxEdits = $queryLength >= 7 ? 2 : ($queryLength >= 5 ? 1 : 0);
        if ($maxEdits === 0 || $queryLength > 255) {
            return null;
        }
        foreach ($translatedTerms as $translatedTerm) {
            $foldedTerm = DriveContentSearchService::foldTermWithoutSeparators((string)$translatedTerm);
            if ($foldedTerm === '' || $foldedTerm === $foldedQuery || strlen($foldedTerm) > 255) {
                continue;
            }
            if (levenshtein($foldedQuery, $foldedTerm) <= $maxEdits) {
                return trim((string)$translatedTerm);
            }
        }
        return null;
    }

    /**
     * Whether a run's count is as good as a counting run's: it did not stop at its candidate limit, or it ranked
     * {@see DriveContentSearchService::MAX_CANDIDATES} (a counting run stops there too)
     */
    public static function isRunComplete(DriveContentSearchRun $driveContentSearchRun): bool
    {
        return !$driveContentSearchRun->isCandidateLimitReached || $driveContentSearchRun->candidateLimit >= DriveContentSearchService::MAX_CANDIDATES;
    }

    /** Milliseconds since a `hrtime(true)` start */
    protected static function findElapsedMilliseconds(int|float $startedAtNanoseconds): int
    {
        return (int)round((hrtime(true) - $startedAtNanoseconds) / 1_000_000);
    }

    /**
     * The stages of a search as a `Server-Timing` header value (`spaces;dur=4, run;dur=120, names;dur=3, …`): the
     * search's own stages, then the content run's phases (`names`, `embed`, `index`, `translated`, `accept`, `rank`,
     * `passages`, `further`, `sentences`) prefixed `content-`
     *
     * @param array<string, int> $stageMilliseconds stage => milliseconds (method-local map)
     */
    public static function buildServerTiming(array $stageMilliseconds, string $contentPhaseTimings): string
    {
        $entries = [];
        foreach ($stageMilliseconds as $stage => $milliseconds) {
            $entries[] = $stage . ';dur=' . $milliseconds;
        }
        foreach (preg_split('/\s+/', trim($contentPhaseTimings)) ?: [] as $phaseTiming) {
            if (preg_match('/^([a-z]+)=(\d+)$/i', $phaseTiming, $matches) === 1 && $matches[1] !== 'total') {
                $entries[] = 'content-' . $matches[1] . ';dur=' . $matches[2];
            }
        }
        return implode(', ', $entries);
    }

    /**
     * The search's stages on the response (`Server-Timing`, {@see DriveRequestSubscriber::ATTRIBUTE_SERVER_TIMING}) and,
     * past {@see SLOW_SEARCH_MILLISECONDS}, in the log; on the answer `searchTimings` (the same value) and
     * `skippedStages` (what was left out: the meaning part, enrichments past the budget)
     *
     * @param array<string, int> $stageMilliseconds (method-local map)
     * @param string[] $skippedStages the stages left out by the search itself (`SKIPPED_STAGE_*`)
     */
    protected function noteSearchTimings(array $stageMilliseconds, DriveSearchOutcome $driveSearchOutcome, int|float $startedAt, array $skippedStages = []): void
    {
        $stageMilliseconds['total'] = static::findElapsedMilliseconds($startedAt);
        $serverTiming = static::buildServerTiming($stageMilliseconds, $driveSearchOutcome->contentSearchPage?->phaseTimings ?? '');
        // the answer says what it left out and how long each stage took (a client that declares the fields)
        if ($driveSearchOutcome->contentSearchPage?->meaningSkipped === true) {
            array_unshift($skippedStages, static::SKIPPED_STAGE_MEANING);
        }
        $skippedStages = array_values(array_unique([...$skippedStages, ...($driveSearchOutcome->contentSearchPage?->skippedStages ?? []), ...(property_exists($driveSearchOutcome->driveSearchResult, 'skippedStages') ? (array)$driveSearchOutcome->driveSearchResult->skippedStages : [])]));
        static::setPropertyWhenKnown($driveSearchOutcome->driveSearchResult, 'skippedStages', $skippedStages);
        static::setPropertyWhenKnown($driveSearchOutcome->driveSearchResult, 'searchTimings', $serverTiming);
        try {
            $requestStack = DDDBundle::getContainer()->get('request_stack', ContainerInterface::NULL_ON_INVALID_REFERENCE);
            if ($requestStack instanceof RequestStack) {
                $requestStack->getMainRequest()?->attributes->set(DriveRequestSubscriber::ATTRIBUTE_SERVER_TIMING, $serverTiming);
            }
        } catch (Throwable) {
            // no request (a command, a test): the log only
        }
        if ($stageMilliseconds['total'] >= static::SLOW_SEARCH_MILLISECONDS) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] search took ' . $stageMilliseconds['total'] . ' ms: ' . $serverTiming);
        }
    }

    /**
     * One search over the searched spaces: by content when asked and available, else by name
     *
     * @param int[] $includeSystemOfSpaceIds
     * @throws BadRequestException
     */
    protected function runSearch(DriveSearchRequest $driveSearchRequest, DriveSpaces $readableSpaces, DriveSpaces $searchedSpaces, array $includeSystemOfSpaceIds, int $offset, int $limit, ?int $candidateLimit = null, ?DriveQueryEmbedding $sharedQueryEmbedding = null): DriveSearchOutcome
    {
        $driveSearchResult = new DriveSearchResult();
        $driveSearchResult->supportedSearchFilters = static::findSupportedSearchFilters();
        $driveSearchResult->unsupportedFilters = $this->findUnsupportedFilters($driveSearchRequest);
        $driveSearchResult->isCut = $readableSpaces->count() > static::MAX_SPACES;
        if ($searchedSpaces->count() === 0 || $driveSearchRequest->asksOnlyProviderKinds()) {
            return DriveSearchOutcome::create($driveSearchResult);
        }
        $driveNodeListQuery = $this->buildListQuery($driveSearchRequest);
        $driveNodeListQuery->offset = $offset;
        $driveNodeListQuery->limit = $limit;
        $searchedSpaceIds = static::findSpaceIds($searchedSpaces);
        if ($driveSearchRequest->inContent === true && trim($driveSearchRequest->query) !== '') {
            $driveContentSearchPage = $this->getDriveContentSearchService()->searchContentPage(
                trim($driveSearchRequest->query),
                $driveNodeListQuery,
                $searchedSpaceIds,
                $includeSystemOfSpaceIds,
                $offset,
                $limit,
                (bool)($driveSearchRequest->includeBelowCut ?? false),
                static::findTranslatedTermsOfRequest($driveSearchRequest),
                $candidateLimit,
                $sharedQueryEmbedding,
                // facets of a type or time filtered search count from the same candidates, ranked without the filters
                (bool)($driveSearchRequest->facets ?? false) && static::hasTypeOrTimeFilter($driveNodeListQuery) ? static::buildListQueryWithoutTypeAndTime($driveNodeListQuery) : null
            );
            if ($driveContentSearchPage !== null) {
                return DriveSearchOutcome::create($this->buildContentSearchResult($driveSearchResult, $driveContentSearchPage, $driveNodeListQuery, $searchedSpaces, $includeSystemOfSpaceIds, $offset, $limit), $driveContentSearchPage);
            }
            if (DriveContentIndexSettings::fromConfig()->isActive()) {
                // the content search is set up but did not answer (its index failed or passed its time): the names
                // answer, and the answer says why there is no content and no meaning (never an empty answer without a reason)
                static::setPropertyWhenKnown($driveSearchResult, 'isMeaningSkipped', true);
                static::setPropertyWhenKnown($driveSearchResult, 'meaningSkippedReason', DriveQueryEmbedding::SKIPPED_REASON_INDEX_UNAVAILABLE);
                static::setPropertyWhenKnown($driveSearchResult, 'skippedStages', [static::SKIPPED_STAGE_CONTENT, static::SKIPPED_STAGE_MEANING]);
            }
        }
        $foundNodes = $this->getDriveNodesService()->findNodesOfSpacesByListQuery(
            $searchedSpaceIds,
            $driveNodeListQuery,
            $includeSystemOfSpaceIds
        );
        $driveSearchResult->items = $this->withoutHitsOutsideSearchedSpaces($this->buildListItemsOfSpaces($foundNodes, $searchedSpaces), $searchedSpaces);
        if (trim($driveSearchRequest->query) === '') {
            // filters only: every match, newest change first (no ranking, translation, correction or meaning)
            static::setPropertyWhenKnown($driveSearchResult, 'orderedBy', static::ORDERED_BY_MODIFIED);
        }
        if ($foundNodes->count() >= $limit) {
            $driveSearchResult->nextContinuation = (string)($offset + $limit);
        }
        return DriveSearchOutcome::create($driveSearchResult);
    }

    /**
     * The filters recognised in a request's words (`recognizeFilters`), applied to it: their words leave the query,
     * type words set `kinds` (only when the request names no kind), time words the change window (only when it names
     * none). A declined filter (`declinedRecognizedFilters`) keeps its words as text. Once per request (the flag is
     * cleared); null when nothing was recognised or the installed client does not know the fields.
     */
    public function applyQueryUnderstanding(DriveSearchRequest $driveSearchRequest): ?DriveSearchRecognizedFilters
    {
        if (!property_exists($driveSearchRequest, 'recognizeFilters') || !$driveSearchRequest->recognizeFilters || trim($driveSearchRequest->query) === '') {
            return null;
        }
        $driveSearchRequest->recognizeFilters = false;
        /** @var DriveSearchQueryUnderstandingService $driveSearchQueryUnderstandingService */
        $driveSearchQueryUnderstandingService = DDDService::instance()->getService(DriveSearchQueryUnderstandingService::class);
        $driveSearchQueryUnderstanding = $driveSearchQueryUnderstandingService->understandQuery(
            trim($driveSearchRequest->query),
            (array)($driveSearchRequest->declinedRecognizedFilters ?? []),
            DriveSearchQueryUnderstandingService::findConfiguredLanguages(),
            static::findTimeZoneOfRequest($driveSearchRequest),
            time(),
            $driveSearchRequest->kinds === [],
            $driveSearchRequest->changedSince === null && $driveSearchRequest->changedUntil === null
        );
        if (!$driveSearchQueryUnderstanding->hasRecognizedFilters()) {
            if (trim($driveSearchQueryUnderstanding->remainingQuery) !== '') {
                $driveSearchRequest->query = $driveSearchQueryUnderstanding->remainingQuery;
            }
            return null;
        }
        $driveSearchRequest->query = $driveSearchQueryUnderstanding->remainingQuery;
        if ($driveSearchQueryUnderstanding->kinds !== []) {
            $driveSearchRequest->kinds = $driveSearchQueryUnderstanding->kinds;
        }
        if ($driveSearchQueryUnderstanding->changedSince !== null) {
            $driveSearchRequest->changedSince = $driveSearchQueryUnderstanding->changedSince;
            $driveSearchRequest->changedUntil = $driveSearchQueryUnderstanding->changedUntil;
        }
        // the host translated the whole query: a word that became a filter leaves the translations too ("Auge Bild":
        // "Bild" is the type PICTURE, so "image" is no term to search; "eye image" searches "eye")
        if (property_exists($driveSearchRequest, 'translatedTerms') && $driveSearchRequest->translatedTerms !== []) {
            $remainingTerms = [];
            foreach (static::findTranslatedTermsOfRequest($driveSearchRequest) as $translatedTerm) {
                $termUnderstanding = $driveSearchQueryUnderstandingService->understandQuery(trim($translatedTerm), [], DriveSearchQueryUnderstandingService::findConfiguredLanguages(), static::findTimeZoneOfRequest($driveSearchRequest), time(), true, true);
                $remainingTerm = $termUnderstanding->hasRecognizedFilters() ? trim($termUnderstanding->remainingQuery) : trim($translatedTerm);
                if ($remainingTerm !== '') {
                    $remainingTerms[mb_strtolower($remainingTerm)] = $remainingTerm;
                }
            }
            $driveSearchRequest->translatedTerms = array_values($remainingTerms);
        }
        return $driveSearchQueryUnderstanding->recognizedFilters;
    }

    /**
     * The query with its spelling corrected by the names of the searched spaces, for a query that found nothing; null
     * with `literalQuery`, without words or when nothing is close
     *
     * @param int[] $driveSpaceIds
     */
    public function findSpellingCorrection(DriveSearchRequest $driveSearchRequest, array $driveSpaceIds): ?string
    {
        if (!property_exists($driveSearchRequest, 'literalQuery') || $driveSearchRequest->literalQuery || trim($driveSearchRequest->query) === '') {
            return null;
        }
        /** @var DriveSearchSpellingService $driveSearchSpellingService */
        $driveSearchSpellingService = DDDService::instance()->getService(DriveSearchSpellingService::class);
        return $driveSearchSpellingService->findCorrectedQuery(trim($driveSearchRequest->query), $driveSpaceIds);
    }

    /**
     * The hit counts of a search's places without their hits: the folder with its subfolders (a space search below a
     * folder), the space (a space search), every readable space of ours (or those of `$onlySpaceIds`). A content
     * search counts the hits above the quality cut of one candidate run per place (`isAtLeast` when a ranking stopped
     * at its candidate limit; the page's own run serves its place when it was complete); a search by name counts
     * exactly. Connected drives are not counted here (each answers through its own route). A place whose count fails
     * answers count null.
     *
     * @param int[] $onlySpaceIds
     * @param int[]|null $searchedIncludeSystemOfSpaceIds with `$searchedSpaces`: the spaces of those showing system nodes
     */
    public function countSearchPlaces(DriveSearchRequest $driveSearchRequest, DriveNodeListQuery $driveNodeListQuery, ?DriveSpace $scopeSpace, ?int $folderNodeId, ?bool $includeSystem, array $onlySpaceIds = [], ?DriveContentSearchRun $scopeRun = null, ?DriveSpaces $searchedSpaces = null, ?array $searchedIncludeSystemOfSpaceIds = null): ?DriveSearchPlaceCounts
    {
        if (!class_exists(DriveSearchPlaceCounts::class) || !class_exists(DriveSearchPlaceCount::class)) {
            return null;
        }
        // the search's own spaces when it names them (a search over spaces): no second look at the readable spaces
        $everySearchedSpace = $scopeSpace === null && $searchedSpaces !== null ? $searchedSpaces : $this->selectSearchedSpaces($this->findReadableSpaces(), $scopeSpace !== null ? [] : $onlySpaceIds);
        $places = [];
        if ($scopeSpace !== null && $folderNodeId !== null) {
            $places[] = ['kind' => DriveSearchScope::KIND_FOLDER, 'spaces' => $this->selectSearchedSpaces($everySearchedSpace, [(int)$scopeSpace->id]), 'folderNodeId' => $folderNodeId, 'driveSpaceId' => (int)$scopeSpace->id];
        }
        if ($scopeSpace !== null) {
            $places[] = ['kind' => DriveSearchScope::KIND_SPACE, 'spaces' => $this->selectSearchedSpaces($everySearchedSpace, [(int)$scopeSpace->id]), 'folderNodeId' => null, 'driveSpaceId' => (int)$scopeSpace->id];
        }
        $places[] = ['kind' => DriveSearchScope::KIND_ALL_SPACES, 'spaces' => $everySearchedSpace, 'folderNodeId' => null, 'driveSpaceId' => null];
        $isContentSearch = $driveSearchRequest->inContent === true && trim($driveSearchRequest->query) !== '' && DriveContentIndexSettings::fromConfig()->isActive();
        $driveSearchPlaceCounts = new DriveSearchPlaceCounts();
        $placeCountsByIndex = [];
        // the widest place first: a narrower one is cut from its run when that run is complete (no second search)
        $widerRun = null;
        $widerIncludeSystemOfSpaceIds = [];
        $driveContentIndexSettings = $isContentSearch ? DriveContentIndexSettings::fromConfig() : null;
        foreach (array_reverse($places, true) as $placeIndex => $place) {
            $placeListQuery = clone $driveNodeListQuery;
            $placeListQuery->belowFolderNodeId = $place['folderNodeId'];
            $placeListQuery->offset = 0;
            $placeSpaceIds = static::findSpaceIds($place['spaces']);
            $count = null;
            $isAtLeast = false;
            try {
                $placeIncludeSystemOfSpaceIds = $place['kind'] === DriveSearchScope::KIND_ALL_SPACES && $scopeSpace === null && $searchedSpaces !== null && $searchedIncludeSystemOfSpaceIds !== null
                    ? $searchedIncludeSystemOfSpaceIds
                    : $this->findSpaceIdsShowingSystemNodes($place['spaces'], $includeSystem);
                if ($placeSpaceIds === []) {
                    $count = 0;
                } elseif ($isContentSearch) {
                    // the page's run serves the narrowest place (the scope) when it was complete or ranked as many
                    // candidates as a counting run
                    $driveContentSearchRun = match (true) {
                        $placeIndex === 0 && $scopeRun !== null && static::isRunComplete($scopeRun) => $scopeRun,
                        // a space's hits among those of every space (the same filters and system nodes), when that run
                        // saw every candidate
                        $place['kind'] === DriveSearchScope::KIND_SPACE && $widerRun !== null && !$widerRun->isCandidateLimitReached
                            && static::isSameIdSet($placeIncludeSystemOfSpaceIds, array_intersect($widerIncludeSystemOfSpaceIds, $placeSpaceIds))
                            => DriveContentSearchService::findRunOfSpaces($widerRun, $placeSpaceIds, $driveContentIndexSettings),
                        default => $this->getDriveContentSearchService()->countContentHits(trim($driveSearchRequest->query), $placeListQuery, $placeSpaceIds, $placeIncludeSystemOfSpaceIds, static::findTranslatedTermsOfRequest($driveSearchRequest), $scopeRun?->queryEmbedding),
                    };
                    if ($place['kind'] === DriveSearchScope::KIND_ALL_SPACES) {
                        $widerRun = $driveContentSearchRun;
                        $widerIncludeSystemOfSpaceIds = $placeIncludeSystemOfSpaceIds;
                    }
                    if ($driveContentSearchRun !== null) {
                        $count = $driveContentSearchRun->countHitsAboveCut();
                        $isAtLeast = $driveContentSearchRun->isCandidateLimitReached;
                    }
                }
                if ($count === null && $placeSpaceIds !== []) {
                    $nameListQuery = clone $placeListQuery;
                    $nameListQuery->nameQuery = trim($driveSearchRequest->query) !== '' ? trim($driveSearchRequest->query) : null;
                    $count = $this->getDriveNodesService()->countNodesOfSpacesByListQuery($placeSpaceIds, $nameListQuery, $placeIncludeSystemOfSpaceIds);
                }
            } catch (Throwable $throwable) {
                DDDService::instance()->getLogger()->warning('[CloudDrive] place count failed: ' . substr($throwable->getMessage(), 0, 300));
                $count = null;
            }
            $placeCountsByIndex[$placeIndex] = DriveSearchPlaceCount::create($place['kind'], $place['driveSpaceId'], $place['folderNodeId'], $count, $isAtLeast);
        }
        ksort($placeCountsByIndex);
        foreach ($placeCountsByIndex as $driveSearchPlaceCount) {
            $driveSearchPlaceCounts->add($driveSearchPlaceCount);
        }
        return $driveSearchPlaceCounts;
    }

    /**
     * Whether two id lists hold the same ids (order and repeats aside)
     *
     * @param int[] $firstIds
     * @param int[] $secondIds
     */
    public static function isSameIdSet(array $firstIds, array $secondIds): bool
    {
        $firstIds = array_values(array_unique(array_map('intval', $firstIds)));
        $secondIds = array_values(array_unique(array_map('intval', $secondIds)));
        sort($firstIds);
        sort($secondIds);
        return $firstIds === $secondIds;
    }

    /**
     * The facets of a search ({@see DriveNodesService::findSearchFacetsOfSpaces()}): by name, one aggregate over the
     * search's conditions; by content, over its hits above the cut of a run without the type and time filters (the
     * page's own run when the request has neither). Periods end today in the request's time zone. Null on a failure.
     *
     * @param int[] $driveSpaceIds
     * @param int[] $includeSystemOfSpaceIds
     */
    public function findSearchFacets(DriveSearchRequest $driveSearchRequest, DriveNodeListQuery $driveNodeListQuery, array $driveSpaceIds, array $includeSystemOfSpaceIds, ?DriveContentSearchPage $driveContentSearchPage): ?DriveSearchFacets
    {
        $recentPeriodWindows = DriveSearchDayWindow::createRecentPeriodWindows(static::findTimeZoneOfRequest($driveSearchRequest), time());
        $facetListQuery = clone $driveNodeListQuery;
        $facetListQuery->offset = 0;
        $facetListQuery->timeZone = static::findTimeZoneOfRequest($driveSearchRequest)->getName();
        try {
            if ($driveContentSearchPage?->run !== null) {
                $hasTypeOrTimeFilter = static::hasTypeOrTimeFilter($driveNodeListQuery);
                $driveContentSearchRun = $driveContentSearchPage->run;
                // a filtered search ranked its candidates without the filters too: the facets count from that set
                if ($hasTypeOrTimeFilter && $driveContentSearchRun->unfilteredRun !== null && static::isRunComplete($driveContentSearchRun->unfilteredRun)) {
                    $driveContentSearchRun = $driveContentSearchRun->unfilteredRun;
                } elseif ($hasTypeOrTimeFilter || !static::isRunComplete($driveContentSearchRun)) {
                    $driveContentSearchRun = $this->getDriveContentSearchService()->countContentHits(trim($driveSearchRequest->query), static::buildListQueryWithoutTypeAndTime($facetListQuery), $driveSpaceIds, $includeSystemOfSpaceIds, static::findTranslatedTermsOfRequest($driveSearchRequest), $driveContentSearchRun->queryEmbedding);
                }
                $hitNodeIds = [];
                foreach ($driveContentSearchRun?->findNodesAboveCut()->getElements() ?? [] as $driveNode) {
                    $hitNodeIds[] = (int)$driveNode->id;
                }
                // no hit: an impossible id keeps the aggregate at zero (an empty id list would not restrict it)
                $facetListQuery->driveNodeIds = $hitNodeIds !== [] ? $hitNodeIds : [0];
                $facetListQuery->nameQuery = null;
            }
            return $this->getDriveNodesService()->findSearchFacetsOfSpaces($driveSpaceIds, $facetListQuery, $includeSystemOfSpaceIds, $recentPeriodWindows);
        } catch (Throwable $throwable) {
            DDDService::instance()->getLogger()->warning('[CloudDrive] search facets failed: ' . substr($throwable->getMessage(), 0, 300));
            return null;
        }
    }

    /** Whether a list query filters by type (kinds, families) or change time: the filters the facets count without */
    public static function hasTypeOrTimeFilter(DriveNodeListQuery $driveNodeListQuery): bool
    {
        return $driveNodeListQuery->kinds !== [] || $driveNodeListQuery->findFamilies() !== [] || $driveNodeListQuery->modifiedFrom !== null || $driveNodeListQuery->modifiedTo !== null;
    }

    /** A copy of a list query without its type (kinds, families) and change time filters */
    public static function buildListQueryWithoutTypeAndTime(DriveNodeListQuery $driveNodeListQuery): DriveNodeListQuery
    {
        $unfilteredListQuery = clone $driveNodeListQuery;
        $unfilteredListQuery->kinds = [];
        $unfilteredListQuery->family = null;
        $unfilteredListQuery->families = [];
        $unfilteredListQuery->modifiedFrom = null;
        $unfilteredListQuery->modifiedTo = null;
        return $unfilteredListQuery;
    }

    /** The time zone of a request's time words and periods (`timeZone`), UTC when none or unknown */
    public static function findTimeZoneOfRequest(DriveSearchRequest $driveSearchRequest): DateTimeZone
    {
        $timeZoneName = property_exists($driveSearchRequest, 'timeZone') ? $driveSearchRequest->timeZone : null;
        try {
            return new DateTimeZone(is_string($timeZoneName) && $timeZoneName !== '' ? $timeZoneName : 'UTC');
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }

    /**
     * The host's translations of the query (`translatedTerms`; empty from an older client)
     *
     * @return string[]
     */
    public static function findTranslatedTermsOfRequest(DriveSearchRequest $driveSearchRequest): array
    {
        return property_exists($driveSearchRequest, 'translatedTerms') ? array_values(array_map('strval', (array)$driveSearchRequest->translatedTerms)) : [];
    }

    /** @return int[] */
    public static function findSpaceIds(DriveSpaces $driveSpaces): array
    {
        $driveSpaceIds = [];
        foreach ($driveSpaces->getElements() as $driveSpace) {
            $driveSpaceIds[] = (int)$driveSpace->id;
        }
        return $driveSpaceIds;
    }

    /**
     * The searched spaces whose system nodes the search shows: every one for true, none for false; not given, those
     * the caller has MANAGE on (the rule of the lists, `DriveServiceController::resolveIncludeSystem()`)
     *
     * @return int[]
     */
    public function findSpaceIdsShowingSystemNodes(DriveSpaces $searchedSpaces, ?bool $includeSystem): array
    {
        if ($includeSystem === false) {
            return [];
        }
        $searchedSpaceIds = [];
        foreach ($searchedSpaces->getElements() as $driveSpace) {
            $searchedSpaceIds[] = (int)$driveSpace->id;
        }
        if ($includeSystem === true) {
            return $searchedSpaceIds;
        }
        return $this->getDriveSpacesService()->findSpaceIdsWithRight($searchedSpaceIds, DBDriveSpace::RIGHT_MANAGE);
    }

    /**
     * The answer of a content search: its page's hits in fused order as list items with their passage, page and match
     * (when the installed client knows these fields), `inContent` among the applied filters, the meaning flag.
     *
     * @param int[] $includeSystemOfSpaceIds
     */
    protected function buildContentSearchResult(DriveSearchResult $driveSearchResult, DriveContentSearchPage $driveContentSearchPage, DriveNodeListQuery $driveNodeListQuery, DriveSpaces $searchedSpaces, array $includeSystemOfSpaceIds, int $offset, int $limit): DriveSearchResult
    {
        $driveSearchResult->supportedSearchFilters = array_values(array_unique([...$driveSearchResult->supportedSearchFilters, DriveSearchRequest::FILTER_IN_CONTENT]));
        $driveSearchResult->unsupportedFilters = array_values(array_diff($driveSearchResult->unsupportedFilters, [DriveSearchRequest::FILTER_IN_CONTENT]));
        static::setPropertyWhenKnown($driveSearchResult, 'isContentSearchAvailable', true);
        static::setPropertyWhenKnown($driveSearchResult, 'isMeaningSearchAvailable', $driveContentSearchPage->isMeaningSearchAvailable);
        static::setPropertyWhenKnown($driveSearchResult, 'isMeaningSkipped', $driveContentSearchPage->meaningSkipped);
        static::setPropertyWhenKnown($driveSearchResult, 'meaningSkippedReason', $driveContentSearchPage->meaningSkippedReason);
        static::setPropertyWhenKnown($driveSearchResult, 'isQualityCutApplied', $driveContentSearchPage->isQualityCutApplied);
        static::setPropertyWhenKnown($driveSearchResult, 'belowCutCount', $driveContentSearchPage->belowCutCount);
        static::setPropertyWhenKnown($driveSearchResult, 'isMeaningUncertain', $driveContentSearchPage->isMeaningUncertain);
        static::setPropertyWhenKnown($driveSearchResult, 'bestMeaningSimilarity', $driveContentSearchPage->bestMeaningSimilarity);
        static::setPropertyWhenKnown($driveSearchResult, 'meaningPendingFileCount', $driveContentSearchPage->meaningPendingFileCount);
        static::setPropertyWhenKnown($driveSearchResult, 'meaningSimilarityAtRank5', $driveContentSearchPage->meaningSimilarityAtRank5);
        if (property_exists($driveSearchResult, 'contentIndexPendingFileCount')) {
            // files of the searched spaces whose index work is owed (a fresh upload not found yet is explained)
            $driveIndexPendingFileCounts = $this->getDriveIndexTasksService()->countPendingFilesOfSpaces(static::findSpaceIds($searchedSpaces));
            static::setPropertyWhenKnown($driveSearchResult, 'contentIndexPendingFileCount', $driveIndexPendingFileCounts?->pendingFileCount);
            static::setPropertyWhenKnown($driveSearchResult, 'contentWordsPendingFileCount', $driveIndexPendingFileCounts?->wordsPendingFileCount);
        }
        if (property_exists($driveSearchResult, 'unreadableFileCount')) {
            $driveUnreadableFileCounts = $this->getDriveContentSearchService()->countUnreadableFilesByKind(static::findSpaceIds($searchedSpaces), $driveNodeListQuery, $includeSystemOfSpaceIds);
            $driveSearchResult->unreadableFileCount = $driveUnreadableFileCounts?->getTotalCount();
            static::setPropertyWhenKnown($driveSearchResult, 'unreadableFiles', $driveUnreadableFileCounts?->toAnswerObject());
        }
        $hitNodeIds = [];
        foreach ($driveContentSearchPage->hits->getElements() as $driveContentSearchHit) {
            $hitNodeIds[] = $driveContentSearchHit->driveNodeId;
        }
        $nodesById = [];
        if ($hitNodeIds !== []) {
            $pageListQuery = clone $driveNodeListQuery;
            $pageListQuery->nameQuery = null;
            $pageListQuery->driveNodeIds = $hitNodeIds;
            $pageListQuery->offset = 0;
            $pageListQuery->limit = count($hitNodeIds);
            $searchedSpaceIds = [];
            foreach ($searchedSpaces->getElements() as $driveSpace) {
                $searchedSpaceIds[] = (int)$driveSpace->id;
            }
            foreach ($this->getDriveNodesService()->findNodesOfSpacesByListQuery($searchedSpaceIds, $pageListQuery, $includeSystemOfSpaceIds)->getElements() as $driveNode) {
                $nodesById[(int)$driveNode->id] = $driveNode;
            }
        }
        $orderedNodes = new DriveNodes();
        foreach ($hitNodeIds as $hitNodeId) {
            if (isset($nodesById[$hitNodeId])) {
                $orderedNodes->add($nodesById[$hitNodeId]);
            }
        }
        $driveNodeListItems = $this->withoutHitsOutsideSearchedSpaces($this->buildListItemsOfSpaces($orderedNodes, $searchedSpaces), $searchedSpaces);
        $isPassageLeftOutOfShownItem = false;
        foreach ($driveNodeListItems->getElements() as $driveNodeListItem) {
            $driveContentSearchHit = $driveContentSearchPage->hits->findHitOfNode((int)$driveNodeListItem->id);
            if ($driveContentSearchHit === null) {
                continue;
            }
            $passage = $driveContentSearchHit->passage ?? static::buildDescriptionMatchLine($driveContentSearchHit, $driveNodeListItem, $driveContentSearchPage->queryTokens);
            if ($passage === null && $driveContentSearchHit->passageOmittedReason === DriveContentSearchHit::PASSAGE_OMITTED_REASON_BUDGET) {
                $isPassageLeftOutOfShownItem = true;
            }
            static::setPropertyWhenKnown($driveNodeListItem, 'passage', $passage);
            // declared by the server's list item (`Server\Nodes\DriveNodeListItem`) until the server requires a client that carries it
            if (property_exists($driveNodeListItem, 'passageOmittedReason')) {
                $driveNodeListItem->passageOmittedReason = $passage === null ? $driveContentSearchHit->passageOmittedReason : null;
            }
            static::setPropertyWhenKnown($driveNodeListItem, 'page', $driveContentSearchHit->page);
            static::setPropertyWhenKnown($driveNodeListItem, 'pageKind', $driveContentSearchHit->pageKind);
            static::setPropertyWhenKnown($driveNodeListItem, 'line', $driveContentSearchHit->line);
            static::setPropertyWhenKnown($driveNodeListItem, 'matchedBy', $driveContentSearchHit->matchedBy);
            static::setPropertyWhenKnown($driveNodeListItem, 'matchedPart', $driveContentSearchHit->matchedPart);
            static::setPropertyWhenKnown($driveNodeListItem, 'rankClass', $driveContentSearchHit->rankClass);
            static::setPropertyWhenKnown($driveNodeListItem, 'searchScore', round($driveContentSearchHit->score, 6));
            static::setPropertyWhenKnown($driveNodeListItem, 'meaningSimilarity', $driveContentSearchHit->meaningSimilarity);
            static::setPropertyWhenKnown($driveNodeListItem, 'isBelowCut', $driveContentSearchHit->isBelowCut);
            if (property_exists($driveNodeListItem, 'nameHighlights') && class_exists(DriveTextRanges::class)) {
                $driveNodeListItem->nameHighlights = DriveTextRanges::findWordRanges((string)$driveNodeListItem->name, $driveContentSearchPage->queryTokens, true);
                $driveNodeListItem->passageHighlights = $passage !== null ? DriveTextRanges::findWordRanges($passage, $driveContentSearchPage->queryTokens) : null;
            }
            // null (not known: past the passage limit) only to a client that types it so (2.15.0); an older one keeps false
            if ($driveContentSearchHit->isReadByOcr !== null || static::isPropertyNullable($driveNodeListItem, 'isReadByOcr')) {
                static::setPropertyWhenKnown($driveNodeListItem, 'isReadByOcr', $driveContentSearchHit->isReadByOcr);
            }
            if ($driveContentSearchHit->meaningMatchText !== null) {
                static::setPropertyWhenKnown($driveNodeListItem, 'meaningMatchText', $driveContentSearchHit->meaningMatchText);
                if ($driveContentSearchHit->meaningMatchStart !== null && class_exists(DriveTextRange::class) && property_exists($driveNodeListItem, 'meaningMatchRange')) {
                    $driveNodeListItem->meaningMatchRange = DriveTextRange::create($driveContentSearchHit->meaningMatchStart, (int)$driveContentSearchHit->meaningMatchLength);
                }
            }
            static::setPropertyWhenKnown($driveNodeListItem, 'furtherMatches', $driveContentSearchHit->furtherMatches);
            static::setPropertyWhenKnown($driveNodeListItem, 'translatedTerm', $driveContentSearchHit->translatedTerm);
            static::setPropertyWhenKnown($driveNodeListItem, 'isMeaningPending', $driveContentSearchHit->isMeaningPending);
        }
        $driveSearchResult->items = $driveNodeListItems;
        // the answer names PASSAGES only when an item it shows came without its passage for the time (3.20.1): a hit
        // not shown (not readable, outside the searched spaces) or shown with its description line is no such item
        if (!$isPassageLeftOutOfShownItem) {
            $driveContentSearchPage->skippedStages = array_values(array_filter($driveContentSearchPage->skippedStages, static fn (string $skippedStage): bool => $skippedStage !== static::SKIPPED_STAGE_PASSAGES));
        }
        if ($driveContentSearchPage->hasMore) {
            $driveSearchResult->nextContinuation = (string)($offset + $limit);
        }
        return $driveSearchResult;
    }

    /**
     * Where a search looked, for its answer (when the installed client knows `scope`): the folder with its subfolders
     * (`inFolderId`), one space (a connected drive for an external space), or every searched space of ours
     *
     * @param int[] $searchedSpaceIds
     */
    public static function buildSearchScope(?DriveSpace $driveSpace, ?int $folderNodeId, array $searchedSpaceIds = []): ?object
    {
        if (!class_exists(DriveSearchScope::class)) {
            return null;
        }
        if ($driveSpace === null) {
            return DriveSearchScope::create(DriveSearchScope::KIND_ALL_SPACES, null, null, $searchedSpaceIds !== [] ? count($searchedSpaceIds) : null);
        }
        if ($folderNodeId !== null) {
            return DriveSearchScope::create(DriveSearchScope::KIND_FOLDER, (int)$driveSpace->id, $folderNodeId);
        }
        return DriveSearchScope::create($driveSpace->isExternal() ? DriveSearchScope::KIND_CONNECTED_DRIVE : DriveSearchScope::KIND_SPACE, (int)$driveSpace->id);
    }

    /**
     * The match line of a file found by its facts (`matchedPart` DESCRIPTION, e.g. a picture by its caption), from its
     * description, tags and machine caption (foreign text: shown as text, never interpreted); null for any other hit.
     * A hit by words or a translation shows the sentence (or tag) that holds a searched word (the translated term's
     * words for a translation hit), whichever of the three holds it; when none does (the name matched) there is no
     * line: a description that is a line of facts ("AI image · model · 1024×1024") is never shown for a word it does not
     * hold (3.15.2). A hit by meaning shows the caption (it says what the picture shows), else the description, else
     * the tags.
     *
     * @param string[] $queryTokens the search's folded words
     */
    public static function buildDescriptionMatchLine(DriveContentSearchHit $driveContentSearchHit, object $driveNodeListItem, array $queryTokens = []): ?string
    {
        if ($driveContentSearchHit->matchedPart !== DriveContentSearchHit::MATCHED_PART_DESCRIPTION) {
            return null;
        }
        $description = trim((string)($driveNodeListItem->description ?? ''));
        $tags = array_values(array_filter(array_map(static fn (mixed $tag): string => trim((string)$tag), is_array($driveNodeListItem->tags ?? null) ? $driveNodeListItem->tags : []), static fn (string $tag): bool => $tag !== ''));
        $caption = trim((string)$driveContentSearchHit->captionText);
        $searchTokens = $driveContentSearchHit->rankClass === DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS && $driveContentSearchHit->translatedTerm !== null
            ? DriveSparseTextEncoder::findQueryContentTokens($driveContentSearchHit->translatedTerm)
            : $queryTokens;
        if ($driveContentSearchHit->rankClass !== DriveContentSearchHit::RANK_CLASS_MEANING && $searchTokens !== []) {
            $pattern = DriveContentSearchService::buildFoldedTokensPattern($searchTokens);
            if ($pattern === null) {
                return null;
            }
            foreach ([...static::splitIntoSentences($description), ...$tags, ...static::splitIntoSentences($caption)] as $part) {
                if (preg_match($pattern, $part) === 1) {
                    return mb_substr($part, 0, DriveContentSearchService::PASSAGE_CHARACTERS);
                }
            }
            return null;
        }
        foreach ([$caption, $description, implode(', ', $tags)] as $line) {
            if ($line !== '') {
                return mb_substr($line, 0, DriveContentSearchService::PASSAGE_CHARACTERS);
            }
        }
        return null;
    }

    /**
     * The sentences of a short text (a description, a caption): split after `.`, `!`, `?` and at line breaks
     *
     * @return string[]
     */
    public static function splitIntoSentences(string $text): array
    {
        $sentences = preg_split('/(?<=[.!?])\s+|\R+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_filter(array_map('trim', $sentences), static fn (string $sentence): bool => $sentence !== ''));
    }

    /**
     * Sets a field the installed client may not know yet (the content search's fields came with a later client
     * release): skipped on an older client, so the answer is the one it documents.
     */
    public static function setPropertyWhenKnown(object $target, string $propertyName, mixed $value): void
    {
        if (property_exists($target, $propertyName)) {
            $target->{$propertyName} = $value;
        }
    }

    /** Whether the target declares the property and it takes null (a client field typed nullable from a version on) */
    public static function isPropertyNullable(object $target, string $propertyName): bool
    {
        if (!property_exists($target, $propertyName)) {
            return false;
        }
        $reflectionType = (new \ReflectionProperty($target, $propertyName))->getType();
        return $reflectionType === null || $reflectionType->allowsNull();
    }

    /**
     * The filters of the request that a search of our spaces does not apply: `inContent` true when the tenant has no
     * content search ({@see searchReadableSpaces()} takes it out of the list when the content search answered).
     *
     * @return string[]
     */
    public function findUnsupportedFilters(DriveSearchRequest $driveSearchRequest): array
    {
        return $driveSearchRequest->inContent === true ? [DriveSearchRequest::FILTER_IN_CONTENT] : [];
    }

    /**
     * What every search of our spaces applies (name and content path alike): the client's filters of our own spaces
     * ({@see DriveSearchRequest::OWN_SPACE_FILTERS}) and the server's ({@see ServerDriveSearchRequest::SERVER_FILTERS}:
     * origin, creation window, creator)
     *
     * @return string[]
     */
    public static function findSupportedSearchFilters(): array
    {
        return array_values(array_unique([...DriveSearchRequest::OWN_SPACE_FILTERS, ...ServerDriveSearchRequest::SERVER_FILTERS]));
    }

    /**
     * The list query of a request: the whole space, the words of the name, kinds, change window, size range; of a
     * server request also origins, the creation window and the creator (`uploadedBy`, `createdByMe` = the principal of
     * the call's context, as the lists take it). The content search accepts its candidates by this query
     * ({@see DriveContentSearchService::findAcceptedNodesById()}), so its hits are filtered like the names.
     */
    public function buildListQuery(DriveSearchRequest $driveSearchRequest): DriveNodeListQuery
    {
        $driveNodeListQuery = new DriveNodeListQuery();
        $driveNodeListQuery->isRecursive = true;
        $driveNodeListQuery->nameQuery = trim($driveSearchRequest->query) !== '' ? $driveSearchRequest->query : null;
        $driveNodeListQuery->kinds = $driveSearchRequest->kinds;
        $driveNodeListQuery->modifiedFrom = $driveSearchRequest->changedSince;
        $driveNodeListQuery->modifiedTo = $driveSearchRequest->changedUntil;
        $driveNodeListQuery->timeZone = static::findTimeZoneOfRequest($driveSearchRequest)->getName();
        $driveNodeListQuery->minSizeBytes = $driveSearchRequest->minSizeBytes;
        $driveNodeListQuery->maxSizeBytes = $driveSearchRequest->maxSizeBytes;
        if (property_exists($driveSearchRequest, 'unreadable')) {
            $driveNodeListQuery->unreadableKinds = array_values(array_intersect((array)$driveSearchRequest->unreadable, DriveNodeListQuery::UNREADABLE_KINDS));
        }
        // the type filter by family (`families`, `family`), every search route (a client that declares it)
        if (property_exists($driveSearchRequest, 'families')) {
            $driveNodeListQuery->families = array_values(array_unique([...$driveNodeListQuery->families, ...$driveSearchRequest->families]));
        }
        if ($driveSearchRequest instanceof ServerDriveSearchRequest) {
            $driveNodeListQuery->origins = $driveSearchRequest->origins;
            $driveNodeListQuery->belowFolderNodeId = $driveSearchRequest->belowFolderNodeId;
            $driveNodeListQuery->createdFrom = $driveSearchRequest->createdFrom;
            $driveNodeListQuery->createdTo = $driveSearchRequest->createdTo;
            $driveNodeListQuery->uploadedByPrincipalKey = $driveSearchRequest->uploadedByPrincipalKey;
            if ($driveSearchRequest->createdByMe) {
                $driveNodeListQuery->createdByPrincipalKey = DriveCallContextService::instance()->getClaims()->principalKey ?? '';
            }
        }
        return $driveNodeListQuery;
    }

    /**
     * The spaces of ours the caller reads: the drive's space rights decide (external spaces are left out by them
     * already, and once more here). One more than {@see MAX_SPACES} is read to tell a cut answer.
     */
    protected function findReadableSpaces(): DriveSpaces
    {
        $readableSpaces = $this->getDriveSpacesService()->findAll(null, static::MAX_SPACES + 1, false);
        return $readableSpaces instanceof DriveSpaces ? $readableSpaces : new DriveSpaces();
    }

    /**
     * The readable spaces a search covers: at most {@see MAX_SPACES}, never an external one, only those of
     * `$onlySpaceIds` when it names some.
     *
     * @param int[] $onlySpaceIds
     */
    protected function selectSearchedSpaces(DriveSpaces $readableSpaces, array $onlySpaceIds): DriveSpaces
    {
        $searchedSpaces = new DriveSpaces();
        foreach (array_slice(array_values($readableSpaces->getElements()), 0, static::MAX_SPACES) as $driveSpace) {
            if (!$driveSpace instanceof DriveSpace || $driveSpace->isExternal()) {
                continue;
            }
            if ($onlySpaceIds !== [] && !in_array((int)$driveSpace->id, $onlySpaceIds, true)) {
                continue;
            }
            $searchedSpaces->add($driveSpace);
        }
        return $searchedSpaces;
    }

    /**
     * The last guard of the answer, for every audience and the partner audience (SHARED) above all: a hit stays only
     * when its space is one of the searched spaces and none of them is external. An external place (a connected drive)
     * never reaches this answer, neither as a hit nor by its name, whatever a query or a space list handed in.
     */
    protected function withoutHitsOutsideSearchedSpaces(DriveNodeListItems $driveNodeListItems, DriveSpaces $searchedSpaces): DriveNodeListItems
    {
        $allowedSpaceIds = [];
        foreach ($searchedSpaces->getElements() as $driveSpace) {
            if ($driveSpace instanceof DriveSpace && !$driveSpace->isExternal()) {
                $allowedSpaceIds[(int)$driveSpace->id] = true;
            }
        }
        $guardedListItems = new DriveNodeListItems();
        foreach ($driveNodeListItems->getElements() as $driveNodeListItem) {
            if (isset($allowedSpaceIds[(int)$driveNodeListItem->driveSpaceId])) {
                $guardedListItems->add($driveNodeListItem);
            }
        }
        return $guardedListItems;
    }

    /** The hits as a file manager draws them, in the order of the search, each built with its own space */
    protected function buildListItemsOfSpaces(DriveNodes $foundNodes, DriveSpaces $searchedSpaces): DriveNodeListItems
    {
        $driveNodesService = $this->getDriveNodesService();
        $nodesBySpaceId = [];
        foreach ($foundNodes->getElements() as $foundNode) {
            $nodesBySpaceId[(int)$foundNode->driveSpaceId] ??= new DriveNodes();
            $nodesBySpaceId[(int)$foundNode->driveSpaceId]->add($foundNode);
        }
        $listItemsByNodeId = [];
        foreach ($searchedSpaces->getElements() as $driveSpace) {
            if (!isset($nodesBySpaceId[(int)$driveSpace->id])) {
                continue;
            }
            foreach ($driveNodesService->buildListItems($nodesBySpaceId[(int)$driveSpace->id], $driveSpace)->getElements() as $driveNodeListItem) {
                $listItemsByNodeId[(int)$driveNodeListItem->id] = $driveNodeListItem;
            }
        }
        $driveNodeListItems = new DriveNodeListItems();
        foreach ($foundNodes->getElements() as $foundNode) {
            if (isset($listItemsByNodeId[(int)$foundNode->id])) {
                $driveNodeListItem = $listItemsByNodeId[(int)$foundNode->id];
                $driveNodeListItems->add($driveNodeListItem);
            }
        }
        return $driveNodeListItems;
    }

    /**
     * The offset of a continuation (empty = the first page).
     *
     * @throws BadRequestException
     */
    public static function parseContinuation(?string $continuation): int
    {
        if ($continuation === null || $continuation === '') {
            return 0;
        }
        if (!ctype_digit($continuation)) {
            throw new BadRequestException('continuation is the nextContinuation of the previous page.');
        }
        return (int)$continuation;
    }

    protected function getDriveSpacesService(): DriveSpacesService
    {
        /** @var DriveSpacesService $driveSpacesService */
        $driveSpacesService = DDDService::instance()->getService(DriveSpacesService::class);
        return $driveSpacesService;
    }

    protected function getDriveContentSearchService(): DriveContentSearchService
    {
        /** @var DriveContentSearchService $driveContentSearchService */
        $driveContentSearchService = DDDService::instance()->getService(DriveContentSearchService::class);
        return $driveContentSearchService;
    }

    protected function getDriveNodesService(): DriveNodesService
    {
        /** @var DriveNodesService $driveNodesService */
        $driveNodesService = DDDService::instance()->getService(DriveNodesService::class);
        return $driveNodesService;
    }

    protected function getDriveIndexTasksService(): DriveIndexTasksService
    {
        /** @var DriveIndexTasksService $driveIndexTasksService */
        $driveIndexTasksService = DDDService::instance()->getService(DriveIndexTasksService::class);
        return $driveIndexTasksService;
    }
}
