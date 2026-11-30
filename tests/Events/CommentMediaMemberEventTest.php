<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Zipavlin\Redline\Events\CommentBodyUpdated;
use Zipavlin\Redline\Events\CommentCreated;
use Zipavlin\Redline\Events\CommentDeleted;
use Zipavlin\Redline\Events\MembersAdded;
use Zipavlin\Redline\Events\MembersRemoved;
use Zipavlin\Redline\Events\ScreenshotAttached;
use Zipavlin\Redline\Events\VideoAttached;
use Zipavlin\Redline\Mcp\Tools\CommentCreateTool;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Event as EventModel;
use Zipavlin\Redline\Models\Report;

beforeEach(function () {
    ensureRedlineDirectories();
});

function openReportForContentEvents(array $user): string
{
    return test()->postJson('/redline/api/report', makeReportData(), [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertStatus(201)->json('id');
}

function postCommentForEvents(string $reportId, array $user, string $body = 'A note.'): string
{
    return test()->postJson("/redline/api/report/{$reportId}/comment", ['body' => $body], [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertStatus(201)->json('id');
}

it('dispatches CommentCreated when a comment is posted', function () {
    Event::fake([CommentCreated::class]);
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);

    $commentId = postCommentForEvents($id, $reporter);

    Event::assertDispatchedTimes(CommentCreated::class, 1);
    Event::assertDispatched(CommentCreated::class, fn (CommentCreated $event): bool => $event->actor->id === $reporter['id']
        && $event->comment->id === $commentId
        && $event->report->id === $id);
});

it('dispatches CommentBodyUpdated when the author edits a comment', function () {
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);
    $commentId = postCommentForEvents($id, $reporter);

    Event::fake([CommentBodyUpdated::class]);

    $this->patchJson("/redline/api/report/{$id}/comment/{$commentId}", ['body' => '<p>Edited.</p>'], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertOk();

    Event::assertDispatchedTimes(CommentBodyUpdated::class, 1);
    Event::assertDispatched(CommentBodyUpdated::class, fn (CommentBodyUpdated $event): bool => $event->actor->id === $reporter['id']
        && $event->comment->id === $commentId
        && $event->report->id === $id);
});

it('skips the emit when the freshly read comment is gone', function () {
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);

    Comment::created(function (Comment $comment): void {
        DB::connection('redline')->table('redline_comments')->where('id', $comment->id)->delete();
    });

    Event::fake([CommentCreated::class]);

    $this->postJson("/redline/api/report/{$id}/comment", ['body' => 'A note.'], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertStatus(201);

    expect(Comment::query()->count())->toBe(0);

    Event::assertNotDispatched(CommentCreated::class);
});

it('skips the emit when a freshly read edited comment is gone', function () {
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);
    $commentId = postCommentForEvents($id, $reporter);

    Comment::updated(function (Comment $comment): void {
        DB::connection('redline')->table('redline_comments')->where('id', $comment->id)->delete();
    });

    Event::fake([CommentBodyUpdated::class]);

    $this->patchJson("/redline/api/report/{$id}/comment/{$commentId}", ['body' => '<p>Edited.</p>'], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertOk();

    expect(Comment::query()->count())->toBe(0);

    Event::assertNotDispatched(CommentBodyUpdated::class);
});

it('dispatches nothing when a comment body edit changes nothing', function () {
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);
    $commentId = postCommentForEvents($id, $reporter, 'Unchanged.');

    Event::fake([CommentBodyUpdated::class]);

    $this->patchJson("/redline/api/report/{$id}/comment/{$commentId}", ['body' => 'Unchanged.'], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertOk();

    Event::assertNotDispatched(CommentBodyUpdated::class);
});

it('dispatches CommentDeleted when the author deletes a comment', function () {
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);
    $commentId = postCommentForEvents($id, $reporter);

    Event::fake([CommentDeleted::class]);

    $this->deleteJson("/redline/api/report/{$id}/comment/{$commentId}", [], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertNoContent();

    Event::assertDispatchedTimes(CommentDeleted::class, 1);
    Event::assertDispatched(CommentDeleted::class, fn (CommentDeleted $event): bool => $event->actor->id === $reporter['id']
        && $event->comment->id === $commentId
        && $event->report->id === $id);
});

it('dispatches one CommentCreated from the MCP comment_create tool', function () {
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);
    $caller = makeMcpCallerUser();

    Event::fake([CommentCreated::class]);

    $payload = mcpToolPayload(mcpToolRun(CommentCreateTool::class, [
        'report' => $id,
        'body' => 'From MCP.',
    ], $caller));

    Event::assertDispatchedTimes(CommentCreated::class, 1);
    Event::assertDispatched(CommentCreated::class, fn (CommentCreated $event): bool => $event->actor->id === $caller->id
        && $event->comment->id === $payload['id']
        && $event->report->id === $id);
});

it('dispatches ScreenshotAttached when a screenshot is uploaded', function () {
    Event::fake([ScreenshotAttached::class]);
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);

    $body = $this->postJson("/redline/api/report/{$id}/screenshot", [
        'screenshot' => UploadedFile::fake()->create('shot.png', 10, 'image/png'),
    ], authHeaders('developer'))->assertStatus(201)->json();

    Event::assertDispatchedTimes(ScreenshotAttached::class, 1);
    Event::assertDispatched(ScreenshotAttached::class, fn (ScreenshotAttached $event): bool => $event->screenshot->id === $body['id']
        && $event->report->id === $id);
});

it('dispatches VideoAttached when a video is uploaded', function () {
    Event::fake([VideoAttached::class]);
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);

    $body = $this->postJson("/redline/api/report/{$id}/video", [
        'video' => UploadedFile::fake()->create('clip.webm', 10, 'video/webm'),
    ], authHeaders('developer'))->assertStatus(201)->json();

    Event::assertDispatchedTimes(VideoAttached::class, 1);
    Event::assertDispatched(VideoAttached::class, fn (VideoAttached $event): bool => $event->video->id === $body['id']
        && $event->report->id === $id);
});

