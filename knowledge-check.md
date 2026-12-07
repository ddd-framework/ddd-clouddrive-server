# Knowledge check 0.5.3

Version: 0.5.3
Since: v0.5.2

## Changelog entries

- **Fixed: names with text-direction and invisible characters are refused (`NAME_UNSAFE_CHARACTERS`).** — `docs/api.md` 4.14 "Node names", the C8, C10, C17 rows, the G skip-code table and 4.6 Limits, 4.9 (ZIP paths); `docs/openapi.yaml` (`Error.reasonCode`, the skip and copy `reasonCode` enums); SKILL.md description trigger, task row "Node names" and troubleshooting row "… answer 400 `NAME_UNSAFE_CHARACTERS`"; `references/code-map.md` (`DriveNodesService::requireNameWithoutUnsafeCharacters()`, `DriveVersionsService::writeFile(…, $isNameCarriedOver)`, `DriveArchivesService::sanitizeName()`, the server's `DriveNode` row)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNode.php | docs/api.md 4.14; SKILL.md task row "Node names"; references/code-map.md (`Nodes\` row); CHANGELOG |
| `DriveNode::findUnsafeNameCharactersReason()` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNode.php | references/code-map.md (`Nodes\` row); CHANGELOG |
| `DriveNode::escapeUnsafeNameCharacters()` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNode.php | references/code-map.md (`Nodes\` row); CHANGELOG |
| `DriveNodesService::requireNameWithoutUnsafeCharacters()` | src/Domain/CloudDrive/Services/Server/DriveNodesService.php | SKILL.md task row "Node names"; references/code-map.md (services, `DriveNodesService`); CHANGELOG |
| `DriveReasonCodes::NAME_UNSAFE_CHARACTERS` | src/Modules/CloudDriveServer/Exceptions/DriveReasonCodes.php | docs/api.md 4.14 and the C8, C10, C17 rows; docs/openapi.yaml; CHANGELOG |
| `DriveNodeBulkSkipWithCode::REASON_NAME_UNSAFE_CHARACTERS` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeBulkSkipWithCode.php | docs/api.md › G skip codes; docs/openapi.yaml; CHANGELOG |
| `DriveNodeCopyResult::REASON_NAME_UNSAFE_CHARACTERS` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeCopyResult.php | docs/api.md › G skip codes, 4.14; docs/openapi.yaml; CHANGELOG |

## Knowledge pass (a fresh session, not the one that built the change)

Pending: to be filled in by a session that did not build the change, before the tag.

- Skills new or updated, their `description` triggers: pending
- References and READMEs updated: pending
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): pending
- Review: pending
- Tests (builder's run, for the pass to repeat): unit 139 OK (31 of them `DriveNodeNameCharactersTest`); kernel and integration on a throwaway PostgreSQL, whole suite 318 tests OK (1 skipped: the S3 store probe), `NodeNameCharactersTest` and `DriveNodeNameCharactersTest` included.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "A rename answers 400 `NAME_UNSAFE_CHARACTERS`" → `ddd-module-clouddrive-server-specialist` (troubleshooting row; `docs/api.md` 4.14).
  2. "Old files whose names hold a right-to-left override: can they still be moved and downloaded?" → `ddd-module-clouddrive-server-specialist` (task row "Node names": stored names keep working).
