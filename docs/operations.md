# Operations of the drive service

The image `ghcr.io/ddd-framework/ddd-clouddrive-server` (tag = package version, built and pushed by the release
workflow on every tag `vX.Y.Z`) comes from this repository's `Dockerfile`: the reference
kernel (`app/`), PHP 8.3 with Imagick, nginx + php-fpm on port 8080, LibreOffice and fonts for the PDF renditions.
ImageMagick runs under the allow-list `docker/imagemagick-policy.xml` (raster coders only, resource ceilings, no `time`
resource); the build fails when `app:untrusted-input:check-runtime` finds an interpreter coder open, Ghostscript on the
PATH or (ImageMagick 6) a `time` resource in the policy.
PostgreSQL only. clamd is not in the image; it runs beside it. The service calls nothing but its database, its object
store and clamd: no host callback (the host pulls `/api/drive/changes`), no internet.

## Rollout / Upgrade

**Binding order for every release, the schema first:**

1. Build (or pull) the image of the new version.
2. Run `app:drive:schema:apply --dryRun` **with the new image** (direct database host, database owner) and read what
   it would do.
3. Run `app:drive:schema:apply` **with the new image**.
4. Only then switch the deployments (web, workers, the maintenance loop) to the new image.

Never the deployments first. The new code may use what only the new schema step creates: from 0.2.0 every list query
(C1 folder listings, filtered or not, and the list filters of C3) sorts names with `COLLATE "drive_natural"`, and until
`app:drive:schema:apply` of 0.2.0 has created that collation **every list answers 500**. In one rollout done the other
way round, every list answered 500 for about two and a half minutes, from the switch to the apply. The apply is
additive and idempotent: running it while the old deployments still serve does not disturb them (0.2.0 adds the
collation `drive_natural`, the table `DriveArchives` and the index `DriveNodes (driveSpaceId, createdByPrincipalKey)`;
0.3.0 the nullable columns `DriveFileVersions.trashedAt` / `trashedByPrincipalKey` and two indexes,
`DriveFileVersions (driveSpaceId, trashedAt)` and `DriveFileVersions (trashedAt)`: from 0.3.0 every read and write of
a version uses these columns, so version histories, uploads, ingest and the maintenance fail until the apply has added
them; 0.4.0 the nullable picture facts `imageWidth`, `imageHeight`, `aiImageKind` on `DriveBlobs` and
`DriveNodes`, without an index: until the apply every ingest and every file write fails; 0.5.0 changes no table: its
image runs before the apply and on a database of 0.4.0 without errors; 0.5.1 adds the index
`DriveBlobs (state, scanLimitBytes, id)` (`DriveBlobs_idx_sta_sca_id`) for the maintenance's pass over released blobs
without a scan record: the code runs before the index exists, the pass is only slower on a large table;
`php app/bin/console app:entity:show-sql DriveBlob` prints its DDL); 2.0.1 changes no table (its maintenance deletes the
per-poll leases 2.0.0 wrote: Job queue › Control store sizing).
A development database of an unreleased 0.5.0 build has the column `DriveBlobs.isScanSkipped`, which no release maps:
the apply drops it before the diff (`DriveSchemaApply::WITHDRAWN_DEVELOPMENT_COLUMNS`, no `--allowDestructive`). It
reads `information_schema.columns` first and issues the `ALTER TABLE … DROP COLUMN` only where the column exists, so on
a released database the apply takes no lock of `DriveBlobs`. Where it exists, the drop (ACCESS EXCLUSIVE lock) waits at
most `DriveSchemaApply::WITHDRAWN_COLUMN_DROP_LOCK_TIMEOUT` (5 s, `SET LOCAL lock_timeout`) for open transactions on
the table instead of queueing every query on it behind the drop; past it the job fails with a lock timeout and is run
again once the long transaction ended. `--dryRun` runs that drop as well (inside its transaction, behind a savepoint,
`DriveSchemaApply::WITHDRAWN_COLUMN_DROP_SAVEPOINT`) and reports the same lock timeout (before 0.5.1 it reported
"current transaction is aborted" instead).
A destructive step always needs `--allowDestructive`.

**Going back to an older image** (a rollback of the deployments): the old code ignores columns and indexes it does not
know, so switch the deployments back without touching the schema. Never run `app:drive:schema:apply` of the older
image on the newer schema: it wants to drop what the newer release added (0.2.1 on a 0.3.0 schema: the two
`DriveFileVersions` columns and their indexes) and refuses without `--allowDestructive` — which would delete the trash
state of versions.
Back from 0.5.0 to 0.4.0: no schema step; while 0.4.0 runs, unscanned `work/` blobs are reused for other writes of the
same content again, and a move out of a system folder keeps the mark and scans nothing.

**Before 0.5.0** (no schema change): every host runs client `mgamadeus/ddd-clouddrive` 0.15.0 or later (it sends
`includeSystem` on the searches C3 and C4, which from 0.5.0 show system nodes to a MANAGE caller that sends none), and
a person's root folder named `work` or `.agent` is renamed: the first `app:drive:maintain` of 0.5.0 marks root folders
of a `systemFolders` name as system folders (hidden) and trashes their files past the folder's `expiryDays`
(`app:drive:maintain --dryRun` with the new image lists them).
0.4.0 released files below a system folder without a scan and reused such a blob for equal content elsewhere (also a
copy out of `work/` shared it). 0.5.0 no longer reuses it, and `app:drive:maintain` scans these leftovers: every run
puts at most 200 RELEASED blobs without a scan record (`scanLimitBytes` null) that a live node shows outside a system
folder without `scan` back to PENDING and sends their ingest with the scan as bulk ingests
(`DriveMaintenanceService::scanReleasedBlobsWithoutScanRecord()`, oldest first; each blob by a compare and set from
RELEASED to PENDING, so two maintenance runs at once send one ingest per blob; `--dryRun` lists them as
`would put blob … back into the scan`). Until a worker scanned it, such a file answers as scan pending. A blob only
`work/` shows stays as it is. Blobs that 0.4.0 or older scanned without storing the limit are scanned once more the
same way. The step is skipped with the scanner `none` (development) and with a scanner that announces no limit (its
scans record nothing, every run would scan the same blobs again). The step asks the scanner for its limit up front
(`DriveSizeLimitedMalwareScanner::findMaxScannableFileBytes()`); a host scanner that reports its limit only per result
(`DriveScanResult::$scanLimitBytes`) is skipped as well. **Host step for such a scanner:** the leftovers then stay
readable without a scan; implement `DriveSizeLimitedMalwareScanner` before the update (the step then runs), or check
them another way. Size the bulk workers for the backlog: the first runs after the update queue up to 200 scans each.
The same step is the backstop of anything else that leaves a blob released without a scan record outside `work/`
(`docs/api.md` 4.13 "Scan"): the next maintenance run scans it. From 0.5.1 a move out of `work/` that runs while a
worker releases, a restore to the root out of a trashed `work/` folder, and a restore of a trashed file or version are
decided like an ingest themselves. The pass reads its blobs through the index `DriveBlobs (state, scanLimitBytes, id)`
of 0.5.1.

**3.21.0: the provider's verdict of copies from connected drives** (no schema change, no new env, no new
setting; the state lives in the existing `DriveBlobs.stateReason` / `stateReasonCode`): image only. F5 takes
`providerMalwareScanMaxBytes`: a copy from a connected drive whose provider checks files for malware itself is released
on that verdict instead of our scan, within the claimed limit and 100 MiB and never for an archive (Malware scan ›
Provider verdict; `docs/api.md` 4.18); L2 announces it (`providerScanVerdictEnabled`). **Roll the service out before
the hosts' clients that claim it** (`mgamadeus/ddd-clouddrive` 2.28.0 with `mgamadeus/ddd-agents` 3.4.0): a client claims only when L2 announces the verdict, so an older service keeps
scanning every copy and nothing is skipped either way. Within one deployment the web pods may run the new image
before the ingest consumers: an older consumer ignores the claim on the blob and scans (the claim is lost, the copy
is scanned as before). Rollback: the previous image; blobs released on a provider's verdict stay released (no scan
record, `stateReasonCode` `PROVIDER_SCANNED`), and the previous image's maintenance puts them back into the scan, at
most 200 a run (`scanReleasedBlobsWithoutScanRecord()`), as it does for any release without a scan record.

**3.20.2** (no schema change, no new env, no new setting): image only. Fixes 3.20.1, where every page came without
passages on an S3-compatible store (`content-passages` ~1.35 s, 0 of 20): the windows are read first and alone, the
further matches' texts only after them (at most 5 a page, within `search.furtherMatchesBudgetMilliseconds`), and every
read of a search runs on ONE HTTP client per store, so the further matches reuse the windows' connections. A read past
its deadline is cancelled, the reads that ended are kept. Nothing is written differently: no reconcile beyond the
optional one 3.20.0 asked for. Rollback: the 3.20.0 image (never 3.20.1, which loses every window on such a store),
nothing to undo.

**3.20.1** (no schema change, no new env, no new setting; superseded by 3.20.2, do not deploy): image only. The
passages' windows and the stored texts the further matches cut from are read in ONE round side by side, each read until
its own deadline
(`DriveDocumentTextService::readPassagesOfPageWithinDeadlines()`): 3.20.0 read the further matches' texts in a second
round after the passages and a page took up to `search.furtherMatchesBudgetMilliseconds` longer (field: ~2.5 s instead
of ~1.5 s). `skippedStages` names `PASSAGES` only for an item shown without its passage for the time. A store
without HTTP URLs (filesystem) reads one after another and skips each read whose deadline has passed. Nothing is
written differently: no reconcile beyond the optional one 3.20.0 asked for (`app:drive:index:reconcile` for points
written before 3.20.0). Rollback: the 3.20.0 image, nothing to undo (the further matches' texts are read after the
passages again).

**3.20.0** (no schema change, no new env; new setting `search.furtherMatchesBudgetMilliseconds`, default 300): image
only. The index writes on every passage point where its passage lies in the stored text object (bytes of the JSON:
`passageWindowByteStart`, `passageWindowByteLength`, `passageWindowTextStart`, `passageWindowSha256`, `passageLine`,
`isPassageReadByOcr`; `DriveDocumentText::findPassageWindowsOfChunks()`), and the search reads only that window per hit
(about 1 to 4 KiB, one ranged GET) instead of up to `search.passageTextMaxBytes` (512 KiB) of the text's start. A page of
20 hits reads some tens of KiB instead of up to 10 MiB: in the field (3.19.0, an S3-compatible store) every page missed
`search.passagesBudgetMilliseconds` (`BUDGET`) because those megabytes did not arrive within a second. **Points written
before 3.20.0 carry no window** and are read as before (pages may mix both; such a hit can still come without its
passage, `BUDGET` or `READ_CAP`); a file gets its windows when it is indexed again (any change, a text derived again, a
file the self-healing sweep heals; the sweep does not look for missing windows). **Optional backfill, per tenant:**
`app:drive:index:reconcile` (a task for every file; `--spaceId` for one space; multi-tenant `--tenant=<id>` or
`--all-tenants`), run once after every web pod and `drive_index` consumer runs 3.20.0 (a 3.19.0 consumer still
writes points without windows). When: where content search passages still come out `BUDGET` (a slow or remote
S3-compatible store); on a fast local store the old read stays within the budget and the backfill can wait for the
files' own changes. Cost: the tasks run at backfill priority (changes go first) on `drive_index`; each reads the file's
stored text and writes its points again, no embedder call for a passage whose vector exists (the vectors stored next
to the blob, `reuseVectors`); `app:drive:index:status` shows the queue. The further matches of a hit with a window read its stored text within
`search.furtherMatchesBudgetMilliseconds`; a text not read in time costs the hit its further matches only
(`skippedStages` `FURTHER_MATCHES`). **Back to 3.19.0:** the image only; 3.19.0 reads the payload fields it knows by
name and ignores the window fields (`DriveIndexPointPayload::fromEnginePayload()`), so points written by 3.20.0 search
as before (the text's start); its own index writes drop the windows again, harmless for a later 3.20.0. A host copy of
the settings file that carries `furtherMatchesBudgetMilliseconds` needs no change (3.19.0 ignores the key).

**3.19.0** (no schema change, no new env; new setting `search.passageReadHttpVersion`, default `"1.1"`): image only. The
search reads the stored texts of a page's passages each on a connection of its own over HTTP/1.1 instead of one
multiplexed HTTP/2 connection to the store, so a page whose hits are all content hits (typically a continued page) no
longer misses `search.passagesBudgetMilliseconds` for that reason. A host with its own copy of
`config/app/CloudDrive/Server/settings.php` gets the default without the key; `"store"` keeps the store's own
`httpVersion` (the behaviour of 3.18.0). Works with every client; with ddd-clouddrive 2.24.0 (`findFiles` reads no node
per hit) a continued page of the agent's search answers faster as a whole. Back to 3.18.0: the key is ignored.

**3.18.0** (no schema change, no new env, no new setting): image only. K11 takes `isScanned` false for a blob of an
EXTERNAL space (400 `NOT_EXTERNAL_SPACE` for any other space): the type policy of the space runs, the malware scan does
not, and the blob is RELEASED without a scan record (`scanLimitBytes` null), so it is never reused for equal content and
a copy of it into a space of ours (K15) is scanned there. The host's client sends it for a connected drive's file its
provider already scanned (ddd-clouddrive, setting `connectedDriveViewing.skipMalwareScan`); nothing to configure on the
service. Multi-tenant: the ingest job carries `DriveIngestWithoutScanStamp`; a consumer of 3.17.x drops the stamp and
scans, a job sent by 3.17.x has none and is scanned, so a rolling deploy is safe in both directions. A job that fails on
the way (SCAN_FAILED) is taken up again by the maintenance with the scan. Back to 3.17.1: the field is ignored (scanned
as before); blobs released without the scan stay without a scan record and are never reused.

**3.17.1** (no schema change, no new env, no new setting; floor mgamadeus/ddd-clouddrive 2.22.1): image only. The
`aiDescription` of 3.17.0 never reached a host: the service builds the node answer into the client classes it installs
and sets the field only where the installed `DriveNodeGetResponseDto` declares it, and the 3.17.0 image still installed
ddd-clouddrive 2.17.0, whose DTO lacks it. What an operator changes:
1. **Image:** the image of this version for every role. It installs mgamadeus/ddd-clouddrive 2.22.1 or later, so the
   single-node read (C7) answers `aiDescription`. Nothing else on the service: no apply, no command, no re-captioning.
2. **Host:** pin mgamadeus/ddd-clouddrive 2.22.1 or later on the host as well; its client hydrates the field
   (`DriveNodeDetails::$aiDescription`), and the file drawer shows it with @mgamadeus/ddd-admin-ui 0.25.0. A host on an
   older client still gets an answer, without the field.
3. **Captions made before 3.17.0** are read as they are: the caption run (K20) of every version since 3.9.0 writes the
   same row (a CAPTION derivative of the blob, its JSON in `placeholder`), and C7 reads that row of the current
   version's released blob (`DriveBlobCaptionsService::findCaptionOfNode()`). No backfill. A file whose current version
   is newer than its caption shows none until K19 / K20 caption it.

**3.17.0** (no schema change, no new env, no new setting): image only. The single-node read (C7 and every answer
shaped like `DriveNodeGetResponseDto`) answers the machine caption of the picture a file shows now as `aiDescription`
(docs/api.md 4.17): read from the stored caption row of the current version's released blob, so it needs no schema
step and runs before any apply; a missing derivatives table or a failing read leaves the field out, never the answer.
List answers never carry it. What an operator changes: the image of this version. Captions must be on for the tenant
(`contentIndex.captions.enabled`, the default) and made by the host (K19 / K20), else the field stays absent. The field
needs mgamadeus/ddd-clouddrive 2.22.0 or later on both sides: in the service image (its `DriveNodeGetResponseDto`
declares it; the service sets only declared fields) and on the host. The 3.17.0 image still installed 2.17.0, so the
field never came: take 3.17.1, which installs 2.22.1, and pin 2.22.1 or later on the host; the file drawer shows it
with @mgamadeus/ddd-admin-ui 0.25.0.

**3.16.1** (no schema change, no new env; two new settings with defaults): a content search no longer waits for the
store. The passages of a page were cut from the stored texts of its hits, each read whole, in one parallel round that
waited for the slowest object; on a slow or throttled bucket (async-aws retries with backoff) a page of large web
downloads (HTML and JSON of 50 to 350 KB) spent 24 to 28 s in `content-passages`, held its FPM child and slot that long
(also after the caller had given up: PHP-FPM learns of a closed connection only when it writes) and queued the tenant's
other searches behind it. From 3.16.1 each text is read up to `search.passageTextMaxBytes` (512 KiB, a ranged GET of a
presigned URL), all reads at once, and only for `search.passagesBudgetMilliseconds` (1000); the reads still running then
are cancelled, their hits come without a passage (`passageOmittedReason` `BUDGET`, `skippedStages` `PASSAGES`), never
dropped. A caller may send `deadlineMilliseconds` (C3, C4): the passages end 300 ms before it, and past it the spelling
run, further matches, matched sentences, place counts and facets are left out (docs/api.md 4.16). What an operator
changes: the image of this version. Optional: `search.passagesBudgetMilliseconds` (lower it where the bucket is slow,
0 = no passages), `search.passageTextMaxBytes` (at least 64 KiB; › Content index › Search settings). A host that keeps
its own copy of `config/app/CloudDrive/Server/settings.php` (it replaces the package's file) adds the two keys to its
`search` block or relies on the defaults (1000 ms, 512 KiB), which apply when a key is missing. Hosts take
mgamadeus/ddd-clouddrive 2.21.1 to send the deadline from the agent's search and to show what is missing.

**3.16.0** (no schema change, no new env, no new setting): image only. In multi-tenant mode an ingest consumer could
end before its ack (exit 70, cause `CONSUMER_ENDED`, issues log "The drive consumer ends before the ack: the handler
left work queued for after a commit that never happened") after it had stored, previewed and indexed the file; the
lease closed ABANDONED and the row came back after `redeliver_timeout` (one hour), once or every hour. The release's
change wrote a new content index task (a first file, or one whose earlier task had run) and dispatched its job inside
the change's transaction; the job's work hint waits for the commit, and outside a request nothing ran it after that
commit. From 3.16.0 the transaction that `DriveTransactionsService::runInTransaction()` opens runs that work at its
commit and drops it at its rollback, in consumers and commands as in requests. The leave check stays; its message now
names the waiting work (`DriveAfterCommitWork::describe()`, e.g. `DriveDoctrineTransport::{closure}
(DriveDoctrineTransport.php:660)`). Single-tenant installations queue no such hint and were not affected by this path.
What an operator changes: the image of this version, nothing else; rows already back in the queue are handled once more
and acknowledged. The same image brings the search filters of the minor: C4 takes `createdFrom`, `createdTo`,
`uploadedBy` and `createdByMe`, and the content search (`inContent=true`) of C3 and C4 applies them and `origin` as the
name search does (docs/api.md 4.8, 4.16); no client release, no re-indexing.

**3.15.7** (no schema change, no new env, no new setting, no re-embedding): a tenant whose content index is switched on
while its collection is missing gets it from the next `app:drive:maintain` (› Content index › Rollout): the maintenance
provisions it the way `app:drive:index:provision` does and queues every file as `app:drive:index:reconcile` does, with
one INFO line naming the tenant. Up to 3.15.6 the healing stopped with `ENGINE_UNAVAILABLE` until an operator ran both
commands. `app:drive:index:status` adds `collectionDimensions` and `collectionHint` (what to do while
`collectionAvailable` is false, or the collection's vectors have another size than `contentIndex.embedder.dimensions`).
What an operator changes: the image of this version, nothing else. The maintenance pod creates the collection with the
key it already has (`PLATFORM_CLOUDDRIVE_QDRANT_API_KEY` or the tenant's `contentIndexToken`); a key that may not create
collections makes the run log a warning and try again next run: run `app:drive:index:provision` with a key that may.

**3.15.6** (no schema change, no new env, no re-embedding): the meaning candidates are found as an exact search finds
them. Up to 3.15.5 the search service ranked them by its int8 copy of the vectors only: a query whose best passage is
about 0.3–0.45 could lose that passage to its neighbours, and which one it lost changed while the index was written (a
file found by meaning in one run and not in the next, all its passages with their vectors). A small collection was no
exception: what the engine scans in full (below its indexing threshold, no graph) it compared by the int8 copy too, so a
full scan was no exact search either. From 3.15.6 the meaning query
asks for `hnsw_ef` 512 and oversampling 3 with rescoring by the full vectors (› Content index › Settings,
`denseSearch`). What an operator changes: the image of this version, nothing else; the search service needs no change
(Qdrant 1.10 or later). Cost: measured on 60k passages over all spaces, p95 6.6 ms instead of 4.3 ms (an exact search
12 ms). The calibration of 3.15.5 was made on answers of the earlier search: the next field replay on 3.15.6 confirms
it.

**3.15.5** (no schema change, no new env, no re-embedding): the meaning cut calibrated on a replay of field answers
(`tests/Unit/ContentIndex/DriveMeaningCutReplayEvaluationTest.php`): the right file on rank 1 above the cut for 16 of
20 queries (14 before), a foreign query shows at most one hit, marked `isMeaningUncertain` (4 of 10 showed more). What
an operator changes: **search settings** (› Content index › Settings): `qualityCut.meaningMinScore` 0.37 (0.32),
`qualityCut.meaningUncertainMinSpread` 0.15 (0.1), `qualityCut.meaningUncertainGuessHits` new (1). A host that copied
`config/app/CloudDrive/Server/settings.php` keeps its old values: it must take the three keys
(`meaningMinScore` 0.37, `meaningUncertainMinSpread` 0.15, `meaningUncertainGuessHits` 1 under
`contentIndex.qualityCut`) or remove them; a copy without the new key gets the guess by default but keeps 0.32 / 0.1
and with them the foreign hits of the replay. The values hold for
the shipped embedder (Qwen3-Embedding-0.6B with its query instruction); with another one, replay its answers. Hosts: a
weak-spread answer now has one hit above the cut with `isMeaningUncertain` true: show it as a guess ("not certain:
perhaps this"), not as a match.

**3.15.4** (no schema change, `app:drive:schema:apply` is a no-op; no new env or setting): a file indexed again (a
reindex, the self-healing sweep, a text derived again) keeps the vectors of its unchanged passages while its task runs,
instead of being found only by its words until its `CONTENT` task comes (› Content index › No vector twice). What an
operator changes: the image of this version for every role, nothing else. Every `CONTENT` point written from now on
carries `denseInputSha256`; older points are not looked for: a file runs again only when it would anyway, and only one
whose vectors object is missing (no write access to derived objects) or older than 3.10.0 embeds its passages once
more, as up to 3.15.3.

**3.15.3** (no schema change, `app:drive:schema:apply` is a no-op; no new env; no re-embedding; floor
mgamadeus/ddd-clouddrive 2.17.0): the meaning cut follows similarity, a wider scope no longer hides what a space shows,
"zahn" offers no "zahl" beside its translation hits, an answer counts the owed index work of the searched places, day
filters and periods in the caller's time zone, a self-healing sweep that names where it stands, `reindex --now` past a
back-off, and every skipped tenant entry in the log. What an operator changes:
1. **Image:** the image of this version for every role. It installs mgamadeus/ddd-clouddrive 2.17.0 or later: the
   service builds its answer into the client classes it installs and drops a field they do not declare; 3.15.2
   installed 2.14.0, so `meaningPendingFileCount`, `isMeaningPending` and a null `isReadByOcr` never reached an answer.
   Hosts take 2.17.0 to read them and the new `contentIndexPendingFileCount` / `contentWordsPendingFileCount`
   (`docs/api.md` 4.16.1).
2. **Search settings** (› Content index › Settings): `qualityCut.translationUnderstoodMinSimilarity` is 0 (0.5 in
   3.15.2) and `qualityCut.meaningUncertainKeepMinSimilarity` is new (0.48). A host that copied
   `config/app/CloudDrive/Server/settings.php` keeps the values of its copy: set the first to 0 or remove it; the second
   takes its default. 0.48 is calibrated for the shipped embedder; with another one, set it from its similarities.
3. **Hosts:** a screen that reads `isMeaningUncertain` as "no hits" now gets hits above the cut beside it: show them,
   say "nothing certain found" only when none is above the cut (`docs/api.md` 4.16.1).
4. **Multi-tenant:** run `app:drive:tenants:check <file>` on the tenant file before the rollout (› Tenants › Skipped
   entries); a queue a share reserves on must be listed in `platform.consumers` (1 when not listed). For index
   throughput raise `shares.drive_index` first (› Content index › Throughput under a backlog).
5. **Expect:** every `app:drive:maintain` run writes a sweep line `content index healing: sweep from node … to …`; the
   line `state not kept: …` means the tenant's store answers an older state than it was written (› Content index ›
   Self-healing).

**3.15.2** (no schema change, `app:drive:schema:apply` is a no-op; no new env; no re-embedding): the `drive_index`
queue is compacted and lost jobs are counted per task (› Content index › Throughput under a backlog › Queue compaction,
Lost jobs), `MEANING` hits are ordered by `meaningSimilarity`, the meaning floor is off again, a new default query
instruction, an answer says when its hits' meaning is still owed (`meaningPendingFileCount`, `isMeaningPending`) and why
it has no content hits (`INDEX_UNAVAILABLE`), further matches without an index query, the first query after an idle
embedder waits for the model (› Content index › Embedder). What an operator changes:
1. **Image:** the image of this version for every role. Hosts take the mgamadeus/ddd-clouddrive release after 2.15.0 to
   see `meaningPendingFileCount` and `isMeaningPending`, and 2.15.0 for `isReadByOcr` null (an older client drops the
   first two and answers `isReadByOcr` false as before).
2. **Query instruction:** the shipped `contentIndex.embedder.queryPrefix` is now Qwen3's web search instruction
   (`DriveContentIndexSettings::DEFAULT_QUERY_PREFIX`, › Content index › Settings). A host that copied
   `config/app/CloudDrive/Server/settings.php` into its own config keeps the instruction of its copy (the earlier
   default "Given a search query in any language, retrieve files whose name, description or text match it"): replace it
   by the new default, or remove the key from the copy. No reindex either way (the instruction is on the query side
   only); the query vector cache is keyed by the instruction, so the first queries after the switch embed again.
3. **Meaning floor:** a host that set `contentIndex.qualityCut.meaningFloor` 0.48 (the 3.15.1 default, copied or set
   by hand) sets it to 0 or removes it: right and wrong meaning answers overlap at that value (› Content index ›
   Settings). A floor tuned from your own labelled pairs may stay; `meaningFloorMode` FIXED is the default.
4. **Expect once:** the first `app:drive:maintain` runs delete undelivered `drive_index` jobs of tasks gone and
   duplicates, at most 100,000 per run (the line `content index queue: … deleted`); `app:drive:index:compact-queue
   --dryRun` shows the count before. The first search after five idle minutes may take up to 6 s
   (`meaningColdAfterIdleSeconds` 0 restores the old deadline).
5. **Optional:** passages written before 3.15.2 have no text length; `meaningFloorMode` TEXT_LENGTH knows it for them
   only when the text ended inside its first passage (a reindex fills it; FIXED and RELATIVE need nothing).

**3.15.1** (no schema change, no new env, no new setting): the maintenance sends again only lost index jobs, most urgent
first (› Content index › Throughput under a backlog › Lost jobs), reconcile and provision leave a task a live worker
processes, a stopped self-healing shows, and the meaning floor is on (`qualityCut.meaningFloor` 0.48; off again from
3.15.2). What an operator
changes:
1. **Image:** the image of this version for the maintenance loop (`drive-maintain`) at least; the other roles as usual.
2. **Network:** the maintenance loop reaches the search service (3.14.0 step 5; `search-egress` in
   `docs/examples/kubernetes-multi-tenant.yaml`). Watch `healStoppedRuns` in `app:drive:index:status` and alert on
   `drive_index_heal_stopped_runs` > 2 (› Monitoring).
3. **Meaning floor:** `contentIndex.qualityCut.meaningFloor` is 0.48 in 3.15.1 (0 again from 3.15.2: right and wrong
   meaning answers overlap, › Content index › Settings).

**3.15.0** (no schema change, no new env; floor mgamadeus/ddd-clouddrive 2.14.0): meaning similarities on the search
answer and meaning thresholds by similarity, `families` on the search over all spaces, faster pages (passages of the
first 20 hits, place counts and facets no longer skipped), words of new files written during an embedder outage with a
short back-off instead of failed tasks, and the preview lane taken from the delivery URL. What an operator changes:
1. **Image:** the image of this version for every role. Hosts take `mgamadeus/ddd-clouddrive` 2.14.0 to see
   `meaningSimilarity`, `bestMeaningSimilarity`, `meaningSimilarityAtRank5` and to send `families` on every search route
   (an older client drops them).
2. **Settings (optional):** `contentIndex.qualityCut.meaningFloor` (0.48 in 3.15.1, 0 from 3.15.2; › Content index ›
   Settings),
   `meaningBesideWordsMinSimilarity` 0 (off) until set from the field values; `meaningBesideNamePrefixMaxLetters` 5 is on (0 = as
   before); `search.passageHitsPerPage` 20 (0 = a passage for every hit, at its cost): a screen showing more than 20
   hits shows the match line of the first 20.
3. **Nothing for the index:** a task meeting the embedder or the search service not answering waits 15 s, 30 s, then
   every 60 s with no attempt counted (› Content index › Throughput under a backlog); tasks an older release left FAILED
   for such a cause are still taken up by the self-healing.
4. **Preview lane:** no host change for the image's nginx: E3 answers `/drive-content/deliveries/preview?token=…` for
   previews and nginx takes the lane from the path (the host's `X-Accel-Redirect` keeps it). A host in `x-accel` mode
   still replaces the one-line header form by the two-line form (step 2 of 3.5.1, docs/api.md 1.7) for URLs issued
   before. **An nginx configuration of your own** maps the lane from `$uri` first (`location ~
   ^/drive-content/deliveries(/preview)?$`, › Web gateway › Preview lane) and adds `lane=$drive_delivery_lane` to its
   `log_format`.

**3.14.0** (no schema change, `app:drive:schema:apply` is a no-op; no new env; floors mgamadeus/ddd 4.7.1 and
mgamadeus/ddd-clouddrive 2.13.1): scanned PDFs read again after the sandbox failure of mgamadeus/ddd 4.7.0, the
content index heals itself in `app:drive:maintain`, filter-only searches, the preview lane's tenant share counted of
its 64 slots. What an operator changes:
1. **Image:** the image of this version for every role (the schema step changes nothing).
2. **Per tenant, once:** `app:drive:index:text-backfill --reason=EXTRACTION_FAILED --dryRun --tenant=<id>` (or
   `--all-tenants`) lists the PDFs stored `FAILED` while 4.7.0 ran; then without `--dryRun` (› Content index › OCR of
   scanned PDFs). The maintenance's sweep would reach them too, but slowly.
3. **Settings (optional):** `CloudDrive.Server.settings.heal` — `vectorsRatePerMinute` 20, `sweepRatePerMinute` 20,
   `textRequestsPerRun` 10, `retryPauseHours` 6, `maxRetries` 3 (0 = never retried); the defaults need no action
   (› Content index › Self-healing).
4. **Expect once after the update:** index tasks, texts and previews that FAILED during an earlier outage (FAILED longer
   than `heal.retryPauseHours` ago: at once) are retried by the first maintenance runs; to keep them as they are, set
   `heal.maxRetries` 0. An alert on FAILED counts may meet the new reason code `RETRIES_EXHAUSTED`.
5. **Network: the maintenance reaches the search service.** The self-healing reads and counts index points in
   `app:drive:maintain`: the maintenance loop (`drive-maintain`) needs egress to the search service (Qdrant) like the
   `drive_index` consumers and web. Without it every run logs `content index healing: stopped: the search service does
   not answer or the collection is not provisioned` and heals nothing (› Content index › Self-healing; the stop shows
   in `app:drive:index:status` `healLastStoppedReason` and `/metrics` `drive_index_heal_stopped_runs`).
5. **An nginx configuration of your own** adds `refusal=$sent_http_x_drive_refusal` to its `log_format` to tell a
   429 for slots from one for the request budget (the shipped `docker/nginx.conf` has it).

**3.8.0** (schema: the index `DriveWorkingCopyEntries (driveSpaceId, driveNodeId)` only; the code runs before it
exists, a file list's staged-changes mark is only slower; no breaking change, no re-embedding): ranked content search
with a quality cut, Office first-page pictures, text excerpts, the preview lane for the issue of a delivery. What an
operator changes:
1. **Schema, then image:** `app:drive:schema:apply --dryRun`, then `app:drive:schema:apply` with the new image (it adds
   the index), then the image of this version for every role.
2. **An nginx configuration of your own** adds `location = /api/drive/deliveries` like the delivery read's
   (`auth_request /internal/drive-admit-delivery`, `fastcgi_pass $drive_delivery_upstream`, the lane's `DRIVE_SLOT_*`
   parameters; the shipped `docker/nginx.conf` has it). Without it the issues of a page of tiles stay on the main
   slots and can draw 429 `slots` (› Web gateway, preview lane).
3. **Content index settings:** remove an explicit `contentIndex.factsMeaningScoreFloor: 0.5` (and an explicit
   `denseScoreThreshold: 0.35`, `meaningDeadlineMilliseconds: 4000` or an own `embedder.queryPrefix`) unless you want
   them: a value you set wins over the new defaults, and 0.5 drops every one-word cross-language hit. The new
   `contentIndex.qualityCut.*` keys need nothing (› Content index).
4. **Per tenant, once:** `app:drive:index:fill-missing-vectors --dryRun --tenant=<id>` (or `--all-tenants`); when
   `factsPointsWithoutVector` or `contentPointsWithoutVector` is above 0 and the embedder answers, run it without
   `--dryRun` and let the `drive_index` workers drain. Needs Qdrant 1.13 or later.
5. **Previews of existing files:** `app:drive:derivatives:backfill --tenant=<id> --family=TEXT --dryRun`, then without
   `--dryRun` (cheap). Office pictures only after `officeRenditions.enabled` is on (off by default; a tenant switches
   the conversion at upload off with `derivatives.office.enabled: false`): `--family=OFFICE --dryRun` counts the
   documents, then run it in steps with `--limit` (one LibreOffice conversion each, 2–10 s of one core in the
   `drive_render` consumer). Otherwise `app:drive:maintain` backfills them at `backfill.ratePerMinute`.
6. **Clients:** the answer fields (`rankClass`, highlights, `isBelowCut`, `belowCutCount`, `scope`) and
   `previewExcerpt` reach a host with mgamadeus/ddd-clouddrive 2.8.0 (an older client ignores them; it also retries a
   gateway refusal of the delivery issue).

**3.7.2** (no schema change, `app:drive:schema:apply` is a no-op; an image step only; mgamadeus/ddd 4.7.0 is the
floor): the image no longer limits ImageMagick's time. Its `docker/imagemagick-policy.xml` drops the `time` resource
(60 s), and Core's `RasterImageDecoder` no longer sets one (it lifts a finite one before every read). On ImageMagick 6
(the image's) an exceeded time limit does not throw: it ends the whole PHP process, and its clock is process-wide, so a
long-running consumer could die on a tiny picture. What an operator changes:
1. **Image** of this version for every role (the schema apply is a no-op).
2. **A policy of your own** (mounted over `/etc/ImageMagick-6/policy.xml`): remove its `<policy domain="resource"
   name="time" …/>` line. `app:untrusted-input:check-runtime` reports `imagemagick-time-limit` UNSAFE (exit 1) on
   ImageMagick 6 while the line is there; the image build runs the same check.
3. **Environment:** set no `MAGICK_TIME_LIMIT` on any role. The decoder lifts it, other ImageMagick code would not.
A picture's time stays bounded by the queue supervisor's HANDLE deadline (Job queue). The death cause
`DECODER_TIME_LIMIT` remains for older images and host policies that still carry a time resource.

**3.7.0** (no schema change, `app:drive:schema:apply` is a no-op; no breaking change: the `DriveTenantLimits`
constructor gains two optional parameters): a tenant's requests are counted in three budgets per pod, interactive,
background and preview, and only admitted requests count (› Tenants › Limits). What an operator changes:
1. **Image** 3.7.0 for every role; no nginx or FPM configuration change (an nginx configuration of your own keeps
   working: the admission reads the class from `X-Drive-Call-Class` and the lane it already gets).
2. **Tenant file, after the rollout:** `limits.backgroundRequestsPerMinute` and `limits.previewRequestsPerMinute` are
   optional. A server up to 3.6.0 skips a tenant entry whose `limits` holds an unknown key as invalid, so add them only
   after every pod (web, consumers, maintenance) runs 3.7.0; back to 3.6.0, remove them first.
3. **Higher ceiling:** with only `requestsPerMinute` set, a tenant may now send that many interactive plus as many
   background plus at least 6000 preview requests per minute and pod (before: `requestsPerMinute` for all of them).
   Set the two new keys lower to keep a tighter ceiling; the web shares and slots still bound the concurrent load.
4. **Sandbox broker:** ddd-agent-sandbox 3.4.2 sends its drive transfers as `background`; an older broker's transfers
   stay interactive. Either order works.

**3.6.0** (no schema change, `app:drive:schema:apply` is a no-op; no breaking change, no public or protected
signature changed): released PDFs get previews of their first page (› Previews), and a file's first embedder batch is
sized from the embedder's last measured rate (› Content index). What an operator changes:
1. **Image** 3.6.0 for every role. It already ships `pdftoppm` (poppler-utils, as `pdftotext`) and bubblewrap; an own
   image needs both for PDF previews (without `pdftoppm`, or without a sandbox in multi-tenant mode, PDFs are
   `NOT_APPLICABLE` `RENDERER_UNAVAILABLE`).
2. **Settings** (› Previews): new defaults need no action (`derivatives.maxPdfSourceBytes` 512 MiB, never more than
   `ingest.localScratchBytes`; `derivatives.pdfRenderTimeoutSeconds` 60).
3. **Existing PDFs** get their previews from `app:drive:maintain`'s backfill (every 900 s, `derivatives.backfill.ratePerMinute`
   × 15 per run, newest first): no command to run. **CPU:** one `pdftoppm` run per PDF on the `drive_render` consumer
   (typically 0.1–2 s of one core, up to the timeout); lower `backfill.ratePerMinute` to spread the backfill.
4. **`drive_render` consumers** switch with the web pods: a PDF job that a 3.5.1 consumer takes ends `FAILED`
   `UNDECODABLE` (3.5.1 reads it as a picture; over 64 MiB `SOURCE_TOO_LARGE`) and is never tried again; deleting that blob's `DriveBlobDerivatives`
   rows lets the backfill request it again.
The embedder change needs nothing: the 3.5.1 per-tenant rate keys in the cache are no longer written and expire on
their own. Back to 3.5.1: the image only; 3.5.1 shows no PDF previews, and a PDF job it still finds ends as in step 4.

**3.5.1** (no schema change, `app:drive:schema:apply` is a no-op; no reindex: stored passages and vectors stay
valid): the content index holds on a CPU-only embedder and a large file is indexed in slices, a search never waits
behind the backfill (meaning deadline, `meaningSkipped`), and a folder page of previews has a lane of its own. What an
operator changes:
1. **Image** 3.5.1 for every role. It ships the preview lane (`docker/nginx.conf`, the pool `[preview]` of
   `docker/php-fpm.conf`, the slot file of `docker/entrypoint.sh`; › Web gateway › Preview lane). **An nginx or FPM
   configuration of your own** adds the same; the web pod may run up to 24 more small FPM children (about 40–80 MiB
   each): check its memory limit, or lower `pm.max_children` of `preview`.
2. **Host in `x-accel` mode:** `set $drive_call_class $upstream_http_x_drive_call_class;` and
   `proxy_set_header X-Drive-Call-Class $drive_call_class;` in the internal location (docs/api.md 1.7; the one-line
   form `proxy_set_header X-Drive-Call-Class $upstream_http_x_drive_call_class;` sends nothing: inside
   `proxy_set_header` the variable already names the new upstream). From 3.15.0 the lane comes from the delivery's
   path and the header is only a fallback; without either previews stay interactive, as before.
3. **Settings** (› Content index › Settings): new defaults need no action (`embedder.batchSize` 8,
   `embedder.timeoutSeconds` derived, `embedder.maxBatchSeconds` 15, `embedder.queryTimeoutSeconds` 6,
   `maxPassagesPerTaskRun` 64, `meaningDeadlineMilliseconds` 4000, `factsMeaningScoreFloor` 0.5); a value you set
   yourself always wins (remove an explicit `timeoutSeconds` to get the derived one).
4. **Optional:** `OLLAMA_NUM_PARALLEL=2` on the embedder, or a query-only embedder with the same model and settings for
   the web pods (`PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL`; › Content index).
5. **Subclasses:** one that overrides `DriveContentIndexService::runTask()` or `indexFile()` overrides
   `runTaskSlice()` / `indexFileSlice()` instead; the job no longer calls the former.
The answer fields `meaningSkipped`, `meaningSkippedReason` and `matchedPart` reach clients with
`mgamadeus/ddd-clouddrive` 2.5.1 or later. During the rollout a 3.5.0 pod reads a file's incomplete embeddings object as
missing and embeds the whole file (correct, only slower). Back to 3.5.0: the image only.

**3.5.0** (schema: the tables `DriveBlobDerivatives` and `DriveIndexTasks` and a trigram index on `DriveNodes`, all
additive; the image runs on a 3.4.0 schema without errors: no previews, no content search, scans as before): picture
previews (› Previews), the content search (› Content index), scans of large files (› Malware scan › Large files),
side-by-side writes into one folder without a deadlock 500. What an operator changes, in this order (multi-tenant:
`--tenant=<id>` or `--all-tenants` on every command):
1. **Qdrant** (1.10 or later) in the cluster: `docs/examples/kubernetes-content-index.yaml`.
2. **The embedder** in the cluster: Ollama serving `qwen3-embedding:0.6b` from a derived model with
   `PARAMETER num_thread 4` (› Content index › Embedder).
3. **Image** 3.5.0 for every role; it adds `poppler-utils` (`pdftotext`) and `librsvg2-bin` (`rsvg-convert`). An image
   of your own installs both.
4. **Schema** in the binding order above: `app:drive:schema:apply --dryRun`, `app:drive:schema:apply`, then the
   deployments. The trigram index (`CREATE INDEX … USING gin ((ddd_fold("nameFolded") COLLATE "C") gin_trgm_ops)`)
   builds while `DriveNodes` is locked for writes: on a large table in a quiet minute.
5. **Consumers:** `drive_render` running (it makes the previews); new `drive_derive` (1; multi-tenant: drive-render's
   runtime, PDFs are parsed only in the sandbox) and `drive_index` (1); multi-tenant also `platform.consumers`.
6. **Env** on the web pods and both new consumers: `PLATFORM_CLOUDDRIVE_QDRANT_URL`, `PLATFORM_CLOUDDRIVE_QDRANT_API_KEY`
   (or a tenant's `contentIndexToken` file), `PLATFORM_CLOUDDRIVE_EMBEDDER_URL` (`PLATFORM_CLOUDDRIVE_EMBEDDER_API_KEY`
   when it wants one).
7. **Settings** `contentIndex` (› Content index › Settings): `enabled: true`, `engine: qdrant`,
   `embedder.adapter: openAiCompatible`; per tenant in the tenant file. Previews need no setting (`derivatives`, on).
8. **Fill the index:** from 3.15.7 the next `app:drive:maintain` provisions the missing collection and queues every
   file; for an immediate start `app:drive:index:provision`, then `app:drive:index:reconcile`; `app:drive:index:status`
   shows the backlog.
9. **clamd per largest accepted file** (› Malware scan › Large files, the table there): the clamd size settings
   `maxFileSize`, `maxScanSize`, `streamMaxLength` of the drive ship unset and, unset, now follow the largest file the
   drive accepts (default 250 MB) instead of clamd's own defaults. Raise clamd.conf, its memory and temp emptyDir and
   roll clamd out first (wait for PONG); a file clamd cannot take is locked `SCAN_TOO_LARGE` as before, and L1
   `scanLimitProblem` names what is still too low. After the raise, `app:drive:scan:rescan-blocked-by-scan-limit` (or
   the next `app:drive:maintain` round) scans the locked files. Values you set yourself stay as they are.

Back to 3.4.0: the deployments only (the new tables and the index stay); stop `drive_derive` and `drive_index`;
preview jobs left on `drive_render` are refused by a 3.4.0 consumer (`drive_failed`, `DECODE_REFUSED`) and can be
discarded.

**3.4.0** (no schema change, `app:drive:schema:apply` is a no-op; an image step only): a tenant past its
`limits.requestsPerMinute` is answered 429 `REQUEST_RATE_EXCEEDED` with `X-Drive-Refusal: rate` and `Retry-After`
until the next minute (no free slot stays 429 `TOO_MANY_REQUESTS`, now with `X-Drive-Refusal: slots`), and the new
route I14B `POST /workingCopies/{id}/restoreGrants/batch` grants up to 1000 restores in one call. What an operator
changes:
1. **Image** 3.4.0 for every role, in the binding order above.
2. **An nginx configuration of your own** (mounted over the image's): add
   `auth_request_set $drive_retry_after $upstream_http_x_drive_retry_after;` beside the other `auth_request_set` lines
   in both main-pool locations, and in `location @drive_refused` the branch
   `if ($drive_refusal = rate) { add_header Retry-After $drive_retry_after always; add_header X-Drive-Refusal rate always; return 429 '{"error":"The request budget of this minute is used up; retry in the next minute.","reasonCode":"REQUEST_RATE_EXCEEDED"}'; }`
   and `add_header X-Drive-Refusal slots always;` in the `429` branch (`docker/nginx.conf`). Without the `rate`
   branch a rate refusal falls through to 403; without the `auth_request_set` the 429 carries no `Retry-After`.
3. **Callers:** ddd-clouddrive 2.3.0 reads `X-Drive-Refusal` (it waits for a slot, but not for a used-up minute) and
   claims a sandbox's files through I14B; an older client takes a rate refusal for no free slot (it waits within its
   wait budget, then reports the drive busy) and keeps calling I14 per file. A client 2.3.0 against a server before
   3.4.0 falls back to I14 per file (I14B is an unknown route there). Size
   `requestsPerMinute` for agents in large spaces: every restore read (I19) counts as a request.

**3.3.0** (no schema change, `app:drive:schema:apply` is a no-op; an image step only): the web gateway keeps a slot
reserve per call class (`X-Drive-Call-Class: interactive | background`, Web gateway › 3) and answers a 429 for no free
slot with `Retry-After: 1`. What an operator changes:
1. **Image** 3.3.0 for every role, in the binding order above. The slot file's records grow from 121 to 122 bytes;
   the entrypoint writes a fresh file at every start of a pod, nothing to migrate.
2. **An nginx configuration of your own** (mounted over the image's): add `map $host $drive_slot_reserved_interactive
   { default 3; }` and `map $host $drive_slot_reserved_background { default 3; }` and pass them as
   `fastcgi_param DRIVE_SLOT_RESERVED_INTERACTIVE` / `DRIVE_SLOT_RESERVED_BACKGROUND` in the admission location and
   both main-pool locations, plus `add_header Retry-After 1 always;` on the 429 refusal (`docker/nginx.conf`).
   Without the parameters the defaults (3 each) apply.
3. **Tuning:** 0 turns a class's reserve off (both 0 = 3.2.x). Hosts on a client before ddd-clouddrive 2.2.0 send no
   header, so every call counts as interactive and may use 11 of 14 slots; set the background reserve to 0 until they
   send it if those 3 slots are missed. A proxy between host and service must pass `X-Drive-Call-Class` through.

**3.2.1** (no schema change, `app:drive:schema:apply` is a no-op; an image step only): the image runs ImageMagick
under the allow-list `docker/imagemagick-policy.xml` (installed as `/etc/ImageMagick-6/policy.xml`) instead of
Debian's default, which refused PostScript, EPS, PDF and XPS only: MVG was decoded, an unpinned read of MSL crashed the
PHP process (segmentation fault) and TEXT aborted it. The service reads pictures pinned to their raster coder (Core's
`RasterImageDecoder`); the policy is the second fence for any other read. What an operator changes:
1. **Image** 3.2.1 for every role, in the binding order above (the schema apply is a no-op).
2. **Check:** `php app/bin/console app:untrusted-input:check-runtime` with the new image exits 0 (the image build
   already ran it and fails otherwise): every `imagemagick-reads-*` interpreter line SAFE (refused), the raster lines
   SAFE, no `gs` on the PATH. `svg-rasterizer`, `inherited-descriptor-closing` and `process-sandbox` may answer
   UNAVAILABLE; that is no failure.
3. **A policy of your own** (a ConfigMap or volume mounted over `/etc/ImageMagick-6/policy.xml`, or a kernel of your
   own outside the image): start from `docker/imagemagick-policy.xml`. It must deny every coder (`domain="coder"
   pattern="*"`) and every module except JPEG, PNG, GIF, WebP and HEIC / HEIF — PS, EPS, PDF, XPS, SVG, MVG, MSL, TEXT
   and the pseudo-formats stay closed —, every delegate (`domain="delegate" pattern="*"`), every filter, `@` file
   lists (`domain="path" pattern="@*"`), and keep resource ceilings, but no `time` resource (from mgamadeus/ddd 4.7.0
   the check reports it UNSAFE on ImageMagick 6: an exceeded one ends the process). With mgamadeus/ddd below 4.3.3 an open MSL or
   TEXT coder ends the check with exit 139 and no output; from 4.3.3 the check reports it UNSAFE
   (`crashed while reading MSL (signal 11)`) and exits 1.

**3.2.0** (no schema change, `app:drive:schema:apply` is a no-op; an image step, optional tenant steps): a key prefix
per tenant (Tenants › Secrets layout › Key prefix), the sandbox's seccomp program also refuses new user namespaces,
mgamadeus/ddd 4.3.2 creates the sandbox's network namespace with `unshare` (Converter isolation › Sandbox). What an
operator of a 3.1.x deployment changes:
1. **Image** 3.2.0 for every role, in the order of Tenants › Rollout (multi-tenant) or Binding order (single-tenant).
   Its program refuses new user namespaces and the runtime probe requires that; the image ships util-linux 2.38
   (`unshare --map-user` needs 2.36.1; the image build fails below it). A kernel of your own outside the image needs
   util-linux 2.36.1 or later where the sandbox runs.
2. **Own seccomp program** (only where `officeRenditions.sandboxSeccompProgramPath` points to a program of your own):
   rebuild it from `docker/sandbox-seccomp` (or add its user-namespace rules) before the switch; otherwise the probe
   refuses it and renditions and merges stay off (L1 `converterSandboxProblem` names the reason).
3. **Tenants without a prefix:** nothing to do; their bucket fingerprint and keys stay as they are.
4. **Check:** L1 `converterSandboxProblem` is `null` on a web pod, `drive_renditions_problem` is 0. Under gVisor the
   sandbox's loopback is up (its own; no route, nothing of the host reachable), on runc it is down: both are expected.

**Adding a prefix to an existing tenant** whose bucket also holds the owner's other (non-drive) data, so that every
listing, sweep and multipart abort of the drive stays below the prefix (at the bucket's root `app:drive:maintain` aborts every
multipart upload of the whole bucket older than `unfinishedUploadExpiryHours`, the owner's included). Nothing is moved by the drive: the operator copies the
drive's objects to the prefix under the same relative keys.
1. Choose the prefix (strict form, Secrets layout › Key prefix; e.g. `owner/drive/`); no object of the owner may lie
   below it already.
2. Set the entry **`enabled: false`** and roll the tenant file out: requests answer 401, no job of the tenant is
   fetched, the maintenance skips it. Give the jobs already running time to end (the longest job's deadline); the rows
   still queued stay in the tenant's job table and run after step 7. An upload in progress is lost (its PENDING blob
   is swept later; the client sends it again).
3. Copy the drive's objects inside the bucket, `<key>` → `<prefix><key>`, keeping each key's remainder unchanged: the
   space folders `<space id>/…` (numeric first segment: blobs, their `.pdf`/marker/`.sanitized.svg` neighbours,
   `<space id>/uploads/…`) and `pending/…`; `_probe/…` need not be copied. Use a server-side copy (e.g.
   `aws s3 cp --recursive` or `rclone copy` with filters that match only these keys) and compare object counts and sizes
   of source and target. Unfinished multipart uploads cannot be copied: they are lost like the uploads of step 2.
4. Write `storage/prefix` into the tenant's secret directory (`<secretsRoot>/<id>/storage/prefix`).
5. `app:drive:tenants:fingerprint <id>` prints the new `resourceFingerprints.bucket` (the prefix is part of it); put it
   into the entry (until then the entry is skipped with `SECRET_BINDING_MISMATCH`). The database fingerprints do not
   change.
6. `app:drive:store-probe --tenant=<id>` (runs for the disabled entry): the probe writes and deletes below the prefix.
7. Set `enabled: true`; open a few files, a rendition and a download of the tenant, then watch the tenant's errors
   (a read of a file not copied answers `CONTENT_OBJECT_MISSING`).
8. Only then delete the drive's old objects at the bucket's root (the keys copied in step 3; never the owner's other
   data). The drive no longer reads, lists or sweeps them.

Moving a tenant from one prefix to another follows the same steps (copy `<old prefix><key>` → `<new prefix><key>`).
Single-tenant deployments use the named store's `Common.ObjectStorage.stores.clouddrive.prefix` as before.

**3.1.0** (no schema change, `app:drive:schema:apply` is a no-op; an image and a pod step for multi-tenant mode):
Office renditions and text merges work again in multi-tenant mode, each job in a bubblewrap sandbox of its own
(Converter isolation › Sandbox). What an operator of a 3.0.x multi-tenant deployment changes:
1. **Image** 3.1.0 for every role. It ships bubblewrap and the seccomp program
   (`/usr/local/lib/clouddrive/converter-sandbox.bpf`) and requires mgamadeus/ddd 4.3.1 or later (its sandbox root
   and `/dev` read-only; an older Core keeps the sandbox off). The upgrade order stays Tenants › Rollout.
2. **Runtime per role:** the web pods (their probe decides the rendition offer) and the `drive_render` consumers get a
   runtime that runs the sandbox: recommended gVisor (`runtimeClassName: gvisor`, a RuntimeClass with handler `runsc`
   installed on the nodes; admitted under Pod Security `restricted`; the gVisor facts were checked only in a nested
   `runsc` on arm64, not in a cluster), or the shipped seccomp profile with an unmasked
   `/proc` (Pod Security `baseline`; Sandbox › Runtime). `drive_ingest`, `drive_ingest_bulk`, `drive_transfer`, the
   maintenance loop and the prober keep the default runtime. Without this step nothing changes: renditions stay off
   with the reason in L1 (`converterSandboxProblem`) and `drive_renditions_problem`, merges keep the conflict.
3. **Settings:** `officeRenditions.enabled` on to offer renditions (the sandbox is forced, `isolation` is ignored);
   under gVisor `officeRenditions.maxProcesses` above the pod's own `www-data` processes plus a job's (Sandbox ›
   Runtime); a tenant entry's `limits.renditionScratchBytes` (else `officeRenditions.sandboxScratchBytes`, 256 MiB)
   now sizes each of its jobs' tmpfs: count it in the render pods' memory limit.
4. **Database file:** nothing to mount for `Base/Database.php` any more: the image's file turns `requireActiveScope`
   on by itself with a tenant file. Drop a copy mounted only for that key; a copy kept for other reasons keeps the key.
5. **Onboarding:** new tenant entries start with `enabled: false`, get `app:drive:schema:apply --tenant=<id>` (dry run
   first: it names each block's target database) and `app:drive:store-probe --tenant=<id>`, and are enabled afterwards
   (Tenants › Onboarding a tenant).
6. **Check:** L1 `converterSandboxProblem` is `null` on a web pod, `drive_renditions_problem` is 0.

For every deployment: text merges run under an address-space cap of their own (1 GiB) at every isolation level; a
rendition reads its source only up to the blob's recorded size and refuses a stored object whose size differs
(`UNAVAILABLE`, tried again later); a scratch reservation checks the pod's room and, apart, the tenant's web budget
(another tenant's reservations no longer count against it). Single-tenant deployments change nothing unless they
choose `officeRenditions.isolation: 'sandbox'` (outside the image they then provide the seccomp program or set
`sandboxSeccompProgramPath` empty).

**3.0.0** (multi-tenant mode; single-tenant deployments keep working unchanged, no data move). The schema step adds
the partial index `drive_messenger_delivered` on the job table, built CONCURRENTLY on a connection of its own to the
direct host (sends and fetches go on; an older open transaction makes it wait at most 10 s, then the apply warns and
the next apply builds it). The deployments switch **consumers first**:
1. `app:drive:schema:apply --dryRun` and `app:drive:schema:apply` with the new image (multi-tenant:
   `app:drive:control-store:apply` with the control store's role first, then `--all-tenants`).
2. The `drive_ingest` consumers (and the other consumers) to the new image.
3. Only then web and the maintenance loop. They send the new job `DriveIngestBlobMessage`, which a 2.1.0 consumer does
   not know and refuses into `drive_failed`; every other ingest row decodes on both releases (the dispatch an ingest
   job belongs to travels as a stamp a 2.1.0 consumer drops, and a 2.1.0 row has none), so a consumer of either
   release runs the jobs already waiting.
A rollback goes the other way round: web and the maintenance loop back first, the consumers last. A blob job a 2.1.0
consumer refused stays in `drive_failed` as a refused row (never retried); the maintenance of 3.0.0 sends that blob's
ingest again once `ingestLostMessageHours` passed. Moving to
multi-tenant mode: CHANGELOG › 3.0.0 › Host steps and Tenants below.

**2.0.2** (no schema change; `app:drive:schema:apply` is a no-op, but it now runs the stricter trust check): four
fixes of an external review. Host steps, all before the switch:
- **The trust check reads the roles PostgreSQL runs the application as** (Job queue › Control store role): every
  consumer and the maintenance loop open the pooled and the direct application connection with their own credentials
  and check `session_user` / `current_user` there. They need the application's credentials
  (`PLATFORM_DB_DEFAULT_USER` / `_PASSWORD` / `_DATABASE`, `_HOST` / `_PORT`, `_DIRECT_HOST` / `_DIRECT_PORT`, as Core
  reads them anyway) and EXECUTE on `pg_catalog.pg_control_system()` for both the application role and the control
  role (PostgreSQL grants it to PUBLIC by default; a host that revoked it grants it back or asserts below). A pooler
  that maps the login to another backend role (`user=`) is checked as that role: give the backend role no right on
  `drive_control`. **A control store on another server** than the application's connections fails closed with the
  new reason `CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED` unless the operator sets
  `controlStore.applicationCredentialsCannotReachControlServer => true` in `CloudDrive.Server.settings` after making
  sure the application's credentials reach no role there. Run `app:drive:schema:apply` (or
  `app:drive:queue:check-control-store` in a consumer pod) with the new image first: exit 1 names the reason.
  `PLATFORM_DB_DEFAULT_DIRECT_USER` is no longer read (Core never used it).
- **Alert** on the new reason code `CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED` like on the others (Control store alerts).
- **Lease fencing** (Job queue › Lease fencing): no schema step; leases written by 2.0.1 are read as they are. A stale
  worker's ack is refused with `DriveQueueLeaseLostException` in the issues log; the consumer then ends (exit 70) and
  the supervisor restarts it. During a rolling switch, 2.0.1 consumers are not fenced (their ack, sends and writes do
  not check the lease) and take a row over at the deadline without looking at the heartbeat, so a job may run twice
  as under 2.0.1 (at-least-once; the ledger keeps one entry per uuid). Fencing holds once every consumer runs 2.0.2: switch the consumer deployments together
  or scale the 2.0.1 ones to 0 first.
- **`app:drive:queue:discard-failed`** keeps rows whose identity cannot be authenticated and exits 1 (Failed jobs ›
  Discarding); a script that relied on it deleting forged or 1.0.x rows adds `--deleteUnverified`.
- The web gateway's slot writes are checked (Web gateway › Slot file): no step.

**2.0.1** (no schema change; `app:drive:schema:apply` is a no-op): empty polls stop writing to the control store; the
next `app:drive:maintain` runs delete the 2.0.0 backlog of closed leases without a message (up to 1,000,000 rows per
run; Job queue › Control store sizing). Host steps: restart the worker pods when the control store Secret
(`PLATFORM_DB_DRIVE_CONTROL_PASSWORD`) changes (Job queue › Rotating the control store password); optionally, add
`php app/bin/console app:drive:queue:check-control-store --no-debug` as the consumers' readiness probe (Job queue ›
Control store alerts).

**2.0.0** (single-tenant hardening; one additive schema step, no data move; **a new database role and secret** for
the queue's control store; host steps for the web pod and the workers). The job queue is signed JSON with a control store, every consumer runs under a supervisor, the web pod admits
a call before it reads its body, and the converter gets file, descriptor and process limits (sections Job queue, Web
gateway, Timeouts and Converter isolation below). Order:

1. **Scale every `drive_*` consumer to 0** (the maintenance loop may keep running). A 1.0.x consumer cannot read a
   2.0.0 row, and a 2.0.0 consumer refuses a 1.0.x row (it moves it to `drive_failed` as `LEGACY_FORMAT`, from where
   step 5 takes it back). Rows waiting in the queue stay where they are.
2. **New deploy step: the control store's role and secret** (Job queue › Control store role). In the drive's
   PostgreSQL, as its owner: `CREATE ROLE drive_control LOGIN PASSWORD '<new secret>'` and
   `GRANT CONNECT, CREATE ON DATABASE <drive database> TO drive_control`. Put `PLATFORM_DB_DRIVE_CONTROL_USER=drive_control`
   and `PLATFORM_DB_DRIVE_CONTROL_PASSWORD` into the secret manager and the environment of the schema job, every
   consumer and the maintenance loop (host, port and database default to the direct ones; `PLATFORM_DB_DRIVE_CONTROL_HOST`
   / `_PORT` / `_DATABASE` only for another server). The application role (`PLATFORM_DB_DEFAULT_USER`,
   the roles PostgreSQL runs the application's connections as from 2.0.2) must be no superuser and no member of `drive_control`: **a deployment whose
   application role is a superuser or the database owner with superuser rights gets a role of its own for the
   application first**, else its consumers fetch nothing. Only a stage named in `controlStore.sharedCredentialsStages`
   (default dev, test, local; never `prod…`) may run without this role, with a warning.
3. **`app:drive:schema:apply`** with the new image (direct database host, owner role for the drive's tables): it
   creates the schema `drive_control` (tables `leases`, `deaths`, `replay_ledger`, `kills`, `heartbeats`, `failures`) **with the
   control role**, revokes PUBLIC, and checks the trust boundary: exit 1 (and the reason) when the application role
   could write the store. `--dryRun` prints the DDL. The tables of the drive are not touched.
4. **Roll out** web, workers and the loop on the new image, with the host steps:
   - **Consumers:** each `drive_*` consumer runs `php app/bin/console app:drive:queue:supervise <transport> --limit=<limit>
     --timeLimit=3600 --memoryLimit=<memoryLimit>` instead of `messenger:consume` (`drive_render`:
     `--scratchRoot=/tmp/drive-render`). The supervisor starts `messenger:consume` as its child and keeps the
     container's main process; `terminationGracePeriodSeconds` stays.
   - **Web pod:** a volume of its own for PHP's body spool at `/var/lib/clouddrive/spool` in the PHP container
     (an `emptyDir` with `sizeLimit: 1152Mi`: 16 FPM children × 64 MiB + 10 %), writable by `www-data`. The shipped
     nginx and FPM configuration (an FPM pool `admit` on 127.0.0.1:9001 and a probe pool on 127.0.0.1:9002) and `php.ini` come with the image; a
     host that ships its own nginx or FPM files takes over the changes of `docker/` (Web gateway).
   - **Render pods:** a NetworkPolicy that allows the `drive_render` pods egress to the database and the bucket only
     (no clamd, no host, nothing else; Converter isolation).
5. **`app:drive:queue:resign --convertLegacyRows`** once, with the new image (`--dryRun` first), while the consumers
   are at 0: it converts every 1.0.x row in place to a signed 2.0.0 row (same id, queue and time) and takes rows that a
   2.0.0 consumer had already moved to `drive_failed` as `LEGACY_FORMAT` back to their queue. This is the only run
   that signs unsigned rows: an unsigned row proves nothing about its writer, so the option belongs to this step alone;
   a later run without it (a key rotation) leaves 1.0.x rows unsigned and counts them.
6. **Scale the consumers back up.**

Without a reachable, trusted control store the consumers fetch nothing until it is back (Job queue › Without the
control store): steps 2 and 3 come before step 4. The web container's start empties its spool before it frees a slot
(Web gateway › Spool), so a restarted web container starts clean.

**Rollback to 1.0.3** (after step 3 or 5). A 1.0.3 consumer cannot decode a 2.0.0 row and **deletes** it (Symfony's
Doctrine receiver rejects an undecodable row, which is a `DELETE`); its `messenger:failed:show` / `retry` delete such a
row in `drive_failed` the same way. So no 2.0.0 row may be left where 1.0.3 reads:

1. Switch the web pods and the maintenance loop back to 1.0.3 (from then on new rows are 1.0.x rows). Keep the 2.0.0
   consumers running: they drain the signed rows and move each 1.0.x row to `drive_failed` as `LEGACY_FORMAT` (kept).
2. Wait until no signed row is left outside `drive_failed`, delayed retries included:
   `SELECT queue_name, count(*) FROM messenger_messages WHERE queue_name <> 'drive_failed' AND headers::jsonb ? 'Body-Sign' GROUP BY 1`
   returns no row.
3. Deal with the signed rows in `drive_failed` (refused or failed jobs) with the 2.0.0 image: retry failed jobs with
   `app:drive:queue:retry-failed --all` (`messenger:failed:retry` cannot run a drive job: the consumer refuses it and
   ends with exit 70; Job queue › Failed jobs). `--all` retries only rows the control store authorizes (failures a
   consumer recorded, once each), never on the strength of a row's header, so a row a writer of the queue table
   planted or altered stays. Let the 2.0.0 consumers drain them and wait for step 2 again; export the rest — refused
   rows and rows without an authorization, which are never retried — (`SELECT * FROM messenger_messages WHERE queue_name =
   'drive_failed' AND headers::jsonb ? 'Body-Sign'`) and delete them; a 1.0.3 `messenger:failed:*` would delete them
   unread.
4. Scale the consumers to 0 and run `app:drive:queue:resign --returnLegacyRows` with the 2.0.0 image: the 1.0.x rows
   of step 1 go back to their queue unchanged.
5. Start the consumers on 1.0.3 (`messenger:consume`, without the supervisor). The schema `drive_control` can stay.

**1.0.3** (no schema change; security fix, a host step for the workers): the Office converter runs as its own uid
and a job that crashes its worker goes to `drive_failed` after `jobs.maxDeliveries` deliveries (sections Converter
isolation and Poison messages below). **Host step:** the container of the `drive_render` worker (the only process that
converts: a web request never runs LibreOffice) keeps `SETUID` and `SETGID` in its capability bounding set and runs without no_new_privs (`allowPrivilegeEscalation` not `false`). A
deployment that drops ALL capabilities adds the two back for that container only:

```yaml
securityContext:
  allowPrivilegeEscalation: true          # file capabilities of the runner; no setuid binary is involved
  capabilities:
    drop: ["ALL"]
    add: ["SETUID", "SETGID"]
```

Without them the converter still runs (`isolation` `auto`) but as the worker's uid, and the issues log gets a warning
once per process; `isolation: 'converterUid'` makes every conversion fail instead. No step for the queue: rows written
before it count their deliveries from their first fetch by the new code.

**0.5.2** (no schema change, no host step): `app:drive:maintain` also sweeps abandoned PENDING blobs
(`DriveMaintenanceService::sweepAbandonedPendingBlobs()`). A completed upload is PENDING until its file is written;
when the write never happens (F5 or a server copy, F7, G6, K15, a space transfer, answered with a conflict such as a
taken name, or broken off; an EXTERNAL blob copied by K15 whose file write never came), the blob stayed PENDING without a version for good,
with its object and the bytes it reserved in the space's quota: the blob sweep takes only unfinished, staged and failed
blobs past their `expiresAt`, and a completed upload has none. From 0.5.2 such a blob is removed when it is PENDING, no
version and no working-copy entry (staged blob or base version) uses it, and its last activity (`created`, `updated`,
the ingest marks) is older than `unfinishedUploadExpiryHours` (24 h), at most 500 per run, oldest first. The completion
of an upload counts as activity (it sets `updated`), so a client has the full window to repeat F5 after a conflict. Each row is
taken `FOR UPDATE SKIP LOCKED` and checked again under the lock (`DriveBlobsService::purgeBlob()`): a write holding the
blob is left for the next run; a write after the sweep finds no blob (F5 404, a write 409 `BLOB_PURGED`, K11 409
`BLOB_PURGED`). The object, its derived objects and attempt objects go first, the row last (a failure leaves a row the
next run retries), and the reserved bytes go back to the quota. **The first run after the update** deletes every such
leftover older than a day, across all spaces, and frees their quota; `app:drive:maintain --dryRun` with the new image
lists them first (`would sweep abandoned pending blob <id> (<bytes> bytes) of space <id>` and a total line). Nothing a
file shows is touched: a file's blob always has a version.

## Environment of the service

| Variable | Required | Meaning |
|---|---|---|
| `APP_ENV`, `APP_DEBUG` | no (`prod`, `0`) | Symfony environment; `prod` everywhere, dev included (below) |
| `APP_SECRET` | yes | Symfony's secret (never used for tokens) |
| `PLATFORM_DB_DEFAULT_HOST`, `_PORT`, `_DATABASE`, `_USER`, `_PASSWORD` | yes | the service's own database, through the transaction pooler where one exists |
| `PLATFORM_DB_DEFAULT_DIRECT_HOST`, `PLATFORM_DB_DEFAULT_DIRECT_PORT` | yes (Core checks it at boot on PostgreSQL) | the direct (non-pooled) host; the schema job runs there in production. Without a pooler: the same host as above |
| `PLATFORM_DB_DEFAULT_SERVER_VERSION` | no (`18.0`) | the PostgreSQL server version |
| `PLATFORM_DB_DRIVE_CONTROL_USER`, `_PASSWORD` | yes (workers, maintenance loop, schema job; from 2.0.0; in multi-tenant mode every role, the web pods included: they read the breakers and confirm tenant identities there) | the role of the queue's control store (Job queue › Control store role): a secret of its own, a role the application role is not; only a stage of `controlStore.sharedCredentialsStages` runs without it |
| `PLATFORM_DB_DRIVE_CONTROL_HOST`, `_PORT`, `_DATABASE` | no | another server or database for the control store; default the direct host and database of `PLATFORM_DB_DEFAULT_*` |
| `APP_DRIVE_QUEUE_CONSUMER_ID`, `APP_DRIVE_QUEUE_PHASE_FD`, `APP_DRIVE_QUEUE_SCRATCH_DIR` | never set by hand | set by `app:drive:queue:supervise` for its child (consumer id, phase pipe, scratch directory) |
| `PLATFORM_STORAGE_CLOUDDRIVE_{URL,REGION,BUCKET,ACCESS_KEY_ID,SECRET_ACCESS_KEY}` | yes | the drive bucket; only this service holds its keys |
| `CLOUDDRIVE_SERVER_API_KEYS` | yes | comma list `<hostId>:<NORMAL\|READ_ONLY\|TRANSFER>:<sha256 hex>` of the hosts' API keys (below; a host sends its key as `CLOUDDRIVE_SERVER_API_KEY`; `TRANSFER` reaches only the working-copy byte routes, docs/api.md 1.2) |
| `CLOUDDRIVE_SERVER_TENANTS_FILE` | no | path of the tenant file: set, the service runs multi-tenant (Tenants, below) and refuses `PLATFORM_DB_DEFAULT_*`, `CLOUDDRIVE_SERVER_API_KEYS`, `CLOUDDRIVE_CONTEXT_PUBLIC_KEYS` and `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS`: the "yes" of those rows holds for single-tenant mode only |
| `CLOUDDRIVE_CONTEXT_PUBLIC_KEYS` | yes | comma list `<hostId>:<kid>:<public key>` (below; a host signs with `CLOUDDRIVE_CONTEXT_PRIVATE_KEY`) |
| `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` | yes | HMAC key of delivery, upload and working-copy tokens: at least 32 bytes, raw or base64 (32 random bytes base64 recommended); no fallback (missing = every token refused). A comma list during a rotation (below): the first entry signs, every entry verifies |
| `APP_RELEASE` | no (`dev`) | the release every answer names in `X-App-Release`; the image sets it from its build argument `APP_RELEASE` |
| `CLOUDDRIVE_SERVER_CLAMD_URL` | yes | `tcp://clamd.<ns>.svc.cluster.local:3310` or `unix:///…`; unset = every scan FAILED |
| `CLOUDDRIVE_SERVER_TRUSTED_PROXIES` | yes | CIDRs of the in-cluster callers whose `X-Forwarded-For` is taken (the host's nginx and PHP pods, the transfer proxy, the ingress pods in front of the host); the service records the first address outside them |
| `PLATFORM_LOGGING_WORKSPACE` | recommended | the workspace code or `prod` in Core's issues log |

No setting is read from the environment. The reference kernel's config (`app/config/app/`, a deployment mounts its own
files of the same paths, or a stage file `app/config/app/@stages/<APP_STAGE>/…`) holds them:

| Setting | Default | Meaning |
|---|---|---|
| `Base.Database.scopes.DEFAULT.driver` | `pdo_pgsql` | PostgreSQL only |
| `Common.ObjectStorage.stores.clouddrive` `driver`, `pathStyle`, `httpVersion` | `s3`, `false`, `1.1` | `httpVersion` `1.1` where the store's HTTP/2 misbehaves (the search's stored-text reads take `search.passageReadHttpVersion` instead, from 3.19.0: `"1.1"` unless set to `"store"`) |
| `Common.ObjectStorage.stores.clouddrive.prefix` | none | key prefix of every object, e.g. the workspace name (development: one bucket for all workspaces). Every read, write, sweep and listing stays below it (Core's store adapter; `MaintenanceAndReconcileTest::testStorePrefixConfinesObjectsAndSweeps`). Single-tenant only: a tenant's bucket takes the tenant's own `storage/prefix` (Tenants › Secrets layout) |
| `CloudDrive.Server.settings.malwareScanner` | `clamd` | `none` releases unscanned: local tests only |
| `CloudDrive.Server.settings.clamd` `maxFileSize`, `maxScanSize`, `streamMaxLength` | null | mirror clamd.conf; null = the largest file the drive accepts (Malware scan, below); a value set caps the scan lower |
| `CloudDrive.Server.settings.clamd` `maxScanTimeSeconds`, `timeoutSeconds` | null (600), null | clamd.conf MaxScanTime in seconds; the wait for clamd is at least `maxScanTimeSeconds` + 60 |
| `CloudDrive.Server.settings.asyncIngest` | `true` | `false` ingests in the request |
| `CloudDrive.Server.settings.asyncTransfer` | `false` | `true` runs H2 as a job (`isQueued`) |
| `CloudDrive.Server.settings.archives.maxFiles`, `.maxTotalBytes` | 5000, 10 GiB | the limits of the ZIP downloads (E5, K18; Limits below); a larger selection answers 400 `ARCHIVE_LIMIT_EXCEEDED` |
| `Common.Issues.target`, `.serviceName` | `stderr`, `clouddrive-server` | Core's issues log (Monolog channel `issues`) |

The stages `test` and `test-async-ingest` of the reference kernel (`app/config/app/@stages/`) belong to the suites
(ingest in the request, no scanner, a filesystem store); the image leaves them out (`.dockerignore`).

The service reads the process environment whatever php.ini's `variables_order` says (`CloudDriveServerEnvironment`
copies it into `$_ENV`). Never print a pod's environment; check one variable with `[ -n "$VAR" ] && echo set`.

**Rotating the token signing key.** 1. Set `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS=<new>,<old>` and roll out (web and workers): new
tokens are signed with the new secret, tokens in flight still verify with the old one. 2. Run `app:drive:queue:resign` (the queue key
is derived from the same list: rows of the old key are signed with the new one; Job queue). 3. After the longest token
lifetime (`uploadUrlLifetimeSeconds`, default 1 h; `transfer.tokenLifetimeSeconds` for restore grants) set
`<new>` alone and roll out. Each entry is raw or base64 with at least 32 bytes; a raw secret holds no comma. A token
carries no key id: verifying tries each listed secret (all of them, in constant time per entry).

## Keys and credentials (formats)

| Item | Format | Who holds it |
|---|---|---|
| `hostId` | `[a-z0-9][a-z0-9._-]{0,63}`, e.g. `example` (development and production may use the same id: the deployments are separate services) | both |
| Credential | 32 random bytes, base64url without padding: 43 characters `[A-Za-z0-9_-]` (the service accepts 16–512 non-space characters) | host (PHP, its nginx), transfer proxy |
| Credential hash | lowercase hex SHA-256 of the credential's exact bytes, **no trailing newline** (`printf %s "$c" \| sha256sum`) | service, in `CLOUDDRIVE_SERVER_API_KEYS` |
| `kid` | `[A-Za-z0-9._-]{1,64}`, e.g. `example-prod-2026-12` | both |
| Ed25519 public key | the raw 32-byte key in standard base64 (RFC 4648 §4, 44 characters ending in `=`) | service, in `CLOUDDRIVE_CONTEXT_PUBLIC_KEYS` |
| Ed25519 private key | the raw 32-byte **seed** in standard base64 (44 characters), the same encoding as the public key; libsodium: `sodium_crypto_sign_seed_keypair($seed)` gives the pair, `sodium_crypto_sign_publickey()` the public key. Not the 64-byte libsodium secret key, not PEM | host only |

Why raw base64 and not PEM: both sides use libsodium (`ext-sodium`, required by both packages), which takes raw keys;
PEM would need an ASN.1 wrapper on each side for nothing. One encoding for both halves of the pair, one length check.

Rotation: every entry of a list is valid at the same time and without a time limit. Several NORMAL credentials of
one host may stay valid permanently (one per caller: the host's PHP and nginx, the transfer proxy), and two `kid`s of
one host during a key change. Remove an entry to withdraw it.

## Environment of the client (the host application)

| Variable | Meaning |
|---|---|
| `CLOUDDRIVE_SERVER_URL` | the service's internal address, e.g. `http://clouddrive-server.<namespace>.svc.cluster.local:8080` |
| `CLOUDDRIVE_SERVER_API_KEY` | the host's credential (plaintext); the host's nginx reads the same variable for its `internal` location |
| `CLOUDDRIVE_CONTEXT_KEY_ID` | the `kid` |
| `CLOUDDRIVE_CONTEXT_PRIVATE_KEY` | the Ed25519 seed, base64 |
| `CLOUDDRIVE_RUNNER_URL` | optional: the service's address as the sandbox runner reaches it (default the service URL) |
| `CLOUDDRIVE_SERVER_CLIENT_CERT_FILE`, `CLOUDDRIVE_SERVER_CLIENT_KEY_FILE` | optional: PEM files of a client certificate for a gateway in front of the service |

The `hostId` (`CloudDrive.settings.service.hostId`), `CloudDrive.settings.content.deliveryMode` (`stream` or
`x-accel`) and `accelInternalPrefix` are settings of the host's config, never read from the environment.
`transfer.contentUrlPrefix` (the host's own content URL) stays committed application config, no variable.

## Roles of the image

| Role | Command | Notes |
|---|---|---|
| web, container `php` | `php-fpm` (entrypoint argument) | FPM in the foreground; the container dies when FPM dies |
| web, container `nginx` | `nginx` | FastCGI to `127.0.0.1:9000` in the same pod; port 8080 |
| web, one container (local) | `web` (default) | both; the container exits as soon as either exits |
| workers, loop | `php app/bin/console …` | `config/system/workers.yaml` |
| schema job | `php app/bin/console app:drive:schema:apply` | before the deployments switch, with the new image (Rollout / Upgrade) |

Probes: `GET /healthz` (liveness) and `GET /readyz` (readiness, the database answers) on 8080, answered by PHP through
nginx (`fastcgi_pass 127.0.0.1:9000`) as `application/json` `{"status":"ok","service":"clouddrive-server"}` (503 with
`"unavailable"`), so a pod whose FPM is gone fails both and a file served by nginx never passes. `docker/probe-check.sh`
proves it in the image build (and against a mounted checkout: `docker run … -v <checkout>:/srv/clouddrive:ro …
docker/probe-check.sh`). The image resolves the dependencies on its own PHP 8.3; `composer.json` pins no platform. Only a ClusterIP service, **no ingress** (bytes always
pass the host's backend); every route but the probes takes a host's credential. The consumer pods have no HTTP probe;
their readiness probe is `app:drive:queue:check-control-store` (Job queue › Control store alerts).

**Rollout without cut transfers.** The image's `STOPSIGNAL` is `SIGQUIT`, the graceful stop of both FPM and nginx:
neither takes new requests, both let running ones finish (a download streams through PHP, `fastcgi_buffering off`),
FPM up to `process_control_timeout = 120s` (`docker/php-fpm.conf`), nginx up to `worker_shutdown_timeout 120s`
(`docker/nginx.conf`); Messenger workers finish their message on it. The deployment adds:

```yaml
spec:
  terminationGracePeriodSeconds: 150      # above the 120 s of FPM and nginx plus the preStop sleep
  containers:
    - name: nginx
      lifecycle:
        preStop: { exec: { command: ["sleep", "10"] } }   # the endpoint leaves the service before nginx stops taking requests
    - name: php
      lifecycle:
        preStop: { exec: { command: ["sleep", "10"] } }   # FPM stays until nginx has drained
```

A transfer longer than the grace period is cut; the host's outbox and the clients' resumable uploads take it up again.
The local `web` role passes a stop on as `QUIT` to both processes.

Writable paths: `app/var` (Symfony cache and Doctrine proxies; `APP_CACHE_DIR` / `APP_LOG_DIR` move them) and the temp
directory (`/tmp`, or `TMPDIR`): ingest scratch, nginx's request body buffers (up to 64 MiB per part), LibreOffice's
profile and files (`drive_render`: set `TMPDIR` to its `scratchDir`). Nothing else is written, so the pods can run
with a read-only root file system (by the code; not yet run that way). nginx writes its pid and temp files below
`/tmp`; php-fpm writes no pid file.

## Development workspace (synced checkout)

- `APP_ENV=prod`, `APP_DEBUG=0`, as in the image: the same configuration as production, no debug bundles (the kernel
  has none). The package's `docker/php.ini` sets `opcache.validate_timestamps=0`, so neither the container cache nor
  opcache follows an rsync: **restart the service's Deployment and its workers after a sync** (the `emptyDir` on
  `app/var` empties with the pod). A `cache:clear` alone would leave opcache stale.
- `docker/php.ini` keeps errors away from clients: `display_errors`, `display_startup_errors` and `html_errors` Off,
  `log_errors` On, `error_log = /proc/self/fd/2` (the container log). A fatal error answers 500 with an empty body,
  without a path or HTML (`DockerPhpIniTest`). A synced workspace that keeps its own php.ini needs the same lines.
- The Doctrine models are committed in the package (`src/Domain/CloudDrive/Repo/DB/Server/**/DB*Model.php`, guarded by
  `ShippedDoctrineModelsTest`); the checkout needs no generation step. The image regenerates them at build.
- Data: a new deployment starts with an empty database. A host that ran the drive inside its application (client
  0.9) moves its drive into the service with the import below (Import of a 0.9 drive: `app:drive:import-0.9`,
  `app:drive:import-objects`), into a database the service's schema job has set up; client README › "Upgrade from
  0.9" is the host's side.

## Database

- Names: e.g. `drive_prod`, `drive_dev_<workspace>`; own role, owner of its database,
  `CONNECT` revoked from PUBLIC.
- Version: **PostgreSQL 15 or later, built with ICU.** The unique index on a folder's names (`DriveNodes`:
  `driveSpaceId`, `parentNodeId`, `nameSlot`) is `NULLS NOT DISTINCT` (PostgreSQL 15), every text column uses the ICU
  nondeterministic collation `ddd_ci_ai`, and the feed reads `xid8` transaction ids (`pg_current_snapshot()`).
  Tested on PostgreSQL 18.
- The feed epoch reads `pg_control_system()`, `pg_current_wal_insert_lsn()` and `pg_walfile_name(pg_lsn)`: PUBLIC may
  execute all three in a stock PostgreSQL (proved for a non-superuser owner on PostgreSQL 18). A provider that revoked
  them makes every feed call fail with an error naming `GRANT EXECUTE ON FUNCTION … TO <role>`; the service never
  answers an epoch without the timeline. Run the service against the primary (the WAL functions fail on a standby).
- After a failover or a point-in-time recovery the timeline in the epoch changes: every host's feed answers 409
  `CURSOR_FROM_OTHER_EPOCH` once and the host starts over (`app:clouddrive:feed:reset-cursor --to-start` where its
  consumer halts).
- `app:drive:schema:apply` (idempotent; `--dryRun` prints and keeps nothing: the ensure statements and the diff run
  in one transaction that is rolled back, so it works on an empty database too): the extensions `pg_trgm` and `unaccent` (both trusted:
  the database owner creates them, **no superuser**; a pre-created extension is left alone), the ICU collation
  `ddd_ci_ai` and the service's own `drive_natural` (`und-u-ks-level1-kn-true`, deterministic: the natural name order of
  the lists, no column, no backfill; **run the apply with the new image before its deployments switch** (Rollout /
  Upgrade): from the
  release with list orders on, every list query uses `COLLATE "drive_natural"` and answers 500 until it exists), the `ddd_*` functions and text search configurations, the entity tables by Core's schema diff (adds and
  changes only; a drop needs `--allowDestructive`), the Messenger table `messenger_messages`. No `vector`, `postgis`,
  `vectorscale`, `pg_stat_statements` (Core's full list; the drive needs none). Proved on PostgreSQL 18 as a
  non-superuser owner of a fresh `template0` database, through PgBouncer. Run as a superuser, Core's diff apply also
  installs the rest of its extension list (each in a savepoint, skipped for a non-superuser): run it as the owner.
  Tables left out by `excludedTables` (`app/config/app/Base/Repo/database.php`, `ExcludedTablesTest`): the three
  `DriveExternal*` mirror tables, the client's host tables (`DriveOutboxEntries`, `DriveFeedConsumerCursors`) and the
  Core tables the service does not use (`Accounts`, `Roles`, `LoginTokens`, `Crons`, `CronExecutions`, `Issues`,
  `IssueGroups`, `IssuesJobStates`, `EncryptionScopes`, `EncryptionScopePasswords`, `CacheScopeInvalidations`). Kept:
  the drive tables, `messenger_messages` and `Worker*` (worker monitoring, off by default). A space's owner is the
  opaque `ownerPrincipalKey`; a database created with client 0.9 still holds the always-NULL column
  `DriveSpaces.accountId` and its foreign key to `Accounts`: the diff drops them only with `--allowDestructive`. A
  table that is left out is ignored by
  the diff, never dropped: a database created before stays as it is until someone drops those tables by hand.
- Tables of 0.2.0: `DriveArchives` (prepared ZIP downloads, E5 / K18; expired rows deleted by `app:drive:maintain`)
  and the index `DriveNodes (driveSpaceId, createdByPrincipalKey)` (C18, the `uploadedBy` filter), both additive.
- Columns of 0.3.0: `DriveFileVersions.trashedAt`, `DriveFileVersions.trashedByPrincipalKey` (nullable) and
  the index `DriveFileVersions (driveSpaceId, trashedAt)` (versions in the trash on their own, D6–D9), additive:
  `app:drive:schema:apply --dryRun` with the new image shows exactly these, then apply, then switch the deployments.
- Columns of 0.4.0: `DriveBlobs.imageWidth`, `imageHeight`, `aiImageKind` and the same three on
  `DriveNodes` (nullable, no index; picture facts, `docs/api.md` 4.10), additive. Rows written before stay null; nothing
  backfills them.
- 0.5.0: no schema change. Whether a released blob was scanned is read from `DriveBlobs.scanLimitBytes` (the limit of
  the scanner that checked it; null = no scan recorded: released without a scan in a system folder without `scan`,
  an EXTERNAL space's blob released by K11 with `isScanned` false (3.18.0), or a blob that proves none, e.g. of 0.4.0 in `work/`; `docs/api.md` 4.13). Only blobs with the record are reused by
  their SHA-256. A host scanner that reports no limit records nothing, so its blobs are never reused and a move out of
  a system folder scans them again: report the limit (`DriveScanResult::$scanLimitBytes`, `DriveSizeLimitedMalwareScanner`).
  The apply drops the withdrawn development column `DriveBlobs.isScanSkipped` where a 0.5.0 build before the release
  created it (only where `information_schema.columns` lists it, under a 5 s `lock_timeout`).
- Index of 0.5.1: `DriveBlobs (state, scanLimitBytes, id)` (`DriveBlobs_idx_sta_sca_id`), additive; it serves the
  maintenance's pass over RELEASED blobs without a scan record, oldest first, 200 per run
  (`DriveMaintenanceService::scanReleasedBlobsWithoutScanRecord()`). A composite index: the framework declares no partial
  index on both databases. The code does not need it (the pass reads the table without it, slower). DDL:
  `app:entity:show-sql DriveBlob`; created by `app:drive:schema:apply`, before or after the switch of the deployments.
  The apply builds it with a plain `CREATE INDEX` (the large-table guard does not stop an index on PostgreSQL), which
  blocks writes to `DriveBlobs` (uploads, ingest releases) while it builds: on a large table run the apply at a quiet
  time, or build the index first by hand with `CREATE INDEX CONCURRENTLY` under the same name and columns (the DDL of
  `app:entity:show-sql DriveBlob`); `--dryRun` then lists no change for `DriveBlobs`.
- Run as the database owner; in production on the direct host before the rollout, in a development workspace in the web pod as www-data.

## Pooler (PgBouncer, transaction mode)

The service keeps no session state, so it runs through a transaction pooler as in production:

- no session `SET` (only `SET LOCAL` and `SET TRANSACTION` inside a transaction: Core's timeouts and isolation). The
  control store's connection runs every statement in a transaction that sets its `search_path` and
  `statement_timeout` with `set_config(…, true)` (`DriveControlStoreConnection`): a session setting would stay on the
  pooler's server connection and reach the application's connections of the same pool (its `search_path`
  `pg_catalog, pg_temp` hid every table of the application);
- locks: only `pg_advisory_xact_lock` (released at commit); no session advisory lock, no `LISTEN`;
- Messenger: Doctrine transport with `use_notify: false` (polling), `SELECT … FOR UPDATE SKIP LOCKED` in a transaction;
- prepared statements: the suite passes with PgBouncer's `max_prepared_statements` 200 and 0.

Proved by running the whole integration suite through PgBouncer 1.24.1 in transaction mode:
`tests/Integration/docker-compose.yml`, profile `pooler`, port 5437; `PoolerSafeTransportTest` checks send/get/ack,
no advisory lock after a transaction and no `LISTEN`;
`QueueControlTest::testTheControlConnectionLeavesNoSessionStateForTheApplicationsConnectionsOfThePool` checks that the
application's connections keep their `search_path` and `statement_timeout` after control operations. The test roles of
`ControlStoreTrustBoundaryTest` log in through the pooler too (listed in `tests/Integration/pgbouncer/userlist.txt`). Core requires `PLATFORM_DB_DEFAULT_DIRECT_HOST` at boot (its named
locks take a non-pooled connection); the service takes no named lock.

## Workers

The list is `config/system/workers.yaml` (Core's schema; the kernel points Core at it with
`app/config/app/Common/Workers.php` `definitionFile`, absolute, so `app:workers:check` finds it in the image under
`/srv/clouddrive/config/system/workers.yaml`; the setting `Common.Workers.definitionFile` names another): `drive_ingest` (2), `drive_ingest_bulk` (1),
`drive_render` (1), `drive_transfer` (1), `drive_derive` (1), `drive_index` (1) (Content index), loop `drive-maintain` (900 s). Consumer command (from 2.0.0, Job queue › Supervisor):
`php app/bin/console app:drive:queue:supervise <transport> --limit=<limit> --timeLimit=3600
--memoryLimit=<memoryLimit>` (`drive_render` also `--scratchRoot=<scratchDir>`); it runs `messenger:consume
<transport> --no-debug` as its child. Fixed replicas (no queue-length scaler for a Doctrine transport). `drive_ingest_bulk`
has no routing line: a bulk ingest is stamped to it at dispatch. Failed messages land in `drive_failed`, and so does a
job that took its worker down more than `jobs.maxDeliveries` times (Poison messages). The `drive_render` container
needs `SETUID` / `SETGID` for the converter uid (Converter isolation).

## Previews

Released pictures (JPEG, PNG, GIF, WebP, HEIC, SVG) and, from 3.6.0, PDFs (page 1) get WebP previews (`docs/api.md` 4.15): THUMBNAIL 320, TILE 960,
PREVIEW 2048 px on the long edge (`derivatives.kinds`), made once per content in a job of `drive_render`
(`DriveDeriveBlobMessage`) right after the release; the objects lie next to the blob
(`<blob key>.derivative.<kind>.webp`), the rows in the table `DriveBlobDerivatives`.

- **Schema:** the table comes with `app:drive:schema:apply` (additive). Code before schema: without the table nothing
  is requested, listed or served, uploads work as before; the next maintenance after the schema step backfills.
- **Workers:** no new consumer. The `drive_render` consumer makes the previews beside the Office renditions (decoding
  through Core's pinned `RasterImageDecoder`; an SVG through `SvgRasterizer`, which needs `rsvg-convert` and `prlimit`
  in the image, else SVG previews are NOT_APPLICABLE). A job reads the picture into the consumer's scratch
  (`--scratchRoot`), decodes it once (a JPEG of 4096 px or more shrunk on load, › Decode below) and needs at most about 200–400 MB for a
  50-megapixel picture
  (`memoryLimit` 1024M of the shipped list is enough). Without a `drive_render` consumer the jobs wait in the queue.
- **PDFs (3.6.0):** the job reads the whole PDF into the consumer's scratch (reserved like a picture) and draws page 1
  only with `pdftoppm -f 1 -l 1 -png -singlefile -scale-to 2048` (poppler-utils, in the image since the content
  index) as an `IsolatedProcess` (argument array, stripped environment, `prlimit --as` 2 GiB where installed); in
  multi-tenant mode in a bubblewrap sandbox of its own (no sandbox: `NOT_APPLICABLE` `RENDERER_UNAVAILABLE`, as
  without pdftoppm). Never ImageMagick or Ghostscript. The drawn PNG is read by `RasterImageDecoder` (PNG only, at most
  2049 px on either edge). The render is capped, not the file: page 1, the edge, `pdfRenderTimeoutSeconds` (60);
  a PDF that is encrypted, damaged or not drawn in time is FAILED `PDF_UNRENDERABLE`. **CPU:** one render per PDF,
  typically 0.1–2 s of one core for an office page, up to the timeout for a heavy page (large scans, vector maps);
  the backfill's rate (`backfill.ratePerMinute`) bounds what existing PDFs cost after the upgrade. A PDF larger than
  `maxPdfSourceBytes` (512 MiB, at most `ingest.localScratchBytes`) is skipped: no rows, no job, no preview fields;
  raising the limit lets the backfill pick it up.
- **Office documents (3.8.0):** where Office renditions are on for the tenant (`officeRenditions.enabled`, off by
  default; the image carries LibreOffice and runs it in the converter sandbox, › Converter isolation), a released
  docx, xlsx, pptx, odt, ods or odp gets the same three kinds from page 1 of its PDF rendition. The job makes the
  rendition at upload (`<blob key>.rendition.pdf`, the object a reader's rendition uses: an existing one is reused, a
  document is never converted twice) under the rendition's own caps: `officeRenditions.maxSourceBytes` (larger: no
  rows, no job), `maxPages`, `timeoutSeconds`, then page 1 goes the PDF way above. Its rows have less priority and its
  job waits `derivatives.office.queueDelaySeconds` (60) in the queue, so the pictures and PDFs of the same upload go
  first. A document the converter refused (now or before: its failure marker) is FAILED `OFFICE_UNCONVERTIBLE` and
  never converted again; renditions switched off while a job waits is NOT_APPLICABLE `OFFICE_RENDITIONS_OFF`, asked
  again by the backfill once they are on. Without renditions nothing changes: no rows, no preview fields. The legacy
  binary formats (doc, xls, ppt) have no rendition and no picture. `derivatives.office.enabled` (default true; a
  tenant can only switch it off) keeps renditions on demand only. **CPU:** a conversion costs one LibreOffice start,
  typically 2–10 s of one core and up to `officeRenditions.timeoutSeconds` (120) for a large deck or sheet, in the
  `drive_render` consumer; the backfill of a tenant with many Office files is the main cost: run it with `--dryRun`
  first and in steps (`--limit`).
- **Text excerpts (3.8.0):** a released text, code, CSV, Markdown, JSON or YAML file (a passive `text/*` type or
  one the drive serves as text; never HTML, XML or JavaScript) gets an EXCERPT in the same job: its first lines as
  plain text (`derivatives.excerpt.maxLines` 8, `maxCharacters` 600), read from the first 16 KiB of the blob (a ranged
  read; independent of the content index, whose stored text exists only where it is on), UTF-8 else Windows-1252,
  tabs as spaces, every control, text-direction and invisible character written as `<U+XXXX>`. It lives in the row
  (`placeholder`, no object, no schema step) and reaches list items and cards as `previewExcerpt`; a file without a
  printable line is NOT_APPLICABLE `NO_TEXT`. Cheap: one small read per file.
- **Backfill command:** `app:drive:derivatives:backfill [--family=PICTURE,PDF,TEXT,OFFICE] [--limit=1000] [--dryRun]`
  requests the previews of released files without them now, newest first, Office documents last (only where
  renditions are on; else the line `OFFICE skipped: …` naming the tenant switch that is off,
  `DriveBlobDerivativesService::findOfficeBackfillSkippedReason()`: only `officeRenditions.enabled` and
  `derivatives.office.enabled` count, the converter sandbox is checked where the job runs, so the command may run in
  any pod); `--dryRun` counts per family and lists blob ids, writes nothing. Multi-tenant: `--tenant=<id>` or `--all-tenants`. The `drive_render` consumers make them.
- **Backfill:** `app:drive:maintain` (every 900 s) requests previews for released pictures, PDFs, text files and (with
  renditions on) Office documents without them, at most
  `derivatives.backfill.ratePerMinute` × 15 blobs per run (default 20/min = 300 per run, newest first; 0 = off), sends
  jobs again that waited longer than `pendingResendSeconds` (FAILED `ATTEMPTS_EXHAUSTED` after `maxAttempts`), and
  deletes the previews of blobs that are gone or no longer released. FAILED previews (file-caused: `SOURCE_TOO_LARGE`,
  `TOO_MANY_PIXELS`, `UNDECODABLE`, `SVG_REFUSED`, `PDF_UNRENDERABLE`, `RENDER_PROCESS_DIED`, `OFFICE_UNCONVERTIBLE`)
  are never tried again.
- **Retry after an outage:** a preview FAILED `ATTEMPTS_EXHAUSTED` (its jobs ended without a result: the store,
  the worker or the queue failed, not the file) is made again by `app:drive:maintain` once it failed longer than
  `heal.retryPauseHours` (6) ago: back to PENDING with attempts 0, at backfill priority, its job sent in the same run,
  at most 500 rows per run; `failureDetail` counts the retries (`maintenance retry 2`, kept beside a later
  `… jobs ended without a result (maintenance retry 2)` and the process deaths). After `heal.maxRetries` (3) retries it
  is final: FAILED `RETRIES_EXHAUSTED`, never retried again (`app:drive:derivatives:retry-failed
  --reason=RETRIES_EXHAUSTED` after a fix). The maintenance line names `retried after an outage` and `final after their
  retries`. File-caused reasons stay final as before; `heal.maxRetries` 0 makes every `ATTEMPTS_EXHAUSTED` final at
  once (settings: Content index › Self-healing).
- **Settings** (`CloudDrive.Server.settings.derivatives`): `enabled` (true), `kinds`, `maxSourceBytes` (64 MiB,
  pictures), `maxPdfSourceBytes` (512 MiB, PDFs; never more than `ingest.localScratchBytes`),
  `pdfRenderTimeoutSeconds` (60), `maxSourcePixels` (50 M), `maxJpegSourcePixels` (200 M, 3.7.1), `urlWindowSeconds` (3600: the most a browser keeps a preview), `backfill.ratePerMinute`,
  `pendingResendSeconds`, `maxAttempts`, `maxProcessDeaths` (2, 3.7.1; at most `queue.maxDeathsPerJob` − 1),
  `office.enabled` (true; per tenant switch-off only), `office.queueDelaySeconds` (60, 0–3600), `excerpt.maxLines`
  (8, at most 40), `excerpt.maxCharacters` (600, at most 4000).
- **Decode (3.7.1):** the picture's size is read from its header first (`RasterImageDecoder::probe()`, nothing
  decoded) and refused above its cap (FAILED `TOO_MANY_PIXELS`: a pixel bomb never reaches the decoder). A
  JPEG at least twice the PREVIEW edge (4096 px) is decoded shrunk on load (`jpeg:size` of its own aspect at the
  PREVIEW edge: libjpeg decodes at 1/2, 1/4 or 1/8) and has its own cap, `maxJpegSourcePixels` (200 M: 50 MP phone
  modes of 8160 × 6144, 61 MP cameras and 200 MP phone modes get previews); every other picture, and a smaller JPEG
  (decoded whole), keeps `maxSourcePixels` (50 M). No side may exceed 16384 px (the decoder's limit). Measured in the
  image: a 200 MP baseline JPEG peaks at about 280 MB, a progressive one (libjpeg keeps its coefficients whole) at
  about 730 MB, within the `drive_render` memory limit. The decoded picture is scaled
  once to the PREVIEW edge and every kind is cut from that. Before 3.7.1 the hint was a 4096 px square: ImageMagick 6
  (the image's) turned it into a scale of 0 for every JPEG with an edge below 4096 and libjpeg answered with a 2×
  **upscale** (a 12-megapixel phone photo decoded as 48 megapixels), and decoded 24–48 megapixel photos whole.
- **CPU and ImageMagick's time:** ImageMagick runs with **no time limit** and one thread. On ImageMagick 6 (the
  image's) an exceeded time limit does not throw: it ends the **whole process** (`php: time limit exceeded 'Operation
  canceled' @ fatal/cache.c/GetImagePixelCache`, exit code 1), and its clock is process-wide. Up to 3.7.1 Core's
  `RasterImageDecoder` set 30 s (the job restarted that clock before each step) and the image's policy 60 s; from
  mgamadeus/ddd 4.7.0 the decoder sets none and lifts a finite one (`MAGICK_TIME_LIMIT`, another library), and the
  image's policy carries no `time` resource. A picture's time is bounded by the queue supervisor's HANDLE deadline
  (`queue.handleDeadlineSeconds` `drive_render` 300 s on the wall clock: the child is killed, its rows count one
  process death, › Poison pictures; Job queue) and, for CPU, by the job's PHP time limit (`DriveDeriveBlobHandler`:
  `set_time_limit(180)`; on Linux PHP counts the process's CPU time, ImageMagick's included, and ends a call that does
  not return with exit code 124, cause `PHP_FATAL`). Still request at least **500m** for `drive_render` (Resources): a CPU-starved consumer (a 20m request
  on a busy node) is slow on every picture. A death with the cause `DECODER_TIME_LIMIT` (Job queue › Death log) means
  an older image or a policy of your own with a `time` resource.
- **Poison pictures:** each death of a render process is counted on the picture's rows (`failureDetail`
  `process deaths: <n>` of a PENDING or RUNNING row; no schema step), once, whichever path finds it: a RUNNING row
  older than 30 minutes (`RUNNING_STALE_SECONDS`, far above any handle deadline, so a row a live job holds is never
  touched) lost its process. A job of the picture (the dead job's redelivery, or any later one) takes such rows over
  (one attempt more) and tries again; the maintenance turns them back to PENDING. At `maxProcessDeaths` deaths (2)
  they are FAILED `RENDER_PROCESS_DIED` instead and never tried again. A store error (back to PENDING) is no death, so
  it never brings a picture closer to FAILED. A row whose process died waits `PROCESS_DEATH_RESEND_SECONDS` (2 h)
  before the maintenance sends a new job: the dead job's own queue row comes back first (`redeliver_timeout` 3600 s,
  then behind fresh rows for at most 3600 s), and a second death of that job never counts again for the tenant's
  quarantine (a new job's would); only when that row was lost does a new job go out. The maintenance sends PENDING
  rows with fewer attempts first. A row of an older release counts its deaths from 0.
- **Upgrade to 3.7.1 and pictures that died before:** rows left RUNNING by deaths before 3.7.1 count their first death
  under 3.7.1 and are tried again with the fixed decode. Pictures that ended FAILED `ATTEMPTS_EXHAUSTED` before (after
  `maxAttempts` jobs), and rows marked FAILED by hand, stay FAILED: after every `drive_render` consumer runs 3.7.1,
  retry them once per tenant, `app:drive:derivatives:retry-failed --tenant=<id> --reason=ATTEMPTS_EXHAUSTED` (add the
  code an operator set by hand, e.g. `--reason=UNDECODABLE`; `--dryRun` first). Pictures refused `TOO_MANY_PIXELS`
  that are JPEGs within `maxJpegSourcePixels` come back the same way (`--reason=TOO_MANY_PIXELS`; one that is still
  too large is refused again at once, from its header).
- **Find and retry poison items:** `app:drive:derivatives:retry-failed --reason=RENDER_PROCESS_DIED --dryRun` lists
  them per reason with their blob ids (multi-tenant: `--tenant=<id>`); the death log lines name the blob too
  (`job DriveDeriveBlobMessage driveBlobId=<id>`). After a fix (more CPU, a newer image) the same command without
  `--dryRun` puts them back to PENDING (attempts 0, failure and death marks cleared) and the next `app:drive:maintain`
  sends their jobs. `--reason` takes several codes (repeated or comma separated: `RENDER_PROCESS_DIED,ATTEMPTS_EXHAUSTED,UNDECODABLE`),
  also a code an operator set by hand; `--blob=<id>` (several) narrows it to blobs. Other FAILED rows stay FAILED.
- **Office documents a failure marker blocks:** a document whose conversion failed once keeps its failure marker
  (`<blob key>.rendition.failed`) and its previews end FAILED `OFFICE_UNCONVERTIBLE` ("the PDF rendition failed
  before"): it is never converted again, also when the failure came from an older or broken setup (a converter fixed
  since, a missing font, a single-tenant setup before the move). `app:drive:renditions:retry-failed --dryRun` lists
  those blobs by the marker's reason (`NO_MARKER` for a row without one); the same without `--dryRun` deletes each
  marker, puts the blob's FAILED `OFFICE_UNCONVERTIBLE` previews back to PENDING (attempts 0) and sends its
  `drive_render` job (after `derivatives.office.queueDelaySeconds`). The blobs come from those FAILED rows (the markers
  are objects next to each blob, not listed), oldest blob id first, at most `--limit` (500) per run; `--blob=<id>`
  names them instead; `--reason=CONVERSION[,TIMEOUT,…]` keeps those whose marker has one of the codes (CONVERSION,
  TIMEOUT, TOO_LARGE, NOT_A_DOCUMENT; default: all). A document the converter still refuses ends FAILED again with a
  new marker. Multi-tenant: `--tenant=<id>` or `--all-tenants`.
- **READ_ONLY credential:** never requests or makes previews; existing ones are served.
- **Find the state:** `app:db:read "SELECT state, \"failureReasonCode\", count(*) FROM \"DriveBlobDerivatives\" GROUP BY 1, 2"`.

## Converter isolation

LibreOffice (the Office renditions, `drive_render`) opens foreign files; an exploit inside it must not reach the
worker. The image runs it through the runner `/usr/local/libexec/clouddrive/clouddrive-converter-run`
(`docker/converter-runner`, `DriveConverterIsolationService`):

- **Converter uid** (`clouddrive-converter`, uid and gid 10001; build args `CONVERTER_UID` / `CONVERTER_GID`): the
  runner holds `cap_setuid,cap_setgid` as file capabilities, permitted only, executable by `www-data` alone; it raises
  them for the switch to that one identity (compiled in, never an argument), then drops every capability before the
  converter starts. The converter cannot read the worker's `/proc/<pid>/environ` (database and storage credentials),
  trace or signal the worker, or read its files that are not world-readable. The job directory (below the temp
  directory) belongs to `www-data` and the group `clouddrive-converter` (mode 2770; `www-data` is a member, the
  converter is a member of no other group). Conversions of one container run one after another (lock file
  `clouddrive-converter.lock` in the temp directory, mode 0600, opened close-on-exec: the converter can neither open
  nor release it), and a job directory is opened to the group only while its job holds the lock. Under the lock, before
  that, a `sweep` ends whatever a worker that died mid-conversion left running, and the job directories such a worker
  left (`ddd-*` of the worker's uid with the converter's group) are removed or, where that fails, closed to 0700
  (`DriveConverterIsolationService::closeStaleConverterJobDirectories()`): the next converter never reads another job's
  document. A stuck conversion holds the lock until its timeout (`timeoutSeconds`, then `timeout -k 5`); with the
  shipped one consumer per `drive_render` container nothing waits on it. A host that runs several render consumers in
  one container converts one at a time: scale with containers.
- **No descriptor of the worker:** the runner first closes every descriptor above stderr it inherited (PHP opens files
  and sockets without close-on-exec, so a child would otherwise hold the worker's database, cache or storage
  connections and the lock). The worker never follows a link the converter left: the rendition is refused when `out/`
  or the PDF is a symbolic link or the PDF has a second hard link (`DriveOfficeRenditionsService::requirePdfOutput()`).
  Without the runner (`SAME_UID`) this protection is missing.
- **Every process of the job ends with it:** the converter starts in a session of its own (setsid) with
  no_new_privs and the parent-death signal; the runner is its child subreaper, so a child that left the session or
  double-forked still becomes the runner's child and is killed when the converter ends or the timeout hits. After
  every run, `clouddrive-converter-run sweep <job dir>` (as the converter uid) kills every process of that uid in the
  container and fails the conversion (UNAVAILABLE) when one survives. Then every process of the worker's uid whose
  working directory or `HOME` / `TMPDIR` lies in the job directory is killed as well.
- **Clean environment:** only `PATH`, `HOME`, `TMPDIR` and `LANG` reach the converter (Core's `IsolatedProcess`, and
  the runner rebuilds the environment from those four again).

Settings (`officeRenditions` of `CloudDrive.Server.settings`):

| Key | Default | Meaning |
|---|---|---|
| `isolation` | `auto` | `auto`: the converter uid when the runner can switch (its `probe`, once per process), else the worker's uid inside the runner and a warning in the issues log once per process; `converterUid`: the converter uid or no conversion (UNAVAILABLE); `sameUid`: never switch |
| `converterRunnerBinary` | the image's path | `null`: no runner, the converter starts directly (a kernel of your own without the image) |
| `commandPrefix` | `[]` | the host's own wrapper; with one the runner never switches (it runs around the wrapper with the worker's uid) |
| `maxFileBytes` | 512 MiB | the largest file the converter may write (`RLIMIT_FSIZE`; a larger write ends it with SIGXFSZ) |
| `maxOpenFiles` | 1024 | descriptors the converter may hold (`RLIMIT_NOFILE`) |
| `maxProcesses` | 256 | processes of the converter uid (`RLIMIT_NPROC`; the kernel counts every process of uid 10001 on the node, also in other containers, so a node with many render pods raises it) |

The three limits are set by the runner (`run --max-file-bytes N --max-open-files N --max-processes N --`, soft and
hard, in the child before `execve`); the address space stays `addressSpaceBytes` (`prlimit`). **Text merges** of
working copies (`git merge-file`, `DriveTextMergeService`) run through the same runner and limits, as the converter uid
where the image allows it, with their own 30 s timeout and their own address space
(`DriveTextMergeService::MERGE_ADDRESS_SPACE_BYTES`, 1 GiB: three texts of 2 MiB with the most lines the size allows
need 768 MiB, ordinary text a few MiB; above it git ends and the merge is not mergeable); a merge the runner cannot run
answers as not mergeable. **Network:** the render pods need the database and the bucket only. The deployment gives
them a NetworkPolicy without any other egress, clamd included (the ingest workers scan; a converter exploit must not
reach the scanner or anything else in the cluster):

```yaml
apiVersion: networking.k8s.io/v1
kind: NetworkPolicy
metadata: { name: clouddrive-render-egress }
spec:
  podSelector: { matchLabels: { <labels of the drive_render Deployment> } }
  policyTypes: [Egress]
  egress:
    - to: [{ ipBlock: { cidr: <database CIDR> } }]                       # or a selector of the database pods
      ports: [{ port: 5432 }]
    - to: [{ ipBlock: { cidr: <bucket endpoint CIDR> } }]
      ports: [{ port: 443 }]
    - to: [{ namespaceSelector: {}, podSelector: { matchLabels: { k8s-app: kube-dns } } }]
      ports: [{ port: 53, protocol: UDP }, { port: 53, protocol: TCP }]
```

What a container needs for the converter uid: `SETUID` and `SETGID` in the bounding set (Docker's default set has
them; a Kubernetes manifest with `drop: ["ALL"]` adds them back, Rollout / Upgrade › 1.0.3) and no no_new_privs
(`allowPrivilegeEscalation: false` and Docker's `no-new-privileges` turn file capabilities off). Check a container:

```bash
/usr/local/libexec/clouddrive/clouddrive-converter-run probe   # "uid=10001 gid=10001", exit 0; exit 3 = no switch here
```

Isolation levels (`DriveConverterRun::ISOLATION_LEVELS`, in the failure log of a conversion): `CONVERTER_UID`;
`SAME_UID_RUNNER` (no capabilities: own session, subreaper, clean environment, but an exploit can still read the
worker's `/proc/<pid>/environ` and trace the worker); `SAME_UID` (no runner: only the leftovers that still point into
the job directory are found); `SANDBOX` (below). Below `SANDBOX`, network isolation stays the host's: the
`drive_render` worker needs no network but the database and the bucket.

### Sandbox (`isolation: 'sandbox'`, forced in multi-tenant mode)

With `isolation: 'sandbox'` every conversion and every text merge runs in a bubblewrap sandbox of its own, one per job
(`DriveConverterIsolationService::runConverterInSandbox()`, Core's `IsolatedProcess::createSandboxed()`). Multi-tenant
mode uses it whatever `isolation` says: the runner's uid levels share one uid and one IPC namespace between the
tenants' jobs, the sandbox does not. Per job:

- **Namespaces:** fresh user, pid, ipc, mount, uts, net and cgroup namespaces, a new session, killed with its parent,
  no capability, no new user namespace inside. The net namespace has no address and no route: no socket to clamd,
  a tenant database, the control store, the store or anything else. Core (mgamadeus/ddd 4.3.2) creates it with
  `unshare --user --map-user --map-group --net` before bubblewrap (util-linux 2.36.1 or later; the image build
  checks it): loopback down on runc, up under gVisor runsc release-20261102.0 (down from release-20261109.0) (the new namespace's own loopback, which gVisor brings up by
  itself); either way no route and nothing of the host reachable. Only where `unshare` cannot, and never under gVisor,
  does bubblewrap create it (`--unshare-net`, loopback up, 127.0.0.1 only). The mount check reads the arguments of the mode Core chose for the job
  (`DriveConverterIsolationService::buildSandboxBubblewrapArguments()`, both modes in the availability check:
  `DriveConverterIsolationService::SANDBOX_NETWORK_NAMESPACE_MODES`). The ipc namespace dies with the job: no SysV
  object or POSIX queue reaches the next job. Every process of the job ends with its PID namespace (one that left its
  session included); what is still in it afterwards is killed by its namespace.
- **Files:** the image's system directories (`/usr`, `/bin`, `/lib*`, a few files of `/etc`, and `/etc/libreoffice`)
  read-only, a fresh `/proc` and `/dev`, and the job's working directory **read-only** (`<temp>/drive/<tenant>/<pid>/ddd-…`
  in multi-tenant mode, so a job of another tenant does not even exist in it). Nothing else of the host: no tenant
  secret, no other job, no temp file of the worker. The sandbox's own root and its `/dev` (bubblewrap's tmpfs mounts,
  without a size cap) are remounted read-only after the last mount, `/dev/shm` included (Core's
  `IsolatedProcess::createSandboxed()` from mgamadeus/ddd 4.3.1; `DriveConverterIsolationService::findWritableMountProblem()`
  checks every job's mounts and keeps the sandbox off when one is writable beside `/tmp`). The converter writes only
  into the sandbox's tmpfs `/tmp` (`HOME`), whose size is the job's scratch; LibreOffice's profile is copied there, the
  PDF is written there and leaves the sandbox on standard output, which the worker streams into the job directory up
  to its cap (100 MiB for a PDF, 8 MiB for a merge; more stops the job: `TOO_LARGE`).
- **Documents:** macros never run (`MacroSecurityLevel` 3, `DisableMacrosExecution`), links are never updated on load
  (a linked section keeps its stored text, a linked picture is not fetched), formulas are not recalculated on load (a
  cell that refers to a local file shows its stored result), active content is off; inside the sandbox there is
  neither a network nor another tenant's file to reach. The fonts are the image's (`/usr`, `/etc/fonts`); a
  document's embedded fonts are its own.
- **Limits:** time (`timeoutSeconds`, 30 s for a merge: `timeout`, then the process is killed), address space
  (`addressSpaceBytes`, `prlimit` around bubblewrap), file size, descriptors and processes (`maxFileBytes`,
  `maxOpenFiles`, `maxProcesses`: `prlimit` inside the sandbox; the process count is per job, its user namespace is
  its own), the tmpfs size (`sandboxScratchBytes`, in multi-tenant mode the tenant's `limits.renditionScratchBytes`
  when its entry sets it; 16 MiB for a merge). A merge has its own address space
  (`DriveTextMergeService::MERGE_ADDRESS_SPACE_BYTES`) and at most `DriveTextMergeService::MERGE_SANDBOX_MAX_PROCESSES`
  processes (`DriveTextMergeService::buildMergeSettings()`). Before a job writes on the host, its source and result
  bytes are reserved (Tenants › Scratch); a refused reservation fails the job as `UNAVAILABLE` (a merge: `NOT_MERGEABLE`)
  before the converter starts. A rendition reads its source only up to the blob's recorded size (one byte more tells
  it grew) and refuses a stored size that differs.
- **System calls:** every job runs under the image's seccomp program
  (`sandboxSeccompProgramPath`, default `DriveOfficeRenditionSettings::DEFAULT_SANDBOX_SECCOMP_PROGRAM_PATH`, built by
  `docker/sandbox-seccomp/clouddrive-sandbox-seccomp.c` in the image build for the image's architecture, amd64 or
  arm64). It refuses (EPERM) SysV shared memory, message queues and semaphores and `memfd_create`/`memfd_secret`:
  memory a job could hold beside its limits (SysV shared memory still counts after the job detached it, in no address
  space and no RSS, and the OOM killer then ends other processes of the pod first); a system call of another ABI ends
  the process. It also refuses every new user namespace: `unshare()` and `clone()` with `CLONE_NEWUSER` answer EPERM,
  `clone3()` answers ENOSYS (its flags lie in memory a filter cannot read; the C library then falls back to `clone()`),
  so no job gets capabilities in a namespace of its own, also where the sandbox runs without bubblewrap's
  `--disable-userns` (gVisor). LibreOffice, git and the sandbox script need none of them (the sandbox suite converts
  and merges under the program). The program applies inside the job only: bubblewrap loads it after it built the
  job's namespaces, so the container's own profile (`docker/seccomp/converter-sandbox.json`) keeps allowing
  `unshare`/`clone` for bubblewrap. Multi-tenant mode refuses a sandbox without the program (renditions and merges off,
  `converterSandboxProblem` names it), and the runtime probe runs its job under the program and requires SysV shared
  memory (`ipcmk`), `memfd_create` (`perl`) and a new user namespace (`unshare --user`) to answer "Operation not
  permitted" (`DriveConverterIsolationService::SANDBOX_PROBE_SECCOMP_SCRIPT`); a missing tool or another answer fails
  the probe. Single-tenant deployments may set it empty (`null`: no filter). `tests/Sandbox/run-mutations.sh` builds
  mutated programs from the source (Dockerfile stage `sandbox-seccomp-program`) and expects the suite to fail.
- **No memory limit per job.** The address space is a limit per process (`RLIMIT_AS`); with SysV IPC and memfd
  refused, a job's memory is at most its processes (`maxProcesses`; 16 for a merge) times `addressSpaceBytes`, plus
  its tmpfs, plus the kernel memory of its processes (page tables, sockets of its loopback, pipes). A memory cgroup per
  job would need a writable, delegated cgroup tree in the container, which Docker and Kubernetes mount read-only, and
  bubblewrap creates none. The bound of all jobs together is the pod's memory limit (cgroup of the container): a job
  that exceeds it can take the pod's other processes with it (the OOM killer picks by size), so size the pod for its
  concurrent jobs.
- **Environment:** only `PATH`, `HOME`, `TMPDIR`, `LANG`.

| Key (`officeRenditions`) | Default | Meaning |
|---|---|---|
| `isolation` | `auto` | `sandbox`: the sandbox or no conversion and no merge (forced in multi-tenant mode) |
| `sandboxScratchBytes` | 256 MiB | the tmpfs of a rendition job (it counts against the pod's memory: memory limit ≥ PHP + `addressSpaceBytes` in use + the largest tmpfs + headroom) |
| `sandboxSeccompProgramPath` | the image's `/usr/local/lib/clouddrive/converter-sandbox.bpf` | the compiled seccomp BPF program of every job (System calls, above); empty: no filter, refused in multi-tenant mode |

`commandPrefix` is not run inside the sandbox: a `commandPrefix` with `isolation: 'sandbox'` (or in multi-tenant mode)
turns renditions and merges off. The converter binary must lie below `/usr` (the image's `soffice` does).

**Without the sandbox nothing converts.** A process probes once whether it can run the sandbox (bubblewrap and
`prlimit` installed, a probe job succeeds: `DriveConverterIsolationService::findSandboxRuntimeProblem()`). If it
cannot: renditions are off in that process (L2 `officeRenditionsEnabled: false`, no rendition offered), L1 names the
reason in `converterSandboxProblem`, `/metrics` sets `drive_renditions_problem` to 1, a render job that reaches such a
consumer stores the transient failure `UNAVAILABLE` (tried again after 10 minutes) and logs the reason, and a text
merge answers `NOT_MERGEABLE` (the client keeps both versions). Never an unsandboxed converter. The probe is made per
process.

**Which roles need the runtime:**

| Role | Needs it | Why |
|---|---|---|
| `drive_render` consumers | yes | they run the conversions |
| web | yes | its own probe decides whether a rendition is offered (L2 `officeRenditionsEnabled`, `isRenditionOffered()`) and what L1 `converterSandboxProblem` says: a web pod without the runtime offers no rendition, even where the render consumers could make one. Text merges run in the process that calls `DriveTextMergeService::mergeTexts()`; no route or job of the server calls it in this version, so today merges add nothing to the web's need |
| `drive_ingest`, `drive_ingest_bulk`, `drive_transfer`, maintenance loop, prober | no | they run no converter |

Moving the decision off the web pods (so that they run under the default runtime) would need the render consumers to
publish their probe's answer (a row per consumer in the control store with a time to live, read by the web pods for
L1/L2): a new control-store table, a rule for stale answers, and a rendition offer that follows the consumers
instead of the pod. Not built.

**Runtime.** bubblewrap needs unprivileged user namespaces, the system calls that build them and a `/proc` it can
mount. In production give the pods exactly that, and nothing more:

- **Recommended: an isolated runtime.** The render and web pods under gVisor (`runtimeClassName: gvisor`, handler
  `runsc`) or a comparable sandboxed runtime: user namespaces and procfs are the runtime's own, the host kernel's
  attack surface is not reached. Keep `allowPrivilegeEscalation: false`; the sandbox needs no capability, no
  `procMount: Unmasked`, no AppArmor change and no runsc flag beyond the defaults. Under gVisor (runsc
  release-20261207, platform systrap, default flags; checked only in a nested `runsc do` on arm64, neither in a
  cluster nor on amd64: confirm it on your nodes with L1 `converterSandboxProblem` and the suite) the
  sandbox suite shows: bubblewrap builds its namespaces as the image's `www-data`, the job's network namespace has
  no route, a fresh IPC namespace per job (the next job sees no object of the one before), the read-only root
  and `/dev`, the seccomp program in force (SysV shared memory and `memfd_create` answer EPERM, the runtime probe
  passes), the time, file-size and address-space limits, LibreOffice renditions and git merges. Two differences:
  - **`maxProcesses` counts every process of the uid in the pod.** gVisor counts RLIMIT_NPROC per uid across the
    whole sandbox (Linux counts it per user namespace), so a job's `prlimit --nproc` also counts PHP-FPM's children,
    the consumers and every other job of `www-data` in the pod. Set `officeRenditions.maxProcesses` above the pod's
    own processes (threads count) plus a job's (the default 256 fits a render consumer and a web pod with
    `pm.max_children` 16); a merge's fixed cap of `DriveTextMergeService::MERGE_SANDBOX_MAX_PROCESSES` (16) is
    reached in any web pod with more than a few `www-data` processes, so merges answer `NOT_MERGEABLE` there (fail
    closed; no caller in this version).
  - `ipcs` lists only semaphores and `/proc/sysvipc` does not exist (gVisor's own IPC view); the isolation itself
    holds.
  gVisor ignores the pod's seccomp profile unless runsc runs with `--oci-seccomp` (gVisor's documentation; not
  checked here): with that flag the RuntimeDefault profile refuses the namespace system calls and the sandbox stays off, so
  leave it unset for the render and web pods (gVisor's own system-call filter of the sentry stays in force).
- **Pod Security `restricted`.** Under the `restricted` level the sandbox runs only with the gVisor RuntimeClass
  (above; `seccompProfile: RuntimeDefault` stays, as `restricted` requires). The other variant needs
  `procMount: Unmasked`, which `restricted` does not allow (its `Localhost` seccomp and AppArmor profiles alone are
  admitted, but bubblewrap cannot mount `/proc` under the masked one). Without gVisor the pods run under `restricted`,
  but renditions and merges stay off (L1 `converterSandboxProblem` names the reason).
- **Or the shipped seccomp profile:** `docker/seccomp/converter-sandbox.json` is Docker's default profile
  (moby/profiles, the pinned commit in `docker/seccomp/build-converter-sandbox-profile.php`, which rebuilds it) plus
  one rule for `clone`, `unshare`, `mount`, `umount2` and `pivot_root` without CAP_SYS_ADMIN; everything else stays
  refused as by default (`ConverterSandboxSeccompProfileTest` checks no capability-only call is allowed). With it the
  pod needs an unmasked `/proc`:
  - Docker: `--security-opt seccomp=docker/seccomp/converter-sandbox.json --security-opt systempaths=unconfined`, on
    an AppArmor host also an AppArmor profile that allows `mount` (Docker's `docker-default` refuses it; a profile is
    not shipped: `apparmor=unconfined` is the fallback, and it takes the mount and file rules away from the whole
    container). Ubuntu hosts from 24.04 also restrict unprivileged user namespaces through AppArmor
    (`kernel.apparmor_restrict_unprivileged_userns=0`, or an AppArmor profile for `bwrap`).
  - Kubernetes: the profile as a `Localhost` seccomp profile of the node (`seccompProfile: { type: Localhost,
    localhostProfile: <path below the kubelet's seccomp directory> }`), `procMount: Unmasked` (which needs
    `hostUsers: false`, a user namespace of the pod). On nodes with AppArmor the container's default profile
    (`runtime/default`) refuses `mount` like Docker's: the render and web containers (only those, never the whole pod)
    need an AppArmor profile loaded on the node that allows `mount` and `pivot_root` (`appArmorProfile: { type:
    Localhost, localhostProfile: <name> }`), or `appArmorProfile: { type: Unconfined }` as the fallback, which takes
    the file, mount and capability rules of AppArmor away from that container. No AppArmor profile is shipped.
  - The risk that remains: user namespaces and mounts are allowed to every process of the container (PHP included),
    so a kernel flaw reachable through them is reachable from a compromised worker. The unmasked `/proc`
    (`systempaths=unconfined`, `procMount: Unmasked`) shows the `/proc` paths the runtime otherwise masks
    (`/proc/kcore`, `/proc/keys`, `/proc/timer_list` and similar) and leaves `/proc/sys` and `/proc/sysrq-trigger`
    writable instead of read-only: a root process in the container (not the image's `www-data`, but `docker exec` or
    `kubectl exec` as root) could change kernel parameters of the node or trigger SysRq actions there. Keep the
    container's user non-root and exec access restricted.
- **Not for production:** `--security-opt seccomp=unconfined --security-opt apparmor=unconfined` lifts every
  system-call filter and the AppArmor confinement of the whole container (PHP and every converter); use it on a
  development machine or as a short fallback only, knowing that an exploit of a parser then reaches every system call
  of the kernel.

Check a container: L1 `converterSandboxProblem` is `null` (on a web pod, and in the log of a render consumer: a
render job on a consumer without the runtime stores `UNAVAILABLE`). The suite `tests/Sandbox` (`tests/Sandbox/run-in-image.sh`,
in the image's base stage) checks every rule above in a container with the shipped seccomp profile, and that
renditions and merges are off in a default container and with the profile but a masked `/proc`.
`tests/Sandbox/run-mutations.sh` breaks each guarantee in a copy of the checkout and expects its test to fail (one line
per guarantee: CAUGHT or SURVIVED).

**Code.**

- Settings: `DriveOfficeRenditionSettings::ISOLATION_SANDBOX` (forced by `fromConfig()` in multi-tenant mode),
  `DriveOfficeRenditionSettings::$sandboxScratchBytes` (default `DriveOfficeRenditionSettings::DEFAULT_SANDBOX_SCRATCH_BYTES`),
  `DriveOfficeRenditionSettings::$sandboxSeccompProgramPath`, the reason `DriveOfficeRenditionSettings::$converterSandboxProblem`
  (set by `DriveOfficeRenditionsService::getSettings()`), the `prlimit` options
  `DriveOfficeRenditionSettings::buildSandboxLimitArguments()`.
- Availability: `DriveConverterIsolationService::findSandboxProblem()` (a `commandPrefix`, an unreadable seccomp
  program, a writable mount beside `/tmp`: `DriveConverterIsolationService::findWritableMountProblem()` with
  `DriveConverterIsolationService::SANDBOX_READ_ONLY_REMOUNTS`, `DriveConverterIsolationService::SANDBOX_TMPFS_PATH`,
  `DriveConverterIsolationService::BUBBLEWRAP_MOUNT_OPTIONS`, and every writable bind
  (`DriveConverterIsolationService::BUBBLEWRAP_WRITABLE_BIND_OPTIONS`) bound again read-only later
  (`DriveConverterIsolationService::BUBBLEWRAP_READ_ONLY_BIND_OPTIONS`) unless allowed, then multi-tenant mode without
  the seccomp program, then the runtime probe), `DriveConverterIsolationService::rememberSandboxRuntimeProblem()` (the probe's
  answer given, for tests and a start check); the probe job may take
  `DriveConverterIsolationService::SANDBOX_PROBE_TIMEOUT_SECONDS`.
- A job: `DriveConverterIsolationService::createJobWorkingDirectory()` (below the tenant's temp directory),
  `DriveConverterIsolationService::findSandboxScratchBytes()`, `DriveConverterIsolationService::buildSandboxSettings()`
  (the job directory bound again read-only, `DriveConverterIsolationService::SANDBOX_EXTRA_READ_ONLY_PATHS`, the tmpfs,
  the seccomp program), `DriveConverterIsolationService::buildSandboxCommand()` (`prlimit`, then `sh -c` with
  `DriveConverterIsolationService::SANDBOX_SCRIPT` named `DriveConverterIsolationService::SANDBOX_SCRIPT_NAME`, then
  the converter). The result goes to `DriveConverterIsolationService::SANDBOX_STANDARD_OUTPUT_FILE_NAME` in the job
  directory, read every `DriveConverterIsolationService::SANDBOX_OUTPUT_POLL_MICROSECONDS`. A run whose standard error
  starts with one of `DriveConverterIsolationService::SANDBOX_SETUP_ERROR_PREFIXES` (bubblewrap, `prlimit`, the
  script's `DriveConverterIsolationService::SANDBOX_ERROR_PREFIX`; the script exits
  `DriveConverterIsolationService::SANDBOX_EXIT_SETUP_FAILED`) never ran the converter: `UNAVAILABLE`.
- A job's sandbox is a `DriveConverterSandboxRequest` (tmpfs bytes, output cap, the profile to copy, the output file
  inside); the run is a `DriveConverterRun` with `DriveConverterRun::ISOLATION_LEVEL_SANDBOX` and
  `DriveConverterRun::$standardOutputFilePath`. Merges: `DriveTextMergeService::MERGE_SANDBOX_SCRATCH_BYTES`,
  `DriveTextMergeService::MAX_MERGE_OUTPUT_BYTES`.
- Outside the sandbox: `DriveConverterIsolationService::buildConverterCommand()` (the runner's command line, still
  used by `runConverter()` for the uid levels) refuses the sandbox level, the sandbox setting and multi-tenant mode, so
  the deprecated `DriveOfficeRenditionsService::createConvertProcess()` cannot start an unsandboxed converter there
  either (it is removed in the next major).

**Not enforced:** single-tenant with an empty `sandboxSeccompProgramPath`: no seccomp filter inside the sandbox (the
container's profile still applies around it); the program refuses SysV IPC and memfd only, every other system call the
container's profile allows reaches the kernel; the tmpfs caps bytes, not inodes (its inodes cost the pod's memory, which its limit
bounds); no memory limit per job (above); a local-file reference inside a document is never followed on load (links
are not updated) and could only resolve inside the sandbox, which holds the job's own input and the image.

## Poison messages

A handler that takes its worker down (out of memory, a segfault, a kill) is never a failed attempt for Messenger: the
row stays delivered and comes back after `redeliver_timeout` (3600 s), forever. The `drive-doctrine://` transports
(`DriveDoctrineConnection`, `DriveDoctrineTransport`) count every fetch in the row's headers
(`X-Drive-Delivery-Count`, written in the transaction that marks the row delivered, before any handler runs). A row
fetched more often than `jobs.maxDeliveries` (default 5; 0 = never) of `CloudDrive.Server.settings` is not handed out
again: it moves to `drive_failed` like a failed message (`SentToFailureTransportStamp` of its transport, the error
`DriveMessageDeliveryLimitExceededException` in an `ErrorDetailsStamp`), and the issues log gets an error naming the
message class, queue, row id and count. `messenger:failed:show` lists them; from 2.0.0 `app:drive:queue:retry-failed`
retries them and `app:drive:queue:discard-failed` drops them (Job queue › Failed jobs; `messenger:failed:retry` and
`messenger:failed:remove` cannot handle a drive job); a retry is a new row with its own count. No schema change: the count lives in the JSON headers, and a row
without it counts from 0. A job's normal retries (an exception) are new rows too; the count only catches crashes.

## Job queue

From 2.0.0 the rows of the `drive-doctrine://` transports are signed flat JSON, and a control store keeps the state a
crash must not lose (`DriveQueueSerializer`, `DriveDoctrineTransport`, `DriveControlStoreService`).

**Row format.** One schema per message class (`DriveQueueMessageInterface::getQueueSchema()`, flat fields of fixed
types, `DriveQueueSchema`); the codec (`DriveQueueJsonCodec`) builds the message without its constructor from exactly
those fields and knows a fixed list of stamps (delay, redelivery, failure transport, error details without a stack
trace, the identity stamp, since 3.0.0 the dispatch stamp of an ingest job, `DriveIngestDispatchStamp`, and the stamp of a
K11 job released without the malware scan, `DriveIngestWithoutScanStamp`). A new
stamp, never a new field, carries what a release adds: a consumer drops a stamp it does not know unread, while a row
whose fields differ from the schema is refused — so rows of the previous release decode on the new one and the other way
round during a rolling deploy. No PHP unserialization anywhere in the consumer; the only one left reads 1.0.x rows in
`app:drive:queue:resign` with an allow-list of classes. Every send gets a new identity stamp (`DriveMessageIdentityStamp`:
`uuid`, `originUuid` — the first send of a job, kept by its retries —, `sentAt`, `keyId`). The row carries an HMAC-SHA256
over body and headers under a queue key derived from `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` (no new secret; the first
key signs, every key verifies). The fetch reads the size first: a row above `queue.maxRowBytes` (64 KiB) moves to
`drive_failed` by SQL without being read into PHP.

**Refusals** (`DriveQueueRowRefusedException`, reason in the header `X-Drive-Refusal` of the row, moved to
`drive_failed`, never deleted): `DECODE_REFUSED` (no valid MAC, an unknown class or field, a wrong type),
`LEGACY_FORMAT` (a 1.0.x row), `OVERSIZED`, `REPLAYED` (a message uuid the replay ledger has seen, or older than
`maxMessageAgeSeconds`; a copy whose uuid another live lease holds is not refused but left unhandled, Outcome before
delete), `REPEATED_WORKER_DEATH` (the job took its consumer down `maxDeathsPerJob` times, counted per
`originUuid`). `messenger:failed:show` lists them. A refused row is never retried (a replayed copy would run as a new
delivery); the one exception is `REPEATED_WORKER_DEATH`, named with `app:drive:queue:retry-failed --id` (Failed jobs).

**Control store** (schema `drive_control`, created by `app:drive:schema:apply`): `leases` (a consumer's claim on a
fetched row, with its deadline; closed as ACKED, REJECTED, RELEASED, ACK_KILLED, DIED or ABANDONED), `deaths` (per
`originUuid`), `replay_ledger` (every message uuid that completed, kept `replayLedgerRetentionSeconds`), `kills` and
`heartbeats` of the supervisors, `failures` (the failed jobs of `drive_failed` by uuid, Failed jobs). Rows grow with
messages only, never with polls (Control store sizing); the maintenance loop reaps leases of dead consumers and prunes
old rows. Its own connection with its own role (Control store role; 3 s
connect timeout, statements end after 10 s; Timeouts), to the drive's database through the direct host unless
`PLATFORM_DB_DRIVE_CONTROL_HOST` names another. Every control statement runs in a transaction that first sets
`search_path` to `pg_catalog, pg_temp` and the statement timeout for that transaction only (`set_config(…, true)`,
`DriveControlStoreConnection`; a statement outside a transaction gets one of its own), and the control SQL names every
built-in as `pg_catalog.*` and every table with its schema: a function, operator or type another role created (an
overload in `public` that matches better than a built-in) never runs as the control role. Nothing is set for the
session, so the connection may run through a transaction pooler (Pooler).

**Without the control store** (unreachable, the schema step not run, its login refused or its trust boundary not
kept) the queue fails closed: the consumers fetch nothing (no job runs without its replay, age and death checks), and a
row fetched while the store had just gone away goes back unhandled at its attach (`delivered_at` cleared). The issues
log gets the reason with its code (Control store alerts); the store is tried again every 30 s. The 1.0.3 delivery
counter (`jobs.maxDeliveries`, Poison messages) stays on as a second line.

**Lease fencing** (from 2.0.2). A lease's deadline passing proves nothing about its worker: a supervised child is in
its TERM/KILL window for up to 5 s, an unsupervised consumer has no deadline at all, and a database writer can hand
the row out again by resetting `delivered_at`. The lease id is the fencing token: every admission writes a new one,
at most one lease per message uuid is open (the unique index `leases_live_message`), and a closed lease never opens
again. A second consumer takes a row over only when the first lease is past its deadline **and** its consumer has no
fresh heartbeat (`heartbeatStaleSeconds`; a supervisor that still beats ends its child itself and its next child
records the death); the takeover closes the first lease `DIED` before it writes its own
(`DriveControlStoreService::attachMessageToLease()`). From then on the first worker is refused
(`DriveQueueLeaseLostException`, in the issues log):

- **its ack and reject**: the lease is closed in the control store's transaction that writes the ledger entry, and
  only while it is open (`DriveControlStoreService::closeLease()`); a closed one writes no ledger entry and the row,
  now the live holder's, is not deleted. This check is atomic;
- **its retry and its follow-up jobs**: every send while a job is in hand (`DriveDoctrineTransport::send()`), and the
  leave check before Symfony's retry ends the consumer (exit 70, `DriveQueueWorkerSubscriber::findLostLeaseRefusal()`);
- **its writes**: before the commit of a drive transaction (`DriveTransactionsService::runInTransaction()`), before a
  job's work starts (`runWithJobClaims()`), at the progress points of long work (`DriveOperationsService::extendLeaseOfCurrentOperation()`:
  after a scan, between transfer steps), before an ingest releases its version and before a rendition is stored
  (`DriveQueueConsumerService::assertCurrentLeaseIsLive()`, a no-op outside a queue job).

The write checks read the control store and then write the drive's database: two databases, no shared transaction,
so a takeover in the milliseconds between a check and the commit is not caught there; the ack is. A store that cannot
answer a check fails closed (the write does not happen, the ack keeps the row). **The remaining at-least-once
windows:** a worker that dies after its business commit and before its ack (the row comes back after
`redeliver_timeout` and runs again: the ledger has no entry yet), and the write-check gap above. The jobs are written
to be repeated (an ingest of a released blob, a rendition already stored and a prepared transfer are no-ops).

**A lease exists only with its message** (from 2.0.1). Before a fetch the consumer needs a reachable, trusted store
(`DriveControlStoreService::isAvailable()`, memoised: checked again after 30 s while it was not, after 5 minutes while
it was) and its predecessor's pending events and deaths applied (once per child); the lease itself is claimed in
memory (`claimLease()`). Only a fetched, decoded and checked row writes it: `attachMessageToLease()` inserts the lease
with the row's id, uuid, origin and the handler's deadline in the transaction that holds the uuid's lock and checks the
ledger. An empty poll writes nothing to the store. Why this keeps every guarantee of 2.0.0, which inserted a lease
before every fetch and closed it RELEASED when no row came (one row per poll: ~13 rows/s with five consumers, two at
`--sleep=0.2`, ~1.1 million a day on an idle drive):

- the lease before the fetch fenced nothing. A consumer killed between the fetch and the attach left an open lease
  **without** a message, which was never a death (closed ABANDONED); its row came back after `redeliver_timeout`.
  Now it leaves no lease, and the row comes back the same way. Neither a death nor the ledger ever depended on an
  empty lease;
- a kill in FETCH before the attach is no death, one after the attach (the HANDLE report not yet sent) is a death of
  that job, as before: the lease then exists with its message;
- the unique index on live leases (one live lease per uuid), the reaping of an expired lease of the same row, the
  ledger check under the uuid's lock, deaths per `originUuid`, ACK kills through the event file and the reaper are
  unchanged;
- an empty poll no longer proves the store can be written, so the availability check does: besides the tables and
  the trust boundary it requires a server that is not in recovery (`pg_is_in_recovery()`: a standby after a failover)
  and INSERT, UPDATE and DELETE of the control role on every table (`DriveControlStoreService::findNotWritableReason()`;
  else `CONTROL_STORE_NOT_WRITABLE`, nothing fetched);
- a store that fails at a fetched row anyway (gone unnoticed, a write refused, a full disk) is marked not available
  for 30 s (`DriveControlStoreService::markUnavailableAfterFailure()`): the row goes back unhandled **with its delivery
  count as before the fetch** (`DriveDoctrineConnection::releaseFetchedRow()`; a fetch never admitted is no delivery,
  so a store that keeps refusing never moves a job to `drive_failed` as `DELIVERY_LIMIT`), and the consumer fetches
  nothing until the next check;
- the checks of a fetched row (`isReplayed()`, `countDeaths()`, `hasAgeExemption()`, `isRowOfCompletedLease()`)
  throw when the store is not available, never answering "no objection": the row goes back unhandled;
- an attach that fails after it may have committed (its commit answer lost) leaves a lease the consumer was never
  told about: the consumer remembers its id and closes it RELEASED before its next fetch
  (`DriveQueueConsumerService::rememberPossiblyWrittenLeaseId()`, `closePossiblyWrittenLeases()`,
  `DriveControlStoreService::closeLeaseIfWritten()`), so it never holds the row's uuid against its own consumer nor
  ends as a death of a job that never ran.

A long-lived lease row per consumer, updated per fetch, was the other way: it would turn one empty-poll INSERT into an
UPDATE per poll (no growth, but still a write and a dead tuple per poll), and it would have to carry the message of
the fetch it covers anyway. The heartbeat is that one row per consumer already, updated every `heartbeatSeconds` by
the control agent.

**Control store sizing** (PostgreSQL 18, measured over 100,000 rows each, indexes included; per tenant):

| Table | Rows in steady state | Bytes per row |
|---|---|---|
| `leases` | messages of the last `replayLedgerRetentionSeconds` (8 d) + one open lease per job in hand | ~255 |
| `replay_ledger` | messages completed in the last 8 d | ~125 |
| `heartbeats` | one per consumer id (`<host>:<transport>`), a pod name gone for 8 d is pruned | ~340, rewritten every 5 s (a few pages; ~17,000 small updates per consumer and day, in WAL) |
| `deaths`, `kills`, `failures` | per death, kill and failed job, 8 d | ~100–200, a handful normally |

So about **380 bytes per message for 8 days**, nothing per poll:

| Drive | Consumers | Messages a day | `leases` + `replay_ledger` | `heartbeats` |
|---|---|---|---|---|
| idle | 5 | 0 | 0 (after the 2.0.0 backlog is pruned) | 5 rows, < 50 kB |
| light | 5 | 10,000 | 80,000 + 80,000 rows, ~30 MB | 5 rows |
| busy | 4–6 | 100,000 | 800,000 + 800,000 rows, ~300 MB | 4–6 rows |
| very busy | 6 | 1,000,000 | 8 + 8 million rows, ~3 GB | 6 rows |

Each message writes two transactions to the store (the attach, then the ack with its ledger entry). Under 2.0.0 an idle
drive with five consumers grew by ~1.1 million leases (~234 bytes each, ~260 MB) a day, ~2 GB kept over the 8 days.
The maintenance (`app:drive:maintain`, every 900 s) deletes closed leases past the retention in batches of 10,000, at
most 1,000,000 per run, and, after every other prune, closed leases without a message whatever their age: one pass over
the primary key per run (keyset: each batch of 10,000 continues after the last id deleted, at most 100 batches), no
index needed; a batch that fails (the statement timeout on a very large table) is logged as a warning and tried again
next run, the other prunes have run and the maintenance exits as before (`DriveControlStoreService::pruneOldRecords()`,
`pruneClosedLeasesWithoutMessage()`).

**Control store alerts.** When the store is not available, every process that needs it (consumer child, control agent,
maintenance run) writes an ERROR to Core's issues log (channel `issues`, ECS JSON line on stderr with the reference
kernel), at once for a new reason and then at most every 10 minutes per process for the same one; no other log line:

- `error.type` `DDD\Modules\CloudDriveServer\Exceptions\DriveControlStoreUnavailableException`, `log.level` `ERROR`,
  `section` `MESSENGER`, context `schema` (`drive_control`) and `reasonCode`; one issue group (`error.group_hash`) per
  reason code;
- `message`: `DriveControlStoreUnavailableException: The control store of the job queue is not available: the
  consumers fetch nothing until it is back (<reasonCode>: <detail>)`;
- `reasonCode` `CONTROL_STORE_AUTH_FAILED`: the login was refused (wrong or rotated password, unknown role, no
  `pg_hba.conf` entry; detail e.g. `Doctrine\DBAL\Exception\ConnectionException: An exception occurred in the driver:
  SQLSTATE[08006] [7] connection to server at "<host>", port 5432 failed: FATAL:  password authentication failed for
  user "drive_control"`); `CONTROL_STORE_UNREACHABLE` (no connection, timeout, a failing statement);
  `CONTROL_STORE_SCHEMA_MISSING` (`app:drive:schema:apply` not run); `CONTROL_STORE_NOT_WRITABLE` (the server is in
  recovery, the control role lacks INSERT, UPDATE or DELETE on a table, or a write was refused: SQLSTATE 25006, 42501,
  53100); `CONTROL_STORE_TRUST_BOUNDARY_VIOLATED` (Control store role); `CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED` (from
  2.0.2: an application connection that cannot be asked for its roles, or a store on another server without the
  operator's assertion; Control store role).

Alert on `reasonCode = CONTROL_STORE_AUTH_FAILED` (or on `error.type` above for any reason). A failure while a fetched
row is checked or an outcome recorded is logged as `DriveQueueControlException` `The control store failed while …`;
the next availability check then logs the reason. **Readiness:** the consumer pods take
`php app/bin/console app:drive:queue:check-control-store --no-debug` as an exec readiness probe (a fresh login with the
pod's credentials, the schema, trust and write checks; prints `CONTROL_STORE_AVAILABLE`, exit 0, or `<reasonCode>: <detail>`,
exit 1; writes nothing to the issues log), e.g. `periodSeconds: 30`, `timeoutSeconds: 15`, `failureThreshold: 2`: a
pod with a rotated-away password turns not ready (`kube_pod_status_ready`), which an alert can watch; the consumers
have no Service, so readiness takes no traffic away. `/readyz` of the web pods checks the drive database only and
stays up: the web side never uses the control store. `app:drive:maintain` exits 0 with the line `job queue control
store: not available (<reasonCode>); the consumers fetch nothing, leases are neither reaped nor pruned`.

**Rotating the control store password** (`PLATFORM_DB_DRIVE_CONTROL_PASSWORD`). The service reads the credentials from
the process environment each time it opens the control connection (first use, and after every failure); a container's
environment never changes while it runs, so a pod keeps the old password until it restarts. **Restart the worker pods
(consumers and the maintenance loop) on a change of the Secret**, e.g. with a reloader annotation; there is no hot
reload. PostgreSQL keeps sessions open across `ALTER ROLE … PASSWORD`, so the order is: change the role's password,
update the Secret, let the restart follow. Until a pod restarts it keeps working on its open connection; once it has to
reconnect (a failed statement, a database restart) its login is refused, it fetches nothing (fail closed) and logs
`CONTROL_STORE_AUTH_FAILED` until the restart. A role holds one password: there is no window with both valid, so
keep the time between the `ALTER ROLE` and the restart short. The web pods do not hold this secret.

**Admission of one message.** Attaching a fetched row to its lease and closing a lease with its ledger entry take the
same transaction lock per message uuid: a copy of a row checked while the original is being handled sees the
original's ledger entry at its attach and is refused (`REPLAYED`). A signed job fetched from another queue than its
class's (`DriveQueueJsonCodec::QUEUE_NAMES_BY_MESSAGE_CLASS`: `queue_name` is not under the MAC; a rendition moved into
the ingest consumers would run outside the render pods' NetworkPolicy) is refused `DECODE_REFUSED`.

**Outcome before delete.** An ack first closes the lease and writes the uuid into the replay ledger (one transaction
of the control store), then deletes the row; a reject closes the lease, writes **no** ledger entry (a failed job keeps
its uuid in `drive_failed` and may run once more: Failed jobs), then deletes the row. A control store that fails there
throws: the row stays and comes back after `redeliver_timeout` (at least once: the open lease counts once as a death);
an acknowledged row always has its ledger entry, so a saved copy of it is refused `REPLAYED`. A consumer that dies
between the two leaves a row whose ack is recorded: when it comes back it is deleted, not run again and not moved to
`drive_failed` (`DriveControlStoreService::isRowOfCompletedLease()`). **The replay ledger is the only once-only guard**:
a uuid enters it when it completes (an ack), and admission and completion of one uuid are serialised by a lock per
uuid, so of any number of copies of one uuid exactly one completes and every later one is refused `REPLAYED`.

**Control store role** (`DriveControlStoreService::findTrustBoundaryViolation()`). A holder of the application's
database credentials must not be able to delete a ledger entry and insert a signed row again. So the store is reached
with a role of its own (`PLATFORM_DB_DRIVE_CONTROL_USER` / `_PASSWORD`), `app:drive:schema:apply` creates it with that
role and revokes PUBLIC, and before a consumer fetches anything (and every 5 minutes after) the store checks the
**roles PostgreSQL really runs the application as** (from 2.0.2; before, the configured login names): it opens the
pooled and the direct application connection (`DriveControlStoreService::APPLICATION_CONNECTION_NAMES`: DEFAULT on
`PLATFORM_DB_DEFAULT_HOST` / `_PORT`, DIRECT on `PLATFORM_DB_DEFAULT_DIRECT_HOST` / `_DIRECT_PORT`, with
`PLATFORM_DB_DEFAULT_USER` / `_PASSWORD` / `_DATABASE`, as Core opens them) and reads their `session_user` and
`current_user`; behind a pooler that maps the login to a backend role (PgBouncer's `user=`) these are the backend role.
Each of them, and the login name too when a role of that name exists on the store's server (a direct login with the
same credentials), is checked with **every role it can act as** (`pg_has_role(…, 'MEMBER')`: inherited roles and those
it may only `SET ROLE` to, a membership without INHERIT included; from PostgreSQL 16 an ADMIN option counts as such a
membership too): not the control role, no superuser, no CREATEROLE (on PostgreSQL 15 it can grant itself any
non-superuser membership; refused on every version), not the owner of the schema, of a table or of the store's
sequence (`kills_kill_id_seq`), no UPDATE on that sequence (`setval`, from 2.0.2), no CREATE on the schema, no INSERT,
UPDATE, DELETE, TRUNCATE, REFERENCES or TRIGGER right on a table (`has_table_privilege`; a member of
`pg_write_all_data` has them) and no INSERT, UPDATE or REFERENCES right on any of its columns
(`has_any_column_privilege`), rights through PUBLIC included. One that fails makes the store count as not available
(`CONTROL_STORE_TRUST_BOUNDARY_VIOLATED`): nothing is consumed, the issues log names the reason, and
`app:drive:schema:apply` exits 1 with it. **Not a violation:** owning the drive's database or CREATE on it (a schema
of the application's own is never on the control connection's path: every control transaction sets `search_path` to
`pg_catalog, pg_temp`, and the control SQL names every table with its schema), read access (`pg_read_all_data`,
SELECT grants), BYPASSRLS (the store's tables have no row security, so it confers no right on them; managed
PostgreSQL platforms give it to their default roles).

**What cannot be proved fails closed** (`CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED`): no application connection in the
environment (`PLATFORM_DB_DEFAULT_HOST` and `_DIRECT_HOST` both empty); an application connection that cannot be
opened or asked (wrong password, unreachable pooler); an effective role that is missing on the store's
server although the connection reaches it; and a connection that reaches **another server** than the store. Same
server means the same `system_identifier` of `pg_control_system()` (a primary and its standbys share it), read on the
control connection and on the application connection; a role that may not execute it (PostgreSQL grants it to PUBLIC;
a host may have revoked it) makes the server unknown, which counts as another server. On another server the check
can only see roles of the store's server with the application's effective role names: those are still checked, but
whether the application's credentials reach some other role there (a pooler route, a login of the same name and
password) is invisible. Such a store needs the operator's assertion
`controlStore.applicationCredentialsCannotReachControlServer => true` (`CloudDrive.Server.settings`,
`DriveControlStoreService::SEPARATE_SERVER_ASSERTION_SETTING`): the operator confirms that no route and no login of
the application's credentials reaches the control server. Without it the store is not available. A schema created earlier by another
role is handed over by the owner: `ALTER SCHEMA drive_control OWNER TO drive_control` and `ALTER TABLE drive_control.<table>
OWNER TO drive_control` for the six tables. **Shared credentials** (no control role set) only in a stage of
`controlStore.sharedCredentialsStages` (default `dev`, `test`, `local`, exactly or as `<stage>-…`; never without a stage
or with one starting with `prod`): the application's credentials, no check, a warning in the error log and the issues
log once per process.

**Failed jobs** (`app:drive:queue:retry-failed --id <id>… | --all [--dryRun]`, `DriveQueueRetryFailed`;
`app:drive:queue:discard-failed --id <id>… | --all [--dryRun]`, `DriveQueueDiscardFailed`). Symfony's
`messenger:failed:retry` cannot run a drive job: it hands the worker an envelope without a lease, so no replay, age or
death check could run; the consumer refuses it and ends (exit 70, naming the retry command). `messenger:failed:remove`
would delete a row and leave its uuid without a ledger entry: the transport refuses it (exit 70, naming the discard
command). `drive_failed` is never consumed: `messenger:consume drive_failed` (or `--all`) gets no job from it, and a
drive job that reaches a worker without a lease ends the consumer (exit 70). `messenger:failed:show` still lists.

- **A failed job keeps its identity.** A job whose handler failed its retries, one past the delivery limit and one
  quarantined as `REPEATED_WORKER_DEATH` go to `drive_failed` with the uuid that failed
  (`DriveQueueSerializer::encodeKeepingIdentity()`, or the row moved as it is) and without a ledger entry: that uuid
  may run once more. The consumer records the failure in the control store (`failures`, keyed by the uuid;
  `DriveControlStoreService::recordFailure()`) from the bytes it encodes or the identity it decoded, in memory, never
  from a re-read of the queue table.
- **The retry puts back exactly the signed bytes**: same uuid, same MAC, no re-encode (only the unsigned
  `X-Drive-Refusal` and delivery count headers go), to the queue the control store recorded, move and delete in one
  transaction. The worker gets the job without its failure stamps (`DriveDoctrineTransport::FAILURE_STAMP_CLASSES`),
  so a second failure goes to `drive_failed` again.
- **What a `failures` entry grants**, until its uuid completes (the ack uses it up): the command moving the row (a row
  without one is left: a refused replay, a saved completed job, a row a writer of the table put there; its
  `X-Drive-Refusal` header is never read); **after a retry**, an exemption from `queue.maxMessageAgeSeconds` for
  exactly that uuid, for `maxMessageAgeSeconds` from the retry (`DriveControlStoreService::hasAgeExemption()`; a
  failed job keeps its send time, and a failure that was never retried grants none); for `REPEATED_WORKER_DEATH`,
  only to a retry naming it (`--id`, never `--all`), its deaths forgotten (the operator's decision after a fix); the
  deaths of a quarantined job are kept while its failure is open, so a copy put back without `--id` still meets its
  count. Using it is idempotent (`DriveControlStoreService::useRetryAuthorization()`, the retry time set anew),
  nothing is given back. The maintenance deletes an entry whose retry window passed without completion (a copy is too
  old from then on).
- **Why a writer of the queue table gains nothing.** Running stays once per uuid through the ledger, whoever moved the
  row: a saved failed row put straight into the work queue runs once (before the retry: one of the two copies runs,
  the other is `REPLAYED`; after it: `REPLAYED`); two retries, or a move whose commit answer was lost followed by a
  second retry, leave two copies of one uuid, of which one runs; a retry interrupted before its move leaves the row in
  `drive_failed`, still retryable. A row whose uuid another open lease holds is left unhandled (never refused into
`drive_failed`); when that lease is one of the very same row past its deadline whose consumer has no fresh heartbeat
(its consumer died; a new pod has another consumer id, so only the reaper would close it), it is reaped on the spot as
DIED and the row is attached (Lease fencing).
Substituting another signed row while a failure is recorded changes nothing: the
  entry names the uuid the consumer moved, so the worst a substitution gains is an age exemption for a uuid that is
  either in the ledger (refused `REPLAYED`) or has never run (it may run once).
- **Recording fails closed.** No row moves to `drive_failed` without its entry: a failure send whose entry the
  control store does not record throws (the worker ends, the original row comes back after `redeliver_timeout`); a
  quarantine or a delivery-limit move whose entry fails releases the row unhandled. Entries are pruned once their uuid
  completed (`replayLedgerRetentionSeconds`).
- **Discarding.** `app:drive:queue:discard-failed` writes the uuid of each row into the ledger as `DISCARDED` and closes
  its failure (`DriveControlStoreService::discardFailedJob()`), then deletes the row: every copy is refused
  `REPLAYED`, no retry and no exemption remain. A row refused for its size or an added unsigned header (`OVERSIZED`)
  whose signed part (body, `type`, `X-Message-Stamp-*`) verifies is discarded the same way
  (`DriveQueueSerializer::authenticateIdentityOfRow()`; from 2.0.2, before it was deleted without an entry, and a
  stored copy without the header stayed runnable). A row whose identity cannot be authenticated (no key verifies it, a
  1.0.x row) is **kept** and reported, the command exits 1 (`keptUnverified`): nothing can be written into the ledger
  for it, so no final discard is claimed. `--deleteUnverified` deletes such rows, reported as deleted without a ledger
  entry (`deletedUnverified`): use it once you know they are no copy of a job that may still run.

**Supervisor** (`app:drive:queue:supervise <transport>`, `DriveQueueSupervise`): the container's main process. It
starts `messenger:consume <transport>` as its child with a consumer id (`<host>:<transport>`, `--consumerId`), a scratch
directory of its own as `TMPDIR` (`<scratchRoot>/<consumer id>`, emptied after every job and before every restart) and a
phase pipe. The child reports its phase (FETCH, HANDLE, ACK) with a deadline (`fetchDeadlineSeconds`,
`handleDeadlineSeconds` per queue, `ackDeadlineSeconds`); the supervisor kills it at the deadline (TERM, KILL after
5 s), records the kill (a kill in ACK closes the lease ACK_KILLED: the work was done, no death; a kill in HANDLE leaves
the lease open, and the next child records the death), sends a heartbeat every `heartbeatSeconds` and restarts the
child with a backoff (1 s doubling up to `restartBackoffMaxSeconds`, reset after `restartBackoffResetSeconds`). TERM /
QUIT / INT reach the child and end both. A consumer started without the supervisor runs as before, without deadlines.
The supervisor's deadline loop does no database I/O. A kill is first appended to the consumer's control event file
(`<scratchRoot>/<consumer id>.control-events`, beside the scratch directory and never emptied with it;
`DriveQueueControlEventFile`), then the control agent (the same command with `--controlAgent`, a second child) is
nudged; heartbeats go to the agent as JSON lines through a non-blocking pipe (dropped when it is full: they go stale).
The agent applies the event file at every nudge and every 2 s (kill record and ACK_KILLED in one transaction,
idempotent by the event's uuid) and removes what it applied. **The next child applies what is still pending before it
counts its predecessor's deaths**, and fetches nothing while it cannot. When the event still arrives after a death was
recorded for its lease (the store was away, the heartbeats went stale and the reaper came first), applying it corrects
that death in one transaction: the lease becomes ACK_KILLED and the job's death count drops by one, once (idempotent).
A kill in ACK therefore ends up as no death; only a job quarantined in the meantime (its count reached
`maxDeathsPerJob` before the correction) stays in `drive_failed`, retried by `--id`. The agent is bounded: its statements end after 10 s, and one that leaves an event pending
for 30 s is killed and started again (the events stay in the file). The scratch root belongs on a volume that outlives
a container restart (the pod's `emptyDir`); a pod that disappears with an unapplied ACK kill counts it once as a death
(the reaper cannot read the pod's file, and nothing is left to correct it). The render scratch directory stays 0700; a conversion gives the converter group search access
(never read) to the ancestors of its job directory (`DriveConverterIsolationService::grantConverterGroupTraversalOfAncestors()`).

**Death log** (3.7.1). The child's standard error passes through the supervisor (unchanged in the pod log) and its last
4 KiB since the child's last FETCH are kept: the job it died on, never a line of an earlier job. A child that ends with an exit code other than 0 or by a signal is logged by the supervisor at WARNING:
`[CloudDrive] drive queue consumer died: consumer <id>, queue <queue>, cause <cause>, exit code <n|->, signal <n|->,
phase <phase>, lease <id|->, job <message class> <ids|->`, with `stderrTail` (the last 1,500 printable characters) in
its context. The job is what the child announced after its HANDLE phase (a `JOB` line of the phase pipe: the short
message class and its `drive…Id` fields, e.g. `DriveDeriveBlobMessage driveBlobId=42`; never names or contents).
Causes (`DriveQueueSupervise::classifyChildDeath()`): `DECODER_TIME_LIMIT` (an ImageMagick time limit ended the
process: an older image or a host policy with a `time` resource, Previews › CPU), `KILLED` (SIGKILL: the kernel's OOM killer, the sandbox's or the container's memory limit),
`SIGNAL` (another signal, e.g. SIGSEGV), `PHP_FATAL` (a fatal PHP error such as the memory limit), `CONSUMER_ENDED`
(exit 70: the consumer ended itself before an ack), `EXIT` (any other code). A kill at a passed deadline is logged
the same way before the kill, its cause the deadline that fired: `DEADLINE_FETCH`, `DEADLINE_HANDLE`, `DEADLINE_ACK`,
`DEADLINE_IDLE`. Heartbeats are the supervisor's, not the child's: a child busy decoding never misses one, and a stale
heartbeat alone is no death (the maintenance's reaper needs the lease past its deadline as well).
`queue.handleDeadlineSeconds` stays below the transport's `redeliver_timeout` (3600 s): a row still in hand past it is
fetched again and refused as `REPLAYED`.

**Leave checks before the ack** (`DriveQueueWorkerSubscriber`): a handler that left a database transaction open, left
work for after a commit that never came, or whose fail-closed worker reset failed ends its consumer before the ack
(exit 70, lease ABANDONED, error in the issues log): the row is fetched again by a clean process. The message names
the work left waiting (`DriveAfterCommitService::describePending()`: the class and method, or a closure's class, file
and line); from 3.16.0 a transaction opened by `DriveTransactionsService::runInTransaction()` runs that work at its own
commit, so a refusal for it points at code that committed around the service. A drive message that
reaches a worker without the drive transport's receipt, or with one without a lease, ends the consumer too
(`messenger:failed:retry` among them).

**Rotating the key** (`CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS=<new>,<old>`, Keys and credentials): rows of the old key
still verify; `app:drive:queue:resign` signs them with the new key in place, keeping their identity (`uuid`,
`originUuid`, `sentAt`; `DriveQueueSerializer::encodeKeepingIdentity()`: a re-sign is no new send, so the ledger and
the maximum age still refuse a copy of a handled row). Rows held by a consumer are skipped (run it again later); rows
that verify under no key and 1.0.x rows are left as they are. Only then drop the old secret.

Settings (`queue` of `CloudDrive.Server.settings`): `maxRowBytes` 65536, `maxMessageAgeSeconds` 7 d,
`replayLedgerRetentionSeconds` 8 d, `fetchDeadlineSeconds` 10, `ackDeadlineSeconds` 10, `handleDeadlineSeconds`
(`drive_ingest` 900, `drive_ingest_bulk` 1800, `drive_render` 300, `drive_transfer` 1800; `defaultHandleDeadlineSeconds`
900), `leaseGraceSeconds` 60, `heartbeatSeconds` 5, `heartbeatStaleSeconds` 30, `maxDeathsPerJob` 3,
`restartBackoffMaxSeconds` 60, `restartBackoffResetSeconds` 600; `controlStore.schema` `drive_control`,
`controlStore.applicationCredentialsCannotReachControlServer` false (Control store role). A handle
deadline below the longest job of its queue kills healthy jobs: raise it with the converter's `timeoutSeconds`.

## Web gateway

From 2.0.0 the web pod reads no body byte of a call it has not admitted (`docker/nginx.conf`, `docker/php-fpm.conf`,
`docker/php.ini`, `app/gateway/admit.php`, `DriveAdmissionSlotFile`, `DriveGatewaySubscriber`). Per request, in order:

1. **Limits per caller** (nginx `limit_req` / `limit_conn`, key: source address and the raw `Authorization` header;
   a coarse one per source address): 429 above them. An `Authorization` header above 200 bytes is refused with 401
   before (nginx skips a limit key above 255 bytes and writes it whole to its error log; a credential is 43
   characters). The key lives in nginx's shared memory only; no log line carries it.
2. **Refusals before any body byte:** `Transfer-Encoding: chunked` 411 (nginx would buffer it), a form or multipart
   body 415, a `Content-Length` above the route's maximum 413: 1 MiB, 64 MiB on the four PUT byte routes
   (`/drive-content/uploads/content`, `/uploads/parts/{n}`, `/workingCopies/blobs/{id}/content`,
   `/workingCopies/blobs/{id}/parts/{n}`).
3. **Admission** (`auth_request` to the FPM pool `admit`, 4 children, no kernel, no database, 5 s): the credential is
   checked against `CLOUDDRIVE_SERVER_API_KEYS` (401) and a slot of the pod's slot file is reserved. No free slot: 429;
   the slot file unusable: 503 (`admit` answers 403 with `X-Drive-Refusal`, nginx maps it). Multi-tenant: the tenant
   file's credentials; a tenant waiting for its secrets 503 `TENANT_UNAVAILABLE` with `Retry-After: 10`; the platform
   credential passes for `/metrics` only (the platform view, no reserved slot). The slots are
   `pm.max_children` − 2 of the main pool (14). **Call classes** (from 3.3.0): a call that says
   `X-Drive-Call-Class: background` (a worker, a command, an agent's tool run) and every other call (interactive: a
   person waits) each keep a reserve the other class cannot take — nginx maps `$drive_slot_reserved_interactive` and
   `$drive_slot_reserved_background` (3 each; 0 = no reserve; a reserve is at most half of the slots but one) into the
   FastCGI parameters `DRIVE_SLOT_RESERVED_INTERACTIVE` / `DRIVE_SLOT_RESERVED_BACKGROUND` of the admission and the
   main pool. A 429 for no free slot carries `Retry-After: 1` and `X-Drive-Refusal: slots`. Multi-tenant, from 3.4.0:
   a tenant past the request budget of the call's class (`limits.requestsPerMinute`, `backgroundRequestsPerMinute`,
   `previewRequestsPerMinute`: Tenants › Limits) is answered 429 `REQUEST_RATE_EXCEEDED` with
   `X-Drive-Refusal: rate` and `Retry-After` until the next minute (`admit` sends `X-Drive-Refusal: rate` and
   `X-Drive-Retry-After`; nginx reads the latter with `auth_request_set $drive_retry_after` in both main-pool
   locations). `/healthz` and `/readyz` bypass the admission and run on a pool of
   their own (`probe`, 2 children, 127.0.0.1:9002): GET or HEAD only (405), no body (413, before any byte is read),
   10 requests a second per source and four at once per pod.
4. **Bind and body** (`DriveGatewaySubscriber`, first listener of the request): the admission is bound to the FPM
   child's pid (one expired after 10 s is taken again if a slot is free, else 429), then the body is read at
   64 KiB/s or faster, judged after 30 s (408 below it, or when it ends short; nginx's `client_body_timeout 10s` ends a
   read that gets nothing). `enable_post_data_reading = Off`: PHP reads no body before this step. A trickle of a few
   bytes every few seconds keeps nginx's read alive while PHP's read blocks, so that check never runs. So the slot is
   READING_BODY under a **progress rule** judged from outside by the reconcile of every admission
   (`DriveAdmissionSlotFile::judgeBodyProgress()`): the bytes the child read from its socket (`rchar` of
   `/proc/<pid>/io`) since the record's checkpoint must reach 64 KiB per elapsed second (at most the declared length)
   once 30 s have passed; then the checkpoint moves to now, else the child is ended (SIGKILL; nginx answers 502, the
   slot is freed after the spool sweep). The declared length buys no time: a 64 MiB body trickled byte by byte ends
   after one window, like a 1 KiB one. A child whose progress cannot be read is ended too (fail closed). A record
   names its child by pid **and start time** (field 22 of `/proc/<pid>/stat`): a pid FPM gave to a new child is
   another process, never judged or signalled, and the start time is read again right before every SIGKILL (PHP has
   no `pidfd`).
5. **Release:** the child's last shutdown function frees the slot once PHP has handed the last byte of the answer to
   nginx (a download larger than nginx's buffers, about 8 MiB, holds its slot while the reader is slow).

**Slot file** (`/tmp/clouddrive-gateway/slots`, records of 121 bytes from 3.0.0 (a tenant id of up to 40 characters), 122 bytes from 3.3.0 (the call class), written fresh by the entrypoint before FPM starts, **after** the spool
is emptied and checked: `admit.php --init <slot file> <slots> <spool>`; a spool that cannot be emptied stops the
container's start, exit 1; records under `flock`): a missing, short or corrupt record counts as occupied until reconciled. Before every admission, records of
admissions never bound within 10 s are freed, and a record whose pid is no live main-pool child is freed **after** every
spool file no live process holds open was deleted. A corrupt record is freed when no live child could hold it, or
after 900 s. Every write of the records is checked (from 2.0.2, `DriveAdmissionSlotFile::writeRecordsInPlace()`): all
bytes written (a short write is continued), flushed, the file cut to its records; a step that fails answers 503 (admit)
or keeps the slot held (bind, release), never an admission whose record did not reach the file. A sweep that fails (the spool directory unreadable, a file that cannot be deleted) frees no record of a
child: the capacity stays held until the spool is clean. Records are overwritten in place (never truncated first).

**Spool:** PHP keeps a read body in memory below 16 KiB and in a 0600 file `php<random>` in `upload_tmp_dir`
(`/var/lib/clouddrive/spool`) above. A killed child leaves its file behind; the reconcile above deletes it. A crashed
container leaves files of every child, and its volume survives the restart: the entrypoint deletes them all before it
writes a free slot (no request is in flight then). The volume
is sized `pm.max_children` × 64 MiB + 10 % (1152 MiB for 16 children); a host that raises `pm.max_children` raises the
volume, `DRIVE_SLOT_COUNT` (nginx) and the entrypoint's slot count with it.

**Preview lane (from 3.5.1).** A folder page loads 30–60 lazy tiles at once; on the 14 main slots (3 kept for
background calls) such a page drew 10–17 × 503 and 3–4 × 429 per load in the field. `GET /drive-content/deliveries` with
`X-Drive-Call-Class: preview` (docs/api.md 4.6), and from 3.8.0 also its issue E3
`POST /api/drive/deliveries` sent as `preview` (a location of its own, `location = /api/drive/deliveries`: before, the
issues of a page of tiles took the main slots and drew 429 `slots`, which a host answered its browser as 503), now has
a lane of its own: nginx's exact locations for the delivery reads and their issue map the header to `$drive_delivery_lane` and admits the read through `/internal/drive-admit-delivery` against
the slot file `/tmp/clouddrive-gateway/preview-slots` (`$drive_delivery_slot_count` 64 reads at once, FastCGI
parameter `DRIVE_SLOT_LANE preview`; the entrypoint writes it as the main one) and passes it to the FPM pool
`preview` (127.0.0.1:9003, `pm = ondemand`, 24 children, `memory_limit` 256M, `request_terminate_timeout` 60 s). A slot
of this lane is a read admitted, not a child: reads beyond the 24 children wait a moment in the pool's queue (a GET
has no body to hold). The lane has no call class reserves and takes none of the main lane's slots; one tenant holds at
most 75 % of its slots (`DriveAdmissionSlotFile::PREVIEW_LANE_TENANT_SHARE_PERCENT`, 48 of the shipped 64). Up to
3.13.0 the share was counted of the slots or the pool's children, whichever was fewer (18 of 24): a single tenant's
page of 40 tiles then drew 14 × 429 `slots`, although reads beyond the 24 children only wait a moment in the pool's
queue; the slots, not the children, are the bound of the lane, so the share is counted of them and the other tenants
keep a quarter (16). The access log of the shipped nginx names each refusal (`refusal=slots` or `refusal=rate` on a
429, `refusal=-` otherwise; `X-Drive-Refusal`). The credential, the delivery token and
the tenant are checked as on every route, and the read counts against the tenant's preview budget
(`previewRequestsPerMinute`, Tenants › Limits; up to 3.6.0 the interactive `requestsPerMinute`). From 3.15.0 the
lane is in the URL itself: E3 answers a derivative, a `THUMBNAIL` read and an issue sent as `preview` with
`/drive-content/deliveries/preview?token=…` (the token carries the lane, `DriveDeliveryToken::$isPreviewLane`; the
lane's path serves only such a token, else 403 `TOKEN_INVALID`, so the lane's slots and budget cannot be taken by a
download), and nginx maps `$drive_delivery_lane` from `$uri` first (`location ~ ^/drive-content/deliveries(/preview)?$`),
the header second. A host in `x-accel` mode keeps the path (its `X-Accel-Redirect` is its internal prefix + the path
after `/drive-content`), so no header has to be forwarded: in the field a host whose nginx dropped the header sent 14
of 45 thumbnail reads to the 14 main slots (429 `slots`). The access log names the lane (`lane=preview` / `lane=main`).
Without the path and the header (a URL issued before, an older client) a delivery read is interactive on the main
slots, as before; `preview` on any other path is interactive. Memory: the pool adds up to 24 children (about 40–80 MiB each for a derivative read); a pod tight on
memory lowers `pm.max_children` of `preview` (the slots may stay at 64). Alternative considered: serving the immutable
derivatives straight from the gateway (nginx reading the store) would move the token, rights and tenant checks into
nginx; the lane keeps them in PHP and was chosen as the safer one. In `x-accel` mode the host's nginx forwards the
class its PHP named as a fallback, copied in the rewrite phase: `set $drive_call_class $upstream_http_x_drive_call_class;`
then `proxy_set_header X-Drive-Call-Class $drive_call_class;` (docs/api.md 1.7; the one-line form sends nothing).

Outside the shipped nginx (tests, a kernel of your own) the FastCGI parameter `DRIVE_GATEWAY` is missing and nothing of
this applies.

## Timeouts

- **Database connect:** 3 s for the drive's scopes (`Base.Database.scopes.DEFAULT.connectTimeoutSeconds` of the
  shipped `app/config/app/Base/Database.php`, through Core's `PdoPgSqlDriver`, which also sets `PDO::ATTR_TIMEOUT`;
  libpq's `connect_timeout` alone is not applied by PDO) and for the control store. It covers the handshake: a pooler in
  PAUSE or a server that accepts and never answers fails the connect after 3 s instead of hanging. A server that answers
  and then stalls mid-query is bounded only from outside: FPM's `request_terminate_timeout` (900 s), the supervisor's
  phase deadlines, and TCP keepalives (about 30 s idle, then probes) for a dead peer.
- **Admission:** `admit` 5 s; a bound request without its full body within the rate window: 408.
- **Queue phases:** Job queue › Supervisor.

## Who calls the service (all inside the cluster)

| Caller | Routes | Credential | Token |
|---|---|---|---|
| Host PHP (client package) | `/api/drive/*` | yes | call context `X-Drive-Context` |
| Host PHP, `stream` mode and every upload | `/drive-content/deliveries`, `/drive-content/uploads/*` | yes | delivery `?token=` / upload `X-Drive-Token` |
| Host nginx, `x-accel` mode | `/drive-content/deliveries` through its `internal` location | yes (set by nginx from `CLOUDDRIVE_SERVER_API_KEY`) | delivery `?token=` |
| Sandbox transfer proxy | `/drive-content/workingCopies/*`: `PUT …/blobs/{id}/content`, `PUT …/blobs/{id}/parts/{n}`, `POST …/blobs/{id}/complete`, `GET`/`HEAD …/blobs/{id}`; no `DELETE` | yes (set by the proxy in place of the runner's `X-Transfer-Token`) | working copy `X-Drive-Token` (from the runner) |
| Monitoring | `/healthz`, `/readyz` | no | – |

The service answers paths (`/drive-content/…`); the client makes them absolute with `CLOUDDRIVE_SERVER_URL`, so
the runner receives the service's in-cluster URL and the proxy can route by `Host`. A byte call without a credential
answers 401 even with a valid token; a token works only with the credential of the host it was issued to; a
READ_ONLY credential reads bytes but writes none. Every byte answer carries `Referrer-Policy: no-referrer` and
`X-Content-Type-Options: nosniff`; refusals carry `Cache-Control: no-store`, bytes `private` with their validators.
The host's nginx block for `x-accel` is in `docs/api.md` 1.7. Network policy: admit the host's pods, the transfer
proxy and monitoring to port 8080; nothing else.

## Monitoring

- `/readyz` and `/healthz` without a credential (the web pods; `/readyz` = the drive database). The consumer pods:
  `app:drive:queue:check-control-store` as exec readiness probe, and the issue `reasonCode` of an unavailable control
  store (Job queue › Control store alerts).
- `GET /metrics` (L4, Prometheus text format 0.0.4) with a host's credential and no call context; a READ_ONLY credential
  is the monitoring's. Gauges: `drive_up`, `drive_release_info{release}`, `drive_messenger_messages{queue_name}` for
  `drive_ingest`, `drive_ingest_bulk`, `drive_render`, `drive_transfer`, `drive_failed` (waiting, 0 when empty),
  `drive_queue_oldest_age_seconds{queue_name}` for the same queues, `drive_scanner_up`,
  `drive_scanner_signature_age_hours` (absent without a date; alert above `maxSignatureAgeHours`),
  `drive_scanner_problem`, `drive_transfers_stale`, `drive_renditions_problem`; with the content index on,
  `drive_index_tasks_failed{reason_code,final}` (`final="0"`: an outage the maintenance retries),
  `drive_index_points_without_vector` (the maintenance's last count), `drive_index_heal_last_sweep_timestamp_seconds`
  and `drive_index_heal_last_pass_completed_timestamp_seconds`, `drive_index_heal_stopped_runs{reason}` (Content index › Self-healing). Suggested alerts: `drive_failed` > 0,
  `drive_index_heal_stopped_runs` > 2 (the maintenance cannot reach the search service),
  a queue whose oldest message waits too long, `drive_scanner_up == 0`, `drive_transfers_stale > 0`.
- `drive_queue_oldest_age_seconds{queue_name}`: seconds since the oldest message **ready for a consumer** became
  available, per queue; 0 when the queue has none (and before `messenger_messages` exists, like the count). Ready means
  not delivered (`delivered_at IS NULL`: a message under a lease, in progress, is not counted) and `available_at`
  reached (a message delayed into the future — a retry waiting for its backoff — is not counted). The age counts from
  `available_at`: the send for a message without delay, the end of the backoff for a retry, the move for a row in
  `drive_failed`. One grouped query (`MIN(available_at) … WHERE delivered_at IS NULL AND available_at <= now GROUP BY
  queue_name`). Unlike a count, it shows a queue that consumers no longer drain even while it stays short. Alert, e.g.:

  ```yaml
  - alert: DriveQueueOldestMessageWaiting
    expr: drive_queue_oldest_age_seconds{queue_name!="drive_failed"} > 600
    for: 5m
    annotations:
      summary: "Drive queue {{ $labels.queue_name }}: the oldest ready message waits for more than 10 minutes"
  ```

  `drive_failed` is never consumed (its rows go back with `app:drive:queue:retry-failed`), so its age only grows; alert
  on `drive_messenger_messages{queue_name="drive_failed"} > 0` instead. A bulk queue (`drive_ingest_bulk`) may get a
  higher threshold.
- `X-App-Release` on every answer PHP gives (API, byte routes, probes, metrics, errors): the image's `APP_RELEASE`,
  `dev` without one. nginx's own 502/504 and the empty 500 of a PHP fatal carry none.
- `GET /api/drive/system/status` (L1: scanner, signature age, backlog per transport, renditions, stale PREPARED
  transfers) takes a credential **and** a SYSTEM context: the host's health section reads it; a monitoring system
  without a signing key does not.
- Errors: Core's issues log on the Monolog channel `issues`; with the reference kernel's `Common.Issues` (`target`
  `stderr`, `serviceName` `clouddrive-server`) and `PLATFORM_LOGGING_WORKSPACE` set it lands in the log collector as ECS
  JSON lines with `service.name`; every other log line is JSON on stderr too (level warning).

## Tenants (multi-tenant mode)

One deployment of the service can serve several host deployments ("tenants"), each with its own database, bucket and
keys. The rest of this guide holds for both modes; this section is what multi-tenant mode adds.

**The mode is the tenant file.** `CLOUDDRIVE_SERVER_TENANTS_FILE` (a platform value) names it; without the variable the
service runs single-tenant exactly as before: the single-tenant environment (`CLOUDDRIVE_SERVER_API_KEYS`,
`PLATFORM_DB_DEFAULT_*`, the token keys) is read, no tenant code path runs, cache and lock keys are unchanged.

In multi-tenant mode:

- a credential resolves to exactly one tenant; the request, the command (`--tenant`) or the job enters that tenant
  before any database, store, cache, lock, scratch or token work, and leaves it at the end;
- nothing runs on the default database: `Base.Database.requireActiveScope` is on (Core's database scopes), so an
  access outside a tenant fails instead of reaching a database. The image's `app/config/app/Base/Database.php` turns
  it on by itself when `CLOUDDRIVE_SERVER_TENANTS_FILE` is set; a deployment mounts no database file of its own for
  it. A deployment that does mount its own copy keeps the key (`true`), or every tenant is refused (Start checks);
- every role holds the control store's login (`PLATFORM_DB_DRIVE_CONTROL_USER` / `_PASSWORD`), the web pods
  included: they read the breakers and confirm tenant identities on the control store (single-tenant web pods need
  no control-store login);
- the single-tenant variables are **refused**: a process that sees any of `PLATFORM_DB_DEFAULT_HOST`, `_DATABASE`,
  `_USER`, `_PASSWORD`, `_DIRECT_HOST`, `_DIRECT_USER`, `_DIRECT_PASSWORD`, `CLOUDDRIVE_SERVER_API_KEYS`,
  `CLOUDDRIVE_CONTEXT_PUBLIC_KEYS` or `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` serves no tenant
  (`DriveTenantContextService::REFUSED_ENVIRONMENT_VARIABLES`); remove them from the deployment;
- the control store (Control store role) holds the platform's state of every tenant: leases, deaths, the replay
  ledger, the queue states, admissions and breakers. Every row names its tenant;
- Office renditions and text merges of working copies run only in a sandbox of their own per job (Converter
  isolation › Sandbox); where the pod's runtime cannot run it they are off: a rendition is not offered, a
  conflicting text file is kept as a conflict, L1 names the reason;
- every malware scan runs in an ingest consumer (Shared malware scanner, below).

### Start checks

A process enters no tenant until all hold: the tenant file is loaded, `Base.Database.requireActiveScope` is on, the
worker monitoring (`Common.Workers.enabled`) is off, and none of the single-tenant variables above is set. Until then
every enter fails as an isolation failure (a request ends with an error, a job or command stops) naming the reason;
nothing reaches a database. Checked once per registry generation.

### The tenant file

JSON or YAML (data only: no objects, tags or constants), at most 4 MiB, `apiVersion: clouddrive.tenants/v1`:

```yaml
apiVersion: clouddrive.tenants/v1
platform:
  consumers: { drive_ingest: 3, drive_ingest_bulk: 2, drive_render: 2, drive_transfer: 2 }   # live consumers per queue
  webSlots: 14                       # FPM children the tenants share (pm.max_children - 2)
  credentials: [ { sha256: "<hex>" } ]   # the platform credential: /metrics platform view, no tenant
  retiredTenantIds: [ ]              # ids that never come back
  secretsRoot: /var/run/tenant-secrets
  platformSecretsDirectory: /var/run/platform-secrets
  reloadIntervalSeconds: 5
tenants:
  - id: tenant-a                     # [a-z][a-z0-9-]{0,38}[a-z0-9], never reused
    enabled: true
    hosts:
      - hostId: host-a               # the iss of the host's call contexts
        keys: [ { kind: NORMAL, sha256: "<hex>" }, { kind: READ_ONLY, sha256: "<hex>" }, { kind: TRANSFER, sha256: "<hex>" } ]
        contextPublicKeys: [ { kid: "<key id>", key: "<Ed25519 public key, base64>" } ]   # kid = the header's kid
    shares:
      web: { reserved: 2, burst: 6 }
      drive_ingest: { reserved: 1, burst: 2 }
    limits: { maxFileBytes: 524288000, renditionScratchBytes: 1073741824, webScratchBytes: 1073741824, requestsPerMinute: 600, backgroundRequestsPerMinute: 1200, previewRequestsPerMinute: 6000 }
    settings: { accessEventRetentionDays: 30 }      # only the allowlisted keys (DriveTenantSettingsAllowlist)
    resourceFingerprints: { database: "hmac:…", directDatabase: "hmac:…", bucket: "hmac:…" }   # app:drive:tenants:fingerprint
    retiredCredentialFingerprints: [ ]
    legacyTokenKeysUntil: null       # moving a single-tenant deployment in: its old tokens are read until then (≤ 31 days)
    sourceStores: [ ]                # named stores app:drive:import-objects may copy from (ranged reads: s3, filesystem)
```

### Skipped entries

**Each entry is checked on its own;** an invalid one is skipped with a reason (log, `drive_tenants_skipped`), the
others are served. Unknown fields, a bad id, a reserved or retired id, a setting outside the allowlist: the entry is
skipped. Across entries: a credential hash in two entries is dropped from both; a duplicate id disables every entry
with it; two entries on one database or one bucket (whatever their key prefixes) are both skipped (`SHARED_RESOURCE`); a refused
`storage/prefix` skips the entry (`INVALID_STORAGE_PREFIX`); per queue
Σ reserved ≤ consumers − 1 and burst ≤ consumers − 1 (consumers > 1), on the web Σ reserved ≤ webSlots and burst
≤ webSlots: the entries that overflow are skipped in file order (`RESERVED_EXCEEDS_CONSUMERS`,
`BURST_EXCEEDS_CONSUMERS`, `RESERVED_EXCEEDS_WEB_SLOTS`). A tenant that is not served answers 401 like an unknown
credential.

**`platform.consumers.<queue>` is 1 when the queue is not listed,** so a share with `reserved` ≥ 1 on a queue the
platform block does not list never fits (Σ reserved ≤ 1 − 1 = 0) and skips its entry (`RESERVED_EXCEEDS_CONSUMERS`).
List the queue with its live consumer count (at least Σ reserved + 1) in the same file, before or together with the
first share that reserves on it.

**Every load that skips an entry logs it** as a WARNING, one line per entry with the id (or `#<index>`), the reason code
and the detail; for a capacity reason the queue and its consumers value: `WARNING clouddrive tenants: tenant entry
<id> skipped: RESERVED_EXCEEDS_CONSUMERS, queue drive_index (platform.consumers.drive_index is 1, …)`. A file that does
not load logs `tenant file not loaded: …`. The lines appear once per pod for one set of reasons (the web pool claims
them in APCu, other processes with a marker file in the temporary directory;
`DriveTenantRegistryLoader::buildLoadWarningLines()`), not per request; a changed file that changes the reasons logs
them again.

**Check a file before the rollout:** `app:drive:tenants:check <file>` (`DriveTenantsCheck`) loads it with the same rules, against the secrets
mounted where its platform block points, and prints the entries it would serve and every entry it would skip with the
same lines; exit code 1 when one would be skipped or the file does not load. It changes nothing in the running
processes.

### Settings

`settings` of an entry overrides only the allowlisted paths (`DriveTenantSettingsAllowlist::ALLOWED_SETTINGS`):
`spaceKinds` (per kind `quotaBytes`, `maxFileSizeBytes`, `keptVersions`, `versionRetentionDays`, `trashRetentionDays`,
`label`), `typePolicies` (`allowedFamilies`, `allowedExtensions`, `allowedContentTypes`, `maxFileSizeBytes`,
`refusesContentMismatch`), `adminLinkTemplate`, `accessEventRetentionDays`, `accessEventDedupSeconds`, `systemFolders`,
`workingCopyExcludedNames`, `unfinishedUploadExpiryHours`, `officeRenditions.enabled` (can only switch them off),
`derivatives.office.enabled` (can only switch the Office pictures at upload off),
`archives.maxFiles`, `archives.maxTotalBytes`, `archives.maxSelection`, `archives.lifetimeSeconds`, `maxBytesRead`,
`asyncTransfer`. Any other path skips the entry (`SETTING_NOT_ALLOWED`). The values are data: checked by type, never
evaluated. Inside a tenant every read of these settings sees the overlay; outside a tenant the platform's values.

Platform settings of multi-tenant mode (the drive's settings file, `tenants`; never in an entry):

| Setting | Default | Meaning |
|---|---|---|
| `tenants.allTenantsChildTimeoutSeconds` | 3600 | the time one tenant's subprocess of an `--all-tenants` run may take (for `maintain` the smaller of this and its share of the round, Commands); then it is stopped (exit 124) and the next tenant starts |
| `tenants.breakerStaleServingSeconds` | 300 | how long a pod serves on the last breaker state it read while the control store cannot be read (Breaker and prober) |

### Reload

Every `reloadIntervalSeconds` the file and every secret directory are compared by digest; a change loads
again. A file that cannot be read or parsed keeps the last good registry (`drive_tenant_registry_error` 1). The file
and the secrets change at different moments: a served tenant whose changed secrets do not match its entry yet keeps
its previous generation (logged as an alert after 120 s), but only while that generation still obeys the rules across
entries and the entry is not disabled; a tenant without a previous generation answers 503 `TENANT_UNAVAILABLE` until
its secrets match.

### Secrets layout

The secrets are files, never environment values, and never named by the tenant file (no free path):

| Directory | File | Content |
|---|---|---|
| `<secretsRoot>/<id>/` | `tenant-id` | the tenant id (must equal the entry's id) |
| | `db/host`, `db/port`, `db/database`, `db/user`, `db/password` | the tenant database through the pooler |
| | `db/directHost`, `db/directPort` | the same database without the pooler (schema, locks) |
| | `storage/url`, `storage/bucket`, `storage/accessKeyId`, `storage/secretAccessKey`; optional `storage/region`, `storage/pathStyle` | the tenant bucket |
| | optional `storage/prefix` | the tenant's key prefix in its bucket (Key prefix, below); missing or empty: the bucket's root |
| | `queue/signingKey` | the MAC key of the tenant's job rows (raw or base64, a comma list during a rotation) |
| `<platformSecretsDirectory>/` | `fingerprint-key` | the HMAC key of the fingerprints (≥ 16 bytes) |
| | `token-signing-keys` | the secret the tenants' token keys are derived from (`HMAC(<kind>:<tenant>)`) |

The control store's role stays in the environment (`PLATFORM_DB_DRIVE_CONTROL_*`), as in single-tenant mode.

**Secrets are bound to the entry:** the database (through the pooler and on the direct host) and the bucket the files
point at must match the entry's `resourceFingerprints` (`database`, `directDatabase`, `bucket`;
`SECRET_BINDING_MISMATCH` otherwise), so a copied secret directory never serves another tenant's database. On its
first connection in a process each tenant database is also identified server-side (system identifier and database
OID), on the pooled connection and on a short connection to the direct host, which must reach the same database;
two tenants reaching one database, or a direct host that reaches another one or does not answer, are refused.

**Key prefix.** A bucket that holds other data of the same owner gets the drive below a prefix of its own:
`storage/prefix` (e.g. `owner/drive/`). Every object of the tenant (blobs, renditions, upload attempts, multipart
uploads) lies below it, and every listing, sweep, probe and deletion stays below it: an object outside it in the same
bucket is never listed, touched or deleted (`TenantStoragePrefixTest`). Strict form
(`DriveTenantStoragePrefix::findProblem()`): segments of letters, digits, `.`, `_` and `-`, each starting with a letter or digit
(so no `.` or `..`), single slashes between them, no leading slash, at most
`DriveTenantStoragePrefix::MAX_SEGMENTS` segments and `DriveTenantStoragePrefix::MAX_BYTES` bytes; the trailing
slash is added when missing. Anything else skips the entry (`INVALID_STORAGE_PREFIX`,
`DriveTenantRegistryLoader::REASON_INVALID_STORAGE_PREFIX`; the log names the rule). The
prefix is part of the bucket fingerprint (`resourceFingerprints.bucket`; `app:drive:tenants:fingerprint` includes it;
a tenant without a prefix keeps its fingerprint). The named store's own prefix
(`Common.ObjectStorage.stores.clouddrive.prefix`) is not applied to a tenant's bucket: a tenant's keys are its
prefix plus the drive's key.

- **No bucket for two tenants:** two entries in one bucket are both skipped (`SHARED_RESOURCE`) whatever their
  prefixes; a bucket may hold the owner's other data beside one drive tenant, never a second tenant.
- **Changing a tenant's prefix is changing its store.** Nothing is moved: with a new prefix the entry needs its new
  bucket fingerprint (until then `SECRET_BINDING_MISMATCH`), and the drive then finds none of its objects below the
  new prefix: every read of an existing file fails. Copy the objects to the new prefix first (the same relative keys),
  or treat it as a new tenant. A tenant without a prefix stays as it is; adding one later is such a
  change (the steps: Rollout / Upgrade › 3.2.0 › Adding a prefix to an existing tenant).

### Onboarding a tenant

1. Create the database and its role under the PostgreSQL rules below, and an empty bucket, or an empty key prefix in a
   bucket of the same owner that holds no other drive tenant (Secrets layout › Key prefix).
2. Mount the secret directory `<secretsRoot>/<id>/` (with `storage/prefix` for a prefix).
3. `app:drive:tenants:fingerprint <id>` prints the entry's `resourceFingerprints` from the mounted secrets (no secret
   is printed).
4. Add the entry with **`enabled: false`** (credential hashes, host id, the host's context public keys, shares,
   limits). Check the sums of the reservations against the consumers. A disabled entry is verified like a served one
   (secrets, fingerprints, no database or bucket of another entry) but serves nothing: its credentials are unknown,
   no job of it is fetched.
5. `app:drive:schema:apply --tenant=<id> --dryRun`, then without `--dryRun` (the tenant's own role on its direct host:
   tables and the tenant's job table `messenger_messages`; the dry run names the target database of each block:
   `-- target database: <database> on <host> (tenant <id>)` and `(the control store, schema <schema>)`), then
   `app:drive:store-probe --tenant=<id>`. These two commands run for a disabled entry
   (`DriveTenantCommandSubscriber::DISABLED_TENANT_COMMANDS`, `DriveTenantRegistry::findVerifiedTenant()`); every
   other command treats it as not served. The dry run's header lines: `DriveSchemaApply::buildTargetDatabaseLine()`.
6. Set `enabled: true`, then hand the host its credential and the drive URL. The host's client needs no change: its
   tokens carry the tenant (`tn`, docs/api.md › 1.5).

An entry enabled before its schema existed fails every request and job until step 5 ran, and those failures open its
breaker: after the schema apply, `app:drive:tenants:breaker-reset <id>` closes it at once (otherwise the prober closes
it after its half-open probe).

Removing a tenant: set `enabled: false` (requests 401, no polling); with the content index, run
`app:drive:index:drop --tenant=<id> --confirm` (its collection and the index's objects in its store; it runs for the
disabled entry); later remove the entry and add the id to `retiredTenantIds`.

### Moving a tenant's database

New secrets and new `resourceFingerprints`, and remove the tenant's row from the control store's `tenant_databases`
(the server identity recorded at its first connection) before the entry is reloaded. Until then the tenant is refused
(the recorded identity names another database).

### Rotation

- **Host credential:** add the new hash to the host's `keys`, let the host switch, remove the old hash; to make sure
  the old one never returns, add `app:drive:tenants:fingerprint <id> --credentialFile=<file>` to
  `retiredCredentialFingerprints`.
- **Database or bucket password:** replace the secret file; the next connection of each process uses it (the
  generation changes, open connections of the old generation are not reused).
- **Queue signing key:** `queue/signingKey` as a comma list (new first), then `app:drive:queue:resign --tenant=<id>`,
  then drop the old key (Job queue › Rotating the key).
- **Token keys:** `token-signing-keys` as a comma list (new first); tokens live at most minutes.
- **Fingerprint key:** a new `fingerprint-key` needs new `resourceFingerprints` and `retiredCredentialFingerprints`
  in every entry in the same reload.

### PostgreSQL between tenant databases

Either a cluster per tenant (closes every point below), or one shared cluster with **all** of:

- `REVOKE CONNECT ON DATABASE … FROM PUBLIC` on every database, `CONNECT` for its own role only; no tenant role with
  `CREATEDB`, `CREATEROLE`, `pg_read_all_stats`, `pg_monitor` or superuser;
- `ALTER ROLE … CONNECTION LIMIT n` and `ALTER DATABASE … CONNECTION LIMIT n` per tenant, Σ n ≤ `max_connections`
  minus the superuser and platform connections;
- `temp_file_limit` per role; `statement_timeout` and `idle_in_transaction_session_timeout` per role;
- **opaque database and role names** (`d_<hash>`, `r_<hash>`): every role can read `pg_database` and `pg_roles`;
- PgBouncer: `max_db_connections` per database, and client connections limited per database and user (or a pooler
  per tenant, or no network path from holders of tenant credentials to the shared pooler);
- size alerts per database and for the disk and WAL volume.

What remains under a shared cluster: activity counters of other databases are visible; a tenant holding its own
credentials can slow the others (I/O, WAL) and can stop the cluster (disk or WAL full, the shared lock table,
transaction-id wraparound through an old snapshot). Role timeouts are defaults it can override. If that is not
acceptable for a tenant, give it its own cluster.

**Statement timeouts of a tenant database.** The drive does not use Core's statement timeout per scope
(`DatabaseScopeConnectionValues::$statementTimeoutSeconds`, setting `Base.Database.scopes.<SCOPE>.statementTimeoutSeconds`):
its provider (`DriveTenantDatabaseConnectionProvider`) leaves it unset. Core sends that timeout as a session `SET` on
connect, and behind a transaction-mode pooler such a `SET` stays on the server connection: it reaches the next client
of that connection, and the tenant's own statements may run on another server connection without it. Core therefore
refuses the timeout for a pooled PostgreSQL scope (host or port other than the direct host and port), which is how the
drive reaches its tenant databases. The limits stay where they hold behind the pooler: the role's
`statement_timeout` (`ALTER ROLE … SET statement_timeout`, see the list above) as the general bound, and the drive's
own 3 s `SET LOCAL statement_timeout` inside the bounded transactions of entering a tenant (Job queue › Fetch
deadline), which ends with the transaction (the identity question on the direct host runs on a connection of its
own, past the pooler, opened and closed for it, with the same 3 s). Do not set `Base.Database.scopes.<SCOPE>.statementTimeoutSeconds` for a
tenant scope: on a pooled tenant every connect would fail.

### Job queue

Each tenant's jobs stay in its own database (table `messenger_messages`, signed with its own key); the consumers are
shared. A consumer asks one tenant at a time, admitted atomically for all consumers of the queue by the control store
(`tenant_admissions`): tenants below their `reserved` share first, then by least recently served among those below
their `burst`; a tenant whose breaker is open, whose queue is paused, or that already holds its burst is not asked.
The live consumers are measured: the consumers with a fresh supervisor heartbeat plus the asking one, never the
file's number. When heartbeats stop, burst work stops before reserved work.

- **Fetch deadline:** the deadline is on the database's clock. An admission that is not closed within it expires
  (`tenant_admission_ends`, one row per admission): its tenant is not asked again in that round. A failure of the
  tenant for its breaker is the supervisor's kill while the fetch ran on the tenant's database (FETCH, entering the
  tenant included: its identity question, its roles, its direct host) or deleted the handled row (ACK), counted once
  per admission or lease, also when the kill event arrives after the expiry. The consumer tells the supervisor whose
  time it spends, query by query: the time on the control store (the identity claim, the trust check's questions to
  the store — its role, its server, the roles and rights of the tenant's roles there —, the lease, the queue checks,
  the hint, the job's outcome, the breaker's bookkeeping and the admission's close, also after a failed step — the
  time stays the platform's from a failed store step to the close) is the platform's, a kill there counts for no tenant — a slow control store is never counted against a
  tenant. The enter's statements on the tenant's database (their rollback included, also after the trust check's
  questions to the store) are the tenant's time and run under a 3 s statement timeout: a slow statement fails
  there and counts for the tenant's breaker. The timeout is the server's, so a server that answers nothing at all (a
  paused pooler, a hung host) is not ended by it: the supervisor's kill at the fetch deadline ends that fetch, in the
  tenant's time, and counts for its breaker too, also on a freshly started consumer. An expiry alone charges nobody; the consumer also adds up the time its fetch spent on the
  tenant's database and closes the admission as a stall when that alone reached the fetch deadline (phases each under
  the supervisor's deadline, together past it), counted once per admission. A fetch of a tenant that finds the admission
  expired before it attached the row (the row goes back unrun) closes that admission as one stall of the tenant when
  the tenant's own measured time was the larger share of the admission's whole lifetime, measured from the request
  that admitted it (the store's admission transaction, where its deadline starts, counts as the platform's time);
  an expiry the platform's time mostly caused counts for nobody, however often it repeats.
- **Quarantine:** 3 job deaths of a tenant on one queue within the queue's window, 3 × (handle deadline + 120 s) +
  10 min, pause that tenant on that queue for 30 minutes (`tenant_queue_pauses.paused_until`, never shortened). From
  3.7.1 only the **first** death of a job (`originUuid`) counts: a job that dies again is one poison item, bounded by
  `queue.maxDeathsPerJob` and its handler's own limit (previews: `derivatives.maxProcessDeaths`, counted per picture;
  the maintenance waits for the dead job's redelivery before it sends a new job, so a poison picture costs the tenant
  one quarantine death), and never pauses the tenant's lane; three different jobs dying still do. Only
  deaths after a pause ended count towards the next (those that caused it, and jobs that were still running and died
  while it ran, do not). Other tenants are not affected. An operator who fixed the
  cause lifts it at once: `app:drive:tenants:queue-unpause <tenantId> <queue>` (platform command; the deaths that
  caused it still never count again).
- **After a pause:** a row delivered before (its consumer died) goes behind the rows never delivered
  (`DriveDoctrineConnection::REDELIVERY_DEFERRAL_SECONDS`, 3600 s past its `redeliver_timeout`, after which it goes
  first again so a backlog never starves it), so a lane coming back from a quarantine does not start with the job
  that caused it.
- **Work hints:** a sender raises its tenant's hint after its commit; the prober raises the hints of every waiting or
  redelivered job, so a lost hint costs at most one prober round.

### Breaker and prober

A tenant's breaker opens after 3 failures of its own database or store within 60 s (calls, stalled or killed
fetches, killed acks). An open breaker answers that tenant's requests 503 `TENANT_UNAVAILABLE` (with
`Retry-After`), skips its commands (`--all-tenants` exits 75 for it: `tenant <id> skipped: its breaker is open`) and
its jobs. A breaker that only reads as open because the control store cannot be read is named as such (`tenant <id>
skipped: the control store could not be read for its breaker (<error class>: <message>)`, the message without hosts,
addresses, quoted values or credentials; `DriveTenantBreakerService::describeReadFailure()`): look at the control
store's connection, not at the tenant. The state lives in the control
store; a pod trusts the state it read for 5 s. While the store cannot be read, a pod serves on the last state it read
for at most `tenants.breakerStaleServingSeconds` (300 s) after reading it, so a short control-store outage does not
take every tenant down; after that, or when it never read one, every breaker reads as open (fail closed). Consumers
admit no tenant while the store cannot be read.

A control-store stall or outage never costs a tenant: a tenant's database identity is confirmed on the control store
(when a process first enters it, on a web pool every 300 s); a store that cannot confirm it (the claim, the store's
side of the role check) is the platform's cause, counted for no breaker. The tenant's own side of that check (its
connection, its secret files) is the tenant's cause. A pool keeps serving an identity it verified before for the same
stale-serving bound beyond its 300 s. A failed read of the store is remembered for 5 s (in process and in the pool's
cache), and for 60 s after it the next read is a single flight: one request asks the store (the memo extended over
its attempt), the others answer from what is known (or 503 at once) instead of each waiting for the statement
timeout; its success ends it for the pool. **The web pool needs a
shared cache** (the image's APCu per FPM pool, or Redis) for the breaker mirror, the identity memo and that memory:
without one, every request reads the store and verifies the identity again, and a control-store outage is a 503 at
once for every tenant.

Run **one prober per deployment**, beside the maintenance loop, never in a consumer:

```bash
php app/bin/console app:drive:tenants:probe            # loops; --rounds=N stops, --parallel=8
```

Every 30 s it runs each tenant in a subprocess of its own with a 10 s deadline (entering the tenant, asking its
database, raising the work hints from one indexed row per queue, never a scan). For a tenant whose breaker is open
this is the half-open probe, run when the backoff is over (30 s doubling to 30 min): a success closes the breaker, a
failure doubles the backoff. The backoff starts over only when the probe found the database taking writes; one that
answers read-only (a standby, `default_transaction_read_only`) closes the breaker and keeps the backoff, so a database
that refuses the tenant's writes does not reopen at the first backoff forever. A closed breaker is never opened by the prober; only the tenant's own calls, fetches and
acks count.

`app:drive:tenants:breaker-reset <id>` (platform command) closes a tenant's breaker at once and clears its failures
and backoff, after the cause is fixed; web pods follow within the mirror lifetime (5 s).

### Commands

Tenant commands take `--tenant=<id>` (required in multi-tenant mode) or `--all-tenants` (`maintain`, `schema:apply`,
`store-probe`, `reconcile`: one subprocess per tenant, at most `--parallel=<n>` at once (default 1, at most 16), one
failing tenant does not stop the next; each child's output is printed when it ends, then one `tenant <id>: exit <n>`
line per tenant; the destructive options are refused there). Each child has a time budget: for `maintain` its share
of one 900 s round, planned in whole waves of `--parallel` children (900 s divided by the waves, less the 5 s stop
grace and 2 s scheduling overhead of each wave; the next run resumes where it stopped), never less than 60 s, also not
by `tenants.allTenantsChildTimeoutSeconds`, which otherwise caps it. Never more than `--parallel` children run at once:
when the waves do not fit 900 s with 60 s each (with `--parallel=1` more than 13 tenants, 67 s per wave), the round
takes as long as its waves — tenants ÷ `--parallel`, rounded up, × 67 s — and the command says so in a warning; raise
`--parallel` to shorten it. Every served tenant runs every round. The tenants start in an order rotated by the round's
number, counted in the control store (`maintenance_rounds`): each round starts one tenant further, so none is always
last (a store that cannot count it: a random start). A child past its budget gets SIGTERM at its own deadline and
SIGKILL 5 s later; the others keep their own deadlines meanwhile. For the other commands (registry order) the budget is
`tenants.allTenantsChildTimeoutSeconds`. A stopped child exits 124. Platform commands enter no tenant: `app:drive:queue:supervise`,
`app:drive:queue:check-control-store`, `app:drive:control-store:apply`, `app:drive:tenants:probe`,
`app:drive:tenants:fingerprint`, `app:drive:tenants:check`, `app:drive:tenants:breaker-reset`, `app:drive:tenants:queue-unpause`.

### Rollout

A reference deployment for Kubernetes (namespace, secrets through External Secrets, tenant file, web, consumers,
maintenance loop, prober, the platform's own clamd, network policies; placeholders only):
[`docs/examples/kubernetes-multi-tenant.yaml`](examples/kubernetes-multi-tenant.yaml).

**`/readyz` stays 503 while the tenant file holds no verified entry** (`tenants: []`, or every entry skipped): a web pod
that can serve nobody takes no traffic, on purpose. Roll the platform out with its first entry (`enabled: false` is
enough, Onboarding a tenant) or expect the web pods to stay not ready until one is there.

The order of an upgrade in multi-tenant mode: `app:drive:control-store:apply` with the control store's role (the
platform tables, the tenant tables included; the bootstrap the consumers' trust check needs), then
`app:drive:schema:apply --all-tenants --dryRun` and without `--dryRun`, then the deployments: the consumers first,
then web, the maintenance loop (`app:drive:maintain --all-tenants`) and the prober (Rollout / Upgrade › 3.0.0: a newer
web or maintenance may send a job an older consumer does not know).

### Moving a single-tenant deployment in

Its database and bucket become the tenant's (secret directory, fingerprints, `app:drive:schema:apply --tenant=<id>`
as in Onboarding). Two things do not carry over by themselves:

- **Open tokens:** set `legacyTokenKeysUntil` on the entry (at most 31 days ahead; tokens live minutes, a restore
  grant `transfer.tokenLifetimeSeconds`) and keep the deployment's former `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS`
  secret in the platform's `token-signing-keys` (a comma list: the legacy keys are derived from its secrets the
  single-tenant way, and only read, never used to sign). Only one entry may carry `legacyTokenKeysUntil`; with two or
  more, none reads legacy tokens.
- **Queued jobs:** the tenant's job rows are verified with its `queue/signingKey` derived per tenant, never with the
  single-tenant queue key: drain the queues (consumers on the old configuration until every `drive_*` count is 0)
  before the switch; a row left behind is refused into `drive_failed` (`DECODE_REFUSED`).

### Shares

`shares.<queue>.{reserved, burst}` bound a tenant's concurrent jobs per queue (Job queue, above); `shares.web` its FPM
slots at the gateway (the slot file of the pod, `reserved` kept free for it, at most `burst` held). Above its burst a
request ends 429 `TOO_MANY_REQUESTS` before its body is read.

### Limits

- **Request budgets** (counted per pod at the gateway's admission in APCu, one counter per tenant, budget and minute;
  without APCu no budget is enforced, the web share still bounds the tenant). Every request draws from exactly one
  budget, by its `X-Drive-Call-Class` (`DriveTenantRequestRate::findBudgetOfServerParameters()`):

  | Budget | Requests | Setting | Unset |
  |---|---|---|---|
  | interactive | every call that is neither of the two below (no header, `interactive`, `preview` on any other route) | `limits.requestsPerMinute` | no limit |
  | background | `X-Drive-Call-Class: background` (workers, commands, agent tool runs of the client) | `limits.backgroundRequestsPerMinute` | `requestsPerMinute` (a counter of its own) |
  | preview | a delivery read of the preview lane (`GET /drive-content/deliveries` with `preview`) and its issue E3 (`POST /api/drive/deliveries` with `preview`) | `limits.previewRequestsPerMinute` | the larger of 6000 (`DriveTenantRequestRate::DEFAULT_PREVIEW_REQUESTS_PER_MINUTE`) and `requestsPerMinute`; no limit without `requestsPerMinute` |

  Above its budget a request ends 429 `REQUEST_RATE_EXCEEDED` with `X-Drive-Refusal: rate` and `Retry-After` until the
  next minute (no free slot is `X-Drive-Refusal: slots`); the other budgets are untouched, so a folder page of tiles or
  a wave of tool runs never refuses a person's calls. **What counts:** each admitted request once. A request refused
  for its budget, for no free slot (the caller retries) or for an unusable slot file gives its count back; nginx asks
  the admission once per client request (the internal redirect to the front controller carries no `auth_request`; a
  host in `x-accel` mode makes one request of the service per delivery). A preview costs two requests (E3 and the
  delivery: one tile of a folder page of 200 is 2 of the 400), the byte routes (`/drive-content/*`, the sandbox
  runner's restores and saves included) count like every other call of their class. The content index's embedder
  backfill and every other consumer job make no gateway request and count against nothing. Sizing: a drive screen
  loads up to ~200 tiles per folder page (400 preview requests); interactive and background are sized for the calls
  of the people and the agents of the whole host (every user and worker of one tenant shares them).
  **The class is the caller's claim:** a tenant may send any of its calls as `background`, or any delivery read and
  its E3 as `preview`; that only moves the call into another budget of the same tenant (never another tenant's), and
  `preview` on any other route is interactive. The effective ceiling of a tenant is therefore the sum of its three
  budgets.
- `limits.maxFileBytes` caps a tenant's file (a space's own maximum is capped by it); the ingest reads at most that
  many bytes from the store.
- `limits.renditionScratchBytes`: the tmpfs of each of the tenant's rendition jobs (Converter isolation › Sandbox);
  without it `officeRenditions.sandboxScratchBytes`.
- `limits.webScratchBytes`: Scratch, below.

### Scratch

A process reserves its bytes in `<temp>/drive/.reservations` (one file per process, `<bytes> <tenant>`, under a lock
shared by the pod) before it writes them; a dead process's reservation is dropped. Every byte counts once: a process
holds the larger of its reservation and what its temp directories (`<temp>/drive/<tenant>/<pid>`) hold now, since the
bytes it writes under its reservation are part of it. Three checks, apart
(`DriveTenantContextService::reserveScratchBytes()`): the configured room `ingest.localScratchBytes`
(`DriveBlobsService::findConfiguredScratchBytes()`; every tenant's processes count), the free space of the temp file
system (only reserved bytes not written yet count against it: the written ones are no longer free; the up-front
check of an ingest takes the smaller of both, `DriveBlobsService::findPodScratchBytes()`) and, in a web pod,
the tenant's `webScratchBytes` (only the tenant's own processes and files count; another tenant's never fill it). A
directory that disappears while it is measured (a job of another process that ended) counts as what was found of it,
never as an error; a reservation that cannot be made is a refusal (`NOT_MERGEABLE`, `UNAVAILABLE`), never an
exception. Every download of an object to scratch (the ingest's copy for
a scan, the picture facts of a streamed ingest, an import's copy) is reserved first and stops one byte past the size
that was checked; a write that does not take every byte (a full disk) fails the job instead of leaving a short file.
Blob bytes are copied to scratch only in ingest consumers, render consumers and console commands, never in a web
process: archives stream from the store. A rendition reserves its source and the largest PDF before it downloads; a
text merge (web) reserves its three texts and its largest result, and is refused (`NOT_MERGEABLE`) when the pod or the
tenant's `webScratchBytes` (the room of its temp files in one web pod) has less room left.

### Sizing

- Per queue: live consumers ≥ Σ reserved + 1. Consumers below that (pods lost) break the bounds; alert on
  `drive_consumers_reservation_deficit{queue_name} > 0` (platform view of `/metrics`, next to `drive_consumers_live`).
- `webSlots` = `pm.max_children` − 2; Σ `shares.web.reserved` ≤ `webSlots`.
- The control store grows with the jobs of all tenants (Control store sizing applies to the sum).
- clamd: Σ live ingest consumers ≤ `MaxThreads` − 1.

### Monitoring

`/metrics` with the platform credential (the file's `platform.credentials`; through the shipped gateway too) is the
platform view: `drive_up`,
`drive_tenants_served`, `drive_tenants_skipped`, `drive_tenant_registry_error`, and per tenant (label `tenant`) only
the platform's own facts: `drive_tenant_up` (served and breaker closed; 0 also for a skipped entry),
`drive_tenant_breaker_open`, `drive_tenant_queue_due`, `drive_tenant_jobs_running`, `drive_queue_paused` (with
`queue_name`; a quarantine is also logged as a WARNING when it starts), `drive_tenant_bookkeeping_failures_total`
(`operation` `hint_empty`, `hint_work`: a queue hint not written; its jobs wait for the prober's next round); per
queue `drive_consumers_live` and `drive_consumers_reservation_deficit` (no sample while the control store cannot be
read). No number
is read from a tenant database there, and no scanner detail. A tenant credential gets the tenant view: the usual
gauges of its own database, without a tenant label. `/api/drive/system/status` shows a tenant no shared scanner
detail.

### Shared malware scanner (clamd)

One clamd serves every tenant. Before the first tenant goes live, and after every change to clamd's image or config:

- [ ] `DisableCache yes` in `clamd.conf`. With the cache on, a scan of bytes another tenant uploaded before answers
      faster than a cold scan; the timing tells a tenant whether someone else holds the same file. Check with
      `clamconf | grep DisableCache` inside the clamd container.
- [ ] clamd accepts connections only from the ingest consumer pods (`drive_ingest`, `drive_ingest_bulk`). Use a
      NetworkPolicy: no web pod, no render pod, no other namespace. In multi-tenant mode every scan runs in an ingest
      consumer. A rescan from the web is queued (docs/api.md D3), and a scan attempted in a web process is refused and
      recorded as FAILED.
- [ ] clamd has no egress except its signature mirror. The signature CDN has no fixed addresses: run an in-namespace
      mirror (freshclam with `ScriptedUpdates no` + a read-only HTTP server; clamd's PrivateMirror setting) as the only pod with
      internet egress, or an egress proxy limited to the mirror hostnames (`docs/examples/kubernetes-multi-tenant.yaml`).
- [ ] Σ live ingest consumers (`drive_ingest` + `drive_ingest_bulk`) ≤ clamd `MaxThreads` − 1, so a scan never waits
      for a thread.
- [ ] `StreamMaxLength` and the scan limits are the same for every tenant, at least the largest `maxFileBytes` of
      a tenant (Malware scan › Large files). A file above the scanner's limit is blocked `SCAN_TOO_LARGE` as in
      single-tenant mode.

A tenant sees only the outcome of a scan (`stateReasonCode` `SCAN_INFECTED`, `SCAN_FAILED`, `SCAN_TOO_LARGE`, …) and a
generic text. The signature name and clamd's reply go to the platform log only.

## Content index

The search by content (`inContent=true` on C3 and C4; docs/api.md 4.16): the text of PDFs, text, Markdown, code and CSV
(Office and OpenDocument once the installed Core has its document text extraction) cut into passages, each passage
with words (a sparse vector, BM25-like, made in PHP) and meaning (a dense vector of the embedder) in a search service
(Qdrant). PostgreSQL stays the truth: the index holds no rights and no text; every hit is accepted by PostgreSQL before
it is shown (the caller's spaces, trash, system folders, filters, the file's current version). Off by default.

**Pieces.** The search service (Qdrant 1.10 or later: named dense + sparse vectors, `/points/query/groups`), an
embedder inside the cluster (any OpenAI-compatible `POST /v1/embeddings`; below: Embedder), the
queues `drive_derive` (the text of a blob) and `drive_index` (the index jobs), the table `DriveIndexTasks` and
`poppler-utils` in the image (`pdftotext`). Example manifests: `docs/examples/kubernetes-content-index.yaml`.

**Embedder.** Qwen3-Embedding-0.6B (1024 dimensions, the query instruction as `queryPrefix`, no document prefix),
served by Ollama (llama.cpp, Q8_0) with **4 threads pinned** (`PARAMETER num_thread 4` in a derived model; without it
llama.cpp starts a thread per host core and ignores the CPU limit: 100 times slower). Measured on CPU (4 cores, 4 GiB,
arm64; 30 passages German and English, 40 queries of which 20 near misses and across languages):

| Model / server | R@1 base / hard | R@5 | query p50 / p95 | 16 passages of 1200 characters | memory |
|---|---|---|---|---|---|
| Qwen3-Embedding-0.6B / Ollama Q8_0 | 1.00 / 0.90 | 1.0 | 73 / 97 ms | 13.5 s | 1.1 GiB |
| Qwen3-Embedding-0.6B / TEI 1.10.1 (float32) | 0.95 / 0.90 | 1.0 | 445–1011 / 1138 ms | 92 s | 2.4 GiB (`--max-batch-tokens 2048`, else OOM in 4 GiB) |
| bge-m3 / TEI 1.10.1 | 0.95 / 0.95 | 1.0 | 69 / 107 ms | 21 s | 3.7 GiB |
| EmbeddingGemma-300M / TEI 1.10.1 (768 dimensions) | 0.95 / 0.95 | 1.0 | 115 / 144 ms | 15 s | 2.5 GiB |

The quality is a tie on this sample; Qwen3 on Ollama is the fastest and the smallest. TEI runs Qwen3 slowly on CPU;
where the server must be TEI, EmbeddingGemma (`queryPrefix` `task: search result | query: `, `documentPrefix`
`title: none | text: `, `dimensions` 768) is the fallback. The numbers are arm64; measure once on an amd64 node
after the rollout (`app:drive:index:status` shows the backlog, a query must stay under `queryTimeoutSeconds`). A
backfill embeds about one passage per second on 4 cores: 10,000 files of 5 passages take about 14 hours.

**On a CPU-only node** the embedder can be far slower than that: field data of a starved node with 4 CPUs showed 23–30 s
for a batch of 16 passages and later 41–44 s for a batch of 8 (about 5 s per passage). The defaults hold there:

- **Index batches** of 8 passages (`embedder.batchSize`) with a timeout derived from the batch size when
  `embedder.timeoutSeconds` is not set: 8 s per passage, at least 30 s (`DriveContentIndexSettings::deriveEmbedderTimeoutSeconds()`;
  64 s for 8). An explicit `timeoutSeconds` always wins, also below the derived value. A batch that times out is sent
  once more in two halves before the job fails (`DriveContentIndexService::embedBatchRetryingInHalvesOnTimeout()`).
- **Batches bounded by time:** from the measured seconds per passage the next batch holds only what fits
  `embedder.maxBatchSeconds` (15 s), at least one passage (`DriveContentIndexService::findBatchSizeForTime()`): at 5 s
  per passage the batches are 3 passages, so a query on the same embedder waits behind 15 s at most. The last measured
  figure is kept per embedder (its URL and embedding profile, the same for every tenant) across files: by the worker
  itself and for 600 s in the cache for the other workers (`DriveContentIndexService::findKnownSecondsPerPassage()`,
  `DriveContentIndexService::rememberSecondsPerPassage()`), so a file's first batch is sized from it too (3.6.0; before,
  a file's first batch could take 25 s). With no figure at all, the first batch holds
  `DriveContentIndexService::FIRST_BATCH_SIZE_WITHOUT_MEASUREMENT` (4) passages.
- **A large file never holds the queue:** one `drive_index` job embeds at most `maxPassagesPerTaskRun` (64) passages of
  a file, and stops starting batches after `maxSecondsPerTaskRun` (60); the vectors made so far are stored next to the
  blob (the file's `.index-embeddings-<profile>.json`), the file's task goes back to `PENDING` with a new job at the
  end of `drive_index` (`DriveIndexTasksService::requeueTask()`), and the other files and tenants get their turns
  between the slices (with `freshFirst` the task waits behind the waiting tasks of its priority and every task of a
  higher one; without it, behind every job in the queue). With `factsFirst` (default) the file is searchable by name and words after its first job and its
  vectors are owed by a task of scope `CONTENT` (below: Throughput under a backlog; from 3.15.4 a file indexed again
  keeps the vectors of its unchanged passages in that first job, › No vector twice); with `factsFirst: false` the index
  is written only when every passage has its vector (no half file is searchable), as up to 3.9.x. `0` indexes a file
  in one job, as before 3.5.1; under a credential that may not write derived objects a file is also indexed in one
  job.
- **Query vectors on a lane of their own:** a search embeds its query once per request (whatever the number of spaces),
  with one attempt and never a retry, within `embedder.queryTimeoutSeconds` (6 s) and the meaning deadline
  `meaningDeadlineMilliseconds` (1500 from 3.8.0, 4000 before; the smaller of the two bounds the call). Past the deadline the search answers by
  words and names with `meaningSkipped` and `meaningSkippedReason` `DEADLINE`, never an error; the same query then
  skips the meaning for 30 s (no pile of query requests at a busy embedder). A query vector is cached 600 s per tenant,
  query and query prefix. From 3.15.2 the first query after `meaningColdAfterIdleSeconds` (300, Ollama's `keep_alive`;
  0 = off) without an answered query vector, or after the cache lost the time (a restart), waits up to
  `meaningColdDeadlineMilliseconds` (6000) once: the model loads instead of answering `DEADLINE`
  (`DriveContentIndexService::isQueryEmbedderCold()`, `DriveContentIndexService::QUERY_EMBEDDER_LAST_ANSWER_KEY_PREFIX`,
  `DriveContentIndexSettings::$meaningColdAfterIdleSeconds`, `DriveContentIndexSettings::$meaningColdDeadlineMilliseconds`,
  defaults `DriveContentIndexSettings::DEFAULT_MEANING_COLD_AFTER_IDLE_SECONDS`,
  `DriveContentIndexSettings::DEFAULT_MEANING_COLD_DEADLINE_MILLISECONDS`).
  No background warm-up: a pod start or a probe would not see an embedder restart, a timed embed every few minutes
  would keep a model loaded that nobody uses.
- **Keep queries responsive during a backfill:** Ollama with `OLLAMA_NUM_PARALLEL=2` (a query runs beside a batch;
  `docs/examples/kubernetes-content-index.yaml`), or a second, query-only embedder for the web pods:
  `PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL` (the query vectors go there, the index jobs keep
  `PLATFORM_CLOUDDRIVE_EMBEDDER_URL`). It must serve the **same model with the same settings** (`embedder.model`,
  `dimensions`, the same quantisation and server): the same model and settings give the same vector space, so its
  query vectors compare with the stored passage vectors. Another model, dimension or quantisation is another vector
  space and silently ruins the meaning ranking; the prefixes (`queryPrefix`, `documentPrefix`) are applied by the
  service, not the embedder.

- **Points without meaning vectors:** `app:drive:index:fill-missing-vectors [--dryRun] [--limit=10000]
  [--format=json]` counts the tenant's points without a dense vector (`factsPointsWithoutVector`,
  `contentPointsWithoutVector`) and writes an index task for every file that has one (`queuedFiles`), so its points
  get their vectors: after an embedder was added to a tenant that indexed words only, or after an embedder outage.
  Needs Qdrant 1.13 or later (`has_vector`); without a document embedder it counts only. Multi-tenant: `--tenant=<id>`
  or `--all-tenants`. From 3.14.0 `app:drive:maintain` queues such files itself, a few per run (› Self-healing); the
  command does all at once.
- **Embedder and one-word queries across languages:** Qwen3-Embedding-0.6B is multilingual, but a single German word
  against an English description stays weak (measured: "auge" to pictures described as "eye" 0.30–0.36, to an unrelated
  note 0.32; "eye" to them 0.54–0.56). The quality cut keeps such hits near the best meaning but cannot tell them from
  noise. `qwen3-embedding:4b` separates them (same queries: 0.48–0.50 against at most 0.35); it is another embedding
  profile (`embedder.model`, `dimensions` 2560): reindex with `app:drive:index:reconcile` after the change.

**Throughput under a backlog.** The cost of the index is the embedder's CPU for the passages' meaning vectors; words
(sparse vectors) are made by the service itself and cost nothing at the embedder. Measured with Ollama 0.40,
Qwen3-Embedding-0.6B Q8_0 in a container limited to 4 CPUs (arm64; amd64 vCPUs of a shared node are typically 2 to 3
times slower):

| | |
|---|---|
| a passage of 1200 characters | 300–360 tokens; 0.55–1.15 s of the 4 cores (52–56 passages a minute, about 310 tokens/s) |
| the facts of a file (path, name, description, tags, caption) | about 40 tokens, 0.1 s |
| a batch of 8 passages | 8.6–9.2 s; the field's 3–19 s per request is this batch on slower or shared cores |
| batch 1 / 2 / 8 | the same passages a minute (49–56): llama.cpp embeds the inputs of a request one after another; a batch only makes a query wait longer behind it |
| `num_thread` 4 / 8 / 2 at a CPU limit of 4 | 56 / 20 / 30 passages a minute: more threads than the CPU limit is 2.6 times slower |
| `OLLAMA_NUM_PARALLEL` 2 with two index consumers | 56 a minute (no gain), each batch twice as long; it only lets a query in between |

**Getting a space fully vectorised first.** Passages without a meaning vector (`pointsWithoutVector` of
`app:drive:index:status`; after an embedder outage, a backlog, or vectors dropped before 3.15.4) are found by their
words only until their file's `CONTENT` task runs. Nothing needs an operator: the self-healing queues 15 ×
`heal.vectorsRatePerMinute` of their files per maintenance run at backfill priority (0), in the order of the search
service (no order by space), each file's `NODE` task writes its words and owes its passages to a `CONTENT` task
(backfill: −15), and those run oldest first, at most `maxPassagesPerTaskRun` passages per run before the task goes back
to the end. The rate is the embedder's: count about 50 passages per minute per 4-CPU embedder pod (› Embedder), so 33k
passages take about 11 hours. A space that must be complete first (a demo, a check before a release, a tenant's main
space): `app:drive:index:reindex --nodes=<the space's root folder id>` without `--now`: every file below gets an
operator task (40) and its `CONTENT` task 25, ahead of every backfill and every change; `drive_index` runs them. A file
whose points carry their vectors keeps them (3.15.4), so only the owed passages cost the embedder. Watch
`contentIndexPendingFileCount` of a search in the space (`docs/api.md` 4.16.1) go to 0. A count that stays still while
the tenant's tasks are RUNNING is the queue's order, not a fault: check the tasks of the space with
`SELECT "scope", "priority", "state", "attempts", count(*), min("updated") FROM "DriveIndexTasks" WHERE "driveSpaceId" = <id> GROUP BY 1, 2, 3, 4`
(an `updated` in the future with attempts is a back-off of a transient failure). For more throughput raise
`shares.drive_index` first (next paragraph). `--now` runs the tasks in the command's process instead, for a few files.

**More index throughput: the tenant's share first.** A tenant runs at most its `shares.drive_index` burst of index jobs
at once; a tenant without an entry gets burst 1 (`DriveTenantShares::DEFAULT_BURST`): ONE `drive_index` job per
tenant, whatever runs beside it. A second embedder pod and more consumers then bring that tenant nothing (seen in the
field during a backlog). Raise in this order: 1. `shares.drive_index`
of the tenant (`reserved` / `burst`, rule Σ reserved ≤ consumers − 1 and burst ≤ consumers − 1, › Tenants ›
Shares), 2. the embedder pods (each serves about one job's batches at a time, see the table above), 3. the
`drive_index` consumers (at least burst + 1). Check with `app:drive:index:status`: RUNNING tasks of the tenant at its
burst while the embedder pods idle means the share is the limit.

Up to 3.9.x every run of a file embedded its facts again (twice for a new text file), a new version embedded every
passage again, and a file of 400 passages cost 400 passage vectors (6–16 minutes of the embedder) before it was
searchable at all, in the queue's order: a backlog of old files held every new upload. From 3.10.0:

- **Fresh first** (`freshFirst`): every task has a priority — an operator's reindex 40, a change 20 (upload, new
  version, rename, move, description, tags, trash; a text or OCR result and a machine caption of the file's blob),
  the passage vectors a change owes 5, a backfill 0 (reconcile, a space indexed again, `fill-missing-vectors`, the
  files of an older text without a change of their own past `freshHours`), the vectors a backfill owes −15. A
  `drive_index` job runs the most urgent waiting task (highest priority, then the longest waiting), not the one it was
  sent for; the jobs in the queue still cover every waiting task. A retried task keeps its back-off. Tenants keep
  their shares of the consumers as before (`DriveTenantQueueSelector`): the priority orders the tasks within a tenant.
- **Facts first** (`factsFirst`): a file's task writes its facts (with their vector; from 3.15.0 without it while the
  document embedder refuses, the vector then owed to the `CONTENT` task) and every passage by its words in one job: the file is found by name and words within seconds of its text. That job makes no passage vector; from 3.15.4 it
  writes a passage with the vector it already has (in the index for the same text, or stored next to the blob, › No
  vector twice), so a file indexed again (a reindex, the self-healing sweep, a text derived again) keeps its meaning;
  up to 3.15.3 such a file was found only by its words until its `CONTENT` task came. The passage vectors still
  missing follow in a task of scope `CONTENT` 15 below the file's task, at most `maxPassagesPerTaskRun` and `maxSecondsPerTaskRun` per job, the
  points written again after each. A backlog of 5,800 files becomes searchable by words in the time of 5,800 facts
  (about 0.1–0.3 s of the embedder each), before any passage vector.
- **Words during an embedder outage**: the facts' vector never holds up the words. When the document embedder refuses
  or fails the facts' call (`EMBEDDER_UNAVAILABLE`, not a slow answer), the file's task still writes its facts and every
  passage by their words, counts no attempt, and owes the facts' vector to the file's `CONTENT` task too (the points
  without a vector are what the self-healing counts). The failure starts a pause of 15 s per embedder URL and profile
  (`DriveContentIndexService::DOCUMENT_EMBEDDER_FAILURE_PAUSE_SECONDS`, `DriveContentIndexService::isDocumentEmbedderPaused()`,
  `DriveContentIndexService::pauseDocumentEmbedderAfterFailure()`, cache key `DriveContentIndexService::DOCUMENT_EMBEDDER_FAILURE_PAUSE_KEY_PREFIX`; logged once per pause): within it a file's task
  sends no vector request at all, and a `CONTENT` task waits.
- **Short back-off for transient causes**: a task that meets the embedder or the search service not answering
  (`DriveIndexTask::TRANSIENT_REASON_CODES`: `EMBEDDER_UNAVAILABLE`, `ENGINE_UNAVAILABLE`, the embedder's pause
  included) is put back by `DriveIndexTasksService::deferTask()`: PENDING, no attempt counted, never FAILED for it,
  no retry of the queue; due again after 15 s, 30 s, then every 60 s (`DriveIndexTask::TRANSIENT_RETRY_DELAYS_SECONDS`,
  `DriveIndexTasksService::findTransientRetryDelaySeconds()`; no other job takes it earlier), its put-backs in a row
  in `lastErrorCode` (`EMBEDDER_UNAVAILABLE (deferred 3)`, `DriveIndexTask::DEFERRAL_MARKER`). The pause keeps the
  retries from asking the embedder more than about once in 15 s, so a long outage costs a few cheap jobs per task and
  minute, and every owed task has run within about a minute after the embedder answers again: a file uploaded during
  an outage has its words at once and its vectors about a minute after the recovery, with no command. The 30 minutes
  of `stalePendingTaskMinutes` stay for lost jobs only (below: Lost jobs). Up to 3.14.0 the file's task failed as a whole (a new file was
  found by its name, not by a word of its text), each failure counted an attempt (in the field about 90 failures in 6
  minutes), and a task tried once waited for the stale rule of the maintenance (up to 45 minutes).
- **Queue compaction** (`DriveIndexTasksService::compactIndexQueue()`, every `app:drive:maintain` run before the
  lost jobs, and `app:drive:index:compact-queue [--dryRun] [--limit=100000] [--format=json]`; answers
  `DriveIndexQueueCompaction`): of the undelivered `drive_index` jobs, those whose task no longer exists and those of a
  RUNNING or FAILED task are deleted (a running task sends its own next job), and of a PENDING task's jobs one is
  kept: the earliest still delayed (the job of its back-off), else the earliest. Each job's task id is read by the
  queue's codec (`DriveQueueJsonCodec::decode()`, as a consumer reads it); a job that does not decode and one younger
  than `DriveIndexTasksService::QUEUE_COMPACTION_SETTLING_SECONDS` (60 s: its task may not be committed yet) are kept.
  Read in batches of `DriveIndexTasksService::QUEUE_SCAN_BATCH`, deleted in batches of
  `DriveIndexTasksService::QUEUE_COMPACTION_DELETE_BATCH`, at most `DriveIndexTasksService::QUEUE_COMPACTION_DEFAULT_LIMIT`
  per run (the line `content index queue: … deleted (… of tasks gone, … of tasks not PENDING, … duplicates)`); never a
  job a consumer took meanwhile. Up to 3.15.1 the queue kept every job: on a field drive 57,303 undelivered jobs for
  about 1,450 waiting tasks (41,314 of tasks long done, 14,531 duplicates of the stale runs up to 3.15.0).
- **Lost jobs** (`DriveIndexTasksService::dispatchStaleTasks()`, every `app:drive:maintain` run): a RUNNING task
  untouched for `stalePendingTaskMinutes` lost its worker and gets a new job. A PENDING task untouched as long is lost
  when no undelivered `drive_index` job of its own waits (`DriveIndexTasksService::findTaskIdsWithWaitingJob()`, the
  task id read by the codec; a delayed job of a back-off counts; `DriveIndexTasksService::countLostPendingJobs()` counts
  them). Counted per task, not as the difference of waiting tasks and jobs: duplicates of one task hide no lost one of
  another. The lost ones go most urgent first: highest `priority`, then the longest untouched (at most 1000 per run).
  A task put back for its back-off (`updated` ahead) is never taken. Tasks reset from RUNNING or FAILED get their jobs
  in the same call and are not taken twice. `app:drive:index:reconcile` and `provision` take every FAILED and waiting
  task, but a RUNNING one only when it is untouched for `stalePendingTaskMinutes` (the `$runningStaleMinutes`
  argument): a task a live worker processes is never reset; of the PENDING ones they take only those without a
  waiting job, without the wait. Without the job table (`messenger_messages`, transport `drive-doctrine`) every
  waiting task counts as lost.
- **A job of a task gone or no longer PENDING** ends at once: with `freshFirst` the job takes the most urgent waiting
  task instead (two indexed queries; nothing waiting: no work), without it the claim of its own task finds none.
- **Priority and the queue order:** with `freshFirst` (the default) a job does not run the task it was sent for but
  the most urgent waiting one, so a person's change is taken by the next job a consumer fetches, however many jobs
  wait before its own; no job needs to overtake. The limit: a task retried by the queue after a failed attempt
  (`attempts` > 0) runs only through its own job, which the Doctrine transport serves by `available_at`, behind every
  job already due; the compaction keeps that line short. Jobs are not sent with an earlier `available_at`: the
  transport's order is shared by every job and a back-dated job would also overtake the back-offs of other tasks.
- **No vector twice** (`reuseVectors`): the facts keep their vector while their text is the same (a reconcile or a
  caption-less change costs no embedder call); a passage takes the vector stored next to its blob (also after a change
  of `chunk.maxPerFile`), of the file's previous version (only the changed passages of a new version are embedded),
  or of the same passage earlier in the file. From 3.15.4 also the vector the passage has in the index now (by the
  point's `denseInputSha256`, the profile and the embedded text; `DriveIndexPointPayload::$denseInputSha256`) and,
  after the text was derived again, the vector of the same passage in the blob's object: a file indexed again (a
  reindex, the self-healing sweep, a text derived again) keeps its meaning while its task runs instead of being
  found only by its words until its CONTENT task comes. Passages written before 3.15.4 carry no hash: a file indexed
  again whose vectors object is missing (a credential that may not write derived objects) or was made from an earlier
  text before 3.10.0 (no `inputSha1`) embeds its passages once more in its `CONTENT` task, as up to 3.15.3 (passages ×
  about 0.5–1 s of embedder CPU, › Throughput under a backlog), and carries the hash from then on. Nothing queues files for the missing hash (no sweep,
  reconcile or upgrade step looks for it); the load comes only with files that run again anyway.
- **A cap per file** (`chunk.maxDensePerFile`, 64): the first 64 passages (about 70,000 characters) get a meaning
  vector, the rest of a long file is found by its words only (marked `isDenseSkipped`, never counted as missing by
  `fill-missing-vectors`). A file costs the embedder at most about 65 vectors, 1–2 minutes on 4 cores. 0 = every
  passage. Vectors already stored are kept whatever the cap.

The time a backlog takes: (files + Σ min(passages, `maxDensePerFile`)) ÷ passages a minute. 5,800 files of 10
passages on an embedder doing 25 a minute: about 42 hours for every vector, but every file searchable by words within
the first hours, and a new upload, text or caption indexed within a minute, whatever waits.

**Operating the embedder for throughput** (index jobs only; queries are separate below):

1. `num_thread` = the CPU limit, never more. A limit of 8 with `num_thread 8` gives up to about twice the passages a
   minute (llama.cpp scales below linear; measure with `app:drive:index:status` before and after).
2. More throughput = more cores: a second embedder replica (4 CPUs, `num_thread 4`, `OLLAMA_NUM_PARALLEL=1`, the same
   model and settings) behind `PLATFORM_CLOUDDRIVE_EMBEDDER_URL` and `drive_index` with 2 replicas roughly doubles it.
   More `drive_index` consumers than embedder slots only queue at the embedder. **More embedder replicas need a
   matching `drive_index` burst per tenant (burst ≤ consumers − 1):** a tenant without `shares.drive_index` has burst
   1, so only one index job of that tenant runs at a time, whatever the replicas and consumers; set
   `shares.drive_index: { reserved: …, burst: 2 }` (or more) in the tenant file, within burst ≤ consumers − 1 (else the
   entry is skipped, `BURST_EXCEEDS_CONSUMERS`; Skipped entries, above).
3. `OLLAMA_NUM_PARALLEL=2` adds no throughput; for queries during a backfill prefer a query-only embedder
   (`PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL`, 1–2 CPUs: a query is about 40 tokens).
4. `embedder.batchSize` 2 keeps the passages a minute and lets a query on the same embedder wait about 2 s instead of
   9 s behind an index batch.
5. Never change `chunk.characters`, `chunk.overlapPercent`, `embedder.model` or `dimensions` while a backlog drains:
   each is a new embedding profile and makes every vector again. The overlap of 15 % costs about 15 % more tokens.
6. To check chosen files or a folder at once (a captioned folder, an OCR result):
   `app:drive:index:reindex --nodes=<id>[,<id>…] [--now] [--maxSeconds=600]` — without `--now` their tasks get the
   operator's priority and the next job takes them; with `--now` the command runs them itself (files below a named
   folder and their passage vectors included) and reports what is left. A named node's PENDING task runs whatever its
   attempts and back-off (a failed attempt in the queue's retry, a task put back for an outage); up to 3.15.2 `--now`
   skipped such a task and answered `0 tasks run … nothing left.` A task that fails again in the command is not run a
   second time there (it waits for its back-off and counts as left); the files below a named folder run when due. A file whose text is not read yet gets its
   words when `drive_derive` delivers it (also ahead of the backlog).

`app:drive:index:status` shows `pendingChangeTasks` and `oldestChangeTaskAgeSeconds` (how long a new upload waits;
seconds, not hours, with `freshFirst`) beside the backlog, and `pendingContentTasks` (files searchable by words whose
vectors are owed).

**Settings** (`CloudDrive.Server.settings.contentIndex`, per tenant through the tenant file: `contentIndex.enabled`,
`contentIndex.depthRules`, `contentIndex.defaultDepth`):

| Key | Default | Meaning |
|---|---|---|
| `enabled` | false | the switch; off = no task is written, the search answers by name (`inContent` unsupported) |
| `engine` | `none` | `qdrant` |
| `collectionPrefix` | `drive` | collection of a tenant: `<prefix>_<tenant id>_a` (`default` in single-tenant mode) |
| `embedder.adapter` | `none` | `openAiCompatible` (or `fake` in tests); `none` = words only |
| `embedder.model`, `dimensions` | `qwen3-embedding:0.6b`, 1024 | what the embedder serves; a change is a new embedding profile (reindex) |
| `embedder.queryPrefix` / `documentPrefix` | Qwen3's web search instruction (3.15.2) / empty | the model's prompt format; a changed `queryPrefix` needs no re-embedding (the query side only, outside `DriveContentIndexSettings::getEmbeddingProfileKey()`; the query vectors are cached per prefix). Measured on the 40 labelled pairs and 12 word-like queries (names, numbers, file names; `tests/Evaluation/MeaningSearchEvaluationTest.php`, 0.6B): "Given a web search query, retrieve relevant passages that answer the query" 19/20 right files at rank 1 and 9/12 words, the earlier "a search query in any language, retrieve files whose name, description or text match it" 17/20 and 5/12, no instruction 4–7/20 |
| `embedder.leavesCluster` | false | an embedder outside the cluster makes no document vectors (a file's text never leaves the cluster) |
| `embedder.batchSize` | 8 | passages per call of an index job (16 up to 3.5.0) |
| `embedder.timeoutSeconds` | not set: derived, 8 s per passage of a batch, at least 30 s (64 s for 8) | one call of an index job; a number set here always wins; a batch that times out is sent once more in two halves (30 up to 3.5.0) |
| `embedder.maxBatchSeconds` | 15 | seconds one index batch may take: the next batch is cut to the measured seconds per passage (at least 1); 0 = by count only |
| `embedder.queryTimeoutSeconds` | 6 | one attempt of a query vector (3 up to 3.5.0); bounded by `meaningDeadlineMilliseconds` |
| `maxPassagesPerTaskRun` | 64 | passages one `drive_index` job embeds for one file; the rest in later jobs, queued again behind the tasks of its priority (`freshFirst`) or the queue; 0 = whole file |
| `maxSecondsPerTaskRun` | 60 | seconds one job spends embedding (checked between batches); the rest in later jobs; 0 = no limit |
| `factsFirst` | true | a file's task writes facts and passages by their words at once (from 3.15.4 with the vectors they already have, `reuseVectors`), the missing vectors follow in a task of scope `CONTENT`; false = as up to 3.9.x |
| `freshFirst` | true | a job runs the most urgent waiting task (operator 40, change 20, their vectors 5, backfill 0, its vectors −15); needs the priority column, else the queue's order |
| `freshHours` | 24 | a text or caption of a file changed within these hours counts as a change |
| `reuseVectors` | true | facts keep their vector while their text is the same; passages take the vectors of the blob (from 3.15.4 also of its object made from an earlier text, passage by passage), the previous version, an identical passage, or (3.15.4) the vector the index holds for the same text (`denseInputSha256`) |
| `chunk.maxDensePerFile` | 64 | passages of a file that get a meaning vector; the rest by words only (`isDenseSkipped`); 0 = every passage |
| `meaningDeadlineMilliseconds` | 1500 (4000 up to 3.7.x) | the meaning part of a search; past it: words and names, `meaningSkipped`; the names never wait for it |
| `factsMeaningScoreFloor` | 0 (0.5 up to 3.7.x) | an extra floor for a file found only by the meaning of its facts; 0.5 dropped every one-word cross-language hit (Qwen3-Embedding-0.6B gives "auge" against a picture described as "eye" about 0.33) |
| `denseScoreThreshold` | 0.25 (0.35 up to 3.7.x) | the engine's floor of meaning candidates; the quality cut decides which are hits |
| `denseSearch.hnswEf` / `denseSearch.oversampling` / `denseSearch.exact` | 512 / 3.0 / false (3.15.6) | how the meaning candidates are searched (`DriveContentIndexSettings::$denseSearchHnswEf`, `DriveContentIndexSettings::$denseSearchOversampling`, `DriveContentIndexSettings::$isDenseSearchExact`; defaults `DriveContentIndexSettings::DEFAULT_DENSE_SEARCH_HNSW_EF`, `DriveContentIndexSettings::DEFAULT_DENSE_SEARCH_OVERSAMPLING`; on the query `DriveIndexQuery::$denseHnswEf`, `DriveIndexQuery::$denseOversampling`, `DriveIndexQuery::$isDenseExact`, sent as the engine's `params` by `DriveQdrantContentIndex::buildDenseSearchParams()`): the breadth of the graph search and how many times the candidates are taken by the int8 copy of the vectors and ranked again by the full ones (rescore). 0 = the engine's default, as up to 3.15.5: it ranked by the int8 copy only and lost the best passage of a query far from every file (top-1 as an exact search 100/120 on 60k passages; 120/120 with 512 / 3, p95 6.6 ms); a small collection the engine scans in full (no graph yet) compared by the int8 copy as well: a full scan is not exact, only the rescore or `exact` compares with the full vectors. `exact: true` compares every candidate with the full vectors (p95 12 ms there, more with vectors on disk): for a check, not for production |
| `qualityCut.enabled` | true | weak hits are left out and counted (`belowCutCount`); `includeBelowCut=true` answers them marked |
| `qualityCut.meaningMinScore` / `meaningRelativeMargin` | 0.37 (0.32 up to 3.15.4) / 0.05 | a meaning-only hit needs this similarity and at most this much below the search's best meaning similarity (of the `MEANING` hits and the hits holding every word; from 3.15.3 not of `SOME_WORDS`, translation or description hits, `DriveContentSearchService::MEANING_RELATIVE_REFERENCE_RANK_CLASSES`); then the `MEANING` hits above the cut are the closest ones (`DriveContentSearchService::markMeaningCutBySimilarity()`: no `MEANING` hit above the cut is less similar than one below it) |
| `qualityCut.minWordCoverage` / `maxWordCoverageGap` | 0.5 / 0.25 | a hit holding some of the query's content words needs this share and at most this much below the best share |
| `qualityCut.meaningUncertainMinSpread` / `meaningUncertainBestScoreFloor` | 0.15 (0.1 up to 3.15.4) / 0 (3.10.0) | a search with only meaning hits keeps them above the cut only when the best stands this share above the fifth best meaning candidate and reaches the floor; else all go below the cut and the answer says `isMeaningUncertain` (`docs/api.md` 4.16.1; from 3.15.3 only while the best is below `meaningUncertainKeepMinSimilarity`, at or above it `isMeaningUncertain` is a signal beside hits above the cut; from 3.15.5 the closest `MEANING` hit stays above the cut as a guess, `meaningUncertainGuessHits`); 0 = that check off; raise the floor for your embedder, above `meaningMinScore` |
| `qualityCut.meaningUncertainKeepMinSimilarity` | 0.48 (3.15.3) | a weak spread empties the answer (from 3.15.5: down to `meaningUncertainGuessHits` marked guesses) only while the best meaning similarity is below this; at or above it the meaning hits keep the normal cut and `isMeaningUncertain` is a signal only (`DriveContentIndexSettings::$meaningUncertainKeepMinSimilarity`, default `DriveContentIndexSettings::DEFAULT_MEANING_UNCERTAIN_KEEP_MIN_SIMILARITY`). Why: a wider scope holds more near-equal files, so the spread alone hid in all places a question's answer at 0.51 that its space showed; a best of 0.40, or 0.46 among 32 candidates as close, still answers "nothing certain". 0 = the spread always empties (before 3.15.3); calibrated for Qwen3-Embedding-0.6B with its query instruction, set it anew for another embedder |
| `qualityCut.meaningUncertainGuessHits` | 1 (3.15.5) | below `meaningUncertainKeepMinSimilarity` a weak spread keeps this many of the closest `MEANING` hits above the cut as a guess (`isMeaningUncertain` true) instead of none (`DriveContentIndexSettings::$meaningUncertainGuessHits`, default `DriveContentIndexSettings::DEFAULT_MEANING_UNCERTAIN_GUESS_HITS`): a hidden right file costs more than a guess marked as one; 0 = none (up to 3.15.4). The calibration of 0.37 / 0.15 / 1 / 0.48 is replayed in `DriveMeaningCutReplayEvaluationTest` over recorded answers (16 of 20 right files on top above the cut, foreign queries at most one marked guess; the same from 0.37 to 0.38 and a spread of 0.13 to 0.2) |
| `qualityCut.translationUnderstoodMinSimilarity` | 0 (3.15.3; 0.5 in 3.15.2) | a translation hit above the cut (it holds the translated term as whole words; above 0 also with at least this similarity: the field's 13 tooth pictures for "zahn" reached 0.49 at best) makes the query a word understood: no `didYouMean` ("zahn" with "tooth" pictures at 0.60 is no typo of "zahl"; `DriveContentSearchRun::hasStrongTranslationHitsAboveCut()`, `DriveContentIndexSettings::$translationUnderstoodMinSimilarity`, `DriveContentIndexSettings::DEFAULT_TRANSLATION_UNDERSTOOD_MIN_SIMILARITY`) |
| `qualityCut.meaningFloor` / `meaningBesideWordsMinSimilarity` / `meaningBesideNamePrefixMaxLetters` | 0 (0.48 in 3.15.1) / 0 / 5 (3.15.0) | the meaning thresholds by cosine similarity (`DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut()`): a `MEANING` hit below `meaningFloor` lies below the cut, and when none is left above it the answer says `isMeaningUncertain`; beside a file found by the query's own words (a literal class) a `MEANING` hit needs `meaningBesideWordsMinSimilarity`; a one-word query of at most `meaningBesideNamePrefixMaxLetters` letters that names files (`EXACT_NAME`, `NAME_PREFIX`: "lernk") keeps no `MEANING` hit. `meaningFloor` is off by default from 3.15.2: with the shipped embedder (`qwen3-embedding:0.6b`) right and wrong meaning answers overlap (40 labelled field pairs: right 0.33–0.65, the best wrong 0.25–0.52; the best single floor, 0.39, keeps 88% right; `tests/Evaluation/MeaningSearchEvaluationTest.php`), so the answer's order (`MEANING` by similarity) decides, not a cut; it never touches `TRANSLATED_WORDS` or word hits. How the floor applies is `qualityCut.meaningFloorMode` (3.15.2): `FIXED` (default, `meaningFloor` for every hit), `RELATIVE` (a hit needs `meaningFloorMin`, 0.4, and at most `meaningFloorMargin`, 0.06, below the answer's best `MEANING` hit), `TEXT_LENGTH` (the floor rises with the file's text from `meaningFloorShortText`, 0.4, to `meaningFloor` at `meaningFloorFullTextCharacters`, 2000: short paraphrases of short files score low, a fog horn's one-paragraph file at 0.4256; the length is stored with each passage from 3.15.2, `DriveIndexPointPayload::$textCharacters`, and for older points known only when the text ended in its first passage, `DriveIndexPointPayload::findTextCharacters()`; unknown: `meaningFloor`); `DriveContentIndexSettings::findMeaningFloorOfHit()`, `DriveContentIndexSettings::MEANING_FLOOR_MODES`, `DriveContentIndexSettings::$meaningFloorMode`, `DriveContentIndexSettings::$meaningFloorMin`, `DriveContentIndexSettings::$meaningFloorMargin`, `DriveContentIndexSettings::$meaningFloorShortText`, `DriveContentIndexSettings::$meaningFloorFullTextCharacters`; modes `DriveContentIndexSettings::MEANING_FLOOR_MODE_FIXED`, `DriveContentIndexSettings::MEANING_FLOOR_MODE_RELATIVE`, `DriveContentIndexSettings::MEANING_FLOOR_MODE_TEXT_LENGTH`, defaults `DriveContentIndexSettings::DEFAULT_MEANING_FLOOR_MIN`, `DriveContentIndexSettings::DEFAULT_MEANING_FLOOR_MARGIN`, `DriveContentIndexSettings::DEFAULT_MEANING_FLOOR_SHORT_TEXT`, `DriveContentIndexSettings::DEFAULT_MEANING_FLOOR_FULL_TEXT_CHARACTERS`; `meaningFloor` 0 switches `FIXED` and `TEXT_LENGTH` off (`RELATIVE` has its own minimum). It is model-specific: with another embedder, or to tune, read `meaningSimilarity` per hit and `bestMeaningSimilarity` / `meaningSimilarityAtRank5` on the answers of known wrong and right meaning hits, then set each between them (`DriveContentIndexSettings::$meaningFloor`, `DriveContentIndexSettings::$meaningBesideWordsMinSimilarity`, `DriveContentIndexSettings::$meaningBesideNamePrefixMaxLetters`; defaults `DriveContentIndexSettings::DEFAULT_MEANING_FLOOR`, `DriveContentIndexSettings::DEFAULT_MEANING_BESIDE_WORDS_MIN_SIMILARITY`, `DriveContentIndexSettings::DEFAULT_MEANING_BESIDE_NAME_PREFIX_MAX_LETTERS`); 0 = off |
| `qualityCut.meaningBesideWordsMinShare` | 0.9 (3.11.0) | beside a file found by its words (name, text, caption, translation, description) a `MEANING` hit stays above the cut only with this share of the best similarity of those files; when none of them has a similarity, only when the meaning hits stand apart (`meaningUncertainMinSpread`); 0 = off |
| `qualityCut.translationsBesideNameHits` / `translatedOnlyMaxHitsAboveCut` | false / 10 (3.11.0) | translation hits (`TRANSLATED_WORDS`, terms matched as whole words, a term of several words needs all of them) go below the cut beside a file found by its name (`EXACT_NAME`, `NAME_PREFIX`; true keeps them); without a name or all-words hit at most this many stay above it, the best first (0 = no cap) |
| `qualityCut.someWordsMaxHitsAboveCut` | 5 | hits holding only some of the query's words (`SOME_WORDS`) beside a hit of any other class above the cut (meaning included): the best this many stay above it (`DriveContentSearchService::markSurplusSomeWordsHitsBelowCut()`, `DriveContentIndexSettings::DEFAULT_SOME_WORDS_MAX_HITS_ABOVE_CUT`, `DriveContentIndexSettings::$someWordsMaxHitsAboveCut`; 0 = no cap) |
| `chunk.characters` / `overlapPercent` / `maxPerFile` | 1200 / 15 / 400 | passages |
| `maxSourceBytes`, `extractionTimeoutSeconds` | 50 MB, 60 | larger files get no text |
| `maxExtractedTextBytes`, `maxExtractedPages` | 16 MB, 1000 | a PDF's text is read from `pdftotext` up to these (the process is stopped at the byte cap, its error output discarded); the text read so far is kept |
| `ocr.enabled`, `ocr.languages` | true, `deu`, `eng` | OCR of PDF pages without a text layer (below; tenant overlay: switch, languages) |
| `ocr.maxPages`, `ocr.maxDocumentSeconds`, `ocr.pageTimeoutSeconds` | 20, 300, 60 | pages OCR reads per document (tenant overlay: lower only), the time of one document and of one page; the pages read before a cap are kept |
| `ocr.resolutionDpi`, `ocr.minTextLayerCharacters` | 200, 20 | the page pictures tesseract reads; a page with fewer characters of text layer is read by OCR |
| `captions.enabled`, `captions.maxCandidatesPerPage` | true, 200 | machine captions of pictures (below; tenant overlay: switch); K19's page |
| `depthRules`, `defaultDepth` | SHARED → `facts`, `content` | per place (`spaceKind`, `audience`, `rootFolder`): `off`, `facts` (name, path, description, tags), `content` |
| `nameWeight` / `contentWeight` | 1.5 / 1.0 | the fusion of names and content |
| `taskMaxAttempts`, `stalePendingTaskMinutes` | 5, 30 | a task is FAILED after its attempts (from 3.15.0 the embedder or the search service not answering counts none: the task waits with a short back-off, › Throughput under a backlog; a FAILED task of an outside cause is retried by the maintenance, › Self-healing); a task whose job was lost (RUNNING, or PENDING without an undelivered `drive_index` job of its own, from 3.15.2 counted per task) untouched this long gets a new job from `app:drive:maintain`, most urgent first (› Throughput under a backlog › Lost jobs) |

**Search settings** (`CloudDrive.Server.settings.search`, 3.10.0, search release 2; `docs/api.md` 4.16.1): `queryLanguages`
(de, en; English is always read; per tenant `search.queryLanguages`) — the languages whose type and time words
`recognizeFilters` reads; `spelling.enabled` (true; per tenant), `spelling.minWordSimilarity` (0.5),
`spelling.minWordLength` (4) — `didYouMean` / `autoCorrect` from pg_trgm on the names (no schema step: pg_trgm is
already required); `meaningMatchDeadlineMilliseconds` (300; 0 = off) — the matched sentence of a meaning hit;
`furtherMatchesPerHit` (3; 0 = off; from 3.15.2 cut from the text the passage was read from, no index query: one per
page took up to 1.1 s in the field, the cut takes about 2 ms per hit at 500 KB of text; a hit found by meaning only gets
none; the searched words as one accent-folded pattern, `DriveContentSearchService::buildFoldedTokensPattern()`,
`DriveContentSearchService::findPatternWordRanges()`, at most `DriveContentSearchService::MAX_FURTHER_MATCH_PLACES`
places read, other pages first and never across a page border, `DriveDocumentText::findPageOfOffset()`,
`DriveDocumentText::findPageStartOffset()`, `DriveDocumentText::findPageEndOffset()`);
`furtherMatchesBudgetMilliseconds` (300, 3.20.0, `DriveContentSearchService::DEFAULT_FURTHER_MATCHES_BUDGET_MILLISECONDS`;
0 = only from the texts the passages read) — the time the further matches may spend reading the stored texts of hits
whose passage came from its window (up to `passageTextMaxBytes` each, all at once; from 3.20.2 after the windows, never
beside them, for the first `DriveContentSearchService::FURTHER_MATCH_TEXTS_PER_PAGE` (5) such hits, on the connections
the windows opened); a text not read in time costs its
hit the further matches only (`skippedStages` `FURTHER_MATCHES`); `passageHitsPerPage` (20, `DriveContentSearchService::DEFAULT_PASSAGE_HITS_PER_PAGE`,
`DriveContentSearchService::findPassageHitsPerPage()`; 0 = every hit) — the hits of a page that get their passage
(a hit past them carries `passageOmittedReason` `PAGE_LIMIT`): from 3.20.0 each reads its passage's window (about 1 to
4 KiB of the stored text, named by its index point); a point written before reads its stored text from the object storage (until
3.16.1 whole: 50 passages of "hand" took 800 to 1130 ms; the cutting itself is under 1 ms per document up to 500 KB,
about 3 ms at 2 MB, so the reads are the cost); `passagesBudgetMilliseconds` (1000, 3.16.1,
`DriveContentSearchService::DEFAULT_PASSAGES_BUDGET_MILLISECONDS`; 0 = no passage is read) — the time a page's
passages may spend reading their texts, all reads at once; the reads still running then are cancelled and their hits
come without a passage (`passageOmittedReason` `BUDGET`, `skippedStages` `PASSAGES`), never dropped; a request's
`deadlineMilliseconds` shortens it (passages end 300 ms before the deadline); lower it where the bucket is slow;
`passageTextMaxBytes` (524288 = 512 KiB, 3.16.1, at least 65536 = 64 KiB,
`DriveContentSearchService::DEFAULT_PASSAGE_TEXT_MAX_BYTES`) — the bytes of a hit's stored text read for its passage
(a ranged GET) where its index point names no window (written before 3.20.0), and for further matches; a passage past
them is left out (`passageOmittedReason` `READ_CAP`);
`passageReadHttpVersion` (`"1.1"`, `DriveDocumentTextService::DEFAULT_PASSAGE_READ_HTTP_VERSION`,
`DriveDocumentTextService::findTextReadHttpVersion()`) — the HTTP version of those reads: each read on a connection of its
own, side by side; over HTTP/2 (the HTTP client's choice for https, kept with `"store"` =
`DriveDocumentTextService::PASSAGE_READ_HTTP_VERSION_OF_STORE`: the store's `httpVersion`) every read of a page shares
one multiplexed connection and waits behind the others' bytes (a page of twenty long texts can miss the budget so);
`enrichmentBudgetMilliseconds` (1500; 0 = no budget) — a search whose ranking took that long answers without further
matches, matched sentences, `placeCounts` and `facets` (null: the screen hides them); the page's passages, further
matches and sentences do not count against it (`DriveContentSearchPage::$enrichmentMilliseconds`). An own `DriveContentIndex` still implements `findFurtherPassagesOfNodes()` (an empty set is a valid answer; from
3.15.2 the search no longer calls it: further matches come from the stored text). The parameters reach a screen through mgamadeus/ddd-clouddrive 2.10.0 or later; query translation
(`translatedTerms`) runs in the host.

**Platform values and secrets:** `PLATFORM_CLOUDDRIVE_QDRANT_URL`, `PLATFORM_CLOUDDRIVE_QDRANT_API_KEY` (or a tenant's
own `contentIndexToken` file in its secret directory), `PLATFORM_CLOUDDRIVE_EMBEDDER_URL`,
`PLATFORM_CLOUDDRIVE_EMBEDDER_API_KEY` (when it wants one). Web pods and the two consumers need them; the maintenance
loop needs the search service's URL and key too (it reads points from 3.14.0). From 3.15.7 it also creates a missing
collection with that key: a key that may read and write points but not create collections (a key scoped to the
collection, a read-write key without the management right) leaves the collection missing, and every run logs a warning
and tries again. With such a key run `app:drive:index:provision` once with a key that may create collections (then
`app:drive:index:reconcile`); the maintenance needs nothing more after that. Optional on the
web pods: `PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL` (a query-only embedder with the same model and settings; above).

**Search latency.** Every search answers its stages as `Server-Timing` (`understand`, `spaces`, `run`,
`spelling`, `folders`, `placeCounts`, `facets`, `total`, and the content run's phases `content-names`, `content-embed`,
`content-index`, `content-translated`, `content-accept`, `content-rank`, `content-passages`, `content-further`,
`content-sentences`); a search of `DriveSearchService::SLOW_SEARCH_MILLISECONDS` (1000) or more logs the same line as a
warning (`[CloudDrive] search took … ms`; the header is set from the request attribute
`DriveRequestSubscriber::ATTRIBUTE_SERVER_TIMING`). All spaces are ONE index query (a filter on the space ids, never one query
per space) with ONE query vector per request (cached per tenant, profile, query instruction and query for 600 s); the words and the
meaning ranking are sent at once. With `placeCounts` or `facets` the page run ranks 400 candidates once and the counts
and facets reuse it (before: one more run of 400 for each; `DriveContentSearchRun::$candidateLimit`,
`DriveSearchService::isRunComplete()`). The places are counted widest first: a folder search cuts its space's count
from the run of every space when that run saw every candidate (`DriveContentSearchService::findRunOfSpaces()`,
`DriveContentSearchService::markQualityCutOfRun()`, `DriveSearchService::isSameIdSet()`; a question's run keeps `DriveContentSearchRun::$isQuestion` for that cut), one run less (a folder
search spent up to 970 ms on two counting runs); a space search still runs one for every space. Past `search.enrichmentBudgetMilliseconds`
(`DriveContentSearchService::DEFAULT_ENRICHMENT_BUDGET_MILLISECONDS`, `DriveContentSearchService::isEnrichmentBudgetSpent()`)
the enrichments are left out; the ranking and the quality cut always run. The passages read their stored texts within
`search.passagesBudgetMilliseconds` and up to `search.passageTextMaxBytes` each (3.16.1,
`DriveContentSearchService::findPassagesBudgetMilliseconds()`, `DriveContentSearchService::findPassageTextMaxBytes()`,
`DriveDocumentTextService::findTextsOfBlobsWithinDeadline()`): `content-passages` stays below the budget whatever the
store does; hits whose text came too late carry `passageOmittedReason` `BUDGET`. From 3.20.0 a hit whose index point
names its passage's window (`DriveIndexPointPayload::hasPassageWindow()`, `DriveTextPassageWindow`) reads only those
bytes of the stored text (`DriveDocumentTextService::readPassageWindowsWithinDeadline()`,
`DriveContentSearchService::addPassageFromWindowRead()`; the same passage, page, line and OCR mark as from the whole
text, `DriveDocumentText::findPassageInWindow()`); a window whose bytes changed since (the text was derived again)
gives no passage until the file is indexed again. Their further matches read the whole text within
`search.furtherMatchesBudgetMilliseconds` (`DriveContentSearchService::findFurtherMatchesBudgetMilliseconds()`,
`DriveContentSearchRun::$isFurtherMatchTextNotReadInTime`), from 3.20.2 only after the windows: `content-passages`
is the windows alone (the slowest window, at most the passages' budget), `content-further` the further matches' texts
of the first `DriveContentSearchService::FURTHER_MATCH_TEXTS_PER_PAGE` (5) word hits within their own budget plus the
cutting. Every read of a round ends at its own deadline and the reads that ended are kept
(`DriveDocumentTextService::readPassagesOfPageWithinDeadlines()`, `DriveDocumentTextService::readTextObjectRangesWithinDeadlines()`,
`DriveDocumentTextService::readUrlByteRangesWithinDeadlines()`). The reads go over ONE HTTP client per store
(`DriveDocumentTextService::findTextReadHttpClient()`, up to `DriveDocumentTextService::MAX_PARALLEL_TEXT_READS` (32)
connections, keyed by tenant, generation, endpoint, bucket and HTTP version: `DriveDocumentTextService::buildTextReadHttpClientKey()`):
the further matches and a second search of the same request reuse the windows' keep-alive connections instead of
setting up new ones (a PHP-FPM worker closes them with the request). 3.20.1 read windows and texts in one round; on
a store where a new connection costs 0.3 to 0.5 s no window came in time. A store without HTTP URLs (filesystem) reads
one after another, each read skipped once its deadline passed.
`PASSAGES` in `skippedStages` means an item shown without its passage for the time. Measured on an S3-compatible store behind an emulated 50 ms
first byte and 1 MB/s per connection, 20 hits: 580 ms reading the texts' starts (512 KiB each), 65 ms reading the
windows (about 750 bytes each); locally 50 ms and 7 ms. A request's `deadlineMilliseconds`
shortens the budget and skips the enrichments past it (`DriveContentSearchService::enableSearchDeadline()`,
`DriveContentSearchService::isSearchDeadlineSpent()`, `DriveSearchService::findDeadlineMillisecondsOfRequest()`). The answer names what it left out
(`skippedStages`: `DriveSearchService::SKIPPED_STAGE_MEANING`, `DriveSearchService::SKIPPED_STAGE_FURTHER_MATCHES`,
`DriveSearchService::SKIPPED_STAGE_MEANING_SENTENCES`, `DriveSearchService::SKIPPED_STAGE_PLACE_COUNTS`,
`DriveSearchService::SKIPPED_STAGE_FACETS`, `DriveSearchService::SKIPPED_STAGE_PASSAGES`; the page's own in `DriveContentSearchPage::$skippedStages`) and carries the
`Server-Timing` value as `searchTimings` (for a host route that does not pass the header on). A search without words (filters only) lists every match, newest
change first (files, then folders), without ranking, translation, correction or meaning, and answers `orderedBy`
`MODIFIED` (`DriveSearchService::ORDERED_BY_MODIFIED`). Facets of a type or time filtered search count from the page
run's own candidates, ranked once more without those filters (`DriveContentSearchRun::$unfilteredRun`; `DriveSearchService::hasTypeOrTimeFilter()`, `DriveSearchService::buildListQueryWithoutTypeAndTime()`). A file that
holds all the words only in a passage of a code or markup file ranks right after the translation hits
(`DriveContentSearchService::findRankClassOrder()`, `DriveContentSearchService::isCodeOrMarkupPassageHit()`,
`DriveContentSearchService::MARKUP_TEXT_EXTENSIONS`, `DriveContentSearchService::MARKUP_TEXT_CONTENT_TYPES`). The spelling-correction
run, the place counts and the facets reuse the page run's query embedding (`DriveContentSearchRun::$queryEmbedding`):
one embedder call per request. Inside a rank class a file found by its facts comes before one found in a passage, a
code or markup file's passage last (`DriveContentSearchService::findMatchedPartOrder()`; for word hits: `MEANING` hits
are ordered by `meaningSimilarity`, from 3.15.3 a code passage too). A host translation that is
the query spelt right ("lernkarten" for "lernkartne") is searched as the correction
(`DriveSearchService::findSpellingOfTranslatedTerms()`); a word of a translation recognised as a filter leaves it.
Place counts over all spaces reuse the searched spaces and their system-node rights (`DriveSearchService::countSearchPlaces()`,
no second read); a passage's text is joined once per stored text (`DriveDocumentText::getJoinedText()`) and its line counted
on the bytes (`DriveDocumentText::findLineOfOffset()`). The query embedder:
- one attempt, never a retry, within `meaningDeadlineMilliseconds` (1500); past it the search answers by words and
  names (`meaningSkippedReason` `DEADLINE`) and the same query skips the embedder for 30 s;
- a refusal or failure (4xx, 5xx, no connection) answers by words at once (`EMBEDDER_UNAVAILABLE`) and pauses the
  query embedder for every query for `DriveContentIndexService::QUERY_EMBEDDER_FAILURE_PAUSE_SECONDS` (15), the cause
  logged once (`[CloudDrive] the query embedder failed …`; cache key `DriveContentIndexService::QUERY_EMBEDDER_FAILURE_PAUSE_KEY_PREFIX`);
- no empty text is ever sent (`DriveOpenAiCompatibleTextEmbedder` refuses it before the request);
- without `PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL` query vectors go to the index embedder and wait behind its batches:
  logged once an hour (`DriveContentIndexService::QUERY_EMBEDDER_SHARED_LANE_LOGGED_KEY`).
Ollama logs a call the service aborted at its deadline as `400` with the elapsed time (a query at 1.5 s, the matched
sentences at 300 ms): such 400s are the service's own deadlines, not bad input. The matched-sentence step (up to 32
sentences of the page in one call to the query embedder) pauses for `DriveContentSearchService::MEANING_SENTENCES_PAUSE_SECONDS`
(300; `DriveContentSearchService::MEANING_SENTENCES_PAUSE_KEY_PREFIX`) after a call past its deadline, logged once: an aborted call still occupies a single-slot CPU embedder. Give the
query embedder its own CPU (a request of at least one core; a query is about 40 tokens) or set
`meaningMatchDeadlineMilliseconds` to 0.

**Tenant isolation.** One collection per tenant; on top, every point carries `tenantId` and every query, count and
delete of the adapter (`DriveQdrantContentIndex`) has the must-condition `tenantId = <active tenant>` first; a hit naming
another tenant is dropped. An adapter without a tenant cannot be built.

**How it stays current.** A change writes its task in the change's transaction (`DriveIndexTasks`: one row per space, node
and scope while work is owed); the job (`drive_index`) brings the node's points in line: a file's `FACTS` point and,
at depth `content`, one `CONTENT` point per passage; a trashed or purged file, a file in a system folder or in a place
of depth `off` loses its points; a folder writes the tasks of the files below it. A missing text is asked for on
`drive_derive`, which writes the tasks again when it is done. The text (`<storageKey>.index-text.json`) and the
passage vectors per embedding profile (`<storageKey>.index-embeddings-<profile>.json`) lie next to the blob and are
deleted with it: a rebuild buys no vector twice. Nothing is written under a READ_ONLY credential, without the table or
while the switch is off.

**Deletes.** Nothing of the index outlives what it was made of:

| Delete | Points (vectors, passages) | Stored text and vectors (`<storageKey>.index-*`) |
|---|---|---|
| a file trashed | its points, by its task | stay while the version can be restored |
| a file or version purged (trash emptied, retention, K-route purge) | its points, by its task | with the blob (`DriveBlobsService::deleteDerivedObjects()`) |
| a space erased (K8) | every point of the space, by the SPACE task of SPACE_ERASED | after the commit, with each blob's other derived objects (`DriveMaintenanceService::deleteDerivedObjectsOfErasedSpace()`) |
| a tenant removed | `app:drive:index:drop --tenant=<id> --confirm` drops its collection | the same command deletes every `.index-` object in its store (`DriveContentIndexService::deleteStoredIndexObjects()`) |

The classes behind it: the skill's `references/code-map.md` (Services, Entities and value objects).

The points' delete runs on `drive_index` seconds after the change; while the search service is down it waits and runs
when it answers (a hit PostgreSQL does not accept any more is never shown meanwhile).

**Rollout** (per tenant; `--tenant=<id>` or `--all-tenants`):

1. The search service and the embedder (manifests above); the image of this release (poppler-utils, tesseract-ocr
   with its German and English data).
2. `app:drive:schema:apply`: the table `DriveIndexTasks` (additive).
3. Consumers `drive_derive` and `drive_index` (one each; multi-tenant: `platform.consumers` in the tenant file).
4. The env of the URLs and keys; the settings `contentIndex.enabled: true`, `engine: qdrant`,
   `embedder.adapter: openAiCompatible`.
5. The collection and a task for every file: from 3.15.7 the next `app:drive:maintain` does both by itself (below,
   › Self-healing, step 0). For an immediate start: `app:drive:index:provision` (the collection; idempotent), then
   `app:drive:index:reconcile` (a task for every file; `--spaceId` for one space). `app:drive:index:status` shows the
   tasks, whether the collection answers (`collectionAvailable`, `collectionDimensions`) and, while it does not, what to
   do (`collectionHint`).

**Without the search service, the embedder or the table** the drive works as before: uploads and changes never wait
for the index; the search answers by name and names `inContent` unsupported (search service missing) or answers by
words and names with `isMeaningSearchAvailable: false` (embedder missing); never an error. Tasks wait and are
dispatched again (from 3.15.0 after 15 s, 30 s, then every 60 s, no attempt counted, never FAILED for the outage; ›
Throughput under a backlog); the maintenance heals what an outage left (below); `app:drive:index:reconcile` fills in everything
at once.

**Self-healing.** After an outage of the embedder or the search service nothing needs an operator: every
`app:drive:maintain` run (`DriveIndexHealingService::runHealing()`, after the stale tasks) does, per tenant:
0. **A missing collection** (from 3.15.7; the content index is on, the search service answers that the tenant's
   collection does not exist): provisioned as `app:drive:index:provision` does
   (`DriveIndexHealingService::provisionMissingCollection()`, through `DriveContentIndexService::provisionTenant()`),
   then a task for every file as `app:drive:index:reconcile` writes them; the run says
   `content index healing: the missing collection provisioned, <n> files queued` and logs one INFO line naming the
   tenant. A search service that does not answer gets no attempt (the run stops with `ENGINE_UNAVAILABLE` as before);
   a refused creation (a key without the right to create collections) is logged as a warning and tried again by the
   next run; a dry run says `provision the missing collection and queue every file`. An existing collection is never
   dropped or created again: one whose dense vectors have another size than `contentIndex.embedder.dimensions` is only
   said (`DriveIndexHealing::$collectionDimensionsProblem`, a warning, `collectionHint` in `app:drive:index:status`);
   rebuilding it is the operator's `app:drive:index:drop --confirm`, then `provision` and `reconcile`. The engine tells
   a missing collection from one that does not answer through `DriveCollectionInspector`
   (`findCollectionDenseDimensions()`, implemented by `DriveQdrantContentIndex`); an engine of your own without it is
   never provisioned by the maintenance.
1. **FAILED tasks of a cause outside the file** (last error `EMBEDDER_UNAVAILABLE`, `ENGINE_UNAVAILABLE`,
   `NOT_PROVISIONED`, `NOT_CONFIGURED`; also a timeout, which answers as the first two) go back to PENDING once they
   failed longer than `heal.retryPauseHours` ago: attempts 0, at backfill priority (a person's change goes first),
   their job sent; the last error counts the retries (`EMBEDDER_UNAVAILABLE (maintenance retry 1)`). After
   `heal.maxRetries` retries a task is final: its last error starts with `RETRIES_EXHAUSTED: ` and the maintenance
   leaves it (a change of its file revives it with its retries reset; `app:drive:index:reconcile` or `provision` take
   it up). A task whose own work threw (`FAILED: <class>`) is final at once. From 3.15.0 the embedder or the search
   service not answering no longer fails a task (it waits with a short back-off, › Throughput under a backlog): this
   step takes up the tasks an older release left FAILED and those of `NOT_PROVISIONED` / `NOT_CONFIGURED`.
2. **Points without a meaning vector** (passages written by their words while the embedder was down, or before a
   vector existed; passages left without one on purpose, `isDenseSkipped`, are not counted): their files are queued at
   backfill priority, `heal.vectorsRatePerMinute` × 15 files per run, a file with a task row left to its task; their
   task embeds only what is missing (the stored vectors are reused). Nothing while no document embedder is configured
   (or it leaves the cluster).
3. **The sweep:** `heal.sweepRatePerMinute` × 15 files per run, by id after where the last run stopped, a pass after
   another. A live file with a released version outside a system folder, an `externalDrive` space and a place of depth
   `off`, without a task row, is checked: without its `FACTS` point (no point at all) it is queued at backfill
   priority; at depth `content` with its facts indexed, a missing text is derived and a text whose extraction FAILED
   (`EXTRACTION_FAILED`, `SANDBOX_UNAVAILABLE`: a tool, the sandbox or a timeout failing; the PDFs
   `app:drive:index:text-backfill --reason=EXTRACTION_FAILED` reads all at once) is derived again once it
   failed longer than `heal.retryPauseHours` ago, until it failed `heal.maxRetries` + 1 times: then it is final and
   keeps its reason (a damaged file). A FAILED text stored before the count existed counts as one failure and is retried at once. At most
   `heal.textRequestsPerRun` text derivations per run (`drive_derive` has no priority): past them the run stops at the
   file before and the next run goes on there. With `textRequestsPerRun` 0 no text is derived and the sweep goes on: the
   files are counted as owed (`texts owed (heal.textRequestsPerRun 0)`); up to 3.15.2 such a run stopped at the first
   file that owed a text and the cursor never moved again. A refusal of the file itself
   (NOT_APPLICABLE: too large, unsupported type, a scan without a text layer) is never retried here; scans waiting for
   OCR have their own backfill. A file with a task row is left to its task: a task that waits in a back-off for hours
   keeps its file out of the sweep (`app:drive:index:reindex --nodes=<id> --now` runs it at once).

Every run that sweeps says where (from 3.15.3; `DriveIndexHealing::$sweepFromNodeId`, `DriveIndexHealing::$sweepToNodeId`,
`DriveIndexHealing::$sweepStopReason`, `DriveIndexHealing::$sweepOwedTextCount`; the budget's stop reason
`DriveIndexHealingService::SWEEP_STOP_TEXT_BUDGET`):
`content index healing: sweep from node <after> to <last> looked at <n> files: …; the next run goes on after node <last>`
(or `pass over every file complete, the next starts at the first`, or `stopped early (<reason>), …`); a sweep switched
off says `sweep skipped: <reason>`. Two runs whose lines name the same `from` node mean the cursor does not move:
`stopped early (the text derivations of the run (heal.textRequestsPerRun) are requested)` at the same node, a batch
read at or below the cursor (`DriveIndexHealingService::SWEEP_STOP_BATCH_NOT_AFTER_CURSOR`, a warning names the node;
the state stays as it was), or the line `content index healing: state not kept: …`. That line comes from the state read
back after each write (`DriveIndexHealing::$stateStoreProblem`): a write the store refused, or a store that answers
another object than the one just written (`cursor <written> written, <read> read back`: a cache or a lagging replica in
front of the bucket; every run would start at the cursor it reads). Up to 3.15.2 nothing said either, and a run with
nothing to report wrote no sweep line at all.

Nothing runs while the content index is off, without the task table, under a READ_ONLY credential, or while the search
service does not answer (the line `content index healing: stopped: …`; no retry is spent on a known outage). From
3.15.7 a collection that is only missing is no stop: step 0 provisions it; the stop remains when that creation is
refused (the line `the missing collection was not provisioned (…)` comes first). From
3.14.0 the maintenance itself talks to the search service: the maintenance loop needs network egress to it (Qdrant,
HTTP port 6333 by default) like the `drive_index` consumers; a NetworkPolicy without it stops the healing in every run
with `content index healing: stopped: the search service does not answer or the collection is not provisioned`
(`docs/examples/kubernetes-multi-tenant.yaml`, `search-egress` and `search-egress-index`). A stop is kept with its runs in a row
(`DriveIndexHealingService::STOP_REASON_ENGINE_UNAVAILABLE`; `DriveIndexHealingState::$lastStoppedReason`,
`DriveIndexHealingState::$lastStoppedAt`, `DriveIndexHealingState::$stoppedRunCount`,
`DriveIndexHealingState::noteStoppedRun()`, `DriveIndexHealingState::noteCompletedRun()`): `app:drive:index:status`
shows `healLastStoppedReason`, `healLastStoppedAt`, `healStoppedRuns`, `/metrics` has
`drive_index_heal_stopped_runs{reason}` (0 after a run that did its work; alert above 2). Only a run whose work went
through ends the streak: a search service that answers the run's first check and drops during the run still counts as a
stop (3.15.1). Where the
sweep stands, when it last ran and finished a pass, and the last count of points without a vector are kept in the
tenant's store (`_maintenance/content.index-healing.json`; deleted by `app:drive:index:drop`). `--dryRun` counts what
a run would do. `app:drive:index:status` shows what is still owed: `pointsWithoutVector` (counted now),
`failedTasksAwaitingRetry`, `failedTasksFinal`, `failedTasksByReason`, `healLastSweepAt`, `healLastSweepPassCompletedAt`
and the current pass's counts; `/metrics` has `drive_index_tasks_failed{reason_code,final}`,
`drive_index_points_without_vector`, `drive_index_heal_last_sweep_timestamp_seconds` and
`drive_index_heal_last_pass_completed_timestamp_seconds` (Monitoring).

| Setting (`CloudDrive.Server.settings.heal`) | Default | |
|---|---|---|
| `vectorsRatePerMinute` | 20 | files whose points lack a meaning vector queued per minute (× 15 per run; 0 = off) |
| `sweepRatePerMinute` | 20 | files the sweep looks at per minute (× 15 per run; 0 = off). 300 per run, 28,800 a day: a pass over 100,000 files takes about three and a half days |
| `textRequestsPerRun` | 10 | text derivations one run requests at most (missing or FAILED texts) |
| `retryPauseHours` | 6 | how long after a failure the maintenance retries a task, a text or a preview |
| `maxRetries` | 3 | retries per task, text or preview; then final (`RETRIES_EXHAUSTED`; a text keeps its reason). 0 = never retried |

The same `heal.retryPauseHours` and `heal.maxRetries` govern the previews' retry (Previews › Retry after an outage).
The block is platform-wide (not in the tenant allowlist).

**OCR of scanned PDFs.** A PDF page whose text layer has fewer than `ocr.minTextLayerCharacters` characters is
rendered by `pdftoppm` (`ocr.resolutionDpi`, grey) and read by `tesseract` (`-l deu+eng`, `ocr.languages`) in the
`drive_derive` job (never on web), each step an isolated process (multi-tenant: in the converter sandbox), at most
`ocr.maxPages` pages and `ocr.maxDocumentSeconds` per document. The text then feeds CONTENT points with their page
numbers; a hit on such a page answers `isReadByOcr` (docs/api.md 4.16). The stored text records which pages OCR read
(`ocrPageNumbers`) and what it did (`ocrState`: READ, EMPTY, OFF, UNAVAILABLE, FAILED). **CPU:** about 2 to 6 s per A4
page at 200 dpi on one core; with the defaults one document costs at most 20 pages and 300 s of one `drive_derive`
consumer (its handle deadline is 900 s). Plan the consumer's CPU for the scans a tenant brings; lower `ocr.maxPages`
or switch OCR off per tenant (`contentIndex.ocr.enabled` false) where that is too much. L1 names what keeps OCR from
reading (`ocrProblem`); `/metrics` has `drive_ocr_problem`. The image ships `tesseract-ocr` with `-deu` and `-eng`;
another language needs its `tesseract-ocr-<lang>` package in a derived image.

**Scans stored before OCR** (or while it was off or unavailable) keep their text without pages until they are read
again: `app:drive:index:text-backfill --reason=NO_TEXT_LAYER [--family=PDF] [--limit=1000] [--dryRun]` (per tenant,
`--tenant=<id>` or `--all-tenants`) reads every released PDF's stored text, newest first, and sends the derivation of
those still without text and never read by OCR to `drive_derive`; the job reads them by OCR and indexes their files
again. `--dryRun` counts and lists the blobs. A PDF without text after the backfill is marked unreadable
(`unreadableFileCount`, docs/api.md 4.16). PDFs whose extraction failed (stored `FAILED` with `EXTRACTION_FAILED` or
`SANDBOX_UNAVAILABLE`: e.g. a sandbox that could not start, as with mgamadeus/ddd 4.7.0, where the second sandbox run in
one working directory failed) are taken by `--reason=EXTRACTION_FAILED` (`DriveDocumentTextService::BACKFILL_REASON_EXTRACTION_FAILED`,
`DriveDocumentTextService::BACKFILL_REASONS`, `DriveDocumentTextService::isBackfillCandidate()`); a run that fails again
leaves the same state, so the next run takes the PDF again. A tool OCR cannot start (no sandbox, no binary) leaves the
PDF waiting for OCR (`ocrState` UNAVAILABLE), never FAILED.

**Machine captions of pictures** (docs/api.md 4.17): the host's vision model captions pictures without description
through K19 / K20; the service keeps the caption per blob (a derivative row CAPTION, no object, no schema step) and
indexes it with the file's facts. On by default; switch it off per tenant with `contentIndex.captions.enabled: false`
in the tenant file (no release). The service never sends a picture anywhere: the host decides whether and which
vision provider it uses (ddd-clouddrive: `CloudDrive.settings.captions`). From 3.17.0 the single-node read (C7) answers
the caption of the picture a file shows now as `aiDescription` (never on lists; from the 3.17.1 image, which installs
ddd-clouddrive 2.22.1, with 2.22.1 or later on the host too; captions made before are read as they are).

**Commands:** `app:drive:index:provision`, `app:drive:index:reconcile [--spaceId …]` (from 3.15.7 the maintenance runs
both for a missing collection; the commands start at once), `app:drive:index:status
[--format=json]`, `app:drive:index:reindex --nodes=<id>[,…] [--now] [--maxSeconds]` (chosen files or folders ahead of
every waiting task, or at once in the command), `app:drive:index:drop --confirm` (a retired tenant, or one whose content search is switched off for
good: the collection and the stored text and vectors; runs for a disabled tenant entry too).

## Malware scan › Large files

Every file a space accepts is scanned whole, streamed from the store to clamd (INSTREAM, `chunkBytes` per chunk; no
local copy, no split, no partial scan). The scan limit therefore follows the largest file the drive accepts: the
largest spaceKinds `maxFileSizeBytes` (default 250 MB), a space's own `maxFileSizeBytes`, capped by a tenant's
`limits.maxFileBytes` in multi-tenant mode. The clamd settings `maxFileSize`, `maxScanSize` and `streamMaxLength` ship
unset (null) and take that size; a value set there caps the scan lower. A file above the limit is BLOCKED
`SCAN_TOO_LARGE` with the limit in its reason (unreadable) and goes back to the scan by itself once the limit allows it.

**clamd.conf must take that size.** With `AlertExceedsMax no` (clamd's default) a file beyond MaxFileSize or
MaxScanSize passes unscanned as clean; with `yes` it is a finding the service records as a failed scan. Values:

| Largest accepted file | StreamMaxLength | MaxFileSize | MaxScanSize | MaxScanTime (ms) | MaxThreads | clamd temp dir (emptyDir) |
|---|---|---|---|---|---|---|
| 100 MB | 110M | 110M | 400M | 300000 | 4 | 1Gi |
| 250 MB | 260M | 260M | 1000M | 300000 | 3 | 2Gi |
| 1 GiB | 1030M | 1030M | 4000M | 600000 | 2 | 4Gi |

Always: `AlertExceedsMax yes`, `AlertEncrypted yes`, `DisableCache yes` (shared), TemporaryDirectory on the emptyDir
of the table (clamd writes the stream and unpacked archive members there: about the file plus what it unpacks, per
scan thread). Keep `StreamMaxLength` slightly above the largest file. In the service's settings `maxScanTimeSeconds`
mirrors MaxScanTime (default 600); the wait for clamd's answer is at least `maxScanTimeSeconds` + 60 whatever
`timeoutSeconds` says (a shorter wait would cut a large file's scan and repeat it). Σ live ingest consumers ≤
`MaxThreads` − 1.

**Memory.** The signatures take about 1.2–1.5 GiB RSS; during a signature reload with `ConcurrentDatabaseReload yes`
(clamd's default) the new set loads beside the old one: about twice that for a minute. Each scan thread adds what it
unpacks. Requests and limits: 2Gi / 5Gi for files up to 1 GiB with `MaxThreads 2`; on a small single-node dev cluster a
CPU request of 100m with a limit of 1–2 CPUs (the signature load bursts), memory 2Gi / 4Gi. On a node too small for two
signature sets, `ConcurrentDatabaseReload no`: clamd stops scanning while it reloads (a scan in that minute waits, up
to `unreachableRetrySeconds`, then is FAILED and rescanned by the maintenance).

**Check.** L1 (`GET /system/status`) answers `scanLimitBytes`, `largestAcceptedFileBytes` and `scanLimitProblem`: a
size setting below the largest accepted file, a clamd that refuses a stream of that size (the service asks clamd: a
`zINSTREAM` announcing one chunk of that length without sending it; clamd refuses a length above its StreamMaxLength at
once, waits for the data otherwise), a `timeoutSeconds` below MaxScanTime + 60. It never makes the service unready.
MaxFileSize and MaxScanSize cannot be asked over clamd's socket: compare them with `clamconf | grep -E
"MaxFileSize|MaxScanSize|StreamMaxLength|AlertExceedsMax"` in the clamd container. The scanning workers ask clamd
themselves (every 5 minutes) and lock a file above what clamd takes at once instead of sending it.

**Rollout of a larger limit:** 1. raise clamd.conf (table above) and clamd's memory and emptyDir, roll out clamd and
wait until it answers (`PONG` after the signature load); 2. deploy the service (settings unset, or the new values);
3. the next `app:drive:maintain` round (every 15 minutes) puts the locked files back to the scan, or at once:
`app:drive:scan:rescan-blocked-by-scan-limit` (multi-tenant: `--all-tenants`). Raising the spaces' limit before clamd
locks every larger upload until step 3.

## Malware scan › Provider verdict

Every write into the drive answers before its scan: the ingest consumers scan after the call (`asyncIngest`, always in
multi-tenant mode) and the file is PENDING until released; a refusal reaches the agent that wrote it and the host's
report to the owner through the feed's `BLOCKED` event. The client sends no `scanWaitSeconds` on any path into the
drive (browser upload, the agent's save and copy, imports, copies from connected drives, the browser sink, files of
tools).

A copy from a connected drive whose provider checks files itself (the client's provider adapter declares it: Google
Drive, files up to 100 MB) carries F5 `providerMalwareScanMaxBytes`. The ingest accepts it when the stored object is at
most the claimed limit and at most 100 MiB (`DriveProviderMalwareScansService::MAX_FILE_BYTES`) and its first 64 KiB,
its type and its name are no archive or encrypted container; the type policy runs as for every file. Accepted: no
scan of ours, no scan record, `stateReasonCode` `PROVIDER_SCANNED` (the provider in `stateReason`), D5
`scanVerdictOrigin` `PROVIDER` — an audit tells these apart from our scans (`OWN_SCAN`). Count them:

```sql
SELECT count(*) FROM "DriveBlobs" WHERE "state" = 'RELEASED' AND "stateReasonCode" = 'PROVIDER_SCANNED';
```

Such a blob is never reused by SHA-256 for another write; the maintenance's pass over releases without a scan record
and a move out of `work/` leave it alone; a copy of it into another space and a rescan (D3) scan it. Refused claims
(larger, an archive) are scanned like every write. The accepted provider path downloads the object to the worker's
scratch (no clamd stream): size the ingest consumers' scratch for files up to 100 MiB.

## Commands

| Command | Purpose |
|---|---|
| `app:drive:schema:apply [--dryRun] [--allowDestructive]` | schema of a release: with the new image, before the deployments switch (Rollout / Upgrade) |
| `app:drive:maintain [--dryRun]` | the maintenance loop: system folders (unmarked nodes in a root folder of a `systemFolders` name marked, then files past THEIR folder's `expiryDays` trashed, null = never; `docs/api.md` 4.13), trash and expiry (trashed files and versions in the trash on their own after `trashRetentionDays`), retention (never a trashed version), rescans (of every SCAN_FAILED blob, a version's or an EXTERNAL space's blob without one; one waiting job per blob), released blobs without a scan record shown outside a system folder without `scan` back into the scan (at most 200 per run, skipped with the scanner `none`), blob sweep, abandoned PENDING blobs (a completed upload or server copy whose file was never written: no version, no working-copy entry, nothing touched for `unfinishedUploadExpiryHours`; at most 500 per run, object first, row last, quota given back, a row a write holds skipped; `--dryRun` lists `would sweep abandoned pending blob …`), upload attempts no blob points at (below `<space>/uploads/<blob>-` of finished blobs, `unfinishedUploadExpiryHours` after the last attempt), multipart aborts (below the store prefix), access events, operation keys (7 d), registered contexts, stale PREPARED transfers, expired ZIP downloads (`DriveArchives` rows past `archives.lifetimeSeconds`), the job queue's control store (leases of gone consumers reaped, closed leases without a message deleted at once, older records past `replayLedgerRetentionSeconds` pruned in batches; an unavailable store is a line with its reason code, exit 0), previews FAILED `ATTEMPTS_EXHAUSTED` made again after `heal.retryPauseHours` (Previews › Retry after an outage), the `drive_index` queue compacted (Content index › Queue compaction), the content index's self-healing (Content index › Self-healing: FAILED tasks of an outage retried, points without a meaning vector queued, the sweep for files without points or text) |
| `app:drive:derivatives:retry-failed --reason=<code>[,<code>…] [--blob=<id>…] [--dryRun]` | FAILED previews of the named failure reason codes (also set by hand) back to PENDING with attempts 0; the next `app:drive:maintain` sends their jobs; `--dryRun` lists the blob ids per reason (Previews › Find and retry poison items). Multi-tenant: `--tenant=<id>` |
| `app:drive:renditions:retry-failed [--reason=CONVERSION[,…]] [--blob=<id>…] [--limit=500] [--dryRun]` | Office documents whose rendition failure marker blocks them: marker deleted, FAILED `OFFICE_UNCONVERTIBLE` previews back to PENDING, `drive_render` job sent; blobs from those FAILED rows (or `--blob`), `--reason` filters by the marker's reason; `--dryRun` lists the blob ids per reason (Previews › Office documents a failure marker blocks). Multi-tenant: `--tenant=<id>` or `--all-tenants` |
| `app:drive:derivatives:backfill [--family=PICTURE,PDF,TEXT,OFFICE] [--limit=N] [--dryRun]` | previews of released files without them requested now (low priority, newest first, Office last and only where renditions are on); `--dryRun` counts per family and lists blob ids (Previews › Backfill command). Multi-tenant: `--tenant=<id>` or `--all-tenants` |
| `app:drive:scan:rescan-blocked-by-scan-limit [--dryRun]` | after the scan limit was raised: files locked `SCAN_TOO_LARGE` that the limit now allows go back to the scan, then every failed scan is dispatched again; `app:drive:maintain` does the same every round (Malware scan › Large files). Multi-tenant: `--tenant=<id>` or `--all-tenants` |
| `app:drive:reconcile [--apply] [--verifyContent] [--maxBlobs=N]` | after a restore: blobs whose object is missing in the bucket, with their versions and nodes; `--verifyContent` also reads every present object (streamed) and compares size and sha256 with the blob; `--apply` marks them FAILED (`STORE_OBJECT_MISSING`, `CONTENT_MISMATCH`; reads answer 404). Checks object by object (`HEAD`), never lists the bucket. A progress line every 100 blobs and every 30 s (`progress: <checked> of <total> blobs checked, <missing> without their object[, <differing> with other content, <bytes> read, <rate>/s], <seconds> s`; the bracket with `--verifyContent`), the findings and the summary at the end. **Exit 1 already on the first finding** (one blob missing or, with `--verifyContent`, one object with other size or sha256): a script or job that runs it fails on a single finding; exit 0 only when every checked blob is in order. The host's side (links to unknown nodes) is the host's run over K6/D5/C7 |
| `app:drive:import-0.9 <file> [--dryRun] [--verify] [--expectSourceDatabase=…] [--wipeTarget=<db>]` | imports a 0.9 export into the empty drive database (below: Import of a 0.9 drive). Exit 0 `IMPORTED`, `DRY_RUN`, `ALREADY_IMPORTED`, `VERIFIED`; 1 `REFUSED` or a failed check (nothing written) |
| `app:drive:import-objects --sourceStore=<name> [--dryRun] [--verifyExisting] [--maxBlobs=N] [--shard=i/n]` | copies every blob's objects from another store into the drive's store, checked against size and sha256; `--dryRun` by HEAD only; a progress line every 100 blobs and 30 s; the summary counts blobs and objects apart (below). Exit 0 all present or copied, 1 an object missing, differing or failed, 2 without `--sourceStore` or with a malformed `--shard` |
| `app:drive:feed:new-epoch [--reason=…]` | after a restore of the drive database in place: starts a new restore generation, so every host's feed cursor from before answers 409 `CURSOR_FROM_OTHER_EPOCH` and the host starts its feed over (docs/api.md 3.4); without `--reason` prints the current epoch. A restore into another cluster (system identifier) and a failover or point-in-time recovery (timeline) change the epoch by themselves; a cursor beyond the database's newest transaction is refused in any case |
| `app:drive:queue:supervise <transport> [--limit] [--timeLimit] [--memoryLimit] [--sleep] [--consumerId] [--scratchRoot] [--maxRestarts]` | the consumer of a `drive_*` transport from 2.0.0: runs `messenger:consume` as its child with phase deadlines, kills, heartbeats and restarts (Job queue › Supervisor) |
| `app:drive:queue:resign [--dryRun] [--convertLegacyRows \| --returnLegacyRows]` | re-signs rows of an old queue key with the current one, in place, keeping their identity; rows a consumer holds are skipped (Job queue). After every key rotation. `--convertLegacyRows`: once at the 2.0.0 upgrade, converts 1.0.x rows to signed rows; `--returnLegacyRows`: a rollback to 1.0.3 (Rollout / Upgrade) |
| `app:drive:queue:retry-failed --id <id>… \| --all [--dryRun]` | puts failed drive jobs back into their queue with their identity, only those the control store authorizes (Job queue › Failed jobs; replaces `messenger:failed:retry`) |
| `app:drive:queue:check-control-store` | the consumers' readiness probe: the control store with the pod's credentials (login, schema, trust boundary); `CONTROL_STORE_AVAILABLE` exit 0, else `<reasonCode>: <detail>` exit 1; no issues log (Job queue › Control store alerts) |
| `app:drive:queue:discard-failed --id <id>… \| --all [--deleteUnverified] [--dryRun]` | discards failed drive jobs: their uuid into the replay ledger, then the row deleted; a row whose identity cannot be authenticated is kept (exit 1) unless `--deleteUnverified` (Job queue › Failed jobs; replaces `messenger:failed:remove`) |
| `app:drive:index:provision`, `app:drive:index:reconcile [--spaceId …]`, `app:drive:index:status [--format=json]`, `app:drive:index:drop --confirm` | the content index of a tenant: its collection, a task for every file, the tasks and the search service, the collection of a retired tenant (Content index) |
| `app:drive:index:reindex --nodes=<id>[,…] [--now] [--maxSeconds=600]` | the named files or folders indexed again ahead of every waiting task; `--now` runs their tasks (a named node's PENDING task whatever its attempts and back-off, and the files below a folder, and their vectors) in the command (Content index › Throughput under a backlog). Multi-tenant: `--tenant=<id>` |
| `app:drive:index:compact-queue [--dryRun] [--limit=100000] [--format=json]` | the `drive_index` queue compacted by hand (3.15.2; every `app:drive:maintain` does it too): undelivered jobs of tasks gone, RUNNING or FAILED deleted, one kept per PENDING task; `--dryRun` counts only (Content index › Throughput under a backlog › Queue compaction) |
| `app:drive:store-probe` | checks the bucket for the guarantees the service needs (below: Store probe); exit 1 when one is missing |
| `app:drive:control-store:apply [--dryRun]`, `app:drive:tenants:probe`, `app:drive:tenants:fingerprint <id>`, `app:drive:tenants:check <file>`, `app:drive:tenants:breaker-reset <id>`, `app:drive:tenants:queue-unpause <id> <queue>` | multi-tenant platform commands (Tenants › Commands, Breaker and prober, Job queue); every tenant command takes `--tenant=<id>` or `--all-tenants [--parallel=<n>]` there |
| `app:drive:spaces:create` | create a space by hand (SYSTEM) |
| `app:drive:backfill-content-types` | one-off type detection of older blobs |

## Import of a 0.9 drive

A host that ran the embedded drive (ddd-clouddrive 0.9: the drive tables in its own database, the objects in its own
bucket) moves its drive into the service in a short write stop. The data stays as it is: ids, storage keys, names,
versions, history. Three commands of the service and one export of the host, in this order:

0. **Before the window:** a new, empty drive database with `app:drive:schema:apply` run on it (Database, above), the
   service deployed against it, optionally the bucket copied ahead (step 3). In the window the host stops its drive
   writes first.
1. **Export (host).** The host writes one JSON file, format `ddd-clouddrive-0.9-export` version 1
   (`DriveLegacyExportBundle`), read in one snapshot (`REPEATABLE READ`, read only):
   - `tables`: the rows of the eight 0.9 tables `DriveSpaces`, `DriveNodes`, `DriveFileVersions`, `DriveBlobs`,
     `DriveChangeEvents`, `DriveActivityEvents`, `DriveWorkingCopies`, `DriveWorkingCopyEntries`, each row with exactly
     the 0.9 columns (`DriveLegacyImportService::LEGACY_TABLE_COLUMNS`; an empty table is `[]`). The mirror tables
     `DriveExternal*` stay with the host.
   - `spaceAnchors`: per space the host's `spaceKey`, `scopeKeys` and optionally `ownerPrincipalKey`
     (`DriveLegacySpaceAnchor`). A space without an anchor gets no key and no scope key (only unrestricted callers
     reach it).
   - `accountPrincipalKeyPrefix` (default `account:`): the 0.9 account ids (`accountId`, `createdByAccountId`,
     `trashedByAccountId`, `authorAccountId`, `onBehalfOfAccountId`, `actorAccountId`) become `<prefix><id>`; a space's
     owner is the anchor's `ownerPrincipalKey`, else its `accountId`.
   - `sourceDatabase`, `exportedAt`.
   The file holds names, paths and tags of the drive: a dump. Keep it `0600`, never in a log, delete it after the
   cut-over (keep its sha256).
2. **`app:drive:import-0.9 <file> --dryRun`, then without `--dryRun`** (`DriveLegacyImportService`). Checks before
   writing: the format, the exact columns, unique ids, the references the service relies on (nodes in their space
   below a parent of the same space, every space's root, versions on existing nodes and blobs, blobs and working
   copies in existing spaces, entries on their working copy and staged blob), anchors on existing spaces with unique
   keys and valid scope keys; with `--expectSourceDatabase` the host database the file names. **Rows of a deleted
   space** (0.9 had no foreign keys; `driveSpaceId` names no space of the export) are left out and named with count and
   ids (`DriveLegacyImportService::findSkippedRows()`, column "left out"): change and activity events always (history),
   blobs that no version and no working copy entry points to, nodes that no space root, version, entry or imported node
   points to, working copies without entries. A version or working copy entry of such a space, or one that points to
   such a row, refuses the import. Events of an existing space that name a purged node stay. `--verify`,
   `import-objects` and `reconcile` see only the imported rows: a left-out blob is neither copied nor missing. Then ONE
   transaction (`SET LOCAL lock_timeout`, a transaction advisory lock, `LOCK TABLE … IN EXCLUSIVE MODE`: writes of a running
   service wait, reads go on):
   - the service's drive tables must be empty, or hold exactly this export (its marker: then nothing is written and the
     command verifies, outcome `ALREADY_IMPORTED`); anything else is refused;
   - every row with its id; account ids to principal keys; anchors to `spaceKey`, `ownerPrincipalKey` and
     `DriveSpaceScopeKeys`; a blob's `multipartUploadId` is dropped (an upload of the old bucket cannot be finished
     here; UPLOADING blobs are swept when they expire);
   - the change events get their gapless `spaceSeq` per space in id order and the space its `changeSeq`; a working
     copy's 0.9 cursor (an event id) becomes the `spaceSeq` of that event; `txid` stays NULL, so the imported history is
     in the node history but never in the global feed (J1): a host's consumer starts with the first change made in the
     service;
   - a new restore generation with the reason `import-0.9 sha256:<sha256 of the file>` (the marker): the feed epoch
     changes, every host cursor from before answers 409 `CURSOR_FROM_OTHER_EPOCH`;
   - the identity sequences are set to the highest imported id (the next row gets the next id).
   A database error rolls everything back. `--dryRun` writes all rows, lets the database check every constraint, and
   rolls back (sequences and epoch unchanged). Exit 0 for `IMPORTED`, `DRY_RUN`, `ALREADY_IMPORTED`, `VERIFIED`; 1 for
   `REFUSED` (nothing written). The output names ids, keys and counts, never names or paths.
3. **`app:drive:import-objects --sourceStore=<name> [--dryRun]`** (`DriveObjectImportService`). The old bucket as a
   named store of its own: its settings in `Common.ObjectStorage` (`stores.<name>`: `driver`, `prefix` — the old
   store's, e.g. a workspace's —, `pathStyle`, `httpVersion`), its place and keys in
   `PLATFORM_STORAGE_<NAME>_{URL,REGION,BUCKET,ACCESS_KEY_ID,SECRET_ACCESS_KEY}` (read-only keys suffice). Every blob row by id: an object the drive's store already holds with the blob's size is present
   (`--verifyExisting`: also its sha256); otherwise the source object is streamed to a temporary file, compared with
   the blob's size and sha256 and only then written (never over an existing object), then its size read back. States
   RELEASED, PENDING, STAGED, SCAN_FAILED need their object (missing = reported); BLOCKED and FAILED are copied when
   present; UPLOADING and PURGING are skipped. The derived objects (`.rendition.pdf`, `.rendition.failed`,
   `.sanitized.svg`) come along when the source holds them: each is looked up in the source first (most blobs have
   none, so an absent one costs one HEAD and the drive's store is not asked), then copied unless the drive's store
   already holds it (never replaced). Both stores may belong to different providers or
   projects: nothing is copied on the server side. Idempotent; exit 1 when an object is missing, differs or fails. The
   same copy by an external tool (rclone) is equally valid; `reconcile --verifyContent` checks either. Until a blob's
   object is copied, its file is listed but D4, F7 and K15 answer 404 `CONTENT_OBJECT_MISSING` (F7 and K15 reserve
   nothing): keep the hosts' write stop until this step and the checks are done.
   - `--dryRun` reads no object: HEAD on target and source (a derived object: source first), existence and size
     against the blob; the sha256 is
     compared at the real run (so a dry run takes seconds per thousand blobs, not the transfer time).
   - A progress line every 100 blobs and every 30 s (`progress: <checked> of <total> blobs, <bytes> copied, <rate>/s,
     <seconds> s`): the output never stays silent long enough for an idle `kubectl exec` to drop. For a long run start
     it detached anyway (a Job, or `nohup … > file`).
   - The summary counts blobs and objects apart: every checked blob is in exactly one of copied, already present,
     skipped by state, missing in the source, mismatched, failed; then the objects written with the derived ones among
     them, the derived objects already present and the derived ones that failed (`import-objects: 3 blobs checked: 1
     copied, 0 already present, 1 skipped by state, 0 missing in the source, 1 mismatched, 0 failed; 2 objects copied
     (1 derived), 0 derived already present, 0 derived failed; 28 B copied`). A failed derived object fails the run
     (exit 1) like a failed blob.
   - `--shard=<index>/<count>` copies only the blobs whose id modulo count is index: n processes with 0/n … n-1/n run
     side by side, each an idempotent run of its own part with its own report.
   - **Copy ahead of the write stop.** A blob's main object never changes under its key (`<spaceId>/<yyyy>/<blobId>-
     <random>`, written once when the upload completes), and the command skips every object the target holds with the
     blob's size. So a large bucket can be copied before the stop and the window copies only the difference. The
     command reads its blob rows from the drive database, which the import fills only in the window: copy ahead with an
     external tool (`rclone copy` of the old prefix into the drive's prefix, two credential sets), then run
     `import-objects` in the window. Three limits: objects deleted in the old bucket after the copy ahead (a purge, a
     deletion on request) stay in the drive's bucket without a blob row, and nothing sweeps them (remove them, e.g.
     `rclone sync` in the window, or copy ahead not at all when deletions must be honoured at once); a derived
     `.rendition.failed` copied ahead may be stale if the source retried the conversion meanwhile (the window run does
     not replace present derived objects); `--verifyExisting` (reads every object) or `reconcile --verifyContent` proves
     the copied-ahead objects.
4. **Checks.** `app:drive:import-0.9 <file> --verify` (every exported row with its compared columns, the anchors'
   scope keys, sequences past the highest id, the marker; read only), `app:drive:reconcile --verifyContent` (every
   object's size and sha256; exit 1 already on the first finding), the host's own check of its link rows against the
   service.
5. **The host** switches its client on, resets its feed consumer (`app:clouddrive:feed:reset-cursor --to-start`, the
   epoch changed) and lifts its write stop.

`--wipeTarget=<database name>` (development only): empties the drive tables, operation keys, registered contexts,
transfers and queued messages of the service's database in the same transaction before the import; refused unless the
name equals `current_database()`. Objects of the emptied rows stay in the bucket (new storage keys never collide: they
carry a random part). Never on production: production imports into a new, empty database.

Classes (`src/Domain/CloudDrive/Entities/Server/Imports/`): the file is a `DriveLegacyExportBundle` with its
`DriveLegacyExportTables` (one `DriveLegacyExportTable` per 0.9 table) and `DriveLegacySpaceAnchors`; the import and
the verification answer a `DriveLegacyImportReport` (outcome, lines, problems, epoch before and after, a
`DriveLegacyImportTableCounts` set of `DriveLegacyImportTableCount`: exported rows, imported by id, rows in the
service's table); the object copy answers a `DriveObjectImportReport` (counters of blobs and of derived objects,
lines); the reconcile run counts in a `DriveReconcileReport` (`Entities/Server/Reconciles/`: progress and summary
line);
`DriveObjectImportService::buildStoredObjectDigest()` gives a `DriveStoredObjectDigest` (size, sha256) of a stored
object, streamed, also for `reconcile --verifyContent`.

Size: the import holds the file in memory (`memory_limit` 1 GiB): fine for thousands of nodes, not for millions.
Proved by `tests/Integration/LegacyImportTest.php`, directly and through PgBouncer in transaction mode.

## Store probe (choosing a bucket provider)

`php app/bin/console app:drive:store-probe` checks the configured drive store (`Common.ObjectStorage`, `PLATFORM_STORAGE_CLOUDDRIVE_*`) for the
guarantees the service builds on, e.g. for every finalist of a provider choice. It writes only below
`_probe/<random>/` inside the store's `PREFIX` and removes everything again (old versions and delete markers
included); the last row says whether that worked. Output: one table row per check with `pass` / `fail` /
`unsupported`, whether the service needs it, and what was seen (status codes, never a credential). Exit code 1 when a
required row is not `pass`.

| Check | Required | What it proves |
|---|---|---|
| conditional PUT (`If-None-Match: *`) | yes | a second PUT onto an existing key is refused (412), the object stays |
| conditional copy (`copyObject(…, true)`) | yes | a create-only copy onto an existing key is refused |
| store honours `If-None-Match` on CopyObject | no (s3) | the store itself refuses; `fail` = it ignores it, the adapter's look-first still refuses (a race between look and copy stays open) |
| conditional multipart completion (service) | yes | the adapter refuses a completion onto an existing key, also where the store ignores the condition |
| store honours `If-None-Match` on CompleteMultipartUpload | no (s3) | the store itself refuses (412); `fail` = ignored (known for some providers), the look-first covers it |
| HEAD, GET with Range | yes | size and ETag; a missing key is 404; bytes 3–6 exact |
| delete | yes | the object is gone |
| versioning: old versions expire | yes (s3) | versioning off, or on with an enabled lifecycle rule `NoncurrentVersionExpiration` covering the prefix; otherwise every purged or erased byte stays as an old version behind a delete marker (the probe counts both via ListObjectVersions) |
| no object lock or retention | yes (s3) | a new object has no retention mode, retain-until date or legal hold, and its delete is allowed |
| cleanup of the probe prefix | yes | nothing left below the probe prefix |

Why the two store rows are not required: no key ever has two writers with different content. A copy (F7, K11) goes to a
key that is new per blob, a multipart completion is fixed by the part ETags it lists, and every single PUT writes a key
of its own (`<space>/uploads/<blob id>-<random>`) that becomes the blob's content only by a compare and set on the row
while the blob is still UPLOADING; the completion holds that row (`FOR UPDATE`). A store that ignores `If-None-Match`
on CopyObject or CompleteMultipartUpload (Hetzner, fsn1) can at most repeat the same bytes onto a key.

The filesystem driver answers the bucket-level rows `unsupported` (not required). Tested against the filesystem store,
a double that ignores conditions, and SeaweedFS (compose profile `store`, `StoreProbeTest`), with and without
versioning.

## Limits (config `CloudDrive.Server.settings`)

| Key | Default |
|---|---|
| `transfer.partBytes` / `multipartThresholdBytes` | 16 MiB / 64 MiB |
| `maxBytesRead` (D4; a larger version answers 404 `CONTENT_TOO_LARGE`) | 16 MiB |
| `unfinishedUploadExpiryHours` (unfinished uploads, unreferenced staged blobs, upload attempts, multipart uploads; abandoned PENDING blobs after their last activity) | 24 |
| context `maxLifetimeSeconds` / `clockSkewSeconds` / `registrationThresholdBytes` | 60 s / 5 s / 6 KiB |
| operation `leaseSeconds` / `retentionDays` | 300 / 7 |
| delivery token lifetime | 60 s, then 403 `TOKEN_EXPIRED` (the host asks for a fresh one per request) |
| token `maxTokenLength` / `maxFileNameLength` | 4096 / 255 |
| clamd `unreachableRetrySeconds` / `maxSignatureAgeHours` | 60 / 72 |
| nginx `client_max_body_size` | 64 MiB (one part) |
| `archives.maxFiles` / `maxTotalBytes` | 5000 / 10 GiB per ZIP download |
| `archives.maxSelection` / `lifetimeSeconds` / `skippedListFileName` | 500 / 900 s / `_not-included.txt` |

**Image and lock.** The image installs exactly the committed `composer.lock` (`composer install --no-dev`). The lock is
resolved on the image's own PHP 8.3 and extensions: `docker build --target lock-file --output type=local,dest=. .`
writes it into the checkout; it is renewed and committed with every release (the Core and client versions it holds
must be on Packagist; Core at least 3.58.0 (the picture facts of the ingest; `#[RawRequestBody]` of the byte routes from 3.54.0), the client at least 0.11.3; from 0.10.1 the client's entity checks the import origin of a write by
its form, from 0.11.3 it carries `DriveFileVersion::$trashedAt` / `$trashedByPrincipalKey` of the version trash).

**Host configuration.** The package's defaults live in `config/app/CloudDrive/Server/` (`settings.php`,
`spaceKinds.php`, `typePolicies.php`). The kernel's `app/config/app/CloudDrive/Server/` is versioned empty (`.gitkeep`)
as the mount point: the deployment mounts the host's files there read-only. A host file replaces the package file of
the same name whole (no merge of keys): a host `spaceKinds.php` carries every space kind the host uses; a file the host
does not mount keeps the package default.

## Resources (starting values)

| Role | CPU request | Memory request / limit |
|---|---|---|
| web (nginx + 16 fpm children + 4 `admit` and 2 `probe` children) | 250m | 512Mi / 1Gi; spool volume 1152Mi |
| drive_ingest, drive_ingest_bulk | 100m | 256Mi / 768Mi |
| drive_render | 500m (never far below: a starved consumer is slow on every picture and nears its HANDLE deadline, Previews › CPU) | 768Mi / 1536Mi, 2Gi ephemeral |
| drive_transfer | 100m | 256Mi / 768Mi |
| drive_derive, drive_index | 20m | 160Mi / 768Mi |
| search service (Qdrant, beside) | 100m, limit 2 | 512Mi / 2Gi; ~1.2 KB RAM per passage of 1024 dimensions with int8 quantisation |
| embedder (Ollama on CPU, beside) | 250m, limit 4 | 1536Mi / 3Gi |
| clamd (beside, not in the image) | 250m (100m on a small dev node, limit e.g. 2 for the signature load) | 2Gi / 5Gi for whole-file scans up to 1 GiB (Malware scan › Large files); 1.5Gi / 3Gi with small files and the reload off |
| database | e.g. `drive_prod` / `drive_dev_<workspace>`, own role, own pooler pool in production; connections: 16 FPM + 5 consumers + 1 loop + the schema job | |

## Logging

JSON lines to stderr, level warning. `DriveTokenLogRedactionProcessor` replaces `?token=`, bearer values and the
`X-Drive-*` header values by `[redacted]` in every channel; the service's nginx access log drops the query string.
Tokens appear only in internal logs; the host's nginx logs its internal location without `$args` and with
`error_log … crit` there (`docs/api.md` 1.7).
