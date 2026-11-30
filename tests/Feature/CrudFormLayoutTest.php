<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrudFormLayoutTest extends TestCase
{
    use RefreshDatabase;

    private function subscriber(): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'subscription_status' => 'active',
            'subscription_expires_at' => now()->addMonth(),
        ])->save();

        return $user;
    }

    public function test_long_crud_form_is_split_into_tabs(): void
    {
        $this->actingAs($this->subscriber())
            ->get(route('debts.index'))
            ->assertOk()
            ->assertSee('data-pm-form-tabs', false)
            ->assertSeeInOrder(['Details', 'Contact &amp; Notes', 'Reminders'], false)
            ->assertSee('data-pm-form-panel="2"', false);
    }

    public function test_short_crud_form_has_no_tabs(): void
    {
        $this->actingAs($this->subscriber())
            ->get(route('notes.index'))
            ->assertOk()
            ->assertDontSee('data-pm-form-tabs', false);
    }

    public function test_hints_are_placeholders_not_text_under_fields(): void
    {
        $response = $this->actingAs($this->subscriber())
            ->get(route('meetings.index'))
            ->assertOk();

        // The old helper line is gone and "(optional)" moved into the field.
        $response->assertDontSee('Leave blank if the end time is not fixed.');
        $response->assertDontSee('Repeat until (optional)');
        $response->assertSee('placeholder="name@example.com, colleague@example.com (optional)"', false);
        $response->assertSee('placeholder="1=Mon … 7=Sun, e.g. 1,3,5 (optional)"', false);
    }

    /**
     * Hand-built long forms outside the CRUD module use the same tab markup.
     */
    public function test_hand_built_long_forms_render_tabs(): void
    {
        $user = $this->subscriber();

        foreach ([
            'business-card.edit' => ['Profile', 'Contact', 'Social Links', 'Card Colors'],
            'spiritual-practices.index' => ['Practice', 'Reflection'],
            'social-media-planner.index' => ['Content', 'Media &amp; Link', 'Schedule &amp; Publish'],
            'diet-logs.index' => ['Body', 'Food &amp; Health', 'Sleep'],
            'sleep-logs.index' => ['Body', 'Sleep', 'Food &amp; Health'],
        ] as $route => $tabs) {
            $this->actingAs($user)
                ->get(route($route))
                ->assertOk()
                ->assertSee('data-pm-form-tabs', false)
                ->assertSeeInOrder($tabs, false);
        }
    }

    public function test_admin_long_forms_render_tabs_without_hint_lines(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'system_role' => 'super_admin']);

        foreach ([
            'admin.subscription-plans.create' => ['Plan', 'Pricing', 'Appearance', 'Features'],
            'admin.payment-gateways.index' => ['General', 'Payment Details', 'API Connection', 'Credentials &amp; Channels'],
            'admin.social-media-providers.index' => ['Provider', 'Connection'],
        ] as $route => $tabs) {
            $this->actingAs($admin)
                ->get(route($route))
                ->assertOk()
                ->assertSee('data-pm-form-tabs', false)
                ->assertSeeInOrder($tabs, false);
        }

        $this->actingAs($admin)
            ->get(route('admin.subscription-plans.create'))
            ->assertDontSee('erodes margin fast')
            ->assertSee('placeholder="Blank = no extra members"', false)
            ->assertSee('(none ticked = all features)');
    }

    public function test_payment_gateway_create_and_edit_forms_render_tabs(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'system_role' => 'super_admin']);
        $gateway = PaymentGateway::create([
            'type' => 'bank',
            'name' => 'Test Bank',
            'is_enabled' => true,
            'config' => [],
        ]);

        foreach ([route('admin.payment-gateways.create'), route('admin.payment-gateways.edit', $gateway)] as $url) {
            $this->actingAs($admin)
                ->get($url)
                ->assertOk()
                ->assertSee('data-pm-form-tabs', false)
                ->assertSeeInOrder(['General', 'Payment Details', 'API Connection'], false)
                ->assertSee('data-pm-form-panel="2"', false);
        }
    }

    public function test_payment_gateway_modals_keep_every_panel_inside_the_dialog_body(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'system_role' => 'super_admin']);
        $gateway = PaymentGateway::create([
            'type' => 'mobile_money',
            'name' => 'Test MoMo',
            'is_enabled' => true,
            'config' => [],
        ]);

        $html = $this->actingAs($admin)
            ->get(route('admin.payment-gateways.index'))
            ->assertOk()
            ->getContent();

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        $xpath = new \DOMXPath($dom);

        foreach (['gateway-create-modal', 'gateway-edit-modal-' . $gateway->id] as $modalId) {
            $body = "//dialog[@id='{$modalId}']/form/div[contains(@class, 'pm-gateway-dialog-body')]";
            $this->assertSame(1, $xpath->query($body)->length, "{$modalId} has no dialog body");
            $this->assertSame(4, $xpath->query("{$body}/div[@data-pm-form-panel]")->length, "{$modalId} panels escaped the dialog body");
            $this->assertSame(1, $xpath->query("//dialog[@id='{$modalId}']/form/div[contains(@class, 'pm-gateway-dialog-footer')]")->length);
            $this->assertSame(1, $xpath->query("{$body}//textarea[@name='instructions']")->length);
        }
    }

    public function test_select_starts_with_a_choose_placeholder(): void
    {
        $this->actingAs($this->subscriber())
            ->get(route('debts.index'))
            ->assertOk()
            ->assertSee('<option value="">Choose type</option>', false)
            ->assertSee('<option value="">Choose reminder channel (optional)</option>', false)
            ->assertDontSee('-- Select --');
    }
}
