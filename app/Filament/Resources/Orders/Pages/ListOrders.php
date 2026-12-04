<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Customer;
use App\Models\Order;
use App\Services\OrderImportService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('import_mysql')
                ->label('Importálás MySQL-ből')
                ->icon('heroicon-o-arrow-down-tray')
                ->requiresConfirmation()
                ->modalDescription('Beolvassa a régi webshop rendeléseit (ci_orders). A törölt és üres kosarú rendeléseket kihagyja; a már feltöltötteket nem módosítja.')
                ->action(function (OrderImportService $service): void {
                    try {
                        $result = $service->import();
                    } catch (Throwable $exception) {
                        Notification::make()->title('Importálási hiba')->body($exception->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()
                        ->title('Rendelések importálva')
                        ->body("Sorok: {$result['rows']} (új: {$result['created']}, frissítve: {$result['updated']}, változatlan: {$result['unchanged']}, kihagyva: {$result['skipped']}).")
                        ->success()
                        ->duration(15000)
                        ->send();
                }),
            Action::make('upload_pending')
                ->label('Összes feltöltése UNAS-ba')
                ->icon('heroicon-o-cloud-arrow-up')
                ->requiresConfirmation()
                ->modalDescription(function (): string {
                    $pending = $this->pendingQuery()->count();
                    $customersLeft = Customer::query()->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', '!=', Customer::UNAS_UPLOADED))->count();
                    $warning = $customersLeft > 0
                        ? " FIGYELEM: {$customersLeft} vásárló még nincs feltöltve — az ő rendeléseik nem kapcsolódnak a fiókjukhoz. Előbb a vásárlókat töltsd fel!"
                        : '';

                    return "Feltöltésre vár: {$pending} rendelés (a befejezetlenek nélkül), időrendben. E-mail értesítés nem megy ki.{$warning}";
                })
                ->action(fn () => OrderResource::dispatchUpload($this->pendingQuery())),
        ];
    }

    /** Не отправленные и не неоформленные заказы. */
    private function pendingQuery(): Builder
    {
        return Order::query()
            ->whereNull('unas_key')
            ->where('legacy_status', '!=', 'unfinished')
            ->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', Order::UNAS_ERROR));
    }
}
