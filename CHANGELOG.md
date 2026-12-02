# Changelog

## Unreleased

- Activity is recorded again: accesses (`VIEWED`, `DOWNLOADED` with `clientIp`), host events (C15) and the context of
  changes were never written. The server's `DriveActivityEvent` / `DriveActivityEvents` name the server's
  `DriveActivityEventsService` (`SERVICE_NAME`; the client's names a class it does not ship, so `insert()` answered
  null), and the per-process check of the table and the `clientIp` column is gone (on PostgreSQL the schema manager
  lists the mixed-case names quoted, so the check never found them). The activity table is part of the schema: a
  missing table or column, or a failed write, fails the call (a fetch records its access before the first byte)
  instead of leaving it unrecorded. `tests/Kernel/EntityServiceResolutionTest.php` checks that every persisted
  server entity resolves its service.
- Uploads by attempt: every single PUT (F3, I16) writes an object of its own (`<space>/uploads/<blob id>-<random>`)
  and becomes the content only by a compare and set while the blob is still UPLOADING (else 409 `UPLOAD_COMPLETED`, its object
  deleted); the completion locks the blob row. `app:drive:maintain` deletes attempt objects no row points at (only
  below the attempt prefix of finished blobs), purge and erase take them along. New column
  `DriveBlobs.uploadAttemptsSweepAfter`.
- The drive as its own service (`docs/api.md`, `docs/openapi.yaml`): reference kernel and image (nginx, php-fpm, LibreOffice), all 88
  routes and the probes, credentials NORMAL / READ_ONLY, EdDSA call contexts with `kid`, `cb` and registration,
  operation keys (lease 5 min, kept 7 days, results as ids), delivery / upload / working-copy tokens, gapless
  `spaceSeq` and the global feed cursor `(txid, id)`, two-step transfers, `SPACE_ERASED`, Messenger on Doctrine
  without notify, clamd with retry and signature age, own SVG sanitiser, trusted proxies, log redaction,
  `app:drive:reconcile`, `excludedTables` for the client's mirror tables.
- Byte routes `/drive-content/*` are internal (bytes always pass the application's backend): every
  call takes the host's service credential plus the token of its purpose (`DriveByteRoute`; 401 without credential,
  READ_ONLY reads only); tokens are bound to the issuing host; an expired delivery token answers 403 `TOKEN_EXPIRED`.
  Removed: the 307 way back, `returnUrl` on E3 and K13, CORS (`contentCorsOrigin`, `CLOUDDRIVE_CONTENT_CORS_ORIGIN`),
  `tokens.maxReturnUrlLength`.
- Operations: the process environment reaches Core whatever `variables_order` says;
  `app:drive:schema:apply` creates only `pg_trgm` and `unaccent` (database owner, no superuser); fixed `kid` format;
  every byte answer carries `Referrer-Policy`, `X-Content-Type-Options`, refusals `Cache-Control: no-store`; the
  image uses Imagick instead of GD and runs FPM and nginx as separate foreground roles; the worker list ships as
  `config/system/workers.yaml`; the suite runs through PgBouncer in transaction mode (compose profile `pooler`) and
  with a store prefix.
- Fixed: the image's nginx passed nothing to PHP-FPM (no `fastcgi_pass`) and served `index.php` as a file; the probes
  answer JSON now and the image build checks them through nginx and FPM (`docker/probe-check.sh`). `composer.json` pins no
  platform (a library); the image resolves on its own PHP 8.3.
- Fixed: `app:drive:schema:apply --dryRun` failed on an empty database (the diff needs `ddd_ci_ai`);
  the dry run now runs the ensure statements and the diff in a transaction it rolls back. `app:workers:check`
  reported `DEFINITION_FILE_MISSING`: the kernel sets `Common.Workers` `definitionFile` to the package's
  `config/system/workers.yaml`. `excludedTables` also leaves out the Core tables the service does not use (Roles,
  LoginTokens, Crons, CronExecutions, Issues*, EncryptionScopes*, CacheScopeInvalidations); `Accounts` stays for the
  client's foreign key, `Worker*` for the worker monitoring.
- Fixed (server review): the working-copy token carries its `driveBlobId` (PUT_STAGED only on a blob staged in an entry
  of exactly this copy, READ_RESTORE only on a blob staged in it or of a version; I14 404 otherwise); store deletes of
  purges, erases and cancels run after the outermost commit; dedup reuse holds the released blob `FOR SHARE`, the
  purge mark is a locked conditional update (F5 answers 409 `BLOB_PURGED`); writes into a trashed or transfer-held
  folder answer 409 `FOLDER_TRASHED` / `NODE_LOCKED_BY_TRANSFER`, trash marks a whole subtree in one statement, a purge
  skips trashed folders holding live nodes and nodes held by a transfer; operation records carry a lease token
  (complete and release only with it) and long operations extend the lease on their own connection; READ_ONLY D4 and
  E4 write nothing; a single PUT on a parts blob aborts the multipart upload and clears it; the I8 record keeps ids
  only and a replay mints fresh tokens; K16 also counts working-copy entries as users; unknown routes and wrong
  methods answer 404 / 405 JSON on every path of the service (the error sub-request skips the drive checks); the image's php.ini shows no errors
  to a client (`display_errors` off, log to stderr).
- Client 0.10: `DriveSpace` has no `accountId` / `account` any more (owner = `ownerPrincipalKey`); `Accounts` and the
  client's host tables (`DriveOutboxEntries`, `DriveFeedConsumerCursors`) join `excludedTables`, the service's schema
  is exactly its own tables plus `Worker*` (`ExcludedTablesTest`). A database from 0.9 drops `DriveSpaces.accountId`
  with `--allowDestructive`. `DriveChangeEventPayload` and `DriveStagedBlobUpload` come from the client; no class is
  shipped by both packages. `app/config/app/CloudDrive/Server/` is the (empty, versioned) mount point of the host's
  configuration files.
- Operations before 0.1.0: `X-App-Release` on every answer (`APP_RELEASE`, build argument of the image, `dev`
  without one); `CLOUDDRIVE_SERVER_TOKEN_SECRET` is a comma list for rotation (first signs, all verify); graceful stop
  (`STOPSIGNAL SIGQUIT`, FPM `process_control_timeout` and nginx `worker_shutdown_timeout` 120 s, preStop and grace
  period documented); `GET /metrics` (L4, Prometheus text, credential without context: queues incl. `drive_failed`,
  scanner, stale transfers); the feed's `epoch` on every J1 page, request parameter `epoch`, 409
  `CURSOR_FROM_OTHER_EPOCH` for a foreign epoch or a cursor beyond the newest transaction, `app:drive:feed:new-epoch`
  after a restore in place (table `DriveRestoreGenerations`); the image installs the committed `composer.lock`
  (stage `lock-file` resolves it on the image's PHP).
- `app:drive:store-probe`: checks the configured bucket (conditional PUT, copy and multipart completion through the
  adapter and in the store itself, HEAD, ranged GET, delete, versioning with expiring old versions, object lock) below
  its own prefix and cleans up; table with pass/fail/unsupported, exit 1 when a required guarantee is missing.
