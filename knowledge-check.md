# Knowledge check 3.10.0

Version: 3.10.0
Since: v3.9.0

## Changelog entries

- **Schema:** `app:drive:schema:apply` per tenant adds `DriveIndexTasks.priority` and its index. Until then everything runs as before (the queue's order); the waiting tasks of a tenant keep priority 0 (backfill) after the step, so every change made after it overtakes them at once. — docs/operations.md › Content index › Throughput under a backlog (Fresh first: needs the priority column, else the queue's order); `references/code-map.md` (`DriveIndexTasksService::isPriorityColumnPresent()`); skill `ddd-module-clouddrive-server-specialist` troubleshooting row "new or changed files are not found by content"
- **Nothing to configure:** `factsFirst`, `freshFirst`, `reuseVectors` are on, `chunk.maxDensePerFile` 64, `maxSecondsPerTaskRun` 60. A tenant that wants a file to appear only whole sets `contentIndex.factsFirst: false`; every passage with a meaning vector again: `chunk.maxDensePerFile: 0`. — docs/operations.md › Content index › Throughput under a backlog and the settings table (`factsFirst`, `freshFirst`, `freshHours`, `reuseVectors`, `maxSecondsPerTaskRun`, `chunk.maxDensePerFile`); `config/app/CloudDrive/Server/settings.php` (comments)
- **Embedder (measured, Ollama Qwen3-Embedding-0.6B, 4 CPUs):** about 55 passages of 1200 characters a minute; `num_thread` above the CPU limit is 2.6 times slower (8 threads on 4 CPUs), `OLLAMA_NUM_PARALLEL=2` and larger batches add no throughput. More throughput needs more cores (a limit of 8 with `num_thread 8`, or a second embedder replica with `drive_index` at 2 replicas); `embedder.batchSize: 2` shortens a query's wait behind an index batch. Do not change `chunk.characters`, `chunk.overlapPercent` or the model while a backlog drains (every vector again). `docs/operations.md` › Content index › Throughput under a backlog. — docs/operations.md › Content index › Throughput under a backlog (measurements table, "Operating the embedder for throughput" 1–5; this pass: the `shares.drive_index` burst rule); skill `ddd-module-clouddrive-server-specialist` troubleshooting row "one file holds `drive_index` for minutes" (this pass: burst rule)
- **Check a captioned or OCR'd folder at once:** `app:drive:index:reindex --tenant=<id> --nodes=<folder id> --now`. — docs/operations.md › Content index › Throughput under a backlog (step 6); docs/operations.md commands table; skill `ddd-module-clouddrive-server-specialist` troubleshooting row "new or changed files are not found by content"
- **Fresh first** (`contentIndex.freshFirst`): index tasks carry a priority — an operator's reindex 40, a change 20 (upload, new version, rename, move, description, trash, and every text or OCR result and machine caption of the file's blob), the passage vectors a change owes 5, a backfill 0 (reconcile, a space indexed again, `fill-missing-vectors`), its vectors −15 — and a `drive_index` job runs the most urgent waiting task (`DriveIndexTasksService::claimNextTask()`), not the one it was sent for. A new upload, a caption or an OCR result is indexed within a job, whatever backlog waits; tenants keep their shares of the consumers. — docs/operations.md › Content index › Throughput under a backlog (Fresh first); settings table (`freshFirst`, `freshHours`); `references/code-map.md` (`DriveIndexTasksService` priorities, `DriveIndexTasksService::claimNextTask()`); skill `ddd-module-clouddrive-server-specialist` row "Content search" (this pass)
- **Facts first** (`contentIndex.factsFirst`): a file's task writes its facts and every passage by its words in one job (found by name and words at once) and leaves the passages' meaning vectors to a task of scope `CONTENT`; that task makes at most `maxPassagesPerTaskRun` vectors within `maxSecondsPerTaskRun` per job. Before, a file appeared only when its last vector was made, and a backlog file of 400 passages held the embedder for 6–16 minutes first. — docs/operations.md › Content index › Throughput under a backlog (Facts first); docs/operations.md › Content index ("A large file never holds the queue"); `references/code-map.md` (`DriveContentIndexService`, `DriveIndexTasksService::writeContentTask()`); skill `ddd-module-clouddrive-server-specialist` row "Content search" (this pass)
- **No vector made twice** (`contentIndex.reuseVectors`): the facts keep their vector while their text is the same (before, every run embedded them again, a new text file twice); a new version embeds only its changed passages (the previous version's stored vectors are reused by the passage's text); a changed `chunk.maxPerFile` keeps the stored vectors; an identical passage within a file is embedded once. — docs/operations.md › Content index › Throughput under a backlog (No vector twice, also after a change of `chunk.maxPerFile`); `references/code-map.md` (`DriveContentIndexService::buildDenseInputSha256()`, `DriveIndexPointReader`); skill `ddd-module-clouddrive-server-specialist` row "Content search" (this pass)
- **A cap per file** (`contentIndex.chunk.maxDensePerFile`, 64): the passages past it are found by their words only (marked `isDenseSkipped`, not counted by `fill-missing-vectors`); a file costs the embedder at most about 65 vectors. — docs/operations.md › Content index › Throughput under a backlog (A cap per file); settings table and `config/app/CloudDrive/Server/settings.php` (`chunk.maxDensePerFile`); `references/code-map.md` (`DriveIndexPointPayload::$isDenseSkipped`); skill `ddd-module-clouddrive-server-specialist` troubleshooting row "one file holds `drive_index` for minutes"
- `app:drive:index:status`: `pendingChangeTasks`, `oldestChangeTaskAgeSeconds`, `pendingContentTasks`. — docs/operations.md › Content index › Throughput under a backlog (last paragraph); `references/code-map.md` (`DriveIndexTaskCounts`); skill `ddd-module-clouddrive-server-specialist` troubleshooting row "new or changed files are not found by content"
- **`app:drive:index:reindex --nodes=<id>[,…] [--now] [--maxSeconds=600]`** (`DriveIndexReindex`): chosen files or folders indexed again ahead of every waiting task; `--now` runs their tasks, the files below a folder and their passage vectors in the command and reports what is left. — docs/operations.md › Content index › Throughput under a backlog (step 6); docs/operations.md commands table; `references/code-map.md` (`DriveIndexReindex`); skill `ddd-module-clouddrive-server-specialist` rows "Content search" (this pass) and "new or changed files are not found by content"
- **`app:drive:renditions:retry-failed`** (`DriveRenditionsRetryFailed`, `DriveBlobDerivativesService::retryFailedOfficeRenditions()`): Office documents whose rendition failure marker (`<blob key>.rendition.failed`) blocks them for good — previews FAILED `OFFICE_UNCONVERTIBLE`, "the PDF rendition failed before" — are converted again: the marker is deleted, the FAILED `OFFICE_UNCONVERTIBLE` previews go back to PENDING and the `drive_render` job is sent. The blobs come from those FAILED rows (or `--blob=<id>`), at most `--limit` (500) per run; `--reason=CONVERSION[,TIMEOUT,…]` keeps those whose marker has one of the codes; `--dryRun` lists the blob ids per reason and changes nothing. Multi-tenant: `--tenant=<id>` or `--all-tenants`. **Operator:** for markers written by an older or broken setup, per tenant `app:drive:renditions:retry-failed --tenant=<id> --dryRun`, then the same without `--dryRun` (with `--reason=CONVERSION` to leave documents that are no Office files, `NOT_A_DOCUMENT`, as they are). No schema step. — docs/operations.md › Previews (Office documents a failure marker blocks) and commands table; `references/code-map.md` (Previews: `DriveRenditionsRetryFailed`, `DriveOfficeRenditionRetries`); skill `ddd-module-clouddrive-server-specialist` troubleshooting row "an Office document shows no picture"
- **`app:drive:derivatives:backfill --family=OFFICE` no longer depends on the pod it runs in.** It skipped Office documents with "no converter sandbox in multi-tenant mode" when it ran in a pod without the sandbox's runtime (a maintenance pod on the default runtime), although the `drive_render` consumers run the sandbox. It now checks only the tenant's switches (`officeRenditions.enabled`, `derivatives.office.enabled`) and names the one that is off (`DriveBlobDerivativesService::findOfficeBackfillSkippedReason()`); the sandbox is checked where the job runs, and a job whose consumer cannot run it ends NOT_APPLICABLE `OFFICE_RENDITIONS_OFF`, which a later backfill requests again. — docs/operations.md › Previews (Office backfill: `OFFICE skipped:` line, `DriveBlobDerivativesService::findOfficeBackfillSkippedReason()`); skill `ddd-module-clouddrive-server-specialist` troubleshooting row "an Office document shows no picture"

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DBDriveIndexTaskModel::$priority` | src/Domain/CloudDrive/Repo/DB/Server/ContentIndex/DBDriveIndexTaskModel.php | left out: DB* |
| `DriveBlobDerivativesService::DEFAULT_RENDITION_RETRY_LIMIT` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::findOfficeBackfillSkippedReason()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | docs/operations.md |
| `DriveBlobDerivativesService::retryFailedOfficeRenditions()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexService::buildDenseInputSha256()` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexService::unpackStoredVectors()` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$freshHours` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$isFactsFirst` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$isFreshFirst` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$isVectorReuseEnabled` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$maxDenseChunksPerFile` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$maxSecondsPerTaskRun` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::DEFAULT_FRESH_HOURS` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::DEFAULT_MAX_DENSE_PASSAGES_PER_FILE` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::DEFAULT_MAX_SECONDS_PER_TASK_RUN` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::isDenseChunk()` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexPointPayload::$denseInputSha256` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexPointPayload.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexPointPayload::$isDenseSkipped` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexPointPayload.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexPointReader` | src/Domain/CloudDrive/Services/Server/ContentIndex/DriveIndexPointReader.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexReindex` | src/Symfony/Commands/CloudDrive/DriveIndexReindex.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTask::$priority` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTask.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTask::CONTENT_PRIORITY_OFFSET` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTask.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTask::PRIORITY_BACKFILL` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTask.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTask::PRIORITY_CHANGE` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTask.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTask::PRIORITY_OPERATOR` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTask.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTask::SCOPE_CONTENT` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTask.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTaskCounts::$oldestChangeAgeSeconds` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTaskCounts.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTaskCounts::$pendingChangeCount` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTaskCounts.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTaskCounts::$pendingContentCount` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveIndexTaskCounts.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTasksService::claimNextTask()` | src/Domain/CloudDrive/Services/Server/DriveIndexTasksService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTasksService::findPendingTaskIds()` | src/Domain/CloudDrive/Services/Server/DriveIndexTasksService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTasksService::isPriorityColumnPresent()` | src/Domain/CloudDrive/Services/Server/DriveIndexTasksService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTasksService::writeContentTask()` | src/Domain/CloudDrive/Services/Server/DriveIndexTasksService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionRetries` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionRetries.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionRetry` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionRetry.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionsService::deleteFailureMarkerOfBlob()` | src/Domain/CloudDrive/Services/Server/DriveOfficeRenditionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveRenditionsRetryFailed` | src/Symfony/Commands/CloudDrive/DriveRenditionsRetryFailed.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v3.9.0..HEAD` (e810ba7, c2f377f, 0da4f94),
`## Unreleased`, the module skill and `references/code-map.md`, `docs/operations.md` (Content index, Throughput under a
backlog, settings table, Previews, commands table) and `config/app/CloudDrive/Server/settings.php`, against
`DriveIndexTasksService`, `DriveContentIndexService`, `DriveContentIndexSettings`, `DriveIndexReindex`,
`DriveRenditionsRetryFailed`, `DriveBlobDerivativesService` and `DriveTenantShares`.

