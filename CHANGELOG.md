# Changelog

## Unreleased

- **`app:drive:reconcile` shows its progress:** a line every 100 blobs and every 30 s with the blobs checked of the
  total, the findings so far and, with `--verifyContent`, the bytes read and the rate (`DriveReconcileReport`;
  `DriveReconcileService::reconcileBlobObjects()` takes an optional output). A long `--verifyContent` run no longer
  stays silent until its end.
- **`app:drive:import-objects` looks up derived objects in the source first** (rendition, its failure marker, the
  sanitised SVG copy): an object the source lacks costs one HEAD and the drive's store is not asked; one present in
  both is counted as already present (`presentDerivedObjects`). A store error on a derived object is counted on its
  own (`failedDerivedObjects`, exit 1) and no longer counts its blob as failed.
- **`app:drive:import-objects` summary counts blobs and objects apart:** `N blobs checked: <copied>, <present>,
  <skipped>, <missing>, <mismatched>, <failed>; M objects copied (K derived), …` instead of one mixed total
  (`DriveObjectImportReport::copiedDerivedObjects`, `countCopiedBlobObjects()`). A script that parsed the old summary
  line adapts to the new form.
- **Floors `mgamadeus/ddd` 3.53.2 and `mgamadeus/ddd-clouddrive` 0.10.2.** For operators of the image: no more
  HTMLPurifier "not writable" warning on every sanitising call (its cache now lies in a writable directory, not below
  the read-only `vendor/`), and no more `scandir()` warnings from `app:drive:schema:apply` and other commands (Core
  skips the missing `app/src/Domain`). A host's feed worker halted by `CURSOR_FROM_OTHER_EPOCH` stays up until the
  cursor reset instead of restarting in a loop.

## 0.1.0

First release: the drive as its own service, for hosts on `mgamadeus/ddd-clouddrive` 0.10. Needs `mgamadeus/ddd`
3.53, `mgamadeus/ddd-clouddrive` 0.10.1, PHP 8.3, PostgreSQL 15 or later built with ICU (`NULLS NOT DISTINCT`, the ICU
collation `ddd_ci_ai`), an S3-compatible bucket and clamd. The feed epoch reads `pg_control_system()`,
`pg_current_wal_insert_lsn()` and `pg_walfile_name()` on the primary (PUBLIC may execute them in a stock PostgreSQL;
where revoked, the feed fails with an error naming the `GRANT EXECUTE` it needs).

- **API** (`docs/api.md`, `docs/openapi.yaml`): 89 routes in 12 groups — contexts, spaces, nodes/lists/search,
  versions, content, uploads, bulk, two-step transfers, working copies, the change feed, the SYSTEM API, status,
  settings, probes and metrics. Unknown routes and wrong methods answer 404 / 405 JSON.
- **Content that cannot be read:** a released file whose object is missing from the store (after a restore, or while
  `app:drive:import-objects` has not reached it) answers 404 `CONTENT_OBJECT_MISSING` on D4, F7 and K15; F7 and K15
  look at the source object before they reserve quota or write a blob row. D4 refuses a version above `maxBytes` with
  404 `CONTENT_TOO_LARGE` naming its size. Both carry `reasonCode` (`DriveServiceNotFoundException`).
