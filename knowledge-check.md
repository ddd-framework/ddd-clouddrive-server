# Knowledge check 3.15.0

Version: 3.15.0
Since: v3.14.0

## Changelog entries

- **feat: the raw cosine similarity of the meaning search on the answer** (`meaningSimilarity`, `bestMeaningSimilarity`, `meaningSimilarityAtRank5`; client 2.14.0). — docs/api.md 4.16 `meaningSimilarity` row (`DriveContentSearchHit::$meaningSimilarity`, `DriveContentSearchPage::$bestMeaningSimilarity`, `DriveContentSearchPage::$meaningSimilarityAtRank5`, `DriveContentSearchRun::findTopMeaningSimilarities()`); docs/openapi.yaml `DriveNodeListItem` `meaningSimilarity`, C3 / C4 answers `bestMeaningSimilarity`, `meaningSimilarityAtRank5`; skill row "Content search" 3.15.0 (this pass)
- **feat: meaning thresholds by similarity** (`qualityCut.meaningFloor`, `meaningBesideWordsMinSimilarity`, `meaningBesideNamePrefixMaxLetters`). — docs/operations.md › Content index › Settings row (`DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut()`, `DriveContentIndexSettings::$meaningFloor` and the defaults, how to tune) and › Rollout / Upgrade › 3.15.0 step 2 (this pass); `config/app/CloudDrive/Server/settings.php` comment; skill row "Content search" 3.15.0 (this pass)
- **fix: the all-areas search takes the type filter as `families`** (`family` adds one). — docs/api.md › C. Nodes, lists, search, row C4 (families, `DriveSearchRequest::$families`); docs/openapi.yaml C4 `family` / `families` parameters (this pass: they were missing); skill row "Content search" 3.15.0 (this pass)
- **fix(search): a question is not keywords** (`isQuestionQuery()`, `QUESTION_MIN_WORDS`, `DriveContentSearchRun::$isQuestion`). — docs/api.md 4.16.1 uncertainty paragraph (`DriveContentSearchService::QUESTION_MIN_WORDS`, `DriveContentSearchService::isQuestionQuery()`); docs/operations.md › Search latency (`DriveContentSearchRun::$isQuestion`); skill row "Content search" 3.15.0 (this pass)
- **fix(search): a markdown file found by meaning ranks like any document**. — `DriveContentSearchService::findMatchedPartOrder()` docblock (this pass: "found by meaning, markup is prose"); skill row "Content search" 3.15.0 (this pass); the 3.14.0 text in docs/api.md `rankClass` row names literal hits only and holds
- **fix(search): a `MEANING` hit says `matchedBy` `MEANING`**. — docs/api.md 4.16 `matchedBy` row ("too few of the query's words for a words class: every `rankClass` `MEANING` hit, from 3.15.0")
- **perf(search): passages of the first 20 hits of a page** (`search.passageHitsPerPage`). — docs/operations.md › Search latency settings (`DriveContentSearchService::DEFAULT_PASSAGE_HITS_PER_PAGE`, `DriveContentSearchService::findPassageHitsPerPage()`) and › Rollout / Upgrade › 3.15.0 step 2 (this pass); docs/api.md 4.16 `passage` row; docs/openapi.yaml `passage` (this pass); skill rows "Content search" and troubleshooting "content search slow" (this pass)
- **fix(search): the place counts and facets are kept** (passages outside the budget, a folder search counts from the run of every space). — docs/operations.md › Search latency (`DriveContentSearchPage::$enrichmentMilliseconds`, `DriveContentSearchService::findRunOfSpaces()`, `DriveContentSearchService::markQualityCutOfRun()`, `DriveSearchService::isSameIdSet()`); docs/api.md 4.16.1 budget sentence; skill rows "Content search" and "content search slow" (this pass)
- **chore(deps): `mgamadeus/ddd-clouddrive` `^2.14.0`**. — docs/operations.md › Rollout / Upgrade › 3.15.0 (floor and step 1, this pass); skill row "Content search" "3.15.0 (client 2.14.0)" (this pass)
- **fix: a new file is found by the words of its text while the embedder is down.** — docs/operations.md › Content index › Throughput under a backlog "Words during an embedder outage" (`DriveContentIndexService::DOCUMENT_EMBEDDER_FAILURE_PAUSE_SECONDS`, `isDocumentEmbedderPaused()`, `pauseDocumentEmbedderAfterFailure()`, `DOCUMENT_EMBEDDER_FAILURE_PAUSE_KEY_PREFIX`), "Facts first" (this pass: the facts' vector owed during an outage); `references/code-map.md` row `DriveContentIndexService`; skill row "Content search" (`factsFirst`) and troubleshooting "new or changed files are not found by content" (this pass)
- **fix: a short back-off for transient causes, no attempts burnt** (15 s, 30 s, then 60 s). — docs/operations.md › Throughput under a backlog "Short back-off for transient causes" (`DriveIndexTask::TRANSIENT_REASON_CODES`, `DriveIndexTask::TRANSIENT_RETRY_DELAYS_SECONDS`, `DriveIndexTask::DEFERRAL_MARKER`, `DriveIndexTasksService::deferTask()`, `findTransientRetryDelaySeconds()`), settings row `taskMaxAttempts` / `stalePendingTaskMinutes`, "Without the search service…" (this pass), Self-healing step 1 and › Rollout / Upgrade › 3.15.0 step 3 (this pass); `references/code-map.md` row `DriveIndexTasksService`; skill rows "Content search", "Maintenance" and troubleshooting "index tasks FAILED … after an outage" (this pass)
- **fix: the preview lane no longer depends on a header the host forwards** (`/drive-content/deliveries/preview`, token claim `l`, 403 for other tokens). — docs/api.md 1.7 (two-line `set` form, the path kept by `X-Accel-Redirect`), › E. Content row E3, 4.6 Limits › preview lane; docs/operations.md › Web gateway › Preview lane and › Rollout / Upgrade › 3.5.1 step 2 and › 3.15.0 step 4 (this pass); docs/openapi.yaml new path `/drive-content/deliveries/preview` (`getDriveContentOfPreviewLane`) and E3's `url` (this pass); `docker/nginx.conf`; `references/code-map.md` (`DriveContentBytesController::streamDriveDeliveryOfPreviewLane()`, `DriveContentGrantsService::isPreviewCallOfCurrentRequest()`, `DriveContentTokensService::DELIVERY_PATH`, `PREVIEW_DELIVERY_PATH`); skill row "Web gateway" and troubleshooting "a folder page of tiles draws 429" (this pass); README upgrade line 3.5.1 (this pass)
- **feat: the access log names the lane** (`lane=$drive_delivery_lane`). — docs/operations.md › Web gateway › Preview lane (`lane=preview` / `lane=main`) and › Rollout / Upgrade › 3.15.0 step 4 (this pass); `docker/nginx.conf` `log_format`; skill troubleshooting "a folder page of tiles draws 429" (this pass)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveContentBytesController::streamDriveDeliveryOfPreviewLane()` | src/Presentation/Api/Server/CloudDrive/DriveContentBytesController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentGrantsService::isPreviewCallOfCurrentRequest()` | src/Domain/CloudDrive/Services/Server/DriveContentGrantsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexService::DOCUMENT_EMBEDDER_FAILURE_PAUSE_KEY_PREFIX` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | docs/operations.md |
| `DriveContentIndexService::DOCUMENT_EMBEDDER_FAILURE_PAUSE_SECONDS` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexService::isDocumentEmbedderPaused()` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexService::pauseDocumentEmbedderAfterFailure()` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$meaningBesideNamePrefixMaxLetters` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | docs/operations.md |
| `DriveContentIndexSettings::$meaningBesideWordsMinSimilarity` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | docs/operations.md |
| `DriveContentIndexSettings::$meaningFloor` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | docs/operations.md |
| `DriveContentIndexSettings::DEFAULT_MEANING_BESIDE_NAME_PREFIX_MAX_LETTERS` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | docs/operations.md |
| `DriveContentIndexSettings::DEFAULT_MEANING_BESIDE_WORDS_MIN_SIMILARITY` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | docs/operations.md |
| `DriveContentIndexSettings::DEFAULT_MEANING_FLOOR` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | docs/operations.md |
| `DriveContentSearchHit::$meaningSimilarity` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | docs/api.md |
| `DriveContentSearchPage::$bestMeaningSimilarity` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchPage.php | docs/api.md |
| `DriveContentSearchPage::$enrichmentMilliseconds` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchPage.php | docs/operations.md |
| `DriveContentSearchPage::$meaningSimilarityAtRank5` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchPage.php | docs/api.md |
| `DriveContentSearchRun::$isQuestion` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchRun.php | docs/operations.md |
| `DriveContentSearchRun::findTopMeaningSimilarities()` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchRun.php | docs/api.md |
| `DriveContentSearchService::DEFAULT_PASSAGE_HITS_PER_PAGE` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | docs/operations.md |
| `DriveContentSearchService::QUESTION_MIN_WORDS` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | docs/api.md |
| `DriveContentSearchService::findPassageHitsPerPage()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | docs/operations.md |
| `DriveContentSearchService::findRunOfSpaces()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | docs/operations.md |
| `DriveContentSearchService::isQuestionQuery()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | docs/api.md |
| `DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | docs/operations.md |
| `DriveContentSearchService::markQualityCutOfRun()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | docs/operations.md |
| `DriveContentTokensService::DELIVERY_PATH` | src/Domain/CloudDrive/Services/Server/DriveContentTokensService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentTokensService::PREVIEW_DELIVERY_PATH` | src/Domain/CloudDrive/Services/Server/DriveContentTokensService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveDeliveryToken::$isPreviewLane` | src/Domain/CloudDrive/Entities/Server/Tokens/DriveDeliveryToken.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveIndexTask::DEFERRAL_MARKER` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTask.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTask::TRANSIENT_REASON_CODES` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTask.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTask::TRANSIENT_RETRY_DELAYS_SECONDS` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTask.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTasksService::deferTask()` | src/Domain/CloudDrive/Services/Server/DriveIndexTasksService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTasksService::findTransientRetryDelaySeconds()` | src/Domain/CloudDrive/Services/Server/DriveIndexTasksService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSearchService::isSameIdSet()` | src/Domain/CloudDrive/Services/Server/DriveSearchService.php | docs/operations.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v3.14.0..HEAD` (dbfe8c4), `## Unreleased`, the
module skill and `references/code-map.md`, `docs/api.md`, `docs/openapi.yaml`, `docs/operations.md`, README,
`config/app/CloudDrive/Server/settings.php` and `docker/nginx.conf`, against `DriveContentSearchService`,
`DriveContentSearchRun`, `DriveContentSearchPage`, `DriveContentIndexSettings`, `DriveSearchService`,
`DriveContentIndexService`, `DriveIndexTask`, `DriveIndexTasksService`, `DriveContentTokensService`,
`DriveContentGrantsService`, `DriveDeliveryToken` and `DriveContentBytesController`.

- **ddd-standards:** the new values are settings (`contentIndex.qualityCut.*`, `search.passageHitsPerPage` in
  `config/app/CloudDrive/Server/settings.php`), no env variable; the preview lane rides on the existing delivery token
  (one claim `l` more), no own token or link format, no new secret.
- **Host / operator steps:** docs/operations.md › Rollout / Upgrade › 3.15.0 (new in this pass): image, client 2.14.0,
  optional thresholds and `passageHitsPerPage`, nothing for the index, the preview lane needs no host change for the
  image's nginx; an own nginx maps the lane from `$uri` and adds `lane=`; an `x-accel` host still moves to the two-line
  header form for URLs issued before.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — with the change:
  row "Web gateway" (preview lane path) and the tiles troubleshooting row; this pass: row "Content search" 3.15.0
  (similarities, thresholds, question rule, markdown by meaning, `families` on C4, `passageHitsPerPage`, the budget,
  place counts from the run of every space) and its `factsFirst` clause (outage, back-off), row "Maintenance" (the
  retry now takes up legacy FAILED and `NOT_PROVISIONED` / `NOT_CONFIGURED`), troubleshooting rows "content search
  slow", "index tasks FAILED … after an outage", "new or changed files are not found by content", "a folder page of
  tiles draws 429" (`lane=`). The description (1022 of 1024 characters) already routes "weak/slow search", "index
  backlog/healing", "429 … before the body", "no previews"; left unchanged. `metadata.version` (3.14.0) moves with the
  release commit.
- References and READMEs updated: with the change docs/api.md (1.7 two-line form, 4.6 lane path, C4 `families`,
  4.16 `meaningSimilarity` / `passage` / `matchedBy`, 4.16.1 question rule and budget), docs/operations.md (Preview
  lane, Throughput under a backlog: words during an outage and the back-off, Settings rows, Search latency),
  docs/openapi.yaml (similarity fields), `references/code-map.md`; this pass: docs/openapi.yaml (C4 `family` /
  `families` were missing, the new path `/drive-content/deliveries/preview`, E3's `url`, `passage` past the first
  20), docs/operations.md (Rollout / Upgrade › 3.15.0, "Facts first" and "Without the search service…" for the
  outage), README (3.5.1 upgrade line: two-line form, lane from the path), the module skill rows above.
- Stale knowledge removed: "Facts first" said a file's task writes its facts "with their vector" in one job — now
  without it while the document embedder refuses (owed to the `CONTENT` task); "Tasks wait and are dispatched again"
  now names the 15 / 30 / 60 s back-off; `stalePendingTaskMinutes` is documented for lost jobs only (no text left that
  has it retry outage tasks); the skill's troubleshooting row for FAILED outage tasks and the "Maintenance" row now
  say an outage fails no task from 3.15.0 and the healing retry takes up legacy FAILED rows; the one-line nginx form
  appears only as the form that sends nothing (docs/api.md 1.7, operations 3.5.1 step 2, the skill), the README's
  "forwards `X-Drive-Call-Class`" now names the two-line form; passages for every hit: docs/api.md, openapi and the
  skill now say the first `search.passageHitsPerPage` hits. No text in the client package documents server behaviour
  changed here beyond its own 2.14.0 fields.
- Code (docblocks only): `DriveContentSearchService` — the docblock of `findMatchedPart()` ("PASSAGE or DESCRIPTION
  …") stood above `MARKUP_TEXT_EXTENSIONS`, stacked on that constant's own docblock; moved to `findMatchedPart()`.
  `findMatchedPartOrder()`'s docblock now says why markup found by meaning counts as a passage.

## Trigger questions

| Question | Skill picked |
|---|---|
| "How do I see how close a meaning hit really was, and where do I set a floor so far-off meaning hits drop below the cut?" | `ddd-module-clouddrive-server-specialist` (row "Content search" 3.15.0; operations › Content index › Settings `qualityCut.meaningFloor`; docs/api.md `meaningSimilarity`) |
| "A question like 'Was gibt es bei der Aktion im Frühling zu gewinnen?' returns OCR scans first and says meaning is uncertain: why?" | `ddd-module-clouddrive-server-specialist` (row "Content search" 3.15.0, question rule; docs/api.md 4.16.1) |
| "`/search?families=PDF` over all spaces answers 'A search needs words or a filter'." | `ddd-module-clouddrive-server-specialist` (row "Content search" 3.15.0: `families` on C4 with client 2.14.0; docs/openapi.yaml C4) |
| "Hits past the 20th in our search list have no passage or line: bug?" | `ddd-module-clouddrive-server-specialist` (troubleshooting "content search slow": `search.passageHitsPerPage`, 0 = all) |
| "Search answers often lack place counts and facets although ranking was fast." | `ddd-module-clouddrive-server-specialist` (row "Content search" 3.15.0: the budget covers ranking only; operations › Search latency) |
| "The embedder was down for an hour; are new uploads searchable, and do the index tasks burn their attempts?" | `ddd-module-clouddrive-server-specialist` (troubleshooting "index tasks FAILED … after an outage" and "new or changed files are not found by content"; operations › Throughput under a backlog) |
| "Index tasks show `EMBEDDER_UNAVAILABLE (deferred 4)` in `lastErrorCode`: stuck?" | `ddd-module-clouddrive-server-specialist` (row "Content search" `factsFirst` clause; operations › Short back-off for transient causes) |
| "Our host in x-accel mode still sends thumbnails to the main slots and gets 429 `slots`; how do I see which lane a read took?" | `ddd-module-clouddrive-server-specialist` (row "Web gateway" 3.15.0 lane path; troubleshooting tiles row: `lane=` in the access log) |
| "A delivery to `/drive-content/deliveries/preview` answers 403 `TOKEN_INVALID`." | `ddd-module-clouddrive-server-specialist` (row "Web gateway": the lane's path serves only a token issued for it; docs/openapi.yaml) |
