<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Zipavlin\Redline\Enums\Status;
use Zipavlin\Redline\Events\RedlineEvent;
use Zipavlin\Redline\Events\ReportArchived;
use Zipavlin\Redline\Events\ReportBodyUpdated;
use Zipavlin\Redline\Events\ReportDueAtChanged;
use Zipavlin\Redline\Events\ReportPriorityChanged;
use Zipavlin\Redline\Events\ReportStatusChanged;
use Zipavlin\Redline\Mcp\Tools\ReportUpdateStatusTool;
use Zipavlin\Redline\Models\Event as EventModel;
use Zipavlin\Redline\Models\Report;

beforeEach(function () {
    ensureRedlineDirectories();
});

function openReportForEvents(array $user): string
{
    return test()->postJson('/redline/api/report', makeReportData(), [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertStatus(201)->json('id');
}

it('dispatches ReportBodyUpdated alone when the body is rewritten', function () {
    Event::fake([ReportBodyUpdated::class]);
    $reporter = makeUser('reporter');
    $id = openReportForEvents($reporter);

    $this->patchJson("/redline/api/report/{$id}", ['body' => '<p>Rewritten.</p>'], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertOk();

    Event::assertDispatchedTimes(ReportBodyUpdated::class, 1);
    Event::assertDispatched(ReportBodyUpdated::class, fn (ReportBodyUpdated $event): bool => $event->actor->id === $reporter['id']
        && $event->report->id === $id);
});

it('dispatches ReportStatusChanged with the previous and target status', function () {
    $reporter = makeUser('reporter');
    $id = openReportForEvents($reporter);
    $developer = makeUser('developer');

    Event::fake([ReportStatusChanged::class]);

    $this->patchJson("/redline/api/report/{$id}/status", ['status' => 'noticed'], [
        'Authorization' => 'Bearer '.makeAuthToken($developer),
    ])->assertOk();

    Event::assertDispatchedTimes(ReportStatusChanged::class, 1);
    Event::assertDispatched(ReportStatusChanged::class, fn (ReportStatusChanged $event): bool => $event->actor->id === $developer['id']
        && $event->report->id === $id
        && $event->from === Status::NEW
        && $event->to === Status::NOTICED);
});

it('stores the status change as a row carrying from and to', function () {
    $reporter = makeUser('reporter');
    $id = openReportForEvents($reporter);

    $this->patchJson("/redline/api/report/{$id}/status", ['status' => 'noticed'], authHeaders())
        ->assertOk();

    $row = EventModel::query()->where('type', 'report_status_changed')->sole();

    expect($row->report_id)->toBe($id)
        ->and($row->subject_type)->toBe(Report::class)
        ->and($row->subject_id)->toBe($id)
        ->and($row->context)->toBe(['from' => 'new', 'to' => 'noticed']);
});

it('dispatches one ReportStatusChanged from the MCP tool, with the acceptor sync riding it', function () {
    $reporter = makeUser('reporter');
    $id = openReportForEvents($reporter);
    $caller = makeMcpCallerUser();

    // The acceptor only follows the noticed -> progress transition.
    $this->patchJson("/redline/api/report/{$id}/status", ['status' => 'noticed'], [
        'Authorization' => 'Bearer '.makeAuthToken($caller->toArray()),
    ])->assertOk();

    Event::fake([ReportStatusChanged::class]);

    $payload = mcpToolPayload(mcpToolRun(ReportUpdateStatusTool::class, [
        'report' => $id,
        'status' => 'progress',
    ], $caller));

    expect($payload['status'])->toBe('progress');

    Event::assertDispatchedTimes(ReportStatusChanged::class, 1);
    Event::assertDispatched(ReportStatusChanged::class, fn (ReportStatusChanged $event): bool => $event->actor->id === $caller->id
        && $event->report->id === $id
        && $event->from === Status::NOTICED
        && $event->to === Status::PROGRESS);

    expect(Report::query()->findOrFail($id)->members()->whereKey($caller->id)->exists())->toBeTrue();
});

it('dispatches ReportPriorityChanged with the previous and target level', function () {
    $reporter = makeUser('reporter');
    $id = openReportForEvents($reporter);

    Event::fake([ReportPriorityChanged::class]);

    $this->patchJson("/redline/api/report/{$id}/priority", ['priority' => 'high'], authHeaders())
        ->assertOk();

    Event::assertDispatchedTimes(ReportPriorityChanged::class, 1);
    Event::assertDispatched(ReportPriorityChanged::class, fn (ReportPriorityChanged $event): bool => $event->report->id === $id
        && $event->from === 'normal'
        && $event->to === 'high');
});

it('dispatches ReportDueAtChanged with the stored UTC instants', function () {
    $reporter = makeUser('reporter');
    $id = openReportForEvents($reporter);

    Event::fake([ReportDueAtChanged::class]);

    $this->patchJson("/redline/api/report/{$id}/due_at", ['due_at' => '2026-12-01T10:00:00+02:00'], authHeaders())
        ->assertOk();

    $expected = Carbon::parse('2026-12-01T10:00:00+02:00')->utc()->toISOString();

    Event::assertDispatchedTimes(ReportDueAtChanged::class, 1);
    Event::assertDispatched(ReportDueAtChanged::class, fn (ReportDueAtChanged $event): bool => $event->report->id === $id
        && $event->from === null
        && $event->to === $expected);

    $this->patchJson("/redline/api/report/{$id}/due_at", ['due_at' => null], authHeaders())
        ->assertOk();

    Event::assertDispatched(ReportDueAtChanged::class, fn (ReportDueAtChanged $event): bool => $event->from === $expected
        && $event->to === null);
});

it('stores the pin payload on a move', function () {
    $reporter = makeUser('reporter');
    $id = openReportForEvents($reporter);

    $this->postJson("/redline/api/report/{$id}/move", ['x' => 10, 'y' => 20], authHeaders())
        ->assertOk();

    $pin = Report::query()->findOrFail($id)->pin;

    expect((float) $pin['x'])->toBe(10.0)
        ->and((float) $pin['y'])->toBe(20.0);
});

it('dispatches ReportArchived when a report is archived', function () {
    Event::fake([ReportArchived::class]);
    $reporter = makeUser('reporter');
    $id = openReportForEvents($reporter);

    $this->deleteJson("/redline/api/report/{$id}", [], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertNoContent();

    Event::assertDispatchedTimes(ReportArchived::class, 1);
    Event::assertDispatched(ReportArchived::class, fn (ReportArchived $event): bool => $event->actor->id === $reporter['id']
        && $event->report->id === $id
        && $event->report->deleted_at !== null
        && $event->record?->report_id === $id);

    expect(Report::query()->find($id))->toBeNull()
        ->and(Report::withTrashed()->find($id))->not->toBeNull();
});

it('keeps the stored events of an archived report', function () {
    $reporter = makeUser('reporter');
    $id = openReportForEvents($reporter);

    $this->deleteJson("/redline/api/report/{$id}", [], [
        'Authorization' => 'Bearer '.makeAuthToken($reporter),
    ])->assertNoContent();

    expect(EventModel::query()->where('report_id', $id)->where('type', 'report_created')->exists())->toBeTrue()
        ->and(EventModel::query()->where('report_id', $id)->where('type', 'report_archived')->exists())->toBeTrue();
});

it('dispatches nothing for a repeated write that changes nothing', function () {
    Event::fake([
        ReportBodyUpdated::class,
        ReportPriorityChanged::class,
        ReportDueAtChanged::class,
    ]);

    $reporter = makeUser('reporter');
    $id = openReportForEvents($reporter);
    $author = ['Authorization' => 'Bearer '.makeAuthToken($reporter)];

    $this->patchJson("/redline/api/report/{$id}", ['body' => '<p>Same body.</p>'], $author)->assertOk();
    $this->patchJson("/redline/api/report/{$id}", ['body' => '<p>Same body.</p>'], $author)->assertOk();
    Event::assertDispatchedTimes(ReportBodyUpdated::class, 1);

    $this->patchJson("/redline/api/report/{$id}/priority", ['priority' => 'high'], authHeaders())->assertOk();
    $this->patchJson("/redline/api/report/{$id}/priority", ['priority' => 'high'], authHeaders())->assertOk();
    Event::assertDispatchedTimes(ReportPriorityChanged::class, 1);

    $due = ['due_at' => '2026-12-01T10:00:00+02:00'];
    $this->patchJson("/redline/api/report/{$id}/due_at", $due, authHeaders())->assertOk();
    $this->patchJson("/redline/api/report/{$id}/due_at", $due, authHeaders())->assertOk();
    Event::assertDispatchedTimes(ReportDueAtChanged::class, 1);
});

it('keeps the vocabulary to the final event classes', function () {
    $classes = array_map(
        fn (string $file): string => 'Zipavlin\\Redline\\Events\\'.basename($file, '.php'),
        glob(dirname(__DIR__, 2).'/src/Events/*.php'),
    );

    $classes = array_values(array_diff($classes, [RedlineEvent::class]));

    expect($classes)->toHaveCount(16)
        ->and(array_unique(array_map(fn (string $class): string => $class::TYPE, $classes)))->toHaveCount(16);

    foreach ($classes as $class) {
        $reflection = new ReflectionClass($class);

        expect($reflection->isFinal())->toBeTrue()
            ->and($reflection->isSubclassOf(RedlineEvent::class))->toBeTrue();
    }
});