- **ddd-standards:** the new switches (`factsFirst`, `freshFirst`, `freshHours`, `reuseVectors`, `maxSecondsPerTaskRun`,
  `chunk.maxDensePerFile`) are read from the `contentIndex` config (`DriveContentIndexSettings`), no env variable; no
  token, link or secret in the diff.
- **Host / operator steps:** schema step (`DriveIndexTasks.priority` via `app:drive:schema:apply`, code runs without
  it in the queue's order), nothing to configure, embedder sizing, reindex and retry-failed per tenant with `--dryRun`
  first — in the changelog and `docs/operations.md`.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — with the change the
  troubleshooting rows (embedder throughput, files not found by content, Office document without picture) and
  `references/code-map.md`; this pass: row "Content search" names priorities, facts first, vector reuse, the dense cap,
  `maxSecondsPerTaskRun` and `app:drive:index:reindex`; the throughput row states that more embedder replicas or
  `drive_index` consumers need a matching `shares.drive_index` burst per tenant (default 1, burst ≤ consumers − 1);
  the description gains the trigger "index backlog" (1,019 characters; "clamd (scan limit)" → "clamd", `SCAN_TOO_LARGE`
  still named).
- References and READMEs updated: `references/code-map.md`, `docs/operations.md`, settings file comments with the
  change; this pass: `docs/operations.md` › Throughput under a backlog (burst rule in "Operating the embedder for
  throughput" 2), the slice paragraph and the `maxPassagesPerTaskRun` row.
- Stale knowledge removed: "a sliced file is queued again behind the others" (skill row "Content search", settings row
  `maxPassagesPerTaskRun`, the slice paragraph) now says it waits behind the tasks of its priority with `freshFirst`
  (`requeueTask()` sets `updated`, `claimNextTask()` orders by priority, then `updated`), behind the queue without it.
  No text claims the tasks run strictly in queue order with `freshFirst` on, nor that a change of `chunk.maxPerFile`
  re-embeds (`maxPerFile` is not part of `getEmbeddingProfileKey()`; the docs say stored vectors are kept). Only
  `chunk.characters`, `overlapPercent`, model, dimensions and document prefix make every vector again, as taught.
- Server messages: `i18n/server-messages.json` lacked the two new backfill reasons of
  `DriveBlobDerivativesService::findOfficeBackfillSkippedReason()` (CI red); this pass rebuilt it and wrote their
  translator hints; `ddd-server-messages build --check` 0 problems.
- Not part of this pass: 1fdee71 (search release 2: places, facets, understood words, spelling, translations, rank
  fixes) reached `main` during the pass and adds its own `## Unreleased` entries. Its new symbols are named by the
  knowledge (gate green over `v3.9.0..HEAD`, 98 symbols), but its entries need their own knowledge pass and trigger
  questions here before the 3.10.0 tag.
- Code finding: none blocking (no code changed in this pass).

## Trigger questions

| Question | Skill picked |
|---|---|
| "New uploads take hours to become searchable because thousands of old files are still being indexed: how do we get new files first?" | `ddd-module-clouddrive-server-specialist` ("index backlog", row "new or changed files are not found by content" → `freshFirst`, schema step for the priority column, `pendingChangeTasks`; docs/operations.md › Throughput under a backlog) |
| "We added a second embedder replica and two `drive_index` consumers, but indexing is no faster: why?" | `ddd-module-clouddrive-server-specialist` (throughput row → `shares.drive_index` burst default 1, burst ≤ consumers − 1; `num_thread` = CPU limit) |
| "A folder was just captioned / OCR'd: how do I make its files searchable now instead of waiting for the queue?" | `ddd-module-clouddrive-server-specialist` (`app:drive:index:reindex --nodes=<id> --now`) |
| "One long file holds the embedder for many minutes; can we cap its vectors, and does changing `maxPerFile` re-embed everything?" | `ddd-module-clouddrive-server-specialist` (`chunk.maxDensePerFile`, `maxSecondsPerTaskRun`; `maxPerFile` keeps stored vectors, `reuseVectors`) |
| "Office documents show no preview with 'the PDF rendition failed before' after we fixed the converter: how do we convert them again?" | `ddd-module-clouddrive-server-specialist` (row "an Office document shows no picture" → `app:drive:renditions:retry-failed --dryRun`, `--reason=CONVERSION`) |
| "`app:drive:derivatives:backfill --family=OFFICE` skips everything in our maintenance pod: why?" | `ddd-module-clouddrive-server-specialist` (row "an Office document shows no picture": `OFFICE skipped:` names the tenant switch that is off; from 3.10.0 the sandbox is checked where the job runs) |
