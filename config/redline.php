<?php

use Zipavlin\Redline\Enums\Feature;
use Zipavlin\Redline\Providers\Auth\OpenAuthProvider;
use Zipavlin\Redline\Providers\Guard\EnvironmentGuardProvider;

return [
    // URL prefix for the widget API and the dashboard.
    'path' => env('REDLINE_PATH', 'redline'),

    'storage' => [
        // `base` is the root folder; the rest are sub-folders under it.
        'path' => [
            'base' => env('REDLINE_STORAGE_PATH_BASE', 'redline'),
            'screenshots' => env('REDLINE_STORAGE_PATH_SCREENSHOTS', 'screenshots'),
            'videos' => env('REDLINE_STORAGE_PATH_VIDEOS', 'videos'),
            'database' => env('REDLINE_STORAGE_PATH_DATABASE', 'database'),
        ],
    ],

    'guard' => [
        // When Redline is active; the default provider requires APP_ENV=staging.
        'provider' => env('REDLINE_GUARD_PROVIDER', EnvironmentGuardProvider::class),
        // Paths whose widget injection is skipped (comma-separated; exact,
        // subpath, `/*` or glob forms). Scoped to the WIDGET: an excluded path
        // still serves the dashboard and the API - RedlineActive's predicate
        // (shouldServeRoutes) deliberately does not consult this list.
        'exclude' => env('REDLINE_GUARD_EXCLUDE', null),
    ],

    'auth' => [
        // Registration and login policy; the default lets anyone register.
        'provider' => env('REDLINE_AUTH_PROVIDER', OpenAuthProvider::class),

        // JWT lifetime in seconds.
        'token' => env('REDLINE_AUTH_TOKEN', 3600),

        // JWT lifetime in seconds when "Remember me" is chosen.
        'remember_token' => env('REDLINE_AUTH_REMEMBER_TOKEN', 2592000),

        // Security default (false): public registration can NEVER create an admin -
        // seed the first admin via `php artisan redline:user`. Set true only on
        // trusted internal networks to let the first developer/admin bootstrap the
        // admin account automatically.
        'allow_self_admin' => env('REDLINE_AUTH_ALLOW_SELF_ADMIN', false),

        // PINs for PinAuthProvider, one per role.
        'pin' => [
            'reporter' => env('REDLINE_AUTH_PIN_REPORTER', null),
            'developer' => env('REDLINE_AUTH_PIN_DEVELOPER', null),
            'guest' => env('REDLINE_AUTH_PIN_GUEST', null),
        ],

        // Allowed registration domains for DomainAuthProvider.
        'domains' => env('REDLINE_AUTH_DOMAINS', null),

        // The JWT travels only in this HttpOnly cookie (same-origin), never in a JSON body.
        'cookie' => [
            'name' => 'redline_token',
            'secure' => env('REDLINE_COOKIE_SECURE', true),
            'same_site' => env('REDLINE_COOKIE_SAME_SITE', 'lax'),
            'domain' => env('REDLINE_COOKIE_DOMAIN', null),
            'path' => '/',
        ],

        // Double-submit CSRF: a non-HttpOnly cookie set alongside the auth cookie;
        // cookie-authenticated mutations must echo it in this header. Bearer requests skip it.
        'csrf_cookie' => 'redline_csrf',
        'csrf_header' => 'X-Redline-CSRF',

        // Extra origins accepted by the cookie-mutation Origin check (escape hatch
        // for reverse-proxy setups where the request's scheme+host differs from
        // the browser-visible origin). Comma-separated.
        'allowed_origins' => env('REDLINE_ALLOWED_ORIGINS', null),
    ],

    // Extras for the MCP server at {path}/api/mcp when the `mcp` feature is on.
    // Merged UNDER RedlineServer::DEFAULT_TOOLS (defaults first, duplicates collapse):
    // a published config can ADD tools but never blank or replace the code defaults -
    // null, non-array or partial values degrade to "defaults only". Every entry must be
    // an existing Laravel\Mcp\Server\Tool subclass - anything else is a config error.
    'mcp' => [
        'tools' => [],
    ],

    // Stored event window in days; 0 keeps every event (and still stores them).
    'events' => [
        'retention_days' => env('REDLINE_EVENTS_RETENTION_DAYS', 90),
    ],

    // Additive opt-in: a feature is OFF until it is listed here. Comma-separated,
    // lower-case. Valid values: screenshots, videos, comments, mcp, walkthrough,
    // diagnostics, events. An unknown value is a config error (thrown at boot and whenever
    // the list is read) - it is never silently dropped.
    // Example: REDLINE_FEATURES=screenshots,comments
    'features' => array_values(array_filter(
        array_map(
            fn ($f) => mb_strtolower(trim((string) $f)),
            explode(',', (string) env('REDLINE_FEATURES', ''))
        )
    )),
];
