<?php

namespace App\Filament\Resources\CheckoutDiscountCodes;

use App\Filament\Resources\CheckoutDiscountCodes\Pages\ManageCheckoutDiscountCodes;
use App\Models\CheckoutDiscountCode;
use App\Models\Service;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Schema as DatabaseSchema;

class CheckoutDiscountCodeResource extends Resource
{
    protected static ?string $model = CheckoutDiscountCode::class;

    protected static ?string $slug = 'discount-codes';

    protected static ?string $modelLabel = 'discount code';

    protected static string|\UnitEnum|null $navigationGroup = 'Operations';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-ticket';

    public static function canViewAny(): bool
    {
        return parent::canViewAny() && DatabaseSchema::hasTable('checkout_discount_settings');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')
                ->required()
                ->minLength(3)
                ->maxLength(32)
                ->regex('/^[A-Z0-9_-]+$/')
                ->mutateStateForValidationUsing(fn ($state) => strtoupper(trim((string) $state)))
                ->dehydrateStateUsing(fn ($state) => strtoupper(trim((string) $state)))
                ->unique(ignoreRecord: true),
            TextInput::make('amount_minor')
                ->label('Discount amount')
                ->prefix('£')
                ->numeric()
                ->minValue(0.01)
                ->maxValue(9999.99)
                ->step(0.01)
                ->rule('decimal:0,2')
                ->required()
                ->formatStateUsing(fn ($state) => $state === null ? null : number_format($state / 100, 2, '.', ''))
                ->dehydrateStateUsing(fn ($state) => (int) round((float) $state * 100)),
            Select::make('service_ids')
                ->label('Eligible services')
                ->multiple()
                ->searchable()
                ->options(fn () => Service::query()->whereHas('products')->orderBy('name')->pluck('name', 'id'))
                ->required()
                ->dehydrateStateUsing(fn (array $state) => array_values(array_unique(array_map('intval', $state)))),
            TextInput::make('subtotal_over_minor')
                ->label('Order subtotal must be over')
                ->prefix('£')
                ->numeric()
                ->minValue(0.01)
                ->maxValue(9999.99)
                ->step(0.01)
                ->rule('decimal:0,2')
                ->formatStateUsing(fn ($state) => $state === null ? null : number_format($state / 100, 2, '.', ''))
                ->dehydrateStateUsing(fn ($state) => filled($state) ? (int) round((float) $state * 100) : null),
            Toggle::make('first_order_only')->label('First order for this service only')->default(false),
            TextInput::make('banner_text')
                ->label('Booking and reorder banner')
                ->maxLength(200)
                ->placeholder('New patients: £20 off first order over £95 (code NEW20, eligibility applies).')
                ->helperText('Replaces the Trustpilot banner on the selected service’s booking and reorder steps while the code is enabled.')
                ->dehydrateStateUsing(fn ($state) => filled($state) ? trim($state) : null)
                ->columnSpanFull(),
            Toggle::make('active')->label('Code enabled')->default(false),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('code')
            ->columns([
                TextColumn::make('code')->searchable(),
                TextColumn::make('amount_minor')->label('Discount')->money('GBP', divideBy: 100),
                TextColumn::make('services')->getStateUsing(
                    fn (CheckoutDiscountCode $record) => Service::query()->whereIn('id', $record->service_ids)->orderBy('name')->pluck('name')->all()
                )->badge(),
                IconColumn::make('active')->label('Code enabled')->boolean(),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageCheckoutDiscountCodes::route('/')];
    }
}
