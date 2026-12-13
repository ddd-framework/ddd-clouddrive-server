# Knowledge check 3.6.0

Version: 3.6.0
Since: v3.5.1

## Changelog entries

- **Previews of PDFs:** a released PDF (`application/pdf`) gets the WebP previews THUMBNAIL, TILE and PREVIEW of its first page, like a picture (`docs/api.md` 4.15). The `drive_render` job draws page 1 only with `pdftoppm -f 1 -l 1 -png -singlefile -scale-to <PREVIEW edge>` as an `IsolatedProcess` (argument array, stripped environment, server-generated working directory; in multi-tenant mode in a bubblewrap sandbox of its own, as the PDF text extraction), reads the PNG through Core's `RasterImageDecoder` under a pixel cap and stores the three kinds as for a picture; never ImageMagick or Ghostscript (`DriveBlobDerivativesService::deriveClaimedKindsOfPdfBlob()`, `renderFirstPdfPage()`, `decodeRenderedPdfPage()`, `isDerivativeSourceBlob()`, `isDerivativeSourceContentType()`). An encrypted, damaged or too slow PDF is FAILED with the new reason `PDF_UNRENDERABLE` (`DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE`) and never tried again; no pdftoppm, or no sandbox in multi-tenant mode, is NOT_APPLICABLE `RENDERER_UNAVAILABLE`. List items and file cards carry `previewState`, `previewKinds`, `previewVersionId`, `previewPlaceholder`, `previewWidth`, `previewHeight` for PDFs as well (file cards through `DriveContentGrantsService::findReleasedPreviewSourceVersionOfFile()`; `findReleasedPictureVersionOfFile()` stays); rights and tenant scoping are unchanged. Clients that show a READY TILE for any file type need no change. — `ddd-module-clouddrive-server-specialist` SKILL.md "Previews" row (PDFs, 3.6.0) and troubleshooting row "pictures or PDFs show no preview"; `references/code-map.md` (`DriveBlobDerivativesService` PDF members, `DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE`, `DriveContentGrantsService::findReleasedPreviewSourceVersionOfFile()`); `docs/api.md` 4.15 (PDF bullet, list items and cards); `docs/operations.md` › Previews (PDF bullet); `docs/openapi.yaml` `previewState` descriptions; README feature list (fixed in this pass)
- **A file's first embedder batch is bounded by time too:** the last measured seconds per passage is kept per embedder (its URL and embedding profile, the same for every tenant) across files, by the worker itself and for 600 s in the cache for the other workers (`DriveContentIndexService::findKnownSecondsPerPassage()`, `DriveContentIndexService::rememberSecondsPerPassage()`, `DriveContentIndexService::buildEmbedderRateKey()`), so a file's first batch is sized to `embedder.maxBatchSeconds` from it. With no figure at all the first batch holds `DriveContentIndexService::FIRST_BATCH_SIZE_WITHOUT_MEASUREMENT` (4) passages. Before, a file's first batch took the full `batchSize` whenever the per-tenant figure was missing (no cache in the worker) and could run 25 s. — `ddd-module-clouddrive-server-specialist` SKILL.md troubleshooting row "index jobs fail `EMBEDDER_UNAVAILABLE`" (first batch, 3.6.0); `references/code-map.md` (`DriveContentIndexService` row and the CPU embedder paragraph: `buildEmbedderRateKey()`, `findKnownSecondsPerPassage()`, `rememberSecondsPerPassage()`, `EMBEDDER_URL_RATE_CACHE_*`, `FIRST_BATCH_SIZE_WITHOUT_MEASUREMENT`); `docs/operations.md` › Content index ("Batches bounded by time"); `config/process-state-classification.php` (`tenantNeutral`)
- **New settings** (`CloudDrive.Server.settings.derivatives`): `maxPdfSourceBytes` (512 MiB; never more than `ingest.localScratchBytes`, since the PDF is read whole into the scratch) and `pdfRenderTimeoutSeconds` (60). The render is capped (page 1, 2048 px edge, pixel cap, timeout), not the file: a PDF over `maxPdfSourceBytes` is skipped (no rows, no job, no preview fields), pictures keep `maxSourceBytes` (64 MiB). — `docs/operations.md` › Previews › Settings and the PDF bullet; `config/app/CloudDrive/Server/settings.php` (comments of both keys); `docs/api.md` 4.15; SKILL.md "Previews" row; `docs/operations.md` › Rollout / Upgrade › 3.6.0 step 2 (added in this pass)
- **Existing PDFs** get their previews from the existing maintenance backfill, `app:drive:maintain` (every 900 s; `derivatives.backfill.ratePerMinute` × 15 blobs per run, 300 by default, newest first); no command to run. — `docs/operations.md` › Previews › Backfill ("released pictures and PDFs", fixed in this pass) and › Rollout / Upgrade › 3.6.0 step 3; `docs/api.md` 4.15 Lifecycle; SKILL.md troubleshooting row (existing PDFs come with `app:drive:maintain`)
- **CPU:** one pdftoppm run per PDF on the `drive_render` consumer, typically 0.1–2 s of one core for an office page, up to `pdfRenderTimeoutSeconds` for a heavy page; after the upgrade the backfill's rate bounds the load of existing PDFs (lower `backfill.ratePerMinute` to spread it). — `docs/operations.md` › Previews (PDF bullet, **CPU**) and › Rollout / Upgrade › 3.6.0 step 3
- **No schema step**, no new consumer. The image already ships `pdftoppm` (poppler-utils, as `pdftotext`) and bubblewrap (the sandbox of multi-tenant mode); an own image needs both, else PDFs are NOT_APPLICABLE `RENDERER_UNAVAILABLE`. — `docs/operations.md` › Rollout / Upgrade › 3.6.0 (heading line, step 1); `Dockerfile` comment (poppler-utils: pdftotext and pdftoppm); SKILL.md troubleshooting row (PDF NOT_APPLICABLE); README upgrade paragraph (3.6.0 sentence, added in this pass)
- **Rollout:** switch the `drive_render` consumers with the web pods. A PDF job taken by a 3.5.1 consumer ends FAILED (`UNDECODABLE`, or `SOURCE_TOO_LARGE` over 64 MiB) and is never tried again; deleting that blob's `DriveBlobDerivatives` rows lets the backfill request it again (`docs/operations.md` › Rollout / Upgrade › 3.6.0). — `docs/operations.md` › Rollout / Upgrade › 3.6.0 step 4 and the rollback line (added in this pass)
- **Embedder:** nothing to do. The 3.5.1 per-tenant rate keys (`EMBEDDER_RATE_CACHE_KEY_PREFIX`) are no longer written and expire on their own; the new key holds only a seconds-per-passage figure of the platform's embedder. — `docs/operations.md` › Rollout / Upgrade › 3.6.0 (closing note) and › Content index; `references/code-map.md` (the 3.5.1 per-tenant keys are no longer written)
- **No breaking change:** no public or protected signature changed since 3.5.1 (only additions). One behaviour of an existing method: `DriveContentIndexService::findBatchSizeForTime()` without a measured rate (and with `maxBatchSeconds` above 0) now answers at most `FIRST_BATCH_SIZE_WITHOUT_MEASUREMENT` (4) instead of `batchSize`. — `docs/operations.md` › Rollout / Upgrade › 3.6.0 heading line; `references/code-map.md` (`findBatchSizeForTime()`, `FIRST_BATCH_SIZE_WITHOUT_MEASUREMENT`); `docs/operations.md` › Content index

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveBlobDerivative::FAILURE_PDF_UNRENDERABLE` | src/Domain/CloudDrive/Entities/Server/Derivatives/DriveBlobDerivative.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::DEFAULT_MAX_PDF_SOURCE_BYTES` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::DEFAULT_PDF_RENDER_TIMEOUT_SECONDS` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::DERIVATIVE_SOURCE_CONTENT_TYPES` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::PDF_CONTENT_TYPE` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::PDF_PAGE_FILE_ROOT` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::PDF_PAGE_PNG_EXTRA_BYTES` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::PDF_RENDER_BINARY` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::PDF_SOURCE_CONTENT_TYPES` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::PDF_SOURCE_FILE_NAME` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::findPdfRendererUnavailabilityReason()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::getDriveConverterIsolationService()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::getMaxPdfSourceBytes()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::getPdfRenderTimeoutSeconds()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::isDerivativeSourceBlob()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::isDerivativeSourceContentType()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveBlobDerivativesService::isPdfSourceContentType()` | src/Domain/CloudDrive/Services/Server/DriveBlobDerivativesService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexService::EMBEDDER_URL_RATE_CACHE_KEY_PREFIX` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexService::EMBEDDER_URL_RATE_CACHE_SECONDS` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexService::FIRST_BATCH_SIZE_WITHOUT_MEASUREMENT` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexService::buildEmbedderRateKey()` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexService::findKnownSecondsPerPassage()` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveContentIndexService::rememberSecondsPerPassage()` | src/Domain/CloudDrive/Services/Server/DriveContentIndexService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-server-specialist` updated
  (SKILL.md "Previews" row, troubleshooting rows "pictures or PDFs show no preview" and "index jobs fail
  `EMBEDDER_UNAVAILABLE`"; the "Workers" row now says `drive_render` makes picture and PDF previews, fixed in this
  pass). The feature commit had put "picture and PDF previews" into the `description`, which took it to 1,031
  characters (limit 1,024); shortened in this pass ("renditions off (multi-tenant, gVisor)"): 1,017 characters, strict
  YAML parse passes, no unquoted hash. The description routes the questions below through "picture and PDF previews",
  "previews missing", "content search (… embedder …)", "upgrading".
