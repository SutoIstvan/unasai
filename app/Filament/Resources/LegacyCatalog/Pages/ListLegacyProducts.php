<?php

namespace App\Filament\Resources\LegacyCatalog\Pages;

use App\Filament\Resources\LegacyCatalog\LegacyCatalogActions;
use App\Filament\Resources\LegacyCatalog\LegacyProductResource;
use App\Models\LegacyCategory;
use App\Models\LegacyProduct;
use App\Services\LegacyProductUploadService;
use App\Services\LegacyStockSyncService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListLegacyProducts extends ListRecords
{
    protected static string $resource = LegacyProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            LegacyCatalogActions::import(),
            Action::make('upload_all')
                ->label('Összes feltöltése UNAS-ba')
                ->icon('heroicon-o-cloud-arrow-up')
                ->requiresConfirmation()
                ->modalDescription(function (): string {
                    $pending = $this->pendingQuery()->count();
                    $categoriesLeft = LegacyCategory::query()->where('depth', '>', 0)->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', '!=', LegacyCategory::UNAS_UPLOADED))->count();
                    $warning = $categoriesLeft > 0 ? " FIGYELEM: {$categoriesLeft} kategória még nincs a UNAS-ban — az ilyen fő kategóriájú termékek hibára futnak. Előbb a kategóriákat töltsd fel!" : '';

                    return "Feltöltésre vár: {$pending} termék (nem feltöltött + hibás), 100-asával.{$warning}";
                })
                ->action(fn () => LegacyProductResource::dispatchUpload($this->pendingQuery())),
            Action::make('upload_relations')
                ->label('Kiegészítő termékek küldése')
                ->icon('heroicon-o-link')
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription(fn (): string => 'Második lépés, miután minden termék fent van: '.LegacyProduct::query()->whereNotNull('unas_id')->whereNull('unas_relations_at')->has('relatedProducts')->count().' termék kiegészítő termék kapcsolatai kerülnek a UNAS-ba.')
                ->action(fn () => LegacyProductResource::dispatchUpload(
                    LegacyProduct::query()->whereNull('unas_relations_at'),
                    LegacyProductUploadService::MODE_RELATIONS,
                )),
            Action::make('sync_stock')
                ->label('Készlet szinkron UNAS-ba')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription(fn (): string => 'A UNAS-ban lévő '.LegacyProduct::query()->whereNotNull('unas_id')->count().' termék raktárkészletét elküldi a helyi adatok szerint (100-asával, queue worker szükséges). '
                    .'Friss készlethez előbb futtasd az „Importálás MySQL-ből”-t. A készlet változása nem teszi újra feltöltendővé a terméket, ezért élesítéskor és a rendelésimport után ezt a gombot kell használni.')
                ->action(function (LegacyStockSyncService $service): void {
                    $result = $service->dispatch();

                    Notification::make()
                        ->title('Készlet szinkron elindítva')
                        ->body("{$result['products']} termék, {$result['jobs']} feladat a sorban. A hibák a termék UNAS hibaüzenetében jelennek meg („Készlet nem frissült: …”).")
                        ->success()
                        ->send();
                }),
            LegacyCatalogActions::resetUnas(LegacyProduct::class, 'termék'),
        ];
    }

    private function pendingQuery(): Builder
    {
        return LegacyProduct::query()->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', LegacyProduct::UNAS_ERROR));
    }
}
