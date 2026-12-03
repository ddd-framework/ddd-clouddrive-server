# ddd-clouddrive-server — agent notes

The drive as its own service: `mgamadeus/ddd-clouddrive-server`, a library with
`extra.ddd-module` plus a reference kernel (`app/`) the image is built from. The client `mgamadeus/ddd-clouddrive`
talks to it over HTTP; this package owns the drive tables, the bucket and the jobs. Code and docs in English. Core
conventions apply (no `private`, no `final`, uninitialized nullable entity properties read with `??`).

## Map

| Where | What |
|---|---|
| `src/Presentation/Api/Server/CloudDrive/` | the 101 routes (`Drive*Controller`), DTOs, `Security/` (credentials, EdDSA context, operation keys, byte-route attribute, log redaction) |
| `src/Domain/CloudDrive/Entities/Server/` | server entities and value objects (derived from the client's, `Server` in every layer) |
| `src/Domain/CloudDrive/Repo/DB/Server/` | repositories and shipped Doctrine models |
| `src/Domain/CloudDrive/Services/Server/` | the services (spaces, nodes and lists, node copies, ZIP downloads, versions, blobs, working copies, changes/feed and its epoch, transfers, maintenance, reconcile, import of a 0.9 drive and its objects) |
| `src/Symfony/Commands/CloudDrive/` | `app:drive:*` |
| `config/` | module config (`CloudDrive.Server.settings`) and `services.yaml` (client id → server class map) |
| `app/` | reference kernel: `config/app/Base/Repo/database.php` (excludedTables), Symfony config, `public/index.php` |
| `docs/api.md`, `docs/openapi.yaml` | the API: access, tokens, routes, data shapes, semantics |
| `docs/operations.md` | operations sheet |
| `.claude/skills/ddd-module-clouddrive-server-specialist/` | installation, operation, troubleshooting; `references/code-map.md` names every class |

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
- **Class map**: `X::newInstance()` resolves the client id to the server class; a static `getRepoClassInstance()`
  call on the client class does not. Use the server class (`\DDD\Domain\CloudDrive\Entities\Server\…`).
- **Body lists** arrive as `stdClass` elements: `DriveServiceController::toArrays()`.
- **Transactions**: only transaction advisory locks; no session `SET`; Messenger on Doctrine with `use_notify: false`.
- **Schema before code**: new DDL (a collation, a table, an index) is additive and created by `app:drive:schema:apply`;
  operators run it with the new image before the deployments switch (`docs/operations.md` › Rollout / Upgrade). Code
  that needs it (e.g. `COLLATE "drive_natural"` in every list) answers 500 until then, so the changelog entry says
  "Upgrade: run `app:drive:schema:apply` …".
- **Archive plumbing** (`DriveArchivePaths`, `DriveArchiveZipWriter`, `DriveArchiveObjectChunkReader`) is `#[Exclude]`
  and built with `new`; helpers are named classes, not closures held in properties.
- **Mirror tables** `DriveExternal*` are the host's: excluded in the reference kernel, never written here.
- **Duplicates of client classes** (`tests/ModuleNamespacesTest::DUPLICATES_PENDING_CLIENT_CHANGE`) only shrink.

## Tests

`php vendor/bin/phpunit` runs unit and kernel suites; with a local PostgreSQL in Docker and
`DDD_CLOUDDRIVE_SERVER_TEST_DB=1` also the integration suite (`DDD_CLOUDDRIVE_SERVER_TEST_DEBUG=1` surfaces
exceptions). Plain `php`, never `bin/php`; target PHP 8.3.

## The client

`mgamadeus/ddd-clouddrive` 0.11 (floor 0.11.3) holds the entity classes and the host side; no class is shipped by both
packages (`tests/ModuleNamespacesTest`, its list of pending duplicates is empty and only shrinks). A change of a shared entity
lands in the client first; the server class repeats the client class's attributes (`ServerEntityParityTest`).

## Contributing: versions and commit messages

- **A pull request never sets a version.** Leave `version` in `composer.json` as it is and add no version heading to
  `CHANGELOG.md`; write the entry under `## Unreleased`. The maintainer sets the version at release, renews and commits
  `composer.lock` (`docs/operations.md` › Image and lock) and tags `vX.Y.Z`; the release workflow refuses a tag that
  differs from `composer.json` and builds the image `ghcr.io/ddd-framework/ddd-clouddrive-server:X.Y.Z`.
- **Commit messages follow [Conventional Commits](https://www.conventionalcommits.org/):** `feat: …`, `fix: …`,
  `docs: …`, `refactor: …`, `test: …`, `chore: …`, optionally with a scope; a breaking change carries `!` after the
  type or a `BREAKING CHANGE:` footer, and its changelog entry says what an operator or host must change.
- **Rebase on the current `main` before the merge,** so that only real code conflicts remain.
- **A route changes `docs/api.md` and `docs/openapi.yaml` in the same change;** an operational change
  `docs/operations.md`.
- **No application terms in the package:** no application's name and no logic only one application has; hosts
  individualise through configuration files and hooks.
- **Tags are never moved or deleted.** A mistake in a release is fixed by a new patch version.
