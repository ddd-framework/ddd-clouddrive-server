# Knowledge check 2.1.0

Version: 2.1.0
Since: v2.0.2

## Changelog entries

- feat(metrics): `/metrics` adds the gauge `drive_queue_oldest_age_seconds{queue_name}`, one series per queue of `drive_messenger_messages`: the seconds since the oldest message ready for a consumer became available (`delivered_at IS NULL` and `available_at` reached: a leased or a delayed message is not counted), 0 when none and before the Messenger table exists (`DriveMetricsController::findOldestReadyMessageAgeSecondsPerQueue()`). One grouped query over `messenger_messages`. docs/operations.md › Monitoring names an example alert. No host step. — `docs/operations.md` › Monitoring (the gauge, what "ready" means, where the age counts from, the example alert, why `drive_failed` alerts on the count instead); `docs/api.md` L4; `README.md` probes and metrics paragraph; SKILL.md row "Metrics" and the troubleshooting row "messages wait"; code-map (`DriveMetricsController`); `DriveMetricsController::findOldestReadyMessageAgeSecondsPerQueue()` docblock.

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveMetricsController::findOldestReadyMessageAgeSecondsPerQueue()` | src/Presentation/Api/Server/CloudDrive/DriveMetricsController.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass (a fresh session, not the one that built the change)

Done by a session that did not build 2.1.0 (review of `v2.0.2..HEAD`, commit 18d6296, plus its own follow-ups: a
`docs:` commit for the skill's troubleshooting row and a `test:` commit for the skip gate of two integration classes).
`ddd-knowledge-check release --since v2.0.2`: 1 new symbol, 1 named, 0 consistency findings.

- **Skills new or updated, `description` triggers:** `ddd-module-clouddrive-server-specialist` updated (row "Metrics"
  names the gauge; the troubleshooting row "messages wait" now names `drive_queue_oldest_age_seconds` climbing as the
  sign of a queue nobody drains). The description is at 1,019 of 1,024 characters and stays as it is: its triggers
  "/metrics", "probes", "workers" and "rows in drive_failed" reach the metric (checked with the trigger questions
  below). No new skill.
- **References and READMEs updated:** `references/code-map.md` (`DriveMetricsController`); `docs/operations.md` ›
  Monitoring; `docs/api.md` L4; `README.md`. `docs/openapi.yaml` describes `/metrics` without listing gauges: no
  change. `CHANGELOG.md` `## Unreleased`.
- **Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here):** the suggested
  alert "`drive_ingest` growing for 15 min" was replaced by the oldest-age alert in the building commit; checked,
  nothing else names it. No symbol renamed or removed. The client package does not describe the server's metrics:
  nothing to change there.
- **`ddd-standards`:** no own variant of a standard; no token, secret, setting or foreign input in the change.
- **Review findings:** the "waiting" definition matches the transport's fetch (`DriveDoctrineConnection::get()`:
  `available_at <= now`, ordered by `available_at`); `available_at` is written as UTC wall clock by both the
  transport and Symfony's connection (`new DateTimeImmutable('UTC')`, `Types::DATETIME_IMMUTABLE`) and the query binds
  the same type in UTC; a missing table answers 0 like the count. A row delivered to a dead consumer counts as under a
  lease until the takeover (as documented). Exposition: HELP/TYPE per metric, labels escaped by `addGauge()`,
  `queue_name` with the same keys as `drive_messenger_messages`. Conventions: no `private`/`final`, `strict_types`,
  `array<string, int>` return like the existing `countWaitingMessagesPerQueue()`.
- **Trigger questions** (skill picked from the listing descriptions by this session):
  - "How do I alert when a drive server queue stops being drained although it stays short?" →
    `ddd-module-clouddrive-server-specialist` ("/metrics", "workers").
  - "What does drive_queue_oldest_age_seconds count, and why is it 0 for a retry waiting for its backoff?" →
    `ddd-module-clouddrive-server-specialist` ("/metrics"; operations › Monitoring).
