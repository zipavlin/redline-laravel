<?php

use Illuminate\Support\Facades\Event;
use Zipavlin\Redline\Events\ReportArchived;
use Zipavlin\Redline\Models\Event as EventModel;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;

beforeEach(function () {
    ensureRedlineDirectories();
});

function openReportForArchive(array $user, array $data = []): string
{
    return test()->postJson('/redline/api/report', $data ?: makeReportData(), [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertStatus(201)->json('id');
}

function archiveReportForEvent(string $id, array $user): void
{
    test()->deleteJson("/redline/api/report/{$id}", [], [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertNoContent();
}

it('resolves the event relations in both directions', function () {
    $reporter = makeUser('reporter');
    $id = openReportForArchive($reporter);
    $report = Report::query()->findOrFail($id);

    $event = $report->events()->where('type', 'report_created')->firstOrFail();

    expect($event->report->id)->toBe($id)
        ->and($event->actor)->toBeInstanceOf(User::class)
        ->and($event->actor->id)->toBe($reporter['id']);
});

it('keeps the row with deleted_at set', function () {
    $reporter = makeUser('reporter');
    $id = openReportForArchive($reporter);

    archiveReportForEvent($id, $reporter);

    $archived = Report::withTrashed()->findOrFail($id);

    expect(Report::query()->find($id))->toBeNull()
        ->and($archived->deleted_at)->not->toBeNull()
        ->and($archived->body)->toBe('Something is broken here.');
});

it('keeps its stored events anchored and writes no snapshot', function () {
    $reporter = makeUser('reporter');
    $data = makeReportData(['body' => "<p>Printer smells of smoke.</p>\n<p>Second line.</p>", 'location' => '/checkout']);
    $id = openReportForArchive($reporter, $data);

    archiveReportForEvent($id, $reporter);

    $rows = EventModel::query()->where('report_id', $id)->get();

    expect($rows)->not->toBeEmpty()
        ->and($rows->every(fn (EventModel $event): bool => $event->report_snapshot === null))->toBeTrue()
        ->and($rows->first()->report?->id)->toBe($id);
});

it('stores report_archived with the report and the actor', function () {
    $reporter = makeUser('reporter');
    $id = openReportForArchive($reporter);

    archiveReportForEvent($id, $reporter);

    $row = EventModel::query()->where('type', 'report_archived')->firstOrFail();

    expect($row->report_id)->toBe($id)
        ->and($row->actor_id)->toBe($reporter['id'])
        ->and($row->context)->toBe([])
        ->and($row->report_snapshot)->toBeNull();
});

it('emits ReportArchived with the report and the actor on the payload', function () {
    $reporter = makeUser('reporter');
    $id = openReportForArchive($reporter);

    Event::fake([ReportArchived::class]);

    archiveReportForEvent($id, $reporter);

    Event::assertDispatched(ReportArchived::class, fn (ReportArchived $event): bool => $event->report->id === $id
        && $event->actor->id === $reporter['id']
        && $event->record?->report_id === $id);
});

it('emits nothing more when an archived report is archived again', function () {
    $reporter = makeUser('reporter');
    $id = openReportForArchive($reporter);

    Event::fake([ReportArchived::class]);

    archiveReportForEvent($id, $reporter);
    archiveReportForEvent($id, $reporter);

    Event::assertDispatchedTimes(ReportArchived::class, 1);
    expect(EventModel::query()->where('type', 'report_archived')->count())->toBe(1);
});

it('leaves another report rows untouched', function () {
    $reporter = makeUser('reporter');
    $archivedId = openReportForArchive($reporter);
    $keptId = openReportForArchive($reporter);

    archiveReportForEvent($archivedId, $reporter);

    $kept = EventModel::query()->where('report_id', $keptId)->get();

    expect(Report::query()->find($keptId))->not->toBeNull()
        ->and($kept)->not->toBeEmpty()
        ->and($kept->every(fn (EventModel $event): bool => $event->report_snapshot === null))->toBeTrue();
});
