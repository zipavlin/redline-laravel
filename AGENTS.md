# AGENTS.md - Redline (Laravel backend)

<!-- bmad:context -->
<!-- Verified 2026-11-10 against 3402fde. Managed by bmad-project-context; edits inside this block are replaced on refresh. Keep anything you want preserved outside the markers. -->

## redline-laravel

Composer package `zipavlin/redline` — the Laravel backend for Redline: REST API, JWT-cookie auth, SQLite storage, MCP server. Not a standalone app; installs into a host Laravel app. Frontend sibling: `redline-app` (built bundles land in `public/`, published via `vendor:publish --tag=redline-assets`).

## Policy

- Route caching is supported: package routes register in the provider's `booted()` callback (console included), so a cache holds them; console-time route loading is unconditional.
- The guard answers three different things: `isActive()` = is Redline active for this request; `shouldServeRoutes()` = the per-request middleware predicate (default `isActive()`, never consultable before the session stack — the api group nests that stack inside `RedlineActive`); `shouldLoadMiddleware()` = the boot-time wiring decision, which folds in `REDLINE_GUARD_EXCLUDE`. Default `EnvironmentGuardProvider` gates on `APP_ENV=staging`; `APP_DEBUG` does not gate it (see `tests/Guard/EnvironmentGuardProviderTest.php`).
- MCP routes run `RedlineActive` → `RedlineMcpEnabled` ahead of laravel/mcp's own header middleware and the rate limiters and `RedlineApiAuth`; a guard-inactive host answers 404 on every shape (the POST server route and the vendor's GET/DELETE probes) with or without a route cache.

## Where things are

- Storage: a single `StorageProvider` (Eloquent + dedicated SQLite connection at `storage/app/redline/database/redline.db`). Requires `pdo_sqlite`. Migrations in `database/redline/` are numbered `0001_`-`0016_` (not timestamped; `0010` added `redline_tokens` + `redline_users.password_epoch`, `0011` the trailing user flag, `0012` `walkthrough_seen`, `0013` `redline_reports.system`, `0014` `redline_events`, `0015` `redline_reports.deleted_at` (the archive marker), `0016` makes `redline_events.actor_id` nullable for the CLI purge). File-DB boot verifies only the file and `redline_reports` exist — schema currency is `redline:install` / `redline:update`'s job; `ensureSchema()` never checks per-migration drift. In-memory test databases migrate automatically.
- Query grammar: generic `filter[]/include[]/sort[]/paginate[]/aggregate[]/group_by[]` REST grammar in `src/Http/Query/`, entry point `ResourceQuery::from($model, $request)`; each model defines `querySchema()` (one example: `Report.members`, `filter[member:not]` negates the whole membership predicate; `filter[member.name:like]` is intentionally unsupported and 422s; `filter[archived]` is the two-state archive target - absent or `=0` live rows, `=1` archived only, any other operator or value 422).
- Members pivot: plain `belongsToMany` `redline_members` (`Report::members()` → `User`), composite PK `(report_id, user_id)`, real FKs with `CASCADE` — cleanup delegated to the database. `POST/DELETE /report/{report}/member` (body `{"user_ids": [...]}`) are `Operation::UPDATE`-gated (developer/admin/author; DELETE also an eligible non-guest member removing exactly themselves); both respond `{ "members": [...] }` through the shared `Support\Members::forReport()` projection so all surfaces stay consistent.
- Mail views `resources/views/mail/`: `new-report`, `password-reset`, `user-invitation`, `verify`, `registration-approved`. `REDLINE_MAIL` kill switch; sends are best-effort and never fail a request.
- Features: `REDLINE_FEATURES` comma-separated opt-in; an unknown value throws at boot; `redline:enable` / `redline:disable` list and toggle.
- Events: concrete event classes in `src/Events/` over the `RedlineEvent` base (`ShouldDispatchAfterCommit`); the actions emit through `Support\Events::emit`, the single `events`-feature gate, which stores the row on the redline connection, attaches it to the event as `record` and only then dispatches; the store and the retention prune (past `redline.events.retention_days`, behind a daily `Cache::add`) are best-effort and never fail the write. `Event::report()` / `Event::actor()` and `Report::events()` relate the log to its rows; the table's only FK is nullable `report_id` (`nullOnDelete`). Archiving and restoring publish `ReportArchived` / `ReportRestored` at KEY and leave the log anchored; `ReportDeleted` is emitted only by `ReportActions::purge()` with a null actor (the base's one sanctioned widening) after it writes the snapshot (title, location, url, status, author) onto the report's event rows - the purge snapshot is the only non-null value `report_snapshot` ever holds - and force-deletes the row, so its stored row keeps `report_id` null.
- Artisan commands (exactly nine): `redline:install`, `redline:update` (alias `redline:upgrade`), `redline:enable`, `redline:disable`, `redline:user`, `redline:location`, `redline:purge`, `redline:mcp`, `redline:remove`. No `redline:list`, no `redline:dev`.

