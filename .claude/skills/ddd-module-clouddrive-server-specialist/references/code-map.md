# Code map of the drive service

Where each part of the service lives and what it is for. Route ids (A1 … L4) are those of `docs/api.md` › Routes.
Request and response DTOs are documented with their routes there and in `docs/openapi.yaml`.

## Module and kernel

| Class | What it is |
|---|---|
| `CloudDriveServerModule` | the DDD module (`extra.ddd-module`): source path, module config (`config/app`), public service namespaces, controller path, owned namespaces |
| `CloudDriveServerKernel` | the reference kernel (`app/` is its project directory; the image and the kernel suite boot it). Registers `CloudDriveModule` (client, holds the entity classes) and `CloudDriveServerModule` through `getAdditionalModuleClasses()`, imports the package's `config/services.yaml` (client class → server class map) and passes Core's source directory as `CloudDriveServerKernel::FRAMEWORK_SOURCE_DIRECTORY_PARAMETER` |
| `CloudDriveServerEnvironment` | copies the process environment into `$_ENV` whatever `variables_order` says (front controller and console); `DEFAULT_VALUES` holds only `APP_ENV`, `APP_DEBUG` and `PLATFORM_DB_DEFAULT_SERVER_VERSION` (`18.0`), the driver, proxy mode and table prefix are settings of the reference kernel (`app/config/app/Base/Database.php`) |

## Controllers (`src/Presentation/Api/Server/CloudDrive/`)

| Controller | Routes |
|---|---|
| `DriveContextsController` | A1 (register a call context) |
| `DriveSpacesController` | B1–B4; `findSpacesOfQuery()` (ids, space keys, scope keys, kind) also answers K5 |
| `DriveNodesController` | C1–C20 (C18 uploaders, C19 file counts per family, C20 the trash over every space; the list filters and orders of api.md 4.8) |
| `DriveVersionsController` | D1–D9 (D6–D9: a version in the trash on its own) |
| `DriveContentController` | E1–E3 (grants, the byte URL for the host) |
| `DriveArchivesController` | E5, E6 ZIP downloads (prepare, delivery), K18 (SYSTEM: blobs with the host's paths) |
| `DriveUploadsController` | F1, F2, F5–F8 (reservations, completion, copies) |
| `DriveBulkAndTransfersController` | G1–G6 bulk (G6 copy: `DriveNodeCopiesService`), H1–H4 transfers |
| `DriveWorkingCopiesController` | I1–I15 |
| `DriveContentBytesController` | the byte routes below `/drive-content`: E4, E7 (ZIP), F3, F4, I16–I19 (`#[DriveByteRoute]`); E4 of the preview lane `DriveContentBytesController::streamDriveDeliveryOfPreviewLane()` (`GET /drive-content/deliveries/preview`, a token of the lane only) |
| `DriveFeedController` | J1 |
| `DriveSystemSpacesController` | K1–K5, K8 (SYSTEM only) |
| `DriveSystemBlobsController` | K6, K7, K9–K17 (SYSTEM only) |
| `DriveCaptionsController` | K19 caption candidates, K20 a picture's machine caption (SYSTEM only; `docs/api.md` 4.17) |
| `DriveServiceStatusController` | L1 status, L2 settings |
| `DriveProbesController` | L3 `/healthz`, `/readyz` (no credential) |
| `DriveMetricsController` | L4 `/metrics` (credential, no context); `countWaitingMessagesPerQueue()`, `DriveMetricsController::findOldestReadyMessageAgeSecondsPerQueue()` |

JSON controllers extend `DriveServiceController` and carry `#[DriveRoute]`; `DriveRequestSubscriber` enforces it.
The list filters of C1, C3 and C19 are one DTO trait, `DriveListFiltersDtoTrait`; `includeSystem` of the searches C3 and C4 is `DriveIncludeSystemDtoTrait` (C4: `DriveListCrossSpaceSearchGetRequestDto`).

## Security (`…/CloudDrive/Security/`)

| Class | Role |
|---|---|
| `DriveServiceCredentials` | `CLOUDDRIVE_SERVER_API_KEYS`: SHA-256 hashes of the hosts' credentials, NORMAL or READ_ONLY |
| `DriveContextVerifier` | verifies the host-signed JWS (EdDSA only, `kid` from `CLOUDDRIVE_CONTEXT_PUBLIC_KEYS`, lifetime, `cb`) |
| `DriveCallBinding` | the canonical call (method, decoded path) behind `cb` and the request hash of operation keys |
| `DriveReleaseHeaderSubscriber` | `X-App-Release` on every answer PHP gives |
| `DriveTokenLogRedactionProcessor` | redacts tokens, bearer values and `X-Drive-*` headers in every log channel |
| `Gateway\DriveAdmissionSlotFile` | the pod's web admission (2.0.0): fixed-size records under `flock` (`DriveAdmissionSlotFile::RECORD_BYTES`, 121 from 3.0.0: the tenant id; 122 from 3.3.0: the call class) (`admit()`, `bind()` with the declared body length, call classes from 3.3.0: `DriveAdmissionSlotFile::admitCallOfClass()`, `DriveAdmissionSlotFile::bindCallOfClass()`, `DriveAdmissionSlotFile::isWithinCallClassReserve()`, `DriveAdmissionSlotFile::getReservedSlotsOfCallClass()`, `DriveAdmissionSlotFile::normalizeCallClass()`, `DriveAdmissionSlotFile::findCallClassOfServerParameters()`, `DriveAdmissionSlotFile::CALL_CLASS_HEADER` (`X-Drive-Call-Class`), `DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE`, `DriveAdmissionSlotFile::CALL_CLASS_BACKGROUND`, `DriveAdmissionSlotFile::DEFAULT_RESERVED_SLOTS_PER_CALL_CLASS`, `DriveAdmissionSlotFile::RESERVED_INTERACTIVE_PARAMETER`, `DriveAdmissionSlotFile::RESERVED_BACKGROUND_PARAMETER` (read into the constructor values `DriveAdmissionSlotFile::$interactiveReservedSlots` and `DriveAdmissionSlotFile::$backgroundReservedSlots`), `DriveAdmissionSlotRecord::$callClass`, `DriveAdmissionSlotRecords::countHeldOfCallClass()`, the preview lane from 3.5.1 (`DriveAdmissionSlotFile::$lane`, `DriveAdmissionSlotFile::LANE_PARAMETER` `DRIVE_SLOT_LANE`, `DriveAdmissionSlotFile::LANE_MAIN`, `DriveAdmissionSlotFile::LANE_PREVIEW`, `DriveAdmissionSlotFile::isPreviewLane()`, `DriveAdmissionSlotFile::CALL_CLASS_PREVIEW` (record byte `P`), `DriveAdmissionSlotFile::findCallClassOfHeaderValue()` (every call of the lane is preview; `preview` elsewhere is interactive), `DriveAdmissionSlotFile::isAdmissibleCall()` (main lane: tenant share and call class reserves; preview lane: one tenant at most `DriveAdmissionSlotFile::PREVIEW_LANE_TENANT_SHARE_PERCENT`), `DriveAdmissionSlotFile::DEFAULT_PREVIEW_PATH`, `DriveAdmissionSlotFile::DEFAULT_PREVIEW_SLOT_COUNT` (64 reads admitted), `DriveAdmissionSlotFile::PREVIEW_POOL_CHILDREN` (24), `DriveAdmissionSlotFile::getPoolProcessName()` (`DriveAdmissionSlotFile::PREVIEW_POOL_PROCESS_NAME` for the lane, else `MAIN_POOL_PROCESS_NAME`); tests: `GatewayEmulationTestRouter` emulates nginx's lanes behind `MultiWorkerTestServer`), `DriveGatewaySubscriber::NO_SLOT_RETRY_AFTER_SECONDS`; `markBodyRead()`, `release()`, `readRecords()`, `reconcile()` (ends a child whose body does not progress, `judgeBodyProgress()` with `readProcessReadBytes()` (`rchar` of `/proc/<pid>/io`), `DriveAdmissionSlotFile::MIN_BODY_BYTES_PER_SECOND`, `DriveAdmissionSlotFile::BODY_PROGRESS_WINDOW_SECONDS`, verdicts `BODY_PROGRESS_WAIT`, `BODY_PROGRESS_CHECKPOINT`, `BODY_PROGRESS_TOO_SLOW`; frees nothing of a child when the spool sweep fails), `sweepUnheldSpoolFiles()` (bool), `emptySpoolDirectory()` (the start), `findMainPoolProcessIds()`, `isHeldByChild()`, `initialize()` (empties the spool first, throws when it cannot), `fromServerParameters()`); states `DriveAdmissionSlotFile::STATE_FREE`, `STATE_ADMITTED`, `STATE_READING_BODY`, `STATE_BOUND`, `STATE_UNKNOWN`; `DriveAdmissionSlotRecord::$declaredBodyLength`, `$progressCheckpointAt`, `$progressCheckpointBytes`, `$processStartTime` (the child by pid and start time: `isHeldByLiveChild()`, `readProcessStartTime()` (field 22 of `/proc/<pid>/stat`), `killProcessOfRecord()` reads it again right before the signal); plain PHP for the `admit` pool (`app/gateway/admit.php`, also `--init <slot file> <count> <spool>` for the entrypoint); every write checked (2.0.2, `DriveAdmissionSlotFile::writeRecordsInPlace()` over `writeBytes()`, `flushBytes()`, `truncateFile()`: a short write continued, any failing step throws `DriveAdmissionUnavailableException`) |
| `Gateway\DriveAdmissionSlotRecord`, `Gateway\DriveAdmissionSlotRecords`, `Gateway\DriveAdmissionUnavailableException` | a record, the records by slot, the slot file unusable (503) |
| `Gateway\DriveGatewaySubscriber` | first REQUEST listener behind the gateway (`DRIVE_GATEWAY=1`): `bindAdmission()`, `readBodyAtMinimumRate()` (408 below `DriveGatewaySubscriber::MIN_BYTES_PER_SECOND` over `MIN_RATE_WINDOW_SECONDS`), `markBodyRead()`, `releaseAdmission()` as the last shutdown function |

## Services (`src/Domain/CloudDrive/Services/Server/`)

