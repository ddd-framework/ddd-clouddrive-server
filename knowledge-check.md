# Knowledge check 3.7.2

Version: 3.7.2
Since: v3.7.1

## Changelog entries

- **No ImageMagick time limit in the image.** `docker/imagemagick-policy.xml` set a `time` resource of 60 s, and up to 3.7.1 Core's `RasterImageDecoder` set 30 s (the preview job restarted that clock before each step). On ImageMagick 6 (the image's) an exceeded time limit does not throw: it ends the whole PHP process (`php: time limit exceeded … GetImagePixelCache`, exit code 1), and its clock is process-wide, so a long-running consumer could die on a small picture. The policy drops its `time` line, and mgamadeus/ddd 4.7.0 (the new floor) sets no time limit and lifts a finite one before every read. The preview job keeps its one-thread cap and applies the decoder's limits as before; its comments no longer speak of a clock. A picture's time is bounded by the queue supervisor's HANDLE deadline (300 s on the wall clock for `drive_render`) and, for CPU, by the job's PHP time limit (180 s). `ImageConfigTest::testImageMagickHasNoTimeLimit()` fails on a policy `time` line, a `MAGICK_TIME_LIMIT` setting and a `RESOURCETYPE_TIME` in the source. The death cause `DECODER_TIME_LIMIT` stays for older images and host policies. — `docs/operations.md` › Previews › CPU and ImageMagick's time (both bounds named in this pass), › Job queue › Death log (`DECODER_TIME_LIMIT` = older image or host policy), › Resources (`drive_render` row), intro (the build check); `ddd-module-clouddrive-server-specialist` SKILL.md image paragraph ("no `time` resource"), Previews row, troubleshooting rows `imagemagick-time-limit` UNSAFE and `DECODER_TIME_LIMIT`; `docs/examples/kubernetes-multi-tenant.yaml` (`drive_render` comment); `docker/imagemagick-policy.xml` header comment; test `tests/Unit/ImageConfigTest.php`
- **Host / operator note:** mgamadeus/ddd 4.7.0 is the floor, no schema step, a policy of your own over `/etc/ImageMagick-6/policy.xml` drops its `time` resource (`app:untrusted-input:check-runtime` reports `imagemagick-time-limit` UNSAFE, exit 1, on ImageMagick 6), no `MAGICK_TIME_LIMIT` on any role. — `docs/operations.md` › Rollout / Upgrade › 3.7.2 (heading and the links to it renamed from "Unreleased" in this pass) and › Rollout / Upgrade › 3.2.1, step 3 (a policy of your own: no `time` resource); SKILL.md troubleshooting row `imagemagick-time-limit`
- **No public or protected signature changed** (entry added in this pass). — checked with `git diff v3.7.1 -- src app config`: comment lines only; `composer.lock` moves only mgamadeus/ddd 4.5.0 → 4.7.0

## New symbols

None: no public symbol is new since v3.7.1 (`ddd-knowledge-check report`: 0 new symbols). The new test method
`ImageConfigTest::testImageMagickHasNoTimeLimit()` is a test, named in the changelog.

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v3.7.1..HEAD` (5c23a26), `## Unreleased`, the
developer skill and its code map, `docs/operations.md`, the Kubernetes example, the policy file, against
`DriveBlobDerivativesService` (`applyRenderResourceLimits()`, takeover, maintenance), `DriveDeriveBlobHandler`,
`DriveQueueSupervise` (`runChild()`, `killChildAtDeadline()`, `classifyChildDeath()`),
`DriveControlStoreService::recordDeathOfLease()` / `applyControlEvent()` and Core 4.7.0's `RasterImageDecoder`.

