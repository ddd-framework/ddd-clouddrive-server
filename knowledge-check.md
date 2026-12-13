# Knowledge check 3.7.1

Version: 3.7.1
Since: v3.7.0

## Changelog entries

- **Ordinary photos no longer kill the `drive_render` consumer.** The preview job set ImageMagick's `jpeg:size` to a 4096 px square. On ImageMagick 6 (the image's), a JPEG with an edge below 4096 px got a scale of 0 and libjpeg answered with a 2× **upscale**: a 12-megapixel phone photo (often under 1 MB) was decoded as 48 megapixels. A 24–48 megapixel photo was decoded whole, and every kind was cut from that full picture. Core's `RasterImageDecoder` gives ImageMagick a 30 s `time` limit on the wall clock. ImageMagick 6 does not throw at that limit: it ends the whole process (`php: time limit exceeded … GetImagePixelCache`, exit code 1), and it counted the decode, every kind and the uploads between them. On a CPU-starved pod (20m requested on a busy node) 1–2 % of ordinary JPEGs passed 30 s and took the consumer with them, 20–80 s after pickup. Those deaths were counted towards the tenant's queue quarantine. Now the job reads the picture's size from its header first (`RasterImageDecoder::probe()`; nothing is decoded above `derivatives.maxSourcePixels`, so a pixel bomb is FAILED `TOO_MANY_PIXELS`). A JPEG of at least 4096 px is shrunk on load to the PREVIEW edge in its own aspect (`buildJpegDecodeSizeHint()`); a smaller one is decoded whole, never enlarged. The picture is scaled once to 2048 px, and every kind is cut from that. ImageMagick's clock starts again before the decode, after it and before each kind, and ImageMagick runs with one thread. On the image, under a 5 % CPU quota: a 12 MP JPEG used to die at 30 s and now finishes, with peak memory down from 580 MB to 280 MB. — `docs/operations.md` › Previews › Decode (3.7.1) and › CPU and the decoder's time limit; `ddd-module-clouddrive-server-specialist` SKILL.md Previews row and the troubleshooting row `DECODER_TIME_LIMIT`; `references/code-map.md` (`DriveBlobDerivativesService::buildJpegDecodeSizeHint()`, `DriveBlobDerivativesService::getLargestKindLongEdge()`, `DriveBlobDerivativesService::RENDER_THREAD_LIMIT`); operations.md › Workers line ("a JPEG at a reduced size" corrected in this pass)
- **A poison picture ends FAILED, not in a loop of deaths.** When a job's consumer died, its redelivery found the rows RUNNING and did nothing. The rows waited 30 minutes for the maintenance, which sent a new job that died again (up to `maxAttempts`). Now the redelivery takes over the rows its dead predecessor left RUNNING and tries once more. At `derivatives.maxProcessDeaths` deaths it marks them FAILED `RENDER_PROCESS_DIED` and releases them. The maintenance also marks a stale RUNNING row FAILED `RENDER_PROCESS_DIED` once it has had `maxProcessDeaths` attempts, and it resends rows with fewer attempts first. — `docs/operations.md` › Previews › Poison pictures (in this pass: with the shipped `redeliver_timeout` 3600 s the maintenance reaches the stale rows first; `attempts` counts every claim); `ddd-module-clouddrive-server-specialist` SKILL.md troubleshooting row (FAILED codes incl. `RENDER_PROCESS_DIED`); `references/code-map.md` (`DriveBlobDerivative::FAILURE_RENDER_PROCESS_DIED`, `DriveQueueConsumerService::getCurrentJobDeathCount()` / `setCurrentJobDeathCount()`, `DriveBlobDerivativesService::getMaxProcessDeaths()`)
- **A job that dies again never quarantines its tenant's lane.** Only the first death of a job (`originUuid`) counts towards the tenant's queue quarantine (3 deaths in the window). Repeats are bounded by `queue.maxDeathsPerJob` and by the handler's own limit. Three different jobs that die still pause the tenant; a job the maintenance sends again for the same picture is another job, and its first death counts. — `docs/operations.md` › Job queue › Quarantine; `ddd-module-clouddrive-server-specialist` SKILL.md quarantine sentence and troubleshooting row ("3 deaths of different jobs"); `references/code-map.md` quarantine entry (first deaths, added in this pass). CHANGELOG entry extended in this pass: a job the maintenance resends is another job
- **After a quarantine, the lane does not start with the job that caused it.** A queue row delivered before (its consumer died) now goes behind the rows never delivered. After 3600 s past its `redeliver_timeout` it goes first again, so a backlog never starves it (`DriveDoctrineConnection::REDELIVERY_DEFERRAL_SECONDS`). — `docs/operations.md` › Job queue › After a pause; `ddd-module-clouddrive-server-specialist` SKILL.md Poison jobs row (`DriveDoctrineConnection::REDELIVERY_DEFERRAL_SECONDS`)
- **Death log line:** the supervisor (`app:drive:queue:supervise`) logs every child that ends with a code other than 0 or by a signal at WARNING: `[CloudDrive] drive queue consumer died: consumer …, queue …, cause …, exit code …, signal …, phase …, lease …, job DriveDeriveBlobMessage driveBlobId=<id>`, with the tail of the child's standard error in its context (`stderrTail`). The causes are `DECODER_TIME_LIMIT`, `KILLED` (SIGKILL: OOM killer, sandbox or container memory), `SIGNAL`, `PHP_FATAL`, `CONSUMER_ENDED` and `EXIT`. A kill at a deadline is logged too, with `DEADLINE_FETCH`, `DEADLINE_HANDLE`, `DEADLINE_ACK` or `DEADLINE_IDLE`. The child's standard error still reaches the pod log unchanged. Heartbeats are written by the supervisor, not the child, so a busy decode never makes one stale. — `docs/operations.md` › Job queue › Death log (3.7.1); `ddd-module-clouddrive-server-specialist` SKILL.md troubleshooting rows; `references/code-map.md` (`DriveQueueSupervise::classifyChildDeath()`, the `DEATH_CAUSE_*` constants, `STDERR_TAIL_*`, `sanitizeLogText()`, `DriveQueueConsumerService::reportJobSubject()`, `DriveQueueWorkerSubscriber::describeJobSubject()`); skill description gained "consumers dying" in this pass
- **New setting** `CloudDrive.Server.settings.derivatives.maxProcessDeaths` (default 2; at most `queue.maxDeathsPerJob` − 1): the deaths after which a picture's previews are FAILED `RENDER_PROCESS_DIED`. — `docs/operations.md` › Previews › Settings (`maxProcessDeaths`); `config/app/CloudDrive/Server/settings.php` comment; `references/code-map.md` (`DriveBlobDerivativesService::DEFAULT_MAX_PROCESS_DEATHS`)
- **CPU for `drive_render`:** request at least 500m (`docs/operations.md` › Resources, the Kubernetes example now does). A picture's decode step must finish within ImageMagick's 30 s on the wall clock. — `docs/operations.md` › Resources table and › Previews › CPU; `docs/examples/kubernetes-multi-tenant.yaml` (drive_render request 500m / 768Mi with comment)
- **Find poison items:** `app:db:read "SELECT \"driveBlobId\", kind, attempts, \"failureDetail\" FROM \"DriveBlobDerivatives\" WHERE \"failureReasonCode\" = 'RENDER_PROCESS_DIED'"`. **Clear one** after a fix (more CPU, this release): delete its rows, `DELETE FROM "DriveBlobDerivatives" WHERE "driveBlobId" = <id>`, and the next `app:drive:maintain` backfills it. Pictures that died before this release need a reset after the rollout: before 3.7.1 they ended FAILED `ATTEMPTS_EXHAUSTED` after `maxAttempts` jobs (or were marked FAILED by hand), and a row still RUNNING with `attempts` at `maxProcessDeaths`, or the redelivery of a job that already died that often, is FAILED `RENDER_PROCESS_DIED` by 3.7.1 without another try. Once every `drive_render` consumer runs 3.7.1 and one `app:drive:maintain` has passed, delete them once in each tenant's database: `DELETE FROM "DriveBlobDerivatives" WHERE "state" = 'FAILED' AND "failureReasonCode" IN ('RENDER_PROCESS_DIED', 'ATTEMPTS_EXHAUSTED')` (plus a code set by hand); the backfill sends them again (`docs/operations.md` › Previews › Upgrade to 3.7.1). A tenant paused now can be lifted with `app:drive:tenants:queue-unpause <tenantId> drive_render`. — `docs/operations.md` › Previews › Find and clear poison items and › Upgrade to 3.7.1 and pictures that died before (added in this pass: the reset after the rollout, incl. `ATTEMPTS_EXHAUSTED` and codes set by hand, per tenant database); CHANGELOG line corrected in this pass (it said pictures that died before need nothing)
- **No public or protected signature changed** since 3.7.0 (only additions). `failureReasonCode` is a string column: `RENDER_PROCESS_DIED` needs no enum or schema step, and a 3.7.0 pod reads it as any other FAILED code. — checked with `git diff v3.7.0..HEAD -- src` in this pass: only added constants and methods; entry added in this pass
- **No schema step**, no new table or column. The death count of a job travels from the transport's check to the handler in memory. — `docs/operations.md` › Previews; `failureReasonCode` is `?string` `Length(max: 64)` (`DriveBlobDerivative`), no enum

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveBlobDerivative::FAILURE_RENDER_PROCESS_DIED` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::DEFAULT_MAX_PROCESS_DEATHS` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::RENDER_THREAD_LIMIT` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::buildJpegDecodeSizeHint()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveBlobDerivativesService::getDriveQueueConsumerService()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::getLargestKindLongEdge()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::getMaxProcessDeaths()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDoctrineConnection::REDELIVERY_DEFERRAL_SECONDS` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineConnection.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueConsumerService::JOB_LINE_MARK` | src/Domain/CloudDrive/Services/Server/DriveQueueConsumerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueConsumerService::MAX_JOB_SUBJECT_LENGTH` | src/Domain/CloudDrive/Services/Server/DriveQueueConsumerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueConsumerService::getCurrentJobDeathCount()` | src/Domain/CloudDrive/Services/Server/DriveQueueConsumerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueConsumerService::reportJobSubject()` | src/Domain/CloudDrive/Services/Server/DriveQueueConsumerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueConsumerService::setCurrentJobDeathCount()` | src/Domain/CloudDrive/Services/Server/DriveQueueConsumerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueSupervise::DEATH_CAUSE_CONSUMER_ENDED` | src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueSupervise::DEATH_CAUSE_DEADLINE_PREFIX` | src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueSupervise::DEATH_CAUSE_DECODER_TIME_LIMIT` | src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueSupervise::DEATH_CAUSE_EXIT` | src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueSupervise::DEATH_CAUSE_KILLED` | src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueSupervise::DEATH_CAUSE_PHP_FATAL` | src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueSupervise::DEATH_CAUSE_SIGNAL` | src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueSupervise::EXIT_CODE_CONSUMER_ENDED` | src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueSupervise::STDERR_TAIL_BYTES` | src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueSupervise::STDERR_TAIL_LOG_CHARACTERS` | src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueSupervise::classifyChildDeath()` | src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveQueueSupervise::sanitizeLogText()` | src/Symfony/Commands/CloudDrive/DriveQueueSupervise.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveQueueWorkerSubscriber::describeJobSubject()` | src/Domain/CloudDrive/Services/Server/Messenger/DriveQueueWorkerSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v3.7.0..HEAD` (0127bff, 6c8bec0), `## Unreleased`,
the developer skill and its code map, `docs/operations.md`, the Kubernetes example and the settings file, against
`DriveBlobDerivativesService` (decode, takeover, maintenance), `DriveControlStoreService::recordDeathOfLease()`,
`DriveDoctrineConnection::findCandidateRow()`, `DriveDoctrineTransport::findControlRefusal()`, `DriveQueueSupervise`
and Core's `RasterImageDecoder::probe()`.

