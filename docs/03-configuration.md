# Configuration

All Redline settings are read from `config/redline.php`, published to the host app via `php artisan vendor:publish --tag=redline-config`. The published file is the surface you edit; each value is backed by an environment variable that is read at boot, so changing `.env` requires a restart (or `php artisan config:clear`) to take effect.

Two things to keep in mind:

> - The published config is **not** the complete source of truth. Several knobs are read directly via `env()` in package code and never appear in the published file - they are collected in [Env-only variables](#env-only-variables) below.
> - Some comments inside `config/redline.php` are stale. Where a comment and the code disagree, this chapter documents the **code** - see the guard default in the table below and the feature list in [Feature flags](#feature-flags).

## Full environment variable reference

Every key in `config/redline.php` and the env var that backs it:

| Variable | Default | Purpose |
|---|---|---|
| `REDLINE_PATH` | `redline` | URL prefix for all Redline routes (`/redline/api/...` and the dashboard at `/redline`). See [Changing the URL prefix](#changing-the-url-prefix). |
| `REDLINE_STORAGE_PATH_BASE` | `redline` | Base directory under `storage/app/` where Redline stores its data. |
| `REDLINE_STORAGE_PATH_SCREENSHOTS` | `screenshots` | Subdirectory for screenshot uploads. |
| `REDLINE_STORAGE_PATH_VIDEOS` | `videos` | Subdirectory for video uploads. |
| `REDLINE_STORAGE_PATH_DATABASE` | `database` | Subdirectory for the SQLite database file (`redline.db`). |
| `REDLINE_GUARD_PROVIDER` | `Zipavlin\Redline\Providers\Guard\EnvironmentGuardProvider` | Guard provider class deciding *when* Redline is active. Default is active when `APP_ENV=staging` **only** - the `APP_DEBUG` condition in the config comment is stale, the code checks nothing else. See the [Guards chapter](06-guards.md). |
| `REDLINE_GUARD_EXCLUDE` | *(none)* | Comma-separated paths skipped for widget injection and API. Pattern forms: exact match or any subpath; trailing `/*` excludes subpaths only (parent not excluded); other `*` patterns are `fnmatch` globs. Full semantics in the [Guards chapter](06-guards.md). |
| `REDLINE_AUTH_PROVIDER` | `Zipavlin\Redline\Providers\Auth\OpenAuthProvider` | Auth provider class deciding how users register and claim roles. See the [Authentication chapter](05-authentication.md). |
| `REDLINE_AUTH_TOKEN` | `3600` | JWT TTL in seconds (1 hour). |
| `REDLINE_AUTH_REMEMBER_TOKEN` | `2592000` | JWT TTL in seconds when "Remember me" is selected at login (30 days). |
| `REDLINE_AUTH_GUEST` | `false` | When `true`, `POST /redline/api/report` accepts unauthenticated submissions, attributed to a shared guest user. |
| `REDLINE_AUTH_ALLOW_SELF_ADMIN` | `false` | Security default: public registration can **never** create an admin; seed the first admin via `php artisan redline:user`. Set `true` only on trusted internal networks to let the first developer bootstrap the admin account. |
| `REDLINE_AUTH_PIN_REPORTER` | *(none)* | `PinAuthProvider`: PIN that grants the `reporter` role. |
| `REDLINE_AUTH_PIN_DEVELOPER` | *(none)* | `PinAuthProvider`: PIN that grants the `developer` role. |
| `REDLINE_AUTH_DOMAINS` | *(none)* | `DomainAuthProvider`: comma-separated allowed email domains for registration. |
| `REDLINE_COOKIE_SECURE` | `true` | `Secure` flag on the auth and CSRF cookies. |
| `REDLINE_COOKIE_SAME_SITE` | `lax` | `SameSite` attribute on the auth and CSRF cookies. |
| `REDLINE_COOKIE_DOMAIN` | *(none)* | Cookie domain override (default: host-app behavior). |
| `REDLINE_AUTH_GUEST_ORIGINS` | *(none)* | Comma-separated widget origins allowed to submit guest reports. When set, an anonymous `POST /redline/api/report` must present a matching `Origin` (or `Referer`) header or the request's own scheme+host. |
| `REDLINE_AUTH_GUEST_THROTTLE` | `20` | Per-minute per-IP rate limit for guest report submissions (backs the `redline-guest` limiter). |
| `REDLINE_ALLOWED_ORIGINS` | *(none)* | Escape hatch for cookie-mutation `Origin` checks behind reverse proxies: comma-separated extra origins accepted when the request's scheme+host differs from the browser-visible origin. |
| `REDLINE_FEATURES` | *(none)* | Comma-separated features to enable. Every feature is **off** until it is listed. Accepted values are exactly `screenshots, videos, comments, mcp, walkthrough, diagnostics` - see [Feature flags](#feature-flags). |

Two auth-cookie keys have no env backing and can only be changed by editing the published config: `auth.cookie.name` (default `redline_token`) and the CSRF pair `auth.csrf_cookie` / `auth.csrf_header` (defaults `redline_csrf` / `X-Redline-CSRF`).

## Env-only variables

These knobs are read directly via `env()` in package code and **never appear in the published config**. Set them in `.env`:

| Variable | Default | Purpose |
|---|---|---|
| `REDLINE_MAIL` | `true` | Kill switch for all Redline emails (new-report, password-reset, user-invitation, verify). Parsed with `FILTER_VALIDATE_BOOLEAN`, so `false`, `0`, `off` all disable. Emails are best-effort anyway - see the [Emails chapter](09-emails.md). |
| `REDLINE_AUTH_THROTTLE` | `10` | Per-minute per-IP rate limit on the public auth endpoints (login/register/verify), backing the `redline-auth` limiter. Blunts PIN/password brute-forcing and email enumeration. |
| `REDLINE_BOOTSTRAP_THROTTLE` | `120` | Per-minute per-IP rate limit on the public bootstrap endpoint, backing the `redline-bootstrap` limiter. Generous on purpose: the widget fetches it on every host page load. |
| `REDLINE_GUARD_ALLOWED_IPS` | *(none)* | Comma-separated client-IP allowlist for `Zipavlin\Redline\Providers\Guard\IpGuardProvider` - active only when the client IP intersects the list. Read in the provider itself, so it applies even when `REDLINE_GUARD_PROVIDER` is omitted (default guard ignores it). |
| `REDLINE_VITE_URL` | *(none)* | Dev-only: base URL of the Vite dev server; the package appends `:5173` to it when the value has no explicit port (a value with a port is used as given) and serves the frontend from there instead of the published assets. Set only in local development. |
| `REDLINE_SKIP_UPDATE_HOOK` | *(none)* | When truthy, the composer `post-autoload-dump` listener (`Zipavlin\Redline\ComposerHook`) skips running `php artisan redline:update --force` from every composer run. Parsed with `FILTER_VALIDATE_BOOLEAN`, so `1`, `true`, `yes` and `on` all skip; unset, `0` and `false` do not. The `composer.json` entry itself is left in place - see [Installation](02-installation.md#automatic-updates-via-composer). |

## Optional host-side knobs

`config('redline.api.max_rows')` is an opt-in row ceiling for unpaginated index responses. It is **off by default** - omitting `paginate[per_page]` entirely returns every matching row with no bound. To cap that, add a key a host app supplies by editing the published config (it is not present by default):

```php
// config/redline.php (host app)
'api' => [
    'max_rows' => 500, // cap unpaginated index responses at 500 rows
],
```

An explicit `per_page` is unaffected: it is still honored and capped at 100. See the [Resources chapter](07-resources.md) for the full query grammar.

## Report system data

Reports carry a `system` map of named sections instead of a single `browser`
value: the widget contributes `browser` and `os`, the backend derives a
`server` section itself, and a host may contribute additional named sections
with the report payload. The map is developer-only on read and
`browser.user_agent` is stripped for every role, including developers; a
reporter's response carries no `system` key at all. With the `diagnostics`
feature on, the widget also contributes `console` and `network` (see
[Runtime diagnostics](#runtime-diagnostics)). The wire shape is in the
[Resources chapter](07-resources.md).

The `server` section is derived from `config('app.url')`, **not** from the
incoming request: it is written only when the report's `url` names the same
host as `app.url` (ports ignored) and that url resolves to a real,
non-fallback GET route with a controller action. This is a documented trade,
not a bug: **a host behind a reverse proxy whose public page host differs
from `app.url` gets no `server` section on any report filed from that
host.** Align `app.url` with the public host if you want the section.
Reports naming an unresolvable page - a 404, a fallback route, a closure
action, a method mismatch - simply omit the section too.

### Runtime diagnostics

The `diagnostics` feature makes the widget capture page failures and attach
them to the report's `system` map: console errors and failed requests are
recorded on the page and sent with the report as the `console` and `network`
sections. It is **off** until `diagnostics` is listed in `REDLINE_FEATURES`;
while it is off, Redline leaves the page's console and network calls alone.
`system` is returned to developers only, never to reporters, so the captured
data is developer-only with the same limit as the rest of the map.

The backend also renders `data-redline-capture` on the widget's production
script tag while the feature is on, so the widget can start recording when the
script evaluates rather than after bootstrap resolves.

To turn it off, remove `diagnostics` from `REDLINE_FEATURES` - or run
`php artisan redline:enable --disable=diagnostics` - and reload the config.

## Frontend script slot

A host that wants to ship its own JavaScript with the widget can publish the
`redline::script` view:

```
php artisan vendor:publish --tag=redline-script
```

`php artisan redline:install` offers the same publication. The stub is written to
`resources/views/vendor/redline/script.blade.php` and rendered after the
`<redline-widget>` element and before the widget bundle, on every page the widget
is injected into. Nothing renders until it is published, so an unpublished host
gets no inline script and a strict CSP logs no violation.

The slot runs **before** the widget bundle, so register from the `redline-ready`
event rather than calling `window.Redline` directly:

```blade
<script @if ($nonce) nonce="{{ $nonce }}" @endif>
    addEventListener('redline-ready', (event) => event.detail.onSystemData((element) => {
        return { my_section: 'value' };
    }), { once: true });
</script>
```

The callback runs each time someone opens the report composer, with the selected
page element (or `null`), and returns named sections that are merged into the
report's `system` map. The file is executable by design - treat it as code and
never feed it user input. Code that runs after the widget bundle can call
`window.Redline.onSystemData(fn)` directly instead.

For CSP-constrained hosts, call Laravel's `Vite::useCspNonce()` as usual: the
nonce is put on the widget's script tags (development and production) and passed
to the slot as `$nonce`. When there is no nonce, no `nonce` attribute is rendered.
Generate the nonce per request in the host's middleware - a fixed, reused nonce
is copyable and defeats the policy.

## Cookies & CSRF

The JWT is delivered **exclusively as an HttpOnly cookie** - never in JSON bodies. A second, non-HttpOnly cookie carries the double-submit CSRF value.

- `redline_token` - HttpOnly cookie holding the HS256 JWT (secret = `app.key`, decoded when `base64:`-prefixed). Same-origin dashboard auth. Name changeable only via the published config `auth.cookie.name`.
- `redline_csrf` - non-HttpOnly cookie set alongside the auth cookie. State-changing, cookie-authenticated requests must echo its value in the `X-Redline-CSRF` header (double-submit CSRF).
- Bearer-authenticated requests (cross-origin widget, cloud) **skip CSRF** - the `Authorization: Bearer` header is the proof.
- Both cookies are exempted from Laravel's cookie encryption so middleware and the widget/dashboard JS can read the raw values.

Cookie attributes, all env-backed (see the main table): `Secure` (`REDLINE_COOKIE_SECURE`, default `true`), `SameSite` (`REDLINE_COOKIE_SAME_SITE`, default `lax`), domain (`REDLINE_COOKIE_DOMAIN`, default none), and a hardcoded `path` of `/`.

## Rate limiting

Three named limiters serve the HTTP surface, all per-minute per-IP:

| Limiter | Applied to | Knob | Default |
|---|---|---|---|
| `redline-auth` | Login / register / verify endpoints | `REDLINE_AUTH_THROTTLE` (env-only) | 10/min/IP |
| `redline-guest` | Anonymous `POST /report` submissions (guest mode) | `REDLINE_AUTH_GUEST_THROTTLE` → `redline.auth.guest_throttle` | 20/min/IP |
| `redline-bootstrap` | Public bootstrap endpoint | `REDLINE_BOOTSTRAP_THROTTLE` (env-only) | 120/min/IP |

The guest limiter is enforced inside `RedlineApiAuth` itself; the other two are registered on the route groups.

Two more serve the MCP endpoint, in pinned order, per [MCP Server](12-mcp.md):

| Limiter | Applied to | Knob | Default |
|---|---|---|---|
| `redline-mcp-ip` | Pre-auth (flood/log-noise control, not brute-force defence) | `REDLINE_MCP_IP_THROTTLE` (env-only) | 240/min/IP |
| `redline-mcp` | After auth, keyed `user id` with IP fallback | `REDLINE_MCP_THROTTLE` (env-only) | 120/min |

## Feature flags

`REDLINE_FEATURES` is a comma-separated, additive list: a feature is **off** unless its value appears. A fresh install therefore enables nothing until `redline:install`, `redline:enable` or a hand edit of `.env` lists some.

Accepted values - exactly these six:

- `screenshots`
- `videos`
- `comments`
- `mcp` (an MCP server at `/{REDLINE_PATH}/api/mcp` - see [MCP Server](12-mcp.md))
- `walkthrough` (the widget may run a first-run product walkthrough for authenticated users)
- `diagnostics` (console errors and failed requests captured from the page and attached to reports - see [Runtime diagnostics](#runtime-diagnostics))

An unknown value is a config error (`Unknown Redline feature(s): …`) thrown at boot and wherever the list is read - it is never silently dropped. `files` was removed in version 5: a host that still lists it fails at boot with a message naming the value, so remove it from `REDLINE_FEATURES` (or set the list with `php artisan redline:enable` once the application boots), then delete the cached config at `bootstrap/cache/config.php` - `config:clear` cannot run while the application fails to boot.

Example:

```env
REDLINE_FEATURES=screenshots,comments
```

Toggle with `php artisan redline:enable` (list current state) and enable/disable by name.

`walkthrough` is the one feature that stores a per-user preference: the first
time the widget offers the tour to a signed-in user, Redline records the answer
so the prompt does not return (the account menu can replay it). Guests are
never prompted. Installs upgraded from a version without the preference need
`php artisan redline:update` once so the new user flag exists.

## Changing the URL prefix

`REDLINE_PATH` (default `redline`) controls the URL prefix for every Redline route:

- API: `/redline/api/...` → `/{REDLINE_PATH}/api/...`
- Dashboard shell: `/redline` → `/{REDLINE_PATH}`

## Related

- [Introduction](01-introduction.md)
- [Installation](02-installation.md)
- [Storage](04-storage.md)
- [Authentication](05-authentication.md)
- [Guards](06-guards.md)
- [Resources / API](07-resources.md)
- [Commands](08-commands.md)
- [Emails](09-emails.md)
- [Widget & Dashboard](11-widget-dashboard.md)
