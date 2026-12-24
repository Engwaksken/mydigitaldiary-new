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
}
