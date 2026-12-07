# Knowledge check 0.5.1

Version: 0.5.1
Since: v0.5.0

## Changelog entries

- **Fixed: a move out of a system folder can no longer skip the scan decided at ingest (write skew).** — `docs/api.md` › 4.13 "Scan"; SKILL.md task row "System folders"; `references/code-map.md` (`DriveNodesService::requeueUnscannedBlobsOfNodes()`, `requeueReleasedUnscannedBlobIfShownWhereContentIsScanned()`)
- **Fixed: a restore from the trash runs through the scan decision of an ingest** (C13, G3, D7). — `docs/api.md` › 4.13 "Restore", C13 and D7 rows; SKILL.md task row "System folders"; `references/code-map.md` (`applyScanDecisionToRestoredNode()`); `docs/operations.md` › Rollout (the backstop paragraph)
- **Added: the index `DriveBlobs (state, scanLimitBytes, id)`** for the maintenance's pass over released blobs without a scan record; host step `app:drive:schema:apply`, DDL by `app:entity:show-sql DriveBlob`; the code runs before it exists. — CHANGELOG "Upgrade (host steps)"; `docs/operations.md` › Rollout / Upgrade, Database "Index of 0.5.1"; README "Upgrade order"; SKILL.md task row "Upgrade"
- **Fixed: the dry run of `app:drive:schema:apply` reports the lock timeout of the withdrawn-column drop.** — `docs/operations.md` › Rollout / Upgrade; SKILL.md troubleshooting "`app:drive:schema:apply` (also `--dryRun`) fails with a lock timeout on `DriveBlobs`"; `references/code-map.md` (`WITHDRAWN_COLUMN_DROP_SAVEPOINT`)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveNodesService::requeueReleasedUnscannedBlobIfShownWhereContentIsScanned()` | src/Domain/CloudDrive/Services/Server/DriveNodesService.php | docs/api.md 4.13 "Scan"; references/code-map.md (services, `DriveNodesService`); SKILL.md task row "System folders"; CHANGELOG |
| `DriveSchemaApply::WITHDRAWN_COLUMN_DROP_SAVEPOINT` | src/Symfony/Commands/CloudDrive/DriveSchemaApply.php | docs/operations.md › Rollout / Upgrade; references/code-map.md (commands); CHANGELOG |

## Knowledge pass (a fresh session, not the one that built the change)

Pending.
