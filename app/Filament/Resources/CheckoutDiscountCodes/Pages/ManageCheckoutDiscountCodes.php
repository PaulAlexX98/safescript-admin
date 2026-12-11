<?php

namespace App\Filament\Resources\CheckoutDiscountCodes\Pages;

use App\Filament\Resources\CheckoutDiscountCodes\CheckoutDiscountCodeResource;
use App\Models\CheckoutDiscountCode;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ManageCheckoutDiscountCodes extends ManageRecords
{
    protected static string $resource = CheckoutDiscountCodeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('enableDiscounts')
                ->label('Turn on checkout discounts')
                ->color('success')
                ->visible(fn () => ! $this->discountsEnabled())
                ->requiresConfirmation()
                ->modalDescription('This setting applies to all checkout discount codes.')
                ->action(fn () => $this->setDiscountsEnabled(true)),
            Action::make('disableDiscounts')
                ->label('Turn off checkout discounts')
                ->color('warning')
                ->visible(fn () => $this->discountsEnabled())
                ->requiresConfirmation()
                ->modalDescription('This setting applies to all checkout discount codes.')
                ->action(fn () => $this->setDiscountsEnabled(false)),
            CreateAction::make(),
        ];
    }

    private function discountsEnabled(): bool
    {
        return (bool) DB::table('checkout_discount_settings')->where('id', 1)->value('enabled');
    }

    private function setDiscountsEnabled(bool $enabled): void
    {
        Gate::authorize('create', CheckoutDiscountCode::class);
        DB::table('checkout_discount_settings')->where('id', 1)->update(['enabled' => $enabled]);
    }
}
