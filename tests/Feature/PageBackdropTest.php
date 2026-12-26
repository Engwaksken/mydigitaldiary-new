<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PageBackdropTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_drawing_is_on_pages_in_every_layout(): void
    {
        foreach ([route('login'), url('/user-guide')] as $url) {
            $this->get($url)->assertOk()->assertSee('css/backdrop.css', false);
        }

        $this->actingAs(User::factory()->create());
        foreach (['dashboard', 'notes.index', 'personal-goals.index', 'daily-planner.index'] as $route) {
            $this->get(route($route))->assertOk()->assertSee('css/backdrop.css', false);
        }
    }

    public function test_the_drawing_has_no_flag(): void
    {
        preg_match_all('~base64,([A-Za-z0-9+/=]+)~', file_get_contents(public_path('css/backdrop.css')), $images);

        $mountains = base64_decode($images[1][1]);
        $this->assertStringContainsString('#00897b', $mountains);
        $this->assertStringNotContainsString('#f59e0b', $mountains);
    }
}