## Running and verifying

- `vendor/bin/pint --dirty && composer test` (Pest). Single file: `vendor/bin/pest --filter=Report`. Last recorded full baseline: 757 passed / 2949 assertions — refresh from `composer test` after significant work.
- `composer prepare` runs testbench package:discover (wired onto post-autoload-dump).

## Conventions that differ from defaults

- Auth tokens are delivered exclusively as an HttpOnly cookie `redline_token` — never in JSON bodies; state-changing cookie-authenticated requests echo the non-HttpOnly `redline_csrf` cookie in `X-Redline-CSRF` (Bearer-authenticated requests skip CSRF). Signing secret is HS256 over `config('app.key')`, decoded when `base64:`-prefixed; `token_version` bumps invalidate outstanding JWTs.
- MCP API tokens are `rlm_` + 40 hex, sha-256-hashed in `redline_tokens`; issued only by `redline:mcp`; refused for pending/guest users; a token whose stored snapshot no longer matches is 401; cookie-source `rlm_` values are rejected outright.
- Tests: each test gets a fresh in-memory SQLite database (Orchestra Testbench), `tests/TestCase.php` re-wires pluggable providers/views/storage, helpers in `tests/Pest.php`, `tests/ArchTest.php` bans `dd/dump/ray` globally.

## Known pitfalls

- Stored numbers (test counts, migration max) drift — re-check against disk before citing them.

<!-- /bmad:context -->

## Comments

- A method or function description is one brief summary of what it does, never how. An
  inline comment exists only for non-obvious code, an edge case or a workaround, and stays
  brief. Otherwise the code explains itself through names and structure.
- No ticket, decision or story references in code, comments, tests or docs. Write the
  reason in plain words, or delete the label when the sentence already carries it.


## Activation model (do not oversimplify this)

The package is **not** "completely inert outside staging". Only parts of it are gated:

- **Always registered**, regardless of environment: `vendor:publish` tags
  (`redline-assets` → `public/vendor/redline`, `redline-config` → `config/redline.php`,
  `redline-script` → `resources/views/vendor/redline/script.blade.php`,
  `redline-mail-views` → `resources/views/vendor/redline/mail`) and the 9 artisan commands
  (`redline:install`, `redline:update`, `redline:user`, `redline:location`,
  `redline:purge`, `redline:mcp`, `redline:remove`, `redline:enable`, `redline:disable`).
- **Loaded whenever a local storage provider is active**: the dashboard shell
  (`routes/web.php` catch-all serving the SPA at `/{redline.path}`, default `/redline`).
- **Route caching IS supported**: the package route files AND the MCP route register in
  the provider's `booted()` callback too (console included), so `php artisan route:cache`
  compiles a cache that holds them - they no longer silently vanish. Console-time route
  loading is unconditional (no guard decision at compile time - one cannot be made for
  request-state guards, and a cache is environment-portable). See
  `RedlineServiceProvider::registerRoutesAcrossCaching()`.
