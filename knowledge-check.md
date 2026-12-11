# Knowledge check 2.0.0

Version: 2.0.0
Since: v1.0.3

## Changelog entries

- feat(queue): the rows of the `drive-doctrine://` transports are signed flat JSON. One schema per message class (`DriveQueueMessageInterface::getQueueSchema()`), a codec that builds only the known messages and stamps without their constructors (`DriveQueueJsonCodec`), an HMAC-SHA256 under a queue key derived from `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` (no new secret), a new identity stamp per send with `originUuid` (`DriveMessageIdentityStamp`), the row size read before the row (`queue.maxRowBytes`, 64 KiB), a job fetched only from the queues of its class (`DriveQueueJsonCodec::QUEUE_NAMES_BY_MESSAGE_CLASS`; `queue_name` is not signed). No PHP unserialization in a consumer. A refused row goes to `drive_failed` with `X-Drive-Refusal` (`DECODE_REFUSED`, `LEGACY_FORMAT`, `OVERSIZED`, `REPLAYED`, `REPEATED_WORKER_DEATH`) and is never deleted. **Behaviour change:** a 1.0.x row is refused by a 2.0.0 consumer (`LEGACY_FORMAT`) until `app:drive:queue:resign --convertLegacyRows` converts it; a 1.0.x consumer deletes a 2.0.0 row it reads (rollback: docs/operations.md › Rollout / Upgrade › Rollback to 1.0.3). — `docs/operations.md` › Job queue (Row format, Refusals, Admission of one message) and Rollout / Upgrade › 2.0.0 / Rollback to 1.0.3; SKILL.md row "Job queue (2.0.0)" and the `drive_failed` troubleshooting row; code-map (`DriveQueueSerializer`, `DriveQueueJsonCodec`, `DriveQueueLegacyRowDecoder` rows).
- feat(queue): control store `drive_control` (`DriveControlStoreService`: leases, deaths per `originUuid`, replay ledger, kills, heartbeats) on its own connection (3 s connect timeout, 10 s statement timeout) **with a role of its own** (`PLATFORM_DB_DRIVE_CONTROL_USER` / `_PASSWORD`; `_HOST` / `_PORT` / `_DATABASE` optional). Before anything is consumed, the store checks that the application roles cannot write it (no superuser, no member of the control role, not the schema's owner, no INSERT / UPDATE / DELETE / TRUNCATE / TRIGGER on its tables: `DriveControlStoreService::findTrustBoundaryViolation()`); otherwise the consumers fetch nothing. Shared credentials only in a stage of `controlStore.sharedCredentialsStages` (default dev, test, local; never `prod…`), with a warning. Attach and completion of one message uuid are serialised (a copy never runs after its original); an ack or reject records its outcome in the ledger **before** it deletes the row (a control store that fails there keeps the row: at least once), and a row whose outcome was recorded but whose delete did not run is deleted when it comes back. **Fails closed:** without a reachable, trusted control store the consumers fetch nothing (logged every 10 minutes); the 1.0.3 delivery counter stays on as a second line. `app:drive:schema:apply` creates it with the control role, revokes PUBLIC and exits 1 when the trust boundary is not kept; `app:drive:maintain` reaps and prunes it. About 335 bytes per message. **Breaking deploy step:** a production deployment needs the new role and secret (Deploy steps 2); an application role that is a superuser makes the consumers fetch nothing. — `docs/operations.md` › Job queue (Control store, Without the control store, Outcome before delete, Control store role), Rollout / Upgrade › 2.0.0 steps 2–3, Environment table, settings `controlStore.sharedCredentialsStages`; SKILL.md row "Job queue (2.0.0)" and the "consumers fetch nothing" row; code-map (`DriveControlStoreService`, `DriveDoctrineConnection` 2.0.0 part).
- feat(queue): `app:drive:queue:supervise <transport>` runs `messenger:consume` as its child with phase deadlines (FETCH / HANDLE / ACK, `queue.*DeadlineSeconds`), kill records, heartbeats (the deadline loop does no database I/O: a kill goes to the consumer's control event file first, `DriveQueueControlEventFile`, then a control agent child, `--controlAgent`, applies it; the next child applies what is pending before it counts deaths, so a kill in ACK is never a death; a stalled agent is replaced after 30 s), restart backoff and a scratch `TMPDIR` emptied after every job (a conversion gives the converter group search access to its ancestors); a kill in ACK is no death. The consumer ends before the ack (exit 70) when a handler left a transaction open, after-commit work pending or its fail-closed reset failed. **Behaviour change:** a job that runs past its queue's handle deadline (`drive_render` 300 s, `drive_ingest` 900 s, bulk and transfer 1800 s) is killed; raise `queue.handleDeadlineSeconds` above the longest job of a queue. — `docs/operations.md` › Job queue › Supervisor (event file, agent bound), Workers, commands table; `config/system/workers.yaml`; SKILL.md row "Job queue (2.0.0)"; code-map (`DriveQueueSupervise` with its control agent, `DriveQueueControlEventFile`, `DriveQueueControlEvent`, `DriveQueueWorkerSubscriber`).
- feat(queue): `app:drive:queue:resign [--dryRun]` re-signs rows of an old queue key after a key rotation, keeping their identity (`DriveQueueSerializer::encodeKeepingIdentity()`); `--convertLegacyRows` (once, at the upgrade) converts 1.0.x rows in place, `--returnLegacyRows` returns them to their queue for a rollback; rows a consumer holds are skipped. Without `--convertLegacyRows` an unsigned row is never signed. — `docs/operations.md` › Job queue › Rotating the key, Rollout / Upgrade › 2.0.0 step 5 and Rollback to 1.0.3, commands table; SKILL.md row "Job queue (2.0.0)"; code-map (`DriveQueueResign` options).
- feat(queue): `app:drive:queue:retry-failed --id <id>… | --all [--dryRun]` (`DriveQueueRetryFailed`) puts failed drive jobs back into their queue with exactly their signed bytes (same uuid, same MAC), only when the consumer recorded the failure in the control store (`failures`, from the bytes in memory; the header is never trusted; the ledger runs each uuid once), never a row a consumer refused (except `REPEATED_WORKER_DEATH` by `--id`, its deaths forgotten). **Behaviour change:** `messenger:failed:retry` cannot run a drive job (no lease: the consumer refuses it and ends with exit 70, naming the new command). — `docs/operations.md` › Job queue › Failed jobs, Refusals, Poison messages, Rollout / Upgrade › Rollback to 1.0.3 step 3, commands; SKILL.md row "Job queue (2.0.0)" and the `drive_failed` row; code-map (`DriveQueueRetryFailed`, `DriveQueueWorkerSubscriber`, `DriveControlStoreService::forgetDeathsOfJob()`).
- feat(gateway): the web pod admits a call before it reads its body. nginx: limits per source and raw `Authorization`, 411 for chunked bodies, 415 for form and multipart bodies, 413 above 1 MiB (64 MiB on the four PUT byte routes), `auth_request` to a second FPM pool `admit` (`app/gateway/admit.php`, no kernel, 401 or a slot of the pod's slot file, else 429 / 503). PHP: `enable_post_data_reading = Off`, `DriveGatewaySubscriber` binds the slot to the FPM child, reads the body at 64 KiB/s or faster (408), ends a child whose body does not progress at that rate per 30 s window, measured from outside as the child's socket reads (`rchar` of `/proc/<pid>/io`; a trickle the blocked read never sees, whatever length it declared; the next admission's reconcile, SIGKILL), frees the slot in the last shutdown function; a dead child's spool files are deleted before its slot is freed, and a failed sweep keeps the slot. The container's start empties the spool before it writes free slots (`admit.php --init <slots file> <count> <spool>`); a spool it cannot empty stops the start. 14 slots of 16 children; the probes run on a pool of their own (`probe`, GET/HEAD without a body, limited). An `Authorization` header above 200 bytes is refused (401) before the limits. **Behaviour change:** JSON bodies above 1 MiB, chunked, form and multipart bodies are refused; a missing or unknown credential answers 401 before the body is read. — `docs/operations.md` › Web gateway (steps 1–5 with the progress rule, Slot file with the start, Spool) and Rollout / Upgrade › 2.0.0 step 4; `docs/api.md` refusals table (401, 408, 411, 413, 415, 429, 502, 503); SKILL.md row "Web gateway (2.0.0)" and the 401…503 troubleshooting row; code-map (`DriveAdmissionSlotFile`, `DriveGatewaySubscriber`).
- feat(converter): the runner sets `RLIMIT_FSIZE`, `RLIMIT_NOFILE`, `RLIMIT_NPROC` on the converter (`officeRenditions.maxFileBytes` 512 MiB, `maxOpenFiles` 1024, `maxProcesses` 256; `run --max-file-bytes …`); text merges (`git merge-file`) run through the runner as the converter uid. **Behaviour change:** a conversion that writes a file above 512 MiB fails. — `docs/operations.md` › Converter isolation (limits table, text merges, NetworkPolicy); SKILL.md row "Converter isolation"; code-map (`DriveConverterIsolationService`, `DriveTextMergeService`, settings row).
- feat(database): the drive's scopes connect with a 3 s timeout (`Base.Database.scopes.DEFAULT.connectTimeoutSeconds` of the reference kernel; Core's driver): a silent server or a pooler in PAUSE fails the connect instead of hanging. — `docs/operations.md` › Timeouts; `app/config/app/Base/Database.php` comment; SKILL.md Operation table.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveAdmissionSlotFile` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveAdmissionSlotRecord` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotRecord.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotRecords` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotRecords.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionUnavailableException` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionUnavailableException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentTokensService::KIND_QUEUE` | src/Domain/CloudDrive/Services/Server/DriveContentTokensService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentTokensService::getQueueSigningKeys()` | src/Domain/CloudDrive/Services/Server/DriveContentTokensService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveConverterIsolationService::grantConverterGroupTraversalOfAncestors()` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterRun::$standardOutput` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveConverterRun.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::OVERSIZED_ROW_KEY` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::REFUSAL_HEADER` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::findRawRows()` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::moveRawToFailedQueue()` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::releaseFetchedRow()` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveGatewaySubscriber` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveGatewaySubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveMaintenanceService::reapQueueLeasesAndPruneControlStore()` | src/Domain/CloudDrive/Services/Server/DriveMaintenanceService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveMessageIdentityStamp` | src/Domain/CloudDrive/Services/Server/Messenger/DriveMessageIdentityStamp.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveOfficeRenditionSettings::$maxFileBytes` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionSettings::$maxOpenFiles` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionSettings::$maxProcesses` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionSettings::buildRunnerLimitArguments()` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueConsumerService` | src/Domain/CloudDrive/Services/Server/DriveQueueConsumerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueControlEvent` | src/Domain/CloudDrive/Entities/Server/Queue/DriveQueueControlEvent.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueControlEventFile` | src/Domain/CloudDrive/Services/Server/Messenger/DriveQueueControlEventFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueControlEvents` | src/Domain/CloudDrive/Entities/Server/Queue/DriveQueueControlEvents.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueControlException` | src/Modules/CloudDriveServer/Exceptions/DriveQueueControlException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueField` | src/Domain/CloudDrive/Entities/Server/Queue/DriveQueueField.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueFields` | src/Domain/CloudDrive/Entities/Server/Queue/DriveQueueFields.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueJsonCodec` | src/Domain/CloudDrive/Services/Server/Messenger/DriveQueueJsonCodec.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueLease` | src/Domain/CloudDrive/Entities/Server/Queue/DriveQueueLease.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueLeases` | src/Domain/CloudDrive/Entities/Server/Queue/DriveQueueLeases.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueLegacyRowDecoder` | src/Domain/CloudDrive/Services/Server/Messenger/DriveQueueLegacyRowDecoder.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueMessageInterface` | src/Domain/CloudDrive/MessageHandlers/DriveQueueMessageInterface.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueuePhaseReport` | src/Domain/CloudDrive/Entities/Server/Queue/DriveQueuePhaseReport.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueReceiptStamp` | src/Domain/CloudDrive/Services/Server/Messenger/DriveQueueReceiptStamp.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueResign` | src/Symfony/Commands/CloudDrive/DriveQueueResign.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueRetryFailed` | src/Symfony/Commands/CloudDrive/DriveQueueRetryFailed.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueRowRefusedException` | src/Modules/CloudDriveServer/Exceptions/DriveQueueRowRefusedException.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueSchema` | src/Domain/CloudDrive/Entities/Server/Queue/DriveQueueSchema.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueSerializer` | src/Domain/CloudDrive/Services/Server/Messenger/DriveQueueSerializer.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueSettings` | src/Domain/CloudDrive/Entities/Server/Queue/DriveQueueSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueSupervise` | src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueWorkerSubscriber` | src/Domain/CloudDrive/Services/Server/Messenger/DriveQueueWorkerSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v1.0.3..HEAD` (six commits `480c1da` … `4567780`),
`## Unreleased`, `docs/operations.md` › Job queue / Web gateway / Timeouts / Converter isolation, `docs/api.md`
refusals and the plan's drive 2.0.0 items, with an adversarial security review; an independent review (REJECT, eleven
findings) was verified point by point in the same pass. Fixed in this release, with tests (separate `fix:` commits):

- **Legacy rows signed on every run (major):** `app:drive:queue:resign` converted every unsigned 1.0.x row on every
  run, so a writer of the queue table could plant an allowlisted PHP envelope with chosen fields and have the next key
  rotation sign it. Conversion is now the explicit one-off `--convertLegacyRows` of the upgrade (consumers at 0); a
  run without it leaves 1.0.x rows unsigned and counts them (`testALegacyRowIsRefusedAndTheResignCommandBringsItBack`).
- **Re-sign refreshed the identity (major):** a re-sign called the ordinary `encode()` (new `uuid`, new `sentAt`), so a
  copy of a handled row, or an expired one, became runnable again after a rotation. `DriveQueueSerializer::encodeKeepingIdentity()`
  keeps `uuid`, `originUuid`, `sentAt` and changes only `keyId` (`testAResignKeepsTheIdentitySoACopyOfAHandledRowStaysRefused`).
- **Fail open without the control store (blocker):** a missing or unreachable store gave a null lease and the job ran
  without replay, age or death checks. The transport now fetches nothing without a lease, and a row fetched just before
  the store failed is released unhandled (`DriveDoctrineConnection::releaseFetchedRow()`; `testWithoutTheControlStoreNothingIsFetched`).
  The deploy order already applies the schema before the rollout, so a single-tenant deployment keeps consuming.
  (Its trust boundary: second round, finding 1.)
- **Ledger race (major):** a copy checked while the original was handled could attach after the original's completion
  (the unique index covers only live leases). Attach (with its ledger check) and close (with its ledger entry) take one
  transaction lock per message uuid (`testACopyCheckedWhileTheOriginalIsHandledCannotAttachAfterItsCompletion`).
- **Queue not under the MAC (medium, own finding):** `queue_name` is not signed, so a database writer could move a
  signed rendition into the ingest consumers, outside the render pods' NetworkPolicy. A job is fetched only from its
  class's queues (`DriveQueueJsonCodec::QUEUE_NAMES_BY_MESSAGE_CLASS`; `testASignedJobMovedToAnotherQueueIsRefused`).
- **Watchdog on the database (blocker):** the supervisor wrote its heartbeat synchronously in the deadline loop; a
  control store connection whose backend stops answering blocked every deadline. Heartbeats now go through a
  non-blocking pipe to a control agent child (`--controlAgent`), kills through the event file (second round, finding
  5); the loop does no database I/O (`testAStalledControlStoreNeverHoldsTheDeadline`).
- **Byte-scale trickle (major):** PHP's read of `php://input` blocks until its chunk is complete, so a body of a byte
  every few seconds never returned to the rate check and held a slot until `request_terminate_timeout`. The slot is
  `READING_BODY` and the next admission's reconcile ends a child that does not progress (the first fix, a deadline
  from the declared length, was replaced in the second round, finding 2).
- **Spool sweep (major):** a failed sweep still freed the dead child's slot. `sweepUnheldSpoolFiles()` returns whether
  the spool is clean; a failed sweep frees no record of a child (`testAFailedSpoolSweepKeepsTheDeadChildsSlot`).
  Records are also overwritten in place (an `ftruncate` before the write left an empty file — every slot UNKNOWN for
  900 s — when an `admit` child died in between).
- **Authorization as a limit key (major):** nginx skips a limit key above 255 bytes and writes it whole to the error
  log; the service accepted credentials up to 512 characters. A header above 200 bytes is refused with 401 in the
  server's rewrite phase, before any limit (image test: 401, the value in no log). Below that, the key lives only in
  nginx's shared memory.
- **Probes (major):** `/healthz` and `/readyz` had no limits, buffered bodies and ran on main-pool children. They now
  run on their own FPM pool `probe` (2 children), GET/HEAD only (405), no body (413 before any byte), 10 r/s per
  source, four at once (image test).
- **Scratch directory and the converter uid (major):** the supervisor's scratch (`TMPDIR`, 0700) kept the converter
  uid from reaching its job directory. A conversion now gives the converter group search access (never read) to the
  job directory's ancestors it owns (`DriveConverterIsolationService::grantConverterGroupTraversalOfAncestors()`;
  unit test; image test: without it the converter cannot open its input, with it LibreOffice converts there as uid
  10001 and cannot list the scratch directory).
