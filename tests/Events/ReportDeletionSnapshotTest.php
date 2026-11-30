<?php

use Illuminate\Support\Facades\Event;
use Zipavlin\Redline\Enums\Status;
use Zipavlin\Redline\Events\ReportDeleted;
use Zipavlin\Redline\Models\Event as EventModel;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;

beforeEach(function () {
    ensureRedlineDirectories();
});

function openReportForSnapshot(array $user, array $data = []): string
{
    return test()->postJson('/redline/api/report', $data ?: makeReportData(), [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertStatus(201)->json('id');
}

function deleteReportForSnapshot(string $id, array $user): void
{
    test()->deleteJson("/redline/api/report/{$id}", [], [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertNoContent();
}

it('resolves the event relations in both directions', function () {
    $reporter = makeUser('reporter');
    $id = openReportForSnapshot($reporter);
    $report = Report::query()->findOrFail($id);

    $event = $report->events()->where('type', 'report_created')->firstOrFail();

    expect($event->report->id)->toBe($id)
        ->and($event->actor)->toBeInstanceOf(User::class)
        ->and($event->actor->id)->toBe($reporter['id']);
});

it('nulls report_id and keeps a snapshot naming the report on its stored events', function () {
    $reporter = makeUser('reporter');
    $data = makeReportData(['body' => "<p>Printer smells of smoke.</p>\n<p>Second line.</p>", 'location' => '/checkout']);
    $id = openReportForSnapshot($reporter, $data);

    deleteReportForSnapshot($id, $reporter);

    $rows = EventModel::query()->where('type', 'report_created')->get();

    expect($rows)->toHaveCount(1);

    foreach ($rows as $row) {
        expect($row->report_id)->toBeNull()
            ->and($row->report)->toBeNull()
            ->and($row->report_snapshot)->toMatchArray([
                'title' => 'Printer smells of smoke.',
                'location' => '/checkout',
                'url' => $data['url'],
                'status' => Status::NEW->value,
                'author' => $reporter['name'],
            ]);
    }
});

it('stores report_deleted with a null report_id and the snapshot in context', function () {
    $reporter = makeUser('reporter');
    $id = openReportForSnapshot($reporter);

    deleteReportForSnapshot($id, $reporter);

    $row = EventModel::query()->where('type', 'report_deleted')->firstOrFail();
    $sibling = EventModel::query()->where('type', 'report_created')->firstOrFail();

    expect($row->report_id)->toBeNull()
        ->and($row->context)->toHaveKeys(['title', 'location', 'url', 'status', 'author'])
        ->and($row->context['title'])->toBe('Something is broken here.')
        ->and($row->context['location'])->toBe('/dashboard')
        ->and($row->context['author'])->toBe($reporter['name'])
        ->and($row->report_snapshot)->toBe($row->context)
        ->and($row->report_snapshot)->toBe($sibling->report_snapshot);
});

it('leaves another report rows and snapshot untouched', function () {
    $reporter = makeUser('reporter');
    $deletedId = openReportForSnapshot($reporter);
    $keptId = openReportForSnapshot($reporter);

    deleteReportForSnapshot($deletedId, $reporter);

    $kept = EventModel::query()->where('report_id', $keptId)->get();

    expect($kept)->not->toBeEmpty()
        ->and($kept->every(fn (EventModel $event): bool => $event->report_snapshot === null))->toBeTrue();
});

it('deletes a report whose events table holds nothing for it', function () {
    $reporter = makeUser('reporter');
    $id = openReportForSnapshot($reporter);

    EventModel::query()->where('report_id', $id)->delete();

    deleteReportForSnapshot($id, $reporter);

    expect(Report::query()->find($id))->toBeNull()
        ->and(EventModel::query()->where('type', 'report_deleted')->firstOrFail()->report_id)->toBeNull();
});

it('emits ReportDeleted with the report and the snapshot on the payload', function () {
    $reporter = makeUser('reporter');
    $id = openReportForSnapshot($reporter);

    Event::fake([ReportDeleted::class]);

    deleteReportForSnapshot($id, $reporter);

    Event::assertDispatched(ReportDeleted::class, fn (ReportDeleted $event): bool => $event->report->id === $id
        && $event->report->body === 'Something is broken here.'
        && $event->snapshot()['author'] === $reporter['name']
        && $event->snapshot()['title'] === 'Something is broken here.'
        && $event->record?->report_id === null);
});
