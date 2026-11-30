<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Zipavlin\Redline\Commands\UpdateCommand;
use Zipavlin\Redline\Support\ComposerScripts;
use Zipavlin\Redline\Support\UpdateMarker;

/**
 * redline:update upgrades an installed Redline: it runs only the pending
 * package migrations, re-publishes the assets, and re-publishes config/mail
 * only when asked, without clobbering host edits.
 */
afterEach(function () {
    $assets = public_path('vendor/redline');

    if (is_dir($assets)) {
        app('files')->deleteDirectory($assets);
    }

    if (file_exists(config_path('redline.php'))) {
        app('files')->delete(config_path('redline.php'));
    }

    $mailViews = resource_path('views/vendor/redline');

    if (is_dir($mailViews)) {
        app('files')->deleteDirectory($mailViews);
    }

    cleanComposerJsonFixtures();
    @unlink(UpdateMarker::path());
});

beforeEach(function () {
    // Every update test - even the bare ones - writes the composer hook
    // through a throwaway fixture under --force, so the framework skeleton's
    // own composer.json is never rewritten and tests stay order-independent.
    fakeUpdateCommand(composerJsonFixture('{}'));
});

/**
 * Bind a command instance whose composer.json hook writes go to a temp fixture
 * (testbench's base_path lives inside vendor, so the skeleton's own
 * composer.json must never be written).
 */
function fakeUpdateCommand(string $composerJsonPath): UpdateCommand
{
    $command = new class($composerJsonPath) extends UpdateCommand
    {
        public function __construct(public string $composerJsonPath)
        {
            parent::__construct();
        }

        protected function composerJsonPath(): string
        {
            return $this->composerJsonPath;
        }
    };

    app()->instance(UpdateCommand::class, $command);

    // The Artisan console app is built during app boot with real command
    // instances; rebuild it so the fake above is the one registered by name.
    app(Kernel::class)->setArtisan(null);

    return $command;
}

it('is registered, reports the version and re-publishes assets', function () {
    // The testbench build has no released version, so getVersion() mints a
    // fresh UUID per call and cannot be compared literally; assert the banner
    // shape instead (the line always carries the version).
    $this->artisan('redline:update --force')
        ->expectsOutputToContain('Redline - update to')
        ->expectsOutputToContain('already up to date')
        ->assertExitCode(0);

    expect(public_path('vendor/redline/redline.js'))->toBeFile();
});

it('is also available under the redline:upgrade alias', function () {
    $this->artisan('redline:upgrade --force')
        ->expectsOutputToContain('Redline updated to')
        ->assertExitCode(0);
});

it('detects and runs a migration the redline database has not applied', function () {
    Schema::connection('redline')->drop('redline_members');
    DB::connection('redline')->table('migrations')
        ->where('migration', '0006_create_redline_members_table')
        ->delete();

    $this->artisan('redline:update --force')
        ->expectsOutputToContain('0006_create_redline_members_table')
        ->assertExitCode(0);

    expect(Schema::connection('redline')->hasTable('redline_members'))->toBeTrue();
});

it('creates the events table on an installed database', function () {
    Schema::connection('redline')->drop('redline_events');
    DB::connection('redline')->table('migrations')
        ->where('migration', '0014_create_redline_events_table')
        ->delete();

    $this->artisan('redline:update --force')
        ->expectsOutputToContain('0014_create_redline_events_table')
        ->assertExitCode(0);

    expect(Schema::connection('redline')->hasTable('redline_events'))->toBeTrue();
});

it('mutates nothing in dry-run mode', function () {
    $this->artisan('redline:update --dry-run')
        ->expectsOutputToContain('Dry run')
        ->assertExitCode(0);

    expect(is_dir(public_path('vendor/redline')))->toBeFalse();
});

it('fails the preflight with an install hint when redline is not installed', function () {
    Schema::connection('redline')->drop('redline_reports');

    // One toContain per console line: the harness matches each expectation
    // against a separate doWrite call, and the two substrings share one line.
    $this->artisan('redline:update --force')
        ->expectsOutputToContain('Redline is not installed - run php artisan redline:install to set up Redline.')
        ->expectsOutputToContain('redline_reports table not found')
        ->assertExitCode(1);
});

