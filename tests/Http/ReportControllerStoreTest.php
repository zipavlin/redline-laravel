<?php

use Zipavlin\Redline\Models\Report;

beforeEach(function () {
    ensureRedlineDirectories();
});

// ---------------------------------------------------------------------------
// Happy path
// ---------------------------------------------------------------------------

it('returns 201 with the created report on a valid request', function () {
    $this->postJson('/redline/api/report', makeReportData(), authHeaders('reporter'))
        ->assertStatus(201)
        ->assertJsonStructure([
            'id', 'created_at', 'status', 'author_id',
            'url', 'location', 'body', 'pin',
        ]);
});

it('assigns id, created_at, and status=new on creation', function () {
    $body = $this->postJson('/redline/api/report', makeReportData(), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect($body['id'])->toBeString()->not->toBeEmpty()
        ->and($body['created_at'])->toBeString()->not->toBeEmpty()
        ->and($body['status'])->toBe('new');
});

it('stores url and location as flat columns', function () {
    $data = makeReportData();

    $body = $this->postJson('/redline/api/report', $data, authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect($body['url'])->toBe($data['url'])
        ->and($body['location'])->toBe($data['location'])
        ->and($body['body'])->toBe($data['body']);
});

it('stores system data', function () {
    $body = $this->postJson('/redline/api/report', makeReportData(), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system['browser']['name'])->toBe('Chrome');
});

it('never emits system in the created report payload', function () {
    $body = $this->postJson('/redline/api/report', makeReportData(), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect($body)->not->toHaveKey('system');
});

// ---------------------------------------------------------------------------
// Validation
// ---------------------------------------------------------------------------

it('returns 422 when url is missing', function () {
    $data = makeReportData();
    unset($data['url']);

    $this->postJson('/redline/api/report', $data, authHeaders('reporter'))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['url']);
});

it('returns 422 when location is missing', function () {
    $data = makeReportData();
    unset($data['location']);

    $this->postJson('/redline/api/report', $data, authHeaders('reporter'))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['location']);
});

it('returns 422 when body is missing', function () {
    $data = makeReportData();
    unset($data['body']);

    $this->postJson('/redline/api/report', $data, authHeaders('reporter'))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['body']);
});

// ---------------------------------------------------------------------------
// Auth
// ---------------------------------------------------------------------------

it('denies the request with 403 and the error marker when no token is provided', function () {
    $this->postJson('/redline/api/report', makeReportData())
        ->assertStatus(403)
        ->assertJson(['error' => 'unauthenticated']);
});
