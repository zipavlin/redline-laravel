<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'redline';

    public function up(): void
    {
        Schema::connection('redline')->create('redline_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->foreignUuid('report_id')->nullable()->constrained('redline_reports')->nullOnDelete();
            $table->string('subject_type');
            $table->uuid('subject_id');
            $table->uuid('actor_id');
            $table->json('context')->nullable();
            $table->json('report_snapshot')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['report_id', 'created_at']);
            $table->index(['type', 'created_at']);
            $table->index(['actor_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::connection('redline')->dropIfExists('redline_events');
    }
};
