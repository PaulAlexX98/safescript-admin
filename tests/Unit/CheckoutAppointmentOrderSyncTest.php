<?php

namespace Tests\Unit;

use App\Models\Order;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CheckoutAppointmentOrderSyncTest extends TestCase
{
    public function test_admin_order_sync_leaves_confirmed_and_reviewed_checkout_slots_to_the_booking_flow(): void
    {
        Schema::create('appointments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('order_reference');
            $table->dateTime('start_at');
            $table->string('status');
            $table->softDeletes();
            $table->timestamps();
        });

        DB::table('appointments')->insert([
            ['id' => 10, 'order_id' => 12, 'order_reference' => 'CHECKOUT001', 'start_at' => '2026-12-10 10:45:00', 'status' => 'booked'],
            ['id' => 11, 'order_id' => 12, 'order_reference' => 'CHECKOUT001', 'start_at' => '2026-12-10 15:00:00', 'status' => 'cancelled'],
        ]);

        $order = (new Order)->forceFill([
            'id' => 12, 'reference' => 'CHECKOUT001', 'payment_status' => 'paid',
            'meta' => ['checkout_appointment_id' => 10, 'appointment_at' => '2026-12-10T15:00:00Z'],
        ]);
        Order::syncAppointmentFromMeta($order);
        $this->assertDatabaseHas('appointments', ['id' => 10, 'start_at' => '2026-12-10 10:45:00', 'status' => 'booked']);

        $reviewed = (new Order)->forceFill([
            'id' => 13, 'reference' => 'CHECKOUT002', 'payment_status' => 'paid',
            'meta' => [
                'checkout_appointment_review' => ['reason' => 'slot_no_longer_available'],
                'appointment_at' => '2026-12-10T15:00:00Z',
            ],
        ]);
        Order::syncAppointmentFromMeta($reviewed);
        $this->assertDatabaseMissing('appointments', ['order_id' => 13]);
        $this->assertDatabaseCount('appointments', 2);
    }
}
