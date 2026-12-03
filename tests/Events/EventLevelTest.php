<?php

use Illuminate\Support\Str;
use Zipavlin\Redline\Enums\EventLevel;
use Zipavlin\Redline\Enums\Status;
use Zipavlin\Redline\Events\CommentBodyUpdated;
use Zipavlin\Redline\Events\CommentCreated;
use Zipavlin\Redline\Events\CommentDeleted;
use Zipavlin\Redline\Events\MemberMentioned;
use Zipavlin\Redline\Events\MembersAdded;
use Zipavlin\Redline\Events\MembersRemoved;
use Zipavlin\Redline\Events\RedlineEvent;
use Zipavlin\Redline\Events\ReportArchived;
use Zipavlin\Redline\Events\ReportBodyUpdated;
use Zipavlin\Redline\Events\ReportCreated;
use Zipavlin\Redline\Events\ReportDeleted;
use Zipavlin\Redline\Events\ReportDueAtChanged;
use Zipavlin\Redline\Events\ReportPriorityChanged;
use Zipavlin\Redline\Events\ReportRestored;
use Zipavlin\Redline\Events\ReportStatusChanged;
use Zipavlin\Redline\Events\ScreenshotAttached;
use Zipavlin\Redline\Events\VideoAttached;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\Screenshot;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Models\Video;
use Zipavlin\Redline\Support\Events;

dataset('event levels', [
    'report_status_changed' => [ReportStatusChanged::class, EventLevel::KEY],
    'report_priority_changed' => [ReportPriorityChanged::class, EventLevel::KEY],
    'report_due_at_changed' => [ReportDueAtChanged::class, EventLevel::KEY],
    'report_deleted' => [ReportDeleted::class, EventLevel::KEY],
    'report_archived' => [ReportArchived::class, EventLevel::KEY],
    'report_restored' => [ReportRestored::class, EventLevel::KEY],
    'member_mentioned' => [MemberMentioned::class, EventLevel::PEOPLE],
    'members_added' => [MembersAdded::class, EventLevel::PEOPLE],
    'members_removed' => [MembersRemoved::class, EventLevel::PEOPLE],
    'report_body_updated' => [ReportBodyUpdated::class, EventLevel::CONTENT],
    'comment_body_updated' => [CommentBodyUpdated::class, EventLevel::CONTENT],
    'comment_deleted' => [CommentDeleted::class, EventLevel::CONTENT],
    'screenshot_attached' => [ScreenshotAttached::class, EventLevel::CONTENT],
    'video_attached' => [VideoAttached::class, EventLevel::CONTENT],
    'report_created' => [ReportCreated::class, EventLevel::EVERYTHING],
    'comment_created' => [CommentCreated::class, EventLevel::EVERYTHING],
]);

function makeLevelEvent(string $class): RedlineEvent
{
    $actor = app(User::class)->create([
        'name' => 'Level Actor',
        'email' => Str::uuid().'@example.com',
        'role' => 'reporter',
    ]);

    $report = app(Report::class)->create([
        'url' => 'https://staging.example.com/level',
        'location' => '/level',
        'body' => '<p>Level body</p>',
        'author_id' => $actor->id,
        'status' => Status::NEW->value,
    ]);

    $comment = app(Comment::class)->create([
        'report_id' => $report->id,
        'author_id' => $actor->id,
        'body' => 'Level comment',
    ]);

    $screenshot = app(Screenshot::class)->create(['report_id' => $report->id, 'path' => 'level.png']);
    $video = app(Video::class)->create(['report_id' => $report->id, 'path' => 'level.webm']);

    return match ($class) {
        ReportCreated::class => new ReportCreated($actor, $report),
        ReportBodyUpdated::class => new ReportBodyUpdated($actor, $report),
        ReportStatusChanged::class => new ReportStatusChanged($actor, $report, Status::NEW, Status::NOTICED),
        ReportPriorityChanged::class => new ReportPriorityChanged($actor, $report, 'normal', 'high'),
        ReportDueAtChanged::class => new ReportDueAtChanged($actor, $report, null, null),
        ReportDeleted::class => new ReportDeleted($actor, $report, []),
        ReportArchived::class => new ReportArchived($actor, $report),
        ReportRestored::class => new ReportRestored($actor, $report),
        CommentCreated::class => new CommentCreated($actor, $comment, $report),
        CommentBodyUpdated::class => new CommentBodyUpdated($actor, $comment, $report),
        CommentDeleted::class => new CommentDeleted($actor, $comment, $report),
        ScreenshotAttached::class => new ScreenshotAttached($actor, $screenshot, $report),
        VideoAttached::class => new VideoAttached($actor, $video, $report),
        MembersAdded::class => new MembersAdded($actor, $report, []),
        MembersRemoved::class => new MembersRemoved($actor, $report, []),
        MemberMentioned::class => new MemberMentioned($actor, $actor, $report, $report),
    };
}

it('reads the level on every event class', function (string $class, EventLevel $level) {
    $event = makeLevelEvent($class);

    expect($event->level)->toBe($level)
        ->and($event->level->value)->toBe($level->value);
})->with('event levels');

it('maps every event type to a level and nothing else', function () {
    $types = [];

    foreach (glob(dirname(__DIR__, 2).'/src/Events/*.php') as $file) {
        $class = 'Zipavlin\\Redline\\Events\\'.basename($file, '.php');

        if ($class !== RedlineEvent::class) {
            $types[] = $class::TYPE;
        }
    }

    expect(array_keys(Events::LEVELS))->toEqualCanonicalizing($types);
});

it('lists the stored types up to a level, quietest first', function () {
    $key = [
        ReportStatusChanged::TYPE,
        ReportPriorityChanged::TYPE,
        ReportDueAtChanged::TYPE,
        ReportDeleted::TYPE,
        ReportArchived::TYPE,
        ReportRestored::TYPE,
    ];

    $people = [...$key, MemberMentioned::TYPE, MembersAdded::TYPE, MembersRemoved::TYPE];

    $content = [...$people,
        ReportBodyUpdated::TYPE,
        CommentBodyUpdated::TYPE,
        CommentDeleted::TYPE,
        ScreenshotAttached::TYPE,
        VideoAttached::TYPE,
    ];

    $everything = [...$content, ReportCreated::TYPE, CommentCreated::TYPE];

    expect(Events::typesUpTo(1))->toBe($key)
        ->and(Events::typesUpTo(2))->toBe($people)
        ->and(Events::typesUpTo(3))->toBe($content)
        ->and(Events::typesUpTo(4))->toBe($everything)
        ->and(Events::typesUpTo(EventLevel::KEY))->toBe($key)
        ->and(Events::typesUpTo(EventLevel::EVERYTHING))->toBe($everything);
});

it('rejects a level outside the enum', function () {
    expect(fn () => Events::typesUpTo(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Events::typesUpTo(5))->toThrow(InvalidArgumentException::class);
});
