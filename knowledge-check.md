# Knowledge check 2.0.2

Version: 2.0.2
Since: v2.0.1

## Changelog entries

- fix(queue): the control store's trust check reads the roles PostgreSQL really runs the application as, not the configured login names. It opens the pooled and the direct application connection with the process's credentials (`DriveControlStoreService::APPLICATION_CONNECTION_NAMES`, as Core opens them) and checks their `session_user` and `current_user` (behind a pooler's `user=` mapping: the backend role), plus the login name when a role of that name exists on the store's server, each with every role it can act as. 2.0.1 checked `PLATFORM_DB_DEFAULT_USER` / `_DIRECT_USER` by name and let a name missing on the store's server pass. A boundary that cannot be proved fails closed with the new reason `CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED` (`DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED`): an application connection that cannot be opened or asked, an effective role missing on a server the connection reaches, and a connection to **another server** than the store (`pg_control_system()` system identifier, `DriveControlStoreService::findServerIdentity()`; unreadable counts as another server) unless the operator asserts `controlStore.applicationCredentialsCannotReachControlServer` (`DriveControlStoreService::SEPARATE_SERVER_ASSERTION_SETTING`); with it, the effective roles that exist on the store's server are still checked; no application connection in the environment at all (`PLATFORM_DB_DEFAULT_HOST` and `_DIRECT_HOST` empty) fails closed the same way. `pg_write_all_data`, owning the store's sequence or UPDATE on it (`setval`) count as violations, CREATEROLE stays one; owning the drive's database, CREATE on it, `pg_read_all_data` and BYPASSRLS (no row security on the store) do not. `DriveControlStoreService::getApplicationRoleNames()` is deprecated (unused by the check), `PLATFORM_DB_DEFAULT_DIRECT_USER` is no longer read by it. — `docs/operations.md` › Job queue › Control store role, Control store alerts, Rollout / Upgrade (2.0.2); `config/app/CloudDrive/Server/settings.php` (`controlStore.applicationCredentialsCannotReachControlServer`); `DriveControlStoreService` class docblock and `findTrustBoundaryViolation()`; SKILL.md row "Job queue (2.0.0)" and the two "consumers fetch nothing" troubleshooting rows (violation list: the sequence, no application connection, BYPASSRLS not counted); code-map (`DriveControlStoreService`, `DriveControlStoreUnavailableException`).
- fix(queue): lease fencing. A row is taken over on the spot only when the first lease is past its deadline **and** its consumer has no fresh heartbeat (a supervisor that still beats ends its child and its next child records the death). The lease id is the fencing token (one open lease per uuid, a closed lease never reopens): an ack or reject closes the lease only while it is open, in the transaction that writes the ledger, else `DriveQueueLeaseLostException` and nothing is recorded or deleted (`DriveControlStoreService::closeLease()`, `DriveControlStoreService::isLeaseLive()`); a superseded worker's sends (follow-up jobs, Symfony's retry, the failure copy) are refused (`DriveDoctrineTransport::send()`), its consumer ends before the retry and the ack (`DriveQueueWorkerSubscriber::findLostLeaseRefusal()`, exit 70), and its drive writes stop at `DriveQueueConsumerService::assertCurrentLeaseIsLive()`: before a drive transaction commits, before a job starts, at the progress points of long work (`DriveOperationsService::extendLeaseOfCurrentOperation()`), before an ingest releases its version and before a rendition is stored. Remaining at-least-once windows, documented: a worker that dies between its business commit and its ack, and a takeover between a write check and its commit (two databases; the ack is fenced atomically). — `docs/operations.md` › Job queue › Lease fencing, Rollout / Upgrade (2.0.2: rolling switch, 2.0.1 consumers unfenced), Failed jobs (reap on the spot); `DriveQueueConsumerService::assertCurrentLeaseIsLive()`, `DriveControlStoreService::closeLease()` / `isLeaseLive()`, `DriveQueueLeaseLostException` docblocks; SKILL.md row "Job queue (2.0.0)" and the `DriveQueueLeaseLostException` troubleshooting row; code-map (`DriveControlStoreService`, `DriveQueueConsumerService`, `DriveDoctrineTransport`, `DriveQueueWorkerSubscriber`, `DriveTransactionsService`).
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

Done by a session that did not build 2.0.2 (review of `v2.0.1..HEAD`, commits 9d1188f, e56e3ad, 3de737b, plus its own
follow-up fix 69fbd84). `ddd-knowledge-check release --since v2.0.1`: 15 new symbols, 15 named, 0 consistency
findings. The follow-up adds no public symbol (`findRoleWideViolation()` / `findRoleViolation()` are protected).