- **Gated by the guard**: the API routes (`routes/api.php`) and widget injection
  (`ShowRedlineWidget` middleware, appended to the `web` group). The guard is
  enforced PER REQUEST on the api + web surface - `RedlineActive` middleware
  (default 404, `:403` on the web group) consults the guard's
  `shouldServeRoutes(request)` NOT `isActive()`: session guards cannot answer
  before the session stack runs (the api group nests that stack INSIDE
  `RedlineActive`), and asking `isActive()` there would deny every
  request, the `LaravelAuthProvider` login exchange included. The guard
  exposes three distinct answers: `isActive()` = is Redline active for this
  request; `shouldServeRoutes()` = the per-request middleware predicate
  (default `isActive()`, NO `REDLINE_GUARD_EXCLUDE` coupling - exclusion
  never disables the surface);
  `shouldLoadMiddleware()` = the boot-time wiring decision consulted when
  appending widget injection, which DOES fold in `REDLINE_GUARD_EXCLUDE`
  via `shouldShowWidget()` (correct there: at boot we decide whether to
  inject the widget, not whether to serve routes). Because the default
  reduces `shouldServeRoutes()` to `isActive()`, a route cache built in one
  environment still denies the public surface on a host where the guard is
  inactive. The MCP route is
  wrapped the same way, from a route GROUP that leads every shape laravel/mcp
  registers for the URI: `RedlineActive` first, then `RedlineMcpEnabled`, ahead
  of laravel/mcp's own header middleware and of the rate limiters and
  `RedlineApiAuth`. A guard-inactive host therefore answers 404 on the POST
  server route AND on the vendor's unnamed GET/DELETE probes - which would
  otherwise be a 400 on a malformed-header POST and a 405 on a method probe -
  before any limiter side effect or authentication attempt, with or without a
  route cache; the `mcp`-feature 404 rides the same group for all three shapes. Default `EnvironmentGuardProvider` is
  active when `APP_ENV=staging` (in the current code `APP_DEBUG` does **not**
  gate it - see `tests/Guard/EnvironmentGuardProviderTest.php`).
  `DebugGuardProvider` gates on `APP_DEBUG=true` instead. `LaravelGuardProvider`
  is active when the host application user is logged in - it overrides
  `shouldServeRoutes()` AND `shouldLoadMiddleware()` to always serve/wire up,
  because the session is not available before the session stack;
  per-request enforcement happens in `isActive()` (widget and
  the dashboard shell gate in `routes/web.php`, both behind the session stack).
  `REDLINE_GUARD_EXCLUDE` skips widget injection on matching paths (config default
  `null` - no exclusion; patterns support exact, subpath, `/*` and glob forms).

## Commands

### PHP (Pest)
```
composer test                    # full Pest suite (baseline: 757 passed, 0 skipped; see Test status)
composer test-coverage           # Pest + coverage
composer format                  # pint (Laravel defaults; no pint.json)
vendor/bin/pest --filter=Report  # single file / group
vendor/bin/pint --dirty          # format only changed files
vendor/bin/pint --test           # dry-run check, exits non-zero on drift
composer prepare                 # testbench package:discover (also runs post-autoload-dump)
```

### Combined verification order
```
vendor/bin/pint --dirty && composer test
```

## Architecture

### Storage - `src/Providers/Storage/`

The package has a single local storage backend: a concrete `StorageProvider`
(Eloquent models on a dedicated SQLite connection). There is no multi-provider
config and no custom-provider seam.

| Provider | Backing | Notes |
|---|---|---|
| `StorageProvider` | Eloquent + own SQLite connection at `storage/app/redline/database/redline.db` | Requires `pdo_sqlite`. Numbered migrations `database/redline/0001_…0016_`; `0015` adds the archive marker `redline_reports.deleted_at`, `0016` makes `redline_events.actor_id` nullable. **Not** auto-migrated at runtime: for a file database boot only verifies the file exists and `redline_reports` is present (a `RuntimeException` pointing at `php artisan redline:install` otherwise). It does **not** check per-migration drift - keeping an installed schema current is `redline:update`'s job, wired as a composer `post-package-update` listener (`Zipavlin\Redline\ComposerHook`, `REDLINE_SKIP_UPDATE_HOOK` opts out). In-memory test databases migrate automatically. |

### Query grammar - `src/Http/Query/`

Generic `filter[]/include[]/sort[]/paginate[]/aggregate[]/group_by[]` REST grammar.
Entry point: `ResourceQuery::from($model, $request)`. Each model defines `querySchema()`
in `src/Models/`; see the docblock on `QuerySchema` for the full reference. A schema can
also pass an optional `baseQuery` closure, which `ResourceQuery::builder()` applies ahead
of the caller's filters; `User` uses it to hide pending accounts unless the caller can
manage users.

- `FilterField` - declarative column/relation filters; relation filters delegate to the
  related resource's own schema (security boundary: allowlisted via `relatedFilters`).
