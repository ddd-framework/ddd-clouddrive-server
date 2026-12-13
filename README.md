# ddd-clouddrive-server

The drive service of [mgamadeus/ddd](https://github.com/ddd-framework/ddd): the cloud drive as a deployment of its own.
It keeps the drive's metadata in its own PostgreSQL database and the bytes in its own S3-compatible bucket, scans
uploads with clamd, renders Office files to PDF, sanitises SVG, runs ingest and maintenance, and serves the drive over
HTTP to applications that install the client [mgamadeus/ddd-clouddrive](https://github.com/ddd-framework/ddd-clouddrive)
(0.11.3 or later).

- **103 routes** (spaces, nodes and lists with natural sort and filters, versions, the trash over every space and
  single versions in the trash, content and ZIP downloads, uploads, bulk incl. copy, transfers, working copies, change feed, system API, status, probes, metrics): [docs/api.md](docs/api.md), machine-readable in [docs/openapi.yaml](docs/openapi.yaml).
- **Access:** every call carries the host's service credential (normal or read-only); JSON calls also carry a call
  context the host signs with Ed25519. Bytes always pass the host's backend: the service has no ingress, no public
  link and no CORS.
- **Operations:** environment, keys, roles of the image, probes, workers, schema, pooler, monitoring, commands, store
  probe, limits: [docs/operations.md](docs/operations.md).
- **Hardening (2.0.0):** signed JSON job rows with a control store (replays, crash loops per job, leases) and a
  supervisor per consumer with phase deadlines; a web gateway that admits a call before reading its body (per-caller
  limits, 411 / 413 / 415 / 429, a minimum body rate); file, descriptor and process limits on the converter, text merges
  through it: [docs/operations.md](docs/operations.md) › Job queue, Web gateway, Timeouts, Converter isolation.
- **Multi-tenant mode (3.0.0):** one deployment serves several host deployments, each with its own database, bucket
  and keys (from 3.2.0 optionally below a key prefix of its own in a bucket that holds other data of the same owner,
  never a second tenant), chosen by a tenant file (`CLOUDDRIVE_SERVER_TENANTS_FILE`). A credential resolves to exactly one tenant;
  every database access, object key, cache and lock key, scratch path and token is bound to it, and a process without
  an active tenant fails closed. Shared consumers with per-tenant shares, a breaker and prober per tenant, one shared
  clamd with outcome-only verdicts. Without the file the service runs single-tenant as before:
  [docs/operations.md](docs/operations.md) › Tenants, [docs/api.md](docs/api.md) › 1.8.
- **Converter sandbox (3.1.0):** Office renditions (LibreOffice) and text merges (`git merge-file`) run each in a
  bubblewrap sandbox of their own (no network, read-only root, a tmpfs per job, a seccomp program refusing SysV IPC,
  memfd and, from 3.2.0, new user namespaces), forced in multi-tenant mode; where the pod's runtime cannot run it, nothing converts (fail closed). The
  web and render pods need gVisor or the shipped seccomp profile with an unmasked `/proc`:
  [docs/operations.md](docs/operations.md) › Converter isolation › Sandbox; a Kubernetes reference:
  [docs/examples/kubernetes-multi-tenant.yaml](docs/examples/kubernetes-multi-tenant.yaml).
- **Moving a 0.9 drive in:** a host that ran the embedded drive (client 0.9) exports it, `app:drive:import-0.9` writes
  it into the empty database in one transaction and `app:drive:import-objects` copies the bucket, sha256-checked:
  [docs/operations.md](docs/operations.md) › Import of a 0.9 drive.
- **Change feed epoch** `<system identifier>.<timeline>.<restore generation>`: a move to another cluster, a failover or
  point-in-time recovery, a restore in place (`app:drive:feed:new-epoch`) and an import each make the hosts' feeds
  start over ([docs/api.md](docs/api.md) › 3.4).
- **Content search:** `inContent=true` finds files by the words and the meaning of their text (PDF, text, Markdown,
  code, CSV; Office with mgamadeus/ddd 4.5), with the passage and its page: a search service (Qdrant) and an embedder inside the cluster, every hit
  accepted by PostgreSQL, one collection and a tenant filter per tenant; off by default, without it the search answers
  by name ([docs/operations.md](docs/operations.md) › Content index, [docs/api.md](docs/api.md) › 4.16).
- **Picture and PDF previews (3.5.0, PDFs 3.6.0):** a released JPEG, PNG, GIF, WebP, HEIC, SVG or PDF (its first page)
  gets WebP previews of 320, 960 and 2048 px, decoded only by Core's pinned decoder and SVG renderer, a PDF's page
  drawn by `pdftoppm` as an isolated process (sandboxed in multi-tenant mode), served cacheable through a delivery
  ([docs/operations.md](docs/operations.md) › Previews, [docs/api.md](docs/api.md) › 4.15). Office documents get the
  pictures of their first page through their PDF rendition where renditions are on, text files a plain-text excerpt
  of their first lines (3.8.0; `app:drive:derivatives:backfill` with `--dryRun`).
- **Large files scanned whole (3.5.0):** the scan limit follows the largest accepted file; clamd.conf is sized to it
  ([docs/operations.md](docs/operations.md) › Malware scan › Large files).

## Requirements

- PHP 8.3 with `ext-pdo_pgsql`, `ext-sodium`, Imagick; `mgamadeus/ddd` 4.3.2 (the `PLATFORM_*` env names, settings
  from config only, the read-only converter sandbox), `mgamadeus/ddd-clouddrive` 1.0 or 2.0 (its entity classes)
- PostgreSQL 15 or later, built with ICU (the service's own database; the database owner role is enough, no
  superuser; the primary, not a standby); a transaction pooler such as PgBouncer is supported
- an S3-compatible bucket for the service alone, or a key prefix of its own in a bucket of the same owner (the named
  store's `prefix` single-tenant, a tenant's `storage/prefix` multi-tenant; `app:drive:store-probe` checks it)
- clamd beside the service (not in the image)
- for Office renditions: LibreOffice; for the converter sandbox bubblewrap and util-linux 2.36.1 or later (all in the
  image)

## Running the image

The release of each version publishes `ghcr.io/ddd-framework/ddd-clouddrive-server:<version>` (nginx and php-fpm on
port 8080, LibreOffice; every answer names its version in `X-App-Release`). One image serves every role:

```bash
# web, one container (local run); in a cluster: the containers `php-fpm` and `nginx` of the same image in one pod
docker run --env-file drive.env -p 8080:8080 ghcr.io/ddd-framework/ddd-clouddrive-server:<version>

# before every rollout, with the NEW image: the schema (direct database host, database owner), dry run first
docker run --env-file drive.env ghcr.io/ddd-framework/ddd-clouddrive-server:<version> \
    php app/bin/console app:drive:schema:apply --dryRun
docker run --env-file drive.env ghcr.io/ddd-framework/ddd-clouddrive-server:<version> \
    php app/bin/console app:drive:schema:apply

# workers (config/system/workers.yaml; from 2.0.0 through the supervisor) and the maintenance loop
docker run --env-file drive.env ghcr.io/ddd-framework/ddd-clouddrive-server:<version> \
    php app/bin/console app:drive:queue:supervise drive_ingest --timeLimit=3600
docker run --env-file drive.env ghcr.io/ddd-framework/ddd-clouddrive-server:<version> \
    php app/bin/console app:drive:maintain
```

**Upgrade order (binding):** build the new image, run `app:drive:schema:apply --dryRun` and then
`app:drive:schema:apply` with the new image, and only then switch the deployments (web, workers, maintenance loop).
Never the other way round: from 0.2.0 the lists sort by the ICU collation `drive_natural` that the apply creates, and
until it exists every list answers 500; from 0.3.0 every version read and write uses the columns
`DriveFileVersions.trashedAt` / `trashedByPrincipalKey` that the apply adds; from 0.4.0 every ingest and file write
sets the picture facts `imageWidth`, `imageHeight`, `aiImageKind` of `DriveBlobs` and `DriveNodes`. 0.5.0 changes no
table (its image runs before the apply; on a database of an unreleased 0.5.0 build the apply drops the withdrawn
column `DriveBlobs.isScanSkipped`); 0.5.1 adds the index `DriveBlobs (state, scanLimitBytes, id)` (the code runs before
it exists). Before 0.5.0 also every host on client 0.15.0 or later, and a
person's root folder named `work` or `.agent` renamed (the maintenance makes it a hidden system folder). 2.0.0: consumers to 0,
a new role and secret for the queue's control store (`PLATFORM_DB_DRIVE_CONTROL_USER` / `_PASSWORD`; the application
role must not be able to write it, else the consumers fetch nothing), the apply (it creates the schema `drive_control`
with that role), rollout with the host steps (supervised consumers, a spool volume
for the web pod, a NetworkPolicy for the render pods), `app:drive:queue:resign --convertLegacyRows`, consumers back up. 2.0.1 changes no table: an empty poll no longer writes
a control store row (the maintenance deletes the 2.0.0 backlog); restart the worker pods when the control store
Secret changes. 2.0.2 changes no table: the control store's trust check reads the roles PostgreSQL runs the
application's connections as (a store on another server needs `controlStore.applicationCredentialsCannotReachControlServer`,
else `CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED`), a job whose lease was taken over is fenced, and
`app:drive:queue:discard-failed` keeps rows it cannot authenticate; switch the consumers together (a 2.0.1 consumer is
not fenced). 2.1.0 changes no table. 3.0.0 adds the partial index `drive_messenger_delivered` and switches the
consumers **before** web and the maintenance loop (a 2.1.0 consumer refuses the new job `DriveIngestBlobMessage`; a
kernel of your own routes it to `drive_ingest`); multi-tenant mode runs `app:drive:control-store:apply` first, then
the apply with `--all-tenants`. 3.1.0 changes no table: renditions and merges in multi-tenant mode need the sandbox runtime on the web and
`drive_render` pods, and new tenant entries start disabled. 3.2.0 changes no table: a program of your own at
`officeRenditions.sandboxSeccompProgramPath` is rebuilt (it must refuse new user namespaces), and a tenant prefix added
to an existing bucket needs its objects copied first (operations › Rollout / Upgrade › 3.2.0). 3.2.1 changes no
table: an image step only (ImageMagick under an allow-list policy, `app:untrusted-input:check-runtime` in the build; a
policy mounted over the image's: operations › Rollout / Upgrade › 3.2.1). 3.3.0 changes no table: an image step only (slot reserves per call class `X-Drive-Call-Class`; an nginx configuration of your own adds two maps: operations › Rollout / Upgrade › 3.3.0). 3.4.0 changes no table: an image step only (429 `REQUEST_RATE_EXCEEDED` with `X-Drive-Refusal: rate` told apart from no free slot, batch restore grants I14B; an nginx configuration of your own adds the `rate` branch and `$drive_retry_after`: operations › Rollout / Upgrade › 3.4.0). 3.5.0 adds two tables and a trigram index (additive; the image runs before them): picture previews on `drive_render`, the content search (Qdrant and an embedder in the cluster, the consumers `drive_derive` and `drive_index`, `app:drive:index:provision` then `reconcile`), and clamd sized to the largest accepted file (operations › Rollout / Upgrade › 3.5.0). 3.5.1 changes no table and needs no reindex: an image step (the preview lane: an nginx or FPM configuration of your own adds it, a host in `x-accel` mode forwards `X-Drive-Call-Class` by the two-line form of docs/api.md 1.7; from 3.15.0 the lane comes from the delivery path), new content index defaults (operations › Rollout / Upgrade › 3.5.1). 3.6.0 changes no table: an image step only (PDF previews on `drive_render`, existing PDFs through the maintenance backfill; operations › Rollout / Upgrade › 3.6.0). 3.7.0 changes no table: an image step only (three request budgets per tenant, interactive, background and preview; the new tenant-file keys only after every pod runs 3.7.0: operations › Rollout / Upgrade › 3.7.0). [docs/operations.md](docs/operations.md) › Rollout / Upgrade, › Job queue, › Tenants.

The variables of `drive.env` (database, bucket, API keys, context public keys, token signing keys, clamd, trusted
proxies) and their formats are in [docs/operations.md](docs/operations.md) › Environment of the service and › Keys and
credentials; the settings (scanner, async ingest, store driver and prefix, ZIP limits) are config files, never env.
Probes: `GET /healthz`, `GET /readyz` (web pods), `app:drive:queue:check-control-store` (consumer pods); metrics:
`GET /metrics` with a credential (queue counts and the age of the oldest ready message per queue,
`drive_queue_oldest_age_seconds`; docs/operations.md › Monitoring).

## As a module

`composer require mgamadeus/ddd-clouddrive-server` registers the module (`extra.ddd-module`) in a kernel of your own;
the reference kernel in `app/` shows what that kernel carries (module registration, the client-to-server class map in
`config/services.yaml`, `excludedTables`, the worker list, the Messenger transports). The skill below lists the steps.

## Documentation

- [docs/api.md](docs/api.md) and [docs/openapi.yaml](docs/openapi.yaml): the API
- [docs/operations.md](docs/operations.md): the operations sheet
- [.claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md](.claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md):
  installation, operation, extension, troubleshooting (agent skill)
- [AGENTS.md](AGENTS.md): code map and rules for contributors
- [CHANGELOG.md](CHANGELOG.md)

The host side (credential and signing key, download modes, change feed, upgrade of a host from client 0.9) is
documented in the client's README.

## Contributing

A pull request sets no version: it leaves `composer.json` as it is and writes its changelog entry under
`## Unreleased`; the maintainer versions at release. Commit messages follow Conventional Commits. See
[AGENTS.md](AGENTS.md).

## License

MIT, see [LICENSE](LICENSE).
