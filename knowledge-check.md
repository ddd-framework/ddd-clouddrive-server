# Knowledge check 3.12.0

Version: 3.12.0
Since: v3.11.0

## Changelog entries

- **fix: a correction no longer replaces a real word whose translations hit.** `autoCorrect` searched "zahn" as "zahl" (dropping the eye-tooth file found by the translation "tooth") and "gewinnspiel preise" as "gewinnspiel reise" (0 hits). Now the correction replaces the query only when the query and its translations found no file by a word (only `MEANING` hits or none: `DriveSearchOutcome::isCorrectionAllowed()`, `DriveContentSearchRun::hasWordHits()`) AND the corrected query finds a literal hit; else it is offered as `didYouMean` only. — docs/api.md 4.16.1 (`autoCorrect` row: only without word hits and with a literal hit of the corrected query, else `didYouMean`); docs/openapi.yaml C3 / C4 `autoCorrect` (this pass); `references/code-map.md` › Search latency, correction (this pass); skill row "Content search" 3.12.0 (this pass)
- **feat: `qualityCut.someWordsMaxHitsAboveCut` (5; 0 = no cap)**: beside a hit of any other class above the cut (meaning included), only the best five hits holding some of the words stay above it (`DriveContentSearchService::markSurplusSomeWordsHitsBelowCut()`); "e-bike leasing" over all spaces showed 47 of them. — docs/operations.md settings table (`qualityCut.someWordsMaxHitsAboveCut`); docs/api.md 4.16.1 (`translatedTerms` row); `config/app/CloudDrive/Server/settings.php` (comment); `references/code-map.md` (this pass); skill row "Content search" (this pass)
- **feat: every search answers its stages as `Server-Timing`** (`understand`, `spaces`, `run`, `spelling`, `folders`, `placeCounts`, `facets`, `total` and the content phases `content-*`, new `content-rank`; `DriveSearchService::buildServerTiming()`, `DriveRequestSubscriber::ATTRIBUTE_SERVER_TIMING`); a search of `DriveSearchService::SLOW_SEARCH_MILLISECONDS` (1000) or more logs them as a warning. — docs/operations.md › Content index › Search latency (stages, warning line, how to read it); docs/openapi.yaml `components/headers/ServerTiming` on the C3 / C4 200 answers (this pass); docs/api.md 4.16.1 (further answer fields); skill troubleshooting row "content search slow (seconds)"; `references/code-map.md` (this pass)
- **fix: `placeCounts` and `facets` no longer run the search again.** The page run ranks 400 candidates when either is asked and both reuse it (`DriveContentSearchRun::$candidateLimit`, `DriveSearchService::isRunComplete()`, `searchContentPage(..., $minCandidateLimit)`); before, each ran its own 400-candidate run. Measured on 12 spaces x 20 files: 545 ms -> 287 ms median (placeCounts 130 -> 3 ms, facets 198 -> 18 ms). — docs/operations.md › Search latency (`DriveContentSearchRun::$candidateLimit`, `DriveSearchService::isRunComplete()`); skill row "Content search" (this pass); `references/code-map.md` (this pass)
- **perf: the words and the meaning ranking go to Qdrant at once** (two requests in flight). — docs/operations.md › Search latency ("the words and the meaning ranking are sent at once"); skill row "Content search" (this pass)
- **feat: `search.enrichmentBudgetMilliseconds` (1500; 0 = no budget)**: past it the page comes without further matches, matched sentences, place counts and facets (`DriveContentSearchService::isEnrichmentBudgetSpent()`). — docs/operations.md Search settings and › Search latency; docs/api.md 4.16.1 (further answer fields); docs/openapi.yaml `furtherMatches`, `placeCounts`, `facets` (null past the budget, this pass); `config/app/CloudDrive/Server/settings.php`; skill troubleshooting row "content search slow"
- **fix: a refusing query embedder (4xx, 5xx, no connection) answers by words at once and is paused for 15 s** (`DriveContentIndexService::QUERY_EMBEDDER_FAILURE_PAUSE_SECONDS`): one attempt, no retry, no request meanwhile, the cause logged once. A timeout keeps the 30 s skip of that query. — docs/operations.md › Search latency (query embedder list); docs/api.md `meaningSkippedReason` row (15 s, this pass); skill row "Content search" and troubleshooting row "content search slow" (this pass); `references/code-map.md` (this pass)
- **fix: no empty text reaches the embedder** (`DriveOpenAiCompatibleTextEmbedder` refuses it before the request). — docs/operations.md › Search latency ("no empty text is ever sent"); skill row "Content search" (this pass)
- **fix: the matched-sentence step pauses for 300 s after a call past its deadline** (`DriveContentSearchService::MEANING_SENTENCES_PAUSE_SECONDS`, logged once): an aborted call of 32 sentences still occupied a single-slot CPU query embedder, and the next searches' query vectors queued behind it. — docs/operations.md › Search latency (pause 300 s, why; operator advice: a query embedder with at least one CPU core, or `search.meaningMatchDeadlineMilliseconds` 0); docs/api.md 4.16.1 (`meaningMatchText` paused); skill troubleshooting row (this pass); `references/code-map.md` (this pass)
- **feat: query vectors on the index embedder are logged once an hour** (`PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL` not set: searches wait behind index batches). — docs/operations.md › Search latency (`DriveContentIndexService::QUERY_EMBEDDER_SHARED_LANE_LOGGED_KEY`, once an hour); `references/code-map.md` (this pass)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveContentIndexService::QUERY_EMBEDDER_FAILURE_PAUSE_KEY_PREFIX` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | docs/operations.md |
| `DriveContentIndexService::QUERY_EMBEDDER_FAILURE_PAUSE_SECONDS` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | docs/operations.md |
| `DriveContentIndexService::QUERY_EMBEDDER_SHARED_LANE_LOGGED_KEY` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | docs/operations.md |
| `DriveContentIndexSettings::$someWordsMaxHitsAboveCut` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | docs/operations.md |
| `DriveContentIndexSettings::DEFAULT_SOME_WORDS_MAX_HITS_ABOVE_CUT` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | docs/operations.md |
| `DriveContentSearchRun::$candidateLimit` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchRun.php | docs/operations.md |
| `DriveContentSearchRun::hasWordHits()` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchRun.php | docs/api.md |
| `DriveContentSearchService::DEFAULT_ENRICHMENT_BUDGET_MILLISECONDS` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | docs/operations.md |
| `DriveContentSearchService::MEANING_SENTENCES_PAUSE_KEY_PREFIX` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | docs/operations.md |
| `DriveContentSearchService::MEANING_SENTENCES_PAUSE_SECONDS` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | docs/operations.md |
| `DriveContentSearchService::isEnrichmentBudgetSpent()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | docs/operations.md |
| `DriveContentSearchService::markSurplusSomeWordsHitsBelowCut()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | docs/operations.md |
| `DriveRequestSubscriber::ATTRIBUTE_SERVER_TIMING` | src/Presentation/Api/Server/CloudDrive/Security/DriveRequestSubscriber.php | docs/operations.md |
| `DriveSearchOutcome::isCorrectionAllowed()` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveSearchOutcome.php | docs/api.md |
| `DriveSearchService::SLOW_SEARCH_MILLISECONDS` | src/Domain/CloudDrive/Services/Server/DriveSearchService.php | docs/operations.md |
| `DriveSearchService::buildServerTiming()` | src/Domain/CloudDrive/Services/Server/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveSearchService::isRunComplete()` | src/Domain/CloudDrive/Services/Server/DriveSearchService.php | docs/operations.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v3.11.0..HEAD` (2e47f99), `## Unreleased`, the
module skill and `references/code-map.md`, `docs/api.md` 4.16.1, `docs/openapi.yaml` (C3 / C4), `docs/operations.md`
(Content index settings table, Search settings, Search latency) and `config/app/CloudDrive/Server/settings.php`, against
`DriveSearchService`, `DriveContentSearchService`, `DriveContentIndexService`, `DriveContentSearchRun`,
`DriveSearchOutcome`, `DriveContentIndexSettings`, `DriveOpenAiCompatibleTextEmbedder` and `DriveRequestSubscriber`.

