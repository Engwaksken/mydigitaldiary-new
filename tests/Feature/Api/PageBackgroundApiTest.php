<?php

namespace Tests\Feature\Api;

use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PageBackgroundApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
    }

    private function upload(UploadedFile $file)
    {
        return $this->post('/api/profile/background', ['background' => $file], ['Accept' => 'application/json']);
    }

    public function test_the_app_uploads_reads_and_removes_a_background(): void
    {
        Sanctum::actingAs($user = User::factory()->create());
        $this->getJson('/api/me')->assertOk()->assertJsonPath('user.background_revision', null);
        $this->getJson('/api/profile/background/image')->assertNotFound();

        $revision = $this->upload(UploadedFile::fake()->image('a.jpg'))->assertOk()->json('data.background_revision');
        $this->assertNotEmpty($revision);
        $this->getJson('/api/me')->assertJsonPath('user.background_revision', $revision);
        $this->get('/api/profile/background/image')->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $path = $user->fresh()->background_path;
        $this->deleteJson('/api/profile/background')->assertOk()->assertJsonPath('data.background_revision', null);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_the_free_plan_can_change_it_and_bad_files_are_refused(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['subscription_status' => 'expired', 'trial_ends_at' => now()->subDay()])->save();
        $this->assertFalse($user->hasActiveAccess());
        Sanctum::actingAs($user);

        $this->upload(UploadedFile::fake()->image('a.png'))->assertOk();
        $this->upload(UploadedFile::fake()->create('a.pdf', 5, 'application/pdf'))
            ->assertStatus(422)->assertJsonValidationErrors('background');
        $this->deleteJson('/api/profile/background')->assertOk();
    }

    public function test_it_needs_a_signed_in_user(): void
    {
        $this->getJson('/api/profile/background/image')->assertUnauthorized();
        $this->deleteJson('/api/profile/background')->assertUnauthorized();
    }

    public function test_branding_gives_the_site_background(): void
    {
        $this->getJson('/api/branding')->assertOk()->assertJsonPath('data.background_url', null);

        SiteSetting::current()->update(['background_path' => 'branding/x.jpg']);
        $this->getJson('/api/branding')->assertJsonPath('data.background_url', SiteSetting::current()->backgroundUrl());
    }
}
