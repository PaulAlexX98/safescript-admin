<?php

namespace App\Filament\Resources\GpContacts;

use App\Filament\Resources\GpContacts\Pages\ListGpContacts;
use App\Models\GpContact;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class GpContactResource extends Resource
{
    protected static ?string $model = GpContact::class;

    protected static ?string $slug = 'gp-directory';

    protected static ?string $navigationLabel = 'GP Directory';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice;

    protected static string|\UnitEnum|null $navigationGroup = 'People';

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('gp_address')->label('GP surgery address')->searchable()->wrap(),
                TextColumn::make('email')->label('GP email')->searchable(),
            ])
            ->defaultSort('gp_address')
            ->emptyStateHeading('No GP contacts');
    }

    public static function getPages(): array
    {
        return ['index' => ListGpContacts::route('/')];
    }
}
