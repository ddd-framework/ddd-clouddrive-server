# Knowledge check 0.4.0

Version: 0.4.0
Since: v0.3.2

## Changelog entries

- **Added: file origins on list items, and an `origin` filter.** File items of C1, C3, C4, C5, C7 carry `origin` / `currentVersionOrigin`, C20 file entries too; C1 / C3 take `origin` (comma list of UPLOAD, AGENT, COPY, IMPORT, MIGRATED, 400 otherwise; recursive: files only; no `approximateTotalCount`); L2 `originFilterEnabled`. No schema change. — `docs/api.md` › 4.8 (`origin` row), 4.11 (origins and their writers), C20 row, Entities table (`DriveNodeListItem`, `DriveTrashEntry`), L2 row; `docs/openapi.yaml` (`origin` parameter of C1 / C3 / C19, `DriveNodeListItem`, `DriveTrashEntry`, settings); SKILL.md task rows "Lists", "Origins", troubleshooting "Unknown origin"; `references/code-map.md` (`DriveNodeListItem`, `DriveNodeListQuery` `origins` / `ORIGINS`, `DriveTrashEntry`, `DriveTrashAcrossSpacesService::withFileOrigins()`)
- **Added: emptying the trash without MANAGE.** A scope grant's `canEmptyTrash` beside WRITE gives EMPTY_TRASH (G4, G5, D9; C20 `canEmpty` / `canPurge`; B2 / B4 `canEmptyTrash`); not a bool → 401 `CONTEXT_INVALID`; L2 `emptyTrashGrantEnabled`. — `docs/api.md` › 1.3 (`scopeGrants`, provider), 4.4, 4.12, G4 / G5 / D9 rows; `docs/openapi.yaml` (G4, G5, D9 descriptions, `DriveSpaceListItem.canEmptyTrash`, trash area and entry); SKILL.md task row "Trash", troubleshooting "a writer may not empty the trash"; `references/code-map.md` (`DriveCallClaims` `RIGHT_EMPTY_TRASH`, `DriveScopeGrant` `canEmptyTrash`, `DriveSpaceListItem`)
- **Fixed: copies were written as UPLOAD.** G6 COPY, F7 COPY unless the caller names one; `writeFileContent()` passes its origin. — `docs/api.md` › 4.11 table, F7 and G6 rows; SKILL.md task row "Origins"
- **Changed: a caller's origin is checked** (F5 / F7 `fileWrite.origin`, I10 `origin`; 400 otherwise). — `docs/api.md` › F5, I10 rows, 4.11; SKILL.md task row "Origins" (`DriveFileWriteFields::requireKnownOrigin()`), troubleshooting "Unknown origin"
- **Added: a file card names its folder and a picture's AI mark** (`POST /cards`, `DriveServerFileCard`: `parentNodeId`, `aiImageKind`). — `docs/api.md` › C16 row, Entities table (`DriveServerFileCard`); `docs/openapi.yaml` (`DriveFileCard`); `references/code-map.md` (area "Content")
- **Added: picture facts** (`imageWidth`, `imageHeight`, `aiImageKind` on blobs and nodes, measured at the ingest; list items carry `aiImageKind`; needs Core `^3.58.0`). — `docs/api.md` › 4.10, Entities table (`DriveNode`, `DriveBlob`, `DriveNodeListItem`); `docs/openapi.yaml` (`DriveNode`, `DriveBlob`, `DriveNodeListItem`); SKILL.md task row "Picture facts", troubleshooting rows (null facts; failures before the apply); `references/code-map.md` (`DriveBlobsService::measurePictureOfFile()`, `PICTURE_AI_MARK_MAX_BYTES`, `PICTURE_FACT_COLUMNS`; `DriveVersionsService`); README "Requirements" (Core 3.58.0); `docs/operations.md` › Image and lock (Core 3.58.0)
- **Upgrade (additive DDL): `app:drive:schema:apply --dryRun`, then `app:drive:schema:apply`, with the new image before the deployments switch** (six nullable columns, no index; nothing else on deploy; back to 0.3.2 leaves the columns). — README "Upgrade order"; `docs/operations.md` › Upgrade and the 0.4.0 columns; SKILL.md task row "Upgrade", troubleshooting "uploads, ingest and file writes fail right after a rollout"

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveServerFileCard` | src/Domain/CloudDrive/Entities/Server/Content/DriveServerFileCard.php | docs/api.md (Entities table), .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md (area "Content") |
| `DriveSpaceListItem` (server) | src/Domain/CloudDrive/Entities/Server/Spaces/DriveSpaceListItem.php | docs/api.md (Entities table, 4.12), references/code-map.md ("Spaces and settings") |
| `DriveTrashEntry` (server) | src/Domain/CloudDrive/Entities/Server/Trash/DriveTrashEntry.php | docs/api.md (Entities table, C20), references/code-map.md ("Trash over every space") |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — description names file origins, picture facts and the canEmptyTrash grant, triggers "an unknown origin" and "a writer may not empty the trash" (1013 characters); task rows "Upgrade" (0.4.0 columns), "Lists", "Trash", "Origins", "Picture facts"; troubleshooting rows for the grant, an unknown origin, null picture facts and failures before the apply; Core floor in the module install line raised to 3.58.0.
- References and READMEs updated: `references/code-map.md` gains the area "Content" (`DriveServerFileCard`); `docs/api.md` Entities table names `DriveServerFileCard`; README "Requirements" (Core 3.58.0) and "Upgrade order" (the 0.4.0 columns); `docs/operations.md` › Image and lock (Core 3.58.0). `docs/openapi.yaml` came with the change (checked: origin parameter, card fields, `canEmptyTrash`, L2 flags).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): "the release after 0.3.2" in `docs/operations.md` (twice) and SKILL.md (upgrade row, troubleshooting row) now says 0.4.0; README, operations and SKILL.md named Core 3.54.0 as the floor while `composer.json` requires `^3.58.0` — raised. No symbol renamed or removed. The client package's docs name clouddrive-server 0.4.0 for these fields.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "After the drive rollout every upload fails and the log says `imageWidth` does not exist — what did we miss?" → `ddd-module-clouddrive-server-specialist` (Upgrade row: `app:drive:schema:apply` before the deployments).
  2. "Writers should empty the trash of their team's drive without being managers — how does the service allow it?" → `ddd-module-clouddrive-server-specialist` (`docs/api.md` › 4.12, `canEmptyTrash`); host side `ddd-module-clouddrive-specialist`.
  3. "The Files list should show only what the agent wrote — which filter does the drive service take?" → `ddd-module-clouddrive-server-specialist` (`docs/api.md` › 4.8 `origin`, 4.11).
