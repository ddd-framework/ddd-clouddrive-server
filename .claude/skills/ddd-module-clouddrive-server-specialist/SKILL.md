---
name: ddd-module-clouddrive-server-specialist
description: "Installs, runs, extends mgamadeus/ddd-clouddrive-server, single- or multi-tenant: image, clamd, converter, signed job queue, control store role, queue supervisor, web gateway, CLOUDDRIVE_SERVER_* env, excludedTables, app:drive:schema:apply first, workers, app:drive:maintain, reconcile, store-probe, import-0.9, import-objects, probes, /metrics, pooler, EdDSA contexts, tokens, transfers, scanners, system folders, ZIP, version trash. Use when deploying, upgrading, lists 500 after a rollout, rotating a secret, adding a route or scanner, a 401 CONTEXT_*/CREDENTIAL_*, a 403 TOKEN_*, a 408/411/413/415/429/502 before the body, a 409 NODE_LOCKED_BY_TRANSFER or CURSOR_FROM_OTHER_EPOCH, a 400 ARCHIVE_LIMIT_EXCEEDED, VERSION_IS_*, NAME_UNSAFE_CHARACTERS, a 404 CONTENT_OBJECT_MISSING, rows in drive_failed, a consumer killed, consumers fetch nothing (CONTROL_STORE_*), or serving several hosts (tenant file, onboarding a tenant, breaker reset, queue quarantine/unpause, 503 TENANT_UNAVAILABLE, 403 TRANSFER_CREDENTIAL)."
metadata:
  author: mgamadeus
  version: 3.0.2
  framework: mgamadeus/ddd-clouddrive-server >= 0.1.0
---

# DDD CloudDrive Server Specialist

The drive as its own HTTP service: metadata in its own PostgreSQL database, bytes in its own S3-compatible bucket,
malware scan, Office renditions, SVG sanitising, ingest and maintenance. Hosts reach it through the client
`mgamadeus/ddd-clouddrive` (skill `ddd-module-clouddrive-specialist`; hosts on 0.15.0 or later from service 0.5.0,
this package requires client 1.0 for the shared classes and Core 4.1). `docs/api.md` is the API (routes, access,
tokens, data shapes, semantics; twin `docs/openapi.yaml`), `docs/operations.md` the operations sheet, `AGENTS.md` the
code rules, [references/code-map.md](references/code-map.md) the classes.

## Installation

**As an image (the normal way).** The release workflow builds `ghcr.io/ddd-framework/ddd-clouddrive-server:<version>`
(tag = package version, `APP_RELEASE` = version) from `Dockerfile`: the reference kernel `app/`, PHP 8.3 with Imagick,
nginx + php-fpm on 8080, LibreOffice and fonts. One image for every role (`php-fpm`, `nginx`, `web` for a local run,
`php app/bin/console …` for workers and jobs).

1. Create an own PostgreSQL database (15 or later, built with ICU: `NULLS NOT DISTINCT` on the `DriveNodes` name
   index, the ICU collation `ddd_ci_ai`) and role (owner of the database; no superuser needed; the epoch's
   `pg_control_system()`, `pg_current_wal_insert_lsn()`, `pg_walfile_name()` executable, as by default), a pooler
   pool where one exists, a bucket, and run clamd beside the service.
2. Set the environment of `docs/operations.md` › Environment of the service: database `PLATFORM_DB_DEFAULT_*`
   (pooled and direct host), `PLATFORM_STORAGE_CLOUDDRIVE_*`, `CLOUDDRIVE_SERVER_API_KEYS` (SHA-256 hashes),
   `CLOUDDRIVE_CONTEXT_PUBLIC_KEYS` (Ed25519 public keys), `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS`,
   `CLOUDDRIVE_SERVER_CLAMD_URL` (`ClamdDriveMalwareScannerService::ADDRESS_ENV_NAME`),
   `CLOUDDRIVE_SERVER_TRUSTED_PROXIES`; credentials of kind `TRANSFER` reach only the working-copy byte routes
   (403 `TRANSFER_CREDENTIAL` elsewhere). Several hosts on one deployment: multi-tenant mode below (the tenant file
   replaces the database, key and token variables). Settings (store driver and prefix, scanner, async ingest and transfer, ZIP
   download limits `archives.maxFiles` / `maxTotalBytes`, default 5000 files / 10 GiB) are config only, never env. Formats: operations sheet › Keys and credentials.
   Names of 1.0.0; no name from before is read beside them (`renames.json`, kind `envVar`; Core's renames of the
   `PLATFORM_*` names in Core's map). The stages `test` / `test-async-ingest` of `app/config/app/@stages/` are the
   suites' (`APP_STAGE=test`), never a deployment's.
3. Check the bucket once: `php app/bin/console app:drive:store-probe` (exit 1 = a required guarantee is missing).
4. **Per release, schema first (binding):** build the new image, run `app:drive:schema:apply --dryRun`, then
   `app:drive:schema:apply`, both **with the new image** (direct host, database owner); only then switch the
   deployments. Reversed, every list answers 500 from 0.2.0 on (the ICU collation `drive_natural` of the list order
   does not exist yet), and from 0.3.0 every version read and write fails (the columns `DriveFileVersions.trashedAt` /
   `trashedByPrincipalKey` do not exist yet); 0.5.0 changes no table (its apply only drops `DriveBlobs.isScanSkipped`,
   a column of unreleased 0.5.0 builds, where `information_schema.columns` lists it, under a 5 s `lock_timeout`).
   Before 0.5.0 also: every host on client 0.15.0 or later, and a person's root folder `work` or `.agent` renamed.
   Operations sheet › Rollout / Upgrade.
5. Start the consumers and the `drive-maintain` loop of `config/system/workers.yaml` (fixed replicas).
6. Hand each host its credential, `hostId` and `kid`; its context public key goes into `CLOUDDRIVE_CONTEXT_PUBLIC_KEYS`.
7. No ingress. Network policy admits the host's pods, the sandbox transfer proxy and monitoring to 8080. A host in
   `x-accel` mode adds the internal nginx location of `docs/api.md` 1.7 (it sets the credential).
8. Host configuration files (`settings.php`, `spaceKinds.php`, `typePolicies.php`) are mounted read-only into
   `app/config/app/CloudDrive/Server/`; a mounted file replaces the package file of the same name whole.

**As a module in a kernel of your own.** `composer require mgamadeus/ddd-clouddrive-server` (pulls the client 1.0 and Core
4.1). Extend `CloudDriveServerKernel` or copy what it does: register `CloudDriveModule` and `CloudDriveServerModule`,
import the package's `config/services.yaml` (client class → server class map; without it `newInstance()` builds the
client class). Copy from `app/config/`: `app/Base/Repo/database.php` (the whole `excludedTables` list: a module cannot
bring it), `app/Common/Workers.php` (`definitionFile`), the Messenger transports (`drive-doctrine://`, `use_notify`
off) and routes of `symfony/default/`. The kernel tests (`ExcludedTablesTest`, `WorkerDefinitionFileTest`) show what
must hold. PostgreSQL 15 or later only.

