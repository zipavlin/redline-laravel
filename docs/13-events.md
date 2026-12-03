# Events

Redline publishes a named event for report-scoped writes. A host application
listens with an ordinary Laravel listener and reacts in its own code - the
classic case is creating a Trello card when a report is filed. Events are
opt-in: nothing dispatches until the `events` feature is enabled.

```env
REDLINE_FEATURES=events
```

or, equivalently:

```bash
php artisan redline:enable events
```

## The event classes

Event classes live in `Zipavlin\Redline\Events` and are the host-facing
contract: a class name or payload change is flagged as breaking in the
changelog.

Every event carries the same six members:

| Field | Type | Meaning |
|---|---|---|
| `actor` | `Zipavlin\Redline\Models\User`, `null` | The user whose write produced the event. `null` only on `ReportDeleted`: a CLI purge has no Redline user behind it. |
| `report` | `Zipavlin\Redline\Models\Report` | The report the write belongs to, as a model. On `ReportDeleted` it is the in-memory report as it was before the purge, attributes intact. |
| `record` | `Zipavlin\Redline\Models\Event`, `null` | The `redline_events` row stored for this event, attached before any listener runs. `null` only when storage failed; the write and the dispatch still stand. |
| `created_at` | `Illuminate\Support\Carbon` | The stored row's `created_at`, or the emit time when no row was stored. Never `null`. |
| `level` | `Zipavlin\Redline\Enums\EventLevel` | How much detail the event carries, 1-4; see [Levels](#levels). |
| `message()` | `string` | A one-line summary of the event. A method, not a property, and nothing is stored for it. |

On top of those, each class carries its own typed properties:

| Class | `type` | Extra payload | When |
|---|---|---|---|
| `ReportCreated` | `report_created` | - | A report is filed over HTTP or through the MCP `report_create` tool. |
| `ReportBodyUpdated` | `report_body_updated` | - | The author rewrites the body. |
| `ReportStatusChanged` | `report_status_changed` | `from`, `to` (`Status`) | The status moves; the Claim's acceptor assignment rides this event, never one of its own. |
| `ReportPriorityChanged` | `report_priority_changed` | `from`, `to` (priority value) | The priority is set. |
| `ReportDueAtChanged` | `report_due_at_changed` | `from`, `to` (UTC ISO instant or `null`) | The deadline is set or cleared. |
| `ReportArchived` | `report_archived` | - | A report is archived: it leaves the working lists but stays readable. |
| `ReportRestored` | `report_restored` | - | An archived report returns to the working list. |
| `ReportDeleted` | `report_deleted` | `snapshot` | A report is purged for good by `redline:purge`; its events remain, anchored to nothing. |
| `CommentCreated` | `comment_created` | `comment` (`Comment`) | A comment is posted over HTTP or through the MCP `comment_create` tool. |
| `CommentBodyUpdated` | `comment_body_updated` | `comment` | The comment's author rewrites the body. |
| `CommentDeleted` | `comment_deleted` | `comment` | The comment's author or an admin deletes it. |
| `ScreenshotAttached` | `screenshot_attached` | `screenshot` (`Screenshot`) | A report's screenshot is uploaded. |
| `VideoAttached` | `video_attached` | `video` (`Video`) | A report's video is uploaded. |
| `MembersAdded` | `members_added` | `memberIds` (`list<string>`) | Members are added. |
| `MembersRemoved` | `members_removed` | `memberIds` (`list<string>`) | Members are removed. |
| `MemberMentioned` | `member_mentioned` | `mentioned` (`User`), `subject` (`Report` or `Comment`), `subjectType` (`'report'` or `'comment'`) | A report or comment body @-mentions a user; one event per person. |

## The default message

`message()` is meant to be shown as-is - in an activity feed, a notification,
a chat message - and ends without a period. The shapes below use `{actor}` for
`$event->actor->name`, `{title}` for the report title (the snapshot title once
the report row is gone) and `{name}` for a mentioned user's name.

| Class | `message()` |
|---|---|
| `ReportCreated` | `{actor} created report {title}` |
| `ReportBodyUpdated` | `{actor} updated the body of report {title}` |
| `ReportStatusChanged` | `{actor} changed report {title} from {from} to {to}` |
| `ReportPriorityChanged` | `{actor} changed the priority of report {title} from {from} to {to}` |
| `ReportDueAtChanged` | `{actor} changed the due date of report {title} to {to}` (`no due date` when cleared) |
| `ReportArchived` | `{actor} archived report {title}` |
| `ReportRestored` | `{actor} restored report {title}` |
| `ReportDeleted` | `{actor} deleted report {title}` - `The purge command` when there is no actor |
| `CommentCreated` | `{actor} commented on report {title}` |
| `CommentBodyUpdated` | `{actor} edited a comment on report {title}` |
| `CommentDeleted` | `{actor} deleted a comment on report {title}` |
| `ScreenshotAttached` | `{actor} attached a screenshot to report {title}` |
| `VideoAttached` | `{actor} attached a video to report {title}` |
| `MembersAdded` | `{actor} added {n} member(s) to report {title}` |
| `MembersRemoved` | `{actor} removed {n} member(s) from report {title}` |
| `MemberMentioned` | `{actor} mentioned {name} in report {title}` (`in a comment on report {title}` for a comment mention) |

Events are dispatched after the write stands, and only when the write changed
something: a retried or repeated request that leaves the stored values identical
dispatches nothing. The base class implements
`ShouldDispatchAfterCommit`, so a dispatch inside a host-wrapped transaction
waits for the commit. Redline also stores each event as a row in
`redline_events` before the dispatch; that storage is best-effort and never
fails the write. Stored rows older than `redline.events.retention_days`
(`REDLINE_EVENTS_RETENTION_DAYS`, default 90) are pruned at most once a day;
a window of zero keeps everything while new events still store.

## Levels

Every event has a level, so a feed can offer "key changes only" and widen from
there. The level is derived from the event type, quietest first:

| Level | Name | Events | A feed uses it for |
|---|---|---|---|
| 1 | key | `report_status_changed`, `report_priority_changed`, `report_due_at_changed`, `report_deleted`, `report_archived`, `report_restored` | The state of a report: moves, deadlines, removals, returns. |
| 2 | people | `member_mentioned`, `members_added`, `members_removed` | Who was told or brought in. |
| 3 | content | `report_body_updated`, `comment_body_updated`, `comment_deleted`, `screenshot_attached`, `video_attached` | What was said, edited, removed or attached. |
| 4 | everything | `report_created`, `comment_created` | Every entry a report produces. |

`$event->level` carries it as `Zipavlin\Redline\Enums\EventLevel` (`KEY`,
`PEOPLE`, `CONTENT`, `EVERYTHING`) and compares as an integer. To filter stored
rows, turn the level into its types:

```php
use Zipavlin\Redline\Models\Event;
use Zipavlin\Redline\Support\Events;

$rows = Event::query()
    ->whereIn('type', Events::typesUpTo(2))
    ->orderByDesc('created_at')
    ->get();
```

`typesUpTo()` accepts the integer or the enum and throws for a value outside
1-4. The table is not stored: the level comes from the type, so changing the
mapping later needs no backfill.

## Mentions

A mention is written by the dashboard's editor as a mention span in the stored
body, with its attributes kept separate:

```html
<span data-type="mention" data-id="{user id}" data-label="Name"
      data-mention-suggestion-char="@" class="mention">@Name</span>
```

`data-id` is identity: user names are not unique, so the id is the safe key.
`data-label` and the visible text are decoration only; the sanitizer drops a
label that reads as an attribute (a `name=` token after whitespace or at the start), so a crafted
label cannot pose as one. Consumers read the attribute map and never the tag
text: a mention is a span whose `data-type` is `mention` and whose `data-id`
names a user, whatever its label or text says. Redline publishes one
`member_mentioned` per mentioned user: `mentioned` is that user, `subject` is
the report or the comment whose body named them, and `subjectType` says which.
The stored row keeps the id in `context.user_id`, which is also what the dedupe
reads - so a change to the span's markup or label can never notify the same
person twice.

A person is named once per subject, the subject being the report for a report body
and the comment for a comment body: the event is emitted only when `redline_events`
holds no `member_mentioned` row for that same subject and user. Re-saving a body,
removing a mention and adding it back, or any later edit that keeps it therefore
emits and stores nothing; an edit that introduces a name emits exactly one event
for it. The actor is never named, and an id that matches no user, a pending
account or a guest is dropped.
Nothing is emitted while the `events` feature is off.

## Relations

Stored events are ordinary Eloquent models (`Zipavlin\Redline\Models\Event`), so a
host that reads `redline_events` directly can walk them:

- `Event::report()` - the report the event belongs to; archived reports resolve, and it
  is `null` only after a purge. The same row is on the event as `$event->record`.
- `Event::actor()` - the user whose write produced it.
- `Report::events()` - the events stored for a report.

`context` holds the event's scalar payload under the same keys as ever: `from`/`to`
on the report changes, `user_ids` on the member changes, `user_id` on a mention, and
the snapshot on `report_deleted`.

### The purge and the report snapshot

`report_id` is a real foreign key to `redline_reports.id` with null on delete. Archiving
and restoring leave it in place, so an archived report's events stay anchored to it. Only
`redline:purge` removes the row: before the force delete it writes the report as it was
onto every stored event of that report - the purge snapshot is the only non-null value
`report_snapshot` ever holds, and the event store copies it onto the new `report_deleted`
row too - and the delete then nulls `report_id`.

| Key | Value |
|---|---|
| `title` | The body's first line, the same short title the API returns. |
| `location` | The page the report was filed on. |
| `url` | The URL the report was filed on. |
| `status` | The status at purge. |
| `author` | The author's name. |

`ReportDeleted` is emitted after the row is gone, by `ReportActions::purge()` only, with a
null actor. Its `report` is the in-memory model of the removed row, attributes intact,
and `snapshot` is the same flat array its stored row holds in both `context` and
`report_snapshot`; `message()` falls back to `The purge command deleted report {title}`. A
queued listener cannot receive this event at all (Laravel restores `report` with
`firstOrFail()`), so handle it synchronously and read `snapshot` for the report's identity.

## Listening

Register the listener the normal Laravel way, for example in
`AppServiceProvider::boot()`:

```php
use Illuminate\Support\Facades\Event;
use Zipavlin\Redline\Events\ReportCreated;

Event::listen(ReportCreated::class, CreateTrelloCard::class);
```

A synchronous listener runs inside the request, but a listener that throws
never fails the write it follows: Redline logs a warning and the write stands.
Inside a host-wrapped transaction the dispatch defers to commit time, outside
Redline's try/catch, so a throwing listener surfaces to the host after the
write has committed and Redline logs nothing.
Queue outbound calls with `ShouldQueue` anyway, so a slow or failing API cannot
delay the request:

```php
namespace App\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Http;
use Zipavlin\Redline\Events\ReportCreated;

class CreateTrelloCard implements ShouldQueue
{
    public function handle(ReportCreated $event): void
    {
        Http::withToken(config('services.trello.token'))->post('https://api.trello.com/1/cards', [
            'idList' => config('services.trello.list'),
            'name' => $event->message(),
            'desc' => $event->report->url,
        ]);
    }
}
```

A queued listener receives the `report` re-fetched by id through Laravel's
model serialization, so it keeps working after the request ends. `record` is
restored the same way, by id from the stored row. Every event stores a row,
`report_deleted` included - with a null `report_id` - so `record` is null only
when that store failed. `report_deleted` is still the one event a queued listener
cannot handle: Laravel re-fetches `report` with `firstOrFail()`, so the job dies
with a `ModelNotFoundException` before its body runs. Listen for it synchronously
and read `snapshot()` for the purged report's identity; `record` is still
attached at that point. `report_archived` and `report_restored` serialize the
report normally.

## Related

- [Configuration](03-configuration.md#feature-flags) - enabling `events`
- [Storage](04-storage.md#migrations) - the `redline_events` table