- References and READMEs updated: `references/code-map.md` (every new symbol); `docs/api.md` 4.15; `docs/openapi.yaml`
  (`previewState`); `docs/operations.md` › Previews and › Content index. Added in this pass: `docs/operations.md` ›
  Rollout / Upgrade › 3.6.0 (every version has an entry there; it had none), the README upgrade paragraph's 3.6.0
  sentence, CHANGELOG Host / operator lines (bubblewrap in the image, rollout of the `drive_render` consumers, the
  embedder needs nothing, no breaking change and the one behaviour change of `findBatchSizeForTime()`).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): README feature list
  said "Picture previews … JPEG, PNG, GIF, WebP, HEIC or SVG" (now pictures and PDFs); `docs/operations.md` › Previews ›
  Backfill said "released pictures" (now pictures and PDFs); SKILL.md "Workers" row said "the picture previews". No
  symbol renamed or removed since v3.5.1: a comparison of every public / protected declaration of the changed `src/`
  files shows additions only (`findReleasedPictureVersionOfFile()` stays; `EMBEDDER_RATE_CACHE_KEY_PREFIX` /
  `EMBEDDER_RATE_CACHE_SECONDS` stay, no longer written, as the code map says). Packages that link here: the client
  mgamadeus/ddd-clouddrive 2.5.1 works with PDF previews unchanged (`DriveHostUrlsService::applyPreviewUrlsToListItem()`
  checks the state only: a PDF gets `tileUrl` / `previewUrl`, no `thumbnailUrl` as it is not an inline type), but its
  README "Previews of pictures", its skill row and the web package's `DrivePreviewState` comment and README still say
  pictures: a docs follow-up in that repository, outside this release. `ddd-standards`: no own
  token, link or secret; both new values are settings in config, no env variable.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Our PDFs show no thumbnails in the drive, previewState is NOT_APPLICABLE" → `ddd-module-clouddrive-server-specialist`
    (troubleshooting row: no `pdftoppm` or multi-tenant without a sandbox → `docs/operations.md` › Previews).
  - "How many PDFs get previews after the upgrade and what does it cost on the render worker?" →
    `ddd-module-clouddrive-server-specialist` (`docs/operations.md` › Rollout / Upgrade › 3.6.0: backfill rate, CPU,
    `maxPdfSourceBytes`).
  - "The first index batch of each file still times out on our CPU embedder" → `ddd-module-clouddrive-server-specialist`
    (troubleshooting row "index jobs fail `EMBEDDER_UNAVAILABLE`": first batch sized from the last measured rate, else 4).
  - "Is a PDF preview safe — can a hostile PDF reach Ghostscript or another tenant's files?" →
    `ddd-module-clouddrive-server-specialist` (Previews row) with `ddd-untrusted-input-specialist` (`IsolatedProcess`,
    `RasterImageDecoder`).
