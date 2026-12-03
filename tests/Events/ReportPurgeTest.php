<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Zipavlin\Redline\Actions\ReportActions;
use Zipavlin\Redline\Events\ReportDeleted;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Event as EventModel;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\Screenshot;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Models\Video;
use Zipavlin\Redline\Providers\Storage\StorageProvider;

beforeEach(function () {
    ensureRedlineDirectories();
});

function purgeTestUser(string $role = 'reporter'): array
{
    static $counter = 0;
    $counter++;

    return app(User::class)->create([
        'name' => "Purge User {$counter}",
        'email' => "purge-user{$counter}@example.com",
        'role' => $role,
    ])->toArray();
}

function purgeTestReport(array $author): Report
{
    return app(Report::class)->create([
        'author_id' => $author['id'],
        'url' => 'https://example.com/purge',
        'location' => '/purge',
        'body' => 'Purge me.',
        'status' => 'new',
    ]);
}

/** @return array{0: StorageProvider, 1: string, 2: string} */
function purgeTestMedia(Report $report): array
{
    $storage = app(StorageProvider::class);
    $screenshot = 'purge-'.Str::uuid().'.png';
    $video = 'purge-'.Str::uuid().'.webm';

    file_put_contents($storage->screenshotPath().DIRECTORY_SEPARATOR.$screenshot, 'png');
    file_put_contents($storage->videoPath().DIRECTORY_SEPARATOR.$video, 'webm');

    app(Screenshot::class)->create(['report_id' => $report->id, 'path' => $screenshot]);
    app(Video::class)->create(['report_id' => $report->id, 'path' => $video]);

    return [$storage, $screenshot, $video];
}

it('removes an archived report and everything it owns, keeping its events', function () {
    $author = purgeTestUser();
    $member = purgeTestUser();
    $headers = ['Authorization' => 'Bearer '.makeAuthToken($author)];

    $id = $this->postJson('/redline/api/report', makeReportData([
        'body' => '<p>Purge me.</p>',
        'location' => '/purge',
    ]), $headers)->assertStatus(201)->json('id');

    $report = Report::withTrashed()->findOrFail($id);
    [$storage, $screenshot, $video] = purgeTestMedia($report);
    app(Comment::class)->create(['report_id' => $id, 'author_id' => $author['id'], 'body' => 'Gone too.']);
    $report->members()->attach($member['id']);

    $this->deleteJson("/redline/api/report/{$id}", [], $headers)->assertNoContent();

    app(ReportActions::class)->purge($report);

    expect(Report::withTrashed()->find($id))->toBeNull()
        ->and(Comment::query()->where('report_id', $id)->count())->toBe(0)
        ->and(Screenshot::query()->where('report_id', $id)->count())->toBe(0)
        ->and(Video::query()->where('report_id', $id)->count())->toBe(0)
        ->and(DB::connection('redline')->table('redline_members')->where('report_id', $id)->count())->toBe(0)
        ->and(file_exists($storage->screenshotPath().DIRECTORY_SEPARATOR.$screenshot))->toBeFalse()
        ->and(file_exists($storage->videoPath().DIRECTORY_SEPARATOR.$video))->toBeFalse();

    $snapshot = [
        'title' => 'Purge me.',
        'location' => '/purge',
        'url' => 'https://staging.example.com/dashboard',
        'status' => 'new',
        'author' => $author['name'],
    ];

    $created = EventModel::query()->where('type', 'report_created')->firstOrFail();
    $archived = EventModel::query()->where('type', 'report_archived')->firstOrFail();
    $deleted = EventModel::query()->where('type', 'report_deleted')->firstOrFail();

    expect($created->report_id)->toBeNull()
        ->and($created->report_snapshot)->toBe($snapshot)
        ->and($archived->report_id)->toBeNull()
        ->and($archived->report_snapshot)->toBe($snapshot)
        ->and($deleted->report_id)->toBeNull()
        ->and($deleted->actor_id)->toBeNull()
        ->and($deleted->context)->toBe($snapshot)
        ->and($deleted->report_snapshot)->toBe($snapshot);
});

it('purges a live report the same way', function () {
    $author = purgeTestUser();
    $report = purgeTestReport($author);
    [$storage, $screenshot, $video] = purgeTestMedia($report);

    app(ReportActions::class)->purge($report);

    expect(Report::withTrashed()->find($report->id))->toBeNull()
        ->and(Screenshot::query()->where('report_id', $report->id)->count())->toBe(0)
        ->and(file_exists($storage->screenshotPath().DIRECTORY_SEPARATOR.$screenshot))->toBeFalse()
        ->and(file_exists($storage->videoPath().DIRECTORY_SEPARATOR.$video))->toBeFalse()
        ->and(EventModel::query()->where('type', 'report_deleted')->count())->toBe(1);
});

it('emits ReportDeleted with no actor and the snapshot', function () {
    $author = purgeTestUser();
    $report = purgeTestReport($author);
    $report->delete();

    Event::fake([ReportDeleted::class]);

    app(ReportActions::class)->purge($report);

    Event::assertDispatchedTimes(ReportDeleted::class, 1);
    Event::assertDispatched(ReportDeleted::class, fn (ReportDeleted $event): bool => $event->actor === null
        && $event->report->id === $report->id
        && $event->snapshot()['title'] === 'Purge me.'
        && $event->snapshot()['author'] === $author['name']
        && $event->record?->report_id === null
        && $event->record?->actor_id === null);
});

it('leaves the row in place for archive and restore', function () {
    $author = purgeTestUser();
    $report = purgeTestReport($author);
    $headers = ['Authorization' => 'Bearer '.makeAuthToken($author)];

    $this->deleteJson("/redline/api/report/{$report->id}", [], $headers)->assertNoContent();
    expect(Report::withTrashed()->find($report->id))->not->toBeNull();

    $this->postJson("/redline/api/report/{$report->id}/restore", [], $headers)->assertOk();
    expect(Report::withTrashed()->find($report->id))->not->toBeNull();
});
