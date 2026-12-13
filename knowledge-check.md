# Knowledge check 3.8.0

Version: 3.8.0
Since: v3.7.2

## Changelog entries

- **Office documents get the pictures of their first page.** Where Office renditions are on for the tenant (`officeRenditions.enabled`), a released docx, xlsx, pptx, odt, ods or odp gets THUMBNAIL, TILE and PREVIEW from page 1 of its PDF rendition. The `drive_render` job makes the rendition at upload (`<blob key>.rendition.pdf`, the object a reader's rendition uses: an existing one is reused, a document is never converted twice) within the rendition's caps (`maxSourceBytes`, `maxPages`, `timeoutSeconds`, the converter sandbox), then draws page 1 like a PDF. Its rows have less priority (`DriveBlobDerivativesService::OFFICE_PRIORITY_OFFSET`) and its job waits `derivatives.office.queueDelaySeconds` (60) in the queue: pictures and PDFs of the same upload go first. A document the converter refused is FAILED `OFFICE_UNCONVERTIBLE` and never converted again; renditions off while a job waits is NOT_APPLICABLE `OFFICE_RENDITIONS_OFF` (the backfill asks again once they are on). Without renditions nothing changes: no rows, no preview fields. doc, xls and ppt have no rendition and get no picture. — `docs/operations.md` › Previews › Office documents (3.8.0); `docs/api.md` 4.15; `ddd-module-clouddrive-server-specialist` Previews row and troubleshooting row "an Office document shows no picture"; references/code-map.md Previews row
- **Text files get an excerpt.** A released text, code, CSV, Markdown, JSON or YAML file (passive `text/*` or served as text; never HTML, XML, JavaScript) gets the kind EXCERPT (variant `text`): its first lines as plain text, read from the first 16 KiB, at most `derivatives.excerpt.maxLines` (8) lines and `maxCharacters` (600), controls, text-direction and invisible characters written as `<U+XXXX>` (Core's `UnsafeNameCharacters` set). Kept in the row's `placeholder` (no object, no schema step); list items and file cards carry it as `previewExcerpt` (`previewState` its state, `previewKinds` empty). It does not depend on the content index (whose stored text exists only where the index is on). — `docs/operations.md` › Previews › Text excerpts (3.8.0); `docs/api.md` 4.15; `docs/openapi.yaml` (`previewExcerpt` on list item and card); `ddd-module-clouddrive-server-specialist` troubleshooting row "a text file shows no excerpt"; code-map Previews row
- **`app:drive:derivatives:backfill`** `[--family=PICTURE,PDF,TEXT,OFFICE] [--limit=1000] [--dryRun]`: previews of released files without them requested now (low priority, newest first, Office last and only where renditions are on); `--dryRun` counts per family and lists blob ids. `--tenant=<id>` or `--all-tenants`. The maintenance's backfill takes text files and Office documents too. — `docs/operations.md` › Previews › Backfill command and the Commands table; README › Previews; `ddd-module-clouddrive-server-specialist` troubleshooting rows; code-map
- Settings `derivatives.office.enabled` (true; tenant overlay can only switch it off, allowlisted) and `derivatives.office.queueDelaySeconds` (60), `derivatives.excerpt.maxLines` (8) / `maxCharacters` (600). — `docs/operations.md` › Previews (settings line) and › Tenants › Settings (switch-off only); `config/app/CloudDrive/Server/settings.php` comments
- **perf: the staged-changes mark of a file list reads an index.** Every children, search and trash list asks which of its nodes have staged working copy changes (`DriveWorkingCopiesService::findNodeIdsWithStagedChanges()`, by space and node ids); `DriveWorkingCopyEntries` had no index on the node. New index `(driveSpaceId, driveNodeId)` on the entity (`app:drive:schema:apply` adds it; nothing to do by hand). Measured on the children list of 60 pictures with READY previews: 13 statements, the same as for 2 items (no read per item); the new `ChildrenListingQueryCountTest` holds that. — `docs/operations.md` › Rollout / Upgrade › 3.8.0 step 1 (written in this pass: the release's only schema change, code runs before it); test `tests/Integration/ChildrenListingQueryCountTest.php`
- **The issue of a preview runs on the preview lane.** A folder page of tiles sends two requests per tile: the issue E3 `POST /api/drive/deliveries` and the read `GET /drive-content/deliveries`, both with `X-Drive-Call-Class: preview`. Only the read had the preview lane (3.5.1); the issues took the 14 main slots (11 without the background reserve) beside the screen's other calls and were refused 429 `slots`, which the host's content route answered its browser as 503 (about one tile in ten of a 20-picture folder). The shipped nginx now admits the issue sent as `preview` on the lane like its read (`location = /api/drive/deliveries`: the lane's admission, slot file and FPM pool `preview`); without the header it stays on the main lane. Its budget was already the preview one (3.7.0). Tests: the location in `docker/nginx.conf`, the gateway emulation's lane, and an issue answering 200 on the lane while the main lane is full (`PreviewLaneTest`). — `docker/nginx.conf` (header and the location); `docs/operations.md` › Web gateway (preview lane); `docs/api.md` 4.6; `ddd-module-clouddrive-server-specialist` Web gateway row and the 429 troubleshooting row
- **An nginx configuration of your own** adds the location `= /api/drive/deliveries` as the delivery read's (`auth_request /internal/drive-admit-delivery`, `fastcgi_pass $drive_delivery_upstream`, the lane's `DRIVE_SLOT_*` parameters); without it the issues stay on the main slots as before. `mgamadeus/ddd-clouddrive` 2.8.0 also sends a gateway refusal of an issue again instead of failing the tile. — `docs/operations.md` › Rollout / Upgrade › 3.8.0 step 2 (this pass); `ddd-module-clouddrive-server-specialist` troubleshooting row "a folder page of tiles draws 429"
- **Switch:** Office pictures need `officeRenditions.enabled` on (platform or tenant file; off by default). Only then do Office documents get pictures; a tenant switches the conversion at upload off with `derivatives.office.enabled: false` (renditions stay on demand). Text excerpts need nothing. — `docs/operations.md` › Previews › Office documents; › Rollout / Upgrade › 3.8.0 step 5
- **Image:** the image already carries LibreOffice and the converter sandbox (Converter isolation); an own image needs both for Office pictures, nothing new for excerpts. Previews need no schema step; the release's only schema change is the index of the staged-changes mark (Fixed above: `app:drive:schema:apply` before the image, as always; the code runs before it exists). All steps in order: `docs/operations.md` › Rollout / Upgrade › 3.8.0. — `docs/operations.md` › Rollout / Upgrade › 3.8.0 step 1 (this pass corrected the entry: it said `app:drive:schema:apply` is a no-op, but the release adds the `DriveWorkingCopyEntries` index)
- **Backfill per tenant:** after switching renditions on, `app:drive:derivatives:backfill --tenant=<id> --family=OFFICE --dryRun` counts the documents, then the same without `--dryRun`, in steps with `--limit`; `--family=TEXT` for the excerpts of existing text files (cheap). Otherwise `app:drive:maintain` backfills `backfill.ratePerMinute` × 15 blobs per run. — `docs/operations.md` › Previews › Backfill command; › Rollout / Upgrade › 3.8.0 step 5
- **CPU:** one LibreOffice conversion per Office document, typically 2–10 s of one core, up to `officeRenditions.timeoutSeconds` (120) for a large deck or sheet, in the `drive_render` consumer; plan the backfill of a tenant with many Office files (requests of at least 500m for `drive_render`, Resources). — `docs/operations.md` › Previews › Office documents (CPU); › Rollout / Upgrade › 3.8.0 step 5
- **Clients:** `previewExcerpt` is new on list items and cards (mgamadeus/ddd-clouddrive passes it through); a client shows it as text, never as markup. Office pictures reach clients through the existing `previewKinds` / `tileUrl`. — `docs/api.md` 4.15; `docs/openapi.yaml`; mgamadeus/ddd-clouddrive 2.8.0 README › Previews
- **feat: every content search ranks by class and cuts weak hits.** Hits come as `EXACT_NAME` > `NAME_PREFIX` > `PHRASE` > `ALL_WORDS` > `MEANING` > `SOME_WORDS` (`rankClass`, `searchScore`), each with name and passage highlights in UTF-16 ranges, `pageKind` (`PAGE`, `SLIDE`, `SHEET`) and `line`. A meaning-only hit needs `contentIndex.qualityCut.meaningMinScore` (0.32) and at most `meaningRelativeMargin` (0.05) below the best meaning; a hit holding some of the words needs `minWordCoverage` (0.5) and at most `maxWordCoverageGap` (0.25) below the best; the rest is counted (`isQualityCutApplied`, `belowCutCount`) and answered marked only with `includeBelowCut=true`. The answer names its `scope` (`FOLDER` with subfolders, `SPACE`, `ALL_SPACES`, `CONNECTED_DRIVE`). Reserved fields (null): `facets`, `recognizedFilters`, `didYouMean`, `unreadableFileCount`, `meaningMatchText`, `furtherMatches`. docs/api.md 4.16, docs/openapi.yaml. — `docs/api.md` 4.16 (field table, request paragraph); `docs/openapi.yaml` (`includeBelowCut`, `DriveTextRanges`, `DriveSearchScope`, answer fields); `docs/operations.md` › Content index settings table (`qualityCut.*`); `ddd-module-clouddrive-server-specialist` Content search row; code-map › Ranking and quality cut (3.8.0)
- **fix: `inFolderId` narrows the index query.** The content search of a folder asked the index for the best points of the whole space and filtered afterwards, so a folder's files were lost among the others; the query now carries the folder (`ancestorNodeIds`). — `docs/api.md` 4.16 request paragraph; code-map (`DriveIndexQuery::$belowFolderNodeId`, the points' `ancestorNodeIds`)
- **fix: one-word queries across languages.** A picture known only by its description ("an eye") is found for "auge": `factsMeaningScoreFloor` 0.5 → 0, `denseScoreThreshold` 0.35 → 0.25, the default `queryPrefix` asks for any language; the quality cut keeps only hits near the best meaning. Query vectors are cached per query prefix. — `docs/operations.md` › Content index (Embedder and one-word queries across languages; settings table with the old values); `ddd-module-clouddrive-server-specialist` troubleshooting row "a one-word query in another language"; › Rollout / Upgrade › 3.8.0 step 3
- **perf: about 1 s per search.** Names never wait for the index; `meaningDeadlineMilliseconds` 4000 → 1500; the passages of a page are read in one parallel round; function words (`gibt`, `finde`, `show`, …) never count; a search over 1 s logs its phases (`[CloudDrive] content search took …`). — `docs/api.md` 4.16 request paragraph (the slow-search log line); `docs/operations.md` › Content index settings (`meaningDeadlineMilliseconds` 1500); code-map (`DriveContentSearchService::SLOW_SEARCH_MILLISECONDS`)
- **feat: `app:drive:index:fill-missing-vectors [--dryRun] [--limit=10000] [--format=json]`** counts the points without a meaning vector (FACTS and CONTENT) and queues an index task per file holding one. — `docs/operations.md` › Content index › Points without meaning vectors; › Rollout / Upgrade › 3.8.0 step 4; `ddd-module-clouddrive-server-specialist` troubleshooting row; code-map (commands paragraph). The interface docblock named a command `missing-vectors` that does not exist: fixed in this pass
- **Host / operator (search) 1–5** (no re-embedding, new and changed `contentIndex` settings, remove an explicit `factsMeaningScoreFloor: 0.5`, `fill-missing-vectors --dryRun` per tenant, the embedder choice, the client version). — `docs/operations.md` › Rollout / Upgrade › 3.8.0 steps 3, 4, 6 (this pass) and › Content index; the client version named as 2.8.0 in this pass (was "the next release after 2.7.0")

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveBlobDerivative::FAILURE_NO_TEXT` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivative::FAILURE_OFFICE_RENDITIONS_OFF` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivative::FAILURE_OFFICE_UNCONVERTIBLE` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivative::JOB_KINDS` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivative::JOB_VARIANTS` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivative::KIND_EXCERPT` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveBlobDerivative::VARIANT_TEXT` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivative::findVariantOfKind()` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivative::isExcerptReady()` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesBackfill` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivativesBackfill.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::DEFAULT_EXCERPT_MAX_CHARACTERS` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::DEFAULT_EXCERPT_MAX_LINES` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::DEFAULT_OFFICE_QUEUE_DELAY_SECONDS` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::EXCERPT_CONTENT_TYPE` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::EXCERPT_SOURCE_BYTES` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::EXCERPT_TAB_SPACES` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::MAX_EXCERPT_CHARACTERS` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::MAX_EXCERPT_LINES` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::OFFICE_PRIORITY_OFFSET` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::OFFICE_SOURCE_CONTENT_TYPES` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::SOURCE_FAMILIES` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::SOURCE_FAMILY_OFFICE` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::SOURCE_FAMILY_PDF` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::SOURCE_FAMILY_PICTURE` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::SOURCE_FAMILY_TEXT` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::backfillDerivatives()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::buildExcerptOfText()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveBlobDerivativesService::findKindsOfSourceFamily()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::findSourceFamilyOfBlob()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::getDriveOfficeRenditionsService()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::getExcerptMaxCharacters()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::getExcerptMaxLines()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::getMaxOfficeSourceBytes()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::getOfficeQueueDelaySeconds()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::isExcerptSourceContentType()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::isOfficePreviewEnabled()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveBlobDerivativesService::isOfficePreviewSwitchedOn()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::isOfficeSourceContentType()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndex::countPointsWithoutDenseVector()` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveContentIndex.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndex::findSpaceIdsOfNodesWithoutDenseVector()` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveContentIndex.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndex::findTermCountsOfNodes()` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveContentIndex.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$isQualityCutEnabled` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$maxWordCoverageGap` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$meaningMinScore` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$meaningRelativeMargin` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$minWordCoverage` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::DEFAULT_DENSE_SCORE_THRESHOLD` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::DEFAULT_MAX_WORD_COVERAGE_GAP` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::DEFAULT_MEANING_MIN_SCORE` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::DEFAULT_MEANING_RELATIVE_MARGIN` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::DEFAULT_MIN_WORD_COVERAGE` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::DEFAULT_QUERY_PREFIX` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::$isBelowCut` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::$line` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::$pageKind` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::$rankClass` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::PAGE_KIND_PAGE` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::PAGE_KIND_SHEET` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::PAGE_KIND_SLIDE` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::RANK_CLASSES` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::RANK_CLASS_ALL_WORDS` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::RANK_CLASS_EXACT_NAME` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::RANK_CLASS_MEANING` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::RANK_CLASS_NAME_PREFIX` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::RANK_CLASS_PHRASE` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::RANK_CLASS_SOME_WORDS` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchPage::$belowCutCount` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchPage.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchPage::$isQualityCutApplied` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchPage.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchPage::$phaseTimings` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchPage.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchPage::$queryTokens` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchPage.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchService::SLOW_SEARCH_MILLISECONDS` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchService::findElapsedMilliseconds()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchService::findPageKind()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchService::findRankClass()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchService::findWordCoverage()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchService::markHitsBelowQualityCut()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDerivativesBackfill` | src/Symfony/Commands/CloudDrive/DriveDerivativesBackfill.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveDocumentText::PASSAGE_WORD_REACH_CHARACTERS` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentText::findLineOfOffset()` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentTextService::findTextsOfBlobs()` | src/Domain/CloudDrive/Services/Server/DriveDocumentTextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFakeTextEmbedder::CONCEPT_WORDS` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveFakeTextEmbedder.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexFillMissingVectors` | src/Symfony/Commands/CloudDrive/DriveIndexFillMissingVectors.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexQuery::$belowFolderNodeId` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexQuery.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeListItem::$previewExcerpt` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionsService::findExtensionOfContentType()` | src/Domain/CloudDrive/Services/Server/DriveOfficeRenditionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionsService::findFailureReasonCodeOfBlob()` | src/Domain/CloudDrive/Services/Server/DriveOfficeRenditionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionsService::isTransientFailure()` | src/Domain/CloudDrive/Services/Server/DriveOfficeRenditionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSearchService::buildSearchScope()` | src/Domain/CloudDrive/Services/Server/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServerFileCard::$previewExcerpt` | src/Domain/CloudDrive/Entities/Server/Content/DriveServerFileCard.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSparseTextEncoder::findQueryContentTokens()` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveSparseTextEncoder.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v3.7.2..HEAD` (54c3e89), `## Unreleased`, the
developer skill and its code map, README, `docs/api.md`, `docs/operations.md`, `docs/openapi.yaml`, `docker/nginx.conf`
and the settings file, against `DriveContentSearchService`, `DriveSearchService`, `DriveQdrantContentIndex`,
`DriveContentIndexSettings`, `DriveBlobDerivativesService` (Office, excerpt, backfill), `DriveDocumentText`, the two new
commands, `DriveTenantCommandSubscriber` and `DriveTenantSettingsAllowlist`.

- **Version:** 3.8.0, a minor: new features (ranked search, Office pictures, excerpts, two commands), new settings and
  changed defaults, one index. No breaking change: new public members only, the `DriveContentIndex` interface gains
  three methods (a host implementation of its own must add them; both shipped implementations do).
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-server-specialist`
  (with the change: Content search, Previews and Web gateway rows, troubleshooting rows for one-word queries across
  languages, missing vectors, Office without a picture, text without an excerpt, tiles drawing 429). This pass: the
  description named only "picture and PDF previews, content search"; it now names "previews (picture, PDF, Office,
  text)", "ranked content search" and the trigger "weak search hits" (1022 characters, strict YAML parse OK).
- References and READMEs updated: code-map (with the change: Ranking and quality cut, Previews row, commands).
  This pass: `docs/operations.md` › Rollout / Upgrade › **3.8.0** (new: schema then image, the nginx location, remove
  explicit old content-index values, `fill-missing-vectors --dryRun` per tenant, the backfill with `--dryRun` and
  `--limit`, the client version); "Unreleased" → "3.8.0" in `docs/api.md` (4.15 twice, backfill line),
  `docs/operations.md` (Previews twice) and README; "from the next release after 3.7.2" → "from 3.8.0" (Web gateway).
- Stale knowledge removed: the changelog's Office host note said "No schema step (`app:drive:schema:apply` is a
  no-op)" and "An image step only" while the release adds the `DriveWorkingCopyEntries (driveSpaceId, driveNodeId)`
  index: corrected. "the next release after 2.7.0" / "its next release" of mgamadeus/ddd-clouddrive → 2.8.0. The
  `DriveContentIndex::countPointsWithoutDenseVector()` docblock named a command `app:drive:index:missing-vectors` that
  does not exist: → `app:drive:index:fill-missing-vectors`. Grep of docs, skill, README and settings for the old
  defaults (`0.35`, `4000`, `factsMeaningScoreFloor` 0.5, "pictures and PDFs"): every remaining mention is marked as
  the value up to 3.7.x. The client package (ddd-clouddrive) carries the answer fields and `previewExcerpt` in 2.8.0
  (its own knowledge pass).
- Standards (`ddd-standards`, `ddd-untrusted-input-specialist`): no own token, HMAC or secret; every new value is a
  setting in `config/app/CloudDrive/Server/settings.php` (tenant overlay allowlisted, switch-off only for
  `derivatives.office.enabled`), no env variable. The excerpt writes control, text-direction and invisible characters
  as `<U+XXXX>` with Core's `UnsafeNameCharacters` pattern and is documented as text, never markup; Office documents go
  through the existing rendition path (converter sandbox) and page 1 through `pdftoppm` as before. Conventions: every
  new file has `strict_types`, no `private` / `final`.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Searching the drive for 'auge' doesn't find the pictures described as 'eye'" → `ddd-module-clouddrive-server-specialist`
    (troubleshooting row; `docs/operations.md` › Content index, Rollout 3.8.0 step 3).
  - "The content search returns a lot of weak hits / what is belowCutCount?" → same skill (Content search row;
    `docs/api.md` 4.16).
  - "Some files were indexed while the embedder was down, how do I give them vectors?" → same skill (troubleshooting
    row `app:drive:index:fill-missing-vectors`).
  - "Word documents in the drive show no thumbnail" → same skill (troubleshooting row; Previews › Office documents).
  - "Old text files have no excerpt tile, how do I backfill?" → same skill (`app:drive:derivatives:backfill --family=TEXT --dryRun`).
  - "A folder of pictures still gets 429 on tiles with our own nginx" → same skill (429 troubleshooting row; Rollout
    3.8.0 step 2).
  - "The children list got slow with working copies" → same skill (Rollout 3.8.0 step 1: the index).
- Review findings (reported, not changed here):
  - **Convention:** `DriveContentSearchService::markHitsBelowQualityCut()` (public static) takes a struct-shaped
    `array{hit, indexHit, wordCoverage}` list, and `DriveDocumentTextService::findTextsOfBlobs()` (public) answers
    `array<int, DriveDocumentText>`: the AGENTS.md rule asks for a VO / ObjectSet on public surface. Candidate for a
    follow-up; no wire shape is affected.
  - **Fragile SQL:** the derivative statements write `"variant" IN (?, ?)` with `...DriveBlobDerivative::JOB_VARIANTS`
    spread into it; a third job variant would misalign the parameters silently. Placeholders built from the constant's
    count would hold.
  - **Lock:** `composer.lock` still holds mgamadeus/ddd-clouddrive 2.5.1 and is out of date with `composer.json`
    (pre-existing). Locally the kernel suite's `ProcessStateInventoryTest` reports
    `DriveServiceClient::$loggedNotConfiguredMessages` of that old client as unclassified (2.5.1 ships no
    `config/process-state-classification.php` entry; the client's current version does); CI is green because the class
    is not loaded there. Raising the floor to `^2.8` with a lock update removes it.
- Gates: `vendor/bin/ddd-knowledge-check release` OK (90 new symbols, all named; consistency 0 findings);
  `ddd-server-messages build --check` 0 problems; unit suite green, kernel suite green but the local-only finding
  above; integration suites not run here (no database; CI runs them on every push).
