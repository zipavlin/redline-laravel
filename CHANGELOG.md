# v0.4.0 ()

## Added

- **Move reports to a new page location** - when you rename a route in your
  app, the reports filed against the old page stay behind and stop showing up
  on the new one. `php artisan redline:location /old-path /new-path` moves them
  in one step: it counts how many reports match and asks before writing,
  `--dry-run` shows the count without changing anything, and `-F` skips the
  question. Only the stored `location` changes; each report keeps the `url` it
  was filed from. Running it again after the move reports that nothing is
  stored at the old location, and swapping the two arguments moves the reports
  back.
- **Per-user opt-out of new-report emails** - developers and admins no longer
  have to receive an email for every report filed. Each user can switch the
  new-report notification off for themselves (default stays on, so existing
  inboxes are unchanged). Opted-out users are simply skipped when a report
  arrives; password-reset and other emails are not affected.
- **Guided walkthrough for the widget** - turn on the new `walkthrough` feature
  with `php artisan redline:enable walkthrough` and the widget offers a short
  guided tour to signed-in users the first time it loads, showing them where to
  pin a comment, filter reports and find the account menu, then walking them
  through describing and sending their first report. Redline remembers the
  answer for each user, so nobody is asked twice, and guests are never
  prompted. Existing installs need `php artisan redline:update` once to add the
  per-user flag.

## Changed

- **Basic Auth setup for agents** - `php artisan redline:mcp` now asks whether
  your site sits behind HTTP Basic Auth and, if it does, which stack you run.
  It then prints the exact Apache or nginx exemption for your configured path
  (custom paths are regex-quoted), a `curl -i` check that proves the bypass
  works plus a second one proving the rest of the site is still protected, and
  the GitHub docs link. Answering no prints only the link, so the wizard stays
  short. This replaces the `redline:mcp` one-line reminder from 0.3.1; the
  non-interactive `--user=` / `--name=` paths keep a one-line docs pointer, and
  the MCP docs chapter now covers Apache 2.4, legacy Apache and nginx, plus a
  starter prompt for agents.
- **Quieter, smarter composer auto-update** - the automatic `redline:update`
  that keeps your install current now runs once per composer command instead
  of once per updated package, and only actually fires when the installed
  version has drifted from the last update (tracked by a marker file).
  Migrations and asset publishing stream their progress live while running.
  Existing installs are migrated automatically on the next
  `redline:install` / `redline:update`; the old per-package hook keeps
  working until then.
- **Richer report and comment text** - underlines, inline code, code blocks and
  quotes now survive saving in report and comment bodies. Before, they were
  stripped on save and the formatting quietly disappeared. Bodies saved before
  this release are untouched, and unsafe markup is still removed.

## Fixed

- **Dev server URL with its own port** - `REDLINE_VITE_URL` that already ends in
  a port, such as a second dev server on `:5174`, is now used as given instead of
  having `:5173` appended, which built an unusable `host:port:port` address and
  left the widget unable to load. Values without a port still get `:5173`.
  Development only, so there is nothing to change on a normal install.

# v0.3.1 (2026-11-02)

## Fixed

- Prevent repeated HTTP Basic Auth modal dialog -
  Unauthenticated Redline requests no longer return code 401;
- Handle broken/forged tokens -
  Mangled Redline token no longer returns HTTP 500. It is now
  handled like any other invalid login: a plain "not signed in" denial.

## Changed

- Signed-out answers look different (API contract version 3) -
  `GET /auth/me` answers `200` with `{"user": null}` when nobody is signed
  in, and every other auth-denied answer on the Redline API is now HTTP 403
  with an `error: unauthenticated` marker instead of 401. The MCP endpoint
  intentionally keeps its 401 challenge, so agent tooling behaves exactly
  as before. Integrators: the bootstrap `version` field is now `3`.
- Basic-Auth pointer for agent hosts - with the MCP feature on,
  `redline:install`, `redline:mcp` and `redline:update` print a one-line
  reminder: if your site sits behind HTTP Basic Auth, the MCP endpoint at
  `{redline.path}/api/mcp` needs a server-side exemption, otherwise agent
  bearer tokens never reach Redline (see the new docs chapter).
- New MCP chapter in the docs - `docs/12-mcp.md` gathers everything
  about the MCP server in one place, including "Behind HTTP Basic Auth
  (Apache)" with Apache and nginx snippets for exempting the endpoint.

# v0.3.0 (2026-10-20)

## Added

- **MCP server for AI coding agents** - let Claude Code, OpenCode, Codex, PI,
  Cursor, VS Code or Gemini CLI read and triage your reports. Turn it on with
  `php artisan redline:enable mcp`, run `php artisan redline:update` (it applies
  the pending `redline_tokens` migration), and the
  endpoint is served at `{redline.path}/api/mcp`. Agents get eight tools:
  `report_list`, `report_get`, `screenshot_get`, `comment_list` and `user_list`
  to read, and `report_create`, `comment_create` and `report_update_status` to
  write. Writes follow the same rules as the dashboard (sanitized HTML, role
  permissions, status transitions, new-report mail). `report_get` leaves a new
  report untouched unless you pass `mark_noticed`. Agents can look users up with
  `user_list`, but there is no tool to assign members yet. Report content is
  user-written, so the server tells agents to treat it as data, not
  instructions. Contract: `redline-app/contracts/mcp.md`.
- **`redline:mcp` token wizard** - run `php artisan redline:mcp` to pick a user,
  see their active tokens, create a new one or revoke an old one, then choose
  your coding agent and get a copy-paste setup for it. The token is shown once;
  copy it right away. For scripts: `--list`, `--revoke=`, `--revoke-all`,
  `--user=` and `--name=`. Tokens start with `rlm_`, only work as a
  `Authorization: Bearer` header, never expire, and stop working when the
  user's password changes. Logging out does not revoke them. Revoke them from
  the command line.