- **Rollback (major):** the sheet said 1.0.3 keeps undecodable rows; Symfony's Doctrine receiver rejects (DELETEs)
  them, and 1.0.3's `messenger:failed:*` does the same in `drive_failed`. The sheet now gives a drain procedure
  (web and loop back first, 2.0.0 consumers drain, signed rows in `drive_failed` retried with
  `app:drive:queue:retry-failed` or exported, then `app:drive:queue:resign --returnLegacyRows`, then 1.0.3 consumers);
  `testARollbackReturnsRefusedLegacyRowsToTheirQueueUnchanged`.

A second independent review (REJECT, six findings) was closed in the same pass, with tests (separate `fix:` commits):

1. **Control store trust boundary (blocker).** The default store ran on the application's credentials, so their holder
   could delete a ledger entry and a closed lease and replay a signed row. Now: a role of its own
   (`PLATFORM_DB_DRIVE_CONTROL_USER` / `_PASSWORD`, a new deploy step and secret), `app:drive:schema:apply` creates the
   store with it and revokes PUBLIC, and before anything is consumed `DriveControlStoreService::findTrustBoundaryViolation()`
   refuses when an application role is the control role, a superuser, a member of the control role, the schema's
   owner, or holds INSERT / UPDATE / DELETE / TRUNCATE / TRIGGER on a table (`has_table_privilege`, PUBLIC included);
   then the store counts as not available (nothing fetched) and the schema step exits 1. Shared credentials only in a
   stage of `controlStore.sharedCredentialsStages` (dev, test, local; never `prod…` or none), with an error-log and
   issues-log warning. Tests: `ControlStoreTrustBoundaryTest` (superuser refused, own role accepted, a DELETE grant,
   a PUBLIC grant, membership and the same role refused; shared credentials refused in prod, production, prod-eu,
   staging and without a stage). **Fixed.**
