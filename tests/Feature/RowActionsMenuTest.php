<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Row and card actions live in the ⋮ menu, never as loose icons beside it.
 */
class RowActionsMenuTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_page_uses_loose_icon_buttons_for_row_actions(): void
    {
        $loose = [];

        foreach (File::allFiles(resource_path('views')) as $file) {
            preg_match_all('/<(?:button|a|label)\b(?:[^>]|->|=>)*?class="[^"]*pm-dt-icon-btn[^"]*"/s', $file->getContents(), $matches);
            foreach ($matches[0] as $match) {
                // Completing something stays one tap away, and a line being typed
                // into a form keeps its own remove button.
                if (! str_starts_with($match, '<label') && ! str_contains($match, 'form="toggle-') && ! str_contains($match, 'text-rose-600')) {
                    $loose[] = $file->getRelativePathname();
                }
            }
        }

        $this->assertSame([], array_values(array_unique($loose)));
    }

    public function test_the_menu_component_wraps_its_actions(): void
    {
        $this->blade('<x-row-menu label="Run & jump"><button class="pm-dt-menu-item is-danger">Delete</button></x-row-menu>')
            ->assertSee('<details class="pm-dt-menu', false)
            ->assertSee('aria-label="Actions for Run &amp; jump"', false)
            ->assertSee('Delete');
    }
}
