# Changelog

## Unreleased

First release: the drive as its own service, for hosts on `mgamadeus/ddd-clouddrive` 0.10. Needs `mgamadeus/ddd`
3.53, PHP 8.3, PostgreSQL, an S3-compatible bucket and clamd.

- **API** (`docs/api.md`, `docs/openapi.yaml`): 89 routes in 12 groups — contexts, spaces, nodes/lists/search,
  versions, content, uploads, bulk, two-step transfers, working copies, the change feed, the SYSTEM API, status,
  settings, probes and metrics. Unknown routes and wrong methods answer 404 / 405 JSON.
- **Access:** service credentials NORMAL / READ_ONLY (`CLOUDDRIVE_SERVER_CREDENTIALS`, SHA-256 hashes; READ_ONLY
  writes nothing), EdDSA call contexts with `kid`, `cb` and registration from 6 KiB (A1), modes USER and SYSTEM.
- **Bytes through the host:** byte routes `/drive-content/*` are internal (`DriveByteRoute`): the host's credential
  plus the token of the purpose (delivery 60 s, then 403 `TOKEN_EXPIRED`; upload; working copy bound to one blob);
  every token is bound to the issuing host. No ingress, no public link, no redirect, no CORS. Byte answers carry
  `Referrer-Policy`, `X-Content-Type-Options`, refusals `Cache-Control: no-store`.
- **Semantics:** one transaction per change; operation keys (lease 5 min with lease token, kept 7 days, results as
  ids, replays rebuild the answer); gapless `spaceSeq` per space and the global feed cursor `(txid, id)` with an
  `epoch` (409 `CURSOR_FROM_OTHER_EPOCH`, `app:drive:feed:new-epoch` after a restore in place); the feed event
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
  `app:drive:maintain`, `app:drive:reconcile`, `app:drive:store-probe` (checks a bucket's guarantees: conditional
  PUT, copy and multipart completion, HEAD, ranged GET, delete, versioning with expiring old versions, no object
  lock), `app:drive:feed:new-epoch`, `app:drive:spaces:create`, `app:drive:backfill-content-types`.
- **Schema:** `excludedTables` leaves out the client's mirror and host tables (`DriveExternal*`,
  `DriveOutboxEntries`, `DriveFeedConsumerCursors`) and the Core tables the service does not use (`Accounts` included:
  a space's owner is `ownerPrincipalKey`). A database taken over from a client 0.9 host drops
  `DriveSpaces.accountId` with `--allowDestructive`. `app/config/app/CloudDrive/Server/` is the mount point of the
  host's configuration files.