- `IncludeField` - column/relation/attributes/needs/gate/resolver; auto-derives eager
  loads + join keys.
- `AggregateField` - count/unique/exists with optional `group_by[]`.
- `ParsedQuery` - immutable result; controllers call `->rows()` / `->aggregate()` /
  `->statusCounts()`.

The report `archived` target is the one two-state filter: absent or `=0` leaves the
live-only default scope, `=1` switches to archived rows (`onlyTrashed()`), and any other
operator or value is a 422. No surface gets a second way to ask for archived rows.

Role-gated grammar targets consult the seam's named predicates, never an inlined role
read: `Abilities::canViewUserEmail()` gates the user `email` include/filter and the
email branch of the user search box (a denied include is a 422), and
`Abilities::canViewSystem()` gates the report `system` include (a silent omission).

### Report archive - the row lifecycle

`Report` uses `SoftDeletes` on `redline_reports.deleted_at` (migration `0015`, indexed);
the column moves only through the framework's `delete()` / `restore()` / `forceDelete()`.
`DELETE /report/{report}` archives and `POST /report/{report}/restore` brings the row
back, both gated by the same `DELETE` cell. Every other write against an archived report
answers 403 through `Abilities::isWritable()` (`Action::assertWritable()`), and `PATCH`ing
a trashed report never acknowledges it. Archived rows stay readable by id - the report
routes, `Mcp\Concerns\CanResolveReport::resolveReport()` and `redline:location` chain
`->withTrashed()` - and stay out of the grammar's default reads through the global scope;
`filter[archived]=1` asks for them. `ReportActions::purge()`, reached only by
`redline:purge`, is the one path that removes a row for good.

### Report members - `redline_members` pivot

