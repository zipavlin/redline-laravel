<?php

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * 0013 is the irreversible-against-real-data migration: it folds every
 * pre-change flat `browser` object into `system.browser` plus `system.os`,
 * then drops `browser`. The booted in-memory database already has every
 * migration applied, so this test builds its own pre-change database (0001-0012
 * run in order against a fresh connection), seeds legacy rows as installed
 * hosts hold them, and proves the round-trip loses nothing, up() and down().
 *
 * `user_agent` moves into `system.browser` verbatim: it stays in storage and is
 * stripped at read, which is what lets down() restore the exact column. A bare
 * legacy `os` string becomes `{ name }` - the v4 shape is { name, version? }
 * and a bare string carries no version.
 */
beforeEach(function () {
    ensureRedlineDirectories();

    // Purge + lazy reconnect gives an empty :memory: database on the same
    // `redline` connection the models and this test both resolve.
    DB::purge('redline');

    $path = dirname(__DIR__, 2).'/database/redline';

    foreach (glob($path.'/0*.php') as $file) {
        if (str_starts_with(basename($file), '0013')) {
            continue;
        }

        $migration = require $file;
        $migration->up();
    }
});

/** Run migration 0013's up() or down() directly, like AuthorExclusionMigrationTest. */
function runSystemMigration(string $direction): void
{
    $migration = require dirname(__DIR__, 2).'/database/redline/0013_add_system_to_redline_reports_table.php';
    $migration->{$direction}();
}

/** Insert a report exactly as a pre-0013 installed host would hold it. */
function seedLegacyReport(?array $browser): string
{
    $id = Str::uuid()->toString();

    DB::connection('redline')->table('redline_reports')->insert([
        'id' => $id,
        'status' => 'new',
        'url' => 'https://staging.example.com/dashboard',
        'location' => '/dashboard',
        'body' => 'Legacy report.',
        'browser' => $browser === null ? null : json_encode($browser),
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ]);

    return $id;
}

/** The raw stored `system` of a seeded row, decoded. */
function legacySystem(string $id): mixed
{
    return json_decode((string) DB::connection('redline')->table('redline_reports')->find($id)->system, true);
}

it('folds a full legacy browser object into system.browser and system.os', function () {
    $legacy = [
        'browser_name' => 'Chrome',
        'browser_version' => '121.0',
        'os' => 'macOS',
        'viewport_width' => 1440,
        'viewport_height' => 900,
        'user_agent' => 'secret-ua',
    ];
    $id = seedLegacyReport($legacy);
    $osOnly = seedLegacyReport(['os' => 'Windows']);

    runSystemMigration('up');

    $system = legacySystem($id);

    // Keys and values verbatim - user_agent stays in storage, stripped at the
    // read boundary (that is the migration's reversibility condition). The
    // legacy os string is re-homed: it becomes the system.os section instead
    // of staying a stray key inside the browser section. A browser with only
    // the os string leaves no browser section at all - never an empty object.
    expect($system['browser'])->toEqual(Arr::except($legacy, 'os'))
        ->and($system['os'])->toEqual(['name' => 'macOS'])
        ->and(legacySystem($osOnly))->toEqual(['os' => ['name' => 'Windows']]);
});

it('stores a null system for a null browser', function () {
    $id = seedLegacyReport(null);

    runSystemMigration('up');

    expect(DB::connection('redline')->table('redline_reports')->find($id)->system)->toBeNull();
});

it('stores a null system for an empty browser object', function () {
    $id = seedLegacyReport([]);

    runSystemMigration('up');

    expect(DB::connection('redline')->table('redline_reports')->find($id)->system)->toBeNull();
});

it('omits the os section when the legacy browser has no os string', function () {
    $withoutOs = seedLegacyReport(['browser_name' => 'Firefox', 'viewport_width' => 800]);
    $emptyOs = seedLegacyReport(['browser_name' => 'Firefox', 'os' => '']);

    runSystemMigration('up');

    expect(legacySystem($withoutOs))->not->toHaveKey('os')
        ->and(legacySystem($emptyOs))->not->toHaveKey('os')
        ->and(legacySystem($emptyOs)['browser'])->toBe(['browser_name' => 'Firefox']);
});

it('survives the drop with every other column intact', function () {
    $id = seedLegacyReport(['browser_name' => 'Chrome', 'os' => 'Windows']);

    runSystemMigration('up');

    $row = (array) DB::connection('redline')->table('redline_reports')->find($id);

    expect($row['status'])->toBe('new')
        ->and($row['url'])->toBe('https://staging.example.com/dashboard')
        ->and($row['body'])->toBe('Legacy report.')
        ->and(Schema::connection('redline')->hasColumn('redline_reports', 'browser'))->toBeFalse();
});