- **Version:** 3.7.1, a patch: fixes, one optional setting, added constants and methods only.
- **No breaking change (checked with `git diff v3.7.0..HEAD -- src`):** no public or protected signature removed or
  changed. `failureReasonCode` is a string column (`Length(max: 64)`): `RENDER_PROCESS_DIED` needs no enum value and no
  schema step; the client sees `previewState` FAILED only. Entry added to the changelog.
- **Degrade on old data (finding, documented):** rows left by deaths before 3.7.1 are not "taken over": a RUNNING row
  with `attempts` ≥ `maxProcessDeaths`, or a redelivered job the control store counted that often, is FAILED
  `RENDER_PROCESS_DIED` without a try under the fixed decode, and the old loop ended FAILED `ATTEMPTS_EXHAUSTED`.
  The changelog said they "need nothing"; corrected, and the reset (DELETE of those rows per tenant database after the
  rollout, the backfill sends them again) is in `docs/operations.md` › Previews › Upgrade to 3.7.1.
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-server-specialist`
  (Previews and Poison jobs rows, troubleshooting rows with the change; quarantine sentence and description trigger
  "consumers dying" in this pass, description 1021 characters); `references/code-map.md` names every new symbol
  (quarantine line updated in this pass).
- References and READMEs updated: `docs/operations.md` › Previews (Decode, CPU, Poison pictures, Find and clear),
  › Job queue (Death log, Quarantine, After a pause), › Resources (with the change); Workers line, Poison pictures
  timing note and Upgrade to 3.7.1 (this pass); `docs/examples/kubernetes-multi-tenant.yaml`; CHANGELOG Host / operator
  (reset tip corrected, signature entry added) and the quarantine entry (resent job = new job).
- Stale knowledge removed: "a JPEG at a reduced size" (Workers) and "3 job deaths" without the first-death rule
  (SKILL.md, code map) updated; no doc names the old `jpeg:size` square or a ping read; no symbol renamed or removed.
- Standards (`ddd-standards`, `ddd-untrusted-input-specialist`): the decode stays on `RasterImageDecoder` (probe from
  the bytes, pinned read); no own token, secret or setting from env.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Our drive_render consumers die 20–80 s into ordinary JPEGs, no OOM" → `ddd-module-clouddrive-server-specialist`
    (troubleshooting row `DECODER_TIME_LIMIT`; `docs/operations.md` › Previews › CPU).
  - "Some previews are FAILED RENDER_PROCESS_DIED after the upgrade; how do we retry them?" →
    `ddd-module-clouddrive-server-specialist` (`docs/operations.md` › Previews › Upgrade to 3.7.1 / Find and clear).
- Review findings of this pass (code; reported to the maintainer, not fixed here):
  - **Takeover rarely reached (medium):** the shipped `redeliver_timeout` is 3600 s, `RUNNING_STALE_SECONDS` 1800 s and
    the maintenance runs every 900 s, so a dead job's row comes back after the maintenance already turned its rows
    PENDING and resent a new job (another `originUuid`); that job's death is again a first death for the quarantine,
    and the late redelivery may then take over (or, at `maxProcessDeaths`, FAIL) the rows of a live job of the same
    blob (`takeOverKindsLeftByDeadProcess()` / `failKindsLeftByDeadProcess()` match every RUNNING row of the blob, not
    the dead job's; `markKindReady()` sets READY without a state check, so a FAILED-then-READY row ends READY). The
    poison loop still ends (maintenance rule, `attempts` ≥ `maxProcessDeaths`), at two deaths per picture; documented.
  - **Maintenance FAILs on attempts, not deaths (low):** `attempts` also counts a claim that ended without a death (a
    store error back to PENDING), so one death after such an attempt FAILs a picture `RENDER_PROCESS_DIED`.
  - **Orphaned docblock (cosmetic):** `findCandidateRow()` was inserted below the docblock of
    `DriveDoctrineConnection::get()`, which now has none (two docblocks in a row).
  - **Pixel cap (pre-existing):** `maxSourcePixels` 50 M is unchanged (checked from the ping before too). It refuses
    some legitimate pictures: 50 MP modes of some phones (8160 × 6144 = 50.1 M), 61 MP+ cameras, 200 MP phone modes,
    phone panoramas over 50 M (FAILED `TOO_MANY_PIXELS`). With shrink-on-load a JPEG's decode cost follows the
    reduced size, so a higher cap for JPEGs would now be cheap; raise `maxSourcePixels` per host if needed.
  - **Shrink-on-load aspect (checked, correct):** the hint is built from the stored (unrotated) size the header gives,
    which is what libjpeg scales; EXIF orientation is applied after the decode and the long edge does not depend on it.
  - **Quarantine (checked):** three different jobs dying within the window still pause the tenant (each is a first
    death); a broken worker that kills every job still trips it. A tenant with a single repeating job is bounded by
    `maxDeathsPerJob` instead.
  - **Ordering (checked, starvation-free):** a redelivered row waits at most `redeliver_timeout` + 3600 s behind fresh
    rows, then goes first; three indexed single-row reads per fetch.
  - **stderr passthrough (acceptable):** the child's standard error reached the pod log before too; new is a copy of
    its last 1,500 printable characters in the WARNING record's `stderrTail`, outside any tenant context. It can carry
    whatever a child printed (PHP errors with paths in the server-generated scratch, a logged exception text); the
    `job` field holds ids only. Acceptable at warning level for an operator log; a host that forwards warnings to a
    shared registry gets that text too. The tail spans the child's life, so an older line can colour the cause.
  - Tests of this pass: `vendor/bin/phpunit --testsuite unit` 410 tests OK (6 skipped), `--testsuite kernel` 31 OK
    (1 skipped); integration suite (PostgreSQL) not run. `ddd-knowledge-check release`: 26 of 26 new symbols named, 0
    consistency findings, only the version name open (3.7.0 until the release bump); `ddd-server-messages build
    --check` 77 server messages, 0 problems.
