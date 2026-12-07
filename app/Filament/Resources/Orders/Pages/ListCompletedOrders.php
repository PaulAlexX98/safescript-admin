<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\CompletedOrderResource;
use App\Models\GpContact;
use App\Models\Order;
use App\Services\GpTreatmentNotification;
use App\Support\AdminNavigationCounts;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

class ListCompletedOrders extends ListRecords
{
    protected static string $resource = CompletedOrderResource::class;

    public bool $showGpEmailStatus = false;

    protected ?array $gpDirectoryEmails = null;

    public function table(Table $table): Table
    {
        return $table
            ->pushHeaderActions([
                Action::make('toggleGpEmailStatus')
                    ->label(fn (): string => $this->showGpEmailStatus ? 'Hide GP email status' : 'GP email status')
                    ->icon(Heroicon::OutlinedEnvelope)
                    ->color('info')
                    ->action(function (): void {
                        $this->showGpEmailStatus = ! $this->showGpEmailStatus;
                    }),
            ])
            ->pushColumns([
                TextColumn::make('gp_email_status')
                    ->label('GP email status')
                    ->visible(fn (): bool => $this->showGpEmailStatus)
                    ->state(fn (Order $record): string => $this->gpEmailStatus($record))
                    ->badge()
                    ->color(fn (string $state): string => $state === 'On file' ? 'success' : 'gray'),
            ]);
    }

    protected function gpEmailStatus(Order $order): string
    {
        if ($this->gpDirectoryEmails === null) {
            $hashes = collect(iterator_to_array($this->getTableRecords(), false))
                ->map(fn (Order $record): ?string => $record->user?->gp_surgery)
                ->filter(fn (?string $address): bool => filled($address))
                ->map(fn (string $address): string => GpContact::hashAddress($address))
                ->unique()
                ->values();

            $this->gpDirectoryEmails = $hashes->isEmpty()
                ? []
                : GpContact::query()->whereIn('address_hash', $hashes)->pluck('email', 'address_hash')->all();
        }

        $email = app(GpTreatmentNotification::class)->recipientFor($order, $this->gpDirectoryEmails);

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? 'On file' : 'Missing';
    }

    /**
     * Keep the fast page query while restoring the "x–y of total" footer.
     * The total is refreshed out of band with the navigation counters.
     */
    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        if (filled($this->getTableSearch())) {
            return parent::paginateTableQuery($query);
        }

        $perPage = $this->getTableRecordsPerPage();

        if ($perPage === 'all' || ! is_numeric($perPage)) {
            return parent::paginateTableQuery($query);
        }

        $perPage = (int) $perPage;
        $pageName = $this->getTablePaginationPageName();
        $page = (int) $this->getTablePage();
        $records = $query->forPage($page, $perPage)->get();
        $minimumTotal = (($page - 1) * $perPage) + $records->count();
        $total = max(
            $minimumTotal,
            AdminNavigationCounts::all()['completed']
        );

        return (new LengthAwarePaginator(
            $records,
            $total,
            $perPage,
            $page,
            [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'pageName' => $pageName,
            ]
        ))->onEachSide(0);
    }
}
