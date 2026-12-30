<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The uploaded picture behind every page: one per user, plus the site default. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'site_settings'] as $name) {
            if (! Schema::hasColumn($name, 'background_path')) {
                Schema::table($name, fn (Blueprint $table) => $table->string('background_path')->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (['users', 'site_settings'] as $name) {
            if (Schema::hasColumn($name, 'background_path')) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn('background_path'));
            }
        }
    }
};