2. **Trickle of a large declared body (major).** The deadline came from the declared length (64 MiB: 1054 s). Now the
   reconcile judges progress from outside, independent of the declared length: the child's socket reads (`rchar` of
   `/proc/<pid>/io`, `DriveAdmissionSlotFile::judgeBodyProgress()`) must reach 64 KiB per elapsed second within each
   30 s window since its checkpoint; unreadable progress ends the child too. Tests:
   `testAByteTrickleOfALargeDeclaredBodyIsEndedAfterOneWindow`, `testABodyThatKeepsTheMinimumRateMovesItsCheckpointAndKeepsItsSlot`,
   `testAChildWhoseProgressCannotBeReadIsEndedAfterTheWindow`; image test: a PUT declaring 64 MiB, one byte every
   5 s, ended after one window. **Fixed.**
3. **Ack deleted before the ledger (major).** `ack()` / `reject()` now record the outcome (lease closed and ledger
   written, one transaction) before the row is deleted; a store that fails there throws and the row stays (at least
   once); `closeLease()` with a ledger uuid throws while the store is unavailable instead of returning. A row whose
   outcome was recorded but whose delete did not run is deleted when it comes back (`isRowOfCompletedLease()`). Tests:
   `testAnAckWhoseControlStoreFailsKeepsTheRowUntilItsOutcomeIsRecorded`,
   `testAControlStoreFailureRightAfterTheDeleteLosesNoLedgerEntry` (the store broken in the instant after the delete;
   the saved copy is refused `REPLAYED`), `testARowWhoseOutcomeWasRecordedButNotDeletedIsDeletedWhenItComesBack`.
   **Fixed.**
