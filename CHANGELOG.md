# Changelog

## 3.21.0 (2026-12-17)

- **feat(scan): a copy from a connected drive whose provider checks files for malware itself is no longer scanned by
  the drive (security change).** F5 takes `providerMalwareScanMaxBytes` (beside `fileWrite`, only with `origin`
  IMPORT and an `importProvider`, else 400 `PROVIDER_SCAN_CLAIM_INVALID`): the client sends it for a copy from a
  provider whose adapter declares its own malware check (Google Drive: files up to 100 MB, downloaded without
  `acknowledgeAbuse`, so a file Google flagged is never fetched). The ingest decides from what it measures itself: the
  stored object at most the claimed limit and at most 100 MiB, no archive or encrypted container (zip, 7z, rar, tar,
  gz, … by its first bytes, type or name); the type policy runs for every file, `work/` releases as before. Such a file
  is released without our scan and without a scan record, with `stateReasonCode` `PROVIDER_SCANNED` and the provider
  in `stateReason`; D5 answers `scanVerdictOrigin` (`PROVIDER` / `OWN_SCAN`) so an audit tells it apart from our scans.
  Files over the limit, archives and every other write keep our scan. Why: the provider already refuses the files it
  flagged, and scanning them again cost every copy a wait. The claim lives in existing columns (no schema step); the
  maintenance's pass over releases without a scan record and a move out of `work/` leave such a blob alone, SHA-256
  reuse still needs our own scan record. L2 announces `providerScanVerdictEnabled` / `providerScanVerdictMaxFileBytes`.
  The malware scan is asynchronous on every path into the drive: the client no longer asks any write to wait for it.
  Rollout: this service first, then the client `mgamadeus/ddd-clouddrive` 2.28.0 (it claims the verdict, only when L2
  announces it) together with `mgamadeus/ddd-agents` 3.4.0. Host steps: image only (no schema step, no new env, no new
  setting); size the ingest consumers' scratch for files up to 100 MiB (the accepted provider path downloads the
  object there). Security note: copies from a connected drive with a provider check, up to 100 MB and no archive,
  skip our own scan; an audit finds them by `stateReasonCode` `PROVIDER_SCANNED` (`docs/operations.md` › Malware
  scan › Provider verdict). Rollback: the previous image scans them again from its maintenance.

## 3.20.2 (2026-12-16)

- **fix(search): the windows are read first and alone; one HTTP client per store (3.20.1 regression).** Field (3.20.1,
  S3-compatible store, every point with windows): `content-passages` ended at ~1.35 s with 0 of 20 passages on every
  page. 3.20.1 sent the windows and the further matches' texts (up to 512 KiB each) in one round: on a store where each
  new connection costs 0.3 to 0.5 s the texts doubled the connections the windows waited for, and the round's
  deadline cancelled every window. Now round one reads the windows (and the text starts of points without a window)
  alone; the further matches read their texts only after the passages, for the first
  `DriveContentSearchService::FURTHER_MATCH_TEXTS_PER_PAGE` (5) word hits and within
  `search.furtherMatchesBudgetMilliseconds`. Every stored-text read runs on ONE HTTP client per store
  (`DriveDocumentTextService::findTextReadHttpClient()`, keyed by tenant, generation, endpoint, bucket and HTTP version;
  up to 32 connections), so the further matches and a second search of the same request reuse the windows' keep-alive
  connections instead of setting up new ones. A read past its deadline is cancelled, the reads that ended are kept.
  Measured with a store stub where every request costs 300 ms and 6 run at once, 12 windows and 12 texts: every window
  within the 1 s budget, no text reaching the store before the last window ended. Host notes: image only, no
  reconcile; rollback to the 3.20.0 image, not 3.20.1.

## 3.20.1 (2026-12-16)

- **perf(search): the passages and the further matches' texts are read in one round, each read until its own
  deadline.** Field (3.20.0, dev, every point with windows): passages on every hit, but the answer rose from ~1.5 s to
  ~2.5–2.75 s a page. The window reads already ran side by side, but the further matches read their stored texts in a
  second round after the passages (up to `search.furtherMatchesBudgetMilliseconds` more, on fresh connections to the
  store), and the matched sentences then ran on the passages that now came. Now the windows and the texts (the
  further matches', and the passages' of points without a window) go out together on one HTTP client
  (`DriveDocumentTextService::readPassagesOfPageWithinDeadlines()`); a text read past its own deadline (further
  matches: `search.furtherMatchesBudgetMilliseconds`) is cancelled while the windows read on, so the stage takes the
  slowest window, at most the passages' budget, plus nothing for the further matches beyond their budget. Measured
  (S3 store behind an emulated 120 ms first byte, 15 hits a page): 410 ms → 260 ms per answer; with 1 MB/s per
  connection the passages stage ends at 300 ms with every passage (further matches named skipped). A non-HTTP store
  (filesystem) reads one after another, each read skipped once its deadline passed. **The answer's `skippedStages`
  names `PASSAGES` only when an item it shows came without its passage for the time** (before: also for a hit not
  shown, or shown with its description line, whose item said nothing was left out). Host notes: image only.

## 3.20.0 (2026-12-16)

- **perf(search): a hit's passage reads only its window of the stored text.** Every page of a content search on an
  S3-compatible store came without passages (`passageOmittedReason` `BUDGET`, answer ~1.4 s) although 3.19.0 reads each
  text on a connection of its own: a page read up to 20 × `search.passageTextMaxBytes` (512 KiB), up to 10 MiB, and those
  bytes did not arrive within `search.passagesBudgetMilliseconds` (1000). The index now writes on every passage point
  where its passage lies in the stored text object (`passageWindowByteStart`, `passageWindowByteLength`,
  `passageWindowTextStart`, `passageWindowSha256`, `passageLine`, `isPassageReadByOcr`;
  `DriveDocumentText::findPassageWindowsOfChunks()`, `DriveTextPassageWindow`), and the search reads that window with one
  ranged GET (about 1 to 4 KiB; `DriveDocumentTextService::readPassageWindowsWithinDeadline()`): the same passage, page,
  line and OCR mark, on the first and every continued page; a window whose bytes changed since gives no passage until
  the file is indexed again. Measured (20 hits, S3 store with an emulated 50 ms first byte and 1 MB/s per connection):
  580 ms for the texts' starts, 65 ms for the windows. Further matches of such hits read the text within the new setting
  `search.furtherMatchesBudgetMilliseconds` (300); a text not read in time costs only the further matches (`skippedStages`
  `FURTHER_MATCHES`). Host notes: image only, no schema change; points written before keep the old read until their file
  is indexed again, optional backfill per tenant `app:drive:index:reconcile` (vectors kept) (`docs/operations.md` ›
  Rollout / Upgrade › 3.20.0).
- **fix(J1): the message of a malformed feed cursor names its shape without angle brackets** (`The cursor is "TXID:ID" as a
  previous page answered it.`; was `"<txid>:<id>"`): Core's `ddd-server-messages build --check` refuses `<…>` markup
  in server messages. Same 400, same hint; a host that matched the old text matches the new one.

## 3.19.0 (2026-12-16)

- **perf(search): the stored texts of a page's passages are read each on a connection of its own.** The passages read
  up to twenty stored texts at once; over HTTP/2 (the HTTP client's choice for an https store) those reads shared one
  multiplexed connection to the store and waited behind each other's bytes: a page whose hits are all content hits
  (typically a continued page) could miss `search.passagesBudgetMilliseconds` and come without passages (`BUDGET`). The reads now use
  HTTP/1.1, one connection per read (`search.passageReadHttpVersion`, default `"1.1"`; `"store"` keeps the store's own
  `httpVersion`; `DriveDocumentTextService::findTextReadHttpVersion()`). Host notes: image only; a host with its own
  copy of `config/app/CloudDrive/Server/settings.php` gets the default without the key. Works with every client
  version; together with ddd-clouddrive 2.24.0 (`findFiles` without a node read per hit) a continued page of the agent's
  search answers with its passages and without the per-hit reads (`docs/operations.md` › Rollout / Upgrade › 3.19.0).

## 3.18.0 (2026-12-16)

- **feat(K11): `isScanned` false releases an EXTERNAL space's blob without the malware scan.** The host (ddd-clouddrive
  with the setting `connectedDriveViewing.skipMalwareScan`, on by default there) shows a connected drive's file of at
  most 100 MB without our scan, because the provider scans files up to that size. The type policy of the space still
  applies; the blob is released without a scan record (`scanLimitBytes` null), so it is never reused for another write
  of equal content and a copy of it into a space of ours (K15) is scanned there. Refused with 400 `NOT_EXTERNAL_SPACE`
  for a blob of any other space; without the field (or true) K11 scans as before. Multi-tenant: the ingest job carries
  `DriveIngestWithoutScanStamp` (`DriveBlobsService::dispatchIngestOfBlobWithoutVersionWithScanChoice()`,
  `DriveBlobsService::ingestCompletedBlobOfJobWithScanChoice()`); a consumer of an earlier release drops the stamp and
  scans, a job of an earlier release is scanned. Host notes: nothing to configure; rolling deploys are safe both ways.

## 3.17.1 (2026-12-15)

- **fix: the AI description reaches the node read.** 3.17.0 sets `aiDescription` only when the client package's
  `DriveNodeGetResponseDto` declares it, and the image still carried ddd-clouddrive 2.17.0, so the field never came.
  The client floor is now `^2.22.1` and the image carries it. Captions written before 3.17.0 are read as they are (no
  backfill). Host notes: image only; pin ddd-clouddrive 2.22.1 or later on the host.

## 3.17.0 (2026-12-15)

- **feat(nodes): the node read answers the picture's AI description.** C7 and every other single-node answer
  (`DriveNodeGetResponseDto`) carry `aiDescription` `{text, generatedAt, model, isAiGenerated: true, languageCode}`: the
  machine caption (K20, `docs/api.md` 4.17) of the released blob of the file's current version, read from the stored
  caption row (`DriveBlobCaptionsService::findCaptionOfNode()`, `DriveServerResponses::applyAiDescription()`). Absent
  for a folder, a file that is no picture, a picture without caption, while captions are off, and without the
  derivatives table (no schema change, code before schema); a failing read leaves the field out, never the answer. List
  answers never carry it. The node is read under the caller's rights first (404 without them, so no caption). The field
  is set only with a client whose `DriveNodeGetResponseDto` declares it (`mgamadeus/ddd-clouddrive` 2.22.0); an older
  client keeps answering without it. `docs/api.md` (C7, 4.17) and `docs/openapi.yaml` (`DriveNodeAiDescription`)
  describe it. Host notes: no configuration; move the client to 2.22.0 and admin-ui to 0.25.0 to see it in the drawer.

## 3.16.1 (2026-12-15)

### A content search no longer waits for the store

- **fix(search): the passages stage is bounded**: a page's passages were cut from the stored texts of its hits, each
  read whole in one parallel round that waited for the slowest object. On a slow or throttled bucket (async-aws retries
  with backoff) a page of large web downloads spent 24 to 28 s in `content-passages`, held its FPM child that long and
  queued the tenant's other searches behind it; the regexes and offsets over long lines cost milliseconds (54 ms for a
  page of 100 hits in 50 to 350 KB HTML and JSON files, before and after). Now each stored text is read up to
  `search.passageTextMaxBytes` (512 KiB; a ranged GET of a presigned URL, a cut JSON still gives its first pages,
  `DriveDocumentText::fromStoredJsonPrefix()`), all reads at once, only within `search.passagesBudgetMilliseconds`
  (1000); the reads still running then are cancelled (`DriveDocumentTextService::findTextsOfBlobsWithinDeadline()`).
- **feat(search): `passageOmittedReason` on a hit** found in a passage that comes without it: `BUDGET` (its text came too
  late), `READ_CAP` (past the bytes read), `PAGE_LIMIT` (past `search.passageHitsPerPage`); the hit is never dropped.
  `skippedStages` names `PASSAGES` when the budget cut passages (`DriveSearchService::SKIPPED_STAGE_PASSAGES`). Declared
  by the service's own list item, no client release needed.
- **feat(search): `deadlineMilliseconds` on C3 and C4** (optional, clamped to 500 .. 120000): the time the caller still
  waits. The ranking runs in full; passages are read until 300 ms before it; past it the spelling run, further matches,
  matched sentences, place counts and facets are left out (`DriveContentSearchService::enableSearchDeadline()`,
  `DriveSearchService::findDeadlineMillisecondsOfRequest()`). The passages stage also stops when PHP has seen the caller
  go (best effort: PHP-FPM sees a closed connection only after a write).

Host notes: the image of this version, no schema step, no new env. A host copy of
`config/app/CloudDrive/Server/settings.php` takes the two new `search` keys or relies on their defaults (1000 ms,
512 KiB). mgamadeus/ddd-clouddrive 2.21.1 sends the deadline from the agent's search and names the passages that did
not come in time.

## 3.16.0 (2026-12-14)

### The created range, the uploader and the origin in every search path

- **fix(search): the content search of one space no longer drops filters**: C3 with `inContent=true` (where the tenant
  has the content index) handed only the search request's own filters to the content search; `createdFrom`,
  `createdTo`, `uploadedBy`, `createdByMe`, `origin` and the change window of `updatedFrom` / `updatedTo` were ignored
  there, although the name search applied them and `supportedSearchFilters` named the creation window. The content
  search now takes them from the space search's list query (`DriveNodesController::buildSpaceContentSearchRequest()`)
  and accepts its candidates by them, so a content hit is filtered exactly as a name hit.
- **feat(search): C4 takes `createdFrom`, `createdTo`, `uploadedBy` and `createdByMe`**: declared on the service's own
  `DriveListCrossSpaceSearchGetRequestDto` (no client release needed), parsed as on C1 (a day `Y-m-d`, whole days in
  `timeZone`; another form answers 400; `createdByMe` = the principal of the call context), applied by name and by
  content. The server's `DriveSearchRequest` carries `createdFrom`, `createdTo`, `uploadedByPrincipalKey` and
  `createdByMe` (`DriveSearchRequest::SERVER_FILTERS`, `hasServerFilters()`); `DriveSearchService::buildListQuery()`
  copies them into the list query as it does `origins`.
- **fix(search): the answer names what it applies**: C3 and C4 name `createdFrom`, `createdTo`, `uploadedBy`,
  `createdByMe` and `origin` in `supportedSearchFilters` (`DriveSearchService::findSupportedSearchFilters()`), on the
  name and the content path. Each of them alone makes a search without words.

Host notes: nothing to change; a client that sends these parameters on C4 gets them applied from this release on.

### Ingest consumers acknowledge their jobs again in multi-tenant mode