| Service | Responsibility |
|---|---|
| `DriveCallContextService` | the verified context of the running call or job (`DriveCallClaims`) |
| `DriveCallContextsService` | registered contexts of A1 (`X-Drive-Context-Id`) |
| `DriveSpacesService` | spaces, root folder, rights check, quota and counters (atomic statements) |
| `DriveSpaceScopeKeysService` | scope keys of the spaces, matched against a context's `scopeGrants` |
| `DriveNodesService` | folders, files, links: lookup by path, listing (natural order `DRIVE_NATURAL`, families as SQL by `Server\Nodes\DriveFileFamily`, status / uploader / kind / extension orders, `findUploaders()`), rename, move, tags, trash, restore; system folders (`isSystemLocation()`, `markSubtreeAsSystem()`, `unmarkSubtreeLeavingSystemFolder()`, `findSubtreeNodeIds()`, `requeueUnscannedBlobsOfNodes()` (locks every blob of the nodes without a scan record FOR UPDATE, also a PENDING one), `requeueReleasedUnscannedBlobIfShownWhereContentIsScanned()` (the check after a release without the scan and after D7, under the same lock, its blob locked with the others in id order), `applyScanDecisionToRestoredNode()` (C13 / G3 decide like a move and lock in its order: node rows, blobs, counters; G3 over all its nodes), `isContentScannedAt()` (a folder no longer configured: scanned), `findNodeIdsShowingBlobWhereContentIsScanned()` / `isBlobShownWhereContentIsScanned()` (the ingest's view of where a blob lies), `findSystemFolderNameOf()`, `findSystemFolderNameOfNodeId()`, `restartSystemFolderExpiryOfSubtree()`; a move in one transaction: `writeMovedNode()`); the lock order of every write that claims or frees a name in a folder (new file, new folder, move, trash, restore): the folder's row first, `FOR NO KEY UPDATE` by `DriveNodesService::lockFolderForNameClaim()` / `DriveNodesService::lockFoldersForNameClaim()` (several in id order), taken BEFORE `requireWritableFolder()`'s `FOR SHARE` (a shared lock upgraded for the child count was the deadlock of side-by-side writes into one folder), then a second `findChildByName()`, the child rows, the child count, the space's counters; the name rule of every new or changed name `requireNameWithoutUnsafeCharacters()` (400 `NAME_UNSAFE_CHARACTERS`; `moveNode()` only for a changed name, `createFolder(…, $isNameCarriedOver)` skips it for a transfer's stored name) |
| `DriveNodeCopiesService` | G6: copies files and folders (with their live subtree) into a folder of the same or another space; read right on the source, write on the target; only released files, the rest skipped with a code (`DriveNodeSkipReason`); a taken name gets the host's copy name (`DriveNodeCopyNameTemplates`); same space shares the released blob, another space copies, scans and charges quota |
| `DriveArchivesService` | ZIP downloads: prepares an archive row (rights, subtree, released only, limits `archives`, paths, collisions), the archive token, streams the ZIP with `maennchen/zipstream-php` (stored, exact size), deletes expired rows; `sanitizeName()` writes the characters of `DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN` as `_` (the joiners U+200C / U+200D stay) |
| `DriveVersionsService` | writes (compare and swap on `latestVersionId`; `writeFile(…, $isNameCarriedOver)` applies the name rule to a new node only, never to a version of a live file of that name; the write head and the release carry the blob's picture facts onto the node), release after ingest, `ingestVersion()`, `ingestAndReleaseVersion()` (the scan decided when the ingest runs: the write's view, a third party's content `isScanRequiredForVersion()`, any node showing the blob where scanning is required; a release a move overtook is put back: `requeueBlobReleasedUnscannedIfShownWhereScanned()`), `readVersionContent()` (D4: returns the bytes or throws `CONTENT_TOO_LARGE` / `CONTENT_OBJECT_MISSING`); the version trash: `trashVersion()` (D6, compare and set on the row), `restoreTrashedVersion()` (D7), `findTrashedVersions()` / `buildTrashedVersionItems()` (D8), `findTrashRefusalCode()` (D1's `isTrashable` / `trashRefusalCode`, D6's 400); `findVersionsOfNode(…, $includeTrashed)` leaves trashed versions out by default |
| `DriveBlobsService` | reservations against the quota, single and multipart uploads by attempt, completion, ingest, dedup only of blobs with a scan record (`findReleasedBlobBySha256()`, `buildRecordedScanCondition()`: `scanLimitBytes` set; `isScanSwitchedOff()` for the scanner `none`); the sweep's purge `purgeBlob($driveBlob, $isSkippedWhenLocked)` (objects first, row last; `FOR UPDATE SKIP LOCKED` for the abandoned PENDING pass), `DriveBlobsService::buildAbandonedPendingCondition()`, `DriveBlobsService::findAbandonedPendingBlobs()`; `copyBlobIntoSpace()` (F7, K15, transfers) HEADs the source object before quota and blob row and carries the picture facts; the picture facts of a released blob: `measurePictureOfFile()` (width, height by a header ping, the AI mark up to `PICTURE_AI_MARK_MAX_BYTES`), `clearPictureFacts()`, written with the ingest's columns (`PICTURE_FACT_COLUMNS`) |
| `DriveContentGrantsService` | the one gate for content: purpose (DOWNLOAD, INLINE, THUMBNAIL …) under the reader's rights; the 404 reason of unreadable content (`DriveContentGrantsService::buildUnreadableBlobReason()`, for a file never released from its newest version's blob) and the card state from the blob state (`DriveContentGrantsService::findFileCardStateOfUnreadableBlob()`, `DriveContentGrantsService::CARD_STATE_BLOCKED`, `DriveContentGrantsService::CARD_STATE_PENDING_SCAN`, `DriveContentGrantsService::CARD_STATE_WRITTEN_BY_THIRD_PARTY`); a delivery of the preview lane for a THUMBNAIL read or an issue sent as preview (`DriveContentGrantsService::isPreviewCallOfCurrentRequest()`) |
| `DriveContentStreamsService` | streamed byte answers with ranges, validators, 304 |
| `DriveContentTokensService` | delivery, upload, working-copy and archive tokens (HMAC, bound to the issuing host); E4's paths `DriveContentTokensService::DELIVERY_PATH` and `DriveContentTokensService::PREVIEW_DELIVERY_PATH` (`buildDeliveryUrl()` with `$isPreviewLane`, the token's `DriveDeliveryToken::$isPreviewLane`) |
| `DriveChangesService` | the change feed: `spaceSeq` per space, the global cursor `(txid, id)`; `DriveChangesService::findSpaceSeqOfCursor()` reads a working copy cursor beyond the space's sequence (an event id stored up to 1.0.1) as the `spaceSeq` it stands for |
| `DriveRestoreGenerationsService` | the feed's `epoch` (system identifier + WAL timeline + restore generation; `app:drive:feed:new-epoch`) |
| `DriveOperationsService` | operation keys: claim with lease and lease token, DONE with result ids, replay |
| `DriveTransactionsService` | runs a caller's method in a transaction: `runInTransaction()` opens one, or inside an open transaction (the request's) sets a savepoint of its own through `runInSavepoint()` (names `SAVEPOINT_NAME_PREFIX` + a counter), so a failed work rolls back to it and the outer transaction still commits (I10: one entry's failure leaves the others committed); `runInCurrentOrNewTransaction()` joins an open transaction as it is; `DriveTransactionsService::runRetryingOnContention()` runs a work again after a lost deadlock or serialization conflict (`DriveTransactionsService::isContentionFailure()`: DBAL's `DeadlockException` / `LockWaitTimeoutException`, `DriveTransactionsService::CONTENTION_SQLSTATES` 40P01 / 40001, `DriveTransactionsService::CONTENTION_DRIVER_ERROR_CODES` 1213 / 1205), at most `DriveTransactionsService::MAX_CONTENTION_ATTEMPTS` (3) tries with a random wait (`DriveTransactionsService::CONTENTION_RETRY_BASE_MILLISECONDS`), each after a savepoint `DriveTransactionsService::CONTENTION_SAVEPOINT_NAME_PREFIX` inside the request's transaction (rows cached by a lost try forgotten: `DriveTransactionsService::forgetCachedRowsAfterRollback()`), then `DriveDatabaseContentionException`; `DriveRequestSubscriber::runControllerRetryingOnContention()` wraps every controller with an operation key in it; inside a queue job a transaction of its own commits only under the job's live lease (2.0.2, lease fencing) |
| `DriveAfterCommitService` | work after the outermost commit (store deletes, the work hint of a job sent in multi-tenant mode), queued as `DriveAfterCommitWork`; run by the request subscriber or, outside a request, at the commit of the transaction `DriveTransactionsService::runInTransaction()` opened (3.16.0); `DriveAfterCommitService::countPending()`, `DriveAfterCommitService::discardPendingRegisteredAfter()`, `DriveAfterCommitService::describePending()` (names for the consumer's refusal, `DriveAfterCommitWork::describe()`) |
| `DriveSpaceTransfersService` | two-step transfers H1–H4 (preview, prepare, finalize) |
| `DriveTransfersService` | the transfer records (QUEUED → PREPARED → FINALIZED / FAILED) |
| `DriveWorkingCopiesService` | working copies of a sandbox: staged changes, commit, pull, restore grants; `findChangesSince()` leaves out the copy's own `workingCopyKey` writes (only the runner's writes carry it), gives `sha256` only for released versions and answers `toCursor` as a `spaceSeq`; `repairCursorBeyondSpaceSequence()` stores the `spaceSeq` for a cursor beyond the space's sequence when a copy is read |
| `DriveTextMergeService` | three-way text merge with `git merge-file`, under its own address-space cap (`DriveTextMergeService::MERGE_ADDRESS_SPACE_BYTES`) and, in the sandbox, `DriveTextMergeService::MERGE_SANDBOX_MAX_PROCESSES` / `MERGE_SANDBOX_SCRATCH_BYTES` (`buildMergeSettings()`); a refused scratch reservation or a missing sandbox is `NOT_MERGEABLE` |
| `DriveSearchService` | search over every space the caller reads; system nodes per space by `includeSystem` (`findSpaceIdsShowingSystemNodes()`: not given = the spaces the caller manages); a facts hit's match line `buildDescriptionMatchLine()` (description, else tags) |
| `DriveContentSearchService` | the content part of `inContent=true` (S1): `searchContentPage()` fuses the names' and the index's ranking (`fuseRanks()`, RRF k 60, `nameWeight` / `contentWeight`), accepts every candidate by PostgreSQL (`findAcceptedNodeIds()`), drops a content hit of an older blob (`findCurrentBlobsOfNodes()`), adds the passage from the stored text when its `textSha256` matches (`addPassage()`); null = no content search here (the caller answers by name, `inContent` unsupported); `DriveSearchService::buildContentSearchResult()` sets `passage` / `page` / `matchedBy` and the flags through `setPropertyWhenKnown()` (an older client lacks them); the query's words without function words (`DriveSparseTextEncoder::encodeQuery()`, `QUERY_STOP_WORDS`), `findMatchedBy()` (WORDS only from the words part), `findMatchedPart()` (PASSAGE / DESCRIPTION), `isFactsMeaningOnlyHit()` (needs `factsMeaningScoreFloor` on `DriveIndexHit::$denseScore`, ranked last); the page's `meaningSkipped` / `meaningSkippedReason` |
| `DriveContentIndexService` | the content index: `createContentIndex()` / `createTextEmbedder()` (protected-overridable factories by setting), `runTaskById()` (the `drive_index` job: claim, `runTask()`, finish or `recordFailedAttempt()`), `indexFile()` (FACTS point, CONTENT points per passage, stale points deleted via kept ids), `embedQuery()` (cached 600 s per tenant and profile), `provisionTenant()`, `dropTenant()`, `reconcile()`; text and passage vectors lie next to the blob (`INDEX_OBJECT_INFIX`, `buildEmbeddingsStorageKey()`); CPU-safe batches: `embedTextsInBatches()` (batches of `batchSize` cut to `embedder.maxBatchSeconds` by the measured seconds per passage, `findBatchSizeForTime()`, rate kept per embedder URL and profile across files from 3.6.0: `DriveContentIndexService::buildEmbedderRateKey()`, `DriveContentIndexService::findKnownSecondsPerPassage()` (the worker's own figure, else the cache's), `DriveContentIndexService::rememberSecondsPerPassage()` (cache `DriveContentIndexService::EMBEDDER_URL_RATE_CACHE_KEY_PREFIX`, `DriveContentIndexService::EMBEDDER_URL_RATE_CACHE_SECONDS` 600), no figure: `DriveContentIndexService::FIRST_BATCH_SIZE_WITHOUT_MEASUREMENT` (4); the per-tenant `EMBEDDER_RATE_CACHE_KEY_PREFIX` of 3.5.1 is no longer written), `embedBatchRetryingInHalvesOnTimeout()` (a timed-out batch once more in two halves); slices: at most `maxPassagesPerTaskRun` vectors per job, progress in the embeddings object, `DriveContentIndexService::runTaskSlice()` / `DriveContentIndexService::indexFileSlice()` (protected `addContentPointsOfSlice()`, `findOrMakeChunkVectorsOfSlice()`) answer false while slices are owed and `runTaskById()` queues the task again; `runTask()` / `indexFile()` / `addContentPoints()` / `findOrMakeChunkVectors()` keep their 3.5.0 signatures and index a file whole; throughput (3.10.0): `runTaskById()` claims by priority (`$isNamedTaskOnly` for the reindex command), `indexFileSlice()` with the task: facts first (`factsFirst`: facts + passages by words in one job, vectors owed by a CONTENT task), protected `addContentPointsWithinBudget()` / `collectChunkVectors()` (stored object of the blob by text hash, the previous version's object via `findStoredVectorsByInputHashOfBlob()` and `findPreviousVersionBlobId()`, identical passages once; object field `inputSha1`), `DriveContentIndexService::unpackStoredVectors()`, facts vector kept while `DriveContentIndexService::buildDenseInputSha256()` matches the point's `DriveIndexPointPayload::$denseInputSha256` (read through `DriveIndexPointReader`, `findIndexedPoint()`), passages past `chunk.maxDensePerFile` marked `DriveIndexPointPayload::$isDenseSkipped`; `embedTextsInBatches()` stops starting batches after `maxSecondsPerTaskRun`; the query lane: `embedQueryWithinDeadline()` → `DriveQueryEmbedding` (one attempt on `DriveContentIndexService::createQueryTextEmbedder()` (over `createTextEmbedderForUrl()`), i.e. `PLATFORM_CLOUDDRIVE_EMBEDDER_QUERY_URL` when set, bounded by `meaningDeadlineMilliseconds`; a miss skips the same query for `QUERY_SKIP_CACHE_SECONDS`); the document embedder's pause after a failure (`DriveContentIndexService::DOCUMENT_EMBEDDER_FAILURE_PAUSE_SECONDS`, `DriveContentIndexService::isDocumentEmbedderPaused()`, `DriveContentIndexService::pauseDocumentEmbedderAfterFailure()`): a file's task writes facts and words without vectors |
| `DriveIndexTasksService` | the tasks (`DriveIndexTasks`): `writeTaskForChangeEvent()` from `DriveChangesService::storeSequencedEventInTransaction()` (`NODE_TASK_EVENT_TYPES`; SPACE_ERASED = a SPACE task), `writeTask()` (insert or raise `changeCount`, a new or FAILED row dispatches), fan-outs (`writeTasksForFilesBelowFolder()`, `writeTasksForFilesOfSpace()`, `writeTasksForFilesOfBlob()`), `claimTask()` / `finishTask()` (deleted only when no change came in meanwhile), `dispatchStaleTasks()`, `countTasks()`; nothing while `isTaskWritingAllowed()` is false (switch off, READ_ONLY, no table: `isTaskTablePresent()`); `requeueTask()` (a sliced file's next job: PENDING, attempts 0, a new job at the end of `drive_index`, only from RUNNING); priorities (3.10.0; `DriveIndexTask::$priority`, `DriveIndexTask::PRIORITY_OPERATOR` 40, `DriveIndexTask::PRIORITY_CHANGE` 20, `DriveIndexTask::PRIORITY_BACKFILL` 0, `DriveIndexTask::CONTENT_PRIORITY_OFFSET` 15): `writeTask()` / fan-outs take a priority and raise it (`GREATEST`), `writeTasksForFilesOfBlob()` with a priority (texts and captions: change) or by `freshHours`, `DriveIndexTasksService::writeContentTask()` (scope `DriveIndexTask::SCOPE_CONTENT`), `DriveIndexTasksService::claimNextTask()` (`freshFirst`: own retried task, else the most urgent never-failed one, `FOR UPDATE SKIP LOCKED`), `DriveIndexTasksService::findPendingTaskIds()` (`app:drive:index:reindex --now`), `DriveIndexTasksService::isPriorityColumnPresent()` (without the column: the queue's order, as before); `countTasks()` adds `DriveIndexTaskCounts::$pendingChangeCount`, `DriveIndexTaskCounts::$oldestChangeAgeSeconds`, `DriveIndexTaskCounts::$pendingContentCount`; the maintenance's retry of FAILED tasks of an outside cause `DriveIndexTasksService::retryFailedTasksOfOutsideCauses()` (answers `DriveIndexFailedTaskRetries`; the retry count in `lastErrorCode` after `DriveIndexTask::MAINTENANCE_RETRY_MARKER`, final `DriveIndexTask::REASON_RETRIES_EXHAUSTED`; causes `DriveIndexTask::OUTSIDE_FAILURE_REASON_CODES`, else `DriveIndexTask::REASON_FAILED`, `DriveIndexTask::REASON_UNKNOWN`), `DriveIndexTasksService::countFailedTasksByReason()` (`DriveIndexTaskFailureCounts` of `DriveIndexTaskFailureCount`: `countAwaitingRetry()`, `countFinal()`, `countOfReason()`; also `DriveIndexTaskCounts::$failureCounts`, `DriveIndexTaskCounts::getFailureCounts()`), `DriveIndexTasksService::findNodeIdsWithTask()`; `DriveIndexTasksService::deferTask()` puts a task back for a transient cause (`DriveIndexTask::TRANSIENT_REASON_CODES`) with a short back-off (`DriveIndexTask::TRANSIENT_RETRY_DELAYS_SECONDS`, `DriveIndexTasksService::findTransientRetryDelaySeconds()`, `DriveIndexTask::DEFERRAL_MARKER`), no attempt counted; queue compaction: `DriveIndexTasksService::compactIndexQueue()` (answers `DriveIndexQueueCompaction`: `getDeletedJobCount()`, `hasWork()`; `DriveMaintenanceService::compactIndexQueue()`, command `DriveIndexCompactQueue` `app:drive:index:compact-queue`; `QUEUE_SCAN_BATCH`, `QUEUE_COMPACTION_DELETE_BATCH`, `QUEUE_COMPACTION_DEFAULT_LIMIT`, `QUEUE_COMPACTION_SETTLING_SECONDS`), `DriveIndexTasksService::findTaskIdsWithWaitingJob()`; lost jobs: `DriveIndexTasksService::dispatchStaleTasks()` (RUNNING untouched; PENDING only the lost ones `DriveIndexTasksService::countLostPendingJobs()` counts: from 3.15.2 the PENDING tasks without an undelivered `drive_index` job of their own, counted per task (up to 3.15.1 PENDING tasks less undelivered jobs, which duplicates of other tasks hid); most urgent first, `markStaleTasksPending()`; RUNNING and FAILED tasks reset in the call are not counted as lost PENDING ones; reconcile / provision pass `$runningStaleMinutes` = `stalePendingTaskMinutes`, so a RUNNING task of a live worker is never reset) |
| `DriveIndexHealingService` | the content index heals itself in `app:drive:maintain` (`DriveMaintenanceService::healContentIndex()`; docs/operations.md › Content index › Self-healing): `DriveIndexHealingService::runHealing()` answers `DriveIndexHealing` (`DriveIndexHealing::getFailedTaskRetries()`, `DriveIndexHealing::hasWork()`; its lines `DriveMaintenanceService::buildHealingResultLines()`); first a missing collection provisioned and every file queued, `DriveIndexHealingService::provisionMissingCollection()` (`DriveIndexHealing::$collectionProvisioning` = `DriveIndexHealingService::COLLECTION_PROVISIONED`, `DriveIndexHealingService::COLLECTION_PROVISION_DUE`, `DriveIndexHealingService::COLLECTION_PROVISION_FAILED`; `DriveIndexHealing::$collectionProvisionQueuedFileCount`, `DriveIndexHealing::$collectionProvisionProblem`; engines with `DriveCollectionInspector` only), a collection of another size only said, `DriveIndexHealingService::checkCollectionDimensions()` (`DriveIndexHealing::$collectionDimensionsProblem`, text `DriveIndexHealingService::buildCollectionDimensionsProblem()`, also `collectionHint` of `app:drive:index:status`); steps: the FAILED tasks of an outside cause retried, `DriveIndexHealingService::queueFilesWithoutMeaningVector()` (`DriveIndexHealingService::VECTOR_CANDIDATE_FACTOR`), `DriveIndexHealingService::sweepFiles()` (`DriveIndexHealingService::isSweptFileIndexable()`, a missing or FAILED text derived again by `DriveDocumentText::isExtractionRetriedByMaintenance()`); skip reasons `DriveIndexHealingService::SKIPPED_INDEX_OFF`, `SKIPPED_NO_TASK_TABLE`, `SKIPPED_NO_WRITE`, `SKIPPED_ENGINE_UNAVAILABLE`, `SKIPPED_NO_DOCUMENT_EMBEDDER`, `SKIPPED_RATE_ZERO`, `SKIPPED_NO_POINT_READER`; state `DriveIndexHealingState` (`DriveIndexHealingState::startNextPass()`, `toStoredJson()`, `fromStoredJson()`; the last stop `DriveIndexHealingState::noteStoppedRun()`, `DriveIndexHealingState::noteCompletedRun()`, `DriveIndexHealingState::$lastStoppedReason` = `DriveIndexHealingService::STOP_REASON_ENGINE_UNAVAILABLE`, `$lastStoppedAt`, `$stoppedRunCount`) at `DriveIndexHealingService::STATE_STORAGE_KEY`, read by `DriveIndexHealingService::findHealingState()` for `app:drive:index:status` and `DriveMetricsController::buildContentIndexHealingLines()`; settings `DriveHealSettings` (`heal.*`: `DriveHealSettings::fromConfig()`, `DriveHealSettings::fromArray()`, `DriveHealSettings::getVectorFilesPerRun()`, `DriveHealSettings::getSweepFilesPerRun()`, `DriveHealSettings::getRetryPauseMinutes()`, `DriveHealSettings::MAINTENANCE_INTERVAL_MINUTES`) |
| `DriveDocumentTextService` | the `TEXT` of a blob (`<storageKey>.index-text.json`, `DriveDocumentText`): PDF by `pdftotext` (multi-tenant: only in a sandbox, else `SANDBOX_UNAVAILABLE`; its stdout read as it comes up to `contentIndex.maxExtractedTextBytes`, then stopped, `-l contentIndex.maxExtractedPages`, stderr discarded, a timeout or failed start = `EXTRACTION_FAILED`), text files directly (first `MAX_TEXT_FILE_BYTES`), Office through Core's `DocumentTextExtractionService` when installed (`CORE_DOCUMENT_TEXT_EXTRACTION_SERVICE`, mgamadeus/ddd 4.5 on; Core gets `contentIndex.maxSourceBytes` as its cap and caches nothing); `deriveTextOfBlob()` (the `drive_derive` job), `findTextOfBlob()` |
| `DriveOcrService` | OCR of PDF pages without text layer (`contentIndex.ocr`, `DriveOcrSettings`): `readPagesByOcr()` renders each page by `pdftoppm` and reads it by `tesseract` (each an `IsolatedProcess`, sandboxed in multi-tenant mode), caps pages and time, answers `DriveOcrResult`; `findOcrProblem()` (L1 `ocrProblem`, L4 `drive_ocr_problem`), `findInstalledLanguages()`. Called by `DriveDocumentTextService::addOcrTextOfPagesWithoutTextLayer()` (pages below `minTextLayerCharacters`, `findPagesWithoutTextLayer()`); the stored `DriveDocumentText` records `ocrPageNumbers`, `ocrState`, `ocrLanguages` (`DriveDocumentText::isReadByOcr()`, `DriveDocumentText::isPageReadByOcr()`, `DriveDocumentText::isWaitingForOcr()`); `DriveDocumentTextService::backfillTexts()` → `DriveDocumentTextBackfill` behind `DriveIndexTextBackfill`; `DriveDocumentTextService::recordTextStateOfBlob()` keeps the row `DriveBlobDerivative::KIND_TEXT_STATE` of a PDF without text (counted by `DriveContentSearchService::countUnreadableFiles()`); tests: `FakeToolsDriveOcrService`, `OcrTestDriveDocumentTextService` |
| `DriveBlobCaptionsService` | machine captions of pictures (K19, K20; `contentIndex.captions`, `DriveCaptionSettings`): `findCaptionsOffReason()`, `findCaptionCandidates()` → `DriveCaptionCandidates`, `writeCaptionOfNode()` (a `DriveBlobDerivative::KIND_CAPTION` row with the cleaned `DriveBlobCaption` as JSON in `placeholder`, then the index tasks of the blob's files), `findCaptionsOfBlobIds()` → `DriveBlobCaptions`, `findCaptionOfBlob()`, `findCaptionOfNode()` (the caption of the picture a file shows now, for the node read's `aiDescription`: `DriveServerResponses::applyAiDescription()`, `DriveServerResponses::AI_DESCRIPTION_CLASS`); the caption joins the FACTS text (`DriveBlobCaption::buildFactsText()`), the search answers `meaningMatchText` (`DriveBlobCaption::findMatchText()`) and the caption as match line |
| `DriveTrashAcrossSpacesService` | C20: the trash over every space the caller reads, nodes and versions in one keyset page; `findCoveredSpaces()` answers `DriveTrashCoveredSpaces`, `findEntries()` a `DriveTrashEntriesPage`, cursors from / to `DriveTrashPagePosition`; areas `canEmpty` from EMPTY_TRASH; `withFileOrigins()` turns the client's entries into the server's `DriveTrashEntry` with a file's origins |
| `DriveCopyOriginsService` | where a copy came from (internal audience only) |
| `DriveActivityEventsService` | accesses (`VIEWED`, `DOWNLOADED`), host events, change contexts |
| `DriveTypePoliciesService` | type policy of a space kind and audience (`typePolicies.php`) |
| `DriveSvgSanitizerService` | the service's own SVG sanitiser (served only as a picture) |
| `DriveOfficeRenditionsService` | PDF renditions of Office files with LibreOffice (`officeRenditions`, off by default) |
| `DriveBlobDerivativesService` | previews of pictures (3.5.0) and PDFs (3.6.0: `DriveBlobDerivativesService::isPdfSourceContentType()`, `DriveBlobDerivativesService::isDerivativeSourceContentType()`, `DriveBlobDerivativesService::isDerivativeSourceBlob()` (a PDF over `DriveBlobDerivativesService::getMaxPdfSourceBytes()` is skipped; `DriveBlobDerivativesService::DEFAULT_MAX_PDF_SOURCE_BYTES`), `DriveBlobDerivativesService::PDF_CONTENT_TYPE`, `DriveBlobDerivativesService::PDF_SOURCE_CONTENT_TYPES`, `DriveBlobDerivativesService::DERIVATIVE_SOURCE_CONTENT_TYPES`, `deriveClaimedKindsOfPdfBlob()` (into `DriveBlobDerivativesService::PDF_SOURCE_FILE_NAME` of a working directory from `DriveBlobDerivativesService::getDriveConverterIsolationService()`), `renderFirstPdfPage()` over `createPdfRenderProcess()` / `getPdfRenderBinary()` (`DriveBlobDerivativesService::PDF_RENDER_BINARY` pdftoppm, output `DriveBlobDerivativesService::PDF_PAGE_FILE_ROOT`.png, `DriveBlobDerivativesService::getPdfRenderTimeoutSeconds()` / `DriveBlobDerivativesService::DEFAULT_PDF_RENDER_TIMEOUT_SECONDS`), `decodeRenderedPdfPage()` (PNG cap `DriveBlobDerivativesService::PDF_PAGE_PNG_EXTRA_BYTES`), `DriveBlobDerivativesService::findPdfRendererUnavailabilityReason()`; tests: `DrivePdfFixtures`, `PdfRenderTestDriveBlobDerivativesService`; `docs/api.md` 4.15, setting `derivatives`): `requestDerivativesOfBlob()` after a release (PENDING rows `ON CONFLICT DO NOTHING`, `dispatchDerivationOfBlob()`), `deriveBlob()` the job (claims PENDING rows, one decode: `RasterImageDecoder` or `SvgRasterizer`, WebP per kind next to the blob, `buildStorageKey()` / `buildStorageKeysOfBlob()`; a file-caused failure is `DriveDerivativeSourceException` → FAILED / NOT_APPLICABLE, never retried; the environment's leaves PENDING), `findDerivativesOfBlobIds()` (list items, `DriveNodesService::applyPreviewToListItem()`), `resolveDerivativeDelivery()` / `createDerivativeDelivery()` (E3 with `derivative`; `clampCacheUntil()`, `requireKind()`), `deleteDerivativesOfBlob()` (purge via `DriveBlobsService::deleteDerivedObjects()`), `runMaintenance()` → `DriveBlobDerivativesMaintenance` (`DriveMaintenanceService::maintainBlobDerivatives()`: sweep unreleased, resend lost, backfill); `isDerivativesTablePresent()` / `isAvailable()`: a database without the table works as before; settings readers `isEnabled()`, `getLongEdgeOfKind()`, `getQualityOfKind()`, `getMaxSourceBytes()`, `getMaxSourcePixels()`, `getUrlWindowSeconds()`, `isPictureSourceContentType()`; decode and poison handling (3.7.1): `decodeRasterFile()` (probe, cap, shrink-on-load by `DriveBlobDerivativesService::buildJpegDecodeSizeHint()`, scaled once to `DriveBlobDerivativesService::getLargestKindLongEdge()`, `applyRenderResourceLimits()` with `DriveBlobDerivativesService::RENDER_THREAD_LIMIT`), caps `DriveBlobDerivativesService::getMaxSourcePixels()` and, for a JPEG shrunk on load, `DriveBlobDerivativesService::getMaxJpegSourcePixels()` (`DriveBlobDerivativesService::DEFAULT_MAX_JPEG_SOURCE_PIXELS`), `DriveBlobDerivativesService::getMaxProcessDeaths()` (`DriveBlobDerivativesService::DEFAULT_MAX_PROCESS_DEATHS`), `recordDeathsOfStaleRunningRows()` (one statement for the job's takeover and the maintenance: each stale RUNNING row one death in `failureDetail`, `DriveBlobDerivativesService::PROCESS_DEATHS_DETAIL_PREFIX`, read by `DriveBlobDerivativesService::countProcessDeathsOfDetail()`; FAILED at the limit), a died PENDING row resent after `DriveBlobDerivativesService::PROCESS_DEATH_RESEND_SECONDS`; `DriveBlobDerivativesService::retryFailedDerivatives()` behind `DriveDerivativesRetryFailed` (`app:drive:derivatives:retry-failed`, `DriveDerivativesRetryFailed::COMMAND_NAME`, `DriveDerivativesRetryFailed::MAX_LISTED_BLOB_IDS`, `DriveDerivativesRetryFailed::splitOptionValues()`; FAILED rows of the named reasons, also set by hand, back to PENDING); tests: `RasterDecodeTestDriveBlobDerivativesService`, `DrivePictureFixtures::buildJpegClaimingSize()`; Office and text (Unreleased): `DriveBlobDerivativesService::OFFICE_SOURCE_CONTENT_TYPES`, `DriveBlobDerivativesService::isOfficeSourceContentType()`, `DriveBlobDerivativesService::isExcerptSourceContentType()`, `DriveBlobDerivativesService::findSourceFamilyOfBlob()` (`DriveBlobDerivativesService::SOURCE_FAMILIES`: `DriveBlobDerivativesService::SOURCE_FAMILY_PICTURE`, `DriveBlobDerivativesService::SOURCE_FAMILY_PDF`, `DriveBlobDerivativesService::SOURCE_FAMILY_TEXT`, `DriveBlobDerivativesService::SOURCE_FAMILY_OFFICE`), `DriveBlobDerivativesService::findKindsOfSourceFamily()`, `DriveBlobDerivativesService::isOfficePreviewEnabled()` / `DriveBlobDerivativesService::isOfficePreviewSwitchedOn()`, `DriveBlobDerivativesService::getMaxOfficeSourceBytes()`, `DriveBlobDerivativesService::getOfficeQueueDelaySeconds()` (`DriveBlobDerivativesService::DEFAULT_OFFICE_QUEUE_DELAY_SECONDS`, `DriveBlobDerivativesService::OFFICE_PRIORITY_OFFSET`), `deriveClaimedKindsOfOfficeBlob()` (rendition through `DriveBlobDerivativesService::getDriveOfficeRenditionsService()`, `DriveOfficeRenditionsService::findExtensionOfContentType()`, `DriveOfficeRenditionsService::findFailureReasonCodeOfBlob()`, `DriveOfficeRenditionsService::isTransientFailure()`), `deriveClaimedKindsOfPdfObject()` (page 1 of a stored PDF, blob or rendition), `deriveExcerptOfBlob()` / `DriveBlobDerivativesService::buildExcerptOfText()` (`DriveBlobDerivativesService::EXCERPT_SOURCE_BYTES`, `DriveBlobDerivativesService::EXCERPT_CONTENT_TYPE`, `DriveBlobDerivativesService::EXCERPT_TAB_SPACES`, `DriveBlobDerivativesService::getExcerptMaxLines()` / `DriveBlobDerivativesService::getExcerptMaxCharacters()` with `DriveBlobDerivativesService::DEFAULT_EXCERPT_MAX_LINES`, `DriveBlobDerivativesService::DEFAULT_EXCERPT_MAX_CHARACTERS`, `DriveBlobDerivativesService::MAX_EXCERPT_LINES`, `DriveBlobDerivativesService::MAX_EXCERPT_CHARACTERS`), `DriveBlobDerivativesService::backfillDerivatives()` → `DriveBlobDerivativesBackfill` behind `DriveDerivativesBackfill` (`app:drive:derivatives:backfill`, `DriveDerivativesBackfill::COMMAND_NAME`, `DriveDerivativesBackfill::DEFAULT_LIMIT`), `findBlobsWithoutDerivativesOfSourceFamily()`, `requestBackfillOfBlob()`; the retry after an outage: `DriveBlobDerivativesService::retryExhaustedDerivatives()` (FAILED `ATTEMPTS_EXHAUSTED` after `heal.retryPauseHours`, the count after `DriveBlobDerivative::MAINTENANCE_RETRY_DETAIL_PREFIX`), `DriveBlobDerivativesService::markRetriedExhaustedDerivativesFinal()` (`DriveBlobDerivative::FAILURE_RETRIES_EXHAUSTED`), counted in `DriveBlobDerivativesMaintenance::$retriedRows` / `DriveBlobDerivativesMaintenance::$finalRows` |
| `DriveConverterIsolationService` | runs the converter under the strongest isolation available: `findIsolationLevel()`, `findConverterIdentity()` (the runner's `probe`), `runConverter()` → `DriveConverterRun`, `buildConverterCommand()`, `grantConverterGroupAccess()`, `grantConverterGroupTraversalOfAncestors()` (search access, never read, to the job directory's ancestors: a supervised consumer's 0700 scratch), `sweepConverterProcesses()`, `killLeftoverProcessesOfWorkingDirectory()`, `acquireConverterLockInDirectory()` (0600, close-on-exec, no link), `closeStaleConverterJobDirectories()` (a dead worker's job directories, under the lock); the runner's source is `docker/converter-runner/clouddrive-converter-run.c`. The sandbox level (3.1.0, forced in multi-tenant mode): `runConverterInSandbox()` on Core's `IsolatedProcess::createSandboxed()` with a `DriveConverterSandboxRequest`, availability `findSandboxProblem()` (`findWritableMountProblem()`, the seccomp program, `findSandboxRuntimeProblem()`); the seccomp program's source is `docker/sandbox-seccomp/clouddrive-sandbox-seccomp.c`, the pods' profile `docker/seccomp/converter-sandbox.json` (docs/operations.md › Converter isolation › Sandbox) |
| `DriveMalwareScannersService` | picks the scanner `malwareScanner` names; fails closed (only `none` releases unscanned) |
| `DriveProviderMalwareScansService` | a connected drive provider's verdict instead of our scan (F5 `providerMalwareScanMaxBytes`): `recordClaim()`, `findClaimOfBlob()`, `findAcceptedClaimOfBlob()` (size ≤ claim and `MAX_FILE_BYTES`, `isArchiveContent()`), `findScanVerdictOriginOfBlob()` (`OWN_SCAN` / `PROVIDER`), `findStateReasonCodeForCaller()` (a waiting claim never shown); claim VO `DriveProviderMalwareScanClaim`; reached through `DriveBlobsService::getDriveProviderMalwareScansService()`. F5: `DriveUploadsController::applyProviderMalwareScanClaim()` puts the request's field onto `DriveFileWriteFields::$providerMalwareScanMaxBytes` → `DriveFileWrite::$providerMalwareScanMaxBytes` (refusal `DriveReasonCodes::PROVIDER_SCAN_CLAIM_INVALID`); D5 `DriveFileVersionState::$scanVerdictOrigin` |
| `ClamdDriveMalwareScannerService` | the `clamd` scanner: INSTREAM over TCP or a Unix socket, straight from the store |
| `DriveMaintenanceService` | `app:drive:maintain`: system folders (`markUnmarkedSystemFolderNodes()`, `expireSystemFolderFiles()` per folder, `buildSystemFolderSubtreeSql()`), trash and expiry (trashed versions too), retention (never a trashed version), rescans, the 0.4.0 leftovers (`scanReleasedBlobsWithoutScanRecord()`, `MAX_UNRECORDED_BLOB_SCANS_PER_RUN`), blob and upload-attempt sweep, abandoned PENDING blobs (`sweepAbandonedPendingBlobs()`: no version, no working-copy entry, untouched for `unfinishedUploadExpiryHours`), multipart aborts, stale transfers, expired ZIP downloads (`DriveArchivesService::deleteExpiredArchives()`); G4 / G5 / D9: `purgeTrashedNodes()`, `emptyTrash()` (nodes, then trashed versions), `purgeTrashedVersions()`; `purgeVersion(…, $onlyIfTrashed)` and `purgeTrashedVersion()` answer `bool` (deleted or not: a version restored meanwhile stays) |
| `DriveReconcileService` | `app:drive:reconcile`: blobs whose object is missing after a restore; `--verifyContent` also compares size and sha256; counters, progress and summary line in `DriveReconcileReport` (`Reconciles\`) |
| `DriveLegacyImportService` | `app:drive:import-0.9`: a host's 0.9 export into the empty database (checks, left-out rows, one transaction, marker epoch, `--verify`) |
| `DriveObjectImportService` | `app:drive:import-objects`: the blob objects from another store, size and sha256 checked (dry run by HEAD, progress, shards; derived objects source first, counted apart) |
| `DriveStoreProbeService` | `app:drive:store-probe`: results as `DriveStoreProbeResults` of `DriveStoreProbeResult`, versioned buckets counted as `DriveStoreVersionCount` |
| `DriveDoctrineTransportFactory` (`…\Server\Messenger\`) | `drive-doctrine://default?queue_name=<transport>`: Messenger's Doctrine transport on the domain connection, no NOTIFY; `DriveDoctrineTransportFactory::findMaxDeliveries()` (`jobs.maxDeliveries`, else `DriveDoctrineTransportFactory::DEFAULT_MAX_DELIVERIES`), the failed queue `DriveDoctrineTransportFactory::FAILED_QUEUE_NAME` |
| `DriveDoctrineConnection`, `DriveDoctrineTransport`, `DriveDeliveryCountStamp` (`…\Server\Messenger\`) | the delivery count per queue row (`X-Drive-Delivery-Count` header, written at fetch) and the move of a row past `maxDeliveries` to `drive_failed` (`DriveMessageDeliveryLimitExceededException`) |
| `DriveQueueSerializer`, `DriveQueueJsonCodec`, `DriveQueueLegacyRowDecoder` (`…\Server\Messenger\`) | the signed JSON rows (2.0.0): HMAC per queue key (`getCurrentKeyId()`, `getVerifyingKeyIds()`, `buildKeyId()`), `isLegacyRow()`, `findMaxRowBytes()`, `encodeKeepingIdentity()` (a re-sign keeps `uuid`, `originUuid`, `sentAt`), `DriveQueueSerializer::authenticateIdentityOfRow()` (2.0.2: the identity of a row whose signed part verifies whatever its size or added unsigned headers, `DriveQueueSerializer::SIGNED_ROW_HEADER_NAMES`; for the discard, never to run a job); the codec's `MESSAGE_CLASSES` / `STAMP_CLASSES` and `DriveQueueJsonCodec::QUEUE_NAMES_BY_MESSAGE_CLASS` with `DriveQueueJsonCodec::isMessageClassOfQueue()` (the transport refuses a job fetched from another queue); the legacy decoder is the only unserialization (allow-list), used by `app:drive:queue:resign`. Built with `new` in the factory: Symfony decorates container serializers with its own signing |
| `DriveMessageIdentityStamp`, `DriveQueueReceiptStamp` (`…\Server\Messenger\`) | `uuid` / `originUuid` / `sentAt` / `keyId` per send (`forSend()`); the fetch's receipt (queue, row id, lease id), not sendable |
| `DriveIngestDispatchStamp` (`…\Server\Messenger\`, 3.0.0) | the dispatch of an ingest job (`DriveIngestDispatchStamp::DISPATCHED_AT_PATTERN`): the codec moves it to and from the message's `ingestDispatchedAt`; a stamp, not a schema field, so rows of 2.1.0 and of 3.0.0 decode on both releases (test support `Release210DriveQueueJsonCodec`) |
| `DriveIngestWithoutScanStamp` (`…\Server\Messenger\`) | K11's `isScanned` false on an ingest job of a blob without a version (`DriveIngestBlobMessage::$isScanned`): the codec moves it to and from the message only when it is false; a consumer of an earlier release drops it and scans, a row of an earlier release decodes as a scanned job. The job decides by `DriveBlobsService::ingestCompletedBlobOfJobWithScanChoice()` (a non-EXTERNAL space's blob is scanned whatever the job says), sent by `DriveBlobsService::dispatchIngestOfBlobWithoutVersionWithScanChoice()` |
| `DriveQueueWorkerSubscriber` (`…\Server\Messenger\`) | phases to the supervisor, leave checks before the ack (open transaction, `DriveAfterCommitService::hasPending()`, `WorkerStateResetFailedException`, a lease no longer live: `DriveQueueWorkerSubscriber::findLostLeaseRefusal()` (2.0.2, before Symfony's retry); `endConsumer()` → exit 70, also for `messenger:failed:retry`, naming `app:drive:queue:retry-failed`), scratch emptied after each job |
| `DriveDoctrineTransport` (2.0.0 part) | `ack()` / `reject()`: `recordTerminalOutcome()` (lease closed, the ledger written by an ack only; throws when the store fails) **before** `deleteHandledRow()`; a fetched row of a completed lease is deleted (`DriveControlStoreService::isRowOfCompletedLease()`); `send()` to the failed queue and the delivery limit keep the job's identity, and they and a REPEATED_WORKER_DEATH refusal record the failure from the bytes in memory, failing closed (`recordFailureOfEncodedEnvelope()`, `recordFailure()`: no move without the entry); `get()` on `drive_failed` hands out nothing (`logFailedQueueConsumeRefusedOnce()`); `reject()` on `drive_failed` without a receipt (`messenger:failed:remove`) throws `DriveFailedQueueCommandRefusedException` (exit `DriveFailedQueueCommandRefusedException::EXIT_CODE`); a retried failed job reaches the worker without `DriveDoctrineTransport::FAILURE_STAMP_CLASSES`; `hasAgeExemption()` lifts the age limit for a recorded failure; lease fencing (2.0.2): `send()` while a job is in hand needs its live lease, an ack or reject of a lease no longer live throws `DriveQueueLeaseLostException` and deletes nothing |
| `DriveQueueControlEventFile` (`…\Server\Messenger\`), `DriveQueueControlEvent` / `DriveQueueControlEvents` (`…\Server\Queue\`) | the supervisor's terminal events (a kill: `DriveQueueControlEvent::createKill()`, `isAckKill()`, `toLine()` / `fromLine()`) in `<scratchRoot>/<consumer>.control-events` (`DriveQueueControlEventFile::forScratchDirectory()`, `append()`, `readEvents()`, `removeAppliedEvents()`, `DriveQueueControlEventFile::FILE_SUFFIX`), under `flock` |
| `DriveControlStoreService` | the control store `drive_control`: `isAvailable()` (unavailable: `DriveControlStoreService::getUnavailableReasonCode()`, a `DriveControlStoreUnavailableException` in the issues log at once per new reason, else every `DriveControlStoreService::UNAVAILABLE_LOG_INTERVAL_SECONDS`, `writeUnavailableIssue()`; `DriveControlStoreService::findUnavailableReasonWithoutLogging()` for the readiness check; writability: `DriveControlStoreService::findNotWritableReason()`; after a failure at a fetched row `DriveControlStoreService::markUnavailableAfterFailure()`; the row checks `isReplayed()`, `countDeaths()`, `hasAgeExemption()`, `isRowOfCompletedLease()` throw while unavailable (`requireAvailable()`); `DriveControlStoreService::closeLeaseIfWritten()` for a lease whose attach answer was lost, remembered by `DriveQueueConsumerService::rememberPossiblyWrittenLeaseId()` / `DriveQueueConsumerService::closePossiblyWrittenLeases()` / `DriveQueueConsumerService::getPossiblyWrittenLeaseIds()`), `claimLease()` (in memory only: an empty poll writes nothing), `attachMessageToLease()` (inserts the lease with its message under the uuid's lock: a lease row exists only for a fetched message), `closeLease()` (an ack or reject only while the lease is open, else `DriveQueueLeaseLostException`, 2.0.2), `DriveControlStoreService::isLeaseLive()` (the fencing check: the lease id is the token), `recordInReplayLedger()`, `isReplayed()`, `countDeaths()`, `recordDeathOfLease()`, `recordDeathsOfLiveLeasesOfConsumer()`, `reapAbandonedLeases()`, `pruneOldRecords()` (leases in batches, `deleteLeasesInBatches()`, `DriveControlStoreService::LEASE_PRUNE_BATCH_SIZE`, `DriveControlStoreService::MAX_LEASE_PRUNE_BATCHES`; stale heartbeats), `DriveControlStoreService::pruneClosedLeasesWithoutMessage()` (the per-poll leases of 2.0.0: a keyset pass over `lease_id`, run last by `pruneOldRecords()`, a failure logged by `logPruneFailure()`), `applyControlEvent()` / `applyControlEventsOfFile()` (kill records, ACK_KILLED; idempotent by the event uuid), `isRowOfCompletedLease()`, `forgetDeathsOfJob()`, the retry authorizations of `drive_failed` (`recordFailure()` with a `DriveQueueFailure`, `findRetryableFailure()`, `useRetryAuthorization()`, `hasAgeExemption()` (only after a retry, for its window), `discardFailedJob()` (`DriveControlStoreService::LEDGER_OUTCOME_DISCARDED`); `attachMessageToLease()` answers `DriveControlStoreService::ATTACH_RESULT_ATTACHED`, `ATTACH_RESULT_REPLAYED` or `ATTACH_RESULT_HELD_BY_LIVE_LEASE` (an expired lease of the same row whose consumer has no fresh heartbeat is reaped on the spot: `findExpiredLeaseOfRow()`); `pruneOldRecords()` keeps the deaths of an open quarantine; `DriveControlStoreService::RETRY_SCOPE_ANY`, `RETRY_SCOPE_BY_ID`, `FAILURE_REASON_HANDLER_FAILED`, `FAILURE_REASON_DELIVERY_LIMIT`), a late ACK kill corrects a recorded death (`reconcileAckKillOfLease()`), `writeHeartbeat()`, `countLiveConsumers()`, `buildSchemaStatements()` / `applySchema()`, `getConnection()` (3 s connect, `DriveControlStoreService::STATEMENT_TIMEOUT_MILLISECONDS`, `DriveControlStoreService::ENV_PREFIX`), `hasOwnCredentials()`; the connection's `DriveControlStoreService::TRUSTED_SEARCH_PATH` (built-ins as `pg_catalog.*`), set per transaction by `DriveControlStoreConnection` (DBAL `wrapperClass`: every statement in a transaction opened with `DriveControlStoreConnection::TRANSACTION_SETTINGS_SQL`, `runInOwnTransaction()`; no session setting reaches a pooler); the trust boundary `findTrustBoundaryViolation()` over the effective roles of the application connections (2.0.2: `session_user` / `current_user` of `DriveControlStoreService::APPLICATION_CONNECTION_NAMES` (`DriveControlStoreService::APPLICATION_CONNECTION_DEFAULT`, `DriveControlStoreService::APPLICATION_CONNECTION_DIRECT`), opened by `openApplicationConnection()`; same server by `DriveControlStoreService::findServerIdentity()`, `isRoleOfServer()`; another server needs `DriveControlStoreService::SEPARATE_SERVER_ASSERTION_SETTING`; unprovable: `REASON_TRUST_BOUNDARY_UNVERIFIED` thrown) and every role each can act as (`findApplicationRoleViolation()`, `findRoleWideViolation()`, `findRoleViolation()` (tables, columns, the store's sequence), `getApplicationRoleNames()` deprecated, `DriveControlStoreService::FORBIDDEN_TABLE_PRIVILEGES`, `DriveControlStoreService::FORBIDDEN_COLUMN_PRIVILEGES`, rechecked after `DriveControlStoreService::TRUST_RECHECK_SECONDS`), `isSharedCredentialsStage()` (`DriveControlStoreService::DEFAULT_SHARED_CREDENTIALS_STAGES`); attach and close take a transaction lock per message uuid |
| `DriveDoctrineConnection` (2.0.0 part) | size-first fetch under `FOR UPDATE SKIP LOCKED`: a row above `maxRowBytes` is moved by SQL and answered as `DriveDoctrineConnection::OVERSIZED_ROW_KEY`; `DriveDoctrineConnection::REFUSAL_HEADER` (`X-Drive-Refusal`), `DriveDoctrineConnection::moveRawToFailedQueue()`, `DriveDoctrineConnection::releaseFetchedRow()` (a row the control store could not check goes back unhandled, its delivery count as before the fetch), `DriveDoctrineConnection::findRawRows()` (rows as stored, for `all()` / `find()` without decoding) |
| `DriveContentTokensService` (queue key) | `DriveContentTokensService::getQueueSigningKeys()`: the queue's HMAC keys, derived (kind `DriveContentTokensService::KIND_QUEUE`) from `CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS` |
| `DriveMaintenanceService` (queue part) | `DriveMaintenanceService::reapQueueLeasesAndPruneControlStore()` in every `app:drive:maintain`: leases of dead consumers closed as deaths, old ledger, kill and heartbeat rows pruned, closed leases without a message at once; an unavailable store is a line with its reason code (exit 0). The ingest dispatch lock key carries the active database scope: `DriveMaintenanceService::buildIngestDispatchLockKey()`, `DriveMaintenanceService::buildScopeKeyPart()` (16 hex characters of Core's scope prefix; unchanged without a scope) |
| `DriveQueueConsumerService` | the child's side of the supervisor: `reportPhase()`, `recordPredecessorDeathsOnce()` (applies the pending control events first; throws when it cannot), `emptyScratchDirectory()`, `DriveQueueConsumerService::emptyDirectory()`; lease fencing (2.0.2): `DriveQueueConsumerService::assertCurrentLeaseIsLive()` / `DriveQueueConsumerService::assertLeaseOfCurrentJobIsLive()` (a no-op without a job in hand; called by `DriveTransactionsService::runInTransaction()` before its commit, `DriveJobContextTrait::runWithJobClaims()`, `DriveOperationsService::extendLeaseOfCurrentOperation()`, before an ingest releases its version and a rendition is stored, and `DriveDoctrineTransport::send()`) |

**A scanner of your own:** implement `DriveMalwareScanner` (autoconfigured tag; `getScannerName()` is the value of
`malwareScanner`). `DriveStreamingMalwareScanner` reads the store's chunks (no local copy), `DriveSizeLimitedMalwareScanner`
declares a size limit and the local room it needs (above the limit a file is blocked with the scan-limit reason and
rescanned when the limit rises).

**Scan limit (clamd).** `DriveScanLimitsService::findLargestAcceptedFileBytes()` (the largest spaceKinds
`maxFileSizeBytes`, `DriveScanLimitsService::findLargestSpaceKindMaxFileSizeBytes()`, and the spaces' own,
`DriveScanLimitsService::findLargestSpaceOwnMaxFileSizeBytes()`, capped by a tenant's `limits.maxFileBytes`) is what
`ClamdDriveMalwareScannerService::findMaxScannableFileBytes()` takes for each unset clamd size setting
(`ClamdDriveMalwareScannerService::findConfiguredMaxScannableFileBytes()`), capped by the StreamMaxLength clamd takes
(`ClamdDriveMalwareScannerService::probeClamdStreamMaxLengthIfDue()` → `ClamdDriveMalwareScannerService::findClamdStreamMaxLengthBytes()`
→ `ClamdDriveMalwareScannerService::probeStreamMaxLength()`: `zINSTREAM` plus one chunk length without data, clamd refuses a length above
its quota at once, `ClamdDriveMalwareScannerService::interpretStreamProbeReply()`). The wait for clamd is
`ClamdDriveMalwareScannerService::findScanTimeoutSeconds()` (at least `ClamdDriveMalwareScannerService::findMaxScanTimeSeconds()` + 60).
`ClamdDriveMalwareScannerService::findScanLimitProblem()` feeds L1 `scanLimitProblem`
(`DriveServiceStatusController::collectStatusWithScanLimitProbe()` with the probe; `collectStatus()`, as `/metrics` reads
it, without); L2 `maxScannableFileBytes`.
Constants: `ClamdDriveMalwareScannerService::SIZE_LIMIT_SETTING_NAMES` (the three size settings, each read by
`ClamdDriveMalwareScannerService::findSizeLimitSettingBytes()`), `ClamdDriveMalwareScannerService::STREAM_PROBE_REPLY_MICROSECONDS`
(the wait for a refusal), `ClamdDriveMalwareScannerService::STREAM_PROBE_PRECISION_BYTES` (the step of the search),
`ClamdDriveMalwareScannerService::STREAM_PROBE_CACHE_SECONDS` (a probe reused that long per process),
`ClamdDriveMalwareScannerService::MAX_INSTREAM_CHUNK_LENGTH` (the largest length one probe announces),
`ClamdDriveMalwareScannerService::DEFAULT_MAX_SCAN_TIME_SECONDS` and `ClamdDriveMalwareScannerService::SCAN_TIMEOUT_MARGIN_SECONDS`.
`DriveMaintenanceService::rescanBlobsBlockedByScanLimitNow()` is `app:drive:scan:rescan-blocked-by-scan-limit`
(`DriveScanRescanBlockedByScanLimit`).

## Tenants (3.0.0, `src/Modules/CloudDriveServer/Tenants/` unless named)

| Class | Role |
|---|---|
| `DriveTenantRegistryLoader` | reads the tenant file (`CLOUDDRIVE_SERVER_TENANTS_FILE`, `isMultiTenantMode()`), checks every entry, binds secrets by fingerprint, reloads on digest change, keeps a previous generation only while it obeys the rules across entries (`retainPreviousGenerations()`); plain PHP (the gateway's `admit` pool runs it) |
| `DriveTenantRegistry`, `DriveTenants`, `DriveTenant`, `DriveTenantPlatform`, `DriveTenantSkippedEntry`, `DriveTenantSkippedEntries` | the loaded registry: served tenants, skipped entries with reasons, the platform block |
| `DriveTenantHost`, `DriveTenantHosts`, `DriveTenantCredential`, `DriveTenantCredentials`, `DriveTenantCredentialMatch`, `DriveTenantContextKey`, `DriveTenantContextKeys` | hosts with their credential hashes (NORMAL, READ_ONLY, TRANSFER) and context public keys |
| `DriveTenantShare`, `DriveTenantShares`, `DriveTenantLimits`, `DriveTenantSettingsAllowlist`, `DriveServerSettings` | shares per queue and web, limits, the allowlisted settings overlay read through `DriveServerSettings::get()` |
| `DriveTenantSecretFiles`, `DriveTenantFingerprints` | the secret directory (digests, verified reads) and the HMAC fingerprints (`DriveTenantRegistryLoader::RESOURCE_FINGERPRINT_NAMES`; `DriveTenantFingerprints::buildDirectDatabaseFingerprint()`); the direct host's identity check `DriveTenantContextService::DIRECT_HOST_CONNECT_TIMEOUT_SECONDS` |
| `DriveTenantStoragePrefix` | the tenant's key prefix in its bucket (`storage/prefix`, optional): `DriveTenantStoragePrefix::findProblem()` (refused: `DriveTenantRegistryLoader::REASON_INVALID_STORAGE_PREFIX`), `DriveTenantStoragePrefix::normalize()`; part of the bucket fingerprint, applied by `DriveBlobsService::getObjectStorageSettings()` |
| `DriveTenantDatabaseConnectionProvider` | Core's `DatabaseScopeConnectionProviderInterface`: the tenant's pooled and direct connection values |
| `DriveTenantQueueSelector`, `DriveTenantQueueState`, `DriveTenantQueueStates`, `DriveTenantAdmission` | the selection of the next tenant to ask (reserved first, then least recently served) and one admission of it |
| `DriveTenantBreakerState`, `DriveTenantRegistrySharedState` | a breaker's state; the registry shared between the processes of a pod |
| `DriveTenantContextService` (`…\Services\Server\`) | the active tenant: `enterTenant()` / `leaveTenant()` (Core scope, worker state reset, issues context), `requireActiveTenant()`, `buildCacheKey()`, secret values, scratch reservations (`reserveScratchBytes()`), the refused environment |
| `DriveTenantBreakerService` (`…\Services\Server\`) | the breaker per tenant in the control store, mirrored in process and cache; `recordFailure()`, `recordProbe()`; a failed store read is remembered (`DriveControlStoreService::rememberReadFailure()`, `DriveControlStoreService::isReadFailureRemembered()`, then one caller reads again (`DriveControlStoreService::beginStoreRead()`, `DriveControlStoreService::noteStoreReadSucceeded()`, `DriveControlStoreService::READ_RECOVERY_SECONDS`, `DriveControlStoreService::READ_RECOVERY_KEY`, `DriveControlStoreService::READ_PROBE_LOCK_KEY`); the enter's tenant statements are bounded (`DriveTenantContextService::TENANT_STATEMENT_TIMEOUT_MILLISECONDS`) and only its claim and the trust check's questions to the store are reported as platform time (`DriveTenantContextService::setControlStoreTimeReporter()`, passed on to `DriveControlStoreService::findTenantTrustBoundaryViolation()`); a trust check whose own connection fails is the tenant's cause (`DriveControlStoreUnavailableException::$isApplicationConnectionFailure`), `DriveControlStoreService::READ_FAILURE_MEMO_SECONDS`, `DriveControlStoreService::READ_FAILURE_MEMO_KEY`); a store that cannot confirm a tenant is `DriveTenantUnavailableException::forPlatformCause()` (`DriveTenantUnavailableException::$isPlatformCause`, no breaker), a verified identity served stale (`DriveTenantContextService::buildDatabaseIdentityMemoKey()`); a fetch whose tenant time adds up past the deadline closes as a stall (`DriveControlStoreService::closeTenantAdmissionAsStall()`); so does an admission that expired before the attach while the tenant's own time was the larger share, once per admission (`DriveDoctrineTransport::EXPIRED_ADMISSION_TENANT_SHARE`); kill events are charged by `DriveControlStoreService::endTenantAdmission()` (once per admission, `DriveControlStoreService::ADMISSION_END_RETENTION_SECONDS`) |
| `DriveTenantRequestSubscriber` (`…\CloudDrive\Security\`) | resolves the credential's tenant before the gateway binds, enters it, leaves it at terminate |
| `DriveTenantCommandSubscriber`, `DriveTenantsProbe`, `DriveTenantsFingerprint`, `DriveTenantsCheck`, `DriveTenantsBreakerReset`, `DriveTenantsQueueUnpause` (`src/Symfony/Commands/CloudDrive/`) | `app:drive:tenants:check <file>` (3.15.3) loads a tenant file with the loader's rules and prints the entries it would serve and skip (exit 1 on a skip or a file that does not load; the lines of `DriveTenantRegistryLoader::buildLoadWarningLines()`, which every skipping load also logs as WARNING once per pod); a read-only probe exits `DriveTenantsProbe::EXIT_CODE_READ_ONLY` (breaker closed, backoff kept); `app:drive:tenants:queue-unpause` lifts a quarantine (`DriveControlStoreService::liftTenantQueuePause()`); `--tenant` / `--all-tenants` / `--parallel` of the drive commands (`PLATFORM_COMMANDS` enter none; `DriveTenantCommandSubscriber::findChildTimeoutSeconds()` (at least `DriveTenantCommandSubscriber::MIN_MAINTENANCE_CHILD_SECONDS`, whole waves of `--parallel`: `DriveTenantCommandSubscriber::findMaintenanceRoundSeconds()` with `DriveTenantCommandSubscriber::MAINTENANCE_SCHEDULING_OVERHEAD_SECONDS`; the order rotated by `findMaintenanceRoundNumber()` from `DriveControlStoreService::advanceMaintenanceRoundNumber()`), `DriveTenantCommandSubscriber::buildChildArguments()`); `app:drive:tenants:probe` (the prober loop: half-open probes of open breakers, hints via `DriveDoctrineConnection::findNextDueAtOfQueue()` (its index built CONCURRENTLY by `DriveDoctrineConnection::ensureDeliveredIndex()` on a direct connection of its own (`DriveDoctrineConnection::openDirectConnectionOfActiveScope()`, `DriveDoctrineConnection::DIRECT_CONNECT_TIMEOUT_SECONDS`; a wait past the lock timeout is `DriveDoctrineConnection::SQLSTATE_LOCK_NOT_AVAILABLE`), waiting at most `DriveDoctrineConnection::DELIVERED_INDEX_LOCK_TIMEOUT_SECONDS`) / `DriveDoctrineConnection::buildNextDueAtQuery()`, index `DriveDoctrineConnection::DELIVERED_INDEX_NAME` from `DriveDoctrineConnection::buildDeliveredIndexStatement()`); `app:drive:tenants:fingerprint` (an entry's fingerprints); `app:drive:tenants:breaker-reset` (closes a breaker); a tenant skipped by `--all-tenants` names an open breaker only when the store holds one, an unreadable store with its failure (`DriveTenantCommandSubscriber::findTenantBreakerState()`, `DriveTenantBreakerState::createUnread()`, `DriveTenantBreakerState::isUnread()`, `DriveTenantBreakerState::$unreadReason`, redacted by `DriveTenantBreakerService::describeReadFailure()`) |
| `DriveTenantIsolationException`, `DriveTenantUnavailableException` (`src/Modules/CloudDriveServer/Exceptions/`) | an access outside the active tenant (the process or request ends); 503 `TENANT_UNAVAILABLE` |

Tenant parts of other classes:

- Credentials and routes: `DriveServiceCredentials::resolveAuthorizationHeader()` (credential → tenant, host, kind; the
  platform credential), `DriveServiceCredentials::AUTHORIZATION_PATTERN`; single-tenant entries `DriveServiceCredentialEntry`
  / `DriveServiceCredentialEntries` (`CLOUDDRIVE_SERVER_API_KEYS`); `DriveCallClaims::$tenantId`,
  `DriveCallClaims::CREDENTIAL_TRANSFER`, `DriveCallClaims::CREDENTIAL_KINDS`; `DriveRoute::$platformCredential` (L4
  takes the platform credential, enters no tenant); `DriveRequestSubscriber::isTenantPath()`,
  `DriveRequestSubscriber::assertCredentialOfActiveTenant()` (every route checks the credential's tenant is the active
  one), `DriveRequestSubscriber::TRANSFER_CREDENTIAL_PATH_PREFIX`, `DriveRequestSubscriber::METRICS_PATH`,
  `DriveRequestSubscriber::ATTRIBUTE_TENANT_UNAVAILABLE`; reason codes `DriveReasonCodes::TENANT_UNAVAILABLE`,
  `DriveReasonCodes::TRANSFER_CREDENTIAL`.
- Gateway: `DriveGatewayAdmission::admitRequest()` (the `admit` pool's decision: `DriveGatewayAdmissionResult`, the
  platform credential for `DriveGatewayAdmission::METRICS_PATH` only, `DriveGatewayAdmission::REFUSAL_TENANT_UNAVAILABLE`),
  `DriveAdmissionTenantShares` (the web shares for the `admit` pool), `DriveAdmissionSlotFile::isWithinTenantShare()`,
  `DriveAdmissionSlotRecords::countHeldByTenant()`, `DriveAdmissionSlotRecords::countInState()`, `DriveTenantRequestRate`
  (APCu per pod, three budgets counted apart: `DriveTenantRequestRate::BUDGET_INTERACTIVE` `requestsPerMinute`,
  `DriveTenantRequestRate::BUDGET_BACKGROUND` `backgroundRequestsPerMinute`, `DriveTenantRequestRate::BUDGET_PREVIEW`
  `previewRequestsPerMinute` (default `DriveTenantRequestRate::DEFAULT_PREVIEW_REQUESTS_PER_MINUTE`); the budget of a
  request `DriveTenantRequestRate::findBudgetOfServerParameters()` (the preview lane and E3
  `DriveTenantRequestRate::DELIVERY_ISSUE_PATH` sent as `preview`), its limit
  `DriveTenantRequestRate::findRequestsPerMinuteOfBudget()`, `DriveTenantRequestRate::countAndCheckOfBudget()`; a
  request refused for its rate, no free slot or an unusable slot file is not counted (`DriveTenantRequestRate::giveBack()`;
  `DriveTenantRequestRate::findCountOfMinute()`, `DriveTenantRequestRate::buildCounterKey()`;
  `DriveTenantLimits::$backgroundRequestsPerMinute`, `DriveTenantLimits::$previewRequestsPerMinute`). A tenant past a budget of the minute is refused
  `DriveGatewayAdmission::REFUSAL_REQUEST_RATE` with `DriveGatewayAdmissionResult::$retryAfterSeconds`
  (`DriveTenantRequestRate::findSecondsUntilNextMinute()`, sent as `X-Drive-Retry-After`): nginx answers 429
  `REQUEST_RATE_EXCEEDED` with `Retry-After` and `X-Drive-Refusal: rate`; no free slot is 429 `TOO_MANY_REQUESTS`
  with `X-Drive-Refusal: slots`.
- Restore grants of many blobs (I14B): `DriveContentGrantsService::createWorkspaceRestoreGrants()` (the right once,
  the blobs in one query), `DriveWorkingCopiesController::createDriveRestoreGrants()`,
  `DriveWorkingCopiesController::MAX_RESTORE_GRANTS`, `DriveRestoreGrants` (`DriveRestoreGrants::findByDriveBlobId()`),
  `DriveRestoreGrantsRequestDto`, `DriveRestoreGrantsResponseDto` (`refusedDriveBlobIds`).
- Tokens: `DriveContentTokensService::TENANT_CLAIM` (`tn`), `DriveContentTokensService::PLATFORM_SECRET_FILE`
  (`token-signing-keys`, keys derived per kind and tenant).
- Store and limits: `DriveBlobsService::getObjectStorageSettings()` (the active tenant's bucket),
  `DriveSpace::getEffectiveMaxFileSizeBytes()` (capped by `limits.maxFileBytes`).
- Scans: `DriveMalwareScannersService::markConsumedTransports()` (set at worker start),
  `DriveMalwareScannersService::buildStoredScanDetail()` (outcome only), `DriveMalwareScannersService::SCAN_OUTSIDE_CONSUMER_DETAIL`;
  `DriveVersionsService::queueRescanOfBlob()` (D3 in multi-tenant mode).
- Metrics: `DriveMetricsController::buildPlatformLines()` (the platform view).
- Control store: `DriveControlStoreService::MULTI_TENANT_TABLE_NAMES`, `DriveControlStoreService::getRequiredTableNames()`,
  `DriveControlStoreService::findTenantTrustBoundaryViolation()` (a tenant's roles against the store, at its first
  enter), `DriveControlStoreService::claimTenantDatabaseIdentity()` / `DriveControlStoreService::TENANT_DATABASE_MOVED_SUFFIX`,
  `DriveControlStoreService::findTenantQueueStates()`, `DriveControlStoreService::closeTenantAdmission()`,
  `DriveControlStoreService::noteTenantQueueWork()` / `DriveControlStoreService::noteTenantQueueEmpty()` (work hints),
  `DriveControlStoreService::QUEUE_QUARANTINE_DEATHS` first deaths of different jobs (3.7.1: `recordDeathOfLease()` counts a job's repeat deaths for no tenant) within `DriveControlStoreService::getQueueQuarantineWindowSeconds()`
  (3 × (handle deadline + `DriveControlStoreService::QUEUE_QUARANTINE_DEATH_MARGIN_SECONDS`) + `DriveControlStoreService::QUEUE_QUARANTINE_WINDOW_EXTRA_SECONDS`) pause a
  tenant's queue for `DriveControlStoreService::QUEUE_QUARANTINE_SECONDS` (tables `tenant_queue_deaths`,
  `tenant_queue_pauses`), breakers
  `DriveControlStoreService::findTenantBreakerState()`, `DriveControlStoreService::findOpenBreakerTenantIds()`,
  `DriveControlStoreService::recordTenantBreakerFailure()`, `DriveControlStoreService::recordTenantBreakerProbe()`,
  `DriveControlStoreService::buildProbeBackoffExpression()` (exponent capped at `DriveControlStoreService::MAX_PROBE_BACKOFF_EXPONENT`);
  `DriveControlStoreApply` (`app:drive:control-store:apply`, the platform's bootstrap with the store's role).
- Admission and queue facts: `DriveControlStoreService::measureLiveConsumers()` (fresh heartbeats plus the asking
  consumer; throws when unreadable), `DriveControlStoreService::findPausedTenantIdsOfQueue()` (quarantine pauses),
  `DriveControlStoreService::ATTACH_RESULT_ADMISSION_EXPIRED` (the admission turned into the lease only while valid);
  hints name their tenant (`DriveControlStoreService::noteTenantQueueEmpty()`, `noteTenantQueueWork()`), a failed one
  is counted by `DriveControlStoreService::recordBookkeepingFailure()` (`DriveControlStoreService::BOOKKEEPING_HINT_EMPTY`,
  `DriveControlStoreService::BOOKKEEPING_HINT_WORK`; read by `DriveControlStoreService::findBookkeepingFailureCounts()`
  as `DriveTenantBookkeepingFailureCounts` of `DriveTenantBookkeepingFailureCount`).
- Transport: `DriveDoctrineConnection::bindToActiveScope()` (the active scope's connection, single-tenant too: never a
  connection of the scope the transport was created in),
  `DriveDoctrineConnection::findNextAvailableAt()` (the earliest due time, a lower bound in two one-row index lookups, incl.
  redeliveries of dead consumers, `DriveDoctrineTransportFactory::DEFAULT_REDELIVER_TIMEOUT_SECONDS`),
  `DriveDoctrineTransportFactory::UNBOUND_HOST` (the placeholder before a tenant is entered),
  `DriveQueueReceiptStamp::$tenantId` (a fetched job is acked in the tenant it came from).

## Messages and handlers (`src/Domain/CloudDrive/MessageHandlers/`)

| Message → handler | Transport |
|---|---|
| `DriveIngestVersionMessage` → `DriveIngestVersionHandler` | `drive_ingest`; stamped to `drive_ingest_bulk` when `isBulk` |
| `DriveDeriveTextMessage` → `DriveDeriveTextHandler` | `drive_derive`: the text of a blob for the content index (`DriveDocumentTextService::deriveTextOfBlob()`) |
| `DriveIndexTaskMessage` → `DriveIndexTaskHandler` | `drive_index`: one content index task (`DriveContentIndexService::runTaskById()`) |
| `DriveOfficeRenditionMessage` → `DriveOfficeRenditionHandler` | `drive_render` |
| `DriveDeriveBlobMessage` → `DriveDeriveBlobHandler` | `drive_render` (3.5.0): the previews of one blob (`DriveBlobDerivativesService::deriveBlob()`), sent after a release and by the maintenance |
| `DriveSpaceTransferMessage` → `DriveSpaceTransferHandler` | `drive_transfer` (setting `asyncTransfer`) |
| `DriveIngestBlobMessage` → `DriveIngestBlobHandler` | `drive_ingest` (3.0.0): the scan of a completed blob of K11 in multi-tenant mode (`DriveBlobsService::ingestCompletedBlobOfJobWithScanChoice()`, with `DriveIngestBlobMessage::$isScanned`; `DriveBlobsService::ingestCompletedBlobOfJob()` scans always), sent once while one waits by `DriveBlobsService::dispatchIngestOfBlobWithoutVersionWithScanChoice()` (K11) or `DriveBlobsService::dispatchIngestOfBlobWithoutVersion()` (scanned; the maintenance's rescan of a SCAN_FAILED blob); the message carries its dispatch's stamp (`DriveIngestBlobMessage::$ingestDispatchedAt`, `DriveIngestVersionMessage::$ingestDispatchedAt`, read by `DriveBlobsService::findIngestDispatchedAt()`) and `DriveBlobsService::markIngestHandled()` completes only that dispatch; every scratch download through `DriveBlobsService::copyObjectToFileUpTo()` (checked writes, one byte past the checked size; multi-tenant only from stores with ranged reads, `DriveBlobsService::throwUnlessWholeObjectCopyAllowed()`) (K11, and the maintenance for a SCAN_FAILED blob without a version); a job that fails on the way leaves the blob SCAN_FAILED (`DriveBlobsService::markIngestFailedForRetry()`), or is thrown for Messenger's retry when that cannot be written. `scanWaitSeconds` (K11, F5, F7, multi-tenant): `DriveOperationsService::completeCurrentOperationAndCommit()` stores the operation's result with the job and commits both first (`DriveOperationsService::isCurrentOperationCompleted()`: the answer then stores nothing again), `DriveBlobsService::waitForIngestOfBlob()` polls (`DriveBlobsService::SCAN_WAIT_POLL_MICROSECONDS`) up to `DriveBlobsService::MAX_SCAN_WAIT_SECONDS`, `DriveUploadsController::waitForScanOfWrittenFile()` reads the written file again |

`DriveJobContextTrait`: a job carries `principalKey`, `onBehalfOfPrincipalKey` and `audience` from the enqueueing call
and runs as SYSTEM (rights were checked at enqueue). Failed messages land in `drive_failed`.

`DriveQueueMessageInterface`: the messages (`DriveIngestVersionMessage`, `DriveIngestBlobMessage`, `DriveOfficeRenditionMessage`,
`DriveSpaceTransferMessage`, `DriveDeriveBlobMessage`) declare their row schema with `getQueueSchema()` (2.0.0); a new message of a
`drive-doctrine://` transport implements it and joins `DriveQueueJsonCodec::MESSAGE_CLASSES`.

## Entities and value objects (`src/Domain/CloudDrive/Entities/Server/`)

Content index (`ContentIndex/`): `DriveContentIndexSettings` (`contentIndex` settings, `findPlaceRule()`, `findDepth()`,
`getEmbeddingProfileKey()`, `buildCollectionName()`; throughput 3.10.0: `DriveContentIndexSettings::$maxSecondsPerTaskRun` (`DriveContentIndexSettings::DEFAULT_MAX_SECONDS_PER_TASK_RUN`), `DriveContentIndexSettings::$isFactsFirst`, `DriveContentIndexSettings::$isFreshFirst`, `DriveContentIndexSettings::$freshHours` (`DriveContentIndexSettings::DEFAULT_FRESH_HOURS`), `DriveContentIndexSettings::$isVectorReuseEnabled`, `DriveContentIndexSettings::$maxDenseChunksPerFile` (`DriveContentIndexSettings::DEFAULT_MAX_DENSE_PASSAGES_PER_FILE`, `DriveContentIndexSettings::isDenseChunk()`)), `DriveIndexDepthRule` / `DriveIndexDepthRules` (the place rules),
`DriveIndexTask` / `DriveIndexTasks` (entity, table `DriveIndexTasks`), `DriveIndexTaskCounts`, `DriveIndexPoint` /
`DriveIndexPoints`, `DriveIndexPointPayload`, `DriveSparseVector`, `DriveIndexQuery`, `DriveIndexHit` / `DriveIndexHits`
(the adapter's points and hits), `DriveTextChunk` / `DriveTextChunks` (the passages), `DriveDocumentText` (failures in a row: `DriveDocumentText::$failedExtractionCount`, `DriveDocumentText::$failedAt`, `DriveDocumentText::isFailedExtraction()`, `DriveDocumentText::countFailedExtractions()`),
`DriveContentSearchHit` / `DriveContentSearchHits`, `DriveContentSearchPage`, OCR: `DriveOcrSettings`, `DriveOcrResult`, `DriveDocumentTextBackfill`; captions (`Captions/`): `DriveBlobCaption` (`DriveBlobCaption::sanitize()`, `DriveBlobCaption::toStoredJson()`, `DriveBlobCaption::fromStoredJson()`), `DriveBlobCaptions`, `DriveCaptionCandidate` / `DriveCaptionCandidates`, `DriveCaptionSettings`; `DriveQueryEmbedding` (a query vector or
why the meaning was skipped). Engine and embedder
(`Services/Server/ContentIndex/`): `DriveContentIndex` (contract), `DriveQdrantContentIndex` (tenant must-condition
first in every filter, `fuseRankings()` drops foreign hits; implements `DriveIndexPointReader`: stored points with their dense vector, and `DriveCollectionInspector`: `findCollectionDenseDimensions()`, null for a missing collection, so the maintenance provisions it), `DriveNoContentIndex`, `DriveContentIndexUnavailableException` (`isTimeout`, `isTimeoutThrowable()`, `withTimeoutReason()`),
`DriveTextEmbedder` (contract), `DriveOpenAiCompatibleTextEmbedder`, `DriveFakeTextEmbedder` (tests),
`DriveSparseTextEncoder`, `DriveTextChunker`.

CPU embedder and search lane (3.5.1): the settings `DriveContentIndexSettings::$embedderBatchSize` (default
`DriveContentIndexSettings::DEFAULT_EMBEDDER_BATCH_SIZE`, 8), `DriveContentIndexSettings::$embedderTimeoutSeconds`
(explicit when `DriveContentIndexSettings::$isEmbedderTimeoutSet`, else `DriveContentIndexSettings::deriveEmbedderTimeoutSeconds()`:
`DriveContentIndexSettings::DERIVED_EMBEDDER_TIMEOUT_SECONDS_PER_PASSAGE` per passage, at least
`DriveContentIndexSettings::MIN_DERIVED_EMBEDDER_TIMEOUT_SECONDS`), `DriveContentIndexSettings::$embedderMaxBatchSeconds`
(`DriveContentIndexSettings::DEFAULT_MAX_BATCH_SECONDS`), `DriveContentIndexSettings::$maxPassagesPerTaskRun`
(`DriveContentIndexSettings::DEFAULT_MAX_PASSAGES_PER_TASK_RUN`), `DriveContentIndexSettings::$queryEmbedderTimeoutSeconds`
(`DriveContentIndexSettings::DEFAULT_QUERY_EMBEDDER_TIMEOUT_SECONDS`), `DriveContentIndexSettings::$meaningDeadlineMilliseconds`
(`DriveContentIndexSettings::DEFAULT_MEANING_DEADLINE_MILLISECONDS`), `DriveContentIndexSettings::$factsMeaningScoreFloor`
(`DriveContentIndexSettings::DEFAULT_FACTS_MEANING_SCORE_FLOOR`); the query embedder
`DriveContentIndexSettings::EMBEDDER_QUERY_URL_ENV_NAME` through `DriveContentIndexSettings::findQueryEmbedderUrl()`.
Index batches: `DriveContentIndexService::embedTextsInBatches()`, `DriveContentIndexService::findBatchSizeForTime()`
(rate kept per embedder across files and tenants: `DriveContentIndexService::findKnownSecondsPerPassage()`,
`DriveContentIndexService::rememberSecondsPerPassage()`; the 3.5.1 per-tenant keys `DriveContentIndexService::EMBEDDER_RATE_CACHE_SECONDS` /
`DriveContentIndexService::EMBEDDER_RATE_CACHE_KEY_PREFIX` are no longer written), `DriveContentIndexService::embedBatchRetryingInHalvesOnTimeout()`
on `DriveContentIndexUnavailableException::$isTimeout` (`DriveContentIndexUnavailableException::isTimeoutThrowable()`, `DriveContentIndexUnavailableException::withTimeoutReason()`);
a sliced file's next job `DriveIndexTasksService::requeueTask()`. Query vectors:
`DriveContentIndexService::embedQueryWithinDeadline()` → `DriveQueryEmbedding` (`DriveQueryEmbedding::withVector()`,
`DriveQueryEmbedding::skipped()`, `DriveQueryEmbedding::isSkipped()`, `DriveQueryEmbedding::SKIPPED_REASON_DEADLINE`,
`DriveQueryEmbedding::SKIPPED_REASON_EMBEDDER_UNAVAILABLE`); a miss skips the same query for
`DriveContentIndexService::QUERY_SKIP_CACHE_SECONDS` (`DriveContentIndexService::QUERY_SKIP_CACHE_KEY_PREFIX`); the page
says so in `DriveContentSearchPage::$meaningSkipped` and `DriveContentSearchPage::$meaningSkippedReason`. Matches: the
query's words through `DriveSparseTextEncoder::encodeQuery()` without `DriveSparseTextEncoder::QUERY_STOP_WORDS`
(`DriveSparseTextEncoder::encodeTokens()` is the shared encoder), `DriveContentSearchService::findMatchedBy()`,
`DriveContentSearchService::findMatchedPart()` (`DriveContentSearchHit::$matchedPart`:
`DriveContentSearchHit::MATCHED_PART_PASSAGE`, `DriveContentSearchHit::MATCHED_PART_DESCRIPTION`),
`DriveContentSearchService::isFactsMeaningOnlyHit()` (on `DriveIndexHit::$denseScore`), the match line
`DriveSearchService::buildDescriptionMatchLine()`.

Ranking and quality cut (3.8.0): `DriveContentSearchService::searchContentPage()` (with `$includeBelowCut`) ranks the
names first (never waiting for the index), queries the index below the folder (`DriveIndexQuery::$belowFolderNodeId`,
the points' `ancestorNodeIds`), counts per hit which content words it holds (`DriveContentIndex::findTermCountsOfNodes()`,
words from `DriveSparseTextEncoder::findQueryContentTokens()`, `DriveContentSearchService::findWordCoverage()`), sets
`DriveContentSearchHit::$rankClass` by `DriveContentSearchService::findRankClass()` (`DriveContentSearchHit::RANK_CLASSES`:
`DriveContentSearchHit::RANK_CLASS_EXACT_NAME`, `DriveContentSearchHit::RANK_CLASS_NAME_PREFIX`,
`DriveContentSearchHit::RANK_CLASS_PHRASE`, `DriveContentSearchHit::RANK_CLASS_ALL_WORDS`,
`DriveContentSearchHit::RANK_CLASS_MEANING`, `DriveContentSearchHit::RANK_CLASS_SOME_WORDS`), marks weak hits
(`DriveContentSearchService::markHitsBelowQualityCut()` over `DriveContentSearchCandidates` of `DriveContentSearchCandidate` (`DriveContentSearchCandidate::create()`, `DriveContentSearchCandidates::fromCandidates()`: hit, index hit, word coverage), `DriveContentSearchHit::$isBelowCut`; settings
`DriveContentIndexSettings::$isQualityCutEnabled`, `DriveContentIndexSettings::$meaningMinScore`,
`DriveContentIndexSettings::$meaningRelativeMargin`, `DriveContentIndexSettings::$minWordCoverage`,
`DriveContentIndexSettings::$maxWordCoverageGap`, defaults `DriveContentIndexSettings::DEFAULT_MEANING_MIN_SCORE`,
`DriveContentIndexSettings::DEFAULT_MEANING_RELATIVE_MARGIN`, `DriveContentIndexSettings::DEFAULT_MIN_WORD_COVERAGE`,
`DriveContentIndexSettings::DEFAULT_MAX_WORD_COVERAGE_GAP`; the engine floor `DriveContentIndexSettings::DEFAULT_DENSE_SCORE_THRESHOLD`,
the query instruction `DriveContentIndexSettings::DEFAULT_QUERY_PREFIX`), counts them (`DriveContentSearchPage::$isQualityCutApplied`,
`DriveContentSearchPage::$belowCutCount`), reads the page's passages in one parallel round
(`DriveContentSearchService::addPassagesOfPage()`, `DriveDocumentTextService::findTextsOfBlobs()` → `DriveBlobDocumentTexts` of `DriveBlobDocumentText` (`DriveBlobDocumentText::create()`, `DriveBlobDocumentTexts::findTextOfBlob()`)), cut at word
boundaries (`DriveDocumentText::PASSAGE_WORD_REACH_CHARACTERS`) with page kind (`DriveContentSearchService::findPageKind()`,
`DriveContentSearchHit::$pageKind`: `DriveContentSearchHit::PAGE_KIND_PAGE`, `DriveContentSearchHit::PAGE_KIND_SLIDE`,
`DriveContentSearchHit::PAGE_KIND_SHEET`) and line (`DriveDocumentText::findLineOfOffset()`, `DriveContentSearchHit::$line`),
and logs a slow search (`DriveContentSearchService::SLOW_SEARCH_MILLISECONDS`, `DriveContentSearchService::logPhaseTimings()`,
`DriveContentSearchService::findElapsedMilliseconds()`,
`DriveContentSearchPage::$phaseTimings`, `DriveContentSearchPage::$queryTokens`). From 3.16.1 the passages are bounded:
`DriveDocumentTextService::findTextsOfBlobsWithinDeadline()` reads each stored text up to
`DriveContentSearchService::findPassageTextMaxBytes()` (`search.passageTextMaxBytes`, default
`DriveContentSearchService::DEFAULT_PASSAGE_TEXT_MAX_BYTES`) by ranged GETs of presigned URLs (valid
`DriveDocumentTextService::TEXT_READ_URL_SECONDS`, at most `DriveDocumentTextService::MAX_PARALLEL_TEXT_READS`
connections, all in flight at once, each on its own connection over HTTP/1.1 unless `search.passageReadHttpVersion`
says otherwise: `DriveDocumentTextService::findTextReadHttpVersion()`,
`DriveDocumentTextService::DEFAULT_PASSAGE_READ_HTTP_VERSION`, `DriveDocumentTextService::PASSAGE_READ_HTTP_VERSION_OF_STORE`; a store without HTTP URLs one text after another) until the passages' deadline
(`DriveContentSearchService::findPassagesBudgetMilliseconds()`, default
`DriveContentSearchService::DEFAULT_PASSAGES_BUDGET_MILLISECONDS`); a read still running then is cancelled and its blob
listed in `DriveBlobDocumentTexts::$notReadInTimeBlobIds` (`DriveBlobDocumentTexts::isTextOfBlobNotReadInTime()`). A cut
read decodes by `DriveDocumentText::fromStoredJsonPrefix()` (head fields within `DriveDocumentText::MAX_STORED_JSON_HEAD_BYTES`,
the cut trimmed by at most `DriveDocumentText::MAX_CUT_TRIM_BYTES`; `DriveDocumentText::$isCutByReadCap`,
`DriveDocumentText::holdsTextRange()`). A hit without its passage carries `DriveContentSearchHit::$passageOmittedReason`
(`DriveContentSearchHit::PASSAGE_OMITTED_REASON_BUDGET`, `DriveContentSearchHit::PASSAGE_OMITTED_REASON_READ_CAP`,
`DriveContentSearchHit::PASSAGE_OMITTED_REASON_PAGE_LIMIT`; `DriveContentSearchService::markPassagesOmitted()`,
`DriveContentSearchService::findBlobsOfPassageHits()`), answered on the server's list item
(`DriveNodeListItem::$passageOmittedReason` of `Server\Nodes`). **Passage windows (3.20.0):** the index lays out where
each passage lies in the stored JSON (`DriveDocumentTextService::findTextOfBlob()` keeps the bytes,
`DriveDocumentText::rememberStoredJson()`, `DriveDocumentText::findPassageWindowsOfChunks()` → `DriveTextPassageWindows`
of `DriveTextPassageWindow`, `DriveTextPassageWindows::findWindowOfChunk()`; one pass per page in steps of
`DriveDocumentText::MAX_CHARACTERS_PER_LAYOUT_STEP`, each page checked against the stored bytes encoded with `DriveDocumentText::STORED_JSON_FLAGS`) and writes it on the point
(`DriveIndexPointPayload::setPassageWindow()`, `DriveIndexPointPayload::$passageWindowByteStart`,
`DriveIndexPointPayload::$passageWindowByteLength`, `DriveIndexPointPayload::$passageWindowTextStart`,
`DriveIndexPointPayload::$passageWindowSha256`, `DriveIndexPointPayload::$passageLine`,
`DriveIndexPointPayload::$isPassageReadByOcr`). The search reads one ranged GET per such hit
(`DriveIndexPointPayload::hasPassageWindow()`, `DriveIndexPointPayload::findPassageWindow()`,
`DriveDocumentTextService::readPassageWindowsWithinDeadline()` over `DriveTextPassageWindowReads` of
`DriveTextPassageWindowRead` (`DriveTextPassageWindowRead::create()`, `DriveTextPassageWindowReads::findReadOfNode()`),
`DriveTextPassageWindow::findWindowTextOfStoredBytes()`, `DriveTextPassageWindow::buildSha256OfStoredBytes()`) and cuts
the passage as from the whole text (`DriveDocumentText::findPassageInWindow()`,
`DriveContentSearchService::addPassageFromWindowRead()`); points without a window read the text's start as above. The
further matches of window hits read their texts within `search.furtherMatchesBudgetMilliseconds`
(`DriveContentSearchService::findFurtherMatchesBudgetMilliseconds()`,
`DriveContentSearchService::DEFAULT_FURTHER_MATCHES_BUDGET_MILLISECONDS`, `DriveContentSearchRun::$isFurtherMatchTextNotReadInTime`); from 3.20.2 after the windows, for the first `DriveContentSearchService::FURTHER_MATCH_TEXTS_PER_PAGE` hits (`DriveDocumentTextService::readPassagesOfPageWithinDeadlines()`: round one the windows, round two the further matches' texts in the time left; one HTTP client per store, `DriveDocumentTextService::findTextReadHttpClient()`, `DriveDocumentTextService::buildTextReadHttpClientKey()`, `DriveDocumentTextService::findStoredTextObjectStorage()`; read ids `DriveDocumentTextService::WINDOW_READ_ID_PREFIX` / `DriveDocumentTextService::TEXT_READ_ID_PREFIX`, each read until its own deadline: `DriveDocumentTextService::readTextObjectRangesWithinDeadlines()`, `DriveDocumentTextService::readUrlByteRangesWithinDeadlines()`). A request's `deadlineMilliseconds`
(`DriveSearchDeadlineDtoTrait` on C3 and C4, the server's `DriveSearchRequest::$deadlineMilliseconds`, clamped to
`DriveSearchService::MIN_DEADLINE_MILLISECONDS` .. `DriveSearchService::MAX_DEADLINE_MILLISECONDS`) is set around the
search by `DriveContentSearchService::enableSearchDeadline()` / `DriveContentSearchService::restoreSearchDeadline()`;
`DriveContentSearchService::isSearchDeadlineSpent()` also answers true once PHP has seen the caller go
(`DriveDocumentTextService::isCallerGone()`: `connection_aborted()` outside the CLI, best effort: PHP-FPM sees a closed
connection only after a write). `DriveSearchService::buildContentSearchResult()`
sets the client's answer fields (rank class, score, highlights built by the client package's word-range helper, only when the installed client declares them) and
`DriveSearchService::buildSearchScope()` the answer's scope. Points without dense vectors:
`DriveContentIndex::countPointsWithoutDenseVector()`, `DriveContentIndex::findSpaceIdsOfNodesWithoutDenseVector()`,
command `DriveIndexFillMissingVectors` (`app:drive:index:fill-missing-vectors`). Tests: the fake embedder maps a few
words across languages to one concept (`DriveFakeTextEmbedder::CONCEPT_WORDS`) to prove the dense leg.

Search wiring: the name search (S0) runs on `DriveFoldedName` (DQL `DriveDqlFunctions::FUNCTION_FOLDED_NAME`, the
expression of the trigram index) through `DriveNodesService::applyFoldedNameContains()`; the content search takes the
server's `DriveSearchRequest` (`origins`, `DriveSearchRequest::$createdFrom`, `DriveSearchRequest::$createdTo`,
`DriveSearchRequest::$uploadedByPrincipalKey`, `DriveSearchRequest::$createdByMe`, `DriveSearchRequest::hasServerFilters()`;
their answer names `DriveSearchRequest::SERVER_FILTERS`: `DriveSearchRequest::FILTER_ORIGIN`,
`DriveSearchRequest::FILTER_CREATED_FROM`, `DriveSearchRequest::FILTER_CREATED_TO`,
`DriveSearchRequest::FILTER_UPLOADED_BY`, `DriveSearchRequest::FILTER_CREATED_BY_ME`;
`belowFolderNodeId` from `inFolderId`, `DriveNodesService::findFolderSubtreeIdsOfSpaceId()`; C3 fills it from its list
query in `DriveNodesController::buildSpaceContentSearchRequest()`, C4 in `DriveListCrossSpaceSearchGetRequestDto`) and
accepts its candidates by `DriveSearchService::buildListQuery()`, so name and content hits are filtered alike
(`DriveSearchService::findSupportedSearchFilters()` names them), C3 returns the hits' nodes in the items' order
(`DriveNodesController::findNodesOfItemsInItemOrder()`), the answer's flags reach only a client that has them
(`DriveSearchService::setPropertyWhenKnown()`), and lost index jobs are sent again by
`DriveMaintenanceService::dispatchStaleIndexTasks()`.


Every persisted entity of the client has a server class here (e.g. `DriveBlob` with its own `uploadAttemptsSweepAfter`, `DriveWorkingCopyEntry`, `DriveFileWrite`)
that repeats the client class's attributes and binds it to the service's database; `DriveServerEntityTrait` makes it the
persisted class of its table. `config/services.yaml` maps the client class to it, `ServerEntityParityTest` checks the map.

| Area | Classes |
|---|---|
| Call context | `DriveCallClaims` (`RIGHT_EMPTY_TRASH`), `DriveScopeGrant` (`canEmptyTrash`, `hasRight()`), `DriveScopeGrants` |
| Tokens | `DriveDeliveryToken`, `DriveUploadToken`, `DriveWorkingCopyToken` |
| Operation keys | `DriveOperationClaim`, `DriveRunningOperation`, `DriveStoredOperation` |
| Feed | `DriveFeedCursor`, `DriveRestoreGeneration`, `DriveRestoreGenerations` |
| Uploads and versions | `DriveUploadObject`, `DriveFileVersionStates`, `DriveTransferSettings` |
| Spaces and settings | `DriveSpaceListItem` (the client's item with `canEmptyTrash`), `DriveSpaceEnsureResult` (K1), `DriveSpaceKindSettingsList`, `DriveSystemFolderSettingsList` (`fromConfig()`, `fromSystemFoldersConfig()`; `DriveSystemFolderSettings::DEFAULT_SCANNED_FOLDER_NAMES`), `DriveOfficeRenditionSettings` (the server's `DriveOfficeRenditionSettings::fromArray()` adds `DriveOfficeRenditionSettings::$isolation`, one of `DriveOfficeRenditionSettings::ISOLATIONS`: `DriveOfficeRenditionSettings::ISOLATION_AUTO`, `DriveOfficeRenditionSettings::ISOLATION_CONVERTER_UID`, `DriveOfficeRenditionSettings::ISOLATION_SAME_UID`; and `DriveOfficeRenditionSettings::$converterRunnerBinary`, default `DriveOfficeRenditionSettings::DEFAULT_CONVERTER_RUNNER_BINARY`), `DriveConverterIdentity`, `DriveConverterRun` (`DriveConverterRun::$standardOutput`, read by text merges); the runner limits `DriveOfficeRenditionSettings::$maxFileBytes`, `DriveOfficeRenditionSettings::$maxOpenFiles`, `DriveOfficeRenditionSettings::$maxProcesses` (`buildRunnerLimitArguments()`) |
| Queue (`…\Server\Queue\`) | `DriveQueueField` / `DriveQueueFields`, `DriveQueueSchema` (`forDriveJob()`), `DriveQueueLease` / `DriveQueueLeases` (outcomes), `DriveQueueSettings` (`queue` of the settings), `DriveQueuePhaseReport` (`fromLine()` / `toLine()`), `DriveQueueFailure` (a failed job's retry authorization) |
| Transactions | `DriveAfterCommitWork` |
| Content (`Content\`) | `DriveServerFileCard` (C16 `POST /cards`: the client's `DriveFileCard` with `parentNodeId` and `aiImageKind`, built by `DriveContentGrantsService`; a client that does not know a field ignores it) |
| ZIP downloads (`Archives\`) | `DriveArchive`, `DriveArchives` (the prepared row), `DriveArchiveSettings`, `DriveArchiveEntry`, `DriveArchiveEntries` (stored JSON), `DriveArchiveBlobEntry`, `DriveArchiveBlobEntries` (K18), `DriveArchiveSkippedItem`, `DriveArchiveSkippedItems`, `DriveArchiveSummary`, `DriveArchiveNodeFile`, `DriveArchiveNodeFiles` (E5: a node and its path before its blob is resolved), `DriveArchiveStreamEntry`, `DriveArchiveStreamEntries` (E7: an entry and its blob); `DriveArchiveToken` (`Tokens\`) |
| Previews (`Derivatives\`, 3.5.0) | `DriveBlobDerivative` (table `DriveBlobDerivatives`, unique `(driveBlobId, kind, variant)`; `STATE_*`, `KIND_THUMBNAIL` / `KIND_TILE` / `KIND_PREVIEW`, `PICTURE_KINDS`, `VARIANT_WEBP`, `FAILURE_*` (`DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE` 3.6.0, `DriveBlobDerivative::FAILURE_RENDER_PROCESS_DIED` 3.7.1, `DriveBlobDerivative::FAILURE_OFFICE_UNCONVERTIBLE`, `DriveBlobDerivative::FAILURE_OFFICE_RENDITIONS_OFF`, `DriveBlobDerivative::FAILURE_NO_TEXT`), `isReady()`; `DriveBlobDerivative::KIND_EXCERPT`, `DriveBlobDerivative::VARIANT_TEXT`, `DriveBlobDerivative::JOB_KINDS`, `DriveBlobDerivative::JOB_VARIANTS`, `DriveBlobDerivative::findVariantOfKind()`, `DriveBlobDerivative::isExcerptReady()`), `DriveBlobDerivativesBackfill` (`DriveBlobDerivativesBackfill::addBlobsOfSourceFamily()`, `DriveBlobDerivativesBackfill::countBlobsOfSourceFamily()`, `DriveBlobDerivativesBackfill::countBlobs()`, `DriveBlobDerivativesBackfill::MAX_LISTED_BLOB_IDS`), `DriveBlobDerivatives` (`findByBlobIdAndKind()`), `DriveBlobDerivativesMaintenance` (`hasWork()`); repos `DBDriveBlobDerivative`, `DBDriveBlobDerivatives`; `DriveDerivativeSourceException` (`Modules\CloudDriveServer\Exceptions\`: `withReason()`, `notApplicable()`); the list item's `DriveNodeListItem::$previewState`, `DriveNodeListItem::$previewKinds`, `DriveNodeListItem::$previewVersionId`, `DriveNodeListItem::$previewPlaceholder`, `DriveNodeListItem::$previewWidth`, `DriveNodeListItem::$previewHeight`, `DriveNodeListItem::$previewExcerpt` (`Nodes\DriveNodeListItem`); the delivery token's `DriveDeliveryToken::$derivativeKind` / `DriveDeliveryToken::$cacheUntil` (payload `d`, `m`); the release requests them through `DriveVersionsService::getDriveBlobDerivativesService()`; file cards (C16) carry the same fields (`DriveServerFileCard::$previewState`, `DriveServerFileCard::$previewKinds`, `DriveServerFileCard::$previewVersionId`, `DriveServerFileCard::$previewPlaceholder`, `DriveServerFileCard::$previewWidth`, `DriveServerFileCard::$previewHeight`, `DriveServerFileCard::$previewExcerpt`; `DriveContentGrantsService::applyPreviewToFileCard()`, `DriveContentGrantsService::findReleasedPictureVersionOfFile()`, from 3.6.0 the cards use `DriveContentGrantsService::findReleasedPreviewSourceVersionOfFile()` (pictures and PDFs)), E3's `DriveContentDeliveryRequestDto::$derivative` / `$cacheUntil`, streamed by `DriveContentStreamsService::streamDerivativeOfToken()` |
| ZIP plumbing (`Archives\`, `#[Exclude]`, built with `new`; named classes instead of closures) | `DriveArchivePaths` (unique paths, case-insensitive, `name (2).ext`), `DriveArchiveZipWriter` (exact size by a dry run, then the streamed ZIP), `DriveArchiveObjectChunkReader` (one stored object as a pump stream, read chunk by chunk) |
| Lists and copies (`Nodes\`) | `DriveNode` (the server's binding; the name rule `UNSAFE_NAME_CHARACTERS_PATTERN` (refused; the joiners U+200C / U+200D allowed inside a name), `JOINERS_ONLY_NAME_PATTERN` (a name of joiners and blanks only, refused), `ESCAPED_NAME_CHARACTERS_PATTERN` (refused characters plus the joiners, the escape set), `findUnsafeNameCharactersReason()`, `escapeUnsafeNameCharacters()`: `docs/api.md` 4.14; the client keeps the same constants and functions byte-identical), `DriveNodeListItem` (the client's item with principal keys, `aiImageKind`, `origin`, `currentVersionOrigin`), `DriveNodeListQuery` (the client's list query with principal keys, the orders and filters of 0.2.0, `origins` / `ORIGINS`), `DriveFileFamily` (`TEXTUAL_FAMILIES`: between TEXT and CODE the extension decides, in `findFamily()` and in `DriveNodesService::buildFamilyCondition()`), `DriveFamilyCount`, `DriveFamilyCounts` (C19), `DriveUploader`, `DriveUploaders` (C18), `DriveNodeBulkSkipWithCode`, `DriveNodeSkipReason` (a code and its reason), `DriveNodeCopyResult`, `DriveNodeCopyItem`, `DriveNodeCopyItems`, `DriveNodeCopySkip`, `DriveNodeCopySkips`, `DriveNodeCopyNameTemplates` (G6) |
| Trash over every space (`Trash\`) | `DriveTrashEntry` (the client's entry with `origin` / `currentVersionOrigin`, `fromClientEntry()`), `DriveTrashCoveredSpaces` (the spaces of an answer and `isCut`), `DriveTrashEntriesPage` (the entries of a page and `nextCursor`), `DriveTrashPagePosition` (the keyset of a cursor) |
| Import of a 0.9 drive (`Imports\`) | `DriveLegacyExportBundle`, `DriveLegacyExportTable(s)`, `DriveLegacySpaceAnchor(s)`, `DriveLegacySkippedTableRows`, `DriveLegacySkippedRows`, `DriveLegacyImportReport`, `DriveLegacyImportTableCount(s)`, `DriveObjectImportReport`, `DriveStoredObjectDigest` |

DQL functions of the list orders (`src/Domain/CloudDrive/Repo/DB/Server/Query/`): `DriveDqlFunctions` registers
`DriveNaturalOrder` (`DRIVE_NATURAL`) and `DriveFileExtension` (`DRIVE_EXTENSION`).

OCR and captions in detail: the setting `DriveContentIndexSettings::$ocr`; the stored text's `DriveDocumentText::$ocrPageNumbers`,
`DriveDocumentText::$ocrState` (`DriveDocumentText::OCR_STATE_READ`, `DriveDocumentText::OCR_STATE_EMPTY`,
`DriveDocumentText::OCR_STATE_OFF`, `DriveDocumentText::OCR_STATE_UNAVAILABLE`, `DriveDocumentText::OCR_STATE_FAILED`;
a backfill reads again the states of `DriveDocumentText::OCR_STATES_WORTH_RETRYING`), `DriveDocumentText::$ocrLanguages`;
the backfill's `DriveDocumentTextService::BACKFILL_REASON_NO_TEXT_LAYER`, `DriveDocumentTextService::BACKFILL_REASON_EXTRACTION_FAILED`
(`--reason=EXTRACTION_FAILED`: PDFs whose extraction failed), `DriveDocumentTextService::BACKFILL_FAMILIES`,
`DriveDocumentTextService::BACKFILL_PAGE_SIZE`, `DriveDocumentTextService::BACKFILL_MAX_EXAMINED_BLOBS`;
`DriveDocumentTextService::findPagesWithoutTextLayer()`; the rows `DriveBlobDerivative::VARIANT_CAPTION`,
`DriveBlobDerivative::VARIANT_TEXT_STATE`; a search hit's `DriveContentSearchHit::$isReadByOcr`,
`DriveContentSearchHit::$meaningMatchText`, `DriveContentSearchHit::$captionText` (set by
`DriveContentSearchService::addCaptionMatch()`); L1's `DriveServiceStatusController::addOcrStatus()`; the reason codes
`DriveReasonCodes::CAPTIONS_OFF`, `DriveReasonCodes::CAPTION_BLOB_CHANGED` (409).

## Search release 2 (`docs/api.md` 4.16.1)

- **Query understanding:** `DriveSearchQueryUnderstandingService` reads type words, patterns and time words into a
  `DriveSearchQueryUnderstanding` (remaining words, kinds, changed window, recognised filters); time windows are
  `DriveSearchDayWindow` / `DriveSearchDayWindows` (days from local midnight of the reader's zone).
  `DriveSearchService::applyQueryUnderstanding()`, `DriveSearchService::findTimeZoneOfRequest()`.
- **Spelling:** `DriveSearchSpellingService` (pg_trgm word similarity on the names, then the closest word by edit
  distance); `DriveSearchService::findSpellingCorrection()` (only without a literal hit: `DriveSearchOutcome::hasLiteralHits()`,
  `DriveContentSearchRun::hasLiteralHitsAboveCut()`).
- **Places and facets:** `DriveSearchService::countSearchPlaces()`, `DriveSearchService::findSpaceIds()`,
  `DriveSearchService::findSearchFacets()`, `DriveContentSearchService::countContentHits()`,
  `DriveNodesService::countNodesOfSpacesByListQuery()`, `DriveNodesService::findSearchFacetsOfSpaces()`,
  `DriveNodesService::buildKindsCondition()`.
- **Unreadable files:** `DriveNodeListQuery::$unreadableKinds` (`DriveNodeListQuery::UNREADABLE_KINDS`:
  `DriveNodeListQuery::UNREADABLE_SCANNED_PDF`, `DriveNodeListQuery::UNREADABLE_PICTURE_WITHOUT_DESCRIPTION`),
  `DriveNodesService::applyUnreadableFilter()`, `DriveContentSearchService::countUnreadableFilesByKind()` →
  `DriveUnreadableFileCounts`.
- **Folders of a hit:** `DriveNodesService::applyFolderNamesToListItems()` (one recursive query per page).
- **Translations:** `DriveSearchService::findTranslatedTermsOfRequest()`, `DriveContentSearchService::normalizeTranslatedTerms()`
  (at most `DriveContentSearchService::MAX_TRANSLATED_TERMS` of `DriveContentSearchService::MAX_TRANSLATED_TERM_CHARACTERS`),
  `DriveContentSearchService::findTranslatedTermOfNode()`, names matched among `DriveContentSearchService::TRANSLATED_NAME_CANDIDATES`;
  hits `DriveContentSearchHit::RANK_CLASS_TRANSLATED_WORDS`, `DriveContentSearchHit::MATCHED_BY_TRANSLATION`,
  `DriveContentSearchHit::$translatedTerm`.
- **Description words:** `DriveContentSearchHit::RANK_CLASS_DESCRIPTION_WORDS`, `DriveContentSearchHit::$isPartialWordMatch`,
  `DriveContentSearchHit::LITERAL_RANK_CLASSES` (the classes that put a description-only hit below the cut);
  `DriveContentSearchService::isFactsOnlyWordsHit()`, `DriveContentSearchService::holdsTokensAsParts()`,
  `DriveContentSearchService::holdsWholeWords()`, score divided by `1 + ln(1 + length / DriveContentSearchService::DESCRIPTION_LENGTH_NORM_CHARACTERS)`.
- **Uncertain meaning:** `DriveContentSearchService::markUncertainMeaningHitsBelowCut()`,
  `DriveContentSearchService::isMeaningSeparationWeak()` (best against the candidate at
  `DriveContentSearchService::MEANING_SPREAD_RANK`), settings `DriveContentIndexSettings::$meaningUncertainMinSpread`
  (`DriveContentIndexSettings::DEFAULT_MEANING_UNCERTAIN_MIN_SPREAD`), `DriveContentIndexSettings::$meaningUncertainBestScoreFloor`
  (`DriveContentIndexSettings::DEFAULT_MEANING_UNCERTAIN_BEST_SCORE_FLOOR`); `DriveContentSearchPage::$isMeaningUncertain`.
- **Meaning cut calibrated, the guess (3.15.5):** `DriveContentSearchService::markUncertainMeaningHitsBelowCut()` puts every
  hit below the cut on a weak spread below `DriveContentIndexSettings::$meaningUncertainKeepMinSimilarity`, then lifts the
  closest `MEANING` hits (by `meaningSimilarity`) back above it: `DriveContentIndexSettings::$meaningUncertainGuessHits`
  (`DriveContentIndexSettings::DEFAULT_MEANING_UNCERTAIN_GUESS_HITS`, 1; 0 = none). Bars
  `DriveContentIndexSettings::DEFAULT_MEANING_MIN_SCORE` (0.37) and `DriveContentIndexSettings::DEFAULT_MEANING_UNCERTAIN_MIN_SPREAD`
  (0.15), replayed by `tests/Unit/ContentIndex/DriveMeaningCutReplayEvaluationTest.php` over
  `tests/Unit/ContentIndex/Fixtures/meaning-cut-replay.json` (recorded answers, neutral file names): a change of the cut
  or another embedder is checked there first.
- **Meaning candidates as an exact search finds them (3.15.6):** settings `DriveContentIndexSettings::$denseSearchHnswEf`
  (`DriveContentIndexSettings::DEFAULT_DENSE_SEARCH_HNSW_EF`, 512), `DriveContentIndexSettings::$denseSearchOversampling`
  (`DriveContentIndexSettings::DEFAULT_DENSE_SEARCH_OVERSAMPLING`, 3.0), `DriveContentIndexSettings::$isDenseSearchExact`
  (false), copied by `DriveContentSearchService` onto `DriveIndexQuery::$denseHnswEf`, `DriveIndexQuery::$denseOversampling`,
  `DriveIndexQuery::$isDenseExact`; `DriveQdrantContentIndex::buildDenseSearchParams()` turns them into the `params` of
  the dense request only (`hnsw_ef`, `quantization.rescore` + `oversampling`, or `exact`; 0 = the engine's default, as
  up to 3.15.5, which ranked by the int8 copy only, a small fully scanned collection too). Test
  `tests/Unit/ContentIndex/DriveDenseSearchParamsTest.php`.
- **Field retest (whole words, cuts):** a translated term holds as whole words: `DriveContentSearchService::findTermHeldAsWords()`
  (names, description, tags), one index query per term, a term of several words needs all of them
  (`DriveContentIndex::findTermCountsOfNodes()`); terms equal to the query compared by
  `DriveContentSearchService::foldTermWithoutSeparators()`. A caption holding the query as whole words keeps its hit in
  `ALL_WORDS` (a caption is content, deliberately; `DESCRIPTION_WORDS` stays for the file's own description and tags):
  `DriveContentSearchService::restoreCaptionWordHits()`, `DriveContentSearchService::captionHoldsWholeWords()`.
  Meaning beside word hits: `DriveContentSearchService::markMeaningHitsBesideWordHitsBelowCut()`
  (`DriveContentIndexSettings::$meaningBesideWordsMinShare`, `DriveContentIndexSettings::DEFAULT_MEANING_BESIDE_WORDS_MIN_SHARE`).
  Translation hits: `DriveContentSearchService::markTranslatedHitsBelowCut()` (`DriveContentIndexSettings::$isTranslationsBesideNameHitsKept`,
  `DriveContentIndexSettings::$translatedOnlyMaxHitsAboveCut`, `DriveContentIndexSettings::DEFAULT_TRANSLATED_ONLY_MAX_HITS_ABOVE_CUT`);
  translation hits do not count for the spelling decision (`DriveContentSearchRun::hasLiteralHitsAboveCut()`).
- **Search latency, correction (3.12.0):** stages per search in `DriveSearchService::buildServerTiming()` → request
  attribute `DriveRequestSubscriber::ATTRIBUTE_SERVER_TIMING` → header `Server-Timing`; a warning from
  `DriveSearchService::SLOW_SEARCH_MILLISECONDS`. `placeCounts` / `facets` reuse the page run when it ranked enough
  candidates (`DriveContentSearchRun::$candidateLimit`, `DriveSearchService::isRunComplete()`). Enrichments skipped past
  `DriveContentSearchService::isEnrichmentBudgetSpent()` (`DriveContentSearchService::DEFAULT_ENRICHMENT_BUDGET_MILLISECONDS`).
  The correction: `DriveSearchOutcome::isCorrectionAllowed()` over `DriveContentSearchRun::hasWordHits()`. SOME_WORDS
  cap: `DriveContentSearchService::markSurplusSomeWordsHitsBelowCut()` (`DriveContentIndexSettings::$someWordsMaxHitsAboveCut`).
  Query embedder pause after a refusal: `DriveContentIndexService::QUERY_EMBEDDER_FAILURE_PAUSE_SECONDS`
  (`DriveContentIndexService::QUERY_EMBEDDER_FAILURE_PAUSE_KEY_PREFIX`), shared-lane note once an hour
  (`DriveContentIndexService::QUERY_EMBEDDER_SHARED_LANE_LOGGED_KEY`); matched-sentence pause
  `DriveContentSearchService::MEANING_SENTENCES_PAUSE_SECONDS` (`DriveContentSearchService::MEANING_SENTENCES_PAUSE_KEY_PREFIX`).
- **Skipped stages, order in a class, shared embedding (3.13.0):** `DriveSearchService::noteSearchTimings()` sets the
  answer's `skippedStages` (`DriveSearchService::SKIPPED_STAGE_MEANING` from the page's `meaningSkipped`,
  `DriveSearchService::SKIPPED_STAGE_PLACE_COUNTS` / `DriveSearchService::SKIPPED_STAGE_FACETS` past the budget, the page's
  own `DriveContentSearchPage::$skippedStages`: `DriveSearchService::SKIPPED_STAGE_FURTHER_MATCHES`,
  `DriveSearchService::SKIPPED_STAGE_MEANING_SENTENCES`) and `searchTimings` through `setPropertyWhenKnown()`; the
  controller maps both onto the C3 / C4 answer. Order inside a rank class: `DriveContentSearchService::findMatchedPartOrder()`
  (facts 0, passage 1, a `DriveFileFamily::FAMILY_CODE` passage 2) over `DriveIndexPointPayload::fromEnginePayload()`,
  which reads `family`, `contentType`, `extension` from the point again. The page run's `DriveContentSearchRun::$queryEmbedding`
  is handed to the correction run (`runSearch()`), `countContentHits()` of the place counts and the facets
  (`$sharedQueryEmbedding` of `searchContentPage()` / `runCandidateSearch()`). A translation that is the query spelt
  right: `DriveSearchService::findSpellingOfTranslatedTerms()`; filter words leave the translations in
  `DriveSearchService::applyQueryUnderstanding()`. `DriveSearchService::countSearchPlaces()` takes the searched spaces
  and their system-node spaces (`$searchedSpaces`, `$searchedIncludeSystemOfSpaceIds`) for `ALL_SPACES`.
- **Filter-only search, correction over translations, code passages, facets (3.14.0):** a search without words: C3 in
  `DriveNodesController` sets the list query's order to `DriveNodeListQuery::ORDER_BY_UPDATED` descending (unless the
  caller gave `orderBy`), C4 in `DriveSearchService::runSearch()` (a query without words never takes the content path); both answer `orderedBy`
  `DriveSearchService::ORDERED_BY_MODIFIED` through `setPropertyWhenKnown()` (the client declares it from 2.13.1).
  A typo found only by translations: `DriveSearchOutcome::isCorrectionAllowed()` with the query, over
  `DriveContentSearchRun::hasOwnWordHits()` and `DriveSearchOutcome::isLongEnoughToCorrectOverTranslations()`
  (`DriveSearchOutcome::MIN_LETTERS_TO_CORRECT_OVER_TRANSLATIONS` 7); the corrected run keeps the translations.
  Code and markup passages: `DriveContentSearchService::findRankClassOrder()` over
  `DriveContentSearchService::isCodeOrMarkupPassageHit()` (`DriveContentSearchService::MARKUP_TEXT_EXTENSIONS`,
  `DriveContentSearchService::MARKUP_TEXT_CONTENT_TYPES`). Facets of a filtered search:
  `DriveSearchService::hasTypeOrTimeFilter()`, `DriveSearchService::buildListQueryWithoutTypeAndTime()` handed to
  `searchContentPage()`, which ranks the candidates once without the filters into `DriveContentSearchRun::$unfilteredRun`.
- **Matched sentence:** `DriveContentSearchService::splitIntoSentences()` (sentences of at least
  `DriveContentSearchService::MIN_MEANING_SENTENCE_CHARACTERS`, at most `DriveContentSearchService::MAX_MEANING_SENTENCES`
  embedded), `DriveContentSearchService::findCosineSimilarity()`, `DriveContentSearchService::setMeaningMatchInPassage()`
  → `DriveContentSearchHit::$meaningMatchStart`, `DriveContentSearchHit::$meaningMatchLength`.
- **Further matches:** from 3.15.2 `DriveContentSearchService::findFurtherMatchesInText()` over the stored text the
  passage was read from (`DriveContentSearchService::buildFoldedTokensPattern()`,
  `DriveContentSearchService::findPatternWordRanges()`, `DriveContentSearchService::MAX_FURTHER_MATCH_PLACES`,
  `DriveDocumentText::findPageOfOffset()`, `DriveDocumentText::findPageStartOffset()`,
  `DriveDocumentText::findPageEndOffset()`) → `DriveContentSearchHit::$furtherMatches`; a hit found by meaning only gets
  none. `DriveContentIndex::findFurtherPassagesOfNodes()` stays in the port but is no longer called.
- **Meaning order, floor modes, owed meaning, outages, cold model (3.15.2):** `MEANING` hits by `meaningSimilarity` in
  `DriveContentSearchService::sortRankedCandidates()`; the floor per hit `DriveContentIndexSettings::findMeaningFloorOfHit()`
  (`DriveContentIndexSettings::MEANING_FLOOR_MODES`, the text length `DriveIndexPointPayload::findTextCharacters()`);
  owed vectors `DriveMeaningBacklogReader::findNodeIdsWithOwedMeaningVectors()` (implemented by `DriveQdrantContentIndex`,
  `DriveQdrantContentIndex::OWED_MEANING_SCROLL_LIMIT`) → `DriveContentSearchHit::$isMeaningPending`,
  `DriveContentSearchPage::$meaningPendingFileCount`; an index failure answers by name with
  `DriveQueryEmbedding::SKIPPED_REASON_INDEX_UNAVAILABLE` and `DriveSearchService::SKIPPED_STAGE_CONTENT`; the picture's
  match line `DriveSearchService::buildDescriptionMatchLine()` over `DriveSearchService::splitIntoSentences()`; no
  `didYouMean` beside `DriveContentSearchRun::hasStrongTranslationHitsAboveCut()`; `isReadByOcr` null only where the
  client types it nullable (`DriveSearchService::isPropertyNullable()`); the cold query embedder
  `DriveContentIndexService::isQueryEmbedderCold()` (`DriveContentIndexService::QUERY_EMBEDDER_LAST_ANSWER_KEY_PREFIX`).
- **Meaning cut, owed index work, day bounds, sweep line (3.15.3):** the relative meaning cut's best over
  `DriveContentSearchService::MEANING_RELATIVE_REFERENCE_RANK_CLASSES` only, then
  `DriveContentSearchService::markMeaningCutBySimilarity()` (no `MEANING` hit above the cut less similar than one
  below); `MEANING` hits of code by similarity in `DriveContentSearchService::sortRankedCandidates()`; the weak-spread
  guard empties (from 3.15.5: down to the guess) only below `DriveContentIndexSettings::$meaningUncertainKeepMinSimilarity`
  (`DriveContentIndexSettings::DEFAULT_MEANING_UNCERTAIN_KEEP_MIN_SIMILARITY`); the answer's owed index work
  `DriveIndexTasksService::countPendingFilesOfSpaces()` → `DriveIndexPendingFileCounts` (`$pendingFileCount`,
  `$wordsPendingFileCount`); day bounds `DriveNodeListQuery::$timeZone`, `DriveNodeListQuery::buildStoredStartOfDay()`,
  `DriveNodeListQuery::buildStoredEndOfDay()`, `DriveNodeListQuery::findTimeZone()` (no zone: UTC days); the sweep line
  `DriveIndexHealing::$sweepFromNodeId`, `DriveIndexHealing::$sweepToNodeId`, `DriveIndexHealing::$sweepStopReason`,
  `DriveIndexHealing::$sweepOwedTextCount`, `DriveIndexHealing::$stateStoreProblem` (state read back after the write),
  `DriveIndexHealingService::SWEEP_STOP_TEXT_BUDGET`, `DriveIndexHealingService::SWEEP_STOP_BATCH_NOT_AFTER_CURSOR`;
  `reindex --now` past a back-off: `DriveIndexTasksService::findPendingTaskIds()` with `$isBackOffOfNamedNodesIgnored`.
- **A file indexed again keeps its meaning (3.15.4):** `indexFileSlice()` hands the index to protected
  `addContentPointsWithinBudget()` (`reuseVectors` and dense allowed), which reads the vectors of the file's passages as
  indexed now through `DriveIndexPointReader::findPointsWithDenseVector()` (protected
  `DriveContentIndexService::findIndexedVectorsOfPassages()`, keyed by `DriveIndexPointPayload::$denseInputSha256`;
  points without the hash, an engine that is no `DriveIndexPointReader` or a failure: nothing reused);
  `collectChunkVectors()` takes them for the missing passages, and with no vector of the blob's object for the current
  text the object's vectors by `inputSha1` (`findStoredVectorsByInputHashOfBlob()` on the same blob); every `CONTENT`
  point with a vector gets `denseInputSha256` = `DriveContentIndexService::buildDenseInputSha256()` of the document
  prefix and the passage. A NODE task (`maxPassagesToEmbed` 0) still embeds nothing; it only keeps what exists.
- **The run:** `DriveContentSearchRun` (candidates, fused and cut once, paged and counted from it;
  `DriveContentSearchPage::$run`), the answer `DriveSearchOutcome`; settings of the `search` block through
  `DriveContentSearchService::readSearchSetting()`.

## Exceptions (`src/Modules/CloudDriveServer/Exceptions/`)

`DriveReasonCodes` holds every `reasonCode` of `docs/api.md`. The answer is Core's exception body plus `reasonCode`:
`DriveServiceBadRequestException` (400; `ARCHIVE_LIMIT_EXCEEDED`, `ARCHIVE_EMPTY` from E5 / K18; `DriveReasonCodes::NAME_UNSAFE_CHARACTERS` for a new or changed name with a control, text-direction or invisible character, in bulk and copy answers `DriveNodeBulkSkipWithCode::REASON_NAME_UNSAFE_CHARACTERS` and `DriveNodeCopyResult::REASON_NAME_UNSAFE_CHARACTERS`; the message writes the characters as `<U+202E>` by `DriveNode::escapeUnsafeNameCharacters()`), `DriveServiceUnauthorizedException` (401, `CREDENTIAL_*`, `CONTEXT_*`),
`DriveServiceForbiddenException` (403, READ_ONLY on a write, USER on a SYSTEM route, invalid token, missing right),
`DriveServiceNotFoundException` (404 with a reason: `CONTENT_OBJECT_MISSING` from D4, F7, K15 when the store lacks a
released blob's object, `CONTENT_TOO_LARGE` from D4; built by `DriveVersionsService::buildContentObjectMissingException()` /
`buildContentTooLargeException()`),
`DriveServiceConflictException` (409; `DriveCursorEpochConflictException` for `CURSOR_FROM_OTHER_EPOCH` with the current
`epoch`), `DriveServiceUnavailableException` (503, database unreachable), its subclass `DriveDatabaseContentionException`
(503 `DriveReasonCodes::DATABASE_CONTENTION` with `Retry-After: 1`: a write lost a deadlock or serialization conflict on
every try, `DriveDatabaseContentionException::forLostContention()`; the request subscriber maps any such failure to it,
never a 500). Queue (2.0.0): `DriveQueueRowRefusedException` (a
row refused at fetch, a `MessageDecodingFailedException`; `DriveQueueRowRefusedException::REASON_DECODE_REFUSED`,
`REASON_LEGACY_FORMAT`, `REASON_OVERSIZED`, `REASON_REPLAYED`, `REASON_REPEATED_WORKER_DEATH`), `DriveQueueControlException`
(issues-log errors of the queue control), `DriveControlStoreUnavailableException` (its subclass for an unavailable
control store: `DriveControlStoreUnavailableException::REASON_AUTH_FAILED`, `REASON_UNREACHABLE`, `REASON_SCHEMA_MISSING`,
`REASON_NOT_WRITABLE`, `REASON_TRUST_BOUNDARY_VIOLATED`, `DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED` (2.0.2) as `reasonCode` and issues group discriminator, `DriveControlStoreUnavailableException::$reasonDetail`; `findReasonCodeOfThrowable()`), `DriveQueueLeaseLostException` (2.0.2: the job's lease was taken over or closed; its write, send, retry or ack is refused). The `reasonCode` of a bulk or transfer skip
(`NOT_FOUND` … `INVALID`, `docs/api.md` › G) is no exception: `DriveNodeBulkSkipWithCode` carries it in `skipped[]`.

## Commands (`src/Symfony/Commands/CloudDrive/`)

Content index: `DriveIndexProvision` (`app:drive:index:provision`), `DriveIndexReconcile` (`app:drive:index:reconcile
[--spaceId]`), `DriveIndexStatus` (`app:drive:index:status [--format=json]`), `DriveIndexDrop`
(`app:drive:index:drop --confirm`); the first three also with `--all-tenants`; `DriveIndexFillMissingVectors`
(`app:drive:index:fill-missing-vectors [--dryRun] [--limit]`, also with `--all-tenants`); `DriveIndexTextBackfill`
(`app:drive:index:text-backfill --reason=NO_TEXT_LAYER|EXTRACTION_FAILED [--family=PDF] [--limit] [--dryRun]`, reasons `DriveDocumentTextService::BACKFILL_REASONS`, the selection `DriveDocumentTextService::isBackfillCandidate()`,
`DriveIndexTextBackfill::COMMAND_NAME`, also with `--all-tenants`); `DriveIndexReindex`
(`app:drive:index:reindex --nodes [--now] [--maxSeconds]`, `DriveIndexReindex::COMMAND_NAME`, `DriveIndexReindex::DEFAULT_MAX_SECONDS`, `DriveIndexReindex::MAX_NODES`).

Previews: `DriveRenditionsRetryFailed` (`app:drive:renditions:retry-failed [--reason] [--blob] [--limit] [--dryRun]`,
`DriveRenditionsRetryFailed::COMMAND_NAME`, `DriveRenditionsRetryFailed::MAX_LISTED_BLOB_IDS`,
`DriveRenditionsRetryFailed::NO_MARKER`, also with `--all-tenants`) over
`DriveBlobDerivativesService::retryFailedOfficeRenditions()` (`DriveBlobDerivativesService::DEFAULT_RENDITION_RETRY_LIMIT`;
blobs from the FAILED `OFFICE_UNCONVERTIBLE` rows or `--blob`, marker deleted by
`DriveOfficeRenditionsService::deleteFailureMarkerOfBlob()`, rows reset by `retryFailedDerivatives()`, job by
`dispatchDerivationOfBlob()`) → `DriveOfficeRenditionRetries` of `DriveOfficeRenditionRetry` (`markerReasonCode`,
`isMarkerDeleted`, `resetDerivativeCount`, `isJobRequested`).


`DriveSchemaApply` (`app:drive:schema:apply`; drops `WITHDRAWN_DEVELOPMENT_COLUMNS` of unreleased builds where they exist, `buildWithdrawnColumnDropStatements()`, `executeWithdrawnColumnDrop()` under `WITHDRAWN_COLUMN_DROP_LOCK_TIMEOUT`; inside the dry run's transaction behind the savepoint `WITHDRAWN_COLUMN_DROP_SAVEPOINT`, so a lock timeout is reported as itself), `DriveImportLegacy` (`app:drive:import-0.9`), `DriveImportObjects`
(`app:drive:import-objects`), `DriveReconcile` (`app:drive:reconcile`, `--verifyContent`), `DriveQueueSupervise`
(`app:drive:queue:supervise`; protected `buildChildCommand()`, `findConsolePath()`, `runChild()`,
`killChildAtDeadline()` (the kill into the event file first), `buildControlAgentCommand()`, `sendToControlAgent()`,
`runControlAgent()`, `restartControlAgentWhenStalled()`, `getControlAgentStallSeconds()`: heartbeats and the event file
through the `--controlAgent` child, `DriveQueueSupervise::CONTROL_AGENT_DRAIN_SECONDS`,
`DriveQueueSupervise::CONTROL_AGENT_POLL_SECONDS`, `DriveQueueSupervise::CONTROL_AGENT_STALL_SECONDS`,
`DriveQueueSupervise::CONTROL_AGENT_CHECK_SECONDS`, `DriveQueueSupervise::CONTROL_OPERATION_HEARTBEAT`,
`DriveQueueSupervise::CONTROL_OPERATION_APPLY_EVENTS`; the death log of 3.7.1: the child's stderr passed through
`forwardChildStderr()` with its tail (`DriveQueueSupervise::STDERR_TAIL_BYTES`, `DriveQueueSupervise::STDERR_TAIL_LOG_CHARACTERS`,
`DriveQueueSupervise::sanitizeLogText()`), `logChildDeath()` with the cause of `DriveQueueSupervise::classifyChildDeath()`
(`DriveQueueSupervise::DEATH_CAUSE_DECODER_TIME_LIMIT`, `DriveQueueSupervise::DEATH_CAUSE_KILLED`,
`DriveQueueSupervise::DEATH_CAUSE_SIGNAL`, `DriveQueueSupervise::DEATH_CAUSE_PHP_FATAL`,
`DriveQueueSupervise::DEATH_CAUSE_CONSUMER_ENDED` for `DriveQueueSupervise::EXIT_CODE_CONSUMER_ENDED`,
`DriveQueueSupervise::DEATH_CAUSE_EXIT`, `DriveQueueSupervise::DEATH_CAUSE_DEADLINE_PREFIX` + phase), the job from the
child's `JOB` line (`DriveQueueConsumerService::reportJobSubject()`, `DriveQueueConsumerService::JOB_LINE_MARK`,
`DriveQueueConsumerService::MAX_JOB_SUBJECT_LENGTH`, ids from `DriveQueueWorkerSubscriber::describeJobSubject()`); the
stderr tail starts again at each FETCH, so it holds the dying job's lines only), `DriveQueueRetryFailed` (`app:drive:queue:retry-failed`;
exactly the signed bytes moved by `moveRowToQueue()`, outcomes `DriveQueueRetryFailed::OUTCOME_RETRIED`,
`OUTCOME_NOT_AUTHORIZED`, `OUTCOME_UNVERIFIED`, `OUTCOME_NOT_FOUND`; the target queue from the control store,
`DriveQueueJsonCodec::findQueueOfFailedEnvelope()` when the failure is recorded), `DriveQueueCheckControlStore` (`app:drive:queue:check-control-store`: the consumers' readiness check, `DriveQueueCheckControlStore::AVAILABLE_LINE` or the reason code, exit 0 / 1, no issues log), `DriveQueueDiscardFailed` (`app:drive:queue:discard-failed`; outcomes `DriveQueueDiscardFailed::OUTCOME_DISCARDED` (also an OVERSIZED row whose signed part verifies), `DriveQueueDiscardFailed::OUTCOME_KEPT_UNVERIFIED` (no authentic identity: kept, exit 1), `OUTCOME_DELETED_UNVERIFIED` (only with `--deleteUnverified`), `OUTCOME_NOT_FOUND`), `DriveQueueResign` (`app:drive:queue:resign`; `DriveQueueResign::findQueueOfEnvelope()`, `DriveQueueResign::OPTION_CONVERT_LEGACY_ROWS`, `DriveQueueResign::OPTION_RETURN_LEGACY_ROWS`) and the other `app:drive:*`
commands of `docs/operations.md` › Commands.