4. **`messenger:failed:retry` (major).** It cannot run a drive job cleanly: Symfony hands the worker a listed
   envelope without a lease, so no replay, age or death check could run. Instead `app:drive:queue:retry-failed`
   (`DriveQueueRetryFailed`): MAC verified, failure stamps stripped, a new delivery (new uuid, same origin) to the
   queue it failed on (replaced in the fourth review: the retry keeps the identity), move and delete in one transaction; refused rows never (a replayed copy would run), except
   `REPEATED_WORKER_DEATH` by `--id` with its deaths forgotten. `messenger:failed:retry` now ends with exit 70 naming
   the command; the rollback and poison-message sections say so. Tests:
   `testTheRetryCommandSendsAFailedJobBackAsANewDeliveryAndNeverARefusedRow`,
   `testARepeatedWorkerDeathIsRetriedOnlyByIdAndForgetsItsDeaths`, and through the real commands
   `testAFailedJobIsRetriedByTheDriveCommandAndHandledByARealConsumerWhileMessengersRetryRefuses` (`messenger:failed:retry`
   of the reference console: exit 70, row untouched; the drive command, then `messenger:consume` under the supervisor:
   handled, lease ACKED). **Fixed (replacement command).**
5. **ACK kills lost or counted as deaths (major).** A kill is now appended to the consumer's control event file
   (`DriveQueueControlEventFile`, local, before the restart) and only then handed on; the agent applies it (kill and
   ACK_KILLED in one transaction, idempotent by the event uuid); the next child applies what is pending **before** it
   counts deaths and fetches nothing while it cannot; the agent's statements end after 10 s and an agent that leaves
   an event pending for 30 s is replaced. Tests: `testAnAckKillIsNoDeathEvenWhenTheAgentNeverWroteIt` (stalled agent,
   then the next child: ACK_KILLED, no death, applied once), `testAChildThatCannotApplyThePendingEventsCountsNoDeathAndFetchesNothing`,
   `testAStalledControlAgentIsReplacedAndItsPendingEventsApplied`. Remaining: a pod that disappears with an
   unapplied ACK kill counts it once as a death (documented; the reaper cannot read the pod's file). **Fixed.**
6. **Restart bypassed the spool cleanup (major).** `admit.php --init` (the entrypoint, before FPM) now empties the
   spool, checks it is empty and only then writes free slots; a spool it cannot empty throws, the entrypoint exits 1
   and the container does not start. Tests: `testTheStartEmptiesTheSpoolBeforeItFreesTheSlots`,
   `testAStartWhoseSpoolCannotBeEmptiedRefusesAndLeavesTheSlotFile`; image test: three orphans, a killed container,
   a start with an empty spool and 14 free slots; a spool made unwritable: the start refused with exit 1. **Fixed.**

A third independent review (REJECT, six findings; the release is 2.0.0) was closed in the same pass, with tests:

1. **search_path / function hijack (critical).** An application role with CREATE on `public` could plant
   `public.hashtextextended(text, integer)`, which beats the built-in `(text, bigint)` and ran as the control role.
   The control connection now sets `search_path` to `pg_catalog, pg_temp` before any other statement
   (`DriveControlStoreService::TRUSTED_SEARCH_PATH`), and every built-in of the control SQL is named `pg_catalog.*`
   (tables always carry the schema). Checked: all control SQL runs through `DriveControlStoreService` on that
   connection (the schema step included); the application connection never touches the store. Test:
   `testAnOverloadInPublicNeverRunsAsTheControlRole` (the overload fires under the default path and not on the
   control connection through claim, attach, close and the ledger check). **Fixed.** (Changed before the tag: the
   session `SET` leaked through PgBouncer in transaction mode to the application's connections of the same pool;
   search path and timeout are now set per transaction, see the pooler fix below.)
2. **Privilege check (high).** The check now walks every role the application role can act as
   (`pg_has_role … 'MEMBER'`: inherited and `SET ROLE`-only memberships) and refuses a superuser, the control role,
   CREATEROLE, the owner of the schema or a table, CREATE on the schema, INSERT / UPDATE / DELETE / TRUNCATE /
   REFERENCES / TRIGGER on a table (`has_table_privilege`) and INSERT / UPDATE / REFERENCES on any column
   (`has_any_column_privilege`). Tests in `ControlStoreTrustBoundaryTest`: `UPDATE (message_uuid)` on the ledger,
   REFERENCES, a DELETE through a `WITH INHERIT FALSE, SET TRUE` membership (which `has_table_privilege` alone does
   not see), CREATE on the schema, CREATEROLE; all grants taken back: trusted again. **Fixed.**
3. **`retry-failed` trusted the unsigned header (high).** Eligibility now lives only in the control store: the
   consumer that moves a job to `drive_failed` records its failure keyed by the failed uuid (`failures`;
   `DriveDoctrineTransport::send()` to the failed queue, the delivery limit, REPEATED_WORKER_DEATH for a named retry),
   and the command consumed that one-time authorization atomically (an UPDATE … RETURNING; given back when the move
   rolled back; replaced in the fourth review by an idempotent use, `DriveControlStoreService::useRetryAuthorization()`). The row's header is never read for it. Tests:
   `testRetryEligibilityComesFromTheControlStoreNeverFromTheRowsHeader` (a refused replay with its header removed
   and a saved completed job inserted into `drive_failed`: neither retried, `--all` or `--id`),
   `testARetryAuthorizationIsConsumedOnceSoACopyOfARetriedRowStays`, plus the earlier retry tests. The rollback's
   `--all` step now says it retries only authorized rows. **Fixed.**
4. **Late ACK kill after the reaper (high).** Applying an ACK kill now locks the lease: an open lease closes
   ACK_KILLED; a lease already closed DIED is corrected to ACK_KILLED and the job's death count lowered by one in the
   same transaction; once ACK_KILLED nothing changes again. Test: `testALateAckKillCorrectsADeathTheReaperRecordedFirst`
   (reaper first, then the event twice and a duplicate: count 0; a later real death still counts). The sheet's "never
   counted as a death" is replaced: a late event corrects the death; a job quarantined in the meantime stays in
   `drive_failed` (retry by id); a pod that disappears with an unapplied event counts it once. **Fixed.**
5. **PID reuse (medium).** A slot record now holds its child's start time (field 22 of `/proc/<pid>/stat`, read after
   the last `)`); a pid with another start time holds no record, is never judged, and is never signalled; the start
   time is read again right before every SIGKILL (PHP has no `pidfd`), and a record without one is never signalled.
   Tests: `testAReusedPidIsNeverJudgedNorSignalledAndHoldsNoSlot`,
   `testARecordWithoutAStartTimeIsNeverSignalledAndTheStartTimeIsParsedAfterTheName`; image test: the 64 MiB byte
   trickle is still ended (the real kill path with start times). **Fixed.**