- **Import origin:** `importSourceName` and `importProvider` of a write (F5, F7) are the host's names, checked by their
  form only (`DriveFileVersion::IMPORT_NAME_PATTERN` of `mgamadeus/ddd-clouddrive` 0.10.1, this package's floor): an
  import from any file source or connection provider of the host is accepted.
- **Access:** service credentials NORMAL / READ_ONLY (`CLOUDDRIVE_SERVER_CREDENTIALS`, SHA-256 hashes; READ_ONLY
  writes nothing), EdDSA call contexts with `kid`, `cb` and registration from 6 KiB (A1), modes USER and SYSTEM.
- **Bytes through the host:** byte routes `/drive-content/*` are internal (`DriveByteRoute`): the host's credential
  plus the token of the purpose (delivery 60 s, then 403 `TOKEN_EXPIRED`; upload; working copy bound to one blob);
  every token is bound to the issuing host. No ingress, no public link, no redirect, no CORS. Byte answers carry
  `Referrer-Policy`, `X-Content-Type-Options`, refusals `Cache-Control: no-store`.
- **Semantics:** one transaction per change; operation keys (lease 5 min with lease token, kept 7 days, results as
  ids, replays rebuild the answer); gapless `spaceSeq` per space and the global feed cursor `(txid, id)` with an
  `epoch` `<system identifier>.<timeline>.<restore generation>` (409 `CURSOR_FROM_OTHER_EPOCH`; the WAL timeline makes a
  failover or point-in-time recovery start the hosts' feeds over, `app:drive:feed:new-epoch` a restore in place); the feed event
  `SPACE_ERASED` (K8); writes into a trashed or transfer-held folder answer 409 `FOLDER_TRASHED` /
  `NODE_LOCKED_BY_TRANSFER`, a completion whose known blob was purged meanwhile 409 `BLOB_PURGED`; store deletes run
  after the outermost commit.
- **Uploads by attempt:** every single PUT writes an object of its own and becomes the content by a compare and set
  while the blob is UPLOADING (else 409 `UPLOAD_COMPLETED`); `app:drive:maintain` sweeps orphaned attempt objects.
- **Activity:** accesses (`VIEWED`, `DOWNLOADED` with `clientIp`), host events and the context of changes are
  recorded; a failed write fails the call.
- **Jobs:** Messenger on the Doctrine transport in the service's database without NOTIFY (`drive_ingest`,
  `drive_ingest_bulk`, `drive_render`, `drive_transfer`, failures in `drive_failed`); the worker list
  `config/system/workers.yaml`; clamd with retry and signature age; own SVG sanitiser; Office → PDF with LibreOffice.
- **Image** `ghcr.io/ddd-framework/ddd-clouddrive-server:<version>`: reference kernel `app/`, nginx and php-fpm as
  separate foreground roles (or `web` for a local run), Imagick, LibreOffice; installs the committed `composer.lock`
  (stage `lock-file` resolves it on the image's PHP); the build checks the probes through nginx and FPM;
  `display_errors` off, logs to stderr; graceful stop (`STOPSIGNAL SIGQUIT`, 120 s drain).
- **Operations** (`docs/operations.md`): `/healthz`, `/readyz`; `GET /metrics` (Prometheus: queues, scanner, stale
  transfers); `X-App-Release` on every answer (`APP_RELEASE`); `CLOUDDRIVE_SERVER_TOKEN_SECRET` as a comma list for
  rotation; trusted proxies; log redaction of tokens; runs through PgBouncer in transaction mode; store prefix for a
  shared bucket.
- **Commands:** `app:drive:schema:apply` (extensions `pg_trgm` and `unaccent` as database owner, collation, functions,
  tables, Messenger table; `--dryRun` in a rolled-back transaction; drops only with `--allowDestructive`),
  `app:drive:maintain`, `app:drive:reconcile` (`--verifyContent` reads every object and compares size and sha256;
  exit 1 already on the first finding, with or without `--apply`), `app:drive:store-probe` (checks a bucket's guarantees: conditional
  PUT, copy and multipart completion, HEAD, ranged GET, delete, versioning with expiring old versions, no object
  lock), `app:drive:feed:new-epoch`, `app:drive:spaces:create`, `app:drive:backfill-content-types`.
- **Schema:** `excludedTables` leaves out the client's mirror and host tables (`DriveExternal*`,
  `DriveOutboxEntries`, `DriveFeedConsumerCursors`) and the Core tables the service does not use (`Accounts` included:
  a space's owner is `ownerPrincipalKey`). `app/config/app/CloudDrive/Server/` is the mount point of the host's
  configuration files.
- **Import of a 0.9 drive** (`docs/operations.md` › Import of a 0.9 drive): a host of the embedded drive exports its
  eight drive tables and its anchors (format `ddd-clouddrive-0.9-export` 1); `app:drive:import-0.9 <file>` checks the
  file and writes it in one transaction into the empty drive database — ids and storage keys unchanged, account ids
  to principal keys, anchors to space keys and scope keys, gapless `spaceSeq` / `changeSeq` per space, working-copy
  cursors converted, the imported history out of the global feed, a new feed epoch with the export's marker
  (idempotent: a second run verifies), sequences past the highest id; `--dryRun` (written and rolled back),
  `--verify`, `--expectSourceDatabase`, `--wipeTarget` (development). Rows of a deleted 0.9 space (no foreign keys in
  0.9) that are history or that nothing points to are left out and named; a version or working copy entry that points
  to one refuses the import. `app:drive:import-objects --sourceStore=<name>` streams the blob objects (and their
  derived objects) from another store, each checked against size and sha256 before the write; `--dryRun` by HEAD
  only, a progress line every 100 blobs and every 30 s, `--shard=<index>/<count>` for processes side by side.