- **ddd-standards:** the two new settings are config, no env variable: `contentIndex.qualityCut.someWordsMaxHitsAboveCut`
  read by `DriveContentIndexSettings` (typed default constant), `search.enrichmentBudgetMilliseconds` read through the
  search settings (`DriveContentSearchService::DEFAULT_ENRICHMENT_BUDGET_MILLISECONDS`). The pauses (15 s, 300 s) and
  the slow-search threshold (1000 ms) are constants. The only env name touched is the existing platform value
  `PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL` (a URL, not a setting). No token, link or secret in the diff; the embedder's
  failure text is cut to 300 characters in the log line.
- **Host / operator steps:** none required (defaults apply, no schema change, no reindex). Operator advice, in
  `docs/operations.md` › Search latency and the skill's troubleshooting row: read `Server-Timing` in the browser's
  network panel or the warning `[CloudDrive] search took … ms`; give the query embedder its own pod with a request of
  at least one CPU core and set `PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL`; on a starved embedder set
  `search.meaningMatchDeadlineMilliseconds` to 0; Ollama `400`s at ~1.5 s / ~300 ms are the service's own deadline aborts.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — with the change the
  troubleshooting row "content search slow (seconds)"; this pass: row "Content search" names the 3.12.0 behaviour
  (correction rule, SOME_WORDS cap, reuse of the page run, concurrent Qdrant requests, `Server-Timing`, enrichment
  budget) and the query embedder's failure pause and empty-text refusal; the troubleshooting row gains the starved-embedder
  advice; description "weak search hits" became "weak/slow search" (1021 characters, within 1024).
