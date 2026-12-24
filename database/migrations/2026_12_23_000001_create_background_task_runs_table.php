<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('background_tasks.table'), function (Blueprint $table): void {
            if (config('background_tasks.id_generator') === null) {
                $table->id();
            } else {
                $table->unsignedBigInteger('id')->primary();
            }

            $table->string('task_key', 120);
            $table->extra()->nullable(false);
            $table->string('scope_type', 24);
            $table->string('scope_id', 100)->default('');
            $table->string('actor_id', 100)->nullable();
            $table->string('trigger', 16);
            $table->string('status', 16);
            $table->string('active_key', 64)->nullable()->unique();
            $table->string('schedule_key', 64)->nullable()->unique();
            $table->unsignedBigInteger('retry_of_id')->nullable();
            $table->text('parameters');
            $table->json('result')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->unsignedBigInteger('progress_current')->default(0);
            $table->unsignedBigInteger('progress_total')->nullable();
            $table->timestamp('heartbeat_at', 6)->nullable();
            $table->timestamp('started_at', 6)->nullable();
            $table->timestamp('cancel_requested_at', 6)->nullable();
            $table->timestamp('finished_at', 6)->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->timestamps(6);
            $table->index(['scope_type', 'scope_id', 'task_key', 'id'], 'background_runs_scope_task_idx');
            $table->index(['status', 'finished_at'], 'background_runs_status_finished_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('background_tasks.table'));
    }
};
