<?php

namespace Zipavlin\Redline\Commands;

use Illuminate\Console\Command;
use Zipavlin\Redline\Commands\Concerns\WritesEnv;

class EnableCommand extends Command
{
    use WritesEnv;

    public $signature = 'redline:enable
        {feature?* : Feature name(s) to enable - comma-separated, space-separated or repeated}
        {--D|disable=* : Feature name(s) to disable - comma-separated, space-separated or repeated}';

    public $description = 'List or toggle Redline features (every feature is off until enabled)';

    public function handle(): int
    {
        $toEnable = $this->featureNames((array) $this->argument('feature'));
        $toDisable = $this->featureNames((array) $this->option('disable'));

        if ($toEnable === [] && $toDisable === []) {
            $this->reportFeatureState();

            return self::SUCCESS;
        }

        if (! $this->assertFeatureNames([...$toEnable, ...$toDisable])) {
            return self::FAILURE;
        }

        $enabled = $this->enabledFeatures();

        foreach ($toEnable as $name) {
            $enabled[$name] = true;
        }

        foreach ($toDisable as $name) {
            unset($enabled[$name]);
        }

        $this->writeFeatureState($enabled);
        $this->line('');

        return self::SUCCESS;
    }
}
