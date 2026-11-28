<?php

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Zipavlin\Redline\Models\Report;

beforeEach(function () {
    ensureRedlineDirectories();
});

/**
 * A raw-JSON create request: the JSON string is POSTed verbatim, so the
 * payload can carry a literal `1e999` (PHP decodes it to INF) the way a
 * hostile client would send it.
 */
function postSystemJson(string $json): TestResponse
{
    $user = makeUser('reporter');

    return test()->call('POST', '/redline/api/report', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.makeAuthToken($user),
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_LENGTH' => strlen($json),
    ], $json);
}

// ---------------------------------------------------------------------------
// Ownership: a received `server` section is removed
// ---------------------------------------------------------------------------

it('removes a forged server section before the backend stores its own', function () {
    Log::shouldReceive('warning')->once()->withArgs(
        fn (string $message) => str_contains($message, "'server'"),
    );

    $system = makeReportData()['system'];
    $system['server'] = ['route_name' => 'checkout.index'];

    $body = $this->postJson('/redline/api/report', makeReportData(['system' => $system]), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    $stored = app(Report::class)->find($body['id'])->system;

    expect($stored)->not->toHaveKey('server')
        ->and($stored['browser']['name'])->toBe('Chrome')
        ->and($stored['os']['name'])->toBe('macOS');
});

// ---------------------------------------------------------------------------
// Type is a 422 at the request boundary
// ---------------------------------------------------------------------------

it('rejects a system value of the wrong type with 422', function (mixed $system) {
    $this->postJson('/redline/api/report', makeReportData(['system' => $system]), authHeaders('reporter'))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['system']);
})->with([
    'a string' => 'Chrome 121, macOS 14',
    'a number' => 42,
    'a boolean' => true,
]);

it('rejects a non-empty JSON array system with 422', function () {
    $data = makeReportData();
    $data['system'] = [['a' => 1]];

    $this->postJson('/redline/api/report', $data, authHeaders('reporter'))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['system']);
});

// ---------------------------------------------------------------------------
// Empty and null mean no system data
// ---------------------------------------------------------------------------

it('accepts an explicit null system and stores null', function () {
    $body = $this->postJson('/redline/api/report', makeReportData(['system' => null]), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system)->toBeNull();
});

it('accepts system as an empty object and stores null, never an empty object', function () {
    $body = $this->postJson('/redline/api/report', makeReportData(['system' => []]), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system)->toBeNull();
});

it('accepts system as an empty array and stores null, never an empty object', function () {
    $data = makeReportData();
    $data['system'] = [];

    $body = $this->postJson('/redline/api/report', $data, authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system)->toBeNull();
});

// ---------------------------------------------------------------------------
// Content violations: drop, warn, still file
// ---------------------------------------------------------------------------

