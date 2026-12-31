<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lets testers get access by joining a Google Group instead of an uploaded email list. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engagement_settings', function (Blueprint $table): void {
            $table->string('tester_access', 20)->default('email_list')->after('release_status');
            $table->string('google_group_url')->nullable()->after('tester_access');
        });
    }

    public function down(): void
    {
        Schema::table('engagement_settings', function (Blueprint $table): void {
            $table->dropColumn(['tester_access', 'google_group_url']);
        });
    }
};
