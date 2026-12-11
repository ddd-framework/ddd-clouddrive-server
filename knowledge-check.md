# Knowledge check 2.0.2

Version: 2.0.2
Since: v2.0.1

## Changelog entries

- fix(queue): the control store's trust check reads the roles PostgreSQL really runs the application as, not the configured login names. It opens the pooled and the direct application connection with the process's credentials (`DriveControlStoreService::APPLICATION_CONNECTION_NAMES`, as Core opens them) and checks their `session_user` and `current_user` (behind a pooler's `user=` mapping: the backend role), plus the login name when a role of that name exists on the store's server, each with every role it can act as. 2.0.1 checked `PLATFORM_DB_DEFAULT_USER` / `_DIRECT_USER` by name and let a name missing on the store's server pass. A boundary that cannot be proved fails closed with the new reason `CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED` (`DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED`): an application connection that cannot be opened or asked, an effective role missing on a server the connection reaches, and a connection to **another server** than the store (`pg_control_system()` system identifier, `DriveControlStoreService::findServerIdentity()`; unreadable counts as another server) unless the operator asserts `controlStore.applicationCredentialsCannotReachControlServer` (`DriveControlStoreService::SEPARATE_SERVER_ASSERTION_SETTING`); with it, the effective roles that exist on the store's server are still checked. `pg_write_all_data` and BYPASSRLS count as violations; owning the drive's database, CREATE on it and `pg_read_all_data` do not. `DriveControlStoreService::getApplicationRoleNames()` is deprecated (unused by the check), `PLATFORM_DB_DEFAULT_DIRECT_USER` is no longer read by it. — `docs/operations.md` › Job queue › Control store role, Control store alerts, Rollout / Upgrade (2.0.2); `config/app/CloudDrive/Server/settings.php` (`controlStore.applicationCredentialsCannotReachControlServer`); `DriveControlStoreService` class docblock and `findTrustBoundaryViolation()`; SKILL.md row "Job queue (2.0.0)" and the two "consumers fetch nothing" troubleshooting rows; code-map (`DriveControlStoreService`, `DriveControlStoreUnavailableException`).
- fix(queue): lease fencing. A row is taken over on the spot only when the first lease is past its deadline **and** its consumer has no fresh heartbeat (a supervisor that still beats ends its child and its next child records the death). The lease id is the fencing token (one open lease per uuid, a closed lease never reopens): an ack or reject closes the lease only while it is open, in the transaction that writes the ledger, else `DriveQueueLeaseLostException` and nothing is recorded or deleted (`DriveControlStoreService::closeLease()`, `DriveControlStoreService::isLeaseLive()`); a superseded worker's sends (follow-up jobs, Symfony's retry, the failure copy) are refused (`DriveDoctrineTransport::send()`), its consumer ends before the retry and the ack (`DriveQueueWorkerSubscriber::findLostLeaseRefusal()`, exit 70), and its drive writes stop at `DriveQueueConsumerService::assertCurrentLeaseIsLive()`: before a drive transaction commits, before a job starts, at the progress points of long work (`DriveOperationsService::extendLeaseOfCurrentOperation()`), before an ingest releases its version and before a rendition is stored. Remaining at-least-once windows, documented: a worker that dies between its business commit and its ack, and a takeover between a write check and its commit (two databases; the ack is fenced atomically). — `docs/operations.md` › Job queue › Lease fencing, Failed jobs (reap on the spot); `DriveQueueConsumerService::assertCurrentLeaseIsLive()`, `DriveControlStoreService::closeLease()` / `isLeaseLive()`, `DriveQueueLeaseLostException` docblocks; SKILL.md row "Job queue (2.0.0)" and the `DriveQueueLeaseLostException` troubleshooting row; code-map (`DriveControlStoreService`, `DriveQueueConsumerService`, `DriveDoctrineTransport`, `DriveQueueWorkerSubscriber`, `DriveTransactionsService`).
- fix(queue): `app:drive:queue:discard-failed` no longer deletes an authentic job without a ledger entry. A row the decode refuses for its size or an added unsigned header (`OVERSIZED`) whose signed part verifies is discarded with its uuid in the ledger (`DriveQueueSerializer::authenticateIdentityOfRow()`); before, it was deleted as "can never run" while a stored copy without the header stayed runnable. A row whose identity cannot be authenticated is kept and reported (`DriveQueueDiscardFailed::OUTCOME_KEPT_UNVERIFIED`, exit 1); `--deleteUnverified` deletes such rows, reported as deleted without a ledger entry. — `docs/operations.md` › Job queue › Failed jobs › Discarding, Commands; `DriveQueueDiscardFailed` and `DriveQueueSerializer::authenticateIdentityOfRow()` docblocks; SKILL.md row "Job queue (2.0.0)" and the discard troubleshooting row; code-map (`DriveQueueSerializer`, `DriveQueueDiscardFailed` outcomes).
- fix(gateway): every write of the admission slot file is checked (`DriveAdmissionSlotFile::writeRecordsInPlace()`): all bytes written (a short write is continued, one without progress fails), flushed and the file cut to its records; a failing step throws `DriveAdmissionUnavailableException` (admit: 503; bind: refused). 2.0.1 ignored the return values of `fwrite`, `fflush` and `ftruncate`, so a failed write left the slot FREE while the admission and the bind answered success: one slot could admit twice. A record a failed write left half written fails its checksum and counts as occupied. — `docs/operations.md` › Web gateway › Slot file; `DriveAdmissionSlotFile` class docblock and `writeRecordsInPlace()`; SKILL.md row "Web gateway (2.0.0)"; code-map (`Gateway\DriveAdmissionSlotFile`).
- docs: `docs/operations.md` › Job queue › Control store role (effective roles, what is not a violation, fail closed, the operator's assertion), › Lease fencing (new), › Control store alerts (the new reason), › Failed jobs › Discarding, › Web gateway › Slot file, › Rollout / Upgrade (2.0.2), Commands; the skill and its code map. — `docs/operations.md` (the sections named); SKILL.md and `references/code-map.md`; `README.md` upgrade paragraph.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveControlStoreService::APPLICATION_CONNECTION_DEFAULT` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::APPLICATION_CONNECTION_DIRECT` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::APPLICATION_CONNECTION_NAMES` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::SEPARATE_SERVER_ASSERTION_SETTING` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::findServerIdentity()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::isLeaseLive()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreUnavailableException::$reasonDetail` | src/Modules/CloudDriveServer/Exceptions/DriveControlStoreUnavailableException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED` | src/Modules/CloudDriveServer/Exceptions/DriveControlStoreUnavailableException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueConsumerService::assertCurrentLeaseIsLive()` | src/Domain/CloudDrive/Services/Server/DriveQueueConsumerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueConsumerService::assertLeaseOfCurrentJobIsLive()` | src/Domain/CloudDrive/Services/Server/DriveQueueConsumerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueDiscardFailed::OUTCOME_KEPT_UNVERIFIED` | src/Symfony/Commands/CloudDrive/DriveQueueDiscardFailed.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueLeaseLostException` | src/Modules/CloudDriveServer/Exceptions/DriveQueueLeaseLostException.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueSerializer::SIGNED_ROW_HEADER_NAMES` | src/Domain/CloudDrive/Services/Server/Messenger/DriveQueueSerializer.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueSerializer::authenticateIdentityOfRow()` | src/Domain/CloudDrive/Services/Server/Messenger/DriveQueueSerializer.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueWorkerSubscriber::findLostLeaseRefusal()` | src/Domain/CloudDrive/Services/Server/Messenger/DriveQueueWorkerSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

**Filled in by the session that built the change; the pass by a fresh session is still owed before the tag.**
`ddd-knowledge-check release --since v2.0.1`: 15 new symbols, 15 named, 0 consistency findings.

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` updated (row "Job
  queue (2.0.0)": effective roles of the trust check, `CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED`, the operator's
  assertion, lease fencing, the discard of OVERSIZED rows and `--deleteUnverified`; row "Web gateway (2.0.0)": checked
  slot writes; troubleshooting rows "consumers fetch nothing after the update to 2.0.2, `CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED`",
  "issues log `DriveQueueLeaseLostException`, a consumer exits 70", "`app:drive:queue:discard-failed` exits 1 'kept
  (not discarded)'", and the extended "control store … not available" row). The description (at its 1,024-character
  limit) is unchanged: these cases are reached through "consumers fetch nothing (CONTROL_STORE_*)", "rows in
  drive_failed", "a consumer killed" and "PgBouncer".
- References and READMEs updated: `references/code-map.md` (`DriveControlStoreService` trust check and fencing,
  `DriveQueueConsumerService` fencing, `DriveDoctrineTransport`, `DriveQueueWorkerSubscriber`, `DriveQueueSerializer`,
  `DriveTransactionsService`, `DriveAdmissionSlotFile`, `DriveQueueDiscardFailed` outcomes, the exceptions);
  `docs/operations.md` (Rollout / Upgrade 2.0.2 with host steps; Job queue › Control store role, Lease fencing (new),
  Control store alerts, Failed jobs › Discarding, the reap-on-the-spot sentence, settings; Web gateway › Slot file;
  Commands); `README.md` (upgrade paragraph); `config/app/CloudDrive/Server/settings.php` (the new
  `controlStore.applicationCredentialsCannotReachControlServer` with its comment); `CHANGELOG.md` `## Unreleased`
  with host steps.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): "a role that is not on
  the store's server passes" (operations, Control store role) replaced by the fail-closed rules; the trust check by
  `PLATFORM_DB_DEFAULT_USER` / `PLATFORM_DB_DEFAULT_DIRECT_USER` names (operations, the service's class docblock, the
  2.0.0 rollout step) replaced by the effective roles; "a row that verifies under no key … is deleted without an
  entry" (operations › Discarding, the command's docblock) replaced; "reaped on the spot" now names the heartbeat
  condition. `DriveControlStoreService::getApplicationRoleNames()` stays, deprecated. No symbol renamed. The client
  package does not describe the control store or the queue: nothing to change there.
- Trigger questions (1–2 per feature, a fresh session picks the right skill): trust check: "after updating the drive
  server to 2.0.2 the consumers fetch nothing with CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED, our control store is on a
  separate PostgreSQL", "does the drive's control store check accept an application role that owns the database?";
  fencing: "the issues log shows DriveQueueLeaseLostException and a drive consumer exited 70";
  discard: "app:drive:queue:discard-failed exits 1 and says rows were kept"; gateway: "the web pod answers 503 from the
  admission after the disk filled up".
- Review round: the four findings of the external review of 2.0.1 (trust check by login names, expired lease taken
  over while its worker runs, discard of oversized authentic rows, unchecked slot writes), each confirmed against the
  code and fixed with tests; a peer brief on the host shape (database-owning application role, `pg_read_all_data`,
  PgBouncer without `user=` mapping) is covered by
  `ControlStoreTrustBoundaryTest::testADatabaseOwningApplicationRoleWithReadAccessIsTrustedAndEveryWritePathIsRefused`.
