<?php

namespace Zipavlin\Redline\Support;

use Zipavlin\Redline\Models\User;

/**
 * THE sanitiser for the report's `system` map - the single authority for the
 * contract's limits (contracts/system.md): size, depth, counts, key pattern,
 * reserved names and per-key types on the specified sections.
 *
 * Content violations are dropped here with one logged warning each and the
 * report still files. A wrong *type* for `system` itself (a string, number,
 * boolean or non-empty array) is a 422 and belongs to the request boundary
 * (ReportActions::storeRules), never to this class.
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

    /**
     * Individual drop warnings one sanitise() run logs before suppression:
     * low enough to bound a flood, high enough that a realistic payload keeps
     * full detail (the caps bound per-object drops at 64 and sections at 32).
     */
    private const MAX_DROP_WARNINGS = 200;

    /** Budgeted drop warnings left in the current sanitise() run; 0 = suppressed. */
    private static int $dropBudget = 0;

    /** Drops suppressed after the budget ran out - one aggregate line names them. */
    private static int $dropSuppressed = 0;

    private const NAME_PATTERN = '/^[a-z][a-z0-9_]*$/';

    /**
     * The pattern alone is not sufficient (`constructor` and `prototype`
     * match it; only `__proto__` is caught by its leading underscore), so
     * both checks run.
     */
    private const RESERVED_NAMES = ['__proto__', 'constructor', 'prototype'];

    /**
     * The contract-specified section shapes. `browser.user_agent` is stored
     * but emitted to no role: the read projection's user_agent strip covers
     * migrated legacy `browser` data AND these new writes, which is why that
     * strip must never be relaxed.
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
     * The single read projection: system data is visible to a developer
     * viewer only, with `browser.user_agent` stripped for every role -
     * developers included, and the strip must never be relaxed because it
     * covers migrated legacy `browser` data as well as new writes. The value
     * is null - never an empty object - when there is nothing to show; a
     * tampered row (a scalar column or a scalar `browser`) is null, not an
     * error.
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
     * Whether this viewer may be shown system data at all - delegates to the
     * seam's system predicate so the role fact has one owner. Consulted by both
     * forViewer() (the value) and response builders (the key's presence).
     */
    public static function canView(?User $viewer): bool
    {
        return Abilities::canViewSystem($viewer);
    }

    /**
     * Sanitise a received `system` value into what may be stored, or null
     * when nothing survives. Absent or empty input is simply no system data.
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
     * The top level: section names, the 32-section limit, and the rule that a
     * section emptied of keys is omitted rather than stored empty.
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
     * A contract-specified section: the value must be an object, every
     * present key must be part of the shape and of the declared type, and a
     * wrong-typed or out-of-shape key is dropped. Absent keys are NOT a
     * violation - the contract defines drops for wrong type, out-of-shape
     * keys and limits, never for absence.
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
     * One nested value. `$depth` is the depth a container at this position
     * has; a container deeper than MAX_DEPTH is dropped. Returns null only
     * for a drop - callers check for a null scalar before recursing.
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
     * A free-form nested object: key names are checked like section names,
     * the 64-key limit applies, and every value recurses one level deeper.
     * Nested empties are kept - only a top-level section emptied of keys is
     * omitted.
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
     * A free-form nested array: no name checks (indices are not names), and
     * no key cap - the contract caps objects only ("every object other than
     * system itself holds at most 64 keys"; "arrays and objects counting
     * alike" governs depth). The byte cap and the per-string cap bound an
     * array's cost.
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
     * The serialized size is the last limit, checked on the final value: when
     * the whole payload is over it, sections are dropped in wire order until
     * it fits. What survives is the sanitiser's choice (system.md) - no test
     * pins the trim order.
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

    /**
     * A per-element drop warning: bounded by the per-run budget, so a flood
     * payload cannot drive one log line per dropped key or element.
     */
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
     * An over-limit announcement bounded by construction: the sections
     * over-limit aggregate (once per run), the shaped() over-cap aggregate
     * (at most two - only `browser` and `os` are shaped sections), and
     * withinSize()'s per-section drops (at most 32). Each carries the
     * payload's structural diagnosis, so it bypasses the drop budget - a
     * flood in one section can never hide a top-level problem in another.
     */
    private static function warnLimit(string $message): void
    {
        self::log($message);
    }

    /**
     * The single warning sink. Interpolated names are arbitrary (they failed
     * the name pattern), so control characters (C0 and DEL - a newline forges
     * a log line, an escape attacks the terminal) become a placeholder and
     * the line is capped.
     */
    private static function log(string $message): void
    {
        $message = (string) preg_replace('/[\x00-\x1f\x7f]/', "\u{FFFD}", $message);

        SafeLog::warning(mb_substr('redline: system data '.$message, 0, 512));
    }
}
