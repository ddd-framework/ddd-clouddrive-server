# Knowledge check 1.0.3

Version: 1.0.3
Since: v1.0.2

## Changelog entries

- fix(security): the Office converter (LibreOffice, `drive_render`) no longer runs as the worker's uid. Before, a converter exploit through a crafted upload could read the worker's `/proc/<pid>/environ` (database and storage credentials) and other jobs' working directories, and a child that called `setsid()` outlived `timeout -k`. The image now ships the runner `/usr/local/libexec/clouddrive/clouddrive-converter-run` (`docker/converter-runner`, C, file capabilities `cap_setuid,cap_setgid` permitted only, executable by `www-data` alone) and the user `clouddrive-converter` (uid / gid 10001, build args `CONVERTER_UID` / `CONVERTER_GID`; `www-data` joins its group): the runner switches to that one compiled-in identity, drops every capability, starts the converter in a session of its own with no_new_privs, the parent-death signal and only `PATH`, `HOME`, `TMPDIR`, `LANG`, kills every descendant as their child subreaper, and after each job `sweep` kills every process of the converter uid and checks that none is left; job directories are mode 2770 for the converter's group, and conversions of one container run one after another (`DriveConverterIsolationService`, `DriveConverterRun`, `DriveConverterIdentity`). New settings of `officeRenditions`: `isolation` (`auto` default, `converterUid`, `sameUid`) and `converterRunnerBinary`. Without the capabilities, `auto` runs the converter as the worker's uid inside the runner (own session, subreaper, clean environment, leftovers killed) and logs a warning once per process; then an exploit can still read the worker's environment. `DriveOfficeRenditionsService::createConvertProcess()` is deprecated (the render uses `DriveConverterIsolationService::runConverter()`). **Host step:** the `drive_render` worker's container keeps `SETUID` and `SETGID` in its capability bounding set and runs without no_new_privs. Docker's default set has them; a Kubernetes `securityContext` that drops ALL adds them back for that container (`capabilities: { drop: ["ALL"], add: ["SETUID", "SETGID"] }`, `allowPrivilegeEscalation` not `false`). Check with `clouddrive-converter-run probe` in the container (exit 0, `uid=10001 gid=10001`). A kernel of your own without the image: build the runner from `docker/converter-runner` the same way, or set `isolation` knowingly (docs/operations.md › Converter isolation). A host `commandPrefix` keeps working; with one the runner never switches the uid itself. — `docs/operations.md` › Converter isolation and Rollout / Upgrade › 1.0.3; `ddd-module-clouddrive-server-specialist` › SKILL.md rows "Converter isolation" and the troubleshooting row of the warning; `references/code-map.md` (`DriveConverterIsolationService`, settings row); `config/app/CloudDrive/Server/settings.php` comments.
- fix(security): review of the converter isolation before release. The runner closes every descriptor it inherited from the worker before anything else (PHP opens files and sockets without close-on-exec: the converter held the worker's open database, cache and storage connections and the converter lock); the lock file is mode 0600, opened close-on-exec and refused when it is a link or belongs to another uid; the lock is taken BEFORE the job directory is opened to the converter group (before, a second conversion of the same container opened its directory while the first converter still ran), and under it a `sweep` ends what a dead worker's conversion left running and `DriveConverterIsolationService::closeStaleConverterJobDirectories()` removes or closes (0700) the job directories such a worker left, so the next converter never reads another job's document (`DriveConverterIsolationService::acquireConverterLockInDirectory()`); a rendition whose `out/` directory is a link or whose PDF has a second hard link is refused (`DriveOfficeRenditionsService::requirePdfOutput()`). — `docs/operations.md` › Converter isolation (lock, stale directories, "No descriptor of the worker"); SKILL.md row "Converter isolation"; code-map (`DriveConverterIsolationService`).
- fix(security): a job whose handler takes its worker down (out of memory, a segfault, a kill) no longer comes back every `redeliver_timeout` forever. The `drive-doctrine://` transports count every delivery of a queue row in its JSON headers (`X-Drive-Delivery-Count`, written in the fetch's transaction, before the handler runs; `DriveDoctrineConnection`, `DriveDoctrineTransport`, `DriveDeliveryCountStamp`); a row delivered more than `jobs.maxDeliveries` times (new setting of `CloudDrive.Server.settings`, default 5, 0 = off) moves to `drive_failed` with `SentToFailureTransportStamp` and an `ErrorDetailsStamp` (`DriveMessageDeliveryLimitExceededException`), so `messenger:failed:show` / `retry` work, and the issues log gets an error. No schema change: rows written before count from their first fetch by the new code. A host whose mounted `settings.php` lacks `jobs` gets the default 5. — `docs/operations.md` › Poison messages and Workers; SKILL.md row "Poison jobs" and the `drive_failed` troubleshooting row; code-map (`DriveDoctrineTransportFactory`, `DriveDoctrineConnection` row).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveConverterIdentity` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveConverterIdentity.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveConverterIsolationService` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveConverterRun` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveConverterRun.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveDeliveryCountStamp` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDeliveryCountStamp.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveDoctrineTransport` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineTransport.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveDoctrineTransportFactory::DEFAULT_MAX_DELIVERIES` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineTransportFactory.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineTransportFactory::FAILED_QUEUE_NAME` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineTransportFactory.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineTransportFactory::findMaxDeliveries()` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineTransportFactory.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveMessageDeliveryLimitExceededException` | src/Modules/CloudDriveServer/Exceptions/DriveMessageDeliveryLimitExceededException.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveOfficeRenditionSettings::$converterRunnerBinary` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionSettings::$isolation` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionSettings::DEFAULT_CONVERTER_RUNNER_BINARY` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionSettings::ISOLATIONS` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionSettings::ISOLATION_AUTO` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionSettings::ISOLATION_CONVERTER_UID` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionSettings::ISOLATION_SAME_UID` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionSettings::fromArray()` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build the change, over `git diff v1.0.2..HEAD`, `## Unreleased` and
`docs/operations.md` › Converter isolation / Poison messages, with an adversarial review of the runner
(`docker/converter-runner/clouddrive-converter-run.c`). Findings fixed in this release (second changelog entry):

- **Inherited descriptors (high):** PHP opens files and sockets without close-on-exec and neither Symfony Process
  nor `IsolatedProcess` closes them, so the converter (also as uid 10001) held every descriptor the worker had open:
  the converter lock, and in a worker its database, cache and storage connections, i.e. authenticated sessions
  without needing `/proc/<pid>/environ`. The runner now closes every descriptor above stderr first (`close_range`,
  fallback `/proc/self/fd`); verified in the image (`ls -l /proc/$$/fd` of a child: without the runner fd 3/4 = an
  open file and the lock, through it only 0-2) and by `testTheConverterInheritsNoDescriptorOfTheWorker`.
  Still open for `SAME_UID` (no runner) and every other `IsolatedProcess` user: a Core follow-up.
- **Lock after grant (medium):** the job directory was opened to the converter group before the lock was taken; a
  second conversion of one container exposed its document to the running converter. Lock first now.
- **Dead worker's leftovers (medium):** a worker killed mid-conversion (the very case of the poison counter) left its
  job directory 2770 for the converter group and its converter running until its timeout; the next job's converter
  could read that document, and the old converter the new job's. Under the lock now: `sweep`, then
  `closeStaleConverterJobDirectories()`; test `testJobDirectoriesADeadWorkerLeftAreClosed`.
- **Lock file (low):** 0644 and inherited: the converter could open and `flock` it (or release the shared
  description). Now 0600, `fopen(..., 'ce')`, refused when a link or another uid's file; test
  `testTheConverterLockIsAPrivateFileOfTheWorker`.
- **Links in the output (low):** only the PDF itself was checked for a symbolic link; a linked `out/` or a hard link
  is refused now (`testTheWorkerNeverFollowsALinkTheConverterLeftInPlaceOfItsOutput`). The PDF is read only after the
  sweep confirmed no converter process is left, so no race remains.

Checked and sound: the identity is compiled in (uid/gid 0 refused), `setgroups(1, {gid})` before `setresgid` /
`setresuid`, every capability set cleared and re-checked, ambient cleared with permitted/inheritable, the bounding set
kept but irrelevant under no_new_privs (set on the converter before `execve`); runner `root:www-data 0750`, other uids
get EACCES (checked in the image); `/proc/<pid>/status` of the converter: uid/gid 10001, Groups 10001, CapPrm/Eff/Inh/Amb
0, NoNewPrivs 1. `www-data` can run any binary as 10001, which holds nothing beyond the job directory: acceptable.
The runner is non-dumpable after the switch (no ptrace from 10001), but 10001 may signal it (same real uid): a converter
that kills its runner escapes the subreaper, and the `sweep` (`kill(-1, SIGKILL)` in the container's pid namespace,
only processes with real or saved uid 10001) still ends it. Limit: a pod with `shareProcessNamespace` or `--pid=host`
widens that sweep to every uid-10001 process it can see. Remaining low item, not fixed: a TERM that lands between the
`stop_requested` check and `waitpid()` is noticed only when `timeout -k 5` sends KILL (5 s later; the sweep follows).
Throughput: one consumer per `drive_render` container (shipped worker list), so the lock costs nothing there; several
consumers in one container convert one at a time (documented: scale with containers). Fallback `auto`: keeps existing
deployments converting; one issues-log WARNING per process is the signal (no metric) — acceptable for a patch release.
Poison counter: the count is written in a transaction that wraps Symfony's own fetch (nested, one commit with
`delivered_at`), before any handler; a normal retry is a new row whose headers come from the serializer, so it starts
at 1 (`testARetryAfterAnExceptionStartsItsOwnCount`); a legacy row without the header counts from 0; only a handler
running longer than `redeliver_timeout` (3600 s, fetched again while still running) is counted without a crash.
PostgreSQL only (README); integration suite on PostgreSQL 18.

- **Gates:** unit 161 green (5 skipped on macOS: the Linux process tests); inside the built image
  `DriveConverterIsolationTest` + `ImageConfigTest` 19 green, none skipped (probe `uid=10001 gid=10001`; with
  `--security-opt no-new-privileges` probe exits 3); integration 161 green (1 skipped) on the suite's PostgreSQL 18;
  `ddd-knowledge-check release --since v1.0.2` green with the version fields set to 1.0.3 for the run.
- Skills new or updated, their `description` triggers: no new skill; `ddd-module-clouddrive-server-specialist`
  description already names "converter uid" and "poison jobs"; SKILL.md rows "Converter isolation", "Poison jobs" and
  two troubleshooting rows; code-map rows for the new classes and methods.
- References and READMEs updated: `docs/operations.md` (Rollout / Upgrade › 1.0.3, Converter isolation, Poison
  messages, Workers), CHANGELOG, `config/app/CloudDrive/Server/settings.php` comments.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the old settings
  comment (`setpriv` example, "empty = the worker's uid") is gone; the client `mgamadeus/ddd-clouddrive` documents
  `commandPrefix` only as a field and needs no change; nothing in Core names the converter uid.
- **ddd-standards:** no own token, secret or input handling; the converter stays an `IsolatedProcess` inside the runner.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "After the upgrade the render worker logs 'The Office converter runs with the worker's uid' — what does the
    Kubernetes manifest need?" → `ddd-module-clouddrive-server-specialist` (SKILL.md troubleshooting row,
    docs/operations.md › Converter isolation).
  - "Can LibreOffice in the clouddrive server read the worker's database credentials or another job's file?" →
    `ddd-module-clouddrive-server-specialist` (SKILL.md "Converter isolation"); the general rule on converters:
    `ddd-untrusted-input-specialist`.
  - "A render job keeps killing the worker with out-of-memory and comes back every hour — how do I stop and inspect
    it?" → `ddd-module-clouddrive-server-specialist` (SKILL.md "Poison jobs", docs/operations.md › Poison messages).
  - "Does a job retried after an exception count towards `jobs.maxDeliveries`?" →
    `ddd-module-clouddrive-server-specialist` (docs/operations.md › Poison messages).
