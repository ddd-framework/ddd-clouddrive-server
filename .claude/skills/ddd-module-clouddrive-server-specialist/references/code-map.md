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
| `DriveContentBytesController` | the byte routes below `/drive-content`: E4, E7 (ZIP), F3, F4, I16–I19 (`#[DriveByteRoute]`) |
| `DriveFeedController` | J1 |
| `DriveSystemSpacesController` | K1–K5, K8 (SYSTEM only) |
| `DriveSystemBlobsController` | K6, K7, K9–K17 (SYSTEM only) |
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
| `Gateway\DriveAdmissionSlotFile` | the pod's web admission (2.0.0): fixed-size records under `flock` (`admit()`, `bind()` with the declared body length, `markBodyRead()`, `release()`, `readRecords()`, `reconcile()` (ends a child whose body does not progress, `judgeBodyProgress()` with `readProcessReadBytes()` (`rchar` of `/proc/<pid>/io`), `DriveAdmissionSlotFile::MIN_BODY_BYTES_PER_SECOND`, `DriveAdmissionSlotFile::BODY_PROGRESS_WINDOW_SECONDS`, verdicts `BODY_PROGRESS_WAIT`, `BODY_PROGRESS_CHECKPOINT`, `BODY_PROGRESS_TOO_SLOW`; frees nothing of a child when the spool sweep fails), `sweepUnheldSpoolFiles()` (bool), `emptySpoolDirectory()` (the start), `findMainPoolProcessIds()`, `isHeldByChild()`, `initialize()` (empties the spool first, throws when it cannot), `fromServerParameters()`); states `DriveAdmissionSlotFile::STATE_FREE`, `STATE_ADMITTED`, `STATE_READING_BODY`, `STATE_BOUND`, `STATE_UNKNOWN`; `DriveAdmissionSlotRecord::$declaredBodyLength`, `$progressCheckpointAt`, `$progressCheckpointBytes`, `$processStartTime` (the child by pid and start time: `isHeldByLiveChild()`, `readProcessStartTime()` (field 22 of `/proc/<pid>/stat`), `killProcessOfRecord()` reads it again right before the signal); plain PHP for the `admit` pool (`app/gateway/admit.php`, also `--init <slot file> <count> <spool>` for the entrypoint); every write checked (2.0.2, `DriveAdmissionSlotFile::writeRecordsInPlace()` over `writeBytes()`, `flushBytes()`, `truncateFile()`: a short write continued, any failing step throws `DriveAdmissionUnavailableException`) |
| `Gateway\DriveAdmissionSlotRecord`, `Gateway\DriveAdmissionSlotRecords`, `Gateway\DriveAdmissionUnavailableException` | a record, the records by slot, the slot file unusable (503) |
| `Gateway\DriveGatewaySubscriber` | first REQUEST listener behind the gateway (`DRIVE_GATEWAY=1`): `bindAdmission()`, `readBodyAtMinimumRate()` (408 below `DriveGatewaySubscriber::MIN_BYTES_PER_SECOND` over `MIN_RATE_WINDOW_SECONDS`), `markBodyRead()`, `releaseAdmission()` as the last shutdown function |

## Services (`src/Domain/CloudDrive/Services/Server/`)