it('down() restores the browser column verbatim and drops system', function () {
    $legacy = [
        'browser_name' => 'Chrome',
        'browser_version' => '121.0',
        'os' => 'macOS',
        'viewport_width' => 1440,
        'viewport_height' => 900,
        'user_agent' => 'secret-ua',
    ];
    $id = seedLegacyReport($legacy);
    $osOnly = seedLegacyReport(['os' => 'Windows']);
    $emptyOs = seedLegacyReport(['os' => '']);

    runSystemMigration('up');
    runSystemMigration('down');

    $row = DB::connection('redline')->table('redline_reports')->find($id);

    // The os-only row proves the fold-back in both directions: up() produced
    // system WITHOUT a browser section, and down() must still rebuild the
    // original browser from the os section alone.
    expect(json_decode((string) $row->browser, true))->toEqual($legacy)
        ->and(json_decode((string) DB::connection('redline')->table('redline_reports')->find($osOnly)->browser, true))
        ->toEqual(['os' => 'Windows'])
        // The empty-os row comes back SQL-NULL, not {"os": ""} - the down()
        // docblock's documented exception (absent data folds to absent and
        // cannot be re-created), not a bug.
        ->and(DB::connection('redline')->table('redline_reports')->find($emptyOs)->browser)->toBeNull()
        ->and(Schema::connection('redline')->hasColumn('redline_reports', 'system'))->toBeFalse();
});

it('reads a migrated legacy row with user_agent stripped and role-gated', function () {
    $id = seedLegacyReport(['browser_name' => 'Chrome', 'user_agent' => 'secret-ua', 'os' => 'macOS']);

    runSystemMigration('up');

    $dev = $this->getJson("/redline/api/report/{$id}?include[]=system", authHeaders('developer'))
        ->assertStatus(200)->json();
    $reporter = $this->getJson("/redline/api/report/{$id}?include[]=system", authHeaders('reporter'))
        ->assertStatus(200)->json();

    expect($dev['system']['browser']['browser_name'])->toBe('Chrome')
        ->and($dev['system']['browser'])->not->toHaveKey('user_agent')
        ->and($reporter)->not->toHaveKey('system');
});

it('down() folds the os back onto a scalar system.browser without fataling', function () {
    runSystemMigration('up');

    // Storable today through storeRules: `system` is an array, its `browser`
    // key is a scalar. One hostile row must not abort the whole rollback.
    $id = Str::uuid()->toString();

    DB::connection('redline')->table('redline_reports')->insert([
        'id' => $id,
        'status' => 'new',
        'url' => 'https://staging.example.com/dashboard',
        'location' => '/dashboard',
        'body' => 'Hostile report.',
        'system' => json_encode(['browser' => 'poison', 'os' => ['name' => 'Windows']]),
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ]);

    runSystemMigration('down');

    $browser = json_decode((string) DB::connection('redline')->table('redline_reports')->find($id)->browser, true);

    expect($browser)->toEqual(['os' => 'Windows'])
        ->and(json_encode($browser))->not->toContain('poison');
});

it('reads poisoned system payloads without fataling', function () {
    // A reporter can store these today: storeRules only checks that `system`
    // is an array. One crafted row must not 500 every developer read - at
    // either level: a scalar inside `system.browser`, or `system` itself.
    $scalarBrowser = Str::uuid()->toString();
    $scalarSystem = Str::uuid()->toString();

    runSystemMigration('up');

    $scalarBrowserRow = ['id' => $scalarBrowser, 'system' => json_encode(['browser' => 'poison'])];
    // Valid, TRUTHY JSON scalars: a corrupt column decodes to null and dies on
    // any guard - these prove the is_array check itself, which the old
    // truthiness check would have passed straight into the ?array TypeError.
    $scalarSystemRow = ['id' => $scalarSystem, 'system' => json_encode('poison')];
    $numericSystemRow = ['id' => $numericSystem = Str::uuid()->toString(), 'system' => json_encode('7')];

    foreach ([$scalarBrowserRow, $scalarSystemRow] as $seed) {
        DB::connection('redline')->table('redline_reports')->insert(array_merge([
            'status' => 'new',
            'url' => 'https://staging.example.com/dashboard',
            'location' => '/dashboard',
            'body' => 'Poison report.',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ], $seed));

        $dev = $this->getJson("/redline/api/report/{$seed['id']}?include[]=system", authHeaders('developer'))
            ->assertStatus(200)->json();
        $reporter = $this->getJson("/redline/api/report/{$seed['id']}?include[]=system", authHeaders('reporter'))
            ->assertStatus(200)->json();

        expect(json_encode($dev))->not->toContain('user_agent')
            ->and($reporter)->not->toHaveKey('system');

        if ($seed === $scalarBrowserRow) {
            // The scalar inside the browser section passes through unstripped -
            // a wrong-typed key is the sanitiser's problem, not a fatal.
            expect($dev['system']['browser'])->toBe('poison');
        } else {
            // A truthy scalar system itself: the include resolves to null,
            // never a TypeError from the ?array return.
            expect($dev['system'] ?? null)->toBeNull();
        }
    }
});
