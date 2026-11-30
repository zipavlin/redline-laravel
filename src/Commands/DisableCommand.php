<?php

namespace Zipavlin\Redline\Commands;

use Illuminate\Console\Command;
use Zipavlin\Redline\Commands\Concerns\WritesEnv;

class DisableCommand extends Command
{
    use WritesEnv;

    public $signature = 'redline:disable
        {feature?* : Feature name(s) to disable - comma-separated, space-separated or repeated}';

    public $description = 'Turn Redline features off - the inverse of redline:enable';

    public function handle(): int
    {
        $toDisable = $this->featureNames((array) $this->argument('feature'));

        if ($toDisable === []) {
            $this->reportFeatureState();

            return self::SUCCESS;
        }

        if (! $this->assertFeatureNames($toDisable)) {
            return self::FAILURE;
        }

        $enabled = $this->enabledFeatures();

        foreach ($toDisable as $name) {
            unset($enabled[$name]);
        }

        $this->writeFeatureState($enabled);
        $this->line('');

        return self::SUCCESS;
    }
}
