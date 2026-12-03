# Knowledge check 0.2.1

Version: 0.2.1
Since: v0.2.0

## Changelog entries

- **Fixed:** `.md`, `.txt` and other text files whose sniffed content type is a code type (`text/html`, `text/x-shellscript`, `text/x-c`, `application/json` …) were listed and filtered as CODE. Between the two textual families TEXT and CODE the extension now decides: a content type of TEXT or CODE (exact or by prefix) with an extension of TEXT or CODE gives the extension's family (`DriveFileFamily::TEXTUAL_FAMILIES`). The same in `findFamily()` (list items' `family`) and in the SQL condition of the `families` filter, the C19 counts and the `kind` order. Everything else unchanged (`notes.md` as `application/pdf` stays PDF, `.json` as `text/plain` stays CODE, no extension: the type decides). The family is derived at read time, so a rename (`x.html` → `x.txt`) changes it; no DDL, no data change. — `docs/api.md` › 4.8 List filters and orders (`families` row); `docs/openapi.yaml` (`families` parameters); SKILL.md › Operation (Lists), Troubleshooting (`.md` / `.txt` files listed as CODE); `references/code-map.md` › Lists and copies (`DriveFileFamily`, `TEXTUAL_FAMILIES`)

## New symbols

None: no public symbol is new since v0.2.0 (`DriveFileFamily::TEXTUAL_FAMILIES`, `findTextualContentTypes()`, `findTextualContentTypePrefixes()` and `findTextualExtensions()` are members of the existing `DriveFileFamily`, named in `references/code-map.md`).

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-server-specialist` — description unchanged; body: Operation row Lists (extension decides between TEXT and CODE), new Troubleshooting row "`.md` / `.txt` files listed as CODE".
- References and READMEs updated: `docs/api.md` › 4.8 `families` row (the rule, examples, rename); `docs/openapi.yaml` (the three `families` parameter descriptions); `references/code-map.md` (`DriveFileFamily`); CHANGELOG `## Unreleased`. README, AGENTS.md and `docs/operations.md` state no family rule: no change.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the `families` text of `docs/api.md` said only "an unspecific type: the extension decides; `text/plain` with a family's extension: that family", which left out the TEXT/CODE rule; extended. No text still says the content type wins for `text/html`, `application/json` or shell types.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "Our `.md` and `.txt` files show up under the CODE filter of the drive list, why, and what do we change?" → `ddd-module-clouddrive-server-specialist` (Lists, Troubleshooting row `.md` / `.txt` files listed as CODE); `docs/api.md` › 4.8.
  2. "After renaming `x.html` to `x.txt` the file moved from CODE to TEXT — bug?" → same skill (Operation › Lists: the family is derived at read time from the stored type and the current name); `docs/api.md` › 4.8.
