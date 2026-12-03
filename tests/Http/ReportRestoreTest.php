<?php

use Illuminate\Support\Facades\Event;
use Zipavlin\Redline\Events\ReportRestored;
use Zipavlin\Redline\Models\Event as EventModel;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;

beforeEach(function () {
    ensureRedlineDirectories();
});

function restoreTestUser(string $role = 'reporter'): array
{
    static $counter = 0;
    $counter++;

    return app(User::class)->create([
        'name' => "Restore User {$counter}",
        'email' => "restore-user{$counter}@example.com",
        'role' => $role,
    ])->toArray();
}

function restoreTestReport(array $author): Report
{
    return app(Report::class)->create([
        'author_id' => $author['id'],
        'url' => 'https://example.com/restore',
        'location' => '/restore',
        'body' => 'Restored report.',
        'status' => 'new',
    ]);
}

function restoreTestHeaders(array $user): array
{
    return ['Authorization' => 'Bearer '.makeAuthToken($user)];
}

it('returns an archived report to the lists and aggregates', function () {
    $author = restoreTestUser();
    $report = restoreTestReport($author);
    $headers = restoreTestHeaders($author);

    $this->deleteJson("/redline/api/report/{$report->id}", [], $headers)->assertNoContent();

    $this->getJson('/redline/api/report', $headers)->assertStatus(200)
        ->assertJsonPath('meta.total', 0);

    $body = $this->postJson("/redline/api/report/{$report->id}/restore", [], $headers)
        ->assertStatus(200)
        ->json();

    expect($body['id'])->toBe($report->id)
        ->and($body['deleted_at'])->toBeNull()
        ->and($body['body'])->toBe('Restored report.')
        ->and($body['status'])->toBe('new');

    $this->getJson('/redline/api/report', $headers)->assertStatus(200)
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $report->id);

    $this->getJson('/redline/api/report/aggregate?aggregate[status:count]', $headers)
        ->assertStatus(200)
        ->assertJsonPath('status.count', ['new' => 1]);
});

it('returns the base row in the update-body shape', function () {
    $developer = restoreTestUser('developer');
    $report = restoreTestReport($developer);
    $headers = restoreTestHeaders($developer);

    $this->deleteJson("/redline/api/report/{$report->id}", [], $headers)->assertNoContent();

    $body = $this->postJson("/redline/api/report/{$report->id}/restore", [], $headers)
        ->assertStatus(200)
        ->json();

    expect($body)->toHaveKeys(['id', 'status', 'priority', 'due_at', 'deleted_at', 'body', 'system'])
        ->and($body['system'])->toBeNull();
});

it('leaves a live report untouched and emits nothing', function () {
    $author = restoreTestUser();
    $report = restoreTestReport($author);
    $headers = restoreTestHeaders($author);

    Event::fake([ReportRestored::class]);

    $eventsBefore = EventModel::query()->where('report_id', $report->id)->count();

    $body = $this->postJson("/redline/api/report/{$report->id}/restore", [], $headers)
        ->assertStatus(200)
        ->json();

    Event::assertNotDispatched(ReportRestored::class);

    expect($body['deleted_at'])->toBeNull()
        ->and(EventModel::query()->where('report_id', $report->id)->count())->toBe($eventsBefore);
});

it('gates restore exactly like archive', function () {
    $author = restoreTestUser();
    $report = restoreTestReport($author);
    $this->deleteJson("/redline/api/report/{$report->id}", [], restoreTestHeaders($author))->assertNoContent();

    $this->postJson("/redline/api/report/{$report->id}/restore", [], restoreTestHeaders($author))
        ->assertStatus(200);

    $admin = restoreTestUser('admin');
    $other = restoreTestReport(restoreTestUser());
    $this->deleteJson("/redline/api/report/{$other->id}", [], restoreTestHeaders($admin))->assertNoContent();

    $this->postJson("/redline/api/report/{$other->id}/restore", [], restoreTestHeaders($admin))
        ->assertStatus(200);

    $archived = restoreTestReport(restoreTestUser());
    $archived->delete();

    $this->postJson("/redline/api/report/{$archived->id}/restore", [], restoreTestHeaders(restoreTestUser('developer')))
        ->assertStatus(403);

    expect(Report::query()->find($archived->id))->toBeNull();

    $this->postJson('/redline/api/report/'.fake()->uuid().'/restore', [], restoreTestHeaders($admin))
        ->assertStatus(404);
});

it('emits ReportRestored once with the actor and the report', function () {
    $author = restoreTestUser();
    $report = restoreTestReport($author);
    $headers = restoreTestHeaders($author);

    $this->deleteJson("/redline/api/report/{$report->id}", [], $headers)->assertNoContent();

    Event::fake([ReportRestored::class]);

    $this->postJson("/redline/api/report/{$report->id}/restore", [], $headers)->assertStatus(200);
    $this->postJson("/redline/api/report/{$report->id}/restore", [], $headers)->assertStatus(200);

    Event::assertDispatchedTimes(ReportRestored::class, 1);
    Event::assertDispatched(ReportRestored::class, fn (ReportRestored $event): bool => $event->actor->id === $author['id']
        && $event->report->id === $report->id
        && $event->record?->report_id === $report->id);

    $rows = EventModel::query()->where('type', 'report_restored')->get();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->report_id)->toBe($report->id)
        ->and($rows[0]->context)->toBe([]);
});

it('lifts the freeze once the report is restored', function () {
    $author = restoreTestUser();
    $admin = restoreTestUser('admin');
    $report = restoreTestReport($author);
    $owner = restoreTestHeaders($author);
    $adminHeaders = restoreTestHeaders($admin);

    $this->deleteJson("/redline/api/report/{$report->id}", [], $owner)->assertNoContent();

    $this->patchJson("/redline/api/report/{$report->id}/status", ['status' => 'noticed'], $adminHeaders)
        ->assertStatus(403);

    $this->postJson("/redline/api/report/{$report->id}/restore", [], $owner)->assertStatus(200);

    $this->patchJson("/redline/api/report/{$report->id}/status", ['status' => 'noticed'], $adminHeaders)
        ->assertOk();
});
