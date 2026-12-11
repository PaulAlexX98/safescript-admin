<?php

namespace Tests\Feature;

use App\Filament\Resources\CheckoutDiscountCodes\Pages\ManageCheckoutDiscountCodes;
use App\Models\CheckoutDiscountCode;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class CheckoutDiscountManagementTest extends TestCase
{
    public function test_staff_can_create_a_discount_and_control_checkout_availability(): void
    {
        Schema::create('checkout_discount_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled');
        });
        Schema::create('checkout_discount_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->unsignedInteger('amount_minor');
            $table->json('service_ids');
            $table->boolean('active');
            $table->string('banner_text')->nullable();
            $table->unsignedInteger('subtotal_over_minor')->nullable();
            $table->boolean('first_order_only')->default(false);
            $table->timestamps();
        });
        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('products', fn (Blueprint $table) => $table->id());
        Schema::create('product_service', function (Blueprint $table) {
            $table->unsignedBigInteger('service_id');
            $table->unsignedBigInteger('product_id');
        });
        DB::table('checkout_discount_settings')->insert(['id' => 1, 'enabled' => false]);
        DB::table('services')->insert(['id' => 1, 'name' => 'Example Service']);
        DB::table('products')->insert(['id' => 1]);
        DB::table('product_service')->insert(['service_id' => 1, 'product_id' => 1]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs((new User)->forceFill(['id' => 42, 'is_staff' => true]));

        $page = Livewire::test(ManageCheckoutDiscountCodes::class)
            ->callAction('create', data: [
                'code' => 'newyear10', 'amount_minor' => '10.00', 'service_ids' => [1], 'active' => true,
                'banner_text' => 'New patients: £10 off first order over £95.',
                'subtotal_over_minor' => '95.00', 'first_order_only' => true,
            ])
            ->assertHasNoActionErrors();
        $code = CheckoutDiscountCode::query()->sole();
        $this->assertSame('NEWYEAR10', $code->code);
        $this->assertSame(1000, $code->amount_minor);
        $this->assertSame([1], $code->service_ids);
        $this->assertTrue($code->active);
        $this->assertSame('New patients: £10 off first order over £95.', $code->banner_text);
        $this->assertSame(9500, $code->subtotal_over_minor);
        $this->assertTrue($code->first_order_only);

        $page->callAction('enableDiscounts');
        $this->assertDatabaseHas('checkout_discount_settings', ['id' => 1, 'enabled' => true]);
        $page->callAction('disableDiscounts');
        $this->assertDatabaseHas('checkout_discount_settings', ['id' => 1, 'enabled' => false]);
    }
}