- References and READMEs updated: with the change `docs/operations.md` (settings row, Search settings, Search latency),
  `docs/api.md` 4.16.1, settings file comments; this pass: `docs/openapi.yaml` (`ServerTiming` header on the C3 / C4
  200 answers, `autoCorrect` rule, `furtherMatches` / `placeCounts` / `facets` null past the budget), `docs/api.md`
  (`meaningSkippedReason` `EMBEDDER_UNAVAILABLE` pauses 15 s), `references/code-map.md` › Search latency, correction.
- Stale knowledge removed: the OpenAPI `autoCorrect` text ("without a literal hit, search a close name word instead")
  claimed an unconditional correction — now states the 3.12.0 condition; the skill row "Content search" taught query
  vectors only as "one attempt within the deadline" — now with the failure pause. No text claims `placeCounts` or
  `facets` run their own search, that a refused embedder is retried, or that the correction may replace a query whose
  translations hit.
- Code finding: none blocking (no code changed in this pass). Note: `DriveContentSearchService::SLOW_SEARCH_MILLISECONDS`
  (older, the content run's own phase log) and `DriveSearchService::SLOW_SEARCH_MILLISECONDS` (new, the whole search)
  share the value 1000; both are named in `references/code-map.md`.

## Trigger questions

| Question | Skill picked |
|---|---|
| "Searching `zahn` with the host translation `tooth` came back as `zahl` and lost the tooth file: when does `autoCorrect` replace the query now?" | `ddd-module-clouddrive-server-specialist` (row "Content search" 3.12.0; docs/api.md `autoCorrect` row: only without word hits and with a literal hit of the corrected query) |
| "`e-bike leasing` over all spaces shows 47 partial-word hits above the cut; which setting caps them?" | `ddd-module-clouddrive-server-specialist` (`qualityCut.someWordsMaxHitsAboveCut` 5; operations settings table) |
| "Drive search takes several seconds; how do I see which stage is slow?" | `ddd-module-clouddrive-server-specialist` (troubleshooting "content search slow": `Server-Timing` header, warning `[CloudDrive] search took … ms`; operations › Search latency) |
| "Ollama logs `400` on `/v1/embeddings` after 300 ms and searches queue behind it; what should ops change?" | `ddd-module-clouddrive-server-specialist` (troubleshooting "content search slow": own query embedder with at least one CPU core, `PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL`, or `search.meaningMatchDeadlineMilliseconds` 0; 300 s sentence pause) |
| "Search pages come without facets and place counts when the search is slow: why?" | `ddd-module-clouddrive-server-specialist` (`search.enrichmentBudgetMilliseconds` 1500; operations Search settings) |
| "The query embedder returned 503 and every search answered by words for a while: is that intended?" | `ddd-module-clouddrive-server-specialist` (row "Content search": failure pause 15 s, logged once; api.md `meaningSkippedReason`) |
