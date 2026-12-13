# Knowledge check 3.13.0

Version: 3.13.0
Since: v3.12.0

## Changelog entries

- **fix: a "translation" that is the query spelt right is the correction.** The host's model gave "lernkarten" for "lernkartne"; it was searched as a translation and the typo stayed uncorrected. A translated term within two edits of the query (one from five letters, none below; `DriveSearchService::findSpellingOfTranslatedTerms()`) leaves the translations and is searched as `correctedQuery` with every name class; the other translations are searched beside it. — docs/api.md 4.16.1 `autoCorrect` row (a translation within two edits is the correction, keeps the other translations, needs no word-hit condition) and `translatedTerms` row (this pass); docs/openapi.yaml C3 / C4 `autoCorrect` (this pass); docs/operations.md › Search latency; skill row "Content search" 3.13.0 and `references/code-map.md` (this pass)
- **fix: a word recognised as a filter leaves the translations too** ("Auge Bild" with "eye image": "image" is no longer searched; `applyQueryUnderstanding()`). — docs/api.md 4.16.1 `translatedTerms` row (with `recognizeFilters`, "Auge Bild" / "eye image", this pass); docs/operations.md › Search latency (this pass); skill row "Content search" 3.13.0 and `references/code-map.md` (`DriveSearchService::applyQueryUnderstanding()`, this pass)
- **feat: the answer says what it left out and how long it took**: `skippedStages` (`DriveSearchService::SKIPPED_STAGE_MEANING`, `SKIPPED_STAGE_FURTHER_MATCHES`, `SKIPPED_STAGE_MEANING_SENTENCES`, `SKIPPED_STAGE_PLACE_COUNTS`, `SKIPPED_STAGE_FACETS`; `DriveContentSearchPage::$skippedStages`) and `searchTimings` (the `Server-Timing` value). The ranking and the quality cut run on every path; a skipped meaning part (query vector past `meaningDeadlineMilliseconds`) leaves no meaning hits to cut, which explains `belowCutCount` 0 on the slow field searches. — docs/openapi.yaml C3 `DriveNodesGetResponseDto` and C4 `DriveCrossSpaceSearchGetResponseDto`: `skippedStages` (enum of the five values) and `searchTimings` (this pass); docs/api.md 4.16.1 further answer fields row; docs/operations.md › Search latency (all five constants, `DriveContentSearchPage::$skippedStages`); skill row "Content search" 3.13.0 and `references/code-map.md` (this pass)
- **fix: inside a rank class a file found by its facts (name, caption, description, tags) comes before one found in a passage, and a passage of a code or markup file last** (`DriveContentSearchService::findMatchedPartOrder()`); the family of an index hit is read from the index again (`DriveIndexPointPayload::fromEnginePayload()` dropped it). — docs/api.md `rankClass` row (order inside a class, this pass); docs/operations.md › Search latency; skill row "Content search" 3.13.0; `references/code-map.md` (order and `DriveIndexPointPayload::fromEnginePayload()` reading `family`, `contentType`, `extension`, this pass)
- **perf: one query embedding per request.** The spelling-correction run, the place counts and the facets reuse the page run's embedding (`DriveContentSearchRun::$queryEmbedding`, new optional last parameter of `searchContentPage()`, `countContentHits()`, `runCandidateSearch()`); the field's second content search embedded again (1.5 s). — docs/operations.md › Search latency (`DriveContentSearchRun::$queryEmbedding`, one embedder call per request); skill row "Content search" 3.13.0 and `references/code-map.md` (the parameter `$sharedQueryEmbedding`, this pass)
- **perf: place counts over all spaces reuse the searched spaces and their system-node rights** (new optional parameters of `countSearchPlaces()`). — docs/operations.md › Search latency (this pass); `references/code-map.md` (`DriveSearchService::countSearchPlaces()` with `$searchedSpaces`, `$searchedIncludeSystemOfSpaceIds`, this pass)
- **perf: passages**: `DriveDocumentText::getJoinedText()` joins the pages once per text (was once per passage and line lookup), `findLineOfOffset()` counts lines on the bytes. — docs/operations.md › Search latency (`DriveDocumentText::getJoinedText()`, `DriveDocumentText::findLineOfOffset()`, this pass); internal, no API change

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveContentSearchPage::$skippedStages` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchPage.php | docs/operations.md |
| `DriveContentSearchRun::$queryEmbedding` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchRun.php | docs/operations.md |
| `DriveContentSearchService::findMatchedPartOrder()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | docs/operations.md |
| `DriveSearchService::SKIPPED_STAGE_FACETS` | src/Domain/CloudDrive/Services/Server/DriveSearchService.php | docs/operations.md |
| `DriveSearchService::SKIPPED_STAGE_FURTHER_MATCHES` | src/Domain/CloudDrive/Services/Server/DriveSearchService.php | docs/operations.md |
| `DriveSearchService::SKIPPED_STAGE_MEANING` | src/Domain/CloudDrive/Services/Server/DriveSearchService.php | docs/api.md |
| `DriveSearchService::SKIPPED_STAGE_MEANING_SENTENCES` | src/Domain/CloudDrive/Services/Server/DriveSearchService.php | docs/operations.md |
| `DriveSearchService::SKIPPED_STAGE_PLACE_COUNTS` | src/Domain/CloudDrive/Services/Server/DriveSearchService.php | docs/operations.md |
| `DriveSearchService::findSpellingOfTranslatedTerms()` | src/Domain/CloudDrive/Services/Server/DriveSearchService.php | docs/operations.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v3.12.0..HEAD` (b4dae9a), `## Unreleased`, the
module skill and `references/code-map.md`, `docs/api.md` 4.16.1, `docs/openapi.yaml` (C3 / C4 parameters and answers)
and `docs/operations.md` › Content index › Search latency, against `DriveSearchService`, `DriveContentSearchService`,
`DriveContentSearchPage`, `DriveContentSearchRun`, `DriveIndexPointPayload`, `DriveDocumentText` and
`DriveNodesController`.

