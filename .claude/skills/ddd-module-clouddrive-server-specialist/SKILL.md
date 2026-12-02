---
name: ddd-module-clouddrive-server-specialist
description: "Installs, runs and extends mgamadeus/ddd-clouddrive-server, the drive as its own HTTP service: reference kernel and image (nginx, php-fpm, LibreOffice; clamd beside it), excludedTables for the DriveExternal mirror tables, app:drive:schema:apply, workers drive_ingest / drive_ingest_bulk / drive_render / drive_transfer on the Doctrine transport, app:drive:maintain, app:drive:reconcile, credentials NORMAL and READ_ONLY, EdDSA call contexts with kid and cb, operation keys, delivery / upload / working-copy tokens, the change feed, two-step transfers, internal byte routes with credential plus token (host serves downloads by stream or X-Accel-Redirect), log redaction. Use when installing or deploying the drive service, adding a route, a 401 with a CONTEXT_* or CREDENTIAL_* reason, a 409 NODE_LOCKED_BY_TRANSFER or BLOB_IN_USE, the schema diff wants DriveExternal tables, a token expires, a restore left objects missing, or a worker does not drain."
metadata:
  author: mgamadeus
  version: 0.1.0
  framework: mgamadeus/ddd-clouddrive-server >= 0.1.0
---

# DDD CloudDrive Server Specialist

The drive as its own HTTP service. `docs/api.md` is the API (routes, access, tokens, data shapes, semantics; twin
`docs/openapi.yaml`), `AGENTS.md` the code map, `docs/operations.md` the operations sheet.

## Installation

1. Build the image from `Dockerfile` (reference kernel `app/`, PHP 8.3). The Doctrine models are generated in the build.
2. Create an own PostgreSQL database and pooler pool; set the environment of `docs/operations.md` (credentials as
   SHA-256 hashes, context public keys, token secret, bucket, clamd address, trusted proxies).
3. **Exclude the mirror tables.** `Base.Repo.database.excludedTables` is read from the application config
   (`app/config/app/Base/Repo/database.php`, the whole file); a module cannot bring it. The reference kernel lists the
   entity classes (not table names):
   `DDD\Domain\CloudDrive\Entities\External\DriveExternalSpace`, `…\DriveExternalItem`, `…\DriveExternalRendition`.
   The schema diff, ShowEntitySql and CopyToPostgres then skip `DriveExternalSpaces`, `DriveExternalItems`,
   `DriveExternalRenditions`, and writing through their repos is refused. A kernel of your own must carry the same
   list; `tests/Kernel/ExcludedTablesTest` proves it for the reference kernel. The same list leaves out the Core
   tables the service does not use (Roles, LoginTokens, Crons, CronExecutions, Issues, IssueGroups, IssuesJobStates,
   EncryptionScopes, EncryptionScopePasswords, CacheScopeInvalidations); `Accounts` stays while the client's
   `DriveSpace::$account` makes Core generate a foreign key to it, `Worker*` stays for the worker monitoring.
   `app/config/app/Common/Workers.php` points `definitionFile` at the package's `config/system/workers.yaml`.
4. Run `app:drive:schema:apply` as the pre-rollout job (direct host, schema owner).
5. Start the consumers and the `app:drive:maintain` loop (operations sheet), clamd beside the image.
6. Hand each host its credential and register its context public key.
7. No ingress for the service. A host in `x-accel` mode adds the internal nginx location of `docs/api.md` 1.7 (it sets
   the credential); the sandbox transfer proxy forwards `/drive-content/workingCopies/*` and sets the credential.

## Request pipeline

`DriveRequestSubscriber` → credential (`Authorization: Bearer`, READ_ONLY refuses mutating routes) → context
(`X-Drive-Context` compact JWS EdDSA, or `X-Drive-Context-Id` after A1 for a header line from 6 KiB; `iss`, `aud`,
`exp - iat` ≤ 60 s, `cb` = hash of the call) → `#[DriveRoute]` checks (SYSTEM-only, rights) → `X-Drive-Operation-Key`
on mutating routes (lease 5 min, kept 7 days, results as ids, replay answers `X-Drive-Operation-Replayed: true`).
Byte routes `/drive-content/*` (`#[DriveByteRoute]`) are internal (bytes always pass the host's
backend, no ingress): the host's credential (401 without it, even with a valid token; READ_ONLY reads only) plus the
token of the purpose, no context. Delivery tokens in `?token=` (60 s, then 403 `TOKEN_EXPIRED`; the host gets a fresh
one per request), upload and working-copy tokens in `X-Drive-Token`; every token is bound to the issuing host; HMAC
with `CLOUDDRIVE_SERVER_TOKEN_SECRET` (no fallback). Callers: the host's PHP (`stream` mode, uploads), the host's nginx
(`x-accel` mode, internal location from `docs/api.md` 1.7, it sets the credential) and the runner's transfer proxy
(it sets the credential).

## Adding a route

Controller method under `src/Presentation/Api/Server/CloudDrive/`, `#[DriveRoute]` with the right `resultKind`, a
DTO, a builder in `DriveServerResponses` when replays must rebuild it, a test in `tests/Integration/`, the route in
`docs/api.md` and `docs/openapi.yaml` first.

## Troubleshooting

| Symptom | Cause |
|---|---|
| 401 `CONTEXT_INVALID` | signature, `kid` or `cb` wrong; `CONTEXT_ISSUER_MISMATCH` only after a valid signature |
| 409 `NODE_LOCKED_BY_TRANSFER` | a PREPARED transfer holds the source: the host finalizes (H4); L1 and app:drive:maintain list stale ones |
| 409 `BLOB_IN_USE` on K16 | a version still uses the blob |
| 401 on `/drive-content/*` with a valid token | the credential is missing: the host's nginx location or the transfer proxy does not set `Authorization` |
| 403 `TOKEN_INVALID` on a fresh token | it was issued to another host deployment, or the blob is not of the working copy's space |
| 403 `TOKEN_EXPIRED` | the host reused a delivery path; it must call E3 per request |
| schema diff wants `DriveExternal*` | excludedTables missing in the kernel's `database.php` |
| reads answer 404 after a restore | `app:drive:reconcile` found the object missing (`STORE_OBJECT_MISSING`) |
| blobs stay `SCAN_FAILED` | clamd unreachable or signatures older than 72 h; maintenance rescans |
