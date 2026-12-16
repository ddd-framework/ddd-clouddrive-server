# Knowledge check 3.19.0

Version: 3.19.0
Since: v3.18.0

## Changelog entries

- **perf(search): the stored texts of a page's passages are read each on a connection of its own.** The passages read up to twenty stored texts at once; over HTTP/2 (the HTTP client's choice for an https store) those reads shared one multiplexed connection to the store and waited behind each other's bytes: a page whose hits are all content hits (typically a continued page) could miss `search.passagesBudgetMilliseconds` and come without passages (`BUDGET`). The reads now use HTTP/1.1, one connection per read (`search.passageReadHttpVersion`, default `"1.1"`; `"store"` keeps the store's own `httpVersion`; `DriveDocumentTextService::findTextReadHttpVersion()`). Host notes: image only; a host with its own copy of `config/app/CloudDrive/Server/settings.php` gets the default without the key. Works with every client version; together with ddd-clouddrive 2.24.0 (`findFiles` without a node read per hit) a continued page of the agent's search answers with its passages and without the per-hit reads (`docs/operations.md` › Rollout / Upgrade › 3.19.0). — with the feature: config/app/CloudDrive/Server/settings.php (key and comment); docs/operations.md › Content index › Search latency (`passageReadHttpVersion`); code-map (stored-text reads, the three new symbols). This pass: skill `ddd-module-clouddrive-server-specialist` › troubleshooting row "content search slow" (3.19.0 reads over HTTP/1.1, the setting, the continued-page symptom); docs/operations.md › Rollout / Upgrade › 3.19.0 (new) and the object storage table row of `httpVersion` (the passage reads no longer follow it unless `"store"`); the changelog entry names its partner (every client; with ddd-clouddrive 2.24.0 the continued page of the agent's search)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveDocumentTextService::DEFAULT_PASSAGE_READ_HTTP_VERSION` | src/Domain/CloudDrive/Services/Server/DriveDocumentTextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentTextService::PASSAGE_READ_HTTP_VERSION_OF_STORE` | src/Domain/CloudDrive/Services/Server/DriveDocumentTextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveDocumentTextService::findTextReadHttpVersion()` | src/Domain/CloudDrive/Services/Server/DriveDocumentTextService.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` updated (troubleshooting row "content search slow"). No new skill; the description already routes slow content search and passages to it and has no room left (limits of `ddd-skill-creator`), so it stays unchanged.
- References and READMEs updated: docs/operations.md (Rollout / Upgrade › 3.19.0; object storage settings row of `httpVersion`); code-map and Search latency already complete with the feature. README needs no change (no env, schema or command).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the object storage row said `httpVersion` `1.1` is the fix where the store's HTTP/2 misbehaves; for the passage reads that now holds by default and the row says so. No symbol renamed or removed; `createTextReadHttpClient()` keeps its signature.
- Checked in the code: `findTextReadHttpVersion()` takes the setting through `DriveContentSearchService::readSearchSetting()` → `DriveServerSettings::get()` (the package config read with `Config`, tenant overlay only for allowlisted keys; this key is not tenant-overridable); empty or unknown values fall back to `"1.1"`, `"store"` with a store without `httpVersion` leaves the client's choice; covered by `DrivePassageTextReadsTest`.
- Standards (`ddd-standards`): the new value is a setting in the package config file, read through the config (no environment variable, no secret, no token or link format).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "The drive's content search answers the first page with passages, but the next page comes without them (`passageOmittedReason` BUDGET). Why, and what setting controls the stored-text reads?" → `ddd-module-clouddrive-server-specialist` (troubleshooting "content search slow"; docs/operations.md › Search latency: `search.passageReadHttpVersion`).
  - "Our object store must be read over HTTP/2 for the search passages too; how do we keep the store's own HTTP version?" → `ddd-module-clouddrive-server-specialist` (`search.passageReadHttpVersion` `"store"`, docs/operations.md › Rollout / Upgrade › 3.19.0).
