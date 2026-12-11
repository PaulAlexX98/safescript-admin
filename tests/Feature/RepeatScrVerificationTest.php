<?php

namespace Tests\Feature;

use App\Filament\Resources\PendingOrders\Pages\ListPendingOrders;
use App\Models\PendingOrder;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class RepeatScrVerificationTest extends TestCase
{
    public function test_staff_can_use_the_existing_scr_button_and_each_repeat_check_records_its_author(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('JSON_UNQUOTE', fn ($value) => $value, 1);

        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2025_09_29_144905_create_orders_table.php',
            '2026_11_30_000001_create_repeat_scr_verifications_table.php',
        ] as $filename) {
            (require database_path('migrations/'.$filename))->up();
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $staff = (new User)->forceFill(['id' => 42, 'name' => 'Test Staff', 'is_staff' => true, 'is_pharmacist' => false]);
        $pharmacist = (new User)->forceFill([
            'id' => 43,
            'is_staff' => true,
            'is_pharmacist' => true,
            'pharmacist_display_name' => 'Test Pharmacist',
        ]);
        $order = PendingOrder::forceCreate([
            'reference' => 'PWMR12345678',
            'status' => 'pending',
            'payment_status' => 'paid',
            'meta' => [
                'service_slug' => 'weight-management',
                'type' => 'reorder',
                'scr_verified' => true,
                'items' => [['name' => 'Test treatment', 'qty' => 1, 'totalMinor' => 28499]],
                'totalMinor' => 27499,
                'checkout_discount' => ['code' => 'NEWYEAR10', 'subtotal_minor' => 28499, 'discount_minor' => 1000, 'total_minor' => 27499],
            ],
        ]);
        $newOrder = PendingOrder::forceCreate([
            'reference' => 'PWMN12345678',
            'status' => 'pending',
            'payment_status' => 'paid',
            'meta' => ['service_slug' => 'weight-management', 'type' => 'new'],
        ]);

        $view = TestAction::make('viewOrder')->table($order);
        $scrCheck = TestAction::make('setScrVerified');

        $this->actingAs($staff);
        $newOrderPage = Livewire::test(ListPendingOrders::class)
            ->mountAction(TestAction::make('viewOrder')->table($newOrder));
        $this->assertStringNotContainsString('checkout_discount_label', $newOrderPage->effects['partials']['action-modals']);
        $newOrderPage->assertActionEnabled($scrCheck)
            ->callAction($scrCheck, data: ['value' => 'yes'])
            ->assertHasNoErrors();
        $this->assertTrue($newOrder->fresh()->meta['scr_verified']);
        $this->assertDatabaseCount('repeat_scr_verifications', 0);

        $this->travelTo(now('UTC')->setDate(2026, 7, 10)->setTime(8, 15));
        $page = Livewire::test(ListPendingOrders::class)
            ->mountAction($view);
        $modal = $page->effects['partials']['action-modals'];
        $this->assertStringContainsString('No repeat SCR check recorded.', $modal);
        $this->assertStringContainsString('£284.99', $modal);
        $this->assertStringContainsString('Discount (NEWYEAR10)', $modal);
        $this->assertStringContainsString('−£10.00', $modal);
        $this->assertStringContainsString('£274.99', $modal);

        $page->assertActionEnabled($scrCheck)->mountAction($scrCheck);
        $this->assertSame('Confirm repeat SCR check', $page->instance()->getMountedAction()->getModalHeading());
        $page->callMountedAction()->assertHasNoErrors();
        $this->assertStringContainsString('SCR done · 10 Jul 2026, 09:15 BST · Test Staff', $page->effects['partials']['action-modals']);

        $this->actingAs($pharmacist);
        $this->travelTo(now('UTC')->setDate(2026, 11, 30)->setTime(8, 16));
        $page = Livewire::test(ListPendingOrders::class)
            ->mountAction($view)
            ->mountAction($scrCheck)
            ->callMountedAction()
            ->assertHasNoErrors();
        $this->assertStringContainsString('SCR done · 30 Nov 2026, 08:16 · Test Pharmacist', $page->effects['partials']['action-modals']);

        $this->assertDatabaseCount('repeat_scr_verifications', 2);
        $this->assertDatabaseHas('repeat_scr_verifications', [
            'order_id' => $order->getKey(),
            'pharmacist_user_id' => 42,
            'pharmacist_name' => 'Test Staff',
            'verified_at' => '2026-07-10 08:15:00',
        ]);
        $this->assertTrue($order->fresh()->meta['scr_verified']);
    }
}
