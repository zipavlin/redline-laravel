<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Zipavlin\Redline\Events\ReportCreated;
use Zipavlin\Redline\Mcp\Tools\ReportCreateTool;
use Zipavlin\Redline\Models\Event as EventModel;
use Zipavlin\Redline\Models\Report;

beforeEach(function () {
    ensureRedlineDirectories();
});

it('dispatches exactly one ReportCreated from the HTTP create with actor, report and stored row', function () {
    Event::fake([ReportCreated::class]);
    $user = makeUser('reporter');

    $response = $this->postJson('/redline/api/report', makeReportData(), [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertStatus(201);

    Event::assertDispatchedTimes(ReportCreated::class, 1);
    Event::assertDispatched(ReportCreated::class, function (ReportCreated $event) use ($user, $response): bool {
        return $event->actor->id === $user['id']
            && $event->report->id === $response->json('id')
            && $event->record?->type === ReportCreated::TYPE
            && $event->record?->subject_id === $response->json('id');
    });
});

it('stores the created report as one redline_events row', function () {
    $user = makeUser('reporter');

    $response = $this->postJson('/redline/api/report', makeReportData(), [
        'Authorization' => 'Bearer '.makeAuthToken($user),
    ])->assertStatus(201);

    $row = EventModel::query()->sole();

    expect($row->type)->toBe('report_created')
        ->and($row->report_id)->toBe($response->json('id'))
        ->and($row->subject_type)->toBe(Report::class)
        ->and($row->subject_id)->toBe($response->json('id'))
        ->and($row->actor_id)->toBe($user['id'])
        ->and($row->context)->toBe([])
        ->and(Str::isUuid($row->id))->toBeTrue()
        ->and($row->created_at)->not->toBeNull();
});

it('dispatches ReportCreated identically from the MCP report_create tool', function () {
    Event::fake([ReportCreated::class]);
    $caller = makeMcpCallerUser();

    $payload = mcpToolPayload(mcpToolRun(ReportCreateTool::class, [
        'url' => 'https://staging.example.com/checkout',
        'body' => '<p>Broken.</p>',
    ], $caller));

    Event::assertDispatchedTimes(ReportCreated::class, 1);
    Event::assertDispatched(ReportCreated::class, fn (ReportCreated $event): bool => $event->actor->id === $caller->id
        && $event->report->id === $payload['id']);
});

it('dispatches nothing when the events feature is off', function () {
    config(['redline.features' => []]);
    Event::fake([ReportCreated::class]);

    $this->postJson('/redline/api/report', makeReportData(), authHeaders('reporter'))
        ->assertStatus(201);

    Event::assertNotDispatched(ReportCreated::class);
});

it('stores no row when the events feature is off', function () {
    config(['redline.features' => []]);

    $this->postJson('/redline/api/report', makeReportData(), authHeaders('reporter'))
        ->assertStatus(201);

    expect(EventModel::query()->count())->toBe(0);
});

it('keeps the create standing and warns when the events table is gone', function () {
    Schema::connection('redline')->drop('redline_events');
    Log::spy();

    $response = $this->postJson('/redline/api/report', makeReportData(), authHeaders('reporter'))
        ->assertStatus(201);

    expect(Report::query()->find($response->json('id')))->not->toBeNull();
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, 'QueryException')
            && str_contains($message, 'no such table: redline_events'))
        ->atLeast()->once();
});

it('keeps the create standing and warns when a host listener throws', function () {
    Log::spy();
    Event::listen(ReportCreated::class, function (): void {
        throw new RuntimeException('host listener exploded');
    });

    $response = $this->postJson('/redline/api/report', makeReportData(), authHeaders('reporter'))
        ->assertStatus(201);

    expect(Report::query()->find($response->json('id')))->not->toBeNull()
        ->and(EventModel::query()->count())->toBe(1);

    Log::shouldHaveReceived('warning')
        ->atLeast()->once()->withArgs(fn (string $message): bool => str_contains($message, 'report_created')
            && str_contains($message, 'host listener exploded'));
});

it('skips the emit when the freshly read report is gone', function () {
    Report::created(function (Report $report): void {
        DB::connection('redline')->table('redline_reports')->where('id', $report->id)->delete();
    });

    $this->postJson('/redline/api/report', makeReportData(), authHeaders('reporter'))
        ->assertStatus(201);

    expect(Report::query()->count())->toBe(0)
        ->and(EventModel::query()->count())->toBe(0);
});
