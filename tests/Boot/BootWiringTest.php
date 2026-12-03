<?php

use Illuminate\Support\Facades\Route;
use Zipavlin\Redline\RedlineServiceProvider;

/**
 * TestCase::bootRedlineForTests() reproduces the service provider's non-console
 * wiring by hand, so nothing else in the suite exercises the real
 * RedlineServiceProvider::boot() branches. This boots a fresh application with
 * APP_RUNNING_IN_CONSOLE=0 so those branches run for real.
 *
 * Application::runningInConsole() reads the APP_RUNNING_IN_CONSOLE env var, and
 * Illuminate\Support\Env re-reads it live rather than caching it. The var is set
 * on every channel Env can read - putenv, $_ENV and $_SERVER - because Testbench
 * toggles the putenv adapter per app creation/termination, so which adapters a
 * read consults depends on process history; the superglobals are always live.
 */
it('loads the real routes through the service provider when not running in console', function () {
    $previousPutenv = getenv('APP_RUNNING_IN_CONSOLE');
    $previousEnv = $_ENV['APP_RUNNING_IN_CONSOLE'] ?? null;
    $previousServer = $_SERVER['APP_RUNNING_IN_CONSOLE'] ?? null;

    putenv('APP_RUNNING_IN_CONSOLE=false');
    $_ENV['APP_RUNNING_IN_CONSOLE'] = 'false';
    $_SERVER['APP_RUNNING_IN_CONSOLE'] = 'false';

    try {
        $this->refreshApplication();

        expect($this->app->runningInConsole())->toBeFalse()
            ->and(Route::has('redline.auth.login'))->toBeTrue()
            ->and(Route::has('redline.auth.register'))->toBeTrue();

        $this->getJson('/redline/api/bootstrap')->assertStatus(200);
    } finally {
        $previousPutenv === false ? putenv('APP_RUNNING_IN_CONSOLE') : putenv('APP_RUNNING_IN_CONSOLE='.$previousPutenv);

        if ($previousEnv === null) {
            unset($_ENV['APP_RUNNING_IN_CONSOLE']);
        } else {
            $_ENV['APP_RUNNING_IN_CONSOLE'] = $previousEnv;
        }

        if ($previousServer === null) {
            unset($_SERVER['APP_RUNNING_IN_CONSOLE']);
        } else {
            $_SERVER['APP_RUNNING_IN_CONSOLE'] = $previousServer;
        }

        // Restore a normal console application for teardown and later tests.
        $this->refreshApplication();
    }
});

it('fails fast at register when redline.features contains an unknown value', function () {
    config(['redline.features' => ['screenshots', 'tupo']]);

    $provider = new RedlineServiceProvider($this->app);

    expect(fn () => $provider->register())->toThrow(
        InvalidArgumentException::class,
        'Unknown Redline feature(s): tupo. Valid features: screenshots, videos, comments, mcp, walkthrough, diagnostics, events.',
    );
});

it('fails fast at register when the removed files feature is configured', function () {
    config(['redline.features' => ['files']]);

    $provider = new RedlineServiceProvider($this->app);

    expect(fn () => $provider->register())->toThrow(
        InvalidArgumentException::class,
        'Unknown Redline feature(s): files. Valid features: screenshots, videos, comments, mcp, walkthrough, diagnostics, events. '
        .'Recovery: the files feature was removed in version 4 - remove it from REDLINE_FEATURES (or set the list with '
        .'php artisan redline:enable once the application boots)',
    );
});
