<?php

namespace Zipavlin\Redline\Support;

/**
 * The file-name rule for stored media rows (screenshots and videos): a stored
 * `path` is a bare name written by StorageProvider, never a path and never a
 * NUL byte. Every reader runs this guard, so the traversal rule has one home.
 */
final class MediaFile
{
    public static function plainName(?string $path): ?string
    {
        if ($path === null || $path === '' || $path !== basename($path) || str_contains($path, "\0")) {
            return null;
        }

        return $path;
    }
}
