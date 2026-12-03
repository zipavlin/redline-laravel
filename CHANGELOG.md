# v0.4.0 (2026-12-03)
**contract version: 4**

## Added

- **Deleting a report archives it** - the report leaves the working list but stays readable with its comments, members, media and history; `POST /report/{report}/restore` brings it back, and `filter[archived]=1` lists the archived ones.
- **`redline:purge`** - `php artisan redline:purge {report}` removes one report and its media for good from the command line; no route, MCP tool or dashboard action can do that.
- **Ship your own script with the widget** - publish `php artisan vendor:publish --tag=redline-script` and the script renders before the widget, where it can add your own sections to a report's system data.
- **Move reports to a new page location** - after a route rename, `php artisan redline:location /old-path /new-path` moves its reports; `--dry-run` shows the count first.
- **Per-user opt-out of new-report emails** - developers and admins can switch new-report notifications off for themselves.
- **Guided walkthrough for the widget** - turn it on with `php artisan redline:enable walkthrough`; existing installs run `php artisan redline:update` once.
- **Runtime diagnostics on reports** - `php artisan redline:enable diagnostics` turns on page-failure capture: each report then carries the last five distinct console errors and failed requests, visible to developers only.
- **Events for your own integrations** - every report, comment, attachment and member write publishes a named event your application can listen to with an ordinary Laravel listener, for example to open a card when a report arrives. Each event hands you the `actor`, the `report` as a model, its own typed fields (`from`/`to`, the `comment`, the `screenshot`, `memberIds`, and so on), a ready `message()` like "Ana created report Checkout is broken", the stored row as `record`, and `created_at`. Turn it on with `php artisan redline:enable events`, then run `php artisan redline:update`; queue listeners that call external services.
- **Event history with retention** - Redline stores each event and prunes stored events after 90 days by default. Set `REDLINE_EVENTS_RETENTION_DAYS` to change the window; `0` keeps everything.
- **Mentions in the event stream** - a report or comment that names someone publishes one `member_mentioned` event per person, carrying `mentioned` (the user), `subject` (the report or the comment) and `subjectType`, so a listener can tell exactly that person with their name and the report; the stored row keeps `context.user_id`. Each person is named once per body, so re-saving, removing and re-adding, or a later edit never notifies twice.
- **Turn features off with `redline:disable`** - `php artisan redline:disable mcp` removes a feature from `REDLINE_FEATURES`, the mirror of `redline:enable`; bare, it lists every feature and its state.
- **Guest PIN in the install wizard** - `redline:install` now asks for the guest PIN used by the PIN auth provider, alongside the reporter and developer PINs, and refuses a PIN another role already uses.

## Changed

- **`ReportDeleted` now means a purge** - **breaking** for listeners: it fires only from `redline:purge` and carries no `actor`; listen to the new `ReportArchived` and `ReportRestored` for working-list changes.
- **Archived reports are read-only** - until it is restored, an archived report answers 403 to a comment, status, priority, due-date, pin, member or attachment write.
- **Guest mode is gone** - **breaking**: anonymous reporting no longer exists, so remove the `REDLINE_AUTH_GUEST*` variables from the host.
- **Guests are normal accounts** - a guest signs in like anyone else and can only create reports, see, edit and comment on its own, and it cannot change status, assign members, set priority or due dates. Create guest accounts with the new `REDLINE_AUTH_PIN_GUEST` PIN.
- **The unused `files` feature is gone** - **breaking**: remove `files` from `REDLINE_FEATURES` (and from a cached config) before upgrading; Redline refuses to boot while it is listed. The API now advertises contract version 4.
- **Reports carry a `system` map instead of `browser`** - **breaking**: system data now holds named sections (`browser`, `os`, a server-side `server` section, plus your own). Run `php artisan redline:update`; anything that reads or sends `browser` must switch to `system`.
- **Basic Auth setup for agents** - `redline:mcp` asks whether your site uses HTTP Basic Auth and prints the Apache or nginx exemption with a `curl` check.
- **Quieter composer auto-update** - `redline:update` now runs once per composer command, and only when the installed version changed.
- **Richer report and comment text** - underline, inline code, code blocks and quotes now survive saving.