- **ddd-standards:** no setting, env variable, token, link or secret in the diff; the edit thresholds of the spelling
  check (two edits from seven letters, one from five) and the skipped-stage values are constants. No standard concern
  has an own variant.
- **Host / operator steps:** none (no schema change, no reindex, no new setting). `skippedStages` and `searchTimings`
  reach a host once the client package declares them on `DriveSearchResult` (set through `setPropertyWhenKnown()`);
  until then the `Server-Timing` header carries the stages as in 3.12.0.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — this pass: row
  "Content search" names the 3.13.0 behaviour (`skippedStages` / `searchTimings`, translation spelt right as the
  correction, filter words leaving translations, order inside a rank class, one query embedding per request). The
  description already routes "weak/slow search"; no new trigger needed, left unchanged (within 1024 characters).
- References and READMEs updated: with the change `docs/operations.md` › Search latency and `docs/api.md` (further answer
  fields row); this pass: `docs/openapi.yaml` (`skippedStages`, `searchTimings` on the C3 and C4 answers; `autoCorrect`
  names the translation spelt right), `docs/api.md` (`rankClass` order inside a class, `autoCorrect` and `translatedTerms`
  rows), `docs/operations.md` (filter words leave translations, place counts reuse spaces, passage join and line count),
  `references/code-map.md` › Skipped stages, order in a class, shared embedding (3.13.0).
- Stale knowledge removed: the `autoCorrect` row said the corrected query is always searched without `translatedTerms`
  and only when no word hit — now names the exception for a correction the translations gave; the `rankClass` row
  ordered a class by `searchScore` only — now facts, passage, code passage first. No text claims place counts or the
  correction embed the query again, or that `family` is missing on index hits. No package linking here names the
  changed behaviour.
- Code finding (not blocking, docs-only pass): in `DriveContentSearchService` the new docblock of
  `findMatchedPartOrder()` was inserted below the one-line docblock of `findMatchedPart()` ("PASSAGE (a passage of the
  text) or DESCRIPTION …"), which now stands orphaned above `findMatchedPartOrder()` and leaves `findMatchedPart()`
  without its doc comment; move it back in a later commit.

## Trigger questions

| Question | Skill picked |
|---|---|
| "The host translated `lernkartne` as `lernkarten` and the search still showed the typo without a correction: what does the server do with such a translation now?" | `ddd-module-clouddrive-server-specialist` (row "Content search" 3.13.0; docs/api.md `autoCorrect` row: `DriveSearchService::findSpellingOfTranslatedTerms()`) |
| "`Auge Bild` with translations `eye image` finds files holding `image`: why, and is that still so?" | `ddd-module-clouddrive-server-specialist` (row "Content search" 3.13.0; docs/api.md `translatedTerms` row: filter words leave translations) |
| "A slow drive search answered `belowCutCount` 0 and no facets: how does the client see which stages were skipped and the timings when the host route drops `Server-Timing`?" | `ddd-module-clouddrive-server-specialist` (answer fields `skippedStages` / `searchTimings`; docs/openapi.yaml C3 / C4; operations › Search latency) |
| "Searching `fuß` lists a CSS file before the picture of a foot in the same rank class: what is the order inside a class?" | `ddd-module-clouddrive-server-specialist` (docs/api.md `rankClass` row; `DriveContentSearchService::findMatchedPartOrder()`) |
| "Server-Timing shows `content-embed` twice per request with autoCorrect and placeCounts: is the query embedded more than once?" | `ddd-module-clouddrive-server-specialist` (operations › Search latency: one embedding per request, `DriveContentSearchRun::$queryEmbedding`) |
