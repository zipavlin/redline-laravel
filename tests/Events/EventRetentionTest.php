<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Zipavlin\Redline\Models\Event as EventModel;
use Zipavlin\Redline\Models\Report;

function seedPastEvent(int $daysAgo): EventModel
{
    $event = new EventModel;
    $event->forceFill([
        'type' => 'report_created',
        // A stored event may have lost its report anchor; retention only reads created_at.
        'report_id' => null,
        'subject_type' => Report::class,
        'subject_id' => (string) Str::uuid7(),
        'actor_id' => (string) Str::uuid7(),
        'context' => [],
        'created_at' => now()->subDays($daysAgo),
    ])->save();

    return $event;
}

beforeEach(function () {
    ensureRedlineDirectories();
});

it('prunes events past the retention window on the next write', function () {
    $stale = seedPastEvent(91);

    $this->postJson('/redline/api/report', makeReportData(), authHeaders('reporter'))
        ->assertStatus(201);

    expect(EventModel::query()->whereKey($stale->id)->exists())->toBeFalse()
        ->and(EventModel::query()->count())->toBe(1);
});

it('keeps every event when the retention window is zero', function () {
    config(['redline.events.retention_days' => 0]);
    $stale = seedPastEvent(365);

    $this->postJson('/redline/api/report', makeReportData(), authHeaders('reporter'))
        ->assertStatus(201);

    expect(EventModel::query()->whereKey($stale->id)->exists())->toBeTrue()
        ->and(EventModel::query()->count())->toBe(2);
});

it('keeps the write standing and warns when the prune fails', function () {
    Cache::shouldReceive('add')->once()->andThrow(new RuntimeException('cache down'));
    Log::spy();

    $response = $this->postJson('/redline/api/report', makeReportData(), authHeaders('reporter'))
        ->assertStatus(201);

    expect(Report::query()->find($response->json('id')))->not->toBeNull()
        ->and(EventModel::query()->count())->toBe(1);
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, 'event prune failed'))
        ->atLeast()->once();
});

it('prunes at most once per day', function () {
    $this->postJson('/redline/api/report', makeReportData(), authHeaders('reporter'))
        ->assertStatus(201);

    $stale = seedPastEvent(91);

    $this->postJson('/redline/api/report', makeReportData(), authHeaders('reporter'))
        ->assertStatus(201);

    expect(EventModel::query()->whereKey($stale->id)->exists())->toBeTrue();
});
