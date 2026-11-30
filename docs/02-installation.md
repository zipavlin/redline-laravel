# Installation

Redline is a Composer package that installs into an existing Laravel application - it is not a standalone app. It provides the backend (API, storage, auth) for the Redline bug-reporting widget and review dashboard; all frontend source lives in the separate [redline-app](https://github.com/zipavlin/redline-app) repository.

## Requirements

| Requirement | Version / note |
|---|---|
| PHP | `^8.3` or `^8.4` |
| Laravel | 12.41.1+ or 13.x (`illuminate/contracts` + `illuminate/database` `^12.41.1\|\|^13.0`) |
| SQLite driver | `pdo_sqlite` - required by the storage backend |

## Composer install

```bash
composer require zipavlin/redline
```

The package registers itself through Laravel's package auto-discovery (`extra.laravel.providers` → `Zipavlin\Redline\RedlineServiceProvider`), so no manual service-provider registration is needed. If auto-discovery is disabled in your app, add the provider to `bootstrap/providers.php` yourself.

> Everything the package offers is **not** active immediately after install: publishing, the artisan commands and the config are always registered, but routes and widget injection are gated by the configured guard (see [06-guards.md](06-guards.md)).

## Interactive setup - `php artisan redline:install`

The recommended path. The command walks you through auth, guard, features, email, publishing, composer updates, and the first admin user, writing the chosen values straight into `.env` (updating existing keys, appending new ones; if no `.env` is found it warns and skips the write). Provider values are stored as fully-qualified class names.

Check detailed information about each step in [08-commands.md](08-commands.md#redlineinstall)

For scripts and CI, `php artisan redline:install --silent` runs the install with no prompts and no output on success. It takes no other options and uses fixed defaults: `OpenAuthProvider`, `DebugGuardProvider` and the basic features (`REDLINE_FEATURES=screenshots,videos,comments`). It runs the migrations, publishes config and assets without overwriting existing files, and adds the composer hook (idempotent). Email setup and first-user creation are skipped. Exit code is non-zero if migration or publishing fails. Change any default later by editing `.env` or running the interactive installer.

1. **Storage** - *"Controls how data is saved."*

   There is one backend, so there is no choice: the installer makes sure
   `storage/app/redline/database/` exists, wires up the `redline` SQLite
   connection in-process, and runs

   ```bash
   php artisan migrate --path=vendor/zipavlin/redline/database/redline --database=redline
   ```

   which executes the package's numbered migrations `0001_`-`0014_` against
   `storage/app/redline/database/redline.db`.

2. **Auth provider** - *"Controls how users register and which roles they can claim."*

   | Option | Title shown | Extra prompts |
   |---|---|---|
   | Open (default) | Open (anyone can register, free role selection) | - |
   | Pin | PIN (secret code required to claim developer role) | Reporter PIN, then Developer PIN (each blank = skip; they must differ) |
   | Domain | Domain (restrict registration to allowed email domains) | Comma-separated allowed domains |
   | Approval | Approval (self-register → pending → admin approves) | - |
   | Closed | Closed (admin creates all users - no self-registration) | - |

   Writes `REDLINE_AUTH_PROVIDER`, plus `REDLINE_AUTH_PIN_REPORTER` / `REDLINE_AUTH_PIN_DEVELOPER` (Pin) or `REDLINE_AUTH_DOMAINS` (Domain) when values are given.

   > A sixth provider, `Zipavlin\Redline\Providers\Auth\CloudAuthProvider`, exists for the planned cloud storage mode but is **not offered** by the installer. Do not select it manually.

3. **Guard provider** - *"Controls when Redline (widget and dashboard) is loaded."*

   | Option | Title shown | Extra prompts |
   |---|---|---|
   | Environment (default) | Environment (active when APP_ENV=staging) | - |
   | Debug | Debug (active when APP_DEBUG=true) | - |
   | IP | IP (active when client IP is in REDLINE_GUARD_ALLOWED_IPS) | Comma-separated allowed IPs |

   Writes `REDLINE_GUARD_PROVIDER`, plus `REDLINE_GUARD_ALLOWED_IPS` for the IP guard.

4. **Features** - *"Nothing is enabled by default. Select any you want to turn on."* Multi-select from `screenshots`, `videos`, `comments`, `mcp`, `walkthrough`, `diagnostics`, `events`; pressing Enter without a selection enables none. Writes `REDLINE_FEATURES` (always, even empty).

5. **Email setup** - skipped entirely when a real mailer is already configured (default mailer is not `log`/`array`/`null` and `REDLINE_MAIL` is not `false`). Otherwise it warns - if the chosen auth provider verifies users by email (the **Domain** provider does), registration verification and password reset stay dead until a mailer exists; otherwise emails (password reset, new-report notifications) are simply skipped. Then it offers:

   | Option | What it does |
   |---|---|
   | Resend (API) - requires verifying a sending domain (DNS) | Installs `resend/resend-php`, sets `MAIL_MAILER=resend`, prompts for the API key → `RESEND_API_KEY`. Requires a DNS-verified sending domain; without one only the account's own signup email works. Laravel 11+ ships the needed `resend` entry in `config/services.php`. |
   | SMTP without DNS (recommended for staging - e.g. Mailjet) | Prompts for host (default `in-v3.mailjet.com`), port (default `587`), username, password, from address, from name (default `Redline`). Writes `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`. |
   | Skip - I'll configure a mailer later | Nothing written. Configure any Laravel mailer later, or set `REDLINE_MAIL=false` to silence the check. |

   Default selection: **Resend** when the chosen auth provider requires email verification, otherwise **Skip**. SMTP guidance includes a Mailjet walkthrough (sender verification via inbox link, no DNS) and notes alternatives (Brevo, Postmark, Mailtrap - testing only, mail never delivered).

6. **Publish config, script slot & assets**
   - *"Publish Redline config? This is not needed - you can set Redline in .env"* (default: **No**) - runs `vendor:publish --tag=redline-config`, overwriting only after a second confirmation if `config/redline.php` already exists.
   - *"Publish the redline::script view? This is not needed - you can register callbacks from your own script"* (default: **No**) - runs `vendor:publish --tag=redline-script`. The slot renders only after it is published; see [Configuration](03-configuration.md#frontend-script-slot).
   - *"Publish Redline assets to public/vendor/redline/?"* (default: **Yes**) - runs `vendor:publish --tag=redline-assets`.

7. **Composer updates** - no prompt. The installer adds the `post-autoload-dump` script
   `Zipavlin\Redline\ComposerHook::ensureCurrent` to your `composer.json`, so a later
   composer run runs `php artisan redline:update --force` automatically when the installed
   version differs from the marker file (see [Updating](#updating)). A hook that is already
   there is reported and left alone; a legacy `post-package-update` entry is replaced in the
   same write. If `composer.json` is missing or unreadable the installer only warns -
   `redline:update` offers to migrate it later.

8. **First admin user** - *"Would you like to create the first admin user?"* (default: **Yes**) - runs `php artisan redline:user` (password minimum 6 characters).

9. **Done** - prints next steps: set `APP_ENV=staging` (and `APP_DEBUG=true`) on the staging server, deploy, and visit `/redline/dashboard` to review reports.

> The installer's hint mentions `APP_DEBUG=true`, but the default `Zipavlin\Redline\Providers\Guard\EnvironmentGuardProvider` only checks `APP_ENV=staging`. `APP_DEBUG` matters only if you pick the Debug guard. See [06-guards.md](06-guards.md).

### `.env` variables written by the installer

| Variable | Example value | Purpose |
|---|---|---|
| `REDLINE_AUTH_PROVIDER` | `Zipavlin\Redline\Providers\Auth\OpenAuthProvider` | Auth provider FQCN |
| `REDLINE_AUTH_PIN_REPORTER` / `REDLINE_AUTH_PIN_DEVELOPER` | - | PIN per role (Pin provider only) |
| `REDLINE_AUTH_DOMAINS` | `example.com,acme.org` | Allowed domains (Domain provider only) |
| `REDLINE_GUARD_PROVIDER` | `Zipavlin\Redline\Providers\Guard\EnvironmentGuardProvider` | Guard provider FQCN |
| `REDLINE_GUARD_ALLOWED_IPS` | `127.0.0.1` | Allowed IPs (IP guard only) |
| `REDLINE_FEATURES` | `screenshots,comments` | Features to enable (additive - every other feature stays off) |
| `MAIL_MAILER` / `MAIL_HOST` / `MAIL_PORT` / `MAIL_USERNAME` / `MAIL_PASSWORD` / `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | - | Mailer config (Resend/SMTP step only) |
| `RESEND_API_KEY` | `re_…` | Resend API key (Resend step only) |

## Manual publishing

Only needed if you skip the installer and configure everything through `.env` yourself.

| Command | Publishes |
|---|---|
| `php artisan vendor:publish --tag=redline-config` | `config/redline.php` |
| `php artisan vendor:publish --tag=redline-script` | `resources/views/vendor/redline/script.blade.php` (optional frontend callback slot) |
| `php artisan vendor:publish --tag=redline-assets` | `public/vendor/redline/` (widget + dashboard JS/CSS bundles) |
| `php artisan vendor:publish --tag=redline-mail-views` | `resources/views/vendor/redline/mail` (editable mail templates) |

These four tags are available in **every** environment - they are not gated by the guard. If you publish the config, remember that every `env()` call in it can still be overridden from `.env`; many setups skip `redline-config` entirely and configure Redline only through environment variables.

> The storage schema is **not** created automatically at runtime - the installer runs the migrations for you. If you configured storage manually and the tables are missing, the storage layer throws a `RuntimeException` telling you to run `php artisan redline:install`. A database that exists but is *behind* the package version is not detected at boot, so run `php artisan redline:update` (or the composer hook that runs it) after every upgrade.

## Post-install checklist

- **Ignore the data directory** - add `storage/app/redline/` to `.gitignore` so report data, uploaded files and the SQLite database never reach the repository.
- **Seed the first admin** - if you skipped the first-user step, run `php artisan redline:user`. `REDLINE_AUTH_ALLOW_SELF_ADMIN` defaults to `false`, so public registration can never create an admin.
- **Check the guard** - confirm `REDLINE_GUARD_PROVIDER` matches your intent (default `Zipavlin\Redline\Providers\Guard\EnvironmentGuardProvider`, active only when `APP_ENV=staging`). If some staging routes should never show the widget, set `REDLINE_GUARD_EXCLUDE` (see [06-guards.md](06-guards.md)).
- **Verify activation on staging** - deploy with `APP_ENV=staging` and confirm the widget injects on a test page and `/redline/dashboard` loads. If nothing appears, check the guard config first - the widget/API are gated; the dashboard shell is not.
- **Mail** - if you skipped email setup, either configure a Laravel mailer or accept that password-reset and new-report emails are silently skipped (set `REDLINE_MAIL=false` to disable them entirely; see [09-emails.md](09-emails.md)).

## Updating

After a `composer update` brings in a new Redline version, apply it with:

```bash
php artisan redline:update
```

The command verifies the install (on a fresh host it points you at
`redline:install` instead - an update never creates the database), reports
and runs only the pending package migrations with a pre-migration SQLite
backup, re-publishes assets with `--force`, offers to re-publish a published
config or mail views (never overwritten under `--force`), migrates the
composer hook to `post-autoload-dump` (silently under `--force`), and clears
the config/view/route caches. It is idempotent and safe to re-run. Flags:
`--force` (`-F`) for deploy scripts, `--dry-run` to preview,
`--no-backup` to skip the backup. Full details in
[08-commands.md](08-commands.md#redlineupdate).

### Automatic updates via composer

`redline:install` writes a `post-autoload-dump` script into the host's
`composer.json`:

```json
"scripts": {
    "post-autoload-dump": [
        "Zipavlin\\Redline\\ComposerHook::ensureCurrent"
    ]
}
```

Composer runs it after every composer run (a `composer update`, a plain
`composer dump-autoload`, ...); the hook shows up once in composer's output
instead of once per updated package, and it shells out to
`php artisan redline:update --force` in a fresh process only when the installed
package version differs from the marker file written after the last successful
install/update. A missing marker counts as drift, so the first composer run
after an install or a package bump brings the schema and assets current and the
hook stays silent afterwards. The spawned output streams live (migrations,
assets, caches) and the hook never fails the composer command - a failed
artisan run is reported on stderr and left for you to re-run by hand.

When Redline is not installed yet (a plain `composer require
zipavlin/redline` before the installer ran), the spawned `redline:update`
prints `Redline is not installed - run php artisan redline:install to set up
Redline.` instead of failing - `php artisan redline:install` owns the initial
setup and writes the marker afterwards.

> Adding or removing the entry re-encodes your whole `composer.json` in
> Composer's own pretty format: indentation (4 spaces), spacing and the trailing
> newline are normalized, while key order and every value are preserved.

- **Pre-existing installs** - `redline:update` offers to migrate the legacy
  `post-package-update` entry to `post-autoload-dump` (default **Yes**; applied silently
  under `--force`); answering no just leaves it for a later run.
- **Opting out of execution** - set `REDLINE_SKIP_UPDATE_HOOK=true`
  (see [Configuration](03-configuration.md)) to keep the entry but skip the run.
- **Removal** - `redline:remove` deletes only the Redline entries (both the legacy
  and the per-run one), leaving any other listener intact.

## Uninstalling

```bash
php artisan redline:remove
```

`redline:remove` wipes everything Redline-related. It asks you to type the app name (derived from `app.url` - the first hostname label, falling back to `redline`) to confirm, or pass `--force` to skip the prompt. It then, in order:

1. **Removes storage** - deletes `storage/app/redline/` (refuses to delete anything outside `storage/app`).
2. **Removes published assets** - `public/vendor/redline/`.
3. **Removes published config and mail views** - `config/redline.php` and `resources/views/vendor/redline/`.
4. **Removes the composer hook** - drops only the Redline `post-package-update` and `post-autoload-dump` entries from `composer.json` (any other listener survives); a missing or unreadable `composer.json` only warns.
5. **Strips `REDLINE_*` entries** from `.env`.
6. **Scans for manual clean-ups** - searches your project's `*.php` files (excluding `vendor`, `node_modules`, `storage`, `bootstrap/cache`) for `ShowRedlineWidget`, `Zipavlin\Redline` and `RedlineServiceProvider` references and lists each match for you to remove by hand (e.g. a manually registered provider in `bootstrap/providers.php`).
7. **Optionally removes the package** - asks whether to run `composer remove zipavlin/redline`; with `--force` the prompt is skipped and the package is removed automatically. If the automatic removal fails it prints the manual `composer remove` command.

After it finishes, check your app boots cleanly without the package.

## Related

- [01-introduction.md](01-introduction.md) - what Redline is and how it fits together
- [03-configuration.md](03-configuration.md) - every environment variable and config key
- [04-storage.md](04-storage.md) - storage backend (SQLite)
- [05-authentication.md](05-authentication.md) - auth providers, JWT, CSRF
- [06-guards.md](06-guards.md) - when the widget and API are active
- [08-commands.md](08-commands.md) - all artisan commands
- [09-emails.md](09-emails.md) - mail behavior and templates
- [api.md](07-resources.md) - the API resources
- [11-widget-dashboard.md](11-widget-dashboard.md) - the Blade shells and assets
