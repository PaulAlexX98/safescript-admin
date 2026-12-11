<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\CompletedOrderDetails;
use App\Models\Order;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Tests\TestCase;

class CompletedOrderDiscountTest extends TestCase
{
    public function test_products_show_the_saved_discount_and_total_on_completed_orders(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $page = new class extends CompletedOrderDetails
        {
            public function productsFor(Order $order): array
            {
                $this->record = $order;

                return $this->infolist(Schema::make($this)->record($order))->getFlatComponents(withActions: false, withHidden: true);
            }
        };

        $meta = [
            'items' => [
                ['name' => 'Treatment', 'qty' => 1, 'totalMinor' => 26499],
                ['name' => 'Accessory', 'qty' => 1, 'totalMinor' => 10000],
            ],
            'totalMinor' => 36499,
        ];
        $order = new Order(['meta' => $meta]);
        $order->setRelation('user', null);
        $rows = $page->productsFor($order);
        $this->assertTrue($rows['checkout_discount_label']->getContainer()->getParentComponent()->isHidden());
        $this->assertSame(36499, $rows['products_total_minor']->getState());

        $order->meta = $meta + [
            'checkout_discount' => ['code' => 'NEWYEAR10', 'discount_minor' => 1000, 'total_minor' => 35499],
        ];
        $rows = $page->productsFor($order);
        $this->assertFalse($rows['checkout_discount_label']->getContainer()->getParentComponent()->isHidden());
        $this->assertSame('Discount (NEWYEAR10)', $rows['checkout_discount_label']->getState());
        $this->assertSame('−£10.00', $rows['checkout_discount_minor']->formatState($rows['checkout_discount_minor']->getState()));
        $this->assertSame(35499, $rows['products_total_minor']->getState());
        $this->assertSame(['£264.99', '£100.00'], array_column($rows['products']->getState(), 'priceFormatted'));
    }
}
