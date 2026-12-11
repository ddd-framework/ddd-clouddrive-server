# Knowledge check 1.1.0

Version: 1.1.0
Since: v1.0.3

## Changelog entries

- feat(queue): the rows of the `drive-doctrine://` transports are signed flat JSON. One schema per message class (`DriveQueueMessageInterface::getQueueSchema()`), a codec that builds only the known messages and stamps without their constructors (`DriveQueueJsonCodec`), an HMAC-SHA256 under a queue key derived from `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` (no new secret), a new identity stamp per send with `originUuid` (`DriveMessageIdentityStamp`), the row size read before the row (`queue.maxRowBytes`, 64 KiB), a job fetched only from the queues of its class (`DriveQueueJsonCodec::QUEUE_NAMES_BY_MESSAGE_CLASS`; `queue_name` is not signed). No PHP unserialization in a consumer. A refused row goes to `drive_failed` with `X-Drive-Refusal` (`DECODE_REFUSED`, `LEGACY_FORMAT`, `OVERSIZED`, `REPLAYED`, `REPEATED_WORKER_DEATH`) and is never deleted. **Behaviour change:** a 1.0.x row is refused by a 1.1.0 consumer (`LEGACY_FORMAT`) until `app:drive:queue:resign --convertLegacyRows` converts it; a 1.0.x consumer deletes a 1.1.0 row it reads (rollback: docs/operations.md › Rollout / Upgrade › Rollback to 1.0.3). — `docs/operations.md` › Job queue (Row format, Refusals, Admission of one message) and Rollout / Upgrade › 1.1.0 / Rollback to 1.0.3; SKILL.md row "Job queue (1.1.0)" and the `drive_failed` troubleshooting row; code-map (`DriveQueueSerializer`, `DriveQueueJsonCodec`, `DriveQueueLegacyRowDecoder` rows).
- feat(queue): control store `drive_control` (`DriveControlStoreService`: leases, deaths per `originUuid`, replay ledger, kills, heartbeats) on its own connection with a 3 s connect timeout; optional own database `PLATFORM_DB_DRIVE_CONTROL_*` (recommended, with a role of its own). Attach and completion of one message uuid are serialised (a copy never runs after its original). **Fails closed:** without a reachable control store the consumers fetch nothing (logged every 10 minutes); the 1.0.3 delivery counter stays on as a second line. `app:drive:schema:apply` creates it; `app:drive:maintain` reaps and prunes it. About 335 bytes per message. — `docs/operations.md` › Job queue (Control store, Without the control store, Control store credentials), Environment table; SKILL.md row "Job queue (1.1.0)"; code-map (`DriveControlStoreService`, `DriveDoctrineConnection` 1.1.0 part).
- feat(queue): `app:drive:queue:supervise <transport>` runs `messenger:consume` as its child with phase deadlines (FETCH / HANDLE / ACK, `queue.*DeadlineSeconds`), kill records, heartbeats (both written by a control agent child, `--controlAgent`: the deadline loop does no database I/O), restart backoff and a scratch `TMPDIR` emptied after every job (a conversion gives the converter group search access to its ancestors); a kill in ACK is no death. The consumer ends before the ack (exit 70) when a handler left a transaction open, after-commit work pending or its fail-closed reset failed. **Behaviour change:** a job that runs past its queue's handle deadline (`drive_render` 300 s, `drive_ingest` 900 s, bulk and transfer 1800 s) is killed; raise `queue.handleDeadlineSeconds` above the longest job of a queue. — `docs/operations.md` › Job queue › Supervisor, Workers, commands table; `config/system/workers.yaml`; SKILL.md row "Job queue (1.1.0)"; code-map (`DriveQueueSupervise` with its control agent, `DriveQueueWorkerSubscriber`).
- feat(queue): `app:drive:queue:resign [--dryRun]` re-signs rows of an old queue key after a key rotation, keeping their identity (`DriveQueueSerializer::encodeKeepingIdentity()`); `--convertLegacyRows` (once, at the upgrade) converts 1.0.x rows in place, `--returnLegacyRows` returns them to their queue for a rollback; rows a consumer holds are skipped. Without `--convertLegacyRows` an unsigned row is never signed. — `docs/operations.md` › Job queue › Rotating the key, Rollout / Upgrade › 1.1.0 step 4 and Rollback to 1.0.3, commands table; SKILL.md row "Job queue (1.1.0)"; code-map (`DriveQueueResign` options).
- feat(gateway): the web pod admits a call before it reads its body. nginx: limits per source and raw `Authorization`, 411 for chunked bodies, 415 for form and multipart bodies, 413 above 1 MiB (64 MiB on the four PUT byte routes), `auth_request` to a second FPM pool `admit` (`app/gateway/admit.php`, no kernel, 401 or a slot of the pod's slot file, else 429 / 503). PHP: `enable_post_data_reading = Off`, `DriveGatewaySubscriber` binds the slot to the FPM child, reads the body at 64 KiB/s or faster (408), ends a child still reading its body past its deadline (a trickle; the next admission's reconcile, SIGKILL), frees the slot in the last shutdown function; a dead child's spool files are deleted before its slot is freed, and a failed sweep keeps the slot. 14 slots of 16 children; the probes run on a pool of their own (`probe`, GET/HEAD without a body, limited). An `Authorization` header above 200 bytes is refused (401) before the limits. **Behaviour change:** JSON bodies above 1 MiB, chunked, form and multipart bodies are refused; a missing or unknown credential answers 401 before the body is read. — `docs/operations.md` › Web gateway (steps 1–5, Slot file, Spool) and Rollout / Upgrade › 1.1.0 step 3; `docs/api.md` refusals table (401, 408, 411, 413, 415, 429, 502, 503); SKILL.md row "Web gateway (1.1.0)" and the 401…503 troubleshooting row; code-map (`DriveAdmissionSlotFile`, `DriveGatewaySubscriber`).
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
| `DriveQueueRowRefusedException` | src/Modules/CloudDriveServer/Exceptions/DriveQueueRowRefusedException.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueSchema` | src/Domain/CloudDrive/Entities/Server/Queue/DriveQueueSchema.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueSerializer` | src/Domain/CloudDrive/Services/Server/Messenger/DriveQueueSerializer.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueSettings` | src/Domain/CloudDrive/Entities/Server/Queue/DriveQueueSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueSupervise` | src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueWorkerSubscriber` | src/Domain/CloudDrive/Services/Server/Messenger/DriveQueueWorkerSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v1.0.3..HEAD` (six commits `480c1da` … `4567780`),
`## Unreleased`, `docs/operations.md` › Job queue / Web gateway / Timeouts / Converter isolation, `docs/api.md`
refusals and the plan's drive 1.1.0 items, with an adversarial security review; an independent review (REJECT, eleven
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
  Separate credentials (`PLATFORM_DB_DRIVE_CONTROL_*`, a role of its own) were already supported; now documented as
  the recommended deployment, with what the default does not protect against.