- **Version:** 3.7.2, a patch: an image fix, a dependency floor, comments; no code path changed.
- **No breaking change:** no public or protected signature changed (`src/` diff is comments only). Entry added to the
  changelog's Host / operator part.
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-server-specialist`
  (image paragraph, Previews row, troubleshooting rows; with the change); its description already carries
  "previews missing" and "consumers dying". `references/code-map.md` needs no change (no symbol added or renamed).
- References and READMEs updated: `docs/operations.md` (intro, Rollout / Upgrade, own policy, Previews › CPU, Death
  log, Resources; with the change); this pass: "Unreleased" → "3.7.2" in operations, SKILL.md and the changelog link,
  and the second time bound (the handler's `set_time_limit(180)`, CPU time, exit 124 → `PHP_FATAL`) in Previews › CPU
  and the changelog entry.
- Stale knowledge removed: grep of docs, skill, README, config and the example for "time limit", "clock",
  "time resource", "30 s", "wall clock", "per step": nothing left that says the image or the job limits ImageMagick's
  time; the remaining mentions are history ("Up to 3.7.1 …"), the `DECODER_TIME_LIMIT` cause for older images and host
  policies, or unrelated clocks (expiry, tokens). The 3.7.1 entries of this file ("ImageMagick's clock starts again",
  "must finish within ImageMagick's 30 s") are replaced by this version's. Left in code comments (not knowledge, not
  changed here): `config/app/CloudDrive/Server/settings.php` (`maxProcessDeaths`: "a decoder crash or time limit") and
  `DriveBlobDerivative` (`FAILURE_RENDER_PROCESS_DIED`: "decoder time limit"); both still possible with a host policy.
- Standards (`ddd-standards`, `ddd-untrusted-input-specialist`): decode stays on `RasterImageDecoder`; the policy keeps
  the allow-list and every other resource ceiling; no own token, secret or env setting.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The drive image build fails: check-runtime reports imagemagick-time-limit UNSAFE" →
    `ddd-module-clouddrive-server-specialist` (troubleshooting row; `docs/operations.md` › Rollout / Upgrade › 3.7.2).
  - "Without an ImageMagick time limit, what stops a picture that hangs in drive_render?" →
    `ddd-module-clouddrive-server-specialist` (Previews row; `docs/operations.md` › Previews › CPU and ImageMagick's time:
    HANDLE deadline 300 s, PHP time limit 180 s CPU; › Poison pictures).
- Review (no code finding):
  - **HANDLE deadline bounds a hanging decode:** `runChild()` reads the deadline the child reported for HANDLE
    (`queue.handleDeadlineSeconds` `drive_render` 300) and kills at `time() > deadline` (SIGTERM, SIGKILL after the
    grace). A CPU-bound decode ends earlier at PHP's 180 s (CPU time on Linux; the hard timeout exits 124 even inside
    ImageMagick); a blocked one at 300 s wall.
  - **Rows released by the 3.7.1 death handling:** the killed job's rows stay RUNNING (`updated` = claim);
    `RUNNING_STALE_SECONDS` 1800 > 300 s + grace, so no live job's row is taken. The maintenance (or the redelivered
    job) counts one death per row in one statement (`recordDeathsOfStaleRunningRows()`), PENDING again, or FAILED
    `RENDER_PROCESS_DIED` at `maxProcessDeaths` (2). The resend waits `PROCESS_DEATH_RESEND_SECONDS` (7200 s, from the
    death record ≥ 1800 s after the claim) so the queue row's redelivery (≤ 3600 + 3600 s after delivery) comes first.
  - **Quarantine once per job:** the kill event (`applyControlEvent()`) writes only the kill record (breaker only for
    FETCH / ACK); the lease is closed DIED once by `recordDeathOfLease()` (`closed_at IS NULL … FOR UPDATE`, from the
    next child, the reaper or an attach over an expired lease), and only `death_count = 1` of the `originUuid` adds a
    `tenant_queue_deaths` row (`ON CONFLICT (lease_id) DO NOTHING`). The redelivery keeps its `originUuid`, so its
    second kill does not count again.
- Tests (this pass, PHP 8.4 locally): unit 412 tests OK (6 skipped), kernel 31 OK (1 skipped);
  `ddd-knowledge-check release`: 0 new symbols, consistency 0 findings, only "does not name the version 3.7.1" until
  the bump; `ddd-server-messages build --check`: 78 messages, 0 problems.