it('files a report whose system is over the limits and stores only what satisfies them', function () {
    Log::shouldReceive('warning')->atLeast()->once();

    $system = array_fill_keys(
        array_map(fn (int $i) => "section_$i", range(1, 40)),
        ['blob' => str_repeat('a', 900)],
    );

    $body = $this->postJson('/redline/api/report', makeReportData(['system' => $system]), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    $stored = app(Report::class)->find($body['id'])->system;

    expect($stored)->not->toBeNull()
        ->and(count($stored))->toBeLessThanOrEqual(32)
        ->and(strlen(json_encode($stored)))->toBeLessThanOrEqual(16384);
});

it('stores a valid 10 KB payload intact', function () {
    $system = [
        'browser' => [
            'name' => 'Chrome',
            'version' => '121.0',
            'viewport_width' => 1440,
            'viewport_height' => 900,
            'device_pixel_ratio' => 2,
            'user_agent' => str_repeat('u', 400),
        ],
        'os' => ['name' => 'macOS', 'version' => '14.2'],
        'page' => [
            'title' => str_repeat('t', 2000),
            'selectors' => array_fill_keys(
                array_map(fn (int $i) => "selector_$i", range(1, 60)),
                ['css' => str_repeat('s', 120)],
            ),
        ],
    ];

    $body = $this->postJson('/redline/api/report', makeReportData(['system' => $system]), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system)->toBe($system);
});

it('drops shape violations through HTTP and still files the report', function () {
    Log::shouldReceive('warning')->atLeast()->times(2);

    $system = [
        'browser' => [
            'name' => 'Chrome',
            'version' => '121.0',
            'viewport_width' => '1440',
            'platform' => 'MacIntel',
            'viewport_height' => 900,
        ],
        'os' => ['name' => 'macOS', 'version' => 14],
    ];

    $body = $this->postJson('/redline/api/report', makeReportData(['system' => $system]), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    $stored = app(Report::class)->find($body['id'])->system;

    expect($stored['browser'])->toBe(['name' => 'Chrome', 'version' => '121.0', 'viewport_height' => 900])
        ->and($stored['os'])->toBe(['name' => 'macOS']);
});

// ---------------------------------------------------------------------------
// Non-finite numbers survive JSON decoding as INF
// ---------------------------------------------------------------------------

it('files a report whose browser carries a non-finite number and stores the rest', function () {
    Log::shouldReceive('warning')->atLeast()->once();

    $json = '{"url":"https://staging.example.com/dashboard","location":"/dashboard",'
        .'"body":"Something is broken here.","system":'
        .'{"browser":{"name":"Chrome","version":"121.0","viewport_width":1e999,"viewport_height":900},'
        .'"os":{"name":"macOS"}}}';

    $body = postSystemJson($json)->assertStatus(201)->json();

    $stored = app(Report::class)->find($body['id'])->system;

    expect($stored['browser'])->toBe(['name' => 'Chrome', 'version' => '121.0', 'viewport_height' => 900])
        ->and($stored['os'])->toBe(['name' => 'macOS']);
});

it('files a report whose free-form section carries a non-finite number and stores the rest', function () {
    Log::shouldReceive('warning')->atLeast()->once();

    $json = '{"url":"https://staging.example.com/dashboard","location":"/dashboard",'
        .'"body":"Something is broken here.","system":'
        .'{"extra":{"wide":1e999,"fine":1}}}';

    $body = postSystemJson($json)->assertStatus(201)->json();

    expect(app(Report::class)->find($body['id'])->system)->toBe(['extra' => ['fine' => 1]]);
});

// ---------------------------------------------------------------------------
// The backend's own `server` section, resolved from the report's url
// ---------------------------------------------------------------------------

/**
 * Host-app routes the server-section resolution matches against. The fallback
 * is opt-in because a fallback matches every path: leaving it unregistered
 * lets the unroutable test exercise the NotFoundHttpException miss itself
 * rather than the isFallback guard.
 */
function registerServerSectionRoutes(bool $withFallback = false): void
{
    Route::get('/checkout', 'CheckoutController@index')->name('checkout.index');
    Route::get('/orders/{order}', 'OrderController@show')->name('orders.show');
    Route::get('/optional/{order?}', 'OptionalController@show')->name('optional.show');
    Route::get('/closure-page', fn () => 'page');
    Route::get('/unnamed-checkout', 'OtherController@index');
    Route::post('/submit', 'SubmitController@store');

    if ($withFallback) {
        Route::fallback('FallbackController@handle');
    }
}

it('stores the route name and controller action of a routable url', function () {
    registerServerSectionRoutes();

    $body = $this->postJson('/redline/api/report', makeReportData(['url' => 'http://localhost/checkout']), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system['server'])
        ->toBe(['route_name' => 'checkout.index', 'route_parameters' => 'none', 'controller' => 'CheckoutController@index']);
});

it('stores the matched route parameters as a name to value map', function () {
    registerServerSectionRoutes();

    $body = $this->postJson('/redline/api/report', makeReportData(['url' => 'http://localhost/orders/A-1']), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system['server'])
        ->toBe(['route_name' => 'orders.show', 'route_parameters' => ['order' => 'A-1'], 'controller' => 'OrderController@show']);
});

it('stores no parameter map when an optional segment matched nothing', function () {
    registerServerSectionRoutes();

    $body = $this->postJson('/redline/api/report', makeReportData(['url' => 'http://localhost/optional']), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system['server'])
        ->toBe(['route_name' => 'optional.show', 'route_parameters' => 'none', 'controller' => 'OptionalController@show']);
});

it('omits the server section when the url matches no route', function () {
    registerServerSectionRoutes();

    $body = $this->postJson('/redline/api/report', makeReportData(['url' => 'http://localhost/nowhere']), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system)->not->toHaveKey('server')
        ->and(app(Report::class)->find($body['id'])->system['os']['name'])->toBe('macOS');
});

it('omits the server section when the url matches a fallback route', function () {
    registerServerSectionRoutes(withFallback: true);

    $body = $this->postJson('/redline/api/report', makeReportData(['url' => 'http://localhost/fall-through']), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system)->not->toHaveKey('server');
});

it('omits the server section when the matched action is a closure', function () {
    registerServerSectionRoutes();

    $body = $this->postJson('/redline/api/report', makeReportData(['url' => 'http://localhost/closure-page']), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system)->not->toHaveKey('server');
});

it('omits the server section when the url is on a foreign host', function () {
    registerServerSectionRoutes();

    $body = $this->postJson('/redline/api/report', makeReportData(['url' => 'https://other.example.com/checkout']), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system)->not->toHaveKey('server');
});

it('omits the server section when the configured app url names no host', function () {
    registerServerSectionRoutes();

    foreach (['', 'not a url'] as $appUrl) {
        config(['app.url' => $appUrl]);

        $body = $this->postJson('/redline/api/report', makeReportData(['url' => 'http://localhost/checkout']), authHeaders('reporter'))
            ->assertStatus(201)
            ->json();

        expect(app(Report::class)->find($body['id'])->system)->not->toHaveKey('server');
    }
});

it('omits the server section when the path matches but the method does not', function () {
    registerServerSectionRoutes();

    $body = $this->postJson('/redline/api/report', makeReportData(['url' => 'http://localhost/submit']), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system)->not->toHaveKey('server');
});

it('stores only the controller for an unnamed route, never a null route key', function () {
    registerServerSectionRoutes();

    $body = $this->postJson('/redline/api/report', makeReportData(['url' => 'http://localhost/unnamed-checkout']), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system['server'])
        ->toBe(['route_parameters' => 'none', 'controller' => 'OtherController@index']);
});

it('replaces a forged server section with the backend-derived one instead of merging', function () {
    Log::shouldReceive('warning')->once()->withArgs(
        fn (string $message) => str_contains($message, "'server'"),
    );

    registerServerSectionRoutes();

    $system = makeReportData()['system'];
    $system['server'] = ['route_name' => 'forged.route', 'controller' => 'ForgedController@act'];

    $body = $this->postJson('/redline/api/report', makeReportData(['url' => 'http://localhost/checkout', 'system' => $system]), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system['server'])
        ->toBe(['route_name' => 'checkout.index', 'route_parameters' => 'none', 'controller' => 'CheckoutController@index']);
});

it('stores a non-null system when the server section is its only data', function () {
    registerServerSectionRoutes();

    $body = $this->postJson('/redline/api/report', makeReportData(['url' => 'http://localhost/checkout', 'system' => []]), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system)
        ->toBe(['server' => ['route_name' => 'checkout.index', 'route_parameters' => 'none', 'controller' => 'CheckoutController@index']]);
});

it('files a report with no system key and stores only the derived server section', function () {
    registerServerSectionRoutes();

    $payload = makeReportData(['url' => 'http://localhost/checkout']);
    unset($payload['system']);

    $body = $this->postJson('/redline/api/report', $payload, authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system)
        ->toBe(['server' => ['route_name' => 'checkout.index', 'route_parameters' => 'none', 'controller' => 'CheckoutController@index']]);
});

it('files a report whose url Request::create rejects, omitting the server section', function () {
    registerServerSectionRoutes();

    Log::shouldReceive('warning')->once()->withArgs(
        fn (string $message) => str_starts_with($message, 'redline: system data')
            && ! str_contains($message, 'localhost'),
    );

    $body = $this->postJson('/redline/api/report', makeReportData(['url' => 'http://localhost/checkout\\?q=1']), authHeaders('reporter'))
        ->assertStatus(201)
        ->json();

    expect(app(Report::class)->find($body['id'])->system)->not->toHaveKey('server');
});
