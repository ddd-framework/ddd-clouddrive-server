# Knowledge check 3.0.0

Version: 3.0.0
Since: v2.1.0

## Changelog entries

- PHP API: `DriveServiceCredentials::verifyAuthorizationHeader()` returns a `DriveTenantCredentialMatch` (tenant, host, kind) and `DriveServiceCredentials::readEntries()` a `DriveServiceCredentialEntries`. Code of a host kernel that calls them changes with them. — code-map › Tenants (`DriveServiceCredentials`, `DriveTenantCredentialMatch`, `DriveServiceCredentialEntries`); SKILL.md › Multi-tenant mode (Binding).
- PHP API: `DriveControlStoreService::attachMessageToLease()` takes the admission id (`$admissionId`) and answers `ATTACH_RESULT_ADMISSION_EXPIRED` when the admission is no longer valid; a subclass that overrides it changes its signature. — code-map (`DriveControlStoreService::ATTACH_RESULT_ADMISSION_EXPIRED`, `attachMessageToLease()`); `docs/operations.md` › Tenants › Job queue (fetch deadline, expired admission).
- The web gateway's slot record grows to 121 bytes (a 40-character tenant id). The container's start writes the slot file fresh; nothing to migrate. — code-map (`Gateway\DriveAdmissionSlotFile`, `RECORD_BYTES`); `docs/operations.md` › Web gateway (slot file written fresh at the start). No host step.
- A new job `DriveIngestBlobMessage` on `drive_ingest` (the scan of a completed K11 blob in multi-tenant mode). The reference kernel routes it; **a kernel of your own adds** `DDD\Domain\CloudDrive\MessageHandlers\DriveIngestBlobMessage: drive_ingest` to its Messenger routing. A consumer of 2.1.0 does not know the type and refuses such a row into `drive_failed`: in a rolling upgrade, roll the `drive_ingest` consumers before the web pods and the maintenance (the other ingest rows decode on both releases). — `docs/operations.md` › Rollout / Upgrade › 3.0.0 (consumers first, rollback order); SKILL.md › Multi-tenant mode (Queue, rollout) and troubleshooting row "`DriveIngestBlobMessage` rows in `drive_failed`"; code-map (`DriveIngestBlobMessage` → `DriveIngestBlobHandler`); `README.md` upgrade paragraph; the reference kernel's `messenger.yaml`.
- feat(tenants): tenant registry with per-entry checks (skipped entries with a reason, the others served), secrets per tenant in `<secretsRoot>/<id>/` bound to the entry by HMAC fingerprints (`resourceFingerprints`: `database`, `directDatabase`, `bucket`), server-side identity of each tenant database (pooled and direct host), reload by digest keeping the last good registry and, during a secret rotation, the previous generation. — `docs/operations.md` › Tenants › The tenant file, Skipped entries, Reload, Secrets layout; SKILL.md › Multi-tenant mode (Entries); code-map › Tenants (`DriveTenantRegistryLoader`, `DriveTenantSecretFiles`).
- feat(tenants): a credential resolves to exactly one tenant, entered before any route, command (`--tenant`, `--all-tenants`) or job; Core's database scope, cache and lock keys, the store client, scratch, the settings overlay (allowlisted keys only) and tokens (claim `tn`, key per tenant) follow the active tenant. No active tenant in multi-tenant mode fails closed (`Base.Database.requireActiveScope`). The single-tenant secrets and database values in the environment are refused there. — `docs/operations.md` › Tenants (intro, Start checks, Settings); `docs/api.md` 1.8; SKILL.md › Multi-tenant mode (Mode, Binding); code-map (`DriveTenantContextService`, `DriveTenantRequestSubscriber`, `DriveTenantCommandSubscriber`, `DriveTenantSettingsAllowlist`).
- feat(tenants): `TRANSFER` credentials (environment `<hostId>:TRANSFER:<sha256>` or the tenant file) reach only the working-copy byte routes; elsewhere 403 `TRANSFER_CREDENTIAL`. — `docs/api.md` 1.2 (`TRANSFER`); `docs/operations.md` › Environment of the service (format of `CLOUDDRIVE_SERVER_API_KEYS`, added in this pass); SKILL.md Installation step 2 and troubleshooting row 403 `TRANSFER_CREDENTIAL` (added in this pass); code-map (`DriveRequestSubscriber::TRANSFER_CREDENTIAL_PATH_PREFIX`, `DriveReasonCodes::TRANSFER_CREDENTIAL`).
- feat(tenants): job queue across tenant databases: each tenant's jobs in its own `messenger_messages` table, signed with its own key; shared consumers admitted per tenant atomically by the control store (`tenant_admissions`; reserved shares first, then least recently served within burst; live consumers by heartbeat); quarantine of a tenant on a queue after 3 job deaths within 3 × (handle deadline + 120 s) + 10 min, paused for 30 minutes (`app:drive:tenants:queue-unpause` lifts it); a breaker per tenant in the control store (3 failures in 60 s, supervisor kills of a fetch or an ack on the tenant's database count, once per admission or lease; the phase pipe and the control event mark the control store's time as the platform's, a kill there counts for nobody; a fetch whose tenant time adds up past the fetch deadline is a stall at its close, and so is a fetch whose admission expired before the attach while the tenant's own time was the larger share (once per admission; an expiry the platform's time caused counts for nobody); a control store that cannot confirm a tenant's identity costs it nothing, while the enter's statements on the tenant's database are its time, under a 3 s statement timeout, and the trust check charges each question to the side it asks; after a failed read of the store one request asks it again, the others answer from the memo) and the prober loop `app:drive:tenants:probe` (only a probe that finds the database taking writes clears the backoff). — `docs/operations.md` › Tenants › Job queue, Breaker and prober, Commands; SKILL.md › Multi-tenant mode (Queue: quarantine and breaker numbers, unpause and reset commands, added in this pass) and two troubleshooting rows (503 `TENANT_UNAVAILABLE`, `drive_queue_paused`); code-map (`DriveControlStoreService::admitTenantFetch()`, `DriveTenantBreakerService`, `DriveTenantsProbe`, `DriveTenantsQueueUnpause`, `DriveTenantsBreakerReset`).
- feat(tenants): web shares per tenant at the gateway (`shares.web`), `limits.requestsPerMinute` (APCu, per pod), `limits.maxFileBytes`, scratch reserved before it is written; every local copy reads at most the reserved bytes (a store without ranged reads, `StreamingObjectStorage`, is refused for copies and import sources). — `docs/operations.md` › Tenants › Shares, Limits, Scratch; code-map (`DriveTenantRequestRate`, `DriveTenantShare`, `DriveBlobsService::copyObjectToFileUpTo()`, `throwUnlessWholeObjectCopyAllowed()`).
- feat(tenants): one shared clamd: every scan runs in an ingest consumer (D3 and K11 queue it and answer `PENDING`; K11, F5 and F7 with `scanWaitSeconds` commit the job first, with the operation's result (a retry after a failed or cut-off wait replays it), and wait for it, at most 10 s, answering the state reached; D3 with `isQueued`, answering the blob's state now, never a `PENDING` it does not have), a tenant sees only the outcome; the scanner's words go to the platform log. — `docs/api.md` 1.8 (Scans, Scan verdicts), K11 / D3 rows; `docs/operations.md` › Tenants › Shared malware scanner; SKILL.md › Multi-tenant mode (Scans); code-map (`DriveIngestBlobMessage`, `DriveBlobsService::waitForIngestOfBlob()`, `DriveUploadsController::waitForScanOfWrittenFile()`, `DriveVersionsService::queueRescanOfBlob()`).
- fix(scans): a blob without a version whose scan failed (`SCAN_FAILED`, an EXTERNAL space's blob of K9-K11) is scanned again: K11 and the maintenance queue its ingest again, once while one waits (`DriveBlobsService::dispatchIngestOfBlobWithoutVersion()`); before, it stayed `SCAN_FAILED` for good. An ingest message carries the stamp of its dispatch and completes only that one: a message lost past `ingestLostMessageHours` that runs after its replacement was sent no longer marks the replacement handled (a message of an earlier release, without the stamp, completes as before). The stamp travels as a header of its own (`DriveIngestDispatchStamp`, signed like every stamp), not as a field of the message: jobs queued by 2.1.0 still decode, and a 2.1.0 consumer during a mixed rollout drops the stamp it does not know and runs the job as before. — code-map (`DriveBlobsService::dispatchIngestOfBlobWithoutVersion()`, `DriveIngestDispatchStamp`, `markIngestHandled()`); `docs/operations.md` › Rollout / Upgrade › 3.0.0 (the stamp a 2.1.0 consumer drops).
- feat(tenants): `/metrics` with the platform credential is the platform view (registry, breakers, queue facts of the control store; no tenant database asked: `drive_tenant_up`, `drive_tenant_breaker_open`, `drive_queue_paused`, `drive_consumers_live`, `drive_consumers_reservation_deficit`, `drive_tenant_bookkeeping_failures_total`, …), admitted by the shipped gateway for `/metrics` only; with a tenant credential the tenant's own gauges. The gateway answers a tenant waiting for its secrets 503 `TENANT_UNAVAILABLE` with `Retry-After` (its decision: `DriveGatewayAdmission`). — `docs/operations.md` › Tenants › Monitoring; `docs/api.md` 1.8 (Metrics, 503); SKILL.md › Metrics row and troubleshooting; code-map (`DriveMetricsController`, `DriveGatewayAdmission`).
- feat(tenants): `app:drive:control-store:apply` (the control store's tables with its own role, the platform's bootstrap) and `app:drive:tenants:fingerprint` (an entry's `resourceFingerprints`, a retired credential's fingerprint; prints no secret), `--all-tenants --parallel=<n>` (tenant subprocesses at once; `maintain` children share a 900 s round in whole waves, at least 60 s each and never more than `--parallel` at once: when they do not fit, the round takes longer with a warning; every tenant runs, in an order rotated by the round number the control store counts) and `app:drive:tenants:breaker-reset` (closes a tenant's breaker after the cause is fixed). The prober half-open-probes only open breakers and never opens a closed one; its hint query reads one indexed row per queue (`app:drive:schema:apply` adds the partial index `drive_messenger_delivered`). — `docs/operations.md` › Tenants › Commands, Breaker and prober, Rollout, and the Commands table (row added in this pass); SKILL.md › Multi-tenant mode; code-map (`DriveControlStoreApply`, `DriveTenantsFingerprint`, `DriveTenantCommandSubscriber::MAINTENANCE_ROUND_SECONDS`, `MAX_PARALLEL`).
- test: the process-state inventory (`tests/Kernel/ProcessStateInventoryTest.php`, `config/process-state-classification.php`) and the isolation suite with two and three tenant databases and buckets (`tests/Integration/Tenants/`). — SKILL.md › Multi-tenant mode (Process state, Tests); code-map.
- fix(queue): the job queue binds the active database scope in single-tenant mode too (a transport never keeps a connection of a scope it was created in). — code-map (`DriveDoctrineConnection::bindToActiveScope()`, wording updated in this pass with its docblock). No host step.
- Office renditions and text merges are off in multi-tenant mode whatever the settings say (their converters need a per-job sandbox not wired yet). Single-tenant unchanged. — `docs/operations.md` › Tenants (intro); `docs/api.md` 1.8 (Office renditions, text merges); SKILL.md › Multi-tenant mode (Scans).
- The tenant file is accepted as JSON or YAML (data only). — `docs/operations.md` › Tenants › The tenant file.
- `limits.webScratchBytes` is accepted and read by nothing yet: no web path writes a tenant's bytes to scratch. — `docs/operations.md` › Tenants › Scratch.
- The breaker state lives in the control store (not in a cache); a cache only mirrors it. While the control store cannot be read, a pod serves on the last state it read for at most `settings.tenants.breakerStaleServingSeconds` (default 300 s), then fails closed (every breaker open). A verified database identity is served on for the same bound; a failed store read is remembered for 5 s. The web pool needs a shared cache (APCu or Redis), else a control-store outage is a 503 at once. — `docs/operations.md` › Tenants › Breaker and prober (stale serving, shared cache) and Settings (`tenants.breakerStaleServingSeconds`).
- The test suites run the buckets on SeaweedFS (S3-compatible); a provider's guarantees are still checked with `app:drive:store-probe`. — `docs/operations.md` › Store probe (SeaweedFS of the suites); `tests/Integration/docker-compose.yml`.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveAdmissionSlotFile::isWithinTenantShare()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotRecords::countHeldByTenant()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotRecords.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotRecords::countInState()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotRecords.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionTenantShares` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionTenantShares.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobsService::MAX_SCAN_WAIT_SECONDS` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobsService::SCAN_WAIT_POLL_MICROSECONDS` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobsService::copyObjectToFileUpTo()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobsService::dispatchIngestOfBlobWithoutVersion()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobsService::findIngestDispatchedAt()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobsService::getObjectStorageSettings()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobsService::ingestCompletedBlobOfJob()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobsService::markIngestFailedForRetry()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobsService::throwUnlessWholeObjectCopyAllowed()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobsService::waitForIngestOfBlob()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveCallClaims::$tenantId` | src/Domain/CloudDrive/Entities/Server/Contexts/DriveCallClaims.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveCallClaims::CREDENTIAL_KINDS` | src/Domain/CloudDrive/Entities/Server/Contexts/DriveCallClaims.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveCallClaims::CREDENTIAL_TRANSFER` | src/Domain/CloudDrive/Entities/Server/Contexts/DriveCallClaims.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentTokensService::PLATFORM_SECRET_FILE` | src/Domain/CloudDrive/Services/Server/DriveContentTokensService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentTokensService::TENANT_CLAIM` | src/Domain/CloudDrive/Services/Server/DriveContentTokensService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreApply` | src/Symfony/Commands/CloudDrive/DriveControlStoreApply.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::ADMISSION_END_RETENTION_SECONDS` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::ATTACH_RESULT_ADMISSION_EXPIRED` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::BOOKKEEPING_HINT_EMPTY` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::BOOKKEEPING_HINT_WORK` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::MAX_PROBE_BACKOFF_EXPONENT` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::MULTI_TENANT_TABLE_NAMES` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::QUEUE_QUARANTINE_DEATHS` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::QUEUE_QUARANTINE_DEATH_MARGIN_SECONDS` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::QUEUE_QUARANTINE_SECONDS` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::QUEUE_QUARANTINE_WINDOW_EXTRA_SECONDS` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::READ_FAILURE_MEMO_KEY` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::READ_FAILURE_MEMO_SECONDS` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::READ_PROBE_LOCK_KEY` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::READ_RECOVERY_KEY` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::READ_RECOVERY_SECONDS` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::TENANT_DATABASE_MOVED_SUFFIX` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::admitTenantFetch()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveControlStoreService::advanceMaintenanceRoundNumber()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::beginStoreRead()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::buildProbeBackoffExpression()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::claimTenantDatabaseIdentity()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::closeTenantAdmission()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::closeTenantAdmissionAsStall()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::findBookkeepingFailureCounts()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::findOpenBreakerTenantIds()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::findPausedTenantIdsOfQueue()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::findTenantBreakerState()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::findTenantQueueStates()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::findTenantTrustBoundaryViolation()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::getQueueQuarantineWindowSeconds()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::getRequiredTableNames()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::isReadFailureRemembered()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::liftTenantQueuePause()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::measureLiveConsumers()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::noteStoreReadSucceeded()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::noteTenantQueueEmpty()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::noteTenantQueueWork()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::recordBookkeepingFailure()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::recordTenantBreakerFailure()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::recordTenantBreakerProbe()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreService::rememberReadFailure()` | src/Domain/CloudDrive/Services/Server/DriveControlStoreService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveControlStoreUnavailableException::$isApplicationConnectionFailure` | src/Modules/CloudDriveServer/Exceptions/DriveControlStoreUnavailableException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::DELIVERED_INDEX_LOCK_TIMEOUT_SECONDS` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::DELIVERED_INDEX_NAME` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::DIRECT_CONNECT_TIMEOUT_SECONDS` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::SQLSTATE_LOCK_NOT_AVAILABLE` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::bindToActiveScope()` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::buildDeliveredIndexStatement()` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::buildNextDueAtQuery()` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::ensureDeliveredIndex()` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::findNextAvailableAt()` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::findNextDueAtOfQueue()` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::openDirectConnectionOfActiveScope()` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineTransport::EXPIRED_ADMISSION_TENANT_SHARE` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineTransport.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineTransportFactory::DEFAULT_REDELIVER_TIMEOUT_SECONDS` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineTransportFactory.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineTransportFactory::UNBOUND_HOST` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineTransportFactory.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveGatewayAdmission` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveGatewayAdmission.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveGatewayAdmissionResult` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveGatewayAdmissionResult.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIngestBlobHandler` | src/Domain/CloudDrive/MessageHandlers/DriveIngestBlobHandler.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIngestBlobMessage` | src/Domain/CloudDrive/MessageHandlers/DriveIngestBlobMessage.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveIngestDispatchStamp` | src/Domain/CloudDrive/Services/Server/Messenger/DriveIngestDispatchStamp.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIngestVersionMessage::$ingestDispatchedAt` | src/Domain/CloudDrive/MessageHandlers/DriveIngestVersionMessage.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveMalwareScannersService::SCAN_OUTSIDE_CONSUMER_DETAIL` | src/Domain/CloudDrive/Services/Server/DriveMalwareScannersService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveMalwareScannersService::buildStoredScanDetail()` | src/Domain/CloudDrive/Services/Server/DriveMalwareScannersService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveMalwareScannersService::isIngestConsumerProcess()` | src/Domain/CloudDrive/Services/Server/DriveMalwareScannersService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveMalwareScannersService::markConsumedTransports()` | src/Domain/CloudDrive/Services/Server/DriveMalwareScannersService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveMetricsController::buildPlatformLines()` | src/Presentation/Api/Server/CloudDrive/DriveMetricsController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOperationsService::completeCurrentOperationAndCommit()` | src/Domain/CloudDrive/Services/Server/DriveOperationsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOperationsService::isCurrentOperationCompleted()` | src/Domain/CloudDrive/Services/Server/DriveOperationsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueControlEvent::$isPlatformTime` | src/Domain/CloudDrive/Entities/Server/Queue/DriveQueueControlEvent.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueuePhaseReport::$isPlatformTime` | src/Domain/CloudDrive/Entities/Server/Queue/DriveQueuePhaseReport.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueuePhaseReport::PLATFORM_TIME_MARK` | src/Domain/CloudDrive/Entities/Server/Queue/DriveQueuePhaseReport.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueReceiptStamp::$tenantId` | src/Domain/CloudDrive/Services/Server/Messenger/DriveQueueReceiptStamp.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveReasonCodes::TENANT_UNAVAILABLE` | src/Modules/CloudDriveServer/Exceptions/DriveReasonCodes.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveReasonCodes::TRANSFER_CREDENTIAL` | src/Modules/CloudDriveServer/Exceptions/DriveReasonCodes.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveRequestSubscriber::ATTRIBUTE_TENANT_UNAVAILABLE` | src/Presentation/Api/Server/CloudDrive/Security/DriveRequestSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveRequestSubscriber::METRICS_PATH` | src/Presentation/Api/Server/CloudDrive/Security/DriveRequestSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveRequestSubscriber::TRANSFER_CREDENTIAL_PATH_PREFIX` | src/Presentation/Api/Server/CloudDrive/Security/DriveRequestSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveRequestSubscriber::assertCredentialOfActiveTenant()` | src/Presentation/Api/Server/CloudDrive/Security/DriveRequestSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveRequestSubscriber::isTenantPath()` | src/Presentation/Api/Server/CloudDrive/Security/DriveRequestSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveRoute::$platformCredential` | src/Presentation/Api/Server/CloudDrive/Security/DriveRoute.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServerSettings` | src/Modules/CloudDriveServer/Tenants/DriveServerSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveServiceCredentialEntries` | src/Presentation/Api/Server/CloudDrive/Security/DriveServiceCredentialEntries.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceCredentialEntry` | src/Presentation/Api/Server/CloudDrive/Security/DriveServiceCredentialEntry.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceCredentials::AUTHORIZATION_PATTERN` | src/Presentation/Api/Server/CloudDrive/Security/DriveServiceCredentials.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceCredentials::resolveAuthorizationHeader()` | src/Presentation/Api/Server/CloudDrive/Security/DriveServiceCredentials.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSpace::getEffectiveMaxFileSizeBytes()` | src/Domain/CloudDrive/Entities/Server/Spaces/DriveSpace.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenant` | src/Modules/CloudDriveServer/Tenants/DriveTenant.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantAdmission` | src/Modules/CloudDriveServer/Tenants/DriveTenantAdmission.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantBookkeepingFailureCount` | src/Modules/CloudDriveServer/Tenants/DriveTenantBookkeepingFailureCount.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantBookkeepingFailureCounts` | src/Modules/CloudDriveServer/Tenants/DriveTenantBookkeepingFailureCounts.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantBreakerService` | src/Domain/CloudDrive/Services/Server/DriveTenantBreakerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveTenantBreakerState` | src/Modules/CloudDriveServer/Tenants/DriveTenantBreakerState.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantCommandSubscriber` | src/Symfony/Commands/CloudDrive/DriveTenantCommandSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveTenantContextKey` | src/Modules/CloudDriveServer/Tenants/DriveTenantContextKey.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantContextKeys` | src/Modules/CloudDriveServer/Tenants/DriveTenantContextKeys.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantContextService` | src/Domain/CloudDrive/Services/Server/DriveTenantContextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveTenantCredential` | src/Modules/CloudDriveServer/Tenants/DriveTenantCredential.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantCredentialMatch` | src/Modules/CloudDriveServer/Tenants/DriveTenantCredentialMatch.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantCredentials` | src/Modules/CloudDriveServer/Tenants/DriveTenantCredentials.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantDatabaseConnectionProvider` | src/Modules/CloudDriveServer/Tenants/DriveTenantDatabaseConnectionProvider.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantFingerprints` | src/Modules/CloudDriveServer/Tenants/DriveTenantFingerprints.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantHost` | src/Modules/CloudDriveServer/Tenants/DriveTenantHost.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantHosts` | src/Modules/CloudDriveServer/Tenants/DriveTenantHosts.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantIsolationException` | src/Modules/CloudDriveServer/Exceptions/DriveTenantIsolationException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantLimits` | src/Modules/CloudDriveServer/Tenants/DriveTenantLimits.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantPlatform` | src/Modules/CloudDriveServer/Tenants/DriveTenantPlatform.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantQueueSelector` | src/Modules/CloudDriveServer/Tenants/DriveTenantQueueSelector.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantQueueState` | src/Modules/CloudDriveServer/Tenants/DriveTenantQueueState.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantQueueStates` | src/Modules/CloudDriveServer/Tenants/DriveTenantQueueStates.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRegistry` | src/Modules/CloudDriveServer/Tenants/DriveTenantRegistry.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRegistryLoader` | src/Modules/CloudDriveServer/Tenants/DriveTenantRegistryLoader.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveTenantRegistrySharedState` | src/Modules/CloudDriveServer/Tenants/DriveTenantRegistrySharedState.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRequestRate` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveTenantRequestRate.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRequestSubscriber` | src/Presentation/Api/Server/CloudDrive/Security/DriveTenantRequestSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveTenantSecretFiles` | src/Modules/CloudDriveServer/Tenants/DriveTenantSecretFiles.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantSettingsAllowlist` | src/Modules/CloudDriveServer/Tenants/DriveTenantSettingsAllowlist.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantShare` | src/Modules/CloudDriveServer/Tenants/DriveTenantShare.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantShares` | src/Modules/CloudDriveServer/Tenants/DriveTenantShares.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantSkippedEntries` | src/Modules/CloudDriveServer/Tenants/DriveTenantSkippedEntries.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantSkippedEntry` | src/Modules/CloudDriveServer/Tenants/DriveTenantSkippedEntry.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantUnavailableException` | src/Modules/CloudDriveServer/Exceptions/DriveTenantUnavailableException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenants` | src/Modules/CloudDriveServer/Tenants/DriveTenants.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantsBreakerReset` | src/Symfony/Commands/CloudDrive/DriveTenantsBreakerReset.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantsFingerprint` | src/Symfony/Commands/CloudDrive/DriveTenantsFingerprint.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantsProbe` | src/Symfony/Commands/CloudDrive/DriveTenantsProbe.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantsQueueUnpause` | src/Symfony/Commands/CloudDrive/DriveTenantsQueueUnpause.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveUploadsController::waitForScanOfWrittenFile()` | src/Presentation/Api/Server/CloudDrive/DriveUploadsController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveVersionRescanResponseDto::$isQueued` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveVersionRescanResponseDto.php | left out: *ResponseDto |
| `DriveVersionsService::queueRescanOfBlob()` | src/Domain/CloudDrive/Services/Server/DriveVersionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build 3.0.0 (review of `v2.1.0..HEAD`, main at dfa5580: the changelog's `## Unreleased`,
the skill, the code map, `README.md`, `docs/operations.md`, `docs/api.md`; a sample of claims checked against the code:
quarantine 3 deaths / 30 min / window margin 120 s + 600 s (`DriveControlStoreService::QUEUE_QUARANTINE_*`), breaker
3 failures in 60 s, probe backoff 30 s to 1800 s, mirror 5 s, stale serving 300 s (`DriveTenantBreakerService`),
`Retry-After` 10 s, `legacyTokenKeysUntil` ≤ 31 days and at most one entry, `--parallel` ≤ 16, exit 75 / 124, the
900 s maintenance round, `REFUSED_ENVIRONMENT_VARIABLES`, the `TRANSFER` kind of `CLOUDDRIVE_SERVER_API_KEYS`, the
command names and arguments, the reference kernel's routing of `DriveIngestBlobMessage`, no table change of the
entities since v2.1.0 beyond the partial index). `ddd-knowledge-check release --since v2.1.0`: 150 new symbols, 149
named, 1 left out (`*ResponseDto`), 0 consistency findings.

- **Skills new or updated, `description` triggers:** `ddd-module-clouddrive-server-specialist` updated. The
  description now opens with "single- or multi-tenant" and names the tenant triggers "serving several hosts (tenant
  file, onboarding a tenant, breaker reset, queue quarantine/unpause, 503 TENANT_UNAVAILABLE, 403
  TRANSFER_CREDENTIAL)"; 1,017 of 1,024 characters, no `#`; to make room "feed:new-epoch", "operation keys",
  "converter limits" → "converter", "PgBouncer" → "pooler" and the 4xx list were shortened (their troubleshooting
  rows and `CURSOR_FROM_OTHER_EPOCH` stay). Body: metadata version 3.0.0; Installation step 2 names `TRANSFER` and
  points to multi-tenant mode; Multi-tenant mode gained the quarantine and breaker numbers, the unpause and reset
  commands, the rollout order (consumers first) and an Onboarding bullet (incl. moving a single-tenant deployment in);
  Request pipeline names the per-tenant token key and `tn`; five troubleshooting rows (503 `TENANT_UNAVAILABLE`,
  `drive_queue_paused`, a skipped entry answering 401, 403 `TRANSFER_CREDENTIAL`, `DriveIngestBlobMessage` rows in
  `drive_failed`). No new skill.
- **References and READMEs updated:** `references/code-map.md` (`bindToActiveScope()` single-tenant too,
  `DriveAdmissionSlotFile::RECORD_BYTES`); `docs/operations.md` (Environment: `TRANSFER` in the key format and a row
  for `CLOUDDRIVE_SERVER_TENANTS_FILE` saying which "required" rows hold single-tenant only; Tenants › Rollout now
  consumers first; new Tenants › Moving a single-tenant deployment in: old token secret in the platform's
  `token-signing-keys` beside `legacyTokenKeysUntil`, queues drained before the switch since the per-tenant queue key
  never verifies single-tenant rows; Commands table row for the platform commands; slot record size); `docs/api.md`
  1.2 (credentials from the tenant file) and 1.5 (per-tenant key and `tn`, pointer to 1.8); `README.md` (Core 4.1 as
  `composer.json` requires; 2.1.0 and 3.0.0 in the upgrade paragraph); `DriveDoctrineConnection::bindToActiveScope()`
  docblock. `docs/openapi.yaml`: the shared 403 and 503 responses name `TRANSFER_CREDENTIAL` and `TENANT_UNAVAILABLE` (with
  `Retry-After`); `isQueued` was already there. Its `info.version` (2.1.0) is a release field: bump with `composer.json`.
- **Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here):** Tenants ›
  Rollout listed web before the consumers, contradicting Rollout / Upgrade › 3.0.0: fixed. The skill and README still
  named client 0.11.3 / Core 3.58.0 as what the package pulls (it requires client 1.0 and Core 4.1): fixed. The
  environment table marked the single-tenant variables "yes" without the multi-tenant refusal: fixed. The code map
  called `bindToActiveScope()` multi-tenant only: fixed. No symbol renamed or removed. The client package's
  docs describe the host side, which 3.0.0 does not change (api.md 1.8: "for a host nothing changes"): nothing there.
