# Knowledge check 3.9.0

Version: 3.9.0
Since: v3.8.0

## Changelog entries

- **Machine captions are ON by default.** From this version every picture without a description is offered to the host for captioning (K19) wherever the content index and previews run; a host with `mgamadeus/ddd-clouddrive` and a vision model in `mgamadeus/ddd-ai` then sends the picture's TILE (960 px) to its configured vision provider. To keep a tenant's pictures away from any model, set `contentIndex.captions.enabled: false` in that tenant's file (no release, no restart of the consumers): K19 lists nothing, K20 answers 409 `CAPTIONS_OFF`, and files indexed again leave existing captions out. The host has its own switch too (`CloudDrive.settings.captions.enabled`). — docs/operations.md › Machine captions; docs/api.md 4.17; skill `ddd-module-clouddrive-server-specialist` › row "OCR and captions (3.9.0)" (this pass); `config/app/CloudDrive/Server/settings.php` (`captions`)
- **Captions run from the host:** ddd-clouddrive 2.9.0+ with ddd-ai 4.5.0+ (a vision model set in the host's config; the packages fix none). The host runs `app:clouddrive:captions:generate --dryRun` first, then registers it as a cron every few minutes (per tenant on multi-tenant hosts); nothing is captioned without that cron. — CHANGELOG (this pass); ddd-clouddrive `references/external-drives-and-search.md` › Machine captions (the host side)
- **Image (OCR):** the image now carries `tesseract-ocr` with `tesseract-ocr-deu` and `tesseract-ocr-eng`; the build checks both languages. An own image installs them (another language: its `tesseract-ocr-<lang>` package and `contentIndex.ocr.languages`). L1 `ocrProblem` names what is missing. — Dockerfile (comment), docs/operations.md › OCR (image line of the upgrade steps); skill `ddd-module-clouddrive-server-specialist` (troubleshooting row, this pass)
- **CPU (OCR):** about 2 to 6 s of one core per scanned A4 page at 200 dpi in `drive_derive`; with the defaults at most 20 pages and 300 s per document. Plan `drive_derive`'s CPU for the scans a tenant brings; lower `contentIndex.ocr.maxPages` or switch OCR off per tenant (`contentIndex.ocr.enabled: false`). — docs/operations.md › OCR (CPU); `config/app/CloudDrive/Server/settings.php` (`ocr` comment); skill `ddd-module-clouddrive-server-specialist` row "OCR and captions" (this pass)
- **Backfill (OCR) per tenant:** `app:drive:index:text-backfill --tenant=<id> --reason=NO_TEXT_LAYER --dryRun` counts the scans stored before, then the same without `--dryRun`, in steps with `--limit`. — docs/operations.md › "Scans stored before OCR"; `references/code-map.md` (`DriveIndexTextBackfill`)
- No schema step: captions and the unreadable marks are rows of `DriveBlobDerivatives` (kinds CAPTION and TEXT_STATE); without that table both are off and `unreadableFileCount` is null. — docs/api.md 4.16 / 4.17; `references/code-map.md`
- **OCR of scanned PDFs.** A PDF page whose text layer has fewer than `contentIndex.ocr.minTextLayerCharacters` (20) characters is rendered by `pdftoppm` and read by `tesseract` in the `drive_derive` job (never on web; each step an isolated process, in the converter sandbox in multi-tenant mode), at most `ocr.maxPages` (20) pages and `ocr.maxDocumentSeconds` (300) per document, languages `ocr.languages` (`deu`, `eng`). The text feeds CONTENT points with their page numbers; a search hit on such a page answers `isReadByOcr`. The stored text records `ocrPageNumbers`, `ocrState` and `ocrLanguages` (`DriveOcrService`, `DriveOcrSettings`). L1 answers `ocrEnabled` and `ocrProblem` (tools, sandbox, language data missing), `/metrics` `drive_ocr_problem`. — docs/operations.md › OCR; docs/api.md 4.16; `references/code-map.md` (`DriveOcrService`, `DriveOcrSettings`)
- **`app:drive:index:text-backfill`** `--reason=NO_TEXT_LAYER [--family=PDF] [--limit=1000] [--dryRun]`: PDFs stored before OCR (or while it was off or unavailable) are read again on `drive_derive`, newest first; `--dryRun` counts and lists the blobs. `--tenant=<id>` or `--all-tenants`. — docs/operations.md › "Scans stored before OCR"; `references/code-map.md`
- **Machine captions of pictures (K19, K20).** The host lists pictures without description whose TILE is READY (K19 `GET /api/drive/system/captions/candidates`), captions them with its own vision model and writes the caption back (K20 `PUT /api/drive/system/nodes/{driveNodeId}/caption`). The service keeps it per blob, apart from the description people write (`DriveBlobCaption`: text, English keywords, visible text, language, model, input kind, date; foreign text, cleaned and capped), as a derivative row CAPTION (no object, no schema step), and indexes it with the file's facts; a second K20 replaces it (another model, another input kind). The service itself never calls a model. — docs/api.md 4.17 and the route table (K19, K20); docs/openapi.yaml; `references/code-map.md` (`DriveCaptionsController`, `DriveBlobCaptionsService`)
- **Search answers.** A picture found by its caption answers `meaningMatchText` (the matched sentence, visible text or keyword) and its caption as match line when it has no description or tags; the C3 / C4 answer carries `unreadableFileCount` (pictures without description, tags or caption and PDFs without text that OCR did not read, in the searched scope). The fields reach a host from ddd-clouddrive 2.9.0 (the client release that declares them). — docs/api.md 4.16; docs/openapi.yaml
- Settings `contentIndex.ocr` (`enabled` true, `languages`, `maxPages`, `resolutionDpi` 200, `pageTimeoutSeconds` 60, `maxDocumentSeconds`, `minTextLayerCharacters`; tenant overlay: `enabled`, `languages`, `maxPages` lower only) and `contentIndex.captions` (`enabled` true, `maxCandidatesPerPage` 200; tenant overlay: `enabled`). — docs/operations.md (settings table); `config/app/CloudDrive/Server/settings.php`

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveBlobCaption` | src/Domain/CloudDrive/Entities/Server/Captions/DriveBlobCaption.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobCaptions` | src/Domain/CloudDrive/Entities/Server/Captions/DriveBlobCaptions.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobCaptionsService` | src/Domain/CloudDrive/Services/Server/DriveBlobCaptionsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveBlobDerivative::KIND_CAPTION` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivative::KIND_TEXT_STATE` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivative::VARIANT_CAPTION` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivative::VARIANT_TEXT_STATE` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveCaptionCandidate` | src/Domain/CloudDrive/Entities/Server/Captions/DriveCaptionCandidate.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveCaptionCandidates` | src/Domain/CloudDrive/Entities/Server/Captions/DriveCaptionCandidates.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveCaptionCandidatesGetRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveCaptionCandidatesGetRequestDto.php | docs/api.md |
| `DriveCaptionCandidatesGetResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveCaptionCandidatesGetResponseDto.php | docs/api.md |
| `DriveCaptionPutRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveCaptionPutRequestDto.php | docs/api.md |
| `DriveCaptionResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveCaptionResponseDto.php | docs/api.md |
| `DriveCaptionSettings` | src/Domain/CloudDrive/Entities/Server/Captions/DriveCaptionSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveCaptionsController` | src/Presentation/Api/Server/CloudDrive/DriveCaptionsController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexSettings::$ocr` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentIndexSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::$captionText` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::$isReadByOcr` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchHit::$meaningMatchText` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveContentSearchHit.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchService::addCaptionMatch()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentSearchService::countUnreadableFiles()` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentText::$ocrLanguages` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentText::$ocrPageNumbers` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentText::$ocrState` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentText::OCR_STATES_WORTH_RETRYING` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentText::OCR_STATE_EMPTY` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentText::OCR_STATE_FAILED` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentText::OCR_STATE_OFF` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentText::OCR_STATE_READ` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentText::OCR_STATE_UNAVAILABLE` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentText::isPageReadByOcr()` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentText::isReadByOcr()` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentText::isWaitingForOcr()` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentText.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentTextBackfill` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveDocumentTextBackfill.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentTextService::BACKFILL_FAMILIES` | src/Domain/CloudDrive/Services/Server/DriveDocumentTextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentTextService::BACKFILL_MAX_EXAMINED_BLOBS` | src/Domain/CloudDrive/Services/Server/DriveDocumentTextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentTextService::BACKFILL_PAGE_SIZE` | src/Domain/CloudDrive/Services/Server/DriveDocumentTextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentTextService::BACKFILL_REASON_NO_TEXT_LAYER` | src/Domain/CloudDrive/Services/Server/DriveDocumentTextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentTextService::addOcrTextOfPagesWithoutTextLayer()` | src/Domain/CloudDrive/Services/Server/DriveDocumentTextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentTextService::backfillTexts()` | src/Domain/CloudDrive/Services/Server/DriveDocumentTextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentTextService::findPagesWithoutTextLayer()` | src/Domain/CloudDrive/Services/Server/DriveDocumentTextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentTextService::recordTextStateOfBlob()` | src/Domain/CloudDrive/Services/Server/DriveDocumentTextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveIndexTextBackfill` | src/Symfony/Commands/CloudDrive/DriveIndexTextBackfill.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOcrResult` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveOcrResult.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOcrService` | src/Domain/CloudDrive/Services/Server/DriveOcrService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveOcrSettings` | src/Domain/CloudDrive/Entities/Server/ContentIndex/DriveOcrSettings.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveReasonCodes::CAPTIONS_OFF` | src/Modules/CloudDriveServer/Exceptions/DriveReasonCodes.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveReasonCodes::CAPTION_BLOB_CHANGED` | src/Modules/CloudDriveServer/Exceptions/DriveReasonCodes.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceStatusController::addOcrStatus()` | src/Presentation/Api/Server/CloudDrive/DriveServiceStatusController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveServiceStatusResponseDto::$ocrEnabled` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveServiceStatusResponseDto.php | left out: *ResponseDto |
| `DriveServiceStatusResponseDto::$ocrProblem` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveServiceStatusResponseDto.php | left out: *ResponseDto |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v3.8.0..HEAD` (11475f0), `## Unreleased`, the
module skill and `references/code-map.md`, README, AGENTS.md, Dockerfile, `docs/api.md` (route table, 4.16, 4.17),
`docs/openapi.yaml` (K19, K20, L1, C3 / C4 fields), `docs/operations.md`, against `DriveOcrService`,
`DriveDocumentTextService`, `DriveBlobCaptionsService`, `DriveBlobCaption`, `DriveCaptionsController`,
`DriveIndexTextBackfill`, `DriveContentSearchService` and the settings file.

- **Owner decisions stated:** captions ON by default (`contentIndex.captions.enabled` true); the service fixes no model
  and never calls one (the host's vision model, ddd-ai config); the host reads the TILE (960 px) by default; off per
  tenant here and per host in ddd-clouddrive; the provider note heads the changelog's Host / operator part.
- **Host / operator steps:** image (tesseract with deu / eng, build check), CPU (2–6 s per page, caps), backfill with
  `--dryRun` first, no schema step (with the change); this pass: the caption cron on the host with the client and
  ddd-ai versions, the client version that reads the new fields.
- **ddd-standards:** settings in config (`contentIndex.ocr`, `contentIndex.captions`, tenant overlay allowlisted), no
  env variable, no token or secret; K19 / K20 are SYSTEM routes behind the existing credentials.
- **ddd-untrusted-input-specialist:** `pdftoppm` and `tesseract` run as `IsolatedProcess` with time limits in a working
  directory of their own, `createSandboxed()` (bubblewrap) in multi-tenant mode, OCR off there without a sandbox
  (`ocrProblem`); never ImageMagick / Ghostscript. OCR text is foreign text: valid UTF-8, form feeds and NUL removed,
  capped. The caption is model output: `DriveBlobCaption::sanitize()` keeps valid UTF-8, replaces control,
  text-direction and invisible characters, caps every field; readers show it as text.
- **Code rules:** no `private` / `final`, `declare(strict_types=1)` in every new file; collections are ObjectSets
  (`DriveBlobCaptions`, `DriveCaptionCandidates`); `string[]` / `int[]` only.
- **Code finding:** none blocking.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — with the change only
  `references/code-map.md`; this pass: a topic row "OCR and captions (3.9.0)", troubleshooting rows "scanned PDFs are
  not found by their text" and "pictures without description are not found by what they show", the description names
  "OCR of scans (tesseract)", "captions (K19/K20)", `CAPTIONS_OFF` and the trigger "scans not found by text" (1,017
  characters; older entries tightened: it stood at 1,022).
- References and READMEs updated: `references/code-map.md`, README (103 routes), AGENTS.md, Dockerfile,
  `docs/api.md`, `docs/openapi.yaml`, `docs/operations.md` with the change; CHANGELOG (host cron, client version) in
  this pass.
- Stale knowledge removed: "the client release that declares them" → ddd-clouddrive 2.9.0; route counts 101 → 103 in
  README and AGENTS.md (with the change). The response DTO fields `ocrEnabled` / `ocrProblem` are left out by the
  `*ResponseDto` exception and documented in `docs/api.md` (L1) and the OpenAPI.
- Tests: unit 438 and kernel 31 green (6 / 1 skipped); `ddd-server-messages build --check` 0 problems; CI of 11475f0
  green (incl. integration on both databases and the image test).

## Trigger questions

| Question | Skill picked |
|---|---|
| "Scanned PDFs in the drive are never found by their text: what does the drive service need, and how do we read the scans stored before?" | `ddd-module-clouddrive-server-specialist` ("OCR of scans", "scans not found by text" → row "OCR and captions", `app:drive:index:text-backfill --reason=NO_TEXT_LAYER --dryRun`) |
| "How much CPU does OCR cost in drive_derive, and how do we limit it per tenant?" | `ddd-module-clouddrive-server-specialist` (row "OCR and captions": 2–6 s per page, `contentIndex.ocr.maxPages`, `contentIndex.ocr.enabled`; docs/operations.md › OCR) |
| "K20 answers 409 CAPTIONS_OFF: why, and how does a tenant keep its pictures away from any model?" | `ddd-module-clouddrive-server-specialist` (`CAPTIONS_OFF` → `contentIndex.captions.enabled`; docs/api.md 4.17) |
