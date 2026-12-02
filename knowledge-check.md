# Knowledge check 0.1.0

Version: 0.1.0
Since: 24e5443

## Changelog entries

- **API** (`docs/api.md`, `docs/openapi.yaml`): 89 routes in 12 groups — contexts, spaces, nodes/lists/search, — `docs/api.md` (routes A1–L4, access, tokens, data shapes, semantics), `docs/openapi.yaml`; SKILL.md › Request pipeline, Extending › A route; `references/code-map.md` › Controllers
- **Access:** service credentials NORMAL / READ_ONLY (`CLOUDDRIVE_SERVER_CREDENTIALS`, SHA-256 hashes; READ_ONLY — `docs/api.md` 1.2–1.4, `docs/operations.md` › Keys and credentials; SKILL.md › Installation (steps 2, 6), Request pipeline, Troubleshooting (`CREDENTIAL_*`, `CONTEXT_*`); `references/code-map.md` › Security
- **Bytes through the host:** byte routes `/drive-content/*` are internal (`DriveByteRoute`): the host's credential — `docs/api.md` 1.5, 1.7, E4/F3/F4/I16–I19; `docs/operations.md` › Who calls the service; SKILL.md › Request pipeline, Troubleshooting (401 on `/drive-content/*`, 403 `TOKEN_*`); README › Access
- **Semantics:** one transaction per change; operation keys (lease 5 min with lease token, kept 7 days, results as — `docs/api.md` 3.4 (cursors, epoch `<system identifier>.<timeline>.<restore generation>`, failover / PITR, 500 naming the GRANT), 4.1–4.7; `docs/operations.md` › Database (epoch functions, failover), Commands (`feed:new-epoch`); README › Change feed epoch; SKILL.md › Operation (Restore), Troubleshooting (409 rows); `AGENTS.md` › Rules that bite (operation keys, transactions)
- **Uploads by attempt:** every single PUT writes an object of its own and becomes the content by a compare and set — `docs/api.md` F3, I16; `docs/operations.md` › Commands (`app:drive:maintain`), Store probe (why the store rows are not required)
- **Activity:** accesses (`VIEWED`, `DOWNLOADED` with `clientIp`), host events and the context of changes are — `docs/api.md` 1.5 (delivery records VIEWED / DOWNLOADED), 3.1, 3.3; `references/code-map.md` (`DriveActivityEventsService`)
- **Jobs:** Messenger on the Doctrine transport in the service's database without NOTIFY (`drive_ingest`, — `docs/operations.md` › Workers, Pooler; SKILL.md › Operation (Workers), Extending (scanner); `references/code-map.md` › Messages and handlers, Services (scanners, `DriveDoctrineTransportFactory`)
- **Image** `ghcr.io/ddd-framework/ddd-clouddrive-server:<version>`: reference kernel `app/`, nginx and php-fpm as — `docs/operations.md` › Roles of the image, Rollout, Image and lock, Development workspace; README › Running the image; SKILL.md › Installation (as an image)
- **Operations** (`docs/operations.md`): `/healthz`, `/readyz`; `GET /metrics` (Prometheus: queues, scanner, stale — `docs/operations.md` › Environment (rotation), Monitoring, Pooler, Logging; SKILL.md › Operation table
- **Commands:** `app:drive:schema:apply` (extensions `pg_trgm` and `unaccent` as database owner, collation, functions, — `docs/operations.md` › Commands, Database, Store probe; SKILL.md › Installation steps 3–5, Operation; `reconcile --verifyContent` and its exit 1 on the first finding: `docs/operations.md` › Commands, SKILL.md › Import of a 0.9 drive, `references/code-map.md` (`DriveReconcileService`, `DriveReconcile`)
- **Schema:** `excludedTables` leaves out the client's mirror and host tables (`DriveExternal*`, — `docs/operations.md` › Database, Development workspace (a 0.9 drive comes in by the import), Host configuration; SKILL.md › excludedTables, Relationship to the client; `AGENTS.md` › The client
- **Import of a 0.9 drive** (`docs/operations.md` › Import of a 0.9 drive): a host of the embedded drive exports its — `docs/operations.md` › Import of a 0.9 drive (order 0–5, export format, checks and left-out rows, the transaction, `import-objects` with dry run, progress, shards, copy ahead, checks, `--wipeTarget`, classes, size), Commands (options and exit codes); SKILL.md › Import of a 0.9 drive (order, exit codes), Troubleshooting (REFUSED rows, mismatched objects, epoch after an import); `references/code-map.md` › Services, Commands, value objects (`Imports\`); README › Moving a 0.9 drive in; AGENTS.md › Map
- Requirements line (PostgreSQL 15 or later built with ICU; the epoch's functions on the primary) — README › Requirements; `docs/operations.md` › Database (Version, the epoch's functions, failover); SKILL.md › Installation step 1, As a module; `docs/api.md` 3.4 (500 naming the GRANT)
- **Content that cannot be read** (404 `CONTENT_OBJECT_MISSING` on D4, F7, K15; 404 `CONTENT_TOO_LARGE` on D4;
  `DriveServiceNotFoundException`) — `docs/api.md` errors paragraph, D4, F7, K15; `docs/openapi.yaml` (D4, F7, K15
  descriptions, `NotFound` response, `reasonCode` list); `docs/operations.md` › Import of a 0.9 drive step 3, Limits
  (`maxBytesRead`); SKILL.md › Import of a 0.9 drive, Troubleshooting (three 404 rows); `references/code-map.md` ›
  Exceptions, Services (`readVersionContent()`, `copyBlobIntoSpace()`)
- **Import origin** (`importSourceName` / `importProvider` by form, client floor `mgamadeus/ddd-clouddrive` 0.10.1) —
  `docs/api.md` F5; `docs/openapi.yaml` (`pattern` on the import fields); README › Requirements; `AGENTS.md` › The
  client; `docs/operations.md` › Image and lock; SKILL.md › Relationship to the client, Troubleshooting (400 "not a
  valid choice")
- Requirements line in the intro names the client floor 0.10.1 — README › Requirements; SKILL.md › Relationship to the
  client

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `ClamdDriveMalwareScannerService` | src/Domain/CloudDrive/Services/Server/ClamdDriveMalwareScannerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `CloudDriveServerEnvironment` | src/Modules/CloudDriveServer/Kernel/CloudDriveServerEnvironment.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `CloudDriveServerKernel` | src/Modules/CloudDriveServer/Kernel/CloudDriveServerKernel.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `CloudDriveServerModule` | src/Modules/CloudDriveServer/CloudDriveServerModule.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DBDriveActivityEvent` | src/Domain/CloudDrive/Repo/DB/Server/Activities/DBDriveActivityEvent.php | left out: DB* |
| `DBDriveActivityEventModel` | src/Domain/CloudDrive/Repo/DB/Server/Activities/DBDriveActivityEventModel.php | left out: DB*Model |
| `DBDriveActivityEvents` | src/Domain/CloudDrive/Repo/DB/Server/Activities/DBDriveActivityEvents.php | left out: DB* |
| `DBDriveBlob` | src/Domain/CloudDrive/Repo/DB/Server/Blobs/DBDriveBlob.php | left out: DB* |
| `DBDriveBlobModel` | src/Domain/CloudDrive/Repo/DB/Server/Blobs/DBDriveBlobModel.php | left out: DB*Model |
| `DBDriveBlobs` | src/Domain/CloudDrive/Repo/DB/Server/Blobs/DBDriveBlobs.php | left out: DB* |
| `DBDriveCallContext` | src/Domain/CloudDrive/Repo/DB/Server/Contexts/DBDriveCallContext.php | left out: DB* |
| `DBDriveCallContextModel` | src/Domain/CloudDrive/Repo/DB/Server/Contexts/DBDriveCallContextModel.php | left out: DB*Model |
| `DBDriveCallContexts` | src/Domain/CloudDrive/Repo/DB/Server/Contexts/DBDriveCallContexts.php | left out: DB* |
| `DBDriveChangeEvent` | src/Domain/CloudDrive/Repo/DB/Server/Changes/DBDriveChangeEvent.php | left out: DB* |
| `DBDriveChangeEventModel` | src/Domain/CloudDrive/Repo/DB/Server/Changes/DBDriveChangeEventModel.php | left out: DB*Model |
| `DBDriveChangeEvents` | src/Domain/CloudDrive/Repo/DB/Server/Changes/DBDriveChangeEvents.php | left out: DB* |
| `DBDriveFileVersion` | src/Domain/CloudDrive/Repo/DB/Server/Versions/DBDriveFileVersion.php | left out: DB* |
| `DBDriveFileVersionModel` | src/Domain/CloudDrive/Repo/DB/Server/Versions/DBDriveFileVersionModel.php | left out: DB*Model |
| `DBDriveFileVersions` | src/Domain/CloudDrive/Repo/DB/Server/Versions/DBDriveFileVersions.php | left out: DB* |
| `DBDriveNode` | src/Domain/CloudDrive/Repo/DB/Server/Nodes/DBDriveNode.php | left out: DB* |
| `DBDriveNodeModel` | src/Domain/CloudDrive/Repo/DB/Server/Nodes/DBDriveNodeModel.php | left out: DB*Model |
| `DBDriveNodes` | src/Domain/CloudDrive/Repo/DB/Server/Nodes/DBDriveNodes.php | left out: DB* |
| `DBDriveOperation` | src/Domain/CloudDrive/Repo/DB/Server/Operations/DBDriveOperation.php | left out: DB* |
| `DBDriveOperationModel` | src/Domain/CloudDrive/Repo/DB/Server/Operations/DBDriveOperationModel.php | left out: DB*Model |
| `DBDriveOperations` | src/Domain/CloudDrive/Repo/DB/Server/Operations/DBDriveOperations.php | left out: DB* |
| `DBDriveRestoreGeneration` | src/Domain/CloudDrive/Repo/DB/Server/Feed/DBDriveRestoreGeneration.php | left out: DB* |
| `DBDriveRestoreGenerationModel` | src/Domain/CloudDrive/Repo/DB/Server/Feed/DBDriveRestoreGenerationModel.php | left out: DB*Model |
| `DBDriveRestoreGenerations` | src/Domain/CloudDrive/Repo/DB/Server/Feed/DBDriveRestoreGenerations.php | left out: DB* |
| `DBDriveSpace` | src/Domain/CloudDrive/Repo/DB/Server/Spaces/DBDriveSpace.php | left out: DB* |
| `DBDriveSpaceModel` | src/Domain/CloudDrive/Repo/DB/Server/Spaces/DBDriveSpaceModel.php | left out: DB*Model |
| `DBDriveSpaceScopeKey` | src/Domain/CloudDrive/Repo/DB/Server/Spaces/DBDriveSpaceScopeKey.php | left out: DB* |
| `DBDriveSpaceScopeKeyModel` | src/Domain/CloudDrive/Repo/DB/Server/Spaces/DBDriveSpaceScopeKeyModel.php | left out: DB*Model |
| `DBDriveSpaceScopeKeys` | src/Domain/CloudDrive/Repo/DB/Server/Spaces/DBDriveSpaceScopeKeys.php | left out: DB* |
| `DBDriveSpaceScopedEntity` | src/Domain/CloudDrive/Repo/DB/Server/DBDriveSpaceScopedEntity.php | left out: DB* |
| `DBDriveSpaces` | src/Domain/CloudDrive/Repo/DB/Server/Spaces/DBDriveSpaces.php | left out: DB* |
| `DBDriveTransfer` | src/Domain/CloudDrive/Repo/DB/Server/Transfers/DBDriveTransfer.php | left out: DB* |
| `DBDriveTransferModel` | src/Domain/CloudDrive/Repo/DB/Server/Transfers/DBDriveTransferModel.php | left out: DB*Model |
| `DBDriveTransfers` | src/Domain/CloudDrive/Repo/DB/Server/Transfers/DBDriveTransfers.php | left out: DB* |
| `DBDriveWorkingCopies` | src/Domain/CloudDrive/Repo/DB/Server/WorkingCopies/DBDriveWorkingCopies.php | left out: DB* |
| `DBDriveWorkingCopy` | src/Domain/CloudDrive/Repo/DB/Server/WorkingCopies/DBDriveWorkingCopy.php | left out: DB* |
| `DBDriveWorkingCopyEntries` | src/Domain/CloudDrive/Repo/DB/Server/WorkingCopies/DBDriveWorkingCopyEntries.php | left out: DB* |
| `DBDriveWorkingCopyEntry` | src/Domain/CloudDrive/Repo/DB/Server/WorkingCopies/DBDriveWorkingCopyEntry.php | left out: DB* |
| `DBDriveWorkingCopyEntryModel` | src/Domain/CloudDrive/Repo/DB/Server/WorkingCopies/DBDriveWorkingCopyEntryModel.php | left out: DB*Model |
| `DBDriveWorkingCopyModel` | src/Domain/CloudDrive/Repo/DB/Server/WorkingCopies/DBDriveWorkingCopyModel.php | left out: DB*Model |
| `DriveAcknowledgeRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveAcknowledgeRequestDto.php | docs/api.md |
| `DriveActivityEvent` | src/Domain/CloudDrive/Entities/Server/Activities/DriveActivityEvent.php | docs/api.md |
| `DriveActivityEvents` | src/Domain/CloudDrive/Entities/Server/Activities/DriveActivityEvents.php | docs/api.md |
| `DriveActivityEventsService` | src/Domain/CloudDrive/Services/Server/DriveActivityEventsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAfterCommitService` | src/Domain/CloudDrive/Services/Server/DriveAfterCommitService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAfterCommitWork` | src/Domain/CloudDrive/Entities/Server/Transactions/DriveAfterCommitWork.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlob` | src/Domain/CloudDrive/Entities/Server/Blobs/DriveBlob.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobCopyRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveBlobCopyRequestDto.php | docs/api.md |
| `DriveBlobDeliveryRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveBlobDeliveryRequestDto.php | docs/api.md |
| `DriveBlobGetResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveBlobGetResponseDto.php | docs/api.md |
| `DriveBlobIngestRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveBlobIngestRequestDto.php | docs/api.md |
| `DriveBlobRenditionRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveBlobRenditionRequestDto.php | docs/api.md |
| `DriveBlobRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveBlobRequestDto.php | left out: *RequestDto |
| `DriveBlobs` | src/Domain/CloudDrive/Entities/Server/Blobs/DriveBlobs.php | docs/api.md |
| `DriveBlobsService` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBulkAndTransfersController` | src/Presentation/Api/Server/CloudDrive/DriveBulkAndTransfersController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveByteRoute` | src/Presentation/Api/Server/CloudDrive/Security/DriveByteRoute.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveCallBinding` | src/Presentation/Api/Server/CloudDrive/Security/DriveCallBinding.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveCallClaims` | src/Domain/CloudDrive/Entities/Server/Contexts/DriveCallClaims.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveCallContext` | src/Domain/CloudDrive/Entities/Server/Contexts/DriveCallContext.php | docs/api.md |
| `DriveCallContextRegisterRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveCallContextRegisterRequestDto.php | docs/api.md |
| `DriveCallContextRegisterResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveCallContextRegisterResponseDto.php | docs/api.md |
| `DriveCallContextService` | src/Domain/CloudDrive/Services/Server/DriveCallContextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveCallContexts` | src/Domain/CloudDrive/Entities/Server/Contexts/DriveCallContexts.php | docs/api.md |
| `DriveCallContextsService` | src/Domain/CloudDrive/Services/Server/DriveCallContextsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveChangeEvent` | src/Domain/CloudDrive/Entities/Server/Changes/DriveChangeEvent.php | docs/api.md |
| `DriveChangeEventListItem` | src/Domain/CloudDrive/Entities/Server/Changes/DriveChangeEventListItem.php | docs/api.md |
| `DriveChangeEvents` | src/Domain/CloudDrive/Entities/Server/Changes/DriveChangeEvents.php | docs/api.md |
| `DriveChangeEventsListResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveChangeEventsListResponseDto.php | docs/api.md |
| `DriveChangeSequenceResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveChangeSequenceResponseDto.php | docs/api.md |
| `DriveChangesService` | src/Domain/CloudDrive/Services/Server/DriveChangesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveCommitRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveCommitRequestDto.php | docs/api.md |
| `DriveCommitResultResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveCommitResultResponseDto.php | docs/api.md |
| `DriveContentBytesController` | src/Presentation/Api/Server/CloudDrive/DriveContentBytesController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentController` | src/Presentation/Api/Server/CloudDrive/DriveContentController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentDeliveryRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveContentDeliveryRequestDto.php | docs/api.md |
| `DriveContentDeliveryResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveContentDeliveryResponseDto.php | docs/api.md |
| `DriveContentGrantsService` | src/Domain/CloudDrive/Services/Server/DriveContentGrantsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentStreamsService` | src/Domain/CloudDrive/Services/Server/DriveContentStreamsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentTokensService` | src/Domain/CloudDrive/Services/Server/DriveContentTokensService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContextVerifier` | src/Presentation/Api/Server/CloudDrive/Security/DriveContextVerifier.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContextsController` | src/Presentation/Api/Server/CloudDrive/DriveContextsController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveCopyOriginsService` | src/Domain/CloudDrive/Services/Server/DriveCopyOriginsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveCursorEpochConflictException` | src/Modules/CloudDriveServer/Exceptions/DriveCursorEpochConflictException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDeliveryToken` | src/Domain/CloudDrive/Entities/Server/Tokens/DriveDeliveryToken.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDiscardRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveDiscardRequestDto.php | docs/api.md |
| `DriveDoctrineTransportFactory` | src/Domain/CloudDrive/Services/Server/Messenger/DriveDoctrineTransportFactory.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFeedController` | src/Presentation/Api/Server/CloudDrive/DriveFeedController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFeedCursor` | src/Domain/CloudDrive/Entities/Server/Changes/DriveFeedCursor.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFeedGetRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveFeedGetRequestDto.php | left out: *RequestDto |
| `DriveFeedGetResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveFeedGetResponseDto.php | docs/api.md |
| `DriveFileCopyOrigin` | src/Domain/CloudDrive/Entities/Server/Versions/DriveFileCopyOrigin.php | docs/api.md |
| `DriveFileCopyRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveFileCopyRequestDto.php | docs/api.md |
| `DriveFileVersion` | src/Domain/CloudDrive/Entities/Server/Versions/DriveFileVersion.php | docs/api.md |
| `DriveFileVersionListItem` | src/Domain/CloudDrive/Entities/Server/Versions/DriveFileVersionListItem.php | docs/api.md |
| `DriveFileVersionState` | src/Domain/CloudDrive/Entities/Server/Versions/DriveFileVersionState.php | docs/api.md |
| `DriveFileVersionStates` | src/Domain/CloudDrive/Entities/Server/Versions/DriveFileVersionStates.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFileVersionStatesResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveFileVersionStatesResponseDto.php | docs/api.md |
| `DriveFileVersions` | src/Domain/CloudDrive/Entities/Server/Versions/DriveFileVersions.php | docs/api.md |
| `DriveFileWrite` | src/Domain/CloudDrive/Entities/Server/Versions/DriveFileWrite.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFileWriteFields` | src/Domain/CloudDrive/Entities/Server/Versions/DriveFileWriteFields.php | docs/api.md |
| `DriveFolderPathRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveFolderPathRequestDto.php | docs/api.md |
| `DriveFreeNameGetRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveFreeNameGetRequestDto.php | docs/api.md |
| `DriveFreeNameResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveFreeNameResponseDto.php | docs/api.md |
| `DriveHostEventRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveHostEventRequestDto.php | docs/api.md |
| `DriveHostEventResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveHostEventResponseDto.php | docs/api.md |
| `DriveImportLegacy` | src/Symfony/Commands/CloudDrive/DriveImportLegacy.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveImportObjects` | src/Symfony/Commands/CloudDrive/DriveImportObjects.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIngestVersionHandler` | src/Domain/CloudDrive/MessageHandlers/DriveIngestVersionHandler.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIngestVersionMessage` | src/Domain/CloudDrive/MessageHandlers/DriveIngestVersionMessage.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveJobContextTrait` | src/Domain/CloudDrive/MessageHandlers/DriveJobContextTrait.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveLegacyExportBundle` | src/Domain/CloudDrive/Entities/Server/Imports/DriveLegacyExportBundle.php | docs/operations.md |
| `DriveLegacyExportTable` | src/Domain/CloudDrive/Entities/Server/Imports/DriveLegacyExportTable.php | docs/operations.md |
| `DriveLegacyExportTables` | src/Domain/CloudDrive/Entities/Server/Imports/DriveLegacyExportTables.php | docs/operations.md |
| `DriveLegacyImportReport` | src/Domain/CloudDrive/Entities/Server/Imports/DriveLegacyImportReport.php | docs/operations.md |
| `DriveLegacyImportService` | src/Domain/CloudDrive/Services/Server/DriveLegacyImportService.php | docs/operations.md |
| `DriveLegacyImportTableCount` | src/Domain/CloudDrive/Entities/Server/Imports/DriveLegacyImportTableCount.php | docs/operations.md |
| `DriveLegacyImportTableCounts` | src/Domain/CloudDrive/Entities/Server/Imports/DriveLegacyImportTableCounts.php | docs/operations.md |
| `DriveLegacySkippedRows` | src/Domain/CloudDrive/Entities/Server/Imports/DriveLegacySkippedRows.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveLegacySkippedTableRows` | src/Domain/CloudDrive/Entities/Server/Imports/DriveLegacySkippedTableRows.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveLegacySpaceAnchor` | src/Domain/CloudDrive/Entities/Server/Imports/DriveLegacySpaceAnchor.php | docs/operations.md |
| `DriveLegacySpaceAnchors` | src/Domain/CloudDrive/Entities/Server/Imports/DriveLegacySpaceAnchors.php | docs/operations.md |
| `DriveMaintenanceService` | src/Domain/CloudDrive/Services/Server/DriveMaintenanceService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveMalwareScanner` | src/Domain/CloudDrive/Services/Server/DriveMalwareScanner.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveMalwareScannersService` | src/Domain/CloudDrive/Services/Server/DriveMalwareScannersService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveMetricsController` | src/Presentation/Api/Server/CloudDrive/DriveMetricsController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNode` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNode.php | docs/api.md |
| `DriveNodeBytesGetRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveNodeBytesGetRequestDto.php | docs/api.md |
| `DriveNodeListItem` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeListItem.php | docs/api.md |
| `DriveNodeListQuery` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodeListQuery.php | docs/api.md |
| `DriveNodes` | src/Domain/CloudDrive/Entities/Server/Nodes/DriveNodes.php | docs/api.md |
| `DriveNodesController` | src/Presentation/Api/Server/CloudDrive/DriveNodesController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodesPurgeRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveNodesPurgeRequestDto.php | docs/api.md |
| `DriveNodesService` | src/Domain/CloudDrive/Services/Server/DriveNodesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveNodesSystemQueryRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveNodesSystemQueryRequestDto.php | docs/api.md |
| `DriveObjectImportReport` | src/Domain/CloudDrive/Entities/Server/Imports/DriveObjectImportReport.php | docs/operations.md |
| `DriveObjectImportService` | src/Domain/CloudDrive/Services/Server/DriveObjectImportService.php | docs/operations.md |
| `DriveOfficeRenditionHandler` | src/Domain/CloudDrive/MessageHandlers/DriveOfficeRenditionHandler.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionMessage` | src/Domain/CloudDrive/MessageHandlers/DriveOfficeRenditionMessage.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionSettings` | src/Domain/CloudDrive/Entities/Server/Renditions/DriveOfficeRenditionSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOfficeRenditionsService` | src/Domain/CloudDrive/Services/Server/DriveOfficeRenditionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOperation` | src/Domain/CloudDrive/Entities/Server/Operations/DriveOperation.php | docs/api.md |
| `DriveOperationClaim` | src/Domain/CloudDrive/Entities/Server/Operations/DriveOperationClaim.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOperations` | src/Domain/CloudDrive/Entities/Server/Operations/DriveOperations.php | docs/api.md |
| `DriveOperationsService` | src/Domain/CloudDrive/Services/Server/DriveOperationsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveProbesController` | src/Presentation/Api/Server/CloudDrive/DriveProbesController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DrivePullRequestRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DrivePullRequestRequestDto.php | left out: *RequestDto |
| `DrivePullRequestResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DrivePullRequestResponseDto.php | docs/api.md |
| `DriveReasonCodes` | src/Modules/CloudDriveServer/Exceptions/DriveReasonCodes.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveReconcileService` | src/Domain/CloudDrive/Services/Server/DriveReconcileService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveReleaseHeaderSubscriber` | src/Presentation/Api/Server/CloudDrive/Security/DriveReleaseHeaderSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveReleasedBlobGetRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveReleasedBlobGetRequestDto.php | docs/api.md |
| `DriveReleasedBlobResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveReleasedBlobResponseDto.php | docs/api.md |
| `DriveRequestSubscriber` | src/Presentation/Api/Server/CloudDrive/Security/DriveRequestSubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveRestoreGeneration` | src/Domain/CloudDrive/Entities/Server/Feed/DriveRestoreGeneration.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveRestoreGenerations` | src/Domain/CloudDrive/Entities/Server/Feed/DriveRestoreGenerations.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveRestoreGenerationsService` | src/Domain/CloudDrive/Services/Server/DriveRestoreGenerationsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveRestoreGrant` | src/Domain/CloudDrive/Entities/Server/Content/DriveRestoreGrant.php | docs/api.md |
| `DriveRestoreGrantRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveRestoreGrantRequestDto.php | docs/api.md |
| `DriveRestoreGrantResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveRestoreGrantResponseDto.php | docs/api.md |
| `DriveRoute` | src/Presentation/Api/Server/CloudDrive/Security/DriveRoute.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveRunningOperation` | src/Domain/CloudDrive/Entities/Server/Operations/DriveRunningOperation.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSchemaApply` | src/Symfony/Commands/CloudDrive/DriveSchemaApply.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveScopeGrant` | src/Domain/CloudDrive/Entities/Server/Contexts/DriveScopeGrant.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveScopeGrants` | src/Domain/CloudDrive/Entities/Server/Contexts/DriveScopeGrants.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSearchService` | src/Domain/CloudDrive/Services/Server/DriveSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServerEntityTrait` | src/Domain/CloudDrive/Entities/Server/DriveServerEntityTrait.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServerResponses` | src/Presentation/Api/Server/CloudDrive/DriveServerResponses.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveServiceBadRequestException` | src/Modules/CloudDriveServer/Exceptions/DriveServiceBadRequestException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceConflictException` | src/Modules/CloudDriveServer/Exceptions/DriveServiceConflictException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceController` | src/Presentation/Api/Server/CloudDrive/DriveServiceController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceCredentials` | src/Presentation/Api/Server/CloudDrive/Security/DriveServiceCredentials.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceForbiddenException` | src/Modules/CloudDriveServer/Exceptions/DriveServiceForbiddenException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceNotFoundException` | src/Modules/CloudDriveServer/Exceptions/DriveServiceNotFoundException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceSettingsResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveServiceSettingsResponseDto.php | docs/api.md |
| `DriveServiceStatusController` | src/Presentation/Api/Server/CloudDrive/DriveServiceStatusController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceStatusResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveServiceStatusResponseDto.php | docs/api.md |
| `DriveServiceUnauthorizedException` | src/Modules/CloudDriveServer/Exceptions/DriveServiceUnauthorizedException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceUnavailableException` | src/Modules/CloudDriveServer/Exceptions/DriveServiceUnavailableException.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSizeLimitedMalwareScanner` | src/Domain/CloudDrive/Services/Server/DriveSizeLimitedMalwareScanner.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveSpace` | src/Domain/CloudDrive/Entities/Server/Spaces/DriveSpace.php | docs/api.md |
| `DriveSpaceEnsureRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveSpaceEnsureRequestDto.php | docs/api.md |
| `DriveSpaceEnsureResult` | src/Domain/CloudDrive/Entities/Server/Spaces/DriveSpaceEnsureResult.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSpaceEraseResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveSpaceEraseResponseDto.php | docs/api.md |
| `DriveSpaceKeyRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveSpaceKeyRequestDto.php | left out: *RequestDto |
| `DriveSpaceKindSettings` | src/Domain/CloudDrive/Entities/Server/Settings/DriveSpaceKindSettings.php | docs/api.md |
| `DriveSpaceKindSettingsList` | src/Domain/CloudDrive/Entities/Server/Settings/DriveSpaceKindSettingsList.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSpaceLimitsRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveSpaceLimitsRequestDto.php | docs/api.md |
| `DriveSpaceScopeKey` | src/Domain/CloudDrive/Entities/Server/Spaces/DriveSpaceScopeKey.php | docs/api.md |
| `DriveSpaceScopeKeys` | src/Domain/CloudDrive/Entities/Server/Spaces/DriveSpaceScopeKeys.php | docs/api.md |
| `DriveSpaceScopeKeysRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveSpaceScopeKeysRequestDto.php | docs/api.md |
| `DriveSpaceScopeKeysService` | src/Domain/CloudDrive/Services/Server/DriveSpaceScopeKeysService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSpaceSettingsRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveSpaceSettingsRequestDto.php | docs/api.md |
| `DriveSpaceTransferHandler` | src/Domain/CloudDrive/MessageHandlers/DriveSpaceTransferHandler.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSpaceTransferMessage` | src/Domain/CloudDrive/MessageHandlers/DriveSpaceTransferMessage.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSpaceTransferResult` | src/Domain/CloudDrive/Entities/Server/Transfers/DriveSpaceTransferResult.php | docs/api.md |
| `DriveSpaceTransfersService` | src/Domain/CloudDrive/Services/Server/DriveSpaceTransfersService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSpaces` | src/Domain/CloudDrive/Entities/Server/Spaces/DriveSpaces.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveSpacesController` | src/Presentation/Api/Server/CloudDrive/DriveSpacesController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSpacesQueryRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveSpacesQueryRequestDto.php | docs/api.md |
| `DriveSpacesService` | src/Domain/CloudDrive/Services/Server/DriveSpacesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveStageRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveStageRequestDto.php | docs/api.md |
| `DriveStagedBlobRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveStagedBlobRequestDto.php | docs/api.md |
| `DriveStagedBlobResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveStagedBlobResponseDto.php | docs/api.md |
| `DriveStagedUpload` | src/Domain/CloudDrive/Entities/Server/WorkingCopies/DriveStagedUpload.php | docs/api.md |
| `DriveStagedUploadsResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveStagedUploadsResponseDto.php | docs/api.md |
| `DriveStoreProbeResult` | src/Domain/CloudDrive/Entities/Server/StoreProbes/DriveStoreProbeResult.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveStoreProbeResults` | src/Domain/CloudDrive/Entities/Server/StoreProbes/DriveStoreProbeResults.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveStoreProbeService` | src/Domain/CloudDrive/Services/Server/DriveStoreProbeService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveStoreVersionCount` | src/Domain/CloudDrive/Entities/Server/StoreProbes/DriveStoreVersionCount.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveStoredObjectDigest` | src/Domain/CloudDrive/Entities/Server/Imports/DriveStoredObjectDigest.php | docs/operations.md |
| `DriveStoredOperation` | src/Domain/CloudDrive/Entities/Server/Operations/DriveStoredOperation.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveStreamingMalwareScanner` | src/Domain/CloudDrive/Services/Server/DriveStreamingMalwareScanner.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveSvgSanitizerService` | src/Domain/CloudDrive/Services/Server/DriveSvgSanitizerService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSystemBlobsController` | src/Presentation/Api/Server/CloudDrive/DriveSystemBlobsController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSystemFolderSettings` | src/Domain/CloudDrive/Entities/Server/Settings/DriveSystemFolderSettings.php | docs/api.md |
| `DriveSystemFolderSettingsList` | src/Domain/CloudDrive/Entities/Server/Settings/DriveSystemFolderSettingsList.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveSystemSpacesController` | src/Presentation/Api/Server/CloudDrive/DriveSystemSpacesController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTextMergeService` | src/Domain/CloudDrive/Services/Server/DriveTextMergeService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTokenLogRedactionProcessor` | src/Presentation/Api/Server/CloudDrive/Security/DriveTokenLogRedactionProcessor.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTransactionsService` | src/Domain/CloudDrive/Services/Server/DriveTransactionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTransfer` | src/Domain/CloudDrive/Entities/Server/Transfers/DriveTransfer.php | docs/api.md |
| `DriveTransferGetRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveTransferGetRequestDto.php | docs/api.md |
| `DriveTransferSettings` | src/Domain/CloudDrive/Entities/Server/Uploads/DriveTransferSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTransfers` | src/Domain/CloudDrive/Entities/Server/Transfers/DriveTransfers.php | docs/api.md |
| `DriveTransfersService` | src/Domain/CloudDrive/Services/Server/DriveTransfersService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTypePoliciesService` | src/Domain/CloudDrive/Services/Server/DriveTypePoliciesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveUploadBytesResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveUploadBytesResponseDto.php | docs/api.md |
| `DriveUploadCancelResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveUploadCancelResponseDto.php | docs/api.md |
| `DriveUploadCompleteRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveUploadCompleteRequestDto.php | docs/api.md |
| `DriveUploadObject` | src/Domain/CloudDrive/Entities/Server/Uploads/DriveUploadObject.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveUploadPartBytesRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveUploadPartBytesRequestDto.php | left out: *RequestDto |
| `DriveUploadReservation` | src/Domain/CloudDrive/Entities/Server/Uploads/DriveUploadReservation.php | docs/api.md |
| `DriveUploadToken` | src/Domain/CloudDrive/Entities/Server/Tokens/DriveUploadToken.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveUploadsController` | src/Presentation/Api/Server/CloudDrive/DriveUploadsController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveVersionRescanRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveVersionRescanRequestDto.php | docs/api.md |
| `DriveVersionRescanResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveVersionRescanResponseDto.php | docs/api.md |
| `DriveVersionsController` | src/Presentation/Api/Server/CloudDrive/DriveVersionsController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveVersionsQueryRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveVersionsQueryRequestDto.php | docs/api.md |
| `DriveVersionsService` | src/Domain/CloudDrive/Services/Server/DriveVersionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveWorkingCopies` | src/Domain/CloudDrive/Entities/Server/WorkingCopies/DriveWorkingCopies.php | docs/api.md |
| `DriveWorkingCopiesController` | src/Presentation/Api/Server/CloudDrive/DriveWorkingCopiesController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveWorkingCopiesService` | src/Domain/CloudDrive/Services/Server/DriveWorkingCopiesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveWorkingCopy` | src/Domain/CloudDrive/Entities/Server/WorkingCopies/DriveWorkingCopy.php | docs/api.md |
| `DriveWorkingCopyChangesRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveWorkingCopyChangesRequestDto.php | left out: *RequestDto |
| `DriveWorkingCopyChangesResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveWorkingCopyChangesResponseDto.php | docs/api.md |
| `DriveWorkingCopyEntries` | src/Domain/CloudDrive/Entities/Server/WorkingCopies/DriveWorkingCopyEntries.php | docs/api.md |
| `DriveWorkingCopyEntriesRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveWorkingCopyEntriesRequestDto.php | left out: *RequestDto |
| `DriveWorkingCopyEntriesResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveWorkingCopyEntriesResponseDto.php | docs/api.md |
| `DriveWorkingCopyEntry` | src/Domain/CloudDrive/Entities/Server/WorkingCopies/DriveWorkingCopyEntry.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveWorkingCopyFile` | src/Domain/CloudDrive/Entities/Server/WorkingCopies/DriveWorkingCopyFile.php | docs/api.md |
| `DriveWorkingCopyFilesResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveWorkingCopyFilesResponseDto.php | docs/api.md |
| `DriveWorkingCopyGetResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveWorkingCopyGetResponseDto.php | docs/api.md |
| `DriveWorkingCopyKeyRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveWorkingCopyKeyRequestDto.php | left out: *RequestDto |
| `DriveWorkingCopyRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveWorkingCopyRequestDto.php | left out: *RequestDto |
| `DriveWorkingCopyToken` | src/Domain/CloudDrive/Entities/Server/Tokens/DriveWorkingCopyToken.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the package. Read the whole knowledge (README, AGENTS.md, CLAUDE.md,
  CHANGELOG.md, `docs/api.md`, `docs/operations.md`, the skill) against `src/`, `app/`, `config/`, `Dockerfile`,
  `docker/`, `.github/workflows/` and the client `mgamadeus/ddd-clouddrive` 0.10 (its README › Upgrade from 0.9).
  `ddd-knowledge-check check --since 24e5443` (first commit, an empty skeleton; no tag exists): before the pass 96 new
  symbols not named and 48 consistency findings (46 of them only because `vendor/` lacked the unreleased client; run
  with a local install of the client, 2 remained); after the pass 0 / 0.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` (new with the
  package). Description rewritten to surface the image name, own kernel, env prefix, store probe, feed epoch, probes,
  `/metrics`, `X-App-Release`, PgBouncer, graceful stop, secret rotation and malware scanners, with triggers "deploying
  or upgrading the drive service", "choosing a bucket", "rotating a secret", "adding a route or scanner", 403 `TOKEN_*`,
  409 `CURSOR_FROM_OTHER_EPOCH` (988 chars, no `#`, double-quoted). Body: installation as an image and as a module in an
  own kernel, an Operation table (probes, metrics, status, release header, workers, maintenance, restore, rotation,
  pooler, rollout, logs), Relationship to the client, Extending (route, scanner, space kinds), six new troubleshooting
  rows.
- References and READMEs updated: new `references/code-map.md` (module and kernel, controllers per route group,
  security, services, scanner contracts, messages, server entities and value objects, exceptions, commands); README
  rewritten from a stub (what it is, requirements, running the image, as a module, documentation links, contributing);
  AGENTS.md gains the skill row in the map, "The client" and "Contributing: versions and commit messages"; CHANGELOG's
  Unreleased entry restated as the first release (89 routes, not 88; no "fixed" / "again" entries for states that were
  never released); `docs/operations.md` › Development workspace says how a drive from a client 0.9 host gets into the
  service; `knowledge-check.json` drops the two clamd directive exceptions that excluded nothing.
- Stale knowledge removed: SKILL.md said `Accounts` stays in the schema for the client's `DriveSpace::$account` foreign
  key — client 0.10 removed it, `Accounts` is excluded (now matches `app/config/app/Base/Repo/database.php`); its
  excludedTables list lacked `DriveOutboxEntries`, `DriveFeedConsumerCursors`; installation step 1 said "build the
  image" although the release publishes it. AGENTS.md "Pending client changes" listed changes client 0.10 already
  carries (principal keys, `spaceKey` / `spaceSeq` / `txid`, token and staged-upload value objects, no duplicated
  handlers or commands; the pending-duplicates list is empty) — replaced. `docs/api.md` I18 named a request DTO that does
  not exist (`DriveStagedBlobCompleteRequestDto`; the route takes `DriveStagedBlobRequestDto`, the service lists the
  parts itself; `docs/openapi.yaml` description aligned). AGENTS.md's placeholder `ClientClass::…` span reworded.
  The client's skill and README link here by name (`ddd-module-clouddrive-server-specialist`, "docs/api.md of
  mgamadeus/ddd-clouddrive-server") — both still hold.
- Left for the maintainer (code or release files, outside this pass): `composer.json` has no `version` and no
  `composer.lock` is committed — the release workflow checks both (tag = `composer.json` version, lock present);
  `app/bin/console`'s docblock names `/app/app/bin/console` and uid 10001, the image uses `/srv/clouddrive` and
  `www-data`.
- Delta pass after `599eb52` (a fresh session; commits: import of a 0.9 drive with `app:drive:import-0.9`,
  `app:drive:import-objects` and `reconcile --verifyContent`; the feed epoch with the WAL timeline; a test helper
  split): read `git diff 599eb52..HEAD` against the knowledge. Added: the PostgreSQL minimum (15, built with ICU —
  verified in code: `DriveNode`'s unique name index carries `nullsNotDistinct`, Core's PostgreSQL renderer gives every
  text column the ICU nondeterministic collation `ddd_ci_ai`, the feed uses `xid8` / `pg_current_snapshot()`) in README,
  CHANGELOG, `docs/operations.md` › Database and SKILL.md; the epoch's functions and the 500 naming the `GRANT` in
  CHANGELOG, `docs/api.md` 3.4 and a SKILL troubleshooting row (a standby fails differently: no GRANT hint); step 0 of
  the import order (empty database, schema job, write stop) in `docs/operations.md`; the order and exit codes of the
  import commands in SKILL.md and the Commands table (`import-objects` exits 2 for a missing `--sourceStore` or a
  malformed `--shard`); README bullets for the import and the epoch; AGENTS.md map; code map names the command classes
  `DriveImportLegacy`, `DriveImportObjects`, `DriveReconcile`. SKILL description: "import-objects (0.9 migration)",
  "moving a 0.9 drive in", "a restore or failover" (1019 chars, no `#`, double-quoted). 16 new symbols in the table.
- Delta pass after `996bdf5` (a fresh session; commits `475b759` missing or too large content as 404 with a reason,
  `2eeca6a` client floor 0.10.1): read both diffs against the knowledge. The CHANGELOG had the change as a "Fix:"
  bullet for states never released (a 500 on F7 / K15, the old D4 sentence) and without the client version: restated
  as two first-release bullets ("Content that cannot be read", "Import origin") and the floor in the intro. Added: the
  floor 0.10.1 in README › Requirements, AGENTS.md › The client, SKILL.md › Relationship to the client,
  `docs/operations.md` › Image and lock; the 404 meaning in `docs/api.md`'s errors paragraph and the openapi `NotFound`
  response; K15's openapi description; `pattern` on the openapi import fields; the window of the object import
  (`CONTENT_OBJECT_MISSING` until `import-objects` reached a blob) in `docs/operations.md` step 3 and SKILL.md › Import
  of a 0.9 drive; `CONTENT_TOO_LARGE` at `maxBytesRead`; SKILL troubleshooting rows for 404 `CONTENT_OBJECT_MISSING`,
  404 `CONTENT_TOO_LARGE` and the 400 "not a valid choice" of a client below 0.10.1 (the restore row narrowed to the
  404 without `reasonCode` after `reconcile --apply`); code map rows for `readVersionContent()` and
  `copyBlobIntoSpace()`. SKILL description: "a 404 CONTENT_OBJECT_MISSING, a 400 on importSourceName" (1020 chars, no
  `#`, double-quoted; shortened elsewhere: worker list, `kid`/`cb`). Doc comments in `src/` checked, all correct. 1 new
  symbol in the table. `ddd-knowledge-check check --since 24e5443`: 0 not named, 0 consistency findings.
- Trigger questions (1–2 per area, a fresh session picks the right skill):
  1. "How do I deploy the drive service next to our app — which image and which env vars?" →
     `ddd-module-clouddrive-server-specialist` (description: "image ghcr.io/…", "CLOUDDRIVE_SERVER_* env", "deploying
     the drive service"); SKILL › Installation, `docs/operations.md` › Environment.
  2. "Can I run the drive server inside my own Symfony kernel instead of the image?" → same skill ("own kernel");
     SKILL › As a module.
  3. "Which S3 provider can we use for the drive bucket?" → same skill ("choosing a bucket", "store-probe");
     `docs/operations.md` › Store probe.
  4. "How do I rotate the drive token secret without breaking uploads in flight?" → same skill ("rotating a secret");
     SKILL › Operation, `docs/operations.md` › Rotating the token secret.
  5. "What should Prometheus scrape and alert on for the drive?" → same skill ("/metrics", "probes"); `docs/operations.md`
     › Monitoring.
  6. "The drive messages pile up / drive_failed is not empty" → same skill ("a worker does not drain"); SKILL ›
     Troubleshooting, `docs/operations.md` › Workers.
  7. "We restored the drive database from a backup — what now?" → same skill ("CURSOR_FROM_OTHER_EPOCH", "a restore
     left objects missing", "feed:new-epoch", "reconcile"); SKILL › Operation › Restore; the host side: client skill
     `ddd-module-clouddrive-specialist` (feed halts after a service restore).
  8. "Does the drive service work through PgBouncer in transaction mode?" → same skill ("PgBouncer");
     `docs/operations.md` › Pooler.
  9. "Our host gets 401 CONTEXT_INVALID / 403 TOKEN_INVALID from the drive" → same skill (description names both);
     the host's signing side → `ddd-module-clouddrive-specialist` ("a drive call answers 401, 403").
  10. "How do I add a new route / plug in another virus scanner?" → same skill ("adding a route or scanner"); SKILL ›
      Extending, `references/code-map.md`.
  11. "We are on ddd-clouddrive 0.9 — how do we move to the service?" → client skill `ddd-module-clouddrive-specialist`
      ("upgrading a host from 0.9") for the host steps; this skill ("upgrading the drive service") › Relationship to the
      client for the service side.
  12. "We move our embedded 0.9 drive into the service — which commands, in which order, and can the bucket be copied
      before the downtime?" → this skill ("import-0.9, import-objects (0.9 migration)", "moving a 0.9 drive in"); SKILL ›
      Import of a 0.9 drive, `docs/operations.md` › Import of a 0.9 drive (steps 0–5, copy ahead); the host's export
      and reset: client skill `ddd-module-clouddrive-specialist`.
  13. "After the database failover all hosts' feeds answer 409 CURSOR_FROM_OTHER_EPOCH / the feed answers 500 naming
      GRANT EXECUTE" → this skill ("CURSOR_FROM_OTHER_EPOCH", "a restore or failover"); `docs/api.md` 3.4 (epoch with
      the timeline), `docs/operations.md` › Database, SKILL › Troubleshooting.
  14. "Copying a file into the agent's drive answers 404 CONTENT_OBJECT_MISSING / an import from the media library
      answers 400 importSourceName is not a valid choice" → this skill ("a 404 CONTENT_OBJECT_MISSING", "a 400 on
      importSourceName"); SKILL › Troubleshooting (restore or running object import; client below 0.10.1), `docs/api.md`
      F5, F7; the host's message format: client skill `ddd-module-clouddrive-specialist`.
