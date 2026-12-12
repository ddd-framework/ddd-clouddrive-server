# Knowledge check 3.0.1

Version: 3.0.1
Since: v3.0.0

## Changelog entries

- fix(content): E1 (and the rendition and card checks behind it) for a file never released no longer answers "waits for its scan" when its only version was blocked; the 404 names the outcome from the newest version's blob, never the scanner's words; the C16 card `state` comes from the blob state (a file refused by the type rules is `blocked`, was `pending scan`); the transfer skip `NOT_RELEASED` no longer says "or the scan blocked it". — `docs/api.md` E1 row (the 404 reasons) and `DriveServerFileCard` (C16) row (card states); code-map › `DriveContentGrantsService` (`buildUnreadableBlobReason()`, `findFileCardStateOfUnreadableBlob()`, `CARD_STATE_*`). No host step; a host test that pinned the old text for a blocked file changes with it.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveContentGrantsService::CARD_STATE_BLOCKED` | src/Domain/CloudDrive/Services/Server/DriveContentGrantsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentGrantsService::CARD_STATE_PENDING_SCAN` | src/Domain/CloudDrive/Services/Server/DriveContentGrantsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentGrantsService::CARD_STATE_WRITTEN_BY_THIRD_PARTY` | src/Domain/CloudDrive/Services/Server/DriveContentGrantsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentGrantsService::buildUnreadableBlobReason()` | src/Domain/CloudDrive/Services/Server/DriveContentGrantsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentGrantsService::findFileCardStateOfUnreadableBlob()` | src/Domain/CloudDrive/Services/Server/DriveContentGrantsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass

- Checked by: the maintainer session, which did not build the change (built by a separate agent session from a host's report).
- Checked against code: the reason texts of `buildUnreadableBlobReason()` equal the E1 row; the card states equal the C16 row and the client's documented states (`pending scan`, `blocked`, `written by a third party`; no new state, the client would mint links for it); a pending first version still answers "waits for its scan".
- Standards (`ddd-standards`): nothing in the diff touches tokens, settings or secrets.
- Stale knowledge: none left; the transfer skip wording is corrected in code, docs did not quote it.

## Trigger questions

| Question | Skill picked |
|---|---|
| A host shows "waits for its scan" for an infected file: which reason does the content grant answer? | ddd-module-clouddrive-server-specialist (code-map › DriveContentGrantsService, docs/api.md E1) |
| Which card state does a file refused by the type rules get? | ddd-module-clouddrive-server-specialist (docs/api.md C16) |