- **fix(queue): work queued for after a commit runs at the commit outside a request**: in multi-tenant mode an ingest
  consumer stored, previewed and indexed a file and then ended before the ack (exit 70, `CONSUMER_ENDED`, "the handler
  left work queued for after a commit that never happened"); the lease closed ABANDONED and the job came back after
  `redeliver_timeout`, every hour. The release recorded its change in a transaction of its own, the change wrote a new
  content index task and dispatched its job, and the transport queued that job's work hint for after the commit
  (since 3.0.0). Only the request subscriber ran such work; in a consumer or a command nothing did. Now the transaction
  that `DriveTransactionsService::runInTransaction()` opens runs the queued work right after its commit
  (`runPendingWorkAfterOutermostCommit()`) and drops the work queued inside it at its rollback
  (`DriveAfterCommitService::discardPendingRegisteredAfter()`, `DriveAfterCommitService::countPending()`); a nested call (a savepoint) leaves
  the work to the outermost commit, as before. Affected since 3.5.0 (index tasks written in the change's transaction),
  when the release found no waiting index task of the file (the first file of a tenant, or a task that had run
  already). Single-tenant installations queue no work hint and were not affected by this path.
- **fix(queue): the refusal names the waiting work**: the consumer's leave check (kept) adds the class and method of
  each piece, or a closure's class, file and line (`DriveAfterCommitService::describePending()`,
  `DriveAfterCommitWork::describe()`), so the next occurrence names the code that left it.

Host notes: multi-tenant hosts that saw ingest jobs come back every hour (exit 70, `CONSUMER_ENDED`, leases
ABANDONED) are fixed by this release; update the image, nothing else changes. Jobs already back in the queue run once
more and are acknowledged. Single-tenant hosts were not affected.

## 3.15.7 (2026-12-14)

### The maintenance provisions a missing collection of the content index

- **fix(index): a switched-on content index no longer waits for an operator**: with `contentIndex.enabled` and the
  engine `qdrant`, nothing created the tenant's collection. `app:drive:index:status` showed `collectionAvailable`
  false and every `app:drive:maintain` stopped its healing with `ENGINE_UNAVAILABLE` until an operator ran
  `app:drive:index:provision` and `app:drive:index:reconcile`. Now, when the search service answers that the
  collection is missing, the maintenance provisions it through the same idempotent path as the command
  (`DriveContentIndexService::provisionTenant()`) and queues every file as the reconcile does
  (`DriveIndexHealingService::provisionMissingCollection()`). It runs per tenant inside the tenant's scope, logs one INFO
  line naming the tenant and says `content index healing: the missing collection provisioned, <n> files queued`. If the
  search service does not answer, nothing is attempted and the run stops with `ENGINE_UNAVAILABLE` as before. A refused
  creation (a key that may not create collections) is logged as a warning and retried at the next run. A dry run only
  says what a real run would do. An existing collection is never dropped or created again. If its dense vectors have a
  different size from `contentIndex.embedder.dimensions`, the run and the status report it
  (`DriveIndexHealingService::checkCollectionDimensions()`).
- **feat(index): `app:drive:index:status` says what to do about the collection**: new fields `collectionDimensions` and
  `collectionHint`. The hint covers four cases: the search service is not configured in this pod, it does not answer,
  the collection is missing (the next maintenance provisions it; `app:drive:index:provision`, then
  `app:drive:index:reconcile` start at once), or its vectors have a different size.
- New optional engine interface `DriveCollectionInspector` (`findCollectionDenseDimensions()`, implemented by
  `DriveQdrantContentIndex`): it tells a missing collection apart from one that does not answer. An engine of your own
  without it is never provisioned by the maintenance.

Host notes: nothing to change; the image only. The commands stay for an immediate start. The maintenance loop creates
the collection with the Qdrant key it already has (`PLATFORM_CLOUDDRIVE_QDRANT_API_KEY` or the tenant's
`contentIndexToken`): a key that may not create collections leaves it missing with a warning each run; run
`app:drive:index:provision` once with a key that may (docs/operations.md › Content index › Platform values and secrets).

## 3.15.6 (2026-12-14)

### Meaning candidates as an exact search finds them

- **fix(search): the best passage of a weak query is no longer lost**: the search service ranked the meaning candidates
  by its int8 copy of the vectors only (no oversampling). A query whose best passage is about 0.3–0.45 could lose it to
  its neighbours, and which one it lost changed while the index was written: in a field replay the same query found the
  right file at 0.396 in one run and not 30 minutes later, while all the file's passages had their vectors
  (`isMeaningPending` false). The meaning query now asks for `hnsw_ef` 512 and oversampling 3 with rescoring by the
  full vectors (new settings `denseSearch.hnswEf`, `denseSearch.oversampling`, `denseSearch.exact`;
  `DriveQdrantContentIndex::buildDenseSearchParams()`). Measured on 60k passages, a search over all spaces: top-1 as
  an exact search 120/120 (100/120 before), top-10 recall 0.995 (0.867), p95 6.6 ms (4.3 ms; exact 12 ms); one space:
  120/120 (106/120). A small space was no exception: a collection or segment the engine searches in full (below its
  indexing threshold, no graph) compared with the int8 copy just as well, so a full scan was no exact search either;
  only the rescore (or `denseSearch.exact`) compares with the full vectors.
- **docs(operations): getting a space fully vectorised first**: how passages without a vector drain (rate, order,
  priorities), the reindex of a space's root folder to put it first, and the query telling a queue from a back-off.

The calibration of 3.15.5 (`qualityCut`) was made on answers of the earlier search; its fixture stays as recorded. The
next field replay on 3.15.6 serves as its confirmation.

Host notes: nothing to change; a host that copied `config/app/CloudDrive/Server/settings.php` gets the defaults (the
copy has no `denseSearch` key). The search service needs no change.

## 3.15.5 (2026-12-14)

### The meaning cut calibrated on recorded field answers

- **fix(search): right files no longer hidden, foreign queries show at most one marked guess**: replayed over 40
  recorded answers (20 with a right file, 10 related, 10 foreign; `tests/Unit/ContentIndex/Fixtures/meaning-cut-replay.json`,
  `DriveMeaningCutReplayEvaluationTest`), the cut showed the right file on rank 1 for 14 of 20 and more than one hit, as
  certain, for 4 foreign queries. Now 16 of 20 and none:
  - `qualityCut.meaningMinScore` 0.37 (0.32): foreign queries reached 0.32–0.36 above the cut;
  - `qualityCut.meaningUncertainMinSpread` 0.15 (0.1): a foreign query at 0.47 with a spread of 0.13 showed two hits
    as certain;
  - `qualityCut.meaningUncertainGuessHits` (new, 1): below `meaningUncertainKeepMinSimilarity` a weak spread keeps the
    closest meaning hit as a guess (`isMeaningUncertain` true) instead of hiding everything: a right file at 0.45 or
    0.40 among close files is shown, a foreign one is shown as a guess.
  The metrics hold from 0.37 to 0.38 and a spread of 0.13 to 0.2. Not reachable by any cut: two paraphrases whose file
  never says their words (the embedder's limit), one right file at 0.368 (below foreign ones at 0.363 plus margin),
  and one recorded as a word hit only (the index fault fixed in 3.15.4). A per-file "hub" correction (files close to
  every query) was checked against the set: it recovers none of the four misses (each is lost by its own similarity
  or its absence, not by a file ranked above it) and the foreign queries already pass, so it is not built.

Host notes: a host that copied `config/app/CloudDrive/Server/settings.php` keeps its old values: it must take the three
keys (`qualityCut.meaningMinScore` 0.37, `meaningUncertainMinSpread` 0.15, `meaningUncertainGuessHits` 1) or remove
them (a copy without the new key gets the guess by default, but keeps 0.32 / 0.1). An answer with `isMeaningUncertain` true and one item is a guess: show "not certain: perhaps this".
Another embedder than the shipped one needs its own replay before taking these values.

## 3.15.4 (2026-12-14)

### A file indexed again keeps its meaning

- **fix(index): a file indexed again keeps the vectors of its unchanged passages while its task runs**: a NODE task
  (reindex, self-healing sweep, a text derived again) wrote the passages by their words and left the vectors to the
  file's CONTENT task whenever the vectors object next to the blob was missing or made from an earlier text; until
  then the file was found only by a word, without similarity (field: "dürfen Schrebergärtner Geflügel halten" showed
  the right file as a WORDS hit with similarity null while 140 files of the space were owed). The passages keep the
  vector the index holds for the same embedded text (`denseInputSha256` on every CONTENT point from now on), and a
  text derived again keeps the vectors of its unchanged passages from the blob's object.

Host notes: nothing to change (no schema change, no new env or setting; `reuseVectors` false switches the new reuse
off with the rest). Passages written before 3.15.4 carry no hash: when such a file is indexed again AND its vectors
object next to the blob is missing (a credential that may not write derived objects) or was made from an earlier
text by a release before 3.10.0 (no `inputSha1`), its passages are embedded once more by its CONTENT task, as up to
3.15.3, and its points carry the hash from then on. Cost: nothing on top of 3.15.3; that one-off load is passages ×
about 0.5–1 s of the embedder's CPU (52–56 passages a minute per embedder pod of 4 cores). Nothing queues files for
the missing hash: no sweep, reconcile or upgrade step looks for it, so the load comes only with the files that run
again anyway (a change, a reindex you start, the self-healing sweep's owed files), spread over their normal queue.
With the object present (the default with write access) nothing is embedded again.

## 3.15.3 (2026-12-14)

### Skipped tenant entries in the log, `app:drive:tenants:check`

- **fix(tenants): a skipped entry of the tenant file is logged** (`DriveTenantRegistryLoader`): every load or reload
  that skips an entry writes a WARNING per entry with the id (or `#<index>`), the reason code and the detail, for a
  capacity reason the queue and its `platform.consumers` value; a file that does not load is logged too. Once per pod
  for one set of reasons, not per request (`DriveTenantRegistryLoader::buildLoadWarningLines()`). Before, nothing was
  logged although `drive_tenants_skipped` pointed at the log.
- **feat(tenants): `app:drive:tenants:check <file>`** (`DriveTenantsCheck`) checks a tenant file before the rollout:
  the entries it would serve and every skipped entry with its reason; exit code 1 when one would be skipped.
- **docs:** operations › Tenants › Skipped entries: `platform.consumers.<queue>` is 1 when not listed, so a share
  reserving on that queue needs the queue listed first; a skill troubleshooting row.

### Self-healing sweep that says where it stands, `reindex --now` past a back-off

- **fix(index): the self-healing sweep never holds its cursor on a text budget of 0, and every run names where it
  stands** (`DriveIndexHealingService::sweepFiles()`): with `heal.textRequestsPerRun` 0 a run stopped at the first file
  that owed a text, so the cursor (`healSweepAfterNodeId`) stayed at the same node run after run, the pass never
  completed and nothing was logged; such files are now counted as owed and the sweep goes on. The line of
  `app:drive:maintain` names the cursor every run (`sweep from node <a> to <b> looked at <n> files: …; the next run
  goes on after node <b>`, `stopped early (<reason>)`, or the pass complete; `DriveIndexHealing::$sweepFromNodeId`,
  `$sweepToNodeId`, `$sweepStopReason`, `$sweepOwedTextCount`; a sweep switched off says `sweep skipped: <reason>`).
  The state is read back after each write (`DriveIndexHealing::$stateStoreProblem`, the line `content index healing:
  state not kept: …`): a refused write, or a store that answers an older object than the one just written (`cursor <w>
  written, <r> read back`), which also starts every run at the same place. A batch read at or below the cursor stores
  nothing as progress (`DriveIndexHealingService::SWEEP_STOP_BATCH_NOT_AFTER_CURSOR`, with a warning).
- **fix(index): `app:drive:index:reindex --now` runs a named node's PENDING task whatever its attempts and back-off**
  (`DriveIndexTasksService::findPendingTaskIds()`, `$isBackOffOfNamedNodesIgnored`): a task in the queue's retry after
  a failed attempt was skipped and the command answered `0 tasks run … nothing left.`; a task that fails again in the
  command is not run twice there and is reported as left. The files below a named folder run when due (a task put back
  for an outage waits for its back-off).
- **docs**: operations.md › Content index › Self-healing (the sweep line, the read-back), › Throughput under a backlog
  (`--now`); skill troubleshooting rows for a sweep that does not move and for `--now` running nothing.

### Search: the meaning cut follows similarity, owed index work of the places, "zahn" without "zahl", the client the answer needs

- **fix(search): a scanned word list no longer sets the bar of meaning hits**
  (`DriveContentSearchService::MEANING_RELATIVE_REFERENCE_RANK_CLASSES`): a MEANING hit had to be at most
  `meaningRelativeMargin` below the best similarity of ANY candidate, so a scan holding one word of the query at 0.50
  cut the right file at 0.45. The bar is the best of the MEANING hits and of the hits holding every word.
- **fix(search): the MEANING hits above the cut are the closest ones** (`DriveContentSearchService::markMeaningCutBySimilarity()`):
  no MEANING hit above the cut is less similar than one below it.
- **fix(search): MEANING hits of code are ordered by their similarity too**: a style file at 0.47 stood behind a PDF
  at 0.43 (code passages last applies to word hits only).
- **fix(search): "zahn" offers no "zahl" beside its translation hits**: `qualityCut.translationUnderstoodMinSimilarity`
  is 0 (0.5 in 3.15.2): any translation hit above the cut makes the query a word understood (it holds the translated
  term as whole words); the field's 13 tooth pictures reached 0.49 at best.
- **feat(search): owed index work of the searched places** (`contentIndexPendingFileCount`,
  `contentWordsPendingFileCount`; `DriveIndexTasksService::countPendingFilesOfSpaces()`, `DriveIndexPendingFileCounts`):
  a file uploaded a minute ago and not found yet is explained, also when it is not among the hits.
- **fix(deps): mgamadeus/ddd-clouddrive ^2.17.0**: the answer is built into the installed client's classes and a
  field it does not declare is dropped; 3.15.2 locked 2.14.0, so `meaningPendingFileCount`, `isMeaningPending` and a
  null `isReadByOcr` (past `search.passageHitsPerPage`) never reached an answer: a scan past the first 20 hits
  answered `isReadByOcr` false with no passage. A test now fails when the client lacks a field the service sets.
- **fix(search): a wider scope no longer hides what a space shows** (`qualityCut.meaningUncertainKeepMinSimilarity`,
  default 0.48): the weak-spread guard emptied the answer whenever the best meaning stood less than 10 % above the
  fifth best; all places hold more near-equal files, so a question answered 44 hits in its space and none in all
  places at 0.51. At or above the bar the meaning hits keep the normal cut and `isMeaningUncertain` is a signal only;
  below it (a best of 0.40, or noise at 0.46) the answer stays empty. 0 restores the old behaviour.
- **fix(search): day filters and periods in the caller's time zone** (`DriveNodeListQuery::$timeZone`,
  `buildStoredStartOfDay()`, `buildStoredEndOfDay()`): `facets.recentPeriods` and a search's day filters compared the
  day of `timeZone` with times stored in UTC, so a file changed at 00:10 in Berlin was not `TODAY` (and two
  integration tests failed between 23:00 and 24:00 UTC). The bounds are now the caller's midnight converted to UTC; a
  list without a search keeps UTC days.
- **docs**: operations.md › Content index › Throughput under a backlog: `shares.drive_index` first (a tenant without
  an entry runs one index job at a time), then embedder pods and consumers; a troubleshooting row in the skill.

Host notes: nothing to change; a host that set `translationUnderstoodMinSimilarity` keeps its value. A host whose
screen reads `isMeaningUncertain` as "no hits" shows the hits now when there are any above the cut: it shows the items
and says "nothing certain found" only when none is above the cut. Hosts take mgamadeus/ddd-clouddrive 2.17.0 to see
the new answer fields `contentIndexPendingFileCount` and `contentWordsPendingFileCount` (and `meaningPendingFileCount`,
`isMeaningPending`, a null `isReadByOcr` of 3.15.2). Operators of the multi-tenant mode run the new
`app:drive:tenants:check <file>` before a rollout of the tenant file. Upgrade steps: docs/operations.md › Rollout /
Upgrade › 3.15.3.

## 3.15.2 (2026-12-13)

### Index queue compaction, lost jobs per task

- **feat(index): the `drive_index` queue is compacted** (`DriveIndexTasksService::compactIndexQueue()`,
  `DriveIndexQueueCompaction`; every `app:drive:maintain` run before the lost jobs, and the new command
  `app:drive:index:compact-queue [--dryRun] [--limit] [--format=json]`, `DriveIndexCompactQueue`): undelivered jobs
  whose task is gone or RUNNING / FAILED deleted, one kept per PENDING task (its back-off's delayed job, else the
  earliest), the task id read by the queue's codec; jobs younger than 60 s and jobs that do not decode are kept; at
  most 100,000 deletions per run in batches of 1000. A field drive held 57,303 undelivered jobs for about 1,450
  waiting tasks; a compaction by hand left 1,447.
- **fix(index): lost jobs counted per task** (`DriveIndexTasksService::findTaskIdsWithWaitingJob()`;
  `DriveIndexTasksService::countLostPendingJobs()` now counts per task): the difference of waiting tasks and
  undelivered jobs was 0 on that drive, so tasks without a job of their own were never sent again.
- **docs**: operations.md › Content index › Queue compaction, Lost jobs, a job of a task gone, priority and the queue
  order (with `freshFirst` a job runs the most urgent waiting task; a task in a queue retry waits for its own job).

### Search: meaning hits by their similarity, the floor off, owed meaning and index outages said, further matches without an index query, the floor's modes, no "zahl" for "zahn", warm query model

- **fix(search): `MEANING` hits are ordered by `meaningSimilarity`** (`DriveContentSearchService::sortRankedCandidates()`):
  inside the class they followed the fused rank, which word and name ranks lift, so below the cut a right file at
  0.43 stood at rank 37 behind files at 0.34, and right files fell out of the first 50. Now highest first, wherever
  they matched (facts or passage; only a code passage last), above and below the cut; before only for a question.
  The end-to-end evaluation through the search path (`tests/Evaluation/MeaningSearchEndToEndEvaluationTest.php`):
  17 → 18 of 20 right files at rank 1.
- **fix(search): `qualityCut.meaningFloor` is 0 again** (`DriveContentIndexSettings::DEFAULT_MEANING_FLOOR`): on 40
  labelled field pairs right (0.33–0.65) and wrong (best wrong 0.25–0.52) meaning answers overlap; the best single
  floor keeps 88% (`tests/Evaluation/MeaningSearchEvaluationTest.php`, fixture `tests/Evaluation/Fixtures/meaning-pairs.json`).
- **feat(search): the query instruction is Qwen3's web search instruction**
  (`DriveContentIndexSettings::DEFAULT_QUERY_PREFIX`): 19 instead of 17 of 20 described files at rank 1 and 9 instead
  of 5 of 12 word-like queries (names, numbers, file names), German and English. No re-embedding: the instruction is
  on the query side only, outside the embedding profile; the query vectors are cached per instruction.
- **feat(search): an answer says when the meaning of its hits is still owed** (`meaningPendingFileCount`, per item
  `isMeaningPending`; `DriveMeaningBacklogReader`, `DriveMeaningBacklogReader::findNodeIdsWithOwedMeaningVectors()`,
  `DriveQdrantContentIndex::OWED_MEANING_SCROLL_LIMIT`, `DriveContentSearchHit::$isMeaningPending`,
  `DriveContentSearchPage::$meaningPendingFileCount`): after an upload the text passages wait for their vectors
  behind a backlog and the file is found by its name and facts only. One index read per page; null when unknown.
- **fix(search): no answer without content hits and without a reason**: when the content index fails or passes its
  time, the names answer with `meaningSkipped`, `meaningSkippedReason` `INDEX_UNAVAILABLE` and `skippedStages`
  `CONTENT`, `MEANING` (`DriveQueryEmbedding::SKIPPED_REASON_INDEX_UNAVAILABLE`, `DriveSearchService::SKIPPED_STAGE_CONTENT`);
  the cause is logged.
- **fix(search): the match line of a picture found by a word is the sentence holding the word**
  (`DriveSearchService::buildDescriptionMatchLine()`, `DriveSearchService::splitIntoSentences()`): "eye" showed the
  description "AI image (generate) · model … · 1024×1024". A word or translation hit shows the sentence of the
  description, a tag or the caption that holds the word (the translated term's), none when only the name matched; a
  meaning hit shows the caption first.

- **perf(search): further matches come from the text the passage was read from**
  (`DriveContentSearchService::findFurtherMatchesInText()`, `DriveContentSearchService::buildFoldedTokensPattern()`,
  `DriveContentSearchService::findPatternWordRanges()`, `DriveContentSearchService::MAX_FURTHER_MATCH_PLACES`,
  `DriveDocumentText::findPageOfOffset()`, `DriveDocumentText::findPageStartOffset()`,
  `DriveDocumentText::findPageEndOffset()`). The index query per page took 892 to 1083 ms in the field; the places of
  the query's words (a translation hit: its term's) in the stored text cost about 0.5 ms per hit at 50 KB, 2 ms at
  500 KB, 8 ms at 2 MB. Other pages first, never across a page border. A hit found by meaning only gets no further
  matches (its matched sentence says why it is there). `DriveContentIndex::findFurtherPassagesOfNodes()` is no longer
  called.
- **feat(search): `qualityCut.meaningFloorMode`** FIXED (default, unchanged), RELATIVE (`meaningFloorMin`,
  `meaningFloorMargin`), TEXT_LENGTH (`meaningFloorShortText`, `meaningFloorFullTextCharacters`): field answers
  overlap at 0.48 (a short file about a fog horn 0.4256 right, "quantenphysik" 0.4211 wrong), the mode is tuned from
  labelled pairs (`DriveContentIndexSettings::findMeaningFloorOfHit()`). Passages store the length of their text
  (`DriveIndexPointPayload::$textCharacters`, `DriveIndexPointPayload::findTextCharacters()`).
- **fix(search): no spelling offer beside strong translation hits**: "zahn" offered "zahl" although its translation
  "tooth" found pictures at 0.60. A translation hit above the cut with at least
  `qualityCut.translationUnderstoodMinSimilarity` (0.5) makes the query a word
  (`DriveContentSearchRun::hasStrongTranslationHitsAboveCut()`, `DriveContentIndexSettings::$translationUnderstoodMinSimilarity`,
  `DriveContentIndexSettings::DEFAULT_TRANSLATION_UNDERSTOOD_MIN_SIMILARITY`); a correction the translations name ("lernkartne" ->
  "lernkarten") and the 7-letter rule stay.
- **fix(search): `isReadByOcr` is null when not known** (past `search.passageHitsPerPage`, a name hit): it answered
  false, and a scan found by OCR words showed as no scan. Needs mgamadeus/ddd-clouddrive 2.15.0 (`?bool`); with an
  older client false as before (`DriveSearchService::isPropertyNullable()`).
- **fix(search): the first query after an idle embedder waits for the model** (`meaningColdAfterIdleSeconds` 300,
  `meaningColdDeadlineMilliseconds` 6000, `DriveContentIndexService::isQueryEmbedderCold()`,
  `DriveContentIndexSettings::DEFAULT_MEANING_COLD_AFTER_IDLE_SECONDS`,
  `DriveContentIndexSettings::DEFAULT_MEANING_COLD_DEADLINE_MILLISECONDS`): after an embedder restart it answered
  `meaningSkipped` `DEADLINE`. One longer attempt, no background warm-up.

Host notes: the meaning floor is off unless a host set `qualityCut.meaningFloor` itself; a host with its own
`embedder.queryPrefix` keeps it (the new instruction applies to the shipped default only, no reindex either way).
`meaningPendingFileCount` and `isMeaningPending` reach a screen with the mgamadeus/ddd-clouddrive release after
2.15.0 (an older client drops them; `INDEX_UNAVAILABLE` reaches every client that declares `meaningSkippedReason`). Passages written before 3.15.2 have no text length; TEXT_LENGTH knows it for them only when the text
ended inside its first passage (a reindex fills it, not needed for FIXED or RELATIVE). The first search after five
idle minutes may take up to 6 s; `meaningColdAfterIdleSeconds` 0 restores the old deadline.

## 3.15.1 (2026-12-13)

### The meaning floor is on

- **fix(search): `qualityCut.meaningFloor` 0.48 by default** (`DriveContentIndexSettings::DEFAULT_MEANING_FLOOR`; was
  0, off). Field similarities of 3.15.0 with the shipped embedder (`qwen3-embedding:0.6b`): wrong meaning answers
  "e-bike leasing" 0.4449, "Papageientaucher" 0.4418, "quantenphysik" 0.4211, "Brot backen in der Nacht" 0.3646,
  "Sauerteig" 0.3135; right ones "Bild von einem wütenden Kind" 0.6481, the spring question 0.5208. The cut is now
  monotonic: before, 0.4449 was cut by the spread guard while 0.4211 and 0.3328 came through. Translation hits
  (`TRANSLATED_WORDS`: "zahn" finds tooth pictures at 0.47 to 0.60) and word hits are never cut by it.

Host notes: the floor is the shipped embedder's. A host with another embedder model sets
`contentIndex.qualityCut.meaningFloor` between the `bestMeaningSimilarity` of its known wrong and right answers (0 =
off, the behaviour of 3.15.0).

### Lost index jobs only, most urgent first; a stopped self-healing shows

- **fix(index): the maintenance re-sends only lost jobs, most urgent first** (`DriveIndexTasksService::dispatchStaleTasks()`,
  `DriveIndexTasksService::countLostPendingJobs()`). It took the 1000 oldest ids of every PENDING task untouched for
  `stalePendingTaskMinutes`: tasks whose jobs still waited behind a slow embedder got duplicate jobs (in the field 555,
  623, 911 per run), and two tasks of a person's change waited behind a backlog of about 1,500 for more than 45
  minutes. A PENDING task now counts as lost only as far as the PENDING tasks exceed the undelivered `drive_index` jobs
  (a delayed job of a back-off counts); the lost ones go by `priority` (highest first), then the longest untouched; a
  RUNNING task of a dead worker as before. A task waiting for its back-off is never taken. No schema change; without
  the `priority` column the order is the longest untouched. The RUNNING and FAILED tasks reset in the same call are
  not counted as lost PENDING ones (no duplicates for them).
- **fix(index): reconcile and provision leave a task a live worker processes**: they reset every RUNNING task to
  PENDING (`dispatchStaleTasks(0, true)`), also one a worker was processing. A RUNNING task is now taken only when
  untouched for `stalePendingTaskMinutes` (new optional argument `$runningStaleMinutes` of
  `DriveIndexTasksService::dispatchStaleTasks()`); FAILED and PENDING tasks as before.
- **feat(index): a stopped self-healing is kept and shown**: a run that stops because the search service does not
  answer is noted in the healing state (`DriveIndexHealingService::STOP_REASON_ENGINE_UNAVAILABLE`,
  `DriveIndexHealingState::$lastStoppedReason`, `$lastStoppedAt`, `$stoppedRunCount`, `noteStoppedRun()`,
  `noteCompletedRun()`); `app:drive:index:status` shows `healLastStoppedReason`, `healLastStoppedAt`,
  `healStoppedRuns`, `/metrics` `drive_index_heal_stopped_runs{reason}` (0 after a run that did its work). Only a
  run whose work went through ends the streak: a search service dropping during every run builds it.
- **docs: from 3.14.0 the maintenance loop needs network egress to the search service** (Qdrant) for the self-healing:
  a NetworkPolicy without it logs `content index healing: stopped: the search service does not answer …` every run.
  operations.md (3.14.0 rollout step 5, Content index › Self-healing, Monitoring), the Kubernetes example
  (`search-egress`, `search-egress-index`) and a troubleshooting row in the skill.

## 3.15.0 (2026-12-13)

### Meaning similarities and thresholds, the type filter across spaces

- **feat: the raw cosine similarity of the meaning search on the answer**: `meaningSimilarity` on every hit the
  meaning search found (`DriveContentSearchHit::$meaningSimilarity`), `bestMeaningSimilarity` and
  `meaningSimilarityAtRank5` on the answer (`DriveContentSearchPage::$bestMeaningSimilarity`,
  `DriveContentSearchPage::$meaningSimilarityAtRank5`, `DriveContentSearchRun::findTopMeaningSimilarities()`), with a
  client from 2.14.0. `searchScore` stays the fused rank score `1/(60+rank)`.
- **feat: meaning thresholds by similarity** (`qualityCut.meaningFloor`, `qualityCut.meaningBesideWordsMinSimilarity`,
  `qualityCut.meaningBesideNamePrefixMaxLetters`; `DriveContentSearchService::markMeaningHitsBelowSimilarityFloorsBelowCut()`):
  a MEANING hit below the floor lies below the cut (none left: `isMeaningUncertain`); beside the query's own word hits
  a MEANING hit needs its own floor; a one-word query of at most 5 letters that names files ("lernk") keeps no MEANING
  hit. The two floors default to 0 (off) until the field values are known; the letters rule is on (5).
- **fix: the all-areas search takes the type filter as `families`** (`family` adds one) like the space search
  (`DriveSearchService::buildListQuery()`; with a client from 2.14.0): `/search?families=PDF` answered "A search needs
  words or a filter". Hits of a search without words carry no `matchedBy` / `rankClass` (checked: nothing matched).

- **fix(search): a question is not keywords** ("Was gibt es bei der Aktion im Frühling zu gewinnen?" over all
  spaces answered nothing and uncertain; run 5 had the campaign notes first). Scans holding one of its words
  ("Aktion": OCR word lists) were found by words and meaning, ranked before the notes inside `MEANING` and made the
  meaning look like noise. A query of at least five words, more function words than content words
  (`DriveContentSearchService::isQuestionQuery()`,
  `DriveContentSearchService::QUESTION_MIN_WORDS`, `DriveContentSearchRun::$isQuestion`) orders its `MEANING` hits by
  `meaningSimilarity` and reads the noise of the uncertainty guard over the candidates found by meaning only.
  Keywords ("e-bike leasing", "Präsentation zur Herbstaktion", "Brot backen in der Nacht") are unchanged. "Brot
  backen in der Nacht" (eight pictures of the body by meaning, not uncertain) is a test case of `qualityCut.meaningFloor`:
  its similarities stand apart enough for the spread guard, the floor answers it once set from the field values.
- **fix(search): a markdown file found by meaning ranks like any document**: the 3.14.0 demotion of markup passages
  ("zahn") applies to literal hits only; found by meaning, notes in markdown are prose (code stays last).
- **fix(search): a `MEANING` hit says `matchedBy` `MEANING`**: the words part found some of the query's words too, too
  few for a words class (the pair `MEANING` / `WORDS` of the scans).
- **perf(search): passages of the first 20 hits of a page** (`search.passageHitsPerPage`, 0 = all): each passage reads
  its document's stored text whole; the reads, not the cutting, made "eye" and "hand" spend 800 to 1130 ms.
- **fix(search): the place counts and facets are kept**: the page's passages, further matches and sentences no longer
  count against `search.enrichmentBudgetMilliseconds` (14 of 40 field answers skipped `PLACE_COUNTS`, `FACETS`); a
  folder search counts its space from the run of every space (one counting run less).
- **chore(deps): `mgamadeus/ddd-clouddrive` `^2.14.0`**: the client declares `meaningSimilarity`,
  `bestMeaningSimilarity`, `meaningSimilarityAtRank5` and `families` on every search route; an older client drops them.

Host notes: to tune, read `meaningSimilarity` and `bestMeaningSimilarity` / `meaningSimilarityAtRank5` of known wrong
and right meaning hits, then set `contentIndex.qualityCut.meaningFloor` and `meaningBesideWordsMinSimilarity` in the
host's `CloudDrive/Server/settings.php` (per stage if needed). `meaningBesideNamePrefixMaxLetters` 0 restores the old
behaviour for short queries. Hits past the 20th of a page come without `passage`, `page`, `line`: a screen showing
50 hits shows the match line of the first 20 (`search.passageHitsPerPage` 0 restores every passage, at its cost).

### Words of new files during an embedder outage

- **fix: a new file is found by the words of its text while the embedder is down.** The file's index task asked the
  embedder for its facts' vector before writing anything, so an outage failed the task as a whole: in the field two
  new files were found by name but not by a word of their text, and the CONTENT tasks of the backlog failed too (about
  90 `EMBEDDER_UNAVAILABLE` in 6 minutes). Now the task writes the facts and the passages by their words at once and
  owes the facts' vector to the file's CONTENT task (counted as points without a vector by the self-healing).
- **fix: a short back-off for transient causes, no attempts burnt.** A refused or failed document vector call starts
  a 15 s pause per embedder URL and profile (`DriveContentIndexService::DOCUMENT_EMBEDDER_FAILURE_PAUSE_SECONDS`,
  `DriveContentIndexService::DOCUMENT_EMBEDDER_FAILURE_PAUSE_KEY_PREFIX`, `DriveContentIndexService::isDocumentEmbedderPaused()`,
  `DriveContentIndexService::pauseDocumentEmbedderAfterFailure()`): file tasks send no vector request within it. A
  task that meets the embedder or the search service not answering (`DriveIndexTask::TRANSIENT_REASON_CODES`) is put
  back by `DriveIndexTasksService::deferTask()` with no attempt counted and no retry of the queue, due after 15 s,
  30 s, then every 60 s (`DriveIndexTask::TRANSIENT_RETRY_DELAYS_SECONDS`, `DriveIndexTask::DEFERRAL_MARKER`
  `(deferred n)` in `lastErrorCode`); it is never FAILED for such a cause. In the field two tasks tried once during
  an outage waited 13+ minutes after the recovery for the stale rule (30 min); now every owed task runs within about a
  minute after the embedder answers, with no command (docs/operations.md › Content index › Throughput under a backlog).
  The stale rule stays for lost jobs.

Operator: nothing to change.

### Preview lane from the delivery URL

- **fix: the preview lane no longer depends on a header the host forwards.** In the field 14 of 45 thumbnail reads of
  a host in `x-accel` mode landed on the 14 main slots and drew 429 `refusal=slots`: the lane was chosen only from
  `X-Drive-Call-Class`, and the documented host line `proxy_set_header X-Drive-Call-Class
  $upstream_http_x_drive_call_class;` sends nothing (inside `proxy_set_header` the variable already names the new
  upstream). E3 now answers a derivative, a `THUMBNAIL` read and an issue sent as `preview` with
  `/drive-content/deliveries/preview?token=…` (`DriveContentTokensService::PREVIEW_DELIVERY_PATH`,
  `DriveContentTokensService::buildDeliveryUrl()` with `$isPreviewLane`; `DriveContentGrantsService::isPreviewCallOfCurrentRequest()`);
  the token carries the lane (`DriveDeliveryToken::$isPreviewLane`, claim `l`) and the lane's path serves no other
  token (403 `TOKEN_INVALID`). The shipped nginx maps `$drive_delivery_lane` from `$uri` first, the header second
  (`location ~ ^/drive-content/deliveries(/preview)?$`). URLs issued before keep working on `/drive-content/deliveries`.
- **feat: the access log names the lane** (`lane=$drive_delivery_lane` at the end of the `drive` `log_format`).

Host / operator: an image of this release needs no host change; the lane survives the host's `X-Accel-Redirect`
(internal prefix + the path after `/drive-content`). Every `x-accel` host still replaces the one-line form by
`set $drive_call_class $upstream_http_x_drive_call_class;` and `proxy_set_header X-Drive-Call-Class $drive_call_class;`
in its internal location (docs/api.md 1.7): the header stays the fallback for URLs issued before. An nginx
configuration of your own maps the lane from the path as the shipped one does (and adds `lane=` to its log format).

## 3.14.0 (2026-12-13)

### Scanned PDFs after the sandbox failure, filter-only search, ranking, facets

- **fix: OCR and text extraction run again in multi-tenant mode** (`mgamadeus/ddd` floor `^4.7.1`): with 4.7.0 the
  second sandbox run in one working directory failed ("The sandbox info file cannot be created exclusively"), so
  pdftotext, then the render and tesseract of every page failed and scanned PDFs were stored `FAILED` /
  `EXTRACTION_FAILED`.
- **feat: `app:drive:index:text-backfill --reason=EXTRACTION_FAILED`** reads those PDFs again, OCR included
  (`DriveDocumentTextService::BACKFILL_REASON_EXTRACTION_FAILED`, `BACKFILL_REASONS`, `isBackfillCandidate()`); the
  default `NO_TEXT_LAYER` is unchanged. A run that fails again leaves the same state: the next run takes the PDF again.
- **fix: a tool OCR cannot start leaves the PDF waiting for OCR** (`ocrState` UNAVAILABLE, taken by the backfill)
  instead of failing the whole extraction.
- **feat: a search without words is a filter-only list in every scope**: every match, newest change first (files,
  then folders; `COALESCE(updated, created)`), no ranking, translation, correction or meaning; the answer says
  `orderedBy` `MODIFIED` (`DriveSearchService::ORDERED_BY_MODIFIED`). One space: unless the caller chose `orderBy`.
- **fix: `searchTimings`, `skippedStages` and the other release 2 answer fields reach the host**: the lock held
  `mgamadeus/ddd-clouddrive` 2.10.0, which does not declare them, so the service left them out (the host showed its
  own stages only). Floor `^2.13.1` (the filter-only search's `orderedBy`, the empty `query` of a space search).
- **fix: a typo found only by its translation is corrected**: when the typed words found nothing of their own (only
  translation or meaning hits) and each has at least 7 letters (`DriveSearchOutcome::MIN_LETTERS_TO_CORRECT_OVER_TRANSLATIONS`,
  `DriveSearchOutcome::isLongEnoughToCorrectOverTranslations()`, `DriveContentSearchRun::hasOwnWordHits()`), the
  `didYouMean` replaces the query as with no hit ("lernkatren" with "flashcards" -> `correctedQuery` lernkarten), the
  translations searched beside it. A shorter real word keeps its translation hits ("zahn" -> "tooth"; "zahl" offered).
- **fix: a literal hit only in passages of code or markup files (html, md, css, js, json, …) ranks after a
  translation found in a name, caption, description or tags** ("zahn": the picture captioned "tooth" before
  source.html and page.md; `DriveContentSearchService::findRankClassOrder()`, `isCodeOrMarkupPassageHit()`). Literal
  hits in other documents keep ranking above translations.
- **perf: facets of a type or time filtered search count from the page run's candidates** (gathered once without
  those filters, `DriveContentSearchRun::$unfilteredRun`; one query by id for the page): no second counting run.
  Locally (61 files, `kinds=PDF`): facets 31 -> 12 ms.

Host notes: after deploying, per tenant `app:drive:index:text-backfill --reason=EXTRACTION_FAILED --dryRun`, then
without `--dryRun`. A screen may show "newest first" when an answer carries `orderedBy` `MODIFIED` (client 2.13.1).

### The drive index heals itself

`app:drive:maintain` now heals what an outage of the embedder or the search service left, the way it already resends
previews; no operator command is needed (docs/operations.md › Content index › Self-healing,
`DriveIndexHealingService::runHealing()`, `DriveMaintenanceService::healContentIndex()`).

- **feat: FAILED index tasks of an outside cause come back.** A task FAILED `EMBEDDER_UNAVAILABLE`,
  `ENGINE_UNAVAILABLE`, `NOT_PROVISIONED` or `NOT_CONFIGURED` (a timeout answers as one of the first two) goes back to
  PENDING after `heal.retryPauseHours`, at backfill priority, at most `heal.maxRetries` times; then it is final, its last
  error starting with `RETRIES_EXHAUSTED: ` (`DriveIndexTasksService::retryFailedTasksOfOutsideCauses()`). The retry
  count is kept in `lastErrorCode` (` (maintenance retry 2)`): no schema change. A change of the file resets it. A task
  whose own work threw (`FAILED: <class>`) stays final. Not while the search service does not answer.
- **feat: points without a meaning vector are queued by the maintenance.** Their files (without a task row) at backfill
  priority, `heal.vectorsRatePerMinute` × 15 per run; passages left without a vector on purpose (`isDenseSkipped`)
  never count; nothing while no document embedder is configured. `app:drive:index:fill-missing-vectors` stays for
  all at once.
- **feat: a slow sweep over the files.** `heal.sweepRatePerMinute` × 15 files per run, a pass after another: a file
  that should be indexed but has no point is queued; a missing text is derived; a text whose extraction FAILED
  (`EXTRACTION_FAILED`, `SANDBOX_UNAVAILABLE`: a tool, the sandbox or a timeout) is derived again after
  `heal.retryPauseHours` until it failed `heal.maxRetries` + 1 times, then it is final with its reason (a damaged
  file). At most `heal.textRequestsPerRun` text derivations per run. The stored text counts the failures in a row
  (`DriveDocumentText::$failedExtractionCount`, `DriveDocumentText::$failedAt`; a text stored before counts as one and
  is retried at once).
- **feat: previews FAILED `ATTEMPTS_EXHAUSTED` get the same retry** (`DriveBlobDerivativesService::retryExhaustedDerivatives()`):
  after `heal.retryPauseHours`, at most `heal.maxRetries` times, then final with the new reason `RETRIES_EXHAUSTED`
  (`DriveBlobDerivative::FAILURE_RETRIES_EXHAUSTED`). File-caused reasons stay final.
- **feat: what the maintenance still owes is visible.** `app:drive:index:status` adds `pointsWithoutVector`,
  `failedTasksAwaitingRetry`, `failedTasksFinal`, `failedTasksByReason`, `healLastSweepAt`,
  `healLastSweepPassCompletedAt` and the pass counts; `/metrics` adds `drive_index_tasks_failed{reason_code,final}`,
  `drive_index_points_without_vector`, `drive_index_heal_last_sweep_timestamp_seconds`,
  `drive_index_heal_last_pass_completed_timestamp_seconds`. The sweep's place is kept in the tenant's store
  (`_maintenance/content.index-healing.json`, deleted by `app:drive:index:drop`).

Host / operator: no schema change, no new env. New settings `CloudDrive.Server.settings.heal` (defaults need no
action): `heal.vectorsRatePerMinute` 20, `heal.sweepRatePerMinute` 20, `heal.textRequestsPerRun` 10,
`heal.retryPauseHours` 6, `heal.maxRetries` 3 (0 = never retried). Per tenant, once after deploying:
`app:drive:index:text-backfill --reason=EXTRACTION_FAILED --dryRun`, then without `--dryRun` (the PDFs stored FAILED
under mgamadeus/ddd 4.7.0). Once after the update, the index tasks, texts and previews that FAILED during an earlier
outage are retried by the first maintenance runs (FAILED longer than six hours ago: at once; then with the pause, up to
`heal.maxRetries`); to keep them as they are, set `heal.maxRetries` 0. New reason code `RETRIES_EXHAUSTED` for previews and index tasks: an alert
on FAILED counts may name it. Subclasses: no signature changed.

### Web gateway

- **fix: one tenant's page of preview tiles is no longer refused.** The preview lane's share of one tenant was 75 % of
  the lane's slots or the pool's children, whichever was fewer (18 of 24): a page of 40 thumbnails drew 14 × 429
  `slots`, although reads beyond the 24 children only wait a moment in the pool's queue. It is now 75 % of the lane's
  slots (48 of the shipped 64; `DriveAdmissionSlotFile::isAdmissibleCall()`, docs/operations.md › Web gateway ›
  Preview lane).
- **feat: the access log names the refusal.** The `drive` `log_format` of the shipped `docker/nginx.conf` ends in
  `refusal=$sent_http_x_drive_refusal`: `slots` (no free slot) or `rate` (the request budget) on a 429, `-` otherwise.
  Host / operator: an nginx configuration of your own adds the same field to tell the two apart.

## 3.13.0 (2026-12-13)

### Field retest of 3.12.0

- **fix: a "translation" that is the query spelt right is the correction.** The host's model gave "lernkarten" for
  "lernkartne"; it was searched as a translation and the typo stayed uncorrected. A translated term within two edits
  of the query (one from five letters, none below; `DriveSearchService::findSpellingOfTranslatedTerms()`) leaves the
  translations and is searched as `correctedQuery` with every name class; the other translations are searched beside it.
- **fix: a word recognised as a filter leaves the translations too** ("Auge Bild" with "eye image": "image" is no
  longer searched; `applyQueryUnderstanding()`).
- **feat: the answer says what it left out and how long it took**: `skippedStages` (`DriveSearchService::SKIPPED_STAGE_MEANING`,
  `SKIPPED_STAGE_FURTHER_MATCHES`, `SKIPPED_STAGE_MEANING_SENTENCES`, `SKIPPED_STAGE_PLACE_COUNTS`, `SKIPPED_STAGE_FACETS`;
  `DriveContentSearchPage::$skippedStages`) and `searchTimings` (the `Server-Timing` value). The ranking and the quality
  cut run on every path; a skipped meaning part (query vector past `meaningDeadlineMilliseconds`) leaves no meaning hits
  to cut, which explains `belowCutCount` 0 on the slow field searches.
- **fix: inside a rank class a file found by its facts (name, caption, description, tags) comes before one found in a
  passage, and a passage of a code or markup file last** (`DriveContentSearchService::findMatchedPartOrder()`); the
  family of an index hit is read from the index again (`DriveIndexPointPayload::fromEnginePayload()` dropped it).
- **perf: one query embedding per request.** The spelling-correction run, the place counts and the facets reuse the
  page run's embedding (`DriveContentSearchRun::$queryEmbedding`, new optional last parameter of `searchContentPage()`,
  `countContentHits()`, `runCandidateSearch()`); the field's second content search embedded again (1.5 s).
- **perf: place counts over all spaces reuse the searched spaces and their system-node rights** (new optional
  parameters of `countSearchPlaces()`).
- **perf: passages**: `DriveDocumentText::getJoinedText()` joins the pages once per text (was once per passage and
  line lookup), `findLineOfOffset()` counts lines on the bytes.

Host notes: nothing to change. A client release that declares `skippedStages` / `searchTimings` passes them on.

## 3.12.0 (2026-12-13)

### Spelling correction regression, SOME_WORDS cap

- **fix: a correction no longer replaces a real word whose translations hit.** `autoCorrect` searched "zahn" as "zahl"
  (dropping the eye-tooth file found by the translation "tooth") and "gewinnspiel preise" as "gewinnspiel reise" (0
  hits). Now the correction replaces the query only when the query and its translations found no file by a word (only
  `MEANING` hits or none: `DriveSearchOutcome::isCorrectionAllowed()`, `DriveContentSearchRun::hasWordHits()`) AND the
  corrected query finds a literal hit; else it is offered as `didYouMean` only.
- **feat: `qualityCut.someWordsMaxHitsAboveCut` (5; 0 = no cap)**: beside a hit of any other class above the cut
  (meaning included), only the best five hits holding some of the words stay above it
  (`DriveContentSearchService::markSurplusSomeWordsHitsBelowCut()`); "e-bike leasing" over all spaces showed 47 of
  them.

### Search latency, embedder refusals

- **feat: every search answers its stages as `Server-Timing`** (`understand`, `spaces`, `run`, `spelling`, `folders`,
  `placeCounts`, `facets`, `total` and the content phases `content-*`, new `content-rank`;
  `DriveSearchService::buildServerTiming()`, `DriveRequestSubscriber::ATTRIBUTE_SERVER_TIMING`); a search of
  `DriveSearchService::SLOW_SEARCH_MILLISECONDS` (1000) or more logs them as a warning.
- **fix: `placeCounts` and `facets` no longer run the search again.** The page run ranks 400 candidates when either is
  asked and both reuse it (`DriveContentSearchRun::$candidateLimit`, `DriveSearchService::isRunComplete()`,
  `searchContentPage(..., $minCandidateLimit)`); before, each ran its own 400-candidate run. Measured on 12 spaces x 20
  files: 545 ms -> 287 ms median (placeCounts 130 -> 3 ms, facets 198 -> 18 ms).
- **perf: the words and the meaning ranking go to Qdrant at once** (two requests in flight).
- **feat: `search.enrichmentBudgetMilliseconds` (1500; 0 = no budget)**: past it the page comes without further
  matches, matched sentences, place counts and facets (`DriveContentSearchService::isEnrichmentBudgetSpent()`).
- **fix: a refusing query embedder (4xx, 5xx, no connection) answers by words at once and is paused for 15 s**
  (`DriveContentIndexService::QUERY_EMBEDDER_FAILURE_PAUSE_SECONDS`): one attempt, no retry, no request meanwhile, the
  cause logged once. A timeout keeps the 30 s skip of that query.
- **fix: no empty text reaches the embedder** (`DriveOpenAiCompatibleTextEmbedder` refuses it before the request).
- **fix: the matched-sentence step pauses for 300 s after a call past its deadline**
  (`DriveContentSearchService::MEANING_SENTENCES_PAUSE_SECONDS`, logged once): an aborted call of 32 sentences still
  occupied a single-slot CPU query embedder, and the next searches' query vectors queued behind it.
- **feat: query vectors on the index embedder are logged once an hour** (`PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL` not
  set: searches wait behind index batches).

Host notes: no action needed. Ops: Ollama logs a call the service aborted as `400` with the elapsed time (1.5 s = the
query deadline `meaningDeadlineMilliseconds`, 300 ms = `meaningMatchDeadlineMilliseconds`); these are not bad inputs.
Give the query embedder its own CPU (a request of at least one core) and set `PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL`;
on a starved embedder set `search.meaningMatchDeadlineMilliseconds` to 0. Read `Server-Timing` in the browser's network
panel or the warning log to see which stage is slow.

## 3.11.0 (2026-12-13)

### Search field retest: whole-word translations, cuts of weak hits, the breaker message

- **fix: a translation matches whole words only.** `ohr` → `ear` no longer finds `feel-fear.png`; a term of several
  words (`spring sale`, `quantum physics`, `back tooth`) finds only files holding all of them (one index query per
  term), names and descriptions are read as words, not substrings.
- **fix: a translation equal to the query but for case, spaces and hyphens is dropped** (`E-Bike-Leasing` for
  `e-bike leasing`).
- **fix: translation hits beside a name hit go below the cut** (`lernk`, `english-body-emotion-cards`: names, not words
  to translate; `qualityCut.translationsBesideNameHits` true keeps them), and **without a name or all-words hit at most
  `qualityCut.translatedOnlyMaxHitsAboveCut` (10) translation hits stay above the cut** (`quantenphysik`,
  `Frühjahrsaktion Hauptpreis`; 0 = no cap).
- **fix: translations no longer hide a spelling correction.** A search with only translation hits gets `didYouMean`
  / `correctedQuery` (`lernkraten`); a corrected search drops the translations of the misspelt word.
- **fix: weak meaning hits beside a word hit go below the cut.** A `MEANING` hit stays above the cut beside a file
  found by its words only with `qualityCut.meaningBesideWordsMinShare` (0.9) of that file's similarity; without a
  similarity of the word hit, only when the meaning hits stand apart (`auge`, `wut`).
- **fix: the uncertainty guard also fires beside `SOME_WORDS` hits** (`gewinnspiel preise`: ten logos by meaning and
  one file holding one word answered without `isMeaningUncertain`).
- **docs: a machine caption ranks as content** (`ALL_WORDS`, deliberate), also when the description holds the word
  only inside a compound; `DESCRIPTION_WORDS` stays for the file's own description and tags.
- **fix: `--all-tenants` names why a tenant is skipped.** "its breaker is open" only when the control store holds an
  open breaker; a store that cannot be read (a blocked connection) is named with its error class and message, without
  hosts, addresses or credentials. The exit code stays 75.

Host/operator notes: new settings `contentIndex.qualityCut.meaningBesideWordsMinShare` (0.9),
`translationsBesideNameHits` (false), `translatedOnlyMaxHitsAboveCut` (10); defaults apply without a change. No
schema change, no reindex.

## 3.10.0 (2026-12-13)

### Search release 2: places, facets, understood words, spelling, translations, rank fixes

- **feat: new request parameters on C3 and C4** (all optional, every new answer field nullable or false by default;
  `docs/api.md` 4.16.1, `docs/openapi.yaml`): `recognizeFilters` (type words, `*.pdf` / `.pdf` patterns and time
  words become filters: `recognizedFilters` with `recognizedAs`; a pattern alone lists the type newest first),
  `declinedRecognizedFilters`, `autoCorrect` / `literalQuery` (`didYouMean` from pg_trgm on the names when nothing is
  found literally, `correctedQuery`, `originalQueryHadNoHits`; `lernkraten` finds `lernkarten.typ`), `placeCounts`
  (hits above the cut of folder, space and all spaces without their hits, `isAtLeast` at the candidate limit),
  `facets` + `timeZone` (`families`, `recentPeriods` TODAY / LAST_7_DAYS / LAST_30_DAYS / THIS_YEAR in the reader's
  zone), `unreadable` (SCANNED_PDF, PICTURE_WITHOUT_DESCRIPTION: lists those files; `unreadableFiles` splits
  `unreadableFileCount`), `translatedTerms` (the host's translations of a short query: rank class
  `TRANSLATED_WORDS` below the literal classes, `matchedBy` `TRANSLATION`, `translatedTerm`).
- **feat: further answer fields**: per item `folderNames`, `furtherMatches` (more passages of the same file),
  `meaningMatchRange` with `meaningMatchText` (the passage sentence closest to the query); per answer
  `isMeaningUncertain`.
- **fix: description words no longer outrank names and text.** A hit whose words stand only in the description or
  tags (an AI picture's stored generation prompt) is the new class `DESCRIPTION_WORDS`, below `TRANSLATED_WORDS`,
  scored down by the description's length, below the cut when the search has name or text hits, and always below it
  when the words stand there only inside compounds (`hand` in `hand-drawn`; the index splits words at hyphens, so the
  check reads the description). Holds for files already indexed (decided at query time).
- **fix: meaning-only answers that do not stand apart are cut.** When every hit above the cut is a `MEANING` hit and
  the best similarity is less than `qualityCut.meaningUncertainMinSpread` (0.1, a share of the best) above the fifth
  best meaning candidate, or below `qualityCut.meaningUncertainBestScoreFloor` (0 = off), all go below the cut and
  the answer says `isMeaningUncertain`.
- **fix: a search without words** (filters only, e.g. `*.pdf`) lists by type (files, folders, links), within each the
  newest change first (before: by name).
- **Cost:** 91 ms plain, 116 ms with `placeCounts` and `facets`, 133 ms with every parameter (reference server, 40
  files, fake embedder, median of 7).

### Host / operator (search release 2)

- No schema step: pg_trgm is already required; the new counts and facets read the existing tables.
- New settings with defaults (`config/app/CloudDrive/Server/settings.php`, tenant files may override):
  `search.queryLanguages` (de, en), `search.spelling.minWordSimilarity` (0.5), `search.furtherMatchesPerHit` (3),
  `search.meaningMatchDeadlineMilliseconds` (300), `contentIndex.qualityCut.meaningUncertainMinSpread` (0.1),
  `contentIndex.qualityCut.meaningUncertainBestScoreFloor` (0.0; raise it for your embedder above `meaningMinScore`).
- An own `DriveContentIndex` implementation adds `findFurtherPassagesOfNodes()` (an empty set is a valid answer).
- The screen needs the client release that declares the parameters (mgamadeus/ddd-clouddrive 2.10.0 or later); an older
  client sends none and sees the answers as before. Query translation runs in the host (ddd-clouddrive's
  `CloudDrive.settings.search.queryTranslation.model`).

### Host / operator (content index throughput)

- **Schema:** `app:drive:schema:apply` per tenant adds `DriveIndexTasks.priority` and its index. Until then everything
  runs as before (the queue's order); the waiting tasks of a tenant keep priority 0 (backfill) after the step, so every
  change made after it overtakes them at once.
- **Nothing to configure:** `factsFirst`, `freshFirst`, `reuseVectors` are on, `chunk.maxDensePerFile` 64,
  `maxSecondsPerTaskRun` 60. A tenant that wants a file to appear only whole sets `contentIndex.factsFirst: false`;
  every passage with a meaning vector again: `chunk.maxDensePerFile: 0`.
- **Embedder (measured, Ollama Qwen3-Embedding-0.6B, 4 CPUs):** about 55 passages of 1200 characters a minute;
  `num_thread` above the CPU limit is 2.6 times slower (8 threads on 4 CPUs), `OLLAMA_NUM_PARALLEL=2` and larger batches
  add no throughput. More throughput needs more cores (a limit of 8 with `num_thread 8`, or a second embedder replica
  with `drive_index` at 2 replicas); `embedder.batchSize: 2` shortens a query's wait behind an index batch. Do not
  change `chunk.characters`, `chunk.overlapPercent` or the model while a backlog drains (every vector again).
  `docs/operations.md` › Content index › Throughput under a backlog.
- **Check a captioned or OCR'd folder at once:** `app:drive:index:reindex --tenant=<id> --nodes=<folder id> --now`.

### Changed

- **Fresh first** (`contentIndex.freshFirst`): index tasks carry a priority — an operator's reindex 40, a change 20
  (upload, new version, rename, move, description, trash, and every text or OCR result and machine caption of the
  file's blob), the passage vectors a change owes 5, a backfill 0 (reconcile, a space indexed again,
  `fill-missing-vectors`), its vectors −15 — and a `drive_index` job runs the most urgent waiting task
  (`DriveIndexTasksService::claimNextTask()`), not the one it was sent for. A new upload, a caption or an OCR result is
  indexed within a job, whatever backlog waits; tenants keep their shares of the consumers.
- **Facts first** (`contentIndex.factsFirst`): a file's task writes its facts and every passage by its words in one job
  (found by name and words at once) and leaves the passages' meaning vectors to a task of scope `CONTENT`; that task
  makes at most `maxPassagesPerTaskRun` vectors within `maxSecondsPerTaskRun` per job. Before, a file appeared only
  when its last vector was made, and a backlog file of 400 passages held the embedder for 6–16 minutes first.
- **No vector made twice** (`contentIndex.reuseVectors`): the facts keep their vector while their text is the same
  (before, every run embedded them again, a new text file twice); a new version embeds only its changed passages (the
  previous version's stored vectors are reused by the passage's text); a changed `chunk.maxPerFile` keeps the stored
  vectors; an identical passage within a file is embedded once.
- **A cap per file** (`contentIndex.chunk.maxDensePerFile`, 64): the passages past it are found by their words only
  (marked `isDenseSkipped`, not counted by `fill-missing-vectors`); a file costs the embedder at most about 65 vectors.
- `app:drive:index:status`: `pendingChangeTasks`, `oldestChangeTaskAgeSeconds`, `pendingContentTasks`.

### Added

- **`app:drive:index:reindex --nodes=<id>[,…] [--now] [--maxSeconds=600]`** (`DriveIndexReindex`): chosen files or
  folders indexed again ahead of every waiting task; `--now` runs their tasks, the files below a folder and their
  passage vectors in the command and reports what is left.
- **`app:drive:renditions:retry-failed`** (`DriveRenditionsRetryFailed`,
  `DriveBlobDerivativesService::retryFailedOfficeRenditions()`): Office documents whose rendition failure marker
  (`<blob key>.rendition.failed`) blocks them for good — previews FAILED `OFFICE_UNCONVERTIBLE`, "the PDF rendition
  failed before" — are converted again: the marker is deleted, the FAILED `OFFICE_UNCONVERTIBLE` previews go back to
  PENDING and the `drive_render` job is sent. The blobs come from those FAILED rows (or `--blob=<id>`), at most
  `--limit` (500) per run; `--reason=CONVERSION[,TIMEOUT,…]` keeps those whose marker has one of the codes; `--dryRun`
  lists the blob ids per reason and changes nothing. Multi-tenant: `--tenant=<id>` or `--all-tenants`.
  **Operator:** for markers written by an older or broken setup, per tenant
  `app:drive:renditions:retry-failed --tenant=<id> --dryRun`, then the same without `--dryRun` (with `--reason=CONVERSION`
  to leave documents that are no Office files, `NOT_A_DOCUMENT`, as they are). No schema step.

### Fixed

- **`app:drive:derivatives:backfill --family=OFFICE` no longer depends on the pod it runs in.** It skipped Office
  documents with "no converter sandbox in multi-tenant mode" when it ran in a pod without the sandbox's runtime (a
  maintenance pod on the default runtime), although the `drive_render` consumers run the sandbox. It now checks only
  the tenant's switches (`officeRenditions.enabled`, `derivatives.office.enabled`) and names the one that is off
  (`DriveBlobDerivativesService::findOfficeBackfillSkippedReason()`); the sandbox is checked where the job runs, and a
  job whose consumer cannot run it ends NOT_APPLICABLE `OFFICE_RENDITIONS_OFF`, which a later backfill requests again.

## 3.9.0 (2026-12-13)

### Host / operator

- **Machine captions are ON by default.** From this version every picture without a description is offered to the
  host for captioning (K19) wherever the content index and previews run; a host with `mgamadeus/ddd-clouddrive` and a
  vision model in `mgamadeus/ddd-ai` then sends the picture's TILE (960 px) to its configured vision provider. To keep
  a tenant's pictures away from any model, set `contentIndex.captions.enabled: false` in that tenant's file (no
  release, no restart of the consumers): K19 lists nothing, K20 answers 409 `CAPTIONS_OFF`, and files indexed again
  leave existing captions out. The host has its own switch too (`CloudDrive.settings.captions.enabled`).
- **Captions run from the host:** ddd-clouddrive 2.9.0+ with ddd-ai 4.5.0+ (a vision model set in the host's config;
  the packages fix none). The host runs `app:clouddrive:captions:generate --dryRun` first, then registers it as a cron
  every few minutes (per tenant on multi-tenant hosts); nothing is captioned without that cron.
- **Image (OCR):** the image now carries `tesseract-ocr` with `tesseract-ocr-deu` and `tesseract-ocr-eng`; the build
  checks both languages. An own image installs them (another language: its `tesseract-ocr-<lang>` package and
  `contentIndex.ocr.languages`). L1 `ocrProblem` names what is missing.
- **CPU (OCR):** about 2 to 6 s of one core per scanned A4 page at 200 dpi in `drive_derive`; with the defaults at most
  20 pages and 300 s per document. Plan `drive_derive`'s CPU for the scans a tenant brings; lower
  `contentIndex.ocr.maxPages` or switch OCR off per tenant (`contentIndex.ocr.enabled: false`).
- **Backfill (OCR) per tenant:** `app:drive:index:text-backfill --tenant=<id> --reason=NO_TEXT_LAYER --dryRun` counts
  the scans stored before, then the same without `--dryRun`, in steps with `--limit`.
- No schema step: captions and the unreadable marks are rows of `DriveBlobDerivatives` (kinds CAPTION and TEXT_STATE);
  without that table both are off and `unreadableFileCount` is null.

### Added

- **OCR of scanned PDFs.** A PDF page whose text layer has fewer than `contentIndex.ocr.minTextLayerCharacters` (20)
  characters is rendered by `pdftoppm` and read by `tesseract` in the `drive_derive` job (never on web; each step an
  isolated process, in the converter sandbox in multi-tenant mode), at most `ocr.maxPages` (20) pages and
  `ocr.maxDocumentSeconds` (300) per document, languages `ocr.languages` (`deu`, `eng`). The text feeds CONTENT points
  with their page numbers; a search hit on such a page answers `isReadByOcr`. The stored text records `ocrPageNumbers`,
  `ocrState` and `ocrLanguages` (`DriveOcrService`, `DriveOcrSettings`). L1 answers `ocrEnabled` and `ocrProblem`
  (tools, sandbox, language data missing), `/metrics` `drive_ocr_problem`.
- **`app:drive:index:text-backfill`** `--reason=NO_TEXT_LAYER [--family=PDF] [--limit=1000] [--dryRun]`: PDFs stored
  before OCR (or while it was off or unavailable) are read again on `drive_derive`, newest first; `--dryRun` counts and
  lists the blobs. `--tenant=<id>` or `--all-tenants`.
- **Machine captions of pictures (K19, K20).** The host lists pictures without description whose TILE is READY (K19
  `GET /api/drive/system/captions/candidates`), captions them with its own vision model and writes the caption back
  (K20 `PUT /api/drive/system/nodes/{driveNodeId}/caption`). The service keeps it per blob, apart from the description
  people write (`DriveBlobCaption`: text, English keywords, visible text, language, model, input kind, date; foreign
  text, cleaned and capped), as a derivative row CAPTION (no object, no schema step), and indexes it with the file's
  facts; a second K20 replaces it (another model, another input kind). The service itself never calls a model.
- **Search answers.** A picture found by its caption answers `meaningMatchText` (the matched sentence, visible text or
  keyword) and its caption as match line when it has no description or tags; the C3 / C4 answer carries
  `unreadableFileCount` (pictures without description, tags or caption and PDFs without text that OCR did not read, in
  the searched scope). The fields reach a host from ddd-clouddrive 2.9.0 (the client release that declares them).
- Settings `contentIndex.ocr` (`enabled` true, `languages`, `maxPages`, `resolutionDpi` 200, `pageTimeoutSeconds` 60,
  `maxDocumentSeconds`, `minTextLayerCharacters`; tenant overlay: `enabled`, `languages`, `maxPages` lower only) and
  `contentIndex.captions` (`enabled` true, `maxCandidatesPerPage` 200; tenant overlay: `enabled`).

## 3.8.0 (2026-12-13)

### Added

- **Office documents get the pictures of their first page.** Where Office renditions are on for the tenant
  (`officeRenditions.enabled`), a released docx, xlsx, pptx, odt, ods or odp gets THUMBNAIL, TILE and PREVIEW from
  page 1 of its PDF rendition. The `drive_render` job makes the rendition at upload (`<blob key>.rendition.pdf`, the
  object a reader's rendition uses: an existing one is reused, a document is never converted twice) within the
  rendition's caps (`maxSourceBytes`, `maxPages`, `timeoutSeconds`, the converter sandbox), then draws page 1 like a
  PDF. Its rows have less priority (`DriveBlobDerivativesService::OFFICE_PRIORITY_OFFSET`) and its job waits
  `derivatives.office.queueDelaySeconds` (60) in the queue: pictures and PDFs of the same upload go first. A document
  the converter refused is FAILED `OFFICE_UNCONVERTIBLE` and never converted again; renditions off while a job waits is
  NOT_APPLICABLE `OFFICE_RENDITIONS_OFF` (the backfill asks again once they are on). Without renditions nothing
  changes: no rows, no preview fields. doc, xls and ppt have no rendition and get no picture.
- **Text files get an excerpt.** A released text, code, CSV, Markdown, JSON or YAML file (passive `text/*` or served
  as text; never HTML, XML, JavaScript) gets the kind EXCERPT (variant `text`): its first lines as plain text, read
  from the first 16 KiB, at most `derivatives.excerpt.maxLines` (8) lines and `maxCharacters` (600), controls,
  text-direction and invisible characters written as `<U+XXXX>` (Core's `UnsafeNameCharacters` set). Kept in the
  row's `placeholder` (no object, no schema step); list items and file cards carry it as `previewExcerpt`
  (`previewState` its state, `previewKinds` empty). It does not depend on the content index (whose stored text
  exists only where the index is on).
- **`app:drive:derivatives:backfill`** `[--family=PICTURE,PDF,TEXT,OFFICE] [--limit=1000] [--dryRun]`: previews of
  released files without them requested now (low priority, newest first, Office last and only where renditions are
  on); `--dryRun` counts per family and lists blob ids. `--tenant=<id>` or `--all-tenants`. The maintenance's
  backfill takes text files and Office documents too.
- Settings `derivatives.office.enabled` (true; tenant overlay can only switch it off, allowlisted) and
  `derivatives.office.queueDelaySeconds` (60), `derivatives.excerpt.maxLines` (8) / `maxCharacters` (600).

### Fixed

- **perf: the staged-changes mark of a file list reads an index.** Every children, search and trash list asks which of
  its nodes have staged working copy changes (`DriveWorkingCopiesService::findNodeIdsWithStagedChanges()`, by space and
  node ids); `DriveWorkingCopyEntries` had no index on the node. New index `(driveSpaceId, driveNodeId)` on the entity
  (`app:drive:schema:apply` adds it; nothing to do by hand). Measured on the children list of 60 pictures with READY
  previews: 13 statements, the same as for 2 items (no read per item); the new `ChildrenListingQueryCountTest` holds
  that.
- **The issue of a preview runs on the preview lane.** A folder page of tiles sends two requests per tile: the issue
  E3 `POST /api/drive/deliveries` and the read `GET /drive-content/deliveries`, both with `X-Drive-Call-Class: preview`.
  Only the read had the preview lane (3.5.1); the issues took the 14 main slots (11 without the background reserve)
  beside the screen's other calls and were refused 429 `slots`, which the host's content route answered its browser as
  503 (about one tile in ten of a 20-picture folder). The shipped nginx now admits the issue sent as `preview` on the
  lane like its read (`location = /api/drive/deliveries`: the lane's admission, slot file and FPM pool `preview`);
  without the header it stays on the main lane. Its budget was already the preview one (3.7.0). Tests: the location in
  `docker/nginx.conf`, the gateway emulation's lane, and an issue answering 200 on the lane while the main lane is
  full (`PreviewLaneTest`).

### Host / operator

- **An nginx configuration of your own** adds the location `= /api/drive/deliveries` as the
  delivery read's (`auth_request /internal/drive-admit-delivery`, `fastcgi_pass $drive_delivery_upstream`, the lane's
  `DRIVE_SLOT_*` parameters); without it the issues stay on the main slots as before. `mgamadeus/ddd-clouddrive` 2.8.0
  also sends a gateway refusal of an issue again instead of failing the tile.
- **Switch:** Office pictures need `officeRenditions.enabled` on (platform or tenant file; off by default). Only then
  do Office documents get pictures; a tenant switches the conversion at upload off with
  `derivatives.office.enabled: false` (renditions stay on demand). Text excerpts need nothing.
- **Image:** the image already carries LibreOffice and the converter sandbox (Converter isolation); an own image
  needs both for Office pictures, nothing new for excerpts. Previews need no schema step; the release's only schema
  change is the index of the staged-changes mark (Fixed above: `app:drive:schema:apply` before the image, as always;
  the code runs before it exists). All steps in order: `docs/operations.md` › Rollout / Upgrade › 3.8.0.
- **Backfill per tenant:** after switching renditions on, `app:drive:derivatives:backfill --tenant=<id> --family=OFFICE
  --dryRun` counts the documents, then the same without `--dryRun`, in steps with `--limit`; `--family=TEXT` for the
  excerpts of existing text files (cheap). Otherwise `app:drive:maintain` backfills `backfill.ratePerMinute` × 15
  blobs per run.
- **CPU:** one LibreOffice conversion per Office document, typically 2–10 s of one core, up to
  `officeRenditions.timeoutSeconds` (120) for a large deck or sheet, in the `drive_render` consumer; plan the backfill
  of a tenant with many Office files (requests of at least 500m for `drive_render`, Resources).
- **Clients:** `previewExcerpt` is new on list items and cards (mgamadeus/ddd-clouddrive passes it through); a client
  shows it as text, never as markup. Office pictures reach clients through the existing `previewKinds` / `tileUrl`.

### Search

- **feat: every content search ranks by class and cuts weak hits.** Hits come as `EXACT_NAME` > `NAME_PREFIX` >
  `PHRASE` > `ALL_WORDS` > `MEANING` > `SOME_WORDS` (`rankClass`, `searchScore`), each with name and passage highlights
  in UTF-16 ranges, `pageKind` (`PAGE`, `SLIDE`, `SHEET`) and `line`. A meaning-only hit needs
  `contentIndex.qualityCut.meaningMinScore` (0.32) and at most `meaningRelativeMargin` (0.05) below the best meaning; a
  hit holding some of the words needs `minWordCoverage` (0.5) and at most `maxWordCoverageGap` (0.25) below the best;
  the rest is counted (`isQualityCutApplied`, `belowCutCount`) and answered marked only with `includeBelowCut=true`.
  The answer names its `scope` (`FOLDER` with subfolders, `SPACE`, `ALL_SPACES`, `CONNECTED_DRIVE`). Reserved fields
  (null): `facets`, `recognizedFilters`, `didYouMean`, `unreadableFileCount`, `meaningMatchText`, `furtherMatches`.
  docs/api.md 4.16, docs/openapi.yaml.
- **fix: `inFolderId` narrows the index query.** The content search of a folder asked the index for the best points of
  the whole space and filtered afterwards, so a folder's files were lost among the others; the query now carries the
  folder (`ancestorNodeIds`).
- **fix: one-word queries across languages.** A picture known only by its description ("an eye") is found for "auge":
  `factsMeaningScoreFloor` 0.5 → 0, `denseScoreThreshold` 0.35 → 0.25, the default `queryPrefix` asks for any
  language; the quality cut keeps only hits near the best meaning. Query vectors are cached per query prefix.
- **perf: about 1 s per search.** Names never wait for the index; `meaningDeadlineMilliseconds` 4000 → 1500; the
  passages of a page are read in one parallel round; function words (`gibt`, `finde`, `show`, …) never count; a search
  over 1 s logs its phases (`[CloudDrive] content search took …`).
- **feat: `app:drive:index:fill-missing-vectors [--dryRun] [--limit=10000] [--format=json]`** counts the points
  without a meaning vector (FACTS and CONTENT) and queues an index task per file holding one.
- **refactor: typed surface of the ranking.** `DriveContentSearchService::markHitsBelowQualityCut()` takes
  `DriveContentSearchCandidates` (of `DriveContentSearchCandidate`: hit, index hit, word coverage) and
  `DriveDocumentTextService::findTextsOfBlobs()` answers `DriveBlobDocumentTexts` (`findTextOfBlob()`) instead of
  arrays. The derivative queries build their `"variant" IN (…)` placeholders from `DriveBlobDerivative::JOB_VARIANTS`.

### Host / operator (search)

1. **No re-embedding** for this release: the prefix change is on the query side only.
2. **New settings** (`contentIndex`): `qualityCut.enabled` (true), `qualityCut.meaningMinScore` (0.32),
   `qualityCut.meaningRelativeMargin` (0.05), `qualityCut.minWordCoverage` (0.5), `qualityCut.maxWordCoverageGap`
   (0.25). Changed defaults: `meaningDeadlineMilliseconds` 1500, `factsMeaningScoreFloor` 0, `denseScoreThreshold`
   0.25, `embedder.queryPrefix`. A value you set yourself wins: remove an explicit `factsMeaningScoreFloor: 0.5` to get
   cross-language picture hits.
3. **Per tenant, once:** `app:drive:index:fill-missing-vectors --dryRun --tenant=<id>` (or `--all-tenants`) shows
   `factsPointsWithoutVector` / `contentPointsWithoutVector`; when either is above 0 and the embedder answers, run it
   without `--dryRun` and let the `drive_index` workers drain. Needs Qdrant 1.13 or later.
4. **Embedder:** Qwen3-Embedding-0.6B keeps working; for clearly separated one-word cross-language hits switch to
   `qwen3-embedding:4b` (`embedder.model`, `dimensions` 2560; a new embedding profile, full reindex by
   `app:drive:index:reconcile`). docs/operations.md › Content index.
5. The answer fields reach clients with mgamadeus/ddd-clouddrive 2.8.0, which carries them; an older client ignores
   them.

## 3.7.2

### Fixed

- **No ImageMagick time limit in the image.** `docker/imagemagick-policy.xml` set a `time` resource of 60 s, and up to
  3.7.1 Core's `RasterImageDecoder` set 30 s (the preview job restarted that clock before each step). On ImageMagick 6
  (the image's) an exceeded time limit does not throw: it ends the whole PHP process (`php: time limit exceeded …
  GetImagePixelCache`, exit code 1), and its clock is process-wide, so a long-running consumer could die on a small
  picture. The policy drops its `time` line, and mgamadeus/ddd 4.7.0 (the new floor) sets no time limit and lifts a
  finite one before every read. The preview job keeps its one-thread cap and applies the decoder's limits as before;
  its comments no longer speak of a clock. A picture's time is bounded by the queue supervisor's HANDLE deadline
  (300 s on the wall clock for `drive_render`) and, for CPU, by the job's PHP time limit (180 s).
  `ImageConfigTest::testImageMagickHasNoTimeLimit()` fails on a policy `time` line, a `MAGICK_TIME_LIMIT` setting and
  a `RESOURCETYPE_TIME` in the source. The death cause `DECODER_TIME_LIMIT` stays for older images and host policies.

### Host / operator note

- The image no longer limits ImageMagick's time. mgamadeus/ddd **4.7.0** is the floor. No schema step
  (`app:drive:schema:apply` is a no-op). A policy of your own mounted over `/etc/ImageMagick-6/policy.xml` must drop
  its `time` resource: from Core 4.7.0 `app:untrusted-input:check-runtime` reports `imagemagick-time-limit` UNSAFE
  (exit 1) on ImageMagick 6 while it is there. Set no `MAGICK_TIME_LIMIT` on any role. `docs/operations.md` › Rollout /
  Upgrade › 3.7.2 and › Previews › CPU and ImageMagick's time.
- No public or protected signature changed since 3.7.1 (`src/` changes comments only); a host that extends
  `DriveBlobDerivativesService` or `DriveQueueSupervise` changes nothing. The lock moves only mgamadeus/ddd (4.5.0 →
  4.7.0).

## 3.7.1

### Fixed

- **Ordinary photos no longer kill the `drive_render` consumer.** The preview job set ImageMagick's `jpeg:size` to a
  4096 px square. On ImageMagick 6 (the image's), a JPEG with an edge below 4096 px got a scale of 0 and libjpeg
  answered with a 2× **upscale**: a 12-megapixel phone photo (often under 1 MB) was decoded as 48 megapixels. A
  24–48 megapixel photo was decoded whole, and every kind was cut from that full picture. Core's `RasterImageDecoder`
  gives ImageMagick a 30 s `time` limit on the wall clock. ImageMagick 6 does not throw at that limit: it ends the
  whole process (`php: time limit exceeded … GetImagePixelCache`, exit code 1), and it counted the decode, every kind
  and the uploads between them. On a CPU-starved pod (20m requested on a busy node) 1–2 % of ordinary JPEGs passed
  30 s and took the consumer with them, 20–80 s after pickup. Those deaths were counted towards the tenant's queue
  quarantine. Now the job reads the picture's size from its header first (`RasterImageDecoder::probe()`; nothing is
  decoded above its cap, so a pixel bomb is FAILED `TOO_MANY_PIXELS`). A JPEG of at least
  4096 px is shrunk on load to the PREVIEW edge in its own aspect (`buildJpegDecodeSizeHint()`); a smaller one is
  decoded whole, never enlarged. The picture is scaled once to 2048 px, and every kind is cut from that. ImageMagick's
  clock starts again before the decode, after it and before each kind, and ImageMagick runs with one thread. On the
  image, under a 5 % CPU quota: a 12 MP JPEG used to die at 30 s and now finishes, with peak memory down from 580 MB
  to 280 MB.
- **A poison picture ends FAILED, not in a loop of deaths.** When a job's consumer died, its redelivery found the rows
  RUNNING and did nothing. The rows waited 30 minutes for the maintenance, which sent a new job that died again (up to
  `maxAttempts`). Now each death of a render process is counted on the picture's rows (`failureDetail`
  `process deaths: <n>` while PENDING or RUNNING), once, whichever path finds it: a RUNNING row older than 30 minutes
  lost its process (no live job holds a row that long, so a live job's rows are never touched). A job of the picture
  takes such rows over and tries again, the maintenance turns them back to PENDING; at
  `derivatives.maxProcessDeaths` deaths they are FAILED `RENDER_PROCESS_DIED` and released. A store error is no
  death and never brings a picture closer to FAILED. The maintenance resends rows with fewer attempts first.
- **A job that dies again never quarantines its tenant's lane.** Only the first death of a job (`originUuid`) counts
  towards the tenant's queue quarantine (3 deaths in the window). Repeats are bounded by `queue.maxDeathsPerJob` and
  by the handler's own limit. Three different jobs that die still pause the tenant. A picture whose process died
  waits 2 hours (`DriveBlobDerivativesService::PROCESS_DEATH_RESEND_SECONDS`) before the maintenance sends a new job,
  so the dead job's own redelivery comes first and a poison picture costs its tenant one quarantine death, not two.
- **Large photos get previews.** A JPEG decoded shrunk on load (long edge of 4096 px or more) has its own cap,
  `derivatives.maxJpegSourcePixels` (200 M): 50 MP phone modes (8160 × 6144), 61 MP cameras and 200 MP phone modes
  were FAILED `TOO_MANY_PIXELS` under the 50 M of `maxSourcePixels`, which still holds for every other picture. No side
  above 16384 px. Measured in the image: a 200 MP baseline JPEG peaks at about 280 MB, a progressive one at about
  730 MB.
- **After a quarantine, the lane does not start with the job that caused it.** A queue row delivered before (its
  consumer died) now goes behind the rows never delivered. After 3600 s past its `redeliver_timeout` it goes first
  again, so a backlog never starves it (`DriveDoctrineConnection::REDELIVERY_DEFERRAL_SECONDS`).

### Host / operator

- **Death log line:** the supervisor (`app:drive:queue:supervise`) logs every child that ends with a code other than 0
  or by a signal at WARNING: `[CloudDrive] drive queue consumer died: consumer …, queue …, cause …, exit code …,
  signal …, phase …, lease …, job DriveDeriveBlobMessage driveBlobId=<id>`, with the tail of the child's standard
  error in its context (`stderrTail`). The causes are `DECODER_TIME_LIMIT`, `KILLED` (SIGKILL: OOM killer, sandbox or
  container memory), `SIGNAL`, `PHP_FATAL`, `CONSUMER_ENDED` and `EXIT`. A kill at a deadline is logged too, with
  `DEADLINE_FETCH`, `DEADLINE_HANDLE`, `DEADLINE_ACK` or `DEADLINE_IDLE`. The child's standard error still reaches the
  pod log unchanged; the tail holds what the child wrote since its last fetch (the job it died on, never an earlier
  job's lines). Heartbeats are written by the supervisor, not the child, so a busy decode never makes one stale.
- **New settings** `CloudDrive.Server.settings.derivatives.maxProcessDeaths` (default 2; at most
  `queue.maxDeathsPerJob` − 1): the deaths of its render process after which a picture's previews are FAILED
  `RENDER_PROCESS_DIED`; `derivatives.maxJpegSourcePixels` (default 200000000, never below `maxSourcePixels`): the
  cap of a JPEG decoded shrunk on load. A host that lowered `maxSourcePixels` for memory should lower this one too.
- **CPU for `drive_render`:** request at least 500m (`docs/operations.md` › Resources, the Kubernetes example now does).
  A picture's decode step must finish within ImageMagick's 30 s on the wall clock.
- **New command `app:drive:derivatives:retry-failed`** (`DriveDerivativesRetryFailed`): FAILED previews of the
  named failure reason codes go back to PENDING (attempts 0, failure and death marks cleared) and the next
  `app:drive:maintain` sends their jobs. `--reason` (required, several, repeated or comma separated, also a code set by
  hand: `--reason=RENDER_PROCESS_DIED,ATTEMPTS_EXHAUSTED,UNDECODABLE`), `--blob=<id>` (several), `--dryRun` (lists the
  blob ids per reason, changes nothing); multi-tenant `--tenant=<id>`. **Find poison items** with
  `app:drive:derivatives:retry-failed --reason=RENDER_PROCESS_DIED --dryRun`; retry them after a fix (more CPU, this
  release) without `--dryRun`. Rows left RUNNING by deaths before this release count their first death under
  3.7.1 and are tried again with the fixed decode; they need nothing. Pictures that ended FAILED
  `ATTEMPTS_EXHAUSTED` before (after `maxAttempts` jobs), JPEGs refused `TOO_MANY_PIXELS` that are now within
  `maxJpegSourcePixels`, and rows marked FAILED by hand stay FAILED: once every `drive_render` consumer runs 3.7.1,
  retry them once per tenant, e.g. `app:drive:derivatives:retry-failed --tenant=<id>
  --reason=ATTEMPTS_EXHAUSTED,TOO_MANY_PIXELS,UNDECODABLE` (`UNDECODABLE` for rows an operator set by hand;
  `--dryRun` first; `docs/operations.md` › Previews › Upgrade to 3.7.1). A tenant paused now can
  be lifted with `app:drive:tenants:queue-unpause <tenantId> drive_render`.
- **No public or protected signature changed** since 3.7.0 (only additions). `failureReasonCode` is a string column:
  `RENDER_PROCESS_DIED` needs no enum or schema step, and a 3.7.0 pod reads it as any other FAILED code.
- **No schema step**, no new table or column. A picture's process deaths live in the existing `failureDetail` text
  column of its PENDING or RUNNING rows; a 3.7.0 pod reads such a row as before (it ignores the detail of a row that
  is not FAILED).

## 3.7.0

### Fixed

- **Previews and background calls no longer use up a tenant's interactive request budget:** every request a tenant
  sent drew from the one `limits.requestsPerMinute` of the pod, whatever its call class. Since 3.5.1 the preview lane
  admits a drive screen's tiles at once and the client (2.6.0) reads chat pictures from derivatives too, each preview
  being two requests (E3 `POST /api/drive/deliveries` and the delivery read); a few screens and galleries beside eight
  agent conversations used up the minute, and the tenant's tool calls (writes, image edits, sandbox saves) were refused
  429 `REQUEST_RATE_EXCEEDED` for the rest of it. The admission now counts three budgets apart per tenant and pod
  (`DriveTenantRequestRate::findBudgetOfServerParameters()`, `countAndCheckOfBudget()`): **preview** (a delivery read
  of the preview lane and E3 sent with `X-Drive-Call-Class: preview`; `limits.previewRequestsPerMinute`),
  **background** (`X-Drive-Call-Class: background`; `limits.backgroundRequestsPerMinute`) and **interactive** (every
  other call, `limits.requestsPerMinute` as before). Credential, token and tenant checks are unchanged; each budget is
  the tenant's own.
- **A request counts once, only when admitted:** a request refused for no free slot, for an unusable slot file or for
  its budget used to keep its count, so a caller retrying a slot refusal (a page of tiles beyond the tenant's share of
  the preview lane) was counted for every attempt. The count is now given back on every refusal
  (`DriveTenantRequestRate::giveBack()`). nginx asks the admission once per client request (checked by a test).

### Host / operator

- **New tenant limits** (`limits` of a tenant entry, per pod, optional): `previewRequestsPerMinute` (unset: the larger
  of 6000 and `requestsPerMinute`; a folder page of 200 tiles is 400 preview requests) and
  `backgroundRequestsPerMinute` (unset: the value of `requestsPerMinute`, counted apart). A tenant without
  `requestsPerMinute` stays without limits unless it sets one of the new keys. `docs/operations.md` › Tenants › Limits.
- **Effective capacity grows:** with only `requestsPerMinute` set, a tenant may now send that many interactive plus as
  many background requests plus at least 6000 preview requests per minute and pod. The web shares and slots still
  bound its concurrent load; lower the new keys to keep the old ceiling.
- **Rollout order for the new keys:** a server up to 3.6.0 refuses a tenant entry whose `limits` holds an unknown key
  (the tenant is skipped as invalid). Add `previewRequestsPerMinute` / `backgroundRequestsPerMinute` to the tenant
  file only after every pod (web, consumers, maintenance) runs this release. The defaults need no tenant file change.
- **Call classes of callers:** `mgamadeus/ddd-clouddrive` sends `background` from workers and commands (agent tool
  runs in workers included), `interactive` from web requests and `preview` for preview reads. The transfer role of
  the sandbox broker (`mgamadeus/ddd-agent-sandbox` 3.4.2) sends `background` on a transfer (saves and restores from
  inside a sandbox) that names no class and keeps a class its caller names; an older broker sends none, so its
  transfers count as interactive. Release that broker with this server; the order between the two does not matter.
- **The class is the caller's claim:** a tenant may send any of its calls as `background` (and any delivery read
  with its E3 issue as `preview`, also a small content read: the lane is not limited to derivatives), moving them into another of its own budgets; it never reaches another tenant's budget or slots, and
  `preview` counts against the preview budget only on the preview lane and E3 (on every other route it is
  interactive). Size `backgroundRequestsPerMinute` with that in mind.
- **No breaking change:** no public or protected signature changed since 3.6.0 except the two optional parameters
  appended to the `DriveTenantLimits` constructor (`backgroundRequestsPerMinute`, `previewRequestsPerMinute`; positional
  callers keep working). One behaviour of an existing method: `DriveTenantRequestRate::countAndCheck()` (the interactive
  budget) no longer keeps the count of a request it refuses.
- **No schema step, no nginx or FPM configuration change** (the shipped `docker/nginx.conf` only changes a comment):
  an image step only (`docs/operations.md` › Rollout / Upgrade › 3.7.0).

## 3.6.0

### Added

- **Previews of PDFs:** a released PDF (`application/pdf`) gets the WebP previews THUMBNAIL, TILE and PREVIEW of its
  first page, like a picture (`docs/api.md` 4.15). The `drive_render` job draws page 1 only with
  `pdftoppm -f 1 -l 1 -png -singlefile -scale-to <PREVIEW edge>` as an `IsolatedProcess` (argument array, stripped
  environment, server-generated working directory; in multi-tenant mode in a bubblewrap sandbox of its own, as the
  PDF text extraction), reads the PNG through Core's `RasterImageDecoder` under a pixel cap and stores the three kinds
  as for a picture; never ImageMagick or Ghostscript (`DriveBlobDerivativesService::deriveClaimedKindsOfPdfBlob()`,
  `renderFirstPdfPage()`, `decodeRenderedPdfPage()`, `isDerivativeSourceBlob()`, `isDerivativeSourceContentType()`).
  An encrypted, damaged or too slow PDF is FAILED with the new reason `PDF_UNRENDERABLE`
  (`DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE`) and never tried again; no pdftoppm, or no sandbox in multi-tenant
  mode, is NOT_APPLICABLE `RENDERER_UNAVAILABLE`. List items and file cards carry `previewState`, `previewKinds`,
  `previewVersionId`, `previewPlaceholder`, `previewWidth`, `previewHeight` for PDFs as well (file cards through
  `DriveContentGrantsService::findReleasedPreviewSourceVersionOfFile()`; `findReleasedPictureVersionOfFile()` stays);
  rights and tenant scoping are unchanged. Clients that show a READY TILE for any file type need no change.

### Fixed

- **A file's first embedder batch is bounded by time too:** the last measured seconds per passage is kept per
  embedder (its URL and embedding profile, the same for every tenant) across files, by the worker itself and for
  600 s in the cache for the other workers (`DriveContentIndexService::findKnownSecondsPerPassage()`,
  `DriveContentIndexService::rememberSecondsPerPassage()`, `DriveContentIndexService::buildEmbedderRateKey()`), so a
  file's first batch is sized to `embedder.maxBatchSeconds` from it. With no figure at all the first batch holds
  `DriveContentIndexService::FIRST_BATCH_SIZE_WITHOUT_MEASUREMENT` (4) passages. Before, a file's first batch took
  the full `batchSize` whenever the per-tenant figure was missing (no cache in the worker) and could run 25 s.

### Host / operator

- **New settings** (`CloudDrive.Server.settings.derivatives`): `maxPdfSourceBytes` (512 MiB; never more than
  `ingest.localScratchBytes`, since the PDF is read whole into the scratch) and `pdfRenderTimeoutSeconds` (60). The
  render is capped (page 1, 2048 px edge, pixel cap, timeout), not the file: a PDF over `maxPdfSourceBytes` is skipped
  (no rows, no job, no preview fields), pictures keep `maxSourceBytes` (64 MiB).
- **Existing PDFs** get their previews from the existing maintenance backfill, `app:drive:maintain` (every 900 s;
  `derivatives.backfill.ratePerMinute` × 15 blobs per run, 300 by default, newest first); no command to run.
- **CPU:** one pdftoppm run per PDF on the `drive_render` consumer, typically 0.1–2 s of one core for an office page,
  up to `pdfRenderTimeoutSeconds` for a heavy page; after the upgrade the backfill's rate bounds the load of existing
  PDFs (lower `backfill.ratePerMinute` to spread it).
- **No schema step**, no new consumer. The image already ships `pdftoppm` (poppler-utils, as `pdftotext`) and
  bubblewrap (the sandbox of multi-tenant mode); an own image needs both, else PDFs are NOT_APPLICABLE
  `RENDERER_UNAVAILABLE`.
- **Rollout:** switch the `drive_render` consumers with the web pods. A PDF job taken by a 3.5.1 consumer ends FAILED
  (`UNDECODABLE`, or `SOURCE_TOO_LARGE` over 64 MiB) and is never tried again; deleting that blob's
  `DriveBlobDerivatives` rows lets the backfill request it again (`docs/operations.md` › Rollout / Upgrade › 3.6.0).
- **Embedder:** nothing to do. The 3.5.1 per-tenant rate keys (`EMBEDDER_RATE_CACHE_KEY_PREFIX`) are no longer written
  and expire on their own; the new key holds only a seconds-per-passage figure of the platform's embedder.
- **No breaking change:** no public or protected signature changed since 3.5.1 (only additions). One behaviour of an
  existing method: `DriveContentIndexService::findBatchSizeForTime()` without a measured rate (and with
  `maxBatchSeconds` above 0) now answers at most `FIRST_BATCH_SIZE_WITHOUT_MEASUREMENT` (4) instead of `batchSize`.

## 3.5.1

### Fixed

- **The content index holds on a CPU-only embedder:** index batches of 8 passages (`embedder.batchSize`, 16 before)
  with a timeout derived from the batch size when `embedder.timeoutSeconds` is not set (8 s per passage, at least
  30 s: 64 s for 8; `DriveContentIndexSettings::deriveEmbedderTimeoutSeconds()`); a batch that times out is sent once
  more in two halves before the job fails (`DriveContentIndexService::embedBatchRetryingInHalvesOnTimeout()`;
  `DriveContentIndexUnavailableException::$isTimeout`). Batches are bounded by time as well: from the measured seconds
  per passage the next batch holds what fits `embedder.maxBatchSeconds` (15 s), at least one passage
  (`DriveContentIndexService::findBatchSizeForTime()`). Before, a batch of 16 on a 4-CPU node took 23–30 s and the
  first jobs failed with `EMBEDDER_UNAVAILABLE` at the fixed 30 s.
- **A large file never holds `drive_index`:** a job embeds at most `contentIndex.maxPassagesPerTaskRun` (64) passages
  of a file, stores the vectors made so far next to the blob (the `.index-embeddings-<profile>.json` object, no new
  column) and queues the file's task again behind the other jobs (`DriveIndexTasksService::requeueTask()`), so other
  files and tenants get turns between the slices. The index is written only when every passage has its vector: no half
  file is searchable, a new version arriving mid-file starts from nothing and replaces the old points only when it is
  complete (no stale point, no duplicate). Before, one file of 400 passages held the single consumer for about 10
  minutes.
- **A search never waits behind the backfill:** a query vector gets one attempt (never a retry) within
  `embedder.queryTimeoutSeconds` (6 s, 3 before) and the meaning deadline `contentIndex.meaningDeadlineMilliseconds`
  (4000); past it the search answers by words and names and says so (`meaningSkipped`, `meaningSkippedReason`
  `DEADLINE` / `EMBEDDER_UNAVAILABLE`; `DriveContentIndexService::embedQueryWithinDeadline()`, `DriveQueryEmbedding`),
  and the same query skips the meaning for 30 s. One query vector per request whatever the number of spaces, cached
  600 s per tenant and query. Query vectors may go to an embedder of their own (`PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL`,
  `DriveContentIndexSettings::findQueryEmbedderUrl()`). Before, `findFiles` took 22–60 s per call during a backfill.
- **`matchedBy` tells meaning from words:** function words of the query (German and English: `die`, `und`, `the`, `of`,
  … `DriveSparseTextEncoder::QUERY_STOP_WORDS`, `encodeQuery()`) no longer count as a word match, so a hit that shares
  no content word with the query is `MEANING`, not `WORDS`. Documents are unchanged (no reindex).
- **Files found only by the meaning of their facts** (a picture by its caption: name, path, description, tags; no
  passage, no word) need `contentIndex.factsMeaningScoreFloor` (0.5) and come after the other hits; their match line
  (`passage`) is their description, else their tags, and the new list item field `matchedPart` says `DESCRIPTION`
  (`PASSAGE` for a passage; `DriveContentSearchService::isFactsMeaningOnlyHit()`, `findMatchedPart()`,
  `DriveSearchService::buildDescriptionMatchLine()`).
- **A folder page of previews is no longer refused:** a delivery read (`GET /drive-content/deliveries`) sent with
  `X-Drive-Call-Class: preview` gets a lane of its own in the web gateway: its own slot file (64 reads at once per
  pod, `DriveAdmissionSlotFile::LANE_PREVIEW`, `CALL_CLASS_PREVIEW`) and its own FPM pool `preview` (24 children),
  independent of the interactive and background slots and their reserves. Credential, token and tenant checks and the
  tenant's request rate are unchanged; one tenant holds at most 75 % of the lane (counted of its slots or the pool's 24 children, whichever is fewer: 18). Before, 30–60 lazy tiles of one page
  drew 10–17 × 503 and 3–4 × 429 per load. A delivery read without the header, and `preview` on any other route, is
  interactive as before: older clients work unchanged.

### Changed

- **Code, no signature changed:** the `drive_index` job runs the new `DriveContentIndexService::runTaskSlice()` and
  `indexFileSlice()` (false while slices of the file are owed; protected `addContentPointsOfSlice()`,
  `findOrMakeChunkVectorsOfSlice()`); `runTask()`, `indexFile()`, `addContentPoints()` and `findOrMakeChunkVectors()`
  keep their 3.5.0 signatures and index a file whole, as before. Query vectors come from the new
  `createQueryTextEmbedder()` (`createTextEmbedder()` unchanged); a timed-out embedder call is
  `DriveContentIndexUnavailableException::withTimeoutReason()` (`withReason()` unchanged). A subclass that overrides
  `runTask()` or `indexFile()` is no longer called by the job: override the `…Slice()` method instead.
- **Fields from a client release:** `meaningSkipped`, `meaningSkippedReason` (C3, C4 answers) and `matchedPart`
  (list items) are set when the installed `mgamadeus/ddd-clouddrive` declares them (2.5.1: the answer DTOs and
  `DriveNodeListItem`; the result's `DriveSearchResult::$isMeaningSkipped` is answered as `meaningSkipped`), like the
  other content search fields; with an older client they are left out and the answer is the one it documents.
- **Server messages of the package:** `i18n/server-messages.json` lists the 76 texts an endpoint can answer, each with
  a hint of what the operator or client should do (`vendor/bin/ddd-server-messages build --check` passes); a host's
  export of the server messages of its packages (mgamadeus/ddd README › "Server messages of packages") now includes
  them.

### Host / operator

- **New defaults, no action needed:** `embedder.batchSize` 8, `embedder.timeoutSeconds` derived from the batch size
  (64 s for 8), `embedder.maxBatchSeconds` 15, `embedder.queryTimeoutSeconds` 6, `maxPassagesPerTaskRun` 64,
  `meaningDeadlineMilliseconds` 4000, `factsMeaningScoreFloor` 0.5 (`config/app/CloudDrive/Server/settings.php`).
- **An explicit setting always wins:** a deployment that set `embedder.timeoutSeconds` (e.g. 120 with `batchSize` 8)
  keeps exactly that timeout; the derived value applies only while the key is missing or null. The same for
  `batchSize`, `queryTimeoutSeconds` and the new keys. Remove an explicit `timeoutSeconds` to get the derived one.
- **New setting `contentIndex.maxPassagesPerTaskRun`** (64): passages one `drive_index` job embeds for one file; 0
  restores the whole file in one job. Progress lives in the blob's embeddings object: no schema step, and a 3.5.0 pod
  during the rollout reads an incomplete object as missing and embeds the whole file (correct, only slower).
- **Queries during a backfill:** set `OLLAMA_NUM_PARALLEL=2` on the embedder (the example manifest does) or run a
  second, query-only embedder with the same model and settings and point the web pods at it with
  `PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL` (same model and settings = same vector space; `docs/operations.md` ›
  Content index).
- **Preview lane (web pods), shipped in the image:** `docker/nginx.conf` (an exact location for
  `/drive-content/deliveries`, `/internal/drive-admit-delivery`, the maps `$drive_delivery_*`), `docker/php-fpm.conf`
  (pool `[preview]` on 127.0.0.1:9003, `pm = ondemand`, 24 children, 256M, 60 s) and `docker/entrypoint.sh` (the slot
  file `/tmp/clouddrive-gateway/preview-slots`, 64). A host with its own nginx or FPM configuration adds the same; the
  web pod may use up to 24 more small children (about 40–80 MiB each): check its memory limit, or lower
  `pm.max_children` of `preview`. **Host in `x-accel` mode:** add `proxy_set_header X-Drive-Call-Class
  $upstream_http_x_drive_call_class;` to the internal location (`docs/api.md` 1.7), so the class the host's PHP names
  reaches the service (without it previews stay interactive, as before).
- **New answer fields need the client release:** `meaningSkipped`, `meaningSkippedReason` and `matchedPart` reach
  clients when the service runs `mgamadeus/ddd-clouddrive` 2.5.1 or later (and a client reads them from 2.5.1); with an
  older one they are left out and nothing breaks.
- **A subclass of `DriveContentIndexService`** that overrides `runTask()` or `indexFile()` no longer affects the
  `drive_index` job: override `runTaskSlice()` / `indexFileSlice()` (and `addContentPointsOfSlice()`,
  `findOrMakeChunkVectorsOfSlice()` instead of their whole-file twins) to keep affecting it.
- **No reindex, no schema step:** stored passages and vectors stay valid (the stop words apply to queries only, the
  embeddings object of a blob keeps its format); the image and the settings are the whole step.

## 3.5.0

### Changed

- **Floors:** `mgamadeus/ddd` ^4.5 (the hardened document text reader) and `mgamadeus/ddd-clouddrive` ^2.4 (content
  search answers); `config.platform.php` 8.3 pins the lock to the image's PHP.

### Fixed

- **A move or rename keeps the node's last change, and with it the expiry clock of a system folder:** since
  `mgamadeus/ddd` 4.4.0 every write of the framework sets `updated` to its own time, so the move's write of the node
  restarted the clock: a file moved inside `work/` (into a subfolder) was trashed only `expiryDays` after the move,
  not after its last change.
  `writeMovedNode()` now reads the stored `updated` before the write and puts it back after it
  (`DriveNodesService::findLastChangeOfNodeForUpdate()`, `restoreLastChangeOfNode()`); only a move into a system folder
  with an expiry restarts the clock (`restartSystemFolderExpiryOfSubtree()`), as before. The `modifiedFrom` /
  `modifiedTo` filters and the order by last change thus see a move or rename as no change, as up to 3.4.0.
- **A hostile PDF cannot run `drive_derive` out of memory:** the content index's PDF text is read from `pdftotext`'s
  stdout as it comes, up to `contentIndex.maxExtractedTextBytes` (16 MB; the process is stopped there, the text read so
  far is kept), of at most `contentIndex.maxExtractedPages` pages (1000, `pdftotext -l`); its error output is discarded
  as it is read. Before, the whole text file was read at once, without a cap. A timeout, a failed start or a signal of
  the tool is an `EXTRACTION_FAILED` text, never a throw (`DriveDocumentTextService::readPdfTextOfWorkingDirectory()`).
- **Writes side by side into one folder no longer deadlock (500):** new files (F5), copies (F7) and new folders by
  path into one folder at the same moment (an image set of up to four pictures, parallel agent copies) waited for each
  other in a circle: each held the folder `FOR SHARE` (`requireWritableFolder()`) and then wanted to update its child
  count, or waited for the other's new name in the unique index while holding the child count; PostgreSQL failed one
  with `40P01` and the call answered 500. Every write that claims or frees a name in a folder (new file, new folder,
  `findOrCreateFolderPath()`, move, trash, restore) now locks the folder's row first (`FOR NO KEY UPDATE`,
  `DriveNodesService::lockFolderForNameClaim()` / `lockFoldersForNameClaim()` in id order), before the folder's check,
  and looks the name up again under the lock: such writes run one after the other per folder and all succeed under
  their own names. Writes of new versions of existing files take no folder lock.
- **A deadlock or serialization conflict is never a 500:** every route with an operation key runs its controller
  again when it loses one (`DriveTransactionsService::runRetryingOnContention()`: a savepoint per try inside the
  request's transaction, at most 3 tries with a random wait of 20–60 ms, then 40–120 ms; SQLSTATE 40P01 / 40001, MariaDB 1213 / 1205).
  A write that loses every try, and a contention on any other route, answers 503 `DATABASE_CONTENTION` with
  `Retry-After: 1` (`DriveDatabaseContentionException`): nothing saved, the operation key free again; the client
  (`ddd-clouddrive`) sends it again on its own.

### Changed

- **Office text through Core (mgamadeus/ddd 4.5 on):** where the installed Core has `DocumentTextExtractionService`,
  Word, Excel, PowerPoint and OpenDocument files get their text for the content index, with the drive's
  `contentIndex.maxSourceBytes` as Core's document cap (Core's own default is 25 MB) and nothing kept in Core's cache
  (the drive stores the text itself). An older Core keeps them without text, as before; the floor is not raised yet.
- **Name search on the index (S0):** the name search (C3, C4, the `query` of C1) runs `LIKE '%word%'` on
  `DRIVE_FOLDED_NAME(nameFolded)` (`ddd_fold(nameFolded) COLLATE "C"`, `DriveFoldedName`,
  `DriveNodesService::applyFoldedNameContains()`), the expression of a new trigram index on `DriveNodes.nameFolded`
  (Core's NAME fulltext index, `gin_trgm_ops`): a space of 100,000 nodes is searched by the index, not by a scan. The
  hits are those of before, a word inside a name included.
- **C4 `origin`:** the search over several spaces takes `origin` like the file lists (files only; unknown = 400);
  before it was ignored (server `DriveSearchRequest` with `origins`).

### Added

- **Large files are scanned whole:** the clamd size settings `maxFileSize`, `maxScanSize`, `streamMaxLength` ship
  unset and follow the largest file the drive accepts (`DriveScanLimitsService`: spaceKinds and the spaces' own
  `maxFileSizeBytes`, capped by a tenant's `limits.maxFileBytes`); a value set caps the scan lower. The scanning workers
  ask clamd which stream it takes (a `zINSTREAM` announcing one chunk without data; clamd refuses a length above its
  StreamMaxLength at once) and lock a larger file `SCAN_TOO_LARGE` instead of sending it. New `maxScanTimeSeconds`
  (clamd.conf MaxScanTime, default 600); the wait for clamd is at least that plus 60 s (before: `timeoutSeconds` 300).
- **L1** `scanLimitBytes`, `largestAcceptedFileBytes`, `scanLimitProblem` (a size setting or clamd below the largest
  accepted file, a timeout below MaxScanTime; never unready). **L2** `maxScannableFileBytes` (null = no limit known).
- **List items** `latestVersionStateReasonCode`, `latestVersionScanLimitBytes` (filled with a ddd-clouddrive that carries them).
- **`app:drive:scan:rescan-blocked-by-scan-limit [--dryRun]`:** the scan-limit rescan and the rescan of failed scans
  at once (`app:drive:maintain` does it every round); `--tenant` / `--all-tenants`.

- **Previews of pictures** (`docs/api.md` 4.15): a released picture (JPEG, PNG, GIF, WebP, HEIC, SVG) gets three WebP
  previews, THUMBNAIL 320, TILE 960 and PREVIEW 2048 px on the long edge (never enlarged, upright, no metadata but the
  colour profile, first frame), made once per blob by a job of `drive_render` (`DriveDeriveBlobMessage`,
  `DriveBlobDerivativesService`, table `DriveBlobDerivatives`); decoded only by Core's `RasterImageDecoder` /
  `SvgRasterizer`. The THUMBNAIL carries a 16-pixel placeholder. List items carry `previewState`, `previewKinds`,
  `previewVersionId`, `previewPlaceholder`, `previewWidth`, `previewHeight`. E3 `POST /deliveries` takes `derivative`
  (THUMBNAIL, TILE, PREVIEW) and `cacheUntil`; E4 then answers `image/webp` with `Cache-Control: private,
  max-age=<until cacheUntil, at most urlWindowSeconds>, immutable` and an ETag, 404 for a trashed file or a preview not
  READY; rights are checked on every fetch. A file the decoder refuses is FAILED with its reason and never tried again;
  a failure of the environment stays PENDING. The purge deletes the previews' objects and rows; `app:drive:maintain`
  deletes those of unreleased blobs, sends lost jobs again (FAILED `ATTEMPTS_EXHAUSTED` after `maxAttempts`) and
  backfills released pictures without previews. A database without the table works as before (nothing requested,
  listed or served). File cards (C16 `POST /cards`) carry the same preview fields as list items.
- **Content search (S1):** `inContent=true` on C3 and C4 searches the files' text where the tenant's content index is
  on (`CloudDrive.Server.settings.contentIndex`, off by default): names, words (sparse vectors, `DriveSparseTextEncoder`)
  and meaning (dense vectors of an embedder inside the cluster, `DriveOpenAiCompatibleTextEmbedder`) in Qdrant
  (`DriveQdrantContentIndex`), fused by reciprocal rank (`DriveContentSearchService`); every hit accepted by PostgreSQL
  (spaces, trash, system folders, filters, current version). Items carry `passage`, `page`, `matchedBy`; answers
  `isContentSearchAvailable`, `isMeaningSearchAvailable` (fields of ddd-clouddrive's release with the content search;
  an older client gets the answer it documents). Without the index, its table or the search service: the search
  answers by name and names `inContent` unsupported, never an error; without the embedder: words and names.
- **Tenant isolation of the index:** one collection per tenant (`<prefix>_<tenant>_a`); every query, count and delete
  carries `tenantId` as its first must-condition, a foreign hit is dropped, an adapter without a tenant cannot be
  built.
- **Index tasks and jobs:** a change writes its task in the change's transaction (`DriveIndexTasks`, `DriveIndexTasksService`
  from `DriveChangesService`); `drive_index` (`DriveIndexTaskMessage`) brings a node's points in line (FACTS point,
  CONTENT points per passage of 1200 characters, deletes for trash, purge, system folders, depth `off`); `drive_derive`
  (`DriveDeriveTextMessage`) stores the text of a blob (`pdftotext`, text files; Office through Core's document text
  extraction when installed) next to it, as are the passage vectors per embedding profile; both deleted with the blob.
  Place rules `contentIndex.depthRules` (`off` / `facts` / `content` by space kind, audience, root folder; SHARED =
  facts by default).
- **Commands:** `app:drive:index:provision`, `app:drive:index:reconcile [--spaceId]`, `app:drive:index:status
  [--format=json]`, `app:drive:index:drop --confirm`; `app:drive:maintain` dispatches lost index jobs again.
- **Deletes reach the index:** erasing a space (K8) deletes, after the commit, every object next to its blobs: the
  content index's stored text and vectors, previews, renditions (`DriveMaintenanceService::deleteDerivedObjectsOfErasedSpace()`);
  its points go with the SPACE task. A purged file's points go by its task, its stored text with the blob.
  `app:drive:index:drop` drops the collection AND deletes every `.index-` object of the tenant's store
  (`DriveContentIndexService::deleteStoredIndexObjects()`) and runs for a disabled tenant entry.
- **Content search on C3 below a folder:** `inFolderId` keeps the content search inside that folder's subtree
  (`DriveSearchRequest::$belowFolderNodeId` of the server, `DriveNodesService::findFolderSubtreeIdsOfSpaceId()`), and
  the answer carries the hits' `driveNodes` in the items' order (`DriveNodesController::findNodesOfItemsInItemOrder()`):
  the agent's findFiles builds on them.
- **Fix: a content hit is accepted by its own node.** The acceptance by PostgreSQL ignored the candidates' ids
  (`DriveNodesService::findNodesOfSpacesByListQuery()` did not apply `driveNodeIds`): a hit could be dropped or a
  filter missed. The list query's ids are applied now.

### Host / operator

Two schema additions, two new consumers, two new images beside the service (Qdrant, an embedder), new env values and
settings. Everything new is off or inert until switched on: the image runs on a 3.4.0 schema without errors (no
preview, no content search, scans as before), so the binding order (schema, then deployments) holds as always.
Details: `docs/operations.md` › Rollout / Upgrade › 3.5.0, › Previews, › Content index, › Malware scan › Large files.

**Rollout order** (per tenant where it says so; multi-tenant: `--tenant=<id>` or `--all-tenants`):

1. **Qdrant** (1.10 or later; one StatefulSet, a key from a secret, no egress): `docs/examples/kubernetes-content-index.yaml`.
2. **The embedder** inside the cluster: Ollama serving `qwen3-embedding:0.6b` (Q8_0, 1024 dimensions) from a derived
   model with `PARAMETER num_thread 4` (without it llama.cpp starts a thread per host core and ignores the CPU limit);
   OpenAI-compatible `POST /v1/embeddings`. The fallback on TEI is EmbeddingGemma-300M (settings in
   `docs/operations.md` › Content index › Embedder).
3. **The image** 3.5.0 for every role. It adds `poppler-utils` (`pdftotext`, the text of PDFs) and `librsvg2-bin`
   (`rsvg-convert`, the SVG previews; with `prlimit`). An image of your own adds both; without `rsvg-convert` SVG
   previews are NOT_APPLICABLE, without `pdftotext` PDFs get no text. HEIC previews need ImageMagick with HEIC support.
4. **Schema:** `app:drive:schema:apply --dryRun`, then `app:drive:schema:apply` with the new image (additive): the
   tables `DriveBlobDerivatives` and `DriveIndexTasks` and the trigram index on `DriveNodes`
   (`CREATE INDEX … USING gin ((ddd_fold("nameFolded") COLLATE "C") gin_trgm_ops)`). The index builds while
   `DriveNodes` is locked for writes: on a large table apply it in a quiet minute. Then switch the deployments.
5. **Consumers:** `drive_render` must run (it makes the previews now; `memoryLimit` 1024M covers a 50-megapixel
   picture). New: `drive_derive` (1, the text of a blob; multi-tenant: PDFs only in the converter sandbox, so give it
   drive-render's runtime) and `drive_index` (1, the index jobs); `config/system/workers.yaml`, multi-tenant also
   `platform.consumers` in the tenant file. Without them their jobs wait in the queue.
6. **Env** (platform values and secrets, on the web pods and both new consumers): `PLATFORM_CLOUDDRIVE_QDRANT_URL`,
   `PLATFORM_CLOUDDRIVE_QDRANT_API_KEY` (or a tenant's own `contentIndexToken` file), `PLATFORM_CLOUDDRIVE_EMBEDDER_URL`,
   `PLATFORM_CLOUDDRIVE_EMBEDDER_API_KEY` (only when the embedder wants one).
7. **Settings** `CloudDrive.Server.settings.contentIndex` (off by default): `enabled: true`, `engine: qdrant`,
   `embedder.adapter: openAiCompatible` (`model`, `dimensions`, `queryPrefix` / `documentPrefix`), `depthRules`,
   `defaultDepth`; per tenant overridable `contentIndex.enabled`, `contentIndex.depthRules`, `contentIndex.defaultDepth`.
   Previews are on by default (`derivatives`: `enabled`, `kinds`, `maxSourceBytes` 64 MiB, `maxSourcePixels` 50 M,
   `urlWindowSeconds` 3600, `backfill.ratePerMinute` 20, `pendingResendSeconds` 900, `maxAttempts` 5); the first
   `app:drive:maintain` after the schema step starts their backfill (300 per 15-minute run, newest first).
8. **Index:** `app:drive:index:provision` (the tenant's collection, idempotent; then the tasks that waited for it), then
   `app:drive:index:reconcile` (a task for every file; `--spaceId` for one space). `app:drive:index:status
   [--format=json]` shows the backlog: about one passage per second on 4 cores.
9. **clamd, sized per largest accepted file.** The clamd size settings `maxFileSize`, `maxScanSize`, `streamMaxLength`
   now ship unset, and unset they follow the largest file the drive accepts (default 250 MB) instead of clamd's own
   defaults: clamd.conf must take that size, else larger files are locked `SCAN_TOO_LARGE` as before and L1
   `scanLimitProblem` says what is too low. A deployment that set the values keeps them. clamd.conf per largest file
   (StreamMaxLength / MaxFileSize / MaxScanSize / MaxScanTime ms / MaxThreads / temp emptyDir): 100 MB 110M / 110M /
   400M / 300000 / 4 / 1Gi; 250 MB 260M / 260M / 1000M / 300000 / 3 / 2Gi; 1 GiB 1030M / 1030M / 4000M / 600000 / 2 /
   4Gi; always `AlertExceedsMax yes`, `AlertEncrypted yes`, `DisableCache yes`. Memory: signatures 1.2–1.5 GiB RSS,
   about twice during a reload with `ConcurrentDatabaseReload yes` (`no` on a small node: no scans for that minute);
   up to 1 GiB files 2Gi / 5Gi, CPU request 100m–250m with a burst limit of 1–2. `maxScanTimeSeconds` (new, default
   600) mirrors MaxScanTime; the wait for clamd is at least that + 60 s (before: `timeoutSeconds` 300). Order: raise
   clamd.conf, its memory and emptyDir, roll out clamd and wait for PONG; then the service; then the next
   `app:drive:maintain` round puts the locked files back to the scan, or `app:drive:scan:rescan-blocked-by-scan-limit`
   (`--all-tenants`) at once.

**Nothing to configure:**

- **Side-by-side writes:** writes into one folder now wait for each other; a deadlock is retried and otherwise answers
  503 `DATABASE_CONTENTION` with `Retry-After: 1`, never 500. A host may write into one folder from several workers
  (`ddd-clouddrive` `agentCopies.maxSideBySideCopies`, default 4 from the client release that needs this server;
  against an older server it falls back to one copy at a time after a deadlock 500).
- **Office text** comes with mgamadeus/ddd 4.5 (`DocumentTextExtractionService`); with an older Core those files keep
  no text. The floor is not raised.

**Removing a tenant with the content index:** `app:drive:index:drop --tenant=<id> --confirm` before its entry goes (its
collection and the index's objects in its store; `docs/operations.md` › Tenants › Removing a tenant).

**Callers:** `mgamadeus/ddd-clouddrive` from its release after 2.3.0 mints preview URLs (E3 `derivative`,
`cacheUntil`), shows `passage` / `page` / `matchedBy` of a content search, reads `latestVersionStateReasonCode` /
`latestVersionScanLimitBytes` and reranks with ddd-ai when installed. An older client ignores the new fields and keeps
its thumbnails of the original; an older server ignores `derivative` and serves the original (a client checks
`previewState` first). No new route.

**Back to 3.4.0:** switch the deployments back without a schema step (3.4.0 ignores the new tables and the index);
stop `drive_derive` and `drive_index` (3.4.0 has no handler for their jobs). Preview jobs still waiting on
`drive_render` are refused by a 3.4.0 consumer (an unknown message class: `drive_failed`, `DECODE_REFUSED`); discard
them, the next 3.5.0 maintenance requests the previews again.

## 3.4.0

### Added

- **Rate refusal told apart from no free slot:** a tenant past its `limits.requestsPerMinute` is answered 429
  `REQUEST_RATE_EXCEEDED` with `X-Drive-Refusal: rate` and `Retry-After` until the next minute
  (`DriveGatewayAdmission::REFUSAL_REQUEST_RATE`, `DriveTenantRequestRate::findSecondsUntilNextMinute()`, the
  admission's `X-Drive-Retry-After`); no free slot stays 429 `TOO_MANY_REQUESTS`, now with `X-Drive-Refusal: slots`.
  A client no longer waits seconds for a slot when the minute's budget is gone.
- **I14B `POST /workingCopies/{id}/restoreGrants/batch`:** the restore grants of up to 1000 blobs in one call
  (`DriveContentGrantsService::createWorkspaceRestoreGrants()`; refused blobs in `refusedDriveBlobIds`). A sandbox
  claim or pull of many files costs one call instead of two per file.

### Host / operator

- **nginx** (`docker/nginx.conf`): `auth_request_set $drive_retry_after $upstream_http_x_drive_retry_after;` in both
  main-pool locations (the admission's `X-Drive-Retry-After`), in `location @drive_refused` a `rate` branch
  (`if ($drive_refusal = rate) { add_header Retry-After $drive_retry_after always; add_header X-Drive-Refusal rate
  always; return 429 '{… "reasonCode":"REQUEST_RATE_EXCEEDED"}'; }`) and `add_header X-Drive-Refusal slots always;` in
  the `429` branch. The shipped image carries all of it; a host that mounts its own nginx configuration adds them
  (without the `rate` branch a rate refusal arrives as 403, without the `auth_request_set` it carries no
  `Retry-After`); the lines to copy: docs/operations.md › Rollout / Upgrade › 3.4.0.
- **Deploy:** no schema change (`app:drive:schema:apply` is a no-op), an image step only, in the usual binding order.
- **Callers:** `mgamadeus/ddd-clouddrive` from 2.3.0 reads `X-Drive-Refusal` (waits for a slot, not for a used-up
  minute) and claims a sandbox's files through I14B; it falls back to I14 per file against an older server. An older
  client takes a rate refusal for no free slot (waits within its wait budget, then reports the drive busy). Every
  restore read (I19) counts against `requestsPerMinute`: size it for agents in large spaces.

## 3.3.0

### Added

- **Call classes in the web gateway:** a call names its class in `X-Drive-Call-Class` — `interactive` (a person
  waits; also every call without the header) or `background` (a worker, a command, an agent's tool run). Each class
  keeps a reserve of the pod's slots the other class cannot take (`DriveAdmissionSlotFile::isWithinCallClassReserve()`,
  `admitCallOfClass()`, `bindCallOfClass()`; nginx maps `$drive_slot_reserved_interactive` and
  `$drive_slot_reserved_background`, 3 each of 14, into `DRIVE_SLOT_RESERVED_INTERACTIVE` /
  `DRIVE_SLOT_RESERVED_BACKGROUND`; 0 = no reserve). A wave of an agent's tool runs storing pictures no longer takes
  the slots a person's tile and preview reads need, and the other way round. A caller without the header counts as
  interactive, so a host on an older client keeps 11 of 14 slots for its calls while no background call holds the
  background reserve.
- A 429 for no free slot carries `Retry-After: 1` (nginx's refusal of the admission and the bind's refusal).

### Host / operator

- **nginx** (`docker/nginx.conf`): two maps in the `http` block, `map $host $drive_slot_reserved_interactive { default 3; }`
  and `map $host $drive_slot_reserved_background { default 3; }` (the slots each class keeps of the pod's 14; 0 = no
  reserve for that class, both 0 = the behaviour of 3.2.x; a reserve is capped at half of the slots but one), passed as
  `fastcgi_param DRIVE_SLOT_RESERVED_INTERACTIVE` / `DRIVE_SLOT_RESERVED_BACKGROUND` in the admission location and in
  both main-pool locations; the 429 refusal adds `Retry-After: 1`. The shipped image carries all of it; a host that
  mounts its own nginx configuration adds the maps and the four parameters (without them the defaults, 3 each, apply
  and the 429 carries no `Retry-After`).
- **Deploy:** no schema change (`app:drive:schema:apply` is a no-op), an image step only, in the usual binding order.
  The slot file's records grow from 121 to 122 bytes (the call class); the entrypoint writes a fresh slot file at every
  start of a pod, so nothing is migrated, and old and new pods never share one.
- **Callers:** `mgamadeus/ddd-clouddrive` from 2.2.0 sends `X-Drive-Call-Class` (`interactive` from a web request,
  `background` from a worker or command). An older client sends none: all its calls count as interactive and get 11 of
  14 slots while the background reserve stays unused; set `$drive_slot_reserved_background` to 0 until the hosts are on
  the new client if that matters. A proxy in front of the service must pass the header through.

## 3.2.1

### Fixed

- The image runs ImageMagick under an allow-list policy (`docker/imagemagick-policy.xml` as
  `/etc/ImageMagick-6/policy.xml`: raster coders JPEG, PNG, GIF, WebP, HEIC only, no delegate, no filter, no `@file`)
  instead of Debian's default, which refuses PostScript and PDF only: MVG was decoded, and an unpinned read of MSL or
  TEXT crashed the PHP process (`app:untrusted-input:check-runtime` ended with a segmentation fault, exit 139). The
  image build now runs `app:untrusted-input:check-runtime` and fails on an open interpreter coder.

## 3.2.0

### Added

- A key prefix per tenant: the optional secret file `storage/prefix` of a tenant's directory puts every object of the
  tenant below it in its bucket (blobs, renditions, upload attempts, multipart uploads), and every listing, sweep,
  store probe and deletion stays below it, so a bucket may hold the owner's other data beside the drive
  (`DriveTenantStoragePrefix`). Strict form (segments of letters, digits, `.`, `_`, `-`, no leading slash, no empty,
  `.` or `..` segment, nothing else inside a segment (a line feed included), at most `DriveTenantStoragePrefix::MAX_SEGMENTS` segments and
  `DriveTenantStoragePrefix::MAX_BYTES` bytes, the trailing slash added); anything else skips the entry with the new
  reason `DriveTenantRegistryLoader::REASON_INVALID_STORAGE_PREFIX`. The prefix is part of the bucket fingerprint
  (`DriveTenantFingerprints::buildBucketFingerprint()`, `app:drive:tenants:fingerprint`); a tenant without one keeps
  its fingerprint and its keys. Two entries in one bucket stay refused whatever their prefixes (`SHARED_RESOURCE`).
- The reference manifest shows the prefix and switches `officeRenditions.enabled` on through a stage file, so the
  sandbox probe runs.

- The converter sandbox's seccomp program (`/usr/local/lib/clouddrive/converter-sandbox.bpf`,
  `docker/sandbox-seccomp`) also refuses new user namespaces: `unshare()` and `clone()` with `CLONE_NEWUSER` answer
  EPERM, `clone3()` answers ENOSYS (the C library falls back to `clone()`). The runtime probe requires the refusal
  (`unshare --user`), so the sandbox stays off under an older program. LibreOffice and git run unchanged under it.
  The container's profile `docker/seccomp/converter-sandbox.json` is unchanged: bubblewrap itself still creates the
  job's namespaces before the program applies.

- Requires `mgamadeus/ddd` ^4.3.2: the sandbox's network namespace is created by `unshare --user --net` before
  bubblewrap (no route and nothing of the host reachable; loopback down on runc, up under gVisor, which brings up the
  new namespace's own loopback; bubblewrap's `--unshare-net` only where `unshare` cannot, never under gVisor), which
  also runs under gVisor. The mount check reads the arguments of the mode Core chose for each job
  (`DriveConverterIsolationService::buildSandboxBubblewrapArguments()`); the image build requires util-linux 2.36.1
  (`unshare --map-user`).

### Upgrade

- Nothing to change for tenants without a prefix. Changing a tenant's prefix later is changing its store: it needs
  the new bucket fingerprint, and nothing is moved (docs/operations.md › Tenants › Secrets layout › Key prefix).
  Adding a prefix to an existing tenant whose bucket also holds other data of the owner: the operator's steps
  (disable, copy the drive's objects below the prefix, `storage/prefix`, new fingerprint, store probe, enable, then
  delete the old copies) in docs/operations.md › Rollout / Upgrade › 3.2.0.
- An installation that points `officeRenditions.sandboxSeccompProgramPath` to a program of its own rebuilds it from
  `docker/sandbox-seccomp` (or adds the user-namespace rules): the probe refuses a program that allows them, and
  renditions and merges stay off (L1 names the reason). The image's program needs nothing.
- The named store's prefix (`Common.ObjectStorage.stores.clouddrive.prefix`) stays single-tenant only: a tenant's keys
  are its own prefix plus the drive's key.

## 3.1.0

### Added

- Office renditions and text merges work in multi-tenant mode again, each job in a bubblewrap sandbox of its own
  (isolation `sandbox`, `DriveConverterIsolationService::runConverterInSandbox()` on Core's
  `IsolatedProcess::createSandboxed()`): fresh user, pid, ipc, mount, uts, net and cgroup namespaces (loopback only:
  no socket to clamd, a database or the store), the image and the job's working directory read-only (below the
  tenant's own temp directory), every write in a tmpfs of the tenant's `limits.renditionScratchBytes` (else
  `officeRenditions.sandboxScratchBytes`, 256 MiB), the result on standard output with a cap, time, address space,
  file size, descriptor and process limits, every process ended with the job. The sandbox's root and `/dev` are
  read-only (mgamadeus/ddd 4.3.1; `DriveConverterIsolationService::findWritableMountProblem()` keeps the sandbox off
  on a Core that leaves them writable). The source and result bytes are reserved first; a merge in a web process also
  against the tenant's `webScratchBytes`.
- Fails closed: a process that cannot run the sandbox (no bubblewrap, no user namespaces, a masked `/proc`; probed
  once per process, `DriveConverterIsolationService::findSandboxProblem()`) converts and merges nothing: renditions are
  off there (L2), a render job stores the transient failure `UNAVAILABLE`, merges answer `NOT_MERGEABLE`, L1 names the
  reason in `converterSandboxProblem` and `drive_renditions_problem` is 1. Never an unsandboxed converter.
- Single-tenant deployments may choose the sandbox with `officeRenditions.isolation: 'sandbox'`; settings
  `sandboxScratchBytes`, `sandboxSeccompProgramPath`. Nothing changes for them otherwise.
- The image ships bubblewrap; `docker/seccomp/converter-sandbox.json` is a seccomp profile for the pods that run the
  sandbox (Docker's default plus `clone`, `unshare`, `mount`, `umount2`, `pivot_root`; rebuilt by
  `docker/seccomp/build-converter-sandbox-profile.php`). Test suite `sandbox` (`tests/Sandbox/run-in-image.sh`, a CI
  job, under that profile): isolation between two tenants' jobs (processes, files, secrets, network, IPC, no writable
  mount beside `/tmp`), every limit, documents with a load macro, a linked picture, linked local files and a spreadsheet's reference to a local file, LibreOffice
  and git inside the sandbox, and renditions and merges off in a default container. `tests/Sandbox/run-mutations.sh`
  breaks each guarantee and expects its test to fail.

- The image builds a seccomp program for the sandbox (`docker/sandbox-seccomp`, for the image's architecture) and uses
  it by default (`officeRenditions.sandboxSeccompProgramPath`): SysV shared memory, message queues and semaphores and
  `memfd_create` are refused in every job, so a job holds no memory beside its limits. Multi-tenant mode refuses the
  sandbox without the program; the runtime probe checks it is in force.
- Onboarding without a race: `app:drive:schema:apply --tenant=<id>` and `app:drive:store-probe --tenant=<id>` also run
  for an entry with `enabled: false` (`DriveTenantCommandSubscriber::DISABLED_TENANT_COMMANDS`,
  `DriveTenantRegistry::findVerifiedTenant()`); a new entry is added disabled, gets its schema and store check, and is
  enabled afterwards. Every other command, request and job still treats a disabled entry as not served.
- The `app:drive:schema:apply` dry run names the target database before each block (`-- target database: <database>
  on <host> (tenant <id>)`, `(the service's database)`, `(the control store, schema <schema>)`;
  `DriveSchemaApply::buildTargetDatabaseLine()`).
- A reference Kubernetes deployment of multi-tenant mode: `docs/examples/kubernetes-multi-tenant.yaml` (placeholders
  only; gVisor for the web and render pods).

### Changed

- Text merges run under an address-space cap of their own at every isolation level
  (`DriveTextMergeService::MERGE_ADDRESS_SPACE_BYTES`, 1 GiB; the largest texts need 768 MiB) and, in the sandbox, at
  most 16 processes; above it a merge is `NOT_MERGEABLE`.
- A rendition reads its source only up to the blob's recorded size (`DriveBlobsService::copyObjectToFileUpTo()`) and
  refuses a stored object whose size differs (`UNAVAILABLE`, tried again later).
- Scratch reservations count every byte once (a process holds the larger of its reservation and its written files)
  and check apart: the configured room (`DriveBlobsService::findConfiguredScratchBytes()`, every tenant), the free
  space (reserved bytes not written yet) and a web pod's tenant budget `webScratchBytes` (the tenant's own processes
  only). Before, another tenant's reservations counted against a tenant's allowance and written bytes counted twice.
  A directory removed while it is measured is no error, and a merge whose reservation fails answers `NOT_MERGEABLE`.
- `DriveConverterIsolationService::findWritableMountProblem()` also refuses a writable bind that is not bound again
  read-only (`--bind`, `--dev-bind`, their `-try` forms, `--bind-fd`, `--overlay`, `--tmp-overlay`).
- The image's `Base/Database.php` turns `requireActiveScope` on by itself in multi-tenant mode
  (`CLOUDDRIVE_SERVER_TENANTS_FILE` set); a multi-tenant deployment needs no database file of its own.

### Deprecated

- `DriveOfficeRenditionsService::createConvertProcess()` (deprecated before) and
  `DriveConverterIsolationService::buildConverterCommand()` throw `UNAVAILABLE` for the sandbox and in multi-tenant
  mode (never an unsandboxed converter there). `createConvertProcess()` is removed in the next major;
  `buildConverterCommand()` stays the command line of the uid levels (`runConverter()`).

### Upgrade

- Multi-tenant deployments that want renditions and merges give the `drive_render` consumers and the web pods a
  runtime that runs the sandbox: recommended gVisor (or a comparable isolated runtime; the gVisor behaviour was checked
  only in a nested `runsc` on arm64, not in a cluster or on amd64); otherwise the shipped seccomp
  profile with an unmasked `/proc` (Docker: `seccomp=docker/seccomp/converter-sandbox.json`, `systempaths=unconfined`,
  on AppArmor hosts a profile that allows `mount`; Kubernetes: a `Localhost` profile and `procMount: Unmasked`).
  `seccomp=unconfined` / `apparmor=unconfined` only on development machines. Count each job's tmpfs in the pod's
  memory limit (docs/operations.md › Converter isolation › Sandbox, Rollout › 3.1.0: the operator's steps from 3.0.x).
  The ingest, transfer, maintenance and prober pods keep their runtime. Without it nothing changes.
- Single-tenant installations with `officeRenditions.isolation: 'sandbox'` outside the image must provide the seccomp
  program at `/usr/local/lib/clouddrive/converter-sandbox.bpf` (build it with `docker/sandbox-seccomp`), point
  `sandboxSeccompProgramPath` to their own, or set it empty (no filter); otherwise renditions and merges answer
  `UNAVAILABLE` / `NOT_MERGEABLE` and L1 names the reason.
- Multi-tenant deployments that mounted their own `Base/Database.php` only for `requireActiveScope` can drop it (keep
  it in sync with the image's file otherwise, the key included).
- Pod Security `restricted`: the sandbox runs there only under gVisor; the seccomp-profile variant needs
  `procMount: Unmasked`, which `restricted` does not allow (renditions and merges stay off). Under gVisor
  `officeRenditions.maxProcesses` counts every process of `www-data` in the pod (docs/operations.md › Converter
  isolation › Runtime).
- In multi-tenant mode the web pods need the control store's login too (breakers, identity confirmation), unlike
  single-tenant web pods. `/readyz` stays 503 while the tenant file holds no verified entry.
- Accepts `mgamadeus/ddd-clouddrive` ^2.0 beside ^1.0 (its `DriveServiceUnavailableException` answers 503 there; the
  server neither throws nor catches the client's exception, its own `DriveServiceUnavailableException` is unchanged).
- Requires `mgamadeus/ddd` ^4.3.1 (its sandbox root and `/dev` read-only; the drive keeps the sandbox off on a Core
  that leaves them writable).

## 3.0.2

### Changed

- chore(deps): requires `mgamadeus/ddd` ^4.3.0. Core now empties the scope-bound state of its services on every change
  of the database scope (issues context, named object stores, OAuth configuration). The drive already set its tenant
  label (`tenant` in the issues context) after the switch and keeps no store under a name (a tenant's store is built
  and keyed by `DriveBlobsService`), so nothing changes for a deployment; a test now holds that the label of the
  previous tenant never reaches an event of the next one.
- `config/process-state-classification.php` no longer classifies Core's service properties: Core's own file does (the
  issues context, the named stores, the OAuth client and the active locales as reset on a scope change). The
  inventory now covers controllers too; the drive's controllers keep no state.

### Documentation

- docs/operations.md › Tenants › PostgreSQL between tenant databases: why the drive does not use Core's statement
  timeout per scope (`statementTimeoutSeconds`, refused on pooled PostgreSQL) and keeps the role's timeout plus its
  own 3 s `SET LOCAL` on entering a tenant; `Base.Database.scopes.<SCOPE>.statementTimeoutSeconds` must stay unset for
  a tenant scope.

## 3.0.1

### Fixed

- fix(content): E1 (and the rendition and card checks behind it) for a file never released no longer answers "waits
  for its scan" when its only version was blocked: the 404 names the outcome from the newest version's blob (blocked by
  the malware scan, refused by the type rules, scan failed and run again, or waiting), never the scanner's words. The
  C16 card `state` is derived from the blob state, not from the message text: a file refused by the type rules is now
  `blocked` (was `pending scan`). `DriveContentGrantsService::buildUnreadableBlobReason()`,
  `findFileCardStateOfUnreadableBlob()`, `CARD_STATE_*`. The transfer skip `NOT_RELEASED` no longer says "or the scan
  blocked it" (a blocked file is `BLOCKED`).

## 3.0.0

**Multi-tenant mode.** One deployment can serve several host deployments, each with its own database, bucket and keys,
chosen by a tenant file (`CLOUDDRIVE_SERVER_TENANTS_FILE`, JSON or YAML, `clouddrive.tenants/v1`). Without the file
the service runs single-tenant as before. Operator's sheet: docs/operations.md › Tenants; what a host observes:
docs/api.md › 1.8.

### BREAKING

- PHP API: `DriveServiceCredentials::verifyAuthorizationHeader()` returns a `DriveTenantCredentialMatch` (tenant,
  host, kind) and `DriveServiceCredentials::readEntries()` a `DriveServiceCredentialEntries`. Code of a host kernel
  that calls them changes with them.
- PHP API: `DriveControlStoreService::attachMessageToLease()` takes the admission id (`$admissionId`) and answers
  `ATTACH_RESULT_ADMISSION_EXPIRED` when the admission is no longer valid; a subclass that overrides it changes its
  signature.
- The web gateway's slot record grows to 121 bytes (a 40-character tenant id). The container's start writes the slot
  file fresh; nothing to migrate.
- A new job `DriveIngestBlobMessage` on `drive_ingest` (the scan of a completed K11 blob in multi-tenant mode). The
  reference kernel routes it; **a kernel of your own adds**
  `DDD\Domain\CloudDrive\MessageHandlers\DriveIngestBlobMessage: drive_ingest` to its Messenger routing. A
  consumer of 2.1.0 does not know the type and refuses such a row into `drive_failed`: in a rolling upgrade, roll the
  `drive_ingest` consumers before the web pods and the maintenance (the other ingest rows decode on both releases).

### Added

- feat(tenants): tenant registry with per-entry checks (skipped entries with a reason, the others served), secrets
  per tenant in `<secretsRoot>/<id>/` bound to the entry by HMAC fingerprints (`resourceFingerprints`: `database`,
  `directDatabase`, `bucket`), server-side identity of each tenant database (pooled and direct host), reload by digest keeping the last good registry and, during a secret rotation, the previous generation.
- feat(tenants): a credential resolves to exactly one tenant, entered before any route, command (`--tenant`,
  `--all-tenants`) or job; Core's database scope, cache and lock keys, the store client, scratch, the settings overlay
  (allowlisted keys only) and tokens (claim `tn`, key per tenant) follow the active tenant. No active tenant in
  multi-tenant mode fails closed (`Base.Database.requireActiveScope`). The single-tenant secrets and database values
  in the environment are refused there.
- feat(tenants): `TRANSFER` credentials (environment `<hostId>:TRANSFER:<sha256>` or the tenant file) reach only the
  working-copy byte routes; elsewhere 403 `TRANSFER_CREDENTIAL`.
- feat(tenants): job queue across tenant databases: each tenant's jobs in its own `messenger_messages` table, signed
  with its own key; shared consumers admitted per tenant atomically by the control store (`tenant_admissions`;
  reserved shares first, then least recently served within burst; live consumers by heartbeat); quarantine of a
  tenant on a queue after 3 job deaths within 3 × (handle deadline + 120 s) + 10 min, paused for 30 minutes
  (`app:drive:tenants:queue-unpause` lifts it); a breaker per tenant in the control store (3 failures in 60 s,
  supervisor kills of a fetch or an ack on the tenant's database count, once per admission or lease; the phase pipe
  and the control event mark the control store's time as the platform's, a kill there counts for nobody; a fetch
  whose tenant time adds up past the fetch deadline is a stall at its close, and so is a fetch
  whose admission expired before the attach while the tenant's own time was the larger share (once per admission;
  an expiry the platform's time caused counts for nobody); a control store that cannot confirm a
  tenant's identity costs it nothing, while the enter's statements on the tenant's database are its time, under a 3 s
  statement timeout, and the trust check charges each question to the side it asks; after a failed read of the store one request asks it again, the others answer from the memo) and the prober loop `app:drive:tenants:probe` (only a probe that finds the
  database taking writes clears the backoff).
- feat(tenants): web shares per tenant at the gateway (`shares.web`), `limits.requestsPerMinute` (APCu, per pod),
  `limits.maxFileBytes`, scratch reserved before it is written; every local copy reads at most the reserved bytes
  (a store without ranged reads, `StreamingObjectStorage`, is refused for copies and import sources).
- feat(tenants): one shared clamd: every scan runs in an ingest consumer (D3 and K11 queue it and answer `PENDING`;
  K11, F5 and F7 with `scanWaitSeconds` commit the job first, with the operation's result (a retry after a failed or
  cut-off wait replays it), and wait for it, at most 10 s, answering the state reached;
  D3 with `isQueued`, answering the blob's state now, never a `PENDING` it does not have), a tenant sees only the
  outcome; the scanner's words go to the platform log.
- fix(scans): a blob without a version whose scan failed (`SCAN_FAILED`, an EXTERNAL space's blob of K9-K11) is
  scanned again: K11 and the maintenance queue its ingest again, once while one waits
  (`DriveBlobsService::dispatchIngestOfBlobWithoutVersion()`); before, it stayed `SCAN_FAILED` for good. An ingest
  message carries the stamp of its dispatch and completes only that one: a message lost past
  `ingestLostMessageHours` that runs after its replacement was sent no longer marks the replacement handled (a message
  of an earlier release, without the stamp, completes as before). The stamp travels as a header of its own
  (`DriveIngestDispatchStamp`, signed like every stamp), not as a field of the message: jobs queued by 2.1.0 still
  decode, and a 2.1.0 consumer during a mixed rollout drops the stamp it does not know and runs the job as before.
- feat(tenants): `/metrics` with the platform credential is the platform view (registry, breakers, queue facts of the
  control store; no tenant database asked: `drive_tenant_up`, `drive_tenant_breaker_open`, `drive_queue_paused`,
  `drive_consumers_live`, `drive_consumers_reservation_deficit`, `drive_tenant_bookkeeping_failures_total`, …), admitted by the shipped gateway for `/metrics` only; with a tenant
  credential the tenant's own gauges. The gateway answers a tenant waiting for its secrets 503 `TENANT_UNAVAILABLE`
  with `Retry-After` (its decision: `DriveGatewayAdmission`).
- feat(tenants): `app:drive:control-store:apply` (the control store's tables with its own role, the platform's
  bootstrap) and `app:drive:tenants:fingerprint` (an entry's `resourceFingerprints`, a retired credential's
  fingerprint; prints no secret), `--all-tenants --parallel=<n>` (tenant subprocesses at once; `maintain` children
  share a 900 s round in whole waves, at least 60 s each and never more than `--parallel` at once: when they do not
  fit, the round takes longer with a warning; every tenant runs, in an order rotated by the round number the control store counts) and `app:drive:tenants:breaker-reset` (closes a tenant's breaker after the cause
  is fixed). The prober half-open-probes only open breakers and never opens a closed one; its hint query reads one
  indexed row per queue (`app:drive:schema:apply` adds the partial index `drive_messenger_delivered`).
- test: the process-state inventory (`tests/Kernel/ProcessStateInventoryTest.php`,
  `config/process-state-classification.php`) and the isolation suite with two and three tenant databases and buckets
  (`tests/Integration/Tenants/`).

### Fixed (also single-tenant)

- fix(queue): the job queue binds the active database scope in single-tenant mode too (a transport never keeps a
  connection of a scope it was created in).

### Limits of this release

- Office renditions and text merges are off in multi-tenant mode whatever the settings say (their converters need a
  per-job sandbox not wired yet). Single-tenant unchanged.
- The tenant file is accepted as JSON or YAML (data only).
- `limits.webScratchBytes` is accepted and read by nothing yet: no web path writes a tenant's bytes to scratch.
- The breaker state lives in the control store (not in a cache); a cache only mirrors it. While the control store
  cannot be read, a pod serves on the last state it read for at most `settings.tenants.breakerStaleServingSeconds`
  (default 300 s), then fails closed (every breaker open).
  A verified database identity is served on for the same bound; a failed store read is remembered for 5 s. The web
  pool needs a shared cache (APCu or Redis), else a control-store outage is a 503 at once.
- The test suites run the buckets on SeaweedFS (S3-compatible); a provider's guarantees are still checked with
  `app:drive:store-probe`.

### Host steps

Single-tenant deployments: none beyond the routing line for a kernel of your own (BREAKING above). The schema apply
and control store apply of every release stay as they are; this release's `app:drive:schema:apply` adds the partial
index `drive_messenger_delivered` on the job table, built CONCURRENTLY on a connection of its own to the direct host (sends and fetches go on; an older open
transaction makes it wait at most 10 s, then the apply warns and the next apply builds it; the hint query works
without it, slower).

Moving to multi-tenant mode (docs/operations.md › Tenants):

1. Platform secrets: `fingerprint-key` and `token-signing-keys` in the platform secret directory; per tenant its
   secret directory (database, bucket, queue key, `tenant-id`).
2. Write the tenant file (`app:drive:tenants:fingerprint <id>` for each entry's fingerprints), set
   `CLOUDDRIVE_SERVER_TENANTS_FILE`, remove `PLATFORM_DB_DEFAULT_*` (direct ones included),
   `CLOUDDRIVE_SERVER_API_KEYS`, `CLOUDDRIVE_CONTEXT_PUBLIC_KEYS`, `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` from the
   deployment, set `Base.Database.requireActiveScope` and leave `Common.Workers.enabled` off.
3. `app:drive:control-store:apply` (the tenant tables of the control store, `tenant_queue_deaths`,
   `tenant_queue_pauses`, `tenant_bookkeeping_failures`, `tenant_admission_ends` and `maintenance_rounds` included), then
   `app:drive:schema:apply --all-tenants --dryRun` and without `--dryRun`.
4. Size consumers to Σ reserved + 1 per queue, `webSlots` to `pm.max_children` − 2; one prober
   (`app:drive:tenants:probe`) per deployment beside the maintenance loop (`app:drive:maintain --all-tenants`).
5. The shared clamd: `DisableCache yes`, reachable only from ingest consumers (docs/operations.md › Tenants › Shared
   malware scanner). Shared PostgreSQL cluster: the rules of docs/operations.md › Tenants › PostgreSQL between tenant
   databases, or a cluster per tenant.
6. A single-tenant deployment moved in as a tenant keeps its old tokens readable with `legacyTokenKeysUntil` (at most
   31 days).

## 2.1.0

- feat(metrics): `/metrics` adds the gauge `drive_queue_oldest_age_seconds{queue_name}`, one series per queue of
  `drive_messenger_messages`: the seconds since the oldest message ready for a consumer became available
  (`delivered_at IS NULL` and `available_at` reached: a leased or a delayed message is not counted), 0 when none and
  before the Messenger table exists (`DriveMetricsController::findOldestReadyMessageAgeSecondsPerQueue()`). One grouped
  query over `messenger_messages`. docs/operations.md › Monitoring names an example alert. No host step.

## 2.0.2

Four findings of an external review of 2.0.1. No schema change; host steps below (a new reason code, a setting for a
control store on another server, the grants the trust check reads with).

- fix(queue): the control store's trust check reads the roles PostgreSQL really runs the application as, not the
  configured login names. It opens the pooled and the direct application connection with the process's credentials
  (`DriveControlStoreService::APPLICATION_CONNECTION_NAMES`, as Core opens them) and checks their `session_user` and
  `current_user` (behind a pooler's `user=` mapping: the backend role), plus the login name when a role of that name
  exists on the store's server, each with every role it can act as. 2.0.1 checked `PLATFORM_DB_DEFAULT_USER` /
  `_DIRECT_USER` by name and let a name missing on the store's server pass. A boundary that cannot be proved fails
  closed with the new reason `CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED`
  (`DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED`): an application connection that cannot
  be opened or asked, an effective role missing on a server the connection reaches, and a connection to **another
  server** than the store (`pg_control_system()` system identifier, `DriveControlStoreService::findServerIdentity()`;
  unreadable counts as another server) unless the operator asserts
  `controlStore.applicationCredentialsCannotReachControlServer` (`DriveControlStoreService::SEPARATE_SERVER_ASSERTION_SETTING`);
  with it, the effective roles that exist on the store's server are still checked; no application connection in the
  environment at all (`PLATFORM_DB_DEFAULT_HOST` and `_DIRECT_HOST` empty) fails closed the same way.
  `pg_write_all_data`, owning the store's sequence or UPDATE on it (`setval`) count as violations, CREATEROLE stays
  one; owning the drive's database, CREATE on it, `pg_read_all_data` and BYPASSRLS (no row security on the store) do
  not.
  `DriveControlStoreService::getApplicationRoleNames()` is deprecated (unused by the check), `PLATFORM_DB_DEFAULT_DIRECT_USER`
  is no longer read by it.
- fix(queue): lease fencing. A row is taken over on the spot only when the first lease is past its deadline **and** its
  consumer has no fresh heartbeat (a supervisor that still beats ends its child and its next child records the death).
  The lease id is the fencing token (one open lease per uuid, a closed lease never reopens): an ack or reject closes the
  lease only while it is open, in the transaction that writes the ledger, else `DriveQueueLeaseLostException` and
  nothing is recorded or deleted (`DriveControlStoreService::closeLease()`, `DriveControlStoreService::isLeaseLive()`);
  a superseded worker's sends (follow-up jobs, Symfony's retry, the failure copy) are refused
  (`DriveDoctrineTransport::send()`), its consumer ends before the retry and the ack
  (`DriveQueueWorkerSubscriber::findLostLeaseRefusal()`, exit 70), and its drive writes stop at
  `DriveQueueConsumerService::assertCurrentLeaseIsLive()`: before a drive transaction commits, before a job starts,
  at the progress points of long work (`DriveOperationsService::extendLeaseOfCurrentOperation()`), before an ingest
  releases its version and before a rendition is stored. Remaining at-least-once windows, documented: a worker that
  dies between its business commit and its ack, and a takeover between a write check and its commit (two databases;
  the ack is fenced atomically).
- fix(queue): `app:drive:queue:discard-failed` no longer deletes an authentic job without a ledger entry. A row the
  decode refuses for its size or an added unsigned header (`OVERSIZED`) whose signed part verifies is discarded with
  its uuid in the ledger (`DriveQueueSerializer::authenticateIdentityOfRow()`); before, it was deleted as "can never
  run" while a stored copy without the header stayed runnable. A row whose identity cannot be authenticated is kept
  and reported (`DriveQueueDiscardFailed::OUTCOME_KEPT_UNVERIFIED`, exit 1); `--deleteUnverified` deletes such rows,
  reported as deleted without a ledger entry.
- fix(gateway): every write of the admission slot file is checked (`DriveAdmissionSlotFile::writeRecordsInPlace()`):
  all bytes written (a short write is continued, one without progress fails), flushed and the file cut to its records;
  a failing step throws `DriveAdmissionUnavailableException` (admit: 503; bind: refused). 2.0.1 ignored the return
  values of `fwrite`, `fflush` and `ftruncate`, so a failed write left the slot FREE while the admission and the bind
  answered success: one slot could admit twice. A record a failed write left half written fails its checksum and
  counts as occupied.
- docs: `docs/operations.md` › Job queue › Control store role (effective roles, what is not a violation, fail closed,
  the operator's assertion), › Lease fencing (new), › Control store alerts (the new reason), › Failed jobs ›
  Discarding, › Web gateway › Slot file, › Rollout / Upgrade (2.0.2), Commands; the skill and its code map.

**Host steps:**

1. Before the switch, run `app:drive:schema:apply` (no schema change; it runs the new trust check and exits 1 with the
   reason) or `app:drive:queue:check-control-store` in a consumer pod with the new image.
2. The consumers and the maintenance loop open the application's connections for the check: they need
   `PLATFORM_DB_DEFAULT_USER` / `_PASSWORD` / `_DATABASE` / `_HOST` / `_PORT` / `_DIRECT_HOST` (`_DIRECT_PORT`), as Core
   reads them anyway, and the application role and the control role need EXECUTE on `pg_catalog.pg_control_system()`
   (granted to PUBLIC by default; grant it back where it was revoked, or see 3).
3. **A control store on another PostgreSQL server** than the application's connections: make sure the application's
   credentials reach no role there (no pooler route, no login of the same name and password), then set
   `'controlStore' => ['applicationCredentialsCannotReachControlServer' => true]` in `CloudDrive.Server.settings`.
   Without it the consumers fetch nothing (`CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED`).
4. Behind a pooler that maps the application login to another backend role: that backend role must have no right on
   `drive_control` (it is checked now).
5. Roll the consumers over together (or scale the 2.0.1 ones to 0 first): a 2.0.1 consumer is not fenced and takes
   a row over at the deadline without the heartbeat check (a job may run twice, as under 2.0.1). Leases written by 2.0.1 and the rows in `drive_failed`
   need nothing.
6. Alert on the new reason code `CONTROL_STORE_TRUST_BOUNDARY_UNVERIFIED` like on the other `CONTROL_STORE_*` codes.
7. A script that relied on `app:drive:queue:discard-failed` deleting forged or 1.0.x rows adds `--deleteUnverified`
   (without it they are kept and the command exits 1).

## 2.0.1

Production sizing of the job queue's control store. No schema change, no new secret; one host step below (none for
the backlog: the maintenance deletes it).

- fix(queue): an empty poll writes nothing to the control store. 2.0.0 inserted a lease before every fetch and closed
  it `RELEASED` when no row came: one row per poll (measured on a test deployment: ~13 rows/s with five consumers, two
  of them at `--sleep=0.2`, ~1.1 million rows a day on an idle drive). The lease is now claimed in memory and
  **inserted with its message** in the transaction that takes the uuid's lock and checks the replay ledger
  (`DriveControlStoreService::claimLease()` writes nothing, `attachMessageToLease()` inserts): a lease row exists only
  for a fetched message, one per message. Every 2.0.0 guarantee is kept: the lease before the fetch fenced nothing (a
  consumer killed between the fetch and the attach left a lease without a message, which was never a death; now it
  leaves none, and its row comes back after `redeliver_timeout` either way); deaths stay per `originUuid`, the ledger
  check stays under the uuid's lock, a kill in FETCH before the attach is no death and one after it is, ACK kills and
  the event file are unchanged. Before a fetch the consumer still requires a reachable, trusted store (the memoised
  check, which now also requires a writable store: not in recovery, INSERT / UPDATE / DELETE of the control role on
  every table; it fetches nothing otherwise). A store that fails at a fetched row anyway is marked not available for
  30 s, and the row goes back unhandled **with its delivery count as before the fetch**
  (`DriveDoctrineConnection::releaseFetchedRow($messageId, $deliveryCount)`): a store that answers reads but refuses
  writes never moves a job to `drive_failed` as `DELIVERY_LIMIT`. The checks of a fetched row (`isReplayed()`,
  `countDeaths()`, `hasAgeExemption()`, `isRowOfCompletedLease()`) throw when the store is not available instead of
  answering "no objection" (the row is released; in 2.0.0 they answered no / 0). An attach whose commit answer was
  lost is closed before the consumer's next fetch (`DriveQueueConsumerService::rememberPossiblyWrittenLeaseId()`). The
  only regular writes of an idle consumer are its heartbeat, one row per consumer updated every `heartbeatSeconds`
  (5 s).
- fix(queue): `app:drive:maintain` deletes closed leases without a message whatever their age
  (`DriveControlStoreService::pruneClosedLeasesWithoutMessage()`, the RELEASED and ABANDONED rows of 2.0.0: one keyset
  pass over the primary key per run, after every other prune; a failing batch is logged and retried next run, the
  maintenance exits as before) and closed
  leases past `replayLedgerRetentionSeconds` in batches of 10,000 (at most 1,000,000 per kind and run, each batch its
  own statement under the 10 s statement timeout; 2.0.0 deleted them in one statement, which a backlog of millions
  could run past), and heartbeats of consumers gone longer than the retention (one row per pod name was never
  pruned).
- feat(queue): an unavailable control store is logged with a stable reason code: `CONTROL_STORE_AUTH_FAILED` (a
  refused login: wrong or rotated password, unknown role, no `pg_hba` entry), `CONTROL_STORE_UNREACHABLE`,
  `CONTROL_STORE_SCHEMA_MISSING`, `CONTROL_STORE_NOT_WRITABLE`, `CONTROL_STORE_TRUST_BOUNDARY_VIOLATED` (`DriveControlStoreUnavailableException`, issues-log
  context `reasonCode`, one issue group per reason; a new reason is logged at once, the same one every 10 minutes per
  process). `app:drive:queue:check-control-store` checks the store with the pod's credentials (exit 0
  `CONTROL_STORE_AVAILABLE`, exit 1 `<REASON_CODE>: <detail>`, nothing logged): the readiness probe of the consumer
  pods. `/readyz` of the web pods stays on the drive database only (the web side never uses the control store). The
  maintenance line of an unavailable store names the reason (it still exits 0).
- fix(maintenance): the ingest dispatch lock key carries the active database scope
  (`DriveMaintenanceService::buildIngestDispatchLockKey()`: `clouddrive.maintain.ingest-dispatched.<16 hex of the scope>_<versionId>`;
  without a scope the key is unchanged): a version id of one tenant never holds back the same id of another. Tenants
  are separated by the key, never by clearing the cache. The service's other locks are PostgreSQL transaction locks
  of the scope's own database (per database by nature) or of the control store (keyed by tenant).
- docs: `docs/operations.md` › Job queue › Control store sizing (steady-state rows and bytes per consumer and per
  message, idle and busy), › Control store alerts (the exact issue, the readiness probe), › Rotating the control store
  password (the credentials are read from the process environment at each connect; a pod keeps the old secret until
  it restarts: restart on a Secret change).

**Host steps:**

1. Roll out 2.0.1 (no schema step, `app:drive:schema:apply` is a no-op). Empty polls stop writing at once.
2. Nothing to clean up by hand: the next `app:drive:maintain` runs delete the RELEASED backlog, up to 1,000,000 rows
   per run (the loop's 900 s: ~1.1 million rows go in about two runs). To drop it at once instead, as the control role:
   `DELETE FROM drive_control.leases WHERE closed_at IS NOT NULL AND message_uuid IS NULL;` (a large backlog: in
   batches, or `SET statement_timeout = 0` for that session), then `VACUUM drive_control.leases;`.
3. Restart the worker pods on a change of the control store Secret (`PLATFORM_DB_DRIVE_CONTROL_PASSWORD`), e.g. with a
   reloader annotation: a running pod keeps the old password. Optional: the consumers' readiness probe
   `php app/bin/console app:drive:queue:check-control-store --no-debug` and an alert on the issue's
   `reasonCode` (operations sheet › Job queue › Control store alerts).

## 2.0.0

Single-tenant hardening, released as **2.0.0** (breaking: the new control store role is a required deploy step, and
`messenger:failed:retry` no longer runs drive jobs). One additive schema step (schema `drive_control`), no data move; **a new database role and
secret for the control store** (`PLATFORM_DB_DRIVE_CONTROL_USER` / `_PASSWORD`, required outside dev and test stages);
host steps below.

- feat(queue): the rows of the `drive-doctrine://` transports are signed flat JSON. One schema per message class
  (`DriveQueueMessageInterface::getQueueSchema()`), a codec that builds only the known messages and stamps without
  their constructors (`DriveQueueJsonCodec`), an HMAC-SHA256 under a queue key derived from
  `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` (no new secret), a new identity stamp per send with `originUuid`
  (`DriveMessageIdentityStamp`), the row size read before the row (`queue.maxRowBytes`, 64 KiB), a job fetched only
  from the queues of its class (`DriveQueueJsonCodec::QUEUE_NAMES_BY_MESSAGE_CLASS`; `queue_name` is not signed). No PHP
  unserialization in a consumer. A refused row goes to `drive_failed` with `X-Drive-Refusal` (`DECODE_REFUSED`,
  `LEGACY_FORMAT`, `OVERSIZED`, `REPLAYED`, `REPEATED_WORKER_DEATH`) and is never deleted.
  **Behaviour change:** a 1.0.x row is refused by a 2.0.0 consumer (`LEGACY_FORMAT`) until
  `app:drive:queue:resign --convertLegacyRows` converts it; a 1.0.x consumer deletes a 2.0.0 row it reads (rollback:
  docs/operations.md › Rollout / Upgrade › Rollback to 1.0.3).
- feat(queue): control store `drive_control` (`DriveControlStoreService`: leases, deaths per `originUuid`, replay
  ledger, kills, heartbeats) on its own connection (3 s connect timeout, 10 s statement timeout) **with a role of its
  own** (`PLATFORM_DB_DRIVE_CONTROL_USER` / `_PASSWORD`; `_HOST` / `_PORT` / `_DATABASE` optional). Before anything is
  consumed, the store checks that the application roles cannot write it (no superuser, no member of the control role,
  not the schema's or a table's owner, no CREATE on the schema, no INSERT / UPDATE / DELETE / TRUNCATE / REFERENCES /
  TRIGGER on its tables and no column right on them, checked for every role the application role can act as, `SET
  ROLE` without INHERIT included: `DriveControlStoreService::findTrustBoundaryViolation()`); otherwise the consumers
  fetch nothing. Every control statement runs in a transaction with `search_path` `pg_catalog, pg_temp` and its
  statement timeout set for that transaction only (`DriveControlStoreConnection`; nothing for the session, so a
  transaction pooler hands no setting to the application's connections), and the control SQL names built-ins as
  `pg_catalog.*` (no overload another role planted runs as the control role). Shared credentials
  only in a stage of `controlStore.sharedCredentialsStages` (default dev, test, local; never `prod…`), with a warning.
  Attach and completion of one message uuid are serialised (a copy never runs after its original; the replay ledger
  is the only once-only guard); an ack records its uuid in the ledger **before** it deletes the row, a reject (a
  failed job) writes no ledger entry and keeps its uuid in `drive_failed` (a control store that fails there keeps the row:
  at least once), and a row whose outcome was recorded but whose delete did not run is deleted when it comes back.
  **Fails closed:** without a reachable, trusted control store the consumers fetch nothing (logged every 10 minutes);
  the 1.0.3 delivery counter stays on as a second line. `app:drive:schema:apply` creates it with the control role,
  revokes PUBLIC and exits 1 when the trust boundary is not kept; `app:drive:maintain` reaps and prunes it. About 335
  bytes per message. **Breaking deploy step:** a production deployment needs the new role and secret (Deploy steps 2);
  an application role that is a superuser makes the consumers fetch nothing.
- feat(queue): `app:drive:queue:supervise <transport>` runs `messenger:consume` as its child with phase deadlines
  (FETCH / HANDLE / ACK, `queue.*DeadlineSeconds`), kill records, heartbeats (the deadline loop does no database I/O: a
  kill goes to the consumer's control event file first, `DriveQueueControlEventFile`, then a control agent child,
  `--controlAgent`, applies it; the next child applies what is pending before it counts deaths, and a death the reaper
  recorded before the event arrived is corrected (ACK_KILLED, the count lowered, once); a stalled agent is replaced
  after 30 s), restart backoff and a scratch `TMPDIR` emptied after every
  job (a conversion gives the converter group search access to its ancestors); a kill in ACK is no death. The consumer ends before the ack (exit 70) when a handler left a
  transaction open, after-commit work pending or its fail-closed reset failed. **Behaviour change:** a job that runs
  past its queue's handle deadline (`drive_render` 300 s, `drive_ingest` 900 s, bulk and transfer 1800 s) is killed;
  raise `queue.handleDeadlineSeconds` above the longest job of a queue.
- feat(queue): `app:drive:queue:resign [--dryRun]` re-signs rows of an old queue key after a key rotation, keeping
  their identity (`DriveQueueSerializer::encodeKeepingIdentity()`); `--convertLegacyRows` (once, at the upgrade)
  converts 1.0.x rows in place, `--returnLegacyRows` returns them to their queue for a rollback; rows a consumer holds
  are skipped. Without `--convertLegacyRows` an unsigned row is never signed.
- feat(queue): `app:drive:queue:retry-failed --id <id>… | --all [--dryRun]` (`DriveQueueRetryFailed`) sends failed
  drive jobs back into their queue with exactly their signed bytes (same uuid, same MAC), only when the consumer that
  moved the row recorded its failure in the control store (`failures`, keyed by the uuid, written from the bytes in
  memory; the row's header is never trusted). The entry also exempts that uuid from `maxMessageAgeSeconds` until it
  completes; the replay ledger still runs every uuid once, so a saved failed row put back, two retries or a lost
  commit answer run the job once. Never a row a consumer refused (except `REPEATED_WORKER_DEATH` by `--id`, its
  deaths forgotten). After a retry the entry exempts that uuid from `maxMessageAgeSeconds` for
  `maxMessageAgeSeconds` from the retry (never before one); an unfinished entry is pruned after that window, and the
  deaths of a quarantined job stay while its failure is open. No row moves to `drive_failed` without its entry
  (recording fails closed). A copy whose uuid another live lease holds is left unhandled; an expired lease of the
  same row is reaped on the spot as a death.
- feat(queue): `app:drive:queue:discard-failed --id <id>… | --all [--dryRun]` (`DriveQueueDiscardFailed`) discards
  failed drive jobs: their uuid into the replay ledger (`DISCARDED`), then the row deleted. **Behaviour change:**
  `messenger:failed:remove` is refused for drive jobs (exit 70, naming the new command), and `drive_failed` is never
  consumed (`messenger:consume drive_failed` gets nothing; a drive job without a lease ends the consumer). **Behaviour change:** `messenger:failed:retry` cannot run a
  drive job (no lease: the consumer refuses it and ends with exit 70, naming the new command).
- feat(gateway): the web pod admits a call before it reads its body. nginx: limits per source and raw `Authorization`,
  411 for chunked bodies, 415 for form and multipart bodies, 413 above 1 MiB (64 MiB on the four PUT byte routes),
  `auth_request` to a second FPM pool `admit` (`app/gateway/admit.php`, no kernel, 401 or a slot of the pod's slot file,
  else 429 / 503). PHP: `enable_post_data_reading = Off`, `DriveGatewaySubscriber` binds the slot to the FPM child,
  reads the body at 64 KiB/s or faster (408), ends a child whose body does not progress at that rate per 30 s window,
  measured from outside as the child's socket reads (`rchar` of `/proc/<pid>/io`; the child named by pid and start
  time, so a reused pid is never signalled; a trickle the blocked read never
  sees, whatever length it declared; the next admission's reconcile, SIGKILL), frees the slot in the last shutdown
  function; a dead child's spool files are deleted before its slot is freed, and a failed sweep keeps the slot. The
  container's start empties the spool before it writes free slots (`admit.php --init <slots file> <count> <spool>`);
  a spool it cannot empty stops the start. 14 slots of 16 children; the probes run on a
  pool of their own (`probe`, GET/HEAD without a body, limited). An `Authorization` header above 200 bytes is refused
  (401) before the limits.
  **Behaviour change:** JSON bodies above 1 MiB, chunked, form and multipart bodies are refused; a missing or unknown
  credential answers 401 before the body is read.
- feat(converter): the runner sets `RLIMIT_FSIZE`, `RLIMIT_NOFILE`, `RLIMIT_NPROC` on the converter
  (`officeRenditions.maxFileBytes` 512 MiB, `maxOpenFiles` 1024, `maxProcesses` 256; `run --max-file-bytes …`);
  text merges (`git merge-file`) run through the runner as the converter uid. **Behaviour change:** a conversion that
  writes a file above 512 MiB fails.
- feat(database): the drive's scopes connect with a 3 s timeout (`Base.Database.scopes.DEFAULT.connectTimeoutSeconds`
  of the reference kernel; Core's driver): a silent server or a pooler in PAUSE fails the connect instead of hanging.

**Deploy steps** (docs/operations.md › Rollout / Upgrade › 2.0.0):

1. Scale every `drive_*` consumer to 0 (the maintenance loop may run on).
2. **New:** create the control store's role (`CREATE ROLE drive_control LOGIN PASSWORD '…'`, `GRANT CONNECT, CREATE ON
   DATABASE <drive database> TO drive_control`) and its secret `PLATFORM_DB_DRIVE_CONTROL_USER` /
   `PLATFORM_DB_DRIVE_CONTROL_PASSWORD` for the schema job, every consumer and the maintenance loop. The application
   role must be no superuser and no member of it.
3. `app:drive:schema:apply --dryRun`, then `app:drive:schema:apply`, with the new image (creates `drive_control` with
   the control role; exit 1 when the application role could write it).
4. Roll out web, workers and the loop on the new image, with:
   - consumers started as `php app/bin/console app:drive:queue:supervise <transport> --limit=<limit> --timeLimit=3600
     --memoryLimit=<memoryLimit>` (`drive_render` also `--scratchRoot=/tmp/drive-render`);
   - the web pod's PHP container with a volume at `/var/lib/clouddrive/spool` (`emptyDir`, `sizeLimit: 1152Mi`,
     writable by `www-data`); a host with its own nginx or FPM files takes over the changes of `docker/`;
   - a NetworkPolicy for the `drive_render` pods: egress to the database and the bucket (and DNS) only, no clamd.
5. `app:drive:queue:resign --convertLegacyRows --dryRun`, then `app:drive:queue:resign --convertLegacyRows`.
6. Scale the consumers back up.

Optional: `PLATFORM_DB_DRIVE_CONTROL_HOST` / `_PORT` / `_DATABASE` for a control store on another server. Failed jobs
are retried with `app:drive:queue:retry-failed`, not `messenger:failed:retry`. After a later rotation of
`CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS`, run `app:drive:queue:resign` before the old secret leaves the list.

## 1.0.3

- fix(security): the Office converter (LibreOffice, `drive_render`) no longer runs as the worker's uid. Before, a
  converter exploit through a crafted upload could read the worker's `/proc/<pid>/environ` (database and storage
  credentials) and other jobs' working directories, and a child that called `setsid()` outlived `timeout -k`. The image
  now ships the runner `/usr/local/libexec/clouddrive/clouddrive-converter-run` (`docker/converter-runner`, C, file
  capabilities `cap_setuid,cap_setgid` permitted only, executable by `www-data` alone) and the user
  `clouddrive-converter` (uid / gid 10001, build args `CONVERTER_UID` / `CONVERTER_GID`; `www-data` joins its group):
  the runner switches to that one compiled-in identity, drops every capability, starts the converter in a session of
  its own with no_new_privs, the parent-death signal and only `PATH`, `HOME`, `TMPDIR`, `LANG`, kills every descendant
  as their child subreaper, and after each job `sweep` kills every process of the converter uid and checks that none is
  left; job directories are mode 2770 for the converter's group, and conversions of one container run one after another
  (`DriveConverterIsolationService`, `DriveConverterRun`, `DriveConverterIdentity`). New settings of
  `officeRenditions`: `isolation` (`auto` default, `converterUid`, `sameUid`) and `converterRunnerBinary`. Without the
  capabilities, `auto` runs the converter as the worker's uid inside the runner (own session, subreaper, clean
  environment, leftovers killed) and logs a warning once per process; then an exploit can still read the worker's
  environment. `DriveOfficeRenditionsService::createConvertProcess()` is deprecated (the render uses
  `DriveConverterIsolationService::runConverter()`).
  **Host step:** the `drive_render` worker's container keeps `SETUID` and `SETGID` in its capability bounding set and
  runs without no_new_privs. Docker's default set has them; a Kubernetes `securityContext` that drops ALL adds them back
  for that container (`capabilities: { drop: ["ALL"], add: ["SETUID", "SETGID"] }`, `allowPrivilegeEscalation`
  not `false`). Check with `clouddrive-converter-run probe` in the container (exit 0, `uid=10001 gid=10001`).
  A kernel of your own without the image: build the runner from `docker/converter-runner` the same way, or set
  `isolation` knowingly (docs/operations.md › Converter isolation). A host `commandPrefix` keeps working; with one the
  runner never switches the uid itself.
- fix(security): review of the converter isolation before release. The runner closes every descriptor it inherited
  from the worker before anything else (PHP opens files and sockets without close-on-exec: the converter held the
  worker's open database, cache and storage connections and the converter lock); the lock file is mode 0600, opened
  close-on-exec and refused when it is a link or belongs to another uid; the lock is taken BEFORE the job directory is
  opened to the converter group (before, a second conversion of the same container opened its directory while the
  first converter still ran), and under it a `sweep` ends what a dead worker's conversion left running and
  `DriveConverterIsolationService::closeStaleConverterJobDirectories()` removes or closes (0700) the job directories
  such a worker left, so the next converter never reads another job's document
  (`DriveConverterIsolationService::acquireConverterLockInDirectory()`); a rendition whose `out/` directory is a link or
  whose PDF has a second hard link is refused (`DriveOfficeRenditionsService::requirePdfOutput()`).
- fix(security): a job whose handler takes its worker down (out of memory, a segfault, a kill) no longer comes back
  every `redeliver_timeout` forever. The `drive-doctrine://` transports count every delivery of a queue row in its
  JSON headers (`X-Drive-Delivery-Count`, written in the fetch's transaction, before the handler runs;
  `DriveDoctrineConnection`, `DriveDoctrineTransport`, `DriveDeliveryCountStamp`); a row delivered more than
  `jobs.maxDeliveries` times (new setting of `CloudDrive.Server.settings`, default 5, 0 = off) moves to `drive_failed`
  with `SentToFailureTransportStamp` and an `ErrorDetailsStamp` (`DriveMessageDeliveryLimitExceededException`), so
  `messenger:failed:show` / `retry` work, and the issues log gets an error. No schema change: rows written before count
  from their first fetch by the new code. A host whose mounted `settings.php` lacks `jobs` gets the default 5.

## 1.0.2

- fix(working copies): the change feed of a working copy (I11) answered the id of the newest change event it read as
  `toCursor`, while its cursor is the space's `spaceSeq`. Event ids count over every space, so after the first
  acknowledged pull (I13) the stored cursor ran ahead of the space's sequence and the feed left out every later change
  of the space: a sandbox's `drive pull` answered `already up to date` and `drive get` `no drive file at this path` for
  every file a tool wrote into the own drive after that pull (a web download, a copy), until a new claim. `toCursor` is
  now the `spaceSeq`; an acknowledgement never stores a cursor beyond the space's sequence; a cursor stored that way by
  1.0.1 or older is repaired when the working copy is read (I1, I2, I3, I5, I11, I13) to the `spaceSeq` of the newest
  event of the space up to that id (`DriveWorkingCopiesService::repairCursorBeyondSpaceSequence()`,
  `DriveChangesService::findSpaceSeqOfCursor()`), and an `after` beyond the sequence is read the same way. No command
  and no schema change; the hosts need no update.
- fix(working copies): under a READ_ONLY credential the repair of such a cursor stays in the answer and writes nothing
  (a development workspace on production data never changes a working copy).

## 1.0.1

- docs: the change feed of a working copy (I11) leaves out the changes written with its own `workingCopyKey`; only the
  sandbox's runner writes with that key, every other writer (an upload, a copy, an import for the sandbox) passes none
  and marks the working copy for a pull (I15). The feed gives a file's `sha256` only once its version is released.
  Behaviour unchanged.

## 1.0.0

**BREAKING: major release 1.0.0.** Every environment variable of the service has a new name, and no setting is read
from the environment any more. Old names are not read beside the new ones: no alias, no fallback. Requires
`mgamadeus/ddd` 4.0 (its env renames apply to the service too: `PLATFORM_DB_DEFAULT_*`, `PLATFORM_STORAGE_CLOUDDRIVE_*`;
Core's CHANGELOG) and `mgamadeus/ddd-clouddrive` 1.0 (its entity classes; the hosts' side of the same keys is renamed
in that release). The service's own renames ship in `renames.json` (kind `envVar`).

- **Renamed env variables of the service:**

  | Old | New |
  |---|---|
  | `CLOUDDRIVE_SERVER_CREDENTIALS` | `CLOUDDRIVE_SERVER_API_KEYS` (the hashes of the hosts' `CLOUDDRIVE_SERVER_API_KEY`) |
  | `CLOUDDRIVE_SERVER_CONTEXT_KEYS` | `CLOUDDRIVE_CONTEXT_PUBLIC_KEYS` (the public halves of the hosts' `CLOUDDRIVE_CONTEXT_PRIVATE_KEY`) |
  | `CLOUDDRIVE_SERVER_TOKEN_SECRET` | `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` |
  | `CLOUDDRIVE_CLAMD_ADDRESS` | `CLOUDDRIVE_SERVER_CLAMD_URL` |
  | `CLOUDDRIVE_TRUSTED_PROXIES` | `CLOUDDRIVE_SERVER_TRUSTED_PROXIES` |

  Core's renames the service's deployment sets: `DB_DEFAULT_CONNECTION_{HOST,HOST_PORT,DB_NAME,USER,PASSWORD,
  DB_SERVER_VERSION}` → `PLATFORM_DB_DEFAULT_{HOST,PORT,DATABASE,USER,PASSWORD,SERVER_VERSION}`,
  `DB_DEFAULT_DIRECT_{HOST,PORT}` → `PLATFORM_DB_DEFAULT_DIRECT_{HOST,PORT}`,
  `OBJECT_STORAGE_CLOUDDRIVE_{ENDPOINT,REGION,BUCKET,ACCESS_KEY,SECRET_KEY}` →
  `PLATFORM_STORAGE_CLOUDDRIVE_{URL,REGION,BUCKET,ACCESS_KEY_ID,SECRET_ACCESS_KEY}`,
  `ISSUES_WORKSPACE` → `PLATFORM_LOGGING_WORKSPACE`. Unchanged: `APP_ENV`, `APP_DEBUG`, `APP_SECRET`, `APP_RELEASE`.
- **Settings only, the env reads are gone:** `CLOUDDRIVE_ASYNC_INGEST` (`CloudDrive.Server.settings.asyncIngest`,
  default `true`), `CLOUDDRIVE_ASYNC_TRANSFER` (`asyncTransfer`, default `false`), `CLOUDDRIVE_MALWARE_SCANNER`
  (`malwareScanner`, default `clamd`), `CLOUDDRIVE_ARCHIVE_MAX_FILES` / `CLOUDDRIVE_ARCHIVE_MAX_BYTES`
  (`archives.maxFiles` / `archives.maxTotalBytes`). Removed with them: `DriveArchiveSettings::MAX_FILES_ENV_NAME` /
  `::MAX_BYTES_ENV_NAME`. Core's settings the service used to take from env are settings too:
  `DB_DEFAULT_CONNECTION_DRIVER` (`Base.Database.scopes.DEFAULT.driver`, `pdo_pgsql` in the reference kernel's
  `app/config/app/Base/Database.php`), `DB_DEFAULT_DOCTRINE_PROXY_GENERATION_MODE`, `DATABASE_TABLE_PREFIX`,
  `LAZYLOAD_DEFAULT_REPO_TYPE`, `OBJECT_STORAGE_CLOUDDRIVE_{DRIVER,PATH_STYLE,PREFIX,HTTP_VERSION}`
  (`Common.ObjectStorage.stores.clouddrive.*`), `ISSUES_LOG_TARGET` / `ISSUES_SERVICE_NAME` (`Common.Issues.target` /
  `serviceName`: `stderr` / `clouddrive-server` in the reference kernel's new `app/config/app/Common/Issues.php`),
  `WORKERS_DEFINITION_FILE` (`Common.Workers.definitionFile`).
- **Changed (clamd):** the address is env only, `CLOUDDRIVE_SERVER_CLAMD_URL`
  (`ClamdDriveMalwareScannerService::ADDRESS_ENV_NAME`); the settings `clamd.address` and `clamd.addressEnv` are gone.
- **Changed (`CloudDriveServerEnvironment::DEFAULT_VALUES`):** only `APP_ENV`, `APP_DEBUG` and
  `PLATFORM_DB_DEFAULT_SERVER_VERSION` (`18.0`); the driver, proxy mode, table prefix and default repository type
  moved to the reference kernel's config.
- **Added (stages of the suites):** `app/config/app/@stages/test` (ingest and transfers in the request, scanner
  `none`, a filesystem store below the prefix `ws-a`, Doctrine proxies in memory) and `@stages/test-async-ingest` (the
  same with the ingest in a worker and the fail-closed scanner `clamd`), read with `APP_STAGE=test` by the package's
  suite and the client's integration suite. `.dockerignore` keeps both out of the image.

Upgrade (deployment steps):

1. **Rename the env variables and secrets** of every role (web, workers, the schema job) after both tables: the
   cluster's secrets and config maps, the secret manager entries, the local `app/.env.local`. The values stay; a new
   `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` value would invalidate the tokens in flight (rotate with the comma list as
   before).
2. **Move the settings into config:** a deployment that set `CLOUDDRIVE_ASYNC_INGEST`, `CLOUDDRIVE_ASYNC_TRANSFER`,
   `CLOUDDRIVE_MALWARE_SCANNER`, `CLOUDDRIVE_ARCHIVE_MAX_*`, `OBJECT_STORAGE_CLOUDDRIVE_{DRIVER,PATH_STYLE,PREFIX,
   HTTP_VERSION}`, `ISSUES_LOG_TARGET` or `ISSUES_SERVICE_NAME` mounts the matching config file
   (`app/config/app/CloudDrive/Server/settings.php`, `app/config/app/Common/ObjectStorage.php`,
   `app/config/app/Common/Issues.php`) or a stage file (`app/config/app/@stages/<APP_STAGE>/…`, merged key by key) and
   drops the env lines. A shared development bucket keeps its prefix this way
   (`Common.ObjectStorage.stores.clouddrive.prefix`).
3. **Redeploy the service and the hosts together:** a host on client 1.0 sends the same credential and the same key
   pair under new names; nothing in the protocol changed, so the order of the two rollouts does not matter once both
   have their env renamed. No schema change.
4. **Leave no renamed key empty:** an empty value counts as not set (`CLOUDDRIVE_SERVER_API_KEYS` empty = every call
   401, `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` empty = every token refused, `CLOUDDRIVE_SERVER_CLAMD_URL` empty = every
   scan FAILED, nothing released).

## 0.5.3

### Upgrade (host steps)

None: no schema change, no configuration change. **What hosts see:** a new or changed node name with a control,
text-direction or invisible character is refused with 400 `reasonCode` `NAME_UNSAFE_CHARACTERS` (in G6 `items`,
`skippedInside` and `skipped` as the skip's `reasonCode`). A host that shows the drive's 400 message to people shows
it with those characters written as `<U+202E>`. Names stored before keep working; a client below 0.15.8 sends such a
name and gets this 400 instead of a node (client 0.15.8 refuses it before the call, and before any consent card).

### Changes

- **Fixed: names with text-direction and invisible characters are refused (`NAME_UNSAFE_CHARACTERS`).** A name such
  as `Invoice<U+202E>fdp.exe` showed as `Invoiceexe.pdf` in every listing and on an owner's consent card. One rule now
  checks every new or changed name: folders (C8, the folders of C9 and of the folder paths of F5, F7, I10), renames
  (C10, also the I10 "both" resolution), new files (F5 incl. imports, I10), copies (F7, G6 and the nodes inside a
  copied folder, refused before the store copy and the quota) and C17. Refused besides the rules before (empty, `.`,
  `..`, `/`, 255 characters): C0 and C1 controls and DEL, U+200E, U+200F, U+061C, U+202A–U+202E, U+2066–U+2069,
  the line and paragraph separators U+2028 and U+2029, U+200B, U+2060, U+FEFF, U+180E, the tag characters
  U+E0000–U+E007F, a name of only the joiners U+200C / U+200D and blanks, and a name that is no valid UTF-8. The
  joiners inside a name are allowed (ZWNJ in Persian and Indic names, ZWJ in emoji sequences), the emoji variation
  selectors U+FE0E / U+FE0F as well (`DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN`, `DriveNode::JOINERS_ONLY_NAME_PATTERN`
  of the server's `DriveNode`, `findUnsafeNameCharactersReason()`, `escapeUnsafeNameCharacters()` with
  `DriveNode::ESCAPED_NAME_CHARACTERS_PATTERN`: the refused characters and the joiners,
  `DriveNodesService::requireNameWithoutUnsafeCharacters()`; `DriveReasonCodes::NAME_UNSAFE_CHARACTERS`,
  `DriveNodeBulkSkipWithCode::REASON_NAME_UNSAFE_CHARACTERS`, `DriveNodeCopyResult::REASON_NAME_UNSAFE_CHARACTERS`).
  The message names the characters as `<U+XXXX>` and never repeats them raw. **Stored names are left alone:** they
  list, download, move (C10 and G1 without a new name), restore from the trash (also as `name (2)`), transfer between
  spaces (H: `createFolder()` / `writeFile()` with `isNameCarriedOver`) and take new versions; renaming them to a clean
  name works. ZIP entries (E5, K18) write the refused characters as `_` and keep the joiners. `docs/api.md` 4.14, `docs/openapi.yaml` (error and
  skip codes).

## 0.5.2

### Upgrade (host steps)

None: no schema change, no configuration change. **What the first run does:** the first `app:drive:maintain` after the
update deletes every abandoned PENDING blob older than `unfinishedUploadExpiryHours` (24 h) across all spaces, object
and row, and gives its reserved bytes back to the space's quota (at most 500 per run; a larger backlog goes over the
next runs). `app:drive:maintain --dryRun` with the new image lists them first (`would sweep abandoned pending blob <id>
(<bytes> bytes) of space <id>` and a total line). No file loses content: a blob a file shows always has a version.

### Changes

- **Fixed: completed uploads whose file was never written are swept (abandoned PENDING blobs).** A completed upload
  (F5) or a server copy (F7, G6, K15, a space transfer) is PENDING until its file is written; a write answered with a
  conflict (a taken name, a newer version) or broken off left it PENDING without a version for good, with its object and
  its reserved quota bytes, because the blob sweep takes only unfinished, staged and failed blobs past their expiry and
  a completed upload has none (`F5`'s "a conflict leaves the blob for the sweep" never held). The same for an EXTERNAL
  blob copied by K15 whose file write never came. `app:drive:maintain` now removes a blob that is PENDING, used by no version and no
  working-copy entry, and untouched (`created`, `updated`, ingest marks) for `unfinishedUploadExpiryHours`
  (`DriveMaintenanceService::sweepAbandonedPendingBlobs()`, `DriveBlobsService::findAbandonedPendingBlobs()`,
  `buildAbandonedPendingCondition()`), at most 500 per run, with `--dryRun`. Each row is taken `FOR UPDATE SKIP LOCKED`
  and checked again under the lock (`DriveBlobsService::purgeBlob($driveBlob, $isSkippedWhenLocked)`): a write that
  holds the blob keeps it, a write after the sweep fails cleanly (F5 404 or 409 `BLOB_PURGED`; K11 now answers 409
  `BLOB_PURGED` instead of a blob row that is gone). Object, derived objects and attempt objects first, the row last.

## 0.5.1

### Upgrade (host steps)

1. **Index (additive):** `app:drive:schema:apply --dryRun`, then `app:drive:schema:apply`, with the new image (direct
   host, database owner). It creates the index `DriveBlobs (state, scanLimitBytes, id)` (`DriveBlobs_idx_sta_sca_id`);
   `php app/bin/console app:entity:show-sql DriveBlob` prints its DDL. The code does not need it: the image may run
   before the apply (the maintenance's pass over blobs without a scan record is only slower on a large table until
   then), so the order of apply and switch is free this time. No other table changes; no migration. The build blocks
   writes to `DriveBlobs` while it runs (a plain `CREATE INDEX`): on a large table at a quiet time, or built by hand
   with `CREATE INDEX CONCURRENTLY` first (`docs/operations.md` › Database "Index of 0.5.1").
2. Switch the deployments. Nothing else to do for hosts or clients; no API shape changes.

**Going back to 0.5.0** needs no schema step (0.5.0 ignores the index).

### Changes

- **Fixed: a move out of a system folder can no longer skip the scan decided at ingest (write skew).** The move read a
  blob as PENDING and put nothing back, while the worker, ingesting the blob for another file in `work/`, read the
  moved file as still in `work/`, released without the scan and checked again before the move committed: the moved file
  showed an unscanned blob until the next maintenance run. The move now locks every blob of the moved nodes without a
  scan record FOR UPDATE, also a PENDING one, in id order until it commits (`DriveNodesService::requeueUnscannedBlobsOfNodes()`),
  and the worker's check after a release without the scan takes the same row lock before it reads where the blob is
  shown (`DriveNodesService::requeueReleasedUnscannedBlobIfShownWhereContentIsScanned()`): either the move sees the
  release and puts the blob back, or the check waits for the move's commit and puts it back itself. The blob's existing
  `FOR UPDATE` pattern, no new lock kind.
- **Fixed: a restore from the trash runs through the scan decision of an ingest.** A file of `work/` restored to the
  root because its folder is in the trash kept `isSystem` and its unscanned blob; it now leaves the system folder like
  a move out (unmarked with its subtree, `expiresAt` cleared, what has no scan record scanned). A node restored where
  content is scanned (C13, G3) puts every blob of its subtree without a scan record into the scan (a blob of 0.4.0 the
  trash kept out of the maintenance's pass); a restore into `work/` changes nothing. A version restored from the trash
  (D7) is scanned when its blob has no scan record and a node shows it where scanning is required. Until the scan
  released it, such a file answers as scan pending. `docs/api.md` 4.13 "Restore".
- **Fixed: a restore and a move over a shared blob without a scan record no longer deadlock.** A restore (C13, G3) now
  locks in the order of a move: the node rows, then the blobs without a scan record in id order, then the child count
  and the space row (before, it took the space row first); a bulk restore writes the node rows of all its nodes before
  it locks their blobs in one pass. The worker's check after a release without the scan (also after D7) locks its blob
  together with the other blobs of the nodes showing it in id order instead of its own first. A bulk move (G1) still
  moves node by node (`docs/api.md` 4.13 "Restore").
- **Added: the index `DriveBlobs (state, scanLimitBytes, id)`** for the maintenance's pass over RELEASED blobs without
  a scan record (`DriveMaintenanceService::scanReleasedBlobsWithoutScanRecord()`, 200 per run, compare and set from
  RELEASED), declared on the server's `DriveBlob` with `#[DatabaseIndex]`. A composite index: the framework declares
  no partial index on both MariaDB and PostgreSQL. Host step above.
- **Fixed: the dry run of `app:drive:schema:apply` reports the lock timeout of the withdrawn-column drop.** Inside the
  dry run's transaction the failed `ALTER TABLE` aborted the transaction, and the statement that set `lock_timeout`
  back then failed with "current transaction is aborted", which replaced the cause. The drop now runs behind a savepoint
  (`DriveSchemaApply::WITHDRAWN_COLUMN_DROP_SAVEPOINT`); a failure rolls back to it and the drop's own error is reported.

## 0.5.0

- **Image lock:** renewed for this release: mgamadeus/ddd 3.59.0 and mgamadeus/ddd-clouddrive 0.11.4 (the shared classes this service uses).

### Upgrade order (binding)

1. **Every host on client `mgamadeus/ddd-clouddrive` 0.15.0 or later first.** With an older client a manager's search
   and the agent's `findFiles` show `work/` scratch and `.agent/` material (the searches now show system nodes to a
   MANAGE caller that sends no `includeSystem`). The host's client is another deployment, so this package's
   `composer.json` cannot declare it (its own `require` of the client is for the shared classes only).
2. **Rename a person's root folder named `work` or `.agent`** before the update: the first `app:drive:maintain` of
   0.5.0 marks it as a system folder (hidden) and trashes its files past the folder's `expiryDays` (`work`: 7 days).
   `app:drive:maintain --dryRun` with the new image lists what it would mark (`would mark … node(s) in the system
   folder …`).
3. **No schema change.** The tables are those of 0.4.0: the new image may run before `app:drive:schema:apply` and
   on a database of 0.4.0 without errors. Run the apply as with every release (it finds nothing to do); on a
   development database of an unreleased 0.5.0 build it drops the column `DriveBlobs.isScanSkipped` those builds
   created (`DriveSchemaApply::WITHDRAWN_DEVELOPMENT_COLUMNS`, no `--allowDestructive`): only where
   `information_schema.columns` lists it, so a released database sees no `ALTER TABLE` and no lock of `DriveBlobs`;
   where it exists the drop waits at most 5 s for the table's lock (`WITHDRAWN_COLUMN_DROP_LOCK_TIMEOUT`) and the job
   fails instead of stalling the requests on the table (run it again).
4. Then switch the deployments (web, workers, maintenance loop). The first maintenance runs put RELEASED blobs without
   a scan record that a person can read (0.4.0 leftovers) back into the scan, up to 200 per run as bulk ingests: such
   files answer as scan pending until a worker scanned them (`docs/operations.md` › Rollout).

**Going back to 0.4.0** needs no schema step; while 0.4.0 runs it reuses unscanned `work/` blobs again and a move out
of a system folder neither unmarks nor scans.

### Breaking changes

- **C3 and C4 answer system nodes to a MANAGE caller that sends no `includeSystem`** (before: never). A client below
  0.15.0 does not send it (step 1 above).
- **`app:drive:maintain` marks root folders of a `systemFolders` name as system folders** with everything below them,
  including folders people made (step 2 above).
- **A move out of a system folder unmarks the node** (shown, never expired) and puts its never-scanned content back
  into the scan: the file has no content until the scan released it, also for other files that share the same blob.
- **`systemFolders` entries take `scan`;** a host that mounts its own `settings.php` adds `.agent` itself (otherwise
  `.agent` is an ordinary folder) and states `scan` per folder (missing: not scanned, except `.agent`).

### Changes

- **Fixed: the lost-ingest pass sends again where the cache refuses every lock.** `app:drive:maintain` took a refused
  dispatch lock for "already queued", so with APCu loaded but switched off for the CLI (`apc.enable_cli=0`, PHP's
  default outside this image) or full, no lost or rescan ingest was ever sent and the blob stayed PENDING. A refused
  lock now counts as held only when the cache takes a fresh probe lock; otherwise the version is dispatched (a second
  ingest is harmless).
- **Added: `includeSystem` on the searches C3 and C4**, by the rule of the lists: true shows system nodes (`work/`,
  `.agent/`), false hides them for every caller, not given shows them only where the caller has MANAGE (C4 per
  searched space, one rights query: `DriveSearchService::findSpaceIdsShowingSystemNodes()`,
  `DriveNodesService::findNodesOfSpacesByListQuery()`'s `$includeSystemOfSpaceIds`). Declared on the server's DTOs
  (`DriveIncludeSystemDtoTrait`, new `DriveListCrossSpaceSearchGetRequestDto` for C4) until the server requires a
  client that carries it. **Behaviour change:** before, C3 and C4 never answered system nodes; a caller with MANAGE
  that sends no `includeSystem` now gets them. Client 0.15.0 sends it explicitly (agent `findFiles`, the screen's
  search). `docs/api.md` › C3, C4, 4.13; `docs/openapi.yaml`.
- **Fixed: each system folder expires by its own `expiryDays`.** `DriveMaintenanceService::expireSystemFolderFiles()`
  used the `expiryDays` of the last configured folder for every system file; it now trashes the files below each root
  system folder by that folder's days, and `null` means no expiry. A system file outside a configured root folder
  (a folder removed from `systemFolders`, a file moved out) is no longer expired.
- **Added: the system folder `.agent`** (`systemFolders`: `'.agent' => ['expiryDays' => null]`): a hidden place for
  agent material the owner need not see (saved web pages). A leading dot is a valid name (name rules, path parsing).
  Its files **are scanned** (foreign web downloads). A host that mounts its own `settings.php` adds the entry itself.
- **Added: repair of unmarked system folders.** `app:drive:maintain` first marks a root folder of a `systemFolders`
  name that lacks `isSystem` and everything below it (`markUnmarkedSystemFolderNodes()`; folders made before the name
  was configured, by a 0.9 drive, or moved in; never in `externalDrive` spaces; only ever sets the mark; idempotent;
  `--dryRun` lists it). A person's root folder named `work` or `.agent` thereby becomes hidden and its files past the
  folder's expiry go to the trash in that run: rename such a folder before the update.
- **Added: a move into a system folder marks the node** and its subtree (`DriveNodesService::isSystemLocation()`,
  `markSubtreeAsSystem()`), also a folder moved or renamed to the root under a system folder name.
- **Added: `scan` per system folder** (`systemFolders.<name>.scan`, `DriveSystemFolderSettings::$scan`, L2
  `systemFolders[].scan`): every ingest call site decides by the root system folder's own option
  (`DriveNodesService::isContentScannedAt()`) instead of "not scanned in any system folder". Defaults: `work` false
  (as before), `.agent` true. A configuration without `scan` keeps no scan, except `.agent`
  (`DriveSystemFolderSettings::DEFAULT_SCANNED_FOLDER_NAMES`; `DriveSystemFolderSettingsList::fromSystemFoldersConfig()`).
- **Fixed: only a blob whose scan is recorded is reused by its SHA-256.** The record is `scanLimitBytes`, the limit of
  the scanner that checked the blob, which every scanned release stores (clamd always reports its limit) and a release
  without a scan (`work/`) leaves null. `findReleasedBlobBySha256()` answers only blobs with it
  (`DriveBlobsService::buildRecordedScanCondition()`: F1 dedup, ingest dedup, G6 copies), so a copy out of `work/` or
  an equal upload elsewhere is scanned instead of sharing an unscanned blob. This also holds for blobs of 0.4.0 and
  older: an unscanned `work/` blob of those versions has no record either and is no longer reused. Blobs that prove
  no scan for another reason (ingested before the limit was stored, or by a host scanner that reports no limit) are
  not reused either: a scanner reports its limit in `DriveScanResult::$scanLimitBytes` or through
  `DriveSizeLimitedMalwareScanner`. With the scanner `none` (development only) every released blob is reused, as a
  fresh write is released unchecked as well. No new column.
- **Added: content of a third party is scanned in every folder.** A version with `isContentUntrusted` (F5's
  `fileWrite.isContentUntrusted`, which the client's browser file sink sends with every web download; every file of a
  shared space) goes through the malware scan also in a system folder whose `scan` is off, below a folder removed from
  `systemFolders`, and whatever folder a client with stale settings chose (`DriveVersionsService::isScanRequiredForVersion()`,
  applied in `ingestAndReleaseVersion()`, so also by the maintenance's ingests and the worker). The owner's own scratch
  in `work/` stays unscanned.
- **Changed: a move out of a system folder unmarks** the node and its subtree and clears their `expiresAt`
  (`DriveNodesService::unmarkSubtreeLeavingSystemFolder()`): shown in lists, never expired. Every blob of their versions
  without a scan record (`scanLimitBytes` null: released unscanned, also by 0.4.0 and older) goes back to PENDING and
  into the ingest with the scan like a fresh upload (`requeueUnscannedBlobsOfNodes()`); until the scan releases it the
  file is served like any file whose scan is pending. A move from a folder without `scan` into one with it (`work`
  renamed to `.agent`) scans the same way (`findSubtreeNodeIds()`). Before, a move out kept the mark and the file
  stayed hidden and expiring.
- **A move is one transaction.** `moveNode()` writes the node, the system mark of its subtree, the expiry clock, the
  blobs put back into the scan, the child counts and the change event in one transaction (a savepoint inside the
  request's; `writeMovedNode()`). The ingest of those blobs is sent after the commit (`DriveAfterCommitService`); a
  failed send is logged and never answers 500 for a saved move: the blob stays PENDING and the maintenance's
  lost-ingest pass (`reingestStaleVersions()`, after `staleIngestMinutes`) sends it again.
- **Fixed: a move into a system folder with an expiry restarts the expiry clock.** The folder expires a file by its
  last change (`COALESCE(updated, created)`), so an old file moved into `work/` went to the trash in the next run. A
  node that enters such a folder, from outside or from another system folder (`.agent/` → `work/`), gets `updated` =
  the time of the move for itself and everything below it (`DriveNodesService::restartSystemFolderExpiryOfSubtree()`);
  a move inside the same system folder keeps the clock. `updated` of those nodes thus shows the move.
- **Fixed: the scan is decided when the ingest runs.** A file written into `work/` with the asynchronous ingest and
  moved out before the worker ran was released unscanned (the move found the blob PENDING and put nothing back, the
  worker used the write's "no scan"). `DriveVersionsService::ingestAndReleaseVersion()` now scans when the write asked
  for it, when the version is untrusted, or when any node that shows the blob through a version not in the trash lies
  where scanning is required at that moment (`DriveNodesService::findNodeIdsShowingBlobWhereContentIsScanned()`,
  `isBlobShownWhereContentIsScanned()`); this also scans a blob of 0.4.0 that `work/` shares with an ordinary folder.
  A release without the scan that a move out overtook while it ran is put back into the scan right after it.
- **Added: the maintenance scans the 0.4.0 leftovers.** `app:drive:maintain` puts RELEASED blobs without a scan record
  that a live node shows outside a system folder without `scan` back to PENDING and sends their ingest with the scan
  as bulk ingests (`DriveMaintenanceService::scanReleasedBlobsWithoutScanRecord()`, at most
  `MAX_UNRECORDED_BLOB_SCANS_PER_RUN` = 200 per run, oldest first, compare and set; `--dryRun` lists them; idempotent:
  the scan records the limit). Skipped with the scanner `none` and with a scanner that announces no limit
  (`DriveSizeLimitedMalwareScanner`): with such a host scanner the leftovers stay readable unscanned
  (`docs/operations.md` › Rollout "Before 0.5.0", host step). The pass is also the backstop of the races the ingest
  cannot see (`docs/api.md` 4.13 "Scan").
- **Changed: a system node below a folder removed from `systemFolders` is scanned** (`isContentScannedAt()`; before:
  not scanned). The safer default: nothing configures that folder's `scan` any more.
- **Fixed: a copy keeps the third-party mark of its source.** F7 and the node copy G6 carry the source version's
  `isContentUntrusted` onto the copy when the caller does not send it (OR-ed in): a copy of a web download into
  `work/` is scanned there.
- **Fixed: the schema apply locks `DriveBlobs` only where the withdrawn column exists** (`information_schema.columns`
  first, `DriveSchemaApply::buildWithdrawnColumnDropStatements(Connection)`), and that drop runs under a 5 s
  `lock_timeout` (`executeWithdrawnColumnDrop()`, `WITHDRAWN_COLUMN_DROP_LOCK_TIMEOUT`). Before, `DROP COLUMN IF EXISTS`
  took the table's ACCESS EXCLUSIVE lock on every apply and waited behind every open transaction on it.
- A move out of a system folder finds the blobs to scan again by `DriveBlobsService::buildRecordedScanCondition()`
  (with the scanner `none` nothing is put back). With `asyncIngest` off their ingest runs synchronously after the
  commit, inside the move's request (unchanged; `docs/api.md` 4.13 "Move out").
- `DriveSystemFolderSettingsList::fromConfig()`, `getNames()`, `findByName()`; L2 builds its `systemFolders` from it.

## 0.4.0

- **Added: file origins on list items, and an `origin` filter.** Every file item (C1 with and without `recursive`,
  C3, C4, C5, C7's `item`) carries `origin` — the node's `DriveNode::ORIGIN_*` (UPLOAD, AGENT, COPY, IMPORT,
  MIGRATED), set by its first write, never changed by later versions — and `currentVersionOrigin`, the origin of the
  version it shows; folders, links and connected-drive files carry null. C20 entries of trashed files carry both too
  (`Entities\Server\Trash\DriveTrashEntry`). C1 and C3 take `origin` (one value or a comma list, case ignored; 400 on
  an unknown value), matched against the node's origin: a recursive list then holds files only, a folder listing keeps
  its folders; order, paging and `query` as without it, and like every filter the list carries no
  `approximateTotalCount`. Declared on the server's `DriveNodeListItem` / `DriveNodeListQuery` until the server
  requires a client that carries them. L2 `originFilterEnabled`. No schema change (the columns exist).
  `docs/api.md` › 4.8, 4.11; `docs/openapi.yaml`.
- **Added: emptying the trash without MANAGE.** A scope grant takes `canEmptyTrash: true` beside WRITE
  (`DriveScopeGrant::$canEmptyTrash`, read by `DriveContextVerifier`; not a bool → 401 `CONTEXT_INVALID`). It gives
  the new right EMPTY_TRASH (`DriveCallClaims::RIGHT_EMPTY_TRASH`, `DBDriveSpace::RIGHT_EMPTY_TRASH`): G5 empties the
  trash, G4 and D9 purge trashed nodes and versions, whoever trashed them; C20 answers it as `canEmpty` / `canPurge`,
  B2 / B4 as the space item's `canEmptyTrash` (`Entities\Server\Spaces\DriveSpaceListItem`). MANAGE implies it; it
  opens nothing else of MANAGE (B3 settings, `includeSystem`'s default; limits and releases stay SYSTEM); its
  audience rule is WRITE's. Without the flag nothing changes: emptying stays MANAGE. A client before it sends no key.
  L2 `emptyTrashGrantEnabled`. `docs/api.md` › 1.3, 4.12.
- **Fixed: copies were written as UPLOAD.** G6 node copies now have the origin COPY, F7 server copies COPY unless the
  caller names another origin; `DriveVersionsService::writeFileContent()` passes its `$origin` on (it was ignored).
- **Changed: a caller's origin is checked.** F5 / F7 `fileWrite.origin` and I10 `origin` must be one of UPLOAD, AGENT,
  COPY, IMPORT, MIGRATED (`DriveFileWriteFields::requireKnownOrigin()`); any other value answers 400 (it was stored
  as sent, up to the 32 characters of the column).
- **Added:** a file card (`POST /cards`, `DriveServerFileCard`) names the folder it sits in (`parentNodeId`) and a picture's AI mark (`aiImageKind`).
- **Added: picture facts.** The ingest measures a blob it releases once, beside its content type: for a raster picture
  (JPEG, PNG, GIF, WebP, HEIC by its magic bytes) `imageWidth` / `imageHeight` of the first frame (a ping of Core's
  pinned `RasterImageDecoder`, header only, as stored) and, up to 25 MB, `aiImageKind` — the AI mark of its XMP
  (`GENERATED` / `EDITED`, Core's `AIImageDigitalSourceType`); null for other files, a header the decoder refuses, and
  a picture without a mark (`DriveBlobsService::measurePictureOfFile()`, `PICTURE_AI_MARK_MAX_BYTES`). With a streaming
  scanner a picture up to 25 MB is read once more from the store, a larger one measured from its first 64 KiB. The node
  carries the facts of its newest version like `sizeBytes` / `contentType` / `sha256` (write head, release, version
  restore D2; copies F7 / G6 carry them with the blob); C1 / C3 / C7 list items carry `aiImageKind`. A host's file
  source reads them (client `CloudDriveFileSourceService`: `FileFacts::$width`, `$height`, `$aiImageKind`), so Core's
  pixel cap refuses a huge picture before its bytes are read and a Files screen shows the AI mark. Blobs and nodes
  written before stay null (no backfill). `docs/api.md` › 3.1, 4.10; `docs/openapi.yaml` (`DriveNode`, `DriveBlob`,
  `DriveNodeListItem`). Needs `mgamadeus/ddd` `^3.58.0`.
- **Upgrade (additive DDL): run `app:drive:schema:apply --dryRun` with the new image, then `app:drive:schema:apply`,
  before the deployments switch.** It adds six nullable columns without an index: `DriveBlobs.imageWidth`,
  `imageHeight`, `aiImageKind` and `DriveNodes.imageWidth`, `imageHeight`, `aiImageKind`. Until the apply every ingest
  and every write of a node fails (the columns are written with the content type). Nothing else changes on deploy: no new environment
  variable, configuration file, worker or transport; the image's lock carries Core 3.58.1. Back to 0.3.2: switch the
  deployments back and leave the columns (the older code ignores them); never the older image's schema apply. Hosts see
  `parentNodeId`, `aiImageKind`, the origins and `canEmptyTrash` from `mgamadeus/ddd-clouddrive` 0.13.0 on; an older
  client keeps working and ignores them.

## 0.3.2

- **Added:** K5 (`POST /system/spaces/query`) takes `scopeKeys` (B4 answers 400 for it: a USER answer never tells scope keys): the spaces that carry one of these scope keys (≤ 5000; a whole key, no `:*` prefix; case and accents ignored as on every text column), so a host whose own anchor row is gone still finds the space of a scope (`agentDrive:location:42`) and erases it (K8). No schema change.

## 0.3.1

- **Fixed: a commit (I10) failed as a whole (500) when one entry's content never arrived.** The per-entry error was
  caught, but the completion ran in a nested DBAL transaction without savepoints, so its rollback marked the request's
  transaction rollback-only and the final commit failed. `DriveTransactionsService::runInTransaction()` now sets a
  savepoint of its own inside an open transaction (`runInSavepoint()`, `SAVEPOINT_NAME_PREFIX`): a failed work rolls
  back to it and the other entries are committed. The same holds for every other caller (completion, purge, reuse of
  a released blob, maintenance).
- **Fixed: the byte routes F4, I16 and I17 read their body as JSON** when the client sent no
  `application/octet-stream`: a file whose content is a JSON object could set `partNumber` (and `driveBlobId`, which
  the token check then refused with 403). `DriveUploadPartBytesRequestDto` carries `#[RawRequestBody]`, I16 and I17
  take the new `DriveStagedBlobBytesRequestDto` (`#[RawRequestBody]`); the body is the file's bytes whatever
  `Content-Type` arrives. I18 and I19 keep `DriveStagedBlobRequestDto`. Needs `mgamadeus/ddd` `^3.54.0`.
- **Docs:** operations › Upgrade names both indexes 0.3.0 creates on `DriveFileVersions` and how to go back to an older
  image (never the older image's schema apply on a newer schema).

## 0.3.0

- **Trash over every space (C20 `GET /trash`):** one list of what every readable space (or those of `spaceIds`) holds
  in its trash on its own — files, folders and older versions — most recently trashed first, keyset pages (`k:` cursor
  over trashed at, kind, id: stable while the trash changes; `nextCursor` only when a next entry exists; any other
  cursor 400 `INVALID_CURSOR`), the `driveSpaceId` filter, and per space its count, the caller's WRITE / MANAGE right
  and the trash retention (`DriveTrashAcrossSpacesService`; one query over both tables, limited to the spaces the
  space rights let the caller read, `spaceIds` inside the rights query; a partner only its spaces; more than 500
  readable spaces: `isCut`, the first 500 by id). L2 `trashAcrossSpacesEnabled`: clients ask space by space without
  it. No schema change.
- **Versions in the trash on their own:** D6 `POST /nodes/{id}/versions/{versionId}/trash` puts an older version of a
  live file in the trash (write right, the right that trashes the file; never the current nor the newest version:
  400 `VERSION_IS_CURRENT` / `VERSION_IS_LATEST`, nor one newer than the shown version, still to be released:
  `VERSION_IS_PENDING`; compare and set on the row, a refused write names the reason from the file as it is then); a
  version in the trash never becomes the shown one on its release (also after a rescan); D7 `…/trash/restore` puts it back into
  the history under its number, never as the current version; D8 `GET /spaces/{id}/trash/versions` lists them (file
  name and path, `trashedByPrincipalKey`, `purgeAfter`; no empty last page); D9 `POST /spaces/{id}/versions/purge`
  deletes them for good (manage right, like G4; the blobs are swept at once; only while still in the trash, so a
  version restored meanwhile stays: `DriveMaintenanceService::purgeVersion(…, $onlyIfTrashed)` and
  `purgeTrashedVersion()` now answer whether they deleted). G5 (empty the trash) takes them too (`versionCount`), the
  maintenance purges them after the space's `trashRetentionDays`; the version retention (`keptVersions`,
  `versionRetentionDays`) leaves them to the trash. The history (D1) leaves them out and names per version
  `isTrashable` / `trashRefusalCode`; content (E1–E3) and D2 refuse a trashed version. The quota counts them as trash
  until they are purged. Change events `VERSION_TRASHED`, `VERSION_RESTORED`, `VERSION_PURGED` (activity and feed;
  `driveFileVersionId`). Needs `mgamadeus/ddd-clouddrive` with `DriveFileVersion::$trashedAt` /
  `$trashedByPrincipalKey` (`^0.11.3`). **Upgrade (additive DDL): run `app:drive:schema:apply --dryRun` with the new image, then
  `app:drive:schema:apply`, before its deployments switch** (two nullable columns and the index
  `(driveSpaceId, trashedAt)` on `DriveFileVersions`).

## 0.2.1

- **Fixed:** `.md`, `.txt` and other text files whose sniffed content type is a code type (`text/html`,
  `text/x-shellscript`, `text/x-c`, `application/json` …) were listed and filtered as CODE. Between the two textual
  families TEXT and CODE the extension now decides: a content type of TEXT or CODE (exact or by prefix) with an
  extension of TEXT or CODE gives the extension's family (`DriveFileFamily::TEXTUAL_FAMILIES`). The same in
  `findFamily()` (list items' `family`) and in the SQL condition of the `families` filter, the C19 counts and the
  `kind` order. Everything else unchanged (`notes.md` as `application/pdf` stays PDF, `.json` as `text/plain` stays
  CODE, no extension: the type decides). The family is derived at read time, so a rename (`x.html` → `x.txt`) changes
  it; no DDL, no data change.

## 0.2.0

- **Lists (C1, C3):** `orderBy` also `updated`, `kind`, `extension`, `status`, `uploader` (with the client's
  `uploaderOrder`); `name` sorts naturally, case and accents ignored (ICU collation `drive_natural`); folders first, the
  id last, so offset pages never repeat or skip; the plain listing's keyset cursor carries the id. `families` (several,
  CODE split from TEXT, AUDIO, OTHER; `family` stays), `updatedFrom` / `updatedTo`, `uploadedBy`; the SQL family filter
  follows `DriveFileFamily::findFamily()` (json, xml, yaml are CODE now, no longer TEXT; the search kind `TEXT` takes TEXT
  and CODE). New C19 `GET /spaces/{id}/familyCounts` (files per family under the other filters, for a type filter). New C18
  `GET /spaces/{id}/uploaders`. Index `DriveNodes (driveSpaceId, createdByPrincipalKey)`; collation and index by
  `app:drive:schema:apply` (additive). **Upgrade: run `app:drive:schema:apply` with the new image before its
  deployments switch** (`--dryRun` first; `docs/operations.md` › Rollout / Upgrade); without the collation every list
  answers 500.
- **ZIP downloads:** E5 `POST /spaces/{id}/archives`, E6 `POST /archives/{id}/deliveries`, E7
  `GET /drive-content/archives?token=`, K18 `POST /system/spaces/{id}/archives` (SYSTEM, a connected drive's blobs with
  the host's paths). Folders with their subtree, released files only (the rest listed in `_not-included.txt`),
  collisions as `name (2).ext`, Unicode names in NFC, streamed from the store without a local copy, stored with an
  exact `Content-Length`. Limits `archives` (env `CLOUDDRIVE_ARCHIVE_MAX_FILES`, `CLOUDDRIVE_ARCHIVE_MAX_BYTES`); new
  table `DriveArchives`, expired rows deleted by `app:drive:maintain`. Requires `maennchen/zipstream-php` ^3.1 and
  `guzzlehttp/psr7` ^2.6.
- **Copy (G6):** `POST /spaces/{id}/nodes/copy` (`DriveNodeCopiesService`): files and folders (with their subtree) into
  a folder of the same or another space; read right on the source, write right on the target; only released files,
  the rest left out with a reason code; one result per node asked for (`DriveNodeCopyResult`), what was left out inside
  copied folders; a taken name gets the host's copy name (`%name% (copy)`, `%name% (copy 2)`). In the same space the
  copy shares the released blob (no store copy, no scan, no quota); into another space a store copy within the target's
  quota, scanned there. No DDL. The family counts answer their totals beside `items` only (the set no longer carries
  `fileCount` / `folderCount`). 96 routes.
- **Lists (C1, C19): `recursive` with `folderNodeId` is the folder's subtree** (every node below it, the folder itself
  not listed), as C18 already did; without `folderNodeId` still the whole space. Before, `folderNodeId` was ignored
  with `recursive` (whole space). A recursive subtree has no approximate total (`approximateTotalCount` null). No DDL.
- **System nodes (C1, C2, C18, C19, E5):** `includeSystem=false` hides system nodes (`work/`) for every caller, also
  with MANAGE and in recursive lists and subtrees; not given, a caller with MANAGE still sees them, others do not
  (`DriveServiceController::resolveIncludeSystem()`). Before, MANAGE always showed them. No DDL.
- **Bulk skips with a code (G1–G6, K7, transfers and their preview):** every `skipped` entry carries `reasonCode` beside
  `reason`: `NOT_FOUND`, `TRASHED`, `NOT_TRASHED`, `TRASHED_WITH_FOLDER`, `INTO_ITSELF`, `NAME_TAKEN`, `ROOT_FOLDER`,
  `LOCKED`, `HOLDS_LIVE_NODE`, `NOT_RELEASED`, `BLOCKED`, `CONTENT_MISSING`, `QUOTA_EXCEEDED`, `TOO_LARGE`,
  `TYPE_POLICY`, `TOO_MANY`, `INVALID` (`DriveNodeBulkSkipWithCode`; the copy codes of G6 are the same). A transfer
  result stored before keeps its skips with `INVALID`. No DDL.
- **Fix (G6, transfers):** a file whose content was never released because the scan found malware or the type rules
  refused it (`currentVersionId` empty, the latest version BLOCKED) is skipped as `BLOCKED`, no longer `NOT_RELEASED`;
  `NOT_RELEASED` stays for an upload or a scan still running.
- **API:** 96 routes (C18, C19, E5–E7, G6, K18 added).

## 0.1.1

- **`app:drive:reconcile` shows its progress:** a line every 100 blobs and every 30 s with the blobs checked of the
  total, the findings so far and, with `--verifyContent`, the bytes read and the rate (`DriveReconcileReport`;
  `DriveReconcileService::reconcileBlobObjects()` takes an optional output). A long `--verifyContent` run no longer
  stays silent until its end.
- **`app:drive:import-objects` looks up derived objects in the source first** (rendition, its failure marker, the
  sanitised SVG copy): an object the source lacks costs one HEAD and the drive's store is not asked; one present in
  both is counted as already present (`presentDerivedObjects`). A store error on a derived object is counted on its
  own (`failedDerivedObjects`, exit 1) and no longer counts its blob as failed.
- **`app:drive:import-objects` summary counts blobs and objects apart:** `N blobs checked: <copied>, <present>,
  <skipped>, <missing>, <mismatched>, <failed>; M objects copied (K derived), …` instead of one mixed total
  (`DriveObjectImportReport::copiedDerivedObjects`, `countCopiedBlobObjects()`). A script that parsed the old summary
  line adapts to the new form.
- **Floors `mgamadeus/ddd` 3.53.2 and `mgamadeus/ddd-clouddrive` 0.10.2.** For operators of the image: no more
  HTMLPurifier "not writable" warning on every sanitising call (its cache now lies in a writable directory, not below
  the read-only `vendor/`), and no more `scandir()` warnings from `app:drive:schema:apply` and other commands (Core
  skips the missing `app/src/Domain`). A host's feed worker halted by `CURSOR_FROM_OTHER_EPOCH` stays up until the
  cursor reset instead of restarting in a loop.

## 0.1.0

First release: the drive as its own service, for hosts on `mgamadeus/ddd-clouddrive` 0.10. Needs `mgamadeus/ddd`
3.53, `mgamadeus/ddd-clouddrive` 0.10.1, PHP 8.3, PostgreSQL 15 or later built with ICU (`NULLS NOT DISTINCT`, the ICU
collation `ddd_ci_ai`), an S3-compatible bucket and clamd. The feed epoch reads `pg_control_system()`,
`pg_current_wal_insert_lsn()` and `pg_walfile_name()` on the primary (PUBLIC may execute them in a stock PostgreSQL;
where revoked, the feed fails with an error naming the `GRANT EXECUTE` it needs).

- **API** (`docs/api.md`, `docs/openapi.yaml`): 89 routes in 12 groups — contexts, spaces, nodes/lists/search,
  versions, content, uploads, bulk, two-step transfers, working copies, the change feed, the SYSTEM API, status,
  settings, probes and metrics. Unknown routes and wrong methods answer 404 / 405 JSON.
- **Content that cannot be read:** a released file whose object is missing from the store (after a restore, or while
  `app:drive:import-objects` has not reached it) answers 404 `CONTENT_OBJECT_MISSING` on D4, F7 and K15; F7 and K15
  look at the source object before they reserve quota or write a blob row. D4 refuses a version above `maxBytes` with
  404 `CONTENT_TOO_LARGE` naming its size. Both carry `reasonCode` (`DriveServiceNotFoundException`).
- **Import origin:** `importSourceName` and `importProvider` of a write (F5, F7) are the host's names, checked by their
  form only (`DriveFileVersion::IMPORT_NAME_PATTERN` of `mgamadeus/ddd-clouddrive` 0.10.1, this package's floor): an
  import from any file source or connection provider of the host is accepted.
- **Access:** service credentials NORMAL / READ_ONLY (`CLOUDDRIVE_SERVER_CREDENTIALS`, SHA-256 hashes; READ_ONLY
  writes nothing), EdDSA call contexts with `kid`, `cb` and registration from 6 KiB (A1), modes USER and SYSTEM.
- **Bytes through the host:** byte routes `/drive-content/*` are internal (`DriveByteRoute`): the host's credential
  plus the token of the purpose (delivery 60 s, then 403 `TOKEN_EXPIRED`; upload; working copy bound to one blob);
  every token is bound to the issuing host. No ingress, no public link, no redirect, no CORS. Byte answers carry
  `Referrer-Policy`, `X-Content-Type-Options`, refusals `Cache-Control: no-store`.
- **Semantics:** one transaction per change; operation keys (lease 5 min with lease token, kept 7 days, results as
  ids, replays rebuild the answer); gapless `spaceSeq` per space and the global feed cursor `(txid, id)` with an
  `epoch` `<system identifier>.<timeline>.<restore generation>` (409 `CURSOR_FROM_OTHER_EPOCH`; the WAL timeline makes a
  failover or point-in-time recovery start the hosts' feeds over, `app:drive:feed:new-epoch` a restore in place); the feed event
  `SPACE_ERASED` (K8); writes into a trashed or transfer-held folder answer 409 `FOLDER_TRASHED` /
  `NODE_LOCKED_BY_TRANSFER`, a completion whose known blob was purged meanwhile 409 `BLOB_PURGED`; store deletes run
  after the outermost commit.
- **Uploads by attempt:** every single PUT writes an object of its own and becomes the content by a compare and set
  while the blob is UPLOADING (else 409 `UPLOAD_COMPLETED`); `app:drive:maintain` sweeps orphaned attempt objects.
- **Activity:** accesses (`VIEWED`, `DOWNLOADED` with `clientIp`), host events and the context of changes are
  recorded; a failed write fails the call.
- **Jobs:** Messenger on the Doctrine transport in the service's database without NOTIFY (`drive_ingest`,
  `drive_ingest_bulk`, `drive_render`, `drive_transfer`, failures in `drive_failed`); the worker list
  `config/system/workers.yaml`; clamd with retry and signature age; own SVG sanitiser; Office → PDF with LibreOffice.
- **Image** `ghcr.io/ddd-framework/ddd-clouddrive-server:<version>`: reference kernel `app/`, nginx and php-fpm as
  separate foreground roles (or `web` for a local run), Imagick, LibreOffice; installs the committed `composer.lock`
  (stage `lock-file` resolves it on the image's PHP); the build checks the probes through nginx and FPM;
  `display_errors` off, logs to stderr; graceful stop (`STOPSIGNAL SIGQUIT`, 120 s drain).
- **Operations** (`docs/operations.md`): `/healthz`, `/readyz`; `GET /metrics` (Prometheus: queues, scanner, stale
  transfers); `X-App-Release` on every answer (`APP_RELEASE`); `CLOUDDRIVE_SERVER_TOKEN_SECRET` as a comma list for
  rotation; trusted proxies; log redaction of tokens; runs through PgBouncer in transaction mode; store prefix for a
  shared bucket.
- **Commands:** `app:drive:schema:apply` (extensions `pg_trgm` and `unaccent` as database owner, collation, functions,
  tables, Messenger table; `--dryRun` in a rolled-back transaction; drops only with `--allowDestructive`),
  `app:drive:maintain`, `app:drive:reconcile` (`--verifyContent` reads every object and compares size and sha256;
  exit 1 already on the first finding, with or without `--apply`), `app:drive:store-probe` (checks a bucket's guarantees: conditional
  PUT, copy and multipart completion, HEAD, ranged GET, delete, versioning with expiring old versions, no object
  lock), `app:drive:feed:new-epoch`, `app:drive:spaces:create`, `app:drive:backfill-content-types`.
- **Schema:** `excludedTables` leaves out the client's mirror and host tables (`DriveExternal*`,
  `DriveOutboxEntries`, `DriveFeedConsumerCursors`) and the Core tables the service does not use (`Accounts` included:
  a space's owner is `ownerPrincipalKey`). `app/config/app/CloudDrive/Server/` is the mount point of the host's
  configuration files.
- **Import of a 0.9 drive** (`docs/operations.md` › Import of a 0.9 drive): a host of the embedded drive exports its
  eight drive tables and its anchors (format `ddd-clouddrive-0.9-export` 1); `app:drive:import-0.9 <file>` checks the
  file and writes it in one transaction into the empty drive database — ids and storage keys unchanged, account ids
  to principal keys, anchors to space keys and scope keys, gapless `spaceSeq` / `changeSeq` per space, working-copy
  cursors converted, the imported history out of the global feed, a new feed epoch with the export's marker
  (idempotent: a second run verifies), sequences past the highest id; `--dryRun` (written and rolled back),
  `--verify`, `--expectSourceDatabase`, `--wipeTarget` (development). Rows of a deleted 0.9 space (no foreign keys in
  0.9) that are history or that nothing points to are left out and named; a version or working copy entry that points
  to one refuses the import. `app:drive:import-objects --sourceStore=<name>` streams the blob objects (and their
  derived objects) from another store, each checked against size and sha256 before the write; `--dryRun` by HEAD
  only, a progress line every 100 blobs and every 30 s, `--shard=<index>/<count>` for processes side by side.
