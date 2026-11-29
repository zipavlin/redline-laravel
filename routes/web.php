<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Zipavlin\Redline\Http\Middleware\RedlineActive;
use Zipavlin\Redline\Providers\Guard\GuardProvider;
use Zipavlin\Redline\Providers\Storage\StorageProvider;
use Zipavlin\Redline\RedlineServiceProvider;

Route::prefix(config('redline.path', 'redline'))
    ->name('redline.')
    // Intentional layering, not duplication: RedlineActive:403 is the guard's
    // per-request half (kept alive under a route cache), while the shell
    // closure's shouldShowDashboard() below adds the dashboard-specific
    // predicate (isActive() && isDashboard()). The 403 status preserves the
    // shell's documented per-request denial.
    ->middleware([EncryptCookies::class, StartSession::class, SubstituteBindings::class, RedlineActive::class.':403'])
    ->group(function () {
        View::share('vite', RedlineServiceProvider::getViteUrl('dashboard'));
        View::share('version', RedlineServiceProvider::getVersion());

        // Dashboard SPA shell; the `any` pattern below excludes the /api subtree.
        Route::get('{any?}', function (Request $request) {
            // Re-check per request: a session-based guard is inactive at boot (no
            // session yet), so the shell must refuse when the host user is logged out.
            // For boot-time guards this is behavior-neutral.
            if (! app(GuardProvider::class)->shouldShowDashboard($request)) {
                abort(403);
            }

            $storage = app(StorageProvider::class);

            // Capabilities come from /api/bootstrap at mount; the shell passes only
            // the URLs and the CSRF cookie name the embed contract needs synchronously.
            return view('redline::dashboard', [
                'url' => $storage->apiUrl(),
                'base' => parse_url($storage->dashboardUrl(), PHP_URL_PATH) ?: '/',
                'csrfCookie' => config('redline.auth.csrf_cookie', 'redline_csrf'),
            ]);
        })->where('any', '^(?!api(/|$)).*$')->name('dashboard');
    });
