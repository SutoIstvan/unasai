<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Exceptions\UnasRateLimitException;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\Customer;
use App\Models\Order;
use App\Services\MigrationReconciliationService;
use App\Services\OrderImportProductUnlockService;
use App\Services\OrderImportService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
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
                ->modalDescription(function (OrderImportProductUnlockService $unlock): string {
                    $pending = Order::pendingUpload()->count();
                    $customersLeft = Customer::query()->migratable()->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', '!=', Customer::UNAS_UPLOADED))->count();
                    $blocking = $unlock->blockingProducts();
                    $warnings = '';

                    if ($customersLeft > 0) {
                        $warnings .= " FIGYELEM: {$customersLeft} vásárló még nincs feltöltve — az ő rendeléseik nem kapcsolódnak a fiókjukhoz. Előbb a vásárlókat töltsd fel!";
                    }

                    if ($blocking->isNotEmpty()) {
                        $warnings .= ' FIGYELEM: '.$unlock->blockedOrdersCount($blocking)." rendelésben van nem vásárolható termék ({$blocking->count()} db) — ezeket a UNAS elutasítja. Előbb: Rendelésimport → „Termékek megnyitása”.";
                    }

                    return "Feltöltésre vár: {$pending} rendelés (a befejezetlenek nélkül), időrendben. E-mail értesítés nem megy ki. A UNAS minden rendelésnél csökkenti a készletet — utána „Termékek visszazárása” és „Készlet szinkron”.{$warnings}";
                })
                ->action(fn () => OrderResource::dispatchUpload(Order::pendingUpload())),
            ActionGroup::make([
                Action::make('unlock_products')
                    ->label('1. Termékek megnyitása')
                    ->icon('heroicon-o-lock-open')
                    ->requiresConfirmation()
                    ->modalHeading('Termékek megnyitása a rendelésimporthoz')
                    ->modalDescription(function (OrderImportProductUnlockService $unlock): string {
                        $blocking = $unlock->blockingProducts();

                        return 'A UNAS nem hoz létre rendelést inaktív vagy „nem vásárolható” termékkel. '
                            ."Megnyitandó: {$blocking->count()} termék, ".$unlock->blockedOrdersCount($blocking).' rendelésben. '
                            .'Ideiglenesen „Aktív” státuszt kapnak és nulla készletnél is vásárolhatók lesznek (az inaktívak is láthatók lesznek a boltban!). '
                            .'A rendelések feltöltése után: „2. Termékek visszazárása”.';
                    })
                    ->action(function (OrderImportProductUnlockService $unlock): void {
                        $this->runUnlockStep(fn (): array => $unlock->unlock(), 'unlocked', 'Termékek megnyitva');
                    }),
                Action::make('relock_products')
                    ->label('2. Termékek visszazárása')
                    ->icon('heroicon-o-lock-closed')
                    ->requiresConfirmation()
                    ->modalHeading('Termékek visszazárása')
                    ->modalDescription(fn (OrderImportProductUnlockService $unlock): string => "Visszazárandó: {$unlock->unlockedCount()} termék. "
                        .'Előbb beállítja a helyi készletet (a rendelésimport csökkentette), majd visszaállítja az eredeti státuszt és a „nulla készletnél nem vásárolható” beállítást. '
                        .'Csak akkor futtasd, ha a rendelések feltöltése befejeződött (nincs „Sorban áll” rendelés).')
                    ->action(function (OrderImportProductUnlockService $unlock): void {
                        if (Order::query()->where('unas_status', Order::UNAS_QUEUED)->exists()) {
                            Notification::make()->title('Még folyik a rendelések feltöltése')->body('Várd meg, amíg minden „Sorban áll” rendelés elkészül.')->warning()->send();

                            return;
                        }

                        $this->runUnlockStep(fn (): array => $unlock->relock(), 'relocked', 'Termékek visszazárva');
                    }),
                Action::make('reconcile')
                    ->label('Egyeztetés (ZIP)')
                    ->icon('heroicon-o-document-chart-bar')
                    ->modalDescription('Vásárlók és rendelések: forrás ↔ helyi adatbázis ↔ UNAS-ba feltöltve, pontösszegek, rendelésösszegek, kihagyott és hibás tételek listája (CSV-k egy ZIP-ben). '
                        .'UNAS-beli mintavételhez: php artisan unas:reconcile --sample=20')
                    ->action(function (MigrationReconciliationService $service) {
                        try {
                            $result = $service->build();
                        } catch (Throwable $exception) {
                            Notification::make()->title('Hiba')->body($exception->getMessage())->danger()->send();

                            return null;
                        }

                        return response()->download($result['zip']);
                    }),
            ])
                ->label('Rendelésimport')
                ->icon('heroicon-o-wrench-screwdriver')
                ->color('gray')
                ->button(),
        ];
    }

    /**
     * @param  callable(): array{errors: array<string, string>}  $step
     */
    private function runUnlockStep(callable $step, string $countKey, string $title): void
    {
        try {
            $result = $step();
        } catch (UnasRateLimitException $exception) {
            Notification::make()
                ->title('UNAS limit')
                ->body("Próbáld újra kb. {$exception->retryAfter} mp múlva — a már elkészült termékeket nem ismétli.")
                ->warning()
                ->send();

            return;
        } catch (Throwable $exception) {
            Notification::make()->title('Hiba')->body($exception->getMessage().' Újrafuttatható: a már elkészült termékeket nem ismétli.')->danger()->send();

            return;
        }

        $errors = $result['errors'];
        $body = "{$result[$countKey]} termék kész.";

        if ($errors !== []) {
            $body .= ' Hibás ('.count($errors).'): '.collect($errors)->take(10)->map(fn (string $error, int|string $sku): string => "{$sku}: {$error}")->implode('; ');
        }

        Notification::make()
            ->title($title)
            ->body($body)
            ->{$errors === [] ? 'success' : 'warning'}()
            ->duration(20000)
            ->send();
    }
}
