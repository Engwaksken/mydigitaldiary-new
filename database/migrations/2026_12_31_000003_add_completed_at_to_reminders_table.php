<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When a one-off reminder was marked done, as opposed to only having rung. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('reminders', 'completed_at')) {
            Schema::table('reminders', fn (Blueprint $table) => $table->timestamp('completed_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('reminders', 'completed_at')) {
            Schema::table('reminders', fn (Blueprint $table) => $table->dropColumn('completed_at'));
        }
    }
};
