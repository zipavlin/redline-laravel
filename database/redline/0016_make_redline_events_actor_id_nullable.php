<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'redline';

    public function up(): void
    {
        // A purge runs from the CLI with no Redline user behind it.
        Schema::connection('redline')->table('redline_events', function (Blueprint $table): void {
            $table->uuid('actor_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::connection('redline')->table('redline_events', function (Blueprint $table): void {
            $table->uuid('actor_id')->nullable(false)->change();
        });
    }
};
