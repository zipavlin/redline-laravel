<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'redline';

    /**
     * Replaces the flat `browser` column with the v4 `system` map of named sections.
     *
     * down() restores every legacy key verbatim, except a legacy `os` of "", which
     * up() folds away and down() leaves absent rather than fabricating {"name": ""}.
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
