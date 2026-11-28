<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'redline';

    /**
     * Replaces the flat `browser` column with the v4 `system` map of named
     * sections. The whole sequence (add, backfill, drop) runs inside the one
     * transaction the migrator wraps around a migration when the grammar
     * supports it (SQLite does), and `redline:update` takes a SQLite file
     * backup before migrating by default - a failure anywhere restores the
     * exact pre-migration state.
     *
     * The backfill preserves every legacy key and value verbatim inside
     * `system.browser` - `user_agent` included, since it is kept in storage
     * and stripped at the read boundary, which is what keeps down() able to
     * restore today's exact column. The legacy bare `os` string moves out of
     * `browser` and becomes a `system.os` section ({ name }), the v4 shape -
     * a bare string carries no version, so version is omitted. Absent data
     * stays absent: a null or empty browser becomes a null system (never {}),
     * a missing or empty browser.os leaves no os section, and a browser with
     * no keys left after the os move leaves no browser section.
     *
     * down() is lossless for everything that existed before up(), with ONE
     * documented exception: a legacy `os` of "" is absent data - up() folds it
     * to no os section and, when it is the only browser key, to a null system,
     * and down() cannot re-create the empty-string key (mapping it to
     * {"name": ""} would fabricate an OS name). A rollback therefore turns a
     * browser of {"os": ""} into a null browser - semantically the same
     * "nothing known" state, but not byte-identical. Everything else folds
     * back into a verbatim browser column. Sections other than browser/os
     * (server, callback - not yet written) cannot be represented in browser;
     * none can exist yet, and any such data written later is not this
     * migration's to preserve.
     */
    public function up(): void
    {
        Schema::connection('redline')->table('redline_reports', function (Blueprint $table): void {
            $table->json('system')->nullable();
        });

        DB::connection('redline')->table('redline_reports')
            ->whereNotNull('browser')
            ->orderBy('id')
            ->select('id', 'browser')
            ->chunkById(100, function ($reports): void {
                foreach ($reports as $report) {
                    $browser = json_decode((string) $report->browser, true);

                    if (! is_array($browser) || $browser === []) {
                        if ($browser === null && $report->browser !== null) {
                            logger()->warning("[redline] 0013: report {$report->id} holds undecodable browser JSON - row skipped, system left null.");
                        }

                        continue; // system stays null (the column default)
                    }

                    $system = [];

                    $rest = $browser;
                    unset($rest['os']);

                    if ($rest !== []) {
                        $system['browser'] = $rest;
                    }

                    $os = $browser['os'] ?? null;

                    if (is_string($os)) {
                        // A legacy bare string carries no version - name only.
                        if ($os !== '') {
                            $system['os'] = ['name' => $os];
                        }
                    } elseif ($os !== null) {
                        // Unknown legacy shape: kept verbatim, nothing lost.
                        $system['os'] = $os;
                    }

                    if ($system !== []) {
                        DB::connection('redline')->table('redline_reports')
                            ->where('id', $report->id)
                            ->update(['system' => json_encode($system)]);
                    }
                }
            });

        Schema::connection('redline')->table('redline_reports', function (Blueprint $table): void {
            $table->dropColumn('browser');
        });
    }

    public function down(): void
    {
        Schema::connection('redline')->table('redline_reports', function (Blueprint $table): void {
            $table->json('browser')->nullable();
        });

        DB::connection('redline')->table('redline_reports')
            ->whereNotNull('system')
            ->orderBy('id')
            ->select('id', 'system')
            ->chunkById(100, function ($reports): void {
                foreach ($reports as $report) {
                    $system = json_decode((string) $report->system, true);

                    if (! is_array($system) || $system === []) {
                        if ($system === null && $report->system !== null) {
                            logger()->warning("[redline] 0013 down: report {$report->id} holds undecodable system JSON - row skipped, browser left null.");
                        }

                        continue; // browser stays null (the column default)
                    }

                    // A scalar `system.browser` is storable today through
                    // storeRules (the array check on `system` passes); folding
                    // the os onto a clean array keeps one hostile row from
                    // aborting the whole rollback with a TypeError.
                    $browser = is_array($system['browser'] ?? null) ? $system['browser'] : [];
                    $os = $system['os'] ?? null;

                    if (is_array($os) && array_keys($os) === ['name'] && is_string($os['name'])) {
                        // Undo the up() mapping: back to the bare legacy string.
                        $browser['os'] = $os['name'];
                    } elseif ($os !== null) {
                        $browser['os'] = $os;
                    }

                    if ($browser !== []) {
                        DB::connection('redline')->table('redline_reports')
                            ->where('id', $report->id)
                            ->update(['browser' => json_encode($browser)]);
                    }
                }
            });

        Schema::connection('redline')->table('redline_reports', function (Blueprint $table): void {
            $table->dropColumn('system');
        });
    }
};
