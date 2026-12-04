# Knowledge check 0.3.1

Version: 0.3.1
Since: v0.3.0

## Changelog entries

- **Fixed: a commit (I10) failed as a whole (500) when one entry's content never arrived:** `DriveTransactionsService::runInTransaction()` sets a savepoint of its own inside an open transaction (`runInSavepoint()`, `SAVEPOINT_NAME_PREFIX`); a failed work rolls back to it, the request's transaction stays committable, the other entries are committed; the same for every other caller (completion, purge, reuse of a released blob, maintenance). — `references/code-map.md` › Services (`DriveTransactionsService`: `runInTransaction()`, `runInSavepoint()`, `SAVEPOINT_NAME_PREFIX`, `runInCurrentOrNewTransaction()`); `docs/api.md` › I10 row; SKILL.md › Troubleshooting (I10 answers 500 as a whole)
- **Fixed: the byte routes F4, I16 and I17 read their body as JSON** without `application/octet-stream`: `DriveUploadPartBytesRequestDto` carries `#[RawRequestBody]`, I16 and I17 take the new `DriveStagedBlobBytesRequestDto` (`#[RawRequestBody]`); I18 and I19 keep `DriveStagedBlobRequestDto`. Needs `mgamadeus/ddd` `^3.54.0`. — `docs/api.md` › F4, I16 / I17 rows; `docs/openapi.yaml` (F4, I16, I17 descriptions: the body is never read as JSON); SKILL.md › Troubleshooting (F4, I16 or I17 answers 403 `TOKEN_*`), Installation "As a module" (Core 3.54.0); README › Requirements (Core 3.54.0); `docs/operations.md` › Image and lock (Core at least 3.54.0)
- **Docs: operations › Upgrade names both indexes 0.3.0 creates on `DriveFileVersions` and how to go back to an older image.** — `docs/operations.md` › Rollout / Upgrade ("Going back to an older image"); SKILL.md › Operation (Upgrade)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `runInSavepoint` | src/Domain/CloudDrive/Services/Server/DriveTransactionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `SAVEPOINT_NAME_PREFIX` | src/Domain/CloudDrive/Services/Server/DriveTransactionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveStagedBlobBytesRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveStagedBlobBytesRequestDto.php | docs/api.md (I16 / I17), .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md (Troubleshooting) |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — description unchanged (1022 characters, at the limit); the two fixes are failure modes of older releases, reached through the existing triggers "deploying or upgrading it" and the route and token reason codes (`TOKEN_*`). Body: Installation "As a module" pulls Core 3.54.0; Operation › Upgrade names the second 0.3.0 index `(trashedAt)` and how to go back to an older image; two Troubleshooting rows (I10 answers 500 as a whole; F4 / I16 / I17 answer 403 `TOKEN_*` or store a wrong part number for a JSON file).
- References and READMEs updated: `references/code-map.md` (`DriveTransactionsService` names `runInTransaction()`, `runInSavepoint()`, `SAVEPOINT_NAME_PREFIX`, `runInCurrentOrNewTransaction()` and what the savepoint means for I10); `docs/api.md` (I10 row: each entry in a savepoint; F4, I16 / I17 rows were already updated with the change); `docs/openapi.yaml` (F4, I16, I17 descriptions: the body is never read as JSON; the file parses); `docs/operations.md` (Image and lock: Core at least 3.54.0); README (Requirements: Core 3.54.0).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the Core floor 3.53.2 in README › Requirements, SKILL.md › Installation and `docs/operations.md` › Image and lock is 3.54.0 (`composer.json` requires `^3.54.0`); the remaining mentions of 3.53.2 (SKILL.md Troubleshooting HTMLPurifier row, README) name what 3.53.2 fixed and stay. No symbol was renamed or removed.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "A sandbox commit of several files answers 500 when one of the staged files was never uploaded — why does the whole commit fail instead of only that file?" → `ddd-module-clouddrive-server-specialist` (Troubleshooting I10 answers 500; `references/code-map.md` › `DriveTransactionsService`); `docs/api.md` › I10.
  2. "Uploading a `.json` file through the working-copy byte route answers 403 `TOKEN_INVALID`, other files work" → same skill (Troubleshooting F4 / I16 / I17); `docs/api.md` › I16 / I17.
  3. "Can we roll the drive service back from 0.3.x to 0.2.1, and do we run the old image's schema apply?" → same skill (Operation › Upgrade); `docs/operations.md` › Rollout / Upgrade, "Going back to an older image".
