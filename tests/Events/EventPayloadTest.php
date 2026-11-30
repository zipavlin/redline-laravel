<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Zipavlin\Redline\Enums\Status;
use Zipavlin\Redline\Events\CommentBodyUpdated;
use Zipavlin\Redline\Events\CommentCreated;
use Zipavlin\Redline\Events\CommentDeleted;
use Zipavlin\Redline\Events\MemberMentioned;
use Zipavlin\Redline\Events\MembersAdded;
use Zipavlin\Redline\Events\MembersRemoved;
use Zipavlin\Redline\Events\RedlineEvent;
use Zipavlin\Redline\Events\ReportBodyUpdated;
use Zipavlin\Redline\Events\ReportCreated;
use Zipavlin\Redline\Events\ReportDeleted;
use Zipavlin\Redline\Events\ReportDueAtChanged;
use Zipavlin\Redline\Events\ReportPriorityChanged;
use Zipavlin\Redline\Events\ReportStatusChanged;
use Zipavlin\Redline\Events\ScreenshotAttached;
use Zipavlin\Redline\Events\VideoAttached;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Event as EventModel;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\Screenshot;
use Zipavlin\Redline\Models\Video;

beforeEach(function () {
    ensureRedlineDirectories();
});

function captureEventPayload(string $class): ArrayObject
{
    $seen = new ArrayObject;

    Event::listen($class, function (RedlineEvent $event) use ($seen): void {
        $seen[] = $event;
    });

    return $seen;
}

