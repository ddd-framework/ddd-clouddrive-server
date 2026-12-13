# Knowledge check 3.4.0

Version: 3.4.0
Since: v3.3.0

## Changelog entries

- **Rate refusal told apart from no free slot:** a tenant past its `limits.requestsPerMinute` is answered 429 `REQUEST_RATE_EXCEEDED` with `X-Drive-Refusal: rate` and `Retry-After` until the next minute (`DriveGatewayAdmission::REFUSAL_REQUEST_RATE`, `DriveTenantRequestRate::findSecondsUntilNextMinute()`, the admission's `X-Drive-Retry-After`); no free slot stays 429 `TOO_MANY_REQUESTS`, now with `X-Drive-Refusal: slots`. A client no longer waits seconds for a slot when the minute's budget is gone. — skill `ddd-module-clouddrive-server-specialist` row "Web gateway" and the 401/…/429 troubleshooting row; `references/code-map.md` (tenant parts: rate refusal); docs/api.md 4.6 (429 rows); docs/operations.md › Web gateway 3 and › Tenants › Limits; `app/gateway/admit.php` header comment.
- **I14B `POST /workingCopies/{id}/restoreGrants/batch`:** the restore grants of up to 1000 blobs in one call (`DriveContentGrantsService::createWorkspaceRestoreGrants()`; refused blobs in `refusedDriveBlobIds`). A sandbox claim or pull of many files costs one call instead of two per file. — skill `ddd-module-clouddrive-server-specialist` row "Web gateway" (restores count against `requestsPerMinute`, I14B); code-map (Restore grants of many blobs); docs/api.md I14B row; docs/openapi.yaml `/api/drive/workingCopies/{driveWorkingCopyId}/restoreGrants/batch`.
- **nginx** (`docker/nginx.conf`): `auth_request_set $drive_retry_after $upstream_http_x_drive_retry_after;` in both main-pool locations (the admission's `X-Drive-Retry-After`), in `location @drive_refused` a `rate` branch (`if ($drive_refusal = rate) { add_header Retry-After $drive_retry_after always; add_header X-Drive-Refusal rate always; return 429 '{… "reasonCode":"REQUEST_RATE_EXCEEDED"}'; }`) and `add_header X-Drive-Refusal slots always;` in the `429` branch. The shipped image carries all of it; a host that mounts its own nginx configuration adds them (without the `rate` branch a rate refusal arrives as 403, without the `auth_request_set` it carries no `Retry-After`); the lines to copy: docs/operations.md › Rollout / Upgrade › 3.4.0. — docs/operations.md › Rollout / Upgrade › 3.4.0 (step 2, added in this pass); skill `ddd-module-clouddrive-server-specialist` row "Web gateway" and troubleshooting row (own nginx: 403 instead of 429); `docker/nginx.conf` header comment; README upgrade summary (3.4.0 sentence, added in this pass).
- **Deploy:** no schema change (`app:drive:schema:apply` is a no-op), an image step only, in the usual binding order. — docs/operations.md › Rollout / Upgrade › 3.4.0 (step 1); README upgrade summary.
- **Callers:** `mgamadeus/ddd-clouddrive` from 2.3.0 reads `X-Drive-Refusal` (waits for a slot, not for a used-up minute) and claims a sandbox's files through I14B; it falls back to I14 per file against an older server. An older client takes a rate refusal for no free slot (waits within its wait budget, then reports the drive busy). Every restore read (I19) counts against `requestsPerMinute`: size it for agents in large spaces. — docs/operations.md › Rollout / Upgrade › 3.4.0 (step 3) and › Tenants › Limits; the client side in ddd-clouddrive's CHANGELOG, README and skill (2.3.0).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveContentGrantsService::createWorkspaceRestoreGrants()` | src/Domain/CloudDrive/Services/Server/DriveContentGrantsService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveGatewayAdmission::REFUSAL_REQUEST_RATE` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveGatewayAdmission.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveGatewayAdmissionResult::$retryAfterSeconds` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveGatewayAdmissionResult.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveRestoreGrants` | src/Domain/CloudDrive/Entities/Server/Content/DriveRestoreGrants.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveRestoreGrantsRequestDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveRestoreGrantsRequestDto.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveRestoreGrantsResponseDto` | src/Presentation/Api/Server/CloudDrive/Dtos/DriveRestoreGrantsResponseDto.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRequestRate::findSecondsUntilNextMinute()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveTenantRequestRate.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveWorkingCopiesController::MAX_RESTORE_GRANTS` | src/Presentation/Api/Server/CloudDrive/DriveWorkingCopiesController.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |
| `DriveWorkingCopiesController::createDriveRestoreGrants()` | src/Presentation/Api/Server/CloudDrive/DriveWorkingCopiesController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v3.3.0..HEAD` (9c9f4e1, 90c5f6d), `## Unreleased`,
README, docs/api.md, docs/operations.md, docs/openapi.yaml, `docker/nginx.conf`, `app/gateway/admit.php`, the skill and
`references/code-map.md`.

- **Code against docs (checked):** `DriveGatewayAdmission::admitRequest()` refuses a tenant past `requestsPerMinute`
  with `REFUSAL_REQUEST_RATE` (`rate`) and `DriveTenantRequestRate::findSecondsUntilNextMinute()` (1–60); `admit.php`
  sends it as `X-Drive-Retry-After`; nginx reads it with `auth_request_set $drive_retry_after` in both main-pool
  locations and answers 429 `REQUEST_RATE_EXCEEDED` with `Retry-After` and `X-Drive-Refusal: rate`; the slot refusal
  (nginx and `DriveGatewaySubscriber`'s bind) adds `X-Drive-Refusal: slots`. Before 3.4.0 the rate refusal was the
  slot refusal (`429`), so the docs that called both "no free slot or a caller limit" are sharpened, not contradicted.
  I14B: `DriveWorkingCopiesController::MAX_RESTORE_GRANTS` 1000 (400 above, after dropping ids ≤ 0 and duplicates),
  WRITE right once, blobs in one query, the rules of I14 per blob, the others in `refusedDriveBlobIds`, `fileName`
  empty. Unit suite green (351 tests, 6 skipped).
- **CI:** the kernel test `ServiceWiringTest::testEveryApiRouteDeclaresDriveRoute` counted 99 routes; I14B makes 100
  (red on 9c9f4e1 and 90c5f6d). Its fix is a separate commit; this pass changes no test.
- **ddd-standards / untrusted input:** no token format, secret, setting or env variable is new; the batch takes only
  integer ids (cast, deduplicated, capped) and issues the same per-blob working-copy tokens as I14.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — "429 (no free
  slot)" became "429 (no slot, rate)" (1,020 characters). No new skill.
- References and READMEs updated: `references/code-map.md`, docs/api.md, docs/openapi.yaml and docs/operations.md ›
  Tenants › Limits (with the feature); in this pass the skill's Web gateway row (own nginx, I14B, restores count) and
  the 401/…/429 troubleshooting row, docs/operations.md › Web gateway 3 (rate refusal) and › Rollout / Upgrade › 3.4.0
  (new entry), the README upgrade summary, the CHANGELOG host / operator section (nginx, deploy, callers) and a blank
  line restored before 3.3.0's host / operator heading.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): nothing renamed or
  removed. The client (ddd-clouddrive 2.3.0) names server 3.4+ for `X-Drive-Refusal: rate` and I14B and falls back to
  I14 against an older server; the sandbox (ddd-agent-sandbox 3.2.0) uses the batch through the client; consistent.
- Version fields of the release: `composer.json` `version`, `docs/openapi.yaml` `info.version`, SKILL.md
  `metadata.version`, the image tags in `docs/examples/kubernetes-multi-tenant.yaml` (five `ddd-clouddrive-server:3.3.0`).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The drive answers 429 rate." → `ddd-module-clouddrive-server-specialist` (description "429 (no slot, rate)",
    troubleshooting 401/…/429 row: `requestsPerMinute`, wait the `Retry-After`; docs/operations.md › Tenants › Limits);
    the client's text "request budget for this minute is used up" in `ddd-module-clouddrive-specialist`.
  - "One shell start takes minutes in a big space." → sandbox skill first (lazy files, ddd-agent-sandbox 3.2.0); server
    side: I14B in this skill's Web gateway row, `requestsPerMinute` sizing in › Rollout / Upgrade › 3.4.0.
  - "We run our own nginx config; rate refusals come back as 403." → this skill's troubleshooting row and
    docs/operations.md › Rollout / Upgrade › 3.4.0 (step 2).
