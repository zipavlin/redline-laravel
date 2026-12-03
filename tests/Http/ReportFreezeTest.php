<?php

use Illuminate\Http\UploadedFile;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Event as EventModel;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\Screenshot;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Models\Video;

beforeEach(function () {
    ensureRedlineDirectories();
});

function freezeTestUser(string $role = 'reporter'): array
{
    static $counter = 0;
    $counter++;

    return app(User::class)->create([
        'name' => "Freeze User {$counter}",
        'email' => "freeze-user{$counter}@example.com",
        'role' => $role,
    ])->toArray();
}

function freezeTestReport(array $author): Report
{
    return app(Report::class)->create([
        'author_id' => $author['id'],
        'url' => 'https://example.com/freeze',
        'location' => '/freeze',
        'body' => 'Original body.',
        'status' => 'new',
    ]);
}

it('refuses every report field write on an archived report', function () {
    $author = freezeTestUser();
    $report = freezeTestReport($author);
    $admin = ['Authorization' => 'Bearer '.makeAuthToken(freezeTestUser('admin'))];
    $owner = ['Authorization' => 'Bearer '.makeAuthToken($author)];

    $report->delete();

    $eventsBefore = EventModel::query()->where('report_id', $report->id)->count();

    $this->patchJson("/redline/api/report/{$report->id}", ['body' => 'Changed.'], $owner)->assertStatus(403);
    $this->patchJson("/redline/api/report/{$report->id}/status", ['status' => 'noticed'], $admin)->assertStatus(403);
    $this->patchJson("/redline/api/report/{$report->id}/priority", ['priority' => 'high'], $admin)->assertStatus(403);
    $this->patchJson("/redline/api/report/{$report->id}/due_at", ['due_at' => '2026-12-01T10:00:00+02:00'], $admin)->assertStatus(403);
    $this->postJson("/redline/api/report/{$report->id}/move", ['x' => 10, 'y' => 20], $admin)->assertStatus(403);

    $fresh = Report::withTrashed()->find($report->id);

    expect($fresh->body)->toBe('Original body.')
        ->and($fresh->status)->toBe('new')
        ->and($fresh->priority)->toBe('normal')
        ->and($fresh->due_at)->toBeNull()
        ->and($fresh->pin)->toBeNull()
        ->and(EventModel::query()->where('report_id', $report->id)->count())->toBe($eventsBefore);
});

it('refuses comment writes on an archived report', function () {
    $author = freezeTestUser();
    $report = freezeTestReport($author);
    $comment = app(Comment::class)->create([
        'report_id' => $report->id,
        'author_id' => $author['id'],
        'body' => 'Kept.',
    ]);
    $owner = ['Authorization' => 'Bearer '.makeAuthToken($author)];

    $report->delete();

    $this->postJson("/redline/api/report/{$report->id}/comment", ['body' => 'Nope.'], $owner)->assertStatus(403);
    $this->patchJson("/redline/api/report/{$report->id}/comment/{$comment->id}", ['body' => 'Changed.'], $owner)->assertStatus(403);
    $this->deleteJson("/redline/api/report/{$report->id}/comment/{$comment->id}", [], $owner)->assertStatus(403);

    $comments = Comment::query()->where('report_id', $report->id)->get();

    expect($comments)->toHaveCount(1)
        ->and($comments[0]->body)->toBe('Kept.');
});

it('refuses member changes on an archived report', function () {
    $admin = freezeTestUser('admin');
    $report = freezeTestReport($admin);
    $member = freezeTestUser();
    $other = freezeTestUser();
    $report->members()->attach($member['id']);

    $headers = ['Authorization' => 'Bearer '.makeAuthToken($admin)];

    $report->delete();

    $this->postJson("/redline/api/report/{$report->id}/member", ['user_ids' => [$other['id']]], $headers)->assertStatus(403);
    $this->deleteJson("/redline/api/report/{$report->id}/member", ['user_ids' => [$member['id']]], $headers)->assertStatus(403);

    expect($report->members()->pluck('id')->all())->toBe([$member['id']]);
});

it('refuses media attachments on an archived report', function () {
    $admin = freezeTestUser('admin');
    $report = freezeTestReport($admin);
    $headers = ['Authorization' => 'Bearer '.makeAuthToken($admin)];

    $report->delete();

    $this->postJson("/redline/api/report/{$report->id}/screenshot", [
        'screenshot' => UploadedFile::fake()->create('shot.png', 10, 'image/png'),
    ], $headers)->assertStatus(403);

    $this->postJson("/redline/api/report/{$report->id}/video", [
        'video' => UploadedFile::fake()->create('clip.webm', 10, 'video/webm'),
    ], $headers)->assertStatus(403);

    expect(Screenshot::query()->where('report_id', $report->id)->exists())->toBeFalse()
        ->and(Video::query()->where('report_id', $report->id)->exists())->toBeFalse();
});

it('keeps the same writes working on a live report', function () {
    $author = freezeTestUser();
    $report = freezeTestReport($author);
    $admin = freezeTestUser('admin');
    $owner = ['Authorization' => 'Bearer '.makeAuthToken($author)];
    $adminHeaders = ['Authorization' => 'Bearer '.makeAuthToken($admin)];

    $this->patchJson("/redline/api/report/{$report->id}", ['body' => 'Changed.'], $owner)->assertOk();
    $this->patchJson("/redline/api/report/{$report->id}/status", ['status' => 'noticed'], $adminHeaders)->assertOk();
    $this->patchJson("/redline/api/report/{$report->id}/priority", ['priority' => 'high'], $adminHeaders)->assertOk();
    $this->postJson("/redline/api/report/{$report->id}/move", ['x' => 10, 'y' => 20], $adminHeaders)->assertOk();
    $this->postJson("/redline/api/report/{$report->id}/comment", ['body' => 'Fine.'], $owner)->assertStatus(201);
    $this->postJson("/redline/api/report/{$report->id}/member", ['user_ids' => [freezeTestUser()['id']]], $adminHeaders)->assertOk();
});
