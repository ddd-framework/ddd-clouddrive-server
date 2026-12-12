# Knowledge check 3.1.0

Version: 3.1.0
Since: v3.0.2

## Changelog entries

- Office renditions and text merges work in multi-tenant mode again, each job in a bubblewrap sandbox of its own (isolation `sandbox`, `DriveConverterIsolationService::runConverterInSandbox()` on Core's `IsolatedProcess::createSandboxed()`): fresh user, pid, ipc, mount, uts, net and cgroup namespaces (loopback only: no socket to clamd, a database or the store), the image and the job's working directory read-only (below the tenant's own temp directory), every write in a tmpfs of the tenant's `limits.renditionScratchBytes` (else `officeRenditions.sandboxScratchBytes`, 256 MiB), the result on standard output with a cap, time, address space, file size, descriptor and process limits, every process ended with the job. The sandbox's root and `/dev` are read-only (mgamadeus/ddd 4.3.1; `DriveConverterIsolationService::findWritableMountProblem()` keeps the sandbox off on a Core that leaves them writable). The source and result bytes are reserved first; a merge in a web process also against the tenant's `webScratchBytes`. — SKILL.md › Converter isolation (Sandbox) and › Multi-tenant mode (Scans); `docs/operations.md` › Converter isolation › Sandbox; code-map › `DriveConverterIsolationService`; host view `docs/api.md` 1.8
- Fails closed: a process that cannot run the sandbox (no bubblewrap, no user namespaces, a masked `/proc`; probed once per process, `DriveConverterIsolationService::findSandboxProblem()`) converts and merges nothing: renditions are off there (L2), a render job stores the transient failure `UNAVAILABLE`, merges answer `NOT_MERGEABLE`, L1 names the reason in `converterSandboxProblem` and `drive_renditions_problem` is 1. Never an unsandboxed converter. — `docs/operations.md` › Sandbox ("Without the sandbox nothing converts"); `docs/api.md` 1.8, L1, L4; `docs/openapi.yaml` (`converterSandboxProblem` added in this pass); SKILL.md › Converter isolation
- Single-tenant deployments may choose the sandbox with `officeRenditions.isolation: 'sandbox'`; settings `sandboxScratchBytes`, `sandboxSeccompProgramPath`. Nothing changes for them otherwise. — `docs/operations.md` › Sandbox (settings table); SKILL.md › Converter isolation (`isolation` values)
- The image ships bubblewrap; `docker/seccomp/converter-sandbox.json` is a seccomp profile for the pods that run the sandbox (Docker's default plus `clone`, `unshare`, `mount`, `umount2`, `pivot_root`; rebuilt by `docker/seccomp/build-converter-sandbox-profile.php`). Test suite `sandbox` (`tests/Sandbox/run-in-image.sh`, a CI job, under that profile): isolation between two tenants' jobs (processes, files, secrets, network, IPC, no writable mount beside `/tmp`), every limit, documents with a load macro, a linked picture, linked local files and a spreadsheet's reference to a local file, LibreOffice and git inside the sandbox, and renditions and merges off in a default container. `tests/Sandbox/run-mutations.sh` breaks each guarantee and expects its test to fail. — `docs/operations.md` › Sandbox › Runtime (shipped seccomp profile) and the closing paragraph on `tests/Sandbox`; code-map › `DriveConverterIsolationService`
- The image builds a seccomp program for the sandbox (`docker/sandbox-seccomp`, for the image's architecture) and uses it by default (`officeRenditions.sandboxSeccompProgramPath`): SysV shared memory, message queues and semaphores and `memfd_create` are refused in every job, so a job holds no memory beside its limits. Multi-tenant mode refuses the sandbox without the program; the runtime probe checks it is in force. — `docs/operations.md` › Sandbox › System calls; SKILL.md › Converter isolation; code-map (source path)
- Onboarding without a race: `app:drive:schema:apply --tenant=<id>` and `app:drive:store-probe --tenant=<id>` also run for an entry with `enabled: false` (`DriveTenantCommandSubscriber::DISABLED_TENANT_COMMANDS`, `DriveTenantRegistry::findVerifiedTenant()`); a new entry is added disabled, gets its schema and store check, and is enabled afterwards. Every other command, request and job still treats a disabled entry as not served. — `docs/operations.md` › Tenants › Onboarding a tenant (steps 4–6); SKILL.md › Multi-tenant mode (Onboarding); the example's header
- The `app:drive:schema:apply` dry run names the target database before each block (`-- target database: <database> on <host> (tenant <id>)`, `(the service's database)`, `(the control store, schema <schema>)`; `DriveSchemaApply::buildTargetDatabaseLine()`). — `docs/operations.md` › Onboarding a tenant (step 5); SKILL.md › Onboarding ("dry run first")
- A reference Kubernetes deployment of multi-tenant mode: `docs/examples/kubernetes-multi-tenant.yaml` (placeholders only; gVisor for the web and render pods). — `docs/operations.md` › Tenants › Rollout; README (Converter sandbox bullet); SKILL.md › Onboarding
- Text merges run under an address-space cap of their own at every isolation level (`DriveTextMergeService::MERGE_ADDRESS_SPACE_BYTES`, 1 GiB; the largest texts need 768 MiB) and, in the sandbox, at most 16 processes; above it a merge is `NOT_MERGEABLE`. — `docs/operations.md` › Converter isolation (Text merges) and › Sandbox › Limits; code-map › `DriveTextMergeService`
- A rendition reads its source only up to the blob's recorded size (`DriveBlobsService::copyObjectToFileUpTo()`) and refuses a stored object whose size differs (`UNAVAILABLE`, tried again later). — `docs/operations.md` › Sandbox › Limits and › Tenants › Scratch
- Scratch reservations count every byte once (a process holds the larger of its reservation and its written files) and check apart: the configured room (`DriveBlobsService::findConfiguredScratchBytes()`, every tenant), the free space (reserved bytes not written yet) and a web pod's tenant budget `webScratchBytes` (the tenant's own processes only). Before, another tenant's reservations counted against a tenant's allowance and written bytes counted twice. A directory removed while it is measured is no error, and a merge whose reservation fails answers `NOT_MERGEABLE`. — `docs/operations.md` › Tenants › Scratch
- `DriveConverterIsolationService::findWritableMountProblem()` also refuses a writable bind that is not bound again read-only (`--bind`, `--dev-bind`, their `-try` forms, `--bind-fd`, `--overlay`, `--tmp-overlay`). — `docs/operations.md` › Sandbox › Code (Availability)
- The image's `Base/Database.php` turns `requireActiveScope` on by itself in multi-tenant mode (`CLOUDDRIVE_SERVER_TENANTS_FILE` set); a multi-tenant deployment needs no database file of its own. — `app/config/app/Base/Database.php` docblock; `docs/operations.md` › Rollout › 3.1.0 step 4; SKILL.md › Multi-tenant mode (Mode); the example (no database file mounted)
- `DriveOfficeRenditionsService::createConvertProcess()` (deprecated before) and `DriveConverterIsolationService::buildConverterCommand()` throw `UNAVAILABLE` for the sandbox and in multi-tenant mode (never an unsandboxed converter there). `createConvertProcess()` is removed in the next major; `buildConverterCommand()` stays the command line of the uid levels (`runConverter()`). — `docs/operations.md` › Sandbox › Code ("Outside the sandbox"); wording corrected in this pass: `buildConverterCommand()` is still `runConverter()`'s builder for the uid levels, only `createConvertProcess()` goes in the next major
- Multi-tenant deployments that want renditions and merges give the `drive_render` consumers and the web pods a runtime that runs the sandbox: recommended gVisor (or a comparable isolated runtime; the gVisor behaviour was checked only in a nested `runsc` on arm64, not in a cluster or on amd64); otherwise the shipped seccomp profile with an unmasked `/proc` (Docker: `seccomp=docker/seccomp/converter-sandbox.json`, `systempaths=unconfined`, on AppArmor hosts a profile that allows `mount`; Kubernetes: a `Localhost` profile and `procMount: Unmasked`). `seccomp=unconfined` / `apparmor=unconfined` only on development machines. Count each job's tmpfs in the pod's memory limit (docs/operations.md › Converter isolation › Sandbox, Rollout › 3.1.0: the operator's steps from 3.0.x). The ingest, transfer, maintenance and prober pods keep their runtime. Without it nothing changes. — `docs/operations.md` › Rollout / Upgrade › 3.1.0 (operator steps from 3.0.x, rewritten in this pass) and › Sandbox › Runtime; the example's header and drive-render comments
- Single-tenant installations with `officeRenditions.isolation: 'sandbox'` outside the image must provide the seccomp program at `/usr/local/lib/clouddrive/converter-sandbox.bpf` (build it with `docker/sandbox-seccomp`), point `sandboxSeccompProgramPath` to their own, or set it empty (no filter); otherwise renditions and merges answer `UNAVAILABLE` / `NOT_MERGEABLE` and L1 names the reason. — `docs/operations.md` › Rollout › 3.1.0 (last paragraph) and › Sandbox (settings table)
- Multi-tenant deployments that mounted their own `Base/Database.php` only for `requireActiveScope` can drop it (keep it in sync with the image's file otherwise, the key included). — `docs/operations.md` › Rollout › 3.1.0 step 4
- Pod Security `restricted`: the sandbox runs there only under gVisor; the seccomp-profile variant needs `procMount: Unmasked`, which `restricted` does not allow (renditions and merges stay off). Under gVisor `officeRenditions.maxProcesses` counts every process of `www-data` in the pod (docs/operations.md › Converter isolation › Runtime). — `docs/operations.md` › Sandbox › Runtime (Pod Security `restricted`, `maxProcesses` under gVisor); SKILL.md › Scans
- In multi-tenant mode the web pods need the control store's login too (breakers, identity confirmation), unlike single-tenant web pods. `/readyz` stays 503 while the tenant file holds no verified entry. — `docs/operations.md` › Tenants › Rollout; SKILL.md › Mode; the example's header
- Accepts `mgamadeus/ddd-clouddrive` ^2.0 beside ^1.0 (its `DriveServiceUnavailableException` answers 503 there; the server neither throws nor catches the client's exception, its own `DriveServiceUnavailableException` is unchanged). — README requirements (client 1.0 or 2.0) and SKILL.md › intro and Installation (updated in this pass); `composer.json`
- Requires `mgamadeus/ddd` ^4.3.1 (its sandbox root and `/dev` read-only; the drive keeps the sandbox off on a Core that leaves them writable). — README requirements and SKILL.md (Core 4.3.1, updated in this pass); `docs/operations.md` › Rollout › 3.1.0 step 1

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveBlobsService::findConfiguredScratchBytes()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | docs/operations.md |
| `DriveBlobsService::findPodScratchBytes()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | docs/operations.md |
| `DriveConverterIsolationService::BUBBLEWRAP_MOUNT_OPTIONS` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::BUBBLEWRAP_READ_ONLY_BIND_OPTIONS` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::BUBBLEWRAP_WRITABLE_BIND_OPTIONS` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::SANDBOX_ERROR_PREFIX` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::SANDBOX_EXIT_SETUP_FAILED` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::SANDBOX_EXTRA_READ_ONLY_PATHS` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::SANDBOX_OUTPUT_POLL_MICROSECONDS` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::SANDBOX_PROBE_SECCOMP_SCRIPT` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::SANDBOX_PROBE_TIMEOUT_SECONDS` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::SANDBOX_READ_ONLY_REMOUNTS` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::SANDBOX_SCRIPT` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::SANDBOX_SCRIPT_NAME` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::SANDBOX_SETUP_ERROR_PREFIXES` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::SANDBOX_STANDARD_OUTPUT_FILE_NAME` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::SANDBOX_TMPFS_PATH` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::buildSandboxCommand()` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::buildSandboxSettings()` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::createJobWorkingDirectory()` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::findSandboxProblem()` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::findSandboxRuntimeProblem()` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::findSandboxScratchBytes()` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::findWritableMountProblem()` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::rememberSandboxRuntimeProblem()` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::runConverterInSandbox()` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveConverterRun::$standardOutputFilePath` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveConverterRun.php | docs/operations.md |
| `DriveConverterRun::ISOLATION_LEVEL_SANDBOX` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveConverterRun.php | docs/operations.md |
| `DriveConverterSandboxRequest` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveConverterSandboxRequest.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionSettings::$converterSandboxProblem` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | docs/operations.md |
| `DriveOfficeRenditionSettings::$sandboxScratchBytes` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | docs/operations.md |
| `DriveOfficeRenditionSettings::$sandboxSeccompProgramPath` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | docs/operations.md |
| `DriveOfficeRenditionSettings::DEFAULT_SANDBOX_SCRATCH_BYTES` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | docs/operations.md |
| `DriveOfficeRenditionSettings::DEFAULT_SANDBOX_SECCOMP_PROGRAM_PATH` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | docs/operations.md |
| `DriveOfficeRenditionSettings::ISOLATION_SANDBOX` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | docs/operations.md |
| `DriveOfficeRenditionSettings::buildSandboxLimitArguments()` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | docs/operations.md |
| `DriveSchemaApply::buildTargetDatabaseLine()` | src/Symfony/Commands/CloudDrive/DriveSchemaApply.php | docs/operations.md |
| `DriveServiceStatusResponseDto::$converterSandboxProblem` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveServiceStatusResponseDto.php | left out: *ResponseDto |
| `DriveTenantCommandSubscriber::DISABLED_TENANT_COMMANDS` | src/Symfony/Commands/CloudDrive/DriveTenantCommandSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveTenantRegistry::findVerifiedTenant()` | src/Modules/CloudDriveServer/Tenants/DriveTenantRegistry.php | docs/operations.md |
| `DriveTextMergeService::MAX_MERGE_OUTPUT_BYTES` | src/Domain/CloudDrive/Services/Server/DriveTextMergeService.php | docs/operations.md |
| `DriveTextMergeService::MERGE_ADDRESS_SPACE_BYTES` | src/Domain/CloudDrive/Services/Server/DriveTextMergeService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTextMergeService::MERGE_SANDBOX_MAX_PROCESSES` | src/Domain/CloudDrive/Services/Server/DriveTextMergeService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTextMergeService::MERGE_SANDBOX_SCRATCH_BYTES` | src/Domain/CloudDrive/Services/Server/DriveTextMergeService.php | docs/operations.md |
| `DriveTextMergeService::buildMergeSettings()` | src/Domain/CloudDrive/Services/Server/DriveTextMergeService.php | docs/operations.md |

## Knowledge pass

- Checked by: a fresh session that did not build the change; the diff v3.0.2..3ac22d9 read against the changelog,
  `docs/operations.md`, `docs/api.md`, `docs/openapi.yaml`, README, the skill and `references/code-map.md`.
- Checked against code: `DISABLED_TENANT_COMMANDS` = schema:apply and store-probe; the dry-run header text of
  `buildTargetDatabaseLine()`; `MERGE_ADDRESS_SPACE_BYTES` 1 GiB, `MERGE_SANDBOX_MAX_PROCESSES` 16,
  `MERGE_SANDBOX_SCRATCH_BYTES` 16 MiB, `MAX_MERGE_OUTPUT_BYTES` 8 MiB, `MAX_RENDITION_BYTES` 100 MiB,
  `DEFAULT_SANDBOX_SCRATCH_BYTES` 256 MiB; `fromConfig()` forces the sandbox in multi-tenant mode; the image's
  `Base/Database.php` derives `requireActiveScope` from `isMultiTenantMode()`; the seccomp source refuses SysV IPC,
  `memfd_create`, `memfd_secret` (EPERM) and kills a foreign ABI; the Dockerfile installs bubblewrap and copies the
  program to the default path; `composer.json` requires ddd ^4.3.1 and clouddrive ^1.0 || ^2.0.
- Fixed in this pass: `docs/openapi.yaml` lacked `converterSandboxProblem` (and the older `scannerProblem`) on
  `DriveServiceStatusResponseDto`; the Deprecated entry said `buildConverterCommand()` is removed in the next major,
  but `runConverter()` still builds the uid levels' command with it (CHANGELOG and operations reworded); Rollout ›
  3.1.0 rewritten as the operator's steps from 3.0.x (image, runtime per role, settings, no database file to mount,
  onboarding disabled, check); gVisor facts stated as checked only in a nested `runsc` on arm64, not in a cluster or
  on amd64 (operations Runtime and Rollout, CHANGELOG Upgrade, the example's header, the skill); the example names
  the cluster's RuntimeClass `gvisor` (handler `runsc`) as a prerequisite; README gained the 3.1.0 sandbox bullet and
  upgrade note and its Core / client versions; the skill's intro and Installation named Core 4.1 and client 1.0.
- Skill: `ddd-module-clouddrive-server-specialist` updated: description surfaces sandboxed renditions/merges,
  bubblewrap, seccomp, gVisor, "renditions off in multi-tenant mode", "which pods need gVisor" (1024 characters, no
  `#`); Converter isolation row teaches the sandbox level, fail-closed rule and runtime per role.
- Standards (`ddd-standards`): no token, HMAC or secret added; the new settings (`officeRenditions.sandboxScratchBytes`,
  `sandboxSeccompProgramPath`, tenant `limits.renditionScratchBytes`) are config, no env variable; converters run
  through Core's `IsolatedProcess::createSandboxed()` (`ddd-untrusted-input-specialist`), the sink scan test is
  unchanged and its allowlist untouched.
- Stale knowledge: "renditions and merges are off in multi-tenant mode" (3.0.x) replaced in api.md 1.8, operations ›
  Tenants and the skill; no renamed or removed public symbol.

## Trigger questions

| Question | Skill picked |
|---|---|
| Office renditions are off in our multi-tenant clouddrive deployment and L1 shows `converterSandboxProblem`; how do we turn them on? | ddd-module-clouddrive-server-specialist (docs/operations.md › Converter isolation › Sandbox, Runtime) |
| Which clouddrive-server pods need the gVisor RuntimeClass, and does it work under Pod Security `restricted`? | ddd-module-clouddrive-server-specialist (operations › Sandbox › Which roles need the runtime; the Kubernetes example) |
| How do I onboard a new tenant without its host hitting it before the schema exists? | ddd-module-clouddrive-server-specialist (operations › Tenants › Onboarding a tenant: `enabled: false`, schema:apply and store-probe `--tenant`) |
| Can a converter in the drive's sandbox hold memory with SysV shared memory or memfd? | ddd-module-clouddrive-server-specialist (operations › Sandbox › System calls); generic sandbox: ddd-untrusted-input-specialist |
