# Drive service API

The drive service of `mgamadeus/ddd-clouddrive-server`: who may call it, its routes, the shapes of its answers and the
semantics a caller relies on. Two roles appear: the **service** (this package) and the **client** (the package
`mgamadeus/ddd-clouddrive` in the host application). The machine-readable twin is [`openapi.yaml`](openapi.yaml); the
prose here wins on any difference. Operation of the image: [`operations.md`](operations.md).

## Summary

- **103 routes in 12 groups** (see "Routes"): contexts 1, spaces 4, nodes/lists/search 20, versions 9, content 7,
  upload 8, bulk 6, transfer 4, working copies 19, change feed 1, system API 20, status, settings, probes and metrics 4.
- **Two credentials on every JSON call:** the host's service credential (`Authorization: Bearer`, normal or read-only)
  and a call context the host signs (`X-Drive-Context`, EdDSA JWS, at most 60 s, bound to the call, modes USER and
  SYSTEM). Three token kinds of the service carry bytes: delivery (60 s, in the query of the internal path), upload and
  working copy (header `X-Drive-Token`).
- **Bytes always pass the host's backend:** the byte routes `/drive-content/*` are internal, without an ingress; every
  byte call carries the host's credential and the token of its purpose. A download is streamed by the host's PHP
  (`stream`, the client's default) or handed to the host's nginx by `X-Accel-Redirect` (`x-accel`); an upload is
  streamed by the host. The service has no public link, no redirect and no CORS.
- **Semantics:** one transaction per mutation; an operation key on every mutating call (`X-Drive-Operation-Key`, bound
  to a request hash and the host's `iss`, kept 7 days, a replay rebuilds the answer from stored ids); "not found" vs
  "forbidden", keyset vs offset paging and the limits below. Asynchronous jobs run with the rights checked at enqueue.

## 1. Parties and access

### 1.1 Parties

| Party | Reaches | With |
|---|---|---|
| Host application (PHP, with the client) | JSON API `/api/drive/*` server to server | service credential + call context |
| Host application (PHP or its nginx) | byte routes `/drive-content/*` on the service's internal address: PHP streams downloads (`stream`) and every upload; nginx serves a download by `X-Accel-Redirect` (`x-accel`, 1.7) and adds the credential | service credential + token of the purpose |
| Browser of a person | only the host: its content URL and its upload routes; never the service | the host's session or the host's own content token |
| Sandbox runner | byte routes `/drive-content/workingCopies/*` through its transfer proxy; the proxy adds the host's credential, the runner never holds it | working-copy token (runner) + service credential (proxy) |
| Service | nothing outside itself; never the host | its own database, bucket, clamd |

### 1.2 Service credential

| Item | Rule |
|---|---|
| Header | `Authorization: Bearer <credential>`; one credential per host deployment (e.g. `example` in production, one per development workspace) |
| Kinds | `NORMAL`; `READ_ONLY` for a development workspace on production data: every mutating route answers 403 `READ_ONLY_CREDENTIAL`; reads never write derived objects (rendition, sanitised SVG): a stored one is served, else the rendition answers `FAILED` |
| Routes | every JSON route and every byte route `/drive-content/*`. A byte call without a valid credential answers 401 even with a valid token; a READ_ONLY credential reads bytes (E4, I19) and writes none (F3, F4, I16–I18 answer 403 `READ_ONLY_CREDENTIAL`) |
| `TRANSFER` | the credential of a transfer proxy: reaches only the working-copy byte routes `/drive-content/workingCopies/*`; every other route answers 403 `TRANSFER_CREDENTIAL` (it lists nothing and mints no token) |
| Missing or unknown | 401 |
| Storage | a secret of the host; the service holds a SHA-256 hash per credential in its environment (`CLOUDDRIVE_SERVER_API_KEYS`, operations.md), in multi-tenant mode in the tenant file (1.8) |

### 1.3 Call context (`X-Drive-Context`)

A compact JWS (RFC 7515/7519), built for every call: never reused across an account switch or the next message of a
worker.

| Part | Value |
|---|---|
| `alg` | `EdDSA` (Ed25519). The host holds the private key, the service only the public key per `kid`: a leak of the service cannot forge a context. `HS256` is refused |
| `kid` | key id of the host's signing key, `[A-Za-z0-9._-]{1,64}` (e.g. `example-prod-2026-12`; rotation: two keys valid at once) |
| `iss` | the host deployment's id, equal to the credential's host (`example`); mismatch → 401 |
| `aud` | `clouddrive-service` |
| `iat`, `exp` | `exp - iat <= 60`; clock skew accepted 5 s |
| `jti` | random 128 bit; not stored (a replay inside 60 s is harmless: the credential is needed too) |
| `mode` | `USER` \| `SYSTEM` |
| `principalKey` | `account:<id>`; SYSTEM: the acting job, `system:<job>` (e.g. `system:sandbox`) |
| `onBehalfOfPrincipalKey` | the operator behind an agent, else absent |
| `audience` | `INTERNAL` \| `SHARED` (a mount shared with outside users) |
| `unrestrictedRights` | the rights the caller holds on **every** space: a subset of `[READ, WRITE, MANAGE]`, empty = none; ignored in SYSTEM |
| `scopeGrants` | `[{scopeKeys: [...], rights: [READ, WRITE, MANAGE], canEmptyTrash?: bool}]`; a key ending in `:*` matches by prefix; `canEmptyTrash` (optional, default false; not a bool → 401 `CONTEXT_INVALID`) adds EMPTY_TRASH beside WRITE (4.12); a right name outside the three → 401 |
| `cb` | call binding: lowercase hex SHA-256 of `"<METHOD> <path>"` in canonical form — method in upper case, the percent-decoded path from the service's root (with `/api/drive` or `/drive-content`), no query — of the call that carries the context; mismatch → 401 `CONTEXT_BINDING_MISMATCH`. A context taken from one call cannot be replayed on another route inside its 60 s |

Registration of a large context: a context whose header line (`X-Drive-Context: <jws>`, measured whole) reaches
**6 KiB** is posted to `POST /api/drive/contexts` (body: the JWS); the proxies in front of the service allow 8 KiB per
header. The service stores registered contexts in its database (shared by every replica). The answer is a `contextId`
valid until the JWS's `exp` and bound to the SHA-256 of the JWS; the call then sends `X-Drive-Context-Id` instead of
`X-Drive-Context`. The JWS's `cb` names the call that will send the id (not A1), and the service compares it on that
call. A second registration of the same JWS answers the same id. Unknown or expired id → 401.

### 1.4 What SYSTEM may and USER never may

| Only SYSTEM | Routes |
|---|---|
| Create or find a space by `spaceKey` | K1, K2 |
| Set scope keys and the limits of a space beyond the USER settings | K3, K4 |
| Read the change feed of all spaces | J1 |
| Reach a space of kind `externalDrive` (EXTERNAL) and its blobs | K9–K17 |
| Query over all spaces, rights ignored | K5, K6 |
| Purge live nodes without trash | K7 |
| Erase a space | K8 |
| Service status | L1 |

The byte routes (E4, F3, F4, I16–I19) take the credential but no call context and no mode: the token was issued under
a context (E3, F1/F2, I8, I14, K9, K13, K17) and carries its principal; the service runs the use as that principal.

USER calls on these answer 403 `SYSTEM_ONLY`. A `scopeKeys` field in a USER request body is dropped (B4 answers 400 for it). Every other route
takes both modes; in SYSTEM the space rights are not applied, the audience rules (`SHARED`, write lock) are.

### 1.5 Token kinds of the service

All three are the service's HMAC-SHA256 over a JSON payload (`<base64url payload>.<base64url mac>`) with a key only the
service holds (`CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS`; in multi-tenant mode a key per tenant and the claim `tn`, 1.8).
Every token names the **host it was issued to** (the credential's host
of the issuing call): it is valid only together with that host's credential on an internal byte route; with another
host's credential it answers 403 `TOKEN_INVALID` like a forged one.

| Token | Issued by | Payload | Lifetime | Checked at use |
|---|---|---|---|---|
| Delivery | E3 `POST /deliveries`, K13 (blob of an EXTERNAL space), K14 (READY rendition) | host, `driveNodeId`, `driveFileVersionId`, `purpose`, `principalKey`, `onBehalfOfPrincipalKey`, `audience`, `expiresAt`; K13/K14: `driveBlobId`, `fileName`, `contentType`, `isOfficeRendition` instead of node and version | 60 s | credential (401), host, mac, expiry (403 `TOKEN_EXPIRED`); the version's blob still RELEASED, the node not trashed, the variant rule of the purpose (inline allow-list, sanitised SVG, rendition) — the rights were checked at issue; records VIEWED / DOWNLOADED with the dedup of `accessEventDedupSeconds` |
| Upload | F1 reservation, F2, K9, K17 | host, `driveBlobId`, `driveSpaceId`, `principalKey`, `sizeBytes`, `partCount`, `expiresAt` | `uploadUrlLifetimeSeconds` (3600) | credential (401; READ_ONLY 403), host, mac, expiry; blob still UPLOADING; part number within `partCount`; `Content-Length` present and within the part; `Content-MD5` when sent |
| Working copy | I14 restore grant, I8 stage (inside each staged upload) | host, `driveWorkingCopyId`, `driveSpaceId`, `driveBlobId` (one token per blob), `principalKey`, `operations` (`PUT_STAGED`, `READ_RESTORE`), `expiresAt` | `uploadUrlLifetimeSeconds` for uploads, `transfer.tokenLifetimeSeconds` for a restore grant | credential (401; READ_ONLY 403 on I16–I18), host, mac, expiry; the blob of the path is the token's `driveBlobId` (403 `TOKEN_INVALID` otherwise) and still belongs to the token's working copy: PUT_STAGED only while it is the `stagedDriveBlobId` of an entry of exactly this copy, READ_RESTORE only while it is staged in this copy or the blob of a version of the copy's space (403 `TOKEN_INVALID` otherwise); READ_RESTORE also serves STAGED, PENDING and SCAN_FAILED blobs of that copy, which E4 refuses |

**Where a token travels.** The delivery token in the query of the internal path (`?token=`), because the host's
`X-Accel-Redirect` target carries a path and nothing else; the upload token and the working-copy token in the header
`X-Drive-Token`. The credential always in `Authorization`, set by the host's PHP, the host's nginx (from its own
configuration, never from the browser's request) or the runner's transfer proxy. No token reaches a browser: the host's
content URL carries the host's own token, the upload goes to the host's routes.

Rules of the byte answers:

| Rule | Value |
|---|---|
| Expired delivery token | 403 `TOKEN_EXPIRED`; no redirect. The host asks E3 for a fresh token on **every** request of its content URL, so a range request after a minute (video seek, PDF viewer, resumed download) starts at the host again, which checks the rights again |
| Referrer | `Referrer-Policy: no-referrer` and `X-Content-Type-Options: nosniff` on **every** answer of a byte route, refusals included: after an `X-Accel-Redirect` only the service's headers reach the browser. In `stream` mode the host passes them on |
| Caching | the service sets `Cache-Control`: bytes (200/206) and 304 `private` with the validators `ETag` and `Last-Modified`, every refusal or error `no-store`. In `x-accel` mode the host sets **no** `Cache-Control` on its `X-Accel-Redirect` answer (both would reach the browser). In `stream` mode the host passes the service's value; its own answers without bytes are `private, no-store` |
| Cookies | the host's content URL is stateless (its own token in the path); a `Set-Cookie` on its answer would reach the browser through `X-Accel-Redirect`: the content route sets none |
| Ranges | `Range`, `If-Range`, `If-None-Match`, `If-Modified-Since` are forwarded by the host; 206 / 304 / 416 and `Content-Range`, `ETag`, `Accept-Ranges`, `Content-Disposition`, `Content-Type`, `Content-Length` come back unchanged |
| Logs | the query parameter `token` and the `Authorization` / `X-Drive-Token` values are redacted in the host's nginx, the service's nginx and the service log. The host's nginx logs `$request_uri` plus `$uri` (the internal location without `$args`), and its internal location logs errors at `crit` only (an upstream error line would quote the upstream URL with `?token=`) |
| Client address | the host's nginx sends `X-Forwarded-For $proxy_add_x_forwarded_for`; the service takes the first address outside `CLOUDDRIVE_SERVER_TRUSTED_PROXIES` |
| Token length | `fileName` ≤ 255, a whole token ≤ 4096 characters; a longer token is refused when it would be issued (400 `TOKEN_TOO_LONG`), never cut |

The host's own content URL is the host's token, not the service's: the client mints it, and on each fetch the host
builds the current context, calls E3 and then, by its delivery mode (1.7), either streams E4 itself or answers with
`X-Accel-Redirect` to its internal location.

### 1.6 The call context provider of the client

The client builds every context through one port, `DriveCallContextProvider`, and ships a default:

| Caller | Default context |
|---|---|
| Account with an admin role | `unrestrictedRights: [READ, WRITE, MANAGE]` |
| Any other account | the own-drive grant: `agentDrive:account:<accountId>` with READ, WRITE |
| No account | no grants |

A host overrides the provider to map its own roles to grants; `DriveScopeGrant::create($scopeKeys, [WRITE], canEmptyTrash: true)` gives
a caller the right to empty a space's trash without MANAGE (4.12). `DriveCallContextProviderContractTestCase` (client) checks
a provider per right: an account without rights gets no grant matching the space's scope keys; WRITE implies READ and
not the reverse; MANAGE implies WRITE and not the reverse; `unrestrictedRights` is a closed subset; a USER context never
carries the scope keys of SYSTEM-only actions; the own-drive key of the default resolver matches the default grant.

### 1.7 Host configuration: how a download reaches the browser

The client carries the mode; the service is the same in both.

| Key (client config `CloudDrive.content`) | Value |
|---|---|
| `deliveryMode` | `stream` (default) \| `x-accel` |
| `accelInternalPrefix` | the internal location of the host's nginx for `x-accel`, e.g. `/internal/drive`; it maps 1:1 to the service's `/drive-content` |
| `serviceUrl`, credential | the service's internal address and the host's credential (the nginx block reads the same secret) |

Environment the client reads (formats in operations.md › Keys and credentials):

| Variable | Value |
|---|---|
| `CLOUDDRIVE_SERVER_URL` | the service's internal address, e.g. `http://clouddrive-server.<namespace>.svc.cluster.local:8080` |
| `CLOUDDRIVE_SERVER_API_KEY` | the host's credential (43 characters base64url); the host's nginx reads the same variable |
| `CLOUDDRIVE_CONTEXT_KEY_ID` | the `kid`, `[A-Za-z0-9._-]{1,64}` |
| `CLOUDDRIVE_CONTEXT_PRIVATE_KEY` | the Ed25519 seed: raw 32 bytes in standard base64; the service holds the matching public key, raw 32 bytes in standard base64 (`CLOUDDRIVE_CONTEXT_PUBLIC_KEYS`) |

The `hostId` (e.g. `example`: the `iss` of every context and the `<hostId>` of the service's lists), `deliveryMode` and
`accelInternalPrefix` are settings of the host (`CloudDrive.settings`), never environment variables.

| Mode | Download | Upload |
|---|---|---|
| `stream` | the host checks the rights, calls E3, then calls E4 itself with credential + token, copying `Range`, `If-Range`, `If-None-Match`, `If-Modified-Since`, and streams the answer to the browser (status 200/206/304/416 and the headers of 1.5 unchanged, the body in chunks, never buffered whole) | the host's upload routes take the browser's bytes and stream them to F3/F4 with credential + `X-Drive-Token` (F1/F2 hand the upload token to the host, not to the browser) |
| `x-accel` | the host checks the rights, calls E3 and answers `X-Accel-Redirect: <accelInternalPrefix>/deliveries?token=<delivery token>` with an empty body and **no** `Cache-Control`, `Referrer-Policy` or `Set-Cookie` of its own; the host's nginx proxies the internal location to the service, adds the credential and passes the range headers. Every range request comes to the host again and gets a fresh token. A refusal before E3 is the host's own answer: `private, no-store`, `no-referrer` | as `stream` (nginx does not proxy uploads; PHP streams them) |

The nginx block a host adds for `x-accel` (credential from the host's secret through an env-substituted include, never
from the request):

```nginx
# http {} level, once: the original URL ($request_uri: the host's content URL, never the delivery token) and the
# internal location ($uri, without $args)
log_format drive_redacted '$remote_addr "$request_method $request_uri" internal=$uri $status $body_bytes_sent $request_time';

# internal: only X-Accel-Redirect reaches it, a browser request to /internal/drive/ answers 404
location /internal/drive/ {
    internal;
    proxy_pass http://clouddrive-server.<namespace>.svc.cluster.local:8080/drive-content/;
    proxy_http_version 1.1;
    proxy_set_header Connection "";
    proxy_set_header Host clouddrive-server;
    proxy_set_header Authorization "Bearer ${CLOUDDRIVE_SERVER_API_KEY}";
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    # the call class the host's PHP named in its X-Accel-Redirect answer (`preview` for a picture of a folder page,
    # 4.6 › Preview lane); empty = not sent (interactive). Also keeps a browser from naming a class of its own.
    # Copied in the rewrite phase: inside proxy_set_header $upstream_http_* already names the NEW upstream (empty),
    # so the one-line form `proxy_set_header X-Drive-Call-Class $upstream_http_x_drive_call_class;` sends nothing.
    # From 3.15.0 the lane also comes from the delivery path (/deliveries/preview), so this is only the fallback.
    set $drive_call_class $upstream_http_x_drive_call_class;
    proxy_set_header X-Drive-Call-Class $drive_call_class;
    # the browser's conditional and range headers pass unchanged (nginx forwards request headers by default);
    # cookies and the browser's own Authorization never reach the service
    proxy_set_header Cookie "";
    proxy_pass_request_body off;
    proxy_set_header Content-Length "";
    proxy_buffering off;
    proxy_request_buffering off;
    proxy_read_timeout 900s;
    proxy_intercept_errors off;
    # Cache-Control, Referrer-Policy, X-Content-Type-Options, ETag, Content-* and Content-Range come from the
    # service (1.5); the host's answer carries none of them, so nothing is added or hidden here
    access_log /dev/stdout drive_redacted;
    # an upstream error line would quote the upstream URL with ?token=
    error_log /dev/stderr crit;
}
```

The `X-Accel-Redirect` value keeps the query (`?token=…`) and the path after `/drive-content` (`/deliveries` or, for a
read of the preview lane from 3.15.0, `/deliveries/preview`); nginx passes both to `proxy_pass`, so the service's
nginx takes the lane from the path without any header. The service is reached only
inside the cluster (no ingress rule for `/drive-content`), so the credential header is the only way in. Behaviour of
this block in nginx 1.29: `Range` passes; the browser's `Authorization` is replaced and `Cookie` is empty at the
service; a direct request to `/internal/drive/…` answers 404; `HEAD` stays `HEAD`, a `POST` to the content URL becomes
`GET`; of the host's answer only `Set-Cookie` and `Cache-Control` come through (hence the rules of 1.5). nginx resolves
the host name in `proxy_pass` at start: the service's Kubernetes Service must exist before the host's nginx starts.

### 1.8 Multi-tenant mode

A deployment may serve several host deployments ("tenants", operations.md › Tenants). For a host nothing changes in
the calls; what it can observe:

| Item | Rule |
|---|---|
| Tenant | the tenant is the one of the credential: every credential belongs to exactly one tenant, and the call sees only that tenant's database and bucket. An id of another tenant is unknown (404), never a 403 |
| Credentials | from the tenant file (hashes per host and kind); the environment's `CLOUDDRIVE_SERVER_API_KEYS` is not read. A tenant that is disabled or whose entry is invalid answers 401 like an unknown credential |
| 429 `REQUEST_RATE_EXCEEDED` | the tenant's request budget of this pod for the call's class is used up; `X-Drive-Refusal: rate` and `Retry-After` = the seconds until the next minute. A retry within the minute is refused again: wait the `Retry-After`. Three budgets, counted apart: `interactive` (`requestsPerMinute`), `background` (calls with `X-Drive-Call-Class: background`, `backgroundRequestsPerMinute`) and `preview` (a delivery read with `X-Drive-Call-Class: preview` and its E3 sent as `preview`, `previewRequestsPerMinute`): previews and background calls never use up the interactive budget. Each admitted request counts once; a refused request (rate, no free slot) is not counted |
| 503 `TENANT_UNAVAILABLE` | the tenant exists but cannot be served now: its breaker is open (its database or bucket fails), or its secrets and its entry do not match yet. With `Retry-After: 10`. No data and no detail; retry later |
| 429 `TOO_MANY_REQUESTS` | the gateway refused the call before its body was read: no free slot in the tenant's web share (`shares.web.burst`); `X-Drive-Refusal: slots`, `Retry-After: 1`. Body `{"error", "reasonCode"}`. 503 `GATEWAY_UNAVAILABLE` when the gateway's slot file cannot be read |
| Tokens | delivery, upload and working-copy tokens carry the claim `tn` (the tenant) and are signed with a key of that tenant; a token is valid only with a credential of the same tenant and host. A token of another tenant, or one whose `tn` was changed, is refused like a forged one (403 `TOKEN_INVALID`) |
| Scans | every scan runs in an ingest job. K11, F5 and F7 commit the job first and wait for it up to `scanWaitSeconds`, at most 10 s (0 or none: at once), polling the blob; the wait holds the call's gateway slot, so it counts against the tenant's web share. The answer is the state reached (`PENDING`, or `SCAN_FAILED` while a failed scan is queued again; one waiting job per blob, every dispatch clears the blob's handled mark; only a job lost on the way is queued again by the maintenance); read the blob with K10 or the file with D1 later. The call's result is stored in the same commit as its work, before the wait: a retry after a wait that failed or was cut off replays it (never a second write). D3 queues the rescan and answers the blob's state now (never a `PENDING` it does not have) with `isQueued: true`; read the version with D5 for the outcome |
| Scan verdicts | outcome only: `stateReasonCode` (`SCAN_INFECTED`, `SCAN_FAILED`, `SCAN_TOO_LARGE`, …) and a generic text. The signature name and the scanner's reply are never in an answer, an event or a status (L1 shows no scanner detail to a tenant) |
| Office renditions, text merges | each conversion and each merge runs in a sandbox of its own, without network and without anything of another tenant, with its own scratch, time, memory and output limits; a document's macros never run and its links are never loaded. Where the deployment cannot run that sandbox they are off, answered as with renditions switched off (L2 `officeRenditionsEnabled: false`, no rendition is offered, a requested one answers `FAILED`); a text conflict of a working copy is kept as a conflict (`NOT_MERGEABLE`); L1 `converterSandboxProblem` names the reason. A tenant's settings can switch renditions off, never on |
| Metrics | L4 with a tenant's credential: the gauges of its own database, without a tenant label |

## 2. Routes

Prefix of the JSON API: `/api/drive`. Prefix of the byte routes: `/drive-content` (internal like the JSON API, no
ingress; reached with the host's credential). Mode: U = USER, S = SYSTEM, U/S = both. Op = operation key required.
Rights: R / W / M = READ / WRITE / MANAGE on the space (USER only).

Errors common to every JSON route: 401 (credential, context), 403 `READ_ONLY_CREDENTIAL` on a mutating route, 409
`OPERATION_KEY_MISMATCH` / `OPERATION_IN_PROGRESS` (4.2), 503 when the database is unreachable, 503
`DATABASE_CONTENTION` with `Retry-After: 1` when a write met writes at the same moment (a deadlock or serialization
conflict; the service already tried it three times, nothing was saved, the operation key is free: send the same call
again). Writes into one folder at the same moment (new files, copies, new folders by path) wait for each other and
all succeed. The error body is the
DDD exception body: `{"error": "<sentence>"}` plus the public fields of the exception (`reasonCode`, `missingSegment`,
`deepestFolder`, `epoch`, …). A 404 with `reasonCode` `CONTENT_OBJECT_MISSING` or `CONTENT_TOO_LARGE` (D4, F7, K15) is
not "unknown or not readable": the file is listed and readable, its content cannot be read or copied now. Every answer carries `X-App-Release` (the image's release, `dev` without one). An unknown route on any path of the service (`/api/drive/`, `/drive-content/`, the probes or anything else) answers
404, a known route with another method 405 with `Allow`; both as JSON `{"error": "<sentence>"}`, never an HTML page.

### A. Contexts (1)

| # | Route | Mode | Request → Response | Op | Errors, notes |
|---|---|---|---|---|---|
| A1 | `POST /contexts` | U/S | `DriveCallContextRegisterRequestDto` → `DriveCallContextRegisterResponseDto` | no (idempotent by hash) | 400 invalid JWS; 401 signature |

### B. Spaces (4)

| # | Route | Mode | Request → Response | Op | Errors, notes |
|---|---|---|---|---|---|
| B1 | `GET /spaces/list` | U/S | — → `DriveSpacesGetResponseDto` | – | at most 500; items carry the service's default `displayName` / `groupLabel` / `displayGroup`, the client replaces them (host hooks) and sorts |
| B2 | `GET /spaces/{driveSpaceId}` | U/S | `DriveSpaceGetRequestDto` → `DriveSpaceGetResponseDto` | – | 404 not readable |
| B3 | `POST /spaces/{driveSpaceId}/settings` | U/S, M | `DriveSpaceSettingsRequestDto` → `DriveSpaceGetResponseDto` | yes | 403 no MANAGE; 400 out of range |
| B4 | `POST /spaces/query` | U/S | `DriveSpacesQueryRequestDto` → `DriveSpacesGetResponseDto` | – | readable spaces by `driveSpaceIds` (≤ 5000), `spaceKeys` or `spaceKind` (`scopeKeys`: 400, SYSTEM only), with usage |

### C. Nodes, lists, search (20)

| # | Route | Mode | Request → Response | Op | Errors, notes |
|---|---|---|---|---|---|
| C1 | `GET /spaces/{driveSpaceId}/children` | U/S, R | `DriveListChildrenGetRequestDto` → `DriveNodesGetResponseDto` | – | 404; 400 bad date, order or family; `createdByMe` reads the context's principal; `recursive` lists every matching node below `folderNodeId` (its subtree, the folder itself not listed; as C18 and C19), without `folderNodeId` the whole space; the list filters and orders of 4.8; system nodes: `includeSystem` true or false as asked, not given only for a caller with MANAGE (also C2, C18, C19, E5) |
| C2 | `GET /spaces/{driveSpaceId}/folders` | U/S, R | `DriveFoldersGetRequestDto` → `DriveFoldersGetResponseDto` | – | 404; ≤ 5000 + `isTruncated` |
| C3 | `GET /spaces/{driveSpaceId}/search` | U/S, R | `DriveListSearchGetRequestDto` → `DriveNodesGetResponseDto` | – | 404; 400; the filters and orders of 4.8 (`kinds` replaces `families` when both are sent; the kind `TEXT` takes the families TEXT and CODE, every file read as text); `includeSystem` as C1 (4.13); `inContent` (4.16): from 3.16.0 the content search applies the creation window (`createdFrom`, `createdTo`), the creator (`uploadedBy`, `createdByMe`), `origin` and the change window of `updatedFrom` / `updatedTo` too (before, it ignored them although `supportedSearchFilters` named the creation window); the answer names `createdFrom`, `createdTo`, `uploadedBy`, `createdByMe`, `origin` in `supportedSearchFilters` |
| C4 | `GET /search` | U/S | `DriveListCrossSpaceSearchGetRequestDto` → `DriveCrossSpaceSearchGetResponseDto` | – | 400; ≤ 500 spaces (`isCut`); `includeSystem` per space: true every space, false none, not given the spaces the caller manages (4.13); `origin` as on C1 (files only); from 3.16.0 `createdFrom`, `createdTo` (days `Y-m-d`, whole days in `timeZone`; another form: 400), `uploadedBy` (a principal key) and `createdByMe` as on C1 (4.8), declared by the service's own request DTO (no client release needed), applied by name and by content and named in `supportedSearchFilters`; `inContent` (4.16); the type filter as `families` (`family` adds one; from 3.15.0 and a client that declares `DriveSearchRequest::$families`, applied with `kinds` like on C3) or `kinds`: `families` is the name of the docs and the screens, an unknown family answers 400 naming it |
| C5 | `GET /spaces/{driveSpaceId}/trash` | U/S, R | `DriveTrashGetRequestDto` → `DriveNodesGetResponseDto` | – | 404 |
| C6 | `GET /spaces/{driveSpaceId}/resolve` | U/S, R | `DriveLocationResolveRequestDto` → `DriveLocationResolveResponseDto` | – | 404 `DriveLocationNotFoundException` (`missingSegment`, `path`, `deepestFolder`); a mount path is resolved to a space by the client first; `adminLink` filled by the client |
| C7 | `GET /nodes/{driveNodeId}` | U/S, R | `DriveNodeGetRequestDto` → `DriveNodeGetResponseDto` | – | 404; `copyOrigin` is the version snapshot, the client completes it; `aiDescription` the picture's machine caption (4.17, from 3.17.0) |
| C8 | `POST /spaces/{driveSpaceId}/folders` | U/S, W | `DriveFolderCreateRequestDto` → `DriveNodeGetResponseDto` | yes | 404 parent; 400 name taken/invalid, `NAME_UNSAFE_CHARACTERS` (4.14); 403; 409 `FOLDER_TRASHED` / `NODE_LOCKED_BY_TRANSFER` (parent) |
| C9 | `POST /spaces/{driveSpaceId}/folderPaths` | U/S, W | `DriveFolderPathRequestDto` → `DriveNodeGetResponseDto` | yes | find or create a folder path; 400 depth > 64; 409 `NODE_LOCKED_BY_TRANSFER` when a folder to create into is held |
| C10 | `POST /nodes/{driveNodeId}/move` | U/S, W | `DriveNodeMoveRequestDto` → `DriveNodeGetResponseDto` | yes | 404; 400 (`NAME_UNSAFE_CHARACTERS` for a changed name, 4.14); 409 `FOLDER_TRASHED` (target folder in the trash), `NODE_LOCKED_BY_TRANSFER` (node or target folder held) |
| C11 | `POST /nodes/{driveNodeId}/metadata` | U/S, W | `DriveNodeMetadataRequestDto` → `DriveNodeGetResponseDto` | yes | 404 |
| C12 | `POST /nodes/{driveNodeId}/trash` | U/S, W | `DriveNodeGetRequestDto` → `DriveNodeGetResponseDto` | yes | 404; 400 root; 409 `NODE_LOCKED_BY_TRANSFER` |
| C13 | `POST /nodes/{driveNodeId}/restore` | U/S, W | `DriveNodeGetRequestDto` → `DriveNodeGetResponseDto` | yes | 404; 400 name taken; content without a scan record is scanned where the restored node lies (4.13 "Restore") |
| C14 | `GET /nodes/{driveNodeId}/events` | U/S, R | `DriveNodeEventsGetRequestDto` → `DriveChangeEventsGetResponseDto` | – | `actorName` / `onBehalfOfName` empty, the client fills them |
| C15 | `POST /nodes/{driveNodeId}/hostEvents` | U/S, R | `DriveHostEventRequestDto` → `DriveHostEventResponseDto` | yes | 400 type is a drive type (`DRIVE_EVENT_TYPES`) |
| C16 | `POST /cards` | U/S | `DriveFileCardsRequestDto` → `DriveFileCardsResponseDto` | – | ≤ 100 references; `inlineUrl`, `downloadUrl`, `thumbnailUrl`, `adminLink` empty: the client mints host URLs; each card names its folder (`parentNodeId`) and a picture's AI mark (`aiImageKind`); a readable released picture, PDF or Office document carries its previews like a list item (`previewState`, `previewKinds`, `previewVersionId`, `previewPlaceholder`, `previewWidth`, `previewHeight`), a text file its `previewExcerpt` (4.15) |
| C17 | `GET /nodes/{folderNodeId}/freeName` | U/S, R | `DriveFreeNameGetRequestDto` → `DriveFreeNameResponseDto` | – | a free name in a folder; 400 `NAME_UNSAFE_CHARACTERS` (4.14) |
| C18 | `GET /spaces/{driveSpaceId}/uploaders` | U/S, R | `DriveUploadersGetRequestDto` → `DriveUploadersGetResponseDto` | – | who created the live nodes of the space, of a folder's children (`folderNodeId`) or of its subtree (`recursive`): `principalKey`, `nodeCount`, `fileCount`, most nodes first, ≤ 500 + `isTruncated`; `name` null (the client fills it and sorts by it); 404 folder |
| C19 | `GET /spaces/{driveSpaceId}/familyCounts` | U/S, R | `DriveListChildrenGetRequestDto` → `DriveFamilyCountsGetResponseDto` | – | the numbers of a type filter: per family of `DriveFileFamily::FAMILIES` (that order, 0 included) how many files the list of C1's parameters (with `recursive` and `folderNodeId`: the folder's subtree) holds under every filter except `family` / `families` (order, cursor, limit ignored), plus `fileCount` (their sum) and `folderCount`; one aggregate query with the conditions of the families filter, so a count is exactly the list with that family alone; 404 space or folder; 400 bad date |
| C20 | `GET /trash` | U/S | `DriveTrashOverviewGetRequestDto` → `DriveTrashOverviewGetResponseDto` | – | the trash over every readable space (or those of `spaceIds`, comma-separated; never an external space, ≤ 500): files and folders trashed on their own (C5) and older versions of live files (D8), most recently trashed first (`trashedAt`, then kind, id), keyset pages (`limit` ≤ 1000, `nextCursor` = `k:` cursor of the last entry, only when a next entry exists; 400 `INVALID_CURSOR`); more than 500 readable spaces: `isCut` (the first 500 by id); `driveSpaceId` narrows the entries, `areas` stay every space asked about with `entryCount` (the whole trash), `canRestore` (WRITE), `canEmpty` (EMPTY_TRASH: MANAGE, or WRITE with `canEmptyTrash`, 4.12), `trashRetentionDays`; each entry with `originPath` / `isOriginFolderGone`, `trashedByPrincipalKey` (the client fills names), `canPurge` as `canEmpty`, and for a trashed file `origin` / `currentVersionOrigin` (4.11; null for folders and versions); 400 bad `spaceIds`; a partner (SHARED) gets only its spaces |

### D. Versions (9)

| # | Route | Mode | Request → Response | Op | Errors, notes |
|---|---|---|---|---|---|
| D1 | `GET /nodes/{driveNodeId}/versions` | U/S, R | `DriveNodeGetRequestDto` → `DriveFileVersionsGetResponseDto` | – | ≤ 500; names filled by the client; versions in the trash on their own (D6) left out; per version `isTrashable` and `trashRefusalCode` (`VERSION_IS_CURRENT`, `VERSION_IS_LATEST`, `VERSION_IS_PENDING`, no write right, locked by a transfer; null when D6 would accept it) |
| D2 | `POST /nodes/{driveNodeId}/versions/{driveFileVersionId}/restore` | U/S, W | `DriveVersionRestoreRequestDto` → `DriveNodeGetResponseDto` | yes | 404; 400 not restorable (blocked, pending); 400 `VERSION_TRASHED` (in the trash on its own: D7 first) |
| D3 | `POST /versions/{driveFileVersionId}/rescan` | U/S, W | `DriveVersionRescanRequestDto` → `DriveVersionRescanResponseDto` | yes | |
| D4 | `GET /nodes/{driveNodeId}/bytes` | U/S, R | `DriveNodeBytesGetRequestDto` → `application/octet-stream` | – | released current or named version, at most `maxBytes`; 404 not released; 404 `CONTENT_TOO_LARGE` (larger than `maxBytes`, nothing read); 404 `CONTENT_OBJECT_MISSING` (the released blob has no object in the store: a restore or an object import that has not reached it); records READ_BY_AGENT when `recordsAgentRead`, never under a READ_ONLY credential (it writes nothing) |
| D5 | `POST /versions/query` | U/S, R | `DriveVersionsQueryRequestDto` → `DriveFileVersionStatesResponseDto` | – | versions by id (≤ 500) across nodes and spaces, each with `driveNodeId`, `blobState`, `blobStateReasonCode`, `blobCreatedAt`; versions of spaces the caller cannot read are left out; optional `driveSpaceId` narrows; `scanVerdictOrigin`: which verdict released the blob, `OWN_SCAN` (our scan), `PROVIDER` (the provider's check of a copy from a connected drive, `blobStateReasonCode` `PROVIDER_SCANNED`), null otherwise (4.18); a claim still waiting for its ingest is never answered as a reason code |
| D6 | `POST /nodes/{driveNodeId}/versions/{driveFileVersionId}/trash` | U/S, W | `DriveVersionRestoreRequestDto` → `DriveFileVersionsGetResponseDto` | yes | an older version into the trash on its own (the file's history without it is the answer); 400 `VERSION_IS_CURRENT` / `VERSION_IS_LATEST` / `VERSION_IS_PENDING` (newer than the shown version, still to be released); 409 `NODE_LOCKED_BY_TRANSFER`; compare and set (a version that became current, newest or pending meanwhile is refused with that reason); a trashed version never becomes the shown one on release; a trashed version again changes nothing; VERSION_TRASHED |
| D7 | `POST /nodes/{driveNodeId}/versions/{driveFileVersionId}/trash/restore` | U/S, W | `DriveVersionRestoreRequestDto` → `DriveFileVersionsGetResponseDto` | yes | back into the history under its number, never as the current version (D2 makes it current afterwards); VERSION_RESTORED; a blob without a scan record is scanned where the file lies (4.13 "Restore") |
| D8 | `GET /spaces/{driveSpaceId}/trash/versions` | U/S, R | `DriveTrashGetRequestDto` → `DriveTrashedVersionsGetResponseDto` | – | versions of live files in the trash on their own, most recently trashed first: file name and path, version number and date, `trashedByPrincipalKey`, `purgeAfter` (trash retention of the space); offset pages, `nextCursor` only when a next entry exists |
| D9 | `POST /spaces/{driveSpaceId}/versions/purge` | U/S, M or W + `canEmptyTrash` (4.12) | `DriveVersionsBulkRequestDto` → `DriveNodesBulkResponseDto` | yes | ≤ 200 trashed versions for good (`versionCount`; `skipped` carries version ids: NOT_FOUND, NOT_TRASHED); the space's unreferenced blobs are swept at once (quota free); VERSION_PURGED each |

A version in the trash on its own (D6) stays out of D1, E1–E3 answer 404 for it and D2 400 `VERSION_TRASHED`, until D7
puts it back; its file stays live. It counts in the space's quota as trash (`trashedBytes`) until it is purged: by D9, by G5 (after the
trashed nodes), or by `app:drive:maintain` after the space's `trashRetentionDays`. The version retention
(`keptVersions`, `versionRetentionDays`) never purges a trashed version; it leaves it to the trash. A version restored
from the trash meanwhile is never purged (the purge deletes only while `trashedAt` is still set). Events
`VERSION_TRASHED`, `VERSION_RESTORED`, `VERSION_PURGED` (3.3). L2 `versionTrashEnabled` tells a client that D6–D9
exist.

### E. Content (7)

| # | Route | Mode | Request → Response | Op | Errors, notes |
|---|---|---|---|---|---|
| E1 | `GET /nodes/{driveNodeId}/content` | U/S, R | `DriveContentGetRequestDto` → `DriveContentGrantResponseDto` | – | 404 not released / no rendition (the message names the outcome of the version read, for a file never released of its newest version: blocked by the malware scan, refused by the type rules, a scan that could not run and runs again, content not available, or waiting for its scan; never the scanner's words); 404 a `versionId` in the trash on its own (also E2, E3); 400 purpose; `grant.url` empty (the client mints the host URL) |
| E2 | `GET /nodes/{driveNodeId}/rendition` | U/S, R | `DriveRenditionGetRequestDto` → `DriveRenditionResponseDto` | – | 400 not an Office file; `grant.url` empty |
| E3 | `POST /deliveries` | U/S, R | `DriveContentDeliveryRequestDto` → `DriveContentDeliveryResponseDto` | – | the host's fetch: same checks as E1 under the current context; answers the internal path `/drive-content/deliveries?token=…` (60 s, bound to the calling host), which the host streams or hands to its nginx (1.7); 403 / 404 as E1. With `derivative` (THUMBNAIL, TILE, PREVIEW) and `cacheUntil`: a preview of the file instead of its content (4.15), 404 while it is not READY or for a file in the trash, 400 another kind |
| E4 | `GET`/`HEAD /drive-content/deliveries?token=`; `/drive-content/deliveries/preview?token=` for a token of the preview lane (from 3.15.0, 4.6 › Preview lane; another token there: 403 `TOKEN_INVALID`) | credential + token | — → bytes | – | 401 without the credential (also with a valid token); 403 `TOKEN_INVALID` (forged, other host), 403 `TOKEN_EXPIRED`; 404; 206 / 416 / 304; under a READ_ONLY credential nothing is written (no sanitised SVG stored; it is sanitised for the answer only). A preview (E3 with `derivative`): `image/webp`, `Cache-Control: private, max-age=<until cacheUntil>, immutable`, ETag, no access event; checked again on every fetch (404 once the file is trashed or purged) |
| E5 | `POST /spaces/{driveSpaceId}/archives` | U/S, R (READ_ONLY credential 403) | `DriveArchiveCreateRequestDto` → `DriveArchiveResponseDto` | – | ZIP of files and folders (4.9): `driveNodeIds` (≤ `archives.maxSelection`, 500), `fileName`, `includeSystem` (as C1); folders with their subtree, a node inside a selected folder once; files without released content left out (`skippedItems`); answers `driveArchiveId`, `fileName`, `fileCount`, `folderCount`, `totalBytes`, `expiresAt`, `skippedItems` (`path`, `reasonCode`, `reason`); 400 `ARCHIVE_LIMIT_EXCEEDED` (files, bytes or selection above `archives`), 400 `ARCHIVE_EMPTY` (nothing downloadable), 404 space |
| E6 | `POST /archives/{driveArchiveId}/deliveries` | U/S (READ_ONLY credential 403) | `DriveArchiveRequestDto` → `DriveContentDeliveryResponseDto` | – | the host's fetch: the internal path `/drive-content/archives?token=…` (60 s, bound to the calling host); only the principal and host that prepared the archive, before its `expiresAt` (404 otherwise) |
| E7 | `GET`/`HEAD /drive-content/archives?token=` | credential + token | — → `application/zip` | – | the ZIP streamed from the store, entry by entry (no local copy): stored, exact `Content-Length`, Zip64, UTF-8 names, `Content-Disposition: attachment`; a file no longer released is moved to the list of what is left out; 401 without the credential; 403 `TOKEN_INVALID` / `TOKEN_EXPIRED`; 404 archive expired; no ranges |

### F. Upload (8)

| # | Route | Mode | Request → Response | Op | Errors, notes |
|---|---|---|---|---|---|
| F1 | `POST /spaces/{driveSpaceId}/uploads` | U/S, W | `DriveUploadReserveRequestDto` → `DriveUploadReservationResponseDto` | yes | 400 quota, type policy, size; 403; `idempotencyKey`; the reservation carries `uploadUrl` (single PUT) or `partUploadUrlPrefix` with the upload token, for the host (it streams the browser's bytes there), never for the browser |
| F2 | `POST /uploads/{driveBlobId}/parts` | U/S, W | `DriveUploadPartsRequestDto` → `DriveUploadReservationResponseDto` | – | 404; resume state with a fresh upload token; a blob of an EXTERNAL space answers 400 `EXTERNAL_SPACE_BLOB` (SYSTEM uses K17) |
| F3 | `PUT /drive-content/uploads/content` (`X-Drive-Token`) | credential + token (READ_ONLY 403) | bytes → `DriveUploadBytesResponseDto` | – (a second PUT replaces) | 400 no `Content-Length`, MD5 mismatch; 403 token; 409 `UPLOAD_COMPLETED`: the upload was completed or given up while the bytes arrived, they were discarded. Every PUT writes an object of its own (`<space>/uploads/<blob>-<random>`) and only then points the blob at it, while the blob is still UPLOADING; every completion holds the blob row, so bytes that land after it never become the content. A PUT on a blob reserved for parts drops the multipart upload (as I16) |
| F4 | `PUT /drive-content/uploads/parts/{partNumber}` (`X-Drive-Token`) | credential + token (READ_ONLY 403) | bytes → `DriveUploadBytesResponseDto` | – | as F3; answers `etag`. `DriveUploadPartBytesRequestDto` carries `#[RawRequestBody]`: the body is never read as JSON, whatever `Content-Type` arrives |
| F5 | `POST /uploads/{driveBlobId}/complete` | U/S, W | `DriveUploadCompleteRequestDto` → `DriveNodeGetResponseDto` | yes | 404 folder/upload; 400 not written; 200 + `isConflict` when a newer version exists; 409 `FOLDER_TRASHED` (target folder in the trash), `NODE_LOCKED_BY_TRANSFER` (target folder or file held), `BLOB_PURGED` (the content-known blob was purged meanwhile, also a completed upload whose file was never written and that the maintenance swept after `unfinishedUploadExpiryHours` without activity: reserve again); write fields `DriveFileWriteFields` (`origin`: one of the five of 4.11, else 400, default `UPLOAD`; `isContentUntrusted`, `conversationKey`, `workingCopyKey`, `ignoresExpectedVersion`, `isBulk` → `drive_ingest_bulk`, `copiedFrom*` honoured only in SYSTEM, the import fields: `importSourceName` and `importProvider` are the host's names, checked by their form only — a letter, then letters, digits, `_`, `.`, `-`, at most 32 — since the service knows neither the host's file sources nor its connection providers); `providerMalwareScanMaxBytes` (a field beside `fileWrite`, never inside it): a copy from a connected drive whose provider checks files for malware itself, released on the provider's verdict when it fits (4.18), with `fileWrite.origin` IMPORT and `importProvider` only, else 400 `PROVIDER_SCAN_CLAIM_INVALID` |
| F6 | `GET /spaces/{driveSpaceId}/releasedBlobs/{sha256}` | U/S, R | `DriveReleasedBlobGetRequestDto` → `DriveReleasedBlobResponseDto` | – | 404 |
| F7 | `POST /spaces/{driveSpaceId}/copies` | U/S, R on the source, W on the target space | `DriveFileCopyRequestDto` → `DriveNodeGetResponseDto` | yes | 409 as F5; server copy Drive → Drive in one call: source version (default the current released one), target folder (id or path, created when missing), name, CAS `expectedLatestVersionId`, `DriveFileWriteFields` (`copiedFrom*` always set by the service from the source; `origin` default `COPY`), `scanWaitSeconds`; quota reserved in the target; 404 source not readable; 404 `CONTENT_OBJECT_MISSING` (the source's blob has no object in the store; nothing reserved or written; a released blob of the target with the same SHA-256 is reused without reading the store); 400 quota, type policy, size; 200 + `isConflict` on a lost CAS |
| F8 | `DELETE /uploads/{driveBlobId}` | U/S, W | — → `DriveUploadCancelResponseDto` | yes | an UPLOADING blob becomes FAILED, its multipart upload is aborted, its reserved bytes are given back at once; 400 `UPLOAD_NOT_CANCELLABLE` in any other state; repeatable |

### G. Bulk (6)

| # | Route | Mode | Request → Response | Op | Errors, notes |
|---|---|---|---|---|---|
| G1 | `POST /spaces/{driveSpaceId}/nodes/move` | U/S, W | `DriveNodesBulkRequestDto` → `DriveNodesBulkResponseDto` | yes | ≤ 200; skips with `reasonCode` and `reason` (`skipped[]`; codes below the table) |
| G2 | `POST /spaces/{driveSpaceId}/nodes/trash` | U/S, W | same | yes | |
| G3 | `POST /spaces/{driveSpaceId}/nodes/restore` | U/S, W | same | yes | |
| G4 | `POST /spaces/{driveSpaceId}/nodes/purge` | U/S, M or W + `canEmptyTrash` (4.12) | same | yes | trashed nodes only; a trashed folder that holds a live node (moved in after the trash) or a node held by a transfer is skipped with its reason |
| G5 | `POST /spaces/{driveSpaceId}/trash/empty` | U/S, M or W + `canEmptyTrash` (4.12) | `DriveSpaceGetRequestDto` → `DriveNodesBulkResponseDto` | yes | ≤ 200 per call (nodes, then trashed versions: `versionCount`), `hasMore`; skips as G4 |
| G6 | `POST /spaces/{driveSpaceId}/nodes/copy` | U/S, R on the source, W on the target | `DriveNodesCopyRequestDto` → `DriveNodesCopyResponseDto` | yes | ≤ 500 nodes, ≤ 5000 with their subtrees (400 before anything is written); into `targetFolderNodeId` (default the root) of `targetDriveSpaceId` (default the same space); folders with their live subtree (empty folders too), links not; only files whose current content is RELEASED, the rest left out with `reasonCode` (`NOT_FOUND`, `TRASHED`, `NOT_RELEASED`, `BLOCKED`, `CONTENT_MISSING`, `INTO_ITSELF`, `QUOTA_EXCEEDED`, `TOO_LARGE`, `TYPE_POLICY`, `INVALID`); `result.items` one per node asked for (`isCopied`, the copy's `driveNodeId` and `name`, `isPending` while a copy in another space waits for its scan), `result.skippedInside` (inside copied folders, with `path`), counts and `skipped` as G1; a name taken in the target folder becomes `copyNameTemplate` (default `%name% (copy)`, then `copyNameTemplateNumbered`, default `%name% (copy %number%)`; the extension of a file kept; the host sends them in its language); no common transaction (what was copied stays); each copied file has the origin `COPY`; content: in the same space the copy shares the source's released blob (no store copy, no scan, no quota bytes), into another space the object is copied inside the store with the target's quota reserved and scanned there (a released blob of the target with the same SHA-256 is reused); 404 target folder |

`reasonCode` of a bulk skip (G1–G6, K7, transfers and their preview; G6 also in `items` and `skippedInside`):

| Code | Where | Meaning |
|---|---|---|
| `NOT_FOUND` | all | not in this space, or not readable |
| `TRASHED` | G1, G2, G6 | in the trash (move, trash again, copy) |
| `NOT_TRASHED` | G3, G4 | restore or purge of a live node |
| `TRASHED_WITH_FOLDER` | G3, G4 | went to the trash with its folder: restore or purge the folder |
| `INTO_ITSELF` | G1, G6 | a folder into itself or one of its own folders |
| `NAME_TAKEN` | G1, transfer preview | the name exists in the target folder |
| `ROOT_FOLDER` | G1, G2, G4, K7 | the root folder of a space |
| `LOCKED` | G1–G5, K7 | held by a transfer between spaces until it is finalized |
| `HOLDS_LIVE_NODE` | G4, G5, K7 | a trashed folder that still holds a live node |
| `NOT_RELEASED` | G6, transfers | upload or malware scan still running |
| `BLOCKED` | G6, transfers | the scan found malware, or the type rules refused it |
| `CONTENT_MISSING` | G6, transfers | content failed, being purged, or its object missing |
| `QUOTA_EXCEEDED` | G6, transfers | no room in the target space |
| `TOO_LARGE` | G6, transfers | larger than the target space takes |
| `TYPE_POLICY` | G6, transfers | the target's type rules refuse its name or type |
| `TOO_MANY` | transfers | more files than one transfer takes |
| `NAME_UNSAFE_CHARACTERS` | G6 | a new name (a copy's, inside a copied folder too) holds a control, text-direction or invisible character (4.14) |
| `INVALID` | all | any other refusal (invalid name, target no folder, a write that failed) |

### H. Transfer in two steps (4)

| # | Route | Mode | Request → Response | Op | Errors, notes |
|---|---|---|---|---|---|
| H1 | `POST /spaces/{driveSpaceId}/nodes/transfer/preview` | U/S, W both | `DriveNodesTransferRequestDto` → `DriveSpaceTransferPreviewResponseDto` | – | `lostLinks` empty: the host adds them from its own link tables |
| H2 | `POST /spaces/{driveSpaceId}/nodes/transfer` | U/S, W both | `DriveNodesTransferRequestDto` → `DriveSpaceTransferResponseDto` | yes | step 1: target written, source untouched and locked; synchronous: `state PREPARED` with the id mapping; `asyncTransfer`: `state QUEUED`, later `TRANSFER_PREPARED` in the feed; ≤ 200 nodes, ≤ 2000 files |
| H3 | `GET /transfers/{driveTransferId}` | U/S | `DriveTransferGetRequestDto` → `DriveSpaceTransferResponseDto` | – | 404 |
| H4 | `POST /transfers/{driveTransferId}/finalize` | U/S | `DriveTransferGetRequestDto` → `DriveSpaceTransferResponseDto` | yes | step 2: purges the moved source nodes at once (no trash); repeatable; 409 `TRANSFER_NOT_PREPARED` |

### I. Working copies (19)

JSON routes U/S (a sandbox store runs as the operator or as SYSTEM); W on the space. Byte routes I16–I19: the host's
credential + the working-copy token, no context (1.2, 1.5). The runner sends the token; its transfer proxy forwards
only to the service's `/drive-content/workingCopies/*` and sets `Authorization` with the credential of the host the
runner works for. A blob of another space answers 403 `TOKEN_INVALID`; I16–I18 with a READ_ONLY credential 403
`READ_ONLY_CREDENTIAL`.

| # | Route | Request → Response | Op | Notes |
|---|---|---|---|---|
| I1 | `PUT /spaces/{driveSpaceId}/workingCopies/{workingCopyKey}` | — → `DriveWorkingCopyGetResponseDto` | yes | find or create |
| I2 | `GET /spaces/{driveSpaceId}/workingCopies/{workingCopyKey}` | — → `DriveWorkingCopyGetResponseDto` (404) | – | |
| I3 | `GET /spaces/{driveSpaceId}/newestWorkingCopy` | — → `DriveWorkingCopyGetResponseDto` (404) | – | |
| I4 | `GET /spaces/{driveSpaceId}/changeSequence` | — → `DriveChangeSequenceResponseDto` | – | answers `spaceSeq` |
| I5 | `GET /workingCopies/{driveWorkingCopyId}` | — → `DriveWorkingCopyGetResponseDto` | – | |
| I6 | `GET /workingCopies/{driveWorkingCopyId}/baseMap` | — → `DriveWorkingCopyFilesResponseDto` | – | ≤ 50 000 |
| I7 | `GET /workingCopies/{driveWorkingCopyId}/entries` | `?currentOnly&path` → `DriveWorkingCopyEntriesResponseDto` | – | |
| I8 | `POST /workingCopies/{driveWorkingCopyId}/stage` | `DriveStageRequestDto` → `DriveStagedUploadsResponseDto` | yes | ≤ 1000; each upload carries a `DriveStagedBlobUpload` (I16/I17/I18 URLs, part facts, the working-copy token of its blob for `X-Drive-Token`); the operation record keeps paths and blob ids only, a replay mints fresh tokens |
| I9 | `POST /workingCopies/{driveWorkingCopyId}/discard` | `DriveDiscardRequestDto` → `DriveWorkingCopyGetResponseDto` | yes | |
| I10 | `POST /workingCopies/{driveWorkingCopyId}/commit` | `DriveCommitRequestDto` → `DriveCommitResultResponseDto` | yes | `origin` default `AGENT`, one of the five of 4.11 (400 otherwise); a repeat with the same key returns the stored result, not CAS conflicts; each entry runs in a savepoint of the request's transaction, so an entry that fails (e.g. its content never arrived) is not committed and the others are |
| I11 | `GET /workingCopies/{driveWorkingCopyId}/changes` | `?after=<spaceSeq>&limit` → `DriveWorkingCopyChangesResponseDto` | – | cursor = `spaceSeq`: `after`, `fromCursor` and `toCursor` are the space's sequence, never a change event id (an `after` beyond the space's sequence is read as the `spaceSeq` it stands for, see I13); leaves out the changes written with this working copy's own `workingCopyKey` (its runner holds them), so a writer that is not the runner (an upload, a copy, an import for the sandbox) passes no key or another one and marks the copy with I15; the file facts are the node's: `sha256` only once a version is released (a new file whose newest version waits for its scan has none yet), `versionId` and `driveBlobId` of the newest version |
| I12 | `GET /workingCopies/{driveWorkingCopyId}/ownChanges` | `?eventTypes&limit` → `DriveChangeEventsListResponseDto` | – | |
| I13 | `POST /workingCopies/{driveWorkingCopyId}/acknowledge` | `DriveAcknowledgeRequestDto` → `DriveWorkingCopyGetResponseDto` | yes | `toCursor` is a `spaceSeq`; the cursor never moves back and never past the space's sequence. A stored cursor beyond the sequence (up to 1.0.1 I11 answered event ids as `toCursor`) is repaired when the copy is read (I1, I2, I3, I5, I11, I13): it becomes the `spaceSeq` of the newest event of the space up to that id (under a READ_ONLY credential only in the answer, nothing is written) |
| I14 | `POST /workingCopies/{driveWorkingCopyId}/restoreGrants` | `DriveRestoreGrantRequestDto` → `DriveRestoreGrantResponseDto` | – | `DriveRestoreGrant` with `url` (I19 path) and `workingCopyToken` (sent as `X-Drive-Token`, bound to the blob); 404 for a blob neither staged in this copy nor the blob of a version of its space |
| I14B | `POST /workingCopies/{driveWorkingCopyId}/restoreGrants/batch` | `DriveRestoreGrantsRequestDto` (`driveBlobIds`, ≤ 1000) → `DriveRestoreGrantsResponseDto` | – | the grants of I14 for many blobs in one call (one per restorable blob, its `fileName` empty), the others in `refusedDriveBlobIds`; a sandbox claim or pull of many files costs one call instead of one per file |
| I15 | `POST /workingCopies/{driveWorkingCopyId}/pullRequest` | `?consume=true\|false` → `DrivePullRequestResponseDto` | yes | request or consume a pull; `isPullRequested` is a field of I5 |
| I16 | `PUT /drive-content/workingCopies/blobs/{driveBlobId}/content` (`X-Drive-Token`) | bytes (+ `Content-MD5`) → `DriveUploadBytesResponseDto` | – | single PUT as F3 (an object of its own per PUT, 409 `UPLOAD_COMPLETED` after the completion); on a blob reserved for parts the multipart upload is dropped and the whole object stored |
| I17 | `PUT /drive-content/workingCopies/blobs/{driveBlobId}/parts/{partNumber}` (`X-Drive-Token`) | bytes (+ `Content-MD5`) → `DriveUploadBytesResponseDto` (`etag`) | – | part PUT. I16 and I17 take `DriveStagedBlobBytesRequestDto` (`#[RawRequestBody]`): the body is the file's bytes whatever `Content-Type` arrives, never JSON |
| I18 | `POST /drive-content/workingCopies/blobs/{driveBlobId}/complete` (`X-Drive-Token`) | `DriveStagedBlobRequestDto` (body `parts` optional) → `DriveStagedBlobResponseDto` | – (repeatable: a STAGED blob answers its state) | the service lists the uploaded parts itself; a `parts` list in the body is not needed |
| I19 | `GET /drive-content/workingCopies/blobs/{driveBlobId}` (`X-Drive-Token`) | — → bytes | – | the restore read |

Errors: 404 copy, entry, blob; 400 excluded path (`workingCopyExcludedNames`), too many staged changes; 403 token or
right; I16/I17 400 `CONTENT_MD5_MISMATCH`.

### J. Change feed (1)

| # | Route | Mode | Request → Response | Op | Notes |
|---|---|---|---|---|---|
| J1 | `GET /changes` | S | `?after=<txid>:<id>&epoch&limit` (≤ 5000) → `DriveFeedGetResponseDto` (`driveChangeEvents`, `nextCursor`, `epoch`) | – | every space; only events with `txid < pg_snapshot_xmin(pg_current_snapshot())`, read on the primary; 409 `CURSOR_FROM_OTHER_EPOCH` (3.4) |

### K. System API (20)

| # | Route | Request → Response | Op | Notes |
|---|---|---|---|---|
| K1 | `PUT /system/spaces/keys/{spaceKey}` | `DriveSpaceEnsureRequestDto` → `DriveSpaceGetResponseDto` | yes | find or create; unique `spaceKey` with `ON CONFLICT`; kind, audience, title, owner, scope keys, limits |
| K2 | `GET /system/spaces/keys/{spaceKey}` | — → `DriveSpaceGetResponseDto` (404) | – | |
| K3 | `PUT /system/spaces/{driveSpaceId}/scopeKeys` | `DriveSpaceScopeKeysRequestDto` → `DriveSpaceGetResponseDto` | yes | replaces the set |
| K4 | `POST /system/spaces/{driveSpaceId}/limits` | `DriveSpaceLimitsRequestDto` → `DriveSpaceGetResponseDto` | yes | quota, largest file, audience write lock, title |
| K5 | `POST /system/spaces/query` | `DriveSpacesQueryRequestDto` → `DriveSpacesGetResponseDto` | – | over all spaces by ids, keys, `scopeKeys` (≤ 5000, trimmed; a key matches a stored key whole, no `:*` prefix, case and accents ignored as on every text column), `spaceKind`, with usage |
| K6 | `POST /system/nodes/query` | `DriveNodesSystemQueryRequestDto` → `DriveNodesGetResponseDto` | – | `expiresBefore` over all spaces, oldest first, ≤ 1000 |
| K7 | `POST /system/nodes/purge` | `DriveNodesPurgeRequestDto` → `DriveNodesBulkResponseDto` | yes | live or trashed nodes, no trash; ≤ 200; a trashed folder holding a live node and nodes held by a transfer are skipped (as G4) |
| K8 | `POST /system/spaces/{driveSpaceId}/erase` | — → `DriveSpaceEraseResponseDto` | yes | all rows and objects; writes `SPACE_ERASED` (kept after the rows are gone) |
| K9 | `POST /system/spaces/{driveSpaceId}/blobs` | `DriveUploadReserveRequestDto` → `DriveUploadReservationResponseDto` | yes | EXTERNAL space only (400 otherwise); upload token as F1 |
| K10 | `GET /system/blobs/{driveBlobId}` | — → `DriveBlobGetResponseDto` | – | state, reason code, size, hashes; a USER caller reads blob facts through D5 and the working copy (I7) |
| K11 | `POST /system/blobs/{driveBlobId}/ingest` | `DriveBlobIngestRequestDto` → `DriveBlobGetResponseDto` | yes | complete + scan + type policy of the space, waits up to `scanWaitSeconds` (multi-tenant: for its scan job, at most 10 s); `isScanned` false (an EXTERNAL space only, else 400 `NOT_EXTERNAL_SPACE`): the type policy without the malware scan, RELEASED without a scan record (`scanLimitBytes` null: never reused by SHA-256, a K15 copy is scanned in its target; the host shows a connected drive's file its provider scanned; multi-tenant: a job with `DriveIngestWithoutScanStamp`); 404 when the blob is gone, 409 `BLOB_PURGED` when the maintenance swept it as an abandoned PENDING blob while it was ingested (untouched for `unfinishedUploadExpiryHours`): reserve again (K9) |
| K12 | `GET /system/blobs/{driveBlobId}/content` | — → bytes | – | RELEASED only; Range |
| K13 | `POST /system/blobs/{driveBlobId}/deliveries` | `DriveBlobDeliveryRequestDto` → `DriveContentDeliveryResponseDto` | – | delivery token for a blob the host checked at the provider, bound to the calling host; the host streams it or hands it to its nginx (1.7) |
| K14 | `POST /system/blobs/{driveBlobId}/rendition` | `DriveBlobRenditionRequestDto` → `DriveRenditionResponseDto` | – | READY answers an internal delivery path (as K13) |
| K15 | `POST /system/blobs/{driveBlobId}/copies` | `DriveBlobCopyRequestDto` → `DriveUploadReservationResponseDto` | yes | server-side copy of a blob of an EXTERNAL space into another space, quota reserved there (404 `CONTENT_OBJECT_MISSING` when the source has no object in the store); finished by F5 under the caller's context. Not merged with F7: K15's source is reached only in SYSTEM, F7's source is checked for READ under the caller's context |
| K16 | `DELETE /system/blobs/{driveBlobId}` | — → `DriveBlobGetResponseDto` | yes | purge; 409 `BLOB_IN_USE` while a version or a working-copy entry (staged or base blob) refers to it, checked with the purge mark in one locked step; the object is deleted after the commit |
| K17 | `POST /system/blobs/{driveBlobId}/parts` | `DriveUploadPartsRequestDto` → `DriveUploadReservationResponseDto` | – | the SYSTEM counterpart of F2 for an UPLOADING blob of an EXTERNAL space: the reservation again with a fresh upload token and the parts held; 400 not EXTERNAL |
| K18 | `POST /system/spaces/{driveSpaceId}/archives` | `DriveBlobArchiveCreateRequestDto` → `DriveArchiveResponseDto` | – | a ZIP of released blobs of the space with the host's paths (`entries`: `driveBlobId`, `path`) and the host's own `skippedItems` (a connected drive's selection the host fetched and checked); same limits, paths and answer as E5; a blob not released or of another space is left out; delivered by E6 to the same SYSTEM principal |
| K19 | `GET /system/captions/candidates` | `DriveCaptionCandidatesGetRequestDto` → `DriveCaptionCandidatesGetResponseDto` | – | pictures the host may caption (4.17): live, not system, the current version a released picture with a READY TILE, no description; without `includeCaptioned` only those without a caption (with it: with their caption, for a re-run); `nodeIds` narrows (at most 500), `afterNodeId` pages by node id (`nextAfterNodeId`); `captionsEnabled` false with `captionsOffReason` and no candidate while captions are off |
| K20 | `PUT /system/nodes/{driveNodeId}/caption` | `DriveCaptionPutRequestDto` → `DriveCaptionResponseDto` | – | keeps a picture's machine caption for its blob (replacing the blob's caption), cleaned and capped, and queues the index of every file showing the blob (4.17); 404 no live picture file; 409 `CAPTION_BLOB_CHANGED` (the file shows another blob now: caption the current version), `CAPTIONS_OFF` |

### L. Status, settings, probes and metrics (4)

| # | Route | Mode | Response | Notes |
|---|---|---|---|---|
| L1 | `GET /system/status` | S | `DriveServiceStatusResponseDto` | scanner name and reachability, signature age, ingest backlog per transport, renditions enabled and routed, `converterSandboxProblem` (why renditions and merges are off although configured on: the converter sandbox cannot run), the scan limit (`scanLimitBytes`, `largestAcceptedFileBytes`, `scanLimitProblem`: why the scan does not check every file the drive accepts, clamd asked whether it takes that size; never makes the service unready), transfers PREPARED for longer than one hour, `ocrEnabled` and `ocrProblem` (OCR on but tesseract or pdftoppm missing, no sandbox in multi-tenant mode, a configured language without its data) |
| L2 | `GET /settings` | U/S | `DriveServiceSettingsResponseDto` | what a client must know: `partBytes`, `singlePartMaxBytes`, `multipartThresholdBytes`, `workingCopyExcludedNames`, `systemFolders`, Office rendition switch and source limit, the space-kind defaults, `versionTrashEnabled` (D6–D9 exist), `trashAcrossSpacesEnabled` (C20 exists), `originFilterEnabled` (list items carry origins, C1 / C3 take `origin`, 4.11), `emptyTrashGrantEnabled` (scope grants take `canEmptyTrash`, 4.12), `maxScannableFileBytes` (the largest file the malware scan checks; a version above it stays locked with `SCAN_TOO_LARGE` until the limit is raised and is scanned then by itself; null = no limit known, warn only with a value), `providerScanVerdictEnabled` and `providerScanVerdictMaxFileBytes` (F5 takes `providerMalwareScanMaxBytes`, 4.18; a client claims only then) |
| L3 | `GET /healthz`, `GET /readyz` (outside `/api/drive`) | none | 200 / 503 (JSON) | probes without a credential: alive = the process answers; ready = the database is reachable. No data in the answer |
| L4 | `GET /metrics` (outside `/api/drive`) | credential, no context | Prometheus text 0.0.4 | the monitoring's scrape (READ_ONLY suffices): `drive_up`, `drive_release_info{release}`, `drive_messenger_messages{queue_name}` (waiting messages of every queue, `drive_failed` included, 0 when empty), `drive_queue_oldest_age_seconds{queue_name}` (seconds since the oldest message ready for a consumer — not delivered, `available_at` reached — became available; same queues, 0 when none), `drive_scanner_up`, `drive_scanner_signature_age_hours` (absent without a date), `drive_scanner_problem`, `drive_transfers_stale` (PREPARED longer than `preparedTransferWarningMinutes`), `drive_renditions_problem` (not routed to a worker, or the converter sandbox cannot run), `drive_ocr_problem` (OCR on but its tools or sandbox missing) |

## 3. Data shapes

### 3.1 Entities and value objects as result types

The answers carry the client's classes (entity classes live once, in the client; the service derives one class per
persisted entity and set and binds its database repository there). What the service's answers carry:

| Class | Shape |
|---|---|
| `DriveSpace` | `ownerPrincipalKey`; `spaceKey` (unique, ≤ 191 chars), `changeSeq` (int, the space's sequence); answers to SYSTEM carry `scopeKeys` (string[]), USER never |
| `DriveSpaceScopeKey` (service table `DriveSpaceScopeKeys`) | `driveSpaceId`, `scopeKey` |
| `DriveNode` | `createdByPrincipalKey`, `trashedByPrincipalKey`; `lockedByDriveTransferId` (null unless a PREPARED transfer holds it); the picture facts of the newest version like `sizeBytes` / `contentType` / `sha256`: `imageWidth`, `imageHeight` (pixels of a released raster picture) and `aiImageKind` (`GENERATED` / `EDITED`), from its blob (4.10) |
| `DriveBlob` | `imageWidth`, `imageHeight`, `aiImageKind`: measured once by the ingest of a released picture (4.10) |
| `DriveFileVersion` | `authorPrincipalKey`, `onBehalfOfPrincipalKey`; `importAgentConnectionId` is a host id the service only stores |
| `DriveChangeEvent` | `actorPrincipalKey`; `spaceSeq` (int), `txid` (string of an `xid8`), `payload` (`DriveChangeEventPayload`, only on `TRANSFER_PREPARED` and `SPACE_ERASED`) |
| `DriveActivityEvent` | `actorPrincipalKey`, `onBehalfOfPrincipalKey` |
| `DriveWorkingCopy` | `changeCursor` holds a `spaceSeq` (never above the space's `changeSeq`); `isPullRequested`, `pullRequestedAt` |
| `DriveWorkingCopyFile` (value object) | `blobState`, `blobStateReasonCode`, `blobCreatedAt` (of the staged blob, else of `driveBlobId`) |
| `DriveStagedUpload` (I8) | `stagedBlob` of the type `DriveStagedBlobUpload` (I16/I17/I18 URLs, part facts, `workingCopyToken`) |
| `DriveRestoreGrant` (I14) | `driveBlobId`, `fileName`, size, type, hash, `url` (I19 path), `workingCopyToken`, `expiresAt` |
| `DriveSpaceKindSettings`, `DriveSystemFolderSettings` (L2) | typed sets: `kind`, `label`, `quotaBytes`, `maxFileSizeBytes`, `keptVersions`, `versionRetentionDays`, `trashRetentionDays`; `name`, `expiryDays`, `scan` |
| `DriveFileVersionState` (value object, D5) | `driveFileVersion`, `driveNodeId`, `blobState`, `blobStateReasonCode`, `blobCreatedAt` |
| `DriveFileWriteFields` (request part of F5, F7) | the caller-settable write fields plus `isBulk`; blob from the path, author from the context; `copiedFromNodeId` / `copiedFromVersionId` honoured only on F5 in SYSTEM |
| `DriveNodeListItem` | `aiImageKind`: the node's AI mark of the file's picture (null for folders and other files), so a file manager shows an AI badge without reading bytes; `origin` / `currentVersionOrigin`: the file's and its shown version's origin (4.11; null for folders and links), on C1, C3, C4, C5, C7 (`item`) and every other answer with list items |
| `DriveSpaceListItem` | `canEmptyTrash`: the caller may empty the space's trash and purge trashed entries (4.12); `canManage` implies it |
| `DriveTrashEntry` (C20) | `origin` / `currentVersionOrigin` of a trashed file (4.11) |
| `DriveNodeListItem`, `DriveChangeEventListItem`, `DriveFileVersionListItem`, `DriveFileCopyOrigin`, `DriveNodeListQuery` | principal keys (`…PrincipalKey`); every `…Name` beside them is null in the service's answer and filled by the client |
| `DriveServerFileCard` (C16) | the client's `DriveFileCard` plus `parentNodeId` (the folder the item sits in) and `aiImageKind` (the node's AI mark, 4.10); `state` of a file people cannot read comes from the blob state of its current, else newest version: `blocked` (malware scan or type rules), `pending scan` (waiting, or a scan run again); else `written by a third party` or null |
| `DriveContentGrant`, `DriveFileCard`, `DriveNodeListItem.thumbnailUrl` | `url` / `…Url` empty in the service's answer; the client mints host URLs |
| `DriveUploadReservation` | `uploadUrl`, `partUploadUrlPrefix`, `uploadUrlExpiresAt` (no presigned store request) |
| `DriveSpaceTransferResult` | `driveTransferId`, `state` (`QUEUED`, `PREPARED`, `FINALIZED`, `FAILED`); `isQueued` (= `state QUEUED`) |
| `DriveOperation` (service only) | `operationKey`, `hostId` (the context's `iss`), `requestHash`, `state` (`RUNNING`, `DONE`), `leaseExpiresAt`, `responseStatus`, `resultIds` (ids and per-item results, never entity images), `expiresAt` (4.2) |
| `DriveCallContext` (service only) | `contextId`, `jwsSha256`, `claims`, `expiresAt`: the registered contexts (A1), shared by every replica |
| `DriveTransfer` (service only) | id, source and target space, target folder, node ids, `state`, `transferredNodes`, `createdAt`, `finalizedAt` |

Tables of the service: `DriveSpaces`, `DriveSpaceScopeKeys`, `DriveNodes`, `DriveFileVersions`, `DriveBlobs`,
`DriveChangeEvents`, `DriveActivityEvents`, `DriveWorkingCopies`, `DriveWorkingCopyEntries`, `DriveOperations`,
`DriveTransfers`, `DriveCallContexts` (registered contexts), the Messenger table. The three `DriveExternal*` mirror
tables stay on the host side (3.2).

States the caller sees: blob `UPLOADING`, `STAGED`, `PENDING`, `RELEASED`, `BLOCKED`, `SCAN_FAILED`, `FAILED`,
`PURGING`, with `stateReasonCode` (`SCAN_INFECTED`, `SCAN_TOO_LARGE`, `SCAN_NO_LOCAL_ROOM`, `SCAN_FAILED`,
`SCAN_TIME_LIMIT`, `TYPE_POLICY`, `STORE_OBJECT_MISSING`, `CONTENT_MISMATCH`); list `scanStatus` `UPLOADING`, `PENDING`,
`CLEAN`, `INFECTED`, `FAILED`, `PURGING`, `BLOCKED` (a list item's newest version beside the current one: `latestVersionScanStatus`,
`latestVersionStateReason`, and while that version is not readable `latestVersionStateReasonCode` and
`latestVersionScanLimitBytes`: with `SCAN_TOO_LARGE` the limit it is above; it is scanned by itself once the limit is
raised); rendition `READY`, `PENDING`, `FAILED`; node types `FOLDER`,
`FILE`, `LINK`; origins `UPLOAD`, `AGENT`, `COPY`, `MIGRATED`, `IMPORT`.

### 3.2 The host's mirror tables of connected drives

`DriveExternalSpace`, `DriveExternalItem` and `DriveExternalRendition` (a connected external drive mirrored into a
space of kind `externalDrive`) live in the host's database, not in the service's:

| Topic | Rule |
|---|---|
| Relation to the space | `driveSpaceId` is a plain value: the relation is `#[LazyLoad(repoType: LazyLoadRepo::REMOTE)]`, the id column stays, no foreign key |
| Where the tables live | the client ships their Doctrine models; the service leaves them out by `Base.Repo.database.excludedTables` (operations.md › Database) |
| Creation | K1 with `spaceKey` `external:<agentConnectionId>:<externalRootItemId>` (idempotent by key), then the binding row in the host's own transaction; a crash between the two repeats K1 and finds the space |
| Title of a root | K4 `title` |
| Revoke | the host deletes its mirror rows in its own transaction and calls K8 (operation key, retried) |
| Rendition bytes | the mirror row keeps `driveBlobId` and reads the bytes by K12 |

### 3.3 Events of the feed

| Type | Written when | `payload` |
|---|---|---|
| `CREATED`, `VERSIONED`, `RELEASED`, `BLOCKED`, `MOVED`, `RENAMED`, `METADATA`, `TRASHED`, `RESTORED`, `PURGED`, `COPIED_IN`, `READ_BY_AGENT`, `VERSION_TRASHED`, `VERSION_RESTORED`, `VERSION_PURGED` (the version in `driveFileVersionId`; the file stays) | `DriveChangeEvent::EVENT_*` | none; `driveNodeId`, `driveFileVersionId`, `path`, `previousPath`, `workingCopyKey` |
| `TRANSFER_PREPARED` | an asynchronous transfer finished step 1 | `driveTransferId`, `sourceDriveSpaceId`, `targetDriveSpaceId`, `transferredNodes` [`{sourceDriveNodeId, targetDriveNodeId}`] |
| `SPACE_ERASED` | K8; kept after the space's rows are gone | `spaceKey`, `driveSpaceId`, `driveNodeIds` |

Accesses (`VIEWED`, `DOWNLOADED`) and host events stay in `DriveActivityEvents`, outside the feed. A host consumer
handles `PURGED`, `SPACE_ERASED`, `TRANSFER_PREPARED` and ignores the rest.

### 3.4 Cursors

| Cursor | Form | Order guarantee |
|---|---|---|
| Per space (working copy, I11) | `spaceSeq` integer; `after=0` = from the start | gapless, in commit order (row lock on the space in the writing transaction) |
| All spaces (feed, J1) | `"<txid>:<id>"`, opaque to the client; absent = from the start | `(txid, id)` ascending; only `txid` below the snapshot's `xmin` is returned, so no later commit falls behind the cursor; a long transaction on the cluster delays, never loses |

**Epoch of the feed.** Every J1 page carries `epoch`, `"<system identifier>.<timeline>.<restore generation>"`: the
PostgreSQL cluster's system identifier, the timeline of the WAL the database writes now (it changes when a replica is
promoted or a point-in-time recovery ends: a failover keeps the system identifier and hands the xids of lost
transactions out again) and the restore generation the operator starts after a restore in place
(`app:drive:feed:new-epoch`; 0 before the first; an import starts one too). Opaque to the host: it compares it as a
string. The host keeps `epoch` with its cursor and sends it back as the query
parameter `epoch`. J1 answers 409 `CURSOR_FROM_OTHER_EPOCH` (body: `error`, `reasonCode`, `epoch` = the current one)
when the sent `epoch` differs, and, with or without `epoch`, when the cursor's `txid` is not below the database's next
transaction id (the database was set back). The host then starts its feed over: `after` absent, the new `epoch`,
reconciling what it mirrors (its consumer is idempotent). Without this the host's cursor would lie in the future of a
restored database and the feed would answer empty pages for good. The service never answers an epoch without the
timeline: where a provider revoked `pg_control_system()`, `pg_current_wal_insert_lsn()` or `pg_walfile_name()`, J1
answers 500 with a message naming the missing `GRANT EXECUTE`; on a standby the WAL functions fail too (the service
runs on the primary; docs/operations.md › Database).

## 4. Semantics callers must know

### 4.1 One transaction per change

Every mutating route commits its rows, counters, change events and the jobs it dispatches (Doctrine transport in the
same database) in one transaction. A 5xx after the commit is answered from the operation record at the retry.

### 4.2 Operation keys

| Rule | Value |
|---|---|
| Header | `X-Drive-Operation-Key`, 1–128 chars `[A-Za-z0-9._:-]`; required where the route table says "yes": missing → 400 `OPERATION_KEY_REQUIRED` |
| Scope | unique per host deployment (the context's `iss`), not per credential: a rotated credential keeps its keys |
| Request hash | SHA-256 of the canonical method and path (the rule of `cb`, 1.3), the canonical JSON body (keys sorted) and the context's `principalKey` and `mode` |
| Stored result | ids and per-item results (`resultIds`), never entity images; a replay rebuilds the answer from the current state of those ids, header `X-Drive-Operation-Replayed: true` |
| Same key, same hash, done | the rebuilt answer with the stored status |
| Same key, same hash, still running | 409 `OPERATION_IN_PROGRESS` with `Retry-After: 1`. A RUNNING record holds a **lease of 5 minutes** and a lease token; long operations (H2, K8, I10, and in single-tenant mode F5 with `scanWaitSeconds`, which scans in the request) extend it between their steps. After the lease a retry takes the operation over with a new token; the old run can then neither complete nor release the key (its transaction rolls back). F5, F7 and K11 with `scanWaitSeconds` store their result with their work before they wait: the key is done from then on, whatever the wait does |
| Same key, other hash | 409 `OPERATION_KEY_MISMATCH`; nothing is done |
| Kept | 7 days, then the maintenance deletes the record |
| Host outbox | retries a call with the same key; gives up after 24 h and reports the operation |
| Asynchronous operations | H2 answers `QUEUED` with its `driveTransferId`; H3 asks again |

### 4.3 Compare and set

| Where | Answer |
|---|---|
| F5 with `expectedLatestVersionId` | 200, `isConflict` true and the current node when a newer version exists; 400 "Not written: …" when there is no node |
| D2 version restore | 400 "Not restored: …" |
| I10 commit | per path: committed, conflicted (`conflictReason`, `conflictVersionId`) or a refused line; never an overwrite |
| Quota, blob states, write head | inside the service's transaction; a lost race is a 400 with the reason |
| Nodes held by a PREPARED transfer | 409 `NODE_LOCKED_BY_TRANSFER` on move, trash, metadata, new version, and on writing into a held folder (C8, C9, C10 target, F5, F7) |
| Folders in the trash | 409 `FOLDER_TRASHED` on writing into them (C8, C10 target, F5, F7); trashing a folder marks its whole subtree in one statement |
| Store objects of a purge, erase or cancel | deleted only after the outermost commit; a rolled back change leaves every object in place |

### 4.4 Rights answer

404 when the caller cannot read the space or the node, 403 when it reads but lacks WRITE / MANAGE / EMPTY_TRASH, or the audience is
SHARED and the space is write-locked or the action is a manage action. A node of another space than the path's: 404.

### 4.5 Paging

| Route | Kind |
|---|---|
| C1 plain folder listing (no filter, order by name) | keyset cursor of the last node (`n:<type>\t<name>\t<id>`; the natural name order of 4.8, then the id; a cursor of the older form without id is still read) |
| C20 | keyset cursor (`k:` + base64url of the last entry's trashed at, kind, id): no repeat or skip while entries are trashed or restored between pages |
| C1 filtered / recursive / other order, C3, C5, D8 | offset cursor (`o:<offset>`) over an order that always ends with the id, so pages neither repeat nor skip; C3 also `nextContinuation` |
| C4 | offset continuation |
| C14 history, D1 versions | `limit` only (≤ 200, ≤ 500) |
| C2 folders | one call, ≤ 5000, `isTruncated` |
| I11, J1 | cursors of 3.4, ≤ 5000 per page |

`approximateTotalCount` of C1 (`DriveNodesGetResponseDto`): only for an unfiltered list: the folder's `childCount`, or
with `recursive` and without `folderNodeId` the space's file and folder counters; `null` for a filtered list and for a
folder's recursive subtree (no counter is kept for it).

### 4.6 Limits

| Limit | Value |
|---|---|
| List page | default 100, ≤ 1000 |
| Search page | default 50, ≤ 200; ≤ 500 spaces per cross search |
| `driveNodeIds` filter | ≤ 500 |
| Bulk, purge, empty trash | ≤ 200 per call |
| Transfer | ≤ 200 nodes, ≤ 2000 files |
| File cards | ≤ 100 references |
| Folder tree | ≤ 5000 |
| History | default 20, ≤ 200 |
| Changes page | ≤ 5000 |
| Staged changes per call, base map | ≤ 1000, ≤ 50 000 |
| Upload parts | part 16 MiB (≥ 5 MiB), single PUT ≤ 16 MiB, ≤ 10 000 parts |
| Path depth, name | ≤ 64, ≤ 255 chars; no control, text-direction or invisible character in a new or changed name (4.14) |
| Quota, largest file, versions, trash | per space kind (`CloudDrive.Server.spaceKinds`), per-space override |
| Request body (from 2.0.0) | ≤ 1 MiB; ≤ 64 MiB on the four PUT byte routes (upload content and parts, working-copy blob content and parts); a `Content-Length` is required (no chunked body), JSON or bytes only |

**Refusals of the web gateway (from 2.0.0).** They come before any body byte is read and before the route runs, so a
caller sees them on every route; each closes the connection.

| Status | When | Caller does |
|---|---|---|
| 401 | the service credential is missing or unknown (already from the admission, before the body), or the `Authorization` header is longer than 200 bytes | fix the credential |
| 411 | `Transfer-Encoding: chunked` | send a `Content-Length` |
| 413 | `Content-Length` above the route's maximum | split (parts) |
| 415 | a form or multipart body | send JSON or the raw bytes |
| 429 | over the caller's request or connection limit, or no free slot in the pod for the call's class (`reasonCode` `TOO_MANY_REQUESTS`; no free slot: `Retry-After: 1`) | retry with backoff |
| 408 | the body arrived slower than 64 KiB/s over 30 s, or ended before its length (`BODY_TOO_SLOW`) | retry on a better link |
| 502 | the body was still not read whole 30 s + its length at 64 KiB/s after the call was admitted (a trickle; the call was ended) | retry on a better link |
| 503 | the admission of the pod is unusable (`GATEWAY_UNAVAILABLE`) | retry (another pod) |

None of them changed anything on the server: 408, 429 and 503 are transient and safe to send again (a caller that gives up on every 4xx treats 408 and 429 as retryable).

**Call classes (from 3.3.0).** A caller names the class of a call in `X-Drive-Call-Class`: `interactive` (a person
waits: tiles, previews, lists; also every call without the header) or `background` (a worker, a command, an agent's
tool run). Each class keeps a reserve of the pod's slots that the other class cannot take (3 each by default), so a
wave of background calls never takes the last slots of a person's reads, and a screen full of tiles never takes the
last slots of the tool runs. The client `mgamadeus/ddd-clouddrive` sends `background` from a worker or command and
`interactive` from a web request; from 3.5.1 its delivery reads of previews say `preview` (Preview lane, below).

**Preview lane (from 3.5.1).** A delivery read of a folder page (E4: the THUMBNAIL, TILE and PREVIEW derivatives and
small content reads) runs on a lane of its own. From 3.15.0 the lane is in the URL E3 answers: a derivative, a
`THUMBNAIL` read and an issue sent with `X-Drive-Call-Class: preview` get `/drive-content/deliveries/preview?token=…`
(the token carries the lane; the lane's path serves no other token: 403 `TOKEN_INVALID`), and nginx maps the lane from
that path, so a host need not forward a header and its `X-Accel-Redirect` keeps the path. `X-Drive-Call-Class: preview`
on `GET /drive-content/deliveries` (URLs issued before, older clients) still selects the lane as a fallback. The lane: its own slots (64 reads at once per pod) and its own FPM pool, independent of the interactive and background
slots and their reserves, so a page of 30–60 lazy tiles is not refused while people's other calls hold the main
slots. The read is checked as every delivery read (credential, token, tenant) and counts against the tenant's
preview budget (`previewRequestsPerMinute`, like E3 sent with `X-Drive-Call-Class: preview`; 1.8), not its
interactive `requestsPerMinute`; one tenant holds at most 75 % of the lane's slots (48 of the shipped 64; up to 3.13.0 counted of the slots or the pool's 24 children, whichever was fewer: 18, which refused a single tenant's page of 40 tiles); the lane ends a read after 60 s (meant for small
reads: a large download goes without the header). The issue of such a read (E3 `POST /api/drive/deliveries` sent
with `X-Drive-Call-Class: preview`) runs on the same lane (its own location in the shipped nginx), so a page of tiles
does not have its issues refused 429 on full main slots while its reads have a lane. On every other route `preview` is
an `interactive` call, and a delivery read or issue without the header is `interactive` as before (an older client works unchanged, on the main slots).
The client `mgamadeus/ddd-clouddrive` sends `preview` on previews and thumbnail reads; in `x-accel` mode the host's
PHP names it in its answer and the host's nginx forwards it (1.7: copied by `set` first; the one-line form sends
nothing). From 3.15.0 the path of the URL carries the lane, so the header is only the fallback.

### 4.7 Asynchronous jobs (transfer, ingest, rendition)

The rights are checked when the job is enqueued, under the call's context. The job stores `principalKey`,
`onBehalfOfPrincipalKey` and `audience` (for the events it writes) and runs without a further space-rights check: a
right withdrawn between enqueue and run does not stop an enqueued job. Nodes are read as they are at run time (trashed
ones skipped).


### 4.8 List filters and orders (C1, C3)

C4 takes `createdFrom`, `createdTo`, `uploadedBy`, `createdByMe` and `origin` too (from 3.16.0). Every search path —
C3 and C4, by name and with `inContent=true` — applies them (`DriveSearchRequest::SERVER_FILTERS` of the server,
`DriveSearchService::findSupportedSearchFilters()`).

| Parameter | Meaning |
|---|---|
| `orderBy` | `name` (natural: `Datei 2` before `Datei 10`, case and accents ignored, ICU collation `drive_natural`), `created`, `updated` (changed, never changed = created), `size`, `kind` (the family in the order of `families` below, then the extension, then the name), `extension` (then the name), `status` (scan status of the shown version: clean, uploading, pending, failed, blocked by policy, infected, purging; then the name), `uploader` (the client's order of `uploaderOrder`, names; unlisted keys by key, none last; then the name). Folders always first; every order ends with the id. Unknown: 400 |
| `orderDirection` | `asc` (default), `desc`; the secondary name stays ascending |
| `family` | one family, as before |
| `families` | several, comma-separated, case ignored: `PDF`, `SPREADSHEET`, `DOCUMENT`, `PRESENTATION`, `CODE` (source code, markup, configuration: `.php`, `.ts`, `.json`, `.yaml`, `.html` …), `TEXT` (plain text, Markdown, logs), `IMAGE`, `VECTOR`, `VIDEO`, `AUDIO` (`audio/*`, `application/ogg`, `.mp3`, `.m4a`, `.wav`, `.ogg`, `.flac`, `.aac`, `.opus` …), `ARCHIVE`, `OTHER` (a file of none of them); `family` adds to them; unknown: 400. The SQL filter follows `DriveFileFamily::findFamily()` exactly (an unspecific type: the extension decides; `text/plain` with a family's extension: that family; between TEXT and CODE the extension decides: a type of TEXT or CODE (exact or by prefix, e.g. `text/html`, `text/x-shellscript`, `application/json`) with an extension of TEXT or CODE is the extension's family, so `notes.md` sent as `text/html` is TEXT and `app.py` as `text/markdown` CODE; a type of another family keeps it, e.g. `notes.md` as `application/pdf` is PDF; without such an extension the type decides). The family is derived from the stored type and the current name at read time: a rename from `x.html` to `x.txt` lists as TEXT |
| `updatedFrom`, `updatedTo` | the change window, each a day `Y-m-d` (inclusive); another form: 400 |
| `createdFrom`, `createdTo` | the creation window, as before |
| `uploadedBy` | only nodes created by this principal key (C18 lists them) |
| `uploaderOrder` | with `orderBy=uploader`: the principal keys in the order of their names (≤ 500; the client sends it) |
| `createdByMe` | as before; together with `uploadedBy` both must match |
| `origin` | only files of these node origins (4.11), one or comma-separated, case ignored: `UPLOAD`, `AGENT`, `COPY`, `IMPORT`, `MIGRATED`; unknown: 400. A recursive list (C3 always) then holds files only; a folder listing keeps its folders. Order, paging and `query` as without it; like every filter, the list then carries no `approximateTotalCount` |

`items[].family` carries the same families; C19 counts them for the type filter. Index: `DriveNodes (driveSpaceId, createdByPrincipalKey)` (service-only);
the collation and the index are created by `app:drive:schema:apply` (additive).

### 4.9 ZIP downloads (E5–E7, K18)

Prepared once, streamed many times: E5 / K18 resolve the selection under the caller's rights (folders with their whole
subtree, system folders only with `includeSystem`), keep released files only and store the result as a row of
`DriveArchives` (the token names only the row). Paths: every segment keeps its Unicode (NFC); `/ \ : * ? " < > |` and
control characters, and the text-direction and invisible characters of 4.14, become `_`, no trailing dots or blanks; two entries whose paths differ only in case get
`name (2).ext`, `name (3).ext` …; folders appear as entries (an empty folder too). What is left out (`PENDING`,
`BLOCKED`, `INFECTED`, `FAILED`, `NO_CONTENT`, `NOT_FOUND`, `LINK`, or the host's own codes on K18) is answered in
`skippedItems` and listed in a text file at the root of the ZIP (`archives.skippedListFileName`, `_not-included.txt`).
Limits (`archives` of the settings): `maxFiles` 5000, `maxTotalBytes` 10 GiB, `maxSelection` 500, `lifetimeSeconds` 900; `app:drive:maintain` deletes expired rows.
The ZIP is stored without compression (most files are compressed already), so its size is known before the first
byte: `Content-Length` is exact and a download can show its progress. The host fetches it exactly like a file (E6 on
every request of its own URL, then `stream` or `x-accel`).

### 4.10 Picture facts (`imageWidth`, `imageHeight`, `aiImageKind`)

- **Measured once, by the ingest, from the stored bytes** of a blob it releases, beside its content type; never taken
  from a writer. Only a raster picture by its magic bytes (JPEG, PNG, GIF, WebP, HEIC) is measured; a blocked, failed or
  pending blob is not.
- **Width and height:** the first frame's, by a ping of the pinned decoder (`RasterImageDecoder`, header only, no pixel
  decode), as stored (an EXIF rotation is not applied). A header the decoder refuses leaves both null. With a streaming
  scanner (clamd) the ingest holds no local copy: a picture up to 25 MB is read once more from the store, a larger one is
  measured from its first 64 KiB (a header beyond them leaves the size null).
- **`aiImageKind`:** the IPTC digital source type in the picture's XMP (`GENERATED` = `trainedAlgorithmicMedia`,
  `EDITED` = `compositeWithTrainedAlgorithmicMedia`), read from pictures up to 25 MB
  (`DriveBlobsService::PICTURE_AI_MARK_MAX_BYTES`). Null = no mark found, not read (a larger picture) or unknown; the
  service never answers `NOT_AI` from the bytes.
- **The node** carries the facts of its newest version, written with `sizeBytes`, `contentType` and `sha256` (the write
  head, and the release of the newest version after its ingest); a version restore (D2) and a copy (F7, G6, transfers)
  carry them with the blob. A host's pixel cap reads them before it reads bytes (Core's file sources: `FileFacts::$width`
  / `$height`); while a newer version waits for its scan, the node's facts are that version's, and a client that reads
  the shown version treats them as unknown.
- **Old rows** keep null until their blob is ingested again (no backfill); every reader treats null as "unknown".

### 4.11 File origins (`origin`, `currentVersionOrigin`)

Every file node has an origin, set by its first write and never changed by later versions; every version has its own.
A list item carries both (`origin` of the node, `currentVersionOrigin` of the version the file shows: the current one,
while none is released the newest); folders, links and the files of a connected drive carry null. The `origin` filter
of C1 / C3 (4.8) matches the node's origin. What the routes write:

| Origin | Written by |
|---|---|
| `UPLOAD` | F5 without an origin (a person's upload, the chat composer's upload into its upload folder), D2 version restore (the version), `writeFileContent` by default |
| `AGENT` | I10 working-copy commit by default (the agent's own drive, the sandbox commit); F5 with `fileWrite.origin` `AGENT` (a saved browser download of the client) |
| `COPY` | G6 node copy, F7 server copy (unless the caller names another origin), transfers (H) |
| `IMPORT` | F5 with `fileWrite.origin` `IMPORT` (the client's import from another file source or a connected drive) |
| `MIGRATED` | the legacy import keeps the stored origin; a sandbox migration commits with it |

A caller's origin (F5 / F7 `fileWrite.origin`, I10 `origin`) must be one of the five: any other value answers 400.
The service does not tell who writes: a host that forwards a browser's `fileWrite` decides which origin it lets through.

### 4.12 Emptying the trash without MANAGE (`canEmptyTrash`)

EMPTY_TRASH empties a space's trash (G5) and purges trashed entries (G4 nodes, D9 versions), whoever trashed them.
MANAGE implies it; a scope grant gives it beside WRITE with `canEmptyTrash: true` (a grant without WRITE ignores the
flag; `unrestrictedRights` give it through MANAGE only). It opens nothing else of MANAGE: B3 settings, the default of
`includeSystem`, limits and releases stay as they are. The audience rule is WRITE's (a SHARED caller may empty where
it may write). C20 answers it as `canEmpty` per area and `canPurge` per entry, B2 / B4 as the space item's
`canEmptyTrash`. A client before it sends no key and keeps needing MANAGE; a service before it ignores the key, so
the grant degrades to MANAGE there.

### 4.13 System folders (`systemFolders`, `includeSystem`)

A root folder of a space whose name is a key of `CloudDrive.Server.settings.systemFolders` is a system folder; by
default `work` (the sandbox's scratch, `expiryDays` 7, `scan` false) and `.agent` (the agent's material the owner
need not see, such as saved web pages and foreign downloads; `expiryDays` null, `scan` true). Names compare exactly; a leading dot is a valid name. The folder and every
node written, created or moved below it carry `isSystem` (a folder created at the root under such a name, also by C9
or a rename / move of a folder to the root under that name).

- **Scan:** a file written below a system folder goes through the malware scan by THAT folder's `scan` option
  (`DriveNodesService::isContentScannedAt()`); everywhere else always. A folder configured without `scan` is not
  scanned (the behaviour of 0.4.0), except `.agent`, which is scanned unless its entry says `'scan' => false`. A
  system node below a folder that is no longer in `systemFolders` is scanned (the safer default).
  **Decided when the ingest runs:** the write's view (`work/`: no scan) is only one input. The ingest
  (`DriveVersionsService::ingestAndReleaseVersion()`, in the worker with `asyncIngest`) scans when the write asked for
  it, when the version is untrusted (below), or when ANY node that shows the blob through a version not in the trash
  lies where scanning is required at that moment (`DriveNodesService::findNodeIdsShowingBlobWhereContentIsScanned()`):
  a file moved out of `work/` while its ingest waited in the queue is scanned, and so is a blob of 0.4.0 that `work/`
  shares with an ordinary folder. A release without the scan that a move out overtook while it ran is put back into
  the scan right after it, under the lock of the blob's row
  (`DriveNodesService::requeueReleasedUnscannedBlobIfShownWhereContentIsScanned()`): a move locks every blob of the moved
  nodes that has no scan record, also a PENDING one, until it commits (`requeueUnscannedBlobsOfNodes()`), so either the
  move sees the release and puts the blob back, or the worker's check waits for the move's commit and sees where the
  node lies now (before 0.5.1 a move that committed after that check left the blob released without a scan).
  **Restore:** a node restored from the trash is decided like a move: restored to the root because its system folder is
  in the trash, it loses `isSystem` with its subtree and what has no scan record is scanned; restored where content is
  scanned, every blob of its subtree without a scan record is scanned (a blob of 0.4.0 the trash kept from the
  maintenance's pass); restored into `work/`, nothing changes. A version restored from the trash (D7) is scanned when
  its blob has no scan record and a node shows it where scanning is required. Until such a scan released it, the file
  answers as scan pending. A trashed system root folder restored while a live folder of its name exists comes back
  as `work (2)`, an ordinary folder: its whole subtree is unmarked (shown in lists, no expiry) and scanned. Like a move
  out, the restore has no size bound: one statement unmarks the subtree and every blob of it without a scan record is
  locked until the request commits; the ingests are sent after the commit. A version made current from the history
  (D2) is not decided again: it was readable in the history already, the maintenance pass covers it. A move and a
  restore lock in one order: the node rows, then the blobs without a scan record in the order of their ids, then the
  child counts and the space row; a bulk restore (G3) writes the node rows of all its nodes before it locks their
  blobs in one pass, and the worker's check after a release without the scan locks its blob together with the other
  blobs of the nodes showing it, in id order (never its own first). Two of them sharing a blob of 0.4.0 therefore wait
  for each other instead of failing. A bulk move (G1) still moves node by node: its second node's blobs are locked
  after the first node's child counts and space row, so it can meet a concurrent move or restore over a shared blob of
  0.4.0 in a deadlock that PostgreSQL resolves by failing one of them (nothing half done); repeating it succeeds. The maintenance pass over released
  blobs without a scan record (`docs/operations.md` › Rollout) stays the backstop; with a scanner that reports no
  limit up front it does not run.
  **Content of a third party is always scanned:** a version with `isContentUntrusted` (F5 `fileWrite.isContentUntrusted`,
  sent by the client's browser file sink with every web download; every file of a shared space) goes through the scan
  in every folder, also in `work/`, below a folder removed from `systemFolders`, or where a client with stale settings
  wrote it (`DriveVersionsService::isScanRequiredForVersion()`). The mark is the writer's: a caller can only raise
  it, never lower it, and a write that does not send it counts as the writer's own content. Unscanned in `work/`
  therefore stays: a person's own upload into a space that is not shared, a host's admin upload, a sandbox commit of
  a new file (a commit over an existing file keeps that file's mark). A copy (F7, the node copy G6) carries the
  source version's mark onto the copy whatever its caller sends, so a copy of a web download into `work/` is scanned
  there. Imports of other file sources carry the source's `FileFacts::$isContentUntrusted` (true unless the
  source says otherwise).
- **Scan record and reuse:** a scanned release stores the scanner's limit in the blob's `scanLimitBytes`; a release
  without a scan leaves it null. Only a blob with that record is reused for another write of the same content (F1 by
  SHA-256, the ingest's dedup, G6 copies; `DriveBlobsService::buildRecordedScanCondition()`): a copy out of `work/` or
  an equal upload elsewhere gets its own blob and is scanned. A blob without the record is never reused, also one of
  0.4.0 and older (an unscanned `work/` blob of those versions has none) and one of a scanner that reports no limit.
  With the scanner `none` (development only) every released blob is reused. Released blobs without the record that a
  live node shows outside a system folder without `scan` (the leftovers of 0.4.0) are put back into the scan by
  `app:drive:maintain`, at most 200 per run (`DriveMaintenanceService::scanReleasedBlobsWithoutScanRecord()`;
  `docs/operations.md` › Rollout).
- **Move out:** a node moved out of a system folder to an ordinary place loses `isSystem` with its whole subtree and
  its `expiresAt` (`DriveNodesService::unmarkSubtreeLeavingSystemFolder()`): shown in lists, never expired. Every blob
  of their versions without a scan record goes back to PENDING and into the ingest like a fresh upload
  (`requeueUnscannedBlobsOfNodes()`); until the scan released it the file is served like any other file whose scan is
  pending (no content, copies skip it as `NOT_RELEASED`). A move between system folders into one with `scan` (`work`
  renamed to `.agent`) scans the same way and keeps the mark. A file of `work/` larger than the scanner's limit was
  released there without the limit check; leaving `work/` it is BLOCKED with `SCAN_TOO_LARGE` (unreadable until a
  raised limit lets the maintenance scan it). Before 0.5.0 a move out kept the mark. With `asyncIngest` off the
  ingest of what the move put back runs synchronously after the commit, inside the move's request (the scan of every
  such file is part of that request's time); with it on (production) it goes to the worker.
- **Move (C10) is one transaction:** the node, the marks of its subtree, the expiry clock, the blobs put back into the
  scan, the child counts and the change event commit together; the ingest of those blobs is sent after the commit. A
  failed send is logged and the move still answers 200: the blob stays PENDING and the maintenance's lost-ingest pass
  sends it again after `staleIngestMinutes`.
- **Move in:** a node that enters a system folder with an `expiryDays` (from outside, or from another system folder)
  gets `updated` = the time of the move with everything below it
  (`DriveNodesService::restartSystemFolderExpiryOfSubtree()`): its expiry counts from the move, not from its last
  change elsewhere. A move inside the same system folder keeps the clock: any other move or rename keeps the node's
  `updated` (its last change), it is no change of the file.

- **Lists and searches:** C1, C2, C3, C18, C19, E5 take `includeSystem`: true shows system nodes, false hides them for
  every caller, not given shows them only to a caller with MANAGE on the space. C4 applies the same per searched space.
  Before 0.5.0 C3 and C4 never answered system nodes.
- **Expiry:** `app:drive:maintain` trashes the files below each system folder unchanged for longer than THAT folder's
  `expiryDays` (at most 500 per folder and run); null never expires. Only marked files below a root folder of a
  configured name are trashed; a system file anywhere else (e.g. below a folder no longer configured) stays. Before
  0.5.0 the `expiryDays` of the last configured folder applied to every system file.
- **Repair:** the same run first marks what lies in a system folder without the mark (a folder made before its name was
  configured, by a 0.9 drive, or moved in under another name) and everything below it; connected drives
  (`externalDrive`) are left out. It only ever sets the mark (never reveals an unscanned file) and is idempotent.
  Consequence: a person's root folder of such a name becomes hidden, and its files older than the folder's expiry go to
  the trash in that run (restorable while the trash keeps them).
- L2 `systemFolders` lists the folders with their `expiryDays` (a null `expiryDays` is left out of the JSON) and `scan`.

### 4.14 Node names (`NAME_UNSAFE_CHARACTERS`)

One rule for every name a caller gives or a write makes: a folder (C8, the folders C9 and F5 / F7 / I10 create on a
path), a rename (C10, G1 never renames), an upload or agent write of a new file (F5, I10, its "both" resolution), a
server copy (F7, G6, also of the files and folders inside a copied folder), an import (F5 with the import fields) and
C17. Besides the rules before (not empty, `.` or `..`, no `/`, at most 255 characters) a name holds none of:

| Characters | Code points |
|---|---|
| C0 and C1 controls, DEL | U+0000–U+001F, U+007F–U+009F |
| text-direction controls | U+200E, U+200F, U+061C, U+202A–U+202E, U+2066–U+2069 |
| line and paragraph separators | U+2028, U+2029 |
| zero-width and invisible characters | U+200B, U+2060, U+FEFF, U+180E |
| tag characters (invisible ASCII a model still reads) | U+E0000–U+E007F |

The joiners U+200C (ZWNJ, Persian and Indic names) and U+200D (ZWJ, emoji sequences such as a family emoji) are
allowed inside a name, the emoji variation selectors U+FE0E and U+FE0F as well; a name of joiners and blanks only is
refused with the same code. Such a name answers 400 with `reasonCode` `NAME_UNSAFE_CHARACTERS`; the message writes the name and each character
visibly as `<U+202E>` (`Invoice<U+202E>fdp.exe` would otherwise show as `Invoiceexe.pdf`); the joiners are written
as `<U+200D>` there too. In bulk and copy answers
(G6 `items`, `skippedInside`, `skipped`) it is the skip's `reasonCode`; a copy is refused before its content is
copied or quota reserved. A name that is no valid UTF-8: refused the same way.

**Stored names keep working.** A name written before 0.5.3 that holds such characters lists, searches, downloads and
goes into a ZIP as it is; it moves (C10, G1 without a new name), restores from the trash (C13, G3, also as
`name (2)` when its slot is taken), transfers between spaces (H) and takes new versions (F5, I10 onto the live file of
that name). Only a new or changed name is refused: renaming such a node to a clean name works. Its copy (F7, G6) is a
new name and is refused. A ZIP entry (E5, K18) replaces the refused characters with `_` (4.9) and keeps the joiners. The service never rewrites a
stored name. The rule lives in `DriveNode::UNSAFE_NAME_CHARACTERS_PATTERN` (refused) and `DriveNode::JOINERS_ONLY_NAME_PATTERN` of
the service, the message's escape in `DriveNode::ESCAPED_NAME_CHARACTERS_PATTERN` (the refused characters and the
joiners); the client 0.15.8 checks the same list before it calls (`DriveNode::findUnsafeNameCharactersReason()`).

### 4.15 Previews of pictures, PDFs, Office documents and text files (`previewState`, `previewExcerpt`, E3 `derivative`)

- **What:** a released picture (JPEG, PNG, GIF, WebP, HEIC, SVG) gets three WebP pictures, made once per content
  (blob) in a job of the transport `drive_render` after its release: THUMBNAIL (320 px on the long edge), TILE (960)
  and PREVIEW (2048), never enlarged, upright, without metadata (the colour profile stays), the first frame of an
  animation; the THUMBNAIL also carries a placeholder (`previewPlaceholder`, a 16-pixel `data:image/webp;base64,…`).
  Raster pictures are decoded by the pinned decoder (`RasterImageDecoder`), an SVG is sanitised and drawn by
  rsvg-convert (`SvgRasterizer`), never by ImageMagick. Sizes and qualities: `derivatives.kinds`.
- **PDFs (3.6.0):** a released PDF (`application/pdf`) gets the same three kinds from its first page: poppler's
  `pdftoppm -f 1 -l 1 -png -singlefile -scale-to <PREVIEW edge>` as an isolated process (argument array, stripped
  environment, `derivatives.pdfRenderTimeoutSeconds`; in multi-tenant mode in a sandbox of its own), the PNG read by the
  pinned decoder under a pixel cap; never ImageMagick or Ghostscript. An encrypted (user password), damaged or too slow
  PDF is `FAILED` (`PDF_UNRENDERABLE`), never tried again; no pdftoppm, or no sandbox in multi-tenant mode, is
  `NOT_APPLICABLE`. A PDF larger than `derivatives.maxPdfSourceBytes` (512 MiB, never more than
  `ingest.localScratchBytes`) is skipped: no job, and its list item and card carry no preview fields.
- **Office documents (3.8.0):** where Office renditions are on (`officeRenditions.enabled`), a released docx, xlsx,
  pptx, odt, ods or odp gets the same three kinds from page 1 of its PDF rendition (made once at upload, reused by
  readers); a document the converter refuses is `FAILED` (`OFFICE_UNCONVERTIBLE`). Without renditions, or over
  `officeRenditions.maxSourceBytes`: no preview fields, as before. doc, xls, ppt get none.
- **Text excerpts (3.8.0):** a released text, code, CSV, Markdown, JSON or YAML file gets no picture but an
  EXCERPT: `previewExcerpt` holds its first lines as plain text (at most `derivatives.excerpt.maxLines` 8 lines and
  `maxCharacters` 600; control, text-direction and invisible characters written as `<U+XXXX>`), `previewState` the
  excerpt's state (`NOT_APPLICABLE` for a file without a printable line), `previewKinds` stays empty. Foreign text: a
  client shows it as text (a `<pre>`), never as markup. HTML, XML and other active types get none.
- **List items (C1, C3, …) and file cards (C16)** of a released picture, PDF or Office document: `previewState` is the THUMBNAIL's state (`PENDING` while the job has not run, also
  before its rows exist; `READY`; `FAILED` = the file cannot give a picture, never tried again; `NOT_APPLICABLE` = no
  renderer here, e.g. an SVG without rsvg-convert, a PDF without pdftoppm); `previewKinds` the READY kinds; `previewVersionId` the current
  version they belong to; `previewWidth` / `previewHeight` the largest READY one's size. All null / empty for every
  other file, for a file whose newest version waits, and where the service has no previews (a database without the
  table `DriveBlobDerivatives`).
- **Fetch:** the host's URL of a preview names the node, `previewVersionId`, the kind and the end of its window; on
  each request the host calls E3 with `derivative` and `cacheUntil` (the window's end) under the reader's context:
  the reader's read right, a released blob of that version of the file, the file not in the trash, the preview READY.
  E4 answers `private, max-age=<cacheUntil - now>, immutable` (at most `derivatives.urlWindowSeconds`, 3600) and an
  ETag; a browser asks again only after the window. A new version changes `previewVersionId` and so the URL.
- **Lifecycle:** the previews belong to the content: a purge deletes their objects (`<blob key>.derivative.<kind>.webp`)
  and rows; the maintenance deletes those of a blob that is no longer released, sends lost jobs again (`FAILED` with
  `ATTEMPTS_EXHAUSTED` after `derivatives.maxAttempts`), and backfills released pictures without previews
  (`derivatives.backfill.ratePerMinute` × 15 per run; PDFs from 3.6.0 included, text files and Office documents
  from 3.8.0; `app:drive:derivatives:backfill` at once). A READ_ONLY credential never writes them.

### 4.16 Content search (`inContent`, `passage`, `matchedBy`, `rankClass`, quality cut)

Where the tenant has the content index (docs/operations.md › Content index), `inContent=true` on C3 and C4 searches
the files' text too: the names (as without it), the words of the text and, with an embedder, its meaning, fused by
reciprocal rank (names weigh 1.5, content 1.0). Every hit is accepted by PostgreSQL before it is shown: the caller's
spaces, trash, system folders (4.13), the request's filters, and for a passage the file's current version and text.
The request's filters are those of the name search: kinds and families, the change window, sizes, and from 3.16.0
also the creation window (`createdFrom`, `createdTo`), the creator (`uploadedBy`, `createdByMe`) and `origin`, on C3
and C4 alike (`DriveSearchService::buildListQuery()`; C3 hands its list filters to the content search through
`DriveNodesController::buildSpaceContentSearchRequest()`). The facets of a type or time filtered search count without
the type and the change window, never without these.
On C3, `inFolderId` keeps the content search below that folder, and the answer carries the hits' `driveNodes` in the
order of the items (as every C3 answer).

| Field | Where | Meaning |
|---|---|---|
| `passage` | list item | the text around the hit (up to about 600 characters): foreign text, shown as text, never interpreted; for a file found by its facts (`matchedPart` `DESCRIPTION`) the match line "matched by its description": from 3.15.2 for a word or translation hit the sentence of the description, a tag or the machine caption that holds a searched word (a translation hit: its term's word), none when only the name matched (a description that is a line of facts, "AI image · model · 1024×1024", is never the line for a word it does not hold); for a `MEANING` hit the caption, else the description, else the tags (`DriveSearchService::buildDescriptionMatchLine()`, `DriveSearchService::splitIntoSentences()`); null for a name hit; only the first `search.passageHitsPerPage` (20; 0 = all) hits of a page carry it (with `page`, `line`, `isReadByOcr`, `furtherMatches`, `meaningMatchText`; from 3.15.0); from 3.16.1 also null for a hit whose stored text was not read in time or whose passage lies past the bytes read, named by `passageOmittedReason` |
| `page` | list item | the 1-based page of the passage in a document with pages (PDF); null otherwise |
| `matchedBy` | list item | `WORDS` (a content word of the query in the text or the facts; function words such as `die`, `und`, `the`, `of` never count), `MEANING` (found by the vectors: no shared content word, or too few of the query's words for a words class: every `rankClass` `MEANING` hit, from 3.15.0), `NAME` |
| `matchedPart` | list item (from the client release that declares it) | `PASSAGE` (a passage of the text), `DESCRIPTION` (the facts: name, path, description, tags); null for a name hit. An extra floor for a file found only by the meaning of its facts: `contentIndex.factsMeaningScoreFloor` (0 from 3.8.0: the quality cut decides) |
| `rankClass` | list item (from 3.8.0 and a client that declares it) | `EXACT_NAME` (the name, with or without extension, is the query), `NAME_PREFIX`, `PHRASE` (the query of two words or more as one phrase in the name, description or tags), `ALL_WORDS` (every content word of the query in the name or the file), `TRANSLATED_WORDS` (a translation the host sent in `translatedTerms`, 4.16.1), `DESCRIPTION_WORDS` (the words only in the description or tags, 4.16.1), `MEANING` (found by the meaning, not by all words), `SOME_WORDS`; the answer is ordered by class in this order, except (from 3.14.0) that a literal hit found only in passages of code or markup files (html, md, css, js, json, …) ranks right after the `TRANSLATED_WORDS` hits found in a name, caption, description or tags ("zahn": the picture captioned "tooth" before source.html; `DriveContentSearchService::findRankClassOrder()`); literal hits in other documents keep ranking above translations; inside a class (from 3.13.0) a file found by its facts (name, caption, description, tags) comes first, then one found in a passage, a passage of a code or markup file (family `CODE`) last (`DriveContentSearchService::findMatchedPartOrder()`), then by `searchScore`; from 3.15.2 `MEANING` hits by `meaningSimilarity`, highest first, wherever they matched (a code passage too from 3.15.3), above and below the cut (they were in the fused order, which put a file at 0.43 behind files at 0.34; `DriveContentSearchService::sortRankedCandidates()`) |
| `searchScore` | list item (3.8.0) | the fused score (reciprocal rank of names, words and meaning); comparable within one answer |
| `meaningSimilarity` | list item (3.15.0, a client that declares it) | the cosine similarity of the query's meaning to the hit's best point (0 to 1, rounded to 4 places), for every hit the meaning search found, whatever its class (`DriveContentSearchHit::$meaningSimilarity`); null when meaning did not find it. The answer carries `bestMeaningSimilarity` and `meaningSimilarityAtRank5` (the best and fifth best over the candidates above and below the cut; `DriveContentSearchPage::$bestMeaningSimilarity`, `DriveContentSearchPage::$meaningSimilarityAtRank5`, `DriveContentSearchRun::findTopMeaningSimilarities()`): the values the meaning thresholds of `qualityCut` are tuned with (docs/operations.md). From 3.15.6 the meaning candidates are found as an exact search finds them (rescored by the full vectors, docs/operations.md › Content index › Settings `denseSearch`): a weak hit (about 0.3–0.45) no longer comes and goes between two runs of one query, and values recorded on 3.15.5 or earlier may differ |
| `nameHighlights`, `passageHighlights` | list item (3.8.0) | `{elements: [{start, length}]}` in UTF-16 code units (JavaScript string indices): the whole words of the name / passage that hold a query word (a name also inside a word, from 3 characters); empty when none, null without passage |
| `pageKind`, `line` | list item (3.8.0) | what `page` counts: `PAGE`, `SLIDE` (presentations), `SHEET` (spreadsheets); the 1-based line where the passage starts in a text without pages |
| `passageOmittedReason` | list item (3.16.1, declared by the service's list item) | a hit found in a passage of its text that comes without that passage, and why: `BUDGET` (its stored text was not read within the passages' time, `search.passagesBudgetMilliseconds` (1000) or the request's `deadlineMilliseconds`), `READ_CAP` (the passage lies past the `search.passageTextMaxBytes` (512 KiB) of a long text a search reads; only for an index point written before 3.20.0, which names no passage window), `PAGE_LIMIT` (past `search.passageHitsPerPage`); null with a passage or for a hit not found in a passage (`DriveContentSearchHit::PASSAGE_OMITTED_REASONS`); null without a passage also when the stored text changed since the hit's index point was written (a text derived again: no passage until the file is indexed again). The hit itself is never dropped for it |
| `isBelowCut` | list item (3.8.0) | the hit is below the quality cut (answered only with `includeBelowCut=true`, after every other hit) |
| `isQualityCutApplied`, `belowCutCount` | C3, C4 answer (3.8.0) | the quality cut ran; the hits it left out. Name hits and hits holding all words (or the phrase) always pass; a meaning-only hit needs `qualityCut.meaningMinScore` (0.37 from 3.15.5, 0.32 before) and at most `qualityCut.meaningRelativeMargin` (0.05) below the best meaning similarity of the `MEANING` hits and the hits holding every word (from 3.15.3; before, of any candidate, so a scan holding one word of the query at 0.50 cut the right file at 0.45: `DriveContentSearchService::MEANING_RELATIVE_REFERENCE_RANK_CLASSES`), and the `MEANING` hits above the cut are the closest ones: none above it is less similar than one below it (`DriveContentSearchService::markMeaningCutBySimilarity()`, 3.15.3); a hit holding some of the words needs `qualityCut.minWordCoverage` (0.5) of them and at most `qualityCut.maxWordCoverageGap` (0.25) below the best coverage |
| `scope` | C3, C4 answer (3.8.0) | where the search looked: `kind` `FOLDER` (`inFolderId`, subfolders included), `SPACE`, `ALL_SPACES` (`spaceCount` when `spaceIds` named them), `CONNECTED_DRIVE`; `driveSpaceId`, `folderNodeId`, `includesSubfolders` |
| `facets`, `recognizedFilters`, `didYouMean`; per item `furtherMatches` | release 2 (4.16.1) | answered when asked; `facets.spaces` and `facets.periods` stay reserved (null) |
| `isContentSearchAvailable` | C3, C4 answer | the content was searched; `inContent` is then in `supportedSearchFilters`, not in `unsupportedFilters` |
| `isMeaningSearchAvailable` | C3, C4 answer | the meaning part answered; false = words and names only (no embedder, or it did not answer in time) |
| `isReadByOcr` | list item (from the client release that declares it) | the passage's page was read by OCR (a scanned page without text layer, docs/operations.md › OCR): its words may hold reading errors; false when the service read the hit's text and it was no OCR; from 3.15.2 with mgamadeus/ddd-clouddrive 2.15.0 null when not known (a hit past `search.passageHitsPerPage`, whose text was not read; a name hit), with an older client false as before (the field is set to null only where the client types it nullable, `DriveSearchService::isPropertyNullable()`) |
| `meaningMatchText` | list item (from the client release that declares it) | for a picture found by its facts: the part of its machine caption (4.17) the query matched (a sentence, the visible text or a keyword; else the caption's first sentence); foreign text. The passage of such a hit: see `passage` |
| `unreadableFileCount` | C3, C4 answer (from the client release that declares it) | files in the searched scope whose content the index cannot read yet: pictures without description, tags or caption, PDFs without text that OCR did not read (marked by their text job; a PDF stored before counts once `app:drive:index:text-backfill` or a new version read it); null without the previews table |
| `skippedStages`, `searchTimings` | C3, C4 answer (from the client release that declares them) | `skippedStages`: what the answer left out (`MEANING`, `FURTHER_MATCHES`, `MEANING_SENTENCES`, `PLACE_COUNTS`, `FACETS`: `DriveSearchService::SKIPPED_STAGE_MEANING` …; from 3.16.1 `PASSAGES`: some hits come without their passage, `passageOmittedReason` `BUDGET`, `DriveSearchService::SKIPPED_STAGE_PASSAGES`; from 3.20.1 only when an item the answer shows came without its passage for the time, not for a hit not shown or shown with its description line); the ranking and the quality cut always run, empty for a complete answer. `searchTimings`: the `Server-Timing` value of the search on the answer (for hosts whose route does not pass the header on) |
| `meaningSkipped`, `meaningSkippedReason` | C3, C4 answer (from the client release that declares them) | the meaning part was skipped, the answer is by words and name: `DEADLINE` (the query vector did not come within `contentIndex.meaningDeadlineMilliseconds`, 1500 from 3.8.0; also for the same query within 30 s after such a miss) or `EMBEDDER_UNAVAILABLE` (the embedder refused or failed: every query answers by words for the next 15 s) or, from 3.15.2, `INDEX_UNAVAILABLE` (the content index failed or passed its time: the answer is by name only, `skippedStages` holds `CONTENT` and `MEANING`, `DriveQueryEmbedding::SKIPPED_REASON_INDEX_UNAVAILABLE`, `DriveSearchService::SKIPPED_STAGE_CONTENT`; an answer without content hits always says why); false / null when it answered or there is no embedder |
| `meaningPendingFileCount`; per item `isMeaningPending` | C3, C4 answer (from 3.15.2 and the client release that declares them) | hits of the page whose text passages still wait for their meaning vectors (a backlog after an upload: the file is found by meaning through its name and facts only and ranks lower than it will); one index read per page over the page's files, more only when one file's owed passages fill a read of `DriveQdrantContentIndex::OWED_MEANING_SCROLL_LIMIT` (`DriveMeaningBacklogReader::findNodeIdsWithOwedMeaningVectors()`, `DriveContentSearchService::markHitsWithOwedMeaning()`, `DriveContentSearchHit::$isMeaningPending`, `DriveContentSearchPage::$meaningPendingFileCount`; passages past `chunk.maxDensePerFile` do not count); null when the index cannot tell or the read failed |
| `contentIndexPendingFileCount`, `contentWordsPendingFileCount` | C3, C4 answer (from 3.15.3 and mgamadeus/ddd-clouddrive 2.17.0) | files of the searched spaces whose index work is owed (a NODE or CONTENT index task PENDING or RUNNING; live files only), and of them those whose words are not indexed yet (NODE task): a fresh upload not found yet is explained, also when it is not among the hits; one count over the task table (`DriveIndexTasksService::countPendingFilesOfSpaces()`, `DriveIndexPendingFileCounts`, `DriveIndexPendingFileCounts::$pendingFileCount`, `DriveIndexPendingFileCounts::$wordsPendingFileCount`); null without the task table or on a failure |

Request: `includeBelowCut=true` (C3, C4) answers the hits below the quality cut too, marked `isBelowCut`, after the
others. On C3 the folder of `inFolderId` narrows the index query itself (the points' `ancestorNodeIds`), so a folder's
files are never lost among the best points of the whole space. The names are searched first and never wait for the
index; passages of a page are read from the store in one parallel round and cut at word boundaries. From 3.16.1 that
round is bounded: each stored text is read up to `search.passageTextMaxBytes` (a ranged GET; a passage past it is
`READ_CAP`), all reads at once, and only for `search.passagesBudgetMilliseconds` (1000; the reads still running then are
cancelled, their hits come without a passage, `BUDGET`), so a slow or throttled store costs a page its passages, never
its hits or more than the budget (`DriveDocumentTextService::findTextsOfBlobsWithinDeadline()`). Before, the round
waited for the slowest whole text: 28 s for a page of large web downloads on a throttled bucket. From 3.20.0 a hit
whose index point names its passage's window reads only that window (about 1 to 4 KiB of the stored text, one ranged
GET; `DriveIndexPointPayload::hasPassageWindow()`, `DriveDocumentTextService::readPassageWindowsWithinDeadline()`)
instead of up to 512 KiB of the text's start: a page reads kilobytes, not megabytes, and `READ_CAP` no longer occurs for
it. Points written before 3.20.0 read as above until the file is indexed again. The further matches of such a hit read
its stored text within `search.furtherMatchesBudgetMilliseconds` (300); a text not read in time costs the hit its
further matches only (`skippedStages` `FURTHER_MATCHES`). From 3.20.2 those texts are read after the windows (never
beside them), for the first 5 such hits of a page; from 3.20.1 `skippedStages` names `PASSAGES` only when an item shown
came without its passage for the time.

Request: `deadlineMilliseconds` (C3, C4, 3.16.1, optional; clamped to 500 .. 120000) is the time the caller still waits
for the answer. The ranking and the quality cut run in full; passages are read until 300 ms before it
(`DriveContentSearchService::SEARCH_DEADLINE_RESERVE_MILLISECONDS`), and past it the answer leaves out the second run of a
spelling correction, further matches, matched sentences, place counts and facets (`skippedStages`). A caller with a
deadline of its own (an agent's search over several places) passes what is left of it, so it gets a ranked answer with
the passages that came in time instead of no answer. A search slower
than 1 s logs its phases (`[CloudDrive] content search took … ms: names=… embed=… index=… accept=… passages=…`).

#### 4.16.1 Release 2: places, facets, understood words, spelling, translations

New request parameters of C3 and C4 (all optional; a client release that does not declare them sends none and the
answer is as before). Every new answer field is nullable or false by default.

| Parameter | Answer |
|---|---|
| `recognizeFilters=true` | type words in the tenant languages (`search.queryLanguages`, default de, en) and English (`pdf`, `bild`, `tabellen`), patterns (`*.pdf`, `.pdf`) and time words (`heute`, `gestern`, `letzte Woche`, `this month`, `2025`) become filters (`kinds`, the changed window; never over a filter the request names itself) and leave the words: `recognizedFilters` `{elements: [{filterName, value, queryText, recognizedAs}]}` (`kinds` / `changed`; `TYPE_WORD`, `WILDCARD`, `TIME_WORD`). Without words left the request lists the filters' files, newest change first: `*.pdf` lists the PDFs, `lernkarten pdf` searches `lernkarten` in PDFs. Wildcards inside a word (`rech*`) stay words (the names match by prefix anyway) |
| `declinedRecognizedFilters=kinds:PDF,changed:…` | those filters are not applied, their words search as text |
| `autoCorrect=true`, `literalQuery=true` | without a literal hit (no hit, or only `TRANSLATED_WORDS`, `MEANING`, `SOME_WORDS` or `DESCRIPTION_WORDS`: translations of a misspelt word do not hide its correction) the service looks for a close word among the names of the searched spaces (pg_trgm word similarity on the folded names, `search.spelling.minWordSimilarity` 0.5, then at most one edit per four characters): `didYouMean`; from 3.13.0 a term of `translatedTerms` that is the query spelt right ("lernkarten" for "lernkartne": within two edits from seven letters, one from five, none below; `DriveSearchService::findSpellingOfTranslatedTerms()`) is no translation: it leaves the translations and is the correction instead of the names' word; with `autoCorrect` the answer is searched corrected (without the `translatedTerms`, which were made of the misspelt word; a correction the translations named keeps the other translations and runs with every name class) and says so: `correctedQuery`, `originalQueryHadNoHits` true — but only when the query and its translations found no file by a word (only `MEANING` hits or none; `DriveSearchOutcome::isCorrectionAllowed()`, `DriveContentSearchRun::hasWordHits()`) (a correction the translations named needs no such condition; from 3.14.0 also when the typed words found nothing of their own, only translation or meaning hits, and each has at least 7 letters: `DriveSearchOutcome::MIN_LETTERS_TO_CORRECT_OVER_TRANSLATIONS`, `DriveSearchOutcome::isLongEnoughToCorrectOverTranslations()`, `DriveContentSearchRun::hasOwnWordHits()`; "lernkatren" with "flashcards" is searched as "lernkarten", the translations beside it) and the corrected query finds a literal hit; else the correction stays `didYouMean` ("zahn" whose translation "tooth" hits is never searched as "zahl", "gewinnspiel preise" never as "gewinnspiel reise"); from 3.15.2 not even offered when a translation hit is above the cut (from 3.15.3 any one: it holds the translated term as whole words; `qualityCut.translationUnderstoodMinSimilarity` above 0 asks a similarity too, 0.5 in 3.15.2) ("zahn": tooth pictures at 0.60 are a word understood, not a typo; `DriveContentSearchRun::hasStrongTranslationHitsAboveCut()`), a correction the translations name ("lernkartne") still is. `literalQuery` searches exactly as typed (no recognition, no spelling, no translation) |
| `placeCounts=true` | `placeCounts` `{elements: [{kind, driveSpaceId, folderNodeId, count, isAtLeast}]}`: the hits above the cut of the folder (C3 with `inFolderId`), the space and all readable spaces, without their hits; a content search counts with up to 400 candidates (`isAtLeast` when reached), a name search exactly. Also `unreadableFiles` |
| `facets=true`, `timeZone=Europe/Berlin` | `facets.families` (the families of `FILE_FAMILIES`, counts above 0) and `facets.recentPeriods` (`TODAY`, `LAST_7_DAYS`, `LAST_30_DAYS`, `THIS_YEAR` from local midnight of `timeZone`, default UTC): one aggregate query over the search's files without its type and time filters (a content search with a type or time filter counts from its page run's candidates, ranked once without those filters, from 3.14.0: no second counting run); a family count keeps the time filter, a period count the type filter. The periods and the day filters (`changedSince` / `changedUntil`, `createdFrom` … `updatedTo` of a search) are whole days of `timeZone`, compared with the stored times in UTC (3.15.3, `DriveNodeListQuery::$timeZone`, `DriveNodeListQuery::buildStoredStartOfDay()`, `DriveNodeListQuery::buildStoredEndOfDay()`, `DriveNodeListQuery::findTimeZone()`; before, the day was read in UTC: a file changed at 00:10 in Berlin was not `TODAY` until 01:00) |
| `unreadable=SCANNED_PDF,PICTURE_WITHOUT_DESCRIPTION` | only those files (a PDF whose text job found no text and OCR did not read, a picture without description, tags and caption): the list of what the content search cannot read. `unreadableFiles` `{totalCount, scannedPdfCount, pictureWithoutDescriptionCount}` splits `unreadableFileCount` |
| `translatedTerms=eye\|eyes` (`|`-separated, at most 6 of 60 characters) | the host's translations of a short query (the service has no language model): searched as words and names of a lower class, `rankClass` `TRANSLATED_WORDS` (below the literal classes, above `MEANING`), `matchedBy` `TRANSLATION`, `translatedTerm` the term that found the file. A term matches whole words only (`ear` never finds `feel-fear.png`), a term of several words only a file holding all of them (`spring sale` never finds a file with `sale` alone); a term equal to the query but for case, spaces and hyphens is dropped (`E-Bike-Leasing` for `e-bike leasing`); a term that is the query spelt right is its correction (`autoCorrect` row); with `recognizeFilters` the words of a term recognised as a filter leave it ("Auge Bild" with "eye image": `Bild` is the type filter, "eye" is searched, "image" no longer; `DriveSearchService::applyQueryUnderstanding()`, from 3.13.0). Beside a file found by its name (`EXACT_NAME`, `NAME_PREFIX`) every translation hit lies below the cut (`qualityCut.translationsBesideNameHits` false); when no file matched by name or all its words, at most `qualityCut.translatedOnlyMaxHitsAboveCut` (10) stay above it, the best first. Hits holding only some of the words (`SOME_WORDS`) beside any other hit above the cut: at most `qualityCut.someWordsMaxHitsAboveCut` (5) stay above it, the best first |

Further answer fields: per item `folderNames` (the folders from the space's root down to the file's folder, one
recursive query per page), `furtherMatches` (`{elements: [{passage, page, pageKind, line, highlights}]}`: up to
`search.furtherMatchesPerHit` (3) further places of the query's words (a translation hit: its term's) in the same file,
other pages first, cut from the text the hit's passage was read from: no index query from 3.15.2, a hit found by meaning
only gets none; `DriveContentSearchService::findFurtherMatchesInText()`; from 3.20.0 a hit whose passage came from its
window reads its text for them within `search.furtherMatchesBudgetMilliseconds`, else comes without them), `meaningMatchText`
with `meaningMatchRange` `{start, length}` (the sentence of the passage closest to the query by meaning: the page's
sentences embedded in one call, at most 32, within `search.meaningMatchDeadlineMilliseconds` (300) or left out; paused
for 300 s after a call past it); past `search.enrichmentBudgetMilliseconds` (1500) of ranking the page comes without
`furtherMatches`, `meaningMatchText`, `placeCounts` and `facets` (the page's passages, further matches and sentences
do not count against it, from 3.15.0). Every search answers the header `Server-Timing` with
its stages (`docs/operations.md` › Content index › Search latency);
`isMeaningUncertain` (C3, C4): every hit above the cut was a `MEANING` hit (or a `SOME_WORDS` hit beside them) and their similarities do not stand apart
from the other meaning candidates (the best less than `qualityCut.meaningUncertainMinSpread` (0.15 from 3.15.5, 0.1 before; a share of the
best) above the fifth best, or below `qualityCut.meaningUncertainBestScoreFloor`, 0 = off; for a question of at least
`DriveContentSearchService::QUESTION_MIN_WORDS` (5) words, more of them function words than content words,
`DriveContentSearchService::isQuestionQuery()`, the fifth
best among the candidates found by meaning only: a scan holding one of its words is no noise reading; from 3.15.0;
the `MEANING` hits of every search are ordered by `meaningSimilarity` from 3.15.2, before only a question's): all of them go below the
cut, `belowCutCount` names them ("nothing certain found, N weak hits"). From 3.15.3 only while the best similarity is
below `qualityCut.meaningUncertainKeepMinSimilarity` (0.48): at or above it the hits keep the normal cut and
`isMeaningUncertain` is true beside hits above the cut (a signal: the files are close to each other), so all places
no longer hide what one space shows. From 3.15.5 below that bar the closest `MEANING` hit stays above the cut as a
guess (`qualityCut.meaningUncertainGuessHits`, 1; 0 = none as before): `isMeaningUncertain` true with one item means
"not certain: perhaps this", never a match. A screen therefore never reads `isMeaningUncertain` as "no hits": it shows the
items above the cut when there are any and says "nothing certain found" only when none is left (`belowCutCount` the
weak ones). Beside a file found by its words (name, text,
caption, translation, description) a `MEANING` hit stays above the cut only with at least
`qualityCut.meaningBesideWordsMinShare` (0.9) of the best similarity of those files; when none of them has a
similarity, only when the meaning hits stand apart as above (0 = off).

`DESCRIPTION_WORDS`: a hit whose words stand only in the description or the tags (not in the name, a passage or a
machine caption) — an AI picture whose description holds its whole generation prompt — ranks below the literal and
translated classes, by its score divided by `1 + ln(1 + description length / 200)`; it lies below the cut when the
search has name or text hits, and always when the words stand there only inside compounds (`hand` in `hand-drawn`:
the index splits words at hyphens and underscores, the check reads the description itself). A machine caption describes the picture's content and
ranks like it (`ALL_WORDS`, `matchedPart` `DESCRIPTION`) even when the description holds the word only inside a
compound: the caption's whole words decide.

A search without words (filters only, e.g. a recognised `*.pdf`) lists by type (files, folders, links), within each the
newest change first (a node never changed: its creation), then by name (before 3.10.0: by name). It is valid in
every scope (one space, a folder, all spaces): no ranking, no translation, no correction, no meaning; the answer says
`orderedBy` `MODIFIED` (from 3.14.0, `DriveSearchService::ORDERED_BY_MODIFIED`, with a client that declares it: ddd-clouddrive 2.13.1). On one
space an `orderBy` the caller gives wins (then no `orderedBy`).

Cost (reference server, 40 files, fake embedder, median of 7): 91 ms plain, 116 ms with `placeCounts` and `facets`,
133 ms with every release 2 parameter. A screen that wants the list first asks without `placeCounts` / `facets` and
asks them in a second call with `limit=1`; the list itself never waits for them.

Without the content index, or when it does not answer, the search answers by name and names `inContent` in
`unsupportedFilters` (never an error). Paging: `nextContinuation` (offset) over the fused list; deep pages cost more
(the fusion reads up to 400 candidates per ranking). The query is embedded once per request, whatever the number of
spaces, with one attempt (never a retry) and cached for 600 s per tenant, query and query prefix; the meaning part
never takes longer than its deadline. A file's text reaches the index a few seconds to minutes after its
upload (its jobs on `drive_derive` and `drive_index`). The service ranks and cuts; the client's file manager keeps that
order, the agent's search reranks its page (ddd-clouddrive, ddd-ai).

### 4.17 Machine captions of pictures (K19, K20)

A picture without description is found by what it shows once the host has captioned it: the host lists the pictures
(K19), reads each one's TILE (960 px) or PREVIEW (2048 px) through E3, asks its own vision model and writes the caption
back (K20). The service never calls a model. A caption belongs to the blob, like its previews: every file showing the
content shows it, it goes with the blob, a new version is a new blob without caption (K19 lists it again). It is kept
apart from the description people write: `text` (the caption, in the tenant's language), `keywords` (English, at most
24), `visibleText` (text the model read in the picture), `containsText`, `languageCode`, `model` (as the host names it),
`inputKind` (`TILE` or `PREVIEW`), `generatedAt`. Model output is foreign text: the service keeps valid UTF-8 only,
replaces control, text-direction and invisible characters by a space, collapses white space and caps every field
(`DriveBlobCaption::sanitize()`); readers show it as text. A second K20 of the same blob replaces the caption (another
model, another input kind): K19 with `includeCaptioned=true` and `nodeIds` gives the same pictures again for a
comparison.

The caption joins the file's FACTS point (sparse and dense, with name, path, description and tags); a hit by it answers
`matchedPart` `DESCRIPTION`, `meaningMatchText` (4.16) and the caption as passage when the file has no description or
tags. On by default; a tenant switches captions off with `contentIndex.captions.enabled` false (tenant overlay): K19
then lists nothing (`captionsOffReason`), K20 answers 409 `CAPTIONS_OFF`, and files indexed again leave their caption
out (the rows stay and count again when captions are switched back on). Without previews or their table there is no
tile and so no caption.

**The caption on the node read (from 3.17.0).** Every single-node answer (C7 and the other answers shaped like
`DriveNodeGetResponseDto`) carries the caption of the picture the file shows now as `aiDescription`:

```json
"aiDescription": {"text": "A red bicycle leans against a garden fence.", "generatedAt": "2026-12-14 09:30:00",
                  "model": "OPENAI.GPT6_LUNA", "isAiGenerated": true, "languageCode": "en"}
```

`text` is the cleaned caption, `generatedAt` when the host made it, `model` and `languageCode` as kept (null when
unknown), `isAiGenerated` always true: a reader marks it as generated and shows it as plain text, never as HTML or
markdown. It is the caption of the current version's released blob, so a new version without caption answers none.
The field is absent (or null) for a folder, a file that is no picture, a picture without caption, while captions are
off for the tenant, and without the derivatives table (it reads the stored caption row only, no schema change); a
failing read leaves the field out, never the answer. List answers (C1, C3, C4, …) never carry it (no extra read per
row). The node is read under the caller's rights first: a reader without them gets 404 and no caption. The field needs
a client release that declares it (ddd-clouddrive 2.22.0) in the service image AND on the host: the service sets it only
where its installed `DriveNodeGetResponseDto` declares it, so the 3.17.0 image (client 2.17.0) never sent it; from
3.17.1 the image installs 2.22.1, and a host on an older client drops it. Captions made before 3.17.0 are read as they
are (same stored row, no backfill).

### 4.18 The malware scan runs after the write; the provider's verdict of a copy (F5 `providerMalwareScanMaxBytes`)

**After the write.** A write answers when the file is written, not when it is scanned: F5 and F7 without
`scanWaitSeconds` send the ingest (type policy, malware scan) to the ingest consumers (`asyncIngest`, multi-tenant
always). Until the ingest released the version the file is PENDING: listed as being checked, no content for anyone
(E1–E3, D4, the working copies, the archives). A refusal (BLOCKED: malware, the type policy, `SCAN_TOO_LARGE`) is
known only afterwards, through the feed's `BLOCKED` event (J1, 3.3), which the client hands to the agent that wrote
the version and to the host's report to the owner. `scanWaitSeconds` stays for callers that must wait; the client
(ddd-clouddrive) sends it on no path into the drive any more.

**The provider's verdict.** A copy from a connected drive whose provider checks files for malware itself (Google
Drive: files up to 100 MB; the provider adapter declares it in the client) is not scanned by us. The client sends
F5 with `providerMalwareScanMaxBytes` (the declared limit, capped by L2 `providerScanVerdictMaxFileBytes`),
`fileWrite.origin` IMPORT and `fileWrite.importProvider`. The write keeps the claim on its PENDING blob
(`stateReasonCode` `PROVIDER_SCAN_CLAIMED`, the claim in `stateReason`; existing columns, no schema step); the ingest
decides it from what it measures itself:

- the stored object is at most the claimed limit and at most 100 MiB (`DriveProviderMalwareScansService::MAX_FILE_BYTES`,
  whatever a host claims);
- it is no archive and no container that can carry encrypted content (zip, 7z, rar, tar, gz, … by the type libmagic
  reads from its first 64 KiB, the type it would store, the declared type, or the name's extension;
  `DriveProviderMalwareScansService::ARCHIVE_CONTENT_TYPES`, `ARCHIVE_FILE_EXTENSIONS`);
- the space's type policy runs as for every file; a folder without `scan` (`work/`) releases as before, and the claim
  is dropped there.

Accepted: RELEASED without our scan and without a scan record (`scanLimitBytes` null, so the blob is never reused by
SHA-256 for another write), `stateReasonCode` `PROVIDER_SCANNED` and the provider in `stateReason`; D5 answers
`scanVerdictOrigin` `PROVIDER`. The passes that scan releases without a scan record (a move out of `work/`, the
maintenance's `scanReleasedBlobsWithoutScanRecord()`) leave such a blob alone; a G6 / F7 copy of it into another
space is scanned there, a rescan (D3) scans it. Refused (larger, an archive, a claim lost on the way): the claim is
dropped and our scan runs as for every write. F7, G6, I10 and K11 never carry a claim. A service before this release
ignores the field and scans; the client claims only when L2 announces `providerScanVerdictEnabled`.