## Fixed

- **Dev server URL with its own port** - a `REDLINE_VITE_URL` that already ends in a port is used as given.
- **Mention labels cannot disguise attributes** - a mention label or class that spells out an attribute such as `data-id=...` is dropped when a report or comment is saved, and mention identity and events are unchanged.
- **Pending accounts stay out of the user list** - an account awaiting approval is no longer returned by `GET /user` or found by the user search, so it cannot be picked as a report member; admins still see pending accounts in the approvals view.
- **A mention of a pending or guest account notifies no one** - `member_mentioned` is only published for approved, non-guest users; existing bodies and stored events are left alone.

# v0.3.1 (2026-11-02)
**contract version: 3**

## Fixed

- **No repeated Basic Auth prompt** - signed-out Redline requests no longer answer 401, so the browser stops asking for credentials.
- **Broken tokens handled** - a mangled token is treated as signed out instead of failing with HTTP 500.

## Changed

- **Signed-out answers changed (contract v3)** - the API answers 403 instead of 401 when you are not signed in; the MCP endpoint keeps its 401.
- **Basic Auth reminder for agents** - with MCP on, the install, update and mcp commands remind you to exempt the MCP endpoint from Basic Auth.
- **MCP docs chapter** - `docs/12-mcp.md` covers the MCP server, including Apache and nginx Basic Auth exemptions.

# v0.3.0 (2026-10-20)
**contract version: 2**

## Added

- **MCP server for AI coding agents** - Claude Code, OpenCode, Codex, Cursor and others can read and triage reports. Turn it on with `php artisan redline:enable mcp`, then run `php artisan redline:update`.
- **`redline:mcp` token wizard** - creates and revokes agent tokens and prints a copy-paste setup for your agent.
- **Agent-friendly report creation** - agents send a page URL, a CSS selector and a pin; Redline works out the rest.
- **`redline:enable`** - list features and switch them on or off from the command line.

## Changed

- **Laravel 11 dropped** - Redline now requires Laravel 12.41.1 or newer.
- **Features are opt-in** - list them in `REDLINE_FEATURES` (replaces `REDLINE_DISABLED`); existing installs must set it once or every feature stays off.
- **Report `element` limit over MCP** - agents may send at most 512 characters.

## Fixed

- **Inactive guard hides Redline, even with a route cache** - Redline answers 404 everywhere when the guard is off.
- **Routes survive `route:cache`** - Redline routes no longer go missing from a cached route list.
- **Forbidden report submissions return 403** - instead of a server error.

# v0.2.0 (2026-10-14)
**contract version: 2**

## Added

- **Report members** - assign people to a report; claiming a report assigns you automatically.
- **Priorities** - reports carry a priority from low to critical.
- **Due dates** - reports carry a due date you can sort and filter by.
- **Laravel host-session login** - users signed in to your app are signed in to Redline, no separate login.
- **`redline:update`** - upgrades an install: backs up the database, runs migrations and re-publishes assets.
- **`redline:user` can promote and edit** - change an existing user's role, name or email.
- **Self-updating installs** - `composer update` applies new migrations and assets automatically.

## Changed

- **Contract v2** - the `has_media` filter is gone; use `screenshot:exists` or `video:exists`.
- **Emails visible to developers only** - other roles can no longer read or filter by user email.
- **Case-insensitive emails** - emails are stored lowercase and matched regardless of case.
- **Leaner report payloads** - reports no longer include the user agent.
- **Single storage backend** - the file storage backend is removed; Redline uses its SQLite database only.

## Fixed

- **Pending accounts can't sign in** - users awaiting approval are refused until approved.
- **No tokens in media URLs** - media is served with normal cookie authentication.
- **Origin check on every login mode** - not only guest registration.
- **Mentions survive saving** - @mentions are no longer stripped from report text.

# v0.1.0 (2026-08-11)
**contract version: 1**

Initial release.
