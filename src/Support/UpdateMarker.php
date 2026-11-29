<?php

namespace Zipavlin\Redline\Support;

use Composer\InstalledVersions;

/**
 * The version-drift marker behind the composer `post-autoload-dump` hook:
 * install/update record the installed version, the hook compares it without
 * booting the host app. The key is Composer's pretty version, never
 * RedlineServiceProvider::getVersion(), which mints a fresh UUID on dev
 * installs and would make the marker drift on every call.
 */
final class UpdateMarker
{
    private const FILE = 'update-marker.json';

    private const PACKAGE = 'zipavlin/redline';

    /**
     * The drift key when Composer has no version for the package: a
     * deterministic sentinel - see the class note on why getVersion() cannot
     * serve here.
     */
    private const UNREGISTERED = 'unknown';

    public static function path(): string
    {
        return storage_path(implode(DIRECTORY_SEPARATOR, [
            'app',
            (string) config('redline.storage.path.base', 'redline'),
            (string) config('redline.storage.path.database', 'database'),
            self::FILE,
        ]));
    }

    /**
     * The marker's path under a host project root, for the composer hook, which
     * runs without a booted application and so cannot use storage_path()/config().
     * A host that moved Redline's storage re-runs the update on every composer run.
     */
    public static function pathWithin(string $root): string
    {
        return $root.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'app'
            .DIRECTORY_SEPARATOR.'redline'.DIRECTORY_SEPARATOR.self::FILE;
    }

    public static function currentVersionKey(): string
    {
        if (! class_exists(InstalledVersions::class)) {
            return self::UNREGISTERED;
        }

        $version = InstalledVersions::getPrettyVersion(self::PACKAGE);

        if (! is_string($version) || $version === '') {
            return self::UNREGISTERED;
        }

        return $version;
    }

    public static function isCurrent(string $root, string $key): bool
    {
        return self::versionAt(self::pathWithin($root)) === $key;
    }

    /**
     * Best-effort: false when the marker could not be written.
     */
    public static function mark(string $key, ?string $path = null): bool
    {
        $path ??= self::path();

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        $encoded = json_encode(['version' => $key], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $encoded !== false
            && file_put_contents($path, $encoded."\n") !== false;
    }

    private static function versionAt(string $path): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) && is_string($decoded['version'] ?? null) && $decoded['version'] !== ''
            ? $decoded['version']
            : null;
    }
}