6. **Version (low).** The release is 2.0.0 (breaking); the operations sheet, CHANGELOG (heading stays
   `## Unreleased`), README, skill, code map, API sheet, comments and this file say 2.0.0. **Fixed.**

A fourth independent review (REJECT, three findings, all from the fresh uuid `retry-failed` gave a retried job) was
closed by a redesign instead of three patches: **a retry keeps the identity.**

- `retry-failed` puts the row back with exactly its signed bytes (same uuid, same MAC, no re-encode); the worker gets
  it without its failure stamps (`DriveDoctrineTransport::FAILURE_STAMP_CLASSES`). The failure path keeps the uuid
  too: Symfony's failure send and the delivery limit encode with `encodeKeepingIdentity()`, a quarantine moves the row
  as it is.
- The replay ledger is the only once-only guard: an ack writes it; a reject (a failed handler) and a quarantine write
  none, so the failed uuid may run once more. Every copy of one uuid is serialised by the per-uuid lock: the first to
  complete writes the ledger, every later one is REPLAYED.
- A `failures` entry grants, until its uuid completes (the ack uses it up): the move by the command; an exemption
  from `maxMessageAgeSeconds` for exactly that uuid (`hasAgeExemption()`); for REPEATED_WORKER_DEATH the death reset,
  by `--id` only. Using it is idempotent (`useRetryAuthorization()`); the give-back is gone.

