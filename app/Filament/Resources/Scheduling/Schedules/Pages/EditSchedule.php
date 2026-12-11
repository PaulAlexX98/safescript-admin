<?php

namespace App\Filament\Resources\Scheduling\Schedules\Pages;

use App\Filament\Resources\Scheduling\Schedules\ScheduleResource;
use DateTimeZone;
use Filament\Resources\Pages\EditRecord;
use Livewire\Attributes\Locked;

class EditSchedule extends EditRecord
{
    protected static string $resource = ScheduleResource::class;

    #[Locked]
    public string $overrideCutoffDate;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $timezone = $data['timezone'] ?? config('app.timezone');
        if (! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            $timezone = config('app.timezone');
        }

        $this->overrideCutoffDate = today($timezone)->toDateString();
        $data['overrides'] = array_values(array_filter(
            $data['overrides'] ?? [],
            fn (array $override): bool => ! $this->isPastOverride($override),
        ));

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $pastOverrides = array_filter(
            $this->getRecord()->overrides ?? [],
            $this->isPastOverride(...),
        );

        $data['overrides'] = [...array_values($pastOverrides), ...$data['overrides']];

        return $data;
    }

    private function isPastOverride(array $override): bool
    {
        $date = $override['date'] ?? null;

        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            && $date < $this->overrideCutoffDate;
    }
}
