<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Video rooms, guest links and calendar invitations for meetings created in the diary. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meetings', function (Blueprint $table): void {
            // The room is separate from the guest link, so the video service never learns the link.
            $table->string('video_room', 80)->nullable();
            $table->string('join_token', 40)->nullable()->unique();
            // One calendar event per series; occurrence_at is the date a row stands for in it.
            $table->string('calendar_uid', 190)->nullable()->index();
            $table->dateTime('occurrence_at')->nullable();
            $table->unsignedInteger('invite_sequence')->default(0);
            $table->json('invited_emails')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('meetings', function (Blueprint $table): void {
            $table->dropUnique(['join_token']);
            $table->dropIndex(['calendar_uid']);
            $table->dropColumn(['video_room', 'join_token', 'calendar_uid', 'occurrence_at', 'invite_sequence', 'invited_emails']);
        });
    }
};
