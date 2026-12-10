# Knowledge check 1.0.2

Version: 1.0.2
Since: v1.0.1

## Changelog entries

- **fix(working copies): the change feed's cursor (I11, I13) is the space's `spaceSeq`, never a change event id; a
  stored cursor beyond the sequence is repaired on read** — `docs/api.md` I11, I13 rows and the `DriveWorkingCopy`
  row; `ddd-module-clouddrive-server-specialist` › SKILL.md troubleshooting row (`drive pull` answers `already up to
  date`), `references/code-map.md` (`DriveChangesService`, `DriveWorkingCopiesService`).
- **fix(working copies): under a READ_ONLY credential the repair stays in the answer and writes nothing** — `docs/api.md`
  I13 row; SKILL.md troubleshooting row.

## New symbols

- `DriveChangesService::findSpaceSeqOfCursor()` — code-map (`DriveChangesService`), CHANGELOG.
- `DriveWorkingCopiesService::repairCursorBeyondSpaceSequence()` — code-map (`DriveWorkingCopiesService`), SKILL.md
  troubleshooting row, CHANGELOG.

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v1.0.1..HEAD` and `## Unreleased`.

- **Verification in code:**
  - Mapping: `findSpaceSeqOfCursor()` keeps a cursor `<=` the space's `changeSeq` (so a cursor equal to it stays) and
    maps one beyond it to `COALESCE(MAX(spaceSeq), 0)` of the space's events with `id <=` the cursor; a space without
    events gives 0. Within one space ids and `spaceSeq` rise together (the sequence update locks the space row before
    the event row is inserted, `DriveChangesService::storeSequencedEventInTransaction()`), so the result is the
    `spaceSeq` of exactly the event the old cursor named. Covered by `WorkingCopyChangeCursorTest` (4 cases).
  - Writes: GET routes run without a transaction (autocommit; only `operationKey` routes open the request transaction,
    read-write), and the service has one connection, no read replica. Under a READ_ONLY credential the repair wrote
    the working copy row on a GET; fixed in this release (answer only, nothing stored), with a test.
  - Concurrency: two reads repairing one row compute and store the same value. A read that loaded the legacy row
    before a concurrent acknowledgement committed can overwrite that acknowledgement with the repaired, smaller value
    (only once, only for a legacy row). The acknowledgement itself never moves the cursor back
    (`acknowledgeChanges()` returns on `toCursor <= changeCursor`). A cursor set back only replays changes: the sandbox
    keeps its own cursor with `max()` (`SandboxDriveWorkspaceStoreService::buildAcknowledgedCursor()`, runner
    `pullLocked()`), and the runner skips a change whose `versionId` and `sha256` equal its entry and a delete of an
    unknown path; the feed carries the nodes' current facts. Duplicates are harmless.
  - Legacy data: no schema change; a stuck row is repaired at its next read or acknowledgement; an old client that
    still sends the event id as `after` gets it mapped. Limit: a stored event id the space's sequence has since caught
    up with is indistinguishable from a `spaceSeq` and stays; the next claim (base map plus acknowledgement of the
    space's `changeSeq`) brings the full state. Documented in the SKILL.md row.
  - Databases: PostgreSQL only (README › requirements); no MariaDB path to check.
- **Gates:** unit 147 tests green; kernel 28 green (1 skipped); integration 155 green (1 skipped) on the suite's
  PostgreSQL 18; `ddd-knowledge-check release --since v1.0.1` green with the version set to 1.0.2 for the run.
- **Skills new or updated, their `description` triggers:** no new skill; SKILL.md troubleshooting row and code-map rows
  updated. The description already routes working copies and the change feed.
- **References and READMEs updated:** `docs/api.md` (I11, I13, `DriveWorkingCopy`), CHANGELOG.
- **Stale knowledge removed:** none found; the client (ddd-clouddrive) and the sandbox docs do not describe the cursor
  as an event id.
- **ddd-standards:** not touched.
- **Trigger questions:**
  - "The sandbox's `drive pull` says `already up to date` but a file the tool just wrote into the drive is missing —
    why?" → `ddd-module-clouddrive-server-specialist` (SKILL.md troubleshooting, docs/api.md I11/I13).
  - "What unit is the `toCursor` of the working copy change feed, and can an acknowledgement move it back?" →
    `ddd-module-clouddrive-server-specialist` (docs/api.md I11, I13; code-map `DriveWorkingCopiesService`).
