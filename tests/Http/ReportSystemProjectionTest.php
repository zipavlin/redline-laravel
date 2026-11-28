<?php

use Illuminate\Support\Facades\DB;
use Zipavlin\Redline\Models\Report;

beforeEach(function () {
    ensureRedlineDirectories();
});

/**
 * The system payload the projection tests file, carrying a user_agent that
 * must reach no role - not even the developer.
 */
function systemWithAgent(): array
{
    return [
        'browser' => [
            'name' => 'Chrome',
            'version' => '121.0',
            'viewport_width' => 1440,
            'viewport_height' => 900,
            'user_agent' => 'UA-STRING-THAT-MUST-NOT-LEAK',
        ],
        'os' => ['name' => 'macOS'],
    ];
}

/**
 * Every write-response shape of ReportController, keyed by endpoint - the
 * projection must agree on all of them. $status is the caller's legal target
 * from the report's current status (a reporter off `new` has none; off
 * `noticed` its target is progress).
 */
function reportPatchShapes(string $id, string $status = 'noticed'): array
{
    return [
        '/redline/api/report/'.$id => ['body' => 'Updated body text here.'],
        '/redline/api/report/'.$id.'/move' => ['x' => 12.5, 'y' => 34.0],
        '/redline/api/report/'.$id.'/status' => ['status' => $status],
        '/redline/api/report/'.$id.'/priority' => ['priority' => 'high'],
        '/redline/api/report/'.$id.'/due_at' => ['due_at' => '2026-10-10T12:00:00Z'],
    ];
}

function bearerHeaders(array $user): array
{
    return ['Authorization' => 'Bearer '.makeAuthToken($user)];
}

function fileReport(array $author, array $overrides = []): array
{
    return test()->postJson('/redline/api/report', makeReportData($overrides ?: ['system' => systemWithAgent()]), bearerHeaders($author))
        ->assertStatus(201)
        ->json();
}

// ---------------------------------------------------------------------------
// Developer write responses carry system through the projection
// ---------------------------------------------------------------------------

it('gives a developer system data in the create response with user_agent stripped', function () {
    $body = fileReport(makeUser('developer'));

    expect($body['system']['browser']['name'])->toBe('Chrome')
        ->and($body['system']['os']['name'])->toBe('macOS')
        ->and($body['system']['browser'])->not->toHaveKey('user_agent')
        ->and(json_encode($body))->not->toContain('UA-STRING-THAT-MUST-NOT-LEAK');
});

it('gives a developer system data in every patch response shape with user_agent stripped', function () {
    // The developer authors the report: EDIT is author-only, so all five
    // write-response shapes are exercisable by the same caller.
    $developer = makeUser('developer');
    $body = fileReport($developer);

    foreach (reportPatchShapes($body['id']) as $endpoint => $payload) {
        $verb = str_contains($endpoint, '/move') ? 'postJson' : 'patchJson';
        $response = $this->{$verb}($endpoint, $payload, bearerHeaders($developer))->assertOk()->json();

        expect($response['system']['browser']['name'])->toBe('Chrome')
            ->and($response['system']['browser'])->not->toHaveKey('user_agent')
            ->and(json_encode($response))->not->toContain('UA-STRING-THAT-MUST-NOT-LEAK');
    }
});

// ---------------------------------------------------------------------------
// A reporter receives no system key from any endpoint
// ---------------------------------------------------------------------------

it('gives a reporter no system key from the create response', function () {
    $body = fileReport(makeUser('reporter'));

    expect($body)->not->toHaveKey('system')
        ->and(json_encode($body))->not->toContain('UA-STRING-THAT-MUST-NOT-LEAK');
});

it('gives a reporter no system key from any patch response shape', function () {
    $reporter = makeUser('reporter');
    $body = fileReport($reporter);

    // A reporter's legal first status target is progress, which only exists
    // off `noticed` - a developer moves the report there first.
    $this->patchJson("/redline/api/report/{$body['id']}/status", ['status' => 'noticed'], bearerHeaders(makeUser('developer')))
        ->assertOk();

    foreach (reportPatchShapes($body['id'], 'progress') as $endpoint => $payload) {
        $verb = str_contains($endpoint, '/move') ? 'postJson' : 'patchJson';
        $response = $this->{$verb}($endpoint, $payload, bearerHeaders($reporter))->assertOk()->json();

        expect($response)->not->toHaveKey('system')
            ->and(json_encode($response))->not->toContain('UA-STRING-THAT-MUST-NOT-LEAK');
    }
});

