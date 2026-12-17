# Knowledge check 3.21.0

Version: 3.21.0
Since: v3.20.2

## Changelog entries

- **feat(scan): a copy from a connected drive whose provider checks files for malware itself is no longer scanned by the drive (security change).** F5 takes `providerMalwareScanMaxBytes` (beside `fileWrite`, only with `origin` IMPORT and an `importProvider`, else 400 `PROVIDER_SCAN_CLAIM_INVALID`): the client sends it for a copy from a provider whose adapter declares its own malware check (Google Drive: files up to 100 MB, downloaded without `acknowledgeAbuse`, so a file Google flagged is never fetched). The ingest decides from what it measures itself: the stored object at most the claimed limit and at most 100 MiB, no archive or encrypted container (zip, 7z, rar, tar, gz, … by its first bytes, type or name); the type policy runs for every file, `work/` releases as before. Such a file is released without our scan and without a scan record, with `stateReasonCode` `PROVIDER_SCANNED` and the provider in `stateReason`; D5 answers `scanVerdictOrigin` (`PROVIDER` / `OWN_SCAN`) so an audit tells it apart from our scans. Files over the limit, archives and every other write keep our scan. Why: the provider already refuses the files it flagged, and scanning them again cost every copy a wait. The claim lives in existing columns (no schema step); the maintenance's pass over releases without a scan record and a move out of `work/` leave such a blob alone, SHA-256 reuse still needs our own scan record. L2 announces `providerScanVerdictEnabled` / `providerScanVerdictMaxFileBytes`. The malware scan is asynchronous on every path into the drive: the client no longer asks any write to wait for it. Rollout: this service before the clients that claim the verdict (a client claims only when L2 announces it). — skill `ddd-module-clouddrive-server-specialist` (row "Malware scan after the write, provider verdict": F5 claim, `DriveProviderMalwareScanClaim`, `DriveProviderMalwareScansService::findAcceptedClaimOfBlob()`, `DriveBlobsService::buildRecordedVerdictCondition()`, D5 `scanVerdictOrigin`, L2 fields), `references/code-map.md` (`DriveProviderMalwareScansService`, the claim VO, F5 field, `PROVIDER_SCAN_CLAIM_INVALID`), `docs/api.md` 4.18 (F5, D5, L2), `docs/openapi.yaml`, `docs/operations.md` (3.21.0 host note with rollout order and rollback; Malware scan › Provider verdict with the audit query and scratch sizing)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveBlobsService::buildRecordedVerdictCondition()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveBlobsService::getDriveProviderMalwareScansService()` | src/Domain/CloudDrive/Services/Server/DriveBlobsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFileVersionState::$scanVerdictOrigin` | src/Domain/CloudDrive/Entities/Server/Versions/DriveFileVersionState.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFileWrite::$providerMalwareScanMaxBytes` | src/Domain/CloudDrive/Entities/Server/Versions/DriveFileWrite.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveFileWriteFields::$providerMalwareScanMaxBytes` | src/Domain/CloudDrive/Entities/Server/Versions/DriveFileWriteFields.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveProviderMalwareScanClaim` | src/Domain/CloudDrive/Entities/Server/Blobs/DriveProviderMalwareScanClaim.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveProviderMalwareScansService` | src/Domain/CloudDrive/Services/Server/DriveProviderMalwareScansService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveReasonCodes::PROVIDER_SCAN_CLAIM_INVALID` | src/Modules/CloudDriveServer/Exceptions/DriveReasonCodes.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceSettingsResponseDto::$providerScanVerdictEnabled` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveServiceSettingsResponseDto.php | left out: *ResponseDto |
| `DriveServiceSettingsResponseDto::$providerScanVerdictMaxFileBytes` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveServiceSettingsResponseDto.php | left out: *ResponseDto |
| `DriveUploadCompleteRequestDto::$providerMalwareScanMaxBytes` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveUploadCompleteRequestDto.php | left out: *RequestDto |
| `DriveUploadsController::applyProviderMalwareScanClaim()` | src/Presentation/Api/Server/CloudDrive/DriveUploadsController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` updated (new row
  "Malware scan after the write, provider verdict"; the knowledge pass narrowed the "large files" row from "every
  accepted file is scanned whole" to every file our scan takes). Description unchanged: it stands at 1,022 of 1,024
  characters; the existing triggers ("scanners", "SCAN_TOO_LARGE", the drive server as a whole) route scan questions to
  this skill, and the body row names `PROVIDER_SCANNED` / `PROVIDER_SCAN_CLAIM_INVALID`.
- References and READMEs updated: `references/code-map.md`, `docs/api.md` (4.18), `docs/openapi.yaml`,
  `docs/operations.md`. The knowledge pass named the version (3.21.0) in the host note that said "Next release", added
  the paired client versions (`mgamadeus/ddd-clouddrive` 2.28.0, `mgamadeus/ddd-agents` 3.4.0) to the rollout order in
  the host note and the changelog, and added to the changelog the host steps (image only, ingest scratch sized for
  100 MiB), the security note (provider-checked copies up to 100 MB, no archive, skip our scan; audit by
  `PROVIDER_SCANNED`) and the rollback.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol renamed or
  removed. "Every accepted file is scanned whole" (skill, large-files row) no longer held and was narrowed. The server
  still accepts `scanWaitSeconds` on F5/K11 (unchanged API; only the client stopped sending it), so `docs/api.md` K11
  and the tests that use it stay. The client package's knowledge (copies no longer wait for the scan) is covered by
  its own 2.28.0 pass.
- ddd-standards: no token, signed link, HMAC format, secret or env variable is added; the claim is a field of the
  authenticated F5 call (the caller's existing context token), kept in existing columns; the limit `MAX_FILE_BYTES` is
  a code constant, no setting from the environment. The claim is foreign input and is not trusted: the ingest measures
  size and archive markers itself (first 64 KiB, type, name) and runs the type policy for every file.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "A file copied from a user's Google Drive into the drive shows RELEASED with `stateReasonCode`
    `PROVIDER_SCANNED` and no scan record — was it ever checked for malware, and how do we count such files?" →
    `ddd-module-clouddrive-server-specialist` (row "Malware scan after the write, provider verdict";
    `docs/operations.md` › Malware scan › Provider verdict: the audit query, D5 `scanVerdictOrigin`).
  - "F5 answers 400 `PROVIDER_SCAN_CLAIM_INVALID` on an upload completion — what is the client sending wrong?" →
    `ddd-module-clouddrive-server-specialist` (`providerMalwareScanMaxBytes` only with `origin` IMPORT and an
    `importProvider`; `docs/api.md` 4.18).