1. **Authorization from a re-read of the queue table (high).** The failure is now recorded from the bytes the
   consumer encodes (or the identity it decoded), in memory, before the insert; the table is never read back. Test:
   `testAFailureIsRecordedFromTheBytesInMemoryNeverFromARowSubstitutedInTheTable` (a BEFORE INSERT trigger swaps the
   failed row for a saved completed job: the entry names the job that failed, the substituted row is not moved).
   **Fixed.**
2. **A saved failed envelope ran after its retry completed (high).** With the identity kept, the saved copy is the
   same uuid: `testASavedFailedRowPutStraightIntoTheWorkQueueRunsOnceBeforeAndNeverAfterTheRetryCompletes` (before:
   two copies, one runs, the other REPLAYED; after: REPLAYED). **Fixed.**
3. **An uncertain commit gave the authorization back (high).** No give-back; a lost commit answer leaves at most a
   second copy of the same uuid. Tests: `testARetryWhoseCommitAnswerWasLostLeavesTwoCopiesOfWhichExactlyOneRuns`,
   `testARetryInterruptedBetweenItsAuthorizationAndItsMoveLeavesTheRowRetryable`. **Fixed.**

Also: `testAFailedJobKeepsItsUuidWithoutALedgerEntryAndIsPutBackWithExactlyItsSignedBytes`,
`testTheAgeExemptionHoldsOnlyForTheUuidOfARecordedFailure`, `testACompletedRetryLeavesNoAuthorizationForACopyInTheFailedQueue`.

A fifth independent review (APPROVE WITH CHANGES, five findings) was closed in the same pass, with tests:

1. **Unbounded age exemption (medium).** The exemption needs a retry and lasts `maxMessageAgeSeconds` from it
   (`hasAgeExemption()`); the maintenance deletes an unfinished entry after that window; the deaths of a quarantined
   job stay while its REPEATED_WORKER_DEATH failure is open; new `app:drive:queue:discard-failed`
   (`DriveQueueDiscardFailed`: uuid into the ledger as DISCARDED, failure closed, row deleted) replaces
   `messenger:failed:remove`, which the transport now refuses (exit 70). Tests:
   `testAFailureGrantsNoAgeExemptionBeforeItsRetry`,
   `testTheAgeExemptionEndsWithItsWindowAndThePruneDeletesTheUnfinishedEntry`,
   `testTheDeathsOfAQuarantinedJobStayWhileItsFailureIsOpenAndADiscardWritesItsUuidIntoTheLedger`,
   `testMessengerConsumeOfTheFailedQueueRunsNothingAndFailedRemoveIsRefused`. **Fixed.**
2. **`drive_failed` consumable (medium).** `get()` on the failed queue hands out nothing (not even a fetch); the
   subscriber ends a consumer that receives a drive job without a lease. Tests: `messenger:consume drive_failed` as a
   real process (row untouched, no ledger entry), `testTheFailedQueueHandsOutNoJob`, and a receipt without a lease in
   the subscriber's leave tests (exit 70). **Fixed.**
3. **Dead pod plus late reaper stranded the job (medium).** A unique collision with an open lease of the same row
   past its deadline reaps it on the spot as DIED and attaches; a live holder leaves the row unhandled (back after
   `redeliver_timeout`), never REPLAYED into `drive_failed`. Test:
   `testAnExpiredLeaseOfTheSameRowIsReapedAsADeathWhileALiveOneLeavesTheRowUnhandled`. **Fixed.**
