<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TabRingTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_tab_and_filter_link_gets_the_ring(): void
    {
        $css = file_get_contents(public_path('css/backdrop.css'));
        foreach (['[role="tablist"] > :is(a, button), .smp-main-tabs > a {', '.pm-tab-links > a {'] as $selector) {
            $this->assertStringContainsString($selector, $css);
        }

        $this->actingAs(User::factory()->create());
        $this->get(route('daily-planner.index'))->assertOk()->assertSee('role="tablist"', false);
        $this->get(route('meetings.index'))->assertOk()->assertSee('pm-tab-links', false);
    }
}
