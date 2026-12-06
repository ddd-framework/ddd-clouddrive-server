# Knowledge check 0.3.2

Version: 0.3.2
Since: v0.3.1

## Changelog entries

- **Added: K5 (`POST /system/spaces/query`) takes `scopeKeys` (B4 answers 400 for it):** the spaces that carry one of these scope keys (≤ 5000; a whole key, no `:*` prefix; case and accents ignored by the `ddd_ci_ai` collation of the column), so a host whose own anchor row is gone still finds the space of a scope and erases it (K8), trimmed; SYSTEM only, so a USER never learns which scope keys a space carries. No schema change. — `docs/api.md` › B4 and K5 rows, 1.4 (B4 answers 400 for `scopeKeys`); `docs/openapi.yaml` › `DriveSpacesQueryRequestDto` (`scopeKeys`); `references/code-map.md` › `DriveSpacesController` (`findSpacesOfQuery()` answers K5 too); client side: `mgamadeus/ddd-clouddrive` 0.12.5 `DriveSpacesService::findSpacesByScopeKeys()`

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveSpacesQueryRequestDto::$scopeKeys` (property, no new class or method) | src/Presentation/Api/Server/CloudDrive/Dtos/DriveSpacesQueryRequestDto.php | docs/api.md (B4, K5), docs/openapi.yaml (`DriveSpacesQueryRequestDto`), .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — description unchanged (1022 characters, at the limit); a new filter of an existing route is reached through the route documentation the skill sends to first (`docs/api.md`, twin `docs/openapi.yaml`). Body unchanged; `references/code-map.md` names `findSpacesOfQuery()` and that K5 shares it.
- References and READMEs updated: `docs/api.md` (B4 row: whole key, case and accents ignored, no scope keys in the answer; 1.4: B4 answers 400 for `scopeKeys`; K5 row came with the change); `docs/openapi.yaml` (`DriveSpacesQueryRequestDto` gains `scopeKeys` and its description names scope keys; the file parses — it was missing from the change, against `AGENTS.md` "a route changes docs/api.md and docs/openapi.yaml in the same change"); `references/code-map.md`. README and `docs/operations.md` carry no route filter (checked).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): "exact" scope keys in the changelog, `docs/api.md` and the DTO docblock read as byte-exact, while the column's collation `ddd_ci_ai` ignores case and accents (checked on the test database) — the changelog and the docs now say "whole key, no `:*` prefix, case and accents ignored"; the DTO docblock and the K5 docblock now name scope keys; scope keys on B4 were made SYSTEM only and are trimmed before the tag. "A `scopeKeys` field in a USER request body is dropped" (1.4) is qualified for B4. The client package's references named clouddrive-server 0.4.0 for this filter; corrected to 0.3.2 there. No symbol was renamed or removed.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "A location was deleted in the host and its drive row is gone — how does the host find the drive space that carries `agentDrive:location:42` to erase it?" → `ddd-module-clouddrive-server-specialist` (`docs/api.md` › K5 `scopeKeys`, then K8); client side `ddd-module-clouddrive-specialist` (`findSpacesByScopeKeys()`).
  2. "Our client's space query by scope keys answers 400 'Name driveSpaceIds, spaceKeys or spaceKind.'" → same skill (`docs/api.md` › B4 / K5: the service is older than 0.3.2).