- **Skills new or updated, `description` triggers:** `ddd-module-clouddrive-server-specialist` updated (row "Job queue
  (2.0.0)": effective roles, the violation list now with the store's sequence and without BYPASSRLS, no application
  connection fails closed, `CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED`, the operator's assertion, lease fencing,
  discard of OVERSIZED rows and `--deleteUnverified`; row "Web gateway (2.0.0)": checked slot writes; the
  troubleshooting rows for `CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED`, `DriveQueueLeaseLostException` / exit 70 and
  "discard-failed exits 1"). The description is at its 1,024-character limit and stays as it is: its triggers
  "consumers fetch nothing (CONTROL_STORE_*)", "rows in drive_failed", "a consumer killed" and "PgBouncer" reach every
  2.0.2 case (checked with the trigger questions below). No new skill.
- **References and READMEs:** `references/code-map.md` (trust check, fencing, serializer, transport, subscriber,
  transactions, slot file, discard outcomes; `findRoleViolation()` now names the sequence, the BYPASSRLS mention
  removed); `docs/operations.md` (Rollout / Upgrade 2.0.2 incl. the rolling switch from 2.0.1; Job queue › Control
  store role, Lease fencing, Control store alerts, Failed jobs › Discarding; Web gateway › Slot file; Commands);
  `README.md` upgrade paragraph (switch the consumers together); `config/app/CloudDrive/Server/settings.php`
  (`controlStore.applicationCredentialsCannotReachControlServer`); `CHANGELOG.md` `## Unreleased` with seven host
  steps.
- **Stale knowledge removed:** "no BYPASSRLS (from 2.0.2)" (operations › Control store role, SKILL row, code map,
  changelog) replaced by "BYPASSRLS is no violation" with the reason; "a missing application host skips the check"
  (implicit in 3de737b) replaced by the fail-closed rule; "Lease fencing: no step" in the 2.0.2 rollout replaced by the
  rolling-switch note (2.0.1 consumers are neither fenced nor wait for the heartbeat). The trust check by login names,
  "a role not on the store's server passes", and "a row verifying under no key is deleted" were already replaced by the
  building session; checked, nothing left. `getApplicationRoleNames()` stays, deprecated, documented so. The client
  package does not describe the control store: nothing to change there.
- **`ddd-standards`:** no own variant of a standard. The queue MAC stays the existing derived-key HMAC of 2.0.0 (no
  new token or link format, no secret per feature); the new setting is a config key read with `Config::get()`, no env
  variable; foreign input (failed rows) is authenticated before it is trusted.
- **Trigger questions** (skill picked from the listing descriptions by this session):
  - "After the drive server update to 2.0.2 the consumers fetch nothing, CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED; our
    control store runs on its own PostgreSQL." → `ddd-module-clouddrive-server-specialist` ("consumers fetch nothing
    (CONTROL_STORE_*)").
  - "Our drive app role owns the database and has BYPASSRLS on a managed PostgreSQL: will the control store trust it?"
    → `ddd-module-clouddrive-server-specialist` (control store role, "upgrading").
  - "The issues log shows DriveQueueLeaseLostException and a drive consumer exited 70." →
    `ddd-module-clouddrive-server-specialist` ("a consumer killed").
  - "Can we roll the 2.0.2 consumers one by one next to the 2.0.1 ones?" → `ddd-module-clouddrive-server-specialist`
    ("upgrading"; operations › Rollout 2.0.2).
  - "app:drive:queue:discard-failed exits 1 and says rows were kept." → `ddd-module-clouddrive-server-specialist`
    ("rows in drive_failed").
  - "The drive web pod answers 503 at admission after its disk filled up." → `ddd-module-clouddrive-server-specialist`
    ("web gateway").
- **Review round (this session):** fail-open paths and fencing, the host shape, CREATEROLE / BYPASSRLS, the upgrade
  from 2.0.1, the docs. Fixed in 69fbd84 with tests in `ControlStoreTrustBoundaryTest`: the store's sequence was not
  checked (owner or UPDATE = `setval`); no application connection configured passed the check; BYPASSRLS refused
  hosts for no right on the store. CREATEROLE stays a violation on every version (a real escalation on PostgreSQL 15;
  from 16 an ADMIN option already shows as membership). Docs: the rolling switch from 2.0.1. Tests: unit 207, kernel
  28, integration 231 directly and through PgBouncer (transaction mode), all green.
