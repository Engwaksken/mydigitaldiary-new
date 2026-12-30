<?php

namespace Tests\Feature;

use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PageBackgroundUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
    }

    private function saveSettings(array $fields): TestResponse
    {
        return $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.settings.update'), $fields + [
                'site_name' => 'My Digital Diary',
                'monthly_price' => 5,
                'default_currency_code' => 'USD',
                'default_currency_symbol' => '$',
                'default_currency_decimals' => 2,
                'trial_days' => 14,
                'default_ai_free_limit_per_month' => 5,
            ]);
    }

    public function test_pages_keep_the_drawing_until_something_is_uploaded(): void
    {
        $this->get(route('login'))->assertOk()->assertDontSee('pm-custom-backdrop', false);
    }

    public function test_a_user_uploads_replaces_and_removes_their_own_background(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->post(route('profile.background'), ['background' => UploadedFile::fake()->image('one.jpg')])
            ->assertSessionHasNoErrors()->assertSessionHas('profile_status', 'background-updated');
        $first = $user->fresh()->background_path;
        Storage::disk('local')->assertExists($first);

        $this->get(route('profile.edit'))->assertOk()
            ->assertSee('pm-custom-backdrop', false)
            ->assertSee($user->fresh()->backgroundUrl(), false)
            ->assertSee('Remove background');
        $this->get($user->fresh()->backgroundUrl())->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $this->post(route('profile.background'), ['background' => UploadedFile::fake()->image('two.png')]);
        $second = $user->fresh()->background_path;
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);

        $this->delete(route('profile.background.remove'));
        $this->assertNull($user->fresh()->background_path);
        Storage::disk('local')->assertMissing($second);
        $this->get(route('profile.edit'))->assertDontSee('pm-custom-backdrop', false);
    }

    public function test_a_users_background_is_theirs_alone(): void
    {
        $this->get(route('profile.background.show'))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create())
            ->post(route('profile.background'), ['background' => UploadedFile::fake()->image('mine.jpg')]);

        $this->actingAs(User::factory()->create());
        $this->get(route('profile.background.show'))->assertNotFound();
        $this->get(route('profile.edit'))->assertDontSee('pm-custom-backdrop', false);
    }

    public function test_unsafe_or_oversized_files_are_refused(): void
    {
        $user = User::factory()->create();
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

        foreach ([
            UploadedFile::fake()->createWithContent('x.svg', $svg),
            UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
            UploadedFile::fake()->image('x.jpg')->size(4097),
        ] as $file) {
            $this->actingAs($user)->post(route('profile.background'), ['background' => $file])
                ->assertSessionHasErrors('background');
            $this->saveSettings(['background' => $file])->assertSessionHasErrors('background');
        }

        $this->assertNull($user->fresh()->background_path);
        $this->assertNull(SiteSetting::current()->background_path);
    }

    public function test_the_admin_background_is_the_default_and_a_users_own_wins(): void
    {
        $this->saveSettings(['background' => UploadedFile::fake()->image('site.jpg')])->assertSessionHasNoErrors();
        $siteUrl = SiteSetting::current()->backgroundUrl();
        $this->get(route('admin.settings.edit'))->assertOk()->assertSee('Go back to the original drawing');

        auth()->logout();
        $this->get(route('login'))->assertOk()->assertSee($siteUrl, false);
        $this->get($siteUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $user = User::factory()->create();
        $this->actingAs($user)->get(route('profile.edit'))->assertSee($siteUrl, false);
        $this->post(route('profile.background'), ['background' => UploadedFile::fake()->image('mine.jpg')]);
        $this->get(route('profile.edit'))
            ->assertSee($user->fresh()->backgroundUrl(), false)
            ->assertDontSee($siteUrl, false);

        // Saving other settings keeps it; ticking the box removes it.
        $path = SiteSetting::current()->background_path;
        $this->saveSettings([]);
        $this->assertSame($path, SiteSetting::current()->background_path);
        $this->saveSettings(['remove_background' => '1']);
        $this->assertNull(SiteSetting::current()->background_path);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_only_admins_can_change_the_site_background(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('admin.settings.update'), ['background' => UploadedFile::fake()->image('x.jpg')]);

        $this->assertNull(SiteSetting::current()->background_path);
    }

    public function test_deleting_an_account_deletes_its_background(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('profile.background'), ['background' => UploadedFile::fake()->image('a.jpg')]);
        $path = $user->fresh()->background_path;

        $user->fresh()->delete();

        Storage::disk('local')->assertMissing($path);
    }
}
