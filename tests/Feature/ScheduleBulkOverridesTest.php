<?php

namespace Tests\Feature;

use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Scheduling\Schedules\Pages\EditSchedule;
use App\Models\Schedule;
use App\Models\Service;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\TestCase;

class ScheduleBulkOverridesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            '2025_09_23_230004_create_services_table.php',
            '2025_10_27_145254_create_schedules_table.php',
            '2026_11_30_000000_add_service_slugs_to_schedules_table.php',
        ] as $filename) {
            (require database_path('migrations/'.$filename))->up();
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs((new User)->forceFill(['id' => 42, 'is_staff' => true]));
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00', 'UTC'));
    }

    public function test_bulk_date_overrides_can_be_saved_alongside_existing_overrides(): void
    {
        $schedule = Schedule::create([
            'name' => 'Main clinic',
            'week' => [['day' => 'mon', 'open' => true, 'start' => '09:00', 'end' => '17:00']],
            'overrides' => [
                ['date' => '2026-12-25', 'open' => false, 'reason' => 'Christmas Day'],
                ['date' => '2026-12-26', 'service_slug' => 'travel-clinic', 'open' => false],
            ],
        ]);

        $action = TestAction::make('addMultipleOverrideDates')->schemaComponent('overrides', 'form');
        Livewire::test(EditSchedule::class, ['record' => $schedule->getKey()])
            ->assertSee('Add multiple dates')
            ->callAction($action, data: [
                'date_selection' => 'range',
                'first_date' => '2026-12-24',
                'last_date' => '2026-12-26',
                'open' => false,
                'reason' => 'Holiday closure',
            ])
            ->assertHasNoActionErrors()
            ->mountAction($action)
            ->fillForm([
                'date_selection' => 'individual',
                'service_slug' => 'travel-clinic',
                'open' => true,
                'start' => '10:00',
                'end' => '14:00',
            ])
            ->set('mountedActions.0.data.dates', [
                ['date' => '2026-12-29'],
                ['date' => '2026-12-31'],
                ['date' => '2026-12-29'],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->call('save')
            ->assertHasNoErrors();

        $overrides = $schedule->fresh()->overrides;

        $this->assertSame(
            ['2026-12-25', '2026-12-26', '2026-12-24', '2026-12-26', '2026-12-29', '2026-12-31'],
            array_column($overrides, 'date'),
        );
        $this->assertSame('Christmas Day', $overrides[0]['reason']);
        $this->assertSame('travel-clinic', $overrides[1]['service_slug']);
        $this->assertFalse($overrides[2]['open']);
        $this->assertNull($overrides[3]['service_slug']);
        $this->assertSame('travel-clinic', $overrides[4]['service_slug']);
        $this->assertSame('10:00', $overrides[4]['start']);
        $this->assertSame('14:00', $overrides[5]['end']);
    }

    public function test_services_can_be_added_to_an_existing_schedule(): void
    {
        Service::create(['name' => 'Thyroid blood test', 'slug' => 'thyroid-test']);
        Service::create(['name' => 'Vitamin D blood test', 'slug' => 'vitamin-d-test']);

        $schedule = Schedule::create([
            'name' => 'Blood tests',
            'service_slug' => 'thyroid-test',
            'week' => [['day' => 'mon', 'open' => true, 'start' => '09:00', 'end' => '12:00']],
            'overrides' => [['date' => '2026-11-30', 'service_slug' => 'thyroid-test', 'open' => false]],
        ]);

        Livewire::test(EditSchedule::class, ['record' => $schedule->getKey()])
            ->assertSet('data.service_slugs', ['thyroid-test'])
            ->set('data.service_slugs', ['thyroid-test', 'global'])
            ->call('save')
            ->assertHasErrors('data.service_slugs')
            ->set('data.service_slugs', ['thyroid-test', 'vitamin-d-test'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('thyroid-test', $schedule->fresh()->service_slug);
        $this->assertSame(['thyroid-test', 'vitamin-d-test'], $schedule->fresh()->selectedServiceSlugs());
        $this->assertFalse(AppointmentResource::appointmentSlotHasCapacityForStartAt('2026-11-30 09:00:00', 'thyroid-test'));
        $this->assertTrue(AppointmentResource::appointmentSlotHasCapacityForStartAt('2026-11-30 09:00:00', 'vitamin-d-test'));
    }

    public function test_past_overrides_are_hidden_and_preserved_when_saving(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-07-01 23:30:00', 'UTC'));

        $pastOverride = ['date' => '2026-07-01', 'open' => false, 'reason' => 'Past closure'];
        $schedule = Schedule::create([
            'name' => 'Main clinic',
            'timezone' => 'Europe/London',
            'week' => [['day' => 'mon', 'open' => true, 'start' => '09:00', 'end' => '17:00']],
            'overrides' => [
                $pastOverride,
                ['date' => '2026-07-02', 'open' => false, 'reason' => 'Today closure'],
                ['date' => '2026-07-03', 'open' => false, 'reason' => 'Upcoming closure'],
            ],
        ]);

        Livewire::test(EditSchedule::class, ['record' => $schedule->getKey()])
            ->assertDontSee('Past closure')
            ->assertSee('Today closure')
            ->assertSee('Upcoming closure')
            ->set('data.name', 'Renamed clinic')
            ->call('save')
            ->assertHasNoErrors();

        $saved = $schedule->fresh();
        $this->assertSame('Renamed clinic', $saved->name);
        $this->assertSame(['2026-07-01', '2026-07-02', '2026-07-03'], array_column($saved->overrides, 'date'));
        $this->assertSame($pastOverride, $saved->overrides[0]);
    }
}
