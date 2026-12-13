# Knowledge check 3.5.0

Version: 3.5.0
Since: v3.4.0

## Changelog entries

- **Writes side by side into one folder no longer deadlock (500):** new files (F5), copies (F7) and new folders by path into one folder at the same moment (an image set of up to four pictures, parallel agent copies) waited for each other in a circle: each held the folder `FOR SHARE` (`requireWritableFolder()`) and then wanted to update its child count, or waited for the other's new name in the unique index while holding the child count; PostgreSQL failed one with `40P01` and the call answered 500. Every write that claims or frees a name in a folder (new file, new folder, `findOrCreateFolderPath()`, move, trash, restore) now locks the folder's row first (`FOR NO KEY UPDATE`, `DriveNodesService::lockFolderForNameClaim()` / `lockFoldersForNameClaim()` in id order), before the folder's check, and looks the name up again under the lock: such writes run one after the other per folder and all succeed under their own names. Writes of new versions of existing files take no folder lock. — skill `ddd-module-clouddrive-server-specialist` troubleshooting row (side-by-side writes, deadlock); `references/code-map.md` (`DriveNodesService::lockFolderForNameClaim()` / `lockFoldersForNameClaim()`); docs/api.md 4.13; CHANGELOG Host / operator (nothing to configure).
- **A deadlock or serialization conflict is never a 500:** every route with an operation key runs its controller again when it loses one (`DriveTransactionsService::runRetryingOnContention()`: a savepoint per try inside the request's transaction, at most 3 tries with a random wait of 20–60 ms, then 40–120 ms; SQLSTATE 40P01 / 40001, MariaDB 1213 / 1205). A write that loses every try, and a contention on any other route, answers 503 `DATABASE_CONTENTION` with `Retry-After: 1` (`DriveDatabaseContentionException`): nothing saved, the operation key free again; the client (`ddd-clouddrive`) sends it again on its own. — skill `ddd-module-clouddrive-server-specialist` troubleshooting rows (deadlock, G1 bulk move: 503 `DATABASE_CONTENTION`) and description trigger "503 DATABASE_CONTENTION"; code-map (`DriveTransactionsService::runRetryingOnContention()`, its constants, `DriveRequestSubscriber::runControllerRetryingOnContention()`, `DriveDatabaseContentionException`, `DriveReasonCodes::DATABASE_CONTENTION`); docs/api.md error table; docs/openapi.yaml.
- **Office text through Core (mgamadeus/ddd 4.5 on):** where the installed Core has `DocumentTextExtractionService`, Word, Excel, PowerPoint and OpenDocument files get their text for the content index, with the drive's `contentIndex.maxSourceBytes` as Core's document cap (Core's own default is 25 MB) and nothing kept in Core's cache (the drive stores the text itself). An older Core keeps them without text, as before; the floor is not raised yet. — skill `ddd-module-clouddrive-server-specialist` row Content search (Office once Core has `DocumentTextExtractionService`, mgamadeus/ddd 4.5); code-map row `DriveDocumentTextService`; docs/operations.md › Content index; README feature bullet (added in this pass).
- **Name search on the index (S0):** the name search (C3, C4, the `query` of C1) runs `LIKE '%word%'` on `DRIVE_FOLDED_NAME(nameFolded)` (`ddd_fold(nameFolded) COLLATE "C"`, `DriveFoldedName`, `DriveNodesService::applyFoldedNameContains()`), the expression of a new trigram index on `DriveNodes.nameFolded` (Core's NAME fulltext index, `gin_trgm_ops`): a space of 100,000 nodes is searched by the index, not by a scan. The hits are those of before, a word inside a name included. — code-map › Entities (search wiring: `DriveFoldedName`, `DriveDqlFunctions::FUNCTION_FOLDED_NAME`, `DriveNodesService::applyFoldedNameContains()`; moved there from docs/operations.md in this pass); docs/operations.md › Rollout / Upgrade › 3.5.0 step 4 (the index, quiet minute); CHANGELOG Host / operator step 4.
- **C4 `origin`:** the search over several spaces takes `origin` like the file lists (files only; unknown = 400); before it was ignored (server `DriveSearchRequest` with `origins`). — docs/api.md C4 (`origin`); code-map search wiring (`DriveSearchRequest` origins).
- **Large files are scanned whole:** the clamd size settings `maxFileSize`, `maxScanSize`, `streamMaxLength` ship unset and follow the largest file the drive accepts (`DriveScanLimitsService`: spaceKinds and the spaces' own `maxFileSizeBytes`, capped by a tenant's `limits.maxFileBytes`); a value set caps the scan lower. The scanning workers ask clamd which stream it takes (a `zINSTREAM` announcing one chunk without data; clamd refuses a length above its StreamMaxLength at once) and lock a larger file `SCAN_TOO_LARGE` instead of sending it. New `maxScanTimeSeconds` (clamd.conf MaxScanTime, default 600); the wait for clamd is at least that plus 60 s (before: `timeoutSeconds` 300). — skill `ddd-module-clouddrive-server-specialist` row "Malware scan, large files (3.5.0)" (added in this pass) and troubleshooting row `SCAN_TOO_LARGE`; docs/operations.md › Malware scan › Large files; code-map (`DriveScanLimitsService`, `ClamdDriveMalwareScannerService` probe members); Rollout / Upgrade › 3.5.0 step 9.
- **L1** `scanLimitBytes`, `largestAcceptedFileBytes`, `scanLimitProblem` (a size setting or clamd below the largest accepted file, a timeout below MaxScanTime; never unready). **L2** `maxScannableFileBytes` (null = no limit known). — docs/api.md L1 / L2; docs/openapi.yaml; skill row "Malware scan, large files"; docs/operations.md › Malware scan › Large files › Check.
- **List items** `latestVersionStateReasonCode`, `latestVersionScanLimitBytes` (filled with a ddd-clouddrive that carries them). — docs/api.md list item fields; docs/openapi.yaml.
- **`app:drive:scan:rescan-blocked-by-scan-limit [--dryRun]`:** the scan-limit rescan and the rescan of failed scans at once (`app:drive:maintain` does it every round); `--tenant` / `--all-tenants`. — skill `ddd-module-clouddrive-server-specialist` row "Malware scan, large files" and troubleshooting row `SCAN_TOO_LARGE`; code-map › Commands (`DriveScanRescanBlockedByScanLimit`); docs/operations.md › Malware scan › Large files (rollout step 3).
- **Previews of pictures** (`docs/api.md` 4.15): a released picture (JPEG, PNG, GIF, WebP, HEIC, SVG) gets three WebP previews, THUMBNAIL 320, TILE 960 and PREVIEW 2048 px on the long edge (never enlarged, upright, no metadata but the colour profile, first frame), made once per blob by a job of `drive_render` (`DriveDeriveBlobMessage`, `DriveBlobDerivativesService`, table `DriveBlobDerivatives`); decoded only by Core's `RasterImageDecoder` / `SvgRasterizer`. The THUMBNAIL carries a 16-pixel placeholder. List items carry `previewState`, `previewKinds`, `previewVersionId`, `previewPlaceholder`, `previewWidth`, `previewHeight`. E3 `POST /deliveries` takes `derivative` (THUMBNAIL, TILE, PREVIEW) and `cacheUntil`; E4 then answers `image/webp` with `Cache-Control: private, max-age=<until cacheUntil, at most urlWindowSeconds>, immutable` and an ETag, 404 for a trashed file or a preview not READY; rights are checked on every fetch. A file the decoder refuses is FAILED with its reason and never tried again; a failure of the environment stays PENDING. The purge deletes the previews' objects and rows; `app:drive:maintain` deletes those of unreleased blobs, sends lost jobs again (FAILED `ATTEMPTS_EXHAUSTED` after `maxAttempts`) and backfills released pictures without previews. A database without the table works as before (nothing requested, listed or served). File cards (C16 `POST /cards`) carry the same preview fields as list items. — skill `ddd-module-clouddrive-server-specialist` row Previews (3.5.0) (width, height and file cards added in this pass) and troubleshooting row "pictures show no preview" (new); docs/operations.md › Previews; docs/api.md 4.15; code-map rows `DriveBlobDerivativesService`, entities, `DriveDeriveBlobMessage`; README bullet (new).
- **Content search (S1):** `inContent=true` on C3 and C4 searches the files' text where the tenant's content index is on (`CloudDrive.Server.settings.contentIndex`, off by default): names, words (sparse vectors, `DriveSparseTextEncoder`) and meaning (dense vectors of an embedder inside the cluster, `DriveOpenAiCompatibleTextEmbedder`) in Qdrant (`DriveQdrantContentIndex`), fused by reciprocal rank (`DriveContentSearchService`); every hit accepted by PostgreSQL (spaces, trash, system folders, filters, current version). Items carry `passage`, `page`, `matchedBy`; answers `isContentSearchAvailable`, `isMeaningSearchAvailable` (fields of ddd-clouddrive's release with the content search; an older client gets the answer it documents). Without the index, its table or the search service: the search answers by name and names `inContent` unsupported, never an error; without the embedder: words and names. — skill `ddd-module-clouddrive-server-specialist` row Content search, troubleshooting rows `inContent` unsupported / `isMeaningSearchAvailable` false / files not found by content (new); docs/operations.md › Content index; docs/api.md 4.16; code-map rows `DriveContentSearchService`, `DriveContentIndexService`, engine and embedder classes.
- **Tenant isolation of the index:** one collection per tenant (`<prefix>_<tenant>_a`); every query, count and delete carries `tenantId` as its first must-condition, a foreign hit is dropped, an adapter without a tenant cannot be built. — skill `ddd-module-clouddrive-server-specialist` row Content search (tenant must-condition); docs/operations.md › Content index › Tenant isolation; code-map (`DriveQdrantContentIndex`, `DriveContentIndexSettings::buildCollectionName()`).
- **Index tasks and jobs:** a change writes its task in the change's transaction (`DriveIndexTasks`, `DriveIndexTasksService` from `DriveChangesService`); `drive_index` (`DriveIndexTaskMessage`) brings a node's points in line (FACTS point, CONTENT points per passage of 1200 characters, deletes for trash, purge, system folders, depth `off`); `drive_derive` (`DriveDeriveTextMessage`) stores the text of a blob (`pdftotext`, text files; Office through Core's document text extraction when installed) next to it, as are the passage vectors per embedding profile; both deleted with the blob. Place rules `contentIndex.depthRules` (`off` / `facts` / `content` by space kind, audience, root folder; SHARED = facts by default). — skill `ddd-module-clouddrive-server-specialist` row Content search (tasks in the change's transaction); code-map row `DriveIndexTasksService`, messages `DriveIndexTaskMessage` / `DriveDeriveTextMessage`; docs/operations.md › Content index › How it stays current ("own transaction" corrected to "the change's transaction" in this pass, also here in the CHANGELOG).
- **Commands:** `app:drive:index:provision`, `app:drive:index:reconcile [--spaceId]`, `app:drive:index:status [--format=json]`, `app:drive:index:drop --confirm`; `app:drive:maintain` dispatches lost index jobs again. — skill `ddd-module-clouddrive-server-specialist` row Content search (commands, added in this pass); docs/operations.md › Content index › Commands; code-map › Commands.
- **Deletes reach the index:** erasing a space (K8) deletes, after the commit, every object next to its blobs: the content index's stored text and vectors, previews, renditions (`DriveMaintenanceService::deleteDerivedObjectsOfErasedSpace()`); its points go with the SPACE task. A purged file's points go by its task, its stored text with the blob. `app:drive:index:drop` drops the collection AND deletes every `.index-` object of the tenant's store (`DriveContentIndexService::deleteStoredIndexObjects()`) and runs for a disabled tenant entry. — docs/operations.md › Content index › Deletes; code-map (`DriveMaintenanceService::deleteDerivedObjectsOfErasedSpace()`, `DriveContentIndexService::deleteStoredIndexObjects()`); CHANGELOG Host / operator (removing a tenant).
- **Content search on C3 below a folder:** `inFolderId` keeps the content search inside that folder's subtree (`DriveSearchRequest::$belowFolderNodeId` of the server, `DriveNodesService::findFolderSubtreeIdsOfSpaceId()`), and the answer carries the hits' `driveNodes` in the items' order (`DriveNodesController::findNodesOfItemsInItemOrder()`): the agent's findFiles builds on them. — skill `ddd-module-clouddrive-server-specialist` row Content search (`inFolderId`); docs/api.md C3; code-map search wiring (`DriveSearchRequest`, `DriveNodesService::findFolderSubtreeIdsOfSpaceId()`, `DriveNodesController::findNodesOfItemsInItemOrder()`).
- **Fix: a content hit is accepted by its own node.** The acceptance by PostgreSQL ignored the candidates' ids (`DriveNodesService::findNodesOfSpacesByListQuery()` did not apply `driveNodeIds`): a hit could be dropped or a filter missed. The list query's ids are applied now. — code-map row `DriveContentSearchService` (`findAcceptedNodeIds()`); a fix, no rule changes.
- **Side-by-side writes:** writes into one folder now wait for each other; a deadlock is retried and otherwise answers 503 `DATABASE_CONTENTION` with `Retry-After: 1`, never 500. A host may write into one folder from several workers (`ddd-clouddrive` `agentCopies.maxSideBySideCopies`, default 4 from the client release that needs this server; against an older server it falls back to one copy at a time after a deadlock 500). — (Host / operator bullet) docs/operations.md › Rollout / Upgrade › 3.5.0; skill `ddd-module-clouddrive-server-specialist` troubleshooting row (side-by-side writes).
- **Office text** comes with mgamadeus/ddd 4.5 (`DocumentTextExtractionService`); with an older Core those files keep no text. The floor is not raised. — (Host / operator bullet) docs/operations.md › Content index; README feature bullet.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `ClamdDriveMalwareScannerService::DEFAULT_MAX_SCAN_TIME_SECONDS` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::MAX_INSTREAM_CHUNK_LENGTH` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::SCAN_TIMEOUT_MARGIN_SECONDS` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::SIZE_LIMIT_SETTING_NAMES` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::STREAM_PROBE_CACHE_SECONDS` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::STREAM_PROBE_PRECISION_BYTES` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::STREAM_PROBE_REPLY_MICROSECONDS` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::findClamdStreamMaxLengthBytes()` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::findConfiguredMaxScannableFileBytes()` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::findMaxScanTimeSeconds()` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::findScanLimitProblem()` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::findScanTimeoutSeconds()` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::findSizeLimitSettingBytes()` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::interpretStreamProbeReply()` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::probeClamdStreamMaxLengthIfDue()` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `ClamdDriveMalwareScannerService::probeStreamMaxLength()` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DBDriveBlobDerivative` | src/Domain/CloudDrive/Repo/DB/Server/Derivatives/DBDriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DBDriveBlobDerivativeModel` | src/Domain/CloudDrive/Repo/DB/Server/Derivatives/DBDriveBlobDerivativeModel.php | left out: DB*Model |
| `DBDriveBlobDerivatives` | src/Domain/CloudDrive/Repo/DB/Server/Derivatives/DBDriveBlobDerivatives.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DBDriveIndexTask` | src/Domain/CloudDrive/Repo/DB/Server/ContentIndex/DBDriveIndexTask.php | left out: DB* |
| `DBDriveIndexTaskModel` | src/Domain/CloudDrive/Repo/DB/Server/ContentIndex/DBDriveIndexTaskModel.php | left out: DB*Model |
| `DBDriveIndexTasks` | src/Domain/CloudDrive/Repo/DB/Server/ContentIndex/DBDriveIndexTasks.php | left out: DB* |
| `DriveBlobDerivative` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivatives` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivatives.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveBlobDerivativesMaintenance` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivativesMaintenance.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveContentDeliveryRequestDto::$cacheUntil` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveContentDeliveryRequestDto.php | left out: *RequestDto |
| `DriveContentDeliveryRequestDto::$derivative` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveContentDeliveryRequestDto.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentGrantsService::applyPreviewToFileCard()` | src/Domain/CloudDrive/Services/Server/DriveContentGrantsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndex` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveContentIndex.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexService` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexUnavailableException` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveContentIndexUnavailableException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHits` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHits.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchPage` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchPage.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchService` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDatabaseContentionException` | src/Modules/CloudDriveServer/Exceptions/DriveDatabaseContentionException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDeliveryToken::$cacheUntil` | src/Domain/CloudDrive/Entities/Server/Tokens/DriveDeliveryToken.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDeliveryToken::$derivativeKind` | src/Domain/CloudDrive/Entities/Server/Tokens/DriveDeliveryToken.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDerivativeSourceException` | src/Modules/CloudDriveServer/Exceptions/DriveDerivativeSourceException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDeriveBlobHandler` | src/Domain/CloudDrive/MessageHandlers/DriveDeriveBlobHandler.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDeriveBlobMessage` | src/Domain/CloudDrive/MessageHandlers/DriveDeriveBlobMessage.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDeriveTextHandler` | src/Domain/CloudDrive/MessageHandlers/DriveDeriveTextHandler.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDeriveTextMessage` | src/Domain/CloudDrive/MessageHandlers/DriveDeriveTextMessage.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentText` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentTextService` | src/Domain/CloudDrive/Services/Server/DriveDocumentTextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDqlFunctions::FUNCTION_FOLDED_NAME` | src/Domain/CloudDrive/Repo/DB/Server/Query/DriveDqlFunctions.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFakeTextEmbedder` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveFakeTextEmbedder.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFoldedName` | src/Domain/CloudDrive/Repo/DB/Server/Query/DriveFoldedName.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexDepthRule` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexDepthRule.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexDepthRules` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexDepthRules.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexDrop` | src/Symfony/Commands/CloudDrive/DriveIndexDrop.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexHit` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexHits` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexHits.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexPoint` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexPoint.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexPointPayload` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexPointPayload.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexPoints` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexPoints.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexProvision` | src/Symfony/Commands/CloudDrive/DriveIndexProvision.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexQuery` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexQuery.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexReconcile` | src/Symfony/Commands/CloudDrive/DriveIndexReconcile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexStatus` | src/Symfony/Commands/CloudDrive/DriveIndexStatus.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTask` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTask.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTaskCounts` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTaskCounts.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTaskHandler` | src/Domain/CloudDrive/MessageHandlers/DriveIndexTaskHandler.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTaskMessage` | src/Domain/CloudDrive/MessageHandlers/DriveIndexTaskMessage.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTasks` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTasks.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveIndexTasksService` | src/Domain/CloudDrive/Services/Server/DriveIndexTasksService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveListCrossSpaceSearchGetRequestDto::$origin` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveListCrossSpaceSearchGetRequestDto.php | left out: *RequestDto |
| `DriveMaintenanceService::dispatchStaleIndexTasks()` | src/Domain/CloudDrive/Services/Server/DriveMaintenanceService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveMaintenanceService::maintainBlobDerivatives()` | src/Domain/CloudDrive/Services/Server/DriveMaintenanceService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveMaintenanceService::rescanBlobsBlockedByScanLimitNow()` | src/Domain/CloudDrive/Services/Server/DriveMaintenanceService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNoContentIndex` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveNoContentIndex.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeListItem::$previewHeight` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeListItem::$previewKinds` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeListItem::$previewPlaceholder` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeListItem::$previewState` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeListItem::$previewVersionId` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeListItem::$previewWidth` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeListItem.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodesController::findNodesOfItemsInItemOrder()` | src/Presentation/Api/Server/CloudDrive/DriveNodesController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodesService::applyFoldedNameContains()` | src/Domain/CloudDrive/Services/Server/DriveNodesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodesService::applyPreviewToListItem()` | src/Domain/CloudDrive/Services/Server/DriveNodesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodesService::findFolderSubtreeIdsOfSpaceId()` | src/Domain/CloudDrive/Services/Server/DriveNodesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodesService::lockFolderForNameClaim()` | src/Domain/CloudDrive/Services/Server/DriveNodesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveNodesService::lockFoldersForNameClaim()` | src/Domain/CloudDrive/Services/Server/DriveNodesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOpenAiCompatibleTextEmbedder` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveOpenAiCompatibleTextEmbedder.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQdrantContentIndex` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveQdrantContentIndex.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveReasonCodes::DATABASE_CONTENTION` | src/Modules/CloudDriveServer/Exceptions/DriveReasonCodes.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveRequestSubscriber::runControllerRetryingOnContention()` | src/Presentation/Api/Server/CloudDrive/Security/DriveRequestSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveScanLimitsService` | src/Domain/CloudDrive/Services/Server/DriveScanLimitsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveScanRescanBlockedByScanLimit` | src/Symfony/Commands/CloudDrive/DriveScanRescanBlockedByScanLimit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSearchRequest` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveSearchRequest.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSearchService::setPropertyWhenKnown()` | src/Domain/CloudDrive/Services/Server/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServerFileCard::$previewHeight` | src/Domain/CloudDrive/Entities/Server/Content/DriveServerFileCard.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServerFileCard::$previewKinds` | src/Domain/CloudDrive/Entities/Server/Content/DriveServerFileCard.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServerFileCard::$previewPlaceholder` | src/Domain/CloudDrive/Entities/Server/Content/DriveServerFileCard.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServerFileCard::$previewState` | src/Domain/CloudDrive/Entities/Server/Content/DriveServerFileCard.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServerFileCard::$previewVersionId` | src/Domain/CloudDrive/Entities/Server/Content/DriveServerFileCard.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServerFileCard::$previewWidth` | src/Domain/CloudDrive/Entities/Server/Content/DriveServerFileCard.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceSettingsResponseDto::$maxScannableFileBytes` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveServiceSettingsResponseDto.php | left out: *ResponseDto |
| `DriveServiceStatusResponseDto::$largestAcceptedFileBytes` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveServiceStatusResponseDto.php | left out: *ResponseDto |
| `DriveServiceStatusResponseDto::$scanLimitBytes` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveServiceStatusResponseDto.php | left out: *ResponseDto |
| `DriveServiceStatusResponseDto::$scanLimitProblem` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveServiceStatusResponseDto.php | left out: *ResponseDto |
| `DriveSparseTextEncoder` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveSparseTextEncoder.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSparseVector` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveSparseVector.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTextChunk` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveTextChunk.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTextChunker` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveTextChunker.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTextChunks` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveTextChunks.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTextEmbedder` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveTextEmbedder.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTransactionsService::CONTENTION_DRIVER_ERROR_CODES` | src/Domain/CloudDrive/Services/Server/DriveTransactionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTransactionsService::CONTENTION_RETRY_BASE_MILLISECONDS` | src/Domain/CloudDrive/Services/Server/DriveTransactionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTransactionsService::CONTENTION_SAVEPOINT_NAME_PREFIX` | src/Domain/CloudDrive/Services/Server/DriveTransactionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTransactionsService::CONTENTION_SQLSTATES` | src/Domain/CloudDrive/Services/Server/DriveTransactionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTransactionsService::MAX_CONTENTION_ATTEMPTS` | src/Domain/CloudDrive/Services/Server/DriveTransactionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTransactionsService::forgetCachedRowsAfterRollback()` | src/Domain/CloudDrive/Services/Server/DriveTransactionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTransactionsService::isContentionFailure()` | src/Domain/CloudDrive/Services/Server/DriveTransactionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTransactionsService::runRetryingOnContention()` | src/Domain/CloudDrive/Services/Server/DriveTransactionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveVersionsService::getDriveBlobDerivativesService()` | src/Domain/CloudDrive/Services/Server/DriveVersionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v3.4.0..HEAD` (5152248 … 3f0e742), `## Unreleased`,
README, docs/api.md, docs/operations.md, docs/openapi.yaml, the example manifests, the skill and `references/code-map.md`;
skills loaded: `ddd-composer-update-version`, `ddd-skill-creator`, `ddd-untrusted-input-specialist`,
`ddd-database-schema-diff-specialist`, `ddd-geometry-and-vector-specialist`.

- **Code against docs (checked):**
  - Tenant isolation of the index: `DriveQdrantContentIndex` refuses an empty tenant, overwrites every point's
    `tenantId` with its own on upsert, puts `tenantId = <tenant>` first in every query, count and delete filter and
    drops a fused hit of another tenant; the collection is `<prefix>_<tenant>_a` (tenant ids match
    `DriveTenant::ID_PATTERN`, no `_`, so the `-` → `_` mapping cannot make two tenants share a collection); point ids
    and the query-vector cache key carry the tenant. The `app:drive:index:*` commands run per tenant through
    `DriveTenantCommandSubscriber` (`--tenant` / `--all-tenants`; `drop` only with `--tenant`, also for a disabled
    entry); the stored-object delete lists the active tenant's own store only. Every content hit is accepted again by
    PostgreSQL in the caller's spaces with the request's filters; a passage only from the node's current blob whose
    text hash matches. No way across tenants found.
  - Untrusted parsing: PDFs by `pdftotext` as `IsolatedProcess` (multi-tenant: `createSandboxed()`, refused without a
    sandbox), Office through Core's guarded extraction, text files capped at 4 MiB; previews only through
    `RasterImageDecoder` (pixels checked on a ping first, first frame) and `SvgRasterizer` (sanitised, rsvg-convert
    under prlimit), output WebP through `setOutputFormat()`.
  - Deadlock retry: only routes with an operation key; each try after a savepoint of the request's transaction. Feed
    events, index tasks and every job dispatch (scans, previews, text, index) are rows on the same connection
    (`DriveDoctrineConnection::bindToActiveScope()`), so a lost try's are rolled back with its savepoint; store
    deletes wait in `DriveAfterCommitService` and are discarded with the lost try; byte routes (raw bodies) are not
    retried. No double side effect found.
  - Code before schema: `DriveBlobDerivatives` and `DriveIndexTasks` are looked up with `to_regclass()` before every
    use; the trigram index only speeds up a predicate that runs without it (`ddd_fold` is installed by the schema
    step since before 3.4.0).
  - Routes: none new; `ServiceWiringTest` still counts 100, `DriveWorkingCopiesController::MAX_RESTORE_GRANTS` 1000.
  - Signatures: no protected or public service method changed; two controller actions gained an injected service
    argument (`DriveContentController::createDriveContentDelivery()`, `DriveServiceStatusController::getDriveServiceSettings()`):
    harmless for routing, but an application subclass overriding them would no longer be compatible (finding 2).
- **Findings (not blocking, for the next patch):**
  1. `DriveDocumentTextService::extractPdfText()` reads `pdftotext`'s whole output into memory
     (`file_get_contents()` of `text.txt`, no page or byte cap; `maxSourceBytes` caps only the PDF). A small PDF of
     compressed repeated text can expand far beyond the `drive_derive` worker's 768M: the worker dies, the job ends in
     `drive_failed` (`REPEATED_WORKER_DEATH`). Cap the read (or pass `-l`) like `MAX_TEXT_FILE_BYTES`.
  2. The two controller signatures above: fetch the new service inside the action instead, if hosts may subclass.
- **ddd-standards:** no own token or HMAC format, no secret per feature; the new values are `PLATFORM_*` platform values
  and secrets in env (`PLATFORM_CLOUDDRIVE_QDRANT_URL`, `…_QDRANT_API_KEY`, `…_EMBEDDER_URL`, `…_EMBEDDER_API_KEY`), every
  other knob a setting (`contentIndex`, `derivatives`, `clamd`).
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — description now names
  clamd "scan limit = largest file", picture previews, content search (Qdrant, embedder, `app:drive:index:*`) and the
  triggers "503 DATABASE_CONTENTION", "SCAN_TOO_LARGE", "inContent unsupported", "previews missing" (1,023 characters,
  YAML-validated); new rows "Malware scan, large files (3.5.0)", troubleshooting rows `SCAN_TOO_LARGE`, `inContent`
  unsupported, `isMeaningSearchAvailable` false, files not found by content, pictures without previews; Previews row
  (width, height, file cards) and Content search row (`inFolderId`, text sources, commands) completed. No new skill.
- References and READMEs updated: `references/code-map.md` (content index classes spelled out, the search wiring moved
  in from docs/operations.md, where a code list does not belong); docs/operations.md › Rollout / Upgrade › 3.5.0 (new,
  the nine rollout steps), › Content index (task wording, code list replaced by a pointer); CHANGELOG › Host / operator
  rewritten as one ordered part (rollout order 1–9, nothing to configure, callers, back to 3.4.0); README feature
  bullets (previews, large files, Office text) and upgrade summary (3.5.0); `docs/examples/kubernetes-multi-tenant.yaml`
  consumer comment (`drive_derive`, `drive_index`).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): "a change writes its
  task in its own transaction" (CHANGELOG, docs/operations.md) contradicted the code (the change's transaction) —
  corrected; the multi-tenant example's worker list lacked the two new queues. Nothing renamed or removed. The client
  (ddd-clouddrive 2.3.0) and the sandbox (3.3.0) name this server 3.5+ for preview fields and `locked:` lines;
  consistent.
- Version fields of the release: `composer.json` `version`, `docs/openapi.yaml` `info.version`, SKILL.md
  `metadata.version`, the image tags in `docs/examples/kubernetes-multi-tenant.yaml` (five `ddd-clouddrive-server:3.4.0`).
- Tests (this pass, PHP 8.4): unit 366 OK (8 skipped), kernel 31 OK (1 skipped: needs the database); integration on
  PostgreSQL 18 with S3 (SeaweedFS) and Qdrant: 361 tests, 359 green, 2 skipped, once the
  ddd-clouddrive client of main (after 2.3.0, with `isContentSearchAvailable` / `isMeaningSearchAvailable` on the
  search result) is installed; against the locked client 1.0.3 the two `ContentSearchTest` cases asserting those flags
  fail (the server sets them only when the client's result knows them). Through PgBouncer (transaction pooling, without
  Qdrant): 361 tests, 349 green, 12 skipped.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Four pictures uploaded into one folder at once, one answers 503 DATABASE_CONTENTION." →
    `ddd-module-clouddrive-server-specialist` (description "503 DATABASE_CONTENTION", troubleshooting side-by-side
    writes).
  - "Files over 25 MB are blocked SCAN_TOO_LARGE." → this skill (description "SCAN_TOO_LARGE", row "Malware scan, large
    files", docs/operations.md › Malware scan › Large files).
  - "Search with inContent says unsupported." / "How do I switch on content search with Qdrant?" → this skill
    (description "content search (Qdrant, embedder, app:drive:index:*)", "inContent unsupported"; troubleshooting row;
    docs/operations.md › Content index › Rollout).
  - "Pictures in the drive show no thumbnails after the update." → this skill ("previews missing", troubleshooting row
    "pictures show no preview").
  - The client side (preview URLs, passages in the screens) → `ddd-module-clouddrive-specialist` of ddd-clouddrive.