4. **Best-effort failure recording (low).** Recording fails closed: the failure send throws (nothing written to
   `drive_failed`, the original comes back), a quarantine or delivery-limit move releases the row. Test:
   `testAFailureThatCannotBeRecordedMovesNothing`. **Fixed.**
5. **Worker assumption unguarded (low).** `testTheRealWorkerAcknowledgesASymfonyRetrySoTheRetriedUuidIsInTheLedger`
   runs Symfony's `Worker` with its retry and failure listeners and a failing handler: the retried uuid is in the
   ledger, the second failure lands in `drive_failed` with its uuid and no ledger entry, the fixed retry runs once.
   **Fixed.**

**Pooler regression before the tag.** CI's run through PgBouncer (transaction mode) failed: the control connection's
session `SET search_path TO pg_catalog, pg_temp` (and `SET statement_timeout`) stayed on the pooler's server
connection and reached the application's connections of the same pool (`relation "messenger_messages" does not
exist`). `DriveControlStoreConnection` (the control connection's DBAL `wrapperClass`) now runs every statement in a
transaction that sets both with `set_config(…, true)`; nothing is set for the session. Test:
`testTheControlConnectionLeavesNoSessionStateForTheApplicationsConnectionsOfThePool` (through the pooler it fails with
the old session SET and passes now); the hijack test stays green. The trust-boundary tests' login roles have fixed
names listed in the test pooler's auth file and are reset, not dropped, between tests (a pooled server connection of
a dropped and recreated role kept the old identity). No other session `SET` in the service; Core's PostgreSQL
timeouts and isolation are `SET LOCAL` / `SET TRANSACTION` (its only session statement is `SET NAMES`, the client
encoding, when a charset is configured).

Checked and sound: the MAC is verified before any decode (Symfony's `SigningSerializer` looks only at the `type`
header of an unverified row; the codec reads no class from the data, builds only the three message classes without
their constructors, nested objects only of schema-named classes, JSON depth 4, 64 KiB read size first in SQL); the
identity stamp must name the verifying key; a body-only (pre-`v2:`) signature would need an HMAC under the raw key,
which the service never produces. Key derivation: HMAC-SHA256(secret, `ddd-clouddrive-server-token-v1:queue`), its own
`kind` beside `delivery`, `upload`, `workingCopy`, `archive`, so a queue MAC never verifies as a token or the other way
round; `SigningSerializer` derives once more under `v2:`. Legacy rows are never unserialized in a consumer (string
checks only); the resign's allowlisted `unserialize()` (`max_depth` 16) is the only one. Deaths per (`queue`,
`originUuid`), three deaths → `drive_failed`; between them the row waits for `redeliver_timeout` (3600 s), so a
crashing job never starves the queue; a lease without a message is ABANDONED (no death); a kill in ACK is no death;
the 1.0.3 counter (`maxDeliveries` 5) stays a second line and trips after the death limit (3). The runner keeps
`PR_SET_PDEATHSIG` and its subreaper, so a killed consumer leaves no converter behind. An unauthenticated client holds
no slot (`admit` checks the credential first). Converter limits: `RLIMIT_NPROC` 256 counts the converter uid on the
node across containers (documented); exceeding it fails `fork` in the converter and the rendition fails as a
converter failure, without a dedicated reason — acceptable. Connect timeout 3 s: through Core's `PdoPgSqlDriver` it
bounds connect and handshake only; a pooler that queues logins (auth_query with a full pool) can now fail a call after
3 s instead of answering slowly — acceptable, noted for operators.

Not fixed, low: `replayLedgerRetentionSeconds` is not clamped above `maxMessageAgeSeconds` (a host that lowers it
opens a replay window; the comment in `settings.php` names the rule); a handle deadline above `redeliver_timeout`
lets a second consumer fetch a row in hand, which is then refused as `REPLAYED` (documented); the rate window lets a
64 MiB part at exactly 64 KiB/s run past FPM's `request_terminate_timeout` (900 s) — it ends 502, as the deadline would.

Client `mgamadeus/ddd-clouddrive` (not changed): direct calls retry only 502/503/504 and 409 `OPERATION_IN_PROGRESS`
(`DriveServiceClient::send()`; `Retry-After` in seconds, capped at 10 s), so 429 and 408 surface at once as
`DriveServiceUnavailableException`; uploads and the browser file sink do not retry them either. The outbox treats every
`DriveServiceUnavailableException` as transient and retries 408 and 429 with its own backoff (15 s doubling to 30 min,
24 h), also 401 / 411 / 415, which never heal. A client release that retries 429 and 408 on idempotent calls is the
follow-up.

- **Gates:** full suite on PostgreSQL 18 (own compose project, torn down): 444 tests green, 6 skipped (Linux process
  tests on macOS); image test `tests/Image/gateway-and-converter-test.sh` green on an image built from this checkout
  (refusals, long credential, probes, trickle 408, a 64 MiB byte trickle ended after one window, 14 slots + 429,
  killed child's spool, the runner's limits, a conversion under a 0700 scratch, a restart with orphans, a start
  refused on an unwritable spool); `ddd-knowledge-check release --since v1.0.3` green with the version
  fields set to 2.0.0 for the run.
- Skills new or updated, their `description` triggers: no new skill; `ddd-module-clouddrive-server-specialist`
  description already names signed job queue, control store role, queue supervisor, web gateway, converter limits; it
  now also names a 502 before the body, consumers that fetch nothing and rolling back to 1.0.3 (1023 characters). SKILL.md rows "Job queue (2.0.0)",
  "Web gateway (2.0.0)", the `drive_failed`, "consumers fetch nothing" and 401…503 troubleshooting rows; code-map rows for every new class,
  method and constant.
- References and READMEs updated: `docs/operations.md` (Rollout / Upgrade › 2.0.0 and Rollback to 1.0.3, Job queue,
  Web gateway, Timeouts, Converter isolation, Environment, commands, resources), `docs/api.md` (refusals),
  README (upgrade line), CHANGELOG, `config/app/CloudDrive/Server/settings.php` and `config/system/workers.yaml`
  comments.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): "Without the control
  store the queue runs as 1.0.3" (now fails closed), "1.0.3 keeps undecodable rows" (it deletes them), "two children
  always stay free for the probes" (own pool now), `resign` converting legacy rows by default, "the supervisor writes a
  heartbeat" (its control agent does), the recommended-only separate control credentials (now required outside dev
  and test), `messenger:failed:retry` for drive jobs (now `app:drive:queue:retry-failed`), the body deadline from the
  declared length (`computeBodyDeadline()`, `DriveAdmissionSlotRecord::$bodyDeadline`, removed), `recordKill()` and
  `CONTROL_OPERATION_KILL` (removed: events), `hasOwnDatabase()` (now `hasOwnCredentials()`), the header-based retry
  eligibility (`DriveQueueRetryFailed::findTargetQueueOfEnvelope()`, `OUTCOME_REFUSED_ROW`, removed), "a kill in ACK
  is never counted as a death" (now: corrected when it arrives late), every "1.1.0" (now 2.0.0), "a retry is a new
  delivery with a new uuid" and the one-time authorization (the consume and give-back methods and the command's own stamp list, removed: the retry keeps the
  identity), "an ack or reject writes the ledger" (only an ack), "a failure the store could not record leaves the row
  without an entry" (no move without it now), "a copy held by another live lease is REPLAYED" (left unhandled now),
  `messenger:failed:remove` for drive jobs (now `app:drive:queue:discard-failed`); the client package
  documents none of these and links only to the API.
- **ddd-standards:** the queue MAC is no own token format beside the standard: Symfony's `SigningSerializer` with a
  key derived per purpose from the service's existing signing secrets (no new secret); the gateway uses the service's
  existing credential check.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "After upgrading the drive server the render queue stops draining and `drive_failed` fills with rows marked
    LEGACY_FORMAT — what was missed?" → `ddd-module-clouddrive-server-specialist` (SKILL.md `drive_failed` row;
    operations sheet › Rollout / Upgrade › 2.0.0 step 5, `--convertLegacyRows`).
  - "We rotated `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS`; what has to happen with the job queue before the old secret
    goes?" → `ddd-module-clouddrive-server-specialist` (operations sheet › Job queue › Rotating the key).
  - "The drive consumers are up but fetch nothing and the issues log says the control store is not available" →
    `ddd-module-clouddrive-server-specialist` (Job queue › Without the control store: fail closed, run
    `app:drive:schema:apply`; "trust boundary is not kept": Control store role).
  - "What new secret does the drive server 2.0.0 need in production, and why does the schema step exit 1 on our
    database?" → `ddd-module-clouddrive-server-specialist` (Rollout / Upgrade › 2.0.0 step 2; Job queue › Control
    store role: the application role is a superuser or may write the store).
  - "`app:drive:queue:retry-failed --all` leaves rows in `drive_failed` saying they have no retry authorization —
    why, and what do we do with them?" → `ddd-module-clouddrive-server-specialist` (Job queue › Failed jobs).
  - "Our app role may `SET ROLE` to a reporting role; why do the drive consumers fetch nothing?" →
    `ddd-module-clouddrive-server-specialist` (Job queue › Control store role).
  - "How do I get rid of a job in `drive_failed` for good? `messenger:failed:remove` exits 70." →
    `ddd-module-clouddrive-server-specialist` (Job queue › Failed jobs, `app:drive:queue:discard-failed`).
  - "How do I retry the jobs in `drive_failed` after fixing the bug? `messenger:failed:retry` exits 70." →
    `ddd-module-clouddrive-server-specialist` (Job queue › Failed jobs, `app:drive:queue:retry-failed`).
  - "A consumer was killed while acknowledging and the job ended up in `drive_failed` as a repeated worker death —
    can that happen?" → `ddd-module-clouddrive-server-specialist` (Job queue › Supervisor: the event file, applied
    before deaths are counted).
  - "After the web container crashed, uploads fill the disk — who cleans the spool?" →
    `ddd-module-clouddrive-server-specialist` (Web gateway › Slot file / Spool: the start empties it).
  - "A render job hangs; what kills it and does it count as a death?" → `ddd-module-clouddrive-server-specialist`
    (Job queue › Supervisor); the general Messenger side: `ddd-message-handler-specialist`.
  - "The host's upload to the drive gets 429 / 408 / 502 before the body is read — what does the drive refuse and
    should we retry?" → `ddd-module-clouddrive-server-specialist` (Web gateway; `docs/api.md` refusals table); the
    client's retry behaviour: `ddd-module-clouddrive-specialist`.
  - "We have to go back from drive server 2.0.0 to 1.0.3 — how do we avoid losing queued jobs?" →
    `ddd-module-clouddrive-server-specialist` (Rollout / Upgrade › Rollback to 1.0.3).
  - "Can the Office converter in the drive server fill the disk or fork-bomb the node?" →
    `ddd-module-clouddrive-server-specialist` (Converter isolation, limits table); converters in general:
    `ddd-untrusted-input-specialist`.
