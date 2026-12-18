<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitrix24's TASK_CONTROL: the creator reviews the task once it is done.
 * Without it Bitrix has no review step, and "complete" closes the task, so
 * we offer "Pending review" only on tasks that have it. Filled by the next
 * sync (a full sync right after deploy).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->boolean('task_control')->default(false)->after('allow_time_tracking');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropColumn('task_control');
        });
    }
};
