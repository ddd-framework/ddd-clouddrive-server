# Knowledge check 3.0.2

Version: 3.0.2
Since: v3.0.1

## Changelog entries

- chore(deps): requires `mgamadeus/ddd` ^4.3.0; Core empties the scope-bound state of its services on a scope change; the drive sets its tenant label after the switch and keeps no named store, so nothing changes for a deployment. — `CHANGELOG.md` (no host step); the order is Core's rule, taught in Core's `ddd-service-specialist` › `references/database-scopes.md`; the drive's enter path is `DriveTenantContextService` (code-map).
- `config/process-state-classification.php` leaves Core's service properties to Core's own file; the inventory covers controllers (the drive's keep no state). — SKILL.md › Multi-tenant mode (Process state) points at the classification file; Core's `database-scopes.md` names which properties Core classifies.
- docs: why the drive keeps Core's per-scope statement timeout unset behind the pooler. — `docs/operations.md` › Tenants › PostgreSQL between tenant databases ("Statement timeouts of a tenant database").

## New symbols

None (no public symbol added since v3.0.1).

## Knowledge pass

- Checked by: the maintainer session, which did not build the change.
- Checked against code: `enterTenant()` sets the `tenant` context after `setActiveScope()`; no `setObjectStorage()` call in `src/`; the classification file lists no entry Core's file contradicts (the suite loads both).
- Standards (`ddd-standards`): no setting, secret or token change; the docs tell operators not to set `Base.Database.scopes.<SCOPE>.statementTimeoutSeconds` for tenant scopes.
- Stale knowledge: none.

## Trigger questions

| Question | Skill picked |
|---|---|
| Should the drive's tenant scopes use Core's per-scope statement timeout? | ddd-module-clouddrive-server-specialist (docs/operations.md › PostgreSQL between tenant databases) |
