<?php

namespace Zipavlin\Redline\Support;

use Zipavlin\Redline\Models\User;

/**
 * The single sanitiser for the report's `system` map and the authority for the
 * contract's limits (contracts/system.md). Content violations are dropped here
 * with one logged warning each and the report still files; a wrong type for
 * `system` itself is a 422 at the request boundary (ReportActions::storeRules).
 */
class SystemData
{
    private const MAX_BYTES = 16384;

    private const MAX_SECTIONS = 32;

    private const MAX_KEYS = 64;

    /** Characters, Unicode code points - not bytes. */
    private const MAX_STRING_LENGTH = 2048;

    /** `system` itself is depth 0; every nested object or array adds one. */
    private const MAX_DEPTH = 5;

    /** Individual drop warnings per sanitise() run before suppression. */
    private const MAX_DROP_WARNINGS = 200;

    /** Budgeted drop warnings left in the current sanitise() run; 0 = suppressed. */
    private static int $dropBudget = 0;

    /** Drops suppressed after the budget ran out - one aggregate line names them. */
    private static int $dropSuppressed = 0;

    private const NAME_PATTERN = '/^[a-z][a-z0-9_]*$/';

    /**
     * The pattern alone does not catch `constructor` and `prototype`, so both
     * checks run.
     */
    private const RESERVED_NAMES = ['__proto__', 'constructor', 'prototype'];

    /**
     * The contract-specified section shapes. `browser.user_agent` is stored but
     * emitted to no role; the read projection strips it.
     */
    private const SHAPES = [
        'browser' => [
            'name' => 'string',
            'version' => 'string',
            'viewport_width' => 'number',
            'viewport_height' => 'number',
            'device_pixel_ratio' => 'number',
            'user_agent' => 'string',
        ],
        'os' => [
            'name' => 'string',
            'version' => 'string',
        ],
    ];

    /**
     * The single read projection: developer viewers only, with
     * `browser.user_agent` stripped for every role because migrated legacy rows
     * carry it too. Null - never an empty object - when there is nothing to
     * show, including a tampered row.
     *
     * @return array<string, mixed>|null
     */
    public static function forViewer(?User $viewer, mixed $stored): ?array
    {
        if (! self::canView($viewer) || ! is_array($stored)) {
            return null;
        }

        $system = $stored;

        // A scalar `system.browser` is storable today the same way (shape
        // rules are the sanitiser's): a scalar offset cannot be unset, and
        // one poisoned row must not 500 every developer read.
        if (is_array($system['browser'] ?? null)) {
            unset($system['browser']['user_agent']);

            // A browser section holding only the user_agent empties out here;
            // omit it, like the write path omits a section emptied of keys -
            // never an empty object on the wire.
            if ($system['browser'] === []) {
                unset($system['browser']);
            }
        }

        return $system === [] ? null : $system;
    }

    /**
     * Whether this viewer may be shown system data; delegates to Abilities so
     * the role fact has one owner.
     */
    public static function canView(?User $viewer): bool
    {
        return Abilities::canViewSystem($viewer);
    }

    /**
     * Sanitise a received `system` value into what may be stored; absent or
     * empty input is no system data.
     *
     * @return array<string, mixed>|null
     */
    public static function sanitise(mixed $system): ?array
    {
        // Reset here, not per-warn: the statics are per-process, so a stale
        // budget or suppressed state must not leak into the next call,
        // including on a reused Octane worker. sanitise() never recurses.
        self::$dropBudget = self::MAX_DROP_WARNINGS;
        self::$dropSuppressed = 0;

        if ($system === null || $system === []) {
            return null;
        }

        if (! is_array($system)) {
            return null; // unreachable via create(): the request boundary 422s a wrong type
        }

        $clean = self::withinSize(self::sections($system));

        if (self::$dropSuppressed > 0) {
            self::log('suppressed '.self::$dropSuppressed.' further drop warning(s): the per-run drop budget is exhausted');
        }

        return $clean;
    }

    /**
     * A top-level section emptied of keys is omitted, never stored empty.
     *
     * @param  array<string, mixed>  $system
     * @return array<string, mixed>
     */
    private static function sections(array $system): array
    {
        if (count($system) > self::MAX_SECTIONS) {
            $over = count($system) - self::MAX_SECTIONS;
            $system = array_slice($system, 0, self::MAX_SECTIONS, true);
            self::warnLimit("dropped {$over} section(s): system holds more than ".self::MAX_SECTIONS.' sections');
        }

        $result = [];

        foreach ($system as $name => $value) {
            if (! self::isValidName((string) $name)) {
                self::warn("dropped section '{$name}': name is not a valid section name");

                continue;
            }

            $section = isset(self::SHAPES[$name])
                ? self::shaped($value, (string) $name)
                : self::value($value, 1, (string) $name);

            if ($section !== null && $section !== []) {
                $result[$name] = $section;
            }
        }

        return $result;
    }