**excludedTables.** The service's schema is its drive tables, `messenger_messages` and `Worker*`. The reference kernel
leaves out (by entity class) the client's mirror tables (`DriveExternalSpaces`, `DriveExternalItems`,
`DriveExternalRenditions`), the client's host tables (`DriveOutboxEntries`, `DriveFeedConsumerCursors`) and the Core
tables it does not use (`Accounts`, `Roles`, `LoginTokens`, `Crons`, `CronExecutions`, `Issues`, `IssueGroups`,
`IssuesJobStates`, `EncryptionScopes`, `EncryptionScopePasswords`, `CacheScopeInvalidations`). A left-out table is
ignored by the diff, never dropped.

## Operation

| Topic | Where / what |
|---|---|
| Upgrade | new image → `app:drive:schema:apply --dryRun` → `app:drive:schema:apply` (new image) → only then the deployments; additive and idempotent (0.2.0: collation `drive_natural`, table `DriveArchives`, index `DriveNodes (driveSpaceId, createdByPrincipalKey)`; 0.3.0: nullable `DriveFileVersions.trashedAt` / `trashedByPrincipalKey`, indexes `DriveFileVersions (driveSpaceId, trashedAt)` and `(trashedAt)`; 0.4.0: nullable picture facts `imageWidth`, `imageHeight`, `aiImageKind` on `DriveBlobs` and `DriveNodes`; 0.5.0: no table change (drops the development column `DriveBlobs.isScanSkipped` where an unreleased build made it, `DriveSchemaApply::WITHDRAWN_DEVELOPMENT_COLUMNS`), and before it every host on client 0.15.0 or later, a person's root folder `work` / `.agent` renamed; 0.5.1: index `DriveBlobs (state, scanLimitBytes, id)` of the maintenance's unrecorded-blob pass, the code runs before it exists, DDL `app:entity:show-sql DriveBlob`). Back to an older image: switch the deployments back and leave the schema; never the older image's schema apply on the newer schema (it wants to drop the newer columns, `--allowDestructive` would delete the version trash state) |
| Probes | `GET /healthz`, `GET /readyz` (database), JSON through nginx and FPM, no credential (web pods; `/readyz` never depends on the control store, the web side does not use it); consumer pods: `app:drive:queue:check-control-store` as exec readiness probe (`DriveQueueCheckControlStore`: `CONTROL_STORE_AVAILABLE` exit 0, else `<reasonCode>: <detail>` exit 1, no issues log) |
| Metrics | `GET /metrics` (L4): Prometheus text, credential without context (READ_ONLY is enough); queues incl. `drive_failed` (`drive_messenger_messages`, and `drive_queue_oldest_age_seconds`: age of the oldest message ready for a consumer, 0 when none), scanner up and signature age, stale transfers |
| Status | `GET /api/drive/system/status` (L1): credential plus SYSTEM context (the host's health section) |
| Release | `X-App-Release` on every PHP answer (`APP_RELEASE`, `dev` without one) |
| Workers | `drive_ingest` (2), `drive_ingest_bulk` (1), `drive_render` (1), `drive_transfer` (1), loop `drive-maintain` every 900 s; `app:workers:check` reads the list |
| System folders | `systemFolders` of `CloudDrive.Server.settings`: `work` (7 days, `scan` false), `.agent` (no expiry, `scan` true; the agent's hidden material); root folders of those names and all below them carry `isSystem` (hidden; scanned by the folder's `scan`, `DriveNodesService::isContentScannedAt()`, below a folder no longer configured always, a third party's content (`isContentUntrusted`, kept by copies) always, `DriveVersionsService::isScanRequiredForVersion()`; decided when the ingest runs: scanned when any node that shows the blob lies where scanning is required, `findNodeIdsShowingBlobWhereContentIsScanned()`; only a blob with a scan record, `scanLimitBytes`, is reused by SHA-256, `DriveBlobsService::buildRecordedScanCondition()`); a move into one marks the node and its subtree and, into a folder with an expiry, restarts its clock (`restartSystemFolderExpiryOfSubtree()`), a move out unmarks them and scans what has no scan record (`unmarkSubtreeLeavingSystemFolder()`, `requeueUnscannedBlobsOfNodes()`; one transaction, the ingest sent after the commit, a failed send left to the lost-ingest pass; the move locks those blobs, also PENDING ones, and the worker's check after a release without the scan takes the same lock, `requeueReleasedUnscannedBlobIfShownWhereContentIsScanned()`); a restore from the trash (C13, G3, D7) decides like a move (to the root out of a trashed system folder: unmarked and scanned; where content is scanned: what has no scan record is scanned); `app:drive:maintain` marks unmarked ones (`DriveMaintenanceService::markUnmarkedSystemFolderNodes()`, idempotent, never `externalDrive`) and expires files per folder (`expireSystemFolderFiles()`, null = never); `DriveSystemFolderSettingsList::fromConfig()` (`docs/api.md` 4.13) |
| Maintenance | `app:drive:maintain [--dryRun]`: system folders (mark, expire per folder), trash (trashed files and versions in the trash on their own after `trashRetentionDays`), retention (`keptVersions`, `versionRetentionDays`; never a trashed version), rescans, released blobs without a scan record shown outside `work/` back into the scan (`scanReleasedBlobsWithoutScanRecord()`, at most 200 per run, skipped with the scanner `none` and with a scanner that announces no limit up front (`DriveSizeLimitedMalwareScanner`): then the leftovers stay unscanned, host step in `docs/operations.md` › Rollout), blob and upload-attempt sweep, abandoned PENDING blobs (a completed upload or copy whose file was never written, no version or working-copy entry, untouched for `unfinishedUploadExpiryHours`; `sweepAbandonedPendingBlobs()`, ≤ 500 per run, `FOR UPDATE SKIP LOCKED`, object first, quota freed), multipart aborts, operation keys, contexts, stale transfers, expired ZIP downloads (`DriveArchives`), the job queue's control store (reap, prune; unavailable: a line with its reason code, exit 0). Its ingest dispatch lock key carries the active database scope (`DriveMaintenanceService::buildIngestDispatchLockKey()`: 16 hex characters of Core's scope prefix, unchanged without a scope): tenants are separated by the key, never by clearing the cache |
| Lists | C1 / C3 orders `name` (natural, `drive_natural`), `created`, `updated`, `size`, `kind`, `extension`, `status`, `uploader`; filters `families` (incl. CODE, AUDIO; between TEXT and CODE the extension decides over a textual type, so `notes.md` sniffed as `text/html` is TEXT: `DriveFileFamily`, SQL and items agree), `updatedFrom` / `updatedTo`, `uploadedBy`, `origin` (the node's origin, comma list of UPLOAD, AGENT, COPY, IMPORT, MIGRATED, else 400; recursive: files only; no `approximateTotalCount`, as every filter); items carry `origin` / `currentVersionOrigin` (null for folders; 4.11); C18 uploaders, C19 file counts per family; `recursive` with `folderNodeId` = the folder's subtree; `includeSystem` (`work/`, `.agent/`) honoured for every caller, not given = shown only with MANAGE, also by the searches C3 and C4 (C4 per space; before 0.5.0 they never showed them) (`docs/api.md` 4.8, 4.13) |
| ZIP downloads | E5 / K18 prepare a `DriveArchives` row, E6 the host's delivery, E7 streams the stored ZIP (exact `Content-Length`); limits `archives` of `CloudDrive.Server.settings` (`maxFiles` 5000, `maxTotalBytes` 10 GiB, `maxSelection` 500, `lifetimeSeconds` 900); left-out files in `_not-included.txt` (`docs/api.md` 4.9) |
| Node names | one character rule for every new or changed name (`DriveNodesService::requireNameWithoutUnsafeCharacters()`, `DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN` of `Entities\Server\Nodes\DriveNode`): C0/C1 controls, text-direction controls (U+200E, U+200F, U+061C, U+202A–U+202E, U+2066–U+2069), U+2028 / U+2029, invisible characters (U+200B, U+2060, U+FEFF, U+180E), tag characters (U+E0000–U+E007F) and a name of joiners only answer 400 `NAME_UNSAFE_CHARACTERS`; the joiners U+200C / U+200D inside a name and U+FE0E / U+FE0F are allowed (a G6 skip code too); stored names list, download, move, restore, transfer (`isNameCarriedOver`) and take versions; ZIP entries write them as `_` (`docs/api.md` 4.14) |
| Copy and bulk | G6 copies files and folders (`DriveNodeCopiesService`; same space shares the released blob only when its scan is recorded, another space copies, scans and charges quota); every bulk and transfer skip carries `reasonCode` (`docs/api.md` › G, the codes below the table) |
| Trash | C5 one space's trashed nodes; C20 `GET /trash` (`DriveTrashAcrossSpacesService`) the trash over every readable space (or `spaceIds`, ≤ 500, `isCut` beyond): nodes and trashed versions in one list, newest first, keyset cursor `k:` (anything else 400 `INVALID_CURSOR`), per space count, WRITE / EMPTY_TRASH right (`canEmpty`, entries `canPurge`) and retention, file entries with `origin` / `currentVersionOrigin`; a partner sees only its spaces. Versions: D6 puts an older version of a live file in the trash (never the current, newest or a pending one: 400 `VERSION_IS_CURRENT` / `VERSION_IS_LATEST` / `VERSION_IS_PENDING`; compare and set), D7 restores it under its number (not as current), D8 lists them, D9 purges them (EMPTY_TRASH; blobs swept at once), G5 takes them after the nodes (`versionCount`). D1 leaves them out with `isTrashable` / `trashRefusalCode`; D2 400 `VERSION_TRASHED`, E1–E3 404; quota counts them as trash; events `VERSION_TRASHED` / `VERSION_RESTORED` / `VERSION_PURGED`; L2 `versionTrashEnabled`, `trashAcrossSpacesEnabled` (`docs/api.md` › C20, D6–D9). G4, G5, D9 need EMPTY_TRASH (`DriveCallClaims::RIGHT_EMPTY_TRASH`): MANAGE, or WRITE with the scope grant's `canEmptyTrash` (`DriveScopeGrant::hasRight()`); nothing else of MANAGE opens; audience rule of WRITE; space items `canEmptyTrash`; L2 `emptyTrashGrantEnabled` (`docs/api.md` 4.12) |
| Origins | a node's `origin` is set by its first write, each version has its own: F5 UPLOAD by default, I10 AGENT by default, G6 and F7 COPY, the client's imports IMPORT, migrations MIGRATED; a caller's origin outside the five answers 400 (`DriveFileWriteFields::requireKnownOrigin()`); L2 `originFilterEnabled` (`docs/api.md` 4.11) |
| Picture facts | the ingest measures a released raster picture once (`DriveBlobsService::measurePictureOfFile()`): `imageWidth` / `imageHeight` by a header ping, `aiImageKind` (`GENERATED` / `EDITED`) from its XMP up to 25 MB (`PICTURE_AI_MARK_MAX_BYTES`); the node carries those of its newest version (write head, release, D2, copies), list items `aiImageKind`; old rows stay null (`docs/api.md` 4.10) |
| Restore | the epoch is `<system identifier>.<timeline>.<restore generation>`: another cluster and a failover change it by themselves; database restored in place: `app:drive:feed:new-epoch --reason=…` (hosts' cursors answer 409 `CURSOR_FROM_OTHER_EPOCH`, they start over); bucket older than the database: `app:drive:reconcile [--apply]` |
| Secret rotation | `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS=<new>,<old>` (first signs, all verify), after the longest token lifetime `<new>` alone; credentials and `kid`s: add the new entry, remove the old one; the control store password (`PLATFORM_DB_DRIVE_CONTROL_PASSWORD`) is read from the process environment at each connect, so a pod keeps the old one until it restarts: `ALTER ROLE … PASSWORD`, update the Secret, restart the worker pods (a reloader annotation; no hot reload; `docs/operations.md` › Job queue › Rotating the control store password) |
| Pooler | PgBouncer transaction mode works: no session `SET` (the control store sets its search path and timeout per transaction: `DriveControlStoreConnection`), only transaction advisory locks, Doctrine transport without NOTIFY |
| Rollout | `STOPSIGNAL SIGQUIT`, FPM and nginx drain up to 120 s; preStop sleep 10 s and grace period 150 s (operations sheet) |
| Converter isolation | LibreOffice runs through the image's runner `/usr/local/libexec/clouddrive/clouddrive-converter-run` (`docker/converter-runner`; `DriveConverterIsolationService::runConverter()`): as the converter uid `clouddrive-converter` (10001, compiled in; file capabilities `cap_setuid,cap_setgid` permitted only), own session, no_new_privs, subreaper, only `PATH` / `HOME` / `TMPDIR` / `LANG`; `sweep` after each job kills every process of that uid (survivors: UNAVAILABLE); job directory 2770 for the converter group, opened only under the lock; one conversion per container at a time (lock file 0600, close-on-exec); a dead worker's leftovers swept and its job directories closed first; the runner closes every inherited descriptor; a linked `out/` or PDF is refused. Runner limits `officeRenditions.maxFileBytes` / `maxOpenFiles` / `maxProcesses` (`RLIMIT_FSIZE` / `NOFILE` / `NPROC`, `DriveOfficeRenditionSettings::buildRunnerLimitArguments()`); text merges (`DriveTextMergeService`) run through the same runner; render pods get a NetworkPolicy without clamd or other egress. Settings `officeRenditions.isolation` (`auto`, `converterUid`, `sameUid`) and `converterRunnerBinary`; levels `DriveConverterRun::ISOLATION_LEVELS`. **Host:** the `drive_render` container keeps `SETUID` / `SETGID` and runs without no_new_privs; else `auto` runs as the worker's uid and warns once per process (`clouddrive-converter-run probe`: exit 0 = switch possible) |
| Poison jobs | `drive-doctrine://` counts every delivery of a queue row in its headers (`DriveDoctrineConnection::DELIVERY_COUNT_HEADER`, in the fetch's transaction, before the handler); more than `jobs.maxDeliveries` (default 5, 0 = off) moves the row to `drive_failed` with `SentToFailureTransportStamp` / `ErrorDetailsStamp` (`DriveMessageDeliveryLimitExceededException`) and an issues-log error (`DriveDoctrineTransport`); no schema change, old rows count from 0 |
| Job queue (2.0.0) | rows are signed flat JSON (`DriveQueueSerializer`, `DriveQueueJsonCodec`, one `DriveQueueSchema` per message via `DriveQueueMessageInterface::getQueueSchema()`; HMAC key derived from `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS`, no PHP unserialization in a consumer); each send a new `DriveMessageIdentityStamp` (`uuid`, `originUuid` kept by retries); size read first (`queue.maxRowBytes`); refused rows go to `drive_failed` with `X-Drive-Refusal` (`DriveQueueRowRefusedException` reasons), never deleted. Control store `drive_control` (`DriveControlStoreService`: leases, deaths per `originUuid`, replay ledger, kills, heartbeats; from 2.0.1 a lease is claimed in memory and inserted only with its fetched message (`attachMessageToLease()`, under the uuid's lock with the ledger check): an empty poll writes nothing, ~380 bytes per message kept 8 days; a store failing at a fetched row is marked not available for 30 s and the row released with its delivery count as before the fetch (`DriveDoctrineConnection::releaseFetchedRow()`), the row checks throw instead of answering "no objection", an attach with a lost commit answer is closed before the next fetch (`DriveQueueConsumerService::rememberPossiblyWrittenLeaseId()`); sizing in `docs/operations.md` › Job queue › Control store sizing; `app:drive:maintain` deletes closed leases without a message at once (`pruneClosedLeasesWithoutMessage()`, the per-poll rows of 2.0.0) and older ones in batches; own connection, 3 s connect, 10 s statements) with a role of its own (`PLATFORM_DB_DRIVE_CONTROL_USER` / `_PASSWORD`, a deploy step of 2.0.0): before anything is consumed `findTrustBoundaryViolation()` checks the roles PostgreSQL runs the application's pooled and direct connections as (2.0.2: `session_user` / `current_user`, behind a pooler's `user=` the backend role, not the login name) and every role each can act as (`SET ROLE` without INHERIT included): no superuser, no member, no CREATEROLE, no owner, no CREATE on the schema, no table or column write right, no owner or UPDATE of the store's sequence (`pg_write_all_data` counts; owning the database, `pg_read_all_data` and BYPASSRLS do not); what it cannot prove fails closed (`CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED`: no application connection configured, a connection it cannot ask, a store on another server unless `controlStore.applicationCredentialsCannotReachControlServer`); the connection's search path is `pg_catalog, pg_temp`, built-ins named `pg_catalog.*`; shared credentials only in `controlStore.sharedCredentialsStages` (`isSharedCredentialsStage()`), with a warning; untrusted, missing, unreachable or its login refused: the consumers fetch nothing (fail closed) and the issues log gets a `DriveControlStoreUnavailableException` with `reasonCode` `CONTROL_STORE_AUTH_FAILED`, `CONTROL_STORE_UNREACHABLE`, `CONTROL_STORE_SCHEMA_MISSING`, `CONTROL_STORE_NOT_WRITABLE` (in recovery, no write right, a write refused), `CONTROL_STORE_TRUST_BOUNDARY_VIOLATED` or `CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED` (at once per new reason, else every 10 minutes per process; `docs/operations.md` › Job queue › Control store alerts); attach and completion of one uuid are serialised; **lease fencing** (2.0.2): a row is taken over only past the lease's deadline and without a fresh heartbeat of its consumer, and the superseded worker's ack and reject (atomic with the ledger), sends, retry and drive writes are refused (`DriveQueueLeaseLostException`, `DriveQueueConsumerService::assertCurrentLeaseIsLive()`; `docs/operations.md` › Job queue › Lease fencing, also the at-least-once windows left); an ack writes the ledger **before** the delete, a reject none (a failed job keeps its uuid) (a failing store keeps the row; a recorded row that comes back is deleted, `isRowOfCompletedLease()`); a job is fetched only from its class's queues (`DriveQueueJsonCodec::QUEUE_NAMES_BY_MESSAGE_CLASS`, `isMessageClassOfQueue()`). Consumers run as `app:drive:queue:supervise <transport>` (phase deadlines FETCH / HANDLE / ACK, kill, an ACK kill is no death, heartbeats, backoff, scratch `TMPDIR` emptied per job; no database I/O in the deadline loop: a kill goes to the consumer's control event file first (`DriveQueueControlEventFile`, `DriveQueueControlEvent`), the `--controlAgent` child applies it (`applyControlEventsOfFile()`, `applyControlEvent()`), the next child applies what is pending before it counts deaths, a late event corrects a death already recorded, a stalled agent is replaced (`restartControlAgentWhenStalled()`)); `DriveQueueWorkerSubscriber` ends a consumer before the ack after an open transaction, pending after-commit work or a failed reset. `app:drive:queue:resign` re-signs after a key rotation keeping the identity (`DriveQueueSerializer::encodeKeepingIdentity()`); `--convertLegacyRows` once at the upgrade, `--returnLegacyRows` for a rollback to 1.0.3 (a 1.0.3 consumer DELETEs a 2.0.0 row: drain first, operations sheet). Failed jobs: `app:drive:queue:retry-failed --id …` / `--all` (`DriveQueueRetryFailed`: exactly the signed bytes, same uuid, only when the consumer recorded the failure in the control store (`DriveQueueFailure`, `useRetryAuthorization()`; the row's header is never trusted; the ledger runs each uuid once); `REPEATED_WORKER_DEATH` by id only, deaths forgotten via `forgetDeathsOfJob()`); `app:drive:queue:discard-failed` (`DriveQueueDiscardFailed`: uuid into the ledger, then the row deleted; an OVERSIZED row whose signed part verifies too; a row without an authentic identity is kept, exit 1, unless `--deleteUnverified`); `drive_failed` is never consumed; `messenger:failed:remove` exits 70; `messenger:failed:retry` cannot run a drive job (exit 70) |
| Web gateway (2.0.0) | no body byte before admission: nginx limits per source + raw `Authorization`, 411 chunked, 415 form/multipart, 413 above 1 MiB (64 MiB on the four PUT byte routes), `auth_request` to the FPM pool `admit` (`app/gateway/admit.php`, no kernel: 401, or a slot of `DriveAdmissionSlotFile`, else 429 / 503); `DriveGatewaySubscriber` binds the slot to the FPM child, reads the body at ≥ 64 KiB/s (408) under a progress rule the next admission enforces from outside (`judgeBodyProgress()`: the child's socket reads, `rchar` of `/proc/<pid>/io`, ≥ 64 KiB per second per 30 s window whatever length was declared; a trickle is ended, 502), frees the slot in the last shutdown function; every slot write is checked (a failed or short write, flush or truncate: 503, never an admission that did not reach the file); dead children's spool files (`upload_tmp_dir` `/var/lib/clouddrive/spool`) deleted before their slot is freed, a failed sweep keeps the slot; an `Authorization` header above 200 bytes 401 before the limits; probes bypass it on their own FPM pool `probe` (GET/HEAD, no body, limited; 14 slots of `pm.max_children` 16). the container's start empties the spool before it writes free slots (`emptySpoolDirectory()`, `admit.php --init <slots> <count> <spool>`; a spool it cannot empty stops the start). **Host:** spool volume 1152Mi on the PHP container |
| Timeouts | database connect 3 s (`Base.Database.scopes.DEFAULT.connectTimeoutSeconds`, Core's `PdoPgSqlDriver`; the control store the same): a silent server or a pooler in PAUSE fails the connect instead of hanging |
| Logs | JSON on stderr; tokens redacted; errors on Core's `issues` channel (`Common.Issues`, `PLATFORM_LOGGING_WORKSPACE`) |

## Multi-tenant mode (3.0.0)

One deployment serves several hosts, each a tenant with its own database, bucket and keys; `docs/operations.md` ›
Tenants is the operator's sheet, `docs/api.md` 1.8 what a host observes, [references/code-map.md](references/code-map.md)
› Tenants the classes.

- **Mode:** `CLOUDDRIVE_SERVER_TENANTS_FILE` (`DriveTenantRegistryLoader`, JSON or YAML, `clouddrive.tenants/v1`).
  Without it single-tenant, unchanged (cache keys byte-identical). With it the single-tenant variables are refused
  (`DriveTenantContextService::REFUSED_ENVIRONMENT_VARIABLES`) and `Base.Database.requireActiveScope` holds (the
  image's `Base/Database.php` sets it from the mode; a mounted copy must keep it). Every role, web included, holds the
  control store's login. `/readyz` stays 503 while no entry is verified.
- **Binding:** a credential resolves to one tenant (`DriveServiceCredentials`); `DriveTenantRequestSubscriber` enters
  it before any route work, `DriveTenantCommandSubscriber` for `--tenant` / `--all-tenants`, the transport for a job.
  `DriveTenantContextService::enterTenant()` switches Core's database scope; cache and lock keys
  (`buildCacheKey()`), the store client (`DriveBlobsService::getObjectStorage()`), scratch, the settings overlay
  (`DriveServerSettings`) and tokens (claim `tn`, key per tenant, `DriveContentTokensService`) follow the active
  tenant. No tenant active in multi-tenant mode: fail closed.
- **Entries:** checked one by one, skipped with a reason; secrets in `<secretsRoot>/<id>/` bound by
  `resourceFingerprints` (`database`, `directDatabase`, `bucket`; `app:drive:tenants:fingerprint`); the database
  identified server-side on first use, on the pooled and the direct host (control store `tenant_databases`).
- **Queue:** jobs in each tenant's own `messenger_messages` table; shared consumers admitted per tenant by
  `DriveControlStoreService::admitTenantFetch()` (shares, breaker, quarantine, live consumers; `tenant_admissions`);
  a supervisor kill on the tenant's database (FETCH, ACK; never the platform's time on the control store,
  `DriveQueuePhaseReport::$isPlatformTime`, the line's `DriveQueuePhaseReport::PLATFORM_TIME_MARK`, `DriveQueueControlEvent::$isPlatformTime`) counts once per admission
  (`tenant_admission_ends`) for the breaker. `DriveTenantBreakerService` + `app:drive:tenants:probe` (one per
  deployment). Quarantine: 3 job deaths of a tenant on a queue within 3 × (handle deadline + 120 s) + 10 min pause it
  there for 30 min (`drive_queue_paused`), `app:drive:tenants:queue-unpause <id> <queue>` lifts it; breaker: 3
  failures in 60 s, 503 `TENANT_UNAVAILABLE`, probe backoff 30 s to 30 min, `app:drive:tenants:breaker-reset <id>`
  after the fix. Rollout: `app:drive:control-store:apply`, then `app:drive:schema:apply --all-tenants`, then the
  consumers before web and the maintenance (a 2.1.0 consumer refuses `DriveIngestBlobMessage`; a kernel of your own
  routes it to `drive_ingest`).
- **Onboarding:** database and role (shared cluster: operations › PostgreSQL between tenant databases), bucket,
  secret directory, `app:drive:tenants:fingerprint <id>`, the entry with `enabled: false`,
  `app:drive:schema:apply --tenant=<id>` (dry run first: it names each block's target database) and
  `app:drive:store-probe --tenant=<id>` (both run for a disabled entry: `DriveTenantCommandSubscriber::DISABLED_TENANT_COMMANDS`),
  then `enabled: true` and the host's credential; an entry enabled too early: `app:drive:tenants:breaker-reset <id>`
  after the apply. Reference manifest: `docs/examples/kubernetes-multi-tenant.yaml`. A single-tenant deployment moved in: `legacyTokenKeysUntil` with its old token secret in the
  platform's `token-signing-keys`, queues drained first (operations › Tenants › Moving a single-tenant deployment in).
- **Scans** only in ingest consumers (`DriveMalwareScannersService::isIngestConsumerProcess()`; K11 / D3 queue
  `DriveIngestBlobMessage` / the ingest, answer `PENDING`); verdicts are outcome only, the scanner's words go to the
  platform log. Office renditions and text merges run in a bubblewrap sandbox per job, or not at all: the web pods
  (their probe decides the offer) and `drive_render` need a runtime for it, under Pod Security `restricted` only
  gVisor (where `maxProcesses` counts the pod's `www-data` processes; operations › Converter isolation › Runtime).
- **Process state:** `config/process-state-classification.php`, enforced by `tests/Kernel/ProcessStateInventoryTest.php`;
  a new static or service property needs its entry.
- **Tests:** `tests/Integration/Tenants/` (`MultiTenantApiTestCase`, stage `test-multi-tenant`; isolation suite with
  two and three tenants, `TenantIsolationTest`).

## Relationship to the client

The client `mgamadeus/ddd-clouddrive` (1.0) holds the entity classes and every host-side part (service client, call
context provider, outbox, feed consumer, mirror tables of connected drives, screens, agent part). This package requires
client 1.0 (from 0.11.3 on): the client entity's validation is the service's, and only from 0.10.1 it checks `importSourceName` /
`importProvider` by their form (`DriveFileVersion::IMPORT_NAME_PATTERN`), so a write naming any host file source or
connection provider passes; from 0.11.3 `DriveFileVersion` carries `trashedAt` / `trashedByPrincipalKey` (the version
trash). This package derives
each persisted client entity under `Entities\Server\` and binds it to the service's database; no class is shipped by
both packages (`tests/ModuleNamespacesTest`). A host on client 0.9 moves its drive into a fresh service with
the import below (the host's side: client README › "Upgrade from 0.9"). A fresh service starts with an empty database.

## Import of a 0.9 drive

A host of the embedded drive (client 0.9) exports its eight drive tables and its anchors (space key, scope keys, owner
per space) as one file; `app:drive:import-0.9` (`DriveLegacyImportService`) checks it and writes it in one
transaction into the empty database (ids and storage keys unchanged, account ids to principal keys, `spaceSeq` per
space, imported history out of the global feed, a new feed epoch as marker, sequences past the highest id; `--dryRun`,
`--verify`, idempotent by its marker). Rows of a deleted 0.9 space that are history or that nothing points to are left
out and named (`findSkippedRows()`); a version or entry pointing to one refuses the import.
`app:drive:import-objects --sourceStore=<name>` (`DriveObjectImportService`) streams the objects from the old bucket,
sha256-checked (`--dryRun` by HEAD only, a progress line every 100 blobs and 30 s, `--shard=i/n` for processes side
by side; derived objects looked up in the source first; the summary counts blobs and objects apart, "N blobs checked:
… ; M objects copied (K derived)"; a bucket can be copied ahead, the window copies the difference).
`app:drive:reconcile --verifyContent` checks every object (a progress line every 100 blobs and 30 s: checked of total,
findings so far, bytes read) and exits 1 already on the first finding (one missing or differing object), also without
`--apply`.
Order: empty database + `app:drive:schema:apply` → host write stop and export → `import-0.9 --dryRun`, `import-0.9` →
`import-objects` (`--dryRun` first) → `import-0.9 --verify` and `reconcile --verifyContent` → the host resets its feed
cursor (new epoch) and lifts the stop. Between `import-0.9` and the end of `import-objects` the files are listed, but
D4, F7 and K15 answer 404 `CONTENT_OBJECT_MISSING` for every blob whose object is not copied yet. Exit codes: `import-0.9` 0 for IMPORTED / DRY_RUN / ALREADY_IMPORTED / VERIFIED,
1 REFUSED; `import-objects` 1 when an object is missing, differs or fails, 2 for bad options. Format and options:
`docs/operations.md` › Import of a 0.9 drive.

## Request pipeline

`DriveRequestSubscriber` → credential (`Authorization: Bearer`, READ_ONLY refuses mutating routes) → context
(`X-Drive-Context` compact JWS EdDSA, or `X-Drive-Context-Id` after A1 for a header line from 6 KiB; `iss`, `aud`,
`exp - iat` ≤ 60 s, `cb` = hash of the call) → `#[DriveRoute]` checks (SYSTEM-only, rights) → `X-Drive-Operation-Key`
on mutating routes (lease 5 min, kept 7 days, results as ids, replay answers `X-Drive-Operation-Replayed: true`).
Byte routes `/drive-content/*` (`#[DriveByteRoute]`) are internal (bytes always pass the host's backend, no ingress):
the host's credential (401 without it, even with a valid token; READ_ONLY reads only) plus the token of the purpose,
no context. Delivery tokens in `?token=` (60 s, then 403 `TOKEN_EXPIRED`; the host gets a fresh one per request),
upload and working-copy tokens in `X-Drive-Token`; every token is bound to the issuing host; HMAC with
`CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` (no fallback). Callers: the host's PHP (`stream` mode, uploads), the host's nginx
(`x-accel` mode) and the sandbox transfer proxy (both set the credential). Multi-tenant: a key per tenant from the
platform's `token-signing-keys`, claim `tn` (`docs/api.md` 1.8).

## Extending

- **A route:** controller method under `src/Presentation/Api/Server/CloudDrive/`, `#[DriveRoute]` with the right
  `resultKind`, a DTO, a builder in `DriveServerResponses` when replays must rebuild it, a test in
  `tests/Integration/`; the route in `docs/api.md` and `docs/openapi.yaml` first.
- **A malware scanner:** implement `DriveMalwareScanner` (optionally `DriveStreamingMalwareScanner`,
  `DriveSizeLimitedMalwareScanner`) and name it in `CloudDrive.Server.settings` `malwareScanner`.
- **Space kinds and type policies:** the host's `spaceKinds.php` / `typePolicies.php` mounted into the kernel's
  `app/config/app/CloudDrive/Server/`.

## Troubleshooting

| Symptom | Cause |
|---|---|
| every list (C1, C3) answers 500 right after a rollout, `collation "drive_natural" … does not exist` in the log | the deployments switched before `app:drive:schema:apply` of 0.2.0 or later ran: run the apply with the new image now (the lists answer again once it has run); next time the schema first (operations sheet › Rollout / Upgrade) |
| E5 / K18 answer 400 `ARCHIVE_LIMIT_EXCEEDED` | the selection holds more than `archives.maxSelection` nodes, or more files / bytes than `maxFiles` / `maxTotalBytes` (settings `archives.*`) |
| E5 / K18 answer 400 `ARCHIVE_EMPTY` | none of the selected files has released content (still scanning, blocked, not found) |
| E7 answers 404 | the prepared archive expired (`archives.lifetimeSeconds`, 900 s) and `app:drive:maintain` deleted it: prepare it again (E5) |
| a bulk or copy skip says `NOT_RELEASED` / `BLOCKED` | `NOT_RELEASED`: upload or scan still running, retry later; `BLOCKED`: the scan found malware or the type rules refused it, the file never becomes copyable as is |
| a writer may not empty the trash or purge (403), or the trash shows no "Empty" | G4 / G5 / D9 need MANAGE, or WRITE with the scope grant `canEmptyTrash`: the host's call context provider gives it per scope key; a client before 0.13 does not send the key |
| C1 / C3 / F5 / I10 answer 400 "Unknown origin" | the `origin` filter or write field names none of UPLOAD, AGENT, COPY, IMPORT, MIGRATED |
| `.md` / `.txt` files listed as CODE | a service of 0.2.0 or older: the sniffed code type (`text/html`, `text/x-shellscript`, `application/json` …) won over the extension; later releases let the extension decide between TEXT and CODE (derived at read time, no data change) |
| D6 answers 400 `VERSION_IS_CURRENT`, `VERSION_IS_LATEST` or `VERSION_IS_PENDING` | only an older version of a live file goes into the trash: never the one the file shows, its newest, or one newer than the shown one still waiting for its release; D1's `trashRefusalCode` names the reason before the call |
| D2 answers 400 `VERSION_TRASHED`, E1–E3 404 for a `versionId` | the version is in the trash on its own: D7 puts it back into the history first |
| C20 answers 400 `INVALID_CURSOR` | the cursor is not a `k:` keyset cursor of C20 (an offset cursor of C5 / D8, or altered): start without a cursor |
| version histories, uploads and the maintenance fail right after a rollout to 0.3.0, `trashedAt` missing in the log | the deployments switched before `app:drive:schema:apply` of 0.3.0: run the apply with the new image now |
| `work/` folders appear or vanish in lists | `includeSystem`: false hides system nodes for every caller, true shows them, not given only a caller with MANAGE sees them |
| files of `work/` turn up in a search, or appear in search after an update to 0.5.0 | below 0.5.0: the folder lacked `isSystem` (made before `systemFolders`, by a 0.9 drive, or moved in); 0.5.0's maintenance marks it. From 0.5.0 C3 / C4 show system nodes to a MANAGE caller when `includeSystem` is not given: the client from 0.15.0 sends it explicitly (agent, screen); an older client does not |
| a person's root folder `work` or `.agent` vanished, its old files are in the trash | it is a system folder by name: 0.5.0's maintenance marked it and expired its files past the folder's `expiryDays`; restore from the trash and rename the folder |
| 401 `CONTEXT_INVALID` | signature, `kid` or `cb` wrong; `CONTEXT_ISSUER_MISMATCH` only after a valid signature |
| 401 `CREDENTIAL_*` | the credential's SHA-256 (no trailing newline) is not in `CLOUDDRIVE_SERVER_API_KEYS` |
| 401 on `/drive-content/*` with a valid token | the credential is missing: the host's nginx location or the transfer proxy does not set `Authorization` |
| 403 `TOKEN_INVALID` on a fresh token | issued to another host deployment, the blob is not of the working copy's space, or the token signing key was replaced without a rotation list |
| 403 `TOKEN_EXPIRED` | the host reused a delivery path; it must call E3 per request |
| 409 `NODE_LOCKED_BY_TRANSFER` | a PREPARED transfer holds the source: the host finalizes (H4); L1, `/metrics` and `app:drive:maintain` show stale ones |
| 409 `BLOB_IN_USE` on K16 | a version or a working-copy entry still uses the blob |
| a sandbox's `drive pull` answers `already up to date` and `drive get` `no drive file at this path` for files written after the session's first pull (files from before it arrive) | a service up to 1.0.1: I11 answered the id of a change event as `toCursor`, the acknowledgement (I13) stored it, and with more than one space the ids run ahead of the space's `spaceSeq`, so the feed left out every later change until a new claim. Later releases answer the `spaceSeq` and a stored cursor beyond the sequence is repaired when the working copy is read (`DriveWorkingCopiesService::repairCursorBeyondSpaceSequence()`; under a READ_ONLY credential only in the answer); no command needed. A stored event id the space's sequence has since caught up with cannot be told from a `spaceSeq` and stays: the next claim of the sandbox brings the full state |
| 409 `CURSOR_FROM_OTHER_EPOCH` | the drive database was restored, moved, failed over (new timeline) or imported into; the host resets its feed cursor (client README › Restore drill) |
| schema diff wants `DriveExternal*` or `Accounts` | `excludedTables` missing in the kernel's `database.php` |
| 404 `CONTENT_OBJECT_MISSING` on D4, F7 or K15 | the file is listed but the store has no object for its released blob: after a restore (`app:drive:reconcile` lists them; `--apply` marks the blobs FAILED `STORE_OBJECT_MISSING`), or the object import of a 0.9 drive has not reached it yet (run or finish `app:drive:import-objects`). F7 / K15 reserved nothing |
| 404 `CONTENT_TOO_LARGE` on D4 | the version is above the read's `maxBytes` (capped by `maxBytesRead`, default 16 MiB): read it through a delivery (E3) instead |
| reads answer 404 after a restore (no `reasonCode`) | `app:drive:reconcile --apply` marked the blob FAILED (`STORE_OBJECT_MISSING`): no released content any more |
| copy or import (F5, F7) answers 400 "Request contains invalid data" (`validationErrors`: `importSourceName` / `importProvider` "not a valid choice") | the service runs a client `mgamadeus/ddd-clouddrive` below 0.10.1 (a fixed list instead of the form check): update the image or the kernel's lock to 0.10.1 or later. A 400 on 0.10.1 means the name breaks the form (a letter, then letters, digits, `_`, `.`, `-`, at most 32) |
| `app:drive:import-0.9` REFUSED "hold … rows that are not this export" | the drive database is not empty: import only into a new database (`--wipeTarget` on development) |
| `app:drive:import-0.9` REFUSED "its space does not exist, and a version … points to" | a row of a deleted 0.9 space is still referenced; unreferenced ones and their history are left out by themselves (column "left out") |
| `app:drive:import-objects` reports mismatched | the old object differs from the blob's size or sha256: nothing written; check the source prefix, then the old bucket |
| J1 answers 500 naming `GRANT EXECUTE ON FUNCTION` | the provider revoked `pg_control_system()`, `pg_current_wal_insert_lsn()` or `pg_walfile_name()` from PUBLIC: grant them to the service's role; or the service points at a standby |
| a host halts with `CURSOR_FROM_OTHER_EPOCH` after an import | expected: the import starts a new epoch; the host runs `app:clouddrive:feed:reset-cursor --to-start` (from client 0.10.2 its feed worker stays up meanwhile and reads on after the reset) |
| blobs stay `SCAN_FAILED` | clamd unreachable or signatures older than 72 h; maintenance rescans |
| messages wait (`drive_queue_oldest_age_seconds` of a queue climbs on `/metrics`), `drive_failed` > 0 | no consumer for the transport (or none drains it: the age grows while the count stays short), a job failed three times, or its handler took the worker down more than `jobs.maxDeliveries` times (error `DriveMessageDeliveryLimitExceededException` in the issues log; out of memory or a segfault): `messenger:failed:show`, then `app:drive:queue:retry-failed` or `app:drive:queue:discard-failed` (never `messenger:failed:retry` / `remove`, never `messenger:consume drive_failed`) |
| `drive_control.leases` grows by about one RELEASED row per poll (~1 million a day on an idle drive) | a service of 2.0.0: it wrote a lease per poll. 2.0.1 writes a lease only with a fetched message, and its `app:drive:maintain` deletes the backlog (closed leases without a message, up to 1,000,000 per run); no command needed |
| consumers fetch nothing, issues log `CONTROL_STORE_AUTH_FAILED` | the pod's control store password is refused: the role's password was changed and the pod still holds the old Secret (it reads it at each connect from its environment); restart the worker pods; `app:drive:queue:check-control-store` in the pod shows the reason |
| consumers fetch nothing, issues log "control store … not available" (`CONTROL_STORE_UNREACHABLE`, `CONTROL_STORE_SCHEMA_MISSING`, `CONTROL_STORE_NOT_WRITABLE`, `CONTROL_STORE_TRUST_BOUNDARY_VIOLATED`) | the schema step was not run, the store is unreachable, read-only (a standby after a failover, a control role without INSERT / UPDATE / DELETE, a full disk), or "its trust boundary is not kept": a role the application's connections run as (behind a pooler's `user=` the backend role) is a superuser, a member of the control role or of `pg_write_all_data`, the schema owner or has a write right on a table, or no `PLATFORM_DB_DRIVE_CONTROL_USER` is set in a production stage (`docs/operations.md` › Job queue › Control store role) |
| consumers fetch nothing after the update to 2.0.2, `CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED` | the trust check could not prove the boundary: an application connection it cannot open with the pod's `PLATFORM_DB_DEFAULT_*` credentials, `pg_control_system()` revoked from the roles (grant EXECUTE back), or a control store on another server: set `controlStore.applicationCredentialsCannotReachControlServer => true` once the application's credentials reach no role there (`docs/operations.md` › Job queue › Control store role) |
| issues log `DriveQueueLeaseLostException`, a consumer exits 70 | a job outlived its lease and another consumer took the row over (deadline passed, no fresh heartbeat): its writes, sends, retry and ack were refused, the live holder runs the job; raise `queue.handleDeadlineSeconds` when healthy jobs run that long (`docs/operations.md` › Job queue › Lease fencing) |
| `app:drive:queue:discard-failed` exits 1 "kept (not discarded)" | rows whose identity cannot be authenticated (no key verifies them, 1.0.x rows): nothing can be written into the ledger for them; delete them with `--deleteUnverified` once you know what they are |
| 401 / 411 / 413 / 415 / 429 / 502 / 503 from nginx before the route runs (2.0.0) | the web gateway: unknown or over-long credential, a trickled body ended by the progress rule (502), chunked body, body above 1 MiB (64 MiB on PUT byte routes), form body, no free slot or a caller limit, slot file unusable (`docs/operations.md` › Web gateway; `docs/api.md` 4.6) |
| 408 `BODY_TOO_SLOW` | the body arrived below 64 KiB/s over 30 s or ended short (`DriveGatewaySubscriber`) |
| a queue row in `drive_failed` with `X-Drive-Refusal` | `LEGACY_FORMAT`: run `app:drive:queue:resign --convertLegacyRows` (the upgrade step only); `DECODE_REFUSED`: MAC under no listed key (a key dropped before the resign) or a changed schema; `REPLAYED`, `OVERSIZED`, `REPEATED_WORKER_DEATH` (the job took its consumer down `maxDeathsPerJob` times) |
| consumer log "killed at the deadline", restarts with backoff | a handler ran past `queue.handleDeadlineSeconds` of its queue (`DriveQueueSupervise`); raise it above the longest job |
| "The drive consumer ends before the ack" in the issues log, exit 70 | a handler left a transaction open, after-commit work pending or its fail-closed reset failed; the row is fetched again by a clean process |
| warning "The Office converter runs with the worker's uid", or renditions FAILED UNAVAILABLE "cannot switch to the converter uid" | the `drive_render` container drops `SETUID` / `SETGID` or sets no_new_privs (`allowPrivilegeEscalation: false`), or runs without the image's runner: add the two capabilities for that container (`docs/operations.md` › Converter isolation) |
| the log fills with HTMLPurifier "not writable" warnings, or `scandir()` warnings on `app/src/Domain` (e.g. on every `app:drive:schema:apply`) | an image or lock with `mgamadeus/ddd` below 3.53.2: HTMLPurifier's cache lay below the read-only `vendor/`, and `ClassFinder` scanned the missing directory. Update the image or the kernel's lock |
| I10 (commit) answers 500 as a whole when one entry's content never arrived | a service below 0.3.1: the entry's rollback marked the request's transaction rollback-only. From 0.3.1 `DriveTransactionsService::runInTransaction()` sets a savepoint inside the open transaction; that entry is not committed, the others are |
| F4, I16 or I17 answers 403 `TOKEN_*` or stores a part under the wrong number when the file's content is a JSON object | a service below 0.3.1 read the body as JSON when no `application/octet-stream` arrived. From 0.3.1 their request DTOs (`DriveUploadPartBytesRequestDto`, `DriveStagedBlobBytesRequestDto`) carry `#[RawRequestBody]` (Core 3.54.0) |
| uploads, ingest and file writes fail right after a rollout, `imageWidth` / `aiImageKind` missing in the log | the deployments switched before `app:drive:schema:apply` of 0.4.0: run the apply with the new image now |
| `app:drive:schema:apply` refuses to drop `DriveBlobs.isScanSkipped` | an image older than the 0.5.0 release on a database of an unreleased 0.5.0 build; the released 0.5.0 drops that column itself (`WITHDRAWN_DEVELOPMENT_COLUMNS`): apply with the released image |
| `app:drive:schema:apply` (also `--dryRun`) fails with a lock timeout on `DriveBlobs` | the database still has the withdrawn column `isScanSkipped` and a long transaction holds the table; the drop waits only `WITHDRAWN_COLUMN_DROP_LOCK_TIMEOUT` (5 s) instead of stalling every request: run the apply again once that transaction ended. A dry run of 0.5.0 reported "current transaction is aborted" for the same cause |
| A bulk move (G1) fails with "deadlock detected" | it moves node by node, so a later node's blob rows are locked after an earlier node's child counts and space row; a move or restore running at the same time over a blob of 0.4.0 without a scan record that both touch locks the other way round. PostgreSQL failed one of them, nothing is half done: repeat it. Single moves, restores (C13, also the bulk G3), D7 and the worker's check lock in one order (node rows, blobs by id, counters, space; `requeueUnscannedBlobsOfNodes()`) and wait instead; the maintenance's pass scans those leftovers, after which the case cannot arise (`docs/api.md` 4.13 "Restore") |
| after the update files outside `work/` answer as scan pending for a while | `app:drive:maintain` puts released blobs without a scan record (0.4.0 leftovers) back into the scan, up to 200 per run; the bulk ingest workers release them (`docs/operations.md` › Rollout) |
| equal uploads no longer share a blob, every move out of `work/` scans again | the scanner reports no limit (a host scanner, not clamd): nothing records its scan (`scanLimitBytes` null), so its blobs are never reused; report the limit (`DriveScanResult::$scanLimitBytes` or `DriveSizeLimitedMalwareScanner`) |
| a picture's node has `imageWidth` / `aiImageKind` null | written before the service measured pictures (no backfill; a new version or a copy into another space is measured), not a raster picture, a header the decoder refuses, no AI mark in its XMP, or (`aiImageKind`) larger than 25 MB |
| PENDING blobs without a version pile up, days old, with their bytes still counted in the space's quota | completed uploads or copies whose write answered a conflict or broke off (F5, F7, G6, K15, transfers; K11 of an EXTERNAL space): a service below 0.5.2 never swept them. From 0.5.2 `app:drive:maintain` removes them after `unfinishedUploadExpiryHours` without activity (`--dryRun` lists them); a client sending F5 or K11 for such a blob later gets 404 or 409 `BLOB_PURGED` and reserves again |
| C8, C10, F5, F7, I10 or C17 answer 400 `NAME_UNSAFE_CHARACTERS`, or a G6 item is skipped with it | the new name holds a control, text-direction or invisible character (the message shows it as `<U+202E>`); a stored name with one still works, only a new or changed name (a copy's too) is refused: rename it to a clean name (`docs/api.md` 4.14) |
| 503 `TENANT_UNAVAILABLE` (multi-tenant) | the tenant's breaker is open (its database or bucket failed 3 times in 60 s; `drive_tenant_breaker_open`), or its secrets do not match its entry yet: fix the cause, the prober closes it at its next half-open probe, or `app:drive:tenants:breaker-reset <id>` at once (operations › Tenants › Breaker and prober) |
| a tenant's jobs on one queue stop, `drive_queue_paused` 1 (multi-tenant) | quarantine after 3 job deaths: 30 min, or `app:drive:tenants:queue-unpause <id> <queue>` once the cause is fixed |
| a tenant answers 401 although its credential is in the tenant file | the entry was skipped (`drive_tenants_skipped`, the log names the reason: `SHARED_RESOURCE`, `SETTING_NOT_ALLOWED`, `RESERVED_EXCEEDS_CONSUMERS`, …) or is disabled (`enabled: false`); a process that still sees a single-tenant variable enters no tenant at all (operations › Tenants › Start checks) |
| 403 `TRANSFER_CREDENTIAL` | a credential of kind `TRANSFER` called a route other than `/drive-content/workingCopies/*` |
| `DriveIngestBlobMessage` rows in `drive_failed` after the update to 3.0.0 | a 2.1.0 consumer met the new job: web or the maintenance ran 3.0.0 before the consumers; the maintenance sends the blob's ingest again after `ingestLostMessageHours` |
| `app:workers:check` reports `DEFINITION_FILE_MISSING` | an own kernel without `app/Common/Workers.php` `definitionFile` |
