# ddd-clouddrive-server — agent notes

The drive as its own service: `mgamadeus/ddd-clouddrive-server`, a library with
`extra.ddd-module` plus a reference kernel (`app/`) the image is built from. The client `mgamadeus/ddd-clouddrive`
talks to it over HTTP; this package owns the drive tables, the bucket and the jobs. Code and docs in English. Core
conventions apply (no `private`, no `final`, uninitialized nullable entity properties read with `??`).

## Map

| Where | What |
|---|---|
| `src/Presentation/Api/Server/CloudDrive/` | the 89 routes (`Drive*Controller`), DTOs, `Security/` (credentials, EdDSA context, operation keys, byte-route attribute, log redaction) |
| `src/Domain/CloudDrive/Entities/Server/` | server entities and value objects (derived from the client's, `Server` in every layer) |
| `src/Domain/CloudDrive/Repo/DB/Server/` | repositories and shipped Doctrine models |
| `src/Domain/CloudDrive/Services/Server/` | the services (spaces, nodes, versions, blobs, working copies, changes/feed, transfers, maintenance, reconcile) |
| `src/Symfony/Commands/CloudDrive/` | `app:drive:*` |
| `config/` | module config (`CloudDrive.Server.settings`) and `services.yaml` (client id → server class map) |
| `app/` | reference kernel: `config/app/Base/Repo/database.php` (excludedTables), Symfony config, `public/index.php` |
| `docs/api.md`, `docs/openapi.yaml` | the API: access, tokens, routes, data shapes, semantics |
| `docs/operations.md` | operations sheet |

## Rules that bite

- **Route attribute `DriveRoute`** declares `mutating`, `systemOnly`, `operationKey`, `resultKind`, `withoutContext`;
  `DriveRequestSubscriber` enforces credential kind, context, rights and the operation key from it. Byte routes under
  `/drive-content` carry `DriveByteRoute(mutating)` instead: credential required (401), READ_ONLY refused on writes,
  no context. A route of either prefix without its attribute is refused.
- **Bytes always pass the host**: no ingress, no public link, no 307, no CORS. Every token names
  the host it was issued to (`h`, from the issuing call's credential); `DriveContentTokensService` refuses it with any
  other host's credential.
- **Operation keys** store result ids, never bodies; a replay rebuilds the answer (`DriveServerResponses`). Add a
  `resultKind` when a route answers a new type.
- **Class map**: `X::newInstance()` resolves the client id to the server class; a static
  `ClientClass::getRepoClassInstance()` does not. Use the server class (`\DDD\Domain\CloudDrive\Entities\Server\…`).
- **Body lists** arrive as `stdClass` elements: `DriveServiceController::toArrays()`.
- **Transactions**: only transaction advisory locks; no session `SET`; Messenger on Doctrine with `use_notify: false`.
- **Mirror tables** `DriveExternal*` are the host's: excluded in the reference kernel, never written here.
- **Duplicates of client classes** (`tests/ModuleNamespacesTest::DUPLICATES_PENDING_CLIENT_CHANGE`) only shrink.

## Tests

`php vendor/bin/phpunit` runs unit and kernel suites; with a local PostgreSQL in Docker and
`DDD_CLOUDDRIVE_SERVER_TEST_DB=1` also the integration suite (`DDD_CLOUDDRIVE_SERVER_TEST_DEBUG=1` surfaces
exceptions). Plain `php`, never `bin/php`; target PHP 8.3.

## Pending client changes

Principal-key fields; `spaceKey`, `spaceSeq`, `txid` on client entities; the new value objects (tokens, restore grant,
staged blob upload, reservation `uploadUrl`/`uploadToken`, transfer result, `DriveFileWriteFields`,
`DriveFileVersionState(s)`, settings VOs, blob facts on `DriveWorkingCopyFile`, DTO additions such as `etag`);
removal of the duplicated MessageHandlers and Commands; `objectType` in set answers names server classes.
