<?php

namespace Zipavlin\Redline;

use Symfony\Component\Process\Process;
use Throwable;
use Zipavlin\Redline\Support\UpdateMarker;

/**
 * Composer script listener that keeps an installed Redline current.
 *
 * composer/composer is not a dependency of this package, so events are
 * duck-typed: the class must load where Composer's classes are unavailable.
 */
final class ComposerHook
{
    public const PACKAGE = 'zipavlin/redline';

    public const SKIP_ENV = 'REDLINE_SKIP_UPDATE_HOOK';

    private const TIMEOUT = 300;

    /**
     * Never throws: under Composer 2 a script exiting non-zero fails the whole
     * command, so failures are swallowed into a printed report.
     */
    public static function ensureCurrent(): void
    {
        if (self::skipped()) {
            return;
        }

        try {
            $root = (string) getcwd();

            if (! is_file($root.DIRECTORY_SEPARATOR.'artisan')
                || UpdateMarker::isCurrent($root, UpdateMarker::currentVersionKey())) {
                return;
            }

            self::runUpdate($root);
        } catch (Throwable $e) {
            self::reportFailure($e->getMessage());
        }
    }

    /**
     * Legacy per-package hook. Never throws: composer update already succeeded
     * and a failed migration must not turn it into a failure.
     */
    public static function postPackageUpdate(object $event): void
    {
        if (! self::shouldUpdate($event)) {
            return;
        }

        $root = (string) getcwd();

        if (! is_file($root.DIRECTORY_SEPARATOR.'artisan')) {
            self::write('  • [redline] No artisan file found - skipped the automatic redline:update.');

            return;
        }

        self::runUpdate($root);
    }

    /**
     * @param  object  $event  Composer's post-package-update event (Composer\Installer\PackageEvent).
     */
    public static function shouldUpdate(object $event): bool
    {
        return ! self::skipped() && self::updatedPackageName($event) === self::PACKAGE;
    }

    public static function skipped(): bool
    {
        return filter_var(getenv(self::SKIP_ENV), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The event exposes getOperation(), not the updated package; the operation's
     * getTargetPackage() is the incoming one. Duck-typed throughout.
     *
     * @param  object  $event  Composer's post-package-update event (Composer\Installer\PackageEvent).
     */
    public static function updatedPackageName(object $event): ?string
    {
        if (! method_exists($event, 'getOperation')) {
            return null;
        }

        $operation = $event->getOperation();

        if ($operation === null || ! method_exists($operation, 'getTargetPackage')) {
            return null;
        }

        $package = $operation->getTargetPackage();

        return $package !== null && method_exists($package, 'getName') ? $package->getName() : null;
    }

    /**
     * Spawns `redline:update --force` and streams its output live. Any throwable
     * becomes a printed failure report, never a script exit code.
     */
    private static function runUpdate(string $root): void
    {
        self::write('  [redline] running php artisan redline:update --force...');

        try {
            $process = self::newProcess($root);
            $process->run(fn (string $type, string $data) => self::streamChunk($type, $data));
        } catch (Throwable $e) {
            self::reportFailure($e->getMessage());

            return;
        }

        if ($process->isSuccessful()) {
            self::write('  [redline] redline:update finished successfully.');

            return;
        }

        self::reportFailure(
            'exit '.$process->getExitCode(),
            $process->getOutput().$process->getErrorOutput(),
        );
    }

    private static function reportFailure(string $detail, string $output = ''): void
    {
        self::writeError('[redline] Automatic "php artisan redline:update --force" failed ('.$detail.'). Run it manually.');

        foreach (array_slice(self::outputLines($output), -20) as $line) {
            self::writeError('  '.$line);
        }
    }

    private static function newProcess(string $root): object
    {
        if (self::$processFactory !== null) {
            return (self::$processFactory)($root);
        }

        // Shell out to a fresh PHP process (fresh autoload) rather than booting
        // the host app in-process - migrations must run against the
        // just-updated code. Composer runs scripts from the project root.
        $process = new Process(
            [PHP_BINARY, 'artisan', 'redline:update', '--force', '--no-interaction'],
            $root,
        );
        $process->setTimeout(self::TIMEOUT);

        return $process;
    }

    private static function streamChunk(string $type, string $data): void
    {
        fwrite($type === Process::ERR ? self::$stderr : self::$stdout, $data);
    }

    /**
     * @return array<int, string>
     */
    private static function outputLines(string $output): array
    {
        return array_values(array_filter(explode("\n", str_replace("\r\n", "\n", $output)), fn (string $line) => trim($line) !== ''));
    }

    private static function write(string $line): void
    {
        fwrite(self::$stdout, $line.PHP_EOL);
    }

    private static function writeError(string $line): void
    {
        fwrite(self::$stderr, $line.PHP_EOL);
    }

    /** @internal test seam: swap the spawned Process for a fake in the suite. */
    public static function setProcessFactory(?callable $processFactory): void
    {
        self::$processFactory = $processFactory;
    }

    /**
     * @internal test seam: redirect the hook's output; omitting both arguments
     * restores the streams PHP defined at startup.
     */
    public static function setOutputStreams($stdout = null, $stderr = null): void
    {
        self::$stdout = $stdout ?? STDOUT;
        self::$stderr = $stderr ?? STDERR;
    }

    private static ?\Closure $processFactory = null;

    private static $stdout = STDOUT;

    private static $stderr = STDERR;
}
