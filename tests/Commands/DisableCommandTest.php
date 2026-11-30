<?php

/**
 * redline:disable reads the enabled features from config and writes
 * REDLINE_FEATURES back to the host .env without touching unrelated lines.
 * The fixture .env goes through the envFilePath() seam, so the skeleton's own
 * environment file is never written.
 */
beforeEach(function () {
    $this->envPath = storage_path('app/redline-disable-env-'.uniqid().'.env');
});

afterEach(function () {
    if (file_exists($this->envPath)) {
        @unlink($this->envPath);
    }
});

it('lists every feature with its state when called without arguments', function () {
    config(['redline.features' => ['comments']]);

    $this->artisan('redline:disable')
        ->expectsOutputToContain('screenshots disabled')
        ->expectsOutputToContain('videos      disabled')
        ->expectsOutputToContain('comments    enabled')
        ->expectsOutputToContain('mcp         disabled')
        ->expectsOutputToContain('walkthrough disabled')
        ->expectsOutputToContain('events      disabled')
        ->expectsOutputToContain('REDLINE_FEATURES')
        ->assertExitCode(0);
});

it('disables a comma-separated list and keeps the rest', function () {
    fakeFeatureCommand(EnvFixtureDisableCommand::class, $this->envPath);
    writeEnvFixture($this->envPath, 'screenshots,videos,comments');
    config(['redline.features' => ['screenshots', 'videos', 'comments']]);

    $this->artisan('redline:disable', ['feature' => ['videos,comments']])
        ->expectsOutputToContain('REDLINE_FEATURES=screenshots')
        ->expectsOutputToContain('config:clear')
        ->assertExitCode(0);

    $content = (string) file_get_contents($this->envPath);

    expect($content)->toContain('APP_NAME=Laravel')
        ->and($content)->toContain('APP_DEBUG=true')
        ->and($content)->toContain('REDLINE_FEATURES=screenshots');
});

it('disables space-separated and repeated arguments', function () {
    fakeFeatureCommand(EnvFixtureDisableCommand::class, $this->envPath);
    writeEnvFixture($this->envPath, 'videos,comments,mcp');
    config(['redline.features' => ['videos', 'comments', 'mcp']]);

    $this->artisan('redline:disable', ['feature' => ['videos', 'comments']])
        ->expectsOutputToContain('REDLINE_FEATURES=mcp')
        ->assertExitCode(0);
});

it('disables the last feature by emptying the variable rather than leaving a comma', function () {
    fakeFeatureCommand(EnvFixtureDisableCommand::class, $this->envPath);
    writeEnvFixture($this->envPath, 'screenshots,mcp');
    config(['redline.features' => ['screenshots', 'mcp']]);

    $this->artisan('redline:disable', ['feature' => ['screenshots,mcp']])
        ->expectsOutputToContain('REDLINE_FEATURES= (no features enabled)')
        ->assertExitCode(0);

    $content = (string) file_get_contents($this->envPath);

    expect($content)->toContain("REDLINE_FEATURES=\n")
        ->and($content)->not->toContain('REDLINE_FEATURES=,');
});

it('fails with a clear error and writes nothing for an unknown feature name', function () {
    fakeFeatureCommand(EnvFixtureDisableCommand::class, $this->envPath);
    writeEnvFixture($this->envPath, 'videos');
    config(['redline.features' => ['videos']]);
    $before = file_get_contents($this->envPath);

    $this->artisan('redline:disable', ['feature' => ['vidoes']])
        ->expectsOutputToContain('Unknown Redline feature(s): vidoes. Valid features: screenshots, videos, comments, mcp, walkthrough, diagnostics, events.')
        ->assertExitCode(1);

    expect(file_get_contents($this->envPath))->toBe($before);
});
