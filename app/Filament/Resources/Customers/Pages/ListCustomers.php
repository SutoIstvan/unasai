<?php

namespace App\Filament\Resources\Customers\Pages;

use App\Filament\Resources\Customers\CustomerResource;
use App\Models\Customer;
use App\Services\CustomerImportService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Throwable;

class ListCustomers extends ListRecords
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('import_mysql')
                ->label('Importálás MySQL-ből')
                ->icon('heroicon-o-arrow-down-tray')
                ->requiresConfirmation()
                ->modalDescription('Beolvassa a régi webshop felhasználóit (florapack_webshop: ci_users, ci_profiles, hírlevél-feliratkozók). Ismételt futtatáskor frissít; a megváltozott, már feltöltött vásárlók újra feltöltendővé válnak.')
                ->action(function (CustomerImportService $service): void {
                    try {
                        $result = $service->import();
                    } catch (Throwable $exception) {
                        Notification::make()->title('Importálási hiba')->body($exception->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()
                        ->title('Vásárlók importálva')
                        ->body("Sorok: {$result['rows']} (új: {$result['created']}, frissítve: {$result['updated']}, változatlan: {$result['unchanged']}, kihagyva: {$result['skipped']}, adminisztrátor — nem kerül át: {$result['admins']}).")
                        ->success()
                        ->duration(15000)
                        ->send();
                }),
            Action::make('upload_pending')
                ->label('Összes feltöltése UNAS-ba')
                ->icon('heroicon-o-cloud-arrow-up')
                ->requiresConfirmation()
                ->modalDescription(fn (): string => 'Feltöltésre vár: '.Customer::query()->migratable()->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', Customer::UNAS_ERROR))->count().' vásárló (nem feltöltött + hibás; a régi adminisztrátorok nélkül). A már feltöltötteket nem küldjük újra.')
                ->action(fn () => CustomerResource::dispatchUpload(
                    Customer::query()->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', Customer::UNAS_ERROR)),
                )),
        ];
    }
}
