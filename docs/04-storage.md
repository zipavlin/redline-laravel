# Storage

Redline persists reports, users, comments, members and media in a single
local backend: Eloquent models on a dedicated SQLite connection named `redline`,
plus uploaded media under `storage/app/{path.base}`. There is no pluggable
storage provider - custom storage backends are **not supported**.

## Database storage

`Zipavlin\Redline\Providers\Storage\StorageProvider` - Eloquent models on a
dedicated SQLite connection named `redline`. All seven models
(`User`, `Report`, `Screenshot`, `Video`, `Comment`, `Token`, `Event`) are single
concrete Eloquent models in `src/Models/`. The report↔user pivot
(`redline_members`) is a plain `belongsToMany` on the report - it has no model
of its own.

### Where the database lives

The connection points at `databasePath() . '/redline.db'`, where `databasePath()`
resolves to `storage_path('app/{path.base}/{path.database}')`. With the default
configuration that is:

```
storage/app/redline/database/redline.db
```

> The location is fully configurable via `REDLINE_STORAGE_PATH_BASE` and
> `REDLINE_STORAGE_PATH_DATABASE`.

The connection is created at boot and is skipped if `database.connections.redline`
is already configured (the test suite injects `:memory:` this way).

### Migrations

- Schema lives in numbered migrations `database/redline/0001_…0016_`
  (`0001_create_redline_users_table` …
  `0016_make_redline_events_actor_id_nullable`) - numbered, **not** timestamped.
  `0013` replaces the report's flat `browser` column with a nullable
  `system` JSON column, backfilling existing browser data into the new
  `system.browser` / `system.os` sections before dropping the old column.
  `0014` adds `redline_events`, the append-only event log: uuid `id`,
  `type`, `report_id`, `subject_type`/`subject_id`, `actor_id`, `context`
  JSON, `report_snapshot` JSON and `created_at`, indexed on
  `(report_id, created_at)`, `(type, created_at)` and `(actor_id, created_at)`.
  `report_id` is nullable and a foreign key to `redline_reports.id` with null on
  delete, so an archived report keeps its events anchored and a purged one keeps
  them with `report_id` null and the snapshot written at purge time; it is
  the only foreign key on the table.
  `0015` adds the indexed, nullable `redline_reports.deleted_at` archive marker.
  `0016` makes `redline_events.actor_id` nullable: a CLI purge has no Redline user
  behind it.
- For a file database the schema is **not** migrated at runtime. Boot only proves
  Redline was installed - it does **not** check per-migration drift. If the database
  file is missing, boot throws:

  > `RuntimeException: Redline database not found at [storage/app/redline/database/redline.db]. Run \`php artisan redline:install\` to set up the database.`

  and if the file exists but the `redline_reports` table is absent:

  > `RuntimeException: Redline database tables not found. Run \`php artisan redline:install\` to set up the database.`

  `redline:install` creates the schema by running `php artisan migrate
  --path=vendor/zipavlin/redline/database/redline --database=redline`. On an
  already-installed host, `php artisan redline:update` applies only the
  pending package migrations (with a pre-migration SQLite backup), then
  re-publishes assets and clears stale caches - see
  [Commands](08-commands.md#redlineupdate). The installer registers
  `redline:update` as a composer `post-autoload-dump` listener, so a plain
  composer run executes it automatically - exactly once per run, only when the
  installed version drifted from the marker file
  (`REDLINE_SKIP_UPDATE_HOOK` opts out).
- **A stale-but-installed database boots.** Since boot checks only the base table,
  an install predating a later migration - a missing `redline_members` table, a
  missing `priority`, `due_at` or `system` column, or a missing `redline_events`
  table - no longer throws at boot. Keeping the
  schema current therefore relies entirely on `redline:update` having run; run it
  (or let the composer hook run it) after every package upgrade.
- In-memory databases (`:memory:`) auto-migrate at boot - this is how the
  package's own test suite gets its schema.

### Requirements

- PHP `pdo_sqlite` extension (the connection driver is `sqlite`).

## Storage layout

All local files live under `storage/app/{path.base}`. The four path keys under
`config('redline.storage.path')`:

| Variable | Default | Purpose |
|---|---|---|
| `REDLINE_STORAGE_PATH_BASE` | `redline` | Root directory under `storage/app/` |
| `REDLINE_STORAGE_PATH_SCREENSHOTS` | `screenshots` | Uploaded PNG screenshots |
| `REDLINE_STORAGE_PATH_VIDEOS` | `videos` | Uploaded video files |
| `REDLINE_STORAGE_PATH_DATABASE` | `database` | SQLite database file |

Default resulting tree:

```
storage/app/redline/
├── screenshots/          # {ordered-uuid}.png
├── videos/               # {uuid}.{mp4|webm}
└── database/
    └── redline.db        # SQLite database
```

The directories are created automatically by the provider's `boot()`.

## Media files

Uploaded media is private by design: original filenames are discarded, files are
renamed to `{uuid}.{ext}` at rest, and they are served **only** through the
package's binary controller routes - never through public/static URLs.

### Naming & constraints

| Kind | Endpoint | Stored as | Validation |
|---|---|---|---|
| Screenshot | `POST /redline/api/report/{report}/screenshot` | `{ordered-uuid}.png` | `mimes:png`, ≤ 5120 KB (5 MB) |
| Video | `POST /redline/api/report/{report}/video` | `{uuid}.{ext}` | ≤ 51200 KB (50 MB) |

- The screenshot filename is a UUID plus `.png` (extension fixed by the storage
  handler). The video extension is derived from the MIME type:
  `video/mp4`, `video/quicktime` and `video/x-m4v` → `.mp4`, anything else →
  `.webm`. The video validation itself does **not** whitelist MIME types.
- **One attachment per kind per report**: a second screenshot or video upload
  against the same report returns `409 Conflict`
  ("Screenshot already exists for this report." / "Video already exists for this report.").
- Both `store` endpoints are feature-gated - enable with
  `REDLINE_FEATURES=screenshots,videos` (see [Configuration](03-configuration.md)).

### Private serving

Binaries stream via `response()->file()` through authenticated routes, both
inside the auth + CSRF middleware group:

- `GET /redline/api/report/{report}/screenshot/{screenshot}/binary`
- `GET /redline/api/report/{report}/video/{video}/binary`

`VIEW` permission is required. There are no public routes for these files.
Archiving a report leaves its screenshot/video files on disk; `redline:purge` deletes
them for one report, and `redline:remove` wipes the whole storage directory.

## Backup & git

- **Git**: keep `storage/app/redline/` out of the host app's git history - add it
  to `.gitignore`. It contains the SQLite database (which includes user accounts
  with password hashes) and user-submitted media.
- **Backup**: back up the whole `storage/app/redline/` directory - the database
  file plus `screenshots/` and `videos/`. Restoring the directory restores both
  data and media, so database and files stay in sync.

## Related

- [Installation](02-installation.md) - `redline:install` setup flow
- [Configuration](03-configuration.md) - all environment variables
- [Resources](07-resources.md) - report/screenshot/video API endpoints
- [Commands](08-commands.md) - `redline:install`, `redline:update`, `redline:user`, `redline:remove`
