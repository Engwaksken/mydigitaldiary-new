<?php

namespace Tests\Feature\Api;

use App\Models\SocialMediaPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SocialMediaPlannerFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 09:00:00');
        $this->user = User::factory()->create(['timezone' => 'Africa/Kampala']);
        $this->addPost('Launch', 'scheduled', '2026-06-15 12:00:00');
        $this->addPost('Old news', 'published', '2026-01-10 12:00:00');
        $this->addPost('Launch idea', 'draft', null);
        $this->addPost('Not mine', 'draft', null, User::factory()->create());
        Sanctum::actingAs($this->user);
    }

    private function addPost(string $title, string $status, ?string $at, ?User $user = null): void
    {
        SocialMediaPost::create([
            'user_id' => ($user ?? $this->user)->id,
            'title' => $title,
            'media_type' => 'text',
            'platforms' => ['x'],
            'status' => $status,
            'scheduled_at' => $at,
        ]);
    }

    private function titles(string $query): array
    {
        return $this->getJson('/api/social-media-planner?'.$query)
            ->assertOk()
            ->json('data.*.title');
    }

    public function test_status_filters_while_counts_cover_every_status(): void
    {
        $this->getJson('/api/social-media-planner?status=draft')
            ->assertOk()
            ->assertJsonPath('data.*.title', ['Launch idea'])
            ->assertJsonPath('total', 1)
            ->assertJsonPath('status_counts', ['draft' => 1, 'published' => 1, 'scheduled' => 1]);

        $this->getJson('/api/social-media-planner?status=nonsense')->assertUnprocessable();
    }

    public function test_search_and_period_apply_and_newest_comes_first(): void
    {
        $this->assertSame(['Launch', 'Old news', 'Launch idea'], $this->titles('period=all'));
        $this->assertSame(['Launch', 'Launch idea'], $this->titles('search=launch'));
        $this->assertSame(['Launch'], $this->titles('period=today'));
        $this->assertSame(['Old news'], $this->titles('period=range&from=2026-01-10&to=2026-01-10'));
        $this->assertSame([], $this->titles('period=month&status=published'));
    }

    public function test_an_empty_result_still_sends_counts_as_an_object(): void
    {
        $response = $this->getJson('/api/social-media-planner?search=zebra')->assertOk();
        $this->assertStringContainsString('"status_counts":{}', $response->getContent());
    }

    public function test_the_website_filters_the_same_way(): void
    {
        foreach (['period=today' => ['Launch'], 'search=launch' => ['Launch', 'Launch idea']] as $query => $titles) {
            $this->actingAs($this->user)
                ->getJson('/social-media-planner?'.$query)
                ->assertOk()
                ->assertJsonPath('data.*.title', $titles);
        }
    }
}
