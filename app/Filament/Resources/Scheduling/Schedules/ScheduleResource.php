<?php

namespace App\Filament\Resources\Scheduling\Schedules;

use App\Filament\Resources\Scheduling\Schedules\Pages as Pages;
use App\Models\Schedule;
use App\Models\Service;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;                                  // v4 forms API
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TagsInput;
use Filament\Tables;
use Filament\Tables\Table;

class ScheduleResource extends Resource
{
    protected static ?string $model = Schedule::class;

    protected static ?string $navigationLabel = 'Schedules';
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-clock';
    protected static \UnitEnum|string|null $navigationGroup = 'Scheduling';
    protected static ?int $navigationSort = 19;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        $dayOptions = [
            'mon' => 'Monday',
            'tue' => 'Tuesday',
            'wed' => 'Wednesday',
            'thu' => 'Thursday',
            'fri' => 'Friday',
            'sat' => 'Saturday',
            'sun' => 'Sunday',
        ];

        return $schema->schema([
            TextInput::make('name')->label('Schedule name')->required()->maxLength(120),
            static::serviceSelector()
                ->formatStateUsing(fn (?Schedule $record): array => $record?->selectedServiceSlugs() ?? []),
            TextInput::make('timezone')->default('Europe/London')->required(),
            TextInput::make('slot_minutes')->label('Slot length (minutes)')->numeric()->minValue(5)->default(15)->required(),
            TextInput::make('capacity')->label('Capacity per slot')->numeric()->minValue(1)->default(1)->required(),

            Repeater::make('week')
                ->label('Weekly hours (Mon–Sun)')
                ->collapsed(false)
                ->default(function () use ($dayOptions) {
                    return [
                        ['day' => 'mon', 'open' => true,  'start' => '09:00', 'end' => '17:00', 'break_start' => '13:00', 'break_end' => '14:00'],
                        ['day' => 'tue', 'open' => true,  'start' => '09:00', 'end' => '17:00', 'break_start' => '13:00', 'break_end' => '14:00'],
                        ['day' => 'wed', 'open' => true,  'start' => '09:00', 'end' => '17:00', 'break_start' => '13:00', 'break_end' => '14:00'],
                        ['day' => 'thu', 'open' => true,  'start' => '09:00', 'end' => '17:00', 'break_start' => '13:00', 'break_end' => '14:00'],
                        ['day' => 'fri', 'open' => true,  'start' => '09:00', 'end' => '17:00', 'break_start' => '13:00', 'break_end' => '14:00'],
                        ['day' => 'sat', 'open' => false, 'start' => '09:00', 'end' => '13:00', 'break_start' => null,    'break_end' => null],
                        ['day' => 'sun', 'open' => false, 'start' => '09:00', 'end' => '13:00', 'break_start' => null,    'break_end' => null],
                    ];
                })
                ->schema([
                    Select::make('day')->options($dayOptions)->required(),
                    Toggle::make('open')->label('Open?')->default(true)->inline(false),
                    TextInput::make('start')->label('Start (HH:MM)')->placeholder('09:00')->rule('regex:/^[0-2][0-9]:[0-5][0-9]$/')->required(),
                    TextInput::make('end')->label('End (HH:MM)')->placeholder('17:00')->rule('regex:/^[0-2][0-9]:[0-5][0-9]$/')->required(),
                    TextInput::make('break_start')
                        ->label('Break start (HH:MM)')
                        ->placeholder('13:00')
                        ->helperText('Leave empty if no break')
                        ->rule('regex:/^[0-2][0-9]:[0-5][0-9]$/')
                        ->nullable(),
                    TextInput::make('break_end')
                        ->label('Break end (HH:MM)')
                        ->placeholder('14:00')
                        ->rule('regex:/^[0-2][0-9]:[0-5][0-9]$/')
                        ->nullable(),
                ])
                ->addActionLabel('Add day')
                ->columns(6),

            Repeater::make('overrides')
                ->label('Date overrides (holidays, short days, blackouts)')
                ->helperText('Only today and upcoming dates are shown. Past overrides are kept in the schedule history.')
                ->defaultItems(0)
                ->hintAction(static::bulkOverridesAction())
                ->schema([
                    DatePicker::make('date')->required(),
                    ...static::overrideSettings(),
                ])
                ->itemLabel(fn (array $state): ?string => filled($state['date'] ?? null)
                    ? implode(' · ', array_filter([$state['date'], $state['service_slug'] ?? null, $state['reason'] ?? null]))
                    : null)
                ->addActionLabel('Add single date')
                ->columns(3)
                ->collapsed(),
        ])->columns(1);
    }

    private static function serviceSelector(): Select
    {
        return Select::make('service_slugs')
            ->label('Services')
            ->multiple()
            ->searchable()
            ->helperText('Select the services that share these hours, or choose Global schedule for the default used across services.')
            ->options(function (?Schedule $record): array {
                $options = ['global' => 'Global schedule'] + Service::query()->orderBy('name')->pluck('name', 'slug')->all();

                foreach ($record?->selectedServiceSlugs() ?? [] as $slug) {
                    $options[$slug] ??= $slug;
                }

                return $options;
            })
            ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_array($value) && count($value) > 1 && in_array('global', $value, true)) {
                    $fail('Choose either Global schedule or specific services.');
                }
            });
    }

    private static function overrideSettings(): array
    {
        return [
            TextInput::make('service_slug')
                ->label('Service slug (optional)')
                ->placeholder('weight-management or travel-clinic')
                ->helperText('Leave empty to apply this override globally.'),
            Toggle::make('open')->label('Open?')->default(true),
            TextInput::make('start')->label('Start (HH:MM)')->placeholder('10:00'),
            TextInput::make('end')->label('End (HH:MM)')->placeholder('16:00'),
            TagsInput::make('blackouts')->label('Remove times')->placeholder('Add HH:MM and press Enter'),
            TextInput::make('reason')->placeholder('Reason (optional)'),
        ];
    }

    private static function bulkOverridesAction(): Action
    {
        return Action::make('addMultipleOverrideDates')
            ->label('Add multiple dates')
            ->icon('heroicon-o-calendar-days')
            ->modalHeading('Add date overrides')
            ->modalDescription('Apply the same settings to each selected date. Existing overrides for those dates and services are kept. Save the schedule to apply changes.')
            ->modalSubmitActionLabel('Add overrides')
            ->schema([
                ToggleButtons::make('date_selection')
                    ->label('Dates to override')
                    ->options(['individual' => 'Individual dates', 'range' => 'Date range'])
                    ->inline()
                    ->default('individual')
                    ->required()
                    ->live(),
                Grid::make(2)
                    ->visible(fn (Get $get): bool => $get('date_selection') === 'range')
                    ->schema([
                        DatePicker::make('first_date')->label('First date')->required(),
                        DatePicker::make('last_date')->label('Last date (inclusive)')->afterOrEqual('first_date')->required(),
                    ]),
                Repeater::make('dates')
                    ->label('Dates')
                    ->simple(DatePicker::make('date')->required())
                    ->visible(fn (Get $get): bool => $get('date_selection') === 'individual')
                    ->minItems(1)
                    ->maxItems(366)
                    ->reorderable(false)
                    ->grid(['sm' => 2, 'lg' => 3])
                    ->addActionLabel('Add another date'),
                Grid::make(2)->schema(static::overrideSettings()),
            ])
            ->action(function (array $data, Repeater $component, Action $action): void {
                $dates = $data['dates'] ?? [];
                if ($data['date_selection'] === 'range') {
                    $firstDate = CarbonImmutable::parse($data['first_date']);
                    $lastDate = CarbonImmutable::parse($data['last_date']);
                    if ($firstDate->diffInDays($lastDate) >= 366) {
                        Notification::make()
                            ->warning()
                            ->title('Choose a range of up to 366 days')
                            ->send();
                        $action->halt();
                    }

                    $dates = [];
                    for ($date = $firstDate; $date <= $lastDate; $date = $date->addDay()) {
                        $dates[] = $date->toDateString();
                    }
                }

                $overrides = $component->getRawState() ?? [];
                $service = trim($data['service_slug'] ?? '');
                $existingDates = [];
                foreach ($overrides as $override) {
                    if (trim($override['service_slug'] ?? '') === $service) {
                        $existingDates[$override['date'] ?? ''] = true;
                    }
                }

                $settings = [
                    'service_slug' => $service ?: null,
                    'open' => $data['open'],
                    'start' => $data['start'],
                    'end' => $data['end'],
                    'blackouts' => $data['blackouts'],
                    'reason' => $data['reason'],
                ];
                $added = 0;
                $dates = array_unique($dates);
                foreach ($dates as $date) {
                    if (isset($existingDates[$date])) {
                        continue;
                    }

                    $override = ['date' => $date, ...$settings];
                    if ($key = $component->generateUuid()) {
                        $overrides[$key] = $override;
                    } else {
                        $overrides[] = $override;
                    }
                    $added++;
                }

                $component->rawState($overrides)->callAfterStateUpdated();

                $skipped = count($dates) - $added;
                Notification::make()
                    ->title(trans_choice('{1} :count override added|[0,*] :count overrides added', $added))
                    ->body($skipped
                        ? trans_choice('{1} :count existing override kept.|[2,*] :count existing overrides kept.', $skipped)
                        : null)
                    ->send();
            });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->sortable()->searchable(),
                Tables\Columns\TextColumn::make('service_slug')
                    ->label('Services')
                    ->state(fn (Schedule $record): string => implode(', ', $record->selectedServiceSlugs()))
                    ->toggleable()
                    ->searchable(['service_slug', 'service_slugs']),
                Tables\Columns\TextColumn::make('slot_minutes')->label('Slot (min)')->sortable(),
                Tables\Columns\TextColumn::make('capacity')->label('Cap.')->sortable(),
                Tables\Columns\TextColumn::make('timezone')->toggleable(),
                Tables\Columns\TextColumn::make('updated_at')->dateTime('d M Y, H:i')->label('Updated'),
            ])
            ->recordActionsColumnLabel('Operations')
            ->recordActions([
                Action::make('duplicate')
                    ->label('Duplicate')
                    ->icon('heroicon-o-square-2-stack')
                    ->color('gray')
                    ->fillForm(fn (Schedule $record): array => [
                        'name' => 'Copy of ' . $record->name,
                        'service_slugs' => $record->selectedServiceSlugs(),
                    ])
                    ->schema([
                        TextInput::make('name')
                            ->label('New schedule name')
                            ->required()
                            ->maxLength(120),
                        static::serviceSelector(),
                    ])
                    ->action(function (array $data, Schedule $record): void {
                        $copy = $record->replicate();
                        $copy->name = trim($data['name']);
                        $copy->service_slugs = $data['service_slugs'];
                        $copy->save();

                        \Filament\Notifications\Notification::make()
                            ->success()
                            ->title('Schedule duplicated')
                            ->body('The copied schedule is ready to edit.')
                            ->send();

                        redirect(static::getUrl('edit', ['record' => $copy]));
                    }),
                DeleteAction::make()
                    ->modalDescription('Deleting this schedule removes its hours and overrides from future availability. Existing appointments are kept.'),
            ])
            // Make row clickable to Edit (avoids missing action classes)
            ->recordUrl(fn ($record) => static::getUrl('edit', ['record' => $record]));
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListSchedules::route('/'),
            'create' => Pages\CreateSchedule::route('/create'),
            'edit'   => Pages\EditSchedule::route('/{record}/edit'),
        ];
    }
}
