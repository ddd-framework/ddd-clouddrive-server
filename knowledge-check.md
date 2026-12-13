# Knowledge check 3.11.0

Version: 3.11.0
Since: v3.10.0

## Changelog entries

- **fix: a translation matches whole words only.** `ohr` → `ear` no longer finds `feel-fear.png`; a term of several words (`spring sale`, `quantum physics`, `back tooth`) finds only files holding all of them (one index query per term), names and descriptions are read as words, not substrings. — docs/api.md 4.16.1 (`translatedTerms` row: whole words, all words of a term), docs/openapi.yaml (C3 / C4 `translatedTerms`, this pass); `references/code-map.md` › Field retest (`DriveContentSearchService::findTermHeldAsWords()`, `DriveContentIndex::findTermCountsOfNodes()`); skill row "Content search" and troubleshooting row "weak search hits" (this pass)
- **fix: a translation equal to the query but for case, spaces and hyphens is dropped** (`E-Bike-Leasing` for `e-bike leasing`). — docs/api.md 4.16.1 (`translatedTerms` row), docs/openapi.yaml (this pass); `references/code-map.md` (`DriveContentSearchService::foldTermWithoutSeparators()`)
- **fix: translation hits beside a name hit go below the cut** (`lernk`, `english-body-emotion-cards`: names, not words to translate; `qualityCut.translationsBesideNameHits` true keeps them), and **without a name or all-words hit at most `qualityCut.translatedOnlyMaxHitsAboveCut` (10) translation hits stay above the cut** (`quantenphysik`, `Frühjahrsaktion Hauptpreis`; 0 = no cap). — docs/api.md 4.16.1 (`translatedTerms` row: below the cut beside `EXACT_NAME` / `NAME_PREFIX`, the cap); docs/operations.md settings table (`qualityCut.translationsBesideNameHits` / `translatedOnlyMaxHitsAboveCut`, this pass); `config/app/CloudDrive/Server/settings.php` (comments); `references/code-map.md` (`DriveContentSearchService::markTranslatedHitsBelowCut()`, `DriveContentIndexSettings::$isTranslationsBesideNameHitsKept`, `DriveContentIndexSettings::$translatedOnlyMaxHitsAboveCut`); skill row "Content search" and troubleshooting row "weak search hits" (this pass)
- **fix: translations no longer hide a spelling correction.** A search with only translation hits gets `didYouMean` / `correctedQuery` (`lernkraten`); a corrected search drops the translations of the misspelt word. — docs/api.md 4.16.1 (`autoCorrect` row: `TRANSLATED_WORDS` no literal hit, corrected search without the `translatedTerms`); `references/code-map.md` (`DriveContentSearchRun::hasLiteralHitsAboveCut()`); skill row "Content search" (this pass)
- **fix: weak meaning hits beside a word hit go below the cut.** A `MEANING` hit stays above the cut beside a file found by its words only with `qualityCut.meaningBesideWordsMinShare` (0.9) of that file's similarity; without a similarity of the word hit, only when the meaning hits stand apart (`auge`, `wut`). — docs/api.md 4.16.1 (quality cut paragraph); docs/operations.md settings table (`qualityCut.meaningBesideWordsMinShare`, this pass); `config/app/CloudDrive/Server/settings.php`; `references/code-map.md` (`DriveContentSearchService::markMeaningHitsBesideWordHitsBelowCut()`, `DriveContentIndexSettings::$meaningBesideWordsMinShare`); skill troubleshooting row "weak search hits" (this pass)
- **fix: the uncertainty guard also fires beside `SOME_WORDS` hits** (`gewinnspiel preise`: ten logos by meaning and one file holding one word answered without `isMeaningUncertain`). — docs/api.md 4.16.1 (`isMeaningUncertain`: or a `SOME_WORDS` hit beside them), docs/openapi.yaml `isMeaningUncertain` (this pass); skill row "Content search" (this pass)
- **docs: a machine caption ranks as content** (`ALL_WORDS`, deliberate), also when the description holds the word only inside a compound; `DESCRIPTION_WORDS` stays for the file's own description and tags. — docs/api.md 4.16.1 (description words paragraph: a machine caption ranks like content); `references/code-map.md` (`DriveContentSearchService::restoreCaptionWordHits()`, `DriveContentSearchService::captionHoldsWholeWords()`); skill row "Content search" (this pass)
- **fix: `--all-tenants` names why a tenant is skipped.** "its breaker is open" only when the control store holds an open breaker; a store that cannot be read (a blocked connection) is named with its error class and message, without hosts, addresses or credentials. The exit code stays 75. — docs/operations.md › Tenants › Breaker and prober (both skip lines, `DriveTenantBreakerService::describeReadFailure()`, this pass); `references/code-map.md` (`DriveTenantBreakerState::createUnread()`, `DriveTenantBreakerState::isUnread()`, `DriveTenantBreakerState::$unreadReason`); skill troubleshooting row "`--all-tenants` skips a tenant" (this pass)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveContentIndexSettings::$isTranslationsBesideNameHitsKept` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$meaningBesideWordsMinShare` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$translatedOnlyMaxHitsAboveCut` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::DEFAULT_MEANING_BESIDE_WORDS_MIN_SHARE` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::DEFAULT_TRANSLATED_ONLY_MAX_HITS_ABOVE_CUT` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchService::captionHoldsWholeWords()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchService::findTermHeldAsWords()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchService::foldTermWithoutSeparators()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchService::markMeaningHitsBesideWordHitsBelowCut()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchService::markTranslatedHitsBelowCut()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantBreakerService::describeReadFailure()` | src/Domain/CloudDrive/Services/Server/DriveTenantBreakerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantBreakerState::$unreadReason` | src/Modules/CloudDriveServer/Tenants/DriveTenantBreakerState.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantBreakerState::createUnread()` | src/Modules/CloudDriveServer/Tenants/DriveTenantBreakerState.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantBreakerState::isUnread()` | src/Modules/CloudDriveServer/Tenants/DriveTenantBreakerState.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v3.10.0..HEAD` (e30fdcd), `## Unreleased`, the
module skill and `references/code-map.md`, `docs/api.md` 4.16.1, `docs/openapi.yaml`, `docs/operations.md` (Content
index settings table, Search settings, Tenants › Breaker and prober) and `config/app/CloudDrive/Server/settings.php`,
against `DriveContentSearchService`, `DriveContentSearchRun`, `DriveContentIndexSettings`, `DriveTenantBreakerService`,
`DriveTenantBreakerState` and `DriveTenantCommandSubscriber`.