- **Agent-friendly report creation** - `report_create` explains how to set
  `element` (a precise CSS selector, checked against the live page when the
  agent has a browser, at most 512 characters) and the viewport-relative `pin`.
  The report's `location` is worked out from its `url`, so agents only send the
  URL.
- **`redline:enable`** - list the features and switch them on or off from the
  command line.

## Changed

- **Laravel 11 is no longer supported** - Redline now requires Laravel 12.41.1
  or newer (or 13). The MCP server's dependencies need it. Hosts on Laravel 11
  must upgrade Laravel before updating Redline.
- **Features are now opt-in** - nothing is on until you list it in
  `REDLINE_FEATURES` (for example `REDLINE_FEATURES=screenshots,comments,mcp`),
  replacing `REDLINE_DISABLED`. The installer asks which features you want and
  `redline:update` shows what is enabled. Existing installs need to set
  `REDLINE_FEATURES` once, otherwise every feature stays off. A misspelled name
  stops the app with an error instead of being ignored; clear the cached config
  if you hit it. `GET /bootstrap` only advertises enabled features.
- **Report `element` limit over MCP** - agents may send at most 512 characters;
  the dashboard and widget are unaffected.

## Fixed

- **Redline answers 404 when the guard is inactive, even with a route cache** -
  the guard is now checked on every request, for the API, the dashboard shell
  and the MCP route. Running `route:cache` or `optimize` in one environment can
  no longer expose Redline on a host where the guard says it should be off.
  With the guard inactive Redline leaves no trace. Exception:
  `LaravelGuardProvider` cannot answer before the session stack runs, so its
  API/MCP surface stays token-gated per request instead of 404 - see
  `docs/06-guards.md`.
- **Redline routes survive `route:cache`** - they were previously missing from a
  cached route list.
- **Forbidden report submissions return `403`** - `POST /report` from a user who
  may not create reports used to fail with a server error.

# v0.2.0 (2026-10-14)

## Added
- **Report members** - collaborate on a report by assigning members:
  `POST /report/{report}/member` and `DELETE /report/{report}/member` (both take
  a `user_ids` array; developer+ or the report's author; any member can remove
  themselves regardless of role). Members are surfaced through the grammar's
  `members` read, and the status response includes the current list. The author
  is never a member: posting the author's id is a no-op (not a 422), member
  reads exclude the author, and migration `0008` removes historical author
  rows. Claiming a report (`noticed → progress`) auto-assigns the acting user
  when they are eligible (`approved`, non-guest). `GET /user` is now open to
  any authenticated user so the member picker can list people.
- **Priorities** - reports carry a priority (`low|normal|high|critical`,
  default `normal`), part of every report row and settable via
  `PATCH /report/{report}/priority` (developer+ or the owner).
- **Due dates** - reports carry a `due_at` timestamp, sortable and filterable
  through the grammar. Stored as a naive UTC wall clock, normalized on write
  and read, serialized as RFC3339 `Z`.
- **Laravel host-session auth** - `LaravelAuthProvider` resolves a Redline
  identity from the host application's logged-in `User`, and
  `LaravelGuardProvider` injects the widget and dashboard for
  Laravel-authenticated users. No separate Redline login needed.
- **`redline:update`** (alias `redline:upgrade`) - idempotent upgrade for
  existing installs: backs up the SQLite database, runs pending package
  migrations, re-publishes assets, offers to re-publish customized config/mail
  views (never overwritten under `--force`), and clears config/view/route
  caches. Flags: `--force`/`-F`, `--dry-run`, `--no-backup`.
- **`redline:user` can promote and edit** - beyond creating users, the command
  can now promote an existing user to another role and edit name/email.
- **Self-updating installs** - a Composer `post-package-update` hook applies
  new migrations (with a pre-migration backup) and re-publishes assets when
  the host app updates the package; `StorageProvider::ensureSchema()` no
  longer re-runs per-migration guards on every boot.

## Changed

- **Wire contract v2** - `GET /{path}/api/bootstrap` reports `"version": 2`.
  The report `has_media` filter is removed; use `screenshot:exists` /
  `video:exists` existence filters instead.
- **Email PII is developer+ only** - on `GET /user`, `include[]=email` and
  `filter[email]=…` now require a developer or admin; other roles get `422`
  (an explicit denial, not a silently missing key). The `search` OR-box
  matches emails only for developers/admins; non-developers search names only.
  `filter[author.email:like]` on `/report` remains rejected.
- **Case-insensitive emails** - user emails are normalized (trimmed,
  lowercased) on write and matched case-insensitively on lookup.
- **Leaner report payloads** - `user_agent` is no longer serialized with
  reports.
- **Single storage backend** - the Orbit/FileStorageProvider backend is
  removed; storage is one concrete `StorageProvider` on the dedicated SQLite
  connection, and the Base/Database model layers are collapsed into single
  concrete models.

## Fixed

- **Pending accounts can no longer bypass auth** - the API rejects
  authentication for pending-approval users with `401`, the pending transition
  bumps `token_version` so tokens issued before approval stop working, and
  login returns the canonical `202` response without a token.
- **No JWT in media URLs** - media is no longer served through URLs embedding
  a JWT; it is served under the established cookie/CSRF authentication.
- **Origin gate on every login mode** - the request-origin check now applies
  to all login modes, not only guest registration.
- **Mentions survive sanitization** - TipTap mention spans are preserved by
  the HTML sanitizer.

# v0.1.0 (2026-08-11)

Initial release.