| Service | Responsibility |
|---|---|
| `DriveCallContextService` | the verified context of the running call or job (`DriveCallClaims`) |
| `DriveCallContextsService` | registered contexts of A1 (`X-Drive-Context-Id`) |
| `DriveSpacesService` | spaces, root folder, rights check, quota and counters (atomic statements) |
| `DriveSpaceScopeKeysService` | scope keys of the spaces, matched against a context's `scopeGrants` |
| `DriveNodesService` | folders, files, links: lookup by path, listing (natural order `DRIVE_NATURAL`, families as SQL by `Server\Nodes\DriveFileFamily`, status / uploader / kind / extension orders, `findUploaders()`), rename, move, tags, trash, restore; system folders (`isSystemLocation()`, `markSubtreeAsSystem()`, `unmarkSubtreeLeavingSystemFolder()`, `findSubtreeNodeIds()`, `requeueUnscannedBlobsOfNodes()` (locks every blob of the nodes without a scan record FOR UPDATE, also a PENDING one), `requeueReleasedUnscannedBlobIfShownWhereContentIsScanned()` (the check after a release without the scan and after D7, under the same lock, its blob locked with the others in id order), `applyScanDecisionToRestoredNode()` (C13 / G3 decide like a move and lock in its order: node rows, blobs, counters; G3 over all its nodes), `isContentScannedAt()` (a folder no longer configured: scanned), `findNodeIdsShowingBlobWhereContentIsScanned()` / `isBlobShownWhereContentIsScanned()` (the ingest's view of where a blob lies), `findSystemFolderNameOf()`, `findSystemFolderNameOfNodeId()`, `restartSystemFolderExpiryOfSubtree()`; a move in one transaction: `writeMovedNode()`); the name rule of every new or changed name `requireNameWithoutUnsafeCharacters()` (400 `NAME_UNSAFE_CHARACTERS`; `moveNode()` only for a changed name, `createFolder(…, $isNameCarriedOver)` skips it for a transfer's stored name) |
| `DriveNodeCopiesService` | G6: copies files and folders (with their live subtree) into a folder of the same or another space; read right on the source, write on the target; only released files, the rest skipped with a code (`DriveNodeSkipReason`); a taken name gets the host's copy name (`DriveNodeCopyNameTemplates`); same space shares the released blob, another space copies, scans and charges quota |
| `DriveArchivesService` | ZIP downloads: prepares an archive row (rights, subtree, released only, limits `archives`, paths, collisions), the archive token, streams the ZIP with `maennchen/zipstream-php` (stored, exact size), deletes expired rows; `sanitizeName()` writes the characters of `DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN` as `_` (the joiners U+200C / U+200D stay) |
| `DriveVersionsService` | writes (compare and swap on `latestVersionId`; `writeFile(…, $isNameCarriedOver)` applies the name rule to a new node only, never to a version of a live file of that name; the write head and the release carry the blob's picture facts onto the node), release after ingest, `ingestVersion()`, `ingestAndReleaseVersion()` (the scan decided when the ingest runs: the write's view, a third party's content `isScanRequiredForVersion()`, any node showing the blob where scanning is required; a release a move overtook is put back: `requeueBlobReleasedUnscannedIfShownWhereScanned()`), `readVersionContent()` (D4: returns the bytes or throws `CONTENT_TOO_LARGE` / `CONTENT_OBJECT_MISSING`); the version trash: `trashVersion()` (D6, compare and set on the row), `restoreTrashedVersion()` (D7), `findTrashedVersions()` / `buildTrashedVersionItems()` (D8), `findTrashRefusalCode()` (D1's `isTrashable` / `trashRefusalCode`, D6's 400); `findVersionsOfNode(…, $includeTrashed)` leaves trashed versions out by default |
| `DriveBlobsService` | reservations against the quota, single and multipart uploads by attempt, completion, ingest, dedup only of blobs with a scan record (`findReleasedBlobBySha256()`, `buildRecordedScanCondition()`: `scanLimitBytes` set; `isScanSwitchedOff()` for the scanner `none`); the sweep's purge `purgeBlob($driveBlob, $isSkippedWhenLocked)` (objects first, row last; `FOR UPDATE SKIP LOCKED` for the abandoned PENDING pass), `DriveBlobsService::buildAbandonedPendingCondition()`, `DriveBlobsService::findAbandonedPendingBlobs()`; `copyBlobIntoSpace()` (F7, K15, transfers) HEADs the source object before quota and blob row and carries the picture facts; the picture facts of a released blob: `measurePictureOfFile()` (width, height by a header ping, the AI mark up to `PICTURE_AI_MARK_MAX_BYTES`), `clearPictureFacts()`, written with the ingest's columns (`PICTURE_FACT_COLUMNS`) |
| `DriveContentGrantsService` | the one gate for content: purpose (DOWNLOAD, INLINE, THUMBNAIL …) under the reader's rights |
| `DriveContentStreamsService` | streamed byte answers with ranges, validators, 304 |
| `DriveContentTokensService` | delivery, upload, working-copy and archive tokens (HMAC, bound to the issuing host) |
| `DriveChangesService` | the change feed: `spaceSeq` per space, the global cursor `(txid, id)`; `DriveChangesService::findSpaceSeqOfCursor()` reads a working copy cursor beyond the space's sequence (an event id stored up to 1.0.1) as the `spaceSeq` it stands for |
| `DriveRestoreGenerationsService` | the feed's `epoch` (system identifier + WAL timeline + restore generation; `app:drive:feed:new-epoch`) |
| `DriveOperationsService` | operation keys: claim with lease and lease token, DONE with result ids, replay |
| `DriveTransactionsService` | runs a caller's method in a transaction: `runInTransaction()` opens one, or inside an open transaction (the request's) sets a savepoint of its own through `runInSavepoint()` (names `SAVEPOINT_NAME_PREFIX` + a counter), so a failed work rolls back to it and the outer transaction still commits (I10: one entry's failure leaves the others committed); `runInCurrentOrNewTransaction()` joins an open transaction as it is; inside a queue job a transaction of its own commits only under the job's live lease (2.0.2, lease fencing) |
| `DriveAfterCommitService` | work after the outermost commit (store deletes), queued as `DriveAfterCommitWork` |
| `DriveSpaceTransfersService` | two-step transfers H1–H4 (preview, prepare, finalize) |
| `DriveTransfersService` | the transfer records (QUEUED → PREPARED → FINALIZED / FAILED) |
| `DriveWorkingCopiesService` | working copies of a sandbox: staged changes, commit, pull, restore grants; `findChangesSince()` leaves out the copy's own `workingCopyKey` writes (only the runner's writes carry it), gives `sha256` only for released versions and answers `toCursor` as a `spaceSeq`; `repairCursorBeyondSpaceSequence()` stores the `spaceSeq` for a cursor beyond the space's sequence when a copy is read |
| `DriveTextMergeService` | three-way text merge with `git merge-file` |
| `DriveSearchService` | search over every space the caller reads; system nodes per space by `includeSystem` (`findSpaceIdsShowingSystemNodes()`: not given = the spaces the caller manages) |
| `DriveTrashAcrossSpacesService` | C20: the trash over every space the caller reads, nodes and versions in one keyset page; `findCoveredSpaces()` answers `DriveTrashCoveredSpaces`, `findEntries()` a `DriveTrashEntriesPage`, cursors from / to `DriveTrashPagePosition`; areas `canEmpty` from EMPTY_TRASH; `withFileOrigins()` turns the client's entries into the server's `DriveTrashEntry` with a file's origins |
| `DriveCopyOriginsService` | where a copy came from (internal audience only) |
| `DriveActivityEventsService` | accesses (`VIEWED`, `DOWNLOADED`), host events, change contexts |
| `DriveTypePoliciesService` | type policy of a space kind and audience (`typePolicies.php`) |
| `DriveSvgSanitizerService` | the service's own SVG sanitiser (served only as a picture) |
| `DriveOfficeRenditionsService` | PDF renditions of Office files with LibreOffice (`officeRenditions`, off by default) |
| `DriveConverterIsolationService` | runs the converter under the strongest isolation available: `findIsolationLevel()`, `findConverterIdentity()` (the runner's `probe`), `runConverter()` → `DriveConverterRun`, `buildConverterCommand()`, `grantConverterGroupAccess()`, `grantConverterGroupTraversalOfAncestors()` (search access, never read, to the job directory's ancestors: a supervised consumer's 0700 scratch), `sweepConverterProcesses()`, `killLeftoverProcessesOfWorkingDirectory()`, `acquireConverterLockInDirectory()` (0600, close-on-exec, no link), `closeStaleConverterJobDirectories()` (a dead worker's job directories, under the lock); the runner's source is `docker/converter-runner/clouddrive-converter-run.c` |
| `DriveMalwareScannersService` | picks the scanner `malwareScanner` names; fails closed (only `none` releases unscanned) |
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

## Tenants (3.0.0, `src/Modules/CloudDriveServer/Tenants/` unless named)

| Class | Role |
|---|---|
| `DriveTenantRegistryLoader` | reads the tenant file (`CLOUDDRIVE_SERVER_TENANTS_FILE`, `isMultiTenantMode()`), checks every entry, binds secrets by fingerprint, reloads on digest change, keeps a previous generation only while it obeys the rules across entries (`retainPreviousGenerations()`); plain PHP (the gateway's `admit` pool runs it) |
| `DriveTenantRegistry`, `DriveTenants`, `DriveTenant`, `DriveTenantPlatform`, `DriveTenantSkippedEntry`, `DriveTenantSkippedEntries` | the loaded registry: served tenants, skipped entries with reasons, the platform block |
| `DriveTenantHost`, `DriveTenantHosts`, `DriveTenantCredential`, `DriveTenantCredentials`, `DriveTenantCredentialMatch`, `DriveTenantContextKey`, `DriveTenantContextKeys` | hosts with their credential hashes (NORMAL, READ_ONLY, TRANSFER) and context public keys |
| `DriveTenantShare`, `DriveTenantShares`, `DriveTenantLimits`, `DriveTenantSettingsAllowlist`, `DriveServerSettings` | shares per queue and web, limits, the allowlisted settings overlay read through `DriveServerSettings::get()` |
| `DriveTenantSecretFiles`, `DriveTenantFingerprints` | the secret directory (digests, verified reads) and the HMAC fingerprints (`DriveTenantRegistryLoader::RESOURCE_FINGERPRINT_NAMES`; `DriveTenantFingerprints::buildDirectDatabaseFingerprint()`); the direct host's identity check `DriveTenantContextService::DIRECT_HOST_CONNECT_TIMEOUT_SECONDS` |
| `DriveTenantDatabaseConnectionProvider` | Core's `DatabaseScopeConnectionProviderInterface`: the tenant's pooled and direct connection values |
| `DriveTenantQueueSelector`, `DriveTenantQueueState`, `DriveTenantQueueStates`, `DriveTenantAdmission` | the selection of the next tenant to ask (reserved first, then least recently served) and one admission of it |
| `DriveTenantBreakerState`, `DriveTenantRegistrySharedState` | a breaker's state; the registry shared between the processes of a pod |
| `DriveTenantContextService` (`…\Services\Server\`) | the active tenant: `enterTenant()` / `leaveTenant()` (Core scope, worker state reset, issues context), `requireActiveTenant()`, `buildCacheKey()`, secret values, scratch reservations (`reserveScratchBytes()`), the refused environment |
| `DriveTenantBreakerService` (`…\Services\Server\`) | the breaker per tenant in the control store, mirrored in process and cache; `recordStall()`, `recordProbe()`; a failed store read is remembered (`DriveControlStoreService::rememberReadFailure()`, `DriveControlStoreService::isReadFailureRemembered()`, `DriveControlStoreService::READ_FAILURE_MEMO_SECONDS`, `DriveControlStoreService::READ_FAILURE_MEMO_KEY`); a store that cannot confirm a tenant is `DriveTenantUnavailableException::forPlatformCause()` (`DriveTenantUnavailableException::$isPlatformCause`, no breaker), a verified identity served stale (`DriveTenantContextService::buildDatabaseIdentityMemoKey()`); a fetch whose tenant time adds up past the deadline closes as a stall (`DriveControlStoreService::closeTenantAdmissionAsStall()`); kill events are charged by `DriveControlStoreService::endTenantAdmission()` (once per admission, `DriveControlStoreService::ADMISSION_END_RETENTION_SECONDS`) |
| `DriveTenantRequestSubscriber` (`…\CloudDrive\Security\`) | resolves the credential's tenant before the gateway binds, enters it, leaves it at terminate |
| `DriveTenantCommandSubscriber`, `DriveTenantsProbe`, `DriveTenantsFingerprint`, `DriveTenantsBreakerReset`, `DriveTenantsQueueUnpause` (`src/Symfony/Commands/CloudDrive/`) | a read-only probe exits `DriveTenantsProbe::EXIT_CODE_READ_ONLY` (breaker closed, backoff kept); `app:drive:tenants:queue-unpause` lifts a quarantine (`DriveControlStoreService::liftTenantQueuePause()`); `--tenant` / `--all-tenants` / `--parallel` of the drive commands (`PLATFORM_COMMANDS` enter none; `DriveTenantCommandSubscriber::findChildTimeoutSeconds()` (at least `DriveTenantCommandSubscriber::MIN_MAINTENANCE_CHILD_SECONDS`, `DriveTenantCommandSubscriber::findMaintenanceParallel()`, `DriveTenantCommandSubscriber::findMaintenanceRoundSeconds()`), `DriveTenantCommandSubscriber::buildChildArguments()`); `app:drive:tenants:probe` (the prober loop: half-open probes of open breakers, hints via `DriveDoctrineConnection::findNextDueAtOfQueue()` (its index built CONCURRENTLY by `DriveDoctrineConnection::ensureDeliveredIndex()` on a direct connection of its own (`DriveDoctrineConnection::openDirectConnectionOfActiveScope()`), waiting at most `DriveDoctrineConnection::DELIVERED_INDEX_LOCK_TIMEOUT_SECONDS`) / `DriveDoctrineConnection::buildNextDueAtQuery()`, index `DriveDoctrineConnection::DELIVERED_INDEX_NAME` from `DriveDoctrineConnection::buildDeliveredIndexStatement()`); `app:drive:tenants:fingerprint` (an entry's fingerprints); `app:drive:tenants:breaker-reset` (closes a breaker) |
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
  (`requestsPerMinute`, APCu per pod).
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
  `DriveControlStoreService::QUEUE_QUARANTINE_DEATHS` within `DriveControlStoreService::getQueueQuarantineWindowSeconds()`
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
- Transport: `DriveDoctrineConnection::bindToActiveScope()` (the active tenant's connection),
  `DriveDoctrineConnection::findNextAvailableAt()` (the earliest due time, a lower bound in two one-row index lookups, incl.
  redeliveries of dead consumers, `DriveDoctrineTransportFactory::DEFAULT_REDELIVER_TIMEOUT_SECONDS`),
  `DriveDoctrineTransportFactory::UNBOUND_HOST` (the placeholder before a tenant is entered),
  `DriveQueueReceiptStamp::$tenantId` (a fetched job is acked in the tenant it came from).

## Messages and handlers (`src/Domain/CloudDrive/MessageHandlers/`)

| Message → handler | Transport |
|---|---|
| `DriveIngestVersionMessage` → `DriveIngestVersionHandler` | `drive_ingest`; stamped to `drive_ingest_bulk` when `isBulk` |
| `DriveOfficeRenditionMessage` → `DriveOfficeRenditionHandler` | `drive_render` |
| `DriveSpaceTransferMessage` → `DriveSpaceTransferHandler` | `drive_transfer` (setting `asyncTransfer`) |
| `DriveIngestBlobMessage` → `DriveIngestBlobHandler` | `drive_ingest` (3.0.0): the scan of a completed blob of K11 in multi-tenant mode (`DriveBlobsService::ingestCompletedBlobOfJob()`), sent once while one waits by `DriveBlobsService::dispatchIngestOfBlobWithoutVersion()`; every scratch download through `DriveBlobsService::copyObjectToFileUpTo()` (checked writes, one byte past the checked size; multi-tenant only from stores with ranged reads, `DriveBlobsService::throwUnlessWholeObjectCopyAllowed()`) (K11, and the maintenance for a SCAN_FAILED blob without a version); a job that fails on the way leaves the blob SCAN_FAILED (`DriveBlobsService::markIngestFailedForRetry()`), or is thrown for Messenger's retry when that cannot be written. `scanWaitSeconds` (K11, F5, F7, multi-tenant): `DriveOperationsService::commitCurrentOperationWork()` commits the job first, `DriveBlobsService::waitForIngestOfBlob()` polls (`DriveBlobsService::SCAN_WAIT_POLL_MICROSECONDS`) up to `DriveBlobsService::MAX_SCAN_WAIT_SECONDS`, `DriveUploadsController::waitForScanOfWrittenFile()` reads the written file again |

`DriveJobContextTrait`: a job carries `principalKey`, `onBehalfOfPrincipalKey` and `audience` from the enqueueing call
and runs as SYSTEM (rights were checked at enqueue). Failed messages land in `drive_failed`.

`DriveQueueMessageInterface`: the messages (`DriveIngestVersionMessage`, `DriveIngestBlobMessage`, `DriveOfficeRenditionMessage`,
`DriveSpaceTransferMessage`) declare their row schema with `getQueueSchema()` (2.0.0); a new message of a
`drive-doctrine://` transport implements it and joins `DriveQueueJsonCodec::MESSAGE_CLASSES`.

## Entities and value objects (`src/Domain/CloudDrive/Entities/Server/`)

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
| ZIP plumbing (`Archives\`, `#[Exclude]`, built with `new`; named classes instead of closures) | `DriveArchivePaths` (unique paths, case-insensitive, `name (2).ext`), `DriveArchiveZipWriter` (exact size by a dry run, then the streamed ZIP), `DriveArchiveObjectChunkReader` (one stored object as a pump stream, read chunk by chunk) |
| Lists and copies (`Nodes\`) | `DriveNode` (the server's binding; the name rule `UNSAFE_NAME_CHARACTERS_PATTERN` (refused; the joiners U+200C / U+200D allowed inside a name), `JOINERS_ONLY_NAME_PATTERN` (a name of joiners and blanks only, refused), `ESCAPED_NAME_CHARACTERS_PATTERN` (refused characters plus the joiners, the escape set), `findUnsafeNameCharactersReason()`, `escapeUnsafeNameCharacters()`: `docs/api.md` 4.14; the client keeps the same constants and functions byte-identical), `DriveNodeListItem` (the client's item with principal keys, `aiImageKind`, `origin`, `currentVersionOrigin`), `DriveNodeListQuery` (the client's list query with principal keys, the orders and filters of 0.2.0, `origins` / `ORIGINS`), `DriveFileFamily` (`TEXTUAL_FAMILIES`: between TEXT and CODE the extension decides, in `findFamily()` and in `DriveNodesService::buildFamilyCondition()`), `DriveFamilyCount`, `DriveFamilyCounts` (C19), `DriveUploader`, `DriveUploaders` (C18), `DriveNodeBulkSkipWithCode`, `DriveNodeSkipReason` (a code and its reason), `DriveNodeCopyResult`, `DriveNodeCopyItem`, `DriveNodeCopyItems`, `DriveNodeCopySkip`, `DriveNodeCopySkips`, `DriveNodeCopyNameTemplates` (G6) |
| Trash over every space (`Trash\`) | `DriveTrashEntry` (the client's entry with `origin` / `currentVersionOrigin`, `fromClientEntry()`), `DriveTrashCoveredSpaces` (the spaces of an answer and `isCut`), `DriveTrashEntriesPage` (the entries of a page and `nextCursor`), `DriveTrashPagePosition` (the keyset of a cursor) |
| Import of a 0.9 drive (`Imports\`) | `DriveLegacyExportBundle`, `DriveLegacyExportTable(s)`, `DriveLegacySpaceAnchor(s)`, `DriveLegacySkippedTableRows`, `DriveLegacySkippedRows`, `DriveLegacyImportReport`, `DriveLegacyImportTableCount(s)`, `DriveObjectImportReport`, `DriveStoredObjectDigest` |

DQL functions of the list orders (`src/Domain/CloudDrive/Repo/DB/Server/Query/`): `DriveDqlFunctions` registers
`DriveNaturalOrder` (`DRIVE_NATURAL`) and `DriveFileExtension` (`DRIVE_EXTENSION`).

## Exceptions (`src/Modules/CloudDriveServer/Exceptions/`)

`DriveReasonCodes` holds every `reasonCode` of `docs/api.md`. The answer is Core's exception body plus `reasonCode`:
`DriveServiceBadRequestException` (400; `ARCHIVE_LIMIT_EXCEEDED`, `ARCHIVE_EMPTY` from E5 / K18; `DriveReasonCodes::NAME_UNSAFE_CHARACTERS` for a new or changed name with a control, text-direction or invisible character, in bulk and copy answers `DriveNodeBulkSkipWithCode::REASON_NAME_UNSAFE_CHARACTERS` and `DriveNodeCopyResult::REASON_NAME_UNSAFE_CHARACTERS`; the message writes the characters as `<U+202E>` by `DriveNode::escapeUnsafeNameCharacters()`), `DriveServiceUnauthorizedException` (401, `CREDENTIAL_*`, `CONTEXT_*`),
`DriveServiceForbiddenException` (403, READ_ONLY on a write, USER on a SYSTEM route, invalid token, missing right),
`DriveServiceNotFoundException` (404 with a reason: `CONTENT_OBJECT_MISSING` from D4, F7, K15 when the store lacks a
released blob's object, `CONTENT_TOO_LARGE` from D4; built by `DriveVersionsService::buildContentObjectMissingException()` /
`buildContentTooLargeException()`),
`DriveServiceConflictException` (409; `DriveCursorEpochConflictException` for `CURSOR_FROM_OTHER_EPOCH` with the current
`epoch`), `DriveServiceUnavailableException` (503, database unreachable). Queue (2.0.0): `DriveQueueRowRefusedException` (a
row refused at fetch, a `MessageDecodingFailedException`; `DriveQueueRowRefusedException::REASON_DECODE_REFUSED`,
`REASON_LEGACY_FORMAT`, `REASON_OVERSIZED`, `REASON_REPLAYED`, `REASON_REPEATED_WORKER_DEATH`), `DriveQueueControlException`
(issues-log errors of the queue control), `DriveControlStoreUnavailableException` (its subclass for an unavailable
control store: `DriveControlStoreUnavailableException::REASON_AUTH_FAILED`, `REASON_UNREACHABLE`, `REASON_SCHEMA_MISSING`,
`REASON_NOT_WRITABLE`, `REASON_TRUST_BOUNDARY_VIOLATED`, `DriveControlStoreUnavailableException::REASON_TRUST_BOUNDARY_UNVERIFIED` (2.0.2) as `reasonCode` and issues group discriminator, `DriveControlStoreUnavailableException::$reasonDetail`; `findReasonCodeOfThrowable()`), `DriveQueueLeaseLostException` (2.0.2: the job's lease was taken over or closed; its write, send, retry or ack is refused). The `reasonCode` of a bulk or transfer skip
(`NOT_FOUND` … `INVALID`, `docs/api.md` › G) is no exception: `DriveNodeBulkSkipWithCode` carries it in `skipped[]`.

## Commands (`src/Symfony/Commands/CloudDrive/`)

`DriveSchemaApply` (`app:drive:schema:apply`; drops `WITHDRAWN_DEVELOPMENT_COLUMNS` of unreleased builds where they exist, `buildWithdrawnColumnDropStatements()`, `executeWithdrawnColumnDrop()` under `WITHDRAWN_COLUMN_DROP_LOCK_TIMEOUT`; inside the dry run's transaction behind the savepoint `WITHDRAWN_COLUMN_DROP_SAVEPOINT`, so a lock timeout is reported as itself), `DriveImportLegacy` (`app:drive:import-0.9`), `DriveImportObjects`
(`app:drive:import-objects`), `DriveReconcile` (`app:drive:reconcile`, `--verifyContent`), `DriveQueueSupervise`
(`app:drive:queue:supervise`; protected `buildChildCommand()`, `findConsolePath()`, `runChild()`,
`killChildAtDeadline()` (the kill into the event file first), `buildControlAgentCommand()`, `sendToControlAgent()`,
`runControlAgent()`, `restartControlAgentWhenStalled()`, `getControlAgentStallSeconds()`: heartbeats and the event file
through the `--controlAgent` child, `DriveQueueSupervise::CONTROL_AGENT_DRAIN_SECONDS`,
`DriveQueueSupervise::CONTROL_AGENT_POLL_SECONDS`, `DriveQueueSupervise::CONTROL_AGENT_STALL_SECONDS`,
`DriveQueueSupervise::CONTROL_AGENT_CHECK_SECONDS`, `DriveQueueSupervise::CONTROL_OPERATION_HEARTBEAT`,
`DriveQueueSupervise::CONTROL_OPERATION_APPLY_EVENTS`), `DriveQueueRetryFailed` (`app:drive:queue:retry-failed`;
exactly the signed bytes moved by `moveRowToQueue()`, outcomes `DriveQueueRetryFailed::OUTCOME_RETRIED`,
`OUTCOME_NOT_AUTHORIZED`, `OUTCOME_UNVERIFIED`, `OUTCOME_NOT_FOUND`; the target queue from the control store,
`DriveQueueJsonCodec::findQueueOfFailedEnvelope()` when the failure is recorded), `DriveQueueCheckControlStore` (`app:drive:queue:check-control-store`: the consumers' readiness check, `DriveQueueCheckControlStore::AVAILABLE_LINE` or the reason code, exit 0 / 1, no issues log), `DriveQueueDiscardFailed` (`app:drive:queue:discard-failed`; outcomes `DriveQueueDiscardFailed::OUTCOME_DISCARDED` (also an OVERSIZED row whose signed part verifies), `DriveQueueDiscardFailed::OUTCOME_KEPT_UNVERIFIED` (no authentic identity: kept, exit 1), `OUTCOME_DELETED_UNVERIFIED` (only with `--deleteUnverified`), `OUTCOME_NOT_FOUND`), `DriveQueueResign` (`app:drive:queue:resign`; `DriveQueueResign::findQueueOfEnvelope()`, `DriveQueueResign::OPTION_CONVERT_LEGACY_ROWS`, `DriveQueueResign::OPTION_RETURN_LEGACY_ROWS`) and the other `app:drive:*`
commands of `docs/operations.md` › Commands.
