<?php

use Illuminate\Console\Command;
use Zipavlin\Redline\Commands\Concerns\WritesEnv;

afterEach(function () {
    foreach (glob(storage_path('app/env-*.fixture')) ?: [] as $file) {
        @unlink($file);
    }
});

it('writes a value containing a dollar sign or backslash literally', function () {
    $path = storage_path('app/env-'.uniqid().'.fixture');
    file_put_contents($path, "REDLINE_AUTH_PIN_GUEST=old\n");

    $writer = new class($path) extends Command
    {
        use WritesEnv;

        public function __construct(public string $envPath)
        {
            parent::__construct();
        }

        protected function envFilePath(): string
        {
            return $this->envPath;
        }

        public function put(string $key, string $value): void
        {
            $this->writeEnvValue($key, $value);
        }
    };

    $writer->put('REDLINE_AUTH_PIN_GUEST', 'pin$1\x');

    expect(file_get_contents($path))->toBe('REDLINE_AUTH_PIN_GUEST=pin$1\x'."\n");
});