function filePayloadReport(array $user, string $body = '<p>Checkout broken</p>'): string
{
    return test()->postJson('/redline/api/report', makeReportData(['body' => $body]), [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertStatus(201)->json('id');
}

function mentionSpanPayload(array $user): string
{
    return '<span data-type="mention" data-id="'.$user['id'].'" data-label="@'.$user['name'].'">@'.$user['name'].'</span>';
}

function expectEventRecordedPayload(RedlineEvent $event, string $anchorClass, string $anchorId): void
{
    expect($event->record)->not->toBeNull()
        ->and($event->record->type)->toBe($event::TYPE)
        ->and($event->record->subject_type)->toBe((new $anchorClass)->getMorphClass())
        ->and($event->record->subject_id)->toBe($anchorId)
        ->and($event->created_at->equalTo($event->record->created_at))->toBeTrue();
}

it('carries actor, report, record and message on report_created', function () {
    $reporter = makeUser('reporter');
    $seen = captureEventPayload(ReportCreated::class);

    $id = filePayloadReport($reporter);

    $event = $seen[0];

    expect($event->actor->id)->toBe($reporter['id'])
        ->and($event->report->id)->toBe($id)
        ->and($event->message())->toBe($reporter['name'].' created report Checkout broken');

    expectEventRecordedPayload($event, Report::class, $id);
});

it('carries actor, report, record and message on report_body_updated', function () {
    $reporter = makeUser('reporter');
    $id = filePayloadReport($reporter);

    $seen = captureEventPayload(ReportBodyUpdated::class);

    $this->patchJson("/redline/api/report/{$id}", ['body' => '<p>Still broken</p>'], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertOk();

    $event = $seen[0];

    expect($event->actor->id)->toBe($reporter['id'])
        ->and($event->report->id)->toBe($id)
        ->and($event->message())->toBe($reporter['name'].' updated the body of report Still broken');

    expectEventRecordedPayload($event, Report::class, $id);
});

it('carries the previous and target status and the message on report_status_changed', function () {
    $reporter = makeUser('reporter');
    $id = filePayloadReport($reporter);
    $developer = makeUser('developer');

    $seen = captureEventPayload(ReportStatusChanged::class);

    $this->patchJson("/redline/api/report/{$id}/status", ['status' => 'noticed'], [
        'Authorization' => 'Bearer '.makeAuthToken($developer),
    ])->assertOk();

    $event = $seen[0];

    expect($event->actor->id)->toBe($developer['id'])
        ->and($event->report->id)->toBe($id)
        ->and($event->from)->toBe(Status::NEW)
        ->and($event->to)->toBe(Status::NOTICED)
        ->and($event->message())->toBe($developer['name'].' changed report Checkout broken from new to noticed');

    expectEventRecordedPayload($event, Report::class, $id);
});

it('carries the previous and target priority and the message on report_priority_changed', function () {
    $reporter = makeUser('reporter');
    $id = filePayloadReport($reporter);
    $developer = makeUser('developer');

    $seen = captureEventPayload(ReportPriorityChanged::class);

    $this->patchJson("/redline/api/report/{$id}/priority", ['priority' => 'high'], [
        'Authorization' => 'Bearer '.makeAuthToken($developer),
    ])->assertOk();

    $event = $seen[0];

    expect($event->actor->id)->toBe($developer['id'])
        ->and($event->report->id)->toBe($id)
        ->and($event->from)->toBe('normal')
        ->and($event->to)->toBe('high')
        ->and($event->message())->toBe($developer['name'].' changed the priority of report Checkout broken from normal to high');

    expectEventRecordedPayload($event, Report::class, $id);
});

it('carries the due instants and the message on report_due_at_changed', function () {
    $reporter = makeUser('reporter');
    $id = filePayloadReport($reporter);
    $developer = makeUser('developer');

    $seen = captureEventPayload(ReportDueAtChanged::class);

    $this->patchJson("/redline/api/report/{$id}/due_at", ['due_at' => '2026-12-01T10:00:00+02:00'], [
        'Authorization' => 'Bearer '.makeAuthToken($developer),
    ])->assertOk();

    $event = $seen[0];
    $due = Carbon::parse('2026-12-01T10:00:00+02:00')->utc()->toISOString();

    expect($event->report->id)->toBe($id)
        ->and($event->from)->toBeNull()
        ->and($event->to)->toBe($due)
        ->and($event->message())->toBe($developer['name'].' changed the due date of report Checkout broken to '.$due);

    expectEventRecordedPayload($event, Report::class, $id);
});

it('carries the report, snapshot and message on report_deleted', function () {
    $reporter = makeUser('reporter');
    $id = filePayloadReport($reporter);

    $seen = captureEventPayload(ReportDeleted::class);

    $this->deleteJson("/redline/api/report/{$id}", [], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertNoContent();

    $event = $seen[0];

    expect($event->actor->id)->toBe($reporter['id'])
        ->and($event->report->id)->toBe($id)
        ->and($event->report->body)->toContain('Checkout broken')
        ->and($event->snapshot()['title'])->toBe('Checkout broken')
        ->and($event->message())->toBe($reporter['name'].' deleted report Checkout broken')
        ->and($event->record->report_id)->toBeNull();

    expectEventRecordedPayload($event, Report::class, $id);
});

it('carries comment and report and names the report title on comment_created', function () {
    $reporter = makeUser('reporter');
    $id = filePayloadReport($reporter);

    $seen = captureEventPayload(CommentCreated::class);

    $commentId = $this->postJson("/redline/api/report/{$id}/comment", ['body' => 'A note.'], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertStatus(201)->json('id');

    $event = $seen[0];

    expect($event->actor->id)->toBe($reporter['id'])
        ->and($event->comment->id)->toBe($commentId)
        ->and($event->comment->report_id)->toBe($id)
        ->and($event->report->id)->toBe($id)
        ->and($event->message())->toBe($reporter['name'].' commented on report Checkout broken');

    expectEventRecordedPayload($event, Comment::class, $commentId);
});

it('carries comment and report and names the report title on comment_body_updated', function () {
    $reporter = makeUser('reporter');
    $id = filePayloadReport($reporter);
    $commentId = $this->postJson("/redline/api/report/{$id}/comment", ['body' => 'A note.'], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertStatus(201)->json('id');

    $seen = captureEventPayload(CommentBodyUpdated::class);

    $this->patchJson("/redline/api/report/{$id}/comment/{$commentId}", ['body' => '<p>Edited.</p>'], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertOk();

    $event = $seen[0];

    expect($event->comment->id)->toBe($commentId)
        ->and($event->report->id)->toBe($id)
        ->and($event->message())->toBe($reporter['name'].' edited a comment on report Checkout broken');

    expectEventRecordedPayload($event, Comment::class, $commentId);
});

it('carries comment and report and names the report title on comment_deleted', function () {
    $reporter = makeUser('reporter');
    $id = filePayloadReport($reporter);
    $commentId = $this->postJson("/redline/api/report/{$id}/comment", ['body' => 'A note.'], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertStatus(201)->json('id');

    $seen = captureEventPayload(CommentDeleted::class);

    $this->deleteJson("/redline/api/report/{$id}/comment/{$commentId}", [], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertNoContent();

    $event = $seen[0];

    expect($event->comment->id)->toBe($commentId)
        ->and($event->report->id)->toBe($id)
        ->and($event->message())->toBe($reporter['name'].' deleted a comment on report Checkout broken');

    expectEventRecordedPayload($event, Comment::class, $commentId);
});

it('carries the mentioned user, the subject and its type on a report mention', function () {
    $reporter = makeUser('reporter');
    $developer = makeUser('developer');

    $seen = captureEventPayload(MemberMentioned::class);

    $id = filePayloadReport($reporter, '<p>Checkout broken</p>'."\n".'<p>'.mentionSpanPayload($developer).' look</p>');

    $event = $seen[0];

    expect($event->actor->id)->toBe($reporter['id'])
        ->and($event->mentioned->id)->toBe($developer['id'])
        ->and($event->subject)->toBeInstanceOf(Report::class)
        ->and($event->subject->id)->toBe($id)
        ->and($event->subjectType)->toBe('report')
        ->and($event->report->id)->toBe($id)
        ->and($event->context())->toBe(['user_id' => $developer['id']])
        ->and($event->message())->toBe($reporter['name'].' mentioned '.$developer['name'].' in report Checkout broken');

    expectEventRecordedPayload($event, Report::class, $id);
    expect($event->record->context)->toBe(['user_id' => $developer['id']]);
});

it('carries the mentioned user, the comment subject and its report on a comment mention', function () {
    $reporter = makeUser('reporter');
    $id = filePayloadReport($reporter);
    $developer = makeUser('developer');

    $seen = captureEventPayload(MemberMentioned::class);

    $commentId = $this->postJson("/redline/api/report/{$id}/comment", [
        'body' => '<p>'.mentionSpanPayload($developer).' ping</p>',
    ], ['Authorization' => 'Bearer '.makeAuthToken($reporter)])->assertStatus(201)->json('id');

    $event = $seen[0];

    expect($event->mentioned->id)->toBe($developer['id'])
        ->and($event->subject)->toBeInstanceOf(Comment::class)
        ->and($event->subject->id)->toBe($commentId)
        ->and($event->subjectType)->toBe('comment')
        ->and($event->report->id)->toBe($id)
        ->and($event->message())->toBe($reporter['name'].' mentioned '.$developer['name'].' in a comment on report Checkout broken');

    expectEventRecordedPayload($event, Comment::class, $commentId);
});

it('carries the added member ids and the message on members_added', function () {
    $reporter = makeUser('reporter');
    $id = filePayloadReport($reporter);
    $developer = makeUser('developer');
    $member = makeUser('reporter');

    $seen = captureEventPayload(MembersAdded::class);

    $this->postJson("/redline/api/report/{$id}/member", ['user_ids' => [$member['id']]], [
        'Authorization' => 'Bearer '.makeAuthToken($developer),
    ])->assertOk();

    $event = $seen[0];

    expect($event->actor->id)->toBe($developer['id'])
        ->and($event->report->id)->toBe($id)
        ->and($event->memberIds)->toBe([$member['id']])
        ->and($event->context())->toBe(['user_ids' => [$member['id']]])
        ->and($event->message())->toBe($developer['name'].' added 1 member to report Checkout broken');

    expectEventRecordedPayload($event, Report::class, $id);
});

it('carries the removed member ids and the message on members_removed', function () {
    $reporter = makeUser('reporter');
    $id = filePayloadReport($reporter);
    $developer = makeUser('developer');
    $member = makeUser('reporter');

    $this->postJson("/redline/api/report/{$id}/member", ['user_ids' => [$member['id']]], [
        'Authorization' => 'Bearer '.makeAuthToken($developer),
    ])->assertOk();

    $seen = captureEventPayload(MembersRemoved::class);

    $this->deleteJson("/redline/api/report/{$id}/member", ['user_ids' => [$member['id']]], [
        'Authorization' => 'Bearer '.makeAuthToken($developer),
    ])->assertOk();

    $event = $seen[0];

    expect($event->report->id)->toBe($id)
        ->and($event->memberIds)->toBe([$member['id']])
        ->and($event->context())->toBe(['user_ids' => [$member['id']]])
        ->and($event->message())->toBe($developer['name'].' removed 1 member from report Checkout broken');

    expectEventRecordedPayload($event, Report::class, $id);
});

it('carries the screenshot row and the report on screenshot_attached', function () {
    $reporter = makeUser('reporter');
    $id = filePayloadReport($reporter);
    $developer = makeUser('developer');

    $seen = captureEventPayload(ScreenshotAttached::class);

    $body = $this->postJson("/redline/api/report/{$id}/screenshot", [
        'screenshot' => UploadedFile::fake()->create('shot.png', 10, 'image/png'),
    ], ['Authorization' => 'Bearer '.makeAuthToken($developer)])->assertStatus(201)->json();

    $event = $seen[0];

    expect($event->actor->id)->toBe($developer['id'])
        ->and($event->screenshot->id)->toBe($body['id'])
        ->and($event->report->id)->toBe($id)
        ->and($event->message())->toBe($developer['name'].' attached a screenshot to report Checkout broken');

    expectEventRecordedPayload($event, Screenshot::class, $body['id']);
});

it('carries the video row and the report on video_attached', function () {
    $reporter = makeUser('reporter');
    $id = filePayloadReport($reporter);
    $developer = makeUser('developer');

    $seen = captureEventPayload(VideoAttached::class);

    $body = $this->postJson("/redline/api/report/{$id}/video", [
        'video' => UploadedFile::fake()->create('clip.webm', 10, 'video/webm'),
    ], ['Authorization' => 'Bearer '.makeAuthToken($developer)])->assertStatus(201)->json();

    $event = $seen[0];

    expect($event->actor->id)->toBe($developer['id'])
        ->and($event->video->id)->toBe($body['id'])
        ->and($event->report->id)->toBe($id)
        ->and($event->message())->toBe($developer['name'].' attached a video to report Checkout broken');

    expectEventRecordedPayload($event, Video::class, $body['id']);
});

it('invokes an ordinary host listener exactly once for a write inside a transaction', function () {
    $calls = 0;

    Event::listen(ReportCreated::class, function () use (&$calls): void {
        $calls++;
    });

    DB::connection('redline')->transaction(function (): void {
        $reporter = makeUser('reporter');

        test()->postJson('/redline/api/report', makeReportData(), [
            'Authorization' => 'Bearer '.makeAuthToken($reporter),
        ])->assertStatus(201);
    });

    expect($calls)->toBe(1);
});

it('still dispatches with a null record and the emit time when the event row cannot be stored', function () {
    Carbon::setTestNow('2026-06-01T12:00:00Z');
    Log::spy();

    $seen = captureEventPayload(ReportCreated::class);

    EventModel::creating(function (): void {
        throw new RuntimeException('events table down');
    });

    $reporter = makeUser('reporter');
    $id = filePayloadReport($reporter);

    $event = $seen[0];

    expect($event->record)->toBeNull()
        ->and($event->created_at->toIso8601ZuluString())->toBe('2026-06-01T12:00:00Z')
        ->and(Report::query()->find($id))->not->toBeNull()
        ->and(EventModel::query()->count())->toBe(0);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, 'event storage failed'))
        ->atLeast()->once();

    Carbon::setTestNow();
});
