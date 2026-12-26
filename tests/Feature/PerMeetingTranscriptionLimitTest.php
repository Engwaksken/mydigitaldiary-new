<?php

namespace Tests\Feature;

use App\Exceptions\FreeTranscriptionLimitException;
use App\Models\Meeting;
use App\Models\MeetingRecording;
use App\Models\SiteSetting;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\MeetingAudioSlicer;
use App\Services\MeetingTranscriptionLimitService;
use App\Services\TranscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PerMeetingTranscriptionLimitTest extends TestCase
{
    use RefreshDatabase;

    private function service(): MeetingTranscriptionLimitService
    {
        return app(MeetingTranscriptionLimitService::class);
    }

    private function freeUser(array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'role' => 'user', 'subscription_status' => 'expired', 'trial_ends_at' => now()->subDay(),
        ]);
    }

    private function recording(User $user, int $seconds, ?Meeting $meeting = null): MeetingRecording
    {
        return MeetingRecording::query()->create([
            'meeting_id' => ($meeting ?? Meeting::factory()->create(['user_id' => $user->id]))->id,
            'recorded_by_user_id' => $user->id, 'status' => 'completed',
            'duration_seconds' => $seconds, 'audio_path' => 'meeting-recordings/m.mp3',
        ]);
    }

    public function test_subscribers_get_the_full_meeting_whatever_the_old_plan_limit(): void
    {
        $plan = SubscriptionPlan::query()->create([
            'key' => 'starter', 'name' => 'Starter', 'category' => 'individual', 'individual_tier' => 'starter',
            'duration_months' => 1, 'discount_percent' => 0, 'flat_price' => 10,
            'max_transcription_minutes_per_meeting' => 5, 'transcription_capacity_mb' => 30,
            'color' => '#475569', 'is_enabled' => true,
        ]);
        $user = User::factory()->create([
            'role' => 'user', 'subscription_status' => 'active', 'subscription_plan_id' => $plan->id,
            'subscription_expires_at' => now()->addMonth(), 'extra_recording_quota_minutes' => 10,
        ]);

        $usage = $this->service()->reserve($user, 4 * 3600);

        $this->assertSame(4 * 3600, (int) $usage->duration_seconds);
        $this->assertSame(10, $user->fresh()->extra_recording_quota_minutes);
    }

    public function test_free_users_get_the_first_thirty_minutes_of_each_meeting(): void
    {
        $user = $this->freeUser();
        $recording = $this->recording($user, 5400);
        $allowed = fn (int $duration, int $start = 0, ?MeetingRecording $of = null) => $this->service()
            ->allowedSeconds($user, $duration, ($of ?? $recording)->id, $start);

        $this->assertSame(1200, $allowed(1200));
        $this->assertSame(1800, $allowed(5400));
        $this->assertSame(1815, $allowed(1815), 'A few seconds of timer drift are not cut off.');
        $this->assertSame(0, $allowed(1800, 1800), 'A second part is beyond the free minutes.');
        $this->assertSame(600, $allowed(1800, 1200));
        $this->assertSame(30, $allowed(30, 1795));

        // Stopping and starting again does not begin a new allowance; another meeting does.
        $this->assertSame(0, $allowed(600, 0, $this->recording($user, 600, $recording->meeting)));
        $this->assertSame(600, $allowed(600, 0, $this->recording($user, 600)));

        // Retrying is not charged against the allowance.
        $this->service()->complete($this->service()->reserve($user, 5400, $recording->id));
        $this->assertSame(1800, $allowed(5400));

        $this->expectException(FreeTranscriptionLimitException::class);
        $this->service()->reserve($user, 1800, $recording->id, 1800);
    }

    public function test_free_plan_transcribes_five_meetings_a_month(): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(10));
        $user = $this->freeUser(['trial_ends_at' => now()->subHour()]);
        $limits = $this->service();

        // Transcribed during the trial an hour ago: not counted.
        $this->travel(-2)->hours();
        $limits->reserve($user, 600, $this->recording($user, 600)->id);
        $this->travel(2)->hours();

        $used = collect(range(1, 5))->map(function () use ($user, $limits) {
            $recording = $this->recording($user, 600);
            $limits->complete($limits->reserve($user, 600, $recording->id));

            return $recording;
        });
        $sixth = $this->recording($user, 600);

        $this->assertTrue($limits->needsSubscription($user, $sixth));
        $this->assertSame(600, $limits->allowedSeconds($user, 600, $used[0]->id), 'A retry stays free.');
        try {
            $limits->reserve($user, 600, $sixth->id);
            $this->fail('A sixth meeting must not be transcribed for free.');
        } catch (FreeTranscriptionLimitException $e) {
            $this->assertSame(MeetingTranscriptionLimitService::MONTHLY_LIMIT_MESSAGE, $e->getMessage());
        }

        $sixth->update(['transcription_status' => 'failed', 'transcription_error' => $e->getMessage()]);
        $this->assertTrue($sixth->isTranscriptLimited());
        $url = "/api/meetings/{$sixth->meeting_id}/recordings";
        $this->actingAs($user, 'sanctum')->getJson($url)
            ->assertJsonPath('data.0.needs_subscription', true)
            ->assertJsonPath('data.0.transcription_error', MeetingTranscriptionLimitService::MONTHLY_LIMIT_MESSAGE);

        // Deleting a transcribed recording does not free up a meeting.
        $used[1]->delete();
        $this->assertSame(0, $limits->allowedSeconds($user, 600, $sixth->id));

        // It can be transcribed next month, or right away with a subscription.
        $this->travelTo(now()->addMonthNoOverflow()->startOfMonth()->addMinute());
        $this->getJson($url)->assertJsonPath('data.0.needs_subscription', false);
        $this->travelBack();
        $user->forceFill(['subscription_status' => 'active', 'subscription_expires_at' => now()->addYear()])->save();
        $this->assertFalse($limits->needsSubscription($user->fresh(), $sixth));
    }

    public function test_minutes_already_paid_for_still_extend_a_meeting_and_are_refunded_on_failure(): void
    {
        $user = $this->freeUser(['extra_recording_quota_minutes' => 60]);
        $recording = $this->recording($user, 7200);

        // Two 30-minute parts after the free one use up exactly the 60 minutes.
        foreach ([1800, 3600] as $start) {
            $usage = $this->service()->reserve($user->fresh(), 1800, $recording->id, $start);
            $this->assertSame(30, (int) $usage->extra_minutes);
        }
        $this->assertSame(0, $user->fresh()->extra_recording_quota_minutes);
        $this->assertSame(0, $this->service()->allowedSeconds($user->fresh(), 1800, $recording->id, 5400));

        $this->service()->release($usage);
        $this->assertSame(30, $user->fresh()->extra_recording_quota_minutes);
        $this->assertDatabaseMissing('transcription_minute_usages', ['id' => $usage->id]);
    }

    public function test_long_audio_is_sent_in_slices_and_joined_with_shifted_timestamps(): void
    {
        [$user, $path] = $this->storedAudio(User::factory()->create(['subscription_status' => 'active', 'subscription_expires_at' => null]));
        $this->fakeSlices(3600, 1200, 3);

        $result = app(TranscriptionService::class)->transcribe($user, $path, 'auto', 3600);

        $this->assertFalse($result['limited']);
        $this->assertSame("Slice text\n\nSlice text\n\nSlice text", $result['transcript']);
        $this->assertSame([0, 1200, 2400], array_column($result['segments'], 'start_seconds'));
        Http::assertSentCount(3);
    }

    public function test_only_the_free_minutes_of_a_long_upload_reach_the_provider(): void
    {
        [$user, $path] = $this->storedAudio($this->freeUser());
        $this->fakeSlices(1800, 1200, 2);

        $this->assertTrue(app(TranscriptionService::class)->transcribe($user, $path, 'auto', 5400)['limited']);
        Http::assertSentCount(2);
    }

    public function test_nothing_is_sent_when_a_long_free_upload_cannot_be_cut(): void
    {
        [$user, $path] = $this->storedAudio($this->freeUser());
        Http::fake();
        $this->mock(MeetingAudioSlicer::class)->shouldReceive('slice')->once()->andReturnNull();

        try {
            app(TranscriptionService::class)->transcribe($user, $path, 'auto', 5400);
            $this->fail('The full recording must not be transcribed for free.');
        } catch (FreeTranscriptionLimitException) {
            Http::assertNothingSent();
            $this->assertDatabaseCount('transcription_minute_usages', 0);
        }
    }

    public function test_slicer_cuts_real_audio(): void
    {
        exec('ffmpeg -version 2>&1', $output, $exitCode);
        if ($exitCode !== 0) {
            $this->markTestSkipped('FFmpeg is not installed.');
        }

        $source = tempnam(sys_get_temp_dir(), 'tone') . '.mp3';
        exec('ffmpeg -loglevel error -y -f lavfi -i sine=frequency=440:duration=50 -b:a 64k ' . escapeshellarg($source));
        $slicer = app(MeetingAudioSlicer::class);
        $length = fn (string $file) => app(\App\Services\AudioDurationProbe::class)->seconds($file);

        try {
            $slices = $slicer->slice($source, 30, 20);
            $this->assertCount(2, $slices);
            $this->assertEqualsWithDelta(20, $length($slices[0]), 1);
            $this->assertEqualsWithDelta(10, $length($slices[1]), 1);
            $slicer->delete($slices);
            $this->assertFileDoesNotExist($slices[0]);

            // A stored length longer than the audio must not fail the recording.
            $slices = $slicer->slice($source, 90, 20);
            $this->assertCount(3, $slices);
            $slicer->delete($slices);
        } finally {
            @unlink($source);
        }
    }

    public function test_notes_page_asks_free_users_to_subscribe_for_the_rest(): void
    {
        $user = $this->freeUser();
        $recording = $this->recording($user, 5400);
        $recording->update(['transcript' => 'First half hour', 'transcription_status' => 'completed', 'transcription_error' => MeetingTranscriptionLimitService::LIMIT_MESSAGE]);

        $this->actingAs($user)->get(route('meetings.notes', $recording->meeting))
            ->assertOk()
            ->assertSee('Subscribe for the full transcript')
            ->assertSee(route('meeting-recordings.transcribe', $recording), false)
            ->assertDontSee('data-top-up-link', false);
    }

    /** @return array{User, string} */
    private function storedAudio(User $user): array
    {
        Storage::fake('public');
        Storage::disk('public')->put('meeting-recordings/m.mp3', str_repeat('a', 4096));
        SiteSetting::current()->forceFill(['default_ai_provider' => 'openai', 'default_ai_api_key' => 'sk-test'])->save();

        return [$user, 'meeting-recordings/m.mp3'];
    }

    private function fakeSlices(int $totalSeconds, int $sliceSeconds, int $count): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['text' => 'Slice text'])]);
        $files = array_map(function () {
            $file = tempnam(sys_get_temp_dir(), 'slice');
            file_put_contents($file, str_repeat('a', 2048));

            return $file;
        }, range(1, $count));

        $slicer = $this->mock(MeetingAudioSlicer::class);
        $slicer->shouldReceive('slice')->once()
            ->withArgs(fn ($path, $total, $slice) => $total === $totalSeconds && $slice === $sliceSeconds)
            ->andReturn($files);
        $slicer->shouldReceive('delete')->once()->andReturnUsing(fn ($paths) => array_map('unlink', $paths));
    }
}
