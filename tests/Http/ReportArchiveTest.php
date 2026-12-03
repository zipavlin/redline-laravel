<?php

use Illuminate\Support\Str;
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

function archiveTestUser(string $role = 'reporter'): array
{
    static $counter = 0;
    $counter++;

    return app(User::class)->create([
        'name' => "Archive User {$counter}",
        'email' => "archive-user{$counter}@example.com",
        'role' => $role,
    ])->toArray();
}

function archiveTestReport(array $author, array $overrides = []): Report
{
    return app(Report::class)->create(array_merge([
        'author_id' => $author['id'],
        'url' => 'https://example.com/archive',
        'location' => '/archive',
        'body' => 'Archived report.',
        'status' => 'new',
    ], $overrides));
}

function archiveTestDelete(Report $report, array $user): void
{
    test()->deleteJson("/redline/api/report/{$report->id}", [], [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertStatus(204);
}

it('archives without removing media or writing a snapshot', function () {
    $author = archiveTestUser();
    $report = archiveTestReport($author);

    $storage = app(StorageProvider::class);
    $screenshotFile = 'archive-'.Str::uuid().'.png';
    $videoFile = 'archive-'.Str::uuid().'.webm';
    file_put_contents($storage->screenshotPath().DIRECTORY_SEPARATOR.$screenshotFile, 'png');
    file_put_contents($storage->videoPath().DIRECTORY_SEPARATOR.$videoFile, 'webm');

    app(Screenshot::class)->create(['report_id' => $report->id, 'path' => $screenshotFile]);
    app(Video::class)->create(['report_id' => $report->id, 'path' => $videoFile]);
    app(Comment::class)->create(['report_id' => $report->id, 'author_id' => $author['id'], 'body' => 'Still here.']);

    archiveTestDelete($report, $author);

    $archived = app(Report::class)->withTrashed()->find($report->id);

    expect(app(Report::class)->find($report->id))->toBeNull()
        ->and($archived)->not->toBeNull()
        ->and($archived->deleted_at)->not->toBeNull()
        ->and(file_exists($storage->screenshotPath().DIRECTORY_SEPARATOR.$screenshotFile))->toBeTrue()
        ->and(file_exists($storage->videoPath().DIRECTORY_SEPARATOR.$videoFile))->toBeTrue();

    $events = EventModel::query()->where('report_id', $report->id)->get();

    expect($events)->not->toBeEmpty()
        ->and($events->every(fn (EventModel $event): bool => $event->report_snapshot === null))->toBeTrue();
});

it('resolves an archived report with its comments, members, media and events', function () {
    $author = archiveTestUser();
    $member = archiveTestUser();
    $report = archiveTestReport($author);

    app(Comment::class)->create(['report_id' => $report->id, 'author_id' => $author['id'], 'body' => 'Still here.']);
    $report->members()->attach($member['id']);
    app(Screenshot::class)->create(['report_id' => $report->id, 'path' => 'x.png']);
    app(Video::class)->create(['report_id' => $report->id, 'path' => 'x.webm']);

    archiveTestDelete($report, $author);

    $body = $this->getJson(
        "/redline/api/report/{$report->id}?include[]=members&include[]=comments:count&include[screenshot]=url&include[video]=url",
        ['Authorization' => 'Bearer '.makeAuthToken($author)],
    )->assertStatus(200)->json();

    expect($body['deleted_at'])->not->toBeNull()
        ->and($body['members'])->toHaveCount(1)
        ->and($body['members'][0]['id'])->toBe($member['id'])
        ->and($body['comments_count'])->toBe(1)
        ->and($body['screenshot']['url'])->toBeString()
        ->and($body['video']['url'])->toBeString()
        ->and(app(Report::class)->withTrashed()->find($report->id)->events)->not->toBeEmpty();
});

it('keeps a live report unchanged and its deleted_at null', function () {
    $author = archiveTestUser();
    $report = archiveTestReport($author);

    $body = $this->getJson("/redline/api/report/{$report->id}", [
        'Authorization' => 'Bearer '.makeAuthToken($author),
    ])->assertStatus(200)->json();

    expect($body)->toHaveKey('deleted_at')
        ->and($body['deleted_at'])->toBeNull();
});

it('excludes archived reports from lists and aggregates and includes them through the filter', function () {
    $author = archiveTestUser();
    $live = archiveTestReport($author);
    $archived = archiveTestReport($author);

    archiveTestDelete($archived, $author);

    $list = $this->getJson('/redline/api/report', ['Authorization' => 'Bearer '.makeAuthToken($author)])
        ->assertStatus(200)->json();

    expect($list['meta']['total'])->toBe(1)
        ->and($list['data'][0]['id'])->toBe($live->id)
        ->and($list['data'][0]['deleted_at'])->toBeNull();

    $aggregate = $this->getJson('/redline/api/report/aggregate?aggregate[status:count]', [
        'Authorization' => 'Bearer '.makeAuthToken($author),
    ])->assertStatus(200)->json();

    expect($aggregate['status']['count'])->toBe(['new' => 1]);

    $archivedList = $this->getJson('/redline/api/report?filter[archived]=1', [
        'Authorization' => 'Bearer '.makeAuthToken($author),
    ])->assertStatus(200)->json();

    expect($archivedList['meta']['total'])->toBe(1)
        ->and($archivedList['data'][0]['id'])->toBe($archived->id)
        ->and($archivedList['data'][0]['deleted_at'])->not->toBeNull();

    $liveList = $this->getJson('/redline/api/report?filter[archived]=0', [
        'Authorization' => 'Bearer '.makeAuthToken($author),
    ])->assertStatus(200)->json();

    expect($liveList['meta']['total'])->toBe(1)
        ->and($liveList['data'][0]['id'])->toBe($live->id);
});

it('rejects unsupported archived filter shapes', function (string $query) {
    $author = archiveTestUser();

    $this->getJson('/redline/api/report?'.$query, ['Authorization' => 'Bearer '.makeAuthToken($author)])
        ->assertStatus(422);
})->with([
    'negated operator' => 'filter[archived:not]=1',
    'in operator' => 'filter[archived:in]=1',
    'unknown value' => 'filter[archived]=yes',
    'empty value' => 'filter[archived]=',
    'array value' => 'filter[archived][]=1',
]);

it('does not acknowledge an archived report when a developer reads it', function () {
    $author = archiveTestUser();
    $developer = archiveTestUser('developer');
    $report = archiveTestReport($author);

    archiveTestDelete($report, $author);

    $this->getJson("/redline/api/report/{$report->id}", [
        'Authorization' => 'Bearer '.makeAuthToken($developer),
    ])->assertStatus(200);

    expect(app(Report::class)->withTrashed()->find($report->id)->status)->toBe('new');
});
