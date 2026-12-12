# Knowledge check 3.2.1

Version: 3.2.1
Since: v3.2.0

## Changelog entries

- The image runs ImageMagick under an allow-list policy (`docker/imagemagick-policy.xml` as `/etc/ImageMagick-6/policy.xml`: raster coders JPEG, PNG, GIF, WebP, HEIC only, no delegate, no filter, no `@file`) instead of Debian's default, which refuses PostScript and PDF only: MVG was decoded, and an unpinned read of MSL or TEXT crashed the PHP process (`app:untrusted-input:check-runtime` ended with a segmentation fault, exit 139). The image build now runs `app:untrusted-input:check-runtime` and fails on an open interpreter coder. — `docs/operations.md` (image paragraph at the top; Rollout / Upgrade › 3.2.1: image only, the check-runtime result expected, what a mounted policy of your own must deny), README upgrade paragraph (3.2.1), skill `ddd-module-clouddrive-server-specialist` › Installation (the policy, the build check) and › Troubleshooting (check-runtime crashes or reports MSL / MVG / TEXT UNSAFE); the policy rule itself: Core skill `ddd-untrusted-input-specialist` › `references/imagemagick-policy.md`

## New symbols

None: no public symbol is new since v3.2.0.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change since v3.2.0 (commit `6c04f23`). Loaded
  `ddd-composer-update-version` (Step 5a), `ddd-standards`, `ddd-untrusted-input-specialist`; read the
  `## Unreleased` entry, the net diff `v3.2.0..HEAD` (Dockerfile, `docker/imagemagick-policy.xml`, `docs/operations.md`,
  changelog) and the docs that teach it.
- Verified against the diff: the Dockerfile copies the policy to `/etc/ImageMagick-6/policy.xml` and runs
  `app:untrusted-input:check-runtime` in the image stage after `cache:warmup` (a failing check fails the build). The
  policy matches Core's template (`references/imagemagick-policy.md`): resource ceilings, delegates, filters and `@*`
  paths denied, modules and coders denied with `*` and reopened for JPEG, PNG, GIF, WebP, HEIC (coders also JPG,
  HEIF) — the formats of Core's `RasterImageDecoder::ALLOWED_FORMATS`, the only reader of pictures in this package
  (`DriveBlobsService`, `RasterImageDecoder::readFirstFrameOfFile()`). The changelog entry matches.
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-server-specialist`
  description names "image" and "deploying, upgrading", so an image or check-runtime question routes there; it stands
  at the 1024-character limit, no room for a further trigger. Installation now names the policy and the build check;
  Troubleshooting has a row for a crashing or UNSAFE check-runtime (added in this pass). SKILL.md 280 lines.
- References and READMEs updated: in the change, the image paragraph of `docs/operations.md`. In this pass:
  `docs/operations.md` › Rollout / Upgrade › 3.2.1 (image only, schema apply a no-op; check-runtime exit 0 expected,
  which lines may be UNAVAILABLE; a policy mounted over the image's: what it must deny, and how Core below and from
  4.3.3 reports an open MSL / TEXT coder); README upgrade paragraph names 3.2.1.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no symbol changed.
  The skill's Converter isolation row says the sandbox loopback is "up under gVisor"; Core's measurement
  (`references/sandbox-under-gvisor.md`) has it up only on runsc release-20261102.0 and down from release-20261109.0
  on. Not changed here; it follows Core's wording.
- Standards (`ddd-standards`): no token, secret, setting or env variable involved. No finding.
- Version fields still at 3.2.0 (the release bumps them): `composer.json` `version`, `docs/openapi.yaml` `info.version`
  (line 5), the skill's `metadata.version`, the example image references in `docs/examples/kubernetes-multi-tenant.yaml`
  (lines 250, 352, 386, 413, 437).

## Trigger questions

A session given only the skill descriptions; the skill it picked:

| Question | Skill |
|---|---|
| `app:untrusted-input:check-runtime` crashes in the drive image with a segmentation fault (exit 139). What do we change? | ddd-module-clouddrive-server-specialist (Troubleshooting; operations › Rollout / Upgrade › 3.2.1), with Core's ddd-untrusted-input-specialist for the policy rule |
| We mount our own ImageMagick policy.xml into the drive pods. What must it deny after the 3.2.1 upgrade? | ddd-module-clouddrive-server-specialist (operations › Rollout / Upgrade › 3.2.1 step 3) |
