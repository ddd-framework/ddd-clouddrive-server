# Knowledge check 3.17.1

Version: 3.17.1
Since: v3.17.0

## Changelog entries

- **fix: the AI description reaches the node read.** 3.17.0 sets `aiDescription` only when the client package's `DriveNodeGetResponseDto` declares it, and the image still carried ddd-clouddrive 2.17.0, so the field never came. The client floor is now `^2.22.1` and the image carries it. Captions written before 3.17.0 are read as they are (no backfill). Host notes: image only; pin ddd-clouddrive 2.22.1 or later on the host. — with the fix: CHANGELOG only (composer.json floor, lock). This pass: docs/operations.md › Rollout / Upgrade › 3.17.1 (image installs 2.22.1, host pins 2.22.1 or later, captions made before are read as they are, no backfill) and the 3.17.0 entry corrected (2.22.0 needed in the image AND on the host; the 3.17.0 image never sent the field); docs/operations.md › Content index › Machine captions; docs/api.md › 4.17 (the field needs the client in the service image and on the host, older captions read as they are); skill row "OCR and captions" and troubleshooting row "the file drawer shows no AI description of a picture" (image 3.17.1, host 2.22.1, a search hit on the caption proves the row exists)

## New symbols

None: no public symbol is new since v3.17.0.

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` updated (captions row, troubleshooting row). No new skill. The description already names "captions (K19/K20)" and "upgrading"; unchanged (within the limits of `ddd-skill-creator`).
- References and READMEs updated: docs/operations.md › Rollout / Upgrade › 3.17.1 (new) and › 3.17.0 (corrected), › Machine captions; docs/api.md › 4.17. README needs no change (no env, schema, setting or command; image only). docs/openapi.yaml unchanged (the field's shape is the same; `info.version` moves with the release commit). code-map unchanged (no symbol changed).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the 3.17.0 docs said the field "reaches a host only with ddd-clouddrive 2.22.0" (docs/operations.md › 3.17.0, › Machine captions; docs/api.md › 4.17; skill captions row and troubleshooting row) as if only the host had to move; the service image carries the client too and sets only fields its own installed DTO declares, so the 3.17.0 image (client 2.17.0) never sent it. All five places now say: image 3.17.1 or later (installs 2.22.1) and the host on 2.22.1 or later. No symbol renamed or removed.
- Captions made before 3.17.0 (checked in the code): the caption run K20 (`DriveBlobCaptionsService::writeCaptionOfNode()`) has written since 3.9.0 one derivative row per blob (kind CAPTION, variant CAPTION, state READY, the JSON of `DriveBlobCaption::toStoredJson()` in `placeholder`); neither that write nor `DriveBlobCaption::toStoredJson()` / `fromStoredJson()` changed between 3.9.0 and 3.17.1 (only the index task priority). `findCaptionOfNode()` reads the current version's released picture blob and then `findCaptionsOfBlobIds()` with the same kind, variant and state. So older captions are found; nothing missing. Absent by design: a current version whose blob has no caption yet (a new version), a non-picture blob, captions off for the tenant.
- Standards (`ddd-standards`): no token, link, secret, setting or env variable; a dependency floor only.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The drawer shows no AI description although the search finds the caption. What is missing?" → `ddd-module-clouddrive-server-specialist` (troubleshooting row "the file drawer shows no AI description of a picture": the service image must be 3.17.1 or later — the 3.17.0 image carried ddd-clouddrive 2.17.0 and never sent `aiDescription` — and the host on ddd-clouddrive 2.22.1 or later, drawer admin-ui 0.25.0; docs/operations.md › Rollout / Upgrade › 3.17.1).
  - "Do pictures captioned before the 3.17 update need a new caption run to show their AI description?" → `ddd-module-clouddrive-server-specialist` (docs/operations.md › Rollout / Upgrade › 3.17.1: no, they are read as they are; only a newer current version needs K19 / K20).