it('dispatches MembersAdded with the ids that were added, never the author', function () {
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);
    $member = makeUser('developer');

    Event::fake([MembersAdded::class]);

    $this->postJson("/redline/api/report/{$id}/member", [
        'user_ids' => [$reporter['id'], $member['id']],
    ], authHeaders('developer'))->assertOk();

    Event::assertDispatchedTimes(MembersAdded::class, 1);
    Event::assertDispatched(MembersAdded::class, fn (MembersAdded $event): bool => $event->report->id === $id
        && $event->memberIds === [$member['id']]);
});

it('dispatches MembersRemoved with the ids that were removed', function () {
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);
    $member = makeUser('developer');
    $developer = makeUser('developer');

    $this->postJson("/redline/api/report/{$id}/member", [
        'user_ids' => [$member['id']],
    ], ['Authorization' => 'Bearer '.makeAuthToken($developer)])->assertOk();

    Event::fake([MembersRemoved::class]);

    $this->deleteJson("/redline/api/report/{$id}/member", [
        'user_ids' => [$member['id']],
    ], ['Authorization' => 'Bearer '.makeAuthToken($developer)])->assertOk();

    Event::assertDispatchedTimes(MembersRemoved::class, 1);
    Event::assertDispatched(MembersRemoved::class, fn (MembersRemoved $event): bool => $event->actor->id === $developer['id']
        && $event->report->id === $id
        && $event->memberIds === [$member['id']]);
});

it('dispatches nothing when the posted members are all attached already', function () {
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);
    $member = makeUser('developer');
    $developer = makeUser('developer');
    $headers = ['Authorization' => 'Bearer '.makeAuthToken($developer)];

    $this->postJson("/redline/api/report/{$id}/member", ['user_ids' => [$member['id']]], $headers)->assertOk();

    Event::fake([MembersAdded::class]);

    $this->postJson("/redline/api/report/{$id}/member", ['user_ids' => [$member['id']]], $headers)->assertOk();

    Event::assertNotDispatched(MembersAdded::class);
});

it('dispatches nothing when the posted ids are all the author', function () {
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);

    Event::fake([MembersAdded::class]);

    $this->postJson("/redline/api/report/{$id}/member", [
        'user_ids' => [$reporter['id']],
    ], authHeaders('developer'))->assertOk();

    Event::assertNotDispatched(MembersAdded::class);
});

it('dispatches nothing when a delete names no actual member', function () {
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);
    $stranger = makeUser('developer');

    Event::fake([MembersRemoved::class]);

    $this->deleteJson("/redline/api/report/{$id}/member", [
        'user_ids' => [$stranger['id']],
    ], authHeaders('developer'))->assertOk();

    Event::assertNotDispatched(MembersRemoved::class);
});

it('stores the member context as a flat list of ids', function () {
    $reporter = makeUser('reporter');
    $id = openReportForContentEvents($reporter);
    $member = makeUser('developer');

    $this->postJson("/redline/api/report/{$id}/member", [
        'user_ids' => [$member['id']],
    ], authHeaders('developer'))->assertOk();

    $row = EventModel::query()->where('type', 'members_added')->sole();

    expect($row->report_id)->toBe($id)
        ->and($row->subject_type)->toBe(Report::class)
        ->and($row->context)->toBe(['user_ids' => [$member['id']]]);
});
