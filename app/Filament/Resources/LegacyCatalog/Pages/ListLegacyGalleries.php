<?php

namespace App\Filament\Resources\LegacyCatalog\Pages;

use App\Filament\Resources\LegacyCatalog\LegacyCatalogActions;
use App\Filament\Resources\LegacyCatalog\LegacyGalleryResource;
use App\Filament\Resources\LegacyCatalog\LegacyLinkResource;
use App\Models\LegacyGallery;
use App\Models\LegacyLinkUsage;
use App\Services\LegacyFileUploadService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Collection;

class ListLegacyGalleries extends ListRecords
{
    protected static string $resource = LegacyGalleryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            LegacyCatalogActions::import(),
            Action::make('upload_images')
                ->label('Képek feltöltése a tárhelyre')
                ->icon('heroicon-o-arrow-up-tray')
                ->requiresConfirmation()
                ->modalDescription('A galériák képei a UNAS Fájlkezelő „galeria” mappájába kerülnek (a UNAS a régi oldalról tölti le őket). Előtte futtasd a Linkek oldalon a „Linkek gyűjtése” műveletet az import után.')
                ->action(fn () => LegacyLinkResource::dispatchFileUpload(
                    LegacyFileUploadService::query()->whereHas('usages', fn ($q) => $q->where('source_type', LegacyLinkUsage::SOURCE_GALLERY)),
                )),
            Action::make('upload_all')
                ->label('Aktív galériák feltöltése UNAS-ba')
                ->icon('heroicon-o-cloud-arrow-up')
                ->requiresConfirmation()
                ->modalDescription(fn (): string => 'Feltöltésre vár: '.$this->pendingIds()->count().' aktív galéria (nem feltöltött + hibás). '.LegacyGalleryResource::uploadDescription())
                ->action(fn () => LegacyGalleryResource::dispatchUpload($this->pendingIds()->all())),
            Action::make('reset_unas')
                ->label('UNAS kapcsolat törlése')
                ->icon('heroicon-o-link-slash')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription('Minden galéria UNAS azonosítója és státusza törlődik itt (a UNAS-ban semmi nem változik). Akkor használd, ha a UNAS-ban törölted a galéria oldalakat, és újra fel kell tölteni őket.')
                ->action(function (): void {
                    $count = LegacyGallery::query()->update([
                        'unas_page_id' => null, 'unas_content_id' => null, 'unas_gallery_content_id' => null, 'unas_status' => null,
                        'unas_error' => null, 'unas_uploaded_at' => null, 'unas_description_hash' => null,
                    ]);
                    Notification::make()->title('UNAS kapcsolat törölve')->body("{$count} galéria.")->success()->send();
                }),
        ];
    }

    /** @return Collection<int, int> */
    private function pendingIds(): Collection
    {
        return LegacyGallery::query()
            ->where('active', true)
            ->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', LegacyGallery::UNAS_ERROR))
            ->pluck('id');
    }
}