it('backs up a file-based redline database before migrating', function () {
    $database = sys_get_temp_dir().DIRECTORY_SEPARATOR.'redline-update-'.uniqid().'.db';
    touch($database);

    config(['database.connections.redline.database' => $database]);
    DB::purge('redline');

    Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 2).'/database/redline',
        '--database' => 'redline',
        '--realpath' => true,
        '--force' => true,
    ]);

    $this->artisan('redline:update --force')->assertExitCode(0);

    expect(glob($database.'.*.bak'))->not->toBeEmpty();

    foreach (glob($database.'*') ?: [] as $file) {
        @unlink($file);
    }
});

it('never overwrites a published config under --force', function () {
    $path = config_path('redline.php');
    app('files')->put($path, "<?php\n\n// host-customised\nreturn [];\n");

    $this->artisan('redline:update --force')->assertExitCode(0);

    expect(file_get_contents($path))->toContain('host-customised');
});

it('leaves a published config alone when the re-publish prompt is declined', function () {
    $path = config_path('redline.php');
    app('files')->put($path, "<?php\n\n// host-customised\nreturn [];\n");

    $this->artisan('redline:update')
        ->expectsConfirmation('Re-publish config/redline.php? This overwrites your edits.', 'no')
        ->expectsConfirmation('Set up Redline to update automatically on composer runs? (composer post-autoload-dump hook)', 'no')
        ->assertExitCode(0);

    expect(file_get_contents($path))->toContain('host-customised');
});

it('overwrites a published config when the re-publish prompt is answered yes', function () {
    $path = config_path('redline.php');
    app('files')->put($path, "<?php\n\n// host-customised\nreturn [];\n");

    $this->artisan('redline:update')
        ->expectsConfirmation('Re-publish config/redline.php? This overwrites your edits.', 'yes')
        ->expectsConfirmation('Set up Redline to update automatically on composer runs? (composer post-autoload-dump hook)', 'no')
        ->assertExitCode(0);

    expect(file_get_contents($path))->not->toContain('host-customised');
});

it('never overwrites published mail views under --force', function () {
    $path = resource_path('views/vendor/redline/mail/new-report.blade.php');
    app('files')->ensureDirectoryExists(dirname($path));
    app('files')->put($path, 'host-customised-mail-view');

    $this->artisan('redline:update --force')->assertExitCode(0);

    expect(file_get_contents($path))->toBe('host-customised-mail-view');
});

it('overwrites a published mail view when the re-publish prompt is answered yes', function () {
    $path = resource_path('views/vendor/redline/mail/new-report.blade.php');
    app('files')->ensureDirectoryExists(dirname($path));
    app('files')->put($path, 'host-customised-mail-view');

    $this->artisan('redline:update')
        ->expectsConfirmation('Re-publish mail views? This overwrites your edits.', 'yes')
        ->expectsConfirmation('Set up Redline to update automatically on composer runs? (composer post-autoload-dump hook)', 'no')
        ->assertExitCode(0);

    $source = dirname(__DIR__, 2).'/resources/views/mail/new-report.blade.php';

    expect(file_get_contents($path))->toBe(file_get_contents($source));
});

it('keeps two backups made within the same second from colliding', function () {
    $database = sys_get_temp_dir().DIRECTORY_SEPARATOR.'redline-update-'.uniqid().'.db';
    touch($database);

    config(['database.connections.redline.database' => $database]);
    DB::purge('redline');

    Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 2).'/database/redline',
        '--database' => 'redline',
        '--realpath' => true,
        '--force' => true,
    ]);

    $this->artisan('redline:update --force')->assertExitCode(0);
    $this->artisan('redline:update --force')->assertExitCode(0);

    expect(glob($database.'.*.bak'))->toHaveCount(2);

    foreach (glob($database.'*') ?: [] as $file) {
        @unlink($file);
    }
});

it('migrates the composer hook when the update prompt is answered yes', function () {
    $command = fakeUpdateCommand(composerJsonFixture('{}'));

    $this->artisan('redline:update')
        ->expectsConfirmation('Set up Redline to update automatically on composer runs? (composer post-autoload-dump hook)', 'yes')
        ->expectsOutputToContain('Added the composer post-autoload-dump hook.')
        ->assertExitCode(0);

    $decoded = json_decode((string) file_get_contents($command->composerJsonPath), true);

    expect($decoded['scripts']['post-autoload-dump'])->toBe([ComposerScripts::AUTOLOAD_HOOK]);
});

it('leaves composer.json alone when the update prompt is declined', function () {
    $command = fakeUpdateCommand(composerJsonFixture('{}'));

    $this->artisan('redline:update')
        ->expectsConfirmation('Set up Redline to update automatically on composer runs? (composer post-autoload-dump hook)', 'no')
        ->expectsOutputToContain('re-run `php artisan redline:update` to add it')
        ->assertExitCode(0);

    expect(file_get_contents($command->composerJsonPath))->toBe('{}');
});