- **Ledger race (major):** a copy checked while the original was handled could attach after the original's completion
  (the unique index covers only live leases). Attach (with its ledger check) and close (with its ledger entry) take one
  transaction lock per message uuid (`testACopyCheckedWhileTheOriginalIsHandledCannotAttachAfterItsCompletion`).
- **Queue not under the MAC (medium, own finding):** `queue_name` is not signed, so a database writer could move a
  signed rendition into the ingest consumers, outside the render pods' NetworkPolicy. A job is fetched only from its
  class's queues (`DriveQueueJsonCodec::QUEUE_NAMES_BY_MESSAGE_CLASS`; `testASignedJobMovedToAnotherQueueIsRefused`).
- **Watchdog on the database (blocker):** the supervisor wrote its heartbeat synchronously in the deadline loop; a
  control store connection whose backend stops answering blocked every deadline. Heartbeats and kill records now go
  through a non-blocking pipe to a control agent child (`--controlAgent`); the loop does no database I/O
  (`testAStalledControlStoreNeverHoldsTheDeadline`).
- **Byte-scale trickle (major):** PHP's read of `php://input` blocks until its chunk is complete, so a body of a byte
  every few seconds never returned to the rate check and held a slot until `request_terminate_timeout`. The slot now
  carries a body deadline (`DriveGatewaySubscriber::computeBodyDeadline()`, state `READING_BODY`) and the next
  admission's reconcile ends a child past it (image test: ended after 36 s with 502, slot free again).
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
  (web and loop back first, 1.1.0 consumers drain, signed rows in `drive_failed` retried or exported, then
  `app:drive:queue:resign --returnLegacyRows`, then 1.0.3 consumers); `testARollbackReturnsRefusedLegacyRowsToTheirQueueUnchanged`.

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

