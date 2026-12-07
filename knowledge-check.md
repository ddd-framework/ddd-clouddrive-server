# Knowledge check 0.5.2

Version: 0.5.2
Since: v0.5.1

## Changelog entries

- **Fixed: completed uploads whose file was never written are swept (abandoned PENDING blobs).** — `docs/operations.md` › Rollout / Upgrade "0.5.2", Commands (`app:drive:maintain`), Limits (`unfinishedUploadExpiryHours`); `docs/api.md` F5 and K11 rows (`BLOB_PURGED`); SKILL.md task row "Maintenance" and troubleshooting "PENDING blobs without a version pile up"; `references/code-map.md` (`DriveMaintenanceService::sweepAbandonedPendingBlobs()`, `DriveBlobsService::purgeBlob()`, `buildAbandonedPendingCondition()`, `findAbandonedPendingBlobs()`); `config/app/CloudDrive/Server/settings.php` comment of `unfinishedUploadExpiryHours`

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveMaintenanceService::sweepAbandonedPendingBlobs()` | src/Domain/CloudDrive/Services/Server/DriveMaintenanceService.php | docs/operations.md › Rollout / Upgrade "0.5.2"; references/code-map.md (services, `DriveMaintenanceService`); SKILL.md task row "Maintenance"; CHANGELOG |
| `DriveBlobsService::buildAbandonedPendingCondition()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | references/code-map.md (services, `DriveBlobsService`); CHANGELOG |
| `DriveBlobsService::findAbandonedPendingBlobs()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | references/code-map.md (services, `DriveBlobsService`); CHANGELOG |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: no description change needed (it names `app:drive:maintain` and the maintenance). `ddd-module-clouddrive-server-specialist` task row "Maintenance" (`sweepAbandonedPendingBlobs()`, at most 500 per run, `FOR UPDATE SKIP LOCKED`, object first, quota freed) and the troubleshooting row "PENDING blobs without a version pile up" came with the change (checked against the code).
- References and READMEs updated: `references/code-map.md` names `purgeBlob($driveBlob, $isSkippedWhenLocked)`, `buildAbandonedPendingCondition()`, `findAbandonedPendingBlobs()` and `sweepAbandonedPendingBlobs()` (checked). `docs/api.md` F5 and K11 rows (`BLOB_PURGED`), `docs/operations.md` › Rollout / Upgrade "0.5.2", the Commands row of `app:drive:maintain` and the Limits row of `unfinishedUploadExpiryHours` came with the change. This pass adds to `docs/operations.md` "0.5.2" that the completion itself is no activity: a multipart upload counts from its reservation, a single PUT from its last attempt (`completeUpload()` writes `state`, `multipartUploadId`, `expiresAt` only; the partial write does not stamp `updated`).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none renamed or removed; `purgeBlob()` gained an optional parameter (callers unchanged). The comment of `unfinishedUploadExpiryHours` in `config/app/CloudDrive/Server/settings.php` names the new use. F5's former "a conflict leaves the blob for the sweep" is now true. No client-package change (no wire shape changed; `BLOB_PURGED` existed).
- Review (adversarial, data loss): **not blocking.** Checked:
  - References to `DriveBlobs`: no foreign keys in the schema; the only persisted references are `DriveFileVersions.driveBlobId` and `DriveWorkingCopyEntries.stagedDriveBlobId` (plus the base version's blob), exactly what `findAbandonedPendingBlobs()` and `isBlobReferenced()` exclude. Archives, delivery, upload and restore tokens carry blob ids of versions or of non-PENDING blobs only; transfers and operations hold none. Dedup (`findReleasedBlobBySha256()`, `reuseReleasedBlobFor()`, the content-known reservation, `copyBlobIntoSpace()`) reuses RELEASED blobs only. Blobs the maintenance puts back from RELEASED to PENDING (unscanned leftovers, moves out of `work/`) always have a version.
  - Races (PostgreSQL, READ COMMITTED): every write path that can take an old PENDING blob (F5 retry, K15 then F5) runs in the request's transaction and holds the blob `FOR SHARE` from `lockBlobForUse()` until its commit; the sweep's `FOR UPDATE SKIP LOCKED` skips it, or wins first and the write finds no row (409 `BLOB_PURGED`, rolled back). The references are read by a new statement after the lock. Fresh blobs (copies, transfers, `writeFileContent()`) are inside the 24 h window. K11 on an old PENDING blob: the ingest holds no lock while it reads, so the sweep may delete object and row; the ingest's partial writes then hit no row and the new check answers 409 `BLOB_PURGED`, the transaction rolls back.
  - Time columns: `created` and `updated` are written on every insert; `GREATEST()` ignores NULL ingest marks, so a NULL never makes a blob look older. Comparisons with `NOW()` follow the existing `expiresAt` convention.
  - Quota: given back once, in the transaction that deletes the row under its lock, never below 0 (`releaseBytes()` clamps); the cancelled-upload exception does not apply to PENDING.
  - Dry run: ids, byte counts and space ids only (no keys, names or principals).
  - F5 days later: 404 (blob gone), or the stored answer replayed for the same operation key (7 d); nothing half-written.
- Review findings (non-blocking, no code changed):
  1. The activity clock is not refreshed by the completion (`DriveBlobsService::completeLockedUpload()`, partial write of `state`, `multipartUploadId`, `expiresAt`): a multipart upload that took most of its 24 h and was answered with a conflict can be swept by the next run before the client repeats F5; the answer is clean (404/409), the bytes must be sent again. Documented above; stamping `updated` on completion would give the full window.
  2. A sweep between the controller's `requireBlob()` and `writeFile()`'s `find()` answers 400 "is no blob of this space" instead of 404/409 (narrow window, rolled back, nothing written).
  3. The candidate query is ordered by id without moving past rows it could not take: 500 rows that keep failing (store errors) or stay locked would hold back newer ones. Liveness only.
  4. "An EXTERNAL blob whose K11 broke off" (CHANGELOG, `docs/operations.md`): a K11 that fails rolls its completion back (request transaction), so it leaves an UPLOADING blob for the old sweep; a PENDING EXTERNAL blob comes from K15 into an EXTERNAL space without a K11. Harmless wording.
  5. A copy that crashes between its row insert and `PENDING` stays UPLOADING without `expiresAt` and is taken by no sweep (`copyBlobIntoSpace()`; existed before 0.5.2).
- Tests: unit 108 OK; kernel 28 OK (1 skipped); integration on a throwaway PostgreSQL 149 OK (1 skipped), `AbandonedPendingBlobsTest` included.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "A space shows quota used but no files account for it; old uploads in state PENDING without a version" → `ddd-module-clouddrive-server-specialist` (troubleshooting row "PENDING blobs without a version pile up": 0.5.2 sweeps them, `--dryRun` first).
  2. "A client repeated F5 a day after a conflict and got 409 `BLOB_PURGED`" → `ddd-module-clouddrive-server-specialist` (`docs/api.md` F5: swept after `unfinishedUploadExpiryHours` without activity, reserve again).