it('migrates the composer hook silently under --force', function () {
    $command = fakeUpdateCommand(composerJsonFixture('{}'));

    $this->artisan('redline:update --force')
        ->expectsOutputToContain('Added the composer post-autoload-dump hook.')
        ->assertExitCode(0);

    $decoded = json_decode((string) file_get_contents($command->composerJsonPath), true);

    expect($decoded['scripts']['post-autoload-dump'])->toBe([ComposerScripts::AUTOLOAD_HOOK]);
});

it('reports the composer post-autoload-dump hook as already present without prompting', function () {
    $command = fakeUpdateCommand(composerJsonFixture((string) json_encode([
        'scripts' => ['post-autoload-dump' => [ComposerScripts::AUTOLOAD_HOOK]],
    ], JSON_PRETTY_PRINT)));

    $this->artisan('redline:update')
        ->expectsOutputToContain('Composer post-autoload-dump hook already present.')
        ->doesntExpectOutputToContain('Set up Redline to update automatically on composer runs?')
        ->assertExitCode(0);

    expect(file_get_contents($command->composerJsonPath))->toContain('ComposerHook::ensureCurrent');
});

it('reports the missing composer hook in dry-run mode', function () {
    $this->artisan('redline:update --dry-run')
        ->expectsOutputToContain('The composer post-autoload-dump hook is missing')
        ->assertExitCode(0);
});

it('prints the enabled feature state in dry-run and the post-update summary', function () {
    config(['redline.features' => ['videos', 'comments']]);

    $this->artisan('redline:update --dry-run')
        ->expectsOutputToContain('   - Features: videos, comments enabled; every other feature is off.')
        ->assertExitCode(0);

    $this->artisan('redline:update --force')
        ->expectsOutputToContain('  Features: videos, comments enabled; every other feature is off.')
        ->assertExitCode(0);
});

it('prints an explicit none-enabled feature state in dry-run', function () {
    config(['redline.features' => []]);

    $this->artisan('redline:update --dry-run')
        ->expectsOutputToContain('   - Features: none enabled - set REDLINE_FEATURES or run `php artisan redline:enable`.')
        ->assertExitCode(0);
});
it('stops a host behind HTTP Basic Auth off when mcp is off, points it at docs/12-mcp.md when on', function () {
    // the pointer rides the post-update summary's feature-state area
    config(['redline.features' => ['videos', 'comments', 'mcp']]);

    $this->artisan('redline:update --force')
        ->expectsOutputToContain('docs/12-mcp.md')
        ->assertExitCode(0);

    config(['redline.features' => ['videos', 'comments']]);

    $this->artisan('redline:update --force')
        ->doesntExpectOutputToContain('docs/12-mcp.md')
        ->assertExitCode(0);
});

it('migrates a legacy post-package-update entry for pre-existing hosts', function () {
    $command = fakeUpdateCommand(composerJsonFixture((string) json_encode([
        'name' => 'acme/app',
        'scripts' => [
            'post-package-update' => ['Acme\\Pkg\\Hook::run', ComposerScripts::UPDATE_HOOK],
        ],
    ], JSON_PRETTY_PRINT)));

    $this->artisan('redline:update')
        ->expectsConfirmation('Set up Redline to update automatically on composer runs? (composer post-autoload-dump hook)', 'yes')
        ->expectsOutputToContain('Migrated the composer hook to post-autoload-dump (was post-package-update).')
        ->assertExitCode(0);

    $decoded = json_decode((string) file_get_contents($command->composerJsonPath), true);

    expect($decoded['name'])->toBe('acme/app');
    expect($decoded['scripts']['post-autoload-dump'])->toBe([ComposerScripts::AUTOLOAD_HOOK]);
    expect($decoded['scripts']['post-package-update'])->toBe(['Acme\\Pkg\\Hook::run']);
});

it('writes the version marker, so the composer post-autoload-dump hook stays silent afterwards', function () {
    $marker = UpdateMarker::path();
    @unlink($marker);
    expect($marker)->not->toBeFile();

    $this->artisan('redline:update --force')->assertExitCode(0);

    $decoded = json_decode((string) file_get_contents($marker), true);

    expect($decoded['version'])->toBe(UpdateMarker::currentVersionKey());
    expect($marker)->toBeFile();
});
