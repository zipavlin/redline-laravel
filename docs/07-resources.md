# Resources - Redline API Reference

The HTTP API exposed by the `zipavlin/redline` Laravel package. Every route below is
defined in `routes/api.php`; this chapter is the drift-check twin of the query-grammar
docblock on `Zipavlin\Redline\Http\Query\QuerySchema` and of the controllers in
`src/Http/Controllers/Api/`. If a statement here disagrees with the code, the code wins -
and the docblock should be regenerated from `QuerySchema` rather than hand-patched.

## Overview

### Base path and versioning

All routes are registered under a single prefix:

```
/{redline.path}/api
```

`redline.path` comes from `config('redline.path')` (default `redline`), so the default
base path is `/redline/api`. There is **no versioned URL prefix** and no `Accept`-based
API versioning. The bootstrap endpoint returns a `version` field (currently the constant
`5`) - that is the capability-manifest version, not the package version. The composer
package version is used only for asset cache-busting (`RedlineServiceProvider::getVersion()`
via Composer InstalledVersions), never in the URL.

### Authentication contract (summary)

See [Authentication](05-authentication.md) for the full contract; the essentials:

- Same-origin browser clients authenticate with the **HttpOnly `redline_token` cookie**
  (JWT, HS256, secret = `config('app.key')`). State-changing cookie-authenticated requests
  must echo the non-HttpOnly `redline_csrf` cookie in the **`X-Redline-CSRF`** header
  (double-submit CSRF). Cookie and header names are configurable and reported by bootstrap
  (`csrf.cookie` / `csrf.header`).
- Cross-origin clients (e.g. a widget embedded on a third-party origin) send
  `Authorization: Bearer <jwt>` and **skip CSRF**. Bearer takes precedence when both are
  present.