    /**
     * A contract-specified section: object only, known keys, declared types.
     * Absent keys are not a violation.
     *
     * @return array<string, mixed>|null
     */
    private static function shaped(mixed $value, string $name): mixed
    {
        if ($value === null || $value === []) {
            return null; // absent data - the section is omitted, never stored empty
        }

        if (! is_array($value) || array_is_list($value)) {
            self::warn("dropped section '{$name}': a specified section must be an object");

            return null;
        }

        // The 64-key rule covers every object other than system itself, so a
        // shaped section is capped like a free-form one - BEFORE iterating,
        // with one aggregate warning, so a hostile payload cannot drive one
        // log line per key.
        if (count($value) > self::MAX_KEYS) {
            $over = count($value) - self::MAX_KEYS;
            $value = array_slice($value, 0, self::MAX_KEYS, true);
            self::warnLimit("dropped {$over} key(s) of '{$name}': over ".self::MAX_KEYS.' keys');
        }

        $result = [];

        foreach ($value as $key => $item) {
            $type = self::SHAPES[$name][$key] ?? null;

            if ($type === null) {
                self::warn("dropped '{$name}.{$key}': not part of the '{$name}' shape");

                continue;
            }

            if (! self::hasType($item, $type)) {
                self::warn("dropped '{$name}.{$key}': expected {$type}");

                continue;
            }

            if (is_string($item) && mb_strlen($item) > self::MAX_STRING_LENGTH) {
                self::warn("dropped '{$name}.{$key}': string exceeds ".self::MAX_STRING_LENGTH.' characters');

                continue;
            }

            $result[$key] = $item;
        }

        return $result === [] ? null : $result;
    }

    /**
     * One nested value; null always means dropped, never a stored value.
     */
    private static function value(mixed $value, int $depth, string $path): mixed
    {
        if (is_array($value)) {
            if ($depth > self::MAX_DEPTH) {
                self::warn("dropped '{$path}': exceeds the maximum depth of ".self::MAX_DEPTH);

                return null;
            }

            return array_is_list($value)
                ? self::nestedList($value, $depth, $path)
                : self::nestedObject($value, $depth, $path);
        }

        if (is_string($value) && mb_strlen($value) > self::MAX_STRING_LENGTH) {
            self::warn("dropped '{$path}': string exceeds ".self::MAX_STRING_LENGTH.' characters');

            return null;
        }

        if (is_scalar($value) && (! is_float($value) || is_finite($value))) {
            return $value; // number or boolean scalar - free-form accepts any JSON scalar
        }

        // A float PHP cannot encode (INF/NAN from a JSON body like 1e999)
        // would make json_encode fail downstream and mangle the column -
        // dropped with a warning like any other content violation.
        self::warn("dropped '{$path}': value is not a finite JSON scalar");

        return null;
    }

    /**
     * A free-form nested object: names checked, 64-key limit, values recursed.
     * Nested empties are kept.
     *
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>
     */
    private static function nestedObject(array $object, int $depth, string $path): array
    {
        if (count($object) > self::MAX_KEYS) {
            $over = count($object) - self::MAX_KEYS;
            $object = array_slice($object, 0, self::MAX_KEYS, true);
            // warn, not warnLimit: over-cap nested objects are bounded only by
            // payload size, so this obeys the drop budget. A flood can suppress
            // it, but the object is capped to 64 keys either way - only the
            // log line is lost.
            self::warn("dropped {$over} key(s) of '{$path}': over ".self::MAX_KEYS.' keys');
        }

        $result = [];

        foreach ($object as $key => $item) {
            if (! self::isValidName((string) $key)) {
                self::warn("dropped '{$path}.{$key}': name is not a valid key name");

                continue;
            }

            if ($item === null) {
                $result[$key] = null; // JSON null is an accepted scalar

                continue;
            }

            $clean = self::value($item, $depth + 1, $path.'.'.$key);

            if ($clean !== null) {
                $result[$key] = $clean;
            }
        }

        return $result;
    }

    /**
     * A free-form nested array: no name checks and no key cap - the contract
     * caps objects only. The byte and per-string caps bound its cost.
     *
     * @return array<int|string, mixed>
     */
    private static function nestedList(array $list, int $depth, string $path): array
    {
        $result = [];

        foreach ($list as $key => $item) {
            if ($item === null) {
                $result[$key] = null;

                continue;
            }

            $clean = self::value($item, $depth + 1, $path.'.'.$key);

            if ($clean !== null) {
                $result[$key] = $clean;
            }
        }

        return $result;
    }

    private static function isValidName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1
            && ! in_array($name, self::RESERVED_NAMES, true);
    }

    private static function hasType(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'number' => is_int($value) || (is_float($value) && is_finite($value)),
        };
    }

    /**
     * The serialized-size limit, checked last: sections are dropped in wire
     * order until the payload fits.
     *
     * @param  array<string, mixed>  $sections
     * @return array<string, mixed>|null
     */
    private static function withinSize(array $sections): ?array
    {
        while ($sections !== []) {
            $encoded = json_encode($sections);

            // json_encode returns false for a value PHP cannot encode; a
            // silent 0 from strlen(false) would make the byte cap vacuous.
            if ($encoded !== false && strlen($encoded) <= self::MAX_BYTES) {
                break;
            }

            $name = (string) array_key_last($sections);
            unset($sections[$name]);
            self::warnLimit("dropped section '{$name}': serialized system exceeds ".self::MAX_BYTES.' bytes');
        }

        return $sections === [] ? null : $sections;
    }

    /** Bounded by the per-run budget so a flood cannot log one line per element. */
    private static function warn(string $message): void
    {
        if (self::$dropBudget === 0) {
            self::$dropSuppressed++;

            return;
        }

        self::$dropBudget--;

        self::log($message);
    }

    /**
     * An over-limit announcement, bounded by construction, so it bypasses the
     * drop budget: a flood in one section cannot hide a top-level problem in
     * another.
     */
    private static function warnLimit(string $message): void
    {
        self::log($message);
    }

    /**
     * The single warning sink. Names are arbitrary (they failed the pattern),
     * so control characters become a placeholder and the line is capped.
     */
    private static function log(string $message): void
    {
        $message = (string) preg_replace('/[\x00-\x1f\x7f]/', "\u{FFFD}", $message);

        SafeLog::warning(mb_substr('redline: system data '.$message, 0, 512));
    }
}
