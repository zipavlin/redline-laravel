<?php

use Illuminate\Support\Str;
use Zipavlin\Redline\Models\Report;

function purgeCommandReport(): Report
{
    return app(Report::class)->create([
        'url' => 'https://example.com/purge',
        'location' => '/purge',
        'body' => 'Purge me.',
        'status' => 'new',
    ]);
}

it('purges the report with --force', function () {
    $report = purgeCommandReport();

    $this->artisan('redline:purge', ['report' => $report->id, '--force' => true])
        ->expectsOutputToContain('Purged report')
        ->assertExitCode(0);

    expect(Report::withTrashed()->find($report->id))->toBeNull();
});

it('asks for confirmation and purges on yes', function () {
    $report = purgeCommandReport();

    $this->artisan('redline:purge', ['report' => $report->id])
        ->expectsConfirmation('Purge this report? It cannot be undone.', 'yes')
        ->assertExitCode(0);

    expect(Report::withTrashed()->find($report->id))->toBeNull();
});

it('writes nothing when the confirmation is declined', function () {
    $report = purgeCommandReport();

    $this->artisan('redline:purge', ['report' => $report->id])
        ->expectsConfirmation('Purge this report? It cannot be undone.', 'no')
        ->expectsOutputToContain('Aborted')
        ->assertExitCode(0);

    expect(Report::withTrashed()->find($report->id))->not->toBeNull();
});

it('refuses an unknown report id', function () {
    $this->artisan('redline:purge', ['report' => Str::uuid(), '--force' => true])
        ->expectsOutputToContain('No report found')
        ->assertExitCode(1);
});

it('refuses a value that is not a report id', function () {
    $this->artisan('redline:purge', ['report' => 'not-a-report', '--force' => true])
        ->expectsOutputToContain('A report UUID is required.')
        ->assertExitCode(1);
});
