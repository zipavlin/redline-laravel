<?php

namespace Zipavlin\Redline\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Zipavlin\Redline\Actions\ReportActions;
use Zipavlin\Redline\Models\Report;

class PurgeCommand extends Command
{
    protected $signature = 'redline:purge
        {report : The report UUID}
        {--F|force : will skip confirmation}';

    protected $description = 'Remove a report and its media for good, keeping its event history';

    public function handle(ReportActions $actions): int
    {
        $id = trim((string) $this->argument('report'));

        if (! Str::isUuid($id)) {
            $this->error('  A report UUID is required.');

            return self::FAILURE;
        }

        $report = Report::withTrashed()->find($id);

        if ($report === null) {
            $this->error("  No report found for {$id}.");

            return self::FAILURE;
        }

        $state = $report->trashed() ? 'archived' : 'live';

        $this->line('');
        $this->line("  Report {$report->id} ({$state}): {$report->title}");
        $this->line('');

        if (! $this->option('force') && ! $this->confirm('Purge this report? It cannot be undone.')) {
            $this->line('  <fg=yellow>→</> Aborted - nothing was changed.');
            $this->line('');

            return self::SUCCESS;
        }

        $actions->purge($report);

        $this->line("  <fg=green>✓</> Purged report {$report->id}.");
        $this->line('');

        return self::SUCCESS;
    }
}
