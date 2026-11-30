<?php

/**
 * redline:enable reads the enabled features from config and writes
 * REDLINE_FEATURES back to the host .env without touching unrelated lines.
 * The fixture .env goes through the envFilePath() seam, so the skeleton's own
 * environment file is never written.
 */
beforeEach(function () {
    $this->envPath = storage_path('app/redline-enable-env-'.uniqid().'.env');
});

afterEach(function () {
    if (file_exists($this->envPath)) {
        @unlink($this->envPath);
    }
});

it('lists every feature with its state when called without arguments', function () {
    config(['redline.features' => ['comments']]);

    $this->artisan('redline:enable')
        ->expectsOutputToContain('screenshots disabled')
        ->expectsOutputToContain('videos      disabled')
        ->expectsOutputToContain('comments    enabled')
        ->expectsOutputToContain('mcp         disabled')
        ->expectsOutputToContain('walkthrough disabled')
        ->expectsOutputToContain('events      disabled')
        ->expectsOutputToContain('REDLINE_FEATURES')
        ->assertExitCode(0);
});

it('enables a comma-separated list and preserves unrelated .env content', function () {
    fakeFeatureCommand(EnvFixtureEnableCommand::class, $this->envPath);
    writeEnvFixture($this->envPath, 'videos');
    config(['redline.features' => ['videos']]);

    $this->artisan('redline:enable', ['feature' => ['screenshots,comments']])
        ->expectsOutputToContain('REDLINE_FEATURES=screenshots,videos,comments')
        ->assertExitCode(0);

    $content = (string) file_get_contents($this->envPath);

    expect($content)->toContain('APP_NAME=Laravel')
        ->and($content)->toContain('APP_DEBUG=true')
        ->and($content)->toContain('REDLINE_FEATURES=screenshots,videos,comments');
});

it('enables space-separated and repeated arguments', function () {
    fakeFeatureCommand(EnvFixtureEnableCommand::class, $this->envPath);
    writeEnvFixture($this->envPath);
    config(['redline.features' => []]);

    $this->artisan('redline:enable', ['feature' => ['videos', 'comments']])
        ->expectsOutputToContain('REDLINE_FEATURES=videos,comments')
        ->assertExitCode(0);
});

it('disables comma-separated features and keeps the rest', function () {
    fakeFeatureCommand(EnvFixtureEnableCommand::class, $this->envPath);
    writeEnvFixture($this->envPath, 'screenshots,videos,comments');
    config(['redline.features' => ['screenshots', 'videos', 'comments']]);

    $this->artisan('redline:enable', ['--disable' => ['videos,comments']])
        ->expectsOutputToContain('REDLINE_FEATURES=screenshots')
        ->assertExitCode(0);
});

it('supports repeated --disable flags and writes an all-off bundle explicitly', function () {
    fakeFeatureCommand(EnvFixtureEnableCommand::class, $this->envPath);
    writeEnvFixture($this->envPath, 'screenshots,comments');
    config(['redline.features' => ['screenshots', 'comments']]);

    $this->artisan('redline:enable', ['--disable' => ['screenshots', 'comments']])
        ->expectsOutputToContain('REDLINE_FEATURES= (no features enabled)')
        ->assertExitCode(0);

    expect(file_get_contents($this->envPath))->toContain('REDLINE_FEATURES=');
});

it('fails with a clear error and writes nothing for an unknown feature name', function () {
    fakeFeatureCommand(EnvFixtureEnableCommand::class, $this->envPath);
    writeEnvFixture($this->envPath, 'videos');
    config(['redline.features' => ['videos']]);
    $before = file_get_contents($this->envPath);

    $this->artisan('redline:enable', ['feature' => ['vidoes']])
        ->expectsOutputToContain('Unknown Redline feature(s): vidoes. Valid features: screenshots, videos, comments, mcp, walkthrough, diagnostics, events.')
        ->assertExitCode(1);

    expect(file_get_contents($this->envPath))->toBe($before);
});

it('rejects the removed files feature and writes nothing', function () {
    fakeFeatureCommand(EnvFixtureEnableCommand::class, $this->envPath);
    writeEnvFixture($this->envPath, 'videos');
    config(['redline.features' => ['videos']]);
    $before = file_get_contents($this->envPath);

    $this->artisan('redline:enable', ['feature' => ['files']])
        ->expectsOutputToContain('the files feature was removed in version 5')
        ->assertExitCode(1);

    expect(file_get_contents($this->envPath))->toBe($before);
});
