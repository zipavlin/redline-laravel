<?php

namespace Zipavlin\Redline\Support;

/**
 * The Redline composer script entries in the host app's composer.json, shared
 * by redline:install, redline:update and redline:remove so all three agree on
 * one entry shape. Every write is merge-safe: key order is preserved, Composer's
 * plain-string script form normalizes to a list, and nothing Redline did not
 * write is touched. Matching is case-insensitive, so a hand-edited entry with
 * different casing is still recognized and removable.
 */
final class ComposerScripts
{
    /**
     * The legacy per-package entry, kept for hosts that still carry it; it keeps
     * working through ComposerHook::postPackageUpdate.
     */
    public const UPDATE_HOOK = 'Zipavlin\Redline\ComposerHook::postPackageUpdate';

    /**
     * The per-run entry written by migrateHooks(): echoes once per composer run
     * instead of once per updated package.
     */
    public const AUTOLOAD_HOOK = 'Zipavlin\Redline\ComposerHook::ensureCurrent';

    private const UPDATE_EVENT = 'post-package-update';

    private const AUTOLOAD_EVENT = 'post-autoload-dump';

    public function __construct(private string $path) {}

    public function hasUpdateHook(): bool
    {
        return $this->hasHook($this->read(), self::UPDATE_EVENT, self::UPDATE_HOOK);
    }

    public function hasAutoloadHook(): bool
    {
        return $this->hasHook($this->read(), self::AUTOLOAD_EVENT, self::AUTOLOAD_HOOK);
    }

    /**
     * Move the Redline hook from the legacy `post-package-update` event to the
     * per-run `post-autoload-dump` event: drop any Redline legacy entry (foreign
     * listeners stay) and append the autoload entry when absent, one write even
     * when both sides change. False when nothing changed, the file is missing or
     * the JSON is invalid.
     */
    public function migrateHooks(): bool
    {
        $json = $this->read();

        if ($json === null) {
            return false;
        }

        $before = is_array($json['scripts'] ?? null) ? $json['scripts'] : [];

        $scripts = $this->withoutHook($before, self::UPDATE_EVENT, self::UPDATE_HOOK);
        $scripts = $this->withHook($scripts, self::AUTOLOAD_EVENT, self::AUTOLOAD_HOOK);

        if ($scripts === $before) {
            return false;
        }

        if ($scripts === []) {
            unset($json['scripts']);
        } else {
            $json['scripts'] = $scripts;
        }

        return $this->write($json);
    }

    /**
     * Drop the Redline `post-package-update` entry, leaving any other listener
     * of that event intact.
     */
    public function removeUpdateHook(): bool
    {
        return $this->removeHook(self::UPDATE_EVENT, self::UPDATE_HOOK);
    }

    public function removeAutoloadHook(): bool
    {
        return $this->removeHook(self::AUTOLOAD_EVENT, self::AUTOLOAD_HOOK);
    }

    private function removeHook(string $event, string $hook): bool
    {
        $json = $this->read();

        if ($json === null || ! is_array($json['scripts'] ?? null)) {
            return false;
        }

        $scripts = $this->withoutHook($json['scripts'], $event, $hook);

        if ($scripts === $json['scripts']) {
            return false;
        }

        if ($scripts === []) {
            unset($json['scripts']);
        } else {
            $json['scripts'] = $scripts;
        }

        return $this->write($json);
    }

    private function hasHook(?array $json, string $event, string $hook): bool
    {
        if ($json === null || ! is_array($json['scripts'] ?? null)) {
            return false;
        }

        return $this->contains($this->entriesFor($json['scripts'], $event), $hook);
    }

    /**
     * Listeners left after removing Redline's $hook; the event key is dropped
     * when nothing remains - the shape Composer writes for an absent script.
     *
     * @param  array<string, mixed>  $scripts
     * @return array<string, mixed>
     */
    private function withoutHook(array $scripts, string $event, string $hook): array
    {
        $entries = $this->entriesFor($scripts, $event);

        $remaining = array_values(array_filter($entries, fn ($entry) => ! $this->matches($entry, $hook)));

        if ($remaining === $entries) {
            return $scripts;
        }

        if ($remaining === []) {
            unset($scripts[$event]);
        } else {
            $scripts[$event] = $remaining;
        }

        return $scripts;
    }

    /**
     * Append $hook when absent; the plain-string script form normalizes to a list.
     *
     * @param  array<string, mixed>  $scripts
     * @return array<string, mixed>
     */
    private function withHook(array $scripts, string $event, string $hook): array
    {
        if ($this->contains($this->entriesFor($scripts, $event), $hook)) {
            return $scripts;
        }

        $scripts[$event] = array_merge($this->entriesFor($scripts, $event), [$hook]);

        return $scripts;
    }

    /**
     * The event's listener value as a list; entries come back verbatim so a
     * removal can never drop a listener Redline did not write.
     *
     * @param  array<string, mixed>  $scripts
     * @return array<int, mixed>
     */
    private function entriesFor(array $scripts, string $event): array
    {
        $value = $scripts[$event] ?? null;

        if (is_string($value) && $value !== '') {
            return [$value];
        }

        return is_array($value) ? array_values($value) : [];
    }

    /**
     * Case-insensitive: composer.json may spell the FQCN with different casing.
     */
    private function matches(mixed $entry, string $hook): bool
    {
        return is_string($entry) && strtolower($entry) === strtolower($hook);
    }

    /**
     * @param  array<int, mixed>  $entries
     */
    private function contains(array $entries, string $hook): bool
    {
        foreach ($entries as $entry) {
            if ($this->matches($entry, $hook)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null null when the file is missing or not a JSON object
     */
    private function read(): ?array
    {
        if (! is_file($this->path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($this->path), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function write(array $json): bool
    {
        $encoded = json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $encoded !== false
            && file_put_contents($this->path, $encoded."\n") !== false;
    }
}