- **`ddd-standards`:**
  - Tokens: the delivery, upload, working-copy and archive tokens stay the drive's own documented format
    (`<base64url payload>.<base64url mac>`, HMAC-SHA256, `docs/api.md` 1.5, `DriveContentTokensService`); 3.0.0 adds
    the claim `tn` and a key per tenant (`HMAC(<prefix>:<kind>:<tenant>)` of the platform's `token-signing-keys`), and
    the queue's MAC key per tenant. No new format, no new secret per feature beyond the existing one, but it is not
    `JWTPayload` with a purpose: the pre-existing deviation remains and is now extended. Raised as an open point for the
    maintainer (migrate in a later major, or record it as the drive's protocol with its own key management).
  - Secrets: tenant and platform secrets are mounted files (`<secretsRoot>/<id>/`, `platformSecretsDirectory`), not
    environment values; the standard knows env secrets only. Reasoned in operations › Secrets layout (bound by
    fingerprints, reloaded per digest); a file-secret layout is not in Core's standard: raised as an open point.
  - Settings: the platform settings of multi-tenant mode are config (`tenants.*` in the drive's settings file); the
    per-tenant overlay (`settings` of an entry, allowlisted) lives in the tenant file, a layer Core's `Config` does not
    have. `CLOUDDRIVE_SERVER_TENANTS_FILE` is a path, a platform value. Env names keep the pre-existing
    `CLOUDDRIVE_SERVER_` prefix (not `APP_` / `PLATFORM_`), unchanged since 1.0.0.
  - Foreign input: the tenant file is data only (JSON or YAML, no objects, tags or constants, 4 MiB cap), scan verdicts
    are outcome only.
- **Trigger questions** (skill picked from the listing descriptions by this session):
  - "How do I onboard a new host as a tenant of the shared drive service?" → `ddd-module-clouddrive-server-specialist`
    ("onboarding a tenant", "tenant file"; operations › Tenants › Onboarding a tenant).
  - "A tenant answers 503 TENANT_UNAVAILABLE; its database is back — how do I close the breaker?" →
    `ddd-module-clouddrive-server-specialist` ("breaker reset", "503 TENANT_UNAVAILABLE"; `app:drive:tenants:breaker-reset`).
  - "One tenant's ingest jobs stopped and drive_queue_paused is 1 — how do I unpause it?" →
    `ddd-module-clouddrive-server-specialist` ("queue quarantine/unpause"; `app:drive:tenants:queue-unpause`).
  - "In which order do I roll out the drive server 3.0.0 — schema, consumers, web?" →
    `ddd-module-clouddrive-server-specialist` ("upgrading", "deploying"; operations › Rollout / Upgrade › 3.0.0), with
    `ddd-composer-update-version` for the release itself.
  - "Which env variables must go when the drive server moves to multi-tenant mode?" →
    `ddd-module-clouddrive-server-specialist` ("CLOUDDRIVE_SERVER_* env", "tenant file").
