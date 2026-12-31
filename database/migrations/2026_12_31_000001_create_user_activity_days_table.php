<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per user, per day, per channel (web or app): who used the diary
 * and when, never what they did or wrote. Filled by TrackUsage.
 *
 * Starts with what is already known, so the report is not empty on day one:
 * web sign-ins from login_activities, and app sign-in / last-used dates from
 * the app's access tokens.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_activity_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->string('channel', 10);
            $table->string('platform', 20)->nullable();
            $table->string('app_version', 30)->nullable();
            $table->dateTime('first_seen_at');
            $table->dateTime('last_seen_at');

            $table->unique(['user_id', 'day', 'channel']);
            $table->index(['day', 'channel']);
        });

        if (Schema::hasTable('login_activities')) {
            DB::table('login_activities')
                ->selectRaw('user_id, DATE(logged_in_at) AS day, MIN(logged_in_at) AS first_at, MAX(logged_in_at) AS last_at')
                ->groupByRaw('user_id, DATE(logged_in_at)')
                ->orderBy('user_id')
                ->get()
                ->chunk(500)
                ->each(fn ($rows) => DB::table('user_activity_days')->insertOrIgnore($rows->map(fn ($row) => [
                    'user_id' => $row->user_id,
                    'day' => $row->day,
                    'channel' => 'web',
                    'first_seen_at' => $row->first_at,
                    'last_seen_at' => $row->last_at,
                ])->values()->all()));
        }

        if (Schema::hasTable('personal_access_tokens')) {
            foreach (['created_at', 'last_used_at'] as $column) {
                DB::table('personal_access_tokens')
                    ->join('users', 'users.id', '=', 'personal_access_tokens.tokenable_id')
                    ->where('tokenable_type', 'App\\Models\\User')
                    ->whereIn('personal_access_tokens.name', ['flutter-app', 'flutter-biometric'])
                    ->whereNotNull("personal_access_tokens.{$column}")
                    ->selectRaw("users.id AS user_id, DATE(personal_access_tokens.{$column}) AS day, MIN(personal_access_tokens.{$column}) AS first_at, MAX(personal_access_tokens.{$column}) AS last_at")
                    ->groupByRaw("users.id, DATE(personal_access_tokens.{$column})")
                    ->get()
                    ->chunk(500)
                    ->each(fn ($rows) => DB::table('user_activity_days')->insertOrIgnore($rows->map(fn ($row) => [
                        'user_id' => $row->user_id,
                        'day' => $row->day,
                        'channel' => 'app',
                        'first_seen_at' => $row->first_at,
                        'last_seen_at' => $row->last_at,
                    ])->values()->all()));
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_activity_days');
    }
};
