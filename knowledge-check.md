# Knowledge check 0.1.1

Version: 0.1.1
Since: v0.1.0

## Changelog entries

- **`app:drive:reconcile` shows its progress** (`DriveReconcileReport`, optional output of
  `DriveReconcileService::reconcileBlobObjects()`) — `docs/operations.md` › Commands (`app:drive:reconcile` row with
  the progress line's form), Import of a 0.9 drive (classes: `DriveReconcileReport`); SKILL.md › Import of a 0.9 drive;
  `references/code-map.md` › Services (`DriveReconcileService`)
- **`app:drive:import-objects` looks up derived objects in the source first** (`presentDerivedObjects`,
  `failedDerivedObjects`, exit 1) — `docs/operations.md` › Import of a 0.9 drive step 3 (derived objects, `--dryRun`,
  summary), Commands; SKILL.md › Import of a 0.9 drive; `references/code-map.md` › Services
  (`DriveObjectImportService`)
- **`app:drive:import-objects` summary counts blobs and objects apart** (`copiedDerivedObjects`,
  `countCopiedBlobObjects()`) — `docs/operations.md` › Import of a 0.9 drive step 3 (example summary line, checked
  against `DriveObjectImportReport::buildSummaryLine()` and its unit test), Commands, classes paragraph; SKILL.md ›
  Import of a 0.9 drive
- **Floors `mgamadeus/ddd` 3.53.2 and `mgamadeus/ddd-clouddrive` 0.10.2** (warning floods of the image, halted feed
  worker stays up) — README › Requirements; AGENTS.md › The client; SKILL.md › As a module, Relationship to the client,
  Troubleshooting (new row for HTMLPurifier "not writable" / `scandir()` warnings; the `CURSOR_FROM_OTHER_EPOCH` after
  an import row names the worker staying up); `docs/operations.md` › Image and lock

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveReconcileReport` | src/Domain/CloudDrive/Entities/Server/Reconciles/DriveReconcileReport.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change. Read `git diff v0.1.0..HEAD` (7068abd, 05615a6) against
  README, AGENTS.md, CHANGELOG.md, `docs/operations.md`, `docs/api.md`, the skill and its code map; the progress and
  summary lines in the docs checked against `DriveReconcileReport` and `DriveObjectImportReport` and their unit tests.
  `ddd-knowledge-check check`: 1 new symbol, named; 0 consistency findings.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — body updated (floors
  in As a module and Relationship to the client, one new troubleshooting row, one row extended); description unchanged
  (it already names reconcile, import-objects and "moving a 0.9 drive in"; 1021 chars, no `#`, double-quoted).
- References and READMEs updated: README › Requirements (Core 3.53.2, client 0.10.2); AGENTS.md › The client (floor
  0.10.2); `docs/operations.md` › Image and lock (Core 3.53.2, client 0.10.2, 0.10.1 kept as the version of the form
  check); CHANGELOG `## Unreleased` gains the floors entry for operators of the image. The code map already carried
  `DriveReconcileReport` from the change.
- Stale knowledge removed: the floors 3.53 / 0.10.1 as the package's requirement in README, AGENTS.md, SKILL.md and
  `docs/operations.md`. No text quoted the old single-total summary line of `import-objects`. The doc comment of
  `DriveObjectImportReport::buildProgressLine()` showed "1.2 GB" where the code prints "1.20 GB": corrected.
- Findings: none left open in the knowledge. `docs/api.md` and `docs/openapi.yaml` are untouched by the change (no
  route changed).
- Open points: none. The troubleshooting row for a 400 "not a valid choice" still names 0.10.1, the version that
  introduced the form check; correct as is.
- Trigger questions (a fresh session picks the right skill):
  1. "`app:drive:reconcile --verifyContent` has printed nothing for an hour — is it stuck, and what does the summary
     of `import-objects` count?" → `ddd-module-clouddrive-server-specialist` ("reconcile", "import-objects (0.9
     migration)"); SKILL › Import of a 0.9 drive, `docs/operations.md` › Commands and Import of a 0.9 drive step 3.
  2. "The drive image's log is full of HTMLPurifier 'not writable' and scandir warnings" → same skill ("deploying or
     upgrading the drive service"); SKILL › Troubleshooting (Core below 3.53.2: update the image or the lock).
