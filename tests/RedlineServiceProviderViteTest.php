<?php

use Zipavlin\Redline\RedlineServiceProvider;

/**
 * Set (or clear) the dev-server env var the provider reads. Writes to the
 * putenv store and both superglobals so every Env adapter sees the value.
 */
function setRedlineViteUrl(?string $value): void
{
    if ($value === null) {
        putenv('REDLINE_VITE_URL');
        unset($_SERVER['REDLINE_VITE_URL'], $_ENV['REDLINE_VITE_URL']);

        return;
    }

    putenv('REDLINE_VITE_URL='.$value);
    $_SERVER['REDLINE_VITE_URL'] = $value;
    $_ENV['REDLINE_VITE_URL'] = $value;
}

beforeEach(function () {
    $this->originalViteUrl = getenv('REDLINE_VITE_URL') ?: ($_SERVER['REDLINE_VITE_URL'] ?? null);
});

afterEach(function () {
    setRedlineViteUrl($this->originalViteUrl);
});

it('appends the default port when the configured url has no port', function () {
    setRedlineViteUrl('http://127.0.0.1');

    expect(RedlineServiceProvider::getViteUrl())->toBe('http://127.0.0.1:5173');
});

it('keeps an explicit port instead of appending the default one', function () {
    setRedlineViteUrl('http://127.0.0.1:5174');

    expect(RedlineServiceProvider::getViteUrl())->toBe('http://127.0.0.1:5174');
});

it('trims a trailing slash before the port check', function () {
    setRedlineViteUrl('http://127.0.0.1:5174/');

    expect(RedlineServiceProvider::getViteUrl())->toBe('http://127.0.0.1:5174');
});

it('returns null when the env is unset', function () {
    setRedlineViteUrl(null);

    expect(RedlineServiceProvider::getViteUrl())->toBeNull();
});

it('returns null when the env is blank', function () {
    setRedlineViteUrl('');

    expect(RedlineServiceProvider::getViteUrl())->toBeNull();
});