- **ddd-standards:** the three new settings are read from the `contentIndex.qualityCut` config
  (`DriveContentIndexSettings`, defaults as typed constants), no env variable; no token, link or secret in the diff. The
  breaker's read-failure text strips hosts, addresses, quoted values and credentials before it reaches an operator's
  line.
- **Host / operator steps:** none required (defaults apply, no schema change, no reindex); the three settings are in
  the changelog's host notes and, this pass, in the `docs/operations.md` settings table.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — this pass: row
  "Content search" names the 3.11.0 behaviour (whole-word translations, the translation cuts and cap, spelling beside
  translations, meaning beside words, captions as content, uncertainty beside `SOME_WORDS`); new troubleshooting rows
  "weak search hits: a translation finds a word inside another …" and "`--all-tenants` skips a tenant (exit 75)". The
  description already carries "weak search hits" and "breaker reset"; unchanged (no new trigger needed).
- References and READMEs updated: with the change `references/code-map.md` (Field retest), `docs/api.md` 4.16.1,
  settings file comments; this pass: `docs/openapi.yaml` (`translatedTerms` whole words, `isMeaningUncertain` beside
  `SOME_WORDS`), `docs/operations.md` settings table (`qualityCut.meaningBesideWordsMinShare`,
  `translationsBesideNameHits` / `translatedOnlyMaxHitsAboveCut`) and Breaker and prober (the two skip lines).
- Stale knowledge removed: the OpenAPI described `translatedTerms` and `isMeaningUncertain` as before the change
  (no whole-word rule, meaning hits only) — corrected; the skill row "Content search" still said a sliced file is
  "queued again behind the others" — now behind the tasks of its priority (`freshFirst`), else the queue, as
  operations teaches. No text claims a translated term matches inside words, that translation hits suppress
  `didYouMean`, or that a caption-only hit is `DESCRIPTION_WORDS`. The `--all-tenants` skip was taught only as "exits
  75"; now both messages are named.
- Client: vendor holds mgamadeus/ddd-clouddrive 2.10.0 as a real directory; consistency 0 findings here (the 51
  findings of another workspace come from a symlinked client there).
- Code finding: none blocking (no code changed in this pass).

## Trigger questions

| Question | Skill picked |
|---|---|
| "Searching `ohr` with the host's translation `ear` also returns `feel-fear.png`, and `spring sale` finds files that only say `sale`: is that fixed?" | `ddd-module-clouddrive-server-specialist` (row "Content search" / troubleshooting "weak search hits" → 3.11.0 whole-word terms, all words of a term; docs/api.md 4.16.1 `translatedTerms`) |
| "A search for a file by its name shows ten translated hits around it; how do we keep the named file alone above the cut, and what limits translation-only answers?" | `ddd-module-clouddrive-server-specialist` (`qualityCut.translationsBesideNameHits`, `qualityCut.translatedOnlyMaxHitsAboveCut` 10; operations settings table) |
| "Weak meaning hits appear beside the file that holds the query words; which setting decides that?" | `ddd-module-clouddrive-server-specialist` (`qualityCut.meaningBesideWordsMinShare` 0.9) |
| "A misspelt query gets no `didYouMean` because the host's translations found something: since when does the correction still come?" | `ddd-module-clouddrive-server-specialist` (row "Content search": 3.11.0, translation hits no longer hide `didYouMean`; docs/api.md `autoCorrect` row) |
| "`app:drive:maintain --all-tenants` skips every tenant with exit 75 although no breaker tripped: what is wrong?" | `ddd-module-clouddrive-server-specialist` (troubleshooting "`--all-tenants` skips a tenant": `the control store could not be read for its breaker (…)` → the control store's connection; operations › Breaker and prober) |