- **Gates:** full suite on PostgreSQL 18 (own compose project, torn down): 410 tests green, 6 skipped (Linux process
  tests on macOS); image test `tests/Image/gateway-and-converter-test.sh` green on an image built from this checkout
  (refusals, long credential, probes, trickle 408, byte trickle ended, 14 slots + 429, killed child's spool, the runner's
  limits, a conversion under a 0700 scratch); `ddd-knowledge-check release --since v1.0.3` green with the version
  fields set to 1.1.0 for the run.
- Skills new or updated, their `description` triggers: no new skill; `ddd-module-clouddrive-server-specialist`
  description already names signed job queue, control store, queue supervisor, web gateway, converter limits; it now
  also names a 502 before the body and rolling back to 1.0.3 (1018 characters). SKILL.md rows "Job queue (1.1.0)",
  "Web gateway (1.1.0)", the `drive_failed` and 401…503 troubleshooting rows; code-map rows for every new class,
  method and constant.
- References and READMEs updated: `docs/operations.md` (Rollout / Upgrade › 1.1.0 and Rollback to 1.0.3, Job queue,
  Web gateway, Timeouts, Converter isolation, Environment, commands, resources), `docs/api.md` (refusals),
  README (upgrade line), CHANGELOG, `config/app/CloudDrive/Server/settings.php` and `config/system/workers.yaml`
  comments.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): "Without the control
  store the queue runs as 1.0.3" (now fails closed), "1.0.3 keeps undecodable rows" (it deletes them), "two children
  always stay free for the probes" (own pool now), `resign` converting legacy rows by default, "the supervisor writes a
  heartbeat" (its control agent does); the client package documents none of these and links only to the API.
- **ddd-standards:** the queue MAC is no own token format beside the standard: Symfony's `SigningSerializer` with a
  key derived per purpose from the service's existing signing secrets (no new secret); the gateway uses the service's
  existing credential check.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "After upgrading the drive server the render queue stops draining and `drive_failed` fills with rows marked
    LEGACY_FORMAT — what was missed?" → `ddd-module-clouddrive-server-specialist` (SKILL.md `drive_failed` row;
    operations sheet › Rollout / Upgrade › 1.1.0 step 4, `--convertLegacyRows`).
  - "We rotated `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS`; what has to happen with the job queue before the old secret
    goes?" → `ddd-module-clouddrive-server-specialist` (operations sheet › Job queue › Rotating the key).
  - "The drive consumers are up but fetch nothing and the issues log says the control store is not available" →
    `ddd-module-clouddrive-server-specialist` (Job queue › Without the control store: fail closed, run
    `app:drive:schema:apply`).
  - "A render job hangs; what kills it and does it count as a death?" → `ddd-module-clouddrive-server-specialist`
    (Job queue › Supervisor); the general Messenger side: `ddd-message-handler-specialist`.
  - "The host's upload to the drive gets 429 / 408 / 502 before the body is read — what does the drive refuse and
    should we retry?" → `ddd-module-clouddrive-server-specialist` (Web gateway; `docs/api.md` refusals table); the
    client's retry behaviour: `ddd-module-clouddrive-specialist`.
  - "We have to go back from drive server 1.1.0 to 1.0.3 — how do we avoid losing queued jobs?" →
    `ddd-module-clouddrive-server-specialist` (Rollout / Upgrade › Rollback to 1.0.3).
  - "Can the Office converter in the drive server fill the disk or fork-bomb the node?" →
    `ddd-module-clouddrive-server-specialist` (Converter isolation, limits table); converters in general:
    `ddd-untrusted-input-specialist`.