- JWT invalidation: every JWT carries `ver` (the user's `token_version`); logout, password
  change, and admin password reset bump `token_version`, rejecting all previously issued
  tokens.
- **Guest role**: a signed-in `guest` sees and writes only its own reports (the action layer
  forces the scope); there is no login-less submission path.

### Rate limiters

| Limiter | Default | Applies to | Config |
|---|---|---|---|
| `redline-auth` | 10/min per IP | `auth/register`, `auth/login`, `auth/verify`, `auth/forgot-password`, `auth/reset-password` | `REDLINE_AUTH_THROTTLE` |
| `redline-bootstrap` | 120/min per IP | `bootstrap` | `REDLINE_BOOTSTRAP_THROTTLE` |

All protected routes (`auth/me`, `auth/refresh`, `auth` DELETE, and everything under
Reports/Users) are **not** rate-limited. Exceeding a limit returns HTTP 429 with a
`Retry-After` header.

### Protected-route middleware

Every protected route runs `RedlineApiAuth` (JWT verification + user resolution) and
`RedlineCsrf` (double-submit check on state-changing cookie-authenticated requests).
`RedlineApiAuth` sets `redline_auth_source` to `'bearer'` or `'cookie'` so the CSRF
middleware can enforce the rule "cookie auth ⇒ CSRF required, bearer auth ⇒ skipped".

## Authentication endpoints

Auth public endpoints are rate-limited by `redline-auth`. Response cookies: success on
register/login/verify/refresh sets the HttpOnly `redline_token` cookie plus the readable
`redline_csrf` cookie; `DELETE auth` expires both.

### `POST /auth/register`

```
POST /{redline.path}/api/auth/register
```

Create an account. Which fields are required/optional is **provider-defined** - the
provider's `validate()` runs on the whole payload; the authoritative field list is exposed
by bootstrap as `capabilities.auth.fields`. With the default `OpenAuthProvider` the
payload is roughly `{ name, email, password, role }`; with `REDLINE_AUTH_ALLOW_SELF_ADMIN`
left at `false`, `role: admin` is rejected for public registration.

Responses:

- `201` - `{ "user": { ... } }` plus auth cookies. If the provider requires approval or
  email verification the account is created as `pending` instead and the response is:
- `202` - `{ "errors": ["..."], "pending": true }` (account created but not yet active;
  e.g. "Registration submitted, awaiting approval.").
- `403` - `{ "errors": ["Registration not allowed."] }` when the provider's
  `canRegister()` is false.
- `422` - `{ "errors": { "<field>": ["..."] } }` provider validation failures.

### `POST /auth/login`

```
POST /{redline.path}/api/auth/login
```

Body: `{ "email": string, "password": string }`, optional `"remember": bool` (alias
`"remember_me"`). Remembered sessions use `REDLINE_AUTH_REMEMBER_TOKEN` TTL (default
2592000 s); normal sessions use `REDLINE_AUTH_TOKEN` (default 3600 s).

Responses:

- `200` - `{ "user": { ... } }` plus auth cookies.
- `202` - `{ "errors": ["..."], "pending": true }` when the account is still pending
  approval.
- `403` - `{ "errors": ["..."], "error": "unauthenticated" }` on bad credentials; providers themselves report
  authentication denials with code 403 (contract v3: a browser fetch never receives a 401); a provider that
  disallows login (`canLogin()` false → 403) is a plain policy refusal without the marker; pending stays the
  202 + `pending: true` envelope.
- `422` - validation errors for `email` / `password`.

### `GET /auth/verify`

```
GET /{redline.path}/api/auth/verify?signature=...&expires=...
```

Email-verification link. The **signed URL** is validated inside the controller via
`$request->hasValidSignature()` (not the `signed` middleware) so a browser following an
invalid/expired link gets a friendly HTML page instead of Laravel's 403. API clients
(requesting JSON via `Accept`) get the JSON envelope:

- `200` - `{ "user": { ... } }` plus auth cookies (account activated).
- `422` - `{ "errors": ["Invalid or expired verification link."] }`.
- `404` - `{ "errors": ["Verification not supported by this provider."] }`.

### `POST /auth/forgot-password`

```
POST /{redline.path}/api/auth/forgot-password
```

Body: `{ "email": string }`. Emails a signed reset link (valid 1 hour) pointing at the
dashboard reset page. **Always returns `200` `{ "ok": true }`** whether or not the email
exists - no account enumeration.

### `POST /auth/reset-password`

```
POST /{redline.path}/api/auth/reset-password?signature=...&expires=...
```

Protected by the `signed` middleware. Body: `{ "email": string, "password": string }`
(`password` min 8). Sets the new password and bumps `token_version` (invalidating all
outstanding JWTs).

- `200` - `{ "ok": true }`.
- `422` - `{ "errors": ["Invalid or expired reset link."] }` or validation errors.
- `403` - invalid/expired signature (Laravel's signed-middleware failure).

### `DELETE /auth` (protected)

```
DELETE /{redline.path}/api/auth
```

Logout. Bumps `token_version` (all outstanding JWTs become invalid) and expires both the
`redline_token` and `redline_csrf` cookies with their original attributes.

- `200` - `{ "message": "Logged out." }`

### `GET /auth/me` (protected)

```
GET /{redline.path}/api/auth/me
```

- `200` - `{ "user": { ... } }` (full user model; `password` / `token_version` always
  hidden) with valid credentials - or `{ "user": null }` when NO credentials are presented at all
  (contract v3: the signed-out widget probe completes anonymously; a presented-but-invalid
  credential answers `403` `{"message": "Unauthenticated.", "error": "unauthenticated"}`).

### `GET /auth/refresh` (protected)

```
GET /{redline.path}/api/auth/refresh
```

Issues a fresh token (and cookies). The `remember` flag is read from the signature-verified
JWT payload attached by `RedlineApiAuth` - never from client input.

- `200` - `{ "user": { ... } }` plus refreshed auth cookies.

## Reports

All report routes are protected. Route names: only the auth routes and `bootstrap` carry
`->name()`; the resource routes below are unnamed in `routes/api.php`.

| Method | Path | Controller action | Gate |
|---|---|---|---|
| GET | `/report/aggregate` | `ReportController@aggregate` | LIST |
| GET | `/report` | `ReportController@index` | LIST |
| POST | `/report` | `ReportController@store` | CREATE |
| GET | `/report/{report}` | `ReportController@show` | VIEW |
| PATCH | `/report/{report}` | `ReportController@update` | EDIT (author only) |
| DELETE | `/report/{report}` | `ReportController@destroy` | DELETE (own or admin) |
| POST | `/report/{report}/restore` | `ReportController@restore` | DELETE (own or admin) |
| POST | `/report/{report}/move` | `ReportController@move` | `move_pin` (own or developer+) |
| PATCH | `/report/{report}/status` | `ReportController@status` | `set_status` + transition rules |
| PATCH | `/report/{report}/priority` | `ReportController@priority` | `assign_priority` (own or developer+) |
| PATCH | `/report/{report}/due_at` | `ReportController@dueAt` | `assign_due_at` (own or developer+) |
| POST | `/report/{report}/member` | `MemberController@store` | `assign_members` (own or developer+) |
| DELETE | `/report/{report}/member` | `MemberController@destroy` | `assign_members` (own or developer+) or self-removal (named predicate) |
| GET | `/report/{report}/comment` | `CommentController@index` | LIST |
| POST | `/report/{report}/comment` | `CommentController@store` | CREATE (+ `comments` feature) |
| PATCH | `/report/{report}/comment/{comment}` | `CommentController@update` | EDIT (author only) |
| DELETE | `/report/{report}/comment/{comment}` | `CommentController@destroy` | DELETE (own or admin) |
| GET | `/report/{report}/screenshot` | `ScreenshotController@show` | VIEW |
| POST | `/report/{report}/screenshot` | `ScreenshotController@store` | `attach_media` (own or developer+) (+ `screenshots` feature) |
| GET | `/report/{report}/screenshot/{screenshot}/binary` | `ScreenshotController@binary` | VIEW + parent check |
| GET | `/report/{report}/video` | `VideoController@show` | VIEW |
| POST | `/report/{report}/video` | `VideoController@store` | `attach_media` (own or developer+) (+ `videos` feature) |
| GET | `/report/{report}/video/{video}/binary` | `VideoController@binary` | VIEW + parent check |

Gates come from `Zipavlin\Redline\Support\Abilities`: the fine-grained report cells
(`set_status`, `move_pin`, `attach_media`, `assign_priority`, `assign_due_at`,
`assign_members`) and the named predicates are consulted directly, and the coarse
`Operation` gates (`LIST`/`VIEW`/`CREATE`/`EDIT`/`DELETE`) come from
`Zipavlin\Redline\Models\User::can()`. `UPDATE` remains the facade rollup of the six
report write cells: developer/admin **or** the report's author; `EDIT` = author only;
`DELETE` = admin or author; `LIST`/`VIEW`/`CREATE` = any approved role, with the guest's
`LIST`/`VIEW` forced to its own rows. An archived report resolves on every report route
but refuses every write with `403` through `Abilities::isWritable()`; archive and restore
are the only state changes it still accepts. `{report}`, `{comment}`, `{screenshot}`, `{video}` are UUIDs;
nested-child routes also verify the child belongs to the parent report (mismatch → 404).

### `GET /report` and `GET /report/aggregate`

Grammar-driven collection endpoints - see [Query grammar](#query-grammar). Every role but the
guest sees **all** reports (no ownership scoping); the guest is forced to its own, and
`filter[mine]=1` narrows any other caller to their own. Archived reports are excluded
from both endpoints by default; `filter[archived]=1` lists only them. `index` accepts
`filter[]`, `include[]`, `sort[]`, `paginate[]`; `aggregate` accepts `filter[]`,
`aggregate[]`, `group_by[]`.

> The `system` include is developer-only (`Abilities::canViewSystem()`), and
> `browser.user_agent` is stripped from it regardless of role - a privacy rule
> independent of `include[]`. Reporters get no `system` key at all: the include is
> silently omitted for them, never a 403.

### `POST /report`

```
POST /{redline.path}/api/report
```

Submit a new report. The route is protected like every other one - there is no tokenless
submission path (see [Overview](#overview)).

Validation (all fields optional unless marked):

| Field | Rules |
|---|---|
| `url` | required, string, max 2048 |
| `location` | required, string, max 255 |
| `body` | required, string (rich HTML; sanitized against an allowlist on write) |
| `pin` | nullable array |
| `pin.x` | nullable numeric 0–100 |
| `pin.y` | nullable numeric 0–100 |
| `pin.prefer_selector` | nullable boolean |
| `pin.scroll_x` / `pin.scroll_y` | nullable numeric |
| `element` | nullable string |
| `system` | nullable array - an **object of named sections**, not a list (a list of values is a 422; `system: {}` is accepted as "no system data") |
| `priority` | optional; `low`\|`normal`\|`high`\|`critical` (default `normal`, unknown enum value 422) |
| `due_at` | optional; any RFC3339 timestamp, normalized to UTC server-side (`null`/omitted → no deadline) |

`system` is a map of named sections describing the environment a report was
filed from. The widget contributes `browser` (name, version, viewport,
device pixel ratio) and `os` (name, version); the backend derives a `server`
section itself - the reported page's route and controller, written only when
the report's own `url` matches the app's host (see
[Configuration](03-configuration.md#report-system-data) for exactly when the
section is omitted); anything else is a host-provided section. Unknown
sections are sanitised within a size/count budget rather than rejected:
oversized or malformed content is dropped with a logged warning while the
report still files. A client-sent `server` section is discarded - the
backend owns and rewrites it.

The report is created with `status: new` and attributed to the authenticated user. `body` is HTML-sanitized server-side (allowlist: `p,br,strong,em,s,a,
ul,ol,li`, plus a `span` carrying only the TipTap mention attributes
`data-type|data-id|data-label|data-mention-suggestion-char|class`; safe link schemes,
`target=_blank`). Developers/admins (except the reporter)
are emailed a new-report notification when a mailer is configured; the mail send is
best-effort and never fails the request.

- `201` - `{ "id", "status", "priority", "due_at", "created_at", ... }` the fresh report (full model).
  `priority` is the submitted value, or `"normal"` when omitted; `due_at` is the deadline
  normalized to UTC, or `null` when omitted.

### `GET /report/{report}`

Single report, shaped by `include[]` (`filter`/`sort`/`paginate`/`aggregate` are **not**
accepted here - sending them is a 422).

Side effect: when a **developer** (developer or admin) views a report whose status is
`new`, it is automatically advanced to `noticed` (`Abilities::shouldAutoAcknowledge()`).

- `200` - the report resource.

### `PATCH /report/{report}`

Update **body text only**, author only - developers/admins must not rewrite someone
else's body.

- `200` - the updated report. `403` if not the author.

### `DELETE /report/{report}`

Archive the report, own or admin. The row stays, marked by `deleted_at`; its comments,
members, media and events stay readable on every direct read, and nothing is removed
from disk. The report leaves the lists, aggregates and status counts - the MCP
`report_list` included - until `filter[archived]=1` asks for it.

- `204` No Content. Repeating the call is a `204` no-op.

Removing a report for good is `php artisan redline:purge {report}` - CLI only, never a
route. See [Commands](08-commands.md).

### `POST /report/{report}/restore`

Return an archived report to the working list. The gate is the archive's own (`DELETE`:
own or admin), and the call takes no body.

- `200` - the fresh report, with `deleted_at` `null`.
- Restoring a live report is a `200` no-op.
- Until it is restored, an archived report refuses every other write with `403`.

### `POST /report/{report}/move`

Relocate the pin. The `move_pin` cell: own or developer+.

| Field | Rules |
|---|---|
| `x`, `y` | required numeric |
| `scroll_x`, `scroll_y` | nullable numeric |
| `prefer_selector` | nullable boolean |

Replaces the report's whole `pin` object.

- `200` - the updated report.

### `PATCH /report/{report}/status`

Change status. The `set_status` cell lets owners and developers through; the transition
is then constrained by role **and** the lifecycle chain - see [Status lifecycle](#status-lifecycle).
Body: `{ "status": "new"|"noticed"|"progress"|"resolved"|"done" }`.

Side effect: the developer **Claim** action (`noticed -> progress`) records the acting
user as a member (additive + idempotent - claiming again adds no duplicate). The author is
never added, and an ineligible (pending/guest) actor is skipped; the assignment is
best-effort and never fails the status change. Any other transition (including a reopen
`resolved -> progress`) touches no members.

- `200` - the updated report **plus** a `members` array (`[{ id, name, initials }]`, the
  same author-excluded projection the member endpoints return).
- `403` - `"Invalid status transition."` when the role/lifecycle disallows it.
- `422` - invalid status value.

### `PATCH /report/{report}/priority`

Set priority. The `assign_priority` cell lets owners and developers through; unlike
status there is **no** transition graph - any of `low|normal|high|critical` is settable
at any time. Body:
`{ "priority": "low"|"normal"|"high"|"critical" }`.

- `200` - the updated report.
- `403` - caller is neither developer+ nor the report owner.
- `422` - missing or unknown enum value.

### `PATCH /report/{report}/due_at`

Set or clear the triage deadline. The `assign_due_at` cell lets owners and developers
through (the same scope `assign_priority` uses). Body: `{ "due_at": <RFC3339> | null }`.

| Field | Rules |
|---|---|
| `due_at` | required key; a valid date, or explicit `null` to clear |

An accepted timestamp is normalized to UTC before it is stored, so the wire may carry any
offset. It is stored as UTC and serialized as the true UTC instant regardless of the host
application's timezone. The key must be present (an absent `due_at` is a `422`); an explicit
`null` clears an existing deadline. Unlike status there is no transition graph - unlike
priority there is no default, so an unset deadline stays `null`.

- `200` - the updated report. `due_at` is the normalized UTC instant, or `null` when cleared.
- `403` - caller is neither developer+ nor the report owner.
- `422` - `due_at` is absent or is not a valid date.

### `POST/DELETE /report/{report}/member`

```
POST   /{redline.path}/api/report/{report}/member
DELETE /{redline.path}/api/report/{report}/member
```

Body: `{ "user_ids": ["<uuid>", ...] }` - required, array, **1..100** ids (each a string
up to 255 chars). `POST` is gated strictly by the report's `assign_members` cell
(developer/admin or the report's author); `DELETE` allows that cell **or** the named
self-removal predicate (`Abilities::isSelfRemoval`) - an eligible (approved, non-guest)
caller removing exactly themselves by passing only their own id; everyone else, and any
other id list, gets `403`.

- **The report's author is never a member** - the author is the `author` relation, while
  `members` holds additional collaborators. An author id sent to `POST` is dropped like an
  already-existing pair (no-op, **not** `422`), and the returned `members` list never
  contains the author. Migration `0008` removes historical author rows.
- `POST` is **additive + idempotent** (`syncWithoutDetaching`): only pairs that do not
  already exist are created, so re-posting the same list is a no-op, not a `409`.
- `DELETE` is idempotent (`detach`): removing a pair that does not exist is a no-op.
- Both return `200` with `{ "members": [ { "id", "name", "initials" }, ... ] }` - the
  report's **full current list** (author excluded), sorted by `name` then `id` (a total
  order), so the client never has to refetch or reconcile.
- Unknown ids, **pending** users, and **guest** users are not eligible -> `422`
  (`"One or more user ids are unknown."`). `DELETE` does not validate existence - an
  unknown id is simply a no-op.

### Comments

The four gates are the map's `comment` cells - `list`, `create`, `edit_body` (own only)
and `delete` (own, or admin for any) - so HTTP and MCP share one rule.

- `GET /report/{report}/comment` - all comments for the report, oldest first
  (`orderBy('created_at')` asc), each with its `author` relation loaded. Plain array
  response (no envelope).
- `POST /report/{report}/comment` - `{ "body": string }` (HTML-sanitized). `201` with the
  comment (author relation loaded). Gated by the `comments` feature flag.
- `PATCH /report/{report}/comment/{comment}` - `{ "body": string }`, **author only**.
- `DELETE /report/{report}/comment/{comment}` - own or admin. `204` No Content.

### Screenshots

- `GET /report/{report}/screenshot` - the report's screenshot row, or
  `404` `{ "message": "Screenshot not found." }`.
- `POST /report/{report}/screenshot` - upload **PNG, max 5 MB** (multipart field
  `screenshot`; validation `mimes:png`, `max:5120` KB). **One media per report**:
  a second upload returns `409` `{ "message": "Screenshot already exists for this report." }`.
  The file is stored as `{uuid}.png` and the screenshot row carries the report's `id`
  (`Str::orderedUuid()`). `201` with the screenshot row.
- `GET /report/{report}/screenshot/{screenshot}/binary` - serves the stored file bytes
  (`BinaryFileResponse`). **Media is only ever served through this route**; no public
  storage URL is exposed. 404 if the screenshot belongs to a different report.

### Videos

- `GET /report/{report}/video` - the report's video row, or
  `404` `{ "message": "Video not found." }`.
- `POST /report/{report}/video` - upload video **max 50 MB** (multipart field `video`;
  validation `file`, `max:51200` KB). **One media per report**: a second upload returns
  `409` `{ "message": "Video already exists for this report." }`. The stored extension is
  derived from the MIME type: `video/mp4`, `video/quicktime`, `video/x-m4v` → `mp4`,
  anything else → `webm`; the file is stored as `{uuid}.{ext}`. `201` with the video row.
- `GET /report/{report}/video/{video}/binary` - serves the stored file bytes. 404 if the
  video belongs to a different report.

> There is no generic file-upload endpoint; only screenshots and videos have
> endpoints in `routes/api.php`.

## Users

Every user endpoint except the list consults the ability map's user cells -
`user.view` for the reads (`aggregate`, `show`), `user.manage` for the writes,
approve and reset-password - which are admin-only (non-admin → `403`
`"Admin access required."`). The one exception is `GET /user`, the `user.list`
cell: available to **any approved caller** (the widget's member picker needs
it). PII stays behind explicit `include[]` there - the base row is
`id`/`status`/`created_at`.

| Method | Path | Action | Notes |
|---|---|---|---|
| GET | `/user/aggregate` | `UserController@aggregate` | tab counts |
| GET | `/user` | `UserController@index` | grammar-driven list |
| POST | `/user` | `UserController@store` | create user (admin) |
| GET | `/user/{user}` | `UserController@show` | single user, include-shaped |
| PATCH | `/user/{user}` | `UserController@update` | edit name/email/role/status |
| DELETE | `/user/{user}` | `UserController@destroy` | delete user |
| POST | `/user/{user}/approve` | `UserController@approve` | approve pending registration |
| POST | `/user/{user}/reset-password` | `UserController@resetPassword` | force password reset |

- `GET /user` - grammar-driven (`filter[]`, `include[]`, `sort[]`, `paginate[]`);
  available to any authenticated user (list only); see
  [Query grammar](#query-grammar) for the user whitelist.
- `GET /user/aggregate` - tab counts, e.g. the frontend sends
  `?aggregate[status:count]=approved,pending&filter[search]=...&filter[role]=...`.
  Accepts `filter[]` + `aggregate[]` only.
- `POST /user` - `{ "name", "email", "role" }` (`role` ∈ `reporter|developer|admin`),
  `"password"` optional **only if a mailer is configured** (a signed set-password
  invitation email is sent instead); without a mailer `password` is required (min 8).
  `201` returns the user row plus `invitation_sent` (bool) and `invitation_error`
  (`"mail_not_configured"` | `"send_failed"` | null). A failed mail never fails the
  request; the user is still created with `status: approved`.
- `PATCH /user/{user}` - partial update of `name`, `email`, `role`, `status`
  (`approved|pending`). Approving a pending user emails a `RegistrationApprovedMail`.
- `DELETE /user/{user}` - `204`. Cannot delete the **last remaining admin** (422). The
  user's `redline_members` rows are removed by the foreign key's `ON DELETE CASCADE`.
- `POST /user/{user}/approve` - sets `status: approved`; emails approval notification
  when the user was pending.
- `POST /user/{user}/reset-password` - `{ "password": string (min 8) }`; bumps the
  user's `token_version` (all their JWTs die). `200` `{ "ok": true }`.

Guards: `update`/`destroy` refuse to demote or deactivate the last remaining admin
(`422 "Cannot demote or deactivate the last remaining admin."`). All admin
user-management actions write a `redline.audit` log line (action, actor, target, IP).

## Bootstrap

```
GET /{redline.path}/api/bootstrap
```

Public - **no auth, no CSRF** - and rate-limited by `redline-bootstrap`. The widget and
dashboard fetch it at mount (before any login exists) to learn which features and auth
capabilities are enabled. No secrets or request data: only capability flags and config
names.

Response (`200`):

```json
{
  "version": 4,
  "features": ["screenshots", "videos", "comments", "mcp", "walkthrough", "diagnostics"],
  "capabilities": {
    "auth": {
      "can_login": true,
      "login_mode": "credentials",
      "can_register": true,
      "fields": ["name", "email", "password", "role"],
      "can_select_role": true,
      "requires_approval": false,
      "requires_email_verification": false
    },
    "mail": {
      "configured": false
    }
  },
  "csrf": {
    "cookie": "redline_csrf",
    "header": "X-Redline-CSRF"
  }
}
```

Field semantics:

- `version` - capability-manifest version (constant `5`).
- `features` - enabled feature names: only the values listed in
  `REDLINE_FEATURES` / `config('redline.features')` (all seven are off unless
  listed). The widget hides the corresponding capture modes.
- `capabilities.auth.*` - flags from the active `AuthProvider`: whether login and public
  registration are allowed, the login transport (`login_mode`, `session` for
  `LaravelAuthProvider`), the registration form fields (`fields`), whether the caller
  can pick their own role (`can_select_role`), whether new accounts wait for admin
  approval (`requires_approval`), whether email verification is required
  (`requires_email_verification`). The frontend derives the identity modal and login/register
  forms from these - **not** from element attributes.
- `capabilities.mail.configured` - true only when the default mailer is a real transport
  (not `log`/`array`/`null`); gates whether password invitations can be sent.
- `csrf` - the actual cookie name and header name to use for double-submit CSRF, so
  clients never hard-code them.

## Query grammar

The canonical reference is the docblock on `Zipavlin\Redline\Http\Query\QuerySchema`
(lines 5–112); the text below reproduces it and pins the per-resource whitelists. Every
collection endpoint accepts the same parameter groups. The shape is always
`<group>[<target>[:<operator>]]=<value>`, where `<target>` is an attribute, a
relationship, or `relationship.attribute`. Omitting `:<operator>` means equality.

```http
GET /redline/api/report
  ?filter[status]=unresolved              # eq (default operator)
  &filter[body:like]=There is a bug       # value needs no escaping
  &filter[created_at:from]=2026-05-01     # inclusive lower bound
  &filter[created_at:to]=2026-07-31       # inclusive upper bound
  &filter[author]=<uuid>                  # bare relationship == its primary key
  &filter[author.id:in]=<uuid>,<uuid>     # comma-separated OR
  &filter[author.name:like]=Zig           # relation attribute - delegates to the
                                          #   related resource's OWN schema (see
                                          #   FilterField::$relatedSchema); NOT every
                                          #   column is reachable this way -
                                          #   filter[author.email:like] 422s
  &filter[comments:exists]=1              # relationship existence - 1/true or 0/false
                                          #   only, anything else 422s
  &include[]=pin
  &include[author]=id,name,initials       # relationship, explicit field list
  &include[]=comments:count               # projection -> comments_count
  &include[]=screenshot:exists            # projection -> screenshot_exists
  &sort[created_at]=desc                  # repeatable; key order = precedence
  &paginate[per_page]=16                  # omit entirely for every matching row
  &paginate[page]=1
```

### Groups

| Group | Meaning |
|---|---|
| `filter` | Constrain rows. Whitelisted per resource (`Report::querySchema()`). |
| `include` | Add attributes/relationships to **every** row. This is how the widget and dashboard get different payloads from one endpoint - the widget asks for `pin,element`, the dashboard for `comments:count,screenshot:exists`. There is no implicit per-client mode. Base row is always `id`, `status`, `created_at` (plus any resource-specific base fields such as report `priority`, `due_at` and `deleted_at` - `null` while live); everything else - including `body` and `author` - is include-gated, same as any other field. |
| `sort` | `sort[<attribute>]=asc\|desc`. Repeat for multi-key; first key wins ties. Falls back to the resource's `$defaultSort` when omitted. |
| `paginate` | `paginate[per_page]` and `paginate[page]`. Omitting `per_page` **entirely** returns every matching row (bounded only by the optional `config('redline.api.max_rows')` ceiling, off by default) - an EXPLICIT `per_page` is still capped at 100. |

### Operators

| Group | Operators |
|---|---|
| `filter[]` | `eq` \| `not` \| `like` \| `in` \| `not_in` \| `from` \| `to` \| `gt` \| `gte` \| `lt` \| `lte` \| `null` \| `not_null` \| `exists` (relationship existence) |
| `include[]` | (bare) \| `count` (→ `<target>_count`) \| `exists` (→ `<target>_exists`) |
| `aggregate[]` | `count` \| `unique` |

Per-field operator surfaces (from `QueryOperator`): string targets get
`eq/not/like/in/not_in/null/not_null`; date targets add the range operators
`from/to/gt/gte/lt/lte`; relation targets get `eq/not/in/not_in/exists`; boolean-style
targets get `eq/not/null/not_null`. Sending an operator a field does not support is a 422.

### Status groups vs concrete statuses

The one subtle rule. `filter[status]` accepts either a **group** or a **concrete status**:

| Value | Expands to |
|---|---|
| `unresolved` | every open status - `new`, `noticed`, `progress` |
| `resolved` | every closed status - `resolved`, `done` |
| `done` | exactly `done` |

So `filter[status]=resolved` is a superset of `filter[status]=done`. Groups are named in
`Status::openValues()` / `Status::closedValues()`; concrete values in the `Status` enum.
Group expansion also applies inside `filter[status:in]=unresolved,resolved` and to
`aggregate[status:count]=unresolved,resolved` bucket keys. An unknown status or group
value is a 422 (`"Unknown status or status group [x]."`), never silently ignored.

### Aggregates live on their own endpoint

```
GET /redline/api/report/aggregate
  ?aggregate[status:count]=unresolved,resolved
  &aggregate[location:count]                     # count per distinct value
  &aggregate[author:unique]                      # distinct value set, not a scalar
  &filter[...]                                   # same filter grammar
  &group_by[]=status                             # nest a grouped-count by a 2nd column
```

Deliberately **not** a parameter on `index()`, for two reasons:

1. `index()`'s response type stays invariant, which generated clients depend on.
2. Aggregates often need *different* filters than the rows - the report tab counts must
   ignore `filter[status]` so tabs don't jump as you switch them. A separate request
   expresses that by simply omitting the filter.

`group_by[]` only affects the grouped-count form (a `count` with no explicit value list) -
it nests the result by a second column instead of one flat total per value.
`?aggregate[location:count]&group_by[]=status` returns
`{ "location": { "count": { "/a": { "new": 1, "resolved": 1 }, "/b": { "new": 1 } } } }`,
e.g. for a per-page status breakdown. Only **one** `group_by` column is supported (422
otherwise), and it must itself be a valid plain-column aggregate target.

### Response envelopes

```
index      { "data": [...], "meta": { "total" } }                              - unpaginated
           { "data": [...], "meta": { "total", "per_page", "current_page", "last_page" } } - paginated
show       { ...resource }
aggregate  { "<target>": { "<operator>": <scalar|object|array> } }
```

Unpaginated `meta` is just `{ "total" }` - no per_page/current_page/last_page, since there
is no pagination to describe. When `config('redline.api.max_rows')` is set, `meta.total`
still reflects the full filtered count while `data` is truncated.

### Error semantics

Unknown or non-whitelisted group/target/operator → **422**. Params are never silently
ignored; that is what makes this grammar safe to generate clients from. A group excluded
via `ResourceQuery::use()` 422s the same way if the caller sends it anyway (e.g. `filter[]`
on `show()`, `include[]` on `aggregate()`). All violations in one request are collected
into a single 422 (never failing on the first).

### Known bounds

- **One constraint per (target, operator) pair** - `filter[status]=a&filter[status]=b`
  keeps only the last. Use `:in` for OR and `:from`/`:to` for ranges.
- **No cross-target OR**: `filter[screenshot:exists]=1&filter[video:exists]=1` means
  "has both", not "has either" (two `filter[]`s are always AND-combined).
- `:exists` accepts only `1`/`true` (has) or `0`/`false` (doesn't have); anything else 422s
  rather than silently matching neither.

### Report resource whitelist (`Report::querySchema()`)

Filters:

| Target | Operators | Notes |
|---|---|---|
| `status` | string set (`eq`,`not`,`like`,`in`,`not_in`,`null`,`not_null`) | group or concrete value; group expansion at parse time |
| `priority` | string set (`eq`,`not`,`like`,`in`,`not_in`,`null`,`not_null`) | concrete values only (`low`,`normal`,`high`,`critical`) - no value groups; unknown value 422 |
| `due_at` | date set (`eq`,`not`,`like`,`from`,`to`,`gt`,`gte`,`lt`,`lte`,`null`,`not_null`) | raw deadline column, stored UTC. `filter[due_at:null]=1` is the "no deadline" query; `:from`/`:to` are inclusive bounds |
| `due` | `eq` only | virtual deadline state. `overdue` (deadline `< now`) and `due_soon` (deadline in `[now, now+24h)`) are **open reports only** - a resolved/done report's stale deadline never matches. `none` is the undated state (`whereNull('due_at')`) and is deliberately **not** status-scoped: it matches a report of any status that has no deadline. Any other value 422 |
| `body` | string set | column filter |
| `url` | string set | column filter |
| `created_at` | date set (adds `from`,`to`,`gt`,`gte`,`lt`,`lte`) | inclusive bounds |
| `location` | string set | column filter |
| `author` | relation set (`eq`,`not`,`in`,`not_in`,`exists`) | bare = FK equality; `author.id:in=a,b`; `author.name:like` delegated to User's schema via `relatedFilters` (only `name` is reachable - `author.email:like` 422s) |
| `member` | relation set (`eq`,`not`,`in`,`not_in`,`exists`) | relation over the member pivot: bare/`member.id` = the related user's id; `:in`/`:not`/`:not_in` over that. `:not`/`:not_in` negate the **whole** membership predicate ("has no such member"), not an inner column comparison. `:exists` = has/doesn't have any member. **No nested attribute delegation** - `member.name:like` / `member.name:eq` 422s |
| `search` | `like` only | virtual OR-field: `body` OR `location` LIKE `%value%` |
| `mine` | `eq` only | truthy → `author_id = current user` |
| `archived` | `eq` only | two-state archive target: absent or `0` = live reports only, `1` = archived reports only. Any other operator (`:not`, `:in`, ...) or value 422 |
| `screenshot` | `exists` only | has/doesn't have a screenshot |
| `video` | `exists` only | has/doesn't have a video |
| `comments` | `exists` only | has/doesn't have comments |

Sortable: `created_at`, `status`, `priority` (enum-ordered via a `CASE` expression, so
`sort[priority]=desc` puts `critical` first rather than sorting lexically), `location`, and
`due_at` (NULL deadlines always sort **last**, in both directions - a missing deadline is
never the most urgent).
Default sort: `created_at` desc, `id` desc (the `id` tiebreaker makes it a total order so
pagination pages never overlap/skip).

Includes:

| Target | Projection | Notes |
|---|---|---|
| `title` | column/accessor | derived: first non-empty body line, tags stripped, truncated ~60 chars |
| `body`, `pin`, `element`, `url`, `location` | columns | |
| `system` | gated | developer-only (`Abilities::canViewSystem()`): a map of named sections - `browser` and `os` from the widget, a `server` section derived by this backend, plus any host-provided sections. `browser.user_agent` is stripped for every role including developers; a viewer without the gate gets no `system` key at all |
| `author` | relation | attributes `id,name,email`, default `id,name` |
| `screenshot` | relation / `:exists` | attributes `id,url` |
| `video` | relation / `:exists` | attributes `id,url` |
| `comments` | relation / `:count` / `:exists` | fixed shape: `{ id, body, created_at, author: { id, name } \| null }` |
| `members` | relation / `:count` / `:exists` | the member pivot's users **excluding the report's author**, fixed shape `{ id, name, initials }` sorted by name then id. Target name equals the Eloquent relation `members`, so `withCount`/`withExists` attach `members_count`/`members_exists` |

Aggregates:

| Target | Operators | Notes |
|---|---|---|
| `status` | `count` | value list + groups, e.g. `aggregate[status:count]=unresolved,resolved` |
| `priority` | `count` | plain-column: per-value counts, e.g. `aggregate[priority:count]` (and the bucketed `aggregate[priority:count]=low,high` form) |
| `location` | `count`, `unique` | `count` → per-distinct-value counts; `unique` → distinct `location` values, ordered |
| `author` | `count`, `unique` | `count` with no value list → `{ "<author-uuid>": count }`; `unique` → `[{ "id", "name" }]` ordered by name |

`group_by[]` column must be a plain-column aggregate target (`status`, `priority` or
`location`).

### User resource whitelist (`User::querySchema()`)

Serves the `/user` endpoints (the list is the `user.list` cell, open to any
approved caller; writes and the remaining endpoints are the admin-only
`user.view`/`user.manage` cells) **and** relation-attribute
delegation from `filter[author.name:like]` on `/report`. The delegation boundary is
`FilterField::$relatedFilters` - declaring `email`/`role`/`status` here does **not** make
them reachable through `/report`'s `author` relation.

Filters: `search` (`like`; name OR email - the email branch is gated by
`Abilities::canViewUserEmail()`), `name` (string set), `email` (string set,
developer-only via `Abilities::canViewUserEmail()`; a non-developer `filter[email]`
is a 422), `role` (`eq`,`in`), `status` (`eq`,`in`).

Sortable: `name`, `created_at`, `reports_count`, `comments_count`. Default sort:
`name` asc, `id` asc.

Includes: `name`, `email` (column; developer-only via `Abilities::canViewUserEmail()` -
a non-developer include is a 422, never a silently absent key), `role`, `initials`
(columns/accessor); `reports` (`:count`), `comments` (`:count`); `stats` (resolver:
`{ reports, open, resolved }` counts by status group).

Aggregates: `status` (`count`).

## Status lifecycle

The report lifecycle is `new → noticed → progress → resolved → done`. The chain is
bidirectional and only adjacent steps are allowed, **except** that `progress` may be
skipped (`noticed ↔ resolved`):

```
new <-> noticed <-> progress <-> resolved <-> done
                 \___ noticed <-> resolved ___/
```

(`Status::canTransitionTo()` - edges `new↔noticed`, `noticed↔progress`,
`progress↔resolved`, `resolved↔done`, `noticed↔resolved`.)

A transition must satisfy **both** the role's allowed target set
(`Abilities::statusTargets()`) and the lifecycle chain (`Report::allowedStatusTargets()`
intersects the two):

| Actor | Allowed targets | Consequence |
|---|---|---|
| Developer / admin | `noticed`, `progress`, `resolved` | drive the main lifecycle |
| Reporter / owner | `progress`, `done` | **Reopen** (`resolved → progress`) or **Confirm** (`resolved → done`) |

The intersection with `canTransitionTo()` is what actually passes. Examples: a reporter
may move `resolved → done` (Confirm) and `resolved → progress` (Reopen), but not
`new → noticed` or `progress → resolved`; a developer may move `noticed → resolved`
(skipping progress) but not `done → resolved`. Anything else → `403 "Invalid status
transition."`.

Two implicit transitions happen outside the PATCH endpoint: viewing a `new` report as a
developer auto-advances it to `noticed` (GET `report/{report}`, through
`Abilities::shouldAutoAcknowledge()`), and new reports are created at `new`. Additionally,
the PATCH Claim (`noticed -> progress`) auto-assigns the acting user as a member when
eligible (see the status endpoint above).

Status groups for querying (`Status::openValues()` / `closedValues()`): open =
`new, noticed, progress` (group `unresolved`); closed = `resolved, done` (group
`resolved`).

## Errors

All error responses are JSON unless noted. The two envelope shapes:

- **Laravel validation** (`$request->validate()`, grammar violations) -
  `{ "message": "...", "errors": { "<field>": ["..."] } }` with HTTP 422. Grammar
  violations use field keys like `filter.status`, `include.author`, `sort.created_at`,
  `paginate.per_page`, `group_by`.
- **Auth controller** - `{ "errors": [...], "pending": false }`, where `errors` is
  either a flat list of strings or a field-keyed map (register's provider validation);
  `pending: true` marks a 202 "account created but inactive".

| Status | Meaning |
|---|---|
| `200` | success (collections use `{ data, meta }`, see envelopes) |
| `201` | created (report, comment, screenshot, video, user) |
| `202` | account pending - register/login returned `{ "errors": [...], "pending": true }` |
| `204` | archived (report), deleted (comment, user) |
| `403` | unauthenticated/auth-denied on the API surface: `{ "message": "Invalid or expired token." }` / `{ "message": "Unauthenticated." }` with `"error": "unauthenticated"` (missing token, bad signature/expiry, `token_version` mismatch, pending user) - plus ordinary forbidden without the marker: `"Forbidden."`, `"Admin access required."`, `"Invalid status transition."`, `"Feature disabled."`, `"Registration not allowed."`, `"Login not available via this provider."`, `"Forbidden origin."` |
| `401` | MCP endpoint only (`{redline.path}/api/mcp`): `{ "message": ... }` alongside laravel/mcp's `WWW-Authenticate` Bearer challenge - the API surface never answers a browser fetch with 401 (contract v3) |
| `404` | not found, including parent/child mismatch on nested routes and missing media rows |
| `409` | **duplicate media** - `{ "message": "Screenshot already exists for this report." }` / `{ "message": "Video already exists for this report." }` (one media per report) |
| `422` | validation / grammar - never a silent ignore: unknown or non-whitelisted group, target, operator, or attribute; invalid operator for a field; `per_page` outside 1–100; `page` < 1; unknown status/group; unknown priority value; unknown due state; unsupported `filter[archived]` shape (any operator but `=`, any value but `0`/`1`); two `group_by` columns; last-admin protection on user endpoints |
| `429` | rate limit - `redline-auth` or `redline-bootstrap`; response includes `Retry-After` |

Grammar-specific guarantees (from `ResourceQuery`): violations are collected across the
whole request into one 422; excluded parameter groups 422 rather than being dropped;
`include[target]=a&include[target][]=b` (bare + field list for the same target) is a
422 conflict; nested include field lists must be flat lists of attribute names.

## Related

- [Introduction](01-introduction.md)
- [Installation](02-installation.md)
- [Configuration](03-configuration.md)
- [Storage](04-storage.md)
- [Authentication](05-authentication.md)
- [Guards](06-guards.md)
- [Commands](08-commands.md)
- [Emails](09-emails.md)
- [Widget & dashboard](11-widget-dashboard.md)
