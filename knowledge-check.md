# Knowledge check 1.0.0

Version: 1.0.0
Since: v0.5.3

## Changelog entries

- **Renamed env variables of the service** (`CLOUDDRIVE_SERVER_API_KEYS`, `CLOUDDRIVE_CONTEXT_PUBLIC_KEYS`,
  `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS`, `CLOUDDRIVE_SERVER_CLAMD_URL`, `CLOUDDRIVE_SERVER_TRUSTED_PROXIES`) and Core's
  renames the deployment sets (`PLATFORM_DB_DEFAULT_*`, `PLATFORM_STORAGE_CLOUDDRIVE_*`, `PLATFORM_LOGGING_WORKSPACE`)
  — `docs/operations.md` › Environment of the service, Keys and credentials, rotation; `docs/api.md` (credentials,
  contexts, tokens); SKILL.md › install step 2 (rename map and stages added in this pass), step 6, task rows, the 401 /
  403 troubleshooting rows; `references/code-map.md` (`DriveServiceCredentials`, `DriveContextVerifier`);
  `app/config/symfony/default/packages/framework.yaml` (trusted proxies); `renames.json` (five `envVar` entries,
  `ddd-renames validate`: 0 problems).
- **Settings only, the env reads are gone** (`asyncIngest`, `asyncTransfer`, `malwareScanner`, `archives.maxFiles` /
  `maxTotalBytes`, Core's driver, proxy mode, table prefix, store driver / path style / prefix / HTTP version, issues
  target and service name, workers definition file) — `docs/operations.md` › the settings table after the environment
  ("No setting is read from the environment"); SKILL.md step 2; `references/code-map.md` (`asyncTransfer`);
  README › "The variables of `drive.env`" (settings are config files, never env).
- **Changed (clamd):** address env only, `ClamdDriveMalwareScannerService::ADDRESS_ENV_NAME`; `clamd.address` /
  `clamd.addressEnv` gone — SKILL.md step 2; `docs/operations.md` environment table. No knowledge names the old keys.
- **Changed `CloudDriveServerEnvironment::DEFAULT_VALUES`** — `references/code-map.md` `CloudDriveServerEnvironment`
  row (added in this pass); `docs/operations.md` (defaults column of the environment table, `Base.Database` setting).
- **Added stages of the suites** (`@stages/test`, `@stages/test-async-ingest`, `.dockerignore`) — `docs/operations.md`
  (the paragraph after the settings table); SKILL.md step 2 (added in this pass).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `ClamdDriveMalwareScannerService::ADDRESS_ENV_NAME` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md (install step 2) |

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v0.5.3..HEAD` and `## Unreleased`.

- **Verification:** no old name is read anywhere: PHP, reference kernel config, Symfony config, `Dockerfile`,
  `docker/` (entrypoint, nginx, php-fpm, probe), tests and docs (the repository ships no cluster manifests; the
  deployment's `drive.env` follows `docs/operations.md`). Every env reader reads one constant
  (`DriveServiceCredentials::ENV_NAME`, `DriveContextVerifier::ENV_NAME`, `DriveContentTokensService::SECRET_ENV_NAME`,
  `ClamdDriveMalwareScannerService::ADDRESS_ENV_NAME`, `APP_RELEASE`); none chains two names, no
  `Config::getSetting()` with a legacy env variable. `renames.json` covers the five service renames; Core's renames are
  in Core's map; the env → setting moves cannot be an `envVar` rename (target is a config key) and are upgrade step 2
  of the CHANGELOG. Suites: unit 147, kernel 28, integration 151 green (PostgreSQL 18; against the unreleased Core
  branch the integration run needs `PLATFORM_DB_PRODUCTION_HOSTS` / `_PORTS` set, a released Core does not ask); the
  client's 75 integration tests green against this service.
- **Skills new or updated, their `description` triggers:** `ddd-module-clouddrive-server-specialist` — description
  unchanged (1,019 characters, quoted, no `#`; "CLOUDDRIVE_SERVER_* env", "deploying or upgrading it", "rotating a
  secret" cover the rename); `metadata.version` 1.0.0; step 2 names the rename map and the suites' stages. No new skill.
- **References and READMEs updated:** `references/code-map.md` `CloudDriveServerEnvironment` row (defaults only, the
  settings in the reference kernel's config).
- **Stale knowledge removed:** none left; the feature commit had rewritten operations.md, api.md, SKILL.md, code-map
  and README. The client package (`ddd-clouddrive` 1.0, `references/scan-and-malware-scanners.md`) names the new
  service names; no other env-cut package names an old one.
- **ddd-standards:** secrets and platform values in env, settings in the reference kernel's config and stage files;
  the token signing keys stay the service's own HMAC key list (drive tokens verified by the service, not JWT links of a
  host; unchanged format, only the name).
- **Trigger questions:**
  - "We upgraded the drive service to 1.0 and every host call answers 401 CREDENTIAL_* — what do we rename?" →
    `ddd-module-clouddrive-server-specialist` (troubleshooting 401 row, install step 2, operations sheet).
  - "How do I turn off async ingest for the drive service on one stage now that CLOUDDRIVE_ASYNC_INGEST is gone?" →
    `ddd-module-clouddrive-server-specialist` (step 2; operations sheet settings table and stage files).
