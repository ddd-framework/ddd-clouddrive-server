# Knowledge check 1.0.1

Version: 1.0.1
Since: v1.0.0

## Changelog entries

- **docs: the change feed of a working copy (I11) leaves out its own key's writes; `sha256` only once released** —
  `docs/api.md` I11 row; `ddd-module-clouddrive-server-specialist` › `references/code-map.md`
  (`DriveWorkingCopiesService`).

## New symbols

None: no public symbol is new since v1.0.0 (docs only).

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v1.0.0..HEAD` and `## Unreleased`.

- **Verification in code:** `DriveWorkingCopiesService::findChangesSince()` skips an event whose `workingCopyKey`
  equals the copy's key (and events without a node, and READ_BY_AGENT); the file facts are the node's, whose `sha256`
  the release sets (`DriveVersionsService`, only while the node's latest version is the released one). The docs
  match the code; behaviour unchanged.
- **Gates:** unit suite 326 tests green (150 skipped: database tests, not run for a docs-only change);
  `ddd-knowledge-check release --since v1.0.0` green with the version set to 1.0.1 for the run.
- **Skills new or updated, their `description` triggers:** none; code-map row updated.
- **References and READMEs updated:** none beyond the commit.
- **Stale knowledge removed:** none found; the client's README (ddd-clouddrive) and the sandbox's README say the same.
- **ddd-standards:** not touched.
- **Trigger questions:**
  - "Why does the I11 change feed not list the file our runner just committed?" →
    `ddd-module-clouddrive-server-specialist` (code-map, docs/api.md I11).
