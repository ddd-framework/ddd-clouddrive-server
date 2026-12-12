# Knowledge check 3.2.0

Version: 3.2.0
Since: v3.1.0

## Changelog entries

- A key prefix per tenant: the optional secret file `storage/prefix` of a tenant's directory puts every object of the tenant below it in its bucket (blobs, renditions, upload attempts, multipart uploads), and every listing, sweep, store probe and deletion stays below it, so a bucket may hold the owner's other data beside the drive (`DriveTenantStoragePrefix`). Strict form (segments of letters, digits, `.`, `_`, `-`, no leading slash, no empty, `.` or `..` segment, nothing else inside a segment (a line feed included), at most `DriveTenantStoragePrefix::MAX_SEGMENTS` segments and `DriveTenantStoragePrefix::MAX_BYTES` bytes, the trailing slash added); anything else skips the entry with the new reason `DriveTenantRegistryLoader::REASON_INVALID_STORAGE_PREFIX`. The prefix is part of the bucket fingerprint (`DriveTenantFingerprints::buildBucketFingerprint()`, `app:drive:tenants:fingerprint`); a tenant without one keeps its fingerprint and its keys. Two entries in one bucket stay refused whatever their prefixes (`SHARED_RESOURCE`). — `docs/operations.md` › Tenants › Secrets layout (table row and › Key prefix), › The tenant file (`SHARED_RESOURCE`, `INVALID_STORAGE_PREFIX`), › Onboarding a tenant steps 1–2; SKILL.md › Multi-tenant mode (Entries); code-map › `DriveTenantStoragePrefix`; README (multi-tenant bullet and requirements, added in this pass)
- The reference manifest shows the prefix and switches `officeRenditions.enabled` on through a stage file, so the sandbox probe runs. — `docs/examples/kubernetes-multi-tenant.yaml` (header, `storage-prefix`, ConfigMap `drive-settings`, `APP_STAGE`); `docs/operations.md` › Tenants › Rollout links the example
- The converter sandbox's seccomp program (`/usr/local/lib/clouddrive/converter-sandbox.bpf`, `docker/sandbox-seccomp`) also refuses new user namespaces: `unshare()` and `clone()` with `CLONE_NEWUSER` answer EPERM, `clone3()` answers ENOSYS (the C library falls back to `clone()`). The runtime probe requires the refusal (`unshare --user`), so the sandbox stays off under an older program. LibreOffice and git run unchanged under it. The container's profile `docker/seccomp/converter-sandbox.json` is unchanged: bubblewrap itself still creates the job's namespaces before the program applies. — `docs/operations.md` › Converter isolation › Sandbox › System calls; SKILL.md › Converter isolation ("user namespaces refused inside", added in this pass); README sandbox bullet (added in this pass)
- Requires `mgamadeus/ddd` ^4.3.2: the sandbox's network namespace is created by `unshare --user --net` before bubblewrap (no route and nothing of the host reachable; loopback down on runc, up under gVisor, which brings up the new namespace's own loopback; bubblewrap's `--unshare-net` only where `unshare` cannot, never under gVisor), which also runs under gVisor. The mount check reads the arguments of the mode Core chose for each job (`DriveConverterIsolationService::buildSandboxBubblewrapArguments()`); the image build requires util-linux 2.36.1 (`unshare --map-user`). — `docs/operations.md` › Sandbox › Namespaces (loopback wording corrected in this pass); SKILL.md › Converter isolation; README requirements (Core 4.3.2; util-linux 2.36.1 added in this pass); Core's `ddd-untrusted-input-specialist` › network namespace
- Nothing to change for tenants without a prefix. Changing a tenant's prefix later is changing its store: it needs the new bucket fingerprint, and nothing is moved (docs/operations.md › Tenants › Secrets layout › Key prefix). Adding a prefix to an existing tenant whose bucket also holds other data of the owner: the operator's steps (disable, copy the drive's objects below the prefix, `storage/prefix`, new fingerprint, store probe, enable, then delete the old copies) in docs/operations.md › Rollout / Upgrade › 3.2.0. — `docs/operations.md` › Key prefix ("Changing a tenant's prefix is changing its store") and › Rollout / Upgrade › 3.2.0 (written in this pass, with the steps for adding a prefix to an existing tenant)
- An installation that points `officeRenditions.sandboxSeccompProgramPath` to a program of its own rebuilds it from `docker/sandbox-seccomp` (or adds the user-namespace rules): the probe refuses a program that allows them, and renditions and merges stay off (L1 names the reason). The image's program needs nothing. — `docs/operations.md` › Rollout / Upgrade › 3.2.0 step 2; README upgrade paragraph (added in this pass)
- The named store's prefix (`Common.ObjectStorage.stores.clouddrive.prefix`) stays single-tenant only: a tenant's keys are its own prefix plus the drive's key. — `docs/operations.md` settings table (`Common.ObjectStorage.stores.clouddrive.prefix`: single-tenant only) and › Key prefix; README requirements

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `DriveConverterIsolationService::SANDBOX_NETWORK_NAMESPACE_MODES` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveConverterIsolationService::buildSandboxBubblewrapArguments()` | src/Domain/CloudDrive/Services/Server/DriveConverterIsolationService.php | docs/operations.md |
| `DriveTenantRegistryLoader::REASON_INVALID_STORAGE_PREFIX` | src/Modules/CloudDriveServer/Tenants/DriveTenantRegistryLoader.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |
| `DriveTenantStoragePrefix` | src/Modules/CloudDriveServer/Tenants/DriveTenantStoragePrefix.php | .claude/skills/ddd-module-clouddrive-server-specialist/references/code-map.md |

## Knowledge pass

- Checked by: a fresh session that did not build the change; the diff v3.1.0..94b4038 read against the changelog,
  `docs/operations.md`, `docs/api.md`, `docs/openapi.yaml`, README, the example manifest, the skill and
  `references/code-map.md`.
- Checked against code: `DriveTenantStoragePrefix` (segment pattern anchored with `\z` since 94b4038, so no segment ends
  before a line feed; `MAX_SEGMENTS` 8, `MAX_BYTES` 256, trailing
  slash added, empty = none); `DriveTenantRegistryLoader` refuses a bad prefix with `INVALID_STORAGE_PREFIX` before
  the fingerprints, verifies `resourceFingerprints.bucket` with the prefix and keeps the bucket-only fingerprint on
  the tenant for the cross-entry `SHARED_RESOURCE` rule; `buildBucketFingerprint()` appends `|prefix` only when one is
  set (unchanged fingerprint without one); `DriveBlobsService::getObjectStorageSettings()` passes the normalised
  prefix to Core's S3 store and refuses a file changed since loading; `storage/prefix` is optional and part of the
  secret digests; the seccomp source adds EPERM for `unshare`/`clone` with `CLONE_NEWUSER` and ENOSYS for `clone3`
  (x86_64 and aarch64 only, else the build fails); the probe script adds `unshare --user`; the mount check runs over
  both `SANDBOX_NETWORK_NAMESPACE_MODES` in the availability check and over the chosen mode's arguments per job;
  `composer.json` requires ddd ^4.3.2; the Dockerfile fails below util-linux 2.36.1 (bookworm ships 2.38).
- Fixed in this pass: "loopback down" stated unconditionally (CHANGELOG, operations › Sandbox › Namespaces, the
  `DriveConverterIsolationService` class docblock, a test message, the skill's Converter isolation row): Core 4.3.2's
  loopback is down on runc and up under gVisor (its own), no route and no host access either way; bubblewrap's own
  namespace never under gVisor. Rollout / Upgrade had no 3.2.0 section: added (image, own seccomp program, tenants
  without prefix, check) with numbered steps for adding a prefix to an existing tenant whose bucket holds other data
  (disable, copy `<key>` to `<prefix><key>`, `storage/prefix`, new fingerprint, store probe, enable, then delete the
  old copies), linked from › Key prefix and the CHANGELOG Upgrade entry. README: multi-tenant bullet and
  requirements name the prefix, the sandbox bullet the user-namespace refusal, requirements util-linux 2.36.1, the
  upgrade paragraph 3.2.0.
- Skill: `ddd-module-clouddrive-server-specialist` updated: description names "tenant key prefix in a shared bucket"
  and "converter sandbox under gVisor" (1024 characters, no `#`; "EdDSA contexts" dropped, "401 CONTEXT_*" stays);
  the Converter isolation row names the user-namespace refusal and the loopback per runtime.
- Standards (`ddd-standards`): no token, HMAC format or secret added (the bucket fingerprint keeps the existing HMAC
  under the platform's fingerprint key); `storage/prefix` is a secret file of the tenant beside its other storage
  values, no env variable, no setting moved into env.
- Stale knowledge: no renamed or removed public symbol; the per-job mount check reads the chosen mode's arguments
  (operations › Namespaces says so). The 3.1.0 sections keep their wording ("loopback only") as the 3.1.0 behaviour.

## Trigger questions

| Question | Skill picked |
|---|---|
| Can we keep a tenant's drive objects under a prefix in a shared bucket that also holds our other data? | ddd-module-clouddrive-server-specialist (operations › Tenants › Secrets layout › Key prefix; Rollout / Upgrade › 3.2.0 for an existing bucket) |
| How do I add a key prefix to a tenant that already has files in its bucket? | ddd-module-clouddrive-server-specialist (operations › Rollout / Upgrade › 3.2.0 › Adding a prefix to an existing tenant) |
| Does the converter sandbox run under gVisor, and is its loopback up there? | ddd-module-clouddrive-server-specialist (operations › Converter isolation › Sandbox › Namespaces, Runtime); generic sandbox: ddd-untrusted-input-specialist |
| Renditions went off after the upgrade and L1 says the seccomp program does not refuse new user namespaces | ddd-module-clouddrive-server-specialist (operations › Rollout / Upgrade › 3.2.0 step 2) |