// ---------------------------------------------------------------------------
// The strip is read-side, not a delete
// ---------------------------------------------------------------------------

it('keeps user_agent in storage while stripping it from responses', function () {
    $body = fileReport(makeUser('developer'));

    expect(app(Report::class)->find($body['id'])->system['browser'])->toHaveKey('user_agent');
});

it('omits a browser section emptied by the user_agent strip', function () {
    $developer = makeUser('developer');
    $agentOnly = fileReport($developer, ['system' => null]);
    $withOs = fileReport($developer, ['system' => null]);

    DB::connection('redline')->table('redline_reports')->where('id', $agentOnly['id'])->update(['system' => json_encode(['browser' => ['user_agent' => 'ua-only']])]);
    DB::connection('redline')->table('redline_reports')->where('id', $withOs['id'])->update(['system' => json_encode(['browser' => ['user_agent' => 'ua-only'], 'os' => ['name' => 'macOS']])]);

    $first = $this->getJson("/redline/api/report/{$agentOnly['id']}?include[]=system", bearerHeaders($developer))
        ->assertOk()
        ->json();
    $second = $this->getJson("/redline/api/report/{$withOs['id']}?include[]=system", bearerHeaders($developer))
        ->assertOk()
        ->json();

    expect($first['system'])->toBeNull()
        ->and($second['system'])->toBe(['os' => ['name' => 'macOS']]);
});

// ---------------------------------------------------------------------------
// Tampered rows: null, never a 500
// ---------------------------------------------------------------------------

it('yields null rather than a 500 for a tampered scalar system row', function () {
    $developer = makeUser('developer');
    $body = fileReport($developer, ['system' => null]);

    DB::connection('redline')->table('redline_reports')->where('id', $body['id'])->update(['system' => json_encode('tampered-scalar')]);

    $read = $this->getJson("/redline/api/report/{$body['id']}?include[]=system", bearerHeaders($developer))
        ->assertOk()
        ->json();
    $patch = $this->patchJson('/redline/api/report/'.$body['id'], ['body' => 'Body text updated.'], bearerHeaders($developer))
        ->assertOk()
        ->json();

    expect($read['system'])->toBeNull()
        ->and($patch['system'])->toBeNull();
});

it('yields null never an empty object for a stored empty array system row', function () {
    $developer = makeUser('developer');
    $body = fileReport($developer, ['system' => null]);

    DB::connection('redline')->table('redline_reports')->where('id', $body['id'])->update(['system' => json_encode([])]);

    $read = $this->getJson("/redline/api/report/{$body['id']}?include[]=system", bearerHeaders($developer))
        ->assertOk()
        ->json();

    expect($read['system'])->toBeNull()
        ->and(json_encode($read))->not->toContain('"system":{}');
});

it('yields null rather than a 500 for a tampered scalar browser section', function () {
    $developer = makeUser('developer');
    $body = fileReport($developer, ['system' => null]);

    DB::connection('redline')->table('redline_reports')->where('id', $body['id'])->update(['system' => json_encode(['browser' => 'tampered-scalar'])]);

    $read = $this->getJson("/redline/api/report/{$body['id']}?include[]=system", bearerHeaders($developer))
        ->assertOk()
        ->json();
    $patch = $this->patchJson('/redline/api/report/'.$body['id'], ['body' => 'Body text updated.'], bearerHeaders($developer))
        ->assertOk()
        ->json();

    expect($read['system'])->toBe(['browser' => 'tampered-scalar'])
        ->and($patch['system'])->toBe(['browser' => 'tampered-scalar']);
});

// ---------------------------------------------------------------------------
// No system data: null, never an empty object
// ---------------------------------------------------------------------------

it('serialises system as null never an empty object for a developer include', function () {
    $body = fileReport(makeUser('developer'), ['system' => null]);

    $read = $this->getJson("/redline/api/report/{$body['id']}?include[]=system", bearerHeaders(makeUser('developer')))
        ->assertOk()
        ->json();

    expect($read['system'])->toBeNull()
        ->and(json_encode($read))->not->toContain('"system":{}');
});

it('carries system as null not an empty object in a developer write response without data', function () {
    $developer = makeUser('developer');
    $body = fileReport($developer, ['system' => null]);

    expect($body)->toHaveKey('system')
        ->and($body['system'])->toBeNull();

    $patch = $this->patchJson('/redline/api/report/'.$body['id'], ['body' => 'Body text updated.'], bearerHeaders($developer))
        ->assertOk()
        ->json();

    expect($patch)->toHaveKey('system')
        ->and($patch['system'])->toBeNull();
});
