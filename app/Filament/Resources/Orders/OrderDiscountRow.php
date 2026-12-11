<?php

namespace App\Filament\Resources\Orders;

use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;

final class OrderDiscountRow
{
    public static function make(): Grid
    {
        return Grid::make(12)
            ->columnSpanFull()
            ->visible(fn ($record) => self::hasDiscount($record))
            ->schema([
                TextEntry::make('checkout_discount_label')
                    ->hiddenLabel()
                    ->columnSpan(10)
                    ->getStateUsing(fn ($record) => 'Discount ('.data_get($record, 'meta.checkout_discount.code').')')
                    ->extraAttributes(['class' => 'text-right']),
                TextEntry::make('checkout_discount_minor')
                    ->hiddenLabel()
                    ->columnSpan(2)
                    ->getStateUsing(fn ($record) => (int) data_get($record, 'meta.checkout_discount.discount_minor'))
                    ->formatStateUsing(fn ($state) => '−£'.number_format($state / 100, 2))
                    ->extraAttributes(['class' => 'text-right tabular-nums']),
            ]);
    }

    public static function hasDiscount($record): bool
    {
        return filled(data_get($record, 'meta.checkout_discount.code'))
            && (int) data_get($record, 'meta.checkout_discount.discount_minor') > 0;
    }
}