- Review findings of this pass (untrusted input, code; reported to the maintainer):
  - `pdftoppm` gets a constant argument array (`-q -f 1 -l 1 -png -singlefile -scale-to <PREVIEW edge> source.pdf
    page`): no foreign name on its command line; the PDF is copied up to its recorded size into a server-generated
    working directory; output discarded (`disableOutput()`).
  - Timeout: `pdfRenderTimeoutSeconds` (at least 1) through `IsolatedProcess` (`timeout -k` plus the process timeout;
    exit 124 / 137 and `ProcessTimedOutException` → FAILED `PDF_UNRENDERABLE`); `prlimit --as` 2 GiB where installed.
  - The PNG is capped before decoding: a regular file, no link, at most 4 × 2049² bytes + 1 MiB, PNG by its magic bytes,
    a header ping checks both edges (≤ 2049) and `maxSourcePixels` before the pixels are read, all through
    `RasterImageDecoder`; never ImageMagick's PDF coder or Ghostscript.
  - Multi-tenant mode refuses to render without the sandbox (`findPdfRendererUnavailabilityReason()` checks
    `IsolatedProcess::isSandboxAvailable()`; NOT_APPLICABLE `RENDERER_UNAVAILABLE`), as the PDF text extraction.
  - Other tenants' scratch: the job's working directory lies below the active tenant's own temp directory
    (`DriveConverterIsolationService::createJobWorkingDirectory()`, 0700, random name); the sandbox binds only the
    read-only system paths (`IsolatedSandboxSettings::SYSTEM_READ_ONLY_PATHS`), a fresh tmpfs `/tmp` and that one
    directory, without network: no other tenant's directory is visible. Single-tenant mode runs `pdftoppm` unsandboxed
    as an `IsolatedProcess` (as `pdftotext`): one tenant, accepted.
  - Embedder figure shared across tenants: the cache key is a 24-character sha256 prefix of the platform's embedder URL
    and the embedding profile, the value one positive float (seconds per passage); it is never answered by an API and
    only sizes the next first batch. A tenant can at most make another tenant's first batch smaller or larger (a
    timing effect), it learns no other tenant's data; the worker property is classified `tenantNeutral`.
  - Rollout (documented in this pass): a PDF job a 3.5.1 `drive_render` consumer takes ends FAILED `UNDECODABLE`
    (or `SOURCE_TOO_LARGE` over 64 MiB) and is never retried; the same after a rollback to 3.5.1.
  - NOT_APPLICABLE is never retried, as for SVG: PDFs rendered while `pdftoppm` was missing, or while a multi-tenant
    worker found no sandbox (also a passing probe failure), stay without preview until their rows are deleted.
    Low; a code follow-up could let the maintenance retry `RENDERER_UNAVAILABLE` rows once the renderer is available.
  - Stale code comments, not changed here (code files are outside this docs commit): `DriveMaintenanceService`
    (`maintainBlobDerivatives()` docblock and its dry-run line "released pictures backfilled"),
    `DriveBlobDerivativesService::runMaintenance()` docblock, `DriveBlobDerivativesMaintenance::$backfilledBlobs`
    ("Released pictures"), the `drive_render` comment of `config/system/workers.yaml`, the docblock of
    `tests/Integration/BlobDerivativesTest.php` (cites `docs/api.md` 4.11, the section is 4.15).
  - Tests of this pass: `vendor/bin/phpunit --testsuite unit` 395 tests OK (6 skipped: Linux-only process tests,
    no `prlimit`; the PDF tests ran with a real `pdftoppm`), `--testsuite kernel` 31 OK (1 skipped);
    `ddd-server-messages build --check` 77 messages, 0 problems.
