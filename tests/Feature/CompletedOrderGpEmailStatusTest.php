<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ListCompletedOrders;
use App\Models\GpContact;
use App\Models\User;
use App\Support\AdminNavigationCounts;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class CompletedOrderGpEmailStatusTest extends TestCase
{
    public function test_completed_orders_show_gp_email_status_only_when_requested(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('regexp', fn ($pattern, $value) => preg_match("~{$pattern}~", $value));
        DB::connection()->getPdo()->sqliteCreateFunction('JSON_UNQUOTE', fn ($value) => $value);

        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->string('reference');
            $table->string('status');
            $table->foreignId('user_id');
            $table->json('meta');
            $table->timestamp('completed_at')->nullable();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('gp_surgery')->nullable();
            $table->string('gp_email')->nullable();
        });
        Artisan::call('migrate', ['--path' => 'database/migrations/2026_11_16_000000_create_gp_contacts_table.php']);

        GpContact::query()->create([
            'gp_address' => 'Oak Surgery, 1 High Street',
            'normalized_address' => 'oak surgery 1 high street',
            'address_hash' => GpContact::hashAddress('Oak Surgery, 1 High Street'),
            'email' => 'oak@example.test',
        ]);

        $users = [
            ['gp_surgery' => 'OAK SURGERY — 1 HIGH STREET'],
            ['gp_email' => 'elm@example.test'],
            ['gp_email' => 'invalid-email'],
        ];
        foreach ($users as $index => $details) {
            DB::table('orders')->insert([
                'reference' => 'TEST'.($index + 1),
                'status' => 'completed',
                'user_id' => DB::table('users')->insertGetId($details),
                'meta' => json_encode(['type' => 'new', 'first_name' => 'Test']),
                'completed_at' => now(),
            ]);
        }

        AdminNavigationCounts::flushRequestCache();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs((new User)->forceFill(['id' => 42, 'is_staff' => true]));

        Livewire::test(ListCompletedOrders::class)
            ->assertTableColumnHidden('gp_email_status')
            ->callTableAction('toggleGpEmailStatus')
            ->assertTableColumnVisible('gp_email_status')
            ->assertTableColumnStateSet('gp_email_status', 'On file', 1)
            ->assertTableColumnStateSet('gp_email_status', 'On file', 2)
            ->assertTableColumnStateSet('gp_email_status', 'Missing', 3)
            ->callTableAction('toggleGpEmailStatus')
            ->assertTableColumnHidden('gp_email_status');
    }
}
