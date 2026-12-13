# Knowledge check 3.3.0

Version: 3.3.0
Since: v3.2.1

## Changelog entries

- **Call classes in the web gateway:** a call names its class in `X-Drive-Call-Class` — `interactive` (a person waits; also every call without the header) or `background` (a worker, a command, an agent's tool run). Each class keeps a reserve of the pod's slots the other class cannot take (`DriveAdmissionSlotFile::isWithinCallClassReserve()`, `admitCallOfClass()`, `bindCallOfClass()`; nginx maps `$drive_slot_reserved_interactive` and `$drive_slot_reserved_background`, 3 each of 14, into `DRIVE_SLOT_RESERVED_INTERACTIVE` / `DRIVE_SLOT_RESERVED_BACKGROUND`; 0 = no reserve). A wave of an agent's tool runs storing pictures no longer takes the slots a person's tile and preview reads need, and the other way round. A caller without the header counts as interactive, so a host on an older client keeps 11 of 14 slots for its calls while no background call holds the background reserve. — skill `ddd-module-clouddrive-server-specialist` row "Web gateway" (Call classes 3.3.0) and the 401/…/429 troubleshooting row; `references/code-map.md` `Gateway\DriveAdmissionSlotFile` (every new member); docs/api.md 4.6 "Call classes"; docs/operations.md › Web gateway 3.
- A 429 for no free slot carries `Retry-After: 1` (nginx's refusal of the admission and the bind's refusal). — skill `ddd-module-clouddrive-server-specialist` row "Web gateway"; code-map (`DriveGatewaySubscriber::NO_SLOT_RETRY_AFTER_SECONDS`); docs/api.md 4.6 table (429 row); docs/operations.md › Web gateway 3; `docker/nginx.conf` header comment.
- **nginx** (`docker/nginx.conf`): two maps in the `http` block, `map $host $drive_slot_reserved_interactive { default 3; }` and `map $host $drive_slot_reserved_background { default 3; }` (the slots each class keeps of the pod's 14; 0 = no reserve for that class, both 0 = the behaviour of 3.2.x; a reserve is capped at half of the slots but one), passed as `fastcgi_param DRIVE_SLOT_RESERVED_INTERACTIVE` / `DRIVE_SLOT_RESERVED_BACKGROUND` in the admission location and in both main-pool locations; the 429 refusal adds `Retry-After: 1`. The shipped image carries all of it; a host that mounts its own nginx configuration adds the maps and the four parameters (without them the defaults, 3 each, apply and the 429 carries no `Retry-After`). — docs/operations.md › Rollout / Upgrade › 3.3.0 (step 2, own nginx configuration) and › Web gateway 3 (maps, FastCGI parameters, 0 = no reserve, cap); `docker/nginx.conf` comments; skill `ddd-module-clouddrive-server-specialist` row "Web gateway".
- **Deploy:** no schema change (`app:drive:schema:apply` is a no-op), an image step only, in the usual binding order. The slot file's records grow from 121 to 122 bytes (the call class); the entrypoint writes a fresh slot file at every start of a pod, so nothing is migrated, and old and new pods never share one. — docs/operations.md › Rollout / Upgrade › 3.3.0 (step 1); README upgrade summary (3.3.0 sentence, added in this pass); code-map (`RECORD_BYTES` 122 from 3.3.0).
- **Callers:** `mgamadeus/ddd-clouddrive` from 2.2.0 sends `X-Drive-Call-Class` (`interactive` from a web request, `background` from a worker or command). An older client sends none: all its calls count as interactive and get 11 of 14 slots while the background reserve stays unused; set `$drive_slot_reserved_background` to 0 until the hosts are on the new client if that matters. A proxy in front of the service must pass the header through. — docs/api.md 4.6 "Call classes" (the client's classes, missing header = interactive); docs/operations.md › Rollout / Upgrade › 3.3.0 (step 3, older clients, proxy); the client side in ddd-clouddrive's README and skill (2.2.0).

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveAdmissionSlotFile::$backgroundReservedSlots` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotFile::$interactiveReservedSlots` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotFile::CALL_CLASS_BACKGROUND` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotFile::CALL_CLASS_HEADER` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotFile::CALL_CLASS_INTERACTIVE` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotFile::DEFAULT_RESERVED_SLOTS_PER_CALL_CLASS` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotFile::RESERVED_BACKGROUND_PARAMETER` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotFile::RESERVED_INTERACTIVE_PARAMETER` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotFile::admitCallOfClass()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotFile::bindCallOfClass()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotFile::findCallClassOfServerParameters()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotFile::getReservedSlotsOfCallClass()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotFile::isWithinCallClassReserve()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotFile::normalizeCallClass()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotFile.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotRecord::$callClass` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotRecord.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveAdmissionSlotRecords::countHeldOfCallClass()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveAdmissionSlotRecords.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveGatewaySubscriber::NO_SLOT_RETRY_AFTER_SECONDS` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveGatewaySubscriber.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v3.2.1..HEAD` (648ef62), `## Unreleased`, README,
docs/api.md, docs/operations.md, `docker/nginx.conf`, the skill and `references/code-map.md`.

- **Code against docs (checked):** `DriveAdmissionSlotFile::RECORD_BYTES` 122; `DEFAULT_RESERVED_SLOTS_PER_CALL_CLASS`
  3, read from `DRIVE_SLOT_RESERVED_INTERACTIVE` / `DRIVE_SLOT_RESERVED_BACKGROUND` (missing or not numeric = 3,
  negative = 0), capped at `intdiv(slots − 1, 2)` ("half of the slots but one"); `isWithinCallClassReserve()` admits
  while the free slots after the call still cover the other class's unused reserve, so both reserves 0 = the 3.2.x
  admission and an interactive-only caller gets 11 of 14; a call without the header is interactive
  (`normalizeCallClass()`); nginx maps and the four FastCGI parameters (admission + both main-pool locations) and
  `Retry-After 1` on the 429 refusal match the docs; the entrypoint writes a fresh slot file at each start
  (`admit.php --init`). Unit suite green (349 tests, 6 skipped), `DriveAdmissionSlotFileTest` 21 tests.
- **ddd-standards / untrusted input:** no token, HMAC, secret or env variable; the header value is normalised to two
  known classes (anything else is interactive), it grants no right and only chooses a reserve.
- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — the trigger
  "429 (no free slot)" added; to stay at 1,019 characters "import-0.9/objects" left the description (the 0.9 import
  stays in the body, a one-time migration of 0.10). No new skill.
- References and READMEs updated: `references/code-map.md` (with the feature), docs/api.md 4.6 and docs/operations.md ›
  Web gateway (with the feature); in this pass the CHANGELOG host / operator section (nginx maps, deploy note, callers),
  docs/operations.md › Rollout / Upgrade › 3.3.0 (new entry) and the README upgrade summary.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): code-map keeps "121
  from 3.0.0" beside "122 from 3.3.0" as history; nothing renamed or removed. The client package (ddd-clouddrive 2.2.0)
  names server 3.3.0+ for the reserves; consistent.
- Version fields of the release: `composer.json` `version`, `docs/openapi.yaml` `info.version`, SKILL.md
  `metadata.version`, the image tags in `docs/examples/kubernetes-multi-tenant.yaml` (five `ddd-clouddrive-server:3.2.1`).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The drive answers 429 no free slot while an agent stores a wave of pictures." →
    `ddd-module-clouddrive-server-specialist` (row "Web gateway" › Call classes, troubleshooting 401/…/429 row;
    docs/operations.md › Web gateway); the client's wait in `ddd-module-clouddrive-specialist`.
  - "Thumbnails answer 503 during a picture wave." → client skill `ddd-module-clouddrive-specialist` first (the host
    turns the busy refusal into 503 + Retry-After, the card retries); server side: the interactive reserve
    (`$drive_slot_reserved_interactive`), this skill's Web gateway row.
  - "We run our own nginx config; what changes for 3.3.0?" → docs/operations.md › Rollout / Upgrade › 3.3.0, via this
    skill ("upgrading").
  - "The feed consumer logs CRITICAL." → client skill `ddd-module-clouddrive-specialist` (the consumer is the host's);
    no server change.
