# Knowledge check 3.20.2

Version: 3.20.2
Since: v3.20.1

## Changelog entries

- **fix(search): the windows are read first and alone; one HTTP client per store (3.20.1 regression).** Field (3.20.1, S3-compatible store, every point with windows): `content-passages` ended at ~1.35 s with 0 of 20 passages on every page. 3.20.1 sent the windows and the further matches' texts (up to 512 KiB each) in one round: on a store where each new connection costs 0.3 to 0.5 s the texts doubled the connections the windows waited for, and the round's deadline cancelled every window. Now round one reads the windows (and the text starts of points without a window) alone; the further matches read their texts only after the passages, for the first `DriveContentSearchService::FURTHER_MATCH_TEXTS_PER_PAGE` (5) word hits and within `search.furtherMatchesBudgetMilliseconds`. Every stored-text read runs on ONE HTTP client per store (`DriveDocumentTextService::findTextReadHttpClient()`, keyed by tenant, generation, endpoint, bucket and HTTP version; up to 32 connections), so the further matches and a second search of the same request reuse the windows' keep-alive connections instead of setting up new ones. A read past its deadline is cancelled, the reads that ended are kept. Measured with a store stub where every request costs 300 ms and 6 run at once, 12 windows and 12 texts: every window within the 1 s budget, no text reaching the store before the last window ended. Host notes: image only, no reconcile; rollback to the 3.20.0 image, not 3.20.1. — skill `ddd-module-clouddrive-server-specialist` (Troubleshooting › content search slow; content index row: 3.20.2, `DriveContentSearchService::FURTHER_MATCH_TEXTS_PER_PAGE`, `DriveDocumentTextService::findTextReadHttpClient()`), `references/code-map.md` (further matches: round one windows, round two texts, the client key), `docs/operations.md` (3.20.2 host note; Content index › Search latency: `content-passages` = windows alone, `content-further`, one HTTP client per store; settings › `furtherMatchesBudgetMilliseconds`), `docs/api.md` (C3/C4 passages: texts after the windows, first 5 hits), `config/app/CloudDrive/Server/settings.php` (comment of `furtherMatchesBudgetMilliseconds`), `config/process-state-classification.php` (the kept client and its key)

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveContentSearchService::FURTHER_MATCH_TEXTS_PER_PAGE` | src/Domain/CloudDrive/Services/Server/DriveContentSearchService.php | .claude/skills/ddd-module-clouddrive-server-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` updated (content
  index row and the "content search slow" troubleshooting row name 3.20.1's lost windows and the 3.20.2 fix);
  `metadata.version` follows the release. Description unchanged: "weak/slow search" already routes passages missing
  for the time; it stands at the 1,024-character limit.
- References and READMEs updated: `references/code-map.md`, `docs/operations.md` (host note, Search latency,
  settings), `docs/api.md`, the setting's comment in `config/app/CloudDrive/Server/settings.php`. The knowledge pass
  added to the 3.20.2 host note and the changelog: no reconcile, rollback to the 3.20.0 image (never 3.20.1); marked
  the 3.20.1 host note superseded (do not deploy).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the removed
  `DriveContentSearchService::findBlobsForFurtherMatchesOfPage()` is named nowhere outside the changelog; every
  "passages and further-match texts in ONE round / side by side with the windows" wording (skill, code map,
  operations Search latency and settings, api.md, settings comment, docblocks of `readPassagesOfPageWithinDeadlines()`
  and `findFurtherMatchesBudgetMilliseconds()`) now describes 3.20.1 as history only; "a new client per round" stands
  only as the pre-3.20.2 history in the docblock of `findTextReadHttpClient()`. The 3.20.1 host note keeps its text as
  history, marked superseded. Docblock of `DriveDocumentTextService::$textReadHttpClientKey` now names the generation
  like the key does. No other package links to these symbols. The test-only commit (the side-by-side window read test
  given room on a busy CI runner) changes no behaviour and needs no knowledge.
- ddd-standards: the kept client (`HttpClient::create()` with only `http_version` and the connection cap) carries no
  credential, header or token of its own: every read is a presigned URL from `ObjectStorage::createTemporaryUrl()`
  (`TEXT_READ_URL_SECONDS`); its key is a SHA-256 over tenant id and generation, endpoint, bucket and HTTP version
  (no secret in it), so another tenant or generation never reuses it; classified in
  `config/process-state-classification.php`. No own token or HMAC format, no new secret or env variable, no setting
  from the environment.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "After the drive server upgrade every content search page comes without passages (`content-passages` ~1.35 s,
    `passageOmittedReason` BUDGET) on our S3-compatible bucket — what changed and how do we roll back?" →
    `ddd-module-clouddrive-server-specialist` (Troubleshooting › content search slow; `docs/operations.md` 3.20.2
    host note: take 3.20.2, rollback 3.20.0).
  - "Why do the further matches of a content hit need extra time, and how many stored texts may a page read for
    them?" → `ddd-module-clouddrive-server-specialist` (`references/code-map.md`, `docs/operations.md` › Search
    latency: after the windows, first 5 hits, `search.furtherMatchesBudgetMilliseconds`).
