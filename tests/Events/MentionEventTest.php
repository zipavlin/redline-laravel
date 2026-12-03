<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Zipavlin\Redline\Events\MemberMentioned;
use Zipavlin\Redline\Events\ReportCreated;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Event as StoredEvent;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;

beforeEach(function () {
    ensureRedlineDirectories();
});

function mentionSpanFor(array $user): string
{
    return mentionSpan($user['id'], $user['name']);
}

function fileMentionReport(array $user, string $body): string
{
    return test()->postJson('/redline/api/report', makeReportData(['body' => $body]), [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertStatus(201)->json('id');
}

function editMentionReportBody(string $reportId, array $user, string $body): void
{
    test()->patchJson("/redline/api/report/{$reportId}", ['body' => $body], [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertOk();
}

function postMentionComment(string $reportId, array $user, string $body): string
{
    return test()->postJson("/redline/api/report/{$reportId}/comment", ['body' => $body], [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertStatus(201)->json('id');
}

function editMentionComment(string $reportId, string $commentId, array $user, string $body): void
{
    test()->patchJson("/redline/api/report/{$reportId}/comment/{$commentId}", ['body' => $body], [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertOk();
}

/**
 * @return list<string> the mentioned ids stored, sorted, one per row
 */
function storedMentionIds(?string $subjectId = null): array
{
    return StoredEvent::query()
        ->where('type', MemberMentioned::TYPE)
        ->when($subjectId !== null, fn ($query) => $query->where('subject_id', $subjectId))
        ->get()
        ->map(fn (StoredEvent $event): string => $event->context['user_id'])
        ->sort()
        ->values()
        ->all();
}

/**
 * @param  list<string>  $ids
 * @return list<string>
 */
function sortedIds(array $ids): array
{
    return collect($ids)->sort()->values()->all();
}

it('emits one member_mentioned per mentioned user', function () {
    Event::fake([MemberMentioned::class]);
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');
    $designer = makeUser('reporter');

    $id = fileMentionReport($reporter, '<p>'.mentionSpanFor($developer).' and '
        .mentionSpanFor($designer).' please look.</p>');

    Event::assertDispatchedTimes(MemberMentioned::class, 2);
    Event::assertDispatched(MemberMentioned::class, fn (MemberMentioned $event): bool => $event->actor->id === $reporter['id']
        && $event->subject instanceof Report
        && $event->subject->id === $id
        && $event->subjectType === 'report'
        && $event->report->id === $id
        && $event->mentioned->id === $developer['id']
        && $event->context() === ['user_id' => $developer['id']]);
    Event::assertDispatched(MemberMentioned::class, fn (MemberMentioned $event): bool => $event->actor->id === $reporter['id']
        && $event->subject instanceof Report
        && $event->subject->id === $id
        && $event->subjectType === 'report'
        && $event->report->id === $id
        && $event->mentioned->id === $designer['id']
        && $event->context() === ['user_id' => $designer['id']]);
});

it('dispatches the write before the mentions it carried', function () {
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');
    $order = [];

    Event::listen(ReportCreated::class, function () use (&$order): void {
        $order[] = 'created';
    });
    Event::listen(MemberMentioned::class, function () use (&$order): void {
        $order[] = 'mentioned';
    });

    fileMentionReport($reporter, '<p>'.mentionSpanFor($developer).'</p>');

    expect($order)->toBe(['created', 'mentioned']);
});

it('anchors a comment mention event on the comment and its report', function () {
    Event::fake([MemberMentioned::class]);
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');
    $id = fileMentionReport($reporter, '<p>No mentions here.</p>');

    $commentId = postMentionComment($id, $reporter, '<p>'.mentionSpanFor($developer).' ping.</p>');

    Event::assertDispatchedTimes(MemberMentioned::class, 1);
    Event::assertDispatched(MemberMentioned::class, fn (MemberMentioned $event): bool => $event->actor->id === $reporter['id']
        && $event->subject instanceof Comment
        && $event->subject->id === $commentId
        && $event->subjectType === 'comment'
        && $event->report->id === $id
        && $event->mentioned->id === $developer['id']
        && $event->context() === ['user_id' => $developer['id']]);
});

it('emits only the mentions a report edit introduces', function () {
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');
    $designer = makeUser('reporter');

    $id = fileMentionReport($reporter, '<p>'.mentionSpanFor($developer).'</p>');

    Event::fake([MemberMentioned::class]);

    editMentionReportBody($id, $reporter, '<p>'.mentionSpanFor($developer).' '
        .mentionSpanFor($designer).'</p>');

    Event::assertDispatchedTimes(MemberMentioned::class, 1);
    Event::assertDispatched(MemberMentioned::class, fn (MemberMentioned $event): bool => $event->mentioned->id === $designer['id']);
});

it('emits only the mentions a comment edit introduces', function () {
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');
    $id = fileMentionReport($reporter, '<p>No mentions here.</p>');
    $commentId = postMentionComment($id, $reporter, '<p>Plain.</p>');

    Event::fake([MemberMentioned::class]);

    editMentionComment($id, $commentId, $reporter, '<p>'.mentionSpanFor($developer).' now.</p>');

    Event::assertDispatchedTimes(MemberMentioned::class, 1);
    Event::assertDispatched(MemberMentioned::class, fn (MemberMentioned $event): bool => $event->subject instanceof Comment
        && $event->subject->id === $commentId
        && $event->mentioned->id === $developer['id']);
});

it('emits nothing when an edit removes a mention', function () {
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');

    $id = fileMentionReport($reporter, '<p>'.mentionSpanFor($developer).'</p>');

    Event::fake([MemberMentioned::class]);

    editMentionReportBody($id, $reporter, '<p>Nobody is mentioned now.</p>');

    Event::assertNotDispatched(MemberMentioned::class);
});

it('emits nothing when a comment edit removes a mention', function () {
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');
    $id = fileMentionReport($reporter, '<p>No mentions here.</p>');
    $commentId = postMentionComment($id, $reporter, '<p>'.mentionSpanFor($developer).'</p>');

    Event::fake([MemberMentioned::class]);

    editMentionComment($id, $commentId, $reporter, '<p>Nobody is mentioned now.</p>');

    Event::assertNotDispatched(MemberMentioned::class);
});

it('stores one row per person and nothing on a re-save that keeps both', function () {
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');
    $designer = makeUser('reporter');
    $body = '<p>'.mentionSpanFor($developer).' and '.mentionSpanFor($designer).'</p>';

    $id = fileMentionReport($reporter, $body);

    editMentionReportBody($id, $reporter, $body);

    expect(storedMentionIds($id))->toBe(sortedIds([$designer['id'], $developer['id']]));
});

it('stores nothing when a name is removed and added back', function () {
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');
    $body = '<p>'.mentionSpanFor($developer).' look.</p>';

    $id = fileMentionReport($reporter, $body);

    editMentionReportBody($id, $reporter, '<p>Nobody now.</p>');
    editMentionReportBody($id, $reporter, $body);

    expect(storedMentionIds($id))->toBe([$developer['id']]);
});

it('stores exactly one row for a name a later edit adds', function () {
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');
    $designer = makeUser('reporter');
    $third = makeUser('developer');

    $id = fileMentionReport($reporter, '<p>'.mentionSpanFor($developer).'</p>');
    editMentionReportBody($id, $reporter, '<p>'.mentionSpanFor($developer).' '
        .mentionSpanFor($designer).'</p>');

    expect(storedMentionIds($id))->toBe(sortedIds([$designer['id'], $developer['id']]));

    editMentionReportBody($id, $reporter, '<p>'.mentionSpanFor($developer).' '
        .mentionSpanFor($designer).' '.mentionSpanFor($third).'</p>');

    expect(storedMentionIds($id))->toBe(sortedIds([$designer['id'], $developer['id'], $third['id']]));
});

it('drops the actor and an id that matches no user', function () {
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');
    $ghost = mentionSpan(Str::uuid(), 'Ghost');

    $id = fileMentionReport($reporter, '<p>'.mentionSpanFor($reporter).' '.$ghost.' '
        .mentionSpanFor($developer).'</p>');

    expect(storedMentionIds($id))->toBe([$developer['id']]);
});

it('drops a mention of a pending or guest target', function () {
    $reporter = makeUser('reporter');
    $pending = app(User::class)->create([
        'name' => 'Pending Mention',
        'email' => 'pending-mention@example.com',
        'role' => 'reporter',
        'status' => 'pending',
    ]);
    $guest = app(User::class)->create([
        'name' => 'Guest Mention',
        'email' => 'guest-mention@example.com',
        'role' => 'guest',
    ]);

    $id = fileMentionReport($reporter, '<p>'.mentionSpanFor($pending->toArray()).' '
        .mentionSpanFor($guest->toArray()).'</p>');

    expect(storedMentionIds($id))->toBe([]);
});

it('emits nothing when the only mention is the actor', function () {
    Event::fake([MemberMentioned::class]);
    $reporter = makeUser('reporter');

    fileMentionReport($reporter, '<p>'.mentionSpanFor($reporter).'</p>');

    Event::assertNotDispatched(MemberMentioned::class);
});

it('emits nothing for a body without mentions', function () {
    Event::fake([MemberMentioned::class]);
    $reporter = makeUser('reporter');

    fileMentionReport($reporter, '<p>Nothing to see here.</p>');

    Event::assertNotDispatched(MemberMentioned::class);
});

it('resolves the actor and the report from a stored report mention', function () {
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');

    $id = fileMentionReport($reporter, '<p>'.mentionSpanFor($developer).'</p>');

    $stored = StoredEvent::query()->where('type', MemberMentioned::TYPE)->get()->sole();

    expect($stored->report_id)->toBe($id)
        ->and($stored->subject_type)->toBe((new Report)->getMorphClass())
        ->and($stored->subject_id)->toBe($id)
        ->and($stored->context)->toBe(['user_id' => $developer['id']])
        ->and($stored->actor()->first()?->id)->toBe($reporter['id'])
        ->and($stored->report()->first()?->id)->toBe($id);
});

it('resolves the actor and the report from a stored comment mention', function () {
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');
    $id = fileMentionReport($reporter, '<p>No mentions here.</p>');

    $commentId = postMentionComment($id, $reporter, '<p>'.mentionSpanFor($developer).'</p>');

    $stored = StoredEvent::query()->where('type', MemberMentioned::TYPE)->get()->sole();

    expect($stored->report_id)->toBe($id)
        ->and($stored->subject_type)->toBe((new Comment)->getMorphClass())
        ->and($stored->subject_id)->toBe($commentId)
        ->and($stored->context)->toBe(['user_id' => $developer['id']])
        ->and($stored->actor()->first()?->id)->toBe($reporter['id'])
        ->and($stored->report()->first()?->id)->toBe($id);
});

it('emits and stores nothing while the events feature is off', function () {
    config(['redline.features' => []]);
    Event::fake([MemberMentioned::class]);
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');

    fileMentionReport($reporter, '<p>'.mentionSpanFor($developer).'</p>');

    Event::assertNotDispatched(MemberMentioned::class);
    expect(StoredEvent::query()->count())->toBe(0);
});