Many-to-many report ↔ user members live in a plain `belongsToMany` pivot
(`redline_members`) with **no model of its own** - `Report::members()` points
at `User`. Migration `0006_create_redline_members_table.php` declares a
composite primary key `(report_id, user_id)` (the pair's uniqueness) and real foreign
keys with `CASCADE` (consistent with `0003`–`0005`): `report_id` → `redline_reports.id`
and `user_id` → `redline_users.id`. Cleanup is therefore delegated to the database:
`ReportController::destroy()` and `UserController::destroy()` leave members alone, and
`MemberController::store()` relies on `syncWithoutDetaching` for its additive +
idempotent behaviour.

Endpoints (inside the protected `RedlineApiAuth` + `RedlineCsrf` group):

| Method | Path | Behaviour |
|---|---|---|
| POST | `/report/{report}/member` | body `{"user_ids": [...]}`; `assign_members`-gated (developer/admin/author); additive + idempotent (`syncWithoutDetaching`); unknown ids → 422 |
| DELETE | `/report/{report}/member` | body `{"user_ids": [...]}`; `assign_members`-gated (developer/admin/author) **or** the named self-removal predicate (`Abilities::isSelfRemoval` - an eligible (approved, non-guest) caller removing exactly themselves); idempotent (`detach`); removes only existing pairs |

Both respond `{ "members": [ { id, name, initials } ] }` - the report's full current
list, sorted by `name` then `id` (the shared `Support\Members::forReport()` projection -
fetches the eager-loaded relation when present, the live query otherwise, and excludes
the author; also used by the read grammar, the status response and `fromUsers()`
underneath, so the surfaces cannot drift). `MemberActions` owns the author-id
dropping; the self-removal rule is `Abilities::isSelfRemoval`, and eligibility
(approved + non-guest) is `Abilities::isEligibleMember` /
`scopeWhereEligibleMember()` (`User::isEligibleMember` delegates to it).

Read grammar on `Report::querySchema()`: include target `members` (relation
`members`; bare / `:count` / `:exists` → `members_count`/`members_exists`) and filter
target `member` (relation operators over `members.id`). `filter[member:not]` /
`filter[member:not_in]` negate the **whole** membership predicate ("has no such
member"), not an inner column comparison. `filter[member.name:like]` is **not**
supported (no `relatedSchema` on that filter) and 422s, as intended.

### Guard & auth providers (pluggable)

- **Guard** (`src/Providers/Guard/`): `EnvironmentGuardProvider` (default; `APP_ENV=staging`),
  `DebugGuardProvider` (`APP_DEBUG=true`), `LaravelGuardProvider` (host application user
  logged in; always wires up at boot, enforced per request), or custom.
  `REDLINE_GUARD_EXCLUDE` skips injection on matching routes (default `null`).
- **Auth** (`src/Providers/Auth/`): `OpenAuthProvider` (default; anyone can register, role
  freely selectable), `PinAuthProvider` (PIN per role: `REDLINE_AUTH_PIN_REPORTER` /
  `REDLINE_AUTH_PIN_DEVELOPER`), `DomainAuthProvider` (`REDLINE_AUTH_DOMAINS`),
  `ApprovalAuthProvider` (self-register → pending → admin approves),
  `ClosedAuthProvider` (admin creates users only), `LaravelAuthProvider` (host app session
  exchange on `POST /auth/login` with an empty body; no redline forms; first login
  provisions a fixed-role reporter; `login_mode=session` in bootstrap),
  `CloudAuthProvider` (cloud-managed auth; used with the future cloud storage).

  > **WARNING:** `LaravelAuthProvider` trusts the host app's email ownership - anyone
  > who can obtain a host account with a given email inherits the matching redline
  > identity. Do not pair it with host registration open to untrusted users.

### Auth transport

- JWT via `firebase/php-jwt`, HS256, secret = `config('app.key')` (decoded if
  `base64:`-prefixed). TTLs: `REDLINE_AUTH_TOKEN` (default 3600s),
  `REDLINE_AUTH_REMEMBER_TOKEN` (default 2592000s).
- The token is delivered **exclusively as an HttpOnly cookie** `redline_token` - never in
  JSON bodies. A non-HttpOnly `redline_csrf` cookie is set alongside; state-changing
  cookie-authenticated requests must echo it in the `X-Redline-CSRF` header
  (double-submit CSRF). Bearer-authenticated requests (cross-origin/cloud) skip CSRF.
  Cookie attrs: `REDLINE_COOKIE_SECURE` (default `true`), `REDLINE_COOKIE_SAME_SITE`
  (default `lax`), `REDLINE_COOKIE_DOMAIN`.
- `token_version` bump invalidates all outstanding JWTs (logout / password change).
- Guest role: the least-rights approved identity, scoped to its own reports by the
  shared action layer (`ReportActions::scopedRequest`); minted only by the PinAuthProvider
  guest PIN (`REDLINE_AUTH_PIN_GUEST` / `redline.auth.pin.guest`). `REDLINE_ALLOWED_ORIGINS`
  stays the reverse-proxy escape hatch for the CSRF Origin check.
- `REDLINE_AUTH_ALLOW_SELF_ADMIN` default `false` - public registration can never create
  an admin; seed the first admin via `php artisan redline:user`. The first developer to
  register is auto-promoted to admin when no admin exists.
- Rate limiters: `redline-auth` (`REDLINE_AUTH_THROTTLE`, default 10/min/IP),
  `redline-bootstrap` (`REDLINE_BOOTSTRAP_THROTTLE`, default 120/min/IP),
  `redline-mcp-ip` (`REDLINE_MCP_IP_THROTTLE`, 240/min/IP pre-auth flood control) and
  `redline-mcp` (`REDLINE_MCP_THROTTLE`, 120/min keyed `user id ?? IP`, post-auth)

### Features & mail

- `REDLINE_FEATURES` - comma-separated list (`screenshots, videos, comments, mcp, walkthrough, diagnostics, events`);
  additive opt-in, a feature is off unless listed; an unknown value is a config error thrown
  at boot. `mcp` gates the MCP server: when enabled, `Mcp::web()` mounts
  `{redline.path}/api/mcp` (server shell `src/Mcp/RedlineServer.php`, eight tools:
  report_list/report_get/screenshot_get/comment_list/user_list + report_create/comment_create/
  report_update_status, wire names model-first snake_case, all through the shared
  `src/Actions/ReportActions.php` +
  `CommentActions.php` write path that the HTTP controllers also use - controllers call
  the actions; failures are package exceptions in `src/Exceptions/` (ForbiddenAction /
  FeatureDisabled / InvalidStatusTransition, HTTP 403 by construction; a wrong parent is a plain
  NotFoundHttpException) that the framework renders as 403/404 and tools map to actionable MCP errors)
  with group middleware `RedlineActive` → `RedlineMcpEnabled`, then
  `throttle:redline-mcp-ip` → `RedlineApiAuth` → `throttle:redline-mcp`, and no
  CSRF. Enforcement per-request: the `mcp`-feature check is GROUP middleware, so
  under a route cache compiled while the feature was on, turning it off still
  404s every shape laravel/mcp registers (the POST server route and the vendor's
  GET/DELETE probes), never a 400/405 or a stale server.
  `redline:install` prints a `redline:mcp` hint + the agent endpoint when the selected
  features include `mcp`. New `redline:enable` command lists/toggles features and
  `redline:disable` turns them off; `redline:update` prints the current feature state.
  Commands: `redline:install`, `redline:update`, `redline:enable`, `redline:disable`,
  `redline:user`, `redline:location`, `redline:purge`, `redline:mcp`, `redline:remove` (nine, not six).
- MCP API tokens: `rlm_` + 40 hex chars, sha-256-hashed in `redline_tokens`
  (migration `0010`, also adds `redline_users.password_epoch`). Issued only by
  `redline:mcp`; refused for pending/guest users; plaintext shown once.
  `password_epoch` bumps ONLY on a real password change (User's `updating` hook -
  logout and `bumpTokenVersion()` never touch it), and a token whose snapshot no longer
  matches is 401. Cookie-source `rlm_` values are explicitly rejected.
- Mail: `REDLINE_MAIL` kill switch (default `true`); `mailConfigured()` is true only when
  the default mailer is a real transport (not `log`/`array`/`null`). Mail sends are
  best-effort and never fail a request. Views under `resources/views/mail/`:
  `new-report`, `password-reset`, `user-invitation`, `verify`, `registration-approved`.

### Bootstrap endpoint

`GET /{path}/api/bootstrap` - public, rate-limited, no auth/CSRF. Returns `version`,
`features`, `capabilities` (auth provider flags: can_login, `login_mode`, can_register,
fields, can_select_role, requires_approval, requires_email_verification, mail.configured)
and the CSRF cookie/header names. Capability flags come from bootstrap at mount, **not**
from element attributes.

### Blade shells & assets

- `resources/views/widget.blade.php` - renders `<redline-widget api=… dashboard=… theme=…
  csrf=…>` (theme from the `redline_theme` cookie, default `dark`). The widget script is
  self-contained (CSS compiled inline into the script; no separate CSS link).
- `resources/views/dashboard.blade.php` - full HTML shell rendering
  `<redline-dashboard api=… dashboard=… theme=… csrf=…>`.
- Dev mode (`REDLINE_VITE_URL` set): Vite ESM from `:5173` - `src/widget.ts` /
  `src/dashboard.ts` + `css/redline-dashboard.css`. Production: published assets
  `/vendor/redline/redline.js?v={version}` and
  `/vendor/redline/redline-dashboard.js` + `redline-dashboard.css`; version cache-busting
  via `RedlineServiceProvider::getVersion()` (Composer InstalledVersions).
- Asset handoff: redline-app builds → its `dist/` → committed copies in this repo's
  `public/` (`redline.js`, `redline-dashboard.js`, `redline-dashboard.css`) → published
  via `vendor:publish --tag=redline-assets`.

### Artisan commands (only these exist)

- `redline:install` - interactive setup (auth provider, email, enabled
  features (opt-in), writes `.env`, publishes config+assets, adds the composer
  `post-package-update` hook to the host composer.json; it also creates the
  SQLite schema).
- `redline:enable` - with no arguments lists every feature + state; `feature` args enable, `--disable=` disables; writes `REDLINE_FEATURES`; unknown name = error + exit 1.
- `redline:disable` - the inverse: with no arguments lists every feature + state; `feature` args remove names from `REDLINE_FEATURES`; unknown name = error + exit 1. Both commands share the listing and write through `Commands\Concerns\WritesEnv`.
- `redline:update` (alias `redline:upgrade`) - upgrade an installed Redline: run
  pending package migrations, re-publish assets, offer config/mail re-publish
  and the composer `post-package-update` hook (neither clobbered under `--force`);
  flags `--force`, `--dry-run`, `--no-backup`.
- `redline:user` - create/edit/promote users directly in storage (create blocked under `LaravelAuthProvider`); flags `--promote`, `--edit` (mutually exclusive).
- `redline:location` - batch-rename the `location` of existing reports from one page to another after a route rename: `redline:location {from} {to}`, flags `--dry-run` and `--F|force`; exact match on the stored `location`, no other column touched; zero matches exits 1; archived rows are renamed too.
- `redline:purge` - the only path that removes a report for good: `redline:purge {report}` resolves archived and live rows, confirms unless `--F|force`, writes the report snapshot onto its event rows, deletes the screenshot/video files, force-deletes the row (the events FK nulls `report_id`) and emits `ReportDeleted` with a null actor; an unknown or non-UUID id exits 1.
- `redline:remove` - wipe all redline data (including the composer hook entry), removes redline from the project.
- `redline:mcp` - MCP API tokens in `redline_tokens`: bare = interactive wizard
  (pick an approved non-guest user; roster of active tokens → add/revoke; agent
  preset table `src/Commands/Concerns/AgentInstructions.php` → copy-paste setup
  for Claude Code / OpenCode / Codex / PI / Cursor (`.cursor/mcp.json`, no CLI
  add command; `${env:}` header reference plus a printed 401 caveat) / VS Code
  (`.vscode/mcp.json`, top-level `servers` key + an `inputs` promptString for
  the token; CLI alt `code --add-mcp`) / Gemini CLI (settings key `httpUrl`,
  not `url`; CLI alt `gemini mcp add --transport http --scope user`) - all
  seven shapes verified (2026-10), no `UNVERIFIED` slots remain; default name
  = the selected agent slug; same-name → replace/add),
  flags preserved: `--user=`, `--name=` (a known slug also prints that agent's
  block), `--revoke={id}`, `--revoke-all --user=`, `--list` (roster format
  `name · ···<4-char hint> · created Y-m-d · last used Y-m-d`, humanized agent
  label when the name is a known slug; the hint is identification only, never
  a credential). Refuses pending and guest users; plaintext printed once.

The host-side `post-package-update` listener lives in `src/ComposerHook.php` and the
composer.json writer shared by all commands in `src/Support/ComposerScripts.php`.
`ComposerHook` duck-types the Composer event (`object $event`, never a `Composer\Script\*`
type hint) because `composer/composer` is not installed here; it runs
`php artisan redline:update --force` through `symfony/process` and never fails
`composer update`.

`redline:list` and `redline:dev` were removed; do not document them.

## Testing quirks

- Pest helpers in `tests/Pest.php`: `makeReportData()`, `makeUser()`, `makeAuthToken()`,
  `authHeaders()`, `cleanDatabaseStorage()`, `ensureRedlineDirectories()`,
  `composerJsonFixture()` / `cleanComposerJsonFixtures()` (throwaway host composer.json
  fixtures - the command tests must never write testbench's own composer.json).
- Each test gets a fresh in-memory SQLite database (Orchestra Testbench;
  `database.connections.redline` pre-set to `:memory:`).
- `tests/TestCase.php` boots with `APP_ENV=staging` + `app.debug=true`, re-wires the
  pluggable providers, views and storage (the real service provider skips that wiring
  under `runningInConsole()`; it no longer re-loads the route files - the provider's
  booted() callback loads routes in the console, and TestCase must not duplicate it),
  appends `ShowRedlineWidget` to the `web` group, and
  disables Laravel's built-in CSRF for tests.
- `tests/ArchTest.php` (pest-plugin-arch) - global ban on `dd`, `dump`, `ray`.
- JWT signing key in tests is `config('app.key')` (decoded when `base64:`-prefixed).
- `testbench.yaml` is present and **committed** (was gitignored in the legacy monorepo).

## Conventions

- PHP: PSR-4 `Zipavlin\Redline\` → `src/`; tests `Zipavlin\Redline\Tests\` → `tests/`.
- Linting: Pint (Laravel defaults; no custom `pint.json`).
- EditorConfig: LF line endings, 4-space indent, UTF-8.
- Migrations numbered (`0001_`-`0016_`) in `database/redline/`, not timestamped; created
  by `redline:install` for file databases, auto-run for in-memory test DBs. `ensureSchema()`
  never checks for per-migration drift - never add a per-migration guard there.
- Built IIFE bundles in `public/` **are committed**.
- Public assets tag: `php artisan vendor:publish --tag=redline-assets` (also
  `redline-config`, `redline-script`, `redline-mail-views`).

