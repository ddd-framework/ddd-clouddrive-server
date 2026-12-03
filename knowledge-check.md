# Knowledge check 0.2.0

Version: 0.2.0
Since: v0.1.1

## Changelog entries

- **Lists (C1, C3):** `orderBy` also `updated`, `kind`, `extension`, `status`, `uploader` (with the client's `uploaderOrder`); `name` sorts naturally, case and accents ignored (ICU collation `drive_natural`); folders first, the id last, so offset pages never repeat or skip; the plain listing's keyset cursor carries the id. `families` (several, CODE split from TEXT, AUDIO, OTHER; `family` stays), `updatedFrom` / `updatedTo`, `uploadedBy`; the SQL family filter follows `DriveFileFamily::findFamily()` (json, xml, yaml are CODE now, no longer TEXT; the search kind `TEXT` takes TEXT and CODE). New C19 `GET /spaces/{id}/familyCounts` (files per family under the other filters, for a type filter). New C18 `GET /spaces/{id}/uploaders`. Index `DriveNodes (driveSpaceId, createdByPrincipalKey)`; collation and index by `app:drive:schema:apply` (additive). **Upgrade: run `app:drive:schema:apply` with the new image before its deployments switch** (`--dryRun` first; `docs/operations.md` › Rollout / Upgrade); without the collation every list answers 500. — `docs/api.md` › 4.8 List filters and orders, 4.5 Paging (cursors, `approximateTotalCount`), C1, C3, C18, C19 rows; `docs/openapi.yaml` (C18, C19, list parameters); `docs/operations.md` › Rollout / Upgrade (new), Database (`drive_natural`, the index), Commands; README › Running the image (upgrade order); AGENTS.md › Rules that bite (schema before code); SKILL.md › Installation step 4, Operation (Upgrade, Lists), Troubleshooting (lists answer 500); `references/code-map.md` › `DriveNodesController`, `DriveNodesService`, Lists and copies (`DriveNodeListQuery`, `DriveFileFamily`, `DriveFamilyCount(s)`, `DriveUploader(s)`), DQL functions (`DriveDqlFunctions`, `DriveNaturalOrder`, `DriveFileExtension`), `DriveListFiltersDtoTrait`
- **ZIP downloads:** E5 `POST /spaces/{id}/archives`, E6 `POST /archives/{id}/deliveries`, E7 `GET /drive-content/archives?token=`, K18 `POST /system/spaces/{id}/archives` (SYSTEM, a connected drive's blobs with the host's paths). Folders with their subtree, released files only (the rest listed in `_not-included.txt`), collisions as `name (2).ext`, Unicode names in NFC, streamed from the store without a local copy, stored with an exact `Content-Length`. Limits `archives` (env `CLOUDDRIVE_ARCHIVE_MAX_FILES`, `CLOUDDRIVE_ARCHIVE_MAX_BYTES`); new table `DriveArchives`, expired rows deleted by `app:drive:maintain`. Requires `maennchen/zipstream-php` ^3.1 and `guzzlehttp/psr7` ^2.6. — `docs/api.md` › E5–E7, K18 rows, 4.9 ZIP downloads; `docs/openapi.yaml`; `docs/operations.md` › Environment (`CLOUDDRIVE_ARCHIVE_MAX_FILES`, `CLOUDDRIVE_ARCHIVE_MAX_BYTES`), Database (table `DriveArchives`), Commands (`app:drive:maintain` deletes expired rows), Limits (`archives`); SKILL.md › Installation step 2, Operation (ZIP downloads, Maintenance), Troubleshooting (`ARCHIVE_LIMIT_EXCEEDED`, `ARCHIVE_EMPTY`, E7 404); `references/code-map.md` › `DriveArchivesController`, `DriveArchivesService`, ZIP downloads and ZIP plumbing (`DriveArchivePaths`, `DriveArchiveZipWriter`, `DriveArchiveObjectChunkReader`, `DriveArchiveNodeFiles`, `DriveArchiveStreamEntries`, `DriveArchiveEntries`), `DriveArchiveToken`, Exceptions
- **Copy (G6):** `POST /spaces/{id}/nodes/copy` (`DriveNodeCopiesService`): files and folders (with their subtree) into a folder of the same or another space; read right on the source, write right on the target; only released files, the rest left out with a reason code; one result per node asked for (`DriveNodeCopyResult`), what was left out inside copied folders; a taken name gets the host's copy name (`%name% (copy)`, `%name% (copy 2)`). In the same space the copy shares the released blob (no store copy, no scan, no quota); into another space a store copy within the target's quota, scanned there. No DDL. The family counts answer their totals beside `items` only (the set no longer carries `fileCount` / `folderCount`). 96 routes. — `docs/api.md` › G6 row and the `reasonCode` table; `docs/openapi.yaml`; SKILL.md › Operation (Copy and bulk); `references/code-map.md` › `DriveBulkAndTransfersController`, Services (`DriveNodeCopiesService`, new row), Lists and copies (`DriveNodeCopyResult`, `DriveNodeCopyItem(s)`, `DriveNodeCopySkip(s)`, `DriveNodeCopyNameTemplates`)
- **Lists (C1, C19): `recursive` with `folderNodeId` is the folder's subtree** (every node below it, the folder itself not listed), as C18 already did; without `folderNodeId` still the whole space. Before, `folderNodeId` was ignored with `recursive` (whole space). A recursive subtree has no approximate total (`approximateTotalCount` null). No DDL. — `docs/api.md` › C1 row (subtree), 4.5 Paging (`approximateTotalCount` null for a subtree, added in this pass); `docs/openapi.yaml` (`approximateTotalCount` description, added in this pass); SKILL.md › Operation (Lists)
- **System nodes (C1, C2, C18, C19, E5):** `includeSystem=false` hides system nodes (`work/`) for every caller, also with MANAGE and in recursive lists and subtrees; not given, a caller with MANAGE still sees them, others do not (`DriveServiceController::resolveIncludeSystem()`). Before, MANAGE always showed them. No DDL. — `docs/api.md` › C1 row (`includeSystem`, also C2, C18, C19, E5), 4.9; SKILL.md › Operation (Lists), Troubleshooting (`work/` folders appear or vanish)
- **Bulk skips with a code (G1–G6, K7, transfers and their preview):** every `skipped` entry carries `reasonCode` beside `reason`: `NOT_FOUND`, `TRASHED`, `NOT_TRASHED`, `TRASHED_WITH_FOLDER`, `INTO_ITSELF`, `NAME_TAKEN`, `ROOT_FOLDER`, `LOCKED`, `HOLDS_LIVE_NODE`, `NOT_RELEASED`, `BLOCKED`, `CONTENT_MISSING`, `QUOTA_EXCEEDED`, `TOO_LARGE`, `TYPE_POLICY`, `TOO_MANY`, `INVALID` (`DriveNodeBulkSkipWithCode`; the copy codes of G6 are the same). A transfer result stored before keeps its skips with `INVALID`. No DDL. — `docs/api.md` › G rows and the `reasonCode` table below them; `docs/openapi.yaml` (`reasonCode` of `skipped[]`); SKILL.md › Operation (Copy and bulk); `references/code-map.md` › Lists and copies (`DriveNodeBulkSkipWithCode`, `DriveNodeSkipReason`), Exceptions (skips are no exception)
- **Fix (G6, transfers):** a file whose content was never released because the scan found malware or the type rules refused it (`currentVersionId` empty, the latest version BLOCKED) is skipped as `BLOCKED`, no longer `NOT_RELEASED`; `NOT_RELEASED` stays for an upload or a scan still running. — `docs/api.md` › `reasonCode` table (`NOT_RELEASED` vs `BLOCKED`); SKILL.md › Troubleshooting (a skip says `NOT_RELEASED` / `BLOCKED`)
- **API:** 96 routes (C18, C19, E5–E7, G6, K18 added). — README (96 routes), AGENTS.md › Map (96 routes), `docs/api.md` › Summary (96 routes in 12 groups, group counts add up), `docs/openapi.yaml` `info.description` (corrected in this pass from 95 routes / 97 operations to 96 / 98; checked: 98 operations in `paths`)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DBDriveArchive` | src/Domain/CloudDrive/Repo/DB/Server/Archives/DBDriveArchive.php | left out: DB* |
| `DBDriveArchiveModel` | src/Domain/CloudDrive/Repo/DB/Server/Archives/DBDriveArchiveModel.php | left out: DB*Model |
| `DBDriveArchives` | src/Domain/CloudDrive/Repo/DB/Server/Archives/DBDriveArchives.php | left out: DB* |
| `DriveArchive` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchive.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveBlobEntries` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchiveBlobEntries.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveBlobEntry` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchiveBlobEntry.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveCreateRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveArchiveCreateRequestDto.php | docs/api.md |
| `DriveArchiveEntries` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchiveEntries.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveEntry` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchiveEntry.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveNodeFile` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchiveNodeFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveNodeFiles` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchiveNodeFiles.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveObjectChunkReader` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchiveObjectChunkReader.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchivePaths` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchivePaths.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveArchiveRequestDto.php | docs/api.md |
| `DriveArchiveResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveArchiveResponseDto.php | docs/api.md |
| `DriveArchiveSettings` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchiveSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveSkippedItem` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchiveSkippedItem.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveSkippedItems` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchiveSkippedItems.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveStreamEntries` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchiveStreamEntries.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveStreamEntry` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchiveStreamEntry.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveSummary` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchiveSummary.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveToken` | src/Domain/CloudDrive/Entities/Server/Tokens/DriveArchiveToken.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchiveZipWriter` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchiveZipWriter.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchives` | src/Domain/CloudDrive/Entities/Server/Archives/DriveArchives.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveArchivesController` | src/Presentation/Api/Server/CloudDrive/DriveArchivesController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveArchivesService` | src/Domain/CloudDrive/Services/Server/DriveArchivesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobArchiveCreateRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveBlobArchiveCreateRequestDto.php | docs/api.md |
| `DriveDqlFunctions` | src/Domain/CloudDrive/Repo/DB/Server/Query/DriveDqlFunctions.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFamilyCount` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveFamilyCount.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFamilyCounts` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveFamilyCounts.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFamilyCountsGetResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveFamilyCountsGetResponseDto.php | docs/api.md |
| `DriveFileExtension` | src/Domain/CloudDrive/Repo/DB/Server/Query/DriveFileExtension.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFileFamily` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveFileFamily.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveListChildrenGetRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveListChildrenGetRequestDto.php | docs/api.md |
| `DriveListFiltersDtoTrait` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveListFiltersDtoTrait.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveListSearchGetRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveListSearchGetRequestDto.php | docs/api.md |
| `DriveNaturalOrder` | src/Domain/CloudDrive/Repo/DB/Server/Query/DriveNaturalOrder.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeBulkSkipWithCode` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeBulkSkipWithCode.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeCopiesService` | src/Domain/CloudDrive/Services/Server/DriveNodeCopiesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveNodeCopyItem` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeCopyItem.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeCopyItems` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeCopyItems.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeCopyNameTemplates` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeCopyNameTemplates.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeCopyResult` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeCopyResult.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeCopySkip` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeCopySkip.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeCopySkips` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeCopySkips.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodeSkipReason` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeSkipReason.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodesCopyRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveNodesCopyRequestDto.php | docs/api.md |
| `DriveNodesCopyResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveNodesCopyResponseDto.php | docs/api.md |
| `DriveUploader` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveUploader.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveUploaders` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveUploaders.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveUploadersGetRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveUploadersGetRequestDto.php | docs/api.md |
| `DriveUploadersGetResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveUploadersGetResponseDto.php | docs/api.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change. Read `git diff v0.1.1..HEAD` (05b2a44) against README,
  AGENTS.md, CHANGELOG.md, `docs/api.md`, `docs/openapi.yaml`, `docs/operations.md`, the skill and its code map;
  claims checked against the code (`DriveSchemaApply::buildEnsureStatements()`, `DriveNaturalOrder`,
  `DriveNodesService::applyListOrder()` / `findApproximateTotalCount()`, `DriveServiceController::resolveIncludeSystem()`,
  `DriveArchiveSettings` env names, `DriveReasonCodes`, `DriveMaintenanceService`, `config/app/CloudDrive/Server/settings.php`).
  `ddd-knowledge-check check`: 52 new symbols, 49 named, 3 left out with a reason (`DB*`); 0 consistency findings.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — description rewritten
  (1017 chars, no `#`, double-quoted): adds "app:drive:schema:apply before every rollout (collation drive_natural)",
  "list sort and filters", "ZIP downloads (archives limits)", "node copy G6", "bulk skip reasonCode" and the triggers
  "every list answers 500 after a rollout", "a 400 ARCHIVE_LIMIT_EXCEEDED"; dropped to stay within 1024: the image's
  parts, the worker names, X-App-Release, graceful stop, NORMAL/READ_ONLY, "choosing a bucket", "byte routes" (all
  still in the body). Body: Installation steps 2 and 4 (binding upgrade order), Operation rows Upgrade, Lists, ZIP
  downloads, Copy and bulk, Maintenance; six Troubleshooting rows.
- References and READMEs updated: `docs/operations.md` › new section Rollout / Upgrade (binding order: new image,
  `schema:apply --dryRun`, apply, then the deployments; 500 on every list otherwise, stated neutrally), Environment
  (archive env vars), Roles (schema job), Database (0.2.0 tables), Commands (`schema:apply`, `maintain`); README ›
  Running the image (dry run first) and the upgrade paragraph, the route bullet; AGENTS.md › Map (services), Rules
  that bite (schema before code, archive plumbing); `docs/api.md` › 4.5 (`approximateTotalCount`); `docs/openapi.yaml`
  (route and operation count, `approximateTotalCount`); `references/code-map.md` (`DriveNodeCopiesService` row,
  `DriveNodeListQuery`, expired archives in maintenance, archive reason codes, skip codes); CHANGELOG upgrade line
  points to Rollout / Upgrade.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): `docs/openapi.yaml`
  said 95 routes / 97 operations (now 96 / 98). The doc comment of `DriveNodeCopiesService` named an internal board
  item: removed. No text still names 89 routes, the old DTO names `DriveChildrenGetRequestDto` /
  `DriveSearchGetRequestDto`, or json/xml/yaml as TEXT. The client package's docs (host side) are outside this
  repository.
- Findings: fixed in this pass as listed above. Public-repo scan (`git grep` for application, environment and person
  names, local paths, board ids): clean apart from the composer author field.
- Open points: `docs/openapi.yaml` lists E7 for GET only while `docs/api.md` says `GET`/`HEAD` (the Symfony GET route
  answers HEAD like E4); `info.version` of `docs/openapi.yaml` and the skill's `metadata.version` still read 0.1.0
  (version fields, left to the release). `DriveNodeListQuery` notes fields still pending in the client.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "After we rolled out the new drive image every file list answers 500 and the log says collation drive_natural does
     not exist — what now, and how do we upgrade next time?" → `ddd-module-clouddrive-server-specialist` ("every list
     answers 500 after a rollout", "app:drive:schema:apply before every rollout"); SKILL › Troubleshooting, Installation
     step 4; `docs/operations.md` › Rollout / Upgrade.
  2. "A ZIP download of a folder answers 400 ARCHIVE_LIMIT_EXCEEDED — which limit, and how do we raise it?" → same skill
     ("ZIP downloads (archives limits)", "a 400 ARCHIVE_LIMIT_EXCEEDED"); SKILL › Troubleshooting, Operation (ZIP
     downloads); `docs/operations.md` › Environment and Limits.
