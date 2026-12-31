<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Google Play tester recruitment and bulk email campaigns (Admin > App Testers, Email Campaigns). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engagement_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('release_status', 20)->default('closed_testing');
            $table->string('test_opt_in_url')->nullable();
            $table->string('public_store_url')->nullable();
            $table->string('support_email')->nullable();
            $table->string('sender_name', 100)->nullable();
            $table->unsignedSmallInteger('emails_per_minute')->default(10);
            $table->unsignedInteger('emails_per_day')->default(200);
            $table->timestamps();
        });

        Schema::create('tester_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('google_email');
            $table->dateTime('confirmed_at');
            $table->dateTime('consent_at');
            $table->string('consent_version', 20);
            $table->string('consent_source', 20);
            $table->dateTime('exported_at')->nullable();
            $table->dateTime('added_to_play_at')->nullable();
            $table->dateTime('self_reported_joined_at')->nullable();
            $table->dateTime('withdrawn_at')->nullable();
            $table->timestamps();
        });

        Schema::create('email_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->string('type', 30);
            $table->string('subject');
            $table->text('body');
            $table->json('recipient_ids')->nullable();
            $table->string('audience_label')->nullable();
            $table->unsignedInteger('max_recipients')->nullable();
            $table->boolean('include_past_recipients')->default(false);
            $table->string('status', 20)->default('draft');
            $table->string('last_error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('test_sent_at')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('scheduled_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'scheduled_at']);
        });

        Schema::create('email_campaign_recipients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('email_campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('status', 20)->default('pending');
            $table->string('reason')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['email_campaign_id', 'user_id']);
            $table->unique(['email_campaign_id', 'email']);
            $table->index(['email_campaign_id', 'status']);
            $table->index('sent_at');
        });

        Schema::create('email_suppressions', function (Blueprint $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->string('reason', 20);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('play_test_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('opted_in_count');
            $table->date('observed_on');
            $table->string('note')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('engagement_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 50);
            $table->json('details')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['engagement_audits', 'play_test_snapshots', 'email_suppressions', 'email_campaign_recipients', 'email_campaigns', 'tester_profiles', 'engagement_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
