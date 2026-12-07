<?php

namespace App\Filament\Resources\GpContacts\Pages;

use App\Filament\Resources\GpContacts\GpContactResource;
use App\Services\GpDirectoryCsv;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListGpContacts extends ListRecords
{
    protected static string $resource = GpContactResource::class;

    protected static ?string $title = 'GP Directory';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importCsv')
                ->label('Import CSV')
                ->icon('heroicon-o-arrow-up-tray')
                ->modalDescription('Upload a CSV with GP surgery address and GP email columns. Saved email addresses take priority if there is a conflict.')
                ->modalSubmitActionLabel('Import')
                ->schema([
                    FileUpload::make('csv')
                        ->label('GP directory CSV')
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'])
                        ->maxSize(5120)
                        ->storeFiles(false)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $stream = $data['csv']->readStream();

                    if (! is_resource($stream)) {
                        Notification::make()->danger()->title('The CSV could not be read')->send();

                        return;
                    }

                    try {
                        $counts = app(GpDirectoryCsv::class)->import($stream, auth()->id());
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->danger()->title('Import failed')->body($exception->getMessage())->send();

                        return;
                    } finally {
                        fclose($stream);
                    }

                    $notification = Notification::make()
                        ->title('GP directory import finished')
                        ->body(sprintf(
                            '%d added, %d duplicates skipped, %d email conflicts skipped, %d invalid rows skipped.',
                            $counts['added'], $counts['duplicates'], $counts['conflicts'], $counts['invalid'],
                        ));

                    ($counts['conflicts'] || $counts['invalid'] ? $notification->warning() : $notification->success())->send();
                }),
            Action::make('exportCsv')
                ->label('Export CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->action(fn (): StreamedResponse => response()->streamDownload(function (): void {
                    $stream = fopen('php://output', 'w');

                    try {
                        app(GpDirectoryCsv::class)->export($stream);
                    } finally {
                        fclose($stream);
                    }
                }, 'gp-directory.csv', ['Content-Type' => 'text/csv; charset=UTF-8'])),
        ];
    }
}
