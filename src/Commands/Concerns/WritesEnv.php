<?php

namespace Zipavlin\Redline\Commands\Concerns;

use Zipavlin\Redline\Enums\Feature;

trait WritesEnv
{
    /**
     * Writes the key in the .env file, updating an existing line or appending a
     * new one.
     *
     * @param  string  $value  Special characters are properly escaped.
     */
    protected function writeEnvValue(string $key, string $value): void
    {
        $envPath = $this->envFilePath();

        if (! file_exists($envPath)) {
            $this->warn("  No .env file found at: $envPath - skipping.");

            return;
        }

        $formatted = preg_match('/[\s#]/', $value)
            ? '"'.str_replace('"', '\\"', $value).'"'
            : $value;

        $content = file_get_contents($envPath);
        $escaped = preg_quote($key, '/');
        $newLine = "$key=$formatted";

        if (preg_match("/^$escaped=/m", $content)) {
            $content = preg_replace_callback("/^$escaped=.*/m", fn () => $newLine, $content);
        } else {
            $content = rtrim($content)."\n$newLine\n";
        }

        file_put_contents($envPath, $content);
    }

    /**
     * Path to the host .env file. A seam for tests, so command tests redirect
     * writes to a fixture instead of testbench's own environment file.
     */
    protected function envFilePath(): string
    {
        return base_path('.env');
    }

    /**
     * Splits comma-separated, space-separated and repeated input into trimmed
     * unique names: ["a,b"], ["a", "b"] and ["a,b", "b"] all yield [a, b].
     *
     * @param  array<int, string>  $values
     * @return array<int, string>
     */
    protected function featureNames(array $values): array
    {
        return array_values(array_unique(array_filter(
            array_map(
                static fn (string $name): string => strtolower(trim($name)),
                explode(',', implode(',', $values)),
            ),
            fn (string $name) => $name !== '',
        )));
    }

    /**
     * A typo must never leave a half-applied REDLINE_FEATURES behind: the write
     * happens only after every name is known.
     *
     * @param  array<int, string>  $names
     * @return bool false when a name is unknown and already reported
     */
    protected function assertFeatureNames(array $names): bool
    {
        try {
            Feature::assertKnown($names);
        } catch (\InvalidArgumentException $e) {
            $this->error('  '.$e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * @return array<string, true> enabled features keyed by name
     */
    protected function enabledFeatures(): array
    {
        return array_fill_keys(
            array_map(fn (Feature $feature) => $feature->value, Feature::enabled()),
            true,
        );
    }

    /**
     * Writes REDLINE_FEATURES in enum order; an empty value keeps the key
     * present so the all-off state is explicit.
     *
     * @param  array<string, true>  $enabled
     */
    protected function writeFeatureState(array $enabled): void
    {
        $features = implode(',', array_map(
            fn (Feature $feature) => $feature->value,
            array_values(array_filter(
                Feature::cases(),
                fn (Feature $feature) => isset($enabled[$feature->value]),
            )),
        ));

        $this->writeEnvValue('REDLINE_FEATURES', $features);
        $this->line($features === ''
            ? '  <fg=green>✓</> REDLINE_FEATURES= (no features enabled)'
            : "  <fg=green>✓</> REDLINE_FEATURES=$features");
        $this->line('  If the config is cached, restart the app or run `php artisan config:clear` to apply.');
    }

    protected function reportFeatureState(): void
    {
        $enabled = $this->enabledFeatures();

        $this->line('  Redline features - driven by REDLINE_FEATURES; every feature is off until it is listed:');
        foreach (Feature::cases() as $feature) {
            $state = isset($enabled[$feature->value]) ? '<fg=green>enabled</>' : 'disabled';
            $this->line('  '.str_pad($feature->value, 12).$state);
        }
        $this->line('');
        $this->line('  Toggle with `php artisan redline:enable <names>` / `redline:disable <names>`.');
        $this->line('');
    }
}
