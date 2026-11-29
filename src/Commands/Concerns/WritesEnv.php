<?php

namespace Zipavlin\Redline\Commands\Concerns;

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
            $content = preg_replace("/^$escaped=.*/m", $newLine, $content);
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
}
