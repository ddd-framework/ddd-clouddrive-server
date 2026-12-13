# Knowledge check 3.7.0

Version: 3.7.0
Since: v3.6.0

## Changelog entries

- **Previews and background calls no longer use up a tenant's interactive request budget:** every request a tenant sent drew from the one `limits.requestsPerMinute` of the pod, whatever its call class. Since 3.5.1 the preview lane admits a drive screen's tiles at once and the client (2.6.0) reads chat pictures from derivatives too, each preview being two requests (E3 `POST /api/drive/deliveries` and the delivery read); a few screens and galleries beside eight agent conversations used up the minute, and the tenant's tool calls (writes, image edits, sandbox saves) were refused 429 `REQUEST_RATE_EXCEEDED` for the rest of it. The admission now counts three budgets apart per tenant and pod (`DriveTenantRequestRate::findBudgetOfServerParameters()`, `countAndCheckOfBudget()`): **preview** (a delivery read of the preview lane and E3 sent with `X-Drive-Call-Class: preview`; `limits.previewRequestsPerMinute`), **background** (`X-Drive-Call-Class: background`; `limits.backgroundRequestsPerMinute`) and **interactive** (every other call, `limits.requestsPerMinute` as before). Credential, token and tenant checks are unchanged; each budget is the tenant's own. — `ddd-module-clouddrive-server-specialist` SKILL.md "Web gateway" row ("Request budgets (3.7.0)", renamed from "Unreleased" in this pass; preview lane counts against the preview budget); `references/code-map.md` (`DriveTenantRequestRate` budgets, `findBudgetOfServerParameters()`, `findRequestsPerMinuteOfBudget()`, `countAndCheckOfBudget()`); `docs/operations.md` › Tenants › Limits (budget table) and › Web gateway step 3; `docs/api.md` 1.8 (429 `REQUEST_RATE_EXCEEDED` per class) and the Preview lane paragraph; `DriveTenantLimits` docblock
- **A request counts once, only when admitted:** a request refused for no free slot, for an unusable slot file or for its budget used to keep its count, so a caller retrying a slot refusal (a page of tiles beyond the tenant's share of the preview lane) was counted for every attempt. The count is now given back on every refusal (`DriveTenantRequestRate::giveBack()`). nginx asks the admission once per client request (checked by a test). — `ddd-module-clouddrive-server-specialist` SKILL.md "Web gateway" row (each admitted request counts once, refusals give their count back); `references/code-map.md` (`DriveTenantRequestRate::giveBack()`, `findCountOfMinute()`, `buildCounterKey()`); `docs/operations.md` › Tenants › Limits ("What counts"); `docker/nginx.conf` header comment (one `auth_request` per client request)
- **New tenant limits** (`limits` of a tenant entry, per pod, optional): `previewRequestsPerMinute` (unset: the larger of 6000 and `requestsPerMinute`; a folder page of 200 tiles is 400 preview requests) and `backgroundRequestsPerMinute` (unset: the value of `requestsPerMinute`, counted apart). A tenant without `requestsPerMinute` stays without limits unless it sets one of the new keys. `docs/operations.md` › Tenants › Limits. — `docs/operations.md` › Tenants › Limits (table: setting and unset default per budget) and the tenant-file example (`backgroundRequestsPerMinute: 1200, previewRequestsPerMinute: 6000`); `references/code-map.md` (`DriveTenantLimits::$backgroundRequestsPerMinute`, `$previewRequestsPerMinute`, `DriveTenantRequestRate::DEFAULT_PREVIEW_REQUESTS_PER_MINUTE`)
- **Effective capacity grows:** with only `requestsPerMinute` set, a tenant may now send that many interactive plus as many background requests plus at least 6000 preview requests per minute and pod. The web shares and slots still bound its concurrent load; lower the new keys to keep the old ceiling. — `docs/operations.md` › Rollout / Upgrade › 3.7.0 step 3 (added in this pass) and › Tenants › Limits ("The class is the caller's claim", added in this pass: the ceiling is the sum of the three budgets)
- **Rollout order for the new keys:** a server up to 3.6.0 refuses a tenant entry whose `limits` holds an unknown key (the tenant is skipped as invalid). Add `previewRequestsPerMinute` / `backgroundRequestsPerMinute` to the tenant file only after every pod (web, consumers, maintenance) runs this release. The defaults need no tenant file change. — `docs/operations.md` › Rollout / Upgrade › 3.7.0 step 2 (added in this pass: add the keys after every pod runs 3.7.0; remove them before a rollback to 3.6.0); README upgrade paragraph (3.7.0 sentence, added in this pass)
- **Call classes of callers:** `mgamadeus/ddd-clouddrive` sends `background` from workers and commands (agent tool runs in workers included), `interactive` from web requests and `preview` for preview reads. The transfer role of the sandbox broker (`mgamadeus/ddd-agent-sandbox` 3.4.2) sends `background` on a transfer (saves and restores from inside a sandbox) that names no class and keeps a class its caller names; an older broker sends none, so its transfers count as interactive. Release that broker with this server; the order between the two does not matter. — `docs/api.md` Call classes / Preview lane paragraphs (the client's classes); `ddd-module-clouddrive-server-specialist` SKILL.md "Web gateway" row (sandbox broker transfers `background` from ddd-agent-sandbox 3.4.2, corrected in this pass: it said they send no class); `docs/operations.md` › Rollout / Upgrade › 3.7.0 step 4. CHANGELOG line corrected in this pass (it said sandbox transfers stay interactive)
- **The class is the caller's claim:** a tenant may send any of its calls as `background` (and any delivery read with its E3 issue as `preview`, also a small content read: the lane is not limited to derivatives), moving them into another of its own budgets; it never reaches another tenant's budget or slots, and `preview` counts against the preview budget only on the preview lane and E3 (on every other route it is interactive). Size `backgroundRequestsPerMinute` with that in mind. — `docs/operations.md` › Tenants › Limits ("The class is the caller's claim"); `DriveTenantRequestRate::findBudgetOfServerParameters()` docblock (`preview` on any other route: interactive). Entry added in this pass
- **No breaking change:** no public or protected signature changed since 3.6.0 except the two optional parameters appended to the `DriveTenantLimits` constructor (`backgroundRequestsPerMinute`, `previewRequestsPerMinute`; positional callers keep working). One behaviour of an existing method: `DriveTenantRequestRate::countAndCheck()` (the interactive budget) no longer keeps the count of a request it refuses. — `docs/operations.md` › Rollout / Upgrade › 3.7.0 heading line; `references/code-map.md` (`DriveTenantLimits`, `DriveTenantRequestRate::countAndCheck()` delegates to the interactive budget). Entry added in this pass after `git diff v3.6.0..HEAD -- src`
- **No schema step, no nginx or FPM configuration change** (the shipped `docker/nginx.conf` only changes a comment): an image step only (`docs/operations.md` › Rollout / Upgrade › 3.7.0). — `docs/operations.md` › Rollout / Upgrade › 3.7.0 step 1; README upgrade paragraph; `docker/nginx.conf` comment

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveTenantLimits::$backgroundRequestsPerMinute` | src/Modules/CloudDriveServer/Tenants/DriveTenantLimits.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantLimits::$previewRequestsPerMinute` | src/Modules/CloudDriveServer/Tenants/DriveTenantLimits.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRequestRate::BUDGET_BACKGROUND` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveTenantRequestRate.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRequestRate::BUDGET_INTERACTIVE` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveTenantRequestRate.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRequestRate::BUDGET_PREVIEW` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveTenantRequestRate.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRequestRate::DEFAULT_PREVIEW_REQUESTS_PER_MINUTE` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveTenantRequestRate.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRequestRate::DELIVERY_ISSUE_PATH` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveTenantRequestRate.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRequestRate::buildCounterKey()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveTenantRequestRate.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRequestRate::countAndCheckOfBudget()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveTenantRequestRate.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRequestRate::findBudgetOfServerParameters()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveTenantRequestRate.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRequestRate::findCountOfMinute()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveTenantRequestRate.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRequestRate::findRequestsPerMinuteOfBudget()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveTenantRequestRate.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantRequestRate::giveBack()` | src/Presentation/Api/Server/CloudDrive/Security/Gateway/DriveTenantRequestRate.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

Checked by a session that did not build the change, over `git diff v3.6.0..HEAD` (239ae33), `## Unreleased`, README.md,
the developer skill and its code map, `docs/api.md`, `docs/operations.md` and `docker/nginx.conf`, against
`DriveTenantRequestRate`, `DriveGatewayAdmission::admitRequest()`, `DriveAdmissionSlotFile` (lanes, call classes),
`DriveTenantRegistryLoader::buildLimits()` and the nginx locations.

- **Version:** 3.7.0, a minor: three request budgets with two new tenant-file keys, two new optional constructor
  parameters, public constants and methods on `DriveTenantRequestRate`.
- **No breaking change (checked with `git diff v3.6.0..HEAD -- src`):** the only signature change is the two optional
  parameters appended to `DriveTenantLimits::__construct()`; `countAndCheck()` and `findSecondsUntilNextMinute()` keep
  their signatures. One behaviour change: `countAndCheck()` no longer keeps the count of a request it refuses.
  Added to the changelog in this pass.
- **Rollout (checked):** `buildLimits()` returns null for any key outside `DriveTenantLimits::FIELD_NAMES`, so a 3.6.0
  pod skips the whole tenant entry: the "new keys only after every pod runs 3.7.0" rule holds and is now also in
  `docs/operations.md` › Rollout / Upgrade › 3.7.0 (it had no entry) with the rollback step (remove the keys first).
- **Higher ceiling (checked):** `findRequestsPerMinuteOfBudget()` gives background `requestsPerMinute` and preview
  max(6000, `requestsPerMinute`) as counters of their own, so the default ceiling per pod is
  2 × `requestsPerMinute` + max(6000, `requestsPerMinute`). Stated in the changelog and the rollout entry.
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-clouddrive-server-specialist` SKILL.md
  "Web gateway" row (with the change; "Unreleased" → "3.7.0" and the sandbox transfer class corrected in this pass);
  `references/code-map.md` names every new symbol. The description already routes "429", "rate", "gateway", "tenants";
  not extended.
- References and READMEs updated: `docs/operations.md` › Tenants › Limits, › Web gateway, the tenant-file example
  (with the change); › Rollout / Upgrade › 3.7.0 and the caller's-claim note (this pass); `docs/api.md` 1.8 and the
  Preview lane paragraph (with the change); README upgrade paragraph (this pass); CHANGELOG Host / operator (sandbox
  broker line corrected, caller's claim and no-breaking-change entries added, "no image change" corrected to "an
  image step only").
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): no doc still says
  one shared request budget (searched `requestsPerMinute`, "request rate", `REQUEST_RATE` in README, docs, skill and
  code map: the remaining mentions are the 3.4.0 / 3.5.1 rollout entries and older changelog sections, true for their
  versions; `docs/operations.md` › Rollout / Upgrade › 3.4.0 "every restore read counts as a request" still holds per
  class). No doc says a refused request counts. Two places said the sandbox runner's transfers send no class
  (SKILL.md, CHANGELOG): corrected for ddd-agent-sandbox 3.4.2. No symbol renamed or removed.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Agent tool calls get 429 REQUEST_RATE_EXCEEDED while people browse the drive's tiles" →
    `ddd-module-clouddrive-server-specialist` (Web gateway row, request budgets; `docs/operations.md` › Tenants › Limits).
  - "Can I add previewRequestsPerMinute to the tenant file before the rollout finishes?" →
    `ddd-module-clouddrive-server-specialist` (`docs/operations.md` › Rollout / Upgrade › 3.7.0 step 2: no).
- Review findings of this pass (code; reported to the maintainer, not fixed here):
  - **Caller-claimed class (accepted, documented):** the budget follows `X-Drive-Call-Class`. A tenant can send any
    call as `background` (doubling its default ceiling) and any delivery read with its E3 as `preview`; the preview
    lane checks no derivative kind, it also takes small content reads by design (`docs/api.md` Preview lane), bounded
    by the lane's 60 s and the tenant's 75 % share. Writes and every other route cannot reach the preview budget
    (`preview` elsewhere is interactive; the lane parameter is set only by the delivery location of nginx). Only the
    tenant's own budgets are touched; no other tenant is affected. Acceptable; documented in this pass.
  - **APCu give-back (low):** `giveBack()` is `apcu_fetch() > 0` then `apcu_dec()`, not one atomic step. Each give-back
    follows its own successful increment within the same minute key (TTL 120 s, `$countedAt` passed through), so the
    counter cannot go below zero by races between requests; only an eviction or `apcu_clear_cache()` between the two
    calls could make `apcu_dec()` act on a missing key. Transient effect of the over-limit increment and of a slot
    refusal's give-back: a concurrent request can be refused while a count is about to be returned (conservative, never
    over the limit).
  - **Other delivery issues with `preview` (low):** only E3 `POST /api/drive/deliveries` counts as preview; K13
    (`/system/blobs/{id}/deliveries`, EXTERNAL spaces) sent as `preview` counts as interactive. If the client issues
    previews of external files through K13, they still draw from the interactive budget.
  - Tests of this pass: `vendor/bin/phpunit --testsuite unit` 401 tests OK (6 skipped), `--testsuite kernel` 31 OK
    (1 skipped).
