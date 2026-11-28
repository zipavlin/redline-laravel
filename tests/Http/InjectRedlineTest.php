<?php

use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Zipavlin\Redline\RedlineServiceProvider;

// ---------------------------------------------------------------------------
// InjectRedline middleware tests
//
// Each test gets a fresh Orchestra Testbench app. We register a handful of
// test routes in beforeEach so the middleware (pushed to the `web` group by
// the service provider on boot) is exercised on every request.
// ---------------------------------------------------------------------------

beforeEach(function () {
    // Plain HTML page - the main target for injection.
    $this->app['router']
        ->get('/__test/html', fn () => response(
            '<html><head><title>Test</title></head><body><h1>Hello</h1></body></html>',
            200,
            ['Content-Type' => 'text/html; charset=utf-8'],
        ))
        ->middleware('web');

    // HTML with an upper-case </BODY> to test case-insensitivity.
    $this->app['router']
        ->get('/__test/html-upper', fn () => response(
            '<html><body><h1>Hi</h1></BODY></html>',
            200,
            ['Content-Type' => 'text/html'],
        ))
        ->middleware('web');

    // HTML with no </body> at all.
    $this->app['router']
        ->get('/__test/html-no-body', fn () => response(
            '<html><head><title>Fragment</title></head></html>',
            200,
            ['Content-Type' => 'text/html'],
        ))
        ->middleware('web');

    // JSON API response - must pass through unchanged.
    $this->app['router']
        ->get('/__test/json', fn () => response()->json(['ok' => true]))
        ->middleware('web');

    // Plain text - must pass through unchanged.
    $this->app['router']
        ->get('/__test/text', fn () => response('just text', 200, ['Content-Type' => 'text/plain']))
        ->middleware('web');
});

// ---------------------------------------------------------------------------
// Injection - happy path
// ---------------------------------------------------------------------------

it('injects the <redline-widget> custom element with api/dashboard/csrf attributes and redline assets into an HTML response', function () {
    $content = $this->get('/__test/html')->getContent();

    expect($content)
        ->toContain('redline-widget')
        ->toContain('api=')
        ->toContain('dashboard=')
        ->toContain('csrf="redline_csrf"')
        ->toContain('/vendor/redline/redline.js')
        ->not->toContain('features=')
        ->not->toContain('fields=')
        ->not->toContain('can-register')
        ->not->toContain('guest=')
        ->not->toContain('csrf-cookie=');
});

it('places the injected content immediately before </body>', function () {
    $content = $this->get('/__test/html')->getContent();

    $scriptPos = strpos($content, 'redline-widget');
    $bodyPos = strpos($content, '</body>');

    expect($scriptPos)->not->toBeFalse()
        ->and($bodyPos)->not->toBeFalse()
        ->and($scriptPos)->toBeLessThan($bodyPos);
});

it('preserves all original HTML content before and after the injection point', function () {
    $content = $this->get('/__test/html')->getContent();

    expect($content)
        ->toContain('<h1>Hello</h1>')
        ->toContain('</body>')
        ->toContain('</html>');
});

it('works when </body> is upper-case', function () {
    $content = $this->get('/__test/html-upper')->getContent();

    expect($content)
        ->toContain('redline-widget')
        ->toContain('</BODY>');
});

it('does not inject window.__Redline config (config is now set by consuming app)', function () {
    $content = $this->get('/__test/html')->getContent();

    expect($content)->not->toContain('window.__Redline');
});

// ---------------------------------------------------------------------------
// Pass-through cases - middleware must not touch these
// ---------------------------------------------------------------------------

it('does not inject into a JSON response', function () {
    $content = $this->get('/__test/json')->getContent();

    expect($content)->not->toContain('redline-widget');
});

it('does not inject into a plain-text response', function () {
    $content = $this->get('/__test/text')->getContent();

    expect($content)->not->toContain('redline-widget');
});

it('does not modify an HTML response that has no </body> tag', function () {
    $original = '<html><head><title>Fragment</title></head></html>';
    $content = $this->get('/__test/html-no-body')->getContent();

    expect($content)->toBe($original);
});

// ---------------------------------------------------------------------------
// Frontend script slot + CSP nonce
// ---------------------------------------------------------------------------

/**
 * Point the `redline` namespace at a throwaway copy of the publish stub.
 */
function publishScriptView(): string
{
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'redline-script-'.uniqid();
    mkdir($directory, 0777, true);
    file_put_contents(
        $directory.DIRECTORY_SEPARATOR.'script.blade.php',
        '<script @if ($nonce) nonce="{{ $nonce }}" @endif>window.__host = true;</script>',
    );
    view()->addNamespace('redline', $directory);

    return $directory;
}

it('renders no inline script when the host has not published the script view', function () {
    $content = $this->get('/__test/html')->getContent();

    expect($content)
        ->not->toContain('nonce=')
        ->and(substr_count($content, '<script'))->toBe(1);
});

it('renders the published script view, with the Vite nonce, between the element and the bundle', function () {
    Vite::useCspNonce('slot-nonce');
    $published = publishScriptView();

    try {
        $content = $this->get('/__test/html')->getContent();

        $elementPos = strpos($content, '<redline-widget');
        $slotPos = strpos($content, 'window.__host = true;');
        $bundlePos = strpos($content, '/vendor/redline/redline.js');

        expect($slotPos)->not->toBeFalse()
            ->and($elementPos)->toBeLessThan($slotPos)
            ->and($slotPos)->toBeLessThan($bundlePos)
            ->and(preg_match('/nonce="slot-nonce"[^>]*>\s*window.__host = true;/', $content))->toBe(1);
    } finally {
        app('files')->deleteDirectory($published);
    }
});

it('renders no nonce attribute at all when Vite has no nonce', function () {
    $published = publishScriptView();

    try {
        $content = $this->get('/__test/html')->getContent();

        expect($content)
            ->toContain('window.__host = true;')
            ->not->toContain('nonce=');
    } finally {
        app('files')->deleteDirectory($published);
    }
});

it('puts the Vite nonce on the production bundle tag', function () {
    Vite::useCspNonce('bundle-nonce');

    $content = $this->get('/__test/html')->getContent();

    expect(substr_count($content, 'nonce="bundle-nonce"'))->toBe(1);
});

it('puts the Vite nonce on both dev bundle tags', function () {
    Vite::useCspNonce('dev-nonce');

    $html = view('redline::widget', [
        'version' => 'test',
        'url' => '/redline/api',
        'dashboard' => '/redline',
        'csrfCookie' => 'redline_csrf',
        'vite' => 'http://localhost:5173',
    ])->render();

    expect(substr_count($html, 'nonce="dev-nonce"'))->toBe(2);
});

it('registers the script view under its own publish tag', function () {
    $published = ServiceProvider::pathsToPublish(RedlineServiceProvider::class, 'redline-script');

    expect($published)->toHaveCount(1)
        ->and(realpath(array_key_first($published)))->toBe(realpath(dirname(__DIR__, 2).'/resources/stubs/script.blade.php'))
        ->and(array_values($published)[0])->toBe(resource_path('views/vendor/redline/script.blade.php'));
});

it('config:cache still works and the cached config has no callback key', function () {
    $cachePath = app()->getCachedConfigPath();

    try {
        $this->artisan('config:cache')->assertSuccessful();

        $cached = require $cachePath;

        expect($cached['redline'])->not->toHaveKey('callback');
    } finally {
        @unlink($cachePath);
    }
});
